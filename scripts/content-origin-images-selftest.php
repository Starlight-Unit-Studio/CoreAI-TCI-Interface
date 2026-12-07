<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);
$work=sys_get_temp_dir().'/coreai-origin-images-'.bin2hex(random_bytes(6));
mkdir($work.'/images',0700,true);
mkdir($work.'/assets/chat_media',0700,true);
define('COREUI_IMAGE_DIR',$work.'/images');
putenv('COREUI_ORIGIN_IDENTITY_DIR='.$work.'/identity');
// Offline fixtures never use an operator's identity or timestamp service.
define('COREUI_ORIGIN_IDENTITY_DIR', $work . '/origin-identity');
putenv('COREUI_ORIGIN_IDENTITY_DIR=' . COREUI_ORIGIN_IDENTITY_DIR);
foreach (['COREUI_ORIGIN_KEY_FILE','COREUI_ORIGIN_CERT_FILE','COREUI_ORIGIN_TIMESTAMP_URL'] as $setting) putenv($setting);
require_once __DIR__.'/../api/content_origin_images.php';
function origin_image_test(bool $ok,string $reason): void {
  if (!$ok) throw new RuntimeException('Content origin image FAIL: '.$reason);
}
function origin_image_png(int $red=50): string {
  $image=imagecreatetruecolor(32,32);
  imagefill($image,0,0,imagecolorallocate($image,$red,100,150));
  ob_start();imagepng($image);$data=ob_get_clean();imagedestroy($image);
  return $data;
}
try {
  origin_image_test(extension_loaded('gd') && in_array('sqlite',PDO::getAvailableDrivers(),true),'GD and offline SQLite are required');
  $pdo=new PDO('sqlite::memory:');$pdo->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);
  $pdo->exec('CREATE TABLE stu_console_media(uuid TEXT,user_id INTEGER,kind TEXT,rel_path TEXT,stored_name TEXT)');
  $pdo->exec('CREATE TABLE stu_chat_messages(id INTEGER,user_id INTEGER,session_id TEXT,channel TEXT,file_uuid TEXT)');
  $pdo->exec('CREATE TABLE stu_console_sessions(id TEXT,user_id INTEGER,locked_at TEXT)');
  $pdo->exec('CREATE TABLE stu_console_message_attachments(message_id INTEGER,media_uuid TEXT)');
  $original=origin_image_png();$different=origin_image_png(80);
  $signed=coreui_content_origin_mark($original,'.png');
  origin_image_test(coreui_content_origin_pixels($original)===coreui_content_origin_pixels($signed),'signature leaves pixels unchanged');
  origin_image_test(coreui_content_origin_pixels($original)!==coreui_content_origin_pixels($different),'pixel changes have a different fingerprint');
  $uuid=bin2hex(random_bytes(16));$path='var/console_media/images/'.$uuid.'.png';
  file_put_contents($work.'/images/'.$uuid.'.png',$signed);
  file_put_contents($work.'/images/'.$uuid.'.json',json_encode(['pixels_sha256'=>coreui_content_origin_pixels($signed),'prompt'=>'PRIVATE_SENTINEL']));
  $insert=$pdo->prepare('INSERT INTO stu_console_media VALUES(?,?,?,?,?)');
  $insert->execute([$uuid,8,'image',$path,$uuid.'.png']);
  origin_image_test(coreui_content_origin_match_image($pdo,7,$original)===null,'foreign account cannot match the private index');
  $pdo->exec('UPDATE stu_console_media SET user_id=7');
  $match=coreui_content_origin_match_image($pdo,7,$original);
  origin_image_test(($match['status'] ?? '')==='matched_prior_output' && !empty($match['original_signature_valid']),'lossless metadata removal recovers prior output evidence');
  origin_image_test(empty($match['valid']) && empty($match['marked']),'matching pixels do not claim a signature on the submitted file');
  $public=json_encode($match);
  origin_image_test(!str_contains($public,$uuid) && !str_contains($public,'PRIVATE_SENTINEL') && !str_contains($public,$work),'recovery reveals no private identifiers or prompt');
  $pdo->exec("INSERT INTO stu_console_sessions VALUES('locked',7,'2026-12-07')");
  $pdo->prepare("INSERT INTO stu_chat_messages VALUES(1,7,'locked','console',?)")->execute([$uuid]);
  origin_image_test(coreui_content_origin_match_image($pdo,7,$original)===null,'locked legacy file references are excluded');
  $pdo->exec('UPDATE stu_chat_messages SET file_uuid=NULL');
  $pdo->prepare('INSERT INTO stu_console_message_attachments VALUES(1,?)')->execute([$uuid]);
  origin_image_test(coreui_content_origin_match_image($pdo,7,$original)===null,'locked normalized attachments are excluded');
  $pdo->exec('UPDATE stu_console_sessions SET locked_at=NULL');
  origin_image_test(coreui_content_origin_match_image($pdo,7,$original)!==null,'unlocked own output is available');
  file_put_contents($work.'/images/'.$uuid.'.png',$original);
  origin_image_test(coreui_content_origin_match_image($pdo,7,$original)===null,'an unsigned stored source cannot authenticate a recovery');
  file_put_contents($work.'/images/'.$uuid.'.png',$signed);
  file_put_contents($work.'/assets/chat_media/'.$uuid.'.png',$signed);
  $pdo->exec('DELETE FROM stu_console_media');
  $insert->execute([$uuid,7,'image','assets/chat_media/'.$uuid.'.png',$uuid.'.png']);
  $inputs=coreui_content_origin_image_inputs($pdo,7,['upload:'.$uuid.'.png'],$work);
  origin_image_test(count($inputs)===1 && $inputs[0]['input']===$work.'/assets/chat_media/'.$uuid.'.png','owned input resolves to its exact private source');
  $denied=false;
  try { coreui_content_origin_image_inputs($pdo,8,['upload:'.$uuid.'.png'],$work); } catch (RuntimeException $e) { $denied=true; }
  origin_image_test($denied,'foreign source credential access is refused');
  $denied=false;
  try { coreui_content_origin_image_inputs($pdo,7,['upload:../../identity.pem'],$work); } catch (RuntimeException $e) { $denied=true; }
  origin_image_test($denied,'source paths cannot be supplied by a caller');
  echo "Content origin images: exact pixels, stripped metadata recovery, ownership, locks, source credentials and privacy verified.\n";
} finally {
  $files=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($work,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);
  foreach ($files as $file) { if ($file->isDir() && !$file->isLink()) rmdir($file->getPathname()); else unlink($file->getPathname()); }
  rmdir($work);
}
