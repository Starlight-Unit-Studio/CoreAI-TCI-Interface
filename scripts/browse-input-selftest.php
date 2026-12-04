<?php
declare(strict_types=1);
/*
 * CoreAI 0.8.56: the inputs of the person for Mara's paused browser (login card, "Aktion
 * erforderlich", takeover).
 *
 * Part 1 checks the pure rules of api/browse_handoff.php: what an input may be, which pause takes
 * which input, what the live view may show of a pause, and the sealing for the worker's key (a
 * full round trip in PHP; scripts/browse-handoff-selftest.py opens PHP's values in Python).
 * Part 2 runs the real api/console_browse_input.php in a separate PHP process per request against
 * a SQLite test database: method, CSRF, chat, Playwright permission of exactly this account, the
 * job of another account or chat, a finished or unpaused job, a wrong or expired pause, an input
 * the pause does not take, the backlog limit and a database error. Values are stored sealed only,
 * never answered and never logged.
 * 0.8.57: "Angemeldet bleiben" travels sealed with the login and plainly with the end of a takeover,
 * never for a guest or without migration 062; the person's own CoreAI password goes to another site
 * only after a confirmation; the card says whether it may offer both.
 */
if (PHP_SAPI !== 'cli') exit(1);
const BI_ROOT = __DIR__ . '/..';
require_once BI_ROOT . '/api/browse_handoff.php';
require_once BI_ROOT . '/api/browse_sessions.php';
date_default_timezone_set('UTC');

/** SQLite understands the endpoint's NOW() as datetime('now') (UTC, like the test rows). */
final class BrowseInputTestPdo extends PDO {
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
  $GLOBALS['BI_CASE'] = $case;
  $_SERVER['REQUEST_METHOD'] = (string)$case['method'];
  $store = (string)file_get_contents(BI_ROOT . '/api/console_session_store.php');
  if (preg_match('~function coreui_console_session_normalize_id\(.*?\n}\n~s', $store, $m) !== 1) exit(3);
  eval($m[0]);
  function stu_json($data, int $status = 200): void {
    echo json_encode(['status' => $status, 'data' => $data], JSON_UNESCAPED_UNICODE);
    exit;
  }
  function stu_pdo(): PDO { return new BrowseInputTestPdo('sqlite:' . $GLOBALS['BI_CASE']['db']); }
  function stu_require_user_id(): int {
    $uid = (int)$GLOBALS['BI_CASE']['uid'];
    if ($uid <= 0) stu_json(['ok' => false, 'error' => 'auth_required'], 401);
    return $uid;
  }
  function stu_enforce_maintenance(PDO $pdo, int $uid): void {}
  function stu_require_csrf(): void {
    if (empty($GLOBALS['BI_CASE']['csrf'])) stu_json(['ok' => false, 'error' => 'csrf_failed'], 403);
    $GLOBALS['BI_CSRF_DONE'] = true;
  }
  function stu_read_json_body(): array {
    if (empty($GLOBALS['BI_CSRF_DONE'])) stu_json(['ok' => false, 'error' => 'body_before_csrf'], 599);
    return $GLOBALS['BI_CASE']['body'];
  }
  function coreui_console_session_require(PDO $pdo, int $uid, string $sessionId, bool $forWrite = false): array {
    if (!in_array($uid . ':' . $sessionId, ['5:chat-0001', '5:chat-0002', '6:chat-0003', '7:chat-0007'], true)) {
      throw new RuntimeException('session_not_found');
    }
    return ['id' => $sessionId];
  }
  // The permission must be the one of the requesting account: the runtime of that account is
  // applied first, and Playwright counts only for the account it was applied for.
  function coreui_ai_runtime_apply(PDO $pdo, int $uid): void { $GLOBALS['BI_APPLIED'] = $uid; }
  function ember_browse_enabled(): bool {
    return in_array((int)($GLOBALS['BI_APPLIED'] ?? 0), $GLOBALS['BI_CASE']['allowed'], true);
  }
  function stu__log_error(array $entry): void {
    file_put_contents($GLOBALS['BI_CASE']['log'], json_encode($entry, JSON_UNESCAPED_UNICODE) . "\n", FILE_APPEND);
  }
  require (string)$case['endpoint'];
  echo json_encode(['status' => 0, 'data' => 'no answer']);
  exit;
}

