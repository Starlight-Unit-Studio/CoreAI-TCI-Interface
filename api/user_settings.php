<?php
declare(strict_types=1);

require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/ai_settings.php';
require_once __DIR__ . '/model_catalog.php';
require_once __DIR__ . '/core_generator_engine.php';
require_once __DIR__ . '/core_generator_license.php';
require_once __DIR__ . '/ai_context_estimate.php';
require_once __DIR__ . '/guest_access.php';
require_once __DIR__ . '/model_access.php';
require_once __DIR__ . '/general_core_controls.php';
require_once __DIR__ . '/core_tier_variants.php';

$pdo = stu_pdo();
$uid = stu_require_user_id();
$method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
// 0.5.79: guests use the server's default Core with its own window. Core and
// window are per account, but switching them loads another Core into the RAM
// that all accounts share (only one Core stays loaded), so guests cannot.
$isGuest = coreui_guest_is($pdo, (int)$uid);

if ($method === 'GET' && array_key_exists('context_model', $_GET)) {
  // #113: memory guide values for every slider stop of one installed Core.
  // Ollama may need a moment; never hold the PHP session lock meanwhile.
  if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
  $settings = coreui_ai_settings_load($pdo, $uid);
  $model = trim((string)$_GET['context_model']);
  if ($model === '') $model = (string)($settings['model_override'] ?: (defined('STU_EMBER_MODEL') ? STU_EMBER_MODEL : 'ember-coreui:latest'));
  $policy = coreui_user_policy_load($pdo, (int)$uid);
  if (coreui_provider_is_choice($model)) {
    $name = coreui_provider_choice($model);
    $external = coreui_ai_external_capability($pdo);
    if (!coreui_ai_external_usable($pdo, (int)$uid, $name, $external)) stu_json(['ok'=>false, 'error'=>'model_not_allowed'], 403);
    $caps = coreui_context_capabilities(['provider'=>'external', 'model'=>$name,
      'scope'=>substr(hash('sha256', (string)$external['base_url']), 0, 24),
      'declared'=>$external['contexts'][$name] ?? null]);
    stu_json(['ok'=>true, 'context'=>coreui_ai_context_estimate_calc(['model'=>$model, 'cloud'=>true])
      + ['capabilities'=>$caps, 'choices'=>[]]]);
  }
  $model = coreui_tier_variant_effective($pdo, $model);
  if (!coreui_model_name_valid($model)) stu_json(['ok'=>false, 'error'=>'invalid_model_name'], 400);
  $default = coreui_tier_variant_effective($pdo, defined('STU_EMBER_MODEL') ? (string)STU_EMBER_MODEL : 'ember-coreui:latest');
  if (($isGuest && !coreui_core_same($model, $default)) || !coreui_model_access_allowed($pdo, $uid, $model)) {
    stu_json(['ok'=>false, 'error'=>'model_not_allowed'], 403);
  }
  stu_json(['ok'=>true, 'context'=>coreui_ai_context_estimate($model,
    coreui_user_policy_ctx_choices(coreui_ai_num_ctx_choices($model), $policy),
    coreui_user_policy_ctx_clamp($settings['num_ctx'], $policy))]);
}

// 0.5.75: which Cores Ollama holds in memory, for the loading state in the chat.
if ($method === 'GET' && array_key_exists('core_status', $_GET)) {
  if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
  stu_json(['ok'=>true, 'loaded'=>coreui_ollama_loaded_names()]);
}

// Original FLUX license for the current signed-in account (not globally accepted).
if ($method === 'GET' && array_key_exists('core_generator_license', $_GET)) {
  require_once __DIR__ . '/core_install.php';
  $csrf = stu_csrf_token();
  if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
  try {
    stu_json(['ok'=>true, 'license'=>coreui_generator_license_user_info($pdo, (int)$uid, true), 'csrf_token'=>$csrf]);
  } catch (RuntimeException $e) {
    stu_json(['ok'=>false, 'error'=>$e->getMessage()], 503);
  }
}

// 0.5.76: chat installer for missing tiers. Every account sees what is
// missing and the progress; the hardware check and installing are for admins.
if ($method === 'GET' && (array_key_exists('core_install', $_GET) || array_key_exists('core_install_status', $_GET))) {
  require_once __DIR__ . '/core_install.php';
  $level = stu_get_permission_level($pdo);
  $csrf = stu_csrf_token();
  if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
  if (!array_key_exists('core_install', $_GET)) stu_json(['ok'=>true, 'install'=>coreui_core_install_status()]);
  $admin = $level <= COREUI_CORE_INSTALL_PERMISSION_MAX;
  try {
    $check = coreui_core_install_check(trim((string)$_GET['core_install']), $admin);
    if (($check['tier'] ?? '') === 'generator') {
      $userAccepted = coreui_generator_license_user_accepted($pdo, (int)$uid);
      $check['license_accepted'] = $userAccepted;
      $check['requires_license'] = !$userAccepted;
      foreach ($check['rows'] as &$row) {
        if (($row['key'] ?? '') !== 'license') continue;
        $row['state'] = $userAccepted ? 'ok' : 'warn';
        $row['value'] = $userAccepted ? 'Für dieses Konto akzeptiert.' : 'Lizenz bitte zustimmen';
      }
      unset($row);
    }
  } catch (RuntimeException $e) {
    stu_json(['ok'=>false, 'error'=>$e->getMessage()], 400);
  }
  stu_json(['ok'=>true, 'check'=>$check, 'can_install'=>$admin, 'install'=>coreui_core_install_status(),
    'auto'=>$admin ? coreui_core_auto_update($pdo) : null, 'csrf_token'=>$csrf]);
}

// pGen image models are managed independently of the Ollama Core tiers.
if ($method === 'GET' && array_key_exists('pgen', $_GET)) {
  require_once __DIR__ . '/core_install.php';
  require_once __DIR__ . '/pgen.php';
  stu_require_permission_at_most(COREUI_CORE_INSTALL_PERMISSION_MAX, $pdo);
  $csrf = stu_csrf_token();
  if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
  stu_json(['ok'=>true, 'pgen'=>coreui_pgen_status(null, null, $pdo, (int)$uid), 'csrf_token'=>$csrf]);
}

