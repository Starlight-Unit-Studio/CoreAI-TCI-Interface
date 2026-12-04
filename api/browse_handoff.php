<?php
declare(strict_types=1);

/*
 * CoreAI 0.8.56: the person takes over Mara's browser (login card and verification).
 *
 * When Mara meets a login, a CAPTCHA or a code, the browser worker stops, publishes a fresh
 * X25519 public key for this one pause (stu_ember_browse_jobs.wait_key) and frees the Core.
 * What the person types for the page (login values, text during a takeover) is sealed here for
 * that key: a one-off X25519 pair of PHP, HKDF-SHA256 bound to job and pause, AES-256-GCM. The
 * worker holds the private half only in memory, so the stored ciphertext (also in a binary log)
 * cannot be opened after the pause. Clicks, scrolling and single keys carry no secret and are
 * stored plainly. Every input row is deleted by the worker once used and at the end of the job.
 *
 * Nothing here logs a value. The tools/coreai_browse_handoff.py module is the other half.
 */

const COREUI_BROWSE_WAIT_KINDS = ['login', 'verify', 'takeover'];
const COREUI_BROWSE_EVENT_KINDS = ['login', 'text', 'key', 'click', 'scroll', 'takeover', 'done', 'skip'];
const COREUI_BROWSE_SEALED_KINDS = ['login', 'text'];
const COREUI_BROWSE_KEYS = ['Enter', 'Tab', 'Backspace', 'Delete', 'Escape', 'ArrowUp', 'ArrowDown',
  'ArrowLeft', 'ArrowRight', 'Home', 'End', 'PageUp', 'PageDown', 'Space'];
const COREUI_BROWSE_MAX_TEXT = 200;
const COREUI_BROWSE_MAX_FIELD = 512;
const COREUI_BROWSE_MAX_FIELDS = 6;
const COREUI_BROWSE_MAX_SCROLL = 2400;
const COREUI_BROWSE_MAX_BACKLOG = 120;
const COREUI_PWM_MAX_CONNECTIONS_PUBLIC = 5;

function coreui_browse_handoff_crypto_ready(): bool {
  return function_exists('sodium_crypto_scalarmult') && function_exists('sodium_crypto_scalarmult_base')
    && function_exists('openssl_encrypt') && in_array('aes-256-gcm', openssl_get_cipher_methods(), true);
}

function coreui_browse_handoff_b64url_decode(string $text): ?string {
  if (preg_match('~^[A-Za-z0-9_-]{1,200}$~D', $text) !== 1) return null;
  $raw = base64_decode(strtr($text, '-_', '+/') . str_repeat('=', (4 - strlen($text) % 4) % 4), true);
  return is_string($raw) ? $raw : null;
}

function coreui_browse_handoff_info(int $jobId, int $seq): string {
  return 'coreai-browse-handoff-v1|' . $jobId . '|' . $seq;
}

/** Seals a value for the worker's key of this pause ("h1:" + base64 of epk, nonce, tag, cipher). */
function coreui_browse_handoff_seal(string $plain, string $workerKey, int $jobId, int $seq): string {
  if (!coreui_browse_handoff_crypto_ready()) throw new RuntimeException('browse_handoff_unavailable');
  $wpk = coreui_browse_handoff_b64url_decode($workerKey);
  if ($wpk === null || strlen($wpk) !== 32) throw new RuntimeException('browse_handoff_key');
  $esk = random_bytes(32);
  $epk = sodium_crypto_scalarmult_base($esk);
  // Throws for a low-order key (an all-zero shared secret); a real worker key never is one.
  $shared = sodium_crypto_scalarmult($esk, $wpk);
  $info = coreui_browse_handoff_info($jobId, $seq);
  $key = hash_hkdf('sha256', $shared, 32, $info, $epk . $wpk);
  $nonce = random_bytes(12);
  $tag = '';
  $cipher = openssl_encrypt($plain, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $nonce, $tag, $info, 16);
  if (function_exists('sodium_memzero')) { sodium_memzero($esk); sodium_memzero($shared); sodium_memzero($key); }
  if (!is_string($cipher)) throw new RuntimeException('browse_handoff_seal');
  return 'h1:' . base64_encode($epk . $nonce . $tag . $cipher);
}

/** Which inputs a pause accepts (pure). The login card hands over or skips; a takeover steers. */
function coreui_browse_handoff_accepts(string $waitKind, string $eventKind): bool {
  if ($waitKind === 'login') return in_array($eventKind, ['login', 'takeover', 'skip'], true);
  if ($waitKind === 'verify' || $waitKind === 'takeover') {
    return in_array($eventKind, ['click', 'scroll', 'key', 'text', 'done', 'skip'], true);
  }
  return false;
}

function coreui_browse_handoff_share($value): ?float {
  if (!is_int($value) && !is_float($value) && !(is_string($value) && is_numeric($value))) return null;
  $number = (float)$value;
  return ($number >= 0.0 && $number <= 1.0) ? $number : null;
}

