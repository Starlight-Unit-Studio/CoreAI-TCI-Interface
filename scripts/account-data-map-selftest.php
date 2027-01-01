<?php
declare(strict_types=1);
// CoreAI 0.9.0 (#453): every table of the schema against the account data map, the copy (export)
// and the account deletion.
// Offline: every table of every migration (and those PHP creates at run time) is in
// api/account_data_map.php with every column that points at an account; what the map says about
// deletion matches the foreign keys and api/account_delete.php; the copy runs every query against a
// recording database and never selects a secret; the deletion log entry keeps no name.
// With a database (api/config.local.php, or COREUI_SELFTEST_DB=1 with COREUI_DB_* set): an account
// with a row in every table it can own, next to another account, is copied and deleted inside a
// transaction that is rolled back. The copy holds every own section and nothing of the other
// account or any secret; after the deletion no row points at the account, the other account is
// untouched, and the administration log keeps its entries without names.
// 0.9.8 (#453): the same account deleted the way versions before 0.9.0 did (only the account row and
// what its foreign keys take along) leaves rows the leftover report finds; the owner's clean-up
// (api/account_orphans.php) then leaves exactly what the account deletion leaves.
if (PHP_SAPI !== 'cli') exit(1);
$root = dirname(__DIR__);
// 0.9.9 (#453): the restore ledger of this test lives in a temporary folder.
require_once $root . '/scripts/lib/erasure-ledger-test-dir.php';
require_once $root . '/api/config.php';
require_once $root . '/api/helpers.php';
require_once $root . '/api/account_data_map.php';
require_once $root . '/api/account_export_store.php';
require_once $root . '/api/account_delete.php';
require_once $root . '/api/account_orphans.php';

function map_test(bool $ok, string $why): void {
  if (!$ok) { fwrite(STDERR, "Account data map FAIL: {$why}\n"); exit(1); }
}
$read = static fn(string $f): string => (string)file_get_contents($root . '/' . $f);
$map = coreui_account_data_map();

// 1. The schema: tables, columns and foreign keys from every migration and every run-time CREATE TABLE.
$tables = [];
$fks = [];
$sources = array_merge(glob($root . '/database/migrations/*.sql') ?: [], glob($root . '/api/*.php') ?: []);
foreach ($sources as $file) {
  $sql = (string)file_get_contents($file);
  if (str_ends_with($file, '.php') && !str_contains($sql, 'CREATE TABLE')) continue;
  foreach (preg_split('~;\s*(?:\R|$)|"\s*\)~', $sql) ?: [] as $stmt) {
    if (preg_match('~CREATE TABLE(?: IF NOT EXISTS)?\s+`?(\w+)`?\s*\((.*)~is', $stmt, $m)) {
      $table = $m[1];
      $tables[$table] ??= [];
      foreach (preg_split('~\R~', $m[2]) ?: [] as $line) {
        if (preg_match('~^\s*`?([a-z_][a-z0-9_]*)`?\s+(?:BIGINT|INT|INTEGER|VARCHAR|CHAR|TEXT|MEDIUMTEXT|LONGTEXT|DATETIME|TINYINT|SMALLINT|DECIMAL|DOUBLE|FLOAT|JSON|ENUM|TIMESTAMP|DATE|BLOB|MEDIUMBLOB|LONGBLOB|VARBINARY|BINARY|BOOLEAN|BOOL)\b~i', $line, $c)
          && !in_array(strtoupper($c[1]), ['PRIMARY', 'KEY', 'UNIQUE', 'INDEX', 'CONSTRAINT', 'FOREIGN', 'FULLTEXT'], true)) {
          $tables[$table][strtolower($c[1])] = true;
        }
      }
    }
    if (preg_match('~(?:CREATE TABLE(?: IF NOT EXISTS)?|ALTER TABLE)\s+`?(\w+)`?~i', $stmt, $t)) {
      $table = $t[1];
      if (preg_match_all('~ADD COLUMN(?: IF NOT EXISTS)?\s+`?(\w+)`?~i', $stmt, $adds)) {
        foreach ($adds[1] as $col) $tables[$table][strtolower($col)] = true;
      }
      if (preg_match_all('~FOREIGN KEY\s*\(([^)]*)\)\s*REFERENCES\s+`?(\w+)`?\s*\([^)]*\)\s*(?:ON DELETE\s+(CASCADE|SET NULL|RESTRICT|NO ACTION))?~i', $stmt, $keys, PREG_SET_ORDER)) {
        foreach ($keys as $key) {
          $fks[$table][] = ['cols' => array_map(static fn($c) => strtolower(trim($c, " `")), explode(',', $key[1])),
            'ref' => $key[2], 'on_delete' => strtoupper($key[3] ?? '')];
        }
      }
    }
  }
}
map_test(count($tables) >= 95, 'schema parsed: ' . count($tables) . ' tables');
$missing = array_values(array_diff(array_keys($tables), array_keys($map)));
$stale = array_values(array_diff(array_keys($map), array_keys($tables)));
map_test($missing === [], 'tables without a place in the map: ' . implode(', ', $missing));
map_test($stale === [], 'map names tables the schema does not have: ' . implode(', ', $stale));

// 2. Every column that points at an account is named, and every named column exists.
$personal = '~^(user_id|recipient_uid|trigger_user_id|actor_user_id|sender_user_id|uploader_user_id|granted_by|updated_by|[a-z_]+_by_user_id)$~';
$kinds = ['account', 'cascade', 'explicit', 'chat', 'unlinked', 'kept', 'expires', 'none'];
foreach ($map as $table => $entry) {
  map_test(in_array($entry['delete'] ?? '', $kinds, true), "{$table}: unknown deletion '" . ($entry['delete'] ?? '') . "'");
  map_test(is_array($entry['link'] ?? null) && is_string($entry['export'] ?? null), "{$table}: link and export");
  $cols = $tables[$table] ?? [];
  foreach (array_keys($cols) as $col) {
    $toUsers = false;
    foreach ($fks[$table] ?? [] as $fk) if ($fk['ref'] === 'stu_users' && in_array($col, $fk['cols'], true)) $toUsers = true;
    if (preg_match($personal, $col) || $toUsers) map_test(in_array($col, $entry['link'], true), "{$table}.{$col} points at an account but is not in the map");
  }
  foreach ($entry['link'] as $col) map_test($table === 'stu_users' && $col === 'id' || isset($cols[$col]), "{$table}.{$col} in the map does not exist");
  if ($entry['link'] === [] && !in_array($entry['delete'], ['none', 'expires'], true)) {
    map_test(isset($fks[$table]) || in_array($entry['delete'], ['explicit', 'chat'], true), "{$table}: no link and no parent");
  }
  if (in_array($entry['delete'], ['kept', 'unlinked', 'none', 'expires'], true) || $entry['export'] === '') {
    map_test(trim((string)($entry['note'] ?? '')) !== '', "{$table}: kept, unlinked, left out of the copy or without person data needs a note");
  }
}

// 3. "cascade" really cascades from something the deletion removes; "explicit", "unlinked" and "chat" are in the code.
$gone = static fn(string $t): bool => in_array($map[$t]['delete'] ?? '', ['account', 'cascade', 'explicit', 'chat'], true);
$deleteSrc = $read('api/account_delete.php');
$chatSrc = $read('api/console_session_store.php') . $read('api/deep_research_store.php');
foreach ($map as $table => $entry) {
  if ($entry['delete'] === 'cascade') {
    $ok = false;
    foreach ($fks[$table] ?? [] as $fk) if ($fk['on_delete'] === 'CASCADE' && ($fk['ref'] === 'stu_users' || $gone($fk['ref']))) $ok = true;
    map_test($ok, "{$table}: cascade claimed, but no ON DELETE CASCADE to a removed table");
  }
  if ($entry['delete'] === 'explicit') map_test(preg_match('~\b' . preg_quote($table, '~') . '\b~', $deleteSrc) === 1, "{$table}: explicit, but account_delete.php never names it");
  if ($entry['delete'] === 'unlinked') map_test(preg_match('~UPDATE ' . preg_quote($table, '~') . ' SET~', $deleteSrc) === 1, "{$table}: unlinked, but no UPDATE");
  if ($entry['delete'] === 'chat') map_test(preg_match('~\b' . preg_quote($table, '~') . '\b~', $chatSrc . $deleteSrc) === 1, "{$table}: chat, but the chat deletion never names it");
  foreach ($entry['link'] as $col) {
    if ($table === 'stu_users' || $col === 'character_id' || $col === 'created_by_character_id' || $entry['delete'] !== 'cascade') continue;
    // A column that names someone who acted on another account's row must be cleared when that account goes.
    if (!preg_match('~^(user_id)$~', $col)) {
      $setNull = false;
      foreach ($fks[$table] ?? [] as $fk) if (in_array($col, $fk['cols'], true) && $fk['on_delete'] === 'SET NULL') $setNull = true;
      map_test($setNull || preg_match('~UPDATE ' . preg_quote($table, '~') . ' SET ' . preg_quote($col, '~') . ' = NULL~', $deleteSrc) === 1,
        "{$table}.{$col}: names the one who acted, but is never cleared");
    }
  }
}

