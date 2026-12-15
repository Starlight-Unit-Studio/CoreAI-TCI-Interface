<?php
declare(strict_types=1);
// CoreAI 0.9.9 (#453): restore protection for account deletions.
//   php scripts/account-erasure-ledger-selftest.php
// Offline, in a temporary folder: the ledger holds account number, creation time and deletion time only;
// a deletion marks its entry before the commit, the commit confirms it, a rollback removes it (and leaves an
// earlier deletion of the same account standing); a missing, linked or broken ledger refuses deletions instead
// of losing records; the read-only report creates no file. With the updater's backup list, an entry goes only
// when the list was written after the deletion and no listed backup started before it (plus one hour);
// without the list every entry stays. On SQLite: an account that exists again with the same creation time is
// reported as returned (a later account with the same number is not), maintenance confirms pending entries of
// accounts that are gone and never drops a returned one, and the owner's repeated deletion runs in batches,
// skips running work and changed accounts and stops on a ledger error. The deletion paths on a real database
// are in scripts/account-delete-selftest.php.
if (PHP_SAPI !== 'cli') exit(1);
$root = dirname(__DIR__);
$tmp = sys_get_temp_dir() . '/coreai-ledger-' . bin2hex(random_bytes(6));
mkdir($tmp . '/ledger', 0770, true);
define('COREUI_ERASURE_LEDGER_DIR', $tmp . '/ledger');
define('COREUI_ERASURE_LEDGER_BACKUPS', $tmp . '/backups.json');
$GLOBALS['ledger_log'] = [];
function stu__log_error(array $entry): void { $GLOBALS['ledger_log'][] = $entry; }
require_once $root . '/api/config.php';
require_once $root . '/api/helpers.php';
require_once $root . '/api/account_erasure_ledger.php';

function ledger_test(bool $ok, string $why): void {
  if (!$ok) { fwrite(STDERR, "Account erasure ledger FAIL: {$why}\n"); exit(1); }
}
function ledger_throws(callable $fn, string $code, string $why): void {
  try { $fn(); } catch (RuntimeException $e) { ledger_test($e->getMessage() === $code, $why . ' (got ' . $e->getMessage() . ')'); return; }
  ledger_test(false, $why . ' (no error)');
}
$file = $tmp . '/ledger/ledger.json';
$raw = static fn(): array => json_decode((string)file_get_contents($file), true);
$now = 1_800_000_000;
$created = '2026-03-01 10:00:00';
register_shutdown_function(static function () use ($tmp): void {
  foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tmp, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $f) {
    $f->isDir() && !$f->isLink() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
  }
  @rmdir($tmp);
});

// --- 1. Mark, commit, rollback --------------------------------------------------------------------------
$mark = coreui_erasure_ledger_mark(5, $created, $now);
ledger_test($mark === ['uid'=>5,'created'=>$created], 'the mark names the account');
$data = $raw();
ledger_test($data['version'] === 1 && $data['entries'] === [['uid'=>5,'created'=>$created,'deleted'=>null,'pending'=>$now]],
  'a pending entry with number, creation time and time only');
