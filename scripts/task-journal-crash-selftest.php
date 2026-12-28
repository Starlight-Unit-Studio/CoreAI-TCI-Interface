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
// 0.9.23: also workers killed inside the answer's own insert transaction and right after it: the receipt saved
// with the answer ends the run as the worker would have (completed, or interrupted as an open task), from the
// time the answer was saved, and a turn with a saved answer is never offered for a resume. A lock wait timeout of
// the receipt keeps the saved answer; a deadlock fails the save as a whole.
// 0.9.24: also workers killed during their Core call (the real call of api/chat.php against a fake Core of the test):
// the Core's connection ends with the worker, the next call gets the model at once and ends the killed call's queue
// ticket, a killed waiter holds up no call behind it, no account deletion waits for a dead call, and a cancel ends the
// call within seconds. A Core call is no side effect: the run resumes from its confirmed step.
// 0.9.28: also workers killed in a plan step (the plan store's own fenced versions) after its drafts, after its
// complete version and inside a version's transaction, a version still in flight while the lost run is settled, a
// late version of a settled step, and a build claim without a writer job (settled as not built since 0.9.39).
// 0.9.38: also workers killed right after they handed a step to a browser task (the real ember_browse_consume_request)
// or to a Deep Research plan (the real coreui_dr_create), before they ended their own part: the run waits for its browser
// task as its worker would have, and a research plan that was never shown is withdrawn; the step is then settled from
// its job's record.
// 0.9.39: also workers killed inside and right after queueing a project build's writer job (the real queue of
// api/console_artifact_store.php under the build claim): a queued job is withdrawn, a running one keeps the step open
// up to the limit, and a finished one is settled from its job and its checked files and never built again.
// 0.9.40: also a sandbox worker lost together with the chat's worker while the command runs: the run store's own rule
// ends the run (worker_lost, or no_worker for a run nobody took) and its step is settled from that record with the
// reason, as a restarted sandbox worker's own end of the run (worker_restart) is.
if (PHP_SAPI !== 'cli') exit(1);
$root = dirname(__DIR__);
require_once $root . '/api/console_agent_runs.php';
// 0.9.22: the real file tools and project store, for the workers that die inside a file write.
require_once $root . '/api/project_file_tools.php';
// 0.9.28: the real plan store, for the workers that die inside a plan step.
require_once $root . '/api/console_plan_store.php';
// 0.9.36: the real job queue, for the workers that die inside a Python step.
require_once $root . '/api/console_artifact_store.php';
// 0.9.37: the real image store, for the workers that die inside an image step.
require_once $root . '/api/image_gen.php';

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

