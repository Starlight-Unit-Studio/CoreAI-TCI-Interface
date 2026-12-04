<?php
declare(strict_types=1);

/*
 * CoreAI 0.8.57: saved sign-ins of Mara's browser, as the settings and the sign-in card see them.
 *
 * The browser worker (tools/coreai_browse_sessions.py) seals and opens the state of a sign-in;
 * PHP never opens it. Here: which sign-ins a person has (metadata only), choosing the account Mara
 * uses on a site, revoking one or all, and whether the person may keep sign-ins at all (never a
 * guest, only while Playwright is allowed for the account). Every statement names the person, so
 * nobody reaches the sign-ins of someone else.
 */

const COREUI_BROWSE_MULTI_SUFFIXES = [
  'co.uk','org.uk','me.uk','ltd.uk','plc.uk','net.uk','ac.uk','gov.uk','sch.uk','nhs.uk','police.uk',
  'com.au','net.au','org.au','edu.au','gov.au','asn.au','id.au','co.nz','net.nz','org.nz','govt.nz','ac.nz',
  'co.jp','ne.jp','or.jp','ac.jp','go.jp','gr.jp','co.kr','or.kr','ne.kr','re.kr',
  'com.br','net.br','org.br','gov.br','com.cn','net.cn','org.cn','gov.cn','edu.cn','com.mx','org.mx','gob.mx',
  'co.in','net.in','org.in','firm.in','gen.in','ind.in','ac.in','gov.in','co.za','org.za','gov.za','ac.za',
  'com.tr','org.tr','net.tr','gov.tr','com.ar','com.co','com.pe','com.ve','com.ec','com.uy','com.py','com.bo',
  'com.sg','edu.sg','gov.sg','com.my','com.ph','com.vn','com.tw','com.hk','org.hk','co.th','in.th','co.id','or.id','ac.id',
  'co.il','org.il','ac.il','gov.il','com.eg','com.sa','com.pk','com.ng','co.ke','com.ua','org.ua',
  'co.at','or.at','gv.at','ac.at','com.pl','net.pl','org.pl','com.es','org.es','com.gr','com.cy','com.mt','co.hu','com.ro','com.pt',
  'github.io','gitlab.io','herokuapp.com','vercel.app','netlify.app','pages.dev','workers.dev','web.app',
  'firebaseapp.com','appspot.com','azurewebsites.net','blogspot.com','cloudfront.net','onrender.com','fly.dev',
];

/** The site of a host (registrable domain), as tools/coreai_browse_sessions.py site_of(). */
function coreui_browse_site_of(string $host): string {
  $host = rtrim(strtolower(trim($host)), '.');
  if (str_starts_with($host, '[') && str_ends_with($host, ']')) $host = substr($host, 1, -1);
  if ($host === '' || strlen($host) > 253) return '';
  if (filter_var($host, FILTER_VALIDATE_IP) !== false) return inet_ntop(inet_pton($host)) ?: $host;
  $labels = explode('.', $host);
  foreach ($labels as $label) {
    if (preg_match('~^[a-z0-9-]{1,63}$~D', $label) !== 1 || str_starts_with($label, '-') || str_ends_with($label, '-')) return '';
  }
  $n = count($labels);
  if ($n === 1) return $host;
  $last2 = $labels[$n - 2] . '.' . $labels[$n - 1];
  if ($n >= 3 && in_array($last2, COREUI_BROWSE_MULTI_SUFFIXES, true)) return $labels[$n - 3] . '.' . $last2;
  if (in_array($last2, COREUI_BROWSE_MULTI_SUFFIXES, true)) return '';
  return $last2;
}

function coreui_browse_site_of_url(string $url): string {
  $parts = parse_url($url);
  if (!is_array($parts) || !in_array(strtolower((string)($parts['scheme'] ?? '')), ['http', 'https'], true)) return '';
  return coreui_browse_site_of((string)($parts['host'] ?? ''));
}

function coreui_browse_sessions_ready(PDO $pdo): bool {
  try {
    $pdo->query('SELECT id, user_id, site, account_key, account_label, active, domains, state_bytes, cookie_count, '
      . 'expires_at, created_at, updated_at, last_used_at FROM stu_ember_browse_sessions LIMIT 0');
    $pdo->query('SELECT id, user_id, provider, label, endpoint, secret, last_status, created_at, last_used_at '
      . 'FROM stu_ember_browse_pwm LIMIT 0');
    return true;
  } catch (Throwable $e) {
    return false;
  }
}

/** Guests never keep sign-ins or connections; an unknown account counts as a guest. */
function coreui_browse_account_is_guest(PDO $pdo, int $uid): bool {
  if ($uid <= 0) return true;
  $st = $pdo->prepare('SELECT is_guest FROM stu_users WHERE id=? LIMIT 1');
  $st->execute([$uid]);
  $value = $st->fetchColumn();
  return $value === false || (int)$value !== 0;
}

/** What the settings list shows of the person's sign-ins. Never the state. */
function coreui_browse_sessions_list(PDO $pdo, int $uid): array {
  $st = $pdo->prepare(
    'SELECT id, site, account_label, active, domains, cookie_count, state_bytes, expires_at, created_at, updated_at, last_used_at '
    . 'FROM stu_ember_browse_sessions WHERE user_id=? ORDER BY site ASC, active DESC, updated_at DESC, id DESC'
  );
  $st->execute([$uid]);
  $out = [];
  foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
    $site = (string)$row['site'];
    $also = array_values(array_filter(explode(',', (string)$row['domains']), static fn($d) => $d !== '' && $d !== $site));
    $out[] = [
      'id' => (int)$row['id'],
      'site' => $site,
      'account' => (string)$row['account_label'],
      'active' => (int)$row['active'] === 1,
      'also' => array_slice($also, 0, 5),
      'cookies' => (int)$row['cookie_count'],
      'bytes' => (int)$row['state_bytes'],
      'expires_at' => $row['expires_at'] !== null ? (string)$row['expires_at'] : null,
      'saved_at' => (string)$row['updated_at'],
      'created_at' => (string)$row['created_at'],
      'used_at' => $row['last_used_at'] !== null ? (string)$row['last_used_at'] : null,
    ];
  }
  return $out;
}

function coreui_browse_sessions_revoke(PDO $pdo, int $uid, int $id): bool {
  $st = $pdo->prepare('DELETE FROM stu_ember_browse_sessions WHERE id=? AND user_id=?');
  $st->execute([$id, $uid]);
  return $st->rowCount() > 0;
}

function coreui_browse_sessions_revoke_all(PDO $pdo, int $uid): int {
  $st = $pdo->prepare('DELETE FROM stu_ember_browse_sessions WHERE user_id=?');
  $st->execute([$uid]);
  return $st->rowCount();
}

/** Makes this sign-in the one Mara uses on its site (the others of the site stay saved). */
function coreui_browse_sessions_activate(PDO $pdo, int $uid, int $id): bool {
  $st = $pdo->prepare('SELECT site FROM stu_ember_browse_sessions WHERE id=? AND user_id=? LIMIT 1');
  $st->execute([$id, $uid]);
  $site = $st->fetchColumn();
  if ($site === false) return false;
  $pdo->prepare('UPDATE stu_ember_browse_sessions SET active=CASE WHEN id=? THEN 1 ELSE 0 END WHERE user_id=? AND site=?')
    ->execute([$id, $uid, (string)$site]);
  return true;
}
