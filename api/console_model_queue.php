<?php
declare(strict_types=1);

/**
 * P05: FIFO admission for all Ollama HTTP calls, including non-console calls.
 * A MariaDB named lock remains the actual one-model-at-a-time guarantee.
 * Tickets provide a durable ordering and audit trail, never a second lock lane.
 */
function coreui_model_queue_schema_ready(PDO $pdo): bool {
  try {
    $pdo->query('SELECT queue_id,ticket_id,run_id,status,owner_connection_id FROM stu_console_model_queue LIMIT 0');
    return true;
  } catch (Throwable $e) {
    return false;
  }
}

/**
 * 0.6.39: while one of Mara's images is being made, its request holds $longJobLock next
 * to the model lock (one to four minutes). A call waiting behind it then waits longer
 * instead of giving up after its usual time; the order stays first come, first served.
 */
function coreui_model_queue_long_job_running(PDO $pdo, ?string $longJobLock): bool {
  if ($longJobLock === null || $longJobLock === '') return false;
  try {
    $st = $pdo->prepare('SELECT IS_USED_LOCK(?)');
    $st->execute([$longJobLock]);
    return $st->fetchColumn() !== null;
  } catch (Throwable $e) {
    return false;
  }
}

/** Marks the slot this connection holds as a long job (an image); see above. */
function coreui_model_queue_mark_long(PDO $pdo, string $longJobLock): bool {
  try {
    $st = $pdo->prepare('SELECT GET_LOCK(?,0)');
    $st->execute([$longJobLock]);
    return (int)$st->fetchColumn() === 1;
  } catch (Throwable $e) {
    return false;
  }
}

function coreui_model_queue_unmark_long(PDO $pdo, string $longJobLock): void {
  try {
    $pdo->prepare('SELECT RELEASE_LOCK(?)')->execute([$longJobLock]);
  } catch (Throwable $e) {
    // Closing the connection releases it as well.
  }
}

/**
 * 0.8.34: whether another connection holds the model lock right now, i.e. a Core call of a live
 * worker is running. A worker that died closed its connection, and with it the lock.
 */
function coreui_model_queue_holder_alive(PDO $pdo, string $lockName): bool {
  try {
    $st = $pdo->prepare('SELECT IS_USED_LOCK(?)');
    $st->execute([$lockName]);
    return $st->fetchColumn() !== null;
  } catch (Throwable $e) {
    return false;
  }
}

/**
 * 0.9.24 (#374): the worker of every ticket holds this named lock from before its ticket exists until the
 * ticket is finished, while it waits and while its Core call runs. MariaDB frees it when the worker's
 * connection ends, also for a worker that was killed. The ticket id is random, so the name is unique on the
 * whole database server, whatever the installation's lock namespace (at most 52 characters).
 */
const COREUI_MODEL_QUEUE_TICKET_LOCK = 'coreai_model_ticket:';

function coreui_model_queue_ticket_lock(string $ticketId): string {
  return COREUI_MODEL_QUEUE_TICKET_LOCK . $ticketId;
}

/**
 * 0.9.24 (#374): ends the waiting and running tickets whose worker is gone (interrupted) and returns how many.
 * A waiting or running ticket whose lock is free has no live worker: its worker took the lock before the ticket
 * existed and gives it up only after the ticket's last status. Before, a worker killed during its Core call
 * left its ticket running until a later call found the model free (while another call held it, it stayed so,
 * and the account's deletion counted it as work still running), and a worker killed while it waited at the
 * head of the queue held every call behind it for up to 35 seconds. $uid > 0 limits it to one account.
 * Never throws: a failure only leaves the tickets for the next look.
 */
function coreui_model_queue_settle(PDO $pdo, int $uid = 0): int {
  try {
    $find = $pdo->prepare(
      "SELECT ticket_id,status FROM stu_console_model_queue
       WHERE status IN ('queued','running')" . ($uid > 0 ? ' AND user_id=?' : '') . "
         AND IS_USED_LOCK(CONCAT(?,ticket_id)) IS NULL
       ORDER BY queue_id ASC LIMIT 100"
    );
    $find->execute($uid > 0 ? [$uid, COREUI_MODEL_QUEUE_TICKET_LOCK] : [COREUI_MODEL_QUEUE_TICKET_LOCK]);
    $dead = $find->fetchAll(PDO::FETCH_ASSOC);
    $end = $pdo->prepare(
      "UPDATE stu_console_model_queue SET status='interrupted',finished_at=NOW(3),updated_at=NOW(3)
       WHERE ticket_id=? AND status=?"
    );
    $settled = 0;
    foreach ($dead as $row) {
      // The status in the WHERE: a ticket that was finished in the meantime keeps its own end.
      $end->execute([(string)$row['ticket_id'], (string)$row['status']]);
      $settled += $end->rowCount();
    }
    return $settled;
  } catch (Throwable $e) {
    error_log('[CoreAI] model queue settle: ' . get_class($e));
    return 0;
  }
}

