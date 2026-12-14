<?php
declare(strict_types=1);
// CoreAI 0.9.8 (#453): leftovers of deleted accounts, reported as counts and removed by the owner.
//   php scripts/account-orphans-selftest.php
// Offline: the columns come from the data map (account numbers only, never character ids, kept or expiring
// rows); Admin Core asks only the owner, the clean-up needs a confirmation and the CSRF token, and PHP never
// deletes a file itself. On SQLite in memory: folders and log entries of missing accounts are found (not of
// existing ones, Mara, other names or links), the report holds no account number, the batches move a cursor
// to the end, an account with running work is skipped, one with an unknown file reference fails alone, a
// database error rolls the whole batch back, and every batch leaves one audit entry with counts only.
// The clean-up on a real database (a full account, rolled back) is in scripts/account-data-map-selftest.php.
if (PHP_SAPI !== 'cli') exit(1);
$root = dirname(__DIR__);
$GLOBALS['orphan_log'] = [];
function stu__log_error(array $entry): void { $GLOBALS['orphan_log'][] = $entry; }
require_once $root . '/api/config.php';
require_once $root . '/api/helpers.php';
require_once $root . '/api/account_orphans.php';

function orphan_test(bool $ok, string $why): void {
  if (!$ok) { fwrite(STDERR, "Account orphans FAIL: {$why}\n"); exit(1); }
}
$read = static fn(string $f): string => (string)file_get_contents($root . '/' . $f);
$body = static function (string $source, string $fn): string {
  if (preg_match('~^function ' . preg_quote($fn, '~') . '\(.*?^}~ms', $source, $m) !== 1) return '';
  return $m[0];
};

// --- 1. The columns, from the data map ------------------------------------------------------------------
$columns = array_map(static fn(array $c): string => $c[0] . '.' . $c[1], coreui_account_orphan_columns());
foreach (['stu_chat_messages.user_id', 'stu_console_sessions.user_id', 'stu_ember_browse_jobs.recipient_uid', 'stu_ember_browse_jobs.trigger_user_id',
    'stu_users.root_entity_granted_by_user_id', 'stu_user_policies.updated_by', 'stu_user_model_access.granted_by', 'stu_profile_photos.reviewed_by_user_id',
    'stu_mail_messages.sender_user_id', 'stu_chat_media.uploader_user_id', 'stu_alliances.created_by_user_id', 'stu_chat_mutes.muted_by_user_id',
    'stu_usernames.user_id', 'ember_memories.user_id'] as $want) {
  orphan_test(in_array($want, $columns, true), "the scan covers {$want}");
}
foreach (['stu_users.id', 'stu_account_file_erasures.subject_id', 'stu_admin_audit.actor_user_id', 'stu_admin_audit.target_id', 'stu_chat_mutes.character_id',
    'stu_alliances.created_by_character_id', 'stu_abuse_counters.user_id'] as $never) {
  orphan_test(!in_array($never, $columns, true), "the scan leaves out {$never}");
}
$expected = 0;
foreach (coreui_account_data_map() as $table => $entry) {
  if (!in_array($entry['delete'], ['account', 'cascade', 'explicit', 'chat', 'unlinked'], true)) continue;
  foreach ($entry['link'] as $column) {
    if ($table === 'stu_users' && $column === 'id') continue;
    if (preg_match('~^(user_id|recipient_uid|trigger_user_id|actor_user_id|sender_user_id|uploader_user_id|granted_by|updated_by|[a-z_]+_by_user_id)$~', $column) === 1) $expected++;
  }
}
orphan_test(count($columns) === $expected && count($columns) === count(array_unique($columns)), 'every account column of the data map once: ' . count($columns));

// --- 2. Wiring ------------------------------------------------------------------------------------------
$module = $read('api/account_orphans.php');
orphan_test(preg_match('~(?<!->)\b(unlink|rmdir|rename|exec|shell_exec|system|passthru|proc_open|popen|file_put_contents|fopen|mkdir|chmod|touch|symlink)\s*\(~', $module) !== 1,
  'PHP never changes a file or folder: files go through the erasure queue');
