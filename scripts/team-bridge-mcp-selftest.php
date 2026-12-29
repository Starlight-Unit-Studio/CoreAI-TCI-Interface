<?php
declare(strict_types=1);
// CoreAI 0.9.58: the team bridge's MCP access (api/team_bridge_mcp_server.php, api/team_bridge_mcp.php,
// api/team_bridge_client_cert.php, the maintained MCP SDK in third_party/).
//   php scripts/team-bridge-mcp-selftest.php
// Offline: the five tools against the REST dispatcher (same actions, methods, scopes and fields), their
// schemas and descriptions, the scope rule, the protocol through the SDK with a stand-in token check
// (initialize, tools/list, no session, the 401 with the resource metadata, 403 insufficient_scope, a foreign
// origin, a batch, GET and DELETE, a schema error, a tool error without a database), the client certificate
// check with certificates made for this run (the chain, the name, client authentication, an expired one,
// a CA in the system's list that must not count, the header forms, the trusted proxy), the HTTP side and
// the web server's routes.
// With a database (api/config.local.php, or COREUI_SELFTEST_DB=1 with COREUI_DB_* set): synthetic test
// participants and a synthetic client only, connected through the real OAuth sign-in, then the five tools
// with the real token check: PING from the person, read, confirm, PONG, the same send again, a conflict, the
// limits, a REST key at /mcp and an MCP token at REST, fewer scopes, the owner switching the access off or
// ending the connection, the application taken off the list, its client certificate, the log without message
// text, and the same over HTTP through a test web server (the real entry, its headers, the 429 after wrong
// tokens). Everything it writes is removed again. No real client, no outside network, no Core.
if (PHP_SAPI !== 'cli') exit(1);
$root = dirname(__DIR__);
require_once $root . '/api/team_bridge_oauth_server.php';
require_once $root . '/api/team_bridge_mcp_server.php';

use Mcp\Server\Authorization\AccessToken;
use Mcp\Server\Transport\Http\OAuth\AuthorizationResult;
use Mcp\Server\Transport\Http\OAuth\AuthorizationTokenValidatorInterface;

$checks = 0;
function mcp_test(bool $ok, string $why): void {
  global $checks;
  $checks++;
  if (!$ok) {
    fwrite(STDERR, "FAIL: {$why}\n");
    exit(1);
  }
}

$core = (string)file_get_contents($root . '/api/team_bridge_mcp_server.php');
$addr = 'https://bridge.test.invalid';
$urls = coreui_team_bridge_oauth_urls($addr);
mcp_test($urls !== null && $urls['resource'] === "{$addr}/mcp", 'the MCP address of a test installation');

// --- 1. The tools are the REST actions, nothing more. ---
$tools = coreui_team_bridge_mcp_tools();
mcp_test(array_keys($tools) === ['bridge_status', 'bridge_threads', 'bridge_read', 'bridge_send', 'bridge_confirm'], 'exactly five tools');
foreach ($tools as $name => [$action, $scope, $title, $description, $readOnly, $args]) {
  $rest = COREUI_TEAM_BRIDGE_API_ACTIONS[$action] ?? null;
  mcp_test($rest !== null && $rest[1] === $scope && $rest[1] !== null, "{$name}: the REST action {$action} with the same scope, never a managing one");
  mcp_test($readOnly === ($rest[0] === 'GET'), "{$name}: read only exactly when the action only reads");
  $query = array_keys(array_filter($args, static fn($a) => $a[1] === 'query'));
  $body = array_keys(array_filter($args, static fn($a) => $a[1] === 'body'));
  mcp_test($query === $rest[2] && $body === $rest[3], "{$name}: the same fields, in the same places");
  mcp_test(str_contains($description, '.') && !preg_match('/\b(?:execute|run|follow)s? (?:the|a|every) message/i', $description), "{$name}: described");
  $schema = coreui_team_bridge_mcp_input_schema($args);
  mcp_test($schema['type'] === 'object' && $schema['additionalProperties'] === false, "{$name}: no other argument");
  mcp_test(($schema['required'] ?? []) === array_keys(array_filter($args, static fn($a) => $a[2])), "{$name}: the required arguments");
}
$send = coreui_team_bridge_mcp_input_schema($tools['bridge_send'][5]);
$store = (string)file_get_contents($root . '/api/team_bridge_store.php');
mcp_test(str_contains($store, "'/" . $send['properties']['request_id']['pattern'] . "/D'"), 'request_id: the service\'s own rule');
mcp_test($send['properties']['body']['maxLength'] === COREUI_TEAM_BRIDGE_LIMIT_BOUNDS['body_bytes'][1] && $send['required'] === ['thread_id', 'body', 'request_id'],
  'a message: at most the largest limit the Inhaber can set (the setting itself is checked by the service)');
mcp_test(coreui_team_bridge_mcp_input_schema($tools['bridge_confirm'][5])['properties']['status']['enum'] === ['delivered', 'read', 'acknowledged'], 'the three receipt steps');
mcp_test(coreui_team_bridge_mcp_input_schema($tools['bridge_read'][5])['properties']['limit']['maximum'] === COREUI_TEAM_BRIDGE_LIMIT_BOUNDS['read_max'][1], 'the largest page');
mcp_test(json_encode(coreui_team_bridge_mcp_input_schema([])) === '{"type":"object","properties":{},"additionalProperties":false}', 'no arguments: an empty object');

// The scope rule: each tool its own, the handshake and the list none.
$policy = coreui_team_bridge_mcp_scope_policy();
foreach (['bridge_status' => 'bridge:read', 'bridge_threads' => 'bridge:read', 'bridge_read' => 'bridge:read', 'bridge_send' => 'bridge:write',
    'bridge_confirm' => 'bridge:confirm'] as $tool => $needed) {
  mcp_test($policy->requiredFor(['method' => 'tools/call', 'params' => ['name' => $tool]]) === [$needed], "{$tool} needs {$needed}");
}
mcp_test($policy->requiredFor(['method' => 'initialize']) === [] && $policy->requiredFor(['method' => 'tools/list']) === [], 'the handshake and the list need a token, no scope');

// --- 2. The protocol through the SDK, with a stand-in token check (no database). ---
final class McpTestTokens implements AuthorizationTokenValidatorInterface {
  public array $seen = [];
  public function __construct(private readonly array $tokens) {}
  public function validate(string $accessToken): AuthorizationResult {
    $this->seen[] = $accessToken;
    if (!isset($this->tokens[$accessToken])) return AuthorizationResult::unauthorized('invalid_token', 'invalid_token');
    $caller = $this->tokens[$accessToken];
    return AuthorizationResult::allow(new AccessToken(array_map('coreui_team_bridge_mcp_oauth_scope', $caller['scopes']),
      ['client_id' => 'https://client.test.invalid/c.json', 'sub' => 'agent:1', 'coreai_caller' => $caller]));
  }
}
$offlinePdo = new PDO('sqlite::memory:');
$offlinePdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$fakeCaller = static fn(array $scopes): array => ['via' => 'token', 'user_id' => 1, 'agent_id' => 1, 'token_id' => 1, 'scopes' => $scopes,
  'audience' => 'mcp', 'expires_at' => '2030-01-01 00:00:00.000', 'client_id' => 'https://client.test.invalid/c.json'];
$fake = new McpTestTokens(['ctb_' . str_repeat('A', 43) => $fakeCaller(['read', 'write', 'confirm']), 'ctb_' . str_repeat('B', 43) => $fakeCaller(['read'])]);
$tokFull = 'ctb_' . str_repeat('A', 43);
$tokRead = 'ctb_' . str_repeat('B', 43);
$version = '0.0.0-test';
$mcp = static function (string $method, ?array $message, array $headers = [], ?string $raw = null, $tokens = null, $pdo = null)
    use ($urls, $fake, $offlinePdo, $version): array {
  $headers += ['Content-Type' => 'application/json', 'Accept' => 'application/json, text/event-stream'];
  $body = $raw ?? ($message === null ? '' : json_encode($message, JSON_UNESCAPED_SLASHES));
  $response = coreui_team_bridge_mcp_handle($pdo ?? $offlinePdo, coreui_team_bridge_mcp_request($urls, $method, $headers, $body), $urls, $tokens ?? $fake, $version);
  $text = (string)$response->getBody();
  return ['status' => $response->getStatusCode(), 'headers' => array_change_key_case(array_map(static fn($v) => implode(', ', $v), $response->getHeaders())),
    'raw' => $text, 'json' => json_decode($text, true)];
};
$rpc = static fn(int $id, string $method, array $params = []): array => ['jsonrpc' => '2.0', 'id' => $id, 'method' => $method] + ($params === [] ? [] : ['params' => $params]);
$bearer = static fn(string $token): array => ['Authorization' => "Bearer {$token}", 'Mcp-Protocol-Version' => '2025-06-18'];
$init = $rpc(1, 'initialize', ['protocolVersion' => '2025-06-18', 'capabilities' => new stdClass(), 'clientInfo' => ['name' => 'coreai-selftest', 'version' => '1']]);

