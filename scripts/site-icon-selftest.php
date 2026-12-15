<?php
declare(strict_types=1);
// CoreAI 0.9.10 (#452): site icons in the work timeline come through the CoreAI server.
//   php scripts/site-icon-selftest.php
// Checks the host and address rules, the image check, redirects, the cache with its limits,
// the fetch slots, a real HTTPS request to a local test server (pinned address, no proxy, no
// cookies or referrer, size limit, certificate check) and that the timeline asks the server.

$root = dirname(__DIR__);
$work = sys_get_temp_dir() . '/coreai-site-icon-selftest-' . bin2hex(random_bytes(6));
if (!mkdir($work, 0700) && !is_dir($work)) { fwrite(STDERR, "FAIL: no test folder\n"); exit(1); }
define('COREUI_SITE_ICON_CACHE_DIR', $work . '/cache');
require $root . '/api/site_icon_store.php';

$checks = 0;
$server = null;
function check(bool $ok, string $what): void {
  global $checks;
  $checks++;
  if (!$ok) throw new RuntimeException($what);
}
function rmtree(string $dir): void {
  if (is_link($dir) || is_file($dir)) { @unlink($dir); return; }
  if (!is_dir($dir)) return;
  foreach (scandir($dir) ?: [] as $entry) {
    if ($entry === '.' || $entry === '..') continue;
    rmtree($dir . '/' . $entry);
  }
  @rmdir($dir);
}

$png = "\x89PNG\r\n\x1a\n" . str_repeat("\x01", 40);
$ico = "\x00\x00\x01\x00\x01\x00" . str_repeat("\x02", 40);

