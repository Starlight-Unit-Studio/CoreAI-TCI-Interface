<?php
declare(strict_types=1);

/*
 * CoreAI 0.9.53: the REST access of the team bridge, without HTTP.
 *
 * api/team_bridge.php reads the request, proves who is calling (a TCI's key, or the account's own CoreAI
 * sign-in) and hands the result here. This file only maps an action to the message service
 * (api/team_bridge_store.php) and the keys (api/team_bridge_tokens.php): it checks the action, the
 * method, the key's scopes and that no field is sent that the action does not know, and turns the
 * service's answer or refusal into a status and a JSON body. It reads no request data itself, so the
 * self-test can call it directly, and every rule stays in the service.
 *
 * The logical paths of the work order and their actions here (api/team_bridge.php?action=...):
 *   GET  /status                       status
 *   GET  /threads                      threads
 *   POST /threads                      thread_open         (the account's own sign-in only)
 *   GET  /threads/{id}/messages        messages&thread_id=  (cursor, limit)
 *   POST /threads/{id}/messages        send&thread_id=      (body, request_id, reply_to_id)
 *   POST /messages/{id}/receipt        receipt&message_id=  (status: delivered, read or acknowledged)
 * and, for the account's own sign-in only: thread_close, participant_add, participant_state, tokens,
 * token_issue, token_rotate, token_revoke, and (0.9.57, the OAuth sign-in of an MCP client) connections,
 * connect_code, connect_code_revoke and disconnect.
 */

require_once __DIR__ . '/team_bridge_store.php';
require_once __DIR__ . '/team_bridge_tokens.php';
require_once __DIR__ . '/team_bridge_oauth_store.php';

/*
 * action => [method, the key's scope it needs (null: the account's own sign-in only, never a key),
 *            the query fields it takes besides "action", the body fields it takes]
 * There is no field for a sender, an account or an owner: who is calling comes from the proof alone.
 */
const COREUI_TEAM_BRIDGE_API_ACTIONS = [
  'status' => ['GET', 'read', [], []],
  'threads' => ['GET', 'read', [], []],
  'messages' => ['GET', 'read', ['thread_id', 'cursor', 'limit'], []],
  'send' => ['POST', 'write', ['thread_id'], ['body', 'request_id', 'reply_to_id']],
  'receipt' => ['POST', 'confirm', ['message_id'], ['status']],
  'thread_open' => ['POST', null, [], ['subject', 'members', 'mara_permission']],
  'thread_update' => ['POST', null, ['thread_id'], ['subject', 'members', 'mara_permission']],
  'thread_close' => ['POST', null, ['thread_id'], []],
  'participant_add' => ['POST', null, [], ['alias', 'transport', 'is_test']],
  'participant_state' => ['POST', null, ['agent_id'], ['enabled']],
  'tokens' => ['GET', null, ['agent_id'], []],
  'token_issue' => ['POST', null, ['agent_id'], ['scopes', 'ttl_days', 'ttl_hours']],
  'token_rotate' => ['POST', null, ['token_id'], ['ttl_days', 'ttl_hours']],
  'token_revoke' => ['POST', null, ['token_id'], []],
  'connections' => ['GET', null, ['agent_id'], []],
  'connect_code' => ['POST', null, ['agent_id'], ['scopes', 'days']],
  'connect_code_revoke' => ['POST', null, ['invite_id'], []],
  'disconnect' => ['POST', null, ['connection_id'], []],
];

// The name of an action in the bridge log, as the service writes it, so a refusal before the service is
// asked reads the same and a refused send counts towards the sends per minute like the service's own.
const COREUI_TEAM_BRIDGE_API_LOG_NAMES = ['messages' => 'messages_read', 'send' => 'message_send', 'threads' => 'threads_list', 'tokens' => 'tokens_list',
  'connections' => 'oauth_list', 'connect_code' => 'oauth_invite', 'connect_code_revoke' => 'oauth_invite_revoke', 'disconnect' => 'oauth_disconnect'];

// The HTTP side: the largest request body read (a message of 32 KiB written as \u escapes fits), and the
// failed key attempts per network before the access answers 429 for a while.
const COREUI_TEAM_BRIDGE_HTTP_BODY_MAX = 262144;
const COREUI_TEAM_BRIDGE_HTTP_AUTH_FAILS = 20;
const COREUI_TEAM_BRIDGE_HTTP_AUTH_WINDOW = 900;
const COREUI_TEAM_BRIDGE_HTTP_REALM = 'coreai-team-bridge';

/** A number in the query ("12") as a number; anything else stays as it is and the service refuses it. */
function coreui_team_bridge_api_int(mixed $value): mixed {
  if (is_string($value) && preg_match('/^[1-9][0-9]{0,18}$/D', $value)) {
    $id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if (is_int($id)) return $id;
  }
  return $value;
}

