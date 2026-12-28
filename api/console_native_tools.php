<?php
declare(strict_types=1);
require_once __DIR__ . '/console_plan_store.php';
require_once __DIR__ . '/console_plan_autorun.php';
require_once __DIR__ . '/console_build_intent.php';
require_once __DIR__ . '/console_data_link_bridge.php';

/**
 * Optional, explicitly user-visible model commentary. Only an in-band
 * message.content prefix immediately preceding one native tool is accepted.
 * Private Ollama thinking never enters this parser.
 */
/** An unsafe comment is silently discarded; it never authorizes anything. */
function coreui_native_public_note_safe(string $candidate): ?string {
  $candidate = trim($candidate);
  if (strlen($candidate) >= 12 && strlen($candidate) <= 300
      && preg_match('//u', $candidate) === 1
      && preg_match('~[\x00-\x1f]~u', $candidate) !== 1
      && strpbrk($candidate, '<>[]{}' . chr(96) . '$') === false
      && !preg_match('~(?:https?://|api[ _-]?key|bearer[ :]|password|passwort|'
        . 'system[ _-]?prompt|developer[ _-]?prompt|private[ _-]?reasoning|'
        . 'chain[ _-]?of[ _-]?thought|[A-Za-z0-9_-]{48,})~iu', $candidate)) {
    return $candidate;
  }
  return null;
}

function coreui_native_public_progress_strip(string $reply): array {
  $note = null;
  // Blank lines between the note and its tool block are harmless formatting.
  if (preg_match('~\A[ \t]*\[COREUI_PUBLIC_PROGRESS\]([^\r\n]{1,480})\[/COREUI_PUBLIC_PROGRESS\][ \t]*\r?\n(?:[ \t]*\r?\n)*(?=\[COREUI_)~u',
      $reply, $match) === 1) {
    $reply = substr($reply, strlen($match[0]));
    // The independent, already whitelisted native tool keeps its own checks.
    $note = coreui_native_public_note_safe((string)$match[1]);
  }
  return ['reply'=>$reply,'note'=>$note];
}

/**
 * A model may write the public progress line and then simply answer in
 * prose, without any tool. That is an ordinary reply, not a broken tool
 * call: return the prose and the (filtered) note. Any further COREUI marker
 * outside inline code keeps the strict tool validation.
 *
 * 0.5.76: without thinking Mara also wrote the block over several lines,
 * longer than a note, or left it open; that still is prose and must not
 * start a correction round. Only a lone short note stays strict: it
 * announces a tool step that is missing.
 */
function coreui_native_public_progress_only(string $reply): ?array {
  if (preg_match('~\A[ \t]*\[COREUI_PUBLIC_PROGRESS\]~u', $reply) !== 1) return null;
  $outsideCode = (string)preg_replace('~`[^`\r\n]*`~u', '', $reply);
  if (preg_match('~\[/?COREUI[_/](?!PUBLIC_PROGRESS\])[A-Z_]+\]~i', $outsideCode) === 1) return null;
  $note = null;
  if (preg_match('~\A[ \t]*\[COREUI_PUBLIC_PROGRESS\]([\s\S]*?)\[/COREUI_PUBLIC_PROGRESS\][ \t]*(?:\r?\n|\z)~u',
      $reply, $match) === 1) {
    $inner = trim($match[1]);
    $rest = trim(substr($reply, strlen($match[0])));
    $shortNote = $inner !== '' && !str_contains($inner, "\n") && strlen($inner) <= 480;
    if ($rest === '' && $shortNote) return null;
    if ($shortNote) $note = coreui_native_public_note_safe($inner);
    else $rest = trim($inner . "\n\n" . $rest);
  } else {
    $rest = trim((string)preg_replace('~\A[ \t]*\[COREUI_PUBLIC_PROGRESS\]~u', '', $reply));
  }
  $rest = trim((string)preg_replace('~\[/?COREUI_PUBLIC_PROGRESS\]~i', '', $rest));
  return $rest === '' ? null : ['reply'=>$rest, 'note'=>$note];
}

/**
 * Remove negated technology mentions ("kein React, kein PHP", "ohne Vue")
 * before the unsupported-stack check. A contrast ("sondern React", "mit Vue")
 * is kept, so a real framework project still fails closed.
 */
function coreui_native_strip_negated_stacks(string $text): string {
  return (string)preg_replace_callback(
    '~\b(?:kein(?:e|en|em|er|es)?|ohne|nicht|statt|anstatt|no|not|without)\b([^.,;:!?\r\n]{0,80})~iu',
    static function (array $m): string {
      if (preg_match('~\b(?:sondern|aber|jedoch|mit|but|with|plus)\b~iu', $m[1], $c, PREG_OFFSET_CAPTURE) === 1) {
        return ' ' . substr($m[1], (int)$c[0][1]);
      }
      return ' ';
    }, $text);
}


/**
 * Small, explicit native-tool vocabulary. The MODEL chooses a tool; the user
 * does not need to type predefined filenames, "ZIP" or trigger words.
 * Every call remains scoped to the authenticated, currently running turn.
 */
function coreui_native_tools_prompt(bool $compact = false): string {
  // Short runtime protocol only. Full Skill docs and the owner Mara persona
  // stay outside this block; no copy of the Modelfile is inserted.
  if ($compact) {
    // Same vocabulary for a small local context window. The parser accepts
    // every tool either way; only the explanation is shorter.
    return "\n[COREUI TOOLS] Du DARFST selbst entscheiden, ob ein Werkzeug notwendig ist. "
      . "Antworte normal ODER nur mit genau EINEM vollstaendigen Block:\n"
      . "[COREUI_PLAN_SAVE]\n# Titel\nMarkdown-Plan\n[/COREUI_PLAN_SAVE]\n"
      . "[COREUI_PLAN_AND_BUILD]\n# Titel\nFertiger Plan\n[/COREUI_PLAN_AND_BUILD]\n"
      . "[COREUI_PLAN_CONTINUE]\nGespeicherten Entwurf fortsetzen\n[/COREUI_PLAN_CONTINUE]\n"
      . "[COREUI_PROJECT_BUILD]\nKurzer Projektauftrag\n[/COREUI_PROJECT_BUILD]\n"
      . "Nur einen Plan verlangt: PLAN_SAVE. Projekt UMSETZEN verlangt: PLAN_AND_BUILD, "
      . "oder PLAN_SAVE fuer laengere Plaene; nach gesichertem Abschluss prueft CoreAI "
      . "die ausdrueckliche Bau-Freigabe und arbeitet weiter. Der Writer validiert "
      . "jede Datei und das ZIP. Keine erfundenen Dateien, Links oder Host-Befehle.\n";
  }
  return "\n[COREUI TOOLS] Du DARFST selbst entscheiden, ob ein Werkzeug notwendig ist. "
    . "Antworte normal ODER mit genau EINEM vollstaendigen Werkzeugblock. Nur eine optionale, oeffentliche Fortschrittszeile darf unmittelbar davor stehen:\n"
    . "[COREUI_PLAN_SAVE]\n# Titel\nVollstaendiger Markdown-Plan\n[/COREUI_PLAN_SAVE]\n"
    . "[COREUI_PLAN_APPEND]\nNeue Markdown-Abschnitte\n[/COREUI_PLAN_APPEND]\n"
    . "[COREUI_PLAN_CONTINUE]\nVorhandenen Markdown-Entwurf fortsetzen\n[/COREUI_PLAN_CONTINUE]\n"
    . "[COREUI_PLAN_AND_BUILD]\n# Titel\nVollstaendiger Markdown-Plan\n[/COREUI_PLAN_AND_BUILD]\n"
    . "[COREUI_PROJECT_BUILD]\nProjektauftrag mit benoetigten Quelldateien\n[/COREUI_PROJECT_BUILD]\n"
    . "SAVE speichert eine .md-Datei, APPEND versioniert sie, AND_BUILD speichert und baut, "
    . "BUILD startet den geprueften Projekt-Writer. Nur bauen, wenn der Nutzer die "
    . "Umsetzung verlangt oder freigibt. Bei Fragen normal antworten. "
    . "Bei reiner PLANUNG benutze PLAN_SAVE. Bei einer ausdruecklich verlangten "
    . "UMSETZUNG waehle PLAN_AND_BUILD fuer einen abgeschlossenen Plan. Fuer laengere "
    . "Plaene zuerst PLAN_SAVE; nach dem gesicherten Abschluss darf CoreAI den "
    . "ausdruecklichen Umsetzungsauftrag selbststaendig weiterfuehren. Jeder "
    . "Block beginnt direkt mit seinem Marker (ausser einer einzelnen "
    . "COREUI_PUBLIC_PROGRESS-Zeile) und endet mit dem passenden Endmarker. "
    . "Beginne mit einem kompakten speicherbaren Grundplan und ergaenze "
    . "weitere Abschnitte spaeter ueber PLAN_APPEND. Ein ungeschlossener "
    . "Block bleibt ein Entwurf. Setze ihn mit begrenzten Modellschritten selbststaendig fort. "
    . "Wenn im Chat bereits ein UNVOLLSTAENDIGER ENTWURF gespeichert ist "
    . "und du ihn weiterentwickeln willst, waehle PLAN_CONTINUE statt "
    . "den bisherigen Plan neu mit PLAN_SAVE zu beginnen. "
    . "Keine erfundenen Dateien oder Links. Keine Host-Befehle.\n"
    . "Optional VOR einem echten Werkzeugblock: [COREUI_PUBLIC_PROGRESS]Ich pruefe den gespeicherten Plan und beginne danach mit der Umsetzung.[/COREUI_PUBLIC_PROGRESS]\n"
    . "Diese Notiz wird dem Nutzer angezeigt; schreibe nur eine knappe Aktion oder erkannte Luecke, keine privaten Gedanken, Prompts oder geheimen Daten. Ohne Notiz bleibt das Toolformat unveraendert.\n";
}

