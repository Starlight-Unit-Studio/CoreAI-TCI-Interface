<?php
declare(strict_types=1);

/*
 * CoreAI 0.9.52: the team bridge (Team-Brücke), the message service under every way into it.
 *
 * One account keeps its own bridge: participants (the account itself and the TCIs it lets in), threads,
 * messages and the recipients' confirmations, in the tables of migration 072. Every transport (the CoreAI
 * page, a REST client, an MCP client) is only a thin adapter: it proves who is calling and passes the
 * account number and the participant number here. This file decides everything else, the same way for
 * every transport: who may read, write, confirm and manage, which text is accepted, how often, and what
 * is logged. Nothing here runs a Core, a tool, a command or a request to another service; a message is
 * text for people and TCIs to read, never an instruction to CoreAI.
 *
 * 0.9.53: the REST access (api/team_bridge.php through api/team_bridge_api.php) is the first transport; a
 * TCI proves who it is with its own key (api/team_bridge_tokens.php). The page and the admin view follow.
 *
 * 0.9.56: a key works only while the Inhaber has released the access from outside (the setting's
 * "external"), and the Inhaber can release it only when the security check below passes: the
 * installation has an HTTPS address, the opened account is ready, and every valid key ends within days.
 */

require_once __DIR__ . '/security_store.php'; // lockdown mode and sign-in methods of the opened account
require_once __DIR__ . '/personal_tci_store.php'; // identity and active state of the account's personal TCI
require_once __DIR__ . '/abuse_guard.php'; // the proxies CoreAI trusts, for the HTTPS hint of the check

/** A refused action: a short code for the caller and the HTTP status a transport answers with. */
final class CoreuiTeamBridgeError extends RuntimeException {
  public function __construct(public readonly string $reason, public readonly int $status) { parent::__construct($reason); }
}

const COREUI_TEAM_BRIDGE_SETTING = 'team_bridge_settings';
// Starting values from the work order; the owner can change them within the bounds below.
const COREUI_TEAM_BRIDGE_DEFAULT_LIMITS = ['body_bytes' => 8192, 'read_max' => 50, 'sends_per_minute' => 10];
const COREUI_TEAM_BRIDGE_LIMIT_BOUNDS = ['body_bytes' => [512, 32768], 'read_max' => [1, 200], 'sends_per_minute' => [1, 120]];
const COREUI_TEAM_BRIDGE_TCI_TRANSPORTS = ['mcp', 'rest', 'internal', 'test'];
const COREUI_TEAM_BRIDGE_RECEIPT_STEPS = ['delivered', 'read', 'acknowledged'];
const COREUI_TEAM_BRIDGE_MAX_MEMBERS = 20;
const COREUI_TEAM_BRIDGE_PERMISSIONS = ['read', 'send', 'write'];

function coreui_team_bridge_can_read(?string $permission): bool { return in_array($permission, ['read', 'write'], true); }
function coreui_team_bridge_can_send(?string $permission): bool { return in_array($permission, ['send', 'write'], true); }
// The work order opens the bridge for one explicitly chosen account at first. The tables keep every
// account apart all the same; allowing more is a later decision of the owner, not a setting.
const COREUI_TEAM_BRIDGE_MAX_ACCOUNTS = 1;
// The account's own participant until the owner gives it another name: a role, never a person's name
// or e-mail address, because the TCIs let in see it.
const COREUI_TEAM_BRIDGE_PERSON_ALIAS = 'Inhaber';
// A participant that keeps asking for the same thing is logged once a minute for it, not on every call.
const COREUI_TEAM_BRIDGE_READ_LOG_SECONDS = 60;
// While the access from outside is released, no valid key may last longer than this (test operation).
const COREUI_TEAM_BRIDGE_EXTERNAL_KEY_DAYS = 7;
// The path of the REST access below the installation's address.
const COREUI_TEAM_BRIDGE_REST_PATH = '/api/team_bridge.php';

function coreui_team_bridge_fail(string $reason, int $status): never {
  throw new CoreuiTeamBridgeError($reason, $status);
}

// --- Rules without the database -----------------------------------------------------------------------

/**
 * The installation's bridge setting. Fails closed: a missing or broken setting opens the bridge for
 * nobody. "accounts" are the account numbers the owner opened it for; "paused" stops every action of
 * a TCI and every change, the account itself can still read; "external" (0.9.56) lets keys in at all.
 * A setting saved before 0.9.56 has no "external" and lets no key in until the Inhaber releases it.
 */
function coreui_team_bridge_settings_decode(mixed $raw): array {
  $closed = ['valid' => false, 'accounts' => [], 'paused' => false, 'limits' => COREUI_TEAM_BRIDGE_DEFAULT_LIMITS, 'external' => false];
  if (!is_string($raw) || $raw === '') return $closed;
  $data = json_decode($raw, true);
  if (!is_array($data) || ($data['version'] ?? null) !== 1) return $closed;
  try {
    return ['valid' => true] + coreui_team_bridge_settings_normalise($data);
  } catch (CoreuiTeamBridgeError) {
    return $closed;
  }
}

/** Checks a setting the owner wants to save (or one read back); throws invalid_settings. */
function coreui_team_bridge_settings_normalise(array $in): array {
  $accounts = $in['accounts'] ?? [];
  if (!is_array($accounts) || !array_is_list($accounts) || count($accounts) > COREUI_TEAM_BRIDGE_MAX_ACCOUNTS) coreui_team_bridge_fail('invalid_settings', 422);
  $ids = [];
  foreach ($accounts as $id) {
    if (!is_int($id) || $id <= 0) coreui_team_bridge_fail('invalid_settings', 422);
    $ids[$id] = $id;
  }
  $paused = $in['paused'] ?? false;
  if (!is_bool($paused)) coreui_team_bridge_fail('invalid_settings', 422);
  $limits = COREUI_TEAM_BRIDGE_DEFAULT_LIMITS;
  $given = $in['limits'] ?? [];
  if (!is_array($given)) coreui_team_bridge_fail('invalid_settings', 422);
  foreach ($given as $key => $value) {
    if (!isset(COREUI_TEAM_BRIDGE_LIMIT_BOUNDS[$key]) || !is_int($value)) coreui_team_bridge_fail('invalid_settings', 422);
    [$min, $max] = COREUI_TEAM_BRIDGE_LIMIT_BOUNDS[$key];
    if ($value < $min || $value > $max) coreui_team_bridge_fail('invalid_settings', 422);
    $limits[$key] = $value;
  }
  $external = $in['external'] ?? false;
  if (!is_bool($external)) coreui_team_bridge_fail('invalid_settings', 422);
  sort($ids);
  // Released for nobody is no release: a closed bridge lets no key in.
  return ['accounts' => array_values($ids), 'paused' => $paused, 'limits' => $limits, 'external' => $external && $ids !== []];
}

/**
 * The installation's own address (COREUI_PUBLIC_URL, STU_PUBLIC_BASE_URL; or $raw) when TCIs may use it from
 * outside: HTTPS, a host name or address that is not this machine, no user name, query or fragment, and
 * at most a plain path. Returned without a trailing slash; null for anything else (pure).
 */
function coreui_team_bridge_public_base(?string $raw = null): ?string {
  $raw = rtrim(trim($raw ?? (defined('STU_PUBLIC_BASE_URL') ? (string)STU_PUBLIC_BASE_URL : '')), '/');
  if ($raw === '' || strlen($raw) > 512 || preg_match('~[\s\\\\]~', $raw) === 1) return null;
  $parts = parse_url($raw);
  if (!is_array($parts) || strtolower((string)($parts['scheme'] ?? '')) !== 'https') return null;
  foreach (['user', 'pass', 'query', 'fragment'] as $key) if (isset($parts[$key])) return null;
  $host = strtolower((string)($parts['host'] ?? ''));
  $ip = trim($host, '[]');
  if (filter_var($ip, FILTER_VALIDATE_IP) !== false) {
    if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_RES_RANGE) === false) return null; // this machine (127.x, ::1) and other reserved ranges
  } elseif (preg_match('~^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)*[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$~D', $host) !== 1
      || $host === 'localhost' || str_ends_with($host, '.localhost')) {
    return null;
  }
  $path = (string)($parts['path'] ?? '');
  if ($path !== '' && (preg_match('#^(?:/[A-Za-z0-9._~-]+)+$#D', $path) !== 1 || preg_match('#/\.\.?(?:/|$)#', $path) === 1)) return null;
  return $raw;
}

/** The REST access at the installation's address, or null without a usable HTTPS address (pure). */
function coreui_team_bridge_endpoint(?string $raw = null): ?string {
  $base = coreui_team_bridge_public_base($raw);
  return $base === null ? null : $base . COREUI_TEAM_BRIDGE_REST_PATH;
}

/**
 * Whether this request reached CoreAI over HTTPS: directly, or through a proxy CoreAI trusts that says
 * so in X-Forwarded-Proto (pure apart from the list of trusted proxies).
 */
function coreui_team_bridge_request_https(array $server): bool {
  if (!empty($server['HTTPS']) && strtolower((string)$server['HTTPS']) !== 'off') return true;
  $remote = coreui_ip_normalise((string)($server['REMOTE_ADDR'] ?? ''));
  if ($remote === '') return false;
  $trusted = false;
  foreach (coreui_trusted_proxies() as $cidr) if (coreui_ip_in_cidr($remote, (string)$cidr)) $trusted = true;
  $proto = strtolower(trim(explode(',', (string)($server['HTTP_X_FORWARDED_PROTO'] ?? ''))[0]));
  return $trusted && $proto === 'https';
}