function bi_test(bool $ok, string $message): void {
  if (!$ok) { fwrite(STDERR, "Browse input FAIL: {$message}\n"); exit(1); }
}
function bi_b64url(string $raw): string { return rtrim(strtr(base64_encode($raw), '+/', '-_'), '='); }
/** The worker's half of the sealing (tools/coreai_browse_handoff.py does the same in Python). */
function bi_open(?string $sealed, string $workerSecret, string $workerPublic, int $jobId, int $seq): ?string {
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

// ------------------------------------------------------------------ Part 1: the pure rules
$ev = 'coreui_browse_handoff_event';
foreach ([['kind' => 'takeover'], ['kind' => 'done'], ['kind' => 'skip']] as $body) {
  bi_test($ev($body) === ['kind' => $body['kind'], 'payload' => '{}', 'remember' => false], 'plain control ' . $body['kind']);
}
bi_test($ev(['kind' => 'done', 'remember' => true]) === ['kind' => 'done', 'payload' => '{"remember":true}', 'remember' => true],
  'the end of a takeover may keep the sign-in');
foreach ([1, 'true', 'yes', [true], null] as $notTrue) {
  bi_test($ev(['kind' => 'done', 'remember' => $notTrue]) === ['kind' => 'done', 'payload' => '{}', 'remember' => false],
    'only true keeps a sign-in: ' . json_encode($notTrue));
}
bi_test($ev(['kind' => 'takeover', 'remember' => true])['remember'] === false && $ev(['kind' => 'skip', 'remember' => true])['payload'] === '{}',
  '"Selbst steuern" and "Überspringen" keep nothing');
bi_test($ev(['kind' => 'click', 'x' => 0.25, 'y' => '0.75']) === ['kind' => 'click', 'payload' => '{"x":0.25,"y":0.75}', 'remember' => false], 'a click as a share of the picture');
bi_test($ev(['kind' => 'click', 'x' => 0, 'y' => 1]) !== null, 'the edges of the picture');
foreach ([['x' => -0.01, 'y' => 0.5], ['x' => 0.5, 'y' => 1.01], ['x' => 'NaN', 'y' => 0.5], ['x' => '1e400', 'y' => 0.5],
    ['x' => null, 'y' => 0.5], ['x' => [0.5], 'y' => 0.5], ['x' => true, 'y' => 0.5], ['y' => 0.5]] as $bad) {
  bi_test($ev(['kind' => 'click'] + $bad) === null, 'a click outside the picture: ' . json_encode($bad));
}
bi_test($ev(['kind' => 'scroll', 'dy' => -600]) === ['kind' => 'scroll', 'payload' => '{"dy":-600}', 'remember' => false], 'scrolling up');
bi_test($ev(['kind' => 'scroll', 'dy' => 2400.0]) === ['kind' => 'scroll', 'payload' => '{"dy":2400}', 'remember' => false], 'a whole number as float');
foreach ([0, 2401, -2401, 1.5, '600', null, PHP_INT_MAX] as $bad) {
  bi_test($ev(['kind' => 'scroll', 'dy' => $bad]) === null, 'scrolling refused: ' . var_export($bad, true));
}
foreach (COREUI_BROWSE_KEYS as $key) bi_test($ev(['kind' => 'key', 'key' => $key]) !== null, 'key ' . $key);
foreach (['F12', 'Meta', 'Control', 'a', 'enter', '', 'Enter ', 'ArrowUp+Shift'] as $bad) {
  bi_test($ev(['kind' => 'key', 'key' => $bad]) === null, 'key refused: ' . $bad);
}
bi_test($ev(['kind' => 'text', 'text' => 'Grün 42 €']) === ['kind' => 'text', 'payload' => '{"text":"Grün 42 €"}', 'remember' => false], 'text with umlauts');
bi_test($ev(['kind' => 'text', 'text' => str_repeat('ä', 200)]) !== null, '200 characters of text');
foreach (['', str_repeat('a', 201), "\xff\xfe", 42, null, ['a']] as $bad) {
  bi_test($ev(['kind' => 'text', 'text' => $bad]) === null, 'text refused: ' . var_export(is_string($bad) ? strlen($bad) : $bad, true));
}
$login = $ev(['kind' => 'login', 'fields' => ['1' => 'mara@example.org', '2' => 'Sehr-Geheim-42', '3' => '']]);
bi_test($login === ['kind' => 'login', 'payload' => '{"fields":{"1":"mara@example.org","2":"Sehr-Geheim-42","3":""}}', 'remember' => false,
  'fields' => ['1' => 'mara@example.org', '2' => 'Sehr-Geheim-42', '3' => '']], 'login values by field number');
$keep = $ev(['kind' => 'login', 'fields' => ['1' => 'mara@example.org'], 'remember' => true]);
bi_test($keep['payload'] === '{"fields":{"1":"mara@example.org"},"remember":true}' && $keep['remember'] === true,
  '"Angemeldet bleiben" travels inside the sealed login');
bi_test($ev(['kind' => 'login', 'fields' => ['1' => 'x'], 'remember' => 'true'])['payload'] === '{"fields":{"1":"x"}}', 'only true asks to keep it');
bi_test($ev(['kind' => 'login', 'fields' => ['1' => str_repeat('ö', 512)]]) !== null, 'a 512 character value');
foreach ([[], ['1' => '', '2' => ''], ['0' => 'x'], ['10' => 'x'], ['a' => 'x'], ['1' => 5], ['1' => null], ['1' => ['x']],
    ['1' => str_repeat('a', 513)], ['1' => "\xc3"], array_fill(1, 7, 'x'), 'x'] as $bad) {
  bi_test($ev(['kind' => 'login', 'fields' => $bad]) === null, 'login refused: ' . json_encode(is_array($bad) ? array_keys($bad) : $bad));
}
foreach (['', 'eval', 'LOGIN', 'password', 'fill', 'navigate', 'goto'] as $bad) {
  bi_test($ev(['kind' => $bad, 'text' => 'x', 'fields' => ['1' => 'x']]) === null, 'unknown kind: ' . $bad);
}

$accepts = [
  'login' => ['login', 'takeover', 'skip'],
  'verify' => ['click', 'scroll', 'key', 'text', 'done', 'skip'],
  'takeover' => ['click', 'scroll', 'key', 'text', 'done', 'skip'],
  '' => [], 'LOGIN' => [], 'done' => [],
];
foreach ($accepts as $wait => $ok) {
  foreach (array_merge(COREUI_BROWSE_EVENT_KINDS, ['', 'eval']) as $kind) {
    bi_test(coreui_browse_handoff_accepts($wait, $kind) === in_array($kind, $ok, true), "pause {$wait} and input {$kind}");
  }
}

$pub = 'coreui_browse_handoff_public';
bi_test($pub(null, '{}', 1, 9) === null && $pub('waiting', '{}', 1, 9) === null && $pub('', '{}', 1, 9) === null, 'no pause, no card');
$info = json_encode([
  'host' => 'sozialnetz.example', 'title' => 'Anmelden', 'reason' => 'captcha', 'note' => 'again',
  'fields' => [
    ['n' => '1', 'type' => 'email', 'label' => '  E-Mail  '], ['n' => '2', 'type' => 'password', 'label' => str_repeat('P', 90)],
    ['n' => '0', 'type' => 'text', 'label' => 'zero'], ['n' => 'x', 'label' => 'bad'], 'no field', ['n' => '3', 'type' => 'file', 'label' => '<b>'],
    ['n' => '4'], ['n' => '5'], ['n' => '6'], ['n' => '7'],
  ],
  'value' => 'Sehr-Geheim-42', 'key' => 'worker-key',
]);
$card = $pub('verify', $info, 3, -5);
bi_test(is_array($card) && array_keys($card) === ['seq', 'kind', 'host', 'title', 'reason', 'note', 'fields', 'seconds_left', 'remember', 'managers'],
  'the card has exactly its public parts');
bi_test($card['remember'] === false && $card['managers'] === 0, 'without a word the card offers neither keeping nor managers');
bi_test($pub('login', $info, 3, 9, true, 2)['remember'] === true && $pub('login', $info, 3, 9, true, 2)['managers'] === 2
  && $pub('login', $info, 3, 9, true, 99)['managers'] === 5 && $pub('login', $info, 3, 9, false, -3)['managers'] === 0,
  'keeping and the number of managers, within bounds');
bi_test($card['seq'] === 3 && $card['kind'] === 'verify' && $card['host'] === 'sozialnetz.example' && $card['reason'] === 'captcha'
  && $card['note'] === 'again' && $card['seconds_left'] === 0, 'site, reason, note, no negative time');
bi_test(array_column($card['fields'], 'n') === ['1', '2', '3'] && $card['fields'][0]['label'] === 'E-Mail'
  && mb_strlen($card['fields'][1]['label']) === 80 && $card['fields'][2]['type'] === 'text' && $card['fields'][2]['label'] === '<b>',
  'fields: numbered only, at most six looked at, labels trimmed and cut, unknown types are text: ' . json_encode($card['fields']));
bi_test(!str_contains(json_encode($card), 'Sehr-Geheim') && !str_contains(json_encode($card), 'worker-key'), 'no value and no key on the card');
bi_test($pub('login', 'not json', 1, 30)['reason'] === 'check' && $pub('login', '{"reason":"steal"}', 1, 30)['reason'] === 'check'
  && $pub('takeover', '{"reason":"passkey"}', 2, 30)['reason'] === 'passkey', 'reasons from a fixed list');

bi_test(coreui_browse_handoff_crypto_ready(), 'PHP has sodium and AES-256-GCM (php-sodium, php-openssl)');
$workerSecret = random_bytes(32);
$workerPublic = sodium_crypto_scalarmult_base($workerSecret);
$workerKey = bi_b64url($workerPublic);
$plain = '{"fields":{"1":"mara@example.org","2":"Sehr-Geheim-42"}}';
$sealed = coreui_browse_handoff_seal($plain, $workerKey, 41, 3);
$raw = base64_decode(substr($sealed, 3), true);
bi_test(str_starts_with($sealed, 'h1:') && is_string($raw) && strlen($raw) === 60 + strlen($plain), 'h1: epk, nonce, tag, cipher');
bi_test(!str_contains($sealed, 'Geheim') && !str_contains((string)$raw, 'Geheim'), 'no plain text in the sealed value');
bi_test(bi_open($sealed, $workerSecret, $workerPublic, 41, 3) === $plain, 'the worker key of the pause opens it');
bi_test(bi_open($sealed, $workerSecret, $workerPublic, 41, 4) === null && bi_open($sealed, $workerSecret, $workerPublic, 42, 3) === null,
  'bound to its job and its pause');
$other = random_bytes(32);
bi_test(bi_open($sealed, $other, sodium_crypto_scalarmult_base($other), 41, 3) === null, 'another worker key opens nothing');
$bent = $raw;
$bent[50] = chr(ord($bent[50]) ^ 1);
bi_test(bi_open('h1:' . base64_encode($bent), $workerSecret, $workerPublic, 41, 3) === null, 'a changed tag is refused');
bi_test(coreui_browse_handoff_seal($plain, $workerKey, 41, 3) !== $sealed, 'a fresh one-off key for every value');
foreach (['', 'AAAA', str_repeat('A', 44), 'not+base64/url', bi_b64url(random_bytes(31)), str_repeat('A', 201)] as $badKey) {
  $refused = false;
  try { coreui_browse_handoff_seal('x', $badKey, 1, 1); } catch (RuntimeException $e) { $refused = $e->getMessage() === 'browse_handoff_key'; }
  bi_test($refused, 'a broken worker key is refused: ' . $badKey);
}
$lowOrder = false;
try { coreui_browse_handoff_seal('x', bi_b64url(str_repeat("\0", 32)), 1, 1); } catch (Throwable $e) { $lowOrder = true; }
bi_test($lowOrder, 'a low-order worker key gives no value away');

// ------------------------------------------------------------------ Part 2: the real endpoint
$tmp = sys_get_temp_dir() . '/coreai-browse-input-' . bin2hex(random_bytes(6));
bi_test(@mkdir($tmp, 0700), 'temporary folder');
register_shutdown_function(static function () use ($tmp): void {
  foreach (glob($tmp . '/*') ?: [] as $file) @unlink($file);
  @rmdir($tmp);
});
$endpointSource = (string)file_get_contents(BI_ROOT . '/api/console_browse_input.php');
$head = "<?php\ndeclare(strict_types=1);\n";
$requires = "define('STU_CHAT_LIB', 1);\nrequire __DIR__ . '/chat.php';\nrequire_once __DIR__ . '/browse_handoff.php';\n"
  . "require_once __DIR__ . '/browse_sessions.php';\n";
bi_test(str_starts_with($endpointSource, $head) && substr_count($endpointSource, $requires) === 1,
  'the endpoint loads chat.php, browse_handoff.php and browse_sessions.php as expected');
$endpoint = $tmp . '/endpoint.php';
file_put_contents($endpoint, str_replace($requires, '', $endpointSource));

$db = $tmp . '/test.sqlite';
$emptyDb = $tmp . '/empty.sqlite';
$no062 = $tmp . '/no062.sqlite';
$pdo = new BrowseInputTestPdo('sqlite:' . $db);
bi_test(!coreui_browse_handoff_ready(new BrowseInputTestPdo('sqlite:' . $emptyDb)), 'without migration 061 the handoff is not ready');
$pdo->exec("CREATE TABLE stu_ember_browse_jobs (id INTEGER PRIMARY KEY, status TEXT, channel TEXT, recipient_uid INTEGER,
  session_id TEXT, wait_kind TEXT NULL, wait_info TEXT NULL, wait_key TEXT NULL, wait_until TEXT NULL, wait_seq INTEGER NOT NULL DEFAULT 0)");
$pdo->exec("CREATE TABLE stu_ember_browse_inputs (id INTEGER PRIMARY KEY AUTOINCREMENT, job_id INTEGER NOT NULL, user_id INTEGER NOT NULL,
  wait_seq INTEGER NOT NULL, kind TEXT NOT NULL, payload TEXT NOT NULL, created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)");
$pdo->exec("CREATE TRIGGER bi_broken BEFORE INSERT ON stu_ember_browse_inputs WHEN NEW.job_id = 19
  BEGIN SELECT RAISE(ABORT, 'database refused the row'); END");
bi_test(coreui_browse_handoff_ready($pdo), 'with migration 061 the handoff is ready');
$ownPassword = 'Mein-CoreAI-Passwort-57';
$soon = gmdate('Y-m-d H:i:s', time() + 300);
$gone = gmdate('Y-m-d H:i:s', time() - 5);
$job = $pdo->prepare('INSERT INTO stu_ember_browse_jobs (id, status, channel, recipient_uid, session_id, wait_kind, wait_info, wait_key, wait_until, wait_seq)
  VALUES (?,?,?,?,?,?,?,?,?,?)');
$cardInfo = json_encode(['host' => 'sozialnetz.example', 'fields' => [['n' => '1', 'type' => 'email'], ['n' => '2', 'type' => 'password']]]);
foreach ([
  [10, 'running', 'console', 5, 'chat-0001', 'login', $cardInfo, $workerKey, $soon, 2],   // the login card
  [11, 'running', 'console', 6, 'chat-0003', 'login', $cardInfo, $workerKey, $soon, 2],   // another account
  [12, 'running', 'console', 5, 'chat-0002', 'login', $cardInfo, $workerKey, $soon, 2],   // another chat
  [13, 'running', 'console', 5, 'chat-0001', 'verify', '{}', $workerKey, $gone, 1],       // expired
  [14, 'running', 'console', 5, 'chat-0001', 'verify', '{}', $workerKey, $soon, 4],       // "Aktion erforderlich"
  [15, 'done', 'console', 5, 'chat-0001', 'login', $cardInfo, $workerKey, $soon, 2],      // finished
  [16, 'running', 'alliance', 5, 'chat-0001', 'login', $cardInfo, $workerKey, $soon, 2],  // not the console
  [17, 'running', 'console', 5, 'chat-0001', null, null, null, null, 1],                   // Mara browses alone
  [18, 'running', 'console', 5, 'chat-0001', 'takeover', '{}', '', $soon, 3],              // no key
  [19, 'running', 'console', 5, 'chat-0001', 'takeover', '{}', $workerKey, $soon, 5],     // database error
  [20, 'running', 'console', 5, 'chat-0001', 'takeover', '{}', $workerKey, $soon, 6],     // backlog
  [21, 'running', 'console', 5, 'chat-0001', 'takeover', '{}', 'AAAA', $soon, 7],         // broken key
  [22, 'running', 'console', 5, 'chat-0001', 'takeover', '{}', bi_b64url(str_repeat("\0", 32)), $soon, 8], // low-order key
  [23, 'running', 'console', 7, 'chat-0007', 'login', $cardInfo, $workerKey, $soon, 2],   // a guest's login card
  [24, 'running', 'console', 5, 'chat-0001', 'takeover', '{}', $workerKey, $soon, 9],     // a takeover to keep
  [25, 'running', 'console', 5, 'chat-0001', 'login', $cardInfo, $workerKey, $soon, 3],   // login card, own password
] as $row) $job->execute($row);
// The same jobs without migration 062 (no table for saved sign-ins yet).
$pdo = null;
copy($db, $no062);
$pdo = new BrowseInputTestPdo('sqlite:' . $db);
$pdo->exec("CREATE TABLE stu_users (id INTEGER PRIMARY KEY, is_guest INTEGER NOT NULL DEFAULT 0, password_hash TEXT NOT NULL DEFAULT '')");
$pdo->prepare('INSERT INTO stu_users (id, is_guest, password_hash) VALUES (5, 0, ?), (6, 0, ?), (7, 1, ?)')
  ->execute([password_hash($ownPassword, PASSWORD_DEFAULT), '', password_hash($ownPassword, PASSWORD_DEFAULT)]);
$pdo->exec("CREATE TABLE stu_ember_browse_sessions (id INTEGER PRIMARY KEY, user_id INTEGER, site TEXT, account_key TEXT, account_label TEXT,
  active INTEGER, domains TEXT, state TEXT, state_bytes INTEGER, cookie_count INTEGER, expires_at TEXT, created_at TEXT, updated_at TEXT, last_used_at TEXT)");
$pdo->exec("CREATE TABLE stu_ember_browse_pwm (id INTEGER PRIMARY KEY, user_id INTEGER, provider TEXT, label TEXT, endpoint TEXT, secret TEXT,
  last_status TEXT, created_at TEXT, last_used_at TEXT)");
bi_test(coreui_browse_sessions_ready($pdo) && !coreui_browse_sessions_ready(new BrowseInputTestPdo('sqlite:' . $no062)), 'migration 062 is recognised');
bi_test(!coreui_browse_account_is_guest($pdo, 5) && coreui_browse_account_is_guest($pdo, 7) && coreui_browse_account_is_guest($pdo, 99)
  && coreui_browse_account_is_guest($pdo, 0), 'a guest, and an unknown account counts as one');
$log = $tmp . '/error.log';
touch($log);
$secrets = ['mara@example.org', 'Sehr-Geheim-42', 'Code-4711-Geheim', 'Mein-CoreAI-Passwort-57'];
$answers = '';

$request = static function (array $body, array $over = []) use ($tmp, $db, $log, $endpoint, &$answers): array {
  $case = $over + ['method' => 'POST', 'csrf' => true, 'uid' => 5, 'allowed' => [5, 6], 'db' => $db, 'log' => $log,
    'endpoint' => $endpoint, 'body' => $body];
  $file = $tmp . '/case.json';
  file_put_contents($file, json_encode($case, JSON_UNESCAPED_UNICODE));
  $out = [];
  exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' --child ' . escapeshellarg($file) . ' 2>&1', $out, $rc);
  @unlink($file);
  $text = implode("\n", $out);
  $answers .= $text . "\n";
  $answer = json_decode($text, true);
  bi_test($rc === 0 && is_array($answer), 'the endpoint answers JSON: ' . mb_substr($text, 0, 300));
  return [(int)$answer['status'], is_array($answer['data']) ? (string)($answer['data']['error'] ?? ($answer['data']['ok'] ? 'ok' : '')) : ''];
};
$rows = static function (int $jobId) use ($pdo): array {
  $st = $pdo->prepare('SELECT user_id, wait_seq, kind, payload FROM stu_ember_browse_inputs WHERE job_id=? ORDER BY id');
  $st->execute([$jobId]);
  return $st->fetchAll(PDO::FETCH_ASSOC);
};
$total = static function () use ($pdo): int { return (int)$pdo->query('SELECT COUNT(*) FROM stu_ember_browse_inputs')->fetchColumn(); };
$loginBody = ['session_id' => 'chat-0001', 'job_id' => 10, 'seq' => 2, 'kind' => 'login',
  'fields' => ['1' => 'mara@example.org', '2' => 'Sehr-Geheim-42']];

foreach ([
  'GET' => [$loginBody, ['method' => 'GET'], 405, 'method_not_allowed'],
  'no CSRF' => [$loginBody, ['csrf' => false], 403, 'csrf_failed'],
  'no chat' => [['session_id' => 'x'] + $loginBody, [], 400, 'invalid_job_scope'],
  'no job' => [['job_id' => 0] + $loginBody, [], 400, 'invalid_job_scope'],
  'no pause number' => [['seq' => 0] + $loginBody, [], 400, 'invalid_job_scope'],
  'no migration' => [$loginBody, ['db' => $emptyDb], 503, 'browse_handoff_migration_required'],
  'another chat of nobody' => [['session_id' => 'chat-0009'] + $loginBody, [], 404, 'session_not_found'],
  'Playwright off for the account' => [$loginBody, ['allowed' => [6]], 403, 'browse_not_allowed'],
  'Playwright off, foreign job' => [['job_id' => 11] + $loginBody, ['allowed' => []], 403, 'browse_not_allowed'],
  'the job of another account' => [['job_id' => 11] + $loginBody, [], 404, 'browse_job_not_found'],
  'the job of another chat' => [['session_id' => 'chat-0002', 'job_id' => 10] + $loginBody, [], 404, 'browse_job_not_found'],
  'the account takes its job from another account' => [['session_id' => 'chat-0003', 'job_id' => 11] + $loginBody, [], 404, 'session_not_found'],
  'a finished job' => [['job_id' => 15] + $loginBody, [], 404, 'browse_job_not_found'],
  'not a console job' => [['job_id' => 16] + $loginBody, [], 404, 'browse_job_not_found'],
  'unknown input' => [['kind' => 'navigate', 'url' => 'https://evil.example'] + $loginBody, [], 400, 'invalid_input'],
  'empty login' => [['fields' => ['1' => '', '2' => '']] + $loginBody, [], 400, 'invalid_input'],
  'an earlier pause' => [['seq' => 1] + $loginBody, [], 409, 'browse_not_waiting'],
  'a later pause' => [['seq' => 3] + $loginBody, [], 409, 'browse_not_waiting'],
  'an expired pause' => [['session_id' => 'chat-0001', 'job_id' => 13, 'seq' => 1, 'kind' => 'click', 'x' => 0.5, 'y' => 0.5], [], 409, 'browse_not_waiting'],
  'a click on the login card' => [['kind' => 'click', 'x' => 0.5, 'y' => 0.5] + $loginBody, [], 409, 'browse_not_waiting'],
  'login values during a verification' => [['job_id' => 14, 'seq' => 4] + $loginBody, [], 409, 'browse_not_waiting'],
  'Mara browses alone' => [['session_id' => 'chat-0001', 'job_id' => 17, 'seq' => 1, 'kind' => 'skip'], [], 409, 'browse_not_waiting'],
  'a pause without key' => [['session_id' => 'chat-0001', 'job_id' => 18, 'seq' => 3, 'kind' => 'text', 'text' => 'Code-4711-Geheim'], [], 409, 'browse_not_waiting'],
  'a guest keeps no sign-in' => [['session_id' => 'chat-0007', 'job_id' => 23, 'remember' => true] + $loginBody, ['uid' => 7, 'allowed' => [7]], 403, 'browse_remember_not_allowed'],
  'no keeping without migration 062' => [['remember' => true, 'job_id' => 25, 'seq' => 3] + $loginBody, ['db' => $no062], 403, 'browse_remember_not_allowed'],
  'a takeover kept without migration 062' => [['session_id' => 'chat-0001', 'job_id' => 24, 'seq' => 9, 'kind' => 'done', 'remember' => true], ['db' => $no062], 403, 'browse_remember_not_allowed'],
  'the own CoreAI password' => [['job_id' => 25, 'seq' => 3, 'fields' => ['1' => 'mara@example.org', '2' => 'Mein-CoreAI-Passwort-57']] + $loginBody, [], 409, 'browse_login_own_password'],
  'the own CoreAI password, confirmed with "yes"' => [['job_id' => 25, 'seq' => 3, 'own_password_ok' => 'yes', 'fields' => ['1' => 'mara@example.org', '2' => 'Mein-CoreAI-Passwort-57']] + $loginBody, [], 409, 'browse_login_own_password'],
] as $name => [$body, $over, $status, $error]) {
  [$gotStatus, $gotError] = $request($body, $over);
  bi_test($gotStatus === $status && $gotError === $error, "{$name}: {$gotStatus} {$gotError} instead of {$status} {$error}");
  bi_test($total() === 0, "{$name}: nothing may be stored");
}

[$status, $error] = $request($loginBody);
bi_test($status === 202 && $error === 'ok', "the login card hands over: {$status} {$error}");
$stored = $rows(10);
bi_test(count($stored) === 1 && (int)$stored[0]['user_id'] === 5 && (int)$stored[0]['wait_seq'] === 2 && $stored[0]['kind'] === 'login',
  'one login input for this pause and this account');
bi_test(str_starts_with($stored[0]['payload'], 'h1:') && !str_contains($stored[0]['payload'], 'Geheim') && !str_contains($stored[0]['payload'], 'mara@'),
  'login values are stored sealed only');
bi_test(bi_open($stored[0]['payload'], $workerSecret, $workerPublic, 10, 2) === '{"fields":{"1":"mara@example.org","2":"Sehr-Geheim-42"}}',
  'the worker of this pause opens exactly what the person typed');
bi_test(bi_open($stored[0]['payload'], $workerSecret, $workerPublic, 10, 3) === null, 'the next pause cannot open it');
[$status] = $request(['kind' => 'takeover'] + $loginBody);
$stored = $rows(10);
bi_test($status === 202 && count($stored) === 2 && $stored[1]['kind'] === 'takeover' && $stored[1]['payload'] === '{}', '"Selbst steuern" from the login card');

// 0.8.57: "Angemeldet bleiben", the end of a takeover kept, the own CoreAI password confirmed.
[$status] = $request(['job_id' => 25, 'seq' => 3, 'remember' => true] + $loginBody);
$stored = $rows(25);
bi_test($status === 202 && count($stored) === 1 && !str_contains($stored[0]['payload'], 'remember')
  && bi_open($stored[0]['payload'], $workerSecret, $workerPublic, 25, 3) === '{"fields":{"1":"mara@example.org","2":"Sehr-Geheim-42"},"remember":true}',
  '"Angemeldet bleiben" is sealed with the login values');
[$status] = $request(['session_id' => 'chat-0001', 'job_id' => 24, 'seq' => 9, 'kind' => 'done', 'remember' => true]);
$stored = $rows(24);
bi_test($status === 202 && count($stored) === 1 && $stored[0]['kind'] === 'done' && $stored[0]['payload'] === '{"remember":true}',
  'the end of a takeover asks plainly to keep the sign-in');
[$status] = $request(['job_id' => 25, 'seq' => 3, 'fields' => ['1' => 'Mein-CoreAI-Passwort-57', '2' => 'Sehr-Geheim-42']] + $loginBody);
bi_test($status === 202, 'the own password in a field that is no password field is no reason to ask');
[$status] = $request(['job_id' => 25, 'seq' => 3, 'own_password_ok' => true, 'fields' => ['1' => 'mara@example.org', '2' => 'Mein-CoreAI-Passwort-57']] + $loginBody);
$stored = $rows(25);
bi_test($status === 202 && count($stored) === 3
  && bi_open($stored[2]['payload'], $workerSecret, $workerPublic, 25, 3) === '{"fields":{"1":"mara@example.org","2":"Mein-CoreAI-Passwort-57"}}',
  'after the confirmation the own password goes to the site, sealed');
[$status] = $request(['session_id' => 'chat-0007', 'job_id' => 23, 'fields' => ['1' => 'g@example.org', '2' => 'Sehr-Geheim-42']] + $loginBody,
  ['uid' => 7, 'allowed' => [7]]);
bi_test($status === 202, 'a guest signs in for Mara without keeping it');

$verify = ['session_id' => 'chat-0001', 'job_id' => 14, 'seq' => 4];
foreach ([
  [['kind' => 'click', 'x' => 0.25, 'y' => 0.75], 'click', '{"x":0.25,"y":0.75}'],
  [['kind' => 'scroll', 'dy' => 600], 'scroll', '{"dy":600}'],
  [['kind' => 'key', 'key' => 'Enter'], 'key', '{"key":"Enter"}'],
  [['kind' => 'done'], 'done', '{}'],
] as [$body, $kind, $payload]) {
  [$status] = $request($body + $verify);
  $last = $rows(14);
  $last = end($last);
  bi_test($status === 202 && $last['kind'] === $kind && $last['payload'] === $payload, "{$kind} during a verification is stored plainly");
}
[$status] = $request(['kind' => 'text', 'text' => 'Code-4711-Geheim'] + $verify);
$last = $rows(14);
$last = end($last);
bi_test($status === 202 && $last['kind'] === 'text' && str_starts_with($last['payload'], 'h1:') && !str_contains($last['payload'], '4711'),
  'typed text is sealed');
bi_test(bi_open($last['payload'], $workerSecret, $workerPublic, 14, 4) === '{"text":"Code-4711-Geheim"}', 'the worker opens the text');

$before = $total();
[$status, $error] = $request(['session_id' => 'chat-0001', 'job_id' => 19, 'seq' => 5, 'kind' => 'text', 'text' => 'Code-4711-Geheim']);
bi_test($status === 500 && $error === 'browse_input_failed' && $total() === $before, "a database error answers without detail: {$status} {$error}");
$logged = (string)file_get_contents($log);
bi_test(str_contains($logged, '"browse_input_failed"') && str_contains($logged, '"PDOException"'), 'the error is logged by its class: ' . $logged);
bi_test(!str_contains($logged, 'database refused') && !str_contains($logged, 'h1:') && !str_contains($logged, 'text'), 'the log has no message, no payload');

[$status, $error] = $request(['session_id' => 'chat-0001', 'job_id' => 21, 'seq' => 7, 'kind' => 'text', 'text' => 'Code-4711-Geheim']);
bi_test($status === 503 && $error === 'browse_handoff_unavailable' && $rows(21) === [], "a broken worker key stores nothing: {$status} {$error}");
bi_test((string)file_get_contents($log) === $logged, 'a refusal of the module is not an error to log');
[$status, $error] = $request(['session_id' => 'chat-0001', 'job_id' => 22, 'seq' => 8, 'kind' => 'text', 'text' => 'Code-4711-Geheim']);
$logged = (string)file_get_contents($log);
bi_test($status === 500 && $error === 'browse_input_failed' && $rows(22) === [] && str_contains($logged, '"SodiumException"'),
  "a low-order worker key stores nothing and is logged by its class: {$status} {$error}");

$fill = $pdo->prepare("INSERT INTO stu_ember_browse_inputs (job_id, user_id, wait_seq, kind, payload) VALUES (20, 5, 6, 'scroll', '{\"dy\":1}')");
for ($i = 0; $i < COREUI_BROWSE_MAX_BACKLOG; $i++) $fill->execute();
[$status, $error] = $request(['session_id' => 'chat-0001', 'job_id' => 20, 'seq' => 6, 'kind' => 'key', 'key' => 'Enter']);
bi_test($status === 429 && $error === 'browse_input_backlog' && count($rows(20)) === COREUI_BROWSE_MAX_BACKLOG, "a full backlog refuses more: {$status} {$error}");

foreach ($secrets as $secret) {
  bi_test(!str_contains($answers, $secret), 'no answer repeats a value');
  bi_test(!str_contains($logged, $secret), 'no log line has a value');
}
foreach ($pdo->query("SELECT payload FROM stu_ember_browse_inputs")->fetchAll(PDO::FETCH_COLUMN) as $payload) {
  foreach ($secrets as $secret) bi_test(!str_contains((string)$payload, $secret), 'no stored row has a value in plain text');
}

// ------------------------------------------------------------------ wiring
$stream = (string)file_get_contents(BI_ROOT . '/api/console_browse_stream.php');
bi_test(str_contains($stream, "bsse_send('wait'") && str_contains($stream, 'coreui_browse_handoff_public(') && !str_contains($stream, 'wait_key'),
  'the stream sends the public card of a pause and never the key');
bi_test(str_contains($stream, "(int)(\$row['wait_left'] ?? 0), \$canRemember, \$managerCount)")
  && str_contains($stream, "coreui_browse_sessions_ready(\$pdo) && !coreui_browse_account_is_guest(\$pdo, (int)\$uid)"),
  'the stream offers keeping only to a person who is no guest, with the number of their managers');
$handoff = (string)file_get_contents(BI_ROOT . '/api/browse_handoff.php');
bi_test(!preg_match('~error_log\(|stu__log_error\(|var_dump\(|print_r\(~', $handoff), 'the handoff module logs nothing');
bi_test(preg_match("~stu__log_error\(\['type'=>'browse_input_failed', 'class'=>get_class\(\\\$e\)\]\)~", $endpointSource) === 1
  && substr_count($endpointSource, 'stu__log_error(') === 1
  && !preg_match('~stu__log_error\([^;]*(\$body|getMessage|payload|fields)~', $endpointSource), 'the endpoint logs only the class of an error');
$migration = (string)file_get_contents(BI_ROOT . '/database/migrations/061_browse_handoff.sql');
foreach (['ADD COLUMN IF NOT EXISTS wait_kind VARCHAR(16) NULL', 'ADD COLUMN IF NOT EXISTS wait_key VARCHAR(64) NULL',
    'ADD COLUMN IF NOT EXISTS wait_until DATETIME NULL', 'ADD COLUMN IF NOT EXISTS wait_seq INT NOT NULL DEFAULT 0',
    'CREATE TABLE IF NOT EXISTS stu_ember_browse_inputs', "VALUES ('061_browse_handoff')"] as $needle) {
  bi_test(str_contains($migration, $needle), 'migration 061: ' . $needle);
}
$sessionStore = (string)file_get_contents(BI_ROOT . '/api/console_session_store.php');
$accountDelete = (string)file_get_contents(BI_ROOT . '/api/account_delete.php');
bi_test(str_contains($sessionStore, 'DELETE i FROM stu_ember_browse_inputs i') && str_contains($accountDelete, "'DELETE FROM stu_ember_browse_inputs WHERE user_id = ?'"),
  'deleting a chat or an account removes the inputs too');
bi_test(str_contains($accountDelete, "'DELETE FROM stu_ember_browse_sessions WHERE user_id = ?'")
  && str_contains($accountDelete, "'DELETE FROM stu_ember_browse_pwm WHERE user_id = ?'"),
  'deleting an account removes its saved sign-ins and password manager connections');
foreach (['scripts/preflight.sh', 'scripts/preflight-native.sh'] as $preflight) {
  $text = (string)file_get_contents(BI_ROOT . '/' . $preflight);
  bi_test(str_contains($text, "  scripts/browse-input-selftest.php\n") && substr_count($text, 'scripts/browse-input-selftest.php') >= 2,
    $preflight . ' lists and runs this test');
}

echo "CoreAI browse input: inputs checked, pauses take only their inputs, the card shows no value or key, sealed for the "
  . "worker's key of the pause (PHP round trip); endpoint: method, CSRF, chat, Playwright of this account, owner, chat, pause, "
  . "expiry, backlog, database error; \"Angemeldet bleiben\" sealed, never for a guest or without migration 062; the own "
  . "CoreAI password only after a confirmation; values never answered, logged or stored in plain text OK\n";
