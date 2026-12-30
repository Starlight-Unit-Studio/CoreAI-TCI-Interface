<?php
declare(strict_types=1);

require_once __DIR__ . '/console_compaction.php';
require_once __DIR__ . '/deep_research_store.php';
require_once __DIR__ . '/console_attachment_store.php';
require_once __DIR__ . '/console_artifact_store.php';
require_once __DIR__ . '/console_agent_runs.php';
require_once __DIR__ . '/console_project_store.php';
require_once __DIR__ . '/memory_origin.php';
require_once __DIR__ . '/personal_tci_store.php';

/**
 * Persistente CoreAI: TCI Interface-Sitzungslogik.
 *
 * Eine Sitzung ist ein echter Nachrichten-Scope. since_id bleibt nur als
 * Kompatibilitaetsfeld fuer alte Clients bestehen und definiert niemals mehr
 * die Zugehoerigkeit einer Nachricht.
 */

function coreui_console_session_normalize_id($value): string {
  $id = trim((string)$value);
  if ($id === '' || !preg_match('~^[A-Za-z0-9_-]{8,40}$~', $id)) return '';
  return $id;
}

function coreui_console_session_schema_ready(PDO $pdo): bool {
  try {
    $pdo->query('SELECT last_message_id, last_read_message_id, archived_at FROM stu_console_sessions LIMIT 1');
    $pdo->query('SELECT session_id, reply_to_id FROM stu_chat_messages LIMIT 1');
    return true;
  } catch (Throwable $e) {
    return false;
  }
}

/** Independent, fail-closed lock visibility with migration 038. */
function coreui_console_chat_lock_ready(PDO $pdo): bool {
  static $memo = [];
  $key=spl_object_id($pdo);
  if (!array_key_exists($key,$memo)) {
    try {
      $pdo->query('SELECT locked_at FROM stu_console_sessions LIMIT 0');
      $memo[$key]=true;
    } catch (Throwable $e) { $memo[$key]=false; }
  }
  return $memo[$key];
}

/** 0.6.87: migration 032 (pinned chats); without it nothing is pinned and nothing breaks. */
function coreui_console_session_pin_ready(PDO $pdo): bool {
  static $ready = [];
  $key = spl_object_id($pdo);
  if (!array_key_exists($key, $ready)) {
    try {
      $pdo->query('SELECT pinned_at FROM stu_console_sessions LIMIT 0');
      $ready[$key] = true;
    } catch (Throwable $e) {
      $ready[$key] = false;
    }
  }
  return $ready[$key];
}

function coreui_console_session_require(
  PDO $pdo,
  int $uid,
  string $sessionId,
  bool $allowArchived = false
): array {
  $sessionId = coreui_console_session_normalize_id($sessionId);
  if ($uid <= 0 || $sessionId === '') {
    throw new InvalidArgumentException('invalid_session');
  }
  $tciReady = coreui_tci_schema_ready($pdo);
  $sql = 'SELECT id, user_id, title, since_id, last_message_id, last_read_message_id, '
    . 'created_at, updated_at, archived_at' . ($tciReady ? ', personal_tci_id' : '') . ' FROM stu_console_sessions '
    . 'WHERE id = ? AND user_id = ?';
  if (!$allowArchived) $sql .= ' AND archived_at IS NULL';
  // All ordinary chat read/write APIs go through this owner-scoped guard.
  // A known ID, direct link or active browser tab must not bypass PIN lock.
  if (coreui_console_chat_lock_ready($pdo)) $sql .= ' AND locked_at IS NULL';
  $sql .= ' LIMIT 1';
  $st = $pdo->prepare($sql);
  $st->execute([$sessionId, $uid]);
  $row = $st->fetch(PDO::FETCH_ASSOC);
  if (!$row) throw new RuntimeException('session_not_found');
  // 0.9.64: every request on a conversation speaks as its speaker: Mara, or the person's TCI
  // (migration 075). Names, persona and memories of the request follow (api/personal_tci_store.php).
  if ($tciReady) {
    coreui_tci_bind(($row['personal_tci_id'] ?? null) !== null ? coreui_tci_for_session($pdo, $uid, $sessionId) : null);
  }
  unset($row['personal_tci_id']);
  return $row;
}