$clean = $body($module, 'coreui_account_orphans_clean');
$cleanTx = $body($module, 'coreui_account_orphan_clean_tx');
orphan_test($clean !== '' && strpos($clean, "throw new RuntimeException('owner_only')") < strpos($clean, "throw new RuntimeException('orphan_cleanup_confirmation_required')")
  && strpos($clean, "throw new RuntimeException('orphan_cleanup_confirmation_required')") < strpos($clean, '$pdo->beginTransaction()')
  && strpos($clean, "if (\$confirm !== 'clean')") !== false && strpos($clean, '$pdo->beginTransaction()') < strpos($clean, "'account_orphans_clean'")
  && strpos($clean, "'account_orphans_clean'") < strpos($clean, '$pdo->commit()'),
  'clean-up: owner, then confirmation, then one transaction with its audit entry');
orphan_test(strpos($clean, 'catch (PDOException $e)') !== false && strpos($clean, 'catch (PDOException $e)') < strpos($clean, 'catch (RuntimeException $e)'),
  'a database error is never taken for a skipped account (PDOException before RuntimeException)');
$lockAt = strpos($cleanTx, "\$lock = \$pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite' ? '' : ' FOR UPDATE';");
orphan_test(str_contains($cleanTx, "\$st = \$pdo->prepare('SELECT id FROM stu_users WHERE id = ? LIMIT 1' . \$lock);"), 'the account row is read under a lock on MariaDB');
$busyAt = strpos($cleanTx, 'coreui_account_delete_busy($pdo, $uid)');
$contentsAt = strpos($cleanTx, 'coreui_account_delete_contents_tx($pdo, $uid)');
$filesAt = strpos($cleanTx, 'coreui_account_file_erasure_request($pdo, $uid, $parts)');
orphan_test($lockAt !== false && $busyAt !== false && $contentsAt !== false && $filesAt !== false && $lockAt < $busyAt && $busyAt < $contentsAt && $contentsAt < $filesAt
  && str_contains($cleanTx, "throw new RuntimeException('account_exists')"), 'one account: absent under a lock, not busy, then contents, then the file request');
$accountDelete = $read('api/account_delete.php');
$accountTx = $body($accountDelete, 'coreui_account_delete_tx');
orphan_test(str_contains($accountTx, '$parts = coreui_account_delete_contents_tx($pdo, $uid);') && substr_count($accountDelete, 'function coreui_account_delete_contents_tx(') === 1,
  'the account deletion and the clean-up share one removal');
$admin = $read('api/admin.php');
$get = substr($admin, (int)strpos($admin, "if (\$action === 'account_orphans') {"), 400);
$post = substr($admin, (int)strpos($admin, "if (\$action === 'account_orphans_clean') {"), 700);
orphan_test(str_contains($get, "if (\$actorLevel !== 0) stu_json(['ok'=>false,'error'=>'owner_only'],403);")
  && strpos($get, 'owner_only') < strpos($get, 'coreui_account_orphans_report('), 'the report is for the owner only');
orphan_test(strpos($admin, 'stu_require_csrf();') < strpos($admin, "if (\$action === 'account_orphans_clean') {")
  && str_contains($post, "coreui_account_orphans_clean(\$pdo,\$actorId,\$actorLevel,\$body['confirm'] ?? null,\$body['after'] ?? null,dirname(__DIR__))")
  && str_contains($post, "'orphan_cleanup_failed'"), 'the clean-up is a POST with the CSRF token; unknown errors stay generic');
$js = $read('js/admin.js');
$jsClean = substr($js, (int)strpos($js, 'function cleanAccountOrphans()'), 1800);
orphan_test(strpos($jsClean, 'window.confirm(') !== false && strpos($jsClean, 'window.confirm(') < strpos($jsClean, "post('account_orphans_clean'")
  && str_contains($jsClean, "{ confirm: 'clean', after: after }") && str_contains($jsClean, 'rounds < 1000'),
  'the page asks before it cleans and stops after a bounded number of rounds');
