<?php
declare(strict_types=1);

/**
 * CoreAI 0.9.69: what the personal TCI may do, and the history of the person's decisions (roadmap area
 * "Persönliche TCI-Agenten": approvals and rights; plan item "Freigabe- und Datenschutz-Center"). Migration 079.
 *
 * - The person sets for each tool what their TCI may do (COREUI_TCI_RIGHTS). A right only narrows: what the owner or
 *   the server switched off stays off (the tool switches in api/chat.php ask both, coreui_tci_tool_allowed), and a
 *   right never reaches Mara's chats. It holds in every request of the TCI's chat (coreui_tci_current()) and in the
 *   endpoints that act on its chat's tasks (api/console_browse_write.php, api/deep_research.php).
 * - Levels: web, browse, image, python: allow or deny. browse_write (acting on a website): allow (drafts on explicitly named HTTPS sites),
 *   ask (each website asks the person, as in Mara's chat) or deny. Each submit still needs confirmation. research: auto (the plan starts after its
 *   countdown), ask (the plan waits for Starten) or deny. Document, archive and skill have no right of their own.
 * - A level this version does not know allows nothing; a TCI whose row is gone may use no tool with a right.
 * - Taking a right back works at once (coreui_tci_rights_revoke): writing in the browser stops in its running tasks
 *   (the worker re-reads the task's write scope, tools/coreai_browse_write.py), its browser tasks end when the
 *   browser is no longer allowed, open research ends when research or the web search is no longer allowed, and a
 *   research plan with a countdown waits for Starten when research is set to ask. Web search, images and code take
 *   effect from the TCI's next step.
 * - The history (coreui_tci_approval_history): the person's rights changes and research decisions
 *   (stu_personal_tci_approvals) and what the browser's own log keeps of its chat's tasks (migration 066): websites
 *   allowed, refused, ended; actions confirmed, refused, done. Never a value of a field, a password or a page text.
 */

const COREUI_TCI_RIGHTS = [
  'web' => ['levels' => ['allow', 'deny'], 'default' => 'allow'],
  'browse' => ['levels' => ['allow', 'deny'], 'default' => 'allow'],
  'browse_write' => ['levels' => ['allow', 'ask', 'deny'], 'default' => 'ask'],
  'research' => ['levels' => ['auto', 'ask', 'deny'], 'default' => 'auto'],
  'image' => ['levels' => ['allow', 'deny'], 'default' => 'allow'],
  'python' => ['levels' => ['allow', 'deny'], 'default' => 'allow'],
];
/** What the TCI's system text calls each tool when it may not use it. */
const COREUI_TCI_RIGHT_NAMES = [
  'web' => 'Websuche',
  'browse' => 'Webseiten im Browser ansehen',
  'browse_write' => 'im Browser auf Webseiten handeln',
  'research' => 'gründliche Recherche',
  'image' => 'Bilder erstellen',
  'python' => 'Code ausführen',
];
const COREUI_TCI_APPROVALS_MAX = 100;
const COREUI_TCI_APPROVAL_GRANTS_MAX = 20;
/** The browser's own log entries that the history shows (api/browse_write.php, tools/coreai_browse_write.py). */
const COREUI_TCI_APPROVAL_BROWSER_EVENTS = [
  'site_granted', 'site_auto_granted', 'site_denied', 'site_expired', 'site_revoked',
  'commit_confirmed', 'commit_denied', 'commit_expired', 'commit_changed', 'commit_done', 'commit_failed', 'commit_unclear',
  'write_stopped',
];
/** Rights are read again after this many seconds, so a long task sees a right taken back at its next step. */
const COREUI_TCI_RIGHTS_CACHE_SECONDS = 2.0;

function coreui_tci_rights_ready(PDO $pdo): bool {
  static $ready = [];
  $key = spl_object_id($pdo);
  if (array_key_exists($key, $ready)) return $ready[$key];
  try {
    $ok = $pdo->query('SELECT tci_id, user_id, tool, level FROM stu_personal_tci_rights LIMIT 0') !== false
      && $pdo->query('SELECT id, user_id, tci_id, kind, subject, decision, detail, turn_id FROM stu_personal_tci_approvals LIMIT 0') !== false;
  } catch (Throwable) {
    $ok = false;
  }
  return $ready[$key] = $ok;
}

/** The levels of every tool from the stored rows (pure): a tool without a row keeps its default. */
function coreui_tci_rights_levels(array $stored): array {
  $out = [];
  foreach (COREUI_TCI_RIGHTS as $tool => $right) {
    if (!array_key_exists($tool, $stored)) {
      $out[$tool] = $right['default'];
      continue;
    }
    $level = is_string($stored[$tool]) ? $stored[$tool] : '';
    // A level this version does not know (a later version's, a damaged row) allows nothing.
    $out[$tool] = in_array($level, $right['levels'], true) ? $level : 'deny';
  }
  return $out;
}

function coreui_tci_rights_forget(): void {
  unset($GLOBALS['COREUI_TCI_RIGHTS_CACHE']);
}

/** The TCI's rights: tool => level. Before migration 079 every tool keeps its default (nothing narrows). */
function coreui_tci_rights(PDO $pdo, int $uid, string $tciId): array {
  if ($uid <= 0 || $tciId === '' || !coreui_tci_rights_ready($pdo)) return coreui_tci_rights_levels([]);
  $cache = $GLOBALS['COREUI_TCI_RIGHTS_CACHE'] ?? null;
  $key = $uid . ':' . $tciId . ':' . spl_object_id($pdo);
  if (is_array($cache) && $cache['key'] === $key && microtime(true) - $cache['at'] < COREUI_TCI_RIGHTS_CACHE_SECONDS) {
    return $cache['levels'];
  }
  $st = $pdo->prepare('SELECT tool, level FROM stu_personal_tci_rights WHERE tci_id = ? AND user_id = ?');
  $st->execute([$tciId, $uid]);
  $stored = [];
  foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) $stored[(string)$row['tool']] = (string)$row['level'];
  $levels = coreui_tci_rights_levels($stored);
  $GLOBALS['COREUI_TCI_RIGHTS_CACHE'] = ['key' => $key, 'at' => microtime(true), 'levels' => $levels];
  return $levels;
}

