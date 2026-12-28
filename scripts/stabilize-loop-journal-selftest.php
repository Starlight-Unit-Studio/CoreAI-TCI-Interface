<?php
declare(strict_types=1);
// CoreAI stabilize 0.8.33: the task journal no longer blocks a finished run forever.
//  F1  a step with an 'info' result (no process running, a read that found nothing new, a start the
//      tool did not confirm) has a known outcome; it is never 'uncertain', so DONE and a resume work.
//  F2  library names ("Node.js"), files to delete and old names of renamed files are no deliverables;
//      a run that only searched needs no files; file names match without regard to case.
// Offline: an in-memory journal fake and file-store stubs, no MariaDB, no Ollama, no network.
//   php scripts/stabilize-loop-journal-selftest.php
if (PHP_SAPI !== 'cli') exit(1);
$root = dirname(__DIR__);
require_once $root . '/api/console_task_journal.php';
require_once $root . '/api/console_agent_loop.php';

function slj_test(bool $ok, string $why): void {
  if (!$ok) { fwrite(STDERR, "Stabilize journal FAIL: {$why}\n"); exit(1); }
}

// File-store stubs: a chat workspace that holds index.html and about.html.
$GLOBALS['SLJ_FILES'] = ['index.html', 'about.html'];
function coreui_pfiles_task_files($pdo, $uid, $sid): array {
  return array_map(static fn(string $p): array => ['path'=>$p, 'sha256'=>str_repeat('c', 64)], $GLOBALS['SLJ_FILES']);
}
function coreui_pfiles_path($value): string {
  $path = trim(str_replace('\\', '/', (string)$value), '/');
  if ($path === '' || str_contains($path, '..')) throw new InvalidArgumentException('invalid_path');
  return $path;
}
function coreui_pftools_read_target(string $input): array { return [$input, 1]; }
// The pure marker parsers of project_file_tools.php (that file also loads the real file store).
$pftSource = (string)file_get_contents($root . '/api/project_file_tools.php');
$from = strpos($pftSource, '/** [DATEI: pfad] (pure): the path, or null. */');
$to = strpos($pftSource, '/** The working state of a project called $name, or null. */');
slj_test($from !== false && $to !== false && $to > $from, 'marker parsers found in project_file_tools.php');
if (!defined('COREUI_PPROCS_INPUT_CHARS')) define('COREUI_PPROCS_INPUT_CHARS', 2000);
eval(substr($pftSource, $from, $to - $from));

