<?php
declare(strict_types=1);
// CoreAI 0.9.25 (#374, provider transport): every way a Core call can end without answer text has one class
// (api/core_call_outcome.php), for local Ollama and an external OpenAI-compatible API alike. The class decides
// the retry policy, Mara's explanation, the work view and the run's error code; a failed call never reads as
// completed, as "no evaluable answer" or as an invalid work decision.
//   php scripts/provider-transport-selftest.php
// Offline. Pure: the classes, the retry table, Retry-After (seconds, HTTP date, milliseconds), context limits
// in provider messages, Mara's texts, the work view details, the run receipts. End to end against a small
// stand-in server on 127.0.0.1 (no real provider, no key of a real account): the real ember_call_ollama(),
// console_stream_ollama() and the work loop meet HTTP 429 with Retry-After, 401 and 403, a context overflow
// with the provider's limit next to the window CoreAI planned with, 503, an error envelope with HTTP 200, a
// content filter, reasoning only, an empty answer, the output limit, a timeout, a closed port, a local Ollama
// error and a key that went away during the turn (then nothing is sent, not to the provider and not to local
// Ollama). The work loop stops on a failed call with its class and sends no further request; a blank external
// answer keeps its one lean retry. Test data uses example.test only.
if (PHP_SAPI !== 'cli') exit(1);
$root = dirname(__DIR__);
$GLOBALS['pt_log'] = [];
function stu__log_error(array $entry): void { $GLOBALS['pt_log'][] = $entry; }
function pt_test(bool $ok, string $why): void {
  if (!$ok) { fwrite(STDERR, "Provider transport FAIL: {$why}\n"); exit(1); }
}
const PT_KEY = 'sk-test-transport-0123456789SECRET';

// --- The stand-in server -------------------------------------------------------------------------------------------
$tmp = sys_get_temp_dir() . '/coreai-pt-' . bin2hex(random_bytes(4));
mkdir($tmp, 0700, true);
$stub = <<<'STUB'
<?php
$raw = (string)file_get_contents('php://input');
$headers = function_exists('getallheaders') ? array_change_key_case(getallheaders(), CASE_LOWER) : [];
$uri = (string)parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$body = json_decode($raw, true) ?: [];
$last = '';
foreach ((array)($body['messages'] ?? []) as $m) $last = is_string($m['content'] ?? null) ? $m['content'] : '';
file_put_contents(getenv('STUB_LOG'), json_encode(['uri'=>$uri, 'auth'=>$headers['authorization'] ?? '',
  'stream'=>!empty($body['stream']), 'mode'=>preg_match('~MODE:([a-z0-9]+)~', $last, $mm) === 1 ? $mm[1] : '']) . "\n", FILE_APPEND);
$mode = $mm[1] ?? '';
header('Content-Type: application/json');
if ($uri === '/api/ps') { echo '{"models":[]}'; exit; }
if ($uri === '/api/generate') { echo '{"done":true}'; exit; }
$error = static function (int $code, string $message, array $extra = []): void {
  http_response_code($code);
  foreach ($extra as $name => $value) header($name . ': ' . $value);
  echo json_encode(['error'=>['message'=>$message, 'type'=>'invalid_request_error']]);
  exit;
};
if ($uri === '/api/chat') {
  if ($mode === 'localdown') { http_response_code(500); echo '{"error":"llama runner process has terminated: exit status 2"}'; exit; }
  if ($mode === 'localctx') { http_response_code(400); echo '{"error":"input length exceeds the context length (8192)"}'; exit; }
  if ($mode === 'localbusy') { http_response_code(429); header('Retry-After: 5'); echo '{"error":"server busy, please try again"}'; exit; }
  echo json_encode(['message'=>['role'=>'assistant', 'content'=>'lokal ok'], 'done'=>true, 'done_reason'=>'stop',
    'eval_count'=>3, 'prompt_eval_count'=>9]);
  exit;
}
if ($uri !== '/v1/chat/completions') { http_response_code(404); echo '{"error":{"message":"not found"}}'; exit; }
if (($headers['authorization'] ?? '') !== 'Bearer ' . getenv('STUB_KEY') || $mode === '401') {
  $error(401, 'Incorrect API key provided: ' . getenv('STUB_KEY'));
}
if ($mode === '403') $error(403, 'This key has no access to the requested model.');
if ($mode === '429') $error(429, 'Rate limit reached for requests', ['Retry-After'=>'30']);
if ($mode === '429ms') $error(429, 'Rate limit reached for tokens', ['retry-after-ms'=>'1500']);
if ($mode === 'ctx') {
  http_response_code(400);
  echo json_encode(['error'=>['message'=>"This model's maximum context length is 32768 tokens. However, your messages resulted in "
    . '40961 tokens. Please reduce the length of the messages.', 'type'=>'invalid_request_error', 'code'=>'context_length_exceeded']]);
  exit;
}
if ($mode === '503') $error(503, 'The server is overloaded');
if ($mode === 'slow') { sleep(5); echo '{"choices":[]}'; exit; }
if ($mode === 'envelope') { echo '{"error":{"message":"API rejected request"}}'; exit; }
$finish = ['filter'=>'content_filter', 'length'=>'length'][$mode] ?? 'stop';
$content = in_array($mode, ['filter', 'reason', 'empty', 'length'], true) ? '' : 'Hallo vom Stub';
// Thinking that holds no answer of its own (only analysis lines), so no reply can be taken from it.
$reasoning = in_array($mode, ['reason', 'length'], true) ? "Let me think about the user request.\nI should check the weather data first." : '';
if (empty($body['stream'])) {
  echo json_encode(['choices'=>[['index'=>0, 'message'=>['role'=>'assistant', 'content'=>$content]
    + ($reasoning !== '' ? ['reasoning_content'=>$reasoning] : []), 'finish_reason'=>$finish]],
    'usage'=>['prompt_tokens'=>812, 'completion_tokens'=>$mode === 'length' ? 2048 : 64]]);
  exit;
}
header('Content-Type: text/event-stream');
$event = static function (array $data): void { echo 'data: ' . json_encode($data) . "\n\n"; @ob_flush(); flush(); };
if ($reasoning !== '') $event(['choices'=>[['index'=>0, 'delta'=>['role'=>'assistant', 'reasoning'=>$reasoning]]]]);
if ($content !== '') $event(['choices'=>[['index'=>0, 'delta'=>['content'=>$content]]]]);
$event(['choices'=>[['index'=>0, 'delta'=>[], 'finish_reason'=>$finish]], 'usage'=>['prompt_tokens'=>812, 'completion_tokens'=>64]]);
echo "data: [DONE]\n\n";
STUB;
file_put_contents($tmp . '/stub.php', $stub);
$freePort = static function (): int {
  for ($i = 0; $i < 30; $i++) {
    $try = random_int(21000, 39000);
    $probe = @fsockopen('127.0.0.1', $try, $errno, $errstr, 0.2);
    if ($probe === false) return $try;
    fclose($probe);
  }
  return 0;
};
$port = $freePort();
pt_test($port > 0, 'a free port for the stand-in server');
$server = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, $tmp . '/stub.php'], [0=>['file', '/dev/null', 'r'],
  1=>['file', $tmp . '/server.out', 'w'], 2=>['file', $tmp . '/server.out', 'a']], $pipes, $tmp,
  ['STUB_LOG'=>$tmp . '/requests.log', 'STUB_KEY'=>PT_KEY, 'PATH'=>(string)getenv('PATH'), 'PHP_CLI_SERVER_WORKERS'=>'2']);