ledger_test(array_keys($data['entries'][0]) === ['uid','created','deleted','pending'], 'no other field in an entry');
ledger_test(substr(sprintf('%o', fileperms($file)), -4) === '0660', 'the ledger is not readable by others');
coreui_erasure_ledger_commit($mark);
ledger_test($raw()['entries'] === [['uid'=>5,'created'=>$created,'deleted'=>$now,'pending'=>null]], 'the commit confirms the deletion');
ledger_test(coreui_erasure_ledger_open() === [], 'nothing left open after the commit');
coreui_erasure_ledger_mark(6, $created, $now + 1);
coreui_erasure_ledger_rollback();
ledger_test(count($raw()['entries']) === 1 && coreui_erasure_ledger_open() === [], 'a rollback removes a new entry');
// Deleting the returned account 5 again fails: the first deletion still stands.
coreui_erasure_ledger_mark(5, $created, $now + 50);
coreui_erasure_ledger_rollback();
ledger_test($raw()['entries'] === [['uid'=>5,'created'=>$created,'deleted'=>$now,'pending'=>null]], 'a failed repeat keeps the earlier deletion');
$repeat = coreui_erasure_ledger_mark(5, $created, $now + 60);
coreui_erasure_ledger_commit($repeat);
ledger_test($raw()['entries'][0]['deleted'] === $now + 60, 'a repeated deletion moves the deletion time');
// The same number with another creation time is another account.
coreui_erasure_ledger_commit(coreui_erasure_ledger_mark(5, '2026-04-02 08:00:00', $now + 70));
ledger_test(count($raw()['entries']) === 2, 'a later account with the same number gets its own entry');
ledger_throws(static fn() => coreui_erasure_ledger_mark(0, $created, $now), 'erasure_ledger_unavailable', 'no entry without an account number');
ledger_throws(static fn() => coreui_erasure_ledger_mark(7, 'yesterday', $now), 'erasure_ledger_unavailable', 'no entry without a creation time');
ledger_test(count(glob($tmp . '/ledger/.ledger-*') ?: []) === 0, 'written through a temporary file that is renamed');

// --- 2. Fail closed ---------------------------------------------------------------------------------------
$good = (string)file_get_contents($file);
file_put_contents($file, '{"version":1,"maintained_at":0,"entries":[{"uid":5,"created":"x","deleted":1,"pending":null}]}');
ledger_throws(static fn() => coreui_erasure_ledger_mark(7, $created, $now), 'erasure_ledger_invalid', 'a broken ledger refuses deletions');
ledger_test(str_contains((string)file_get_contents($file), '"created":"x"'), 'a broken ledger is not overwritten');
file_put_contents($file, '{"version":2,"maintained_at":0,"entries":[]}');
ledger_throws(static fn() => coreui_erasure_ledger_mark(7, $created, $now), 'erasure_ledger_invalid', 'an unknown version is not overwritten');
file_put_contents($file, $good);
rename($tmp . '/ledger', $tmp . '/real');
symlink($tmp . '/real', $tmp . '/ledger');
ledger_throws(static fn() => coreui_erasure_ledger_mark(7, $created, $now), 'erasure_ledger_unavailable', 'a linked folder is refused');
unlink($tmp . '/ledger');
ledger_throws(static fn() => coreui_erasure_ledger_mark(7, $created, $now), 'erasure_ledger_unavailable', 'a missing folder refuses deletions');
rename($tmp . '/real', $tmp . '/ledger');
rename($file, $tmp . '/kept.json');
symlink($tmp . '/kept.json', $file);
ledger_throws(static fn() => coreui_erasure_ledger_mark(7, $created, $now), 'erasure_ledger_invalid', 'a linked ledger file is refused');
unlink($file);
rename($tmp . '/kept.json', $file);
ledger_test(coreui_erasure_ledger_mark(7, $created, $now) !== [], 'the folder is back');
coreui_erasure_ledger_rollback();
ledger_test(count($raw()['entries']) === 2, 'nothing of the refused attempts was written');

