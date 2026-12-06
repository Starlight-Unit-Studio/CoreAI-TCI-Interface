<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);
$root = dirname(__DIR__);
require_once $root . '/api/context_capabilities.php';
function capability_test(bool $ok, string $why): void {
  if (!$ok) { fwrite(STDERR, "Context capability FAIL: $why\n"); exit(1); }
}
foreach ([131072,262144,524288,1048576,130123,200000000,2147483647] as $n) {
  capability_test(coreui_context_tokens($n) === $n && coreui_context_tokens((string)$n) === $n, 'valid exact integer ' . $n);
}
foreach ([-1,0,255,true,false,[],new stdClass(),1.5,INF,NAN,'1e6','8192.0','2147483648','999999999999999999999','8192;'] as $bad) {
  capability_test(coreui_context_tokens($bad) === null, 'invalid/overflow token count');
}
$show = ['model_info'=>['general.architecture'=>'fixture','fixture.context_length'=>130123], 'parameters'=>'num_ctx 8192'];
$caps = coreui_context_capabilities(['model'=>'fixture:latest','show'=>$show,'loaded'=>['context_length'=>4096],'selected'=>32768]);
capability_test($caps['trained_tokens'] === 130123 && $caps['configured_tokens'] === 8192
  && $caps['loaded_tokens'] === 4096 && $caps['effective_tokens'] === 32768 && $caps['effective_source'] === 'profile',
  'trained/configured/loaded/selected are independent facts');
capability_test(in_array(130123, coreui_context_choices($caps), true)
  && count(coreui_context_choices()) === 13 && max(coreui_context_choices()) === 10485760,
  'accepted thirteen choices plus exact non-power maximum');
$large = coreui_context_capabilities(['show'=>['model_info'=>['general.architecture'=>'fixture','fixture.context_length'=>200000000]]]);
capability_test(in_array(200000000, coreui_context_choices($large), true) && $large['effective_tokens'] === null,
  'a larger trained maximum is selectable, never selected automatically');
capability_test(max(coreui_context_choices($large, 65536)) === 65536 && coreui_context_choices($large, 0) === [],
  'explicit operator bound remains authoritative, including disabled overrides');
$unknown = coreui_context_capabilities(['show'=>['model_info'=>['general.architecture'=>'fixture','fixture.context_length'=>'bogus']]]);
capability_test($unknown['trained_tokens'] === null && $unknown['effective_tokens'] === null
  && $unknown['planning_tokens'] === 4096 && $unknown['planning_source'] === 'assumption', 'unknown capacity versus bounded planning');
foreach (['external','cloud'] as $provider) {
  $remote = coreui_context_capabilities(['provider'=>$provider,'model'=>'remote','show'=>$show,'loaded'=>['context_length'=>8192],'selected'=>65536]);
  capability_test($remote['effective_tokens'] === null && $remote['configured_tokens'] === null
    && $remote['selected_tokens'] === null && $remote['loaded_tokens'] === null, 'remote does not inherit local capacity');
  $declared = coreui_context_capabilities(['provider'=>$provider,'model'=>'remote','declared'=>200000000]);
  capability_test($declared['effective_tokens'] === 200000000 && $declared['effective_source'] === 'owner', 'documented owner declaration');
}

// Real HTTP adapter, isolated stand-in. Never probe an installation's Ollama.
$tmp = sys_get_temp_dir() . '/context-capability-' . bin2hex(random_bytes(6));
mkdir($tmp, 0700);
$router = <<<'PHP'
<?php
$body = json_decode(file_get_contents('php://input'), true) ?: [];
$model = $body['model'] ?? '';
header('Content-Type: application/json');
if ($_SERVER['REQUEST_URI'] === '/api/ps') {
 echo json_encode(['models'=>[['name'=>'fixture:latest','context_length'=>4096]]]);
} else {
 $max = $model === 'fixture:huge' ? 200000000 : 130123;
 echo json_encode(['model_info'=>['general.architecture'=>'fixture','fixture.context_length'=>$max],
   'parameters'=>'num_ctx 8192', 'remote_host'=>$model === 'remote:latest' ? 'https://cloud.example.test' : '']);
}
PHP;
file_put_contents($tmp . '/router.php', $router);
$port = random_int(20000, 49000);
$process = proc_open([PHP_BINARY,'-n','-S','127.0.0.1:' . $port,$tmp . '/router.php'],
  [0=>['pipe','r'],1=>['file',$tmp . '/server.log','a'],2=>['file',$tmp . '/server.log','a']], $pipes);
capability_test(is_resource($process), 'stand-in process created');
register_shutdown_function(static function () use ($process, $tmp): void {
  proc_terminate($process); proc_close($process);
  foreach (glob($tmp . '/*') ?: [] as $file) unlink($file);
  rmdir($tmp);
});
$ready = false;
for ($i=0; $i<40 && !$ready; $i++) {
  $socket = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.1);
  if ($socket) { fclose($socket); $ready=true; } else usleep(50000);
}
capability_test($ready, 'stand-in listening');
define('STU_EMBER_UNVERIFIED_TUNING_ENABLED', true);
define('STU_EMBER_NUM_CTX', 200000000);
define('STU_CHAT_LIB', 1);
define('STU_EMBER_OLLAMA_URL', 'http://127.0.0.1:' . $port . '/api/chat');
define('STU_EMBER_CACHE_DIR', $tmp);
require $root . '/api/chat.php';
$GLOBALS['COREUI_AI_RUNTIME_SETTINGS'] = [];
$operator = ember_context_capabilities('fixture:latest');
capability_test(ember_num_ctx() === 200000000 && ember_num_ctx_for_model('fixture:latest') === 200000000
  && $operator['effective_tokens'] === 200000000 && $operator['effective_source'] === 'request', 'explicit optional tuning is not clamped to 64K and informs call budgets');
