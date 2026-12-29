<?php
declare(strict_types=1);

/*
 * CoreAI 0.9.53: the keys of the team bridge (migration 073).
 *
 * A TCI the account lets in proves who it is with its own key: a random string of 256 bits that CoreAI
 * shows the owner once, when it is made, and never again. Only its SHA-256 checksum is stored. A key
 * belongs to one participant of one account, works for one access (audience: 'rest' for
 * api/team_bridge.php), may do only what its scopes say (read, write, confirm; never manage), and ends by
 * itself (expires_at), when the owner revokes it, or when the owner replaces it (rotation). The account's
 * own participant never has a key: it uses its CoreAI sign-in.
 *
 * A key is never written to the log, the error log or the copy of the account; the log keeps the key's
 * number and what happened.
 *
 * 0.9.56: a key can also last a few hours (ttl_hours, 1 to 24) and lasts at most seven days, because the
 * security check lets the access from outside be released only while every valid key ends within seven
 * days (a key that could never be used is no use); no key works while the Inhaber has not released that
 * access (external_access_off).
 */

require_once __DIR__ . '/team_bridge_store.php';
require_once __DIR__ . '/security_store.php'; // lockdown mode of the account

const COREUI_TEAM_BRIDGE_TOKEN_PREFIX = 'ctb_';
const COREUI_TEAM_BRIDGE_TOKEN_SCOPES = ['read', 'write', 'confirm'];
// The owner issues keys for the REST access only. 0.9.57: keys of the audience 'mcp' are the access tokens of
// an OAuth connection (api/team_bridge_oauth_server.php); only that sign-in makes them, and each works only
// while its connection lasts.
const COREUI_TEAM_BRIDGE_TOKEN_AUDIENCES = ['rest'];
// The transports whose participants may hold a key of an audience.
const COREUI_TEAM_BRIDGE_TOKEN_TRANSPORTS = ['rest' => ['rest', 'test']];
// Short-lived, as the work order asks: seven days by default and at most (0.9.53 to 0.9.55: up to 90), or a
// few hours. The security check of the access from outside asks the same of every valid key.
const COREUI_TEAM_BRIDGE_TOKEN_TTL_DAYS = 7;
const COREUI_TEAM_BRIDGE_TOKEN_TTL_BOUNDS = [1, COREUI_TEAM_BRIDGE_EXTERNAL_KEY_DAYS];
const COREUI_TEAM_BRIDGE_TOKEN_TTL_HOUR_BOUNDS = [1, 24];
// Two keys at a time per participant: one in use and its replacement while a TCI switches over.
const COREUI_TEAM_BRIDGE_TOKEN_MAX_ACTIVE = 2;
// The time a key was last used is updated at most once a minute.
const COREUI_TEAM_BRIDGE_TOKEN_USE_SECONDS = 60;

// --- Rules without the database -----------------------------------------------------------------------

/** A new key: the prefix and 32 random bytes in URL-safe Base64 (47 characters). */
function coreui_team_bridge_token_new(): string {
  return COREUI_TEAM_BRIDGE_TOKEN_PREFIX . rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
}

/** Whether a string has the form of a key at all (nothing else is looked up). */
function coreui_team_bridge_token_shape(mixed $raw): bool {
  return is_string($raw) && preg_match('/^ctb_[A-Za-z0-9_-]{43}$/D', $raw) === 1;
}

function coreui_team_bridge_token_hash(string $raw): string {
  return hash('sha256', $raw);
}

/** The first characters, to tell two keys apart in the list: never enough to guess the rest. */
function coreui_team_bridge_token_hint(string $raw): string {
  return substr($raw, 0, 8);
}

