<?php
declare(strict_types=1);
// Local-only CLI, invoked by the existing worker independently of browser/research jobs.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once dirname(__DIR__) . '/api/team_bridge_dot.php';
require_once dirname(__DIR__) . '/api/db.php';
require_once dirname(__DIR__) . '/api/helpers.php';
try {
  $pdo = stu_pdo();
  coreui_team_bridge_dot_once($pdo, static function (int $uid, array $dot, string $prompt) use ($pdo): ?string {
    define('STU_CHAT_LIB', 1);
    require_once dirname(__DIR__) . '/api/chat.php';
    if (!ember_enabled()) return null;
    // Bind this turn to the account-specific TCI and its operator-selected Core.
    $core=coreui_tci_turn_core($pdo);
    // Group participants have not consented to sending their conversation to an API.
    if (coreui_provider_is_choice($core)) $core=coreui_tci_local_core($pdo);
    coreui_tci_bind($dot + ['person_name'=>'', 'turn_core'=>$core]);
    try {
      $runtime = coreui_tci_runtime_settings(coreui_ai_runtime_apply($pdo, $uid));
      $GLOBALS['COREUI_AI_RUNTIME_SETTINGS'] = $runtime;
      $model = ember_model();
      if (ember_model_is_cloud($model) || coreui_provider_is_choice($model)) return null;
      // No agent loop, skills, private memory, private instructions or tools.
      $answer = ember_call_ollama($model, coreui_team_bridge_dot_system($dot), $prompt, ember_timeout_for_model($model), ['__skills'=>'none','__suppress_fail_log'=>true], null, null, false);
    } finally { coreui_tci_bind(null); }
    return is_string($answer) ? ember_sanitize_public_reply($answer) : null;
  });
} catch (Throwable $e) { fwrite(STDERR, "Team bridge worker could not process a delivery.\n"); exit(1); }
