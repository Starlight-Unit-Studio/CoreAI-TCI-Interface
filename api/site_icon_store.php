<?php
declare(strict_types=1);

/**
 * CoreAI 0.9.10 (#452): site icons for the work timeline, fetched by the server.
 *
 * While Mara researches, the work timeline shows the icon of each website she
 * visits or finds. Until 0.9.10 the visitor's browser loaded `/favicon.ico`
 * directly from every one of those websites, so each of them learned the
 * visitor's address and that the visitor was looking at Mara's research.
 * Now the browser asks this server (api/site_icon.php) and the server fetches
 * the icon: the websites see the server's address, never the visitor's.
 *
 * What the server fetches: only `https://<host>/favicon.ico` of a public host,
 * pinned to the address that was checked (no private, loopback, link-local or
 * otherwise non-global address, also not after a redirect), at most two
 * redirects to other public HTTPS addresses, at most 64 KiB, within five
 * seconds, without cookies, referrer or proxy. Only ICO, PNG, GIF, JPEG and
 * WEBP images come back (recognised by their first bytes; SVG is refused, it
 * can carry scripts). Everything else answers 404 and the timeline keeps the
 * letter it shows anyway.
 *
 * The cache is a folder in the system temp directory, for the whole server
 * and not per account: an icon for seven days, a missing icon for one day, at
 * most 500 entries. A file is named by the SHA-256 of the host name; anyone
 * who guesses a host can compute that name, so the cache tells a server
 * administrator which hosts were looked up recently, not by whom.
 */

const COREUI_SITE_ICON_MAX_BYTES = 65536;
const COREUI_SITE_ICON_MAX_REDIRECTS = 2;
const COREUI_SITE_ICON_DEADLINE = 5.0;
const COREUI_SITE_ICON_HIT_TTL = 604800;      // 7 days
const COREUI_SITE_ICON_MISS_TTL = 86400;      // 1 day
const COREUI_SITE_ICON_MAX_ENTRIES = 500;
const COREUI_SITE_ICON_SLOTS = 2;             // remote fetches at the same time, for the whole server
const COREUI_SITE_ICON_SLOT_WAIT = 2.5;       // seconds a request waits for a free slot
const COREUI_SITE_ICON_PER_WINDOW = 240;      // remote fetches per account ...
const COREUI_SITE_ICON_WINDOW = 600;          // ... in ten minutes
const COREUI_SITE_ICON_USER_AGENT = 'Mozilla/5.0 (compatible; CoreAI-SiteIcon/1.0)';
const COREUI_SITE_ICON_TYPES = ['image/x-icon', 'image/png', 'image/gif', 'image/jpeg', 'image/webp'];

/** A host name the server may ask for an icon, normalised, or null. */
function coreui_site_icon_host(string $raw): ?string {
  $host = strtolower(trim($raw));
  if ($host === '' || strlen($host) > 253) return null;
  $label = '[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?';
  if (preg_match('~^(?:' . $label . '\.)+' . $label . '$~D', $host) !== 1) return null;
  $labels = explode('.', $host);
  $tld = end($labels);
  // An all-digit last label is an address ("127.0.0.1", "2130706433.1"), not a name.
  if (ctype_digit($tld)) return null;
  if (preg_match('~(?:^|\.)(?:localhost|localdomain|local|internal|intranet|private|lan|home|corp|test|invalid|onion|arpa)$~D', $host) === 1) return null;
  return $host;
}

/** True only for an address that is reachable on the public internet. */
function coreui_site_icon_ip_public(string $ip): bool {
  if (filter_var($ip, FILTER_VALIDATE_IP) === false) return false;
  $flags = defined('FILTER_FLAG_GLOBAL_RANGE') ? FILTER_FLAG_GLOBAL_RANGE : (FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE);
  if (filter_var($ip, FILTER_VALIDATE_IP, $flags) === false) return false;
  $bin = @inet_pton($ip);
  if (!is_string($bin)) return false;
  // Multicast and the reserved block above it pass the PHP filter: 224.0.0.0/3 and ff00::/8.
  if (ord($bin[0]) >= 224 && strlen($bin) === 4) return false;
  if (strlen($bin) === 16 && ord($bin[0]) === 0xff) return false;
  if (str_contains($ip, ':')) {
    if (strlen($bin) !== 16) return false;
    // IPv6 forms that carry an IPv4 address inside: mapped (::ffff:0:0/96), NAT64 (64:ff9b::/96)
    // and 6to4 (2002::/16). They can lead back to a private IPv4 address.
    if (substr($bin, 0, 12) === str_repeat("\0", 10) . "\xff\xff") return false;
    if (substr($bin, 0, 12) === "\x00\x64\xff\x9b" . str_repeat("\0", 8)) return false;
    if (substr($bin, 0, 2) === "\x20\x02") return false;
  }
  return true;
}