/**
 * The level of $tool for this request: its default in Mara's chats, 'deny' for a TCI whose row is gone or whose rights
 * cannot be read. A tool without a right of its own is 'allow'.
 */
function coreui_tci_tool_level(string $tool, ?PDO $pdo = null): string {
  if (!isset(COREUI_TCI_RIGHTS[$tool])) return 'allow';
  $tci = function_exists('coreui_tci_current') ? coreui_tci_current() : null;
  if ($tci === null) return COREUI_TCI_RIGHTS[$tool]['default'];
  if (!empty($tci['missing'])) return 'deny';
  try {
    $pdo ??= stu_pdo();
    return coreui_tci_rights($pdo, (int)$tci['user_id'], (string)$tci['id'])[$tool];
  } catch (Throwable) {
    return 'deny';
  }
}

/**
 * Whether this request may use $tool as far as the person's TCI goes. Always true in Mara's chats. The owner's and the
 * server's switches are asked by the caller as before: a right never grants what they switched off.
 */
function coreui_tci_tool_allowed(string $tool, ?PDO $pdo = null): bool {
  return coreui_tci_tool_level($tool, $pdo) !== 'deny';
}

/** How long a research plan of this request counts down: $default, or 0 when it waits for the person's Starten. */
function coreui_tci_research_autostart(int $default, ?PDO $pdo = null): int {
  return coreui_tci_tool_level('research', $pdo) === 'ask' ? 0 : $default;
}

/**
 * The TCI's answer when the person chose a research in its chat that its rights do not allow, '' when it may (in its
 * own voice; it names where the person changes it).
 */
function coreui_tci_research_refusal(?PDO $pdo = null): string {
  if (function_exists('coreui_tci_current') && coreui_tci_current() === null) return '';
  if (!coreui_tci_tool_allowed('research', $pdo)) {
    return 'Eine gründliche Recherche hast du mir in meinen Freigaben nicht erlaubt. Wenn du das ändern möchtest, '
      . 'findest du es in meinem Profil unter Freigaben.';
  }
  if (!coreui_tci_tool_allowed('web', $pdo)) {
    return 'Für eine gründliche Recherche brauche ich die Websuche, und die hast du mir in meinen Freigaben nicht erlaubt. '
      . 'Du kannst sie in meinem Profil unter Freigaben einschalten.';
  }
  return '';
}

/**
 * What the TCI's system text says about its rights (pure): which tools it may not use, and how it works where the
 * person decides. '' when every tool keeps its default.
 */
function coreui_tci_rights_prompt(array $levels): string {
  $levels = coreui_tci_rights_levels($levels);
  $denied = [];
  foreach ($levels as $tool => $level) if ($level === 'deny') $denied[] = COREUI_TCI_RIGHT_NAMES[$tool];
  $lines = [];
  if ($denied !== []) {
    $lines[] = '- Nicht erlaubt: ' . implode(', ', $denied) . '. Nutze das nicht und biete es nicht an. Bittet die Person '
      . 'darum, sag ihr ehrlich, dass sie es dir in deinen Freigaben nicht erlaubt hat und es in deinem Profil unter '
      . 'Freigaben ändern kann.';
  }
  if ($levels['browse_write'] === 'allow') {
    $lines[] = '- Auf Webseiten handeln: Du darfst Formulare auf einer HTTPS-Website, deren Adresse die Person im aktuellen Auftrag ausdrücklich genannt hat, ohne zusätzliche Rückfrage vorbereiten. Andere Websites und das Absenden oder andere sichtbare Änderungen benötigen weiterhin die Freigabe. Geschützte Aktionen bleiben ausgeschlossen.';
  }
  if ($levels['research'] === 'ask') {
    $lines[] = '- Gründliche Recherche: Dein Plan startet nicht von selbst. Die Person startet ihn, wenn sie ihn gelesen hat.';
  }
  if ($lines === []) return '';
  return "Deine Freigaben (die Person hat sie in deinem Profil festgelegt; sie gelten vor jeder Arbeitsanweisung):\n"
    . implode("\n", $lines);
}

/** The block for this request's TCI ('' for Mara and while every tool keeps its default). */
function coreui_tci_rights_turn_block(?PDO $pdo = null): string {
  $tci = function_exists('coreui_tci_current') ? coreui_tci_current() : null;
  if ($tci === null) return '';
  if (!empty($tci['missing'])) return coreui_tci_rights_prompt(array_fill_keys(array_keys(COREUI_TCI_RIGHTS), 'deny'));
  try {
    $pdo ??= stu_pdo();
    return coreui_tci_rights_prompt(coreui_tci_rights($pdo, (int)$tci['user_id'], (string)$tci['id']));
  } catch (Throwable) {
    return coreui_tci_rights_prompt(array_fill_keys(array_keys(COREUI_TCI_RIGHTS), 'deny'));
  }
}

/** One decision of the person for their TCI that no other log keeps. */
function coreui_tci_approval_log(PDO $pdo, int $uid, string $tciId, string $kind, string $subject, string $decision,
    string $detail = '', ?int $turnId = null): void {
  if ($uid <= 0 || $tciId === '' || !coreui_tci_rights_ready($pdo)) return;
  $pdo->prepare('INSERT INTO stu_personal_tci_approvals (user_id, tci_id, kind, subject, decision, detail, turn_id) '
    . 'VALUES (?, ?, ?, ?, ?, ?, ?)')
    ->execute([$uid, $tciId, mb_substr($kind, 0, 16, 'UTF-8'), mb_substr($subject, 0, 40, 'UTF-8'),
      mb_substr($decision, 0, 16, 'UTF-8'), mb_substr(trim((string)preg_replace('/[\p{C}\s]+/u', ' ', $detail)), 0, 160, 'UTF-8'),
      $turnId !== null && $turnId > 0 ? $turnId : null]);
}

/**
 * The person sets what their TCI may do with $tool. Possible while the TCI is paused and while the owner has switched
 * the area off (taking a right back must always be possible). Returns what changed and what was stopped at once.
 */
