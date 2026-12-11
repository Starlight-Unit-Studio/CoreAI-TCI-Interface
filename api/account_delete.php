<?php
declare(strict_types=1);

/*
 * 0.5.84: deleting an account under Admin Core > Benutzer.
 *
 * Everything the account owns goes: chats (with their messages, attachments,
 * files, browser and Python jobs, work events, plans), uploads, knowledge,
 * Mara's memories about it, profile and avatars, settings, Core releases,
 * logins. The database part is one transaction (all or nothing); files are
 * removed only after the commit, and only under the known storage folders.
 * Who may delete whom is decided by coreui_account_delete_refusal().
 *
 * 0.9.0 (#453): api/account_data_map.php names what happens to every table;
 * scripts/account-data-map-selftest.php checks it on a database. Rows of others
 * that only named this account as the one who acted keep the row without the
 * link, and the administration log keeps entries about it without names.
 */

require_once __DIR__ . '/console_session_store.php';
require_once __DIR__ . '/knowledge_store.php';
require_once __DIR__ . '/profile_store.php';
require_once __DIR__ . '/deep_research_store.php';

/**
 * Why the actor may not delete the target ('' = allowed). Pure, so the rules
 * are tested without a database: never oneself, never an Inhaber (that also
 * covers Mara's system account), an Admin only Nutzer and Gaeste.
 */
function coreui_account_delete_refusal(int $actorId, int $actorLevel, array $target): string {
  $targetId = (int)($target['id'] ?? 0);
  $level = (int)($target['permission_level'] ?? 4);
  if ($targetId <= 0) return 'invalid_user';
  if ($targetId === $actorId) return 'self_delete_blocked';
  if ($targetId === (int)(defined('STU_EMBER_USER_ID') ? STU_EMBER_USER_ID : 1) || $level === 0) return 'protected_account';
  if ($actorLevel > 0 && $level <= $actorLevel) return 'protected_account';
  if ($actorLevel > 1) return 'insufficient_permissions';
  return '';
}

/** The typed confirmation must name the account (its e-mail, or its id for accounts without one). */
function coreui_account_delete_confirmed(array $target, string $typed): bool {
  $typed = mb_strtolower(trim($typed), 'UTF-8');
  $name = mb_strtolower(trim((string)($target['username'] ?? '')), 'UTF-8');
  if ($name === '') $name = (string)(int)($target['id'] ?? 0);
  return $typed !== '' && hash_equals($name, $typed);
}

/** Deletes rows; a table or column an installation does not have counts as nothing to delete. */
function coreui_account_delete_rows(PDO $pdo, string $sql, array $params): int {
  try {
    $st = $pdo->prepare($sql);
    $st->execute($params);
    return $st->rowCount();
  } catch (PDOException $e) {
    $state = (string)$e->getCode();
    if ($state === '42S02' || $state === '42S22' || str_contains($e->getMessage(), 'no such table')) return 0;
    throw $e;
  }
}

function coreui_account_delete_column(PDO $pdo, string $sql, array $params): array {
  try {
    $st = $pdo->prepare($sql);
    $st->execute($params);
    return array_map('strval', $st->fetchAll(PDO::FETCH_COLUMN) ?: []);
  } catch (PDOException $e) {
    $state = (string)$e->getCode();
    if ($state === '42S02' || $state === '42S22' || str_contains($e->getMessage(), 'no such table')) return [];
    throw $e;
  }
}

/** Keys of an administration log entry that name a person; removed from entries about a deleted account. */
const COREUI_ACCOUNT_DELETE_AUDIT_PERSONAL = ['username', 'old_username', 'display_name', 'email', 'name', 'label',
  'device', 'device_label', 'user_agent', 'ip'];