/** In-memory journal: the statements console_task_journal.php sends, nothing else. */
final class SljStatement extends PDOStatement {
  private array $rows = [];
  private int $changed = 0;
  public function __construct(private SljPDO $db, private string $sql) {}
  public function execute(?array $params = null): bool {
    $p = $params ?? []; $this->rows = []; $this->changed = 0; $db = $this->db;
    if (str_contains($this->sql, 'INSERT IGNORE INTO stu_console_task_journal')) {
      [, $run] = $p;
      if (!isset($db->journal[$run])) {
        $db->journal[$run] = ['run_id'=>$run, 'turn_id'=>23, 'status'=>'running', 'phase'=>'prepare', 'checkpoint_version'=>0,
          'resume_checkpoint_version'=>null, 'last_step'=>0, 'last_verified_step'=>0, 'last_error_code'=>null,
          'requirements_json'=>'[]', 'evidence_json'=>'{}', 'updated_at'=>'now'];
        $this->changed = 1;
      }
    } elseif (str_contains($this->sql, 'INSERT IGNORE INTO stu_console_task_actions')) {
      [$step, $tool, $sha, , $run] = $p; // 0.9.33: the claim's kind is the fourth parameter
      if (!isset($db->actions[$run][$step])) {
        $db->actions[$run][$step] = ['tool_name'=>$tool, 'input_sha256'=>$sha, 'state'=>'claimed'];
        $this->changed = 1;
      }
    } elseif (str_contains($this->sql, 'UPDATE stu_console_task_actions SET')) {
      [$state, , , , $run, , , $step, $toolSha] = $p;
      if (($db->actions[$run][$step]['state'] ?? '') === 'claimed' && $db->actions[$run][$step]['input_sha256'] === $toolSha) {
        $db->actions[$run][$step]['state'] = $state;
        // #374 (0.9.47): the receipt's proof, for the files coreui_task_goals_missing() names.
        if (str_contains($this->sql, 'proof_json=?')) $db->actions[$run][$step]['proof_json'] = (string)$p[3];
        $this->changed = 1;
      }
    } elseif (str_contains($this->sql, 'UPDATE stu_console_task_journal SET phase=')) {
      [$step, $verified, , $run] = $p;
      $db->journal[$run]['last_step'] = max($db->journal[$run]['last_step'], $step);
      $db->journal[$run]['last_verified_step'] = max($db->journal[$run]['last_verified_step'], $verified);
      $db->journal[$run]['checkpoint_version']++;
      $this->changed = 1;
    } elseif (str_contains($this->sql, 'UPDATE stu_console_task_journal SET status=')) {
      [$status, , $error, , $run] = $p;
      $db->journal[$run]['status'] = $status;
      $db->journal[$run]['last_error_code'] = $error;
      $this->changed = 1;
    } elseif (str_contains($this->sql, 'SELECT COUNT(*) AS total')) {
      $rows = array_values($db->actions[$p[0]] ?? []);
      $this->rows = [['total'=>count($rows),
        'verified'=>count(array_filter($rows, static fn(array $r): bool => $r['state'] === 'verified')),
        'pending'=>count(array_filter($rows, static fn(array $r): bool => in_array($r['state'], ['claimed', 'uncertain'], true))),
        'research'=>count(array_filter($rows, static fn(array $r): bool
          => in_array($r['tool_name'], ['web', 'archive', 'skill', 'browse', 'research', 'python', 'image'], true))),
        // #374 (0.9.44): the verified writes and edits of the run, like MariaDB.
        'changed'=>count(array_filter($rows, static fn(array $r): bool
          => $r['state'] === 'verified' && in_array($r['tool_name'], ['pfile_write', 'pfile_edit'], true)))]];
      slj_test(str_contains($this->sql, 'AS changed '), 'the fake sums the columns of the real query');
    } elseif (str_contains($this->sql, 'SELECT step_no,tool_name,input_sha256,state FROM stu_console_task_actions')
        && str_ends_with(rtrim($this->sql), 'ORDER BY step_no')) {
      // #374 (0.8.49): the stored checks and changes of a run, in step order.
      $rows = $db->actions[$p[0]] ?? []; ksort($rows);
      foreach ($rows as $n => $row) {
        if (in_array($row['tool_name'], ['prun', 'pserver_fetch', 'pfile_write', 'pfile_edit'], true))
          $this->rows[] = ['step_no'=>$n, 'tool_name'=>$row['tool_name'], 'input_sha256'=>$row['input_sha256'], 'state'=>$row['state']];
      }
    } elseif (str_contains($this->sql, 'SELECT step_no,proof_json FROM stu_console_task_actions')
        && str_contains($this->sql, "AND state='verified' AND tool_name IN ('pfile_write','pfile_edit') ORDER BY step_no")) {
      // #374 (0.9.44): the verified writes and edits of a run, for coreui_task_goals_missing().
      // #374 (0.9.47): in step order with their proof, for the files they wrote.
      $rows = $db->actions[$p[0]] ?? []; ksort($rows);
      foreach ($rows as $n => $row) {
        if ($row['state'] === 'verified' && in_array($row['tool_name'], ['pfile_write', 'pfile_edit'], true))
          $this->rows[] = ['step_no'=>$n, 'proof_json'=>(string)($row['proof_json'] ?? '')];
      }
    } elseif (str_contains($this->sql, 'JOIN stu_chat_messages m ON m.id=j.turn_id')) {
      // The request turn of the run (coreui_task_goals_source()); the fake stores no plan.
      if (isset($db->journal[$p[0]])) $this->rows = [['turn_id'=>23, 'message'=>$db->request, 'status'=>'running', 'cancel_requested_at'=>null]];
    } elseif (str_contains($this->sql, "state IN ('claimed','uncertain')")) {
      foreach ($db->actions[$p[0]] ?? [] as $n => $row) {
        if (in_array($row['state'], ['claimed', 'uncertain'], true)) { $this->rows = [['step_no'=>$n, 'state'=>$row['state'], 'tool_name'=>$row['tool_name']]]; break; }
      }
    } elseif (str_contains($this->sql, 'FROM stu_console_task_journal')) {
      if (isset($db->journal[$p[0]])) $this->rows = [$db->journal[$p[0]]];
    }
    return true;
  }
  public function fetch(int $mode = PDO::FETCH_DEFAULT, int $cursorOrientation = PDO::FETCH_ORI_NEXT, int $cursorOffset = 0): mixed {
    return array_shift($this->rows) ?? false;
  }
  public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array { $r = $this->rows; $this->rows = []; return $r; }
  public function fetchColumn(int $column = 0): mixed { $r = array_shift($this->rows); return is_array($r) ? reset($r) : false; }
  public function rowCount(): int { return $this->changed; }
}
final class SljPDO extends PDO {
  public array $journal = [], $actions = [];
  public string $request = '';
  private bool $tx = false;
  public function __construct() {}
  public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false { return new SljStatement($this, $query); }
  public function prepare(string $query, array $options = []): PDOStatement|false { return new SljStatement($this, $query); }
  public function inTransaction(): bool { return $this->tx; }
  public function beginTransaction(): bool { $this->tx = true; return true; }
  public function commit(): bool { $this->tx = false; return true; }
  public function rollBack(): bool { $this->tx = false; return true; }
  public function exec(string $statement): int|false { return 1; }
}

