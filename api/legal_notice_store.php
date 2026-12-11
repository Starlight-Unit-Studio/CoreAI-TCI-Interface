<?php
declare(strict_types=1);

const COREUI_LEGAL_TEXT_MAX_BYTES = 262144;

/** This store contains intentionally public text only, never provider configuration or keys. */
function coreui_legal_notice_directory(): string { return dirname(__DIR__).'/var/legal_notices'; }
function coreui_legal_notice_empty(): array { return ['privacy'=>['de'=>'','en'=>''],'imprint'=>['de'=>'','en'=>'']]; }
function coreui_legal_notice_texts(mixed $input): array {
  if (!is_array($input) || count($input)!==2 || array_diff(array_keys($input),['privacy','imprint'])) throw new RuntimeException('invalid_legal_notice');
  $out=coreui_legal_notice_empty();
  foreach($out as $kind=>$languages) {
    if (!is_array($input[$kind]) || count($input[$kind])!==2 || array_diff(array_keys($input[$kind]),['de','en'])) throw new RuntimeException('invalid_legal_notice');
    foreach($languages as $lang=>$_) {
      $text=$input[$kind][$lang];
      if(!is_string($text) || strlen($text)>COREUI_LEGAL_TEXT_MAX_BYTES || !preg_match('//u',$text)
          || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/',$text)) throw new RuntimeException('invalid_legal_notice');
      $out[$kind][$lang]=trim($text);
    }
  }
  return $out;
}
function coreui_legal_notice_safe_directory(string $dir,bool $create=false): void {
  if (is_link(dirname($dir)) || is_link($dir)) throw new RuntimeException('legal_notice_unavailable');
  if (!is_dir($dir) && $create && !@mkdir($dir,0750,true) && !is_dir($dir)) throw new RuntimeException('legal_notice_unavailable');
  if (is_dir($dir) && (!is_readable($dir) || !is_executable($dir))) throw new RuntimeException('legal_notice_unavailable');
  if (file_exists($dir) && !is_dir($dir)) throw new RuntimeException('legal_notice_unavailable');
}
function coreui_legal_notice_state(array $texts,string $source,?int $updated): array {
  $state=['texts'=>$texts,'source'=>$source,'updated_at'=>$updated];
  $state['revision']=hash('sha256',json_encode($state,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES));
  return $state;
}
function coreui_legal_notice_load(?string $directory=null): array {
  $dir=$directory ?? coreui_legal_notice_directory();
  coreui_legal_notice_safe_directory($dir);
  $file=$dir.'/published.json';
  if (is_link($file)) throw new RuntimeException('legal_notice_unavailable');
  $info=@lstat($file);
  if($info!==false && (($info['mode'] & 0170000)!==0100000 || $info['nlink']!==1)) throw new RuntimeException('legal_notice_unavailable');
  if (!is_file($file)) {
    if(file_exists($file)) throw new RuntimeException('legal_notice_unavailable');
    $texts=coreui_legal_notice_empty();
    foreach($texts as $kind=>$languages) foreach($languages as $lang=>$_) {
      $key=($kind==='privacy' ? 'STU_PRIVACY_NOTICE_' : 'STU_IMPRINT_NOTICE_').strtoupper($lang);
      if(defined($key) && is_string(constant($key))) $texts[$kind][$lang]=constant($key);
    }
    return coreui_legal_notice_state($texts,'configuration',null);
  }
  $bytes=@filesize($file);
  if($bytes===false || $bytes>8*COREUI_LEGAL_TEXT_MAX_BYTES+4096) throw new RuntimeException('legal_notice_unavailable');
  $raw=@file_get_contents($file);
  $data=is_string($raw) ? json_decode($raw,true) : null;
  if(!is_array($data) || ($data['version'] ?? null)!==1 || !is_int($data['updated_at'] ?? null)) throw new RuntimeException('legal_notice_unavailable');
  try {$texts=coreui_legal_notice_texts($data['texts'] ?? null);}
  catch(Throwable $e) {throw new RuntimeException('legal_notice_unavailable');}
  return coreui_legal_notice_state($texts,'published',$data['updated_at']);
}
function coreui_legal_notice_publish(int $uid,int $level,mixed $texts,mixed $confirm,mixed $revision,?string $directory=null): array {
  if($uid<=0 || $level!==0) throw new RuntimeException('owner_only');
  if($confirm!=='publish') throw new RuntimeException('legal_notice_confirmation_required');
  $texts=coreui_legal_notice_texts($texts);
  if(!is_string($revision) || !preg_match('/^[a-f0-9]{64}$/D',$revision)) throw new RuntimeException('legal_notice_changed');
  $dir=$directory ?? coreui_legal_notice_directory();
  coreui_legal_notice_safe_directory($dir,true);
  $file=$dir.'/published.json';$lockPath=$dir.'/publish.lock';
  if(is_link($file) || is_link($lockPath)) throw new RuntimeException('legal_notice_unavailable');
  $lock=@fopen($lockPath,'c+b');
  if($lock===false) throw new RuntimeException('legal_notice_unavailable');
  $temp=null;
  try {
    if(!flock($lock,LOCK_EX)) throw new RuntimeException('legal_notice_unavailable');
    $current=coreui_legal_notice_load($dir);
    if(!hash_equals($current['revision'],$revision)) throw new RuntimeException('legal_notice_changed');
    $data=['version'=>1,'updated_at'=>time(),'texts'=>$texts];
    // JSON escaping can expand control characters; validate encoded size before touching publication.
    $json=json_encode($data,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_PRETTY_PRINT);
    if(strlen($json)>8*COREUI_LEGAL_TEXT_MAX_BYTES+4096) throw new RuntimeException('invalid_legal_notice');
    $temp=@tempnam($dir,'.publish-');
    if($temp===false || dirname($temp)!==realpath($dir) || @file_put_contents($temp,$json)!==strlen($json)
        || !@chmod($temp,0640) || !@rename($temp,$file)) throw new RuntimeException('legal_notice_unavailable');
    $temp=null;
    return coreui_legal_notice_state($texts,'published',$data['updated_at']);
  } finally {
    if(is_string($temp) && is_file($temp)) @unlink($temp);
    flock($lock,LOCK_UN);fclose($lock);
  }
}