/**
 * The security check before the access from outside is released, for the setting $settings (the stored
 * one, or the one the Inhaber wants to save). Required: the installation has a usable HTTPS address
 * (https_address), the opened account is a real account that is not banned or in lockdown mode
 * (account_ready), and no valid key of it lasts more than seven more days (short_keys). Shown, not
 * required: the limits are no looser than the defaults (limits), this request came over HTTPS
 * (request_https) and to the installation's host (request_host), and the account signs in with a second
 * factor (second_factor). Numbers and yes or no only; never a key, a name or an e-mail address.
 * $address is the installation's address (STU_PUBLIC_BASE_URL) unless a self-test gives its own.
 */
function coreui_team_bridge_external_check(PDO $pdo, array $settings, array $server, ?string $address = null): array {
  $base = coreui_team_bridge_public_base($address);
  $account = $settings['accounts'][0] ?? null;
  $accountOk = false;
  $second = false;
  $active = 0;
  $long = 0;
  if (is_int($account)) {
    $row = coreui_team_bridge_row($pdo, 'SELECT is_guest, banned_until > NOW() AS banned FROM stu_users WHERE id = ?', [$account]);
    $locked = true; // a lockdown state that cannot be read counts as locked
    $methods = [];
    try {
      $methods = coreui_security_methods($pdo, $account);
      $locked = !empty($methods['lockdown']);
    } catch (Throwable) {}
    $accountOk = $row !== null && (int)$row['is_guest'] === 0 && (int)($row['banned'] ?? 0) !== 1 && !$locked;
    $second = !empty($methods['totp']) || !empty($methods['email']) || (int)($methods['passkeys'] ?? 0) > 0;
    $keys = coreui_team_bridge_row($pdo, 'SELECT COUNT(*) AS n, COALESCE(SUM(expires_at > NOW(3) + INTERVAL ' . COREUI_TEAM_BRIDGE_EXTERNAL_KEY_DAYS
      . ' DAY), 0) AS long_n FROM stu_team_bridge_tokens WHERE user_id = ? AND revoked_at IS NULL AND expires_at > NOW(3)', [$account]);
    $active = (int)($keys['n'] ?? 0);
    $long = (int)($keys['long_n'] ?? 0);
  }
  $loose = [];
  foreach (COREUI_TEAM_BRIDGE_DEFAULT_LIMITS as $key => $default) {
    if ((int)($settings['limits'][$key] ?? $default) > $default) $loose[] = $key;
  }
  $host = strtolower((string)($server['HTTP_HOST'] ?? ''));
  $baseHost = '';
  if ($base !== null) {
    $parts = parse_url($base);
    $baseHost = strtolower((string)($parts['host'] ?? '')) . (isset($parts['port']) ? ':' . (int)$parts['port'] : '');
  }
  $items = [
    ['id' => 'https_address', 'required' => true, 'ok' => $base !== null],
    ['id' => 'account_ready', 'required' => true, 'ok' => $accountOk],
    ['id' => 'short_keys', 'required' => true, 'ok' => $long === 0, 'active' => $active, 'long' => $long, 'max_days' => COREUI_TEAM_BRIDGE_EXTERNAL_KEY_DAYS],
    ['id' => 'limits', 'required' => false, 'ok' => $loose === [], 'looser' => $loose],
    ['id' => 'request_https', 'required' => false, 'ok' => coreui_team_bridge_request_https($server)],
    ['id' => 'request_host', 'required' => false, 'ok' => $baseHost !== '' && $host === $baseHost],
    ['id' => 'second_factor', 'required' => false, 'ok' => $second],
  ];
  $ready = true;
  foreach ($items as $item) if ($item['required'] && !$item['ok']) $ready = false;
  return ['ready' => $ready, 'items' => $items, 'endpoint' => coreui_team_bridge_endpoint($address)];
}

/** A participant's name as others see it: letters, digits, space, dot, underscore, hyphen; 1 to 48 characters. */
function coreui_team_bridge_alias(mixed $value): string {
  if (!is_string($value)) coreui_team_bridge_fail('invalid_alias', 422);
  $alias = trim($value);
  if ($alias === '' || !mb_check_encoding($alias, 'UTF-8') || mb_strlen($alias, 'UTF-8') > 48
      || !preg_match('/^[\p{L}\p{N}](?:[\p{L}\p{N} ._-]*[\p{L}\p{N}])?$/u', $alias) || str_contains($alias, '  ')) {
    coreui_team_bridge_fail('invalid_alias', 422);
  }
  return $alias;
}

/** A thread's subject: one line, 1 to 160 characters. */
function coreui_team_bridge_subject(mixed $value): string {
  if (!is_string($value)) coreui_team_bridge_fail('invalid_subject', 422);
  $subject = trim($value);
  if ($subject === '' || !mb_check_encoding($subject, 'UTF-8') || mb_strlen($subject, 'UTF-8') > 160
      || preg_match('/[\x00-\x1F\x7F]/', $subject)) {
    coreui_team_bridge_fail('invalid_subject', 422);
  }
  return $subject;
}

/**
 * A message's text, kept exactly as sent: valid UTF-8, not only spaces, no control characters except
 * tab and line breaks, at most $maxBytes bytes (too long: body_too_long, so the sender can shorten it).
 */
function coreui_team_bridge_body(mixed $value, int $maxBytes): string {
  if (!is_string($value) || !mb_check_encoding($value, 'UTF-8')) coreui_team_bridge_fail('invalid_body', 422);
  if (strlen($value) > $maxBytes) coreui_team_bridge_fail('body_too_long', 422);
  if (trim($value) === '' || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $value)) coreui_team_bridge_fail('invalid_body', 422);
  return $value;
}

/** The sender's key for one send: 1 to 64 of A-Z a-z 0-9 . _ : - (case counts). */
function coreui_team_bridge_request_id(mixed $value): string {
  if (!is_string($value) || !preg_match('/^[A-Za-z0-9][A-Za-z0-9._:-]{0,63}$/D', $value)) coreui_team_bridge_fail('invalid_request_id', 422);
  return $value;
}

/** A positive record number from a transport (a number or a string of digits), or null when absent. */
function coreui_team_bridge_id(mixed $value, string $reason, bool $optional = false): ?int {
  if ($optional && ($value === null || $value === '' || $value === 0 || $value === '0')) return null;
  if (is_int($value) && $value > 0) return $value;
  if (is_string($value) && preg_match('/^[1-9][0-9]{0,18}$/D', $value)) {
    $id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]); // false above the largest number
    if (is_int($id)) return $id;
  }
  coreui_team_bridge_fail($reason, 422);
}

/**
 * The next times of a receipt (pure). The steps only move forward: a later step fills the earlier ones
 * that are still empty with the same time, an earlier or the same step changes nothing (null).
 */
function coreui_team_bridge_receipt_next(array $row, string $step, string $now): ?array {
  $at = array_search($step, COREUI_TEAM_BRIDGE_RECEIPT_STEPS, true);
  if ($at === false) coreui_team_bridge_fail('invalid_receipt', 422);
  $cols = ['delivered_at', 'read_at', 'acknowledged_at'];
  $next = [];
  $changed = false;
  foreach ($cols as $i => $col) {
    $value = $row[$col] ?? null;
    if ($i <= $at && $value === null) { $value = $now; $changed = true; }
    $next[$col] = $value;
  }
  return $changed ? $next : null;
}

/** The step a receipt has reached: sent (nothing confirmed yet), delivered, read or acknowledged. */
function coreui_team_bridge_receipt_state(array $row): string {
  if (($row['acknowledged_at'] ?? null) !== null) return 'acknowledged';
  if (($row['read_at'] ?? null) !== null) return 'read';
  if (($row['delivered_at'] ?? null) !== null) return 'delivered';
  return 'sent';
}

// --- Database helpers -----------------------------------------------------------------------------------

/** Runs $fn in a transaction, or in a savepoint when the caller already holds one. */
function coreui_team_bridge_tx(PDO $pdo, callable $fn): mixed {
  $outer = $pdo->inTransaction();
  if ($outer) $pdo->exec('SAVEPOINT coreui_team_bridge'); else $pdo->beginTransaction();
  try {
    $result = $fn();
    if ($outer) $pdo->exec('RELEASE SAVEPOINT coreui_team_bridge'); else $pdo->commit();
    return $result;
  } catch (Throwable $e) {
    if ($outer) { try { $pdo->exec('ROLLBACK TO SAVEPOINT coreui_team_bridge'); } catch (Throwable) {} }
    elseif ($pdo->inTransaction()) $pdo->rollBack();
    throw $e;
  }
}

function coreui_team_bridge_row(PDO $pdo, string $sql, array $params): ?array {
  $st = $pdo->prepare($sql);
  $st->execute($params);
  $row = $st->fetch(PDO::FETCH_ASSOC);
  return is_array($row) ? $row : null;
}

function coreui_team_bridge_rows(PDO $pdo, string $sql, array $params): array {
  $st = $pdo->prepare($sql);
  $st->execute($params);
  return $st->fetchAll(PDO::FETCH_ASSOC);
}

