<?php
declare(strict_types=1);

/*
 * CoreAI 0.8.57: password managers of the person for Mara's sign-in card.
 *
 * CoreAI keeps no passwords of its own. A person may connect their own password manager; on the
 * sign-in card they see the entries that belong to the site Mara is on (title and the start of the
 * user name, never a password) and approve one. Only then does the server read that entry and
 * hand it on sealed for the browser's key of this pause, exactly like values typed into the card:
 * it never reaches the person's page, the Core, the chat, memory or a log.
 *
 * Modular: a manager is a class implementing CoreuiPasswordManager, registered in
 * coreui_pwm_providers(). Included: Bitwarden (the Vault Management API of "bw serve", also for
 * Vaultwarden through the Bitwarden CLI) and 1Password Connect.
 *
 * Requests leave only to the address the person gave: http(s) without user, query or fragment,
 * HTTPS for public hosts, no redirects, no proxy, the resolved address pinned, 8 seconds, 2 MiB.
 * A private address (loopback, LAN, link-local) only when the operator lists it in
 * STU_EMBER_PWM_PRIVATE_HOSTS ("host:port" for every account, "host:port=5|7" for these accounts
 * only), since a manager without its own login (bw serve) must not open to other accounts.
 */

require_once __DIR__ . '/secret_box.php';
require_once __DIR__ . '/browse_sessions.php';

const COREUI_PWM_MAX_CONNECTIONS = 5;
const COREUI_PWM_MAX_ENTRIES = 12;
const COREUI_PWM_MAX_BODY = 2097152;
const COREUI_PWM_TIMEOUT = 8;

interface CoreuiPasswordManager {
  public function id(): string;
  public function name(): string;
  public function tokenRequired(): bool;
  public function endpointHint(): string;
  /** 'ok', 'locked' or 'signed_out'; throws a RuntimeException when unreachable or refused. */
  public function check(CoreuiPwmClient $client): string;
  /** Logins of this site: [['ref'=>..., 'title'=>..., 'account'=>...]], without any secret. */
  public function find(CoreuiPwmClient $client, string $site): array;
  /** One login: ['username'=>..., 'password'=>..., 'sites'=>[...]]. */
  public function entry(CoreuiPwmClient $client, string $ref): array;
  /** The current one-time code of a login, or ''. */
  public function code(CoreuiPwmClient $client, string $ref): string;
}

/** The start of a user name, as tools/coreai_browse_sessions.py account_label(). */
function coreui_browse_account_label(string $name): string {
  $name = trim($name);
  if ($name === '') return '';
  $at = strpos($name, '@');
  if ($at !== false && $at > 0 && $at < strlen($name) - 1) {
    $local = substr($name, 0, $at);
    $keep = mb_strlen($local, 'UTF-8') > 3 ? 2 : 1;
    return mb_substr($local, 0, $keep, 'UTF-8') . '•••@' . mb_substr(substr($name, $at + 1), 0, 80, 'UTF-8');
  }
  if (mb_strlen($name, 'UTF-8') <= 3) return mb_substr($name, 0, 1, 'UTF-8') . '•••';
  return mb_substr($name, 0, 2, 'UTF-8') . '•••' . mb_substr($name, -1, 1, 'UTF-8');
}

/** The sites of a list of addresses as a manager stores them (with or without scheme). */
function coreui_pwm_sites(array $uris): array {
  $sites = [];
  foreach ($uris as $uri) {
    $uri = trim((string)$uri);
    if ($uri === '') continue;
    if (!preg_match('~^[a-z][a-z0-9+.-]*://~i', $uri)) $uri = 'https://' . $uri;
    $site = coreui_browse_site_of_url($uri);
    if ($site !== '') $sites[$site] = true;
  }
  return array_keys($sites);
}

function coreui_pwm_text($value, int $max): string {
  return is_string($value) && mb_check_encoding($value, 'UTF-8') ? mb_substr(trim($value), 0, $max, 'UTF-8') : '';
}