// --- 3. The backup list -----------------------------------------------------------------------------------
$entry = ['uid'=>5,'created'=>$created,'deleted'=>$now,'pending'=>null];
$list = static fn(int $updated, array $starts): array => ['updated_at'=>$updated,'backups'=>$starts];
ledger_test(!coreui_erasure_ledger_expired($entry, null), 'without a backup list every entry stays');
ledger_test(!coreui_erasure_ledger_expired(['deleted'=>null,'pending'=>$now] + $entry, $list($now + 9999, [])), 'a pending entry stays');
ledger_test(!coreui_erasure_ledger_expired($entry, $list($now + 100, [])), 'a list older than the deletion plus margin cannot judge it');
ledger_test(!coreui_erasure_ledger_expired($entry, $list($now + 7200, [$now - 86400, $now + 7000])), 'a backup older than the deletion keeps it');
ledger_test(!coreui_erasure_ledger_expired($entry, $list($now + 7200, [$now + 3600])), 'a backup within the hour after keeps it');
ledger_test(coreui_erasure_ledger_expired($entry, $list($now + 7200, [$now + 3601, $now + 7000])), 'only later backups: the entry may go');
ledger_test(coreui_erasure_ledger_expired($entry, $list($now + 3600, [])), 'no backups at all, list written after the margin');
$writeList = static function (mixed $data) use ($tmp): void { file_put_contents($tmp . '/backups.json', is_string($data) ? $data : json_encode($data)); };
ledger_test(coreui_erasure_ledger_backups() === null, 'no list file: unknown');
$writeList(['version'=>1,'updated_at'=>$now,'backups'=>[$now - 5, $now - 9]]);
ledger_test(coreui_erasure_ledger_backups() === ['updated_at'=>$now,'backups'=>[$now - 5, $now - 9]], 'the list is read');
foreach ([['version'=>2,'updated_at'=>$now,'backups'=>[]], ['version'=>1,'backups'=>[]], ['version'=>1,'updated_at'=>$now,'backups'=>['2026-01-01']],
    ['version'=>1,'updated_at'=>$now,'backups'=>[0]], 'not json'] as $bad) {
  $writeList($bad);
  ledger_test(coreui_erasure_ledger_backups() === null, 'an invalid list counts as unknown: ' . json_encode($bad));
}
unlink($tmp . '/backups.json');

// --- 4. Returned accounts on SQLite -----------------------------------------------------------------------
if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
  echo "CoreAI account erasure ledger: entries, commit, rollback, fail-closed and backup list OK; SQLite not installed, store tests skipped\n";
  exit(0);
}
$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec('CREATE TABLE stu_users (id INTEGER PRIMARY KEY, username TEXT, permission_level INTEGER, created_at TEXT)');
// 5 came back from a backup; 8 is a new account that got the number of a deleted one; 9 is gone.
$pdo->exec("INSERT INTO stu_users (id, username, permission_level, created_at) VALUES (5, 'back@coreui.invalid', 4, '$created'), "
  . "(8, 'new@coreui.invalid', 4, '2026-05-05 05:05:05')");
file_put_contents($file, json_encode(['version'=>1,'maintained_at'=>0,'entries'=>[
  ['uid'=>5,'created'=>$created,'deleted'=>$now,'pending'=>null],
  ['uid'=>8,'created'=>'2026-01-01 00:00:00','deleted'=>$now,'pending'=>null],
  ['uid'=>9,'created'=>$created,'deleted'=>null,'pending'=>$now + 88000],
]]));
$before = (string)file_get_contents($file);
$report = coreui_erasure_ledger_report($pdo, false, $now + 10);
ledger_test($report['returned'] === 1 && $report['held'] === 3 && $report['backups_known'] === false, 'one returned account, three held, backups unknown');
ledger_test(!str_contains(json_encode($report), 'coreui.invalid') && !preg_match('~\b(5|8|9)\b~', json_encode(array_diff_key($report, ['returned'=>1,'held'=>1]))),
  'the report names nobody');
ledger_test((string)file_get_contents($file) === $before, 'the read-only report changes nothing');
// A preflight runs as root: reading a ledger nobody has locked yet creates no file the web app could not open.
mkdir($tmp . '/fresh', 0770);
copy($file, $tmp . '/fresh/ledger.json');
$freshBefore = scandir($tmp . '/fresh');
// The constant is fixed, so the fresh folder is read through the same functions as the real one.
$freshData = coreui_erasure_ledger_load($tmp . '/fresh');
ledger_test(count($freshData['entries']) === 3 && scandir($tmp . '/fresh') === $freshBefore, 'loading creates nothing');
rename($tmp . '/ledger/ledger.lock', $tmp . '/lock.kept');
coreui_erasure_ledger_report($pdo, false, $now + 10);
ledger_test(!file_exists($tmp . '/ledger/ledger.lock'), 'the read-only report creates no lock file');
rename($tmp . '/lock.kept', $tmp . '/ledger/ledger.lock');
ledger_test(coreui_erasure_ledger_returned($pdo, 0, 10) === [['uid'=>5,'created'=>$created]], 'the returned account, by number and creation time');
ledger_test(coreui_erasure_ledger_returned($pdo, 5, 10) === [], 'the cursor moves past it');
// Maintenance: 8 (gone, deleted at $now) has only a later backup and goes; 5 has come back and stays; 9 is
// pending and gone, so it is confirmed, but the list is older than its deletion plus margin and cannot judge it.
$writeList(['version'=>1,'updated_at'=>$now + 90000,'backups'=>[$now + 86400]]);
$report = coreui_erasure_ledger_report($pdo, true, $now + 90000);
$entries = $raw()['entries'];
ledger_test($report['returned'] === 1 && $report['held'] === 2 && count($entries) === 2, 'maintenance drops what no backup can hold');
ledger_test($entries[0]['uid'] === 5 && $entries[1] === ['uid'=>9,'created'=>$created,'deleted'=>$now + 88000,'pending'=>null],
  'a returned account is never dropped; a pending entry of a gone account is confirmed');