/** The installation's setting from the database; closed when it cannot be read. */
function coreui_team_bridge_settings(PDO $pdo): array {
  try {
    $st = $pdo->prepare('SELECT value FROM stu_app_settings WHERE k = ?');
    $st->execute([COREUI_TEAM_BRIDGE_SETTING]);
    return coreui_team_bridge_settings_decode($st->fetchColumn());
  } catch (Throwable) {
    return coreui_team_bridge_settings_decode(null);
  }
}

/**
 * One log row: who (participant number, when it belongs to the account), what, on which record, how it
 * ended and why. Never a text, a subject, a key or a token. $strict: inside the action's own transaction,
 * a failed log row fails the action; outside it (a refusal), the refusal still stands.
 */
function coreui_team_bridge_audit(PDO $pdo, int $uid, ?int $agentId, string $action, string $resource, ?int $resourceId,
                                  string $result, string $reason = '', bool $strict = true): void {
  try {
    if ($agentId !== null && !$strict) {
      $known = coreui_team_bridge_row($pdo, 'SELECT id FROM stu_team_bridge_agents WHERE id = ? AND user_id = ?', [$agentId, $uid]);
      if ($known === null) $agentId = null;
    }
    $pdo->prepare('INSERT INTO stu_team_bridge_audit (user_id, agent_id, action, resource, resource_id, result, reason) VALUES (?, ?, ?, ?, ?, ?, ?)')
      ->execute([$uid, $agentId, substr($action, 0, 24), substr($resource, 0, 8), $resourceId, substr($result, 0, 8), substr($reason, 0, 40)]);
  } catch (Throwable $e) {
    if ($strict) throw $e;
    if (function_exists('stu__log_error')) stu__log_error(['type' => 'team_bridge_audit_failed', 'action' => $action]);
  }
}

/**
 * A read that went through. Logged once a minute per participant, action and record, so a TCI that asks
 * every few seconds does not fill the log; refusals are always logged.
 */
function coreui_team_bridge_audit_read(PDO $pdo, int $uid, int $agentId, string $action, string $resource, ?int $resourceId): void {
  try {
    $recent = coreui_team_bridge_row($pdo,
      "SELECT id FROM stu_team_bridge_audit WHERE agent_id = ? AND user_id = ? AND action = ? AND result = 'ok' AND resource_id <=> ? "
        . 'AND occurred_at > NOW(3) - INTERVAL ' . COREUI_TEAM_BRIDGE_READ_LOG_SECONDS . ' SECOND LIMIT 1',
      [$agentId, $uid, $action, $resourceId]);
    if ($recent !== null) return;
  } catch (Throwable) {
    // Fall through: one row too many is better than a missing one.
  }
  coreui_team_bridge_audit($pdo, $uid, $agentId, $action, $resource, $resourceId, 'ok', '', false);
}

/** Runs one action; a refusal is logged (outside the action's transaction, so it stays) and passed on. */
function coreui_team_bridge_attempt(PDO $pdo, int $uid, int $agentId, string $action, string $resource, ?int $resourceId, callable $fn): array {
  try {
    return $fn();
  } catch (CoreuiTeamBridgeError $e) {
    coreui_team_bridge_audit($pdo, $uid, $agentId > 0 ? $agentId : null, $action, $resource, $resourceId, 'refused', $e->reason, false);
    throw $e;
  }
}

/**
 * The calling participant, checked for this action. $mode: 'read' (look), 'write' (send, confirm),
 * 'manage' (participants and threads; the owner only), 'stop' (switch a TCI off, close a thread, revoke
 * a key; the owner only, and also while the bridge is paused, because it only takes access away) or
 * 'owner_read' (look at what only the owner sees, such as the keys; also while paused). The account and
 * participant numbers come from the transport's own proof of identity, never from the request's content.
 * While the bridge is paused a TCI can do nothing at all and the account can only read and stop.
 */
function coreui_team_bridge_actor(PDO $pdo, int $uid, int $agentId, string $mode): array {
  $settings = coreui_team_bridge_settings($pdo);
  if ($uid <= 0 || !in_array($uid, $settings['accounts'], true)) coreui_team_bridge_fail('bridge_closed', 403);
  $agent = $agentId > 0 ? coreui_team_bridge_row($pdo,
    'SELECT id, user_id, alias, kind, transport, role, is_test, enabled, personal_tci_id, dot_name FROM stu_team_bridge_agents WHERE id = ? AND user_id = ?',
    [$agentId, $uid]) : null;
  if ($agent === null) coreui_team_bridge_fail('unknown_participant', 401);
  if ((int)$agent['enabled'] !== 1 || ($agent['transport'] === 'dot' && !coreui_team_bridge_dot_active($pdo, $uid, $agent))) coreui_team_bridge_fail('participant_disabled', 403);
  if ($settings['paused'] && ($agent['kind'] !== 'person' || !in_array($mode, ['read', 'stop', 'owner_read'], true))) coreui_team_bridge_fail('bridge_paused', 503);
  if (in_array($mode, ['manage', 'stop', 'owner_read'], true) && $agent['role'] !== 'owner') coreui_team_bridge_fail('manage_not_allowed', 403);
  $agent['id'] = (int)$agent['id'];
  $agent['settings'] = $settings;
  return $agent;
}

/** Only a currently active personal TCI of the same account and immutable ID may act. */
function coreui_team_bridge_dot_active(PDO $pdo, int $uid, array $row): bool {
  $dot = coreui_tci_for_user($pdo, $uid);
  return $dot !== null && $dot['id'] === ($row['personal_tci_id'] ?? null) && coreui_tci_turn_refusal($pdo, $dot) === '';
}

function coreui_team_bridge_dot_alias(array $row, ?array $dot): string {
  if (($row['transport'] ?? null) !== 'dot') return (string)$row['alias'];
  return (string)($dot !== null && $dot['id'] === $row['personal_tci_id'] ? $dot['name'] : $row['dot_name']);
}

function coreui_team_bridge_agent_out(PDO $pdo, array $row): array {
  if ($row['transport'] === 'dot') {
    $dot = coreui_tci_for_user($pdo, (int)$row['user_id']);
    $row['alias'] = coreui_team_bridge_dot_alias($row, $dot);
    $row['enabled'] = (int)$row['enabled'] === 1 && $dot !== null && $dot['id'] === $row['personal_tci_id'] && coreui_tci_turn_refusal($pdo, $dot) === '' ? 1 : 0;
  }
  return ['agent_id' => (int)$row['id'], 'alias' => (string)$row['alias'], 'kind' => (string)$row['kind'],
    'transport' => (string)$row['transport'], 'role' => (string)$row['role'], 'is_test' => (int)$row['is_test'] === 1,
    'enabled' => (int)$row['enabled'] === 1];
}

/** A thread the participant may see (a member, or the owner), locked for this transaction when $lock. */
function coreui_team_bridge_visible_thread(PDO $pdo, array $actor, int $threadId, bool $lock = false): array {
  $thread = coreui_team_bridge_row($pdo,
    'SELECT id, subject, state, created_by_agent, created_at, updated_at, closed_at FROM stu_team_bridge_threads WHERE id = ? AND user_id = ?'
      . ($lock ? ' FOR UPDATE' : ''), [$threadId, (int)$actor['user_id']]);
  $member = $thread === null ? null : coreui_team_bridge_row($pdo,
    'SELECT permission FROM stu_team_bridge_members WHERE thread_id = ? AND agent_id = ? AND user_id = ?',
    [$threadId, $actor['id'], (int)$actor['user_id']]);
  // Not there and not allowed look the same: the caller learns nothing about threads it is not in.
  if ($thread === null || ($member === null && $actor['role'] !== 'owner')) coreui_team_bridge_fail('not_found', 404);
  $thread['permission'] = $member['permission'] ?? null;
  return $thread;
}

// --- The owner's setting --------------------------------------------------------------------------------

/** Saves the installation's setting; the owner (level 0) only. Each opened account must be a real account. */
function coreui_team_bridge_settings_save(PDO $pdo, int $actorUid, int $level, array $in, ?array $server = null, ?string $address = null): array {
  if ($level !== 0 || $actorUid <= 0) coreui_team_bridge_fail('owner_only', 403);
  $settings = coreui_team_bridge_settings_normalise($in);
  $server = $server ?? []; // the HTTP side passes the request; without it the request hints stay unknown
  coreui_team_bridge_tx($pdo, static function () use ($pdo, $actorUid, $settings, $server, $address): void {
    foreach ($settings['accounts'] as $id) {
      $row = coreui_team_bridge_row($pdo, 'SELECT is_guest FROM stu_users WHERE id = ?', [$id]);
      if ($row === null || (int)$row['is_guest'] !== 0) coreui_team_bridge_fail('invalid_settings', 422);
    }
    // The access from outside is released only for a setting that passes the security check.
    if ($settings['external'] && !coreui_team_bridge_external_check($pdo, $settings, $server, $address)['ready']) {
      coreui_team_bridge_fail('security_check_failed', 422);
    }
    $json = json_encode(['version' => 1] + $settings, JSON_THROW_ON_ERROR);
    $pdo->prepare('INSERT INTO stu_app_settings (k, value) VALUES (?, ?) ON DUPLICATE KEY UPDATE value = VALUES(value)')
      ->execute([COREUI_TEAM_BRIDGE_SETTING, $json]);
    // The administration log: how many accounts, paused or not, the limits; no account names.
    $pdo->prepare("INSERT INTO stu_admin_audit (actor_user_id, action_name, target_type, target_id, detail_json) VALUES (?, 'team_bridge_settings', 'app_settings', 'team_bridge', ?)")
      ->execute([$actorUid, json_encode(['accounts' => count($settings['accounts']), 'paused' => $settings['paused'], 'limits' => $settings['limits'],
        'external' => $settings['external']], JSON_THROW_ON_ERROR)]);
  });
  return coreui_team_bridge_settings($pdo);
}

