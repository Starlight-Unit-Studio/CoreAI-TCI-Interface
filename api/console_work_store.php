<?php
declare(strict_types=1);
require_once __DIR__ . '/image_encoder.php';
require_once __DIR__ . '/ollama_errors.php';

// E.M.B.E.R. operational timeline. Never store raw prompts, reasoning, code,
// stdout, stderr or arbitrary model-produced HTML in this user-facing table.
function coreui_work_schema_ready(PDO $pdo): bool {
  try {
    $pdo->query('SELECT id,user_id,session_id,turn_id,run_key,response_message_id,kind,state,title,details_json FROM stu_console_work_events LIMIT 0');
    return true;
  } catch (Throwable $e) {
    return false;
  }
}

function coreui_work_page_url(string $url): ?string {
  if (strlen($url) > 2048 || filter_var($url, FILTER_VALIDATE_URL) === false) return null;
  $parts = parse_url($url);
  if (!is_array($parts)) return null;
  $scheme = strtolower((string)($parts['scheme'] ?? ''));
  $host = strtolower((string)($parts['host'] ?? ''));
  if (!in_array($scheme, ['http','https'], true) || isset($parts['user']) || isset($parts['pass'])
      || !str_contains($host, '.') || filter_var($host, FILTER_VALIDATE_IP) !== false
      || preg_match('~^[0-9.]+$|:|(?:^|\.)(?:localhost|local|internal|test|invalid)$~', $host)
      || (isset($parts['port']) && !in_array($parts['port'], [80,443], true))) return null;
  // Activity metadata must never persist URL credentials, query tokens or fragments.
  return $scheme . '://' . $host . (isset($parts['port']) ? ':' . $parts['port'] : '')
    . ($parts['path'] ?? '/');
}