final class CoreuiBitwardenManager implements CoreuiPasswordManager {
  public function id(): string { return 'bitwarden'; }
  public function name(): string { return 'Bitwarden'; }
  public function tokenRequired(): bool { return false; }
  public function endpointHint(): string { return 'http://127.0.0.1:8087'; }

  private function data(array $answer) {
    if (($answer['success'] ?? null) !== true) throw new RuntimeException('pwm_bad_answer');
    return $answer['data'] ?? null;
  }

  private function ref(string $ref): string {
    if (preg_match('~^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$~D', $ref) !== 1) {
      throw new RuntimeException('pwm_entry_not_found');
    }
    return $ref;
  }

  public function check(CoreuiPwmClient $client): string {
    $data = $this->data($client->get('/status'));
    $status = (string)($data['template']['status'] ?? '');
    return $status === 'unlocked' ? 'ok' : ($status === 'locked' ? 'locked' : 'signed_out');
  }

  public function find(CoreuiPwmClient $client, string $site): array {
    if ($this->check($client) !== 'ok') throw new RuntimeException('pwm_locked');
    $data = $this->data($client->get('/list/object/items', ['search' => $site]));
    $out = [];
    foreach (is_array($data['data'] ?? null) ? $data['data'] : [] as $item) {
      if (!is_array($item) || (int)($item['type'] ?? 0) !== 1 || !is_array($item['login'] ?? null)) continue;
      $uris = array_map(static fn($u) => is_array($u) ? (string)($u['uri'] ?? '') : '', (array)($item['login']['uris'] ?? []));
      if (!in_array($site, coreui_pwm_sites($uris), true)) continue;
      $ref = (string)($item['id'] ?? '');
      try { $this->ref($ref); } catch (RuntimeException $e) { continue; }
      $out[] = ['ref' => $ref, 'title' => coreui_pwm_text($item['name'] ?? '', 80) ?: $site,
                'account' => coreui_browse_account_label(coreui_pwm_text($item['login']['username'] ?? '', 254))];
      if (count($out) >= COREUI_PWM_MAX_ENTRIES) break;
    }
    return $out;
  }

  public function entry(CoreuiPwmClient $client, string $ref): array {
    $item = $this->data($client->get('/object/item/' . $this->ref($ref)));
    if (!is_array($item) || (int)($item['type'] ?? 0) !== 1 || !is_array($item['login'] ?? null)) {
      throw new RuntimeException('pwm_entry_not_found');
    }
    $uris = array_map(static fn($u) => is_array($u) ? (string)($u['uri'] ?? '') : '', (array)($item['login']['uris'] ?? []));
    return [
      'username' => is_string($item['login']['username'] ?? null) ? $item['login']['username'] : '',
      'password' => is_string($item['login']['password'] ?? null) ? $item['login']['password'] : '',
      'sites' => coreui_pwm_sites($uris),
    ];
  }

  public function code(CoreuiPwmClient $client, string $ref): string {
    // An entry without a one-time code key has no code (bw serve answers that with an error).
    $item = $this->data($client->get('/object/item/' . $this->ref($ref)));
    if (!is_array($item) || !is_array($item['login'] ?? null) || !is_string($item['login']['totp'] ?? null)
        || $item['login']['totp'] === '') {
      return '';
    }
    $item = null;
    $data = $this->data($client->get('/object/totp/' . $this->ref($ref)));
    $code = is_array($data) ? (string)($data['data'] ?? '') : '';
    return preg_match('~^[0-9]{4,10}$~D', $code) === 1 ? $code : '';
  }
}

final class CoreuiOnePasswordConnectManager implements CoreuiPasswordManager {
  public function id(): string { return 'onepassword'; }
  public function name(): string { return '1Password Connect'; }
  public function tokenRequired(): bool { return true; }
  public function endpointHint(): string { return 'https://connect.example.org'; }

  private function ref(string $ref): array {
    if (preg_match('~^([a-z0-9]{26}):([a-z0-9]{26})$~D', $ref, $m) !== 1) throw new RuntimeException('pwm_entry_not_found');
    return [$m[1], $m[2]];
  }