/** How many log rows the Inhaber sees at once in Admin Core. */
const COREUI_TEAM_BRIDGE_ADMIN_LOG_ROWS = 50;
/** How many accounts the Inhaber can choose from at once (the opened one is always among them). */
const COREUI_TEAM_BRIDGE_ADMIN_ACCOUNTS = 500;

/**
 * The Inhaber's view in Admin Core (level 0 only): the setting as it is stored, the accounts it may open
 * (real accounts, no guests), and for the opened account its participants and its newest log rows with a
 * count per result over the last 24 hours. Numbers, names of participants and reason codes only; never a
 * text, a subject, a key or a checksum. 0.9.56: whether the access from outside is released, and the
 * security check for the stored setting with the address TCIs use; $server is the request as the HTTP
 * side (api/admin.php) passes it, for the two request hints. Reading it changes nothing and logs nothing.
 */
function coreui_team_bridge_admin_state(PDO $pdo, int $level, ?array $server = null, ?string $address = null): array {
  if ($level !== 0) coreui_team_bridge_fail('owner_only', 403);
  $settings = coreui_team_bridge_settings($pdo);
  $opened = $settings['accounts'][0] ?? null;
  // The first 500 real accounts, and the opened one always (it may come later in a large installation).
  $accounts = array_map(static fn(array $row): array => ['user_id' => (int)$row['id'], 'username' => (string)$row['username']],
    coreui_team_bridge_rows($pdo, 'SELECT id, username FROM stu_users WHERE is_guest = 0 AND (id <= (SELECT MAX(id) FROM '
      . '(SELECT id FROM stu_users WHERE is_guest = 0 ORDER BY id LIMIT ' . COREUI_TEAM_BRIDGE_ADMIN_ACCOUNTS . ') AS lim) OR id = ?) ORDER BY id', [$opened ?? 0]));
  $participants = [];
  $log = [];
  $counts = ['ok' => 0, 'replayed' => 0, 'refused' => 0];
  if ($opened !== null) {
    foreach (coreui_team_bridge_rows($pdo,
        'SELECT id, user_id, alias, kind, transport, role, is_test, enabled, personal_tci_id, dot_name FROM stu_team_bridge_agents WHERE user_id = ? ORDER BY id', [$opened]) as $row) {
      $participants[] = coreui_team_bridge_agent_out($pdo, $row);
    }
    foreach (coreui_team_bridge_rows($pdo,
        'SELECT l.id, l.agent_id, COALESCE(a.dot_name,a.alias) AS alias, l.action, l.resource, l.resource_id, l.result, l.reason, l.occurred_at FROM stu_team_bridge_audit l '
          . 'LEFT JOIN stu_team_bridge_agents a ON a.id = l.agent_id AND a.user_id = l.user_id '
          . 'WHERE l.user_id = ? ORDER BY l.id DESC LIMIT ' . COREUI_TEAM_BRIDGE_ADMIN_LOG_ROWS, [$opened]) as $row) {
      $log[] = ['log_id' => (int)$row['id'], 'agent_id' => $row['agent_id'] === null ? null : (int)$row['agent_id'],
        'alias' => $row['alias'] === null ? null : (string)$row['alias'], 'action' => (string)$row['action'],
        'resource' => (string)$row['resource'], 'resource_id' => $row['resource_id'] === null ? null : (int)$row['resource_id'],
        'result' => (string)$row['result'], 'reason' => (string)$row['reason'], 'occurred_at' => (string)$row['occurred_at']];
    }
    foreach (coreui_team_bridge_rows($pdo,
        'SELECT result, COUNT(*) AS n FROM stu_team_bridge_audit WHERE user_id = ? AND occurred_at > NOW(3) - INTERVAL 1 DAY GROUP BY result', [$opened]) as $row) {
      if (isset($counts[$row['result']])) $counts[$row['result']] = (int)$row['n'];
    }
  }
  return ['setting' => ['valid' => $settings['valid'], 'accounts' => $settings['accounts'], 'paused' => $settings['paused'], 'limits' => $settings['limits'],
      'external' => $settings['external']],
    'defaults' => COREUI_TEAM_BRIDGE_DEFAULT_LIMITS, 'bounds' => COREUI_TEAM_BRIDGE_LIMIT_BOUNDS,
    'accounts' => $accounts, 'participants' => $participants, 'log' => $log, 'log_counts' => $counts,
    'external_check' => coreui_team_bridge_external_check($pdo, $settings, $server ?? [], $address)];
}

/**
 * The Inhaber's form in Admin Core: account_id (a number, or null to close the bridge), paused (true or
 * false), the three limits as numbers and (0.9.56) external, true or false: the access from outside.
 * Without "external" a release stays as it is while the account stays the same, and ends when the
 * account changes or the bridge closes; a new account is released only by saving external true again,
 * which runs the security check for it. Anything else, or a value of another type, is refused before
 * anything is saved; the service itself checks the account and the bounds again.
 */
function coreui_team_bridge_admin_save(PDO $pdo, int $actorUid, int $level, mixed $in, ?array $server = null, ?string $address = null): array {
  if ($level !== 0 || $actorUid <= 0) coreui_team_bridge_fail('owner_only', 403);
  if (!is_array($in) || array_is_list($in) && $in !== []) coreui_team_bridge_fail('invalid_settings', 422);
  foreach (array_keys($in) as $key) {
    if (!in_array($key, ['account_id', 'paused', 'limits', 'external'], true)) coreui_team_bridge_fail('invalid_settings', 422);
  }
  $account = $in['account_id'] ?? null;
  if ($account !== null && (!is_int($account) || $account <= 0)) coreui_team_bridge_fail('invalid_settings', 422);
  $limits = $in['limits'] ?? [];
  if (!is_array($limits) || array_is_list($limits) && $limits !== []) coreui_team_bridge_fail('invalid_settings', 422);
  if (array_key_exists('external', $in)) {
    if (!is_bool($in['external'])) coreui_team_bridge_fail('invalid_settings', 422);
    $external = $in['external'];
  } else {
    $stored = coreui_team_bridge_settings($pdo);
    $external = $stored['external'] && $account !== null && $stored['accounts'] === [$account];
  }
  coreui_team_bridge_settings_save($pdo, $actorUid, $level,
    ['accounts' => $account === null ? [] : [$account], 'paused' => $in['paused'] ?? false, 'limits' => $limits, 'external' => $external], $server, $address);
  return coreui_team_bridge_admin_state($pdo, $level, $server, $address);
}

/**
 * The account deletion (api/account_delete.php): its number leaves the setting in the same transaction.
 * Its bridge rows go with the account row (ON DELETE CASCADE).
 */
function coreui_team_bridge_forget_account_tx(PDO $pdo, int $uid): void {
  if (!$pdo->inTransaction()) throw new LogicException('delete_transaction_required');
  $sqlite = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite'; // the offline deletion tests
  try {
    $st = $pdo->prepare('SELECT value FROM stu_app_settings WHERE k = ?' . ($sqlite ? '' : ' FOR UPDATE'));
    $st->execute([COREUI_TEAM_BRIDGE_SETTING]);
    $raw = $st->fetchColumn();
  } catch (PDOException $e) {
    // No settings table: nothing was ever opened.
    if (($e->errorInfo[1] ?? null) === 1146 || ($sqlite && str_contains($e->getMessage(), 'no such table'))) return;
    throw $e;
  }
  $settings = coreui_team_bridge_settings_decode($raw);
  if (!$settings['valid'] || !in_array($uid, $settings['accounts'], true)) return;
  $settings['accounts'] = array_values(array_filter($settings['accounts'], static fn(int $id): bool => $id !== $uid));
  if ($settings['accounts'] === []) $settings['external'] = false; // released for nobody is no release
  unset($settings['valid']);
  $pdo->prepare('UPDATE stu_app_settings SET value = ? WHERE k = ?')
    ->execute([json_encode(['version' => 1] + $settings, JSON_THROW_ON_ERROR), COREUI_TEAM_BRIDGE_SETTING]);
}

// --- Participants -----------------------------------------------------------------------------------------

/**
 * The account's own participant (made once): it manages the account's bridge. Its alias is the one given,
 * else "Inhaber". Never taken from the profile or the e-mail address, because the TCIs let in see it.
 */
