<?php
declare(strict_types=1);

require_once __DIR__ . '/context_time.php';

/** Protected, immutable Markdown versions belonging to one account + chat. */
const COREUI_PLAN_DRAFT_MARKER = '<!-- COREUI_PLAN_DRAFT -->';

function coreui_plan_is_draft_markdown(string $markdown): bool {
  return str_starts_with($markdown, COREUI_PLAN_DRAFT_MARKER);
}

function coreui_plan_schema_ready(PDO $pdo): bool {
  try {
    $pdo->query('SELECT id,user_id,session_id,source_turn_id,response_message_id,version,title,markdown,byte_size,sha256 FROM stu_console_project_plans LIMIT 0');
    return true;
  } catch (Throwable $e) { return false; }
}

function coreui_plan_latest(PDO $pdo, int $uid, string $sessionId): ?array {
  if ($uid <= 0 || !preg_match('~^[A-Za-z0-9_-]{8,40}$~D', $sessionId)
      || !coreui_plan_schema_ready($pdo)) return null;
  $st = $pdo->prepare('SELECT id,version,title,markdown,byte_size,sha256 FROM stu_console_project_plans
    WHERE user_id=? AND session_id=? ORDER BY created_at DESC,version DESC LIMIT 1');
  $st->execute([$uid,$sessionId]);
  $row = $st->fetch(PDO::FETCH_ASSOC);
  return is_array($row) ? $row : null;
}

/**
 * #374 (0.9.28): in a journaled plan step (api/console_native_tools.php) the version is fenced like a project file
 * write: the open plan claim is locked first, and the version and the claim's marker (the plan store's own receipt,
 * coreui_task_journal_plan_commit) are one transaction. A claim that is no longer open refuses the write with
 * task_step_closed. $fence is the open plan claim; without one, the request's own (coreui_task_journal_plan_fence).
 */
function coreui_plan_save(
  PDO $pdo, int $uid, string $sessionId, int $turnId,
  string $markdown, bool $append = false, ?array $fence = null
): array {
  if ($uid <= 0 || $turnId <= 0 || !preg_match('~^[A-Za-z0-9_-]{8,40}$~D', $sessionId)
      || !coreui_plan_schema_ready($pdo)) throw new RuntimeException('plan_schema_missing');
  if (preg_match('//u', $markdown) !== 1 || str_contains($markdown, "\0"))
    throw new InvalidArgumentException('plan_invalid_utf8');
  $markdown = trim($markdown);
  if ($markdown === '' || strlen($markdown) > 262144) throw new InvalidArgumentException('plan_size_invalid');
  // The trigger must really be this user's private message in this chat.
  $check = $pdo->prepare("SELECT id FROM stu_chat_messages WHERE id=? AND user_id=? AND session_id=?
    AND channel='console' AND deleted_at IS NULL LIMIT 1");
  $check->execute([$turnId,$uid,$sessionId]);
  if (!$check->fetchColumn()) throw new RuntimeException('plan_turn_unowned');
  $fence ??= function_exists('coreui_task_journal_plan_fence') ? coreui_task_journal_plan_fence($uid,$sessionId) : null;
  if ($fence === null) return coreui_plan_insert($pdo,$uid,$sessionId,$turnId,$markdown,$append);
  if (!function_exists('coreui_task_journal_plan_lock') || ($fence['uid'] ?? null) !== $uid
      || ($fence['session'] ?? null) !== $sessionId) throw new RuntimeException('task_step_closed');
  $outer = $pdo->inTransaction();
  if ($outer) $pdo->exec('SAVEPOINT coreui_plan_save');
  else $pdo->beginTransaction();
  try {
    $prior = coreui_task_journal_plan_lock($pdo,$fence);
    $saved = coreui_plan_insert($pdo,$uid,$sessionId,$turnId,$markdown,$append);
    coreui_task_journal_plan_commit($pdo,$fence,$prior,$saved,!coreui_plan_is_draft_markdown($saved['markdown']));
    if ($outer) $pdo->exec('RELEASE SAVEPOINT coreui_plan_save');
    else $pdo->commit();
    return $saved;
  } catch (Throwable $e) {
    if ($outer) $pdo->exec('ROLLBACK TO SAVEPOINT coreui_plan_save');
    elseif ($pdo->inTransaction()) $pdo->rollBack();
    throw $e;
  }
}

/** The new immutable version itself (coreui_plan_save checks the request and its fence first). */
function coreui_plan_insert(PDO $pdo, int $uid, string $sessionId, int $turnId, string $markdown, bool $append): array {
  $previous = coreui_plan_latest($pdo,$uid,$sessionId);
  if ($append && !$previous) throw new RuntimeException('plan_not_found');
  if ($append) {
    $markdown = rtrim((string)$previous['markdown']) . "\n\n" . $markdown;
    if (strlen($markdown) > 262144) throw new InvalidArgumentException('plan_size_invalid');
  }
  $version = $previous === null ? 1 : ((int)$previous['version'] + 1);
  $title = 'Projektplan';
  $titleSource = coreui_plan_is_draft_markdown($markdown)
    ? ltrim(substr($markdown, strlen(COREUI_PLAN_DRAFT_MARKER))) : $markdown;
  if (preg_match('~^#\s+([^\r\n]{1,160})~u', $titleSource, $m)) {
    $title = trim((string)$m[1]);
  } elseif ($previous !== null) {
    $title = (string)$previous['title'];
  }
  if (mb_strlen($title, 'UTF-8') > 160) $title = mb_substr($title,0,160,'UTF-8');
  $id = bin2hex(random_bytes(16));
  $sha = hash('sha256',$markdown);
  $stmt = $pdo->prepare('INSERT INTO stu_console_project_plans
    (id,user_id,session_id,source_turn_id,response_message_id,version,title,markdown,byte_size,sha256,created_at)
    VALUES (?,?,?,?,NULL,?,?,?,?,?,NOW())');
  $stmt->execute([$id,$uid,$sessionId,$turnId,$version,$title,$markdown,strlen($markdown),$sha]);
  return ['id'=>$id,'version'=>$version,'title'=>$title,'markdown'=>$markdown,'sha256'=>$sha,
    'byte_size'=>strlen($markdown)];
}

/**
 * Recover the originating USER message of the current plan's continuous
 * Markdown lineage. Later "Continue" turns may save more immutable versions,
 * but they do not replace the user's original project-building instruction.
 *
 * Each older version must belong to the same private chat, pass its stored
 * content checksum, and be the exact predecessor/prefix of the next version.
 * A separate, rewritten project plan therefore starts a new intent lineage.
 * No model text or plan title becomes an authorization on its own.
 */
function coreui_plan_origin_request(
  PDO $pdo, int $uid, string $sessionId, array $plan
): ?array {
  if ($uid <= 0 || !preg_match('~^[A-Za-z0-9_-]{8,40}$~D',$sessionId)
      || !coreui_plan_schema_ready($pdo)) return null;
  $version = (int)($plan['version'] ?? 0);
  $latest = (string)($plan['markdown'] ?? '');
  if ($version <= 0 || $latest === ''
      || strlen($latest) !== (int)($plan['byte_size'] ?? -1)
      || !hash_equals((string)($plan['sha256'] ?? ''),hash('sha256',$latest))) return null;
  try {
    $q = $pdo->prepare('SELECT version,source_turn_id,markdown,byte_size,sha256
      FROM stu_console_project_plans WHERE user_id=? AND session_id=?
        AND version<=? ORDER BY version DESC');
    $q->execute([$uid,$sessionId,$version]);
    $candidate = null;
    $nextBody = null;
    $expectVersion = $version;
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $row) {
      if ((int)$row['version'] !== $expectVersion) break;
      $md = (string)$row['markdown'];
      if (strlen($md) !== (int)$row['byte_size']
          || !hash_equals((string)$row['sha256'],hash('sha256',$md))) break;
      $body = coreui_plan_is_draft_markdown($md)
        ? trim(substr($md,strlen(COREUI_PLAN_DRAFT_MARKER))) : trim($md);
      if ($body === '') break;
      if ($nextBody === null) {
        if ($md !== $latest) return null;
      } elseif ($nextBody !== $body
          && !str_starts_with($nextBody,$body . "\n")) break;
      $candidate = (int)$row['source_turn_id'];
      $nextBody = $body;
      $expectVersion--;
    }
    if (!$candidate || $candidate <= 0) return null;
    $q = $pdo->prepare("SELECT message FROM stu_chat_messages
      WHERE id=? AND user_id=? AND session_id=? AND channel='console'
        AND deleted_at IS NULL LIMIT 1");
    $q->execute([$candidate,$uid,$sessionId]);
    $message = trim((string)$q->fetchColumn());
    if ($message === '' || strlen($message) > 12000 || preg_match('//u',$message)!==1) return null;
    return ['turn_id'=>$candidate,'message'=>$message];
  } catch (Throwable $e) {
    return null;
  }
}

/** Link plan versions created during this turn to the actual Mara response. */
function coreui_plan_bind_response(PDO $pdo, int $uid, string $sessionId,
                                    int $turnId, int $responseId): void {
  if ($uid <= 0 || $turnId <= 0 || $responseId <= 0 || !coreui_plan_schema_ready($pdo)) return;
  $stmt = $pdo->prepare("UPDATE stu_console_project_plans SET response_message_id=?
    WHERE user_id=? AND session_id=? AND source_turn_id=? AND response_message_id IS NULL
      AND EXISTS (SELECT 1 FROM stu_chat_messages m WHERE m.id=? AND m.user_id=?
        AND m.session_id=? AND m.channel='console' AND m.reply_to_id=?)");
  $stmt->execute([$responseId,$uid,$sessionId,$turnId,$responseId,$uid,$sessionId,$turnId]);
}

/** Download cards use existing artifact renderer but their own guarded endpoint. */
function coreui_plan_artifact_map(PDO $pdo, int $uid, array $responseIds): array {
  if ($uid <= 0 || $responseIds === [] || !coreui_plan_schema_ready($pdo)) return [];
  $ids = array_values(array_unique(array_filter(array_map('intval',$responseIds),
    static fn(int $n): bool => $n > 0)));
  if (!$ids) return [];
  $out = [];
  foreach (array_chunk($ids,100) as $chunk) {
    $st = $pdo->prepare('SELECT id,response_message_id,version,title,byte_size,sha256
      FROM stu_console_project_plans WHERE user_id=? AND response_message_id IN ('
      . implode(',',array_fill(0,count($chunk),'?')) . ') ORDER BY created_at,id');
    $st->execute(array_merge([$uid],$chunk));
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
      $m = (int)$row['response_message_id'];
      $name = 'projektplan-v' . (int)$row['version'] . '.md';
      $out[$m][] = ['id'=>(string)$row['id'], 'name'=>$name,
        'mime_type'=>'text/markdown', 'size_bytes'=>(int)$row['byte_size'],
        'sha256'=>(string)$row['sha256'],'partial'=>false,'available'=>true,'kind'=>'plan'];
    }
  }
  return $out;
}

/** Keep the prompt bounded but preserve complete bytes in the download store. */
function coreui_plan_prompt_block(PDO $pdo, int $uid, string $sessionId, int $maxChars = 3200): string {
  $plan = coreui_plan_latest($pdo,$uid,$sessionId);
  if (!$plan) return '';
  $body = (string)$plan['markdown'];
  // Do not turn every ordinary chat exchange into a giant plan re-prompt.
  // The original Markdown remains complete in persistent storage/downloads.
  // A small local context window gets a proportionally shorter excerpt.
  $isDraft = coreui_plan_is_draft_markdown($body);
  $maxChars = max(800, $maxChars);
  $cut = strlen($body) > $maxChars;
  if ($cut) $body = mb_strcut($body,0,intdiv($maxChars * 11, 16),'UTF-8')
    . "\n[MITTELTEIL NICHT IM KONTEXT]\n"
    . mb_strcut($body,strlen($body) - intdiv($maxChars * 7, 32),null,'UTF-8');
  // 0.8.53: when this version was saved; an old plan is history, not today's task.
  $saved = coreui_context_times($pdo, 'plan', $uid, [(string)$plan['id']])[(string)$plan['id']] ?? null;
  return "\n\n[DAUERHAFT GESPEICHERTER PROJEKTPLAN v".(int)$plan['version']."]\n"
    . "Titel: ".(string)$plan['title']."\n"
    . ($saved !== null ? "Gespeichert: ".coreui_context_stamp($saved, coreui_context_now())."\n" : "")
    . "Datei bytegenau gespeichert: ".(int)$plan['byte_size']." Bytes. "
    . ($isDraft ? "STATUS: UNVOLLSTAENDIGER ENTWURF, noch nicht zum Bau freigegeben. "
      . "Nicht behaupten, dass der Plan abgeschlossen ist.\n" : "")
    . ($cut ? "Der folgende Text ist NUR EIN AUSZUG; fehlende Abschnitte nicht erfinden.\n"
      : "Vollstaendiger Inhalt:\n")
    . $body . "\n[ENDE PROJEKTPLAN]\n";
}