function coreui_work_safe_meta(array $raw): array {
  $allowedNumbers = ['job_id','exit_code','duration_ms','file_count','attempt','http_code','elapsed_ms',
    'source_chars','eval_count','prompt_eval_count','curl_errno',
    'plan_version','step','content_chars','thinking_chars','first_reply_chars','continuation_segments',
    'response_bytes','discarded_tool_body_bytes','context_window','context_tokens','knowledge_hits','knowledge_sources',
    // 0.6.41 (P20.5): the image progress card (steps of the image, its width).
    'steps','image_px','reference_count','time_limit_s','elapsed_s','peak_rss_mb',
    // 0.8.34: where a Core call spent its time (Ollama's load, prompt reading and writing), in ms.
    'load_ms','prompt_eval_ms','eval_ms',
    // #374 (0.9.25): the provider's Retry-After wait (s) and the context limit it named (tokens).
    'retry_after_s','provider_context_tokens',
    // #374 (0.9.47): how many goals the plan drafted from a run's proven steps holds.
    'goal_count'];
  $allowedStrings = ['model','call_model','error_type','ollama_version','file_name','reason','source','done_reason','image_phase','image_encoder','provider','context_identity','context_source',
    // 0.8.59: engines that refused a web search ("brave:captcha/duckduckgo:too_many_requests") and the source asked last.
    'blocked_engines','search_provider'];
  $safe = [];
  $page = is_string($raw['page_url'] ?? null) ? coreui_work_page_url($raw['page_url']) : null;
  if ($page !== null) {
    $safe['page_url'] = $page;
    $title = is_string($raw['page_title'] ?? null) ? $raw['page_title'] : '';
    if (preg_match('//u', $title) === 1) {
      $safe['page_title'] = mb_substr(trim((string)preg_replace('~[\x00-\x1f<>]~u', '', $title)), 0, 160);
    }
  }
  foreach ($allowedNumbers as $key) {
    if (isset($raw[$key]) && (is_int($raw[$key]) || is_numeric($raw[$key]))) {
      $max = in_array($key, ['context_window','context_tokens','provider_context_tokens','prompt_eval_count','eval_count'], true) ? 2147483647 : 100000000;
      $safe[$key] = max(-1, min($max, (int)$raw[$key]));
    }
  }
  foreach ($allowedStrings as $key) {
    if (!isset($raw[$key]) || !is_string($raw[$key])) continue;
    $value = trim($raw[$key]);
    if ($key === 'ollama_version') {
      if (coreui_ollama_error_version_value($value) !== '') $safe[$key] = $value;
      continue;
    }
    if ($key === 'file_name') $value = basename(str_replace('\\', '/', $value));
    $pattern = in_array($key, ['model','call_model','context_identity'], true)
      ? '/^[a-zA-Z0-9._:@+\/-]{1,230}$/D' : '/^[a-zA-Z0-9._:\/-]{1,110}$/D';
    if (preg_match($pattern, $value)) $safe[$key] = $value;
  }
  if (isset($safe['provider']) && !in_array($safe['provider'], ['external','ollama','local','cloud','unknown'], true)) unset($safe['provider']);
  if (isset($safe['search_provider']) && !in_array($safe['search_provider'], ['searxng','wikipedia','tavily','ollama'], true)) unset($safe['search_provider']);
  if (isset($safe['blocked_engines']) && preg_match('~^[a-z0-9_]{1,30}:(?:captcha|too_many_requests|access_denied|timeout|suspended|error)'
      . '(?:/[a-z0-9_]{1,30}:(?:captcha|too_many_requests|access_denied|timeout|suspended|error))*$~D', $safe['blocked_engines']) !== 1) {
    unset($safe['blocked_engines']);
  }
  // Phase and encoder are diagnostic enums, not arbitrary image prompt or worker output.
  if (isset($safe['image_phase']) && !in_array($safe['image_phase'],
      ['load','text','sampling','decode','done'], true)) unset($safe['image_phase']);
  if (isset($safe['image_encoder']) && !in_array($safe['image_encoder'],
      COREUI_IMAGE_ENCODERS, true)) unset($safe['image_encoder']);
  // Refuse forged arbitrary model names for image-specific events.
  if (($safe['source'] ?? '') === 'image' && isset($safe['model'])
      && !in_array($safe['model'], ['flux2-klein-4b','flux2-klein-9b'], true)) unset($safe['model']);
  // 0.6.41: the image Mara just made, so the card in the chat can show it at once (owner only).
  if (isset($raw['image_uuid']) && is_string($raw['image_uuid']) && preg_match('/^[a-f0-9]{32}$/D', $raw['image_uuid'])) {
    $safe['image_uuid'] = $raw['image_uuid'];
  }
  // Public model comments are deliberate, short, and separately labelled.
  // Never persist raw thinking, provider prompts or credential-like material.
  if (isset($raw['public_note']) && is_string($raw['public_note'])) {
    $note = trim($raw['public_note']);
    if (strlen($note) >= 12 && strlen($note) <= 300
        && preg_match('//u',$note) === 1
        && preg_match('~[\x00-\x1f]~u',$note) !== 1
        && strpbrk($note, '<>[]{}' . chr(96) . '$') === false
        && !preg_match('~(?:https?://|api[ _-]?key|bearer[ :]|password|passwort|'
          . 'system[ _-]?prompt|developer[ _-]?prompt|private[ _-]?reasoning|'
          . 'chain[ _-]?of[ _-]?thought|[A-Za-z0-9_-]{48,})~iu',$note)) {
      $safe['public_note'] = $note;
    }
  }
  // Planned project files for the task card: flat basenames only.
  if (isset($raw['file_list']) && is_array($raw['file_list'])) {
    $files = [];
    foreach (array_slice(array_values($raw['file_list']), 0, 30) as $name) {
      if (is_string($name) && preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,90}$/D', $name)) $files[] = $name;
    }
    if ($files !== []) $safe['file_list'] = $files;
  }
  // The marker flag is a boolean diagnostic, never a source-text payload.
  if (isset($raw['marker_incomplete']) && is_bool($raw['marker_incomplete'])) {
    $safe['marker_incomplete'] = $raw['marker_incomplete'];
  }
  return $safe;
}

