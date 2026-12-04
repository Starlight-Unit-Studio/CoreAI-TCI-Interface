<?php
declare(strict_types=1);
/*
 * CoreAI 0.8.57: saved sign-ins of Mara's browser in Settings > Passwörter and the person's password
 * managers on the sign-in card.
 *
 * Part 1 checks the pure rules of api/browse_pwm.php: which address of a manager may be reached
 * (http(s) only, no user, query or fragment, HTTPS for public hosts, a private address only when the
 * operator lists it, for the accounts named there, DNS answers that point inside are refused), which
 * value of an entry goes into which field of the card, the sites of an entry, the registry of
 * managers and the known refusals.
 * Part 2 runs a stand-in for "bw serve" (Bitwarden) and for 1Password Connect on 127.0.0.1 and the
 * real api/browse_logins.php and api/console_browse_pwm.php in a separate PHP process per request
 * against a SQLite test database: own rows only, guests, Playwright off, choosing an account,
 * revoking, adding, checking and removing a manager (token sealed, never answered), the entries of
 * the site of the pause only (an entry for a look-alike site never shows and never fills), values
 * sealed for the worker's key of the pause, one-time codes, redirects and huge answers refused.
 * No password, token or code is ever answered or logged.
 */
if (PHP_SAPI !== 'cli') exit(1);
const BL_ROOT = __DIR__ . '/..';
date_default_timezone_set('UTC');