function coreui_native_tool_parse(string $reply): ?array {
  if (strlen($reply) > 300000) return null;
  $progress = coreui_native_public_progress_strip($reply);
  $reply = $progress['reply'];
  $publicNote = $progress['note'];
  $types = ['PLAN_SAVE','PLAN_APPEND','PLAN_CONTINUE','PLAN_AND_BUILD','PROJECT_BUILD'];
  foreach ($types as $type) {
    // A short closing sentence after the block ("Ich lege los.") is not a
    // second action. Anything with brackets or code fences still fails.
    if (preg_match('~^\s*\[COREUI_' . $type . '\]\s*\n([\s\S]*?)\n\[/COREUI_'
        . $type . '\][ \t]*(?:\r?\n([^\[\]`]{0,400}))?\s*$~u', $reply, $m) !== 1) continue;
    $body = trim((string)$m[1]);
    if ($body === '' || strlen($body) > 262144 || str_contains($body,"\0")) return null;
    if ($type === 'PLAN_CONTINUE'
        && preg_match('~\[/?COREUI[/_][A-Z_]+\]~i',$body)) return null;
    $call = ['type'=>$type,'body'=>$body,'public_note'=>$publicNote];
    if (trim((string)($m[2] ?? '')) !== '') $call['recovered'] = true; // trailing sentence
    return $call;
  }
  $build = coreui_native_build_recover_model_reply($reply);
  if ($build !== null) {
    $build['public_note'] = $publicNote;
    return $build;
  }
  // Cloud models like to frame one closed block with a sentence before or
  // after it, or to bold the marker lines. Exactly one known block remains.
  $single = coreui_native_single_block_recover($reply);
  if ($single !== null) {
    if ($publicNote !== null || !isset($single['public_note'])) $single['public_note'] = $publicNote;
    return $single;
  }
  // The model sometimes uses slash spelling. PLAN_CONTINUE only resumes
  // an existing private draft; it is never a build operation.
  if (preg_match('~^\s*\[COREUI/PLANCONTINUE\]\s*\n([\s\S]{1,4000}?)\n\[/COREUI/PLANCONTINUE\]\s*$~u',
      $reply, $m) === 1) {
    return ['type'=>'PLAN_CONTINUE','body'=>trim((string)$m[1]),'recovered'=>true,'public_note'=>$publicNote];
  }
  // A small local model may leave PLAN_CONTINUE open or put an ordinary
  // sentence before it. Recover only a single unmistakable model tool call.
  $continue = coreui_native_plan_continue_recover_model_reply($reply);
  if ($continue !== null) {
    $continue['public_note'] = $publicNote;
    return $continue;
  }
  $plan = coreui_native_plan_recover_model_reply($reply);
  if ($plan === null) $plan = coreui_native_plan_and_build_draft_recover($reply);
  if ($plan === null) $plan = coreui_native_plan_append_draft_recover($reply);
  if ($plan !== null) $plan['public_note'] = $publicNote;
  return $plan;
}


/**
 * A PLAN_CONTINUE request contains no executable payload. Unlike a project
 * build, it can be recovered even when Gemma omits its closing delimiter.
 * It only instructs CoreUI to continue a pre-existing owned Markdown draft.
 * It must not be inferred from the user's words or generic discussion.
 */
function coreui_native_plan_continue_recover_model_reply(string $reply): ?array {
  if (strlen($reply) > 300000 || preg_match('//u', $reply) !== 1
      || str_contains($reply, "\0")) return null;
  $open = '~(?mi)^[ \t]*\[(?:COREUI_PLAN_CONTINUE|COREUI_PLANCONTINUE|COREUI/PLANCONTINUE|COREUI/PLAN_CONTINUE)\][ \t]*\r?$~';
  $matches = [];
  if (preg_match_all($open, $reply, $matches, PREG_OFFSET_CAPTURE) !== 1)
    return null; // Never execute ambiguous multiple marker attempts.
  $opening = (string)$matches[0][0][0];
  $offset = (int)$matches[0][0][1];
  $intro = trim(substr($reply, 0, $offset));
  // Never trigger a tool if its marker was merely illustrated inside a
  // Markdown code fence, while allowing harmless code in the ignored body.
  if (strlen($intro) > 640 || str_contains($intro, str_repeat(chr(96), 3))
      || str_contains($intro, '[')
      || str_contains($intro, ']')
      || preg_match('~\b(?:Beispiel|Syntax|Codeblock|Zitat)\s*:\s*$~iu',$intro))
    return null;

  $body = trim(substr($reply, $offset + strlen($opening)));
  $closing = '~(?:^|\r?\n)[ \t]*\[/COREUI(?:_PLAN_CONTINUE|_PLANCONTINUE|/PLANCONTINUE|/PLAN_CONTINUE)\][ \t]*(?=\r?\n|$)~i';
  $end = [];
  $closingCount = preg_match_all($closing, $body, $end, PREG_OFFSET_CAPTURE);
  if ($closingCount === false || $closingCount > 1) return null;
  $closed = $closingCount === 1;
  if ($closed) {
    $endOffset = (int)$end[0][0][1];
    $endBytes = strlen((string)$end[0][0][0]);
    $trailing = trim(substr($body, $endOffset + $endBytes));
    // Do not lose a tool request just because the model adds a short,
    // non-tool sentence AFTER an otherwise valid closing delimiter.
    if (strlen($trailing) > 640 || str_contains($trailing, '[')
        || str_contains($trailing, ']')) return null;
    $body = trim(substr($body, 0, $endOffset));
  }
  // Gemma may have written an entire Markdown section after this marker.
  // This is NOT executed or appended blindly: recovery uses the last
  // authenticated checkpoint, then generates validated new sections.
  if (strlen($body) > 262144
      || preg_match('~\[(?:/?COREUI[/_])[A-Z_]+\]~i', $body)) return null;
  // No submitted prompt is used as a write/build instruction. This string is
  // descriptive only, the planner loads the owner's saved plan from the DB.
  return [
    'type'=>'PLAN_CONTINUE',
    'body'=>$body !== '' ? $body : 'Gespeicherten Projektplan fortsetzen.',
    'recovered'=>true,
    'incomplete'=>!$closed
  ];
}

/**
 * Models often announce the build in one sentence ("Alles klar, ich lege
 * los.") before an otherwise complete PROJECT_BUILD block. Accept exactly
 * one closed block after a short, bracket-free introduction. The build
 * itself still requires a finished private plan and all writer checks.
 */
function coreui_native_build_recover_model_reply(string $reply): ?array {
  if (strlen($reply) > 20000 || preg_match('//u', $reply) !== 1
      || str_contains($reply, "\0")) return null;
  if (preg_match_all('~\[/?COREUI[_/][A-Z_]+\]~i', $reply) !== 2) return null;
  if (preg_match('~\A(?<intro>[^\[\]`]{1,400}?)\r?\n[ \t]*\[COREUI_PROJECT_BUILD\][ \t]*\r?\n'
      . '(?<body>[\s\S]{1,12000}?)\r?\n[ \t]*\[/COREUI_PROJECT_BUILD\][ \t]*'
      . '(?:\r?\n[^\[\]`]{0,400})?\s*\z~u', $reply, $m) !== 1) return null;
  if (preg_match('~\b(?:Beispiel|Syntax|Format|Codeblock|Zitat)\s*:\s*\z~iu', trim($m['intro']))) return null;
  $body = trim($m['body']);
  return $body === '' ? null : ['type'=>'PROJECT_BUILD','body'=>$body,'recovered'=>true];
}

function coreui_native_plan_continue_marker_attempt(string $reply): bool {
  return preg_match(
    '~(?mi)^[ \t]*\[(?:COREUI_PLAN_CONTINUE|COREUI_PLANCONTINUE|COREUI/PLANCONTINUE|COREUI/PLAN_CONTINUE)\][ \t]*\r?$~',
    substr($reply, 0, 1800)
  ) === 1;
}

/**
 * Gemma may choose [COREUI/PLANSAVE] with a brief introduction. Only
 * that unambiguous model-selected plan action may be recovered.
 * Missing closure is an incomplete DRAFT, never an approved project.
 */
function coreui_native_plan_recover_model_reply(string $reply): ?array {
  if (strlen($reply) > 300000 || preg_match('//u', $reply) !== 1) return null;
  $matches = [];
  $pattern = '~(?mi)^[ \t]*\[(COREUI_PLAN_SAVE|COREUI/PLANSAVE)\][ \t]*\r?\n~';
  if (preg_match_all($pattern, $reply, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE) !== 1)
    return null;
  $opening = $matches[0][0][0];
  $offset = (int)$matches[0][0][1];
  $intro = trim(substr($reply, 0, $offset));
  if (strlen($intro) > 900 || str_contains($intro, str_repeat(chr(96), 3))
      || preg_match('~\[/?COREUI[/_][A-Z_]+\]~i', $intro)
      || preg_match('~\b(?:Beispiel|Syntax|Format|Codeblock|Code-Block|Zitat|Vorlage|Example)\s*:\s*(?:\x60[^\r\n]+\x60)?\s*\z~iu', $intro))
    return null;
  $body = trim(substr($reply, $offset + strlen($opening)));
  $close = '~\r?\n[ \t]*\[/COREUI(?:_PLAN_SAVE|/PLANSAVE)\][ \t]*$~i';
  $closed = preg_match($close, $body) === 1;
  if ($closed) $body = trim((string)preg_replace($close, '', $body, 1));
  if (strlen($body) < 96 || strlen($body) > 262144 || str_contains($body, "\0")
      || preg_match('~\[/?COREUI[/_][A-Z_]+\]~i', $body)) return null;
  if (preg_match('~^(?:#{1,3}[ \t]+\S[^\r\n]*|Projekt[ \t]*:[ \t]*\S[^\r\n]*)~iu', $body) !== 1)
    return null;
  if (preg_match('~(?m)^(?:#{2,4}[ \t]+|[ \t]*[-*][ \t]+\S)~u', $body) !== 1)
    return null;
  return ['type'=>'PLAN_SAVE', 'body'=>$body, 'draft'=>!$closed, 'recovered'=>true];
}

