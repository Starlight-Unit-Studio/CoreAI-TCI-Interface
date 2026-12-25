<?php
declare(strict_types=1);
// CoreAI 0.9.26 (#374, UI run state): after a reload every question without an answer says how its run ended.
//   php scripts/run-state-history-selftest.php
// Before, a run the person cancelled (or one that was never started) left the question alone after a reload,
// the live "Auftrag abgebrochen." being gone; a run ended without a recorded step showed nothing either; an
// older failure stood below a question whose newer run was still at work; and the chat list stopped its
// spinner for a run that waits for a tool 15 minutes before the opened chat did. An edited question (its
// answers superseded) does not get an older failure back.
// Offline: the wiring. With a database (api/config.local.php, or COREUI_SELFTEST_DB=1 with COREUI_DB_* set,
// as in the CI job): the history query, the run details, the cancel result and both waiting windows on real
// rows inside a transaction that is rolled back.
if (PHP_SAPI !== 'cli') exit(1);
$root = dirname(__DIR__);
require_once $root . '/api/console_agent_runs.php';
require_once $root . '/api/console_work_store.php';

function rsh_test(bool $ok, string $why): void {
  if (!$ok) { fwrite(STDERR, "Run state history FAIL: {$why}\n"); exit(1); }
}

$read = static fn(string $f): string => (string)file_get_contents($root . '/' . $f);
$store = $read('api/console_work_store.php');
$runs = $read('api/console_agent_runs.php');
$actions = $read('api/console_actions.php');
$messages = $read('api/console_messages.php');

// The history decides by the turn's latest run, reports cancelled runs and runs without steps, and leaves out a
// run cancelled because its question was changed.
$fn = substr($store, (int)strpos($store, 'function coreui_work_failed_turns('), 3200);
rsh_test(COREUI_WORK_TURN_END_STATES === ['failed', 'interrupted', 'cancelled'], 'the ended states of a turn');
rsh_test(!str_contains($fn, "r.status IN ('failed','interrupted')") && !str_contains($fn, 'r.response_message_id IS NULL')
  && str_contains($fn, 'ORDER BY r.turn_id ASC, r.created_at ASC') && str_contains($fn, "|| !empty(\$run['response_message_id'])) continue;"),
  'every run of the turn is read, the latest one decides, also when it saved an answer');
rsh_test(str_contains($fn, "|| \$code === 'turn_deleted'\n") && !str_contains($fn, "if (\$steps === []) continue;"),
  'a changed question is left out, a run without steps is kept');
rsh_test(str_contains($fn, 'COALESCE(r.finished_at,r.updated_at)'), 'a run the reaper ended (no finished_at) still has its time');
rsh_test(strpos($messages, 'coreui_agent_run_reconcile_session') < strpos($messages, 'coreui_work_failed_turns('),
  'the history reconciles lost runs before it reads how turns ended');

// One waiting window for the chat list and the opened chat.
rsh_test(COREUI_AGENT_RUN_WAITING_TOOL_SECONDS === 2700, 'a run waiting for a tool counts for 45 minutes');
$working = substr($runs, (int)strpos($runs, 'function coreui_agent_run_working_sessions('), 900);
$snapshot = substr($runs, (int)strpos($runs, 'function coreui_agent_run_active_snapshot('), 900);
rsh_test(str_contains($working, "(status='waiting_tool' AND updated_at >= DATE_SUB(NOW(3), INTERVAL ? SECOND))")
  && str_contains($working, 'COREUI_AGENT_RUN_WAITING_TOOL_SECONDS]') && !str_contains($working, '1800 SECOND'),
  'the chat list uses the shared window');
rsh_test(str_contains($snapshot, 'AND updated_at >= DATE_SUB(NOW(3), INTERVAL ? SECOND)')
  && str_contains($snapshot, '$stmt->execute([$uid,$sessionId,COREUI_AGENT_RUN_WAITING_TOOL_SECONDS]);')
  && !str_contains($snapshot, '45 MINUTE'), 'the opened chat uses the shared window');

// The page that polls a run or asks to stop it learns why it ended and whether it saved an answer.
rsh_test(str_contains($actions, "'error_code'=>\$run['error_code'] ?? null,\n        'answered'=>!empty(\$run['response_message_id'])]);"),
  'the run status says whether an answer was saved');