/**
 * One validated input of the person (pure): ['kind'=>..., 'payload'=>JSON]. For the sealed kinds
 * the payload is the plain JSON that the endpoint seals right away; it is never stored like that.
 */
function coreui_browse_handoff_event(array $body): ?array {
  $kind = (string)($body['kind'] ?? '');
  if (!in_array($kind, COREUI_BROWSE_EVENT_KINDS, true)) return null;
  // 0.8.57: "Angemeldet bleiben" travels with the login and with the end of a takeover.
  $remember = ($body['remember'] ?? false) === true;
  if ($kind === 'done') return ['kind'=>'done', 'payload'=>$remember ? '{"remember":true}' : '{}', 'remember'=>$remember];
  if (in_array($kind, ['takeover', 'skip'], true)) return ['kind'=>$kind, 'payload'=>'{}', 'remember'=>false];
  if ($kind === 'click') {
    $x = coreui_browse_handoff_share($body['x'] ?? null);
    $y = coreui_browse_handoff_share($body['y'] ?? null);
    if ($x === null || $y === null) return null;
    return ['kind'=>'click', 'payload'=>json_encode(['x'=>round($x, 5), 'y'=>round($y, 5)]), 'remember'=>false];
  }
  if ($kind === 'scroll') {
    $dy = $body['dy'] ?? null;
    if (!is_int($dy) && !(is_float($dy) && floor($dy) === $dy)) return null;
    $dy = (int)$dy;
    if ($dy === 0 || abs($dy) > COREUI_BROWSE_MAX_SCROLL) return null;
    return ['kind'=>'scroll', 'payload'=>json_encode(['dy'=>$dy]), 'remember'=>false];
  }
  if ($kind === 'key') {
    $key = (string)($body['key'] ?? '');
    if (!in_array($key, COREUI_BROWSE_KEYS, true)) return null;
    return ['kind'=>'key', 'payload'=>json_encode(['key'=>$key]), 'remember'=>false];
  }
  if ($kind === 'text') {
    $text = $body['text'] ?? null;
    if (!is_string($text) || $text === '' || !mb_check_encoding($text, 'UTF-8')
        || mb_strlen($text, 'UTF-8') > COREUI_BROWSE_MAX_TEXT) return null;
    return ['kind'=>'text', 'payload'=>json_encode(['text'=>$text], JSON_UNESCAPED_UNICODE), 'remember'=>false];
  }
  $fields = $body['fields'] ?? null;
  if (!is_array($fields) || $fields === [] || count($fields) > COREUI_BROWSE_MAX_FIELDS) return null;
  $clean = [];
  $filled = false;
  foreach ($fields as $name => $value) {
    if (preg_match('~^[1-9]$~D', (string)$name) !== 1 || !is_string($value) || !mb_check_encoding($value, 'UTF-8')
        || mb_strlen($value, 'UTF-8') > COREUI_BROWSE_MAX_FIELD) return null;
    $clean[(string)$name] = $value;
    if ($value !== '') $filled = true;
  }
  if (!$filled) return null;
  $data = $remember ? ['fields'=>(object)$clean, 'remember'=>true] : ['fields'=>(object)$clean];
  return ['kind'=>'login', 'payload'=>json_encode($data, JSON_UNESCAPED_UNICODE), 'remember'=>$remember, 'fields'=>$clean];
}

/**
 * 0.8.57: true when a field the card shows as a password holds the person's own CoreAI password
 * (a device password manager may fill it into the card, which lives at CoreAI's address). The
 * person has to confirm before it goes to another site.
 */
function coreui_browse_handoff_own_password(PDO $pdo, int $uid, array $job, array $fields): bool {
  $info = json_decode((string)($job['wait_info'] ?? ''), true);
  $passwordFields = [];
  foreach (is_array($info['fields'] ?? null) ? $info['fields'] : [] as $field) {
    if (is_array($field) && (string)($field['type'] ?? '') === 'password') $passwordFields[] = (string)($field['n'] ?? '');
  }
  if ($passwordFields === []) return false;
  $st = $pdo->prepare('SELECT password_hash FROM stu_users WHERE id=? LIMIT 1');
  $st->execute([$uid]);
  $hash = (string)($st->fetchColumn() ?: '');
  if ($hash === '') return false;
  foreach ($passwordFields as $n) {
    $value = (string)($fields[$n] ?? '');
    if ($value !== '' && password_verify($value, $hash)) return true;
  }
  return false;
}

/** Columns of the pause and the input table (migration 061). */
function coreui_browse_handoff_ready(PDO $pdo): bool {
  try {
    $pdo->query('SELECT wait_kind, wait_info, wait_key, wait_until, wait_seq FROM stu_ember_browse_jobs LIMIT 0');
    $pdo->query('SELECT id, job_id, user_id, wait_seq, kind, payload FROM stu_ember_browse_inputs LIMIT 0');
    return true;
  } catch (Throwable $e) {
    return false;
  }
}

