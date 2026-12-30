<?php
declare(strict_types=1);

/**
 * CoreAI 0.9.68: the activities of the personal TCI, a part of its profile page (roadmap: activities with their
 * own status). They are read from the real runs of its one chat; nothing here starts, repeats, changes or deletes
 * a run, a step or a message. Only what a reload of the chat does happens first: runs whose worker is gone, and
 * runs whose browser or research task has ended, are settled (coreui_tci_activities_settle), so a list never shows
 * "läuft" for a run that is no longer running.
 *
 * - An activity is one request of the person in the TCI's chat on which it really worked: a tool step in the task
 *   journal, a browser or research task, or a recorded tool or file step. A request it only answered (small talk,
 *   a question answered from what it knows) is none, and neither are the lookups that run on their own
 *   (COREUI_TCI_ACTIVITY_CONTEXT_STEPS).
 * - Title: the person's own request (its first line, shortened). History: the recorded steps of every run of that
 *   request, in their order, with the browser's own steps. Last message: its newest step.
 * - The status comes from the request's newest run, and while that run waits on a browser or research task, from
 *   that task (coreui_tci_activity_state): attention (the browser waits for the person's sign-in, check, takeover
 *   or approval, or a research plan waits for the person's start), running, waiting (queued in the serial Core
 *   queue or for its browser or research task), paused (stopped before it was done; the chat offers to continue
 *   where it can), failed, cancelled (stopped by the person) and done.
 * - The list holds the 50 activities updated last; the open ones (attention, running, waiting) always come along.
 *   The page sorts it by status or by its last update.
 */

/** Steps that run on their own with an answer: they alone do not make a request an activity. */
const COREUI_TCI_ACTIVITY_CONTEXT_STEPS = [
  'Privates Wissen durchsucht',
  'CoreAI-Handbuch nachgeschlagen',
  'Werkzeugmarker ohne Werkzeug in diesem Zug entfernt',
];
/** The states in the order of the status sort: what needs the person first, what is done last. */
// 0.9.69: 'partial' is a finished request whose answer says what is still missing (api/personal_tci_rights.php).
const COREUI_TCI_ACTIVITY_STATES = ['attention', 'running', 'waiting', 'paused', 'partial', 'failed', 'cancelled', 'done'];
const COREUI_TCI_ACTIVITY_OPEN = ['attention', 'running', 'waiting'];
const COREUI_TCI_ACTIVITY_LIMIT = 50;
const COREUI_TCI_ACTIVITY_TITLE_MAX = 90;
/** What the browser waits for while the person is needed (api/browse_handoff.php, api/browse_write.php). */
const COREUI_TCI_ACTIVITY_BROWSER_WAITS = ['login', 'verify', 'takeover', 'write_site', 'write_commit'];

function coreui_tci_activities_ready(PDO $pdo): bool {
  static $ready = null;
  if ($ready !== null) return $ready;
  try {
    foreach (['stu_console_agent_runs', 'stu_console_work_events', 'stu_console_task_actions'] as $table) {
      $pdo->query('SELECT 1 FROM ' . $table . ' LIMIT 0');
    }
    $ready = true;
  } catch (Throwable $e) {
    $ready = false;
  }
  return $ready;
}

/**
 * The one chat whose activities are shown: its chat from migration 078 on ('' before its first message, and before
 * its once-only reset, which its page does); without that migration its newest conversation, as its page opens it.
 */
function coreui_tci_activity_session(PDO $pdo, int $uid, array $tci): string {
  if (coreui_tci_chat_ready($pdo)) {
    $chat = (string)($tci['chat_session_id'] ?? '');
    if ($chat === '') return '';
    return in_array($chat, coreui_tci_session_ids($pdo, $uid, (string)$tci['id']), true) ? $chat : '';
  }
  $st = $pdo->prepare('SELECT id FROM stu_console_sessions WHERE user_id = ? AND personal_tci_id = ? AND archived_at IS NULL '
    . 'ORDER BY updated_at DESC, id DESC LIMIT 1');
  $st->execute([$uid, (string)$tci['id']]);
  return (string)($st->fetchColumn() ?: '');
}

/** As a reload of the chat (api/console_messages.php): ended browser and research tasks, then runs whose worker is gone. */
function coreui_tci_activities_settle(PDO $pdo, int $uid, string $sessionId): void {
  try {
    if (function_exists('coreui_agent_run_reconcile_session')) coreui_agent_run_reconcile_session($pdo, $uid, $sessionId);
    if (function_exists('coreui_agent_run_reap_stale')) coreui_agent_run_reap_stale($pdo, $uid, $sessionId);
  } catch (Throwable $e) {
    // The states are read as they are; the chat's next reload settles them.
    error_log('[CoreAI] TCI activities settle: ' . get_class($e));
  }
}