/**
 * Waits for this request's turn on the model. $timeoutSeconds is the wait for a free model.
 * 0.8.34: with $holderWaitSeconds > 0 the call keeps waiting while a live worker holds the model
 * (up to that many seconds more): a generation may hold the Core for many minutes, and a turn
 * behind it ended after 90 seconds with model_queue_timeout although the queue was moving.
 */
function coreui_model_queue_acquire(
  PDO $pdo, string $lockName, int $timeoutSeconds, ?callable $cancelRequested = null, ?string $longJobLock = null,
  int $holderWaitSeconds = 0
): string|false {
  $ticketId = bin2hex(random_bytes(16));
  $context = $GLOBALS['COREUI_WORK_CONTEXT'] ?? [];
  $runId = is_array($context) ? (string)($context['agent_run_id'] ?? '') : '';
  $uid = is_array($context) ? (int)($context['user_id'] ?? 0) : 0;
  if (!preg_match('/^[a-f0-9]{32}$/D', $runId)) $runId = '';
  // 0.9.24 (#374): the ticket's own lock first, so no other worker ever sees this ticket without it.
  $ticketLock = coreui_model_queue_ticket_lock($ticketId);
  $own = $pdo->prepare('SELECT GET_LOCK(?,0)');
  $own->execute([$ticketLock]);
  if ((int)$own->fetchColumn() !== 1) throw new RuntimeException('model_queue_ticket_lock');
  $claimed = false;
  $cancelled = false;
  $deadline = microtime(true) + max(0, min(600, $timeoutSeconds));
  $holderDeadline = $deadline + max(0, min(14400, $holderWaitSeconds));
  // Behind an image a call may wait up to 14 minutes in all (PHP and nginx allow 15).
  $longDeadline = microtime(true) + 840;
  $lastHeartbeat = 0.0;
  $lastCleanup = 0.0;
  try {
    $stmt = $pdo->prepare(
      "INSERT INTO stu_console_model_queue (ticket_id,run_id,user_id,status)
       VALUES (?,?,?,'queued')"
    );
    $stmt->execute([$ticketId, $runId !== '' ? $runId : null, $uid > 0 ? $uid : null]);
    // The first waiting ticket, and whether its worker still holds the ticket's lock.
    $head = $pdo->prepare(
      "SELECT ticket_id,IS_USED_LOCK(CONCAT(?,ticket_id)) IS NOT NULL AS live FROM stu_console_model_queue
       WHERE status='queued' ORDER BY queue_id ASC LIMIT 1"
    );
    do {
      if ($cancelRequested !== null && $cancelRequested()) {
        $cancelled = true;
        throw new RuntimeException('agent_cancelled');
      }
      $now = microtime(true);
      if ($now - $lastHeartbeat >= 2.0) {
        $pdo->prepare(
          "UPDATE stu_console_model_queue SET updated_at=NOW(3)
           WHERE ticket_id=? AND status='queued'"
        )->execute([$ticketId]);
        $lastHeartbeat = $now;
      }
      if ($now - $lastCleanup >= 10.0) {
        // A dead worker's ticket cannot block every subsequent request (0.9.24: by its free ticket lock, at once).
        coreui_model_queue_settle($pdo);
        // Keep the queue bounded; active and waiting tickets are never pruned.
        $pdo->exec(
          "DELETE FROM stu_console_model_queue
           WHERE status IN ('completed','cancelled','timed_out','interrupted')
             AND finished_at < DATE_SUB(NOW(3),INTERVAL 7 DAY)
           LIMIT 100"
        );
        $lastCleanup = $now;
      }
      $head->execute([COREUI_MODEL_QUEUE_TICKET_LOCK]);
      $first = $head->fetch(PDO::FETCH_ASSOC);
      $head->closeCursor();
      $firstId = is_array($first) ? (string)($first['ticket_id'] ?? '') : '';
      if ($firstId !== '' && !hash_equals($ticketId, $firstId) && empty($first['live'])
          && coreui_model_queue_settle($pdo) > 0) {
        continue; // 0.9.24: the worker ahead is gone, so the next ticket in line is asked at once
      }
      if ($firstId !== '' && hash_equals($ticketId, $firstId)) {
        $lock = $pdo->prepare('SELECT GET_LOCK(?,1)');
        $lock->execute([$lockName]);
        if ((int)$lock->fetchColumn() === 1) {
          try {
            // A cancellation might have arrived during GET_LOCK's wait.
            if ($cancelRequested !== null && $cancelRequested()) {
              $cancelled = true;
              throw new RuntimeException('agent_cancelled');
            }
            $claim = $pdo->prepare(
              "UPDATE stu_console_model_queue
               SET status='running',owner_connection_id=CONNECTION_ID(),
                   started_at=NOW(3),updated_at=NOW(3)
               WHERE ticket_id=? AND status='queued'"
            );
            $claim->execute([$ticketId]);
            if ($claim->rowCount() === 1) {
              $claimed = true;
              // 0.9.24: the ticket of a worker that died during its Core call ends now, not at a later call's look.
              coreui_model_queue_settle($pdo);
              return $ticketId;
            }
          } finally {
            if (!$claimed) {
              $unlock = $pdo->prepare('SELECT RELEASE_LOCK(?)');
              $unlock->execute([$lockName]);
            }
          }
        }
      }
      if (function_exists('sse_send')
          && (!isset($GLOBALS['COREUI_QUEUE_SSE_AT'])
              || $now - (float)$GLOBALS['COREUI_QUEUE_SSE_AT'] >= 10)) {
        // A real SSE event keeps the browser watchdog alive while queued.
        sse_send('heartbeat', ['ok'=>true,'stage'=>'model_queue']);
        $GLOBALS['COREUI_QUEUE_SSE_AT'] = $now;
      }
      usleep(250000);
      if (microtime(true) >= $deadline && $deadline < $longDeadline
          && coreui_model_queue_long_job_running($pdo, $longJobLock)) {
        $deadline = min($longDeadline, microtime(true) + 20);
      }
      if (microtime(true) >= $deadline && $deadline < $holderDeadline
          && coreui_model_queue_holder_alive($pdo, $lockName)) {
        $deadline = min($holderDeadline, microtime(true) + 20);
      }
    } while (microtime(true) < $deadline);
    return false;
  } finally {
    if (!$claimed) {
      try {
        $status = $cancelled ? 'cancelled' : 'timed_out';
        $stmt = $pdo->prepare(
          "UPDATE stu_console_model_queue SET status=?,finished_at=NOW(3),updated_at=NOW(3)
           WHERE ticket_id=? AND status='queued'"
        );
        $stmt->execute([$status,$ticketId]);
      } finally {
        // 0.9.24: the ticket's lock goes after its last status; a claimed ticket keeps it until its release.
        $pdo->prepare('SELECT RELEASE_LOCK(?)')->execute([$ticketLock]);
      }
    }
  }
}

function coreui_model_queue_release(PDO $pdo, string $lockName, string $ticketId): void {
  try {
    if (preg_match('/^[a-f0-9]{32}$/D', $ticketId)) {
      $stmt = $pdo->prepare(
        "UPDATE stu_console_model_queue
         SET status='completed',finished_at=NOW(3),updated_at=NOW(3)
         WHERE ticket_id=? AND status='running' AND owner_connection_id=CONNECTION_ID()"
      );
      $stmt->execute([$ticketId]);
    }
  } finally {
    try {
      // Always release the connection-bound lock even if bookkeeping fails.
      $stmt = $pdo->prepare('SELECT RELEASE_LOCK(?)');
      $stmt->execute([$lockName]);
    } finally {
      // 0.9.24 (#374): the ticket's own lock last, after its last status.
      if (preg_match('/^[a-f0-9]{32}$/D', $ticketId)) {
        $pdo->prepare('SELECT RELEASE_LOCK(?)')->execute([coreui_model_queue_ticket_lock($ticketId)]);
      }
    }
  }
}