/**
 * 0.9.64: $tciId '' lists the chats with Mara only; a TCI id lists that TCI's conversations only
 * (migration 075). The two never mix.
 */
function coreui_console_session_list(PDO $pdo, int $uid, bool $includeArchived = false, string $tciId = ''): array {
  // 0.6.87: pinned chats first (migration 032), newest pin on top.
  $projectsReady = coreui_project_schema_ready($pdo);
  $pinReady = coreui_console_session_pin_ready($pdo);
  $sql = "SELECT s.id, s.title, s.since_id, s.last_message_id, s.last_read_message_id, " . ($projectsReady ? 's.project_id' : 'NULL AS project_id') . ",
                 s.created_at, s.updated_at, s.archived_at, " . ($pinReady ? 's.pinned_at' : 'NULL AS pinned_at') . ",
                 UNIX_TIMESTAMP(s.created_at) AS created_ts, UNIX_TIMESTAMP(s.updated_at) AS updated_ts,
                 UNIX_TIMESTAMP(s.archived_at) AS archived_ts,
                 (SELECT LEFT(m.message,180) FROM stu_chat_messages m
                   WHERE m.channel='console' AND m.user_id=s.user_id
                     AND m.session_id=s.id AND m.deleted_at IS NULL
                   ORDER BY m.id DESC LIMIT 1) AS last_message_preview,
                 (SELECT COUNT(*) FROM stu_chat_messages m
                   WHERE m.channel='console' AND m.user_id=s.user_id
                     AND m.session_id=s.id AND m.deleted_at IS NULL) AS message_count,
                 (SELECT COUNT(*) FROM stu_chat_messages m
                   WHERE m.channel='console' AND m.user_id=s.user_id
                     AND m.session_id=s.id AND m.deleted_at IS NULL
                     AND m.id > COALESCE(s.last_read_message_id, 0)) AS unread_count
            FROM stu_console_sessions s
           WHERE s.user_id = ?";
  $params = [$uid];
  if (coreui_tci_schema_ready($pdo)) {
    if ($tciId === '') {
      $sql .= ' AND s.personal_tci_id IS NULL';
    } else {
      $sql .= ' AND s.personal_tci_id = ?';
      $params[] = $tciId;
    }
  } elseif ($tciId !== '') {
    return [];
  }
  if (!$includeArchived) $sql .= ' AND s.archived_at IS NULL';
  if (coreui_console_chat_lock_ready($pdo)) $sql .= ' AND s.locked_at IS NULL';
  $sql .= ' ORDER BY ' . ($pinReady ? '(s.pinned_at IS NULL), s.pinned_at DESC, ' : '') . 's.updated_at DESC, s.created_at DESC LIMIT 100';
  $st = $pdo->prepare($sql);
  $st->execute($params);
  $rows = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
  foreach ($rows as &$row) {
    $row['since_id'] = (int)($row['since_id'] ?? 0);
    $row['last_message_id'] = (int)($row['last_message_id'] ?? 0);
    $row['last_read_message_id'] = (int)($row['last_read_message_id'] ?? 0);
    $row['message_count'] = (int)($row['message_count'] ?? 0);
    $row['unread_count'] = (int)($row['unread_count'] ?? 0);
    $row['archived'] = !empty($row['archived_at']);
    $row['pinned'] = !empty($row['pinned_at']) && empty($row['archived_at']);
    unset($row['pinned_at']);
    // 0.6.24: times with their zone (see coreui_db_time_iso).
    foreach (['created', 'updated', 'archived'] as $key) {
      if ($row[$key . '_at'] !== null) $row[$key . '_at'] = coreui_db_time_iso($row[$key . '_ts'] ?? null, $row[$key . '_at']);
      unset($row[$key . '_ts']);
    }
  }
  unset($row);
  return $rows;
}

