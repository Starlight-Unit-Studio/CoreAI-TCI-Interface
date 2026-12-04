<?php
declare(strict_types=1);
// CoreAI 0.8.57: the person's password manager on Mara's sign-in card.
//   list: the entries of the person's managers that belong to the site of this pause (title and
//         the start of the user name; never a password).
//   fill: the person approved one entry; the server reads it from the manager and hands user name
//         and password sealed for the browser's key of this pause to the browser (login card only).
//   code: the current one-time code of an approved entry, sealed as typed text (verification).
// The same checks as console_browse_input.php: account, chat, Playwright, job, open pause. An entry
// only fills the site it is saved for. Nothing of a value is answered or logged.

define('STU_CHAT_LIB', 1);
require __DIR__ . '/chat.php';
require_once __DIR__ . '/browse_handoff.php';
require_once __DIR__ . '/browse_sessions.php';
require_once __DIR__ . '/browse_pwm.php';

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
$action = (string)($body['action'] ?? '');
if ($sessionId === '' || $jobId <= 0 || $seq <= 0) stu_json(['ok'=>false, 'error'=>'invalid_job_scope'], 400);
if (!in_array($action, ['list', 'fill', 'code'], true)) stu_json(['ok'=>false, 'error'=>'invalid_action'], 400);

$status = static function (string $code): int {
  if (in_array($code, ['pwm_not_found', 'pwm_entry_not_found'], true)) return 404;
  if (in_array($code, ['pwm_locked', 'pwm_entry_wrong_site', 'pwm_entry_empty', 'pwm_no_code'], true)) return 409;
  if (str_starts_with($code, 'pwm_endpoint_')) return 400;
  return 502;
};

try {
  if (!coreui_browse_handoff_ready($pdo) || !coreui_browse_sessions_ready($pdo)) {
    stu_json(['ok'=>false, 'error'=>'browse_handoff_migration_required'], 503);
  }
  if (!coreui_browse_handoff_crypto_ready()) stu_json(['ok'=>false, 'error'=>'browse_handoff_unavailable'], 503);
  try {
    coreui_console_session_require($pdo, $uid, $sessionId, true);
  } catch (Throwable $e) {
    stu_json(['ok'=>false, 'error'=>'session_not_found'], 404);
  }
  if (!coreui_browse_handoff_permitted($pdo, $uid)) stu_json(['ok'=>false, 'error'=>'browse_not_allowed'], 403);
  $job = coreui_browse_handoff_job($pdo, $uid, $jobId, $sessionId);
  if ($job === null) stu_json(['ok'=>false, 'error'=>'browse_job_not_found'], 404);
  $waitKind = (string)($job['wait_kind'] ?? '');
  $wanted = $action === 'fill' ? 'login' : ($action === 'code' ? 'text' : '');
  if ((int)$job['wait_seq'] !== $seq || empty($job['wait_open']) || (string)$job['wait_key'] === ''
      || ($wanted !== '' && !coreui_browse_handoff_accepts($waitKind, $wanted))) {
    stu_json(['ok'=>false, 'error'=>'browse_not_waiting'], 409);
  }
  $info = json_decode((string)($job['wait_info'] ?? ''), true);
  $info = is_array($info) ? $info : [];
  $site = coreui_browse_site_of((string)($info['host'] ?? ''));
  if ($site === '') stu_json(['ok'=>false, 'error'=>'pwm_no_site'], 409);

  if ($action === 'list') {
    $entries = [];
    $problems = [];
    foreach (coreui_pwm_list($pdo, $uid) as $connection) {
      try {
        [$provider, $client] = coreui_pwm_open($pdo, $uid, (int)$connection['id']);
        foreach ($provider->find($client, $site) as $entry) {
          $entries[] = ['manager' => (int)$connection['id'], 'manager_name' => (string)$connection['label'],
                        'ref' => (string)$entry['ref'], 'title' => (string)$entry['title'], 'account' => (string)$entry['account']];
        }
        coreui_pwm_mark($pdo, $uid, (int)$connection['id'], 'ok');
      } catch (Throwable $e) {
        $code = coreui_pwm_error_code($e);
        if ($code === '') throw $e;
        coreui_pwm_mark($pdo, $uid, (int)$connection['id'], $code);
        $problems[] = ['manager' => (int)$connection['id'], 'manager_name' => (string)$connection['label'], 'error' => $code];
      }
    }
    stu_json(['ok'=>true, 'site'=>$site, 'entries'=>$entries, 'problems'=>$problems]);
  }

  $managerId = (int)($body['manager'] ?? 0);
  $ref = (string)($body['ref'] ?? '');
  if ($managerId <= 0 || $ref === '' || strlen($ref) > 120) stu_json(['ok'=>false, 'error'=>'invalid_input'], 400);
  $remember = ($body['remember'] ?? false) === true;
  if ($remember && coreui_browse_account_is_guest($pdo, $uid)) {
    stu_json(['ok'=>false, 'error'=>'browse_remember_not_allowed'], 403);
  }
  try {
    [$provider, $client] = coreui_pwm_open($pdo, $uid, $managerId);
    $entry = $provider->entry($client, $ref);
    if (!in_array($site, (array)$entry['sites'], true)) throw new RuntimeException('pwm_entry_wrong_site');
    if ($action === 'fill') {
      $fields = coreui_pwm_fill_fields(is_array($info['fields'] ?? null) ? $info['fields'] : [], $entry);
      $entry = null;
      if ($fields === null) throw new RuntimeException('pwm_entry_empty');
      $event = ['kind' => 'login', 'payload' => json_encode($remember ? ['fields' => (object)$fields, 'remember' => true]
        : ['fields' => (object)$fields], JSON_UNESCAPED_UNICODE)];
      $fields = null;
    } else {
      $entry = null;
      $code = $provider->code($client, $ref);
      if ($code === '') throw new RuntimeException('pwm_no_code');
      $event = ['kind' => 'text', 'payload' => json_encode(['text' => $code])];
      $code = '';
    }
    coreui_browse_handoff_store($pdo, $job, $uid, $event);
    $event = null;
    coreui_pwm_mark($pdo, $uid, $managerId, 'ok');
  } catch (Throwable $e) {
    $code = coreui_pwm_error_code($e);
    if ($code === '') throw $e;
    if (!in_array($code, ['pwm_not_found'], true)) coreui_pwm_mark($pdo, $uid, $managerId, $code);
    stu_json(['ok'=>false, 'error'=>$code], $status($code));
  }
  stu_json(['ok'=>true], 202);
} catch (Throwable $e) {
  $known = ($e instanceof RuntimeException && !($e instanceof PDOException)) ? $e->getMessage() : '';
  if ($known === 'browse_input_backlog') stu_json(['ok'=>false, 'error'=>'browse_input_backlog'], 429);
  if (in_array($known, ['browse_handoff_unavailable', 'browse_handoff_key', 'browse_handoff_seal'], true)) {
    stu_json(['ok'=>false, 'error'=>'browse_handoff_unavailable'], 503);
  }
  if (function_exists('stu__log_error')) stu__log_error(['type'=>'browse_pwm_failed', 'class'=>get_class($e)]);
  stu_json(['ok'=>false, 'error'=>'browse_pwm_failed'], 500);
}
