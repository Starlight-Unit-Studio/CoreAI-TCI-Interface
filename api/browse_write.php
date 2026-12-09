<?php
declare(strict_types=1);

/*
 * CoreAI 0.8.94: Mara's browser changes things on a website only with the person's say.
 *
 * The person decides, the server keeps the decision, the worker can only ask:
 * - a site request (wait 'write_site'): may Mara prepare changes on this origin (fill fields,
 *   choose, look at a preview)? The answer holds for this job, this account and this origin only;
 *   leaving the origin or "stop" revokes it, the job's end lets it expire.
 * - a commit request (wait 'write_commit'): one action others see (submit, publish, send, save,
 *   delete, upload, accept) for exactly this page, button and field contents. A confirmation makes
 *   a one-time code: its SHA-256 is stored, the code itself goes to the worker sealed for the key
 *   of this pause (api/browse_handoff.php), valid for COREUI_BROWSE_WRITE_CONFIRM_SECONDS. The worker
 *   uses it once; after a restart of the worker the key is gone, so nothing confirmed earlier can
 *   run again, and an action whose outcome is not known stays "unclear" and is never repeated.
 * Nothing a web page says and nothing the Core writes can make a request granted: only this file,
 * behind the person's session and CSRF token, sets 'granted' or 'confirmed'.
 *
 * The log (stu_ember_browse_write_log) keeps what happened without values: no field contents,
 * passwords, codes or query strings. tools/coreai_browse_write.py is the worker's half.
 */

require_once __DIR__ . '/browse_handoff.php';

const COREUI_BROWSE_WRITE_WAIT_KINDS = ['write_site', 'write_commit'];
const COREUI_BROWSE_WRITE_SITE_SECONDS = 1800;
const COREUI_BROWSE_WRITE_CONFIRM_SECONDS = 120;
const COREUI_BROWSE_WRITE_ACTIONS = ['submit', 'publish', 'send', 'save', 'delete', 'upload', 'accept'];
const COREUI_BROWSE_WRITE_MAX_FIELDS = 12;

