<?php
declare(strict_types=1);

require_once __DIR__ . '/console_task_journal.php';
require_once __DIR__ . '/console_task_jobs.php';
require_once __DIR__ . '/console_composer_intent.php';

/**
 * P05 durable console runs. Never store prompts, raw reasoning or tool output.
 * All reads/writes are scoped to user + session + run ID.
 */
function coreui_agent_run_schema_ready(PDO $pdo): bool {
  try {
    $pdo->query('SELECT run_id,user_id,session_id,turn_id,run_key,response_message_id,browse_job_id,cancel_requested_at,status,'
      . 'error_code,created_at,started_at,updated_at,finished_at FROM stu_console_agent_runs LIMIT 0');
    return true;
  } catch (Throwable $e) {
    return false;
  }
}

/**
 * 0.6.9: a live worker refreshes its run at least every 15 seconds (ember_agent_heartbeat in
 * chat.php, from every cancellation check during a model stream, the model queue and tool waits).
 * A run without that sign of life has lost its worker: the PHP container was recreated by an
 * update, or the process was killed. Before, such a run stayed "running" for ever: the chat
 * showed "Core denkt nach", a cancel never finished and the chat could not be deleted.
 */
const COREUI_AGENT_RUN_STALE_SECONDS = 180;
/** After a cancel request the worker answers within a second; without a sign of life for this long it is gone. */
const COREUI_AGENT_RUN_CANCEL_STALE_SECONDS = 45;
/** A queued run is claimed by its stream at once; one that waited this long was never started. */
const COREUI_AGENT_RUN_QUEUED_STALE_SECONDS = 600;
/**
 * #374 (0.9.26): how long a run that waits for a tool (a browser job) counts as at work, measured from its last
 * change. The chat list (its spinner) and the opened chat (the active run after a reload) use this one value;
 * before, the list stopped after 30 minutes and the chat after 45, so for a quarter of an hour the list said
 * Mara was done while the chat showed her at work.
 */
const COREUI_AGENT_RUN_WAITING_TOOL_SECONDS = 2700;

function coreui_agent_run_heartbeat(PDO $pdo, int $uid, string $sessionId, string $runId): void {
  $stmt = $pdo->prepare("UPDATE stu_console_agent_runs SET updated_at=NOW(3) "
    . "WHERE run_id=? AND user_id=? AND session_id=? AND status IN ('running','waiting_tool')");
  $stmt->execute([$runId,$uid,$sessionId]);
}

/**
 * Ends the runs of this session whose worker is gone: cancelled when the user asked for it
 * (or $asCancel), otherwise interrupted (error_code worker_lost). Never touches a run that
 * showed a sign of life within $staleSeconds. Returns the number of runs ended.
 */
function coreui_agent_run_reap_stale(PDO $pdo, int $uid, string $sessionId,
    int $staleSeconds = COREUI_AGENT_RUN_STALE_SECONDS, bool $asCancel = false): int {
  if ($uid <= 0 || !preg_match('/^[a-z0-9_-]{8,40}$/iD', $sessionId)
      || !coreui_agent_run_schema_ready($pdo)) return 0;
  $stale = max(15, $staleSeconds);
  $cancel = $asCancel ? 1 : 0;
  // #374 (0.9.23): a run whose answer is saved ends from that answer's receipt first, as its worker would
  // have ended it. Only what is left (no receipt, or its settlement failed) ends below as lost.
  $settled = coreui_agent_run_settle_answers($pdo, $uid, $sessionId, $stale);
  // #374 (0.9.38): a run whose worker died right after handing a step to a browser task waits for that task as its
  // worker would have; a Deep Research run whose plan was never saved is withdrawn. What is left ends below as lost.
  if (!$asCancel) $settled += coreui_agent_run_settle_handoffs($pdo, $uid, $sessionId, $stale);
  // finished_at first: MariaDB applies the assignments from left to right.
  $lost = $pdo->prepare(
    "UPDATE stu_console_agent_runs SET error_code='worker_lost',"
    . "finished_at=CASE WHEN ?=1 OR cancel_requested_at IS NOT NULL THEN NOW(3) ELSE finished_at END,"
    . "status=CASE WHEN ?=1 OR cancel_requested_at IS NOT NULL THEN 'cancelled' ELSE 'interrupted' END,"
    . "updated_at=NOW(3) "
    . "WHERE user_id=? AND session_id=? AND status='running' AND updated_at < DATE_SUB(NOW(3), INTERVAL "
    // A run with a cancel request answers within a second when its worker lives: the short limit
    // applies, so the page that polls after "Auftrag abbrechen" sees the end in time.
    . "CASE WHEN cancel_requested_at IS NOT NULL THEN ? ELSE ? END SECOND)"
  );
  $lost->execute([$cancel,$cancel,$uid,$sessionId,min($stale, COREUI_AGENT_RUN_CANCEL_STALE_SECONDS),$stale]);
  $ended = $lost->rowCount();
  if ($ended > 0 && coreui_task_journal_schema_ready($pdo)) {
    try {
      $sync=$pdo->prepare('UPDATE stu_console_task_journal j '
        . 'JOIN stu_console_agent_runs r ON r.run_id=j.run_id '
        . 'SET j.status=r.status,j.last_error_code=r.error_code,'
        . 'j.finished_at=r.finished_at,j.updated_at=NOW(3) '
        . "WHERE r.user_id=? AND r.session_id=? "
        . "AND r.status IN ('interrupted','cancelled') "
        . "AND j.status IN ('running','queued')");
      $sync->execute([$uid,$sessionId]);
    } catch (Throwable $e) {
      error_log('[CoreAI] task stale reconciliation: '.get_class($e));
    }
  }
  $never = $pdo->prepare(
    "UPDATE stu_console_agent_runs SET error_code='never_started',finished_at=NOW(3),status='cancelled',updated_at=NOW(3) "
    . "WHERE user_id=? AND session_id=? AND status='queued' AND updated_at < DATE_SUB(NOW(3), INTERVAL ? SECOND)"
  );
  $never->execute([$uid,$sessionId,COREUI_AGENT_RUN_QUEUED_STALE_SECONDS]);
  return $settled + $ended + $never->rowCount();
}