function coreui_tci_right_set(PDO $pdo, int $uid, mixed $tool, mixed $level): array {
  $tci = coreui_tci_require($pdo, $uid, true);
  if (!is_string($tool) || !isset(COREUI_TCI_RIGHTS[$tool]) || !is_string($level)
      || !in_array($level, COREUI_TCI_RIGHTS[$tool]['levels'], true)) {
    coreui_tci_fail('invalid_input', 422);
  }
  if (!coreui_tci_rights_ready($pdo)) coreui_tci_fail('migration_required', 503);
  coreui_tci_rights_forget();
  $before = coreui_tci_rights($pdo, $uid, $tci['id'])[$tool];
  if ($before === $level) return ['changed' => false, 'effects' => coreui_tci_rights_no_effects()];
  // Inside a caller's transaction (the account's own work, a selftest) the caller commits or rolls back.
  $own = !$pdo->inTransaction();
  if ($own) $pdo->beginTransaction();
  try {
    $pdo->prepare('INSERT INTO stu_personal_tci_rights (tci_id, user_id, tool, level) VALUES (?, ?, ?, ?) '
      . 'ON DUPLICATE KEY UPDATE level = VALUES(level), updated_at = NOW()')->execute([$tci['id'], $uid, $tool, $level]);
    coreui_tci_approval_log($pdo, $uid, $tci['id'], 'right', $tool, $level, $before);
    if ($own) $pdo->commit();
  } catch (Throwable $e) {
    if ($own && $pdo->inTransaction()) $pdo->rollBack();
    throw $e;
  }
  coreui_tci_rights_forget();
  return ['changed' => true, 'effects' => coreui_tci_rights_revoke($pdo, $uid, $tci, $tool, $level, $before)];
}

function coreui_tci_rights_no_effects(): array {
  return ['writing_stopped' => 0, 'tasks_stopped' => 0, 'research_stopped' => 0, 'plans_waiting' => 0];
}

/** What a right taken back stops at once in the TCI's conversations (see the file's header). */
function coreui_tci_rights_revoke(PDO $pdo, int $uid, array $tci, string $tool, string $level, string $before = ''): array {
  $out = coreui_tci_rights_no_effects();
  $sessions = coreui_tci_session_ids($pdo, $uid, (string)$tci['id']);
  if ($sessions === []) return $out;
  if (($level === 'deny' && ($tool === 'browse_write' || $tool === 'browse'))
      || ($tool === 'browse_write' && $before === 'allow' && $level === 'ask')) {
    $out['writing_stopped'] = coreui_tci_revoke_writing($pdo, $uid, $sessions);
  }
  if ($level === 'deny' && $tool === 'browse') $out['tasks_stopped'] = coreui_tci_revoke_browser($pdo, $uid, $sessions);
  if ($level === 'deny' && ($tool === 'research' || $tool === 'web')) {
    $out['research_stopped'] = coreui_tci_revoke_research($pdo, $uid, $sessions);
  }
  if ($tool === 'research' && $level === 'ask') $out['plans_waiting'] = coreui_tci_research_hold($pdo, $uid, $sessions);
  return $out;
}

/** Placeholders for an IN list. */
function coreui_tci_rights_in(array $values): string {
  return implode(',', array_fill(0, count($values), '?'));
}

/**
 * Writing ends in the chat's open browser tasks: the task loses its write scope (the worker reads it again before every
 * step), every open request and website permission ends, and a card waiting for the person closes. The task goes on
 * reading. Returns how many tasks it ended for.
 */
function coreui_tci_revoke_writing(PDO $pdo, int $uid, array $sessions): int {
  if (!function_exists('coreui_browse_write_ready') || !coreui_browse_write_ready($pdo)) return 0;
  $st = $pdo->prepare("SELECT id, status, channel, recipient_uid, session_id, write_scope, wait_kind, wait_info, wait_key, wait_seq,"
    . " (wait_until IS NOT NULL AND wait_until >= NOW()) AS wait_open FROM stu_ember_browse_jobs"
    . " WHERE recipient_uid = ? AND channel = 'console' AND write_scope = 'write' AND status IN ('queued', 'running')"
    . ' AND session_id IN (' . coreui_tci_rights_in($sessions) . ')');
  $st->execute(array_merge([$uid], $sessions));
  $count = 0;
  foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $job) {
    $jobId = (int)$job['id'];
    $own = !$pdo->inTransaction();
    if ($own) $pdo->beginTransaction();
    try {
      $scope = $pdo->prepare("UPDATE stu_ember_browse_jobs SET write_scope = NULL WHERE id = ? AND recipient_uid = ? AND write_scope = 'write'");
      $scope->execute([$jobId, $uid]);
      if ($scope->rowCount() === 1) {
        coreui_browse_write_stop_all($pdo, $jobId, $uid, 'tci_right');
        coreui_browse_write_log($pdo, $jobId, $uid, null, '', 'write_stopped', 'tci_right');
        if ((string)$job['status'] === 'running' && in_array((string)($job['wait_kind'] ?? ''), COREUI_BROWSE_WRITE_WAIT_KINDS, true)
            && !empty($job['wait_open'])) {
          coreui_browse_write_wake($pdo, $job, $uid, 'write_stop', ['id' => 0], false);
        }
        $count++;
      }
      if ($own) $pdo->commit();
    } catch (Throwable $e) {
      if ($own && $pdo->inTransaction()) $pdo->rollBack();
      throw $e;
    }
  }
  return $count;
}

/**
 * The chat's open browser tasks end: through their run, as the chat's stop button ends them (a waiting task at once, a
 * running one at its worker's next check); a waiting task without a run directly. Returns how many tasks ended.
 */