/** The scopes as a list in their fixed order; at least one, each once, only known ones. */
function coreui_team_bridge_token_scopes(mixed $in): array {
  if (!is_array($in) || !array_is_list($in) || $in === [] || count($in) > count(COREUI_TEAM_BRIDGE_TOKEN_SCOPES)) {
    coreui_team_bridge_fail('invalid_scopes', 422);
  }
  foreach ($in as $scope) {
    if (!is_string($scope) || !in_array($scope, COREUI_TEAM_BRIDGE_TOKEN_SCOPES, true)) coreui_team_bridge_fail('invalid_scopes', 422);
  }
  if (count(array_unique($in)) !== count($in)) coreui_team_bridge_fail('invalid_scopes', 422);
  return array_values(array_filter(COREUI_TEAM_BRIDGE_TOKEN_SCOPES, static fn(string $s): bool => in_array($s, $in, true)));
}

/** The scopes stored as text ("read,confirm") back as a list; anything else gives no scope at all. */
function coreui_team_bridge_token_scopes_read(mixed $stored): array {
  if (!is_string($stored) || $stored === '') return [];
  try {
    $list = coreui_team_bridge_token_scopes(explode(',', $stored));
  } catch (CoreuiTeamBridgeError) {
    return [];
  }
  return implode(',', $list) === $stored ? $list : [];
}

/**
 * How many hours a new key lasts: the default of seven days, a whole number of days within the bounds
 * (ttl_days) or a whole number of hours (ttl_hours); never both.
 */
function coreui_team_bridge_token_ttl(mixed $days, mixed $hours = null): int {
  if ($days !== null && $hours !== null) coreui_team_bridge_fail('invalid_ttl', 422);
  if ($hours !== null) {
    [$min, $max] = COREUI_TEAM_BRIDGE_TOKEN_TTL_HOUR_BOUNDS;
    if (!is_int($hours) || $hours < $min || $hours > $max) coreui_team_bridge_fail('invalid_ttl', 422);
    return $hours;
  }
  if ($days === null) return COREUI_TEAM_BRIDGE_TOKEN_TTL_DAYS * 24;
  [$min, $max] = COREUI_TEAM_BRIDGE_TOKEN_TTL_BOUNDS;
  if (!is_int($days) || $days < $min || $days > $max) coreui_team_bridge_fail('invalid_ttl', 422);
  return $days * 24;
}


function coreui_team_bridge_token_audience(mixed $in): string {
  if ($in === null) return 'rest';
  if (!is_string($in) || !in_array($in, COREUI_TEAM_BRIDGE_TOKEN_AUDIENCES, true)) coreui_team_bridge_fail('invalid_audience', 422);
  return $in;
}

/** A key as the owner sees it: its number, hint, use and state; never the key or its checksum. */
function coreui_team_bridge_token_out(array $row, ?string $now = null): array {
  $state = 'active';
  if ($row['revoked_at'] !== null) $state = (string)$row['revoked_reason'];
  elseif ($now !== null && strcmp((string)$row['expires_at'], $now) <= 0) $state = 'expired';
  return ['token_id' => (int)$row['id'], 'agent_id' => (int)$row['agent_id'], 'hint' => (string)$row['hint'],
    'audience' => (string)$row['audience'], 'scopes' => coreui_team_bridge_token_scopes_read($row['scopes']),
    'state' => $state, 'created_at' => (string)$row['created_at'], 'expires_at' => (string)$row['expires_at'],
    'last_used_at' => $row['last_used_at'], 'revoked_at' => $row['revoked_at'],
    'replaced_by' => $row['replaced_by'] === null ? null : (int)$row['replaced_by']];
}

const COREUI_TEAM_BRIDGE_TOKEN_COLUMNS = 'id, user_id, agent_id, hint, audience, scopes, created_at, expires_at, last_used_at, revoked_at, revoked_reason, replaced_by';

// --- The owner: issue, list, replace, revoke ---------------------------------------------------------------

