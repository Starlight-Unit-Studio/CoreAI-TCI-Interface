<?php
declare(strict_types=1);
require_once __DIR__ . '/console_task_goals.php';

function coreui_task_goals_schema_ready(PDO $pdo): bool {
  try { $pdo->query('SELECT run_id,user_id,session_id,turn_id,source_sha256,manifest_sha256,manifest_json FROM stu_console_task_goals LIMIT 0'); return true; }
  catch (Throwable $e) { return false; }
}

function coreui_task_goals_source(PDO $pdo, int $uid, string $session, string $run): ?array {
  $q = $pdo->prepare('SELECT j.turn_id,m.message,r.status,r.cancel_requested_at FROM stu_console_task_journal j '
    . 'JOIN stu_console_agent_runs r ON r.run_id=j.run_id AND r.user_id=j.user_id AND r.session_id=j.session_id '
    . 'JOIN stu_chat_messages m ON m.id=j.turn_id AND m.user_id=j.user_id AND m.session_id=j.session_id '
    . "AND m.channel='console' AND m.deleted_at IS NULL WHERE j.run_id=? AND j.user_id=? AND j.session_id=? LIMIT 1");
  $q->execute([$run,$uid,$session]);
  $row = $q->fetch(PDO::FETCH_ASSOC);
  return is_array($row) ? $row : null;
}

/** A run's obligations are immutable; a model cannot remove an inconvenient failed goal. */
function coreui_task_goals_save(PDO $pdo, int $uid, string $session, string $run, array $input, array $allowed): array {
  if (!coreui_task_journal_valid_ref($uid,$session,$run)) throw new RuntimeException('task_goals_scope_invalid');
  if (!coreui_task_goals_schema_ready($pdo)) throw new RuntimeException('missing_schema_064');
  $manifest = coreui_task_goals_normalise($input, $allowed);
  $source = coreui_task_goals_source($pdo,$uid,$session,$run);
  if ($source === null || $source['status'] !== 'running' || $source['cancel_requested_at'] !== null) {
    throw new RuntimeException('task_goals_run_inactive');
  }
  $json = json_encode($manifest, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
  $sha = hash('sha256',$json); $sourceSha = hash('sha256',(string)$source['message']);
  $q = $pdo->prepare('INSERT IGNORE INTO stu_console_task_goals '
    . '(run_id,user_id,session_id,turn_id,source_sha256,manifest_sha256,manifest_json) VALUES (?,?,?,?,?,?,?)');
  $q->execute([$run,$uid,$session,(int)$source['turn_id'],$sourceSha,$sha,$json]);
  $stored = coreui_task_goals_load($pdo,$uid,$session,$run);
  if ($stored === null || !hash_equals((string)$stored['manifest_sha256'],$sha)
      || !hash_equals((string)$stored['source_sha256'],$sourceSha)) throw new RuntimeException('task_goals_locked');
  return $manifest;
}

function coreui_task_goals_load(PDO $pdo, int $uid, string $session, string $run): ?array {
  if (!coreui_task_journal_valid_ref($uid,$session,$run)) return null;
  $q = $pdo->prepare('SELECT turn_id,source_sha256,manifest_sha256,manifest_json FROM stu_console_task_goals '
    . 'WHERE run_id=? AND user_id=? AND session_id=? LIMIT 1');
  $q->execute([$run,$uid,$session]); $row = $q->fetch(PDO::FETCH_ASSOC);
  return is_array($row) ? $row : null;
}

/** Null means unverifiable storage; absence is distinct from a registered but incomplete manifest. */
function coreui_task_goals_progress(PDO $pdo, int $uid, string $session, string $run): ?array {
  if (!coreui_task_goals_schema_ready($pdo)) return null;
  $row = coreui_task_goals_load($pdo,$uid,$session,$run);
  if ($row === null) return ['present'=>false,'complete'=>true,'goals'=>[]];
  $source = coreui_task_goals_source($pdo,$uid,$session,$run);
  if ($source === null || !hash_equals((string)$row['source_sha256'],hash('sha256',(string)$source['message']))
      || !hash_equals((string)$row['manifest_sha256'],hash('sha256',(string)$row['manifest_json']))) return null;
  $manifest = json_decode((string)$row['manifest_json'],true);
  if (!is_array($manifest) || ($manifest['version'] ?? 0) !== 1) return null;
  $q = $pdo->prepare('SELECT step_no,tool_name,input_sha256,state,proof_json FROM stu_console_task_actions '
    . 'WHERE run_id=? AND user_id=? AND session_id=? ORDER BY step_no');
  $q->execute([$run,$uid,$session]); $receipts=[];
  foreach ($q->fetchAll(PDO::FETCH_ASSOC) ?: [] as $receipt) {
    $receipt['proof'] = json_decode((string)($receipt['proof_json'] ?? '{}'),true);
    $receipts[] = $receipt;
  }
  $needsFiles=count(array_filter($manifest['goals'] ?? [],static fn(array $g): bool => in_array($g['kind'] ?? '', ['file','readback'],true))) > 0;
  $project = $needsFiles ? coreui_pftools_project($pdo,$uid,$session) : '';
  $files=[];
  if ($project !== '') foreach ((coreui_pfiles_list($pdo,$uid,$project)['files'] ?? []) as $file) {
    $files[(string)$file['path']] = $file;
  }
  return ['present'=>true] + coreui_task_goals_evaluate($manifest,$receipts,$files);
}
