<?php
declare(strict_types=1);

/*
 * Per-user AI configuration for the isolated CoreAI: TCI Interface database.
 *
 * This file contains no HTTP dispatch. It is shared by user_settings.php,
 * chat.php and the administration API. All values are normalised again at
 * runtime so an old or manually modified database row cannot bypass limits.
 */

require_once __DIR__ . '/model_access.php';
// 0.9.12 (#452): the public-name check of the site icons decides whether the line under EXTERNE CORES
// may name the provider's host (coreui_ai_external_via).
require_once __DIR__ . '/site_icon_store.php';
require_once __DIR__ . '/user_policy.php';
require_once __DIR__ . '/guest_access.php';
require_once __DIR__ . '/core_tier_variants.php';
require_once __DIR__ . '/model_provider.php';
require_once __DIR__ . '/context_runtime.php';
require_once __DIR__ . '/core_context_store.php';

/** Resolve metadata before opening a profile transaction. Cloud stubs keep provider defaults. */
function coreui_ai_core_context_target(PDO $pdo, string $choice): array {
  $default = defined('STU_EMBER_MODEL') ? (string)STU_EMBER_MODEL : 'ember-coreui:latest';
  $key = coreui_core_context_key($choice, $default);
  if ($key === null) return ['key'=>null, 'choices'=>[]];
  $effective = coreui_tier_variant_effective($pdo, $choice !== '' ? $choice : $default);
  if (coreui_context_runtime($effective)['runtime'] !== 'local') return ['key'=>null, 'choices'=>[]];
  return ['key'=>$key, 'choices'=>coreui_ai_num_ctx_choices($effective)];
}

/** Revalidate remembered values against today's operator/model/account limits. */
function coreui_ai_core_context_restore(?int $tokens, array $choices, array $policy): ?int {
  if ($tokens === null || !in_array($tokens, $choices, true)) return null;
  $tokens = coreui_context_tokens(coreui_user_policy_ctx_clamp($tokens, $policy));
  return in_array($tokens, $choices, true) ? $tokens : null;
}

function coreui_ai_settings_schema_ready(PDO $pdo): bool {
  try {
    $pdo->query('SELECT user_id, thinking_enabled FROM stu_user_ai_settings LIMIT 1');
    return true;
  } catch (Throwable $e) {
    return false;
  }
}

/** 0.5.70 (#113): column num_ctx exists (migration 017). */
function coreui_ai_num_ctx_schema_ready(PDO $pdo): bool {
  static $ready = [];
  $key = spl_object_id($pdo);
  if (array_key_exists($key, $ready)) return $ready[$key];
  try {
    $pdo->query('SELECT num_ctx FROM stu_user_ai_settings LIMIT 0');
    return $ready[$key] = true;
  } catch (Throwable $e) {
    return $ready[$key] = false;
  }
}

/** 0.6.10 (P20.3b): the main languages an account can choose (migration 024). */
const COREUI_AI_LANGUAGES = ['de', 'en'];

function coreui_ai_language_schema_ready(PDO $pdo): bool {
  static $ready = [];
  $key = spl_object_id($pdo);
  if (array_key_exists($key, $ready)) return $ready[$key];
  try {
    $pdo->query('SELECT main_language FROM stu_user_ai_settings LIMIT 0');
    return $ready[$key] = true;
  } catch (Throwable $e) {
    return $ready[$key] = false;
  }
}

/** 'de' or 'en'; anything else is German. */
function coreui_ai_language_normalise($value): string {
  $value = is_string($value) ? strtolower(trim($value)) : '';
  return in_array($value, COREUI_AI_LANGUAGES, true) ? $value : 'de';
}

/** Accepted default choices; model metadata can add its exact (also larger) window. */
const COREUI_AI_NUM_CTX_STOPS = [4096, 8192, 16384, 32768, 65536, 131072, 262144, 524288,
  1048576, 2097152, 4194304, 8388608, 10485760];