$html = $read('admin/index.html');
orphan_test(str_contains($html, '<section class="settings-panel cfg-card wide" id="accountOrphansCard" hidden>')
  && str_contains($html, '<button class="settings-action" id="cleanAccountOrphans" type="button" disabled>RESTE ENTFERNEN</button>')
  && str_contains($js, "document.getElementById('accountOrphansCard').hidden = actorLevel !== 0;"), 'the card is hidden until the owner is known');
orphan_test(str_contains($read('js/coreui-ui-lang-en.js'), "'RESTE ENTFERNEN': 'REMOVE LEFTOVERS',"), 'the card in English');

if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
  echo "CoreAI account orphans: columns from the data map, owner only, confirmation, no file access in PHP OK; SQLite not installed, store tests skipped\n";
  exit(0);
}

// --- 3. SQLite: finding leftovers -----------------------------------------------------------------------
$schema = static function (): PDO {
  $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
  $pdo->sqliteCreateFunction('NOW', static fn(): string => gmdate('Y-m-d H:i:s'), 0);
  $pdo->exec('CREATE TABLE stu_users (id INTEGER PRIMARY KEY, username TEXT, permission_level INTEGER, root_entity_granted_by_user_id INTEGER)');
  $pdo->exec('CREATE TABLE stu_console_sessions (id TEXT PRIMARY KEY, user_id INTEGER, archived_at TEXT)');
  $pdo->exec('CREATE TABLE stu_kv (user_id INTEGER, k TEXT, value TEXT)');
  $pdo->exec('CREATE TABLE stu_chat_messages (id INTEGER PRIMARY KEY, user_id INTEGER, body TEXT)');
  $pdo->exec('CREATE TABLE stu_console_media (user_id INTEGER, rel_path TEXT)');
  $pdo->exec('CREATE TABLE stu_ember_browse_jobs (id INTEGER PRIMARY KEY, recipient_uid INTEGER, trigger_user_id INTEGER, status TEXT)');
  $pdo->exec('CREATE TABLE stu_user_policies (user_id INTEGER, updated_by INTEGER)');
  $pdo->exec('CREATE TABLE stu_admin_audit (id INTEGER PRIMARY KEY, actor_user_id INTEGER, action_name TEXT, target_type TEXT, target_id TEXT, detail_json TEXT)');
  $pdo->exec('CREATE TABLE stu_account_file_erasures (id TEXT PRIMARY KEY, subject_id INTEGER, manifest_json TEXT, requested_at TEXT, '
    . 'attempts INTEGER DEFAULT 0, next_attempt_ts INTEGER DEFAULT 0, last_error TEXT)');
  return $pdo;
};
$count = static function (PDO $pdo, string $sql, array $params = []): int {
  $st = $pdo->prepare($sql);
  $st->execute($params);
  return (int)$st->fetchColumn();
};
$pdo = $schema();
$pdo->exec("INSERT INTO stu_users (id, username, permission_level) VALUES (7, 'here@coreui.invalid', 4), (8, 'owner@coreui.invalid', 0)");
// Account 5 and 9 are gone; 7 exists; 1 is Mara, never a leftover, even where her account row is missing.
$pdo->exec("INSERT INTO stu_chat_messages (user_id, body) VALUES (5, 'gone-a'), (5, 'gone-b'), (7, 'here'), (1, 'mara'), (0, 'system')");
$pdo->exec("INSERT INTO stu_kv (user_id, k, value) VALUES (9, 'k', 'gone'), (7, 'k', 'here')");
$pdo->exec("UPDATE stu_users SET root_entity_granted_by_user_id = 5 WHERE id = 7");
$pdo->exec("INSERT INTO stu_admin_audit (actor_user_id, action_name, target_type, target_id, detail_json) VALUES "
  . "(8, 'user_identity', 'user', '5', '{\"username\":\"gone@coreui.invalid\",\"new_level\":4}'), "
  . "(8, 'user_delete', 'user', '5', '{\"permission_level\":4}'), "
  . "(8, 'user_identity', 'user', '7', '{\"username\":\"here@coreui.invalid\"}'), "
  . "(8, 'user_identity', 'user', 'abc', '{\"username\":\"x@coreui.invalid\"}'), "
  . "(8, 'settings', 'app_settings', '12', '{\"username\":\"x@coreui.invalid\"}'), "
  . "(8, 'user_identity', 'account', '11', '{\"display_name\":\"Lena\"}'), "
  . "(8, 'user_identity', 'user', '1', '{\"display_name\":\"Mara\"}')");
