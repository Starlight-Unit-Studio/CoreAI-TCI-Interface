<?php
declare(strict_types=1);
// CoreAI 0.8.40: Mara's reaction to a rating comes from the Core the account chats with.
//   php scripts/feedback-core-selftest.php
// With an external Core chosen (gpt-6-luna), a thumbs up was answered by the local default Core: the
// rating endpoint (api/console_actions.php, action feedback_reply) never applied the account's Core
// settings, so ember_model() named the default Core and no external Core was active. The same held for
// "Chat komprimieren" (action compact). Both now apply the account's settings first, and the reaction
// gets the same persona text as the chat (an external Core has no Modelfile SYSTEM).
// End to end against a stand-in server on 127.0.0.1 (local Ollama and an OpenAI-compatible API), with the
// account's choice in an in-memory SQLite and the real coreui_ai_runtime_apply(). No real Core, no network.
if (PHP_SAPI !== 'cli') exit(1);
$root = dirname(__DIR__);
$GLOBALS['fc_log'] = [];
function stu__log_error(array $entry): void { $GLOBALS['fc_log'][] = $entry; }
function fc_test(bool $ok, string $why): void {
  if (!$ok) { fwrite(STDERR, "Feedback Core FAIL: {$why}\n"); exit(1); }
}
const FC_KEY = 'sk-test-feedback-0123456789abcdef';

// --- The stand-in server ---------------------------------------------------------------------------
$tmp = sys_get_temp_dir() . '/coreai-feedback-core-' . bin2hex(random_bytes(4));
mkdir($tmp, 0700, true);
file_put_contents($tmp . '/stub.php', <<<'STUB'
<?php
$uri = (string)parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$body = json_decode((string)file_get_contents('php://input'), true) ?: [];
$headers = function_exists('getallheaders') ? array_change_key_case(getallheaders(), CASE_LOWER) : [];
header('Content-Type: application/json');
if ($uri === '/api/ps') { echo json_encode(['models'=>[]]); exit; }
if ($uri === '/api/generate') { echo json_encode(['done'=>true]); exit; }
file_put_contents(getenv('STUB_LOG'), json_encode(['uri'=>$uri, 'method'=>$_SERVER['REQUEST_METHOD'],
  'auth'=>$headers['authorization'] ?? '', 'body'=>$body]) . "\n", FILE_APPEND);
if ($uri === '/api/version') { echo '{"version":"0.40.21"}'; exit; }
if ($uri === '/api/chat' && str_contains(json_encode($body['messages'] ?? []), 'MODE:fail')) {
  http_response_code(500);
  echo '{"error":"model runner has unexpectedly stopped"}';
  exit;
}
if ($uri === '/api/chat') {
  echo json_encode(['message'=>['role'=>'assistant', 'content'=>'Danke fuer den Daumen hoch (lokal).'], 'done'=>true,
    'done_reason'=>'stop', 'eval_count'=>5, 'prompt_eval_count'=>40]);
  exit;
}
if ($uri === '/v1/chat/completions' && ($headers['authorization'] ?? '') === 'Bearer ' . getenv('STUB_KEY')) {
  echo json_encode(['id'=>'c1', 'object'=>'chat.completion', 'choices'=>[['index'=>0, 'message'=>['role'=>'assistant',
    'content'=>'Danke fuer den Daumen hoch (extern).'], 'finish_reason'=>'stop']], 'usage'=>['prompt_tokens'=>40, 'completion_tokens'=>6]]);
  exit;
}
http_response_code(404);
echo '{"error":{"message":"not found"}}';
STUB);
$port = 0;
for ($i = 0; $i < 20 && $port === 0; $i++) {
  $try = random_int(21000, 39000);
  $probe = @fsockopen('127.0.0.1', $try, $errno, $errstr, 0.2);
  if ($probe === false) $port = $try; else fclose($probe);
}
fc_test($port > 0, 'a free port for the stand-in server');
$server = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, $tmp . '/stub.php'], [0=>['file', '/dev/null', 'r'],
  1=>['file', $tmp . '/server.out', 'w'], 2=>['file', $tmp . '/server.out', 'a']], $pipes, $tmp,
  ['STUB_LOG'=>$tmp . '/requests.log', 'STUB_KEY'=>FC_KEY, 'PATH'=>(string)getenv('PATH')]);