function coreui_tci_revoke_browser(PDO $pdo, int $uid, array $sessions): int {
  try {
    $st = $pdo->prepare("SELECT id, session_id, status FROM stu_ember_browse_jobs WHERE recipient_uid = ? AND channel = 'console'"
      . " AND status IN ('queued', 'running') AND session_id IN (" . coreui_tci_rights_in($sessions) . ')');
    $st->execute(array_merge([$uid], $sessions));
    $jobs = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
  } catch (Throwable) {
    return 0;
  }
  $count = 0;
  foreach ($jobs as $job) {
    $run = coreui_tci_rights_task_run($pdo, $uid, (string)$job['session_id'], 'browse', (int)$job['id']);
    if ($run !== '' && function_exists('coreui_agent_run_request_cancel')) {
      coreui_agent_run_request_cancel($pdo, $uid, (string)$job['session_id'], $run);
      $count++;
      continue;
    }
    $direct = $pdo->prepare("UPDATE stu_ember_browse_jobs SET status = 'error', error = 'async_cancelled', finished_at = NOW()"
      . " WHERE id = ? AND recipient_uid = ? AND channel = 'console' AND status = 'queued'");
    $direct->execute([(int)$job['id'], $uid]);
    $count += $direct->rowCount();
  }
  return $count;
}

/** The open run a browser or research task of this chat belongs to, '' when there is none. */
function coreui_tci_rights_task_run(PDO $pdo, int $uid, string $sessionId, string $kind, int $jobId): string {
  $open = "('queued', 'running', 'waiting_tool')";
  try {
    $st = $pdo->prepare('SELECT b.run_id FROM stu_console_task_jobs b JOIN stu_console_agent_runs r ON r.run_id = b.run_id'
      . ' AND r.user_id = b.user_id AND r.session_id = b.session_id WHERE b.user_id = ? AND b.session_id = ? AND b.job_kind = ?'
      . ' AND b.job_id = ? AND r.status IN ' . $open . ' LIMIT 1');
    $st->execute([$uid, $sessionId, $kind, $jobId]);
    $run = $st->fetchColumn();
    if (is_string($run) && $run !== '') return $run;
  } catch (Throwable) {
    // Without migration 065 only the run's own browser task is known.
  }
  if ($kind !== 'browse') return '';
  try {
    $st = $pdo->prepare('SELECT run_id FROM stu_console_agent_runs WHERE user_id = ? AND session_id = ? AND browse_job_id = ?'
      . ' AND status IN ' . $open . ' LIMIT 1');
    $st->execute([$uid, $sessionId, $jobId]);
    $run = $st->fetchColumn();
    return is_string($run) ? $run : '';
  } catch (Throwable) {
    return '';
  }
}

/** The chat's open research ends (a plan at once, a running one at its worker's next check). Returns how many. */
function coreui_tci_revoke_research(PDO $pdo, int $uid, array $sessions): int {
  if (!function_exists('coreui_dr_ready') || !coreui_dr_ready($pdo)) return 0;
  $st = $pdo->prepare("SELECT id FROM stu_deep_research_runs WHERE user_id = ? AND status IN ('planned', 'editing', 'queued', 'running', 'writing')"
    . ' AND session_id IN (' . coreui_tci_rights_in($sessions) . ')');
  $st->execute(array_merge([$uid], $sessions));
  $count = 0;
  foreach (array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN) ?: []) as $id) {
    if (coreui_dr_cancel($pdo, $uid, $id) === 'missing') continue;
    if (function_exists('coreui_task_jobs_reconcile_job')) coreui_task_jobs_reconcile_job($pdo, $uid, 'research', $id);
    $count++;
  }
  return $count;
}

/** A research plan that counts down waits for Starten instead. Returns how many plans stopped counting. */
function coreui_tci_research_hold(PDO $pdo, int $uid, array $sessions): int {
  if (!function_exists('coreui_dr_ready') || !coreui_dr_ready($pdo)) return 0;
  $st = $pdo->prepare("UPDATE stu_deep_research_runs SET autostart_at = NULL WHERE user_id = ? AND status = 'planned'"
    . ' AND autostart_at IS NOT NULL AND session_id IN (' . coreui_tci_rights_in($sessions) . ')');
  $st->execute(array_merge([$uid], $sessions));
  return $st->rowCount();
}

/**
 * Why the person may not start this research of their TCI's chat now ('' when they may): its rights no longer allow
 * research or the web search. A research outside a TCI's chat is not asked here.
 */
function coreui_tci_research_start_refusal(PDO $pdo, int $uid, array $researchRow): string {
  $tci = function_exists('coreui_tci_for_session') ? coreui_tci_for_session($pdo, $uid, (string)($researchRow['session_id'] ?? '')) : null;
  if ($tci === null) return '';
  if (!empty($tci['missing'])) return 'tci_not_found';
  $rights = coreui_tci_rights($pdo, $uid, (string)$tci['id']);
  return $rights['research'] === 'deny' || $rights['web'] === 'deny' ? 'tci_right_denied' : '';
}

/** The person started or stopped a research of their TCI's chat: it goes into the TCI's history. */
function coreui_tci_research_decided(PDO $pdo, int $uid, array $researchRow, string $decision): void {
  $sessionId = (string)($researchRow['session_id'] ?? '');
  $tci = function_exists('coreui_tci_for_session') ? coreui_tci_for_session($pdo, $uid, $sessionId) : null;
  if ($tci === null || !empty($tci['missing'])) return;
  $turn = null;
  try {
    $st = $pdo->prepare("SELECT r.turn_id FROM stu_console_task_jobs b JOIN stu_console_agent_runs r ON r.run_id = b.run_id"
      . " AND r.user_id = b.user_id AND r.session_id = b.session_id WHERE b.user_id = ? AND b.session_id = ? AND b.job_kind = 'research'"
      . ' AND b.job_id = ? ORDER BY r.created_at DESC LIMIT 1');
    $st->execute([$uid, $sessionId, (int)$researchRow['id']]);
    $value = $st->fetchColumn();
    $turn = $value !== false ? (int)$value : null;
  } catch (Throwable) {
    $turn = null;
  }
  coreui_tci_approval_log($pdo, $uid, (string)$tci['id'], 'research', (string)(int)$researchRow['id'], $decision,
    (string)($researchRow['title'] ?? ''), $turn);
}

function coreui_tci_approval_time(int $unix): ?string {
  return $unix > 0 ? gmdate('c', $unix) : null;
}