/** The addresses of a host: IPv4 first, IPv6 only when there is no IPv4 address. */
function coreui_site_icon_lookup(string $host): array {
  $ips = @gethostbynamel($host) ?: [];
  if ($ips === [] && function_exists('dns_get_record')) {
    foreach (@dns_get_record($host, DNS_AAAA) ?: [] as $record) {
      if (!empty($record['ipv6'])) $ips[] = (string)$record['ipv6'];
    }
  }
  return array_values(array_unique(array_map('strval', $ips)));
}

/**
 * The checked address to connect to, or null when the host does not resolve or any of its
 * addresses is not public (a host that also points inward is refused as a whole).
 * $resolve replaces DNS in the selftest.
 */
function coreui_site_icon_public_ip(string $host, ?callable $resolve = null): ?string {
  $ips = $resolve ? (array)$resolve($host) : coreui_site_icon_lookup($host);
  if ($ips === []) return null;
  foreach ($ips as $ip) {
    if (!coreui_site_icon_ip_public((string)$ip)) return null;
  }
  return (string)$ips[0];
}

/** The image type by its first bytes, or null. SVG, HTML and everything else are refused. */
function coreui_site_icon_type(string $body): ?string {
  if (strlen($body) < 16 || strlen($body) > COREUI_SITE_ICON_MAX_BYTES) return null;
  if (substr($body, 0, 4) === "\x00\x00\x01\x00") return 'image/x-icon';
  if (substr($body, 0, 8) === "\x89PNG\r\n\x1a\n") return 'image/png';
  if (substr($body, 0, 6) === 'GIF87a' || substr($body, 0, 6) === 'GIF89a') return 'image/gif';
  if (substr($body, 0, 3) === "\xff\xd8\xff") return 'image/jpeg';
  if (substr($body, 0, 4) === 'RIFF' && substr($body, 8, 4) === 'WEBP') return 'image/webp';
  return null;
}

/** The absolute address a redirect points to, or null for one that cannot be followed safely. */
function coreui_site_icon_redirect(string $from, string $location): ?string {
  $location = trim($location);
  if ($location === '' || strlen($location) > 2048 || preg_match('~[\s\x00-\x1f\x7f\\\\]~', $location) === 1) return null;
  $base = parse_url($from);
  if (!is_array($base) || empty($base['host'])) return null;
  if (preg_match('~^[a-z][a-z0-9+.-]*:~i', $location) === 1) {
    $next = $location;
  } elseif (str_starts_with($location, '//')) {
    $next = 'https:' . $location;
  } elseif (str_starts_with($location, '/')) {
    $next = 'https://' . $base['host'] . $location;
  } else {
    $dir = preg_replace('~/[^/]*$~', '/', (string)($base['path'] ?? '/'));
    $next = 'https://' . $base['host'] . $dir . $location;
  }
  return (string)preg_replace('~#.*$~s', '', $next);
}

/**
 * One HTTPS request without following redirects: ['status','location','body'], status 0 when
 * it failed or the answer was larger than the limit. The connection goes to $ip only.
 */
function coreui_site_icon_http(string $url, string $host, string $ip, float $timeout): array {
  if (!function_exists('curl_init')) return ['status'=>0];
  $port = (int)(parse_url($url, PHP_URL_PORT) ?: 443);
  $body = '';
  $tooBig = false;
  $location = '';
  $ch = curl_init($url);
  curl_setopt_array($ch, [
    CURLOPT_RESOLVE => [$host . ':' . $port . ':' . (str_contains($ip, ':') ? '[' . $ip . ']' : $ip)],
    CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
    CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
    CURLOPT_FOLLOWLOCATION => false,
    CURLOPT_PROXY => '',
    CURLOPT_NOPROXY => '*',
    CURLOPT_CONNECTTIMEOUT_MS => (int)max(100, min(2000, $timeout * 1000)),
    CURLOPT_TIMEOUT_MS => (int)max(100, $timeout * 1000),
    CURLOPT_MAXFILESIZE => COREUI_SITE_ICON_MAX_BYTES,
    CURLOPT_SSL_VERIFYPEER => true,
    CURLOPT_SSL_VERIFYHOST => 2,
    CURLOPT_USERAGENT => COREUI_SITE_ICON_USER_AGENT,
    CURLOPT_HTTPHEADER => ['Accept: image/webp,image/png,image/x-icon,image/*;q=0.8'],
    CURLOPT_HEADERFUNCTION => static function ($handle, string $line) use (&$location): int {
      if (stripos($line, 'location:') === 0) $location = trim(substr($line, 9));
      return strlen($line);
    },
    CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$body, &$tooBig): int {
      if (strlen($body) + strlen($chunk) > COREUI_SITE_ICON_MAX_BYTES) {
        $tooBig = true;
        return -1;
      }
      $body .= $chunk;
      return strlen($chunk);
    },
  ]);
  // Only the selftest names its own certificate authority; a server trusts the system's.
  if (defined('COREUI_SITE_ICON_CA_FILE')) curl_setopt($ch, CURLOPT_CAINFO, (string)COREUI_SITE_ICON_CA_FILE);
  $ok = curl_exec($ch);
  $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
  curl_close($ch);
  if ($tooBig || $ok === false) return ['status'=>0];
  return ['status'=>$status, 'location'=>$location, 'body'=>$body];
}