// 4. The copy: every query it runs, recorded; no secret column; every exported table is read.
final class EmptyResult {
  public function execute(?array $params = null): bool { return true; }
  public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array { return []; }
  public function fetch(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): mixed { return false; }
  public function fetchColumn(int $column = 0): mixed { return false; }
  public function rowCount(): int { return 0; }
  public function getIterator(): Iterator { return new ArrayIterator([]); }
}
final class ExportRecorder extends PDO {
  public array $sql = [];
  public function __construct() { parent::__construct('sqlite::memory:'); }
  #[\ReturnTypeWillChange]
  public function prepare(string $query, array $options = []) { $this->sql[] = $query; return new EmptyResult(); }
  #[\ReturnTypeWillChange]
  public function query(string $query, ?int $fetchMode = null, mixed ...$args) { $this->sql[] = $query; return new EmptyResult(); }
}
$recorder = new ExportRecorder();
$recorder->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
try { coreui_account_export_build($recorder, 7); map_test(false, 'a missing account must not give a copy'); }
catch (RuntimeException $e) { map_test($e->getMessage() === 'account_not_found', 'missing account: ' . $e->getMessage()); }
$allSql = implode("\n", $recorder->sql);
foreach ($map as $table => $entry) {
  if ($entry['export'] === '') continue;
  // Sections a helper fills only when the account row exists are checked on the database below.
  if (str_contains($entry['export'], '.') || !in_array($entry['export'], ['account', 'profile', 'profile_media', 'ai_settings', 'personalization',
      'memory_summary', 'pets', 'notifications', 'usage_daily', 'account_page'], true)) {
    $store = $read('api/account_export_store.php');
    map_test(preg_match('~\b' . preg_quote($table, '~') . '\b~', $store) === 1, "{$table}: in the copy as {$entry['export']}, but the store never reads it");
  }
  $top = explode('.', $entry['export'])[0];
  map_test(str_contains($read('api/account_export_store.php'), "'{$top}' =>"), "{$table}: section {$top} missing from the copy");
}
$storeSrc = $read('api/account_export_store.php');
preg_match_all("~'((?:SELECT|\"SELECT)[^']*)'|\"(SELECT[^\"]*)\"~", $storeSrc, $selects);
$storeSql = implode("\n", array_merge($selects[1], $selects[2]));
foreach (['password_hash', 'token_hash', 'token_sha256', 'code_hash', 'totp_secret', 'pin_hash', 'public_key', 'credential_id', 'p256dh', 'thinking_content',
    'payload', 'b64', 'endpoint', 'secret', 'state_bytes,state', 'rel_path', 'stored_name,created_at FROM stu_console_media', 'evidence_json', 'excerpt', 'state_json'] as $banned) {
  map_test(!preg_match('~[\s,(]' . preg_quote($banned, '~') . '[\s,)]~', $storeSql . ' '), "the copy selects {$banned}");
}
map_test(str_contains($storeSql, "(COALESCE(recovery_codes,'')<>'') AS recovery_codes_set") && !preg_match('~,recovery_codes[ ,]~', $storeSql),
  'recovery codes only as yes/no');
map_test(!preg_match('~\bcontent\b~', implode("\n", array_filter(explode("\n", $storeSql), static fn($l) => str_contains($l, 'stu_console_project')))),
  'project file contents stay in the project ZIP');
map_test(str_contains($storeSrc, "'by' => \$self ? 'you' : 'an administrator'") && !preg_match("~'actor_user_id' =>~", $storeSrc), 'the copy never names the administrator');
$audit = coreui_export_audit_rows([['actor_user_id' => 3, 'action_name' => 'user_policy', 'detail_json' => '{"plan":"pro"}', 'created_at' => 'x'],
  ['actor_user_id' => 7, 'action_name' => 'account.password_changed', 'detail_json' => null, 'created_at' => 'y']], 7);
map_test($audit === [['action' => 'user_policy', 'by' => 'an administrator', 'detail' => ['plan' => 'pro'], 'created_at' => 'x'],
  ['action' => 'account.password_changed', 'by' => 'you', 'detail' => null, 'created_at' => 'y']], 'log rows: ' . json_encode($audit));
$flags = coreui_export_security_flags(['lockdown' => '1', 'totp_enabled_at' => '2026-01-01', 'recovery_codes_set' => '1'], ['blocked_until' => null]);
map_test($flags['advanced_security'] && $flags['authenticator_app'] && !$flags['email_code'] && $flags['recovery_codes_set'] && $flags['chat_lock_pin_set'],
  'security as yes/no: ' . json_encode($flags));
map_test(count(coreui_account_export_not_included()) >= 10, 'the copy says what it leaves out');

// 5. The deletion log entry and the log entries about a deleted account keep no names.
$adminApi = $read('api/admin.php');
$entryStart = strpos($adminApi, "coreui_admin_audit(\$pdo, \$actorId, 'user_delete', 'user'");
map_test($entryStart !== false && !str_contains(substr($adminApi, $entryStart, 400), "'username'"), 'the deletion entry holds no name or e-mail');
map_test(coreui_account_delete_audit_detail('{"old_username":"a@b.test","username":"c@d.test","display_name":"Lena","new_level":4}') === '{"new_level":4}',
  'names leave a log entry, numbers stay');
map_test(coreui_account_delete_audit_detail('{"username":"a@b.test"}') === null && coreui_account_delete_audit_detail(null) === null
  && coreui_account_delete_audit_detail('kaputt') === null, 'an entry with only names, none or broken detail');
map_test(str_contains($deleteSrc, 'coreui_account_delete_sweep($pdo, $uid);')
  && strpos($deleteSrc, 'coreui_account_delete_sweep($pdo, $uid);') < strpos($deleteSrc, "'DELETE FROM stu_characters WHERE user_id = ?'"),
  'the sweep runs before the characters go (mutes of its characters)');
map_test(str_contains($read('api/account_export.php'), "require_once __DIR__ . '/account_export_store.php';")
  && str_contains($read('api/account_export.php'), 'coreui_account_export_build($pdo, (int)$uid)'), 'the endpoint uses the store');

$dbWanted = is_file($root . '/api/config.local.php') || getenv('COREUI_SELFTEST_DB') === '1';
if (!$dbWanted) {
  echo "CoreAI account data map: " . count($map) . " tables, every account column, deletion and copy rules, no secrets OK (no database here)\n";
  exit(0);
}

