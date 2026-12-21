<?php
declare(strict_types=1);
// CoreAI 0.8.50 (#374): a worker that dies in the middle of a task, against a real MariaDB.
//   php scripts/task-journal-crash-selftest.php
// Offline (CI, no database): the wiring the crash path depends on.
// With an isolated database (COREUI_SELFTEST_DB=1, COREUI_SELFTEST_DB_NAME ending in _selftest,
// COREUI_SELFTEST_DB_USER and the password in COREUI_SELFTEST_DB_PASS, or on the first line of
// stdin with COREUI_SELFTEST_DB_PASS_STDIN=1): real worker processes are killed with SIGKILL while
// they hold a tool claim, inside the checkpoint transaction and between two steps. The reaper, the
// resume check, two reconnects racing for the takeover, the one-use checkpoint, a cancel and the
// finish rule are then checked on the rows the dead worker committed. The production database is
// refused. Both preflights run this in a throwaway *_selftest database and drop it afterwards
// (scripts/task-journal-crash-preflight.sh).
// 0.9.22: also workers killed inside the project file store's own write and right after it, a write still
// in flight while the lost run is settled, and a late write of a settled step.
if (PHP_SAPI !== 'cli') exit(1);
$root = dirname(__DIR__);
require_once $root . '/api/console_agent_runs.php';
// 0.9.22: the real file tools and project store, for the workers that die inside a file write.
require_once $root . '/api/project_file_tools.php';

function crash_pdo(string $dsn, string $user, string $pass): PDO {
  // The options of stu_pdo() (api/db.php), so the test speaks to MariaDB like CoreAI does.
  return new PDO($dsn, $user, $pass, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES => false,
    PDO::ATTR_TIMEOUT => 5,
    PDO::MYSQL_ATTR_INIT_COMMAND => "SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci",
  ]);
}

// --- Worker process -----------------------------------------------------------------------------------------
// Started by the test below. The connection data (with the password) arrives on stdin, never in argv or
// the environment. It works like the agent loop: claim, run, finish, heartbeat. Then it reports READY and
// blocks until it is killed (or its parent is gone).
if (($argv[1] ?? '') === '--crash-worker') {
  $spec = json_decode((string)fgets(STDIN), true);
  if (!is_array($spec)) exit(2);
  $pdo = crash_pdo((string)$spec['dsn'], (string)$spec['user'], (string)$spec['pass']);
  $uid = (int)$spec['uid'];
  $session = (string)$spec['session'];
  $run = (string)$spec['run'];
  $connection = (int)$pdo->query('SELECT CONNECTION_ID()')->fetchColumn();
  if (in_array($spec['mode'] ?? '', ['race', 'reconcile'], true)) {
    echo "READY {$connection}\n";
    fflush(STDOUT);
    if (trim((string)fgets(STDIN)) !== 'GO') exit(3);
    echo json_encode($spec['mode'] === 'race' ? coreui_task_journal_resume_claim($pdo, $uid, $session, $run)
      : coreui_task_journal_reconcile_store($pdo, $uid, $session, $run)) . "\n";
    exit(0);
  }
  $steps = (array)($spec['steps'] ?? []);
  $hang = (string)($spec['hang'] ?? 'idle');
  foreach ($steps as $i => $step) {
    $tool = ['tool' => (string)$step['tool'], 'input' => (string)$step['input']];
    $claim = coreui_task_journal_claim($pdo, $uid, $session, $run, (int)$step['n'], $tool);
    if (($claim['status'] ?? '') !== 'claimed') { echo 'STEP_FAILED claim ' . (int)$step['n'] . ' ' . ($claim['status'] ?? '?') . "\n"; exit(2); }
    $last = $i === array_key_last($steps);
    if ($last && $hang === 'claim') break; // the tool runs: the worker dies before its result is stored
    if ($last && $hang === 'transaction') $pdo->beginTransaction(); // dies before the checkpoint commits
    $actual = (array)($step['actual'] ?? []);
    if (!empty($step['store'])) {
      // 0.9.22: the real file tool (api/project_file_tools.php) writes through the project store under the claim.
      if ($last && in_array($hang, ['store_open', 'store_hold'], true)) $pdo->beginTransaction(); // the store's write is not committed
      $text = coreui_pftools_run($pdo, $uid, $session, $tool);
      if (!str_starts_with($text, 'Datei ')) { echo 'STEP_FAILED store ' . (int)$step['n'] . ' ' . substr($text, 0, 160) . "\n"; exit(2); }
      if ($last && $hang === 'store_hold') {
        echo "READY {$connection}\n";
        fflush(STDOUT);
        if (trim((string)fgets(STDIN)) !== 'COMMIT') exit(3);
        $pdo->commit();
        echo "COMMITTED\n";
        fflush(STDOUT);
        fgets(STDIN);
        exit(4);
      }
      if ($last && in_array($hang, ['store_open', 'store_done'], true)) break; // dies before the step's receipt
      $actual = coreui_task_journal_store_receipt($pdo, $uid, $session, $run, (int)$step['n']) ?? [];
    }
    $done = coreui_task_journal_finish($pdo, $uid, $session, $run, (int)$step['n'], $tool,
      (string)$step['state'], (string)$step['result'], $actual);
    if (!$done) { echo 'STEP_FAILED finish ' . (int)$step['n'] . "\n"; exit(2); }
    if (!$pdo->inTransaction()) coreui_agent_run_heartbeat($pdo, $uid, $session, $run);
  }
  echo "READY {$connection}\n";
  fflush(STDOUT);
  fgets(STDIN); // blocks until SIGKILL; a closed pipe (parent gone) ends the worker
  exit(4);
}

function crash_test(bool $ok, string $why): void {
  if (!$ok) {
    fwrite(STDERR, "Task journal crash FAIL: {$why}\n");
    exit(1);
  }
}

