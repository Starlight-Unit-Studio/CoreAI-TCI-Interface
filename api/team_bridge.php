<?php
declare(strict_types=1);

/*
 * CoreAI 0.9.53: the REST access of the team bridge (api/team_bridge.php?action=...).
 *
 * Two ways to prove who is calling, never mixed:
 *  - A TCI sends its own key: "Authorization: Bearer ctb_...". The browser session is not read on this
 *    path at all, so a key and a cookie cannot be combined. A wrong key counts against the caller's
 *    network; after too many the access answers 429 for a while.
 *  - The account itself, signed in to CoreAI (cookie). A POST needs the CSRF token in X-CoreUI-CSRF.
 * Everything else happens in api/team_bridge_api.php and the message service. No CORS headers are sent:
 * a page on another site cannot read the answers.
 */

require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/abuse_guard.php';
require_once __DIR__ . '/team_bridge_api.php';

function coreui_team_bridge_http_send(int $status, array $body, array $headers = []): never {
  http_response_code($status);
  header('Content-Type: application/json; charset=utf-8');
  header('Cache-Control: no-store');
  header('X-Content-Type-Options: nosniff');
  header("Content-Security-Policy: default-src 'none'; frame-ancestors 'none'");
  header('Referrer-Policy: no-referrer');
  foreach ($headers as $name => $value) header($name . ': ' . $value);
  echo coreui_team_bridge_http_json($body);
  exit;
}

$method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
if ($method !== 'GET' && $method !== 'POST') {
  coreui_team_bridge_http_send(405, ['ok' => false, 'error' => 'method_not_allowed'], coreui_team_bridge_http_headers(405, false));
}
$authorization = (string)($_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
$tokenPath = $authorization !== '';

try {
  $pdo = stu_pdo();
  if ($tokenPath) {
    $network = coreui_client_network();
    $failKey = $network === null ? null : coreui_abuse_key($pdo, 'team_bridge_token', $network);
    if ($failKey !== null && coreui_abuse_count($pdo, $failKey, COREUI_TEAM_BRIDGE_HTTP_AUTH_WINDOW, 0)['n'] >= COREUI_TEAM_BRIDGE_HTTP_AUTH_FAILS) {
      coreui_team_bridge_http_send(429, ['ok' => false, 'error' => 'too_many_attempts'], coreui_team_bridge_http_headers(429, true, 'too_many_attempts'));
    }
    try {
      $caller = coreui_team_bridge_token_caller($pdo, coreui_team_bridge_http_bearer($authorization), 'rest');
    } catch (CoreuiTeamBridgeError $e) {
      if ($failKey !== null && $e->status === 401) coreui_abuse_count($pdo, $failKey, COREUI_TEAM_BRIDGE_HTTP_AUTH_WINDOW, 1);
      throw $e;
    }
    // While CoreAI is being maintained, no TCI reads or writes (the account's staff sign-in may).
    if (!empty(stu_maintenance_status($pdo)['enabled'])) {
      coreui_team_bridge_http_send(503, ['ok' => false, 'error' => 'maintenance_mode'], coreui_team_bridge_http_headers(503, true, 'maintenance_mode'));
    }
  } else {
    $uid = stu_require_user_id(); // 401 without a sign-in; banned accounts and maintenance as everywhere
    if ($method === 'POST') stu_require_csrf();
    $caller = ['via' => 'session', 'user_id' => (int)$uid];
  }
  $raw = $method === 'POST' ? (string)file_get_contents('php://input', false, null, 0, COREUI_TEAM_BRIDGE_HTTP_BODY_MAX + 1) : '';
  $body = coreui_team_bridge_http_body($method, (string)($_SERVER['CONTENT_TYPE'] ?? $_SERVER['HTTP_CONTENT_TYPE'] ?? ''), $raw);
  $result = coreui_team_bridge_api($pdo, $caller, $method, $_GET, $body);
  $reason = (string)($result['body']['error'] ?? '');
  coreui_team_bridge_http_send($result['status'], $result['body'], coreui_team_bridge_http_headers($result['status'], $tokenPath, $reason));
} catch (CoreuiTeamBridgeError $e) {
  coreui_team_bridge_http_send($e->status, ['ok' => false, 'error' => $e->reason], coreui_team_bridge_http_headers($e->status, $tokenPath, $e->reason));
} catch (Throwable $e) {
  // A database that is gone for a moment, a lock that waited too long: try again later. The log names the
  // kind of error only; a database message can quote a value from the request.
  if (function_exists('stu__log_error')) stu__log_error(['type' => 'team_bridge_failed', 'class' => get_class($e), 'code' => (string)$e->getCode()]);
  coreui_team_bridge_http_send(503, ['ok' => false, 'error' => 'temporarily_unavailable'], coreui_team_bridge_http_headers(503, $tokenPath, 'temporarily_unavailable'));
}
