<?php
declare(strict_types=1);
// CoreAI 0.9.57: the team bridge's OAuth 2.1 sign-in for an MCP client (api/team_bridge_oauth_store.php,
// api/team_bridge_oauth_server.php, api/team_bridge_oauth.php, migration 074, third_party/).
//   php scripts/team-bridge-oauth-selftest.php
// Offline: the addresses and both metadata documents, strict parameters, scopes, the owner's client list,
// the client's metadata document (client_id, callbacks, no secret, the signing method and keys), a signing
// key from a key set, connection codes, the sealed connect request, and the source: no browser session, no
// shared secret, S256 only, the issuer on every way back, the web server's routes.
// With a database (api/config.local.php, or COREUI_SELFTEST_DB=1 with COREUI_DB_* set): synthetic test
// participants and a synthetic client only (its documents come from a stand-in for the network, signed with
// a key made for this run), inside a transaction that is rolled back: the whole sign-in from the start to
// the access token and its refresh, and every refusal: plain PKCE, a wrong or missing resource, an unknown
// client or callback (also one only the owner's list names), a used or expired connection code, a code of
// another client, a code or refresh token used twice (the connection ends), a wrong verifier, a missing,
// reused, foreign or badly signed client assertion, the access from outside switched off, the pause, a
// switched-off participant, the owner disconnecting, the end of a connection, fewer scopes, wrong codes, the
// log without secrets, and the deletion with the account. No real client, no outside network, no Core.
if (PHP_SAPI !== 'cli') exit(1);
$root = dirname(__DIR__);
require_once $root . '/api/team_bridge_oauth_server.php';

use Lcobucci\JWT\Configuration;
use Lcobucci\JWT\Signer\Key\InMemory;
use Lcobucci\JWT\Signer\Rsa\Sha256 as Rs256;

function oauth_test(bool $ok, string $why): void {
  if (!$ok) { fwrite(STDERR, "Team bridge OAuth FAIL: {$why}\n"); exit(1); }
}

function oauth_refused(callable $fn, string $error, string $why): void {
  try {
    $fn();
  } catch (CoreuiTeamBridgeOauthError $e) {
    oauth_test($e->error === $error, "{$why}: got {$e->error} ({$e->hint}), wanted {$error}");
    return;
  } catch (CoreuiTeamBridgeError $e) {
    oauth_test($e->reason === $error, "{$why}: got {$e->reason}, wanted {$error}");
    return;
  }
  oauth_test(false, "{$why}: accepted, wanted {$error}");
}

function oauth_b64url(string $raw): string {
  return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
}

/** A key pair for a synthetic client: [private PEM, public PEM, the public key as a JWK]. */
function oauth_rsa(int $bits = 2048, string $kid = 'test-key-1'): array {
  $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => $bits]);
  openssl_pkey_export($key, $private);
  $details = openssl_pkey_get_details($key);
  return [$private, $details['key'], ['kty' => 'RSA', 'kid' => $kid, 'use' => 'sig', 'alg' => 'RS256',
    'n' => oauth_b64url($details['rsa']['n']), 'e' => oauth_b64url($details['rsa']['e'])]];
}

/** A client assertion (RFC 7523) signed with $private. $claims replaces or removes (null) single claims. */
function oauth_assertion(string $private, string $public, string $clientId, string $aud, int $now, array $claims = [], string $kid = 'test-key-1'): string {
  $config = Configuration::forAsymmetricSigner(new Rs256(), InMemory::plainText($private), InMemory::plainText($public));
  $b = $config->builder();
  $at = new DateTimeImmutable('@' . $now);
  $b = $b->withHeader('kid', $kid)->issuedBy($claims['iss'] ?? $clientId)->relatedTo($claims['sub'] ?? $clientId)->permittedFor($claims['aud'] ?? $aud)
    ->issuedAt($at)->canOnlyBeUsedAfter($at);
  if (!array_key_exists('jti', $claims) || $claims['jti'] !== null) $b = $b->identifiedBy($claims['jti'] ?? bin2hex(random_bytes(12)));
  if (!array_key_exists('exp', $claims) || $claims['exp'] !== null) $b = $b->expiresAt(new DateTimeImmutable('@' . ($claims['exp'] ?? $now + 300)));
  return $b->getToken($config->signer(), $config->signingKey())->toString();
}

// --- 1. Addresses and metadata. ---
$addr = 'https://bridge.test.invalid';
$urls = coreui_team_bridge_oauth_urls($addr);
oauth_test($urls !== null && $urls['issuer'] === $addr && $urls['authorize'] === "{$addr}/oauth/authorize" && $urls['token'] === "{$addr}/oauth/token"
  && $urls['resource'] === "{$addr}/mcp" && $urls['resource_metadata'] === "{$addr}/.well-known/oauth-protected-resource/mcp"
  && $urls['connect'] === "{$addr}/connect.html", 'the addresses of the sign-in');
foreach (['http://bridge.test.invalid', 'https://bridge.test.invalid/coreai', 'https://bridge.test.invalid/?x=1', 'https://user@bridge.test.invalid', '', 'bridge.test.invalid'] as $bad) {
  oauth_test(coreui_team_bridge_oauth_urls($bad) === null, 'no sign-in without an HTTPS address at the root: ' . $bad);
}
oauth_test(coreui_team_bridge_oauth_issuer('https://bridge.test.invalid/') === $addr, 'a trailing slash is not a path');
$meta = coreui_team_bridge_oauth_metadata($urls);
oauth_test($meta['issuer'] === $addr && $meta['code_challenge_methods_supported'] === ['S256'] && $meta['response_types_supported'] === ['code']
  && $meta['grant_types_supported'] === ['authorization_code', 'refresh_token'] && $meta['token_endpoint_auth_methods_supported'] === ['private_key_jwt', 'none']
  && $meta['client_id_metadata_document_supported'] === true && $meta['authorization_response_iss_parameter_supported'] === true
  && in_array('offline_access', $meta['scopes_supported'], true) && !isset($meta['registration_endpoint']) && !isset($meta['jwks_uri']),
  'the authorization server metadata: S256 only, CIMD, iss in every answer, no registration, no shared secret');
oauth_test(!str_contains(json_encode($meta), 'client_secret') && !str_contains(json_encode($meta), 'plain'), 'neither client_secret nor plain PKCE is offered');
$prm = coreui_team_bridge_oauth_resource_metadata($urls);
oauth_test($prm['resource'] === "{$addr}/mcp" && $prm['authorization_servers'] === [$addr] && $prm['bearer_methods_supported'] === ['header'],
  'the protected resource metadata names the MCP access and the same issuer');

// --- 2. Strict parameters and scopes. ---
oauth_test(coreui_team_bridge_oauth_params('a=1&b=x%20y&c=') === ['a' => '1', 'b' => 'x y', 'c' => ''], 'a query read once');
foreach (['a=1&a=2', 'a[]=1', 'A=1', '=1', str_repeat('a=1&', 0) . implode('&', array_map(static fn($i) => 'p' . chr(97 + $i % 26) . str_repeat('x', intdiv($i, 26)) . '=1', range(0, 40))),
    'a=' . str_repeat('x', 4097), "a=%FF"] as $bad) {
  oauth_refused(static fn() => coreui_team_bridge_oauth_params($bad), 'invalid_request', 'refused parameters: ' . substr($bad, 0, 30));
}
oauth_test(coreui_team_bridge_oauth_redirect_url('https://c.test.invalid/cb', ['code' => 'x y', 'state' => null]) === 'https://c.test.invalid/cb?code=x%20y'
  && coreui_team_bridge_oauth_redirect_url('https://c.test.invalid/cb?k=1', ['code' => 'z']) === 'https://c.test.invalid/cb?k=1&code=z', 'a callback keeps its own query');
oauth_test(coreui_team_bridge_oauth_scope_list('bridge:read  offline_access') === ['bridge:read', 'offline_access'] && coreui_team_bridge_oauth_scope_list(null) === [], 'scopes');
oauth_refused(static fn() => coreui_team_bridge_oauth_scope_list('bridge:manage'), 'invalid_scope', 'an unknown scope');
oauth_refused(static fn() => coreui_team_bridge_oauth_scope_list('bridge:read bridge:read'), 'invalid_scope', 'a scope twice');
oauth_test(coreui_team_bridge_oauth_scope_grant(['bridge:write', 'bridge:read'], ['read', 'write', 'confirm'])
  === ['bridge' => ['read', 'write'], 'oauth' => ['bridge:read', 'bridge:write']], 'what is asked for and allowed, in order');
oauth_test(coreui_team_bridge_oauth_scope_grant([], ['read', 'confirm']) === ['bridge' => ['read', 'confirm'], 'oauth' => ['bridge:read', 'bridge:confirm']],
  'nothing asked for: what the code allows');
oauth_test(coreui_team_bridge_oauth_scope_grant(['bridge:read', 'bridge:write', 'offline_access'], ['read'])
  === ['bridge' => ['read'], 'oauth' => ['bridge:read', 'offline_access']], 'fewer than asked for, with a refresh token');
oauth_test(coreui_team_bridge_oauth_scope_grant(['bridge:write'], ['read']) === null && coreui_team_bridge_oauth_scope_grant(['offline_access'], ['read'])
  === ['bridge' => ['read'], 'oauth' => ['bridge:read', 'offline_access']], 'nothing allowed of what was asked for');

