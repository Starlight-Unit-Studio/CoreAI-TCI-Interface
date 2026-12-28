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

/**
 * A run's obligations are immutable; a model cannot remove an inconvenient failed goal.
 * #374 (0.9.35): $fence is the open goals claim of the task step (coreui_task_journal_goals_fence). The manifest and
 * the step's marker on the claim are written in one transaction, after the claim is locked first; a claim that is no
 * longer open saves nothing. Without a fence nothing is checked.
 * #374 (0.9.43): a new plan is version 2 and maps every part of the run's request (the source turn read in the same
 * transaction) to a goal or to its context (coreui_task_goals_cover); a stored version 1 plan of an earlier run still
 * counts as it is.
 */
function coreui_task_goals_save(PDO $pdo, int $uid, string $session, string $run, array $input, array $allowed,
    ?array $fence = null): array {
  if (!coreui_task_journal_valid_ref($uid,$session,$run)) throw new RuntimeException('task_goals_scope_invalid');
  if (!coreui_task_goals_schema_ready($pdo)) throw new RuntimeException('missing_schema_064');
  $graph = coreui_task_goals_normalise($input, $allowed);
  $manifest = null;
  coreui_task_goals_atomic($pdo, static function () use ($pdo, $uid, $session, $run, $input, $graph, $fence, &$manifest): void {
    if ($fence !== null) {
      if (!function_exists('coreui_task_journal_goals_lock') || ($fence['uid'] ?? null) !== $uid
          || ($fence['session'] ?? null) !== $session || ($fence['run'] ?? null) !== $run) throw new RuntimeException('task_step_closed');
      coreui_task_journal_goals_lock($pdo, $fence);
    }
    $source = coreui_task_goals_source($pdo,$uid,$session,$run);
    if ($source === null || $source['status'] !== 'running' || $source['cancel_requested_at'] !== null) {
      throw new RuntimeException('task_goals_run_inactive');
    }
    $manifest = coreui_task_goals_cover($input, $graph, (string)$source['message']);
    $json = json_encode($manifest, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    $sha = hash('sha256',$json);
    $sourceSha = hash('sha256',(string)$source['message']);
    $q = $pdo->prepare('INSERT IGNORE INTO stu_console_task_goals '
      . '(run_id,user_id,session_id,turn_id,source_sha256,manifest_sha256,manifest_json) VALUES (?,?,?,?,?,?,?)');
    $q->execute([$run,$uid,$session,(int)$source['turn_id'],$sourceSha,$sha,$json]);
    $saved = $q->rowCount() === 1;
    $stored = coreui_task_goals_load($pdo,$uid,$session,$run);
    if ($stored === null || !hash_equals((string)$stored['manifest_sha256'],$sha)
        || !hash_equals((string)$stored['source_sha256'],$sourceSha)) throw new RuntimeException('task_goals_locked');
    if ($fence !== null) coreui_task_journal_goals_commit($pdo, $fence, $sha, count($manifest['goals']), $saved);
  });
  return $manifest;
}

/** #374 (0.9.35): the goals store's write in its own transaction, or a savepoint of the caller's. */
function coreui_task_goals_atomic(PDO $pdo, callable $work): void {
  $outer = $pdo->inTransaction();
  if ($outer) $pdo->exec('SAVEPOINT coreui_task_goals');
  else $pdo->beginTransaction();
  try {
    $work();
    if ($outer) $pdo->exec('RELEASE SAVEPOINT coreui_task_goals');
    else $pdo->commit();
  } catch (Throwable $e) {
    if ($outer) $pdo->exec('ROLLBACK TO SAVEPOINT coreui_task_goals');
    elseif ($pdo->inTransaction()) $pdo->rollBack();
    throw $e;
  }
}

function coreui_task_goals_load(PDO $pdo, int $uid, string $session, string $run): ?array {
  if (!coreui_task_journal_valid_ref($uid,$session,$run)) return null;
  $q = $pdo->prepare('SELECT turn_id,source_sha256,manifest_sha256,manifest_json FROM stu_console_task_goals '
    . 'WHERE run_id=? AND user_id=? AND session_id=? LIMIT 1');
  $q->execute([$run,$uid,$session]); $row = $q->fetch(PDO::FETCH_ASSOC);
  return is_array($row) ? $row : null;
}

/**
 * #374 (0.9.44): a run that wrote or changed project files (a verified pfile_write or pfile_edit receipt) and has
 * registered no goals. Returns the parts of its request with their words, for the Core's one request for the plan
 * before it finishes; null when the run changed no files, has a plan or cannot be read.
 * #374 (0.9.47): also the files those receipts name that are still in the project, in the order they were first
 * written, for the plan drafted from the proven steps (coreui_task_goals_draft()).
 */
function coreui_task_goals_missing(PDO $pdo, int $uid, string $session, string $run): ?array {
  if (!coreui_task_journal_valid_ref($uid,$session,$run) || !coreui_task_goals_schema_ready($pdo)) return null;
  $q = $pdo->prepare('SELECT step_no,proof_json FROM stu_console_task_actions WHERE run_id=? AND user_id=? AND session_id=? '
    . "AND state='verified' AND tool_name IN ('pfile_write','pfile_edit') ORDER BY step_no");
  $q->execute([$run,$uid,$session]);
  $writes = $q->fetchAll(PDO::FETCH_ASSOC) ?: [];
  if ($writes === [] || coreui_task_goals_load($pdo,$uid,$session,$run) !== null) return null;
  $source = coreui_task_goals_source($pdo,$uid,$session,$run);
  if ($source === null) return null;
  $parts = [];
  foreach (coreui_task_goals_parts((string)$source['message'])['parts'] as $part) {
    $text = $part['text'];
    $parts[] = ['id'=>$part['id'], 'text'=>mb_strlen($text) > 160 ? mb_substr($text, 0, 160) . '…' : $text];
  }
  $files = [];
  foreach ($writes as $write) {
    $proof = json_decode((string)($write['proof_json'] ?? ''), true);
    $path = is_array($proof) && ($proof['verified'] ?? false) === true ? ($proof['file_path'] ?? null) : null;
    if (is_string($path) && $path !== '' && !in_array($path, $files, true)) $files[] = $path;
  }
  // A file no longer in the project could never be proven; without the file list the receipts' paths stay.
  try {
    $current = function_exists('coreui_pfiles_task_files') ? array_column(coreui_pfiles_task_files($pdo,$uid,$session), 'path') : null;
  } catch (Throwable $e) { $current = null; }
  if (is_array($current)) $files = array_values(array_filter($files, static fn(string $f): bool => in_array($f, $current, true)));
  return ['parts'=>$parts, 'files'=>$files];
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
  if (!is_array($manifest) || !in_array($manifest['version'] ?? 0, [1,2], true)) return null;
  $q = $pdo->prepare('SELECT step_no,tool_name,input_sha256,state,proof_json FROM stu_console_task_actions '
    . 'WHERE run_id=? AND user_id=? AND session_id=? ORDER BY step_no');
  $q->execute([$run,$uid,$session]); $receipts=[];
  foreach ($q->fetchAll(PDO::FETCH_ASSOC) ?: [] as $receipt) {
    $receipt['proof'] = json_decode((string)($receipt['proof_json'] ?? '{}'),true);
    $receipts[] = $receipt;
  }
  $needsFiles=count(array_filter($manifest['goals'] ?? [],static fn(array $g): bool => in_array($g['kind'] ?? '', ['file','readback'],true))) > 0;
  $files=[];
  foreach (($needsFiles ? coreui_pfiles_task_files($pdo,$uid,$session) : []) as $file) {
    $files[(string)$file['path']] = $file;
  }
  $result = ['present'=>true] + coreui_task_goals_evaluate($manifest,$receipts,$files);
  // #374 (0.9.43): the words of each part, for the Core, only while the request still has the parts of the map.
  if (isset($result['parts']) && is_array($manifest['request'] ?? null)) {
    $parts = coreui_task_goals_parts((string)$source['message'])['parts'];
    if (count($parts) === count($result['parts'])
        && hash_equals((string)$manifest['request']['parts_sha256'], coreui_task_goals_parts_sha($parts))) {
      foreach ($result['parts'] as $i => $part) {
        $text = $parts[$i]['text'];
        $result['parts'][$i]['text'] = mb_strlen($text) > 160 ? mb_substr($text, 0, 160) . '…' : $text;
      }
    }
  }
  return $result;
}