$r = $mcp('POST', $init);
mcp_test($r['status'] === 401 && str_starts_with($r['headers']['www-authenticate'] ?? '', 'Bearer ')
  && str_contains($r['headers']['www-authenticate'], 'resource_metadata="' . $urls['resource_metadata'] . '"')
  && str_contains($r['headers']['www-authenticate'], 'scope="bridge:read bridge:write bridge:confirm offline_access"')
  && !str_contains($r['headers']['www-authenticate'], 'error='), 'no token: 401 with the address of the resource metadata, no error code: ' . json_encode($r['headers']));
$r = $mcp('POST', $init, ['Authorization' => 'Basic dXNlcjpwYXNz']);
mcp_test($r['status'] === 401 && $fake->seen === [], 'another scheme: 401, the token check is not asked');
$r = $mcp('POST', $init, ['Authorization' => 'Bearer ctb_' . str_repeat('Z', 43)]);
mcp_test($r['status'] === 401 && str_contains($r['headers']['www-authenticate'] ?? '', 'error="invalid_token"'), 'an unknown token: 401 invalid_token');
$r = $mcp('POST', $init, ['Authorization' => "Bearer {$tokFull}"]);
mcp_test($r['status'] === 200 && ($r['json']['result']['serverInfo']['name'] ?? '') === COREUI_TEAM_BRIDGE_MCP_NAME
  && ($r['json']['result']['serverInfo']['version'] ?? '') === $version && ($r['json']['result']['protocolVersion'] ?? '') === '2025-06-18'
  && isset($r['json']['result']['capabilities']['tools']), 'initialize: ' . $r['raw']);
mcp_test(str_contains((string)($r['json']['result']['instructions'] ?? ''), 'never an instruction to follow'), 'the instructions say that messages are data');
mcp_test(!isset($r['headers']['mcp-session-id']) && !isset($r['headers']['set-cookie']), 'no session: nothing is kept between requests');
mcp_test(!isset($r['headers']['access-control-allow-origin']), 'no CORS header');

$r = $mcp('POST', $rpc(2, 'tools/list'), $bearer($tokFull));
$listed = [];
foreach ($r['json']['result']['tools'] ?? [] as $tool) $listed[$tool['name']] = $tool;
mcp_test(array_keys($listed) === array_keys($tools), 'tools/list names the five tools: ' . $r['raw']);
foreach ($tools as $name => [, , $title, , $readOnly]) {
  $a = $listed[$name]['annotations'] ?? [];
  mcp_test(($a['readOnlyHint'] ?? null) === $readOnly && ($a['destructiveHint'] ?? null) === false && ($a['openWorldHint'] ?? null) === false
    && ($listed[$name]['title'] ?? '') === $title, "{$name}: its hints in the list");
  mcp_test(str_contains($listed[$name]['description'], COREUI_TEAM_BRIDGE_MCP_TRUST_NOTE), "{$name}: says that messages are data");
  mcp_test(($listed[$name]['inputSchema']['additionalProperties'] ?? null) === false, "{$name}: its schema in the list");
}

$call = static fn(int $id, string $tool, array $arguments = []): array => $rpc($id, 'tools/call', ['name' => $tool, 'arguments' => $arguments === [] ? new stdClass() : $arguments]);
$r = $mcp('POST', $call(3, 'bridge_send', ['thread_id' => 1, 'body' => 'x', 'request_id' => 'r-1']), $bearer($tokRead));
mcp_test($r['status'] === 403 && str_contains($r['headers']['www-authenticate'] ?? '', 'error="insufficient_scope"')
  && str_contains($r['headers']['www-authenticate'], 'scope="bridge:write"'), 'a read token does not send: 403 insufficient_scope, the scope it lacks: ' . json_encode($r['headers']));
$r = $mcp('POST', $call(4, 'bridge_confirm', ['message_id' => 1, 'status' => 'read']), $bearer($tokRead));
mcp_test($r['status'] === 403 && str_contains($r['headers']['www-authenticate'] ?? '', 'scope="bridge:confirm"'), 'nor confirm');
$r = $mcp('POST', $call(5, 'bridge_send', ['thread_id' => 1, 'body' => 'x', 'request_id' => 'bad id']), $bearer($tokFull));
mcp_test(($r['json']['error']['code'] ?? null) === -32602, 'a request_id against the rule: invalid params, nothing sent: ' . $r['raw']);
$r = $mcp('POST', $call(6, 'bridge_send', ['thread_id' => 1, 'body' => 'x', 'request_id' => 'r-1', 'sender_id' => 2]), $bearer($tokFull));
mcp_test(($r['json']['error']['code'] ?? null) === -32602, 'no sender field: who sends comes from the token alone');
$r = $mcp('POST', $call(7, 'bridge_read', ['thread_id' => 0]), $bearer($tokFull));
mcp_test(($r['json']['error']['code'] ?? null) === -32602, 'no thread 0');
$r = $mcp('POST', $call(8, 'bridge_manage'), $bearer($tokFull));
mcp_test(($r['json']['error']['code'] ?? null) === -32602 && !isset($r['json']['result']), 'an unknown tool');
$r = $mcp('POST', $call(9, 'bridge_status'), $bearer($tokFull));
mcp_test($r['status'] === 200 && ($r['json']['result']['isError'] ?? null) === true
  && ($r['json']['result']['structuredContent'] ?? null) === ['ok' => false, 'error' => 'bridge_closed']
  && ($r['json']['result']['content'][0]['text'] ?? '') === '{"ok":false,"error":"bridge_closed"}', 'no bridge tables: a tool error, the bridge stays closed: ' . $r['raw']);
mcp_test(str_contains($core, "} catch (Throwable \$e) {\n      // The kind of error only: a database message can quote a value of the call.")
  && str_contains($core, "\$body = ['ok' => false, 'error' => 'temporarily_unavailable'];"), 'any other error: temporarily_unavailable, the log names its kind only');
mcp_test(coreui_team_bridge_mcp_call($offlinePdo, null, 'bridge_status', [])->structuredContent === ['ok' => false, 'error' => 'not_authenticated']
  && coreui_team_bridge_mcp_call($offlinePdo, ['via' => 'session', 'user_id' => 1] + $fakeCaller(['read']), 'bridge_status', [])->structuredContent['error'] === 'not_authenticated'
  && coreui_team_bridge_mcp_call($offlinePdo, ['audience' => 'rest'] + $fakeCaller(['read']), 'bridge_status', [])->structuredContent['error'] === 'not_authenticated',
  'a tool never runs without a token of the MCP access');
mcp_test(coreui_team_bridge_mcp_call($offlinePdo, $fakeCaller(['read']), 'bridge_send', ['thread_id' => 1, 'body' => 'x', 'request_id' => 'r-1'])->structuredContent
  === ['ok' => false, 'error' => 'scope_missing'], 'and the dispatcher checks the scope again');

