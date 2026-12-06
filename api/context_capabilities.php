<?php
declare(strict_types=1);

/** Pure context facts. The signed INT storage bound is not a product/model ceiling. */
function coreui_context_policy(): array {
  static $policy;
  if ($policy === null) {
    $policy = json_decode((string)file_get_contents(dirname(__DIR__) . '/config/context-windows.json'), true);
    if (!is_array($policy) || ($policy['schema_version'] ?? 0) !== 1) throw new RuntimeException('context_policy_invalid');
  }
  return $policy;
}

function coreui_context_tokens(mixed $value): ?int {
  if (is_string($value)) {
    $value = trim($value);
    if (preg_match('~^[0-9]{1,10}$~D', $value) !== 1) return null;
  } elseif (!is_int($value) && !(is_float($value) && is_finite($value) && floor($value) === $value)) return null;
  $policy = coreui_context_policy();
  if ((float)$value < $policy['min_tokens'] || (float)$value > $policy['storage_max_tokens']) return null;
  return (int)$value;
}

function coreui_context_parameter(string $parameters): ?int {
  return preg_match('~(?m)^\s*num_ctx\s+([0-9]{1,10})\s*$~', $parameters, $m) === 1
    ? coreui_context_tokens($m[1]) : null;
}

function coreui_context_trained(array $info): ?int {
  $arch = $info['general.architecture'] ?? '';
  if (!is_string($arch) || preg_match('~^[a-zA-Z0-9_]{1,64}$~D', $arch) !== 1) return null;
  return coreui_context_tokens($info[$arch . '.context_length'] ?? null);
}

/** Preserve the accepted thirteen stops; add exact verified facts and deliberate limits. */
function coreui_context_choices(array $facts = [], ?int $limit = null): array {
  $choices = coreui_context_policy()['default_choices'];
  foreach (['trained_tokens','configured_tokens','selected_tokens'] as $key) {
    $n = coreui_context_tokens($facts[$key] ?? null);
    if ($n !== null) $choices[] = $n;
  }
  if ($limit !== null) $choices[] = $limit;
  $choices = array_values(array_unique(array_filter($choices, static fn($n): bool =>
    coreui_context_tokens($n) !== null && ($limit === null || $n <= $limit))));
  sort($choices, SORT_NUMERIC);
  return $choices;
}

/** No inference, defaults or trained maximum may masquerade as an observed serving window. */
function coreui_context_capabilities(array $in): array {
  $provider = in_array($in['provider'] ?? '', ['local','cloud','external'], true) ? $in['provider'] : 'local';
  $model = (string)($in['model'] ?? '');
  $show = is_array($in['show'] ?? null) ? $in['show'] : [];
  $loaded = is_array($in['loaded'] ?? null) ? $in['loaded'] : [];
  $trained = coreui_context_trained((array)($show['model_info'] ?? []));
  $configured = $provider === 'local' ? coreui_context_parameter((string)($show['parameters'] ?? '')) : null;
  $selected = $provider === 'local' ? coreui_context_tokens($in['selected'] ?? null) : null;
  $loadedTokens = $provider === 'local' ? coreui_context_tokens($loaded['context_length'] ?? null) : null;
  $serving = coreui_context_tokens($show['serving_context_length'] ?? null);
  $declared = $provider !== 'local' ? coreui_context_tokens($in['declared'] ?? null) : null;
  $effective = null;
  $source = null;
  $candidates = $provider === 'local'
    ? ['profile'=>$selected, 'modelfile'=>$configured, 'serving'=>$serving, 'loaded'=>$loadedTokens]
    : ['owner'=>$declared, 'serving'=>$serving];
  foreach ($candidates as $key => $value) {
    if ($value !== null) { $effective = $value; $source = $key; break; }
  }
  $assumed = coreui_context_tokens($in['planning_fallback'] ?? null) ?? 4096;
  return [
    'schema_version'=>1, 'model'=>$model, 'runtime'=>$provider,
    'identity'=>$provider . ':' . (string)($in['scope'] ?? '') . ':' . $model,
    'trained_tokens'=>$trained, 'configured_tokens'=>$configured, 'selected_tokens'=>$selected,
    'loaded_tokens'=>$loadedTokens, 'effective_tokens'=>$effective, 'effective_source'=>$source,
    'planning_tokens'=>$effective ?? $assumed,
    'planning_source'=>$effective !== null ? $source : 'assumption',
  ];
}
