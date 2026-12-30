<?php
declare(strict_types=1);
// Local-only CLI, invoked by the existing worker independently of browser/research jobs.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once dirname(__DIR__) . '/api/team_bridge_mara.php';
require_once dirname(__DIR__) . '/api/db.php';
require_once dirname(__DIR__) . '/api/helpers.php';
try {
  $pdo = stu_pdo();
  coreui_team_bridge_mara_once($pdo, static function (int $uid, string $prompt) use ($pdo): ?string {
    define('STU_CHAT_LIB', 1);
    require_once dirname(__DIR__) . '/api/chat.php';
    if (!ember_enabled()) return null;
    // Keep this group chat local, including when the account selected an external provider elsewhere.
    $runtime = coreui_ai_runtime_apply($pdo, $uid);
    $runtime['provider'] = 'local'; $runtime['external'] = null; $runtime['external_unavailable'] = '';
    if (coreui_provider_is_choice((string)($runtime['model_override'] ?? ''))) $runtime['model_override'] = '';
    $GLOBALS['COREUI_AI_RUNTIME_SETTINGS'] = $runtime;
    $model = ember_model();
    if (ember_model_is_cloud($model)) return null;
    // Existing serial model queue and actual Mara persona; no agent loop, skills, private memory or tools.
    $answer = ember_call_ollama($model, ember_persona_system_for($model), $prompt, ember_timeout_for_model($model), ['__skills'=>'none','__suppress_fail_log'=>true], null, null, false);
    return is_string($answer) ? ember_sanitize_public_reply($answer) : null;
  });
} catch (Throwable $e) { fwrite(STDERR, "Team bridge worker could not process a delivery.\n"); exit(1); }