/**
 * 0.6.19: chats in which Mara is working right now, for the spinner in the chat
 * list ([session_id => true]). Only runs with a recent sign of life count, with
 * the same limits as the reaper, so a lost worker never shows a spinner for long;
 * a run waiting for a tool (browser job) counts for COREUI_AGENT_RUN_WAITING_TOOL_SECONDS (0.9.26: 45 minutes,
 * the same window as the active run of an opened chat).
 */
function coreui_agent_run_working_sessions(PDO $pdo, int $uid): array {
  if ($uid <= 0 || !coreui_agent_run_schema_ready($pdo)) return [];
  $st = $pdo->prepare(
    "SELECT DISTINCT session_id FROM stu_console_agent_runs WHERE user_id=? AND ("
    . "(status='running' AND updated_at >= DATE_SUB(NOW(3), INTERVAL ? SECOND)) OR "
    . "(status='queued' AND updated_at >= DATE_SUB(NOW(3), INTERVAL ? SECOND)) OR "
    . "(status='waiting_tool' AND updated_at >= DATE_SUB(NOW(3), INTERVAL ? SECOND)))"
  );
  $st->execute([$uid, COREUI_AGENT_RUN_STALE_SECONDS, COREUI_AGENT_RUN_QUEUED_STALE_SECONDS,
    COREUI_AGENT_RUN_WAITING_TOOL_SECONDS]);
  $working = [];
  foreach ($st->fetchAll(PDO::FETCH_COLUMN) ?: [] as $sessionId) $working[(string)$sessionId] = true;
  return $working;
}

function coreui_agent_run_valid_key(string $runKey): bool {
  return (bool)preg_match('/^[a-z0-9_-]{1,48}$/D', $runKey);
}

function coreui_agent_run_allowed_transition(string $from, string $to): bool {
  $allowed = [
    'queued' => ['running','cancelled'],
    'running' => ['waiting_tool','completed','failed','interrupted','cancelled'],
    'waiting_tool' => ['completed','failed','interrupted','cancelled'],
    'interrupted' => ['cancelled'],
  ];
  return in_array($to, $allowed[$from] ?? [], true);
}

function coreui_agent_run_get(PDO $pdo, int $uid, string $sessionId, string $runId): ?array {
  if ($uid <= 0 || !preg_match('/^[a-z0-9_-]{8,40}$/iD', $sessionId)
      || !preg_match('/^[a-f0-9]{32}$/D', $runId)) return null;
  $stmt = $pdo->prepare('SELECT run_id,turn_id,run_key,response_message_id,browse_job_id,cancel_requested_at,status,error_code,'
    . 'created_at,started_at,updated_at,finished_at FROM stu_console_agent_runs '
    . 'WHERE run_id=? AND user_id=? AND session_id=? LIMIT 1');
  $stmt->execute([$runId,$uid,$sessionId]);
  $row = $stmt->fetch(PDO::FETCH_ASSOC);
  return is_array($row) ? $row : null;
}

/**
 * Idempotent across concurrent PHP workers and reconnects. The unique index
 * ensures that the same turn + action cannot create a second run.
 */
function coreui_agent_run_ensure(
  PDO $pdo, int $uid, string $sessionId, int $turnId, string $runKey = 'base'
): array {
  if ($uid <= 0 || $turnId <= 0
      || !preg_match('/^[a-z0-9_-]{8,40}$/iD', $sessionId)
      || !coreui_agent_run_valid_key($runKey)) {
    throw new InvalidArgumentException('invalid_agent_run');
  }
  $stmt = $pdo->prepare('SELECT id FROM stu_console_sessions WHERE id=? AND user_id=? LIMIT 1');
  $stmt->execute([$sessionId,$uid]);
  if (!$stmt->fetchColumn()) throw new RuntimeException('session_not_found');

  $stmt = $pdo->prepare("SELECT id FROM stu_chat_messages WHERE id=? AND user_id=? "
    . "AND session_id=? AND channel='console' AND deleted_at IS NULL LIMIT 1");
  $stmt->execute([$turnId,$uid,$sessionId]);
  if (!$stmt->fetchColumn()) throw new RuntimeException('turn_not_found');

  $newId = bin2hex(random_bytes(16));
  $stmt = $pdo->prepare('INSERT INTO stu_console_agent_runs '
    . '(run_id,user_id,session_id,turn_id,run_key,status) '
    . "VALUES (?,?,?,?,?,'queued') ON DUPLICATE KEY UPDATE run_id=run_id");
  $stmt->execute([$newId,$uid,$sessionId,$turnId,$runKey]);

  $stmt = $pdo->prepare('SELECT run_id,turn_id,run_key,response_message_id,browse_job_id,cancel_requested_at,status,error_code,'
    . 'created_at,started_at,updated_at,finished_at FROM stu_console_agent_runs '
    . 'WHERE user_id=? AND session_id=? AND turn_id=? AND run_key=? LIMIT 1');
  $stmt->execute([$uid,$sessionId,$turnId,$runKey]);
  $row = $stmt->fetch(PDO::FETCH_ASSOC);
  if (!is_array($row)) throw new RuntimeException('agent_run_unavailable');
  return $row;
}