function coreui_ai_num_ctx_choices(?string $model = null): array {
  $facts = $model !== null && $model !== '' ? coreui_context_capabilities(coreui_context_model_facts($model) + ['model'=>$model]) : [];
  return coreui_context_choices($facts, coreui_context_operator_limit());
}

/** A server-offered exact window, or null. No rounding, overflow or auto-maximum. */
function coreui_ai_num_ctx_normalise($value, ?string $model = null): ?int {
  $n = coreui_context_tokens($value);
  if ($n === null) return null;
  if (in_array($n, coreui_ai_num_ctx_choices(), true)) return $n;
  return $model !== null && in_array($n, coreui_ai_num_ctx_choices($model), true) ? $n : null;
}

function coreui_ai_prompt_limit(PDO $pdo): int {
  $raw = function_exists('stu_app_setting_get')
    ? (int)stu_app_setting_get($pdo, 'user_system_prompt_max_chars', '6000')
    : 6000;
  return max(500, min(12000, $raw));
}

function coreui_ai_settings_defaults(PDO $pdo): array {
  $memoryDefault = function_exists('stu_app_setting_get')
    ? stu_app_setting_get($pdo, 'memory_default_enabled', '1') !== '0'
    : true;
  $memoryLimit = defined('STU_EMBER_MEMORY_LIMIT') ? (int)STU_EMBER_MEMORY_LIMIT : 16;
  $numPredict = defined('STU_EMBER_NUM_PREDICT') ? (int)STU_EMBER_NUM_PREDICT : 6500;
  if ($numPredict < 0) $numPredict = 8192;
  $temperature = defined('STU_EMBER_TEMPERATURE') ? (float)STU_EMBER_TEMPERATURE : 1.0;

  return [
    'system_prompt' => '',
    'memory_enabled' => $memoryDefault,
    'thinking_enabled' => true,
    'memory_limit' => max(0, min(60, $memoryLimit)),
    'num_predict' => max(256, min(16384, $numPredict)),
    // NULL: keep the Core's own Modelfile window (default for every account).
    'num_ctx' => null,
    // 0.6.10: German unless the account chooses English.
    'main_language' => 'de',
    'temperature' => max(0.1, min(1.5, $temperature)),
    'provider' => 'local',
    'model_override' => '',
  ];
}

/**
 * 0.8.11: the external OpenAI-compatible adapter as the operator configured it in Admin Core
 * (api/model_provider.php). 0.8.15: with the list of offered external Cores.
 */
function coreui_ai_external_capability(PDO $pdo): array {
  $settings = [];
  foreach (['external_api_enabled'=>'0', 'external_api_label'=>COREUI_PROVIDER_LABEL_DEFAULT,
      'external_api_base_url'=>'', 'external_api_models'=>'', 'external_api_model'=>'', 'external_api_contexts'=>''] as $key => $default) {
    $settings[$key] = function_exists('stu_app_setting_get') ? (string)stu_app_setting_get($pdo, $key, $default) : $default;
  }
  $keyState = coreui_provider_key_state($pdo);
  return coreui_provider_capability($settings, coreui_provider_key($pdo) !== '', $keyState['source'], $keyState['unreadable']);
}

/**
 * 0.8.15: the external Cores this account may choose in the Core menu: none while the adapter is
 * not ready and none for guests; all for the Inhaber; for everyone else the ones the Inhaber
 * released under Admin Core > Benutzer. 'name' is the account's choice ("extern:<model>").
 */
function coreui_ai_external_cores(PDO $pdo, int $uid, ?array $capability = null): array {
  $capability = $capability ?? coreui_ai_external_capability($pdo);
  if (empty($capability['configured']) || $uid <= 0 || coreui_ai_account_is_guest($pdo, $uid)) return [];
  $out = [];
  foreach ((array)$capability['models'] as $model) {
    $name = COREUI_PROVIDER_PREFIX . $model;
    if (!coreui_model_access_allowed($pdo, $uid, $name)) continue;
    $out[] = ['name'=>$name, 'model'=>$model, 'label'=>$model, 'provider'=>(string)$capability['label']];
  }
  return $out;
}