/**
 * The history of the person's decisions for their TCI, newest first (at most COREUI_TCI_APPROVALS_MAX): rights changes
 * and research decisions, and what the browser's own log keeps of the chat's tasks. Each entry names its activity (the
 * request it belongs to) where there is one.
 */
function coreui_tci_approval_history(PDO $pdo, int $uid, array $tci, int $limit = COREUI_TCI_APPROVALS_MAX): array {
  $limit = max(1, min(COREUI_TCI_APPROVALS_MAX, $limit));
  $items = [];
  if (coreui_tci_rights_ready($pdo)) {
    $st = $pdo->prepare('SELECT id, kind, subject, decision, detail, turn_id, UNIX_TIMESTAMP(created_at) AS unix_time'
      . ' FROM stu_personal_tci_approvals WHERE user_id = ? AND tci_id = ? ORDER BY id DESC LIMIT ' . $limit);
    $st->execute([$uid, (string)$tci['id']]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
      $kind = (string)$row['kind'];
      $items[] = ['source' => $kind === 'right' ? 'right' : 'research', 'event' => (string)$row['decision'],
        'subject' => (string)$row['subject'], 'detail' => (string)$row['detail'], 'host' => '',
        'activity' => $row['turn_id'] !== null ? (int)$row['turn_id'] : null, 'unix' => (int)$row['unix_time'], 'order' => (int)$row['id']];
    }
  }
  $sessions = coreui_tci_session_ids($pdo, $uid, (string)$tci['id']);
  if ($sessions !== [] && function_exists('coreui_browse_write_ready') && coreui_browse_write_ready($pdo)) {
    $events = COREUI_TCI_APPROVAL_BROWSER_EVENTS;
    $st = $pdo->prepare('SELECT l.id, l.event, l.origin, l.detail, UNIX_TIMESTAMP(l.created_at) AS unix_time, j.trigger_message_id'
      . " FROM stu_ember_browse_write_log l JOIN stu_ember_browse_jobs j ON j.id = l.job_id AND j.recipient_uid = l.user_id AND j.channel = 'console'"
      . ' WHERE l.user_id = ? AND j.session_id IN (' . coreui_tci_rights_in($sessions) . ') AND l.event IN (' . coreui_tci_rights_in($events) . ')'
      . ' ORDER BY l.id DESC LIMIT ' . $limit);
    $st->execute(array_merge([$uid], $sessions, $events));
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
      $origin = (string)$row['origin'];
      $items[] = ['source' => 'browser', 'event' => (string)$row['event'], 'subject' => '',
        'detail' => mb_substr((string)$row['detail'], 0, 160, 'UTF-8'),
        'host' => $origin !== '' ? (string)(parse_url($origin, PHP_URL_HOST) ?: '') : '',
        'activity' => (int)($row['trigger_message_id'] ?? 0) > 0 ? (int)$row['trigger_message_id'] : null,
        'unix' => (int)$row['unix_time'], 'order' => (int)$row['id']];
    }
  }
  usort($items, static fn(array $a, array $b): int => [$b['unix'], $b['source'] === 'browser' ? 0 : 1, $b['order']]
    <=> [$a['unix'], $a['source'] === 'browser' ? 0 : 1, $a['order']]);
  return array_map(static function (array $item): array {
    $item['time'] = coreui_tci_approval_time($item['unix']);
    unset($item['unix'], $item['order']);
    return $item;
  }, array_slice($items, 0, $limit));
}

/** The websites the TCI may act on right now, in the chat's running browser tasks; each can be taken back. */
function coreui_tci_approval_grants(PDO $pdo, int $uid, array $tci): array {
  $sessions = coreui_tci_session_ids($pdo, $uid, (string)$tci['id']);
  if ($sessions === [] || !function_exists('coreui_browse_write_ready') || !coreui_browse_write_ready($pdo)) return [];
  $st = $pdo->prepare('SELECT w.id, w.job_id, w.origin, UNIX_TIMESTAMP(w.decided_at) AS granted_unix,'
    . ' TIMESTAMPDIFF(SECOND, NOW(), w.expires_at) AS seconds_left, j.session_id, j.trigger_message_id'
    . " FROM stu_ember_browse_writes w JOIN stu_ember_browse_jobs j ON j.id = w.job_id AND j.recipient_uid = w.user_id"
    . " AND j.channel = 'console' AND j.status = 'running' AND j.write_scope = 'write'"
    . " WHERE w.user_id = ? AND w.kind = 'site' AND w.status = 'granted' AND w.expires_at > NOW()"
    . ' AND j.session_id IN (' . coreui_tci_rights_in($sessions) . ') ORDER BY w.id DESC LIMIT ' . COREUI_TCI_APPROVAL_GRANTS_MAX);
  $st->execute(array_merge([$uid], $sessions));
  $out = [];
  foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
    $origin = (string)$row['origin'];
    $out[] = ['job_id' => (int)$row['job_id'], 'session_id' => (string)$row['session_id'], 'origin' => $origin,
      'host' => (string)(parse_url($origin, PHP_URL_HOST) ?: ''), 'seconds_left' => max(0, (int)$row['seconds_left']),
      'granted_at' => coreui_tci_approval_time((int)$row['granted_unix']),
      'activity' => (int)($row['trigger_message_id'] ?? 0) > 0 ? (int)$row['trigger_message_id'] : null];
  }
  return $out;
}

/**
 * The page's Freigaben area: each tool with its level, its levels and whether the owner and the server allow it at all
 * ($server: tool => bool, from the same switches as Mara's chat; a tool they switched off cannot be set), the websites
 * allowed right now and the history.
 */
function coreui_tci_approvals_state(PDO $pdo, int $uid, array $tci, array $server): array {
  $ready = coreui_tci_rights_ready($pdo);
  $levels = coreui_tci_rights($pdo, $uid, (string)$tci['id']);
  $rights = [];
  foreach (COREUI_TCI_RIGHTS as $tool => $right) {
    $rights[] = ['tool' => $tool, 'level' => $levels[$tool], 'levels' => $right['levels'], 'default' => $right['default'],
      'server' => (bool)($server[$tool] ?? true)];
  }
  return ['ok' => true, 'available' => $ready, 'reason' => $ready ? '' : 'migration_required', 'tci_id' => (string)$tci['id'],
    'rights' => $rights, 'grants' => coreui_tci_approval_grants($pdo, $uid, $tci),
    'history' => coreui_tci_approval_history($pdo, $uid, $tci)];
}

