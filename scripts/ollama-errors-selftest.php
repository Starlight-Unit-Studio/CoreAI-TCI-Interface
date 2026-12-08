<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/api/ollama_errors.php';
function ollama_error_test(bool $ok, string $why): void {
  if (!$ok) { fwrite(STDERR, "Ollama error diagnostics FAIL: $why\n"); exit(1); }
}
$cases = [
  'model requires more system memory (22 GiB) than is available (4 GiB)' => 'ollama_memory',
  "unknown model architecture: 'qwen35moe'" => 'ollama_architecture',
  "unsupported model architecture 'dflash'" => 'ollama_architecture',
  'model runner has unexpectedly stopped, check server logs' => 'ollama_runner',
  'llama-server process has terminated: exit status 1' => 'ollama_runner',
  'unable to load model: /srv/PRIVATE_MODEL.gguf' => 'ollama_load',
  "tensor 'blk.0.PRIVATE.weight' not found" => 'ollama_tensor',
  'this model does not support thinking' => 'ollama_thinking',
  "model 'PRIVATE_MODEL' not found" => 'ollama_missing',
  'unclassified failure SECRET_TOKEN' => 'ollama_error',
  '' => '',
];
foreach ($cases as $message => $expected) {
  ollama_error_test(coreui_ollama_error_code($message) === $expected, 'known response category: ' . $expected);
  $body = json_encode(['error'=>$message], JSON_PRETTY_PRINT);
  ollama_error_test(coreui_ollama_error_body_code($body) === $expected, 'pretty-printed HTTP error: ' . $expected);
  $hint = coreui_ollama_error_hint($expected);
  ollama_error_test(!str_contains($hint, 'PRIVATE') && !str_contains($hint, 'SECRET'), 'fixed guidance never copies service text');
}
foreach (['<html>SECRET_TOKEN</html>', '{"error":{"message":"SECRET_TOKEN"}}', '{"message":{"content":"SECRET_TOKEN"}}'] as $body) {
  ollama_error_test(coreui_ollama_error_body_code($body) === '', 'non-Ollama envelopes are not treated as local diagnostics');
}
ollama_error_test(coreui_ollama_error_code(str_repeat('x', 16384) . ' out of memory') === 'ollama_error', 'classification input is bounded');
ollama_error_test(coreui_ollama_error_hint('SECRET_TOKEN') === '', 'unrecognized categories are never echoed');
foreach (['0.40.21','0.40.22-rc0','0.40.22+build.1'] as $value) {
  ollama_error_test(coreui_ollama_error_version_value($value) === $value, 'valid runtime version retained');
}
foreach ([null, ['version'=>'0.40.21'], 'SECRET_TOKEN', '0.40.21 /srv/PRIVATE', str_repeat('1',81)] as $value) {
  ollama_error_test(coreui_ollama_error_version_value($value) === '', 'untrusted runtime version refused');
}
require_once dirname(__DIR__) . '/api/console_work_store.php';
ollama_error_test((coreui_work_safe_meta(['ollama_version'=>'0.40.22+build.1'])['ollama_version'] ?? '') === '0.40.22+build.1'
  && !isset(coreui_work_safe_meta(['ollama_version'=>'SECRET_TOKEN'])['ollama_version']),
  'work-history storage validates runtime versions before persistence');
echo "CoreAI Ollama diagnostics: architecture, memory, load, runner, missing files, bounded parsing and private-text isolation OK\n";