/**
 * 0.9.12 (#452): where a chat with an external Core goes, for one line under EXTERNE CORES (pure): the
 * provider name the Inhaber gave (empty while it is the default name, which names no provider) and
 * the host of the adapter's address when it is a public name. Never an address, a port, a path or a
 * key; a private or unknown host stays unnamed.
 */
function coreui_ai_external_via(array $capability): array {
  $label = trim((string)($capability['label'] ?? ''));
  $host = strtolower(trim((string)parse_url((string)($capability['base_url'] ?? ''), PHP_URL_HOST), '[]'));
  $named = $host !== '' && filter_var($host, FILTER_VALIDATE_IP) === false ? coreui_site_icon_host($host) : null;
  return ['label' => $label === COREUI_PROVIDER_LABEL_DEFAULT ? '' : $label, 'host' => $named ?? ''];
}

/** 0.8.15: whether this account may chat with the external Core $model right now. */
/**
 * #374 (0.9.25): why an account's chosen external Core is not used this turn (pure): its API key is missing or
 * unreadable, the adapter is off or incomplete, the provider no longer offers that Core, or the account may not
 * use it. The work view names it; the turn answers with the default Core as before.
 */
function coreui_ai_external_unavailable_reason(array $capability, string $model, bool $usable): string {
  $missing = (array)($capability['missing'] ?? []);
  if (!empty($capability['enabled']) && (in_array('key', $missing, true) || in_array('key_unreadable', $missing, true))) {
    return 'provider_credentials_missing';
  }
  if (empty($capability['configured'])) return 'provider_not_ready';
  if (!coreui_provider_offered($capability, $model)) return 'core_not_offered';
  return $usable ? '' : 'core_not_released';
}

function coreui_ai_external_usable(PDO $pdo, int $uid, string $model, ?array $capability = null): bool {
  $capability = $capability ?? coreui_ai_external_capability($pdo);
  return $model !== '' && !empty($capability['configured']) && coreui_provider_offered($capability, $model)
    && $uid > 0 && !coreui_ai_account_is_guest($pdo, $uid)
    && coreui_model_access_allowed($pdo, $uid, COREUI_PROVIDER_PREFIX . $model);
}