register_shutdown_function(static function () use ($server, $tmp): void {
  if (is_resource($server)) { proc_terminate($server); proc_close($server); }
  exec('rm -rf ' . escapeshellarg($tmp));
});
$up = false;
for ($i = 0; $i < 50 && !$up; $i++) {
  $probe = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.2);
  if ($probe !== false) { fclose($probe); $up = true; } else usleep(100000);
}
fc_test($up, 'the stand-in server starts');
$requests = static function () use ($tmp): array {
  $lines = is_file($tmp . '/requests.log') ? file($tmp . '/requests.log', FILE_IGNORE_NEW_LINES) : [];
  @unlink($tmp . '/requests.log');
  return array_map(static fn(string $l): array => (array)json_decode($l, true), $lines ?: []);
};

// Capacity/persona probes are read-only metadata, not extra generations. Keep
// every captured request auditable; unexpected routes and local-key leaks fail.
$generations = static function(array $rows): array {
  foreach ($rows as $r) {
    fc_test(in_array($r['uri'] ?? '', ['/api/show','/api/ps','/api/version','/api/chat','/v1/chat/completions'],true), 'unexpected stand-in request');
    if (($r['uri'] ?? '') === '/api/version') {
      fc_test(($r['method'] ?? '') === 'GET' && $r['body'] === [], 'runtime version is a read-only metadata request');
    }
    if (str_starts_with((string)($r['uri']??''),'/api/'))
      fc_test(($r['auth']??'')==='', 'external key cannot reach a local metadata or generation request');
  }
  return array_values(array_filter($rows,static fn(array $r):bool=>in_array($r['uri']??'', ['/api/chat','/v1/chat/completions'],true)));
};

// The library: local Ollama is the stand-in (constants first, a real config.local.php only adds notices).
putenv('COREUI_OLLAMA_URL=http://127.0.0.1:' . $port . '/api/chat');
define('STU_EMBER_OLLAMA_URL', 'http://127.0.0.1:' . $port . '/api/chat');
define('STU_EXTERNAL_API_KEY', FC_KEY);
define('STU_EMBER_SINGLE_RESIDENT', true);
define('STU_EMBER_CORE_IN_USE_DIR', $tmp . '/cores-in-use');
define('STU_CHAT_LIB', 1);
set_error_handler(static fn(int $no, string $msg): bool => $no === E_WARNING && str_contains($msg, 'already defined'));
require $root . '/api/chat.php';
restore_error_handler();
require_once $root . '/api/console_feedback.php';
fc_test(ember_url() === 'http://127.0.0.1:' . $port . '/api/chat', 'local Ollama is the stand-in, never the installation\'s own');
$base = 'http://127.0.0.1:' . $port . '/v1';
$GLOBALS['COREUI_MODEL_LOCK_DEPTH'] = 5; // inside an already held model slot (re-entrant), no database needed

// --- The account's Core choice (in-memory SQLite, the real coreui_ai_runtime_apply) -------------------
$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$db->exec('CREATE TABLE stu_users (id INTEGER PRIMARY KEY, permission_level INTEGER, is_guest INTEGER)');
$db->exec('INSERT INTO stu_users (id, permission_level, is_guest) VALUES (1, 0, 0)');
$db->exec('CREATE TABLE stu_user_model_access (user_id INTEGER NOT NULL, model_name TEXT NOT NULL, granted_by INTEGER, '
  . 'created_at TEXT DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY (user_id, model_name))');