/** The TCI a key is for: a participant of this account that may hold a key of this audience. */
function coreui_team_bridge_token_target(PDO $pdo, int $uid, int $agentId, string $audience): array {
  $agent = coreui_team_bridge_row($pdo,
    'SELECT id, kind, transport, enabled FROM stu_team_bridge_agents WHERE id = ? AND user_id = ? FOR UPDATE', [$agentId, $uid]);
  if ($agent === null) coreui_team_bridge_fail('not_found', 404);
  // The account's own participant signs in to CoreAI; a key would be a second way in for it.
  if ($agent['kind'] !== 'tci' || !in_array($agent['transport'], COREUI_TEAM_BRIDGE_TOKEN_TRANSPORTS[$audience] ?? [], true)) {
    coreui_team_bridge_fail('invalid_participant', 422);
  }
  if ((int)$agent['enabled'] !== 1) coreui_team_bridge_fail('participant_disabled', 409);
  return $agent;
}

/** Saves a new key and returns it with its number. The caller holds the transaction. */
function coreui_team_bridge_token_insert(PDO $pdo, int $uid, int $agentId, string $audience, array $scopes, int $hours): array {
  $raw = coreui_team_bridge_token_new();
  $pdo->prepare('INSERT INTO stu_team_bridge_tokens (user_id, agent_id, token_sha256, hint, audience, scopes, created_at, expires_at) '
      . 'VALUES (?, ?, ?, ?, ?, ?, NOW(3), NOW(3) + INTERVAL ' . (int)$hours . ' HOUR)')
    ->execute([$uid, $agentId, coreui_team_bridge_token_hash($raw), coreui_team_bridge_token_hint($raw), $audience, implode(',', $scopes)]);
  return [(int)$pdo->lastInsertId(), $raw];
}

/** The participant's valid keys of the owner's REST access (the access tokens of a connection do not count). */
function coreui_team_bridge_token_active_count(PDO $pdo, int $uid, int $agentId, int $except = 0): int {
  $row = coreui_team_bridge_row($pdo,
    "SELECT COUNT(*) AS n FROM stu_team_bridge_tokens WHERE agent_id = ? AND user_id = ? AND audience = 'rest' AND revoked_at IS NULL AND expires_at > NOW(3) AND id <> ?",
    [$agentId, $uid, $except]);
  return (int)($row['n'] ?? 0);
}

function coreui_team_bridge_token_one(PDO $pdo, int $uid, int $tokenId): array {
  $row = coreui_team_bridge_row($pdo, 'SELECT ' . COREUI_TEAM_BRIDGE_TOKEN_COLUMNS . ' FROM stu_team_bridge_tokens WHERE id = ? AND user_id = ?', [$tokenId, $uid]);
  return coreui_team_bridge_token_out($row, (string)$pdo->query('SELECT NOW(3)')->fetchColumn());
}

/**
 * A new key for a TCI of the account (the owner only, not while the bridge is paused). $in: scopes (a
 * list of read, write, confirm), ttl_days (1 to 7, default 7) or ttl_hours (1 to 24), audience
 * ('rest'). The key is in the answer once ('token'); nobody can read it again later.
 */
function coreui_team_bridge_token_issue(PDO $pdo, int $uid, int $actorId, mixed $agentId, array $in): array {
  return coreui_team_bridge_attempt($pdo, $uid, $actorId, 'token_issue', 'agent', is_int($agentId) && $agentId > 0 ? $agentId : null,
    static function () use ($pdo, $uid, $actorId, $agentId, $in): array {
      coreui_team_bridge_actor($pdo, $uid, $actorId, 'manage');
      $target = coreui_team_bridge_id($agentId, 'not_found');
      $scopes = coreui_team_bridge_token_scopes($in['scopes'] ?? null);
      $hours = coreui_team_bridge_token_ttl($in['ttl_days'] ?? null, $in['ttl_hours'] ?? null);
      $audience = coreui_team_bridge_token_audience($in['audience'] ?? null);
      return coreui_team_bridge_tx($pdo, static function () use ($pdo, $uid, $actorId, $target, $scopes, $hours, $audience): array {
        coreui_team_bridge_token_target($pdo, $uid, $target, $audience); // locks the participant: two issues take turns
        if (coreui_team_bridge_token_active_count($pdo, $uid, $target) >= COREUI_TEAM_BRIDGE_TOKEN_MAX_ACTIVE) coreui_team_bridge_fail('token_limit', 409);
        [$id, $raw] = coreui_team_bridge_token_insert($pdo, $uid, $target, $audience, $scopes, $hours);
        coreui_team_bridge_audit($pdo, $uid, $actorId, 'token_issue', 'token', $id, 'ok');
        return ['token' => $raw, 'token_info' => coreui_team_bridge_token_one($pdo, $uid, $id)];
      });
    });
}