// --- Fake Core --------------------------------------------------------------------------------------------------
// 0.9.24: a local stand-in for Ollama, started by the test below on a free port of 127.0.0.1. It answers /api/ps and
// /api/show at once and holds every /api/chat call until the test says ANSWER (AUTO: also every later call at once;
// HOLD: hold again). It reports each call (CALL_IN n) and each held call whose client closed the connection
// (CALL_GONE n): Ollama notices such a client the same way and stops working on its request.
if (($argv[1] ?? '') === '--fake-core') {
  $server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
  if ($server === false) exit(2);
  $name = (string)stream_socket_get_name($server, false);
  echo 'PORT ' . substr($name, (int)strrpos($name, ':') + 1) . "\n";
  fflush(STDOUT);
  $reply = static function ($client, string $body): void {
    @fwrite($client, "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\nContent-Length: " . strlen($body)
      . "\r\nConnection: close\r\n\r\n" . $body);
    @fclose($client);
  };
  $answer = '{"model":"coreai-crash-test:selftest","message":{"role":"assistant","content":"Hallo zurueck"},'
    . '"done":true,"done_reason":"stop","eval_count":3,"prompt_eval_count":5}';
  $clients = [];
  $buffers = [];
  $continued = [];
  $held = [];
  $next = 0;
  $auto = false;
  while (true) {
    $read = array_merge([$server, STDIN], array_values($clients));
    $none = null;
    if (@stream_select($read, $none, $none, 1) === false) exit(3);
    foreach ($read as $stream) {
      if ($stream === $server) {
        $client = @stream_socket_accept($server, 0);
        if ($client !== false) {
          $clients[++$next] = $client;
          $buffers[$next] = '';
        }
        continue;
      }
      if ($stream === STDIN) {
        $command = fgets(STDIN);
        if ($command === false) exit(0); // the test is gone
        $command = trim($command);
        if ($command === 'ANSWER' || $command === 'AUTO') {
          foreach (array_keys($held) as $id) {
            $reply($clients[$id], $answer);
            unset($clients[$id], $buffers[$id], $held[$id]);
          }
        }
        if ($command === 'AUTO') $auto = true;
        if ($command === 'HOLD') $auto = false;
        continue;
      }
      $id = array_search($stream, $clients, true);
      if ($id === false) continue;
      $chunk = (string)@fread($stream, 65536);
      if ($chunk === '' && feof($stream)) {
        if (isset($held[$id])) {
          echo "CALL_GONE {$id}\n";
          fflush(STDOUT);
        }
        @fclose($stream);
        unset($clients[$id], $buffers[$id], $held[$id]);
        continue;
      }
      if (isset($held[$id])) continue;
      $buffers[$id] .= $chunk;
      $end = strpos($buffers[$id], "\r\n\r\n");
      if ($end === false) continue;
      $head = substr($buffers[$id], 0, $end);
      if (!isset($continued[$id]) && stripos($head, 'expect: 100-continue') !== false) {
        @fwrite($stream, "HTTP/1.1 100 Continue\r\n\r\n"); // curl waits for this before a larger body
        $continued[$id] = true;
      }
      $length = preg_match('/^content-length:\s*(\d+)/mi', $head, $m) === 1 ? (int)$m[1] : 0;
      if (strlen($buffers[$id]) - $end - 4 < $length) continue;
      $path = preg_match('~^\S+ (\S+)~', $head, $m) === 1 ? $m[1] : '';
      if ($path === '/api/chat') {
        echo "CALL_IN {$id}\n";
        fflush(STDOUT);
        if ($auto) {
          $reply($stream, $answer);
          unset($clients[$id], $buffers[$id]);
        } else {
          $held[$id] = true;
        }
        continue;
      }
      $reply($stream, $path === '/api/ps' ? '{"models":[]}' : '{}');
      unset($clients[$id], $buffers[$id]);
    }
  }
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
  if (in_array($spec['mode'] ?? '', ['race', 'reconcile', 'reap'], true)) {
    echo "READY {$connection}\n";
    fflush(STDOUT);
    if (trim((string)fgets(STDIN)) !== 'GO') exit(3);
    // 0.9.35: 'reap' is the lost-run reaper of a reopened chat, in a connection of its own.
    echo json_encode(match ($spec['mode']) {
      'race' => coreui_task_journal_resume_claim($pdo, $uid, $session, $run),
      'reap' => coreui_agent_run_reap_stale($pdo, $uid, $session),
      default => coreui_task_journal_reconcile_store($pdo, $uid, $session, $run),
    }) . "\n";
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
    if (!empty($step['plan'])) {
      // 0.9.28: the plan store (api/console_plan_store.php) writes each version under the claim's fence.
      $versions = array_values((array)$step['plan']);
      foreach ($versions as $j => $markdown) {
        if ($last && $j === array_key_last($versions) && in_array($hang, ['plan_open', 'plan_hold'], true)) {
          $pdo->beginTransaction(); // the last version is written, not committed
        }
        coreui_plan_save($pdo, $uid, $session, (int)$spec['turn'], (string)$markdown);
      }
      if ($last && $hang === 'plan_hold') {
        echo "READY {$connection}\n";
        fflush(STDOUT);
        if (trim((string)fgets(STDIN)) !== 'COMMIT') exit(3);
        $pdo->commit();
        echo "COMMITTED\n";
        fflush(STDOUT);
        fgets(STDIN);
        exit(4);
      }
      if ($last && in_array($hang, ['plan_open', 'plan_saved'], true)) break; // dies before the step's receipt
      $receipt = coreui_task_journal_plan_receipt($pdo, $uid, $session, $run, (int)$step['n']);
      if ($receipt === null) { echo 'STEP_FAILED plan ' . (int)$step['n'] . "\n"; exit(2); }
      $actual = ['artifact_kind' => 'plan', 'plan_stop' => 'completed'] + $receipt;
    }
    if (!empty($step['vcs'])) {
      // 0.9.34: the real version tool (api/project_file_tools.php) saves, creates, switches or merges under the claim, in
      // the version store's own transaction (a savepoint of the worker's open transaction for vcs_open and vcs_hold).
      if ($last && in_array($hang, ['vcs_open', 'vcs_hold'], true)) $pdo->beginTransaction(); // the change is not committed
      $text = coreui_pftools_run($pdo, $uid, $session, $tool);
      if (!str_starts_with($text, (string)$step['expect'])) { echo 'STEP_FAILED vcs ' . (int)$step['n'] . ' ' . substr($text, 0, 160) . "\n"; exit(2); }
      if ($last && $hang === 'vcs_hold') {
        echo "READY {$connection}\n";
        fflush(STDOUT);
        if (trim((string)fgets(STDIN)) !== 'COMMIT') exit(3);
        $pdo->commit();
        echo "COMMITTED\n";
        fflush(STDOUT);
        fgets(STDIN);
        exit(4);
      }
      if ($last && in_array($hang, ['vcs_open', 'vcs_done'], true)) break; // dies before the step's receipt
    }
    if (!empty($step['goals'])) {
      // 0.9.35: the real goals store (api/console_task_goals_store.php) saves the run's goals under the claim's fence,
      // in its own transaction (a savepoint of the worker's open transaction for goals_open and goals_hold).
      if ($last && in_array($hang, ['goals_open', 'goals_hold'], true)) $pdo->beginTransaction(); // the goals are not committed
      coreui_task_goals_save($pdo, $uid, $session, $run, (array)json_decode((string)$step['input'], true),
        ['pfile_read', 'prun', 'pserver_fetch'], coreui_task_journal_goals_fence($uid, $session, $tool));
      if ($last && $hang === 'goals_hold') {
        echo "READY {$connection}\n";
        fflush(STDOUT);
        if (trim((string)fgets(STDIN)) !== 'COMMIT') exit(3);
        $pdo->commit();
        echo "COMMITTED\n";
        fflush(STDOUT);
        fgets(STDIN);
        exit(4);
      }
      if ($last && in_array($hang, ['goals_open', 'goals_done'], true)) break; // dies before the step's receipt
    }
    if (!empty($step['py'])) {
      // 0.9.36: the real job queue (api/console_artifact_store.php) queues the step's Python job under the claim's fence, in
      // its own transaction (a savepoint of the worker's open transaction for py_open and py_hold). The test is the
      // Python worker: it takes and finishes the job itself.
      if ($last && in_array($hang, ['py_open', 'py_hold'], true)) $pdo->beginTransaction(); // the job is not committed
      coreui_console_py_enqueue($pdo, (string)$step['input'], $uid, $session, (int)$spec['turn'], 0,
        coreui_task_journal_py_fence($uid, $session, $tool));
      if ($last && $hang === 'py_hold') {
        echo "READY {$connection}\n";
        fflush(STDOUT);
        if (trim((string)fgets(STDIN)) !== 'COMMIT') exit(3);
        $pdo->commit();
        echo "COMMITTED\n";
        fflush(STDOUT);
        fgets(STDIN);
        exit(4);
      }
      if ($last && in_array($hang, ['py_open', 'py_done'], true)) break; // dies before the step's receipt
    }
    if (!empty($step['build'])) {
      // 0.9.39: the build step. Its requested file names go on the claim's fence (as api/console_native_tools.php does),
      // then the real job queue queues the project writer's job under it in its own transaction (a savepoint of the
      // worker's open transaction for build_open and build_hold). The test is the Python worker: it takes the job,
      // writes the files and finishes it itself.
      if (!coreui_task_journal_build_request($uid, $session, $tool, (array)$step['requested'])) {
        echo 'STEP_FAILED build ' . (int)$step['n'] . "\n";
        exit(2);
      }
      if ($last && in_array($hang, ['build_open', 'build_hold'], true)) $pdo->beginTransaction(); // the job is not committed
      coreui_console_py_enqueue($pdo, 'print("projekt.zip")', $uid, $session, (int)$spec['turn'], 0,
        coreui_task_journal_build_fence($uid, $session, $tool));
      if ($last && $hang === 'build_hold') {
        echo "READY {$connection}\n";
        fflush(STDOUT);
        if (trim((string)fgets(STDIN)) !== 'COMMIT') exit(3);
        $pdo->commit();
        echo "COMMITTED\n";
        fflush(STDOUT);
        fgets(STDIN);
        exit(4);
      }
      if ($last && in_array($hang, ['build_open', 'build_done'], true)) break; // dies before the step's receipt
    }
    if (!empty($step['img'])) {
      // 0.9.37: the real image store (api/image_gen.php) keeps the step's images under the claim's fence, each in its own
      // transaction (a savepoint of the worker's open transaction for the last image of img_open and img_hold). The test
      // is the image service: it hands the store finished bytes.
      if (!defined('COREUI_IMAGE_DIR')) define('COREUI_IMAGE_DIR', (string)$spec['image_dir']);
      $fence = coreui_task_journal_image_fence($uid, $session, $tool, (int)$step['requested']);
      $count = (int)$step['count'];
      $madeHere = [];
      for ($k = 1; $k <= $count; $k++) {
        if ($last && $k === $count && in_array($hang, ['img_open', 'img_hold'], true)) $pdo->beginTransaction(); // not committed
        $kept = coreui_image_store($pdo, $uid, '', "\x89PNG\r\n\x1a\nBild {$k} {$session}", ['prompt' => 'Logo'], $fence);
        if (empty($kept['ok'])) { echo 'STEP_FAILED img ' . (int)$step['n'] . ' ' . json_encode($kept) . "\n"; exit(2); }
        $madeHere[] = $kept;
      }
      if ($last && $hang === 'img_hold') {
        echo "READY {$connection}\n";
        fflush(STDOUT);
        if (trim((string)fgets(STDIN)) !== 'COMMIT') exit(3);
        $pdo->commit();
        echo "COMMITTED\n";
        fflush(STDOUT);
        fgets(STDIN);
        exit(4);
      }
      if ($last && in_array($hang, ['img_open', 'img_done'], true)) break; // dies before the step's receipt
      $actual = coreui_image_step_result(['requested' => (int)$step['requested'], 'made' => $madeHere, 'text' => ''],
        array_column($madeHere, 'uuid'))['proof'];
    }
    if (!empty($step['proc'])) {
      // 0.9.33: the real process tool (api/project_file_tools.php) starts its process under the claim; the worker dies
      // while it waits for the sandbox to take the process (its first wait), before the step's receipt.
      $text = coreui_pftools_run($pdo, $uid, $session, $tool, static function () use ($connection): void {
        echo "READY {$connection}\n";
        fflush(STDOUT);
        fgets(STDIN); // blocks until SIGKILL
        exit(4);
      });
      echo 'STEP_FAILED proc ' . (int)$step['n'] . ' ' . substr($text, 0, 160) . "\n";
      exit(2);
    }
    $done = coreui_task_journal_finish($pdo, $uid, $session, $run, (int)$step['n'], $tool,
      (string)$step['state'], (string)$step['result'], $actual);
    if (!$done) { echo 'STEP_FAILED finish ' . (int)$step['n'] . "\n"; exit(2); }
    if (!$pdo->inTransaction()) coreui_agent_run_heartbeat($pdo, $uid, $session, $run);
  }
  if (in_array($hang, ['browse_handed', 'research_handed'], true)) {
    // 0.9.38: the hand-off of api/console_stream.php: the real ember_browse_consume_request (job, binding and claim in one
    // transaction, coreui_task_jobs_bind), or the plan turn's real coreui_dr_create. The worker dies before it attaches the
    // browser task to its run and waits for it, or before the research plan's reply is saved.
    if (!defined('STU_CHAT_LIB')) define('STU_CHAT_LIB', 1);
    require_once $root . '/api/chat.php';
    require_once $root . '/api/deep_research_store.php';
    $GLOBALS['COREUI_WORK_CONTEXT'] = ['agent_run_id' => $run, 'user_id' => $uid, 'session_id' => $session];
    if ($hang === 'browse_handed') {
      $GLOBALS['STU_EMBER_BROWSE_REQUEST'] = (string)$spec['goal'];
      if (!ember_browse_consume_request($pdo, 'console', $uid, $session, (int)$spec['turn'])) { echo "STEP_FAILED browse\n"; exit(2); }
    } elseif (coreui_dr_create($pdo, $uid, $session, (string)$spec['goal'],
        ['title' => 'Cafes im Vergleich', 'steps' => ['Quellen suchen', 'Angebote vergleichen']]) <= 0) {
      echo "STEP_FAILED research\n";
      exit(2);
    }
  }
  if ($hang === 'core_call') {
    // 0.9.24: the real Core call of api/chat.php (model queue, transfer, cancel check, heartbeat) against the test's
    // fake Core. The model lock gets a namespace of its own: MariaDB's named locks belong to the whole server, the
    // host's own Core lock too. The host's api/config.local.php defines both again (muted warnings); the test's
    // values stay, which is checked before the call.
    if (!defined('STU_CHAT_LIB')) define('STU_CHAT_LIB', 1);
    define('STU_EMBER_LOCK_NAMESPACE', (string)$spec['namespace']);
    define('STU_EMBER_OLLAMA_URL', 'http://127.0.0.1:' . (int)$spec['core_port'] . '/api/chat');
    define('STU_EMBER_CACHE_DIR', (string)$spec['cache']);
    $level = error_reporting(E_ALL & ~E_WARNING);
    require_once $root . '/api/chat.php';
    error_reporting($level);
    if (ember_lock_name('global_ollama') !== $spec['namespace'] . ':global_ollama' || ember_url() !== STU_EMBER_OLLAMA_URL
        || ember_cache_dir() !== (string)$spec['cache']) {
      echo "STEP_FAILED isolation\n";
      exit(2);
    }
    $GLOBALS['COREUI_WORK_CONTEXT'] = ['agent_run_id' => $run, 'user_id' => $uid, 'session_id' => $session];
    $GLOBALS['COREUI_WORK_PDO'] = $pdo;
    echo "CALL {$connection}\n";
    fflush(STDOUT);
    $text = ember_call_ollama('coreai-crash-test:selftest', 'Du bist ein Test.', 'Sag Hallo.', 60,
      ['__skills' => 'none', '__suppress_fail_log' => true], null, false, false);
    echo 'ANSWERED ' . json_encode(['text' => $text, 'err' => (string)($GLOBALS['STU_EMBER_LAST_CALL']['err'] ?? '')]) . "\n";
    fflush(STDOUT);
    fgets(STDIN); // blocks until SIGKILL
    exit(4);
  }
  if (in_array($hang, ['answer_open', 'answer_saved', 'answer_blocked'], true)) {
    // 0.9.23: the answer save of api/console_stream.php: the real ember_insert, with the run's receipt in its transaction.
    if (!defined('STU_CHAT_LIB')) define('STU_CHAT_LIB', 1);
    require_once $root . '/api/chat.php';
    $incomplete = !empty($spec['incomplete']);
    $reason = (string)($spec['reason'] ?? ''); // 0.9.25: the class of a failed Core call
    // answer_blocked: the run row is locked elsewhere, so the receipt waits; the test decides how that ends.
    if (!empty($spec['lock_wait'])) $pdo->exec('SET SESSION innodb_lock_wait_timeout=' . (int)$spec['lock_wait']);
    $bound = null;
    try {
      $saved = ember_insert($pdo, (string)$spec['answer'], 'console', null, $uid, $session, (int)$spec['turn'],
        static function (PDO $db, int $messageId) use ($uid, $session, $run, $incomplete, $reason, $hang, $connection, &$bound): void {
          if ($hang === 'answer_blocked') {
            echo "ANSWER {$messageId} {$connection}\n";
            fflush(STDOUT);
            $bound = coreui_agent_run_answer_receipt($db, $uid, $session, $run, $messageId, $incomplete);
            return;
          }
          if (!coreui_agent_run_answer_receipt($db, $uid, $session, $run, $messageId, $incomplete, $reason)) { echo "STEP_FAILED receipt\n"; exit(2); }
          if ($hang !== 'answer_open') return;
          echo "READY {$connection}\n"; // the answer and its receipt are written, not committed: the worker dies here
          fflush(STDOUT);
          fgets(STDIN);
          exit(4);
        });
    } catch (PDOException $e) {
      if ($hang !== 'answer_blocked') throw $e;
      echo 'THROWN ' . (string)($e->errorInfo[1] ?? $e->getCode()) . "\n"; // MariaDB's own code: 1213 deadlock, 1205 timeout
      exit(0);
    }
    if ($hang === 'answer_blocked') { echo 'SAVED ' . $saved . ' ' . ($bound ? 'bound' : 'unbound') . "\n"; exit(0); }
    if ($saved <= 0) { echo "STEP_FAILED answer\n"; exit(2); }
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
// 0.9.29: with the verified results of the run's browser and research jobs between the receipts and the protocol.
$prompt = strpos($stream, '$promptMessage .= "\n\n" . $receiptContext . $asyncHandoff . coreui_task_protocol_prompt();');
crash_test($check !== false && $claim !== false && $prompt !== false && $check < $claim && $claim < $prompt,
  'a reconnect checks, then takes the run over, and only then asks the Core');
// 0.9.22: the project store's own write.
$store = $read('api/project_files_store.php');
$tools = $read('api/project_file_tools.php');
$chat = $read('api/chat.php');
crash_test(str_contains($journalSource, "const COREUI_TASK_JOURNAL_STORE_TOOLS = ['pfile_write','pfile_edit'];")
  && str_contains($journalSource, "\"SELECT j.run_id,j.user_id,j.session_id,?,?,?,'claimed',? \"")
  && str_contains($journalSource, "\$claimKind=\$fenced ? 'store_fence' : (\$planFenced ? 'plan_fence' : (\$runFenced ? 'run_fence'\n"
    . "    : (\$procFenced ? 'proc_fence' : (\$vcsFenced ? 'vcs_fence' : (\$goalsFenced ? 'goals_fence'\n"
    . "    : (\$pyFenced ? 'py_fence' : (\$imageFenced ? 'image_fence' : (\$buildFenced ? 'build_fence'\n"
    . "    : (\$readClaim ? 'read_claim' : null)))))))));")
  && str_contains($journalSource, '$insert->execute([$step,$tool[\'tool\'],$hash,$claimKind,$run,$uid,$session]);'),
  'a file step is claimed as fenced (0.9.28: a plan step too; 0.9.30: a sandbox command too; 0.9.33: a process step '
  . 'too, and a reading step is marked; 0.9.34: a version step too; 0.9.35: the goals step too; 0.9.36: a Python step too; '
  . '0.9.37: an image step too; 0.9.39: a build step too)');
// 0.9.33: the process store starts, sends and stops under the claim of exactly that step.
$procs = $read('api/project_procs_store.php');
crash_test(str_contains($journalSource, "const COREUI_TASK_JOURNAL_PROC_TOOLS = ['pproc_start','pserver_start','pproc_input','pproc_stop'];")
  // 0.9.35: the reads outside the project are settled reads too.
  && str_contains($journalSource, "const COREUI_TASK_JOURNAL_SETTLED_READS = ['pfile_read','pproc_output','pserver_fetch','web','archive','skill','document'];")
  && str_contains($journalSource, "AND step_no=? AND tool_name=? AND input_sha256=? AND state='claimed' AND proof_kind='proc_fence' FOR UPDATE\");")
  && str_contains($journalSource, "\"AND state='claimed' AND proof_kind='proc_fence'\");"),
  'only an open process claim takes a start, an input line or a stop, and only once');
$lockAt = strpos($procs, '    coreui_task_journal_proc_lock($pdo, $fence);');
$effectAt = strpos($procs, '    $done = $effect();');
$commitAt = strpos($procs, '    coreui_task_journal_proc_commit($pdo, $fence, (string)$done[\'project_id\'], (int)$done[\'proc_id\'], $action,');
crash_test($lockAt !== false && $effectAt !== false && $commitAt !== false && $lockAt < $effectAt && $effectAt < $commitAt
  && substr_count($procs, 'coreui_pprocs_fenced($pdo, $uid, $fence, ') === 3
  && str_contains($procs, "coreui_pprocs_fenced(\$pdo, \$uid, \$fence, 'start', static function ()")
  && str_contains($procs, "coreui_pprocs_fenced(\$pdo, \$uid, \$fence, 'input', static function ()")
  && str_contains($procs, "coreui_pprocs_fenced(\$pdo, \$uid, \$fence, 'stop', static function ()"),
  'the process store locks the claim, does the start, input or stop and records it on the claim, in one transaction');
crash_test(str_contains($tools, '$fence = function_exists(\'coreui_task_journal_proc_fence\') ? coreui_task_journal_proc_fence($uid, $sessionId, $tool) : null;')
  && str_contains($tools, "coreui_pprocs_start(\$pdo, \$uid, \$projectId, \$spec['command'], \$spec['port'], \$fence);")
  && str_contains($tools, "coreui_pprocs_stop(\$pdo, \$uid, \$projectId, (int)\$proc['id'], \$fence);")
  && str_contains($tools, "coreui_pprocs_input(\$pdo, \$uid, \$projectId, (int)\$proc['id'], \$input, true, \$fence);"),
  'the process tools start, send and stop under the claim of their own step');
// 0.9.34: the version store locks the claim first in its own transaction and records its change there.
$vcs = $read('api/project_vcs_store.php');
crash_test(str_contains($journalSource, "const COREUI_TASK_JOURNAL_VCS_TOOLS = ['pvcs_commit','pvcs_branch','pvcs_merge'];")
  && str_contains($journalSource, "AND step_no=? AND tool_name=? AND input_sha256=? AND state='claimed' AND proof_kind='vcs_fence' FOR UPDATE\");")
  && str_contains($journalSource, "\"AND state='claimed' AND proof_kind='vcs_fence'\");")
  && substr_count($vcs, "    coreui_pvcs_fence_lock(\$pdo, \$uid, \$fence);\n    \$vcs = coreui_pvcs_lock(\$pdo, \$project['id']);") === 4
  && str_contains($vcs, "coreui_pvcs_fence_commit(\$pdo, \$fence, (string)\$project['id'], 'commit', (int)\$branch['id'], \$id);")
  && str_contains($vcs, "coreui_pvcs_fence_commit(\$pdo, \$fence, (string)\$project['id'], 'branch', (int)\$new['id']);")
  && str_contains($vcs, "coreui_pvcs_fence_commit(\$pdo, \$fence, (string)\$project['id'], 'switch', (int)\$target['id']);")
  && str_contains($vcs, "coreui_pvcs_fence_commit(\$pdo, \$fence, (string)\$project['id'], 'merge', (int)\$branch['id'], \$id);"),
  'the version store locks the claim first and records its version, working state or merge on it, in one transaction');
crash_test(str_contains($tools, '$fence = function_exists(\'coreui_task_journal_vcs_fence\') ? coreui_task_journal_vcs_fence($uid, $sessionId, $tool) : null;')
  && str_contains($tools, "\$commit = coreui_pvcs_commit(\$pdo, \$uid, \$projectId, \$input, 'mara', \$fence);")
  && str_contains($tools, "coreui_pvcs_switch(\$pdo, \$uid, \$projectId, (int)\$target['id'], \$fence);")
  && str_contains($tools, "coreui_pvcs_branch_create(\$pdo, \$uid, \$projectId, \$name, true, \$fence);")
  && str_contains($tools, "'theirs_head'=>\$preview['theirs_head']], 'mara', \$fence);"),
  'the version tools save, create, switch and merge under the claim of their own step');
// 0.9.35: the goals store locks the claim first in its own transaction and records the manifest there.
$goalsStore = $read('api/console_task_goals_store.php');
crash_test(str_contains($journalSource, "const COREUI_TASK_JOURNAL_GOALS_TOOL = 'task_goals';")
  && str_contains($journalSource, "AND step_no=? AND tool_name=? AND input_sha256=? AND state='claimed' AND proof_kind='goals_fence' FOR UPDATE\");")
  && str_contains($goalsStore, "      coreui_task_journal_goals_lock(\$pdo, \$fence);\n    }\n    \$source = coreui_task_goals_source(\$pdo,\$uid,\$session,\$run);")
  && str_contains($goalsStore, "    if (\$fence !== null) coreui_task_journal_goals_commit(\$pdo, \$fence, \$sha, count(\$manifest['goals']), \$saved);\n  });")
  && str_contains($chat, "\$fence = function_exists('coreui_task_journal_goals_fence') ? coreui_task_journal_goals_fence(\$uid,\$sessionId,\$tool) : null;\n"
    . "      \$manifest = coreui_task_goals_save(\$pdo,\$uid,\$sessionId,\$run,\$input,\$allowed,\$fence);"),
  'the goals tool saves the task\'s goals under the claim of its own step, locked first and recorded in one transaction');
// 0.9.36: the job queue locks the python claim first in its own transaction and records the job there.
$artifacts = $read('api/console_artifact_store.php');
crash_test(str_contains($journalSource, "const COREUI_TASK_JOURNAL_PY_TOOL = 'python';")
  && str_contains($journalSource, "AND step_no=? AND tool_name=? AND input_sha256=? AND state='claimed' AND proof_kind='py_fence' FOR UPDATE\");")
  && str_contains($artifacts, "      else coreui_task_journal_py_lock(\$pdo, \$fence);\n    }\n"
    . "    coreui_console_artifact_require_turn(\$pdo, \$uid, \$sessionId, \$triggerId, \$triggerRevision, true);")
  && str_contains($artifacts, "    elseif (\$fence !== null) coreui_task_journal_py_commit(\$pdo, \$fence, \$jobId);\n"
    . "    if (\$outer) \$pdo->exec('RELEASE SAVEPOINT coreui_py_enqueue');")
  && str_contains($chat, "\$jobId = coreui_console_py_enqueue(\$pdo, \$code, (int)\$uid, (string)\$sessionId, \$triggerId, \$triggerRevision, \$fence);")
  && str_contains($chat, "    \$fence = function_exists('coreui_task_journal_py_fence') ? coreui_task_journal_py_fence(\$uid, \$sessionId, \$tool) : null;\n"
    . "    return ember_py_result_block(\$code, ember_py_run(\$pdo, \$code, \$channel, \$uid, \$sessionId, \$triggerId, \$triggerRevision, \$fence));"),
  'the python tool queues its job under the claim of its own step, locked first and recorded in one transaction');
// 0.9.39: a build's fence locks the build claim instead, and the queue records the writer's job with the requested names.
crash_test(str_contains($journalSource, "AND step_no=? AND tool_name=? AND input_sha256=? AND state='claimed' AND proof_kind='build_fence' FOR UPDATE\");")
  && str_contains($artifacts, "    \$build = \$fence !== null && (\$fence['kind'] ?? null) === 'build';\n")
  && str_contains($artifacts, "      if (\$build) coreui_task_journal_build_lock(\$pdo, \$fence);\n"
    . "      else coreui_task_journal_py_lock(\$pdo, \$fence);\n    }\n")
  && str_contains($artifacts, "    if (\$build) coreui_task_journal_build_commit(\$pdo, \$fence, \$jobId);\n"
    . "    elseif (\$fence !== null) coreui_task_journal_py_commit(\$pdo, \$fence, \$jobId);\n"),
  'the project writer of a build queues its job under the build claim, locked first and recorded in one transaction');
// 0.9.37: the image store locks the image claim first in its own transaction, keeps the image and records it there.
$gen = $read('api/image_gen.php');
crash_test(str_contains($journalSource, "const COREUI_TASK_JOURNAL_IMAGE_TOOL = 'image';")
  && str_contains($journalSource, "AND step_no=? AND tool_name=? AND input_sha256=? AND state='claimed' AND proof_kind IN ('image_fence','image_commit') \"")
  && str_contains($gen, "      coreui_task_journal_image_lock(\$pdo, \$fence);\n    }\n    \$stage = 'image_write_failed';\n"
    . "    if (@file_put_contents(\$file, \$png, LOCK_EX) !== strlen(\$png)) throw new RuntimeException('image_write_failed');")
  && str_contains($gen, "      coreui_task_journal_image_commit(\$pdo, \$fence, \$uuid, \$sha256);\n    }\n"
    . "    if (\$outer) \$pdo->exec('RELEASE SAVEPOINT coreui_image_store');")
  && str_contains($gen, "  return coreui_image_store(\$pdo, \$uid, \$characterId, \$export['png'], \$export['meta'], \$fence);")
  && str_contains($chat, "      ? coreui_task_journal_image_fence(\$uid, \$sessionId, \$tool, coreui_image_count(\$imageCount)) : null;\n"
    . "    \$batch = coreui_image_batch(\$imageCount,\n"
    . "      static fn(): array => ember_image_run_tool(\$pdo, \$uid, (string)\$tool['input'], \$fence),")
  && str_contains($chat, "    return ember_image_run_tool_reserved(\$pdo, \$uid, \$input, \$saved, \$fence);")
  && str_contains($chat, "    \$imagePolicy['visible_disclosure'], \$imagePolicy['content_kind'], \$fence);"),
  'the image tool keeps its images under the claim of its own step, locked first and recorded in one transaction');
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
// #374 (0.9.49): the offer of "Fortsetzen" in the turn's row (no longer the reload's snapshot) settles first.
$offerFn = (int)strpos($journalSource, 'function coreui_task_resume_offer(');
$offer = strpos($journalSource, 'coreui_task_journal_reconcile_store($pdo,$uid,$session,$id);', $offerFn);
$offerCheck = strpos($journalSource, '$safe=coreui_task_journal_resume_check($pdo,$uid,$session,$id);', $offerFn);
crash_test($offerFn > 0 && $offer !== false && $offerCheck !== false && $offer < $offerCheck,
  'the row of a lost run settles it before it offers "Fortsetzen"');
// 0.9.23: the answer save and the end of the run.
$callAt = strpos($chat, 'if ($inTransaction !== null) $inTransaction($pdo, $insertedId);');
crash_test($callAt !== false && strpos($chat, 'if ($ownTransaction) $pdo->commit();', $callAt) !== false
  && strpos($chat, 'if ($ownTransaction) $pdo->commit();', $callAt) - $callAt < 120,
  'ember_insert hands the new answer to the run binding inside its own transaction, before the commit');
$intentAt = strpos($stream, "\$taskInterrupted = (\$GLOBALS['COREUI_AGENT_TASK_OUTCOME'] ?? '') === 'interrupted';");
$insertAt = strpos($stream, '$emberMsgId = ember_insert(');
// 0.9.25 (#374): the receipt and the end also carry the class of a failed Core call ($taskReason).
$receiptAt = strpos($stream, "\$answerReceipt = coreui_agent_run_answer_receipt(\$db, (int)\$uid, \$sessionId, \$agentRunId, \$messageId,\n          \$taskInterrupted, \$taskReason);");
$fallbackAt = strpos($stream, 'if (!$answerReceipt && !coreui_agent_run_bind_response($pdo, (int)$uid, $sessionId, $agentRunId, $emberMsgId)) {');
$finishAt = strpos($stream, 'if (!coreui_agent_run_finish_answer($pdo, (int)$uid, $sessionId, $agentRunId, $emberMsgId, $taskInterrupted, $taskReason)) {');
crash_test($intentAt !== false && $insertAt !== false && $receiptAt !== false && $fallbackAt !== false && $finishAt !== false
  && $intentAt < $insertAt && $insertAt < $receiptAt && $receiptAt < $fallbackAt && $fallbackAt < $finishAt,
  'the stream saves its answer with the receipt of how the run ends, and only then ends the run');
crash_test(str_contains($chat, '$backgroundReceipt=coreui_agent_run_answer_receipt($db,(int)$uid,(string)$consoleSessionId,')
  && str_contains($chat, 'if (!$backgroundReceipt && !coreui_agent_run_bind_response($pdo,(int)$uid,(string)$consoleSessionId,')
  && str_contains($chat, 'coreui_agent_run_finish_answer($pdo,(int)$uid,(string)$consoleSessionId,'),
  'the detached run saves its answer the same way');
crash_test(str_contains($runs, "if (\$savepoint) \$pdo->exec('SAVEPOINT coreui_answer_receipt');")
  && str_contains($runs, "\$pdo->exec('ROLLBACK TO SAVEPOINT coreui_answer_receipt');")
  && str_contains($runs, "        throw \$e; // the savepoint is gone with the whole transaction, the answer with it"),
  'the receipt runs in its own savepoint and passes on a failure that ended the whole save');
$settleAt = strpos($runs, '$settled = coreui_agent_run_settle_answers($pdo, $uid, $sessionId, $stale);');
$lostAt = strpos($runs, "\"UPDATE stu_console_agent_runs SET error_code='worker_lost',\"");
crash_test($settleAt !== false && $lostAt !== false && $settleAt < $lostAt, 'the reaper ends a run from its answer receipt before it calls it lost');
// 0.9.38: then a run whose worker died right after its hand-off to a browser task or a research plan.
$handAt = strpos($runs, 'if (!$asCancel) $settled += coreui_agent_run_settle_handoffs($pdo, $uid, $sessionId, $stale);');
crash_test($handAt !== false && $settleAt < $handAt && $handAt < $lostAt
  && str_contains($runs, "AND a.step_no=b.step_no AND a.tool_name=b.job_kind AND a.state='claimed' \"\n"
    . "      . \"WHERE r.user_id=? AND r.session_id=? AND r.status='running' AND r.response_message_id IS NULL \"\n"
    . "      . 'AND r.cancel_requested_at IS NULL AND r.updated_at < DATE_SUB(NOW(3), INTERVAL ? SECOND) '")
  && str_contains($runs, 'if ($jobId <= 0 || !coreui_agent_run_attach_browse($pdo, $uid, $sessionId, (string)$runId, $jobId)) continue;' . "\n"
    . "      if (coreui_agent_run_transition(\$pdo, \$uid, \$sessionId, (string)\$runId, 'running', 'waiting_tool')) \$handed++;")
  && str_contains($runs, "return is_array(\$run) && (string)\$run['status'] === 'waiting_tool' && (int)(\$run['browse_job_id'] ?? 0) === \$browseJobId;"),
  'the reaper lets a lost hand-off wait for its own browser task, before it calls the run lost, never for a cancel');
crash_test(str_contains($journalSource, "\$async=\$q->fetchColumn()==='interrupted' ? \" OR (proof_kind IS NULL AND tool_name IN ('browse','research'))\" : '';")
  && substr_count($journalSource, '      . $async . ") LIMIT 1");') === 1 && substr_count($journalSource, '"\'build_fence\',\'build_commit\',\'read_claim\')" . $async . ") ORDER BY step_no FOR UPDATE");') === 1
  && str_contains($journalSource, "coreui_task_jobs_settlement(\$pdo,\$uid,\$session,\$run,\$step,(string)\$row['tool_name']) : null;\n"
    . '        if ($outcome===null) continue;'),
  'a browser or research step is settled from its job\'s record only once its run is interrupted');
$idemAt = strpos($stream, 'if (is_resource($turnLock)) {');
$idemSettle = strpos($stream, 'if (coreui_agent_run_schema_ready($pdo)) coreui_agent_run_settle_answers($pdo, (int)$uid, $sessionId, 0, $afterId);');
$idemCatch = strpos($stream, '} catch (Throwable $eSettle) {');
$idemDone = strpos($stream, "sse_send('done', [", (int)$idemAt);
crash_test($idemAt !== false && $idemSettle !== false && $idemCatch !== false && $idemDone !== false
  && $idemAt < $idemSettle && $idemSettle < $idemCatch && $idemCatch < $idemDone,
  'a reconnect that holds the turn lock ends the run of the saved answer at once, in its own try');
crash_test(str_contains($journalSource, "AND deleted_at IS NULL AND (id>? OR reply_to_id=?) LIMIT 1');\n"
  . "    \$q->execute([\$uid,\$session,\$turnId,\$turnId]);\n    if (\$q->fetchColumn()) return \$no('turn_not_latest');")
  && !str_contains($runs, '$resume=$pdo->prepare('),
  'a turn with a saved answer or a later message is never offered for a resume, and a reload resumes nothing by itself (0.9.49)');
// #374 (0.9.49): the tap is checked before the run is ensured; the takeover runs only for it or the browser-task continuation.
$tapGate = strpos($stream, '$resumeOffer = function_exists(\'coreui_task_resume_offer\')');
$ensureAt = strpos($stream, '$agentRun = coreui_agent_run_ensure($pdo, (int)$uid, $sessionId, $afterId, $workRunKey);');
crash_test($tapGate !== false && $ensureAt !== false && $tapGate < $ensureAt
  && str_contains($stream, "\$resumeRequested = (string)(\$_GET['resume'] ?? '') === '1' && \$generationRequestId === '';")
  && str_contains($stream, "&& (\$resumeRequested || coreui_task_jobs_continuation(\$pdo, (int)\$uid, \$sessionId, \$afterId) !== null)) {")
  && substr_count($stream, "sse_send('error', ['error'=>'resume_unavailable',") === 2,
  'a tap on "Fortsetzen" is checked before any run is touched; only it or the browser-task continuation takes a run over');

$dbWanted = getenv('COREUI_SELFTEST_DB') === '1';
if (!$dbWanted) {
  echo "CoreAI task journal crash: claim, checkpoint, takeover, reaper, reconnect, file store fence, answer receipt and hand-off wiring OK (no isolated database here)\n";
  exit(0);
}

// --- Isolated MariaDB ------------------------------------------------------------------------------------------
// 0.9.39: the project writer's files of the build cases go to a folder of this test run only, never var/ember_py.
$pyWork = sys_get_temp_dir() . '/coreai-crash-py-' . getmypid() . '-' . bin2hex(random_bytes(4));
define('STU_EMBER_PY_WORKDIR', $pyWork);
require_once $root . '/api/config.php';
crash_test(STU_EMBER_PY_WORKDIR === $pyWork && coreui_console_artifact_root() === $pyWork . '/artifacts',
  'the test writes its project files only to its own folder');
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
// 0.9.30: a command in the sandbox is fenced (21. to 23.).
// 0.9.33: a development server's start and the other process steps are fenced too (24. to 28.).
// 0.9.34: a version step too (29. to 32.).
// 0.9.37: an image step too (44. to 48.); a build is not.
$serve = ['tool' => 'pserver_start', 'input' => '8080 npm start'];
$image = ['tool' => 'image', 'input' => 'Logo fuer das Cafe'];
$build = ['tool' => 'plan_build', 'input' => 'Erstelle die Projektdateien aus dem Plan'];
// 0.9.39: a browser step whose worker died before its task was bound to it (coreui_task_jobs_bind) has no record to
// settle it from.
$unbound = ['tool' => 'browse', 'input' => 'Oeffne die Speisekarte des Cafes'];

{
  // 1. The worker dies while a tool runs: its claim stays, nothing is replayed, the run cannot resume.
  //    0.9.22: a process is such a tool; a file step is settled from the store instead (7. to 9.).
  //    0.9.30: a server start (npm start) is; a command is settled from its sandbox run instead (21. to 23.).
  //    0.9.33: a version commit is; a process step is settled from its process record instead (24. to 28.).
  //    0.9.34: an image is; a version step is settled from the version store's marker instead (29. to 32.).
  //    0.9.37: a build is; an image step is settled from the image store's marker instead (44. to 48.).
  //    0.9.39: a browser step not yet bound to its task is; a build is settled from its writer's job instead (56. to 62.).
  $a = $setup();
  $w = $spawn($a, ['steps' => [$pageStep, $unbound + ['n' => 2]], 'hang' => 'claim']);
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
  crash_test($journal($a, 'reconcile_store') === ['verified' => 0, 'not_saved' => 0, 'drafts' => 0, 'failed' => 0] && ($actions($a)[2]['state'] ?? '') === 'claimed',
    'the store settlement leaves a browser step without its task open');
  $safe = $journal($a, 'resume_check');
  crash_test($safe === ['safe' => false, 'reason' => 'unconfirmed_side_effect', 'step' => 2, 'tool' => 'browse'],
    'resume check: step 2 has an unconfirmed side effect: ' . json_encode($safe));
  crash_test(coreui_agent_run_active_snapshot($pdo, $a['uid'], $a['session']) === null
    && coreui_task_resume_offer($pdo, $a['uid'], $a['session'], $a['turn']) === ['available' => false, 'reason' => 'unconfirmed_side_effect', 'run_id' => null, 'checkpoint' => 0],
    'reopening the chat offers no resume, and its row no "Fortsetzen" (0.9.49)');
  crash_test($journal($a, 'resume_claim') === ['ok' => false, 'reason' => 'unconfirmed_side_effect'] && $runRow($a)['status'] === 'interrupted',
    'a reconnect cannot take the run over');
  $again = $journal($a, 'claim', [2, $unbound]);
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
  // #374 (0.9.49): the turn's row offers "Fortsetzen" from this checkpoint; reopening the chat starts nothing by itself.
  $offer = coreui_task_resume_offer($pdo, $b['uid'], $b['session'], $b['turn']);
  crash_test($offer === ['available' => true, 'reason' => null, 'run_id' => $b['run'], 'checkpoint' => 2]
    && coreui_agent_run_active_snapshot($pdo, $b['uid'], $b['session']) === null && $runRow($b)['status'] === 'interrupted',
    'the row offers "Fortsetzen" from this checkpoint; reopening the chat starts nothing: ' . json_encode($offer));
  $open = $journal($b, 'open_checks');
  crash_test(is_array($open) && count($open) === 1 && $open[0]['step'] === 2 && $open[0]['key'] === hash('sha256', "prun\nnpm test"),
    'the failed test after the change is an open check from the stored receipts');
  $context = $journal($b, 'resume_context');
  crash_test(str_contains($context, "Schritt 1: pfile_write bestaetigt, Dateirevision 1, Datei-SHA256 " . hash('sha256', '<h1>Hallo Welt</h1>'))
    && !str_contains($context, 'Schritt 2') && !str_contains($context, 'npm test') && !str_contains($context, 'Hallo Welt'),
    'the resumed Core gets confirmed receipts, no command and no file text');
  // #374 (0.9.44): the run wrote a file without a plan, so the resumed Core is asked for it with the parts of the request.
  crash_test(str_contains($context, "[CoreAI] Du hast in diesem Auftrag Projektdateien geschrieben oder geaendert, aber keine Auftragsziele festgelegt.")
    && str_contains($context, "\n- T1 «Baue mir eine Startseite und teste sie»\n") && !str_contains($context, '[COREAI_VERIFICATION_GOALS]'),
    'the resumed Core is asked for the missing plan with the parts of the request: ' . $context);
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
  crash_test((coreui_task_resume_offer($pdo, $b['uid'], $b['session'], $b['turn'])['reason'] ?? '') === 'run_still_active', 'while the resumed run works, "Fortsetzen" is not offered');
  // The resumed worker: a confirmed step is not repeated, the failed test has to pass before the run can finish.
  $redo = $journal($b, 'claim', [1, $page]);
  crash_test(($redo['status'] ?? '') === 'existing' && ($redo['state'] ?? '') === 'verified', 'the confirmed write is not written again');
  crash_test(!$journal($b, 'can_finish'), 'the open check still blocks the finish');
  crash_test(($journal($b, 'claim', [3, $test])['status'] ?? '') === 'claimed'
    && $journal($b, 'finish', [3, $test, 'success', "Befehl: npm test\nBeendet mit Exitcode 0 in 0,5 s.", ['exit_code' => 0]]),
    'the resumed worker runs the test again');
  // #374 (0.9.44): the run wrote index.html, so with the test passed it still needs its registered goals; the missing
  // plan is found with the words of the request, and once the plan is stored the run can finish.
  crash_test($journal($b, 'open_checks') === [] && !$journal($b, 'can_finish')
    // #374 (0.9.47): with the files of its verified writes that are still in the project. This chat has no project and
    // its write receipt names no path, so there are none (the project case after the file store helpers has them).
    && coreui_task_goals_missing($pdo, $b['uid'], $b['session'], $b['run']) === ['parts' => [['id' => 'T1', 'text' => 'Baue mir eine Startseite und teste sie']],
      'files' => []],
    'with the test passed the run that wrote a file still needs its plan, found with the words of its request: '
      . json_encode(coreui_task_goals_missing($pdo, $b['uid'], $b['session'], $b['run']), JSON_UNESCAPED_UNICODE));
  coreui_task_goals_save($pdo, $b['uid'], $b['session'], $b['run'], ['version' => 2, 'goals' => [['id' => 'test', 'kind' => 'check',
    'input' => 'npm test', 'covers' => ['Baue mir eine Startseite und teste sie']]]], ['pfile_read', 'prun', 'pserver_fetch']);
  crash_test(coreui_task_goals_missing($pdo, $b['uid'], $b['session'], $b['run']) === null && $journal($b, 'can_finish'),
    'with its plan stored and the test that proves it passed, the run can finish');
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
    && coreui_agent_run_active_snapshot($pdo, $e['uid'], $e['session']) === null
    && (coreui_task_resume_offer($pdo, $e['uid'], $e['session'], $e['turn'])['reason'] ?? '') === 'checkpoint_already_resumed',
    'the same checkpoint is not taken over twice and not offered again (no endless paid retries)');

  // 5. Cancelled, then the worker dies: the run ends as cancelled and is never resumed.
  $d = $setup();
  $w = $spawn($d, ['steps' => [$pageStep]]);
  $connection = $ready($w);
  $cancel = coreui_agent_run_request_cancel($pdo, $d['uid'], $d['session'], $d['run']);
  // 0.9.26: the result also says why the run ended (nothing yet) and whether it saved an answer (no).
  crash_test($cancel === ['status' => 'running', 'cancel_requested' => true, 'error_code' => null, 'answered' => false],
    'the cancel request reaches the running run');
  $kill($w, $connection);
  $age($d, 60);
  crash_test(coreui_agent_run_reap_stale($pdo, $d['uid'], $d['session']) === 1 && $runRow($d)['status'] === 'cancelled'
    && $runRow($d)['finished_at'] !== null, 'a cancelled run without a worker ends as cancelled within a minute');
  crash_test($taskRow($d)['status'] === 'cancelled' && ($journal($d, 'resume_check')['reason'] ?? '') === 'already_terminal'
    && ($journal($d, 'resume_claim')['reason'] ?? '') === 'run_not_resumable'
    && coreui_agent_run_active_snapshot($pdo, $d['uid'], $d['session']) === null
    && (coreui_task_resume_offer($pdo, $d['uid'], $d['session'], $d['turn'])['reason'] ?? '') === 'run_not_resumable', 'a cancelled run is never resumed or offered');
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

// #374 (0.9.47): the files a run's verified writes left in its project, in the order they were first written, for the plan
// drafted from its proven steps; a file removed from the project since is left out (it could never be proven).
$dr = $setup();
$drp = $project($dr);
$drFiles = ['index.html' => '<h1>Hallo Welt</h1>', 'style.css' => 'h1 { color: teal; }'];
$drStep = 0;
foreach (['index.html', 'style.css', 'index.html'] as $drPath) {
  $drSaved = coreui_pfiles_write($pdo, $dr['uid'], $drp, $drPath, $drFiles[$drPath], 'mara');
  $drTool = ['tool' => 'pfile_write', 'input' => $drPath . "\n" . $drFiles[$drPath] . ($drStep === 2 ? "\n" : '')];
  $drStep++;
  $journal($dr, 'claim', [$drStep, $drTool]);
  $drRow = $fileRow($dr, $drp, $drPath);
  $journal($dr, 'finish', [$drStep, $drTool, 'success', 'Datei ' . $drPath . ' gespeichert.', ['file_path' => $drPath,
    'file_revision' => (int)$drRow['revision'], 'file_sha256' => (string)$drRow['sha256']]]);
}
$drMissing = coreui_task_goals_missing($pdo, $dr['uid'], $dr['session'], $dr['run']);
crash_test(($drMissing['files'] ?? null) === ['index.html', 'style.css']
  && ($drMissing['parts'] ?? null) === [['id' => 'T1', 'text' => 'Baue mir eine Startseite und teste sie']],
  'a run without a plan names the files its verified writes left in the project, once each, in the order first written: '
    . json_encode($drMissing, JSON_UNESCAPED_UNICODE));
crash_test(coreui_pfiles_delete($pdo, $dr['uid'], $drp, 'style.css')
  && (coreui_task_goals_missing($pdo, $dr['uid'], $dr['session'], $dr['run'])['files'] ?? null) === ['index.html'],
  'a file removed from the project since is not named');
crash_test(coreui_task_goals_missing($pdo, $dr['uid'] + 100000, $dr['session'], $dr['run']) === null,
  'another account gets no files of this run');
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
  crash_test(coreui_task_journal_reconcile_store($pdo, $g['uid'], $g['session'], $g['run']) === ['verified' => 0, 'not_saved' => 0, 'drafts' => 0, 'failed' => 0]
    && ($actions($g)[2]['state'] ?? '') === 'claimed', 'a run that still looks alive is not settled');
  $age($g, 600);
  coreui_agent_run_reap_stale($pdo, $g['uid'], $g['session']);
  // #374 (0.9.49): the row's offer settles what the lost worker left, as the reload's snapshot did before.
  $snapshot = coreui_task_resume_offer($pdo, $g['uid'], $g['session'], $g['turn']);
  $rows = $actions($g);
  $proof = json_decode((string)($rows[2]['proof_json'] ?? ''), true);
  crash_test(($rows[2]['state'] ?? '') === 'error' && ($proof['reconciled'] ?? '') === 'store_not_committed' && ($proof['verified'] ?? null) === false,
    'reopening the chat (the row\'s offer) settles step 2 as not saved: ' . json_encode($rows[2] ?? null));
  $task = $taskRow($g);
  crash_test((int)$task['checkpoint_version'] === 1 && (int)$task['last_step'] === 2 && (int)$task['last_verified_step'] === 1,
    'an unsaved step moves the step number on, not the checkpoint');
  crash_test(($snapshot['available'] ?? false) === true && ($snapshot['run_id'] ?? '') === $g['run'] && ($snapshot['checkpoint'] ?? 0) === 1,
    'the row offers "Fortsetzen" from the confirmed step 1');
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
  crash_test(coreui_task_journal_reconcile_store($pdo, $g['uid'], $g['session'], $g['run']) === ['verified' => 0, 'not_saved' => 0, 'drafts' => 0, 'failed' => 0],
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
  crash_test(coreui_task_journal_reconcile_store($pdo, $h['uid'], $h['session'], $h['run']) === ['verified' => 1, 'not_saved' => 0, 'drafts' => 0, 'failed' => 0],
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
  crash_test(json_decode($line($r), true) === ['verified' => 1, 'not_saved' => 0, 'drafts' => 0, 'failed' => 0], 'the settlement records the committed write');
  $proof = json_decode((string)($actions($k)[2]['proof_json'] ?? ''), true);
  crash_test(($proof['reconciled'] ?? '') === 'store_commit' && ($proof['file_sha256'] ?? '') === $aboutSha && $revisions($kp, 'about.html') === 1,
    'step 2 is confirmed with the revision it committed');
  $kill($w, $connection);
}

// --- 0.9.28: the plan store's own versions and the project build -----------------------------------------------
$planTool = ['tool' => 'plan', 'input' => "PLAN_SAVE\n# Homepage"];
$draftOne = COREUI_PLAN_DRAFT_MARKER . "\n\n# Homepage\n\n## Dateien\n- index.html\n- style.css";
$draftTwo = $draftOne . "\n- main.js\n\n## Seiten\nStart und Galerie";
$completePlan = "# Homepage\n\n## Dateien\n- index.html\n- style.css\n- main.js\n\n## Seiten\nStart und Galerie\n\n## Abschluss\nFertig.";
$planStep = static fn(array $versions): array => $planTool + ['n' => 2, 'plan' => $versions, 'state' => 'success', 'result' => 'plan complete'];
$planVersions = static function (array $ctx) use ($pdo): array {
  $q = $pdo->prepare('SELECT id, version, markdown FROM stu_console_project_plans WHERE user_id=? AND session_id=? ORDER BY version');
  $q->execute([$ctx['uid'], $ctx['session']]);
  return $q->fetchAll() ?: [];
};
$planProof = static fn(array $ctx, int $step): array => (array)json_decode((string)($actions($ctx)[$step]['proof_json'] ?? ''), true);
$lateVersion = static function (array $ctx) use ($pdo, $planTool, $planVersions): bool {
  $before = count($planVersions($ctx));
  $fence = ['uid' => $ctx['uid'], 'session' => $ctx['session'], 'run' => $ctx['run'], 'step' => 2,
    'sha256' => coreui_task_journal_tool_sha($planTool)];
  try {
    coreui_plan_save($pdo, $ctx['uid'], $ctx['session'], $ctx['turn'], '# Zu spaet', false, $fence);
  } catch (RuntimeException $e) {
    return $e->getMessage() === 'task_step_closed' && count($planVersions($ctx)) === $before;
  }
  return false;
};

{
  // 10. The worker dies after its plan step saved two drafts, before its receipt: the store's marker keeps them as
  //     an error receipt of the last draft, the run resumes from its confirmed step and learns the draft is there.
  $p = $setup();
  $w = $spawn($p, ['turn' => $p['turn'], 'steps' => [$pageStep, $planStep([$draftOne, $draftTwo])], 'hang' => 'plan_saved']);
  $kill($w, $ready($w));
  $kept = $planVersions($p);
  crash_test(($actions($p)[2]['state'] ?? '') === 'claimed' && count($kept) === 2 && coreui_plan_is_draft_markdown((string)$kept[1]['markdown']),
    'crash after two drafts: both versions are saved, the plan step still open');
  $age($p, 600);
  coreui_agent_run_reap_stale($pdo, $p['uid'], $p['session']);
  crash_test(coreui_task_journal_reconcile_store($pdo, $p['uid'], $p['session'], $p['run']) === ['verified' => 0, 'not_saved' => 0, 'drafts' => 1, 'failed' => 0],
    'the plan store\'s marker settles the step as a kept draft');
  $proof = $planProof($p, 2);
  crash_test(($actions($p)[2]['state'] ?? '') === 'error' && ($proof['reconciled'] ?? '') === 'plan_commit' && ($proof['plan_complete'] ?? null) === false
    && ($proof['plan_version'] ?? 0) === (int)$kept[1]['version'] && ($proof['plan_first_version'] ?? 0) === (int)$kept[0]['version']
    && ($proof['plan_saves'] ?? 0) === 2 && ($proof['plan_id'] ?? '') === $kept[1]['id'] && !str_contains((string)$actions($p)[2]['proof_json'], 'Galerie'),
    'the settled receipt names the versions the dead worker kept: ' . json_encode($proof));
  $task = $taskRow($p);
  crash_test((int)$task['checkpoint_version'] === 1 && (int)$task['last_step'] === 2 && (int)$task['last_verified_step'] === 1,
    'a draft moves the step number on, not the checkpoint');
  crash_test($journal($p, 'resume_check') === ['safe' => true, 'last_step' => 2, 'last_verified_step' => 1, 'checkpoint_version' => 1],
    'the run resumes from its confirmed step 1');
  $context = $journal($p, 'resume_context');
  crash_test(str_contains($context, 'Schritt 2: plan nur als Entwurf gesichert (Planversion v' . (int)$kept[1]['version'] . ', nicht vollstaendig;')
    && !str_contains($context, 'Galerie'), 'the resumed Core learns that the draft is kept, without its text');
  crash_test($lateVersion($p), 'a late version of the settled step is refused and changes nothing');
  crash_test(coreui_task_journal_reconcile_store($pdo, $p['uid'], $p['session'], $p['run']) === ['verified' => 0, 'not_saved' => 0, 'drafts' => 0, 'failed' => 0],
    'settling twice changes nothing');

  // 11. The worker dies after its complete version: the step is confirmed and is the new checkpoint.
  $q = $setup();
  $w = $spawn($q, ['turn' => $q['turn'], 'steps' => [$pageStep, $planStep([$draftOne, $completePlan])], 'hang' => 'plan_saved']);
  $kill($w, $ready($w));
  $age($q, 600);
  coreui_agent_run_reap_stale($pdo, $q['uid'], $q['session']);
  crash_test(coreui_task_journal_reconcile_store($pdo, $q['uid'], $q['session'], $q['run']) === ['verified' => 1, 'not_saved' => 0, 'drafts' => 0, 'failed' => 0],
    'the marker of a complete version settles the step as confirmed');
  $proof = $planProof($q, 2);
  $kept = $planVersions($q);
  crash_test(($actions($q)[2]['state'] ?? '') === 'verified' && ($proof['plan_complete'] ?? null) === true && ($proof['verified'] ?? null) === true
    && ($proof['plan_version'] ?? 0) === (int)$kept[1]['version'] && !coreui_plan_is_draft_markdown((string)$kept[1]['markdown']),
    'the settled receipt names the complete version: ' . json_encode($proof));
  crash_test($journal($q, 'resume_check') === ['safe' => true, 'last_step' => 2, 'last_verified_step' => 2, 'checkpoint_version' => 2],
    'the complete plan is a new checkpoint to resume from');
  crash_test(str_contains($journal($q, 'resume_context'), 'Schritt 2: plan bestaetigt, Planversion v' . (int)$kept[1]['version'] . ' (vollstaendig)')
    && ($journal($q, 'claim', [2, $planTool])['status'] ?? '') === 'existing', 'the plan is never written again');

  // 12. The worker dies inside the transaction of its second version: MariaDB rolls it back with its marker.
  $o = $setup();
  $w = $spawn($o, ['turn' => $o['turn'], 'steps' => [$pageStep, $planStep([$draftOne, $completePlan])], 'hang' => 'plan_open']);
  $kill($w, $ready($w));
  $kept = $planVersions($o);
  crash_test(count($kept) === 1 && coreui_plan_is_draft_markdown((string)$kept[0]['markdown']), 'the killed version left nothing; the draft before it is kept');
  $age($o, 600);
  coreui_agent_run_reap_stale($pdo, $o['uid'], $o['session']);
  crash_test(coreui_task_journal_reconcile_store($pdo, $o['uid'], $o['session'], $o['run']) === ['verified' => 0, 'not_saved' => 0, 'drafts' => 1, 'failed' => 0]
    && ($planProof($o, 2)['plan_version'] ?? 0) === (int)$kept[0]['version'] && ($planProof($o, 2)['plan_saves'] ?? 0) === 1,
    'the settlement names only the committed draft');
  crash_test($lateVersion($o) && count($planVersions($o)) === 1, 'the dead step can never add a version later');

  // 13. A version still in flight while the lost run is settled: the settlement waits for it and records it.
  $v = $setup();
  $w = $spawn($v, ['turn' => $v['turn'], 'steps' => [$pageStep, $planStep([$draftOne, $completePlan])], 'hang' => 'plan_hold']);
  $connection = $ready($w);
  $age($v, 600);
  coreui_agent_run_reap_stale($pdo, $v['uid'], $v['session']);
  crash_test($runRow($v)['status'] === 'interrupted', 'the slow plan worker counts as lost');
  $r = $spawn($v, ['mode' => 'reconcile']);
  $settler = $ready($r);
  fwrite($workers[$r]['pipes'][0], "GO\n");
  fflush($workers[$r]['pipes'][0]);
  $deadline = microtime(true) + 20;
  do {
    $waiting->execute([$settler]);
    $blocked = (int)$waiting->fetchColumn() === 1;
    if (!$blocked) usleep(100000);
  } while (!$blocked && microtime(true) < $deadline);
  crash_test($blocked && proc_get_status($workers[$r]['proc'])['running'] && $workers[$r]['out'] === '',
    'the settlement waits for the plan version in flight');
  fwrite($workers[$w]['pipes'][0], "COMMIT\n");
  fflush($workers[$w]['pipes'][0]);
  crash_test($line($w) === 'COMMITTED', 'the slow worker commits its version');
  crash_test(json_decode($line($r), true) === ['verified' => 1, 'not_saved' => 0, 'drafts' => 0, 'failed' => 0], 'the settlement records the committed version');
  crash_test(($planProof($v, 2)['plan_complete'] ?? null) === true && count($planVersions($v)) === 2, 'step 2 is confirmed with the version it committed');
  $kill($w, $connection);

  // 14. The worker dies right after it claimed the build of the plan, before the project writer started.
  //     0.9.39: the claim is fenced; without the job queue's marker no writer job was queued, so the build is settled
  //     as not built and the resumed run may build it as a new step (56. to 62. for a writer job that was queued).
  $b = $setup();
  $buildStep = ['tool' => 'plan_build', 'input' => "Erstelle die folgenden vollstaendigen Projektdateien\n[COREUI_PLANUNGSKONTEXT]", 'n' => 3];
  $w = $spawn($b, ['turn' => $b['turn'], 'steps' => [$pageStep, $planStep([$completePlan]), $buildStep], 'hang' => 'claim']);
  $kill($w, $ready($w));
  $rows = $actions($b);
  crash_test(($rows[2]['state'] ?? '') === 'verified' && ($rows[3]['state'] ?? '') === 'claimed' && ($rows[3]['tool_name'] ?? '') === 'plan_build'
    && ($rows[3]['proof_json'] ?? null) === null,
    'crash during the build: the plan is confirmed, the build claim open without a writer job');
  crash_test(coreui_task_journal_reconcile_store($pdo, $b['uid'], $b['session'], $b['run']) === ['verified' => 0, 'not_saved' => 0, 'drafts' => 0, 'failed' => 0]
    && ($actions($b)[3]['state'] ?? '') === 'claimed', 'the build claim of a live run stays open');
  $age($b, 600);
  coreui_agent_run_reap_stale($pdo, $b['uid'], $b['session']);
  crash_test(coreui_task_journal_reconcile_store($pdo, $b['uid'], $b['session'], $b['run']) === ['verified' => 0, 'not_saved' => 1, 'drafts' => 0, 'failed' => 0]
    && ($actions($b)[3]['state'] ?? '') === 'error', 'the lost worker\'s build is settled as not built');
  crash_test(($journal($b, 'resume_check')['safe'] ?? null) === true
    && str_contains($journal($b, 'resume_context'), 'Schritt 3: plan_build nicht gestartet (Abbruch vor dem Start des Projekt-Writers, '
      . 'mit diesem Schritt keine Projektdateien erstellt; bei Bedarf als neuen Schritt bauen)') && $journal($b, 'builds') === [],
    'the run resumes after the plan, without a build to reuse, and the resumed Core learns nothing was built');
}

// --- 0.9.23: the answer save, before the stream acknowledges it -------------------------------------------------
require_once $root . '/api/console_work_store.php';
/** The saved answers to the run's turn, oldest first. */
$answers = static function (array $ctx) use ($pdo): array {
  $q = $pdo->prepare("SELECT id FROM stu_chat_messages WHERE user_id=? AND session_id=? AND reply_to_id=? AND channel='console' AND deleted_at IS NULL ORDER BY id");
  $q->execute([$ctx['uid'], $ctx['session'], $ctx['turn']]);
  return array_map('intval', $q->fetchAll(PDO::FETCH_COLUMN) ?: []);
};
/** Time passes for the whole run: its start and its last sign of life lie $seconds further back. */
$ageRun = static function (array $ctx, int $seconds) use ($pdo): void {
  $pdo->prepare('UPDATE stu_console_agent_runs SET started_at=DATE_SUB(started_at, INTERVAL ? SECOND), '
    . 'updated_at=DATE_SUB(updated_at, INTERVAL ? SECOND) WHERE run_id=? AND user_id=?')->execute([$seconds, $seconds, $ctx['run'], $ctx['uid']]);
};
/** A step of the turn's work timeline, recorded before the answer (api/console_work_store.php keeps it unbound). */
$workStep = static function (array $ctx) use ($pdo): void {
  $pdo->prepare("INSERT INTO stu_console_work_events (user_id, session_id, turn_id, run_key, kind, state, title) VALUES (?, ?, ?, 'base', 'tool', 'success', 'Datei gespeichert')")
    ->execute([$ctx['uid'], $ctx['session'], $ctx['turn']]);
};
$answerText = 'Die Startseite steht, der Test ist gruen.';
$answerSpec = static fn(array $ctx, string $hang, bool $incomplete = false, string $reason = ''): array
  => ['steps' => [$pageStep], 'hang' => $hang, 'turn' => $ctx['turn'], 'answer' => $answerText, 'incomplete' => $incomplete,
    'reason' => $reason];
{
  // 10. The worker dies inside the answer's own insert transaction: neither the answer nor its binding is saved,
  //     and the run resumes from its confirmed step like any lost run.
  $m = $setup();
  $w = $spawn($m, $answerSpec($m, 'answer_open'));
  $kill($w, $ready($w));
  $run = $runRow($m);
  crash_test($answers($m) === [] && $run['response_message_id'] === null && $run['status'] === 'running' && $run['error_code'] === null,
    'crash inside the answer save: no answer and no binding were saved');
  $age($m, 600);
  crash_test(coreui_agent_run_reap_stale($pdo, $m['uid'], $m['session']) === 1 && $runRow($m)['error_code'] === 'worker_lost',
    'without an answer receipt the reaper ends the run as lost');
  $offered = coreui_task_resume_offer($pdo, $m['uid'], $m['session'], $m['turn']);
  crash_test(($offered['available'] ?? false) === true && ($offered['run_id'] ?? '') === $m['run'] && ($offered['checkpoint'] ?? 0) === 1,
    'the unsaved answer can be continued from the confirmed step');

  // 11. The worker dies after the answer is saved, before it ends its run: the answer's receipt ends the run as the
  //     worker would have, once its worker is gone, and the history shows the run under the answer at once.
  $n = $setup();
  $workStep($n);
  $w = $spawn($n, $answerSpec($n, 'answer_saved'));
  $kill($w, $ready($w));
  $saved = $answers($n);
  $run = $runRow($n);
  crash_test(count($saved) === 1 && (int)$run['response_message_id'] === $saved[0] && $run['status'] === 'running'
    && $run['error_code'] === 'answer_saved', 'crash after the answer save: the answer is bound to its run with its receipt');
  $history = coreui_agent_run_map_for_responses($pdo, $n['uid'], $n['session'], [$saved[0]]);
  $timeline = coreui_work_map_for_responses($pdo, $n['uid'], $n['session'], [$saved[0]]);
  crash_test(($history[$saved[0]]['id'] ?? '') === $n['run'] && count($timeline[$saved[0]] ?? []) === 1,
    'the history finds the run and the work timeline of the saved answer');
  crash_test(coreui_agent_run_reap_stale($pdo, $n['uid'], $n['session']) === 0 && $runRow($n)['status'] === 'running',
    'a fresh sign of life is not ended');
  $ageRun($n, 600);
  crash_test(coreui_agent_run_reap_stale($pdo, $n['uid'], $n['session']) === 1, 'the reaper ends the run of the saved answer');
  $run = $runRow($n);
  crash_test($run['status'] === 'completed' && $run['error_code'] === null && (int)$run['response_message_id'] === $saved[0],
    'the run is completed from the receipt, not lost: ' . json_encode([$run['status'], $run['error_code']]));
  $times = $pdo->prepare('SELECT finished_at < DATE_SUB(NOW(3), INTERVAL 500 SECOND) AS at_save, finished_at >= started_at AS after_start '
    . 'FROM stu_console_agent_runs WHERE run_id=?');
  $times->execute([$n['run']]);
  $time = $times->fetch();
  $history = coreui_agent_run_map_for_responses($pdo, $n['uid'], $n['session'], [$saved[0]]);
  $ms = $history[$saved[0]]['duration_ms'] ?? null;
  crash_test((int)$time['at_save'] === 1 && (int)$time['after_start'] === 1 && is_int($ms) && $ms >= 0 && $ms < 60000,
    'its end time is the answer save, not the moment the loss was noticed');
  $task = $taskRow($n);
  crash_test($task['status'] === 'completed' && ($history[$saved[0]]['task']['status'] ?? '') === 'completed', 'the journal is completed with it');
  crash_test(coreui_agent_run_reap_stale($pdo, $n['uid'], $n['session']) === 0 && coreui_agent_run_active_snapshot($pdo, $n['uid'], $n['session']) === null,
    'ending it twice changes nothing, and reopening the chat offers nothing');
  crash_test(coreui_agent_run_finish_answer($pdo, $n['uid'], $n['session'], $n['run'], $saved[0], false)
    && !coreui_agent_run_finish_answer($pdo, $n['uid'], $n['session'], $n['run'], $saved[0] + 1, false),
    'a worker that was only slow accepts the end from its own answer, never one from another');

  // 12. The same with a saved interruption notice: the run stays an open task, which the answer can continue.
  $o = $setup();
  $w = $spawn($o, $answerSpec($o, 'answer_saved', true));
  $kill($w, $ready($w));
  crash_test($runRow($o)['error_code'] === 'task_incomplete', 'the receipt of an interruption notice says the task is open');
  $ageRun($o, 600);
  coreui_agent_run_reap_stale($pdo, $o['uid'], $o['session']);
  $saved = $answers($o);
  $history = coreui_agent_run_map_for_responses($pdo, $o['uid'], $o['session'], [$saved[0]]);
  crash_test(($history[$saved[0]]['status'] ?? '') === 'interrupted' && ($history[$saved[0]]['error_code'] ?? '') === 'task_incomplete'
    && ($history[$saved[0]]['task']['last_verified_step'] ?? 0) === 1,
    'the run is interrupted as an open task, so the answer offers to continue from step 1');
  crash_test(coreui_agent_run_active_snapshot($pdo, $o['uid'], $o['session']) === null
    && (coreui_task_resume_offer($pdo, $o['uid'], $o['session'], $o['turn'])['reason'] ?? '') === 'run_not_resumable', 'the answered turn is not offered for a resume');
  // 12b. 0.9.25 (#374): the notice explains a failed Core call (HTTP 429). The receipt keeps its class, and the
  //      settlement ends the run as interrupted with that class as its code, never as completed.
  $o2 = $setup();
  $w = $spawn($o2, $answerSpec($o2, 'answer_saved', true, 'provider_rate_limited'));
  $kill($w, $ready($w));
  crash_test($runRow($o2)['error_code'] === 'provider_rate_limited' && $runRow($o2)['status'] === 'running',
    'the receipt of a failed Core call names its class');
  $ageRun($o2, 600);
  crash_test(coreui_agent_run_reap_stale($pdo, $o2['uid'], $o2['session']) === 1, 'the reaper settles it from the receipt');
  $saved = $answers($o2);
  $history = coreui_agent_run_map_for_responses($pdo, $o2['uid'], $o2['session'], [$saved[0]]);
  crash_test($runRow($o2)['status'] === 'interrupted' && $runRow($o2)['error_code'] === 'provider_rate_limited'
    && ($history[$saved[0]]['error_code'] ?? '') === 'provider_rate_limited' && ($history[$saved[0]]['task']['last_verified_step'] ?? 0) === 1,
    'the run is interrupted with the class of the failed call, the task open from step 1: ' . json_encode($runRow($o2)));
  crash_test(coreui_agent_run_finish_answer($pdo, $o2['uid'], $o2['session'], $o2['run'], $saved[0], true, 'provider_rate_limited')
    && $runRow($o2)['status'] === 'interrupted' && $runRow($o2)['error_code'] === 'provider_rate_limited',
    'a slow worker accepts this end and leaves it as it is');

  // 13. A reconnect that holds the turn lock ends the run of the saved answer at once, and only that one.
  $p = $setup();
  $w = $spawn($p, $answerSpec($p, 'answer_saved'));
  $kill($w, $ready($w));
  crash_test(coreui_agent_run_settle_answers($pdo, $p['uid'], $p['session'], 0, $p['turn'] + 1000) === 0
    && coreui_agent_run_settle_answers($pdo, $p['uid'], $p['session'], 0) === 0 && $runRow($p)['status'] === 'running',
    'another turn, or no turn, is not ended without the reaper\'s limit');
  crash_test(coreui_agent_run_settle_answers($pdo, $p['uid'], $p['session'], 0, $p['turn']) === 1
    && $runRow($p)['status'] === 'completed', 'the reconnect ends it at once');

  // 14. A run from before 0.9.23: its worker saved the answer without binding it and died. The run has a checkpoint,
  //     but its turn is answered: reopening the chat offers no resume (its reconnect would only send that answer).
  $q = $setup();
  crash_test($journal($q, 'claim', [1, $page])['status'] === 'claimed'
    && $journal($q, 'finish', [1, $page, 'success', (string)$pageStep['result'], $pageStep['actual']]), 'setup: step 1 confirmed');
  $pdo->prepare("INSERT INTO stu_chat_messages (channel, session_id, user_id, character_id, character_name, message, reply_to_id) VALUES ('console', ?, ?, 'ember', 'Mara', ?, ?)")
    ->execute([$q['session'], $q['uid'], $answerText, $q['turn']]);
  $age($q, 600);
  coreui_agent_run_reap_stale($pdo, $q['uid'], $q['session']);
  crash_test($runRow($q)['status'] === 'interrupted' && $runRow($q)['response_message_id'] === null
    && ($journal($q, 'resume_check')['safe'] ?? false) === true, 'setup: an old lost run with a checkpoint and an unbound answer');
  crash_test(coreui_agent_run_active_snapshot($pdo, $q['uid'], $q['session']) === null
    && (coreui_task_resume_offer($pdo, $q['uid'], $q['session'], $q['turn'])['reason'] ?? '') === 'turn_not_latest', 'a turn with a saved answer is never offered for a resume');

  // 15. and 16.: the run row is locked by another transaction while the answer is saved (the worker does no step
  //     first: its heartbeat would wait for that lock too).
  $holder = crash_pdo($dsn, $dbUser, $dbPass);
  $lockRun = static function (array $ctx) use ($holder): void {
    $holder->prepare('SELECT run_id FROM stu_console_agent_runs WHERE run_id=? FOR UPDATE')->execute([$ctx['run']]);
  };
  $answerLine = static function (int $w) use ($line): array {
    $got = $line($w);
    crash_test(preg_match('/^ANSWER (\d+) (\d+)$/D', $got, $m) === 1, 'the worker saves its answer: ' . $got);
    return [(int)$m[1], (int)$m[2]];
  };
  // 15. Longer than MariaDB waits for a lock: only the receipt's own statement is rolled back, to its savepoint.
  //     The answer is saved, and the worker binds and ends its run as before.
  $s = $setup();
  $holder->beginTransaction();
  $lockRun($s);
  $w = $spawn($s, ['steps' => [], 'lock_wait' => 1] + $answerSpec($s, 'answer_blocked'));
  [$answerId, $wc] = $answerLine($w);
  $result = $line($w);
  $holder->rollBack();
  $kill($w, $wc);
  if ((int)$pdo->query('SELECT @@innodb_rollback_on_timeout')->fetchColumn() === 1) {
    // This server rolls back the whole transaction on a timeout: the save fails as a whole.
    crash_test($result === 'THROWN 1205' && $answers($s) === [], 'a timeout that ended the whole save fails it: ' . $result);
  } else {
    crash_test($result === "SAVED {$answerId} unbound" && $answers($s) === [$answerId] && $runRow($s)['response_message_id'] === null,
      'a lock wait timeout of the receipt rolls back only the receipt, the answer is saved: ' . $result);
    crash_test(coreui_agent_run_bind_response($pdo, $s['uid'], $s['session'], $s['run'], $answerId)
      && coreui_agent_run_finish_answer($pdo, $s['uid'], $s['session'], $s['run'], $answerId, false)
      && $runRow($s)['status'] === 'completed', 'the worker then binds and ends the run as before');
  }
  // 16. A deadlock: the receipt waits for the run row, and the transaction holding it then waits for the new answer.
  //     MariaDB rolls back the lighter transaction as a whole, the answer's. The save fails as a save, and the
  //     receipt never leaves an id of an answer that was rolled back.
  if ((int)$pdo->query('SELECT @@innodb_deadlock_detect')->fetchColumn() === 1) {
    $d = $setup();
    $elsewhere = $setup(); // the weight goes to another chat: its rows' foreign key checks lock that chat's turn only
    $holder->beginTransaction();
    $heavy = $holder->prepare("INSERT INTO stu_console_work_events (user_id, session_id, turn_id, run_key, kind, state, title) VALUES (?, ?, ?, 'base', 'tool', 'success', 'Schritt')");
    for ($i = 0; $i < 50; $i++) $heavy->execute([$elsewhere['uid'], $elsewhere['session'], $elsewhere['turn']]); // the heavier transaction stays
    $lockRun($d);
    $w = $spawn($d, ['steps' => [], 'lock_wait' => 20] + $answerSpec($d, 'answer_blocked'));
    [$answerId, $wc] = $answerLine($w);
    $receiptWaits = $pdo->prepare("SELECT COUNT(*) FROM information_schema.PROCESSLIST WHERE ID=? AND COMMAND IN ('Query','Execute') "
      . "AND INFO LIKE '%UPDATE stu_console_agent_runs r SET r.response_message_id%' AND TIME_MS>=200");
    $deadline = microtime(true) + 20;
    do {
      $receiptWaits->execute([$wc]);
      $blocked = (int)$receiptWaits->fetchColumn() === 1;
      if (!$blocked) usleep(100000);
    } while (!$blocked && microtime(true) < $deadline);
    crash_test($blocked, 'setup: the receipt waits for the locked run row');
    try {
      $probe = $holder->prepare('SELECT id FROM stu_chat_messages WHERE id=? FOR UPDATE');
      $probe->execute([$answerId]);
      $holderGot = $probe->fetchColumn();
    } catch (PDOException $e) {
      crash_test(false, 'setup: MariaDB rolls back the lighter transaction, the answer\'s (' . (string)($e->errorInfo[1] ?? '') . ')');
    }
    $result = $line($w);
    $holder->rollBack();
    $kill($w, $wc);
    crash_test($result === 'THROWN 1213' && $holderGot === false && $answers($d) === [] && $runRow($d)['response_message_id'] === null
      && $runRow($d)['status'] === 'running', 'a deadlock in the receipt fails the save as a whole, never an answer reported as saved: ' . $result);
  }
}

// --- 0.9.24: workers killed during their Core call ----------------------------------------------------------------
// The real Core call of api/chat.php against a fake Core of this test (see --fake-core above), with a model lock
// namespace of its own and a cache folder of its own, both removed again.
require_once $root . '/api/account_delete.php';
$namespace = 'coreai_crash_' . bin2hex(random_bytes(4));
$modelLock = $namespace . ':global_ollama';
$cache = sys_get_temp_dir() . '/coreai-crash-cache-' . bin2hex(random_bytes(6));
crash_test(@mkdir($cache, 0700) && is_dir($cache), 'setup: a cache folder of the test\'s own');
register_shutdown_function(static function () use ($cache): void {
  if (!is_dir($cache)) return;
  $items = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($cache, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
  foreach ($items as $item) $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
  @rmdir($cache);
});
$coreProc = proc_open([PHP_BINARY, '-d', 'display_errors=stderr', __FILE__, '--fake-core'],
  [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $corePipes);
crash_test(is_resource($coreProc), 'the fake Core starts');
stream_set_blocking($corePipes[1], false);
stream_set_blocking($corePipes[2], false);
$workers[] = ['proc' => $coreProc, 'pipes' => $corePipes, 'out' => '', 'err' => ''];
$core = array_key_last($workers);
crash_test(preg_match('/^PORT (\d+)$/D', $line($core), $m) === 1, 'the fake Core listens');
$coreSpec = ['namespace' => $namespace, 'core_port' => (int)$m[1], 'cache' => $cache, 'hang' => 'core_call'];
$coreSay = static function (string $command) use (&$workers, $core): void {
  fwrite($workers[$core]['pipes'][0], $command . "\n");
  fflush($workers[$core]['pipes'][0]);
};
$coreLine = static function (string $kind, float $timeout = 20.0) use ($line, $core): int {
  $got = $line($core, $timeout);
  crash_test(preg_match('/^' . $kind . ' (\d+)$/D', $got, $m) === 1, 'the fake Core reports ' . $kind . ': ' . $got);
  return (int)$m[1];
};
$calling = static function (int $w) use ($line): int {
  $got = $line($w);
  crash_test(preg_match('/^CALL (\d+)$/D', $got, $m) === 1, 'the worker calls its Core: ' . $got);
  return (int)$m[1];
};
$answered = static function (int $w, float $timeout = 30.0) use ($line): array {
  $got = $line($w, $timeout);
  crash_test(str_starts_with($got, 'ANSWERED '), 'the Core call returns: ' . $got);
  return (array)json_decode(substr($got, 9), true);
};
$ticketOf = static function (array $ctx) use ($pdo): array {
  $q = $pdo->prepare('SELECT queue_id, ticket_id, status FROM stu_console_model_queue WHERE run_id=? ORDER BY queue_id DESC LIMIT 1');
  $q->execute([$ctx['run']]);
  return $q->fetch() ?: [];
};
$ticketIs = static function (array $ctx, string $status, float $timeout = 20.0) use ($ticketOf): array {
  $deadline = microtime(true) + $timeout;
  do {
    $row = $ticketOf($ctx);
    if (($row['status'] ?? '') === $status) return $row;
    usleep(50000);
  } while (microtime(true) < $deadline);
  crash_test(false, 'setup: the ticket is ' . $status . ' (it is ' . ($row['status'] ?? 'missing') . ')');
  return [];
};
$lockFree = static function (array $contexts) use ($pdo, $modelLock, $ticketOf): bool {
  $used = $pdo->prepare('SELECT IS_USED_LOCK(?)');
  $used->execute([$modelLock]);
  if ($used->fetchColumn() !== null) return false;
  foreach ($contexts as $ctx) {
    $used->execute([coreui_model_queue_ticket_lock((string)($ticketOf($ctx)['ticket_id'] ?? ''))]);
    if ($used->fetchColumn() !== null) return false;
  }
  return true;
};

{
  // 17. The worker dies during its Core call, after a confirmed step, while another call waits behind it.
  $t = $setup();
  $wt = $spawn($t, ['steps' => [$pageStep]] + $coreSpec);
  $tc = $calling($wt);
  $tCall = $coreLine('CALL_IN');
  $u = $setup();
  $wu = $spawn($u, ['steps' => []] + $coreSpec);
  $uc = $calling($wu);
  $ticketIs($u, 'queued');
  crash_test(($ticketOf($t)['status'] ?? '') === 'running', 'setup: the first call holds the Core, the second waits');
  $kill($wt, $tc);
  $killedAt = microtime(true);
  crash_test($coreLine('CALL_GONE') === $tCall, 'the Core sees the killed worker\'s call end, so it stops working on it');
  $coreLine('CALL_IN');
  crash_test(microtime(true) - $killedAt < 5.0, 'the waiting call reaches the Core at once ('
    . round(microtime(true) - $killedAt, 2) . ' s)');
  crash_test(($ticketOf($t)['status'] ?? '') === 'interrupted' && ($ticketOf($u)['status'] ?? '') === 'running',
    'the killed call\'s ticket ends as interrupted when the next call takes the model');
  crash_test(!coreui_account_delete_busy($pdo, $t['uid']) && coreui_account_delete_busy($pdo, $u['uid']),
    'the killed call keeps no account deletion waiting; the live call does');
  $coreSay('ANSWER');
  $got = $answered($wu);
  crash_test(($got['text'] ?? null) === 'Hallo zurueck' && ($ticketOf($u)['status'] ?? '') === 'completed' && $lockFree([$t, $u]),
    'the next call is answered, ends its ticket and frees the model: ' . json_encode($got));
  $kill($wu, $uc);
  crash_test($answers($t) === [] && coreui_agent_run_reap_stale($pdo, $t['uid'], $t['session']) === 0 && $runRow($t)['status'] === 'running',
    'no answer is saved; with its fresh heartbeat the killed worker\'s run is not yet lost');
  $age($t, 600);
  crash_test(coreui_agent_run_reap_stale($pdo, $t['uid'], $t['session']) === 1 && $runRow($t)['error_code'] === 'worker_lost',
    'without a heartbeat the reaper ends it (worker_lost)');
  $safe = $journal($t, 'resume_check');
  crash_test($safe === ['safe' => true, 'last_step' => 1, 'last_verified_step' => 1, 'checkpoint_version' => 1],
    'a Core call is no side effect: the run resumes from its confirmed step: ' . json_encode($safe));
  $redo = $journal($t, 'claim', [1, $page]);
  crash_test(($redo['status'] ?? '') === 'existing' && ($redo['state'] ?? '') === 'verified', 'the confirmed write is not written again');

  // 18. The worker dies while it waits at the head of the queue: the call behind it is not held up.
  $h = $setup();
  $wh = $spawn($h, ['steps' => []] + $coreSpec);
  $hc = $calling($wh);
  $coreLine('CALL_IN');
  $v = $setup();
  $wv = $spawn($v, ['steps' => []] + $coreSpec);
  $vc = $calling($wv);
  $vTicket = $ticketIs($v, 'queued');
  $x = $setup();
  $wx = $spawn($x, ['steps' => []] + $coreSpec);
  $xc = $calling($wx);
  $xTicket = $ticketIs($x, 'queued');
  crash_test((int)$vTicket['queue_id'] < (int)$xTicket['queue_id'], 'setup: the second call waits at the head, the third behind it');
  $kill($wv, $vc);
  $coreSay('AUTO'); // the first call is answered now, every later call at once
  crash_test(($answered($wh)['text'] ?? null) === 'Hallo zurueck', 'the first call is answered');
  $freeAt = microtime(true);
  $coreLine('CALL_IN');
  $got = $answered($wx);
  crash_test(($got['text'] ?? null) === 'Hallo zurueck' && microtime(true) - $freeAt < 5.0,
    'the call behind the killed waiter gets the Core as soon as it is free (' . round(microtime(true) - $freeAt, 2) . ' s), not 25 seconds later');
  crash_test(($ticketOf($v)['status'] ?? '') === 'interrupted' && $lockFree([$h, $v, $x]), 'the killed waiter\'s ticket ends as interrupted');
  $kill($wh, $hc);
  $kill($wx, $xc);

  // 19. A cancel during the Core call ends the call at once, with its connection, and frees the model.
  $coreSay('HOLD');
  $c = $setup();
  $wc = $spawn($c, ['steps' => []] + $coreSpec);
  $cc = $calling($wc);
  $cCall = $coreLine('CALL_IN');
  $ticketIs($c, 'running');
  $cancel = coreui_agent_run_request_cancel($pdo, $c['uid'], $c['session'], $c['run']);
  $cancelAt = microtime(true);
  crash_test(($cancel['cancel_requested'] ?? false) === true && ($cancel['status'] ?? '') === 'running', 'setup: the cancel is requested');
  $got = $answered($wc, 10.0);
  crash_test(array_key_exists('text', $got) && $got['text'] === null && ($got['err'] ?? '') !== '' && microtime(true) - $cancelAt < 5.0,
    'the Core call returns no answer within seconds (' . round(microtime(true) - $cancelAt, 2) . ' s): ' . json_encode($got));
  crash_test($coreLine('CALL_GONE', 5.0) === $cCall, 'and the Core\'s connection is closed, so the Core stops working on it');
  crash_test(($ticketOf($c)['status'] ?? '') === 'completed' && $lockFree([$c]) && !coreui_account_delete_busy($pdo, $c['uid']),
    'the ticket ends and the model is free');
  $kill($wc, $cc);

  // 20. The worker dies during its Core call and no call comes after it: its ticket still says running, yet the
  //     account's deletion does not wait for it, and the next look at the queue ends it.
  $z = $setup();
  $wz = $spawn($z, ['steps' => []] + $coreSpec);
  $zc = $calling($wz);
  $zCall = $coreLine('CALL_IN');
  $ticketIs($z, 'running');
  $kill($wz, $zc);
  crash_test($coreLine('CALL_GONE') === $zCall, 'the Core sees the killed worker\'s call end');
  crash_test(($ticketOf($z)['status'] ?? '') === 'running' && !coreui_account_delete_busy($pdo, $z['uid']),
    'no call looked at the queue since, yet the account\'s deletion does not wait for the dead call');
  crash_test(coreui_model_queue_settle($pdo, $z['uid']) === 1 && ($ticketOf($z)['status'] ?? '') === 'interrupted' && $lockFree([$z]),
    'the next look at the queue ends its ticket as interrupted');

  // --- 0.9.30: a command in the project's sandbox -------------------------------------------------------------
  // 21. The worker dies after it claimed the command, before the run store queued it: nothing ran, the step is
  //     settled as not started, the run can resume, and the dead worker's fence can never queue it later.
  $n = $setup();
  $np = $project($n);
  coreui_pfiles_write($pdo, $n['uid'], $np, 'index.html', '<h1>Hallo Welt</h1>', 'create');
  $w = $spawn($n, ['steps' => [$pageStep, $test + ['n' => 2]], 'hang' => 'claim']);
  $kill($w, $ready($w));
  $rows = $actions($n);
  crash_test(($rows[2]['state'] ?? '') === 'claimed' && ($rows[2]['proof_json'] ?? null) === null, 'crash after the command claim: step 2 only claimed');
  crash_test($journal($n, 'reconcile_store') === ['verified' => 0, 'not_saved' => 0, 'drafts' => 0, 'failed' => 0]
    && ($actions($n)[2]['state'] ?? '') === 'claimed', 'a live run settles nothing (its worker may still queue the command)');
  $age($n, 600);
  coreui_agent_run_reap_stale($pdo, $n['uid'], $n['session']);
  crash_test($journal($n, 'reconcile_store') === ['verified' => 0, 'not_saved' => 1, 'drafts' => 0, 'failed' => 0],
    'the lost worker\'s command claim without a queued run is settled as not started');
  $proof = json_decode((string)($actions($n)[2]['proof_json'] ?? ''), true);
  crash_test(($actions($n)[2]['state'] ?? '') === 'error' && ($proof['reconciled'] ?? '') === 'run_not_started' && ($proof['verified'] ?? null) === false,
    'its receipt says nothing ran');
  $safe = $journal($n, 'resume_check');
  crash_test($safe === ['safe' => true, 'last_step' => 2, 'last_verified_step' => 1, 'checkpoint_version' => 1],
    'the run can resume from its confirmed page: ' . json_encode($safe));
  crash_test(str_contains($journal($n, 'resume_context'), "Schritt 2: prun nicht gestartet (Abbruch vor dem Start; bei Bedarf als neuen Schritt ausfuehren)"),
    'the resumed Core learns the command did not run');
  $lateFence = ['uid' => $n['uid'], 'session' => $n['session'], 'run' => $n['run'], 'step' => 2,
    'sha256' => coreui_task_journal_tool_sha($test)];
  $runsOf = static function (array $ctx, string $projectId) use ($pdo): int {
    $q = $pdo->prepare('SELECT COUNT(*) FROM stu_console_project_runs WHERE user_id=? AND project_id=?');
    $q->execute([$ctx['uid'], $projectId]);
    return (int)$q->fetchColumn();
  };
  $late = null;
  try { coreui_pruns_enqueue($pdo, $n['uid'], $np, 'npm test', $n['session'], $lateFence); } catch (RuntimeException $e) { $late = $e->getMessage(); }
  crash_test($late === 'task_step_closed' && $runsOf($n, $np) === 0 && !$pdo->inTransaction(),
    'the dead worker\'s fence queues nothing after the settlement');

  // 22. The worker dies while the sandbox runs its command: the claim names the run, it stays open while the run
  //     goes on, and the run's own record settles it once it ends. The command never runs a second time.
  $r = $setup();
  $rp = $project($r);
  coreui_pfiles_write($pdo, $r['uid'], $rp, 'index.html', '<h1>Hallo Welt</h1>', 'create');
  crash_test(($journal($r, 'claim', [1, $test])['status'] ?? '') === 'claimed', 'setup: the command is claimed');
  $fence = coreui_task_journal_run_fence($r['uid'], $r['session'], $test);
  crash_test(is_array($fence) && $fence['step'] === 1 && coreui_task_journal_run_fence($r['uid'], $r['session'], $serve) === null
    && coreui_task_journal_run_fence($r['uid'], $r['session'], ['tool' => 'prun', 'input' => 'rm -rf build']) === null,
    'only exactly the claimed command gets the fence');
  $queued = coreui_pruns_enqueue($pdo, $r['uid'], $rp, 'npm test', $r['session'], $fence);
  $marker = coreui_task_journal_run_marker($actions($r)[1]['proof_json'] ?? null);
  crash_test(($actions($r)[1]['state'] ?? '') === 'claimed' && $marker === ['project_id' => $rp, 'project_run_id' => (int)$queued['id']],
    'the run store records the queued run on the claim, in its own transaction');
  unset($GLOBALS['COREUI_TASK_RUN_FENCE']);
  $pdo->prepare("UPDATE stu_console_project_runs SET status='running', started_at=NOW() WHERE id=?")->execute([(int)$queued['id']]);
  $age($r, 600);
  coreui_agent_run_reap_stale($pdo, $r['uid'], $r['session']);
  crash_test($runRow($r)['status'] === 'interrupted'
    && $journal($r, 'reconcile_store') === ['verified' => 0, 'not_saved' => 0, 'drafts' => 0, 'failed' => 0]
    && ($actions($r)[1]['state'] ?? '') === 'claimed', 'while the sandbox still runs the command, its step stays open');
  crash_test(($journal($r, 'resume_check')['reason'] ?? '') === 'unconfirmed_side_effect'
    && coreui_agent_run_active_snapshot($pdo, $r['uid'], $r['session']) === null, 'and nothing is offered yet');
  $pdo->prepare("UPDATE stu_console_project_runs SET status='done', exit_code=0, finished_at=NOW() WHERE id=?")->execute([(int)$queued['id']]);
  // #374 (0.9.49): the turn's row (its "Fortsetzen" offer) settles the step, no longer the reload's snapshot.
  $snapshot = coreui_task_resume_offer($pdo, $r['uid'], $r['session'], $r['turn']);
  $proof = json_decode((string)($actions($r)[1]['proof_json'] ?? ''), true);
  crash_test(($actions($r)[1]['state'] ?? '') === 'verified' && ($proof['kind'] ?? '') === 'process' && ($proof['reconciled'] ?? '') === 'run_record'
    && ($proof['project_run_id'] ?? 0) === (int)$queued['id'] && ($proof['exit_code'] ?? null) === 0 && ($proof['verified'] ?? null) === true,
    'once the run ended with exit code 0, the reload settles the step from its record: ' . json_encode($proof));
  crash_test(($snapshot['available'] ?? false) === true && ($snapshot['run_id'] ?? '') === $r['run'] && ($snapshot['checkpoint'] ?? 0) === 1
    && $runsOf($r, $rp) === 1 && coreui_agent_run_active_snapshot($pdo, $r['uid'], $r['session']) === null,
    'and offers "Fortsetzen" from its checkpoint, without a second run and without starting it');
  crash_test(str_contains($journal($r, 'resume_context'), 'Schritt 1: prun bestaetigt, Exitcode 0 aus dem Sandbox-Lauf (nicht erneut ausfuehren)'),
    'the resumed Core learns the command passed and is not to run it again');
  crash_test(!$journal($r, 'finish', [1, $test, 'success', "Befehl: npm test\nBeendet mit Exitcode 0 in 0,5 s.", ['exit_code' => 0]]),
    'a late receipt of the dead worker cannot change the settled step');
  // A live worker's own receipt ends the command step and takes the fence with it.
  $k = $setup();
  $kp = $project($k);
  coreui_pfiles_write($pdo, $k['uid'], $kp, 'index.html', '<h1>Hallo Welt</h1>', 'create');
  $journal($k, 'claim', [1, $test]);
  coreui_pruns_enqueue($pdo, $k['uid'], $kp, 'npm test', $k['session'], coreui_task_journal_run_fence($k['uid'], $k['session'], $test));
  crash_test($journal($k, 'finish', [1, $test, 'success', "Befehl: npm test\nBeendet mit Exitcode 0 in 0,5 s.", ['exit_code' => 0]])
    && coreui_task_journal_run_fence($k['uid'], $k['session'], $test) === null && ($actions($k)[1]['state'] ?? '') === 'verified',
    'a finished command step leaves no fence behind');

  // 23. A failed command and a run whose record is gone: an error receipt with its exit code; an unknown outcome.
  $f1 = $setup();
  $f1p = $project($f1);
  coreui_pfiles_write($pdo, $f1['uid'], $f1p, 'index.html', '<h1>Hallo Welt</h1>', 'create');
  $journal($f1, 'claim', [1, $test]);
  $f1Fence = coreui_task_journal_run_fence($f1['uid'], $f1['session'], $test);
  $failedRun = coreui_pruns_enqueue($pdo, $f1['uid'], $f1p, 'npm test', $f1['session'], $f1Fence);
  unset($GLOBALS['COREUI_TASK_RUN_FENCE']);
  $pdo->prepare("UPDATE stu_console_project_runs SET status='done', exit_code=1, finished_at=NOW() WHERE id=?")->execute([(int)$failedRun['id']]);
  $second = null;
  try { coreui_pruns_enqueue($pdo, $f1['uid'], $f1p, 'npm test', $f1['session'], $f1Fence); } catch (RuntimeException $e) { $second = $e->getMessage(); }
  crash_test($second === 'task_step_closed' && $runsOf($f1, $f1p) === 1 && !$pdo->inTransaction(), 'one claim never queues a second run');
  $age($f1, 600);
  coreui_agent_run_reap_stale($pdo, $f1['uid'], $f1['session']);
  crash_test($journal($f1, 'reconcile_store') === ['verified' => 0, 'not_saved' => 0, 'drafts' => 0, 'failed' => 1]
    && ($actions($f1)[1]['state'] ?? '') === 'error', 'a command that ended with exit code 1 is settled as an error receipt');
  crash_test(($journal($f1, 'resume_check')['safe'] ?? false) === false
    && ($journal($f1, 'resume_check')['reason'] ?? '') === 'no_verified_checkpoint', 'with no confirmed step there is nothing to resume from');
  $f2 = $setup();
  $f2p = $project($f2);
  coreui_pfiles_write($pdo, $f2['uid'], $f2p, 'index.html', '<h1>Hallo Welt</h1>', 'create');
  $journal($f2, 'claim', [1, $page]);
  $journal($f2, 'finish', [1, $page, 'success', 'Datei index.html angelegt (Stand 1, 20 Bytes).', ['file_revision' => 1,
    'file_sha256' => hash('sha256', '<h1>Hallo Welt</h1>')]]);
  $journal($f2, 'claim', [2, $test]);
  $goneRun = coreui_pruns_enqueue($pdo, $f2['uid'], $f2p, 'npm test', $f2['session'], coreui_task_journal_run_fence($f2['uid'], $f2['session'], $test));
  unset($GLOBALS['COREUI_TASK_RUN_FENCE']);
  $pdo->prepare("UPDATE stu_console_project_runs SET status='done', exit_code=2, finished_at=NOW() WHERE id=?")->execute([(int)$goneRun['id']]);
  $age($f2, 600);
  coreui_agent_run_reap_stale($pdo, $f2['uid'], $f2['session']);
  $journal($f2, 'reconcile_store');
  crash_test(str_contains($journal($f2, 'resume_context'), 'Schritt 2: prun beendet mit Exitcode 2 (Ergebnis aus dem Sandbox-Lauf; '
    . 'nach einer Korrektur als neuen Schritt ausfuehren)'), 'the resumed Core learns the exit code of the failed command');
  $f3 = $setup();
  $f3p = $project($f3);
  coreui_pfiles_write($pdo, $f3['uid'], $f3p, 'index.html', '<h1>Hallo Welt</h1>', 'create');
  $journal($f3, 'claim', [1, $page]);
  $journal($f3, 'finish', [1, $page, 'success', 'Datei index.html angelegt (Stand 1, 20 Bytes).', ['file_revision' => 1,
    'file_sha256' => hash('sha256', '<h1>Hallo Welt</h1>')]]);
  $journal($f3, 'claim', [2, $test]);
  $lostRun = coreui_pruns_enqueue($pdo, $f3['uid'], $f3p, 'npm test', $f3['session'], coreui_task_journal_run_fence($f3['uid'], $f3['session'], $test));
  unset($GLOBALS['COREUI_TASK_RUN_FENCE']);
  $pdo->prepare('DELETE FROM stu_console_project_runs WHERE id=?')->execute([(int)$lostRun['id']]);
  $age($f3, 600);
  coreui_agent_run_reap_stale($pdo, $f3['uid'], $f3['session']);
  crash_test($journal($f3, 'reconcile_store') === ['verified' => 0, 'not_saved' => 0, 'drafts' => 0, 'failed' => 1]
    && ($actions($f3)[2]['state'] ?? '') === 'uncertain' && ($journal($f3, 'resume_check')['reason'] ?? '') === 'unconfirmed_side_effect',
    'a run whose record is gone stays uncertain and blocks the resume: its outcome is unknown');

  // --- 0.9.33: process steps in the project's sandbox ---------------------------------------------------------
  $zero = ['verified' => 0, 'not_saved' => 0, 'drafts' => 0, 'failed' => 0];
  $kindOf = static function (array $ctx, int $step) use ($pdo): string {
    $q = $pdo->prepare('SELECT proof_kind FROM stu_console_task_actions WHERE run_id=? AND step_no=?');
    $q->execute([$ctx['run'], $step]);
    return (string)$q->fetchColumn();
  };
  $procsOf = static function (array $ctx, string $projectId) use ($pdo): array {
    $q = $pdo->prepare('SELECT id, status, error FROM stu_console_project_procs WHERE user_id=? AND project_id=? ORDER BY id');
    $q->execute([$ctx['uid'], $projectId]);
    return $q->fetchAll() ?: [];
  };
  $proofOf = static fn(array $ctx, int $step): array => json_decode((string)($actions($ctx)[$step]['proof_json'] ?? ''), true) ?: [];
  /** A chat with its project, its saved page and that page's confirmed step 1. */
  $withPage = static function () use ($setup, $project, $pdo, $journal, $page): array {
    $ctx = $setup();
    $ctx['project'] = $project($ctx);
    coreui_pfiles_write($pdo, $ctx['uid'], $ctx['project'], 'index.html', '<h1>Hallo Welt</h1>', 'create');
    $journal($ctx, 'claim', [1, $page]);
    crash_test($journal($ctx, 'finish', [1, $page, 'success', 'Datei index.html angelegt (Stand 1, 20 Bytes).', ['file_revision' => 1,
      'file_sha256' => hash('sha256', '<h1>Hallo Welt</h1>')]]), 'setup: the page is confirmed as step 1');
    return $ctx;
  };
  /** A process of the chat's project that the sandbox runs (as tools/ember_project_procs.py marks it), with a fresh beat. */
  $running = static function (array $ctx, string $command, ?int $port = null) use ($pdo): int {
    $proc = coreui_pprocs_start($pdo, $ctx['uid'], $ctx['project'], $command, $port);
    $pdo->prepare("UPDATE stu_console_project_procs SET status='running', started_at=NOW(), beat_at=NOW() WHERE id=?")->execute([(int)$proc['id']]);
    return (int)$proc['id'];
  };
  $lost = static function (array $ctx) use ($pdo, $age): void {
    $age($ctx, 600);
    crash_test(coreui_agent_run_reap_stale($pdo, $ctx['uid'], $ctx['session']) === 1, 'the reaper ends the lost worker\'s run');
  };

  // 24. The worker dies after it claimed a server start, before the process store started it: nothing was started,
  //     the step is settled as not done, the run can resume, and the dead worker's fence can never start it later.
  $s1 = $setup();
  $s1p = $project($s1);
  coreui_pfiles_write($pdo, $s1['uid'], $s1p, 'index.html', '<h1>Hallo Welt</h1>', 'create');
  $w = $spawn($s1, ['steps' => [$pageStep, $serve + ['n' => 2]], 'hang' => 'claim']);
  $kill($w, $ready($w));
  crash_test(($actions($s1)[2]['state'] ?? '') === 'claimed' && $kindOf($s1, 2) === 'proc_fence' && ($actions($s1)[2]['proof_json'] ?? null) === null,
    'crash after the server start claim: step 2 only claimed, as a process claim');
  crash_test($journal($s1, 'reconcile_store') === $zero && ($actions($s1)[2]['state'] ?? '') === 'claimed',
    'a live run settles nothing (its worker may still start the server)');
  $lost($s1);
  crash_test($journal($s1, 'reconcile_store') === ['verified' => 0, 'not_saved' => 1, 'drafts' => 0, 'failed' => 0],
    'the lost worker\'s server start without a process is settled as not done');
  $proof = $proofOf($s1, 2);
  crash_test(($actions($s1)[2]['state'] ?? '') === 'error' && $kindOf($s1, 2) === 'http' && ($proof['reconciled'] ?? '') === 'proc_not_started'
    && ($proof['verified'] ?? null) === false, 'its receipt says nothing was started: ' . json_encode($proof));
  $safe = $journal($s1, 'resume_check');
  crash_test($safe === ['safe' => true, 'last_step' => 2, 'last_verified_step' => 1, 'checkpoint_version' => 1],
    'the run can resume from its confirmed page: ' . json_encode($safe));
  crash_test(str_contains($journal($s1, 'resume_context'), 'Schritt 2: pserver_start nicht ausgefuehrt (Abbruch vor der Ausfuehrung; '
    . 'bei Bedarf als neuen Schritt ausfuehren)'), 'the resumed Core learns the server was not started');
  $deadFence = ['uid' => $s1['uid'], 'session' => $s1['session'], 'run' => $s1['run'], 'step' => 2, 'tool' => 'pserver_start',
    'sha256' => coreui_task_journal_tool_sha($serve)];
  $late = null;
  try { coreui_pprocs_start($pdo, $s1['uid'], $s1p, 'npm start', 8080, $deadFence); } catch (RuntimeException $e) { $late = $e->getMessage(); }
  crash_test($late === 'task_step_closed' && $procsOf($s1, $s1p) === [] && !$pdo->inTransaction(),
    'the dead worker\'s fence starts nothing after the settlement');

  // 25. The worker dies while its real server start (api/project_file_tools.php) waits for the sandbox: the claim
  //     names the process, it stays open while the process waits, and the process's own record settles it: a running
  //     server is named without a confirmed HTTP check, and it is never started a second time.
  $s2 = $setup();
  $s2p = $project($s2);
  coreui_pfiles_write($pdo, $s2['uid'], $s2p, 'index.html', '<h1>Hallo Welt</h1>', 'create');
  $w = $spawn($s2, ['steps' => [$pageStep, $serve + ['n' => 2, 'proc' => true]]]);
  $kill($w, $ready($w));
  $procs2 = $procsOf($s2, $s2p);
  $marker = coreui_task_journal_proc_marker($actions($s2)[2]['proof_json'] ?? null);
  crash_test(count($procs2) === 1 && $procs2[0]['status'] === 'queued' && ($actions($s2)[2]['state'] ?? '') === 'claimed'
    && $kindOf($s2, 2) === 'proc_commit' && $marker === ['project_id' => $s2p, 'proc_id' => (int)$procs2[0]['id'], 'action' => 'start'],
    'the process store recorded the queued server on the claim, in its own transaction: ' . json_encode([$procs2, $marker]));
  $s2Proc = (int)$procs2[0]['id'];
  $lost($s2);
  crash_test($journal($s2, 'reconcile_store') === $zero && ($actions($s2)[2]['state'] ?? '') === 'claimed',
    'while the server waits for the sandbox, its step stays open');
  crash_test(($journal($s2, 'resume_check')['reason'] ?? '') === 'unconfirmed_side_effect'
    && coreui_agent_run_active_snapshot($pdo, $s2['uid'], $s2['session']) === null, 'and nothing is offered yet');
  $pdo->prepare("UPDATE stu_console_project_procs SET status='running', started_at=NOW(), beat_at=NOW() WHERE id=?")->execute([$s2Proc]);
  $snapshot = coreui_task_resume_offer($pdo, $s2['uid'], $s2['session'], $s2['turn']);
  $proof = $proofOf($s2, 2);
  crash_test(($actions($s2)[2]['state'] ?? '') === 'error' && $kindOf($s2, 2) === 'http' && ($proof['reconciled'] ?? '') === 'proc_record'
    && ($proof['action'] ?? '') === 'start' && ($proof['proc_id'] ?? 0) === $s2Proc && ($proof['run_status'] ?? '') === 'running'
    && ($proof['port'] ?? 0) === 8080 && ($proof['http_verified'] ?? null) === false && ($proof['verified'] ?? null) === false,
    'once the sandbox runs the server, the reload settles the step from its record, without a confirmed HTTP check: ' . json_encode($proof));
  crash_test(($snapshot['available'] ?? false) === true && ($snapshot['run_id'] ?? '') === $s2['run'] && ($snapshot['checkpoint'] ?? 0) === 1
    && count($procsOf($s2, $s2p)) === 1 && coreui_agent_run_active_snapshot($pdo, $s2['uid'], $s2['session']) === null,
    'and offers "Fortsetzen" from its checkpoint, without a second server and without starting it');
  crash_test(str_contains($journal($s2, 'resume_context'), 'Schritt 2: pserver_start: Server laeuft (Prozess-ID ' . $s2Proc . ', Port 8080), '
    . 'HTTP nicht geprueft (aus dem Prozessprotokoll; nicht erneut starten, mit [SERVER_ABRUF: /] pruefen)'),
    'the resumed Core learns the server runs, is not to start it again and is to check it with a fetch');
  crash_test(!$journal($s2, 'finish', [2, $serve, 'success', "Laeuft.\nHTTP-Pruefung GET /: 200 (Server erreichbar).", ['http_code' => 200]]),
    'a late receipt of the dead worker cannot change the settled step');

  // 26. A program's start: running is confirmed, one claim never starts a second process, and a process that never
  //     left the queue (no sandbox worker took it) or whose record is gone is no confirmed start.
  $prog = ['tool' => 'pproc_start', 'input' => 'python3 frage.py'];
  $s3 = $setup();
  $s3['project'] = $project($s3);
  coreui_pfiles_write($pdo, $s3['uid'], $s3['project'], 'frage.py', 'print(input())', 'create');
  crash_test(($journal($s3, 'claim', [1, $prog])['status'] ?? '') === 'claimed' && $kindOf($s3, 1) === 'proc_fence',
    'setup: the program start is claimed as a process claim');
  $fence = coreui_task_journal_proc_fence($s3['uid'], $s3['session'], $prog);
  crash_test(is_array($fence) && $fence['step'] === 1 && $fence['tool'] === 'pproc_start'
    && coreui_task_journal_proc_fence($s3['uid'], $s3['session'], $serve) === null
    && coreui_task_journal_proc_fence($s3['uid'], $s3['session'], ['tool' => 'pproc_start', 'input' => 'python3 anders.py']) === null
    && coreui_task_journal_proc_fence($s3['uid'] + 1, $s3['session'], $prog) === null
    && coreui_task_journal_run_fence($s3['uid'], $s3['session'], $test) === null,
    'only exactly the claimed process step gets the fence');
  $started = coreui_pprocs_start($pdo, $s3['uid'], $s3['project'], 'python3 frage.py', null, $fence);
  unset($GLOBALS['COREUI_TASK_PROC_FENCE']);
  $pdo->prepare("UPDATE stu_console_project_procs SET status='exited', exit_code=0, started_at=NOW(), finished_at=NOW() WHERE id=?")
    ->execute([(int)$started['id']]);
  $second = null;
  try { coreui_pprocs_start($pdo, $s3['uid'], $s3['project'], 'python3 frage.py', null, $fence); } catch (RuntimeException $e) { $second = $e->getMessage(); }
  crash_test($second === 'task_step_closed' && count($procsOf($s3, $s3['project'])) === 1 && !$pdo->inTransaction(),
    'one claim never starts a second process');
  $pdo->prepare("UPDATE stu_console_project_procs SET status='running', exit_code=NULL, finished_at=NULL, beat_at=NOW() WHERE id=?")
    ->execute([(int)$started['id']]);
  $lost($s3);
  $proof = $proofOf($s3, 1);
  crash_test($journal($s3, 'reconcile_store') === ['verified' => 1, 'not_saved' => 0, 'drafts' => 0, 'failed' => 0]
    && ($actions($s3)[1]['state'] ?? '') === 'verified' && $kindOf($s3, 1) === 'process'
    && ($proofOf($s3, 1)['run_status'] ?? '') === 'running' && ($proofOf($s3, 1)['verified'] ?? null) === true,
    'a running program is settled as a confirmed start: ' . json_encode($proofOf($s3, 1)));
  crash_test(($journal($s3, 'resume_check')['safe'] ?? false) === true && str_contains($journal($s3, 'resume_context'),
    'Schritt 1: pproc_start bestaetigt, Prozess-ID ' . (int)$started['id'] . ' laeuft (aus dem Prozessprotokoll; nicht erneut starten)'),
    'the run resumes from it, and the resumed Core learns the program runs');
  $s4 = $withPage();
  $journal($s4, 'claim', [2, $prog]);
  $queuedProc = coreui_pprocs_start($pdo, $s4['uid'], $s4['project'], 'python3 frage.py', null,
    coreui_task_journal_proc_fence($s4['uid'], $s4['session'], $prog));
  unset($GLOBALS['COREUI_TASK_PROC_FENCE']);
  $pdo->prepare('UPDATE stu_console_project_procs SET created_at=DATE_SUB(NOW(), INTERVAL ? SECOND) WHERE id=?')
    ->execute([COREUI_PPROCS_QUEUE_SECONDS + 60, (int)$queuedProc['id']]);
  $lost($s4);
  $settled4 = $journal($s4, 'reconcile_store');
  $procs4 = $procsOf($s4, $s4['project']);
  crash_test($settled4 === ['verified' => 0, 'not_saved' => 0, 'drafts' => 0, 'failed' => 1]
    && ($actions($s4)[2]['state'] ?? '') === 'error' && ($procs4[0]['status'] ?? '') === 'error' && ($procs4[0]['error'] ?? '') === 'no_worker',
    'a process that never left the queue is ended by the process store\'s own rule and settled as an error receipt');
  crash_test(str_contains($journal($s4, 'resume_context'), 'Schritt 2: pproc_start: Prozess-ID ' . (int)$queuedProc['id'] . ' laeuft nicht '
    . '(Status error (no_worker), ohne Exitcode; Ergebnis aus dem Prozessprotokoll; nach einer Korrektur als neuen Schritt ausfuehren)'),
    'the resumed Core learns the program did not run, and why');
  // The sandbox worker may end a process with the text of an error (paths, a daemon's message): only the store's own
  // codes reach the receipt and the resumed Core.
  $s4b = $withPage();
  $journal($s4b, 'claim', [2, $prog]);
  $failedProc = coreui_pprocs_start($pdo, $s4b['uid'], $s4b['project'], 'python3 frage.py', null,
    coreui_task_journal_proc_fence($s4b['uid'], $s4b['session'], $prog));
  unset($GLOBALS['COREUI_TASK_PROC_FENCE']);
  $pdo->prepare("UPDATE stu_console_project_procs SET status='error', error=?, finished_at=NOW() WHERE id=?")
    ->execute(['Error response from daemon: /var/lib/docker/geheim', (int)$failedProc['id']]);
  $lost($s4b);
  crash_test($journal($s4b, 'reconcile_store') === ['verified' => 0, 'not_saved' => 0, 'drafts' => 0, 'failed' => 1]
    && !array_key_exists('proc_error', $proofOf($s4b, 2)) && !str_contains((string)($actions($s4b)[2]['proof_json'] ?? ''), 'geheim')
    && !str_contains($journal($s4b, 'resume_context'), 'geheim') && str_contains($journal($s4b, 'resume_context'),
      'Schritt 2: pproc_start: Prozess-ID ' . (int)$failedProc['id'] . ' laeuft nicht (Status error, ohne Exitcode; '),
    'the text of a process error never reaches the receipt or the resumed Core, only the store\'s own codes');
  $s5 = $withPage();
  $journal($s5, 'claim', [2, $prog]);
  $goneProc = coreui_pprocs_start($pdo, $s5['uid'], $s5['project'], 'python3 frage.py', null,
    coreui_task_journal_proc_fence($s5['uid'], $s5['session'], $prog));
  unset($GLOBALS['COREUI_TASK_PROC_FENCE']);
  $pdo->prepare('DELETE FROM stu_console_project_procs WHERE id=?')->execute([(int)$goneProc['id']]);
  $lost($s5);
  crash_test($journal($s5, 'reconcile_store') === ['verified' => 0, 'not_saved' => 0, 'drafts' => 0, 'failed' => 1]
    && ($actions($s5)[2]['state'] ?? '') === 'uncertain' && ($journal($s5, 'resume_check')['reason'] ?? '') === 'unconfirmed_side_effect',
    'a process whose record is gone stays uncertain and blocks the resume: its outcome is unknown');
  // A live worker's own receipt ends the process step and takes the fence with it.
  $k2 = $withPage();
  $journal($k2, 'claim', [2, $prog]);
  coreui_pprocs_start($pdo, $k2['uid'], $k2['project'], 'python3 frage.py', null, coreui_task_journal_proc_fence($k2['uid'], $k2['session'], $prog));
  crash_test($journal($k2, 'finish', [2, $prog, 'success', "Befehl: python3 frage.py\nLaeuft.", []])
    && coreui_task_journal_proc_fence($k2['uid'], $k2['session'], $prog) === null && ($actions($k2)[2]['state'] ?? '') === 'verified',
    'a finished process step leaves no fence behind');

  // 27. Input to a running program: a line the sandbox worker took is confirmed, a line the program can no longer take
  //     is an error receipt, and an input claim can never record a start.
  $say = ['tool' => 'pproc_input', 'input' => 'Mara'];
  $s6 = $setup();
  $s6['project'] = $project($s6);
  coreui_pfiles_write($pdo, $s6['uid'], $s6['project'], 'frage.py', 'print(input())', 'create');
  $s6Proc = $running($s6, 'python3 frage.py');
  $journal($s6, 'claim', [1, $say]);
  $fence = coreui_task_journal_proc_fence($s6['uid'], $s6['session'], $say);
  $wrong = null;
  $pdo->beginTransaction();
  try {
    coreui_task_journal_proc_lock($pdo, $fence);
    coreui_task_journal_proc_commit($pdo, $fence, $s6['project'], $s6Proc, 'start');
  } catch (RuntimeException $e) {
    $wrong = $e->getMessage();
  }
  $pdo->rollBack();
  crash_test($wrong === 'task_step_closed' && $kindOf($s6, 1) === 'proc_fence', 'an input claim can never record a start');
  coreui_pprocs_input($pdo, $s6['uid'], $s6['project'], $s6Proc, 'Mara', true, $fence);
  unset($GLOBALS['COREUI_TASK_PROC_FENCE']);
  $q = $pdo->prepare('SELECT id FROM stu_console_project_proc_input WHERE proc_id=? ORDER BY id');
  $q->execute([$s6Proc]);
  $inputIds = array_map('intval', $q->fetchAll(PDO::FETCH_COLUMN) ?: []);
  crash_test(count($inputIds) === 1 && coreui_task_journal_proc_marker($actions($s6)[1]['proof_json'] ?? null)
    === ['project_id' => $s6['project'], 'proc_id' => $s6Proc, 'action' => 'input', 'input_id' => $inputIds[0]],
    'the process store recorded the input line on the claim, in its own transaction');
  $lost($s6);
  crash_test($journal($s6, 'reconcile_store') === $zero && ($actions($s6)[1]['state'] ?? '') === 'claimed',
    'while the running program has not taken the line yet, its step stays open');
  $pdo->prepare('UPDATE stu_console_project_proc_input SET sent_at=NOW() WHERE id=?')->execute([$inputIds[0]]);
  crash_test($journal($s6, 'reconcile_store') === ['verified' => 1, 'not_saved' => 0, 'drafts' => 0, 'failed' => 0]
    && ($actions($s6)[1]['state'] ?? '') === 'verified' && ($proofOf($s6, 1)['delivered'] ?? null) === true,
    'a line the sandbox worker took is settled as a confirmed input');
  crash_test(str_contains($journal($s6, 'resume_context'), 'Schritt 1: pproc_input bestaetigt, Eingabe an Prozess-ID ' . $s6Proc
    . ' zugestellt (aus dem Prozessprotokoll; nicht erneut senden)'), 'the resumed Core learns the line arrived and is not to send it again');
  $s7 = $withPage();
  $s7Proc = $running($s7, 'python3 frage.py');
  $journal($s7, 'claim', [2, $say]);
  coreui_pprocs_input($pdo, $s7['uid'], $s7['project'], $s7Proc, 'Mara', true, coreui_task_journal_proc_fence($s7['uid'], $s7['session'], $say));
  unset($GLOBALS['COREUI_TASK_PROC_FENCE']);
  $pdo->prepare("UPDATE stu_console_project_procs SET status='exited', exit_code=1, finished_at=NOW() WHERE id=?")->execute([$s7Proc]);
  $lost($s7);
  crash_test($journal($s7, 'reconcile_store') === ['verified' => 0, 'not_saved' => 0, 'drafts' => 0, 'failed' => 1]
    && ($actions($s7)[2]['state'] ?? '') === 'error' && ($proofOf($s7, 2)['delivered'] ?? null) === false,
    'a line the ended program could no longer take is settled as an error receipt');
  crash_test(str_contains($journal($s7, 'resume_context'), 'Schritt 2: pproc_input ohne bestaetigte Zustellung (Prozess-ID ' . $s7Proc
    . ' laeuft nicht mehr; bei Bedarf nach einem neuen Start erneut senden)'), 'the resumed Core learns the line is not confirmed');

  // 28. A stop is confirmed once the process no longer runs, also when the process store ended it because its sandbox
  //     worker was gone; a read the worker did not finish changed nothing and no longer blocks the resume.
  $halt = ['tool' => 'pproc_stop', 'input' => ''];
  $s8 = $withPage();
  $s8Proc = $running($s8, 'python3 -m http.server 8080', 8080);
  $journal($s8, 'claim', [2, $halt]);
  coreui_pprocs_stop($pdo, $s8['uid'], $s8['project'], $s8Proc, coreui_task_journal_proc_fence($s8['uid'], $s8['session'], $halt));
  unset($GLOBALS['COREUI_TASK_PROC_FENCE']);
  crash_test(coreui_task_journal_proc_marker($actions($s8)[2]['proof_json'] ?? null)
    === ['project_id' => $s8['project'], 'proc_id' => $s8Proc, 'action' => 'stop'], 'the process store recorded the stop on the claim');
  $lost($s8);
  crash_test($journal($s8, 'reconcile_store') === $zero && ($actions($s8)[2]['state'] ?? '') === 'claimed',
    'while the server has not ended yet, the stop step stays open');
  $pdo->prepare('UPDATE stu_console_project_procs SET beat_at=DATE_SUB(NOW(), INTERVAL ? SECOND) WHERE id=?')
    ->execute([COREUI_PPROCS_BEAT_SECONDS + 60, $s8Proc]);
  crash_test($journal($s8, 'reconcile_store') === ['verified' => 1, 'not_saved' => 0, 'drafts' => 0, 'failed' => 0]
    && ($actions($s8)[2]['state'] ?? '') === 'verified' && ($proofOf($s8, 2)['proc_error'] ?? '') === 'worker_lost',
    'a server whose sandbox worker is gone is ended by the store\'s own rule, and the stop is confirmed: ' . json_encode($proofOf($s8, 2)));
  crash_test(str_contains($journal($s8, 'resume_context'), 'Schritt 2: pproc_stop bestaetigt, Prozess-ID ' . $s8Proc
    . ' laeuft nicht mehr (aus dem Prozessprotokoll)'), 'the resumed Core learns the server no longer runs');
  $fetch = ['tool' => 'pserver_fetch', 'input' => '/'];
  $s9 = $withPage();
  $journal($s9, 'claim', [2, $fetch]);
  crash_test($kindOf($s9, 2) === 'read_claim' && $journal($s9, 'reconcile_store') === $zero && ($actions($s9)[2]['state'] ?? '') === 'claimed',
    'a reading step is marked when it is claimed, and a live run leaves it open');
  $lost($s9);
  crash_test($journal($s9, 'reconcile_store') === ['verified' => 0, 'not_saved' => 1, 'drafts' => 0, 'failed' => 0]
    && ($actions($s9)[2]['state'] ?? '') === 'error' && $kindOf($s9, 2) === 'http'
    && ($proofOf($s9, 2)['reconciled'] ?? '') === 'read_not_finished', 'the lost worker\'s server fetch is settled as not finished');
  $open = $journal($s9, 'open_checks');
  crash_test(($journal($s9, 'resume_check')['safe'] ?? false) === true && is_array($open) && count($open) === 1 && $open[0]['step'] === 2
    && $open[0]['tool'] === 'pserver_fetch', 'the run resumes, and the unfinished fetch stays an open check it has to pass again');
  crash_test(str_contains($journal($s9, 'resume_context'), 'Schritt 2: pserver_fetch nicht abgeschlossen (nur gelesen, nichts veraendert; '
    . 'bei Bedarf erneut ausfuehren)'), 'the resumed Core learns the fetch did not finish and changed nothing');
}

// --- 0.9.34: version steps (save a version, create or switch a working state, merge one) ------------------------
{
  $save = ['tool' => 'pvcs_commit', 'input' => 'Startseite fertig'];
  $vcsStep = static fn(array $tool, int $n, string $expect): array => $tool + ['n' => $n, 'vcs' => true, 'expect' => $expect,
    'state' => 'success', 'result' => 'Version gesichert.'];
  /** A chat project whose version history starts empty, so the page of step 1 is an unsaved change. */
  $vcsProject = static function (array $ctx) use ($project, $pdo): string {
    $id = $project($ctx);
    coreui_pvcs_init($pdo, $ctx['uid'], $id);
    return $id;
  };
  $versions = static function (string $projectId) use ($pdo): array {
    $q = $pdo->prepare('SELECT id, message, author, merge_parent_id FROM stu_console_project_commits WHERE project_id=? ORDER BY id');
    $q->execute([$projectId]);
    return $q->fetchAll() ?: [];
  };
  $branches = static function (string $projectId) use ($pdo): array {
    $q = $pdo->prepare('SELECT b.name FROM stu_console_project_branches b WHERE b.project_id=? ORDER BY b.id');
    $q->execute([$projectId]);
    return array_map('strval', $q->fetchAll(PDO::FETCH_COLUMN) ?: []);
  };
  $activeName = static function (string $projectId) use ($pdo): string {
    $q = $pdo->prepare('SELECT b.name FROM stu_console_project_vcs v JOIN stu_console_project_branches b ON b.id=v.active_branch_id '
      . 'WHERE v.project_id=?');
    $q->execute([$projectId]);
    return (string)$q->fetchColumn();
  };
  $lateFence = static fn(array $ctx, int $step, array $tool): array => ['uid' => $ctx['uid'], 'session' => $ctx['session'],
    'run' => $ctx['run'], 'step' => $step, 'tool' => $tool['tool'], 'sha256' => coreui_task_journal_tool_sha($tool)];

  // 29. The worker dies inside the version store's transaction: MariaDB rolls the version back with its marker, the
  //     step is settled as not done, the run resumes from step 1, and the dead claim can never save it later.
  $v1 = $setup();
  $v1p = $vcsProject($v1);
  $w = $spawn($v1, ['steps' => [$storeStep($page, 1), $vcsStep($save, 2, 'Version gesichert')], 'hang' => 'vcs_open']);
  $kill($w, $ready($w));
  crash_test(($actions($v1)[1]['state'] ?? '') === 'verified' && ($actions($v1)[2]['state'] ?? '') === 'claimed'
    && $kindOf($v1, 2) === 'vcs_fence' && ($actions($v1)[2]['proof_json'] ?? null) === null && $versions($v1p) === [],
    'crash inside the version store: step 1 confirmed, step 2 open, no version and no marker');
  crash_test($journal($v1, 'reconcile_store') === $zero && ($actions($v1)[2]['state'] ?? '') === 'claimed',
    'a version step of a live run stays open');
  $lost($v1);
  crash_test($journal($v1, 'reconcile_store') === ['verified' => 0, 'not_saved' => 1, 'drafts' => 0, 'failed' => 0]
    && ($actions($v1)[2]['state'] ?? '') === 'error' && $kindOf($v1, 2) === 'version'
    && ($proofOf($v1, 2)['reconciled'] ?? '') === 'vcs_not_done' && ($proofOf($v1, 2)['verified'] ?? null) === false,
    'the lost worker\'s version step is settled as not done: ' . json_encode($actions($v1)[2] ?? null));
  $task = $taskRow($v1);
  crash_test((int)$task['checkpoint_version'] === 1 && (int)$task['last_step'] === 2 && (int)$task['last_verified_step'] === 1
    && ($journal($v1, 'resume_check')['safe'] ?? false) === true, 'the run resumes from the confirmed step 1');
  $context = $journal($v1, 'resume_context');
  crash_test(str_contains($context, 'Schritt 2: pvcs_commit nicht ausgefuehrt (Abbruch vor der Aenderung, Versionen und '
    . 'Arbeitsstaende unveraendert; bei Bedarf als neuen Schritt ausfuehren)') && !str_contains($context, 'Startseite fertig'),
    'the resumed Core learns the version was not saved, without its message');
  $refused = '';
  try {
    coreui_pvcs_commit($pdo, $v1['uid'], $v1p, 'Startseite fertig', 'mara', $lateFence($v1, 2, $save));
  } catch (RuntimeException $e) {
    $refused = $e->getMessage();
  }
  crash_test($refused === 'task_step_closed' && $versions($v1p) === [], 'the dead worker\'s claim saves nothing after the settlement');
  // The refusal comes first, before the version store changes anything: the claim's own lock refuses it.
  $first = [];
  foreach ([static fn() => coreui_task_journal_vcs_lock($pdo, $lateFence($v1, 2, $save)),
      static fn() => coreui_pvcs_fence_lock($pdo, $v1['uid'], $lateFence($v1, 2, $save))] as $lock) {
    $pdo->beginTransaction();
    try {
      $lock();
      $first[] = 'locked';
    } catch (RuntimeException $e) {
      $first[] = $e->getMessage();
    } finally {
      $pdo->rollBack();
    }
  }
  $outside = '';
  try {
    coreui_task_journal_vcs_lock($pdo, $lateFence($v1, 2, $save));
  } catch (RuntimeException $e) {
    $outside = $e->getMessage();
  }
  crash_test($first === ['task_step_closed', 'task_step_closed'] && $outside === 'task_step_closed',
    'the lock of a settled version claim refuses at once, and never outside a transaction: ' . json_encode($first));
  crash_test(($journal($v1, 'resume_claim')['ok'] ?? false) === true && ($journal($v1, 'claim', [3, $save])['status'] ?? '') === 'claimed',
    'the resumed worker saves the version as a new step');
  $text = coreui_pftools_run($pdo, $v1['uid'], $v1['session'], $save);
  crash_test(str_starts_with($text, 'Version gesichert: "Startseite fertig"') && $kindOf($v1, 3) === 'vcs_commit'
    && ($journal($v1, 'finish', [3, $save, 'success', $text]) === true) && count($versions($v1p)) === 1
    && coreui_task_journal_vcs_fence($v1['uid'], $v1['session'], $save) === null,
    'the new step saves one version under its own claim, and its receipt closes the claim: ' . $text);

  // 30. The worker dies after the version store committed, before its own receipt: the marker confirms the step.
  $v2 = $setup();
  $v2p = $vcsProject($v2);
  $w = $spawn($v2, ['steps' => [$storeStep($page, 1), $vcsStep($save, 2, 'Version gesichert')], 'hang' => 'vcs_done']);
  $kill($w, $ready($w));
  $saved = $versions($v2p);
  $marker = coreui_task_journal_vcs_marker($actions($v2)[2]['proof_json'] ?? null);
  crash_test(count($saved) === 1 && $saved[0]['message'] === 'Startseite fertig' && $saved[0]['author'] === 'mara'
    && ($actions($v2)[2]['state'] ?? '') === 'claimed' && $kindOf($v2, 2) === 'vcs_commit'
    && ($marker['action'] ?? '') === 'commit' && ($marker['commit_id'] ?? 0) === (int)$saved[0]['id'] && ($marker['project_id'] ?? '') === $v2p,
    'crash after the version: the version store recorded it on the claim in its own transaction: ' . json_encode($marker));
  crash_test(!str_contains((string)($actions($v2)[2]['proof_json'] ?? ''), 'Startseite'), 'the marker names ids only, never the message');
  $lost($v2);
  crash_test($journal($v2, 'reconcile_store') === ['verified' => 1, 'not_saved' => 0, 'drafts' => 0, 'failed' => 0]
    && ($actions($v2)[2]['state'] ?? '') === 'verified' && $kindOf($v2, 2) === 'version'
    && ($proofOf($v2, 2)['reconciled'] ?? '') === 'vcs_commit' && ($proofOf($v2, 2)['commit_id'] ?? 0) === (int)$saved[0]['id'],
    'the marker settles the version step as done');
  $safe = $journal($v2, 'resume_check');
  crash_test($safe === ['safe' => true, 'last_step' => 2, 'last_verified_step' => 2, 'checkpoint_version' => 2],
    'the saved version is a new checkpoint to resume from: ' . json_encode($safe));
  crash_test(str_contains($journal($v2, 'resume_context'), 'Schritt 2: pvcs_commit bestaetigt, Version ' . (int)$saved[0]['id']
    . ' gesichert (aus der Versionsgeschichte; nicht erneut sichern)'), 'the resumed Core learns the version is saved');
  crash_test(($journal($v2, 'claim', [2, $save])['status'] ?? '') === 'existing' && count($versions($v2p)) === 1,
    'the saved version is never saved again');

  // 31. A version still in flight while the lost run is settled: the settlement waits for it and records it.
  $v3 = $setup();
  $v3p = $vcsProject($v3);
  $w = $spawn($v3, ['steps' => [$storeStep($page, 1), $vcsStep($save, 2, 'Version gesichert')], 'hang' => 'vcs_hold']);
  $connection = $ready($w);
  $lost($v3);
  $r = $spawn($v3, ['mode' => 'reconcile']);
  $settler = $ready($r);
  fwrite($workers[$r]['pipes'][0], "GO\n");
  fflush($workers[$r]['pipes'][0]);
  $waiting = $pdo->prepare("SELECT COUNT(*) FROM information_schema.PROCESSLIST WHERE ID=? AND COMMAND IN ('Query','Execute') "
    . "AND INFO LIKE '%stu_console_task_actions%' AND INFO LIKE '%FOR UPDATE%' AND TIME_MS>=1000");
  $deadline = microtime(true) + 20;
  do {
    $waiting->execute([$settler]);
    $blocked = (int)$waiting->fetchColumn() === 1;
    if (!$blocked) usleep(100000);
  } while (!$blocked && microtime(true) < $deadline);
  crash_test($blocked && proc_get_status($workers[$r]['proc'])['running'] && $workers[$r]['out'] === '',
    'the settlement waits for the version in flight');
  fwrite($workers[$w]['pipes'][0], "COMMIT\n");
  fflush($workers[$w]['pipes'][0]);
  crash_test($line($w) === 'COMMITTED', 'the slow worker commits its version');
  crash_test(json_decode($line($r), true) === ['verified' => 1, 'not_saved' => 0, 'drafts' => 0, 'failed' => 0]
    && ($proofOf($v3, 2)['reconciled'] ?? '') === 'vcs_commit' && count($versions($v3p)) === 1,
    'the settlement records the committed version');
  $kill($w, $connection);

  // 32. A new working state, a switch and a merge: each is recorded with its own action, only the claimed step gets
  //     the fence, a claim never records another action, and a marker that does not fit its tool blocks the resume.
  $branchTool = ['tool' => 'pvcs_branch', 'input' => 'entwurf'];
  $v4 = $setup();
  $v4p = $vcsProject($v4);
  coreui_pfiles_write($pdo, $v4['uid'], $v4p, 'index.html', '<h1>Hallo Welt</h1>', 'create');
  coreui_pvcs_commit($pdo, $v4['uid'], $v4p, 'Ausgangsseite', 'person');
  $journal($v4, 'claim', [1, $branchTool]);
  $fence = coreui_task_journal_vcs_fence($v4['uid'], $v4['session'], $branchTool);
  crash_test(is_array($fence) && $kindOf($v4, 1) === 'vcs_fence'
    && coreui_task_journal_vcs_fence($v4['uid'], $v4['session'], ['tool' => 'pvcs_branch', 'input' => 'anders']) === null
    && coreui_task_journal_vcs_fence($v4['uid'] + 1, $v4['session'], $branchTool) === null
    && coreui_task_journal_vcs_fence($v4['uid'], $v4['session'], $save) === null,
    'only exactly the claimed version step gets the fence');
  // The person's own version while the claim is open goes on without it and leaves the claim untouched.
  coreui_pfiles_write($pdo, $v4['uid'], $v4p, 'kontakt.html', '<p>Kontakt</p>', 'create');
  coreui_pvcs_commit($pdo, $v4['uid'], $v4p, 'Kontaktseite', 'person');
  crash_test($kindOf($v4, 1) === 'vcs_fence' && ($actions($v4)[1]['proof_json'] ?? null) === null,
    'a version of the person leaves the open claim untouched');
  // Another account's version never goes under an open version claim, even with that claim's own fence.
  $v7 = $setup();
  $v7p = $vcsProject($v7);
  coreui_pfiles_write($pdo, $v7['uid'], $v7p, 'index.html', '<h1>Fremd</h1>', 'create');
  $v8 = $setup();
  $journal($v8, 'claim', [1, $save]);
  $foreign = '';
  try {
    coreui_pvcs_commit($pdo, $v7['uid'], $v7p, 'Fremd', 'mara', coreui_task_journal_vcs_fence($v8['uid'], $v8['session'], $save));
  } catch (RuntimeException $e) {
    $foreign = $e->getMessage();
  }
  crash_test($foreign === 'task_step_closed' && $versions($v7p) === [] && $kindOf($v8, 1) === 'vcs_fence'
    && ($actions($v8)[1]['proof_json'] ?? null) === null, 'another account\'s version is refused under an open claim and leaves it open');
  $wrong = '';
  coreui_pfiles_write($pdo, $v4['uid'], $v4p, 'notiz.txt', 'ungesichert', 'create');
  try {
    coreui_pvcs_commit($pdo, $v4['uid'], $v4p, 'Falscher Weg', 'mara', $fence);
  } catch (RuntimeException $e) {
    $wrong = $e->getMessage();
  }
  crash_test($wrong === 'task_step_closed' && count($versions($v4p)) === 2 && $kindOf($v4, 1) === 'vcs_fence',
    'a working-state claim can never record a version, and the refused version is rolled back');
  $text = coreui_pftools_vcs($pdo, $v4['uid'], $v4p, 'pvcs_branch', 'entwurf', $fence);
  $marker = coreui_task_journal_vcs_marker($actions($v4)[1]['proof_json'] ?? null);
  crash_test(str_starts_with($text, 'Neuer Arbeitsstand entwurf angelegt und aktiv') && $activeName($v4p) === 'entwurf'
    && ($marker['action'] ?? '') === 'branch' && !isset($marker['commit_id'])
    && !str_contains((string)($actions($v4)[1]['proof_json'] ?? ''), 'entwurf'),
    'a new working state is recorded on its claim, by id only: ' . $text);
  $lost($v4);
  crash_test($journal($v4, 'reconcile_store') === ['verified' => 1, 'not_saved' => 0, 'drafts' => 0, 'failed' => 0]
    && str_contains($journal($v4, 'resume_context'), 'Schritt 1: pvcs_branch bestaetigt, neuer Arbeitsstand angelegt und aktiv '
      . '(aus der Versionsgeschichte; nicht erneut anlegen)'), 'the new working state is settled as done and named at the resume');

  $v5 = $setup();
  $v5p = $vcsProject($v5);
  coreui_pfiles_write($pdo, $v5['uid'], $v5p, 'index.html', '<h1>Hallo Welt</h1>', 'create');
  coreui_pvcs_commit($pdo, $v5['uid'], $v5p, 'Ausgangsseite', 'person');
  coreui_pvcs_branch_create($pdo, $v5['uid'], $v5p, 'entwurf', true);
  coreui_pfiles_write($pdo, $v5['uid'], $v5p, 'galerie.html', '<p>Galerie</p>', 'create');
  coreui_pvcs_commit($pdo, $v5['uid'], $v5p, 'Galerie', 'person');
  $back = ['tool' => 'pvcs_branch', 'input' => 'main'];
  $journal($v5, 'claim', [1, $back]);
  $text = coreui_pftools_vcs($pdo, $v5['uid'], $v5p, 'pvcs_branch', 'main', coreui_task_journal_vcs_fence($v5['uid'], $v5['session'], $back));
  crash_test(str_starts_with($text, 'Gewechselt auf den Arbeitsstand main') && $activeName($v5p) === 'main'
    && (coreui_task_journal_vcs_marker($actions($v5)[1]['proof_json'] ?? null)['action'] ?? '') === 'switch',
    'a switch is recorded as a switch: ' . $text);
  crash_test($journal($v5, 'finish', [1, $back, 'success', $text]) === true && ($actions($v5)[1]['state'] ?? '') === 'verified'
    && coreui_task_journal_vcs_fence($v5['uid'], $v5['session'], $back) === null, 'a finished version step leaves no fence behind');
  $merge = ['tool' => 'pvcs_merge', 'input' => 'entwurf'];
  $journal($v5, 'claim', [2, $merge]);
  $text = coreui_pftools_vcs($pdo, $v5['uid'], $v5p, 'pvcs_merge', 'entwurf', coreui_task_journal_vcs_fence($v5['uid'], $v5['session'], $merge));
  $merged = $versions($v5p);
  $marker = coreui_task_journal_vcs_marker($actions($v5)[2]['proof_json'] ?? null);
  crash_test(str_starts_with($text, 'Zusammengefuehrt: entwurf in main') && ($marker['action'] ?? '') === 'merge'
    && ($marker['commit_id'] ?? 0) === (int)end($merged)['id'] && end($merged)['merge_parent_id'] !== null,
    'a merge is recorded with the version it made: ' . $text);
  $lost($v5);
  crash_test($journal($v5, 'reconcile_store') === ['verified' => 1, 'not_saved' => 0, 'drafts' => 0, 'failed' => 0]
    && str_contains($journal($v5, 'resume_context'), 'Schritt 2: pvcs_merge bestaetigt, zusammengefuehrt als Version '
      . (int)end($merged)['id'] . ' (aus der Versionsgeschichte; nicht erneut zusammenfuehren)')
    && str_contains($journal($v5, 'resume_context'), 'Schritt 1: pvcs_branch bestaetigt'),
    'the merge is settled as done and named at the resume');

  // A marker whose action does not fit its tool is not a receipt: the settlement refuses it and the step stays open.
  $v6 = $setup();
  $v6p = $vcsProject($v6);
  $journal($v6, 'claim', [1, $save]);
  $pdo->prepare("UPDATE stu_console_task_actions SET proof_kind='vcs_commit', proof_json=? WHERE run_id=? AND step_no=1")
    ->execute([json_encode(['vcs' => ['project_id' => $v6p, 'action' => 'merge', 'branch_id' => 1, 'commit_id' => 1]]), $v6['run']]);
  $lost($v6);
  crash_test($journal($v6, 'reconcile_store') === null && ($actions($v6)[1]['state'] ?? '') === 'claimed'
    && ($journal($v6, 'resume_check')['reason'] ?? '') === 'unconfirmed_side_effect',
    'a marker that does not fit its tool settles nothing and blocks the resume');
}

// --- 0.9.35: the goals step and the reads outside the project -------------------------------------------------
{
  $goalsInput = ['version' => 2, 'goals' => [['id' => 'page', 'kind' => 'file', 'path' => 'index.html',
    'covers' => ['Baue mir eine Startseite und teste sie']]]];
  $goalsTool = ['tool' => 'task_goals', 'input' => json_encode($goalsInput)];
  $goalsStep = static fn(int $n): array => $goalsTool + ['n' => $n, 'goals' => true, 'state' => 'success', 'result' => 'Auftragsziele gespeichert.'];
  $manifestOf = static fn(array $ctx): ?array => coreui_task_goals_load($pdo, $ctx['uid'], $ctx['session'], $ctx['run']);
  $goalsFence = static fn(array $ctx, int $step): array => ['uid' => $ctx['uid'], 'session' => $ctx['session'], 'run' => $ctx['run'],
    'step' => $step, 'sha256' => coreui_task_journal_tool_sha($goalsTool)];
  $saveGoals = static function (array $ctx, ?array $fence) use ($pdo, $goalsInput): string {
    try {
      coreui_task_goals_save($pdo, $ctx['uid'], $ctx['session'], $ctx['run'], $goalsInput, ['pfile_read', 'prun', 'pserver_fetch'], $fence);
      return 'saved';
    } catch (Throwable $e) {
      return $e->getMessage();
    }
  };

  // 33. The worker dies inside the goals store's transaction: MariaDB rolls the manifest back with its marker, the
  //     step is settled as not saved, the run resumes from step 1, and the dead claim can never save goals later.
  $o1 = $setup();
  $project($o1);
  $w = $spawn($o1, ['steps' => [$storeStep($page, 1), $goalsStep(2)], 'hang' => 'goals_open']);
  $kill($w, $ready($w));
  crash_test(($actions($o1)[1]['state'] ?? '') === 'verified' && ($actions($o1)[2]['state'] ?? '') === 'claimed'
    && $kindOf($o1, 2) === 'goals_fence' && ($actions($o1)[2]['proof_json'] ?? null) === null && $manifestOf($o1) === null,
    'crash inside the goals store: step 1 confirmed, step 2 open, no goals and no marker');
  crash_test($journal($o1, 'reconcile_store') === $zero && ($actions($o1)[2]['state'] ?? '') === 'claimed',
    'a goals step of a live run stays open');
  $lost($o1);
  crash_test($journal($o1, 'reconcile_store') === ['verified' => 0, 'not_saved' => 1, 'drafts' => 0, 'failed' => 0]
    && ($actions($o1)[2]['state'] ?? '') === 'error' && $kindOf($o1, 2) === 'tool'
    && ($proofOf($o1, 2)['reconciled'] ?? '') === 'goals_not_saved' && ($proofOf($o1, 2)['verified'] ?? null) === false,
    'the lost worker\'s goals step is settled as not saved: ' . json_encode($actions($o1)[2] ?? null));
  crash_test(($journal($o1, 'resume_check')['safe'] ?? false) === true
    && str_contains($journal($o1, 'resume_context'), 'Schritt 2: task_goals nicht gespeichert (Abbruch vor dem Speichern, '
      . 'mit diesem Schritt keine Auftragsziele festgelegt; bei Bedarf als neuen Schritt festlegen)'),
    'the run resumes from step 1, and the resumed Core learns the goals were not saved');
  crash_test($saveGoals($o1, $goalsFence($o1, 2)) === 'task_step_closed' && $manifestOf($o1) === null,
    'the dead worker\'s claim saves no goals after the settlement');
  // The refusal comes from the claim's own lock, before the goals store reads or writes anything.
  $pdo->beginTransaction();
  try {
    coreui_task_journal_goals_lock($pdo, $goalsFence($o1, 2));
    $first = 'locked';
  } catch (RuntimeException $e) {
    $first = $e->getMessage();
  } finally {
    $pdo->rollBack();
  }
  $outside = '';
  try {
    coreui_task_journal_goals_lock($pdo, $goalsFence($o1, 2));
  } catch (RuntimeException $e) {
    $outside = $e->getMessage();
  }
  crash_test($first === 'task_step_closed' && $outside === 'task_step_closed',
    'the lock of a settled goals claim refuses at once, and never outside a transaction');
  crash_test(($journal($o1, 'resume_claim')['ok'] ?? false) === true && ($journal($o1, 'claim', [3, $goalsTool])['status'] ?? '') === 'claimed'
    && $saveGoals($o1, coreui_task_journal_goals_fence($o1['uid'], $o1['session'], $goalsTool)) === 'saved'
    && $kindOf($o1, 3) === 'goals_commit' && $manifestOf($o1) !== null
    && $journal($o1, 'finish', [3, $goalsTool, 'success', 'Auftragsziele gespeichert.']) === true
    && coreui_task_journal_goals_fence($o1['uid'], $o1['session'], $goalsTool) === null,
    'the resumed worker fixes the goals as a new step, and its receipt closes the claim');

  // 34. The goals are the task's first step and the worker dies after the goals store committed, before its own
  //     receipt: the marker confirms the step, so the task has a checkpoint to resume from.
  $o2 = $setup();
  $w = $spawn($o2, ['steps' => [$goalsStep(1)], 'hang' => 'goals_done']);
  $kill($w, $ready($w));
  $stored = $manifestOf($o2);
  $marker = coreui_task_journal_goals_marker($actions($o2)[1]['proof_json'] ?? null);
  crash_test(is_array($stored) && ($actions($o2)[1]['state'] ?? '') === 'claimed' && $kindOf($o2, 1) === 'goals_commit'
    && $marker === ['manifest_sha256' => (string)$stored['manifest_sha256'], 'goal_count' => 1, 'saved' => true],
    'crash after the goals: the goals store recorded them on the claim in its own transaction: ' . json_encode($marker));
  crash_test(!str_contains((string)($actions($o2)[1]['proof_json'] ?? ''), 'index.html'), 'the marker names a hash and a count, never a goal');
  $lost($o2);
  crash_test($journal($o2, 'reconcile_store') === ['verified' => 1, 'not_saved' => 0, 'drafts' => 0, 'failed' => 0]
    && ($actions($o2)[1]['state'] ?? '') === 'verified' && ($proofOf($o2, 1)['reconciled'] ?? '') === 'goals_commit'
    && ($proofOf($o2, 1)['manifest_sha256'] ?? '') === (string)$stored['manifest_sha256'],
    'the marker settles the goals step as done');
  $safe = $journal($o2, 'resume_check');
  $context = $journal($o2, 'resume_context');
  crash_test($safe === ['safe' => true, 'last_step' => 1, 'last_verified_step' => 1, 'checkpoint_version' => 1],
    'the saved goals are the first checkpoint to resume from: ' . json_encode($safe));
  crash_test(str_contains($context, 'Schritt 1: task_goals bestaetigt, Auftragsziele gespeichert (Anzahl: 1; aus dem Zielspeicher; '
    . 'nicht erneut festlegen)') && str_contains($context, '[COREAI_VERIFICATION_GOALS]'),
    'the resumed Core learns the goals are saved and gets them with their progress');
  crash_test(($journal($o2, 'claim', [1, $goalsTool])['status'] ?? '') === 'existing', 'the saved goals are never fixed again by that step');

  // 35. Goals still in flight when the reopened chat ends the lost run: the goals reference the task's journal row,
  //     so the reaper waits for their transaction; the settlement then records the committed goals.
  $o3 = $setup();
  $w = $spawn($o3, ['steps' => [$goalsStep(1)], 'hang' => 'goals_hold']);
  $connection = $ready($w);
  $age($o3, 600);
  $r = $spawn($o3, ['mode' => 'reap']);
  $reaper = $ready($r);
  fwrite($workers[$r]['pipes'][0], "GO\n");
  fflush($workers[$r]['pipes'][0]);
  $waiting = $pdo->prepare("SELECT COUNT(*) FROM information_schema.PROCESSLIST WHERE ID=? AND COMMAND IN ('Query','Execute') "
    . "AND INFO LIKE '%stu_console_task_journal%' AND TIME_MS>=1000");
  $deadline = microtime(true) + 20;
  do {
    $waiting->execute([$reaper]);
    $blocked = (int)$waiting->fetchColumn() === 1;
    if (!$blocked) usleep(100000);
  } while (!$blocked && microtime(true) < $deadline);
  crash_test($blocked && proc_get_status($workers[$r]['proc'])['running'] && $workers[$r]['out'] === '',
    'the reaper waits for the goals in flight');
  fwrite($workers[$w]['pipes'][0], "COMMIT\n");
  fflush($workers[$w]['pipes'][0]);
  crash_test($line($w) === 'COMMITTED', 'the slow worker commits its goals');
  crash_test(json_decode($line($r), true) === 1 && $runRow($o3)['status'] === 'interrupted', 'the reaper then ends the lost run');
  crash_test($journal($o3, 'reconcile_store') === ['verified' => 1, 'not_saved' => 0, 'drafts' => 0, 'failed' => 0]
    && ($proofOf($o3, 1)['reconciled'] ?? '') === 'goals_commit' && $manifestOf($o3) !== null,
    'the settlement records the committed goals');
  $kill($w, $connection);

  // 36. The fence only for exactly the claimed goals step of that account; the same goals of an earlier step are
  //     recorded as not saved again; a marker that does not match the saved goals blocks the resume.
  $o4 = $setup();
  $journal($o4, 'claim', [1, $goalsTool]);
  $other = ['tool' => 'task_goals', 'input' => json_encode(['version' => 2, 'goals' => [['id' => 'about', 'kind' => 'file', 'path' => 'about.html',
    'covers' => ['eine Startseite']]]])];
  crash_test($kindOf($o4, 1) === 'goals_fence' && is_array(coreui_task_journal_goals_fence($o4['uid'], $o4['session'], $goalsTool))
    && coreui_task_journal_goals_fence($o4['uid'], $o4['session'], $other) === null
    && coreui_task_journal_goals_fence($o4['uid'] + 1, $o4['session'], $goalsTool) === null
    && coreui_task_journal_goals_fence($o4['uid'], $o4['session'], $image) === null,
    'only exactly the claimed goals step gets the fence');
  // The lock takes an open goals claim inside a transaction only.
  $pdo->beginTransaction();
  try {
    coreui_task_journal_goals_lock($pdo, $goalsFence($o4, 1));
    $inside = 'locked';
  } catch (RuntimeException $e) {
    $inside = $e->getMessage();
  } finally {
    $pdo->rollBack();
  }
  $outside = '';
  try {
    coreui_task_journal_goals_lock($pdo, $goalsFence($o4, 1));
    $outside = 'locked';
  } catch (RuntimeException $e) {
    $outside = $e->getMessage();
  }
  crash_test($inside === 'locked' && $outside === 'task_step_closed',
    'the lock takes an open goals claim inside a transaction, and never outside one: ' . $inside . ' / ' . $outside);
  $o5 = $setup();
  crash_test($saveGoals($o5, $goalsFence($o4, 1)) === 'task_step_closed' && $manifestOf($o5) === null && $manifestOf($o4) === null
    && $kindOf($o4, 1) === 'goals_fence' && ($actions($o4)[1]['proof_json'] ?? null) === null,
    'another account\'s goals are refused under the open claim and leave it open');
  crash_test($saveGoals($o4, null) === 'saved' && $kindOf($o4, 1) === 'goals_fence', 'goals saved without a fence leave the claim untouched');
  crash_test($saveGoals($o4, coreui_task_journal_goals_fence($o4['uid'], $o4['session'], $goalsTool)) === 'saved'
    && (coreui_task_journal_goals_marker($actions($o4)[1]['proof_json'] ?? null)['saved'] ?? null) === false,
    'the same goals already saved for the run are recorded as not saved again');
  $o6 = $setup();
  $journal($o6, 'claim', [1, $goalsTool]);
  crash_test($saveGoals($o6, coreui_task_journal_goals_fence($o6['uid'], $o6['session'], $goalsTool)) === 'saved', 'setup: the goals are saved under the claim');
  $pdo->prepare("UPDATE stu_console_task_actions SET proof_json=? WHERE run_id=? AND step_no=1")
    ->execute([json_encode(['goals' => ['manifest_sha256' => str_repeat('a', 64), 'goal_count' => 1, 'saved' => true]]), $o6['run']]);
  $lost($o6);
  crash_test($journal($o6, 'reconcile_store') === null && ($actions($o6)[1]['state'] ?? '') === 'claimed'
    && ($journal($o6, 'resume_check')['reason'] ?? '') === 'unconfirmed_side_effect',
    'a marker that does not match the saved goals settles nothing and blocks the resume');

  // 37. A web search, an archive look-up, a skill and an attached document change nothing: a lost worker's read of
  //     them is settled as not finished instead of blocking the resume.
  foreach ([['tool' => 'web', 'input' => 'Oeffnungszeiten Cafe'], ['tool' => 'archive', 'input' => 'Speisekarte'],
      ['tool' => 'skill', 'input' => 'webdesign'], ['tool' => 'document', 'input' => '{"action":"list"}']] as $read) {
    $o7 = $withPage();
    $journal($o7, 'claim', [2, $read]);
    crash_test($kindOf($o7, 2) === 'read_claim' && $journal($o7, 'reconcile_store') === $zero,
      'a ' . $read['tool'] . ' step is marked when it is claimed, and a live run leaves it open');
    $lost($o7);
    crash_test($journal($o7, 'reconcile_store') === ['verified' => 0, 'not_saved' => 1, 'drafts' => 0, 'failed' => 0]
      && ($actions($o7)[2]['state'] ?? '') === 'error' && ($proofOf($o7, 2)['reconciled'] ?? '') === 'read_not_finished'
      && ($journal($o7, 'resume_check')['safe'] ?? false) === true
      && str_contains($journal($o7, 'resume_context'), 'Schritt 2: ' . $read['tool'] . ' nicht abgeschlossen (nur gelesen, '
        . 'nichts veraendert; bei Bedarf erneut ausfuehren)'),
      'the lost worker\'s ' . $read['tool'] . ' step is settled as not finished and the run resumes');
  }
}

// --- 0.9.36: the Python step ----------------------------------------------------------------------------------
{
  $calc = ['tool' => 'python', 'input' => 'print(6 * 7)'];
  $pyStep = static fn(int $n): array => $calc + ['n' => $n, 'py' => true, 'state' => 'success', 'result' => '42'];
  $pyFence = static fn(array $ctx, int $step): array => ['uid' => $ctx['uid'], 'session' => $ctx['session'], 'run' => $ctx['run'],
    'step' => $step, 'sha256' => coreui_task_journal_tool_sha($calc)];
  $jobs = static function (array $ctx) use ($pdo): array {
    $q = $pdo->prepare('SELECT id, status, error, exit_code, stdout FROM stu_ember_py_jobs WHERE session_id=? ORDER BY id');
    $q->execute([$ctx['session']]);
    return $q->fetchAll();
  };
  $queue = static function (array $ctx, ?array $fence) use ($pdo, $calc): string {
    try {
      return 'job ' . coreui_console_py_enqueue($pdo, $calc['input'], $ctx['uid'], $ctx['session'], $ctx['turn'], 0, $fence);
    } catch (Throwable $e) {
      return $e->getMessage();
    }
  };
  // The Python worker's own statements (tools/ember_py_worker.py claim_next_job and finish_job).
  $take = static function (int $job) use ($pdo): int {
    $q = $pdo->prepare("UPDATE stu_ember_py_jobs SET status='running', started_at=NOW(), worker_pid=4242 WHERE id=? AND status='queued'");
    $q->execute([$job]);
    return $q->rowCount();
  };
  $done = static function (int $job, int $exit, string $stdout) use ($pdo): int {
    $q = $pdo->prepare("UPDATE stu_ember_py_jobs SET status='done', stdout=?, stderr='', exit_code=?, duration_ms=5, error=NULL, "
      . "finished_at=NOW() WHERE id=? AND status='running' AND worker_pid=4242");
    $q->execute([$stdout, $exit, $job]);
    return $q->rowCount();
  };
  $locks = static function (array $fence) use ($pdo): array {
    $pdo->beginTransaction();
    try {
      coreui_task_journal_py_lock($pdo, $fence);
      $inside = 'locked';
    } catch (RuntimeException $e) {
      $inside = $e->getMessage();
    } finally {
      $pdo->rollBack();
    }
    try {
      coreui_task_journal_py_lock($pdo, $fence);
      $outside = 'locked';
    } catch (RuntimeException $e) {
      $outside = $e->getMessage();
    }
    return [$inside, $outside];
  };

  // 38. The worker dies inside the job queue's transaction: MariaDB rolls the job back with its marker, the step is
  //     settled as not run, and the dead claim can never queue a job later.
  $p1 = $withPage();
  $w = $spawn($p1, ['steps' => [$pyStep(2)], 'hang' => 'py_open', 'turn' => $p1['turn']]);
  $kill($w, $ready($w));
  crash_test(($actions($p1)[2]['state'] ?? '') === 'claimed' && $kindOf($p1, 2) === 'py_fence'
    && ($actions($p1)[2]['proof_json'] ?? null) === null && $jobs($p1) === [],
    'crash inside the job queue: the python step open, no job and no marker');
  crash_test($locks($pyFence($p1, 2)) === ['locked', 'task_step_closed'],
    'the lock takes an open python claim inside a transaction, and never outside one');
  crash_test($journal($p1, 'reconcile_store') === $zero && ($actions($p1)[2]['state'] ?? '') === 'claimed',
    'a python step of a live run stays open');
  $lost($p1);
  crash_test($journal($p1, 'reconcile_store') === ['verified' => 0, 'not_saved' => 1, 'drafts' => 0, 'failed' => 0]
    && ($actions($p1)[2]['state'] ?? '') === 'error' && $kindOf($p1, 2) === 'tool'
    && ($proofOf($p1, 2)['reconciled'] ?? '') === 'py_not_started' && ($proofOf($p1, 2)['verified'] ?? null) === false,
    'the lost worker\'s python step is settled as not run: ' . json_encode($actions($p1)[2] ?? null));
  crash_test(($journal($p1, 'resume_check')['safe'] ?? false) === true
    && str_contains($journal($p1, 'resume_context'), 'Schritt 2: python nicht gelaufen (Abbruch vor dem Start der Rechnung; '
      . 'bei Bedarf als neuen Schritt ausfuehren)'),
    'the run resumes from step 1, and the resumed Core learns the calculation never ran');
  crash_test($queue($p1, $pyFence($p1, 2)) === 'task_step_closed' && $jobs($p1) === []
    && $locks($pyFence($p1, 2)) === ['task_step_closed', 'task_step_closed'],
    'the dead worker\'s claim queues no job after the settlement');
  crash_test(($journal($p1, 'resume_claim')['ok'] ?? false) === true && ($journal($p1, 'claim', [3, $calc])['status'] ?? '') === 'claimed'
    && str_starts_with($queue($p1, coreui_task_journal_py_fence($p1['uid'], $p1['session'], $calc)), 'job ')
    && $kindOf($p1, 3) === 'py_commit' && count($jobs($p1)) === 1
    && $journal($p1, 'finish', [3, $calc, 'success', '42']) === true
    && coreui_task_journal_py_fence($p1['uid'], $p1['session'], $calc) === null,
    'the resumed worker runs the calculation as a new step, and its receipt closes the claim');

  // 39. The worker dies right after the job was queued, before the Python worker took it: the job is withdrawn, so it
  //     never runs for a request that is gone, and the step is settled as not run.
  $p2 = $withPage();
  $w = $spawn($p2, ['steps' => [$pyStep(2)], 'hang' => 'py_done', 'turn' => $p2['turn']]);
  $kill($w, $ready($w));
  $job = (int)($jobs($p2)[0]['id'] ?? 0);
  crash_test($job > 0 && ($jobs($p2)[0]['status'] ?? '') === 'queued' && $kindOf($p2, 2) === 'py_commit'
    && coreui_task_journal_py_marker($actions($p2)[2]['proof_json'] ?? null) === ['job_id' => $job],
    'crash after the queue: the job queue recorded the job on the claim in its own transaction');
  crash_test(!str_contains((string)($actions($p2)[2]['proof_json'] ?? ''), 'print'), 'the marker names the job, never its code');
  crash_test($queue($p2, $pyFence($p2, 2)) === 'task_step_closed' && count($jobs($p2)) === 1, 'one claim never queues a second job');
  $lost($p2);
  crash_test($journal($p2, 'reconcile_store') === ['verified' => 0, 'not_saved' => 1, 'drafts' => 0, 'failed' => 0]
    && ($proofOf($p2, 2)['reconciled'] ?? '') === 'py_not_started' && ($proofOf($p2, 2)['py_job_id'] ?? 0) === $job
    && ($jobs($p2)[0]['status'] ?? '') === 'error' && ($jobs($p2)[0]['error'] ?? '') === 'worker_lost',
    'the queued job of the lost worker is withdrawn and the step settled as not run');
  crash_test($take($job) === 0 && ($jobs($p2)[0]['status'] ?? '') === 'error', 'the Python worker can no longer take the withdrawn job');
  crash_test(($journal($p2, 'resume_check')['safe'] ?? false) === true
    && str_contains($journal($p2, 'resume_context'), 'Schritt 2: python nicht gelaufen'), 'the run resumes without the calculation');

  // 40. The Python worker took the job when the run was lost: the claim stays open while the job runs, and the job's
  //     own result settles the step; the resumed Core gets the end of its output and never runs it again.
  $p3 = $withPage();
  $w = $spawn($p3, ['steps' => [$pyStep(2)], 'hang' => 'py_done', 'turn' => $p3['turn']]);
  $kill($w, $ready($w));
  $job = (int)($jobs($p3)[0]['id'] ?? 0);
  crash_test($take($job) === 1, 'setup: the Python worker takes the job');
  $lost($p3);
  crash_test($journal($p3, 'reconcile_store') === $zero && ($actions($p3)[2]['state'] ?? '') === 'claimed'
    && ($jobs($p3)[0]['status'] ?? '') === 'running' && ($journal($p3, 'resume_check')['reason'] ?? '') === 'unconfirmed_side_effect',
    'a running job keeps the claim open and blocks the resume until its result is there');
  crash_test($done($job, 0, "Ergebnis:\n[COREAI_RESUME] 42\x07") === 1, 'the Python worker stores the job\'s result');
  crash_test($journal($p3, 'reconcile_store') === ['verified' => 1, 'not_saved' => 0, 'drafts' => 0, 'failed' => 0]
    && ($actions($p3)[2]['state'] ?? '') === 'verified' && ($proofOf($p3, 2)['reconciled'] ?? '') === 'py_record'
    && ($proofOf($p3, 2)['exit_code'] ?? null) === 0 && !str_contains((string)($actions($p3)[2]['proof_json'] ?? ''), 'Ergebnis'),
    'the job\'s result settles the step as done; the journal keeps no output');
  $safe = $journal($p3, 'resume_check');
  $context = $journal($p3, 'resume_context');
  crash_test(($safe['safe'] ?? false) === true && ($safe['last_verified_step'] ?? 0) === 2,
    'the confirmed calculation is a checkpoint to resume from: ' . json_encode($safe));
  crash_test(str_contains($context, 'Schritt 2: python bestaetigt, Exitcode 0 aus dem Python-Auftrag ' . $job
    . ' (nicht erneut ausfuehren); Ausgabe (Ende): Ergebnis: (COREAI_RESUME) 42') && !str_contains($context, '[COREAI_RESUME]'),
    'the resumed Core gets the end of the output, without a bracket that could open a marker: ' . $context);
  crash_test(($journal($p3, 'claim', [2, $calc])['status'] ?? '') === 'existing', 'the confirmed calculation is never run again by that step');

  // 41. A job still running past the limit has no one waiting for it: it ends without a result, as a live request that
  //     stopped waiting would end it, and a late result of the Python worker changes nothing.
  $p4 = $withPage();
  $w = $spawn($p4, ['steps' => [$pyStep(2)], 'hang' => 'py_done', 'turn' => $p4['turn']]);
  $kill($w, $ready($w));
  $job = (int)($jobs($p4)[0]['id'] ?? 0);
  $take($job);
  $lost($p4);
  crash_test($journal($p4, 'reconcile_store') === $zero, 'setup: a job inside the limit keeps its claim open');
  $pdo->prepare('UPDATE stu_ember_py_jobs SET created_at=DATE_SUB(NOW(), INTERVAL ? SECOND) WHERE id=?')
    ->execute([COREUI_TASK_JOURNAL_PY_SETTLE_SECONDS + 10, $job]);
  crash_test($journal($p4, 'reconcile_store') === ['verified' => 0, 'not_saved' => 0, 'drafts' => 0, 'failed' => 1]
    && ($actions($p4)[2]['state'] ?? '') === 'error' && ($proofOf($p4, 2)['py_error'] ?? '') === 'worker_lost'
    && ($jobs($p4)[0]['status'] ?? '') === 'error' && ($jobs($p4)[0]['error'] ?? '') === 'worker_lost',
    'a job running past the limit ends without a result and settles the step as failed');
  crash_test($done($job, 0, '42') === 0 && ($jobs($p4)[0]['status'] ?? '') === 'error', 'a late result of the Python worker changes nothing');
  $pdo->prepare("UPDATE stu_ember_py_jobs SET stdout='spaete Ausgabe' WHERE id=?")->execute([$job]);
  crash_test(coreui_task_journal_py_output($pdo, $p4['uid'], $p4['session'], $job) === ''
    && coreui_task_journal_py_output($pdo, $p3['uid'], $p3['session'], (int)($jobs($p3)[0]['id'] ?? 0)) !== ''
    && coreui_task_journal_py_output($pdo, $p4['uid'], $p4['session'], (int)($jobs($p3)[0]['id'] ?? 0)) === '',
    'only a finished job of this account and chat gives its output');
  crash_test(($journal($p4, 'resume_check')['safe'] ?? false) === true
    && str_contains($journal($p4, 'resume_context'), 'Schritt 2: python ohne Ergebnis beendet (Python-Auftrag ' . $job
      . ' ohne Antwort im Zeitlimit, ob die Rechnung teilweise lief, ist unbekannt; bei Bedarf als neuen Schritt ausfuehren)'),
    'the run resumes, and the resumed Core learns the calculation ended without a result');

  // 42. A failed job is settled as failed from its record; a job whose record is gone and a marker that is not valid
  //     settle nothing and block the resume.
  $p5 = $withPage();
  $w = $spawn($p5, ['steps' => [$pyStep(2)], 'hang' => 'py_done', 'turn' => $p5['turn']]);
  $kill($w, $ready($w));
  $job = (int)($jobs($p5)[0]['id'] ?? 0);
  $take($job);
  $done($job, 1, 'Traceback');
  $lost($p5);
  crash_test($journal($p5, 'reconcile_store') === ['verified' => 0, 'not_saved' => 0, 'drafts' => 0, 'failed' => 1]
    && ($actions($p5)[2]['state'] ?? '') === 'error' && ($proofOf($p5, 2)['exit_code'] ?? null) === 1
    && str_contains($journal($p5, 'resume_context'), 'Schritt 2: python fehlgeschlagen (Python-Auftrag ' . $job
      . ', Exitcode 1; Ergebnis aus dem Python-Auftrag; nach einer Korrektur als neuen Schritt ausfuehren)')
    && !str_contains($journal($p5, 'resume_context'), 'Traceback'),
    'a failed job settles the step as failed, without its output');
  $p6 = $withPage();
  $w = $spawn($p6, ['steps' => [$pyStep(2)], 'hang' => 'py_done', 'turn' => $p6['turn']]);
  $kill($w, $ready($w));
  $pdo->prepare('DELETE FROM stu_ember_py_jobs WHERE session_id=?')->execute([$p6['session']]);
  $lost($p6);
  crash_test($journal($p6, 'reconcile_store') === ['verified' => 0, 'not_saved' => 0, 'drafts' => 0, 'failed' => 1]
    && ($actions($p6)[2]['state'] ?? '') === 'uncertain' && ($proofOf($p6, 2)['reconciled'] ?? '') === 'py_record_missing'
    && ($journal($p6, 'resume_check')['reason'] ?? '') === 'unconfirmed_side_effect',
    'a job whose record is gone has an unknown outcome and blocks the resume');
  $p7 = $withPage();
  $journal($p7, 'claim', [2, $calc]);
  $pdo->prepare("UPDATE stu_console_task_actions SET proof_kind='py_commit', proof_json=? WHERE run_id=? AND step_no=2")
    ->execute([json_encode(['python' => ['job_id' => 0]]), $p7['run']]);
  $lost($p7);
  crash_test($journal($p7, 'reconcile_store') === null && ($actions($p7)[2]['state'] ?? '') === 'claimed'
    && ($journal($p7, 'resume_check')['reason'] ?? '') === 'unconfirmed_side_effect',
    'a marker that is not valid settles nothing and blocks the resume');

  // 43. The fence only for exactly the claimed python step of that account; a job queued without a fence leaves the
  //     claim untouched; a job still in flight while the lost run is settled is waited for, then withdrawn.
  $p8 = $withPage();
  $journal($p8, 'claim', [2, $calc]);
  $other = ['tool' => 'python', 'input' => 'print(7 * 7)'];
  crash_test($kindOf($p8, 2) === 'py_fence' && is_array(coreui_task_journal_py_fence($p8['uid'], $p8['session'], $calc))
    && coreui_task_journal_py_fence($p8['uid'], $p8['session'], $other) === null
    && coreui_task_journal_py_fence($p8['uid'] + 1, $p8['session'], $calc) === null
    && coreui_task_journal_py_fence($p8['uid'], $p8['session'], $image) === null,
    'only exactly the claimed python step gets the fence');
  $p9 = $withPage();
  crash_test($queue($p9, $pyFence($p8, 2)) === 'task_step_closed' && $jobs($p9) === [] && $jobs($p8) === []
    && $kindOf($p8, 2) === 'py_fence' && ($actions($p8)[2]['proof_json'] ?? null) === null,
    'another account\'s job is refused under the open claim and leaves it open');
  crash_test(str_starts_with($queue($p8, null), 'job ') && $kindOf($p8, 2) === 'py_fence' && count($jobs($p8)) === 1,
    'a job queued without a fence leaves the claim untouched');
  // A marker naming another account's job neither reads nor withdraws it: for this account it has no record. Both
  // the account's own job in another chat and a row of another account under this chat (never made by the queue).
  $p11 = $withPage();
  $journal($p11, 'claim', [2, $calc]);
  $pdo->prepare("INSERT INTO stu_ember_py_jobs (status,code,channel,trigger_user_id,recipient_uid,session_id,trigger_message_id,trigger_revision) "
    . "VALUES ('queued','print(1)','console',?,?,?,?,0)")->execute([$p8['uid'], $p8['uid'], $p11['session'], $p11['turn']]);
  $foreign = (int)$pdo->lastInsertId();
  foreach ([(int)($jobs($p8)[0]['id'] ?? 0), $foreign] as $named) {
    $pdo->prepare("UPDATE stu_console_task_actions SET state='claimed', proof_kind='py_commit', proof_json=? WHERE run_id=? AND step_no=2")
      ->execute([json_encode(['python' => ['job_id' => $named]]), $p11['run']]);
    if ($named !== $foreign) $lost($p11);
    $q = $pdo->prepare('SELECT status FROM stu_ember_py_jobs WHERE id=?');
    $q->execute([$named]);
    crash_test($journal($p11, 'reconcile_store') === ['verified' => 0, 'not_saved' => 0, 'drafts' => 0, 'failed' => 1]
      && ($actions($p11)[2]['state'] ?? '') === 'uncertain' && $q->fetchColumn() === 'queued',
      'a marker naming another account\'s job leaves that job alone and blocks the resume');
  }
  $p10 = $withPage();
  $w = $spawn($p10, ['steps' => [$pyStep(2)], 'hang' => 'py_hold', 'turn' => $p10['turn']]);
  $connection = $ready($w);
  $lost($p10);
  $r = $spawn($p10, ['mode' => 'reconcile']);
  $settler = $ready($r);
  fwrite($workers[$r]['pipes'][0], "GO\n");
  fflush($workers[$r]['pipes'][0]);
  $waiting = $pdo->prepare("SELECT COUNT(*) FROM information_schema.PROCESSLIST WHERE ID=? AND COMMAND IN ('Query','Execute') "
    . "AND INFO LIKE '%stu_console_task_actions%' AND INFO LIKE '%FOR UPDATE%' AND TIME_MS>=1000");
  $deadline = microtime(true) + 20;
  do {
    $waiting->execute([$settler]);
    $blocked = (int)$waiting->fetchColumn() === 1;
    if (!$blocked) usleep(100000);
  } while (!$blocked && microtime(true) < $deadline);
  crash_test($blocked && proc_get_status($workers[$r]['proc'])['running'] && $workers[$r]['out'] === '',
    'the settlement waits for the job in flight');
  fwrite($workers[$w]['pipes'][0], "COMMIT\n");
  fflush($workers[$w]['pipes'][0]);
  crash_test($line($w) === 'COMMITTED', 'the slow worker commits its job');
  crash_test(json_decode($line($r), true) === ['verified' => 0, 'not_saved' => 1, 'drafts' => 0, 'failed' => 0]
    && ($proofOf($p10, 2)['reconciled'] ?? '') === 'py_not_started' && ($jobs($p10)[0]['error'] ?? '') === 'worker_lost',
    'the settlement then withdraws the committed job before it runs');
  $kill($w, $connection);
}

// --- 0.9.37: the image step -----------------------------------------------------------------------------------
{
  $imageDir = sys_get_temp_dir() . '/coreai-crash-images-' . getmypid();
  @mkdir($imageDir, 0700, true);
  if (!defined('COREUI_IMAGE_DIR')) define('COREUI_IMAGE_DIR', $imageDir);
  $imgStep = static fn(int $n, int $requested, int $count): array => $image + ['n' => $n, 'img' => true,
    'requested' => $requested, 'count' => $count, 'state' => 'success', 'result' => 'Ich habe ein Bild erstellt.'];
  $imgFence = static fn(array $ctx, int $step, int $requested): array => ['uid' => $ctx['uid'], 'session' => $ctx['session'],
    'run' => $ctx['run'], 'step' => $step, 'sha256' => coreui_task_journal_tool_sha($image), 'requested' => $requested];
  $kept = static function (array $ctx) use ($pdo): array {
    $q = $pdo->prepare("SELECT uuid FROM stu_console_media WHERE user_id=? AND kind='image' ORDER BY uuid");
    $q->execute([$ctx['uid']]);
    return array_map('strval', $q->fetchAll(PDO::FETCH_COLUMN) ?: []);
  };
  $pngs = static fn(): array => array_map(static fn(string $f): string => basename($f, '.png'), glob($imageDir . '/*.png') ?: []);
  $keep = static function (array $ctx, ?array $fence, string $bytes) use ($pdo): array {
    return coreui_image_store($pdo, $ctx['uid'], '', "\x89PNG\r\n\x1a\n" . $bytes, ['prompt' => 'Logo'], $fence);
  };
  $locks = static function (array $fence) use ($pdo): array {
    $pdo->beginTransaction();
    try {
      coreui_task_journal_image_lock($pdo, $fence);
      $inside = 'locked';
    } catch (RuntimeException $e) {
      $inside = $e->getMessage();
    } finally {
      $pdo->rollBack();
    }
    try {
      coreui_task_journal_image_lock($pdo, $fence);
      $outside = 'locked';
    } catch (RuntimeException $e) {
      $outside = $e->getMessage();
    }
    return [$inside, $outside];
  };
  $imgProof = static function (array $made): string {
    return hash('sha256', implode("\n", array_map(static fn(array $one): string => $one['uuid'] . ':' . $one['sha256'], $made)));
  };

  // 44. The worker dies inside the image store's transaction: MariaDB rolls the media entry back with its marker, the
  //     step is settled as not made, and the dead claim can never keep an image later.
  $i1 = $withPage();
  $w = $spawn($i1, ['steps' => [$imgStep(2, 1, 1)], 'hang' => 'img_open', 'image_dir' => $imageDir]);
  $kill($w, $ready($w));
  crash_test(($actions($i1)[2]['state'] ?? '') === 'claimed' && $kindOf($i1, 2) === 'image_fence'
    && ($actions($i1)[2]['proof_json'] ?? null) === null && $kept($i1) === [],
    'crash inside the image store: the image step open, no media entry and no marker');
  crash_test($locks($imgFence($i1, 2, 1)) === ['locked', 'task_step_closed'],
    'the lock takes an open image claim inside a transaction, and never outside one');
  crash_test($journal($i1, 'reconcile_store') === $zero && ($actions($i1)[2]['state'] ?? '') === 'claimed',
    'an image step of a live run stays open');
  $lost($i1);
  crash_test($journal($i1, 'reconcile_store') === ['verified' => 0, 'not_saved' => 1, 'drafts' => 0, 'failed' => 0]
    && ($actions($i1)[2]['state'] ?? '') === 'error' && $kindOf($i1, 2) === 'artifact'
    && ($proofOf($i1, 2)['reconciled'] ?? '') === 'image_not_made' && ($proofOf($i1, 2)['image_uuids'] ?? null) === []
    && ($proofOf($i1, 2)['verified'] ?? null) === false,
    'the lost worker\'s image step is settled as not made: ' . json_encode($actions($i1)[2] ?? null));
  crash_test(($journal($i1, 'resume_check')['safe'] ?? false) === true
    && str_contains($journal($i1, 'resume_context'), 'Schritt 2: image nicht erstellt (Abbruch vor dem Speichern eines Bildes, '
      . 'mit diesem Schritt kein Bild gespeichert; bei Bedarf als neuen Schritt erstellen)'),
    'the run resumes from step 1, and the resumed Core learns no image was kept');
  $files = $pngs();
  $late = $keep($i1, $imgFence($i1, 2, 1), 'spaet');
  crash_test(($late['ok'] ?? null) === false && ($late['detail'] ?? '') === 'task_step_closed' && $kept($i1) === [] && $pngs() === $files
    && $locks($imgFence($i1, 2, 1)) === ['task_step_closed', 'task_step_closed'],
    'the dead worker\'s claim keeps no image after the settlement, and leaves no file behind');
  crash_test(coreui_task_journal_images($pdo, $i1['uid'], $i1['session'], $i1['run']) === [],
    'a step that kept no image attaches none to the resumed answer');
  $redo = null;
  crash_test(($journal($i1, 'resume_claim')['ok'] ?? false) === true && ($journal($i1, 'claim', [3, $image])['status'] ?? '') === 'claimed'
    && is_array($redo = coreui_task_journal_image_fence($i1['uid'], $i1['session'], $image, 1))
    && ($keep($i1, $redo, 'neu')['ok'] ?? false) === true && $kindOf($i1, 3) === 'image_commit' && count($kept($i1)) === 1
    && $journal($i1, 'finish', [3, $image, 'success', 'Ich habe ein Bild erstellt.']) === true
    && coreui_task_journal_image_fence($i1['uid'], $i1['session'], $image, 1) === null,
    'the resumed worker makes the image as a new step, and its receipt closes the claim');

  // 45. The worker dies right after the image was kept: the marker confirms the step, the image is attached to the
  //     resumed answer and reused when the resumed Core asks for it again, never made twice.
  $i2 = $withPage();
  $w = $spawn($i2, ['steps' => [$imgStep(2, 1, 1)], 'hang' => 'img_done', 'image_dir' => $imageDir]);
  $kill($w, $ready($w));
  $mine = $kept($i2);
  $marker = coreui_task_journal_image_marker($actions($i2)[2]['proof_json'] ?? null);
  crash_test(count($mine) === 1 && $kindOf($i2, 2) === 'image_commit' && ($marker['requested'] ?? 0) === 1
    && array_column($marker['made'] ?? [], 'uuid') === $mine && in_array($mine[0], $pngs(), true),
    'crash after the image: the store recorded the kept image on the claim in its own transaction');
  crash_test(!str_contains((string)($actions($i2)[2]['proof_json'] ?? ''), 'Logo')
    && !str_contains((string)($actions($i2)[2]['proof_json'] ?? ''), 'console_media'), 'the marker names the image, never its prompt or path');
  $files = $pngs();
  $second = $keep($i2, $imgFence($i2, 2, 1), 'zweites');
  crash_test(($second['detail'] ?? '') === 'task_step_closed' && count($kept($i2)) === 1 && $pngs() === $files
    && $locks($imgFence($i2, 2, 1)) === ['task_step_closed', 'task_step_closed'],
    'a step never keeps more images than it makes, and its lock refuses before a file is written');
  $lost($i2);
  crash_test($journal($i2, 'reconcile_store') === ['verified' => 1, 'not_saved' => 0, 'drafts' => 0, 'failed' => 0]
    && ($actions($i2)[2]['state'] ?? '') === 'verified' && $kindOf($i2, 2) === 'artifact'
    && ($proofOf($i2, 2)['reconciled'] ?? '') === 'image_commit' && ($proofOf($i2, 2)['image_uuids'] ?? null) === $mine
    && ($proofOf($i2, 2)['image_count'] ?? 0) === 1 && ($proofOf($i2, 2)['requested_count'] ?? 0) === 1
    && ($proofOf($i2, 2)['artifact_sha256'] ?? '') === $imgProof($marker['made']),
    'the marker settles the image step as done, with the proof a finished image step gets');
  $safe = $journal($i2, 'resume_check');
  crash_test(($safe['safe'] ?? false) === true && ($safe['last_verified_step'] ?? 0) === 2,
    'the kept image is a checkpoint to resume from: ' . json_encode($safe));
  crash_test(str_contains($journal($i2, 'resume_context'), 'Schritt 2: image bestaetigt, Bilder gespeichert (Anzahl: 1; aus dem '
    . 'Bildspeicher; sie haengen an der Antwort, nicht erneut erstellen)'), 'the resumed Core learns the image is kept');
  crash_test(coreui_task_journal_images($pdo, $i2['uid'], $i2['session'], $i2['run']) === $mine
    && coreui_task_journal_images($pdo, $i2['uid'], $i2['session'], $i2['run'], coreui_task_journal_tool_sha($image)) === $mine,
    'the kept image is attached to the resumed answer and reused for the same request');
  crash_test(($journal($i2, 'claim', [2, $image])['status'] ?? '') === 'existing', 'the confirmed image is never made again by that step');

  // 46. Two of four images were kept when the worker was lost: the step failed and keeps those two, which are attached;
  //     a kept image the person deleted meanwhile is not counted.
  $i3 = $withPage();
  $w = $spawn($i3, ['steps' => [$imgStep(2, 4, 2)], 'hang' => 'img_done', 'image_dir' => $imageDir]);
  $kill($w, $ready($w));
  $made = coreui_task_journal_image_marker($actions($i3)[2]['proof_json'] ?? null)['made'] ?? [];
  crash_test(count($made) === 2 && count($kept($i3)) === 2, 'setup: two of four images kept under the claim');
  $lost($i3);
  crash_test($journal($i3, 'reconcile_store') === ['verified' => 0, 'not_saved' => 0, 'drafts' => 0, 'failed' => 1]
    && ($actions($i3)[2]['state'] ?? '') === 'error' && ($proofOf($i3, 2)['image_uuids'] ?? null) === array_column($made, 'uuid')
    && ($proofOf($i3, 2)['requested_count'] ?? 0) === 4 && ($proofOf($i3, 2)['made_count'] ?? 0) === 2,
    'a step that kept only some of its images failed and keeps those');
  crash_test(coreui_task_journal_images($pdo, $i3['uid'], $i3['session'], $i3['run']) === array_column($made, 'uuid')
    && coreui_task_journal_images($pdo, $i3['uid'], $i3['session'], $i3['run'], coreui_task_journal_tool_sha($image)) === []
    && str_contains($journal($i3, 'resume_context'), 'Schritt 2: image nur teilweise erstellt (Bilder vorhanden: 2 von 4, sie haengen '
      . 'an der Antwort; fehlende Bilder bei Bedarf als neuen Schritt erstellen)'),
    'its two images are attached, never reused as the whole request, and the resumed Core learns two are missing');
  $i4 = $withPage();
  $w = $spawn($i4, ['steps' => [$imgStep(2, 2, 2)], 'hang' => 'img_done', 'image_dir' => $imageDir]);
  $kill($w, $ready($w));
  $made = coreui_task_journal_image_marker($actions($i4)[2]['proof_json'] ?? null)['made'] ?? [];
  $pdo->prepare('DELETE FROM stu_console_media WHERE uuid=?')->execute([$made[0]['uuid'] ?? '']);
  $lost($i4);
  crash_test($journal($i4, 'reconcile_store') === ['verified' => 0, 'not_saved' => 0, 'drafts' => 0, 'failed' => 1]
    && ($proofOf($i4, 2)['image_uuids'] ?? null) === [$made[1]['uuid'] ?? ''] && ($proofOf($i4, 2)['made_count'] ?? 0) === 2
    && ($proofOf($i4, 2)['artifact_sha256'] ?? '') === $imgProof([$made[1] ?? []]),
    'an image deleted meanwhile is not counted, the one still there is kept');

  // 47. A marker that is not valid settles nothing and blocks the resume; a marker naming another account's image
  //     counts no image of it.
  $i5 = $withPage();
  $journal($i5, 'claim', [2, $image]);
  $pdo->prepare("UPDATE stu_console_task_actions SET proof_kind='image_commit', proof_json=? WHERE run_id=? AND step_no=2")
    ->execute([json_encode(['image' => ['requested' => 1, 'made' => [['uuid' => 'nicht-gueltig', 'sha256' => str_repeat('a', 64)]]]]), $i5['run']]);
  $lost($i5);
  crash_test($journal($i5, 'reconcile_store') === null && ($actions($i5)[2]['state'] ?? '') === 'claimed'
    && ($journal($i5, 'resume_check')['reason'] ?? '') === 'unconfirmed_side_effect',
    'a marker that is not valid settles nothing and blocks the resume');
  $i6 = $withPage();
  $journal($i6, 'claim', [2, $image]);
  $pdo->prepare("UPDATE stu_console_task_actions SET proof_kind='image_commit', proof_json=? WHERE run_id=? AND step_no=2")
    ->execute([json_encode(['image' => ['requested' => 1, 'made' => [['uuid' => $mine[0], 'sha256' => str_repeat('b', 64)]]]]), $i6['run']]);
  $lost($i6);
  crash_test($journal($i6, 'reconcile_store') === ['verified' => 0, 'not_saved' => 0, 'drafts' => 0, 'failed' => 1]
    && ($proofOf($i6, 2)['image_uuids'] ?? null) === [] && coreui_task_journal_images($pdo, $i6['uid'], $i6['session'], $i6['run']) === [],
    'a marker naming another account\'s image counts and attaches none of it');

  // 48. The fence only for exactly the claimed image step of that account; an image kept without a fence leaves the
  //     claim untouched; an image still in flight while the lost run is settled is waited for, then recorded.
  $i7 = $withPage();
  $journal($i7, 'claim', [2, $image]);
  $other = ['tool' => 'image', 'input' => 'Logo fuer die Baeckerei'];
  crash_test($kindOf($i7, 2) === 'image_fence' && is_array(coreui_task_journal_image_fence($i7['uid'], $i7['session'], $image, 1))
    && coreui_task_journal_image_fence($i7['uid'], $i7['session'], $other, 1) === null
    && coreui_task_journal_image_fence($i7['uid'] + 1, $i7['session'], $image, 1) === null
    && coreui_task_journal_image_fence($i7['uid'], $i7['session'], $image, 3) === null
    && coreui_task_journal_image_fence($i7['uid'], $i7['session'], $calc, 1) === null,
    'only exactly the claimed image step, with a batch size of 1, 2 or 4, gets the fence');
  $i8 = $withPage();
  $files = $pngs();
  $foreign = $keep($i8, $imgFence($i7, 2, 1), 'fremd');
  crash_test(($foreign['detail'] ?? '') === 'task_step_closed' && $kept($i8) === [] && $kept($i7) === [] && $pngs() === $files
    && $kindOf($i7, 2) === 'image_fence' && ($actions($i7)[2]['proof_json'] ?? null) === null,
    'another account\'s image is refused under the open claim and leaves it open');
  $plain = $keep($i7, null, 'ohne Schritt');
  crash_test(($plain['ok'] ?? false) === true && $kindOf($i7, 2) === 'image_fence' && count($kept($i7)) === 1,
    'an image kept without a fence leaves the claim untouched');
  $first = $keep($i7, $imgFence($i7, 2, 2), 'eins');
  crash_test(($first['ok'] ?? false) === true && ($keep($i7, $imgFence($i7, 2, 4), 'zwei')['detail'] ?? '') === 'task_step_closed'
    && count(coreui_task_journal_image_marker($actions($i7)[2]['proof_json'] ?? null)['made'] ?? []) === 1,
    'a later image of the step with another batch size is refused');
  $i9 = $withPage();
  $w = $spawn($i9, ['steps' => [$imgStep(2, 1, 1)], 'hang' => 'img_hold', 'image_dir' => $imageDir]);
  $connection = $ready($w);
  $lost($i9);
  $r = $spawn($i9, ['mode' => 'reconcile']);
  $settler = $ready($r);
  fwrite($workers[$r]['pipes'][0], "GO\n");
  fflush($workers[$r]['pipes'][0]);
  $waiting = $pdo->prepare("SELECT COUNT(*) FROM information_schema.PROCESSLIST WHERE ID=? AND COMMAND IN ('Query','Execute') "
    . "AND INFO LIKE '%stu_console_task_actions%' AND INFO LIKE '%FOR UPDATE%' AND TIME_MS>=1000");
  $deadline = microtime(true) + 20;
  do {
    $waiting->execute([$settler]);
    $blocked = (int)$waiting->fetchColumn() === 1;
    if (!$blocked) usleep(100000);
  } while (!$blocked && microtime(true) < $deadline);
  crash_test($blocked && proc_get_status($workers[$r]['proc'])['running'] && $workers[$r]['out'] === '',
    'the settlement waits for the image in flight');
  fwrite($workers[$w]['pipes'][0], "COMMIT\n");
  fflush($workers[$w]['pipes'][0]);
  crash_test($line($w) === 'COMMITTED', 'the slow worker commits its image');
  crash_test(json_decode($line($r), true) === ['verified' => 1, 'not_saved' => 0, 'drafts' => 0, 'failed' => 0]
    && ($proofOf($i9, 2)['reconciled'] ?? '') === 'image_commit' && ($proofOf($i9, 2)['image_uuids'] ?? null) === $kept($i9),
    'the settlement records the committed image');
  $kill($w, $connection);
  foreach (glob($imageDir . '/*') ?: [] as $file) @unlink($file);
  @rmdir($imageDir);
}

// --- 0.9.38: the hand-off to a browser task or a Deep Research plan ----------------------------------------------
// The worker hands the step over (the job, its binding and the step's claim commit together) and dies before it ends its
// own part: before its run waits for the browser task, or before the research plan's reply is saved.
{
  $mara = function_exists('ember_character_id') ? ember_character_id()
    : (defined('STU_EMBER_CHARACTER_ID') ? (string)STU_EMBER_CHARACTER_ID : 'ember');
  $handOff = static function (array $ctx, string $kind) use ($spawn, $ready, $kill): int {
    $w = $spawn($ctx, ['steps' => [], 'hang' => $kind . '_handed', 'turn' => $ctx['turn'],
      'goal' => $kind === 'browse' ? 'Oeffne https://example.org/cafe und lies die Oeffnungszeiten' : 'Cafes in Leipzig im Vergleich']);
    $kill($w, $ready($w));
    return $w;
  };
  $bound = static function (array $ctx, string $kind) use ($pdo): array {
    $q = $pdo->prepare('SELECT job_id, step_no FROM stu_console_task_jobs WHERE run_id=? AND job_kind=? ORDER BY step_no');
    $q->execute([$ctx['run'], $kind]);
    return $q->fetchAll() ?: [];
  };
  $browseJob = static function (int $id) use ($pdo): array {
    $q = $pdo->prepare('SELECT status, error, result_message_id FROM stu_ember_browse_jobs WHERE id=?');
    $q->execute([$id]);
    return $q->fetch() ?: [];
  };
  $plan = static function (int $id) use ($pdo): array {
    $q = $pdo->prepare('SELECT status, cancel_requested, finished_at FROM stu_deep_research_runs WHERE id=?');
    $q->execute([$id]);
    return $q->fetch() ?: [];
  };
  $browseJobs = static function (array $ctx) use ($pdo): int {
    $q = $pdo->prepare("SELECT COUNT(*) FROM stu_ember_browse_jobs WHERE recipient_uid=? AND session_id=? AND trigger_message_id=?");
    $q->execute([$ctx['uid'], $ctx['session'], $ctx['turn']]);
    return (int)$q->fetchColumn();
  };
  /** The end of the browser worker (tools/ember_browse_worker.py): Mara's report as a reply to the turn, with its reads. */
  $browsed = static function (array $ctx, int $job, string $status = 'done') use ($pdo, $mara): int {
    if ($status !== 'done') {
      $pdo->prepare("UPDATE stu_ember_browse_jobs SET status='error', error=?, finished_at=NOW() WHERE id=?")->execute([$status, $job]);
      return 0;
    }
    $text = 'Das Cafe hat montags bis freitags von 8 bis 18 Uhr geoeffnet.';
    $pdo->prepare("INSERT INTO stu_chat_messages (channel, session_id, user_id, character_id, character_name, message, reply_to_id) "
      . "VALUES ('console', ?, ?, ?, 'Mara', ?, ?)")->execute([$ctx['session'], $ctx['uid'], $mara, $text, $ctx['turn']]);
    $reply = (int)$pdo->lastInsertId();
    $pdo->prepare("UPDATE stu_ember_browse_jobs SET status='done', finished_at=NOW(), result_message_id=?, task_evidence_json=? WHERE id=?")
      ->execute([$reply, json_encode(['version' => 1, 'read_count' => 1, 'read_sha256' => str_repeat('c', 64),
        'artifact_sha256' => hash('sha256', $text)]), $job]);
    return $reply;
  };
  $reap = static fn(array $ctx, bool $asCancel = false): int => $asCancel
    ? coreui_agent_run_reap_stale($pdo, $ctx['uid'], $ctx['session'], COREUI_AGENT_RUN_CANCEL_STALE_SECONDS, true)
    : coreui_agent_run_reap_stale($pdo, $ctx['uid'], $ctx['session']);
  $failedOne = ['verified' => 0, 'not_saved' => 0, 'drafts' => 0, 'failed' => 1];

  // 49. The worker dies right after it handed the step to a browser task, before its run waits for it: the reaper lets the
  //     run wait for that task as its worker would have, instead of ending it as lost. The task is not queued again, the
  //     chat shows the run waiting with its browser window, and the task's report later becomes the run's answer.
  $h1 = $setup();
  $handOff($h1, 'browse');
  $jobs = $bound($h1, 'browse');
  $job = (int)($jobs[0]['job_id'] ?? 0);
  crash_test(count($jobs) === 1 && (int)$jobs[0]['step_no'] === 1 && ($actions($h1)[1]['state'] ?? '') === 'claimed'
    && ($actions($h1)[1]['tool_name'] ?? '') === 'browse' && ($browseJob($job)['status'] ?? '') === 'queued'
    && $runRow($h1)['status'] === 'running' && (int)$runRow($h1)['browse_job_id'] === 0,
    'the dead worker left its browser task queued and bound, its step claimed and its run running');
  $age($h1, 120);
  crash_test($reap($h1) === 0 && $runRow($h1)['status'] === 'running' && (int)$runRow($h1)['browse_job_id'] === 0,
    'a run with a sign of life within the limit is left alone');
  $age($h1, 600);
  crash_test($reap($h1) === 1, 'the reaper settles the hand-off');
  $row = $runRow($h1);
  crash_test($row['status'] === 'waiting_tool' && (int)$row['browse_job_id'] === $job && $row['error_code'] === null
    && $taskRow($h1)['status'] === 'waiting_tool' && ($actions($h1)[1]['state'] ?? '') === 'claimed'
    && ($browseJob($job)['status'] ?? '') === 'queued' && $browseJobs($h1) === 1 && count($bound($h1, 'browse')) === 1,
    'the run waits for its browser task, which stays queued and is not queued again: ' . json_encode($row));
  $snap = coreui_agent_run_active_snapshot($pdo, $h1['uid'], $h1['session']);
  crash_test(is_array($snap) && ($snap['id'] ?? '') === $h1['run'] && ($snap['status'] ?? '') === 'waiting_tool'
    && ($snap['browse_job_id'] ?? 0) === $job && empty($snap['resume_checkpoint']),
    'a reopened chat shows the run waiting for its browser task, not as a turn to resume: ' . json_encode($snap));
  $age($h1, 600);
  crash_test($reap($h1) === 0 && $runRow($h1)['status'] === 'waiting_tool'
    && $journal($h1, 'reconcile_store') === $zero && ($actions($h1)[1]['state'] ?? '') === 'claimed',
    'a waiting run is no lost run, and its step is left to the browser task');
  $reply = $browsed($h1, $job);
  crash_test(coreui_task_jobs_reconcile_job($pdo, $h1['uid'], 'browse', $job), 'the browser worker\'s notice settles its run');
  $row = $runRow($h1);
  crash_test($row['status'] === 'completed' && (int)$row['response_message_id'] === $reply && $taskRow($h1)['status'] === 'completed'
    && ($actions($h1)[1]['state'] ?? '') === 'verified' && ($proofOf($h1, 1)['job_outcome'] ?? '') === 'completed'
    && (int)($proofOf($h1, 1)['response_message_id'] ?? 0) === $reply,
    'the report becomes the run\'s answer and confirms its step: ' . json_encode($row));

  // 50. The browser task finished, or failed, before the reaper found the run: the run ends at once from the task's record,
  //     with its report as the answer or as failed with its step.
  $h2 = $setup();
  $handOff($h2, 'browse');
  $job2 = (int)($bound($h2, 'browse')[0]['job_id'] ?? 0);
  $reply2 = $browsed($h2, $job2);
  $age($h2, 600);
  crash_test($reap($h2) === 1 && $runRow($h2)['status'] === 'completed' && (int)$runRow($h2)['response_message_id'] === $reply2
    && (int)$runRow($h2)['browse_job_id'] === $job2 && ($actions($h2)[1]['state'] ?? '') === 'verified',
    'a browser task that already finished ends its run with its report at once');
  $h3 = $setup();
  $handOff($h3, 'browse');
  $job3 = (int)($bound($h3, 'browse')[0]['job_id'] ?? 0);
  $browsed($h3, $job3, 'browse_failed');
  $age($h3, 600);
  crash_test($reap($h3) === 1 && $runRow($h3)['status'] === 'failed' && $runRow($h3)['error_code'] === 'async_worker_failed'
    && empty($runRow($h3)['response_message_id']) && ($actions($h3)[1]['state'] ?? '') === 'error'
    && ($proofOf($h3, 1)['job_outcome'] ?? '') === 'failed',
    'a browser task that failed ends its run as failed, with its step');

  // 51. A slow worker that ends its own part after the reaper did: its run already waits for exactly its browser task, so
  //     it carries on; no other task is accepted, and the waiting run stays as it is.
  $h4 = $setup();
  $handOff($h4, 'browse');
  $job4 = (int)($bound($h4, 'browse')[0]['job_id'] ?? 0);
  $age($h4, 600);
  crash_test($reap($h4) === 1 && $runRow($h4)['status'] === 'waiting_tool', 'setup: the reaper let the run wait');
  crash_test(coreui_agent_run_attach_browse($pdo, $h4['uid'], $h4['session'], $h4['run'], $job4)
    && !coreui_agent_run_attach_browse($pdo, $h4['uid'], $h4['session'], $h4['run'], $job3)
    && !coreui_agent_run_attach_browse($pdo, $h4['uid'] + 1, $h4['session'], $h4['run'], $job4)
    && !coreui_agent_run_transition($pdo, $h4['uid'], $h4['session'], $h4['run'], 'running', 'waiting_tool')
    && $runRow($h4)['status'] === 'waiting_tool' && (int)$runRow($h4)['browse_job_id'] === $job4,
    'the slow worker finds its run waiting for its own browser task; no other task and no other account');
  // The collection of a waiting run locks its parent and then the step (coreui_task_jobs_collect). The settlement of lost
  // runs does not lock that step meanwhile: it settles nothing of a waiting run and never waits for the step's lock.
  $holder = crash_pdo($dsn, $dbUser, $dbPass);
  $holder->beginTransaction();
  $holder->prepare('SELECT state FROM stu_console_task_actions WHERE run_id=? AND step_no=1 FOR UPDATE')->execute([$h4['run']]);
  $wait = (int)$pdo->query('SELECT @@SESSION.innodb_lock_wait_timeout')->fetchColumn();
  $pdo->exec('SET SESSION innodb_lock_wait_timeout=1');
  $settledWaiting = $journal($h4, 'reconcile_store');
  $pdo->exec('SET SESSION innodb_lock_wait_timeout=' . $wait);
  $holder->rollBack();
  $holder = null;
  crash_test($settledWaiting === $zero && ($actions($h4)[1]['state'] ?? '') === 'claimed',
    'the settlement leaves a waiting run\'s step to its collection and never waits for its lock: ' . json_encode($settledWaiting));

  // 52. The worker dies right after it made a research plan, before the plan's reply was saved: nobody saw the plan or could
  //     stop it, so it is withdrawn before it starts by itself, and the run ends as lost. Its step is settled from the
  //     plan's record as cancelled, never left open, and nothing is left to resume.
  $h5 = $setup();
  $handOff($h5, 'research');
  $res5 = (int)($bound($h5, 'research')[0]['job_id'] ?? 0);
  crash_test($res5 > 0 && ($plan($res5)['status'] ?? '') === 'planned' && (int)($plan($res5)['cancel_requested'] ?? 1) === 0
    && ($actions($h5)[1]['tool_name'] ?? '') === 'research' && ($actions($h5)[1]['state'] ?? '') === 'claimed',
    'the dead worker left its research plan planned and bound, its step claimed');
  $age($h5, 600);
  crash_test($reap($h5) === 1 && $runRow($h5)['status'] === 'interrupted' && $runRow($h5)['error_code'] === 'worker_lost'
    && ($plan($res5)['status'] ?? '') === 'cancelled' && (int)($plan($res5)['cancel_requested'] ?? 0) === 1
    && !empty($plan($res5)['finished_at']), 'the plan nobody saw is withdrawn, the run ends as lost');
  // The research worker's own autostart (tools/ember_browse_worker.py claim_next_research) no longer starts it.
  $pdo->prepare("UPDATE stu_deep_research_runs SET status='queued', autostart_at=NULL WHERE id=? AND status='planned' "
    . "AND autostart_at IS NOT NULL AND autostart_at <= DATE_ADD(NOW(), INTERVAL 1 HOUR)")->execute([$res5]);
  crash_test(($plan($res5)['status'] ?? '') === 'cancelled', 'the withdrawn plan never starts by itself');
  crash_test($journal($h5, 'reconcile_store') === $failedOne && ($actions($h5)[1]['state'] ?? '') === 'error'
    && ($proofOf($h5, 1)['reconciled'] ?? '') === 'async_record' && ($proofOf($h5, 1)['job_outcome'] ?? '') === 'cancelled'
    && ($proofOf($h5, 1)['reason'] ?? '') === 'async_cancelled' && ($proofOf($h5, 1)['job_id'] ?? 0) === $res5
    && ($proofOf($h5, 1)['verified'] ?? null) === false
    && ($journal($h5, 'resume_check')['reason'] ?? '') === 'no_verified_checkpoint',
    'the withdrawn plan settles its step as cancelled; nothing is left to resume');

  // 53. The research worker had already taken the plan when the run was lost: it is asked to stop, and the step stays open
  //     while the research still runs. Once the research worker ended it, the step is settled as cancelled from its record;
  //     the run resumes from its confirmed page, and the resumed Core learns that the research ended without a report and
  //     is not started again by itself.
  $h6 = $withPage();
  $handOff($h6, 'research');
  $res6 = (int)($bound($h6, 'research')[0]['job_id'] ?? 0);
  $pdo->prepare("UPDATE stu_deep_research_runs SET status='running', autostart_at=NULL, started_at=NOW() WHERE id=?")->execute([$res6]);
  $age($h6, 600);
  crash_test($reap($h6) === 1 && $runRow($h6)['status'] === 'interrupted' && ($plan($res6)['status'] ?? '') === 'running'
    && (int)($plan($res6)['cancel_requested'] ?? 0) === 1, 'a running research is asked to stop, the run ends as lost');
  crash_test($journal($h6, 'reconcile_store') === $zero && ($actions($h6)[2]['state'] ?? '') === 'claimed'
    && ($journal($h6, 'resume_check')['reason'] ?? '') === 'unconfirmed_side_effect',
    'the step stays open while the research still runs');
  // The research worker's own end after the stop (tools/ember_browse_worker.py finish: cancelled when asked to stop).
  $pdo->prepare("UPDATE stu_deep_research_runs SET status=CASE WHEN cancel_requested=1 THEN 'cancelled' ELSE 'done' END, "
    . "finished_at=NOW() WHERE id=? AND status IN ('running','writing')")->execute([$res6]);
  crash_test($journal($h6, 'reconcile_store') === $failedOne && ($actions($h6)[2]['state'] ?? '') === 'error'
    && ($proofOf($h6, 2)['job_outcome'] ?? '') === 'cancelled' && ($journal($h6, 'resume_check')['safe'] ?? false) === true
    && str_contains($journal($h6, 'resume_context'), 'Schritt 2: research abgebrochen (Recherche ' . $res6 . ', ohne Bericht; '
      . 'aus ihrem Auftrag; nicht von selbst erneut starten, die Person entscheidet)'),
    'the stopped research settles its step, and the run resumes from its confirmed page');

  // 54. The worker died after the plan's reply was saved: the answer's receipt ends the run as its worker would have, it
  //     waits for the research the person sees, and the plan is not withdrawn.
  $h7 = $setup();
  $handOff($h7, 'research');
  $res7 = (int)($bound($h7, 'research')[0]['job_id'] ?? 0);
  $pdo->beginTransaction();
  $pdo->prepare("INSERT INTO stu_chat_messages (channel, session_id, user_id, character_id, character_name, message, reply_to_id) "
    . "VALUES ('console', ?, ?, ?, 'Mara', ?, ?)")
    ->execute([$h7['session'], $h7['uid'], $mara, '[[deep-research:' . $res7 . ']] Ich habe einen Rechercheplan erstellt: Cafes im Vergleich.', $h7['turn']]);
  $planReply = (int)$pdo->lastInsertId();
  crash_test(coreui_agent_run_answer_receipt($pdo, $h7['uid'], $h7['session'], $h7['run'], $planReply, false), 'setup: the plan reply is bound');
  $pdo->commit();
  $age($h7, 600);
  crash_test($reap($h7) === 1 && $runRow($h7)['status'] === 'waiting_tool' && (int)$runRow($h7)['response_message_id'] === $planReply
    && ($plan($res7)['status'] ?? '') === 'planned' && (int)($plan($res7)['cancel_requested'] ?? 1) === 0
    && ($actions($h7)[1]['state'] ?? '') === 'claimed',
    'a plan whose reply was saved stays as the person sees it, and the run waits for it');
  // A run that holds an answer without a receipt (bound before 0.9.23): its plan was shown and is never withdrawn.
  $h7b = $setup();
  $handOff($h7b, 'research');
  $res7b = (int)($bound($h7b, 'research')[0]['job_id'] ?? 0);
  $pdo->prepare("INSERT INTO stu_chat_messages (channel, session_id, user_id, character_id, character_name, message, reply_to_id) "
    . "VALUES ('console', ?, ?, ?, 'Mara', ?, ?)")
    ->execute([$h7b['session'], $h7b['uid'], $mara, '[[deep-research:' . $res7b . ']] Ich habe einen Rechercheplan erstellt: Cafes im Vergleich.', $h7b['turn']]);
  $pdo->prepare('UPDATE stu_console_agent_runs SET response_message_id=? WHERE run_id=?')->execute([(int)$pdo->lastInsertId(), $h7b['run']]);
  $age($h7b, 600);
  crash_test($reap($h7b) === 1 && ($plan($res7b)['status'] ?? '') === 'planned' && (int)($plan($res7b)['cancel_requested'] ?? 1) === 0,
    'a plan whose reply is bound to the run is never withdrawn');
  // A run that handed over a plan nobody saw and a browser task: it does not wait for the task, it ends as lost.
  $h7c = $setup();
  $handOff($h7c, 'research');
  $pdo->prepare("INSERT INTO stu_ember_browse_jobs (status, goal, channel, recipient_uid, session_id, trigger_message_id) "
    . "VALUES ('queued', 'Lies die Speisekarte', 'console', ?, ?, ?)")->execute([$h7c['uid'], $h7c['session'], $h7c['turn']]);
  crash_test(coreui_task_jobs_bind($pdo, $h7c['uid'], $h7c['session'], $h7c['run'], 'browse', (int)$pdo->lastInsertId()),
    'setup: a browser task is bound next to the plan');
  $age($h7c, 600);
  crash_test($reap($h7c) === 1 && $runRow($h7c)['status'] === 'interrupted' && (int)$runRow($h7c)['browse_job_id'] === 0,
    'a run with a withdrawn plan never waits for a browser task, it ends as lost');

  // 55. Only the run's own lost hand-off: a cancel request and the reaper of a cancel end the run as cancelled (the browser
  //     task stops itself), another account's reaper changes nothing, and a browser task of a run that was ended as lost
  //     before this settlement keeps its step open while it may run, until its record ends it.
  $h8 = $setup();
  $handOff($h8, 'browse');
  $job8 = (int)($bound($h8, 'browse')[0]['job_id'] ?? 0);
  $age($h8, 600);
  crash_test(coreui_agent_run_reap_stale($pdo, $h8['uid'] + 1, $h8['session']) === 0
    && coreui_agent_run_reap_stale($pdo, $h8['uid'], 'crash_other_session') === 0 && $runRow($h8)['status'] === 'running',
    'another account and another chat settle nothing of this run');
  $pdo->prepare('UPDATE stu_console_agent_runs SET cancel_requested_at=NOW(3) WHERE run_id=?')->execute([$h8['run']]);
  $age($h8, 600);
  crash_test($reap($h8) === 1 && $runRow($h8)['status'] === 'cancelled' && (int)$runRow($h8)['browse_job_id'] === 0,
    'a run with a cancel request is cancelled, never left waiting for its browser task');
  $h9 = $setup();
  $handOff($h9, 'browse');
  $age($h9, 600);
  crash_test($reap($h9, true) === 1 && $runRow($h9)['status'] === 'cancelled' && (int)$runRow($h9)['browse_job_id'] === 0,
    'the reaper of a cancel cancels the run');
  $h10 = $withPage();
  $handOff($h10, 'browse');
  $job10 = (int)($bound($h10, 'browse')[0]['job_id'] ?? 0);
  crash_test(coreui_agent_run_transition($pdo, $h10['uid'], $h10['session'], $h10['run'], 'running', 'interrupted', 'worker_lost'),
    'setup: the run was ended as lost before this settlement');
  crash_test($journal($h10, 'reconcile_store') === $zero && ($actions($h10)[2]['state'] ?? '') === 'claimed'
    && ($journal($h10, 'resume_check')['reason'] ?? '') === 'unconfirmed_side_effect',
    'a browser task that may still run keeps its step open and blocks the resume');
  $browsed($h10, $job10, 'async_cancelled');
  crash_test($journal($h10, 'reconcile_store') === $failedOne && ($actions($h10)[2]['state'] ?? '') === 'error'
    && ($proofOf($h10, 2)['job_outcome'] ?? '') === 'failed' && ($journal($h10, 'resume_check')['safe'] ?? false) === true
    && str_contains($journal($h10, 'resume_context'), 'Schritt 2: browse fehlgeschlagen (Browser-Aufgabe ' . $job10 . ', ohne Bericht; '),
    'the browser task that stopped itself settles its step from its record');
  $h11 = $withPage();
  $handOff($h11, 'browse');
  $job11 = (int)($bound($h11, 'browse')[0]['job_id'] ?? 0);
  crash_test(coreui_agent_run_transition($pdo, $h11['uid'], $h11['session'], $h11['run'], 'running', 'interrupted', 'worker_lost'),
    'setup: the run was ended as lost before this settlement');
  $reply11 = $browsed($h11, $job11);
  crash_test($journal($h11, 'reconcile_store') === ['verified' => 1, 'not_saved' => 0, 'drafts' => 0, 'failed' => 0]
    && ($actions($h11)[2]['state'] ?? '') === 'verified' && (int)($proofOf($h11, 2)['response_message_id'] ?? 0) === $reply11
    && coreui_task_jobs_results($pdo, $h11['uid'], $h11['session'], $h11['run'])[0]['message_id'] === $reply11
    && str_contains($journal($h11, 'resume_context'), 'Schritt 2: browse bestaetigt, Bericht der Browser-Aufgabe ' . $job11
      . ' gespeichert (aus ihrem Auftrag; nicht erneut starten)'),
    'a report the browser task saved confirms its step and is handed to the run\'s continuation');
  // The run continues from that checkpoint and its new worker is lost too: a browser task whose step is already
  // settled is no hand-off any more, so the run ends as lost and never takes the old report as its answer.
  crash_test(($journal($h11, 'resume_claim')['ok'] ?? false) === true && $runRow($h11)['status'] === 'running',
    'setup: the run continues after the report');
  $age($h11, 600);
  crash_test($reap($h11) === 1 && $runRow($h11)['status'] === 'interrupted' && $runRow($h11)['error_code'] === 'worker_lost'
    && empty($runRow($h11)['response_message_id']) && (int)$runRow($h11)['browse_job_id'] === 0,
    'a settled browser step is no hand-off: the continued run ends as lost, without the old report as its answer');
  // Two browser tasks of one run: each step is settled from its own task's record only.
  $h13 = $withPage();
  $handOff($h13, 'browse');
  $job13 = (int)($bound($h13, 'browse')[0]['job_id'] ?? 0);
  $pdo->prepare("INSERT INTO stu_ember_browse_jobs (status, goal, channel, recipient_uid, session_id, trigger_message_id) "
    . "VALUES ('queued', 'Lies die Speisekarte', 'console', ?, ?, ?)")->execute([$h13['uid'], $h13['session'], $h13['turn']]);
  $second = (int)$pdo->lastInsertId();
  crash_test(coreui_task_jobs_bind($pdo, $h13['uid'], $h13['session'], $h13['run'], 'browse', $second)
    && (int)($bound($h13, 'browse')[1]['step_no'] ?? 0) === 3, 'setup: a second browser task is bound as step 3');
  crash_test(coreui_agent_run_transition($pdo, $h13['uid'], $h13['session'], $h13['run'], 'running', 'interrupted', 'worker_lost'),
    'setup: the run was ended as lost');
  $reply13 = $browsed($h13, $job13);
  crash_test($journal($h13, 'reconcile_store') === ['verified' => 1, 'not_saved' => 0, 'drafts' => 0, 'failed' => 0]
    && ($actions($h13)[2]['state'] ?? '') === 'verified' && (int)($proofOf($h13, 2)['response_message_id'] ?? 0) === $reply13
    && ($actions($h13)[3]['state'] ?? '') === 'claimed',
    'the first task\'s report confirms only its own step; the second task still runs and keeps its step open');
  // A record that no longer belongs to the turn (its goal changed) settles the step without its report.
  $h12 = $setup();
  $handOff($h12, 'browse');
  $job12 = (int)($bound($h12, 'browse')[0]['job_id'] ?? 0);
  crash_test(coreui_agent_run_transition($pdo, $h12['uid'], $h12['session'], $h12['run'], 'running', 'interrupted', 'worker_lost'),
    'setup: the run was ended as lost');
  $browsed($h12, $job12);
  $pdo->prepare("UPDATE stu_ember_browse_jobs SET goal='Etwas anderes' WHERE id=?")->execute([$job12]);
  crash_test($journal($h12, 'reconcile_store') === $failedOne && ($proofOf($h12, 1)['job_outcome'] ?? '') === 'interrupted'
    && ($proofOf($h12, 1)['reason'] ?? '') === 'async_scope_changed' && empty($proofOf($h12, 1)['response_message_id']),
    'a changed record settles the step without its report');
}

// --- 0.9.39: the build step -----------------------------------------------------------------------------------
require_once $root . '/api/console_native_tools.php';

// #374 (0.9.48): a checked file of a project build is saved in the chat's project at once, as a journaled file step of the
// run (api/chat.php calls this after each file's own check). The first live run lost every checked file with its worker.
{
  $bs = $setup();
  $bsp = $project($bs);
  $GLOBALS['COREUI_WORK_CONTEXT'] = ['user_id' => $bs['uid'], 'session_id' => $bs['session'], 'turn_id' => $bs['turn'],
    'run_key' => 'base', 'agent_run_id' => $bs['run']];
  $bsPage = "<!doctype html>\n<h1>Cafe am Hafen</h1>\n";
  $bsOne = coreui_native_build_source_save($pdo, $bs['uid'], $bs['session'], 'index.html', $bsPage);
  $bsTwo = coreui_native_build_source_save($pdo, $bs['uid'], $bs['session'], 'style.css', 'h1 { color: teal; }');
  $bsRows = $actions($bs);
  $bsProof = json_decode((string)($bsRows[1]['proof_json'] ?? ''), true);
  $bsIndex = $fileRow($bs, $bsp, 'index.html');
  crash_test(($bsOne['status'] ?? '') === 'saved' && ($bsTwo['status'] ?? '') === 'saved'
    && is_array($bsIndex) && (int)$bsIndex['revision'] === 1 && hash_equals(hash('sha256', $bsPage), (string)$bsIndex['sha256']),
    'each checked build file is in the project at once: ' . json_encode([$bsOne, $bsTwo]));
  crash_test(($bsRows[1]['tool_name'] ?? '') === 'pfile_write' && ($bsRows[1]['state'] ?? '') === 'verified'
    && ($bsRows[2]['tool_name'] ?? '') === 'pfile_write' && ($bsRows[2]['state'] ?? '') === 'verified'
    && ($bsProof['file_path'] ?? '') === 'index.html' && (int)($bsProof['file_revision'] ?? 0) === 1
    && ($bsProof['file_sha256'] ?? '') === (string)$bsIndex['sha256'],
    'each save is a verified file step of the run with the revision it committed: ' . json_encode($bsRows));
  $bsSource = $pdo->prepare('SELECT source FROM stu_console_project_file_revisions WHERE project_id=? AND path=? ORDER BY revision');
  $bsSource->execute([$bsp, 'index.html']);
  crash_test($bsSource->fetchAll(PDO::FETCH_COLUMN) === ['build'], 'the revision is one Mara built (restorable like every revision)');
  $bsAgain = coreui_native_build_source_save($pdo, $bs['uid'], $bs['session'], 'index.html', $bsPage);
  crash_test(($bsAgain['status'] ?? '') === 'unchanged' && $revisions($bsp, 'index.html') === 1
    && count($actions($bs)) === 3, 'the same content again writes no second revision (as the import with the saved answer)');
  $bsImport = coreui_pfiles_import_entries($pdo, $bs['uid'], $bsp, ['index.html' => $bsPage, 'style.css' => 'h1 { color: teal; }'], $bs['session']);
  crash_test($bsImport['saved'] === [] && $bsImport['unchanged'] === 2, 'the import with the saved answer finds both files unchanged');
  crash_test((coreui_task_goals_missing($pdo, $bs['uid'], $bs['session'], $bs['run'])['files'] ?? null) === ['index.html', 'style.css'],
    'the saved files count as the run\'s proven writes (for the plan the run still has to register)');
  $bsEvents = $pdo->prepare("SELECT title, details_json FROM stu_console_work_events WHERE session_id=? AND kind='artifact' ORDER BY id");
  $bsEvents->execute([$bs['session']]);
  $bsTitles = array_map(static fn(array $r): string => $r['title'] . ' ' . (string)(json_decode((string)$r['details_json'], true)['file_name'] ?? ''),
    $bsEvents->fetchAll());
  crash_test($bsTitles === ['Datei im Projekt gespeichert index.html', 'Datei im Projekt gespeichert style.css',
    'Datei im Projekt gespeichert index.html'], 'the work view tells each saved file: ' . json_encode($bsTitles));
  $bsEvents->execute([$bs['session']]);
  $bsReasons = array_map(static fn(array $r): string => (string)(json_decode((string)$r['details_json'], true)['reason'] ?? ''), $bsEvents->fetchAll());
  crash_test($bsReasons === ['build_file_saved', 'build_file_saved', 'build_file_unchanged'],
    'the work view tells a saved and an unchanged file apart: ' . json_encode($bsReasons));
  crash_test(coreui_native_build_source_save($pdo, $bs['uid'], $bs['session'], '../geheim.txt', 'x')['status'] === 'skipped'
    && coreui_native_build_source_save($pdo, $bs['uid'], $bs['session'], 'bild.html', "a\0b")['status'] === 'skipped'
    && count($actions($bs)) === 3, 'an invalid path or a file that is no text is not saved and claims no step');
  // A run the server took over (a lost worker, its run interrupted): no further file is saved by the old worker.
  crash_test(coreui_agent_run_transition($pdo, $bs['uid'], $bs['session'], $bs['run'], 'running', 'interrupted', 'worker_lost'),
    'setup: the run is interrupted');
  $bsLate = coreui_native_build_source_save($pdo, $bs['uid'], $bs['session'], 'main.js', 'console.log(1);');
  crash_test(($bsLate['status'] ?? '') === 'refused' && ($bsLate['reason'] ?? '') === 'no_checkpoint'
    && $fileRow($bs, $bsp, 'main.js') === null && count($actions($bs)) === 3,
    'after the takeover the old worker saves nothing and claims no step: ' . json_encode($bsLate));
  $bsEvents->execute([$bs['session']]);
  $bsLast = $bsEvents->fetchAll();
  $bsLastMeta = json_decode((string)(end($bsLast)['details_json'] ?? ''), true);
  crash_test((end($bsLast)['title'] ?? '') === 'Datei nicht im Projekt gespeichert' && ($bsLastMeta['file_name'] ?? '') === 'main.js'
    && ($bsLastMeta['reason'] ?? '') === 'no_checkpoint', 'the work view tells the file that was not saved, and why');
  // A stop was requested for the run: the journal refuses the step, and nothing is saved.
  $bc = $setup();
  $bcp = $project($bc);
  $GLOBALS['COREUI_WORK_CONTEXT'] = ['user_id' => $bc['uid'], 'session_id' => $bc['session'], 'turn_id' => $bc['turn'],
    'run_key' => 'base', 'agent_run_id' => $bc['run']];
  $pdo->prepare('UPDATE stu_console_agent_runs SET cancel_requested_at=NOW() WHERE run_id=?')->execute([$bc['run']]);
  $bcOut = coreui_native_build_source_save($pdo, $bc['uid'], $bc['session'], 'index.html', $bsPage);
  $bsEvents->execute([$bc['session']]);
  $bcEvents = $bsEvents->fetchAll();
  crash_test(($bcOut['status'] ?? '') === 'refused' && ($bcOut['reason'] ?? '') === 'tool_checkpoint_conflict'
    && $fileRow($bc, $bcp, 'index.html') === null && $actions($bc) === []
    && array_column($bcEvents, 'title') === ['Datei nicht im Projekt gespeichert'],
    'a refused step saves nothing and tells the file: ' . json_encode([$bcOut, array_column($bcEvents, 'title')]));
  // A chat outside any project and without a workspace keeps its files in the download only.
  $bn = $setup();
  $GLOBALS['COREUI_WORK_CONTEXT'] = ['user_id' => $bn['uid'], 'session_id' => $bn['session'], 'turn_id' => $bn['turn'],
    'run_key' => 'base', 'agent_run_id' => $bn['run']];
  $bnOut = coreui_native_build_source_save($pdo, $bn['uid'], $bn['session'], 'index.html', $bsPage);
  $bsEvents->execute([$bn['session']]);
  crash_test($bnOut === ['status' => 'skipped', 'reason' => 'no_project'] && $actions($bn) === [] && $bsEvents->fetchAll() === []
    && coreui_chat_workspace_id($pdo, $bn['uid'], $bn['session']) === '',
    'a chat without a project or workspace saves nothing, claims no step and gets no workspace: ' . json_encode($bnOut));
  // A chat that already has its own workspace (its file tools were used): the file goes there, as the import puts it.
  $bnSpace = coreui_chat_workspace_ensure($pdo, $bn['uid'], $bn['session']);
  $bnAgain = coreui_native_build_source_save($pdo, $bn['uid'], $bn['session'], 'index.html', $bsPage);
  crash_test(($bnAgain['status'] ?? '') === 'saved' && ($bnSpace['kind'] ?? '') === 'chat'
    && is_array($fileRow($bn, (string)$bnSpace['project_id'], 'index.html')) && count($actions($bn)) === 1,
    'a chat with its own workspace saves the file there as a step: ' . json_encode([$bnAgain, $bnSpace]));
  // Without a run of this account and chat the file is saved without a step (as the import at the end did).
  $bo = $setup();
  $bop = $project($bo);
  $GLOBALS['COREUI_WORK_CONTEXT'] = ['user_id' => $bo['uid'] + 100000, 'session_id' => $bo['session'], 'turn_id' => $bo['turn'],
    'run_key' => 'base', 'agent_run_id' => $bo['run']];
  crash_test((coreui_native_build_source_save($pdo, $bo['uid'], $bo['session'], 'index.html', $bsPage)['status'] ?? '') === 'saved'
    && $actions($bo) === [] && is_array($fileRow($bo, $bop, 'index.html')), 'without its own run the file is saved without a step');
  unset($GLOBALS['COREUI_WORK_CONTEXT']);
}
{
  $buildTool = ['tool' => 'plan_build', 'input' => "Erstelle die folgenden vollstaendigen Projektdateien und stelle ein ZIP zum "
    . "Download bereit: index.html, style.css, main.js\n[COREUI_PLANUNGSKONTEXT]\nDas Cafe am Hafen\n[COREUI_ENDE_PLANUNGSKONTEXT]\n"];
  $wanted = ['index.html', 'style.css', 'main.js'];
  $buildAt = static fn(int $n): array => $buildTool + ['n' => $n, 'build' => true, 'requested' => $wanted,
    'state' => 'success', 'result' => 'build verified 4 files'];
  $writerJobs = static function (array $ctx) use ($pdo): array {
    $q = $pdo->prepare('SELECT id, status, error, code FROM stu_ember_py_jobs WHERE session_id=? ORDER BY id');
    $q->execute([$ctx['session']]);
    return $q->fetchAll();
  };
  $buildFence = static fn(array $ctx, int $step, array $requested): array => ['kind' => 'build', 'uid' => $ctx['uid'],
    'session' => $ctx['session'], 'run' => $ctx['run'], 'step' => $step, 'sha256' => coreui_task_journal_tool_sha($buildTool),
    'requested' => $requested];
  $writerQueue = static function (array $ctx, ?array $fence) use ($pdo): string {
    try {
      return 'job ' . coreui_console_py_enqueue($pdo, 'print("projekt.zip")', $ctx['uid'], $ctx['session'], $ctx['turn'], 0, $fence);
    } catch (Throwable $e) {
      return $e->getMessage();
    }
  };
  // The Python worker's own statements (tools/ember_py_worker.py claim_next_job, and finish_job with its manifest).
  $writerTake = static function (int $job) use ($pdo): int {
    $q = $pdo->prepare("UPDATE stu_ember_py_jobs SET status='running', started_at=NOW(), worker_pid=4343 WHERE id=? AND status='queued'");
    $q->execute([$job]);
    return $q->rowCount();
  };
  $writerFinish = static function (int $job, array $files, string $status = 'done') use ($pdo): int {
    $dir = coreui_console_artifact_root() . '/' . $job;
    @mkdir($dir, 0700, true);
    $manifest = [];
    foreach ($files as $name => $bytes) {
      $key = $job . '/' . bin2hex(random_bytes(16));
      file_put_contents(coreui_console_artifact_root() . '/' . $key, $bytes);
      $manifest[] = ['storage_key' => $key, 'name' => $name, 'size_bytes' => strlen($bytes), 'sha256' => hash('sha256', $bytes),
        'mime_type' => 'text/plain', 'partial' => false];
    }
    $q = $pdo->prepare("UPDATE stu_ember_py_jobs SET status=?, stdout='', stderr='', exit_code=?, error=?, duration_ms=9, "
      . "artifacts_json=?, finished_at=NOW() WHERE id=? AND status='running' AND worker_pid=4343");
    $q->execute([$status, $status === 'done' ? 0 : 1, $status === 'done' ? null : 'python_error',
      json_encode(['version' => 1, 'files' => $manifest]), $job]);
    return $q->rowCount();
  };
  $site = ['index.html' => '<!doctype html><title>Cafe am Hafen</title>', 'style.css' => 'body{margin:0}', 'main.js' => 'console.log(1);',
    'projekt.zip' => 'PK zip bytes'];
  $failedOne = ['verified' => 0, 'not_saved' => 0, 'drafts' => 0, 'failed' => 1];
  $notBuilt = ['verified' => 0, 'not_saved' => 1, 'drafts' => 0, 'failed' => 0];
  /** A chat whose run lost its worker right after the project writer's job was queued under the build claim. */
  $queued = static function () use ($withPage, $spawn, $kill, $ready, $buildAt, $writerJobs): array {
    $ctx = $withPage();
    $w = $spawn($ctx, ['steps' => [$buildAt(2)], 'hang' => 'build_done', 'turn' => $ctx['turn']]);
    $kill($w, $ready($w));
    $ctx['job'] = (int)($writerJobs($ctx)[0]['id'] ?? 0);
    crash_test($ctx['job'] > 0, 'setup: the project writer\'s job is queued under the build claim');
    return $ctx;
  };

  // 56. The worker dies inside the job queue's transaction of the build: MariaDB rolls the writer's job back with its
  //     marker, the build is settled as not built, and the dead claim can never queue a writer job later.
  $b1 = $withPage();
  $w = $spawn($b1, ['steps' => [$buildAt(2)], 'hang' => 'build_open', 'turn' => $b1['turn']]);
  $kill($w, $ready($w));
  crash_test(($actions($b1)[2]['state'] ?? '') === 'claimed' && $kindOf($b1, 2) === 'build_fence'
    && ($actions($b1)[2]['proof_json'] ?? null) === null && $writerJobs($b1) === [],
    'crash inside the job queue: the build step open, no writer job and no marker');
  $pdo->beginTransaction();
  try {
    coreui_task_journal_build_lock($pdo, $buildFence($b1, 2, $wanted));
    $inside = 'locked';
  } catch (RuntimeException $e) {
    $inside = $e->getMessage();
  } finally {
    $pdo->rollBack();
  }
  try {
    coreui_task_journal_build_lock($pdo, $buildFence($b1, 2, $wanted));
    $outside = 'locked';
  } catch (RuntimeException $e) {
    $outside = $e->getMessage();
  }
  crash_test($inside === 'locked' && $outside === 'task_step_closed',
    'the lock takes an open build claim inside a transaction, and never outside one: ' . $inside . ' / ' . $outside);
  // The lock alone, inside a transaction that is rolled back: 'locked', or why it refuses.
  $lockIn = static function (array $fence) use ($pdo): string {
    $pdo->beginTransaction();
    try {
      coreui_task_journal_build_lock($pdo, $fence);
      return 'locked';
    } catch (RuntimeException $e) {
      return $e->getMessage();
    } finally {
      $pdo->rollBack();
    }
  };
  $other = $setup();
  crash_test($writerQueue($other, $buildFence($b1, 2, $wanted)) === 'task_step_closed' && $writerJobs($other) === []
    && $writerQueue($b1, ['uid' => $b1['uid'], 'session' => $b1['session'], 'run' => $b1['run'], 'step' => 2,
      'sha256' => coreui_task_journal_tool_sha($buildTool)]) === 'task_step_closed'
    && $writerQueue($b1, ['requested' => []] + $buildFence($b1, 2, $wanted)) === 'task_step_closed' && $writerJobs($b1) === [],
    'no writer job goes under the build claim for another account, as a Python step or without its names');
  crash_test($journal($b1, 'reconcile_store') === $zero && ($actions($b1)[2]['state'] ?? '') === 'claimed',
    'a build step of a live run stays open');
  $lost($b1);
  crash_test($journal($b1, 'reconcile_store') === $notBuilt && ($actions($b1)[2]['state'] ?? '') === 'error' && $kindOf($b1, 2) === 'artifact'
    && ($proofOf($b1, 2)['reconciled'] ?? '') === 'build_not_started' && ($proofOf($b1, 2)['verified'] ?? null) === false,
    'the lost worker\'s build is settled as not built: ' . json_encode($actions($b1)[2] ?? null));
  crash_test(($journal($b1, 'resume_check')['safe'] ?? false) === true && $journal($b1, 'builds') === []
    && str_contains($journal($b1, 'resume_context'), 'Schritt 2: plan_build nicht gestartet (Abbruch vor dem Start des '
      . 'Projekt-Writers, mit diesem Schritt keine Projektdateien erstellt; bei Bedarf als neuen Schritt bauen)'),
    'the run resumes from step 1, and the resumed Core learns nothing was built');
  crash_test($writerQueue($b1, $buildFence($b1, 2, $wanted)) === 'task_step_closed' && $writerJobs($b1) === [],
    'the dead worker\'s build claim queues no writer job after the settlement');
  crash_test($lockIn($buildFence($b1, 2, $wanted)) === 'task_step_closed', 'the lock itself refuses a settled build claim');
  crash_test(($journal($b1, 'resume_claim')['ok'] ?? false) === true && ($journal($b1, 'claim', [3, $buildTool])['status'] ?? '') === 'claimed'
    && coreui_task_journal_build_request($b1['uid'], $b1['session'], $buildTool, $wanted)
    && str_starts_with($writerQueue($b1, coreui_task_journal_build_fence($b1['uid'], $b1['session'], $buildTool)), 'job ')
    && $kindOf($b1, 3) === 'build_commit' && count($writerJobs($b1)) === 1
    && $journal($b1, 'finish', [3, $buildTool, 'error', 'build incomplete 0 files', coreui_native_build_files_receipt(0, [], $wanted)])
    && coreui_task_journal_build_fence($b1['uid'], $b1['session'], $buildTool) === null,
    'the resumed worker builds as a new step, and its receipt closes the claim and its fence');

  // 57. The worker dies right after the writer's job was queued, before the Python worker took it: the job is withdrawn,
  //     so it never writes files for a request that is gone, and the build is settled as not built.
  $b2 = $queued();
  crash_test(($writerJobs($b2)[0]['status'] ?? '') === 'queued' && $kindOf($b2, 2) === 'build_commit'
    && coreui_task_journal_build_marker($actions($b2)[2]['proof_json'] ?? null) === ['job_id' => $b2['job'], 'requested' => $wanted],
    'crash after the queue: the job queue recorded the writer\'s job and the requested names on the claim');
  crash_test(!str_contains((string)($actions($b2)[2]['proof_json'] ?? ''), 'print') && !str_contains((string)($actions($b2)[2]['proof_json'] ?? ''), 'Cafe'),
    'the marker names the job and the files, never the writer\'s code or the plan');
  crash_test($writerQueue($b2, $buildFence($b2, 2, $wanted)) === 'task_step_closed' && count($writerJobs($b2)) === 1,
    'one build never queues a second writer job');
  crash_test($lockIn($buildFence($b2, 2, $wanted)) === 'task_step_closed', 'the lock itself refuses a build claim that has its writer job');
  $lost($b2);
  crash_test($journal($b2, 'reconcile_store') === $notBuilt && ($proofOf($b2, 2)['reconciled'] ?? '') === 'build_not_started'
    && ($proofOf($b2, 2)['job_id'] ?? 0) === $b2['job'] && ($writerJobs($b2)[0]['status'] ?? '') === 'error'
    && ($writerJobs($b2)[0]['error'] ?? '') === 'worker_lost',
    'the queued writer job of the lost worker is withdrawn and the build settled as not built');
  crash_test($writerTake($b2['job']) === 0 && ($writerJobs($b2)[0]['status'] ?? '') === 'error',
    'the Python worker can no longer take the withdrawn writer job');
  crash_test(($journal($b2, 'resume_check')['safe'] ?? false) === true
    && str_contains($journal($b2, 'resume_context'), 'Schritt 2: plan_build nicht gestartet'), 'the run resumes without the build');

  // 58. The Python worker took the writer's job when the run was lost: the claim stays open while the job runs, and the
  //     job's files settle the build. Every requested file is there: the build is confirmed, its files go with the
  //     resumed answer, and the same build request is never built again.
  $b3 = $queued();
  crash_test($writerTake($b3['job']) === 1, 'setup: the Python worker takes the writer\'s job');
  $lost($b3);
  crash_test($journal($b3, 'reconcile_store') === $zero && ($actions($b3)[2]['state'] ?? '') === 'claimed'
    && ($writerJobs($b3)[0]['status'] ?? '') === 'running' && ($journal($b3, 'resume_check')['reason'] ?? '') === 'unconfirmed_side_effect',
    'while the writer runs, its build stays open and blocks the resume');
  crash_test($writerFinish($b3['job'], $site) === 1, 'setup: the Python worker writes the four files and finishes the job');
  crash_test($journal($b3, 'reconcile_store') === ['verified' => 1, 'not_saved' => 0, 'drafts' => 0, 'failed' => 0]
    && ($actions($b3)[2]['state'] ?? '') === 'verified' && $kindOf($b3, 2) === 'artifact',
    'the finished writer job confirms the build: ' . json_encode($actions($b3)[2] ?? null));
  $kept = coreui_console_artifact_prepare_job($pdo, $b3['uid'], $b3['session'], $b3['turn'], 0, $b3['job'])['files'];
  $receipt = coreui_native_build_files_receipt($b3['job'], $kept, $wanted);
  $proof = $proofOf($b3, 2);
  crash_test(($proof['artifact_kind'] ?? '') === 'project_build' && ($proof['reconciled'] ?? '') === 'build_record'
    && ($proof['job_id'] ?? 0) === $b3['job'] && ($proof['file_count'] ?? 0) === 4 && ($proof['requested_count'] ?? 0) === 3
    && ($proof['missing'] ?? -1) === 0 && ($proof['partial'] ?? null) === false && ($proof['verified'] ?? null) === true
    && ($proof['artifact_sha256'] ?? '') === $receipt['artifact_sha256'] && coreui_native_build_verified($receipt),
    'the receipt is the live build\'s: the job, its four files, none missing, none partial, one hash over them');
  crash_test($journal($b3, 'builds', [coreui_task_journal_tool_sha($buildTool)]) === [['step' => 2, 'job_id' => $b3['job'],
    'file_count' => 4, 'artifact_sha256' => $receipt['artifact_sha256']]],
    'the confirmed build is a verified build of exactly this request, so it is reused and never built again');
  unset($GLOBALS['COREUI_RESUMED_ARTIFACTS']);
  crash_test(coreui_native_build_restore($pdo, $b3['uid'], $b3['session'], $b3['run'], $b3['turn']) === 4
    && ($GLOBALS['COREUI_RESUMED_ARTIFACTS']['job_id'] ?? 0) === $b3['job']
    && array_column($GLOBALS['COREUI_RESUMED_ARTIFACTS']['files'] ?? [], 'name') === array_keys($site),
    'the resumed answer gets the four files of the lost worker\'s build');
  unset($GLOBALS['COREUI_RESUMED_ARTIFACTS']);
  crash_test(($journal($b3, 'resume_check')['safe'] ?? false) === true
    && str_contains($journal($b3, 'resume_context'), 'Schritt 2: plan_build bestaetigt, 4 Projektdateien zum Download vorgemerkt '
      . '(nicht erneut bauen), aus Projekt-Writer-Auftrag ' . $b3['job'] . ' nach einem Abbruch'),
    'the resumed Core learns the build is done and is not to be built again');
  // #374 (0.9.44): the run wrote index.html (step 1), so with the build confirmed what it still needs is its plan; nothing
  // else is open (scenario 2 above stores a plan and finishes).
  crash_test(($journal($b3, 'resume_claim')['ok'] ?? false) === true && !$journal($b3, 'can_finish')
    && $journal($b3, 'open_checks') === [] && coreui_task_goals_missing($pdo, $b3['uid'], $b3['session'], $b3['run']) !== null,
    'the resumed run takes over with the build confirmed; it wrote a file, so it still needs its plan');

  // 59. The writer's job finished without one requested file: the build is settled as failed, none of its files go
  //     with the answer, and the resumed Core learns which part is missing.
  $b4 = $queued();
  $writerTake($b4['job']);
  $writerFinish($b4['job'], array_diff_key($site, ['main.js' => 1]));
  $lost($b4);
  crash_test($journal($b4, 'reconcile_store') === $failedOne && ($actions($b4)[2]['state'] ?? '') === 'error'
    && ($proofOf($b4, 2)['missing'] ?? 0) === 1 && ($proofOf($b4, 2)['file_count'] ?? 0) === 3
    && ($proofOf($b4, 2)['verified'] ?? null) === false && $journal($b4, 'builds') === [],
    'a build without main.js is settled as failed: ' . json_encode($proofOf($b4, 2)));
  unset($GLOBALS['COREUI_RESUMED_ARTIFACTS']);
  crash_test(coreui_native_build_restore($pdo, $b4['uid'], $b4['session'], $b4['run'], $b4['turn']) === 0
    && !isset($GLOBALS['COREUI_RESUMED_ARTIFACTS']), 'no file of a failed build goes with the resumed answer');
  crash_test(($journal($b4, 'resume_check')['safe'] ?? false) === true
    && str_contains($journal($b4, 'resume_context'), 'Schritt 2: plan_build nicht bestaetigt (Projekt-Writer-Auftrag ' . $b4['job']
      . ': 1 von 3 angefragten Dateien fehlen; nichts zum Download vorgemerkt; bei Bedarf als neuen Schritt bauen)'),
    'the resumed Core learns one requested file is missing');

  // 60. The writer's job ended with an error: its files are only a partial result, so the build is failed.
  $b5 = $queued();
  $writerTake($b5['job']);
  $writerFinish($b5['job'], $site, 'error');
  $lost($b5);
  crash_test($journal($b5, 'reconcile_store') === $failedOne && ($proofOf($b5, 2)['partial'] ?? null) === true
    && ($proofOf($b5, 2)['missing'] ?? -1) === 0 && ($proofOf($b5, 2)['build_status'] ?? '') === 'error'
    && str_contains($journal($b5, 'resume_context'), 'Schritt 2: plan_build nicht bestaetigt (Projekt-Writer-Auftrag ' . $b5['job']
      . ': Dateien nur als Teilergebnis;'),
    'a writer job that ended with an error leaves only a partial build');

  // 61. The files no longer match the writer's record, or the turn's message was changed: no file of the build counts.
  $b6 = $queued();
  $writerTake($b6['job']);
  $writerFinish($b6['job'], $site);
  $q = $pdo->prepare('SELECT artifacts_json FROM stu_ember_py_jobs WHERE id=?');
  $q->execute([$b6['job']]);
  $first = json_decode((string)$q->fetchColumn(), true)['files'][0]['storage_key'];
  file_put_contents(coreui_console_artifact_root() . '/' . $first, '<!doctype html><title>Anders</title>');
  $lost($b6);
  crash_test($journal($b6, 'reconcile_store') === $failedOne && ($proofOf($b6, 2)['build_files'] ?? '') === 'unavailable'
    && ($proofOf($b6, 2)['file_count'] ?? -1) === 0 && ($proofOf($b6, 2)['verified'] ?? null) === false
    && str_contains($journal($b6, 'resume_context'), 'Schritt 2: plan_build nicht bestaetigt (die Dateien von Projekt-Writer-Auftrag '
      . $b6['job'] . ' sind nicht mehr pruefbar oder gehoeren zu einer geaenderten Nachricht;'),
    'a changed file leaves the build unconfirmed');
  $b7 = $queued();
  $writerTake($b7['job']);
  $writerFinish($b7['job'], $site);
  $pdo->prepare('INSERT INTO stu_console_message_revisions (user_id, session_id, message_id, revision_no, previous_message, '
    . 'revised_message) VALUES (?, ?, ?, 1, ?, ?)')
    ->execute([$b7['uid'], $b7['session'], $b7['turn'], 'Baue mir eine Startseite und teste sie', 'Baue mir eine andere Startseite']);
  $lost($b7);
  crash_test($journal($b7, 'reconcile_store') === $failedOne && ($proofOf($b7, 2)['build_files'] ?? '') === 'unavailable'
    && $journal($b7, 'builds') === [], 'a build for an earlier version of the changed message is not confirmed');

  // 62. The writer's job still runs long after a live request would have stopped waiting for it: it ends without a
  //     result, and the Python worker's late result can no longer finish it.
  $b8 = $queued();
  $writerTake($b8['job']);
  $lost($b8);
  crash_test($journal($b8, 'reconcile_store') === $zero && ($actions($b8)[2]['state'] ?? '') === 'claimed',
    'a writer job that runs for someone keeps its build open');
  $pdo->prepare('UPDATE stu_ember_py_jobs SET created_at=DATE_SUB(NOW(), INTERVAL ? SECOND) WHERE id=?')
    ->execute([COREUI_TASK_JOURNAL_PY_SETTLE_SECONDS + 30, $b8['job']]);
  crash_test($journal($b8, 'reconcile_store') === $failedOne && ($proofOf($b8, 2)['build_error'] ?? '') === 'worker_lost'
    && ($writerJobs($b8)[0]['status'] ?? '') === 'error' && ($writerJobs($b8)[0]['error'] ?? '') === 'worker_lost'
    && str_contains($journal($b8, 'resume_context'), 'Schritt 2: plan_build nicht bestaetigt (Projekt-Writer-Auftrag ' . $b8['job']
      . ' ohne Antwort im Zeitlimit, keine Projektdateien bestaetigt;'),
    'a writer job past the limit ends without a result and the build is failed');
  crash_test($writerFinish($b8['job'], $site) === 0 && ($writerJobs($b8)[0]['status'] ?? '') === 'error',
    'the late result of the ended writer job is never recorded');

  // 63. A writer job whose record is gone leaves the build's outcome unknown, and a marker that is not the job queue's
  //     settles nothing: both block the resume.
  $b9 = $queued();
  $pdo->prepare('DELETE FROM stu_ember_py_jobs WHERE id=?')->execute([$b9['job']]);
  $lost($b9);
  crash_test($journal($b9, 'reconcile_store') === $failedOne && ($actions($b9)[2]['state'] ?? '') === 'uncertain'
    && ($proofOf($b9, 2)['reconciled'] ?? '') === 'build_record_missing'
    && ($journal($b9, 'resume_check')['reason'] ?? '') === 'unconfirmed_side_effect',
    'a build whose writer job is gone stays uncertain and blocks the resume');
  $b10 = $queued();
  $pdo->prepare('UPDATE stu_console_task_actions SET proof_json=? WHERE run_id=? AND step_no=2')
    ->execute([json_encode(['build' => ['job_id' => $b10['job'], 'requested' => ['../index.html']]]), $b10['run']]);
  $lost($b10);
  crash_test($journal($b10, 'reconcile_store') === null && ($actions($b10)[2]['state'] ?? '') === 'claimed'
    && ($writerJobs($b10)[0]['status'] ?? '') === 'queued' && ($journal($b10, 'resume_check')['reason'] ?? '') === 'unconfirmed_side_effect',
    'an invalid build marker settles nothing, leaves the job alone and blocks the resume');
  $b11 = $queued();
  $b11other = $queued();
  $pdo->prepare('UPDATE stu_console_task_actions SET proof_json=? WHERE run_id=? AND step_no=2')
    ->execute([json_encode(['build' => ['job_id' => $b11other['job'], 'requested' => $wanted]]), $b11['run']]);
  $lost($b11);
  crash_test($journal($b11, 'reconcile_store') === $failedOne && ($actions($b11)[2]['state'] ?? '') === 'uncertain'
    && ($writerJobs($b11other)[0]['status'] ?? '') === 'queued',
    'a marker naming another chat\'s writer job leaves that job alone and blocks the resume');

  // 64. A settlement that comes while the job queue's transaction is still open waits for it, and then withdraws the
  //     writer job it committed before it runs.
  $b12 = $withPage();
  $w = $spawn($b12, ['steps' => [$buildAt(2)], 'hang' => 'build_hold', 'turn' => $b12['turn']]);
  $connection = $ready($w);
  $lost($b12);
  $r = $spawn($b12, ['mode' => 'reconcile']);
  $settler = $ready($r);
  fwrite($workers[$r]['pipes'][0], "GO\n");
  fflush($workers[$r]['pipes'][0]);
  $waiting = $pdo->prepare("SELECT COUNT(*) FROM information_schema.PROCESSLIST WHERE ID=? AND COMMAND IN ('Query','Execute') "
    . "AND INFO LIKE '%stu_console_task_actions%' AND INFO LIKE '%FOR UPDATE%' AND TIME_MS>=1000");
  $deadline = microtime(true) + 20;
  do {
    $waiting->execute([$settler]);
    $blocked = (int)$waiting->fetchColumn() === 1;
    if (!$blocked) usleep(100000);
  } while (!$blocked && microtime(true) < $deadline);
  crash_test($blocked && proc_get_status($workers[$r]['proc'])['running'] && $workers[$r]['out'] === '',
    'the settlement waits for the writer job in flight');
  fwrite($workers[$w]['pipes'][0], "COMMIT\n");
  fflush($workers[$w]['pipes'][0]);
  crash_test($line($w) === 'COMMITTED', 'the slow worker commits its writer job');
  crash_test(json_decode($line($r), true) === $notBuilt && ($proofOf($b12, 2)['reconciled'] ?? '') === 'build_not_started'
    && ($writerJobs($b12)[0]['error'] ?? '') === 'worker_lost',
    'the settlement then withdraws the committed writer job before it runs');
  $kill($w, $connection);
  $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($pyWork, FilesystemIterator::SKIP_DOTS),
    RecursiveIteratorIterator::CHILD_FIRST);
  foreach ($files as $item) $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
  @rmdir($pyWork);
}

// --- 0.9.40: a command whose sandbox worker is lost as well ---------------------------------------------------------
{
  $runState = static function (int $id) use ($pdo): array {
    $q = $pdo->prepare('SELECT status, error FROM stu_console_project_runs WHERE id=?');
    $q->execute([$id]);
    return $q->fetch() ?: [];
  };
  // A chat whose page is confirmed and whose command (step 2) went to the sandbox under its claim.
  $lostCommand = static function () use ($setup, $project, $pdo, $journal, $page, $test): array {
    $ctx = $setup();
    $ctx['project'] = $project($ctx);
    coreui_pfiles_write($pdo, $ctx['uid'], $ctx['project'], 'index.html', '<h1>Hallo Welt</h1>', 'create');
    $journal($ctx, 'claim', [1, $page]);
    $journal($ctx, 'finish', [1, $page, 'success', 'Datei index.html angelegt (Stand 1, 20 Bytes).', ['file_revision' => 1,
      'file_sha256' => hash('sha256', '<h1>Hallo Welt</h1>')]]);
    $journal($ctx, 'claim', [2, $test]);
    $ctx['project_run'] = (int)coreui_pruns_enqueue($pdo, $ctx['uid'], $ctx['project'], 'npm test', $ctx['session'],
      coreui_task_journal_run_fence($ctx['uid'], $ctx['session'], $test))['id'];
    unset($GLOBALS['COREUI_TASK_RUN_FENCE']);
    return $ctx;
  };

  // 65. The sandbox worker dies with the chat's worker while the command runs (a host restart): the run stays running in
  //     its record. While a live run could still be at work its step stays open; afterwards the run store's own rule ends
  //     the run as worker_lost and the step is settled as an error receipt with that reason. The command never runs again.
  $l = $lostCommand();
  // The sandbox worker's own claim of the run (tools/ember_project_runs.py claim_next_run); then it is gone.
  $pdo->prepare("UPDATE stu_console_project_runs SET status='running', started_at=NOW(), worker_pid=4343 WHERE id=?")
    ->execute([$l['project_run']]);
  $age($l, 600);
  coreui_agent_run_reap_stale($pdo, $l['uid'], $l['session']);
  crash_test($journal($l, 'reconcile_store') === ['verified' => 0, 'not_saved' => 0, 'drafts' => 0, 'failed' => 0]
    && ($actions($l)[2]['state'] ?? '') === 'claimed' && $runState($l['project_run']) === ['status' => 'running', 'error' => null],
    'a command run that a live sandbox worker could still finish keeps its step open');
  // Older than any live run may be: the run limit and the run store's 120 seconds of slack (coreui_pruns_reap).
  $pdo->prepare('UPDATE stu_console_project_runs SET started_at=DATE_SUB(NOW(), INTERVAL ? SECOND) WHERE id=?')
    ->execute([COREUI_PRUNS_RUN_SECONDS + 130, $l['project_run']]);
  crash_test($journal($l, 'reconcile_store') === ['verified' => 0, 'not_saved' => 0, 'drafts' => 0, 'failed' => 1]
    && ($actions($l)[2]['state'] ?? '') === 'error' && $runState($l['project_run']) === ['status' => 'error', 'error' => 'worker_lost'],
    'the settlement ends the lost sandbox worker\'s run by the run store\'s own rule and settles its step as failed');
  $proof = json_decode((string)($actions($l)[2]['proof_json'] ?? ''), true);
  crash_test(($proof['reconciled'] ?? '') === 'run_record' && ($proof['run_status'] ?? '') === 'error' && ($proof['run_error'] ?? '') === 'worker_lost'
    && !array_key_exists('exit_code', $proof) && ($proof['verified'] ?? null) === false && ($proof['project_run_id'] ?? 0) === $l['project_run'],
    'its receipt names the run and the store\'s reason, without an exit code: ' . json_encode($proof));
  $safe = $journal($l, 'resume_check');
  crash_test($safe === ['safe' => true, 'last_step' => 2, 'last_verified_step' => 1, 'checkpoint_version' => 1],
    'the run can resume from its confirmed page: ' . json_encode($safe));
  crash_test(str_contains($journal($l, 'resume_context'), 'Schritt 2: prun ohne Ergebnis (der Sandbox-Dienst ging waehrend des Laufs '
    . 'verloren, worker_lost; der Befehl kann die Arbeitsumgebung teilweise veraendert haben; bei Bedarf als neuen Schritt ausfuehren)')
    && $runsOf($l, $l['project']) === 1,
    'the resumed Core learns the command has no result and may run it as a new step; the settlement ran nothing');

  // 66. A restarted sandbox worker ended the run itself (tools/ember_project_runs.py recover): it is settled at once.
  $r2 = $lostCommand();
  $pdo->prepare("UPDATE stu_console_project_runs SET status='running', started_at=NOW(), worker_pid=4343 WHERE id=?")
    ->execute([$r2['project_run']]);
  $pdo->prepare("UPDATE stu_console_project_runs SET status='error', error='worker_restart', finished_at=NOW() "
    . "WHERE status='running' AND (worker_pid IS NULL OR worker_pid<>?) AND id=?")->execute([5151, $r2['project_run']]);
  $age($r2, 600);
  coreui_agent_run_reap_stale($pdo, $r2['uid'], $r2['session']);
  crash_test($journal($r2, 'reconcile_store') === ['verified' => 0, 'not_saved' => 0, 'drafts' => 0, 'failed' => 1]
    && (json_decode((string)($actions($r2)[2]['proof_json'] ?? ''), true)['run_error'] ?? '') === 'worker_restart'
    && str_contains($journal($r2, 'resume_context'), 'Schritt 2: prun ohne Ergebnis (der Sandbox-Dienst ging waehrend des Laufs '
      . 'verloren, worker_restart;'),
    'a run the restarted sandbox worker ended is settled at once, with that reason');

  // 67. No sandbox worker took the command at all: past the queue's limit the run store ends it as no_worker, and the
  //     resumed Core learns it never started.
  $q3 = $lostCommand();
  $age($q3, 600);
  coreui_agent_run_reap_stale($pdo, $q3['uid'], $q3['session']);
  crash_test($journal($q3, 'reconcile_store') === ['verified' => 0, 'not_saved' => 0, 'drafts' => 0, 'failed' => 0]
    && $runState($q3['project_run']) === ['status' => 'queued', 'error' => null], 'a queued run within the queue\'s limit keeps its step open');
  $pdo->prepare('UPDATE stu_console_project_runs SET created_at=DATE_SUB(NOW(), INTERVAL ? SECOND) WHERE id=?')
    ->execute([COREUI_PRUNS_QUEUE_SECONDS + 10, $q3['project_run']]);
  crash_test($journal($q3, 'reconcile_store') === ['verified' => 0, 'not_saved' => 0, 'drafts' => 0, 'failed' => 1]
    && $runState($q3['project_run']) === ['status' => 'error', 'error' => 'no_worker']
    && str_contains($journal($q3, 'resume_context'), 'Schritt 2: prun nicht gestartet (kein Sandbox-Dienst hat den Lauf uebernommen, '
      . 'no_worker; bei Bedarf als neuen Schritt ausfuehren)'),
    'a run no sandbox worker took ends as no_worker and the resumed Core learns it never started');
}

// #374 (0.9.49): "Fortsetzen" is offered in the row of the chat's newest interrupted question and only there; reopening
// the chat starts nothing by itself. The offer names why it is withheld.
{
  require_once $root . '/api/console_work_store.php';
  $r = $setup();
  crash_test($journal($r, 'claim', [1, $page])['status'] === 'claimed'
    && $journal($r, 'finish', [1, $page, 'success', (string)$pageStep['result'], $pageStep['actual']]), 'setup: step 1 confirmed');
  $age($r, 600);
  coreui_agent_run_reap_stale($pdo, $r['uid'], $r['session']);
  $offerOf = static fn(array $ctx): array => coreui_task_resume_offer($pdo, $ctx['uid'], $ctx['session'], $ctx['turn']);
  $rowOf = static fn(array $ctx): ?array => coreui_work_failed_turns($pdo, $ctx['uid'], $ctx['session'], [$ctx['turn']])[$ctx['turn']]['resume'] ?? null;
  crash_test($runRow($r)['status'] === 'interrupted' && $offerOf($r) === ['available' => true, 'reason' => null, 'run_id' => $r['run'], 'checkpoint' => 1]
    && $rowOf($r) === ['available' => true, 'reason' => null] && coreui_agent_run_active_snapshot($pdo, $r['uid'], $r['session']) === null,
    'the row of the lost run offers "Fortsetzen"; reopening the chat starts nothing: ' . json_encode([$offerOf($r), $rowOf($r)]));
  crash_test(coreui_task_resume_offer($pdo, $r['uid'] + 100000, $r['session'], $r['turn'])['reason'] === 'run_missing',
    'another account is offered nothing');
  $pdo->prepare("INSERT INTO stu_chat_messages (channel, session_id, user_id, character_id, character_name, message) VALUES ('console', ?, ?, 'user', 'Nutzer', 'Neue Frage')")
    ->execute([$r['session'], $r['uid']]);
  $later = (int)$pdo->lastInsertId();
  crash_test(($offerOf($r)['reason'] ?? '') === 'turn_not_latest' && $rowOf($r) === ['available' => false, 'reason' => 'turn_not_latest'],
    'after a later message the old question offers no "Fortsetzen" (its answer would land above it)');
  $pdo->prepare('UPDATE stu_chat_messages SET deleted_at=NOW() WHERE id=?')->execute([$later]);
  crash_test(($offerOf($r)['available'] ?? false) === true, 'a deleted later message does not count');
  $busy = bin2hex(random_bytes(16));
  $pdo->prepare("INSERT INTO stu_console_agent_runs (run_id, user_id, session_id, turn_id, run_key, status) VALUES (?, ?, ?, ?, 'busy', 'running')")
    ->execute([$busy, $r['uid'], $r['session'], max(1, $r['turn'] - 1)]);
  crash_test(($offerOf($r)['reason'] ?? '') === 'chat_busy', 'while another run of the chat works, "Fortsetzen" waits');
  $pdo->prepare("UPDATE stu_console_agent_runs SET status='completed', finished_at=NOW(3) WHERE run_id=?")->execute([$busy]);
  $before = $offerOf($r);
  $tap = $journal($r, 'resume_claim');
  crash_test(($before['available'] ?? false) === true && ($tap['ok'] ?? false) === true && $runRow($r)['status'] === 'running'
    && ($offerOf($r)['reason'] ?? '') === 'run_still_active' && $rowOf($r) === null,
    'the tap takes the run over once; while it works the row offers nothing');
  $age($r, 600);
  coreui_agent_run_reap_stale($pdo, $r['uid'], $r['session']);
  crash_test($rowOf($r) === ['available' => false, 'reason' => 'checkpoint_already_resumed'] && ($journal($r, 'resume_claim')['ok'] ?? true) === false,
    'when the continued run is lost again without a new confirmed step, the row says so and offers no second paid attempt');
  // The offer follows what the tap can take over: only an interrupted run, even when its journal would still allow
  // a resume (a blocked journal under a run that ended as failed, for example).
  $f = $setup();
  crash_test($journal($f, 'claim', [1, $page])['status'] === 'claimed'
    && $journal($f, 'finish', [1, $page, 'success', (string)$pageStep['result'], $pageStep['actual']]), 'setup: step 1 confirmed');
  $age($f, 600);
  coreui_agent_run_reap_stale($pdo, $f['uid'], $f['session']);
  $pdo->prepare("UPDATE stu_console_agent_runs SET status='failed', error_code='exception', finished_at=NOW(3) WHERE run_id=?")->execute([$f['run']]);
  $pdo->prepare("UPDATE stu_console_task_journal SET status='blocked' WHERE run_id=?")->execute([$f['run']]);
  crash_test(($journal($f, 'resume_check')['safe'] ?? false) === true && ($offerOf($f)['reason'] ?? '') === 'run_not_resumable',
    'a run that ended as failed offers no "Fortsetzen", even with a journal that would still allow a resume');
  $pdo->prepare("UPDATE stu_console_agent_runs SET status='running', error_code=NULL, finished_at=NULL WHERE run_id=?")->execute([$f['run']]);
  crash_test(($offerOf($f)['reason'] ?? '') === 'run_still_active', 'a run that still works offers no "Fortsetzen"');
}

echo "CoreAI task journal crash: worker killed during a tool, inside the checkpoint, between steps, inside and after a "
  . "project file write, inside and after a plan version, during a project build, inside and after the answer save and "
  . "during its Core call, during a sandbox command, during a server start and inside and after a version step, the task's "
  . "goals, a Python job and an image, right after a browser or research hand-off, and inside and after a build's writer job; "
  . "reaper, store, plan, command, process, version, goals, Python, image, hand-off, build and read settlement, answer receipt settlement, "
  . "model queue settlement, resume, "
  . "racing reconnects, one-use checkpoint, cancel, finish rule, the plan of a resumed run that wrote files and a build's "
  . "checked files saved one by one and the Fortsetzen offer only in the row of the newest interrupted question OK "
  . "(MariaDB {$version}, isolated database)\n";
