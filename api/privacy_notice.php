<?php
declare(strict_types=1);
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/privacy_notice_view.php';
require_once __DIR__ . '/legal_notice_store.php';

// Public, read-only and independent of sessions, user records or provider secrets.
header('Content-Type: text/html; charset=UTF-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; base-uri 'none'; frame-ancestors 'none'; form-action 'none'");
$method = $_SERVER['REQUEST_METHOD'] ?? '';
if ($method !== 'GET' && $method !== 'HEAD') {
  http_response_code(405);
  header('Allow: GET, HEAD');
  exit;
}
$lang = coreui_privacy_notice_language($_GET['lang'] ?? null);
$kind = ($_GET['document'] ?? '') === 'imprint' ? 'imprint' : 'privacy';
try { $state=coreui_legal_notice_load();$notice=$state['texts'][$kind][$lang]; }
catch(Throwable $e) { http_response_code(503);$notice=$lang==='en' ? 'The operator notices are temporarily unavailable.' : 'Die Betreibertexte sind vorübergehend nicht verfügbar.'; }
if ($method === 'GET') echo $kind==='imprint'
  ? coreui_imprint_notice_render($lang,$notice) : coreui_privacy_notice_render($lang,$notice);