/**
 * Runs one action for a caller proven by the HTTP side:
 *   ['via' => 'token', 'user_id', 'agent_id', 'scopes', 'expires_at', ...] (a TCI's key), or
 *   ['via' => 'session', 'user_id'] (the account's own sign-in; its participant is the account itself).
 * Returns ['status' => HTTP status, 'body' => array].
 */
function coreui_team_bridge_api(PDO $pdo, array $caller, string $method, array $query, array $body): array {
  try {
    $action = $query['action'] ?? null;
    if (!is_string($action) || !array_key_exists($action, COREUI_TEAM_BRIDGE_API_ACTIONS)) coreui_team_bridge_fail('unknown_action', 404);
    [$verb, $scope, $queryKeys, $bodyKeys] = COREUI_TEAM_BRIDGE_API_ACTIONS[$action];
    if ($method !== $verb) coreui_team_bridge_fail('method_not_allowed', 405);
    $via = $caller['via'] ?? null;
    $uid = (int)($caller['user_id'] ?? 0);
    if ($via === 'token') $agentId = (int)($caller['agent_id'] ?? 0);
    elseif ($via === 'session') $agentId = coreui_team_bridge_person_agent($pdo, $uid)['agent_id'];
    else coreui_team_bridge_fail('not_authenticated', 401);
    if ($uid <= 0 || $agentId <= 0) coreui_team_bridge_fail('not_authenticated', 401);

    // Refusals before the service is asked are logged like the service's own.
    $logName = COREUI_TEAM_BRIDGE_API_LOG_NAMES[$action] ?? $action;
    $refuse = static function (string $reason, int $status) use ($pdo, $uid, $agentId, $logName): never {
      coreui_team_bridge_audit($pdo, $uid, $agentId, $logName, '', null, 'refused', $reason, false);
      coreui_team_bridge_fail($reason, $status);
    };
    if ($via === 'token') {
      // A key never manages the bridge, whatever it asks for, and does only what its scopes say.
      if ($scope === null) $refuse('manage_not_allowed', 403);
      if (!in_array($scope, (array)($caller['scopes'] ?? []), true)) $refuse('scope_missing', 403);
    }
    if (array_is_list($body) && $body !== []) $refuse('invalid_json', 400);
    foreach (array_keys($query) as $key) {
      if ($key !== 'action' && !in_array($key, $queryKeys, true)) $refuse('unknown_field', 422);
    }
    foreach (array_keys($body) as $key) {
      if (!in_array($key, $bodyKeys, true)) $refuse('unknown_field', 422);
    }
    $q = static fn(string $key): mixed => coreui_team_bridge_api_int($query[$key] ?? null);

    $status = 200;
    switch ($action) {
      case 'status':
        $result = coreui_team_bridge_status($pdo, $uid, $agentId);
        if ($via === 'token') $result['access'] = ['audience' => (string)($caller['audience'] ?? ''), 'scopes' => array_values((array)$caller['scopes']),
          'expires_at' => (string)($caller['expires_at'] ?? '')];
        break;
      case 'threads':
        $result = coreui_team_bridge_threads($pdo, $uid, $agentId);
        break;
      case 'messages':
        $result = coreui_team_bridge_messages($pdo, $uid, $agentId, $q('thread_id'), $query['cursor'] ?? null, $query['limit'] ?? null);
        break;
      case 'send':
        $result = coreui_team_bridge_send($pdo, $uid, $agentId, $q('thread_id'), $body['body'] ?? null, $body['request_id'] ?? null, $body['reply_to_id'] ?? null);
        $status = $result['replayed'] ? 200 : 201;
        break;
      case 'receipt':
        $result = coreui_team_bridge_receipt($pdo, $uid, $agentId, $q('message_id'), $body['status'] ?? null);
        break;
      case 'thread_open':
        $result = ['thread' => coreui_team_bridge_thread_open($pdo, $uid, $agentId, $body['subject'] ?? null, $body['members'] ?? null, $body['mara_permission'] ?? null)];
        $status = 201;
        break;
      case 'thread_update':
        $result = ['thread' => coreui_team_bridge_thread_update($pdo, $uid, $agentId, $q('thread_id'), $body['subject'] ?? null, $body['members'] ?? null, $body['mara_permission'] ?? null)];
        break;
      case 'thread_close':
        $result = ['thread' => coreui_team_bridge_thread_close($pdo, $uid, $agentId, $q('thread_id'))];
        break;
      case 'participant_add':
        $in = ['alias' => $body['alias'] ?? null, 'transport' => $body['transport'] ?? null];
        if (array_key_exists('is_test', $body)) {
          if (!is_bool($body['is_test'])) $refuse('invalid_request', 422);
          $in['is_test'] = $body['is_test'];
        }
        $result = ['participant' => coreui_team_bridge_agent_add($pdo, $uid, $agentId, $in)];
        $status = 201;
        break;
      case 'participant_state':
        if (!is_bool($body['enabled'] ?? null)) $refuse('invalid_request', 422);
        $result = ['participant' => coreui_team_bridge_agent_set_enabled($pdo, $uid, $agentId, $q('agent_id'), $body['enabled'])];
        break;
      case 'tokens':
        $result = coreui_team_bridge_tokens($pdo, $uid, $agentId, $q('agent_id'));
        break;
      case 'token_issue':
        $result = coreui_team_bridge_token_issue($pdo, $uid, $agentId, $q('agent_id'),
          ['scopes' => $body['scopes'] ?? null, 'ttl_days' => $body['ttl_days'] ?? null, 'ttl_hours' => $body['ttl_hours'] ?? null]);
        $status = 201;
        break;
      case 'token_rotate':
        $result = coreui_team_bridge_token_rotate($pdo, $uid, $agentId, $q('token_id'),
          ['ttl_days' => $body['ttl_days'] ?? null, 'ttl_hours' => $body['ttl_hours'] ?? null]);
        $status = 201;
        break;
      case 'token_revoke':
        $result = coreui_team_bridge_token_revoke($pdo, $uid, $agentId, $q('token_id'));
        break;
      case 'connections':
        $result = coreui_team_bridge_oauth_connections($pdo, $uid, $agentId, $q('agent_id'));
        break;
      case 'connect_code':
        $result = coreui_team_bridge_oauth_invite_issue($pdo, $uid, $agentId, $q('agent_id'),
          ['scopes' => $body['scopes'] ?? null] + (array_key_exists('days', $body) ? ['days' => $body['days']] : []));
        $status = 201;
        break;
      case 'connect_code_revoke':
        $result = coreui_team_bridge_oauth_invite_revoke($pdo, $uid, $agentId, $q('invite_id'));
        break;
      case 'disconnect':
        $result = coreui_team_bridge_oauth_grant_revoke($pdo, $uid, $agentId, $q('connection_id'));
        break;
      default:
        coreui_team_bridge_fail('unknown_action', 404);
    }
    return ['status' => $status, 'body' => ['ok' => true] + $result];
  } catch (CoreuiTeamBridgeError $e) {
    return ['status' => $e->status, 'body' => ['ok' => false, 'error' => $e->reason]];
  }
}

