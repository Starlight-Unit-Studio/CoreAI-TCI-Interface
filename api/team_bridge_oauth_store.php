<?php
declare(strict_types=1);

/*
 * CoreAI 0.9.57: the team bridge's OAuth 2.1 sign-in for an MCP client, the part without the OAuth library.
 *
 * An MCP client (for the first external TCI test partner: the hosted chat client of that partner) does
 * not get a key from the owner. It signs in with OAuth 2.1, the authorization code flow with PKCE (S256
 * only), on behalf of exactly one TCI participant of the opened account:
 *  1. The owner lets the client in: Admin Core > Operations > Team bridge lists the client's Client ID
 *     Metadata Document address (client_id) and the exact callback addresses CoreAI accepts for it.
 *     Nothing about any client is written into CoreAI's code.
 *  2. The owner makes a one-time connection code for one participant on the team page (scopes and 1 to 7
 *     days) and hands it over. The code decides who the connection speaks for, never the client.
 *  3. Whoever connects the client enters the code on CoreAI's connect page and confirms. CoreAI sends the
 *     browser back to the client with an authorization code, the client's state and CoreAI's issuer (iss,
 *     RFC 9207), exchanges the code for an access token (a key of the bridge with the audience 'mcp',
 *     api/team_bridge_tokens.php) and a refresh token, and every key check applies to it.
 * This file holds the rules, the owner's lists and the database side (migration 074). The OAuth library
 * (third_party/, league/oauth2-server) is used by api/team_bridge_oauth_server.php only.
 *
 * Nothing here runs a Core, a tool or a command; a connection only lets a client read, send and confirm
 * messages of the bridge as its participant, as far as the connection's scopes go.
 */

require_once __DIR__ . '/team_bridge_store.php';
require_once __DIR__ . '/team_bridge_tokens.php';
require_once __DIR__ . '/secret_box.php';
require_once __DIR__ . '/site_icon_store.php'; // the checked public address of a host, for the client document
require_once __DIR__ . '/team_bridge_client_cert.php'; // 0.9.58: the optional client certificate of an application

const COREUI_TEAM_BRIDGE_OAUTH_CLIENTS_SETTING = 'team_bridge_oauth_clients';
const COREUI_TEAM_BRIDGE_OAUTH_SECRET_SETTING = 'team_bridge_oauth_secret';
// The paths below the installation's address. The MCP access itself follows in a later version; its address
// is the resource every token is bound to (RFC 8707) from the start.
const COREUI_TEAM_BRIDGE_MCP_PATH = '/mcp';
const COREUI_TEAM_BRIDGE_OAUTH_AUTHORIZE_PATH = '/oauth/authorize';
const COREUI_TEAM_BRIDGE_OAUTH_TOKEN_PATH = '/oauth/token';
const COREUI_TEAM_BRIDGE_OAUTH_AS_METADATA_PATH = '/.well-known/oauth-authorization-server';
const COREUI_TEAM_BRIDGE_OAUTH_RESOURCE_METADATA_PATH = '/.well-known/oauth-protected-resource';
const COREUI_TEAM_BRIDGE_OAUTH_CONNECT_PAGE = '/connect.html';
// The OAuth scopes and the bridge scopes they stand for; offline_access asks for a refresh token.
const COREUI_TEAM_BRIDGE_OAUTH_SCOPES = ['bridge:read' => 'read', 'bridge:write' => 'write', 'bridge:confirm' => 'confirm'];
const COREUI_TEAM_BRIDGE_OAUTH_OFFLINE = 'offline_access';
// What the client may use to prove itself at the token endpoint: a signed client assertion (RFC 7523) or,
// for a client that cannot sign, nothing but PKCE. Never a shared secret.
const COREUI_TEAM_BRIDGE_OAUTH_AUTH_METHODS = ['private_key_jwt', 'none'];
const COREUI_TEAM_BRIDGE_OAUTH_ASSERTION_TYPE = 'urn:ietf:params:oauth:client-assertion-type:jwt-bearer';
const COREUI_TEAM_BRIDGE_OAUTH_MAX_CLIENTS = 4;
const COREUI_TEAM_BRIDGE_OAUTH_MAX_REDIRECTS = 4;
// A connection code: 12 characters without the easily confused ones (0, 1, I, O), shown as XXXX-XXXX-XXXX
// (60 bits), valid for 15 minutes and once. Two open codes per participant at a time.
const COREUI_TEAM_BRIDGE_OAUTH_CODE_ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
const COREUI_TEAM_BRIDGE_OAUTH_INVITE_MINUTES = 15;
const COREUI_TEAM_BRIDGE_OAUTH_INVITE_MAX_OPEN = 2;
// A connection lasts 1 to 7 days, like every key while the access from outside is released.
const COREUI_TEAM_BRIDGE_OAUTH_GRANT_DAY_BOUNDS = [1, COREUI_TEAM_BRIDGE_EXTERNAL_KEY_DAYS];
// Lifetimes the OAuth server uses: the authorization code, the access token (never beyond the connection)
// and the connect page's sealed request.
const COREUI_TEAM_BRIDGE_OAUTH_CODE_SECONDS = 300;
const COREUI_TEAM_BRIDGE_OAUTH_ACCESS_SECONDS = 3600;
const COREUI_TEAM_BRIDGE_OAUTH_REQUEST_SECONDS = 600;
// The client document and its signing keys: at most this large, this slow, HTTPS on port 443 only.
const COREUI_TEAM_BRIDGE_OAUTH_FETCH_BYTES = 32768;
const COREUI_TEAM_BRIDGE_OAUTH_FETCH_SECONDS = 5.0;
// Wrong connection codes per network and in all, before the connect page answers 429 for a while.
const COREUI_TEAM_BRIDGE_OAUTH_CODE_FAILS = 10;
const COREUI_TEAM_BRIDGE_OAUTH_CODE_FAILS_ALL = 100;
const COREUI_TEAM_BRIDGE_OAUTH_CODE_WINDOW = 900;

/** An OAuth refusal: the error code of RFC 6749, a short hint and the HTTP status. */
final class CoreuiTeamBridgeOauthError extends RuntimeException {
  public function __construct(public readonly string $error, public readonly string $hint, public readonly int $status = 400) {
    parent::__construct($error);
  }
}

function coreui_team_bridge_oauth_fail(string $error, string $hint, int $status = 400): never {
  throw new CoreuiTeamBridgeOauthError($error, $hint, $status);
}

// --- Addresses and metadata (pure) --------------------------------------------------------------------------

/**
 * The issuer: the installation's HTTPS address, without a path. The OAuth discovery addresses sit at the
 * root of the host (RFC 8414, RFC 9728), so an installation reached below a path has no OAuth sign-in.
 */
function coreui_team_bridge_oauth_issuer(?string $address = null): ?string {
  $base = coreui_team_bridge_public_base($address);
  if ($base === null) return null;
  return (string)(parse_url($base, PHP_URL_PATH) ?? '') === '' ? $base : null;
}

/** Every address of the sign-in, or null without a usable issuer. */
function coreui_team_bridge_oauth_urls(?string $address = null): ?array {
  $issuer = coreui_team_bridge_oauth_issuer($address);
  if ($issuer === null) return null;
  return ['issuer' => $issuer, 'authorize' => $issuer . COREUI_TEAM_BRIDGE_OAUTH_AUTHORIZE_PATH,
    'token' => $issuer . COREUI_TEAM_BRIDGE_OAUTH_TOKEN_PATH, 'resource' => $issuer . COREUI_TEAM_BRIDGE_MCP_PATH,
    'as_metadata' => $issuer . COREUI_TEAM_BRIDGE_OAUTH_AS_METADATA_PATH,
    'resource_metadata' => $issuer . COREUI_TEAM_BRIDGE_OAUTH_RESOURCE_METADATA_PATH . COREUI_TEAM_BRIDGE_MCP_PATH,
    'connect' => $issuer . COREUI_TEAM_BRIDGE_OAUTH_CONNECT_PAGE];
}