/**
 * 0.9.69: what the person can decide on an activity's page while it needs them ($state attention): a website or an
 * action of its browser task (the same request the chat's card shows), or its research plan. A sign-in, a check or a
 * takeover stays in the chat ('chat'). Null when nothing waits for the person.
 */
function coreui_tci_activity_decision(PDO $pdo, int $uid, string $sessionId, string $state, ?string $wait, array $task): ?array {
  if ($state !== 'attention' || $wait === null || $sessionId === '') return null;
  $tci = function_exists('coreui_tci_for_session') ? coreui_tci_for_session($pdo, $uid, $sessionId) : null;
  if ($tci === null) return null;
  $rights = !empty($tci['missing']) ? coreui_tci_rights_levels(array_fill_keys(array_keys(COREUI_TCI_RIGHTS), 'deny'))
    : coreui_tci_rights($pdo, $uid, (string)$tci['id']);
  if ($wait === 'research_plan') {
    $id = (int)($task['research']['id'] ?? 0);
    $row = $id > 0 && function_exists('coreui_dr_row') ? coreui_dr_row($pdo, $uid, $id) : null;
    if ($row === null || (string)$row['session_id'] !== $sessionId || !in_array((string)$row['status'], ['planned', 'editing'], true)) return null;
    return ['type' => 'research', 'id' => $id, 'status' => (string)$row['status'], 'title' => (string)$row['title'],
      'steps' => coreui_dr_steps($row), 'may_start' => $rights['research'] !== 'deny' && $rights['web'] !== 'deny'];
  }
  if (in_array($wait, ['write_site', 'write_commit'], true)) {
    $jobId = (int)($task['browse']['id'] ?? 0);
    if ($jobId <= 0 || !function_exists('coreui_browse_write_public')) return null;
    $st = $pdo->prepare('SELECT status, write_scope, wait_kind, wait_info, wait_seq, TIMESTAMPDIFF(SECOND, NOW(), wait_until) AS wait_left'
      . " FROM stu_ember_browse_jobs WHERE id = ? AND recipient_uid = ? AND session_id = ? AND channel = 'console' LIMIT 1");
    $st->execute([$jobId, $uid, $sessionId]);
    $job = $st->fetch(PDO::FETCH_ASSOC);
    // Writing taken back (the right, or the person's Schreiben beenden): the question no longer stands; the worker closes it.
    if (!is_array($job) || (string)$job['status'] !== 'running' || (string)$job['wait_kind'] !== $wait
        || (string)$job['write_scope'] !== 'write') return null;
    $public = coreui_browse_write_public($wait, (string)($job['wait_info'] ?? ''), (int)$job['wait_seq'], (int)($job['wait_left'] ?? 0));
    if ($public === null) return null;
    return ['type' => 'browser', 'session_id' => $sessionId, 'job_id' => $jobId, 'wait' => $public,
      'may_allow' => $rights['browse_write'] !== 'deny' && $rights['browse'] !== 'deny'];
  }
  return ['type' => 'chat', 'wait' => $wait];
}

/*
 * 0.9.69 (operator, 30.12.2026: a personal TCI works on its own, around the clock): in the TCI's chat the + menu only
 * attaches files. The TCI itself starts a thorough research ([DEEP: ...]) and a browser task that may change things on
 * websites ([ERLEDIGEN: ...]) when the request needs it or the person asks for it. Its rights decide (research,
 * browse_write), the owner's and the server's switches as before, and in the browser the person allows each website unless the
 * explicit HTTPS draft permission applies, and confirms each submit (api/browse_write.php). In Mara's chats neither marker means anything.
 */
const COREUI_TCI_DEEP_MARKER_RE = '~\[[ \t]*DEEP[ \t]*:\s*([^\]\r\n]+)\]~iu';
const COREUI_TCI_TASK_MARKER_RE = '~\[[ \t]*ERLEDIGEN[ \t]*:\s*([^\]\r\n]+)\]~iu';
const COREUI_TCI_DEEP_TOPIC_MAX = 400;
const COREUI_TCI_TASK_GOAL_MAX = 200;

/** The text of a marker in a reply, outside code (pure); null without it. */
function coreui_tci_marker_text(string $reply, string $re, int $max): ?string {
  $plain = (string)preg_replace('~```[\s\S]*?```|`[^`\r\n]*`~u', '', $reply);
  if (preg_match($re, $plain, $m) !== 1) return null;
  $text = trim(mb_substr(trim((string)preg_replace('~\s+~u', ' ', $m[1])), 0, $max, 'UTF-8'));
  return $text !== '' ? $text : null;
}

/** Whether this request speaks as the person's TCI (a conversation whose TCI is gone does not). */
function coreui_tci_speaks(): bool {
  $tci = function_exists('coreui_tci_current') ? coreui_tci_current() : null;
  return $tci !== null && empty($tci['missing']);
}

/** The topic of the TCI's own thorough research in this reply, or null (Mara's chats: always null). */
function coreui_tci_deep_goal(string $reply): ?string {
  return coreui_tci_speaks() ? coreui_tci_marker_text($reply, COREUI_TCI_DEEP_MARKER_RE, COREUI_TCI_DEEP_TOPIC_MAX) : null;
}

/**
 * The goal of the TCI's own browser task in this reply, or null (Mara's chats: always null). ember_extract_browse_marker()
 * takes it like a [BROWSE:] goal and notes it, so only this goal may get the write scope (ember_browse_enqueue()).
 */
function coreui_tci_task_goal(string $reply): ?string {
  return coreui_tci_speaks() ? coreui_tci_marker_text($reply, COREUI_TCI_TASK_MARKER_RE, COREUI_TCI_TASK_GOAL_MAX) : null;
}

