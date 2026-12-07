<?php
declare(strict_types=1);
require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/content_origin.php';
require_once __DIR__ . '/content_origin_images.php';
require_once __DIR__ . '/content_origin_text.php';
header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');
$uid = (int)stu_require_user_id();
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if ($method === 'GET') stu_json(['ok'=>true,'csrf_token'=>stu_csrf_token()]);
if ($method !== 'POST') stu_json(['ok'=>false,'error'=>'method_not_allowed'],405);
stu_require_csrf();
$rate = $_SESSION['content_origin_rate'] ?? ['start'=>time(),'count'=>0];
if (time()-(int)$rate['start'] > 600) $rate=['start'=>time(),'count'=>0];
$rate['count']++;
$_SESSION['content_origin_rate']=$rate;
if ($rate['count'] > 20) stu_json(['ok'=>false,'error'=>'rate_limited'],429);
$file = $_FILES['file'] ?? null;
if (!is_array($file) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK
    || !is_uploaded_file((string)($file['tmp_name'] ?? '')) || (int)($file['size'] ?? 0) > 25*1024*1024) {
  stu_json(['ok'=>false,'error'=>'invalid_file'],400);
}
$suffix = '.' . strtolower(pathinfo((string)($file['name'] ?? ''),PATHINFO_EXTENSION));
if (!in_array($suffix,['.png','.jpg','.jpeg','.webp','.wav','.mp3','.mp4','.pdf','.flac','.svg','.md','.txt','.docx'],true)) {
  stu_json(['ok'=>false,'error'=>'origin_format_unsupported'],415);
}
$data = file_get_contents($file['tmp_name']);
session_write_close();
$result = is_string($data) ? coreui_content_origin_run($data,$suffix,'verify') : null;
if ($result === null) stu_json(['ok'=>false,'error'=>'content_origin_unavailable'],503);
if (empty($result['valid']) && in_array($suffix,['.png','.jpg','.jpeg','.webp'],true)) {
  $match=coreui_content_origin_match_image(stu_pdo(),$uid,$data);
  if ($match !== null) $result=$match;
}
if (empty($result['valid']) && in_array($suffix,['.md','.txt'],true)) {
  $match=coreui_content_origin_match_text(stu_pdo(),$uid,$data);
  if ($match!==null) $result=$match;
}
stu_json(['ok'=>true,'result'=>$result]);