// 0.5.76: Cores verwalten (admins): every tier with its Cores, what an
// update would touch, the weekly switch and the last job.
if ($method === 'GET' && array_key_exists('core_manage', $_GET)) {
  require_once __DIR__ . '/core_install.php';
  stu_require_permission_at_most(COREUI_CORE_INSTALL_PERMISSION_MAX, $pdo);
  $csrf = stu_csrf_token();
  if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
  try {
    $models = coreui_ollama_models();
  } catch (RuntimeException $e) {
    stu_json(['ok'=>false, 'error'=>$e->getMessage()], 503);
  }
  $tiers = coreui_core_manage_rows($models);
  $chosen = coreui_tier_variant_map($pdo, $models);
  foreach ($tiers as &$tier) {
    if (isset($chosen[(string)($tier['tier'] ?? '')])) $tier['selected_model'] = $chosen[$tier['tier']];
    if (($tier['tier'] ?? '') === 'generator') {
      $tier['license_accepted'] = coreui_generator_license_user_accepted($pdo, (int)$uid);
    }
  }
  unset($tier);
  stu_json(['ok'=>true, 'tiers'=>$tiers, 'plan'=>coreui_core_update_plan($models),
    'auto'=>coreui_core_auto_update($pdo), 'install'=>coreui_core_install_status(), 'csrf_token'=>$csrf]);
}

// 0.6.91: One inventory for the installed-Cores tab, including TCI
// Cores, local third-party LLMs and existing cloud stubs. Admins only.
if ($method === 'GET' && array_key_exists('core_installed', $_GET)) {
  require_once __DIR__ . '/installed_cores.php';
  stu_require_permission_at_most(COREUI_CORE_INSTALL_PERMISSION_MAX, $pdo);
  $csrf = stu_csrf_token();
  if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
  try {
    $models = coreui_ollama_models();
    $default = defined('STU_EMBER_MODEL') ? (string)STU_EMBER_MODEL : 'ember-coreui:latest';
    $rows = coreui_installed_cores_rows($models, $default, coreui_core_mara_base());
  } catch (RuntimeException $e) {
    stu_json(['ok'=>false, 'error'=>'model_catalog_unavailable'], 503);
  }
  stu_json(['ok'=>true, 'cores'=>$rows, 'csrf_token'=>$csrf]);
}

// 0.5.76: Ollama Cloud account of the server (admins), like `ollama signin`.
if ($method === 'GET' && array_key_exists('core_cloud', $_GET)) {
  require_once __DIR__ . '/core_install.php';
  stu_require_permission_at_most(COREUI_CORE_INSTALL_PERMISSION_MAX, $pdo);
  if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
  stu_json(['ok'=>true, 'cloud'=>coreui_ollama_cloud_status()]);
}

// A single Core library merges official Ollama and public Hugging Face GGUFs.
// Independent upstream failures never make the other catalog unavailable.
if ($method === 'GET' && array_key_exists('core_library_search', $_GET)) {
  require_once __DIR__ . '/huggingface_library.php';
  stu_require_permission_at_most(COREUI_CORE_INSTALL_PERMISSION_MAX, $pdo);
  $csrf = stu_csrf_token();
  if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
  $query = trim((string)$_GET['core_library_search']);
  if (mb_strlen($query) > 80 || preg_match('~[\x00-\x1f\x7f]~', $query) === 1) {
    stu_json(['ok'=>false, 'error'=>'invalid_search'], 400);
  }
  $rows = [];
  $failed = [];
  foreach (['ollama', 'huggingface'] as $source) {
    try {
      $found = $source === 'ollama' ? coreui_library_search($query) : coreui_hf_search($query);
      foreach ($found as $entry) {
        $entry['source'] = $source;
        $rows[] = $entry;
      }
    } catch (Throwable $e) {
      $failed[] = $source;
    }
  }
  if (count($failed) === 2) stu_json(['ok'=>false, 'error'=>'registry_unavailable'], 503);
  if ($query === '') shuffle($rows);
  stu_json(['ok'=>true, 'models'=>$rows, 'unavailable_sources'=>$failed, 'csrf_token'=>$csrf]);
}

// Hugging Face public GGUF discovery: same Core library, same local Ollama runtime.
if ($method === 'GET' && (array_key_exists('hf_search', $_GET) || array_key_exists('hf_detail', $_GET))) {
  require_once __DIR__ . '/huggingface_library.php';
  stu_require_permission_at_most(COREUI_CORE_INSTALL_PERMISSION_MAX, $pdo);
  $csrf = stu_csrf_token();
  if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
  try {
    if (array_key_exists('hf_search', $_GET)) {
      $query = trim((string)$_GET['hf_search']);
      stu_json(['ok'=>true, 'models'=>coreui_hf_search($query), 'csrf_token'=>$csrf]);
    }
    $repo = trim((string)$_GET['hf_detail']);
    $detail = coreui_hf_detail($repo);
    try {
      $local = array_column(coreui_ollama_models(), 'name');
    } catch (RuntimeException $e) {
      $local = [];
    }
    foreach ($detail['tags'] as &$variant) {
      $variant['installed'] = false;
      foreach ($local as $installedModel) {
        if (coreui_core_same((string)$variant['name'], (string)$installedModel)) {
          $variant['installed'] = true;
          break;
        }
      }
    }
    unset($variant);
    stu_json(['ok'=>true, 'detail'=>$detail, 'csrf_token'=>$csrf]);
  } catch (RuntimeException $e) {
    $invalid = in_array($e->getMessage(), ['invalid_model_name', 'invalid_search'], true);
    $denied = $e->getMessage() === 'hf_access_required';
    stu_json(['ok'=>false, 'error'=>$e->getMessage()], $invalid ? 400 : ($denied ? 403 : 503));
  }
}

