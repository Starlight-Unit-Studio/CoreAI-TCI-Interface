<?php
declare(strict_types=1);

/** Private bridge to the pinned CAI SDK. No user paths or shell commands are accepted. */
function coreui_content_origin_python(): string {
  $override = defined('COREUI_ORIGIN_PYTHON') ? (string)COREUI_ORIGIN_PYTHON : (string)(getenv('COREUI_ORIGIN_PYTHON') ?: '');
  if ($override !== '') return $override;
  $container = '/opt/coreai-origin/bin/python';
  return is_executable($container) ? $container : dirname(__DIR__) . '/var/origin-venv/bin/python';
}

function coreui_content_origin_dir(): string {
  return defined('COREUI_ORIGIN_IDENTITY_DIR') ? (string)COREUI_ORIGIN_IDENTITY_DIR
    : ((string)(getenv('COREUI_ORIGIN_IDENTITY_DIR') ?: '') ?: dirname(__DIR__) . '/var/content-origin');
}

function coreui_content_origin_run(string $data, string $suffix, string $action, string $kind = 'generated', array $ingredients = []): ?array {
  if ($data === '' || strlen($data) > 25 * 1024 * 1024
      || !in_array($suffix, ['.png','.jpg','.jpeg','.webp','.wav','.mp3','.mp4','.pdf','.flac','.svg','.md','.txt','.docx'], true)
      || !in_array($action, ['sign','verify'], true)) return null;
  $work = sys_get_temp_dir() . '/coreai-origin-' . bin2hex(random_bytes(12));
  if (!mkdir($work, 0700)) return null;
  $proc = null;
  $pipes = [];
  try {
    if (file_put_contents($work . '/input', $data, LOCK_EX) !== strlen($data)) return null;
    chmod($work . '/input', 0600);
    $request = ['action'=>$action,'input'=>$work . '/input','output'=>$work . '/output',
      'suffix'=>$suffix,'kind'=>$kind,'version'=>trim((string)file_get_contents(dirname(__DIR__) . '/VERSION')),
      'identity_dir'=>coreui_content_origin_dir(), 'ingredients'=>$ingredients];
    $proc = proc_open([coreui_content_origin_python(), '-I', dirname(__DIR__) . '/tools/content-origin.py'],
      [0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']], $pipes, dirname(__DIR__));
    if (!is_resource($proc)) return null;
    $payload = json_encode($request, JSON_THROW_ON_ERROR);
    if (fwrite($pipes[0], $payload) !== strlen($payload)) return null;
    fclose($pipes[0]); unset($pipes[0]);
    stream_set_blocking($pipes[1], false);
    stream_set_blocking($pipes[2], false);
    $output = '';
    $deadline = microtime(true) + 25;
    do {
      $output .= (string)stream_get_contents($pipes[1]);
      stream_get_contents($pipes[2]);
      if (strlen($output) > 16384) return null;
      $state = proc_get_status($proc);
      if (!$state['running']) break;
      usleep(10000);
    } while (microtime(true) < $deadline);
    if ($state['running'] || $state['exitcode'] !== 0) return null;
    $output .= (string)stream_get_contents($pipes[1]);
    $result = json_decode($output, true, 16, JSON_THROW_ON_ERROR);
    if (!is_array($result)) return null;
    if ($action === 'verify') return $result;
    $size = @filesize($work . '/output');
    if (empty($result['ok']) || !$size || $size > 25 * 1024 * 1024 || $size !== ($result['bytes'] ?? -1)) return null;
    $marked = file_get_contents($work . '/output');
    if (!is_string($marked) || !hash_equals((string)($result['sha256'] ?? ''), hash('sha256', $marked))) return null;
    return ['ok'=>true,'data'=>$marked];
  } catch (Throwable $e) {
    return null;
  } finally {
    if (is_resource($proc)) {
      $state = proc_get_status($proc);
      if ($state['running']) proc_terminate($proc, 9);
    }
    foreach ($pipes as $pipe) if (is_resource($pipe)) fclose($pipe);
    if (is_resource($proc)) proc_close($proc);
    @unlink($work . '/input'); @unlink($work . '/output'); @rmdir($work);
  }
}

function coreui_content_origin_mark(string $data, string $suffix, string $kind = 'generated', array $ingredients = []): string {
  $result = coreui_content_origin_run($data, $suffix, 'sign', $kind, $ingredients);
  if (empty($result['ok']) || !is_string($result['data'] ?? null)) throw new RuntimeException('content_origin_unavailable');
  return $result['data'];
}
