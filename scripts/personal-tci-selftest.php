<?php
declare(strict_types=1);
// CoreAI 0.9.64: the personal TCI (api/personal_tci_store.php, api/personal_tci.php, migration 075).
//   php scripts/personal-tci-selftest.php
// Offline (SQLite in memory): the owner's switch fails closed, what a person may set (name, role,
// instructions, the memory choice), who may use the area (no guest, nobody while it is switched off,
// deleting stays possible), when a request of the TCI is refused, the request's speaker and the
// identity functions of api/chat.php (id, name, speaker, which memories a request reads, its system
// text), the TCI's own system text (first person, not Mara, the person's instructions last, the tool
// protocol of the operator Modelfile read only), its memories kept apart from every other account's,
// a conversation whose TCI is gone, the migration (additive only) and the wiring of every endpoint.
// 0.9.65: the ready TCI (made once, named TCI or the next free name, never for a guest, never while the area
// is off, only from the TCI's page), its pet (never Mara's, an own pet only while it exists, the
// preselected one when nothing or a gone pet is stored, kept when a request names none), migration 076
// (additive) and, on the database, the ready TCI, its pet in the export and a new one after a deletion.
// 0.9.66: how it talks (like a person in a chat: short, no headings by default, mood, own opinion, honest that
// it is a TCI), its personality in the person's words with four presets (stored only for its own account,
// the preselected one as NULL, never without migration 077), the order in its system text, the answer style
// block of a TCI turn (Mara's unchanged), migration 077 (additive) and, on the database, its personality.
// 0.9.67: the Core the owner chooses for every TCI (an installed Core of this server, never an external one; the
// person's choice in Mara's chat does not apply), the turn's settings on that Core, thought text that never reaches
// the chat, small talk without a knowledge search, migration 078 (additive), the wiring of the one chat (refused
// chat actions, the browser task in the TCI's voice, lines stored under Mara's id on the assistant's side) and, in a
// throwaway test database, the one chat: the once-only removal of the earlier test conversations with the memories
// noted in them (never while it works, never a chat made later), one chat for two tabs, an archived or gone chat.
// 0.9.68: its activities (api/personal_tci_activities.php): the status of a request from its newest run and its browser or
// research task (attention while the browser waits for the person or a plan waits for their start), the title from the
// person's own words, a store that only reads, the endpoint's two actions and, on the database (rolled back): small talk,
// a loaded skill and the lookups that run on their own are no activity, a tool step, a recorded tool or file step, a browser
// and a research task make one, each status from real rows (a lost worker settled as paused first), a question changed or
// deleted, another account and Mara's chats out of reach, the open ones always in the list of the 50 updated last, and the
// history in its order with the browser's own steps, at most the newest 150.
// With a database (api/config.local.php, or COREUI_SELFTEST_DB=1 with COREUI_DB_* set): migration 075,
// creating and changing the TCI, one per account, the name rules, its conversations apart from Mara's
// chats, every request on them bound to the TCI, another account out of reach, its memories, pause and
// the owner's switch, the picture slot, the export, the deletion and the account deletion, inside a
// transaction that is rolled back. Deleting a TCI with conversations commits (the chats' own deletion
// opens its own transaction), so that part runs only in a database whose name ends in _test or
// _selftest (CI, a throwaway test database), never in a production one; its rows are removed at the end.
// Synthetic accounts only. No real TCI, no network, no Core.
if (PHP_SAPI !== 'cli') exit(1);
$root = dirname(__DIR__);
require_once $root . '/api/pets_store.php';
require_once $root . '/api/personal_tci_store.php';
require_once $root . '/api/memory_origin.php';

function tci_test(bool $ok, string $why): void {
  if (!$ok) { fwrite(STDERR, "Personal TCI FAIL: {$why}\n"); exit(1); }
}

/** Runs $fn and expects the refusal $reason with HTTP status $status. */
function tci_refused(callable $fn, string $reason, int $status, string $why): void {
  try {
    $fn();
  } catch (CoreuiTciError $e) {
    tci_test($e->reason === $reason && $e->status === $status, "{$why}: got {$e->reason}/{$e->status}, wanted {$reason}/{$status}");
    return;
  }
  tci_test(false, "{$why}: accepted, wanted {$reason}/{$status}");
}