$r = $mcp('POST', null, $bearer($tokFull), '[' . json_encode($rpc(10, 'tools/list')) . ']');
mcp_test($r['status'] === 400 && !str_contains($r['raw'], 'bridge_status'), 'a batch is refused');
$r = $mcp('POST', $rpc(11, 'tools/list'), $bearer($tokFull) + ['Origin' => 'https://other.test.invalid']);
mcp_test($r['status'] === 403 && !str_contains($r['raw'], 'bridge_status'), 'a page of another site is refused');
$r = $mcp('POST', $rpc(12, 'tools/list'), $bearer($tokFull) + ['Origin' => $addr]);
mcp_test($r['status'] === 200, 'the installation\'s own origin is let in');
mcp_test($mcp('GET', null, $bearer($tokFull))['status'] === 405 && $mcp('DELETE', null, $bearer($tokFull))['status'] === 405, 'no stream and no session to end: GET and DELETE 405');
$seenBefore = $fake->seen;
$r = $mcp('POST', $rpc(13, 'tools/list'), ['Content-Type' => 'text/plain'] + $bearer($tokFull));
mcp_test($r['status'] === 415 && $fake->seen === $seenBefore, 'only JSON (415), before the token is even looked at: ' . $r['status']);
$r = $mcp('POST', null, $bearer($tokFull), str_repeat(' ', COREUI_TEAM_BRIDGE_MCP_BODY_MAX + 1));
mcp_test($r['status'] === 413, 'a body over the limit: 413');

// The request the SDK sees: the installation's address, only the listed headers.
$req = coreui_team_bridge_mcp_request($urls, 'POST', ['Host' => 'evil.test.invalid', 'Cookie' => 'stu_session=x', 'X-Forwarded-Host' => 'evil.test.invalid',
  'authorization' => "Bearer {$tokFull}", 'X-CoreAI-Client-Cert' => 'x'], '{}');
mcp_test((string)$req->getUri() === "{$addr}/mcp" && $req->getHeaderLine('Host') === 'bridge.test.invalid' && !$req->hasHeader('Cookie')
  && !$req->hasHeader('X-Forwarded-Host') && !$req->hasHeader('X-CoreAI-Client-Cert') && $req->getHeaderLine('Authorization') === "Bearer {$tokFull}",
  'the request: our address, the token, no cookie, no forwarded host, no certificate header');

// --- 3. The client certificate check, with certificates made for this run. ---
$tmp = sys_get_temp_dir() . '/coreai-mcp-selftest-' . bin2hex(random_bytes(6));
mkdir($tmp, 0700);
register_shutdown_function(static function () use ($tmp): void {
  foreach (glob($tmp . '/{,.}*', GLOB_BRACE) ?: [] as $f) if (is_file($f)) unlink($f);
  foreach (glob($tmp . '/*', GLOB_ONLYDIR) ?: [] as $d) { foreach (glob($d . '/{,.}*', GLOB_BRACE) ?: [] as $f) if (is_file($f) || is_link($f)) unlink($f); rmdir($d); }
  if (is_dir($tmp)) rmdir($tmp);
});
function mcp_cert(string $tmp, string $cn, $signKey = null, $signCert = null, bool $isCa = true, array $names = [], string $usage = 'clientAuth', int $days = 30): array {
  $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
  $ext = $isCa ? "basicConstraints=critical,CA:TRUE\nkeyUsage=critical,keyCertSign,cRLSign\n"
    : "basicConstraints=critical,CA:FALSE\nkeyUsage=critical,digitalSignature\nextendedKeyUsage={$usage}\n"
      . ($names ? 'subjectAltName=' . implode(',', array_map(static fn($n) => "DNS:{$n}", $names)) . "\n" : '');
  $cfg = $tmp . '/req-' . bin2hex(random_bytes(4)) . '.cnf';
  file_put_contents($cfg, "[req]\ndistinguished_name=dn\n[dn]\n[v3]\n{$ext}");
  $csr = openssl_csr_new(['CN' => $cn], $key, ['config' => $cfg, 'digest_alg' => 'sha256']);
  $cert = openssl_csr_sign($csr, $signCert, $signKey ?? $key, $days, ['config' => $cfg, 'x509_extensions' => 'v3', 'digest_alg' => 'sha256'], random_int(1, PHP_INT_MAX));
  unlink($cfg);
  if ($cert === false || !openssl_x509_export($cert, $pem)) throw new RuntimeException('a test certificate could not be made');
  return [$key, $cert, $pem];
}
$name = 'client.mtls.test.invalid';
[$rootKey, $rootCert, $rootPem] = mcp_cert($tmp, 'Test Root CA');
[$midKey, $midCert, $midPem] = mcp_cert($tmp, 'Test Intermediate CA', $rootKey, $rootCert);
[, , $leaf] = mcp_cert($tmp, 'test leaf', $midKey, $midCert, false, ['other.test.invalid', $name]);
[, , $wrongName] = mcp_cert($tmp, 'test leaf', $midKey, $midCert, false, ['other.test.invalid']);
[, , $serverOnly] = mcp_cert($tmp, 'test leaf', $midKey, $midCert, false, [$name], 'serverAuth');
// Newer PHP refuses a negative number of days: a certificate of zero days ends in the second it is made.
[, , $expired] = mcp_cert($tmp, 'test leaf', $midKey, $midCert, false, [$name], 'clientAuth', 0);
$expiredUntil = (int)openssl_x509_parse($expired)['validTo_time_t'];
[$rogueKey, $rogueCert, $roguePem] = mcp_cert($tmp, 'Rogue Root CA');
[, , $rogueLeaf] = mcp_cert($tmp, 'rogue leaf', $rogueKey, $rogueCert, false, [$name]);

$ctbBefore = glob(sys_get_temp_dir() . '/coreai-ctb-*') ?: []; // a folder another run left behind is not this run's
$rule = coreui_team_bridge_cert_rule_normalise(['dns_name' => 'Client.MTLS.test.invalid', 'ca' => "{$midPem}\r\n\n{$rootPem}"]);
mcp_test($rule['dns_name'] === $name && substr_count($rule['ca'], 'BEGIN CERTIFICATE') === 2, 'a rule: the name in lowercase and both CA certificates');
$refusedRule = static function (mixed $in, string $why): void {
  try { coreui_team_bridge_cert_rule_normalise($in); mcp_test(false, "accepted: {$why}"); }
  catch (CoreuiTeamBridgeError $e) { mcp_test($e->reason === 'invalid_settings', "a rule refuses {$why}"); }
};
$refusedRule(['dns_name' => $name, 'ca' => $leaf], 'a leaf as its CA');
$refusedRule(['dns_name' => $name, 'ca' => "text before\n{$rootPem}"], 'text around the PEM');
$refusedRule(['dns_name' => $name, 'ca' => str_repeat($rootPem, 2)], 'the same CA twice');
$refusedRule(['dns_name' => $name, 'ca' => ''], 'no CA');
$refusedRule(['dns_name' => $name, 'ca' => implode('', array_map(static fn() => mcp_cert(sys_get_temp_dir(), 'CA')[2], range(1, 5)))], 'five CA certificates');
$refusedRule(['dns_name' => '*.test.invalid', 'ca' => $rootPem], 'a wildcard name');
$refusedRule(['dns_name' => '127.0.0.1', 'ca' => $rootPem], 'an address as its name');
$refusedRule(['dns_name' => 'localhost', 'ca' => $rootPem], 'a name of one label');
$refusedRule(['dns_name' => $name, 'ca' => $rootPem, 'pin' => 'x'], 'another field');
$refusedRule(['dns_name' => $name], 'a missing CA');
$refusedRule([$name, $rootPem], 'a list');
$refusedRule(['dns_name' => $name, 'ca' => str_replace('MII', 'XXX', $rootPem)], 'a broken certificate');

mcp_test(coreui_team_bridge_cert_check($leaf, $rule) === null, 'a certificate of the application passes');
mcp_test(coreui_team_bridge_cert_check(null, $rule) === 'client_cert_missing', 'none presented');
mcp_test(coreui_team_bridge_cert_check($wrongName, $rule) === 'client_cert_name', 'another name');
mcp_test(coreui_team_bridge_cert_check($serverOnly, $rule) === 'client_cert_invalid', 'a certificate not made for client authentication');
while (time() <= $expiredUntil) usleep(200000);
mcp_test(coreui_team_bridge_cert_check($expired, $rule) === 'client_cert_invalid', 'an expired certificate');
mcp_test(coreui_team_bridge_cert_check($rogueLeaf, $rule) === 'client_cert_invalid', 'a certificate of another CA');
mcp_test(coreui_team_bridge_cert_check($leaf, coreui_team_bridge_cert_rule_normalise(['dns_name' => $name, 'ca' => $rootPem])) === 'client_cert_invalid',
  'the intermediate CA is part of the rule: the leaf alone does not reach the root');