/** An administration log entry about a deleted account without names, e-mail or devices (pure). */
function coreui_account_delete_audit_detail(?string $json): ?string {
  if ($json === null || trim($json) === '') return $json;
  $detail = json_decode($json, true);
  if (!is_array($detail)) return null;
  foreach (COREUI_ACCOUNT_DELETE_AUDIT_PERSONAL as $key) unset($detail[$key]);
  if ($detail === []) return null;
  $out = json_encode($detail, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
  return is_string($out) ? $out : null;
}

/**
 * 0.9.0 (#453): inside the deleting transaction, after the chats. Removes what has no foreign key
 * to the account and was not reached through a chat, and clears the account from rows of others
 * that only name it as the one who acted. The administration log keeps its entries about the
 * account, without names, e-mail addresses or devices.
 */
function coreui_account_delete_sweep(PDO $pdo, int $uid): void {
  // Deep research runs whose chat is already gone (no foreign key to the account).
  if (coreui_dr_ready($pdo)) {
    foreach (['stu_deep_research_events', 'stu_deep_research_sources', 'stu_deep_research_evidence', 'stu_deep_research_memory'] as $table) {
      coreui_account_delete_rows($pdo, "DELETE FROM {$table} WHERE run_id IN (SELECT id FROM stu_deep_research_runs WHERE user_id = ?)", [$uid]);
    }
    coreui_account_delete_rows($pdo, 'DELETE FROM stu_deep_research_runs WHERE user_id = ?', [$uid]);
  }
  // Browser records still addressed to the account (a job of another chat channel).
  foreach (['stu_ember_browse_frames', 'stu_ember_browse_steps'] as $table) {
    coreui_account_delete_rows($pdo, "DELETE FROM {$table} WHERE recipient_uid = ?", [$uid]);
  }
  // Older chat parts: mutes of its characters, the mail it sent.
  coreui_account_delete_rows($pdo, 'DELETE FROM stu_chat_mutes WHERE character_id IN (SELECT id FROM stu_characters WHERE user_id = ?)', [$uid]);
  coreui_account_delete_rows($pdo, 'DELETE FROM stu_mail_messages WHERE sender_user_id = ?', [$uid]);
  // Rows of others that only name this account as the one who acted.
  foreach ([
    'UPDATE stu_users SET root_entity_granted_by_user_id = NULL WHERE root_entity_granted_by_user_id = ?',
    'UPDATE stu_user_policies SET updated_by = NULL WHERE updated_by = ?',
    'UPDATE stu_user_model_access SET granted_by = NULL WHERE granted_by = ?',
    'UPDATE stu_profile_photos SET reviewed_by_user_id = NULL WHERE reviewed_by_user_id = ?',
    'UPDATE stu_ember_browse_jobs SET trigger_user_id = NULL WHERE trigger_user_id = ?',
    'UPDATE stu_ember_py_jobs SET trigger_user_id = NULL WHERE trigger_user_id = ?',
    "UPDATE stu_chat_mutes SET muted_by_user_id = 0, muted_by_character_id = '' WHERE muted_by_user_id = ?",
    "UPDATE stu_alliances SET created_by_user_id = 0, created_by_character_id = '' WHERE created_by_user_id = ?",
  ] as $sql) {
    coreui_account_delete_rows($pdo, $sql, [$uid]);
  }
  // The administration log: entries about the account keep action, time and numbers only.
  $audit = [];
  try {
    $st = $pdo->prepare("SELECT id, detail_json FROM stu_admin_audit WHERE target_type IN ('user', 'account') AND target_id = ? "
      . 'AND detail_json IS NOT NULL');
    $st->execute([(string)$uid]);
    $audit = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
  } catch (PDOException $e) {
    if ((string)$e->getCode() !== '42S02' && !str_contains($e->getMessage(), 'no such table')) throw $e;
  }
  $scrub = $audit === [] ? null : $pdo->prepare('UPDATE stu_admin_audit SET detail_json = ? WHERE id = ?');
  foreach ($audit as $row) {
    $clean = coreui_account_delete_audit_detail(isset($row['detail_json']) ? (string)$row['detail_json'] : null);
    if ($clean !== $row['detail_json']) $scrub->execute([$clean, (int)$row['id']]);
  }
}

/**
 * The database part, inside a transaction the caller started (the self test
 * runs it and rolls back). Returns counts and the files to remove afterwards.
 */
function coreui_account_delete_tx(PDO $pdo, int $uid): array {
  if (!$pdo->inTransaction()) throw new LogicException('delete_transaction_required');
  $st = $pdo->prepare('SELECT id, username, permission_level FROM stu_users WHERE id = ? LIMIT 1 FOR UPDATE');
  $st->execute([$uid]);
  $user = $st->fetch(PDO::FETCH_ASSOC);
  if (!is_array($user)) throw new RuntimeException('user_not_found');
  if ((int)$user['permission_level'] === 0 || $uid === (int)(defined('STU_EMBER_USER_ID') ? STU_EMBER_USER_ID : 1)) {
    throw new RuntimeException('protected_account');
  }

  // Work still running for this account (outside its chats) must finish first.
  $busy = coreui_account_delete_column($pdo,
    "SELECT id FROM stu_ember_browse_jobs WHERE recipient_uid = ? AND status IN ('queued','running') LIMIT 1", [$uid]);
  $busy = array_merge($busy, coreui_account_delete_column($pdo,
    "SELECT id FROM stu_ember_py_jobs WHERE recipient_uid = ? AND status IN ('queued','running') LIMIT 1", [$uid]));
  $busy = array_merge($busy, coreui_account_delete_column($pdo,
    "SELECT queue_id FROM stu_console_model_queue WHERE user_id = ? AND status IN ('queued','running') LIMIT 1", [$uid]));
  if ($busy !== []) throw new RuntimeException('account_busy');

  // 0.8.98 (#457): every workspace of the account (projects and the hidden workspaces of its chats) goes
  // by ON DELETE CASCADE; their lasting environments (containers and folders) are removed by the worker
  // once this transaction is committed. Requested here, inside it, so a rollback leaves no request.
  coreui_env_erasure_request($pdo, array_merge(
    coreui_account_delete_column($pdo, 'SELECT id FROM stu_console_projects WHERE user_id = ?', [$uid]),
    coreui_account_delete_column($pdo, 'SELECT project_id FROM stu_console_project_envs WHERE user_id = ?', [$uid])
  ), 'account');

  $counts = ['sessions_deleted' => 0, 'messages_deleted' => 0, 'knowledge_sources_deleted' => 0, 'memories_deleted' => 0];
  $artifactKeys = [];
  $mediaPaths = [];

  // Chats: the tested chat deletion, one by one (it refuses a chat that is busy).
  $pdo->prepare('UPDATE stu_console_sessions SET archived_at = NOW() WHERE user_id = ? AND archived_at IS NULL')->execute([$uid]);
  foreach (coreui_account_delete_column($pdo, 'SELECT id FROM stu_console_sessions WHERE user_id = ? ORDER BY id', [$uid]) as $sessionId) {
    try {
      $result = coreui_console_session_delete_tx($pdo, $uid, $sessionId);
    } catch (RuntimeException $e) {
      if ($e->getMessage() === 'session_busy') throw new RuntimeException('account_busy');
      throw $e;
    }
    $counts['sessions_deleted']++;
    $counts['messages_deleted'] += (int)($result['messages_deleted'] ?? 0);
    $artifactKeys = array_merge($artifactKeys, is_array($result['artifact_keys'] ?? null) ? $result['artifact_keys'] : []);
    $mediaPaths = array_merge($mediaPaths, is_array($result['file_paths'] ?? null) ? $result['file_paths'] : []);
  }

  // Browser and Python jobs outside a chat.
  foreach (coreui_account_delete_column($pdo, 'SELECT id FROM stu_ember_browse_jobs WHERE recipient_uid = ?', [$uid]) as $jobId) {
    $mediaPaths[] = 'uploads/ember_browse/job_' . (int)$jobId . '.png';
    coreui_account_delete_rows($pdo, 'DELETE FROM stu_ember_browse_frames WHERE job_id = ?', [(int)$jobId]);
    coreui_account_delete_rows($pdo, 'DELETE FROM stu_ember_browse_steps WHERE job_id = ?', [(int)$jobId]);
    // 0.8.56: inputs of the person for a paused job (sealed values, clicks).
    coreui_account_delete_rows($pdo, 'DELETE FROM stu_ember_browse_inputs WHERE job_id = ?', [(int)$jobId]);
  }
  coreui_account_delete_rows($pdo, 'DELETE FROM stu_ember_browse_inputs WHERE user_id = ?', [$uid]);
  // 0.8.94: write requests and the write log of Mara's browser.
  coreui_account_delete_rows($pdo, 'DELETE FROM stu_ember_browse_writes WHERE user_id = ?', [$uid]);
  coreui_account_delete_rows($pdo, 'DELETE FROM stu_ember_browse_write_log WHERE user_id = ?', [$uid]);
  coreui_account_delete_rows($pdo, 'DELETE FROM stu_ember_browse_jobs WHERE recipient_uid = ?', [$uid]);
  // 0.8.57: saved sign-ins of Mara's browser and password manager connections.
  coreui_account_delete_rows($pdo, 'DELETE FROM stu_ember_browse_sessions WHERE user_id = ?', [$uid]);
  coreui_account_delete_rows($pdo, 'DELETE FROM stu_ember_browse_pwm WHERE user_id = ?', [$uid]);
  $artifactKeys = array_merge($artifactKeys, coreui_account_delete_column($pdo,
    'SELECT storage_key FROM stu_console_artifacts WHERE user_id = ?', [$uid]));
  coreui_account_delete_rows($pdo, 'DELETE FROM stu_ember_py_jobs WHERE recipient_uid = ?', [$uid]);

  // 0.7.1: own pets (Settings > Pets); the rows go with the account (foreign key).
  $mediaPaths = array_merge($mediaPaths, coreui_account_delete_column($pdo,
    "SELECT CONCAT('var/console_media/', stored_name) FROM stu_user_pets WHERE user_id = ?", [$uid]));
  coreui_account_delete_rows($pdo, 'DELETE FROM stu_user_pets WHERE user_id = ?', [$uid]);
  // Uploads that never reached a chat, knowledge, avatars, old profile photos.
  $mediaPaths = array_merge($mediaPaths, coreui_account_delete_column($pdo, 'SELECT rel_path FROM stu_console_media WHERE user_id = ?', [$uid]));
  coreui_account_delete_rows($pdo, 'DELETE FROM stu_console_media WHERE user_id = ?', [$uid]);
  $knowledgeFiles = coreui_account_delete_column($pdo, 'SELECT stored_name FROM stu_user_knowledge_sources WHERE user_id = ?', [$uid]);
  coreui_account_delete_rows($pdo, 'DELETE FROM stu_user_knowledge_chunks WHERE user_id = ?', [$uid]);
  $counts['knowledge_sources_deleted'] = coreui_account_delete_rows($pdo, 'DELETE FROM stu_user_knowledge_sources WHERE user_id = ?', [$uid]);
  $profileFiles = coreui_account_delete_column($pdo, 'SELECT stored_name FROM stu_coreui_profile_media WHERE user_id = ?', [$uid]);
  coreui_account_delete_rows($pdo, 'DELETE FROM stu_coreui_profile_media WHERE user_id = ?', [$uid]);
  $photoPaths = [];
  foreach (['pending_relpath', 'approved_relpath'] as $column) {
    $photoPaths = array_merge($photoPaths, coreui_account_delete_column($pdo,
      "SELECT {$column} FROM stu_profile_photos WHERE user_id = ? AND {$column} IS NOT NULL AND {$column} <> ''", [$uid]));
  }
  coreui_account_delete_rows($pdo, 'DELETE FROM stu_profile_photos WHERE user_id = ?', [$uid]);

  // Mara's memories about the account and its characters; global facts it
  // once added stay for everyone, only without the link to the account.
  $counts['memories_deleted'] = coreui_account_delete_rows($pdo,
    "DELETE FROM ember_memories WHERE (scope = 'user' AND user_id = ?) "
    . "OR (scope = 'character' AND character_id IN (SELECT id FROM stu_characters WHERE user_id = ?))", [$uid, $uid]);
  coreui_account_delete_rows($pdo, "UPDATE ember_memories SET user_id = NULL WHERE user_id = ?", [$uid]);
  // 0.9.0 (#453): what the chats did not take and what only pointed at this account.
  coreui_account_delete_sweep($pdo, $uid);
  // 0.9.0: the mail threads it took part in; one nobody takes part in afterwards goes below.
  $mailThreads = array_map('intval', coreui_account_delete_column($pdo, 'SELECT thread_id FROM stu_mail_participants WHERE user_id = ?', [$uid]));
  foreach ([
    'DELETE FROM stu_console_model_queue WHERE user_id = ?',
    'DELETE FROM stu_chat_reactions WHERE user_id = ?',
    'DELETE FROM stu_chat_presence WHERE user_id = ?',
    'DELETE FROM stu_chat_media WHERE uploader_user_id = ?',
    'DELETE FROM stu_ember_reputation WHERE user_id = ?',
    'DELETE FROM stu_user_log WHERE user_id = ?',
    'DELETE FROM stu_mail_participants WHERE user_id = ?',
    'DELETE FROM stu_password_resets WHERE user_id = ?',
    'DELETE FROM stu_kv WHERE user_id = ?',
    'DELETE FROM stu_characters WHERE user_id = ?',
  ] as $sql) {
    coreui_account_delete_rows($pdo, $sql, [$uid]);
  }
  $counts['messages_deleted'] += coreui_account_delete_rows($pdo, 'DELETE FROM stu_chat_messages WHERE user_id = ?', [$uid]);
  // 0.9.0: a mail thread of the account that nobody takes part in any more goes with its messages
  // (only its own threads: a thread someone else is just creating is never touched).
  foreach (array_chunk(array_values(array_unique($mailThreads)), 500) as $chunk) {
    $in = implode(',', array_fill(0, count($chunk), '?'));
    coreui_account_delete_rows($pdo,
      "DELETE FROM stu_mail_messages WHERE thread_id IN ({$in}) AND thread_id NOT IN (SELECT thread_id FROM stu_mail_participants)", $chunk);
    coreui_account_delete_rows($pdo,
      "DELETE FROM stu_mail_threads WHERE id IN ({$in}) AND id NOT IN (SELECT thread_id FROM stu_mail_participants)", $chunk);
  }

  // The account itself; settings, profile, logins, releases and the rest
  // follow by ON DELETE CASCADE.
  $del = $pdo->prepare('DELETE FROM stu_users WHERE id = ? AND permission_level <> 0');
  $del->execute([$uid]);
  if ($del->rowCount() !== 1) throw new RuntimeException('user_delete_conflict');

  return $counts + [
    'username' => (string)($user['username'] ?? ''),
    'permission_level' => (int)$user['permission_level'],
    'artifact_keys' => array_values(array_unique($artifactKeys)),
    'media_paths' => array_values(array_unique($mediaPaths)),
    'knowledge_files' => $knowledgeFiles,
    'profile_files' => $profileFiles,
    'photo_paths' => $photoPaths,
  ];
}

/** Removes files by bare name from one folder (no paths, no symlinks out). */
function coreui_account_delete_named_files(string $dir, array $names): int {
  $deleted = 0;
  $base = @realpath($dir);
  if ($base === false) return 0;
  foreach (array_unique($names) as $name) {
    $name = basename(trim((string)$name));
    if ($name === '' || $name === '.' || $name === '..') continue;
    $real = @realpath($base . '/' . $name);
    if ($real !== false && dirname($real) === $base && is_file($real) && @unlink($real)) $deleted++;
  }
  return $deleted;
}

/** The whole deletion: database first (all or nothing), then the files. */
function coreui_account_delete(PDO $pdo, int $uid): array {
  if ($pdo->inTransaction()) throw new LogicException('delete_nested_transaction');
  $pdo->beginTransaction();
  try {
    $result = coreui_account_delete_tx($pdo, $uid);
    $pdo->commit();
  } catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    throw $e;
  }

  return coreui_account_delete_files($uid, $result);
}