orphan_test(coreui_account_orphan_column_ids($pdo, 'stu_chat_messages', 'user_id', 0, 0) === [5 => 2], 'messages of a missing account, not of existing ones, Mara or 0');
orphan_test(coreui_account_orphan_column_ids($pdo, 'stu_users', 'root_entity_granted_by_user_id', 0, 0) === [5 => 1], 'a link of an existing account to a missing one');
orphan_test(coreui_account_orphan_column_ids($pdo, 'stu_no_such_table', 'user_id', 0, 0) === [], 'a table an installation does not have is nothing to find');
orphan_test(coreui_account_orphan_audit_ids($pdo, 0) === [5 => 1, 11 => 1], 'log entries with names about missing accounts only: '
  . json_encode(coreui_account_orphan_audit_ids($pdo, 0)));
orphan_test(coreui_account_orphan_audit_ids($pdo, 5) === [11 => 1], 'the log scan respects the cursor');

$tmp = sys_get_temp_dir() . '/coreai-orphans-' . bin2hex(random_bytes(4));
foreach (['var/console_media/archives/5', 'var/console_media/archives/7', 'var/console_media/archives/13', 'var/console_media/archives/notes',
    'var/voice_cache/5', 'var/voice_cache/preview', 'var/voice_cache/1', 'elsewhere/21'] as $dir) mkdir($tmp . '/' . $dir, 0700, true);
touch($tmp . '/var/console_media/archives/15');
symlink($tmp . '/elsewhere/21', $tmp . '/var/voice_cache/21');
$pdo->exec("INSERT INTO stu_account_file_erasures (id, subject_id, manifest_json) VALUES ('" . str_repeat('a', 32) . "', 13, '{}')");
try {
  orphan_test(coreui_account_orphan_folder_ids($pdo, $tmp, 0) === [5 => 2],
    'folders of missing accounts without a waiting request (not existing, queued, Mara, files, links or other names): '
    . json_encode(coreui_account_orphan_folder_ids($pdo, $tmp, 0)));
  $report = coreui_account_orphans_report($pdo, $tmp);
  orphan_test($report['accounts'] === 3 && $report['rows'] === 4 && $report['tables'] === 3 && $report['audit_entries'] === 2
    && $report['folders'] === 2, 'the report counts accounts, rows, tables, log entries and folders: ' . json_encode($report));
  unset($report['checked_at']);
  orphan_test(array_keys($report) === ['accounts', 'rows', 'tables', 'audit_entries', 'folders'], 'the report holds counts only');
  orphan_test(coreui_account_orphan_next_ids($pdo, $tmp, 0, 10) === [5, 9, 11] && coreui_account_orphan_next_ids($pdo, $tmp, 5, 1) === [9],
    'the next missing accounts in order above the cursor');
} finally {
  unlink($tmp . '/var/voice_cache/21');
  unlink($tmp . '/var/console_media/archives/15');
  foreach (['var/console_media/archives/5', 'var/console_media/archives/7', 'var/console_media/archives/13', 'var/console_media/archives/notes',
      'var/voice_cache/5', 'var/voice_cache/preview', 'var/voice_cache/1', 'elsewhere/21', 'var/console_media/archives', 'var/console_media',
      'var/voice_cache', 'var', 'elsewhere'] as $dir) @rmdir($tmp . '/' . $dir);
  @rmdir($tmp);
}

// --- 4. SQLite: the owner's clean-up --------------------------------------------------------------------
$refused = static function (callable $fn): string {
  try { $fn(); return ''; } catch (RuntimeException $e) { return $e->getMessage(); }
};
$empty = $schema();
orphan_test($refused(fn() => coreui_account_orphans_clean($empty, 8, 1, 'clean', '0', '/nonexistent')) === 'owner_only'
  && $refused(fn() => coreui_account_orphans_clean($empty, 0, 0, 'clean', '0', '/nonexistent')) === 'owner_only', 'only the owner cleans up');