$cancel = substr($runs, (int)strpos($runs, 'function coreui_agent_run_request_cancel('), 2200);
rsh_test(str_contains($cancel, "return ['status'=>'cancelled','cancel_requested'=>true,'error_code'=>null,'answered'=>false];")
  && str_contains($cancel, "'answered'=>!empty(\$run['response_message_id']),"), 'the cancel result says it too');

$dbWanted = is_file($root . '/api/config.local.php') || getenv('COREUI_SELFTEST_DB') === '1';
if (!$dbWanted) {
  echo "CoreAI run state after a reload: history query, waiting window and cancel result wiring OK (no database here)\n";
  exit(0);
}
require_once $root . '/api/config.php';
require_once $root . '/api/helpers.php';
require_once $root . '/api/db.php';
$pdo = stu_pdo();
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
rsh_test(coreui_agent_run_schema_ready($pdo) && coreui_work_schema_ready($pdo), 'migrations 012 and 013 applied');
$pdo->exec('SET FOREIGN_KEY_CHECKS=0');
$pdo->beginTransaction();
try {
  $uid = random_int(1500000000, 1900000000);
  $session = 'rsh' . bin2hex(random_bytes(6));
  $other = 'rso' . bin2hex(random_bytes(6));
  $question = static function (string $sessionId, int $owner = 0) use ($pdo, $uid): int {
    $pdo->prepare("INSERT INTO stu_chat_messages (channel,session_id,user_id,character_id,character_name,message) "
      . "VALUES ('console',?,?,'user','Tester','Frage')")->execute([$sessionId, $owner ?: $uid]);
    return (int)$pdo->lastInsertId();
  };
  $answer = static function (string $sessionId, int $turn) use ($pdo, $uid): int {
    $pdo->prepare("INSERT INTO stu_chat_messages (channel,session_id,user_id,character_id,character_name,message,reply_to_id) "
      . "VALUES ('console',?,?,'ember','Mara','Antwort',?)")->execute([$sessionId, $uid, $turn]);
    return (int)$pdo->lastInsertId();
  };
  // A run created $age seconds ago (later runs of the same turn are created later).
  $run = static function (string $sessionId, int $turn, string $key, string $status, ?string $code, int $age,
      ?int $response = null, bool $finished = true, int $owner = 0) use ($pdo, $uid): string {
    $id = bin2hex(random_bytes(16));
    $pdo->prepare('INSERT INTO stu_console_agent_runs (run_id,user_id,session_id,turn_id,run_key,response_message_id,status,error_code,'
      . 'created_at,updated_at,finished_at) VALUES (?,?,?,?,?,?,?,?,DATE_SUB(NOW(3), INTERVAL ? SECOND),'
      . 'DATE_SUB(NOW(3), INTERVAL ? SECOND),' . ($finished ? 'DATE_SUB(NOW(3), INTERVAL ? SECOND)' : 'NULL') . ')')
      ->execute(array_merge([$id, $owner ?: $uid, $sessionId, $turn, $key, $response, $status, $code, $age, $age],
        $finished ? [$age] : []));
    return $id;
  };
  $step = static function (string $sessionId, int $turn, string $key, string $title, string $state = 'info') use ($pdo, $uid): void {
    $pdo->prepare('INSERT INTO stu_console_work_events (user_id,session_id,turn_id,run_key,kind,state,title,details_json) '
      . "VALUES (?,?,?,?,'run',?,?,'{}')")->execute([$uid, $sessionId, $turn, $key, $state, $title]);
  };

  $failed = $question($session);           // 1: failed with steps (as before 0.9.26)
  $run($session, $failed, 'base', 'failed', 'empty_response', 300);
  $step($session, $failed, 'base', 'Keine auswertbare Core-Antwort', 'error');
  $cancelled = $question($session);        // 2: the person cancelled, with steps
  $run($session, $cancelled, 'base', 'cancelled', null, 280);
  $step($session, $cancelled, 'base', 'Auftrag gestartet');
  $step($session, $cancelled, 'base', 'Auftrag auf Wunsch abgebrochen');
  $never = $question($session);            // 3: never started, no step
  $run($session, $never, 'base', 'cancelled', 'never_started', 900);
  $lost = $question($session);             // 4: lost worker, no step, no finished_at (the reaper leaves it empty)
  $run($session, $lost, 'base', 'interrupted', 'worker_lost', 260, null, false);
  $changed = $question($session);          // 5: cancelled because the question was changed
  $run($session, $changed, 'base', 'cancelled', 'turn_deleted', 240);
  $step($session, $changed, 'base', 'Antwort verworfen, die Nachricht wurde geaendert');
  $answered = $question($session);         // 6: failed first, then answered by a new variant
  $run($session, $answered, 'base', 'failed', 'empty_response', 220);
  $answerId = $answer($session, $answered);
  $run($session, $answered, str_repeat('a', 32), 'completed', null, 200, $answerId);
  $rerun = $question($session);            // 7: failed first, a new run is at work now
  $run($session, $rerun, 'base', 'failed', 'empty_response', 180);
  $step($session, $rerun, 'base', 'Keine auswertbare Core-Antwort', 'error');
  $run($session, $rerun, str_repeat('b', 32), 'running', null, 5, null, false);
  $retried = $question($session);          // 8: failed first, the new run was cancelled
  $run($session, $retried, 'base', 'failed', 'empty_response', 160);
  $step($session, $retried, 'base', 'Keine auswertbare Core-Antwort', 'error');
  $run($session, $retried, str_repeat('c', 32), 'cancelled', null, 150);
  $waiting = $question($session);          // 9: waits for a browser job
  $run($session, $waiting, 'base', 'waiting_tool', null, 120, null, false);
  $foreign = $question($session, $uid + 1); // 10: another account's run in the same session id
  $run($session, $foreign, 'base', 'failed', 'empty_response', 100, null, true, $uid + 1);
  $elsewhere = $question($other);          // 11: another session of this account
  $run($other, $elsewhere, 'base', 'failed', 'empty_response', 90);
  $edited = $question($session);           // 12: failed, then answered; the question was edited since, which
  $run($session, $edited, 'base', 'failed', 'empty_response', 80); // supersedes (soft-deletes) the answer
  $step($session, $edited, 'base', 'Keine auswertbare Core-Antwort', 'error');
  $supersededAnswer = $answer($session, $edited);
  $run($session, $edited, str_repeat('d', 32), 'completed', null, 70, $supersededAnswer);
  $partial = $question($session);          // 13: the latest run saved a partial answer, superseded since
  $run($session, $partial, 'base', 'failed', 'empty_response', 60);
  $partialAnswer = $answer($session, $partial);
  $run($session, $partial, str_repeat('e', 32), 'interrupted', 'worker_lost', 50, $partialAnswer);
  $pdo->prepare('UPDATE stu_chat_messages SET deleted_at=NOW() WHERE id IN (?,?)')->execute([$supersededAnswer, $partialAnswer]);

  $turns = [$failed, $cancelled, $never, $lost, $changed, $answered, $rerun, $retried, $waiting, $foreign, $elsewhere, $edited, $partial];
  $map = coreui_work_failed_turns($pdo, $uid, $session, $turns);
  rsh_test(array_keys($map) === [$failed, $cancelled, $never, $lost, $retried],
    'exactly the questions whose latest run ended without an answer: ' . json_encode(array_keys($map)));
  $titles = static fn(array $entry): array => array_map(static fn(array $e): string => (string)$e['title'], $entry['work_events']);
  rsh_test($map[$failed]['status'] === 'failed' && $map[$failed]['error_code'] === 'empty_response'
    && $titles($map[$failed]) === ['Keine auswertbare Core-Antwort'], 'a failed run keeps its steps (0.8.80)');
  rsh_test($map[$cancelled]['status'] === 'cancelled' && $map[$cancelled]['error_code'] === null
    && $titles($map[$cancelled]) === ['Auftrag gestartet', 'Auftrag auf Wunsch abgebrochen'], 'a cancelled run comes back with its steps');
  rsh_test($map[$never]['status'] === 'cancelled' && $map[$never]['error_code'] === 'never_started'
    && $map[$never]['work_events'] === [], 'a run that was never started, without steps');
  rsh_test($map[$lost]['status'] === 'interrupted' && $map[$lost]['error_code'] === 'worker_lost'
    && $map[$lost]['work_events'] === [] && is_string($map[$lost]['finished_at'])
    && abs(strtotime($map[$lost]['finished_at']) - (time() - 260)) < 120, 'a lost run without steps, with the time of its end');
  rsh_test($map[$retried]['status'] === 'cancelled' && $titles($map[$retried]) === [],
    'the latest run decides: the cancelled new variant, not the older failure and its steps');
  rsh_test(!isset($map[$rerun]), 'no old failure below a question whose new run is at work');
  rsh_test(!isset($map[$edited]) && !isset($map[$partial]), 'no old failure below an edited question whose latest run had answered');
  rsh_test(coreui_work_failed_turns($pdo, $uid, $other, [$elsewhere]) !== [] && coreui_work_failed_turns($pdo, $uid + 2, $session, $turns) === [],
    'scoped by account and session');

  // The details of a saved answer: the run's status and error code (0.9.25 classes included).
  $limited = $question($session);
  $limitedAnswer = $answer($session, $limited);
  $limitedRun = $run($session, $limited, 'base', 'interrupted', 'provider_rate_limited', 30, $limitedAnswer);
  $details = coreui_agent_run_map_for_responses($pdo, $uid, $session, [$limitedAnswer, $answerId]);
  rsh_test(($details[$limitedAnswer]['status'] ?? '') === 'interrupted' && ($details[$limitedAnswer]['error_code'] ?? '') === 'provider_rate_limited'
    && ($details[$answerId]['status'] ?? '') === 'completed' && array_key_exists('error_code', $details[$answerId])
    && $details[$answerId]['error_code'] === null, 'an answer carries its run status and reason');

  // The cancel result: why it ended and whether an answer was saved.
  $queued = $question($session);
  $queuedRun = $run($session, $queued, 'base', 'queued', null, 2, null, false);
  $stop = coreui_agent_run_request_cancel($pdo, $uid, $session, $queuedRun);
  rsh_test($stop === ['status'=>'cancelled','cancel_requested'=>true,'error_code'=>null,'answered'=>false], 'a queued run stops at once, without an answer');
  $late = coreui_agent_run_request_cancel($pdo, $uid, $session, $limitedRun);
  rsh_test($late['status'] === 'interrupted' && $late['error_code'] === 'provider_rate_limited' && $late['answered'] === true,
    'a stop that comes after the end says why it ended and that an answer is saved');

  // One waiting window: the chat list and the opened chat agree on a run waiting for a tool.
  foreach ([[COREUI_AGENT_RUN_WAITING_TOOL_SECONDS - 300, true], [COREUI_AGENT_RUN_WAITING_TOOL_SECONDS + 300, false]] as [$age, $atWork]) {
    $waitSession = 'rsw' . bin2hex(random_bytes(6));
    $waitTurn = $question($waitSession);
    $waitRun = $run($waitSession, $waitTurn, 'base', 'waiting_tool', null, $age, null, false);
    $list = isset(coreui_agent_run_working_sessions($pdo, $uid)[$waitSession]);
    $open = coreui_agent_run_active_snapshot($pdo, $uid, $waitSession);
    rsh_test($list === $atWork && (($open !== null && $open['id'] === $waitRun) === $atWork),
      'chat list and opened chat agree after ' . $age . ' s: list ' . var_export($list, true) . ', chat ' . var_export($open !== null, true));
  }
  // Before 0.9.26 the list stopped after 30 minutes while the chat still showed the run.
  $gapSession = 'rsg' . bin2hex(random_bytes(6));
  $gapRun = $run($gapSession, $question($gapSession), 'base', 'waiting_tool', null, 2100, null, false);
  rsh_test(isset(coreui_agent_run_working_sessions($pdo, $uid)[$gapSession])
    && (coreui_agent_run_active_snapshot($pdo, $uid, $gapSession)['id'] ?? '') === $gapRun, 'after 35 minutes both still show the run');
} finally {
  if ($pdo->inTransaction()) $pdo->rollBack();
  $pdo->exec('SET FOREIGN_KEY_CHECKS=1');
}
echo "CoreAI run state after a reload: cancelled, never started and stepless runs, the latest run deciding, run reasons, the cancel result and one waiting window OK (database)\n";