/** Columns and tables of migration 066. */
function coreui_browse_write_ready(PDO $pdo): bool {
  try {
    $pdo->query('SELECT write_scope FROM stu_ember_browse_jobs LIMIT 0');
    $pdo->query('SELECT id, job_id, user_id, kind, origin, site_id, run_key, wait_seq, action, label, page, fields_json,
                        fingerprint, status, reason, confirm_hash, asked_at, expires_at, decided_at, started_at, finished_at
                   FROM stu_ember_browse_writes LIMIT 0');
    $pdo->query('SELECT id, job_id, user_id, write_id, origin, event, detail, created_at FROM stu_ember_browse_write_log LIMIT 0');
    return true;
  } catch (Throwable $e) {
    return false;
  }
}

/** "https://host" or "https://host:port" of an address (pure), or null. Only http(s), no user part. */
function coreui_browse_write_origin(string $url): ?string {
  $parts = parse_url(trim($url));
  if (!is_array($parts)) return null;
  $scheme = strtolower((string)($parts['scheme'] ?? ''));
  $host = strtolower(rtrim((string)($parts['host'] ?? ''), '.'));
  if (!in_array($scheme, ['http', 'https'], true) || $host === '' || isset($parts['user']) || isset($parts['pass'])) return null;
  $port = isset($parts['port']) ? (int)$parts['port'] : null;
  if ($port === ($scheme === 'https' ? 443 : 80)) $port = null;
  return $scheme . '://' . $host . ($port !== null ? ':' . $port : '');
}

/**
 * A text for the log without values (pure): no query string or fragment of an address, no email
 * address, no long numbers, no control characters, at most 255 characters.
 */
function coreui_browse_write_redact(string $text): string {
  $text = (string)preg_replace('~[\x00-\x1F\x7F]+~u', ' ', $text);
  $text = (string)preg_replace('~(https?://[^\s?#]*)[?#]\S*~iu', '$1', $text);
  $text = (string)preg_replace('~[\w.+-]+@[\w-]+(?:\.[\w-]+)+~u', '[E-Mail]', $text);
  $text = (string)preg_replace('~\d[\d \-/().]{4,}\d~u', '[Zahl]', $text);
  $text = trim((string)preg_replace('~\s+~u', ' ', $text));
  return mb_substr($text, 0, 255, 'UTF-8');
}

/** The page of an address for the card and the log (pure): origin and path, no query string or fragment. */
function coreui_browse_write_page(string $url): string {
  $origin = coreui_browse_write_origin($url);
  if ($origin === null) return '';
  $path = (string)parse_url(trim($url), PHP_URL_PATH);
  $path = (string)preg_replace('~[\x00-\x20\x7F]+~', '', $path);
  return mb_substr($origin . ($path !== '' ? $path : '/'), 0, 200, 'UTF-8');
}

/** One line of the write log. Never a value; the detail is redacted again here. */
function coreui_browse_write_log(PDO $pdo, int $jobId, int $uid, ?int $writeId, string $origin, string $event, string $detail = ''): void {
  $pdo->prepare('INSERT INTO stu_ember_browse_write_log (job_id, user_id, write_id, origin, event, detail) VALUES (?,?,?,?,?,?)')
    ->execute([$jobId, $uid, $writeId, mb_substr($origin, 0, 255, 'UTF-8'), mb_substr($event, 0, 24, 'UTF-8'),
      coreui_browse_write_redact($detail)]);
}

/**
 * What the card shows of a write request (pure): which site, which action, which button, which
 * page and which fields with what Mara wrote into them, so the person knows what they confirm.
 * The worker writes it into wait_info for the pause only; it is cleared when the pause ends.
 */
function coreui_browse_write_public(?string $kind, ?string $info, int $seq, int $secondsLeft): ?array {
  if ($kind === null || !in_array($kind, COREUI_BROWSE_WRITE_WAIT_KINDS, true)) return null;
  $data = json_decode((string)$info, true);
  if (!is_array($data)) $data = [];
  $id = (int)($data['id'] ?? 0);
  $origin = coreui_browse_write_origin((string)($data['origin'] ?? ''));
  if ($id <= 0 || $origin === null) return null;
  $fields = [];
  if ($kind === 'write_commit') {
    foreach (array_slice(is_array($data['fields'] ?? null) ? $data['fields'] : [], 0, COREUI_BROWSE_WRITE_MAX_FIELDS) as $field) {
      if (!is_array($field)) continue;
      $fields[] = [
        'label' => mb_substr(trim((string)($field['label'] ?? '')), 0, 80, 'UTF-8'),
        'length' => max(0, (int)($field['length'] ?? 0)),
        'preview' => mb_substr((string)($field['preview'] ?? ''), 0, 300, 'UTF-8'),
      ];
    }
  }
  $action = (string)($data['action'] ?? '');
  return [
    'seq' => $seq,
    'kind' => $kind,
    'write_id' => $id,
    'origin' => $origin,
    'host' => (string)parse_url($origin, PHP_URL_HOST),
    'action' => $kind === 'write_commit' && in_array($action, COREUI_BROWSE_WRITE_ACTIONS, true) ? $action : '',
    'label' => mb_substr(trim((string)($data['label'] ?? '')), 0, 120, 'UTF-8'),
    'page' => coreui_browse_write_page((string)($data['page'] ?? '')),
    'fields' => $fields,
    'seconds_left' => max(0, $secondsLeft),
  ];
}

/** The job, if it is this account's console job in this chat, running, with the write columns. */
function coreui_browse_write_job(PDO $pdo, int $uid, int $jobId, string $sessionId): ?array {
  if ($uid <= 0 || $jobId <= 0 || $sessionId === '') return null;
  $st = $pdo->prepare(
    "SELECT id, status, channel, recipient_uid, session_id, write_scope, wait_kind, wait_info, wait_key, wait_seq,
            (wait_until IS NOT NULL AND wait_until >= NOW()) AS wait_open
       FROM stu_ember_browse_jobs WHERE id=? LIMIT 1"
  );
  $st->execute([$jobId]);
  $job = $st->fetch(PDO::FETCH_ASSOC);
  if (!$job || (string)$job['channel'] !== 'console' || (int)$job['recipient_uid'] !== $uid
      || !hash_equals((string)$job['session_id'], $sessionId) || (string)$job['status'] !== 'running') return null;
  return $job;
}

/** A request of this job and this account. */
function coreui_browse_write_row(PDO $pdo, int $jobId, int $uid, int $writeId): ?array {
  $st = $pdo->prepare(
    "SELECT id, job_id, user_id, kind, origin, site_id, wait_seq, action, label, status,
            (expires_at > NOW()) AS open_now
       FROM stu_ember_browse_writes WHERE id=? AND job_id=? AND user_id=? LIMIT 1"
  );
  $st->execute([$writeId, $jobId, $uid]);
  $row = $st->fetch(PDO::FETCH_ASSOC);
  return $row ?: null;
}

/** Which answers a request takes (pure). */
function coreui_browse_write_decision_fits(string $kind, string $decision): bool {
  if ($kind === 'site') return in_array($decision, ['allow', 'deny'], true);
  if ($kind === 'commit') return in_array($decision, ['confirm', 'deny', 'stop'], true);
  return false;
}

/** Wakes the worker in its pause. The code of a confirmation is sealed for the key of this pause. */
function coreui_browse_write_wake(PDO $pdo, array $job, int $uid, string $kind, array $payload, bool $sealed): void {
  $plain = (string)json_encode($payload, JSON_UNESCAPED_SLASHES);
  $stored = $sealed ? coreui_browse_handoff_seal($plain, (string)$job['wait_key'], (int)$job['id'], (int)$job['wait_seq']) : $plain;
  $pdo->prepare('INSERT INTO stu_ember_browse_inputs (job_id, user_id, wait_seq, kind, payload) VALUES (?,?,?,?,?)')
    ->execute([(int)$job['id'], $uid, (int)$job['wait_seq'], $kind, $stored]);
}

/** Ends every permission and open request of the job (the person's "stop"). */
function coreui_browse_write_stop_all(PDO $pdo, int $jobId, int $uid, string $reason = 'person'): int {
  $st = $pdo->prepare(
    "UPDATE stu_ember_browse_writes SET status='revoked', reason=?, decided_at=NOW()
      WHERE job_id=? AND user_id=? AND ((kind='site' AND status IN ('asked','granted')) OR (kind='commit' AND status IN ('asked','confirmed')))"
  );
  $st->execute([$reason, $jobId, $uid]);
  return $st->rowCount();
}

/**
 * The person's answer to a request of a paused job. Throws RuntimeException with a known code
 * (browse_write_not_waiting, browse_write_not_found, browse_write_expired, browse_write_site_gone,
 * browse_write_not_allowed, browse_write_invalid_decision) or returns what was stored.
 */
function coreui_browse_write_decide(PDO $pdo, array $job, int $uid, int $writeId, string $decision): array {
  $jobId = (int)$job['id'];
  if ((string)($job['write_scope'] ?? '') !== 'write') throw new RuntimeException('browse_write_not_allowed');
  $row = coreui_browse_write_row($pdo, $jobId, $uid, $writeId);
  if ($row === null) throw new RuntimeException('browse_write_not_found');
  $kind = (string)$row['kind'];
  if (!coreui_browse_write_decision_fits($kind, $decision)) throw new RuntimeException('browse_write_invalid_decision');
  $waitKind = $kind === 'site' ? 'write_site' : 'write_commit';
  $info = json_decode((string)($job['wait_info'] ?? ''), true);
  if ((string)$job['wait_kind'] !== $waitKind || empty($job['wait_open']) || (string)$job['wait_key'] === ''
      || (int)$row['wait_seq'] !== (int)$job['wait_seq'] || (int)($info['id'] ?? 0) !== $writeId) {
    throw new RuntimeException('browse_write_not_waiting');
  }
  if ((string)$row['status'] !== 'asked') throw new RuntimeException('browse_write_not_waiting');
  if (empty($row['open_now'])) throw new RuntimeException('browse_write_expired');
  $origin = (string)$row['origin'];

  $pdo->beginTransaction();
  try {
    if ($kind === 'site') {
      $granted = $decision === 'allow';
      $st = $pdo->prepare(
        $granted
          ? "UPDATE stu_ember_browse_writes SET status='granted', decided_at=NOW(),
                    expires_at=DATE_ADD(NOW(), INTERVAL " . COREUI_BROWSE_WRITE_SITE_SECONDS . " SECOND)
              WHERE id=? AND job_id=? AND user_id=? AND status='asked'"
          : "UPDATE stu_ember_browse_writes SET status='denied', reason='person', decided_at=NOW()
              WHERE id=? AND job_id=? AND user_id=? AND status='asked'"
      );
      $st->execute([$writeId, $jobId, $uid]);
      if ($st->rowCount() !== 1) throw new RuntimeException('browse_write_not_waiting');
      coreui_browse_write_wake($pdo, $job, $uid, $granted ? 'write_allow' : 'write_deny', ['id' => $writeId], false);
      coreui_browse_write_log($pdo, $jobId, $uid, $writeId, $origin, $granted ? 'site_granted' : 'site_denied');
      $pdo->commit();
      return ['status' => $granted ? 'granted' : 'denied'];
    }

    // A commit needs its site permission still in force.
    $site = $pdo->prepare(
      "SELECT id FROM stu_ember_browse_writes
        WHERE id=? AND job_id=? AND user_id=? AND kind='site' AND status='granted' AND origin=? AND expires_at > NOW() LIMIT 1"
    );
    $site->execute([(int)$row['site_id'], $jobId, $uid, $origin]);
    $siteOk = (int)$site->fetchColumn() > 0;
    if ($decision === 'confirm' && !$siteOk) throw new RuntimeException('browse_write_site_gone');

    if ($decision === 'confirm') {
      $code = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
      $st = $pdo->prepare(
        "UPDATE stu_ember_browse_writes SET status='confirmed', confirm_hash=?, decided_at=NOW(),
                expires_at=DATE_ADD(NOW(), INTERVAL " . COREUI_BROWSE_WRITE_CONFIRM_SECONDS . " SECOND)
          WHERE id=? AND job_id=? AND user_id=? AND kind='commit' AND status='asked'"
      );
      $st->execute([hash('sha256', $code), $writeId, $jobId, $uid]);
      if ($st->rowCount() !== 1) throw new RuntimeException('browse_write_not_waiting');
      coreui_browse_write_wake($pdo, $job, $uid, 'write_confirm', ['id' => $writeId, 'code' => $code], true);
      coreui_browse_write_log($pdo, $jobId, $uid, $writeId, $origin, 'commit_confirmed', (string)$row['action'] . ': ' . (string)$row['label']);
      $pdo->commit();
      return ['status' => 'confirmed'];
    }

    $st = $pdo->prepare(
      "UPDATE stu_ember_browse_writes SET status='denied', reason='person', decided_at=NOW()
        WHERE id=? AND job_id=? AND user_id=? AND kind='commit' AND status='asked'"
    );
    $st->execute([$writeId, $jobId, $uid]);
    if ($st->rowCount() !== 1) throw new RuntimeException('browse_write_not_waiting');
    if ($decision === 'stop') {
      coreui_browse_write_stop_all($pdo, $jobId, $uid);
      coreui_browse_write_wake($pdo, $job, $uid, 'write_stop', ['id' => $writeId], false);
      coreui_browse_write_log($pdo, $jobId, $uid, $writeId, $origin, 'write_stopped');
      $pdo->commit();
      return ['status' => 'stopped'];
    }
    coreui_browse_write_wake($pdo, $job, $uid, 'write_deny', ['id' => $writeId], false);
    coreui_browse_write_log($pdo, $jobId, $uid, $writeId, $origin, 'commit_denied', (string)$row['action'] . ': ' . (string)$row['label']);
    $pdo->commit();
    return ['status' => 'denied'];
  } catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    throw $e;
  }
}