function coreui_ai_settings_normalise(PDO $pdo, array $input): array {
  $defaults = coreui_ai_settings_defaults($pdo);
  $prompt = trim((string)($input['system_prompt'] ?? $defaults['system_prompt']));
  $promptLimit = coreui_ai_prompt_limit($pdo);
  if (function_exists('mb_substr')) {
    $prompt = mb_substr($prompt, 0, $promptLimit, 'UTF-8');
  } else {
    $prompt = substr($prompt, 0, $promptLimit);
  }
  // Keep control bytes out of the model instruction block while retaining
  // line breaks, which are useful for structured prompts.
  $prompt = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $prompt);

  $model = trim((string)($input['model_override'] ?? $defaults['model_override']));
  if (coreui_provider_is_choice($model)) {
    // 0.8.15: an external Core ("extern:<name>"); its name may hold @ and +.
    $external = coreui_provider_choice($model);
    $model = $external !== '' ? COREUI_PROVIDER_PREFIX . $external : '';
  } else {
    $model = preg_replace('~[^A-Za-z0-9._:/-]+~', '', $model);
    if (strlen((string)$model) > 160) $model = substr((string)$model, 0, 160);
    // 0.8.15: "Externe API" as Core-Pfad (0.8.11) becomes the choice of the first offered external
    // Core; the Core is now chosen in the Core menu like every other one.
    if (strtolower(trim((string)($input['provider'] ?? ''))) === 'external') {
      $first = (string)(coreui_ai_external_capability($pdo)['models'][0] ?? '');
      if ($first !== '') $model = COREUI_PROVIDER_PREFIX . $first;
    }
  }
  $provider = 'local';
  $contextModel = coreui_provider_is_choice((string)$model) ? null
    : coreui_tier_variant_effective($pdo, (string)$model ?: (defined('STU_EMBER_MODEL') ? (string)STU_EMBER_MODEL : 'ember-coreui:latest'));

  return [
    'system_prompt' => trim((string)$prompt),
    'memory_enabled' => filter_var(
      $input['memory_enabled'] ?? $defaults['memory_enabled'],
      FILTER_VALIDATE_BOOLEAN,
      FILTER_NULL_ON_FAILURE
    ) ?? (bool)$defaults['memory_enabled'],
    'thinking_enabled' => filter_var(
      $input['thinking_enabled'] ?? $defaults['thinking_enabled'],
      FILTER_VALIDATE_BOOLEAN,
      FILTER_NULL_ON_FAILURE
    ) ?? (bool)$defaults['thinking_enabled'],
    'memory_limit' => max(0, min(60, (int)($input['memory_limit'] ?? $defaults['memory_limit']))),
    'num_predict' => max(256, min(16384, (int)($input['num_predict'] ?? $defaults['num_predict']))),
    'num_ctx' => coreui_ai_num_ctx_normalise($input['num_ctx'] ?? null, $contextModel),
    'main_language' => coreui_ai_language_normalise($input['main_language'] ?? $defaults['main_language']),
    'temperature' => max(0.1, min(1.5, (float)($input['temperature'] ?? $defaults['temperature']))),
    'provider' => $provider,
    'model_override' => (string)$model,
  ];
}