$db->exec('CREATE TABLE stu_app_settings (k TEXT NOT NULL PRIMARY KEY, value TEXT NULL, updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)');
$db->exec('CREATE TABLE stu_user_ai_settings (user_id INTEGER PRIMARY KEY, system_prompt TEXT, memory_enabled INTEGER, thinking_enabled INTEGER, '
  . 'memory_limit INTEGER, num_predict INTEGER, temperature REAL, provider TEXT, model_override TEXT, num_ctx INTEGER NULL, '
  . 'main_language TEXT, updated_at TEXT)');
foreach (['external_api_enabled'=>'1', 'external_api_label'=>'Testanbieter', 'external_api_base_url'=>$base,
    'external_api_models'=>'["gpt-6-luna"]'] as $k => $v) {
  stu_app_setting_set($db, $k, $v);
}
unset($GLOBALS['COREUI_PROVIDER_STORED_KEY']);
$choose = static function (string $choice) use ($db): void {
  $db->exec('DELETE FROM stu_user_ai_settings WHERE user_id = 1');
  $db->prepare('INSERT INTO stu_user_ai_settings (user_id, system_prompt, memory_enabled, thinking_enabled, memory_limit, num_predict, temperature, '
    . 'provider, model_override, main_language) VALUES (1, \'\', 1, 1, 16, 6500, 1.0, \'local\', ?, \'de\')')->execute([$choice]);
};
$prompt = coreui_feedback_reply_prompt('Mara', 'Rick', 'Oeffne Einstellungen > System > CoreAI Update.', 'up', 'Wie update ich CoreAI?');
$react = static function () use ($db, $prompt, $requests, $generations): array {
  unset($GLOBALS['COREUI_AI_NUM_CTX_FIXED']);
  coreui_ai_runtime_apply($db, 1); // what api/console_actions.php now does before the reaction
  $meta = coreui_feedback_core_meta();
  $reply = coreui_feedback_model_reply($prompt);
  $sent=$requests();
  $generations($sent); // audit every path while preserving raw requests for assertions
  return [$reply, $sent, $meta];
};

// External Core chosen in the Core menu: the reaction goes to the external API, as Mara.
$choose('extern:gpt-6-luna');
[$reply, $sent, $meta] = $react();
$chat = array_values(array_filter($sent, static fn(array $r): bool => in_array($r['uri'] ?? '', ['/api/chat', '/v1/chat/completions'], true)));
fc_test($reply === 'Danke fuer den Daumen hoch (extern).' && count($chat) === 1 && $chat[0]['uri'] === '/v1/chat/completions'
  && ($chat[0]['body']['model'] ?? '') === 'gpt-6-luna' && $chat[0]['auth'] === 'Bearer ' . FC_KEY,
  'a rating with an external Core goes to that Core, not to local Ollama: ' . json_encode(array_map(static fn(array $r): array => [$r['uri'], $r['body']['model'] ?? null], $sent)));
$messages = $chat[0]['body']['messages'] ?? [];
fc_test(($messages[0]['role'] ?? '') === 'system' && ($messages[0]['content'] ?? '') === ember_mara_system_text()
  && str_contains((string)($messages[1]['content'] ?? ''), 'DAUMEN HOCH / LIKE'),
  'the external Core gets Mara\'s persona and the rating prompt');
fc_test($meta === ['model'=>'gpt-6-luna', 'provider'=>'external'], 'the work view names the external Core: ' . json_encode($meta));

// Another local Core chosen: that Core, with the persona the chat gives it.
$choose('gemma4:e4b');
[$reply, $sent, $meta] = $react();
$chat = array_values(array_filter($sent, static fn(array $r): bool => ($r['uri'] ?? '') === '/api/chat'));
fc_test($reply === 'Danke fuer den Daumen hoch (lokal).' && count($chat) === 1 && ($chat[0]['body']['model'] ?? '') === 'gemma4:e4b',
  'a rating with another local Core goes to that Core: ' . json_encode(array_map(static fn(array $r): array => [$r['uri'], $r['body']['model'] ?? null], $sent)));
