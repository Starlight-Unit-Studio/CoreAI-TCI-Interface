<?php
declare(strict_types=1);
// CoreAI 0.8.56: an input of the person for Mara's paused browser (login card, verification,
// takeover). Only the account whose chat the job belongs to, only while Playwright is allowed for
// it, only while the worker waits for exactly this pause. Values are sealed for the worker's key
// of the pause before they are stored; nothing of the request is ever logged.
// 0.8.57: "Angemeldet bleiben" (never for a guest) and a confirmation before the person's own
// CoreAI password goes to another site.

define('STU_CHAT_LIB', 1);
require __DIR__ . '/chat.php';
require_once __DIR__ . '/browse_handoff.php';
require_once __DIR__ . '/browse_sessions.php';

$pdo = stu_pdo();
$uid = (int)stu_require_user_id();
stu_enforce_maintenance($pdo, $uid);
if (strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'POST') {
  stu_json(['ok'=>false, 'error'=>'method_not_allowed'], 405);
}
stu_require_csrf();
header('Cache-Control: no-store');
$body = stu_read_json_body();
if (session_status() === PHP_SESSION_ACTIVE) @session_write_close();

$sessionId = coreui_console_session_normalize_id($body['session_id'] ?? '');
$jobId = (int)($body['job_id'] ?? 0);
$seq = (int)($body['seq'] ?? 0);
if ($sessionId === '' || $jobId <= 0 || $seq <= 0) stu_json(['ok'=>false, 'error'=>'invalid_job_scope'], 400);

try {
  if (!coreui_browse_handoff_ready($pdo)) stu_json(['ok'=>false, 'error'=>'browse_handoff_migration_required'], 503);
  if (!coreui_browse_handoff_crypto_ready()) stu_json(['ok'=>false, 'error'=>'browse_handoff_unavailable'], 503);
  try {
    coreui_console_session_require($pdo, $uid, $sessionId, true);
  } catch (Throwable $e) {
    stu_json(['ok'=>false, 'error'=>'session_not_found'], 404);
  }
  if (!coreui_browse_handoff_permitted($pdo, $uid)) stu_json(['ok'=>false, 'error'=>'browse_not_allowed'], 403);
  $job = coreui_browse_handoff_job($pdo, $uid, $jobId, $sessionId);
  if ($job === null) stu_json(['ok'=>false, 'error'=>'browse_job_not_found'], 404);
  $event = coreui_browse_handoff_event($body);
  if ($event === null) stu_json(['ok'=>false, 'error'=>'invalid_input'], 400);
  if ((int)$job['wait_seq'] !== $seq || empty($job['wait_open']) || (string)$job['wait_key'] === ''
      || !coreui_browse_handoff_accepts((string)$job['wait_kind'], (string)$event['kind'])) {
    stu_json(['ok'=>false, 'error'=>'browse_not_waiting'], 409);
  }
  // 0.8.57: only a person who may keep sign-ins (no guest, migration 062) can ask for it.
  if (!empty($event['remember']) && (!coreui_browse_sessions_ready($pdo) || coreui_browse_account_is_guest($pdo, $uid))) {
    stu_json(['ok'=>false, 'error'=>'browse_remember_not_allowed'], 403);
  }
  // 0.8.57: the person's own CoreAI password goes to another site only after they confirmed it.
  if ($event['kind'] === 'login' && ($body['own_password_ok'] ?? false) !== true
      && coreui_browse_handoff_own_password($pdo, $uid, $job, (array)($event['fields'] ?? []))) {
    stu_json(['ok'=>false, 'error'=>'browse_login_own_password'], 409);
  }
  coreui_browse_handoff_store($pdo, $job, $uid, $event);
  stu_json(['ok'=>true], 202);
} catch (Throwable $e) {
  // Only the module's own refusals have a known message. A PDOException is a RuntimeException as
  // well, so it is told apart here and logged like any other error: by its class only, since the
  // message of a database error could quote the statement.
  $known = ($e instanceof RuntimeException && !($e instanceof PDOException)) ? $e->getMessage() : '';
  if ($known === 'browse_input_backlog') stu_json(['ok'=>false, 'error'=>'browse_input_backlog'], 429);
  if (in_array($known, ['browse_handoff_unavailable', 'browse_handoff_key', 'browse_handoff_seal'], true)) {
    stu_json(['ok'=>false, 'error'=>'browse_handoff_unavailable'], 503);
  }
  if (function_exists('stu__log_error')) stu__log_error(['type'=>'browse_input_failed', 'class'=>get_class($e)]);
  stu_json(['ok'=>false, 'error'=>'browse_input_failed'], 500);
}