/**
 * 0.6.24: a database time for the browser, as ISO 8601 in UTC ("2026-11-06T13:33:10+00:00").
 * $ts is UNIX_TIMESTAMP() of the column, which reads the value in the zone NOW() wrote it in
 * (UTC in the container, local time on a native install), so both give the right instant;
 * the browser shows it in the viewer's local time. Without a timestamp the value stays.
 */
function coreui_db_time_iso($ts, $fallback = null): ?string {
  if (is_numeric($ts) && (float)$ts > 0) return gmdate('c', (int)floor((float)$ts));
  return $fallback === null ? null : (string)$fallback;
}

/** 0.9.64: $tciId makes it a conversation of the person's TCI (never in a project). */
function coreui_console_session_create(PDO $pdo, int $uid, string $title = '', string $projectId = '', string $tciId = ''): array {
  if ($tciId !== '' && ($projectId !== '' || !coreui_tci_schema_ready($pdo))) throw new InvalidArgumentException('invalid_session');
  $stCount = $pdo->prepare('SELECT COUNT(*) FROM stu_console_sessions WHERE user_id=? AND archived_at IS NULL');
  $stCount->execute([$uid]);
  $count = (int)$stCount->fetchColumn();
  if ($count >= 100) throw new RuntimeException('session_limit_reached');

  $title = trim($title);
  if ($title === '') $title = 'SITZUNG ' . ($count + 1);
  if (function_exists('mb_substr')) $title = mb_substr($title, 0, 64, 'UTF-8');
  else $title = substr($title, 0, 64);

  $project = $projectId !== '' ? coreui_project_require_managed($pdo,$uid,$projectId) : null;
  $id = 'cs_' . bin2hex(random_bytes(12));
  $ownTransaction = !$pdo->inTransaction();
  if ($ownTransaction) $pdo->beginTransaction();
  try {
    $st = $pdo->prepare(
      'INSERT INTO stu_console_sessions '
      . '(id, user_id, title, since_id, last_message_id, last_read_message_id, created_at, updated_at, archived_at) '
      . 'VALUES (?, ?, ?, 0, NULL, NULL, NOW(), NOW(), NULL)'
    );
    $st->execute([$id, $uid, $title]);
    if ($tciId !== '') {
      $pdo->prepare('UPDATE stu_console_sessions SET personal_tci_id=? WHERE id=? AND user_id=?')->execute([$tciId, $id, $uid]);
    }
    if ($project !== null) {
      $stProject = $pdo->prepare('UPDATE stu_console_sessions SET project_id=? WHERE id=? AND user_id=?');
      $stProject->execute([$project['id'],$id,$uid]);
    } elseif (coreui_chat_workspace_ready($pdo)) {
      // No visible Project is created. Normal chat tools now have their own
      // private files, version history, preview and sandbox from first turn.
      coreui_chat_workspace_ensure($pdo,$uid,$id);
    }
    if ($ownTransaction) $pdo->commit();
  } catch (Throwable $e) {
    if ($ownTransaction && $pdo->inTransaction()) $pdo->rollBack();
    throw $e;
  }
  return [
    'id' => $id,
    'title' => $title,
    'project_id' => $project['id'] ?? null,
    'since_id' => 0,
    'last_message_id' => 0,
    'last_read_message_id' => 0,
    'message_count' => 0,
    'unread_count' => 0,
    'created_at' => gmdate('c'),
    'updated_at' => gmdate('c'),
    'archived' => false,
  ];
}