/** The person's request as its title: the first line with text, spaces folded, at most 90 characters. */
function coreui_tci_activity_title(string $message): string {
  foreach (preg_split('/\R/u', $message) ?: [] as $line) {
    $line = trim((string)preg_replace('/[\p{C}\s]+/u', ' ', $line));
    if ($line === '') continue;
    if (mb_strlen($line, 'UTF-8') <= COREUI_TCI_ACTIVITY_TITLE_MAX) return $line;
    return rtrim(mb_substr($line, 0, COREUI_TCI_ACTIVITY_TITLE_MAX - 1, 'UTF-8')) . "\u{2026}";
  }
  return '';
}

/**
 * The status of a request from its newest run ($run: status) and, while that run waits on a task, the task:
 * $browse (status, wait_kind, wait_open) or $research (status, autostart). Returns [state, wait], where wait names
 * what the person is needed for (a browser wait kind, or 'research_plan') and is null otherwise.
 */
function coreui_tci_activity_state(array $run, ?array $browse = null, ?array $research = null): array {
  $status = (string)($run['status'] ?? '');
  if ($status === 'queued') return ['waiting', null];
  if ($status === 'running') return ['running', null];
  if ($status === 'completed') return [empty($run['partial']) ? 'done' : 'partial', null];
  if ($status === 'failed') return ['failed', null];
  if ($status === 'cancelled') return ['cancelled', null];
  if ($status === 'interrupted') return ['paused', null];
  if ($status !== 'waiting_tool') return ['failed', null];
  if ($browse !== null) {
    $kind = (string)($browse['wait_kind'] ?? '');
    if ((string)($browse['status'] ?? '') === 'running' && in_array($kind, COREUI_TCI_ACTIVITY_BROWSER_WAITS, true)
        && !empty($browse['wait_open'])) return ['attention', $kind];
    if ((string)($browse['status'] ?? '') === 'queued') return ['waiting', null];
    return ['running', null];
  }
  if ($research !== null) {
    $state = (string)($research['status'] ?? '');
    // A plan starts by itself after its countdown; without one, or while the person edits it, it waits for them.
    if ($state === 'editing' || ($state === 'planned' && empty($research['autostart']))) return ['attention', 'research_plan'];
    if ($state === 'planned' || $state === 'queued') return ['waiting', null];
    return ['running', null];
  }
  return ['waiting', null];
}

/**
 * 0.9.69: a recorded step as the TCI's activity shows it (pure). The work loop names its steps for Mara's chats
 * ("Mara meldet ihren naechsten Schritt"); those stored titles stay, but the TCI's history never names Mara: a progress
 * note shows the TCI's own words, a step named after Mara its neutral name, and the partial result its own line.
 * '' leaves a step out (a progress note without words).
 */
function coreui_tci_activity_step_title(string $kind, string $title, string $detailsJson = ''): string {
  if ($kind === 'commentary') {
    $details = $detailsJson !== '' ? json_decode($detailsJson, true) : null;
    $note = is_array($details) && is_string($details['public_note'] ?? null) ? trim($details['public_note']) : '';
    return $note;
  }
  if ($kind === 'run' && $title === COREUI_TCI_PARTIAL_TITLE) return 'Teilergebnis: Es fehlt noch etwas';
  if (str_starts_with($title, 'Mara ')) return COREUI_TCI_ACTIVITY_MARA_STEPS[$title] ?? 'Arbeitsschritt';
  return $title;
}

/** The steps of the work loop named after Mara (stored for her chats), in the TCI's history without her name. */
const COREUI_TCI_ACTIVITY_MARA_STEPS = [
  'Mara hat ein natives Werkzeug angefordert' => 'Natives Werkzeug angefordert',
  'Mara hat die Umsetzung des gespeicherten Plans gewaehlt' => 'Umsetzung des gespeicherten Plans gewaehlt',
  'Mara hat selbst den Projekt-Writer aufgerufen' => 'Projekt-Writer aufgerufen',
  'Mara reagiert auf die Bewertung' => 'Reaktion auf die Bewertung',
  'Mara hat auf die Bewertung geantwortet' => 'Auf die Bewertung geantwortet',
];

