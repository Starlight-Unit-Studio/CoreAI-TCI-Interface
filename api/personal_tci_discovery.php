<?php
declare(strict_types=1);

/** Fixed public themes. Only these server-defined strings can ever leave the
 * installation in an automatic search. Private context is classified locally. */
const COREUI_TCI_PUBLIC_TOPICS = [
  'ai'=>'AI model releases open source artificial intelligence research news',
  'github'=>'GitHub developer platform API changes release notes news',
  'mcp'=>'Model Context Protocol MCP tools and specification releases news',
  'api'=>'AI developer APIs provider model releases deprecations news',
  'software'=>'software engineering programming frameworks developer tools releases news',
  'security'=>'software security advisories patches cybersecurity news',
  'linux'=>'Linux open source operating system server infrastructure release news',
  'games'=>'video game development engines and game industry releases news',
  'science'=>'science research discoveries astronomy space exploration news',
  'books'=>'writing publishing literature book industry news',
  'film'=>'film television visual effects animation releases news',
  'music'=>'music production sound design technology news',
  'art'=>'digital art design creative software news',
  'transport'=>'public transportation rail mobility technology news',
  'sports'=>'sports events and results news',
  'environment'=>'climate environment renewable energy research news',
  'business'=>'business economics entrepreneurship technology industry news',
  'education'=>'education learning research technology news',
  'world'=>'international public affairs latest news',
];

/** No arbitrary generated text or personal identifiers may become a query. */
function coreui_tci_discovery_plan(string $raw): ?array {
  $raw=trim($raw);
  if (preg_match('~^```(?:json)?[ \t]*\R(.*?)\R?```$~isD',$raw,$m)===1) $raw=trim($m[1]);
  $d=json_decode($raw,true);
  if (!is_array($d) || count($d)!==1 || !is_string($d['topic']??null)) return null;
  $topic=$d['topic'];
  if ($topic==='none') return ['tool'=>'none','goal'=>'','query'=>'','topic'=>'none'];
  if (!isset(COREUI_TCI_PUBLIC_TOPICS[$topic])) return null;
  return ['tool'=>'web','goal'=>COREUI_TCI_PUBLIC_TOPICS[$topic],'query'=>COREUI_TCI_PUBLIC_TOPICS[$topic],'topic'=>$topic];
}

function coreui_tci_discovery_context(PDO $pdo,array $job,bool $lock=false): ?array {
  $uid=(int)$job['user_id']; $tid=(string)$job['tci_id']; $sid=(string)$job['session_id'];
  $tci=coreui_tci_for_user($pdo,$uid);
  if (!$tci || $tci['id']!==$tid || $tci['chat_session_id']!==$sid) return null;
  $suffix=$lock?' FOR UPDATE':'';
  $q=$pdo->prepare("SELECT u.message FROM stu_chat_messages m JOIN stu_chat_messages u ON u.id=m.reply_to_id AND u.user_id=m.user_id AND u.session_id=m.session_id AND u.channel='console' AND u.deleted_at IS NULL AND u.character_id<>m.character_id WHERE m.user_id=? AND m.session_id=? AND m.character_id=? AND m.channel='console' AND m.deleted_at IS NULL ORDER BY m.id DESC LIMIT 12".$suffix);
  $q->execute([$uid,$sid,$tid]); $messages=$q->fetchAll(PDO::FETCH_COLUMN);
  $q=$pdo->prepare("SELECT fact FROM ember_memories WHERE user_id=? AND ((scope='character' AND character_id=?) OR (scope='user' AND ?=1)) ORDER BY updated_at DESC,id DESC LIMIT 20".$suffix);
  $q->execute([$uid,$tid,$tci['read_account_memories']?1:0]); $memories=$q->fetchAll(PDO::FETCH_COLUMN);
  $goals=coreui_tci_discovery_goals($pdo,$uid,$tid,$lock);
  // Size bounds before the local Core. No global memory, other chat, or other account.
  $bounded=static fn(array $rows):string=>implode("\n",array_map(static fn($v)=>mb_substr((string)$v,0,500,'UTF-8'),$rows));
  return ['messages'=>$bounded($messages),'memories'=>$bounded($memories),'goals'=>$goals];
}

function coreui_tci_discovery_goals(PDO $pdo,int $uid,string $tid,bool $lock=false): string {
  $q=$pdo->prepare('SELECT title,note FROM stu_personal_tci_goals WHERE user_id=? AND tci_id=? AND completed=0 ORDER BY id DESC LIMIT 12'.($lock?' FOR UPDATE':''));
  $q->execute([$uid,$tid]);
  return implode("\n",array_map(static fn($r)=>mb_substr($r['title'].' : '.$r['note'],0,500,'UTF-8'),$q->fetchAll(PDO::FETCH_ASSOC)));
}