ledger_test($raw()['maintained_at'] === $now + 90000, 'maintenance is recorded');
// A newer list: the backup of $now + 86400 started before the deletion of 9 and still holds it.
$writeList(['version'=>1,'updated_at'=>$now + 95000,'backups'=>[$now + 86400, $now + 94000]]);
coreui_erasure_ledger_report($pdo, true, $now + 95000);
ledger_test(count($raw()['entries']) === 2, 'an older backup keeps the entry');
// That backup is pruned: only the returned account stays.
$writeList(['version'=>1,'updated_at'=>$now + 96000,'backups'=>[$now + 94000]]);
coreui_erasure_ledger_report($pdo, true, $now + 96000);
ledger_test(array_column($raw()['entries'], 'uid') === [5], 'without an older backup the entry goes, the returned one stays');
// Without a list nothing goes, not even an old entry.
file_put_contents($file, json_encode(['version'=>1,'maintained_at'=>0,'entries'=>[['uid'=>8,'created'=>'2026-01-01 00:00:00','deleted'=>1,'pending'=>null]]]));
unlink($tmp . '/backups.json');
coreui_erasure_ledger_report($pdo, true, $now + 99000);
ledger_test(count($raw()['entries']) === 1, 'without the backup list every entry stays');

// The hourly maintenance: only for an old file with entries that was not maintained within the hour.
file_put_contents($file, json_encode(['version'=>1,'maintained_at'=>time() - 7200,'entries'=>[['uid'=>8,'created'=>$created,'deleted'=>1,'pending'=>null]]]));
ledger_test(!coreui_erasure_ledger_schedule($pdo), 'a ledger written within the hour is not read');
touch($file, time() - 7200);
ledger_test(coreui_erasure_ledger_schedule($pdo), 'an old ledger with entries is maintained after the response');
file_put_contents($file, json_encode(['version'=>1,'maintained_at'=>time() - 60,'entries'=>[['uid'=>8,'created'=>$created,'deleted'=>1,'pending'=>null]]]));
touch($file, time() - 7200);
ledger_test(!coreui_erasure_ledger_schedule($pdo), 'maintained within the hour');
file_put_contents($file, json_encode(['version'=>1,'maintained_at'=>0,'entries'=>[]]));
touch($file, time() - 7200);
ledger_test(!coreui_erasure_ledger_schedule($pdo), 'an empty ledger needs nothing');
file_put_contents($file, 'broken');
touch($file, time() - 7200);
ledger_test(!coreui_erasure_ledger_schedule($pdo), 'a broken ledger never breaks a page');
ledger_test(str_contains((string)file_get_contents($root . '/api/helpers.php'), "coreui_erasure_ledger_schedule(stu_pdo());"), 'the scheduler is wired');