function coreui_console_session_touch(PDO $pdo, int $uid, string $sessionId, int $messageId): void {
  if ($messageId <= 0) return;
  $st = $pdo->prepare(
    'UPDATE stu_console_sessions '
    . 'SET last_message_id=GREATEST(COALESCE(last_message_id,0),?), '
    . 'since_id=GREATEST(COALESCE(since_id,0),?), updated_at=NOW() '
    . 'WHERE id=? AND user_id=?'
  );
  $st->execute([$messageId, $messageId, $sessionId, $uid]);
}

function coreui_console_session_mark_read(PDO $pdo, int $uid, string $sessionId, int $messageId): void {
  if ($messageId <= 0) return;
  $st = $pdo->prepare(
    'UPDATE stu_console_sessions '
    . 'SET last_read_message_id=GREATEST(COALESCE(last_read_message_id,0),?) '
    . 'WHERE id=? AND user_id=?'
  );
  $st->execute([$messageId, $sessionId, $uid]);
}

function coreui_console_session_rename(PDO $pdo, int $uid, string $sessionId, string $title): string {
  $title = trim((string)preg_replace('~\s+~u', ' ', $title));
  if ($title === '') throw new InvalidArgumentException('invalid_title');
  if (function_exists('mb_substr')) $title = mb_substr($title, 0, 64, 'UTF-8');
  else $title = substr($title, 0, 64);
  $st = $pdo->prepare(
    'UPDATE stu_console_sessions SET title=? WHERE id=? AND user_id=? AND archived_at IS NULL'
  );
  $st->execute([$title, $sessionId, $uid]);
  if ($st->rowCount() < 1) coreui_console_session_require($pdo, $uid, $sessionId);
  return $title;
}

function coreui_console_session_auto_title(
  PDO $pdo,
  int $uid,
  string $sessionId,
  string $message
): string {
  $session = coreui_console_session_require($pdo, $uid, $sessionId, true);
  $current = trim((string)($session['title'] ?? ''));
  if ($current !== '' && !preg_match('~^(?:SITZUNG\s+\d+|NEUE SITZUNG)$~iu', $current)) return $current;

  $title = preg_replace('~^@ember\s*~iu', '', trim($message));
  $title = preg_replace('~\[(?:img|file):[^\]]+\]~iu', ' ', (string)$title);
  $title = trim((string)preg_replace('~\s+~u', ' ', (string)$title));
  if ($title === '') $title = 'ANHANG';
  $max = 52;
  $len = function_exists('mb_strlen') ? mb_strlen($title, 'UTF-8') : strlen($title);
  if ($len > $max) {
    $title = function_exists('mb_substr') ? mb_substr($title, 0, $max - 1, 'UTF-8') : substr($title, 0, $max - 1);
    $title = rtrim($title) . '…';
  }
  $st = $pdo->prepare(
    'UPDATE stu_console_sessions SET title=? WHERE id=? AND user_id=? AND title=?'
  );
  $st->execute([$title, $sessionId, $uid, $current]);
  return $st->rowCount() > 0 ? $title : $current;
}

function coreui_console_session_archive(PDO $pdo, int $uid, string $sessionId): void {
  coreui_console_session_require($pdo, $uid, $sessionId);
  $st = $pdo->prepare(
    'UPDATE stu_console_sessions SET archived_at=NOW() WHERE id=? AND user_id=? AND archived_at IS NULL'
  );
  $st->execute([$sessionId, $uid]);
}

function coreui_console_session_restore(PDO $pdo, int $uid, string $sessionId): void {
  coreui_console_session_require($pdo, $uid, $sessionId, true);
  $st = $pdo->prepare(
    'UPDATE stu_console_sessions SET archived_at=NULL, updated_at=NOW() WHERE id=? AND user_id=?'
  );
  $st->execute([$sessionId, $uid]);
}

/**
 * Entfernt eine archivierte Sitzung und alle eindeutig zugeordneten SQL-Daten.
 *
 * Die Funktion erwartet eine bereits gestartete Transaktion. Dadurch kann der
 * Selftest dieselbe produktive Loeschlogik mit Rollback pruefen, waehrend der
 * oeffentliche Wrapper Commit und anschliessende Dateibereinigung uebernimmt.
 */