  private function vaults(CoreuiPwmClient $client): array {
    $vaults = $client->get('/v1/vaults');
    if (!array_is_list($vaults)) throw new RuntimeException('pwm_bad_answer');
    $ids = [];
    foreach ($vaults as $vault) {
      $id = is_array($vault) ? (string)($vault['id'] ?? '') : '';
      if (preg_match('~^[a-z0-9]{26}$~D', $id) === 1) $ids[] = $id;
      if (count($ids) >= 20) break;
    }
    return $ids;
  }

  private function item(CoreuiPwmClient $client, string $ref): array {
    [$vault, $item] = $this->ref($ref);
    $data = $client->get('/v1/vaults/' . $vault . '/items/' . $item);
    if (!is_array($data) || (string)($data['category'] ?? '') !== 'LOGIN') throw new RuntimeException('pwm_entry_not_found');
    return $data;
  }

  public function check(CoreuiPwmClient $client): string {
    $this->vaults($client);
    return 'ok';
  }

  public function find(CoreuiPwmClient $client, string $site): array {
    $out = [];
    foreach ($this->vaults($client) as $vault) {
      $items = $client->get('/v1/vaults/' . $vault . '/items');
      if (!array_is_list($items)) continue;
      foreach ($items as $item) {
        if (!is_array($item) || (string)($item['category'] ?? '') !== 'LOGIN') continue;
        $urls = array_map(static fn($u) => is_array($u) ? (string)($u['href'] ?? '') : '', (array)($item['urls'] ?? []));
        if (!in_array($site, coreui_pwm_sites($urls), true)) continue;
        $id = (string)($item['id'] ?? '');
        if (preg_match('~^[a-z0-9]{26}$~D', $id) !== 1) continue;
        $out[] = ['ref' => $vault . ':' . $id, 'title' => coreui_pwm_text($item['title'] ?? '', 80) ?: $site, 'account' => ''];
        if (count($out) >= COREUI_PWM_MAX_ENTRIES) return $out;
      }
    }
    return $out;
  }

  public function entry(CoreuiPwmClient $client, string $ref): array {
    $data = $this->item($client, $ref);
    $username = '';
    $password = '';
    foreach ((array)($data['fields'] ?? []) as $field) {
      if (!is_array($field) || !is_string($field['value'] ?? null)) continue;
      if (($field['purpose'] ?? '') === 'USERNAME' && $username === '') $username = $field['value'];
      if (($field['purpose'] ?? '') === 'PASSWORD' && $password === '') $password = $field['value'];
    }
    $urls = array_map(static fn($u) => is_array($u) ? (string)($u['href'] ?? '') : '', (array)($data['urls'] ?? []));
    return ['username' => $username, 'password' => $password, 'sites' => coreui_pwm_sites($urls)];
  }

  public function code(CoreuiPwmClient $client, string $ref): string {
    foreach ((array)($this->item($client, $ref)['fields'] ?? []) as $field) {
      if (is_array($field) && ($field['type'] ?? '') === 'OTP') {
        $code = (string)($field['totp'] ?? '');
        if (preg_match('~^[0-9]{4,10}$~D', $code) === 1) return $code;
      }
    }
    return '';
  }
}

/** The managers a person can connect. A new one is a class above and one line here. */
function coreui_pwm_providers(): array {
  static $providers = null;
  if ($providers === null) {
    $providers = [];
    foreach ([new CoreuiBitwardenManager(), new CoreuiOnePasswordConnectManager()] as $provider) {
      $providers[$provider->id()] = $provider;
    }
  }
  return $providers;
}

function coreui_pwm_provider(string $id): ?CoreuiPasswordManager {
  return coreui_pwm_providers()[$id] ?? null;
}

function coreui_pwm_ip_private(string $ip): bool {
  $flags = defined('FILTER_FLAG_GLOBAL_RANGE') ? FILTER_FLAG_GLOBAL_RANGE : (FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE);
  return filter_var($ip, FILTER_VALIDATE_IP, $flags) === false;
}

