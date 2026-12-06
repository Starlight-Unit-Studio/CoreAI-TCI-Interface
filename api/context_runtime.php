<?php
declare(strict_types=1);
require_once __DIR__ . '/context_capabilities.php';
require_once __DIR__ . '/ollama_metadata.php';

/** Read-only metadata cached for this request, not across model changes or jobs. */
function coreui_context_model_facts(string $model): array {
  static $memo = [];
  if (!coreui_model_name_valid($model)) return ['show'=>[], 'loaded'=>null];
  $key = coreui_ollama_model_key($model);
  if (isset($memo[$key])) return $memo[$key];
  $show = coreui_ollama_read_json('show', ['model'=>$model]) ?? [];
  $ps = coreui_ollama_read_json('ps') ?? [];
  $loaded = null;
  foreach ((array)($ps['models'] ?? []) as $row) {
    if (is_array($row) && coreui_ollama_model_key((string)($row['name'] ?? $row['model'] ?? '')) === $key) {
      $loaded = $row; break;
    }
  }
  return $memo[$key] = ['show'=>$show, 'loaded'=>$loaded];
}

function coreui_context_operator_limit(): ?int {
  return defined('STU_EMBER_NUM_CTX_MAX') ? (coreui_context_tokens(STU_EMBER_NUM_CTX_MAX) ?? 0) : null;
}

/** The actual provider of this run, even while old callers pass a local placeholder model. */
function coreui_context_runtime(string $model, ?int $selected = null): array {
  $runtime = function_exists('coreui_ai_runtime_settings') ? coreui_ai_runtime_settings() : [];
  $external = is_array($runtime['external'] ?? null) ? $runtime['external'] : [];
  if (($runtime['provider'] ?? '') === 'external' && !empty($external['model'])) {
    return coreui_context_capabilities(['provider'=>'external', 'model'=>(string)$external['model'],
      'scope'=>substr(hash('sha256', (string)($external['base_url'] ?? '')), 0, 24),
      'declared'=>$external['context_tokens'] ?? null]);
  }
  $facts = coreui_context_model_facts($model);
  $cloud = preg_match('~(?:^|[:._-])cloud(?:$|[:._-])~i', $model) === 1
    || !empty($facts['show']['remote_host']) || !empty($facts['show']['remote_model']);
  // Optional operator declarations for cloud stubs without serving metadata. No guessed model table.
  $declared = defined('STU_EMBER_PROVIDER_CONTEXTS') && is_array(STU_EMBER_PROVIDER_CONTEXTS)
    ? (STU_EMBER_PROVIDER_CONTEXTS[$model] ?? null) : null;
  $fallback = defined('STU_EMBER_ASSUMED_CONTEXT') ? STU_EMBER_ASSUMED_CONTEXT : 4096;
  $caps = coreui_context_capabilities($facts + ['provider'=>$cloud ? 'cloud' : 'local', 'model'=>$model,
    'selected'=>$selected, 'declared'=>$declared, 'planning_fallback'=>$fallback]);
  if (!$cloud && $caps['effective_tokens'] === null && function_exists('ember_ollama_context_cache_file')) {
    $cached = json_decode((string)@file_get_contents(ember_ollama_context_cache_file()), true);
    $entry = is_array($cached) ? ($cached[$model] ?? null) : null;
    if (is_array($entry) && (int)($entry['at'] ?? 0) >= time() - 43200
        && ($remembered = coreui_context_tokens($entry['tokens'] ?? null)) !== null) {
      $caps['planning_tokens'] = $remembered;
      $caps['planning_source'] = 'remembered';
    }
  }
  return $caps;
}

/** Safe numeric metadata for the exact call; never include prompts, paths or credentials. */
function coreui_context_call_meta(array $caps): array {
  return ['call_model'=>$caps['runtime'] === 'external' ? 'extern:' . $caps['model'] : (string)$caps['model'],
    'context_window'=>$caps['effective_tokens'] ?? 0,
    'context_identity'=>(string)$caps['identity'], 'context_source'=>(string)($caps['effective_source'] ?? ''),
    'provider'=>(string)$caps['runtime']];
}

/** Reject stale provider identities before a queued job can use new operator credentials. */
function coreui_context_snapshot_provider(?string $json, array $provider): array {
  if ($json === null || $json === '') return $provider; // pre-migration queued jobs
  $caps = json_decode($json, true);
  $current = coreui_context_capabilities(['provider'=>'external','model'=>(string)$provider['model'],
    'scope'=>substr(hash('sha256', (string)$provider['base_url']), 0, 24)]);
  if (!is_array($caps) || ($caps['schema_version'] ?? 0) !== 1 || ($caps['identity'] ?? '') !== $current['identity']) {
    throw new RuntimeException('external_job_provider_changed');
  }
  $provider['context_tokens'] = coreui_context_tokens($caps['effective_tokens'] ?? null);
  return $provider;
}

function coreui_context_snapshots_ready(PDO $pdo): bool {
  try {
    $pdo->query('SELECT context_json FROM stu_ember_browse_jobs LIMIT 0');
    $pdo->query('SELECT context_json FROM stu_deep_research_runs LIMIT 0');
    return true;
  } catch (Throwable $e) { return false; }
}
