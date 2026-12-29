<?php
declare(strict_types=1);

/** Supplemental logging evidence for exact copied prose; never an AI-text classifier. */
function coreui_content_origin_text_hash(string $text): ?string {
  if (strlen($text)<80 || strlen($text)>1024*1024 || preg_match('//u',$text)!==1) return null;
  return hash('sha256','coreai-text-v1:'.rtrim(str_replace("\r\n","\n",$text),"\r\n"));
}

function coreui_content_origin_match_text(PDO $pdo,int $uid,string $text): ?array {
  $hash=coreui_content_origin_text_hash($text);
  if ($uid<=0 || $hash===null) return null;
  $assistant=defined('STU_EMBER_CHARACTER_ID') && trim((string)STU_EMBER_CHARACTER_ID)!==''
    ? strtolower(trim((string)STU_EMBER_CHARACTER_ID)) : 'ember';
  try {
    $st=$pdo->prepare("SELECT msg.message FROM stu_chat_messages msg
      JOIN stu_console_sessions ses ON ses.id=msg.session_id AND ses.user_id=msg.user_id
      WHERE msg.user_id=? AND msg.channel='console' AND (LOWER(msg.character_id)=? OR LOWER(msg.character_id) LIKE 'tci!_%' ESCAPE '!')
      AND msg.deleted_at IS NULL AND msg.alliance_id IS NULL AND ses.locked_at IS NULL
      ORDER BY msg.id DESC LIMIT 1000");
    $st->execute([$uid,$assistant]);
    foreach ($st as $row) {
      $known=coreui_content_origin_text_hash((string)$row['message']);
      if ($known!==null && hash_equals($hash,$known)) return ['marked'=>false,'valid'=>false,
        'status'=>'matched_prior_reply','method'=>'owned exact reply fingerprint',
        'recorded_assistant_reply'=>true,'sha256'=>hash('sha256',$text)];
    }
  } catch (Throwable $e) { return null; }
  return null;
}