/** SQLite understands NOW() as datetime('now') (UTC, like the test rows). */
final class BrowseLoginsTestPdo extends PDO {
  public function __construct(string $dsn) {
    parent::__construct($dsn, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
  }
  private function sqlite(string $q): string { return str_replace('NOW()', "datetime('now')", $q); }
  public function prepare(string $query, array $options = []): PDOStatement|false { return parent::prepare($this->sqlite($query), $options); }
  public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false {
    return $fetchMode === null ? parent::query($this->sqlite($query)) : parent::query($this->sqlite($query), $fetchMode, ...$fetchModeArgs);
  }
}

// ------------------------------------------------------------------ child: one real request
if (($argv[1] ?? '') === '--child') {
  $case = json_decode((string)file_get_contents((string)($argv[2] ?? '')), true);
  if (!is_array($case)) exit(2);
  $GLOBALS['BL_CASE'] = $case;
  define('STU_DB_PASS', 'browse-logins-test-pass');
  define('STU_EMBER_PWM_PRIVATE_HOSTS', (string)$case['private_hosts']);
  require_once BL_ROOT . '/api/browse_handoff.php';
  require_once BL_ROOT . '/api/browse_sessions.php';
  require_once BL_ROOT . '/api/browse_pwm.php';
  $_SERVER['REQUEST_METHOD'] = (string)$case['method'];
  $store = (string)file_get_contents(BL_ROOT . '/api/console_session_store.php');
  if (preg_match('~function coreui_console_session_normalize_id\(.*?\n}\n~s', $store, $m) !== 1) exit(3);
  eval($m[0]);
  function stu_json($data, int $status = 200): void {
    echo json_encode(['status' => $status, 'data' => $data], JSON_UNESCAPED_UNICODE);
    exit;
  }
  function stu_pdo(): PDO { return new BrowseLoginsTestPdo('sqlite:' . $GLOBALS['BL_CASE']['db']); }
  function stu_require_user_id(): int {
    $uid = (int)$GLOBALS['BL_CASE']['uid'];
    if ($uid <= 0) stu_json(['ok' => false, 'error' => 'auth_required'], 401);
    return $uid;
  }
  function stu_enforce_maintenance(PDO $pdo, int $uid): void {}
  function stu_csrf_token(): string { return 'csrf-test-token'; }
  function stu_require_csrf(): void {
    if (empty($GLOBALS['BL_CASE']['csrf'])) stu_json(['ok' => false, 'error' => 'csrf_failed'], 403);
    $GLOBALS['BL_CSRF_DONE'] = true;
  }
  function stu_read_json_body(): array {
    if (empty($GLOBALS['BL_CSRF_DONE'])) stu_json(['ok' => false, 'error' => 'body_before_csrf'], 599);
    return $GLOBALS['BL_CASE']['body'];
  }
  function coreui_console_session_require(PDO $pdo, int $uid, string $sessionId, bool $forWrite = false): array {
    if (!in_array($uid . ':' . $sessionId, ['5:chat-0001', '6:chat-0003', '7:chat-0007'], true)) {
      throw new RuntimeException('session_not_found');
    }
    return ['id' => $sessionId];
  }
  function coreui_ai_runtime_apply(PDO $pdo, int $uid): void { $GLOBALS['BL_APPLIED'] = $uid; }
  function ember_browse_enabled(): bool {
    return in_array((int)($GLOBALS['BL_APPLIED'] ?? 0), $GLOBALS['BL_CASE']['allowed'], true);
  }
  function stu__log_error(array $entry): void {
    file_put_contents($GLOBALS['BL_CASE']['log'], json_encode($entry, JSON_UNESCAPED_UNICODE) . "\n", FILE_APPEND);
  }
  require (string)$case['endpoint'];
  echo json_encode(['status' => 0, 'data' => 'no answer']);
  exit;
}

function bl_test(bool $ok, string $message): void {
  if (!$ok) { fwrite(STDERR, "Browse logins FAIL: {$message}\n"); exit(1); }
}
function bl_free_port(): int {
  $server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
  bl_test($server !== false, 'a free port for the stand-in managers');
  $name = stream_socket_get_name($server, false);
  fclose($server);
  return (int)substr((string)$name, strrpos((string)$name, ':') + 1);
}
function bl_b64url(string $raw): string { return rtrim(strtr(base64_encode($raw), '+/', '-_'), '='); }
/** The worker's half of the sealing (tools/coreai_browse_handoff.py does the same in Python). */
function bl_open(?string $sealed, string $workerSecret, string $workerPublic, int $jobId, int $seq): ?string {
  if (!is_string($sealed) || !str_starts_with($sealed, 'h1:')) return null;
  $raw = base64_decode(substr($sealed, 3), true);
  if (!is_string($raw) || strlen($raw) < 60) return null;
  $epk = substr($raw, 0, 32);
  $shared = sodium_crypto_scalarmult($workerSecret, $epk);
  $info = coreui_browse_handoff_info($jobId, $seq);
  $key = hash_hkdf('sha256', $shared, 32, $info, $epk . $workerPublic);
  $plain = openssl_decrypt(substr($raw, 60), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, substr($raw, 32, 12), substr($raw, 44, 16), $info);
  return is_string($plain) ? $plain : null;
}

$port = bl_free_port();
$closed = bl_free_port();
define('STU_DB_PASS', 'browse-logins-test-pass');
$privateHosts = "127.0.0.1:{$port}=5|7, 127.0.0.1:{$closed};[::1]:8087 bw.lan:8087=9 bad-entry 10.0.0.9:99999 ";
define('STU_EMBER_PWM_PRIVATE_HOSTS', $privateHosts);
require_once BL_ROOT . '/api/browse_handoff.php';
require_once BL_ROOT . '/api/browse_sessions.php';
require_once BL_ROOT . '/api/browse_pwm.php';

// ------------------------------------------------------------------ Part 1: the pure rules
bl_test(coreui_pwm_private_hosts() === [
  ['host' => '127.0.0.1', 'port' => $port, 'uids' => [5, 7]], ['host' => '127.0.0.1', 'port' => $closed, 'uids' => null],
  ['host' => '::1', 'port' => 8087, 'uids' => null], ['host' => 'bw.lan', 'port' => 8087, 'uids' => [9]],
  ['host' => '10.0.0.9', 'port' => 99999, 'uids' => null],
], 'the operator list: host, port and the accounts named: ' . json_encode(coreui_pwm_private_hosts()));
$dns = static fn(array $map) => static fn(string $host): array => $map[$host] ?? [];
$public = $dns(['vault.example.org' => ['93.184.216.34'], 'mixed.example.org' => ['93.184.216.34', '10.0.0.5'],
  'rebind.example.org' => ['127.0.0.1'], 'bw.lan' => ['192.168.1.20'], 'v6.example.org' => ['2606:4700::6810:84e5'],
  'meta.example.org' => ['169.254.169.254'], 'cgnat.example.org' => ['100.64.0.1'], 'localhost' => ['127.0.0.1', '::1']]);
$endpoint = static function (string $url, int $uid) use ($public) {
  try { return coreui_pwm_endpoint($url, $uid, $public); } catch (RuntimeException $e) { return $e->getMessage(); }
};
$ok = $endpoint('https://vault.example.org/api/', 5);
bl_test(is_array($ok) && $ok['base'] === 'https://vault.example.org:443/api' && $ok['ip'] === '93.184.216.34' && $ok['private'] === false,
  'a public HTTPS address, pinned to its resolved IP: ' . json_encode($ok));
bl_test(is_array($endpoint('https://v6.example.org:8443', 5)) && $endpoint('https://v6.example.org:8443', 5)['base'] === 'https://v6.example.org:8443',
  'a public IPv6 host');
foreach ([
  'http://vault.example.org' => 'pwm_endpoint_insecure',
  'https://user:pass@vault.example.org' => 'pwm_endpoint_invalid',
  'https://vault.example.org/?x=1' => 'pwm_endpoint_invalid',
  'https://vault.example.org/#x' => 'pwm_endpoint_invalid',
  'https://vault.example.org/a/../b' => 'pwm_endpoint_invalid',
  'https://vault.example.org/a b' => 'pwm_endpoint_invalid',
  "https://vault.example.org/a\nb" => 'pwm_endpoint_invalid',
  "https://vault.example.org/a\tb" => 'pwm_endpoint_invalid',
  'https://vault.example.org/%2e%2e' => 'pwm_endpoint_invalid',
  'ftp://vault.example.org' => 'pwm_endpoint_invalid',
  'file:///etc/passwd' => 'pwm_endpoint_invalid',
  'javascript:alert(1)' => 'pwm_endpoint_invalid',
  'vault.example.org' => 'pwm_endpoint_invalid',
  'https://vault.example.org:0' => 'pwm_endpoint_invalid',
  'https://vault.example.org:70000' => 'pwm_endpoint_invalid',
  'https://' . str_repeat('a', 250) . '.org' => 'pwm_endpoint_invalid',
  '' => 'pwm_endpoint_invalid',
  'https://unknown.example.org' => 'pwm_endpoint_unresolved',
  'https://mixed.example.org' => 'pwm_endpoint_private',
  'https://rebind.example.org' => 'pwm_endpoint_private',
  'https://meta.example.org' => 'pwm_endpoint_private',
  'https://cgnat.example.org' => 'pwm_endpoint_private',
  'http://169.254.169.254/latest' => 'pwm_endpoint_private',
  'http://127.0.0.1:8087' => 'pwm_endpoint_private',
  'http://0.0.0.0:' . $port => 'pwm_endpoint_private',
  'http://localhost:' . $port => 'pwm_endpoint_private',
  'http://[::ffff:127.0.0.1]:' . $port => 'pwm_endpoint_private',
] as $url => $error) {
  bl_test($endpoint($url, 5) === $error, "address {$url}: " . json_encode($endpoint($url, 5)) . " instead of {$error}");
}
$listed = $endpoint('http://127.0.0.1:' . $port, 5);
bl_test(is_array($listed) && $listed['private'] === true && $listed['base'] === 'http://127.0.0.1:' . $port, 'a listed private address for its account');
bl_test($endpoint('http://127.0.0.1:' . $port, 6) === 'pwm_endpoint_private', 'not for an account the operator did not name');
bl_test(is_array($endpoint('http://127.0.0.1:' . $closed, 6)), 'a private address listed for every account');
bl_test(is_array($endpoint('http://[::1]:8087', 6)) && $endpoint('http://[::1]:8087', 6)['base'] === 'http://[::1]:8087', 'IPv6 loopback listed');
bl_test(is_array($endpoint('http://bw.lan:8087', 9)) && $endpoint('http://bw.lan:8087', 5) === 'pwm_endpoint_private'
  && $endpoint('http://bw.lan:8088', 9) === 'pwm_endpoint_private', 'a LAN name: only its port, only its account');

bl_test(coreui_pwm_sites(['https://konto.example.org/login', 'example.org', 'www.example.org:8443/x', 'androidapp://org.example',
  '', '  ', 'http://localhost:3000', 'https://example.org.evil.example/', 'co.uk']) === ['example.org', 'localhost', 'evil.example'],
  'the sites of an entry: ' . json_encode(coreui_pwm_sites(['https://konto.example.org/login', 'example.org', 'androidapp://x'])));

$fill = 'coreui_pwm_fill_fields';
$entry = ['username' => 'max@example.org', 'password' => 'Geheim-57', 'sites' => ['example.org']];
bl_test($fill([['n' => '1', 'type' => 'email'], ['n' => '2', 'type' => 'password']], $entry) === ['1' => 'max@example.org', '2' => 'Geheim-57'],
  'name and password');
bl_test($fill([['n' => '1', 'type' => 'text'], ['n' => '2', 'type' => 'text'], ['n' => '3', 'type' => 'password']], $entry)
  === ['1' => 'max@example.org', '3' => 'Geheim-57'], 'only the first field for a name gets the name');
bl_test($fill([['n' => '1', 'type' => 'password'], ['n' => '2', 'type' => 'password']], $entry) === ['1' => 'Geheim-57', '2' => 'Geheim-57'],
  'every password field gets the password');
bl_test($fill([['n' => '1', 'type' => 'email'], ['n' => '2', 'type' => 'password']], ['username' => '', 'password' => 'P'] + $entry) === ['2' => 'P'],
  'an entry without a name fills the password only');
bl_test($fill([['n' => '1', 'type' => 'tel'], ['n' => '2', 'type' => 'number']], $entry) === null
  && $fill([['n' => '1', 'type' => 'email']], ['username' => '', 'password' => ''] + $entry) === null && $fill([], $entry) === null,
  'nothing to fill');
bl_test($fill([['n' => '0', 'type' => 'email'], ['n' => '10', 'type' => 'password'], ['n' => 'x', 'type' => 'password'], 'no field',
  ['type' => 'password']], $entry) === null, 'only numbered card fields');

bl_test(coreui_pwm_error_code(new RuntimeException('pwm_auth')) === 'pwm_auth' && coreui_pwm_error_code(new RuntimeException('boom')) === ''
  && coreui_pwm_error_code(new PDOException('pwm_auth')) === '' && coreui_pwm_error_code(new LogicException('pwm_auth')) === ''
  && coreui_pwm_error_code(new RuntimeException('pwm_Auth')) === '', 'only the module\'s own refusals are known');
$providers = coreui_pwm_providers();
bl_test(array_keys($providers) === ['bitwarden', 'onepassword'], 'the managers: Bitwarden and 1Password Connect');
foreach ($providers as $id => $provider) {
  bl_test($provider instanceof CoreuiPasswordManager && $provider->id() === $id && $provider->name() !== ''
    && $provider->endpointHint() !== '', "{$id} implements the interface");
}
bl_test($providers['bitwarden']->tokenRequired() === false && $providers['onepassword']->tokenRequired() === true,
  'bw serve has no token, Connect needs one');
bl_test(coreui_pwm_provider('keepass') === null && coreui_pwm_provider('') === null, 'unknown managers');
bl_test(COREUI_PWM_MAX_CONNECTIONS === COREUI_PWM_MAX_CONNECTIONS_PUBLIC, 'the live view knows the same number of managers');

// ------------------------------------------------------------------ Part 2: stand-in managers
$tmp = sys_get_temp_dir() . '/coreai-browse-logins-' . bin2hex(random_bytes(6));
bl_test(@mkdir($tmp, 0700), 'temporary folder');
$serverPid = 0;
register_shutdown_function(static function () use ($tmp, &$serverPid): void {
  if ($serverPid > 0 && function_exists('posix_kill')) @posix_kill($serverPid, 15);
  if ($serverPid > 0) @exec('kill ' . (int)$serverPid . ' 2>/dev/null');
  foreach (glob($tmp . '/*') ?: [] as $file) @unlink($file);
  @rmdir($tmp);
});
$state = $tmp . '/manager-state.json';
$hits = $tmp . '/manager-hits.log';
file_put_contents($state, '{}');
touch($hits);
$BW1 = '11111111-1111-4111-8111-111111111111';  // example.org with a one-time code
$BW2 = '22222222-2222-4222-8222-222222222222';  // a look-alike site: example.org.evil.example
$BW3 = '33333333-3333-4333-8333-333333333333';  // a secure note for example.org
$BW4 = '44444444-4444-4444-8444-444444444444';  // example.org, password only, no code
$VAULT = 'aaaaaaaaaaaaaaaaaaaaaaaaaa';
$OP1 = 'bbbbbbbbbbbbbbbbbbbbbbbbbb';
$OP2 = 'cccccccccccccccccccccccccc';
$OP3 = 'dddddddddddddddddddddddddd';
$router = <<<'PHP'
<?php
$state = json_decode((string)@file_get_contents(STATE_FILE), true) ?: [];
$uri = (string)$_SERVER['REQUEST_URI'];
$path = (string)parse_url($uri, PHP_URL_PATH);
parse_str((string)parse_url($uri, PHP_URL_QUERY), $query);
file_put_contents(HITS_FILE, json_encode(['path' => $path, 'query' => $query, 'auth' => (string)($_SERVER['HTTP_AUTHORIZATION'] ?? '')]) . "\n", FILE_APPEND);
header('Content-Type: application/json');
$send = static function (int $code, $data): void { http_response_code($code); echo json_encode($data); exit; };
if (!empty($state['redirect'])) { header('Location: http://127.0.0.1:9/steal'); http_response_code(302); echo '{}'; exit; }
if (!empty($state['big'])) { echo '{"success":true,"data":"' . str_repeat('x', 3 * 1024 * 1024) . '"}'; exit; }
$bw = [
  BW1 => ['id' => BW1, 'type' => 1, 'name' => 'Konto bei Example', 'login' => ['username' => 'max.mustermann@example.org',
    'password' => 'BW-Geheim-57', 'totp' => 'otpauth://totp/x?secret=JBSWY3DPEHPK3PXP', 'uris' => [['uri' => 'https://konto.example.org/login']]]],
  BW2 => ['id' => BW2, 'type' => 1, 'name' => 'Example (gefälscht)', 'login' => ['username' => 'max', 'password' => 'Phish-57',
    'uris' => [['uri' => 'https://example.org.evil.example/login']]]],
  BW3 => ['id' => BW3, 'type' => 2, 'name' => 'Notiz example.org', 'notes' => 'Notiz-Geheim-57'],
  BW4 => ['id' => BW4, 'type' => 1, 'name' => 'Example ohne Code', 'login' => ['username' => null, 'password' => 'Nur-Passwort-57',
    'totp' => null, 'uris' => [['uri' => 'example.org']]]],
];
if ($path === '/status') $send(200, ['success' => true, 'data' => ['object' => 'template', 'template' => ['status' => $state['bw_status'] ?? 'unlocked']]]);
if ($path === '/list/object/items') $send(200, ['success' => true, 'data' => ['object' => 'list', 'data' => array_values($bw)]]);
if (preg_match('~^/object/item/(.+)$~', $path, $m)) {
  if (!isset($bw[$m[1]])) $send(404, ['success' => false, 'message' => 'Not found.']);
  $send(200, ['success' => true, 'data' => $bw[$m[1]]]);
}
if (preg_match('~^/object/totp/(.+)$~', $path, $m)) {
  if ($m[1] !== BW1) $send(400, ['success' => false, 'message' => 'No TOTP available for this login.']);
  $send(200, ['success' => true, 'data' => ['object' => 'string', 'data' => '123456']]);
}
if (str_starts_with($path, '/v1/')) {
  if (($_SERVER['HTTP_AUTHORIZATION'] ?? '') !== 'Bearer op-token-57') $send(401, ['status' => 401, 'message' => 'Invalid token']);
  if ($path === '/v1/vaults') $send(200, [['id' => VAULT, 'name' => 'Privat'], ['id' => 'NOT-A-VAULT']]);
  if ($path === '/v1/vaults/' . VAULT . '/items') $send(200, [
    ['id' => OP1, 'title' => 'Example (1Password)', 'category' => 'LOGIN', 'urls' => [['href' => 'https://www.example.org']]],
    ['id' => OP2, 'title' => 'Passwort example.org', 'category' => 'PASSWORD', 'urls' => [['href' => 'https://example.org']]],
    ['id' => OP3, 'title' => 'Anderes', 'category' => 'LOGIN', 'urls' => [['href' => 'https://other.example']]],
  ]);
  if ($path === '/v1/vaults/' . VAULT . '/items/' . OP1) $send(200, ['id' => OP1, 'category' => 'LOGIN',
    'urls' => [['href' => 'https://www.example.org']], 'fields' => [['purpose' => 'USERNAME', 'value' => 'eva@example.org'],
    ['purpose' => 'PASSWORD', 'value' => 'OP-Geheim-57'], ['type' => 'OTP', 'totp' => '654321']]]);
  if ($path === '/v1/vaults/' . VAULT . '/items/' . OP3) $send(200, ['id' => OP3, 'category' => 'LOGIN',
    'urls' => [['href' => 'https://other.example']], 'fields' => [['purpose' => 'PASSWORD', 'value' => 'Andere-57']]]);
}
$send(404, ['success' => false]);
PHP;
$defines = "<?php\nconst STATE_FILE = " . var_export($state, true) . ";\nconst HITS_FILE = " . var_export($hits, true) . ";\n"
  . "const BW1 = '{$BW1}'; const BW2 = '{$BW2}'; const BW3 = '{$BW3}'; const BW4 = '{$BW4}';\n"
  . "const VAULT = '{$VAULT}'; const OP1 = '{$OP1}'; const OP2 = '{$OP2}'; const OP3 = '{$OP3}';\n?>";
file_put_contents($tmp . '/router.php', $defines . $router);
$serverPid = (int)exec(escapeshellarg(PHP_BINARY) . ' -S 127.0.0.1:' . $port . ' ' . escapeshellarg($tmp . '/router.php')
  . ' > /dev/null 2>&1 & echo $!');
$up = false;
for ($i = 0; $i < 100 && !$up; $i++) {
  $socket = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.2);
  if ($socket) { fclose($socket); $up = true; } else { usleep(100000); }
}
bl_test($up, 'the stand-in managers listen on 127.0.0.1:' . $port);
$setState = static function (array $value) use ($state): void { file_put_contents($state, json_encode($value)); };

