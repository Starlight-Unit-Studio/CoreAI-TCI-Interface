<?php
declare(strict_types=1);

/*
 * 0.9.0 (#453): the copy of an account's data (Settings > Data controls > Export).
 *
 * coreui_account_export_build() collects what CoreAI stores about one account, section by section,
 * from the tables named in api/account_data_map.php. It never selects secrets (password and code
 * hashes, login tokens, two-factor secrets, passkey keys, push keys, saved browser cookies, password
 * manager secrets, sealed inputs) and never another person's data. What is deliberately left out is
 * listed in the file itself under "not_included", with where to get it instead (files, project
 * contents). scripts/account-data-map-selftest.php checks every table against this.
 */

require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/ai_settings.php';
require_once __DIR__ . '/console_personalization_store.php';
require_once __DIR__ . '/memory_summary_store.php';
require_once __DIR__ . '/memory_origin.php';
require_once __DIR__ . '/pets_store.php';
require_once __DIR__ . '/voice_store.php';
require_once __DIR__ . '/profile_store.php';
require_once __DIR__ . '/console_artifact_store.php';
require_once __DIR__ . '/notifications_store.php';
require_once __DIR__ . '/usage_store.php';
require_once __DIR__ . '/account_page_store.php';
require_once __DIR__ . '/auth_session_store.php';

const COREUI_ACCOUNT_EXPORT_FORMAT_VERSION = 2;

/** Rows of one query. A table an older installation does not have yet counts as empty; any other error stops the export. */
function coreui_export_rows(PDO $pdo, string $sql, array $params): array {
  try {
    $st = $pdo->prepare($sql);
    $st->execute($params);
    return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
  } catch (PDOException $e) {
    if ((string)$e->getCode() === '42S02' || str_contains($e->getMessage(), 'no such table')) return [];
    throw $e;
  }
}

function coreui_export_profile_media(PDO $pdo, int $uid): array {
  $rows = coreui_export_rows(
    $pdo,
    'SELECT slot,original_name,mime_type,file_size,width_px,height_px,stored_name,created_at '
      . 'FROM stu_coreui_profile_media WHERE user_id=? ORDER BY slot',
    [$uid]
  );
  foreach ($rows as &$row) {
    $storedName = basename((string)($row['stored_name'] ?? ''));
    unset($row['stored_name']);
    $path = coreui_profile_media_dir() . '/' . $storedName;
    $raw = $storedName !== '' && is_file($path) ? @file_get_contents($path) : false;
    $row['data_base64'] = is_string($raw) ? base64_encode($raw) : null;
    $uuid = coreui_profile_media_uuid($storedName);
    $source = $uuid !== null ? coreui_profile_source_path($uuid) : null;
    $original = $source !== null ? @file_get_contents($source['path']) : false;
    $row['source_mime_type'] = $source['mime'] ?? null;
    $row['source_data_base64'] = is_string($original) ? base64_encode($original) : null;
    $row['crop'] = $uuid !== null ? coreui_profile_crop_meta($uuid) : null;
  }
  unset($row);
  return $rows;
}

/** Yes/no facts of the security settings, never the secrets themselves (pure). */
function coreui_export_security_flags(array $row, array $pin): array {
  return [
    'advanced_security' => (int)($row['lockdown'] ?? 0) === 1,
    'advanced_security_since' => $row['advanced_at'] ?? null,
    'authenticator_app' => !empty($row['totp_enabled_at']),
    'authenticator_app_since' => $row['totp_enabled_at'] ?? null,
    'email_code' => !empty($row['email_mfa_at']),
    'email_code_since' => $row['email_mfa_at'] ?? null,
    'recovery_codes_set' => (int)($row['recovery_codes_set'] ?? 0) === 1,
    'chat_lock_pin_set' => $pin !== [],
    'chat_lock_blocked_until' => $pin['blocked_until'] ?? null,
  ];
}

/** Admin log entries about this account; who acted is another person and stays out (pure). */
function coreui_export_audit_rows(array $rows, int $uid): array {
  $out = [];
  foreach ($rows as $row) {
    $self = (int)($row['actor_user_id'] ?? 0) === $uid;
    $detail = null;
    if (isset($row['detail_json']) && is_string($row['detail_json']) && $row['detail_json'] !== '') {
      $decoded = json_decode($row['detail_json'], true);
      $detail = is_array($decoded) ? $decoded : null;
    }
    $out[] = [
      'action' => (string)($row['action_name'] ?? ''),
      'by' => $self ? 'you' : 'an administrator',
      'detail' => $detail,
      'created_at' => $row['created_at'] ?? null,
    ];
  }
  return $out;
}

