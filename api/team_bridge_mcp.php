<?php
declare(strict_types=1);

/*
 * CoreAI 0.9.58: the HTTP side of the team bridge's MCP access (api/team_bridge_mcp_server.php).
 *
 * The web server sends https://<address>/mcp here (config/nginx.conf.template,
 * config/runtime/nginx.conf.template). Streamable HTTP without sessions: POST carries one JSON-RPC
 * message; GET and DELETE are answered 405 by the SDK. The browser session of CoreAI is not read here
 * at all: only an OAuth access token of the MCP audience counts. Failed tokens count per network
 * (20 in 15 minutes, then 429 for a while), as at the REST access. While CoreAI is being maintained,
 * no TCI reads or writes (503).
 */

require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/abuse_guard.php';
require_once __DIR__ . '/team_bridge_mcp_server.php';

/** Writes an answer: the status, the SDK's headers that are safe to pass on, CoreAI's own, and the body. */
function coreui_team_bridge_mcp_send(int $status, array $headers, string $body): never {
  ini_set('default_mimetype', ''); // an answer without a body names no type
  foreach ($headers as $name => $values) {
    $lower = strtolower((string)$name);
    if (preg_match('/^[a-z0-9-]{1,64}$/D', $lower) !== 1 || in_array($lower, ['set-cookie', 'content-length', 'transfer-encoding', 'connection'], true)) continue;
    foreach ((array)$values as $value) {
      if (!preg_match('/[\r\n\x00]/', (string)$value)) header($name . ': ' . $value, false);
    }
  }
  header('Cache-Control: no-store');
  header('X-Content-Type-Options: nosniff');
  header("Content-Security-Policy: default-src 'none'; frame-ancestors 'none'");
  header('Referrer-Policy: no-referrer');
  // Last: PHP turns any answer with a WWW-Authenticate header into a 401, also the SDK's 403.
  http_response_code($status);
  echo $body;
  exit;
}

function coreui_team_bridge_mcp_refuse(int $status, string $error, int $retryAfter): never {
  coreui_team_bridge_mcp_send($status, ['Content-Type' => 'application/json', 'Retry-After' => (string)$retryAfter],
    coreui_team_bridge_http_json(['ok' => false, 'error' => $error]));
}

$method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
try {
  $pdo = stu_pdo();
  $urls = coreui_team_bridge_oauth_urls();
  // Without an HTTPS address at the root of its host the installation has no OAuth sign-in, so no MCP access.
  if ($urls === null) coreui_team_bridge_mcp_send(404, ['Content-Type' => 'application/json'], coreui_team_bridge_http_json(['ok' => false, 'error' => 'not_available']));
  if (!empty(stu_maintenance_status($pdo)['enabled'])) coreui_team_bridge_mcp_refuse(503, 'maintenance_mode', 300);
  $network = coreui_client_network();
  $failKey = $network === null ? null : coreui_abuse_key($pdo, COREUI_TEAM_BRIDGE_MCP_AUTH_PURPOSE, $network);
  if ($failKey !== null && coreui_abuse_count($pdo, $failKey, COREUI_TEAM_BRIDGE_HTTP_AUTH_WINDOW, 0)['n'] >= COREUI_TEAM_BRIDGE_HTTP_AUTH_FAILS) {
    coreui_team_bridge_mcp_refuse(429, 'too_many_attempts', COREUI_TEAM_BRIDGE_HTTP_AUTH_WINDOW);
  }
  $raw = $method === 'POST' ? (string)file_get_contents('php://input', false, null, 0, COREUI_TEAM_BRIDGE_MCP_BODY_MAX + 1) : '';
  if (strlen($raw) > COREUI_TEAM_BRIDGE_MCP_BODY_MAX) coreui_team_bridge_mcp_refuse(413, 'request_too_large', 60);
  $headers = [];
  foreach (COREUI_TEAM_BRIDGE_MCP_REQUEST_HEADERS as $name) {
    $key = 'HTTP_' . strtoupper(str_replace('-', '_', $name));
    $value = $_SERVER[$key] ?? ($name === 'Content-Type' ? ($_SERVER['CONTENT_TYPE'] ?? null) : null)
      ?? ($name === 'Authorization' ? ($_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? null) : null);
    if (is_string($value)) $headers[$name] = $value;
  }
  $tokens = new CoreuiTeamBridgeMcpTokens($pdo, coreui_team_bridge_cert_presented($_SERVER, coreui_trusted_proxies()));
  $version = trim((string)@file_get_contents(dirname(__DIR__) . '/VERSION')) ?: 'unknown';
  $response = coreui_team_bridge_mcp_handle($pdo, coreui_team_bridge_mcp_request($urls, $method, $headers, $raw), $urls, $tokens, $version);
  if ($tokens->failed && $failKey !== null) coreui_abuse_count($pdo, $failKey, COREUI_TEAM_BRIDGE_HTTP_AUTH_WINDOW, 1);
  coreui_team_bridge_mcp_send($response->getStatusCode(), $response->getHeaders(), (string)$response->getBody());
} catch (Throwable $e) {
  // The log names the kind of error only; a database message can quote a value from the request.
  if (function_exists('stu__log_error')) stu__log_error(['type' => 'team_bridge_mcp_failed', 'class' => get_class($e), 'code' => (string)$e->getCode()]);
  coreui_team_bridge_mcp_refuse(503, 'temporarily_unavailable', 30);
}