$system = ember_persona_system_for('gemma4:e4b');
$sentSystem = ($chat[0]['body']['messages'][0]['role'] ?? '') === 'system' ? (string)$chat[0]['body']['messages'][0]['content'] : '';
fc_test($sentSystem === $system, 'the local Core gets the same persona text as in the chat');
fc_test($meta === ['model'=>'gemma4:e4b', 'provider'=>'ollama'], 'the work view names the local Core: ' . json_encode($meta));

// No choice: Mara's own Core, its Modelfile carries her SYSTEM.
$choose('');
[$reply, $sent, $meta] = $react();
$default = ember_model();
$sent = $generations($sent);
fc_test(count($sent) === 1 && ($sent[0]['body']['model'] ?? '') === $default && $meta['model'] === $default
  && ember_turn_persona_system() === ember_persona_system_for($default), 'without a choice the default Core answers');

// A failed call gives no reaction (the event is marked failed, nothing is saved).
$failedReply = coreui_feedback_model_reply('MODE:fail');
$failedRequests = $requests();
fc_test($failedReply === null && count($generations($failedRequests)) === 1, 'a failed Core call gives no reaction');
fc_test(count(array_filter($failedRequests, static fn(array $r):bool=>($r['uri']??'')==='/api/version')) === 1
  && (ember_last_call_meta()['ollama_version'] ?? '') === '0.40.21', 'one failed local call reads the runtime version without another generation');

// --- Why it went wrong: without the account's settings the default Core answers -------------------------
$GLOBALS['COREUI_AI_RUNTIME_SETTINGS'] = [];
$choose('extern:gpt-6-luna');
$reply = coreui_feedback_model_reply($prompt);
$sent = $generations($requests());
fc_test(count($sent) === 1 && $sent[0]['uri'] === '/api/chat' && ($sent[0]['body']['model'] ?? '') === $default,
  'without applying the account\'s settings the reaction reaches the default Core (the reported fault)');

// --- The endpoint applies the account's settings before each model call ---------------------------------
$endpoint = (string)file_get_contents($root . '/api/console_actions.php');
$block = static function (string $action) use ($endpoint): string {
  $start = strpos($endpoint, "if (\$action === '{$action}') {");
  if ($start === false) return '';
  $end = strpos($endpoint, "\n  if (\$action === ", $start + 10);
  return substr($endpoint, $start, $end === false ? null : $end - $start);
};
$feedback = $block('feedback_reply');
$apply = strpos($feedback, 'coreui_ai_runtime_apply($pdo, (int)$uid);');
fc_test($apply !== false && $apply < strpos($feedback, 'ember_prepare_background_runtime();')
  && $apply < strpos($feedback, 'coreui_feedback_reply_run('), 'the rating reaction applies the account\'s Core first');
$compact = $block('compact');
$apply = strpos($compact, 'coreui_ai_runtime_apply($pdo, (int)$uid);');
fc_test($apply !== false && $apply < strpos($compact, 'coreui_compact_with_core('), '"Chat komprimieren" applies the account\'s Core first');
$feedbackSource = (string)file_get_contents($root . '/api/console_feedback.php');
fc_test(str_contains($feedbackSource, '$response = $callModel === null ? coreui_feedback_model_reply($prompt) : $callModel($prompt);')
  && str_contains($feedbackSource, "'source_message_id'=>(int)\$claim['message_id']] + coreui_feedback_core_meta());"),
  'the reaction uses this call and names its Core in the work view');
fc_test(array_filter($GLOBALS['fc_log'], static fn(array $e): bool => str_contains(json_encode($e), FC_KEY)) === [],
  'the key never reaches a log');

echo "CoreAI feedback Core: a rating is answered by the account's Core (external or local) with the chat's persona OK\n";