/**
 * The person ends writing for the job at any time, paused or not. If Mara is waiting on a write
 * card right now, she is woken so the card closes at once.
 */
function coreui_browse_write_stop(PDO $pdo, array $job, int $uid): array {
  $jobId = (int)$job['id'];
  $pdo->beginTransaction();
  try {
    $count = coreui_browse_write_stop_all($pdo, $jobId, $uid);
    if ($count > 0) coreui_browse_write_log($pdo, $jobId, $uid, null, '', 'write_stopped');
    if (in_array((string)($job['wait_kind'] ?? ''), COREUI_BROWSE_WRITE_WAIT_KINDS, true) && !empty($job['wait_open'])) {
      coreui_browse_write_wake($pdo, $job, $uid, 'write_stop', ['id' => 0], false);
    }
    $pdo->commit();
    return ['status' => 'stopped', 'ended' => $count];
  } catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    throw $e;
  }
}

/** The log of a job for its person, oldest first (already without values). */
function coreui_browse_write_entries(PDO $pdo, int $uid, int $jobId, int $limit = 200): array {
  $st = $pdo->prepare(
    'SELECT write_id, origin, event, detail, created_at FROM stu_ember_browse_write_log
      WHERE job_id=? AND user_id=? ORDER BY id ASC LIMIT ' . max(1, min(500, $limit))
  );
  $st->execute([$jobId, $uid]);
  $out = [];
  foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
    $out[] = ['write_id' => $row['write_id'] !== null ? (int)$row['write_id'] : null, 'origin' => (string)$row['origin'],
      'event' => (string)$row['event'], 'detail' => (string)$row['detail'], 'at' => (string)$row['created_at']];
  }
  return $out;
}