/** A resumed browser job trusts only the saved user turn for UI visibility. */
function coreui_agent_run_live_browser_selected(PDO $pdo, int $uid, string $sessionId, int $turnId): bool {
  $stmt = $pdo->prepare("SELECT message FROM stu_chat_messages
    WHERE id=? AND user_id=? AND session_id=? AND channel='console'
      AND deleted_at IS NULL LIMIT 1");
  $stmt->execute([$turnId,$uid,$sessionId]);
  $message = $stmt->fetchColumn();
  return is_string($message) && coreui_composer_live_browser_selected($message);
}

/**
 * One currently active job for the already authenticated session. A page
 * reload must NEVER reissue inference; it can only observe this saved run.
 */
function coreui_agent_run_active_snapshot(PDO $pdo, int $uid, string $sessionId): ?array {
  if ($uid <= 0 || !preg_match('/^[a-z0-9_-]{8,40}$/iD', $sessionId)
      || !coreui_agent_run_schema_ready($pdo)) return null;
  // 0.6.9: a run whose worker is gone is no active run (no endless "Core denkt nach").
  coreui_agent_run_reap_stale($pdo, $uid, $sessionId);
  $stmt = $pdo->prepare("SELECT run_id,turn_id,run_key,status,cancel_requested_at,browse_job_id
    FROM stu_console_agent_runs
    WHERE user_id=? AND session_id=?
      AND status IN ('queued','running','waiting_tool')
      AND NOT (status='waiting_tool' AND response_message_id IS NOT NULL)
      AND updated_at >= DATE_SUB(NOW(3), INTERVAL ? SECOND)
    ORDER BY updated_at DESC, created_at DESC LIMIT 1");
  $stmt->execute([$uid,$sessionId,COREUI_AGENT_RUN_WAITING_TOOL_SECONDS]);
  $row = $stmt->fetch(PDO::FETCH_ASSOC);
  if (!is_array($row) && coreui_task_journal_schema_ready($pdo)) {
    // Reopening an ordinary or project chat can restore a crashed turn
    // without making a NEW user message. Only a truly VERIFIED checkpoint
    // is offered, and only once per checkpoint version. The stream must
    // atomically claim it before issuing a paid model request.
    // #374 (0.9.23): never for a turn that already has a saved answer (also a run from before 0.9.23 whose
    // worker died between saving the answer and binding it): its reconnect only sends that answer again.
    $resume=$pdo->prepare("SELECT r.run_id,r.turn_id,r.run_key,r.status,r.cancel_requested_at "
      . "FROM stu_console_agent_runs r WHERE r.user_id=? AND r.session_id=? "
      . "AND r.status='interrupted' AND r.response_message_id IS NULL "
      . "AND r.cancel_requested_at IS NULL AND r.run_key='base' "
      . "AND NOT EXISTS (SELECT 1 FROM stu_chat_messages m WHERE m.user_id=r.user_id AND m.session_id=r.session_id "
      . "AND m.reply_to_id=r.turn_id AND m.channel='console' AND m.deleted_at IS NULL) "
      . "ORDER BY r.updated_at DESC LIMIT 3");
    $resume->execute([$uid,$sessionId]);
    foreach (($resume->fetchAll(PDO::FETCH_ASSOC) ?: []) as $candidate) {
      $id=(string)$candidate['run_id'];
      // #374 (0.9.22): a file step its lost worker left open is settled from the store's receipt, so
      // the run can be offered from its confirmed steps instead of staying blocked for good.
      coreui_task_journal_reconcile_store($pdo,$uid,$sessionId,$id);
      $safe=coreui_task_journal_resume_check($pdo,$uid,$sessionId,$id);
      if (($safe['safe']??false)!==true) continue;
      return [
        'id'=>$id,'turn_id'=>(int)$candidate['turn_id'],
        'run_key'=>'base','status'=>'queued','cancel_requested'=>false,
        'resume_checkpoint'=>(int)$safe['checkpoint_version'],
      ];
    }
    // #374 (0.9.29): a run whose only replies are the reports of its own browser tasks and whose goals are still
    // open continues after them in the same way, once per verified checkpoint (coreui_task_jobs_continuation).
    // 'async_results' names those reports: they are no answer of the run.
    if (coreui_task_jobs_ready($pdo)) {
      $continued=$pdo->prepare("SELECT r.turn_id FROM stu_console_agent_runs r WHERE r.user_id=? AND r.session_id=? "
        . "AND r.status='interrupted' AND r.response_message_id IS NULL AND r.cancel_requested_at IS NULL "
        . "AND r.run_key='base' AND EXISTS (SELECT 1 FROM stu_console_task_jobs b WHERE b.run_id=r.run_id "
        . "AND b.user_id=r.user_id AND b.session_id=r.session_id) ORDER BY r.updated_at DESC LIMIT 3");
      $continued->execute([$uid,$sessionId]);
      foreach (($continued->fetchAll(PDO::FETCH_COLUMN) ?: []) as $turnId) {
        $offer=coreui_task_jobs_continuation($pdo,$uid,$sessionId,(int)$turnId);
        if ($offer===null) continue;
        return [
          'id'=>$offer['run_id'],'turn_id'=>(int)$offer['turn_id'],
          'run_key'=>'base','status'=>'queued','cancel_requested'=>false,
          'resume_checkpoint'=>$offer['checkpoint'],'continuation'=>true,
          'async_results'=>$offer['results'],
        ];
      }
    }
  }
  if (!is_array($row)) return null;
  $browseJobId = $row['status'] === 'waiting_tool' ? (int)($row['browse_job_id'] ?? 0) : 0;
  $active = [
    'id'=>(string)$row['run_id'],
    'turn_id'=>(int)$row['turn_id'],
    'run_key'=>(string)$row['run_key'],
    'status'=>(string)$row['status'],
    'cancel_requested'=>!empty($row['cancel_requested_at']),
    'browse_job_id'=>$browseJobId,
    'browse_show_live'=>$browseJobId > 0 && coreui_agent_run_live_browser_selected($pdo,$uid,$sessionId,(int)$row['turn_id']),
  ];
  // #374 (0.9.29): a base run that continues after the reports of its own browser tasks names them, so the chat
  // does not take one of them for the run's answer while it still works.
  if ($active['run_key'] === 'base' && coreui_task_jobs_has_binding($pdo,$uid,$sessionId,$active['id'])) {
    $own = [];
    foreach (coreui_task_jobs_results($pdo,$uid,$sessionId,$active['id']) as $result)
      if ($result['message_id'] > 0) $own[] = $result['message_id'];
    if ($own !== []) $active['async_results'] = $own;
  }
  return $active;
}

/** Compare-and-swap transition: a second worker cannot claim an active run. */
function coreui_agent_run_transition(
  PDO $pdo, int $uid, string $sessionId, string $runId,
  string $from, string $to, ?string $errorCode = null
): bool {
  $tracked=$to==='completed' && coreui_task_jobs_has_binding($pdo,$uid,$sessionId,$runId);
  $ready=$tracked && coreui_task_jobs_ready($pdo);
  if ($ready) {
    // Keep the parent fence until both evidence validation and status commit
    // finish, including a concurrent owner cancellation or worker callback.
    return coreui_task_jobs_atomic($pdo,static function()use($pdo,$uid,$sessionId,$runId,$from,$to,$errorCode):bool {
      coreui_task_jobs_parent($pdo,$uid,$sessionId,$runId,true);
      return coreui_agent_run_transition_commit($pdo,$uid,$sessionId,$runId,$from,$to,$errorCode,true,true);
    });
  }
  return coreui_agent_run_transition_commit($pdo,$uid,$sessionId,$runId,$from,$to,$errorCode,$tracked,false);
}

/** Internal CAS, called with the async parent fence held when completing. */
function coreui_agent_run_transition_commit(
  PDO $pdo, int $uid, string $sessionId, string $runId,
  string $from, string $to, ?string $errorCode = null,
  bool $asyncTracked = false, bool $asyncReady = false
): bool {
  if (!coreui_agent_run_allowed_transition($from,$to)) {
    throw new InvalidArgumentException('invalid_agent_transition');
  }
  if ($errorCode !== null && !preg_match('/^[a-z0-9_]{1,64}$/D', $errorCode)) {
    throw new InvalidArgumentException('invalid_agent_error');
  }
  if ($to==='completed' && $asyncTracked && !$asyncReady) { $to='interrupted'; $errorCode='async_schema_missing'; }
  // A plan message acknowledges the request; it cannot complete its live worker.
  // Reuse the same action evidence/goal validator for synchronous and async exits.
  $release=0;
  if ($to==='completed' && $asyncTracked && $asyncReady) {
    try {
      $next=coreui_task_jobs_atomic($pdo,static function()use($pdo,$uid,$sessionId,$runId):?array {
        $parent=coreui_task_jobs_parent($pdo,$uid,$sessionId,$runId,true);
        if ($parent===null || !in_array($parent['status'],['running','waiting_tool'],true))
          return coreui_task_jobs_has_binding($pdo,$uid,$sessionId,$runId)
            ?['status'=>'interrupted','reason'=>'async_source_missing']:null;
        $outcomes=coreui_task_jobs_collect($pdo,$uid,$sessionId,$runId,$parent);
        if ($outcomes!==[] && !empty($parent['cancel_requested_at'])) return ['status'=>'cancelled','reason'=>'async_cancelled'];
        return coreui_task_jobs_status($pdo,$uid,$sessionId,$runId,$outcomes,$parent);
      });
      if ($next!==null) { $to=$next['status']; $errorCode=$next['reason']; $release=(int)($next['release']??0); }
    } catch (Throwable $e) { $to='interrupted'; $errorCode='async_reconcile_failed'; }
  }
  $stmt = $pdo->prepare(
    "UPDATE stu_console_agent_runs SET status=?,error_code=?,updated_at=NOW(3),"
    . "started_at=CASE WHEN ?='running' THEN COALESCE(started_at,NOW(3)) ELSE started_at END,"
    . "finished_at=CASE WHEN ? IN ('completed','failed','interrupted','cancelled') THEN NOW(3) ELSE finished_at END "
    . "WHERE run_id=? AND user_id=? AND session_id=? AND status=?"
  );
  $stmt->execute([$to,$errorCode,$to,$to,$runId,$uid,$sessionId,$from]);
  $changed=$stmt->rowCount() === 1;
  // #374 (0.9.45): a verified Deep Research ends its run as interrupted to continue it; its plan is no longer its
  // answer. In the parent fence's transaction (coreui_agent_run_transition), so the two never part.
  if ($changed && $release>0 && !coreui_task_jobs_release_plan($pdo,$uid,$sessionId,$runId,$release))
    throw new RuntimeException('agent_plan_release_failed');
  if ($changed && coreui_task_journal_schema_ready($pdo)) {
    try { coreui_task_journal_sync($pdo,$uid,$sessionId,$runId,$to,$errorCode); }
    catch (Throwable $e) {
      // The existing agent-run status is authoritative and can be
      // reconciled; never turn a database status into fabricated work.
      error_log('[CoreAI] task run projection: ' . get_class($e));
    }
  }
  if ($changed && $to==='waiting_tool') coreui_task_jobs_reconcile_run($pdo,$uid,$sessionId,$runId);
  return $changed;
}

/**
 * #374 (0.9.23): the receipt a saved answer leaves on its still running run (in error_code, together with
 * response_message_id), and the end each one stands for: [status, error_code]. The answer's own insert
 * transaction writes it (coreui_agent_run_answer_receipt), so a run whose worker dies right after saving
 * the answer is settled from it (coreui_agent_run_settle_answers) exactly as the worker would have ended it.
 */
const COREUI_AGENT_RUN_ANSWER_RECEIPTS = [
  'answer_saved' => ['completed', null],
  'task_incomplete' => ['interrupted', 'task_incomplete'],
  // #374 (0.9.25): an answer that explains a failed Core call keeps that call's class (api/core_call_outcome.php)
  // as the run's error code, so a run stopped by HTTP 429 or a refused key never reads as a generic interruption.
  'model_queue_timeout' => ['interrupted', 'model_queue_timeout'],
  'provider_credentials_missing' => ['interrupted', 'provider_credentials_missing'],
  'provider_rate_limited' => ['interrupted', 'provider_rate_limited'],
  'provider_auth_refused' => ['interrupted', 'provider_auth_refused'],
  'provider_context_exceeded' => ['interrupted', 'provider_context_exceeded'],
  'provider_http_error' => ['interrupted', 'provider_http_error'],
  'provider_error' => ['interrupted', 'provider_error'],
  'core_timeout' => ['interrupted', 'core_timeout'],
  'transport_error' => ['interrupted', 'transport_error'],
  'output_incomplete' => ['interrupted', 'output_incomplete'],
  'output_filtered' => ['interrupted', 'output_filtered'],
  'output_limit_reached' => ['interrupted', 'output_limit_reached'],
  'reasoning_only' => ['interrupted', 'reasoning_only'],
  'empty_output' => ['interrupted', 'empty_output'],
  // #374 (0.9.28): a native plan that stayed a draft, and a build without every requested file
  // (api/console_native_tools.php), end the run as open work with their own reason.
  'plan_incomplete' => ['interrupted', 'plan_incomplete'],
  'build_incomplete' => ['interrupted', 'build_incomplete'],
];

/**
 * #374 (0.9.25): the receipt of an answer: 'answer_saved' for a completed run, otherwise the interruption's own
 * reason when it has a receipt (a failed Core call's class), else 'task_incomplete'.
 */
function coreui_agent_run_receipt_code(bool $taskIncomplete, string $reason = ''): string {
  if (!$taskIncomplete) return 'answer_saved';
  return $reason !== 'answer_saved' && isset(COREUI_AGENT_RUN_ANSWER_RECEIPTS[$reason]) ? $reason : 'task_incomplete';
}

/**
 * Only a real, owned assistant response to this turn can complete a run. With $taskIncomplete (0.9.23) the
 * binding is also the answer's receipt: how the worker ends the run (COREUI_AGENT_RUN_ANSWER_RECEIPTS), with
 * $reason (0.9.25) naming why an interrupted one stopped.
 */
function coreui_agent_run_bind_response(
  PDO $pdo, int $uid, string $sessionId, string $runId, int $responseId, ?bool $taskIncomplete = null,
  string $reason = ''
): bool {
  if ($uid <= 0 || $responseId <= 0) return false;
  $receipt = $taskIncomplete === null ? [] : [coreui_agent_run_receipt_code($taskIncomplete, $reason)];
  $stmt = $pdo->prepare(
    "UPDATE stu_console_agent_runs r SET r.response_message_id=?," . ($receipt !== [] ? 'r.error_code=?,' : '')
    . "r.updated_at=NOW(3) "
    . "WHERE r.run_id=? AND r.user_id=? AND r.session_id=? AND r.status IN ('running','waiting_tool') "
    . "AND r.response_message_id IS NULL "
    . "AND EXISTS (SELECT 1 FROM stu_chat_messages m WHERE m.id=? AND m.user_id=r.user_id "
    . "AND m.session_id=r.session_id AND m.reply_to_id=r.turn_id "
    . "AND m.channel='console' AND m.deleted_at IS NULL)"
  );
  $stmt->execute(array_merge([$responseId], $receipt, [$runId,$uid,$sessionId,$responseId]));
  return $stmt->rowCount() === 1;
}

/**
 * #374 (0.9.23): binds a saved answer to its run with its receipt. ember_insert calls this inside the answer's
 * own transaction, before its commit: the answer and its binding are saved together or not at all. It runs in
 * its own savepoint. A failure of its statement alone (a lock wait timeout) is rolled back to that savepoint
 * and returns false: the answer is still saved, and the caller binds it as before. A failure that ended the
 * whole transaction (a deadlock) has taken the answer with it, so it is thrown: ember_insert then reports the
 * save as failed, as for any other statement of the save, and never the id of an answer that was not saved.
 */
function coreui_agent_run_answer_receipt(
  PDO $pdo, int $uid, string $sessionId, string $runId, int $responseId, bool $taskIncomplete, string $reason = ''
): bool {
  $savepoint = $pdo->inTransaction();
  try {
    if ($savepoint) $pdo->exec('SAVEPOINT coreui_answer_receipt');
    $bound = coreui_agent_run_bind_response($pdo, $uid, $sessionId, $runId, $responseId, $taskIncomplete, $reason);
    if ($savepoint) $pdo->exec('RELEASE SAVEPOINT coreui_answer_receipt');
    return $bound;
  } catch (Throwable $e) {
    if ($savepoint) {
      try {
        $pdo->exec('ROLLBACK TO SAVEPOINT coreui_answer_receipt');
        $pdo->exec('RELEASE SAVEPOINT coreui_answer_receipt');
      } catch (Throwable $gone) {
        throw $e; // the savepoint is gone with the whole transaction, the answer with it
      }
    }
    error_log('[CoreAI] answer receipt: ' . get_class($e));
    return false;
  }
}

/**
 * #374 (0.9.23): the worker ends its run after saving the answer. When its compare-and-swap loses because the
 * run was meanwhile ended from this very answer's receipt (a settlement that took the worker for lost), the
 * run has its end and the answer is not an error. Returns false only for a run that did not end with it.
 */
function coreui_agent_run_finish_answer(
  PDO $pdo, int $uid, string $sessionId, string $runId, int $responseId, bool $taskIncomplete, string $reason = ''
): bool {
  if (coreui_agent_run_transition($pdo, $uid, $sessionId, $runId, 'running',
      $taskIncomplete ? 'interrupted' : 'completed',
      $taskIncomplete ? coreui_agent_run_receipt_code(true, $reason) : null)) return true;
  $run = coreui_agent_run_get($pdo, $uid, $sessionId, $runId);
  return is_array($run) && $responseId > 0 && (int)($run['response_message_id'] ?? 0) === $responseId
    && in_array((string)$run['status'], ['completed','interrupted','failed','cancelled'], true);
}

/**
 * #374 (0.9.23): ends the runs of this session whose worker died after saving the answer (its receipt is on
 * the run, coreui_agent_run_answer_receipt) and before ending the run. The same transition the worker would
 * have made (with the same checks of asynchronous jobs and the journal). Its end time is its last sign of life
 * (in the stream that is the moment the answer was saved), not the moment the loss was noticed. Only a run
 * without a sign of life for $staleSeconds (the reaper's limits). With $staleSeconds 0 only the base run of
 * $turnId, for a reconnect that holds
 * that turn's lock: its stream worker is gone, and a worker still alive elsewhere has already fixed this end in
 * the receipt, so ending the run now changes nothing it would do (coreui_agent_run_finish_answer accepts it).
 * Returns the number of runs ended; never throws.
 */
function coreui_agent_run_settle_answers(
  PDO $pdo, int $uid, string $sessionId, int $staleSeconds, int $turnId = 0
): int {
  if ($uid <= 0 || ($staleSeconds <= 0 && $turnId <= 0)) return 0;
  $markers = array_keys(COREUI_AGENT_RUN_ANSWER_RECEIPTS);
  $sql = 'SELECT run_id,error_code,updated_at AS saved_at '
    . "FROM stu_console_agent_runs WHERE user_id=? AND session_id=? AND status='running' "
    . 'AND response_message_id IS NOT NULL AND error_code IN (' . implode(',', array_fill(0, count($markers), '?')) . ') ';
  $args = array_merge([$uid,$sessionId], $markers);
  if ($staleSeconds > 0) {
    $sql .= 'AND updated_at < DATE_SUB(NOW(3), INTERVAL CASE WHEN cancel_requested_at IS NOT NULL THEN ? ELSE ? END SECOND) ';
    array_push($args, min($staleSeconds, COREUI_AGENT_RUN_CANCEL_STALE_SECONDS), $staleSeconds);
  }
  if ($turnId > 0) { $sql .= "AND turn_id=? AND run_key='base' "; $args[] = $turnId; }
  try {
    $q = $pdo->prepare($sql . 'ORDER BY updated_at ASC LIMIT 10');
    $q->execute($args);
    $receipts = $q->fetchAll(PDO::FETCH_ASSOC) ?: [];
  } catch (Throwable $e) {
    // Never in the reaper's way: without this settlement it ends the runs as lost, their answers still bound.
    error_log('[CoreAI] answer receipt lookup: ' . get_class($e));
    return 0;
  }
  $settled = 0;
  foreach ($receipts as $row) {
    [$to, $code] = COREUI_AGENT_RUN_ANSWER_RECEIPTS[(string)$row['error_code']];
    try {
      if (!coreui_agent_run_transition($pdo, $uid, $sessionId, (string)$row['run_id'], 'running', $to, $code)) continue;
      $end = $pdo->prepare('UPDATE stu_console_agent_runs SET finished_at=? WHERE run_id=? AND user_id=? AND session_id=? '
        . "AND status IN ('completed','interrupted','failed','cancelled') AND response_message_id IS NOT NULL AND finished_at>=?");
      $end->execute([(string)$row['saved_at'], (string)$row['run_id'], $uid, $sessionId, (string)$row['saved_at']]);
      $settled++;
    } catch (Throwable $e) {
      // The run stays running; the reaper then ends it as lost, with its answer still bound.
      error_log('[CoreAI] answer receipt settlement: ' . get_class($e));
    }
  }
  return $settled;
}

/** Lightweight run state for already authorized chat history responses. */
function coreui_agent_run_map_for_responses(
  PDO $pdo, int $uid, string $sessionId, array $responseIds
): array {
  $ids = array_values(array_unique(array_filter(array_map('intval', $responseIds),
    static fn(int $id): bool => $id > 0)));
  if ($uid <= 0 || $sessionId === '' || $ids === [] || count($ids) > 100) return [];
  $placeholders = implode(',', array_fill(0, count($ids), '?'));
  $stmt = $pdo->prepare(
    'SELECT run_id,run_key,response_message_id,status,cancel_requested_at,error_code,created_at,started_at,finished_at, '
    . 'TIMESTAMPDIFF(MICROSECOND,started_at,finished_at) AS duration_us '
    . 'FROM stu_console_agent_runs WHERE user_id=? AND session_id=? '
    . 'AND response_message_id IN (' . $placeholders . ')'
  );
  $stmt->execute(array_merge([$uid,$sessionId], $ids));
  $map = [];
  foreach (($stmt->fetchAll(PDO::FETCH_ASSOC) ?: []) as $row) {
    $messageId = (int)($row['response_message_id'] ?? 0);
    if ($messageId <= 0) continue;
    $map[$messageId] = [
      'id'=>(string)$row['run_id'],
      'key'=>(string)$row['run_key'],
      'status'=>(string)$row['status'],
      'cancel_requested'=>!empty($row['cancel_requested_at']),
      'error_code'=>$row['error_code'] !== null ? (string)$row['error_code'] : null,
      'started_at'=>$row['started_at'],
      'finished_at'=>$row['finished_at'],
      // Millisecond-precision completed run time; null means not measured.
      'duration_ms'=>isset($row['duration_us']) && is_numeric($row['duration_us'])
        ? max(0, min(100000000, (int)round((float)$row['duration_us'] / 1000)))
        : null,
    ];
  }
  // A history reply may show a saved partial answer. Surface the
  // persisted task status and checkpoint without issuing any model request.
  if ($map !== [] && coreui_task_journal_schema_ready($pdo)) {
    try {
      $runIds=array_values(array_unique(array_column($map,'id')));
      $ph=implode(',',array_fill(0,count($runIds),'?'));
      $q=$pdo->prepare('SELECT run_id,status,phase,checkpoint_version,last_step,'
        . 'last_verified_step,last_error_code FROM stu_console_task_journal '
        . 'WHERE user_id=? AND session_id=? AND run_id IN (' . $ph . ')');
      $q->execute(array_merge([$uid,$sessionId],$runIds));
      $tasks=[];
      foreach (($q->fetchAll(PDO::FETCH_ASSOC) ?: []) as $task) {
        $tasks[(string)$task['run_id']]=[
          'status'=>(string)$task['status'],'phase'=>(string)$task['phase'],
          'checkpoint_version'=>(int)$task['checkpoint_version'],
          'last_step'=>(int)$task['last_step'],
          'last_verified_step'=>(int)$task['last_verified_step'],
          'error_code'=>$task['last_error_code']!==null
            ? (string)$task['last_error_code'] : null];
      }
      foreach ($map as &$response) {
        $id=(string)$response['id'];
        if (isset($tasks[$id])) $response['task']=$tasks[$id];
      }
      unset($response);
    } catch (Throwable $e) {
      error_log('[CoreAI] task history projection: '.get_class($e));
    }
  }
  return $map;
}

/**
 * Cancellation is cooperative: queued runs stop immediately; an active
 * provider request receives a cancellation flag, not a false "stopped" claim.
 */
function coreui_agent_run_request_cancel(
  PDO $pdo, int $uid, string $sessionId, string $runId
): array {
  $run = coreui_agent_run_get($pdo,$uid,$sessionId,$runId);
  if ($run === null) throw new RuntimeException('agent_run_not_found');
  $queued = $pdo->prepare(
    "UPDATE stu_console_agent_runs SET status='cancelled',
      cancel_requested_at=NOW(3),finished_at=NOW(3),updated_at=NOW(3)
      WHERE run_id=? AND user_id=? AND session_id=? AND status='queued'"
  );
  $queued->execute([$runId,$uid,$sessionId]);
  if ($queued->rowCount() === 1) {
    if (coreui_task_journal_schema_ready($pdo))
      coreui_task_journal_sync($pdo,$uid,$sessionId,$runId,'cancelled');
    return ['status'=>'cancelled','cancel_requested'=>true,'error_code'=>null,'answered'=>false];
  }

  $active = $pdo->prepare(
    "UPDATE stu_console_agent_runs SET cancel_requested_at=COALESCE(cancel_requested_at,NOW(3)),
      updated_at=NOW(3)
      WHERE run_id=? AND user_id=? AND session_id=? AND status IN ('running','waiting_tool')"
  );
  $active->execute([$runId,$uid,$sessionId]);
  if (coreui_task_jobs_ready($pdo)) coreui_task_jobs_cancel($pdo,$uid,$sessionId,$runId);
  $run = coreui_agent_run_get($pdo,$uid,$sessionId,$runId);
  if ($run === null) throw new RuntimeException('agent_run_not_found');
  // #374 (0.9.26): an ended run says why and whether it saved an answer (the page shows it as the history does).
  return [
    'status'=>(string)$run['status'],
    'cancel_requested'=>!empty($run['cancel_requested_at']),
    'error_code'=>$run['error_code'] !== null ? (string)$run['error_code'] : null,
    'answered'=>!empty($run['response_message_id']),
  ];
}

function coreui_agent_run_cancel_requested(
  PDO $pdo, int $uid, string $sessionId, string $runId
): bool {
  $run = coreui_agent_run_get($pdo,$uid,$sessionId,$runId);
  return $run !== null
    && (!empty($run['cancel_requested_at']) || (string)$run['status']==='cancelled');
}

/** Bind the browser job to exactly the owned run, never to another session. */
function coreui_agent_run_attach_browse(
  PDO $pdo, int $uid, string $sessionId, string $runId, int $browseJobId
): bool {
  if ($browseJobId <= 0) return false;
  $st = $pdo->prepare(
    "UPDATE stu_console_agent_runs r SET r.browse_job_id=?,r.updated_at=NOW(3)
     WHERE r.run_id=? AND r.user_id=? AND r.session_id=? AND r.status='running'
       AND EXISTS (
         SELECT 1 FROM stu_ember_browse_jobs j
         WHERE j.id=? AND j.channel='console' AND j.recipient_uid=r.user_id
           AND j.session_id=r.session_id AND j.trigger_message_id=r.turn_id
       )"
  );
  $st->execute([$browseJobId,$runId,$uid,$sessionId,$browseJobId]);
  if ($st->rowCount() === 1) return true;
  // #374 (0.9.38): a slow worker whose hand-off the reaper already finished (coreui_agent_run_settle_handoffs) finds
  // its run waiting for exactly this browser task; that is the end it would have made.
  $run = coreui_agent_run_get($pdo,$uid,$sessionId,$runId);
  return is_array($run) && (string)$run['status'] === 'waiting_tool' && (int)($run['browse_job_id'] ?? 0) === $browseJobId;
}

/**
 * #374 (0.9.38): the hand-offs of this session's runs whose worker died after it handed a step to an asynchronous
 * job and before it ended its own part. The job and the claim of its step are written in one transaction
 * (coreui_task_jobs_bind), so a bound job whose claim is still open was handed over for certain.
 * - A browser task runs on its own and only needs its run to wait for it: the run waits as its worker would have
 *   (browse_job_id, waiting_tool), so the browser worker keeps it, its report becomes the run's answer and the
 *   continuation after it works as before. Nothing is queued or run again.
 * - A Deep Research run whose plan was never saved was never shown and cannot be started or changed by the person:
 *   it is withdrawn (not started, or stopped while it runs), and the run then ends as lost.
 * Only runs without a sign of life for $staleSeconds, without an answer of their own and without a cancel request.
 * Returns the number of runs that now wait for their browser task; never throws.
 */
function coreui_agent_run_settle_handoffs(PDO $pdo, int $uid, string $sessionId, int $staleSeconds): int {
  if ($uid <= 0 || $staleSeconds <= 0 || !coreui_task_jobs_ready($pdo)) return 0;
  try {
    $q = $pdo->prepare('SELECT r.run_id,r.turn_id,b.job_kind,b.job_id FROM stu_console_agent_runs r '
      . 'JOIN stu_console_task_jobs b ON b.run_id=r.run_id AND b.user_id=r.user_id AND b.session_id=r.session_id '
      . 'JOIN stu_console_task_actions a ON a.run_id=b.run_id AND a.user_id=b.user_id AND a.session_id=b.session_id '
      . "AND a.step_no=b.step_no AND a.tool_name=b.job_kind AND a.state='claimed' "
      . "WHERE r.user_id=? AND r.session_id=? AND r.status='running' AND r.response_message_id IS NULL "
      . 'AND r.cancel_requested_at IS NULL AND r.updated_at < DATE_SUB(NOW(3), INTERVAL ? SECOND) '
      . 'ORDER BY r.updated_at ASC,b.step_no ASC LIMIT 20');
    $q->execute([$uid, $sessionId, max(15, $staleSeconds)]);
    $runs = [];
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
      $runs[(string)$row['run_id']]['turn'] = (int)$row['turn_id'];
      $runs[(string)$row['run_id']][(string)$row['job_kind']][] = (int)$row['job_id'];
    }
  } catch (Throwable $e) {
    // Never in the reaper's way: without this settlement it ends the runs as lost.
    error_log('[CoreAI] task hand-off lookup: ' . get_class($e));
    return 0;
  }
  $handed = 0;
  foreach ($runs as $runId => $run) {
    try {
      if (!empty($run['research'])) {
        $stop = $pdo->prepare("UPDATE stu_deep_research_runs SET cancel_requested=1,"
          . "finished_at=CASE WHEN status IN ('planned','editing','queued') THEN NOW() ELSE finished_at END,"
          . "status=CASE WHEN status IN ('planned','editing','queued') THEN 'cancelled' ELSE status END "
          . "WHERE id=? AND user_id=? AND session_id=? AND status IN ('planned','editing','queued','running','writing')");
        foreach ($run['research'] as $jobId) $stop->execute([$jobId, $uid, $sessionId]);
        continue;
      }
      $jobId = max($run['browse'] ?? [0]);
      if ($jobId <= 0 || !coreui_agent_run_attach_browse($pdo, $uid, $sessionId, (string)$runId, $jobId)) continue;
      if (coreui_agent_run_transition($pdo, $uid, $sessionId, (string)$runId, 'running', 'waiting_tool')) $handed++;
    } catch (Throwable $e) {
      // The run stays running; the reaper then ends it as lost, and its job follows the run.
      error_log('[CoreAI] task hand-off settlement: ' . get_class($e));
    }
  }
  return $handed;
}

/**
 * Reconcile browser completion with persisted replies. Never re-run a model
 * or tool merely because a stream/browser worker disconnected.
 */
function coreui_agent_run_reconcile_waiting_tool(
  PDO $pdo, int $uid, string $sessionId, string $runId
): ?array {
  $run = coreui_agent_run_get($pdo,$uid,$sessionId,$runId);
  if ($run === null || (string)$run['status'] !== 'waiting_tool') return $run;
  if (coreui_task_jobs_has_binding($pdo,$uid,$sessionId,$runId)) {
    coreui_task_jobs_reconcile_run($pdo,$uid,$sessionId,$runId);
    return coreui_agent_run_get($pdo,$uid,$sessionId,$runId);
  }
  $jobId = (int)($run['browse_job_id'] ?? 0);
  if ($jobId <= 0) return $run;
  $job = $pdo->prepare(
    "SELECT status,finished_at FROM stu_ember_browse_jobs
     WHERE id=? AND channel='console' AND recipient_uid=?
       AND session_id=? AND trigger_message_id=? LIMIT 1"
  );
  $job->execute([$jobId,$uid,$sessionId,(int)$run['turn_id']]);
  $jobRow = $job->fetch(PDO::FETCH_ASSOC);
  if (!is_array($jobRow)) return $run;
  $jobStatus = (string)$jobRow['status'];
  if (!in_array($jobStatus,['done','error'],true)) return $run;

  if ($jobStatus === 'error') {
    coreui_agent_run_transition($pdo,$uid,$sessionId,$runId,'waiting_tool','failed','browse_failed');
    return coreui_agent_run_get($pdo,$uid,$sessionId,$runId);
  }

  $responseId = 0;
  $key = (string)$run['run_key'];
  if ($key !== 'base' && preg_match('/^[a-f0-9]{32}$/D',$key)) {
    $reply = $pdo->prepare(
      "SELECT response_message_id FROM stu_console_generation_requests
       WHERE id=? AND user_id=? AND session_id=? AND trigger_message_id=?
         AND status='done' LIMIT 1"
    );
    $reply->execute([$key,$uid,$sessionId,(int)$run['turn_id']]);
    $responseId = (int)($reply->fetchColumn() ?: 0);
  } else {
    $reply = $pdo->prepare(
      "SELECT id FROM stu_chat_messages WHERE channel='console' AND user_id=?
       AND session_id=? AND reply_to_id=? AND deleted_at IS NULL
       AND character_id=? AND created_at>=?
       ORDER BY id ASC LIMIT 1"
    );
    $reply->execute([$uid,$sessionId,(int)$run['turn_id'],
      function_exists('ember_character_id') ? ember_character_id() : 'ember',
      (string)$run['created_at']]);
    $responseId = (int)($reply->fetchColumn() ?: 0);
  }
  if ($responseId > 0 && coreui_agent_run_bind_response($pdo,$uid,$sessionId,$runId,$responseId)) {
    // A completed, saved answer wins a race against a late cancel request.
    coreui_agent_run_transition($pdo,$uid,$sessionId,$runId,'waiting_tool','completed');
  } elseif (!empty($run['cancel_requested_at'])) {
    coreui_agent_run_transition($pdo,$uid,$sessionId,$runId,'waiting_tool','cancelled');
  } elseif ($responseId <= 0 && !empty($jobRow['finished_at'])
      && strtotime((string)$jobRow['finished_at']) < time() - 60) {
    coreui_agent_run_transition($pdo,$uid,$sessionId,$runId,
      'waiting_tool','interrupted','browse_result_missing');
  }
  return coreui_agent_run_get($pdo,$uid,$sessionId,$runId);
}

function coreui_agent_run_reconcile_session(PDO $pdo, int $uid, string $sessionId): void {
  $stmt = $pdo->prepare(
    "SELECT run_id FROM stu_console_agent_runs
     WHERE user_id=? AND session_id=? AND status='waiting_tool'
     ORDER BY created_at ASC LIMIT 10"
  );
  $stmt->execute([$uid,$sessionId]);
  foreach (($stmt->fetchAll(PDO::FETCH_COLUMN) ?: []) as $runId) {
    coreui_agent_run_reconcile_waiting_tool($pdo,$uid,$sessionId,(string)$runId);
  }
}