foreach ([null, '', 'apply', 'CLEAN', true] as $confirm) {
  orphan_test($refused(fn() => coreui_account_orphans_clean($empty, 8, 0, $confirm, '0', '/nonexistent')) === 'orphan_cleanup_confirmation_required',
    'no clean-up without the confirmation: ' . json_encode($confirm));
}
foreach (['-1', '01', '1.5', 'abc', '99999999999999999999', [], 1.5] as $cursor) {
  orphan_test($refused(fn() => coreui_account_orphans_clean($empty, 8, 0, 'clean', $cursor, '/nonexistent')) === 'invalid_orphan_cursor',
    'a broken cursor is refused: ' . json_encode($cursor));
}
$noQueue = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
orphan_test($refused(fn() => coreui_account_orphans_clean($noQueue, 8, 0, 'clean', '0', '/nonexistent')) === 'account_file_erasure_migration_required',
  'without migration 070 nothing is removed');

$pdo = $schema();
$pdo->exec("INSERT INTO stu_users (id, username, permission_level) VALUES (1, 'mara', 0), (8, 'owner@coreui.invalid', 0), (100, 'here@coreui.invalid', 4)");
$st = $pdo->prepare('INSERT INTO stu_chat_messages (user_id, body) VALUES (?, ?)');
foreach (range(201, 212) as $id) $st->execute([$id, "gone-{$id}"]);
$st->execute([100, 'here']);
$pdo->exec("INSERT INTO stu_kv (user_id, k, value) VALUES (203, 'k', 'gone'), (100, 'k', 'here')");
$pdo->exec("INSERT INTO stu_user_policies (user_id, updated_by) VALUES (100, 204)");
$pdo->exec("INSERT INTO stu_console_media (user_id, rel_path) VALUES (205, 'var/console_media/u205.png'), (206, '/etc/passwd')");
$pdo->exec("INSERT INTO stu_ember_browse_jobs (recipient_uid, trigger_user_id, status) VALUES (207, NULL, 'running')");
$pdo->exec("INSERT INTO stu_admin_audit (actor_user_id, action_name, target_type, target_id, detail_json) VALUES "
  . "(8, 'user_identity', 'user', '208', '{\"username\":\"gone@coreui.invalid\",\"new_level\":4}')");
$first = coreui_account_orphans_clean($pdo, 8, 0, 'clean', '0', '/nonexistent');
orphan_test($first === ['cleaned' => 8, 'skipped' => 1, 'failed' => 1, 'next' => '210', 'done' => false], 'the first batch: ' . json_encode($first));
orphan_test($count($pdo, 'SELECT COUNT(*) FROM stu_chat_messages WHERE user_id BETWEEN 201 AND 210 AND user_id NOT IN (206, 207)') === 0
  && $count($pdo, 'SELECT COUNT(*) FROM stu_kv WHERE user_id = 203') === 0
  && $count($pdo, 'SELECT COUNT(*) FROM stu_user_policies WHERE user_id = 100 AND updated_by IS NULL') === 1, 'the batch removed and unlinked the leftovers');
orphan_test($count($pdo, 'SELECT COUNT(*) FROM stu_chat_messages WHERE user_id = 207') === 1
  && $count($pdo, "SELECT COUNT(*) FROM stu_ember_browse_jobs WHERE recipient_uid = 207 AND status = 'running'") === 1, 'running work: the account is skipped and left as it is');
orphan_test($count($pdo, 'SELECT COUNT(*) FROM stu_chat_messages WHERE user_id = 206') === 1
  && $count($pdo, 'SELECT COUNT(*) FROM stu_console_media WHERE user_id = 206') === 1
  && $count($pdo, 'SELECT COUNT(*) FROM stu_account_file_erasures WHERE subject_id = 206') === 0,
  'an unknown file reference: that account alone stays, without a request');
orphan_test($count($pdo, "SELECT COUNT(*) FROM stu_admin_audit WHERE target_id = '208' AND detail_json = '{\"new_level\":4}'") === 1,
  'the log entry about a missing account keeps its numbers without the name');