// --- Wiring (always, also without a database) ---------------------------------------------------------------
$read = static fn(string $f): string => (string)file_get_contents($root . '/' . $f);
$journalSource = $read('api/console_task_journal.php');
$runs = $read('api/console_agent_runs.php');
$stream = $read('api/console_stream.php');
crash_test(str_contains($journalSource, "AND j.status='running' AND r.status='running' AND r.cancel_requested_at IS NULL"),
  'a claim needs a running journal, a running run and no cancel request');
crash_test(str_contains($journalSource, "if (\$outer) \$pdo->exec('SAVEPOINT coreui_task_journal_step');")
  && str_contains($journalSource, "if (\$update->rowCount() !== 1) throw new RuntimeException('task_step_already_finalized');")
  && strpos($journalSource, "throw new RuntimeException('task_step_already_finalized');")
    < strpos($journalSource, "throw new RuntimeException('task_checkpoint_conflict');"),
  'the receipt and the checkpoint are written in one transaction');
crash_test(str_contains($journalSource, "if (\$outer) return ['ok'=>false,'reason'=>'transaction_in_progress'];")
  && str_contains($journalSource, "AND user_id=? AND session_id=? FOR UPDATE"),
  'the takeover locks the run and the journal in its own transaction');
crash_test(str_contains($runs, "UPDATE stu_console_task_journal j '\n        . 'JOIN stu_console_agent_runs r ON r.run_id=j.run_id '")
  && str_contains($runs, "AND j.status IN ('running','queued')"), 'the reaper carries a lost run into its journal');
$check = strpos($stream, '$safe=coreui_task_journal_resume_check($pdo,(int)$uid,$sessionId,$agentRunId);');
$claim = strpos($stream, '$takeover=coreui_task_journal_resume_claim($pdo,(int)$uid,$sessionId,$agentRunId);');
$prompt = strpos($stream, '$promptMessage .= "\n\n" . $receiptContext . coreui_task_protocol_prompt();');
crash_test($check !== false && $claim !== false && $prompt !== false && $check < $claim && $claim < $prompt,
  'a reconnect checks, then takes the run over, and only then asks the Core');
// 0.9.22: the project store's own write.
$store = $read('api/project_files_store.php');
$tools = $read('api/project_file_tools.php');
$chat = $read('api/chat.php');
crash_test(str_contains($journalSource, "const COREUI_TASK_JOURNAL_STORE_TOOLS = ['pfile_write','pfile_edit'];")
  && str_contains($journalSource, "\"SELECT j.run_id,j.user_id,j.session_id,?,?,?,'claimed',\" . (\$fenced ? \"'store_fence'\" : 'NULL')"),
  'a file step is claimed as fenced');
$lock = strpos($store, 'if ($fence !== null) coreui_task_journal_store_lock($pdo, $fence);');
$row = strpos($store, '$row = coreui_pfiles_row($pdo, $uid, $project[\'id\'], $path, true);', (int)$lock);
$unchanged = strpos($store, 'if ($fence !== null) coreui_task_journal_store_commit($pdo, $fence, $row, false);');
$written = strpos($store, 'if ($fence !== null) coreui_task_journal_store_commit($pdo, $fence, is_array($saved) ? $saved : [], true);');
$atomic = strpos($store, 'return coreui_pfiles_atomic($pdo, static function () use ($pdo, $uid, $project, $path, $content, $sha, $source, $opts, $fence): array {');
crash_test($atomic !== false && $lock !== false && $row !== false && $unchanged !== false && $written !== false
  && $atomic < $lock && $lock < $row && $row < $unchanged && $unchanged < $written,
  'the store locks the claim before the file and commits its receipt with the file, in one transaction');
crash_test(str_contains($journalSource, "AND step_no=? AND tool_name=? AND input_sha256=? AND state='claimed' AND proof_kind='store_fence' FOR UPDATE\")")
  && str_contains($journalSource, "\"AND proof_kind='store_fence'\");\n  \$q->execute([json_encode(['store'=>"),
  'only an open fenced claim takes a write, and only once');
crash_test(substr_count($tools, '] + $fenceOpt);') === 2
  && str_contains($tools, "coreui_task_journal_store_fence(\$uid, \$sessionId, \$tool) : null;"),
  'both file tools write under the claim of their own step');
$receiptAt = strpos($chat, '$store=in_array((string)$tool[\'tool\'],COREUI_TASK_JOURNAL_STORE_TOOLS,true)');
$receiptUse = strpos($chat, "if (\$store!==null && \$store['file_path']===coreui_pfiles_path(\$path)) {\n"
  . '                return coreui_task_journal_finish($pdo,$consoleUid,$sid,$runId,$step,$tool,$state,$result,$store);');
$currentRow = strpos($chat, '$file=coreui_pfiles_row($pdo,$consoleUid,$projectId,coreui_pfiles_path($path));');
crash_test($receiptAt !== false && $receiptUse !== false && $currentRow !== false && $receiptAt < $receiptUse && $receiptUse < $currentRow
  && str_contains($chat, 'coreui_task_journal_store_receipt($pdo,$consoleUid,$sid,$runId,$step)'),
  'the receipt of a written step names the revision this step committed');
$settle = strpos($stream, 'coreui_task_journal_reconcile_store($pdo,(int)$uid,$sessionId,$agentRunId);');
crash_test($settle !== false && $settle < $check, 'a reconnect settles the lost file step before the resume check');
$offer = strpos($runs, 'coreui_task_journal_reconcile_store($pdo,$uid,$sessionId,$id);');
$offerCheck = strpos($runs, '$safe=coreui_task_journal_resume_check($pdo,$uid,$sessionId,$id);');
crash_test($offer !== false && $offerCheck !== false && $offer < $offerCheck, 'reopening the chat settles it before offering a resume');

