<?php
declare(strict_types=1);
require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/site_icon_store.php';

// -----------------------------------------------------------------------------
// CoreAI 0.9.10 (#452): the icon of a website in the work timeline.
//
//   GET api/site_icon.php?host=<host name>
//
// The visitor's browser loads the icon from here instead of from the website,
// so the websites Mara visits or finds never see the visitor's address. What
// the server fetches and keeps is described in api/site_icon_store.php and
// docs/DEVICE_STORAGE.md. Any failure answers without an image; the timeline
// then keeps the first letter of the host.
// -----------------------------------------------------------------------------

function coreui_site_icon_reply(int $status, ?array $icon = null, int $maxAge = 0): void {
  http_response_code($status);
  // The session start sent "no cache" headers; the icon is meant to stay in the browser cache.
  header_remove('Expires');
  header_remove('Pragma');
  header('X-Content-Type-Options: nosniff');
  header("Content-Security-Policy: default-src 'none'; sandbox");
  header('Cross-Origin-Resource-Policy: same-origin');
  header('Referrer-Policy: no-referrer');
  header('Cache-Control: ' . ($maxAge > 0 ? 'private, max-age=' . $maxAge : 'no-store'));
  if ($icon !== null) {
    header('Content-Type: ' . $icon['type']);
    header('Content-Length: ' . strlen($icon['body']));
    echo $icon['body'];
  } else {
    header('Content-Type: text/plain; charset=utf-8');
  }
  exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') coreui_site_icon_reply(405);
$uid = stu_require_user_id();
$host = coreui_site_icon_host((string)($_GET['host'] ?? ''));
if ($host === null) coreui_site_icon_reply(400);
// The fetch can take seconds; the visitor's other requests must not wait for the session lock.
if (session_status() === PHP_SESSION_ACTIVE) session_write_close();

$cached = coreui_site_icon_cache_get($host);
if ($cached === false) coreui_site_icon_reply(404, null, COREUI_SITE_ICON_MISS_TTL);
if (is_array($cached)) coreui_site_icon_reply(200, $cached, COREUI_SITE_ICON_HIT_TTL);

// Only real fetches count against the account, answers from the cache do not.
try {
  require_once __DIR__ . '/abuse_guard.php';
  $pdo = stu_pdo();
  $state = coreui_abuse_count($pdo, coreui_abuse_key($pdo, 'site_icon', (string)$uid), COREUI_SITE_ICON_WINDOW);
  if ($state['n'] > COREUI_SITE_ICON_PER_WINDOW) coreui_site_icon_reply(429);
} catch (Throwable $e) {
  // Without the counter table the fetch slots below still bound the load.
}

$slot = coreui_site_icon_slot();
if ($slot === false) coreui_site_icon_reply(503);
// Another request may have fetched the same host while this one waited for its slot.
$icon = coreui_site_icon_cache_get($host);
if ($icon === null) {
  try {
    $icon = coreui_site_icon_fetch($host);
    coreui_site_icon_cache_put($host, $icon);
  } catch (Throwable $e) {
    $icon = null;
  }
}
// exit() skips finally blocks, so the slot is given back before any answer.
coreui_site_icon_slot_release($slot);
if (!is_array($icon)) coreui_site_icon_reply(404, null, COREUI_SITE_ICON_MISS_TTL);
coreui_site_icon_reply(200, $icon, COREUI_SITE_ICON_HIT_TTL);
