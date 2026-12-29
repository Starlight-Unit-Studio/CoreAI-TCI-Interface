<?php
declare(strict_types=1);
// CoreAI 0.9.56: the access from outside to the team bridge, released by the Inhaber after the security
// check (api/team_bridge_store.php), and keys of a few hours (api/team_bridge_tokens.php).
//   php scripts/team-bridge-external-selftest.php
// Offline: which installation addresses count as a usable HTTPS address, the REST address made from
// it, when a request came over HTTPS (a forged proxy header does not count), the setting with and without
// the release, and the source: the HTTP side passes the request in, a key of the opened account is refused
// while nothing is released, the page and Admin Core have a German and an English text for every new code.
// With a database (api/config.local.php, or COREUI_SELFTEST_DB=1 with COREUI_DB_* set), inside a
// transaction that is rolled back, with a test address of its own: the release is refused without an
// HTTPS address, for a banned or locked account and while a key lasts longer than seven days; it ends
// when the account changes or the bridge closes, and stays while the account stays; a key is refused
// until the release and works after it; the check shows numbers and yes or no only. No real TCI, no
// outside network, no Core.
if (PHP_SAPI !== 'cli') exit(1);
$root = dirname(__DIR__);
require_once $root . '/api/team_bridge_api.php';

function ext_test(bool $ok, string $why): void {
  if (!$ok) { fwrite(STDERR, "Team bridge external access FAIL: {$why}\n"); exit(1); }
}

function ext_refused(callable $fn, string $reason, int $status, string $why): void {
  try {
    $fn();
  } catch (CoreuiTeamBridgeError $e) {
    ext_test($e->reason === $reason && $e->status === $status, "{$why}: got {$e->reason}/{$e->status}, wanted {$reason}/{$status}");
    return;
  }
  ext_test(false, "{$why}: not refused");
}

// --- 1. The installation's address. ---
$good = ['https://coreai.example.org' => 'https://coreai.example.org', 'https://coreai.example.org/' => 'https://coreai.example.org',
  'https://coreai.example.org:8443' => 'https://coreai.example.org:8443', 'https://Example.org/coreai' => 'https://Example.org/coreai',
  ' https://coreai.example.org/team/ ' => 'https://coreai.example.org/team', 'HTTPS://coreai.example.org' => 'HTTPS://coreai.example.org',
  'https://intranet' => 'https://intranet', 'https://203.0.113.7' => 'https://203.0.113.7'];
foreach ($good as $in => $want) ext_test(coreui_team_bridge_public_base($in) === $want, 'a usable HTTPS address: ' . $in);
$bad = ['', 'http://coreai.example.org', 'ftp://coreai.example.org', 'coreai.example.org', 'https://', 'https://localhost', 'https://LOCALHOST:8443',
  'https://bridge.localhost', 'https://127.0.0.1', 'https://127.0.0.1:8080', 'https://[::1]', 'https://0.0.0.0', 'https://user@coreai.example.org',
  'https://user:pw@coreai.example.org', 'https://coreai.example.org/?a=1', 'https://coreai.example.org/#top', 'https://core ai.example.org',
  'https://coreai.example.org/a b', 'https://-bad-.example.org', 'https://coreai.example.org\\x', 'https://coreai.example.org/a/../b',
  'https://coreai.example.org/' . str_repeat('a', 600), 'javascript:alert(1)'];
foreach ($bad as $in) ext_test(coreui_team_bridge_public_base($in) === null, 'no usable address: ' . json_encode($in));
ext_test(coreui_team_bridge_endpoint('https://coreai.example.org/') === 'https://coreai.example.org/api/team_bridge.php'
  && coreui_team_bridge_endpoint('https://coreai.example.org/team') === 'https://coreai.example.org/team/api/team_bridge.php'
  && coreui_team_bridge_endpoint('http://coreai.example.org') === null, 'the REST address below the installation\'s address');