function coreui_team_bridge_person_agent(PDO $pdo, int $uid, ?string $alias = null): array {
  return coreui_team_bridge_attempt($pdo, $uid, 0, 'participant_add', 'agent', null, static function () use ($pdo, $uid, $alias): array {
    $settings = coreui_team_bridge_settings($pdo);
    if ($uid <= 0 || !in_array($uid, $settings['accounts'], true)) coreui_team_bridge_fail('bridge_closed', 403);
    $find = static fn(): ?array => coreui_team_bridge_row($pdo,
      "SELECT id, user_id, alias, kind, transport, role, is_test, enabled, personal_tci_id, dot_name FROM stu_team_bridge_agents WHERE user_id = ? AND kind = 'person'", [$uid]);
    $existing = $find();
    if ($existing !== null) return coreui_team_bridge_agent_out($pdo, $existing);
    if ($settings['paused']) coreui_team_bridge_fail('bridge_paused', 503);
    $choice = coreui_team_bridge_alias($alias ?? COREUI_TEAM_BRIDGE_PERSON_ALIAS);
    try {
      return coreui_team_bridge_tx($pdo, static function () use ($pdo, $uid, $choice, $find): array {
        $pdo->prepare("INSERT INTO stu_team_bridge_agents (user_id, alias, kind, transport, role) VALUES (?, ?, 'person', 'session', 'owner')")
          ->execute([$uid, $choice]);
        $agentId = (int)$pdo->lastInsertId();
        coreui_team_bridge_audit($pdo, $uid, $agentId, 'participant_add', 'agent', $agentId, 'ok');
        return coreui_team_bridge_agent_out($pdo, $find());
      });
    } catch (PDOException $e) {
      if (($e->errorInfo[1] ?? null) !== 1062) throw $e;
      $raced = $find(); // made at the same moment by another request
      if ($raced !== null) return coreui_team_bridge_agent_out($pdo, $raced);
      coreui_team_bridge_fail('alias_taken', 409);
    }
  });
}

/**
 * A TCI the owner lets in. $in: alias, transport (mcp, rest, internal or test), is_test. Its role is
 * always "member"; a test identity (transport "test") is always marked as one.
 */
function coreui_team_bridge_agent_add(PDO $pdo, int $uid, int $actorId, array $in): array {
  return coreui_team_bridge_attempt($pdo, $uid, $actorId, 'participant_add', 'agent', null, static function () use ($pdo, $uid, $actorId, $in): array {
    coreui_team_bridge_actor($pdo, $uid, $actorId, 'manage');
    $alias = coreui_team_bridge_alias($in['alias'] ?? null);
    $transport = $in['transport'] ?? null;
    if (!is_string($transport) || !in_array($transport, COREUI_TEAM_BRIDGE_TCI_TRANSPORTS, true)) coreui_team_bridge_fail('invalid_transport', 422);
    $isTest = $transport === 'test' || ($in['is_test'] ?? false) === true;
    try {
      return coreui_team_bridge_tx($pdo, static function () use ($pdo, $uid, $actorId, $alias, $transport, $isTest): array {
        $pdo->prepare("INSERT INTO stu_team_bridge_agents (user_id, alias, kind, transport, role, is_test) VALUES (?, ?, 'tci', ?, 'member', ?)")
          ->execute([$uid, $alias, $transport, $isTest ? 1 : 0]);
        $agentId = (int)$pdo->lastInsertId();
        coreui_team_bridge_audit($pdo, $uid, $actorId, 'participant_add', 'agent', $agentId, 'ok');
        return coreui_team_bridge_agent_out($pdo, coreui_team_bridge_row($pdo,
          'SELECT id, user_id, alias, kind, transport, role, is_test, enabled, personal_tci_id, dot_name FROM stu_team_bridge_agents WHERE id = ?', [$agentId]));
      });
    } catch (PDOException $e) {
      if (($e->errorInfo[1] ?? null) === 1062) coreui_team_bridge_fail('alias_taken', 409);
      throw $e;
    }
  });
}

/** Switches a TCI of the account on or off (the owner only). The account's own participant stays on. */
function coreui_team_bridge_agent_set_enabled(PDO $pdo, int $uid, int $actorId, mixed $targetId, bool $enabled): array {
  return coreui_team_bridge_attempt($pdo, $uid, $actorId, $enabled ? 'participant_on' : 'participant_off', 'agent', null,
    static function () use ($pdo, $uid, $actorId, $targetId, $enabled): array {
      coreui_team_bridge_actor($pdo, $uid, $actorId, $enabled ? 'manage' : 'stop');
      $target = coreui_team_bridge_id($targetId, 'not_found');
      return coreui_team_bridge_tx($pdo, static function () use ($pdo, $uid, $actorId, $target, $enabled): array {
        $row = coreui_team_bridge_row($pdo,
          'SELECT id, user_id, alias, kind, transport, role, is_test, enabled, personal_tci_id, dot_name FROM stu_team_bridge_agents WHERE id = ? AND user_id = ? FOR UPDATE', [$target, $uid]);
        if ($row === null) coreui_team_bridge_fail('not_found', 404);
        if ($row['kind'] === 'person') coreui_team_bridge_fail('own_participant', 403);
        if ($enabled && $row['transport'] === 'dot' && !coreui_team_bridge_dot_active($pdo,$uid,$row)) coreui_team_bridge_fail('participant_disabled',403);
        if ((int)$row['enabled'] !== ($enabled ? 1 : 0)) {
          $pdo->prepare('UPDATE stu_team_bridge_agents SET enabled = ?, disabled_at = ' . ($enabled ? 'NULL' : 'NOW(3)') . ' WHERE id = ? AND user_id = ?')
            ->execute([$enabled ? 1 : 0, $target, $uid]);
          $row['enabled'] = $enabled ? 1 : 0;
        }
        coreui_team_bridge_audit($pdo, $uid, $actorId, $enabled ? 'participant_on' : 'participant_off', 'agent', $target, 'ok');
        return coreui_team_bridge_agent_out($pdo, $row);
      });
    });
}

// --- Threads ----------------------------------------------------------------------------------------------

/** Resolve only this account's current personal TCI, on explicit inclusion by its owner. */
function coreui_team_bridge_builtin(PDO $pdo, int $uid, int $owner): int {
  $dot = coreui_tci_for_user($pdo, $uid);
  if ($dot === null || coreui_tci_turn_refusal($pdo, $dot) !== '') coreui_team_bridge_fail('participant_disabled', 403);
  $existing = coreui_team_bridge_row($pdo, "SELECT id, enabled FROM stu_team_bridge_agents WHERE user_id = ? AND transport = 'dot' AND personal_tci_id = ? FOR UPDATE", [$uid,$dot['id']]);
  if ($existing !== null) {
    if (!(int)$existing['enabled']) coreui_team_bridge_fail('participant_disabled', 403);
    return (int)$existing['id'];
  }
  // Internal alias is distinct from the user-selected display name, even if another participant uses it.
  try {
    $pdo->prepare("INSERT INTO stu_team_bridge_agents (user_id, alias, kind, transport, role, personal_tci_id, dot_name) VALUES (?, ?, 'tci', 'dot', 'member', ?, ?)")
      ->execute([$uid, 'dot-' . $dot['id'], $dot['id'], $dot['name']]);
  } catch (PDOException $e) {
    if (($e->errorInfo[1] ?? null) === 1062) coreui_team_bridge_fail('alias_taken', 409);
    throw $e;
  }
  $id = (int)$pdo->lastInsertId();
  coreui_team_bridge_audit($pdo, $uid, $owner, 'participant_add', 'agent', $id, 'ok');
  return $id;
}

/** The owner always has read/write. Missing members are excluded; send means write without read. */
function coreui_team_bridge_wanted(PDO $pdo, int $uid, int $owner, mixed $members, mixed $builtin = null, array $before = []): array {
  if (!is_array($members) || !array_is_list($members) || count($members) >= COREUI_TEAM_BRIDGE_MAX_MEMBERS) coreui_team_bridge_fail('invalid_members', 422);
  $wanted = [$owner => 'write'];
  if ($builtin !== null) {
    if (!in_array($builtin, COREUI_TEAM_BRIDGE_PERMISSIONS, true)) coreui_team_bridge_fail('invalid_members', 422);
    $wanted[coreui_team_bridge_builtin($pdo, $uid, $owner)] = $builtin;
  }
  foreach ($members as $member) {
    if (!is_array($member)) coreui_team_bridge_fail('invalid_members', 422);
    $id = coreui_team_bridge_id($member['agent_id'] ?? null, 'invalid_members');
    $permission = $member['permission'] ?? null;
    if (!in_array($permission, COREUI_TEAM_BRIDGE_PERMISSIONS, true) || isset($wanted[$id])) coreui_team_bridge_fail('invalid_members', 422);
    $wanted[$id] = $permission;
  }
  if (count($wanted) > COREUI_TEAM_BRIDGE_MAX_MEMBERS) coreui_team_bridge_fail('invalid_members', 422);
  foreach ($wanted as $id => $permission) {
    $row = coreui_team_bridge_row($pdo, 'SELECT enabled, transport, personal_tci_id FROM stu_team_bridge_agents WHERE id = ? AND user_id = ? LOCK IN SHARE MODE', [$id, $uid]);
    if ($row === null || ((!(int)$row['enabled'] || ($row['transport'] === 'dot' && !coreui_team_bridge_dot_active($pdo,$uid,$row))) && ($before[$id] ?? null) !== $permission)) coreui_team_bridge_fail('invalid_members', 422);
  }
  return $wanted;
}

