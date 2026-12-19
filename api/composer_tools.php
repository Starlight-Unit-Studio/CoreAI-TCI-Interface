<?php
declare(strict_types=1);
// CoreAI 0.6.43: which entries of the + menu in the input field this account may use.
//   GET -> {ok, guest, tools: {image, web, browse, task, deep}: {on, why}, planned: [...]}
// 0.8.96: task is "Im Browser erledigen" (the browser with the person's say on every change).
// 0.9.12 (#452): flow names who gets the data of the web tools (coreui_composer_data_flow).
// Same rules as Mara's work loop: guests, the switches under Betrieb and the account's own
// rules (Benutzer). Deep Research and connectors are planned (roadmap) and only announced.

define('STU_CHAT_LIB', 1);
require __DIR__ . '/chat.php';
require_once __DIR__ . '/deep_research_settings.php';

header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
  header('Allow: GET');
  stu_json(['ok' => false, 'error' => 'method_not_allowed'], 405);
}

$pdo = stu_pdo();
$uid = (int)stu_require_user_id();
if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
if (function_exists('coreui_ai_runtime_apply')) coreui_ai_runtime_apply($pdo, $uid);
$guest = function_exists('coreui_ai_account_is_guest') && coreui_ai_account_is_guest($pdo, $uid);

// 0.9.12 (#452): who gets the data of the web tools, from this installation's configuration.
// Only the provider names leave coreui_websearch_active(), never a key. 0.9.13: and the MCP
// endpoint Deep Research asks with every search, when the owner switched it on. 0.9.15: from
// api/config.local.php or, where it sets nothing, from Admin Core > Betrieb > Deep Research, the
// same values the browser worker reads at the start of a run. 0.9.16: the DuckDuckGo backup search
// of Deep Research too.
$research = coreui_deep_research_effective($pdo);
$mcp = coreui_composer_mcp_endpoint($research['STU_DEEP_RESEARCH_MCP_ENABLED'], $research['STU_DEEP_RESEARCH_MCP_URL'],
  $research['STU_DEEP_RESEARCH_MCP_READ_TOOL'], $research['STU_DEEP_RESEARCH_MCP_QUERY_FIELD'],
  ember_cfg('STU_EMBER_BROWSE_ALLOW_PRIVATE', false));
$flow = coreui_composer_data_flow(ember_web_url(), array_keys(coreui_websearch_active($pdo)), coreui_web_wikipedia_enabled(),
  coreui_composer_config_switch($research['STU_DEEP_RESEARCH_BACKUP_SEARCH'], true), $mcp);

stu_json(coreui_composer_tools_answer($guest, ember_image_allowed($uid), ember_web_enabled(), ember_browse_enabled(),
  $guest ? coreui_guest_image_quota($pdo, $uid) : null, ember_browse_task_allowed($uid), $flow));