// --- 2. Did this request come over HTTPS? Only directly, or through a proxy CoreAI trusts. ---
ext_test(coreui_team_bridge_request_https(['HTTPS' => 'on']) && coreui_team_bridge_request_https(['HTTPS' => '1']), 'HTTPS directly');
ext_test(!coreui_team_bridge_request_https(['HTTPS' => 'off']) && !coreui_team_bridge_request_https([]), 'plain HTTP');
ext_test(coreui_team_bridge_request_https(['REMOTE_ADDR' => '127.0.0.1', 'HTTP_X_FORWARDED_PROTO' => 'https']), 'a trusted local proxy that says HTTPS');
ext_test(coreui_team_bridge_request_https(['REMOTE_ADDR' => '172.18.0.2', 'HTTP_X_FORWARDED_PROTO' => 'https, http']), 'the first entry counts');
ext_test(!coreui_team_bridge_request_https(['REMOTE_ADDR' => '203.0.113.9', 'HTTP_X_FORWARDED_PROTO' => 'https']), 'a forged header from outside does not count');
ext_test(!coreui_team_bridge_request_https(['REMOTE_ADDR' => '127.0.0.1', 'HTTP_X_FORWARDED_PROTO' => 'http']), 'a proxy that says HTTP');

// --- 3. The setting: nothing released until the Inhaber says so, and never for nobody. ---
$plain = coreui_team_bridge_settings_normalise(['accounts' => [3]]);
ext_test($plain['external'] === false, 'not released by default');
ext_test(coreui_team_bridge_settings_normalise(['accounts' => [3], 'external' => true])['external'] === true, 'released for an opened account');
ext_test(coreui_team_bridge_settings_normalise(['accounts' => [], 'external' => true])['external'] === false, 'never released for nobody');
foreach (['yes', 1, null, []] as $odd) {
  if ($odd === null) continue; // a missing value is the default
  ext_refused(static fn() => coreui_team_bridge_settings_normalise(['accounts' => [3], 'external' => $odd]), 'invalid_settings', 422, 'external is true or false: ' . json_encode($odd));
}
$old = coreui_team_bridge_settings_decode(json_encode(['version' => 1, 'accounts' => [3], 'paused' => false, 'limits' => []]));
ext_test($old['valid'] && $old['accounts'] === [3] && $old['external'] === false, 'a setting saved before 0.9.56 lets no key in');
ext_test(coreui_team_bridge_settings_decode(null)['external'] === false && coreui_team_bridge_settings_decode('{broken')['external'] === false, 'closed when unreadable');

// --- 4. The source. ---
$store = (string)file_get_contents($root . '/api/team_bridge_store.php');
$tokens = (string)file_get_contents($root . '/api/team_bridge_tokens.php');
$admin = (string)file_get_contents($root . '/api/admin.php');
$callerAt = strpos($tokens, 'function coreui_team_bridge_token_caller(');
$caller = substr($tokens, (int)$callerAt);
ext_test($callerAt !== false && strpos($caller, "\$refuse('external_access_off', 403)") > strpos($caller, "\$refuse('token_expired', 401)")
  && strpos($caller, "\$refuse('external_access_off', 403)") < strpos($caller, 'last_used_at = NOW(3)'),
  'a key of the opened account is refused before it counts as used, after its own checks');
ext_test(str_contains($admin, 'coreui_team_bridge_admin_state($pdo, $actorLevel, $_SERVER)')
  && str_contains($admin, "coreui_team_bridge_admin_save(\$pdo, (int)\$actorId, \$actorLevel, \$body['team_bridge'] ?? null, \$_SERVER)"),
  'Admin Core passes the request in; the service reads none itself');
ext_test(!str_contains($store, '$_SERVER') && !str_contains($tokens, '$_SERVER'), 'the service reads no request data itself');
ext_test(str_contains($store, "coreui_team_bridge_fail('security_check_failed', 422)"), 'a release that fails the check is refused');
ext_test(str_contains($tokens, 'COREUI_TEAM_BRIDGE_TOKEN_TTL_BOUNDS = [1, COREUI_TEAM_BRIDGE_EXTERNAL_KEY_DAYS]')
  && COREUI_TEAM_BRIDGE_TOKEN_TTL_BOUNDS === [1, 7] && COREUI_TEAM_BRIDGE_TOKEN_TTL_HOUR_BOUNDS === [1, 24], 'keys last 1 to 24 hours or 1 to 7 days');
$texts = (string)file_get_contents($root . '/js/coreui-team-bridge-texts.js');
$english = (string)file_get_contents($root . '/js/coreui-ui-lang-en.js');
foreach (['external_access_off', 'security_check_failed'] as $code) {
  ext_test(preg_match('~\n    ' . $code . ": '([^']+)'~", $texts, $m) === 1, "a German text for {$code}");
  ext_test(str_contains($english, "'" . $m[1] . "': '"), "an English text for {$code}");
}
foreach (['https_address', 'account_ready', 'short_keys', 'limits', 'request_https', 'request_host', 'second_factor'] as $item) {
  ext_test(str_contains($texts, "    {$item}: ["), "the check item {$item} has its German texts");
}