register_shutdown_function(static function () use ($server, $tmp): void {
  if (is_resource($server)) { proc_terminate($server); proc_close($server); }
  exec('rm -rf ' . escapeshellarg($tmp));
});
$up = false;
for ($i = 0; $i < 50 && !$up; $i++) {
  $probe = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.2);
  if ($probe !== false) { fclose($probe); $up = true; } else usleep(100000);
}
pt_test($up, 'the stand-in server starts');
$requests = static function () use ($tmp): array {
  $lines = is_file($tmp . '/requests.log') ? file($tmp . '/requests.log', FILE_IGNORE_NEW_LINES) : [];
  @unlink($tmp . '/requests.log');
  return array_values(array_filter(array_map(static fn(string $l): array => (array)json_decode($l, true), $lines ?: []),
    static fn(array $r): bool => in_array($r['uri'] ?? '', ['/api/chat', '/v1/chat/completions'], true)));
};

// The library. Local Ollama is the stand-in. The server configuration holds NO key (an empty constant, defined
// before an installation's own config could), so the key is the one "stored in Admin Core" and can go away.
putenv('COREUI_OLLAMA_URL=http://127.0.0.1:' . $port . '/api/chat');
define('STU_EMBER_OLLAMA_URL', 'http://127.0.0.1:' . $port . '/api/chat');
define('STU_EXTERNAL_API_KEY', '');
define('STU_EMBER_SINGLE_RESIDENT', true);
define('STU_EMBER_CORE_IN_USE_DIR', $tmp . '/cores-in-use');
define('STU_CHAT_LIB', 1);
set_error_handler(static fn(int $no, string $msg): bool => $no === E_WARNING && str_contains($msg, 'already defined'));
require $root . '/api/chat.php';
restore_error_handler();
pt_test(ember_url() === 'http://127.0.0.1:' . $port . '/api/chat' && coreui_provider_server_key() === '',
  'local Ollama is the stand-in and the server configuration holds no key');
$streamSource = (string)file_get_contents($root . '/api/console_stream.php');
if (preg_match('~^function console_stream_ollama\(.*?^}~ms', $streamSource, $m) !== 1) pt_test(false, 'missing console_stream_ollama');
eval($m[0]);
$outcome = (string)file_get_contents($root . '/api/core_call_outcome.php');
pt_test(!preg_match('/[\x{2013}\x{2014}]/u', $outcome), 'no long dash in the module');