/** The authorization server's metadata (RFC 8414): only what CoreAI really does. */
function coreui_team_bridge_oauth_metadata(array $urls): array {
  return ['issuer' => $urls['issuer'], 'authorization_endpoint' => $urls['authorize'], 'token_endpoint' => $urls['token'],
    'response_types_supported' => ['code'], 'response_modes_supported' => ['query'],
    'grant_types_supported' => ['authorization_code', 'refresh_token'], 'code_challenge_methods_supported' => ['S256'],
    'token_endpoint_auth_methods_supported' => COREUI_TEAM_BRIDGE_OAUTH_AUTH_METHODS,
    'token_endpoint_auth_signing_alg_values_supported' => ['RS256'],
    'scopes_supported' => array_merge(array_keys(COREUI_TEAM_BRIDGE_OAUTH_SCOPES), [COREUI_TEAM_BRIDGE_OAUTH_OFFLINE]),
    'client_id_metadata_document_supported' => true, 'authorization_response_iss_parameter_supported' => true];
}

/** The protected resource's metadata (RFC 9728) of the MCP access. */
function coreui_team_bridge_oauth_resource_metadata(array $urls): array {
  return ['resource' => $urls['resource'], 'authorization_servers' => [$urls['issuer']],
    'scopes_supported' => array_merge(array_keys(COREUI_TEAM_BRIDGE_OAUTH_SCOPES), [COREUI_TEAM_BRIDGE_OAUTH_OFFLINE]),
    'bearer_methods_supported' => ['header'], 'resource_name' => 'CoreAI team bridge'];
}

/**
 * A query string or form body as a map, strictly: every name at most once (OAuth parameters must not be
 * repeated), no "name[]" lists, at most 40 fields of at most 4096 bytes each. Throws invalid_request.
 */
function coreui_team_bridge_oauth_params(string $raw): array {
  $out = [];
  if ($raw === '') return $out;
  $pairs = explode('&', $raw);
  if (count($pairs) > 40) coreui_team_bridge_oauth_fail('invalid_request', 'too many parameters');
  foreach ($pairs as $pair) {
    if ($pair === '') continue;
    [$name, $value] = array_pad(explode('=', $pair, 2), 2, '');
    $name = urldecode($name);
    $value = urldecode($value);
    if ($name === '' || preg_match('/^[a-z_]{1,40}$/D', $name) !== 1) coreui_team_bridge_oauth_fail('invalid_request', 'unexpected parameter name');
    if (array_key_exists($name, $out)) coreui_team_bridge_oauth_fail('invalid_request', 'parameter repeated: ' . $name);
    if (strlen($value) > 4096 || !mb_check_encoding($value, 'UTF-8')) coreui_team_bridge_oauth_fail('invalid_request', 'parameter too long: ' . $name);
    $out[$name] = $value;
  }
  return $out;
}

/** A URL with the parameters added after its own query, if it has one (RFC 6749, 3.1.2). */
function coreui_team_bridge_oauth_redirect_url(string $base, array $params): string {
  $params = array_filter($params, static fn($v): bool => $v !== null && $v !== '');
  return $base . (str_contains($base, '?') ? '&' : '?') . http_build_query($params, '', '&', PHP_QUERY_RFC3986);
}

/** The scopes a request asks for: a space-separated list of known scopes, each once (invalid_scope otherwise). */
function coreui_team_bridge_oauth_scope_list(?string $scope): array {
  if ($scope === null || trim($scope) === '') return [];
  $list = preg_split('/ +/', trim($scope)) ?: [];
  $known = array_merge(array_keys(COREUI_TEAM_BRIDGE_OAUTH_SCOPES), [COREUI_TEAM_BRIDGE_OAUTH_OFFLINE]);
  foreach ($list as $item) {
    if (!in_array($item, $known, true)) coreui_team_bridge_oauth_fail('invalid_scope', 'unknown scope');
  }
  if (count(array_unique($list)) !== count($list)) coreui_team_bridge_oauth_fail('invalid_scope', 'scope repeated');
  return $list;
}

/**
 * What a connection may do, from what the client asked for ($requested, OAuth scopes) and what the owner
 * gave the participant ($allowed, bridge scopes): the bridge scopes asked for and allowed (all allowed when
 * the client named none), plus offline_access when asked. Null when nothing asked for is allowed.
 */
function coreui_team_bridge_oauth_scope_grant(array $requested, array $allowed): ?array {
  $asked = [];
  foreach ($requested as $scope) {
    if (isset(COREUI_TEAM_BRIDGE_OAUTH_SCOPES[$scope])) $asked[] = COREUI_TEAM_BRIDGE_OAUTH_SCOPES[$scope];
  }
  $bridge = $asked === [] ? $allowed : array_values(array_intersect($allowed, $asked));
  $bridge = array_values(array_filter(COREUI_TEAM_BRIDGE_TOKEN_SCOPES, static fn(string $s): bool => in_array($s, $bridge, true)));
  if ($bridge === []) return null;
  $oauth = [];
  foreach (COREUI_TEAM_BRIDGE_OAUTH_SCOPES as $name => $scope) if (in_array($scope, $bridge, true)) $oauth[] = $name;
  if (in_array(COREUI_TEAM_BRIDGE_OAUTH_OFFLINE, $requested, true)) $oauth[] = COREUI_TEAM_BRIDGE_OAUTH_OFFLINE;
  return ['bridge' => $bridge, 'oauth' => $oauth];
}

// --- The clients the owner lets in --------------------------------------------------------------------------

/**
 * An address of a client (its client_id, or a callback): HTTPS, a public host name, a plain path, no user
 * name, query or fragment, and taken exactly as written (the comparison is by string). Null otherwise.
 */
function coreui_team_bridge_oauth_client_url(mixed $value, bool $needsPath): ?string {
  if (!is_string($value) || $value === '' || strlen($value) > 255 || trim($value) !== $value) return null;
  if (coreui_team_bridge_public_base($value) !== $value) return null; // HTTPS, host rules, no query, fragment or user
  $path = (string)(parse_url($value, PHP_URL_PATH) ?? '');
  if ($needsPath && $path === '') return null;
  return $value;
}

/**
 * Checks the owner's list of clients; throws invalid_settings. 0.9.58: a client may carry "cert", the
 * client certificate its MCP calls must present (api/team_bridge_client_cert.php); without it, none is asked for.
 */
function coreui_team_bridge_oauth_clients_normalise(mixed $in): array {
  if (!is_array($in) || !array_is_list($in) || count($in) > COREUI_TEAM_BRIDGE_OAUTH_MAX_CLIENTS) coreui_team_bridge_fail('invalid_settings', 422);
  $out = [];
  foreach ($in as $client) {
    if (!is_array($client) || array_diff(array_keys($client), ['client_id', 'redirect_uris', 'cert']) !== []) coreui_team_bridge_fail('invalid_settings', 422);
    $id = coreui_team_bridge_oauth_client_url($client['client_id'] ?? null, true);
    $uris = $client['redirect_uris'] ?? null;
    if ($id === null || isset($out[$id]) || !is_array($uris) || !array_is_list($uris) || $uris === []
        || count($uris) > COREUI_TEAM_BRIDGE_OAUTH_MAX_REDIRECTS) {
      coreui_team_bridge_fail('invalid_settings', 422);
    }
    $list = [];
    foreach ($uris as $uri) {
      $checked = coreui_team_bridge_oauth_client_url($uri, true);
      if ($checked === null || in_array($checked, $list, true)) coreui_team_bridge_fail('invalid_settings', 422);
      $list[] = $checked;
    }
    $out[$id] = ['client_id' => $id, 'redirect_uris' => $list];
    if (array_key_exists('cert', $client) && $client['cert'] !== null) $out[$id]['cert'] = coreui_team_bridge_cert_rule_normalise($client['cert']);
  }
  return array_values($out);
}