// 0.6.89: optional official Ollama registry browser, owner/admin only.
// No public registry search endpoint is assumed: the server parses Ollama's
// official HTML and never accepts a user-supplied URL or network host.
if ($method === 'GET' && (array_key_exists('ollama_search', $_GET) || array_key_exists('ollama_detail', $_GET))) {
  require_once __DIR__ . '/ollama_library.php';
  stu_require_permission_at_most(COREUI_CORE_INSTALL_PERMISSION_MAX, $pdo);
  $csrf = stu_csrf_token();
  if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
  try {
    if (array_key_exists('ollama_search', $_GET)) {
      $query = trim((string)$_GET['ollama_search']);
      stu_json(['ok'=>true, 'models'=>coreui_library_search($query), 'csrf_token'=>$csrf]);
    }
    $name = trim((string)$_GET['ollama_detail']);
    $detail = coreui_library_detail($name);
    // Installed is observed from Ollama, not inferred from the registry.
    try {
      $local = array_map(static fn(array $item): string => (string)$item['name'], coreui_ollama_models());
    } catch (RuntimeException $e) {
      $local = [];
    }
    foreach ($detail['tags'] as &$variant) {
      $variant['installed'] = false;
      foreach ($local as $installedModel) {
        if (coreui_core_same((string)$variant['name'], $installedModel)) {
          $variant['installed'] = true;
          break;
        }
      }
    }
    unset($variant);
    stu_json(['ok'=>true, 'detail'=>$detail, 'csrf_token'=>$csrf]);
  } catch (RuntimeException $e) {
    $invalid = in_array($e->getMessage(), ['invalid_model_name', 'invalid_search'], true);
    stu_json(['ok'=>false, 'error'=>$e->getMessage()], $invalid ? 400 : 503);
  }
}

if ($method === 'GET' && array_key_exists('general', $_GET)) {
  $general = coreui_general_load($pdo, (int)$uid);
  $model = coreui_general_effective_model($pdo, (int)$uid);
  $caps = coreui_general_thinking_capabilities($model);
  stu_json([
    'ok' => true, 'general' => $general, 'model' => $model,
    'core_label' => coreui_core_label($model), 'reasoning' => $caps,
    'available' => coreui_general_schema_ready($pdo),
    'auto_core_allowed' => !$isGuest,
    'csrf_token' => stu_csrf_token(),
  ]);
}

if ($method === 'GET') {
  $settings = coreui_ai_settings_load($pdo, $uid);
  // 0.5.83: a Core whose release was withdrawn no longer counts as chosen.
  if (!coreui_model_access_allowed($pdo, $uid, (string)$settings['model_override'])) $settings['model_override'] = '';
  // 0.8.15: nor does an external Core the adapter no longer offers (the account chats with the default
  // Core then); the stored choice comes back when the adapter offers it again.
  $externalChoice = coreui_provider_choice((string)$settings['model_override']);
  if (coreui_provider_is_choice((string)$settings['model_override'])
      && !coreui_ai_external_usable($pdo, (int)$uid, $externalChoice)) {
    $settings['model_override'] = '';
    $externalChoice = '';
  }
  if (coreui_core_is_generator((string)$settings['model_override']) && !coreui_generator_license_user_accepted($pdo, (int)$uid)) {
    $settings['model_override'] = '';
  }
  // Display the actual operator-configured variant of a tier.
  if ($settings['model_override'] !== '') {
    $settings['model_override'] = coreui_tier_variant_effective($pdo, (string)$settings['model_override']);
  }
  // 0.5.85: a window above the account's limit shows as the limit.
  $settings['num_ctx'] = coreui_user_policy_ctx_clamp($settings['num_ctx'], coreui_user_policy_load($pdo, (int)$uid));
  $defaultModel = defined('STU_EMBER_MODEL') ? (string)STU_EMBER_MODEL : '';
  if ($defaultModel !== '') $defaultModel = coreui_tier_variant_effective($pdo, $defaultModel);
  $payload = [
    'ok' => true,
    'settings' => $settings,
    // 0.5.76: TCI names for the chat chip.
    'default_label' => $defaultModel !== '' ? coreui_core_label($defaultModel) : '',
    'core_label' => $externalChoice !== '' ? $externalChoice : coreui_core_label((string)($settings['model_override'] ?: $defaultModel)),
    'limits' => [
      'system_prompt_chars' => coreui_ai_prompt_limit($pdo),
      'memory_limit_max' => 60,
      'num_predict_min' => 256,
      'num_predict_max' => 16384,
      'temperature_min' => 0.1,
      'temperature_max' => 1.5,
      // 0.5.85: up to the account's limit, if the Inhaber or an Admin set one.
      'num_ctx_choices' => coreui_user_policy_ctx_choices(coreui_ai_num_ctx_choices((string)($settings['model_override'] ?: $defaultModel)), coreui_user_policy_load($pdo, (int)$uid)),
      'num_ctx_available' => coreui_ai_num_ctx_schema_ready($pdo),
      // 0.6.10: the main language can be stored (migration 024).
      'language_available' => coreui_ai_language_schema_ready($pdo),
    ],
    'default_model' => $defaultModel,
    'csrf_token' => stu_csrf_token(),
    'permission_level' => stu_get_permission_level($pdo),
    'is_guest' => $isGuest,
  ];
  // 0.5.76: weekly Core update when an admin switched it on. The first page
  // load after the due date starts it in the background, for any account.
  require_once __DIR__ . '/core_install.php';
  if (!coreui_core_auto_update_due(coreui_core_auto_update($pdo), time())) stu_json($payload);
  stu_app_setting_set($pdo, 'core_update_last', (string)time());
  try {
    $lock = coreui_core_install_lock();
    $plan = $lock === false ? [] : coreui_core_update_plan(coreui_ollama_models());
  } catch (RuntimeException $e) {
    $plan = [];
  }
  if ($plan === []) {
    if (!empty($lock)) { flock($lock, LOCK_UN); fclose($lock); }
    stu_json($payload);
  }
  $state = coreui_core_update_begin($plan);
  coreui_core_job_detach($payload);
  coreui_core_job_run($lock, 'coreui_core_update_run', $state, $uid);
  exit;
}

if ($method !== 'POST') stu_json(['ok' => false, 'error' => 'method_not_allowed'], 405);
stu_require_csrf();

$body = stu_read_json_body();