/** The requests of the chat on which the TCI worked, each with its runs (newest first). Turn id => runs. */
function coreui_tci_activity_runs(PDO $pdo, int $uid, string $sessionId, int $turnId = 0): array {
  $context = implode(',', array_fill(0, count(COREUI_TCI_ACTIVITY_CONTEXT_STEPS), '?'));
  $sql = 'SELECT r.run_id,r.turn_id,r.run_key,r.status,r.error_code,r.browse_job_id,'
    . 'UNIX_TIMESTAMP(COALESCE(r.finished_at,r.updated_at)) AS updated_unix,'
    . '(r.browse_job_id IS NOT NULL'
    . ' OR EXISTS (SELECT 1 FROM stu_console_task_actions a WHERE a.run_id=r.run_id AND a.user_id=r.user_id AND a.session_id=r.session_id)'
    . ' OR EXISTS (SELECT 1 FROM stu_console_work_events w WHERE w.user_id=r.user_id AND w.session_id=r.session_id'
    . ' AND w.turn_id=r.turn_id AND BINARY w.run_key=BINARY r.run_key AND w.kind IN (\'tool\',\'artifact\')'
    . ' AND w.title NOT IN (' . $context . ') AND w.title NOT LIKE \'Skill geladen%\')) AS worked,'
    // 0.9.69: the answer of this run said what is still missing (coreui_tci_settle_reply()).
    . 'EXISTS (SELECT 1 FROM stu_console_work_events p WHERE p.user_id=r.user_id AND p.session_id=r.session_id'
    . ' AND p.turn_id=r.turn_id AND BINARY p.run_key=BINARY r.run_key AND p.kind=\'run\' AND p.title=?) AS partial'
    . ' FROM stu_console_agent_runs r JOIN stu_chat_messages m ON m.id=r.turn_id AND m.user_id=r.user_id'
    . " AND m.session_id=r.session_id AND m.channel='console' AND m.deleted_at IS NULL"
    // A run without an error code (the person's own cancel) must stay: NULL never equals the changed question's code.
    . " WHERE r.user_id=? AND r.session_id=? AND NOT (r.status='cancelled' AND COALESCE(r.error_code,'')='turn_deleted')"
    . ($turnId > 0 ? ' AND r.turn_id=?' : '')
    . ' ORDER BY r.turn_id DESC, r.created_at DESC, r.updated_at DESC LIMIT 1000';
  $params = array_merge(COREUI_TCI_ACTIVITY_CONTEXT_STEPS, [COREUI_TCI_PARTIAL_TITLE, $uid, $sessionId]);
  if ($turnId > 0) $params[] = $turnId;
  $st = $pdo->prepare($sql);
  $st->execute($params);
  $turns = [];
  foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
    $turns[(int)$row['turn_id']][] = $row;
  }
  return array_filter($turns, static function (array $runs): bool {
    foreach ($runs as $run) if ((int)$run['worked'] === 1) return true;
    return false;
  });
}