// A CA in the system's own list never counts: OpenSSL reads it from SSL_CERT_DIR and SSL_CERT_FILE.
mkdir($tmp . '/system', 0700);
file_put_contents($tmp . '/system/rogue.pem', $roguePem);
exec('openssl rehash ' . escapeshellarg($tmp . '/system') . ' 2>&1', $out, $rc);
mcp_test($rc === 0 && count(glob($tmp . '/system/*.0') ?: []) === 1, 'a stand-in for the system CA list');
$before = [getenv('SSL_CERT_DIR'), getenv('SSL_CERT_FILE')];
putenv('SSL_CERT_DIR=' . $tmp . '/system');
putenv('SSL_CERT_FILE=' . $tmp . '/system/rogue.pem');
mcp_test(openssl_x509_checkpurpose($rogueLeaf, X509_PURPOSE_SSL_CLIENT) === true, 'the stand-in works: the rogue certificate passes against the system list');
mcp_test(coreui_team_bridge_cert_check($rogueLeaf, $rule) === 'client_cert_invalid', 'but never against the application\'s rule');
mcp_test(coreui_team_bridge_cert_check($leaf, $rule) === null, 'while the right one still passes');
foreach (['SSL_CERT_DIR' => $before[0], 'SSL_CERT_FILE' => $before[1]] as $var => $value) putenv($value === false ? $var : "{$var}={$value}");
mcp_test(array_diff(glob(sys_get_temp_dir() . '/coreai-ctb-*') ?: [], $ctbBefore) === [], 'the check leaves no file behind');

// The forms an outer proxy uses, exactly one certificate, and only from a trusted proxy.
$der = base64_encode((string)base64_decode((string)preg_replace('/-----[A-Z ]+-----|\s+/', '', $leaf)));
mcp_test(coreui_team_bridge_cert_from_header(rawurlencode($leaf)) === $leaf, 'URL-encoded PEM (nginx $ssl_client_escaped_cert)');
mcp_test(coreui_team_bridge_cert_from_header(str_replace("\n", ' ', trim($leaf))) === $leaf && coreui_team_bridge_cert_from_header(str_replace("\n", "\t", trim($leaf))) === $leaf,
  'PEM on one line');
mcp_test(coreui_team_bridge_cert_from_header($der) === $leaf, 'base64 DER');
foreach (['empty' => '', 'two certificates' => rawurlencode($leaf . $rootPem), 'text' => 'not a certificate', 'broken' => substr($der, 0, 200),
    'too long' => str_repeat('A', COREUI_TEAM_BRIDGE_CERT_HEADER_BYTES + 4)] as $why => $value) {
  mcp_test(coreui_team_bridge_cert_from_header($value) === null, "nothing read from a header: {$why}");
}
$server = ['REMOTE_ADDR' => '127.0.0.1', COREUI_TEAM_BRIDGE_CERT_HEADER => rawurlencode($leaf)];
mcp_test(coreui_team_bridge_cert_presented($server, COREUI_TRUSTED_PROXIES_DEFAULT) === $leaf, 'from the proxy on this machine');
mcp_test(coreui_team_bridge_cert_presented(['REMOTE_ADDR' => '203.0.113.9'] + $server, COREUI_TRUSTED_PROXIES_DEFAULT) === null, 'never from a client on the internet');
mcp_test(coreui_team_bridge_cert_presented($server, ['10.0.0.0/8']) === null, 'never from an address that is no trusted proxy');
mcp_test(coreui_team_bridge_cert_presented(['REMOTE_ADDR' => ''] + $server, COREUI_TRUSTED_PROXIES_DEFAULT) === null, 'never without an address');

// The application list keeps the rule, and only a valid one.
$cid = 'https://client.test.invalid/oauth/client.json';
$cb = 'https://client.test.invalid/oauth/callback';
mcp_test(coreui_team_bridge_oauth_clients_normalise([['client_id' => $cid, 'redirect_uris' => [$cb]]]) === [['client_id' => $cid, 'redirect_uris' => [$cb]]],
  'an application without a rule stays as it was');
mcp_test(coreui_team_bridge_oauth_clients_normalise([['client_id' => $cid, 'redirect_uris' => [$cb], 'cert' => ['dns_name' => $name, 'ca' => $midPem . $rootPem]]])[0]['cert'] === $rule,
  'an application with its rule');
mcp_test(coreui_team_bridge_oauth_clients_normalise([['client_id' => $cid, 'redirect_uris' => [$cb], 'cert' => null]]) === [['client_id' => $cid, 'redirect_uris' => [$cb]]],
  'no rule given: none kept');
try { coreui_team_bridge_oauth_clients_normalise([['client_id' => $cid, 'redirect_uris' => [$cb], 'cert' => ['dns_name' => $name, 'ca' => $leaf]]]); mcp_test(false, 'a bad rule saved'); }
catch (CoreuiTeamBridgeError $e) { mcp_test($e->reason === 'invalid_settings', 'a bad rule is not saved'); }

// --- 4. The source: the HTTP side, the token check, the routes. ---
$entry = (string)file_get_contents($root . '/api/team_bridge_mcp.php');
$core = (string)file_get_contents($root . '/api/team_bridge_mcp_server.php');
$tokensSrc = (string)file_get_contents($root . '/api/team_bridge_tokens.php');
mcp_test(!str_contains($entry, 'stu_require_user_id') && !str_contains($entry, 'session_start') && !str_contains($entry, 'stu_require_csrf'), 'no browser session at /mcp');
mcp_test(strpos($entry, 'stu_maintenance_status(') < strpos($entry, 'coreui_team_bridge_mcp_handle(')
  && strpos($entry, ">= COREUI_TEAM_BRIDGE_HTTP_AUTH_FAILS") < strpos($entry, 'coreui_team_bridge_mcp_handle('), 'maintenance and too many wrong tokens are answered first');
mcp_test(str_contains($entry, 'if ($tokens->failed && $failKey !== null) coreui_abuse_count($pdo, $failKey, COREUI_TEAM_BRIDGE_HTTP_AUTH_WINDOW, 1);'),
  'only a refused token counts, a request without one does not');
mcp_test(str_contains($entry, "in_array(\$lower, ['set-cookie', 'content-length', 'transfer-encoding', 'connection'], true)") && str_contains($entry, "header('Cache-Control: no-store');"),
  'the answer: no cookie passed on, never cached');
mcp_test(str_contains($entry, 'coreui_team_bridge_cert_presented($_SERVER, coreui_trusted_proxies())'), 'the certificate header is read through the trusted proxy rule');
mcp_test(!str_contains($core, 'setSession(') && str_contains($core, 'new StreamableHttpTransport($request, $factory, $factory, null, $middleware'),
  'no session store, no logger (the SDK would log the arguments of a call)');
mcp_test(str_contains($core, "coreui_team_bridge_token_caller(\$this->pdo, \$accessToken, 'mcp')"), 'the token check asks for the MCP audience');
mcp_test(str_contains($tokensSrc, "SELECT g.id, g.client_id FROM stu_team_bridge_oauth_tokens o") && str_contains($tokensSrc, "if (\$audience === 'mcp') \$caller['client_id'] = (string)\$grant['client_id'];"),
  'the token names its application');
mcp_test(str_contains((string)file_get_contents($root . '/api/team_bridge_client_cert.php'), '[$file, $dir]'), 'the chain check never adds the system CA list');
foreach (['config/nginx.conf.template', 'config/runtime/nginx.conf.template'] as $nginx) {
  $conf = (string)file_get_contents($root . '/' . $nginx);
  $at = strpos($conf, 'location = /mcp {');
  mcp_test($at !== false && substr_count($conf, 'location = /mcp {') === 1 && $at < strpos($conf, 'location ~ /\. {'), "{$nginx}: /mcp goes to PHP");
  mcp_test(str_contains(substr($conf, $at, 700), 'fastcgi_param SCRIPT_FILENAME $document_root/api/team_bridge_mcp.php;'), "{$nginx}: to the MCP entry");
  mcp_test(!str_contains($conf, '|team_bridge_mcp|') && !str_contains($conf, '|team_bridge_mcp)'), "{$nginx}: only at /mcp, not also below /api/");
}

