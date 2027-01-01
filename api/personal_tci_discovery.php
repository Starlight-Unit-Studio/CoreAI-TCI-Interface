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


/** News research shares the same evidence gate as the feed, even when an
 * earlier manual task has no repeat interval. Other tasks keep their format. */
function coreui_tci_news_task(array $job): bool {
  if (($job['origin']??'')==='feed') return true;
  if (($job['origin']??'')!=='manual') return false;
  $goal=(string)($job['goal']??'');
  if (str_starts_with($goal,'Feed-Thema: ')) return true;
  if (preg_match('/\b(?:news|nachrichten|neuigkeiten|schlagzeilen|newsfeed)\b/iu',$goal)!==1) return false;
  return in_array((int)($job['repeat_minutes']??0),[60,1440],true)
    || preg_match('/aktuell|neueste|heutig|recherch|such|im netz|internet|current|latest|search|check|monitor/iu',$goal)===1;
}

/** Article-like search evidence, never a portal homepage or navigation page.
 * A search snippet is not the full article. Unknown dates remain unknown. */
function coreui_tci_news_candidates(array $rows,?string $today=null): array {
  $now=strtotime(($today??gmdate('Y-m-d')).'T00:00:00Z');
  $out=[];
  foreach ($rows as $row) {
    if (!is_array($row)) continue;
    $url=$row['url']??null; $title=$row['title']??null; $content=$row['content']??null;
    if (!is_string($url) || !is_string($title) || !is_string($content)
        || mb_strlen($url,'UTF-8')>1800 || !filter_var($url,FILTER_VALIDATE_URL)
        || !preg_match('~^https?://[^\s]+$~iD',$url)) continue;
    $parts=parse_url($url);
    if (!is_array($parts) || isset($parts['user']) || isset($parts['pass'])) continue;
    $host=strtolower((string)($parts['host']??''));
    if ($host==='wikipedia.org' || str_ends_with($host,'.wikipedia.org')) continue;
    $path=trim(rawurldecode((string)($parts['path']??'')),'/');
    $slug=basename($path);
    if ($path==='' || mb_strlen($slug,'UTF-8')<8
        || preg_match('~^(?:index(?:\.[a-z]+)?|home|news|latest|aktuell(?:es)?|nachrichten|politik|wirtschaft|sport|kultur|international|panorama|science|technology|technik|digital|wissen|world|business|entertainment|articles|overview|startseite|blog|releases|changelog|category|archive|archiv|feed|rss)(?:\.[a-z]+)?$~iD',$slug)
        || (preg_match('~(?:^|/)tag/~i',$path) && !str_contains($path,'/releases/tag/'))
        || preg_match('~(?:^|/)(?:category|categories|tags|rubrik|author|search|suche|archive|archiv|page|pagination)(?:/|$)~i',$path)) continue;
    $title=trim($title); $content=trim($content);
    if (mb_strlen($title,'UTF-8')<20 || mb_strlen($content,'UTF-8')<65
        || preg_match('~^(?:aktuelle\s+)?(?:nachrichten|news|schlagzeilen|startseite|homepage|latest news)\s*(?:$|[-|:–])~iu',$title)) continue;
    $date=is_string($row['date']??null)?$row['date']:'';
    if ($date!=='') {
      $ts=preg_match('/^\d{4}-\d{2}-\d{2}$/D',$date)?strtotime($date.'T00:00:00Z'):false;
      if ($ts===false || gmdate('Y-m-d',$ts)!==$date || $ts<$now-30*86400 || $ts>$now+86400) continue;
    }
    $out[]=['title'=>mb_substr($title,0,200,'UTF-8'),'url'=>$url,'content'=>mb_substr($content,0,1200,'UTF-8'),'date'=>$date];
  }
  return $out;
}

/** Accept only source-bound, substantive summaries, never a free-form chat
 * answer. Render the headline, source and date from the actual evidence. */
function coreui_tci_news_report(string $raw,array $rows): ?array {
  $raw=trim($raw);
  if (preg_match('~^```(?:json)?[ \t]*\R(.*?)\R?```$~isD',$raw,$m)===1) $raw=trim($m[1]);
  $d=json_decode($raw,true);
  if (!is_array($d) || count($d)!==1 || !is_array($d['items']??null) || !array_is_list($d['items']) || count($d['items'])>3) return null;
  $used=[]; $urls=[]; $blocks=[];
  foreach ($d['items'] as $item) {
    if (!is_array($item) || count($item)!==2 || !is_int($item['source']??null) || !is_string($item['summary']??null)) return null;
    $n=$item['source']; $row=$rows[$n-1]??null;
    if ($n<1 || !is_array($row) || isset($used[$n])) return null;
    $summary=trim($item['summary']);
    if (mb_strlen($summary,'UTF-8')<40 || mb_strlen($summary,'UTF-8')>1200
        || preg_match('~https?://|www\.|\?|\[[^\]]+\]|<[^>]+>|\b(?:sag mir|nenne mir|welches thema|welche region|wenn du möchtest|sobald du|frage mich|soll ich|möchtest du|kann ich dir|nachrichtenportale|nachrichtenportal)\b~iu',$summary)) return null;
    $used[$n]=true; $urls[]=$row['url'];
    $blocks[]=$row['title']."\n".$summary."\n".($row['date']!==''?'Veröffentlicht: '.$row['date']:'Veröffentlichungsdatum nicht verfügbar.')."\n".$row['url'];
  }
  return ['text'=>$blocks?implode("\n\n",$blocks)."\n\nZusammenfassung anhand der verfügbaren Suchtreffer.":'','urls'=>$urls];
}