orphan_test($count($pdo, 'SELECT COUNT(*) FROM stu_account_file_erasures') === 8
  && $count($pdo, 'SELECT COUNT(*) FROM stu_account_file_erasures WHERE subject_id = 205') === 1
  && str_contains((string)$pdo->query('SELECT manifest_json FROM stu_account_file_erasures WHERE subject_id = 205')->fetchColumn(), '"space":"media","path":"u205.png"'),
  'every cleaned account hands its files and folders to the erasure queue');
orphan_test($count($pdo, 'SELECT COUNT(*) FROM stu_chat_messages WHERE user_id = 100') === 1 && $count($pdo, 'SELECT COUNT(*) FROM stu_kv WHERE user_id = 100') === 1,
  'an existing account is untouched');
$audit = $pdo->query("SELECT actor_user_id, target_type, target_id, detail_json FROM stu_admin_audit WHERE action_name = 'account_orphans_clean'")->fetchAll(PDO::FETCH_ASSOC);
orphan_test(count($audit) === 1 && (int)$audit[0]['actor_user_id'] === 8 && $audit[0]['target_type'] === 'system' && $audit[0]['target_id'] === 'account_orphans'
  && $audit[0]['detail_json'] === '{"cleaned":8,"skipped":1,"failed":1}', 'one audit entry per batch with counts only: ' . json_encode($audit));
orphan_test(count($GLOBALS['orphan_log']) === 1 && $GLOBALS['orphan_log'][0] === ['type' => 'account_orphan_clean_failed', 'reason' => 'account_file_reference_invalid'],
  'the failure is logged without account number or path: ' . json_encode($GLOBALS['orphan_log']));
$second = coreui_account_orphans_clean($pdo, 8, 0, 'clean', $first['next'], '/nonexistent');
orphan_test($second === ['cleaned' => 2, 'skipped' => 0, 'failed' => 0, 'next' => '212', 'done' => true], 'the last batch: ' . json_encode($second));
$third = coreui_account_orphans_clean($pdo, 8, 0, 'clean', '212', '/nonexistent');
orphan_test($third === ['cleaned' => 0, 'skipped' => 0, 'failed' => 0, 'next' => '212', 'done' => true]
  && $count($pdo, "SELECT COUNT(*) FROM stu_admin_audit WHERE action_name = 'account_orphans_clean'") === 2, 'nothing left: no batch, no entry');
$left = coreui_account_orphans_report($pdo, '/nonexistent');
orphan_test($left['accounts'] === 2 && $left['rows'] === 4 && $left['tables'] === 3, 'only the skipped and the failed account are still reported: ' . json_encode($left));

// A database error inside a batch rolls back the whole batch and its entry.
$pdo = $schema();
$pdo->exec("INSERT INTO stu_users (id, username, permission_level) VALUES (8, 'owner@coreui.invalid', 0)");
$pdo->exec("INSERT INTO stu_chat_messages (user_id, body) VALUES (301, 'gone'), (302, 'gone')");
$pdo->exec("INSERT INTO stu_kv (user_id, k, value) VALUES (302, 'k', 'gone')");
$pdo->exec("CREATE TRIGGER kv_refuses BEFORE DELETE ON stu_kv WHEN OLD.user_id = 302 BEGIN SELECT RAISE(ABORT, 'refused'); END");
orphan_test($refused(fn() => coreui_account_orphans_clean($pdo, 8, 0, 'clean', '0', '/nonexistent')) === 'orphan_cleanup_failed'
  && !$pdo->inTransaction(), 'a database error fails the batch');
orphan_test($count($pdo, 'SELECT COUNT(*) FROM stu_chat_messages') === 2 && $count($pdo, 'SELECT COUNT(*) FROM stu_account_file_erasures') === 0
  && $count($pdo, "SELECT COUNT(*) FROM stu_admin_audit WHERE action_name = 'account_orphans_clean'") === 0,
  'the whole batch is rolled back, also the account cleaned before the error, and no entry is written');

echo "CoreAI account orphans: columns from the data map, owner only with confirmation and CSRF, no file access in PHP; on SQLite: leftovers, "
  . "log entries and folders of missing accounts found and counted without account numbers, batches to the end, running work skipped, "
  . "a broken file reference alone, a database error rolls the batch back, one audit entry with counts per batch OK\n";