/**
 * The icon of a host: ['type','body'] or null. Every hop is checked again: HTTPS on port 443,
 * no user name or password in the address, a valid public host name, all addresses public.
 * $resolve and $http replace DNS and the network in the selftest.
 */
function coreui_site_icon_fetch(string $host, ?callable $resolve = null, ?callable $http = null): ?array {
  $url = 'https://' . $host . '/favicon.ico';
  $deadline = microtime(true) + COREUI_SITE_ICON_DEADLINE;
  for ($hop = 0; $hop <= COREUI_SITE_ICON_MAX_REDIRECTS; $hop++) {
    $parts = parse_url($url);
    if (!is_array($parts) || strtolower((string)($parts['scheme'] ?? '')) !== 'https') return null;
    if (isset($parts['user']) || isset($parts['pass'])) return null;
    if (isset($parts['port']) && (int)$parts['port'] !== 443) return null;
    $current = coreui_site_icon_host((string)($parts['host'] ?? ''));
    if ($current === null) return null;
    $ip = coreui_site_icon_public_ip($current, $resolve);
    if ($ip === null) return null;
    $left = $deadline - microtime(true);
    if ($left < 0.3) return null;
    $answer = $http ? (array)$http($url, $current, $ip, min(4.0, $left)) : coreui_site_icon_http($url, $current, $ip, min(4.0, $left));
    $status = (int)($answer['status'] ?? 0);
    if (in_array($status, [301, 302, 303, 307, 308], true)) {
      $next = coreui_site_icon_redirect($url, (string)($answer['location'] ?? ''));
      if ($next === null) return null;
      $url = $next;
      continue;
    }
    if ($status !== 200) return null;
    $body = (string)($answer['body'] ?? '');
    $type = coreui_site_icon_type($body);
    return $type === null ? null : ['type'=>$type, 'body'=>$body];
  }
  return null;
}

/* ------------------------------------------------------------------------------------------ */
/* Cache                                                                                       */
/* ------------------------------------------------------------------------------------------ */

function coreui_site_icon_cache_dir(): string {
  if (defined('COREUI_SITE_ICON_CACHE_DIR')) return (string)COREUI_SITE_ICON_CACHE_DIR;
  return rtrim(sys_get_temp_dir(), '/') . '/coreai-site-icons-' . substr(hash('sha256', dirname(__DIR__)), 0, 12);
}

/**
 * The cache folder, created when missing, or null when it cannot be trusted: a link, not a
 * folder, owned by another user or open to other users (a shared temp directory).
 */
function coreui_site_icon_cache_folder(): ?string {
  $dir = coreui_site_icon_cache_dir();
  if ($dir === '') return null;
  if (!file_exists($dir) && !is_link($dir)) {
    $old = umask(0077);
    @mkdir($dir, 0700);
    umask($old);
  }
  clearstatcache(true, $dir);
  if (is_link($dir) || !is_dir($dir) || !is_writable($dir)) return null;
  if (function_exists('posix_geteuid') && @fileowner($dir) !== posix_geteuid()) return null;
  if (((int)@fileperms($dir) & 0077) !== 0) return null;
  return $dir;
}

function coreui_site_icon_cache_name(string $host): string {
  return hash('sha256', 'coreai-site-icon|' . $host);
}