// --- The HTTP side's rules (pure; api/team_bridge.php uses them) --------------------------------------------

/**
 * The key in an Authorization header: null without the header; '' for anything that is not "Bearer <key>"
 * (refused as invalid_token, like a wrong key).
 */
function coreui_team_bridge_http_bearer(string $header): ?string {
  if ($header === '') return null;
  return preg_match('/^Bearer +([^\s]+) *$/iD', $header, $m) === 1 ? $m[1] : '';
}

/**
 * The request body: nothing for GET; for POST a JSON object (or nothing), sent as application/json.
 * $raw holds at most one byte more than the limit, so a longer body is recognised without reading it all.
 */
function coreui_team_bridge_http_body(string $method, string $contentType, string $raw): array {
  if ($method !== 'POST') return [];
  if (strlen($raw) > COREUI_TEAM_BRIDGE_HTTP_BODY_MAX) coreui_team_bridge_fail('request_too_large', 413);
  if (trim($raw) === '') return [];
  if (preg_match('~^application/json\s*(;|$)~i', trim($contentType)) !== 1) coreui_team_bridge_fail('unsupported_media_type', 415);
  try {
    $object = json_decode($raw, false, 16, JSON_THROW_ON_ERROR);
    if (!$object instanceof stdClass) coreui_team_bridge_fail('invalid_json', 400);
    $data = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
  } catch (JsonException) {
    coreui_team_bridge_fail('invalid_json', 400);
  }
  return is_array($data) ? $data : [];
}

/** JSON for the answer: "<", ">", "&" and quotes as \u escapes, so a text never turns into markup. */
function coreui_team_bridge_http_json(array $body): string {
  $json = json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
    | JSON_INVALID_UTF8_SUBSTITUTE);
  return is_string($json) ? $json : '{"ok":false,"error":"server_error"}';
}

/** Headers for a status: how a key holder learns that its key was refused, and when to try again. */
function coreui_team_bridge_http_headers(int $status, bool $tokenPath, string $reason = ''): array {
  $headers = [];
  if ($status === 401 && $tokenPath) {
    $headers['WWW-Authenticate'] = 'Bearer realm="' . COREUI_TEAM_BRIDGE_HTTP_REALM . '", error="invalid_token"';
  }
  if ($status === 405) $headers['Allow'] = 'GET, POST';
  if ($status === 429) $headers['Retry-After'] = $reason === 'rate_limited' ? '60' : '900';
  if ($status === 503) $headers['Retry-After'] = $reason === 'bridge_paused' ? '300' : '30';
  return $headers;
}
