<?php
declare(strict_types=1);

/** Legacy fixed-query consent. Generated public queries require a separate
 * opt-in and are evaluated by the scoped initiative dispatcher. */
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
  $q=$pdo->prepare("SELECT fact FROM ember_memories WHERE user_id=? AND ((scope='character' AND character_id=?) OR (scope='user' AND ?=1)) ORDER BY updated_at DESC,id DESC LIMIT 100".$suffix);
  $q->execute([$uid,$tid,$tci['read_account_memories']?1:0]); $memories=$q->fetchAll(PDO::FETCH_COLUMN);
  $goals=coreui_tci_discovery_goals($pdo,$uid,$tid,$lock);
  // Size bounds before the local Core. No global memory, other chat, or other account.
  $bounded=static fn(array $rows):string=>mb_strcut(implode("\n",array_map('strval',$rows)),0,160000,'UTF-8');
  return ['messages'=>$bounded($messages),'memories'=>$bounded($memories),'goals'=>$goals,
    'feedback'=>json_encode(coreui_tci_result_feedback_context($pdo,$uid,$tid,$sid,$lock),JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE)];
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
function coreui_tci_news_candidates(array $rows,?string $today=null,bool $recentOnly=true): array {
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
    if ($recentOnly && ($host==='wikipedia.org' || str_ends_with($host,'.wikipedia.org'))) continue;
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
      if ($ts===false || gmdate('Y-m-d',$ts)!==$date || ($recentOnly && $ts<$now-30*86400) || $ts>$now+86400) continue;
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

/** Delivery windows use the account's IANA time zone, including DST and
 * overnight windows. Equal times mean all day; malformed data fails closed. */
function coreui_tci_proactive_window(array $prefs,?DateTimeImmutable $now=null): bool {
  $start=$prefs['start']??'00:00'; $end=$prefs['end']??'00:00';
  if (!is_string($start) || !is_string($end) || !preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/D',$start)
      || !preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/D',$end)) return false;
  try { $zone=new DateTimeZone((string)($prefs['timezone']??'UTC')); }
  catch (Throwable) { return false; }
  $time=($now??new DateTimeImmutable('now'))->setTimezone($zone)->format('H:i');
  return $start===$end || ($start<$end?($time>=$start && $time<$end):($time>=$start || $time<$end));
}

function coreui_tci_proactive_settings(PDO $pdo,int $uid,string $tid,bool $lock=false): array {
  $q=$pdo->prepare('SELECT proactive_enabled,proactive_public_web,proactive_start,proactive_end,proactive_timezone,proactive_taboos,initiative_threads_json FROM stu_personal_tci_background_prefs WHERE user_id=? AND tci_id=?'.($lock?' FOR UPDATE':''));
  $q->execute([$uid,$tid]); $r=$q->fetch(PDO::FETCH_ASSOC)?:[];
  return ['on'=>(int)($r['proactive_enabled']??0)===1,'public_web'=>(int)($r['proactive_public_web']??0)===1,'start'=>(string)($r['proactive_start']??'00:00'),
    'end'=>(string)($r['proactive_end']??'00:00'),'timezone'=>(string)($r['proactive_timezone']??'UTC'),
    'taboos'=>(string)($r['proactive_taboos']??''),'threads'=>(string)($r['initiative_threads_json']??'[]')];
}

/** Literal taboo phrases are a deterministic second gate in addition to the
 * local Core's interpretation. Never send the list itself to external tools. */
function coreui_tci_proactive_taboo(string $text,string $taboos): bool {
  foreach (preg_split('/\R/u',$taboos)?:[] as $phrase) {
    $phrase=trim($phrase);
    if ($phrase!=='' && mb_stripos($text,$phrase,0,'UTF-8')!==false) return true;
  }
  return false;
}

function coreui_tci_proactive_date(mixed $value): string {
  if (!is_string($value) || !preg_match('/^\d{4}-\d{2}-\d{2}$/D',$value)) return '';
  $d=DateTimeImmutable::createFromFormat('!Y-m-d',$value,new DateTimeZone('UTC'));
  return $d && $d->format('Y-m-d')===$value?$value:'';
}

function coreui_tci_proactive_due(string $date,string $evidence): string {
  if ($date==='') return '';
  $d=DateTimeImmutable::createFromFormat('!Y-m-d',$date,new DateTimeZone('UTC'));
  if (!$d) return '';
  return str_contains($evidence,$date) || str_contains($evidence,$d->format('d.m.Y')) || str_contains($evidence,$d->format('j.n.Y'))?$date:'';
}

/** Inspect recent private dialogue including corrections, previous outreach,
 * completed goals, and still-accessible evidence of older open threads.
 * All values are bounded and retained locally. A deleted source is not reused. */
function coreui_tci_proactive_context(PDO $pdo,array $job,array $prefs,bool $lock=false): array {
  $uid=(int)$job['user_id']; $tid=(string)$job['tci_id']; $sid=(string)$job['session_id'];
  $suffix=$lock?' FOR UPDATE':'';
  $q=$pdo->prepare("SELECT id,character_id,message,created_at FROM stu_chat_messages WHERE user_id=? AND session_id=? AND channel='console' AND deleted_at IS NULL ORDER BY id DESC LIMIT 100".$suffix);
  $q->execute([$uid,$sid]); $recent=array_reverse($q->fetchAll(PDO::FETCH_ASSOC));
  $dialogue=[]; $evidence=[]; $remaining=500000;
  foreach (array_reverse($recent) as $r) {
    if (strtolower((string)$r['character_id'])==='system') continue;
    $user=$r['character_id']!==$tid && (!function_exists('ember_mara_character_id') || $r['character_id']!==ember_mara_character_id()); $id=(int)$r['id']; $text=(string)$r['message'];
    if (strlen($text)>$remaining) { if ($dialogue) break; $text=mb_strcut($text,0,$remaining,'UTF-8'); }
    $remaining-=strlen($text);
    $dialogue[]=['id'=>$id,'speaker'=>$user?'operator':'tci','at'=>$r['created_at'],'text'=>$text];
    if ($user) $evidence[$id]=$text;
  }
  $dialogue=array_reverse($dialogue);
  $previous=json_decode($prefs['threads']??'[]',true);
  $threads=[]; $olderBudget=1000000;
  foreach (array_slice(is_array($previous)?$previous:[],0,72) as $t) {
    $id=(int)($t['source']??0);
    if ($id<=0) continue;
    if (!isset($evidence[$id])) {
      $q=$pdo->prepare("SELECT message FROM stu_chat_messages WHERE id=? AND user_id=? AND session_id=? AND channel='console' AND character_id<>? AND character_id<>'system' AND deleted_at IS NULL".$suffix);
      $q->execute([$id,$uid,$sid,$tid]); $msg=$q->fetchColumn();
      if ($msg===false) continue;
      if ($olderBudget<=0) continue;
      $evidence[$id]=mb_strcut((string)$msg,0,min(500000,$olderBudget),'UTF-8');
      $olderBudget-=strlen($evidence[$id]);
    }
    $threads[]=$t;
  }
  $q=$pdo->prepare('SELECT title,note,completed FROM stu_personal_tci_goals WHERE user_id=? AND tci_id=? ORDER BY updated_at DESC,id DESC LIMIT 12'.$suffix);
  $q->execute([$uid,$tid]); $goals=[];
  foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) $goals[]=['title'=>mb_substr($r['title'],0,200,'UTF-8'),'note'=>mb_substr($r['note'],0,300,'UTF-8'),'completed'=>(bool)$r['completed']];
  $q=$pdo->prepare("SELECT i.title,i.sources_json,m.message,m.created_at FROM stu_personal_tci_updates i JOIN stu_chat_messages m ON m.id=i.message_id AND m.user_id=i.user_id AND m.session_id=i.session_id AND m.character_id=i.tci_id AND m.deleted_at IS NULL WHERE i.user_id=? AND i.tci_id=? AND i.session_id=? ORDER BY i.message_id DESC LIMIT 30".$suffix);
  $q->execute([$uid,$tid,$sid]); $research=$q->fetchAll(PDO::FETCH_ASSOC)?:[];
  // Summary is the existing session compaction state, not another memory store.
  $summary=null;
  if (function_exists('coreui_compact_load_with_period')) $summary=coreui_compact_load_with_period($pdo,$uid,$sid);
  unset($prefs['threads']);
  $encode=static fn($v)=>json_encode($v,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE);
  return ['dialogue'=>$encode($dialogue),'user_evidence'=>$encode($evidence),'threads'=>$encode($threads),'tracked_goals'=>$encode($goals),'companion'=>$encode($prefs),'research_history'=>$encode($research),'summary'=>$encode($summary)];
}

/** Validate a single local review. A thread or proposed message must point at
 * the supplied real user utterance. No model-selected tool or external action. */
function coreui_tci_proactive_review(string $raw,array $context,string $today): ?array {
  $raw=trim($raw);
  if (preg_match('~^```(?:json)?[ \t]*\R(.*?)\R?```$~isD',$raw,$m)===1) $raw=trim($m[1]);
  $d=json_decode($raw,true);
  if (!is_array($d) || count($d)!==2 || !array_key_exists('message',$d) || !is_array($d['threads']??null) || !array_is_list($d['threads']) || count($d['threads'])>72) return null;
  $evidence=json_decode($context['user_evidence']??'{}',true);
  $prior=json_decode($context['threads']??'[]',true);
  $prefs=json_decode($context['companion']??'{}',true);
  $taboos=(string)($prefs['taboos']??'');
  $threads=[];
  foreach (is_array($prior)?$prior:[] as $t) if (isset($evidence[$t['source']??0]) && !coreui_tci_proactive_taboo($t['title'].' '.$t['note'],$taboos)) $threads[mb_strtolower($t['title'],'UTF-8')]=$t;
  foreach ($d['threads'] as $t) {
    if (!is_array($t) || !is_int($t['source']??null) || !isset($evidence[$t['source']]) || !is_string($t['title']??null)
        || !is_string($t['note']??null) || !in_array($t['status']??null,['open','waiting','resolved','preference'],true)) return null;
    $title=trim($t['title']); $note=trim($t['note']);
    if ($title==='' || mb_strlen($title,'UTF-8')>160 || mb_strlen($note,'UTF-8')>500) return null;
    if (coreui_tci_proactive_taboo($title.' '.$note,$taboos)) continue;
    $key=mb_strtolower($title,'UTF-8'); $old=$threads[$key]??null;
    // Do not infer completion from an old reference or mere silence.
    if ($old && ($t['source']<$old['source'] || (in_array($old['status'],['preference','resolved'],true) && $t['source']===$old['source']) || ($t['status']==='resolved' && $old['status']!=='resolved' && $t['source']===$old['source']))) continue;
    $due=$t['status']==='preference'?'':coreui_tci_proactive_due(coreui_tci_proactive_date($t['due']??null),$evidence[$t['source']]);
    $threads[$key]=['source'=>$t['source'],'title'=>$title,'note'=>$note,'status'=>$t['status'],'due'=>$due];
  }
  $threads=array_values($threads);
  usort($threads,static fn($a,$b)=>$b['source']<=>$a['source']);
  $preferences=array_slice(array_values(array_filter($threads,static fn($t)=>$t['status']==='preference')),0,40);
  $threads=array_merge($preferences,array_slice(array_values(array_filter($threads,static fn($t)=>$t['status']!=='preference')),0,32));
  $message=$d['message'];
  if ($message===null) return ['threads'=>$threads,'message'=>null];
  if (!is_array($message) || !is_int($message['source']??null) || !isset($evidence[$message['source']])
      || !in_array($message['kind']??null,['idea','goal','draft','checkin','research','task'],true)
      || !is_string($message['title']??null) || !is_string($message['text']??null)) return null;
  $title=trim($message['title']); $text=trim($message['text']);
  if ($title==='' || mb_strlen($title,'UTF-8')>160 || mb_strlen($text,'UTF-8')<($message['kind']==='checkin'?2:20) || mb_strlen($text,'UTF-8')>6000) return null;
  $expires=coreui_tci_proactive_due(coreui_tci_proactive_date($message['expires']??null),$evidence[$message['source']]);
  if ($expires==='' && is_string($message['expires']??null) && trim($message['expires'])!=='') return ['threads'=>$threads,'message'=>null];
  if (($expires!=='' && $expires<$today) || coreui_tci_proactive_taboo($title.' '.$text,$taboos)) return ['threads'=>$threads,'message'=>null];
  foreach ($threads as $thread) if (mb_strtolower($thread['title'],'UTF-8')===mb_strtolower($title,'UTF-8') && ($thread['status']==='resolved' || ($thread['due']!=='' && $thread['due']<$today))) return ['threads'=>$threads,'message'=>null];
  if (coreui_tci_feedback_blocks(json_decode($context['feedback']??'[]',true)?:[],$title)) return ['threads'=>$threads,'message'=>null];
  return ['threads'=>$threads,'message'=>['source'=>$message['source'],'kind'=>$message['kind'],'title'=>$title,'text'=>$text,'expires'=>$expires,
    'replies'=>$message['kind']==='checkin'?coreui_tci_result_replies($message['replies']??[]):[]]];
}

/** Select complete evidence from the owned snapshot for the current model
 * window. The full digest still fences delivery against changed/deleted data. */
function coreui_tci_initiative_fit(array $context,int $tokens): array {
  $budget=max(1000,min(100000,$tokens));
  $fit=static function(array $rows,int $limit):array {
    $out=[];
    foreach ($rows as $id=>$row) {
      $encoded=json_encode($row,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE);
      $len=mb_strlen($encoded,'UTF-8')+16;
      if ($len>$limit) continue;
      $out[$id]=$row; $limit-=$len;
    }
    return $out;
  };
  $evidence=json_decode($context['user_evidence']??'{}',true)?:[];
  $threads=json_decode($context['threads']??'[]',true)?:[];
  $history=json_decode($context['research_history']??'[]',true)?:[];
  $goals=json_decode($context['tracked_goals']??'[]',true)?:[];
  $feedback=array_map(static fn($f)=>['title'=>$f['title'],'kind'=>$f['kind'],'feedback'=>$f['feedback'],'excerpt'=>mb_substr($f['excerpt']??'',0,350,'UTF-8')],json_decode($context['feedback']??'[]',true)?:[]);
  $encode=static fn($v)=>json_encode($v,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE);
  return [
    'user_evidence'=>$encode($fit($evidence,(int)($budget*0.45))),
    'threads'=>$encode(array_values($fit($threads,(int)($budget*0.15)))),
    'tracked_goals'=>$encode(array_values($fit($goals,(int)($budget*0.10)))),
    'research_history'=>$encode(array_values($fit($history,(int)($budget*0.10)))),
    'feedback'=>$encode(array_values($fit($feedback,(int)($budget*0.20)))),
    'companion'=>$context['companion']??'{}',
  ];
}

/** Generated public search text is not an executable instruction. First
 * enforce a conservative outbound shape and block identifiers, secrets,
 * private names and verbatim multi-word excerpts. A separate local review
 * must subsequently approve the exact query; ambiguous cases stay local. */
function coreui_tci_public_query(string $query,array $context,array $privateNames=[]): ?string {
  $query=trim(preg_replace('/\s+/u',' ',$query)??'');
  if (mb_strlen($query,'UTF-8')<4 || mb_strlen($query,'UTF-8')>160
      || !preg_match('/^[\p{L}\p{N}][\p{L}\p{N} .+\-]{3,159}$/uD',$query)
      || preg_match('/(?:\d{6,}|\b[a-f0-9]{16,}\b|\b(?:password|passwort|secret|token|apikey|iban|pin|adresse|anschrift|geburtsdatum|telefonnummer)\b)/iu',$query)
      || preg_match('/\b(?:https?|www)\b|\b(?:\d{1,3}\.){3}\d{1,3}\b/iu',$query)) return null;
  $normalized=static fn(string $text):string=>trim(preg_replace('/[^\p{L}\p{N}]+/u',' ',mb_strtolower($text,'UTF-8'))??'');
  $q=' '.$normalized($query).' ';
  $prefs=json_decode($context['companion']??'{}',true)?:[];
  if (coreui_tci_proactive_taboo($query,(string)($prefs['taboos']??''))) return null;
  foreach ($privateNames as $name) {
    foreach (explode(' ',$normalized((string)$name)) as $part) if (mb_strlen($part,'UTF-8')>=3 && str_contains($q,' '.$part.' ')) return null;
  }
  $private=json_decode($context['user_evidence']??'{}',true)?:[];
  $private[]=(string)($context['memories']??'');
  foreach (json_decode($context['feedback']??'[]',true)?:[] as $f) if (in_array($f['kind']??'',['idea','task','checkin'],true)) $private[]=(string)($f['title']??'').' '.(string)($f['excerpt']??'');
  foreach ($private as $line) {
    $words=explode(' ',$normalized((string)$line));
    for ($i=0;$i+3<count($words);$i++) {
      $phrase=implode(' ',array_slice($words,$i,4));
      if (mb_strlen($phrase,'UTF-8')>=14 && str_contains($q,' '.$phrase.' ')) return null;
    }
  }
  return $query;
}