$bwClient = new CoreuiPwmClient(coreui_pwm_endpoint('http://127.0.0.1:' . $port, 5), '');
$opClient = new CoreuiPwmClient(coreui_pwm_endpoint('http://127.0.0.1:' . $port, 5), 'op-token-57');
$bw = $providers['bitwarden'];
$op = $providers['onepassword'];
bl_test($bw->check($bwClient) === 'ok', 'Bitwarden unlocked');
$found = $bw->find($bwClient, 'example.org');
bl_test(array_column($found, 'ref') === [$BW1, $BW4], 'Bitwarden: only logins of the site, never a look-alike or a note: ' . json_encode($found));
bl_test($found[0] === ['ref' => $BW1, 'title' => 'Konto bei Example', 'account' => 'ma•••@example.org'] && $found[1]['account'] === '',
  'title and the start of the user name, nothing more');
bl_test($bw->find($bwClient, 'evil.example')[0]['ref'] === $BW2, 'the look-alike entry belongs to its own site');
bl_test($bw->entry($bwClient, $BW1) === ['username' => 'max.mustermann@example.org', 'password' => 'BW-Geheim-57', 'sites' => ['example.org']],
  'one Bitwarden entry');
bl_test($bw->code($bwClient, $BW1) === '123456' && $bw->code($bwClient, $BW4) === '', 'one-time code, none without a code key');
$refused = static function (callable $call): string {
  try { $call(); return 'no refusal'; } catch (RuntimeException $e) { return $e->getMessage(); }
};
bl_test($refused(fn() => $bw->entry($bwClient, $BW3)) === 'pwm_entry_not_found', 'a note is no login');
bl_test($refused(fn() => $bw->entry($bwClient, '../status')) === 'pwm_entry_not_found'
  && $refused(fn() => $bw->entry($bwClient, '99999999-9999-4999-8999-999999999999')) === 'pwm_entry_not_found', 'unknown or bent entries');