/**
 * The keys of the account, or of one of its participants (the owner only; also while paused): the keys the
 * owner issued for the REST access. The access tokens of a connection are listed with their connection.
 */
function coreui_team_bridge_tokens(PDO $pdo, int $uid, int $actorId, mixed $agentId = null): array {
  return coreui_team_bridge_attempt($pdo, $uid, $actorId, 'tokens_list', 'agent', is_int($agentId) && $agentId > 0 ? $agentId : null,
    static function () use ($pdo, $uid, $actorId, $agentId): array {
      coreui_team_bridge_actor($pdo, $uid, $actorId, 'owner_read');
      $target = coreui_team_bridge_id($agentId, 'not_found', true);
      $rows = coreui_team_bridge_rows($pdo, 'SELECT ' . COREUI_TEAM_BRIDGE_TOKEN_COLUMNS . " FROM stu_team_bridge_tokens WHERE user_id = ? AND audience = 'rest'"
        . ($target === null ? '' : ' AND agent_id = ?') . ' ORDER BY id DESC LIMIT 200', $target === null ? [$uid] : [$uid, $target]);
      $now = (string)$pdo->query('SELECT NOW(3)')->fetchColumn();
      coreui_team_bridge_audit_read($pdo, $uid, $actorId, 'tokens_list', 'agent', $target);
      return ['tokens' => array_map(static fn(array $row): array => coreui_team_bridge_token_out($row, $now), $rows)];
    });
}

/** Ends a key at once (the owner only; also while paused). Revoking it again changes nothing. */
function coreui_team_bridge_token_revoke(PDO $pdo, int $uid, int $actorId, mixed $tokenId): array {
  return coreui_team_bridge_attempt($pdo, $uid, $actorId, 'token_revoke', 'token', is_int($tokenId) && $tokenId > 0 ? $tokenId : null,
    static function () use ($pdo, $uid, $actorId, $tokenId): array {
      coreui_team_bridge_actor($pdo, $uid, $actorId, 'stop');
      $id = coreui_team_bridge_id($tokenId, 'not_found');
      return coreui_team_bridge_tx($pdo, static function () use ($pdo, $uid, $actorId, $id): array {
        $row = coreui_team_bridge_row($pdo, 'SELECT id, revoked_at FROM stu_team_bridge_tokens WHERE id = ? AND user_id = ? FOR UPDATE', [$id, $uid]);
        if ($row === null) coreui_team_bridge_fail('not_found', 404);
        $already = $row['revoked_at'] !== null;
        if (!$already) {
          $pdo->prepare("UPDATE stu_team_bridge_tokens SET revoked_at = NOW(3), revoked_reason = 'revoked' WHERE id = ? AND user_id = ?")->execute([$id, $uid]);
        }
        coreui_team_bridge_audit($pdo, $uid, $actorId, 'token_revoke', 'token', $id, $already ? 'replayed' : 'ok');
        return ['token_info' => coreui_team_bridge_token_one($pdo, $uid, $id), 'replayed' => $already];
      });
    });
}

/**
 * Replaces an active key with a new one with the same scopes and access (the owner only, not while
 * paused): the old key stops working in the same moment. $in: ttl_days (default 7) or ttl_hours.
 */