$dbWanted = getenv('COREUI_SELFTEST_DB') === '1';
if (!$dbWanted) {
  echo "CoreAI task journal crash: claim, checkpoint, takeover, reaper, reconnect and file store fence wiring OK (no isolated database here)\n";
  exit(0);
}

// --- Isolated MariaDB ------------------------------------------------------------------------------------------
require_once $root . '/api/config.php';
$dbName = (string)(getenv('COREUI_SELFTEST_DB_NAME') ?: '');
$dbUser = (string)(getenv('COREUI_SELFTEST_DB_USER') ?: '');
$dbPass = getenv('COREUI_SELFTEST_DB_PASS');
if ($dbPass === false && getenv('COREUI_SELFTEST_DB_PASS_STDIN') === '1') $dbPass = rtrim((string)fgets(STDIN), "\r\n");
crash_test(preg_match('/^[a-zA-Z0-9_]{1,55}_selftest$/D', $dbName) === 1 && strcasecmp($dbName, (string)STU_DB_NAME) !== 0,
  'a dedicated *_selftest database is required; the production database is refused');
crash_test($dbUser !== '' && is_string($dbPass) && $dbPass !== '', 'COREUI_SELFTEST_DB_USER and a password are required');
$dsn = 'mysql:host=' . STU_DB_HOST . ';port=' . (int)STU_DB_PORT . ';dbname=' . $dbName . ';charset=utf8mb4';
try {
  $pdo = crash_pdo($dsn, $dbUser, $dbPass);
} catch (PDOException $e) {
  crash_test(false, 'the isolated database is not reachable (' . get_class($e) . ' ' . $e->getCode() . ')');
}
crash_test((string)$pdo->query('SELECT DATABASE()')->fetchColumn() === $dbName, 'connected to the isolated database');
crash_test(coreui_agent_run_schema_ready($pdo) && coreui_task_journal_schema_ready($pdo), 'migrations 013 and 057 applied');
$version = (string)$pdo->query('SELECT VERSION()')->fetchColumn();

$workers = [];
$users = [];
// Also after a failed check (exit): kill the workers that are still alive and remove the test accounts.
register_shutdown_function(static function () use (&$workers, &$users, $pdo): void {
  foreach ($workers as $worker) {
    if (is_resource($worker['proc'] ?? null)) {
      proc_terminate($worker['proc'], 9);
      proc_close($worker['proc']);
    }
  }
  try {
    if ($users !== []) $pdo->exec('DELETE FROM stu_users WHERE id IN (' . implode(',', array_map('intval', $users)) . ')');
  } catch (Throwable $ignored) {
    // The preflight drops the whole *_selftest database afterwards.
  }
});

/** A user, a chat with its turn and a run that its stream has started, like api/console_stream.php does. */
$setup = static function () use ($pdo, &$users): array {
  $pdo->prepare("INSERT INTO stu_users (username, password_hash, permission_level, is_guest) VALUES (?, '', 4, 0)")
    ->execute(['crash-' . bin2hex(random_bytes(4)) . '@coreui.invalid']);
  $uid = (int)$pdo->lastInsertId();
  $users[] = $uid;
  $session = 'crash_' . bin2hex(random_bytes(6));
  $pdo->prepare('INSERT INTO stu_console_sessions (id, user_id, title) VALUES (?, ?, ?)')->execute([$session, $uid, 'Absturztest']);
  $pdo->prepare("INSERT INTO stu_chat_messages (channel, session_id, user_id, character_id, character_name, message) VALUES ('console', ?, ?, ?, ?, ?)")
    ->execute([$session, $uid, 'op_crash', 'Lena', 'Baue mir eine Startseite und teste sie']);
  $turn = (int)$pdo->lastInsertId();
  $run = (string)coreui_agent_run_ensure($pdo, $uid, $session, $turn)['run_id'];
  crash_test(coreui_agent_run_transition($pdo, $uid, $session, $run, 'queued', 'running'), 'setup: the stream starts the run');
  crash_test(coreui_task_journal_begin($pdo, $uid, $session, $run, $turn, 'chat'), 'setup: the journal begins for the owned turn');
  return ['uid' => $uid, 'session' => $session, 'run' => $run, 'turn' => $turn];
};