function coreui_ai_settings_load(PDO $pdo, int $uid): array {
  $defaults = coreui_ai_settings_defaults($pdo);
  if ($uid <= 0 || !coreui_ai_settings_schema_ready($pdo)) return $defaults;

  try {
    $ctxColumn = coreui_ai_num_ctx_schema_ready($pdo) ? ', num_ctx' : '';
    $languageColumn = coreui_ai_language_schema_ready($pdo) ? ', main_language' : '';
    $st = $pdo->prepare(
      'SELECT system_prompt, memory_enabled, thinking_enabled, memory_limit, num_predict, temperature, provider, model_override'
      . $ctxColumn . $languageColumn . ' FROM stu_user_ai_settings WHERE user_id = ? LIMIT 1'
    );
    $st->execute([$uid]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if (!is_array($row)) return $defaults;
    return coreui_ai_settings_normalise($pdo, array_merge($defaults, $row));
  } catch (Throwable $e) {
    return $defaults;
  }
}

function coreui_ai_settings_save(PDO $pdo, int $uid, array $input): array {
  if ($uid <= 0) throw new InvalidArgumentException('invalid_user');
  if (!coreui_ai_settings_schema_ready($pdo)) {
    throw new RuntimeException('missing_schema_005');
  }

  $value = coreui_ai_settings_normalise($pdo, $input);
  $withCtx = coreui_ai_num_ctx_schema_ready($pdo);
  // A chosen window must never be dropped silently: without migration 017
  // only "Core-Standard" (NULL) can be stored.
  if (!$withCtx && $value['num_ctx'] !== null) throw new RuntimeException('missing_schema_017');
  // 0.6.10: English is never dropped silently either: without migration 024 only German can be stored.
  $withLanguage = coreui_ai_language_schema_ready($pdo);
  if (!$withLanguage && $value['main_language'] !== 'de') throw new RuntimeException('missing_schema_024');
  $remember = $withCtx && coreui_core_context_ready($pdo);
  $target = $remember ? coreui_ai_core_context_target($pdo, $value['model_override']) : ['key'=>null];
  return coreui_core_context_transaction($pdo, $uid, $remember, static function (array $current) use (
      $pdo, $uid, $value, $withCtx, $withLanguage, $remember, $target): array {
    if ($remember) coreui_core_context_seed($pdo, $uid, $current,
      defined('STU_EMBER_MODEL') ? (string)STU_EMBER_MODEL : 'ember-coreui:latest');
    $st = $pdo->prepare(
      'INSERT INTO stu_user_ai_settings '
      . '(user_id, system_prompt, memory_enabled, thinking_enabled, memory_limit, num_predict, temperature, provider, model_override'
      . ($withCtx ? ', num_ctx' : '') . ($withLanguage ? ', main_language' : '') . ', updated_at) '
      . 'VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?' . ($withCtx ? ', ?' : '') . ($withLanguage ? ', ?' : '') . ', NOW()) '
      . 'ON DUPLICATE KEY UPDATE system_prompt = VALUES(system_prompt), memory_enabled = VALUES(memory_enabled), '
      . 'thinking_enabled = VALUES(thinking_enabled), memory_limit = VALUES(memory_limit), '
      . 'num_predict = VALUES(num_predict), temperature = VALUES(temperature), '
      . 'provider = VALUES(provider), model_override = VALUES(model_override), '
      . ($withCtx ? 'num_ctx = VALUES(num_ctx), ' : '') . ($withLanguage ? 'main_language = VALUES(main_language), ' : '') . 'updated_at = NOW()'
    );
    $params = [
      $uid,
      $value['system_prompt'],
      $value['memory_enabled'] ? 1 : 0,
      $value['thinking_enabled'] ? 1 : 0,
      $value['memory_limit'],
      $value['num_predict'],
      $value['temperature'],
      $value['provider'],
      $value['model_override'] !== '' ? $value['model_override'] : null,
    ];
    if ($withCtx) $params[] = $value['num_ctx'];
    if ($withLanguage) $params[] = $value['main_language'];
    $st->execute($params);
    if ($remember) coreui_core_context_write($pdo, $uid, $target['key'], $value['num_ctx']);
    return $value;
  });
}

/**
 * 0.5.75: the chat menu changes single KI-Profil values (thinking switch,
 * Core choice). Only the given columns change; a new account row starts
 * from the defaults. Allowed: thinking_enabled, model_override.
 */
function coreui_ai_settings_patch(PDO $pdo, int $uid, array $patch): array {
  if ($uid <= 0) throw new InvalidArgumentException('invalid_user');
  $allowed = ['thinking_enabled', 'model_override'];
  if ($patch === [] || array_diff(array_keys($patch), $allowed) !== []) throw new InvalidArgumentException('invalid_patch');
  if (!coreui_ai_settings_schema_ready($pdo)) throw new RuntimeException('missing_schema_005');
  $d = coreui_ai_settings_defaults($pdo);
  $value = [
    'thinking_enabled' => array_key_exists('thinking_enabled', $patch) ? (bool)$patch['thinking_enabled'] : (bool)$d['thinking_enabled'],
    'model_override' => array_key_exists('model_override', $patch) ? trim((string)$patch['model_override']) : '',
  ];
  $withCtx = array_key_exists('model_override', $patch) && coreui_ai_num_ctx_schema_ready($pdo);
  $remember = $withCtx && coreui_core_context_ready($pdo);
  $target = $remember ? coreui_ai_core_context_target($pdo, $value['model_override']) : ['key'=>null, 'choices'=>[]];
  $policy = $remember ? coreui_user_policy_load($pdo, $uid) : [];
  return coreui_core_context_transaction($pdo, $uid, $remember, static function (array $current) use (
      $pdo, $uid, $patch, $d, $value, $withCtx, $remember, $target, $policy): array {
    $updates = implode(', ', array_map(static fn(string $c): string => "{$c} = VALUES({$c})", array_keys($patch)));
    $restored = null;
    // 0.8.15: a Core chosen in the menu ends the "Externe API" Core-Pfad of 0.8.11 for good.
    if (array_key_exists('model_override', $patch)) {
      $updates .= ", provider = 'local'";
      if ($remember) {
        $default = defined('STU_EMBER_MODEL') ? (string)STU_EMBER_MODEL : 'ember-coreui:latest';
        coreui_core_context_seed($pdo, $uid, $current, $default);
        $same = $target['key'] !== null
          && coreui_core_context_key((string)($current['model_override'] ?? ''), $default) === $target['key'];
        $saved = $same ? coreui_context_tokens($current['num_ctx'] ?? null)
          : coreui_core_context_read($pdo, $uid, $target['key']);
        $restored = coreui_ai_core_context_restore($saved, $target['choices'], $policy);
        $updates .= ', num_ctx = VALUES(num_ctx)';
      } else {
        $current = coreui_ai_settings_load($pdo, $uid);
        if ((string)$current['model_override'] !== $value['model_override'] && $withCtx) {
          $updates .= ', num_ctx = NULL';
        }
      }
    }
    $st = $pdo->prepare(
      'INSERT INTO stu_user_ai_settings '
      . '(user_id, system_prompt, memory_enabled, thinking_enabled, memory_limit, num_predict, temperature, provider, model_override'
      . ($remember ? ', num_ctx' : '') . ', updated_at) '
      . 'VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?' . ($remember ? ', ?' : '') . ', NOW()) '
      . 'ON DUPLICATE KEY UPDATE ' . $updates . ', updated_at = NOW()'
    );
    $params = [$uid, $d['system_prompt'], $d['memory_enabled'] ? 1 : 0, $value['thinking_enabled'] ? 1 : 0,
      $d['memory_limit'], $d['num_predict'], $d['temperature'], $d['provider'],
      $value['model_override'] !== '' ? $value['model_override'] : null];
    if ($remember) $params[] = $restored;
    $st->execute($params);
    return array_intersect_key($value, $patch);
  });
}

function coreui_operator_runtime_load(PDO $pdo): array {
  $defaults = [
    'web' => defined('STU_EMBER_WEB_ENABLED') ? (bool)STU_EMBER_WEB_ENABLED : true,
    'browse' => defined('STU_EMBER_BROWSE_ENABLED') ? (bool)STU_EMBER_BROWSE_ENABLED : true,
    'python' => defined('STU_EMBER_PY_ENABLED') ? (bool)STU_EMBER_PY_ENABLED : true,
    // 0.6.39 (P20.5): Mara's images.
    'image' => defined('STU_IMAGE_ENABLED') ? (bool)STU_IMAGE_ENABLED : true,
  ];
  if (!function_exists('stu_app_setting_get')) return $defaults;
  return [
    'web' => stu_app_setting_get($pdo, 'tool_web_enabled', $defaults['web'] ? '1' : '0') === '1',
    'browse' => stu_app_setting_get($pdo, 'tool_browse_enabled', $defaults['browse'] ? '1' : '0') === '1',
    'python' => stu_app_setting_get($pdo, 'tool_python_enabled', $defaults['python'] ? '1' : '0') === '1',
    'image' => stu_app_setting_get($pdo, 'tool_image_enabled', $defaults['image'] ? '1' : '0') === '1',
  ];
}

function coreui_ai_account_is_guest(PDO $pdo, int $uid): bool {
  if ($uid <= 0) return false;
  try {
    $st = $pdo->prepare('SELECT is_guest FROM stu_users WHERE id = ? LIMIT 1');
    $st->execute([$uid]);
    return (int)$st->fetchColumn() === 1;
  } catch (Throwable $e) {
    return false;
  }
}

function coreui_ai_runtime_apply(PDO $pdo, int $uid): array {
  unset($GLOBALS['COREUI_SKILLS_BLOCK']);
  $settings = coreui_ai_settings_load($pdo, $uid);
  // 0.8.15: an external Core is decided below; the local checks see the default Core.
  $externalChoice = coreui_provider_choice((string)$settings['model_override']);
  if (coreui_provider_is_choice((string)$settings['model_override'])) $settings['model_override'] = '';
  $policy = coreui_user_policy_load($pdo, $uid);
  // 0.5.85: an own window above the account's limit is cut to the limit.
  $settings['num_ctx'] = coreui_user_policy_ctx_clamp($settings['num_ctx'], $policy);
  // 0.5.79: a guest always chats with the default Core and its own window
  // (the RAM is shared; a guest must not load another Core for everyone).
  if (coreui_ai_account_is_guest($pdo, $uid)) {
    $settings['model_override'] = '';
    $settings['num_ctx'] = null;
  }
  // 0.5.83: a model outside CoreAI whose release was withdrawn falls back to
  // the default Core from the next message on.
  if (!coreui_model_access_allowed($pdo, $uid, (string)$settings['model_override'])) $settings['model_override'] = '';
  // Previously selected Generator Cores must not survive the account-scoped
  // consent migration for a user who has not personally accepted the license.
  require_once __DIR__ . '/core_generator_license.php';
  if (function_exists('coreui_core_is_generator')
      && coreui_core_is_generator((string)$settings['model_override'])
      && !coreui_generator_license_user_accepted($pdo, $uid)) {
    $settings['model_override'] = '';
  }
  // The operator's selected variant applies at turn start, including the
  // server default (empty account override), without overwriting user data.
  $configuredModel = (string)$settings['model_override'];
  if ($configuredModel === '') {
    $configuredModel = defined('STU_EMBER_MODEL') ? (string)STU_EMBER_MODEL : 'ember-coreui:latest';
  }
  $effectiveModel = coreui_tier_variant_effective($pdo, $configuredModel);
  if (!coreui_core_same($effectiveModel, $configuredModel)) {
    $settings['model_override'] = $effectiveModel;
  }
  // #113: the context window is fixed once per request, which is one run. A
  // value saved while an agent job works applies from the next job on, so a
  // running job never reloads the Core half way through.
  $fixed = $GLOBALS['COREUI_AI_NUM_CTX_FIXED'] ?? null;
  if (is_array($fixed) && (int)($fixed['uid'] ?? 0) === $uid) {
    $settings['num_ctx'] = $fixed['value'];
  } else {
    $GLOBALS['COREUI_AI_NUM_CTX_FIXED'] = ['uid'=>$uid, 'value'=>$settings['num_ctx']];
  }
  // 0.8.15: an external Core chosen in the Core menu, while the adapter offers it and the account
  // may use it (the Inhaber, or with his release; never a guest). Otherwise the account chats with
  // the default Core. Context facts and budgets follow the actual selected provider.
  $settings['external'] = null;
  $settings['provider'] = 'local';
  $settings['external_unavailable'] = '';
  if ($externalChoice !== '') {
    $capability = coreui_ai_external_capability($pdo);
    $usable = coreui_ai_external_usable($pdo, $uid, $externalChoice, $capability);
    $settings['external'] = coreui_provider_account_external($capability, $externalChoice, $usable);
    if ($settings['external'] !== null) $settings['provider'] = 'external';
    // #374 (0.9.25): why the chosen external Core cannot answer this turn (the default Core answers instead).
    else $settings['external_unavailable'] = coreui_ai_external_unavailable_reason($capability, $externalChoice, $usable);
  }
  if (is_array($fixed) && (int)($fixed['uid'] ?? 0) === $uid && isset($fixed['identity'])) {
    foreach ($fixed['identity'] as $key => $value) $settings[$key] = $value;
  } else {
    $GLOBALS['COREUI_AI_NUM_CTX_FIXED']['identity'] = array_intersect_key($settings,
      array_flip(['model_override','external','provider']));
  }
  $settings['context_model'] = (string)($settings['model_override'] ?: $configuredModel);
  $GLOBALS['COREUI_AI_RUNTIME_SETTINGS'] = $settings;
  // 0.5.85: tools the Inhaber or an Admin blocked for this account are off
  // for it, everywhere (prompt, work loop, file tasks); global off stays off.
  $GLOBALS['COREUI_OPERATOR_RUNTIME_SETTINGS'] = coreui_user_policy_tools(coreui_operator_runtime_load($pdo), $policy);
  // Guest-only feature switches are an additional upper bound. Owner-level
  // global switches and account policies can never be bypassed by guests.
  if (coreui_ai_account_is_guest($pdo, $uid)) {
    foreach (COREUI_GUEST_TOOL_NAMES as $tool) {
      if (!coreui_guest_tool_enabled($pdo, $tool)) {
        $GLOBALS['COREUI_OPERATOR_RUNTIME_SETTINGS'][$tool] = false;
      }
    }
  }
  // 0.6.85: Lockdown-Modus (Settings > Sicherheit): no web search and no research in the
  // browser for this account, so no foreign page can slip instructions to Mara.
  if (function_exists('coreui_security_lockdown') && coreui_security_lockdown($pdo, $uid)) {
    $GLOBALS['COREUI_OPERATOR_RUNTIME_SETTINGS']['web'] = false;
    $GLOBALS['COREUI_OPERATOR_RUNTIME_SETTINGS']['browse'] = false;
  }
  return $settings;
}

function coreui_ai_runtime_settings(): array {
  $value = $GLOBALS['COREUI_AI_RUNTIME_SETTINGS'] ?? [];
  if (!is_array($value)) return [];
  // 0.9.67: a turn of the person's TCI runs on the Core the owner chose for the TCIs (Admin Core), with that
  // Core's own window; the person's Core choice in Mara's chat does not apply there (api/personal_tci_store.php).
  if (function_exists('coreui_tci_current') && coreui_tci_current() !== null && function_exists('coreui_tci_runtime_settings')) {
    return coreui_tci_runtime_settings($value);
  }
  return $value;
}

/** The window the account chose for this run, null for the Core default. */
function coreui_ai_num_ctx_choice(): ?int {
  $settings = coreui_ai_runtime_settings();
  if (($settings['provider'] ?? '') === 'external') return null;
  return coreui_ai_num_ctx_normalise($settings['num_ctx'] ?? null, $settings['context_model'] ?? null);
}

function coreui_runtime_tool_enabled(string $tool, bool $fallback): bool {
  $settings = $GLOBALS['COREUI_OPERATOR_RUNTIME_SETTINGS'] ?? [];
  if (!is_array($settings) || !array_key_exists($tool, $settings)) return $fallback;
  return (bool)$settings[$tool];
}

/**
 * 0.6.10 (P20.3b): the account's main language. German is Mara's default anyway (Modelfile),
 * so only English adds a line. Mara keeps answering in the language a person writes in.
 */
function coreui_ai_language_prompt_block(): string {
  $language = coreui_ai_language_normalise(coreui_ai_runtime_settings()['main_language'] ?? 'de');
  if ($language !== 'en') return '';
  return "\n\n--- SPRACHE ---\n"
    . "Main language of this person: English. Answer in English by default. If the person writes in another "
    . "language, answer in that language. German and English are your main languages."
    . "\n--- ENDE SPRACHE ---";
}

function coreui_ai_user_prompt_block(): string {
  $settings = coreui_ai_runtime_settings();
  $language = coreui_ai_language_prompt_block();
  $prompt = trim((string)($settings['system_prompt'] ?? ''));
  if ($prompt === '') return $language;
  return $language . "\n\n--- BENUTZERKONFIGURATION (Stil und Arbeitsweise) ---\n"
    . $prompt
    . "\n--- ENDE BENUTZERKONFIGURATION ---";
}