/** Loads functions of api/chat.php without starting the endpoint (like scripts/memory-origin-selftest.php). */
function tci_chat_load(string $root, array $wanted): void {
  $tokens = token_get_all((string)file_get_contents($root . '/api/chat.php'));
  $found = [];
  for ($i = 0; $i < count($tokens); $i++) {
    if (!is_array($tokens[$i]) || $tokens[$i][0] !== T_FUNCTION) continue;
    $j = $i + 1;
    while (is_array($tokens[$j]) && $tokens[$j][0] === T_WHITESPACE) $j++;
    if (!is_array($tokens[$j]) || !in_array($tokens[$j][1], $wanted, true)) continue;
    $name = $tokens[$j][1];
    $code = ''; $depth = 0; $opened = false;
    for (; $i < count($tokens); $i++) {
      $token = $tokens[$i];
      $code .= is_array($token) ? $token[1] : $token;
      if ($token === '{' || (is_array($token) && in_array($token[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))) { $depth++; $opened = true; }
      if ($token === '}') $depth--;
      if ($opened && $depth === 0) break;
    }
    eval($code);
    $found[] = $name;
  }
  $missing = array_diff($wanted, $found);
  tci_test($missing === [], 'identity functions found in api/chat.php (' . implode(', ', $missing) . ')');
}

/** SQLite in memory with the few MariaDB functions the store uses. */
final class TciLitePdo extends PDO {
  public function __construct() {
    parent::__construct('sqlite::memory:');
    $this->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $this->sqliteCreateFunction('UNIX_TIMESTAMP', static fn($v): int => $v === null ? 0 : (int)strtotime((string)$v . ' UTC'), 1);
    $this->sqliteCreateFunction('NOW', static fn(): string => '2026-12-29 12:00:00', 0);
  }
}

function tci_lite(bool $schema = true, bool $pet = false, bool $personality = false): TciLitePdo {
  // Every one is kept: the store caches what a connection holds by its object id, and a freed one's id comes back.
  static $keep = [];
  $pdo = $keep[] = new TciLitePdo();
  $pdo->exec('CREATE TABLE stu_app_settings (k TEXT PRIMARY KEY, value TEXT NOT NULL)');
  $pdo->exec('CREATE TABLE stu_users (id INTEGER PRIMARY KEY, username TEXT, is_guest INTEGER NOT NULL DEFAULT 0)');
  $pdo->exec("INSERT INTO stu_users (id, username, is_guest) VALUES (7, 'test-a', 0), (8, 'test-b', 0), (9, 'test-guest', 1)");
  $pdo->exec('CREATE TABLE stu_characters (id TEXT PRIMARY KEY, user_id INTEGER NOT NULL, name TEXT NOT NULL)');
  $pdo->exec("INSERT INTO stu_characters (id, user_id, name) VALUES ('ch_a', 7, 'Alex Test')");
  if ($schema) {
    $pdo->exec("CREATE TABLE stu_personal_tcis (id TEXT PRIMARY KEY, user_id INTEGER NOT NULL UNIQUE, name TEXT NOT NULL,
      role TEXT NOT NULL DEFAULT '', instructions TEXT NULL, status TEXT NOT NULL DEFAULT 'active', home_screen INTEGER NOT NULL DEFAULT 0,
      read_account_memories INTEGER NOT NULL DEFAULT 0, created_at TEXT NOT NULL DEFAULT '2026-12-29 10:00:00',
      updated_at TEXT NOT NULL DEFAULT '2026-12-29 10:00:00')");
    // 0.9.65: migration 076, and the account's own pets (migration 034) for the pet choice.
    if ($pet) $pdo->exec('ALTER TABLE stu_personal_tcis ADD COLUMN pet TEXT NULL');
    // 0.9.66: migration 077.
    if ($personality) $pdo->exec('ALTER TABLE stu_personal_tcis ADD COLUMN personality TEXT NULL');
    $pdo->exec('CREATE TABLE stu_user_pets (id INTEGER PRIMARY KEY, user_id INTEGER NOT NULL, name TEXT NOT NULL, description TEXT NOT NULL DEFAULT \'\',
      stored_name TEXT NOT NULL, mime_type TEXT NOT NULL, frames INTEGER NOT NULL, frame_px INTEGER NOT NULL, file_size INTEGER NOT NULL DEFAULT 0,
      created_at TEXT NOT NULL DEFAULT \'2026-12-29 10:00:00\')');
    $pdo->exec("INSERT INTO stu_user_pets (id, user_id, name, stored_name, mime_type, frames, frame_px) VALUES
      (5, 7, 'Eigenes Testpet', 'pet_00000000000000000000000000000005.png', 'image/png', 6, 32),
      (6, 8, 'Fremdes Testpet', 'pet_00000000000000000000000000000006.png', 'image/png', 6, 32)");
    $pdo->exec('CREATE TABLE stu_console_sessions (id TEXT PRIMARY KEY, user_id INTEGER NOT NULL, personal_tci_id TEXT NULL, archived_at TEXT NULL)');
  }
  return $pdo;
}

$tciA = ['id' => 'tci_0123456789abcdef01234567', 'user_id' => 7, 'name' => 'Nova', 'role' => 'Planerin für Reisen',
  'instructions' => "Antworte knapp.\nNenne Quellen.", 'status' => 'active', 'home_screen' => false,
  'read_account_memories' => false, 'created_ts' => 0, 'updated_ts' => 0];
$forbiddenWord = 'Mode' . 'll';
$longDash = '/[\x{2013}\x{2014}]/u';

// --- 1. What a person may set. ---
tci_test(coreui_tci_text(null, 10, false) === '', 'no value is an empty text');
tci_test(coreui_tci_text("  Nova   Sternlicht  ", 48, false) === 'Nova Sternlicht', 'a one-line text is trimmed and its spaces joined');
tci_test(coreui_tci_text("Zeile 1\r\nZeile 2\n", 100, true) === "Zeile 1\nZeile 2", 'instructions keep their lines');
tci_test(coreui_tci_text(str_repeat('ä', 48), 48, false) === str_repeat('ä', 48), 'the limit counts characters, not bytes');
tci_refused(static fn() => coreui_tci_text(str_repeat('ä', 49), 48, false), 'too_long', 422, 'one character over the limit');
foreach (["a\nb", "a\tb", "a\x00b", "a\x7Fb"] as $bad) {
  tci_refused(static fn() => coreui_tci_text($bad, 48, false), 'invalid_input', 422, 'a control character in a one-line text: ' . json_encode($bad));
}
tci_refused(static fn() => coreui_tci_text("a\x01b", 100, true), 'invalid_input', 422, 'a control character in the instructions');
foreach ([5, ['x'], true, "\xC3\x28"] as $bad) {
  tci_refused(static fn() => coreui_tci_text($bad, 48, false), 'invalid_input', 422, 'not a UTF-8 text: ' . json_encode(is_string($bad) ? bin2hex($bad) : $bad));
}
$in = coreui_tci_input(['name' => ' Nova ', 'role' => 'Planerin', 'instructions' => 'Knapp.', 'read_account_memories' => true]);
tci_test($in === ['name' => 'Nova', 'role' => 'Planerin', 'instructions' => 'Knapp.', 'read_account_memories' => true, 'pet' => null], 'the input as stored');
tci_test(coreui_tci_input(['name' => 'Nova', 'pet' => 'komet'])['pet'] === 'komet' && coreui_tci_input(['name' => 'Nova', 'pet' => 'u5'])['pet'] === 'u5'
  && coreui_tci_input(['name' => 'Nova', 'pet' => 'none'])['pet'] === 'none' && coreui_tci_input(['name' => 'Nova', 'pet' => 'op-luma-2'])['pet'] === 'op-luma-2',
  'the pet as named: a built-in, an own, a library pet or none');
foreach ([5, true, ['nova'], 'Nova', ' nova', '0u', '-nova', 'a b', '../nova', 'u5/', '', str_repeat('n', 40)] as $bad) {
  tci_refused(static fn() => coreui_tci_input(['name' => 'Nova', 'pet' => $bad]), 'invalid_input', 422, 'a pet is a short id only: ' . json_encode($bad));
}
tci_test(coreui_tci_input(['name' => 'Nova'])['read_account_memories'] === false, 'Mara\'s memories stay closed unless the person allows them');
tci_refused(static fn() => coreui_tci_input(['name' => '   ']), 'name_required', 422, 'a name is required');
foreach (['Mara', 'mara', 'MARA THORNE', 'Mara  Thorne', 'Ember', 'ember'] as $reserved) {
  tci_refused(static fn() => coreui_tci_input(['name' => $reserved]), 'name_reserved', 422, "Mara's name is not the TCI's: {$reserved}");
}
tci_test(coreui_tci_input(['name' => 'Marabel'])['name'] === 'Marabel', 'a name that only starts like Mara\'s is fine');
foreach (['1', 1, 'true', null] as $bad) {
  if ($bad === null) continue;
  tci_refused(static fn() => coreui_tci_input(['name' => 'Nova', 'read_account_memories' => $bad]), 'invalid_input', 422, 'the memory choice is true or false only: ' . json_encode($bad));
}
tci_refused(static fn() => coreui_tci_input(['name' => 'Nova', 'role' => str_repeat('r', 161)]), 'too_long', 422, 'the role has 160 characters at most');
tci_refused(static fn() => coreui_tci_input(['name' => 'Nova', 'instructions' => str_repeat('i', 4001)]), 'too_long', 422, 'the instructions have 4000 characters at most');
tci_test(COREUI_TCI_NAME_MAX === 48 && COREUI_TCI_ROLE_MAX === 160 && COREUI_TCI_INSTRUCTIONS_MAX === 4000, 'the limits the page shows');

// --- 2. The owner's switch: on without a saved value, off when the saved value cannot be read. ---
$lite = tci_lite();
tci_test(coreui_tci_settings($lite) === ['enabled' => true, 'saved' => false, 'core' => ''], 'no saved value: on, with the standard Core');
foreach (['kaputt', '{}', '[]', '{"version":2,"enabled":true}', '{"version":1}', '{"version":1,"enabled":"yes"}', '{"version":1,"enabled":1}', '{"version":"1","enabled":true}'] as $raw) {
  $lite->prepare('INSERT OR REPLACE INTO stu_app_settings (k, value) VALUES (?, ?)')->execute([COREUI_TCI_SETTING, $raw]);
  tci_test(coreui_tci_settings($lite) === ['enabled' => false, 'saved' => true, 'core' => ''], 'a broken saved value switches the area off: ' . $raw);
}
$lite->prepare('INSERT OR REPLACE INTO stu_app_settings (k, value) VALUES (?, ?)')->execute([COREUI_TCI_SETTING, '']);
tci_test(coreui_tci_settings($lite)['enabled'] === true, 'an empty saved value: on');
tci_test(coreui_tci_settings_save($lite, false) === ['enabled' => false, 'saved' => true, 'core' => ''], 'switched off');
$saved = json_decode((string)$lite->query("SELECT value FROM stu_app_settings WHERE k = 'personal_tci'")->fetchColumn(), true);
tci_test($saved['version'] === 1 && $saved['enabled'] === false && preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', $saved['updated_at']) === 1
  && count($saved) === 3, 'the saved value holds the version, the switch and the time, nothing else');
tci_test(coreui_tci_settings_save($lite, true)['enabled'] === true, 'switched on again');
tci_test(coreui_tci_settings(new TciLitePdo())['enabled'] === true, 'no settings table yet: on (Admin Core creates it)');

// --- 2b. 0.9.67: the Core every TCI answers with, chosen by the owner (never by the accounts). ---
foreach (['ember-coreui:latest', 'gemma4:26b-cloud', 'library/qwen3:8b', 'a.b_c-d:e', 'extern:anbieter/core', 'extern:core@2025+v1'] as $core) {
  tci_test(coreui_tci_core_valid($core), 'a Core name of this server is valid: ' . $core);
}
foreach (['', 'extern:', 'extern: core', 'extern:bad name', 'EXTERN:x', 'core mit leerzeichen', "core\n", str_repeat('a', 161), 'ü-core'] as $core) {
  tci_test(!coreui_tci_core_valid($core), 'not a Core for the TCIs: ' . json_encode($core));
}
$saved = coreui_tci_settings_save($lite, true, 'gemma4:26b-cloud');
tci_test($saved === ['enabled' => true, 'saved' => true, 'core' => 'gemma4:26b-cloud'], 'the owner gives the TCIs a Core');
$raw = json_decode((string)$lite->query("SELECT value FROM stu_app_settings WHERE k = 'personal_tci'")->fetchColumn(), true);
tci_test($raw['version'] === 1 && $raw['enabled'] === true && $raw['core'] === 'gemma4:26b-cloud' && count($raw) === 4,
  'the saved value stays version 1 with one more key (an earlier version still reads the switch)');
tci_test(coreui_tci_settings_save($lite, false)['core'] === 'gemma4:26b-cloud', 'switching keeps the chosen Core');
tci_test(coreui_tci_settings_save($lite, true, '')['core'] === '' && !array_key_exists('core',
  json_decode((string)$lite->query("SELECT value FROM stu_app_settings WHERE k = 'personal_tci'")->fetchColumn(), true)),
  'the standard Core again: no Core stored');
tci_test(coreui_tci_settings_save($lite, true, 'extern:anbieter/core')['core'] === 'extern:anbieter/core'
  && coreui_tci_turn_core($lite) === 'extern:anbieter/core', 'an external Core choice persists');
coreui_tci_settings_save($lite, true, '');
$threw = '';
try { coreui_tci_settings_save($lite, true, 'extern:bad name'); } catch (InvalidArgumentException $e) { $threw = $e->getMessage(); }
tci_test($threw === 'invalid_core' && coreui_tci_settings($lite)['core'] === '', 'an invalid external Core is refused and nothing changes');
$lite->prepare('INSERT OR REPLACE INTO stu_app_settings (k, value) VALUES (?, ?)')->execute([COREUI_TCI_SETTING, '{"version":1,"enabled":true,"core":"extern:bad name"}']);
tci_test(coreui_tci_settings($lite) === ['enabled' => true, 'saved' => true, 'core' => ''], 'a stored value that is no Core of this server: the standard Core');
$admin = coreui_tci_admin_state($lite);
tci_test($admin['core'] === '' && $admin['standard_core'] === coreui_tci_standard_core() && $admin['standard_core'] !== '',
  'Admin Core sees the chosen Core and the standard Core');
tci_test(coreui_tci_turn_core($lite) === coreui_tci_standard_core(), 'no Core chosen: a TCI turn runs on the standard Core');
coreui_tci_settings_save($lite, true, 'gemma4:26b-cloud');
tci_test(coreui_tci_turn_core($lite) === 'gemma4:26b-cloud', 'a chosen Core: a TCI turn runs on it');
coreui_tci_settings_save($lite, true, '');
// What a TCI turn sees of the turn's settings: its Core with that Core's own window, never the person's Mara choice.
$person = ['model_override' => 'extern:anbieter/core', 'context_model' => 'extern:anbieter/core', 'num_ctx' => 65536,
  'provider' => 'external', 'external' => ['id' => 'x'], 'external_unavailable' => 'core_not_offered', 'thinking_enabled' => false];
coreui_tci_bind(null);
tci_test(coreui_tci_runtime_settings($person) === $person, 'Mara\'s chat: the person\'s settings stay as they are');
coreui_tci_bind($tciA + ['person_name' => 'Alex Test', 'turn_core' => 'gemma4:26b-cloud']);
$turn = coreui_tci_runtime_settings($person);
tci_test($turn['model_override'] === 'gemma4:26b-cloud' && $turn['context_model'] === 'gemma4:26b-cloud' && $turn['num_ctx'] === null
  && $turn['provider'] === 'local' && $turn['external'] === null && $turn['external_unavailable'] === '' && $turn['thinking_enabled'] === false,
  'a TCI turn: the owner\'s Core with its own window, no external Core, the person\'s other settings kept');
$apiCore = ['model'=>'anbieter/core','base_url'=>'https://example.test/v1','label'=>'test','context_tokens'=>32768];
$apiBinding = ['turn_core'=>'extern:anbieter/core','turn_local_core'=>'ember-coreui:latest'];
coreui_tci_bind($tciA + $apiBinding + ['turn_external'=>$apiCore]);
$turn = coreui_tci_runtime_settings($person);
tci_test($turn['provider']==='external' && $turn['external']===$apiCore && $turn['num_ctx']===null
  && $turn['external_unavailable']==='' && $turn['thinking_enabled']===false, 'the TCI selects its granted API Core, not the Mara choice');
coreui_tci_bind($tciA + $apiBinding + ['turn_external'=>null,'turn_external_unavailable'=>'core_not_released']);
$turn = coreui_tci_runtime_settings($person);
tci_test($turn['provider']==='local' && $turn['external']===null && $turn['model_override']==='ember-coreui:latest'
  && $turn['external_unavailable']==='core_not_released', 'a denied TCI API choice falls back to local');
coreui_tci_bind($tciA + $apiBinding + ['turn_external'=>['model'=>'other-model']+$apiCore]);
tci_test(coreui_tci_runtime_settings($person)['external']===null, 'a mismatched API descriptor is refused');
coreui_tci_bind($tciA);
tci_test(coreui_tci_runtime_settings($person)['model_override'] === coreui_tci_standard_core(), 'a TCI without a known Core: the standard Core');
coreui_tci_bind(null);

// --- 3. Who may use the area. ---
$noSchema = tci_lite(false);
tci_test(!coreui_tci_schema_ready($noSchema) && coreui_tci_schema_ready($lite), 'the area needs migration 075');
tci_test(coreui_tci_admin_state($noSchema) === ['schema_ready' => false, 'enabled' => false, 'saved' => false, 'tci_count' => 0,
  'core' => '', 'standard_core' => coreui_tci_standard_core()], 'Admin Core without the migration');
tci_refused(static fn() => coreui_tci_gate($lite, 0), 'not_authenticated', 401, 'nobody signed in');
tci_refused(static fn() => coreui_tci_gate($noSchema, 7), 'migration_required', 503, 'without migration 075');
tci_refused(static fn() => coreui_tci_gate($lite, 9), 'guest_not_allowed', 403, 'a guest has no TCI');
tci_refused(static fn() => coreui_tci_gate($lite, 9, true), 'guest_not_allowed', 403, 'a guest deletes none either');
tci_refused(static fn() => coreui_tci_gate($lite, 404), 'guest_not_allowed', 403, 'an account that cannot be found is treated like a guest');
coreui_tci_gate($lite, 7);
coreui_tci_settings_save($lite, false);
tci_refused(static fn() => coreui_tci_gate($lite, 7), 'personal_tci_disabled', 403, 'switched off by the owner');
coreui_tci_gate($lite, 7, true);
tci_refused(static fn() => coreui_tci_save($lite, 7, ['name' => 'Nova']), 'personal_tci_disabled', 403, 'no TCI is made while the area is off');
coreui_tci_settings_save($lite, true);
tci_refused(static fn() => coreui_tci_save($lite, 7, ['name' => ' alex  TEST ']), 'name_taken', 422, 'never the person\'s own name');
tci_refused(static fn() => coreui_tci_save($lite, 9, ['name' => 'Nova']), 'guest_not_allowed', 403, 'a guest makes no TCI');

// --- 4. The store on SQLite: one TCI per account, pause, home screen, a conversation whose TCI is gone. ---
$made = coreui_tci_save($lite, 7, ['name' => 'Nova', 'role' => 'Planerin', 'instructions' => 'Knapp.']);
tci_test(preg_match('/^tci_[0-9a-f]{24}$/', $made['id']) === 1 && $made['user_id'] === 7 && $made['name'] === 'Nova'
  && $made['status'] === 'active' && $made['home_screen'] === false && $made['read_account_memories'] === false, 'a TCI is made');
$changed = coreui_tci_save($lite, 7, ['name' => 'Nova Stern', 'role' => '', 'read_account_memories' => true]);
tci_test($changed['id'] === $made['id'] && $changed['name'] === 'Nova Stern' && $changed['role'] === '' && $changed['instructions'] === ''
  && $changed['read_account_memories'] === true, 'saving again changes the same TCI');
tci_test((int)$lite->query('SELECT COUNT(*) FROM stu_personal_tcis WHERE user_id = 7')->fetchColumn() === 1, 'one TCI per account');
tci_test(coreui_tci_for_user($lite, 8) === null && coreui_tci_for_user($lite, 0) === null, 'another account has none');
tci_refused(static fn() => coreui_tci_require($lite, 8), 'tci_not_found', 404, 'another account cannot reach it');
tci_test(coreui_tci_set_status($lite, 7, 'paused')['status'] === 'paused', 'paused');
tci_refused(static fn() => coreui_tci_set_status($lite, 7, 'deleted'), 'invalid_input', 422, 'only paused or active');
tci_test(coreui_tci_set_status($lite, 7, 'active')['status'] === 'active', 'resumed');
tci_test(coreui_tci_set_home($lite, 7, true)['home_screen'] === true && coreui_tci_set_home($lite, 7, false)['home_screen'] === false, 'home screen on and off');
tci_test(coreui_tci_admin_state($lite) === ['schema_ready' => true, 'enabled' => true, 'saved' => true, 'tci_count' => 1,
  'core' => '', 'standard_core' => coreui_tci_standard_core()], 'Admin Core counts TCIs and names the Core, nothing else');
$lite->prepare('INSERT INTO stu_console_sessions (id, user_id, personal_tci_id) VALUES (?, 7, NULL), (?, 7, ?), (?, 7, ?), (?, 8, ?)')
  ->execute(['cs_mara', 'cs_tci', $made['id'], 'cs_gone', 'tci_ffffffffffffffffffffffff', 'cs_other', $made['id']]);
tci_test(coreui_tci_for_session($lite, 7, 'cs_mara') === null, 'a chat with Mara has no TCI');
$bound = coreui_tci_for_session($lite, 7, 'cs_tci');
tci_test($bound !== null && $bound['id'] === $made['id'] && $bound['name'] === 'Nova Stern' && empty($bound['missing'])
  && array_key_exists('person_name', $bound), 'a conversation of the TCI has it');
$gone = coreui_tci_for_session($lite, 7, 'cs_gone');
tci_test($gone !== null && !empty($gone['missing']) && $gone['status'] === 'paused' && $gone['id'] === 'tci_ffffffffffffffffffffffff',
  'a conversation whose TCI is gone gets a stand-in, never Mara');
tci_test(coreui_tci_for_session($lite, 8, 'cs_tci') === null && coreui_tci_for_session($lite, 8, 'cs_other')['missing'] === true,
  'another account never gets this account\'s TCI');
tci_test(coreui_tci_session_ids($lite, 7, $made['id']) === ['cs_tci'], 'the TCI\'s conversations');
tci_test(coreui_tci_session_speaker_id($lite, 7, 'cs_tci', 'ember') === $made['id'] && coreui_tci_session_speaker_id($lite, 7, 'cs_mara', 'ember') === 'ember',
  'whose messages a conversation holds');
tci_test(coreui_tci_session_speaker_lower($lite, 7, 'cs_tci', 'ember', 'Mara') === [$made['id'], 'nova stern']
  && coreui_tci_session_speaker_lower($lite, 7, 'cs_mara', 'Ember', 'Mara') === ['ember', 'mara'], 'speaker in lower case');
tci_test(coreui_tci_bind_session($lite, 7, 'cs_tci')['id'] === $made['id'] && coreui_tci_current()['id'] === $made['id'], 'a request binds to its TCI');
tci_test(coreui_tci_bind_session($lite, 7, 'cs_mara') === null && coreui_tci_current() === null, 'and back to Mara');
tci_refused(static fn() => coreui_tci_delete($lite, 7, 'Nova'), 'confirm_name_mismatch', 422, 'deleting needs the whole name');
tci_refused(static fn() => coreui_tci_delete($lite, 7, ''), 'confirm_name_mismatch', 422, 'deleting needs a name');

// --- 4b. 0.9.65: the ready TCI and its pet. ---
$ready = tci_lite();
tci_test(!coreui_tci_pet_ready($ready), 'without migration 076 there is no pet column');
$first = coreui_tci_ensure($ready, 8);
tci_test($first !== null && preg_match('/^tci_[0-9a-f]{24}$/', $first['id']) === 1 && $first['name'] === 'TCI' && $first['role'] === ''
  && $first['instructions'] === '' && $first['read_account_memories'] === false && $first['status'] === 'active' && $first['home_screen'] === false,
  'a ready TCI named TCI: no role, no instructions, Mara\'s memories closed');
tci_test(coreui_tci_ensure($ready, 8)['id'] === $first['id'] && (int)$ready->query('SELECT COUNT(*) FROM stu_personal_tcis WHERE user_id = 8')->fetchColumn() === 1,
  'asking again keeps the same one');
$view = coreui_tci_public($ready, $first);
tci_test(is_array($view['pet']) && $view['pet']['id'] === 'nova' && $view['pet_choice'] === 'nova' && str_ends_with($view['pet']['url'], '/nova.png'),
  'its pet is the preselected one, also without migration 076');
tci_refused(static fn() => coreui_tci_save($ready, 8, ['name' => 'TCI', 'pet' => 'komet']), 'migration_required', 503, 'a pet choice needs migration 076');
tci_test(coreui_tci_save($ready, 8, ['name' => 'Lumen'])['name'] === 'Lumen', 'without a pet choice it saves without migration 076');
tci_test(coreui_tci_ensure($ready, 9) === null && (int)$ready->query('SELECT COUNT(*) FROM stu_personal_tcis WHERE user_id = 9')->fetchColumn() === 0,
  'a guest gets no ready TCI');
tci_test(coreui_tci_ensure($ready, 0) === null && coreui_tci_ensure($ready, 404) === null, 'nobody signed in, an account that cannot be found: none');
tci_test(coreui_tci_ensure(tci_lite(false), 7) === null, 'without migration 075: none');
$off = tci_lite();
coreui_tci_settings_save($off, false);
tci_test(coreui_tci_ensure($off, 7) === null && (int)$off->query('SELECT COUNT(*) FROM stu_personal_tcis')->fetchColumn() === 0, 'switched off: none is made');
// The name: TCI, unless a character of the account is called so.
$names = tci_lite(true, true);
$names->exec("INSERT INTO stu_characters (id, user_id, name) VALUES ('ch_t1', 7, ' tci '), ('ch_t2', 8, 'TCI'), ('ch_t3', 8, 'meine tci')");
tci_test(coreui_tci_ensure($names, 7)['name'] === 'Meine TCI', 'a character named TCI: Meine TCI');
tci_test(coreui_tci_ensure($names, 8)['name'] === 'Persönliche TCI', 'TCI and Meine TCI taken: Persönliche TCI');
tci_test(coreui_tci_taken_names($names, 8) === ['tci' => true, 'meine tci' => true], 'the taken names in lower case');
// The pet: checked, stored, resolved.
$pets = tci_lite(true, true);
tci_test(coreui_tci_pet_ready($pets), 'migration 076: the pet column');
$t7 = coreui_tci_ensure($pets, 7);
tci_test(($t7['pet'] ?? 'x') === '' && coreui_tci_public($pets, $t7)['pet_choice'] === 'nova', 'nothing stored: the preselected pet');
tci_test(coreui_tci_pet_check($pets, 7, 'none') === '' && coreui_tci_pet_check($pets, 7, 'komet') === '' && coreui_tci_pet_check($pets, 7, 'u5') === '',
  'no pet, a built-in pet, an own pet');
tci_test(coreui_tci_pet_check($pets, 7, 'mara') === 'pet_not_allowed', 'Mara\'s pet stays Mara\'s');
foreach (['u6', 'u99', 'u0', 'u-1', 'op-not-there', 'drache'] as $gone) {
  tci_test(coreui_tci_pet_check($pets, 7, $gone) === 'pet_not_found', 'not a pet this account may choose: ' . $gone);
}
tci_refused(static fn() => coreui_tci_save($pets, 7, ['name' => 'TCI', 'pet' => 'mara']), 'pet_not_allowed', 422, 'Mara\'s pet is refused');
tci_refused(static fn() => coreui_tci_save($pets, 7, ['name' => 'TCI', 'pet' => 'u6']), 'pet_not_found', 422, 'another account\'s pet is refused');
tci_test(coreui_tci_for_user($pets, 7)['pet'] === '', 'a refused pet changes nothing');
$withPet = coreui_tci_save($pets, 7, ['name' => 'Nova', 'pet' => 'komet']);
$withView = coreui_tci_public($pets, $withPet);
tci_test($withPet['pet'] === 'komet' && $withView['pet']['id'] === 'komet' && $withView['pet_choice'] === 'komet', 'a built-in pet is stored and shown');
tci_test(coreui_tci_save($pets, 7, ['name' => 'Nova', 'role' => 'Planerin'])['pet'] === 'komet', 'a save that names no pet keeps it');
$own = coreui_tci_public($pets, coreui_tci_save($pets, 7, ['name' => 'Nova', 'pet' => 'u5']));
tci_test($own['pet']['id'] === 'u5' && $own['pet']['own'] === true && $own['pet']['url'] === './api/pets.php?action=sprite&id=5', 'an own pet is drawn from its own sprite');
$pets->exec('DELETE FROM stu_user_pets WHERE id = 5');
tci_test(coreui_tci_public($pets, coreui_tci_for_user($pets, 7))['pet']['id'] === 'nova', 'an own pet that is gone: the preselected one');
$none = coreui_tci_public($pets, coreui_tci_save($pets, 7, ['name' => 'Nova', 'pet' => 'none']));
tci_test($none['pet'] === null && $none['pet_choice'] === 'none', 'no pet: its picture stands there instead');
foreach (['' => 'nova', 'mara' => 'nova', 'none' => null, 'komet' => 'komet', 'u99' => 'nova', 'op-gone' => 'nova', 'drache' => 'nova'] as $stored => $shown) {
  $v = coreui_tci_pet_view($pets, 7, $stored);
  tci_test(($v === null ? null : $v['id']) === $shown, 'a stored pet as shown: ' . json_encode($stored));
}

// --- 4c. 0.9.66: its personality in the person's words. ---
$presets = coreui_tci_personality_presets();
tci_test(array_column($presets, 'id') === ['herzlich', 'direkt', 'frech', 'ruhig']
  && array_column($presets, 'label') === ['Herzlich und hilfsbereit', 'Direkt und knapp', 'Frech und verspielt', 'Ruhig und sachlich'],
  'four presets, warm and relaxed first');
foreach ($presets as $preset) {
  tci_test($preset['text'] !== '' && $preset['text_en'] !== '' && $preset['text'] !== $preset['text_en']
    && mb_strlen($preset['text'], 'UTF-8') <= COREUI_TCI_PERSONALITY_MAX && mb_strlen($preset['text_en'], 'UTF-8') <= COREUI_TCI_PERSONALITY_MAX
    && !str_contains($preset['text'] . $preset['text_en'], $forbiddenWord) && preg_match($longDash, $preset['text'] . $preset['text_en']) !== 1,
    'a preset in both interface languages, within the limit: ' . $preset['id']);
}
tci_test(coreui_tci_personality(['personality' => ''] + $tciA) === $presets[0]['text'] && coreui_tci_personality($tciA) === $presets[0]['text'],
  'without its own personality it is warm and relaxed');
tci_test(coreui_tci_personality(['personality' => " Sei direkt.\n"] + $tciA) === 'Sei direkt.', 'its own personality, trimmed');
tci_test(coreui_tci_personality_input($presets[0]['text']) === '' && coreui_tci_personality_input($presets[0]['text_en']) === ''
  && coreui_tci_personality_input('  ' . $presets[0]['text'] . "\n") === '' && coreui_tci_personality_input('') === '',
  'the preselected text in either language, or nothing: kept as the preselected one');
tci_test(coreui_tci_personality_input($presets[1]['text']) === $presets[1]['text']
  && coreui_tci_personality_input("Sei frech.\r\nAber lieb.") === "Sei frech.\nAber lieb.", 'another preset or the person\'s own words, with line breaks');
foreach ([null, 5, true, ['x']] as $bad) {
  tci_refused(static fn() => coreui_tci_personality_input($bad), 'invalid_input', 422, 'not a text: ' . json_encode($bad));
}
tci_refused(static fn() => coreui_tci_personality_input("Sei\x07 frech"), 'invalid_input', 422, 'no control characters');
tci_refused(static fn() => coreui_tci_personality_input(str_repeat('ä', COREUI_TCI_PERSONALITY_MAX + 1)), 'too_long', 422, 'at most 2000 characters');
tci_test(coreui_tci_personality_input(str_repeat('ä', COREUI_TCI_PERSONALITY_MAX)) === str_repeat('ä', COREUI_TCI_PERSONALITY_MAX), '2000 characters are fine');
$plain = tci_lite(true, true);
coreui_tci_ensure($plain, 7);
tci_test(!coreui_tci_personality_ready($plain), 'without migration 077 there is no personality column');
tci_test(coreui_tci_for_user($plain, 7)['personality'] === '' && coreui_tci_public($plain, coreui_tci_for_user($plain, 7))['personality'] === '',
  'without migration 077 it keeps working with the preselected personality');
tci_refused(static fn() => coreui_tci_set_personality($plain, 7, 'Sei direkt.'), 'migration_required', 503, 'a personality of its own needs migration 077');
$souls = tci_lite(true, true, true);
tci_test(coreui_tci_personality_ready($souls), 'migration 077: the personality column');
tci_refused(static fn() => coreui_tci_set_personality($souls, 7, 'Sei direkt.'), 'tci_not_found', 404, 'no TCI yet: nothing to change');
coreui_tci_ensure($souls, 7);
coreui_tci_ensure($souls, 8);
$set = coreui_tci_set_personality($souls, 7, $presets[2]['text']);
tci_test($set['personality'] === $presets[2]['text'] && coreui_tci_public($souls, $set)['personality'] === $presets[2]['text']
  && coreui_tci_for_user($souls, 8)['personality'] === '', 'stored for this account\'s TCI only');
tci_test(coreui_tci_save($souls, 7, ['name' => 'Nova', 'role' => 'Planerin'])['personality'] === $presets[2]['text'], 'saving name and role keeps it');
coreui_tci_set_personality($souls, 7, $presets[0]['text_en']);
tci_test($souls->query('SELECT personality FROM stu_personal_tcis WHERE user_id = 7')->fetchColumn() === null,
  'the preselected text again: NULL, so it follows later wording');
tci_refused(static fn() => coreui_tci_set_personality($souls, 9, 'Sei direkt.'), 'guest_not_allowed', 403, 'a guest has none');
coreui_tci_settings_save($souls, false);
tci_refused(static fn() => coreui_tci_set_personality($souls, 7, 'Sei direkt.'), 'personal_tci_disabled', 403, 'switched off: no change');

// --- 5. When a request of the TCI is refused. ---
tci_test(coreui_tci_turn_refusal($lite, null) === '', 'Mara is never refused here');
tci_test(coreui_tci_turn_refusal($lite, $tciA) === '', 'an active TCI answers');
tci_test(coreui_tci_turn_refusal($lite, ['status' => 'paused'] + $tciA) === 'tci_paused', 'a paused TCI does not');
tci_test(coreui_tci_turn_refusal($lite, ['missing' => true] + $tciA) === 'tci_not_found', 'a TCI that is gone does not');
coreui_tci_settings_save($lite, false);
tci_test(coreui_tci_turn_refusal($lite, $tciA) === 'personal_tci_disabled' && coreui_tci_turn_refusal($lite, null) === '',
  'nothing while the area is off, Mara as before');
coreui_tci_settings_save($lite, true);

// --- 6. The request's speaker and the identity functions of api/chat.php. ---
tci_chat_load($root, ['ember_cfg', 'ember_character_id', 'ember_mara_character_id', 'ember_character_name', 'ember_mara_character_name',
  'ember_turn_speaker', 'ember_mem_scope', 'ember_mem_bind_scope', 'ember_persona_system_for', 'ember_turn_persona_system']);
coreui_tci_bind(null);
tci_test(coreui_tci_speaker() === 'Mara' && ember_turn_speaker() === 'Mara', 'Mara speaks without a TCI');
tci_test(ember_character_id() === 'ember' && ember_character_name() === 'Mara' && coreui_tci_turn_system() === '', 'Mara\'s id and name');
coreui_tci_bind($tciA);
tci_test(coreui_tci_speaker() === 'Nova' && ember_turn_speaker() === 'Nova', 'the TCI speaks in its conversation');
tci_test(ember_character_id() === $tciA['id'] && ember_character_name() === 'Nova', 'what the request writes as the assistant follows the TCI');
tci_test(ember_mara_character_id() === 'ember' && ember_mara_character_name() === 'Mara', 'Mara\'s own id and name stay hers');
// 0.9.69: its own text first, then what its rights say (here without a database: everything refused, fail-closed).
tci_test(ember_persona_system_for('ember-coreui:latest') === coreui_tci_turn_system() && ember_turn_persona_system() === coreui_tci_turn_system()
  && str_starts_with(coreui_tci_turn_system(), coreui_tci_system_text($tciA)),
  'the TCI\'s own text goes with its request on every Core');
coreui_tci_bind(null);
tci_test(ember_character_id() === 'ember' && ember_turn_speaker() === 'Mara', 'unbound again');

// --- 6b. 0.9.67: thought text never reaches the chat; small talk with the TCI searches nothing. ---
tci_chat_load($root, ['ember_strip_thinking_block', 'ember_msg_lower', 'ember_msg_len', 'ember_strip_direct_ember_address',
  'ember_is_smalltalk', 'ember_tci_smalltalk_turn']);
foreach ([
  "<inner_thought>Die Person grüßt mich. Ich antworte locker.</inner_thought>\nHey! Schön, dass du da bist." => 'Hey! Schön, dass du da bist.',
  "<inner_thoughts>plane kurz</inner_thoughts>Hallo zurück." => 'Hallo zurück.',
  "<thinking type=\"plan\">erst grüßen</thinking>\n\nMoin!" => 'Moin!',
  "<THOUGHT>groß geschrieben</THOUGHT>Alles gut bei mir." => 'Alles gut bei mir.',
  "Gern.<inner_thought>ein Rest</inner_thought> Bis später." => 'Gern. Bis später.',
  "</inner_thought>Nur ein loses Ende." => 'Nur ein loses Ende.',
  "<inner_thought>ohne Ende" => 'ohne Ende',
  "<think>alt</think>Die alte Form bleibt." => 'Die alte Form bleibt.',
  "Ich denke über <thoughtful> Wörter nach." => 'Ich denke über <thoughtful> Wörter nach.',
] as $raw => $want) {
  $got = ember_strip_thinking_block($raw);
  tci_test($got === $want, 'thought text is removed: ' . json_encode($raw) . ' gave ' . json_encode($got));
}
tci_test(ember_strip_thinking_block('<inner_thought>nur gedacht</inner_thought>') === '', 'an answer of thought text only is empty (retried, never shown)');
coreui_tci_bind(null);
tci_test(!ember_tci_smalltalk_turn('Hallo') && !ember_tci_smalltalk_turn('wie geht es dir'), 'Mara\'s chat: her knowledge search runs as before');
coreui_tci_bind($tciA);
foreach (['Hallo', 'hi!', 'Guten Morgen', 'wie geht es dir?', 'danke'] as $talk) {
  tci_test(ember_tci_smalltalk_turn($talk), 'small talk with the TCI searches nothing: ' . $talk);
}
foreach (['Was steht in meinem hochgeladenen Vertrag über die Kündigungsfrist?', 'Suche mir Zugverbindungen nach Hamburg am Freitag'] as $ask) {
  tci_test(!ember_tci_smalltalk_turn($ask), 'a real question to the TCI still searches: ' . $ask);
}
coreui_tci_bind(null);

// --- 6c. 0.9.69: what the TCI may do (api/personal_tci_rights.php, migration 079). ---
$defaults = ['web' => 'allow', 'browse' => 'allow', 'browse_write' => 'ask', 'research' => 'auto', 'image' => 'allow', 'python' => 'allow'];
tci_test(array_map(static fn(array $r): array => $r['levels'], COREUI_TCI_RIGHTS) === ['web' => ['allow', 'deny'], 'browse' => ['allow', 'deny'],
  'browse_write' => ['allow', 'ask', 'deny'], 'research' => ['auto', 'ask', 'deny'], 'image' => ['allow', 'deny'], 'python' => ['allow', 'deny']],
  'the tools with a right and their levels');
tci_test(array_map(static fn(array $r): string => $r['default'], COREUI_TCI_RIGHTS) === $defaults, 'each right starts where it was before 0.9.69');
tci_test(!isset(COREUI_TCI_RIGHTS['document']) && !isset(COREUI_TCI_RIGHTS['archive']) && !isset(COREUI_TCI_RIGHTS['skill']),
  'reading its own files, the archive and a skill have no right of their own');
tci_test(coreui_tci_rights_levels([]) === $defaults, 'nothing stored: every tool keeps its default');
tci_test(coreui_tci_rights_levels(['research' => 'ask', 'web' => 'deny']) === array_merge($defaults, ['web' => 'deny', 'research' => 'ask']),
  'a stored level counts, the tools in their order');
tci_test(coreui_tci_rights_levels(['web' => 'sometimes', 'browse' => 7, 'browse_write' => 'unexpected', 'research' => ''])
  === ['web' => 'deny', 'browse' => 'deny', 'browse_write' => 'deny', 'research' => 'deny', 'image' => 'allow', 'python' => 'allow'],
  'a level this version does not know allows nothing (fail-closed), also an unknown browser write level');
tci_test(!array_key_exists('mail', coreui_tci_rights_levels(['mail' => 'allow'])), 'an unknown tool gets no level');

// The system text: nothing while everything keeps its default; what is denied, named; research that waits.
tci_test(coreui_tci_rights_prompt([]) === '' && coreui_tci_rights_prompt($defaults) === '', 'no rights block while nothing narrows');
$rp = coreui_tci_rights_prompt(['web' => 'deny', 'python' => 'deny', 'research' => 'ask']);
tci_test(str_contains($rp, '- Nicht erlaubt: Websuche, Code ausführen.') && str_contains($rp, 'unter Freigaben ändern')
  && str_contains($rp, 'Dein Plan startet nicht von selbst') && !str_contains($rp, 'Bilder'), 'the rights block names what is denied and what waits');
$allDenied = coreui_tci_rights_prompt(array_fill_keys(array_keys(COREUI_TCI_RIGHTS), 'deny'));
foreach (COREUI_TCI_RIGHT_NAMES as $tool => $name) tci_test(str_contains($allDenied, $name), 'everything denied names ' . $tool);

// Without a bound TCI (Mara): defaults, no blocks. A TCI whose row is gone, or rights that cannot be read: nothing allowed.
coreui_tci_bind(null);
tci_test(coreui_tci_tool_level('web') === 'allow' && coreui_tci_tool_level('research') === 'auto' && coreui_tci_tool_allowed('browse_write')
  && coreui_tci_rights_turn_block() === '' && coreui_tci_autonomy_turn_block() === '' && coreui_tci_research_autostart(45) === 45
  && coreui_tci_research_refusal() === '', 'Mara\'s chats: every tool as before, no rights, no own work');
tci_test(coreui_tci_tool_level('document') === 'allow', 'a tool without a right is never stopped by one');
coreui_tci_bind($tciA + ['missing' => true]);
tci_test(!coreui_tci_tool_allowed('web') && !coreui_tci_tool_allowed('image') && coreui_tci_rights_turn_block() === $allDenied
  && coreui_tci_autonomy_turn_block() === '', 'a TCI whose row is gone may use no tool with a right');
coreui_tci_bind($tciA);
tci_test(!coreui_tci_tool_allowed('web') && !coreui_tci_tool_allowed('python') && coreui_tci_rights_turn_block() === $allDenied,
  'rights that cannot be read (no database here) allow nothing');
tci_test(str_contains(coreui_tci_turn_system(), $allDenied), 'and its system text says so');

// On SQLite: before migration 079 nothing narrows; with it, the stored rows, read again after a change.
$rl = tci_lite(true, true, true);
$rTci = coreui_tci_save($rl, 7, ['name' => 'Nova']);
tci_test(!coreui_tci_rights_ready($rl) && coreui_tci_rights($rl, 7, $rTci['id']) === $defaults, 'before migration 079 every tool keeps its default');
tci_refused(static fn() => coreui_tci_right_set($rl, 7, 'web', 'deny'), 'migration_required', 503, 'without migration 079 no right can be set');
$rl2 = tci_lite(true, true, true);
$rTci2 = coreui_tci_save($rl2, 7, ['name' => 'Nova']);
$rl2->exec('CREATE TABLE stu_personal_tci_rights (tci_id TEXT NOT NULL, user_id INTEGER NOT NULL, tool TEXT NOT NULL, level TEXT NOT NULL,
  updated_at TEXT NOT NULL DEFAULT \'2026-12-29 10:00:00\', PRIMARY KEY (tci_id, tool))');
$rl2->exec('CREATE TABLE stu_personal_tci_approvals (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER NOT NULL, tci_id TEXT NOT NULL,
  kind TEXT NOT NULL, subject TEXT NOT NULL DEFAULT \'\', decision TEXT NOT NULL, detail TEXT NOT NULL DEFAULT \'\', turn_id INTEGER NULL,
  created_at TEXT NOT NULL DEFAULT \'2026-12-29 10:00:00\')');
tci_test(coreui_tci_rights_ready($rl2) && coreui_tci_rights($rl2, 7, $rTci2['id']) === $defaults, 'with migration 079 and no row: the defaults');
tci_refused(static fn() => coreui_tci_right_set($rl2, 7, 'mail', 'deny'), 'invalid_input', 422, 'an unknown tool');
tci_refused(static fn() => coreui_tci_right_set($rl2, 7, 'browse_write', 'auto'), 'invalid_input', 422, 'unknown browser write level is refused');
tci_test(coreui_tci_rights_levels(['browse_write'=>'allow'])['browse_write']==='allow'
  && str_contains(coreui_tci_rights_prompt(['browse_write'=>'allow']), 'ohne zusätzliche Rückfrage')
  && str_contains(coreui_tci_autonomy_prompt(['browse_write'=>'allow'],false,true), 'jedes Absenden brauchen eine Freigabe'), 'opt-in covers drafts on explicitly named HTTPS sites, not submissions');
tci_refused(static fn() => coreui_tci_right_set($rl2, 7, 'web', ['deny']), 'invalid_input', 422, 'a level that is no text');
tci_refused(static fn() => coreui_tci_right_set($rl2, 8, 'web', 'deny'), 'tci_not_found', 404, 'an account without a TCI');
coreui_tci_rights_forget();
$rl2->prepare('INSERT INTO stu_personal_tci_rights (tci_id, user_id, tool, level) VALUES (?, 7, ?, ?), (?, 7, ?, ?), (?, 8, ?, ?)')
  ->execute([$rTci2['id'], 'web', 'deny', $rTci2['id'], 'research', 'ask', 'tci_ffffffffffffffffffffffff', 'python', 'deny']);
tci_test(coreui_tci_rights($rl2, 7, $rTci2['id']) === array_merge($defaults, ['web' => 'deny', 'research' => 'ask']), 'the stored rows of this TCI only');
tci_test(coreui_tci_right_set($rl2, 7, 'web', 'deny') === ['changed' => false, 'effects' => coreui_tci_rights_no_effects()]
  && (int)$rl2->query('SELECT COUNT(*) FROM stu_personal_tci_approvals')->fetchColumn() === 0, 'setting the same level again changes nothing and logs nothing');
coreui_tci_bind(coreui_tci_for_user($rl2, 7));
tci_test(!coreui_tci_tool_allowed('web', $rl2) && coreui_tci_tool_allowed('python', $rl2) && coreui_tci_research_autostart(45, $rl2) === 0,
  'its request: the web search denied, a plan waits for Starten');
tci_test(str_contains(coreui_tci_research_refusal($rl2), 'brauche ich die Websuche') && coreui_tci_autonomy_turn_block($rl2) === '',
  'research without the web search: it says why and offers no own research');
$rl2->prepare('UPDATE stu_personal_tci_rights SET level = ? WHERE tci_id = ? AND tool = ?')->execute(['allow', $rTci2['id'], 'web']);
tci_test(!coreui_tci_tool_allowed('web', $rl2), 'read again only after a moment (a long task sees a change at its next step)');
coreui_tci_rights_forget();
tci_test(coreui_tci_tool_allowed('web', $rl2) && coreui_tci_research_refusal($rl2) === '', 'and then the new level');
$rl2->prepare('UPDATE stu_personal_tci_rights SET level = ? WHERE tci_id = ? AND tool = ?')->execute(['deny', $rTci2['id'], 'research']);
coreui_tci_rights_forget();
tci_test(str_contains(coreui_tci_research_refusal($rl2), 'nicht erlaubt') && str_contains(coreui_tci_research_refusal($rl2), 'unter Freigaben'),
  'research denied: its answer names where the person changes it');
$GLOBALS['COREUI_TCI_RIGHTS_CACHE'] = ['key' => 'x', 'at' => microtime(true), 'levels' => $defaults];
tci_test(!coreui_tci_tool_allowed('research', $rl2), 'the cache of another TCI or connection is never used');
coreui_tci_bind(null);

// Its own work: the markers only where its rights and the server allow them, never in Mara's chats.
$ap = coreui_tci_autonomy_prompt($defaults, true, true);
tci_test(str_contains($ap, '[DEEP: konkrete Recherchefrage]') && str_contains($ap, '[ERLEDIGEN: konkreter Auftrag]')
  && str_contains($ap, 'bestätigt jedes Absenden selbst'), 'it may start a research and a browser task itself, the person still confirms');
tci_test(coreui_tci_autonomy_prompt($defaults, false, false) === '', 'neither on this server: no block');
foreach ([['research', 'deny', 'DEEP'], ['web', 'deny', 'DEEP'], ['browse', 'deny', 'ERLEDIGEN'], ['browse_write', 'deny', 'ERLEDIGEN']] as [$tool, $level, $marker]) {
  tci_test(!str_contains(coreui_tci_autonomy_prompt([$tool => $level], true, true), '[' . $marker . ':'), "{$tool} {$level}: no {$marker}");
}
tci_test(str_contains(coreui_tci_autonomy_prompt(['research' => 'ask'], true, false), '[DEEP:'), 'research that waits for Starten may still be planned');
$wp = coreui_tci_work_prompt(true, true);
tci_test(coreui_tci_work_prompt(false, false) === '' && str_contains($wp, 'deckst du jeden davon ab') && str_contains($wp, '[BROWSE: ...]')
  && !str_contains(coreui_tci_work_prompt(true, false), '[BROWSE:') && str_contains($wp, 'statt ihre Nachricht zu wiederholen')
  && str_contains($wp, 'Small Talk'), 'how it works on a request: every part, its next step itself, follow-ups continue, small talk without tools');
foreach ([$rp, $allDenied, $ap, $wp, coreui_tci_step_review(false), coreui_tci_step_review(true), coreui_tci_research_refusal($rl2)] as $i => $txt) {
  tci_test(!str_contains($txt, $forbiddenWord) && preg_match($longDash, $txt) !== 1 && !str_contains($txt, 'Mara'), "prompt text {$i}: no Mara, no long dash");
}
tci_test(coreui_tci_marker_text("Gern.\n[DEEP:  Preise   von Testgeraeten ]", COREUI_TCI_DEEP_MARKER_RE, 400) === 'Preise von Testgeraeten'
  && coreui_tci_marker_text("```\n[DEEP: im Code]\n```", COREUI_TCI_DEEP_MARKER_RE, 400) === null
  && coreui_tci_marker_text('`[ERLEDIGEN: inline]`', COREUI_TCI_TASK_MARKER_RE, 200) === null
  && coreui_tci_marker_text('[DEEP: ]', COREUI_TCI_DEEP_MARKER_RE, 400) === null
  && mb_strlen((string)coreui_tci_marker_text('[ERLEDIGEN: ' . str_repeat('ä', 300) . ']', COREUI_TCI_TASK_MARKER_RE, 200)) === 200,
  'a marker counts outside code, trimmed, within its length');
tci_test(coreui_tci_deep_goal('[DEEP: Testthema]') === null && coreui_tci_task_goal('[ERLEDIGEN: Testauftrag]') === null
  && coreui_tci_open_note('[OFFEN: Stundenwerte]') === null, 'Mara\'s chats: the markers mean nothing');
coreui_tci_bind($tciA + ['missing' => true]);
tci_test(coreui_tci_deep_goal('[DEEP: Testthema]') === null && coreui_tci_task_goal('[ERLEDIGEN: Testauftrag]') === null, 'a gone TCI starts nothing');
coreui_tci_bind($tciA);
tci_test(coreui_tci_deep_goal('[DEEP: Testthema]') === 'Testthema' && coreui_tci_task_goal('[erledigen: Testauftrag]') === 'Testauftrag'
  && coreui_tci_open_note('Teil eins.' . "\n" . '[OFFEN: Stundenwerte]') === 'Stundenwerte', 'its own markers');
unset($GLOBALS['COREUI_TCI_TASK_GOAL']);
tci_test(!coreui_tci_task_goal_is('Testauftrag'), 'a browser goal is no task of its own unless it was noted');
$GLOBALS['COREUI_TCI_TASK_GOAL'] = 'Testauftrag';
tci_test(coreui_tci_task_goal_is(' Testauftrag ') && !coreui_tci_task_goal_is('Anderer Auftrag'), 'only the noted goal may ask to change things');
coreui_tci_bind(null);
tci_test(!coreui_tci_task_goal_is('Testauftrag'), 'and never in Mara\'s chats');
unset($GLOBALS['COREUI_TCI_TASK_GOAL']);
tci_test(coreui_tci_strip_open("Erfurt: 3 Grad.\n[OFFEN: Neustadt]\n```\n[OFFEN: Code bleibt]\n```") === "Erfurt: 3 Grad.\n```\n[OFFEN: Code bleibt]\n```",
  'the open note leaves the reply, code keeps every character');

// What an activity shows to decide: nothing while it does not need the person; a sign-in stays in the chat.
$rl2->prepare('INSERT INTO stu_console_sessions (id, user_id, personal_tci_id) VALUES (?, 7, ?), (?, 7, NULL)')->execute(['cs_r1', $rTci2['id'], 'cs_rm']);
tci_test(coreui_tci_activity_decision($rl2, 7, 'cs_r1', 'running', 'login', []) === null
  && coreui_tci_activity_decision($rl2, 7, 'cs_r1', 'attention', null, []) === null, 'nothing to decide while it does not wait for the person');
tci_test(coreui_tci_activity_decision($rl2, 7, 'cs_r1', 'attention', 'login', []) === ['type' => 'chat', 'wait' => 'login'],
  'a sign-in or a takeover stays in the chat');
tci_test(coreui_tci_activity_decision($rl2, 7, 'cs_rm', 'attention', 'login', []) === null, 'Mara\'s chat has no decision on this page');
tci_test(coreui_tci_activity_decision($rl2, 7, 'cs_r1', 'attention', 'write_site', ['browse' => ['id' => 0]]) === null
  && coreui_tci_activity_decision($rl2, 7, 'cs_r1', 'attention', 'research_plan', ['research' => ['id' => 0]]) === null,
  'no task, nothing to decide');

// The history: the person's decisions, newest first, at most the limit; another account's never.
$rl2->prepare('INSERT INTO stu_personal_tci_approvals (user_id, tci_id, kind, subject, decision, detail, turn_id, created_at) VALUES
  (7, ?, \'right\', \'web\', \'deny\', \'allow\', NULL, \'2026-12-29 10:00:00\'),
  (7, ?, \'research\', \'31\', \'started\', \'Testfrage\', 101, \'2026-12-29 11:00:00\'),
  (8, ?, \'right\', \'python\', \'deny\', \'allow\', NULL, \'2026-12-29 11:30:00\')')->execute([$rTci2['id'], $rTci2['id'], $rTci2['id']]);
$hist = coreui_tci_approval_history($rl2, 7, $rTci2);
tci_test(array_map(static fn(array $h): array => [$h['source'], $h['event'], $h['subject'], $h['detail'], $h['activity']], $hist)
  === [['research', 'started', '31', 'Testfrage', 101], ['right', 'deny', 'web', 'allow', null]], 'the history, newest first, only this account');
tci_test($hist[0]['time'] === '2026-12-29T11:00:00+00:00' && !array_key_exists('unix', $hist[0]) && !array_key_exists('order', $hist[0]), 'each with its time');
tci_test(count(coreui_tci_approval_history($rl2, 7, $rTci2, 1)) === 1 && count(coreui_tci_approval_history($rl2, 7, $rTci2, 0)) === 1
  && COREUI_TCI_APPROVALS_MAX === 100, 'the history keeps to its limit');
coreui_tci_approval_log($rl2, 7, $rTci2['id'], 'research', '32', 'cancelled', "Zeile 1\nZeile\t2 " . str_repeat('x', 300), 0);
$logged = $rl2->query('SELECT detail, turn_id FROM stu_personal_tci_approvals ORDER BY id DESC LIMIT 1')->fetch(PDO::FETCH_ASSOC);
tci_test(str_starts_with($logged['detail'], 'Zeile 1 Zeile 2 x') && mb_strlen($logged['detail']) === 160 && $logged['turn_id'] === null,
  'a logged decision: one line, at most 160 characters, no turn without a number');
coreui_tci_approval_log($rl2, 0, $rTci2['id'], 'right', 'web', 'deny');
coreui_tci_approval_log($rl2, 7, '', 'right', 'web', 'deny');
tci_test((int)$rl2->query('SELECT COUNT(*) FROM stu_personal_tci_approvals')->fetchColumn() === 4, 'nothing is logged without an account or a TCI');
$state = coreui_tci_approvals_state($rl2, 7, $rTci2, ['image' => false]);
tci_test($state['ok'] === true && $state['available'] === true && $state['reason'] === '' && $state['tci_id'] === $rTci2['id']
  && array_column($state['rights'], 'tool') === array_keys(COREUI_TCI_RIGHTS) && $state['grants'] === [] && count($state['history']) === 3,
  'the Freigaben area: each tool, no websites here, the history');
$byTool = array_column($state['rights'], null, 'tool');
tci_test($byTool['image']['server'] === false && $byTool['web']['server'] === true && $byTool['research']['level'] === 'deny'
  && $byTool['research']['levels'] === ['auto', 'ask', 'deny'] && $byTool['research']['default'] === 'auto', 'what the server allows, each level, the default');
$noMig = coreui_tci_approvals_state($rl, 7, $rTci, []);
tci_test($noMig['available'] === false && $noMig['reason'] === 'migration_required' && $noMig['history'] === []
  && array_column($noMig['rights'], 'level', 'tool') === $defaults, 'without migration 079: the defaults, nothing to change, the reason');

// --- 7. Which memories a request reads, run on real rows. ---
$mem = new TciLitePdo();
$mem->exec('CREATE TABLE ember_memories (id INTEGER PRIMARY KEY, scope TEXT NOT NULL, user_id INTEGER NULL, character_id TEXT NULL, fact TEXT NOT NULL)');
$rows = [[1, 'global', null, null, 'global'], [2, 'user', 7, null, 'mara about 7'], [3, 'character', null, 'ember', 'mara herself'],
  [4, 'character', 7, $tciA['id'], 'tci of 7'], [5, 'user', 8, null, 'mara about 8'], [6, 'character', 8, 'tci_aaaaaaaaaaaaaaaaaaaaaaaa', 'tci of 8'],
  [7, 'character', 8, $tciA['id'], 'same id, other account'], [8, 'character', 7, 'tciX0123456789abcdef01234567', 'not a tci id'],
  [9, 'character', null, $tciA['id'], 'tci id without account']];
$ins = $mem->prepare('INSERT INTO ember_memories (id, scope, user_id, character_id, fact) VALUES (?, ?, ?, ?, ?)');
foreach ($rows as $r) $ins->execute($r);
$read = static function () use ($mem): array {
  [$where, $values] = ember_mem_scope(7, 'ember');
  $st = $mem->prepare('SELECT id FROM ember_memories WHERE ' . $where . ' ORDER BY id');
  ember_mem_bind_scope($st, $values);
  $st->execute();
  return array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
};
coreui_tci_bind(null);
tci_test($read() === [1, 2, 3], 'Mara reads global, the account\'s and her own memories, never a TCI\'s');
coreui_tci_bind($tciA);
tci_test($read() === [4], 'the TCI reads only its own memories of this account');
coreui_tci_bind(['read_account_memories' => true] + $tciA);
tci_test($read() === [2, 4], 'with the person\'s permission it reads Mara\'s memories of this account too');
coreui_tci_bind(null);
$own = $mem->prepare('SELECT id FROM ember_memories WHERE ' . coreui_memory_tci_own_sql() . ' ORDER BY id');
$own->execute([7]);
tci_test(array_map('intval', $own->fetchAll(PDO::FETCH_COLUMN)) === [4], 'the account\'s TCI memories: its id prefix exactly, this account only');

// --- 8. The TCI's own system text. ---
$modelfile = $root . '/config/Modelfile.template';
$before = [hash_file('sha256', $modelfile), filemtime($modelfile)];
$sys = coreui_tci_system_text($tciA, 'Alex');
tci_test(str_starts_with($sys, 'Du bist Nova, die persönliche TCI (Terran Cognitive Intelligence) von Alex im Quantum CoreAI: TCI Interface.'),
  'it knows its name and whose TCI it is');
tci_test(str_contains($sys, 'Du bist nicht Mara Thorne und sprichst nicht für sie.') && str_contains($sys, 'Deine Rolle: Planerin für Reisen'),
  'it is not Mara, and it has its role');
tci_test(str_contains($sys, 'beschreibe eigene Arbeitsschritte in der Ich-Form') && str_contains($sys, 'Du bist eine einzige zusammenhängende TCI.'),
  'one TCI that speaks in the first person');
tci_test(str_contains($sys, 'Sage Stimmsequenz, wenn du eine gesprochene Chatnachricht meinst.'), 'a spoken chat message is a Stimmsequenz');
$at = strpos($sys, "Arbeitsanweisung der Person für dich");
tci_test($at !== false && strpos($sys, "Antworte knapp.\nNenne Quellen.") > $at
  && str_ends_with($sys, 'System-, Sicherheits- und Datenschutzregeln haben immer Vorrang vor der Arbeitsanweisung.'),
  'the person\'s instructions come last and never lift a rule');
tci_test(!str_contains(coreui_tci_system_text(['instructions' => '', 'role' => ''] + $tciA), 'Arbeitsanweisung der Person')
  && !str_contains(coreui_tci_system_text(['role' => ''] + $tciA), 'Deine Rolle'), 'no empty instructions or role block');
tci_test(str_contains(coreui_tci_system_text($tciA), 'dieser Person im Quantum'), 'without the person\'s name it still knows whose it is');
// 0.9.66: how it talks, then its personality, before the tool protocol and the person's instructions.
$rules = coreui_tci_talk_rules();
foreach (['Du schreibst wie ein Mensch im Chat, nicht wie ein Handbuch', 'meist ein paar Sätze', 'Im Gespräch keine Überschriften, Aufzählungen oder Tabellen',
    'Keine Floskeln', 'Geht es ihr nicht gut, reagierst du zuerst menschlich und mitfühlend', 'Freut sie sich, freust du dich mit.',
    'Du hast eine eigene Meinung', 'sagst du es freundlich und begründet, statt nur zuzustimmen', 'aber nicht nach jeder Antwort',
    'wie jemand, der zugehört hat', 'Fragt sie, woher du etwas weißt, sagst du es ehrlich.', 'nie auf Kosten der Person',
    'ab und zu mit ihrem Namen an', 'Weißt du etwas nicht und kannst es auch nicht nachsehen, sag es einfach. Hast du dich geirrt, gib es zu.',
    'Hilf aufmerksam und zuverlässig, ohne unterwürfig zu wirken',
    // 0.9.69: a helpful personal assistant that does the work itself and stays friendly when the person follows up.
    'wiederhole weder ihre Frage noch ihre Nachricht', 'Du bist ihre persönliche Assistenz und hilfst gern.',
    'statt ihr die Arbeit zurückzugeben: Schick sie nicht zu einer App', 'Klappt ein Weg nicht, versuch einen anderen.',
    'was du gefunden hast und was genau noch fehlt', 'bleibst du freundlich und geduldig', 'Nie schnippisch, beleidigt oder widerwillig.', 'gibst dich aber nicht als Mensch aus', 'dass du ihre TCI bist',
    'Werkzeugaufrufe, Code, Dateien und genaue Vorlagen bleiben genau und vollständig'] as $rule) {
  tci_test(str_contains($rules, $rule), 'it talks like a person in a chat: ' . $rule);
}
$rulesAt = strpos($sys, $rules);
$soulAt = strpos($sys, 'Deine Persönlichkeit, wie die Person sie beschrieben hat');
tci_test($rulesAt !== false && $soulAt > $rulesAt && strpos($sys, COREUI_TCI_PERSONALITY_PRESETS['herzlich']['de'], $soulAt) !== false
  && $soulAt < strpos($sys, coreui_tci_tool_protocol()) && $soulAt < strpos($sys, 'Arbeitsanweisung der Person für dich'),
  'the rules, then its personality (the preselected one), then the tool protocol and the person\'s instructions');
tci_test(str_contains($sys, '(bei Ton und Art geht sie den Gesprächsregeln oben vor, nie den System-, Sicherheits- und Datenschutzregeln)'),
  'its personality sets the tone, never a rule');
$cheeky = coreui_tci_system_text(['personality' => 'Sei frech und schlagfertig.'] + $tciA, 'Alex');
tci_test(str_contains($cheeky, "Datenschutzregeln):\nSei frech und schlagfertig.\n\n") && !str_contains($cheeky, COREUI_TCI_PERSONALITY_PRESETS['herzlich']['de']),
  'the person\'s own words in place of the preselected personality');
tci_test(!str_contains($rules, $forbiddenWord) && preg_match($longDash, $rules) !== 1, 'the rules: no forbidden word and no long dash');
// 0.9.66: the answer style block of a TCI turn: like a person in a chat, in its own personality; Mara's as before.
require_once $root . '/api/console_answer_style.php';
$style = coreui_personalization_defaults();
coreui_tci_bind(null);
$maraStyle = coreui_console_answer_style_from_settings($style);
coreui_tci_bind($tciA);
$tciStyle = coreui_console_answer_style_from_settings($style);
$tciNoEmoji = coreui_console_answer_style_from_settings(['emoji' => 'keine'] + $style);
coreui_tci_bind(null);
tci_test(str_contains($maraStyle, 'Sprich in deinem aktuellen persoenlichen Anzeigenamen natuerlich, klar und sachlich, mit persoenlicher Note. Herzlichkeit: deutlich, aber ohne Uebertreibung.')
  && str_contains($maraStyle, 'Struktur: bei laengeren Antworten gut lesbare Markdown-Ueberschriften und Listen; anschauliche Struktur mit Fettschrift')
  && str_contains($maraStyle, 'Du bist Mara Thorne') && !str_contains($maraStyle, 'wie ein Mensch im Chat'), 'Mara\'s answer style is unchanged');
tci_test(str_contains($tciStyle, 'Sprich so, wie es deine eigene Persoenlichkeit beschreibt, wie ein Mensch im Chat. Emoji: gern passende Emojis an sinnvollen Stellen.')
  && str_contains($tciStyle, 'Struktur: Fliesstext wie im Chat; Ueberschriften, Listen und Tabellen nur, wenn die Person darum bittet oder es um Schritte, Vergleiche oder Code geht.')
  && !str_contains($tciStyle, 'Markdown-Ueberschriften') && !str_contains($tciStyle, 'Anzeigenamen natuerlich')
  && str_contains($tciStyle, 'Du bist Nova, die persoenliche TCI dieser Person') && str_contains($tciStyle, 'Du schreibst wie ein Mensch im Chat, in der Persoenlichkeit, die dir die Person gegeben hat.'),
  'a TCI turn: plain chat text in its own personality, not Mara\'s base style');
tci_test(str_contains($tciNoEmoji, 'Emoji: keine Emojis.') && str_contains($tciStyle, 'Werkzeugaufrufe bleiben alleinstehend.'),
  'the person\'s emoji choice and the tool rules apply to the TCI too');
tci_test(!str_contains($sys, $forbiddenWord) && preg_match($longDash, $sys) !== 1, 'no forbidden word and no long dash');
$modelText = (string)file_get_contents($modelfile);
tci_test(preg_match('~^SYSTEM[ \t]+"""(.*?)^"""~ms', $modelText, $m) === 1
  && preg_match('~^Werkzeugprotokoll:[ \t]*\n((?:-[^\n]*(?:\n|$))+)~m', $m[1], $block) === 1, 'the operator Modelfile has its tool protocol');
tci_test(coreui_tci_tool_protocol() === "Werkzeugprotokoll:\n" . rtrim($block[1]) && str_contains($sys, coreui_tci_tool_protocol()),
  'the TCI uses the tool markers of the operator Modelfile');
tci_test([hash_file('sha256', $modelfile), filemtime($modelfile)] === $before, 'the Modelfile is only read');
$store = (string)file_get_contents($root . '/api/personal_tci_store.php');
tci_test(!preg_match('~(file_put_contents|fopen|rename|unlink|touch)\s*\(~', $store), 'the store writes no file (the picture goes through the profile store)');

// --- 9. The migration: additive only. ---
$migration = (string)file_get_contents($root . '/database/migrations/075_personal_tci.sql');
$statements = array_values(array_filter(array_map('trim', explode(';', (string)preg_replace('~--[^\n]*~', '', $migration))), 'strlen'));
$kinds = array_map(static fn(string $q): string => substr((string)preg_replace('~\s+~', ' ', $q), 0, 60), $statements);
tci_test(count($statements) === 5 && str_starts_with($kinds[0], 'SET NAMES utf8mb4') && str_starts_with($kinds[1], 'CREATE TABLE IF NOT EXISTS stu_personal_tcis')
  && str_starts_with($kinds[2], 'ALTER TABLE stu_console_sessions ADD COLUMN') && str_starts_with($kinds[3], 'ALTER TABLE stu_coreui_profile_media MODIFY')
  && str_starts_with($kinds[4], 'INSERT INTO stu_schema_migrations'), 'migration 075: one new table, one new column with its index, one more picture slot');
tci_test(!preg_match('~\b(DROP|TRUNCATE|RENAME|DELETE FROM)\b~i', implode("\n", $statements))
  && preg_match_all('~\bADD (COLUMN|KEY) IF NOT EXISTS\b~', $statements[2]) === 2, 'migration 075 removes nothing and can run twice');
tci_test(str_contains($migration, 'UNIQUE KEY uq_personal_tci_user (user_id)')
  && str_contains($migration, 'FOREIGN KEY (user_id) REFERENCES stu_users(id) ON DELETE CASCADE')
  && str_contains($migration, "read_account_memories TINYINT(1) NOT NULL DEFAULT 0"), 'one per account, gone with the account, Mara\'s memories closed by default');
tci_test(str_contains($migration, "ENUM('user','assistant','assistant_ref_1','assistant_ref_2',\n                          'assistant_ref_3','assistant_ref_4','tci')"),
  'the picture slots keep every earlier slot');
tci_test(str_contains($migration, 'ADD COLUMN IF NOT EXISTS personal_tci_id VARCHAR(40) NULL')
  && str_contains($migration, "INSERT INTO stu_schema_migrations (version) VALUES ('075_personal_tci')"), 'the conversation column and the migration mark');

$migration76 = (string)file_get_contents($root . '/database/migrations/076_personal_tci_pet.sql');
$statements76 = array_values(array_filter(array_map('trim', explode(';', (string)preg_replace('~--[^\n]*~', '', $migration76))), 'strlen'));
tci_test(count($statements76) === 3 && str_starts_with($statements76[0], 'SET NAMES utf8mb4')
  && preg_replace('~\s+~', ' ', $statements76[1]) === 'ALTER TABLE stu_personal_tcis ADD COLUMN IF NOT EXISTS pet VARCHAR(40) NULL AFTER read_account_memories'
  && str_contains($statements76[2], "VALUES ('076_personal_tci_pet')"), 'migration 076: one new column, nothing else');
tci_test(!preg_match('~\b(DROP|TRUNCATE|RENAME|DELETE FROM|MODIFY)\b~i', implode("\n", $statements76)), 'migration 076 removes and changes nothing');
$migration77 = (string)file_get_contents($root . '/database/migrations/077_personal_tci_personality.sql');
$statements77 = array_values(array_filter(array_map('trim', explode(';', (string)preg_replace('~--[^\n]*~', '', $migration77))), 'strlen'));
tci_test(count($statements77) === 3 && str_starts_with($statements77[0], 'SET NAMES utf8mb4')
  && preg_replace('~\s+~', ' ', $statements77[1]) === 'ALTER TABLE stu_personal_tcis ADD COLUMN IF NOT EXISTS personality TEXT NULL AFTER instructions'
  && str_contains($statements77[2], "VALUES ('077_personal_tci_personality')"), 'migration 077: one new column, nothing else');
tci_test(!preg_match('~\b(DROP|TRUNCATE|RENAME|DELETE FROM|MODIFY)\b~i', implode("\n", $statements77)), 'migration 077 removes and changes nothing');
$migration78 = (string)file_get_contents($root . '/database/migrations/078_personal_tci_chat.sql');
$statements78 = array_values(array_filter(array_map('trim', explode(';', (string)preg_replace('~--[^\n]*~', '', $migration78))), 'strlen'));
tci_test(count($statements78) === 4 && str_starts_with($statements78[0], 'SET NAMES utf8mb4')
  && preg_replace('~\s+~', ' ', $statements78[1]) === 'ALTER TABLE stu_personal_tcis ADD COLUMN IF NOT EXISTS chat_session_id VARCHAR(40) NULL AFTER personality'
  && preg_replace('~\s+~', ' ', $statements78[2]) === 'ALTER TABLE stu_ember_browse_jobs ADD COLUMN IF NOT EXISTS speaker_system TEXT NULL'
  && str_contains($statements78[3], "VALUES ('078_personal_tci_chat')"), 'migration 078: the one chat and the browser task\'s speaker, two new columns');
tci_test(!preg_match('~\b(DROP|TRUNCATE|RENAME|DELETE FROM|MODIFY|UPDATE\s+stu_)\b~i', implode("\n", $statements78)),
  'migration 078 removes and changes nothing (the earlier test conversations go from the TCI\'s page, not here)');
// 0.9.69: migration 079, two new tables, removed with the TCI and with the account.
$migration79 = (string)file_get_contents($root . '/database/migrations/079_personal_tci_rights.sql');
$statements79 = array_values(array_filter(array_map('trim', explode(';', (string)preg_replace('~--[^\n]*~', '', $migration79))), 'strlen'));
tci_test(count($statements79) === 4 && str_starts_with($statements79[0], 'SET NAMES utf8mb4')
  && str_starts_with($statements79[1], 'CREATE TABLE IF NOT EXISTS stu_personal_tci_rights')
  && str_starts_with($statements79[2], 'CREATE TABLE IF NOT EXISTS stu_personal_tci_approvals')
  && str_contains($statements79[3], "VALUES ('079_personal_tci_rights')"), 'migration 079: two new tables, nothing else');
tci_test(!preg_match('~\b(DROP|TRUNCATE|RENAME|DELETE FROM|MODIFY|ALTER|UPDATE\s+stu_)\b~i', implode("\n", $statements79)),
  'migration 079 removes and changes nothing that was there');
tci_test(substr_count($migration79, 'REFERENCES stu_personal_tcis(id) ON DELETE CASCADE') === 2
  && substr_count($migration79, 'REFERENCES stu_users(id) ON DELETE CASCADE') === 2 && str_contains($migration79, 'PRIMARY KEY (tci_id, tool)'),
  'one level per tool, gone with the TCI and with the account');
tci_test(!preg_match('~\b(password|secret|token|value|field_value|page_text)\b~i', implode("\n", $statements79)),
  'the history keeps no field value, no password and no page text');

// --- 10. The wiring: every endpoint binds, refuses and keeps the two apart. ---
$src = static fn(string $file): string => (string)file_get_contents($root . '/' . $file);
$sessionStore = $src('api/console_session_store.php');
$requireAt = strpos($sessionStore, 'function coreui_console_session_require(');
tci_test($requireAt !== false && str_contains(substr($sessionStore, $requireAt, 2200), 'coreui_tci_bind(($row[\'personal_tci_id\'] ?? null) !== null ? coreui_tci_for_session($pdo, $uid, $sessionId) : null);'),
  'every request on a conversation binds to its speaker');
tci_test(str_contains($sessionStore, "\$sql .= ' AND s.personal_tci_id IS NULL';") && str_contains($sessionStore, "\$sql .= ' AND s.personal_tci_id = ?';"),
  'Mara\'s chat list and the TCI\'s conversations never mix');
tci_test(str_contains($sessionStore, "if (\$tciId !== '' && (\$projectId !== '' || !coreui_tci_schema_ready(\$pdo))) throw new InvalidArgumentException('invalid_session');"),
  'a TCI conversation is never in a project');
foreach (['api/chat.php', 'api/console_stream.php'] as $file) {
  $code = $src($file);
  $at = strpos($code, 'coreui_tci_turn_refusal($pdo, coreui_tci_current())');
  $req = $at === false ? false : strrpos(substr($code, 0, $at), 'coreui_console_session_require(');
  tci_test($req !== false && $at - $req < 900, "{$file} refuses a paused or switched-off TCI right after binding");
}
tci_test(str_contains($src('api/voice_live.php'), "stu_json(['ok' => false, 'error' => 'not_available_for_tci'], 409);"), 'the call is a later stage');
foreach (['api/console_project_store.php', 'api/console_branch_store.php', 'api/console_chat_lock_store.php'] as $file) {
  tci_test(str_contains($src($file), 'not_available_for_tci'), "{$file}: not in a TCI conversation");
}
tci_test(str_contains($src('api/console_chat_tools.php'), "' AND s.personal_tci_id IS NULL'"), 'Mara\'s chat search never finds a TCI conversation');
tci_test(str_contains($src('api/data_controls_store.php'), "' AND personal_tci_id IS NULL'"), 'the data controls cover Mara\'s chats');
tci_test(str_contains($src('api/image_gen.php'), "if (function_exists('coreui_tci_current') && coreui_tci_current() !== null) return false;")
  && str_contains($src('api/chat.php'), "\$reference = !empty(\$request['self_reference']) && !\$tciImage ? coreui_profile_image_reference(\$pdo, \$uid) : null;"),
  'Mara\'s reference pictures stay hers');
$sessionsApi = $src('api/console_sessions.php');
tci_test(str_contains($sessionsApi, "\$tci = (\$_GET['area'] ?? '') === 'tci' ? coreui_tci_require(\$pdo, (int)\$uid) : null;")
  && str_contains($sessionsApi, "\$refusal = coreui_tci_turn_refusal(\$pdo, \$tci);"), 'the conversation list and a new conversation of the TCI');
// 0.9.67: one chat without end. The list holds it only, a new chat is that chat, and the chat actions refuse it.
tci_test(str_contains($sessionsApi, "\$chatId = coreui_tci_chat_prepare(\$pdo, (int)\$uid, \$tci)['id'];")
  && str_contains($sessionsApi, "static fn(array \$row): bool => \$chatId !== '' && (string)\$row['id'] === \$chatId")
  && str_contains($sessionsApi, "\$session = coreui_tci_chat_open(\$pdo, (int)\$uid, \$tci);"), 'the list shows the one chat, a new chat is that chat');
$guardAt = strpos($sessionsApi, "if (in_array(\$action, ['archive', 'restore', 'pin', 'delete', 'delete_permanently'], true)\n"
  . "      && coreui_tci_for_session(\$pdo, (int)\$uid, \$sessionId) !== null) {\n    throw new RuntimeException('tci_chat_permanent');");
tci_test($guardAt !== false && $guardAt < strpos($sessionsApi, "if (\$action === 'archive')") && $guardAt < strpos($sessionsApi, "if (\$action === 'delete' || \$action === 'delete_permanently')")
  && $guardAt < strpos($sessionsApi, "if (\$action === 'pin')") && $guardAt < strpos($sessionsApi, "if (\$action === 'restore')"), 'archive, restore, pin and delete of the TCI\'s chat are refused before they run');
tci_test(str_contains($sessionsApi, "'tci_paused','tci_chat_permanent','tci_working','session_create_conflict'], true) ? 409"), 'those refusals are 409');
tci_test(str_contains($src('api/console_chat_lock_store.php'), "if (function_exists('coreui_tci_current') && coreui_tci_current()!==null) throw new RuntimeException('not_available_for_tci');"),
  'the TCI\'s chat is never locked away');
// 0.9.67: a TCI turn answers as the TCI on the owner's Core, wherever the answer is written.
$chatSrc = $src('api/chat.php');
tci_test(str_contains($chatSrc, "\$auto = \$tciTurn ? '' : trim((string)(\$GLOBALS['COREUI_AUTO_SELECTED_CORE'] ?? ''));")
  && str_contains($src('api/ai_settings.php'), "return coreui_tci_runtime_settings(\$value);"),
  'a TCI turn: no automatic Core choice of Mara\'s chat and the owner\'s Core in the turn\'s settings');
tci_test(str_contains($chatSrc, "\$speakerSystem = \$ch === 'console' && function_exists('coreui_tci_current') && coreui_tci_current() !== null\n"
  . "    && coreui_tci_speaker_column_ready(\$pdo) ? coreui_tci_turn_system() : '';")
  && str_contains($chatSrc, "(\$speakerSystem !== '' ? \", speaker_system\" : \"\")")
  && str_contains($chatSrc, "\$speakerSystem !== '' ? [\$speakerSystem] : []"), 'a browser task of a TCI carries its system text, Mara\'s none');
tci_test(substr_count($chatSrc, "&& !ember_tci_smalltalk_turn(\$cleanLoreQuestion)") === 2, 'both answer paths skip the knowledge search for small talk with the TCI');
tci_test(str_contains($chatSrc, "|| (\$maraCid !== '' && \$cid === \$maraCid);")
  && str_contains($src('api/console_messages.php'), "|| (\$maraCid !== '' && strtolower((string)(\$row['character_id'] ?? '')) === \$maraCid);")
  && str_contains($src('api/console_action_store.php'), "&& strtolower((string)(\$row['character_id'] ?? '')) === strtolower(ember_mara_character_id()));"),
  'in a TCI conversation a line stored under Mara\'s id stands on the assistant\'s side (history, list, actions)');
$adminSrc = $src('api/admin.php');
tci_test(str_contains($adminSrc, "if (\$name === '' || coreui_core_is_generator(\$name) || coreui_provider_is_choice(\$name) || !coreui_tci_core_valid(\$name)) continue;")
  && str_contains($adminSrc, "foreach (coreui_ai_external_cores(\$pdo,\$uid) as \$external)")
  && str_contains($adminSrc, "if (!coreui_tci_core_valid(\$core) || !in_array(\$core, \$names, true)) {")
  && str_contains($adminSrc, "'error' => \$names === [] ? 'core_list_unavailable' : 'invalid_core'")
  && str_contains($adminSrc, "['enabled' => \$enabled, 'core' => \$saved['core'] !== '' ? \$saved['core'] : 'standard']"),
  'Admin Core: only an installed chat Core or offered external Core, the choice in the audit');
$worker = $src('tools/ember_browse_worker.py');
tci_test(str_contains($worker, 'def conversation_speaker(') && str_contains($worker, 'def speaker_system(')
  && str_contains($worker, 'raise RuntimeError("tci_not_found")'), 'the browser worker writes in the TCI\'s name and voice');
$api = $src('api/personal_tci.php');
tci_test(str_contains($api, "\$chat = \$tci !== null && \$ensure && \$reason === '' ? coreui_tci_chat_prepare(\$pdo, \$uid, \$tci) : null;"),
  'only the TCI\'s own page prepares its one chat');
$csrfAt = strpos($api, 'stu_require_csrf();');
tci_test($csrfAt !== false && $csrfAt < strpos($api, "\$body = stu_read_json_body();") && $csrfAt < strpos($api, 'coreui_profile_store_avatar(')
  && $csrfAt > strpos($api, "if (\$method === 'GET') {"), 'every change needs the CSRF token');
tci_test(str_contains($api, "coreui_profile_store_avatar(\$pdo, \$uid, 'tci', \$_FILES['file'], \$_POST['crop'] ?? null);")
  && str_contains($api, "coreui_tci_delete(\$pdo, \$uid, (string)(\$body['confirm_name'] ?? ''))")
  && str_contains($api, "stu_json(['ok' => false, 'error' => 'personal_tci_failed'], 500);") && !str_contains($api, 'getMessage(), 500'),
  'the endpoint: picture in its own slot, deletion with the name, no inner error shown');
$admin = $src('api/admin.php');
$getAt = strpos($admin, "if (\$action === 'personal_tci_settings') {");
$saveAt = strpos($admin, "if (\$action === 'personal_tci_save') {");
tci_test($getAt !== false && str_contains(substr($admin, $getAt, 200), "if (\$actorLevel !== 0) stu_json(['ok' => false, 'error' => 'owner_only'], 403);")
  && $saveAt > strpos($admin, 'stu_require_csrf();')
  && str_contains(substr($admin, $saveAt, 200), "if (\$actorLevel !== 0) stu_json(['ok' => false, 'error' => 'owner_only'], 403);"), 'only the owner switches the area');
tci_test(str_contains($src('api/account_data_map.php'), "'stu_personal_tcis' => ['link' => ['user_id'], 'export' => 'personal_tci', 'delete' => 'cascade'],"),
  'the data map knows the table');
tci_test(str_contains($src('api/account_delete.php'), "OR (scope = 'character' AND user_id = ? AND character_id LIKE 'tci!_%' ESCAPE '!')"),
  'the account deletion takes the TCI\'s memories');
tci_test(str_contains($src('api/account_export_store.php'), "'personal_tci' => coreui_export_rows(\$pdo,"), 'the export holds the TCI');
// 0.9.65: the ready TCI only from its own page (ensure=1), and in every answer to a change there.
tci_test(str_contains($api, "stu_json(coreui_tci_state(\$pdo, \$uid, (string)(\$_GET['ensure'] ?? '') === '1'));")
  && substr_count($api, 'coreui_tci_state($pdo, $uid, true)') === 7 && !str_contains($api, 'coreui_tci_state($pdo, $uid, false)'),
  'the endpoint makes the ready TCI on a GET with ensure=1 and after every change');
tci_test(str_contains($api, "\$tci = \$ready && !\$guest ? (\$ensure && \$enabled ? coreui_tci_ensure(\$pdo, \$uid) : coreui_tci_for_user(\$pdo, \$uid)) : null;"),
  'never for a guest, never while the area is off');
$appJs = $src('js/console-app.js');
tci_test(str_contains($appJs, "return loadTci(true).then(applyTciState, function () { applyTciState(null); });")
  && substr_count($appJs, 'loadTci(true)') === 1 && str_contains($appJs, "return loadTci().then(function (d) {"),
  'only the TCI\'s page asks for it; the home screen look from Mara\'s page does not');
tci_test(str_contains($src('api/account_export_store.php'), "\$tciPetColumn = \$pdo->query('SELECT pet FROM stu_personal_tcis LIMIT 0') !== false ? 'pet,' : '';"),
  'the export holds the TCI\'s pet when the column is there');
// 0.9.66: its personality: the endpoint action, the presets in every answer, the export.
tci_test(str_contains($api, "if (\$action === 'personality') {\n    coreui_tci_set_personality(\$pdo, \$uid, \$body['text'] ?? null);")
  && str_contains($api, "'personality_presets' => coreui_tci_personality_presets(),") && str_contains($api, "'personality_chars' => COREUI_TCI_PERSONALITY_MAX"),
  'the endpoint changes its personality and sends the presets with every answer');
tci_test(str_contains($src('api/account_export_store.php'), "\$tciPersonalityColumn = \$pdo->query('SELECT personality FROM stu_personal_tcis LIMIT 0') !== false ? 'personality,' : '';")
  && str_contains($src('api/account_export_store.php'), ". \$tciPetColumn . \$tciPersonalityColumn . 'created_at,updated_at '"),
  'the export holds the TCI\'s personality when the column is there');

// 0.9.68: its activities. The status of a request from its newest run and, while that waits, from its task.
require_once $root . '/api/personal_tci_activities.php';
$act = static fn(string $status, ?array $browse = null, ?array $research = null): array
  => coreui_tci_activity_state(['status' => $status], $browse, $research);
tci_test($act('queued') === ['waiting', null] && $act('running') === ['running', null] && $act('completed') === ['done', null]
  && $act('failed') === ['failed', null] && $act('cancelled') === ['cancelled', null] && $act('interrupted') === ['paused', null]
  && $act('waiting_tool') === ['waiting', null] && $act('unknown') === ['failed', null], 'activities: each run status has its state');
foreach (['login', 'verify', 'takeover', 'write_site', 'write_commit'] as $kind) {
  tci_test($act('waiting_tool', ['status' => 'running', 'wait_kind' => $kind, 'wait_open' => '1']) === ['attention', $kind],
    "activities: the browser waits for the person ({$kind})");
}
tci_test($act('waiting_tool', ['status' => 'running', 'wait_kind' => 'login', 'wait_open' => '0']) === ['running', null]
  && $act('waiting_tool', ['status' => 'running', 'wait_kind' => 'other', 'wait_open' => '1']) === ['running', null]
  && $act('waiting_tool', ['status' => 'running', 'wait_kind' => null, 'wait_open' => '0']) === ['running', null]
  && $act('waiting_tool', ['status' => 'queued', 'wait_kind' => null, 'wait_open' => '0']) === ['waiting', null]
  && $act('waiting_tool', ['status' => 'done', 'wait_kind' => null, 'wait_open' => '0']) === ['running', null],
  'activities: an expired or unknown wait is no attention, a queued browser task waits');
tci_test($act('waiting_tool', null, ['status' => 'editing', 'autostart' => '1']) === ['attention', 'research_plan']
  && $act('waiting_tool', null, ['status' => 'planned', 'autostart' => '0']) === ['attention', 'research_plan']
  && $act('waiting_tool', null, ['status' => 'planned', 'autostart' => '1']) === ['waiting', null]
  && $act('waiting_tool', null, ['status' => 'queued', 'autostart' => '0']) === ['waiting', null]
  && $act('waiting_tool', null, ['status' => 'running', 'autostart' => '0']) === ['running', null]
  && $act('waiting_tool', null, ['status' => 'writing', 'autostart' => '0']) === ['running', null],
  'activities: a research plan without its countdown waits for the person, one with it starts by itself');
tci_test(coreui_tci_activity_title("\n \n  Suche   eine\tZugverbindung \nZweite Zeile") === 'Suche eine Zugverbindung'
  && coreui_tci_activity_title("Glocke\u{0007}klingt") === 'Glocke klingt' && coreui_tci_activity_title(" \n ") === ''
  && coreui_tci_activity_title(str_repeat('ä', 90)) === str_repeat('ä', 90)
  && coreui_tci_activity_title(str_repeat('ä', 91)) === str_repeat('ä', 89) . "\u{2026}",
  'activities: the title is the first line of the person\'s words, at most 90 characters');
$actSrc = $src('api/personal_tci_activities.php');
$actSql = '';
foreach (token_get_all($actSrc) as $token) if (is_array($token) && $token[0] === T_CONSTANT_ENCAPSED_STRING) $actSql .= $token[1] . "\n";
tci_test($actSql !== '' && preg_match('/\b(INSERT|UPDATE|DELETE|REPLACE|ALTER|DROP|TRUNCATE|CREATE)\b/', $actSql) === 0
  && str_contains($actSql, 'SELECT') && substr_count($actSrc, 'coreui_tci_activities_settle($pdo, $uid, $sessionId);') === 2,
  'activities: the store only reads; only the chat\'s own settling of ended runs comes first');
tci_test(str_contains($actSrc, "AND w.title NOT IN (' . \$context . ') AND w.title NOT LIKE \\'Skill geladen%\\'")
  && str_contains($src('api/chat.php'), "'Privates Wissen durchsucht', \$meta);")
  && str_contains($src('api/chat.php'), "coreui_work_record(\$pdo, 'tool', 'success', 'CoreAI-Handbuch nachgeschlagen',")
  && str_contains($src('api/chat.php'), "coreui_work_record(\$pdo,'tool','info','Werkzeugmarker ohne Werkzeug in diesem Zug entfernt',")
  && str_contains($src('api/skills.php'), "coreui_work_record(\$pdo, 'tool', 'info', 'Skill geladen: ' . \$id,"),
  'activities: the lookups that run on their own carry the names the chat records');
$tciApi = $src('api/personal_tci.php');
tci_test(str_contains($tciApi, "if (\$action === 'activities') stu_json(coreui_tci_activities_state(\$pdo, \$uid));")
  && str_contains($tciApi, "  \$tci = coreui_tci_require(\$pdo, \$uid);\n  \$ready = coreui_tci_activities_ready(\$pdo);")
  && str_contains($tciApi, "      \$tci = coreui_tci_require(\$pdo, \$uid);\n      \$turn = (string)(\$_GET['id'] ?? '');\n"
    . "      if (!preg_match('/^[1-9][0-9]{0,18}\$/D', \$turn)) coreui_tci_fail('invalid_input', 422);")
  && str_contains($tciApi, "if (\$activity === null) coreui_tci_fail('activity_not_found', 404);")
  && str_contains($tciApi, "require_once __DIR__ . '/personal_tci_activities.php';"),
  'activities: the endpoint reads them only for a usable TCI of the account, an id only as a number');

// 0.9.69: its rights narrow every tool switch of its requests (never Mara's), and the endpoints that act on its tasks ask them.
$chatSrc = $src('api/chat.php');
tci_test(str_contains($chatSrc, "return \$allowed && coreui_personalization_tool_allowed('web') && coreui_tci_tool_allowed('web');")
  && str_contains($chatSrc, "return \$allowed && coreui_personalization_tool_allowed('browse') && coreui_tci_tool_allowed('browse');")
  && str_contains($chatSrc, "return \$allowed && coreui_tci_tool_allowed('python');")
  && str_contains($chatSrc, "return \$known[\$uid] && coreui_tci_tool_allowed('image');")
  && str_contains($chatSrc, "return \$known[\$uid] && coreui_tci_tool_allowed('browse_write');"),
  'rights: each tool switch of a request also asks the TCI\'s right, after the owner\'s and the server\'s');
tci_test(str_contains($chatSrc, "\$tciRefusal = coreui_tci_research_refusal(\$pdo);\n    if (\$tciRefusal !== '') return \$tciRefusal;")
  && str_contains($chatSrc, "if (\$tciDeepGoal !== null) return coreui_tci_deep_reply(\$pdo, \$consoleUid, (string)\$consoleSessionId, \$tciDeepGoal);")
  && str_contains($src('api/console_stream.php'), "\$fallback = coreui_tci_deep_reply(\$pdo, (int)\$uid, \$sessionId, \$tciDeepGoal);"),
  'rights: a research it may not start is refused in its voice; one it starts itself answers with the plan (both paths)');
tci_test(str_contains($chatSrc, "\$tciTask = function_exists('coreui_tci_task_goal_is') && coreui_tci_task_goal_is(\$goal);")
  && str_contains($chatSrc, "&& ember_browse_task_allowed((int)\$recipientUid)) ? 'write' : null;"),
  'rights: only its own browser task may ask to change things, and only while browse_write allows it');
tci_test(str_contains($chatSrc, '(?:WEB|BROWSE|DEEP|ERLEDIGEN)[ \t]*:'), 'rights: its markers never reach the chat as text');
$bwSrc = $src('api/console_browse_write.php');
tci_test(str_contains($bwSrc, "\$grants = \$decision === 'allow' || \$decision === 'confirm';")
  && str_contains($bwSrc, "if (\$grants && (!coreui_tci_tool_allowed('browse', \$pdo) || !coreui_tci_tool_allowed('browse_write', \$pdo))) {\n"
    . "    stu_json(['ok'=>false, 'error'=>'tci_right_denied'], 403);")
  && strpos($bwSrc, 'coreui_console_session_require($pdo, $uid, $sessionId') < strpos($bwSrc, '$grants && (!coreui_tci_tool_allowed'),
  'rights: allowing a website or confirming a submit needs the rights of the chat\'s TCI (bound first); refusing and stopping always work');
$drSrc = $src('api/deep_research.php');
tci_test(str_contains($drSrc, "\$refusal = coreui_tci_research_start_refusal(\$pdo, \$uid, \$researchRow);")
  && str_contains($drSrc, "stu_json(['ok' => false, 'error' => \$refusal], \$refusal === 'tci_not_found' ? 404 : 403);")
  && str_contains($drSrc, "coreui_tci_research_decided(\$pdo, \$uid, \$researchRow, \$action === 'start' ? 'started' : 'stopped');")
  && str_contains($src('api/deep_research_store.php'), "coreui_tci_research_autostart(COREUI_DR_AUTOSTART_SECONDS, \$pdo)"),
  'rights: a start needs research and the web search, each start and stop goes into its history, a plan waits for Starten when asked');
tci_test(str_contains($tciApi, "if (\$action === 'approvals') stu_json(coreui_tci_approvals_answer(\$pdo, \$uid));")
  && strpos($tciApi, 'stu_require_csrf();') < strpos($tciApi, "if (\$action === 'set_right') {")
  && str_contains($tciApi, "\$result = coreui_tci_right_set(\$pdo, \$uid, \$body['tool'] ?? null, \$body['level'] ?? null);")
  && str_contains($tciApi, "\$tci = coreui_tci_require(\$pdo, \$uid, true);\n  return coreui_tci_approvals_state("),
  'rights: the endpoint reads them for the account\'s TCI (also while paused or switched off) and changes one only with the token');
$gate = $src('tools/coreai_browse_write.py');
tci_test(str_contains($gate, 'cur.execute("SELECT write_scope FROM stu_ember_browse_jobs WHERE id=%s", (self.job_id,))'),
  'rights: the browser worker reads the task\'s write scope again, so writing stops when the right is taken back');

// 0.9.72: the bounded read-only capability boundary, independent of the installed plugins.
require_once $root . '/api/personal_tci_background.php';
$adapter = ['read_only'=>true,'authorize'=>static fn(array $job):bool=>$job['user_id']===7,
  'read'=>static fn(string $query,array $job):array=>[]];
$registry = ['future_connector'=>$adapter,'write'=>array_replace($adapter,['read_only'=>false]),
  'none'=>$adapter,'local'=>$adapter,'denied'=>array_replace($adapter,['authorize'=>static fn()=>false]),
  'bad-name'=>$adapter,'absent'=>[]];
tci_test(array_keys(coreui_tci_bg_tools($registry,['user_id'=>7]))===['future_connector']
  && coreui_tci_bg_tools($registry,['user_id'=>8])===[], 'background: only authorized read-only account adapters');
tci_test(coreui_tci_bg_parse_plan('{"tool":"local","goal":"Draft","query":""}',[],false)===['tool'=>'local','goal'=>'Draft','query'=>''],
  'background: explicit local work');
tci_test(coreui_tci_bg_parse_plan('{"tool":"none"}',[],true)['tool']==='none'
  && coreui_tci_bg_parse_plan('{"tool":"none"}',[],false)===null
  && coreui_tci_bg_parse_plan('{"tool":"future_connector","goal":"Read","query":"Test"}',[],false)===null
  && coreui_tci_bg_parse_plan('{"tool":"future_connector","goal":"Read","query":"Test"}',['future_connector'],false)['query']==='Test',
  'background: skip only initiative and no invented tools');
tci_test(coreui_tci_discovery_plan('{"topic":"github"}')['query']===COREUI_TCI_PUBLIC_TOPICS['github']
  && coreui_tci_discovery_plan('{"topic":"none"}')['tool']==='none'
  && coreui_tci_discovery_plan('{"topic":"github","query":"private data"}')===null
  && coreui_tci_discovery_plan('{"topic":"private data"}')===null,
  'proactive feed: only fixed public topics or no search, never model-provided queries');
tci_test(coreui_tci_bg_parse_plan('{"tool":"local","goal":"Build project","query":"","kind":"goal"}',[],true)['kind']==='goal'
  && !isset(coreui_tci_bg_parse_plan('{"tool":"web","goal":"Read","query":"News","kind":"goal"}',['web'],true)['kind']),
  'initiative: only local goal proposals');
// 0.9.75: a single fenced plan is valid, prose and unapproved tools still fail.
$tciFenced="```json\n".'{"tool":"web","goal":"Read news","query":"Current news"}'."\n```";
tci_test(coreui_tci_bg_parse_plan($tciFenced,['web'],false)['query']==='Current news'
  && coreui_tci_bg_parse_plan($tciFenced,[],false)===null
  && coreui_tci_bg_parse_plan("extra text ".$tciFenced,['web'],false)===null,
  'background: accept only an exact authorized JSON plan with optional Markdown fence');
// 0.9.79: screenshot regression: news portals are not news articles.
$newsTask=['origin'=>'manual','repeat_minutes'=>60,'goal'=>'Nach aktuellen News immer im Netz gucken und mich benachrichtigen'];
tci_test(coreui_tci_news_task($newsTask) && coreui_tci_news_task(['origin'=>'feed','repeat_minutes'=>180])
  && coreui_tci_news_task(['origin'=>'manual','repeat_minutes'=>1440,'goal'=>'Feed-Thema: GitHub'])
  && !coreui_tci_news_task(['origin'=>'manual','repeat_minutes'=>60,'goal'=>'Wetter und Preise überwachen'])
  && coreui_tci_news_task(array_replace($newsTask,['repeat_minutes'=>0]))
  && !coreui_tci_news_task(['origin'=>'manual','repeat_minutes'=>0,'goal'=>'Schreibe einen fiktiven News Artikel']),
  'news: previous one-off and recurring news research and feed topics share the evidence gate');
$portalRows=[];
foreach (['https://www.n-tv.de/','http://sz.de','https://www.nachrichten.at/','https://www.bild.de/','http://faz.net','https://example.test/news/index.html','https://example.test/category/technology-news'] as $url)
  $portalRows[]=['url'=>$url,'title'=>'Current news from the world of technology','content'=>str_repeat('General news and reports from around the world. ',3)];
$article=['url'=>'https://example.test/news/project-alpha-releases-new-version','title'=>'Project Alpha releases a new version','content'=>'Project Alpha version 3.2 ships with a new API and a migration tool for existing installations.', 'date'=>'2027-01-01'];
$article2=['url'=>'https://github.com/example/project/releases/tag/version-3.2.1','title'=>'Project Alpha publishes maintenance update','content'=>'The maintenance update fixes a migration defect and includes an updated command-line client.', 'date'=>''];
tci_test(coreui_tci_news_candidates($portalRows,'2027-01-01')===[],
  'news: reject screenshot homepages and navigation pages');
$articleRows=coreui_tci_news_candidates(array_merge($portalRows,[$article,$article2]),'2027-01-01');
$expectedRows=array_map(static fn($r)=>['title'=>$r['title'],'url'=>$r['url'],'content'=>$r['content'],'date'=>$r['date']],[$article,$article2]);
tci_test($articleRows===$expectedRows,'news: preserve exact article and release evidence in canonical field order');
tci_test(coreui_tci_news_candidates([array_replace($article,['date'=>'2026-10-01']),array_replace($article,['content'=>'Too short']),array_replace($article,['url'=>'https://example.test@evil.test/news/read-this'])],'2027-01-01')===[],
  'news: reject stale dates, insufficient excerpts and deceptive URLs');
$summary='Project Alpha has released version 3.2 with a migration tool and a new API.';
$validNews=coreui_tci_news_report(json_encode(['items'=>[['source'=>1,'summary'=>$summary]]]),[$article,$article2]);
tci_test($validNews!==null && $validNews['urls']===[$article['url']] && str_starts_with($validNews['text'],$article['title']."\n")
  && str_contains($validNews['text'],'2027-01-01') && !str_contains($validNews['text'],$article2['url'])
  && coreui_tci_news_report('{"items":[]}',[$article])===['text'=>'','urls'=>[]]
  && coreui_tci_news_report('Please tell me which topic you want.',[$article])===null
  && coreui_tci_news_report(json_encode(['items'=>[['source'=>99,'summary'=>$summary]]]),[$article])===null
  && coreui_tci_news_report(json_encode(['items'=>[['source'=>1,'summary'=>'Sag mir doch bitte über welches Thema du gerne hören möchtest.']]]),[$article])===null
  && coreui_tci_news_report(json_encode(['items'=>[['source'=>1,'summary'=>$summary],['source'=>1,'summary'=>$summary]]]),[$article])===null,
  'news: render only selected evidence; reject invented source IDs, questions, malformed prose and duplicate IDs');
// 0.9.81: the shared dispatcher takes a scoped model call and never forces action.
tci_chat_load($root,['ember_initiative_choose','ember_initiative_dispatch','coreui_tci_context_budget']);
$executed=[];
$scope=['candidates'=>['draft'=>['description'=>'Prepare a draft']],
  'context'=>'owned dialogue','call'=>static fn($system,$input)=>($input==='owned dialogue' && str_contains($system,'nichts davon'))?'{"choice":2}':null,
  'execute'=>static function($tool,$candidate)use(&$executed){$executed[]=$tool;return true;}];
tci_test(ember_initiative_dispatch($mem,$scope)['action']==='none_chosen' && !$executed,
  'shared initiative: one candidate never forces an action');
$scope['call']=static fn()=> '{"choice":1}';
tci_test(ember_initiative_dispatch($mem,$scope)['action']==='draft' && $executed===['draft'],
  'shared initiative: chosen action reaches only the scoped executor');
$scope['call']=static fn()=> '{"choice":99}';
tci_test(ember_initiative_dispatch($mem,$scope)['action']==='none_chosen' && $executed===['draft'],
  'shared initiative: unknown candidate fails closed');
$longEvidence=str_repeat('Earlier context. ',35).'A late correction remains relevant.';
$privateContext=['user_evidence'=>json_encode([7=>$longEvidence,8=>'My private confidential account details']),
  'companion'=>json_encode(['taboos'=>'forbidden topic']),'memories'=>'Sensitive private notes'];
$fit=coreui_tci_initiative_fit($privateContext,8192);
tci_test((json_decode($fit['user_evidence'],true)[7]??null)===$longEvidence
  && coreui_tci_context_budget(32768)>coreui_tci_context_budget(8192),
  'shared initiative: whole evidence beyond 400 characters and model-based budget');
tci_test(coreui_tci_public_query('PostgreSQL logical replication improvements',$privateContext,['Rick'])!==null
  && coreui_tci_public_query('Rick account news',$privateContext,['Rick'])===null
  && coreui_tci_public_query('private confidential account details',$privateContext)===null
  && coreui_tci_public_query('name@example.org',$privateContext)===null
  && coreui_tci_public_query('account 123456789',$privateContext)===null
  && coreui_tci_public_query('forbidden topic news',$privateContext)===null,
  'shared initiative: public topic outside fixed catalog; private excerpts, name, email, identifiers and taboos refused');

// 0.9.80: local companion, literal taboos, and DST-aware delivery window.
$window=['start'=>'09:00','end'=>'18:00','timezone'=>'Europe/Berlin'];
tci_test(coreui_tci_proactive_window($window,new DateTimeImmutable('2027-01-01T08:00:00Z'))
  && !coreui_tci_proactive_window($window,new DateTimeImmutable('2027-01-01T17:00:00Z'))
  && coreui_tci_proactive_window($window,new DateTimeImmutable('2027-07-01T07:00:00Z'))
  && coreui_tci_proactive_window(['start'=>'22:00','end'=>'06:00','timezone'=>'UTC'],new DateTimeImmutable('2027-01-01T01:00:00Z'))
  && !coreui_tci_proactive_window(['start'=>'22:00','end'=>'06:00','timezone'=>'UTC'],new DateTimeImmutable('2027-01-01T13:00:00Z'))
  && !coreui_tci_proactive_window(['start'=>'99:00','end'=>'06:00','timezone'=>'UTC']),
  'companion: local and overnight windows, daylight savings and invalid hours');
$ctx=['user_evidence'=>json_encode([7=>'Prepare the report by 02.01.2027.',8=>'Please never suggest topic X again.']),
  'threads'=>'[]','companion'=>json_encode(['taboos'=>'topic X'])];
$reviewRaw=['threads'=>[['source'=>7,'title'=>'Report','note'=>'Draft due tomorrow','status'=>'open','due'=>'2027-01-02']],
  'message'=>['source'=>7,'kind'=>'draft','title'=>'Report','text'=>'Here is the completed draft of the planned report for revision.','expires'=>'2027-01-02']];
$review=coreui_tci_proactive_review(json_encode($reviewRaw),$ctx,'2027-01-01');
tci_test($review!==null && $review['message']['kind']==='draft' && $review['threads'][0]['due']==='2027-01-02',
  'companion: source-bound prepared draft and explicitly evidenced date');
$bad=$reviewRaw;$bad['message']['source']=99;
tci_test(coreui_tci_proactive_review(json_encode($bad),$ctx,'2027-01-01')===null
  && coreui_tci_proactive_review(json_encode($reviewRaw),$ctx,'2027-01-03')['message']===null,
  'companion: reject forged evidence and suppress expired result');
$bad=$reviewRaw;$bad['message']['text']='A new thing about topic X which should remain private.';
tci_test(coreui_tci_proactive_review(json_encode($bad),$ctx,'2027-01-01')['message']===null,
  'companion: explicit taboo is a deterministic publication gate');
$bad=$reviewRaw;$bad['threads'][0]['status']='resolved';
tci_test(coreui_tci_proactive_review(json_encode($bad),array_replace($ctx,['threads'=>json_encode($review['threads'])]),'2027-01-01')['threads'][0]['status']==='open',
  'companion: unchanged source or silence cannot resolve a tracked thread');
$newsA=['url'=>'https://news.example/a','title'=>'A'];
$newsB=['url'=>'https://news.example/b','title'=>'B'];
$firstNews=coreui_tci_bg_new_sources([$newsA,$newsA,['url'=>'not-a-url']],[]);
$nextNews=coreui_tci_bg_new_sources([$newsA,['url'=>'https://news.example/a#part'],$newsB],$firstNews['seen']);
tci_test($firstNews['rows']===[$newsA] && $nextNews['rows']===[$newsB] && count($nextNews['seen'])===2
  && coreui_tci_bg_new_sources([$newsA,$newsB],$nextNews['seen'])['rows']===[],
  'background: deduplicate source URLs between recurring reports');
// 0.9.83: contextual actions are validated, preference feedback is not a request.
$negative=[['kind'=>'news','title'=>'Heizungsförderung: Stichtag Januar 2027','feedback'=>'dismissed','sources'=>['https://news.example/heat']]];
$positive=['kind'=>'news','title'=>'PostgreSQL logical replication improvements','feedback'=>'interested','sources'=>[]];
$heat=['title'=>'Heizungsförderung für neue Anlagen','url'=>'https://news.example/other-heat'];
$dbNews=['title'=>'PostgreSQL logical replication release','url'=>'https://news.example/db'];
$different=['title'=>'New telescope images','url'=>'https://news.example/space'];
tci_test(coreui_tci_feedback_blocks($negative,'Other title',['https://news.example/heat#details'])
  && coreui_tci_feedback_filter_sources([$heat,$different,$dbNews],[$positive,...$negative])===[$dbNews,$different]
  && coreui_tci_feedback_filter_sources([$heat],[])===[$heat], 'feedback: local negative topic filtering and positive ranking independent of the Core');
tci_test(coreui_tci_result_feedback_allowed('task','resolved') && !coreui_tci_result_feedback_allowed('news','resolved')
  && !coreui_tci_result_feedback_allowed('checkin','interested') && coreui_tci_result_feedback_allowed('news',''), 'feedback: contextual whitelist and revocation');
tci_test(coreui_tci_result_actions(['kind'=>'feed','title'=>'Legacy headline','message'=>"title\nZusammenfassung anhand der verfügbaren Suchtreffer."])['kind']==='news'
  && coreui_tci_result_actions(['kind'=>'feed','title'=>'Legacy web research'])['kind']==='research', 'feedback: legacy receipts remain usable without guessing an unknown article');
$checkin=$reviewRaw;$checkin['message']['kind']='checkin';$checkin['message']['replies']=['Tell me more','<script>','Tell me more'];
tci_test(coreui_tci_proactive_review(json_encode($checkin),$ctx,'2027-01-01')['message']['replies']===['Tell me more'], 'feedback: model-generated conversational reply drafts are bounded and non-executable');
tci_test(coreui_tci_proactive_review(json_encode($reviewRaw),array_replace($ctx,['feedback'=>json_encode([['title'=>'Report','kind'=>'task','feedback'=>'resolved']])]),'2027-01-01')['message']===null,
  'feedback: a completed topic blocks an unsolicited repeat');
tci_test(coreui_tci_bg_goal(str_repeat('x',2001))==='' && coreui_tci_bg_goal(' ')==='',
  'background: bounded nonempty goals');
tci_test(str_contains($src('tools/personal-tci-background-worker.php'), "PHP_SAPI !== 'cli'")
  && str_contains($src('tools/ember_browse_worker.py'), 'personal-tci-background-worker.php')
  && str_contains($src('api/personal_tci.php'), "action === 'background_create'")
  && str_contains($src('api/personal_tci.php'), "action === 'background_edit'")
  && str_contains($src('api/personal_tci.php'), "action === 'background_delete'"),
  'background: CLI-only worker and authenticated API wiring');

$dbWanted = is_file($root . '/api/config.local.php') || getenv('COREUI_SELFTEST_DB') === '1';
if (!$dbWanted) {
  echo "CoreAI personal TCI: owner switch fails closed, input rules, no guest, refusals, speaker and identity, memories kept apart, "
    . "own system text with the Modelfile only read, how it talks like a person and its own personality, its answer style apart from Mara's, "
    . "a conversation whose TCI is gone, the status of its activities from their runs, its rights and its own work, additive migrations and wiring OK (no database here)\n";
  exit(0);
}

// --- 11. On the database: everything inside one transaction that is rolled back. ---
require_once $root . '/api/config.php';
require_once $root . '/api/db.php';
require_once $root . '/api/helpers.php';
require_once $root . '/api/profile_store.php';
require_once $root . '/api/console_session_store.php';
require_once $root . '/api/account_delete.php';
require_once $root . '/api/account_export_store.php';
require_once $root . '/api/console_agent_runs.php';
require_once $root . '/api/console_work_store.php';
// 0.9.69: what a right taken back stops at once (the browser's writing and tasks, a research).
require_once $root . '/api/browse_write.php';
require_once $root . '/api/deep_research_store.php';
$pdo = stu_pdo();
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
// Reading an app setting creates its table once, and MariaDB commits an open transaction on such a change.
stu_app_settings_install($pdo);
coreui_tci_bind(null);
tci_test((bool)$pdo->query("SELECT version FROM stu_schema_migrations WHERE version='075_personal_tci'")->fetchColumn(), 'migration 075 applied');
tci_test(coreui_tci_schema_ready($pdo), 'the area is ready');
tci_test((bool)$pdo->query("SELECT version FROM stu_schema_migrations WHERE version='076_personal_tci_pet'")->fetchColumn() && coreui_tci_pet_ready($pdo),
  'migration 076 applied: the pet column');
$count = static function (string $sql, array $params = []) use ($pdo): int {
  $st = $pdo->prepare($sql);
  $st->execute($params);
  return (int)$st->fetchColumn();
};
$mkUser = static function (string $name, int $guest = 0) use ($pdo): int {
  $pdo->prepare('INSERT INTO stu_users (username, is_guest, permission_level) VALUES (?, ?, 4)')->execute([$name, $guest]);
  return (int)$pdo->lastInsertId();
};
$mkMemory = static function (string $scope, ?int $uid, ?string $cid, string $fact) use ($pdo): int {
  $pdo->prepare('INSERT INTO ember_memories (fact, scope, user_id, character_id, fact_hash) VALUES (?, ?, ?, ?, ?)')
    ->execute([$fact, $scope, $uid, $cid, md5($fact)]);
  return (int)$pdo->lastInsertId();
};
$tag = bin2hex(random_bytes(5));
$settingBefore = $pdo->query("SELECT value FROM stu_app_settings WHERE k = 'personal_tci'")->fetchColumn();
$pdo->beginTransaction();
try {
  $a = $mkUser("tci-a-{$tag}@coreui.invalid");
  $b = $mkUser("tci-b-{$tag}@coreui.invalid");
  $guest = $mkUser("tci-guest-{$tag}@coreui.invalid", 1);
  coreui_tci_settings_save($pdo, true);

  // Creating and changing; one per account; the name rules.
  tci_refused(static fn() => coreui_tci_save($pdo, $guest, ['name' => 'Nova']), 'guest_not_allowed', 403, 'a guest makes no TCI');
  $nova = coreui_tci_save($pdo, $a, ['name' => 'Nova', 'role' => 'Planerin für Reisen', 'instructions' => "Antworte knapp.\nNenne Quellen."]);
  tci_test(preg_match('/^tci_[0-9a-f]{24}$/', $nova['id']) === 1 && $nova['name'] === 'Nova' && $nova['instructions'] === "Antworte knapp.\nNenne Quellen."
    && $nova['created_ts'] > 0, 'a TCI is made with its umlauts and lines');
  $again = coreui_tci_save($pdo, $a, ['name' => 'Nova', 'role' => 'Planerin', 'read_account_memories' => false]);
  tci_test($again['id'] === $nova['id'] && $again['role'] === 'Planerin' && $again['instructions'] === '', 'saving again changes it');
  $dup = false;
  try {
    $pdo->exec('SAVEPOINT tci_dup');
    $pdo->prepare('INSERT INTO stu_personal_tcis (id, user_id, name) VALUES (?, ?, ?)')->execute(['tci_' . bin2hex(random_bytes(12)), $a, 'Zweite']);
  } catch (PDOException $e) {
    $dup = ($e->errorInfo[0] ?? '') === '23000';
    $pdo->exec('ROLLBACK TO SAVEPOINT tci_dup');
  }
  tci_test($dup, 'the database keeps one TCI per account');
  $charName = substr('Tester' . $tag, 0, 32);
  $pdo->prepare('INSERT INTO stu_characters (id, user_id, name, name_norm) VALUES (?, ?, ?, ?)')
    ->execute(['ch_' . $tag, $a, $charName, strtolower($charName)]);
  tci_refused(static fn() => coreui_tci_save($pdo, $a, ['name' => strtoupper($charName)]), 'name_taken', 422, 'never the person\'s own name');
  tci_test(coreui_tci_for_user($pdo, $b) === null, 'the other account has none');
  $public = coreui_tci_public($pdo, coreui_tci_for_user($pdo, $a));
  tci_test($public['avatar_url'] === null && !array_key_exists('user_id', $public) && $public['paused'] === false
    && preg_match('/^\d{4}-\d\d-\d\dT/', (string)$public['created_at']) === 1, 'what the browser sees: no account id, no path');

  // 0.9.72: persistent controls and fenced result publication. All data is synthetic and rolled back.
  tci_test(coreui_tci_bg_ready($pdo) && (bool)$pdo->query("SELECT version FROM stu_schema_migrations WHERE version='082_tci_background_schedule'")->fetchColumn(), 'background: migrations 081 and 082 available');
  $bgUid=$mkUser("tci-bg-{$tag}@coreui.invalid");
  $bgTci=coreui_tci_save($pdo,$bgUid,['name'=>'Background Tester']);
  $bgSession=coreui_console_session_create($pdo,$bgUid,'Background','',$bgTci['id']);
  $pdo->prepare('UPDATE stu_personal_tcis SET chat_session_id=? WHERE id=?')->execute([$bgSession['id'],$bgTci['id']]);
  tci_test(!coreui_tci_bg_state($pdo,$bgUid)['enabled'], 'background: initiative off by default');
  coreui_tci_bg_set_enabled($pdo,$bgUid,true);
  tci_test(coreui_tci_bg_state($pdo,$bgUid)['enabled'], 'background: opt in');
  $bgId=coreui_tci_bg_create($pdo,$bgUid,'Synthetic task');
  $bgState=coreui_tci_bg_state($pdo,$bgUid);
  tci_test(count($bgState['items'])===1 && $bgState['items'][0]['status']==='queued'
    && coreui_tci_bg_state($pdo,$a)['items']===[], 'background: durable private queue');
  tci_refused(static fn()=>coreui_tci_bg_update($pdo,$a,$bgId,'cancel'),'activity_not_found',404,'background: other account cannot cancel');
  coreui_tci_bg_update($pdo,$bgUid,$bgId,'high');
  coreui_tci_bg_update($pdo,$bgUid,$bgId,'pause');
  $bgState=coreui_tci_bg_state($pdo,$bgUid);
  tci_test($bgState['items'][0]['status']==='paused' && $bgState['items'][0]['priority']===2, 'background: pause and priority');
  coreui_tci_bg_update($pdo,$bgUid,$bgId,'resume');
  // The actual claim and offer paths are scoped to this synthetic account.
  stu_app_setting_set($pdo,'maintenance_enabled','0');
  $bgJob=coreui_tci_bg_claim($pdo,$bgUid);
  tci_test(is_array($bgJob) && (int)$bgJob['id']===$bgId && $bgJob['tci_id']===$bgTci['id'],
    'background: actual worker claims the private queued task');
  $bgHash=hash('sha256',json_encode(coreui_tci_bg_source($pdo,$bgJob),JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE));
  tci_test(coreui_tci_bg_current($pdo,$bgJob), 'background: exact lease and scope');
  tci_test(coreui_tci_bg_complete($pdo,array_replace($bgJob,['claim_token'=>str_repeat('b',32)]),'Wrong',static fn()=>true,$bgHash)===0
    && coreui_tci_bg_complete($pdo,$bgJob,'Wrong',static fn()=>false,$bgHash)===0
    && coreui_tci_bg_complete($pdo,$bgJob,'Wrong',static fn()=>true,str_repeat('0',64))===0, 'background: stale lease, revoked capability and changed source cannot publish');
  $bgResult=coreui_tci_bg_complete($pdo,$bgJob,'Synthetic result',static fn()=>true,$bgHash);
  tci_test($bgResult>0 && coreui_tci_bg_complete($pdo,$bgJob,'Duplicate',static fn()=>true,$bgHash)===0
    && $count('SELECT COUNT(*) FROM stu_chat_messages WHERE id=? AND user_id=? AND session_id=? AND character_id=? AND reply_to_id IS NULL',[$bgResult,$bgUid,$bgSession['id'],$bgTci['id']])===1,
    'background: atomic result receipt, real speaker, no duplicate');
  coreui_tci_bg_offer($pdo,$bgUid);
  tci_test(count(coreui_tci_bg_state($pdo,$bgUid)['items'])===1,'background: no initiative from a background result');
  $pdo->prepare("INSERT INTO stu_chat_messages (channel,session_id,user_id,character_id,character_name,message) VALUES ('console',?,?,?,?,?)")
    ->execute([$bgSession['id'],$bgUid,'operator_'.$bgUid,'Operator','New synthetic request']);
  $bgRequest=(int)$pdo->lastInsertId();
  $pdo->prepare("INSERT INTO stu_chat_messages (channel,session_id,user_id,character_id,character_name,message,reply_to_id) VALUES ('console',?,?,?,?,?,?)")
    ->execute([$bgSession['id'],$bgUid,$bgTci['id'],$bgTci['name'],'Synthetic reply',$bgRequest]);
  coreui_tci_bg_offer($pdo,$bgUid);
  coreui_tci_bg_offer($pdo,$bgUid);
  $bgState=coreui_tci_bg_state($pdo,$bgUid);
  tci_test(count($bgState['items'])===2 && $bgState['items'][0]['origin']==='initiative'
    && $bgState['items'][0]['status']==='queued','background: one candidate after a new real chat reply');
  $initJob=coreui_tci_bg_claim($pdo,$bgUid);
  tci_test(is_array($initJob) && $initJob['origin']==='initiative','background: claim initiative');
  coreui_tci_bg_set_enabled($pdo,$bgUid,false);
  tci_test(!coreui_tci_bg_state($pdo,$bgUid)['enabled'] && !coreui_tci_bg_current($pdo,$initJob)
    && $count("SELECT COUNT(*) FROM stu_personal_tci_background_tasks WHERE id=? AND status='cancelled' AND lease_token IS NULL",[$initJob['id']])===1
    && $count("SELECT COUNT(*) FROM stu_personal_tci_background_tasks WHERE id=? AND result_message_id=?",[$bgId,$bgResult])===1,
    'background: disabling initiative revokes the active lease and keeps completed result');
  $bgCopy=coreui_account_export_build($pdo,$bgUid);
  tci_test(count($bgCopy['personal_tci_background_tasks'])===2 && count($bgCopy['personal_tci_background_prefs'])===1,
    'background: account export includes work and preferences');

  // 0.9.76: manual goals belong only to the exact account and personal TCI.
  tci_test(coreui_tci_workspace_ready($pdo) && (bool)$pdo->query("SELECT version FROM stu_schema_migrations WHERE version='087_tci_result_feedback'")->fetchColumn()
    && str_contains((string)$pdo->query("SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='stu_personal_tci_updates' AND COLUMN_NAME='kind'")->fetchColumn(),"'result'"),'workspace: migration ready including feedback receipts after replay');
  coreui_tci_workspace_goal($pdo,$bgUid,['operation'=>'save','id'=>0,'title'=>'Synthetic goal','note'=>'First note','category'=>'productivity']);
  $tracked=coreui_tci_workspace_state($pdo,$bgUid)['goals'][0];
  tci_test($tracked['title']==='Synthetic goal' && !$tracked['completed'],'workspace: persisted goal');
  tci_refused(static fn()=>coreui_tci_workspace_goal($pdo,$a,['operation'=>'delete','id'=>$tracked['id']]),'activity_not_found',404,'workspace: cross-account goal refused');
  tci_refused(static fn()=>coreui_tci_workspace_goal($pdo,$bgUid,['operation'=>'save','id'=>0,'title'=>'Invalid','category'=>'unknown']),'invalid_input',422,'workspace: invalid category refused');
  coreui_tci_workspace_goal($pdo,$bgUid,['operation'=>'save','id'=>$tracked['id'],'title'=>'Synthetic goal','note'=>'Updated progress','category'=>'productivity']);
  coreui_tci_workspace_goal($pdo,$bgUid,['operation'=>'complete','id'=>$tracked['id']]);
  $tracked=coreui_tci_workspace_state($pdo,$bgUid)['goals'][0];
  tci_test($tracked['completed'] && $tracked['note']==='Updated progress','workspace: edit and complete');
  coreui_tci_workspace_goal($pdo,$bgUid,['operation'=>'reopen','id'=>$tracked['id']]);
  tci_test(!coreui_tci_workspace_state($pdo,$bgUid)['goals'][0]['completed'],'workspace: reopen');
  tci_test(count(coreui_account_export_build($pdo,$bgUid)['personal_tci_goals'])===1,'workspace: goal export');
  coreui_tci_workspace_goal($pdo,$bgUid,['operation'=>'delete','id'=>$tracked['id']]);
  tci_test(coreui_tci_workspace_state($pdo,$bgUid)['goals']===[],'workspace: delete');
  // 0.9.75: real due-time scheduling, retry, and atomic repeat receipts.
  tci_refused(static fn()=>coreui_tci_bg_create($pdo,$bgUid,'Invalid repeat',15),'invalid_input',422,'background: reject unsupported intervals');
  $schedule=coreui_tci_bg_create($pdo,$bgUid,'Watch synthetic news',60);
  $run=coreui_tci_bg_claim($pdo,$bgUid);
  tci_test(is_array($run) && (int)$run['id']===$schedule && (int)$run['repeat_minutes']===60,'background: first recurring execution is due immediately');
  $hash=hash('sha256',json_encode(coreui_tci_bg_source($pdo,$run),JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE));
  $seen=coreui_tci_bg_new_sources([['url'=>'https://news.example/a']],[])['seen'];
  $msg=coreui_tci_bg_complete($pdo,$run,'First synthetic article summary',static fn()=>true,$hash,$seen,'web',['https://news.example/a','javascript:alert(1)']);
  tci_test($msg>0 && $count("SELECT COUNT(*) FROM stu_personal_tci_background_tasks WHERE id=? AND status='queued' AND repeat_minutes=60 AND next_run_at>NOW() AND attempts=0 AND plan_json IS NULL AND evidence_json IS NULL AND result_message_id=?",[$schedule,$msg])===1
    && coreui_tci_bg_claim($pdo,$bgUid)===null && coreui_tci_bg_complete($pdo,$run,'Duplicate',static fn()=>true,$hash,$seen)===0,
    'background: next run is deferred and the original lease cannot publish twice');
  $feed=coreui_tci_workspace_state($pdo,$bgUid)['feed'];
  tci_test(count($feed)===1 && $feed[0]['message_id']===$msg && $feed[0]['text']==='First synthetic article summary' && $feed[0]['sources']===['https://news.example/a']
    && coreui_tci_workspace_state($pdo,$a)['feed']===[], 'workspace: only real indexed private news, safe links');
  tci_test(count(coreui_account_export_build($pdo,$bgUid)['personal_tci_updates'])===2,'workspace: export includes the prior local result and the news receipt');
  tci_test($feed[0]['actions']['kind']==='news' && coreui_tci_result_actions_map($pdo,$bgUid,$bgTci['id'],$bgSession['id'],[$msg])[$msg]['kind']==='news','feedback: chat and Feed expose server-owned result type');
  tci_refused(static fn()=>coreui_tci_result_feedback($pdo,$a,$msg,'dismissed'),'activity_not_found',404,'feedback: reject a foreign receipt');
  tci_refused(static fn()=>coreui_tci_result_feedback($pdo,$bgUid,$bgRequest,'dismissed'),'activity_not_found',404,'feedback: reject ordinary user messages');
  tci_refused(static fn()=>coreui_tci_result_feedback($pdo,$bgUid,$msg,'resolved'),'invalid_input',422,'feedback: a news article is not a task');
  $beforeFeedback=$count('SELECT COUNT(*) FROM stu_chat_messages WHERE user_id=? AND session_id=?',[$bgUid,$bgSession['id']]);
  coreui_tci_result_feedback($pdo,$bgUid,$msg,'dismissed');
  $f=coreui_tci_result_feedback_context($pdo,$bgUid,$bgTci['id'],$bgSession['id']);
  tci_test(count($f)===1 && $f[0]['feedback']==='dismissed' && $f[0]['id']===$msg
    && coreui_tci_feedback_blocks($f,'Different title',['https://news.example/a'])
    && coreui_tci_result_feedback_context($pdo,$a,$bgTci['id'],$bgSession['id'])===[]
    && $count('SELECT COUNT(*) FROM stu_chat_messages WHERE user_id=? AND session_id=?',[$bgUid,$bgSession['id']])===$beforeFeedback, 'feedback: durable private preference without a chat turn');
  $exports=coreui_account_export_build($pdo,$bgUid)['personal_tci_updates'];
  tci_test(count(array_filter($exports,static fn($r)=>(int)$r['message_id']===$msg && $r['feedback']==='dismissed' && $r['feedback_at']!==null))===1,'feedback: account export carries the actual choice');
  tci_test(str_contains(coreui_tci_bg_source($pdo,$run)['feedback'],'dismissed'),'feedback: next explicit recurring news job receives feedback in source snapshot');
  coreui_tci_result_feedback($pdo,$bgUid,$msg,'interested');
  tci_test(coreui_tci_result_actions_map($pdo,$bgUid,$bgTci['id'],$bgSession['id'],[$msg])[$msg]['feedback']==='interested','feedback: revised decision replaces the previous choice');
  coreui_tci_result_feedback($pdo,$bgUid,$msg,'');
  tci_test(coreui_tci_result_feedback_context($pdo,$bgUid,$bgTci['id'],$bgSession['id'])===[],'feedback: undo removes the learning signal');
  $row=coreui_tci_bg_state($pdo,$bgUid)['items'][0];
  tci_test($row['id']===$schedule && $row['repeat_minutes']===60 && is_string($row['next_run_at']), 'background: schedule visible to owner');
  $pdo->prepare("UPDATE stu_personal_tci_background_tasks SET next_run_at=DATE_SUB(NOW(),INTERVAL 1 MINUTE) WHERE id=?")->execute([$schedule]);
  $again=coreui_tci_bg_claim($pdo,$bgUid);
  tci_test(is_array($again) && (int)$again['id']===$schedule && json_decode($again['seen_sources_json'],true)===$seen
    && !coreui_tci_bg_no_update($pdo,$again,static fn()=>false,$hash,'no_new_sources'), 'background: due job remembers sources, revoked tool cannot settle');
  tci_test(coreui_tci_bg_no_update($pdo,$again,static fn()=>true,$hash,'no_new_sources')
    && $count("SELECT COUNT(*) FROM stu_personal_tci_background_tasks WHERE id=? AND status='queued' AND result_message_id=? AND next_run_at>NOW() AND error_code='no_new_sources'",[$schedule,$msg])===1
    && coreui_tci_bg_claim($pdo,$bgUid)===null, 'background: no new sources reschedule without a duplicate message');
  $pdo->prepare("UPDATE stu_personal_tci_background_tasks SET next_run_at=DATE_SUB(NOW(),INTERVAL 1 MINUTE) WHERE id=?")->execute([$schedule]);
  $again=coreui_tci_bg_claim($pdo,$bgUid);
  $withIrrelevant=coreui_tci_bg_new_sources([['url'=>'https://news.example/irrelevant']],$seen)['seen'];
  tci_test(coreui_tci_bg_no_update($pdo,$again,static fn()=>true,$hash,'no_relevant_sources',$withIrrelevant)
    && $count("SELECT COUNT(*) FROM stu_personal_tci_background_tasks WHERE id=? AND status='queued' AND result_message_id=? AND error_code='no_relevant_sources' AND seen_sources_json=?",[$schedule,$msg,json_encode($withIrrelevant,JSON_THROW_ON_ERROR)])===1,
    'background: irrelevant source is remembered without creating a chat result');
  $pdo->prepare("UPDATE stu_personal_tci_background_tasks SET next_run_at=DATE_SUB(NOW(),INTERVAL 1 MINUTE) WHERE id=?")->execute([$schedule]);
  $again=coreui_tci_bg_claim($pdo,$bgUid);
  tci_test(coreui_tci_bg_no_update($pdo,$again,static fn()=>true,$hash,'invalid_news_report')
    && $count("SELECT COUNT(*) FROM stu_personal_tci_background_tasks WHERE id=? AND status='queued' AND result_message_id=? AND next_run_at>NOW() AND error_code='invalid_news_report' AND seen_sources_json=?",[$schedule,$msg,json_encode($withIrrelevant,JSON_THROW_ON_ERROR)])===1
    && count(coreui_tci_workspace_state($pdo,$bgUid)['feed'])===1,
    'news: invalid summary reschedules without a new chat/feed entry or consuming source history');
  coreui_tci_bg_update($pdo,$bgUid,$schedule,'pause');
  tci_test(coreui_tci_bg_claim($pdo,$bgUid)===null,'background: paused recurrence never claims');
  coreui_tci_bg_update($pdo,$bgUid,$schedule,'cancel');
  coreui_tci_result_feedback($pdo,$bgUid,$msg,'dismissed');
  $pdo->prepare('UPDATE stu_chat_messages SET deleted_at=NOW() WHERE id=?')->execute([$msg]);
  tci_test(coreui_tci_result_feedback_context($pdo,$bgUid,$bgTci['id'],$bgSession['id'])===[],'feedback: deleted chat receipt is no longer learned');
  tci_refused(static fn()=>coreui_tci_result_feedback($pdo,$bgUid,$msg,'interested'),'activity_not_found',404,'feedback: deleted receipt cannot be changed');
  tci_test(coreui_tci_workspace_state($pdo,$bgUid)['feed']===[],'workspace: deleted message is hidden');

  $failed=coreui_tci_bg_create($pdo,$bgUid,'Previous failed news task');
  $run=coreui_tci_bg_claim($pdo,$bgUid);
  coreui_tci_bg_checkpoint($pdo,$run,'plan_json',['tool'=>'local','goal'=>'Old']);
  coreui_tci_bg_settle($pdo,$run,'failed','invalid_plan');
  tci_refused(static fn()=>coreui_tci_bg_update($pdo,$a,$failed,'retry_hourly'),'activity_not_found',404,'background: retry cannot cross accounts');
  coreui_tci_bg_update($pdo,$bgUid,$failed,'retry_hourly');
  tci_test($count("SELECT COUNT(*) FROM stu_personal_tci_background_tasks WHERE id=? AND status='queued' AND repeat_minutes=60 AND next_run_at IS NULL AND plan_json IS NULL AND evidence_json IS NULL AND error_code IS NULL AND attempts=0",[$failed])===1,
    'background: retry from scratch and opt in to recurrence');
  coreui_tci_bg_update($pdo,$bgUid,$failed,'cancel');
  $bgCopy=coreui_account_export_build($pdo,$bgUid);
  tci_test(count($bgCopy['personal_tci_background_tasks'])===4
    && count(array_filter($bgCopy['personal_tci_background_tasks'],static fn($r)=>(int)$r['repeat_minutes']===60))===2
    && !array_key_exists('seen_sources_json',$bgCopy['personal_tci_background_tasks'][0]),'background: account export includes intervals and next run, not internal source fingerprints');

  // 0.9.77: consent is separate, automatic feed needs no manually entered topic.
  tci_test(!coreui_tci_workspace_state($pdo,$bgUid)['auto_feed_enabled']
    && coreui_tci_workspace_state($pdo,$bgUid)['auto_feed_repeat_minutes']===60,'proactive feed: default off, hourly interval');
  foreach ([0,15,61,2400,'60'] as $badInterval) {
    tci_refused(static fn()=>coreui_tci_bg_feed_set($pdo,$bgUid,true,$badInterval),'invalid_input',422,'proactive feed: refuse unsupported or noninteger interval');
  }
  tci_refused(static fn()=>coreui_tci_bg_create($pdo,$bgUid,'Invalid manual repeat',180),'invalid_input',422,'background: manual intervals stay unchanged');
  tci_test(coreui_tci_bg_repeating(['origin'=>'feed','repeat_minutes'=>180])
    && coreui_tci_bg_repeating(['origin'=>'feed','repeat_minutes'=>360])
    && !coreui_tci_bg_repeating(['origin'=>'manual','repeat_minutes'=>180]),'proactive feed: extra intervals are feed-only');
  coreui_tci_bg_feed_set($pdo,$bgUid,true);
  coreui_tci_bg_feed_set($pdo,$bgUid,true);
  tci_test(coreui_tci_workspace_state($pdo,$bgUid)['auto_feed_enabled']
    && !coreui_tci_workspace_state($pdo,$bgUid)['initiative_enabled']
    && $count("SELECT COUNT(*) FROM stu_personal_tci_background_tasks WHERE user_id=? AND origin='feed'",[$bgUid])===1,
    'proactive feed: one durable task, independent initiative permission');
  $auto=coreui_tci_bg_claim($pdo,$bgUid);
  tci_test(is_array($auto) && $auto['origin']==='feed' && (int)$auto['repeat_minutes']===60,
    'proactive feed: due immediately without an entered topic');
  $putMemory=$pdo->prepare("INSERT INTO ember_memories (fact,scope,user_id,character_id,fact_hash) VALUES (?,?,?,?,?)");
  foreach ([['Own TCI topic','character',$bgUid,$bgTci['id']],['Other TCI private topic','character',$a,$nova['id']],
    ['Other chat account topic','user',$bgUid,null],['Global topic','global',null,null]] as $memory) {
    $putMemory->execute([...$memory,md5($tag.$memory[0])]);
  }
  $autoContext=coreui_tci_bg_source($pdo,$auto);
  tci_test(is_array($autoContext) && str_contains($autoContext['messages'],'New synthetic request')
    && str_contains($autoContext['memories'],'Own TCI topic') && !str_contains($autoContext['memories'],'Other TCI private topic')
    && !str_contains($autoContext['memories'],'Other chat account topic') && !str_contains($autoContext['memories'],'Global topic')
    && coreui_tci_bg_source($pdo,array_replace($auto,['user_id'=>$a]))===null,'proactive feed: exact private chat context');
  $autoHash=hash('sha256',json_encode($autoContext,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE));
  tci_refused(static fn()=>coreui_tci_bg_update($pdo,$bgUid,(int)$auto['id'],'pause'),'invalid_input',422,'proactive feed: only managed by feed consent');
  tci_refused(static fn()=>coreui_tci_bg_edit($pdo,$bgUid,(int)$auto['id'],'Replace automatic feed',60),'invalid_input',422,'background edit: automatic feed stays managed by its separate consent');
  tci_refused(static fn()=>coreui_tci_bg_delete($pdo,$bgUid,(int)$auto['id']),'invalid_input',422,'background delete: stop automatic feed before deleting its entry');
  coreui_tci_bg_feed_set($pdo,$bgUid,true,180);
  tci_test(coreui_tci_bg_current($pdo,$auto) && coreui_tci_workspace_state($pdo,$bgUid)['auto_feed_repeat_minutes']===180,
    'proactive feed: adjust an active interval without invalidating the lease');
  $autoMessage=coreui_tci_bg_complete($pdo,$auto,"Synthetic headline\nSynthetic evidence",static fn()=>true,$autoHash,$seen,'web',['https://news.example/a']);
  $autoState=coreui_tci_workspace_state($pdo,$bgUid);
  tci_test($autoMessage>0 && $autoState['feed'][0]['title']==='Synthetic headline'
    && $autoState['feed'][0]['message_id']===$autoMessage && $autoState['auto_feed_next']!==null
    && $count("SELECT COUNT(*) FROM stu_personal_tci_background_tasks WHERE id=? AND repeat_minutes=180 AND TIMESTAMPDIFF(MINUTE,NOW(),next_run_at) BETWEEN 179 AND 180",[$auto['id']])===1
    && coreui_tci_bg_claim($pdo,$bgUid)===null,'proactive feed: real private receipt and new interval after active run');
  coreui_tci_bg_feed_set($pdo,$bgUid,true,360);
  tci_test($count("SELECT COUNT(*) FROM stu_personal_tci_background_tasks WHERE id=? AND repeat_minutes=360 AND TIMESTAMPDIFF(MINUTE,NOW(),next_run_at) BETWEEN 359 AND 360 AND result_message_id=?",[$auto['id'],$autoMessage])===1,
    'proactive feed: queued interval change retains receipt and schedules from last completion');
  coreui_tci_bg_feed_set($pdo,$bgUid,true,1440);
  coreui_tci_bg_feed_set($pdo,$bgUid,true);
  tci_test(coreui_tci_workspace_state($pdo,$bgUid)['auto_feed_repeat_minutes']===1440
    && $count("SELECT COUNT(*) FROM stu_personal_tci_background_tasks WHERE user_id=? AND origin='feed'",[$bgUid])===1,
    'proactive feed: existing daily selection preserved and no duplicate task');
  coreui_tci_bg_feed_set($pdo,$bgUid,true,60);
  tci_test($count("SELECT COUNT(*) FROM stu_personal_tci_background_tasks WHERE id=? AND repeat_minutes=60 AND TIMESTAMPDIFF(MINUTE,NOW(),next_run_at) BETWEEN 59 AND 60",[$auto['id']])===1,
    'proactive feed: changing to hourly advances next run');
  tci_test((int)coreui_account_export_build($pdo,$bgUid)['personal_tci_background_prefs'][0]['auto_feed_enabled']===1,
    'proactive feed: export consent');
  $pdo->prepare("UPDATE stu_personal_tci_background_tasks SET next_run_at=DATE_SUB(NOW(),INTERVAL 1 MINUTE) WHERE id=?")->execute([$auto['id']]);
  $again=coreui_tci_bg_claim($pdo,$bgUid);
  tci_test(is_array($again) && (int)$again['id']===(int)$auto['id'],'proactive feed: repeat claims same task');
  coreui_tci_bg_feed_set($pdo,$bgUid,false);
  tci_test(!coreui_tci_bg_current($pdo,$again) && coreui_tci_bg_complete($pdo,$again,'Revoked',static fn()=>true,$autoHash)===0,
    'proactive feed: opt-out fences active publication');
  coreui_tci_bg_feed_set($pdo,$bgUid,true);
  $again=coreui_tci_bg_claim($pdo,$bgUid);
  tci_test(is_array($again) && (int)$again['id']===(int)$auto['id']
    && (int)$again['repeat_minutes']===60 && coreui_tci_bg_no_update($pdo,$again,static fn()=>true,$autoHash,'no_topic')
    && $count("SELECT COUNT(*) FROM stu_personal_tci_background_tasks WHERE id=? AND TIMESTAMPDIFF(MINUTE,NOW(),next_run_at) BETWEEN 59 AND 60",[$auto['id']])===1,
    'proactive feed: no suitable topic is silent and rescheduled hourly');
  $pdo->prepare("UPDATE stu_personal_tci_background_tasks SET next_run_at=DATE_SUB(NOW(),INTERVAL 1 MINUTE) WHERE id=?")->execute([$auto['id']]);
  $again=coreui_tci_bg_claim($pdo,$bgUid);
  coreui_tci_bg_feed_set($pdo,$bgUid,true,360);
  coreui_tci_bg_settle($pdo,$again,'failed','core_unavailable');
  tci_test(coreui_tci_workspace_state($pdo,$bgUid)['auto_feed_error']==='core_unavailable'
    && $count("SELECT COUNT(*) FROM stu_personal_tci_background_tasks WHERE id=? AND repeat_minutes=360 AND TIMESTAMPDIFF(MINUTE,NOW(),next_run_at) BETWEEN 359 AND 360",[$auto['id']])===1
    && coreui_tci_bg_claim($pdo,$bgUid)===null,'proactive feed: failed run waits for the selected interval');
  $pdo->prepare("UPDATE stu_personal_tci_background_tasks SET next_run_at=DATE_SUB(NOW(),INTERVAL 1 MINUTE) WHERE id=?")->execute([$auto['id']]);
  $lost=coreui_tci_bg_claim($pdo,$bgUid);
  tci_test(is_array($lost) && (int)$lost['repeat_minutes']===360,'proactive feed: reclaims selected cadence');
  $pdo->prepare("UPDATE stu_personal_tci_background_tasks SET attempts=3,lease_until=DATE_SUB(NOW(),INTERVAL 1 SECOND) WHERE id=?")->execute([$auto['id']]);
  tci_test(coreui_tci_bg_claim($pdo,$bgUid)===null && !coreui_tci_bg_current($pdo,$lost)
    && $count("SELECT COUNT(*) FROM stu_personal_tci_background_tasks WHERE id=? AND status='queued' AND error_code='worker_lost' AND attempts=0 AND TIMESTAMPDIFF(MINUTE,NOW(),next_run_at) BETWEEN 359 AND 360",[$auto['id']])===1,
    'proactive feed: exhausted lease retries reschedule at selected interval');
  coreui_tci_bg_feed_set($pdo,$bgUid,false);
  // Remove only the four synthetic discovery fixtures before existing memory assertions.
  $dropMemory=$pdo->prepare('DELETE FROM ember_memories WHERE fact_hash=? AND fact=?');
  foreach (['Own TCI topic','Other TCI private topic','Other chat account topic','Global topic'] as $fact) {
    $dropMemory->execute([md5($tag.$fact),$fact]);
  }

  coreui_tci_bg_set_enabled($pdo,$bgUid,true);
  $pdo->prepare("INSERT INTO stu_chat_messages (channel,session_id,user_id,character_id,character_name,message) VALUES ('console',?,?,?,?,?)")
    ->execute([$bgSession['id'],$bgUid,'operator_'.$bgUid,'Operator','I want to learn a new skill this year']);
  $req=(int)$pdo->lastInsertId();
  $pdo->prepare("INSERT INTO stu_chat_messages (channel,session_id,user_id,character_id,character_name,message,reply_to_id) VALUES ('console',?,?,?,?,?,?)")
    ->execute([$bgSession['id'],$bgUid,$bgTci['id'],$bgTci['name'],'Synthetic reply',$req]);
  coreui_tci_bg_offer($pdo,$bgUid);
  $proposal=coreui_tci_bg_claim($pdo,$bgUid);
  tci_test(is_array($proposal) && $proposal['origin']==='initiative','initiative: claim goal proposal');
  $proposalHash=hash('sha256',json_encode(coreui_tci_bg_source($pdo,$proposal),JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE));
  coreui_tci_bg_checkpoint($pdo,$proposal,'plan_json',['tool'=>'local','kind'=>'goal','goal'=>'Learn a new skill'],'Learn a new skill');
  $proposalMessage=coreui_tci_bg_complete($pdo,$proposal,'Choose a skill and draft a learning plan.',static fn()=>true,$proposalHash,[],'local',[],'goal');
  $proposalState=coreui_tci_workspace_state($pdo,$bgUid);
  tci_test($proposalMessage>0 && $proposalState['goal_suggestions'][0]['message_id']===$proposalMessage
    && $proposalState['goals']===[] && coreui_tci_workspace_state($pdo,$a)['goal_suggestions']===[],
    'initiative: private proposal, no goal silently created');
  coreui_tci_result_feedback($pdo,$bgUid,$proposalMessage,'resolved');
  tci_test(coreui_tci_workspace_state($pdo,$bgUid)['goal_suggestions'][0]['actions']['feedback']==='resolved'
    && coreui_tci_workspace_state($pdo,$bgUid)['goals']===[], 'feedback: marking a proposed step resolved changes its own state, not an unrelated goal');
  // 0.9.80: separate permission for a durable idle review, with thread state
  // and a real private receipt. No model invocation is needed for DB fixtures.
  $settings=['on'=>true,'public_web'=>true,'start'=>'00:00','end'=>'00:00','timezone'=>'Europe/Berlin','taboos'=>'Forbidden topic'];
  tci_test(!coreui_tci_workspace_state($pdo,$bgUid)['proactive']['on'] && !coreui_tci_workspace_state($pdo,$bgUid)['proactive']['public_web'],'companion: idle and free web permissions are off by default');
  $pdo->prepare("UPDATE stu_chat_messages SET message=CONCAT(message,?) WHERE id=? AND user_id=?")->execute([str_repeat(' Earlier context.',35).' Late correction marker.',$req,$bgUid]);
  coreui_tci_bg_proactive_set($pdo,$bgUid,$settings);
  coreui_tci_bg_offer_periodic($pdo,$bgUid);
  coreui_tci_bg_offer_periodic($pdo,$bgUid);
  $periodic=coreui_tci_bg_claim($pdo,$bgUid);
  tci_test(is_array($periodic) && coreui_tci_bg_periodic($periodic)
    && $count("SELECT COUNT(*) FROM stu_personal_tci_background_tasks WHERE user_id=? AND origin='initiative' AND source_message_id IS NULL",[$bgUid])===1,
    'companion: idle offer without a fresh reply, one lease');
  $ctx=coreui_tci_bg_source($pdo,$periodic);
  $ctxHash=hash('sha256',json_encode($ctx,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE));
  tci_test(str_contains($ctx['feedback'],'resolved') && str_contains(coreui_tci_initiative_fit($ctx,8192)['feedback'],'Learn a new skill'),'feedback: durable correction enters model-sized local decision context');
  $today=gmdate('Y-m-d');
  $fixture=['threads'=>[['source'=>$req,'title'=>'New skill','note'=>'The operator expressed interest in a new skill.','status'=>'open','due'=>'']],
    'message'=>['source'=>$req,'kind'=>'draft','title'=>'New skill','text'=>'Here is a concrete starter plan for learning a new skill, ready to revise.','expires'=>'']];
  $review=coreui_tci_proactive_review(json_encode($fixture),$ctx,$today);
  tci_test($review!==null && str_contains($ctx['dialogue'],'I want to learn a new skill') && str_contains($ctx['dialogue'],'Late correction marker') && !str_contains($ctx['dialogue'],'Other TCI private topic'),
    'companion: exact chat evidence and real prior dialogue');
  coreui_tci_result_feedback($pdo,$bgUid,$proposalMessage,'');
  tci_test(coreui_tci_bg_companion_finish($pdo,$periodic,$review,static fn()=>true,$ctxHash)===null,'feedback: mid-run feedback change fences stale publication');
  $ctx=coreui_tci_bg_source($pdo,$periodic);
  $ctxHash=hash('sha256',json_encode($ctx,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE));
  $review=coreui_tci_proactive_review(json_encode($fixture),$ctx,$today);
  $result=coreui_tci_bg_companion_finish($pdo,$periodic,$review,static fn()=>true,$ctxHash);
  $state=coreui_tci_workspace_state($pdo,$bgUid);
  tci_test($result>0 && $state['ideas'][0]['message_id']===$result && $state['ideas'][0]['proposal_type']==='draft'
    && coreui_tci_bg_companion_finish($pdo,$periodic,$review,static fn()=>true,$ctxHash)===null
    && count(json_decode(coreui_tci_proactive_settings($pdo,$bgUid,$bgTci['id'])['threads'],true))===1,
    'companion: atomic draft receipt, thread state, and replay fence');
  $pdo->prepare('UPDATE stu_personal_tci_background_prefs SET last_proactive_at=DATE_SUB(NOW(),INTERVAL 4 HOUR) WHERE user_id=?')->execute([$bgUid]);
  coreui_tci_bg_offer_periodic($pdo,$bgUid); $again=coreui_tci_bg_claim($pdo,$bgUid);
  $ctx=coreui_tci_bg_source($pdo,$again); $ctxHash=hash('sha256',json_encode($ctx,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE));
  $review=coreui_tci_proactive_review(json_encode($fixture),$ctx,$today);
  tci_test(coreui_tci_bg_companion_finish($pdo,$again,$review,static fn()=>true,$ctxHash)===0
    && count(coreui_tci_workspace_state($pdo,$bgUid)['ideas'])===count($state['ideas']),
    'companion: quiet repeat learns but publishes no duplicate');
  $pdo->prepare('UPDATE stu_personal_tci_background_prefs SET last_proactive_at=DATE_SUB(NOW(),INTERVAL 4 HOUR) WHERE user_id=?')->execute([$bgUid]);
  coreui_tci_bg_offer_periodic($pdo,$bgUid); $again=coreui_tci_bg_claim($pdo,$bgUid);
  $ctx=coreui_tci_bg_source($pdo,$again); $ctxHash=hash('sha256',json_encode($ctx,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE));
  $newFixture=$fixture; $newFixture['message']['title']='New skill follow-up'; $newFixture['message']['text']='A distinct second prepared result for the same day.';
  $review=coreui_tci_proactive_review(json_encode($newFixture),$ctx,$today);
  tci_test(coreui_tci_bg_companion_finish($pdo,$again,$review,static fn()=>true,$ctxHash)>0
    && coreui_tci_workspace_state($pdo,$bgUid)['proactive']['public_web'],
    'companion: distinct result on the same day and explicit public web opt-in');
  $pdo->prepare('UPDATE stu_personal_tci_background_prefs SET last_proactive_at=DATE_SUB(NOW(),INTERVAL 4 HOUR) WHERE user_id=?')->execute([$bgUid]);
  coreui_tci_bg_offer_periodic($pdo,$bgUid); $again=coreui_tci_bg_claim($pdo,$bgUid);
  coreui_tci_bg_proactive_set($pdo,$bgUid,array_replace($settings,['on'=>false]));
  tci_test(!coreui_tci_bg_current($pdo,$again) && !coreui_tci_workspace_state($pdo,$bgUid)['proactive']['on']
    && !coreui_tci_workspace_state($pdo,$bgUid)['proactive']['public_web'] && coreui_tci_workspace_state($pdo,$bgUid)['initiative_enabled'],
    'companion: revocation fences idle work without disabling event-driven initiative');
  $export=coreui_account_export_build($pdo,$bgUid);
  tci_test(str_contains($export['personal_tci_background_prefs'][0]['initiative_threads_json'],'New skill')
    && array_key_exists('initiative_evidence_json',$export['personal_tci_updates'][0]),
    'companion: account export includes derived thread state and receipt evidence');
  coreui_tci_bg_set_enabled($pdo,$bgUid,false);

  // 0.9.82: old tasks can be edited in place or removed without deleting
  // published chat content, changing another account, or reviving stale work.
  tci_refused(static fn()=>coreui_tci_bg_edit($pdo,$a,$bgId,'Other account',60),'activity_not_found',404,'background edit: owner only');
  tci_refused(static fn()=>coreui_tci_bg_delete($pdo,$a,$bgId),'activity_not_found',404,'background delete: owner only');
  tci_refused(static fn()=>coreui_tci_bg_edit($pdo,$bgUid,$bgId,' ',60),'invalid_input',422,'background edit: reject empty task');
  tci_refused(static fn()=>coreui_tci_bg_edit($pdo,$bgUid,$bgId,'Valid goal','60'),'invalid_input',422,'background edit: reject invalid interval type');
  tci_refused(static fn()=>coreui_tci_bg_edit($pdo,$bgUid,$bgId,'Valid goal',180),'invalid_input',422,'background edit: reject unsupported manual interval');
  tci_refused(static fn()=>coreui_tci_bg_edit($pdo,$bgUid,(int)$initJob['id'],'Replace initiative',60),'invalid_input',422,'background edit: an automatic initiative is not a manual task');
  coreui_tci_bg_edit($pdo,$bgUid,$bgId,'Revised completed task',60);
  tci_test($count("SELECT COUNT(*) FROM stu_personal_tci_background_tasks WHERE id=? AND goal='Revised completed task' AND status='queued' AND repeat_minutes=60 AND result_message_id=?",[$bgId,$bgResult])===1,
    'background edit: completed task restarts in place and retains the prior chat receipt');
  $edited=coreui_tci_bg_claim($pdo,$bgUid);
  tci_test(is_array($edited) && (int)$edited['id']===$bgId && $edited['goal']==='Revised completed task','background edit: worker receives the revised text');
  $editorHash=hash('sha256',json_encode(coreui_tci_bg_source($pdo,$edited),JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE));
  coreui_tci_bg_checkpoint($pdo,$edited,'plan_json',['tool'=>'local','goal'=>'Old plan']);
  coreui_tci_bg_checkpoint($pdo,$edited,'evidence_json',['tool'=>'local','rows'=>[]]);
  $pdo->prepare("UPDATE stu_personal_tci_background_tasks SET seen_sources_json=? WHERE id=?")->execute([json_encode([hash('sha256','old topic')]),$bgId]);
  coreui_tci_bg_edit($pdo,$bgUid,$bgId,'Changed while running',1440);
  tci_test(!coreui_tci_bg_current($pdo,$edited)
    && coreui_tci_bg_complete($pdo,$edited,'Stale result',static fn()=>true,$editorHash)===0
    && $count("SELECT COUNT(*) FROM stu_personal_tci_background_tasks WHERE id=? AND status='queued' AND repeat_minutes=1440 AND plan_json IS NULL AND evidence_json IS NULL AND seen_sources_json IS NULL AND lease_token IS NULL AND attempts=0 AND next_run_at IS NULL",[$bgId])===1,
    'background edit: invalidate lease, old plan and changed-topic fingerprints');
  $newRun=coreui_tci_bg_claim($pdo,$bgUid);
  tci_test(is_array($newRun) && $newRun['goal']==='Changed while running' && $newRun['claim_token']!==$edited['claim_token'],'background edit: fresh claim');
  coreui_tci_bg_delete($pdo,$bgUid,$bgId);
  tci_test(!coreui_tci_bg_current($pdo,$newRun)
    && $count("SELECT COUNT(*) FROM stu_personal_tci_background_tasks WHERE id=?",[$bgId])===0
    && $count("SELECT COUNT(*) FROM stu_chat_messages WHERE id=? AND user_id=? AND deleted_at IS NULL",[$bgResult,$bgUid])===1,
    'background delete: revoke running lease, remove the task, preserve its real chat message');
  tci_refused(static fn()=>coreui_tci_bg_delete($pdo,$bgUid,$bgId),'activity_not_found',404,'background delete: no stale task');
  coreui_tci_bg_edit($pdo,$bgUid,$schedule,'Reschedule cancelled task',60);
  coreui_tci_bg_update($pdo,$bgUid,$schedule,'pause');
  coreui_tci_bg_edit($pdo,$bgUid,$schedule,'Edit while paused',0);
  tci_test($count("SELECT COUNT(*) FROM stu_personal_tci_background_tasks WHERE id=? AND status='paused' AND repeat_minutes=0 AND goal='Edit while paused'",[$schedule])===1
    && coreui_tci_bg_claim($pdo,$bgUid)===null,'background edit: preserve pause, even when changing recurrence');
  coreui_tci_bg_delete($pdo,$bgUid,$schedule);
  $quotaBefore=$count("SELECT COUNT(*) FROM stu_personal_tci_background_tasks WHERE user_id=? AND origin='initiative' AND created_at>=DATE_SUB(NOW(),INTERVAL 1 DAY)",[$bgUid]);
  coreui_tci_bg_delete($pdo,$bgUid,(int)$initJob['id']);
  tci_test(!in_array((int)$initJob['id'],array_column(coreui_tci_bg_state($pdo,$bgUid)['items'],'id'),true)
    && $count("SELECT COUNT(*) FROM stu_personal_tci_background_tasks WHERE id=? AND status='skipped' AND goal='' AND plan_json IS NULL AND evidence_json IS NULL AND result_message_id IS NULL",[$initJob['id']])===1
    && $count("SELECT COUNT(*) FROM stu_personal_tci_background_tasks WHERE user_id=? AND origin='initiative' AND created_at>=DATE_SUB(NOW(),INTERVAL 1 DAY)",[$bgUid])===$quotaBefore,
    'background delete: recent initiative removed from list, redacted, quota not reset');
  $pdo->prepare("UPDATE stu_personal_tci_background_tasks SET created_at=DATE_SUB(NOW(),INTERVAL 25 HOUR) WHERE id=?")->execute([$initJob['id']]);
  coreui_tci_bg_claim($pdo,$bgUid);
  tci_test($count("SELECT COUNT(*) FROM stu_personal_tci_background_tasks WHERE id=?",[$initJob['id']])===0,'background delete: expired quota marker removed by worker');
  coreui_tci_bg_delete($pdo,$bgUid,(int)$auto['id']);
  tci_test($count("SELECT COUNT(*) FROM stu_personal_tci_background_tasks WHERE id=?",[$auto['id']])===0
    && in_array($autoMessage,array_column(coreui_tci_workspace_state($pdo,$bgUid)['feed'],'message_id'),true),
    'background delete: stopped feed entry removed without deleting published feed receipts');
  $limitTasks=[];
  for ($i=0;$i<COREUI_TCI_BG_LIMIT;$i++) $limitTasks[]=coreui_tci_bg_create($pdo,$bgUid,'Limit test '.$i);
  tci_refused(static fn()=>coreui_tci_bg_edit($pdo,$bgUid,$failed,'Restart beyond limit',0),'background_limit',409,'background edit: restarting old tasks respects the queue limit');
  foreach ($limitTasks as $id) coreui_tci_bg_delete($pdo,$bgUid,$id);

  // 0.9.65: the ready TCI and its pet.
  $d = $mkUser("tci-d-{$tag}@coreui.invalid");
  $readyTci = coreui_tci_ensure($pdo, $d);
  tci_test($readyTci !== null && $readyTci['name'] === 'TCI' && $readyTci['role'] === '' && $readyTci['instructions'] === ''
    && $readyTci['read_account_memories'] === false && $readyTci['pet'] === '', 'a ready TCI named TCI on MariaDB');
  tci_test(coreui_tci_ensure($pdo, $d)['id'] === $readyTci['id'] && $count('SELECT COUNT(*) FROM stu_personal_tcis WHERE user_id = ?', [$d]) === 1,
    'asking again keeps the same one');
  tci_test(coreui_tci_ensure($pdo, $a)['id'] === $nova['id'], 'an account with a TCI keeps its own');
  tci_test(coreui_tci_ensure($pdo, $guest) === null && $count('SELECT COUNT(*) FROM stu_personal_tcis WHERE user_id = ?', [$guest]) === 0, 'never for a guest');
  $e = $mkUser("tci-e-{$tag}@coreui.invalid");
  $pdo->prepare('INSERT INTO stu_characters (id, user_id, name, name_norm) VALUES (?, ?, ?, ?)')->execute(['ch_e' . $tag, $e, 'TCI', 'tci']);
  tci_test(coreui_tci_ensure($pdo, $e)['name'] === 'Meine TCI', 'a character named TCI: the next free name');
  coreui_tci_settings_save($pdo, false);
  $f = $mkUser("tci-f-{$tag}@coreui.invalid");
  tci_test(coreui_tci_ensure($pdo, $f) === null && $count('SELECT COUNT(*) FROM stu_personal_tcis WHERE user_id = ?', [$f]) === 0, 'none while the area is off');
  coreui_tci_settings_save($pdo, true);
  tci_refused(static fn() => coreui_tci_save($pdo, $d, ['name' => 'TCI', 'pet' => 'mara']), 'pet_not_allowed', 422, 'Mara\'s pet is refused on MariaDB');
  $petted = coreui_tci_save($pdo, $d, ['name' => 'Sira', 'pet' => 'komet']);
  tci_test($petted['id'] === $readyTci['id'] && $petted['name'] === 'Sira' && $petted['pet'] === 'komet'
    && coreui_tci_public($pdo, $petted)['pet']['id'] === 'komet', 'the ready TCI renamed with a pet');
  tci_test(coreui_tci_save($pdo, $d, ['name' => 'Sira', 'role' => 'Begleiterin'])['pet'] === 'komet', 'a save without a pet keeps it');
  $exportD = coreui_account_export_build($pdo, $d);
  tci_test(($exportD['personal_tci'][0]['pet'] ?? null) === 'komet', 'the export holds its pet');
  // 0.9.66: its personality (migration 077).
  tci_test((bool)$pdo->query("SELECT version FROM stu_schema_migrations WHERE version='077_personal_tci_personality'")->fetchColumn()
    && coreui_tci_personality_ready($pdo), 'migration 077 applied: the personality column');
  tci_test(array_key_exists('personality', $exportD['personal_tci'][0] ?? []) && $exportD['personal_tci'][0]['personality'] === null
    && $readyTci['personality'] === '', 'the ready TCI: the preselected personality (NULL)');
  $souled = coreui_tci_set_personality($pdo, $d, "Ruhig und geduldig.\nMit wenigen Emojis.");
  tci_test($souled['personality'] === "Ruhig und geduldig.\nMit wenigen Emojis." && coreui_tci_save($pdo, $d, ['name' => 'Sira'])['personality'] === $souled['personality'],
    'its own personality is stored and kept by a save');
  tci_test((coreui_account_export_build($pdo, $d)['personal_tci'][0]['personality'] ?? null) === "Ruhig und geduldig.\nMit wenigen Emojis.", 'the export holds its personality');
  tci_test(coreui_tci_set_personality($pdo, $d, COREUI_TCI_PERSONALITY_PRESETS['herzlich']['de'])['personality'] === ''
    && $count('SELECT COUNT(*) FROM stu_personal_tcis WHERE user_id = ? AND personality IS NULL', [$d]) === 1, 'back to the preselected one: NULL');
  tci_test(coreui_tci_public($pdo, coreui_tci_save($pdo, $d, ['name' => 'Sira', 'pet' => 'none']))['pet'] === null, 'no pet on MariaDB');

  // Its conversations are apart from Mara's chats; every request on them is bound to it.
  $mara = coreui_console_session_create($pdo, $a, 'Mit Mara');
  $talk = coreui_console_session_create($pdo, $a, 'Mit Nova', '', $nova['id']);
  $ids = static fn(array $rows): array => array_map(static fn(array $r): string => (string)$r['id'], $rows);
  tci_test($ids(coreui_console_session_list($pdo, $a)) === [$mara['id']], 'Mara\'s chat list holds no TCI conversation');
  tci_test($ids(coreui_console_session_list($pdo, $a, false, $nova['id'])) === [$talk['id']], 'the TCI\'s list holds only its conversations');
  tci_test(coreui_console_session_list($pdo, $b, false, $nova['id']) === [], 'another account lists none of them');
  try {
    coreui_console_session_create($pdo, $a, 'Projekt', 'cp_none', $nova['id']);
    tci_test(false, 'a TCI conversation in a project was accepted');
  } catch (InvalidArgumentException $e) {
    tci_test($e->getMessage() === 'invalid_session', 'a TCI conversation is never in a project');
  }
  coreui_console_session_require($pdo, $a, $talk['id']);
  tci_test(coreui_tci_current() !== null && coreui_tci_current()['id'] === $nova['id'], 'a request on its conversation speaks as the TCI');
  coreui_console_session_require($pdo, $a, $mara['id']);
  tci_test(coreui_tci_current() === null, 'a request on Mara\'s chat speaks as Mara');
  try {
    coreui_console_session_require($pdo, $b, $talk['id']);
    tci_test(false, 'another account reached the conversation');
  } catch (RuntimeException $e) {
    tci_test($e->getMessage() === 'session_not_found' && coreui_tci_current() === null, 'another account cannot reach it');
  }
  tci_test(coreui_tci_session_speaker_id($pdo, $a, $talk['id'], 'ember') === $nova['id'], 'its messages carry its id');

  // Its memories.
  $mAccount = $mkMemory('user', $a, null, "mara about a {$tag}");
  $mOwn = $mkMemory('character', $a, $nova['id'], "nova about a {$tag}");
  $mOther = $mkMemory('character', $b, 'tci_' . str_repeat('b', 24), "other tci about b {$tag}");
  $owned = $pdo->prepare('SELECT id FROM ember_memories WHERE ' . coreui_memory_tci_own_sql() . ' ORDER BY id');
  $owned->execute([$a]);
  tci_test(array_map('intval', $owned->fetchAll(PDO::FETCH_COLUMN)) === [$mOwn], 'the account\'s TCI memories on MariaDB');
  $origin = $pdo->prepare('SELECT id FROM ember_memories WHERE id IN (?, ?, ?) AND ' . coreui_memory_origin_own_sql() . ' ORDER BY id');
  $origin->execute([$mAccount, $mOwn, $mOther, $a, $a, $a]);
  tci_test(array_map('intval', $origin->fetchAll(PDO::FETCH_COLUMN)) === [$mAccount, $mOwn], 'the account\'s own memories include its TCI\'s, never another account\'s');

  // Pause, home screen and the owner's switch.
  coreui_tci_set_status($pdo, $a, 'paused');
  tci_test(coreui_tci_turn_refusal($pdo, coreui_tci_for_session($pdo, $a, $talk['id'])) === 'tci_paused', 'a paused TCI takes no new message');
  coreui_tci_set_status($pdo, $a, 'active');
  tci_test(coreui_tci_set_home($pdo, $a, true)['home_screen'] === true, 'its page as the home screen');
  coreui_tci_settings_save($pdo, false);
  tci_refused(static fn() => coreui_tci_require($pdo, $a), 'personal_tci_disabled', 403, 'switched off by the owner');
  tci_test(coreui_tci_require($pdo, $a, true)['id'] === $nova['id'], 'it can still be deleted');
  tci_test(coreui_tci_turn_refusal($pdo, coreui_tci_for_session($pdo, $a, $talk['id'])) === 'personal_tci_disabled', 'it does not answer while the area is off');
  tci_test(coreui_tci_admin_state($pdo)['enabled'] === false && coreui_tci_admin_state($pdo)['tci_count'] >= 1, 'Admin Core shows the switch and the count');
  coreui_tci_settings_save($pdo, true);

  // The picture slot.
  $uuid = bin2hex(random_bytes(16));
  $pdo->prepare("INSERT INTO stu_coreui_profile_media (uuid, user_id, slot, original_name, stored_name) VALUES (?, ?, 'tci', 'tci.png', ?)")
    ->execute([$uuid, $a, $uuid . '.png']);
  tci_test($count("SELECT COUNT(*) FROM stu_coreui_profile_media WHERE user_id = ? AND slot = 'tci'", [$a]) === 1, 'the picture has its own slot');
  tci_test(coreui_profile_media_record($pdo, $a, 'user') === null, 'the account\'s own picture is not the TCI\'s');

  // The export.
  $export = coreui_account_export_build($pdo, $a);
  $exportTci = $export['personal_tci'] ?? null;
  tci_test(is_array($exportTci) && count($exportTci) === 1 && (string)$exportTci[0]['id'] === $nova['id'], 'the export holds the TCI');
  $exportSessions = [];
  foreach ($export['conversation_sessions'] ?? [] as $row) {
    $exportSessions[(string)$row['id']] = array_key_exists('personal_tci_id', $row) ? $row['personal_tci_id'] : 'no column';
  }
  tci_test(($exportSessions[$talk['id']] ?? null) === $nova['id'] && array_key_exists($mara['id'], $exportSessions) && $exportSessions[$mara['id']] === null,
    'the export tells the TCI\'s conversations from Mara\'s chats');
  $exportJson = json_encode($export, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
  tci_test(str_contains((string)$exportJson, "nova about a {$tag}") && !str_contains((string)$exportJson, "other tci about b {$tag}"), 'the export holds its memories, never another account\'s');

  // Deleting a TCI without conversations works inside a transaction; with them, see below.
  $c = $mkUser("tci-c-{$tag}@coreui.invalid");
  $lyra = coreui_tci_save($pdo, $c, ['name' => 'Lyra']);
  $mkMemory('character', $c, $lyra['id'], "lyra about c {$tag}");
  coreui_tci_bind($lyra);
  $gone = coreui_tci_delete($pdo, $c, '  lyra ');
  tci_test($gone === ['conversations_deleted' => 0, 'memories_deleted' => 1, 'picture_deleted' => false]
    && coreui_tci_for_user($pdo, $c) === null && coreui_tci_current() === null, 'deleted with its memories, the name repeated in any case');
  tci_test($count('SELECT COUNT(*) FROM ember_memories WHERE id = ?', [$mOwn]) === 1, 'another TCI\'s memories stay');

  // The account deletion takes the TCI, its memories and its picture.
  coreui_account_delete_contents_tx($pdo, $b);
  tci_test($count('SELECT COUNT(*) FROM ember_memories WHERE id = ?', [$mOther]) === 0, 'the account deletion takes the TCI\'s memories');
  $pdo->prepare('DELETE FROM stu_users WHERE id = ?')->execute([$a]);
  tci_test($count('SELECT COUNT(*) FROM stu_personal_tcis WHERE user_id = ?', [$a]) === 0
    && $count("SELECT COUNT(*) FROM stu_coreui_profile_media WHERE user_id = ? AND slot = 'tci'", [$a]) === 0, 'the TCI and its picture go with the account');

  // 0.9.68: its activities, from the real runs of its one chat.
  tci_test(coreui_tci_activities_ready($pdo), 'activities: the run tables are there');
  $g = $mkUser("tci-g-{$tag}@coreui.invalid");
  $h = $mkUser("tci-h-{$tag}@coreui.invalid");
  $vega = coreui_tci_save($pdo, $g, ['name' => 'Vega']);
  $vChat = coreui_console_session_create($pdo, $g, 'Vega', '', $vega['id']);
  $vMara = coreui_console_session_create($pdo, $g, 'Mit Mara');
  if (coreui_tci_chat_ready($pdo)) $pdo->prepare('UPDATE stu_personal_tcis SET chat_session_id = ? WHERE id = ?')->execute([$vChat['id'], $vega['id']]);
  $vs = coreui_tci_activity_session($pdo, $g, coreui_tci_for_user($pdo, $g));
  tci_test($vs === $vChat['id'], 'activities: of its one chat');
  tci_test(coreui_tci_activities($pdo, $g, $vs) === ['items' => [], 'total' => 0], 'activities: none before it worked');
  $ask = static function (string $sid, string $text, int $ago = 0) use ($pdo, $g): int {
    $pdo->prepare("INSERT INTO stu_chat_messages (channel, session_id, user_id, character_id, character_name, message, created_at) "
      . "VALUES ('console', ?, ?, 'user', 'Test Person', ?, NOW() - INTERVAL ? SECOND)")->execute([$sid, $g, $text, $ago]);
    return (int)$pdo->lastInsertId();
  };
  $run = static function (string $sid, int $turn, string $status, int $ago = 0, ?string $error = null, string $key = 'base') use ($pdo, $g): string {
    $id = bin2hex(random_bytes(16));
    $done = in_array($status, ['completed', 'failed', 'cancelled', 'interrupted'], true);
    $pdo->prepare('INSERT INTO stu_console_agent_runs (run_id, user_id, session_id, turn_id, run_key, status, error_code, created_at, updated_at, finished_at) '
      . 'VALUES (?, ?, ?, ?, ?, ?, ?, NOW(3) - INTERVAL ? SECOND, NOW(3) - INTERVAL ? SECOND, ' . ($done ? 'NOW(3) - INTERVAL ? SECOND' : 'NULL') . ')')
      ->execute(array_merge([$id, $g, $sid, $turn, $key, $status, $error, $ago, $ago], $done ? [$ago] : []));
    return $id;
  };
  $step = static function (string $sid, int $turn, string $kind, string $state, string $title, int $ago = 0, string $key = 'base') use ($pdo, $g): void {
    $pdo->prepare('INSERT INTO stu_console_work_events (user_id, session_id, turn_id, run_key, kind, state, title, created_at) '
      . 'VALUES (?, ?, ?, ?, ?, ?, ?, NOW(3) - INTERVAL ? SECOND)')->execute([$g, $sid, $turn, $key, $kind, $state, $title, $ago]);
  };
  $action = static function (string $sid, string $runId, string $tool) use ($pdo, $g): void {
    $pdo->prepare("INSERT INTO stu_console_task_actions (run_id, user_id, session_id, step_no, tool_name, input_sha256, state) VALUES (?, ?, ?, 1, ?, ?, 'verified')")
      ->execute([$runId, $g, $sid, $tool, str_repeat('a', 64)]);
  };
  $ids = static fn(array $items): array => array_map(static fn(array $a): int => (int)$a['id'], $items);
  $byId = static function (array $items): array { $out = []; foreach ($items as $a) $out[(int)$a['id']] = $a; return $out; };

  // Small talk, a loaded skill and the lookups that run on their own are no activity.
  $tTalk = $ask($vs, 'Wie geht es dir heute?', 900);
  $run($vs, $tTalk, 'completed', 890);
  $step($vs, $tTalk, 'tool', 'success', 'Privates Wissen durchsucht', 895);
  $step($vs, $tTalk, 'tool', 'success', 'CoreAI-Handbuch nachgeschlagen', 894);
  $step($vs, $tTalk, 'run', 'success', 'Antwort gespeichert', 890);
  $tSkill = $ask($vs, 'Erklär mir kurz den Testskill.', 880);
  $run($vs, $tSkill, 'completed', 870);
  $step($vs, $tSkill, 'tool', 'info', 'Skill geladen: testskill', 875);
  // A tool step in the task journal, a recorded file step, a failure, a stop and a cancel.
  $tFile = $ask($vs, "Schreib mir eine Datei mit einer Liste\nmit drei Punkten.", 800);
  $rFile = $run($vs, $tFile, 'completed', 700);
  $action($vs, $rFile, 'pfile_edit');
  $step($vs, $tFile, 'run', 'running', 'Auftrag gestartet', 800);
  $step($vs, $tFile, 'artifact', 'success', 'Datei aus Arbeitsordner uebernommen', 760);
  $step($vs, $tFile, 'run', 'success', 'Antwort gespeichert', 700);
  $tWeb = $ask($vs, 'Suche im Netz nach dem Testthema.', 650);
  $run($vs, $tWeb, 'failed', 600, 'provider_error');
  $step($vs, $tWeb, 'tool', 'error', 'Websuche', 620);
  $tStop = $ask($vs, 'Baue die Testseite weiter.', 560);
  $rStop = $run($vs, $tStop, 'interrupted', 500, 'worker_lost');
  $action($vs, $rStop, 'pfile_edit');
  $tCancel = $ask($vs, 'Übersetze den Testtext.', 480);
  $run($vs, $tCancel, 'cancelled', 450);
  $step($vs, $tCancel, 'tool', 'running', 'Websuche', 470);
  // A question changed while it worked: only the run of the new question counts, with its own steps.
  $tChanged = $ask($vs, 'Fasse den Testbericht zusammen.', 440);
  $run($vs, $tChanged, 'cancelled', 430, 'turn_deleted', str_repeat('c', 32));
  $step($vs, $tChanged, 'tool', 'success', 'Schritt der alten Frage', 435, str_repeat('c', 32));
  $run($vs, $tChanged, 'completed', 400, null, str_repeat('d', 32));
  $step($vs, $tChanged, 'tool', 'success', 'Websuche', 410, str_repeat('d', 32));
  // Only a changed question's run: no activity.
  $tOnlyOld = $ask($vs, 'Eine Frage, die geändert wurde.', 390);
  $run($vs, $tOnlyOld, 'cancelled', 385, 'turn_deleted');
  $step($vs, $tOnlyOld, 'tool', 'success', 'Websuche', 386);
  // A deleted question is gone with its runs.
  $tDeleted = $ask($vs, 'Gelöschte Frage.', 380);
  $run($vs, $tDeleted, 'completed', 370);
  $step($vs, $tDeleted, 'tool', 'success', 'Websuche', 375);
  $pdo->prepare('UPDATE stu_chat_messages SET deleted_at = NOW() WHERE id = ?')->execute([$tDeleted]);
  // A run whose worker is gone (no sign of life for ten minutes): the chat's own settling ends it, the list says paused.
  $tLost = $ask($vs, 'Rechne die Testzahlen durch.', 620);
  $rLost = $run($vs, $tLost, 'running', 600);
  $step($vs, $tLost, 'tool', 'running', 'Python-Analyse', 610);
  // Working right now, and waiting in the serial Core queue.
  $tNow = $ask($vs, 'Male einen Leuchtturm.', 30);
  $run($vs, $tNow, 'running', 5);
  $step($vs, $tNow, 'tool', 'running', 'Bild wird vorbereitet', 10);
  $tQueue = $ask($vs, 'Und danach noch ein Testbild.', 20);
  $rQueue = $run($vs, $tQueue, 'queued', 20);
  $action($vs, $rQueue, 'image');
  // The browser waits for the person's sign-in (bound like a real hand-off), three days ago.
  $tLogin = $ask($vs, 'Melde dich auf der Testseite an und lies meine Termine.', 3 * 86400);
  $rLogin = $run($vs, $tLogin, 'running', 3 * 86400 - 5);
  $pdo->prepare('UPDATE stu_console_agent_runs SET updated_at = NOW(3) WHERE run_id = ?')->execute([$rLogin]);
  tci_test(coreui_task_journal_begin($pdo, $g, $vs, $rLogin, $tLogin, 'chat'), 'activities: the journal of the browser request begins');
  $pdo->prepare("INSERT INTO stu_ember_browse_jobs (status, goal, channel, recipient_uid, session_id, trigger_message_id) VALUES ('queued', 'Termine lesen', 'console', ?, ?, ?)")
    ->execute([$g, $vs, $tLogin]);
  $jLogin = (int)$pdo->lastInsertId();
  tci_test(coreui_task_jobs_bind($pdo, $g, $vs, $rLogin, 'browse', $jLogin) && coreui_agent_run_transition($pdo, $g, $vs, $rLogin, 'running', 'waiting_tool'),
    'activities: its browser task binds and the run waits for it');
  $pdo->prepare("UPDATE stu_ember_browse_jobs SET status = 'running', started_at = NOW() - INTERVAL 3 DAY, wait_kind = 'login', wait_until = NOW() + INTERVAL 10 MINUTE WHERE id = ?")
    ->execute([$jLogin]);
  $pdo->prepare('UPDATE stu_console_agent_runs SET created_at = NOW(3) - INTERVAL 3 DAY, updated_at = NOW(3) - INTERVAL 3 DAY WHERE run_id = ?')->execute([$rLogin]);
  $step($vs, $tLogin, 'tool', 'running', 'Browserauftrag eingereiht', 3 * 86400 - 10);
  // A browser task from before the hand-offs (only the run's own job), still queued, with the browser's own steps.
  $tShop = $ask($vs, 'Vergleiche zwei Testangebote im Browser.', 300);
  $rShop = $run($vs, $tShop, 'waiting_tool', 280);
  $pdo->prepare("INSERT INTO stu_ember_browse_jobs (status, goal, channel, recipient_uid, session_id, trigger_message_id) VALUES ('queued', 'Angebote', 'console', ?, ?, ?)")
    ->execute([$g, $vs, $tShop]);
  $jShop = (int)$pdo->lastInsertId();
  $pdo->prepare('UPDATE stu_console_agent_runs SET browse_job_id = ? WHERE run_id = ?')->execute([$jShop, $rShop]);
  $step($vs, $tShop, 'run', 'running', 'Auftrag gestartet', 300);
  $pdo->prepare("INSERT INTO stu_ember_browse_steps (job_id, channel, recipient_uid, text, created_at) VALUES (?, 'console', ?, ?, NOW() - INTERVAL 290 SECOND)")
    ->execute([$jShop, $g, 'Öffne https://example.org/angebote']);
  $pdo->prepare("INSERT INTO stu_ember_browse_steps (job_id, channel, recipient_uid, text, created_at) VALUES (?, 'console', ?, ?, NOW() - INTERVAL 285 SECOND)")
    ->execute([$jShop, $g, 'Seitentext, der nie in den Verlauf gehört']);
  $step($vs, $tShop, 'tool', 'running', 'Browserauftrag eingereiht', 280);
  // Two research plans: one waits for the person's start, the other starts by itself after its countdown.
  $research = static function (string $text, ?string $autostart, int $ago) use ($pdo, $g, $vs, $ask, $run, $step): int {
    $turn = $ask($vs, $text, $ago);
    $runId = $run($vs, $turn, 'running', $ago - 5);
    $pdo->prepare('UPDATE stu_console_agent_runs SET updated_at = NOW(3) WHERE run_id = ?')->execute([$runId]);
    tci_test(coreui_task_journal_begin($pdo, $g, $vs, $runId, $turn, 'chat'), 'activities: the journal of a research request begins');
    $pdo->prepare("INSERT INTO stu_deep_research_runs (user_id, session_id, status, query, title, plan_json, model, autostart_at) VALUES (?, ?, 'planned', ?, ?, '[\"Suchen\"]', 'local:fixture', "
      . ($autostart === null ? 'NULL' : 'NOW() + INTERVAL 1 MINUTE') . ')')->execute([$g, $vs, $text, $text]);
    $job = (int)$pdo->lastInsertId();
    tci_test(coreui_task_jobs_bind($pdo, $g, $vs, $runId, 'research', $job) && coreui_agent_run_transition($pdo, $g, $vs, $runId, 'running', 'waiting_tool'),
      'activities: the research binds and the run waits for it');
    $pdo->prepare('UPDATE stu_console_agent_runs SET updated_at = NOW(3) - INTERVAL ? SECOND WHERE run_id = ?')->execute([$ago - 5, $runId]);
    $step($vs, $turn, 'tool', 'success', 'Rechercheplan erstellt', $ago - 10);
    return $turn;
  };
  $tPlan = $research('Recherchiere drei Testwege.', null, 250);
  $tAuto = $research('Recherchiere zwei Testquellen.', 'soon', 240);
  // Mara's chat and another account stay out.
  $tMara = $ask($vMara['id'], 'Eine Aufgabe für Mara.', 200);
  $rMara = $run($vMara['id'], $tMara, 'completed', 190);
  $action($vMara['id'], $rMara, 'websearch');

  $list = coreui_tci_activities($pdo, $g, $vs);
  $items = $byId($list['items']);
  tci_test($list['total'] === 12 && count($list['items']) === 12, 'activities: each request it worked on, once: ' . json_encode($ids($list['items'])));
  tci_test(!isset($items[$tTalk]) && !isset($items[$tSkill]) && !isset($items[$tOnlyOld]) && !isset($items[$tDeleted]) && !isset($items[$tMara]),
    'activities: no small talk, no skill alone, no changed or deleted question, nothing of Mara\'s chat');
  $states = [];
  foreach ([$tFile, $tWeb, $tStop, $tCancel, $tChanged, $tLost, $tNow, $tQueue, $tLogin, $tShop, $tPlan, $tAuto] as $t) $states[$t] = [$items[$t]['state'] ?? null, $items[$t]['wait'] ?? null];
  tci_test($states === [$tFile => ['done', null], $tWeb => ['failed', null], $tStop => ['paused', null], $tCancel => ['cancelled', null],
    $tChanged => ['done', null], $tLost => ['paused', null], $tNow => ['running', null], $tQueue => ['waiting', null],
    $tLogin => ['attention', 'login'], $tShop => ['waiting', null], $tPlan => ['attention', 'research_plan'], $tAuto => ['waiting', null]],
    'activities: each status from the real rows: ' . json_encode($states));
  tci_test(coreui_agent_run_get($pdo, $g, $vs, $rLost)['status'] === 'interrupted' && coreui_agent_run_get($pdo, $g, $vs, $rLogin)['status'] === 'waiting_tool',
    'activities: the lost run was settled as the chat settles it, the waiting one stays');
  $file = $items[$tFile];
  tci_test($file['title'] === 'Schreib mir eine Datei mit einer Liste' && $file['last']['title'] === 'Antwort gespeichert' && $file['last']['state'] === 'success'
    && preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d\+00:00$/', (string)$file['updated_at']) === 1 && strtotime((string)$file['created_at']) < strtotime((string)$file['updated_at'])
    && !array_key_exists('updated_unix', $file) && !array_key_exists('history', $file),
    'activities: title, latest message and times as the page reads them: ' . json_encode($file));
  tci_test($items[$tStop]['last'] === null && $items[$tChanged]['last']['title'] === 'Websuche', 'activities: a step of a changed question never counts');
  $order = $ids($list['items']);
  $times = array_map(static fn(array $a): int => (int)strtotime((string)$a['updated_at']), $list['items']);
  $sorted = $times;
  rsort($sorted);
  // The lost run changed its state when it was settled, just now; the browser request from three days ago comes last.
  tci_test($times === $sorted && $order[0] === $tLost && $order[1] === $tNow && end($order) === $tLogin, 'activities: the last updated first: ' . json_encode($order));
  tci_test(coreui_tci_activities($pdo, $h, $vs) === ['items' => [], 'total' => 0] && coreui_tci_activity($pdo, $h, $vs, $tFile) === null,
    'activities: another account reads none of them');
  tci_test(coreui_tci_activity($pdo, $g, $vs, $tMara) === null && coreui_tci_activity($pdo, $g, $vMara['id'], $tFile) === null
    && coreui_tci_activity($pdo, $g, $vs, $tTalk) === null && coreui_tci_activity($pdo, $g, $vs, $tDeleted) === null,
    'activities: a request of Mara\'s chat, small talk or a deleted question is no activity');

  // One activity with its history: its steps in their order, the browser's own steps among them, never page text.
  $one = coreui_tci_activity($pdo, $g, $vs, $tFile);
  tci_test(array_map(static fn(array $h): string => $h['kind'] . '/' . $h['state'] . '/' . $h['title'], $one['history'])
    === ['run/running/Auftrag gestartet', 'artifact/success/Datei aus Arbeitsordner uebernommen', 'run/success/Antwort gespeichert']
    && $one['state'] === 'done' && $one['title'] === $file['title'], 'activity: its history in order: ' . json_encode($one['history']));
  $shop = coreui_tci_activity($pdo, $g, $vs, $tShop);
  tci_test(array_map(static fn(array $h): string => $h['title'], $shop['history']) === ['Auftrag gestartet', 'Website wird geöffnet', 'Browserauftrag eingereiht']
    && !str_contains((string)json_encode($shop, JSON_UNESCAPED_UNICODE), 'Seitentext') && !str_contains((string)json_encode($shop), 'example.org'),
    'activity: the browser\'s own steps in their place, without page text or addresses: ' . json_encode($shop['history'], JSON_UNESCAPED_UNICODE));
  $changed = coreui_tci_activity($pdo, $g, $vs, $tChanged);
  tci_test(array_map(static fn(array $h): string => $h['title'], $changed['history']) === ['Websuche'], 'activity: the changed question\'s steps are not in the history');
  tci_test(coreui_tci_activity($pdo, $g, $vs, $tLogin)['wait'] === 'login', 'activity: what it waits for');
  // The newest 150 steps.
  $many = $ask($vs, 'Ein langer Testauftrag.', 150);
  $rMany = $run($vs, $many, 'completed', 1);
  $action($vs, $rMany, 'python');
  $insert = $pdo->prepare("INSERT INTO stu_console_work_events (user_id, session_id, turn_id, run_key, kind, state, title, created_at) VALUES (?, ?, ?, 'base', 'tool', 'success', ?, NOW(3) - INTERVAL ? SECOND)");
  for ($i = 1; $i <= 160; $i++) $insert->execute([$g, $vs, $many, 'Schritt ' . $i, 170 - $i]);
  $long = coreui_tci_activity($pdo, $g, $vs, $many);
  tci_test(count($long['history']) === 150 && $long['history'][0]['title'] === 'Schritt 11' && $long['history'][149]['title'] === 'Schritt 160'
    && $long['last']['title'] === 'Schritt 160', 'activity: the newest 150 steps, the oldest first');
  // The browser's wait has run out: no longer the person's turn.
  $pdo->prepare('UPDATE stu_ember_browse_jobs SET wait_until = NOW() - INTERVAL 1 MINUTE WHERE id = ?')->execute([$jLogin]);
  tci_test($byId(coreui_tci_activities($pdo, $g, $vs)['items'])[$tLogin]['state'] === 'running', 'activities: an expired wait is no attention');
  $pdo->prepare('UPDATE stu_ember_browse_jobs SET wait_until = NOW() + INTERVAL 10 MINUTE WHERE id = ?')->execute([$jLogin]);

  // The 50 updated last, the open ones always with them (the browser request from three days ago).
  for ($i = 1; $i <= 50; $i++) {
    $t = $ask($vs, 'Kleiner Testauftrag ' . $i, 2 * 86400 - $i);
    $r = $run($vs, $t, 'completed', 2 * 86400 - $i);
    $action($vs, $r, 'websearch');
  }
  $full = coreui_tci_activities($pdo, $g, $vs);
  $fullIds = $ids($full['items']);
  $fullById = $byId($full['items']);
  $open = array_filter($full['items'], static fn(array $a): bool => in_array($a['state'], ['attention', 'running', 'waiting'], true));
  tci_test($full['total'] === 63 && count($full['items']) === 50 && isset($fullById[$tLogin]) && count($open) === 6
    && isset($fullById[$tNow], $fullById[$tQueue], $fullById[$tShop], $fullById[$tPlan], $fullById[$tAuto]),
    'activities: 50 of 63, every open one among them: ' . count($full['items']) . '/' . $full['total']);
  tci_test(end($fullIds) === $tLogin, 'activities: the list stays in the order of the last update');
  // More than 50 open ones: all of them come along, none is cut.
  for ($i = 1; $i <= 45; $i++) {
    $t = $ask($vs, 'Wartender Testauftrag ' . $i, 4 * 86400 - $i);
    $r = $run($vs, $t, 'waiting_tool', 4 * 86400 - $i);
    $action($vs, $r, 'browse');
  }
  $crowd = coreui_tci_activities($pdo, $g, $vs);
  tci_test($crowd['total'] === 108 && count($crowd['items']) === 51
    && count(array_filter($crowd['items'], static fn(array $a): bool => in_array($a['state'], ['attention', 'running', 'waiting'], true))) === 51,
    'activities: with 51 open ones, all 51 and no finished one: ' . count($crowd['items']) . '/' . $crowd['total']);

  // 0.9.69: its rights on the database: a change, what it stops at once, the history, the decisions, a partial result.
  tci_test(coreui_tci_rights_ready($pdo) && (bool)$pdo->query("SELECT version FROM stu_schema_migrations WHERE version='079_personal_tci_rights'")->fetchColumn(),
    'rights: migration 079 applied');
  $p = $mkUser("tci-p-{$tag}@coreui.invalid");
  $q = $mkUser("tci-q-{$tag}@coreui.invalid");
  $lumen = coreui_tci_save($pdo, $p, ['name' => 'Lumen']);
  $lChat = coreui_console_session_create($pdo, $p, 'Lumen', '', $lumen['id'])['id'];
  $lMara = coreui_console_session_create($pdo, $p, 'Mit Mara')['id'];
  $qTci = coreui_tci_save($pdo, $q, ['name' => 'Lumen']);
  $qChat = coreui_console_session_create($pdo, $q, 'Lumen', '', $qTci['id'])['id'];
  coreui_tci_rights_forget();
  tci_test(coreui_tci_rights($pdo, $p, $lumen['id']) === $defaults, 'rights: a new TCI keeps every default');
  $bJob = static function (int $uid, string $sid, string $status, ?string $scope, ?string $waitKind = null, int $seq = 0) use ($pdo): int {
    $pdo->prepare("INSERT INTO stu_ember_browse_jobs (status, goal, channel, recipient_uid, session_id, write_scope, wait_kind, wait_key, wait_until, wait_seq) "
      . "VALUES (?, 'Testformular ausfuellen', 'console', ?, ?, ?, ?, ?, " . ($waitKind !== null ? 'NOW() + INTERVAL 10 MINUTE' : 'NULL') . ', ?)')
      ->execute([$status, $uid, $sid, $scope, $waitKind, $waitKind !== null ? str_repeat('k', 43) : null, $seq]);
    return (int)$pdo->lastInsertId();
  };
  $bWrite = static function (int $jobId, int $uid, string $origin, string $status) use ($pdo): int {
    $pdo->prepare("INSERT INTO stu_ember_browse_writes (job_id, user_id, kind, origin, run_key, status, expires_at, decided_at) "
      . "VALUES (?, ?, 'site', ?, ?, ?, NOW() + INTERVAL 20 MINUTE, NOW())")->execute([$jobId, $uid, $origin, str_repeat('r', 32), $status]);
    return (int)$pdo->lastInsertId();
  };
  $jW = $bJob($p, $lChat, 'running', 'write', 'write_site', 3);
  $gW = $bWrite($jW, $p, 'https://shop.example', 'granted');
  $aW = $bWrite($jW, $p, 'https://form.example', 'asked');
  $pdo->prepare('UPDATE stu_ember_browse_jobs SET wait_info = ? WHERE id = ?')
    ->execute([json_encode(['id' => $aW, 'origin' => 'https://form.example', 'label' => 'Anmeldung zum Testkurs']), $jW]);
  coreui_browse_write_log($pdo, $jW, $p, $gW, 'https://shop.example', 'site_granted');
  $jM = $bJob($p, $lMara, 'running', 'write');
  $gM = $bWrite($jM, $p, 'https://mara.example', 'granted');
  coreui_browse_write_log($pdo, $jM, $p, $gM, 'https://mara.example', 'site_granted');
  $jQ = $bJob($q, $qChat, 'running', 'write');
  $bWrite($jQ, $q, 'https://other.example', 'granted');
  $grants = coreui_tci_approval_grants($pdo, $p, $lumen);
  tci_test(count($grants) === 1 && $grants[0]['host'] === 'shop.example' && $grants[0]['job_id'] === $jW && $grants[0]['session_id'] === $lChat
    && $grants[0]['seconds_left'] > 1100 && $grants[0]['seconds_left'] <= 1200, 'rights: the website it may act on now, only in its own chat');
  $dec = coreui_tci_activity_decision($pdo, $p, $lChat, 'attention', 'write_site', ['browse' => ['id' => $jW]]);
  tci_test(($dec['type'] ?? '') === 'browser' && $dec['job_id'] === $jW && $dec['may_allow'] === true && $dec['wait']['host'] === 'form.example'
    && $dec['wait']['seq'] === 3 && $dec['wait']['write_id'] === $aW, 'rights: the website question of its task, to decide on the activity');
  tci_test(coreui_tci_activity_decision($pdo, $p, $lChat, 'attention', 'write_commit', ['browse' => ['id' => $jW]]) === null
    && coreui_tci_activity_decision($pdo, $q, $lChat, 'attention', 'write_site', ['browse' => ['id' => $jW]]) === null,
    'rights: no decision for another question or another account');
  $off = coreui_tci_right_set($pdo, $p, 'browse_write', 'deny');
  tci_test($off['changed'] === true && $off['effects'] === ['writing_stopped' => 1, 'tasks_stopped' => 0, 'research_stopped' => 0, 'plans_waiting' => 0],
    'rights: acting on websites taken back: writing stops in its one running write task');
  $scope = static fn(int $id) => $pdo->query('SELECT write_scope FROM stu_ember_browse_jobs WHERE id = ' . $id)->fetchColumn();
  tci_test($scope($jW) === null && $scope($jM) === 'write' && $scope($jQ) === 'write', 'rights: only its own task loses the write scope, Mara\'s and another account\'s keep it');
  tci_test($count("SELECT COUNT(*) FROM stu_ember_browse_writes WHERE job_id = ? AND status = 'revoked' AND reason = 'tci_right'", [$jW]) === 2
    && $count("SELECT COUNT(*) FROM stu_ember_browse_writes WHERE job_id IN (?, ?) AND status = 'granted'", [$jM, $jQ]) === 2,
    'rights: its website permission and its open question end');
  tci_test($count("SELECT COUNT(*) FROM stu_ember_browse_write_log WHERE job_id = ? AND event = 'write_stopped' AND detail = 'tci_right'", [$jW]) === 1
    && $count("SELECT COUNT(*) FROM stu_ember_browse_inputs WHERE job_id = ? AND kind = 'write_stop'", [$jW]) === 1,
    'rights: the browser\'s log says why, and the waiting card closes at once');
  tci_test(coreui_tci_approval_grants($pdo, $p, $lumen) === []
    && coreui_tci_activity_decision($pdo, $p, $lChat, 'attention', 'write_site', ['browse' => ['id' => $jW]]) === null,
    'rights: no website left, nothing to allow');
  coreui_tci_bind(coreui_tci_for_session($pdo, $p, $lChat));
  tci_test(!coreui_tci_tool_allowed('browse_write', $pdo) && coreui_tci_tool_allowed('browse', $pdo), 'rights: its next request may read, not act');
  coreui_tci_bind(null);
  $hist = coreui_tci_approval_history($pdo, $p, $lumen);
  $hView = array_map(static fn(array $h): string => $h['source'] . ':' . $h['event'] . ':' . $h['subject'] . ':' . $h['detail'] . ':' . $h['host'], $hist);
  tci_test(in_array('right:deny:browse_write:ask:', $hView, true) && in_array('browser:write_stopped::tci_right:', $hView, true)
    && in_array('browser:site_granted:::shop.example', $hView, true) && !preg_grep('~mara\.example|other\.example~', $hView),
    'rights: the history holds the change and the browser\'s steps of its own chat only: ' . implode(' | ', $hView));
  tci_test(coreui_tci_right_set($pdo, $p, 'browse_write', 'deny')['changed'] === false
    && $count('SELECT COUNT(*) FROM stu_personal_tci_approvals WHERE user_id = ?', [$p]) === 1, 'rights: the same level again logs nothing');
  tci_test($count('SELECT COUNT(*) FROM stu_personal_tci_rights WHERE tci_id = ?', [$qTci['id']]) === 0, 'rights: another account\'s TCI is untouched');

  // 0.9.74: opting in and returning to ask fences already issued automatic draft grants.
  tci_test(coreui_tci_right_set($pdo,$p,'browse_write','allow')['changed']===true
    && coreui_tci_rights($pdo,$p,$lumen['id'])['browse_write']==='allow', 'rights: opt-in is persisted for its own TCI');
  $jAuto = $bJob($p,$lChat,'running','write');
  $gAuto = $bWrite($jAuto,$p,'https://draft.example','granted');
  $pdo->prepare("UPDATE stu_ember_browse_writes SET reason='tci_auto_draft' WHERE id=?")->execute([$gAuto]);
  coreui_browse_write_log($pdo,$jAuto,$p,$gAuto,'https://draft.example','site_auto_granted','tci_auto_draft');
  tci_test(array_filter(coreui_tci_approval_history($pdo,$p,$lumen),static fn(array $h):bool=>$h['event']==='site_auto_granted')!==[], 'rights: automatic draft grant appears in history');
  $askAgain=coreui_tci_right_set($pdo,$p,'browse_write','ask');
  tci_test($askAgain['effects']['writing_stopped']===1 && $scope($jAuto)===null
    && $scope($jM)==='write' && $scope($jQ)==='write', 'rights: downgrade fences its automatic grants and leaves other chats alone');
  $pdo->prepare("UPDATE stu_ember_browse_jobs SET status='done' WHERE id=?")->execute([$jAuto]);
  coreui_tci_right_set($pdo,$p,'browse_write','deny');

  // The browser taken back: its tasks end (a waiting one through its run, a queued one directly), Mara's stay.
  $pAsk = static function (string $text, int $ago) use ($pdo, $p, $lChat): int {
    $pdo->prepare("INSERT INTO stu_chat_messages (channel, session_id, user_id, character_id, character_name, message, created_at) "
      . "VALUES ('console', ?, ?, 'user', 'Test Person', ?, NOW() - INTERVAL ? SECOND)")->execute([$lChat, $p, $text, $ago]);
    return (int)$pdo->lastInsertId();
  };
  $jQueued = $bJob($p, $lChat, 'queued', null);
  $jRun = $bJob($p, $lChat, 'running', null);
  $rRun = bin2hex(random_bytes(16));
  $pdo->prepare("INSERT INTO stu_console_agent_runs (run_id, user_id, session_id, turn_id, run_key, status, browse_job_id, created_at, updated_at) "
    . "VALUES (?, ?, ?, ?, 'base', 'waiting_tool', ?, NOW(3), NOW(3))")->execute([$rRun, $p, $lChat, $pAsk('Lies die Testseite.', 120), $jRun]);
  $jMaraQueued = $bJob($p, $lMara, 'queued', null);
  $offB = coreui_tci_right_set($pdo, $p, 'browse', 'deny');
  tci_test($offB['effects']['tasks_stopped'] === 2, 'rights: the browser taken back ends its open tasks: ' . json_encode($offB['effects']));
  tci_test($pdo->query("SELECT CONCAT(status, '/', COALESCE(error, '')) FROM stu_ember_browse_jobs WHERE id = {$jQueued}")->fetchColumn() === 'error/async_cancelled'
    && $pdo->query("SELECT cancel_requested_at IS NOT NULL FROM stu_console_agent_runs WHERE run_id = " . $pdo->quote($rRun))->fetchColumn() == 1
    && $pdo->query("SELECT status FROM stu_ember_browse_jobs WHERE id = {$jMaraQueued}")->fetchColumn() === 'queued',
    'rights: a queued task ends at once, a running one through its run as the stop button does; Mara\'s task goes on');

  // Research: ask holds a countdown, deny ends open research, the web search taken back too; a start is refused.
  $plan = static function (string $sid, bool $countdown) use ($pdo, $p): int {
    $pdo->prepare("INSERT INTO stu_deep_research_runs (user_id, session_id, status, query, title, plan_json, model, autostart_at) "
      . "VALUES (?, ?, 'planned', 'Testfrage', 'Testthema', '[\"Suchen\"]', 'local:fixture', " . ($countdown ? 'NOW() + INTERVAL 1 MINUTE' : 'NULL') . ')')
      ->execute([$p, $sid]);
    return (int)$pdo->lastInsertId();
  };
  $dr = static fn(int $id): array => $pdo->query("SELECT status, autostart_at IS NOT NULL AS counting FROM stu_deep_research_runs WHERE id = {$id}")->fetch(PDO::FETCH_ASSOC);
  $p1 = $plan($lChat, true);
  $pM = $plan($lMara, true);
  tci_test(coreui_tci_right_set($pdo, $p, 'research', 'ask')['effects']['plans_waiting'] === 1 && (int)$dr($p1)['counting'] === 0
    && (int)$dr($pM)['counting'] === 1, 'rights: research set to ask: its plan stops counting down, Mara\'s does not');
  tci_test(coreui_tci_research_start_refusal($pdo, $p, coreui_dr_row($pdo, $p, $p1)) === '', 'rights: a plan that waits may still be started');
  coreui_tci_bind(coreui_tci_for_session($pdo, $p, $lChat));
  tci_test(coreui_tci_research_autostart(COREUI_DR_AUTOSTART_SECONDS, $pdo) === 0, 'rights: its next plan waits for Starten');
  coreui_tci_bind(null);
  $offR = coreui_tci_right_set($pdo, $p, 'research', 'deny');
  tci_test($offR['effects']['research_stopped'] === 1 && $dr($p1)['status'] === 'cancelled' && $dr($pM)['status'] === 'planned',
    'rights: research taken back ends its open research, Mara\'s stays');
  tci_test(coreui_tci_research_start_refusal($pdo, $p, coreui_dr_row($pdo, $p, $p1)) === 'tci_right_denied'
    && coreui_tci_research_start_refusal($pdo, $p, coreui_dr_row($pdo, $p, $pM)) === '', 'rights: a start in its chat is refused, Mara\'s research is not asked');
  coreui_tci_right_set($pdo, $p, 'research', 'auto');
  $p2 = $plan($lChat, true);
  tci_test(coreui_tci_right_set($pdo, $p, 'web', 'deny')['effects']['research_stopped'] === 1 && $dr($p2)['status'] === 'cancelled'
    && coreui_tci_research_start_refusal($pdo, $p, coreui_dr_row($pdo, $p, $p2)) === 'tci_right_denied',
    'rights: the web search taken back ends research too (it needs the web)');
  coreui_tci_research_decided($pdo, $p, coreui_dr_row($pdo, $p, $p2), 'stopped');
  coreui_tci_research_decided($pdo, $p, coreui_dr_row($pdo, $p, $pM), 'started');
  $last = coreui_tci_approval_history($pdo, $p, $lumen, 1)[0];
  tci_test([$last['source'], $last['event'], $last['subject'], $last['detail']] === ['research', 'stopped', (string)$p2, 'Testthema']
    && $count("SELECT COUNT(*) FROM stu_personal_tci_approvals WHERE user_id = ? AND kind = 'research'", [$p]) === 1,
    'rights: a research decision in its chat goes into its history, one in Mara\'s chat does not');
  $state = coreui_tci_approvals_state($pdo, $p, $lumen, []);
  tci_test(array_column($state['rights'], 'level', 'tool') === array_merge($defaults, ['web' => 'deny', 'browse' => 'deny', 'browse_write' => 'deny'])
    && $state['available'] === true && $state['grants'] === [], 'rights: the Freigaben area as stored');

  // A partial result is its own status on the activity (the run itself completed).
  $pTurn = $pAsk('Wie wird das Wetter an zwei Testorten?', 60);
  $pRun = bin2hex(random_bytes(16));
  $pdo->prepare("INSERT INTO stu_console_agent_runs (run_id, user_id, session_id, turn_id, run_key, status, created_at, updated_at, finished_at) "
    . "VALUES (?, ?, ?, ?, 'base', 'completed', NOW(3) - INTERVAL 50 SECOND, NOW(3) - INTERVAL 40 SECOND, NOW(3) - INTERVAL 40 SECOND)")->execute([$pRun, $p, $lChat, $pTurn]);
  $pdo->prepare("INSERT INTO stu_console_task_actions (run_id, user_id, session_id, step_no, tool_name, input_sha256, state) VALUES (?, ?, ?, 1, 'websearch', ?, 'verified')")
    ->execute([$pRun, $p, $lChat, str_repeat('b', 64)]);
  $pEvent = static function (string $kind, string $state, string $title, int $ago) use ($pdo, $p, $lChat, $pTurn): void {
    $pdo->prepare("INSERT INTO stu_console_work_events (user_id, session_id, turn_id, run_key, kind, state, title, created_at) "
      . "VALUES (?, ?, ?, 'base', ?, ?, ?, NOW(3) - INTERVAL ? SECOND)")->execute([$p, $lChat, $pTurn, $kind, $state, $title, $ago]);
  };
  $pEvent('tool', 'success', 'Websuche ausgefuehrt', 45);
  $pEvent('run', 'success', 'Antwort gespeichert', 40);
  $pItem = $byId(coreui_tci_activities($pdo, $p, $lChat)['items'])[$pTurn] ?? null;
  tci_test(($pItem['state'] ?? '') === 'done', 'partial: a complete answer is done');
  $pEvent('run', 'info', COREUI_TCI_PARTIAL_TITLE, 41);
  $pItem = $byId(coreui_tci_activities($pdo, $p, $lChat)['items'])[$pTurn] ?? null;
  tci_test(($pItem['state'] ?? '') === 'partial', 'partial: an answer that says what is missing is its own status, not done');
  $pOne = coreui_tci_activity($pdo, $p, $lChat, $pTurn);
  tci_test(($pOne['state'] ?? '') === 'partial' && in_array('Teilergebnis: Es fehlt noch etwas', array_column($pOne['history'] ?? [], 'title'), true),
    'partial: its history says so in the person\'s words');
  tci_test(($byId(coreui_tci_activities($pdo, $g, $vs)['items'])[$tTalk] ?? null) === null, 'partial: another chat\'s activities stay as they were');

  // Export and deletion: its rights and history are in the copy and go with the TCI.
  $exportP = coreui_account_export_build($pdo, $p);
  // Four stored rights (research set back to auto keeps its row) and ten decisions: nine changes of a right, one research stopped.
  // Three extra changes are the opt-in, its downgrade, and the return to deny.
  tci_test(count($exportP['personal_tci_rights']) === 4 && count($exportP['personal_tci_approvals']) === 10
    && !str_contains((string)json_encode($exportP['personal_tci_approvals']), 'other.example'), 'rights: in the account\'s copy, its own only: '
    . count($exportP['personal_tci_rights'] ?? []) . '/' . count($exportP['personal_tci_approvals'] ?? []));
  $r = $mkUser("tci-r-{$tag}@coreui.invalid");
  $rTci = coreui_tci_save($pdo, $r, ['name' => 'Sirius']);
  coreui_tci_right_set($pdo, $r, 'python', 'deny');
  tci_test($count('SELECT COUNT(*) FROM stu_personal_tci_rights WHERE tci_id = ?', [$rTci['id']]) === 1
    && $count('SELECT COUNT(*) FROM stu_personal_tci_approvals WHERE tci_id = ?', [$rTci['id']]) === 1, 'rights: stored for the TCI');
  coreui_tci_delete($pdo, $r, 'Sirius');
  tci_test($count('SELECT COUNT(*) FROM stu_personal_tci_rights WHERE tci_id = ?', [$rTci['id']]) === 0
    && $count('SELECT COUNT(*) FROM stu_personal_tci_approvals WHERE tci_id = ?', [$rTci['id']]) === 0, 'rights: gone with the TCI');
  coreui_tci_rights_forget();
} finally {
  if ($pdo->inTransaction()) $pdo->rollBack();
}
coreui_tci_bind(null);
tci_test($count('SELECT COUNT(*) FROM stu_users WHERE username LIKE ?', ["tci-%-{$tag}@coreui.invalid"]) === 0, 'every test row rolled back');
tci_test($pdo->query("SELECT value FROM stu_app_settings WHERE k = 'personal_tci'")->fetchColumn() === $settingBefore, 'the owner\'s switch is as before');

// --- 12. Deleting a TCI with conversations (commits; only in a throwaway test database). ---
$dbName = (string)$pdo->query('SELECT DATABASE()')->fetchColumn();
$deleteDone = 'skipped (not a _test database)';
if (preg_match('/_(test|selftest)$/', $dbName) === 1) {
  $owner = 0;
  // Also when a check stops the test (exit skips finally): the committed rows go.
  $cleanup = static function () use ($pdo, &$owner): void {
    if ($owner <= 0) return;
    if ($pdo->inTransaction()) $pdo->rollBack();
    $pdo->prepare('DELETE FROM ember_memories WHERE user_id = ?')->execute([$owner]);
    $pdo->prepare('DELETE FROM stu_console_sessions WHERE user_id = ?')->execute([$owner]);
    $pdo->prepare('DELETE FROM stu_users WHERE id = ?')->execute([$owner]);
    $owner = 0;
  };
  register_shutdown_function($cleanup);
  try {
    $owner = $mkUser("tci-del-{$tag}@coreui.invalid");
    $vega = coreui_tci_save($pdo, $owner, ['name' => 'Vega']);
    $keep = coreui_console_session_create($pdo, $owner, 'Mit Mara');
    $t1 = coreui_console_session_create($pdo, $owner, 'Mit Vega 1', '', $vega['id']);
    $t2 = coreui_console_session_create($pdo, $owner, 'Mit Vega 2', '', $vega['id']);
    $pdo->prepare('UPDATE stu_console_sessions SET archived_at = NOW() WHERE id = ?')->execute([$t2['id']]);
    $mkMemory('character', $owner, $vega['id'], "vega about owner {$tag}");
    $maraMemory = $mkMemory('user', $owner, null, "mara about owner {$tag}");
    $uuid = bin2hex(random_bytes(16));
    $pdo->prepare("INSERT INTO stu_coreui_profile_media (uuid, user_id, slot, original_name, stored_name) VALUES (?, ?, 'tci', 'tci.png', ?)")
      ->execute([$uuid, $owner, $uuid . '.png']);
    tci_refused(static fn() => coreui_tci_delete($pdo, $owner, 'Vega Stern'), 'confirm_name_mismatch', 422, 'a wrong name deletes nothing');
    tci_test($count('SELECT COUNT(*) FROM stu_console_sessions WHERE user_id = ?', [$owner]) === 3, 'nothing gone after a wrong name');
    $out = coreui_tci_delete($pdo, $owner, 'VEGA');
    tci_test($out === ['conversations_deleted' => 2, 'memories_deleted' => 1, 'picture_deleted' => true], 'deleted: two conversations, its memory, its picture row without a file');
    tci_test($count('SELECT COUNT(*) FROM stu_console_sessions WHERE user_id = ?', [$owner]) === 1
      && $count('SELECT COUNT(*) FROM stu_console_sessions WHERE id = ?', [$keep['id']]) === 1, 'Mara\'s chat stays');
    tci_test($count('SELECT COUNT(*) FROM ember_memories WHERE id = ?', [$maraMemory]) === 1
      && $count('SELECT COUNT(*) FROM ember_memories WHERE user_id = ? AND character_id = ?', [$owner, $vega['id']]) === 0, 'Mara\'s memory stays, the TCI\'s is gone');
    tci_test(coreui_tci_for_user($pdo, $owner) === null && $count("SELECT COUNT(*) FROM stu_coreui_profile_media WHERE user_id = ?", [$owner]) === 0,
      'the TCI and its picture are gone');
    $fresh = coreui_tci_ensure($pdo, $owner);
    tci_test($fresh !== null && $fresh['id'] !== $vega['id'] && $fresh['name'] === 'TCI' && $fresh['pet'] === ''
      && $count('SELECT COUNT(*) FROM stu_console_sessions WHERE user_id = ? AND personal_tci_id IS NOT NULL', [$owner]) === 0,
      'after the deletion: a new, empty TCI named TCI with a new id and no conversation');
    tci_test(coreui_tci_save($pdo, $owner, ['name' => 'Vega'])['id'] === $fresh['id'], 'and it is the one that is changed');
    $deleteDone = 'done';
  } finally {
    $cleanup();
  }
  tci_test($count('SELECT COUNT(*) FROM stu_users WHERE username = ?', ["tci-del-{$tag}@coreui.invalid"]) === 0, 'the committed test rows are removed');
}

// --- 13. 0.9.67: the TCI's one chat and the once-only removal of the earlier test conversations (commits). ---
$chatDone = 'skipped (not a _test database)';
if (preg_match('/_(test|selftest)$/', $dbName) === 1) {
  tci_test((bool)$pdo->query("SELECT version FROM stu_schema_migrations WHERE version='078_personal_tci_chat'")->fetchColumn()
    && coreui_tci_chat_ready($pdo) && coreui_tci_speaker_column_ready($pdo), 'migration 078 applied: the chat and the speaker columns');
  $chatOwner = 0;
  $chatCleanup = static function () use ($pdo, &$chatOwner): void {
    if ($chatOwner <= 0) return;
    if ($pdo->inTransaction()) $pdo->rollBack();
    $pdo->prepare('DELETE FROM stu_console_agent_runs WHERE user_id = ?')->execute([$chatOwner]);
    $pdo->prepare('DELETE FROM ember_memories WHERE user_id = ?')->execute([$chatOwner]);
    $pdo->prepare('DELETE FROM stu_chat_messages WHERE user_id = ?')->execute([$chatOwner]);
    $pdo->prepare('DELETE FROM stu_console_sessions WHERE user_id = ?')->execute([$chatOwner]);
    $pdo->prepare('DELETE FROM stu_users WHERE id = ?')->execute([$chatOwner]);
    $chatOwner = 0;
  };
  register_shutdown_function($chatCleanup);
  $tciRow = static function () use ($pdo, &$chatOwner): array {
    return coreui_tci_for_user($pdo, $chatOwner) ?? [];
  };
  $tciChats = static function (string $tciId) use ($pdo, &$chatOwner): int {
    $st = $pdo->prepare('SELECT COUNT(*) FROM stu_console_sessions WHERE user_id = ? AND personal_tci_id = ?');
    $st->execute([$chatOwner, $tciId]);
    return (int)$st->fetchColumn();
  };
  try {
    $chatOwner = $mkUser("tci-chat-{$tag}@coreui.invalid");
    $lyra = coreui_tci_save($pdo, $chatOwner, ['name' => 'Lyra']);
    // A TCI from before 0.9.67 with four test conversations: one open, one archived, one locked, one with a memory.
    $pdo->prepare('UPDATE stu_personal_tcis SET chat_session_id = NULL WHERE id = ?')->execute([$lyra['id']]);
    $maraChat = coreui_console_session_create($pdo, $chatOwner, 'Mit Mara');
    $old = [];
    foreach (['Test 1', 'Test 2', 'Test 3', 'Test 4'] as $title) $old[] = coreui_console_session_create($pdo, $chatOwner, $title, '', $lyra['id'])['id'];
    $pdo->prepare('UPDATE stu_console_sessions SET archived_at = NOW() WHERE id = ?')->execute([$old[1]]);
    if (coreui_console_chat_lock_ready($pdo)) $pdo->prepare('UPDATE stu_console_sessions SET locked_at = NOW() WHERE id = ?')->execute([$old[2]]);
    $noted = $mkMemory('character', $chatOwner, $lyra['id'], "lyra noted in a test {$tag}");
    $manual = $mkMemory('character', $chatOwner, $lyra['id'], "lyra entered by hand {$tag}");
    $maraNoted = $mkMemory('user', $chatOwner, null, "mara noted {$tag}");
    $pdo->prepare("UPDATE ember_memories SET source_kind = 'chat', source_session_id = ? WHERE id = ?")->execute([$old[3], $noted]);
    $pdo->prepare("UPDATE ember_memories SET source_kind = 'manual' WHERE id = ?")->execute([$manual]);
    $pdo->prepare("UPDATE ember_memories SET source_kind = 'chat', source_session_id = ? WHERE id = ?")->execute([$maraChat['id'], $maraNoted]);
    $pdo->prepare("INSERT INTO stu_chat_messages (user_id, character_id, character_name, message, channel, session_id) VALUES (?, ?, 'Test Person', 'hallo', 'console', ?)")
      ->execute([$chatOwner, 'ch_test', $old[0]]);
    $turn = (int)$pdo->lastInsertId();
    tci_test($tciRow()['chat_session_id'] === null && $tciChats($lyra['id']) === 4, 'before: four test conversations, no chat stored');

    // While it works in one of them, nothing goes; the page asks again later.
    $runId = bin2hex(random_bytes(16));
    $pdo->prepare("INSERT INTO stu_console_agent_runs (run_id, user_id, session_id, turn_id, run_key, status) VALUES (?, ?, ?, ?, 'base', 'running')")
      ->execute([$runId, $chatOwner, $old[0], $turn]);
    tci_test(coreui_tci_chat_prepare($pdo, $chatOwner, $tciRow()) === ['id' => '', 'pending' => 'tci_working', 'removed' => 0]
      && $tciChats($lyra['id']) === 4 && $tciRow()['chat_session_id'] === null, 'a working run: nothing removed, nothing marked');
    $pdo->prepare("UPDATE stu_console_agent_runs SET status = 'completed', finished_at = NOW(3) WHERE run_id = ?")->execute([$runId]);

    // The once-only removal. A request that read the TCI before the removal was claimed removes nothing afterwards.
    $stale = $tciRow();
    $first = coreui_tci_chat_prepare($pdo, $chatOwner, $stale);
    tci_test($first === ['id' => '', 'pending' => '', 'removed' => 4], 'the once-only removal: all four, archived and locked ones too');
    tci_test($tciChats($lyra['id']) === 0 && $tciRow()['chat_session_id'] === '', 'no conversation of the TCI left, the removal marked done');
    tci_test($count('SELECT COUNT(*) FROM stu_console_sessions WHERE id = ?', [$maraChat['id']]) === 1, 'Mara\'s chat stays');
    tci_test($count('SELECT COUNT(*) FROM ember_memories WHERE id = ?', [$noted]) === 0
      && $count('SELECT COUNT(*) FROM ember_memories WHERE id = ?', [$manual]) === 1
      && $count('SELECT COUNT(*) FROM ember_memories WHERE id = ?', [$maraNoted]) === 1,
      'the memory noted in a test conversation goes; one entered by hand and Mara\'s stay');
    tci_test($tciRow()['id'] === $lyra['id'] && $tciRow()['name'] === 'Lyra', 'the TCI itself stays');
    tci_test(coreui_tci_chat_prepare($pdo, $chatOwner, $stale) === ['id' => '', 'pending' => '', 'removed' => 0], 'a second request removes nothing');
    tci_test(coreui_tci_chat_prepare($pdo, $chatOwner, $tciRow()) === ['id' => '', 'pending' => '', 'removed' => 0], 'opening again removes nothing');

    // The first message makes the one chat; every later one gets the same chat.
    $chat = coreui_tci_chat_open($pdo, $chatOwner, $tciRow());
    tci_test(preg_match('/^[A-Za-z0-9_-]{8,40}$/', $chat['id']) === 1 && $chat['title'] === 'Lyra' && $chat['archived'] === false
      && $tciRow()['chat_session_id'] === $chat['id'], 'the first message makes the TCI\'s one chat, named after it');
    $removedBefore = $stale;
    tci_test(coreui_tci_chat_prepare($pdo, $chatOwner, $removedBefore)['removed'] === 0 && $tciChats($lyra['id']) === 1,
      'a request with the TCI read before the removal never removes the new chat');
    tci_test(coreui_tci_chat_open($pdo, $chatOwner, $tciRow())['id'] === $chat['id'] && $tciChats($lyra['id']) === 1, 'a second open: the same chat');
    tci_test(coreui_tci_chat_prepare($pdo, $chatOwner, $tciRow()) === ['id' => $chat['id'], 'pending' => '', 'removed' => 0], 'its page finds it');

    // Two tabs at the same moment: the one stored first wins, the other's new chat goes again.
    $late = ['chat_session_id' => ''] + $tciRow();
    tci_test(coreui_tci_chat_open($pdo, $chatOwner, $late)['id'] === $chat['id'] && $tciChats($lyra['id']) === 1,
      'two tabs: one chat, the later one gets the first');

    // Archived by an older page: it comes back when its page opens.
    $pdo->prepare('UPDATE stu_console_sessions SET archived_at = NOW() WHERE id = ?')->execute([$chat['id']]);
    tci_test(coreui_tci_chat_prepare($pdo, $chatOwner, $tciRow())['id'] === $chat['id']
      && $count('SELECT COUNT(*) FROM stu_console_sessions WHERE id = ? AND archived_at IS NULL', [$chat['id']]) === 1, 'an archived chat comes back');
    tci_test(coreui_tci_for_session($pdo, $chatOwner, $chat['id']) !== null, 'the chat actions recognise it as the TCI\'s chat (and refuse them)');

    // Its chat gone (a cleanup removed it): the next message makes a new one.
    $pdo->prepare('DELETE FROM stu_console_sessions WHERE id = ?')->execute([$chat['id']]);
    tci_test(coreui_tci_chat_prepare($pdo, $chatOwner, $tciRow()) === ['id' => '', 'pending' => '', 'removed' => 0]
      && $tciRow()['chat_session_id'] === '', 'a gone chat: the mark is cleared, nothing else removed');
    $again = coreui_tci_chat_open($pdo, $chatOwner, $tciRow());
    tci_test($again['id'] !== $chat['id'] && $tciRow()['chat_session_id'] === $again['id'], 'and the next message makes a new one');

    // Paused or switched off: no chat is made.
    coreui_tci_set_status($pdo, $chatOwner, 'paused');
    tci_test(coreui_tci_turn_refusal($pdo, $tciRow()) === 'tci_paused', 'paused: the endpoint refuses before the chat is opened');
    coreui_tci_set_status($pdo, $chatOwner, 'active');
    $chatDone = 'done';
  } finally {
    $chatCleanup();
  }
  tci_test($count('SELECT COUNT(*) FROM stu_users WHERE username = ?', ["tci-chat-{$tag}@coreui.invalid"]) === 0, 'the committed chat test rows are removed');
}

echo "CoreAI personal TCI: owner switch, input rules, no guest, one per account, conversations apart from Mara's chats and bound to the TCI, "
  . "another account out of reach, memories, pause and switch, picture slot, export, deletion and account deletion, the ready TCI, its pet, its personality, its activities and its rights OK "
  . "(database, rolled back; deletion with conversations: {$deleteDone}; the one chat and the once-only removal: {$chatDone})\n";
