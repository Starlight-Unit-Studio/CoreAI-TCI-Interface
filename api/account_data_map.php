<?php
declare(strict_types=1);

/*
 * 0.9.0 (#453): where every table stands for one account.
 *
 * Every table of the schema is listed once:
 *   link    the columns that point at an account (empty: reached through its parent, or none)
 *   export  where the copy (api/account_export_store.php) puts it, '' when it is left out
 *   delete  what an account deletion (api/account_delete.php) does with it:
 *           account   the account row itself
 *           cascade   removed with its parent by ON DELETE CASCADE
 *           explicit  removed by coreui_account_delete_tx()
 *           chat      removed with each chat (coreui_console_session_delete_tx()), and swept afterwards
 *           unlinked  the row stays for others, the link to the account is removed
 *           kept      stays (see note)
 *           expires   ends on its own after a short time (see note)
 *           none      holds nothing about a person
 *   note    why something is left out or kept
 * scripts/account-data-map-selftest.php checks this against every migration and, on a database,
 * against a real export and a real deletion.
 */

const COREUI_ACCOUNT_DATA_MAP = [
  'stu_account_file_erasures' => ['link'=>['subject_id'],'export'=>'pending_file_erasure','delete'=>'expires',
    'note'=>'Minimal account number and internal storage references survive deletion without a foreign key until physical cleanup is confirmed. Errors retry; a restored account blocks cleanup for operator review. Export exposes status only, not the manifest.'],
  // The account and its settings.
  'stu_users' => ['link' => ['id', 'root_entity_granted_by_user_id'], 'export' => 'account', 'delete' => 'account',
    'note' => 'Without the password hash. root_entity_granted_by_user_id of other accounts is cleared when this account goes.'],
  'stu_usernames' => ['link' => ['user_id'], 'export' => 'account_page', 'delete' => 'cascade'],
  'stu_coreui_profiles' => ['link' => ['user_id'], 'export' => 'profile', 'delete' => 'cascade'],
  'stu_coreui_profile_media' => ['link' => ['user_id'], 'export' => 'profile_media', 'delete' => 'cascade', 'note' => 'Files removed after the commit.'],
  // 0.9.64: the personal TCI. Its conversations are chats (stu_console_sessions.personal_tci_id), its picture
  // profile media (slot tci), its memories ember_memories (scope character, its id, this account).
  'stu_personal_tcis' => ['link' => ['user_id'], 'export' => 'personal_tci', 'delete' => 'cascade'],
  // 0.9.69: what the TCI may do, and the history of the person's decisions for it (migration 079). What the person decided
  // on a website stays in the browser's own log (stu_ember_browse_write_log).
  'stu_personal_tci_rights' => ['link' => ['user_id'], 'export' => 'personal_tci_rights', 'delete' => 'cascade'],
  'stu_personal_tci_approvals' => ['link' => ['user_id'], 'export' => 'personal_tci_approvals', 'delete' => 'cascade'],
  'stu_personal_tci_background_prefs' => ['link' => ['user_id'], 'export' => 'personal_tci_background_prefs', 'delete' => 'cascade'],
  'stu_personal_tci_updates' => ['link' => ['user_id'], 'export' => 'personal_tci_updates', 'delete' => 'cascade'],
  'stu_personal_tci_goals' => ['link' => ['user_id'], 'export' => 'personal_tci_goals', 'delete' => 'cascade'],
  'stu_personal_tci_background_tasks' => ['link' => ['user_id'], 'export' => 'personal_tci_background_tasks', 'delete' => 'cascade'],
  'stu_user_ai_settings' => ['link' => ['user_id'], 'export' => 'ai_settings', 'delete' => 'cascade'],
  'stu_user_core_contexts' => ['link' => ['user_id'], 'export' => 'core_context_preferences', 'delete' => 'cascade'],
  'stu_user_personalization' => ['link' => ['user_id'], 'export' => 'personalization', 'delete' => 'cascade'],
  'stu_user_general_settings' => ['link' => ['user_id'], 'export' => 'general_settings', 'delete' => 'cascade'],
  'stu_user_voice_settings' => ['link' => ['user_id'], 'export' => 'voice_vocabulary', 'delete' => 'cascade'],
  'stu_user_policies' => ['link' => ['user_id', 'updated_by'], 'export' => 'account_limits', 'delete' => 'cascade',
    'note' => 'Who set the limits is another person and stays out of the copy; updated_by is cleared when that account goes.'],
  'stu_user_model_access' => ['link' => ['user_id', 'granted_by'], 'export' => 'model_access', 'delete' => 'cascade',
    'note' => 'Who granted a Core stays out of the copy; granted_by is cleared when that account goes.'],
  'stu_user_skills' => ['link' => ['user_id'], 'export' => 'skills.builtin_choices', 'delete' => 'cascade'],
  'stu_user_pets' => ['link' => ['user_id'], 'export' => 'pets', 'delete' => 'explicit', 'note' => 'Sprite files removed after the commit.'],
  'stu_notification_prefs' => ['link' => ['user_id'], 'export' => 'notifications', 'delete' => 'cascade'],
  'stu_push_subscriptions' => ['link' => ['user_id'], 'export' => 'notifications', 'delete' => 'cascade',
    'note' => 'Endpoint and keys are delivery secrets; the copy names each browser.'],
  'stu_usage_daily' => ['link' => ['user_id'], 'export' => 'usage_daily', 'delete' => 'cascade'],
  'stu_coreui_pgen_user_licenses' => ['link' => ['user_id'], 'export' => 'security.licence_acceptances', 'delete' => 'cascade'],
  'stu_kv' => ['link' => ['user_id'], 'export' => 'other.stored_values', 'delete' => 'explicit'],

  // Sign-in and security.
  'stu_auth_sessions' => ['link' => ['user_id'], 'export' => 'security.sign_ins', 'delete' => 'cascade', 'note' => 'Without the token hash.'],
  'stu_passkeys' => ['link' => ['user_id'], 'export' => 'security.passkeys', 'delete' => 'cascade', 'note' => 'Without the key.'],
  'stu_user_security' => ['link' => ['user_id'], 'export' => 'security.settings', 'delete' => 'cascade',
    'note' => 'Yes/no and dates only; the two-factor secret and recovery codes stay out.'],
  'stu_console_chat_lock_pins' => ['link' => ['user_id'], 'export' => 'security.settings', 'delete' => 'cascade', 'note' => 'Whether a PIN is set, not its hash.'],
  'stu_security_events' => ['link' => ['user_id'], 'export' => 'security.events', 'delete' => 'cascade'],
  'stu_password_resets' => ['link' => ['user_id'], 'export' => 'security.password_resets', 'delete' => 'explicit', 'note' => 'Without token and code hashes.'],
  'stu_admin_audit' => ['link' => ['actor_user_id', 'target_id'], 'export' => 'security.account_log', 'delete' => 'kept',
    'note' => 'The administration log stays as a record of what was done. Entries about the deleted account keep only numbers, '
      . 'action and time: names and e-mail addresses are removed from them, and the deletion entry itself holds only the account '
      . 'number and role. The account number of an administrator who acted stays. Only entries about the account are in its copy. Owner-selected age-based audit retention applies separately; absent a choice, records are not automatically pruned.'],

  // Chats and their parts.
  'stu_console_sessions' => ['link' => ['user_id'], 'export' => 'conversation_sessions', 'delete' => 'chat'],
  'stu_chat_messages' => ['link' => ['user_id'], 'export' => 'conversation_messages', 'delete' => 'chat', 'note' => 'Without Mara\'s internal thinking.'],
  'stu_chat_reactions' => ['link' => ['user_id'], 'export' => 'message_feedback', 'delete' => 'explicit'],
  'stu_console_message_attachments' => ['link' => ['user_id'], 'export' => 'message_attachments', 'delete' => 'cascade'],
  'stu_console_message_revisions' => ['link' => ['user_id'], 'export' => 'message_revisions', 'delete' => 'cascade'],
  'stu_console_generation_requests' => ['link' => ['user_id'], 'export' => 'message_generations', 'delete' => 'cascade'],
  'stu_console_feedback_events' => ['link' => ['user_id'], 'export' => 'answer_ratings', 'delete' => 'cascade'],
  'stu_console_media' => ['link' => ['user_id'], 'export' => 'attachment_metadata', 'delete' => 'explicit',
    'note' => 'Metadata in the copy, the files in Settings > Storage; files removed after the commit.'],
  'stu_console_artifacts' => ['link' => ['user_id'], 'export' => 'generated_files', 'delete' => 'cascade',
    'note' => 'Metadata in the copy, the files in Settings > Storage; files removed after the commit.'],
  'stu_console_artifact_tombstones' => ['link' => ['user_id'], 'export' => 'deleted_generated_files', 'delete' => 'cascade'],
  'stu_user_file_favorites' => ['link' => ['user_id'], 'export' => 'file_favorites', 'delete' => 'cascade'],
  'stu_console_session_skills' => ['link' => ['user_id'], 'export' => 'skills.chat_choices', 'delete' => 'cascade'],
  'stu_console_model_queue' => ['link' => ['user_id'], 'export' => '', 'delete' => 'explicit',
    'note' => 'A place in the queue for the Core while an answer is written; no content.'],

  // Mara's work on a turn.
  'stu_console_agent_runs' => ['link' => ['user_id'], 'export' => 'work.runs', 'delete' => 'cascade'],
  'stu_console_work_events' => ['link' => ['user_id'], 'export' => 'work.steps', 'delete' => 'cascade'],
  'stu_console_task_journal' => ['link' => ['user_id'], 'export' => 'work.tasks', 'delete' => 'cascade',
    'note' => 'Without the evidence checksums.'],
  'stu_console_task_goals' => ['link' => ['user_id'], 'export' => 'work.task_goals', 'delete' => 'cascade'],
  'stu_console_task_actions' => ['link' => ['user_id'], 'export' => 'work.task_steps', 'delete' => 'cascade', 'note' => 'Without the proofs (checksums).'],
  'stu_console_task_jobs' => ['link' => ['user_id'], 'export' => '', 'delete' => 'cascade',
    'note' => 'Checksums that tie a task step to its browser or Python job; no content.'],

  // Memory and knowledge.
  'ember_memories' => ['link' => ['user_id'], 'export' => 'memories', 'delete' => 'explicit',
    'note' => 'Facts about the account, its characters and its personal TCI are deleted; a global fact it once added stays for everyone without the link.'],
  'stu_memory_summaries' => ['link' => ['user_id'], 'export' => 'memory_summary', 'delete' => 'cascade'],
  'stu_user_knowledge_sources' => ['link' => ['user_id'], 'export' => 'knowledge_sources', 'delete' => 'explicit', 'note' => 'Files removed after the commit.'],
  'stu_user_knowledge_chunks' => ['link' => ['user_id'], 'export' => 'knowledge_chunks', 'delete' => 'explicit'],
  'stu_characters' => ['link' => ['user_id'], 'export' => 'characters', 'delete' => 'explicit'],

  // Projects.
  'stu_console_projects' => ['link' => ['user_id'], 'export' => 'projects.projects', 'delete' => 'cascade',
    'note' => 'Lasting environments are removed by the worker (0.8.98).'],
  'stu_console_project_files' => ['link' => ['user_id'], 'export' => 'projects.files', 'delete' => 'cascade',
    'note' => 'Paths and sizes in the copy; the contents as a ZIP in the project.'],
  'stu_console_project_file_revisions' => ['link' => ['user_id'], 'export' => 'projects.file_versions', 'delete' => 'cascade',
    'note' => 'Versions in the copy; the contents as a ZIP with versions in the project.'],
  'stu_console_project_blobs' => ['link' => ['user_id'], 'export' => '', 'delete' => 'cascade',
    'note' => 'Stored contents of committed versions; in the project\'s ZIP with versions.'],
  'stu_console_project_branches' => ['link' => ['user_id'], 'export' => 'projects.branches', 'delete' => 'cascade'],
  'stu_console_project_commits' => ['link' => ['user_id'], 'export' => 'projects.commits', 'delete' => 'cascade'],
  'stu_console_project_commit_files' => ['link' => [], 'export' => '', 'delete' => 'cascade',
    'note' => 'Which stored content belongs to a commit; in the project\'s ZIP with versions.'],
  'stu_console_project_vcs' => ['link' => ['user_id'], 'export' => '', 'delete' => 'cascade', 'note' => 'Only the active branch.'],
  'stu_console_project_worktrees' => ['link' => [], 'export' => '', 'delete' => 'cascade',
    'note' => 'Unsaved working state of a branch; in the project while it exists.'],
  'stu_console_project_plans' => ['link' => ['user_id'], 'export' => 'projects.plans', 'delete' => 'cascade'],
  'stu_console_project_runs' => ['link' => ['user_id'], 'export' => 'projects.command_runs', 'delete' => 'cascade',
    'note' => 'Without the output of the commands (kept for the last runs only).'],
  'stu_console_project_procs' => ['link' => ['user_id'], 'export' => 'projects.processes', 'delete' => 'cascade', 'note' => 'Without the output.'],
  'stu_console_project_proc_fetch' => ['link' => [], 'export' => '', 'delete' => 'cascade', 'note' => 'Requests to a running preview.'],
  'stu_console_project_proc_input' => ['link' => [], 'export' => '', 'delete' => 'cascade', 'note' => 'Input sent to a running process.'],
  'stu_console_project_envs' => ['link' => ['user_id'], 'export' => 'projects.environments', 'delete' => 'cascade'],
  'stu_console_env_erasures' => ['link' => [], 'export' => '', 'delete' => 'none',
    'note' => 'Only the random id of a deleted workspace until its environment is gone.'],

  // Skills.
  'stu_skill_packages' => ['link' => ['user_id'], 'export' => 'skills.own', 'delete' => 'cascade'],
  'stu_skill_package_files' => ['link' => [], 'export' => 'skills.own_files', 'delete' => 'cascade'],
  'stu_skill_revisions' => ['link' => ['user_id'], 'export' => 'skills.versions', 'delete' => 'cascade',
    'note' => 'Removed with the skill; a version the account made of someone else\'s skill stays without the link (ON DELETE SET NULL).'],
  'stu_skill_revision_files' => ['link' => [], 'export' => '', 'delete' => 'cascade', 'note' => 'Checksums of a version\'s files.'],
  'stu_skill_blobs' => ['link' => [], 'export' => '', 'delete' => 'cascade', 'note' => 'Stored contents of skill versions.'],
  'stu_skill_package_optouts' => ['link' => ['user_id'], 'export' => 'skills.shared_turned_off', 'delete' => 'cascade'],

  // Deep research.
  'stu_deep_research_runs' => ['link' => ['user_id'], 'export' => 'deep_research.runs', 'delete' => 'chat'],
  'stu_deep_research_sources' => ['link' => [], 'export' => 'deep_research.sources', 'delete' => 'chat'],
  'stu_deep_research_events' => ['link' => [], 'export' => '', 'delete' => 'chat', 'note' => 'The progress lines shown while it ran.'],
  'stu_deep_research_evidence' => ['link' => [], 'export' => '', 'delete' => 'chat', 'note' => 'Excerpts of other people\'s web pages.'],
  'stu_deep_research_memory' => ['link' => [], 'export' => '', 'delete' => 'chat', 'note' => 'The worker\'s notes while it ran.'],

  // Mara's browser and Python.
  'stu_ember_browse_jobs' => ['link' => ['recipient_uid', 'trigger_user_id'], 'export' => 'browser.tasks', 'delete' => 'explicit'],
  'stu_ember_browse_steps' => ['link' => ['recipient_uid'], 'export' => 'browser.steps', 'delete' => 'explicit'],
  'stu_ember_browse_frames' => ['link' => ['recipient_uid'], 'export' => '', 'delete' => 'explicit', 'note' => 'Screenshots while the task is shown.'],
  'stu_ember_browse_inputs' => ['link' => ['user_id'], 'export' => '', 'delete' => 'explicit', 'note' => 'Sealed values typed into a paused task.'],
  'stu_ember_browse_writes' => ['link' => ['user_id'], 'export' => 'browser.changes_asked', 'delete' => 'explicit'],
  'stu_ember_browse_write_log' => ['link' => ['user_id'], 'export' => 'browser.change_log', 'delete' => 'explicit'],
  'stu_ember_browse_sessions' => ['link' => ['user_id'], 'export' => 'browser.saved_sign_ins', 'delete' => 'explicit', 'note' => 'Without the sealed cookies.'],
  'stu_ember_browse_pwm' => ['link' => ['user_id'], 'export' => 'browser.password_managers', 'delete' => 'explicit', 'note' => 'Without address and secret.'],
  'stu_ember_py_jobs' => ['link' => ['recipient_uid', 'trigger_user_id'], 'export' => 'python_runs', 'delete' => 'explicit'],

  // Older chat parts (channels other than the private console).
  'stu_chat_presence' => ['link' => ['user_id'], 'export' => 'other.presence', 'delete' => 'explicit'],
  'stu_chat_media' => ['link' => ['uploader_user_id'], 'export' => 'other.shared_uploads', 'delete' => 'explicit'],
  'stu_chat_mutes' => ['link' => ['muted_by_user_id', 'character_id'], 'export' => 'other.chat_mutes', 'delete' => 'explicit',
    'note' => 'Mutes of the account\'s characters are deleted; mutes it set for others stay without the link.'],
  'stu_ember_reputation' => ['link' => ['user_id'], 'export' => 'other.reputation', 'delete' => 'explicit'],
  'stu_user_log' => ['link' => ['user_id'], 'export' => 'other.activity_log', 'delete' => 'explicit'],
  'stu_profile_photos' => ['link' => ['user_id', 'reviewed_by_user_id'], 'export' => 'other.profile_photos', 'delete' => 'explicit',
    'note' => 'Files removed after the commit; reviewed_by_user_id of others is cleared.'],
  'stu_mail_messages' => ['link' => ['sender_user_id'], 'export' => 'other.mail_sent', 'delete' => 'explicit'],
  'stu_mail_participants' => ['link' => ['user_id'], 'export' => 'other.mail_threads', 'delete' => 'explicit'],
  'stu_mail_threads' => ['link' => [], 'export' => 'other.mail_threads', 'delete' => 'explicit', 'note' => 'A thread without participants left goes.'],
  'stu_alliances' => ['link' => ['created_by_user_id', 'created_by_character_id'], 'export' => '', 'delete' => 'unlinked',
    'note' => 'A group shared with others; it stays without the link to its founder.'],

  // 0.9.52: the account's team bridge (migration 072). Every row belongs to the account and goes with it.
  'stu_team_bridge_agents' => ['link' => ['user_id'], 'export' => 'team_bridge.participants', 'delete' => 'cascade',
    'note' => 'The account itself and the TCIs it let in, under the names it gave them; never a key or token.'],
  'stu_team_bridge_threads' => ['link' => ['user_id'], 'export' => 'team_bridge.threads', 'delete' => 'cascade'],
  'stu_team_bridge_members' => ['link' => ['user_id'], 'export' => 'team_bridge.members', 'delete' => 'cascade'],
  'stu_team_bridge_messages' => ['link' => ['user_id'], 'export' => 'team_bridge.messages', 'delete' => 'cascade',
    'note' => 'Without the checksum of the text; the text itself is in the copy.'],
  'stu_team_bridge_receipts' => ['link' => ['user_id'], 'export' => 'team_bridge.receipts', 'delete' => 'cascade'],
  'stu_team_bridge_audit' => ['link' => ['user_id'], 'export' => 'team_bridge.log', 'delete' => 'cascade',
    'note' => 'Numbers, actions and reason codes only, no text; kept as the owner\'s choice for the administration log says.'],
  // 0.9.53: the keys of the TCIs on the bridge's REST access (migration 073).
  'stu_team_bridge_tokens' => ['link' => ['user_id'], 'export' => 'team_bridge.keys', 'delete' => 'cascade',
    'note' => 'Number, first characters, access, scopes and times of each key; never the key or its checksum, which are no data about the person.'],
  // 0.9.57: the OAuth sign-in of an MCP client for a TCI of the account (migration 074).
  'stu_team_bridge_oauth_invites' => ['link' => ['user_id'], 'export' => 'team_bridge.connection_codes', 'delete' => 'cascade',
    'note' => 'Number, first characters, scopes, days and times of each connection code; never the code or its checksum.'],
  'stu_team_bridge_oauth_grants' => ['link' => ['user_id'], 'export' => 'team_bridge.connections', 'delete' => 'cascade',
    'note' => 'The client\'s address, the scopes and the times of each connection; not the random name the sign-in carries.'],
  'stu_team_bridge_oauth_tokens' => ['link' => ['user_id'], 'export' => 'team_bridge.connection_tokens', 'delete' => 'cascade',
    'note' => 'Kind and times of what the sign-in issued for a connection; never a code or token or their checksums.'],

  // Nothing about a person.
  'stu_app_settings' => ['link' => [], 'export' => '', 'delete' => 'none', 'note' => 'Settings of the installation.'],
  'stu_schema_migrations' => ['link' => [], 'export' => '', 'delete' => 'none', 'note' => 'Applied database migrations.'],
  'ember_knowledge_chunks' => ['link' => [], 'export' => '', 'delete' => 'none', 'note' => 'Built-in reference text, the same for everyone.'],
  'stu_abuse_counters' => ['link' => [], 'export' => '', 'delete' => 'expires',
    'note' => 'Counters against abuse under a keyed hash (HMAC-SHA256 with a server secret) of a network or an account, never an '
      . 'address or e-mail in plain text. Whoever holds the server secret can test a known address or account against them, so they '
      . 'are pseudonymous, not anonymous. A row ends with its time window and is removed by a later count.'],
];

/** The map as rows for documentation and checks (pure). */
function coreui_account_data_map(): array {
  return COREUI_ACCOUNT_DATA_MAP;
}