function coreui_team_bridge_token_rotate(PDO $pdo, int $uid, int $actorId, mixed $tokenId, array $in): array {
  return coreui_team_bridge_attempt($pdo, $uid, $actorId, 'token_rotate', 'token', is_int($tokenId) && $tokenId > 0 ? $tokenId : null,
    static function () use ($pdo, $uid, $actorId, $tokenId, $in): array {
      coreui_team_bridge_actor($pdo, $uid, $actorId, 'manage');
      $id = coreui_team_bridge_id($tokenId, 'not_found');
      $hours = coreui_team_bridge_token_ttl($in['ttl_days'] ?? null, $in['ttl_hours'] ?? null);
      return coreui_team_bridge_tx($pdo, static function () use ($pdo, $uid, $actorId, $id, $hours): array {
        $old = coreui_team_bridge_row($pdo, 'SELECT agent_id, audience FROM stu_team_bridge_tokens WHERE id = ? AND user_id = ?', [$id, $uid]);
        if ($old === null) coreui_team_bridge_fail('not_found', 404);
        $agentId = (int)$old['agent_id'];
        coreui_team_bridge_token_target($pdo, $uid, $agentId, (string)$old['audience']); // participant first, then the key: the order issue uses
        $old = coreui_team_bridge_row($pdo,
          'SELECT id, audience, scopes, revoked_at, expires_at > NOW(3) AS live FROM stu_team_bridge_tokens WHERE id = ? AND user_id = ? FOR UPDATE', [$id, $uid]);
        if ($old['revoked_at'] !== null || (int)$old['live'] !== 1) coreui_team_bridge_fail('token_inactive', 409);
        $scopes = coreui_team_bridge_token_scopes_read($old['scopes']);
        if ($scopes === []) coreui_team_bridge_fail('token_inactive', 409);
        if (coreui_team_bridge_token_active_count($pdo, $uid, $agentId, $id) >= COREUI_TEAM_BRIDGE_TOKEN_MAX_ACTIVE) coreui_team_bridge_fail('token_limit', 409);
        [$newId, $raw] = coreui_team_bridge_token_insert($pdo, $uid, $agentId, (string)$old['audience'], $scopes, $hours);
        $pdo->prepare("UPDATE stu_team_bridge_tokens SET revoked_at = NOW(3), revoked_reason = 'rotated', replaced_by = ? WHERE id = ? AND user_id = ?")
          ->execute([$newId, $id, $uid]);
        coreui_team_bridge_audit($pdo, $uid, $actorId, 'token_rotate', 'token', $newId, 'ok');
        return ['token' => $raw, 'token_info' => coreui_team_bridge_token_one($pdo, $uid, $newId), 'replaced' => coreui_team_bridge_token_one($pdo, $uid, $id)];
      });
    });
}

// --- A TCI: who holds this key? ----------------------------------------------------------------------------

/**
 * The caller behind a key, for the access $audience: ['via' => 'token', 'user_id', 'agent_id', 'token_id',
 * 'scopes', 'audience', 'expires_at'], and for the MCP access (0.9.58) also 'client_id', the application
 * whose sign-in made the connection (its optional client certificate check needs it). Refused with 401: a string that is no key or no key of this
 * installation (invalid_token), a key of another access (invalid_token), an expired key (token_expired),
 * a revoked or replaced one (token_revoked). Refused with 403: a key of the opened account while the
 * Inhaber has not released the access from outside (external_access_off), and a locked account
 * (account_locked). The refusals of a known key are logged for its account, without
 * the key. Whether the participant may act at all (bridge open, not paused, switched on) is the
 * service's question on every action, not this one's.
 */