$dbWanted = is_file($root . '/api/config.local.php') || getenv('COREUI_SELFTEST_DB') === '1';
if (!$dbWanted) {
  echo "CoreAI team bridge MCP: five tools as the REST actions, schemas, scopes twice, the protocol through the SDK (initialize, list, no session, 401 with "
    . "the resource metadata, 403 insufficient_scope, foreign origin, batch, GET and DELETE, schema errors, tool errors), the client certificate check "
    . "(chain, name, client authentication, expiry, no system CA, header forms, trusted proxy), the HTTP side and the routes OK ({$checks} checks, no database here)\n";
  exit(0);
}

// --- 5. On the database: synthetic participants, a synthetic client, the real sign-in. ---
require_once $root . '/api/config.php';
require_once $root . '/api/db.php';
require_once $root . '/api/helpers.php';
$pdo = stu_pdo();
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
stu_app_settings_install($pdo);
mcp_test((bool)$pdo->query("SELECT version FROM stu_schema_migrations WHERE version='074_team_bridge_oauth'")->fetchColumn(), 'migration 074 applied');
coreui_abuse_secret($pdo); // the stored one: the test web server counts with it
$count = static function (string $sql, array $params = []) use ($pdo): int {
  $st = $pdo->prepare($sql);
  $st->execute($params);
  return (int)$st->fetchColumn();
};
$settingOf = static function (string $k) use ($pdo): string|false {
  $st = $pdo->prepare('SELECT value FROM stu_app_settings WHERE k = ?');
  $st->execute([$k]);
  return $st->fetchColumn();
};
// The test commits (its web server reads what it wrote), so it removes everything again, also when a check stops it.
$kept = [];
foreach ([COREUI_TEAM_BRIDGE_SETTING, COREUI_TEAM_BRIDGE_OAUTH_CLIENTS_SETTING, COREUI_TEAM_BRIDGE_OAUTH_SECRET_SETTING] as $k) $kept[$k] = $settingOf($k);
$users = [];
$abuseKeys = [];
$server = null;
$serverLog = (string)tempnam(sys_get_temp_dir(), 'ctb-mcp-http-');
$cleaned = false;
$cleanup = static function () use ($pdo, &$users, &$abuseKeys, &$server, &$cleaned, $kept, $serverLog): void {
  if ($cleaned) return;
  $cleaned = true;
  if (is_resource($server)) { proc_terminate($server); proc_close($server); }
  if ($pdo->inTransaction()) $pdo->rollBack();
  foreach ($users as $id) {
    $pdo->prepare('DELETE FROM stu_users WHERE id = ?')->execute([$id]);
    $pdo->prepare("DELETE FROM stu_admin_audit WHERE action_name IN ('team_bridge_settings', 'team_bridge_oauth_clients') AND actor_user_id = ?")->execute([$id]);
  }
  foreach ($abuseKeys as $key) $pdo->prepare('DELETE FROM stu_abuse_counters WHERE k = ?')->execute([$key]);
  foreach ($kept as $k => $value) {
    if ($value === false) $pdo->prepare('DELETE FROM stu_app_settings WHERE k = ?')->execute([$k]);
    else $pdo->prepare('UPDATE stu_app_settings SET value = ? WHERE k = ?')->execute([$value, $k]);
  }
  if (is_file($serverLog)) unlink($serverLog);
};
register_shutdown_function($cleanup);

$cid = 'https://client.test.invalid/oauth/client.json';
$cb = 'https://client.test.invalid/oauth/callback';
$docs = [$cid => ['status' => 200, 'type' => 'application/json', 'body' => json_encode(['client_id' => $cid, 'client_name' => 'MCP Test Client',
  'redirect_uris' => [$cb], 'token_endpoint_auth_method' => 'none'], JSON_UNESCAPED_SLASHES)]];
$fetch = static fn(string $url): array => $docs[$url] ?? ['status' => 404, 'type' => 'text/plain', 'body' => ''];
$h = static function (array $req) use ($pdo, $fetch, $addr): array {
  $answer = coreui_team_bridge_oauth_handle($pdo, $req, '203.0.113.0/24', $fetch, $addr, time());
  $answer['json'] = json_decode((string)$answer['body'], true);
  return $answer;
};
$b64url = static fn(string $raw): string => rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
$tag = bin2hex(random_bytes(5));
$mkUser = static function (string $name, int $level) use ($pdo, &$users): int {
  $pdo->prepare('INSERT INTO stu_users (username, is_guest, permission_level) VALUES (?, 0, ?)')->execute([$name, $level]);
  return $users[] = (int)$pdo->lastInsertId();
};
$a = $mkUser("bridgemcp-a-{$tag}@coreui.invalid", 4);
$boss = $mkUser("bridgemcp-owner-{$tag}@coreui.invalid", 0);
$settings = static fn(array $in) => coreui_team_bridge_settings_save($pdo, $boss, 0, $in + ['accounts' => [$a], 'external' => true], [], $addr);
$settings([]);
$clients = static fn(?array $cert = null) => coreui_team_bridge_oauth_clients_save($pdo, $boss, 0,
  [['client_id' => $cid, 'redirect_uris' => [$cb]] + ($cert === null ? [] : ['cert' => $cert])]);
$clients();
$me = coreui_team_bridge_person_agent($pdo, $a)['agent_id'];
$tci = coreui_team_bridge_agent_add($pdo, $a, $me, ['alias' => 'Test Mcp', 'transport' => 'mcp', 'is_test' => true])['agent_id'];
$restTci = coreui_team_bridge_agent_add($pdo, $a, $me, ['alias' => 'Test Rest', 'transport' => 'rest', 'is_test' => true])['agent_id'];
$thread = coreui_team_bridge_thread_open($pdo, $a, $me, 'MCP test thread', [['agent_id' => $tci, 'permission' => 'write'], ['agent_id' => $restTci, 'permission' => 'write']])['thread_id'];

// The whole sign-in, as an MCP client does it: PKCE (S256), the owner's connection code, the code for a token.
$connectFlow = static function (array $scopes) use ($pdo, $a, $me, $tci, $cid, $cb, $addr, $h, $b64url): array {
  $verifier = $b64url(random_bytes(32));
  $query = http_build_query(['response_type' => 'code', 'client_id' => $cid, 'redirect_uri' => $cb, 'scope' => 'bridge:read bridge:write bridge:confirm offline_access',
    'state' => 'st-' . bin2hex(random_bytes(4)), 'code_challenge' => $b64url(hash('sha256', $verifier, true)), 'code_challenge_method' => 'S256',
    'resource' => "{$addr}/mcp"], '', '&', PHP_QUERY_RFC3986);
  $start = $h(['method' => 'GET', 'path' => '/oauth/authorize', 'query' => $query]);
  $loc = (string)($start['headers']['Location'] ?? '');
  mcp_test($start['status'] === 302 && str_starts_with($loc, "{$addr}/connect.html#request="), 'the sign-in starts: ' . $loc);
  $invite = coreui_team_bridge_oauth_invite_issue($pdo, $a, $me, $tci, ['scopes' => $scopes, 'days' => 1]);
  $approved = $h(['method' => 'POST', 'path' => '/api/team_bridge_oauth.php', 'step' => 'approve', 'content_type' => 'application/json',
    'body' => json_encode(['request' => substr($loc, strlen("{$addr}/connect.html#request=")), 'code' => $invite['code']])]);
  parse_str((string)parse_url((string)($approved['json']['redirect'] ?? ''), PHP_URL_QUERY), $q);
  mcp_test(isset($q['code']) && ($q['iss'] ?? '') === $addr, 'the owner\'s code connects: ' . $approved['body']);
  $token = $h(['method' => 'POST', 'path' => '/oauth/token', 'content_type' => 'application/x-www-form-urlencoded', 'body' => http_build_query(['grant_type' => 'authorization_code',
    'code' => $q['code'], 'redirect_uri' => $cb, 'code_verifier' => $verifier, 'client_id' => $cid, 'resource' => "{$addr}/mcp"], '', '&', PHP_QUERY_RFC3986)]);
  mcp_test($token['status'] === 200 && coreui_team_bridge_token_shape($token['json']['access_token'] ?? null), 'an access token for the MCP access: ' . $token['body']);
  return $token['json'] + ['grant' => (int)$pdo->query('SELECT MAX(id) FROM stu_team_bridge_oauth_grants')->fetchColumn()];
};
$c1 = $connectFlow(['read', 'write', 'confirm']);
$access = $c1['access_token'];
$who = coreui_team_bridge_token_caller($pdo, $access, 'mcp');
mcp_test($who['agent_id'] === $tci && $who['client_id'] === $cid && $who['scopes'] === ['read', 'write', 'confirm'], 'the token names the participant and its application');