function coreui_work_python_diagnostic(?array $result): array {
  if (!is_array($result)) return ['error_type'=>'worker_timeout', 'exit_code'=>-1];
  $meta = [
    'job_id'=>(int)($result['id'] ?? 0),
    'exit_code'=>(int)($result['exit_code'] ?? -1),
    'duration_ms'=>(int)($result['duration_ms'] ?? 0),
  ];
  $stderr = (string)($result['stderr'] ?? '');
  $known = ['FileNotFoundError', 'PermissionError', 'ModuleNotFoundError',
            'SyntaxError', 'IndentationError', 'NameError', 'ImportError',
            'TimeoutError', 'TypeError', 'ValueError', 'OSError'];
  foreach ($known as $name) {
    if (str_contains($stderr, $name)) {
      $meta['error_type'] = $name;
      break;
    }
  }
  if (!isset($meta['error_type'])) {
    $code = (string)($result['error'] ?? '');
    $meta['error_type'] = preg_match('/^[a-z_]{1,60}$/', $code) ? $code : 'execution_failed';
  }
  if ($meta['error_type'] === 'FileNotFoundError'
      && preg_match('/FileNotFoundError:[^\r\n]*[\x27\x22]([^\x27\x22\r\n]{1,180})[\x27\x22]/', $stderr, $m)) {
    $meta['file_name'] = basename(str_replace('\\', '/', $m[1]));
  }
  return coreui_work_safe_meta($meta);
}