// --- The classes (pure) --------------------------------------------------------------------------------------------
$done = ['provider'=>'external', 'http_code'=>200, 'transport_ok'=>true, 'curl_errno'=>0, 'done_seen'=>true, 'done'=>true];
$classOf = static fn(array $call): string => coreui_core_call_failure($call);
$cases = [
  [[], ''],
  [['http_code'=>429, 'transport_ok'=>false] + $done, 'provider_rate_limited'],
  [['http_code'=>401, 'transport_ok'=>false] + $done, 'provider_auth_refused'],
  [['http_code'=>403, 'transport_ok'=>false] + $done, 'provider_auth_refused'],
  [['http_code'=>400, 'transport_ok'=>false, 'error_type'=>'provider_context_exceeded'] + $done, 'provider_context_exceeded'],
  [['http_code'=>400, 'transport_ok'=>false] + $done, 'provider_http_error'],
  [['http_code'=>503, 'transport_ok'=>false] + $done, 'provider_http_error'],
  [['http_code'=>0, 'curl_errno'=>28, 'transport_ok'=>false] + $done, 'core_timeout'],
  [['http_code'=>200, 'curl_errno'=>28, 'transport_ok'=>false] + $done, 'core_timeout'],
  [['http_code'=>0, 'curl_errno'=>7, 'transport_ok'=>false] + $done, 'transport_error'],
  [['http_code'=>0, 'curl_errno'=>42] + $done, 'cancelled'],
  [['api_error'=>true] + $done, 'provider_error'],
  [['done_seen'=>false] + $done, 'output_incomplete'],
  [['done'=>false] + $done, 'output_incomplete'],
  [['done_reason'=>'content_filter'] + $done, 'output_filtered'],
  [['done_reason'=>'SAFETY'] + $done, 'output_filtered'],
  [['done_reason'=>'length'] + $done, 'output_limit_reached'],
  [['done_reason'=>'max_tokens'] + $done, 'output_limit_reached'],
  [['done_reason'=>'stop', 'thinking_chars'=>800] + $done, 'reasoning_only'],
  [['done_reason'=>'stop'] + $done, 'empty_output'],
  [['done_reason'=>'stop', 'content_chars'=>12] + $done, ''],
  [['call_error'=>'provider_credentials_missing', 'http_code'=>0] + $done, 'provider_credentials_missing'],
  [['call_error'=>'model_queue_timeout', 'http_code'=>0] + $done, 'model_queue_timeout'],
  [['call_error'=>'not_a_class', 'http_code'=>429] + $done, 'provider_rate_limited'],
];
foreach ($cases as [$call, $class]) pt_test($classOf($call) === $class, 'class ' . $class . ': ' . json_encode($call) . ' gave ' . $classOf($call));
pt_test(array_keys(COREUI_CORE_CALL_RETRY) === ['cancelled', 'model_queue_timeout', 'provider_credentials_missing',
  'provider_rate_limited', 'provider_auth_refused', 'provider_context_exceeded', 'provider_http_error', 'provider_error',
  'core_timeout', 'transport_error', 'output_incomplete', 'output_filtered', 'output_limit_reached', 'reasoning_only',
  'empty_output'], 'every class is in the retry table');
pt_test(array_keys(array_filter(COREUI_CORE_CALL_RETRY, static fn(string $p): bool => $p !== 'never')) === COREUI_CORE_CALL_BLANK
  && array_unique(COREUI_CORE_CALL_RETRY) === ['cancelled'=>'never', 'output_limit_reached'=>'once_external'],
  'only a blank answer may be asked for once more, everything else never');
foreach (array_keys(COREUI_CORE_CALL_RETRY) as $class) {
  pt_test(coreui_core_call_failure_stops($class) === !in_array($class, COREUI_CORE_CALL_BLANK, true), 'stops: ' . $class);
}
pt_test(!coreui_core_call_failure_stops('') && !coreui_core_call_failure_stops('task_incomplete'), 'no class, no stop');
// The one automatic retry: a completed, blank external answer only.
pt_test(coreui_core_call_retry_allowed(['done_reason'=>'stop'] + $done)
  && coreui_core_call_retry_allowed(['done_reason'=>'length', 'thinking_chars'=>40] + $done)
  && coreui_core_call_retry_allowed(['done_reason'=>''] + $done)
  && !coreui_core_call_retry_allowed(['done_reason'=>'stop', 'provider'=>'ollama'] + $done)
  && !coreui_core_call_retry_allowed(['done_reason'=>'content_filter'] + $done)
  && !coreui_core_call_retry_allowed(['done_reason'=>'max_tokens'] + $done)
  && !coreui_core_call_retry_allowed(['done_reason'=>'stop', 'api_error'=>true] + $done)
  && !coreui_core_call_retry_allowed(['done_reason'=>'stop', 'content_chars'=>5] + $done)
  && !coreui_core_call_retry_allowed(['http_code'=>429, 'transport_ok'=>false, 'done_reason'=>'stop'] + $done)
  && !coreui_core_call_retry_allowed(['http_code'=>0, 'curl_errno'=>28, 'transport_ok'=>false] + $done)
  && !coreui_core_call_retry_allowed([]), 'the one lean retry is for a completed blank external answer only');
pt_test(coreui_agent_empty_followup_retryable(['done_reason'=>'stop'] + $done) === coreui_core_call_retry_allowed(['done_reason'=>'stop'] + $done)
  && !coreui_agent_empty_followup_retryable(['done_reason'=>'content_filter'] + $done), 'the work loop uses the same policy');
// The stream's own words.
foreach ([[['failure'=>'cancelled'], 'cancelled'], [['failure'=>'timeout'], 'core_timeout'], [['failure'=>'transport'], 'transport_error'],
    [['failure'=>'incomplete'], 'output_incomplete'], [['failure'=>'provider', 'http_code'=>429], 'provider_rate_limited'],
    [['failure'=>'provider', 'http_code'=>403], 'provider_auth_refused'],
    [['failure'=>'provider', 'http_code'=>400, 'error_type'=>'provider_context_exceeded'], 'provider_context_exceeded'],
    [['failure'=>'provider', 'http_code'=>502], 'provider_http_error'], [['failure'=>'provider', 'http_code'=>200], 'provider_error'],
    [['failure'=>'provider', 'call_error'=>'provider_credentials_missing'], 'provider_credentials_missing'], [['failure'=>''], '']]
    as [$acc, $class]) {
  pt_test(coreui_core_call_stream_failure($acc) === $class, 'stream class ' . $class . ': ' . json_encode($acc));
}
pt_test(ember_stream_failure_reason('provider', 429, '') === 'provider_rate_limited'
  && ember_stream_failure_reason('provider', 401, '') === 'provider_auth_refused'
  && ember_stream_failure_reason('provider', 400, '', 'provider_context_exceeded') === 'provider_context_exceeded'
  && ember_stream_failure_reason('provider', 500, '') === 'provider_http_error'
  && ember_stream_failure_reason('provider', 200, '') === 'provider_error'
  && ember_stream_failure_reason('timeout', 0, 'stall_timeout') === 'stream_stalled'
  && ember_stream_failure_reason('transport', 0, '') === 'transport_error', 'the stream\'s work record carries the same class');