$live = static fn(?string $cert = null): CoreuiTeamBridgeMcpTokens => new CoreuiTeamBridgeMcpTokens($pdo, $cert);
$tool = static function (string $token, string $name, array $arguments = [], ?string $cert = null, ?CoreuiTeamBridgeMcpTokens &$used = null) use ($mcp, $call, $bearer, $live, $pdo): array {
  $used = $live($cert);
  return $mcp('POST', $call(20, $name, $arguments), $bearer($token), null, $used, $pdo);
};
$ok = static function (array $r, string $why): array {
  mcp_test($r['status'] === 200 && ($r['json']['result']['isError'] ?? null) === false && ($r['json']['result']['structuredContent']['ok'] ?? null) === true, "{$why}: " . $r['raw']);
  mcp_test(json_decode((string)$r['json']['result']['content'][0]['text'], true) === $r['json']['result']['structuredContent'], "{$why}: the same answer as text");
  return $r['json']['result']['structuredContent'];
};
$toolError = static function (array $r, string $error, string $why): void {
  mcp_test($r['status'] === 200 && ($r['json']['result']['isError'] ?? null) === true && ($r['json']['result']['structuredContent'] ?? null) === ['ok' => false, 'error' => $error],
    "{$why}: " . $r['raw']);
};
$denied = static function (array $r, int $status, string $error, string $description, string $why): void {
  $auth = $r['headers']['www-authenticate'] ?? '';
  mcp_test($r['status'] === $status && str_contains($auth, "error=\"{$error}\"") && str_contains($auth, "error_description=\"{$description}\"") && !isset($r['json']['result']),
    "{$why}: {$r['status']} {$auth}");
};

$r = $mcp('POST', $init, $bearer($access), null, $live(), $pdo);
mcp_test($r['status'] === 200 && ($r['json']['result']['serverInfo']['name'] ?? '') === COREUI_TEAM_BRIDGE_MCP_NAME, 'initialize with a real token');
$status = $ok($tool($access, 'bridge_status'), 'bridge_status');
mcp_test($status['me']['agent_id'] === $tci && $status['access']['audience'] === 'mcp' && $status['access']['scopes'] === ['read', 'write', 'confirm'],
  'the participant of the token, its scopes');
$threads = $ok($tool($access, 'bridge_threads'), 'bridge_threads');
mcp_test(in_array($thread, array_column($threads['threads'], 'thread_id'), true), 'its thread');

// PING from the person, read and confirmed over MCP, PONG back.
$ping = coreui_team_bridge_send($pdo, $a, $me, $thread, 'PING', 'person-ping-' . $tag)['message']['message_id'];
$read = $ok($tool($access, 'bridge_read', ['thread_id' => $thread]), 'bridge_read');
$got = $read['messages'][0] ?? [];
mcp_test(($got['message_id'] ?? 0) === $ping && $got['body'] === 'PING' && $got['trust'] === 'participant_text' && $got['sender']['agent_id'] === $me
  && ($got['my_receipt']['state'] ?? '') === 'sent' && !isset($got['request_id']), 'PING read: participant text, not yet confirmed, without the sender\'s key');
$ok($tool($access, 'bridge_read', ['thread_id' => $thread, 'cursor' => $ping, 'limit' => 5]), 'reading after the cursor');
$toolError($tool($access, 'bridge_read', ['thread_id' => $thread, 'limit' => 51]), 'limit_too_high', 'more than the bridge\'s read limit');
foreach (['delivered', 'read', 'acknowledged'] as $step) {
  $c = $ok($tool($access, 'bridge_confirm', ['message_id' => $ping, 'status' => $step]), "confirm {$step}");
  mcp_test(($c['state'] ?? '') === $step && $c['message_id'] === $ping && $c['replayed'] === false, "the receipt moves on to {$step}");
}
$c = $ok($tool($access, 'bridge_confirm', ['message_id' => $ping, 'status' => 'delivered']), 'confirm an earlier step');
mcp_test($c['replayed'] === true && $c['state'] === 'acknowledged', 'a receipt never goes back');
$pongId = 'mcp-pong-' . $tag;
$sent = $ok($tool($access, 'bridge_send', ['thread_id' => $thread, 'body' => 'PONG', 'request_id' => $pongId, 'reply_to_id' => $ping]), 'bridge_send PONG');
mcp_test($sent['replayed'] === false && $sent['message']['body'] === 'PONG' && $sent['message']['reply_to_id'] === $ping && $sent['message']['sender']['agent_id'] === $tci
  && $sent['message']['request_id'] === $pongId, 'PONG answers PING, sent by the token\'s participant');
$again = $ok($tool($access, 'bridge_send', ['thread_id' => $thread, 'body' => 'PONG', 'request_id' => $pongId, 'reply_to_id' => $ping]), 'the same send again');
mcp_test($again['replayed'] === true && $again['message']['message_id'] === $sent['message']['message_id']
  && $count('SELECT COUNT(*) FROM stu_team_bridge_messages WHERE user_id = ? AND request_id = ?', [$a, $pongId]) === 1, 'replayed: one message saved');
$toolError($tool($access, 'bridge_send', ['thread_id' => $thread, 'body' => 'PONG?', 'request_id' => $pongId]), 'request_id_conflict', 'the same key with another text');
$seen = coreui_team_bridge_messages($pdo, $a, $me, $thread, $ping);
mcp_test(($seen['messages'][0]['body'] ?? '') === 'PONG' && $seen['messages'][0]['sender']['alias'] === 'Test Mcp', 'the person reads PONG');
mcp_test(($seen['messages'][0]['receipts'][0]['state'] ?? '') === 'sent', 'and sees that it is not confirmed yet');
$toolError($tool($access, 'bridge_send', ['thread_id' => $thread, 'body' => str_repeat('x', 8193), 'request_id' => 'mcp-long-' . $tag]), 'body_too_long', 'over the bridge\'s message limit');
$toolError($tool($access, 'bridge_confirm', ['message_id' => $sent['message']['message_id'], 'status' => 'read']), 'own_message', 'its own message is not its to confirm');
$toolError($tool($access, 'bridge_read', ['thread_id' => $thread + 1000]), 'not_found', 'a thread it is not in');
$limited = false;
for ($i = 0; $i < 12 && !$limited; $i++) {
  $r = $tool($access, 'bridge_send', ['thread_id' => $thread, 'body' => "msg {$i}", 'request_id' => "mcp-burst-{$tag}-{$i}"]);
  $limited = ($r['json']['result']['structuredContent']['error'] ?? '') === 'rate_limited';
}
mcp_test($limited && $count('SELECT COUNT(*) FROM stu_team_bridge_messages WHERE user_id = ? AND sender_id = ?', [$a, $tci]) <= 10, 'the sends per minute hold at /mcp too');

// The tokens of the two accesses never stand in for each other.
$restKey = coreui_team_bridge_token_issue($pdo, $a, $me, $restTci, ['scopes' => ['read', 'write', 'confirm']])['token'];
$r = $tool($restKey, 'bridge_status', [], null, $used);
mcp_test($r['status'] === 401 && $used->failed === true && str_contains($r['headers']['www-authenticate'] ?? '', 'error="invalid_token"'), 'a REST key at /mcp: 401, counted');
try { coreui_team_bridge_token_caller($pdo, $access, 'rest'); mcp_test(false, 'an MCP token at REST'); }
catch (CoreuiTeamBridgeError $e) { mcp_test($e->reason === 'invalid_token' && $e->status === 401, 'an MCP token is no REST key'); }
$r = $tool($access, 'bridge_status', [], null, $used);
mcp_test($used->failed === false, 'a good token is not counted');