if (in_array(($body['action'] ?? ''), ['pgen_select', 'pgen_install', 'pgen_prepare'], true)) {
  require_once __DIR__ . '/core_install.php';
  require_once __DIR__ . '/pgen.php';
  stu_require_permission_at_most(COREUI_CORE_INSTALL_PERMISSION_MAX, $pdo);
  $status = coreui_pgen_status(null, null, $pdo, (int)$uid);
  if ($body['action'] === 'pgen_prepare') {
    $profile = (string)($body['model'] ?? '');
    if (!coreui_pgen_valid($profile) || coreui_pgen_mode($profile) !== 'magic')
      stu_json(['ok'=>false, 'error'=>'pgen_invalid_model'], 400);
    if (!$status['license_accepted']) stu_json(['ok'=>false, 'error'=>'license_accept_required'], 403);
    if (!$status['engine_ready']) stu_json(['ok'=>false, 'error'=>'pgen_engine_unavailable'], 409);
    if (coreui_pgen_model($profile) === COREUI_PGEN_QUALITY && !$status['can_install_9b'])
      stu_json(['ok'=>false, 'error'=>'pgen_hardware_insufficient'], 409);
    // The worker downloads/verifies the appropriate background asset.
    // No encoder names or tokens are accepted from the browser.
    [$code, $result] = coreui_image_http('POST', '/pgen/prepare',
      ['model'=>coreui_pgen_model($profile)], 6);
    if ($code !== 202 || !is_array($result) || ($result['ok'] ?? false) !== true)
      stu_json(['ok'=>false, 'error'=>'pgen_magic_unavailable'], 409);
    stu_json(['ok'=>true, 'pgen'=>coreui_pgen_status(null, null, $pdo, (int)$uid)]);
  }
  if ($body['action'] === 'pgen_install') {
    if (($body['model'] ?? '') !== COREUI_PGEN_QUALITY) stu_json(['ok'=>false, 'error'=>'pgen_invalid_model'], 400);
    // Download and installation are hardware-driven. License acceptance gates selection and use.
    if (!$status['can_install_9b']) stu_json(['ok'=>false, 'error'=>'pgen_hardware_insufficient'], 409);
    if (!$status['engine_ready']) stu_json(['ok'=>false, 'error'=>'pgen_engine_unavailable'], 409);
    [$code, $result] = coreui_image_http('POST', '/pgen/install', [], 6);
    if ($code !== 202 || !is_array($result) || ($result['ok'] ?? false) !== true)
      stu_json(['ok'=>false, 'error'=>(string)($result['error'] ?? 'pgen_install_unavailable')], 409);
    stu_json(['ok'=>true, 'pgen'=>coreui_pgen_status(null, null, $pdo, (int)$uid)]);
  }
  $model = (string)($body['model'] ?? '');
  try {
    coreui_pgen_save($model, $status, (int)$uid);
    stu_json(['ok'=>true, 'pgen'=>coreui_pgen_status(null, null, $pdo, (int)$uid)]);
  } catch (InvalidArgumentException $e) {
    stu_json(['ok'=>false, 'error'=>$e->getMessage()], 400);
  } catch (RuntimeException $e) {
    stu_json(['ok'=>false, 'error'=>$e->getMessage()], 409);
  }
}

if (($body['action'] ?? '') === 'core_generator_license_accept') {
  require_once __DIR__ . '/core_install.php';
  if (($body['accepted'] ?? false) !== true) stu_json(['ok'=>false, 'error'=>'license_accept_required'], 400);
  try {
    coreui_generator_license_user_accept($pdo, (int)$uid, trim((string)($body['sha256'] ?? '')));
    // Preserve the host installer receipt for admins, but it grants NO other
    // account permission to select or use 9B.
    if (stu_get_permission_level($pdo) <= COREUI_CORE_INSTALL_PERMISSION_MAX) {
      coreui_generator_license_accept((int)$uid, trim((string)($body['sha256'] ?? '')));
    }
    // 9B weights are provisioned automatically on eligible hardware.
    // A normal account's consent must not start a privileged installation.
    stu_json(['ok'=>true, 'license'=>coreui_generator_license_user_info($pdo, (int)$uid, false)]);
  } catch (RuntimeException $e) {
    $code = $e->getMessage();
    stu_json(['ok'=>false, 'error'=>$code], $code === 'generator_license_version_changed' ? 409 : 503);
  }
}