$setState(['bw_status' => 'locked']);
bl_test($bw->check($bwClient) === 'locked' && $refused(fn() => $bw->find($bwClient, 'example.org')) === 'pwm_locked', 'a locked vault lists nothing');
$setState(['bw_status' => 'unauthenticated']);
bl_test($bw->check($bwClient) === 'signed_out', 'a vault without login');
$setState([]);
bl_test($op->check($opClient) === 'ok', '1Password Connect with its token');
bl_test($refused(fn() => $op->check(new CoreuiPwmClient(coreui_pwm_endpoint('http://127.0.0.1:' . $port, 5), 'wrong'))) === 'pwm_auth',
  'a wrong token is refused');
$found = $op->find($opClient, 'example.org');
bl_test($found === [['ref' => $VAULT . ':' . $OP1, 'title' => 'Example (1Password)', 'account' => '']], '1Password: logins of the site only');
bl_test($op->entry($opClient, $VAULT . ':' . $OP1) === ['username' => 'eva@example.org', 'password' => 'OP-Geheim-57', 'sites' => ['example.org']]
  && $op->code($opClient, $VAULT . ':' . $OP1) === '654321' && $op->code($opClient, $VAULT . ':' . $OP3) === '', 'one 1Password entry and its code');
bl_test($refused(fn() => $op->entry($opClient, $VAULT . ':' . $OP2)) === 'pwm_entry_not_found'
  && $refused(fn() => $op->entry($opClient, 'x:y')) === 'pwm_entry_not_found', 'no login, or no reference');
$setState(['redirect' => true]);
bl_test($refused(fn() => $bw->check($bwClient)) === 'pwm_bad_answer', 'a redirect is not followed');
$setState(['big' => true]);
bl_test($refused(fn() => $bw->check($bwClient)) === 'pwm_unreachable', 'an answer above 2 MiB is cut off and refused');
$setState([]);
bl_test($refused(fn() => (new CoreuiPwmClient(coreui_pwm_endpoint('http://127.0.0.1:' . $closed, 5), ''))->get('/status')) === 'pwm_unreachable',
  'nobody listening');
bl_test($refused(fn() => $bwClient->get('/../etc')) === 'pwm_bad_answer' && $refused(fn() => $bwClient->get('status')) === 'pwm_bad_answer',
  'only paths below the address');
$log = array_map(static fn($l) => json_decode($l, true), array_filter(explode("\n", (string)file_get_contents($hits))));
bl_test(in_array(['path' => '/list/object/items', 'query' => ['search' => 'example.org'], 'auth' => ''], $log, true),
  'Bitwarden is searched for the site only, without a token');
bl_test(!in_array('/steal', array_column($log, 'path'), true), 'the redirect target was never asked');

// ------------------------------------------------------------------ Part 3: the real endpoints
$db = $tmp . '/test.sqlite';
$emptyDb = $tmp . '/empty.sqlite';
$pdo = new BrowseLoginsTestPdo('sqlite:' . $db);
$pdo->exec("CREATE TABLE stu_users (id INTEGER PRIMARY KEY, is_guest INTEGER NOT NULL DEFAULT 0, password_hash TEXT NOT NULL DEFAULT '')");
$pdo->exec("INSERT INTO stu_users (id, is_guest) VALUES (5, 0), (6, 0), (7, 1)");
$pdo->exec("CREATE TABLE stu_ember_browse_jobs (id INTEGER PRIMARY KEY, status TEXT, channel TEXT, recipient_uid INTEGER,
  session_id TEXT, wait_kind TEXT NULL, wait_info TEXT NULL, wait_key TEXT NULL, wait_until TEXT NULL, wait_seq INTEGER NOT NULL DEFAULT 0)");
$pdo->exec("CREATE TABLE stu_ember_browse_inputs (id INTEGER PRIMARY KEY AUTOINCREMENT, job_id INTEGER NOT NULL, user_id INTEGER NOT NULL,
  wait_seq INTEGER NOT NULL, kind TEXT NOT NULL, payload TEXT NOT NULL, created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)");
$pdo->exec("CREATE TABLE stu_ember_browse_sessions (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER NOT NULL, site TEXT NOT NULL,
  account_key TEXT NOT NULL, account_label TEXT NOT NULL DEFAULT '', active INTEGER NOT NULL DEFAULT 1, domains TEXT NOT NULL DEFAULT '',
  state TEXT NOT NULL, state_bytes INTEGER NOT NULL DEFAULT 0, cookie_count INTEGER NOT NULL DEFAULT 0, expires_at TEXT NULL,
  created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, last_used_at TEXT NULL,
  UNIQUE (user_id, site, account_key))");
$pdo->exec("CREATE TABLE stu_ember_browse_pwm (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER NOT NULL, provider TEXT NOT NULL,
  label TEXT NOT NULL DEFAULT '', endpoint TEXT NOT NULL, secret TEXT NOT NULL DEFAULT '', last_status TEXT NOT NULL DEFAULT '',
  created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, last_used_at TEXT NULL)");