// 6. On the database: one account with a row in every table it can own, another account next to it.
require_once $root . '/api/db.php';
$pdo = stu_pdo();
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
// Reading an app setting creates its table once (CREATE TABLE IF NOT EXISTS), and MariaDB commits any open
// transaction on DDL. Do that before the test transaction, so every test row really rolls back.
stu_app_settings_install($pdo);
$pdo->beginTransaction();
$uid = 0;
try {
  $uid = random_int(1500000000, 1900000000);
  $other = $uid + 1;
  $boss = $uid + 2;
  $s = bin2hex(random_bytes(4));
  $M = "MINE{$s}";
  $O = "OTHER{$s}";
  $X = "SECRET{$s}";
  $h = static fn(string $v): string => hash('sha256', $v);
  $id32 = static fn(string $v): string => substr(hash('sha256', $v . $s), 0, 32);
  $mine = [];   // table => [[where, params], ...] rows of the account
  $others = []; // table => [[where, params, count], ...] rows of the other account
  $ins = static function (string $table, array $row) use ($pdo): int {
    $cols = array_keys($row);
    $pdo->prepare('INSERT INTO ' . $table . ' (' . implode(',', $cols) . ') VALUES (' . implode(',', array_fill(0, count($cols), '?')) . ')')
      ->execute(array_values($row));
    return (int)$pdo->lastInsertId();
  };
  $own = static function (string $table, string $where, array $params) use (&$mine): void { $mine[$table][] = [$where, $params]; };
  $count = static function (string $table, string $where, array $params) use ($pdo): int {
    $st = $pdo->prepare("SELECT COUNT(*) FROM {$table} WHERE {$where}");
    $st->execute($params);
    return (int)$st->fetchColumn();
  };
  $theirs = static function (string $table, string $where, array $params) use (&$others): void { $others[$table][] = [$where, $params]; };
  $now = date('Y-m-d H:i:s');
  $later = date('Y-m-d H:i:s', time() + 86400);

  // Accounts.
  $ins('stu_users', ['id' => $uid, 'username' => "mine-{$s}@coreui.invalid", 'password_hash' => "{$X}pw", 'is_guest' => 0, 'permission_level' => 4, 'created_at' => $now]);
  $ins('stu_users', ['id' => $other, 'username' => "other-{$s}@coreui.invalid", 'password_hash' => "{$O}pw", 'is_guest' => 0, 'permission_level' => 4,
    'created_at' => $now, 'root_entity_granted_by_user_id' => $uid]);
  $ins('stu_users', ['id' => $boss, 'username' => "owner-{$s}@coreui.invalid", 'password_hash' => null, 'is_guest' => 0, 'permission_level' => 0, 'created_at' => $now]);
  $theirs('stu_users', 'id = ?', [$other]);
  foreach ([[$uid, $M], [$other, $O]] as [$u, $tag]) {
    $isMe = $u === $uid;
    $c = $isMe ? "c_{$s}" : "co_{$s}";
    $sess = $isMe ? "cs_m_{$s}" : "cs_o_{$s}";
    $put = static function (string $table, array $row, string $where = '', array $params = []) use ($ins, $own, $theirs, $isMe): int {
      $id = $ins($table, $row);
      if ($where !== '') { if ($isMe) $own($table, $where, $params); else $theirs($table, $where, $params); }
      return $id;
    };
    $put('stu_usernames', ['user_id' => $u, 'handle' => ($isMe ? 'mn' : 'ot') . $s], 'user_id = ?', [$u]);
    $put('stu_coreui_profiles', ['user_id' => $u, 'display_name' => "{$tag}-profile"], 'user_id = ?', [$u]);
    $put('stu_coreui_profile_media', ['uuid' => $id32("pm{$u}"), 'user_id' => $u, 'slot' => 'user', 'original_name' => "{$tag}-avatar.png",
      'stored_name' => "pm{$u}.png", 'mime_type' => 'image/png', 'file_size' => 1], 'user_id = ?', [$u]);
    // 0.9.64: the personal TCI with its picture and what it noted about the account (migration 075).
    $tciId = 'tci_' . substr($id32("tci{$u}"), 0, 24);
    $put('stu_personal_tcis', ['id' => $tciId, 'user_id' => $u, 'name' => "{$tag}-mytci", 'role' => "{$tag}-tcirole",
      'instructions' => "{$tag}-tciwork"], 'user_id = ?', [$u]);
    // 0.9.69: a right the person set for it and their decision in its history (migration 079).
    $put('stu_personal_tci_background_prefs', ['tci_id'=>$tciId,'user_id'=>$u,'enabled'=>1,'cursor_message_id'=>77], 'user_id = ?', [$u]);
    $put('stu_personal_tci_background_tasks', ['tci_id'=>$tciId,'user_id'=>$u,'session_id'=>$sess,'origin'=>'manual','goal'=>"{$tag}-background",'plan_json'=>json_encode(['internal'=>"{$X}-background-plan"]),'evidence_json'=>json_encode(['internal'=>"{$X}-background-evidence"])], 'user_id = ?', [$u]);
    $put('stu_personal_tci_goals', ['tci_id'=>$tciId,'user_id'=>$u,'title'=>"{$tag}-goaltrack",'note'=>"{$tag}-goalnote",'category'=>'other'], 'user_id = ?', [$u]);
    $put('stu_personal_tci_rights', ['tci_id' => $tciId, 'user_id' => $u, 'tool' => $isMe ? 'web' : 'python', 'level' => 'deny'], 'user_id = ?', [$u]);
    $put('stu_personal_tci_approvals', ['user_id' => $u, 'tci_id' => $tciId, 'kind' => 'right', 'subject' => 'web', 'decision' => 'deny',
      'detail' => "{$tag}-tciappr"], 'user_id = ?', [$u]);
    $put('stu_coreui_profile_media', ['uuid' => $id32("pt{$u}"), 'user_id' => $u, 'slot' => 'tci', 'original_name' => "{$tag}-tcipic.png",
      'stored_name' => "pt{$u}.png", 'mime_type' => 'image/png', 'file_size' => 1], 'user_id = ? AND slot = ?', [$u, 'tci']);
    $put('ember_memories', ['fact' => "{$tag}-tcifact", 'relevance' => 5, 'scope' => 'character', 'character_id' => $tciId, 'user_id' => $u,
      'fact_hash' => md5("tf{$u}{$s}")], 'character_id = ?', [$tciId]);
    $put('stu_user_ai_settings', ['user_id' => $u, 'system_prompt' => "{$tag}-prompt"], 'user_id = ?', [$u]);
    $put('stu_user_core_contexts', ['user_id' => $u, 'core_name' => "{$tag}-context:latest", 'num_ctx' => 32768], 'user_id = ?', [$u]);
    $put('stu_user_personalization', ['user_id' => $u, 'preferences_json' => '{"tone":"standard"}'], 'user_id = ?', [$u]);
    $put('stu_user_general_settings', ['user_id' => $u, 'thinking_level' => 'high'], 'user_id = ?', [$u]);
    $put('stu_user_voice_settings', ['user_id' => $u, 'vocabulary' => "{$tag}-vocab"], 'user_id = ?', [$u]);
    $put('stu_user_policies', ['user_id' => $u, 'plan' => 'pro', 'updated_by' => $isMe ? $boss : $uid], 'user_id = ?', [$u]);
    $put('stu_user_model_access', ['user_id' => $u, 'model_name' => "{$tag}-core", 'granted_by' => $isMe ? $boss : $uid], 'user_id = ?', [$u]);
    $put('stu_user_skills', ['user_id' => $u, 'skill_id' => "{$tag}-skill", 'enabled' => 1], 'user_id = ?', [$u]);
    $put('stu_user_pets', ['user_id' => $u, 'name' => "{$tag}-pet", 'stored_name' => "pet{$u}.png", 'mime_type' => 'image/png', 'frames' => 1,
      'frame_px' => 64, 'file_size' => 1], 'user_id = ?', [$u]);
    $put('stu_notification_prefs', ['user_id' => $u, 'category' => 'chat', 'channels' => 'push'], 'user_id = ?', [$u]);
    $put('stu_push_subscriptions', ['user_id' => $u, 'endpoint_hash' => $h("push{$u}"), 'endpoint' => "https://push.test/{$X}", 'p256dh' => "{$X}p",
      'auth' => "{$X}a", 'label' => "{$tag}-push"], 'user_id = ?', [$u]);
    $put('stu_usage_daily', ['user_id' => $u, 'day' => date('Y-m-d'), 'model' => "{$tag}-model", 'thinking' => 'low', 'calls' => 1], 'user_id = ?', [$u]);
    $put('stu_coreui_pgen_user_licenses', ['user_id' => $u, 'license_sha256' => $h("lic{$u}")], 'user_id = ?', [$u]);
    $put('stu_kv', ['user_id' => $u, 'k' => "k{$s}", 'value' => "{$tag}-kv", 'updated_at' => $now], 'user_id = ?', [$u]);
    $put('stu_auth_sessions', ['user_id' => $u, 'token_hash' => $h("tok{$X}{$u}"), 'device_label' => "{$tag}-device", 'expires_at' => $later], 'user_id = ?', [$u]);
    $put('stu_passkeys', ['user_id' => $u, 'credential_id' => "{$X}cred{$u}", 'rp_id' => 'coreui.test', 'public_key' => "{$X}key", 'label' => "{$tag}-passkey"], 'user_id = ?', [$u]);
    $put('stu_user_security', ['user_id' => $u, 'lockdown' => 1, 'totp_secret' => "{$X}totp", 'totp_enabled_at' => $now, 'recovery_codes' => "{$X}codes"], 'user_id = ?', [$u]);
    $put('stu_console_chat_lock_pins', ['user_id' => $u, 'pin_hash' => "{$X}pin"], 'user_id = ?', [$u]);
    $put('stu_security_events', ['user_id' => $u, 'kind' => 'login', 'detail' => "{$tag}-event"], 'user_id = ?', [$u]);
    $put('stu_password_resets', ['user_id' => $u, 'token_hash' => $h("reset{$X}{$u}"), 'code_hash' => "{$X}code", 'expires_at' => $later,
      'ip' => '203.0.113.7', 'user_agent' => "{$tag}-ua"], 'user_id = ?', [$u]);
    // Characters, chats, messages.
    $put('stu_characters', ['id' => $c, 'user_id' => $u, 'name' => 'Me', 'name_norm' => ($isMe ? 'me' : 'ot') . $s], 'user_id = ?', [$u]);
    $put('stu_console_sessions', ['id' => $sess, 'user_id' => $u, 'title' => "{$tag}-chat", 'since_id' => 0, 'created_at' => $now, 'updated_at' => $now],
      'user_id = ?', [$u]);
    $m1 = $put('stu_chat_messages', ['channel' => 'console', 'session_id' => $sess, 'user_id' => $u, 'character_id' => $c, 'character_name' => 'Me',
      'message' => "{$tag}-msg", 'thinking_content' => "{$X}think", 'file_uuid' => "mu{$u}", 'created_at' => $now], 'user_id = ?', [$u]);
    $m2 = $put('stu_chat_messages', ['channel' => 'console', 'session_id' => $sess, 'user_id' => $u, 'character_id' => 'ember', 'character_name' => 'Mara',
      'message' => "{$tag}-answer", 'reply_to_id' => $m1, 'created_at' => $now]);
    $put('stu_chat_messages', ['channel' => 'global', 'user_id' => $u, 'character_id' => $c, 'character_name' => 'Me', 'message' => "{$tag}-global", 'created_at' => $now]);
    $put('stu_personal_tci_updates', ['message_id'=>$m2,'tci_id'=>$tciId,'user_id'=>$u,'session_id'=>$sess,'kind'=>'feed','title'=>"{$tag}-feed",'sources_json'=>'[]'], 'user_id = ?', [$u]);
    $put('stu_chat_reactions', ['message_id' => $m2, 'channel' => 'console', 'user_id' => $u, 'emoji' => 'up'], 'user_id = ?', [$u]);
    $put('stu_console_media', ['uuid' => "mu{$u}", 'user_id' => $u, 'kind' => 'document', 'orig_name' => "{$tag}-upload.pdf", 'stored_name' => "mu{$u}.pdf",
      'rel_path' => "var/console_media/{$X}mu{$u}.pdf", 'mime_type' => 'application/pdf', 'file_size' => 1], 'user_id = ?', [$u]);
    $put('stu_console_message_attachments', ['message_id' => $m1, 'media_uuid' => "mu{$u}", 'user_id' => $u, 'position' => 0], 'user_id = ?', [$u]);
    $put('stu_console_message_revisions', ['user_id' => $u, 'session_id' => $sess, 'message_id' => $m1, 'revision_no' => 1,
      'previous_message' => "{$tag}-before", 'revised_message' => "{$tag}-after"], 'user_id = ?', [$u]);
    $put('stu_console_generation_requests', ['id' => $id32("gen{$u}"), 'user_id' => $u, 'session_id' => $sess, 'trigger_message_id' => $m1,
      'source_response_id' => $m2, 'response_floor_id' => $m2, 'mode' => 'regenerate', 'status' => 'done', 'expires_at' => $later], 'user_id = ?', [$u]);
    $put('stu_console_feedback_events', ['user_id' => $u, 'session_id' => $sess, 'message_id' => $m2, 'rating' => 'up', 'status' => 'done'], 'user_id = ?', [$u]);
    $put('stu_console_artifacts', ['id' => $id32("art{$u}"), 'user_id' => $u, 'session_id' => $sess, 'message_id' => $m2, 'job_id' => 0,
      'storage_key' => '1/' . $id32("art{$u}"), 'orig_name' => "{$tag}-made.txt", 'mime_type' => 'text/plain', 'file_size' => 1, 'sha256' => $h("a{$u}")], 'user_id = ?', [$u]);
    $put('stu_console_artifact_tombstones', ['artifact_id' => $id32("tomb{$u}"), 'user_id' => $u, 'session_id' => $sess, 'message_id' => $m2,
      'orig_name' => "{$tag}-gone.txt", 'mime_type' => 'text/plain', 'file_size' => 1, 'sha256' => $h("t{$u}"), 'reason' => 'person', 'created_at' => $now],
      'user_id = ?', [$u]);
    $put('stu_user_file_favorites', ['user_id' => $u, 'item_key' => "m:{$tag}fav"], 'user_id = ?', [$u]);
    $put('stu_console_session_skills', ['session_id' => $sess, 'user_id' => $u, 'ref' => "{$tag}-ref", 'position' => 0], 'user_id = ?', [$u]);
    $put('stu_console_model_queue', ['ticket_id' => $id32("q{$u}"), 'user_id' => $u, 'status' => 'completed'], 'user_id = ?', [$u]);
    // Mara's work on the turn.
    $run = $id32("run{$u}");
    $put('stu_console_agent_runs', ['run_id' => $run, 'user_id' => $u, 'session_id' => $sess, 'turn_id' => $m1, 'run_key' => "rk{$u}",
      'status' => 'completed', 'error_code' => "{$tag}-err"], 'user_id = ?', [$u]);
    $put('stu_console_work_events', ['user_id' => $u, 'session_id' => $sess, 'turn_id' => $m1, 'kind' => 'step', 'state' => 'done', 'title' => "{$tag}-step"],
      'user_id = ?', [$u]);
    $put('stu_console_task_journal', ['run_id' => $run, 'user_id' => $u, 'session_id' => $sess, 'turn_id' => $m1, 'status' => 'completed',
      'requirements_json' => "{\"goal\":\"{$tag}-goal\"}", 'evidence_json' => "{\"proof\":\"{$X}proof\"}"], 'user_id = ?', [$u]);
    $put('stu_console_task_goals', ['run_id' => $run, 'user_id' => $u, 'session_id' => $sess, 'turn_id' => $m1, 'source_sha256' => $h("src{$u}"),
      'manifest_sha256' => $h("man{$u}"), 'manifest_json' => "{\"goal\":\"{$tag}-manifest\"}"], 'user_id = ?', [$u]);
    $put('stu_console_task_actions', ['run_id' => $run, 'user_id' => $u, 'session_id' => $sess, 'step_no' => 1, 'tool_name' => 'web',
      'input_sha256' => $h("in{$u}"), 'state' => 'verified', 'proof_json' => "{\"p\":\"{$X}act\"}"], 'user_id = ?', [$u]);
    $put('stu_console_task_jobs', ['job_kind' => 'browse', 'job_id' => $u, 'run_id' => $run, 'user_id' => $u, 'session_id' => $sess, 'step_no' => 1,
      'source_sha256' => $h("js{$u}"), 'job_sha256' => $h("jj{$u}"), 'intent_sha256' => $h("ji{$u}")], 'user_id = ?', [$u]);
    // Memory and knowledge.
    $put('ember_memories', ['fact' => "{$tag}-fact", 'relevance' => 5, 'scope' => 'user', 'user_id' => $u, 'fact_hash' => md5("f{$u}{$s}")], 'user_id = ?', [$u]);
    $put('ember_memories', ['fact' => "{$tag}-charfact", 'relevance' => 5, 'scope' => 'character', 'character_id' => $c, 'fact_hash' => md5("cf{$u}{$s}")],
      'character_id = ?', [$c]);
    $put('stu_memory_summaries', ['user_id' => $u, 'summary_md' => "{$tag}-summary", 'facts_hash' => $h("fh{$u}"), 'fact_count' => 1], 'user_id = ?', [$u]);
    $put('stu_user_knowledge_sources', ['uuid' => $id32("ks{$u}"), 'user_id' => $u, 'title' => "{$tag}-know", 'original_name' => 'k.pdf',
      'stored_name' => "k{$u}.pdf", 'mime_type' => 'application/pdf'], 'user_id = ?', [$u]);
    $put('stu_user_knowledge_chunks', ['source_uuid' => $id32("ks{$u}"), 'user_id' => $u, 'title' => 'k', 'chunk_no' => 1, 'chunk_text' => "{$tag}-chunk"],
      'user_id = ?', [$u]);
    // A project with files, versions, branches, commits, plans, runs, processes and an environment.
    $proj = $id32("proj{$u}");
    $put('stu_console_projects', ['id' => $proj, 'user_id' => $u, 'name' => "{$tag}-proj"], 'user_id = ?', [$u]);
    $put('stu_console_project_files', ['id' => $id32("pf{$u}"), 'project_id' => $proj, 'user_id' => $u, 'path' => "{$tag}.md",
      'content' => "PCONTENT{$s}", 'size_bytes' => 1, 'sha256' => $h("pf{$u}")], 'user_id = ?', [$u]);
    $put('stu_console_project_file_revisions', ['file_id' => $id32("pf{$u}"), 'project_id' => $proj, 'user_id' => $u, 'revision' => 1,
      'path' => "{$tag}.md", 'content' => "PCONTENT{$s}", 'size_bytes' => 1, 'sha256' => $h("pr{$u}"), 'source' => 'create'], 'user_id = ?', [$u]);
    $put('stu_console_project_blobs', ['project_id' => $proj, 'sha256' => $h("pb{$u}"), 'user_id' => $u, 'content' => "PCONTENT{$s}", 'size_bytes' => 1],
      'user_id = ?', [$u]);
    $branch = $put('stu_console_project_branches', ['project_id' => $proj, 'user_id' => $u, 'name' => "{$tag}-br"], 'user_id = ?', [$u]);
    $commit = $put('stu_console_project_commits', ['project_id' => $proj, 'user_id' => $u, 'branch_id' => $branch, 'message' => "{$tag}-commit",
      'tree_sha256' => $h("tree{$u}")], 'user_id = ?', [$u]);
    $put('stu_console_project_commit_files', ['commit_id' => $commit, 'path' => 'a.md', 'sha256' => $h("cf{$u}")], 'commit_id = ?', [$commit]);
    $put('stu_console_project_vcs', ['project_id' => $proj, 'user_id' => $u, 'active_branch_id' => $branch], 'user_id = ?', [$u]);
    $put('stu_console_project_worktrees', ['branch_id' => $branch, 'path' => 'a.md', 'sha256' => $h("wt{$u}")], 'branch_id = ?', [$branch]);
    $put('stu_console_project_plans', ['id' => $id32("plan{$u}"), 'user_id' => $u, 'session_id' => $sess, 'version' => 1, 'title' => "{$tag}-plan",
      'markdown' => "{$tag}-planbody", 'byte_size' => 1, 'sha256' => $h("pl{$u}")], 'user_id = ?', [$u]);
    $put('stu_console_project_runs', ['user_id' => $u, 'project_id' => $proj, 'command' => "{$tag}-run", 'status' => 'done', 'stdout' => "PCONTENT{$s}"],
      'user_id = ?', [$u]);
    $proc = $put('stu_console_project_procs', ['user_id' => $u, 'project_id' => $proj, 'command' => "{$tag}-proc", 'status' => 'exited', 'output' => "PCONTENT{$s}"],
      'user_id = ?', [$u]);
    $put('stu_console_project_proc_fetch', ['proc_id' => $proc, 'path' => '/'], 'proc_id = ?', [$proc]);
    $put('stu_console_project_proc_input', ['proc_id' => $proc, 'data' => "{$X}input"], 'proc_id = ?', [$proc]);
    $put('stu_console_project_envs', ['project_id' => $proj, 'user_id' => $u], 'user_id = ?', [$u]);
    // Skills: an own one with a file, a version and its stored content; another person's turned off.
    $skill = $id32("skill{$u}");
    $put('stu_skill_packages', ['id' => $skill, 'user_id' => $u, 'slug' => "s{$s}", 'title' => "{$tag}-sk", 'description' => 'd', 'body' => "{$tag}-skillbody"],
      'user_id = ?', [$u]);
    $put('stu_skill_package_files', ['skill_id' => $skill, 'path' => 'ref.md', 'kind' => 'reference', 'content' => "{$tag}-skillfile", 'size_bytes' => 1,
      'sha256' => $h("sf{$u}")], 'skill_id = ?', [$skill]);
    $put('stu_skill_revisions', ['skill_id' => $skill, 'rev' => 1, 'user_id' => $u, 'kind' => 'create', 'note' => "{$tag}-rev", 'meta' => '{}',
      'body_sha' => $h("bs{$u}")], 'skill_id = ?', [$skill]);
    $put('stu_skill_revision_files', ['skill_id' => $skill, 'rev' => 1, 'path' => 'ref.md', 'kind' => 'reference', 'sha256' => $h("rf{$u}"), 'size_bytes' => 1],
      'skill_id = ?', [$skill]);
    $put('stu_skill_blobs', ['skill_id' => $skill, 'sha256' => $h("sb{$u}"), 'content' => "{$tag}-blob", 'size_bytes' => 1], 'skill_id = ?', [$skill]);
    // Deep research with sources, progress, excerpts and notes; for the account also one whose chat is already gone.
    foreach ($isMe ? [$sess, "cs_gone_{$s}"] : [$sess] as $drSession) {
      $dr = $put('stu_deep_research_runs', ['user_id' => $u, 'session_id' => $drSession, 'status' => 'done', 'query' => "{$tag}-query", 'title' => "{$tag}-research",
        'plan_json' => '{}', 'report_md' => "{$tag}-report"], 'user_id = ?', [$u]);
      $put('stu_deep_research_sources', ['run_id' => $dr, 'n' => 1, 'url' => "https://example.test/{$tag}"], 'run_id = ?', [$dr]);
      $put('stu_deep_research_events', ['run_id' => $dr, 'kind' => 'step', 'text' => "{$tag}-progress"], 'run_id = ?', [$dr]);
      $put('stu_deep_research_evidence', ['run_id' => $dr, 'n' => 1, 'excerpt' => "{$X}excerpt", 'content_sha256' => $h("ev{$dr}")], 'run_id = ?', [$dr]);
      $put('stu_deep_research_memory', ['run_id' => $dr, 'state_json' => "{\"n\":\"{$X}notes\"}"], 'run_id = ?', [$dr]);
    }
    // Mara's browser and Python.
    $job = $put('stu_ember_browse_jobs', ['status' => 'done', 'goal' => "{$tag}-browse", 'channel' => 'console', 'recipient_uid' => $u, 'trigger_user_id' => $u,
      'session_id' => $sess], 'recipient_uid = ?', [$u]);
    $put('stu_ember_browse_steps', ['job_id' => $job, 'channel' => 'console', 'recipient_uid' => $u, 'text' => "{$tag}-bstep"], 'recipient_uid = ?', [$u]);
    $put('stu_ember_browse_frames', ['job_id' => $job, 'channel' => 'console', 'recipient_uid' => $u, 'b64' => "{$X}frame"], 'recipient_uid = ?', [$u]);
    // Steps and frames whose job is already gone (no foreign key): still addressed to the account.
    $gone = 4294967000 + ($isMe ? 0 : 1);
    $put('stu_ember_browse_steps', ['job_id' => $gone, 'channel' => 'console', 'recipient_uid' => $u, 'text' => "{$tag}-orphan"], 'job_id = ?', [$gone]);
    $put('stu_ember_browse_frames', ['job_id' => $gone, 'channel' => 'console', 'recipient_uid' => $u, 'b64' => "{$X}orphan"], 'job_id = ?', [$gone]);
    $put('stu_ember_browse_inputs', ['job_id' => $job, 'user_id' => $u, 'wait_seq' => 1, 'kind' => 'text', 'payload' => "{$X}typed"], 'user_id = ?', [$u]);
    $put('stu_ember_browse_writes', ['job_id' => $job, 'user_id' => $u, 'kind' => 'site', 'origin' => "https://{$tag}.test", 'run_key' => $id32("rk{$u}"),
      'status' => 'done', 'expires_at' => $later], 'user_id = ?', [$u]);
    $put('stu_ember_browse_write_log', ['job_id' => $job, 'user_id' => $u, 'event' => 'asked', 'detail' => "{$tag}-wlog"], 'user_id = ?', [$u]);
    $put('stu_ember_browse_sessions', ['user_id' => $u, 'site' => "{$tag}.test", 'account_key' => $h("acct{$u}"), 'account_label' => "{$tag}-acct",
      'state' => "{$X}cookies"], 'user_id = ?', [$u]);
    $put('stu_ember_browse_pwm', ['user_id' => $u, 'provider' => 'bitwarden', 'endpoint' => "https://vault.test/{$X}", 'secret' => "{$X}vault",
      'label' => "{$tag}-pwm"], 'user_id = ?', [$u]);
    $put('stu_ember_py_jobs', ['status' => 'done', 'code' => "{$tag}-code", 'channel' => 'console', 'recipient_uid' => $u, 'trigger_user_id' => $u,
      'session_id' => $sess], 'recipient_uid = ?', [$u]);
    // Older chat parts.
    $put('stu_chat_presence', ['channel' => 'global', 'user_id' => $u, 'character_id' => $c, 'character_name' => "{$tag}-here"], 'user_id = ?', [$u]);
    $put('stu_chat_media', ['uuid' => substr($id32("cm{$u}") . '0000', 0, 36), 'uploader_user_id' => $u, 'channel' => 'global',
      'filename' => "{$tag}-shared.png"], 'uploader_user_id = ?', [$u]);
    $put('stu_chat_mutes', ['channel' => 'global', 'character_id' => $c, 'character_name' => "{$tag}-muted", 'muted_by_user_id' => $boss,
      'muted_by_character_id' => 'x'], 'character_id = ?', [$c]);
    $put('stu_ember_reputation', ['user_id' => $u, 'character_id' => $c, 'last_reason' => "{$tag}-rep"], 'user_id = ?', [$u]);
    $put('stu_user_log', ['user_id' => $u, 'event_type' => 'x', 'event_note' => "{$tag}-log"], 'user_id = ?', [$u]);
    $put('stu_profile_photos', ['user_id' => $u, 'character_id' => $c, 'status' => 'approved', 'review_note' => "{$tag}-photo",
      'reviewed_by_user_id' => $isMe ? $boss : $uid], 'user_id = ?', [$u]);
    // 0.9.52: the team bridge: the account itself, a synthetic test TCI, a thread, a message with its receipt, a log row.
    $bridgeMe = $put('stu_team_bridge_agents', ['user_id' => $u, 'alias' => "{$tag}-me", 'kind' => 'person', 'transport' => 'session', 'role' => 'owner'],
      'user_id = ?', [$u]);
    $bridgeTci = $put('stu_team_bridge_agents', ['user_id' => $u, 'alias' => "{$tag}-tci", 'kind' => 'tci', 'transport' => 'test', 'role' => 'member', 'is_test' => 1]);
    $bridgeThread = $put('stu_team_bridge_threads', ['user_id' => $u, 'subject' => "{$tag}-bthread", 'created_by_agent' => $bridgeMe], 'user_id = ?', [$u]);
    $put('stu_team_bridge_members', ['thread_id' => $bridgeThread, 'agent_id' => $bridgeMe, 'user_id' => $u, 'permission' => 'write'], 'user_id = ?', [$u]);
    $put('stu_team_bridge_members', ['thread_id' => $bridgeThread, 'agent_id' => $bridgeTci, 'user_id' => $u, 'permission' => 'read']);
    $bridgeMessage = $put('stu_team_bridge_messages', ['user_id' => $u, 'thread_id' => $bridgeThread, 'sender_id' => $bridgeMe, 'body' => "{$tag}-bmsg",
      'body_sha256' => $h("bm{$u}"), 'request_id' => "rq{$s}"], 'user_id = ?', [$u]);
    $put('stu_team_bridge_receipts', ['message_id' => $bridgeMessage, 'recipient_id' => $bridgeTci, 'user_id' => $u, 'delivered_at' => $now], 'user_id = ?', [$u]);
    $put('stu_team_bridge_audit', ['user_id' => $u, 'agent_id' => $bridgeMe, 'action' => 'message_send', 'resource' => 'message',
      'resource_id' => $bridgeMessage, 'result' => 'ok', 'reason' => "{$tag}-r"], 'user_id = ?', [$u]);
    // 0.9.53: a key of the test TCI (only its checksum is ever stored).
    $put('stu_team_bridge_tokens', ['user_id' => $u, 'agent_id' => $bridgeTci, 'token_sha256' => $h("tk{$u}"), 'hint' => 'ctb_test',
      'audience' => 'rest', 'scopes' => 'read,confirm', 'expires_at' => '2099-01-01 00:00:00'], 'user_id = ?', [$u]);
    // 0.9.57: a connection code, a connection of an MCP client and an authorization code issued for it.
    $put('stu_team_bridge_oauth_invites', ['user_id' => $u, 'agent_id' => $bridgeTci, 'code_sha256' => $h("ci{$u}"), 'hint' => 'ABCD', 'scopes' => 'read,write',
      'grant_days' => 3, 'expires_at' => '2099-01-01 00:00:00'], 'user_id = ?', [$u]);
    $bridgeGrant = $put('stu_team_bridge_oauth_grants', ['user_id' => $u, 'agent_id' => $bridgeTci, 'subject' => substr($h("gs{$u}"), 0, 32),
      'client_id' => 'https://' . strtolower($tag) . '.test/client.json', 'scopes' => 'read', 'expires_at' => '2099-01-01 00:00:00'], 'user_id = ?', [$u]);
    $put('stu_team_bridge_oauth_tokens', ['user_id' => $u, 'grant_id' => $bridgeGrant, 'kind' => 'code', 'ref_sha256' => $h("gr{$u}"),
      'expires_at' => '2099-01-01 00:00:00'], 'user_id = ?', [$u]);
  }
  // What only names the account as the one who acted on another account's rows.
  $muteBy = $ins('stu_chat_mutes', ['channel' => 'global', 'character_id' => "co_{$s}", 'character_name' => "{$O}-muted2", 'muted_by_user_id' => $uid,
    'muted_by_character_id' => "c_{$s}"]);
  $theirs('stu_chat_mutes', 'id = ?', [$muteBy]);
  $alliance = $ins('stu_alliances', ['name' => "al{$s}", 'created_by_user_id' => $uid, 'created_by_character_id' => "c_{$s}"]);
  $otherJob = $ins('stu_ember_browse_jobs', ['status' => 'done', 'goal' => "{$O}-asked", 'channel' => 'console', 'recipient_uid' => $other, 'trigger_user_id' => $uid]);
  $otherPy = $ins('stu_ember_py_jobs', ['status' => 'done', 'code' => "{$O}-asked", 'channel' => 'console', 'recipient_uid' => $other, 'trigger_user_id' => $uid]);
  $otherSkill = $id32("skill{$other}");
  $ins('stu_skill_revisions', ['skill_id' => $otherSkill, 'rev' => 2, 'user_id' => $uid, 'kind' => 'save', 'note' => "{$O}-byme", 'meta' => '{}', 'body_sha' => $h('x')]);
  $theirs('stu_skill_revisions', 'skill_id = ? AND rev = 2', [$otherSkill]);
  $ins('stu_skill_package_optouts', ['user_id' => $uid, 'skill_id' => $otherSkill]);
  $own('stu_skill_package_optouts', 'user_id = ?', [$uid]);
  // Mail: a thread with both accounts, one only with the account.
  $shared = $ins('stu_mail_threads', ['subject' => "{$M}-thread", 'created_at' => $now]);
  $alone = $ins('stu_mail_threads', ['subject' => "{$M}-alone", 'created_at' => $now]);
  $ins('stu_mail_participants', ['thread_id' => $shared, 'user_id' => $uid]);
  $ins('stu_mail_participants', ['thread_id' => $shared, 'user_id' => $other]);
  $ins('stu_mail_participants', ['thread_id' => $alone, 'user_id' => $uid]);
  $ins('stu_mail_messages', ['thread_id' => $shared, 'sender_user_id' => $uid, 'body' => "{$M}-mail", 'created_at' => $now]);
  $ins('stu_mail_messages', ['thread_id' => $shared, 'sender_user_id' => $other, 'body' => "{$O}-mail", 'created_at' => $now]);
  $own('stu_mail_participants', 'user_id = ?', [$uid]);
  $own('stu_mail_messages', 'sender_user_id = ?', [$uid]);
  $own('stu_mail_threads', 'id = ?', [$alone]);
  // A notice someone else sent into the account's own thread goes with that thread.
  $ins('stu_mail_messages', ['thread_id' => $alone, 'sender_user_id' => $boss, 'body' => "{$M}-notice", 'created_at' => $now]);
  $own('stu_mail_messages', 'thread_id = ?', [$alone]);
  // A thread someone else is just creating (no participant yet) is not the account's and stays.
  $stranger = $ins('stu_mail_threads', ['subject' => "{$O}-new", 'created_at' => $now]);
  $theirs('stu_mail_threads', 'id = ?', [$stranger]);
  $theirs('stu_mail_threads', 'id = ?', [$shared]);
  $theirs('stu_mail_messages', 'sender_user_id = ?', [$other]);
  $theirs('stu_mail_participants', 'user_id = ?', [$other]);
  // The administration log: an Inhaber changed the account's name, the account changed its password.
  $auditByBoss = $ins('stu_admin_audit', ['actor_user_id' => $boss, 'action_name' => 'user_identity', 'target_type' => 'user', 'target_id' => (string)$uid,
    'detail_json' => json_encode(['old_username' => "old-{$s}@coreui.invalid", 'username' => "mine-{$s}@coreui.invalid", 'display_name' => "{$M}-disp", 'new_level' => 4])]);
  $auditSelf = $ins('stu_admin_audit', ['actor_user_id' => $uid, 'action_name' => 'account.session_revoked', 'target_type' => 'account', 'target_id' => (string)$uid,
    'detail_json' => '{"session_id":5}']);
  $auditOther = $ins('stu_admin_audit', ['actor_user_id' => $boss, 'action_name' => 'user_identity', 'target_type' => 'user', 'target_id' => (string)$other,
    'detail_json' => json_encode(['username' => "other-{$s}@coreui.invalid"])]);
  $theirs('stu_admin_audit', "id = ? AND detail_json LIKE '%other-%'", [$auditOther]);

  // A restored account can have a blocked cleanup intent; status is exportable,
  // while private storage references and the foreign subject's status are not.
  $previousErasure=bin2hex(random_bytes(16));$otherErasure=bin2hex(random_bytes(16));
  $putErasure=$pdo->prepare('INSERT INTO stu_account_file_erasures (id,subject_id,manifest_json,last_error) VALUES (?,?,?,?)');
  $putErasure->execute([$previousErasure,$uid,json_encode(coreui_account_file_erasure_manifest($uid,[])),'subject_present']);
  $putErasure->execute([$otherErasure,$other,json_encode(coreui_account_file_erasure_manifest($other,[])),'subject_present']);
  $theirs('stu_account_file_erasures','id = ? AND subject_id = ?',[$otherErasure,$other]);

  // 7. The copy.
  $export = coreui_account_export_build($pdo, $uid);
  $json = (string)json_encode($export, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
  map_test((int)$pdo->query('SELECT @@in_transaction')->fetchColumn() === 1, 'the copy ended the test transaction (test rows would stay)');
  map_test($export['format_version'] === 2 && strlen($json) > 1000, 'a copy was made');
  foreach (["{$O}", "{$X}", "PCONTENT{$s}", "other-{$s}@", $h("tok{$X}{$uid}"), $h("reset{$X}{$uid}"), (string)$boss] as $never) {
    map_test(!str_contains($json, $never), "the copy holds something it must not: " . substr($never, 0, 12));
  }
  $section = static function (array $export, string $path) {
    $node = $export;
    foreach (explode('.', $path) as $key) {
      if (!is_array($node) || !array_key_exists($key, $node)) return null;
      $node = $node[$key];
    }
    return $node;
  };
  $expect = [
    'stu_account_file_erasures' => $previousErasure,
    'stu_users' => "mine-{$s}@", 'stu_usernames' => "mn{$s}", 'stu_coreui_profiles' => "{$M}-profile", 'stu_coreui_profile_media' => "{$M}-avatar",
    'stu_personal_tcis' => "{$M}-tciwork", 'stu_personal_tci_goals'=>"{$M}-goaltrack", 'stu_personal_tci_updates'=>"{$M}-feed", 'stu_personal_tci_background_prefs'=>'"cursor_message_id"', 'stu_personal_tci_background_tasks'=>"{$M}-background", 'stu_personal_tci_rights' => '"tool":"web"', 'stu_personal_tci_approvals' => "{$M}-tciappr",
    'stu_user_ai_settings' => "{$M}-prompt", 'stu_user_voice_settings' => "{$M}-vocab", 'stu_user_policies' => 'pro', 'stu_user_model_access' => "{$M}-core",
    'stu_user_core_contexts' => "{$M}-context:latest",
    'stu_user_skills' => "{$M}-skill", 'stu_user_pets' => "{$M}-pet", 'stu_push_subscriptions' => "{$M}-push", 'stu_usage_daily' => "{$M}-model",
    'stu_coreui_pgen_user_licenses' => $h("lic{$uid}"), 'stu_kv' => "{$M}-kv", 'stu_auth_sessions' => "{$M}-device", 'stu_passkeys' => "{$M}-passkey",
    'stu_security_events' => "{$M}-event", 'stu_password_resets' => "{$M}-ua", 'stu_admin_audit' => 'account.session_revoked',
    'stu_console_sessions' => "{$M}-chat", 'stu_chat_messages' => "{$M}-answer", 'stu_console_message_revisions' => "{$M}-after",
    'stu_console_media' => "{$M}-upload", 'stu_console_artifacts' => "{$M}-made", 'stu_console_artifact_tombstones' => "{$M}-gone",
    'stu_user_file_favorites' => "{$M}fav", 'stu_console_session_skills' => "{$M}-ref", 'stu_console_agent_runs' => "{$M}-err",
    'stu_console_work_events' => "{$M}-step", 'stu_console_task_journal' => "{$M}-goal", 'stu_console_task_goals' => "{$M}-manifest",
    'ember_memories' => "{$M}-charfact", 'stu_memory_summaries' => "{$M}-summary", 'stu_user_knowledge_sources' => "{$M}-know",
    'stu_user_knowledge_chunks' => "{$M}-chunk", 'stu_console_projects' => "{$M}-proj", 'stu_console_project_files' => "{$M}.md",
    'stu_console_project_file_revisions' => "{$M}.md", 'stu_console_project_branches' => "{$M}-br", 'stu_console_project_commits' => "{$M}-commit",
    'stu_console_project_plans' => "{$M}-planbody", 'stu_console_project_runs' => "{$M}-run", 'stu_console_project_procs' => "{$M}-proc",
    'stu_skill_packages' => "{$M}-skillbody", 'stu_skill_package_files' => "{$M}-skillfile", 'stu_skill_revisions' => "{$M}-rev",
    'stu_deep_research_runs' => "{$M}-report", 'stu_deep_research_sources' => "https://example.test/{$M}", 'stu_ember_browse_jobs' => "{$M}-browse",
    'stu_ember_browse_steps' => "{$M}-bstep", 'stu_ember_browse_writes' => "https://{$M}.test", 'stu_ember_browse_write_log' => "{$M}-wlog",
    'stu_ember_browse_sessions' => "{$M}-acct", 'stu_ember_browse_pwm' => "{$M}-pwm", 'stu_ember_py_jobs' => "{$M}-code",
    'stu_chat_presence' => "{$M}-here", 'stu_chat_media' => "{$M}-shared", 'stu_chat_mutes' => "{$M}-muted", 'stu_ember_reputation' => "{$M}-rep",
    'stu_user_log' => "{$M}-log", 'stu_profile_photos' => "{$M}-photo", 'stu_mail_messages' => "{$M}-mail", 'stu_mail_participants' => "{$M}-thread",
    'stu_mail_threads' => "{$M}-alone",
    'stu_team_bridge_agents' => "{$M}-tci", 'stu_team_bridge_threads' => "{$M}-bthread", 'stu_team_bridge_members' => '"permission":"read"',
    'stu_team_bridge_messages' => "{$M}-bmsg", 'stu_team_bridge_receipts' => '"delivered_at":"' . $now, 'stu_team_bridge_audit' => "{$M}-r",
    'stu_team_bridge_tokens' => '"scopes":"read,confirm"', 'stu_team_bridge_oauth_invites' => '"grant_days":3',
    'stu_team_bridge_oauth_grants' => 'https://' . strtolower($M) . '.test/client.json', 'stu_team_bridge_oauth_tokens' => '"kind":"code"',
  ];
  foreach ($map as $table => $entry) {
    if ($entry['export'] === '') continue;
    $node = $section($export, $entry['export']);
    map_test($node !== null && $node !== [], "{$table}: section {$entry['export']} is empty in the copy");
    if (isset($expect[$table])) {
      map_test(str_contains((string)json_encode($node, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $expect[$table]),
        "{$table}: its row is not in {$entry['export']}");
    }
  }
  map_test(str_contains($json, "{$M}-global") && str_contains($json, '"recovery_codes_set":true') && str_contains($json, '"chat_lock_pin_set":true'),
    'other channels and the security yes/no in the copy');
  $log = $section($export, 'security.account_log');
  map_test(count($log) === 2 && $log[0]['by'] === 'an administrator' && $log[1]['by'] === 'you', 'the account log names nobody: ' . json_encode($log));

  // 8. The deletion. The rows of the other account are counted right before it.
  foreach ($others as $table => $rows) {
    foreach ($rows as $i => [$where, $params]) $others[$table][$i][2] = $count($table, $where, $params);
  }
  // What is left after a deletion: the same for the account deletion and for the clean-up of leftovers.
  $verifyDeleted = static function (array $result, string $how) use ($pdo, $map, $mine, $others, $count, $uid, $other, $s, $M,
      $muteBy, $alliance, $otherJob, $otherPy, $otherSkill, $alone, $shared, $auditByBoss, $auditSelf): void {
    map_test($result['sessions_deleted'] === 1, "{$how}: one chat deleted: " . json_encode($result['sessions_deleted']));
    foreach ($mine as $table => $rows) {
      foreach ($rows as [$where, $params]) map_test($count($table, $where, $params) === 0, "{$table}: a row of the account stays ({$where})");
    }
    foreach ($map as $table => $entry) {
      if ($table === 'stu_admin_audit') continue;
      if ($table === 'stu_account_file_erasures') {
        map_test($count($table,'subject_id = ?',[$uid])===2,'prior and new durable erasure intents outlive the deleted account');
        $queued=$pdo->prepare('SELECT manifest_json FROM stu_account_file_erasures WHERE subject_id=? AND id=?');
        $queued->execute([$uid,$result['file_erasure_id']]);$manifest=json_decode((string)$queued->fetchColumn(),true);
        map_test(($manifest['version'] ?? null)===1 && is_array($manifest['entries'] ?? null),'minimal versioned file intent retained');
        foreach ($manifest['entries'] as $entry) map_test(array_keys($entry)===['space','path'],'intent contains storage references only');
        continue;
      }
      foreach ($entry['link'] as $col) {
        $value = in_array($col, ['character_id', 'created_by_character_id'], true) ? "c_{$s}" : $uid;
        map_test($count($table, "{$col} = ?", [$value]) === 0, "{$table}.{$col} still points at the deleted account");
      }
    }
    foreach ($others as $table => $rows) {
      foreach ($rows as [$where, $params, $before]) {
        map_test($before > 0 && $count($table, $where, $params) === $before, "{$table}: a row of the other account changed ({$where})");
      }
    }
    map_test($count('stu_chat_mutes', "id = ? AND muted_by_user_id = 0 AND muted_by_character_id = ''", [$muteBy]) === 1
      && $count('stu_alliances', "id = ? AND created_by_user_id = 0 AND created_by_character_id = ''", [$alliance]) === 1
      && $count('stu_ember_browse_jobs', 'id = ? AND trigger_user_id IS NULL', [$otherJob]) === 1
      && $count('stu_ember_py_jobs', 'id = ? AND trigger_user_id IS NULL', [$otherPy]) === 1
      && $count('stu_skill_revisions', 'skill_id = ? AND rev = 2 AND user_id IS NULL', [$otherSkill]) === 1
      && $count('stu_users', 'id = ? AND root_entity_granted_by_user_id IS NULL', [$other]) === 1
      && $count('stu_user_policies', 'user_id = ? AND updated_by IS NULL', [$other]) === 1
      && $count('stu_user_model_access', 'user_id = ? AND granted_by IS NULL', [$other]) === 1
      && $count('stu_profile_photos', 'user_id = ? AND reviewed_by_user_id IS NULL', [$other]) === 1,
      'rows of others keep everything but the link to the deleted account');
    map_test($count('stu_mail_threads', 'id = ?', [$alone]) === 0 && $count('stu_mail_threads', 'id = ?', [$shared]) === 1, 'mail threads: the empty one goes');
    $st = $pdo->prepare('SELECT id, detail_json FROM stu_admin_audit WHERE id IN (?, ?) ORDER BY id');
    $st->execute([$auditByBoss, $auditSelf]);
    $kept = $st->fetchAll(PDO::FETCH_KEY_PAIR);
    map_test(count($kept) === 2 && $kept[$auditByBoss] === '{"new_level":4}' && $kept[$auditSelf] === '{"session_id":5}',
      'the log keeps its entries about the account without names: ' . json_encode($kept));
    map_test($count('stu_admin_audit', 'detail_json LIKE ? OR detail_json LIKE ?', ["%mine-{$s}%", "%{$M}%"]) === 0, 'no name of the account left in the log');
    map_test((int)$pdo->query('SELECT @@in_transaction')->fetchColumn() === 1, 'still inside the transaction (no implicit commit)');
  };
  $pdo->exec('SAVEPOINT map_before_delete');
  $verifyDeleted(coreui_account_delete_tx($pdo, $uid), 'account deletion');

  // 9. 0.9.8 (#453): the same account, deleted the way versions before 0.9.0 did: only the account row and what
  // its foreign keys take along. The leftovers are found, numbers only, and the clean-up removes them.
  $pdo->exec('ROLLBACK TO SAVEPOINT map_before_delete');
  map_test($count('stu_users', 'id = ?', [$uid]) === 1 && $count('stu_chat_messages', 'user_id = ?', [$uid]) > 0, 'back to the account before its deletion');
  $exists = '';
  try { coreui_account_orphan_clean_tx($pdo, $uid); } catch (RuntimeException $e) { $exists = $e->getMessage(); }
  map_test($exists === 'account_exists' && $count('stu_chat_messages', 'user_id = ?', [$uid]) > 0, 'an existing account is never cleaned up as a leftover');
  $before = coreui_account_orphans_report($pdo, $root);
  $pdo->prepare('DELETE FROM stu_users WHERE id = ?')->execute([$uid]);
  $found = [];
  foreach (coreui_account_orphan_scan_columns($pdo) as [$table, $column]) {
    $ids = coreui_account_orphan_column_ids($pdo, $table, $column, $uid - 1, 1);
    if (($ids[$uid] ?? 0) > 0) $found[] = "{$table}.{$column}";
  }
  foreach (['stu_console_sessions.user_id', 'stu_chat_messages.user_id', 'stu_console_media.user_id', 'ember_memories.user_id', 'stu_kv.user_id',
      'stu_ember_browse_jobs.recipient_uid', 'stu_ember_py_jobs.recipient_uid', 'stu_characters.user_id', 'stu_deep_research_runs.user_id',
      'stu_users.root_entity_granted_by_user_id', 'stu_user_policies.updated_by', 'stu_mail_participants.user_id', 'stu_alliances.created_by_user_id'] as $want) {
    map_test(in_array($want, $found, true), "the leftover scan misses {$want}: " . implode(', ', $found));
  }
  $scanned = array_map(static fn(array $c): string => $c[0] . '.' . $c[1], coreui_account_orphan_scan_columns($pdo));
  map_test(!in_array('stu_usernames.user_id', $scanned, true) && !in_array('stu_console_projects.user_id', $scanned, true)
    && in_array('stu_chat_messages.user_id', $scanned, true) && count($scanned) < count(coreui_account_orphan_columns()),
    'columns with a foreign key are not scanned: ' . implode(', ', $scanned));
  map_test(isset(coreui_account_orphan_audit_ids($pdo, $uid - 1)[$uid]), 'the log entry with names about the missing account is found');
  map_test(in_array($uid, coreui_account_orphan_next_ids($pdo, $root, $uid - 1, 1), true), 'the missing account is next above the cursor');
  $after = coreui_account_orphans_report($pdo, $root);
  map_test($after['accounts'] === $before['accounts'] + 1 && $after['rows'] > $before['rows'] && $after['audit_entries'] > $before['audit_entries']
    && !str_contains((string)json_encode($after), (string)$uid) && !str_contains((string)json_encode($after), $s),
    'the report counts the leftovers without naming them: ' . json_encode([$before, $after]));
  $verifyDeleted(coreui_account_orphan_clean_tx($pdo, $uid), 'leftover clean-up');
  map_test(coreui_account_orphan_column_ids($pdo, 'stu_chat_messages', 'user_id', $uid - 1, 1) === []
    && !isset(coreui_account_orphan_audit_ids($pdo, $uid - 1)[$uid]), 'nothing of the account is found afterwards');
} finally {
  if ($pdo->inTransaction()) $pdo->rollBack();
}
$gone = $pdo->prepare('SELECT COUNT(*) FROM stu_users WHERE id = ?');
$gone->execute([$uid]);
map_test((int)$gone->fetchColumn() === 0, 'no test account stays behind');

echo "CoreAI account data map: " . count($map) . " tables; a full account copied (every section, nothing of others, no secrets) and deleted "
  . "(account data removed, minimal erasure intents retained, others untouched, the log without names); leftovers of an incomplete deletion "
  . "counted without account numbers and cleaned up to the same result, on the database (rolled back) OK\n";