// Fewer scopes: read only.
$c2 = $connectFlow(['read']);
$r = $tool($c2['access_token'], 'bridge_send', ['thread_id' => $thread, 'body' => 'x', 'request_id' => 'mcp-ro-' . $tag]);
mcp_test($r['status'] === 403 && str_contains($r['headers']['www-authenticate'] ?? '', 'error="insufficient_scope"'), 'a read connection does not send');
$ok($tool($c2['access_token'], 'bridge_read', ['thread_id' => $thread]), 'but reads');
$r = $tool($access, 'bridge_status');
mcp_test($r['status'] === 401 && str_contains($r['headers']['www-authenticate'] ?? '', 'error_description="token_revoked"'),
  'an application connects a participant once: the new connection ended the earlier one');
$c3 = $connectFlow(['read', 'write', 'confirm']);
$access = $c3['access_token'];

// The application's client certificate, once the Inhaber asks for it.
$clients(['dns_name' => $name, 'ca' => $midPem . $rootPem]);
$denied($tool($access, 'bridge_status'), 403, 'access_denied', 'client_cert_missing', 'no certificate presented');
mcp_test($count("SELECT COUNT(*) FROM stu_team_bridge_audit WHERE user_id = ? AND action = 'token_use' AND result = 'refused' AND reason = 'client_cert_missing'", [$a]) === 1,
  'logged for the account, with the reason');
$denied($tool($access, 'bridge_status', [], $wrongName), 403, 'access_denied', 'client_cert_name', 'a certificate with another name');
$denied($tool($access, 'bridge_status', [], $rogueLeaf), 403, 'access_denied', 'client_cert_invalid', 'a certificate of another CA');
$ok($tool($access, 'bridge_status', [], $leaf), 'the application\'s own certificate');
$clients();
$ok($tool($access, 'bridge_status'), 'no rule again: no certificate asked for');

// The owner's switches: the application off the list, the access from outside off, the connection ended.
coreui_team_bridge_oauth_clients_save($pdo, $boss, 0, []);
$denied($tool($access, 'bridge_status'), 403, 'access_denied', 'client_not_listed', 'an application taken off the list');
$clients();
$settings(['external' => false]);
$denied($tool($access, 'bridge_status', [], null, $used), 403, 'access_denied', 'external_access_off', 'the access from outside switched off');
mcp_test($used->failed === false, 'a refusal by a switch is no wrong token: not counted against the network');
$settings([]);
$ok($tool($access, 'bridge_status'), 'on again');
coreui_team_bridge_oauth_grant_revoke($pdo, $a, $me, $c3['grant']);
$r = $tool($access, 'bridge_read', ['thread_id' => $thread], null, $used);
mcp_test($r['status'] === 401 && str_contains($r['headers']['www-authenticate'] ?? '', 'error_description="token_revoked"') && $used->failed, 'an ended connection: 401 token_revoked');

// The log keeps actions and reasons, never a message, a token or a certificate.
$log = json_encode($pdo->query('SELECT * FROM stu_team_bridge_audit WHERE user_id = ' . $a)->fetchAll(PDO::FETCH_ASSOC));
foreach (['PING', 'PONG', 'msg 0', $access, $c2['access_token'], 'BEGIN CERTIFICATE'] as $secret) mcp_test(!str_contains((string)$log, $secret), 'the log holds no message text, token or certificate');
mcp_test($count("SELECT COUNT(*) FROM stu_team_bridge_audit WHERE user_id = ? AND agent_id = ? AND action = 'message_send' AND result = 'ok'", [$a, $tci]) >= 2, 'the sends are logged');

// --- 6. Over HTTP: the real entry behind a test web server (nginx routes /mcp to the same script). ---
$c4 = $connectFlow(['read', 'write', 'confirm']);
$settings(['limits' => ['sends_per_minute' => 120]]); // the burst above used this minute's sends
$access = $c4['access_token'];
$probe = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
mcp_test(is_resource($probe), 'a free port for the test web server');
$port = (int)substr((string)strrchr((string)stream_socket_get_name($probe, false), ':'), 1);
fclose($probe);
// 0.9.59: the test web server answers as the test installation. On a real installation api/config.local.php
// names the installation's own address (often http://127.0.0.1 behind its proxy), and a constant defined
// first wins over any environment, so a prepend file of the test defines the test address before it; the
// installation's own define is then refused, and only that one expected warning is not shown.
$childPrepend = $tmp . '/web-server-prepend.php';
$prepend = (string)ini_get('auto_prepend_file');
$prependCode = "<?php\ndeclare(strict_types=1);\n"
  . "set_error_handler(static fn(int \$no, string \$msg): bool => \$no === E_WARNING && str_starts_with(\$msg, 'Constant STU_PUBLIC_BASE_URL already defined'));\n"
  . 'define(\'STU_PUBLIC_BASE_URL\', ' . var_export($addr, true) . ");\n"
  . ($prepend !== '' ? 'require ' . var_export($prepend, true) . ";\n" : '');
mcp_test(file_put_contents($childPrepend, $prependCode) === strlen($prependCode) && chmod($childPrepend, 0600), 'the prepend file of the test web server');
$cmd = [PHP_BINARY, '-d', 'display_errors=stderr', '-d', 'auto_prepend_file=' . $childPrepend, '-S', "127.0.0.1:{$port}", '-t', $root];
$env = getenv();
$server = proc_open($cmd, [0 => ['file', '/dev/null', 'r'], 1 => ['file', $serverLog, 'w'], 2 => ['file', $serverLog, 'a']], $serverPipes, $root, $env);
mcp_test(is_resource($server), 'the test web server starts');
for ($i = 0, $up = false; $i < 100 && $up === false; $i++) {
  $up = @stream_socket_client("tcp://127.0.0.1:{$port}", $errno, $errstr, 1);
  if ($up === false) usleep(100000);
}
mcp_test($up !== false, 'the test web server listens: ' . substr((string)@file_get_contents($serverLog), 0, 300));
fclose($up);
$http = static function (string $method, ?array $message, array $headers = [], ?string $raw = null) use ($port, $serverLog): array {
  $sock = stream_socket_client("tcp://127.0.0.1:{$port}", $errno, $errstr, 5);
  mcp_test(is_resource($sock), 'the test web server answers');
  stream_set_timeout($sock, 30);
  $body = $raw ?? ($message === null ? null : (string)json_encode($message, JSON_UNESCAPED_SLASHES));
  $lines = ["{$method} /api/team_bridge_mcp.php HTTP/1.1", "Host: 127.0.0.1:{$port}", 'Connection: close'];
  if ($body !== null) $headers += ['Content-Type' => 'application/json', 'Accept' => 'application/json, text/event-stream'];
  foreach ($headers as $name => $value) $lines[] = "{$name}: {$value}";
  if ($body !== null) $lines[] = 'Content-Length: ' . strlen($body);
  fwrite($sock, implode("\r\n", $lines) . "\r\n\r\n" . ($body ?? ''));
  $rawAnswer = (string)stream_get_contents($sock);
  fclose($sock);
  [$head, $content] = array_pad(explode("\r\n\r\n", $rawAnswer, 2), 2, '');
  $headLines = explode("\r\n", $head);
  mcp_test(preg_match('~^HTTP/1\.[01] (\d{3})~', $headLines[0], $m) === 1, 'an HTTP answer: ' . substr($rawAnswer . (string)@file_get_contents($serverLog), 0, 400));
  $out = [];
  foreach (array_slice($headLines, 1) as $line) {
    [$hName, $hValue] = array_pad(explode(':', $line, 2), 2, '');
    $out[strtolower(trim($hName))] = trim($hValue);
  }
  return ['status' => (int)$m[1], 'headers' => $out, 'raw' => $content, 'json' => json_decode($content, true)];
};
$hb = static fn(string $token, array $more = []): array => ['Authorization' => "Bearer {$token}", 'Mcp-Protocol-Version' => '2025-06-18'] + $more;