// Retry-After and the provider's context limit.
$now = 1767268800; // 2026-01-01 12:00:00 GMT
pt_test(coreui_core_call_retry_after('30') === 30 && coreui_core_call_retry_after(' 7 ') === 7 && coreui_core_call_retry_after('1.2') === 2
  && coreui_core_call_retry_after('1500', 0, true) === 2 && coreui_core_call_retry_after('20', 0, true) === 1
  && coreui_core_call_retry_after('Thu, 01 Jan 2026 12:01:30 GMT', $now) === 90
  && coreui_core_call_retry_after('Thu, 01 Jan 2026 11:59:00 GMT', $now) === 0
  && coreui_core_call_retry_after('999999999') === 86400 && coreui_core_call_retry_after('0') === 0
  && coreui_core_call_retry_after('-5') === 0 && coreui_core_call_retry_after('soon') === 0
  && coreui_core_call_retry_after('') === 0 && coreui_core_call_retry_after(str_repeat('9', 80)) === 0,
  'Retry-After as seconds, an HTTP date or milliseconds, bounded to a day');
$state = (object)[];
$reader = coreui_core_call_header_reader($state);
foreach (["HTTP/1.1 429 Too Many Requests\r\n", "retry-after-ms: 2500\r\n", "Retry-After: 12\r\n", "X-Other: 1\r\n", "\r\n"] as $line) {
  pt_test($reader(null, $line) === strlen($line), 'the header reader consumes every line');
}
pt_test($state->retry_after_s === 12, 'Retry-After wins over retry-after-ms: ' . json_encode($state));
$state = (object)[];
$reader = coreui_core_call_header_reader($state);
$reader(null, "retry-after-ms: 2500\r\n");
pt_test($state->retry_after_s === 3, 'retry-after-ms alone');
$ctxMessages = [
  ["This model's maximum context length is 32768 tokens. However, your messages resulted in 40961 tokens.", 32768],
  ['Error code: context_length_exceeded. maximum context length of 131,072 tokens', 131072],
  ['prompt is too long: 210000 tokens > 200000 maximum', 200000],
  ['The input token count (1100000) exceeds the maximum number of tokens allowed (1048576).', 1048576],
  ['input length exceeds the context length (8192)', 8192],
  ['Please reduce the length of the messages.', 0],
];
foreach ($ctxMessages as [$message, $limit]) {
  pt_test(coreui_core_call_context_exceeded($message) && coreui_core_call_context_limit($message) === $limit,
    'context overflow and its limit: ' . $message . ' gave ' . coreui_core_call_context_limit($message));
}
foreach (['Rate limit reached for requests', 'Incorrect API key provided', 'model not found', '', 'context is fine'] as $message) {
  pt_test(!coreui_core_call_context_exceeded($message), 'no context overflow: ' . $message);
}
pt_test(coreui_core_call_context_limit('maximum context length is 12 tokens') === 0
  && coreui_core_call_context_limit('maximum context length is 999999999999 tokens') === 0, 'a limit is bounded');

// Mara's texts: one per class, first person, never "Modell", no long dash, each says what was not done.
$calls = ['external'=>['provider'=>'external', 'http_code'=>0], 'ollama'=>['provider'=>'ollama', 'http_code'=>0]];
foreach (array_keys(COREUI_CORE_CALL_RETRY) as $class) {
  foreach ($calls as $where => $call) {
    $text = coreui_core_call_failure_text($class, $call, $where === 'ollama' ? 'Ein Neustart von Ollama hilft.' : '');
    pt_test($text !== '' && !preg_match('/[\x{2013}\x{2014}]/u', $text) && stripos($text, 'Modell') === false
      && ($class === 'cancelled' || in_array($class, COREUI_CORE_CALL_BLANK, true) || str_contains($text, 'nicht')),
      'Mara\'s text for ' . $class . ' (' . $where . '): ' . $text);
  }
}
$rate = coreui_core_call_failure_text('provider_rate_limited', ['provider'=>'external', 'http_code'=>429, 'retry_after_s'=>30]);
pt_test(str_contains($rate, 'HTTP 429') && str_contains($rate, 'etwa 30 Sekunden') && str_contains($rate, 'nicht erneut gesendet'),
  'HTTP 429 names the provider\'s wait: ' . $rate);
pt_test(str_contains(coreui_core_call_failure_text('provider_rate_limited', ['provider'=>'external', 'http_code'=>429, 'retry_after_s'=>600]), 'etwa 10 Minuten')
  && !str_contains(coreui_core_call_failure_text('provider_rate_limited', ['provider'=>'external', 'http_code'=>429]), 'Wartezeit von'),
  'a long wait in minutes, none when the provider named none');
$ctx = coreui_core_call_failure_text('provider_context_exceeded',
  ['provider'=>'external', 'http_code'=>400, 'provider_context_tokens'=>32768, 'context_window'=>131072]);
pt_test(str_contains($ctx, '32.768 Tokens') && str_contains($ctx, '131.072 Tokens') && str_contains($ctx, 'Externer Adapter')
  && str_contains($ctx, 'nicht gekürzt erneut'), 'a context overflow names the provider\'s limit next to CoreAI\'s window: ' . $ctx);
pt_test(!str_contains(coreui_core_call_failure_text('provider_context_exceeded', ['provider'=>'external', 'http_code'=>400,
  'provider_context_tokens'=>32768, 'context_window'=>32768]), 'eingetragen'), 'equal windows are not named twice');