$spawn = static function (array $ctx, array $spec) use ($dsn, $dbUser, $dbPass, &$workers): int {
  $proc = proc_open([PHP_BINARY, '-d', 'display_errors=stderr', __FILE__, '--crash-worker'],
    [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
  crash_test(is_resource($proc), 'a worker process starts');
  fwrite($pipes[0], json_encode($spec + ['dsn' => $dsn, 'user' => $dbUser, 'pass' => $dbPass,
    'uid' => $ctx['uid'], 'session' => $ctx['session'], 'run' => $ctx['run']]) . "\n");
  fflush($pipes[0]);
  stream_set_blocking($pipes[1], false);
  stream_set_blocking($pipes[2], false);
  $workers[] = ['proc' => $proc, 'pipes' => $pipes, 'out' => '', 'err' => ''];
  return array_key_last($workers);
};

/** One line from a worker, or a failure with what it wrote to stderr. */
$line = static function (int $w, float $timeout = 30.0) use (&$workers): string {
  $deadline = microtime(true) + $timeout;
  while (!str_contains($workers[$w]['out'], "\n") && microtime(true) < $deadline) {
    $r = [$workers[$w]['pipes'][1], $workers[$w]['pipes'][2]];
    $none = null;
    if (@stream_select($r, $none, $none, 0, 200000) > 0) {
      foreach ($r as $pipe) {
        $chunk = (string)fread($pipe, 8192);
        if ($pipe === $workers[$w]['pipes'][1]) $workers[$w]['out'] .= $chunk; else $workers[$w]['err'] .= $chunk;
      }
    }
    if (!proc_get_status($workers[$w]['proc'])['running'] && !str_contains($workers[$w]['out'], "\n")) {
      $workers[$w]['out'] .= (string)stream_get_contents($workers[$w]['pipes'][1]);
      break;
    }
  }
  $at = strpos($workers[$w]['out'], "\n");
  crash_test($at !== false, 'worker answered in time; stdout: ' . trim($workers[$w]['out']) . '; stderr: ' . trim(substr($workers[$w]['err'], 0, 600)));
  $got = substr($workers[$w]['out'], 0, $at);
  $workers[$w]['out'] = (string)substr($workers[$w]['out'], $at + 1);
  return $got;
};

/** SIGKILL: no shutdown handler, no rollback by PHP, no goodbye to MariaDB. Waits until the server ended the session. */
$kill = static function (int $w, int $connection) use (&$workers, $pdo): void {
  proc_terminate($workers[$w]['proc'], 9);
  foreach ($workers[$w]['pipes'] as $pipe) if (is_resource($pipe)) fclose($pipe);
  proc_close($workers[$w]['proc']);
  $workers[$w]['proc'] = null;
  $gone = $pdo->prepare('SELECT COUNT(*) FROM information_schema.PROCESSLIST WHERE ID=?');
  $deadline = microtime(true) + 20;
  do {
    $gone->execute([$connection]);
    $left = (int)$gone->fetchColumn();
    if ($left === 0) return;
    usleep(100000);
  } while (microtime(true) < $deadline);
  crash_test(false, 'MariaDB ended the session of the killed worker');
};

$ready = static function (int $w) use ($line): int {
  $got = $line($w);
  crash_test(preg_match('/^READY (\d+)$/D', $got, $m) === 1, 'the worker did its steps: ' . $got);
  return (int)$m[1];
};

/** Time passes without a heartbeat: the run's last sign of life lies $seconds back. */
$age = static function (array $ctx, int $seconds) use ($pdo): void {
  $pdo->prepare('UPDATE stu_console_agent_runs SET updated_at=DATE_SUB(NOW(3), INTERVAL ? SECOND) WHERE run_id=? AND user_id=?')
    ->execute([$seconds, $ctx['run'], $ctx['uid']]);
};
$runRow = static fn(array $ctx): array => coreui_agent_run_get($pdo, $ctx['uid'], $ctx['session'], $ctx['run']) ?? [];
$taskRow = static function (array $ctx) use ($pdo): array {
  $q = $pdo->prepare('SELECT status, last_error_code, checkpoint_version, resume_checkpoint_version, last_step, last_verified_step, evidence_json '
    . 'FROM stu_console_task_journal WHERE run_id=?');
  $q->execute([$ctx['run']]);
  return $q->fetch() ?: [];
};
$actions = static function (array $ctx) use ($pdo): array {
  $q = $pdo->prepare('SELECT step_no, tool_name, state, proof_json FROM stu_console_task_actions WHERE run_id=? ORDER BY step_no');
  $q->execute([$ctx['run']]);
  $rows = [];
  foreach ($q->fetchAll() as $row) $rows[(int)$row['step_no']] = $row;
  return $rows;
};
$journal = static fn(array $ctx, string $fn, array $more = []) => ('coreui_task_journal_' . $fn)($pdo, $ctx['uid'], $ctx['session'], $ctx['run'], ...$more);

$page = ['tool' => 'pfile_write', 'input' => "index.html\n<h1>Hallo Welt</h1>"];
$pageStep = $page + ['n' => 1, 'state' => 'success', 'result' => 'Datei index.html angelegt (Stand 1, 20 Bytes).',
  'actual' => ['file_revision' => 1, 'file_sha256' => hash('sha256', '<h1>Hallo Welt</h1>')]];
$style = ['tool' => 'pfile_write', 'input' => "style.css\nbody { color: teal; }"];
$test = ['tool' => 'prun', 'input' => 'npm test'];

{
  // 1. The worker dies while a tool runs: its claim stays, nothing is replayed, the run cannot resume.
  //    0.9.22: a process (npm test) is such a tool; a file step is settled from the store instead (7. to 9.).
  $a = $setup();
  $w = $spawn($a, ['steps' => [$pageStep, $test + ['n' => 2]], 'hang' => 'claim']);
  $kill($w, $ready($w));
  $rows = $actions($a);
  crash_test(($rows[1]['state'] ?? '') === 'verified' && ($rows[2]['state'] ?? '') === 'claimed' && ($rows[2]['proof_json'] ?? null) === null,
    'crash during a tool: step 1 confirmed, step 2 only claimed');
  $task = $taskRow($a);
  crash_test((int)$task['checkpoint_version'] === 1 && (int)$task['last_step'] === 1 && (int)$task['last_verified_step'] === 1,
    'crash during a tool: the checkpoint is the one of step 1');
  crash_test(coreui_agent_run_reap_stale($pdo, $a['uid'], $a['session']) === 0 && $runRow($a)['status'] === 'running',
    'a fresh heartbeat is still a live worker for the reaper');
  $age($a, 600);
  crash_test(coreui_agent_run_reap_stale($pdo, $a['uid'], $a['session']) === 1, 'without a heartbeat the reaper ends the run');
  crash_test($runRow($a)['status'] === 'interrupted' && $runRow($a)['error_code'] === 'worker_lost', 'the run is interrupted (worker_lost)');
  $task = $taskRow($a);
  crash_test($task['status'] === 'interrupted' && $task['last_error_code'] === 'worker_lost', 'the journal follows the run');
  crash_test($journal($a, 'reconcile_store') === ['verified' => 0, 'not_saved' => 0] && ($actions($a)[2]['state'] ?? '') === 'claimed',
    'the store settlement leaves a process step open');
  $safe = $journal($a, 'resume_check');
  crash_test($safe === ['safe' => false, 'reason' => 'unconfirmed_side_effect', 'step' => 2, 'tool' => 'prun'],
    'resume check: step 2 has an unconfirmed side effect: ' . json_encode($safe));
  crash_test(coreui_agent_run_active_snapshot($pdo, $a['uid'], $a['session']) === null, 'reopening the chat offers no resume');
  crash_test($journal($a, 'resume_claim') === ['ok' => false, 'reason' => 'unconfirmed_side_effect'] && $runRow($a)['status'] === 'interrupted',
    'a reconnect cannot take the run over');
  $again = $journal($a, 'claim', [2, $test]);
  crash_test(($again['status'] ?? '') === 'existing' && ($again['state'] ?? '') === 'claimed', 'the uncertain step is never run again');
  crash_test(($journal($a, 'claim', [2, $page])['status'] ?? '') === 'conflict', 'another tool cannot take its step number');
  crash_test(($journal($a, 'claim', [3, $style])['status'] ?? '') === 'unavailable' && !isset($actions($a)[3]), 'an interrupted run starts no new step');
  crash_test(!$journal($a, 'can_finish'), 'a run with an uncertain step cannot finish');

  // 2. The worker dies inside the checkpoint transaction: receipt and checkpoint go back together.
  $c = $setup();
  $w = $spawn($c, ['steps' => [$pageStep], 'hang' => 'transaction']);
  $kill($w, $ready($w));
  $rows = $actions($c);
  $task = $taskRow($c);
  crash_test(($rows[1]['state'] ?? '') === 'claimed' && ($rows[1]['proof_json'] ?? null) === null
    && (int)$task['checkpoint_version'] === 0 && (int)$task['last_step'] === 0 && $task['evidence_json'] === '{}',
    'crash inside the checkpoint: no receipt without its checkpoint and no checkpoint without its receipt');
  $age($c, 600);
  coreui_agent_run_reap_stale($pdo, $c['uid'], $c['session']);
  crash_test(($journal($c, 'resume_check')['reason'] ?? '') === 'unconfirmed_side_effect'
    && $journal($c, 'resume_claim') === ['ok' => false, 'reason' => 'checkpoint_not_resumable'] && $runRow($c)['status'] === 'interrupted',
    'the step whose receipt was lost is not replayed (there is no confirmed checkpoint to resume from)');

  // 3. The worker dies between two steps: one reconnect takes the run over, from its confirmed steps.
  $b = $setup();
  $w = $spawn($b, ['steps' => [$pageStep, $test + ['n' => 2, 'state' => 'error',
    'result' => "Befehl: npm test\nBeendet mit Exitcode 1 in 0,4 s.", 'actual' => ['exit_code' => 1]]]]);
  $kill($w, $ready($w));
  crash_test(coreui_agent_run_reap_stale($pdo, $b['uid'], $b['session']) === 0, 'between steps: not yet lost');
  $age($b, 600);
  crash_test(coreui_agent_run_reap_stale($pdo, $b['uid'], $b['session']) === 1 && $runRow($b)['status'] === 'interrupted', 'between steps: interrupted');
  $safe = $journal($b, 'resume_check');
  crash_test($safe === ['safe' => true, 'last_step' => 2, 'last_verified_step' => 1, 'checkpoint_version' => 2],
    'resume check: the confirmed checkpoint can be resumed: ' . json_encode($safe));
  $snapshot = coreui_agent_run_active_snapshot($pdo, $b['uid'], $b['session']);
  crash_test(($snapshot['id'] ?? '') === $b['run'] && ($snapshot['status'] ?? '') === 'queued' && ($snapshot['resume_checkpoint'] ?? 0) === 2,
    'reopening the chat offers the resume of this checkpoint');
  $open = $journal($b, 'open_checks');
  crash_test(is_array($open) && count($open) === 1 && $open[0]['step'] === 2 && $open[0]['key'] === hash('sha256', "prun\nnpm test"),
    'the failed test after the change is an open check from the stored receipts');
  $context = $journal($b, 'resume_context');
  crash_test(str_contains($context, "Schritt 1: pfile_write bestaetigt, Dateirevision 1, Datei-SHA256 " . hash('sha256', '<h1>Hallo Welt</h1>'))
    && !str_contains($context, 'Schritt 2') && !str_contains($context, 'npm test') && !str_contains($context, 'Hallo Welt'),
    'the resumed Core gets confirmed receipts, no command and no file text');
  $foreign = ['uid' => $b['uid'] + 100000] + $b;
  crash_test(coreui_task_journal_resume_claim($pdo, $foreign['uid'], $b['session'], $b['run']) === ['ok' => false, 'reason' => 'run_not_resumable']
    && ($journal($foreign, 'resume_check')['reason'] ?? '') === 'checkpoint_missing' && $runRow($b)['status'] === 'interrupted',
    'another account cannot see or take over the run');
  // Two reconnects (two tabs, a retry) at the same moment: MariaDB lets exactly one take the run over.
  $one = $spawn($b, ['mode' => 'race']);
  $two = $spawn($b, ['mode' => 'race']);
  $ready($one);
  $ready($two);
  fwrite($workers[$one]['pipes'][0], "GO\n");
  fwrite($workers[$two]['pipes'][0], "GO\n");
  fflush($workers[$one]['pipes'][0]);
  fflush($workers[$two]['pipes'][0]);
  $results = [json_decode($line($one), true), json_decode($line($two), true)];
  $won = array_values(array_filter($results, static fn($r): bool => is_array($r) && ($r['ok'] ?? null) === true));
  $lost = array_values(array_filter($results, static fn($r): bool => is_array($r) && ($r['ok'] ?? null) === false));
  crash_test(count($won) === 1 && count($lost) === 1
    && $won[0] === ['ok' => true, 'last_step' => 2, 'checkpoint_version' => 2, 'turn_id' => $b['turn']]
    && in_array($lost[0]['reason'] ?? '', ['run_not_resumable', 'checkpoint_not_resumable', 'run_claim_conflict', 'checkpoint_claim_conflict'], true),
    'two reconnects: exactly one takes the run over: ' . json_encode($results));
  $task = $taskRow($b);
  crash_test($runRow($b)['status'] === 'running' && $runRow($b)['error_code'] === null
    && $task['status'] === 'running' && (int)$task['resume_checkpoint_version'] === 2, 'the run works again from checkpoint 2');
  // The resumed worker: a confirmed step is not repeated, the failed test has to pass before the run can finish.
  $redo = $journal($b, 'claim', [1, $page]);
  crash_test(($redo['status'] ?? '') === 'existing' && ($redo['state'] ?? '') === 'verified', 'the confirmed write is not written again');
  crash_test(!$journal($b, 'can_finish'), 'the open check still blocks the finish');
  crash_test(($journal($b, 'claim', [3, $test])['status'] ?? '') === 'claimed'
    && $journal($b, 'finish', [3, $test, 'success', "Befehl: npm test\nBeendet mit Exitcode 0 in 0,5 s.", ['exit_code' => 0]]),
    'the resumed worker runs the test again');
  crash_test($journal($b, 'open_checks') === [] && $journal($b, 'can_finish'), 'with the test passed the run can finish');
  // A second crash after new confirmed work may resume once more, from the new checkpoint.
  $age($b, 600);
  coreui_agent_run_reap_stale($pdo, $b['uid'], $b['session']);
  $safe = $journal($b, 'resume_check');
  crash_test(($safe['safe'] ?? false) === true && $safe['checkpoint_version'] === 3, 'new confirmed work: the newer checkpoint can be resumed');

  // 4. A crash right after a takeover, before any new confirmed step: no second takeover of the same checkpoint.
  $e = $setup();
  $w = $spawn($e, ['steps' => [$pageStep]]);
  $kill($w, $ready($w));
  $age($e, 600);
  coreui_agent_run_reap_stale($pdo, $e['uid'], $e['session']);
  crash_test(($journal($e, 'resume_claim')['ok'] ?? false) === true, 'the first takeover of checkpoint 1');
  $age($e, 600);
  crash_test(coreui_agent_run_reap_stale($pdo, $e['uid'], $e['session']) === 1, 'the resumed worker dies too');
  crash_test(($journal($e, 'resume_check')['reason'] ?? '') === 'checkpoint_already_resumed'
    && ($journal($e, 'resume_claim')['reason'] ?? '') === 'checkpoint_not_resumable'
    && coreui_agent_run_active_snapshot($pdo, $e['uid'], $e['session']) === null,
    'the same checkpoint is not taken over twice (no endless paid retries)');

  // 5. Cancelled, then the worker dies: the run ends as cancelled and is never resumed.
  $d = $setup();
  $w = $spawn($d, ['steps' => [$pageStep]]);
  $connection = $ready($w);
  $cancel = coreui_agent_run_request_cancel($pdo, $d['uid'], $d['session'], $d['run']);
  crash_test($cancel === ['status' => 'running', 'cancel_requested' => true], 'the cancel request reaches the running run');
  $kill($w, $connection);
  $age($d, 60);
  crash_test(coreui_agent_run_reap_stale($pdo, $d['uid'], $d['session']) === 1 && $runRow($d)['status'] === 'cancelled'
    && $runRow($d)['finished_at'] !== null, 'a cancelled run without a worker ends as cancelled within a minute');
  crash_test($taskRow($d)['status'] === 'cancelled' && ($journal($d, 'resume_check')['reason'] ?? '') === 'already_terminal'
    && ($journal($d, 'resume_claim')['reason'] ?? '') === 'run_not_resumable'
    && coreui_agent_run_active_snapshot($pdo, $d['uid'], $d['session']) === null, 'a cancelled run is never resumed');
  crash_test(($actions($d)[1]['state'] ?? '') === 'verified', 'the confirmed file of a cancelled run stays confirmed');

  // 6. Stored receipts in real columns: step numbers sort as numbers, no command or file text is stored.
  $f = $setup();
  $ok = $journal($f, 'claim', [1, $style])['status'] === 'claimed' && $journal($f, 'finish', [1, $style, 'success', 'Datei style.css angelegt.']);
  for ($n = 2; $n <= 9; $n++) {
    $echo = ['tool' => 'prun', 'input' => 'echo ' . $n];
    $ok = $ok && $journal($f, 'claim', [$n, $echo])['status'] === 'claimed' && $journal($f, 'finish', [$n, $echo, 'success', "Befehl: echo\nBeendet mit Exitcode 0 in 0,1 s."]);
  }
  $ok = $ok && $journal($f, 'claim', [10, $test])['status'] === 'claimed' && $journal($f, 'finish', [10, $test, 'success', "Befehl: npm test\nBeendet mit Exitcode 0 in 0,1 s."]);
  $ok = $ok && $journal($f, 'claim', [11, $test])['status'] === 'claimed' && $journal($f, 'finish', [11, $test, 'error', "Befehl: npm test\nBeendet mit Exitcode 1 in 0,1 s."]);
  $open = $journal($f, 'open_checks');
  crash_test($ok && is_array($open) && count($open) === 1 && $open[0]['step'] === 11, 'step 11 comes after step 10: ' . json_encode($open));
  $stored = $pdo->prepare('SELECT a.proof_json, j.evidence_json FROM stu_console_task_actions a JOIN stu_console_task_journal j ON j.run_id=a.run_id WHERE a.user_id IN ('
    . implode(',', array_map('intval', $users)) . ')');
  $stored->execute();
  $text = json_encode($stored->fetchAll());
  crash_test(is_string($text) && !str_contains($text, 'Hallo Welt') && !str_contains($text, 'npm test') && !str_contains($text, 'teal')
    && !str_contains($text, 'Exitcode'), 'the journal holds no command, output or file text');
}

// --- 0.9.22: the project file store's own write ----------------------------------------------------------------
/** A chat in a project, so the file tools write to its files (api/project_file_tools.php, coreui_pftools_project). */
$project = static function (array $ctx) use ($pdo): string {
  $id = bin2hex(random_bytes(16));
  $pdo->prepare("INSERT INTO stu_console_projects (id, user_id, name) VALUES (?, ?, 'Absturzprojekt')")->execute([$id, $ctx['uid']]);
  $pdo->prepare('UPDATE stu_console_sessions SET project_id=? WHERE id=? AND user_id=?')->execute([$id, $ctx['session'], $ctx['uid']]);
  crash_test(coreui_pftools_project($pdo, $ctx['uid'], $ctx['session']) === $id, 'setup: the chat writes to its project');
  return $id;
};
$fileRow = static function (array $ctx, string $projectId, string $path) use ($pdo): ?array {
  return coreui_pfiles_row($pdo, $ctx['uid'], $projectId, $path);
};
$revisions = static function (string $projectId, string $path) use ($pdo): int {
  $q = $pdo->prepare('SELECT COUNT(*) FROM stu_console_project_file_revisions WHERE project_id=? AND path=?');
  $q->execute([$projectId, $path]);
  return (int)$q->fetchColumn();
};
$about = ['tool' => 'pfile_write', 'input' => "about.html\n<p>Ueber uns</p>"];
$aboutSha = hash('sha256', coreui_pftools_file_body('<p>Ueber uns</p>')); // the file tool saves text with its final line break
$storeStep = static fn(array $tool, int $n): array => $tool + ['n' => $n, 'store' => true, 'state' => 'success', 'result' => 'Datei gespeichert.'];

{
  // 7. The worker dies inside the store's own write transaction: MariaDB rolls the file back, the step is settled
  //    as not saved, the run resumes from its confirmed step, and the dead step can never commit later.
  $g = $setup();
  $gp = $project($g);
  $w = $spawn($g, ['steps' => [$storeStep($page, 1), $storeStep($about, 2)], 'hang' => 'store_open']);
  $kill($w, $ready($w));
  $rows = $actions($g);
  crash_test(($rows[1]['state'] ?? '') === 'verified' && ($rows[2]['state'] ?? '') === 'claimed',
    'crash inside the file write: step 1 confirmed, step 2 open');
  $index = $fileRow($g, $gp, 'index.html');
  $first = json_decode((string)($rows[1]['proof_json'] ?? ''), true);
  crash_test(is_array($index) && (int)$index['revision'] === 1 && ($first['file_revision'] ?? 0) === 1
    && ($first['file_sha256'] ?? '') === hash('sha256', coreui_pftools_file_body('<h1>Hallo Welt</h1>'))
    && ($first['file_sha256'] ?? '') === (string)$index['sha256'] && ($first['file_path'] ?? '') === 'index.html',
    'the receipt of step 1 names the revision the store committed for it');
  crash_test($fileRow($g, $gp, 'about.html') === null && $revisions($gp, 'about.html') === 0,
    'the killed write left no file and no revision');
  crash_test(coreui_task_journal_reconcile_store($pdo, $g['uid'], $g['session'], $g['run']) === ['verified' => 0, 'not_saved' => 0]
    && ($actions($g)[2]['state'] ?? '') === 'claimed', 'a run that still looks alive is not settled');
  $age($g, 600);
  coreui_agent_run_reap_stale($pdo, $g['uid'], $g['session']);
  $snapshot = coreui_agent_run_active_snapshot($pdo, $g['uid'], $g['session']);
  $rows = $actions($g);
  $proof = json_decode((string)($rows[2]['proof_json'] ?? ''), true);
  crash_test(($rows[2]['state'] ?? '') === 'error' && ($proof['reconciled'] ?? '') === 'store_not_committed' && ($proof['verified'] ?? null) === false,
    'reopening the chat settles step 2 as not saved: ' . json_encode($rows[2] ?? null));
  $task = $taskRow($g);
  crash_test((int)$task['checkpoint_version'] === 1 && (int)$task['last_step'] === 2 && (int)$task['last_verified_step'] === 1,
    'an unsaved step moves the step number on, not the checkpoint');
  crash_test(($snapshot['id'] ?? '') === $g['run'] && ($snapshot['resume_checkpoint'] ?? 0) === 1,
    'the chat offers the resume from the confirmed step 1');
  $context = $journal($g, 'resume_context');
  crash_test(str_contains($context, 'Schritt 1: pfile_write bestaetigt, Dateirevision 1')
    && str_contains($context, 'Schritt 2: pfile_write nicht gespeichert (Abbruch vor dem Speichern')
    && !str_contains($context, 'Ueber uns'), 'the resumed Core learns that step 2 was not saved, without its text');
  $late = ['uid' => $g['uid'], 'session' => $g['session'], 'run' => $g['run'], 'step' => 2, 'tool' => 'pfile_write',
    'sha256' => coreui_task_journal_tool_sha($about)];
  $refused = '';
  try {
    coreui_pfiles_write($pdo, $g['uid'], $gp, 'about.html', '<p>Ueber uns</p>', 'mara', ['session_id' => $g['session'], 'task_fence' => $late]);
  } catch (RuntimeException $e) {
    $refused = $e->getMessage();
  }
  crash_test($refused === 'task_step_closed' && $fileRow($g, $gp, 'about.html') === null && $revisions($gp, 'about.html') === 0,
    'a late write of the settled step is refused and changes nothing');
  crash_test(coreui_task_journal_reconcile_store($pdo, $g['uid'], $g['session'], $g['run']) === ['verified' => 0, 'not_saved' => 0],
    'settling twice changes nothing');
  crash_test(($journal($g, 'resume_claim')['ok'] ?? false) === true, 'the run is taken over from checkpoint 1');
  $redo = $journal($g, 'claim', [3, $about]);
  crash_test(($redo['status'] ?? '') === 'claimed', 'the resumed worker writes the page again as a new step');
  // Another write of the same request (another tool and input) never goes under the open claim of step 3.
  $other = coreui_pftools_run($pdo, $g['uid'], $g['session'], $style);
  $open3 = $pdo->prepare('SELECT state, proof_kind, proof_json FROM stu_console_task_actions WHERE run_id=? AND step_no=3');
  $open3->execute([$g['run']]);
  $open3 = $open3->fetch() ?: [];
  crash_test(str_starts_with($other, 'Datei style.css angelegt') && ($open3['state'] ?? '') === 'claimed'
    && ($open3['proof_kind'] ?? '') === 'store_fence' && ($open3['proof_json'] ?? null) === null,
    'a write of another tool leaves the open claim untouched');
  $text = coreui_pftools_run($pdo, $g['uid'], $g['session'], $about);
  $receipt = coreui_task_journal_store_receipt($pdo, $g['uid'], $g['session'], $g['run'], 3);
  crash_test(str_starts_with($text, 'Datei about.html angelegt') && ($receipt['file_revision'] ?? 0) === 1
    && ($receipt['file_sha256'] ?? '') === $aboutSha && $journal($g, 'finish', [3, $about, 'success', $text, $receipt]),
    'the new step writes under its own claim: ' . $text);
  crash_test(($actions($g)[3]['state'] ?? '') === 'verified' && $revisions($gp, 'about.html') === 1, 'one file, one revision, no duplicate');
  crash_test(coreui_pftools_run($pdo, $g['uid'], $g['session'], $about) === 'Die Datei about.html hatte diesen Inhalt schon; nichts geaendert.',
    'after its receipt the claim of step 3 is closed for this request too (a repeat is an ordinary write)');

  // 8. The worker dies after the store committed, before its own receipt: the store's receipt confirms the step.
  $h = $setup();
  $hp = $project($h);
  $w = $spawn($h, ['steps' => [$storeStep($page, 1), $storeStep($about, 2)], 'hang' => 'store_done']);
  $kill($w, $ready($w));
  $rows = $actions($h);
  crash_test(($rows[2]['state'] ?? '') === 'claimed' && $revisions($hp, 'about.html') === 1
    && (int)($fileRow($h, $hp, 'about.html')['revision'] ?? 0) === 1, 'crash after the write: the file is saved, the step still open');
  $age($h, 600);
  coreui_agent_run_reap_stale($pdo, $h['uid'], $h['session']);
  crash_test(coreui_task_journal_reconcile_store($pdo, $h['uid'], $h['session'], $h['run']) === ['verified' => 1, 'not_saved' => 0],
    'the store receipt settles step 2 as saved');
  $proof = json_decode((string)($actions($h)[2]['proof_json'] ?? ''), true);
  crash_test(($actions($h)[2]['state'] ?? '') === 'verified' && ($proof['reconciled'] ?? '') === 'store_commit'
    && ($proof['file_path'] ?? '') === 'about.html' && ($proof['file_revision'] ?? 0) === 1 && ($proof['file_sha256'] ?? '') === $aboutSha,
    'the settled receipt names the revision the dead worker committed');
  $safe = $journal($h, 'resume_check');
  crash_test($safe === ['safe' => true, 'last_step' => 2, 'last_verified_step' => 2, 'checkpoint_version' => 2],
    'the saved step is a new checkpoint to resume from: ' . json_encode($safe));
  crash_test(($journal($h, 'claim', [2, $about])['status'] ?? '') === 'existing', 'the saved page is never written again');

  // 9. A write still in flight while the lost run is settled: the settlement waits for it and records what it did.
  $k = $setup();
  $kp = $project($k);
  $w = $spawn($k, ['steps' => [$storeStep($page, 1), $storeStep($about, 2)], 'hang' => 'store_hold']);
  $connection = $ready($w);
  $age($k, 600);
  coreui_agent_run_reap_stale($pdo, $k['uid'], $k['session']);
  crash_test($runRow($k)['status'] === 'interrupted', 'the slow worker counts as lost');
  $r = $spawn($k, ['mode' => 'reconcile']);
  $settler = $ready($r);
  fwrite($workers[$r]['pipes'][0], "GO\n");
  fflush($workers[$r]['pipes'][0]);
  // The settlement's own connection (same account, no PROCESS privilege needed) sits in its locking read.
  $waiting = $pdo->prepare("SELECT COUNT(*) FROM information_schema.PROCESSLIST WHERE ID=? AND COMMAND IN ('Query','Execute') "
    . "AND INFO LIKE '%stu_console_task_actions%' AND INFO LIKE '%FOR UPDATE%' AND TIME_MS>=1000");
  $deadline = microtime(true) + 20;
  do {
    $waiting->execute([$settler]);
    $blocked = (int)$waiting->fetchColumn() === 1;
    if (!$blocked) usleep(100000);
  } while (!$blocked && microtime(true) < $deadline);
  crash_test($blocked && proc_get_status($workers[$r]['proc'])['running'] && $workers[$r]['out'] === '',
    'the settlement waits for the write in flight');
  fwrite($workers[$w]['pipes'][0], "COMMIT\n");
  fflush($workers[$w]['pipes'][0]);
  crash_test($line($w) === 'COMMITTED', 'the slow worker commits its write');
  crash_test(json_decode($line($r), true) === ['verified' => 1, 'not_saved' => 0], 'the settlement records the committed write');
  $proof = json_decode((string)($actions($k)[2]['proof_json'] ?? ''), true);
  crash_test(($proof['reconciled'] ?? '') === 'store_commit' && ($proof['file_sha256'] ?? '') === $aboutSha && $revisions($kp, 'about.html') === 1,
    'step 2 is confirmed with the revision it committed');
  $kill($w, $connection);
}

echo "CoreAI task journal crash: worker killed during a tool, inside the checkpoint, between steps and inside and after a "
  . "project file write; reaper, store settlement, resume, racing reconnects, one-use checkpoint, cancel and finish rule OK "
  . "(MariaDB {$version}, isolated database)\n";
