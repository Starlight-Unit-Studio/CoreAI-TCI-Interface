<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);
$root = dirname(__DIR__);
function context_memory_test(bool $ok, string $why): void {
  if (!$ok) { fwrite(STDERR, "Core context memory FAIL: $why\n"); exit(1); }
}
function stu__log_error(array $entry): void {}
$tmp = sys_get_temp_dir() . '/coreai-context-memory-' . bin2hex(random_bytes(5));
mkdir($tmp, 0700);
$router = <<<'PHP'
<?php
$body = json_decode(file_get_contents('php://input'), true) ?: [];
header('Content-Type: application/json');
echo json_encode($_SERVER['REQUEST_URI'] === '/api/ps' ? ['models'=>[]] : [
 'model_info'=>['general.architecture'=>'fixture','fixture.context_length'=>130123],
 'parameters'=>'num_ctx 4096', 'remote_host'=>($body['model'] ?? '') === 'remote:stub' ? 'https://cloud.example.test' : '']);
PHP;
file_put_contents($tmp . '/router.php', $router);
$socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
context_memory_test(is_resource($socket), 'temporary HTTP port');
$address = stream_socket_get_name($socket, false); fclose($socket);
$server = proc_open([PHP_BINARY, '-n', '-S', $address, $tmp . '/router.php'],
  [0=>['file','/dev/null','r'],1=>['file',$tmp . '/server.log','a'],2=>['file',$tmp . '/server.log','a']], $pipes);
register_shutdown_function(static function () use ($server, $tmp): void {
  if (is_resource($server)) { proc_terminate($server); proc_close($server); }
  foreach (glob($tmp . '/*') ?: [] as $file) unlink($file);
  rmdir($tmp);
});
$ready = false;
for ($i=0; $i<40 && !$ready; $i++) {
  $probe = @stream_socket_client('tcp://' . $address, $errno, $errstr, 0.1);
  if ($probe) { fclose($probe); $ready=true; } else usleep(50000);
}
context_memory_test($ready, 'metadata stand-in starts');
define('STU_EMBER_OLLAMA_URL', 'http://' . $address . '/api/chat');
define('STU_EMBER_CACHE_DIR', $tmp);
define('STU_EMBER_MODEL', 'ember-coreui:latest');
require $root . '/api/ai_settings.php';