try {
  // The limits docs/DEVICE_STORAGE.md and the endpoint describe.
  check(COREUI_SITE_ICON_MAX_BYTES === 65536 && COREUI_SITE_ICON_MAX_REDIRECTS === 2 && COREUI_SITE_ICON_DEADLINE === 5.0, 'size, redirect and time limits');
  check(COREUI_SITE_ICON_HIT_TTL === 7 * 86400 && COREUI_SITE_ICON_MISS_TTL === 86400 && COREUI_SITE_ICON_MAX_ENTRIES === 500, 'cache limits');
  check(COREUI_SITE_ICON_SLOTS === 2 && COREUI_SITE_ICON_SLOT_WAIT <= 3.0, 'at most two fetches at once, a short wait for a slot');
  check(COREUI_SITE_ICON_PER_WINDOW === 240 && COREUI_SITE_ICON_WINDOW === 600, 'at most 240 fetches per account in ten minutes');
  check(COREUI_SITE_ICON_TYPES === ['image/x-icon', 'image/png', 'image/gif', 'image/jpeg', 'image/webp'], 'only raster image types');

  // Host names.
  foreach (['example.org', 'EXAMPLE.org', 'www.example.co.uk', 'xn--bcher-kva.de', 'a-b.example', '1password.com'] as $host) {
    check(coreui_site_icon_host($host) === strtolower($host), 'host accepted: ' . $host);
  }
  foreach (['', 'localhost', 'example', '127.0.0.1', '10.1.2.3', '2130706433', '1.2.3.4.5', 'example.org.', '.example.org',
            'exa_mple.org', '-a.example.org', 'a-.example.org', 'example..org', 'host.local', 'x.internal', 'nas.lan',
            'router.home', 'foo.test', 'foo.invalid', 'abc.onion', '1.0.0.127.in-addr.arpa', 'a.localhost', 'example.org:443',
            '[::1]', 'user@example.org', 'example.org/x', str_repeat('a', 64) . '.org', str_repeat('abc.', 63) . 'org'] as $host) {
    check(coreui_site_icon_host($host) === null, 'host refused: ' . $host);
  }

  // Public addresses only.
  foreach (['8.8.8.8', '93.184.215.14', '2606:4700:4700::1111', '2a00:1450:4001:82a::200e'] as $ip) {
    check(coreui_site_icon_ip_public($ip), 'public address: ' . $ip);
  }
  foreach (['127.0.0.1', '10.0.0.1', '172.16.5.4', '192.168.1.1', '169.254.169.254', '100.64.0.1', '0.0.0.0', '255.255.255.255',
            '224.0.0.1', '192.0.2.1', '198.18.0.1', '::1', '::', 'fc00::1', 'fd12:3456::1', 'fe80::1', '::ffff:127.0.0.1',
            '::ffff:10.0.0.1', '64:ff9b::7f00:1', '2002:7f00:1::1', '2001:db8::1', 'ff02::1', 'not-an-ip', ''] as $ip) {
    check(!coreui_site_icon_ip_public($ip), 'not public: ' . $ip);
  }
  $dns = static fn(array $map): callable => static fn(string $host): array => $map[$host] ?? [];
  check(coreui_site_icon_public_ip('a.example', $dns(['a.example'=>['93.184.215.14']])) === '93.184.215.14', 'public host resolves');
  check(coreui_site_icon_public_ip('a.example', $dns(['a.example'=>['93.184.215.14', '10.0.0.5']])) === null, 'a host that also points inward is refused');
  check(coreui_site_icon_public_ip('a.example', $dns([])) === null, 'a host without address is refused');

  // Image check by the first bytes.
  check(coreui_site_icon_type($ico) === 'image/x-icon', 'ICO recognised');
  check(coreui_site_icon_type($png) === 'image/png', 'PNG recognised');
  check(coreui_site_icon_type('GIF89a' . str_repeat('x', 20)) === 'image/gif', 'GIF recognised');
  check(coreui_site_icon_type("\xff\xd8\xff\xe0" . str_repeat('x', 20)) === 'image/jpeg', 'JPEG recognised');
  check(coreui_site_icon_type('RIFF' . "\x10\x00\x00\x00" . 'WEBPVP8 ' . str_repeat('x', 8)) === 'image/webp', 'WEBP recognised');
  foreach (['<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>', '<!doctype html><html>hello world</html>',
            'BM' . str_repeat("\0", 30), "\x89PNG", '', str_repeat("\x89PNG\r\n\x1a\n", 8200),
            'RIFF' . "\x10\x00\x00\x00" . 'WAVEfmt ' . str_repeat('x', 8)] as $body) {
    check(coreui_site_icon_type($body) === null, 'refused body: ' . substr(bin2hex($body), 0, 16));
  }

  // Redirect targets.
  $from = 'https://example.org/favicon.ico';
  check(coreui_site_icon_redirect($from, 'https://cdn.example.net/i.ico') === 'https://cdn.example.net/i.ico', 'absolute redirect');
  check(coreui_site_icon_redirect($from, '//cdn.example.net/i.ico') === 'https://cdn.example.net/i.ico', 'scheme-relative redirect');
  check(coreui_site_icon_redirect($from, '/static/i.ico') === 'https://example.org/static/i.ico', 'path redirect');
  check(coreui_site_icon_redirect('https://example.org/a/b.ico', 'c.ico#x') === 'https://example.org/a/c.ico', 'relative redirect without fragment');
  foreach (["/x\r\nSet-Cookie: a=b", '/a b', '\\\\evil.example/x', '', str_repeat('a', 2049)] as $bad) {
    check(coreui_site_icon_redirect($from, $bad) === null, 'redirect refused: ' . substr($bad, 0, 20));
  }

  // The fetch chain with a fake network.
  $calls = [];
  $public = $dns(['example.org'=>['93.184.215.14'], 'cdn.example.net'=>['93.184.215.15'], 'inside.example'=>['10.0.0.7'],
                  'www.example.org'=>['93.184.215.16']]);
  $net = static function (array $routes) use (&$calls): callable {
    return static function (string $url, string $host, string $ip, float $timeout) use ($routes, &$calls): array {
      $calls[] = [$url, $host, $ip, $timeout];
      return $routes[$url] ?? ['status'=>404, 'body'=>'missing'];
    };
  };
  $calls = [];
  $icon = coreui_site_icon_fetch('example.org', $public, $net(['https://example.org/favicon.ico'=>['status'=>200, 'body'=>$png]]));
  check($icon === ['type'=>'image/png', 'body'=>$png], 'icon fetched');
  check(count($calls) === 1 && $calls[0][1] === 'example.org' && $calls[0][2] === '93.184.215.14', 'fetch pinned to the checked address');
  check($calls[0][3] <= 4.0 && $calls[0][3] > 0, 'a hop has at most four seconds');
  $calls = [];
  $icon = coreui_site_icon_fetch('example.org', $public, $net([
    'https://example.org/favicon.ico'=>['status'=>301, 'location'=>'https://www.example.org/favicon.ico'],
    'https://www.example.org/favicon.ico'=>['status'=>302, 'location'=>'//cdn.example.net/f.ico'],
    'https://cdn.example.net/f.ico'=>['status'=>200, 'body'=>$ico]]));
  check(is_array($icon) && $icon['type'] === 'image/x-icon' && count($calls) === 3, 'two redirects are followed');
  check($calls[2][1] === 'cdn.example.net' && $calls[2][2] === '93.184.215.15', 'each hop is pinned to its own checked address');
  $calls = [];
  check(coreui_site_icon_fetch('example.org', $public, $net([
    'https://example.org/favicon.ico'=>['status'=>301, 'location'=>'https://www.example.org/1'],
    'https://www.example.org/1'=>['status'=>301, 'location'=>'https://www.example.org/2'],
    'https://www.example.org/2'=>['status'=>301, 'location'=>'https://www.example.org/3'],
    'https://www.example.org/3'=>['status'=>200, 'body'=>$png]])) === null && count($calls) === 3, 'a third redirect is not followed');
  foreach (['http://example.org/favicon.ico', 'https://inside.example/favicon.ico', 'https://example.org:8443/favicon.ico',
            'https://user:pw@example.org/favicon.ico', 'https://127.0.0.1/favicon.ico', 'https://localhost/favicon.ico',
            'ftp://example.org/favicon.ico', 'javascript:alert(1)'] as $target) {
    $calls = [];
    $icon = coreui_site_icon_fetch('example.org', $public, $net(['https://example.org/favicon.ico'=>['status'=>302, 'location'=>$target]]));
    check($icon === null && count($calls) === 1, 'redirect not followed: ' . $target);
  }
  foreach ([['status'=>404, 'body'=>$png], ['status'=>200, 'body'=>'<svg onload="x"></svg>' . str_repeat(' ', 20)], ['status'=>0],
            ['status'=>200, 'body'=>''], ['status'=>500, 'body'=>$png]] as $answer) {
    check(coreui_site_icon_fetch('example.org', $public, $net(['https://example.org/favicon.ico'=>$answer])) === null,
      'no icon for status ' . $answer['status']);
  }
  $calls = [];
  check(coreui_site_icon_fetch('inside.example', $public, $net([])) === null && $calls === [], 'an inward host is never contacted');

  // Cache.
  $now = time();
  check(coreui_site_icon_cache_get('example.org', $now) === null, 'empty cache knows nothing');
  $dir = coreui_site_icon_cache_folder();
  check($dir === COREUI_SITE_ICON_CACHE_DIR && (fileperms($dir) & 0777) === 0700, 'cache folder created for this user only');
  coreui_site_icon_cache_put('example.org', ['type'=>'image/png', 'body'=>$png], $now);
  $name = $dir . '/' . coreui_site_icon_cache_name('example.org');
  touch($name . '.icon', $now);
  check(coreui_site_icon_cache_get('example.org', $now) === ['type'=>'image/png', 'body'=>$png], 'cached icon');
  check((fileperms($name . '.icon') & 0777) === 0600, 'cache entry readable by this user only');
  check(!str_contains(implode(' ', scandir($dir) ?: []), 'example'), 'file names do not show the host in plain text');
  check(coreui_site_icon_cache_get('example.org', $now + COREUI_SITE_ICON_HIT_TTL) === null, 'icon expires after seven days');
  coreui_site_icon_cache_put('example.org', null, $now);
  touch($name . '.miss', $now);
  check(coreui_site_icon_cache_get('example.org', $now) === false && !file_exists($name . '.icon'), 'a miss replaces the icon');
  check(coreui_site_icon_cache_get('example.org', $now + COREUI_SITE_ICON_MISS_TTL) === null, 'a miss expires after one day');
  coreui_site_icon_cache_put('example.org', ['type'=>'image/png', 'body'=>$png], $now);
  check(!file_exists($name . '.miss'), 'an icon replaces the miss');
  file_put_contents($name . '.icon', "image/png\n<svg onload=alert(1)>" . str_repeat(' ', 30));
  touch($name . '.icon', $now);
  check(coreui_site_icon_cache_get('example.org', $now) === null, 'an entry whose bytes are no image is not served');
  file_put_contents($name . '.icon', "text/html\n" . $png);
  touch($name . '.icon', $now);
  check(coreui_site_icon_cache_get('example.org', $now) === null, 'an entry with another type is not served');
  unlink($name . '.icon');
  file_put_contents($work . '/outside.icon', "image/png\n" . $png);
  symlink($work . '/outside.icon', $name . '.icon');
  check(coreui_site_icon_cache_get('example.org', $now) === null, 'a linked entry is not read');
  coreui_site_icon_cache_put('example.org', ['type'=>'image/png', 'body'=>$ico], $now);
  check(is_link($name . '.icon') && file_get_contents($work . '/outside.icon') === "image/png\n" . $png, 'a linked entry is not written through');
  unlink($name . '.icon');
  chmod($dir, 0755);
  check(coreui_site_icon_cache_folder() === null && coreui_site_icon_cache_get('example.org', $now) === null, 'a folder open to others is not used');
  chmod($dir, 0700);
  if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
    // Only root can hand the folder to another user; the native preflight runs as www-data.
    chown($dir, 65534);
    check(coreui_site_icon_cache_folder() === null, 'a folder owned by another user is not used');
    chown($dir, 0);
  }
  rename($dir, $work . '/real-cache');
  symlink($work . '/real-cache', $dir);
  check(coreui_site_icon_cache_folder() === null, 'a linked cache folder is not used');
  coreui_site_icon_cache_put('example.org', ['type'=>'image/png', 'body'=>$png], $now);
  check(count(glob($work . '/real-cache/*.icon') ?: []) === 0, 'nothing is written through a linked cache folder');
  unlink($dir);
  rename($work . '/real-cache', $dir);

  // Limits: expired entries, stale temporary files, at most COREUI_SITE_ICON_MAX_ENTRIES.
  foreach (glob($dir . '/*') ?: [] as $file) unlink($file);
  for ($i = 0; $i < COREUI_SITE_ICON_MAX_ENTRIES + 5; $i++) {
    $file = $dir . '/' . coreui_site_icon_cache_name('h' . $i . '.example') . '.icon';
    file_put_contents($file, "image/png\n" . $png);
    touch($file, $now - 1000 + $i);
  }
  $expired = $dir . '/' . coreui_site_icon_cache_name('old.example') . '.miss';
  touch($expired, $now - COREUI_SITE_ICON_MISS_TTL - 1);
  touch($dir . '/.tmp-0123456789abcdef', $now - 7200);
  touch($dir . '/.tmp-fedcba9876543210', $now - 10);
  $removed = coreui_site_icon_cache_prune($dir, $now);
  check(count(glob($dir . '/*.icon') ?: []) === COREUI_SITE_ICON_MAX_ENTRIES, 'cache keeps at most ' . COREUI_SITE_ICON_MAX_ENTRIES . ' entries');
  check(!file_exists($dir . '/' . coreui_site_icon_cache_name('h0.example') . '.icon')
    && file_exists($dir . '/' . coreui_site_icon_cache_name('h504.example') . '.icon'), 'the oldest entries go first');
  check(!file_exists($expired) && !file_exists($dir . '/.tmp-0123456789abcdef') && file_exists($dir . '/.tmp-fedcba9876543210'),
    'expired entries and stale temporary files are removed');
  check($removed === 7, 'prune reports what it removed');
  foreach (glob($dir . '/*') ?: [] as $file) unlink($file);
  @unlink($dir . '/.tmp-fedcba9876543210');

  // Fetch slots for the whole server.
  $held = [];
  for ($i = 0; $i < COREUI_SITE_ICON_SLOTS; $i++) $held[] = coreui_site_icon_slot(0.0);
  check(count(array_filter($held, 'is_resource')) === COREUI_SITE_ICON_SLOTS, COREUI_SITE_ICON_SLOTS . ' slots can be held');
  $start = microtime(true);
  check(coreui_site_icon_slot(0.3) === false, 'a further request finds every slot busy');
  check(microtime(true) - $start >= 0.25 && microtime(true) - $start < 2.0, 'it waits briefly, not forever');
  $freed = array_pop($held);
  coreui_site_icon_slot_release($freed);
  // $freed is still referenced, so only the release itself can have given the slot back.
  $again = coreui_site_icon_slot(0.0);
  check(is_resource($again), 'a released slot is free again');
  coreui_site_icon_slot_release($again);
  foreach ($held as $handle) coreui_site_icon_slot_release($handle);

  // A real HTTPS request to a local server with its own certificate for icon.test.
  check(function_exists('curl_init') && function_exists('openssl_pkey_new') && function_exists('proc_open'), 'curl, openssl and proc_open are available');
  $cnf = $work . '/openssl.cnf';
  file_put_contents($cnf, "[req]\ndistinguished_name=dn\nprompt=no\n[dn]\nCN=icon.test\n[v3]\nsubjectAltName=DNS:icon.test\n"
    . "basicConstraints=critical,CA:TRUE\nkeyUsage=critical,digitalSignature,keyEncipherment,keyCertSign\nextendedKeyUsage=serverAuth\n");
  $options = ['config'=>$cnf, 'digest_alg'=>'sha256', 'x509_extensions'=>'v3', 'private_key_bits'=>2048, 'private_key_type'=>OPENSSL_KEYTYPE_RSA];
  $key = openssl_pkey_new($options);
  $csr = openssl_csr_new(['commonName'=>'icon.test'], $key, $options);
  $cert = openssl_csr_sign($csr, null, $key, 2, $options, random_int(1, PHP_INT_MAX));
  check($key !== false && $csr !== false && $cert !== false, 'test certificate created');
  openssl_x509_export($cert, $certPem);
  openssl_pkey_export($key, $keyPem, null, ['config'=>$cnf]);
  file_put_contents($work . '/ca.pem', $certPem);
  file_put_contents($work . '/server.pem', $certPem . $keyPem);
  define('COREUI_SITE_ICON_CA_FILE', $work . '/ca.pem');
  $big = str_repeat('A', COREUI_SITE_ICON_MAX_BYTES + 4096);
  file_put_contents($work . '/server.php', '<?php
$ctx = stream_context_create(["ssl"=>["local_cert"=>' . var_export($work . '/server.pem', true) . ', "verify_peer"=>false]]);
$tls = stream_socket_server("tls://127.0.0.1:0", $no, $err, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $ctx);
$tcp = stream_socket_server("tcp://127.0.0.1:0", $no2, $err2);
if (!$tls || !$tcp) { fwrite(STDOUT, "ERR $err $err2\n"); exit(1); }
$port = static fn($s) => substr(strrchr(stream_socket_get_name($s, false), ":"), 1);
fwrite(STDOUT, "PORT " . $port($tls) . " " . $port($tcp) . "\n");
fflush(STDOUT);
$log = ' . var_export($work . '/requests.log', true) . ';
$bodies = ["/favicon.ico"=>' . var_export($png, true) . ', "/big.ico"=>' . var_export($big, true) . '];
while (true) {
  $ready = [$tls, $tcp]; $none = null; $none2 = null;
  if (@stream_select($ready, $none, $none2, 30) < 1) continue;
  foreach ($ready as $listener) {
    $c = @stream_socket_accept($listener, 5);
    if (!$c) continue;
    stream_set_timeout($c, 5);
    $head = "";
    while (!feof($c) && strlen($head) < 16384) {
      $line = fgets($c);
      if ($line === false) break;
      $head .= $line;
      if ($line === "\r\n") break;
    }
    if ($head === "") { @fclose($c); continue; }
    file_put_contents($log, $head . "----\n", FILE_APPEND);
    $path = explode(" ", $head)[1] ?? "/";
    if ($path === "/moved") $out = "HTTP/1.1 302 Found\r\nLocation: /favicon.ico\r\nContent-Length: 0\r\nConnection: close\r\n\r\n";
    elseif ($path === "/big-unsized.ico") $out = "HTTP/1.1 200 OK\r\nContent-Type: image/png\r\nConnection: close\r\n\r\n" . $bodies["/big.ico"];
    elseif (isset($bodies[$path])) $out = "HTTP/1.1 200 OK\r\nContent-Type: image/png\r\nContent-Length: " . strlen($bodies[$path]) . "\r\nConnection: close\r\n\r\n" . $bodies[$path];
    else $out = "HTTP/1.1 404 Not Found\r\nContent-Length: 0\r\nConnection: close\r\n\r\n";
    @fwrite($c, $out);
    @fclose($c);
  }
}
');
  $server = proc_open([PHP_BINARY, $work . '/server.php'], [1=>['pipe', 'w'], 2=>['file', $work . '/server.err', 'a']], $pipes);
  check(is_resource($server), 'test server started');
  stream_set_blocking($pipes[1], true);
  $first = (string)fgets($pipes[1]);
  check(preg_match('~^PORT (\d+) (\d+)$~', trim($first), $m) === 1, 'test server listens: ' . trim($first));
  $port = (int)$m[1];
  $plainPort = (int)$m[2];
  $base = 'https://icon.test:' . $port;
  $served = static fn(): int => strlen((string)@file_get_contents($work . '/requests.log'));
  // The session has an HTTPS proxy in its environment; the request must not use it.
  $answer = coreui_site_icon_http($base . '/favicon.ico', 'icon.test', '127.0.0.1', 4.0);
  check(($answer['status'] ?? 0) === 200 && ($answer['body'] ?? '') === $png, 'real HTTPS request returns the icon: ' . json_encode(['status'=>$answer['status'] ?? null]));
  $log = (string)@file_get_contents($work . '/requests.log');
  check(stripos($log, "Host: icon.test:$port\r\n") !== false, 'the request names the checked host');
  check(stripos($log, "User-Agent: " . COREUI_SITE_ICON_USER_AGENT . "\r\n") !== false, 'the request carries the fixed user agent');
  check(stripos($log, 'Cookie:') === false && stripos($log, 'Referer:') === false && stripos($log, 'Authorization:') === false,
    'the request carries no cookie, referrer or credentials');
  $answer = coreui_site_icon_http($base . '/moved', 'icon.test', '127.0.0.1', 4.0);
  check(($answer['status'] ?? 0) === 302 && ($answer['location'] ?? '') === '/favicon.ico', 'a redirect is reported, not followed');
  $answer = coreui_site_icon_http($base . '/big.ico', 'icon.test', '127.0.0.1', 4.0);
  check(($answer['status'] ?? -1) === 0 && !isset($answer['body']), 'an answer over 64 KiB is cut off');
  $answer = coreui_site_icon_http($base . '/big-unsized.ico', 'icon.test', '127.0.0.1', 4.0);
  check(($answer['status'] ?? -1) === 0 && !isset($answer['body']), 'an answer over 64 KiB without a length is cut off too');
  $before = $served();
  $answer = coreui_site_icon_http('https://other.test:' . $port . '/favicon.ico', 'other.test', '127.0.0.1', 4.0);
  check(($answer['status'] ?? -1) === 0 && $served() === $before, 'a certificate for another name is refused before any request');
  $answer = coreui_site_icon_http('http://icon.test:' . $plainPort . '/favicon.ico', 'icon.test', '127.0.0.1', 4.0);
  check(($answer['status'] ?? -1) === 0 && $served() === $before, 'plain HTTP is refused before any request');
  // A certificate nobody trusts: the trusted file now holds an unrelated authority.
  $otherKey = openssl_pkey_new($options);
  $otherCert = openssl_csr_sign(openssl_csr_new(['commonName'=>'icon.test'], $otherKey, $options), null, $otherKey, 2, $options, random_int(1, PHP_INT_MAX));
  openssl_x509_export($otherCert, $otherPem);
  file_put_contents($work . '/ca.pem', $otherPem);
  $answer = coreui_site_icon_http($base . '/favicon.ico', 'icon.test', '127.0.0.1', 4.0);
  check(($answer['status'] ?? -1) === 0 && $served() === $before, 'a certificate without a trusted authority is refused before any request');

  // The endpoint and the timeline.
  $endpoint = (string)file_get_contents($root . '/api/site_icon.php');
  check(str_contains($endpoint, "!== 'GET') coreui_site_icon_reply(405)"), 'endpoint answers GET only');
  check(preg_match('~\$uid = stu_require_user_id\(\);~', $endpoint) === 1, 'endpoint requires a signed-in account');
  $close = strpos($endpoint, 'session_write_close()');
  $fetch = strpos($endpoint, 'coreui_site_icon_fetch($host)');
  check($close !== false && $fetch !== false && $close < $fetch, 'the session lock is released before the fetch');
  $count = strpos($endpoint, "coreui_abuse_key(\$pdo, 'site_icon', (string)\$uid)");
  $firstCache = strpos($endpoint, 'coreui_site_icon_cache_get($host)');
  check($count !== false && $firstCache !== false && $firstCache < $count && $count < $fetch, 'only fetches count against the account');
  check(str_contains($endpoint, 'if ($state[\'n\'] > COREUI_SITE_ICON_PER_WINDOW) coreui_site_icon_reply(429)'), 'too many fetches are refused');
  check(str_contains($endpoint, 'if ($slot === false) coreui_site_icon_reply(503)'), 'a busy server answers without waiting long');
  $release = strrpos($endpoint, 'coreui_site_icon_slot_release($slot)');
  check($release !== false && $release > $fetch && $release < strrpos($endpoint, 'coreui_site_icon_reply(200'), 'the slot is released before the answer');
  foreach (['X-Content-Type-Options: nosniff', "Content-Security-Policy: default-src 'none'; sandbox", 'Cross-Origin-Resource-Policy: same-origin',
            'Referrer-Policy: no-referrer', "'private, max-age=' . \$maxAge : 'no-store'"] as $header) {
    check(str_contains($endpoint, $header), 'endpoint header: ' . $header);
  }
  check(str_contains($endpoint, "header('Content-Type: ' . \$icon['type'])"), 'the type comes from the checked bytes, not from the website');
  check(str_contains($endpoint, "header_remove('Expires');") && str_contains($endpoint, "header_remove('Pragma');"), 'the no-cache headers of the session do not reach the icon');
  $timeline = (string)file_get_contents($root . '/js/coreui-work-events.js');
  check(str_contains($timeline, "return './api/site_icon.php?host=' + encodeURIComponent(url.hostname);"), 'the timeline asks the CoreAI server');
  check(substr_count($timeline, '.src = siteIconURL(url);') === 2, 'both timeline icons use the server');
  check(!str_contains($timeline, 'favicon.ico') && !str_contains($timeline, ".origin + '/"), 'the timeline loads nothing from the websites themselves');
  foreach (['config/nginx.conf.template', 'config/runtime/nginx.conf.template'] as $template) {
    check(preg_match('#location ~ \^/api/\(\?:[a-z_|]*\bsite_icon\b#', (string)file_get_contents($root . '/' . $template)) === 1, $template . ' allows the endpoint');
  }
} catch (Throwable $e) {
  if (is_resource($server)) { proc_terminate($server); proc_close($server); }
  rmtree($work);
  fwrite(STDERR, 'FAIL: ' . $e->getMessage() . "\n");
  exit(1);
}
proc_terminate($server);
proc_close($server);
rmtree($work);
echo "CoreAI site icons: the server fetches them from public HTTPS addresses only, caches them within limits, and the timeline never loads them from the websites ($checks checks) OK\n";