/** The browser and research tasks the given runs wait on. Run id => ['browse' => row|null, 'research' => row|null]. */
function coreui_tci_activity_tasks(PDO $pdo, int $uid, string $sessionId, array $runs): array {
  $waiting = array_values(array_filter($runs, static fn(array $r): bool => (string)$r['status'] === 'waiting_tool'));
  if ($waiting === []) return [];
  $browseOf = [];
  $researchOf = [];
  foreach ($waiting as $run) {
    if ((int)($run['browse_job_id'] ?? 0) > 0) $browseOf[(string)$run['run_id']] = (int)$run['browse_job_id'];
  }
  $ids = array_map(static fn(array $r): string => (string)$r['run_id'], $waiting);
  $in = implode(',', array_fill(0, count($ids), '?'));
  try {
    $jobs = $pdo->prepare('SELECT run_id,job_kind,job_id FROM stu_console_task_jobs WHERE user_id=? AND session_id=? AND run_id IN ('
      . $in . ') ORDER BY step_no ASC');
    $jobs->execute(array_merge([$uid, $sessionId], $ids));
    foreach ($jobs->fetchAll(PDO::FETCH_ASSOC) ?: [] as $job) {
      if ((string)$job['job_kind'] === 'browse') $browseOf[(string)$job['run_id']] = (int)$job['job_id'];
      if ((string)$job['job_kind'] === 'research') $researchOf[(string)$job['run_id']] = (int)$job['job_id'];
    }
  } catch (Throwable $e) {
    // Without migration 065 only the run's own browser task is known.
  }
  $out = [];
  if ($browseOf !== []) {
    $jobIds = array_values(array_unique($browseOf));
    $place = implode(',', array_fill(0, count($jobIds), '?'));
    $rows = [];
    try {
      $q = $pdo->prepare('SELECT id,status,wait_kind,(wait_kind IS NOT NULL AND (wait_until IS NULL OR wait_until > NOW())) AS wait_open'
        . ' FROM stu_ember_browse_jobs WHERE recipient_uid=? AND session_id=? AND id IN (' . $place . ')');
      $q->execute(array_merge([$uid, $sessionId], $jobIds));
      $rows = $q->fetchAll(PDO::FETCH_ASSOC) ?: [];
    } catch (Throwable $e) {
      try {
        // Before migration 061 a browser task never waits for the person.
        $q = $pdo->prepare('SELECT id,status FROM stu_ember_browse_jobs WHERE recipient_uid=? AND session_id=? AND id IN (' . $place . ')');
        $q->execute(array_merge([$uid, $sessionId], $jobIds));
        $rows = $q->fetchAll(PDO::FETCH_ASSOC) ?: [];
      } catch (Throwable $e2) {
        $rows = [];
      }
    }
    $byId = [];
    foreach ($rows as $row) $byId[(int)$row['id']] = $row;
    foreach ($browseOf as $runId => $jobId) if (isset($byId[$jobId])) $out[$runId]['browse'] = $byId[$jobId];
  }
  if ($researchOf !== []) {
    $jobIds = array_values(array_unique($researchOf));
    $place = implode(',', array_fill(0, count($jobIds), '?'));
    try {
      $q = $pdo->prepare('SELECT id,status,(autostart_at IS NOT NULL) AS autostart FROM stu_deep_research_runs'
        . ' WHERE user_id=? AND session_id=? AND id IN (' . $place . ')');
      $q->execute(array_merge([$uid, $sessionId], $jobIds));
      $byId = [];
      foreach ($q->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) $byId[(int)$row['id']] = $row;
      foreach ($researchOf as $runId => $jobId) if (isset($byId[$jobId])) $out[$runId]['research'] = $byId[$jobId];
    } catch (Throwable $e) {
      // Without Deep Research the run is read without its task.
    }
  }
  return $out;
}

/** The newest step of each request (any run, apart from the runs of a changed question). Turn id => row. */
function coreui_tci_activity_last_steps(PDO $pdo, int $uid, string $sessionId, array $turns): array {
  if ($turns === []) return [];
  $pairs = [];
  $params = [$uid, $sessionId];
  foreach ($turns as $turnId => $runs) {
    foreach ($runs as $run) {
      $pairs[] = '(w.turn_id=? AND BINARY w.run_key=BINARY ?)';
      $params[] = (int)$turnId;
      $params[] = (string)$run['run_key'];
    }
  }
  $st = $pdo->prepare('SELECT w.turn_id,w.kind,w.title,w.state,w.details_json,UNIX_TIMESTAMP(w.created_at) AS unix_time'
    . ' FROM stu_console_work_events w'
    . ' JOIN (SELECT turn_id,MAX(id) AS id FROM stu_console_work_events w WHERE w.user_id=? AND w.session_id=? AND ('
    . implode(' OR ', $pairs) . ') GROUP BY turn_id) x ON x.id=w.id');
  $st->execute($params);
  $out = [];
  foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
    // 0.9.69: the newest step as the history names it (never after Mara).
    $row['title'] = coreui_tci_activity_step_title((string)$row['kind'], (string)$row['title'], (string)($row['details_json'] ?? ''));
    unset($row['details_json'], $row['kind']);
    $out[(int)$row['turn_id']] = $row;
  }
  return $out;
}

/** The requests' own words. Turn id => message. */
function coreui_tci_activity_messages(PDO $pdo, int $uid, string $sessionId, array $turnIds): array {
  if ($turnIds === []) return [];
  $in = implode(',', array_fill(0, count($turnIds), '?'));
  $st = $pdo->prepare('SELECT id,message,UNIX_TIMESTAMP(created_at) AS created_unix FROM stu_chat_messages'
    . " WHERE user_id=? AND session_id=? AND channel='console' AND deleted_at IS NULL AND id IN (" . $in . ')');
  $st->execute(array_merge([$uid, $sessionId], array_map('intval', $turnIds)));
  $out = [];
  foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) $out[(int)$row['id']] = $row;
  return $out;
}