// --- 5. The owner deletes returned accounts again ---------------------------------------------------------
ledger_throws(static fn() => coreui_erasure_ledger_redelete($pdo, 2, 1, 'delete', '0'), 'owner_only', 'only the owner');
ledger_throws(static fn() => coreui_erasure_ledger_redelete($pdo, 2, 0, 'yes', '0'), 'redelete_confirmation_required', 'a confirmation');
foreach (['-1', '01', 'a', '1e3', 5] as $bad) {
  ledger_throws(static fn() => coreui_erasure_ledger_redelete($pdo, 2, 0, 'delete', $bad), 'invalid_redelete_cursor', 'cursor ' . json_encode($bad));
}
$pdo->exec("DELETE FROM stu_users");
$rows = [];
$entries = [];
for ($uid = 201; $uid <= 212; $uid++) {
  $rows[] = "($uid, 'r$uid@coreui.invalid', 4, '$created')";
  $entries[] = ['uid'=>$uid,'created'=>$created,'deleted'=>$now,'pending'=>null];
}
$pdo->exec('INSERT INTO stu_users (id, username, permission_level, created_at) VALUES ' . implode(', ', $rows));
file_put_contents($file, json_encode(['version'=>1,'maintained_at'=>0,'entries'=>$entries]));
$calls = [];
$fake = static function (PDO $pdo, int $actor, int $uid, string $when) use (&$calls, $now): array {
  $calls[] = $uid;
  if ($uid === 204) throw new RuntimeException('account_busy');
  if ($uid === 205) throw new RuntimeException('account_changed');
  if ($uid === 206) throw new RuntimeException('account_file_reference_invalid');
  $mark = coreui_erasure_ledger_mark($uid, $when, $now + 500);
  $pdo->prepare('DELETE FROM stu_users WHERE id = ?')->execute([$uid]);
  coreui_erasure_ledger_commit($mark);
  return ['ok'=>true];
};
$first = coreui_erasure_ledger_redelete($pdo, 2, 0, 'delete', '0', $fake);
ledger_test($first === ['deleted'=>7,'skipped'=>2,'failed'=>1,'next'=>'210','done'=>false], 'first batch: ' . json_encode($first));
ledger_test($GLOBALS['ledger_log'] === [['type'=>'erasure_ledger_redelete_failed','reason'=>'account_file_reference_invalid']], 'a failure is logged by category');
$second = coreui_erasure_ledger_redelete($pdo, 2, 0, 'delete', $first['next'], $fake);
ledger_test($second === ['deleted'=>2,'skipped'=>0,'failed'=>0,'next'=>'212','done'=>true], 'second batch: ' . json_encode($second));
ledger_test(coreui_erasure_ledger_report($pdo, false, $now + 600)['returned'] === 3, 'busy, changed and failed accounts are still reported');
ledger_test($raw()['entries'][0]['deleted'] === $now + 500, 'a repeated deletion is recorded with its new time');
$stop = static function () { throw new RuntimeException('erasure_ledger_unavailable'); };
ledger_throws(static fn() => coreui_erasure_ledger_redelete($pdo, 2, 0, 'delete', '0', $stop), 'erasure_ledger_unavailable', 'a ledger error stops the batch');