/** Whether a browser goal of this request is the TCI's own browser task (and so may ask to change things). */
function coreui_tci_task_goal_is(string $goal): bool {
  $noted = $GLOBALS['COREUI_TCI_TASK_GOAL'] ?? null;
  return coreui_tci_speaks() && is_string($noted) && $noted !== '' && $noted === trim($goal);
}

/** The TCI's answer when it starts a thorough research itself: the plan card, or why it cannot. */
function coreui_tci_deep_reply(PDO $pdo, int $uid, string $sessionId, string $topic): string {
  $refusal = coreui_tci_research_refusal($pdo);
  if ($refusal !== '') return $refusal;
  if (!function_exists('coreui_dr_reply')) return 'Eine gründliche Recherche kann ich auf diesem Server gerade nicht starten.';
  $guest = function_exists('coreui_ai_account_is_guest') && coreui_ai_account_is_guest($pdo, $uid);
  return coreui_dr_reply($pdo, $uid, $sessionId, $topic, ['tool' => 'deep', 'size' => 'normal'], $guest,
    function_exists('ember_web_enabled') && ember_web_enabled());
}

/**
 * What the TCI's system text says about its own work (pure): the two markers it may use, only where its rights and the
 * server allow them ($deepOn, $taskOn). '' when neither is allowed.
 */
function coreui_tci_autonomy_prompt(array $levels, bool $deepOn, bool $taskOn): string {
  $levels = coreui_tci_rights_levels($levels);
  $lines = [];
  if ($deepOn && $levels['research'] !== 'deny' && $levels['web'] !== 'deny') {
    $lines[] = '- Braucht eine Frage eine gründliche Recherche mit einem Bericht aus vielen Quellen, oder bittet die Person '
      . 'darum, antworte nur mit [DEEP: konkrete Recherchefrage]. Du machst dann einen Plan und recherchierst danach selbst.';
  }
  if ($taskOn && $levels['browse'] !== 'deny' && $levels['browse_write'] !== 'deny') {
    $lines[] = '- Soll im Browser etwas erledigt werden, das auf einer Webseite etwas ändert (ein Formular ausfüllen, '
      . 'etwas eintragen, buchen oder absenden), oder bittet die Person darum, antworte nur mit '
      . '[ERLEDIGEN: konkreter Auftrag]. '
      . ($levels['browse_write'] === 'allow'
        ? 'Auf einer ausdrücklich im Auftrag genannten HTTPS-Website darfst du Formulare direkt vorbereiten. Jede andere Website und jedes Absenden brauchen eine Freigabe.'
        : 'Die Person erlaubt jede Webseite und bestätigt jedes Absenden selbst.');
  }
  if ($lines === []) return '';
  return "Du arbeitest selbstständig (die Person muss dafür nichts im Menü wählen):\n" . implode("\n", $lines)
    . "\n- Wie bei den anderen Werkzeugen: nur der Marker, ohne weitere Worte.";
}

/** The block for this request's TCI ('' for Mara): which of its own work it may start in this request. */
function coreui_tci_autonomy_turn_block(?PDO $pdo = null): string {
  if (!coreui_tci_speaks()) return '';
  $tci = coreui_tci_current();
  try {
    $pdo ??= stu_pdo();
    $levels = coreui_tci_rights($pdo, (int)$tci['user_id'], (string)$tci['id']);
  } catch (Throwable) {
    return '';
  }
  $web = function_exists('ember_web_enabled') && ember_web_enabled();
  $deepOn = $web && function_exists('coreui_dr_ready') && coreui_dr_ready($pdo);
  $taskOn = function_exists('ember_browse_enabled') && ember_browse_enabled()
    && function_exists('ember_browse_task_allowed') && ember_browse_task_allowed((int)$tci['user_id']);
  return implode("\n\n", array_filter([coreui_tci_autonomy_prompt($levels, $deepOn, $taskOn),
    coreui_tci_work_prompt($web && ($levels['web'] ?? 'deny') !== 'deny',
      function_exists('ember_browse_enabled') && ember_browse_enabled() && ($levels['browse'] ?? 'deny') !== 'deny')],
    static fn(string $part): bool => $part !== ''));
}

/*
 * 0.9.69 (operator's work order, 30.12.2026: the personal TCI finishes work with the tools it may use instead of handing
 * it back). The work loop and its tools stay those of api/console_agent_loop.php (one serial Core queue, the same step
 * bound of six steps, the same tool runner); for the TCI it only adds what to check after each tool result, how to say
 * that a result is partial, and what its activity then shows. The Core decides from the meaning of the request which
 * tool comes next; nothing here picks a tool by keywords. In Mara's chats none of it applies.
 */
const COREUI_TCI_OPEN_MARKER_RE = '~\[[ \t]*OFFEN[ \t]*:\s*([^\]\r\n]+)\]~iu';
const COREUI_TCI_OPEN_MAX = 200;
/** The work event of a partial result (ASCII, as every work event title); the activity shows it as "Teilweise erledigt". */
const COREUI_TCI_PARTIAL_TITLE = 'Teilergebnis: es fehlt noch etwas';

/** How the TCI works on a request with its tools (pure): the general rules, '' without any tool to fetch something. */
function coreui_tci_work_prompt(bool $webOn, bool $browseOn): string {
  if (!$webOn && !$browseOn) return '';
  return "Wenn die Person dir einen Auftrag gibt (etwas nachsehen, herausfinden, vergleichen, erledigen):\n"
    . "- Du lieferst das Ergebnis selbst: die gefragten Angaben, nicht nur einen Link und nie den Rat, es in einer App oder auf einer Webseite selbst nachzusehen.\n"
    . "- Nennt sie mehrere Orte, Dinge oder Zeiträume, deckst du jeden davon ab. In [WEB: ...] nennst du mehrere Orte mit Komma getrennt; "
    . "für Wetter bekommst du so für jeden Ort Live-Daten mit Stundenwerten.\n"
    . "- Reicht ein Suchergebnis nicht (nur allgemeine Seiten, nur Tageswerte, ein falscher Ort), machst du selbst den nächsten Schritt: genauer suchen"
    . ($browseOn ? ' oder mit [BROWSE: ...] die passende Seite selbst lesen' : '') . ".\n"
    . "- Hakt die Person nach einem unvollständigen Ergebnis nach, setzt du den ursprünglichen Auftrag fort und holst gezielt, was gefehlt hat, "
    . "statt ihre Nachricht zu wiederholen.\n"
    . "- Für Small Talk, Grüße und das, was du sicher weißt, brauchst du kein Werkzeug.";
}