// --- 3. The owner's client list and the client's own document. ---
$cid = 'https://client.test.invalid/oauth/client.json';
$cb = 'https://client.test.invalid/oauth/callback';
oauth_test(coreui_team_bridge_oauth_clients_normalise([['client_id' => $cid, 'redirect_uris' => [$cb]]]) === [['client_id' => $cid, 'redirect_uris' => [$cb]]], 'a client on the list');
foreach ([
  'not a list' => ['client_id' => $cid], 'a field too many' => [['client_id' => $cid, 'redirect_uris' => [$cb], 'secret' => 'x']],
  'no path' => [['client_id' => 'https://client.test.invalid', 'redirect_uris' => [$cb]]], 'http' => [['client_id' => 'http://client.test.invalid/c.json', 'redirect_uris' => [$cb]]],
  'a query' => [['client_id' => $cid . '?v=1', 'redirect_uris' => [$cb]]], 'a fragment' => [['client_id' => $cid, 'redirect_uris' => [$cb . '#x']]],
  'no callback' => [['client_id' => $cid, 'redirect_uris' => []]], 'a callback twice' => [['client_id' => $cid, 'redirect_uris' => [$cb, $cb]]],
  'a client twice' => [['client_id' => $cid, 'redirect_uris' => [$cb]], ['client_id' => $cid, 'redirect_uris' => [$cb]]],
  'a space' => [['client_id' => " {$cid}", 'redirect_uris' => [$cb]]], 'a local address' => [['client_id' => 'https://127.0.0.1/c.json', 'redirect_uris' => [$cb]]],
  'five clients' => array_map(static fn($i) => ['client_id' => "https://c{$i}.test.invalid/c.json", 'redirect_uris' => [$cb]], range(1, 5)),
  'five callbacks' => [['client_id' => $cid, 'redirect_uris' => array_map(static fn($i) => "{$cb}{$i}", range(1, 5))]],
] as $why => $bad) {
  oauth_refused(static fn() => coreui_team_bridge_oauth_clients_normalise($bad), 'invalid_settings', "the client list refuses {$why}");
}
[$priv, $pub, $jwk] = oauth_rsa();
$jwksUri = 'https://client.test.invalid/oauth/jwks.json';
$doc = ['client_id' => $cid, 'client_name' => "Test\u{202E}Client\n One", 'redirect_uris' => [$cb, 'https://client.test.invalid/other'],
  'token_endpoint_auth_method' => 'private_key_jwt', 'token_endpoint_auth_methods_supported' => ['none', 'private_key_jwt'],
  'token_endpoint_auth_signing_alg' => 'RS256', 'jwks_uri' => $jwksUri, 'grant_types' => ['authorization_code', 'refresh_token'], 'response_types' => ['code']];
$checked = coreui_team_bridge_oauth_client_document($cid, $doc);
oauth_test($checked['auth_method'] === 'private_key_jwt' && $checked['jwks_uri'] === $jwksUri && $checked['client_name'] === 'Test Client One'
  && $checked['redirect_uris'] === [$cb, 'https://client.test.invalid/other'], 'a client that can sign must sign; its name without control or direction characters');
oauth_test(coreui_team_bridge_oauth_client_document($cid, ['token_endpoint_auth_method' => 'none'] + $doc)['auth_method'] === 'private_key_jwt',
  'the list of methods counts, not only the preferred one');
$pkceOnly = ['client_id' => $cid, 'client_name' => 'PKCE client', 'redirect_uris' => [$cb], 'token_endpoint_auth_method' => 'none'];
oauth_test(coreui_team_bridge_oauth_client_document($cid, $pkceOnly)['auth_method'] === 'none' && coreui_team_bridge_oauth_client_document($cid,
  array_diff_key($pkceOnly, ['token_endpoint_auth_method' => 1]))['auth_method'] === 'none', 'a client that cannot sign uses PKCE alone');
foreach ([
  'nothing' => null, 'another client_id' => ['client_id' => 'https://client.test.invalid/other.json'] + $doc,
  'a secret' => $doc + ['client_secret' => 'x'], 'a secret expiry' => $doc + ['client_secret_expires_at' => 0],
  'no name' => ['client_name' => "\u{200B} "] + $doc, 'no callbacks' => ['redirect_uris' => []] + $doc,
  'only shared secrets' => ['token_endpoint_auth_method' => 'client_secret_basic', 'token_endpoint_auth_methods_supported' => ['client_secret_post']] + $doc,
  'keys on another origin' => ['jwks_uri' => 'https://keys.test.invalid/jwks.json'] + $doc, 'another algorithm' => ['token_endpoint_auth_signing_alg' => 'HS256'] + $doc,
  'keys over http' => ['jwks_uri' => 'http://client.test.invalid/oauth/jwks.json'] + $doc, 'no key set' => array_diff_key($doc, ['jwks_uri' => 1]),
] as $why => $bad) {
  oauth_refused(static fn() => coreui_team_bridge_oauth_client_document($cid, $bad), 'invalid_client', "the client document is refused: {$why}");
}
$fetchOf = static fn(array $answers): Closure => static fn(string $url): array => $answers[$url] ?? ['status' => 404, 'type' => 'text/plain', 'body' => ''];
$json = static fn(array $data, string $type = 'application/json'): array => ['status' => 200, 'type' => $type, 'body' => json_encode($data, JSON_UNESCAPED_SLASHES)];
oauth_test(coreui_team_bridge_oauth_fetch_json($cid, $fetchOf([$cid => $json($doc, 'application/json; charset=utf-8')])) === $doc, 'the document fetched');
foreach (['a redirect' => ['status' => 302, 'type' => 'application/json', 'body' => '{}'], 'HTML' => ['status' => 200, 'type' => 'text/html', 'body' => '{}'],
    'a list' => ['status' => 200, 'type' => 'application/json', 'body' => '[1]'], 'broken JSON' => ['status' => 200, 'type' => 'application/json', 'body' => '{"a":'],
    'too large' => ['status' => 200, 'type' => 'application/json', 'body' => '{"a":"' . str_repeat('x', 40000) . '"}'],
    'nothing' => ['status' => 0, 'type' => '', 'body' => '']] as $why => $answer) {
  oauth_test(coreui_team_bridge_oauth_fetch_json($cid, $fetchOf([$cid => $answer])) === null, "no document from {$why}");
}
// The real fetch never leaves for a local address or another port, before any connection is made.
foreach (['https://127.0.0.1/c.json', 'https://localhost/c.json', 'https://10.0.0.8/c.json', 'https://[::1]/c.json', 'http://client.test.invalid/c.json',
    'https://client.test.invalid:8443/c.json', 'file:///etc/passwd'] as $bad) {
  oauth_test(coreui_team_bridge_oauth_http_get($bad)['status'] === 0, 'no request to ' . $bad);
}

// --- 4. A signing key from the client's key set. ---
$pem = coreui_team_bridge_oauth_jwk_pem($jwk);
oauth_test(is_string($pem) && openssl_pkey_get_details(openssl_pkey_get_public($pem))['key'] === $pub, 'the key from the key set is the client\'s public key');
openssl_sign('probe', $sig, $priv, OPENSSL_ALGO_SHA256);
oauth_test(openssl_verify('probe', $sig, $pem, OPENSSL_ALGO_SHA256) === 1, 'and checks the client\'s signature');
[, , $small] = oauth_rsa(1024);
foreach (['a short key' => $small, 'for encryption' => ['use' => 'enc'] + $jwk, 'another algorithm' => ['alg' => 'RS512'] + $jwk, 'an EC key' => ['kty' => 'EC'] + $jwk,
    'with its private part' => $jwk + ['d' => 'AQAB'], 'no modulus' => array_diff_key($jwk, ['n' => 1]), 'a broken modulus' => ['n' => 'a+b/c'] + $jwk] as $why => $bad) {
  oauth_test(coreui_team_bridge_oauth_jwk_pem($bad) === null, "no signing key: {$why}");
}

// --- 5. Connection codes and the sealed connect request. ---
$codes = [];
for ($i = 0; $i < 40; $i++) {
  $code = coreui_team_bridge_oauth_code_new();
  oauth_test(preg_match('/^[ABCDEFGHJKLMNPQRSTUVWXYZ23456789]{12}$/D', $code) === 1, 'a code of 12 characters without 0, 1, I and O');
  $codes[$code] = true;
}
oauth_test(count($codes) === 40, 'every code is different');
$shown = coreui_team_bridge_oauth_code_show($code);
oauth_test(preg_match('/^[A-Z2-9]{4}-[A-Z2-9]{4}-[A-Z2-9]{4}$/D', $shown) === 1 && coreui_team_bridge_oauth_code_read($shown) === $code
  && coreui_team_bridge_oauth_code_read(strtolower(str_replace('-', ' ', $shown))) === $code, 'a code as shown and as typed');
foreach (['', 'ABCD-EFGH-IJK1', 'ABCD-EFGH-JKL', str_repeat('A', 13), null, 12, str_repeat('A', 41)] as $bad) {
  oauth_test(coreui_team_bridge_oauth_code_read($bad) === null, 'not a code: ' . json_encode($bad));
}
oauth_test(coreui_team_bridge_oauth_code_hash($code) !== hash('sha256', $code) && strlen(coreui_team_bridge_oauth_code_hash($code)) === 64, 'a code is kept as its checksum');
oauth_test(preg_match('/^[0-9a-f]{32}$/D', coreui_team_bridge_oauth_subject_new()) === 1, 'a random subject');
$T = time();
$sealed = coreui_team_bridge_oauth_request_seal(['client_id' => $cid, 'state' => 'abc'], $T);
oauth_test(preg_match('/^[A-Za-z0-9_-]+$/D', $sealed) === 1 && !str_contains($sealed, 'client.test') && coreui_team_bridge_oauth_request_open($sealed, $T + 599)
  === ['client_id' => $cid, 'state' => 'abc'], 'the connect request is sealed and opens again');
