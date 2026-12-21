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
  return $ended + $never->rowCount();
}

/**
 * 0.6.19: chats in which Mara is working right now, for the spinner in the chat
 * list ([session_id => true]). Only runs with a recent sign of life count, with
 * the same limits as the reaper, so a lost worker never shows a spinner for long;
 * a run waiting for a tool (browser job) counts for up to 30 minutes.
 */
function coreui_agent_run_working_sessions(PDO $pdo, int $uid): array {
  if ($uid <= 0 || !coreui_agent_run_schema_ready($pdo)) return [];
  $st = $pdo->prepare(
    "SELECT DISTINCT session_id FROM stu_console_agent_runs WHERE user_id=? AND ("
    . "(status='running' AND updated_at >= DATE_SUB(NOW(3), INTERVAL ? SECOND)) OR "
    . "(status='queued' AND updated_at >= DATE_SUB(NOW(3), INTERVAL ? SECOND)) OR "
    . "(status='waiting_tool' AND updated_at >= DATE_SUB(NOW(3), INTERVAL 1800 SECOND)))"
  );
  $st->execute([$uid, COREUI_AGENT_RUN_STALE_SECONDS, COREUI_AGENT_RUN_QUEUED_STALE_SECONDS]);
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
      AND updated_at >= DATE_SUB(NOW(), INTERVAL 45 MINUTE)
    ORDER BY updated_at DESC, created_at DESC LIMIT 1");
  $stmt->execute([$uid,$sessionId]);
  $row = $stmt->fetch(PDO::FETCH_ASSOC);
  if (!is_array($row) && coreui_task_journal_schema_ready($pdo)) {
    // Reopening an ordinary or project chat can restore a crashed turn
    // without making a NEW user message. Only a truly VERIFIED checkpoint
    // is offered, and only once per checkpoint version. The stream must
    // atomically claim it before issuing a paid model request.
    $resume=$pdo->prepare("SELECT run_id,turn_id,run_key,status,cancel_requested_at "
      . "FROM stu_console_agent_runs WHERE user_id=? AND session_id=? "
      . "AND status='interrupted' AND response_message_id IS NULL "
      . "AND cancel_requested_at IS NULL AND run_key='base' "
      . "ORDER BY updated_at DESC LIMIT 3");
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
  }
  if (!is_array($row)) return null;
  $browseJobId = $row['status'] === 'waiting_tool' ? (int)($row['browse_job_id'] ?? 0) : 0;
  return [
    'id'=>(string)$row['run_id'],
    'turn_id'=>(int)$row['turn_id'],
    'run_key'=>(string)$row['run_key'],
    'status'=>(string)$row['status'],
    'cancel_requested'=>!empty($row['cancel_requested_at']),
    'browse_job_id'=>$browseJobId,
    'browse_show_live'=>$browseJobId > 0 && coreui_agent_run_live_browser_selected($pdo,$uid,$sessionId,(int)$row['turn_id']),
  ];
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
  if ($to==='completed' && $asyncTracked && $asyncReady) {
    try {
      $next=coreui_task_jobs_atomic($pdo,static function()use($pdo,$uid,$sessionId,$runId):?array {
        $parent=coreui_task_jobs_parent($pdo,$uid,$sessionId,$runId,true);
        if ($parent===null || !in_array($parent['status'],['running','waiting_tool'],true))
          return coreui_task_jobs_has_binding($pdo,$uid,$sessionId,$runId)
            ?['status'=>'interrupted','reason'=>'async_source_missing']:null;
        $outcomes=coreui_task_jobs_collect($pdo,$uid,$sessionId,$runId,$parent);
        if ($outcomes!==[] && !empty($parent['cancel_requested_at'])) return ['status'=>'cancelled','reason'=>'async_cancelled'];
        return coreui_task_jobs_status($pdo,$uid,$sessionId,$runId,$outcomes);
      });
      if ($next!==null) { $to=$next['status']; $errorCode=$next['reason']; }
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

/** Only a real, owned assistant response to this turn can complete a run. */
function coreui_agent_run_bind_response(
  PDO $pdo, int $uid, string $sessionId, string $runId, int $responseId
): bool {
  if ($uid <= 0 || $responseId <= 0) return false;
  $stmt = $pdo->prepare(
    "UPDATE stu_console_agent_runs r SET r.response_message_id=?,r.updated_at=NOW(3) "
    . "WHERE r.run_id=? AND r.user_id=? AND r.session_id=? AND r.status IN ('running','waiting_tool') "
    . "AND r.response_message_id IS NULL "
    . "AND EXISTS (SELECT 1 FROM stu_chat_messages m WHERE m.id=? AND m.user_id=r.user_id "
    . "AND m.session_id=r.session_id AND m.reply_to_id=r.turn_id "
    . "AND m.channel='console' AND m.deleted_at IS NULL)"
  );
  $stmt->execute([$responseId,$runId,$uid,$sessionId,$responseId]);
  return $stmt->rowCount() === 1;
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
    return ['status'=>'cancelled','cancel_requested'=>true];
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
  return [
    'status'=>(string)$run['status'],
    'cancel_requested'=>!empty($run['cancel_requested_at']),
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
  return $st->rowCount() === 1;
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