function coreui_tci_activity_time(int $unix): ?string {
  return $unix > 0 ? gmdate('c', $unix) : null;
}

/** One activity as the page sees it (without its history). */
function coreui_tci_activity_public(int $turnId, array $runs, array $tasks, ?array $last, ?array $message): array {
  $newest = $runs[0];
  $task = $tasks[(string)$newest['run_id']] ?? [];
  [$state, $wait] = coreui_tci_activity_state($newest, $task['browse'] ?? null, $task['research'] ?? null);
  $updated = max((int)($newest['updated_unix'] ?? 0), (int)($last['unix_time'] ?? 0));
  return [
    'id' => $turnId,
    'title' => coreui_tci_activity_title((string)($message['message'] ?? '')),
    'state' => $state,
    'wait' => $wait,
    'last' => $last !== null ? ['title' => (string)$last['title'], 'state' => (string)$last['state'],
      'time' => coreui_tci_activity_time((int)$last['unix_time'])] : null,
    'created_at' => coreui_tci_activity_time((int)($message['created_unix'] ?? 0)),
    'updated_at' => coreui_tci_activity_time($updated),
    'updated_unix' => $updated,
  ];
}

/**
 * The activities of the chat: ['items' => newest update first, the open ones always included, 'total' => all of
 * them]. The page sorts them as the person chooses.
 */
function coreui_tci_activities(PDO $pdo, int $uid, string $sessionId): array {
  if ($uid <= 0 || $sessionId === '' || !coreui_tci_activities_ready($pdo)) return ['items' => [], 'total' => 0];
  coreui_tci_activities_settle($pdo, $uid, $sessionId);
  $turns = coreui_tci_activity_runs($pdo, $uid, $sessionId);
  if ($turns === []) return ['items' => [], 'total' => 0];
  $tasks = coreui_tci_activity_tasks($pdo, $uid, $sessionId, array_map(static fn(array $runs): array => $runs[0], $turns));
  $order = [];
  foreach ($turns as $turnId => $runs) {
    $task = $tasks[(string)$runs[0]['run_id']] ?? [];
    [$state] = coreui_tci_activity_state($runs[0], $task['browse'] ?? null, $task['research'] ?? null);
    $order[] = ['turn' => (int)$turnId, 'open' => in_array($state, COREUI_TCI_ACTIVITY_OPEN, true),
      'updated' => (int)($runs[0]['updated_unix'] ?? 0)];
  }
  usort($order, static fn(array $a, array $b): int => [$b['open'], $b['updated'], $b['turn']] <=> [$a['open'], $a['updated'], $a['turn']]);
  $open = count(array_filter($order, static fn(array $o): bool => $o['open']));
  $chosen = array_slice($order, 0, max(COREUI_TCI_ACTIVITY_LIMIT, $open));
  $picked = [];
  foreach ($chosen as $o) $picked[$o['turn']] = $turns[$o['turn']];
  $last = coreui_tci_activity_last_steps($pdo, $uid, $sessionId, $picked);
  $messages = coreui_tci_activity_messages($pdo, $uid, $sessionId, array_keys($picked));
  $items = [];
  foreach ($picked as $turnId => $runs) {
    $items[] = coreui_tci_activity_public((int)$turnId, $runs, $tasks, $last[$turnId] ?? null, $messages[$turnId] ?? null);
  }
  usort($items, static fn(array $a, array $b): int => [$b['updated_unix'], $b['id']] <=> [$a['updated_unix'], $a['id']]);
  foreach ($items as &$item) unset($item['updated_unix']);
  unset($item);
  return ['items' => $items, 'total' => count($turns)];
}

/**
 * One activity with its history: the steps of every run of the request in their order (the newest 150), the
 * browser's own steps among them (coreui_work_browser_step: without page text or typed values). Null when the
 * request is not one of the TCI's activities in this chat.
 */