/**
 * What the TCI checks after each tool result of its work loop (pure), in place of the general "is that enough" line of
 * coreui_agent_step_prompt(). $last: the step bound is reached and this is the answer.
 */
function coreui_tci_step_review(bool $last): string {
  if ($last) {
    return "Das war dein letzter Arbeitsschritt für diese Nachricht. Antworte jetzt ohne Werkzeugmarker mit dem, was die Ergebnisse "
      . "wirklich belegen, mit Quelle und Datenstand. Fehlt noch ein Teil der Bitte, sag genau, was du versucht hast und was noch fehlt, "
      . "und schreib ganz am Ende eine eigene Zeile [OFFEN: was noch fehlt].\n";
  }
  return "Prüfe das Ergebnis jetzt gegen die Bitte der Person (ihre neue Nachricht oben), bevor du antwortest:\n"
    . "- Deckt es jeden Teil davon ab: jeden genannten Ort, jedes Ding, den gefragten Zeitraum und jede gewünschte Angabe?\n"
    . "- Gehört es wirklich dazu: der gefragte Ort (kein ähnlich klingender), der gefragte Tag und Zeitraum, die gefragte Genauigkeit?\n"
    . "- Fehlt etwas und ein Werkzeug unten kann es holen, antworte nur mit genau einem Marker für diesen nächsten Schritt "
    . "(gezielter suchen oder eine passende Seite aus den Treffern selbst lesen; im Marker steht genau, was noch fehlt). "
    . "Schick die Person nicht zu einer App oder Webseite.\n"
    . "- Wiederhole keinen Schritt, der schon nichts gebracht hat; nimm einen anderen Weg oder eine andere Quelle.\n"
    . "- Ist alles da, antworte vollständig ohne Werkzeugmarker, mit Quelle und Datenstand. Erfinde keine Werte und keine Warnungen.\n"
    . "- Lässt sich ein Teil mit keinem Werkzeug unten beschaffen, antworte mit dem, was belegt ist, sag genau, was du versucht hast "
    . "und was fehlt, und schreib ganz am Ende eine eigene Zeile [OFFEN: was noch fehlt].\n";
}

/** What the TCI says is still missing in this reply ([OFFEN: ...] outside code), or null (Mara's chats: always null). */
function coreui_tci_open_note(string $reply): ?string {
  return coreui_tci_speaks() ? coreui_tci_marker_text($reply, COREUI_TCI_OPEN_MARKER_RE, COREUI_TCI_OPEN_MAX) : null;
}

/** The reply without its [OFFEN: ...] markers outside code (pure); code blocks keep every character. */
function coreui_tci_strip_open(string $reply): string {
  $parts = preg_split('~(```[\s\S]*?```)~u', $reply, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$reply];
  foreach ($parts as $i => $part) {
    if ($i % 2 === 1) continue;
    $part = (string)preg_replace('~^[ \t]*' . substr(COREUI_TCI_OPEN_MARKER_RE, 1, -3) . '[ \t]*(?:\R|\z)~imu', '', $part);
    $parts[$i] = (string)preg_replace(COREUI_TCI_OPEN_MARKER_RE, '', $part);
  }
  return trim(implode('', $parts));
}

/**
 * Before the TCI's reply is saved: a reply that says something is still missing is recorded as a partial result of
 * this request (its activity shows "Teilweise erledigt", api/personal_tci_activities.php) and loses its marker. A reply
 * that was only the marker still tells the person what is missing. Every other reply stays as it is.
 */
function coreui_tci_settle_reply(PDO $pdo, string $reply): string {
  $open = coreui_tci_open_note($reply);
  if ($open === null) return $reply;
  if (function_exists('coreui_work_record')) {
    coreui_work_record($pdo, 'run', 'info', COREUI_TCI_PARTIAL_TITLE, ['reason' => 'partial_result']);
  }
  $text = coreui_tci_strip_open($reply);
  return $text !== '' ? $text : 'Das habe ich noch nicht vollständig herausgefunden. Es fehlt: ' . $open;
}

/**
 * The work loop's tool runner for the TCI (api/console_agent_loop.php): a step that already ran in this request with the
 * same tool and the same input and brought no usable result is not run again; the TCI learns that and takes another way.
 * A request for the next hits of a search ([WEB: WEITER]) is a new step each time. Every other step runs as before.
 */
function coreui_tci_no_repeat_runner(callable $runTool): callable {
  $tried = [];
  return static function (array $tool) use ($runTool, &$tried) {
    $input = trim((string)($tool['input'] ?? ''));
    $key = strcasecmp($input, 'WEITER') === 0 ? ''
      : (string)($tool['tool'] ?? '') . "\n" . mb_strtolower((string)preg_replace('~\s+~u', ' ', $input));
    if ($key !== '' && isset($tried[$key]) && $tried[$key] !== 'success') {
      return ['text' => 'Diesen Schritt (dasselbe Werkzeug mit derselben Eingabe) hast du in dieser Nachricht schon gemacht, '
        . 'und er brachte nichts Verwertbares. Ich habe ihn nicht noch einmal ausgefuehrt. Nimm einen anderen Weg oder eine '
        . 'andere Quelle; geht keiner, antworte mit dem belegten Stand und schreib am Ende [OFFEN: was noch fehlt].',
        'state' => 'info', 'reason' => 'repeated_failed_step'];
    }
    $result = $runTool($tool);
    if ($key !== '') {
      $tried[$key] = is_array($result) ? (string)($result['state'] ?? '')
        : (function_exists('coreui_agent_tool_result_state') ? coreui_agent_tool_result_state($tool, (string)$result) : 'success');
    }
    return $result;
  };
}