/** Runs the loop with the real journal functions on the fake; returns the loop, the db and the events. */
function slj_run(string $goal, array $start, array $replies, callable $result, array $allowed): array {
  static $n = 0;
  $run = str_pad(dechex(++$n), 32, 'a', STR_PAD_LEFT);
  $db = new SljPDO();
  slj_test(coreui_task_journal_begin($db, 7, 'session_demo', $run, 23, 'chat'), 'journal begins');
  $db->journal[$run]['requirements_json'] = json_encode(coreui_task_journal_requirements_from_goal($goal));
  $db->request = $goal;
  $events = [];
  $loop = coreui_agent_loop_run('x', $start, 'BASIS', $allowed, 0,
    static function (string $p) use (&$replies): ?string { return array_shift($replies); },
    $result,
    static function (string $k, string $s, string $t, array $m) use (&$events): void { $events[] = [$k, $s, $t, $m['reason'] ?? '']; },
    static fn(): bool => false, null, null, static fn(): array => [],
    static function (string $e, array $tool, int $step, ?string $res, ?string $state) use ($db, $run): mixed {
      if ($e === 'claim') return coreui_task_journal_claim($db, 7, 'session_demo', $run, $step, $tool);
      if ($e === 'can_finish') return coreui_task_journal_can_finish($db, 7, 'session_demo', $run);
      // #374 (0.9.44): the journal's answers as in api/chat.php (before, these events fell through to finish).
      if ($e === 'goals_missing') return coreui_task_goals_missing($db, 7, 'session_demo', $run);
      if ($e === 'open_goals') return null;
      return coreui_task_journal_finish($db, 7, 'session_demo', $run, $step, $tool, (string)$state, (string)$res);
    }, static fn(string $t): string => $t);
  return ['loop'=>$loop, 'db'=>$db, 'run'=>$run, 'events'=>$events];
}
$project = ['pfile_read', 'pfile_edit', 'pfile_write', 'prun', 'pproc_start', 'pserver_start', 'pproc_output', 'pproc_input', 'pproc_stop', 'pserver_fetch'];
$done = static fn(string $t): string => "[COREUI_TASK_DONE]\n" . $t . "\n[/COREUI_TASK_DONE]";

