<?php
declare(strict_types=1);

/*
 * CoreAI 0.9.57: the HTTP side of the team bridge's OAuth 2.1 sign-in (api/team_bridge_oauth_server.php).
 *
 * The web server sends these addresses here (config/nginx.conf.template, config/runtime/nginx.conf.template):
 *   GET  /.well-known/oauth-authorization-server        the authorization server's metadata (RFC 8414)
 *   GET  /.well-known/oauth-protected-resource[/mcp]    the MCP access's metadata (RFC 9728)
 *   GET  /oauth/authorize                               the start of a sign-in, on to the connect page
 *   POST /oauth/token                                   codes and refresh tokens for access tokens
 *   POST /api/team_bridge_oauth.php?step=...            the connect page (connect.html)
 * The browser session of CoreAI is not read here at all: who a connection speaks for comes from the
 * owner's connection code. Only the metadata may be read by a page on another site (it is public anyway).
 */

require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/team_bridge_oauth_server.php';

function coreui_team_bridge_oauth_send(array $answer, bool $cors = false): never {
  http_response_code((int)$answer['status']);
  header('X-Content-Type-Options: nosniff');
  header("Content-Security-Policy: default-src 'none'; frame-ancestors 'none'");
  header('Referrer-Policy: no-referrer');
  if ($cors) header('Access-Control-Allow-Origin: *');
  foreach ($answer['headers'] as $name => $value) {
    if (preg_match('/^[A-Za-z0-9-]{1,64}$/D', (string)$name) === 1 && !preg_match('/[\r\n]/', (string)$value)) header($name . ': ' . $value);
  }
  echo $answer['body'];
  exit;
}

$method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
$path = (string)(parse_url((string)($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH) ?? '');
$metadata = str_starts_with($path, '/.well-known/');
if ($method === 'OPTIONS' && $metadata) {
  coreui_team_bridge_oauth_send(['status' => 204, 'headers' => ['Access-Control-Allow-Methods' => 'GET', 'Access-Control-Max-Age' => '600'], 'body' => ''], true);
}
$req = ['method' => $method, 'path' => $path, 'query' => (string)($_SERVER['QUERY_STRING'] ?? ''),
  'content_type' => (string)($_SERVER['CONTENT_TYPE'] ?? $_SERVER['HTTP_CONTENT_TYPE'] ?? ''),
  'authorization' => (string)($_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? ''),
  'step' => is_string($_GET['step'] ?? null) ? $_GET['step'] : '', 'body' => ''];

try {
  $pdo = stu_pdo();
  if (!$metadata && !empty(stu_maintenance_status($pdo)['enabled'])) {
    coreui_team_bridge_oauth_send(coreui_team_bridge_oauth_answer(503, ['error' => 'temporarily_unavailable', 'error_description' => 'CoreAI is being maintained'],
      ['Retry-After' => '300']));
  }
  if ($method === 'POST') {
    // The connect page is CoreAI's own: a request from a page of another site is refused.
    $origin = (string)($_SERVER['HTTP_ORIGIN'] ?? '');
    $issuer = coreui_team_bridge_oauth_issuer();
    if ($path === '/api/team_bridge_oauth.php' && $origin !== '' && ($issuer === null || !hash_equals($issuer, $origin))) {
      coreui_team_bridge_oauth_send(coreui_team_bridge_oauth_answer(403, ['ok' => false, 'error' => 'foreign_origin']));
    }
    $req['body'] = (string)file_get_contents('php://input', false, null, 0, 16385);
  }
  coreui_team_bridge_oauth_send(coreui_team_bridge_oauth_handle($pdo, $req, coreui_client_network()), $metadata);
} catch (Throwable $e) {
  // The log names the kind of error only; a database message can quote a value from the request.
  if (function_exists('stu__log_error')) stu__log_error(['type' => 'team_bridge_oauth_failed', 'class' => get_class($e), 'code' => (string)$e->getCode()]);
  coreui_team_bridge_oauth_send(coreui_team_bridge_oauth_answer(503, ['error' => 'temporarily_unavailable', 'error_description' => 'try again later'],
    ['Retry-After' => '30']));
}
