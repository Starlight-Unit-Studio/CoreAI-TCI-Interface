<?php
declare(strict_types=1);
require_once __DIR__ . '/content_origin.php';

/** Only verified current-turn uploads enter the signing subprocess; their names never enter claims. */
function coreui_content_origin_image_inputs(PDO $pdo, int $uid, array $references, ?string $projectRoot = null): array {
  $root=realpath($projectRoot ?? dirname(__DIR__));
  if ($root === false) throw new RuntimeException('reference_unavailable');
  $inputs=[];
  foreach ($references as $token) {
    if (!is_string($token) || !preg_match('~^upload:([a-f0-9]{32}\.(png|jpg|webp|gif))$~D',$token,$m)) {
      throw new RuntimeException('reference_unavailable');
    }
    $q=$pdo->prepare("SELECT uuid,rel_path FROM stu_console_media WHERE user_id=? AND kind='image' AND stored_name=? LIMIT 1");
    $q->execute([$uid,$m[1]]);$row=$q->fetch(PDO::FETCH_ASSOC);
    $expected='assets/chat_media/'.$m[1];$path=$root.'/'.$expected;
    if (!$row || $row['rel_path'] !== $expected || is_link($path) || !is_file($path)
        || realpath($path) !== $path) throw new RuntimeException('reference_unavailable');
    $inputs[]=['input'=>$path,'suffix'=>'.'.$m[2]];
  }
  return $inputs;
}

/** Exact decoded pixels, including alpha and dimensions; this is not a perceptual classifier. */
function coreui_content_origin_pixels(string $data): ?string {
  if (!function_exists('imagecreatefromstring')) return null;
  $size = @getimagesizefromstring($data);
  if (!$size || $size[0] < 1 || $size[1] < 1 || $size[0]*$size[1] > 1100000) return null;
  $image = @imagecreatefromstring($data);
  if ($image === false) return null;
  try {
    if (!imageistruecolor($image)) imagepalettetotruecolor($image);
    $hash = hash_init('sha256');
    hash_update($hash, 'coreai-pixels-v1:' . $size[0] . ':' . $size[1] . ':');
    for ($y=0;$y<$size[1];$y++) {
      $row = '';
      for ($x=0;$x<$size[0];$x++) $row .= pack('N', imagecolorat($image,$x,$y));
      hash_update($hash,$row);
    }
    return hash_final($hash);
  } finally { imagedestroy($image); }
}

/** Recover evidence only from this account's unlocked generated-image records. No global index. */
function coreui_content_origin_match_image(PDO $pdo, int $uid, string $data): ?array {
  if ($uid <= 0 || ($pixels=coreui_content_origin_pixels($data)) === null) return null;
  try {
    $query=$pdo->prepare("SELECT media.uuid,media.rel_path FROM stu_console_media media
      WHERE media.user_id=? AND media.kind='image' AND media.rel_path LIKE 'var/console_media/images/%'
      AND NOT EXISTS (SELECT 1 FROM stu_chat_messages msg JOIN stu_console_sessions ses
        ON ses.id=msg.session_id AND ses.user_id=msg.user_id
        WHERE msg.user_id=media.user_id AND msg.channel='console' AND ses.locked_at IS NOT NULL
        AND (msg.file_uuid=media.uuid OR EXISTS (SELECT 1 FROM stu_console_message_attachments att
          WHERE att.message_id=msg.id AND att.media_uuid=media.uuid))) LIMIT 1000");
    $query->execute([$uid]);
    $directory = defined('COREUI_IMAGE_DIR') ? (string)COREUI_IMAGE_DIR : dirname(__DIR__).'/var/console_media/images';
    foreach ($query as $row) {
      $uuid=(string)$row['uuid'];
      if (!preg_match('~^[a-f0-9]{32}$~D',$uuid) || $row['rel_path'] !== 'var/console_media/images/'.$uuid.'.png') continue;
      $file=$directory.'/'.$uuid.'.png';$metaFile=$directory.'/'.$uuid.'.json';
      if (is_link($file) || is_link($metaFile) || !is_file($file) || !is_file($metaFile)
          || filesize($file)>25*1024*1024 || filesize($metaFile)>65536) continue;
      $meta=json_decode((string)file_get_contents($metaFile),true);
      if (!is_array($meta) || !hash_equals($pixels,(string)($meta['pixels_sha256'] ?? ''))) continue;
      $original=file_get_contents($file);
      if (!is_string($original) || coreui_content_origin_pixels($original) !== $pixels) continue;
      $verified=coreui_content_origin_run($original,'.png','verify');
      if (empty($verified['valid'])) continue;
      return ['marked'=>false,'valid'=>false,'status'=>'matched_prior_output',
        'method'=>'owned exact pixel fingerprint and original C2PA', 'kind'=>$verified['kind'] ?? 'unknown',
        'publisher_trust'=>$verified['publisher_trust'] ?? 'unverified',
        'original_signature_valid'=>true,'sha256'=>hash('sha256',$data)];
    }
  } catch (Throwable $e) { return null; }
  return null;
}
