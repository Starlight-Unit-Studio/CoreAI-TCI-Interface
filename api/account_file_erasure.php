<?php
declare(strict_types=1);

/** Durable intent only. No filesystem mutation, subprocess or runtime DDL. */
function coreui_account_file_erasure_ready(PDO $pdo): bool {
  try { $pdo->query('SELECT id,subject_id,manifest_json,attempts,next_attempt_ts,last_error FROM stu_account_file_erasures LIMIT 0'); return true; }
  catch (Throwable $e) { return false; }
}

/** Aggregate diagnostics only; never expose storage references in operator output. */
function coreui_account_file_erasure_failure_count(PDO $pdo): int {
  return (int)$pdo->query('SELECT COUNT(*) FROM stu_account_file_erasures WHERE last_error IS NOT NULL')->fetchColumn();
}

function coreui_account_file_erasure_manifest(int $uid, array $files): array {
  if ($uid <= 0) throw new InvalidArgumentException('invalid_user');
  $entries = [];
  $add = static function (string $space, string $path) use (&$entries): void {
    if ($path === '' || str_contains($path,'\\') || preg_match('~[\x00-\x1F\x7F]~',$path)) throw new RuntimeException('account_file_reference_invalid');
    foreach (explode('/',$path) as $part) if ($part === '' || $part === '.' || $part === '..') throw new RuntimeException('account_file_reference_invalid');
    $entries[$space . ':' . $path] = ['space'=>$space,'path'=>$path];
  };
  $named = static function (string $space, array $names) use ($add): void {
    foreach ($names as $name) {
      $name = (string)$name;
      if (basename($name) !== $name) throw new RuntimeException('account_file_reference_invalid');
      $add($space,$name);
    }
  };
  foreach ($files['artifact_keys'] ?? [] as $key) {
    if (!coreui_console_artifact_storage_key_valid((string)$key)) throw new RuntimeException('account_file_reference_invalid');
    $add('artifacts',(string)$key);
  }
  foreach ($files['media_paths'] ?? [] as $path) {
    $path = (string)$path;
    $found = false;
    foreach (['var/console_media/images/'=>['images',''], 'var/console_media/'=>['media',''],
        'assets/chat_media/'=>['chat',''], 'uploads/ember_browse/'=>['browse','']] as $prefix=>$target) {
      if (!str_starts_with($path,$prefix)) continue;
      $leaf = substr($path,strlen($prefix));
      if (basename($leaf) !== $leaf) throw new RuntimeException('account_file_reference_invalid');
      $add($target[0],$leaf);
      if ($target[0] === 'images' && preg_match('~^([a-f0-9]{32})\.png$~D',$leaf,$m)) $add('images',$m[1].'.json');
      $found = true; break;
    }
    if (!$found) throw new RuntimeException('account_file_reference_invalid');
  }
  $named('knowledge',$files['knowledge_files'] ?? []);
  $named('profile',$files['profile_files'] ?? []);
  foreach ($files['profile_files'] ?? [] as $name) {
    $uuid = coreui_profile_media_uuid((string)$name);
    if ($uuid !== null) foreach (['.source.jpg','.source.png','.crop.json'] as $suffix) $add('profile',$uuid.$suffix);
  }
  foreach ($files['photo_paths'] ?? [] as $path) {
    if (!preg_match('~^assets/profile_photos/(pending|approved)/([^/]+)$~D',(string)$path,$m)) throw new RuntimeException('account_file_reference_invalid');
    $add('photo_'.$m[1],$m[2]);
  }
  $add('archives',(string)$uid);
  $add('voice',(string)$uid);
  return ['version'=>1,'entries'=>array_values($entries)];
}

function coreui_account_file_erasure_request(PDO $pdo, int $uid, array $files): string {
  if (!$pdo->inTransaction()) throw new LogicException('delete_transaction_required');
  if (!coreui_account_file_erasure_ready($pdo)) throw new RuntimeException('account_file_erasure_migration_required');
  $manifest = coreui_account_file_erasure_manifest($uid,$files);
  $id = bin2hex(random_bytes(16));
  $st = $pdo->prepare('INSERT INTO stu_account_file_erasures (id,subject_id,manifest_json) VALUES (?,?,?)');
  $st->execute([$id,$uid,json_encode($manifest,JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)]);
  return $id;
}