function coreui_tci_activity(PDO $pdo, int $uid, string $sessionId, int $turnId): ?array {
  if ($uid <= 0 || $sessionId === '' || $turnId <= 0 || !coreui_tci_activities_ready($pdo)) return null;
  coreui_tci_activities_settle($pdo, $uid, $sessionId);
  $turns = coreui_tci_activity_runs($pdo, $uid, $sessionId, $turnId);
  if (!isset($turns[$turnId])) return null;
  $runs = $turns[$turnId];
  $tasks = coreui_tci_activity_tasks($pdo, $uid, $sessionId, [$runs[0]]);
  $last = coreui_tci_activity_last_steps($pdo, $uid, $sessionId, [$turnId => $runs]);
  $messages = coreui_tci_activity_messages($pdo, $uid, $sessionId, [$turnId]);
  $activity = coreui_tci_activity_public($turnId, $runs, $tasks, $last[$turnId] ?? null, $messages[$turnId] ?? null);
  unset($activity['updated_unix']);

  $keys = array_values(array_unique(array_map(static fn(array $r): string => (string)$r['run_key'], $runs)));
  $in = implode(',', array_fill(0, count($keys), '?'));
  $st = $pdo->prepare('SELECT id,kind,state,title,details_json,UNIX_TIMESTAMP(created_at) AS unix_time FROM stu_console_work_events'
    . ' WHERE user_id=? AND session_id=? AND turn_id=? AND run_key IN (' . $in . ') ORDER BY id DESC LIMIT 150');
  $st->execute(array_merge([$uid, $sessionId, $turnId], $keys));
  $steps = [];
  foreach (array_reverse($st->fetchAll(PDO::FETCH_ASSOC) ?: []) as $row) {
    $title = coreui_tci_activity_step_title((string)$row['kind'], (string)$row['title'], (string)($row['details_json'] ?? ''));
    if ($title === '') continue;
    $steps[] = ['id' => (int)$row['id'], 'kind' => (string)$row['kind'], 'state' => (string)$row['state'],
      'title' => $title, 'unix' => (int)$row['unix_time']];
  }
  $jobs = [];
  foreach ($runs as $run) if ((int)($run['browse_job_id'] ?? 0) > 0) $jobs[] = (int)$run['browse_job_id'];
  if ($jobs !== [] && function_exists('coreui_work_browser_step')) {
    $jobs = array_values(array_unique($jobs));
    $browserSteps = static function (string $kind) use ($pdo, $uid, $sessionId, $turnId, $jobs): array {
      $q = $pdo->prepare('SELECT s.id,s.text,' . $kind . ' AS kind,UNIX_TIMESTAMP(s.created_at) AS unix_time FROM stu_ember_browse_steps s'
        . ' JOIN stu_ember_browse_jobs j ON j.id=s.job_id AND j.recipient_uid=? AND j.session_id=? AND j.trigger_message_id=?'
        . " AND j.channel='console' WHERE s.job_id IN (" . implode(',', array_fill(0, count($jobs), '?')) . ') ORDER BY s.id DESC LIMIT 300');
      $q->execute(array_merge([$uid, $sessionId, $turnId], $jobs));
      return $q->fetchAll(PDO::FETCH_ASSOC) ?: [];
    };
    $rows = [];
    try {
      $rows = $browserSteps('s.kind');
    } catch (Throwable $e) {
      try {
        // A table from before the step kinds (the browse worker adds the column when it starts): every step a step,
        // as api/console_browse_stream.php reads it.
        $rows = $browserSteps("'step'");
      } catch (Throwable $e2) {
        // The browse worker owns these tables and may not have made them yet.
        $rows = [];
      }
    }
    foreach (array_reverse($rows) as $row) {
      $event = coreui_work_browser_step((int)$row['id'], (string)$row['text'], (string)$row['kind']);
      if ($event !== null) $steps[] = ['id' => (int)$event['id'], 'kind' => (string)$event['kind'],
        'state' => (string)$event['state'], 'title' => (string)$event['title'], 'unix' => (int)$row['unix_time']];
    }
  }
  // Recorded steps and browser steps in the order they happened (a step of the same second: recorded ones first).
  usort($steps, static fn(array $a, array $b): int => [$a['unix'], $a['id'] < 0 ? 1 : 0, abs($a['id'])]
    <=> [$b['unix'], $b['id'] < 0 ? 1 : 0, abs($b['id'])]);
  $activity['history'] = array_map(static fn(array $s): array => ['kind' => $s['kind'], 'state' => $s['state'],
    'title' => $s['title'], 'time' => coreui_tci_activity_time($s['unix'])], array_slice($steps, -150));
  // 0.9.69: what waits for the person's decision, so the page offers it right here (api/personal_tci_rights.php).
  $activity['decision'] = function_exists('coreui_tci_activity_decision')
    ? coreui_tci_activity_decision($pdo, $uid, $sessionId, (string)$activity['state'], $activity['wait'] ?? null,
      $tasks[(string)$runs[0]['run_id']] ?? []) : null;
  return $activity;
}
