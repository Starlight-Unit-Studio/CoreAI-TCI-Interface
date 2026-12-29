<?php
declare(strict_types=1);

/*
 * CoreAI 0.8.52: where a memory comes from (migration 060).
 *   source_kind 'chat': Mara noted it in a conversation; source_session_id is that chat, or the chat
 *                       that last confirmed it.
 *   source_kind 'manual': the person entered it under Settings > Memory.
 *   source_kind 'admin': entered by an owner or admin under Admin Core > Memory.
 *   NULL: stored before 0.8.52, origin unknown.
 * A chat's memories are deleted with the chat only when the person ticks that in the delete dialog.
 * Only the account's own memories (scope user, or character of its own characters, or since 0.9.64
 * those of its personal TCI) are counted or deleted here, never global ones.
 */

const COREUI_MEMORY_ORIGIN_KINDS = ['chat', 'manual', 'admin'];

/** Migration 060 is in place (both columns readable). */
function coreui_memory_origin_ready(PDO $pdo): bool {
  try {
    return $pdo->query('SELECT source_kind, source_session_id FROM ember_memories LIMIT 0') !== false;
  } catch (Throwable $e) {
    return false;
  }
}

/** A stored kind as one of the known values, or '' for an unknown or legacy entry (pure). */
function coreui_memory_origin_kind($kind): string {
  $kind = strtolower(trim((string)$kind));
  return in_array($kind, COREUI_MEMORY_ORIGIN_KINDS, true) ? $kind : '';
}

/** SQL for the account's own memories; binds the user id three times. */
function coreui_memory_origin_own_sql(): string {
  return "((scope = 'user' AND user_id = ?) OR (scope = 'character' AND character_id IN "
    . '(SELECT id FROM stu_characters WHERE user_id = ?)) OR ' . coreui_memory_tci_own_sql() . ')';
}

/**
 * 0.9.64: what the account's personal TCI noted about it (api/personal_tci_store.php): scope
 * 'character', the TCI's id ('tci_' and 24 hex digits) and this account. Binds the user id once.
 */
function coreui_memory_tci_own_sql(): string {
  return "(scope = 'character' AND user_id = ? AND character_id LIKE 'tci!_%' ESCAPE '!')";
}

/** How many of the account's own memories came from this chat. */
function coreui_memory_origin_chat_count(PDO $pdo, int $uid, string $sessionId): int {
  if ($uid <= 0 || $sessionId === '' || !coreui_memory_origin_ready($pdo)) return 0;
  $st = $pdo->prepare(
    "SELECT COUNT(*) FROM ember_memories WHERE source_kind = 'chat' AND source_session_id = ? AND "
    . coreui_memory_origin_own_sql()
  );
  $st->execute([$sessionId, $uid, $uid, $uid]);
  return (int)$st->fetchColumn();
}

/** Deletes the account's own memories that came from this chat; returns how many. */
function coreui_memory_origin_delete_chat(PDO $pdo, int $uid, string $sessionId): int {
  if ($uid <= 0 || $sessionId === '' || !coreui_memory_origin_ready($pdo)) return 0;
  $st = $pdo->prepare(
    "DELETE FROM ember_memories WHERE source_kind = 'chat' AND source_session_id = ? AND "
    . coreui_memory_origin_own_sql()
  );
  $st->execute([$sessionId, $uid, $uid, $uid]);
  return $st->rowCount();
}

/**
 * The origin of each listed memory for Settings > Memory: kind, and for a chat its title, whether it
 * still exists and whether it is archived. Only the account's own chats are looked up (pure apart
 * from the one query; the list arrives already limited to what the account may see).
 */
function coreui_memory_origin_annotate(PDO $pdo, int $uid, array $items): array {
  $ready = coreui_memory_origin_ready($pdo);
  $sessions = [];
  if ($ready) {
    $ids = [];
    foreach ($items as $item) {
      $sid = trim((string)($item['source_session_id'] ?? ''));
      if ($sid !== '') $ids[$sid] = true;
    }
    if ($ids) {
      $ids = array_keys($ids);
      $st = $pdo->prepare('SELECT id, title, archived_at FROM stu_console_sessions WHERE user_id = ? AND id IN ('
        . implode(',', array_fill(0, count($ids), '?')) . ')');
      $st->execute(array_merge([$uid], $ids));
      foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) $sessions[(string)$row['id']] = $row;
    }
  }
  foreach ($items as &$item) {
    $kind = $ready ? coreui_memory_origin_kind($item['source_kind'] ?? '') : '';
    $sid = trim((string)($item['source_session_id'] ?? ''));
    $origin = ['kind' => $kind === '' ? 'unknown' : $kind];
    if ($kind === 'chat') {
      $chat = $sid !== '' ? ($sessions[$sid] ?? null) : null;
      // Another account's chat id is never shown; for this account it reads like a deleted chat.
      $origin['chat'] = $chat === null ? null : [
        'id' => $sid,
        'title' => (string)($chat['title'] ?? ''),
        'archived' => !empty($chat['archived_at']),
      ];
      $origin['chat_deleted'] = $sid !== '' && $chat === null;
    }
    $item['origin'] = $origin;
    unset($item['source_kind'], $item['source_session_id']);
  }
  unset($item);
  return $items;
}
