<?php
declare(strict_types=1);

/**
 * CoreAI 0.9.64: the personal TCI's own page (app.html?area=tci) talks to this endpoint.
 * GET  ?action=get                 the area's state and the person's TCI (or null)
 * GET  ?action=get&ensure=1        0.9.65, from the TCI's page: a ready TCI named TCI when there is none yet;
 *                                  0.9.67: with its one chat ("chat": its id, '' before the first message), after
 *                                  the once-only removal of its conversations from before 0.9.67
 * GET  ?action=activities          0.9.68: its activities, read from the real runs of its one chat
 *                                  (api/personal_tci_activities.php): items and total
 * GET  ?action=activity&id=<turn>  0.9.68: one activity with its history; 0.9.69: with the decision that waits for
 *                                  the person, if any ("decision": research plan, browser question or chat)
 * GET  ?action=approvals           0.9.69: its rights (with what the owner and the server allow), the website
 *                                  permissions that are open now and the history of the person's decisions
 *                                  (api/personal_tci_rights.php)
 * POST {"action":"save", ...}      change name, role, instructions, memory choice and (0.9.65) its pet
 * POST {"action":"pause"|"resume"} new requests refused while paused
 * POST {"action":"home_screen","on":bool}
 * POST {"action":"personality","text":"..."}   0.9.66: how it talks with the person ('' keeps the preselected one)
 * POST {"action":"set_right","tool":"...","level":"..."}   0.9.69: one right; a right taken back stops what it covers
 *                                  at once; the answer is the approvals state with "changed" and "effects"
 * POST {"action":"result_feedback","id":123,"feedback":"dismissed"}  direct private result feedback (empty clears it)
 * POST {"action":"background_edit","id":123,"goal":"...","repeat_minutes":60}   revise a manual task
 * POST {"action":"background_delete","id":123}   remove a task, retain its published chat receipts
 * POST {"action":"delete","confirm_name":"..."}   the TCI with its conversations, memories and picture
 * POST multipart action=picture, file, crop        its picture (square, like the account's own)
 * POST {"action":"picture_delete"}
 * Every POST needs the CSRF header. Guests get no TCI; the owner can switch the area off (Admin Core).
 * Every POST comes from the TCI's page, so its answer has the ready TCI too (after a deletion a new, empty one).
 */

require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/profile_store.php';
require_once __DIR__ . '/console_session_store.php';
require_once __DIR__ . '/console_project_store.php';
require_once __DIR__ . '/console_agent_runs.php';
require_once __DIR__ . '/console_work_store.php';
require_once __DIR__ . '/pets_store.php';
require_once __DIR__ . '/personal_tci_store.php';
require_once __DIR__ . '/personal_tci_activities.php';
require_once __DIR__ . '/personal_tci_background.php';
// 0.9.69: the decisions in an activity (a research plan, a browser question) and the website permissions.
require_once __DIR__ . '/deep_research_store.php';
require_once __DIR__ . '/browse_write.php';

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$pdo = stu_pdo();
$uid = (int)stu_require_user_id();
stu_enforce_maintenance($pdo, $uid);

function coreui_tci_state(PDO $pdo, int $uid, bool $ensure): array {
  $ready = coreui_tci_schema_ready($pdo);
  $guest = coreui_tci_is_guest($pdo, $uid);
  $enabled = $ready && coreui_tci_settings($pdo)['enabled'];
  $tci = $ready && !$guest ? ($ensure && $enabled ? coreui_tci_ensure($pdo, $uid) : coreui_tci_for_user($pdo, $uid)) : null;
  $reason = !$ready ? 'migration_required' : ($guest ? 'guest_not_allowed' : (!$enabled ? 'personal_tci_disabled' : ''));
  // 0.9.67: its one chat, only for its own page (that page alone may remove the earlier test conversations).
  $chat = $tci !== null && $ensure && $reason === '' ? coreui_tci_chat_prepare($pdo, $uid, $tci) : null;
  return [
    'ok' => true,
    'available' => $reason === '',
    'reason' => $reason,
    'tci' => $tci !== null ? coreui_tci_public($pdo, $tci) : null,
    'chat' => $chat !== null ? ['id' => $chat['id'], 'pending' => $chat['pending']] : null,
    'limits' => ['name_chars' => COREUI_TCI_NAME_MAX, 'role_chars' => COREUI_TCI_ROLE_MAX,
      'instructions_chars' => COREUI_TCI_INSTRUCTIONS_MAX, 'personality_chars' => COREUI_TCI_PERSONALITY_MAX, 'picture_mb' => 4],
    // 0.9.66: the presets of the personality dialog; the first is the TCI's own until the person writes another.
    'personality_presets' => coreui_tci_personality_presets(),
  ];
}

/**
 * 0.9.68: its activities, only while the area is usable and the TCI exists (coreui_tci_require), and only of its own
 * chat; the store reads nothing of another account or another conversation.
 */