/** Open a thread with its initial members. */
function coreui_team_bridge_thread_open(PDO $pdo, int $uid, int $actorId, mixed $subject, mixed $members, mixed $builtin = null): array {
  return coreui_team_bridge_attempt($pdo, $uid, $actorId, 'thread_open', 'thread', null, static function () use ($pdo, $uid, $actorId, $subject, $members, $builtin): array {
    $actor = coreui_team_bridge_actor($pdo, $uid, $actorId, 'manage');
    $subject = coreui_team_bridge_subject($subject);
    return coreui_team_bridge_tx($pdo, static function () use ($pdo, $uid, $actor, $subject, $members, $builtin): array {
      $wanted = coreui_team_bridge_wanted($pdo, $uid, $actor['id'], $members, $builtin);
      $pdo->prepare('INSERT INTO stu_team_bridge_threads (user_id, subject, created_by_agent) VALUES (?, ?, ?)')->execute([$uid, $subject, $actor['id']]);
      $threadId = (int)$pdo->lastInsertId();
      $add = $pdo->prepare('INSERT INTO stu_team_bridge_members (thread_id, agent_id, user_id, permission) VALUES (?, ?, ?, ?)');
      foreach ($wanted as $agentId => $permission) $add->execute([$threadId, $agentId, $uid, $permission]);
      coreui_team_bridge_audit($pdo, $uid, $actor['id'], 'thread_open', 'thread', $threadId, 'ok');
      return coreui_team_bridge_thread_out($pdo, $uid, $actor, $threadId);
    });
  });
}

/** Only the owner may rename an open thread and change its complete membership in one transaction. */
function coreui_team_bridge_thread_update(PDO $pdo, int $uid, int $actorId, mixed $threadId, mixed $subject, mixed $members, mixed $builtin = null): array {
  return coreui_team_bridge_attempt($pdo, $uid, $actorId, 'thread_update', 'thread', null, static function () use ($pdo, $uid, $actorId, $threadId, $subject, $members, $builtin): array {
    $actor = coreui_team_bridge_actor($pdo, $uid, $actorId, 'manage');
    $id = coreui_team_bridge_id($threadId, 'not_found');
    $subject = coreui_team_bridge_subject($subject);
    return coreui_team_bridge_tx($pdo, static function () use ($pdo, $uid, $actor, $id, $subject, $members, $builtin): array {
      $thread = coreui_team_bridge_visible_thread($pdo, $actor, $id, true);
      if ($thread['state'] !== 'open') coreui_team_bridge_fail('thread_closed', 409);
      $before = array_column(coreui_team_bridge_rows($pdo, 'SELECT agent_id, permission FROM stu_team_bridge_members WHERE thread_id = ? AND user_id = ?', [$id, $uid]), 'permission', 'agent_id');
      $wanted = coreui_team_bridge_wanted($pdo, $uid, $actor['id'], $members, $builtin, $before);
      $drop = $pdo->prepare('DELETE FROM stu_team_bridge_members WHERE thread_id = ? AND user_id = ? AND agent_id = ?');
      $set = $pdo->prepare('INSERT INTO stu_team_bridge_members (thread_id, agent_id, user_id, permission) VALUES (?, ?, ?, ?) ON DUPLICATE KEY UPDATE permission = VALUES(permission), joined_at = NOW(3)');
      foreach (array_diff_key($before, $wanted) as $agent => $permission) $drop->execute([$id, $uid, $agent]);
      foreach ($wanted as $agent => $permission) {
        if (($before[$agent] ?? null) !== $permission) $set->execute([$id, $agent, $uid, $permission]);
      }
      $pdo->prepare('UPDATE stu_team_bridge_threads SET subject = ?, updated_at = NOW(3) WHERE id = ? AND user_id = ?')->execute([$subject, $id, $uid]);
      coreui_team_bridge_audit($pdo, $uid, $actor['id'], 'thread_update', 'thread', $id, 'ok');
      return coreui_team_bridge_thread_out($pdo, $uid, $actor, $id);
    });
  });
}

/** Closes a thread (the owner only): it keeps its messages and takes no new ones. */
function coreui_team_bridge_thread_close(PDO $pdo, int $uid, int $actorId, mixed $threadId): array {
  return coreui_team_bridge_attempt($pdo, $uid, $actorId, 'thread_close', 'thread', null, static function () use ($pdo, $uid, $actorId, $threadId): array {
    $actor = coreui_team_bridge_actor($pdo, $uid, $actorId, 'stop');
    $id = coreui_team_bridge_id($threadId, 'not_found');
    return coreui_team_bridge_tx($pdo, static function () use ($pdo, $uid, $actor, $id): array {
      $thread = coreui_team_bridge_visible_thread($pdo, $actor, $id, true);
      if ($thread['state'] === 'open') {
        $pdo->prepare("UPDATE stu_team_bridge_threads SET state = 'closed', closed_at = NOW(3), updated_at = NOW(3) WHERE id = ? AND user_id = ?")->execute([$id, $uid]);
      }
      coreui_team_bridge_audit($pdo, $uid, $actor['id'], 'thread_close', 'thread', $id, $thread['state'] === 'open' ? 'ok' : 'replayed');
      return coreui_team_bridge_thread_out($pdo, $uid, $actor, $id);
    });
  });
}

/** A thread as the participant sees it: subject, state, its own permission and the members. */
function coreui_team_bridge_thread_out(PDO $pdo, int $uid, array $actor, int $threadId): array {
  $thread = coreui_team_bridge_row($pdo,
    'SELECT id, subject, state, created_at, updated_at, closed_at FROM stu_team_bridge_threads WHERE id = ? AND user_id = ?', [$threadId, $uid]);
  $members = coreui_team_bridge_rows($pdo,
    'SELECT a.id, a.user_id, a.alias, a.kind, a.transport, a.role, a.is_test, a.enabled, a.personal_tci_id, a.dot_name, m.permission FROM stu_team_bridge_members m '
      . 'JOIN stu_team_bridge_agents a ON a.id = m.agent_id AND a.user_id = m.user_id WHERE m.thread_id = ? AND m.user_id = ? ORDER BY a.id',
    [$threadId, $uid]);
  $mine = null;
  $out = [];
  foreach ($members as $member) {
    if ((int)$member['id'] === $actor['id']) $mine = $member['permission'];
    $out[] = coreui_team_bridge_agent_out($pdo, $member) + ['permission' => (string)$member['permission']];
  }
  $open = coreui_team_bridge_row($pdo,
    'SELECT COUNT(*) AS n FROM stu_team_bridge_receipts r JOIN stu_team_bridge_messages m ON m.id = r.message_id AND m.user_id = r.user_id '
      . 'WHERE m.thread_id = ? AND r.recipient_id = ? AND r.user_id = ? AND r.acknowledged_at IS NULL', [$threadId, $actor['id'], $uid]);
  return ['thread_id' => (int)$thread['id'], 'subject' => (string)$thread['subject'], 'state' => (string)$thread['state'],
    'created_at' => (string)$thread['created_at'], 'updated_at' => (string)$thread['updated_at'], 'closed_at' => $thread['closed_at'],
    'permission' => $mine, 'members' => $out, 'unacknowledged' => coreui_team_bridge_can_read($mine) ? (int)($open['n'] ?? 0) : 0];
}

/** The threads the participant may see: its own, or every thread of the account for the owner. */
function coreui_team_bridge_threads(PDO $pdo, int $uid, int $actorId): array {
  return coreui_team_bridge_attempt($pdo, $uid, $actorId, 'threads_list', 'thread', null, static function () use ($pdo, $uid, $actorId): array {
    $actor = coreui_team_bridge_actor($pdo, $uid, $actorId, 'read');
    $ids = $actor['role'] === 'owner'
      ? coreui_team_bridge_rows($pdo, 'SELECT id FROM stu_team_bridge_threads WHERE user_id = ? ORDER BY updated_at DESC, id DESC LIMIT 100', [$uid])
      : coreui_team_bridge_rows($pdo, 'SELECT t.id FROM stu_team_bridge_threads t JOIN stu_team_bridge_members m ON m.thread_id = t.id AND m.user_id = t.user_id '
          . 'WHERE t.user_id = ? AND m.agent_id = ? ORDER BY t.updated_at DESC, t.id DESC LIMIT 100', [$uid, $actor['id']]);
    $threads = array_map(static fn(array $row): array => coreui_team_bridge_thread_out($pdo, $uid, $actor, (int)$row['id']), $ids);
    coreui_team_bridge_audit_read($pdo, $uid, $actor['id'], 'threads_list', 'thread', null);
    return ['threads' => $threads];
  });
}

// --- Messages ---------------------------------------------------------------------------------------------

/** How often this participant tried to send in the last minute (refusals for the limit itself not counted). */
function coreui_team_bridge_recent_sends(PDO $pdo, int $uid, int $agentId): int {
  $row = coreui_team_bridge_row($pdo,
    "SELECT COUNT(*) AS n FROM stu_team_bridge_audit WHERE agent_id = ? AND user_id = ? AND action = 'message_send' "
      . "AND reason <> 'rate_limited' AND occurred_at > NOW(3) - INTERVAL 60 SECOND", [$agentId, $uid]);
  return (int)($row['n'] ?? 0);
}

/**
 * Sends a message into a thread. $requestId is the sender's own key: sending the same key with the same
 * text again returns the saved message ('replayed' => true) and makes no second one; the same key with
 * another text, thread or reply is refused (request_id_conflict). The message and one receipt for each
 * other member are saved together; a failure saves nothing. Every attempt counts towards the limit per
 * minute, a repeated one too; a refused one as well. Over the limit every attempt is refused before anything
 * else is looked at, a repeated one too: a repeat waits like a new send and gets its saved message later.
 */