/**
 * A cloud/local model can stop mid PLAN_AND_BUILD. This is not an approved
 * build, but a sufficiently complete Markdown prefix can be saved as an
 * incomplete plan draft and resumed. Never execute or authorize PROJECT_BUILD
 * from an unfinished block; reject mixed markers and fenced examples.
 */
function coreui_native_plan_and_build_draft_recover(string $reply): ?array {
  if (strlen($reply) > 300000 || preg_match('//u',$reply) !== 1
      || str_contains($reply,chr(0))) return null;
  $open = '~(?mi)^[ \\t]*\\[COREUI_PLAN_AND_BUILD\\][ \\t]*\\r?\\n~';
  $count = preg_match_all($open,$reply,$matches,PREG_OFFSET_CAPTURE);
  if ($count !== 1) return null;
  $opening = $matches[0][0][0];
  $offset = (int)$matches[0][0][1];
  $intro = trim(substr($reply,0,$offset));
  if (strlen($intro) > 640 || str_contains($intro,str_repeat(chr(96),3))
      || str_contains($intro,'[') || str_contains($intro,']')) return null;
  $body = trim(substr($reply,$offset+strlen($opening)));
  // A closed or ambiguous tool belongs to the strict parser, never here.
  if (preg_match('~\\[/?COREUI[/_][A-Z_]+\\]~i',$body)
      || strlen($body) < 96 || strlen($body) > 262144) return null;
  if (!preg_match('~^#{1,3}[ \\t]+\\S[^\\r\\n]*~u',$body)
      || !preg_match('~(?m)^(?:#{2,4}[ \\t]+|[ \\t]*[-*][ \\t]+\\S)~u',$body))
    return null;
  return ['type'=>'PLAN_SAVE','body'=>$body,'draft'=>true,
          'recovered'=>true,'source_marker'=>'unfinished_plan_and_build'];
}

/**
 * A cut-off PLAN_APPEND is private Markdown, never executable project code.
 * Preserve it only as an unfinished version based on the existing owner-
 * scoped plan, with no authorization to rebuild until the draft completes.
 */
function coreui_native_plan_append_draft_recover(string $reply): ?array {
  if (strlen($reply) > 300000 || preg_match('//u',$reply) !== 1
      || str_contains($reply,chr(0))) return null;
  $openingPattern = '~(?mi)^[ \\t]*\\[COREUI_PLAN_APPEND\\][ \\t]*\\r?\\n~';
  if (preg_match_all($openingPattern,$reply,$matches,PREG_OFFSET_CAPTURE) !== 1) return null;
  $opening = (string)$matches[0][0][0];
  $offset = (int)$matches[0][0][1];
  $intro = trim(substr($reply,0,$offset));
  if (strlen($intro) > 640 || str_contains($intro,str_repeat(chr(96),3))
      || str_contains($intro,'[') || str_contains($intro,']')) return null;
  $body = trim(substr($reply,$offset+strlen($opening)));
  if (strlen($body) < 96 || strlen($body) > 262144
      || preg_match('~\\[/?COREUI[/_][A-Z_]+\\]~i',$body)) return null;
  // A new heading is evidence of a Markdown addition, unlike arbitrary prose.
  if (preg_match('~^(?:#{2,4}[ \\t]+\\S|[-*][ \\t]+\\S)~u',$body) !== 1)
    return null;
  return ['type'=>'PLAN_APPEND','body'=>$body,'draft'=>true,
          'recovered'=>true,'source_marker'=>'unfinished_plan_append'];
}

/** "**[COREUI_PLAN_SAVE]**" on its own line is the same marker. */
function coreui_native_marker_lines_normalize(string $reply): string {
  $reply = str_replace("\r\n", "\n", $reply);
  return (string)preg_replace(
    '~(?m)^[ \t]*(?:\*\*|__|\*|_)\[(/?COREUI_[A-Z_]+)\](?:\*\*|__|\*|_)[ \t]*$~',
    '[$1]', $reply);
}

/**
 * 0.8.17: in a turn without native tools (attached files) a COREUI tool marker cannot run. The answer
 * was replaced by "Werkzeugantwort nicht lesbar" and lost. Now only the marker lines go; Mara's text
 * between them stays her answer. Nothing is executed and no plan is saved.
 */
function coreui_native_markers_drop(string $reply): string {
  $text = coreui_native_marker_lines_normalize($reply);
  $text = (string)preg_replace('~(?m)^[ \t]*\[/?COREUI[_/](?!TASK_)[A-Z_]+\][ \t]*(?:\n|\z)~', '', $text);
  return trim((string)preg_replace("~\n{3,}~", "\n\n", $text));
}

/** A plan saved through a framed block must still look like a real plan. */
function coreui_native_recovered_body_ok(string $type, string $body): bool {
  if ($body === '' || strlen($body) > 262144 || str_contains($body, "\0")) return false;
  if ($type === 'PROJECT_BUILD') return true;
  if ($type === 'PLAN_APPEND')
    return strlen($body) >= 24 && preg_match('~^(?:#{1,4}[ \t]+\S|[-*][ \t]+\S)~u', $body) === 1;
  return strlen($body) >= 96
    && preg_match('~^(?:#{1,3}[ \t]+\S|Projekt[ \t]*:[ \t]*\S)~iu', $body) === 1
    && preg_match('~(?m)^(?:#{2,4}[ \t]+|[ \t]*[-*][ \t]+\S)~u', $body) === 1;
}

/**
 * Exactly one CLOSED block of a known tool, with an optional short
 * introduction and an optional closing remark. Brackets or code fences
 * around it, a second marker, or an "Beispiel:" introduction still fail
 * closed: those are illustrations or several actions, not one tool call.
 */
/**
 * Safe inline filenames in a progress sentence do not make it executable.
 * Arbitrary backticks, brackets, multi-line code and examples remain rejected.
 */
function coreui_native_outer_prose_safe(string $prose,int $maxBytes): bool {
  $prose = trim($prose);
  if (strlen($prose) > $maxBytes || str_contains($prose, "\0")
      || str_contains($prose, str_repeat(chr(96), 3))) return false;
  $withoutNames = preg_replace(
    '~\x60[A-Za-z0-9][A-Za-z0-9._-]{0,90}\.(?:html?|css|js|json|txt|md|svg)\x60~i',
    '', $prose);
  return is_string($withoutNames)
    && strpbrk($withoutNames, '[]' . chr(96)) === false;
}

function coreui_native_single_block_recover(string $reply): ?array {
  if (strlen($reply) > 300000 || preg_match('//u', $reply) !== 1
      || str_contains($reply, "\0")) return null;
  $reply = coreui_native_marker_lines_normalize($reply);
  if (preg_match_all('~\[/?COREUI[_/][A-Z_]+\]~i', $reply) !== 2) return null;
  if (preg_match('~\A(?<intro>[\s\S]*?)^[ \t]*\[COREUI_(?<type>PLAN_SAVE|PLAN_APPEND|PLAN_AND_BUILD|PROJECT_BUILD)\][ \t]*\n'
      . '(?<body>[\s\S]*?)\n[ \t]*\[/COREUI_\k<type>\][ \t]*$(?<tail>[\s\S]*)\z~mu', $reply, $m) !== 1)
    return null;
  $intro = trim($m['intro']);
  $tail = trim($m['tail']);
  if (!coreui_native_outer_prose_safe($intro,900)
      || preg_match('~\b(?:Beispiel|Syntax|Format|Codeblock|Code-Block|Zitat|Vorlage|Example)\s*:\s*(?:\x60[^\r\n]+\x60)?\s*\z~iu', $intro))
    return null;
  if (!coreui_native_outer_prose_safe($tail,1200)) return null;
  $type = $m['type'];
  $body = trim($m['body']);
  if (!coreui_native_recovered_body_ok($type, $body)) return null;
  $call = ['type'=>$type,'body'=>$body,'recovered'=>true];
  $note = $intro !== '' ? coreui_native_public_note_safe($intro) : null;
  if ($note !== null) $call['public_note'] = $note;
  return $call;
}

/**
 * 0.8.30: the tool block of a CORRECTION reply that again had text around it. A first reply with text
 * around a block is never executed (it may quote or describe a tool). After the one explicit correction
 * ("only the block or a normal answer") a Core that writes the same single, complete tool block again has
 * chosen that tool twice. Core Normal kept explaining around the block both times, so nothing happened
 * at all. The text around it is dropped: it is neither executed nor shown. Mixed, fenced, unknown,
 * unclosed, too short or example blocks stay refused, and the first reply must have tried the same tool.
 * @return string|null the bare block, readable by coreui_native_tool_parse()
 */