function coreui_tci_activities_state(PDO $pdo, int $uid): array {
  $tci = coreui_tci_require($pdo, $uid);
  $ready = coreui_tci_activities_ready($pdo);
  $session = $ready ? coreui_tci_activity_session($pdo, $uid, $tci) : '';
  $list = $session !== '' ? coreui_tci_activities($pdo, $uid, $session) : ['items' => [], 'total' => 0];
  return ['ok' => true, 'available' => $ready, 'reason' => $ready ? '' : 'migration_required', 'tci_id' => $tci['id'],
    'items' => $list['items'], 'total' => $list['total']];
}

/**
 * 0.9.69: what the owner and the server allow per right, as Mara's chat gets it (the TCI's own rights left out), so the
 * page can say where a right does nothing on this server. Loads the chat library for its switches.
 */
function coreui_tci_server_tools(PDO $pdo, int $uid): array {
  if (!defined('STU_CHAT_LIB')) define('STU_CHAT_LIB', 1);
  require_once __DIR__ . '/chat.php';
  if (function_exists('coreui_ai_runtime_apply')) coreui_ai_runtime_apply($pdo, $uid);
  if (function_exists('coreui_personalization_load')) {
    $GLOBALS['COREUI_PERSONALIZATION_CONTEXT'] = coreui_personalization_load($pdo, $uid);
  }
  coreui_tci_bind(null);
  $web = ember_web_enabled();
  return ['web' => $web, 'browse' => ember_browse_enabled(), 'browse_write' => ember_browse_task_allowed($uid),
    'research' => $web && coreui_dr_ready($pdo), 'image' => ember_image_allowed($uid), 'python' => ember_py_enabled()];
}

/** 0.9.69: the "Freigaben" area of the profile page, also while the owner has switched the area off, so the person can still see and take back rights. */
function coreui_tci_approvals_answer(PDO $pdo, int $uid): array {
  $tci = coreui_tci_require($pdo, $uid, true);
  return coreui_tci_approvals_state($pdo, $uid, $tci, coreui_tci_server_tools($pdo, $uid));
}