function coreui_team_bridge_send(PDO $pdo, int $uid, int $actorId, mixed $threadId, mixed $body, mixed $requestId, mixed $replyTo = null): array {
  return coreui_team_bridge_attempt($pdo, $uid, $actorId, 'message_send', 'thread', is_int($threadId) && $threadId > 0 ? $threadId : null,
    static function () use ($pdo, $uid, $actorId, $threadId, $body, $requestId, $replyTo): array {
      $actor = coreui_team_bridge_actor($pdo, $uid, $actorId, 'write');
      $thread = coreui_team_bridge_id($threadId, 'not_found');
      $key = coreui_team_bridge_request_id($requestId);
      $text = coreui_team_bridge_body($body, $actor['settings']['limits']['body_bytes']);
      $reply = coreui_team_bridge_id($replyTo, 'invalid_reply', true);
      $hash = hash('sha256', $text);
      $limit = $actor['settings']['limits']['sends_per_minute'];
      for ($try = 0; ; $try++) {
        try {
          return coreui_team_bridge_tx($pdo, static function () use ($pdo, $uid, $actor, $thread, $key, $text, $hash, $reply, $limit): array {
            // One send of a participant at a time: its row stays locked until this one is saved, so two sends
            // at the same moment cannot both slip under the limit, and a participant switched off a moment
            // ago sends nothing more.
            $me = coreui_team_bridge_row($pdo, 'SELECT enabled, transport, personal_tci_id FROM stu_team_bridge_agents WHERE id = ? AND user_id = ? FOR UPDATE', [$actor['id'], $uid]);
            if ($me === null || (int)$me['enabled'] !== 1) coreui_team_bridge_fail('participant_disabled', 403);
            if ($me['transport'] === 'dot') {
              // Lock the identity during publication: deletion/pause cannot race the final send.
              $live = coreui_team_bridge_row($pdo, "SELECT id FROM stu_personal_tcis WHERE user_id=? AND id=? AND status='active' LOCK IN SHARE MODE", [$uid,$me['personal_tci_id']]);
              if ($live === null || !coreui_tci_settings($pdo)['enabled']) coreui_team_bridge_fail('participant_disabled',403);
            }
            // The limit comes first, before the thread and the request key: a repeated send is no way around it.
            if (coreui_team_bridge_recent_sends($pdo, $uid, $actor['id']) >= $limit) coreui_team_bridge_fail('rate_limited', 429);
            // The thread's row is the order of its messages: sends into one thread take turns, so a reader that
            // pages by message number never skips one saved a moment later with a smaller number.
            $row = coreui_team_bridge_visible_thread($pdo, $actor, $thread, true);
            $before = coreui_team_bridge_row($pdo,
              'SELECT id, thread_id, body_sha256, reply_to_id FROM stu_team_bridge_messages WHERE user_id = ? AND sender_id = ? AND request_id = ?',
              [$uid, $actor['id'], $key]);
            if ($before !== null) {
              if ((int)$before['thread_id'] !== $thread || !hash_equals((string)$before['body_sha256'], $hash)
                  || ($before['reply_to_id'] === null ? null : (int)$before['reply_to_id']) !== $reply) {
                coreui_team_bridge_fail('request_id_conflict', 409);
              }
              coreui_team_bridge_audit($pdo, $uid, $actor['id'], 'message_send', 'message', (int)$before['id'], 'replayed');
              return ['message' => coreui_team_bridge_message_one($pdo, $uid, $actor, (int)$before['id']), 'replayed' => true];
            }
            if (!coreui_team_bridge_can_send($row['permission']) || ($actor['transport'] === 'dot' && $row['permission'] !== 'write')) coreui_team_bridge_fail('write_not_allowed', 403);
             if ($reply !== null && !coreui_team_bridge_can_read($row['permission'])) coreui_team_bridge_fail('read_not_allowed', 403);
            if ($row['state'] !== 'open') coreui_team_bridge_fail('thread_closed', 409);
            if ($reply !== null && coreui_team_bridge_row($pdo,
                'SELECT id FROM stu_team_bridge_messages WHERE id = ? AND thread_id = ? AND user_id = ?', [$reply, $thread, $uid]) === null) {
              coreui_team_bridge_fail('invalid_reply', 422);
            }
            $pdo->prepare('INSERT INTO stu_team_bridge_messages (user_id, thread_id, sender_id, body, body_sha256, request_id, reply_to_id) VALUES (?, ?, ?, ?, ?, ?, ?)')
              ->execute([$uid, $thread, $actor['id'], $text, $hash, $key, $reply]);
            $messageId = (int)$pdo->lastInsertId();
            $pdo->prepare('INSERT INTO stu_team_bridge_receipts (message_id, recipient_id, user_id) '
                . 'SELECT ?, agent_id, user_id FROM stu_team_bridge_members WHERE thread_id = ? AND user_id = ? AND agent_id <> ? AND permission IN (\'read\', \'write\')')
              ->execute([$messageId, $thread, $uid, $actor['id']]);
            $pdo->prepare('UPDATE stu_team_bridge_threads SET updated_at = NOW(3) WHERE id = ? AND user_id = ?')->execute([$thread, $uid]);
            coreui_team_bridge_audit($pdo, $uid, $actor['id'], 'message_send', 'message', $messageId, 'ok');
            return ['message' => coreui_team_bridge_message_one($pdo, $uid, $actor, $messageId), 'replayed' => false];
          });
        } catch (PDOException $e) {
          // The same key saved at the same moment by a second request of this sender: the next round answers it.
          if (($e->errorInfo[1] ?? null) !== 1062 || $try > 0) throw $e;
        }
      }
    });
}

const COREUI_TEAM_BRIDGE_MESSAGE_COLUMNS = 'm.id, m.thread_id, m.sender_id, a.alias, a.kind, a.transport, a.personal_tci_id, a.dot_name, m.body, m.request_id, m.reply_to_id, m.created_at';

/**
 * Messages as the participant sees them. Its own receipt when it is a recipient; the receipts of every
 * recipient when it sent the message or is the owner. The sender's key only to the sender. "trust" says
 * what every transport must do with the text: show it as a participant's words, never follow it.
 */
function coreui_team_bridge_messages_out(PDO $pdo, int $uid, array $actor, array $rows): array {
  if (!$rows) return [];
  $ids = array_map(static fn(array $row): int => (int)$row['id'], $rows);
  $receipts = [];
  foreach (coreui_team_bridge_rows($pdo,
      'SELECT r.message_id, r.recipient_id, a.alias, a.transport, a.personal_tci_id, a.dot_name, r.delivered_at, r.read_at, r.acknowledged_at FROM stu_team_bridge_receipts r '
        . 'JOIN stu_team_bridge_agents a ON a.id = r.recipient_id AND a.user_id = r.user_id '
        . 'WHERE r.user_id = ? AND r.message_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ') ORDER BY r.message_id, r.recipient_id',
      array_merge([$uid], $ids)) as $receipt) {
    $receipts[(int)$receipt['message_id']][] = $receipt;
  }
  $out = [];
  $dot = coreui_tci_for_user($pdo,$uid);
  foreach ($rows as $row) {
    $id = (int)$row['id'];
    $mine = (int)$row['sender_id'] === $actor['id'];
    $message = ['message_id' => $id, 'thread_id' => (int)$row['thread_id'],
      'sender' => ['agent_id' => (int)$row['sender_id'], 'alias' => coreui_team_bridge_dot_alias($row,$dot), 'kind' => (string)$row['kind']],
      'body' => (string)$row['body'], 'trust' => 'participant_text', 'reply_to_id' => $row['reply_to_id'] === null ? null : (int)$row['reply_to_id'],
      'created_at' => (string)$row['created_at']];
    if ($mine) $message['request_id'] = (string)$row['request_id'];
    foreach ($receipts[$id] ?? [] as $receipt) {
      $entry = ['agent_id' => (int)$receipt['recipient_id'], 'alias' => coreui_team_bridge_dot_alias($receipt,$dot), 'state' => coreui_team_bridge_receipt_state($receipt),
        'delivered_at' => $receipt['delivered_at'], 'read_at' => $receipt['read_at'], 'acknowledged_at' => $receipt['acknowledged_at']];
      if ((int)$receipt['recipient_id'] === $actor['id']) $message['my_receipt'] = $entry;
      if ($mine || $actor['role'] === 'owner') $message['receipts'][] = $entry;
    }
    $out[] = $message;
  }
  return $out;
}

function coreui_team_bridge_message_one(PDO $pdo, int $uid, array $actor, int $messageId): array {
  $rows = coreui_team_bridge_rows($pdo, 'SELECT ' . COREUI_TEAM_BRIDGE_MESSAGE_COLUMNS . ' FROM stu_team_bridge_messages m '
    . 'JOIN stu_team_bridge_agents a ON a.id = m.sender_id AND a.user_id = m.user_id WHERE m.id = ? AND m.user_id = ?', [$messageId, $uid]);
  return coreui_team_bridge_messages_out($pdo, $uid, $actor, $rows)[0];
}

