<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') exit(1);
require_once __DIR__.'/../api/content_origin_text.php';
function origin_text_test(bool $ok,string $why): void {
  if (!$ok) throw new RuntimeException('Content origin text FAIL: '.$why);
}
$pdo=new PDO('sqlite::memory:');$pdo->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);
$pdo->exec('CREATE TABLE stu_chat_messages(id INTEGER,user_id INTEGER,session_id TEXT,channel TEXT,character_id TEXT,message TEXT,deleted_at TEXT,alliance_id INTEGER)');
$pdo->exec('CREATE TABLE stu_console_sessions(id TEXT,user_id INTEGER,locked_at TEXT)');
$pdo->exec("INSERT INTO stu_console_sessions VALUES('own',7,NULL),('foreign',8,NULL)");
$text=str_repeat("This exact paragraph is a controlled synthetic test fixture.\n",4);
$insert=$pdo->prepare("INSERT INTO stu_chat_messages VALUES(?,?,?,'console',?,?,NULL,NULL)");
$insert->execute([1,8,'foreign','ember',$text]);
$insert->execute([2,7,'own','rick',$text]);
origin_text_test(coreui_content_origin_match_text($pdo,7,$text)===null,'foreign and user messages cannot establish an assistant match');
$insert->execute([3,7,'own','ember',$text]);
$found=coreui_content_origin_match_text($pdo,7,$text);
origin_text_test(($found['status'] ?? '')==='matched_prior_reply' && empty($found['valid']) && empty($found['marked']),'a history match is not a signature or authorship claim');
origin_text_test(coreui_content_origin_match_text($pdo,7,str_replace("\n","\r\n",$text))!==null,'line-ending conversions preserve exact prose evidence');
origin_text_test(coreui_content_origin_match_text($pdo,7,str_replace('paragraph','other text',$text))===null,'changed prose is not falsely authenticated');
origin_text_test(coreui_content_origin_match_text($pdo,7,'Hello')===null,'short common text is not classified');
$pdo->exec("UPDATE stu_console_sessions SET locked_at='2026-12-07' WHERE id='own'");
origin_text_test(coreui_content_origin_match_text($pdo,7,$text)===null,'locked history is excluded');
$pdo->exec("UPDATE stu_console_sessions SET locked_at=NULL WHERE id='own'");
$pdo->exec("UPDATE stu_chat_messages SET deleted_at='2026-12-07' WHERE id=3");
origin_text_test(coreui_content_origin_match_text($pdo,7,$text)===null,'deleted replies are excluded');
$pdo->exec('DROP TABLE stu_console_sessions');
origin_text_test(coreui_content_origin_match_text($pdo,7,$text)===null,'missing access schema fails closed');
echo "Content origin text: exact reply matching, user and account isolation, locks, deletion and no authorship claims verified.\n";