pt_test(str_contains(coreui_core_call_failure_text('provider_auth_refused', ['provider'=>'external', 'http_code'=>403]), 'HTTP 403')
  && str_contains(coreui_core_call_failure_text('provider_credentials_missing', ['provider'=>'external']), 'nicht still an einen anderen Core'),
  'a refused and a missing key');
pt_test(str_contains(coreui_core_call_failure_text('provider_http_error', ['provider'=>'ollama', 'http_code'=>500], coreui_ollama_error_hint('ollama_runner')),
  coreui_ollama_error_hint('ollama_runner')), 'a local error keeps its Ollama hint');
// The work view's details: numbers and fixed words only, all of them allowed by the work store.
$meta = coreui_core_call_failure_meta('provider_context_exceeded', ['provider'=>'external', 'http_code'=>400, 'curl_errno'=>0,
  'done_reason'=>'', 'retry_after_s'=>0, 'provider_context_tokens'=>32768, 'context_window'=>131072, 'prompt_eval_count'=>0,
  'err'=>'secret provider text ' . PT_KEY], 3);
pt_test($meta === ['reason'=>'provider_context_exceeded', 'provider'=>'external', 'http_code'=>400, 'curl_errno'=>0, 'step'=>3,
  'provider_context_tokens'=>32768, 'context_tokens'=>131072], 'the details of a context overflow: ' . json_encode($meta));
$rateMeta = coreui_core_call_failure_meta('provider_rate_limited', ['provider'=>'external', 'http_code'=>429, 'retry_after_s'=>30,
  'done_reason'=>"evil\nreason"]);
pt_test($rateMeta === ['reason'=>'provider_rate_limited', 'provider'=>'external', 'http_code'=>429, 'curl_errno'=>0, 'retry_after_s'=>30],
  'the details of a rate limit, an odd end reason dropped: ' . json_encode($rateMeta));
$sameMeta = static function (array $a, array $b): bool { ksort($a); ksort($b); return $a === $b; };
pt_test($sameMeta(coreui_work_safe_meta($meta), $meta) && $sameMeta(coreui_work_safe_meta($rateMeta), $rateMeta)
  && coreui_work_safe_meta(['provider_context_tokens'=>10000000])['provider_context_tokens'] === 10000000,
  'the work store keeps every detail: ' . json_encode(coreui_work_safe_meta($meta)));

// The run's receipts: an answer that explains a failed call ends the run as interrupted, with the class as its code.
foreach (array_keys(COREUI_CORE_CALL_RETRY) as $class) {
  if ($class === 'cancelled') {
    pt_test(!isset(COREUI_AGENT_RUN_ANSWER_RECEIPTS[$class]) && coreui_agent_run_receipt_code(true, $class) === 'task_incomplete',
      'a cancellation is never an answer receipt');
    continue;
  }
  pt_test((COREUI_AGENT_RUN_ANSWER_RECEIPTS[$class] ?? null) === ['interrupted', $class]
    && preg_match('/^[a-z0-9_]{1,64}$/D', $class) === 1 && coreui_agent_run_receipt_code(true, $class) === $class,
    'the receipt of ' . $class);
}
pt_test(coreui_agent_run_receipt_code(false, 'provider_rate_limited') === 'answer_saved'
  && coreui_agent_run_receipt_code(true, '') === 'task_incomplete' && coreui_agent_run_receipt_code(true, 'answer_saved') === 'task_incomplete'
  && coreui_agent_run_receipt_code(true, 'unknown_word') === 'task_incomplete'
  && COREUI_AGENT_RUN_ANSWER_RECEIPTS['answer_saved'] === ['completed', null],
  'only a complete answer completes a run; unknown words stay a generic interruption');

// An external Core chosen in the Core menu that cannot answer this turn says why (pure).
$ready = ['enabled'=>true, 'configured'=>true, 'missing'=>[], 'models'=>['stub-model']];
pt_test(coreui_ai_external_unavailable_reason(['enabled'=>true, 'configured'=>false, 'missing'=>['key']], 'stub-model', false) === 'provider_credentials_missing'
  && coreui_ai_external_unavailable_reason(['enabled'=>true, 'configured'=>false, 'missing'=>['key_unreadable']], 'stub-model', false) === 'provider_credentials_missing'
  && coreui_ai_external_unavailable_reason(['enabled'=>false, 'configured'=>false, 'missing'=>['key']], 'stub-model', false) === 'provider_not_ready'
  && coreui_ai_external_unavailable_reason(['enabled'=>true, 'configured'=>false, 'missing'=>['base_url']], 'stub-model', false) === 'provider_not_ready'
  && coreui_ai_external_unavailable_reason($ready, 'gone-model', false) === 'core_not_offered'
  && coreui_ai_external_unavailable_reason($ready, 'stub-model', false) === 'core_not_released'
  && coreui_ai_external_unavailable_reason($ready, 'stub-model', true) === '', 'why a chosen external Core is not used');

// --- End to end: the synchronous call ------------------------------------------------------------------------------
$base = 'http://127.0.0.1:' . $port . '/v1';
$external = ['provider'=>'external', 'external'=>['label'=>'Test', 'base_url'=>$base, 'model'=>'stub-model']];
$keyStored = static function (string $key): void { $GLOBALS['COREUI_PROVIDER_STORED_KEY'] = ['key'=>$key, 'unreadable'=>$key === '']; };
$GLOBALS['COREUI_MODEL_LOCK_DEPTH'] = 5;   // inside an already held model slot (re-entrant), no database needed
$GLOBALS['COREUI_AI_RUNTIME_SETTINGS'] = $external;
$keyStored(PT_KEY);
$requests();
$call = static function (string $mode, int $timeout = 30) use ($requests): array {
  $reply = ember_call_ollama('gemma4:e4b', '', 'Bitte antworten. MODE:' . $mode, $timeout, ['__skills'=>'none']);
  return [$reply, ember_agent_followup_last_call(), $requests()];
};
[$reply, $report, $sent] = $call('ok');
pt_test($reply === 'Hallo vom Stub' && count($sent) === 1 && $sent[0]['auth'] === 'Bearer ' . PT_KEY && $classOf($report) === '',
  'the stored key reaches the provider and a good answer has no class: ' . json_encode([$reply, $report]));