/** The owner's list of clients; empty (nobody may sign in) when it is missing or cannot be read. */
function coreui_team_bridge_oauth_clients(PDO $pdo): array {
  try {
    $st = $pdo->prepare('SELECT value FROM stu_app_settings WHERE k = ?');
    $st->execute([COREUI_TEAM_BRIDGE_OAUTH_CLIENTS_SETTING]);
    $data = json_decode((string)$st->fetchColumn(), true);
    if (!is_array($data) || ($data['version'] ?? null) !== 1) return [];
    return coreui_team_bridge_oauth_clients_normalise($data['clients'] ?? null);
  } catch (Throwable) {
    return [];
  }
}

/** Saves the list (the Inhaber, level 0, only); the administration log keeps the number of clients only. */
function coreui_team_bridge_oauth_clients_save(PDO $pdo, int $actorUid, int $level, mixed $in): array {
  if ($level !== 0 || $actorUid <= 0) coreui_team_bridge_fail('owner_only', 403);
  $clients = coreui_team_bridge_oauth_clients_normalise($in);
  coreui_team_bridge_tx($pdo, static function () use ($pdo, $actorUid, $clients): void {
    $pdo->prepare('INSERT INTO stu_app_settings (k, value) VALUES (?, ?) ON DUPLICATE KEY UPDATE value = VALUES(value)')
      ->execute([COREUI_TEAM_BRIDGE_OAUTH_CLIENTS_SETTING, json_encode(['version' => 1, 'clients' => $clients], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)]);
    $pdo->prepare("INSERT INTO stu_admin_audit (actor_user_id, action_name, target_type, target_id, detail_json) VALUES (?, 'team_bridge_oauth_clients', 'app_settings', 'team_bridge', ?)")
      ->execute([$actorUid, json_encode(['clients' => count($clients)], JSON_THROW_ON_ERROR)]);
  });
  return coreui_team_bridge_oauth_clients($pdo);
}

// --- The client's own document (Client ID Metadata Document) ------------------------------------------------

/**
 * One HTTPS GET for the client document or its signing keys: port 443, no redirect, no proxy, only to a
 * host whose addresses are all public (checked before connecting, and the connection goes to that
 * address), at most 32 KiB in 5 seconds. ['status', 'type', 'body']; status 0 when it failed.
 */
function coreui_team_bridge_oauth_http_get(string $url): array {
  $parts = parse_url($url);
  $host = strtolower((string)($parts['host'] ?? ''));
  if (!is_array($parts) || ($parts['scheme'] ?? '') !== 'https' || isset($parts['port']) || $host === '' || !function_exists('curl_init')) {
    return ['status' => 0, 'type' => '', 'body' => ''];
  }
  $ip = coreui_site_icon_public_ip($host);
  if ($ip === null) return ['status' => 0, 'type' => '', 'body' => ''];
  $body = '';
  $tooBig = false;
  $type = '';
  $ch = curl_init($url);
  curl_setopt_array($ch, [
    CURLOPT_RESOLVE => [$host . ':443:' . (str_contains($ip, ':') ? '[' . $ip . ']' : $ip)],
    CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_FOLLOWLOCATION => false,
    CURLOPT_PROXY => '', CURLOPT_NOPROXY => '*',
    CURLOPT_CONNECTTIMEOUT_MS => 3000, CURLOPT_TIMEOUT_MS => (int)(COREUI_TEAM_BRIDGE_OAUTH_FETCH_SECONDS * 1000),
    CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2, CURLOPT_USERAGENT => 'CoreAI-team-bridge/1',
    CURLOPT_HTTPHEADER => ['Accept: application/json'],
    CURLOPT_HEADERFUNCTION => static function ($handle, string $line) use (&$type): int {
      if (stripos($line, 'content-type:') === 0) $type = strtolower(trim(substr($line, 13)));
      return strlen($line);
    },
    CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$body, &$tooBig): int {
      if (strlen($body) + strlen($chunk) > COREUI_TEAM_BRIDGE_OAUTH_FETCH_BYTES) { $tooBig = true; return -1; }
      $body .= $chunk;
      return strlen($chunk);
    },
  ]);
  $ok = curl_exec($ch);
  $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
  curl_close($ch);
  if ($ok === false || $tooBig) return ['status' => 0, 'type' => '', 'body' => ''];
  return ['status' => $status, 'type' => $type, 'body' => $body];
}

/** A JSON object fetched with $fetch (the HTTP GET above, or the self-test's stand-in); null when it is none. */
function coreui_team_bridge_oauth_fetch_json(string $url, callable $fetch): ?array {
  $answer = $fetch($url);
  if (!is_array($answer) || (int)($answer['status'] ?? 0) !== 200) return null;
  $type = (string)($answer['type'] ?? '');
  if (preg_match('~^application/(?:[a-z0-9.+-]+\+)?json\s*(?:;|$)~i', $type) !== 1) return null;
  $body = (string)($answer['body'] ?? '');
  if ($body === '' || strlen($body) > COREUI_TEAM_BRIDGE_OAUTH_FETCH_BYTES) return null;
  try {
    $object = json_decode($body, false, 16, JSON_THROW_ON_ERROR);
    if (!$object instanceof stdClass) return null;
    $data = json_decode($body, true, 16, JSON_THROW_ON_ERROR);
  } catch (JsonException) {
    return null;
  }
  return is_array($data) ? $data : null;
}

/** A client's name as CoreAI shows it: one line of at most 80 characters, without control or format characters. */
function coreui_team_bridge_oauth_display_name(mixed $value): string {
  if (!is_string($value) || !mb_check_encoding($value, 'UTF-8')) return '';
  $clean = trim((string)preg_replace('/[\p{Cc}\p{Cf}\p{Zl}\p{Zp}]+/u', ' ', $value));
  $clean = (string)preg_replace('/ {2,}/', ' ', $clean);
  return mb_substr($clean, 0, 80, 'UTF-8');
}

/**
 * The client document checked (draft-ietf-oauth-client-id-metadata-document, the MCP authorization rules):
 * its client_id is exactly the address it came from; it names the client and its callbacks (HTTPS); it
 * holds no secret; and it can use a method CoreAI accepts: a signed assertion (private_key_jwt, RS256, with
 * its keys at jwks_uri on the document's own origin) or none. Returns ['client_id', 'client_name',
 * 'redirect_uris', 'auth_method', 'jwks_uri']: private_key_jwt whenever the client can sign (CoreAI does not
 * let a client that can sign go without). Throws invalid_client.
 */
function coreui_team_bridge_oauth_client_document(string $clientId, ?array $doc): array {
  if ($doc === null) coreui_team_bridge_oauth_fail('invalid_client', 'the client metadata document could not be read', 401);
  if (($doc['client_id'] ?? null) !== $clientId) coreui_team_bridge_oauth_fail('invalid_client', 'client_id of the document differs from its address', 401);
  foreach (['client_secret', 'client_secret_expires_at'] as $secret) {
    if (array_key_exists($secret, $doc)) coreui_team_bridge_oauth_fail('invalid_client', 'a client metadata document holds no secret', 401);
  }
  $name = coreui_team_bridge_oauth_display_name($doc['client_name'] ?? null);
  $uris = $doc['redirect_uris'] ?? null;
  if ($name === '' || !is_array($uris) || !array_is_list($uris) || $uris === [] || count($uris) > 20) {
    coreui_team_bridge_oauth_fail('invalid_client', 'client_name and redirect_uris are required', 401);
  }
  $redirects = [];
  foreach ($uris as $uri) {
    if (is_string($uri) && str_starts_with($uri, 'https://') && strlen($uri) <= 2048) $redirects[] = $uri;
  }
  $methods = [];
  $plural = $doc['token_endpoint_auth_methods_supported'] ?? null;
  if (is_array($plural) && array_is_list($plural)) foreach ($plural as $m) if (is_string($m)) $methods[] = $m;
  $single = $doc['token_endpoint_auth_method'] ?? null;
  if (is_string($single)) $methods[] = $single;
  if ($methods === []) $methods[] = 'none'; // the document's default for a client without a stated method
  $usable = array_values(array_intersect(COREUI_TEAM_BRIDGE_OAUTH_AUTH_METHODS, $methods));
  if ($usable === []) coreui_team_bridge_oauth_fail('invalid_client', 'no client authentication method CoreAI accepts', 401);
  $method = $usable[0]; // private_key_jwt first: a client that can sign must sign
  $jwks = null;
  if ($method === 'private_key_jwt') {
    $alg = $doc['token_endpoint_auth_signing_alg'] ?? 'RS256';
    $jwks = $doc['jwks_uri'] ?? null;
    $origin = static fn(string $url): string => strtolower((string)parse_url($url, PHP_URL_SCHEME) . '://' . (string)parse_url($url, PHP_URL_HOST));
    if ($alg !== 'RS256' || !is_string($jwks) || coreui_team_bridge_oauth_client_url($jwks, true) !== $jwks || $origin($jwks) !== $origin($clientId)) {
      coreui_team_bridge_oauth_fail('invalid_client', 'private_key_jwt needs RS256 and jwks_uri on the origin of the document', 401);
    }
  }
  return ['client_id' => $clientId, 'client_name' => $name, 'redirect_uris' => $redirects, 'auth_method' => $method, 'jwks_uri' => $jwks];
}