/** What the copy leaves out on purpose, and where to get it instead. */
function coreui_account_export_not_included(): array {
  return [
    ['what' => 'Password hash, sign-in tokens, two-factor secret, recovery codes, e-mail and reset codes, passkey keys, chat lock PIN',
      'why' => 'Security secrets; they would let someone sign in as you. Their existence and dates are under "security".'],
    ['what' => 'Push keys and endpoints of your browsers', 'why' => 'Delivery secrets; the browsers are listed under "notifications".'],
    ['what' => 'Cookies of saved browser sign-ins, password manager secrets and addresses, values you typed into a paused browser task',
      'why' => 'Sealed secrets; the sites, labels and dates are under "browser".'],
    ['what' => 'Mara\'s internal thinking before an answer',
      'why' => 'Internal working text of the Core, not part of the answer; the messages and answers themselves are under "conversation_messages".'],
    ['what' => 'Uploaded files, images and the files Mara made',
      'why' => 'Too large for this file; download them in Settings > Storage. Their names, sizes and dates are listed here.'],
    ['what' => 'Contents and history of project files',
      'why' => 'Too large for this file; download each project as a ZIP (or the ZIP with its versions) in the project\'s files. Paths, sizes, versions and commit messages are listed here.'],
    ['what' => 'Output of project commands and background processes',
      'why' => 'Kept only for the last runs; the commands, results and times are listed here.'],
    ['what' => 'Screenshots of Mara\'s browser', 'why' => 'Kept only while the task is shown; the steps and results are listed here.'],
    ['what' => 'Excerpts of web pages and the working notes of a deep research',
      'why' => 'Copies of other people\'s pages; the report and its sources are listed here.'],
    ['what' => 'Checksums Mara uses to verify a task', 'why' => 'Internal proofs without content; the task, its steps and results are listed here.'],
    ['what' => 'Actions you took as an administrator on other accounts', 'why' => 'Data about other people.'],
  ];
}