/** Remove the recorded files only after the caller has committed its deletion. */
function coreui_account_delete_files(int $uid, array $result): array {
  $root = dirname(__DIR__);
  $files = 0;
  try {
    $artifacts = coreui_console_artifact_delete_files($result['artifact_keys']);
    $files += (int)($artifacts['artifact_files_deleted'] ?? $artifacts['files_deleted'] ?? 0);
  } catch (Throwable $e) {
    if (function_exists('stu__log_error')) stu__log_error(['type' => 'account_delete_artifacts', 'user' => $uid, 'message' => $e->getMessage()]);
  }
  $media = coreui_console_session_delete_media_files($result['media_paths']);
  $files += (int)($media['files_deleted'] ?? 0);
  $files += coreui_account_delete_named_files(coreui_knowledge_upload_dir(), $result['knowledge_files']);
  // Include private source originals and crop coordinates with the account
  // deletion. Only names derived from this user's stored avatar UUIDs qualify.
  $ownedAvatarFiles = $result['profile_files'];
  foreach ($result['profile_files'] as $name) {
    $uuid = coreui_profile_media_uuid((string)$name);
    if ($uuid === null) continue;
    $ownedAvatarFiles[] = $uuid . '.source.jpg';
    $ownedAvatarFiles[] = $uuid . '.source.png';
    $ownedAvatarFiles[] = $uuid . '.crop.json';
  }
  $files += coreui_account_delete_named_files(coreui_profile_media_dir(), $ownedAvatarFiles);
  foreach ($result['photo_paths'] as $rel) {
    $rel = str_replace('\\', '/', (string)$rel);
    if (preg_match('~^assets/profile_photos/(pending|approved)/([^/]+)$~', $rel, $m)) {
      $files += coreui_account_delete_named_files($root . '/assets/profile_photos/' . $m[1], [$m[2]]);
    }
  }
  // Markdown archives of compacted chats (var/console_media/archives/<id>).
  $archives = $root . '/var/console_media/archives/' . $uid;
  if (is_dir($archives) && !is_link($archives)) {
    $files += coreui_account_delete_named_files($archives, array_map('basename', glob($archives . '/*.md') ?: []));
    @rmdir($archives);
  }

  // 0.6.1: read-aloud audio of the account (var/voice_cache/<id>).
  $voice = $root . '/var/voice_cache/' . $uid;
  if (is_dir($voice) && !is_link($voice)) {
    $files += coreui_account_delete_named_files($voice, array_map('basename', glob($voice . '/*.{json,wav}', GLOB_BRACE) ?: []));
    @rmdir($voice);
  }

  foreach (['artifact_keys', 'media_paths', 'knowledge_files', 'profile_files', 'photo_paths'] as $key) unset($result[$key]);
  return $result + ['files_deleted' => $files];
}