/**
 * A client the owner lets in, with its document: the callbacks CoreAI accepts are those on the owner's list
 * that the document also names (both exactly). Throws invalid_client for a client not on the list.
 */
function coreui_team_bridge_oauth_client(PDO $pdo, string $clientId, callable $fetch): array {
  $entry = null;
  foreach (coreui_team_bridge_oauth_clients($pdo) as $client) {
    if (hash_equals($client['client_id'], $clientId)) $entry = $client;
  }
  if ($entry === null) coreui_team_bridge_oauth_fail('invalid_client', 'this client is not let in', 401);
  $doc = coreui_team_bridge_oauth_client_document($clientId, coreui_team_bridge_oauth_fetch_json($clientId, $fetch));
  $doc['redirect_uris'] = array_values(array_filter($entry['redirect_uris'], static fn(string $u): bool => in_array($u, $doc['redirect_uris'], true)));
  if ($doc['redirect_uris'] === []) coreui_team_bridge_oauth_fail('invalid_client', 'no callback is both let in and in the document', 401);
  $doc['host'] = strtolower((string)parse_url($clientId, PHP_URL_HOST));
  return $doc;
}

/** Why a client document was refused, as a short code for Admin Core (the hints of client_document). */
const COREUI_TEAM_BRIDGE_OAUTH_DOCUMENT_PROBLEMS = [
  'the client metadata document could not be read' => 'document_unreadable',
  'client_id of the document differs from its address' => 'document_other_client',
  'a client metadata document holds no secret' => 'document_secret',
  'client_name and redirect_uris are required' => 'document_incomplete',
  'no client authentication method CoreAI accepts' => 'document_auth_method',
  'private_key_jwt needs RS256 and jwks_uri on the origin of the document' => 'document_keys',
];

/** For the Inhaber in Admin Core: what the client's document says, compared with the list. Throws for a bad address only. */
function coreui_team_bridge_oauth_client_check(PDO $pdo, int $level, mixed $clientId, ?callable $fetch = null): array {
  if ($level !== 0) coreui_team_bridge_fail('owner_only', 403);
  $id = coreui_team_bridge_oauth_client_url($clientId, true);
  if ($id === null) coreui_team_bridge_fail('invalid_settings', 422);
  $listed = null;
  foreach (coreui_team_bridge_oauth_clients($pdo) as $client) if ($client['client_id'] === $id) $listed = $client;
  try {
    $doc = coreui_team_bridge_oauth_client_document($id, coreui_team_bridge_oauth_fetch_json($id, $fetch ?? 'coreui_team_bridge_oauth_http_get'));
  } catch (CoreuiTeamBridgeOauthError $e) {
    return ['client_id' => $id, 'ok' => false, 'problem' => COREUI_TEAM_BRIDGE_OAUTH_DOCUMENT_PROBLEMS[$e->hint] ?? 'document_refused', 'listed' => $listed !== null];
  }
  $accepted = $listed === null ? [] : array_values(array_filter($listed['redirect_uris'], static fn(string $u): bool => in_array($u, $doc['redirect_uris'], true)));
  return ['client_id' => $id, 'ok' => true, 'client_name' => $doc['client_name'], 'auth_method' => $doc['auth_method'],
    'document_redirect_uris' => array_slice($doc['redirect_uris'], 0, COREUI_TEAM_BRIDGE_OAUTH_MAX_REDIRECTS * 2),
    'listed' => $listed !== null, 'accepted_redirect_uris' => $accepted];
}

// --- 0.9.62: the last sign-in attempts, for the owner ----------------------------------------------------------

/*
 * A hosted MCP client shows little when its sign-in fails, so the owner sees in Admin Core what CoreAI saw:
 * the step (authorize, connect, token), the address of the application and the callback it asked for, and
 * the result. Only while the bridge is open for an account, and only requests that name an application by a
 * valid HTTPS address (scanners and the test client's probe name none). Never a state, a PKCE value, a code,
 * a token, an assertion, a network address or a browser detail. The same attempt again only counts up; at
 * most 20 are kept, none longer than 7 days, and at most 30 are noted per network in 15 minutes.
 */
const COREUI_TEAM_BRIDGE_OAUTH_ATTEMPTS_SETTING = 'team_bridge_oauth_attempts';
const COREUI_TEAM_BRIDGE_OAUTH_ATTEMPTS_MAX = 20;
const COREUI_TEAM_BRIDGE_OAUTH_ATTEMPTS_SECONDS = 604800;
const COREUI_TEAM_BRIDGE_OAUTH_ATTEMPTS_PER_NETWORK = 30;
const COREUI_TEAM_BRIDGE_OAUTH_ATTEMPT_STEPS = ['authorize', 'connect', 'token'];

/** A text the list may keep: printable ASCII of at most $max characters, else null. */
function coreui_team_bridge_oauth_attempt_text(mixed $value, int $max): ?string {
  return is_string($value) && $value !== '' && strlen($value) <= $max && preg_match('/^[\x20-\x7E]+$/D', $value) === 1 ? $value : null;
}

/** The stored attempts, newest first, without those older than 7 days or not in the expected form. */
function coreui_team_bridge_oauth_attempts_decode(mixed $raw, int $now): array {
  $data = is_string($raw) ? json_decode($raw, true) : null;
  if (!is_array($data) || ($data['version'] ?? null) !== 1 || !is_array($data['attempts'] ?? null)) return [];
  $out = [];
  foreach ($data['attempts'] as $a) {
    if (!is_array($a) || !in_array($a['step'] ?? null, COREUI_TEAM_BRIDGE_OAUTH_ATTEMPT_STEPS, true)) continue;
    $first = is_string($a['first'] ?? null) ? strtotime($a['first']) : false;
    $last = is_string($a['last'] ?? null) ? strtotime($a['last']) : false;
    $result = coreui_team_bridge_oauth_attempt_text($a['result'] ?? null, 40);
    $client = coreui_team_bridge_oauth_client_url($a['client_id'] ?? null, true);
    if ($first === false || $last === false || $last < $now - COREUI_TEAM_BRIDGE_OAUTH_ATTEMPTS_SECONDS || $result === null || $client === null
        || preg_match('/^[a-z_]+$/D', $result) !== 1) {
      continue;
    }
    $out[] = ['step' => $a['step'], 'client_id' => $client, 'redirect_uri' => coreui_team_bridge_oauth_client_url($a['redirect_uri'] ?? null, true),
      'result' => $result, 'detail' => coreui_team_bridge_oauth_attempt_text($a['detail'] ?? null, 160),
      'resource' => coreui_team_bridge_oauth_attempt_text($a['resource'] ?? null, 255),
      'first' => gmdate('Y-m-d\TH:i:s\Z', $first), 'last' => gmdate('Y-m-d\TH:i:s\Z', $last), 'count' => max(1, min(1000000, (int)($a['count'] ?? 1)))];
    if (count($out) >= COREUI_TEAM_BRIDGE_OAUTH_ATTEMPTS_MAX) break;
  }
  return $out;
}