function coreui_pwm_resolve(string $host): array {
  if (filter_var($host, FILTER_VALIDATE_IP) !== false) return [$host];
  $ips = @gethostbynamel($host) ?: [];
  if ($ips === [] && function_exists('dns_get_record')) {
    foreach (@dns_get_record($host, DNS_AAAA) ?: [] as $record) {
      if (!empty($record['ipv6'])) $ips[] = (string)$record['ipv6'];
    }
  }
  return array_values(array_unique($ips));
}

/** The operator's list of private addresses: [['host'=>, 'port'=>, 'uids'=>[...]|null]]. */
function coreui_pwm_private_hosts(): array {
  $raw = defined('STU_EMBER_PWM_PRIVATE_HOSTS') ? (string)STU_EMBER_PWM_PRIVATE_HOSTS : '';
  $out = [];
  foreach (preg_split('~[\s,;]+~', $raw, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $entry) {
    if (preg_match('~^(\[[0-9a-f:.]+\]|[a-z0-9.-]+):([0-9]{1,5})(?:=([0-9|]+))?$~iD', $entry, $m) !== 1) continue;
    $uids = isset($m[3]) && $m[3] !== '' ? array_values(array_filter(array_map('intval', explode('|', $m[3])), static fn($u) => $u > 0)) : null;
    $out[] = ['host' => strtolower(trim($m[1], '[]')), 'port' => (int)$m[2], 'uids' => $uids];
  }
  return $out;
}

/**
 * The checked address of a manager for this account: ['base','host','port','ip','private'], or a
 * RuntimeException pwm_endpoint_invalid, pwm_endpoint_insecure, pwm_endpoint_private or
 * pwm_endpoint_unresolved. $resolve replaces DNS in the selftest.
 */
function coreui_pwm_endpoint(string $url, int $uid, ?callable $resolve = null): array {
  $url = trim($url);
  if ($url === '' || strlen($url) > 255 || preg_match('~[\s\x00-\x1f\x7f]~', $url) === 1) throw new RuntimeException('pwm_endpoint_invalid');
  $parts = parse_url($url);
  if (!is_array($parts)) throw new RuntimeException('pwm_endpoint_invalid');
  $scheme = strtolower((string)($parts['scheme'] ?? ''));
  $host = strtolower(trim((string)($parts['host'] ?? ''), '[]'));
  if (!in_array($scheme, ['http', 'https'], true) || $host === ''
      || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) {
    throw new RuntimeException('pwm_endpoint_invalid');
  }
  $port = (int)($parts['port'] ?? ($scheme === 'https' ? 443 : 80));
  if ($port < 1 || $port > 65535) throw new RuntimeException('pwm_endpoint_invalid');
  $path = rtrim((string)($parts['path'] ?? ''), '/');
  if ($path !== '' && (preg_match('#^(/[A-Za-z0-9._~-]+)+$#D', $path) !== 1 || preg_match('#/\.{1,2}(/|$)#', $path) === 1)) {
    throw new RuntimeException('pwm_endpoint_invalid');
  }
  // An address written as IP is itself; only names are resolved ($resolve replaces DNS in the selftest).
  $ips = filter_var($host, FILTER_VALIDATE_IP) !== false ? [$host] : ($resolve ? (array)$resolve($host) : coreui_pwm_resolve($host));
  $ips = array_values(array_filter(array_map('strval', $ips), static fn($ip) => filter_var($ip, FILTER_VALIDATE_IP) !== false));
  if ($ips === []) throw new RuntimeException('pwm_endpoint_unresolved');
  $private = false;
  foreach ($ips as $ip) if (coreui_pwm_ip_private($ip)) $private = true;
  if ($private) {
    $allowed = false;
    foreach (coreui_pwm_private_hosts() as $entry) {
      if ($entry['host'] === $host && $entry['port'] === $port && ($entry['uids'] === null || in_array($uid, $entry['uids'], true))) {
        $allowed = true;
      }
    }
    if (!$allowed) throw new RuntimeException('pwm_endpoint_private');
  } elseif ($scheme !== 'https') {
    throw new RuntimeException('pwm_endpoint_insecure');
  }
  $hostPart = str_contains($host, ':') ? '[' . $host . ']' : $host;
  return ['base' => $scheme . '://' . $hostPart . ':' . $port . $path, 'host' => $host, 'port' => $port,
          'ip' => $ips[0], 'private' => $private];
}

/** Requests to one manager: only GET, only below its address, nothing follows a redirect. */
class CoreuiPwmClient {
  private array $endpoint;
  private string $token;

  public function __construct(array $endpoint, string $token) {
    $this->endpoint = $endpoint;
    $this->token = $token;
  }

  public function get(string $path, array $query = []): array {
    if (!function_exists('curl_init')) throw new RuntimeException('pwm_unreachable');
    if (preg_match('~^(/[A-Za-z0-9._-]+)+$~D', $path) !== 1 || preg_match('#/\.{1,2}(/|$)#', $path) === 1) {
      throw new RuntimeException('pwm_bad_answer');
    }
    $url = $this->endpoint['base'] . $path . ($query ? '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986) : '');
    $ch = curl_init($url);
    $body = '';
    $headers = ['Accept: application/json'];
    if ($this->token !== '') $headers[] = 'Authorization: Bearer ' . $this->token;
    $ip = (string)$this->endpoint['ip'];
    curl_setopt_array($ch, [
      CURLOPT_RESOLVE => [$this->endpoint['host'] . ':' . (int)$this->endpoint['port'] . ':' . (str_contains($ip, ':') ? '[' . $ip . ']' : $ip)],
      CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
      CURLOPT_FOLLOWLOCATION => false,
      CURLOPT_PROXY => '',
      CURLOPT_NOPROXY => '*',
      CURLOPT_CONNECTTIMEOUT => 4,
      CURLOPT_TIMEOUT => COREUI_PWM_TIMEOUT,
      CURLOPT_HTTPHEADER => $headers,
      CURLOPT_SSL_VERIFYPEER => true,
      CURLOPT_SSL_VERIFYHOST => 2,
      CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$body): int {
        if (strlen($body) + strlen($chunk) > COREUI_PWM_MAX_BODY) return -1;
        $body .= $chunk;
        return strlen($chunk);
      },
    ]);
    $ok = curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    if ($ok === false || $status === 0) throw new RuntimeException('pwm_unreachable');
    if ($status === 401 || $status === 403) throw new RuntimeException('pwm_auth');
    if ($status === 404) throw new RuntimeException('pwm_entry_not_found');
    if ($status !== 200) throw new RuntimeException('pwm_bad_answer');
    $data = json_decode($body, true);
    $body = '';
    if (!is_array($data)) throw new RuntimeException('pwm_bad_answer');
    return $data;
  }
}

/** The connections of a person, as the settings show them (never the token). */
function coreui_pwm_list(PDO $pdo, int $uid): array {
  $st = $pdo->prepare('SELECT id, provider, label, endpoint, secret, last_status, created_at, last_used_at '
    . 'FROM stu_ember_browse_pwm WHERE user_id=? ORDER BY id ASC');
  $st->execute([$uid]);
  $out = [];
  foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
    $provider = coreui_pwm_provider((string)$row['provider']);
    $out[] = [
      'id' => (int)$row['id'],
      'provider' => (string)$row['provider'],
      'provider_name' => $provider ? $provider->name() : (string)$row['provider'],
      'label' => (string)$row['label'],
      'endpoint' => (string)$row['endpoint'],
      'token' => (string)$row['secret'] !== '',
      'status' => (string)$row['last_status'],
      'created_at' => (string)$row['created_at'],
      'used_at' => $row['last_used_at'] !== null ? (string)$row['last_used_at'] : null,
    ];
  }
  return $out;
}