// --- F1: an info step does not block DONE or a resume -------------------------------------------------
$r = slj_run('Pruefe app.js', ['tool'=>'pproc_stop', 'input'=>'beenden'],
  ['[AUSFUEHREN: node --check app.js]', $done('app.js ist geprueft, Exitcode 0.')],
  static fn(array $t): string => $t['tool'] === 'pproc_stop' ? 'Gerade laeuft kein Prozess in diesem Projekt; nichts beendet.'
    : "Befehl: node --check app.js\nBeendet mit Exitcode 0 in 0,2 s.\n(Keine Ausgabe.)", $project);
slj_test(($r['loop']['outcome'] ?? '') === 'completed' && $r['loop']['out'] === 'app.js ist geprueft, Exitcode 0.',
  'F1: pproc_stop (info) then prun (success) then DONE completes: ' . json_encode($r['loop']));
slj_test(($r['db']->actions[$r['run']][1]['state'] ?? '') === 'verified' && ($r['db']->actions[$r['run']][2]['state'] ?? '') === 'verified',
  'F1: a stop with nothing running is a known, verified receipt, not uncertain');
coreui_task_journal_sync($r['db'], 7, 'session_demo', $r['run'], 'interrupted', 'worker_lost');
slj_test((coreui_task_journal_resume_check($r['db'], 7, 'session_demo', $r['run'])['safe'] ?? false) === true,
  'F1: an earlier info step no longer forbids the resume');
// A server start whose HTTP check failed is an unconfirmed start (error), a later page check proves it.
$r = slj_run('Starte den Server', ['tool'=>'pserver_start', 'input'=>'8000 python -m http.server 8000'],
  ['[SERVER_ABRUF: /]', $done('Der Server antwortet mit HTTP 200.')],
  static fn(array $t): string => $t['tool'] === 'pserver_start'
    ? "Prozess: python -m http.server 8000 (Port 8000)\nLäuft.\n(Noch keine Ausgabe.)\nProzess-ID: 3\nHTTP-Pruefung GET / fehlgeschlagen (server_unreachable). Serverprozess nicht als HTTP-bereit bestaetigt; pruefe Ausgabe und Port."
    : "GET /: HTTP 200 (text/html)\n--- Inhalt ---\n<h1>ok</h1>", $project);
slj_test(($r['loop']['outcome'] ?? '') === 'completed' && ($r['db']->actions[$r['run']][1]['state'] ?? '') === 'error',
  'F1: an unconfirmed server start does not stay pending; the later HTTP 200 completes the run: ' . json_encode($r['loop']));
foreach ([['pfile_read', 'info', 'verified'], ['pproc_output', 'info', 'verified'], ['web', 'info', 'verified'],
    ['pproc_start', 'info', 'error'], ['prun', 'success', 'verified'], ['prun', 'error', 'error']] as [$kind, $state, $want]) {
  slj_test(coreui_task_journal_proof_state(['tool'=>$kind, 'input'=>'x'], $state, 'Ergebnis') === $want,
    "F1: journal state of {$kind}/{$state} is {$want}");
}