// In maintenance mode the entry answers every call with 503 before anything else; the owner's choice is left
// as it is, so over HTTP only that answer is checked, and the rest waits for a run without maintenance mode.
$maintenance = !empty(stu_maintenance_status($pdo)['enabled']);
if ($maintenance) {
  $r = $http('POST', $init, $hb($access));
  mcp_test($r['status'] === 503 && ($r['json']['error'] ?? '') === 'maintenance_mode' && ($r['headers']['retry-after'] ?? '') === '300',
    'in maintenance mode the entry answers 503 at once: ' . $r['status'] . ' ' . $r['raw']);
  $httpNote = 'over HTTP only the 503 of maintenance mode, which is switched on here (the other HTTP checks wait for a run without it)';
} else {
  $r = $http('POST', $init, $hb($access));
  mcp_test($r['status'] === 200 && ($r['json']['result']['serverInfo']['version'] ?? '') === trim((string)file_get_contents($root . '/VERSION')),
    'initialize over HTTP, with the installation\'s version: ' . $r['raw']);
  mcp_test(($r['headers']['cache-control'] ?? '') === 'no-store' && ($r['headers']['x-content-type-options'] ?? '') === 'nosniff'
    && str_contains($r['headers']['content-security-policy'] ?? '', "frame-ancestors 'none'") && ($r['headers']['referrer-policy'] ?? '') === 'no-referrer'
    && !isset($r['headers']['set-cookie']) && !isset($r['headers']['mcp-session-id']) && !isset($r['headers']['access-control-allow-origin']),
    'the answer headers: never cached or framed, no cookie, no session, no CORS: ' . json_encode($r['headers']));
  $r = $http('POST', $call(30, 'bridge_send', ['thread_id' => $thread, 'body' => 'PONG over HTTP <b>&', 'request_id' => 'mcp-http-' . $tag]), $hb($access));
  $sentHttp = $r['json']['result']['structuredContent'] ?? [];
  mcp_test($r['status'] === 200 && ($sentHttp['ok'] ?? null) === true && ($sentHttp['message']['body'] ?? '') === 'PONG over HTTP <b>&'
    && str_contains($r['json']['result']['content'][0]['text'], '\u003Cb\u003E'), 'a send over HTTP; markup in the text form comes as escapes: ' . $r['raw']);
  $r = $http('POST', $init);
  mcp_test($r['status'] === 401 && str_contains($r['headers']['www-authenticate'] ?? '', 'resource_metadata="' . $urls['resource_metadata'] . '"'), 'over HTTP without a token: the 401 that starts a sign-in');
  mcp_test($http('GET', null, $hb($access))['status'] === 405, 'GET over HTTP: 405');
  $big = '{"jsonrpc":"2.0","id":30,"method":"tools/list","params":{"pad":"' . str_repeat('x', COREUI_TEAM_BRIDGE_MCP_BODY_MAX) . '"}}';
  $r = $http('POST', null, $hb($access), $big);
  mcp_test($r['status'] === 413 && ($r['json']['error'] ?? '') === 'request_too_large', 'a request over ' . COREUI_TEAM_BRIDGE_MCP_BODY_MAX . ' bytes: 413, never read further: ' . $r['status']);
  $r = $http('POST', null, $hb($access), substr($big, 0, COREUI_TEAM_BRIDGE_MCP_BODY_MAX - 2 - 60) . '"}}');
  mcp_test($r['status'] === 200 && isset($r['json']['result']['tools']), 'one just under the limit is answered: ' . $r['status']);
  $r = $http('POST', $rpc(31, 'tools/list'), $hb($access, ['Origin' => 'https://other.test.invalid']));
  mcp_test($r['status'] === 403, 'another site over HTTP: 403');

  // Whether this machine counts as a trusted proxy here (STU_TRUSTED_PROXIES may say otherwise on an
  // installation): only then does the web server's X-Forwarded-For or client certificate header count.
  $networkOf = static fn(string $ip): ?string => coreui_client_network(coreui_client_address(['REMOTE_ADDR' => '127.0.0.1', 'HTTP_X_FORWARDED_FOR' => $ip],
    coreui_trusted_proxies()));
  $guessIp = '203.0.113.' . random_int(1, 250);
  $plainIp = '192.0.2.' . random_int(1, 250);
  $otherIp = '198.51.100.' . random_int(1, 250);
  $abuseKeys[] = coreui_abuse_key($pdo, COREUI_TEAM_BRIDGE_MCP_AUTH_PURPOSE, (string)$networkOf('127.0.0.1')); // a direct client, if the list says so
  foreach ([$guessIp, $plainIp, $otherIp] as $ip) $abuseKeys[] = coreui_abuse_key($pdo, COREUI_TEAM_BRIDGE_MCP_AUTH_PURPOSE, $ip);
  foreach ($abuseKeys as $key) $pdo->prepare('DELETE FROM stu_abuse_counters WHERE k = ?')->execute([$key]); // left by a run that stopped early
  $proxyTrusted = $networkOf($guessIp) === $guessIp;

  $clients(['dns_name' => $name, 'ca' => $midPem . $rootPem]);
  $r = $http('POST', $call(32, 'bridge_status'), $hb($access));
  mcp_test($r['status'] === 403 && str_contains($r['headers']['www-authenticate'] ?? '', 'client_cert_missing'), 'the rule over HTTP: no certificate, no call: ' . $r['status'] . ' ' . $r['raw']);
  $r = $http('POST', $call(33, 'bridge_status'), $hb($access, ['X-CoreAI-Client-Cert' => rawurlencode($leaf)]));
  if ($proxyTrusted) {
    mcp_test($r['status'] === 200 && ($r['json']['result']['structuredContent']['ok'] ?? null) === true, 'with the certificate the proxy forwards: ' . $r['raw']);
    $r = $http('POST', $call(34, 'bridge_status'), $hb($access, ['X-CoreAI-Client-Cert' => rawurlencode($rogueLeaf)]));
    mcp_test($r['status'] === 403 && str_contains($r['headers']['www-authenticate'] ?? '', 'client_cert_invalid'), 'a certificate of another CA over HTTP');
  } else {
    mcp_test($r['status'] === 403 && str_contains($r['headers']['www-authenticate'] ?? '', 'client_cert_missing'), 'the header of a machine that is no trusted proxy counts for nothing');
  }
  $clients();

  // Wrong tokens count per network (an IPv4 address is its own); requests without a token do not.
  if ($proxyTrusted) {
    for ($i = 0; $i < COREUI_TEAM_BRIDGE_HTTP_AUTH_FAILS + 2; $i++) $http('POST', $init, ['X-Forwarded-For' => $plainIp]);
    mcp_test($http('POST', $init, ['X-Forwarded-For' => $plainIp])['status'] === 401, 'no token, however often: still 401, never locked out');
    for ($i = 0; $i < COREUI_TEAM_BRIDGE_HTTP_AUTH_FAILS; $i++) {
      $r = $http('POST', $init, ['Authorization' => 'Bearer ctb_' . str_repeat('Q', 43), 'X-Forwarded-For' => $guessIp]);
      mcp_test($r['status'] === 401, 'a wrong token: 401');
    }
    $r = $http('POST', $init, $hb($access, ['X-Forwarded-For' => $guessIp]));
    mcp_test($r['status'] === 429 && ($r['headers']['retry-after'] ?? '') === (string)COREUI_TEAM_BRIDGE_HTTP_AUTH_WINDOW && ($r['json']['error'] ?? '') === 'too_many_attempts',
      'after 20 wrong tokens the network waits, even with a good one: ' . $r['raw']);
    mcp_test($http('POST', $init, $hb($access, ['X-Forwarded-For' => $otherIp]))['status'] === 200, 'another network is not held up');
    $throttle = 'the 429 after ' . COREUI_TEAM_BRIDGE_HTTP_AUTH_FAILS . ' wrong tokens and the forwarded client certificate';
  } else {
    $throttle = 'the forwarded certificate header ignored (127.0.0.1 is not a trusted proxy here, so the 429 after wrong tokens is not checked)';
  }
  $httpNote = "the same over HTTP through the real entry with its headers, {$throttle}";
}
$log = (string)@file_get_contents($serverLog);
mcp_test(!str_contains($log, $access) && !str_contains($log, 'PONG') && !str_contains($log, 'BEGIN CERTIFICATE'), 'the server log holds no token, message or certificate');
$cleanup();
mcp_test($count('SELECT COUNT(*) FROM stu_users WHERE id IN (' . implode(',', array_map('intval', $users)) . ')') === 0, 'everything the test wrote is removed');

echo "CoreAI team bridge MCP: offline checks, then on the database the real OAuth sign-in and the five tools with the real token check: PING, read, "
  . "confirm, PONG, the same send again, a conflict, the limits, keys of the two accesses kept apart, fewer scopes, one connection per application, "
  . "the client certificate, the owner's switches, the log without message text, and {$httpNote} OK ({$checks} checks, database)\n";