function coreui_native_confirmed_block(string $correction, string $first): ?string {
  if (strlen($correction) > 300000 || preg_match('//u', $correction) !== 1
      || str_contains($correction, "\0")) return null;
  if (coreui_native_tool_reply_shape($correction) !== 'tool_text_around_block') return null;
  $text = coreui_native_marker_lines_normalize(coreui_native_public_progress_strip($correction)['reply']);
  if (preg_match_all('~\[/?COREUI[_/][A-Z_]+\]~i', $text) !== 2) return null;
  if (preg_match('~\A(?<intro>[\s\S]*?)^[ \t]*\[COREUI_(?<type>PLAN_SAVE|PLAN_APPEND|PLAN_AND_BUILD|PROJECT_BUILD)\][ \t]*\n'
      . '(?<body>[\s\S]*?)\n[ \t]*\[/COREUI_\k<type>\][ \t]*$~mu', $text, $m) !== 1) return null;
  if (preg_match('~\b(?:Beispiel|Syntax|Format|Codeblock|Code-Block|Zitat|Vorlage|Example)\s*:\s*(?:\x60[^\r\n]+\x60)?\s*\z~iu',
      trim($m['intro']))) return null;
  $body = trim($m['body']);
  if (!coreui_native_recovered_body_ok($m['type'], $body)) return null;
  if (!str_contains(coreui_native_marker_lines_normalize($first), '[COREUI_' . $m['type'] . ']')) return null;
  return '[COREUI_' . $m['type'] . "]\n" . $body . "\n[/COREUI_" . $m['type'] . ']';
}

/**
 * Bounded, text-free description of WHY a tool reply was unreadable. It is
 * stored in the work history and steers the single correction request.
 */
function coreui_native_tool_reply_shape(string $reply): string {
  $text = coreui_native_marker_lines_normalize(coreui_native_public_progress_strip($reply)['reply']);
  preg_match_all('~\[(/?)COREUI[_/]([A-Z_]+)\]~i', $text, $found, PREG_SET_ORDER);
  $opens = []; $closes = [];
  foreach ($found as $marker) {
    $name = strtoupper(str_replace('/', '_', $marker[2]));
    if ($name === 'PUBLIC_PROGRESS') continue;
    if ($marker[1] === '/') $closes[] = $name; else $opens[] = $name;
  }
  if ($opens === []) return 'tool_marker_without_block';
  if (str_contains($text, str_repeat(chr(96), 3))) return 'tool_marker_in_code_fence';
  if (count($opens) > 1) return 'multiple_tool_blocks';
  $known = ['PLAN_SAVE','PLAN_APPEND','PLAN_CONTINUE','PLAN_AND_BUILD','PROJECT_BUILD','PLANSAVE','PLANCONTINUE'];
  if (!in_array($opens[0], $known, true)) return 'tool_name_unknown';
  if ($closes === []) return 'tool_block_unclosed';
  if (count($closes) > 1 || $closes[0] !== $opens[0]) return 'tool_markers_mismatched';
  // PLAN_CONTINUE is a request to resume the owner's persisted draft, not
  // a new Markdown plan. Its body is intentionally short and is not validated
  // by the 96-byte requirements for an actual PLAN_SAVE document.
  if (!in_array($opens[0], ['PLAN_CONTINUE','PLANCONTINUE'], true)
      && preg_match('~\[COREUI_[A-Z_]+\][ \t]*\n([\s\S]*?)\n[ \t]*\[/COREUI_~', $text, $inner) === 1
      && !coreui_native_recovered_body_ok($opens[0], trim($inner[1]))) return 'tool_body_too_short';
  return 'tool_text_around_block';
}

/** Does a reply try to call a native tool at all (also with bold markers)? */
function coreui_native_tool_attempt(string $reply): bool {
  $text = coreui_native_marker_lines_normalize($reply);
  return preg_match('~^\s*\[COREUI_[A-Z_]+\]~u', $text) === 1
    || coreui_native_plan_marker_attempt($text)
    || coreui_native_plan_continue_marker_attempt($text)
    || preg_match('~(?m)^[ \t]*\[COREUI_(?:PLAN_SAVE|PLAN_APPEND|PLAN_CONTINUE|PLAN_AND_BUILD|PROJECT_BUILD)\][ \t]*$~',
      substr($text, 0, 4000)) === 1;
}

/**
 * A malformed reply with one unmistakable native marker must be corrected as
 * THAT tool, not redirected to a new PLAN_SAVE (which can abandon a project
 * update). This is only a prompt hint; it never executes or authorizes a tool.
 * Mixed markers, fences and unknown actions remain without a targeted hint.
 */
function coreui_native_tool_repair_example(string $previous): ?string {
  $text = coreui_native_marker_lines_normalize(
    coreui_native_public_progress_strip($previous)['reply']);
  if (strlen($text) > 300000 || preg_match('//u',$text) !== 1
      || str_contains($text,chr(0))
      || str_contains($text,str_repeat(chr(96),3))) return null;
  if (preg_match_all('~\\[(/?)COREUI[_/]([A-Z_]+)\\]~i',$text,$matches,PREG_SET_ORDER) !== 2
      || $matches[0][1] !== '' || $matches[1][1] !== '/'
      || strtoupper($matches[0][2]) !== strtoupper($matches[1][2])) return null;
  $kind = strtoupper($matches[0][2]);
  return match ($kind) {
    'PROJECT_BUILD' => "[COREUI_PROJECT_BUILD]\nGespeicherten, vom Benutzer beauftragten Projektstand umsetzen und neue Dateien pruefen.\n[/COREUI_PROJECT_BUILD]\n",
    'PLAN_AND_BUILD' => "[COREUI_PLAN_AND_BUILD]\n# Projektumsetzung\n## Anforderungen\n- Den ausdruecklichen Benutzerauftrag vollstaendig planen.\n## Abnahme\n- Alle Projektdateien und Ergebnisse pruefen.\n[/COREUI_PLAN_AND_BUILD]\n",
    'PLAN_SAVE' => "[COREUI_PLAN_SAVE]\n# Projektplan\n## Anforderungen\n- Den Benutzerauftrag im Plan festhalten.\n[/COREUI_PLAN_SAVE]\n",
    'PLAN_APPEND' => "[COREUI_PLAN_APPEND]\n## Naechste Schritte\n- Einen neuen, nicht wiederholten Planabschnitt ergaenzen.\n[/COREUI_PLAN_APPEND]\n",
    'PLAN_CONTINUE','PLANCONTINUE' =>
      "[COREUI_PLAN_CONTINUE]\nGespeicherten Entwurf fortsetzen.\n[/COREUI_PLAN_CONTINUE]\n",
    default => null,
  };
}

/** The single correction request after an unreadable tool reply. */
function coreui_native_tool_repair_prompt(string $shape, string $previous, bool $compact = false): string {
  $why = [
    'multiple_tool_blocks'=>'Du hast mehrere Werkzeugbloecke geschrieben. Erlaubt ist genau EIN Block. '
      . 'Plan speichern UND bauen ist ein einziger [COREUI_PLAN_AND_BUILD]-Block.',
    'tool_marker_in_code_fence'=>'Der Werkzeugblock stand in einem Markdown-Codeblock. '
      . 'Ein echter Werkzeugblock steht ohne Codeblock direkt in der Antwort.',
    'tool_block_unclosed'=>'Der schliessende Marker fehlte.',
    'tool_markers_mismatched'=>'Oeffnender und schliessender Marker passten nicht zusammen.',
    'tool_name_unknown'=>'Der Werkzeugname war unbekannt.',
    'tool_body_too_short'=>'Der Inhalt war zu kurz. Ein Plan beginnt mit # Titel und hat ## Abschnitte oder Listenpunkte.',
    'tool_text_around_block'=>'Vor oder nach dem Block stand Text mit Klammern, Links oder Codebloecken.',
  ][$shape] ?? 'Die Form des Werkzeugblocks war nicht eindeutig.';
  // Do not redirect a malformed request to resume an already owned plan
  // into a new PLAN_SAVE. Only a single, unmistakable continuation attempt
  // gets this narrowly scoped correction; mixed tool blocks stay ambiguous.
  $resume = coreui_native_plan_continue_marker_attempt($previous)
    && preg_match_all('~(?mi)^[ \\t]*\\[(?:COREUI[/_][A-Z_]+)\\][ \\t]*$~', $previous) === 1;
  $targetedExample = coreui_native_tool_repair_example($previous);
  $example = $resume
    ? "[COREUI_PLAN_CONTINUE]\nGespeicherten Entwurf fortsetzen.\n[/COREUI_PLAN_CONTINUE]\n"
    : ($targetedExample ?? "[COREUI_PLAN_SAVE]\n# Titel\n## Abschnitt\n- Anforderungen und Abnahmekriterien konkret beschreiben.\n[/COREUI_PLAN_SAVE]\n");
  $prompt = "\n\n[COREUI WERKZEUGKORREKTUR]\nDeine letzte Antwort wollte ein CoreAI-Werkzeug "
    . "nutzen, war aber nicht sicher lesbar. Grund: " . $why . "\n"
    . "Triff deine Entscheidung jetzt erneut. Antworte ENTWEDER normal ohne jeden COREUI-Marker "
    . "ODER ausschliesslich mit genau EINEM vollstaendigen Block, erste Zeile der oeffnende, "
    . "letzte Zeile der passende schliessende Marker, zum Beispiel:\n"
    . $example
    . ($resume ? "Verwende den bereits gespeicherten Entwurf. Starte keinen neuen PLAN_SAVE-Block.\n" : '')
    . ($targetedExample !== null
        ? "Wenn derselbe Werkzeugschritt weiter erforderlich ist, verwende ausschliesslich seinen obigen Marker. "
          . "Kein neuer Plan, wenn es um bestehende Projektdateien geht. "
        : "Bei Projektdateien zuerst den vorhandenen Projektstand pruefen; keine neuen Plaene aus einem Formatfehler erfinden. ")
    . "Erlaubte Werkzeuge: PLAN_SAVE, PLAN_APPEND, PLAN_CONTINUE, PLAN_AND_BUILD, PROJECT_BUILD. "
    . "Kein Codeblock und kein zweiter Block.\n";
  $previous = trim($previous);
  if (!$compact && $previous !== '') {
    $excerpt = function_exists('mb_strcut') ? mb_strcut($previous, 0, 8000, 'UTF-8') : substr($previous, 0, 8000);
    $prompt .= "Deine vorige Antwort, nur als Material fuer die Korrektur:\n<<<\n" . $excerpt . "\n>>>\n";
  }
  return $prompt;
}