// --- F2: no impossible deliverables ---------------------------------------------------------------
foreach (['Baue eine Seite mit Node.js' => [], 'Was ist neu in Node.js 24? Bitte kurz recherchieren.' => [],
    'Erstelle eine Seite mit Three.js, Chart.js, Vue.js und Next.js in app.js' => ['app.js'],
    'Benenne app.js in main.js um' => ['main.js'], 'Loesche alt.html' => [], 'Lösche alt.html und erstelle neu.html' => ['neu.html'],
    'Bitte index.html und about.html erstellen.' => ['index.html', 'about.html'], 'Erklaere mir app.js' => [],
    // Review 0.8.34: lists after a request, a name at the end of a sentence, "brauche".
    "Erstelle folgende Dateien:\n- index.html\n- style.css\n- app.js" => ['index.html', 'style.css', 'app.js'],
    'Erstelle eine Webseite mit index.html, style.css und app.js.' => ['index.html', 'style.css', 'app.js'],
    'Ich brauche eine Landingpage: index.html und style.css.' => ['index.html', 'style.css'],
    'Baue mir ein Spiel. Dateien: index.html, game.js, style.css' => ['index.html', 'game.js', 'style.css'],
    "Erstelle eine Seite.\nindex.html\nstyle.css" => ['index.html', 'style.css'],
    "Create these files:\n* index.html\n* main.js" => ['index.html', 'main.js'],
    "Erstelle folgende Dateien:\n1. index.html\n2. app.js" => ['index.html', 'app.js'],
    "Lösche folgende Dateien:\n- alt.html\n- alt.css" => [],
    'Erstelle index.html. Die Daten stehen in data.json.' => ['index.html'],
    "Erstelle index.html.\nErklaere mir dann app.js" => ['index.html']] as $goal => $want) {
  slj_test(array_column(coreui_task_journal_requirements_from_goal($goal), 'path') === $want,
    'F2: deliverables of "' . $goal . '": ' . json_encode(coreui_task_journal_requirements_from_goal($goal)));
}
// A plain web research in a chat with a workspace; an older requirement names "node.js".
$db = new SljPDO(); $run = str_repeat('b', 32);
coreui_task_journal_begin($db, 7, 'session_demo', $run, 23, 'chat');
$db->journal[$run]['requirements_json'] = json_encode([['kind'=>'file', 'path'=>'node.js', 'origin'=>'user_turn']]);
$web = ['tool'=>'web', 'input'=>'Node.js 24 neu'];
coreui_task_journal_claim($db, 7, 'session_demo', $run, 1, $web);
coreui_task_journal_finish($db, 7, 'session_demo', $run, 1, $web, 'success', "1. Node.js 24\n   https://nodejs.org");
slj_test(coreui_task_journal_can_finish($db, 7, 'session_demo', $run),
  'F2: a run that only searched needs no project files, even if an old requirement names one');
$read = ['tool'=>'pfile_read', 'input'=>'index.html'];
coreui_task_journal_claim($db, 7, 'session_demo', $run, 2, $read);
coreui_task_journal_finish($db, 7, 'session_demo', $run, 2, $read, 'success', 'Datei index.html');
slj_test(!coreui_task_journal_can_finish($db, 7, 'session_demo', $run),
  'F2: a project run still needs its named deliverable (node.js is missing)');
$db->journal[$run]['requirements_json'] = json_encode([['kind'=>'file', 'path'=>'Index.html', 'origin'=>'user_turn']]);
slj_test(coreui_task_journal_can_finish($db, 7, 'session_demo', $run), 'F2: "Index.html" in the request matches the saved index.html');

// --- #374 (0.8.49): open checks with the real journal --------------------------------------------------
$runs = [];
$checks = static function (array $t) use (&$runs): string {
  if ($t['tool'] !== 'prun') return 'Datei app.js angelegt (Stand 1, 40 Bytes).';
  $runs[$t['input']] = ($runs[$t['input']] ?? 0) + 1;
  $code = $t['input'] === 'npm test' && $runs[$t['input']] === 1 ? 1 : 0;
  return "Befehl: {$t['input']}\nBeendet mit Exitcode {$code} in 0,2 s.";
};
$r = slj_run('Bitte die Tests reparieren', ['tool'=>'pfile_write', 'input'=>"app.js\nlet a = 1;"],
  ['[AUSFUEHREN: npm test]', '[AUSFUEHREN: ls]', $done('Alles bestanden.'), '[AUSFUEHREN: npm test]', $done('npm test bestanden.')],
  $checks, $project);
