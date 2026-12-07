<?php
declare(strict_types=1);
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/privacy_notice_view.php';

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
$key = $lang === 'en' ? 'STU_PRIVACY_NOTICE_EN' : 'STU_PRIVACY_NOTICE_DE';
$notice = defined($key) ? constant($key) : '';
if ($method === 'GET') echo coreui_privacy_notice_render($lang, is_string($notice) ? $notice : '');