// --- 6. The real deletion on SQLite: delete, restore, delete again ---------------------------------------
require_once $root . '/api/account_delete.php';
$d = new class extends PDO {
  public function __construct() {
    parent::__construct('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $this->sqliteCreateFunction('NOW', static fn(): string => '2026-12-11 00:00:00');
    $this->exec("CREATE TABLE stu_users (id INTEGER PRIMARY KEY, username TEXT, permission_level INTEGER, root_entity_granted_by_user_id INTEGER, created_at TEXT)");
    $this->exec('CREATE TABLE stu_console_sessions (id TEXT, user_id INTEGER, archived_at TEXT)');
    $this->exec('CREATE TABLE stu_console_media (user_id INTEGER, rel_path TEXT)');
    $this->exec('CREATE TABLE stu_chat_media (uploader_user_id INTEGER, filename TEXT)');
    $this->exec('CREATE TABLE stu_admin_audit (id INTEGER PRIMARY KEY, actor_user_id INTEGER, action_name TEXT, target_type TEXT, target_id TEXT, detail_json TEXT)');
    $this->exec('CREATE TABLE stu_account_file_erasures (id TEXT PRIMARY KEY, subject_id INTEGER, manifest_json TEXT, attempts INTEGER DEFAULT 0, next_attempt_ts INTEGER DEFAULT 0, last_error TEXT)');
  }
  public function prepare(string $sql, array $options = []): PDOStatement|false {
    return parent::prepare(str_replace(' FOR UPDATE', '', $sql), $options);
  }
};
$restore = static function (string $when) use ($d): void {
  $d->prepare("INSERT INTO stu_users (id, username, permission_level, created_at) VALUES (51, 'restored@coreui.invalid', 4, ?)")->execute([$when]);
  $d->exec("INSERT INTO stu_console_media VALUES (51, 'var/console_media/restored.pdf')");
};
file_put_contents($file, json_encode(['version'=>1,'maintained_at'=>0,'entries'=>[]]));
$GLOBALS['ledger_log'] = [];
$restore('2026-02-02 02:02:02');
$gone = coreui_account_delete($d, 51);
ledger_test(!isset($gone['ledger']) && $gone['files_queued'] === true, 'the deletion result does not carry the ledger mark');
$first = $raw()['entries'];
ledger_test(count($first) === 1 && $first[0]['uid'] === 51 && $first[0]['created'] === '2026-02-02 02:02:02' && is_int($first[0]['deleted'])
  && $first[0]['pending'] === null && coreui_erasure_ledger_open() === [], 'a committed deletion is on the ledger, confirmed');
ledger_test(!str_contains((string)file_get_contents($file), 'restored@'), 'no name on the ledger');
// The database comes back from a backup: account 51 is there again.
$restore('2026-02-02 02:02:02');
ledger_test(coreui_erasure_ledger_report($d, false, time())['returned'] === 1, 'the restored account is found');
$again = coreui_erasure_ledger_redelete($d, 2, 0, 'delete', '0');
ledger_test($again === ['deleted'=>1,'skipped'=>0,'failed'=>0,'next'=>'51','done'=>true], 'deleted again: ' . json_encode($again));
ledger_test((int)$d->query('SELECT COUNT(*) FROM stu_users WHERE id=51')->fetchColumn() === 0
  && (int)$d->query('SELECT COUNT(*) FROM stu_console_media WHERE user_id=51')->fetchColumn() === 0, 'the account and its data are gone again');
$audit = $d->query("SELECT actor_user_id, target_type, target_id, detail_json FROM stu_admin_audit WHERE action_name='user_delete_again'")->fetchAll(PDO::FETCH_ASSOC);
ledger_test($audit === [['actor_user_id'=>2,'target_type'=>'user','target_id'=>'51','detail_json'=>'{"permission_level":4,"reason":"restored"}']],
  'one audit entry with number and role only');
ledger_test((int)$d->query('SELECT COUNT(*) FROM stu_account_file_erasures WHERE subject_id=51')->fetchColumn() === 2, 'the files go to the file erasure again');
ledger_test(count($raw()['entries']) === 1 && $raw()['entries'][0]['pending'] === null && coreui_erasure_ledger_report($d, false, time())['returned'] === 0,
  'one entry, confirmed, nothing returned');
// A new account that got the same number is not the deleted one.
$restore('2026-03-03 03:03:03');
ledger_test(coreui_erasure_ledger_report($d, false, time())['returned'] === 0, 'another account with the same number is left alone');
ledger_throws(static fn() => coreui_erasure_ledger_redelete_one($d, 2, 51, '2026-02-02 02:02:02'), 'account_changed', 'the repeated deletion checks the creation time');
ledger_test((int)$d->query('SELECT COUNT(*) FROM stu_users WHERE id=51')->fetchColumn() === 1 && !$d->inTransaction(), 'the other account stays');
$d->exec('DELETE FROM stu_users WHERE id=51');
$d->exec('DELETE FROM stu_console_media WHERE user_id=51');
// The audit entry fails: everything is rolled back, the first deletion still stands on the ledger.
$restore('2026-02-02 02:02:02');
$standing = $raw()['entries'][0];
$d->exec("CREATE TRIGGER refuse_audit BEFORE INSERT ON stu_admin_audit BEGIN SELECT RAISE(ABORT,'fixture audit failure'); END");
$failed = coreui_erasure_ledger_redelete($d, 2, 0, 'delete', '0');
ledger_test($failed === ['deleted'=>0,'skipped'=>0,'failed'=>1,'next'=>'51','done'=>true], 'a failing account: ' . json_encode($failed));
ledger_test($GLOBALS['ledger_log'] === [['type'=>'erasure_ledger_redelete_failed','reason'=>'database']], 'logged as a database failure, nothing more');
ledger_test((int)$d->query('SELECT COUNT(*) FROM stu_users WHERE id=51')->fetchColumn() === 1 && $raw()['entries'] === [$standing]
  && coreui_erasure_ledger_open() === [], 'rolled back; the ledger keeps the earlier deletion, nothing pending');
$d->exec('DROP TRIGGER refuse_audit');
// Without the ledger nothing is deleted.
rename($tmp . '/ledger', $tmp . '/away');
ledger_throws(static fn() => coreui_account_delete($d, 51), 'erasure_ledger_unavailable', 'no deletion without the ledger');
ledger_test((int)$d->query('SELECT COUNT(*) FROM stu_users WHERE id=51')->fetchColumn() === 1
  && (int)$d->query('SELECT COUNT(*) FROM stu_account_file_erasures WHERE subject_id=51')->fetchColumn() === 2, 'the refused deletion changed nothing');
rename($tmp . '/away', $tmp . '/ledger');

// --- 7. Every deletion path settles the ledger; every test uses a temporary ledger ------------------------
$read = static fn(string $f): string => (string)file_get_contents($root . '/' . $f);
$body = static function (string $source, string $fn): string {
  return preg_match('~^function ' . preg_quote($fn, '~') . '\(.*?^}~ms', $source, $m) === 1 ? $m[0] : '';
};
$deleteSrc = $read('api/account_delete.php');
$tx = $body($deleteSrc, 'coreui_account_delete_tx');
ledger_test(preg_match("~coreui_account_file_erasure_request\(\\\$pdo,\\\$uid,\\\$result\);\s*//[^\n]*\n\s*\\\$result\['ledger'\] = coreui_erasure_ledger_mark\(\\\$uid, \(string\)\(\\\$user\['created_at'\] \?\? ''\), time\(\)\);\s*return \\\$result;~", $tx) === 1,
  'the ledger mark is the last step of the deletion transaction');
ledger_test(str_contains($tx, "SELECT id, username, permission_level, created_at FROM stu_users WHERE id = ? LIMIT 1 FOR UPDATE"), 'the creation time is read under the lock');
ledger_test(str_contains($body($deleteSrc, 'coreui_account_delete_files'), "coreui_erasure_ledger_commit(\$result['ledger'] ?? null);"), 'the committed result confirms the entry');
foreach ([['api/account_delete.php', 'coreui_account_delete'], ['api/account_self_delete.php', 'coreui_account_self_delete'],
    ['api/guest_retention.php', 'coreui_guest_retention_delete'], ['api/account_erasure_ledger.php', 'coreui_erasure_ledger_redelete_one']] as [$f, $fn]) {
  $src = $body($read($f), $fn);
  ledger_test(preg_match('~if \(\$pdo->inTransaction\(\)\) \$pdo->rollBack\(\);\s*coreui_erasure_ledger_rollback\(\);\s*throw \$e;~', $src) === 1
    && str_contains($src, '$pdo->commit();') && str_contains($src, 'return coreui_account_delete_files('), $fn . ' settles the ledger on commit and rollback');
}
ledger_test(str_contains($read('compose.yaml'), '- ./var/account-erasure:/var/www/coreui/var/account-erasure')
  && str_contains($read('scripts/install.sh'), '"$PROJECT_ROOT/var/account-erasure" \\')
  && str_contains($read('scripts/install-native.sh'), '"$PROJECT_ROOT/var/account-erasure" \\')
  && str_contains($read('scripts/stack.sh'), 'local ledger_dir="$PROJECT_ROOT/var/account-erasure"'),
  'the ledger folder is created by both installers and the stack, and writable in the PHP container');
ledger_test(coreui_erasure_ledger_dir() !== $root . '/var/account-erasure' && str_ends_with((string)(new ReflectionFunction('coreui_erasure_ledger_dir'))->getFileName(), 'api/account_erasure_ledger.php')
  && str_contains($read('api/account_erasure_ledger.php'), "dirname(__DIR__) . '/var/account-erasure'")
  && str_contains($read('api/account_erasure_ledger.php'), "dirname(__DIR__) . '/var/update/backups.json'"), 'the installation paths, overridden only by a test');
$callers = 0;
foreach (array_merge(glob($root . '/scripts/*.php') ?: [], glob($root . '/tests/*.php') ?: []) as $test) {
  $src = (string)file_get_contents($test);
  if (basename($test) === 'account-erasure-ledger-selftest.php') continue;
  if (!preg_match('~coreui_account_delete(_tx)?\(|coreui_account_self_delete(_tx)?\(|coreui_guest_retention_(run|delete|delete_tx)\(|coreui_erasure_ledger_(redelete|mark)~', $src)) continue;
  $callers++;
  ledger_test(str_contains($src, "require_once \$root . '/scripts/lib/erasure-ledger-test-dir.php';"), basename($test) . ' uses a temporary ledger');
}
ledger_test($callers >= 5, 'the deletion tests were found (' . $callers . ')');

// --- 8. MariaDB (api/config.local.php, or COREUI_SELFTEST_DB=1): delete, restore, delete again, rolled back --
$dbNote = 'no database here';
if (is_file($root . '/api/config.local.php') || getenv('COREUI_SELFTEST_DB') === '1') {
  require_once $root . '/api/db.php';
  $db = stu_pdo();
  file_put_contents($file, json_encode(['version'=>1,'maintained_at'=>0,'entries'=>[]]));
  $db->beginTransaction();
  try {
    $uid = random_int(1500000000, 1900000000);
    $tag = bin2hex(random_bytes(5));
    $db->prepare('INSERT INTO stu_users (id,username,password_hash,is_guest,permission_level,created_at) VALUES (?,?,NULL,0,4,NOW())')
      ->execute([$uid, "ledger-{$tag}@coreui.invalid"]);
    $st = $db->prepare('SELECT created_at FROM stu_users WHERE id=?');
    $st->execute([$uid]);
    $when = (string)$st->fetchColumn();
    $db->exec('SAVEPOINT ledger_before_delete');
    $result = coreui_account_delete_tx($db, $uid);
    ledger_test($result['ledger'] === ['uid'=>$uid,'created'=>$when], 'MariaDB: the mark names the account and its creation time');
    coreui_erasure_ledger_commit($result['ledger']);
    ledger_test(coreui_erasure_ledger_report($db, false, time())['returned'] === 0, 'MariaDB: deleted, nothing returned');
    // The restore: back to before the deletion.
    $db->exec('ROLLBACK TO SAVEPOINT ledger_before_delete');
    ledger_test(coreui_erasure_ledger_report($db, false, time())['returned'] === 1
      && coreui_erasure_ledger_returned($db, $uid - 1, 10) === [['uid'=>$uid,'created'=>$when]], 'MariaDB: the restored account is found by its creation time');
    $again = coreui_erasure_ledger_redelete_one_tx($db, 2, $uid, $when);
    coreui_erasure_ledger_commit($again['ledger']);
    $st = $db->prepare("SELECT detail_json FROM stu_admin_audit WHERE action_name='user_delete_again' AND target_id=?");
    $st->execute([(string)$uid]);
    ledger_test(json_decode((string)$st->fetchColumn(), true) === ['permission_level'=>4,'reason'=>'restored'], 'MariaDB: audit entry with role only');
    ledger_test(coreui_erasure_ledger_report($db, false, time())['returned'] === 0 && $db->inTransaction(), 'MariaDB: deleted again, no implicit commit');
  } finally {
    if ($db->inTransaction()) $db->rollBack();
    coreui_erasure_ledger_rollback();
  }
  $dbNote = 'MariaDB delete, restore and delete again rolled back';
}

echo "CoreAI account erasure ledger: number, creation and deletion time only, commit and rollback, fail-closed, read-only report, backup list, returned accounts, maintenance, repeated deletion on a real deletion and every caller verified ({$dbNote})\n";