// #374 (0.9.44): the run wrote app.js, so after the rerun it still needs its registered goals: it is not completed and
// the answer names the missing plan (task-goals-selftest.php checks the request for the plan and a run finishing with one).
slj_test(($r['loop']['outcome'] ?? '') !== 'completed'
    && str_starts_with((string)$r['loop']['out'], "npm test bestanden.\n\nIch habe in diesem Auftrag Projektdateien geändert, aber keine Auftragsziele festgelegt")
    && ($r['db']->actions[$r['run']][2]['state'] ?? '') === 'error' && ($r['db']->actions[$r['run']][4]['state'] ?? '') === 'verified'
    && coreui_task_journal_open_checks($r['db'], 7, 'session_demo', $r['run']) === []
    && !coreui_task_journal_can_finish($r['db'], 7, 'session_demo', $r['run'])
    // #374 (0.9.47): with the files of its verified writes; this fake's write receipt names no file, so there are none.
    && coreui_task_goals_missing($r['db'], 7, 'session_demo', $r['run']) === ['parts'=>[['id'=>'T1', 'text'=>'Bitte die Tests reparieren']], 'files'=>[]],
  '#374: the follow-up reruns the failed test; the run that changed a file still needs its plan: ' . json_encode($r['loop']));
// A resumed run: the failed test is only in the stored receipts (steps 1 and 2 before the restart). The resumed
// loop sees only its own passing step; the journal still refuses to finish.
$db = new SljPDO(); $run = str_repeat('f', 32);
coreui_task_journal_begin($db, 7, 'session_demo', $run, 23, 'chat');
$before = [[1, ['tool'=>'pfile_write', 'input'=>"app.js\nlet a = 1;"], 'success', 'Datei app.js angelegt (Stand 1, 40 Bytes).'],
  [2, ['tool'=>'prun', 'input'=>'npm test'], 'error', "Befehl: npm test\nBeendet mit Exitcode 1 in 0,2 s."]];
foreach ($before as [$n, $t, $st, $res]) {
  coreui_task_journal_claim($db, 7, 'session_demo', $run, $n, $t);
  coreui_task_journal_finish($db, 7, 'session_demo', $run, $n, $t, $st, $res);
}
$resumed = coreui_agent_loop_run('x', ['tool'=>'prun', 'input'=>'ls'], 'BASIS', $project, 2,
  static fn(string $p): ?string => $done('Alles bestanden.'),
  static fn(array $t): string => "Befehl: ls\nBeendet mit Exitcode 0 in 0,1 s.",
  static function (string $k, string $s, string $t, array $m): void {}, static fn(): bool => false, null, null, static fn(): array => [],
  static function (string $e, array $tool, int $step, ?string $res, ?string $state) use ($db, $run): mixed {
    if ($e === 'claim') return coreui_task_journal_claim($db, 7, 'session_demo', $run, $step, $tool);
    if ($e === 'can_finish') return coreui_task_journal_can_finish($db, 7, 'session_demo', $run);
    return coreui_task_journal_finish($db, 7, 'session_demo', $run, $step, $tool, (string)$state, (string)$res);
  }, static fn(string $t): string => $t);
$stored = coreui_task_journal_open_checks($db, 7, 'session_demo', $run);
slj_test(($resumed['outcome'] ?? '') === 'interrupted' && ($resumed['reason'] ?? '') === 'task_completion_unverified'
    && is_array($stored) && count($stored) === 1 && $stored[0]['step'] === 2,
  '#374: a check that failed before a restart keeps the resumed run open: ' . json_encode($resumed));

echo "CoreAI stabilize journal: info steps and impossible deliverables no longer block a finished run, open checks, a plan for a run that changed files OK\n";