$dbWanted = is_file($root . '/api/config.local.php') || getenv('COREUI_SELFTEST_DB') === '1';
if (!$dbWanted) {
  echo "CoreAI team bridge external access: HTTPS address of the installation, request over HTTPS, nothing released by default, never for nobody, "
    . "keys of hours or days, texts for every new code OK (no database here)\n";
  exit(0);
}

// --- 5. On the database: everything inside one transaction that is rolled back. ---
require_once $root . '/api/config.php';
require_once $root . '/api/db.php';
require_once $root . '/api/helpers.php';
$pdo = stu_pdo();
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
stu_app_settings_install($pdo); // before the transaction: creating that table would commit it
ext_test((bool)$pdo->query("SELECT version FROM stu_schema_migrations WHERE version='073_team_bridge_tokens'")->fetchColumn(), 'migration 073 applied');
// The test's own address: the server's configured one never changes the result.
$address = 'https://bridge.test.invalid';
$count = static function (string $sql, array $params = []) use ($pdo): int {
  $st = $pdo->prepare($sql);
  $st->execute($params);
  return (int)$st->fetchColumn();
};
$mkUser = static function (string $name, int $level, int $guest = 0) use ($pdo): int {
  $pdo->prepare('INSERT INTO stu_users (username, is_guest, permission_level) VALUES (?, ?, ?)')->execute([$name, $guest, $level]);
  return (int)$pdo->lastInsertId();
};
$item = static function (array $check, string $id): array {
  foreach ($check['items'] as $one) if ($one['id'] === $id) return $one;
  ext_test(false, "the check has the item {$id}");
  return [];
};
$tag = bin2hex(random_bytes(5));
$pdo->beginTransaction();
try {
  $a = $mkUser("bridgeext-a-{$tag}@coreui.invalid", 4);
  $b = $mkUser("bridgeext-b-{$tag}@coreui.invalid", 4);
  $boss = $mkUser("bridgeext-owner-{$tag}@coreui.invalid", 0);
  $save = static fn(array $in, ?string $at = null, array $server = []): array
    => coreui_team_bridge_admin_save($pdo, $boss, 0, $in, $server, $at ?? $address);
  $stored = static fn(): array => coreui_team_bridge_settings($pdo);

  // Opened, not released: the check is ready, but a key is refused.
  $view = $save(['account_id' => $a]);
  ext_test($view['setting']['external'] === false && $view['external_check']['ready'] === true, 'opened, not released yet, and the check passes');
  ext_test($view['external_check']['endpoint'] === $address . '/api/team_bridge.php', 'the check names the address TCIs use');
  $person = coreui_team_bridge_person_agent($pdo, $a)['agent_id'];
  $alpha = coreui_team_bridge_agent_add($pdo, $a, $person, ['alias' => 'Test Alpha', 'transport' => 'test'])['agent_id'];
  $issued = coreui_team_bridge_token_issue($pdo, $a, $person, $alpha, ['scopes' => ['read', 'write', 'confirm'], 'ttl_hours' => 2]);
  ext_test($count('SELECT TIMESTAMPDIFF(MINUTE, created_at, expires_at) FROM stu_team_bridge_tokens WHERE id = ?', [$issued['token_info']['token_id']]) === 120,
    'a key of two hours');
  $key = $issued['token'];
  ext_refused(static fn() => coreui_team_bridge_token_caller($pdo, $key, 'rest'), 'external_access_off', 403, 'a key does nothing before the release');
  ext_test($count("SELECT COUNT(*) FROM stu_team_bridge_audit WHERE user_id = ? AND action = 'token_use' AND result = 'refused' AND reason = 'external_access_off'", [$a]) === 1,
    'the refusal is logged for the account');
  ext_test($count('SELECT COUNT(*) FROM stu_team_bridge_tokens WHERE id = ? AND last_used_at IS NULL', [$issued['token_info']['token_id']]) === 1,
    'a refused key does not count as used');

  // Without an HTTPS address no release; nothing changes.
  foreach (['', 'http://bridge.test.invalid', 'https://localhost', 'https://127.0.0.1:8443'] as $at) {
    ext_refused(static fn() => $save(['account_id' => $a, 'external' => true], $at), 'security_check_failed', 422, 'no release without an HTTPS address: ' . json_encode($at));
  }
  ext_test($stored()['external'] === false, 'a refused release changes nothing');
  $noAddress = coreui_team_bridge_admin_state($pdo, 0, [], 'http://bridge.test.invalid')['external_check'];
  ext_test($noAddress['ready'] === false && $item($noAddress, 'https_address')['ok'] === false && $noAddress['endpoint'] === null, 'the check says which item fails');

  // Released: the key works; the admin log has the release, without names.
  $view = $save(['account_id' => $a, 'external' => true]);
  ext_test($view['setting']['external'] === true && $stored()['external'] === true, 'released after the check');
  $who = coreui_team_bridge_token_caller($pdo, $key, 'rest');
  ext_test($who['agent_id'] === $alpha && $who['user_id'] === $a, 'the key works after the release');
  $detail = json_decode((string)$pdo->query("SELECT detail_json FROM stu_admin_audit WHERE action_name = 'team_bridge_settings' AND actor_user_id = {$boss} ORDER BY id DESC LIMIT 1")->fetchColumn(), true);
  ext_test(($detail['external'] ?? null) === true && ($detail['accounts'] ?? null) === 1 && !str_contains((string)json_encode($detail), "bridgeext-"), 'the admin log: released, counts only');
  $status = coreui_team_bridge_api($pdo, $who, 'GET', ['action' => 'status'], []);
  ext_test($status['status'] === 200 && $status['body']['bridge']['external'] === true && array_key_exists('endpoint', $status['body']['bridge']),
    'the status says the access from outside is released');

  // The release stays while the account stays (pause, limits), and ends when it changes or the bridge closes.
  $save(['account_id' => $a, 'paused' => true]);
  ext_test($stored()['external'] === true, 'pausing keeps the release');
  $paused = coreui_team_bridge_api($pdo, coreui_team_bridge_token_caller($pdo, $key, 'rest'), 'GET', ['action' => 'status'], []);
  ext_test($paused['status'] === 503 && $paused['body'] === ['ok' => false, 'error' => 'bridge_paused'], 'paused: the key does nothing');
  $save(['account_id' => $a, 'limits' => ['sends_per_minute' => 20]]);
  ext_test($stored()['external'] === true, 'new limits keep the release');
  $loose = coreui_team_bridge_admin_state($pdo, 0, [], $address)['external_check'];
  ext_test($loose['ready'] === true && $item($loose, 'limits')['ok'] === false && $item($loose, 'limits')['looser'] === ['sends_per_minute'],
    'looser limits are shown, not required');
  $save(['account_id' => $b]);
  ext_test($stored()['external'] === false, 'another account ends the release');
  $save(['account_id' => $a]);
  ext_test($stored()['external'] === false, 'and coming back does not bring it back');
  ext_refused(static fn() => coreui_team_bridge_token_caller($pdo, $key, 'rest'), 'external_access_off', 403, 'refused again');
  $save(['account_id' => $a, 'external' => true]);
  $save(['account_id' => null, 'external' => true]);
  ext_test($stored()['external'] === false && $stored()['accounts'] === [], 'closing ends the release, whatever the form says');
  ext_refused(static fn() => $save(['account_id' => $a, 'external' => 'yes']), 'invalid_settings', 422, 'external is true or false');
  ext_refused(static fn() => $save(['account_id' => $a, 'release' => true]), 'invalid_settings', 422, 'no unknown field');
  ext_refused(static fn() => coreui_team_bridge_admin_save($pdo, $a, 4, ['account_id' => $a, 'external' => true], [], $address), 'owner_only', 403, 'the Inhaber only');

  // A key of an account the bridge is not open for says bridge_closed, as before.
  $save(['account_id' => $b, 'external' => true]);
  ext_test(coreui_team_bridge_api($pdo, coreui_team_bridge_token_caller($pdo, $key, 'rest'), 'GET', ['action' => 'status'], [])['body']
    === ['ok' => false, 'error' => 'bridge_closed'], 'a key of an account that is not opened: bridge_closed');

  // A key that lasts longer than seven days (made before 0.9.56) stops the release until it is revoked.
  $save(['account_id' => $a]);
  $long = coreui_team_bridge_token_new();
  $pdo->prepare("INSERT INTO stu_team_bridge_tokens (user_id, agent_id, token_sha256, hint, audience, scopes, expires_at) VALUES (?, ?, ?, ?, 'rest', 'read', NOW(3) + INTERVAL 30 DAY)")
    ->execute([$a, $alpha, coreui_team_bridge_token_hash($long), coreui_team_bridge_token_hint($long)]);
  $longId = (int)$pdo->lastInsertId();
  ext_refused(static fn() => $save(['account_id' => $a, 'external' => true]), 'security_check_failed', 422, 'no release while a key lasts thirty days');
  $check = coreui_team_bridge_admin_state($pdo, 0, [], $address)['external_check'];
  ext_test($item($check, 'short_keys') === ['id' => 'short_keys', 'required' => true, 'ok' => false, 'active' => 2, 'long' => 1, 'max_days' => 7],
    'the check counts the keys: ' . json_encode($item($check, 'short_keys')));
  coreui_team_bridge_token_revoke($pdo, $a, $person, $longId);
  $save(['account_id' => $a, 'external' => true]);
  ext_test($stored()['external'] === true, 'released once the long key is revoked');
  ext_refused(static fn() => coreui_team_bridge_token_issue($pdo, $a, $person, $alpha, ['scopes' => ['read'], 'ttl_days' => 30]), 'invalid_ttl', 422,
    'no new key longer than seven days');

  // A banned account or one in lockdown mode cannot be released.
  $save(['account_id' => $a, 'external' => false]);
  ext_test($stored()['external'] === false, 'the Inhaber withdraws the release');
  $pdo->prepare('UPDATE stu_users SET banned_until = NOW() + INTERVAL 1 DAY WHERE id = ?')->execute([$a]);
  ext_refused(static fn() => $save(['account_id' => $a, 'external' => true]), 'security_check_failed', 422, 'not for a banned account');
  $pdo->prepare('UPDATE stu_users SET banned_until = NULL WHERE id = ?')->execute([$a]);
  $pdo->exec('SAVEPOINT bridge_ext_lockdown');
  coreui_security_put($pdo, $a, ['lockdown' => 1]);
  ext_refused(static fn() => $save(['account_id' => $a, 'external' => true]), 'security_check_failed', 422, 'not for an account in lockdown mode');
  ext_test($item(coreui_team_bridge_admin_state($pdo, 0, [], $address)['external_check'], 'account_ready')['ok'] === false, 'the check names the account');
  $pdo->exec('ROLLBACK TO SAVEPOINT bridge_ext_lockdown');

  // The hints: the request over HTTPS and to the installation's host, and a second factor.
  $hints = coreui_team_bridge_admin_state($pdo, 0, ['HTTPS' => 'on', 'HTTP_HOST' => 'bridge.test.invalid'], $address)['external_check'];
  ext_test($item($hints, 'request_https')['ok'] === true && $item($hints, 'request_host')['ok'] === true && $item($hints, 'request_https')['required'] === false,
    'a request over HTTPS to the installation\'s host');
  $other = coreui_team_bridge_admin_state($pdo, 0, ['HTTP_HOST' => '192.168.1.5:8080'], $address)['external_check'];
  ext_test($item($other, 'request_https')['ok'] === false && $item($other, 'request_host')['ok'] === false && $other['ready'] === true,
    'another host and plain HTTP are shown, not required');
  ext_test($item($hints, 'second_factor')['ok'] === false && $item($hints, 'second_factor')['required'] === false, 'no second factor yet: shown');
  $json = (string)json_encode($hints);
  ext_test(!str_contains($json, 'bridgeext-') && !str_contains($json, $key) && !str_contains($json, 'ctb_') && !str_contains($json, 'sha256'),
    'the check shows numbers and yes or no only');

  // The account's deletion ends the release.
  $save(['account_id' => $a, 'external' => true]);
  coreui_team_bridge_forget_account_tx($pdo, $a);
  $raw = json_decode((string)$pdo->query("SELECT value FROM stu_app_settings WHERE k = '" . COREUI_TEAM_BRIDGE_SETTING . "'")->fetchColumn(), true);
  ext_test(($raw['accounts'] ?? null) === [] && ($raw['external'] ?? null) === false, 'the deleted account leaves no release behind');
} finally {
  if ($pdo->inTransaction()) $pdo->rollBack();
}
echo "CoreAI team bridge external access: released only after the check (HTTPS address, ready account, keys of at most seven days), "
  . "kept while the account stays, ended when it changes, closes or is deleted, keys refused until the release, keys of hours, "
  . "hints shown without names OK (database, rolled back)\n";