/**
 * The account may steer its browser only while Playwright is allowed for it (operator switch,
 * account policy, guest switch, lockdown and the account's own setting), as for a new job.
 */
function coreui_browse_handoff_permitted(PDO $pdo, int $uid): bool {
  if ($uid <= 0 || !function_exists('ember_browse_enabled')) return false;
  if (function_exists('coreui_ai_runtime_apply')) coreui_ai_runtime_apply($pdo, $uid);
  if (function_exists('coreui_personalization_load')) {
    $GLOBALS['COREUI_PERSONALIZATION_CONTEXT'] = coreui_personalization_load($pdo, $uid);
  }
  return ember_browse_enabled();
}

/** The job, if it is this account's console job in this chat and Mara waits for the person. */
function coreui_browse_handoff_job(PDO $pdo, int $uid, int $jobId, string $sessionId): ?array {
  if ($jobId <= 0 || $sessionId === '') return null;
  $st = $pdo->prepare(
    "SELECT id, status, channel, recipient_uid, session_id, wait_kind, wait_info, wait_key, wait_seq,
            (wait_until IS NOT NULL AND wait_until >= NOW()) AS wait_open
       FROM stu_ember_browse_jobs WHERE id=? LIMIT 1"
  );
  $st->execute([$jobId]);
  $job = $st->fetch(PDO::FETCH_ASSOC);
  if (!$job || (string)$job['channel'] !== 'console' || (int)$job['recipient_uid'] !== $uid
      || !hash_equals((string)$job['session_id'], $sessionId) || (string)$job['status'] !== 'running') return null;
  return $job;
}

/** Stores one input for the worker; sealed kinds are sealed for the key of this pause first. */
function coreui_browse_handoff_store(PDO $pdo, array $job, int $uid, array $event): void {
  $count = $pdo->prepare('SELECT COUNT(*) FROM stu_ember_browse_inputs WHERE job_id=?');
  $count->execute([(int)$job['id']]);
  if ((int)$count->fetchColumn() >= COREUI_BROWSE_MAX_BACKLOG) throw new RuntimeException('browse_input_backlog');
  $payload = (string)$event['payload'];
  if (in_array($event['kind'], COREUI_BROWSE_SEALED_KINDS, true)) {
    $payload = coreui_browse_handoff_seal($payload, (string)$job['wait_key'], (int)$job['id'], (int)$job['wait_seq']);
  }
  $pdo->prepare('INSERT INTO stu_ember_browse_inputs (job_id, user_id, wait_seq, kind, payload) VALUES (?,?,?,?,?)')
    ->execute([(int)$job['id'], $uid, (int)$job['wait_seq'], (string)$event['kind'], $payload]);
}

/**
 * What the live view shows of a pause (pure): kind, site, fields, reason, seconds left, and since
 * 0.8.57 whether the person may keep the sign-in and how many password managers they connected.
 * No key.
 */
function coreui_browse_handoff_public(?string $kind, ?string $info, int $seq, int $secondsLeft,
                                      bool $canRemember = false, int $managers = 0): ?array {
  if ($kind === null || !in_array($kind, COREUI_BROWSE_WAIT_KINDS, true)) return null;
  $data = json_decode((string)$info, true);
  if (!is_array($data)) $data = [];
  $fields = [];
  foreach (array_slice(is_array($data['fields'] ?? null) ? $data['fields'] : [], 0, COREUI_BROWSE_MAX_FIELDS) as $field) {
    if (!is_array($field)) continue;
    $name = (string)($field['n'] ?? '');
    $type = (string)($field['type'] ?? 'text');
    if (preg_match('~^[1-9]$~D', $name) !== 1) continue;
    $fields[] = [
      'n' => $name,
      'type' => in_array($type, ['username', 'email', 'password', 'text', 'tel'], true) ? $type : 'text',
      'label' => mb_substr(trim((string)($field['label'] ?? '')), 0, 80, 'UTF-8'),
    ];
  }
  $reason = (string)($data['reason'] ?? '');
  return [
    'seq' => $seq,
    'kind' => $kind,
    'host' => mb_substr((string)($data['host'] ?? ''), 0, 120, 'UTF-8'),
    'title' => mb_substr((string)($data['title'] ?? ''), 0, 120, 'UTF-8'),
    'reason' => in_array($reason, ['login', 'captcha', 'code', 'passkey', 'check', 'person'], true) ? $reason : 'check',
    'note' => mb_substr((string)($data['note'] ?? ''), 0, 200, 'UTF-8'),
    'fields' => $fields,
    'seconds_left' => max(0, $secondsLeft),
    'remember' => $canRemember,
    'managers' => max(0, min(COREUI_PWM_MAX_CONNECTIONS_PUBLIC, $managers)),
  ];
}