/** ['type','body'] for a cached icon, false for a cached miss, null when nothing is known. */
function coreui_site_icon_cache_get(string $host, ?int $now = null) {
  $dir = coreui_site_icon_cache_folder();
  if ($dir === null) return null;
  $now = $now ?? time();
  $name = $dir . '/' . coreui_site_icon_cache_name($host);
  clearstatcache();
  if (!is_link($name . '.miss') && is_file($name . '.miss') && (int)@filemtime($name . '.miss') > $now - COREUI_SITE_ICON_MISS_TTL) return false;
  $file = $name . '.icon';
  if (is_link($file) || !is_file($file)) return null;
  if ((int)@filemtime($file) <= $now - COREUI_SITE_ICON_HIT_TTL) return null;
  if ((int)@filesize($file) > COREUI_SITE_ICON_MAX_BYTES + 32) return null;
  $raw = @file_get_contents($file);
  if (!is_string($raw)) return null;
  $cut = strpos($raw, "\n");
  if ($cut === false) return null;
  $type = substr($raw, 0, $cut);
  $body = substr($raw, $cut + 1);
  // A cache entry is believed only if its bytes still are the image it claims to be.
  if (!in_array($type, COREUI_SITE_ICON_TYPES, true) || coreui_site_icon_type($body) !== $type) return null;
  return ['type'=>$type, 'body'=>$body];
}

/** Stores an icon, or a miss when $icon is null. A failure only means no cache. */
function coreui_site_icon_cache_put(string $host, ?array $icon, ?int $now = null): void {
  $dir = coreui_site_icon_cache_folder();
  if ($dir === null) return;
  $name = $dir . '/' . coreui_site_icon_cache_name($host);
  $target = $name . ($icon === null ? '.miss' : '.icon');
  $other = $name . ($icon === null ? '.icon' : '.miss');
  $content = $icon === null ? '' : $icon['type'] . "\n" . $icon['body'];
  $tmp = $dir . '/.tmp-' . bin2hex(random_bytes(8));
  $handle = @fopen($tmp, 'x');
  if ($handle === false) return;
  $ok = @fwrite($handle, $content) === strlen($content);
  $ok = @fclose($handle) && $ok;
  if ($ok) @chmod($tmp, 0600);
  if (!$ok || is_link($target) || !@rename($tmp, $target)) {
    @unlink($tmp);
    return;
  }
  if (!is_link($other) && is_file($other)) @unlink($other);
  coreui_site_icon_cache_prune($dir, $now);
}

/** Removes expired entries and keeps the cache at COREUI_SITE_ICON_MAX_ENTRIES, oldest first. */
function coreui_site_icon_cache_prune(string $dir, ?int $now = null): int {
  $now = $now ?? time();
  $removed = 0;
  $entries = [];
  foreach (@scandir($dir) ?: [] as $entry) {
    $path = $dir . '/' . $entry;
    if (is_link($path) || !is_file($path)) continue;
    $mtime = (int)@filemtime($path);
    if (str_starts_with($entry, '.tmp-')) {
      if ($mtime < $now - 3600 && @unlink($path)) $removed++;
      continue;
    }
    if (preg_match('~^[0-9a-f]{64}\.(icon|miss)$~D', $entry, $m) !== 1) continue;
    $ttl = $m[1] === 'icon' ? COREUI_SITE_ICON_HIT_TTL : COREUI_SITE_ICON_MISS_TTL;
    if ($mtime <= $now - $ttl) {
      if (@unlink($path)) $removed++;
      continue;
    }
    $entries[$path] = $mtime;
  }
  if (count($entries) > COREUI_SITE_ICON_MAX_ENTRIES) {
    asort($entries);
    foreach (array_slice(array_keys($entries), 0, count($entries) - COREUI_SITE_ICON_MAX_ENTRIES) as $path) {
      if (@unlink($path)) $removed++;
    }
  }
  return $removed;
}

/**
 * One of COREUI_SITE_ICON_SLOTS fetch slots for the whole server, so a page full of new
 * sites cannot occupy every PHP worker. Returns the held lock, null when there is no cache
 * folder to keep the locks in (the fetch goes ahead), or false when every slot stayed busy.
 */
function coreui_site_icon_slot(float $wait = COREUI_SITE_ICON_SLOT_WAIT) {
  $dir = coreui_site_icon_cache_folder();
  if ($dir === null) return null;
  $until = microtime(true) + max(0.0, $wait);
  do {
    for ($i = 0; $i < COREUI_SITE_ICON_SLOTS; $i++) {
      $file = $dir . '/slot-' . $i . '.lock';
      if (is_link($file)) return null;
      $handle = @fopen($file, 'c');
      if ($handle === false) return null;
      if (@flock($handle, LOCK_EX | LOCK_NB)) return $handle;
      fclose($handle);
    }
    if (microtime(true) >= $until) return false;
    usleep(100000);
  } while (true);
}

function coreui_site_icon_slot_release($handle): void {
  if (is_resource($handle)) {
    @flock($handle, LOCK_UN);
    @fclose($handle);
  }
}
