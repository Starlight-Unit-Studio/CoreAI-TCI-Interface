<?php
declare(strict_types=1);
// CoreAI 0.8.57: Settings > Passwörter. The saved sign-ins of Mara's browser (choose the account Mara
// uses on a site, revoke one or all) and the person's password manager connections (add, check,
// remove). Every row belongs to the signed-in person only. Revoking and removing work always, also
// while Playwright is off for the account; choosing, adding and checking only while it is allowed,
// and never for a guest. Nothing secret is answered: no state, no token, no password.

define('STU_CHAT_LIB', 1);
require __DIR__ . '/chat.php';
require_once __DIR__ . '/browse_handoff.php';
require_once __DIR__ . '/browse_sessions.php';
require_once __DIR__ . '/browse_pwm.php';

$pdo = stu_pdo();
$uid = (int)stu_require_user_id();
stu_enforce_maintenance($pdo, $uid);
header('Cache-Control: no-store');
$method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));

function coreui_browse_logins_state(PDO $pdo, int $uid): array {
  $guest = coreui_browse_account_is_guest($pdo, $uid);
  $allowed = !$guest && coreui_browse_handoff_permitted($pdo, $uid);
  $providers = [];
  foreach (coreui_pwm_providers() as $provider) {
    $providers[] = ['id' => $provider->id(), 'name' => $provider->name(), 'token' => $provider->tokenRequired(),
                    'hint' => $provider->endpointHint()];
  }
  return [
    'ok' => true,
    'guest' => $guest,
    'allowed' => $allowed,
    'sessions' => coreui_browse_sessions_list($pdo, $uid),
    'managers' => coreui_pwm_list($pdo, $uid),
    'providers' => $providers,
    'csrf_token' => stu_csrf_token(),
  ];
}

try {
  if (!coreui_browse_sessions_ready($pdo)) stu_json(['ok'=>false, 'error'=>'browse_sessions_migration_required'], 503);
  if ($method === 'GET') stu_json(coreui_browse_logins_state($pdo, $uid));
  if ($method !== 'POST') stu_json(['ok'=>false, 'error'=>'method_not_allowed'], 405);
  stu_require_csrf();
  $body = stu_read_json_body();
  if (session_status() === PHP_SESSION_ACTIVE) @session_write_close();
  $action = (string)($body['action'] ?? '');
  $id = (int)($body['id'] ?? 0);

  if ($action === 'revoke') {
    if ($id <= 0 || !coreui_browse_sessions_revoke($pdo, $uid, $id)) stu_json(['ok'=>false, 'error'=>'not_found'], 404);
    stu_json(coreui_browse_logins_state($pdo, $uid));
  }
  if ($action === 'revoke_all') {
    coreui_browse_sessions_revoke_all($pdo, $uid);
    stu_json(coreui_browse_logins_state($pdo, $uid));
  }
  if ($action === 'pwm_remove') {
    if ($id <= 0 || !coreui_pwm_remove($pdo, $uid, $id)) stu_json(['ok'=>false, 'error'=>'not_found'], 404);
    stu_json(coreui_browse_logins_state($pdo, $uid));
  }
  if (!in_array($action, ['activate', 'pwm_add', 'pwm_test'], true)) stu_json(['ok'=>false, 'error'=>'invalid_action'], 400);
  if (coreui_browse_account_is_guest($pdo, $uid)) stu_json(['ok'=>false, 'error'=>'guest_not_allowed'], 403);
  if (!coreui_browse_handoff_permitted($pdo, $uid)) stu_json(['ok'=>false, 'error'=>'browse_not_allowed'], 403);

  if ($action === 'activate') {
    if ($id <= 0 || !coreui_browse_sessions_activate($pdo, $uid, $id)) stu_json(['ok'=>false, 'error'=>'not_found'], 404);
    stu_json(coreui_browse_logins_state($pdo, $uid));
  }
  try {
    if ($action === 'pwm_add') {
      $id = coreui_pwm_add($pdo, $uid, (string)($body['provider'] ?? ''), (string)($body['label'] ?? ''),
        (string)($body['endpoint'] ?? ''), (string)($body['token'] ?? ''));
    }
    if ($id <= 0) stu_json(['ok'=>false, 'error'=>'not_found'], 404);
    // A new connection is checked right away; the answer says whether the manager is reachable and unlocked.
    $checked = 'pwm_not_found';
    try {
      [$provider, $client] = coreui_pwm_open($pdo, $uid, $id);
      $checked = $provider->check($client);
    } catch (Throwable $e) {
      $checked = coreui_pwm_error_code($e);
      if ($checked === '') throw $e;
    }
    if ($checked === 'pwm_not_found') stu_json(['ok'=>false, 'error'=>'not_found'], 404);
    coreui_pwm_mark($pdo, $uid, $id, $checked);
    stu_json(coreui_browse_logins_state($pdo, $uid) + ['checked' => $checked, 'checked_id' => $id]);
  } catch (Throwable $e) {
    $code = coreui_pwm_error_code($e);
    if ($code === '') throw $e;
    stu_json(['ok'=>false, 'error'=>$code], in_array($code, ['pwm_too_many'], true) ? 409 : 400);
  }
} catch (Throwable $e) {
  if (function_exists('stu__log_error')) stu__log_error(['type'=>'browse_logins_failed', 'class'=>get_class($e)]);
  stu_json(['ok'=>false, 'error'=>'browse_logins_failed'], 500);
}
