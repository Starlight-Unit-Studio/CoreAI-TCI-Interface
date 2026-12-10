<?php
declare(strict_types=1);

require_once __DIR__ . '/context_capabilities.php';
require_once __DIR__ . '/ollama_metadata.php';

/** Local, logical Core choice; the configured server default has its own identity. */
function coreui_core_context_key(string $choice, string $default): ?string {
  $model = trim($choice !== '' ? $choice : $default);
  if (!coreui_model_name_valid($model) || str_starts_with(strtolower($model), 'extern:')
      || preg_match('~(?:^|[:._-])cloud(?:$|[:._-])~i', $model)) return null;
  return coreui_ollama_model_key($model);
}

function coreui_core_context_ready(PDO $pdo): bool {
  try {
    $pdo->query('SELECT user_id, core_name, num_ctx FROM stu_user_core_contexts LIMIT 0');
    return true;
  } catch (Throwable $e) { return false; }
}

/** A missing preference means Core default, never another Core's window. */
function coreui_core_context_read(PDO $pdo, int $uid, ?string $key): ?int {
  if ($uid <= 0 || $key === null) return null;
  $st = $pdo->prepare('SELECT num_ctx FROM stu_user_core_contexts WHERE user_id = ? AND core_name = ?');
  $st->execute([$uid, $key]);
  return coreui_context_tokens($st->fetchColumn());
}

/** Explicit Core default forgets a former override; no synthetic model defaults. */
function coreui_core_context_write(PDO $pdo, int $uid, ?string $key, ?int $tokens): void {
  if ($key === null) return;
  // An untagged 160-character model gains seven characters when canonicalized.
  $choice = str_ends_with($key, ':latest') ? substr($key, 0, -7) : $key;
  if ($uid <= 0 || coreui_core_context_key($choice, '') !== $key
      || ($tokens !== null && coreui_context_tokens($tokens) !== $tokens)) {
    throw new InvalidArgumentException('invalid_core_context');
  }
  if ($tokens === null) {
    $st = $pdo->prepare('DELETE FROM stu_user_core_contexts WHERE user_id = ? AND core_name = ?');
    $st->execute([$uid, $key]);
    return;
  }
  $st = $pdo->prepare('INSERT INTO stu_user_core_contexts (user_id, core_name, num_ctx) VALUES (?, ?, ?) '
    . 'ON DUPLICATE KEY UPDATE num_ctx = VALUES(num_ctx), updated_at = CURRENT_TIMESTAMP');
  $st->execute([$uid, $key, $tokens]);
}

/** Preserve an installation's current explicit choice on its first post-upgrade switch. */
function coreui_core_context_seed(PDO $pdo, int $uid, array $current, string $default): void {
  $key = coreui_core_context_key((string)($current['model_override'] ?? ''), $default);
  $tokens = coreui_context_tokens($current['num_ctx'] ?? null);
  if ($tokens !== null && coreui_core_context_read($pdo, $uid, $key) === null) {
    coreui_core_context_write($pdo, $uid, $key, $tokens);
  }
}

/** The profile and its remembered window commit together; callers retain outer transactions. */
function coreui_core_context_transaction(PDO $pdo, int $uid, bool $enabled, callable $action): mixed {
  if (!$enabled) return $action([]);
  $own = !$pdo->inTransaction();
  $savepoint = 'coreui_context_' . bin2hex(random_bytes(6));
  if ($own) $pdo->beginTransaction();
  else $pdo->exec('SAVEPOINT ' . $savepoint);
  try {
    $sql = 'SELECT model_override, num_ctx FROM stu_user_ai_settings WHERE user_id = ?';
    if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'sqlite') $sql .= ' FOR UPDATE';
    $st = $pdo->prepare($sql);
    $st->execute([$uid]);
    $current = $st->fetch(PDO::FETCH_ASSOC);
    $result = $action(is_array($current) ? $current : []);
    if ($own) $pdo->commit();
    else $pdo->exec('RELEASE SAVEPOINT ' . $savepoint);
    return $result;
  } catch (Throwable $e) {
    if ($pdo->inTransaction()) {
      if ($own) $pdo->rollBack();
      else {
        $pdo->exec('ROLLBACK TO SAVEPOINT ' . $savepoint);
        $pdo->exec('RELEASE SAVEPOINT ' . $savepoint);
      }
    }
    throw $e;
  }
}