function coreui_pwm_purpose(int $uid): string {
  return 'browse-pwm|' . $uid;
}

/** Adds a connection after checking provider, address and token. Returns its id. */
function coreui_pwm_add(PDO $pdo, int $uid, string $providerId, string $label, string $endpoint, string $token,
                        ?callable $resolve = null): int {
  $provider = coreui_pwm_provider($providerId);
  if ($provider === null) throw new RuntimeException('pwm_provider_unknown');
  $label = coreui_pwm_text($label, 80);
  if (!mb_check_encoding($token, 'UTF-8') || strlen($token) > 4096 || preg_match('~[\x00-\x1f\x7f\s]~', $token) === 1) {
    throw new RuntimeException('pwm_token_invalid');
  }
  if ($provider->tokenRequired() && $token === '') throw new RuntimeException('pwm_token_required');
  coreui_pwm_endpoint($endpoint, $uid, $resolve);
  $count = $pdo->prepare('SELECT COUNT(*) FROM stu_ember_browse_pwm WHERE user_id=?');
  $count->execute([$uid]);
  if ((int)$count->fetchColumn() >= COREUI_PWM_MAX_CONNECTIONS) throw new RuntimeException('pwm_too_many');
  $sealed = $token === '' ? '' : coreui_secret_seal($token, coreui_pwm_purpose($uid));
  $pdo->prepare('INSERT INTO stu_ember_browse_pwm (user_id, provider, label, endpoint, secret) VALUES (?,?,?,?,?)')
    ->execute([$uid, $provider->id(), $label !== '' ? $label : $provider->name(), trim($endpoint), $sealed]);
  return (int)$pdo->lastInsertId();
}