try {
  if ($method === 'GET') {
    $action = strtolower(trim((string)($_GET['action'] ?? 'get')));
    if ($action === 'activities') stu_json(coreui_tci_activities_state($pdo, $uid));
    if ($action === 'background') stu_json(coreui_tci_bg_state($pdo,$uid));
    if ($action === 'workspace') stu_json(coreui_tci_workspace_state($pdo,$uid));
    if ($action === 'activity') {
      $tci = coreui_tci_require($pdo, $uid);
      $turn = (string)($_GET['id'] ?? '');
      if (!preg_match('/^[1-9][0-9]{0,18}$/D', $turn)) coreui_tci_fail('invalid_input', 422);
      $session = coreui_tci_activities_ready($pdo) ? coreui_tci_activity_session($pdo, $uid, $tci) : '';
      $activity = $session !== '' ? coreui_tci_activity($pdo, $uid, $session, (int)$turn) : null;
      if ($activity === null) coreui_tci_fail('activity_not_found', 404);
      stu_json(['ok' => true, 'tci_id' => $tci['id'], 'activity' => $activity]);
    }
    if ($action === 'approvals') stu_json(coreui_tci_approvals_answer($pdo, $uid));
    if ($action !== 'get') stu_json(['ok' => false, 'error' => 'unknown_action'], 404);
    stu_json(coreui_tci_state($pdo, $uid, (string)($_GET['ensure'] ?? '') === '1'));
  }
  if ($method !== 'POST') stu_json(['ok' => false, 'error' => 'method_not_allowed'], 405);
  stu_require_csrf();

  $contentType = strtolower((string)($_SERVER['CONTENT_TYPE'] ?? ''));
  if (str_contains($contentType, 'multipart/form-data')) {
    if (strtolower(trim((string)($_POST['action'] ?? ''))) !== 'picture') stu_json(['ok' => false, 'error' => 'unknown_action'], 404);
    coreui_tci_require($pdo, $uid);
    if (empty($_FILES['file'])) stu_json(['ok' => false, 'error' => 'no_file_uploaded'], 400);
    if ((int)($_FILES['file']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) stu_json(['ok' => false, 'error' => 'upload_failed'], 400);
    coreui_profile_store_avatar($pdo, $uid, 'tci', $_FILES['file'], $_POST['crop'] ?? null);
    stu_json(coreui_tci_state($pdo, $uid, true));
  }

  $body = stu_read_json_body();
  $action = strtolower(trim((string)($body['action'] ?? '')));
  if ($action === 'workspace_feed_auto' || $action === 'workspace_initiative') {
    if (!is_bool($body['on']??null)) coreui_tci_fail('invalid_input',422);
    if ($action==='workspace_feed_auto') coreui_tci_bg_feed_set($pdo,$uid,$body['on'],$body['repeat_minutes']??null);
    else coreui_tci_bg_set_enabled($pdo,$uid,$body['on']);
    stu_json(coreui_tci_workspace_state($pdo,$uid));
  }
  if ($action === 'workspace_proactive') {
    coreui_tci_bg_proactive_set($pdo,$uid,$body);
    stu_json(coreui_tci_workspace_state($pdo,$uid));
  }
  if ($action === 'workspace_feed_create') {
    $topic=is_string($body['topic']??null)?trim($body['topic']):'';
    $repeat=$body['repeat_minutes']??null;
    if ($topic==='' || mb_strlen($topic,'UTF-8')>1600 || !in_array($repeat,[60,1440],true)) coreui_tci_fail('invalid_input',422);
    coreui_tci_bg_create($pdo,$uid,'Feed-Thema: '.$topic,$repeat);
    stu_json(coreui_tci_bg_state($pdo,$uid));
  }
  if ($action === 'result_feedback') stu_json(coreui_tci_result_feedback($pdo,$uid,$body['id']??null,$body['feedback']??null));
  if ($action === 'workspace_goal') {
    coreui_tci_workspace_goal($pdo,$uid,$body);
    stu_json(coreui_tci_workspace_state($pdo,$uid));
  }
  if ($action === 'background_enable') {
    if (!is_bool($body['on'] ?? null)) coreui_tci_fail('invalid_input',422);
    coreui_tci_bg_set_enabled($pdo,$uid,$body['on']);
    stu_json(coreui_tci_bg_state($pdo,$uid));
  }
  if ($action === 'background_create') {
    coreui_tci_bg_create($pdo,$uid,$body['goal']??null,$body['repeat_minutes']??0);
    stu_json(coreui_tci_bg_state($pdo,$uid));
  }
  if ($action === 'background_edit') {
    if (!is_int($body['id']??null) || $body['id']<=0) coreui_tci_fail('invalid_input',422);
    coreui_tci_bg_edit($pdo,$uid,$body['id'],$body['goal']??null,$body['repeat_minutes']??null);
    stu_json(coreui_tci_bg_state($pdo,$uid));
  }
  if ($action === 'background_delete') {
    if (!is_int($body['id']??null) || $body['id']<=0) coreui_tci_fail('invalid_input',422);
    coreui_tci_bg_delete($pdo,$uid,$body['id']);
    stu_json(coreui_tci_bg_state($pdo,$uid));
  }
  if ($action === 'background_update') {
    coreui_tci_bg_update($pdo,$uid,(int)($body['id']??0),(string)($body['operation']??''));
    stu_json(coreui_tci_bg_state($pdo,$uid));
  }
  if ($action === 'save') {
    coreui_tci_save($pdo, $uid, $body);
    stu_json(coreui_tci_state($pdo, $uid, true));
  }
  if ($action === 'pause' || $action === 'resume') {
    coreui_tci_set_status($pdo, $uid, $action === 'pause' ? 'paused' : 'active');
    stu_json(coreui_tci_state($pdo, $uid, true));
  }
  if ($action === 'home_screen') {
    $on = $body['on'] ?? null;
    if (!is_bool($on)) coreui_tci_fail('invalid_input', 422);
    coreui_tci_set_home($pdo, $uid, $on);
    stu_json(coreui_tci_state($pdo, $uid, true));
  }
  if ($action === 'personality') {
    coreui_tci_set_personality($pdo, $uid, $body['text'] ?? null);
    stu_json(coreui_tci_state($pdo, $uid, true));
  }
  if ($action === 'set_right') {
    $result = coreui_tci_right_set($pdo, $uid, $body['tool'] ?? null, $body['level'] ?? null);
    stu_json(coreui_tci_approvals_answer($pdo, $uid) + $result);
  }
  if ($action === 'picture_delete') {
    coreui_tci_require($pdo, $uid);
    coreui_profile_delete_avatar($pdo, $uid, 'tci');
    stu_json(coreui_tci_state($pdo, $uid, true));
  }
  if ($action === 'delete') {
    $result = coreui_tci_delete($pdo, $uid, (string)($body['confirm_name'] ?? ''));
    stu_json(coreui_tci_state($pdo, $uid, true) + ['deleted' => $result]);
  }
  stu_json(['ok' => false, 'error' => 'unknown_action'], 404);
} catch (CoreuiTciError $e) {
  stu_json(['ok' => false, 'error' => $e->reason], $e->status);
} catch (InvalidArgumentException $e) {
  // The picture checks of the profile store (format, size, crop) name their reason.
  stu_json(['ok' => false, 'error' => $e->getMessage()], 422);
} catch (Throwable $e) {
  if (function_exists('stu__log_error')) stu__log_error(['type' => 'personal_tci_failed', 'uid' => $uid, 'error' => get_class($e)]);
  stu_json(['ok' => false, 'error' => 'personal_tci_failed'], 500);
}