$expect = [
  '429'=>['provider_rate_limited', 429, ['retry_after_s'=>30]],
  '429ms'=>['provider_rate_limited', 429, ['retry_after_s'=>2]],
  '401'=>['provider_auth_refused', 401, []],
  '403'=>['provider_auth_refused', 403, []],
  'ctx'=>['provider_context_exceeded', 400, ['provider_context_tokens'=>32768]],
  '503'=>['provider_http_error', 503, []],
  'envelope'=>['provider_error', 200, []],
  'filter'=>['output_filtered', 200, []],
  'reason'=>['reasoning_only', 200, []],
  'empty'=>['empty_output', 200, []],
  'length'=>['output_limit_reached', 200, []],
];
$GLOBALS['pt_log'] = [];
foreach ($expect as $mode => [$class, $code, $extra]) {
  $mode = (string)$mode; // '429' is an integer key
  [$reply, $report, $sent] = $call($mode);
  pt_test($reply === null && count($sent) === 1 && $classOf($report) === $class && $report['http_code'] === $code
    && array_intersect_key($report, $extra) == $extra && $report['provider'] === 'external',
    'MODE:' . $mode . ' is ' . $class . ': ' . json_encode([$reply, count($sent), $classOf($report), $report]));
}
pt_test(!str_contains((string)json_encode($GLOBALS['pt_log']), PT_KEY), 'no log line holds the key');
// The window CoreAI planned with travels with the call, so Mara can name both windows.
[$reply, $report] = $call('ctx');
pt_test(array_key_exists('context_window', $report)
  && str_contains(coreui_core_call_failure_text('provider_context_exceeded', $report), '32.768 Tokens'), 'both windows: ' . json_encode($report));
// A Core that answers too late and a provider that cannot be reached.
$started = microtime(true);
[$reply, $report, $sent] = $call('slow', 3);
pt_test($reply === null && $classOf($report) === 'core_timeout' && (microtime(true) - $started) < 15 && count($sent) === 1,
  'a timeout is core_timeout: ' . json_encode($report));
$closed = $freePort();
$GLOBALS['COREUI_AI_RUNTIME_SETTINGS'] = ['provider'=>'external', 'external'=>['label'=>'Test', 'base_url'=>'http://127.0.0.1:' . $closed . '/v1', 'model'=>'stub-model']];
[$reply, $report, $sent] = $call('ok');
pt_test($reply === null && $classOf($report) === 'transport_error' && $sent === [] && $report['curl_errno'] !== 0,
  'a closed port is transport_error: ' . json_encode($report));
// The key goes away during the turn: nothing is sent, not to the provider and not to local Ollama.
$GLOBALS['COREUI_AI_RUNTIME_SETTINGS'] = $external;
$keyStored('');
$GLOBALS['pt_log'] = [];
[$reply, $report, $sent] = $call('ok');
pt_test($reply === null && $sent === [] && $classOf($report) === 'provider_credentials_missing' && $report['provider'] === 'external'
  && coreui_provider_turn_blocked() === 'provider_credentials_missing'
  && ($GLOBALS['pt_log'][0]['type'] ?? '') === 'ember_provider_blocked', 'a lost key sends nothing anywhere: ' . json_encode([$report, $sent]));
pt_test(ember_last_call_empty_code() === 'provider_credentials_missing', 'the turn\'s no-answer code names the lost key');
$keyStored(PT_KEY);
pt_test(coreui_provider_turn_blocked() === '', 'with the key back nothing is blocked');
// Local Ollama: the same classes, with Ollama's own hint.
$GLOBALS['COREUI_AI_RUNTIME_SETTINGS'] = ['provider'=>'local', 'external'=>null];
pt_test(coreui_provider_turn_blocked() === '', 'a local turn is never blocked by the external key');
[$reply, $report, $sent] = $call('ok');
pt_test($reply === 'lokal ok' && count($sent) === 1 && $sent[0]['uri'] === '/api/chat', 'local Ollama answers');
[$reply, $report, $sent] = $call('localdown');
pt_test($reply === null && $classOf($report) === 'provider_http_error' && $report['provider'] === 'ollama' && count($sent) === 1,
  'a stopped Ollama runner: ' . json_encode($report));
[$reply, $report, $sent] = $call('localctx');
pt_test($reply === null && $classOf($report) === 'provider_context_exceeded' && $report['provider_context_tokens'] === 8192,
  'a local context overflow names its window: ' . json_encode($report));
[$reply, $report] = $call('localbusy');
pt_test($reply === null && $classOf($report) === 'provider_rate_limited' && $report['retry_after_s'] === 5
  && str_contains(coreui_core_call_failure_text('provider_rate_limited', $report), 'Ollama nennt eine Wartezeit von etwa 5 Sekunden'),
  'a busy local Ollama: ' . json_encode($report));
$GLOBALS['COREUI_AI_RUNTIME_SETTINGS'] = $external;

// --- End to end: the streamed first answer -------------------------------------------------------------------------
$work = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$work->sqliteCreateFunction('NOW', static fn(): string => '2026-12-23 12:00:00');
$work->exec('CREATE TABLE stu_console_work_events (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER, session_id TEXT, turn_id INTEGER,'
  . ' run_key TEXT, response_message_id INTEGER, kind TEXT, state TEXT, title TEXT, details_json TEXT, created_at TEXT)');