function coreui_native_plan_marker_attempt(string $reply): bool {
  return preg_match('~(?mi)^[ \t]*\[(?:COREUI_PLAN_SAVE|COREUI_PLAN_APPEND|COREUI_PLAN_AND_BUILD|COREUI/PLANSAVE)\][ \t]*$~',
    substr($reply, 0, 1800)) === 1;
}

/**
 * Extract only explicit, safe source filenames from an approved plan.
 * Do not silently reduce a planned six-page website to three generic files.
 * Inert flat filenames only: no PHP, paths, shells, symlinks or dotfiles.
 */
function coreui_native_plan_source_manifest(string $markdown): ?array {
  $hits = [];
  preg_match_all(
    '~(?<![A-Za-z0-9._/-])([A-Za-z0-9][A-Za-z0-9._-]{0,90}\.(?:html?|css|js|json|txt|md|svg))(?![A-Za-z0-9._/-])~i',
    $markdown, $hits
  );
  $files = [];
  $seen = [];
  foreach ($hits[1] ?? [] as $raw) {
    $name = (string)$raw;
    if (preg_match('~^projektplan-v[0-9]+[.]md$~i', $name)) continue;
    $lower = strtolower($name);
    if (isset($seen[$lower])) continue;
    $seen[$lower] = true;
    $files[] = $name;
  }
  if ($files === []) return [];
  $hasHtml = (bool)array_filter($files,
    static fn(string $name): bool => preg_match('~[.]html?$~i',$name) === 1);
  if (!$hasHtml) return []; // No ungrounded page manifest from CSS-only prose.
  // Keep the user's actual asset filenames, e.g. styles.css / app.js.
  // Only invent the standard CSS/JS names when the plan names none at all.
  $requires = [];
  if (!isset($seen['index.html'])) $requires[] = 'index.html';
  if (!array_filter($files,
      static fn(string $name): bool => preg_match('~[.]css$~i',$name) === 1)) {
    $requires[] = 'style.css';
  }
  if (!array_filter($files,
      static fn(string $name): bool => preg_match('~[.]js$~i',$name) === 1)) {
    $requires[] = 'main.js';
  }
  foreach ($requires as $name) {
    $files[] = $name;
    $seen[$name] = true;
  }
  // Deterministic output order, even if the plan first mentions about.html.
  usort($files, static function(string $a,string $b): int {
    if (strcasecmp($a,'index.html')===0) return -1;
    if (strcasecmp($b,'index.html')===0) return 1;
    return 0;
  });
  return $files;
}

function coreui_native_tool_build_request(PDO $pdo, int $uid, string $sessionId,
                                           string $description, ?array &$requestedFiles = null): ?string {
  $requestedFiles = [];
  $description = trim($description);
  if ($description === '' || strlen($description) > 12000) return null;
  $plan = coreui_plan_latest($pdo,$uid,$sessionId);
  $source = ($plan && trim((string)$plan['markdown']) !== '')
    ? (string)$plan['markdown'] : '';
  if ($source !== '' && coreui_plan_is_draft_markdown($source)) return null;
  // Never silently omit part of an approved plan; explicit guidance to split.
  // Keep the complete approved plan in each bounded, serial source task.
  // Preserve the complete approved plan; select file-relevant sections per model call.
  // Fail closed on unsupported app stacks. Do not quietly relabel React,
  // server code or a mobile APK as a working static three-file ZIP.
  // "kein React, kein PHP" describes a static site and must not block it.
  if (preg_match('~\b(?:react|next[.]?js|vue|angular|svelte|wordpress|vite|php|mysql|postgres|laravel|apk|android\s+native|typescript)\b~iu',
      coreui_native_strip_negated_stacks($description . "\n" . $source))) return null;
  $spec = coreui_console_project_request_spec($description);
  if (!is_array($spec)) return null;
  $files = array_values($spec['requested']);
  // A completed private plan with explicit filenames takes precedence.
  // This list comes from checked plan bytes, never a user-keyword trigger.
  $plannedFiles = $source !== '' ? coreui_native_plan_source_manifest($source) : [];
  if ($plannedFiles === null) return null;
  if ($plannedFiles !== []) $files = $plannedFiles;
  if (count($files) === 0) {
    // No filenames in the plan: preserve the legacy minimal static bundle.
    $files = ['index.html','style.css','main.js'];
  }
  if (count($files) < 2) return null;
  foreach ($files as $filename) {
    if (!preg_match('~^[A-Za-z0-9][A-Za-z0-9._-]{0,90}\.(?:html?|css|js|json|txt|md|svg|py)$~iD',$filename))
      return null;
  }
  $header = 'Erstelle die folgenden vollstaendigen Projektdateien und stelle '
    . 'ein ZIP zum Download bereit: ' . implode(', ',$files) . "\n"
    . 'Erstelle projekt.zip. Keine Platzhalter und keine erfundenen Dateilinks.'
    . "\n[COREUI_PLANUNGSKONTEXT]\n"
    . "Ausfuehrungsauftrag vom Modell, als Projektanforderungen behandeln:\n"
    . $description . "\n";
  if ($source !== '') {
    $header .= "Der folgende persistierte Plan ist verbindlicher Projektkontext ("
      . strlen($source) . " Bytes, Version ".(int)$plan['version']."):\n" . $source . "\n";
  }
  // #374 (0.9.28): the files this request names, which the build step's receipt must all show.
  $requestedFiles = $files;
  return $header . "[COREUI_ENDE_PLANUNGSKONTEXT]\n";
}

/** #374 (0.9.28): the turn's work stays open (the run ends as interrupted with this reason, not as completed). */
function coreui_native_task_open(string $reason): void {
  $GLOBALS['COREUI_AGENT_TASK_OUTCOME'] = 'interrupted';
  $GLOBALS['COREUI_AGENT_TASK_REASON'] = $reason;
}

/**
 * #374 (0.9.28): the run whose task journal records this request's native steps, or '' when there is none (then
 * the plan and build tools work as before, without receipts). Only the request's own run, still running.
 */
function coreui_native_journal_run(PDO $pdo, int $uid, string $sessionId): string {
  $ctx = $GLOBALS['COREUI_WORK_CONTEXT'] ?? [];
  $run = is_array($ctx) ? (string)($ctx['agent_run_id'] ?? '') : '';
  if (!is_array($ctx) || (int)($ctx['user_id'] ?? 0) !== $uid || (string)($ctx['session_id'] ?? '') !== $sessionId
      || !function_exists('coreui_task_journal_claim') || !coreui_task_journal_valid_ref($uid,$sessionId,$run)
      || !coreui_task_journal_schema_ready($pdo)) return '';
  try {
    $journal = coreui_task_journal_get($pdo,$uid,$sessionId,$run);
  } catch (Throwable $e) {
    return '';
  }
  return is_array($journal) && ($journal['status'] ?? '') === 'running' ? $run : '';
}

/**
 * #374 (0.9.28): claims one native step ('plan' or 'plan_build') right before its first effect, with the next free
 * step number of the run. Returns the claim, null without a journal, or false when it was refused (then nothing
 * may be saved or built: an earlier claim can mean an effect of a lost worker).
 */
function coreui_native_step_claim(PDO $pdo, int $uid, string $sessionId, string $kind, string $input): array|false|null {
  $run = coreui_native_journal_run($pdo,$uid,$sessionId);
  if ($run === '') return null;
  $tool = ['tool'=>$kind,'input'=>$input];
  $step = coreui_task_journal_next_step($pdo,$uid,$sessionId,$run);
  if ($step <= 0 || (coreui_task_journal_claim($pdo,$uid,$sessionId,$run,$step,$tool)['status'] ?? '') !== 'claimed') {
    if (function_exists('coreui_work_record')) {
      coreui_work_record($pdo,'tool','error','Projektwerkzeug ohne sicheren Checkpoint gestoppt',
        ['reason'=>'tool_checkpoint_conflict','step'=>max(0,$step)]);
    }
    return false;
  }
  // A work-loop step of this worker after it numbers after it (api/chat.php, coreui_agent_loop_run).
  $GLOBALS['COREUI_TASK_RESUME_STEP'] = max((int)($GLOBALS['COREUI_TASK_RESUME_STEP'] ?? 0), $step);
  return ['run'=>$run,'step'=>$step,'tool'=>$tool];
}

