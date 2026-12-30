<?php
declare(strict_types=1);
// CoreAI 0.8.94: the person's say on what Mara's browser changes on a website (api/browse_write.php).
//   POST {session_id, job_id, seq, write_id, decision: allow|deny|confirm|stop}
//        a request the card shows right now: allow or deny a site, confirm or deny an action,
//        or stop writing for the job (also ends the site permission).
//   POST {session_id, job_id, decision: "stop"} without write_id: end writing at any time.
//   GET  ?session_id=&job_id=  the job's write log for its person (no values).
// Only the account whose chat the job belongs to; allowing and confirming only while Playwright is allowed for it
// (0.9.69: and in a TCI's chat while its rights allow acting in the browser). Nothing of a request is ever logged.

define('STU_CHAT_LIB', 1);
require __DIR__ . '/chat.php';
require_once __DIR__ . '/browse_handoff.php';
require_once __DIR__ . '/browse_write.php';

$pdo = stu_pdo();
$uid = (int)stu_require_user_id();
stu_enforce_maintenance($pdo, $uid);
header('Cache-Control: no-store');
$method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
if ($method !== 'POST' && $method !== 'GET') stu_json(['ok'=>false, 'error'=>'method_not_allowed'], 405);
if ($method === 'POST') stu_require_csrf();
$body = $method === 'POST' ? stu_read_json_body() : $_GET;
if (session_status() === PHP_SESSION_ACTIVE) @session_write_close();

$sessionId = coreui_console_session_normalize_id($body['session_id'] ?? '');
$jobId = (int)($body['job_id'] ?? 0);
if ($sessionId === '' || $jobId <= 0) stu_json(['ok'=>false, 'error'=>'invalid_job_scope'], 400);

try {
  if (!coreui_browse_write_ready($pdo) || !coreui_browse_handoff_ready($pdo)) {
    stu_json(['ok'=>false, 'error'=>'browse_write_migration_required'], 503);
  }
  try {
    coreui_console_session_require($pdo, $uid, $sessionId, $method === 'POST');
  } catch (Throwable $e) {
    stu_json(['ok'=>false, 'error'=>'session_not_found'], 404);
  }

  if ($method === 'GET') {
    // The log stays readable after the job ended; only the person's own rows.
    $owner = $pdo->prepare("SELECT id FROM stu_ember_browse_jobs WHERE id=? AND channel='console' AND recipient_uid=? AND session_id=? LIMIT 1");
    $owner->execute([$jobId, $uid, $sessionId]);
    if ((int)$owner->fetchColumn() !== $jobId) stu_json(['ok'=>false, 'error'=>'browse_job_not_found'], 404);
    stu_json(['ok'=>true, 'entries'=>coreui_browse_write_entries($pdo, $uid, $jobId)]);
  }

  $decision = (string)($body['decision'] ?? '');
  $writeId = (int)($body['write_id'] ?? 0);
  // 0.9.69: refusing and stopping always go through; allowing and confirming need the browser for the account and,
  // in the chat of the person's TCI (bound by the session above), its rights (api/personal_tci_rights.php).
  $grants = $decision === 'allow' || $decision === 'confirm';
  if ($grants && !coreui_browse_handoff_permitted($pdo, $uid)) stu_json(['ok'=>false, 'error'=>'browse_not_allowed'], 403);
  if ($grants && (!coreui_tci_tool_allowed('browse', $pdo) || !coreui_tci_tool_allowed('browse_write', $pdo))) {
    stu_json(['ok'=>false, 'error'=>'tci_right_denied'], 403);
  }
  $job = coreui_browse_write_job($pdo, $uid, $jobId, $sessionId);
  if ($job === null) stu_json(['ok'=>false, 'error'=>'browse_job_not_found'], 404);
  if ($decision === 'stop' && $writeId <= 0) {
    stu_json(['ok'=>true] + coreui_browse_write_stop($pdo, $job, $uid));
  }
  if (!in_array($decision, ['allow', 'deny', 'confirm', 'stop'], true) || $writeId <= 0) {
    stu_json(['ok'=>false, 'error'=>'invalid_decision'], 400);
  }
  if ((int)($body['seq'] ?? 0) !== (int)$job['wait_seq']) stu_json(['ok'=>false, 'error'=>'browse_write_not_waiting'], 409);
  if ($decision === 'confirm' && !coreui_browse_handoff_crypto_ready()) stu_json(['ok'=>false, 'error'=>'browse_handoff_unavailable'], 503);
  stu_json(['ok'=>true] + coreui_browse_write_decide($pdo, $job, $uid, $writeId, $decision));
} catch (Throwable $e) {
  // Only the module's own refusals have a known message. A PDOException is a RuntimeException as
  // well, so it is told apart here and logged by its class only.
  $known = ($e instanceof RuntimeException && !($e instanceof PDOException)) ? $e->getMessage() : '';
  $status = [
    'browse_write_not_waiting' => 409, 'browse_write_expired' => 409, 'browse_write_site_gone' => 409,
    'browse_write_not_found' => 404, 'browse_write_not_allowed' => 403, 'browse_write_invalid_decision' => 400,
  ];
  if (isset($status[$known])) stu_json(['ok'=>false, 'error'=>$known], $status[$known]);
  if (in_array($known, ['browse_handoff_unavailable', 'browse_handoff_key', 'browse_handoff_seal'], true)) {
    stu_json(['ok'=>false, 'error'=>'browse_handoff_unavailable'], 503);
  }
  if (function_exists('stu__log_error')) stu__log_error(['type'=>'browse_write_failed', 'class'=>get_class($e)]);
  stu_json(['ok'=>false, 'error'=>'browse_write_failed'], 500);
}