function coreui_console_session_delete_tx(PDO $pdo, int $uid, string $sessionId, bool $deleteMemories = false): array {
  if (!$pdo->inTransaction()) throw new LogicException('delete_transaction_required');

  $sessionId = coreui_console_session_normalize_id($sessionId);
  if ($uid <= 0 || $sessionId === '') throw new InvalidArgumentException('invalid_session');

  $stSession = $pdo->prepare(
    'SELECT id, archived_at FROM stu_console_sessions WHERE id=? AND user_id=? LIMIT 1 FOR UPDATE'
  );
  $stSession->execute([$sessionId, $uid]);
  $session = $stSession->fetch(PDO::FETCH_ASSOC);
  if (!$session) throw new RuntimeException('session_not_found');
  if (empty($session['archived_at'])) throw new RuntimeException('session_must_be_archived');

  // Alle zugeordneten Jobs sperren. Ein laufender oder noch nicht abgeholter
  // Worker-Job darf niemals unter dem Worker geloescht werden.
  $stJobs = $pdo->prepare(
    "SELECT id, status FROM stu_ember_browse_jobs
      WHERE channel='console' AND recipient_uid=? AND session_id=?
      FOR UPDATE"
  );
  $stJobs->execute([$uid, $sessionId]);
  $jobs = $stJobs->fetchAll(PDO::FETCH_ASSOC) ?: [];
  $browseScreenshotPaths = [];
  foreach ($jobs as $job) {
    if (in_array((string)($job['status'] ?? ''), ['queued', 'running'], true)) {
      throw new RuntimeException('session_busy');
    }
    $jobId = (int)($job['id'] ?? 0);
    if ($jobId > 0) $browseScreenshotPaths[] = 'uploads/ember_browse/job_' . $jobId . '.png';
  }
  // 0.7.38: Deep Research runs of this chat. A run the worker is on keeps the chat like a browse
  // job does; the others go with their sources and activity (rolled back with everything else).
  if (coreui_dr_ready($pdo)) {
    $stDeep = $pdo->prepare("SELECT COUNT(*) FROM stu_deep_research_runs
                              WHERE user_id=? AND session_id=? AND status IN ('queued','running','writing')");
    $stDeep->execute([$uid, $sessionId]);
    if ((int)$stDeep->fetchColumn() > 0) throw new RuntimeException('session_busy');
    coreui_dr_delete_session($pdo, $uid, $sessionId);
  }

  $artifactKeys = [];
  $pythonJobsDeleted = 0;
  $artifactSchemaReady = coreui_console_artifact_schema_ready($pdo);
  if ($artifactSchemaReady) {
    $stPython = $pdo->prepare("SELECT id,status,worker_pid,duration_ms FROM stu_ember_py_jobs WHERE channel='console' AND recipient_uid=? AND session_id=? FOR UPDATE");
    $stPython->execute([$uid, $sessionId]);
    foreach ($stPython->fetchAll(PDO::FETCH_ASSOC) as $job) {
      if (in_array((string)$job['status'], ['queued','running'], true)
          || ($job['status'] === 'error' && $job['worker_pid'] !== null && $job['duration_ms'] === null)) {
        throw new RuntimeException('session_busy');
      }
    }
    $stArtifacts = $pdo->prepare('SELECT storage_key FROM stu_console_artifacts WHERE user_id=? AND session_id=? FOR UPDATE');
    $stArtifacts->execute([$uid, $sessionId]);
    $artifactKeys = $stArtifacts->fetchAll(PDO::FETCH_COLUMN) ?: [];
  }

  // Auch eine laufende Alternative oder Fortsetzung schreibt spaeter noch in
  // diese Sitzung. Sie darf deshalb nicht unter dem Stream geloescht werden.
  $stGenerations = $pdo->prepare(
    "SELECT id FROM stu_console_generation_requests
      WHERE user_id=? AND session_id=? AND status IN ('issued','running') AND expires_at>=NOW()
      LIMIT 1 FOR UPDATE"
  );
  $stGenerations->execute([$uid, $sessionId]);
  if ($stGenerations->fetchColumn()) throw new RuntimeException('session_busy');

  // P05: an active run also owns this session even without a generation action.
  // A stopped/interrupted run can be deleted, but a running one cannot.
  if (coreui_agent_run_schema_ready($pdo)) {
    $stAgent = $pdo->prepare(
      "SELECT run_id FROM stu_console_agent_runs WHERE user_id=? AND session_id=? "
      . "AND status IN ('queued','running') LIMIT 1 FOR UPDATE"
    );
    $stAgent->execute([$uid,$sessionId]);
    if ($stAgent->fetchColumn()) throw new RuntimeException('session_busy');
  }

  // Nur Medien erfassen, die dem Benutzer gehoeren und in genau dieser
  // Sitzung referenziert werden. Ob sie nachher wirklich verwaist sind, wird
  // nach dem Nachrichten-DELETE nochmals innerhalb derselben Transaktion
  // geprueft.
  $stMedia = $pdo->prepare(
    "SELECT DISTINCT cm.uuid, cm.rel_path
       FROM stu_console_media cm
       JOIN (
         SELECT m.file_uuid AS media_uuid
           FROM stu_chat_messages m
          WHERE m.channel='console' AND m.user_id=? AND m.session_id=?
            AND m.file_uuid IS NOT NULL AND m.file_uuid<>''
         UNION
         SELECT a.media_uuid
           FROM stu_console_message_attachments a
           JOIN stu_chat_messages m ON m.id=a.message_id
          WHERE m.channel='console' AND m.user_id=? AND m.session_id=?
       ) refs ON refs.media_uuid=cm.uuid
      WHERE cm.user_id=?"
  );
  $stMedia->execute([$uid, $sessionId, $uid, $sessionId, $uid]);
  $mediaCandidates = $stMedia->fetchAll(PDO::FETCH_ASSOC) ?: [];

  $counts = [
    'reactions_deleted' => 0,
    'browse_frames_deleted' => 0,
    'browse_steps_deleted' => 0,
    'browse_jobs_deleted' => 0,
    'messages_deleted' => 0,
    'media_records_deleted' => 0,
    'memories_deleted' => 0,
  ];

  $stReactions = $pdo->prepare(
    "DELETE r FROM stu_chat_reactions r
       JOIN stu_chat_messages m ON m.id=r.message_id
      WHERE m.channel='console' AND m.user_id=? AND m.session_id=?"
  );
  $stReactions->execute([$uid, $sessionId]);
  $counts['reactions_deleted'] = $stReactions->rowCount();

  $stFrames = $pdo->prepare(
    "DELETE f FROM stu_ember_browse_frames f
       JOIN stu_ember_browse_jobs j ON j.id=f.job_id
      WHERE j.channel='console' AND j.recipient_uid=? AND j.session_id=?"
  );
  $stFrames->execute([$uid, $sessionId]);
  $counts['browse_frames_deleted'] = $stFrames->rowCount();

  $stSteps = $pdo->prepare(
    "DELETE s FROM stu_ember_browse_steps s
       JOIN stu_ember_browse_jobs j ON j.id=s.job_id
      WHERE j.channel='console' AND j.recipient_uid=? AND j.session_id=?"
  );
  $stSteps->execute([$uid, $sessionId]);
  $counts['browse_steps_deleted'] = $stSteps->rowCount();

  // 0.8.56: inputs of the person for a paused job. The worker deletes them as it reads them and at
  // the end of the job; this is the safety net (before migration 061 the table does not exist).
  try {
    $stInputs = $pdo->prepare(
      "DELETE i FROM stu_ember_browse_inputs i
         JOIN stu_ember_browse_jobs j ON j.id=i.job_id
        WHERE j.channel='console' AND j.recipient_uid=? AND j.session_id=?"
    );
    $stInputs->execute([$uid, $sessionId]);
  } catch (PDOException $e) {
    if ((string)$e->getCode() !== '42S02') throw $e;
  }
  // 0.8.94: write requests and the write log of the chat's browser jobs (before migration 066 the
  // tables do not exist).
  foreach (['stu_ember_browse_writes', 'stu_ember_browse_write_log'] as $writeTable) {
    try {
      $stWrites = $pdo->prepare(
        "DELETE w FROM {$writeTable} w
           JOIN stu_ember_browse_jobs j ON j.id=w.job_id
          WHERE j.channel='console' AND j.recipient_uid=? AND j.session_id=?"
      );
      $stWrites->execute([$uid, $sessionId]);
    } catch (PDOException $e) {
      if ((string)$e->getCode() !== '42S02') throw $e;
    }
  }

  $stDeleteJobs = $pdo->prepare(
    "DELETE FROM stu_ember_browse_jobs
      WHERE channel='console' AND recipient_uid=? AND session_id=?"
  );
  $stDeleteJobs->execute([$uid, $sessionId]);
  $counts['browse_jobs_deleted'] = $stDeleteJobs->rowCount();

  if ($artifactSchemaReady) {
    $stDeletePython = $pdo->prepare("DELETE FROM stu_ember_py_jobs WHERE channel='console' AND recipient_uid=? AND session_id=?");
    $stDeletePython->execute([$uid, $sessionId]);
    $pythonJobsDeleted = $stDeletePython->rowCount();
  }

  $stDeleteMessages = $pdo->prepare(
    "DELETE FROM stu_chat_messages
      WHERE channel='console' AND user_id=? AND session_id=?"
  );
  $stDeleteMessages->execute([$uid, $sessionId]);
  $counts['messages_deleted'] = $stDeleteMessages->rowCount();

  $orphanedMediaPaths = [];
  $stMediaRefs = $pdo->prepare(
    'SELECT '
    . '(SELECT COUNT(*) FROM stu_chat_messages WHERE file_uuid=?) + '
    . '(SELECT COUNT(*) FROM stu_console_message_attachments WHERE media_uuid=?)'
  );
  $stDeleteMedia = $pdo->prepare('DELETE FROM stu_console_media WHERE uuid=? AND user_id=? LIMIT 1');
  foreach ($mediaCandidates as $media) {
    $uuid = trim((string)($media['uuid'] ?? ''));
    if ($uuid === '') continue;
    $stMediaRefs->execute([$uuid, $uuid]);
    if ((int)$stMediaRefs->fetchColumn() > 0) continue;
    $stDeleteMedia->execute([$uuid, $uid]);
    if ($stDeleteMedia->rowCount() > 0) {
      $counts['media_records_deleted']++;
      $orphanedMediaPaths[] = (string)($media['rel_path'] ?? '');
    }
  }

  // 0.8.52: the memories Mara noted in this chat, only when the person ticked it in the delete dialog
  // (own memories only; rolled back with everything else when the delete fails).
  if ($deleteMemories) $counts['memories_deleted'] = coreui_memory_origin_delete_chat($pdo, $uid, $sessionId);

  // 0.8.98 (#457): the chat's hidden workspace goes with the chat (ON DELETE CASCADE); its lasting
  // environment (container and folder) is removed by the worker once this transaction is committed.
  if (coreui_chat_workspace_ready($pdo)) {
    $stWorkspace = $pdo->prepare('SELECT id FROM stu_console_projects WHERE user_id=? AND workspace_session_id=?');
    $stWorkspace->execute([$uid, $sessionId]);
    coreui_env_erasure_request($pdo, $stWorkspace->fetchAll(PDO::FETCH_COLUMN) ?: [], 'chat');
  }

  $stDeleteSession = $pdo->prepare(
    'DELETE FROM stu_console_sessions WHERE id=? AND user_id=? AND archived_at IS NOT NULL LIMIT 1'
  );
  $stDeleteSession->execute([$sessionId, $uid]);
  if ($stDeleteSession->rowCount() !== 1) throw new RuntimeException('session_delete_conflict');

  return $counts + ['python_jobs_deleted'=>$pythonJobsDeleted, 'artifact_keys'=>$artifactKeys, 'file_paths' => array_merge($orphanedMediaPaths, $browseScreenshotPaths)];
}

/**
 * Loescht ausschliesslich generierte Console-Dateien unter den bekannten
 * Medien- und Browse-Wurzeln. Traversal, Symlinks nach ausserhalb und
 * beliebige Datenbankpfade werden verworfen.
 */
function coreui_console_session_delete_media_files(array $relativePaths): array {
  $root = dirname(__DIR__);
  // 0.6.39: Mara's images first (var/console_media/images/<uuid>.png, their description next to them).
  $allowedPrefixes = ['var/console_media/images/', 'var/console_media/', 'assets/chat_media/', 'uploads/ember_browse/'];
  $deleted = 0;
  $missing = 0;
  $failed = 0;

  foreach (array_values(array_unique($relativePaths)) as $relativePath) {
    $relativePath = str_replace('\\', '/', trim((string)$relativePath));
    if ($relativePath === '' || preg_match('~[\x00-\x1F\x7F]~', $relativePath)) {
      $failed++;
      continue;
    }
    $allowed = false;
    foreach ($allowedPrefixes as $prefix) {
      if (str_starts_with($relativePath, $prefix)) {
        $tail = substr($relativePath, strlen($prefix));
        $allowed = $tail !== '' && basename($tail) === $tail;
        break;
      }
    }
    if (!$allowed) {
      $failed++;
      continue;
    }

    $path = $root . '/' . $relativePath;
    if (!@file_exists($path)) {
      $missing++;
      continue;
    }
    $realPath = @realpath($path);
    $basePath = @realpath(dirname($path));
    if ($realPath === false || $basePath === false || dirname($realPath) !== $basePath || !@is_file($realPath)) {
      $failed++;
      continue;
    }
    if (@unlink($realPath)) $deleted++;
    else $failed++;
    if (preg_match('~^var/console_media/images/([a-f0-9]{32})\.png$~D', $relativePath, $image) === 1) {
      $description = $basePath . '/' . $image[1] . '.json';
      if (@is_file($description) && !@is_link($description) && @unlink($description)) $deleted++;
    }
  }

  return ['files_deleted'=>$deleted, 'files_missing'=>$missing, 'files_failed'=>$failed];
}

function coreui_console_session_delete(PDO $pdo, int $uid, string $sessionId, bool $deleteMemories = false): array {
  if ($pdo->inTransaction()) throw new LogicException('delete_nested_transaction');
  // 0.6.9: a run whose worker is gone no longer keeps the chat "busy" for ever.
  if (function_exists('coreui_agent_run_reap_stale')) {
    coreui_agent_run_reap_stale($pdo, $uid, coreui_console_session_normalize_id($sessionId));
  }
  $pdo->beginTransaction();
  try {
    $result = coreui_console_session_delete_tx($pdo, $uid, $sessionId, $deleteMemories);
    $pdo->commit();
  } catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    throw $e;
  }

  // 0.5.77: the summary and the Markdown archive go with the chat.
  coreui_compact_forget($pdo, $uid, coreui_console_session_normalize_id($sessionId));
  $artifactKeys = is_array($result['artifact_keys'] ?? null) ? $result['artifact_keys'] : [];
  unset($result['artifact_keys']);
  $artifactFiles = coreui_console_artifact_delete_files($artifactKeys);
  $paths = is_array($result['file_paths'] ?? null) ? $result['file_paths'] : [];
  unset($result['file_paths']);
  $files = coreui_console_session_delete_media_files($paths);
  return $result + $files + $artifactFiles;
}