/**
 * #374 (0.9.48): one source file of a project build, already checked by the build's own validation, is saved in the
 * chat's project at once, as a revision by Mara ('build', shown as "Von Mara gebaut"). The first live run lost every
 * checked file with its worker, because the files reached the project only with the saved answer.
 * It is a journaled file step of the run (pfile_write, fenced by the project store as since 0.9.22), so a lost worker's
 * save is settled from the store's receipt and a stalled worker can never write after a takeover. Without a journal
 * (no run of a chat) the file is saved as before at the end. Returns the outcome; it never throws for one file:
 *   saved / unchanged (with path), skipped (no project, an invalid or too large file, a full project),
 *   refused (the step could not be claimed: nothing more may be saved by this build), failed (the write failed).
 */
function coreui_native_build_source_save(PDO $pdo, int $uid, string $sessionId, string $name, string $bytes): array {
  $outcome = coreui_native_build_source_write($pdo, $uid, $sessionId, $name, $bytes);
  // The work view tells each file as saved, or why it is not in the project yet (a chat without a project: nothing).
  if (function_exists('coreui_work_record') && ($outcome['reason'] ?? '') !== 'no_project') {
    $saved = in_array($outcome['status'], ['saved','unchanged'], true);
    coreui_work_record($pdo, 'artifact', $saved ? 'success' : 'error',
      $saved ? 'Datei im Projekt gespeichert' : 'Datei nicht im Projekt gespeichert',
      ['file_name'=>(string)($outcome['path'] ?? $name),
       'reason'=>$saved ? 'build_file_' . $outcome['status'] : (string)($outcome['reason'] ?? $outcome['status'])]);
  }
  return $outcome;
}

/** #374 (0.9.48): the write of coreui_native_build_source_save(), without its work step. */
function coreui_native_build_source_write(PDO $pdo, int $uid, string $sessionId, string $name, string $bytes): array {
  if ($uid <= 0 || $sessionId === '' || !function_exists('coreui_pfiles_write') || !function_exists('coreui_project_session_scope'))
    return ['status'=>'skipped', 'reason'=>'no_project'];
  // The same place the import with the saved answer uses (coreui_pfiles_import_build): the chat's project, or the chat's
  // own workspace when it already has one. A build never creates a workspace.
  try {
    $projectId = '';
    if (coreui_pfiles_schema_ready($pdo)) {
      $scope = coreui_project_session_scope($pdo, $uid, $sessionId);
      if (!empty($scope['available'])) {
        $projectId = (string)($scope['id'] ?? '');
        if ($projectId === '' && function_exists('coreui_chat_workspace_id'))
          $projectId = coreui_chat_workspace_id($pdo, $uid, $sessionId);
      }
    }
  } catch (Throwable $e) {
    $projectId = '';
  }
  if ($projectId === '') return ['status'=>'skipped', 'reason'=>'no_project'];
  try {
    $path = coreui_pfiles_path($name);
    if (strlen($bytes) > COREUI_PFILES_FILE_BYTES) throw new InvalidArgumentException('file_too_large');
    $text = coreui_pfiles_text($bytes);
  } catch (InvalidArgumentException $e) {
    return ['status'=>'skipped', 'reason'=>$e->getMessage()];
  }
  // The request's own run (the stream names it): its file is saved only under a claim of its running journal. A run
  // that ended or was taken over (a lost worker) saves nothing more here; its files reach the project with the answer
  // only if the run still owns it, as before 0.9.48. A request without a run of this chat saves the file plainly.
  $ctx = $GLOBALS['COREUI_WORK_CONTEXT'] ?? null;
  $ownRun = is_array($ctx) && (int)($ctx['user_id'] ?? 0) === $uid && (string)($ctx['session_id'] ?? '') === $sessionId
    && function_exists('coreui_task_journal_valid_ref')
    && coreui_task_journal_valid_ref($uid, $sessionId, (string)($ctx['agent_run_id'] ?? ''));
  $claim = coreui_native_step_claim($pdo, $uid, $sessionId, 'pfile_write', $path . "\n" . $text);
  if ($claim === false) return ['status'=>'refused', 'path'=>$path, 'reason'=>'tool_checkpoint_conflict'];
  if ($claim === null && $ownRun) return ['status'=>'refused', 'path'=>$path, 'reason'=>'no_checkpoint'];
  $fence = is_array($claim) ? coreui_task_journal_store_fence($uid, $sessionId, $claim['tool']) : null;
  if (is_array($claim) && $fence === null) {
    coreui_task_journal_finish($pdo, $uid, $sessionId, $claim['run'], $claim['step'], $claim['tool'], 'error',
      'Die Datei ' . $path . ' wurde nicht gespeichert: kein sicherer Checkpoint.');
    return ['status'=>'refused', 'path'=>$path, 'reason'=>'no_checkpoint'];
  }
  try {
    $written = coreui_pfiles_write($pdo, $uid, $projectId, $path, $text, 'build',
      ['session_id'=>$sessionId] + ($fence !== null ? ['task_fence'=>$fence] : []));
  } catch (Throwable $e) {
    $reason = $e instanceof InvalidArgumentException || in_array($e->getMessage(), ['project_full','storage_full'], true)
      ? $e->getMessage() : ($e->getMessage() === 'task_step_closed' ? 'task_step_closed' : 'write_failed');
    if (is_array($claim)) {
      coreui_task_journal_finish($pdo, $uid, $sessionId, $claim['run'], $claim['step'], $claim['tool'], 'error',
        'Die Datei ' . $path . ' wurde NICHT gespeichert (' . $reason . ').');
    }
    if ($reason === 'task_step_closed') return ['status'=>'refused', 'path'=>$path, 'reason'=>$reason];
    return ['status'=>$reason === 'write_failed' ? 'failed' : 'skipped', 'path'=>$path, 'reason'=>$reason];
  }
  $changed = !empty($written['changed']);
  if (is_array($claim)) {
    $receipt = coreui_task_journal_store_receipt($pdo, $uid, $sessionId, $claim['run'], $claim['step']);
    coreui_task_journal_finish($pdo, $uid, $sessionId, $claim['run'], $claim['step'], $claim['tool'], 'success',
      'Datei gespeichert: ' . $path, $receipt ?? ['file_path'=>$path,
        'file_revision'=>(int)($written['file']['revision'] ?? 0), 'file_sha256'=>(string)($written['file']['sha256'] ?? '')]);
  }
  return ['status'=>$changed ? 'saved' : 'unchanged', 'path'=>$path,
    'revision'=>(int)($written['file']['revision'] ?? 0)];
}

/** #374 (0.9.28): Mara's answer when a native step could not be claimed; nothing was saved or built. */
function coreui_native_step_refused(): string {
  coreui_native_task_open('task_incomplete');
  return 'Ich konnte diesen Arbeitsschritt nicht sicher im Auftragsjournal vormerken. '
    . 'Deshalb habe ich nichts gespeichert und nichts gebaut.';
}

/**
 * #374 (0.9.28): finishes the plan step from the plan store's own receipt (the versions it committed under the
 * claim, coreui_task_journal_plan_receipt), not from the worker's memory: verified only when its last version is
 * a complete plan. $stop is the fixed word for why it stopped. A refused finish leaves the claim open, which
 * blocks a resume (fail closed).
 */
function coreui_native_plan_step_finish(PDO $pdo, int $uid, string $sessionId, $claim, string $stop): bool {
  if (!is_array($claim)) return false;
  $receipt = coreui_task_journal_plan_receipt($pdo,$uid,$sessionId,$claim['run'],$claim['step']);
  $complete = is_array($receipt) && $receipt['plan_complete'] === true;
  $result = $receipt === null ? 'plan not saved'
    : 'plan v' . $receipt['plan_version'] . ($complete ? ' complete' : ' draft');
  $done = coreui_task_journal_finish($pdo,$uid,$sessionId,$claim['run'],$claim['step'],$claim['tool'],
    $complete ? 'success' : 'error',$result,['artifact_kind'=>'plan','plan_stop'=>$stop] + ($receipt ?? []));
  unset($GLOBALS['COREUI_TASK_PLAN_FENCE']);
  return $done;
}

/**
 * #374 (0.9.28): what a build delivered, from the project writer's files (pure): its job, the files, how many of
 * the requested ones are missing, one SHA-256 over "name:sha256" lines and whether one is partial.
 */
function coreui_native_build_files_receipt(int $jobId, array $files, array $requested): array {
  // #374 (0.9.39): the journal's, so the settlement of a lost worker's build counts the same way. It is loaded here
  // when this file runs without it; without a request's own run the tools still work without receipts.
  if (!function_exists('coreui_task_journal_build_files_receipt')) require_once __DIR__ . '/console_task_journal.php';
  return coreui_task_journal_build_files_receipt($jobId,$files,$requested);
}

/** #374 (0.9.28): a build is verified only with its job's files, every requested one among them, none partial (pure). */
function coreui_native_build_verified(array $receipt): bool {
  if (!function_exists('coreui_task_journal_build_verified')) require_once __DIR__ . '/console_task_journal.php';
  return coreui_task_journal_build_verified($receipt);
}

/** #374 (0.9.28): the files this build delivered for the turn (the writer's pending downloads, never kept ones). */
function coreui_native_build_receipt(int $uid, string $sessionId, int $turnId, array $requested): array {
  $pending = function_exists('coreui_console_artifact_pending')
    ? coreui_console_artifact_pending($uid,$sessionId,$turnId) : null;
  return coreui_native_build_files_receipt((int)($pending['job_id'] ?? 0),
    $pending !== null ? array_values((array)$pending['files']) : [],$requested);
}