oauth_refused(static fn() => coreui_team_bridge_oauth_request_open($sealed, $T + 601), 'request_expired', 'after ten minutes it has ended');
oauth_refused(static fn() => coreui_team_bridge_oauth_request_open(substr($sealed, 0, -2) . ($sealed[-2] === 'A' ? 'BB' : 'AA'), $T), 'invalid_request', 'a changed request');
oauth_refused(static fn() => coreui_team_bridge_oauth_request_open('a.b', $T), 'invalid_request', 'not a request');

// --- 6. The source: what may never be there. ---
$store = (string)file_get_contents($root . '/api/team_bridge_oauth_store.php');
$server = (string)file_get_contents($root . '/api/team_bridge_oauth_server.php');
$endpoint = (string)file_get_contents($root . '/api/team_bridge_oauth.php');
$tokens = (string)file_get_contents($root . '/api/team_bridge_tokens.php');
$migration = (string)file_get_contents($root . '/database/migrations/074_team_bridge_oauth.sql');
oauth_test(!preg_match('/stu_require_user_id|stu_current_user|\$_SESSION|session_start|stu_require_csrf/', $endpoint . $server . $store), 'no browser session on any OAuth path');
oauth_test(str_contains($server, "\$this->isConfidential = false;") && str_contains($server, 'return false; // never asked'), 'no client is confidential to the library; no shared secret ever matches');
oauth_test(str_contains($server, "if ((\$req['authorization'] ?? '') !== '') coreui_team_bridge_oauth_fail('invalid_client'")
  && str_contains($server, "if (isset(\$form['client_secret'])) coreui_team_bridge_oauth_fail('invalid_client'"), 'a Basic header or client_secret is refused');
oauth_test(str_contains($server, "(\$params['code_challenge_method'] ?? '') !== 'S256'"), 'S256 is checked before the library');
oauth_test(substr_count($server, 'coreui_team_bridge_oauth_with_iss(') === 5, 'the issuer is added on every way back to the client');
oauth_test(str_contains($server, 'public function toString(): string {') && !str_contains($server, 'convertToJWT') && !str_contains($server, '->getToken('),
  'the access token is a key of the bridge, not a signed token');
oauth_test(str_contains($endpoint, "if (\$cors) header('Access-Control-Allow-Origin: *');") && str_contains($endpoint, '$metadata = str_starts_with($path, \'/.well-known/\');'),
  'only the metadata may be read from another site');
oauth_test(str_contains($endpoint, "'foreign_origin'"), 'the connect page refuses a request from another site');
oauth_test(str_contains($tokens, "if (\$audience === 'mcp') {") && str_contains($tokens, "AND g.revoked_at IS NULL AND g.expires_at > NOW(3)"),
  'an access token works only while its connection lasts');
oauth_test(str_contains($tokens, "WHERE user_id = ? AND audience = 'rest'") && str_contains($tokens, "AND audience = 'rest' AND revoked_at IS NULL"),
  'the owner\'s key list and limit are the REST keys');
foreach (['code_sha256 CHAR(64)', 'UNIQUE KEY uq_team_bridge_oauth_invite_hash (code_sha256)', 'CHECK (grant_days BETWEEN 1 AND 7)',
    "COALESCE(revoked_reason, '') IN ('revoked', 'reuse')", "(kind = 'access' AND key_id IS NOT NULL)", 'REFERENCES stu_team_bridge_tokens(id) ON DELETE CASCADE',
    'REFERENCES stu_team_bridge_oauth_grants(id, user_id) ON DELETE CASCADE', 'REFERENCES stu_team_bridge_agents(id, user_id) ON DELETE CASCADE'] as $rule) {
  oauth_test(str_contains($migration, $rule), "migration 074: {$rule}");
}
oauth_test(!preg_match('/\b(code|token|secret|verifier|assertion)\s+(VARCHAR|TEXT|BLOB|CHAR)/i', $migration), 'migration 074 has no column for a code or token itself');
$routes = '^/(?:\.well-known/(?:oauth-authorization-server|oauth-protected-resource(?:/mcp)?)|oauth/(?:authorize|token))$';
foreach (['config/nginx.conf.template', 'config/runtime/nginx.conf.template'] as $nginx) {
  $conf = (string)file_get_contents($root . '/' . $nginx);
  $at = strpos($conf, 'location ~ ' . $routes . ' {');
  oauth_test($at !== false && $at < strpos($conf, 'location ~ /\. {'), "{$nginx}: the OAuth addresses go to PHP before hidden paths are refused");
  oauth_test(preg_match('#location ~ \^/\(\?:[a-z_|]*\|third_party\|[a-z_|]*\)\(\?:/\|\$\) \{\s*return 404;#', $conf) === 1, "{$nginx}: third_party/ is never served");
  oauth_test(str_contains($conf, '|team_bridge|team_bridge_oauth|') && str_contains($conf, '(?:app|connect|index|login|protocols|settings|team)\.html'),
    "{$nginx}: the endpoint and the connect page are let through");
  oauth_test(str_contains(substr($conf, $at, 900), 'fastcgi_param SCRIPT_FILENAME $document_root/api/team_bridge_oauth.php;'), "{$nginx}: one script answers all OAuth addresses");
}

$dbWanted = is_file($root . '/api/config.local.php') || getenv('COREUI_SELFTEST_DB') === '1';
if (!$dbWanted) {
  echo "CoreAI team bridge OAuth: addresses and metadata, strict parameters, scopes, the client list and document, signing keys, connection codes, "
    . "the sealed request, no session, no shared secret, S256 only, iss on every way back, web server routes OK (no database here)\n";
  exit(0);
}

// --- 7. On the database: everything inside one transaction that is rolled back. ---
require_once $root . '/api/config.php';
require_once $root . '/api/db.php';
require_once $root . '/api/helpers.php';
$pdo = stu_pdo();
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
stu_app_settings_install($pdo); // before the transaction: creating that table would commit it
oauth_test((bool)$pdo->query("SELECT version FROM stu_schema_migrations WHERE version='074_team_bridge_oauth'")->fetchColumn(), 'migration 074 applied');
coreui_abuse_secret($pdo, bin2hex(random_bytes(32)));
$count = static function (string $sql, array $params = []) use ($pdo): int {
  $st = $pdo->prepare($sql);
  $st->execute($params);
  return (int)$st->fetchColumn();
};
$docs = [$cid => $json($doc), $jwksUri => $json(['keys' => [$jwk]])];
$fetch = static function (string $url) use (&$docs): array {
  return $docs[$url] ?? ['status' => 404, 'type' => 'text/plain', 'body' => ''];
};
// The network the requests come from; each part of the test uses its own, so the limit on failed token
// requests (tested on its own below) does not stop a later part.
$net = '203.0.113.0/24';
$h = static function (array $req, ?int $now = null, ?string $network = null) use ($pdo, $fetch, $addr, &$net): array {
  $answer = coreui_team_bridge_oauth_handle($pdo, $req, $network ?? $net, $fetch, $addr, $now ?? time());
  $answer['json'] = json_decode((string)$answer['body'], true);
  return $answer;
};
$verifier = oauth_b64url(random_bytes(32));
$challenge = oauth_b64url(hash('sha256', $verifier, true));
$authorizeQuery = static fn(array $over = []): string => http_build_query(array_filter($over + ['response_type' => 'code', 'client_id' => $cid, 'redirect_uri' => $cb,
  'scope' => 'bridge:read bridge:write offline_access', 'state' => 'st-' . bin2hex(random_bytes(4)), 'code_challenge' => $challenge, 'code_challenge_method' => 'S256',
  'resource' => "{$addr}/mcp"], static fn($v) => $v !== null), '', '&', PHP_QUERY_RFC3986);
$authorize = static fn(array $over = []): array => $h(['method' => 'GET', 'path' => '/oauth/authorize', 'query' => $authorizeQuery($over)]);
$location = static fn(array $answer): string => (string)($answer['headers']['Location'] ?? '');
$handleOf = static function (array $answer) use ($location, $addr): string {
  $loc = $location($answer);
  oauth_test($answer['status'] === 302 && str_starts_with($loc, "{$addr}/connect.html#request="), 'on to the connect page: ' . $loc . ' ' . $answer['body']);
  return substr($loc, strlen("{$addr}/connect.html#request="));
};
$backTo = static function (string $loc) use ($cb): array {
  oauth_test(str_starts_with($loc, $cb . '?'), 'back to the client\'s callback: ' . $loc);
  parse_str((string)parse_url($loc, PHP_URL_QUERY), $q);
  return $q;
};
$connect = static fn(string $step, array $body, ?string $network = null): array => $h(['method' => 'POST', 'path' => '/api/team_bridge_oauth.php', 'step' => $step,
  'content_type' => 'application/json', 'body' => json_encode($body)], null, $network);