function coreui_work_record(PDO $pdo, string $kind, string $state, string $title, array $meta=[]): ?array {
  $ctx = $GLOBALS['COREUI_WORK_CONTEXT'] ?? null;
  if (!is_array($ctx)) return null;
  if (!in_array($kind, ['run','model','tool','artifact','error','commentary'], true)
      || !in_array($state, ['running','success','error','info'], true)) return null;
  $title = trim($title);
  if (!preg_match('/^[a-zA-Z0-9 \-.,:()\/]{3,110}$/D', $title)) return null;
  $safe = coreui_work_safe_meta($meta);
  if ($kind === 'commentary' && empty($safe['public_note'])) return null;
  if ($kind !== 'commentary') unset($safe['public_note']);
  try {
    $stmt = $pdo->prepare('INSERT INTO stu_console_work_events
       (user_id,session_id,turn_id,run_key,response_message_id,kind,state,title,details_json,created_at)
       VALUES (?,?,?,?,?,?,?,?,?,NOW(3))');
    $stmt->execute([(int)$ctx['user_id'],(string)$ctx['session_id'],(int)$ctx['turn_id'],
      (string)($ctx['run_key'] ?? 'base'), isset($ctx['response_message_id']) ? (int)$ctx['response_message_id'] : null,
      $kind,$state,$title,json_encode($safe, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)]);
    $event = ['id'=>(int)$pdo->lastInsertId(),'kind'=>$kind,'state'=>$state,
      'title'=>$title,'meta'=>$safe,'time'=>gmdate('c')];
    $publish = $GLOBALS['COREUI_WORK_PUBLISH'] ?? null;
    if (is_callable($publish)) $publish($event);
    return $event;
  } catch (Throwable $e) {
    // Logging failures must never interrupt a user's model or file job.
    error_log('[CoreUI] Work event write failed: ' . get_class($e));
    return null;
  }
}

function coreui_work_bind_response(PDO $pdo, int $uid, string $sessionId, int $turnId,
                                   string $runKey, int $responseId): void {
  if ($uid <= 0 || $turnId <= 0 || $responseId <= 0 || $runKey === '') return;
  $stmt = $pdo->prepare('UPDATE stu_console_work_events SET response_message_id=?
    WHERE user_id=? AND session_id=? AND turn_id=? AND run_key=? AND response_message_id IS NULL');
  $stmt->execute([$responseId,$uid,$sessionId,$turnId,$runKey]);
}

/** Whitelisted event payload, never raw stderr, prompts, or tool code. */
function coreui_work_public_event(array $row): array {
  $details = json_decode((string)($row['details_json'] ?? ''), true);
  $epoch = (int)($row['unix_time'] ?? 0);
  return [
    'id'=>(int)$row['id'],
    'kind'=>(string)$row['kind'],
    'state'=>(string)$row['state'],
    'title'=>(string)$row['title'],
    'meta'=>coreui_work_safe_meta(is_array($details) ? $details : []),
    'time'=>$epoch > 0 ? gmdate('c', $epoch) : '',
  ];
}

/** Translate recorded browser actions into public activity without exposing page text or typed values. */
function coreui_work_browser_step(int $id, string $text, string $kind): ?array {
  $state = 'info';
  if ($kind === 'warn') {
    $title = 'Browser meldet ein Hindernis';
  } elseif ($kind === 'step') {
    $title = match (true) {
      str_starts_with($text, 'Öffne die Auswahl'), str_starts_with($text, 'Klicke') => 'Element auf der Website geöffnet',
      str_starts_with($text, 'Öffne ') => 'Website wird geöffnet',
      str_starts_with($text, 'Neue Suche:') => 'Browser sucht weitere Quellen',
      str_starts_with($text, 'Fertig, das Ergebnis steht im Chat') => 'Browserrecherche abgeschlossen',
      default => '',
    };
    if ($title === 'Browserrecherche abgeschlossen') $state = 'success';
  } elseif ($kind === 'think' && str_ends_with($text, ' formuliert die Antwort')) {
    $title = 'Rechercheergebnis wird aufbereitet';
  } else {
    // Timed thinking messages and model/page content belong outside the work log.
    return null;
  }
  return $id > 0 && $title !== '' ? [
    'id'=>-$id, 'kind'=>'commentary', 'state'=>$state, 'title'=>$title,
    'meta'=>['source'=>'browser','public_note'=>$title . '.'], 'time'=>'',
  ] : null;
}

/** Batch read: only messages already authorized by console_messages.php. */
function coreui_work_map_for_responses(PDO $pdo, int $uid, string $sessionId, array $responseIds): array {
  $ids = array_values(array_unique(array_filter(array_map('intval', $responseIds),
    static fn(int $id): bool => $id > 0)));
  if ($uid <= 0 || $sessionId === '' || !$ids || !coreui_work_schema_ready($pdo)) return [];
  $ids = array_slice($ids, 0, 100);
  $placeholder = implode(',', array_fill(0, count($ids), '?'));
  // P06: A response may be committed even when the separate work-event
  // response binding update was interrupted. The agent run already stores
  // the authoritative response ID for this exact owner/session/turn/run_key.
  // Read it through the JOIN without mutating chat history or sharing events
  // across regeneration variants.
  $stmt = $pdo->prepare('SELECT w.id,'
    . ' COALESCE(w.response_message_id,r.response_message_id) AS response_message_id,'
    . ' w.kind,w.state,w.title,w.details_json,'
    . ' UNIX_TIMESTAMP(w.created_at) AS unix_time FROM stu_console_work_events w'
    . ' LEFT JOIN stu_console_agent_runs r ON r.user_id=w.user_id'
    . ' AND r.session_id=w.session_id AND r.turn_id=w.turn_id AND BINARY r.run_key=BINARY w.run_key'
    . ' WHERE w.user_id=? AND w.session_id=? AND (w.response_message_id IN ('
    . $placeholder . ') OR (w.response_message_id IS NULL AND r.response_message_id IN ('
    . $placeholder . '))) ORDER BY w.id ASC LIMIT 2000');
  $stmt->execute(array_merge([$uid, $sessionId], $ids, $ids));
  $map = [];
  foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
    $responseId = (int)($row['response_message_id'] ?? 0);
    if ($responseId <= 0) continue;
    if (!isset($map[$responseId])) $map[$responseId] = [];
    if (count($map[$responseId]) >= 150) continue;
    $map[$responseId][] = coreui_work_public_event($row);
  }
  // Steps live in the existing browser journal. Join through the run and job
  // so only the response to the same account, session and turn gets them.
  try {
    $browse = $pdo->prepare('SELECT r.response_message_id,s.id,s.text,s.kind'
      . ' FROM stu_console_agent_runs r JOIN stu_ember_browse_jobs j ON j.id=r.browse_job_id'
      . ' AND j.recipient_uid=r.user_id AND j.session_id=r.session_id AND j.trigger_message_id=r.turn_id'
      . " AND j.channel='console' JOIN stu_ember_browse_steps s ON s.job_id=j.id"
      . ' WHERE r.user_id=? AND r.session_id=? AND r.response_message_id IN (' . $placeholder . ')'
      . ' ORDER BY s.id ASC LIMIT 2000');
    $browse->execute(array_merge([$uid,$sessionId], $ids));
    foreach ($browse->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
      $event = coreui_work_browser_step((int)$row['id'],(string)$row['text'],(string)$row['kind']);
      $responseId = (int)$row['response_message_id'];
      if ($event !== null && count($map[$responseId] ?? []) < 150) $map[$responseId][] = $event;
    }
  } catch (PDOException $e) {
    // The browse worker owns these optional tables and may not have started yet.
  }
  return $map;
}

/**
 * 0.8.80: a turn whose run failed before an answer was saved kept its work steps only in the live view; a
 * reload showed the question alone, and the diagnostics of "Keine auswertbare Core-Antwort" were out of
 * reach. For the listed turns (already authorized by console_messages.php) without any saved answer: the
 * latest failed or broken-off run and its steps. Read only; nothing is retried or changed.
 * #374 (0.9.26): the turn's LATEST run decides, so an older failure is not shown while a newer run of the
 * same turn is still at work. A run the person cancelled (or that was never started) ends the turn as
 * cancelled; before, a reload showed the question with nothing below it, and the live "Auftrag abgebrochen."
 * was gone. A run ended without any recorded step is reported too (with no steps): a question without an
 * answer always says how its run ended. A run cancelled because its question was changed (turn_deleted) is
 * not the person's cancel and is left out.
 * #374 (0.9.49): an interrupted newest question carries 'resume' (available, reason): whether its task can be
 * continued from its last verified step when the person taps "Fortsetzen" (coreui_task_resume_offer).
 */
const COREUI_WORK_TURN_END_STATES = ['failed', 'interrupted', 'cancelled'];

function coreui_work_failed_turns(PDO $pdo, int $uid, string $sessionId, array $turnIds): array {
  $ids = array_values(array_unique(array_filter(array_map('intval', $turnIds), static fn(int $id): bool => $id > 0)));
  if ($uid <= 0 || $sessionId === '' || !$ids || !coreui_work_schema_ready($pdo)) return [];
  $ids = array_slice($ids, 0, 100);
  $placeholder = implode(',', array_fill(0, count($ids), '?'));
  // Runs that saved an answer are read too: when the latest one did, the turn did not end without an answer,
  // even if that answer was later superseded by an edit of the question (an older failure does not come back).
  $runs = $pdo->prepare('SELECT r.turn_id,r.run_key,r.response_message_id,r.status,r.error_code,'
    . 'UNIX_TIMESTAMP(COALESCE(r.finished_at,r.updated_at)) AS finished_unix'
    . ' FROM stu_console_agent_runs r WHERE r.user_id=? AND r.session_id=? AND r.turn_id IN (' . $placeholder . ')'
    . ' AND NOT EXISTS (SELECT 1 FROM stu_chat_messages m'
    . " WHERE m.user_id=r.user_id AND m.session_id=r.session_id AND m.reply_to_id=r.turn_id AND m.channel='console'"
    . ' AND m.deleted_at IS NULL) ORDER BY r.turn_id ASC, r.created_at ASC, r.updated_at ASC');
  $runs->execute(array_merge([$uid, $sessionId], $ids));
  $latest = [];
  foreach ($runs->fetchAll(PDO::FETCH_ASSOC) ?: [] as $run) $latest[(int)$run['turn_id']] = $run;
  $map = [];
  $events = $pdo->prepare('SELECT id,kind,state,title,details_json,UNIX_TIMESTAMP(created_at) AS unix_time'
    . ' FROM stu_console_work_events WHERE user_id=? AND session_id=? AND turn_id=? AND BINARY run_key=BINARY ?'
    . ' AND response_message_id IS NULL ORDER BY id ASC LIMIT 150');
  // #374 (0.9.49): only the chat's newest question can be continued ("Fortsetzen"); its offer is read once.
  $newestTurn = $latest !== [] ? max(array_keys($latest)) : 0;
  foreach ($latest as $turnId => $run) {
    $status = (string)$run['status'];
    $code = (string)($run['error_code'] ?? '');
    if (!in_array($status, COREUI_WORK_TURN_END_STATES, true) || $code === 'turn_deleted'
        || !empty($run['response_message_id'])) continue;
    $events->execute([$uid, $sessionId, $turnId, (string)$run['run_key']]);
    $steps = array_map('coreui_work_public_event', $events->fetchAll(PDO::FETCH_ASSOC) ?: []);
    $finished = (int)($run['finished_unix'] ?? 0);
    $map[$turnId] = [
      'status'=>$status,
      'error_code'=>preg_match('/^[a-z0-9_]{1,64}$/D', $code) ? $code : null,
      'finished_at'=>$finished > 0 ? gmdate('c', $finished) : null,
      'work_events'=>$steps,
      'images'=>coreui_work_kept_images($pdo, $uid, $steps),
      'plans'=>coreui_work_kept_plans($pdo, $uid, $sessionId, (int)$turnId),
    ];
    if ($status === 'interrupted' && (int)$turnId === $newestTurn && function_exists('coreui_task_resume_offer')) {
      $offer = coreui_task_resume_offer($pdo, $uid, $sessionId, (int)$turnId);
      $map[$turnId]['resume'] = ['available'=>$offer['available'] === true,
        'reason'=>$offer['available'] === true ? null : (string)$offer['reason']];
    }
  }
  return $map;
}

/**
 * #374 (0.9.27): the images a run made before it ended without an answer ("Bild erzeugt" and, after a resume,
 * "Bild bereits erstellt" in its steps), as attachments of the answer would show them. Only images this account
 * still keeps in the generated-image store; a deleted image is left out. At most four.
 */
function coreui_work_kept_images(PDO $pdo, int $uid, array $steps): array {
  $uuids = [];
  foreach ($steps as $step) {
    $uuid = (string)($step['meta']['image_uuid'] ?? '');
    if (($step['kind'] ?? '') === 'artifact' && in_array($step['title'] ?? '', ['Bild erzeugt', 'Bild bereits erstellt'], true)
        && preg_match('/^[a-f0-9]{32}$/D', $uuid) === 1 && !in_array($uuid, $uuids, true)) $uuids[] = $uuid;
  }
  if ($uid <= 0 || $uuids === []) return [];
  $uuids = array_slice($uuids, 0, 4);
  $rows = $pdo->prepare('SELECT uuid,orig_name,mime_type,file_size FROM stu_console_media WHERE user_id=? AND kind=?'
    . ' AND rel_path LIKE ? AND uuid IN (' . implode(',', array_fill(0, count($uuids), '?')) . ')');
  $rows->execute(array_merge([$uid, 'image', 'var/console_media/images/%'], $uuids));
  $found = [];
  foreach ($rows->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) $found[(string)$row['uuid']] = $row;
  $images = [];
  foreach ($uuids as $uuid) {
    if (!isset($found[$uuid])) continue;
    $url = 'api/console_media.php?uuid=' . rawurlencode($uuid);
    $images[] = ['uuid'=>$uuid, 'kind'=>'image', 'name'=>(string)($found[$uuid]['orig_name'] ?? 'Bild.png'),
      'mime'=>(string)($found[$uuid]['mime_type'] ?? 'image/png'), 'size'=>(int)($found[$uuid]['file_size'] ?? 0),
      'url'=>function_exists('stu_public_path') ? stu_public_path($url) : $url, 'image_url'=>null, 'generated'=>true];
  }
  return $images;
}

/**
 * #374 (0.9.28): the plan versions a turn without an answer saved (each one an immutable version that no answer
 * took), in the shape of an answer's plan downloads (coreui_plan_artifact_map). The newest 64, oldest first.
 */
function coreui_work_kept_plans(PDO $pdo, int $uid, string $sessionId, int $turnId): array {
  if ($uid <= 0 || $turnId <= 0 || !function_exists('coreui_plan_schema_ready') || !coreui_plan_schema_ready($pdo)) return [];
  $rows = $pdo->prepare('SELECT id,version,byte_size,sha256 FROM stu_console_project_plans WHERE user_id=? AND session_id=?'
    . ' AND source_turn_id=? AND response_message_id IS NULL ORDER BY created_at DESC,version DESC LIMIT 64');
  $rows->execute([$uid, $sessionId, $turnId]);
  $plans = [];
  foreach (array_reverse($rows->fetchAll(PDO::FETCH_ASSOC) ?: []) as $row) {
    $plans[] = ['id'=>(string)$row['id'], 'name'=>'projektplan-v' . (int)$row['version'] . '.md',
      'mime_type'=>'text/markdown', 'size_bytes'=>(int)$row['byte_size'], 'sha256'=>(string)$row['sha256'],
      'partial'=>false, 'available'=>true, 'kind'=>'plan'];
  }
  return $plans;
}

/** Active-run work steps: safely scoped by account, session, turn and run key. */
function coreui_work_active_events(PDO $pdo, int $uid, string $sessionId,
                                   int $turnId, string $runKey): array {
  if ($uid <= 0 || $sessionId === '' || $turnId <= 0
      || !preg_match('/^[a-z0-9_-]{1,48}$/D', $runKey)
      || !coreui_work_schema_ready($pdo)) return [];
  $stmt = $pdo->prepare('SELECT id,kind,state,title,details_json,
      UNIX_TIMESTAMP(created_at) AS unix_time FROM stu_console_work_events
      WHERE user_id=? AND session_id=? AND turn_id=? AND BINARY run_key=BINARY ?
      ORDER BY id DESC LIMIT 100');
  $stmt->execute([$uid,$sessionId,$turnId,$runKey]);
  $events = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
  return array_map('coreui_work_public_event', array_reverse($events));
}

function coreui_work_list(PDO $pdo, int $uid, string $sessionId, int $turnId, int $responseId): array {
  if ($uid <= 0 || $turnId <= 0 || $responseId <= 0 || $sessionId === '') return [];
  $stmt = $pdo->prepare('SELECT w.id,w.kind,w.state,w.title,w.details_json,'
    . ' UNIX_TIMESTAMP(w.created_at) AS unix_time FROM stu_console_work_events w'
    . ' LEFT JOIN stu_console_agent_runs r ON r.user_id=w.user_id'
    . ' AND r.session_id=w.session_id AND r.turn_id=w.turn_id AND BINARY r.run_key=BINARY w.run_key'
    . ' WHERE w.user_id=? AND w.session_id=? AND w.turn_id=?'
    . ' AND (w.response_message_id=? OR (w.response_message_id IS NULL'
    . ' AND r.response_message_id=?)) ORDER BY w.id ASC LIMIT 150');
  $stmt->execute([$uid, $sessionId, $turnId, $responseId, $responseId]);
  return array_map('coreui_work_public_event', $stmt->fetchAll(PDO::FETCH_ASSOC) ?: []);
}