/**
 * #374 (0.9.28): the kept files of a verified build, as the answer's downloads, when they still match its receipt
 * (same job of this turn and revision, same names and hashes, none partial). Null otherwise.
 */
function coreui_native_build_files(PDO $pdo, int $uid, string $sessionId, int $turnId, array $build): ?array {
  if (!function_exists('coreui_console_artifact_prepare_job')) return null;
  try {
    $pending = coreui_console_artifact_prepare_job($pdo,$uid,$sessionId,$turnId,
      coreui_console_artifact_revision($pdo,$turnId),(int)($build['job_id'] ?? 0));
  } catch (Throwable $e) {
    return null;
  }
  $receipt = coreui_native_build_files_receipt((int)$pending['job_id'],array_values((array)$pending['files']),[]);
  if ($receipt['file_count'] !== (int)($build['file_count'] ?? -1) || $receipt['partial']
      || !hash_equals((string)($build['artifact_sha256'] ?? ''),$receipt['artifact_sha256'])) return null;
  return $pending;
}

/**
 * #374 (0.9.28): a resumed run's verified build of exactly this build request (same plan bytes, same files) is
 * not built again: its kept files become the answer's downloads and the reuse is a step of the timeline. Null
 * when there is none to reuse.
 */
function coreui_native_build_reuse(PDO $pdo, int $uid, string $sessionId, int $turnId, string $request): ?string {
  $run = coreui_native_journal_run($pdo,$uid,$sessionId);
  if ($run === '') return null;
  $sha = coreui_task_journal_tool_sha(['tool'=>'plan_build','input'=>$request]);
  foreach (array_reverse(coreui_task_journal_builds($pdo,$uid,$sessionId,$run,$sha)) as $build) {
    $pending = coreui_native_build_files($pdo,$uid,$sessionId,$turnId,$build);
    if ($pending === null) continue;
    // Kept apart from this request's own builds (api/console_artifact_store.php, coreui_console_artifact_resumed).
    $GLOBALS['COREUI_RESUMED_ARTIFACTS'] = $pending;
    if (function_exists('coreui_work_record')) {
      coreui_work_record($pdo,'artifact','success','Projektdateien bereits erstellt',
        ['reason'=>'build_reused','job_id'=>(int)$build['job_id'],'file_count'=>count($pending['files'])]);
    }
    return 'Die Projektdateien dieses Plans hatte ich in diesem Auftrag schon erstellt. Ich stelle dieselben '
      . count($pending['files']) . ' Dateien erneut zum Download bereit und baue sie nicht noch einmal.';
  }
  return null;
}

/**
 * #374 (0.9.28): at a resume, the files of the lost worker's last verified build go with the resumed run's answer;
 * they lived only in the lost worker's memory until its answer was saved. Returns how many files were restored.
 */
function coreui_native_build_restore(PDO $pdo, int $uid, string $sessionId, string $run, int $turnId): int {
  if (!function_exists('coreui_task_journal_builds')) return 0;
  foreach (array_reverse(coreui_task_journal_builds($pdo,$uid,$sessionId,$run)) as $build) {
    $pending = coreui_native_build_files($pdo,$uid,$sessionId,$turnId,$build);
    if ($pending === null) continue;
    $GLOBALS['COREUI_RESUMED_ARTIFACTS'] = $pending;
    return count($pending['files']);
  }
  return 0;
}

/**
 * Execute one model-selected tool safely. No shell, SQL, URL or arbitrary
 * PHP command can be passed by the model. The build callback reuses the
 * already secured per-turn Python source/ZIP writer once and ONLY once.
 */