/** The attempts as Admin Core shows them, each with whether its application is on the owner's list now. */
function coreui_team_bridge_oauth_attempts(PDO $pdo, ?int $now = null): array {
  try {
    $st = $pdo->prepare('SELECT value FROM stu_app_settings WHERE k = ?');
    $st->execute([COREUI_TEAM_BRIDGE_OAUTH_ATTEMPTS_SETTING]);
    $attempts = coreui_team_bridge_oauth_attempts_decode($st->fetchColumn(), $now ?? time());
  } catch (Throwable) {
    return [];
  }
  $listed = array_column(coreui_team_bridge_oauth_clients($pdo), 'client_id');
  foreach ($attempts as &$a) $a['listed'] = in_array($a['client_id'], $listed, true);
  unset($a);
  return $attempts;
}

/**
 * Notes one attempt. $clientId and $redirect as the request named them (an attempt whose application is no
 * valid address is not noted); $result a short code, $detail one of CoreAI's own hints, $resource the
 * resource a client named when that was the problem. Never fails the sign-in: an error here is swallowed.
 */
function coreui_team_bridge_oauth_attempt_note(PDO $pdo, string $step, ?string $network, mixed $clientId, mixed $redirect, string $result,
    ?string $detail = null, mixed $resource = null, ?int $now = null): void {
  $now = $now ?? time();
  $client = coreui_team_bridge_oauth_client_url($clientId, true);
  if ($client === null || !in_array($step, COREUI_TEAM_BRIDGE_OAUTH_ATTEMPT_STEPS, true) || preg_match('/^[a-z_]{1,40}$/D', $result) !== 1) return;
  try {
    if (coreui_team_bridge_settings($pdo)['accounts'] === []) return;
    $count = coreui_abuse_count($pdo, coreui_abuse_key($pdo, 'team_bridge_oauth_attempt', $network ?? '*'), COREUI_TEAM_BRIDGE_OAUTH_CODE_WINDOW, 1, $now);
    if ($count['n'] > COREUI_TEAM_BRIDGE_OAUTH_ATTEMPTS_PER_NETWORK) return;
    $entry = ['step' => $step, 'client_id' => $client, 'redirect_uri' => coreui_team_bridge_oauth_client_url($redirect, true), 'result' => $result,
      'detail' => coreui_team_bridge_oauth_attempt_text($detail, 160), 'resource' => coreui_team_bridge_oauth_attempt_text($resource, 255)];
    $at = gmdate('Y-m-d\TH:i:s\Z', $now);
    $sqlite = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
    coreui_team_bridge_tx($pdo, static function () use ($pdo, $entry, $at, $now, $sqlite): void {
      $st = $pdo->prepare('SELECT value FROM stu_app_settings WHERE k = ?' . ($sqlite ? '' : ' FOR UPDATE'));
      $st->execute([COREUI_TEAM_BRIDGE_OAUTH_ATTEMPTS_SETTING]);
      $list = coreui_team_bridge_oauth_attempts_decode($st->fetchColumn(), $now);
      $same = null;
      foreach ($list as $i => $a) {
        if ($a['step'] === $entry['step'] && $a['client_id'] === $entry['client_id'] && $a['redirect_uri'] === $entry['redirect_uri']
            && $a['result'] === $entry['result'] && $a['detail'] === $entry['detail'] && $a['resource'] === $entry['resource']) {
          $same = $i;
          break;
        }
      }
      if ($same !== null) {
        $entry += ['first' => $list[$same]['first'], 'count' => $list[$same]['count'] + 1];
        array_splice($list, $same, 1);
      } else {
        $entry += ['first' => $at, 'count' => 1];
      }
      $entry['last'] = $at;
      array_unshift($list, $entry);
      $value = json_encode(['version' => 1, 'attempts' => array_slice($list, 0, COREUI_TEAM_BRIDGE_OAUTH_ATTEMPTS_MAX)], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
      $pdo->prepare($sqlite ? 'INSERT OR REPLACE INTO stu_app_settings (k, value) VALUES (?, ?)'
          : 'INSERT INTO stu_app_settings (k, value) VALUES (?, ?) ON DUPLICATE KEY UPDATE value = VALUES(value)')
        ->execute([COREUI_TEAM_BRIDGE_OAUTH_ATTEMPTS_SETTING, $value]);
    });
  } catch (Throwable) {
    // The list only helps the owner: the sign-in goes on as if nothing was noted.
  }
}

/** Empties the list (the Inhaber, level 0, only); the administration log keeps how many were removed. */
function coreui_team_bridge_oauth_attempts_clear(PDO $pdo, int $actorUid, int $level): void {
  if ($level !== 0 || $actorUid <= 0) coreui_team_bridge_fail('owner_only', 403);
  $removed = count(coreui_team_bridge_oauth_attempts($pdo));
  coreui_team_bridge_tx($pdo, static function () use ($pdo, $actorUid, $removed): void {
    $pdo->prepare('DELETE FROM stu_app_settings WHERE k = ?')->execute([COREUI_TEAM_BRIDGE_OAUTH_ATTEMPTS_SETTING]);
    $pdo->prepare("INSERT INTO stu_admin_audit (actor_user_id, action_name, target_type, target_id, detail_json) VALUES (?, 'team_bridge_oauth_attempts_clear', 'app_settings', 'team_bridge', ?)")
      ->execute([$actorUid, json_encode(['attempts' => $removed], JSON_THROW_ON_ERROR)]);
  });
}

// --- The key that seals codes, refresh tokens and connect requests -------------------------------------------

/**
 * The installation's own random key for the OAuth library (it encrypts authorization codes and refresh
 * tokens): made once, kept sealed in the settings (api/secret_box.php), so a copy of the database alone
 * does not reveal it. Returned as the library's text form.
 */
function coreui_team_bridge_oauth_secret(PDO $pdo, callable $make): string {
  $read = static function () use ($pdo): ?string {
    $st = $pdo->prepare('SELECT value FROM stu_app_settings WHERE k = ?');
    $st->execute([COREUI_TEAM_BRIDGE_OAUTH_SECRET_SETTING]);
    $sealed = $st->fetchColumn();
    return is_string($sealed) && $sealed !== '' ? coreui_secret_open($sealed, 'team-bridge-oauth') : null;
  };
  $key = $read();
  if ($key !== null) return $key;
  // Two first requests at once: the first insert wins and both read it back.
  $pdo->prepare('INSERT IGNORE INTO stu_app_settings (k, value) VALUES (?, ?)')
    ->execute([COREUI_TEAM_BRIDGE_OAUTH_SECRET_SETTING, coreui_secret_seal($make(), 'team-bridge-oauth')]);
  $key = $read();
  if ($key === null) throw new RuntimeException('team_bridge_oauth_secret_unreadable');
  return $key;
}

/** The connect page's request, sealed: its checked OAuth parameters and when it ends. */
function coreui_team_bridge_oauth_request_seal(array $params, int $now): string {
  $sealed = coreui_secret_seal(json_encode(['p' => $params, 'e' => $now + COREUI_TEAM_BRIDGE_OAUTH_REQUEST_SECONDS], JSON_THROW_ON_ERROR), 'team-bridge-oauth-request');
  return rtrim(strtr(base64_encode($sealed), '+/', '-_'), '=');
}

/** The parameters of a sealed request, or request_expired / invalid_request. */
function coreui_team_bridge_oauth_request_open(mixed $handle, int $now): array {
  if (!is_string($handle) || strlen($handle) > 8192 || preg_match('/^[A-Za-z0-9_-]+$/D', $handle) !== 1) coreui_team_bridge_fail('invalid_request', 422);
  $sealed = base64_decode(strtr($handle, '-_', '+/'), true);
  $plain = is_string($sealed) ? coreui_secret_open($sealed, 'team-bridge-oauth-request') : null;
  $data = is_string($plain) ? json_decode($plain, true) : null;
  if (!is_array($data) || !is_array($data['p'] ?? null) || !is_int($data['e'] ?? null)) coreui_team_bridge_fail('invalid_request', 422);
  if ($data['e'] < $now) coreui_team_bridge_fail('request_expired', 410);
  return $data['p'];
}

// --- Connection codes and connections ------------------------------------------------------------------------

/** A new connection code: 12 characters of the alphabet, and how it is shown (XXXX-XXXX-XXXX). */
function coreui_team_bridge_oauth_code_new(): string {
  $alphabet = COREUI_TEAM_BRIDGE_OAUTH_CODE_ALPHABET;
  $code = '';
  for ($i = 0; $i < 12; $i++) $code .= $alphabet[random_int(0, strlen($alphabet) - 1)];
  return $code;
}

function coreui_team_bridge_oauth_code_show(string $code): string {
  return implode('-', str_split($code, 4));
}

/** A code as typed (any case, spaces and hyphens), or null when it cannot be one. */
function coreui_team_bridge_oauth_code_read(mixed $typed): ?string {
  if (!is_string($typed) || strlen($typed) > 40) return null;
  $code = strtoupper((string)preg_replace('/[\s-]+/', '', $typed));
  return preg_match('/^[' . COREUI_TEAM_BRIDGE_OAUTH_CODE_ALPHABET . ']{12}$/D', $code) === 1 ? $code : null;
}

function coreui_team_bridge_oauth_code_hash(string $code): string {
  return hash('sha256', 'coreai-team-bridge-invite|' . $code);
}

/** A connection's random subject (the name the OAuth library carries instead of account data). */
function coreui_team_bridge_oauth_subject_new(): string {
  return bin2hex(random_bytes(16));
}

/**
 * Why the account cannot be connected to right now, or null: the bridge is not open for it
 * (bridge_closed), the Inhaber has not released the access from outside (external_access_off), the bridge
 * is paused (bridge_paused), or the account is banned or in lockdown mode (account_locked).
 */
function coreui_team_bridge_oauth_account_refusal(PDO $pdo, int $uid): ?string {
  $settings = coreui_team_bridge_settings($pdo);
  if ($uid <= 0 || !in_array($uid, $settings['accounts'], true)) return 'bridge_closed';
  if (!$settings['external']) return 'external_access_off';
  if ($settings['paused']) return 'bridge_paused';
  $row = coreui_team_bridge_row($pdo, 'SELECT banned_until > NOW() AS banned FROM stu_users WHERE id = ?', [$uid]);
  if ($row === null || (int)($row['banned'] ?? 0) === 1) return 'account_locked';
  $locked = true; // a lockdown state that cannot be read counts as locked
  try { $locked = coreui_security_lockdown($pdo, $uid); } catch (Throwable) {}
  return $locked ? 'account_locked' : null;
}

const COREUI_TEAM_BRIDGE_OAUTH_INVITE_COLUMNS = 'id, user_id, agent_id, hint, scopes, grant_days, created_at, expires_at, used_at, revoked_at';
const COREUI_TEAM_BRIDGE_OAUTH_GRANT_COLUMNS = 'id, user_id, agent_id, client_id, scopes, created_at, expires_at, last_used_at, revoked_at, revoked_reason';

function coreui_team_bridge_oauth_invite_out(array $row, string $now): array {
  $state = 'open';
  if ($row['revoked_at'] !== null) $state = 'revoked';
  elseif ($row['used_at'] !== null) $state = 'used';
  elseif (strcmp((string)$row['expires_at'], $now) <= 0) $state = 'expired';
  return ['invite_id' => (int)$row['id'], 'agent_id' => (int)$row['agent_id'], 'hint' => (string)$row['hint'],
    'scopes' => coreui_team_bridge_token_scopes_read($row['scopes']), 'grant_days' => (int)$row['grant_days'], 'state' => $state,
    'created_at' => (string)$row['created_at'], 'expires_at' => (string)$row['expires_at'], 'used_at' => $row['used_at']];
}

function coreui_team_bridge_oauth_grant_out(array $row, string $now): array {
  $state = 'active';
  if ($row['revoked_at'] !== null) $state = (string)$row['revoked_reason'];
  elseif (strcmp((string)$row['expires_at'], $now) <= 0) $state = 'expired';
  return ['connection_id' => (int)$row['id'], 'agent_id' => (int)$row['agent_id'], 'client_id' => (string)$row['client_id'],
    'client_host' => strtolower((string)parse_url((string)$row['client_id'], PHP_URL_HOST)),
    'scopes' => coreui_team_bridge_token_scopes_read($row['scopes']), 'state' => $state, 'created_at' => (string)$row['created_at'],
    'expires_at' => (string)$row['expires_at'], 'last_used_at' => $row['last_used_at'], 'revoked_at' => $row['revoked_at']];
}

/**
 * A new connection code for a TCI of the account (the owner only, not while paused). $in: scopes (a list of
 * read, write, confirm) and days (1 to 7, default 7): what the connection made with it may do and how long
 * it lasts. The participant connects over MCP (transport 'mcp'; 'test' for a synthetic one). The code is in
 * the answer once ('code'); only its checksum is kept, and it works once within 15 minutes.
 */
function coreui_team_bridge_oauth_invite_issue(PDO $pdo, int $uid, int $actorId, mixed $agentId, array $in): array {
  return coreui_team_bridge_attempt($pdo, $uid, $actorId, 'oauth_invite', 'agent', is_int($agentId) && $agentId > 0 ? $agentId : null,
    static function () use ($pdo, $uid, $actorId, $agentId, $in): array {
      coreui_team_bridge_actor($pdo, $uid, $actorId, 'manage');
      $target = coreui_team_bridge_id($agentId, 'not_found');
      $scopes = coreui_team_bridge_token_scopes($in['scopes'] ?? null);
      $days = $in['days'] ?? COREUI_TEAM_BRIDGE_EXTERNAL_KEY_DAYS;
      [$min, $max] = COREUI_TEAM_BRIDGE_OAUTH_GRANT_DAY_BOUNDS;
      if (!is_int($days) || $days < $min || $days > $max) coreui_team_bridge_fail('invalid_ttl', 422);
      return coreui_team_bridge_tx($pdo, static function () use ($pdo, $uid, $actorId, $target, $scopes, $days): array {
        $agent = coreui_team_bridge_row($pdo, 'SELECT id, kind, transport, enabled FROM stu_team_bridge_agents WHERE id = ? AND user_id = ? FOR UPDATE',
          [$target, $uid]);
        if ($agent === null) coreui_team_bridge_fail('not_found', 404);
        if ($agent['kind'] !== 'tci' || !in_array($agent['transport'], ['mcp', 'test'], true)) coreui_team_bridge_fail('invalid_participant', 422);
        if ((int)$agent['enabled'] !== 1) coreui_team_bridge_fail('participant_disabled', 409);
        $open = coreui_team_bridge_row($pdo, 'SELECT COUNT(*) AS n FROM stu_team_bridge_oauth_invites WHERE agent_id = ? AND user_id = ? '
          . 'AND used_at IS NULL AND revoked_at IS NULL AND expires_at > NOW(3)', [$target, $uid]);
        if ((int)($open['n'] ?? 0) >= COREUI_TEAM_BRIDGE_OAUTH_INVITE_MAX_OPEN) coreui_team_bridge_fail('invite_limit', 409);
        $code = coreui_team_bridge_oauth_code_new();
        $pdo->prepare('INSERT INTO stu_team_bridge_oauth_invites (user_id, agent_id, code_sha256, hint, scopes, grant_days, created_at, expires_at) '
            . 'VALUES (?, ?, ?, ?, ?, ?, NOW(3), NOW(3) + INTERVAL ' . COREUI_TEAM_BRIDGE_OAUTH_INVITE_MINUTES . ' MINUTE)')
          ->execute([$uid, $target, coreui_team_bridge_oauth_code_hash($code), substr($code, 0, 4), implode(',', $scopes), $days]);
        $id = (int)$pdo->lastInsertId();
        coreui_team_bridge_audit($pdo, $uid, $actorId, 'oauth_invite', 'invite', $id, 'ok');
        $now = (string)$pdo->query('SELECT NOW(3)')->fetchColumn();
        $row = coreui_team_bridge_row($pdo, 'SELECT ' . COREUI_TEAM_BRIDGE_OAUTH_INVITE_COLUMNS . ' FROM stu_team_bridge_oauth_invites WHERE id = ?', [$id]);
        return ['code' => coreui_team_bridge_oauth_code_show($code), 'invite' => coreui_team_bridge_oauth_invite_out($row, $now)];
      });
    });
}

/** The account's connection codes and connections, or those of one participant (the owner only; also while paused). */
function coreui_team_bridge_oauth_connections(PDO $pdo, int $uid, int $actorId, mixed $agentId = null): array {
  return coreui_team_bridge_attempt($pdo, $uid, $actorId, 'oauth_list', 'agent', is_int($agentId) && $agentId > 0 ? $agentId : null,
    static function () use ($pdo, $uid, $actorId, $agentId): array {
      coreui_team_bridge_actor($pdo, $uid, $actorId, 'owner_read');
      $target = coreui_team_bridge_id($agentId, 'not_found', true);
      $where = 'WHERE user_id = ?' . ($target === null ? '' : ' AND agent_id = ?');
      $params = $target === null ? [$uid] : [$uid, $target];
      $now = (string)$pdo->query('SELECT NOW(3)')->fetchColumn();
      $invites = coreui_team_bridge_rows($pdo, 'SELECT ' . COREUI_TEAM_BRIDGE_OAUTH_INVITE_COLUMNS . " FROM stu_team_bridge_oauth_invites {$where} ORDER BY id DESC LIMIT 50", $params);
      $grants = coreui_team_bridge_rows($pdo, 'SELECT ' . COREUI_TEAM_BRIDGE_OAUTH_GRANT_COLUMNS . " FROM stu_team_bridge_oauth_grants {$where} ORDER BY id DESC LIMIT 50", $params);
      coreui_team_bridge_audit_read($pdo, $uid, $actorId, 'oauth_list', 'agent', $target);
      return ['invites' => array_map(static fn(array $r): array => coreui_team_bridge_oauth_invite_out($r, $now), $invites),
        'connections' => array_map(static fn(array $r): array => coreui_team_bridge_oauth_grant_out($r, $now), $grants)];
    });
}

/** Withdraws an open connection code (the owner only; also while paused). Again changes nothing. */
function coreui_team_bridge_oauth_invite_revoke(PDO $pdo, int $uid, int $actorId, mixed $inviteId): array {
  return coreui_team_bridge_attempt($pdo, $uid, $actorId, 'oauth_invite_revoke', 'invite', is_int($inviteId) && $inviteId > 0 ? $inviteId : null,
    static function () use ($pdo, $uid, $actorId, $inviteId): array {
      coreui_team_bridge_actor($pdo, $uid, $actorId, 'stop');
      $id = coreui_team_bridge_id($inviteId, 'not_found');
      return coreui_team_bridge_tx($pdo, static function () use ($pdo, $uid, $actorId, $id): array {
        $row = coreui_team_bridge_row($pdo, 'SELECT id, used_at, revoked_at FROM stu_team_bridge_oauth_invites WHERE id = ? AND user_id = ? FOR UPDATE', [$id, $uid]);
        if ($row === null) coreui_team_bridge_fail('not_found', 404);
        $already = $row['revoked_at'] !== null || $row['used_at'] !== null;
        if (!$already) $pdo->prepare('UPDATE stu_team_bridge_oauth_invites SET revoked_at = NOW(3) WHERE id = ? AND user_id = ?')->execute([$id, $uid]);
        coreui_team_bridge_audit($pdo, $uid, $actorId, 'oauth_invite_revoke', 'invite', $id, $already ? 'replayed' : 'ok');
        $now = (string)$pdo->query('SELECT NOW(3)')->fetchColumn();
        $out = coreui_team_bridge_row($pdo, 'SELECT ' . COREUI_TEAM_BRIDGE_OAUTH_INVITE_COLUMNS . ' FROM stu_team_bridge_oauth_invites WHERE id = ?', [$id]);
        return ['invite' => coreui_team_bridge_oauth_invite_out($out, $now), 'replayed' => $already];
      });
    });
}

/**
 * Ends a connection and everything issued for it in one step: its access tokens (their key rows), refresh
 * tokens and unused authorization codes. $reason: 'revoked' (the owner) or 'reuse' (a refresh token or
 * code came a second time). The caller holds the transaction. Returns whether it was still active.
 */
function coreui_team_bridge_oauth_grant_end_tx(PDO $pdo, int $uid, int $grantId, string $reason): bool {
  $row = coreui_team_bridge_row($pdo, 'SELECT id, revoked_at FROM stu_team_bridge_oauth_grants WHERE id = ? AND user_id = ? FOR UPDATE', [$grantId, $uid]);
  if ($row === null || $row['revoked_at'] !== null) return false;
  $pdo->prepare('UPDATE stu_team_bridge_oauth_grants SET revoked_at = NOW(3), revoked_reason = ? WHERE id = ? AND user_id = ?')->execute([$reason, $grantId, $uid]);
  $pdo->prepare("UPDATE stu_team_bridge_tokens t JOIN stu_team_bridge_oauth_tokens o ON o.key_id = t.id SET t.revoked_at = NOW(3), t.revoked_reason = 'revoked' "
      . 'WHERE o.grant_id = ? AND o.user_id = ? AND t.revoked_at IS NULL')->execute([$grantId, $uid]);
  $pdo->prepare('UPDATE stu_team_bridge_oauth_tokens SET revoked_at = NOW(3) WHERE grant_id = ? AND user_id = ? AND revoked_at IS NULL')->execute([$grantId, $uid]);
  return true;
}

/** Disconnects a connection (the owner only; also while paused). Again changes nothing. */
function coreui_team_bridge_oauth_grant_revoke(PDO $pdo, int $uid, int $actorId, mixed $grantId): array {
  return coreui_team_bridge_attempt($pdo, $uid, $actorId, 'oauth_disconnect', 'grant', is_int($grantId) && $grantId > 0 ? $grantId : null,
    static function () use ($pdo, $uid, $actorId, $grantId): array {
      coreui_team_bridge_actor($pdo, $uid, $actorId, 'stop');
      $id = coreui_team_bridge_id($grantId, 'not_found');
      return coreui_team_bridge_tx($pdo, static function () use ($pdo, $uid, $actorId, $id): array {
        $exists = coreui_team_bridge_row($pdo, 'SELECT id FROM stu_team_bridge_oauth_grants WHERE id = ? AND user_id = ?', [$id, $uid]);
        if ($exists === null) coreui_team_bridge_fail('not_found', 404);
        $ended = coreui_team_bridge_oauth_grant_end_tx($pdo, $uid, $id, 'revoked');
        coreui_team_bridge_audit($pdo, $uid, $actorId, 'oauth_disconnect', 'grant', $id, $ended ? 'ok' : 'replayed');
        $now = (string)$pdo->query('SELECT NOW(3)')->fetchColumn();
        $row = coreui_team_bridge_row($pdo, 'SELECT ' . COREUI_TEAM_BRIDGE_OAUTH_GRANT_COLUMNS . ' FROM stu_team_bridge_oauth_grants WHERE id = ?', [$id]);
        return ['connection' => coreui_team_bridge_oauth_grant_out($row, $now), 'replayed' => !$ended];
      });
    });
}

/**
 * The open connection code behind what someone typed, with its participant, or a refusal: invalid_code
 * (unknown, used, withdrawn or expired: the caller learns nothing more), participant_disabled, or why the
 * account cannot be connected to (coreui_team_bridge_oauth_account_refusal). $lock: inside a transaction.
 */
function coreui_team_bridge_oauth_invite_find(PDO $pdo, mixed $typed, bool $lock = false): array {
  $code = coreui_team_bridge_oauth_code_read($typed);
  if ($code === null) coreui_team_bridge_fail('invalid_code', 403);
  $hash = coreui_team_bridge_oauth_code_hash($code);
  $row = coreui_team_bridge_row($pdo, 'SELECT i.id, i.user_id, i.agent_id, i.code_sha256, i.scopes, i.grant_days, i.expires_at > NOW(3) AS live, '
      . 'i.used_at, i.revoked_at, a.alias, a.kind, a.transport, a.enabled FROM stu_team_bridge_oauth_invites i '
      . 'JOIN stu_team_bridge_agents a ON a.id = i.agent_id AND a.user_id = i.user_id WHERE i.code_sha256 = ?' . ($lock ? ' FOR UPDATE' : ''), [$hash]);
  if ($row === null || !hash_equals((string)$row['code_sha256'], $hash) || (int)$row['live'] !== 1 || $row['used_at'] !== null || $row['revoked_at'] !== null) {
    coreui_team_bridge_fail('invalid_code', 403);
  }
  if ($row['kind'] !== 'tci' || !in_array($row['transport'], ['mcp', 'test'], true)) coreui_team_bridge_fail('invalid_code', 403);
  if ((int)$row['enabled'] !== 1) coreui_team_bridge_fail('participant_disabled', 403);
  $refusal = coreui_team_bridge_oauth_account_refusal($pdo, (int)$row['user_id']);
  if ($refusal !== null) coreui_team_bridge_fail($refusal, $refusal === 'bridge_paused' ? 503 : 403);
  $scopes = coreui_team_bridge_token_scopes_read($row['scopes']);
  if ($scopes === []) coreui_team_bridge_fail('invalid_code', 403);
  return ['invite_id' => (int)$row['id'], 'user_id' => (int)$row['user_id'], 'agent_id' => (int)$row['agent_id'], 'alias' => (string)$row['alias'],
    'scopes' => $scopes, 'grant_days' => (int)$row['grant_days']];
}

/**
 * Uses a connection code for a client: the code is spent, a new connection for its participant and the
 * client begins (an earlier active connection of the same participant and client ends: a client connects
 * once). The caller holds the transaction. Returns the connection's id and subject.
 */
function coreui_team_bridge_oauth_grant_begin_tx(PDO $pdo, array $invite, string $clientId, array $bridgeScopes): array {
  $uid = $invite['user_id'];
  $spent = $pdo->prepare('UPDATE stu_team_bridge_oauth_invites SET used_at = NOW(3) WHERE id = ? AND user_id = ? AND used_at IS NULL AND revoked_at IS NULL AND expires_at > NOW(3)');
  $spent->execute([$invite['invite_id'], $uid]);
  if ($spent->rowCount() !== 1) coreui_team_bridge_fail('invalid_code', 403);
  foreach (coreui_team_bridge_rows($pdo, 'SELECT id FROM stu_team_bridge_oauth_grants WHERE agent_id = ? AND user_id = ? AND client_id = ? AND revoked_at IS NULL',
      [$invite['agent_id'], $uid, $clientId]) as $old) {
    coreui_team_bridge_oauth_grant_end_tx($pdo, $uid, (int)$old['id'], 'revoked');
  }
  $subject = coreui_team_bridge_oauth_subject_new();
  $pdo->prepare('INSERT INTO stu_team_bridge_oauth_grants (user_id, agent_id, subject, client_id, scopes, created_at, expires_at) '
      . 'VALUES (?, ?, ?, ?, ?, NOW(3), NOW(3) + INTERVAL ' . (int)$invite['grant_days'] . ' DAY)')
    ->execute([$uid, $invite['agent_id'], $subject, $clientId, implode(',', $bridgeScopes)]);
  return ['grant_id' => (int)$pdo->lastInsertId(), 'subject' => $subject];
}

/**
 * The connection behind a subject while it may still be used: not ended, not expired, its participant
 * switched on and connecting over MCP, its account open, released from outside, not paused and not locked.
 * Null otherwise (the OAuth library then treats its codes and tokens as revoked). $lock: FOR UPDATE.
 */
function coreui_team_bridge_oauth_grant_live(PDO $pdo, string $subject, bool $lock = false): ?array {
  if (preg_match('/^[0-9a-f]{32}$/D', $subject) !== 1) return null;
  $row = coreui_team_bridge_row($pdo, 'SELECT g.id, g.user_id, g.agent_id, g.subject, g.client_id, g.scopes, g.expires_at, g.expires_at > NOW(3) AS live, '
      . 'g.revoked_at, a.kind, a.transport, a.enabled FROM stu_team_bridge_oauth_grants g JOIN stu_team_bridge_agents a ON a.id = g.agent_id AND a.user_id = g.user_id '
      . 'WHERE g.subject = ?' . ($lock ? ' FOR UPDATE' : ''), [$subject]);
  if ($row === null || $row['revoked_at'] !== null || (int)$row['live'] !== 1) return null;
  if ($row['kind'] !== 'tci' || !in_array($row['transport'], ['mcp', 'test'], true) || (int)$row['enabled'] !== 1) return null;
  if (coreui_team_bridge_oauth_account_refusal($pdo, (int)$row['user_id']) !== null) return null;
  $scopes = coreui_team_bridge_token_scopes_read($row['scopes']);
  if ($scopes === []) return null;
  return ['grant_id' => (int)$row['id'], 'user_id' => (int)$row['user_id'], 'agent_id' => (int)$row['agent_id'], 'subject' => (string)$row['subject'],
    'client_id' => (string)$row['client_id'], 'scopes' => $scopes, 'expires_at' => (string)$row['expires_at']];
}

/**
 * For the Inhaber in Admin Core: whether this installation can offer the sign-in at all (an HTTPS address at
 * the root of its host), its addresses, the clients it lets in and their limits, and how many connections of
 * the opened account are active; 0.9.62: the last sign-in attempts. Never a code, a token or the library's key.
 */
function coreui_team_bridge_oauth_admin_state(PDO $pdo, int $level, ?string $address = null): array {
  if ($level !== 0) coreui_team_bridge_fail('owner_only', 403);
  $urls = coreui_team_bridge_oauth_urls($address);
  $settings = coreui_team_bridge_settings($pdo);
  $opened = $settings['accounts'][0] ?? null;
  $active = 0;
  if ($opened !== null) {
    try {
      $row = coreui_team_bridge_row($pdo, 'SELECT COUNT(*) AS n FROM stu_team_bridge_oauth_grants WHERE user_id = ? AND revoked_at IS NULL AND expires_at > NOW(3)', [$opened]);
      $active = (int)($row['n'] ?? 0);
    } catch (Throwable) {
      $active = 0; // migration 074 not applied yet: nothing to count
    }
  }
  return ['available' => $urls !== null, 'urls' => $urls === null ? null : ['issuer' => $urls['issuer'], 'authorize' => $urls['authorize'],
      'token' => $urls['token'], 'resource' => $urls['resource'], 'as_metadata' => $urls['as_metadata'], 'resource_metadata' => $urls['resource_metadata']],
    'clients' => coreui_team_bridge_oauth_clients($pdo), 'max_clients' => COREUI_TEAM_BRIDGE_OAUTH_MAX_CLIENTS,
    'max_redirects' => COREUI_TEAM_BRIDGE_OAUTH_MAX_REDIRECTS, 'cert_ca_max' => COREUI_TEAM_BRIDGE_CERT_CA_MAX, 'active_connections' => $active,
    'attempts' => coreui_team_bridge_oauth_attempts($pdo), 'attempts_days' => intdiv(COREUI_TEAM_BRIDGE_OAUTH_ATTEMPTS_SECONDS, 86400)];
}
