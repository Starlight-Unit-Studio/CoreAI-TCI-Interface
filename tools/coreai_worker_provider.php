<?php
declare(strict_types=1);

// CLI-only bridge: PHP owns provider configuration, model grants and the sealed API key.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

function coreui_worker_provider_for_job(PDO $pdo, string $kind, int $id, string $choice): array {
  $model = coreui_provider_choice($choice);
  if ($id <= 0 || $model === '' || $choice !== COREUI_PROVIDER_PREFIX . $model) {
    throw new RuntimeException('external_job_invalid');
  }
  $sql = match ($kind) {
    'browse' => "SELECT recipient_uid AS user_id, model, context_json FROM stu_ember_browse_jobs WHERE id=? AND channel='console' AND status='running'",
    'research' => "SELECT user_id, model, context_json FROM stu_deep_research_runs WHERE id=? AND status IN ('running','writing') AND cancel_requested=0",
    default => throw new RuntimeException('external_job_invalid'),
  };
  $st = $pdo->prepare($sql);
  $st->execute([$id]);
  $job = $st->fetch(PDO::FETCH_ASSOC);
  if (!is_array($job) || (string)$job['model'] !== $choice) {
    throw new RuntimeException('external_job_invalid');
  }
  $uid = (int)$job['user_id'];
  $cap = coreui_ai_external_capability($pdo);
  $provider = coreui_provider_account_external($cap, $model, coreui_ai_external_usable($pdo, $uid, $model, $cap));
  if ($provider === null) throw new RuntimeException('external_job_not_allowed');
  return coreui_context_snapshot_provider($job['context_json'] ?? null, $provider);
}

function coreui_worker_provider_lock_owned(PDO $pdo, int $owner): bool {
  if ($owner <= 0) return false;
  $st = $pdo->prepare('SELECT IS_USED_LOCK(?)');
  $st->execute([ember_lock_name('global_ollama')]);
  return (int)$st->fetchColumn() === $owner;
}

function coreui_worker_provider_infer(array $provider, array $payload, int $timeout): string {
  if (($payload['model'] ?? null) !== COREUI_PROVIDER_PREFIX . $provider['model']
      || !is_array($payload['messages'] ?? null) || $payload['messages'] === []
      || !empty($payload['stream']) || $timeout < 1 || $timeout > 1800) {
    throw new RuntimeException('external_job_invalid');
  }
  $key = coreui_provider_key();
  if ($key === '') throw new RuntimeException('external_job_not_allowed');
  // Explicit browser/research instructions remain authoritative. A report without
  // a system message needs the same persona as an external Core in the chat.
  if (!in_array('system', array_column($payload['messages'], 'role'), true)) {
    $persona = ember_mara_system_text();
    if ($persona !== '') array_unshift($payload['messages'], ['role'=>'system', 'content'=>$persona]);
  }
  $wire = coreui_provider_wire($provider, '', $payload, '');
  $ch = curl_init($wire['url']);
  if ($ch === false) throw new RuntimeException('external_provider_transport');
  try {
    curl_setopt_array($ch, [CURLOPT_POST=>true, CURLOPT_RETURNTRANSFER=>true,
      CURLOPT_HTTPHEADER=>$wire['headers'], CURLOPT_POSTFIELDS=>json_encode($wire['body'], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE),
      CURLOPT_CONNECTTIMEOUT=>10, CURLOPT_TIMEOUT=>$timeout, CURLOPT_NOSIGNAL=>true, CURLOPT_FOLLOWLOCATION=>false]);
    $raw = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $errno = curl_errno($ch);
  } finally {
    curl_close($ch);
  }
  if ($errno === CURLE_OPERATION_TIMEDOUT) throw new RuntimeException('external_provider_timeout');
  if ($code === 401 || $code === 403) throw new RuntimeException('external_provider_key_refused');
  if ($code === 429) throw new RuntimeException('external_provider_rate_limited');
  if (!is_string($raw) || $code < 200 || $code >= 300) throw new RuntimeException('external_provider_transport');
  $decoded = json_decode($wire['decode']($raw), true);
  if (!is_array($decoded) || isset($decoded['error'])) throw new RuntimeException('external_provider_response');
  $content = trim((string)($decoded['message']['content'] ?? ''));
  if ($content === '') throw new RuntimeException('external_provider_empty');
  return str_replace($key, '[key redacted]', $content);
}

if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) {
  ini_set('display_errors', '0');
  ini_set('log_errors', '0');
  try {
    define('STU_CHAT_LIB', 1);
    require_once dirname(__DIR__) . '/api/chat.php';
    $request = json_decode((string)stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
    if (!is_array($request) || !is_array($request['payload'] ?? null)) throw new RuntimeException('external_job_invalid');
    $pdo = stu_pdo();
    $provider = coreui_worker_provider_for_job($pdo, (string)($request['kind'] ?? ''),
      (int)($request['id'] ?? 0), (string)($request['payload']['model'] ?? ''));
    // The calling Python connection must own the existing global lock.
    // Never acquire a second lock here, and never run an unlocked model call.
    if (!coreui_worker_provider_lock_owned($pdo, (int)($request['lock_owner'] ?? 0))) {
      throw new RuntimeException('external_job_lock_lost');
    }
    $content = coreui_worker_provider_infer($provider, $request['payload'], (int)($request['timeout'] ?? 0));
    echo json_encode(['ok'=>true, 'content'=>$content], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
  } catch (Throwable $e) {
    // No upstream body, request, credentials or arbitrary exception text leaves PHP.
    $known = ['external_job_invalid','external_job_not_allowed','external_job_lock_lost',
      'external_provider_timeout','external_provider_key_refused','external_provider_rate_limited',
      'external_provider_transport','external_provider_response','external_provider_empty'];
    $error = in_array($e->getMessage(), $known, true) ? $e->getMessage() : 'external_worker_bridge_failed';
    echo json_encode(['ok'=>false, 'error'=>$error]);
    exit(1);
  }
}