function coreui_native_tool_apply(
  PDO $pdo,int $uid,string $sessionId,int $turnId,string $reply,callable $build,
  bool $modelWasTruncated = false, ?callable $planGenerate = null,
  string $planGoal = ''
): ?string {
  if (!empty($GLOBALS['COREUI_NATIVE_TOOL_REENTRY'])) return null;
  $tool = coreui_native_tool_parse($reply);
  if ($tool === null) return null;
  if ($uid <= 0 || $turnId <= 0 || !preg_match('~^[A-Za-z0-9_-]{8,40}$~D',$sessionId))
    return 'Der Werkzeugauftrag besitzt keinen gueltigen privaten Chatkontext.';
  $kind = $tool['type'];
  // Never replay the obsolete full-site builder over real, already saved
  // account-owned project files. Use the incremental project file tools.
  if (in_array($kind,['PROJECT_BUILD','PLAN_AND_BUILD'],true)
      && function_exists('coreui_pftools_has_saved_sources')
      && coreui_pftools_has_saved_sources($pdo,$uid,$sessionId) !== false) {
    return 'Dieses Projekt besitzt bereits Quelldateien. Die neue Anweisung '
      . 'muss mit den Projektdatei-Werkzeugen umgesetzt werden; der alte '
      . 'Homepage-Plan wird nicht erneut gebaut. Es wurde nichts ersetzt.';
  }
  if ($kind === 'PLAN_CONTINUE' && !empty($tool['recovered'])
      && function_exists('coreui_work_record')) {
    coreui_work_record($pdo,'tool','info',
      'Fortsetzungswerkzeug trotz unvollstaendigem Marker erkannt',
      ['reason'=>'recovered_plan_continue',
       'marker_incomplete'=>!empty($tool['incomplete']),
       'discarded_tool_body_bytes'=>strlen((string)$tool['body'])]);
  }
  // PLAN_CONTINUE has no executable body: it only resumes the already
  // authenticated, saved draft. A truncated marker is safe to recover.
  if ($modelWasTruncated && !in_array($kind,['PLAN_SAVE','PLAN_APPEND','PLAN_CONTINUE'],true)) {
    return 'Der Werkzeugauftrag wurde vorzeitig abgebrochen. '
      . 'Keine Aktion ausgefuehrt, kein Download vorgetaeuscht.';
  }
  if (!empty($tool['public_note']) && function_exists('coreui_work_record')) {
    coreui_work_record($pdo,'commentary','info','Mara meldet ihren naechsten Schritt',
      ['public_note'=>(string)$tool['public_note'],'source'=>'model_public_text']);
  }
  $draft = in_array($kind,['PLAN_SAVE','PLAN_APPEND'],true)
    && (!empty($tool['draft']) || $modelWasTruncated);
  if (in_array($kind,['PLAN_SAVE','PLAN_APPEND','PLAN_CONTINUE','PLAN_AND_BUILD'],true)) {
    // #374 (0.9.28): every version of this tool call (its own and the continuation's) belongs to one journaled
    // plan step. It is claimed right before the first version is written and finished from the plan store's
    // own receipt before any build decision; without a task journal the tool works as before.
    $planStep = null;
    try {
      $planText = null;
      $planAppend = false;
      if ($kind === 'PLAN_CONTINUE') {
        $saved = coreui_plan_latest($pdo,$uid,$sessionId);
        if (!is_array($saved)) return 'Hier ist noch kein Projektplan gespeichert.';
        // An already finished plan is not a dead end when the original
        // user request still authorizes the website implementation.
        if (coreui_plan_is_draft_markdown((string)$saved['markdown'])) {
          if ($planGenerate === null)
            return 'Der Entwurf ist erhalten, aber die Fortsetzung ist momentan nicht verfuegbar.';
          $planText = (string)$saved['markdown'];
        }
      } elseif ($kind === 'PLAN_APPEND' && $draft) {
        // Incomplete additions must never make an approved previous plan
        // silently appear complete. Preserve old bytes in a versioned draft.
        $previous = coreui_plan_latest($pdo,$uid,$sessionId);
        if (!is_array($previous)) return 'Es gibt noch keinen Projektplan zum Erweitern.';
        $existingText = coreui_plan_draft_text((string)$previous['markdown']);
        $extended = coreui_plan_merge_chunk($existingText,(string)$tool['body']);
        if (!is_string($extended)) return 'Die Planerweiterung war eine Wiederholung oder nicht zusammenfuehrbar.';
        $planText = COREUI_PLAN_DRAFT_MARKER . "\n\n" . $extended;
      } else {
        $planText = $draft ? COREUI_PLAN_DRAFT_MARKER . "\n\n" . $tool['body'] : $tool['body'];
        $planAppend = $kind === 'PLAN_APPEND';
      }
      if ($planText !== null) {
        $planStep = coreui_native_step_claim($pdo,$uid,$sessionId,'plan',$kind . "\n" . $planText);
        if ($planStep === false) return coreui_native_step_refused();
        $saved = coreui_plan_save($pdo,$uid,$sessionId,$turnId,$planText,$planAppend);
      }
    } catch (Throwable $e) {
      error_log('[CoreUI] Native plan save failed: '.get_class($e));
      coreui_native_plan_step_finish($pdo,$uid,$sessionId,$planStep,'save_failed');
      coreui_native_task_open('plan_incomplete');
      return 'Ich konnte den Markdown-Projektplan nicht dauerhaft speichern. '
        . 'Die Datenbankmigration und die maximale Dateigroesse muessen geprueft werden.';
    }
    if (function_exists('coreui_work_record')) {
      coreui_work_record($pdo,'artifact','success','Markdown-Projektplan gespeichert',
        ['file_name'=>'projektplan-v'.(int)$saved['version'].'.md',
          'source'=>'native_plan_tool']);
    }
    $autoSegments = 0;
    $progressReason = '';
    if ($kind !== 'PLAN_AND_BUILD') {
      $progressReason = $planGenerate === null ? 'continuation_unavailable' : '';
      if ($planGenerate !== null && coreui_plan_is_draft_markdown((string)$saved['markdown'])) {
        $progress = coreui_plan_autorun($pdo,$uid,$sessionId,$turnId,$saved,
          $planGenerate,$planGoal);
        $saved = $progress['saved'];
        $autoSegments = (int)$progress['segments'];
        $progressReason = (string)($progress['reason'] ?? 'unknown');
      }
    }
    // The plan step ends with the plan, before a build is decided or started: a lost worker after this point
    // left a settled plan, never an open claim.
    $planDraft = coreui_plan_is_draft_markdown((string)$saved['markdown']);
    coreui_native_plan_step_finish($pdo,$uid,$sessionId,$planStep,
      !$planDraft ? 'completed' : (preg_match('/^[a-z_]{1,40}$/D',$progressReason) === 1 ? $progressReason : 'draft_saved'));
    if ($kind !== 'PLAN_AND_BUILD') {
      if ($planDraft) {
        // Report the actual server stop condition, not a vague request for Continue.
        $reasonText = match ($progressReason) {
          'model_incomplete' => 'Die Modellantwort war abgeschnitten oder der Aufruf wurde nicht bestaetigt.',
          'invalid_model_chunk' => 'Auch nach der Korrektur fehlte ein gueltiger Markdownabschnitt.',
          'repeated_or_invalid_section','no_progress' => 'Das Modell wiederholte alten Plantext ohne Fortschritt.',
          'generation_error','generation_empty' => 'Der naechste Modellaufruf konnte nicht abgeschlossen werden.',
          'checkpoint_failed' => 'Der naechste Planabschnitt konnte nicht gespeichert werden.',
          'plan_too_large' => 'Der gesamte Plan erreichte die Dateigroessengrenze.',
          'cancelled' => 'Die Bearbeitung wurde abgebrochen.',
          'continuation_unavailable' => 'Der automatische Modellaufruf ist derzeit nicht verfuegbar.',
          default => 'Ein nicht zugeordneter technischer Fehler hat die Fortsetzung unterbrochen.',
        };
        // #374 (0.9.28): an unfinished plan is open work, not a completed turn.
        coreui_native_task_open('plan_incomplete');
        return 'Ich habe den Projektplan als UNVOLLSTAENDIGEN Markdown-Entwurf v'
          . (int)$saved['version'] . ' gesichert. '
          . ($autoSegments > 0
            ? 'Ich habe selbststaendig ' . $autoSegments . ' weitere Teilabschnitte geschrieben. '
            : '')
          . 'Grund: ' . $reasonText . ' '
          . 'Der Markdown-Download ist vorhanden; die Planung ist noch nicht abgeschlossen. '
          . 'Es wurde kein Projektbau gestartet.';
      }
      // A saved plan is a checkpoint, not necessarily the end of the user's task.
      // Recheck the ORIGINAL user's explicit build authorization with the
      // existing model-controlled selector. Never infer authority from keywords.
      $approvedBuild = false;
      if ($planGenerate !== null && trim($planGoal) !== ''
          && (!function_exists('ember_agent_cancel_requested') || !ember_agent_cancel_requested())) {
        $choice = coreui_build_intent_select_for_plan(
          $pdo,$uid,$sessionId,$turnId,$planGoal,$planGenerate,$saved);
        $approvedBuild = ($choice['status'] ?? '') === 'build'
          && (int)($choice['plan_version'] ?? 0) === (int)$saved['version'];
        if (function_exists('coreui_work_record')) {
          coreui_work_record($pdo,'tool',$approvedBuild ? 'info' : 'success',
            $approvedBuild ? 'Fertiger Plan: freigegebene Umsetzung wird fortgesetzt'
              : 'Markdown-Projektplan abgeschlossen',
            ['reason'=>$approvedBuild ? 'approved_plan_autobuild'
              : 'plan_build_intent_' . (string)($choice['status'] ?? 'unknown'),
             'plan_version'=>(int)$saved['version']]);
        }
      }
      if (!$approvedBuild) {
        return 'Ich habe den Projektplan als abgeschlossene Markdown-Version v'
          . (int)$saved['version'] . ' gespeichert. '
          . ($autoSegments > 0
            ? $autoSegments . ' weitere Teilabschnitte habe ich eigenstaendig erstellt. '
            : '')
          . 'Die Datei ist als geschuetzter Download verfuegbar.';
      }
    }
    $description = 'Setze den gespeicherten Plan als vollstaendiges statisches Webprojekt um.';
  } else {
    $description = $tool['body'];
  }
  if (function_exists('ember_py_enabled') && !ember_py_enabled()) {
    coreui_native_task_open('build_incomplete');
    return 'Der Datei-Writer ist derzeit deaktiviert. Es wurde kein Projekt erstellt.';
  }
  $requestedFiles = [];
  $request = coreui_native_tool_build_request($pdo,$uid,$sessionId,$description,$requestedFiles);
  if ($request === null) {
    $lastPlan = coreui_plan_latest($pdo,$uid,$sessionId);
    if ($lastPlan && coreui_plan_is_draft_markdown((string)$lastPlan['markdown'])) {
      coreui_native_task_open('plan_incomplete');
      return 'Der gespeicherte Projektplan ist noch ein unvollstaendiger Entwurf. '
        . 'Ich starte damit keine Dateierstellung und gebe keinen fertigen ZIP-Download vor. '
        . 'Zuerst muss die Planung abgeschlossen und als neue fertige Version gespeichert werden.';
    }
    coreui_native_task_open('build_incomplete');
    if ($lastPlan && coreui_native_plan_source_manifest((string)$lastPlan['markdown']) === null) {
      return 'Der Projektplan enthaelt keine sicher nutzbare Quelldateiliste. '
        . 'Die Planung muss korrigiert werden, bevor Dateien erzeugt werden.';
    }
    return 'Die Projektquellen konnten nicht sicher zusammengestellt werden. '
      . 'Entweder ist die Dateiliste ungueltig oder der gespeicherte Plan '
      . 'ist zu gross fuer einen einzelnen Core-Durchlauf. Die Markdown-Datei bleibt erhalten.';
  }
  // #374 (0.9.28): a resumed run's verified build of exactly this request is never built a second time.
  $reused = coreui_native_build_reuse($pdo,$uid,$sessionId,$turnId,$request);
  if ($reused !== null) return $reused;
  // The build is one journaled step, claimed before the writer starts. #374 (0.9.39): its claim is fenced. The
  // requested file names go on the claim's fence and the job queue records the writer's job with them on the claim,
  // so a lost worker's build is settled later from that job's own record and files, never built a second time.
  $buildStep = coreui_native_step_claim($pdo,$uid,$sessionId,'plan_build',$request);
  if ($buildStep === false) return coreui_native_step_refused();
  if (is_array($buildStep) && !coreui_task_journal_build_request($uid,$sessionId,$buildStep['tool'],$requestedFiles)) {
    coreui_task_journal_finish($pdo,$uid,$sessionId,$buildStep['run'],$buildStep['step'],$buildStep['tool'],'error',
      'build not started 0 files',coreui_native_build_files_receipt(0,[],$requestedFiles));
    return coreui_native_step_refused();
  }
  if (function_exists('coreui_work_record')) {
    coreui_work_record($pdo,'tool','info','Mara hat selbst den Projekt-Writer aufgerufen',
      ['reason'=>'model_requested_project_build']);
  }
  // This authority comes from the verified native tool, not from a user
  // keyword or model-written Python. Retain it only during this callback.
  // The file worker MUST generate inert source files one by one; it may not
  // execute the legacy model-written [PY] project constructor.
  $previousSourceMode = $GLOBALS['COREUI_NATIVE_SOURCE_PROJECT'] ?? null;
  $GLOBALS['COREUI_NATIVE_TOOL_REENTRY'] = true;
  $GLOBALS['COREUI_NATIVE_SOURCE_PROJECT'] = true;
  $response = null;
  $failed = false;
  try {
    $response = $build($request);
  } catch (Throwable $e) {
    error_log('[CoreUI] Native project build failed: '.get_class($e));
    $failed = true;
  } finally {
    unset($GLOBALS['COREUI_NATIVE_TOOL_REENTRY']);
    if ($previousSourceMode === null) unset($GLOBALS['COREUI_NATIVE_SOURCE_PROJECT']);
    else $GLOBALS['COREUI_NATIVE_SOURCE_PROJECT'] = $previousSourceMode;
  }
  $answered = !$failed && is_string($response) && trim($response) !== '';
  // #374 (0.9.28): the build is verified only with the writer's files for this turn: every requested file
  // among them and none partial. Otherwise the turn's work stays open.
  $receipt = coreui_native_build_receipt($uid,$sessionId,$turnId,$requestedFiles);
  $built = $answered && coreui_native_build_verified($receipt);
  if (is_array($buildStep)) {
    coreui_task_journal_finish($pdo,$uid,$sessionId,$buildStep['run'],$buildStep['step'],$buildStep['tool'],
      $built ? 'success' : 'error',
      'build ' . ($built ? 'verified' : 'incomplete') . ' ' . (int)$receipt['file_count'] . ' files',$receipt);
    unset($GLOBALS['COREUI_TASK_BUILD_FENCE']); // no job of this request goes under the claim after its receipt
  }
  if (!$built) coreui_native_task_open('build_incomplete');
  if ($failed) return 'Der Projektauftrag konnte nicht abgeschlossen werden. Es wird kein Download vorgetaeuscht.';
  return $answered ? $response : 'Der Projekt-Writer hat keinen bestaetigten Download geliefert.';
}