$local = coreui_context_runtime('fixture:latest');
capability_test($local['trained_tokens'] === 130123 && $local['configured_tokens'] === 8192
  && $local['loaded_tokens'] === 4096 && $local['effective_tokens'] === 8192, 'show and ps metadata stay separate through real HTTP');
capability_test(coreui_ai_num_ctx_normalise(130123, 'fixture:latest') === 130123
  && coreui_ai_num_ctx_normalise(130124, 'fixture:latest') === null
  && coreui_ai_num_ctx_normalise(200000000, 'fixture:huge') === 200000000, 'exact metadata choice validates without arbitrary 10M ceiling');
$providerMetadata = coreui_context_capabilities(['provider'=>'cloud','model'=>'remote',
  'show'=>['serving_context_length'=>130123,'model_info'=>['general.architecture'=>'fixture','fixture.context_length'=>200000000]]]);
capability_test($providerMetadata['effective_tokens'] === 130123 && $providerMetadata['trained_tokens'] === 200000000,
  'provider serving window remains distinct from its trained architecture');
capability_test(coreui_provider_contexts(['offered'=>130123,'bad'=>'1e6','not-offered'=>65536], ['offered','bad']) === ['offered'=>130123],
  'declarations require an offered model and an exact valid integer');
$stored = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$stored->exec('CREATE TABLE stu_user_ai_settings (user_id INTEGER PRIMARY KEY, system_prompt TEXT,
 memory_enabled INTEGER, thinking_enabled INTEGER, memory_limit INTEGER, num_predict INTEGER, temperature REAL,
 provider TEXT, model_override TEXT, num_ctx INTEGER NULL)');
$stored->exec("INSERT INTO stu_user_ai_settings VALUES (7,'',1,1,16,6500,1.0,'local','fixture:latest',130123)");
capability_test(coreui_ai_settings_load($stored, 7)['num_ctx'] === 130123, 'exact metadata choice survives persistence');
$GLOBALS['COREUI_AI_RUNTIME_SETTINGS'] = ['num_ctx'=>130123, 'context_model'=>'fixture:latest'];
capability_test(ember_profile_num_ctx('fixture:latest') === 130123 && ember_profile_num_ctx('fixture:huge') === null,
  'a selected window cannot leak to a different Core');
capability_test(!isset(ember_ollama_known_good_options('remote:latest')['num_ctx']), 'remote-host stub without cloud tag never receives num_ctx');
$GLOBALS['COREUI_AI_RUNTIME_SETTINGS'] = ['provider'=>'external','num_ctx'=>32768,
  'external'=>['model'=>'external@2026+test','base_url'=>'https://provider.example.test/v1']];
$external = ember_context_capabilities('fixture:latest');
capability_test($external['model'] === 'external@2026+test' && $external['runtime'] === 'external'
  && $external['effective_tokens'] === null && ember_context_budget_window('fixture:latest') === 4096,
  'external runtime uses its actual Core and an explicit planning assumption');
$GLOBALS['COREUI_AI_RUNTIME_SETTINGS']['external']['context_tokens'] = 200000000;
capability_test(ember_context_budget_window('fixture:latest') === 200000000
  && !isset(ember_ollama_known_good_options('fixture:latest')['num_ctx']), 'external declaration drives budgets without local tuning');
$meta = coreui_work_safe_meta(coreui_context_call_meta(ember_context_capabilities('fixture:latest'))
  + ['model'=>'extern:external@2026+test','prompt_eval_count'=>123456789]);
capability_test($meta['context_window'] === 200000000 && $meta['prompt_eval_count'] === 123456789
  && $meta['model'] === 'extern:external@2026+test' && str_starts_with($meta['context_identity'], 'external:'),
  'recorded call identity and large usage remain exact and sanitized');
$provider = ['model'=>'external@2026+test','base_url'=>'https://provider.example.test/v1'];
$snapshot = json_encode(ember_context_capabilities('fixture:latest'));
capability_test(coreui_context_snapshot_provider($snapshot, $provider)['context_tokens'] === 200000000,
  'queued provider declaration stays frozen');
try {
  coreui_context_snapshot_provider($snapshot, ['model'=>$provider['model'],'base_url'=>'https://other.example.test/v1']);
  capability_test(false, 'provider origin change must reject old context identity');
} catch (RuntimeException $e) { capability_test($e->getMessage() === 'external_job_provider_changed', 'changed provider fails closed'); }
capability_test(coreui_user_policy_ctx_choices([], ['max_num_ctx'=>65536]) === []
  && coreui_user_policy_ctx_choices([4096,8192], ['max_num_ctx'=>1024]) === [], 'account filters cannot bypass an empty/stricter operator limit');
echo "CoreAI context capabilities: exact metadata, operator bounds, provider isolation, HTTP adapter and call provenance OK\n";