$published = [];
$GLOBALS['COREUI_WORK_CONTEXT'] = ['user_id'=>7, 'session_id'=>'pt-session', 'turn_id'=>11, 'run_key'=>'base'];
$GLOBALS['COREUI_WORK_PDO'] = $work;
$GLOBALS['COREUI_WORK_PUBLISH'] = static function (array $event) use (&$published): void { $published[] = $event; };
$stream = static function (string $mode) use ($requests, &$published): array {
  $published = [];
  $acc = console_stream_ollama('gemma4:e4b', '', 'Bitte antworten. MODE:' . $mode, false, 30, null, false);
  $failed = array_values(array_filter($published, static fn(array $e): bool => $e['title'] === 'Modellstream fehlgeschlagen'));
  return [$acc, $failed[0] ?? null, $requests()];
};
[$acc, $record, $sent] = $stream('ok');
pt_test(!empty($acc['ok']) && $acc['content'] === 'Hallo vom Stub' && $record === null && count($sent) === 1 && $sent[0]['stream'],
  'a good stream: ' . json_encode($acc));
foreach (['429'=>['provider_rate_limited', 429], '403'=>['provider_auth_refused', 403], 'ctx'=>['provider_context_exceeded', 400],
    '503'=>['provider_http_error', 503]] as $mode => [$class, $code]) {
  $mode = (string)$mode;
  [$acc, $record, $sent] = $stream($mode);
  $plan = ember_stream_failure_plan($acc, '');
  $text = ember_stream_failure_text($plan, !empty($acc['external']), (int)$acc['http_code'], (string)$acc['error_type'], ember_stream_call_report($acc));
  pt_test(empty($acc['ok']) && count($sent) === 1 && $plan === 'provider_error'
    && coreui_core_call_stream_failure(['failure'=>'provider'] + $acc) === $class && is_array($record)
    && ($record['meta']['reason'] ?? '') === $class && ($record['meta']['http_code'] ?? 0) === $code
    && $text === coreui_core_call_failure_text($class, ember_stream_call_report($acc)) && str_contains($text, 'HTTP ' . $code),
    'stream MODE:' . $mode . ' is ' . $class . ', sent once, explained: ' . json_encode([$acc, $record, $text]));
  if ($mode === '429') {
    pt_test(($acc['retry_after_s'] ?? 0) === 30 && ($record['meta']['retry_after_s'] ?? 0) === 30 && str_contains($text, 'etwa 30 Sekunden'),
      'the stream keeps the provider\'s wait');
  }
  if ($mode === 'ctx') {
    pt_test(($acc['provider_context_tokens'] ?? 0) === 32768 && ($record['meta']['provider_context_tokens'] ?? 0) === 32768
      && str_contains($text, '32.768 Tokens'), 'the stream keeps the provider\'s context limit');
  }
}
[$acc] = $stream('filter');
pt_test(!empty($acc['ok']) && $acc['content'] === '' && $classOf(['provider'=>'external', 'transport_ok'=>true] + ember_stream_call_report($acc)
  + ['done_seen'=>true, 'done'=>true]) === 'output_filtered' && ember_last_call_empty_code($acc) !== 'empty_response',
  'a filtered stream answer is output_filtered: ' . json_encode($acc));
// The key goes away: the stream sends nothing and records why.
$keyStored('');
[$acc, $record, $sent] = $stream('ok');
$text = ember_stream_failure_text(ember_stream_failure_plan($acc, ''), true, 0, '', ember_stream_call_report($acc));
pt_test(empty($acc['ok']) && $sent === [] && ($acc['call_error'] ?? '') === 'provider_credentials_missing'
  && ember_stream_failure_plan($acc, '') === 'provider_error' && is_array($record)
  && ($record['meta']['reason'] ?? '') === 'provider_credentials_missing'
  && $text === coreui_core_call_failure_text('provider_credentials_missing', ['provider'=>'external']),
  'a lost key: the stream sends nothing and says why: ' . json_encode([$acc, $record, $text]));
$keyStored(PT_KEY);

