<?php
declare(strict_types=1);
/*
 * CoreAI 0.8.94: Mara's browser changes things on a website only with the person's say.
 *   php scripts/browse-write-selftest.php
 *
 * Part 1 checks the pure rules of api/browse_write.php: the origin and page of an address, the
 * redaction of the write log, what a write card shows (and that nothing else gets on it), which
 * answers a request takes.
 * Part 2 runs the real api/console_browse_write.php in a separate PHP process per request against
 * a SQLite test database: only the person whose chat the job belongs to, only while Playwright is
 * allowed for them, only for a job the person asked to change things, only while Mara waits for
 * exactly this request in exactly this pause. A site permission lasts 30 minutes; a confirmation
 * makes a one-time code whose SHA-256 alone is stored while the code goes to the worker sealed for
 * the key of the pause (opened here with the worker's half). A confirmation needs the site
 * permission still in force; "stop" ends every permission and open request at once. The log has no
 * values, codes, e-mail addresses or query strings, and the person reads it after the job ended.
 * Part 3 checks the wiring: migration 066, the stream, the deletion paths, the allowlist.
 */
if (PHP_SAPI !== 'cli') exit(1);
const BW_ROOT = __DIR__ . '/..';
date_default_timezone_set('UTC');

/** SQLite understands NOW() and DATE_ADD(NOW(), INTERVAL n SECOND) (UTC, like the test rows). */
final class BrowseWriteTestPdo extends PDO {
  public function __construct(string $dsn) {
    parent::__construct($dsn, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $this->exec('PRAGMA busy_timeout = 5000');
  }
  private function sqlite(string $q): string {
    $q = (string)preg_replace('~DATE_ADD\(NOW\(\), INTERVAL (\d+) SECOND\)~', "datetime('now', '+\$1 seconds')", $q);
    return str_replace('NOW()', "datetime('now')", $q);
  }
  public function prepare(string $query, array $options = []): PDOStatement|false { return parent::prepare($this->sqlite($query), $options); }
  public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false {
    return $fetchMode === null ? parent::query($this->sqlite($query)) : parent::query($this->sqlite($query), $fetchMode, ...$fetchModeArgs);
  }
}

// ------------------------------------------------------------------ child: one real request
if (($argv[1] ?? '') === '--child') {
  $case = json_decode((string)file_get_contents((string)($argv[2] ?? '')), true);
  if (!is_array($case)) exit(2);
  $GLOBALS['BW_CASE'] = $case;
  require_once BW_ROOT . '/api/browse_handoff.php';
  require_once BW_ROOT . '/api/browse_write.php';
  $_SERVER['REQUEST_METHOD'] = (string)$case['method'];
  $store = (string)file_get_contents(BW_ROOT . '/api/console_session_store.php');
  if (preg_match('~function coreui_console_session_normalize_id\(.*?\n}\n~s', $store, $m) !== 1) exit(3);
  eval($m[0]);
  function stu_json($data, int $status = 200): void {
    echo json_encode(['status' => $status, 'data' => $data], JSON_UNESCAPED_UNICODE);
    exit;
  }
  function stu_pdo(): PDO { return new BrowseWriteTestPdo('sqlite:' . $GLOBALS['BW_CASE']['db']); }
  function stu_require_user_id(): int {
    $uid = (int)$GLOBALS['BW_CASE']['uid'];
    if ($uid <= 0) stu_json(['ok' => false, 'error' => 'auth_required'], 401);
    return $uid;
  }
  function stu_enforce_maintenance(PDO $pdo, int $uid): void {}
  function stu_require_csrf(): void {
    if (empty($GLOBALS['BW_CASE']['csrf'])) stu_json(['ok' => false, 'error' => 'csrf_failed'], 403);
    $GLOBALS['BW_CSRF_DONE'] = true;
  }
  function stu_read_json_body(): array {
    if (empty($GLOBALS['BW_CSRF_DONE'])) stu_json(['ok' => false, 'error' => 'body_before_csrf'], 599);
    return $GLOBALS['BW_CASE']['body'];
  }
  function coreui_console_session_require(PDO $pdo, int $uid, string $sessionId, bool $forWrite = false): array {
    if (!in_array($uid . ':' . $sessionId, ['5:chat-0001', '5:chat-0002', '6:chat-0003'], true)) throw new RuntimeException('session_not_found');
    return ['id' => $sessionId];
  }
  function coreui_ai_runtime_apply(PDO $pdo, int $uid): void { $GLOBALS['BW_APPLIED'] = $uid; }
  // 0.9.69: the rights of the person's TCI in its chat (api/personal_tci_rights.php); a case names the tools they deny.
  function coreui_tci_tool_allowed(string $tool, ?PDO $pdo = null): bool {
    return !in_array($tool, $GLOBALS['BW_CASE']['tci_denied'] ?? [], true);
  }
  function ember_browse_enabled(): bool {
    return in_array((int)($GLOBALS['BW_APPLIED'] ?? 0), $GLOBALS['BW_CASE']['allowed'], true);
  }
  function stu__log_error(array $entry): void {
    file_put_contents($GLOBALS['BW_CASE']['log'], json_encode($entry, JSON_UNESCAPED_UNICODE) . "\n", FILE_APPEND);
  }
  if (!empty($case['GET'])) $_GET = $case['body'];
  require (string)$case['endpoint'];
  echo json_encode(['status' => 0, 'data' => 'no answer']);
  exit;
}

function bw_test(bool $ok, string $message): void {
  if (!$ok) { fwrite(STDERR, "Browse write FAIL: {$message}\n"); exit(1); }
}
function bw_b64url(string $raw): string { return rtrim(strtr(base64_encode($raw), '+/', '-_'), '='); }

require_once BW_ROOT . '/api/browse_handoff.php';
require_once BW_ROOT . '/api/browse_write.php';

/** The worker's half of the sealing (tools/coreai_browse_handoff.py does the same in Python). */
function bw_open(?string $sealed, string $workerSecret, string $workerPublic, int $jobId, int $seq): ?string {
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

// ------------------------------------------------------------------ Part 1: pure rules
foreach ([
  'https://Example.ORG./konto?x=1#y' => 'https://example.org',
  'https://shop.example:443/a' => 'https://shop.example',
  'http://shop.example:80/a' => 'http://shop.example',
  'http://shop.example:8080/a' => 'http://shop.example:8080',
  'https://[::1]:8443/' => 'https://[::1]:8443',
  'https://max:geheim@example.org/' => null,
  'ftp://example.org/' => null,
  'javascript:alert(1)' => null,
  'example.org/konto' => null,
  '' => null,
] as $url => $want) {
  bw_test(coreui_browse_write_origin((string)$url) === $want, "origin of {$url}: " . var_export(coreui_browse_write_origin((string)$url), true));
}
bw_test(coreui_browse_write_page('https://example.org/forum/neu?token=abc#x') === 'https://example.org/forum/neu'
  && coreui_browse_write_page('https://example.org') === 'https://example.org/'
  && coreui_browse_write_page('ftp://example.org/x') === ''
  && mb_strlen(coreui_browse_write_page('https://example.org/' . str_repeat('a', 400))) === 200,
  'the page: origin and path, never a query string or fragment, at most 200 characters');
$redacted = coreui_browse_write_redact("send: Antwort an max.muster@example.org\nhttps://example.org/p?token=SECRET#f Tel +49 170 1234567, Nr. 42");
bw_test($redacted === 'send: Antwort an [E-Mail] https://example.org/p Tel +[Zahl], Nr. 42',
  'the log: no e-mail address, query string, long number or line break: ' . $redacted);
bw_test(mb_strlen(coreui_browse_write_redact(str_repeat('ä', 400))) === 255 && coreui_browse_write_redact("a\x00\x07b") === 'a b',
  'the log: at most 255 characters, no control characters');

$info = json_encode(['id' => 9, 'origin' => 'https://forum.example', 'page' => 'https://forum.example/neu?sid=1', 'action' => 'send',
  'label' => 'Antwort senden', 'title' => 'Neues Thema', 'fields' => array_merge(
    [['label' => 'Betreff', 'length' => 12, 'preview' => 'Hallo Forum!', 'value' => 'NOT-SHOWN', 'sha256' => str_repeat('a', 64)]],
    [['label' => 'Text', 'length' => 900, 'preview' => str_repeat('x', 400)]],
    array_fill(0, 20, ['label' => 'Feld', 'length' => 1, 'preview' => 'y']))]);
$card = coreui_browse_write_public('write_commit', $info, 4, 95);
bw_test($card !== null && $card['seq'] === 4 && $card['kind'] === 'write_commit' && $card['write_id'] === 9 && $card['origin'] === 'https://forum.example'
  && $card['host'] === 'forum.example' && $card['action'] === 'send' && $card['label'] === 'Antwort senden'
  && $card['page'] === 'https://forum.example/neu' && $card['seconds_left'] === 95, 'the commit card: ' . json_encode($card));
bw_test(count($card['fields']) === COREUI_BROWSE_WRITE_MAX_FIELDS && $card['fields'][0] === ['label' => 'Betreff', 'length' => 12, 'preview' => 'Hallo Forum!']
  && mb_strlen($card['fields'][1]['preview']) === 300 && $card['fields'][1]['length'] === 900,
  'at most 12 fields, previews of 300 characters, the full length named');
bw_test(!str_contains(json_encode($card), 'NOT-SHOWN') && !str_contains(json_encode($card), str_repeat('a', 64)) && !str_contains(json_encode($card), 'sid='),
  'nothing else of the request gets on the card');
$site = coreui_browse_write_public('write_site', json_encode(['id' => 3, 'origin' => 'https://forum.example', 'page' => 'https://forum.example/',
  'label' => 'Forum', 'action' => 'delete', 'fields' => [['label' => 'x', 'preview' => 'y']]]), 2, -4);
bw_test($site['kind'] === 'write_site' && $site['action'] === '' && $site['fields'] === [] && $site['seconds_left'] === 0 && $site['label'] === 'Forum',
  'the site card has no action and no fields');
bw_test(coreui_browse_write_public('write_commit', json_encode(['id' => 9, 'origin' => 'https://f.example', 'action' => 'buy']), 1, 9)['action'] === ''
  && coreui_browse_write_public('write_commit', json_encode(['id' => 0, 'origin' => 'https://f.example']), 1, 9) === null
  && coreui_browse_write_public('write_commit', json_encode(['id' => 9, 'origin' => 'file:///etc']), 1, 9) === null
  && coreui_browse_write_public('write_commit', 'not json', 1, 9) === null
  && coreui_browse_write_public('login', $info, 1, 9) === null && coreui_browse_write_public(null, $info, 1, 9) === null,
  'unknown actions, broken requests and other pauses make no write card');
bw_test(coreui_browse_write_decision_fits('site', 'allow') && coreui_browse_write_decision_fits('site', 'deny')
  && !coreui_browse_write_decision_fits('site', 'confirm') && coreui_browse_write_decision_fits('commit', 'confirm')
  && coreui_browse_write_decision_fits('commit', 'stop') && !coreui_browse_write_decision_fits('commit', 'allow')
  && !coreui_browse_write_decision_fits('other', 'allow'), 'which answers a request takes');

// ------------------------------------------------------------------ Part 2: the real endpoint
$tmp = sys_get_temp_dir() . '/coreai-browse-write-' . bin2hex(random_bytes(6));
bw_test(@mkdir($tmp, 0700) || is_dir($tmp), 'a temporary folder');
register_shutdown_function(static function () use ($tmp): void {
  foreach (glob($tmp . '/*') ?: [] as $file) @unlink($file);
  @rmdir($tmp);
});
$db = $tmp . '/test.sqlite';
$emptyDb = $tmp . '/empty.sqlite';
$pdo = new BrowseWriteTestPdo('sqlite:' . $db);
$pdo->exec("CREATE TABLE stu_ember_browse_jobs (id INTEGER PRIMARY KEY, status TEXT, channel TEXT, recipient_uid INTEGER, session_id TEXT,
  write_scope TEXT NULL, wait_kind TEXT NULL, wait_info TEXT NULL, wait_key TEXT NULL, wait_until TEXT NULL, wait_seq INTEGER NOT NULL DEFAULT 0)");
$pdo->exec("CREATE TABLE stu_ember_browse_inputs (id INTEGER PRIMARY KEY AUTOINCREMENT, job_id INTEGER NOT NULL, user_id INTEGER NOT NULL,
  wait_seq INTEGER NOT NULL, kind TEXT NOT NULL, payload TEXT NOT NULL, created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)");
$pdo->exec("CREATE TABLE stu_ember_browse_writes (id INTEGER PRIMARY KEY AUTOINCREMENT, job_id INTEGER NOT NULL, user_id INTEGER NOT NULL,
  kind TEXT NOT NULL, origin TEXT NOT NULL, site_id INTEGER NULL, run_key TEXT NOT NULL, wait_seq INTEGER NOT NULL DEFAULT 0,
  action TEXT NOT NULL DEFAULT '', label TEXT NOT NULL DEFAULT '', page TEXT NOT NULL DEFAULT '', fields_json TEXT NULL,
  fingerprint TEXT NOT NULL DEFAULT '', status TEXT NOT NULL, reason TEXT NOT NULL DEFAULT '', confirm_hash TEXT NULL,
  asked_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, expires_at TEXT NOT NULL, decided_at TEXT NULL, started_at TEXT NULL, finished_at TEXT NULL)");
$pdo->exec("CREATE TABLE stu_ember_browse_write_log (id INTEGER PRIMARY KEY AUTOINCREMENT, job_id INTEGER NOT NULL, user_id INTEGER NOT NULL,
  write_id INTEGER NULL, origin TEXT NOT NULL DEFAULT '', event TEXT NOT NULL, detail TEXT NOT NULL DEFAULT '',
  created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)");
bw_test(coreui_browse_write_ready($pdo) && !coreui_browse_write_ready(new BrowseWriteTestPdo('sqlite:' . $emptyDb)), 'migration 066 is recognised');

$workerSecret = random_bytes(32);
$workerPublic = sodium_crypto_scalarmult_base($workerSecret);
$workerKey = bw_b64url($workerPublic);
$at = static fn(int $seconds) => gmdate('Y-m-d H:i:s', time() + $seconds);
$run = str_repeat('r', 32);
$siteInfo = static fn(int $id) => json_encode(['id' => $id, 'origin' => 'https://forum.example', 'page' => 'https://forum.example/neu', 'label' => 'Forum']);
$commitInfo = static fn(int $id) => json_encode(['id' => $id, 'origin' => 'https://forum.example', 'page' => 'https://forum.example/neu',
  'action' => 'send', 'label' => 'Antwort senden', 'fields' => [['label' => 'Text', 'length' => 22, 'preview' => 'Danke fuer die Regeln!']]]);
$job = $pdo->prepare('INSERT INTO stu_ember_browse_jobs (id, status, channel, recipient_uid, session_id, write_scope, wait_kind, wait_info, wait_key,
  wait_until, wait_seq) VALUES (?,?,?,?,?,?,?,?,?,?,?)');
$write = $pdo->prepare('INSERT INTO stu_ember_browse_writes (id, job_id, user_id, kind, origin, site_id, run_key, wait_seq, action, label, page,
  fields_json, fingerprint, status, expires_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
$fp = str_repeat('f', 64);
foreach ([
  // job, status, channel, uid, chat, scope, wait kind, card, key, until, seq
  [50, 'running', 'console', 5, 'chat-0001', 'write', 'write_site', $siteInfo(1), $workerKey, $at(300), 3],
  [51, 'running', 'console', 5, 'chat-0001', null, 'write_site', $siteInfo(2), $workerKey, $at(300), 2],
  [52, 'running', 'console', 6, 'chat-0003', 'write', 'write_site', $siteInfo(3), $workerKey, $at(300), 2],
  [53, 'running', 'console', 5, 'chat-0001', 'write', 'write_site', $siteInfo(4), $workerKey, $at(-5), 2],
  [54, 'running', 'console', 5, 'chat-0001', 'write', 'write_site', $siteInfo(5), $workerKey, $at(300), 2],
  [55, 'done', 'console', 5, 'chat-0001', 'write', null, null, null, null, 2],
  [56, 'running', 'console', 5, 'chat-0001', 'write', 'write_site', $siteInfo(14), $workerKey, $at(300), 3],
  [57, 'running', 'console', 5, 'chat-0001', 'write', 'write_site', $siteInfo(15), $workerKey, $at(300), 2],
  [58, 'running', 'console', 5, 'chat-0002', 'write', 'write_site', $siteInfo(17), $workerKey, $at(300), 2],
] as $row) $job->execute($row);
foreach ([
  [1, 50, 5, 'site', 'https://forum.example', null, $run, 3, '', 'Forum', 'https://forum.example/neu', null, '', 'asked', $at(300)],
  [2, 51, 5, 'site', 'https://forum.example', null, $run, 2, '', 'Forum', 'https://forum.example/neu', null, '', 'asked', $at(300)],
  [3, 52, 6, 'site', 'https://forum.example', null, $run, 2, '', 'Forum', 'https://forum.example/neu', null, '', 'asked', $at(300)],
  [4, 53, 5, 'site', 'https://forum.example', null, $run, 2, '', 'Forum', 'https://forum.example/neu', null, '', 'asked', $at(300)],
  [5, 54, 5, 'site', 'https://forum.example', null, $run, 2, '', 'Forum', 'https://forum.example/neu', null, '', 'asked', $at(-1)],
  [14, 56, 5, 'site', 'https://forum.example', null, $run, 2, '', 'Forum', 'https://forum.example/neu', null, '', 'asked', $at(300)],
  [15, 57, 5, 'site', 'https://forum.example', null, $run, 2, '', 'Forum', 'https://forum.example/neu', null, '', 'asked', $at(300)],
  [16, 57, 5, 'site', 'https://forum.example', null, $run, 2, '', 'Forum', 'https://forum.example/neu', null, '', 'asked', $at(300)],
  [17, 58, 5, 'site', 'https://forum.example', null, $run, 2, '', 'Forum', 'https://forum.example/neu', null, '', 'asked', $at(300)],
] as $row) $write->execute($row);

$errorLog = $tmp . '/error.log';
touch($errorLog);
$block = "define('STU_CHAT_LIB', 1);\nrequire __DIR__ . '/chat.php';\nrequire_once __DIR__ . '/browse_handoff.php';\nrequire_once __DIR__ . '/browse_write.php';\n";
$source = (string)file_get_contents(BW_ROOT . '/api/console_browse_write.php');
bw_test(str_starts_with($source, "<?php\ndeclare(strict_types=1);\n") && substr_count($source, $block) === 1, 'console_browse_write.php loads its libraries as expected');
$endpoint = $tmp . '/console_browse_write.php';
file_put_contents($endpoint, str_replace($block, '', $source));
$answers = '';
$call = static function (string $method, array $body, array $over = []) use ($tmp, $db, $errorLog, $endpoint, &$answers): array {
  $case = $over + ['method' => $method, 'GET' => $method === 'GET', 'csrf' => true, 'uid' => 5, 'allowed' => [5, 6], 'db' => $db,
    'log' => $errorLog, 'endpoint' => $endpoint, 'body' => $body];
  $file = $tmp . '/case.json';
  file_put_contents($file, json_encode($case, JSON_UNESCAPED_UNICODE));
  $out = [];
  exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' --child ' . escapeshellarg($file) . ' 2>&1', $out, $rc);
  @unlink($file);
  $text = implode("\n", $out);
  $answers .= $text . "\n";
  $answer = json_decode($text, true);
  bw_test($rc === 0 && is_array($answer), 'the endpoint answers JSON: ' . mb_substr($text, 0, 400));
  $data = $answer['data'];
  return [(int)$answer['status'], is_array($data) ? (string)($data['error'] ?? (!empty($data['ok']) ? 'ok' : '')) : '', is_array($data) ? $data : []];
};
$decide = static fn(int $jobId, int $seq, int $writeId, string $decision, array $over = []) =>
  $call('POST', ['session_id' => 'chat-0001', 'job_id' => $jobId, 'seq' => $seq, 'write_id' => $writeId, 'decision' => $decision], $over);
$rows = static function (string $sql, array $args = []) use ($pdo): array {
  $st = $pdo->prepare($sql);
  $st->execute($args);
  return $st->fetchAll(PDO::FETCH_ASSOC);
};
$one = static fn(string $sql, array $args = []) => $rows($sql, $args)[0] ?? null;

// --- refusals: nothing changes
foreach ([
  'no migration 066' => [50, 3, 1, 'allow', ['db' => $emptyDb], 503, 'browse_write_migration_required'],
  'no CSRF' => [50, 3, 1, 'allow', ['csrf' => false], 403, 'csrf_failed'],
  'PUT' => [50, 3, 1, 'allow', ['method' => 'PUT'], 405, 'method_not_allowed'],
  'not signed in' => [50, 3, 1, 'allow', ['uid' => 0], 401, 'auth_required'],
  'Playwright off' => [50, 3, 1, 'allow', ['allowed' => [6]], 403, 'browse_not_allowed'],
  'Playwright off, confirming' => [50, 3, 1, 'confirm', ['allowed' => [6]], 403, 'browse_not_allowed'],
  'a TCI that may not act in the browser' => [50, 3, 1, 'allow', ['tci_denied' => ['browse_write']], 403, 'tci_right_denied'],
  'a TCI that may not use the browser' => [50, 3, 1, 'allow', ['tci_denied' => ['browse']], 403, 'tci_right_denied'],
  'a TCI that may not act in the browser, confirming' => [50, 3, 1, 'confirm', ['tci_denied' => ['browse_write']], 403, 'tci_right_denied'],
  'another person\'s job' => [52, 2, 3, 'allow', [], 404, 'browse_job_not_found'],
  'a job that ended' => [55, 2, 1, 'allow', [], 404, 'browse_job_not_found'],
  'a job the person did not ask to change things' => [51, 2, 2, 'allow', [], 403, 'browse_write_not_allowed'],
  'an old pause' => [50, 2, 1, 'allow', [], 409, 'browse_write_not_waiting'],
  'a pause that is over' => [53, 2, 4, 'allow', [], 409, 'browse_write_not_waiting'],
  'a request that is over' => [54, 2, 5, 'allow', [], 409, 'browse_write_expired'],
  'a request of another job' => [50, 3, 4, 'allow', [], 404, 'browse_write_not_found'],
  'a request of an earlier pause' => [56, 3, 14, 'allow', [], 409, 'browse_write_not_waiting'],
  'another request than the card shows' => [57, 2, 16, 'allow', [], 409, 'browse_write_not_waiting'],
  'the job of another chat of the same person' => [58, 2, 17, 'allow', [], 404, 'browse_job_not_found'],
  'a confirmation for a site' => [50, 3, 1, 'confirm', [], 400, 'browse_write_invalid_decision'],
  'an unknown answer' => [50, 3, 1, 'grant', [], 400, 'invalid_decision'],
  'no request' => [50, 3, 0, 'allow', [], 400, 'invalid_decision'],
] as $name => [$jobId, $seq, $writeId, $decision, $over, $wantStatus, $wantError]) {
  [$status, $error] = $decide($jobId, $seq, $writeId, $decision, $over);
  bw_test($status === $wantStatus && $error === $wantError, "{$name}: {$status} {$error} instead of {$wantStatus} {$wantError}");
}
[$status, $error] = $call('POST', ['session_id' => 'chat-0003', 'job_id' => 50, 'seq' => 3, 'write_id' => 1, 'decision' => 'allow']);
bw_test($status === 404 && $error === 'session_not_found', 'another person\'s chat: ' . $status . ' ' . $error);
[$status, $error] = $call('POST', ['session_id' => 'chat-0001', 'job_id' => 0, 'decision' => 'allow']);
bw_test($status === 400 && $error === 'invalid_job_scope', 'no job');
bw_test($rows("SELECT id FROM stu_ember_browse_writes WHERE status<>'asked'") === [] && $rows('SELECT id FROM stu_ember_browse_inputs') === []
  && $rows('SELECT id FROM stu_ember_browse_write_log') === [], 'refusals change nothing, wake nobody and log nothing');

// --- the site: allow
[$status, $error, $data] = $decide(50, 3, 1, 'allow');
bw_test($status === 200 && $data['status'] === 'granted', "allow the site: {$status} {$error}");
$row = $one("SELECT status, decided_at, (strftime('%s', expires_at) - strftime('%s', 'now')) AS left_s FROM stu_ember_browse_writes WHERE id=1");
bw_test($row['status'] === 'granted' && $row['decided_at'] !== null && (int)$row['left_s'] > 1790 && (int)$row['left_s'] <= 1800,
  'the site permission lasts 30 minutes: ' . json_encode($row));
bw_test($rows('SELECT job_id, user_id, wait_seq, kind, payload FROM stu_ember_browse_inputs') === [
  ['job_id' => 50, 'user_id' => 5, 'wait_seq' => 3, 'kind' => 'write_allow', 'payload' => '{"id":1}']], 'the worker is woken for exactly this pause');
[$status, $error] = $decide(50, 3, 1, 'allow');
bw_test($status === 409 && $error === 'browse_write_not_waiting', 'a second answer is refused');
[$status, $error] = $decide(50, 3, 1, 'deny');
bw_test($status === 409 && $one('SELECT status FROM stu_ember_browse_writes WHERE id=1')['status'] === 'granted', 'an answer cannot be turned round later');

// --- the commit: confirm (one-time code sealed for the pause)
$pdo->exec('DELETE FROM stu_ember_browse_inputs');
$write->execute([6, 50, 5, 'commit', 'https://forum.example', 1, $run, 4, 'send', 'Antwort an max.muster@example.org senden', 'https://forum.example/neu',
  '[{"label":"Text","length":22,"sha256":"' . str_repeat('c', 64) . '"}]', $fp, 'asked', $at(300)]);
$pdo->prepare("UPDATE stu_ember_browse_jobs SET wait_kind='write_commit', wait_info=?, wait_seq=4 WHERE id=50")->execute([$commitInfo(6)]);
[$status, $error] = $decide(50, 4, 6, 'allow');
bw_test($status === 400 && $error === 'browse_write_invalid_decision', 'a site answer for an action is refused');
[$status, $error, $data] = $decide(50, 4, 6, 'confirm');
bw_test($status === 200 && $data === ['ok' => true, 'status' => 'confirmed'], "confirm the action: {$status} {$error} " . json_encode($data));
$row = $one("SELECT status, confirm_hash, (strftime('%s', expires_at) - strftime('%s', 'now')) AS left_s FROM stu_ember_browse_writes WHERE id=6");
bw_test($row['status'] === 'confirmed' && (int)$row['left_s'] > 110 && (int)$row['left_s'] <= 120 && preg_match('~^[0-9a-f]{64}$~D', (string)$row['confirm_hash']) === 1,
  'the confirmation holds for two minutes, only its SHA-256 is stored: ' . json_encode($row));
$input = $one('SELECT job_id, user_id, wait_seq, kind, payload FROM stu_ember_browse_inputs');
bw_test($input['kind'] === 'write_confirm' && $input['wait_seq'] === 4 && str_starts_with($input['payload'], 'h1:'), 'the code goes to the worker sealed');
$plain = bw_open($input['payload'], $workerSecret, $workerPublic, 50, 4);
$opened = json_decode((string)$plain, true);
bw_test(is_array($opened) && $opened['id'] === 6 && preg_match('~^[A-Za-z0-9_-]{43}$~D', (string)$opened['code']) === 1
  && hash('sha256', $opened['code']) === $row['confirm_hash'], 'the worker opens the code with the key of the pause, and only its hash is kept');
bw_test(bw_open($input['payload'], $workerSecret, $workerPublic, 50, 5) === null && bw_open($input['payload'], random_bytes(32), $workerPublic, 50, 4) === null,
  'another pause or another key opens nothing');
$everything = json_encode($rows('SELECT * FROM stu_ember_browse_writes')) . json_encode($rows('SELECT * FROM stu_ember_browse_write_log')) . $answers;
bw_test(!str_contains($everything, (string)$opened['code']), 'the code is nowhere in the tables or the answers');
[$status, $error] = $decide(50, 4, 6, 'confirm');
bw_test($status === 409 && $error === 'browse_write_not_waiting', 'a second confirmation is refused');

// --- a confirmation needs the site permission still in force
$pdo->exec('DELETE FROM stu_ember_browse_inputs');
$write->execute([7, 50, 5, 'commit', 'https://forum.example', 1, $run, 5, 'delete', 'Beitrag loeschen', 'https://forum.example/neu', '[]', $fp, 'asked', $at(300)]);
$pdo->prepare("UPDATE stu_ember_browse_jobs SET wait_info=?, wait_seq=5 WHERE id=50")->execute([$commitInfo(7)]);
$pdo->exec("UPDATE stu_ember_browse_writes SET expires_at=datetime('now', '-1 seconds') WHERE id=1");
[$status, $error] = $decide(50, 5, 7, 'confirm');
bw_test($status === 409 && $error === 'browse_write_site_gone' && $one('SELECT status FROM stu_ember_browse_writes WHERE id=7')['status'] === 'asked'
  && $rows('SELECT id FROM stu_ember_browse_inputs') === [], 'no confirmation once the site permission ran out');
$pdo->exec("UPDATE stu_ember_browse_writes SET expires_at=datetime('now', '+600 seconds') WHERE id=1");
$pdo->exec("UPDATE stu_ember_browse_writes SET status='revoked' WHERE id=1");
[$status, $error] = $decide(50, 5, 7, 'confirm');
bw_test($status === 409 && $error === 'browse_write_site_gone', 'no confirmation once Mara left the site');
// "do not submit" still works without the site permission (0.9.69: and while the browser or the TCI's rights no longer
// allow acting: refusing always goes through)
[$status, $error, $data] = $decide(50, 5, 7, 'deny', ['allowed' => [6], 'tci_denied' => ['browse', 'browse_write']]);
bw_test($status === 200 && $data['status'] === 'denied' && $one('SELECT status, reason FROM stu_ember_browse_writes WHERE id=7') === ['status' => 'denied', 'reason' => 'person']
  && $one('SELECT kind, payload FROM stu_ember_browse_inputs') === ['kind' => 'write_deny', 'payload' => '{"id":7}'],
  'the person declines an action, also with the browser no longer allowed: ' . $status . ' ' . $error);

// --- stop writing from the card: every permission and open request ends
$pdo->exec('DELETE FROM stu_ember_browse_inputs');
$pdo->exec("UPDATE stu_ember_browse_writes SET status='granted' WHERE id=1");
$write->execute([8, 50, 5, 'site', 'https://wiki.example', null, $run, 1, '', 'Wiki', 'https://wiki.example/', null, '', 'granted', $at(900)]);
$write->execute([9, 50, 5, 'commit', 'https://forum.example', 1, $run, 6, 'publish', 'Veroeffentlichen', 'https://forum.example/neu', '[]', $fp, 'asked', $at(300)]);
$write->execute([10, 50, 5, 'commit', 'https://forum.example', 1, $run, 2, 'send', 'Senden', 'https://forum.example/neu', '[]', $fp, 'done', $at(300)]);
$pdo->prepare("UPDATE stu_ember_browse_jobs SET wait_info=?, wait_seq=6 WHERE id=50")->execute([$commitInfo(9)]);
[$status, $error, $data] = $decide(50, 6, 9, 'stop');
bw_test($status === 200 && $data['status'] === 'stopped', "stop writing: {$status} {$error}");
bw_test($rows('SELECT id, status FROM stu_ember_browse_writes WHERE id IN (1, 6, 8, 9, 10) ORDER BY id') === [
  ['id' => 1, 'status' => 'revoked'], ['id' => 6, 'status' => 'revoked'], ['id' => 8, 'status' => 'revoked'], ['id' => 9, 'status' => 'denied'],
  ['id' => 10, 'status' => 'done']], 'both sites and the confirmed action end; what already ran stays as it was');
bw_test($one('SELECT kind, payload FROM stu_ember_browse_inputs') === ['kind' => 'write_stop', 'payload' => '{"id":9}'], 'the worker is woken with stop');

// --- stop at any time, without a card
$pdo->exec('DELETE FROM stu_ember_browse_inputs');
$write->execute([11, 50, 5, 'site', 'https://shop.example', null, $run, 7, '', 'Shop', 'https://shop.example/', null, '', 'granted', $at(900)]);
$pdo->exec("UPDATE stu_ember_browse_jobs SET wait_kind=NULL, wait_info=NULL, wait_until=NULL WHERE id=50");
[$status, $error, $data] = $call('POST', ['session_id' => 'chat-0001', 'job_id' => 50, 'decision' => 'stop'],
  ['allowed' => [6], 'tci_denied' => ['browse', 'browse_write']]);
bw_test($status === 200 && $data === ['ok' => true, 'status' => 'stopped', 'ended' => 1]
  && $one('SELECT status FROM stu_ember_browse_writes WHERE id=11')['status'] === 'revoked' && $rows('SELECT id FROM stu_ember_browse_inputs') === [],
  'stop while Mara is not waiting (and while the browser is no longer allowed): the permission ends, nobody to wake');
$write->execute([12, 50, 5, 'site', 'https://shop.example', null, $run, 8, '', 'Shop', 'https://shop.example/', null, '', 'asked', $at(300)]);
$pdo->prepare("UPDATE stu_ember_browse_jobs SET wait_kind='write_site', wait_info=?, wait_until=?, wait_seq=8 WHERE id=50")
  ->execute([json_encode(['id' => 12, 'origin' => 'https://shop.example']), $at(300)]);
[$status, $error, $data] = $call('POST', ['session_id' => 'chat-0001', 'job_id' => 50, 'decision' => 'stop']);
bw_test($status === 200 && $data['ended'] === 1 && $one('SELECT status FROM stu_ember_browse_writes WHERE id=12')['status'] === 'revoked'
  && $one('SELECT wait_seq, kind, payload FROM stu_ember_browse_inputs') === ['wait_seq' => 8, 'kind' => 'write_stop', 'payload' => '{"id":0}'],
  'stop while a write card is open: the card closes');
[$status, $error] = $call('POST', ['session_id' => 'chat-0001', 'job_id' => 50, 'decision' => 'stop'], ['uid' => 6]);
bw_test($status === 404, 'nobody else can stop it');

// --- the log: what happened, never a value
[$status, $error, $data] = $call('GET', ['session_id' => 'chat-0001', 'job_id' => 50]);
bw_test($status === 200 && array_column($data['entries'], 'event') === ['site_granted', 'commit_confirmed', 'commit_denied', 'write_stopped', 'write_stopped', 'write_stopped'],
  'the log of the job: ' . json_encode(array_column($data['entries'], 'event')));
bw_test($data['entries'][1]['detail'] === 'send: Antwort an [E-Mail] senden' && $data['entries'][1]['write_id'] === 6
  && $data['entries'][0]['origin'] === 'https://forum.example' && $data['entries'][4]['write_id'] === null, 'the log names the action without the e-mail address');
bw_test(!str_contains(json_encode($data), 'max.muster') && !str_contains(json_encode($data), 'Danke fuer') && !str_contains(json_encode($data), (string)$opened['code']),
  'no value, no e-mail address, no code in the log');
[$status, $error, $data] = $call('GET', ['session_id' => 'chat-0001', 'job_id' => 55]);
bw_test($status === 200 && $data['entries'] === [], 'the log of a job that ended stays readable');
[$status, $error] = $call('GET', ['session_id' => 'chat-0003', 'job_id' => 50], ['uid' => 6]);
bw_test($status === 404 && $error === 'browse_job_not_found', 'nobody else reads the log');
bw_test(trim((string)file_get_contents($errorLog)) === '', 'no error was logged');

// --- a broken database answers without details
$pdo->exec("CREATE TRIGGER bw_broken BEFORE UPDATE ON stu_ember_browse_writes WHEN NEW.status = 'granted' AND OLD.id = 13
  BEGIN SELECT RAISE(ABORT, 'database refused max.muster@example.org'); END");
$write->execute([13, 50, 5, 'site', 'https://shop.example', null, $run, 9, '', 'Shop', 'https://shop.example/', null, '', 'asked', $at(300)]);
$pdo->prepare("UPDATE stu_ember_browse_jobs SET wait_kind='write_site', wait_info=?, wait_until=?, wait_seq=9 WHERE id=50")
  ->execute([json_encode(['id' => 13, 'origin' => 'https://shop.example']), $at(300)]);
$pdo->exec('DELETE FROM stu_ember_browse_inputs');
[$status, $error, $data] = $decide(50, 9, 13, 'allow');
bw_test($status === 500 && $error === 'browse_write_failed' && !str_contains(json_encode($data), 'max.muster'), "a database error: {$status} {$error}");
bw_test($one('SELECT status FROM stu_ember_browse_writes WHERE id=13')['status'] === 'asked' && $rows('SELECT id FROM stu_ember_browse_inputs') === [],
  'nothing of a failed answer stays (one transaction)');
$logged = (string)file_get_contents($errorLog);
bw_test(str_contains($logged, '"type":"browse_write_failed"') && str_contains($logged, 'PDOException') && !str_contains($logged, 'max.muster'),
  'the error log has the class only: ' . $logged);

// ------------------------------------------------------------------ Part 3: wiring
$migration = (string)file_get_contents(BW_ROOT . '/database/migrations/066_browse_write.sql');
foreach (['ALTER TABLE stu_ember_browse_jobs', 'ADD COLUMN IF NOT EXISTS write_scope VARCHAR(16) NULL', 'CREATE TABLE IF NOT EXISTS stu_ember_browse_writes',
    'CREATE TABLE IF NOT EXISTS stu_ember_browse_write_log', 'confirm_hash CHAR(64) NULL', 'run_key CHAR(32) NOT NULL', 'fingerprint CHAR(64)',
    'KEY idx_browse_write_job (job_id, kind, status)', "VALUES ('066_browse_write')"] as $needle) {
  bw_test(str_contains($migration, $needle), 'migration 066: ' . $needle);
}
bw_test(!preg_match('~\b(value|password|code)\s+(VARCHAR|TEXT|CHAR)~i', $migration), 'migration 066 has no column for a value, password or code');
$stream = (string)file_get_contents(BW_ROOT . '/api/console_browse_stream.php');
bw_test(str_contains($stream, "require_once __DIR__ . '/browse_write.php';")
  && str_contains($stream, 'in_array($kind, COREUI_BROWSE_WRITE_WAIT_KINDS, true)') && str_contains($stream, 'coreui_browse_write_public($kind'),
  'the stream sends the write cards');
$accountDelete = (string)file_get_contents(BW_ROOT . '/api/account_delete.php');
bw_test(str_contains($accountDelete, "'DELETE FROM stu_ember_browse_writes WHERE user_id = ?'")
  && str_contains($accountDelete, "'DELETE FROM stu_ember_browse_write_log WHERE user_id = ?'"), 'deleting the account deletes requests and log');
$sessionStore = (string)file_get_contents(BW_ROOT . '/api/console_session_store.php');
bw_test(str_contains($sessionStore, "foreach (['stu_ember_browse_writes', 'stu_ember_browse_write_log'] as \$writeTable)")
  && str_contains($sessionStore, "DELETE w FROM {\$writeTable} w"), 'deleting the chat deletes requests and log of its jobs');
foreach (['config/nginx.conf.template', 'config/runtime/nginx.conf.template'] as $template) {
  bw_test(str_contains((string)file_get_contents(BW_ROOT . '/' . $template), '|console_browse_write|'), $template . ' allows the endpoint');
}
bw_test(substr_count($source, 'stu__log_error(') === 1 && str_contains($source, "stu__log_error(['type'=>'browse_write_failed', 'class'=>get_class(\$e)])"),
  'the endpoint logs only the class of an error');
$module = (string)file_get_contents(BW_ROOT . '/api/browse_write.php');
bw_test(!preg_match('~error_log\(|stu__log_error\(|var_dump\(|print_r\(~', $module), 'the module logs nothing itself');
bw_test(substr_count($module, "status='granted'") >= 1 && substr_count($module, "status='confirmed'") === 1,
  'only the person\'s answer here sets granted or confirmed');
foreach (['scripts/preflight.sh', 'scripts/preflight-native.sh'] as $preflight) {
  $text = (string)file_get_contents(BW_ROOT . '/' . $preflight);
  bw_test(str_contains($text, "  scripts/browse-write-selftest.php\n") && substr_count($text, 'scripts/browse-write-selftest.php') >= 2
    && str_contains($text, "  database/migrations/066_browse_write.sql\n"), $preflight . ' lists and runs this test and migration 066');
}

echo "CoreAI browse write (server): origins, pages, redacted log, write cards; endpoint: own job, own chat, Playwright, write jobs only, "
  . "this pause and request only, site permission 30 min, one-time code sealed for the pause (hash only stored), site gone, deny, "
  . "stop from the card and at any time, log without values, database errors without details OK\n";