function coreui_team_bridge_token_caller(PDO $pdo, mixed $raw, string $audience): array {
  if (!coreui_team_bridge_token_shape($raw)) coreui_team_bridge_fail('invalid_token', 401);
  $hash = coreui_team_bridge_token_hash($raw);
  $row = coreui_team_bridge_row($pdo,
    'SELECT t.id, t.user_id, t.agent_id, t.token_sha256, t.audience, t.scopes, t.expires_at, t.revoked_at, t.expires_at > NOW(3) AS live, '
      . 'u.banned_until > NOW() AS banned FROM stu_team_bridge_tokens t JOIN stu_users u ON u.id = t.user_id WHERE t.token_sha256 = ?', [$hash]);
  if ($row === null || !hash_equals((string)$row['token_sha256'], $hash)) coreui_team_bridge_fail('invalid_token', 401);
  $uid = (int)$row['user_id'];
  $agentId = (int)$row['agent_id'];
  $refuse = static function (string $reason, int $status) use ($pdo, $uid, $agentId, $row): never {
    coreui_team_bridge_audit($pdo, $uid, $agentId, 'token_use', 'token', (int)$row['id'], 'refused', $reason, false);
    coreui_team_bridge_fail($reason, $status);
  };
  if ((string)$row['audience'] !== $audience) $refuse('invalid_token', 401);
  if ($row['revoked_at'] !== null) $refuse('token_revoked', 401);
  if ((int)$row['live'] !== 1) $refuse('token_expired', 401);
  $scopes = coreui_team_bridge_token_scopes_read($row['scopes']);
  if ($scopes === []) $refuse('invalid_token', 401);
  // 0.9.57: the access token of an OAuth connection works only while its connection lasts: not ended by the
  // owner or after a reused refresh token, and not past its end. A connection that cannot be read counts as ended.
  if ($audience === 'mcp') {
    $grant = null;
    try {
      $grant = coreui_team_bridge_row($pdo, "SELECT g.id, g.client_id FROM stu_team_bridge_oauth_tokens o JOIN stu_team_bridge_oauth_grants g ON g.id = o.grant_id AND g.user_id = o.user_id "
        . "WHERE o.key_id = ? AND o.user_id = ? AND o.kind = 'access' AND o.revoked_at IS NULL AND g.agent_id = ? AND g.revoked_at IS NULL AND g.expires_at > NOW(3)",
        [(int)$row['id'], $uid, $agentId]);
    } catch (Throwable) {}
    if ($grant === null) $refuse('token_revoked', 401);
  }
  // No key works until the Inhaber has released the access from outside; the release is given only after
  // the security check (api/team_bridge_store.php), which Admin Core shows again on every visit. A bridge
  // that is not open for the key's account at all says so itself (bridge_closed, in the service).
  $settings = coreui_team_bridge_settings($pdo);
  if (in_array($uid, $settings['accounts'], true) && !$settings['external']) $refuse('external_access_off', 403);
  // A locked account (banned, or in lockdown mode) lets no TCI in, whatever its key says.
  if ((int)($row['banned'] ?? 0) === 1) $refuse('account_locked', 403);
  $locked = true; // a lockdown state that cannot be read counts as locked
  try { $locked = coreui_security_lockdown($pdo, $uid); } catch (Throwable) {}
  if ($locked) $refuse('account_locked', 403);
  try {
    $pdo->prepare('UPDATE stu_team_bridge_tokens SET last_used_at = NOW(3) WHERE id = ? AND user_id = ? AND (last_used_at IS NULL OR last_used_at < NOW(3) - INTERVAL '
        . COREUI_TEAM_BRIDGE_TOKEN_USE_SECONDS . ' SECOND)')
      ->execute([(int)$row['id'], $uid]);
  } catch (Throwable) {
    // The time of use is a hint for the owner; a failed update does not stop the call.
  }
  $caller = ['via' => 'token', 'user_id' => $uid, 'agent_id' => $agentId, 'token_id' => (int)$row['id'], 'scopes' => $scopes,
    'audience' => $audience, 'expires_at' => (string)$row['expires_at']];
  if ($audience === 'mcp') $caller['client_id'] = (string)$grant['client_id'];
  return $caller;
}