// --- End to end: the work loop -------------------------------------------------------------------------------------
// A follow-up call after a tool step fails: the loop stops with the class, no further request, and Mara explains.
$loop = static function (string $marker, array $tool, array $allowed, string $mode) use ($requests): array {
  $events = []; $tools = 0;
  $requests();
  $result = coreui_agent_loop_run($marker, $tool, 'BASIS MODE:' . $mode, $allowed, 0,
    static fn(string $prompt): ?string => ember_call_ollama('gemma4:e4b', '', $prompt, 30, ['__skills'=>'none']),
    static function (array $t) use (&$tools): string { $tools++; return $t['tool'] === 'pfile_read'
      ? 'Datei style.css (Stand 1): Lesbar' : 'Treffer: example.test meldet 4 Grad.'; },
    static function (string $k, string $s, string $title, array $m) use (&$events): void { $events[] = ['kind'=>$k, 'state'=>$s, 'title'=>$title, 'meta'=>$m]; },
    static fn(): bool => false, null, null, 'ember_agent_followup_last_call');
  return [$result, $events, $requests(), $tools];
};
$project = ['pfile_read', 'pfile_write', 'pfile_edit', 'prun'];
$plain = ['web', 'browse', 'python', 'archive'];
foreach (['429'=>'provider_rate_limited', '403'=>'provider_auth_refused', 'ctx'=>'provider_context_exceeded', 'filter'=>'output_filtered'] as $mode => $class) {
  $mode = (string)$mode;
  foreach ([['[DATEI: style.css]', ['tool'=>'pfile_read', 'input'=>'style.css'], $project, 'Der Projektauftrag ist deshalb unterbrochen'],
      ['[WEB: Wetter]', ['tool'=>'web', 'input'=>'Wetter'], $plain, 'Die Aufgabe ist deshalb noch nicht abgeschlossen']] as [$marker, $tool, $allowed, $suffix]) {
    [$result, $events, $sent, $tools] = $loop($marker, $tool, $allowed, $mode);
    $failed = array_values(array_filter($events, static fn(array $e): bool => $e['title'] === 'Anfrage an den Core fehlgeschlagen'));
    pt_test(count($sent) === 1 && $tools === 1 && $result['outcome'] === 'interrupted' && $result['reason'] === $class
      && $result['core_call'] === $class && !empty($result['terminal'])
      && str_starts_with((string)$result['out'], coreui_core_call_failure_text($class, ember_agent_followup_last_call()))
      && str_contains((string)$result['out'], $suffix) && count($failed) === 1 && ($failed[0]['meta']['reason'] ?? '') === $class
      && ($failed[0]['meta']['step'] ?? 0) === 1 && $sameMeta(coreui_work_safe_meta($failed[0]['meta']), $failed[0]['meta'])
      && coreui_agent_run_receipt_code(true, $result['core_call']) === $class,
      'the loop stops on ' . $class . ' (' . $tool['tool'] . ') after one request: ' . json_encode([$result, $events, $sent]));
  }
}
// A blank external answer keeps its one lean retry; it is named by its kind and never "completed".
foreach (['empty'=>'empty_output', 'reason'=>'reasoning_only', 'length'=>'output_limit_reached'] as $mode => $class) {
  [$result, $events, $sent, $tools] = $loop('[WEB: Wetter]', ['tool'=>'web', 'input'=>'Wetter'], $plain, $mode);
  $missing = array_values(array_filter($events, static fn(array $e): bool => ($e['meta']['reason'] ?? '') === 'empty_followup_after_tool'));
  pt_test(count($sent) === 2 && $tools === 1 && $result['out'] === null && $result['reason'] === 'model_empty_after_tool'
    && $result['core_call'] === $class && count($missing) === 1 && ($missing[0]['meta']['error_type'] ?? '') === $class
    && coreui_agent_run_receipt_code(true, $result['core_call']) === $class && ember_last_call_empty_code() === $class,
    'a blank answer (' . $class . ') is asked for once more, then named: ' . json_encode([$result, $events, $sent]));
}
// A lost key in the middle of the work: the loop stops, nothing goes out.
$keyStored('');
[$result, $events, $sent, $tools] = $loop('[DATEI: style.css]', ['tool'=>'pfile_read', 'input'=>'style.css'], $project, 'ok');
pt_test($sent === [] && $result['core_call'] === 'provider_credentials_missing' && $result['outcome'] === 'interrupted'
  && str_contains((string)$result['out'], 'kein lesbarer API-Schlüssel'), 'a lost key ends the work: ' . json_encode($result));
$keyStored(PT_KEY);
// A good provider still completes.
[$result, $events, $sent] = $loop('[WEB: Wetter]', ['tool'=>'web', 'input'=>'Wetter'], $plain, 'ok');
pt_test($result['out'] === 'Hallo vom Stub' && $result['core_call'] === '' && count($sent) === 1, 'a good follow-up still answers');

// --- Wiring (static) -----------------------------------------------------------------------------------------------
$chat = (string)file_get_contents($root . '/api/chat.php');
$loopSource = (string)file_get_contents($root . '/api/console_agent_loop.php');
pt_test(str_contains($chat, "require_once __DIR__ . '/core_call_outcome.php';") && str_contains($loopSource, "require_once __DIR__ . '/core_call_outcome.php';"),
  'chat and the work loop load the module');
pt_test(substr_count($chat, '$providerBlocked = function_exists(\'coreui_provider_turn_blocked\') ? coreui_provider_turn_blocked() : \'\';') === 1
  && substr_count($streamSource, '$providerBlocked = function_exists(\'coreui_provider_turn_blocked\') ? coreui_provider_turn_blocked() : \'\';') === 1
  && strpos($chat, '$providerBlocked = function_exists') < strpos($chat, '$wire = coreui_provider_wire(coreui_provider_active(), $url, $payload, $model);')
  && strpos($streamSource, '$providerBlocked = function_exists') < strpos($streamSource, '$wire = coreui_provider_wire(coreui_provider_active(), $url, $payload, $model);'),
  'both calls check the key before anything is sent');
pt_test(substr_count($chat, 'CURLOPT_HEADERFUNCTION => coreui_core_call_header_reader($headerState)') === 1
  && substr_count($streamSource, 'coreui_core_call_header_reader($headerState)') === 1, 'both calls read Retry-After');
pt_test(str_contains($chat, "\$GLOBALS['COREUI_AGENT_TASK_REASON'] = (string)(\$loop['core_call'] ?? '');")
  && str_contains($chat, 'coreui_agent_run_finish_answer($pdo,(int)$uid,(string)$consoleSessionId,')
  && substr_count($chat, 'ember_last_call_empty_code()') >= 1 && substr_count($streamSource, 'ember_last_call_empty_code($acc)') === 1,
  'the class reaches the run in the background and the stream path');
pt_test(substr_count($chat, 'ember_record_external_unavailable($pdo);') === 1 && substr_count($streamSource, 'ember_record_external_unavailable($pdo);') === 1,
  'both turn starts name an unusable external Core');

echo "CoreAI provider transport: classes, retry policy, Retry-After, context limits, Mara's texts, work view, run receipts, "
  . "sync and stream calls, the work loop and a lost key verified\n";