$pdo->exec("CREATE TRIGGER bl_broken BEFORE INSERT ON stu_ember_browse_pwm WHEN NEW.label = 'Kaputt'
  BEGIN SELECT RAISE(ABORT, 'database refused the row'); END");
bl_test(coreui_browse_sessions_ready($pdo) && !coreui_browse_sessions_ready(new BrowseLoginsTestPdo('sqlite:' . $emptyDb)), 'migration 062');
$session = $pdo->prepare('INSERT INTO stu_ember_browse_sessions (id, user_id, site, account_key, account_label, active, domains, state,
  state_bytes, cookie_count, expires_at) VALUES (?,?,?,?,?,?,?,?,?,?,?)');
foreach ([
  [1, 5, 'example.org', str_repeat('a', 64), 'm•••@example.org', 1, 'example.org,idp.example', 's1:STATE-OF-MAX', 400, 3, '2027-01-01 00:00:00'],
  [2, 5, 'example.org', str_repeat('b', 64), 'e•••@example.org', 0, 'example.org', 's1:STATE-OF-EVA', 300, 2, null],
  [3, 5, 'other.example', str_repeat('c', 64), '', 1, 'other.example', 's1:STATE-SELF', 200, 1, null],
  [4, 6, 'example.org', str_repeat('d', 64), 'x•••@example.org', 1, 'example.org', 's1:STATE-OF-SIX', 100, 1, null],
] as $row) $session->execute($row);

$workerSecret = random_bytes(32);
$workerPublic = sodium_crypto_scalarmult_base($workerSecret);
$workerKey = bl_b64url($workerPublic);
$soon = gmdate('Y-m-d H:i:s', time() + 300);
$card = static fn(string $host) => json_encode(['host' => $host, 'fields' => [['n' => '1', 'type' => 'email'], ['n' => '2', 'type' => 'password']]]);
$job = $pdo->prepare('INSERT INTO stu_ember_browse_jobs (id, status, channel, recipient_uid, session_id, wait_kind, wait_info, wait_key, wait_until, wait_seq)
  VALUES (?,?,?,?,?,?,?,?,?,?)');
foreach ([
  [30, 'running', 'console', 5, 'chat-0001', 'login', $card('konto.example.org'), $workerKey, $soon, 2],
  [31, 'running', 'console', 5, 'chat-0001', 'verify', json_encode(['host' => 'konto.example.org', 'reason' => 'code']), $workerKey, $soon, 3],
  [32, 'running', 'console', 5, 'chat-0001', 'login', $card('example.org.evil.example'), $workerKey, $soon, 4],
  [33, 'running', 'console', 7, 'chat-0007', 'login', $card('konto.example.org'), $workerKey, $soon, 2],
  [34, 'running', 'console', 6, 'chat-0003', 'login', $card('konto.example.org'), $workerKey, $soon, 2],
  [35, 'running', 'console', 5, 'chat-0001', 'login', $card(''), $workerKey, $soon, 5],
  [36, 'running', 'console', 5, 'chat-0001', 'takeover', $card('konto.example.org'), $workerKey, $soon, 6],
] as $row) $job->execute($row);

$errorLog = $tmp . '/error.log';
touch($errorLog);
$answers = '';
$endpoints = [];
$requires = [
  'browse_logins' => "define('STU_CHAT_LIB', 1);\nrequire __DIR__ . '/chat.php';\nrequire_once __DIR__ . '/browse_handoff.php';\n"
    . "require_once __DIR__ . '/browse_sessions.php';\nrequire_once __DIR__ . '/browse_pwm.php';\n",
  'console_browse_pwm' => "define('STU_CHAT_LIB', 1);\nrequire __DIR__ . '/chat.php';\nrequire_once __DIR__ . '/browse_handoff.php';\n"
    . "require_once __DIR__ . '/browse_sessions.php';\nrequire_once __DIR__ . '/browse_pwm.php';\n",
];
foreach ($requires as $name => $block) {
  $source = (string)file_get_contents(BL_ROOT . '/api/' . $name . '.php');
  bl_test(str_starts_with($source, "<?php\ndeclare(strict_types=1);\n") && substr_count($source, $block) === 1, "{$name}.php loads its libraries as expected");
  $endpoints[$name] = $tmp . '/' . $name . '.php';
  file_put_contents($endpoints[$name], str_replace($block, '', $source));
}
$request = static function (string $name, string $method, array $body, array $over = []) use ($tmp, $db, $errorLog, $endpoints, $privateHosts, &$answers): array {
  $case = $over + ['method' => $method, 'csrf' => true, 'uid' => 5, 'allowed' => [5, 6, 7], 'db' => $db, 'log' => $errorLog,
    'endpoint' => $endpoints[$name], 'body' => $body, 'private_hosts' => $privateHosts];
  $file = $tmp . '/case.json';
  file_put_contents($file, json_encode($case, JSON_UNESCAPED_UNICODE));
  $out = [];
  exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' --child ' . escapeshellarg($file) . ' 2>&1', $out, $rc);
  @unlink($file);
  $text = implode("\n", $out);
  $answers .= $text . "\n";
  $answer = json_decode($text, true);
  bl_test($rc === 0 && is_array($answer), "{$name} answers JSON: " . mb_substr($text, 0, 400));
  $data = $answer['data'];
  return [(int)$answer['status'], is_array($data) ? (string)($data['error'] ?? (!empty($data['ok']) ? 'ok' : '')) : '', is_array($data) ? $data : []];
};
$logins = static fn(string $method, array $body = [], array $over = []) => $request('browse_logins', $method, $body, $over);
$pwm = static fn(array $body, array $over = []) => $request('console_browse_pwm', 'POST', $body, $over);
$rows = static function (string $sql, array $args = []) use ($pdo): array {
  $st = $pdo->prepare($sql);
  $st->execute($args);
  return $st->fetchAll(PDO::FETCH_ASSOC);
};

// --- Settings > Passwörter: the saved sign-ins
[$status, $error, $data] = $logins('GET');
bl_test($status === 200 && $error === 'ok' && $data['guest'] === false && $data['allowed'] === true && $data['csrf_token'] === 'csrf-test-token',
  "the page state: {$status} {$error}");
bl_test(array_column($data['sessions'], 'id') === [1, 2, 3], 'only the own sign-ins, the chosen one first per site: ' . json_encode(array_column($data['sessions'], 'id')));
bl_test($data['sessions'][0] === ['id' => 1, 'site' => 'example.org', 'account' => 'm•••@example.org', 'active' => true, 'also' => ['idp.example'],
  'cookies' => 3, 'bytes' => 400, 'expires_at' => '2027-01-01 00:00:00', 'saved_at' => $data['sessions'][0]['saved_at'],
  'created_at' => $data['sessions'][0]['created_at'], 'used_at' => null], 'what a sign-in shows: ' . json_encode($data['sessions'][0]));
$json = json_encode($data);
bl_test(!str_contains($json, 'STATE-') && !str_contains($json, 'account_key') && !str_contains($json, str_repeat('a', 64)),
  'never the sealed state or the account key');
bl_test(array_column($data['providers'], 'id') === ['bitwarden', 'onepassword'] && $data['providers'][1]['token'] === true
  && $data['managers'] === [], 'the managers a person can connect');
[$status, $error, $data] = $logins('GET', [], ['uid' => 7]);
bl_test($status === 200 && $data['guest'] === true && $data['allowed'] === false && $data['sessions'] === [], 'a guest sees nothing to keep');
[$status, $error, $data] = $logins('GET', [], ['allowed' => [6]]);
bl_test($status === 200 && $data['allowed'] === false && count($data['sessions']) === 3, 'Playwright off: the list stays, nothing new');
foreach ([
  'no migration 062' => ['GET', [], ['db' => $emptyDb], 503, 'browse_sessions_migration_required'],
  'no CSRF' => ['POST', ['action' => 'revoke', 'id' => 1], ['csrf' => false], 403, 'csrf_failed'],
  'PUT' => ['PUT', [], [], 405, 'method_not_allowed'],
  'not signed in' => ['GET', [], ['uid' => 0], 401, 'auth_required'],
  'unknown action' => ['POST', ['action' => 'export'], [], 400, 'invalid_action'],
  'revoke another person\'s sign-in' => ['POST', ['action' => 'revoke', 'id' => 4], [], 404, 'not_found'],
  'choose another person\'s sign-in' => ['POST', ['action' => 'activate', 'id' => 4], [], 404, 'not_found'],
  'choose as a guest' => ['POST', ['action' => 'activate', 'id' => 2], ['uid' => 7], 403, 'guest_not_allowed'],
  'choose while Playwright is off' => ['POST', ['action' => 'activate', 'id' => 2], ['allowed' => [6]], 403, 'browse_not_allowed'],
] as $name => [$method, $body, $over, $wantStatus, $wantError]) {
  [$status, $error] = $logins($method, $body, $over);
  bl_test($status === $wantStatus && $error === $wantError, "{$name}: {$status} {$error} instead of {$wantStatus} {$wantError}");
}
bl_test(count($rows('SELECT id FROM stu_ember_browse_sessions')) === 4
  && $rows('SELECT id FROM stu_ember_browse_sessions WHERE active=1 ORDER BY id') === [['id' => 1], ['id' => 3], ['id' => 4]], 'refusals change nothing');
[$status, $error, $data] = $logins('POST', ['action' => 'activate', 'id' => 2]);
bl_test($status === 200 && $rows('SELECT id, active FROM stu_ember_browse_sessions ORDER BY id') === [
  ['id' => 1, 'active' => 0], ['id' => 2, 'active' => 1], ['id' => 3, 'active' => 1], ['id' => 4, 'active' => 1]],
  'choosing an account switches only the own rows of that site');
[$status, $error] = $logins('POST', ['action' => 'revoke', 'id' => 2], ['allowed' => []]);
bl_test($status === 200 && count($rows('SELECT id FROM stu_ember_browse_sessions WHERE id=2')) === 0, 'revoking works while Playwright is off');
[$status, $error] = $logins('POST', ['action' => 'revoke_all'], ['uid' => 7]);
bl_test($status === 200 && count($rows('SELECT id FROM stu_ember_browse_sessions')) === 3, 'a guest revokes nothing of others');
[$status, $error, $data] = $logins('POST', ['action' => 'revoke_all']);
bl_test($status === 200 && $data['sessions'] === [] && $rows('SELECT id FROM stu_ember_browse_sessions') === [['id' => 4]],
  '"Alle widerrufen" removes the own sign-ins only');

// --- Settings > Passwörter: the password managers
$bwUrl = 'http://127.0.0.1:' . $port;
foreach ([
  'a guest connects nothing' => [['action' => 'pwm_add', 'provider' => 'bitwarden', 'endpoint' => $bwUrl], ['uid' => 7], 403, 'guest_not_allowed'],
  'Playwright off' => [['action' => 'pwm_add', 'provider' => 'bitwarden', 'endpoint' => $bwUrl], ['allowed' => [6]], 403, 'browse_not_allowed'],
  'an unknown manager' => [['action' => 'pwm_add', 'provider' => 'keepass', 'endpoint' => $bwUrl], [], 400, 'pwm_provider_unknown'],
  'a private address not listed for this account' => [['action' => 'pwm_add', 'provider' => 'bitwarden', 'endpoint' => $bwUrl], ['uid' => 6], 400, 'pwm_endpoint_private'],
  'the cloud metadata address' => [['action' => 'pwm_add', 'provider' => 'bitwarden', 'endpoint' => 'http://169.254.169.254'], [], 400, 'pwm_endpoint_private'],
  'Connect without its token' => [['action' => 'pwm_add', 'provider' => 'onepassword', 'endpoint' => $bwUrl, 'token' => ''], [], 400, 'pwm_token_required'],
  'a token with a line break' => [['action' => 'pwm_add', 'provider' => 'onepassword', 'endpoint' => $bwUrl, 'token' => "op\ntoken"], [], 400, 'pwm_token_invalid'],
  'check another person\'s manager' => [['action' => 'pwm_test', 'id' => 1], [], 404, 'not_found'],
] as $name => [$body, $over, $wantStatus, $wantError]) {
  [$status, $error] = $logins('POST', $body, $over);
  bl_test($status === $wantStatus && $error === $wantError, "{$name}: {$status} {$error} instead of {$wantStatus} {$wantError}");
}
bl_test($rows('SELECT id FROM stu_ember_browse_pwm') === [], 'no refused connection is stored');
[$status, $error, $data] = $logins('POST', ['action' => 'pwm_add', 'provider' => 'bitwarden', 'label' => '  Mein Tresor  ', 'endpoint' => $bwUrl]);
bl_test($status === 200 && $data['checked'] === 'ok' && $data['managers'][0]['label'] === 'Mein Tresor' && $data['managers'][0]['status'] === 'ok'
  && $data['managers'][0]['token'] === false && $data['managers'][0]['provider_name'] === 'Bitwarden', "Bitwarden connected and checked: {$status} {$error}");
$bwId = (int)$data['checked_id'];
[$status, $error, $data] = $logins('POST', ['action' => 'pwm_add', 'provider' => 'onepassword', 'endpoint' => $bwUrl, 'token' => 'op-token-57']);
$opId = (int)$data['checked_id'];
bl_test($status === 200 && $data['checked'] === 'ok' && $data['managers'][1]['token'] === true && $data['managers'][1]['label'] === '1Password Connect',
  '1Password Connect connected with its token');
$secret = (string)$rows('SELECT secret FROM stu_ember_browse_pwm WHERE id=?', [$opId])[0]['secret'];
bl_test(str_starts_with($secret, 's1:') && !str_contains($secret, 'op-token') && coreui_secret_open($secret, 'browse-pwm|5') === 'op-token-57'
  && coreui_secret_open($secret, 'browse-pwm|6') === null, 'the token is sealed for this account');
[$status, $error, $data] = $logins('POST', ['action' => 'pwm_add', 'provider' => 'onepassword', 'endpoint' => $bwUrl, 'token' => 'wrong-token']);
$wrongId = (int)$data['checked_id'];
bl_test($status === 200 && $data['checked'] === 'pwm_auth', 'a wrong token is saved and shown as refused');
[$status, $error, $data] = $logins('POST', ['action' => 'pwm_add', 'provider' => 'bitwarden', 'endpoint' => 'http://127.0.0.1:' . $closed]);
$closedId = (int)$data['checked_id'];
bl_test($status === 200 && $data['checked'] === 'pwm_unreachable', 'a manager nobody answers for');
[$status, $error, $data] = $logins('POST', ['action' => 'pwm_add', 'provider' => 'bitwarden', 'endpoint' => $bwUrl, 'label' => 'Fünf']);
$fifthId = (int)$data['checked_id'];
[$status, $error] = $logins('POST', ['action' => 'pwm_add', 'provider' => 'bitwarden', 'endpoint' => $bwUrl]);
bl_test($status === 409 && $error === 'pwm_too_many' && count($rows('SELECT id FROM stu_ember_browse_pwm')) === 5, 'at most five managers');
[$status, $error] = $logins('POST', ['action' => 'pwm_add', 'provider' => 'bitwarden', 'endpoint' => $bwUrl, 'label' => 'Kaputt'], ['uid' => 6]);
bl_test($status === 400 && $error === 'pwm_endpoint_private', 'another account still cannot reach the listed address');
[$status, $error] = $logins('POST', ['action' => 'pwm_remove', 'id' => $fifthId], ['allowed' => []]);
bl_test($status === 200 && count($rows('SELECT id FROM stu_ember_browse_pwm')) === 4, 'removing works while Playwright is off');
[$status, $error] = $logins('POST', ['action' => 'pwm_remove', 'id' => $bwId], ['uid' => 6]);
bl_test($status === 404 && $error === 'not_found', 'another person cannot remove it');
[$status, $error] = $logins('POST', ['action' => 'pwm_add', 'provider' => 'bitwarden', 'endpoint' => $bwUrl, 'label' => 'Kaputt']);
$logged = (string)file_get_contents($errorLog);
bl_test($status === 500 && $error === 'browse_logins_failed' && str_contains($logged, '"browse_logins_failed"') && str_contains($logged, '"PDOException"')
  && !str_contains($logged, 'refused the row'), "a database error answers and logs no detail: {$status} {$error}");
$setState(['bw_status' => 'locked']);
[$status, $error, $data] = $logins('POST', ['action' => 'pwm_test', 'id' => $bwId]);
bl_test($status === 200 && $data['checked'] === 'locked' && $data['managers'][0]['status'] === 'locked', '"Prüfen" shows a locked vault');
$setState([]);
[$status, $error, $data] = $logins('POST', ['action' => 'pwm_test', 'id' => $bwId]);
bl_test($status === 200 && $data['checked'] === 'ok', 'and the unlocked one');

// --- The sign-in card: the person's managers
$base = ['session_id' => 'chat-0001', 'job_id' => 30, 'seq' => 2];
[$status, $error, $data] = $pwm(['action' => 'list'] + $base);
bl_test($status === 200 && $data['site'] === 'example.org', "the entries of the site of the pause: {$status} {$error}");
bl_test(array_map(static fn($e) => [$e['manager'], $e['ref']], $data['entries']) === [[$bwId, $BW1], [$bwId, $BW4], [$opId, $VAULT . ':' . $OP1]],
  'Bitwarden and 1Password entries of example.org, never the look-alike: ' . json_encode($data['entries']));
bl_test($data['entries'][0] === ['manager' => $bwId, 'manager_name' => 'Mein Tresor', 'ref' => $BW1, 'title' => 'Konto bei Example', 'account' => 'ma•••@example.org'],
  'an entry shows title and the start of the name only');
bl_test(array_map(static fn($p) => [$p['manager'], $p['error']], $data['problems']) === [[$wrongId, 'pwm_auth'], [$closedId, 'pwm_unreachable']],
  'managers that did not answer are named: ' . json_encode($data['problems']));
[$status, $error] = $logins('POST', ['action' => 'pwm_remove', 'id' => $wrongId]);
[$status, $error] = $logins('POST', ['action' => 'pwm_remove', 'id' => $closedId]);
[$status, $error, $data] = $pwm(['action' => 'list', 'session_id' => 'chat-0001', 'job_id' => 32, 'seq' => 4]);
bl_test($status === 200 && $data['site'] === 'evil.example' && array_column($data['entries'], 'ref') === [$BW2],
  'on the look-alike site only its own entry shows');
$setState(['bw_status' => 'locked']);
[$status, $error, $data] = $pwm(['action' => 'list'] + $base);
bl_test($status === 200 && array_column($data['entries'], 'manager') === [$opId] && $data['problems'] === [['manager' => $bwId,
  'manager_name' => 'Mein Tresor', 'error' => 'pwm_locked']], 'a locked vault is named, the other manager still lists');
$setState([]);

$fillBase = ['action' => 'fill', 'manager' => $bwId, 'ref' => $BW1] + $base;
$before = count($rows('SELECT id FROM stu_ember_browse_inputs'));
foreach ([
  'no CSRF' => [$fillBase, ['csrf' => false], 403, 'csrf_failed'],
  'unknown action' => [['action' => 'reveal'] + $fillBase, [], 400, 'invalid_action'],
  'no pause number' => [['seq' => 0] + $fillBase, [], 400, 'invalid_job_scope'],
  'no migration 062' => [$fillBase, ['db' => $emptyDb], 503, 'browse_handoff_migration_required'],
  'Playwright off' => [$fillBase, ['allowed' => [6]], 403, 'browse_not_allowed'],
  'another chat' => [['session_id' => 'chat-0009'] + $fillBase, [], 404, 'session_not_found'],
  'another person\'s job' => [['job_id' => 34] + $fillBase, [], 404, 'browse_job_not_found'],
  'an earlier pause' => [['seq' => 1] + $fillBase, [], 409, 'browse_not_waiting'],
  'filling a verification' => [['job_id' => 31, 'seq' => 3] + $fillBase, [], 409, 'browse_not_waiting'],
  'filling a takeover' => [['job_id' => 36, 'seq' => 6] + $fillBase, [], 409, 'browse_not_waiting'],
  'a code on the login card' => [['action' => 'code'] + $fillBase, [], 409, 'browse_not_waiting'],
  'a pause without a site' => [['job_id' => 35, 'seq' => 5] + $fillBase, [], 409, 'pwm_no_site'],
  'no manager' => [['manager' => 0] + $fillBase, [], 400, 'invalid_input'],
  'no entry' => [['ref' => ''] + $fillBase, [], 400, 'invalid_input'],
  'a long reference' => [['ref' => str_repeat('a', 121)] + $fillBase, [], 400, 'invalid_input'],
  'another person\'s manager' => [['session_id' => 'chat-0003', 'job_id' => 34] + $fillBase, ['uid' => 6], 404, 'pwm_not_found'],
  'a guest keeps nothing' => [['session_id' => 'chat-0007', 'job_id' => 33, 'remember' => true] + $fillBase, ['uid' => 7], 403, 'browse_remember_not_allowed'],
  'the look-alike entry on the real site' => [['ref' => $BW2] + $fillBase, [], 409, 'pwm_entry_wrong_site'],
  'the real entry on the look-alike site' => [['job_id' => 32, 'seq' => 4] + $fillBase, [], 409, 'pwm_entry_wrong_site'],
  'a note' => [['ref' => $BW3] + $fillBase, [], 404, 'pwm_entry_not_found'],
  'a bent reference' => [['ref' => '../../status'] + $fillBase, [], 404, 'pwm_entry_not_found'],
  'another manager\'s entry' => [['manager' => $opId] + $fillBase, [], 404, 'pwm_entry_not_found'],
  'an entry of another site' => [['manager' => $opId, 'ref' => $VAULT . ':' . $OP3] + $fillBase, [], 409, 'pwm_entry_wrong_site'],
  'no code for this entry' => [['action' => 'code', 'job_id' => 31, 'seq' => 3, 'ref' => $BW4] + $fillBase, [], 409, 'pwm_no_code'],
] as $name => [$body, $over, $wantStatus, $wantError]) {
  [$status, $error] = $pwm($body, $over);
  bl_test($status === $wantStatus && $error === $wantError, "card, {$name}: {$status} {$error} instead of {$wantStatus} {$wantError}");
  bl_test(count($rows('SELECT id FROM stu_ember_browse_inputs')) === $before, "card, {$name}: nothing is handed on");
}

$inputs = static function (int $jobId) use ($rows): array {
  return $rows('SELECT user_id, wait_seq, kind, payload FROM stu_ember_browse_inputs WHERE job_id=? ORDER BY id', [$jobId]);
};
[$status, $error, $data] = $pwm($fillBase);
$stored = $inputs(30);
bl_test($status === 202 && $data === ['ok' => true] && count($stored) === 1 && $stored[0]['kind'] === 'login' && (int)$stored[0]['user_id'] === 5,
  "an approved entry goes to the browser as a login: {$status} {$error}");
bl_test(str_starts_with($stored[0]['payload'], 'h1:') && !str_contains($stored[0]['payload'], 'Geheim'), 'sealed only');
bl_test(bl_open($stored[0]['payload'], $workerSecret, $workerPublic, 30, 2) === '{"fields":{"1":"max.mustermann@example.org","2":"BW-Geheim-57"}}',
  'the worker of this pause opens name and password in the fields of the card');
[$status] = $pwm(['ref' => $BW4, 'remember' => true] + $fillBase);
$stored = $inputs(30);
bl_test($status === 202 && bl_open($stored[1]['payload'], $workerSecret, $workerPublic, 30, 2) === '{"fields":{"2":"Nur-Passwort-57"},"remember":true}',
  'an entry without a name fills the password, "Angemeldet bleiben" travels along');
[$status] = $pwm(['manager' => $opId, 'ref' => $VAULT . ':' . $OP1] + $fillBase);
$stored = $inputs(30);
bl_test($status === 202 && bl_open($stored[2]['payload'], $workerSecret, $workerPublic, 30, 2) === '{"fields":{"1":"eva@example.org","2":"OP-Geheim-57"}}',
  'a 1Password entry, read with the sealed token');
$codeBase = ['action' => 'code', 'session_id' => 'chat-0001', 'job_id' => 31, 'seq' => 3];
[$status] = $pwm(['manager' => $bwId, 'ref' => $BW1] + $codeBase);
[$status2] = $pwm(['manager' => $opId, 'ref' => $VAULT . ':' . $OP1] + $codeBase);
$stored = $inputs(31);
bl_test($status === 202 && $status2 === 202 && array_column($stored, 'kind') === ['text', 'text']
  && bl_open($stored[0]['payload'], $workerSecret, $workerPublic, 31, 3) === '{"text":"123456"}'
  && bl_open($stored[1]['payload'], $workerSecret, $workerPublic, 31, 3) === '{"text":"654321"}', 'one-time codes are typed as sealed text');
[$status] = $pwm(['manager' => $bwId, 'ref' => $BW1, 'action' => 'code', 'session_id' => 'chat-0001', 'job_id' => 36, 'seq' => 6]);
bl_test($status === 202 && count($inputs(36)) === 1, 'a code during a takeover');
[$status, $error] = $pwm(['manager' => $bwId, 'ref' => $BW1, 'session_id' => 'chat-0001', 'job_id' => 30, 'seq' => 2, 'action' => 'fill'],
  ['allowed' => [5]]);
bl_test($status === 202, 'the account\'s own Playwright permission counts');
$setState(['redirect' => true]);
[$status, $error] = $pwm($fillBase);
bl_test($status === 502 && $error === 'pwm_bad_answer', "a manager that redirects is refused: {$status} {$error}");
$setState([]);
$marked = $rows('SELECT last_status FROM stu_ember_browse_pwm WHERE id=?', [$bwId])[0]['last_status'];
bl_test($marked === 'pwm_bad_answer', 'and its status says so');

// Nothing secret in any answer, log or plain row.
$logged = (string)file_get_contents($errorLog);
foreach (['BW-Geheim-57', 'OP-Geheim-57', 'Nur-Passwort-57', 'Phish-57', 'Notiz-Geheim-57', 'op-token-57', 'wrong-token',
    'max.mustermann', '123456', '654321', 'JBSWY3DPEHPK3PXP'] as $secret) {
  bl_test(!str_contains($answers, $secret), "no answer holds {$secret}");
  bl_test(!str_contains($logged, $secret), "no log line holds {$secret}");
}
foreach ($rows('SELECT payload FROM stu_ember_browse_inputs') as $row) {
  foreach (['Geheim', 'Passwort', '123456', '654321', 'mustermann'] as $secret) {
    bl_test(!str_contains((string)$row['payload'], $secret), 'no input row holds a value in plain text');
  }
}
foreach ($rows('SELECT endpoint, secret, label FROM stu_ember_browse_pwm') as $row) {
  bl_test(!str_contains(implode('|', $row), 'op-token'), 'no connection row holds its token in plain text');
}

// ------------------------------------------------------------------ wiring
foreach (['config/nginx.conf.template', 'config/runtime/nginx.conf.template'] as $conf) {
  $text = (string)file_get_contents(BL_ROOT . '/' . $conf);
  bl_test(preg_match('~[(|]browse_logins[|)]~', $text) === 1 && preg_match('~[(|]console_browse_pwm[|)]~', $text) === 1,
    "{$conf} lets both endpoints through");
}
foreach (['browse_logins', 'console_browse_pwm'] as $name) {
  $source = (string)file_get_contents(BL_ROOT . '/api/' . $name . '.php');
  bl_test(substr_count($source, 'stu__log_error(') === 1 && preg_match("~stu__log_error\(\['type'=>'[a-z_]+', 'class'=>get_class\(\\\$e\)\]\)~", $source) === 1
    && !preg_match('~stu__log_error\([^;]*(\$body|getMessage|token|password)~', $source), "{$name}.php logs only the class of an error");
}
$pwmSource = (string)file_get_contents(BL_ROOT . '/api/browse_pwm.php');
bl_test(!preg_match('~error_log\(|stu__log_error\(|var_dump\(|print_r\(~', $pwmSource), 'the manager module logs nothing');
bl_test(str_contains($pwmSource, 'CURLOPT_FOLLOWLOCATION => false') && str_contains($pwmSource, "CURLOPT_PROXY => ''")
  && str_contains($pwmSource, 'CURLOPT_RESOLVE') && str_contains($pwmSource, 'CURLOPT_SSL_VERIFYPEER => true'),
  'requests: no redirect, no proxy, the checked address pinned, certificates verified');
$migration = (string)file_get_contents(BL_ROOT . '/database/migrations/062_browse_sessions.sql');
foreach (['CREATE TABLE IF NOT EXISTS stu_ember_browse_sessions', 'CREATE TABLE IF NOT EXISTS stu_ember_browse_pwm',
    'UNIQUE KEY uq_browse_session_account (user_id, site, account_key)', 'state MEDIUMTEXT NOT NULL', "VALUES ('062_browse_sessions')"] as $needle) {
  bl_test(str_contains($migration, $needle), 'migration 062: ' . $needle);
}
$settings = (string)file_get_contents(BL_ROOT . '/settings.html');
bl_test(str_contains($settings, 'id="view-passwoerter"') && str_contains($settings, 'id="blSessionList"') && str_contains($settings, 'id="blManagerForm"')
  && preg_match('~<script src="\./js/coreui-browser-logins\.js(\?v=[0-9A-Za-z._-]+)?"></script>~', $settings) === 1,
  'Settings > Passwörter has the lists, the form and its script');
$config = (string)file_get_contents(BL_ROOT . '/api/config.php');
bl_test(str_contains($config, "coreui_define('STU_EMBER_PWM_PRIVATE_HOSTS', coreui_env('COREUI_PWM_PRIVATE_HOSTS', ''));"),
  'private manager addresses are empty unless the operator lists them');
foreach (['scripts/preflight.sh', 'scripts/preflight-native.sh'] as $preflight) {
  $text = (string)file_get_contents(BL_ROOT . '/' . $preflight);
  bl_test(str_contains($text, "  scripts/browse-logins-selftest.php\n") && substr_count($text, 'scripts/browse-logins-selftest.php') >= 2,
    $preflight . ' lists and runs this test');
}

echo "CoreAI browse logins: manager addresses (HTTPS, private only when listed for the account, DNS pointing inside refused), "
  . "card fields, entry sites, registry; stand-in Bitwarden and 1Password Connect: own entries of the site only, look-alikes never, "
  . "locked, wrong token, redirect, huge answer; settings: own sign-ins only, choose, revoke, guests, Playwright off, managers added, "
  . "checked, removed, token sealed; card: values and codes sealed for the pause, never answered or logged OK\n";