/** The whole copy of one account (no output, no logging). Throws on a database error. */
function coreui_account_export_build(PDO $pdo, int $uid): array {
  $accountRows = coreui_export_rows(
    $pdo,
    'SELECT username,is_guest,permission_level,banned_until,banned_reason,created_at,password_changed_at,last_login_at '
      . 'FROM stu_users WHERE id=? LIMIT 1',
    [$uid]
  );
  if (!$accountRows) throw new RuntimeException('account_not_found');
  require_once __DIR__ . '/guest_retention.php';
  if (coreui_guest_retention_ready($pdo)) {
    $st = $pdo->prepare('SELECT guest_last_active_ts FROM stu_users WHERE id=? LIMIT 1');
    $st->execute([$uid]);
    $accountRows[0]['guest_last_active_ts'] = (int)$st->fetchColumn();
  }

  // 0.9.64 (migration 075): which conversations belong to the account's personal TCI.
  try {
    $tciColumn = $pdo->query('SELECT personal_tci_id FROM stu_console_sessions LIMIT 0') !== false ? ',personal_tci_id' : '';
  } catch (Throwable) {
    $tciColumn = '';
  }
  // 0.9.65 (migration 076): the personal TCI's own pet.
  try {
    $tciPetColumn = $pdo->query('SELECT pet FROM stu_personal_tcis LIMIT 0') !== false ? 'pet,' : '';
  } catch (Throwable) {
    $tciPetColumn = '';
  }
  // 0.9.66 (migration 077): the personal TCI's own personality.
  try {
    $tciPersonalityColumn = $pdo->query('SELECT personality FROM stu_personal_tcis LIMIT 0') !== false ? 'personality,' : '';
  } catch (Throwable) {
    $tciPersonalityColumn = '';
  }
  $sessions = coreui_export_rows(
    $pdo,
    'SELECT id,title,project_id,branch_source_id,since_id,last_message_id,last_read_message_id,created_at,updated_at,archived_at,pinned_at,locked_at'
      . $tciColumn . ' FROM stu_console_sessions WHERE user_id=? ORDER BY created_at,id',
    [$uid]
  );
  $messages = coreui_export_rows(
    $pdo,
    "SELECT id,session_id,character_id,character_name,message,file_uuid,reply_to_id,created_at,deleted_at "
      . "FROM stu_chat_messages WHERE channel='console' AND user_id=? ORDER BY id",
    [$uid]
  );
  // thinking_content is deliberately never selected or exported.
  $artifactMap = coreui_console_artifact_map($pdo, $uid, array_column($messages, 'id'));
  foreach ($messages as &$message) $message['artifacts'] = $artifactMap[(int)$message['id']] ?? [];
  unset($message);

  $security = coreui_export_rows($pdo,
    "SELECT lockdown,advanced_at,totp_enabled_at,email_mfa_at,(COALESCE(recovery_codes,'')<>'') AS recovery_codes_set "
      . 'FROM stu_user_security WHERE user_id=? LIMIT 1', [$uid]);
  $pin = coreui_export_rows($pdo, 'SELECT blocked_until FROM stu_console_chat_lock_pins WHERE user_id=? LIMIT 1', [$uid]);

  return [
    'format' => 'ember-coreui-account-export',
    'format_version' => COREUI_ACCOUNT_EXPORT_FORMAT_VERSION,
    'coreui_version' => trim((string)@file_get_contents(dirname(__DIR__) . '/VERSION')),
    'generated_at' => gmdate('c'),
    'public_base_url' => defined('STU_PUBLIC_BASE_URL') ? (string)STU_PUBLIC_BASE_URL : '',
    'account' => $accountRows[0],
    'pending_file_erasure' => coreui_export_rows($pdo,
      'SELECT id,requested_at,attempts,next_attempt_ts,last_error FROM stu_account_file_erasures WHERE subject_id=? ORDER BY requested_at,id',[$uid]),
    'profile' => coreui_profile_load($pdo, $uid),
    'profile_media' => coreui_export_profile_media($pdo, $uid),
    // 0.9.64: the account's personal TCI (its picture is in profile_media, slot 'tci'; its memories in memories).
    // 0.9.65: with its pet (migration 076), when that column is there; 0.9.66: and its personality (077).
    'personal_tci' => coreui_export_rows($pdo,
      'SELECT id,name,role,instructions,status,home_screen,read_account_memories,'
        . $tciPetColumn . $tciPersonalityColumn . 'created_at,updated_at '
        . 'FROM stu_personal_tcis WHERE user_id=? ORDER BY id', [$uid]),
    // 0.9.69: what it may do and the person's decisions for it (migration 079; empty before it).
    'personal_tci_rights' => coreui_export_rows($pdo,
      'SELECT tci_id,tool,level,updated_at FROM stu_personal_tci_rights WHERE user_id=? ORDER BY tci_id,tool', [$uid]),
    'personal_tci_approvals' => coreui_export_rows($pdo,
      'SELECT id,tci_id,kind,subject,decision,detail,turn_id,created_at FROM stu_personal_tci_approvals WHERE user_id=? ORDER BY id', [$uid]),
    'personal_tci_background_prefs' => coreui_export_rows($pdo,
      'SELECT tci_id,enabled,auto_feed_enabled,cursor_message_id,last_review_at,proactive_enabled,proactive_public_web,proactive_start,proactive_end,proactive_timezone,proactive_taboos,last_proactive_at,initiative_threads_json,updated_at FROM stu_personal_tci_background_prefs WHERE user_id=? ORDER BY tci_id', [$uid]),
    // Internal tool plans, evidence and fencing tokens are not part of the export.
    'personal_tci_goals' => coreui_export_rows($pdo,
      'SELECT id,tci_id,title,note,category,completed,created_at,updated_at FROM stu_personal_tci_goals WHERE user_id=? ORDER BY id', [$uid]),
    'personal_tci_updates' => coreui_export_rows($pdo,
      'SELECT i.message_id,i.tci_id,i.session_id,i.kind,i.title,i.sources_json,i.initiative_evidence_json,i.action_kind,i.feedback,i.feedback_at FROM stu_personal_tci_updates i JOIN stu_chat_messages m ON m.id=i.message_id AND m.user_id=i.user_id AND m.deleted_at IS NULL WHERE i.user_id=? ORDER BY i.message_id', [$uid]),
    'personal_tci_background_tasks' => coreui_export_rows($pdo,
      'SELECT id,tci_id,session_id,origin,source_message_id,goal,status,priority,attempts,result_message_id,error_code,repeat_minutes,next_run_at,created_at,updated_at FROM stu_personal_tci_background_tasks WHERE user_id=? ORDER BY id', [$uid]),
    'ai_settings' => coreui_ai_settings_load($pdo, $uid),
    'core_context_preferences' => coreui_export_rows($pdo,
      'SELECT core_name,num_ctx,updated_at FROM stu_user_core_contexts WHERE user_id=? ORDER BY core_name', [$uid]),
    'personalization' => coreui_personalization_load($pdo,(int)$uid),
    // 0.7.0: Mara's overview of the memories (Settings > Personalisierung > Erinnerungszusammenfassung).
    'memory_summary' => coreui_memory_summary_export($pdo, (int)$uid),
    // 0.7.1: own pets (Settings > Pets), without the sprite files.
    'pets' => coreui_pet_own($pdo, (int)$uid),
    // 0.7.14: Settings > Stimme (voices, language of Stimmsequenzen, dictation, read aloud). Recordings stay on the device.
    'voice' => coreui_voice_prefs($pdo, (int)$uid) + ['auto_read' => coreui_voice_auto_read($pdo, (int)$uid)],
    // 0.9.0: the own words for dictation (Settings > Voice > Vocabulary).
    'voice_vocabulary' => coreui_export_rows($pdo,
      'SELECT vocabulary,updated_at FROM stu_user_voice_settings WHERE user_id=?', [$uid]),
    // 0.9.0: Settings > General, the limits and Cores an Inhaber or Admin set for the account (not who set them).
    'general_settings' => coreui_export_rows($pdo,
      'SELECT auto_higher_core,thinking_level,updated_at FROM stu_user_general_settings WHERE user_id=?', [$uid]),
    'account_limits' => coreui_export_rows($pdo,
      'SELECT tool_web,tool_browse,tool_python,tool_image,daily_messages,max_num_ctx,storage_mb,plan,updated_at '
        . 'FROM stu_user_policies WHERE user_id=?', [$uid]),
    'model_access' => coreui_export_rows($pdo,
      'SELECT model_name,created_at FROM stu_user_model_access WHERE user_id=? ORDER BY model_name', [$uid]),
    'characters' => coreui_export_rows(
      $pdo,
      'SELECT id,name,world_id,portrait_index,portrait_path,gender,created_at FROM stu_characters WHERE user_id=? ORDER BY created_at,id',
      [$uid]
    ),
    'memories' => coreui_export_rows(
      $pdo,
      "SELECT id,fact,relevance,scope,character_id,created_at,updated_at,last_used_at"
        . (coreui_memory_origin_ready($pdo) ? ',source_kind,source_session_id' : '') . ' FROM ember_memories '
        . "WHERE (scope='user' AND user_id=?) OR (scope='character' AND character_id IN "
        . "(SELECT id FROM stu_characters WHERE user_id=?)) OR (scope='character' AND user_id=? AND character_id LIKE 'tci!_%' ESCAPE '!') ORDER BY id",
      [$uid, $uid, $uid]
    ),
    'knowledge_sources' => coreui_export_rows(
      $pdo,
      'SELECT uuid,project_id,title,original_name,mime_type,file_size,char_count,chunk_count,status,error_message,created_at,updated_at '
        . 'FROM stu_user_knowledge_sources WHERE user_id=? ORDER BY created_at,uuid',
      [$uid]
    ),
    'knowledge_chunks' => coreui_export_rows(
      $pdo,
      'SELECT source_uuid,title,chunk_no,chunk_text,created_at FROM stu_user_knowledge_chunks '
        . 'WHERE user_id=? ORDER BY source_uuid,chunk_no',
      [$uid]
    ),
    'conversation_sessions' => $sessions,
    'conversation_messages' => $messages,
    'message_feedback' => coreui_export_rows(
      $pdo,
      "SELECT r.message_id,r.emoji,r.created_at FROM stu_chat_reactions r "
        . "JOIN stu_chat_messages m ON m.id=r.message_id AND m.user_id=r.user_id "
        . "WHERE r.user_id=? AND r.channel='console' "
        . 'ORDER BY r.message_id,r.created_at',
      [$uid]
    ),
    // 0.9.0: thumbs up or down on Mara's answers and what became of them.
    'answer_ratings' => coreui_export_rows($pdo,
      'SELECT session_id,message_id,rating,status,response_message_id,created_at,finished_at '
        . 'FROM stu_console_feedback_events WHERE user_id=? ORDER BY id', [$uid]),
    'message_generations' => coreui_export_rows(
      $pdo,
      'SELECT trigger_message_id,source_response_id,mode,status,response_message_id,error_code,created_at,started_at,finished_at '
        . 'FROM stu_console_generation_requests WHERE user_id=? ORDER BY created_at,id',
      [$uid]
    ),
    'message_revisions' => coreui_export_rows(
      $pdo,
      'SELECT message_id,revision_no,previous_message,revised_message,superseded_message_count,created_at '
        . 'FROM stu_console_message_revisions WHERE user_id=? ORDER BY created_at,id',
      [$uid]
    ),
    'message_attachments' => coreui_export_rows(
      $pdo,
      'SELECT a.message_id,a.media_uuid,a.position,a.created_at FROM stu_console_message_attachments a '
        . 'JOIN stu_chat_messages m ON m.id=a.message_id AND m.user_id=a.user_id '
        . "WHERE a.user_id=? AND m.channel='console' ORDER BY a.message_id,a.position",
      [$uid]
    ),
    'attachment_metadata' => coreui_export_rows(
      $pdo,
      'SELECT uuid,kind,orig_name,mime_type,file_size,created_at FROM stu_console_media WHERE user_id=? ORDER BY id',
      [$uid]
    ),
    // 0.9.0: the files Mara made (metadata; the files themselves in Settings > Storage) and the ones deleted since.
    'generated_files' => coreui_export_rows($pdo,
      'SELECT id,session_id,message_id,producer,orig_name,mime_type,file_size,sha256,partial,created_at '
        . 'FROM stu_console_artifacts WHERE user_id=? ORDER BY created_at,id', [$uid]),
    'deleted_generated_files' => coreui_export_rows($pdo,
      'SELECT artifact_id,session_id,message_id,orig_name,mime_type,file_size,reason,created_at,deleted_at '
        . 'FROM stu_console_artifact_tombstones WHERE user_id=? ORDER BY deleted_at', [$uid]),
    'file_favorites' => coreui_export_rows($pdo,
      'SELECT item_key,created_at FROM stu_user_file_favorites WHERE user_id=? ORDER BY created_at', [$uid]),
    // 0.9.0: projects and the hidden workspaces of chats (metadata; contents as ZIP in the project).
    'projects' => [
      'projects' => coreui_export_rows($pdo,
        'SELECT id,name,description,workspace_session_id,context_mode,instructions_md,pinned_at,created_at '
          . 'FROM stu_console_projects WHERE user_id=? ORDER BY created_at,id', [$uid]),
      'files' => coreui_export_rows($pdo,
        'SELECT project_id,path,size_bytes,sha256,revision,created_at,updated_at '
          . 'FROM stu_console_project_files WHERE user_id=? ORDER BY project_id,path', [$uid]),
      'file_versions' => coreui_export_rows($pdo,
        'SELECT project_id,path,revision,size_bytes,sha256,source,session_id,message_id,created_at '
          . 'FROM stu_console_project_file_revisions WHERE user_id=? ORDER BY project_id,path,revision', [$uid]),
      'branches' => coreui_export_rows($pdo,
        'SELECT id,project_id,name,created_at,updated_at FROM stu_console_project_branches WHERE user_id=? ORDER BY project_id,id', [$uid]),
      'commits' => coreui_export_rows($pdo,
        'SELECT id,project_id,branch_id,parent_id,merge_parent_id,message,author,files_count,bytes,created_at '
          . 'FROM stu_console_project_commits WHERE user_id=? ORDER BY project_id,id', [$uid]),
      'plans' => coreui_export_rows($pdo,
        'SELECT id,session_id,version,title,markdown,created_at FROM stu_console_project_plans WHERE user_id=? ORDER BY created_at,id', [$uid]),
      'command_runs' => coreui_export_rows($pdo,
        'SELECT project_id,session_id,command,status,exit_code,error,duration_ms,files_count,created_at,finished_at '
          . 'FROM stu_console_project_runs WHERE user_id=? ORDER BY id', [$uid]),
      'processes' => coreui_export_rows($pdo,
        'SELECT project_id,command,port,status,exit_code,error,created_at,started_at,finished_at '
          . 'FROM stu_console_project_procs WHERE user_id=? ORDER BY id', [$uid]),
      'environments' => coreui_export_rows($pdo,
        'SELECT project_id,mode,state,size_bytes,created_at,last_used_at,paused_at FROM stu_console_project_envs WHERE user_id=?', [$uid]),
    ],
    // 0.9.0: own skills, the built-in ones switched on or off, shared ones turned off, skills chosen for a chat.
    'skills' => [
      'builtin_choices' => coreui_export_rows($pdo,
        'SELECT skill_id,enabled FROM stu_user_skills WHERE user_id=? ORDER BY skill_id', [$uid]),
      'own' => coreui_export_rows($pdo,
        'SELECT id,slug,title,description,body,triggers,requires_tools,project_id,enabled,shared,priority,revision,created_at,updated_at '
          . 'FROM stu_skill_packages WHERE user_id=? ORDER BY created_at,id', [$uid]),
      'own_files' => coreui_export_rows($pdo,
        'SELECT f.skill_id,f.path,f.kind,f.content,f.size_bytes,f.updated_at FROM stu_skill_package_files f '
          . 'JOIN stu_skill_packages p ON p.id=f.skill_id WHERE p.user_id=? ORDER BY f.skill_id,f.path', [$uid]),
      'versions' => coreui_export_rows($pdo,
        'SELECT r.skill_id,r.rev,r.kind,r.note,r.created_at FROM stu_skill_revisions r '
          . 'JOIN stu_skill_packages p ON p.id=r.skill_id WHERE p.user_id=? ORDER BY r.skill_id,r.rev', [$uid]),
      'shared_turned_off' => coreui_export_rows($pdo,
        'SELECT skill_id,created_at FROM stu_skill_package_optouts WHERE user_id=? ORDER BY created_at', [$uid]),
      'chat_choices' => coreui_export_rows($pdo,
        'SELECT session_id,ref,position,created_at FROM stu_console_session_skills WHERE user_id=? ORDER BY session_id,position', [$uid]),
    ],
    // 0.9.0: deep research: the question, the plan, the report and its sources.
    'deep_research' => [
      'runs' => coreui_export_rows($pdo,
        'SELECT id,session_id,status,query,title,plan_json,report_md,searches,citations,error,created_at,started_at,finished_at '
          . 'FROM stu_deep_research_runs WHERE user_id=? ORDER BY id', [$uid]),
      'sources' => coreui_export_rows($pdo,
        'SELECT s.run_id,s.n,s.url,s.title,s.domain,s.cited FROM stu_deep_research_sources s '
          . 'JOIN stu_deep_research_runs r ON r.id=s.run_id WHERE r.user_id=? ORDER BY s.run_id,s.n', [$uid]),
    ],
    // 0.9.0: Mara's browser and Python: the tasks, steps and results; saved sign-ins and password managers without secrets.
    'browser' => [
      'tasks' => coreui_export_rows($pdo,
        'SELECT id,session_id,status,goal,start_url,write_scope,result,error,created_at,started_at,finished_at '
          . 'FROM stu_ember_browse_jobs WHERE recipient_uid=? ORDER BY id', [$uid]),
      'steps' => coreui_export_rows($pdo,
        'SELECT s.job_id,s.text,s.created_at FROM stu_ember_browse_steps s '
          . 'JOIN stu_ember_browse_jobs j ON j.id=s.job_id WHERE j.recipient_uid=? ORDER BY s.job_id,s.id', [$uid]),
      'changes_asked' => coreui_export_rows($pdo,
        'SELECT job_id,kind,origin,action,label,page,fields_json,status,reason,asked_at,decided_at,finished_at '
          . 'FROM stu_ember_browse_writes WHERE user_id=? ORDER BY id', [$uid]),
      'change_log' => coreui_export_rows($pdo,
        'SELECT job_id,origin,event,detail,created_at FROM stu_ember_browse_write_log WHERE user_id=? ORDER BY id', [$uid]),
      'saved_sign_ins' => coreui_export_rows($pdo,
        'SELECT site,account_label,active,domains,cookie_count,expires_at,created_at,updated_at,last_used_at '
          . 'FROM stu_ember_browse_sessions WHERE user_id=? ORDER BY id', [$uid]),
      'password_managers' => coreui_export_rows($pdo,
        'SELECT provider,label,last_status,created_at,last_used_at FROM stu_ember_browse_pwm WHERE user_id=? ORDER BY id', [$uid]),
    ],
    'python_runs' => coreui_export_rows($pdo,
      'SELECT id,session_id,status,code,stdout,stderr,exit_code,error,duration_ms,created_at,finished_at '
        . 'FROM stu_ember_py_jobs WHERE recipient_uid=? ORDER BY id', [$uid]),
    // 0.9.0: the work Mara did on a turn (steps shown under an answer, task records).
    'work' => [
      'runs' => coreui_export_rows($pdo,
        'SELECT run_id,session_id,turn_id,status,error_code,created_at,finished_at FROM stu_console_agent_runs WHERE user_id=? ORDER BY created_at', [$uid]),
      'steps' => coreui_export_rows($pdo,
        'SELECT session_id,turn_id,kind,state,title,details_json,created_at FROM stu_console_work_events WHERE user_id=? ORDER BY id', [$uid]),
      'tasks' => coreui_export_rows($pdo,
        'SELECT run_id,session_id,turn_id,task_kind,status,phase,last_step,last_error_code,requirements_json,created_at,updated_at,finished_at '
          . 'FROM stu_console_task_journal WHERE user_id=? ORDER BY created_at', [$uid]),
      'task_goals' => coreui_export_rows($pdo,
        'SELECT run_id,session_id,turn_id,manifest_json,created_at FROM stu_console_task_goals WHERE user_id=? ORDER BY created_at', [$uid]),
      'task_steps' => coreui_export_rows($pdo,
        'SELECT run_id,session_id,step_no,tool_name,state,proof_kind,created_at,updated_at FROM stu_console_task_actions WHERE user_id=? ORDER BY id', [$uid]),
    ],
    'login_sessions' => coreui_auth_session_list($pdo, $uid),
    // 0.9.0: security settings as yes/no and dates, passkeys by name, the security log, password reset requests.
    'security' => [
      'settings' => coreui_export_security_flags($security[0] ?? [], $pin[0] ?? []),
      'sign_ins' => coreui_export_rows($pdo,
        'SELECT device_label,user_agent,created_at,last_seen_at,expires_at,revoked_at,revoked_reason '
          . 'FROM stu_auth_sessions WHERE user_id=? ORDER BY id', [$uid]),
      'passkeys' => coreui_export_rows($pdo,
        'SELECT label,rp_id,created_at,last_used_at FROM stu_passkeys WHERE user_id=? ORDER BY id', [$uid]),
      'events' => coreui_export_rows($pdo,
        'SELECT kind,device_label,detail,created_at FROM stu_security_events WHERE user_id=? ORDER BY id', [$uid]),
      'password_resets' => coreui_export_rows($pdo,
        'SELECT created_at,last_sent_at,expires_at,used_at,attempts,ip,user_agent FROM stu_password_resets WHERE user_id=? ORDER BY id', [$uid]),
      'account_log' => coreui_export_audit_rows(coreui_export_rows($pdo,
        "SELECT actor_user_id,action_name,detail_json,created_at FROM stu_admin_audit "
          . "WHERE target_type IN ('user','account') AND target_id=? ORDER BY id", [(string)$uid]), $uid),
      'licence_acceptances' => coreui_export_rows($pdo,
        'SELECT license_sha256,accepted_at FROM stu_coreui_pgen_user_licenses WHERE user_id=?', [$uid]),
    ],
    // 0.6.81: the chosen channels and the browsers with Push (names only, no endpoint or keys).
    'notifications' => ['prefs' => coreui_notify_prefs($pdo, $uid), 'push_devices' => coreui_push_devices($pdo, $uid)],
    // 0.6.84: tokens per day, Core and thinking level, counted for Settings > Profil (numbers only).
    'usage_daily' => coreui_usage_ready($pdo) ? coreui_export_rows($pdo,
      'SELECT day,model,thinking,calls,prompt_tokens,output_tokens FROM stu_usage_daily WHERE user_id=? ORDER BY day,model,thinking', [$uid]) : [],
    // 0.6.86: Settings > Konto: the @handle and the plan an Inhaber or Admin chose.
    'account_page' => ['username' => coreui_username_get($pdo, $uid), 'plan' => coreui_plan_get($pdo, $uid)],
    // 0.9.52: the account's team bridge: its participants, threads, messages, confirmations and log.
    'team_bridge' => [
      'participants' => coreui_export_rows($pdo,
        'SELECT id,COALESCE(dot_name,alias) AS alias,kind,transport,role,is_test,enabled,created_at,disabled_at,personal_tci_id FROM stu_team_bridge_agents WHERE user_id=? ORDER BY id', [$uid]),
      'threads' => coreui_export_rows($pdo,
        'SELECT id,subject,state,created_by_agent,created_at,updated_at,closed_at FROM stu_team_bridge_threads WHERE user_id=? ORDER BY id', [$uid]),
      'members' => coreui_export_rows($pdo,
        'SELECT thread_id,agent_id,permission,joined_at FROM stu_team_bridge_members WHERE user_id=? ORDER BY thread_id,agent_id', [$uid]),
      'messages' => coreui_export_rows($pdo,
        'SELECT id,thread_id,sender_id,body,request_id,reply_to_id,created_at FROM stu_team_bridge_messages WHERE user_id=? ORDER BY id', [$uid]),
      'receipts' => coreui_export_rows($pdo,
        'SELECT message_id,recipient_id,delivered_at,read_at,acknowledged_at FROM stu_team_bridge_receipts WHERE user_id=? '
          . 'ORDER BY message_id,recipient_id', [$uid]),
      'log' => coreui_export_rows($pdo,
        'SELECT agent_id,action,resource,resource_id,result,reason,occurred_at FROM stu_team_bridge_audit WHERE user_id=? ORDER BY id', [$uid]),
      // 0.9.53: the keys, without the checksum (a copy must never be a way in).
      'keys' => coreui_export_rows($pdo,
        'SELECT id,agent_id,hint,audience,scopes,created_at,expires_at,last_used_at,revoked_at,revoked_reason,replaced_by FROM stu_team_bridge_tokens '
          . 'WHERE user_id=? ORDER BY id', [$uid]),
      // 0.9.57: connection codes and connections of the OAuth sign-in, and what it issued for them; never a code,
      // a token, a checksum or the random name a connection carries.
      'connection_codes' => coreui_export_rows($pdo,
        'SELECT id,agent_id,hint,scopes,grant_days,created_at,expires_at,used_at,revoked_at FROM stu_team_bridge_oauth_invites WHERE user_id=? ORDER BY id', [$uid]),
      'connections' => coreui_export_rows($pdo,
        'SELECT id,agent_id,client_id,scopes,created_at,expires_at,last_used_at,revoked_at,revoked_reason FROM stu_team_bridge_oauth_grants WHERE user_id=? ORDER BY id', [$uid]),
      'connection_tokens' => coreui_export_rows($pdo,
        'SELECT grant_id,kind,key_id,created_at,expires_at,used_at,revoked_at FROM stu_team_bridge_oauth_tokens WHERE user_id=? ORDER BY id', [$uid]),
    ],
    // 0.9.0: data the interface keeps for the browser and records of the older chat parts.
    'other' => [
      'stored_values' => coreui_export_rows($pdo, 'SELECT k,value,updated_at FROM stu_kv WHERE user_id=? ORDER BY k', [$uid]),
      'activity_log' => coreui_export_rows($pdo,
        'SELECT event_type,event_note,event_value,meta_json,created_at FROM stu_user_log WHERE user_id=? ORDER BY id', [$uid]),
      'reputation' => coreui_export_rows($pdo,
        'SELECT character_id,score,last_delta,last_reason,turns_counted,created_at,updated_at FROM stu_ember_reputation WHERE user_id=?', [$uid]),
      'presence' => coreui_export_rows($pdo,
        'SELECT channel,character_id,character_name,afk,last_active_at,last_seen_at FROM stu_chat_presence WHERE user_id=?', [$uid]),
      'messages_other_channels' => coreui_export_rows($pdo,
        "SELECT id,channel,character_name,message,created_at,deleted_at FROM stu_chat_messages WHERE user_id=? AND channel<>'console' ORDER BY id", [$uid]),
      'shared_uploads' => coreui_export_rows($pdo,
        'SELECT uuid,channel,filename,mime_type,file_size,created_at FROM stu_chat_media WHERE uploader_user_id=? ORDER BY id', [$uid]),
      'profile_photos' => coreui_export_rows($pdo,
        'SELECT character_id,status,mime_type,file_size,uploaded_at,reviewed_at,review_note FROM stu_profile_photos WHERE user_id=? ORDER BY id', [$uid]),
      'mail_sent' => coreui_export_rows($pdo,
        'SELECT m.thread_id,t.subject,m.body,m.created_at FROM stu_mail_messages m '
          . 'LEFT JOIN stu_mail_threads t ON t.id=m.thread_id WHERE m.sender_user_id=? ORDER BY m.id', [$uid]),
      'mail_threads' => coreui_export_rows($pdo,
        'SELECT p.thread_id,t.subject,p.deleted,p.joined_at FROM stu_mail_participants p '
          . 'LEFT JOIN stu_mail_threads t ON t.id=p.thread_id WHERE p.user_id=? ORDER BY p.thread_id', [$uid]),
      'chat_mutes' => coreui_export_rows($pdo,
        'SELECT channel,character_name,reason,created_at,expires_at FROM stu_chat_mutes '
          . 'WHERE character_id IN (SELECT id FROM stu_characters WHERE user_id=?) ORDER BY id', [$uid]),
    ],
    'not_included' => coreui_account_export_not_included(),
    'security_notice' => [
      'password_hashes_exported' => false,
      'login_tokens_exported' => false,
      'push_keys_exported' => false,
      'two_factor_secrets_exported' => false,
      'browser_cookies_exported' => false,
      'password_manager_secrets_exported' => false,
      'thinking_content_exported' => false,
      'private_server_paths_exported' => false,
      'uploaded_document_binaries_exported' => false,
      'generated_file_binaries_exported' => false,
      'project_file_contents_exported' => false,
      'generated_file_links_require_login' => true,
    ],
  ];
}