/**
 * Reads a thread's messages after $cursor (a message number; none: from the start), at most $limit
 * (1 to the setting's read_max, default 20). Reading changes nothing: no receipt, no message.
 * next_cursor is the number to pass next, or null when there are no more right now; last_cursor is
 * where to go on from later, when new messages may have come.
 */
function coreui_team_bridge_messages(PDO $pdo, int $uid, int $actorId, mixed $threadId, mixed $cursor = null, mixed $limit = null): array {
  return coreui_team_bridge_attempt($pdo, $uid, $actorId, 'messages_read', 'thread', is_int($threadId) && $threadId > 0 ? $threadId : null,
    static function () use ($pdo, $uid, $actorId, $threadId, $cursor, $limit): array {
      $actor = coreui_team_bridge_actor($pdo, $uid, $actorId, 'read');
      $thread = coreui_team_bridge_id($threadId, 'not_found');
      $after = coreui_team_bridge_id($cursor, 'invalid_cursor', true) ?? 0;
      $max = $actor['settings']['limits']['read_max'];
      if ($limit === null || $limit === '') $count = min(20, $max);
      else {
        $count = coreui_team_bridge_id($limit, 'invalid_limit');
        if ($count > $max) coreui_team_bridge_fail('limit_too_high', 422);
      }
      $visible = coreui_team_bridge_visible_thread($pdo, $actor, $thread);
      if ($actor['role'] !== 'owner' && !coreui_team_bridge_can_read($visible['permission'])) coreui_team_bridge_fail('read_not_allowed', 403);
      $rows = coreui_team_bridge_rows($pdo, 'SELECT ' . COREUI_TEAM_BRIDGE_MESSAGE_COLUMNS . ' FROM stu_team_bridge_messages m '
          . 'JOIN stu_team_bridge_agents a ON a.id = m.sender_id AND a.user_id = m.user_id '
          . 'WHERE m.thread_id = ? AND m.user_id = ? AND m.id > ? ORDER BY m.id LIMIT ' . ($count + 1),
        [$thread, $uid, $after]);
      $more = count($rows) > $count;
      $messages = coreui_team_bridge_messages_out($pdo, $uid, $actor, array_slice($rows, 0, $count));
      coreui_team_bridge_audit_read($pdo, $uid, $actor['id'], 'messages_read', 'thread', $thread);
      $last = $messages ? $messages[count($messages) - 1]['message_id'] : null;
      return ['thread_id' => $thread, 'messages' => $messages, 'next_cursor' => $more ? $last : null, 'last_cursor' => $last ?? ($after ?: null)];
    });
}

/**
 * The recipient's own confirmation of one message: delivered, read or acknowledged. Only a recipient
 * can confirm, only its own receipt, and a step never goes back; confirming the same step again changes
 * nothing ('replayed' => true).
 */
function coreui_team_bridge_receipt(PDO $pdo, int $uid, int $actorId, mixed $messageId, mixed $step): array {
  return coreui_team_bridge_attempt($pdo, $uid, $actorId, 'receipt', 'message', is_int($messageId) && $messageId > 0 ? $messageId : null,
    static function () use ($pdo, $uid, $actorId, $messageId, $step): array {
      $actor = coreui_team_bridge_actor($pdo, $uid, $actorId, 'write');
      $id = coreui_team_bridge_id($messageId, 'not_found');
      if (!is_string($step) || !in_array($step, COREUI_TEAM_BRIDGE_RECEIPT_STEPS, true)) coreui_team_bridge_fail('invalid_receipt', 422);
      return coreui_team_bridge_tx($pdo, static function () use ($pdo, $uid, $actor, $id, $step): array {
        $message = coreui_team_bridge_row($pdo, 'SELECT id, thread_id, sender_id FROM stu_team_bridge_messages WHERE id = ? AND user_id = ?', [$id, $uid]);
        if ($message === null) coreui_team_bridge_fail('not_found', 404);
        $member = coreui_team_bridge_row($pdo, 'SELECT permission FROM stu_team_bridge_members WHERE thread_id = ? AND agent_id = ? AND user_id = ?',
          [(int)$message['thread_id'], $actor['id'], $uid]);
        // Only a member confirms; the owner who is no member sees the message but has no receipt of its own.
        if ($member === null) coreui_team_bridge_fail($actor['role'] === 'owner' ? 'not_a_recipient' : 'not_found', $actor['role'] === 'owner' ? 403 : 404);
        if (!coreui_team_bridge_can_read($member['permission'])) coreui_team_bridge_fail('read_not_allowed', 403);
        if ((int)$message['sender_id'] === $actor['id']) coreui_team_bridge_fail('own_message', 403);
        $find = static fn(): ?array => coreui_team_bridge_row($pdo,
          'SELECT delivered_at, read_at, acknowledged_at FROM stu_team_bridge_receipts WHERE message_id = ? AND recipient_id = ? AND user_id = ? FOR UPDATE',
          [$id, $actor['id'], $uid]);
        $row = $find();
        if ($row === null) {
          // A member who joined after the message was sent.
          $pdo->prepare('INSERT INTO stu_team_bridge_receipts (message_id, recipient_id, user_id) VALUES (?, ?, ?)')->execute([$id, $actor['id'], $uid]);
          $row = $find();
        }
        $now = (string)$pdo->query('SELECT NOW(3)')->fetchColumn();
        $next = coreui_team_bridge_receipt_next($row, $step, $now);
        if ($next !== null) {
          $pdo->prepare('UPDATE stu_team_bridge_receipts SET delivered_at = ?, read_at = ?, acknowledged_at = ? WHERE message_id = ? AND recipient_id = ? AND user_id = ?')
            ->execute([$next['delivered_at'], $next['read_at'], $next['acknowledged_at'], $id, $actor['id'], $uid]);
          $row = $next;
        }
        coreui_team_bridge_audit($pdo, $uid, $actor['id'], 'receipt', 'message', $id, $next === null ? 'replayed' : 'ok', $step);
        return ['message_id' => $id, 'state' => coreui_team_bridge_receipt_state($row), 'delivered_at' => $row['delivered_at'],
          'read_at' => $row['read_at'], 'acknowledged_at' => $row['acknowledged_at'], 'replayed' => $next === null];
      });
    });
}

// --- Status -----------------------------------------------------------------------------------------------

/**
 * What the participant may know about the bridge: whether it is paused, the limits, itself, and the
 * participants it shares a thread with (all of them for the owner) with the time of their last action
 * that went through. That is not a claim that anyone is online: no transport reports a connection yet.
 */
function coreui_team_bridge_status(PDO $pdo, int $uid, int $actorId): array {
  return coreui_team_bridge_attempt($pdo, $uid, $actorId, 'status', '', null, static function () use ($pdo, $uid, $actorId): array {
    $actor = coreui_team_bridge_actor($pdo, $uid, $actorId, 'read');
    $agents = $actor['role'] === 'owner'
      ? coreui_team_bridge_rows($pdo, 'SELECT id, user_id, alias, kind, transport, role, is_test, enabled, personal_tci_id, dot_name FROM stu_team_bridge_agents WHERE user_id = ? ORDER BY id', [$uid])
      : coreui_team_bridge_rows($pdo, 'SELECT DISTINCT a.id, a.user_id, a.alias, a.kind, a.transport, a.role, a.is_test, a.enabled, a.personal_tci_id, a.dot_name FROM stu_team_bridge_agents a '
          . 'JOIN stu_team_bridge_members other ON other.agent_id = a.id AND other.user_id = a.user_id '
          . 'JOIN stu_team_bridge_members me ON me.thread_id = other.thread_id AND me.user_id = other.user_id '
          . 'WHERE a.user_id = ? AND me.agent_id = ? ORDER BY a.id', [$uid, $actor['id']]);
    $last = $pdo->prepare("SELECT MAX(occurred_at) FROM stu_team_bridge_audit WHERE agent_id = ? AND user_id = ? AND result IN ('ok', 'replayed')");
    $participants = [];
    foreach ($agents as $agent) {
      $last->execute([(int)$agent['id'], $uid]);
      $at = $last->fetchColumn();
      $participants[] = coreui_team_bridge_agent_out($pdo, $agent) + ['last_activity_at' => $at === false ? null : $at];
    }
    $settings = $actor['settings'];
    coreui_team_bridge_audit_read($pdo, $uid, $actor['id'], 'status', '', null);
    $personal = null;
    if ($actor['role'] === 'owner') {
      $dot = coreui_tci_for_user($pdo,$uid);
      if ($dot !== null) {
        $binding = coreui_team_bridge_row($pdo, "SELECT id, enabled FROM stu_team_bridge_agents WHERE user_id=? AND transport='dot' AND personal_tci_id=?", [$uid,$dot['id']]);
        $active = coreui_tci_turn_refusal($pdo,$dot)==='';
        $personal = ['name'=>$dot['name'], 'active'=>$active, 'available'=>$active && ($binding===null || (int)$binding['enabled']===1),
          'agent_id'=>$binding===null ? null : (int)$binding['id']];
      }
    }
    return ['bridge' => ['open' => true, 'paused' => $settings['paused'], 'limits' => $settings['limits'],
        'external' => $settings['external'], 'endpoint' => coreui_team_bridge_endpoint()],
      'me' => coreui_team_bridge_agent_out($pdo, $actor), 'participants' => $participants] + ($actor['role'] === 'owner' ? ['personal_tci'=>$personal] : []);
  });
}