final class ContextMemoryPdo extends PDO {
  public bool $failMemoryWrite = false;
  public function __construct(bool $withMemory = true) {
    parent::__construct('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    $this->sqliteCreateFunction('NOW', static fn(): string => '2026-12-08 00:00:00');
    $this->exec('PRAGMA foreign_keys=ON');
    $this->exec('CREATE TABLE stu_users (id INTEGER PRIMARY KEY, is_guest INTEGER, permission_level INTEGER)');
    $this->exec('INSERT INTO stu_users VALUES (7,0,0),(8,0,2)');
    $this->exec('CREATE TABLE stu_user_ai_settings (user_id INTEGER PRIMARY KEY, system_prompt TEXT,
      memory_enabled INTEGER, thinking_enabled INTEGER, memory_limit INTEGER, num_predict INTEGER,
      temperature REAL, provider TEXT, model_override TEXT, num_ctx INTEGER NULL,
      main_language TEXT, updated_at TEXT)');
    $this->exec("INSERT INTO stu_user_ai_settings VALUES (7,'kept',1,0,16,6500,0.8,'local','qwen3.5:35b',32768,'en','now')");
    $this->exec("INSERT INTO stu_user_ai_settings VALUES (8,'other account',1,1,16,6500,1.0,'local','gemma4:e4b',NULL,'de','now')");
    $this->exec('CREATE TABLE stu_user_policies (user_id INTEGER PRIMARY KEY, tool_web INTEGER,
      tool_browse INTEGER, tool_python INTEGER, tool_image INTEGER, daily_messages INTEGER NULL,
      max_num_ctx INTEGER NULL, storage_mb INTEGER NULL, plan TEXT NULL)');
    $this->exec('INSERT INTO stu_user_policies VALUES (7,1,1,1,1,NULL,NULL,NULL,NULL)');
    if ($withMemory) $this->exec('CREATE TABLE stu_user_core_contexts (
      user_id INTEGER NOT NULL REFERENCES stu_users(id) ON DELETE CASCADE,
      core_name TEXT NOT NULL, num_ctx INTEGER NOT NULL, updated_at TEXT DEFAULT CURRENT_TIMESTAMP,
      PRIMARY KEY (user_id,core_name))');
  }
  public function prepare(string $query, array $options = []): PDOStatement|false {
    if ($this->failMemoryWrite && preg_match('~(?:INSERT INTO|DELETE FROM) stu_user_core_contexts~', $query)) {
      throw new RuntimeException('fixture_memory_write_failed');
    }
    $query = str_replace('ON DUPLICATE KEY UPDATE',
      str_contains($query, 'stu_user_core_contexts') ? 'ON CONFLICT(user_id,core_name) DO UPDATE SET'
        : 'ON CONFLICT(user_id) DO UPDATE SET', $query);
    $query = preg_replace('~VALUES\(([a-z_]+)\)~', 'excluded.$1', $query);
    return parent::prepare($query, $options);
  }
}
$pdo = new ContextMemoryPdo();
$read = static fn(int $uid = 7): array => coreui_ai_settings_load($pdo, $uid);
$choose = static fn(string $core, int $uid = 7): array => coreui_ai_settings_patch($pdo, $uid, ['model_override'=>$core]);
$save = static fn(?int $tokens, int $uid = 7): array => coreui_ai_settings_save($pdo, $uid,
  array_merge(coreui_ai_settings_load($pdo, $uid), ['num_ctx'=>$tokens]));
$rows = static fn(): array => $pdo->query('SELECT user_id,core_name,num_ctx FROM stu_user_core_contexts ORDER BY user_id,core_name')->fetchAll(PDO::FETCH_ASSOC);

context_memory_test(coreui_core_context_ready($pdo), 'new schema available');
context_memory_test(coreui_core_context_key(' Qwen3.5 ', '') === 'qwen3.5:latest'
  && coreui_core_context_key('', 'gemma4:e4b') === 'gemma4:e4b', 'canonical names and configured default');
foreach (['extern:gpt-6-luna','gemma4:31b-cloud','../invalid','bad name'] as $name) {
  context_memory_test(coreui_core_context_key($name, '') === null, 'non-local or invalid key refused');
}
$longKey = coreui_core_context_key(str_repeat('m', 160), '');
coreui_core_context_write($pdo, 8, $longKey, 4096);
context_memory_test(strlen((string)$longKey) === 167 && coreui_core_context_read($pdo, 8, $longKey) === 4096,
  'the longest valid untagged model fits after canonicalizing latest');
foreach ([[0,'qwen3.5:35b',4096], [7,'QWEN3.5:35B',4096], [7,'qwen3.5:35b',255]] as [$badUid,$badKey,$badTokens]) {
  try { coreui_core_context_write($pdo,$badUid,$badKey,$badTokens); context_memory_test(false, 'invalid preference must be refused'); }
  catch (InvalidArgumentException $e) { context_memory_test($e->getMessage() === 'invalid_core_context', 'invalid preference rejected'); }
}
$choose('gemma4:e4b');
context_memory_test($read()['num_ctx'] === null && coreui_core_context_read($pdo, 7, 'qwen3.5:35b') === 32768,
  'first upgrade switch seeds the current explicit window; an unvisited Core keeps its default');
context_memory_test($read()['system_prompt'] === 'kept' && $read()['thinking_enabled'] === false
  && $read()['main_language'] === 'en', 'menu switch changes no unrelated profile field');
$save(65536);
$choose('qwen3.5:35b');
context_memory_test($read()['num_ctx'] === 32768, 'return to Qwen restores 32K');
$choose('gemma4:e4b');
context_memory_test($read()['num_ctx'] === 65536, 'each Core has its own window');
$choose('qwen3.5:35b', 8);
context_memory_test($read(8)['num_ctx'] === null, 'another account does not inherit 32K');
$save(8192, 8);$choose('gemma4:e4b', 8);$choose('qwen3.5:35b', 8);
context_memory_test($read(8)['num_ctx'] === 8192 && coreui_core_context_read($pdo, 7, 'qwen3.5:35b') === 32768,
  'independent account preferences');
$choose('qwen3.5:35b');$save(null);$choose('gemma4:e4b');$choose('qwen3.5:35b');
context_memory_test($read()['num_ctx'] === null && coreui_core_context_read($pdo, 7, 'qwen3.5:35b') === null,
  'explicit Core default removes the old override and survives a round trip');
$save(130123);$choose('gemma4:e4b');$choose('qwen3.5:35b');
context_memory_test($read()['num_ctx'] === 130123, 'exact model-declared windows survive without rounding');
$save(32768);$choose('gemma4:e4b');
$pdo->exec('UPDATE stu_user_policies SET max_num_ctx=8192 WHERE user_id=7');
$choose('qwen3.5:35b');
context_memory_test($read()['num_ctx'] === 8192 && coreui_core_context_read($pdo, 7, 'qwen3.5:35b') === 32768,
  'current account bound applies without destroying the saved preference');
$choose('gemma4:e4b');$pdo->exec('UPDATE stu_user_policies SET max_num_ctx=NULL WHERE user_id=7');$choose('qwen3.5:35b');
context_memory_test($read()['num_ctx'] === 32768, 'restoring the account limit recovers the deliberate preference');
context_memory_test(coreui_ai_core_context_restore(32768, [], []) === null
  && coreui_ai_core_context_restore(130123, [4096,32768], []) === null,
  'operator-disabled or no-longer-supported choices are not restored');
foreach (['extern:fixture@2026','gemma4:31b-cloud','remote:stub'] as $remote) {
  $choose($remote);
  context_memory_test($read()['num_ctx'] === null, 'remote choice receives no local window');
  $choose('qwen3.5:35b');
  context_memory_test($read()['num_ctx'] === 32768, 'a remote round trip preserves the local preference');
}
$before = $rows();
coreui_ai_settings_patch($pdo, 7, ['thinking_enabled'=>true]);
context_memory_test($read()['num_ctx'] === 32768 && $rows() === $before, 'thinking-only patch leaves windows untouched');
$choose('QWEN3.5:35B');
context_memory_test($read()['num_ctx'] === 32768, 'same canonical Core keeps its window');
$choose('');$save(16384);$choose('qwen3.5:35b');$choose('');
context_memory_test($read()['num_ctx'] === 16384, 'server default has an independent remembered window');
$pdo->beginTransaction();$choose('qwen3.5:35b');
context_memory_test($pdo->inTransaction() && $read()['num_ctx'] === 32768, 'caller-owned transaction stays open');
$pdo->rollBack();
context_memory_test($read()['model_override'] === '' && $read()['num_ctx'] === 16384, 'caller rollback restores the active choice');
$before = $read();$beforeRows = $rows();$pdo->failMemoryWrite = true;
try { $save(32768); context_memory_test(false, 'failed preference write must fail the profile save'); }
catch (RuntimeException $e) { context_memory_test($e->getMessage() === 'fixture_memory_write_failed', 'actual write failure propagated'); }
$pdo->failMemoryWrite = false;
context_memory_test($read() === $before && $rows() === $beforeRows && !$pdo->inTransaction(),
  'failed preference write rolls back both current profile and memory');
$pdo->beginTransaction();
$pdo->exec("UPDATE stu_user_ai_settings SET system_prompt='caller work' WHERE user_id=7");
$outerBefore = $read(); $outerRows = $rows(); $pdo->failMemoryWrite = true;
try { $save(32768); context_memory_test(false, 'an outer transaction must see the actual write failure'); }
catch (RuntimeException $e) { context_memory_test($e->getMessage() === 'fixture_memory_write_failed', 'outer write failure propagated'); }
$pdo->failMemoryWrite = false;
context_memory_test($pdo->inTransaction() && $read() === $outerBefore && $rows() === $outerRows,
  'a failed nested save restores both settings without discarding earlier caller work');
$pdo->rollBack();
context_memory_test($read() === $before, 'the caller still controls its own rollback');
$choose('qwen3.5:35b');
define('STU_CHAT_LIB', 1);
require $root . '/api/chat.php';
unset($GLOBALS['COREUI_AI_NUM_CTX_FIXED']);
$active = coreui_ai_runtime_apply($pdo, 7);
context_memory_test($active['model_override'] === 'qwen3.5:35b'
  && (ember_ollama_known_good_options('qwen3.5:35b')['num_ctx'] ?? null) === 32768,
  'restored Qwen preference reaches the real request option builder');
$choose('gemma4:e4b');
$pinned = coreui_ai_runtime_apply($pdo, 7);
context_memory_test($pinned['model_override'] === 'qwen3.5:35b' && $pinned['num_ctx'] === 32768,
  'a Core change does not replace an active run snapshot');
unset($GLOBALS['COREUI_AI_NUM_CTX_FIXED']);
context_memory_test(coreui_ai_runtime_apply($pdo, 7)['num_ctx'] === 65536,
  'the next run receives the restored window of the newly selected Core');
$pdo->exec('DELETE FROM stu_users WHERE id=8');
context_memory_test(coreui_core_context_read($pdo, 8, 'qwen3.5:35b') === null, 'account deletion cascades to its preferences');
$legacy = new ContextMemoryPdo(false);
coreui_ai_settings_patch($legacy, 7, ['model_override'=>'gemma4:e4b']);
context_memory_test(!coreui_core_context_ready($legacy) && coreui_ai_settings_load($legacy, 7)['num_ctx'] === null,
  'pre-migration installations retain the existing default-reset behavior');
$migration = (string)file_get_contents($root . '/database/migrations/068_core_context_preferences.sql');
context_memory_test(str_contains($migration, 'PRIMARY KEY (user_id, core_name)') && str_contains($migration, 'ON DELETE CASCADE')
  && str_contains($migration, "'068_core_context_preferences'"), 'migration binds preferences to their account and records its version');

// On an installed database, use the actual MariaDB statements in a rolled-back transaction.
// The loopback metadata above stays independent of the installation's inference service.
if (is_file($root . '/api/config.local.php') || getenv('COREUI_SELFTEST_DB') === '1') {
  require_once $root . '/api/helpers.php';
  $db = stu_pdo();
  context_memory_test(coreui_core_context_ready($db), 'migration 068 must be applied');
  stu_app_settings_install($db); // DDL must happen before the transaction.
  $db->beginTransaction();
  try {
    $a = random_int(1500000000, 1900000000);
    $b = $a + 1;
    $name = bin2hex(random_bytes(6));
    $insert = $db->prepare('INSERT INTO stu_users (id,username,password_hash,is_guest,permission_level) VALUES (?,?,NULL,0,4)');
    $insert->execute([$a, "context-a-{$name}@coreui.invalid"]);
    $insert->execute([$b, "context-b-{$name}@coreui.invalid"]);
    coreui_ai_settings_save($db, $a, ['model_override'=>'qwen3.5:35b', 'num_ctx'=>32768]);
    coreui_ai_settings_save($db, $b, ['model_override'=>'qwen3.5:35b', 'num_ctx'=>8192]);
    try {
      coreui_core_context_transaction($db, $a, true, static function () use ($db, $a): void {
        coreui_ai_settings_save($db, $a, ['model_override'=>'qwen3.5:35b', 'num_ctx'=>4096]);
        throw new RuntimeException('fixture_nested_failure');
      });
      context_memory_test(false, 'MariaDB: nested failure must propagate');
    } catch (RuntimeException $e) {
      context_memory_test($e->getMessage() === 'fixture_nested_failure', 'MariaDB: nested failure propagated');
    }
    context_memory_test($db->inTransaction() && coreui_ai_settings_load($db, $a)['num_ctx'] === 32768
      && coreui_core_context_read($db, $a, 'qwen3.5:35b') === 32768
      && coreui_core_context_read($db, $b, 'qwen3.5:35b') === 8192,
      'MariaDB: savepoints undo both writes and retain earlier caller work');
    coreui_ai_settings_patch($db, $a, ['model_override'=>'gemma4:e4b']);
    context_memory_test(coreui_ai_settings_load($db, $a)['num_ctx'] === null, 'MariaDB: an unvisited Core keeps its default');
    coreui_ai_settings_save($db, $a, ['model_override'=>'gemma4:e4b', 'num_ctx'=>65536]);
    coreui_ai_settings_patch($db, $a, ['model_override'=>'qwen3.5:35b']);
    context_memory_test(coreui_ai_settings_load($db, $a)['num_ctx'] === 32768
      && coreui_core_context_read($db, $b, 'qwen3.5:35b') === 8192, 'MariaDB: native upsert, restore and account isolation');
    coreui_ai_settings_save($db, $a, ['model_override'=>'qwen3.5:35b', 'num_ctx'=>16384]);
    context_memory_test(coreui_core_context_read($db, $a, 'qwen3.5:35b') === 16384, 'MariaDB: update an existing preference');
    coreui_ai_settings_save($db, $a, ['model_override'=>'qwen3.5:35b', 'num_ctx'=>null]);
    coreui_ai_settings_patch($db, $a, ['model_override'=>'gemma4:e4b']);
    coreui_ai_settings_patch($db, $a, ['model_override'=>'qwen3.5:35b']);
    context_memory_test(coreui_ai_settings_load($db, $a)['num_ctx'] === null
      && coreui_core_context_read($db, $a, 'qwen3.5:35b') === null, 'MariaDB: explicit default survives switching');
    $db->prepare('DELETE FROM stu_users WHERE id=?')->execute([$b]);
    context_memory_test(coreui_core_context_read($db, $b, 'qwen3.5:35b') === null, 'MariaDB: the real foreign key erases preferences');
    context_memory_test($db->inTransaction(), 'MariaDB: helpers retain the caller transaction');
  } finally {
    if ($db->inTransaction()) $db->rollBack();
  }
  $check = $db->prepare('SELECT COUNT(*) FROM stu_users WHERE id IN (?,?)');
  $check->execute([$a,$b]);
  context_memory_test((int)$check->fetchColumn() === 0, 'MariaDB: no test account remains');
  echo "CoreAI context memory: real database round trips, native upserts, foreign key and rollback OK\n";
}
echo "CoreAI context memory: upgrade seed, per-account/Core choices, defaults, exact windows, limits, remote isolation, atomic rollback and deletion OK\n";