// General switches are independent from KI-Profil persistence; a narrow
// endpoint prevents changing the user's saved Core/num_ctx accidentally.
if (($body['action'] ?? '') === 'general') {
  $settings = $body['settings'] ?? null;
  if (!is_array($settings) || array_is_list($settings)) stu_json(['ok'=>false, 'error'=>'invalid_general_fields'], 400);
  try {
    $saved = coreui_general_save($pdo, (int)$uid, $settings, $isGuest);
    stu_json(['ok'=>true, 'general'=>$saved]);
  } catch (InvalidArgumentException $e) {
    stu_json(['ok'=>false, 'error'=>$e->getMessage()], 400);
  } catch (RuntimeException $e) {
    stu_json(['ok'=>false, 'error'=>$e->getMessage()],
      $e->getMessage() === 'guest_core_locked' ? 403 : 503);
  }
}
// Only the installation operator may change the active tag behind a TCI tier.
if (($body['action'] ?? '') === 'core_tier_variant') {
  require_once __DIR__ . '/core_install.php';
  stu_require_permission_at_most(COREUI_CORE_INSTALL_PERMISSION_MAX, $pdo);
  $tier = trim((string)($body['tier'] ?? ''));
  $name = trim((string)($body['model'] ?? ''));
  try {
    $selected = coreui_tier_variant_select($pdo, $tier, $name, coreui_ollama_models());
    stu_json(['ok'=>true, 'tier'=>$tier, 'model'=>$selected]);
  } catch (InvalidArgumentException $e) {
    stu_json(['ok'=>false, 'error'=>$e->getMessage()], 400);
  } catch (RuntimeException $e) {
    $error = $e->getMessage();
    stu_json(['ok'=>false, 'error'=>$error], $error === 'model_not_installed' ? 409 : 503);
  }
}
// 0.5.75: the thinking switch lives in the chat and saves only its own value.
if (($body['action'] ?? '') === 'thinking') {
  $enabled = filter_var($body['thinking_enabled'] ?? null, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
  if ($enabled === null) stu_json(['ok'=>false, 'error'=>'invalid_thinking'], 400);
  try {
    $saved = coreui_ai_settings_patch($pdo, $uid, ['thinking_enabled'=>$enabled]);
    stu_json(['ok'=>true, 'thinking_enabled'=>$saved['thinking_enabled']]);
  } catch (RuntimeException $e) {
    stu_json(['ok'=>false, 'error'=>$e->getMessage()], 503);
  }
}
// 0.5.75: Core chosen in the chat menu. Only installed Cores are accepted;
// the answer goes out at once, then a local Core is loaded in the background.
if (($body['action'] ?? '') === 'core') {
  if ($isGuest) stu_json(['ok'=>false, 'error'=>'guest_core_locked'], 403);
  $name = trim((string)($body['model_override'] ?? ''));
  // 0.8.15: an external Core from the Core menu (EXTERNE CORES). Nothing is loaded locally; the
  // provider runs it. Only one the adapter offers, for the Inhaber or with his release.
  if ($name !== '' && coreui_provider_is_choice($name)) {
    $external = coreui_provider_choice($name);
    if ($external === '') stu_json(['ok'=>false, 'error'=>'invalid_model_name'], 400);
    $capability = coreui_ai_external_capability($pdo);
    if (empty($capability['configured']) || !coreui_provider_offered($capability, $external)) {
      stu_json(['ok'=>false, 'error'=>'external_not_available'], 409);
    }
    if (!coreui_ai_external_usable($pdo, (int)$uid, $external, $capability)) stu_json(['ok'=>false, 'error'=>'model_not_allowed'], 403);
    try {
      coreui_ai_settings_patch($pdo, $uid, ['model_override'=>COREUI_PROVIDER_PREFIX . $external]);
    } catch (RuntimeException $e) {
      stu_json(['ok'=>false, 'error'=>$e->getMessage()], 503);
    }
    // 0.8.16: the local Cores leave the RAM like on every other Core switch (after the answer is out).
    $loadedLocal = array_values(array_filter(coreui_ollama_loaded_names(),
      static fn(string $n): bool => preg_match('~(?:^|[:._-])cloud(?:$|[:._-])~i', $n) !== 1));
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
    http_response_code(200);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode(['ok'=>true, 'model_override'=>COREUI_PROVIDER_PREFIX . $external, 'model'=>COREUI_PROVIDER_PREFIX . $external,
      'label'=>$external, 'provider'=>(string)$capability['label'], 'preload'=>'external',
      'unload'=>$loadedLocal !== [] ? 'started' : 'none'], JSON_UNESCAPED_UNICODE);
    if ($loadedLocal === []) exit;
    if (function_exists('fastcgi_finish_request')) @fastcgi_finish_request();
    ignore_user_abort(true);
    @set_time_limit(180);
    if (!defined('STU_CHAT_LIB')) define('STU_CHAT_LIB', 1);
    require_once __DIR__ . '/chat.php';
    require_once __DIR__ . '/core_preload.php';
    try {
      coreui_core_unload_local();
    } catch (Throwable $e) {
      if (function_exists('stu__log_error')) stu__log_error(['type'=>'core_unload_failed', 'uid'=>$uid, 'message'=>$e->getMessage()]);
    }
    exit;
  }
  if ($name !== '') {
    // A locally installed FLUX prompt Core is not usable without the actual image engine.
    // Enforce the same readiness condition on the server, not only in the Core menu.
    if (coreui_core_is_generator($name) && !coreui_generator_license_user_accepted($pdo, (int)$uid)) {
      stu_json(['ok'=>false, 'error'=>'license_accept_required'], 403);
    }
    if (coreui_core_is_generator($name) && !coreui_generator_engine_status()['ready']) {
      stu_json(['ok'=>false, 'error'=>'generator_engine_unavailable'], 409);
    }
    if (!coreui_model_name_valid($name)) stu_json(['ok'=>false, 'error'=>'invalid_model_name'], 400);
    try {
      if (!coreui_ollama_model_exists($name)) stu_json(['ok'=>false, 'error'=>'model_not_available'], 400);
    } catch (RuntimeException $e) {
      stu_json(['ok'=>false, 'error'=>$e->getMessage()], 503);
    }
    // 0.5.83: a model outside CoreAI needs the Inhaber's release.
    if (!coreui_model_access_allowed($pdo, $uid, $name)) stu_json(['ok'=>false, 'error'=>'model_not_allowed'], 403);
    $name = coreui_tier_variant_effective($pdo, $name);
  }
  try {
    coreui_ai_settings_patch($pdo, $uid, ['model_override'=>$name]);
  } catch (RuntimeException $e) {
    stu_json(['ok'=>false, 'error'=>$e->getMessage()], 503);
  }
  $model = $name !== '' ? $name : coreui_tier_variant_effective($pdo,
    defined('STU_EMBER_MODEL') ? (string)STU_EMBER_MODEL : 'ember-coreui:latest');
  $cloud = preg_match('~(?:^|[:._-])cloud(?:$|[:._-])~i', $model) === 1;
  $loadedNow = coreui_ollama_loaded_names();
  $preload = $cloud ? 'cloud'
    : (in_array(coreui_ollama_model_key($model), $loadedNow, true) ? 'loaded' : 'started');
  // 0.5.77: other local Cores leave the RAM first, also when the chosen one is already loaded.
  $unloadOthers = !$cloud && count($loadedNow) > ($preload === 'loaded' ? 1 : 0);
  if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
  http_response_code(200);
  header('Content-Type: application/json; charset=utf-8');
  header('Cache-Control: no-store');
  echo json_encode(['ok'=>true, 'model_override'=>$name, 'model'=>$model, 'label'=>coreui_core_label($model),
    'preload'=>$preload], JSON_UNESCAPED_UNICODE);
  if ($preload !== 'started' && !$unloadOthers) exit;
  if (function_exists('fastcgi_finish_request')) @fastcgi_finish_request();
  ignore_user_abort(true);
  @set_time_limit(420);
  define('STU_CHAT_LIB', 1);
  require_once __DIR__ . '/chat.php';
  require_once __DIR__ . '/core_preload.php';
  try {
    coreui_core_preload($pdo, $uid, $model);
  } catch (Throwable $e) {
    if (function_exists('stu__log_error')) stu__log_error(['type'=>'core_preload_failed', 'uid'=>$uid, 'message'=>$e->getMessage()]);
  }
  exit;
}
// Install a verified public GGUF via the same serialized local Ollama worker.
// No browser-supplied URL, arbitrary model tag, token or Modelfile is accepted.
if (($body['action'] ?? '') === 'huggingface_library_install') {
  require_once __DIR__ . '/huggingface_library.php';
  stu_require_permission_at_most(COREUI_CORE_INSTALL_PERMISSION_MAX, $pdo);
  $model = trim((string)($body['model'] ?? ''));
  $repo = coreui_hf_model_repo($model);
  if ($repo === null) stu_json(['ok'=>false, 'error'=>'invalid_model_name'], 400);
  if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
  try {
    $detail = coreui_hf_detail($repo);
    if (!coreui_hf_install_allowed($model, $detail)) {
      stu_json(['ok'=>false, 'error'=>'hf_no_gguf'], 400);
    }
    if (coreui_ollama_model_exists($model)) stu_json(['ok'=>false, 'error'=>'already_installed'], 409);
    $lock = coreui_core_install_lock();
  } catch (RuntimeException $e) {
    $code = $e->getMessage();
    stu_json(['ok'=>false, 'error'=>$code],
      $code === 'invalid_model_name' ? 400 : ($code === 'hf_access_required' ? 403 : 503));
  }
  if ($lock === false) {
    stu_json(['ok'=>false, 'error'=>'install_running', 'install'=>coreui_core_install_status()], 409);
  }
  $state = coreui_library_begin($model);
  coreui_core_job_detach(['ok'=>true, 'install'=>['running'=>true] + array_diff_key($state, ['layers'=>true])]);
  coreui_core_job_run($lock, 'coreui_library_run', $state, $uid);
  exit;
}
// 0.6.89: install an explicitly selected local variant from Ollama's official
// model page. Uses the same install lock, detached worker and status as TCI tiers.
if (($body['action'] ?? '') === 'ollama_library_install') {
  require_once __DIR__ . '/ollama_library.php';
  stu_require_permission_at_most(COREUI_CORE_INSTALL_PERMISSION_MAX, $pdo);
  $model = trim((string)($body['model'] ?? ''));
  if (preg_match('~^([A-Za-z0-9][A-Za-z0-9._-]*(?:/[A-Za-z0-9][A-Za-z0-9._-]*)?):([A-Za-z0-9][A-Za-z0-9._-]*)$~D', $model, $m) !== 1
      || !coreui_library_name_valid($m[1] ?? '')
      || !coreui_library_tag_valid($m[2] ?? '')) {
    stu_json(['ok'=>false, 'error'=>'invalid_model_name'], 400);
  }
  if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
  try {
    $detail = coreui_library_detail($m[1]);
    if (!coreui_library_install_allowed($model, $detail)) {
      stu_json(['ok'=>false, 'error'=>'not_local_model'], 400);
    }
    if (coreui_ollama_model_exists($model)) stu_json(['ok'=>false, 'error'=>'already_installed'], 409);
    $lock = coreui_core_install_lock();
  } catch (RuntimeException $e) {
    $code = $e->getMessage();
    stu_json(['ok'=>false, 'error'=>$code], $code === 'invalid_model_name' ? 400 : 503);
  }
  if ($lock === false) {
    stu_json(['ok'=>false, 'error'=>'install_running', 'install'=>coreui_core_install_status()], 409);
  }
  $state = coreui_library_begin($model);
  coreui_core_job_detach(['ok'=>true, 'install'=>['running'=>true] + array_diff_key($state, ['layers'=>true])]);
  coreui_core_job_run($lock, 'coreui_library_run', $state, $uid);
  exit;
}
// 0.5.76: install a missing tier from the chat. Admins only, one job at a
// time; the answer goes out at once, the job reports into the status file.
if (($body['action'] ?? '') === 'core_install') {
  require_once __DIR__ . '/core_install.php';
  if (stu_get_permission_level($pdo) > COREUI_CORE_INSTALL_PERMISSION_MAX) {
    stu_json(['ok'=>false, 'error'=>'install_not_allowed'], 403);
  }
  try {
    $check = coreui_core_install_check(trim((string)($body['tier'] ?? '')));
  } catch (RuntimeException $e) {
    stu_json(['ok'=>false, 'error'=>$e->getMessage()], 400);
  }
  if ($check['installed']) stu_json(['ok'=>false, 'error'=>'already_installed'], 409);
  // License must be accepted *through the in-app modal* and persisted; a request boolean is never enough.
  if ($check['tier'] === 'generator' && !coreui_generator_license_accepted()) {
    stu_json(['ok'=>false, 'error'=>'license_accept_required', 'check'=>$check], 409);
  }
  if ($check['blocked']) stu_json(['ok'=>false, 'error'=>'install_blocked', 'check'=>$check], 409);
  // Advised against: only with a second, explicit confirmation.
  if ($check['verdict'] === 'abraten' && ($body['confirm'] ?? false) !== true) {
    stu_json(['ok'=>false, 'error'=>'install_confirm_required', 'check'=>$check], 409);
  }
  try {
    $lock = coreui_core_install_lock();
  } catch (RuntimeException $e) {
    stu_json(['ok'=>false, 'error'=>$e->getMessage()], 503);
  }
  if ($lock === false) stu_json(['ok'=>false, 'error'=>'install_running', 'install'=>coreui_core_install_status()], 409);
  $state = coreui_core_install_begin($check);
  coreui_core_job_detach(['ok'=>true, 'install'=>['running'=>true] + array_diff_key($state, ['layers'=>true])]);
  coreui_core_job_run($lock, 'coreui_core_install_run', $state, $uid);
  exit;
}
// 0.5.76: add a cloud Core (admins), only with the server's Ollama connected.
if (($body['action'] ?? '') === 'core_cloud_add') {
  require_once __DIR__ . '/core_install.php';
  stu_require_permission_at_most(COREUI_CORE_INSTALL_PERMISSION_MAX, $pdo);
  if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
  $tier = trim((string)($body['tier'] ?? ''));
  if (!isset(COREUI_CORE_CLOUD_CATALOG[$tier])) stu_json(['ok'=>false, 'error'=>'unknown_tier'], 400);
  try {
    if (coreui_ollama_model_exists(COREUI_CORE_CLOUD_CATALOG[$tier])) stu_json(['ok'=>false, 'error'=>'already_installed'], 409);
  } catch (RuntimeException $e) {
    stu_json(['ok'=>false, 'error'=>$e->getMessage()], 503);
  }
  if ((coreui_ollama_cloud_status()['account']['state'] ?? '') !== 'connected') {
    stu_json(['ok'=>false, 'error'=>'cloud_signin_required'], 409);
  }
  try {
    $lock = coreui_core_install_lock();
  } catch (RuntimeException $e) {
    stu_json(['ok'=>false, 'error'=>$e->getMessage()], 503);
  }
  if ($lock === false) stu_json(['ok'=>false, 'error'=>'install_running', 'install'=>coreui_core_install_status()], 409);
  $state = coreui_core_cloud_begin($tier);
  coreui_core_job_detach(['ok'=>true, 'install'=>['running'=>true] + array_diff_key($state, ['layers'=>true])]);
  coreui_core_job_run($lock, 'coreui_core_install_run', $state, $uid);
  exit;
}
// 0.6.91: Refresh a selected locally installed Core. Mara/TCI Cores
// use the existing tier Modelfile rebuild, third-party Ollama tags use
// /api/pull. All updates use the same installation lock and worker.
if (($body['action'] ?? '') === 'installed_core_update') {
  require_once __DIR__ . '/installed_cores.php';
  require_once __DIR__ . '/ollama_library.php';
  stu_require_permission_at_most(COREUI_CORE_INSTALL_PERMISSION_MAX, $pdo);
  $requested = trim((string)($body['model'] ?? ''));
  if (!coreui_installed_cores_name_valid($requested)) stu_json(['ok'=>false, 'error'=>'invalid_model_name'], 400);
  if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
  try {
    $models = coreui_ollama_models();
    $default = defined('STU_EMBER_MODEL') ? (string)STU_EMBER_MODEL : 'ember-coreui:latest';
    $selection = coreui_installed_cores_update_selection(
      $models, $requested, $default, coreui_core_mara_base(), coreui_core_update_plan($models));
    $lock = coreui_core_install_lock();
  } catch (RuntimeException $e) {
    $code = $e->getMessage();
    $http = $code === 'invalid_model_name' ? 400
      : ($code === 'model_not_installed' ? 404
        : ($code === 'update_not_supported' ? 409 : 503));
    stu_json(['ok'=>false, 'error'=>$code], $http);
  }
  if ($lock === false) {
    stu_json(['ok'=>false, 'error'=>'install_running', 'install'=>coreui_core_install_status()], 409);
  }
  if ($selection['kind'] === 'tci') {
    $state = coreui_core_update_begin($selection['plan']);
    stu_app_setting_set($pdo, 'core_update_last', (string)time());
    coreui_core_job_detach(['ok'=>true, 'install'=>['running'=>true]
      + array_diff_key($state, ['layers'=>true, 'plan'=>true])]);
    coreui_core_job_run($lock, 'coreui_core_update_run', $state, $uid);
  } else {
    $state = coreui_library_begin($selection['model']);
    coreui_core_job_detach(['ok'=>true, 'install'=>['running'=>true]
      + array_diff_key($state, ['layers'=>true])]);
    coreui_core_job_run($lock, 'coreui_library_run', $state, $uid);
  }
  exit;
}

// 0.6.91: Deinstall one explicitly selected installed Core. This reuses
// the existing TCI uninstall routine and its account-selection fallback.
// The standard Core and its template source are never eligible. Validation
// occurs under the shared install/update lock against a fresh Ollama list.
if (($body['action'] ?? '') === 'installed_core_uninstall') {
  require_once __DIR__ . '/installed_cores.php';
  stu_require_permission_at_most(COREUI_CORE_INSTALL_PERMISSION_MAX, $pdo);
  $requested = trim((string)($body['model'] ?? ''));
  if (!coreui_installed_cores_name_valid($requested)) stu_json(['ok'=>false, 'error'=>'invalid_model_name'], 400);
  if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
  try {
    $lock = coreui_core_install_lock();
  } catch (RuntimeException $e) {
    stu_json(['ok'=>false, 'error'=>$e->getMessage()], 503);
  }
  if ($lock === false) {
    stu_json(['ok'=>false, 'error'=>'install_running', 'install'=>coreui_core_install_status()], 409);
  }
  $problem = null;
  $result = null;
  try {
    $models = coreui_ollama_models();
    $default = defined('STU_EMBER_MODEL') ? (string)STU_EMBER_MODEL : 'ember-coreui:latest';
    $target = coreui_installed_cores_target($models, $requested, $default, coreui_core_mara_base());
    $result = coreui_core_uninstall($pdo, [$target]);
  } catch (RuntimeException $e) {
    $problem = $e->getMessage();
  } finally {
    flock($lock, LOCK_UN);
    fclose($lock);
  }
  if ($problem !== null) {
    $status = $problem === 'invalid_model_name' ? 400
      : ($problem === 'model_not_installed' ? 404
        : ($problem === 'core_protected' ? 409 : 503));
    stu_json(['ok'=>false, 'error'=>$problem], $status);
  }
  stu_json(['ok'=>$result['failed'] === [], 'error'=>$result['failed'] === [] ? null : 'uninstall_partial'] + $result,
    $result['failed'] === [] ? 200 : 502);
}

// 0.5.77: "Deinstallieren" in Cores verwalten (admins): the local Cores of a
// tier (never Mara's own Core) or its cloud Cores.
if (($body['action'] ?? '') === 'core_uninstall') {
  require_once __DIR__ . '/core_install.php';
  stu_require_permission_at_most(COREUI_CORE_INSTALL_PERMISSION_MAX, $pdo);
  if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
  $tier = trim((string)($body['tier'] ?? ''));
  if ($tier !== 'generator' && !isset(COREUI_CORE_INSTALL_CATALOG[$tier])) stu_json(['ok'=>false, 'error'=>'unknown_tier'], 400);
  try {
    $rows = array_column(coreui_core_manage_rows(coreui_ollama_models()), null, 'tier');
    $lock = coreui_core_install_lock();
  } catch (RuntimeException $e) {
    stu_json(['ok'=>false, 'error'=>$e->getMessage()], 503);
  }
  if ($lock === false) stu_json(['ok'=>false, 'error'=>'install_running', 'install'=>coreui_core_install_status()], 409);
  $targets = coreui_core_uninstall_targets($rows[$tier], ($body['cloud'] ?? false) === true);
  if ($targets === []) {
    flock($lock, LOCK_UN);
    fclose($lock);
    stu_json(['ok'=>false, 'error'=>'nothing_to_remove'], 409);
  }
  try {
    $result = coreui_core_uninstall($pdo, $targets);
  } finally {
    flock($lock, LOCK_UN);
    fclose($lock);
  }
  stu_json(['ok'=>$result['failed'] === [], 'error'=>$result['failed'] === [] ? null : 'uninstall_partial'] + $result,
    $result['failed'] === [] ? 200 : 502);
}
// 0.5.76: weekly update switch (admins).
if (($body['action'] ?? '') === 'core_auto_update') {
  require_once __DIR__ . '/core_install.php';
  stu_require_permission_at_most(COREUI_CORE_INSTALL_PERMISSION_MAX, $pdo);
  $enabled = filter_var($body['enabled'] ?? null, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
  if ($enabled === null) stu_json(['ok'=>false, 'error'=>'invalid_auto_update'], 400);
  stu_json(['ok'=>true, 'auto'=>coreui_core_auto_update_set($pdo, $enabled)]);
}
// 0.5.76: update every local tier now (admins); same lock as the installer.
// 0.5.77: with a tier, only that tier (button in its row).
if (($body['action'] ?? '') === 'core_update') {
  require_once __DIR__ . '/core_install.php';
  stu_require_permission_at_most(COREUI_CORE_INSTALL_PERMISSION_MAX, $pdo);
  if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
  $onlyTier = trim((string)($body['tier'] ?? ''));
  if ($onlyTier !== '' && $onlyTier !== 'generator' && !isset(COREUI_CORE_INSTALL_CATALOG[$onlyTier])) stu_json(['ok'=>false, 'error'=>'unknown_tier'], 400);
  try {
    $plan = array_values(array_filter(coreui_core_update_plan(coreui_ollama_models()),
      static fn(array $item): bool => $onlyTier === '' || $item['tier'] === $onlyTier));
    $lock = $plan === [] ? null : coreui_core_install_lock();
  } catch (RuntimeException $e) {
    stu_json(['ok'=>false, 'error'=>$e->getMessage()], 503);
  }
  if ($plan === []) stu_json(['ok'=>false, 'error'=>'nothing_to_update'], 409);
  if ($lock === false) stu_json(['ok'=>false, 'error'=>'install_running', 'install'=>coreui_core_install_status()], 409);
  stu_app_setting_set($pdo, 'core_update_last', (string)time());
  $state = coreui_core_update_begin($plan);
  coreui_core_job_detach(['ok'=>true, 'install'=>['running'=>true] + array_diff_key($state, ['layers'=>true, 'plan'=>true])]);
  coreui_core_job_run($lock, 'coreui_core_update_run', $state, $uid);
  exit;
}
// The KI-Profil no longer carries the switch: keep the stored value.
if (!array_key_exists('thinking_enabled', $body)) {
  $body['thinking_enabled'] = coreui_ai_settings_load($pdo, $uid)['thinking_enabled'];
}
// 0.6.10: only German or English; an unknown language is refused, not turned into German.
if (array_key_exists('main_language', $body) && !in_array($body['main_language'], COREUI_AI_LANGUAGES, true)) {
  stu_json(['ok'=>false, 'error'=>'invalid_language'], 400);
}
// A save without the language (an older page) keeps the stored one.
if (!array_key_exists('main_language', $body)) {
  $body['main_language'] = coreui_ai_settings_load($pdo, $uid)['main_language'];
}
// Exact server-offered choices, including verified model maxima; never round silently.
$contextModel = (string)($body['model_override'] ?? coreui_ai_settings_load($pdo, $uid)['model_override']);
if ($contextModel === '') $contextModel = defined('STU_EMBER_MODEL') ? (string)STU_EMBER_MODEL : 'ember-coreui:latest';
if (!coreui_provider_is_choice($contextModel)) $contextModel = coreui_tier_variant_effective($pdo, $contextModel);
$requestedCtx = $body['num_ctx'] ?? null;
if ($requestedCtx !== null && $requestedCtx !== '' && coreui_ai_num_ctx_normalise($requestedCtx, $contextModel) === null) {
  stu_json(['ok'=>false, 'error'=>'invalid_num_ctx'], 400);
}
// 0.5.85: a window above the account's limit is refused.
$normalisedCtx = coreui_ai_num_ctx_normalise($requestedCtx, $contextModel);
if ($normalisedCtx !== null && coreui_user_policy_ctx_clamp($normalisedCtx, coreui_user_policy_load($pdo, (int)$uid)) !== $normalisedCtx) {
  stu_json(['ok'=>false, 'error'=>'num_ctx_not_allowed'], 403);
}
if ($isGuest) {
  $wantsModel = trim((string)($body['model_override'] ?? '')) !== '';
  $wantsCtx = $requestedCtx !== null && $requestedCtx !== '';
  if ($wantsModel || $wantsCtx) stu_json(['ok'=>false, 'error'=>'guest_core_locked'], 403);
  $body['model_override'] = '';
  $body['num_ctx'] = null;
}
// 0.5.79: the Core is chosen in the chat menu only; the KI-Profil keeps the
// stored choice (also one Ollama no longer lists, so saving never fails on it).
$keepModel = !array_key_exists('model_override', $body);
if ($keepModel) {
  $body['model_override'] = (string)(coreui_ai_settings_load($pdo, $uid)['model_override'] ?? '');
}
try {
  $requestedModel = trim((string)($body['model_override'] ?? ''));
  if ($requestedModel !== '' && !$keepModel) {
    if (coreui_core_is_generator($requestedModel) && !coreui_generator_license_user_accepted($pdo, (int)$uid)) {
      stu_json(['ok'=>false, 'error'=>'license_accept_required'], 403);
    }
    if (coreui_core_is_generator($requestedModel) && !coreui_generator_engine_status()['ready']) {
      stu_json(['ok'=>false, 'error'=>'generator_engine_unavailable'], 409);
    }
    if (!coreui_model_name_valid($requestedModel)) {
      stu_json(['ok'=>false, 'error'=>'invalid_model_name'], 400);
    }
    if (!coreui_model_access_allowed($pdo, $uid, $requestedModel)) {
      stu_json(['ok'=>false, 'error'=>'model_not_allowed'], 403);
    }
    try {
      if (!coreui_ollama_model_exists($requestedModel)) {
        stu_json(['ok'=>false, 'error'=>'model_not_available'], 400);
      }
    } catch (RuntimeException $catalogError) {
      stu_json(['ok'=>false, 'error'=>$catalogError->getMessage()], 503);
    }
  }
  $settings = coreui_ai_settings_save($pdo, $uid, $body);
  stu_json([
    'ok' => true,
    'settings' => $settings,
  ]);
} catch (RuntimeException $e) {
  stu_json(['ok' => false, 'error' => $e->getMessage()], 503);
} catch (Throwable $e) {
  if (function_exists('stu__log_error')) {
    stu__log_error(['type' => 'user_ai_settings_save_failed', 'uid' => $uid, 'message' => $e->getMessage()]);
  }
  stu_json(['ok' => false, 'error' => 'save_failed'], 500);
}