$assert = static fn(array $claims = [], ?int $now = null): string => oauth_assertion($priv, $pub, $cid, "{$addr}/oauth/token", $now ?? time(), $claims);
$tokenReq = static fn(array $form, array $extra = []): array => $h($extra + ['method' => 'POST', 'path' => '/oauth/token', 'content_type' => 'application/x-www-form-urlencoded',
  'body' => http_build_query(array_filter($form, static fn($v) => $v !== null), '', '&', PHP_QUERY_RFC3986)]);
$signed = static fn(array $form, array $claims = []): array => $form + ['client_id' => $cid,
  'client_assertion_type' => 'urn:ietf:params:oauth:client-assertion-type:jwt-bearer', 'client_assertion' => $assert($claims)];
$exchange = static fn(string $code, array $over = []): array => $tokenReq($signed($over + ['grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => $cb,
  'code_verifier' => $verifier, 'resource' => "{$addr}/mcp"]));
$oauthError = static function (array $answer, int $status, string $error, string $why): void {
  oauth_test($answer['status'] === $status && ($answer['json']['error'] ?? null) === $error, "{$why}: {$answer['status']} {$answer['body']}");
};
$tag = bin2hex(random_bytes(5));
$pdo->beginTransaction();
try {
  $mkUser = static function (string $name, int $level) use ($pdo): int {
    $pdo->prepare('INSERT INTO stu_users (username, is_guest, permission_level) VALUES (?, 0, ?)')->execute([$name, $level]);
    return (int)$pdo->lastInsertId();
  };
  $a = $mkUser("bridgeoauth-a-{$tag}@coreui.invalid", 4);
  $boss = $mkUser("bridgeoauth-owner-{$tag}@coreui.invalid", 0);
  $settings = static fn(array $in) => coreui_team_bridge_settings_save($pdo, $boss, 0, $in + ['accounts' => [$a], 'external' => true], [], $addr);
  $settings([]);
  $me = coreui_team_bridge_person_agent($pdo, $a)['agent_id'];
  $tci = coreui_team_bridge_agent_add($pdo, $a, $me, ['alias' => 'Test Connect', 'transport' => 'test'])['agent_id'];
  $mcpTci = coreui_team_bridge_agent_add($pdo, $a, $me, ['alias' => 'Test Mcp', 'transport' => 'mcp', 'is_test' => true])['agent_id'];
  $restTci = coreui_team_bridge_agent_add($pdo, $a, $me, ['alias' => 'Test Rest', 'transport' => 'rest', 'is_test' => true])['agent_id'];

  // Metadata answers; the owner's list decides which client may start at all.
  $m = $h(['method' => 'GET', 'path' => '/.well-known/oauth-authorization-server']);
  oauth_test($m['status'] === 200 && $m['json']['issuer'] === $addr, 'the metadata is served');
  oauth_test($h(['method' => 'GET', 'path' => '/.well-known/oauth-protected-resource/mcp'])['json']['resource'] === "{$addr}/mcp"
    && $h(['method' => 'GET', 'path' => '/.well-known/oauth-protected-resource'])['json']['authorization_servers'] === [$addr], 'the resource metadata at both addresses');
  oauth_test($h(['method' => 'POST', 'path' => '/.well-known/oauth-authorization-server'])['status'] === 405 && $h(['method' => 'GET', 'path' => '/oauth/other'])['status'] === 404,
    'other methods and addresses');
  oauth_test($location($authorize()) === "{$addr}/connect.html#error=unknown_client", 'a client not on the list is not sent anywhere');
  oauth_refused(static fn() => coreui_team_bridge_oauth_clients_save($pdo, $a, 4, []), 'owner_only', 'only the Inhaber edits the client list');
  coreui_team_bridge_oauth_clients_save($pdo, $boss, 0, [['client_id' => $cid, 'redirect_uris' => [$cb]]]);
  oauth_test(coreui_team_bridge_oauth_clients($pdo) === [['client_id' => $cid, 'redirect_uris' => [$cb]]]
    && $count("SELECT COUNT(*) FROM stu_admin_audit WHERE actor_user_id = ? AND action_name = 'team_bridge_oauth_clients'", [$boss]) === 1, 'the list is saved and logged');
  $check = coreui_team_bridge_oauth_client_check($pdo, 0, $cid, $fetch);
  oauth_test($check['ok'] && $check['listed'] && $check['accepted_redirect_uris'] === [$cb] && $check['auth_method'] === 'private_key_jwt'
    && $check['client_name'] === 'Test Client One', 'the Inhaber sees what the client document says and which callbacks match exactly');
  $docs[$cid] = $json(['client_secret' => 'x'] + $doc);
  $check = coreui_team_bridge_oauth_client_check($pdo, 0, $cid, $fetch);
  oauth_test(!$check['ok'] && $check['problem'] === 'document_secret' && $check['listed'], 'a refused document is named by a short code');
  $docs[$cid] = $json($doc);
  oauth_refused(static fn() => coreui_team_bridge_oauth_client_check($pdo, 0, 'http://client.test.invalid/c.json', $fetch), 'invalid_settings', 'the check needs an HTTPS address');
  oauth_refused(static fn() => coreui_team_bridge_oauth_client_check($pdo, 4, $cid, $fetch), 'owner_only', 'only the Inhaber checks a client');
  $state = coreui_team_bridge_oauth_admin_state($pdo, 0, $addr);
  oauth_test($state['available'] && $state['urls']['issuer'] === $addr && $state['clients'] === [['client_id' => $cid, 'redirect_uris' => [$cb]]]
    && $state['max_clients'] === 4 && !isset($state['urls']['connect']), 'the Admin Core state names the addresses and the list');
  oauth_test(coreui_team_bridge_oauth_admin_state($pdo, 0, 'https://coreai.test.invalid/sub')['available'] === false, 'an address with a path offers no sign-in');
  oauth_refused(static fn() => coreui_team_bridge_oauth_admin_state($pdo, 1, $addr), 'owner_only', 'only the Inhaber sees the sign-in state');

  // Refusals before the connect page.
  oauth_test($location($authorize(['redirect_uri' => 'https://client.test.invalid/other'])) === "{$addr}/connect.html#error=unknown_callback",
    'a callback in the document but not on the list is not used');
  oauth_test($location($authorize(['redirect_uri' => 'https://evil.test.invalid/cb'])) === "{$addr}/connect.html#error=unknown_callback", 'a foreign callback is not used');
  coreui_team_bridge_oauth_clients_save($pdo, $boss, 0, [['client_id' => $cid, 'redirect_uris' => [$cb, 'https://client.test.invalid/owner-only']]]);
  oauth_test($location($authorize(['redirect_uri' => 'https://client.test.invalid/owner-only'])) === "{$addr}/connect.html#error=unknown_callback",
    'a callback on the list but not in the document is not used');
  oauth_test(coreui_team_bridge_oauth_client_check($pdo, 0, $cid, $fetch)['accepted_redirect_uris'] === [$cb], 'the check counts only callbacks both name');
  coreui_team_bridge_oauth_clients_save($pdo, $boss, 0, [['client_id' => $cid, 'redirect_uris' => [$cb]]]);
  oauth_test($location($h(['method' => 'GET', 'path' => '/oauth/authorize', 'query' => $authorizeQuery() . '&state=again'])) === "{$addr}/connect.html#error=invalid_request",
    'a parameter twice');
  $docs[$cid] = $json(['client_id' => 'https://client.test.invalid/oauth/x.json'] + $doc);
  oauth_test($location($authorize()) === "{$addr}/connect.html#error=unknown_client", 'a document that names another client');
  $docs[$cid] = $json($doc);
  foreach ([
    'plain PKCE' => [['code_challenge_method' => 'plain', 'code_challenge' => $verifier], 'invalid_request'],
    'no PKCE' => [['code_challenge_method' => null, 'code_challenge' => null], 'invalid_request'],
    'PKCE without a method' => [['code_challenge_method' => null], 'invalid_request'],
    'a short challenge' => [['code_challenge' => 'abc'], 'invalid_request'],
    'another resource' => [['resource' => 'https://other.test.invalid/mcp'], 'invalid_target'],
    'no resource' => [['resource' => null], 'invalid_target'],
    'the token flow' => [['response_type' => 'token'], 'unsupported_response_type'],
    'an unknown scope' => [['scope' => 'bridge:manage'], 'invalid_scope'],
  ] as $why => [$over, $error]) {
    $over += ['state' => 'state-' . $tag];
    $q = $backTo($location($authorize($over)));
    oauth_test(($q['error'] ?? '') === $error && ($q['iss'] ?? '') === $addr && ($q['state'] ?? '') === 'state-' . $tag && !isset($q['code']),
      "{$why}: back with {$error}, the state and the issuer: " . json_encode($q));
  }

  // The owner makes a connection code.
  oauth_refused(static fn() => coreui_team_bridge_oauth_invite_issue($pdo, $a, $me, $restTci, ['scopes' => ['read']]), 'invalid_participant', 'a REST participant connects with its key');
  oauth_refused(static fn() => coreui_team_bridge_oauth_invite_issue($pdo, $a, $me, $me, ['scopes' => ['read']]), 'invalid_participant', 'the account itself never');
  oauth_refused(static fn() => coreui_team_bridge_oauth_invite_issue($pdo, $a, $tci, $tci, ['scopes' => ['read']]), 'manage_not_allowed', 'a TCI makes no codes');
  foreach ([['scopes' => ['manage']], ['scopes' => ['read'], 'days' => 8], ['scopes' => ['read'], 'days' => 0], ['scopes' => ['read'], 'days' => '2'], []] as $bad) {
    try { coreui_team_bridge_oauth_invite_issue($pdo, $a, $me, $tci, $bad); oauth_test(false, 'accepted ' . json_encode($bad)); }
    catch (CoreuiTeamBridgeError $e) { oauth_test(in_array($e->reason, ['invalid_scopes', 'invalid_ttl'], true), 'a code refused: ' . json_encode($bad)); }
  }
  $inv = coreui_team_bridge_oauth_invite_issue($pdo, $a, $me, $tci, ['scopes' => ['read', 'write', 'confirm'], 'days' => 2]);
  oauth_test(preg_match('/^[A-Z2-9]{4}-[A-Z2-9]{4}-[A-Z2-9]{4}$/D', $inv['code']) === 1 && $inv['invite']['state'] === 'open' && $inv['invite']['grant_days'] === 2
    && $inv['invite']['hint'] === substr(str_replace('-', '', $inv['code']), 0, 4), 'a connection code, shown once');
  oauth_test($count('SELECT COUNT(*) FROM stu_team_bridge_oauth_invites WHERE id = ? AND code_sha256 = ? AND TIMESTAMPDIFF(MINUTE, created_at, expires_at) = 15',
    [$inv['invite']['invite_id'], coreui_team_bridge_oauth_code_hash(str_replace('-', '', $inv['code']))]) === 1, 'kept as its checksum, for 15 minutes');
  $inv2 = coreui_team_bridge_oauth_invite_issue($pdo, $a, $me, $tci, ['scopes' => ['read']]);
  oauth_refused(static fn() => coreui_team_bridge_oauth_invite_issue($pdo, $a, $me, $tci, ['scopes' => ['read']]), 'invite_limit', 'two open codes per participant');
  oauth_test(coreui_team_bridge_oauth_invite_revoke($pdo, $a, $me, $inv2['invite']['invite_id'])['invite']['state'] === 'revoked'
    && coreui_team_bridge_oauth_invite_revoke($pdo, $a, $me, $inv2['invite']['invite_id'])['replayed'] === true, 'the owner withdraws a code; again changes nothing');

  // The connect page.
  $handle = $handleOf($authorize(['state' => 'flow-1']));
  $pending = $connect('pending', ['request' => $handle]);
  oauth_test($pending['status'] === 200 && $pending['json']['client'] === ['name' => 'Test Client One', 'host' => 'client.test.invalid', 'client_id' => $cid]
    && $pending['json']['redirect_host'] === 'client.test.invalid' && $pending['json']['asks'] === ['read', 'write'] && $pending['json']['refresh'] === true,
    'the connect page shows who asks, where the browser goes back and what is asked for: ' . $pending['body']);
  oauth_test($connect('pending', ['request' => $handle, 'extra' => 1])['json']['error'] === 'unknown_field' && $connect('pending', ['request' => 'x'])['json']['error'] === 'invalid_request',
    'unknown fields and a broken request');
  $wrong = $connect('preview', ['request' => $handle, 'code' => 'AAAA-BBBB-CCCC']);
  oauth_test($wrong['status'] === 403 && $wrong['json']['error'] === 'invalid_code', 'a wrong code');
  oauth_test($connect('preview', ['request' => $handle, 'code' => $inv2['code']])['json']['error'] === 'invalid_code', 'a withdrawn code');
  $preview = $connect('preview', ['request' => $handle, 'code' => strtolower($inv['code'])]);
  oauth_test($preview['status'] === 200 && $preview['json']['participant'] === 'Test Connect' && $preview['json']['scopes'] === ['read', 'write']
    && $preview['json']['days'] === 2, 'the code shows the participant, the scopes asked for and allowed, and the days: ' . $preview['body']);
  oauth_test($count('SELECT COUNT(*) FROM stu_team_bridge_oauth_invites WHERE id = ? AND used_at IS NULL', [$inv['invite']['invite_id']]) === 1, 'looking spends nothing');
  $denied = $connect('deny', ['request' => $handle]);
  $q = $backTo($denied['json']['redirect']);
  oauth_test($q['error'] === 'access_denied' && $q['state'] === 'flow-1' && $q['iss'] === $addr && !isset($q['code']), 'not confirmed: back with access_denied, the state and the issuer');
  $approved = $connect('approve', ['request' => $handle, 'code' => $inv['code']]);
  oauth_test($approved['status'] === 200, 'confirmed: ' . $approved['body']);
  $q = $backTo($approved['json']['redirect']);
  oauth_test(isset($q['code']) && $q['state'] === 'flow-1' && $q['iss'] === $addr && !isset($q['error']), 'back with a code, the state and the issuer (RFC 9207)');
  $code1 = $q['code'];
  oauth_test($connect('approve', ['request' => $handle, 'code' => $inv['code']])['json']['error'] === 'invalid_code', 'a code connects once');
  oauth_test(($connect('preview', ['request' => $handle, 'code' => $inv['code']])['json']['error'] ?? null) === 'invalid_code', 'a used code is not shown again');
  oauth_refused(static fn() => coreui_team_bridge_oauth_grant_begin_tx($pdo, ['invite_id' => $inv['invite']['invite_id'], 'user_id' => $a, 'agent_id' => $tci,
    'scopes' => ['read'], 'grant_days' => 1], $cid, ['read']), 'invalid_code', 'a spent code never begins a second connection, even past the first check');
  $late = coreui_team_bridge_oauth_invite_issue($pdo, $a, $me, $tci, ['scopes' => ['read']]);
  $pdo->prepare('UPDATE stu_team_bridge_oauth_invites SET created_at = NOW(3) - INTERVAL 20 MINUTE, expires_at = NOW(3) - INTERVAL 5 MINUTE WHERE id = ?')
    ->execute([$late['invite']['invite_id']]);
  oauth_test(($connect('preview', ['request' => $handle, 'code' => $late['code']])['json']['error'] ?? null) === 'invalid_code'
    && ($connect('approve', ['request' => $handle, 'code' => $late['code']])['json']['error'] ?? null) === 'invalid_code', 'a code past its 15 minutes');
  $grant1 = $count('SELECT id FROM stu_team_bridge_oauth_grants WHERE agent_id = ? AND user_id = ? AND revoked_at IS NULL', [$tci, $a]);
  oauth_test($grant1 > 0 && $count('SELECT TIMESTAMPDIFF(HOUR, created_at, expires_at) FROM stu_team_bridge_oauth_grants WHERE id = ?', [$grant1]) === 48
    && $count("SELECT COUNT(*) FROM stu_team_bridge_oauth_grants WHERE id = ? AND scopes = 'read,write' AND client_id = ?", [$grant1, $cid]) === 1,
    'a connection for two days with the scopes granted');

  // The token endpoint.
  $oauthError($exchange($code1, ['code_verifier' => oauth_b64url(random_bytes(32))]), 400, 'invalid_grant', 'a wrong verifier');
  oauth_test($count('SELECT COUNT(*) FROM stu_team_bridge_oauth_grants WHERE id = ? AND revoked_at IS NULL', [$grant1]) === 1, 'a refused exchange does not use up the code');
  $oauthError($exchange($code1, ['resource' => 'https://other.test.invalid/mcp']), 400, 'invalid_target', 'another resource');
  $oauthError($tokenReq(['grant_type' => 'authorization_code', 'code' => $code1, 'redirect_uri' => $cb, 'code_verifier' => $verifier, 'client_id' => $cid]), 401, 'invalid_client',
    'a client that can sign must sign');
  $oauthError($tokenReq($signed(['grant_type' => 'authorization_code', 'code' => $code1, 'redirect_uri' => $cb, 'code_verifier' => $verifier]), ['authorization' => 'Basic eDp5']),
    401, 'invalid_client', 'a Basic header');
  $oauthError($tokenReq($signed(['grant_type' => 'authorization_code', 'code' => $code1, 'redirect_uri' => $cb, 'code_verifier' => $verifier, 'client_secret' => 'x'])),
    401, 'invalid_client', 'a client secret');
  $oauthError($tokenReq(['grant_type' => 'password', 'username' => 'x', 'password' => 'y']), 400, 'unsupported_grant_type', 'another grant');
  $oauthError($h(['method' => 'POST', 'path' => '/oauth/token', 'content_type' => 'application/json', 'body' => '{}']), 400, 'invalid_request', 'JSON instead of a form');
  $oauthError($h(['method' => 'GET', 'path' => '/oauth/token']), 405, 'invalid_request', 'GET');
  [$otherPriv, $otherPub] = oauth_rsa();
  foreach ([
    'signed by another key' => oauth_assertion($otherPriv, $otherPub, $cid, "{$addr}/oauth/token", time()),
    'meant for another server' => $assert(['aud' => 'https://other.test.invalid/oauth/token']),
    'issued by another client' => $assert(['iss' => 'https://other.test.invalid/c.json']),
    'expired' => $assert(['exp' => time() - 120]),
    'valid for a day' => $assert(['exp' => time() + 86400]),
    'without an expiry' => $assert(['exp' => null]),
    'without a jti' => $assert(['jti' => null]),
    'an unknown key' => oauth_assertion($priv, $pub, $cid, "{$addr}/oauth/token", time(), [], 'other-kid'),
    'not a JWT' => 'abc.def.ghi',
  ] as $why => $jwt) {
    $oauthError($tokenReq(['grant_type' => 'authorization_code', 'code' => $code1, 'redirect_uri' => $cb, 'code_verifier' => $verifier, 'client_id' => $cid,
      'client_assertion_type' => 'urn:ietf:params:oauth:client-assertion-type:jwt-bearer', 'client_assertion' => $jwt]), 401, 'invalid_client', "a client assertion {$why}");
  }
  $oauthError($tokenReq(['grant_type' => 'authorization_code', 'code' => $code1, 'redirect_uri' => $cb, 'code_verifier' => $verifier, 'client_id' => $cid,
    'client_assertion_type' => 'urn:other', 'client_assertion' => $assert()]), 401, 'invalid_client', 'another assertion type');
  $oauthError($tokenReq(['grant_type' => 'authorization_code', 'code' => $code1, 'redirect_uri' => $cb, 'code_verifier' => $verifier,
    'client_id' => 'https://other.test.invalid/c.json', 'client_assertion_type' => 'urn:ietf:params:oauth:client-assertion-type:jwt-bearer', 'client_assertion' => $assert()]),
    401, 'invalid_client', 'an assertion for another client_id');
  $once = $assert(['jti' => 'jti-once-' . $tag]);
  $form = ['grant_type' => 'authorization_code', 'code' => $code1, 'redirect_uri' => $cb, 'code_verifier' => $verifier, 'resource' => "{$addr}/mcp", 'client_id' => $cid,
    'client_assertion_type' => 'urn:ietf:params:oauth:client-assertion-type:jwt-bearer', 'client_assertion' => $once];
  $issued = $tokenReq($form);
  oauth_test($issued['status'] === 200 && ($issued['json']['token_type'] ?? '') === 'Bearer' && coreui_team_bridge_token_shape($issued['json']['access_token'] ?? null)
    && is_string($issued['json']['refresh_token'] ?? null) && ($issued['json']['expires_in'] ?? 0) > 3500 && ($issued['json']['expires_in'] ?? 0) <= 3600
    && ($issued['json']['scope'] ?? '') === 'bridge:read bridge:write offline_access' && ($issued['headers']['Cache-Control'] ?? '') === 'no-store',
    'the code for an access token (a key of the bridge, one hour) and a refresh token: ' . $issued['body']);
  $access1 = $issued['json']['access_token'];
  $refresh1 = $issued['json']['refresh_token'];
  $oauthError($tokenReq(['code' => 'x', 'client_assertion' => $assert()] + $form), 400, 'invalid_grant', 'a code that CoreAI did not make');
  $who = coreui_team_bridge_token_caller($pdo, $access1, 'mcp');
  oauth_test($who['user_id'] === $a && $who['agent_id'] === $tci && $who['scopes'] === ['read', 'write'] && $who['audience'] === 'mcp', 'the access token speaks for the participant of the code');
  oauth_refused(static fn() => coreui_team_bridge_token_caller($pdo, $access1, 'rest'), 'invalid_token', 'and not at the REST access');
  oauth_test($count("SELECT COUNT(*) FROM stu_team_bridge_tokens WHERE agent_id = ? AND audience = 'mcp' AND scopes = 'read,write' AND token_sha256 = ?",
    [$tci, hash('sha256', $access1)]) === 1, 'stored as a key of the audience mcp, as its checksum');
  oauth_test(array_filter(coreui_team_bridge_tokens($pdo, $a, $me, $tci)['tokens'], static fn($t) => $t['audience'] === 'mcp') === [], 'not in the owner\'s key list');
  $restKey = coreui_team_bridge_token_issue($pdo, $a, $me, $tci, ['scopes' => ['read']]);
  coreui_team_bridge_token_issue($pdo, $a, $me, $tci, ['scopes' => ['read']]);
  oauth_test(coreui_team_bridge_token_revoke($pdo, $a, $me, $restKey['token_info']['token_id'])['token_info']['state'] === 'revoked', 'access tokens do not use up the two REST keys');
  // The assertion once only; the code once only, and a second use ends the connection.
  $oauthError($tokenReq(['client_assertion' => $once] + $form), 401, 'invalid_client', 'the same client assertion again');
  $oauthError($exchange($code1), 400, 'invalid_grant', 'the code a second time');
  oauth_test($count("SELECT COUNT(*) FROM stu_team_bridge_oauth_grants WHERE id = ? AND revoked_reason = 'reuse'", [$grant1]) === 1, 'the connection has ended (reuse)');
  oauth_refused(static fn() => coreui_team_bridge_token_caller($pdo, $access1, 'mcp'), 'token_revoked', 'and its access token with it');
  $oauthError($tokenReq($signed(['grant_type' => 'refresh_token', 'refresh_token' => $refresh1])), 400, 'invalid_grant', 'and its refresh token');
  oauth_test($count("SELECT COUNT(*) FROM stu_team_bridge_audit WHERE user_id = ? AND action = 'oauth_token' AND result = 'refused' AND reason = 'token_reuse'", [$a]) === 1,
    'the reuse is logged');

  // Failed token requests count per network: after 30 in 15 minutes the network waits.
  $failedBefore = coreui_abuse_count($pdo, coreui_abuse_key($pdo, 'team_bridge_oauth_token', $net), COREUI_TEAM_BRIDGE_OAUTH_CODE_WINDOW, 0)['n'];
  oauth_test($failedBefore > 10, 'the refusals above were counted: ' . $failedBefore);
  for ($i = $failedBefore; $i < COREUI_TEAM_BRIDGE_OAUTH_TOKEN_FAILS; $i++) $tokenReq(['grant_type' => 'password']);
  $slow = $tokenReq($signed(['grant_type' => 'refresh_token', 'refresh_token' => 'x']));
  oauth_test($slow['status'] === 429 && $slow['json']['error'] === 'slow_down' && ($slow['headers']['Retry-After'] ?? '') === '900', 'too many failed token requests');
  $net = '198.18.0.0/24';

  // A second connection: refresh, fewer scopes, the end of a connection.
  $connectFlow = static function (array $scopes, int $days, array $over = []) use ($a, $me, $tci, $pdo, $authorize, $handleOf, $connect, $backTo, $exchange): array {
    $invite = coreui_team_bridge_oauth_invite_issue($pdo, $a, $me, $over['agent'] ?? $tci, ['scopes' => $scopes, 'days' => $days]);
    $handle = $handleOf($authorize($over['authorize'] ?? []));
    $answer = $connect('approve', ['request' => $handle, 'code' => $invite['code']]);
    oauth_test($answer['status'] === 200, 'connected: ' . $answer['body']);
    $q = $backTo($answer['json']['redirect']);
    $tok = $exchange($q['code']);
    oauth_test($tok['status'] === 200, 'exchanged: ' . $tok['body']);
    return $tok['json'] + ['grant' => (int)$pdo->query('SELECT MAX(id) FROM stu_team_bridge_oauth_grants')->fetchColumn()];
  };
  $c2 = $connectFlow(['read'], 1);
  oauth_test($c2['scope'] === 'bridge:read offline_access' && coreui_team_bridge_token_caller($pdo, $c2['access_token'], 'mcp')['scopes'] === ['read'],
    'asked for read and write, allowed read: read only');
  $r = $tokenReq($signed(['grant_type' => 'refresh_token', 'refresh_token' => $c2['refresh_token'], 'resource' => "{$addr}/mcp"]));
  oauth_test($r['status'] === 200 && $r['json']['access_token'] !== $c2['access_token'] && $r['json']['refresh_token'] !== $c2['refresh_token']
    && $r['json']['scope'] === 'bridge:read offline_access', 'a refresh gives a new access token and a new refresh token: ' . $r['body']);
  oauth_refused(static fn() => coreui_team_bridge_token_caller($pdo, $c2['access_token'], 'mcp'), 'token_revoked', 'the old access token ends with the refresh');
  oauth_test(coreui_team_bridge_token_caller($pdo, $r['json']['access_token'], 'mcp')['agent_id'] === $tci, 'the new one works');
  $narrow = $tokenReq($signed(['grant_type' => 'refresh_token', 'refresh_token' => $r['json']['refresh_token'], 'scope' => 'bridge:write']));
  $oauthError($narrow, 400, 'invalid_scope', 'a refresh never adds a scope');
  $pdo->prepare('UPDATE stu_team_bridge_oauth_grants SET expires_at = NOW(3) + INTERVAL 10 MINUTE WHERE id = ?')->execute([$c2['grant']]);
  $r2 = $tokenReq($signed(['grant_type' => 'refresh_token', 'refresh_token' => $r['json']['refresh_token']]));
  oauth_test($r2['status'] === 200 && $r2['json']['expires_in'] <= 600 && $r2['json']['expires_in'] > 500
    && $count('SELECT COUNT(*) FROM stu_team_bridge_tokens WHERE token_sha256 = ? AND expires_at <= (SELECT expires_at FROM stu_team_bridge_oauth_grants WHERE id = ?)',
      [hash('sha256', $r2['json']['access_token']), $c2['grant']]) === 1
    && $count("SELECT COUNT(*) FROM stu_team_bridge_oauth_tokens WHERE grant_id = ? AND kind = 'refresh' AND revoked_at IS NULL AND used_at IS NULL "
      . 'AND expires_at <= (SELECT expires_at FROM stu_team_bridge_oauth_grants WHERE id = ?)', [$c2['grant'], $c2['grant']]) === 1,
    'nothing lasts past the end of its connection: ' . $r2['body']);
  $oauthError($tokenReq($signed(['grant_type' => 'refresh_token', 'refresh_token' => $r['json']['refresh_token']])), 400, 'invalid_grant', 'a refresh token used twice');
  oauth_test($count("SELECT COUNT(*) FROM stu_team_bridge_oauth_grants WHERE id = ? AND revoked_reason = 'reuse'", [$c2['grant']]) === 1, 'ends the whole connection');
  oauth_refused(static fn() => coreui_team_bridge_token_caller($pdo, $r2['json']['access_token'], 'mcp'), 'token_revoked', 'including the newest access token');

  // The owner's switches.
  $c3 = $connectFlow(['read', 'confirm'], 3, ['authorize' => ['scope' => null]]);
  oauth_test($c3['scope'] === 'bridge:read bridge:confirm', 'nothing asked for: what the code allows (no refresh scope named)');
  $settings(['external' => false]);
  oauth_refused(static fn() => coreui_team_bridge_token_caller($pdo, $c3['access_token'], 'mcp'), 'external_access_off', 'the access from outside switched off');
  $oauthError($tokenReq($signed(['grant_type' => 'refresh_token', 'refresh_token' => $c3['refresh_token']])), 400, 'invalid_grant', 'no refresh while it is off');
  $q = $backTo($location($authorize(['state' => 'off'])));
  oauth_test($q['error'] === 'access_denied' && $q['iss'] === $addr, 'no new sign-in while it is off');
  $settings([]);
  $c4 = $connectFlow(['read'], 1);
  oauth_test($count('SELECT COUNT(*) FROM stu_team_bridge_oauth_grants WHERE id = ? AND revoked_reason = \'revoked\'', [$c3['grant']]) === 1,
    'a new connection of the same participant and client ends the older one');
  $settings(['paused' => true]);
  $oauthError($tokenReq($signed(['grant_type' => 'refresh_token', 'refresh_token' => $c4['refresh_token']])), 503, 'temporarily_unavailable', 'the kill switch');
  $q = $backTo($location($authorize(['state' => 'paused'])));
  oauth_test($q['error'] === 'temporarily_unavailable' && $q['iss'] === $addr, 'no sign-in while paused');
  oauth_test(coreui_team_bridge_oauth_connections($pdo, $a, $me)['connections'][0]['connection_id'] === $c4['grant'], 'the owner still sees the connections while paused');
  $settings([]);
  coreui_team_bridge_agent_set_enabled($pdo, $a, $me, $tci, false);
  $oauthError($tokenReq($signed(['grant_type' => 'refresh_token', 'refresh_token' => $c4['refresh_token']])), 400, 'invalid_grant', 'a switched-off participant');
  coreui_team_bridge_agent_set_enabled($pdo, $a, $me, $tci, true);
  $c5 = $connectFlow(['read', 'write'], 2, ['agent' => $mcpTci]);
  $list = coreui_team_bridge_oauth_connections($pdo, $a, $me);
  $mine = array_values(array_filter($list['connections'], static fn($c) => $c['connection_id'] === $c5['grant']))[0];
  oauth_test($mine['state'] === 'active' && $mine['agent_id'] === $mcpTci && $mine['client_host'] === 'client.test.invalid' && $mine['scopes'] === ['read', 'write']
    && !preg_match('/subject|sha256|ctb_/', (string)json_encode($list)), 'the owner\'s list: who, which client, what, until when; no subject, checksum or key');
  oauth_refused(static fn() => coreui_team_bridge_oauth_grant_revoke($pdo, $a, $mcpTci, $c5['grant']), 'manage_not_allowed', 'a TCI does not disconnect');
  $ended = coreui_team_bridge_oauth_grant_revoke($pdo, $a, $me, $c5['grant']);
  oauth_test($ended['connection']['state'] === 'revoked' && !$ended['replayed'] && coreui_team_bridge_oauth_grant_revoke($pdo, $a, $me, $c5['grant'])['replayed'],
    'the owner disconnects; again changes nothing');
  oauth_refused(static fn() => coreui_team_bridge_token_caller($pdo, $c5['access_token'], 'mcp'), 'token_revoked', 'its access token stops at once');
  $oauthError($tokenReq($signed(['grant_type' => 'refresh_token', 'refresh_token' => $c5['refresh_token']])), 400, 'invalid_grant', 'and its refresh token');
  $c6 = $connectFlow(['read'], 1);
  $pdo->prepare('UPDATE stu_team_bridge_oauth_grants SET created_at = NOW(3) - INTERVAL 2 DAY, expires_at = NOW(3) - INTERVAL 1 SECOND WHERE id = ?')->execute([$c6['grant']]);
  oauth_refused(static fn() => coreui_team_bridge_token_caller($pdo, $c6['access_token'], 'mcp'), 'token_revoked', 'an access token ends with its connection');
  $oauthError($tokenReq($signed(['grant_type' => 'refresh_token', 'refresh_token' => $c6['refresh_token']])), 400, 'invalid_grant',
    'an ended connection gives no new token, even while its refresh token has time left');

  // A client that cannot sign: PKCE alone, and never an assertion.
  $net = '198.18.1.0/24';
  $docs[$cid] = $json($pkceOnly);
  $invite = coreui_team_bridge_oauth_invite_issue($pdo, $a, $me, $tci, ['scopes' => ['read'], 'days' => 1]);
  $q = $backTo($connect('approve', ['request' => $handleOf($authorize()), 'code' => $invite['code']])['json']['redirect']);
  $oauthError($exchange($q['code']), 401, 'invalid_client', 'a client without keys does not sign');
  $cid2 = 'https://second-client.test.invalid/oauth/client.json';
  $docs[$cid2] = $json(['client_id' => $cid2, 'client_name' => 'Second Client', 'redirect_uris' => ['https://second-client.test.invalid/cb'], 'token_endpoint_auth_method' => 'none']);
  coreui_team_bridge_oauth_clients_save($pdo, $boss, 0, [['client_id' => $cid, 'redirect_uris' => [$cb]], ['client_id' => $cid2, 'redirect_uris' => ['https://second-client.test.invalid/cb']]]);
  $oauthError($tokenReq(['grant_type' => 'authorization_code', 'code' => $q['code'], 'redirect_uri' => $cb, 'code_verifier' => $verifier, 'client_id' => $cid2]),
    400, 'invalid_grant', 'another client cannot use the code (and does not spend it)');
  $p = $tokenReq(['grant_type' => 'authorization_code', 'code' => $q['code'], 'redirect_uri' => $cb, 'code_verifier' => $verifier, 'client_id' => $cid]);
  oauth_test($p['status'] === 200 && coreui_team_bridge_token_shape($p['json']['access_token']), 'PKCE alone: ' . $p['body']);
  $docs[$cid] = $json($doc);

  // Wrong codes count per network and for everyone together.
  $handle = $handleOf($authorize());
  for ($i = 0; $i < COREUI_TEAM_BRIDGE_OAUTH_CODE_FAILS; $i++) $connect('preview', ['request' => $handle, 'code' => 'ZZZZ-ZZZZ-ZZZ' . ($i % 8 + 2)], '198.51.100.0/24');
  $blocked = $connect('preview', ['request' => $handle, 'code' => 'ZZZZ-ZZZZ-ZZZZ'], '198.51.100.0/24');
  oauth_test($blocked['status'] === 429 && $blocked['json']['error'] === 'too_many_attempts', 'too many wrong codes from one network');
  oauth_test($connect('preview', ['request' => $handle, 'code' => 'ZZZZ-ZZZZ-ZZZZ'], '192.0.2.0/24')['json']['error'] === 'invalid_code', 'another network still tries');

  // 0.9.62: the owner's list of the last sign-in attempts, on a network of its own.
  $net = '198.18.2.0/24';
  oauth_refused(static fn() => coreui_team_bridge_oauth_attempts_clear($pdo, $a, 4), 'owner_only', 'only the Inhaber empties the list of sign-in attempts');
  coreui_team_bridge_oauth_attempts_clear($pdo, $boss, 0);
  oauth_test(coreui_team_bridge_oauth_attempts($pdo) === []
    && $count("SELECT COUNT(*) FROM stu_admin_audit WHERE actor_user_id = ? AND action_name = 'team_bridge_oauth_attempts_clear'", [$boss]) === 1,
    'the owner empties the list, and the administration log says so');
  $stranger = 'https://stranger.test.invalid/oauth/client.json';
  $strangerCb = 'https://stranger.test.invalid/oauth/callback';
  $authorize(['client_id' => $stranger, 'redirect_uri' => $strangerCb, 'state' => 'secret-state-' . $tag]);
  $authorize(['client_id' => $stranger, 'redirect_uri' => $strangerCb]);
  $authorize(['redirect_uri' => 'https://client.test.invalid/other']);
  $authorize(['resource' => 'https://other.test.invalid/mcp']);
  $authorize(['code_challenge_method' => 'plain', 'code_challenge' => $verifier]);
  $docs[$cid] = $json(['client_secret' => 'x'] + $doc);
  $authorize();
  $docs[$cid] = $json($doc);
  $h(['method' => 'GET', 'path' => '/oauth/authorize', 'query' => '']);
  $authorize(['client_id' => 'http://plain.test.invalid/c.json']);
  $tokenReq(['grant_type' => 'password']);
  $oauthError($exchange('not-a-code', ['resource' => 'https://other.test.invalid/mcp']), 400, 'invalid_target', 'a token request for another resource');
  $oauthError($tokenReq(['grant_type' => 'authorization_code', 'code' => 'not-a-code', 'redirect_uri' => $cb, 'code_verifier' => $verifier,
    'resource' => 'https://other.test.invalid/mcp', 'client_assertion_type' => 'urn:ietf:params:oauth:client-assertion-type:jwt-bearer', 'client_assertion' => $assert()]),
    400, 'invalid_target', 'the same from a client that names itself in its assertion only');
  $flowed = $connectFlow(['read'], 1);
  $attempts = coreui_team_bridge_oauth_attempts($pdo);
  $pick = static function (string $step, string $result, ?string $client = null) use ($attempts, $cid): array {
    foreach ($attempts as $x) if ($x['step'] === $step && $x['result'] === $result && $x['client_id'] === ($client ?? $cid)) return $x;
    oauth_test(false, "a sign-in attempt {$step} {$result}: " . json_encode($attempts));
  };
  oauth_test(count($attempts) === 9 && $attempts[0]['step'] === 'token' && $attempts[0]['result'] === 'issued', 'nine attempts, the newest first: ' . json_encode($attempts));
  $s = $pick('authorize', 'client_not_listed', $stranger);
  oauth_test($s['count'] === 2 && $s['listed'] === false && $s['redirect_uri'] === $strangerCb && $s['first'] <= $s['last']
    && preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/D', $s['last']) === 1, 'an application not on the list, with the callback it asked for, counted twice');
  oauth_test($pick('authorize', 'callback_not_accepted')['redirect_uri'] === 'https://client.test.invalid/other' && $pick('authorize', 'callback_not_accepted')['listed'] === true,
    'a callback CoreAI does not accept for a listed application');
  $t = $pick('authorize', 'invalid_target');
  oauth_test($t['resource'] === 'https://other.test.invalid/mcp' && $t['detail'] === "the resource must be {$addr}/mcp", 'the resource the client named, beside the one it must name');
  oauth_test($pick('authorize', 'invalid_request')['detail'] === 'PKCE with S256 is required', 'PKCE without S256');
  oauth_test($pick('authorize', 'document_refused')['detail'] === 'document_secret', 'a document CoreAI refuses, by its short code');
  oauth_test($pick('authorize', 'started')['count'] === 1 && $pick('connect', 'connected')['redirect_uri'] === $cb && $pick('token', 'issued')['count'] === 1
    && $pick('token', 'invalid_target')['detail'] === "the resource must be {$addr}/mcp" && $pick('token', 'invalid_target')['count'] === 2,
    'started, connected, the token issued, and a token request refused twice (once named by its assertion only)');
  $many = [];
  for ($i = 0; $i < 25; $i++) $many[] = ['step' => 'authorize', 'client_id' => "https://many.test.invalid/c{$i}.json", 'redirect_uri' => null, 'result' => 'client_not_listed',
    'first' => gmdate('Y-m-d\TH:i:s\Z'), 'last' => gmdate('Y-m-d\TH:i:s\Z'), 'count' => 1];
  $many[] = ['step' => 'authorize', 'client_id' => 'javascript:alert(1)', 'result' => 'client_not_listed', 'first' => gmdate('c'), 'last' => gmdate('c')];
  oauth_test(count(coreui_team_bridge_oauth_attempts_decode(json_encode(['version' => 1, 'attempts' => $many]), time())) === 20
    && coreui_team_bridge_oauth_attempts_decode(json_encode(['version' => 1, 'attempts' => array_slice($many, 25)]), time()) === []
    && coreui_team_bridge_oauth_attempts_decode('{"version":2,"attempts":[]}', time()) === [], 'a stored list is read back with at most 20 attempts, each in the expected form');
  oauth_test($flowed['access_token'] !== '' && coreui_team_bridge_oauth_admin_state($pdo, 0, $addr)['attempts'] === $attempts
    && coreui_team_bridge_oauth_admin_state($pdo, 0, $addr)['attempts_days'] === 7, 'Admin Core shows the same list and how long it is kept');
  $rawAttempts = (string)$pdo->query("SELECT value FROM stu_app_settings WHERE k = 'team_bridge_oauth_attempts'")->fetchColumn();
  foreach (['secret-state-', $challenge, $verifier, 'not-a-code', $flowed['access_token'], $flowed['refresh_token'], '198.18.', 'plain.test.invalid'] as $secret) {
    oauth_test(!str_contains($rawAttempts, $secret), 'the list holds no state, PKCE value, code, token, network or address that is none');
  }
  coreui_team_bridge_oauth_attempts_clear($pdo, $boss, 0);
  $net = '198.18.3.0/24';
  for ($i = 1; $i <= 35; $i++) $authorize(['client_id' => "https://flood.test.invalid/c{$i}.json"]);
  $attempts = coreui_team_bridge_oauth_attempts($pdo);
  oauth_test(count($attempts) === 20 && $attempts[0]['client_id'] === 'https://flood.test.invalid/c30.json'
    && $attempts[19]['client_id'] === 'https://flood.test.invalid/c11.json', 'at most 30 attempts per network in 15 minutes, at most 20 kept');
  coreui_team_bridge_oauth_attempts_clear($pdo, $boss, 0);
  coreui_team_bridge_oauth_attempt_note($pdo, 'authorize', '198.18.4.0/24', $stranger, $strangerCb, 'client_not_listed', null, null, time() - 8 * 86400);
  oauth_test(coreui_team_bridge_oauth_attempts($pdo) === [], 'an attempt older than seven days is gone');
  coreui_team_bridge_oauth_attempt_note($pdo, 'authorize', '198.18.4.0/24', $stranger, $strangerCb, 'not a code', null, null);
  coreui_team_bridge_oauth_attempt_note($pdo, 'other', '198.18.4.0/24', $stranger, $strangerCb, 'client_not_listed', null, null);
  oauth_test(coreui_team_bridge_oauth_attempts($pdo) === [], 'only known steps and short result codes are noted');

  // The request seal ends; the log keeps no secrets.
  oauth_test($h(['method' => 'POST', 'path' => '/api/team_bridge_oauth.php', 'step' => 'pending', 'content_type' => 'application/json',
    'body' => json_encode(['request' => $handle])], time() + 700)['json']['error'] === 'request_expired', 'the connect request ends after ten minutes');
  $logs = json_encode([$pdo->query('SELECT * FROM stu_team_bridge_audit')->fetchAll(PDO::FETCH_ASSOC), $pdo->query('SELECT * FROM stu_admin_audit')->fetchAll(PDO::FETCH_ASSOC)]);
  foreach ([$access1, $refresh1, $code1, $verifier, $inv['code'], str_replace('-', '', $inv['code']), $c4['refresh_token'], 'client.test.invalid'] as $secret) {
    oauth_test(!str_contains((string)$logs, $secret), 'the logs hold no code, token, verifier or client address');
  }
  foreach (['oauth_invite', 'oauth_connect', 'oauth_token', 'oauth_disconnect', 'oauth_invite_revoke'] as $action) {
    oauth_test($count('SELECT COUNT(*) FROM stu_team_bridge_audit WHERE user_id = ? AND action = ?', [$a, $action]) > 0, "logged: {$action}");
  }
  $stored = json_encode([$pdo->query('SELECT * FROM stu_team_bridge_oauth_tokens')->fetchAll(PDO::FETCH_ASSOC),
    $pdo->query('SELECT * FROM stu_team_bridge_oauth_invites')->fetchAll(PDO::FETCH_ASSOC), $pdo->query('SELECT * FROM stu_team_bridge_tokens')->fetchAll(PDO::FETCH_ASSOC)]);
  foreach ([$access1, $refresh1, $code1, $inv['code'], str_replace('-', '', $inv['code'])] as $secret) oauth_test(!str_contains((string)$stored, $secret), 'no code or token is stored itself');
  $sealedKey = (string)$pdo->query("SELECT value FROM stu_app_settings WHERE k = 'team_bridge_oauth_secret'")->fetchColumn();
  oauth_test(str_starts_with($sealedKey, 's1:') && !str_contains($sealedKey, 'def0'), 'the library\'s key is kept sealed');

  // Everything goes with the account.
  $pdo->prepare('DELETE FROM stu_users WHERE id = ?')->execute([$a]);
  foreach (['stu_team_bridge_oauth_invites', 'stu_team_bridge_oauth_grants', 'stu_team_bridge_oauth_tokens', 'stu_team_bridge_tokens'] as $table) {
    oauth_test($count("SELECT COUNT(*) FROM {$table} WHERE user_id = ?", [$a]) === 0, "nothing of the deleted account left in {$table}");
  }

  // 0.9.62: while the bridge is open for nobody, no attempt is noted.
  coreui_team_bridge_oauth_attempts_clear($pdo, $boss, 0);
  coreui_team_bridge_settings_save($pdo, $boss, 0, ['accounts' => []], [], $addr);
  $net = '198.18.5.0/24';
  $authorize(['client_id' => $stranger, 'redirect_uri' => $strangerCb]);
  oauth_test(coreui_team_bridge_oauth_attempts($pdo) === [], 'nothing is noted while the bridge is closed');
} finally {
  if ($pdo->inTransaction()) $pdo->rollBack();
}
echo "CoreAI team bridge OAuth: metadata, client list and document, connection codes, the connect page, code and refresh exchange with PKCE (S256) and a signed "
  . "client assertion, iss on every way back, the resource, reuse ends the connection, the owner's switches, the end of a connection, fewer scopes, "
  . "wrong codes, logs without secrets and the deletion OK (database)\n";