function coreui_pwm_remove(PDO $pdo, int $uid, int $id): bool {
  $st = $pdo->prepare('DELETE FROM stu_ember_browse_pwm WHERE id=? AND user_id=?');
  $st->execute([$id, $uid]);
  return $st->rowCount() > 0;
}

/** Provider and client of one connection of this person, or a RuntimeException. */
function coreui_pwm_open(PDO $pdo, int $uid, int $id, ?callable $resolve = null): array {
  $st = $pdo->prepare('SELECT id, provider, endpoint, secret FROM stu_ember_browse_pwm WHERE id=? AND user_id=? LIMIT 1');
  $st->execute([$id, $uid]);
  $row = $st->fetch(PDO::FETCH_ASSOC);
  if (!$row) throw new RuntimeException('pwm_not_found');
  $provider = coreui_pwm_provider((string)$row['provider']);
  if ($provider === null) throw new RuntimeException('pwm_provider_unknown');
  $token = '';
  if ((string)$row['secret'] !== '') {
    $token = coreui_secret_open((string)$row['secret'], coreui_pwm_purpose($uid));
    if ($token === null) throw new RuntimeException('pwm_token_lost');
  }
  return [$provider, new CoreuiPwmClient(coreui_pwm_endpoint((string)$row['endpoint'], $uid, $resolve), $token)];
}

function coreui_pwm_mark(PDO $pdo, int $uid, int $id, string $status): void {
  $pdo->prepare('UPDATE stu_ember_browse_pwm SET last_status=?, last_used_at=NOW() WHERE id=? AND user_id=?')
    ->execute([mb_substr($status, 0, 32), $id, $uid]);
}

/** Known refusals of this module (anything else is an unexpected error). */
function coreui_pwm_error_code(Throwable $e): string {
  if (!($e instanceof RuntimeException) || $e instanceof PDOException) return '';
  $code = $e->getMessage();
  return preg_match('~^pwm_[a-z_]+$~D', $code) === 1 ? $code : '';
}

/**
 * Which values of a manager entry go into which field of the sign-in card (pure): every password
 * field gets the password, the first field for a name or address gets the user name.
 */
function coreui_pwm_fill_fields(array $cardFields, array $entry): ?array {
  $fields = [];
  $named = false;
  foreach ($cardFields as $field) {
    if (!is_array($field)) continue;
    $n = (string)($field['n'] ?? '');
    if (preg_match('~^[1-9]$~D', $n) !== 1) continue;
    $type = (string)($field['type'] ?? 'text');
    if ($type === 'password') {
      if ((string)($entry['password'] ?? '') !== '') $fields[$n] = (string)$entry['password'];
    } elseif (!$named && in_array($type, ['email', 'username', 'text'], true)) {
      $named = true;
      if ((string)($entry['username'] ?? '') !== '') $fields[$n] = (string)$entry['username'];
    }
  }
  return $fields === [] ? null : $fields;
}
