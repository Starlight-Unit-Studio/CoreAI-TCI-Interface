<?php
declare(strict_types=1);

/**
 * #374 (0.9.50): a refused plan with what the Core has to change: the goal (its place in "goals" and its id), the field
 * and the value found. A live run sent the same plan three times and got one general refusal each time, which said
 * nothing it could correct, until the run ended without progress.
 */
final class CoreuiTaskGoalsRefusal extends InvalidArgumentException {
  public function __construct(string $code, public readonly array $detail = []) { parent::__construct($code); }
}

/** Typed obligations are a verification plan, never authorization to execute a tool. */
function coreui_task_goals_normalise(array $input, array $allowed): array {
  // #374 (0.9.43): version 2 adds "covers" on a goal and "context" for the whole plan (coreui_task_goals_cover());
  // the graph itself is the same in both versions.
  // #374 (0.9.50): each refusal has its own code and names the goal, the field and the value (coreui_task_goals_refusal()).
  $version = $input['version'] ?? null;
  if (!in_array($version, [1,2], true)) {
    throw new CoreuiTaskGoalsRefusal('task_goals_version_invalid', ['value'=>$input['version'] ?? null, 'present'=>array_key_exists('version', $input)]);
  }
  $topFields = $version === 2 ? ['version','goals','context'] : ['version','goals'];
  $extra = array_values(array_diff(array_keys($input), $topFields));
  if ($extra !== []) throw new CoreuiTaskGoalsRefusal('task_goals_fields_invalid', ['fields'=>$extra, 'allowed'=>$topFields]);
  if (!is_array($input['goals'] ?? null) || !array_is_list($input['goals']) || $input['goals'] === []) {
    throw new CoreuiTaskGoalsRefusal('task_goals_list_invalid');
  }
  $nodes = [];
  foreach ($input['goals'] as $at => $goal) {
    $fields = ['id','kind','path','input','label','depends_on'];
    if ($version === 2) $fields[] = 'covers';
    $where = ['goal'=>$at + 1];
    if (!is_array($goal) || array_is_list($goal) && $goal !== []) throw new CoreuiTaskGoalsRefusal('task_goal_object_invalid', $where);
    $id = $goal['id'] ?? null;
    if (is_string($id) && preg_match('~^[a-zA-Z][a-zA-Z0-9_-]{0,63}$~D', $id) === 1) $where['id'] = $id;
    $extra = array_values(array_diff(array_keys($goal), $fields));
    if ($extra !== []) throw new CoreuiTaskGoalsRefusal('task_goal_fields_invalid', $where + ['fields'=>$extra, 'allowed'=>$fields]);
    $kind = $goal['kind'] ?? null;
    $label = $goal['label'] ?? '';
    if (!isset($where['id']) || str_starts_with((string)$id, '__')) {
      throw new CoreuiTaskGoalsRefusal('task_goal_id_invalid', ['goal'=>$at + 1, 'value'=>$id, 'present'=>array_key_exists('id', $goal)]);
    }
    if (isset($nodes[$id])) throw new CoreuiTaskGoalsRefusal('task_goal_id_duplicate', $where);
    if (!in_array($kind, ['file','readback','check','http'], true)) {
      throw new CoreuiTaskGoalsRefusal('task_goal_kind_invalid', $where + ['value'=>$kind, 'present'=>array_key_exists('kind', $goal)]);
    }
    if (!is_string($label) || preg_match('//u', $label) !== 1 || mb_strlen($label) > 240
        || preg_match('~[\x00-\x1f\x7f<>]~u', $label) === 1) throw new CoreuiTaskGoalsRefusal('task_goal_label_invalid', $where);
    $deps = $goal['depends_on'] ?? [];
    if (!is_array($deps) || !array_is_list($deps)) throw new CoreuiTaskGoalsRefusal('task_goal_dependencies_invalid', $where + ['value'=>$deps]);
    foreach ($deps as $dep) {
      if (!is_string($dep) || $dep === $id || preg_match('~^[a-zA-Z][a-zA-Z0-9_-]{0,63}$~D', $dep) !== 1) {
        throw new CoreuiTaskGoalsRefusal('task_goal_dependencies_invalid', $where + ['value'=>$dep, 'self'=>$dep === $id]);
      }
    }
    $labels=['file'=>'Datei vorhanden','readback'=>'Dateistand gelesen','check'=>'Pruefung bestanden','http'=>'Vorschau erreichbar'];
    $node = ['id'=>$id,'kind'=>$kind,'label'=>$labels[$kind],'depends_on'=>array_values(array_unique($deps))];
    $where['kind'] = $kind;
    if (in_array($kind, ['file','readback'], true)) {
      if (!in_array('pfile_read', $allowed, true)) throw new CoreuiTaskGoalsRefusal('task_goal_tool_unavailable', $where);
      if (isset($goal['input'])) throw new CoreuiTaskGoalsRefusal('task_goal_input_extra', $where);
      if (!is_string($goal['path'] ?? null)) throw new CoreuiTaskGoalsRefusal('task_goal_path_missing', $where);
      try { $node['path'] = coreui_pfiles_path($goal['path']); }
      catch (InvalidArgumentException $e) {
        throw new CoreuiTaskGoalsRefusal($e->getMessage() === 'unsupported_type' ? 'task_goal_path_type' : 'task_goal_path_invalid',
          $where + ['value'=>$goal['path']]);
      }
    } else {
      $tool = $kind === 'check' ? 'prun' : 'pserver_fetch';
      if (!in_array($tool, $allowed, true)) throw new CoreuiTaskGoalsRefusal('task_goal_tool_unavailable', $where);
      if (isset($goal['path'])) throw new CoreuiTaskGoalsRefusal('task_goal_path_extra', $where);
      if (!is_string($goal['input'] ?? null) || trim($goal['input']) === '') throw new CoreuiTaskGoalsRefusal('task_goal_input_missing', $where);
      if (preg_match('~[\x00\r\n]~', $goal['input']) === 1) throw new CoreuiTaskGoalsRefusal('task_goal_input_lines', $where);
      // Input is used only to establish identity; commands/output are not journal metadata.
      $node['tool'] = $tool;
      $node['input_sha256'] = hash('sha256', $tool . "\n" . trim($goal['input']));
    }
    $nodes[$id] = $node;
  }
  // Server barriers avoid a quadratic graph when a task has many files and checks.
  $fileIds = array_keys(array_filter($nodes, static fn(array $g): bool => in_array($g['kind'], ['file','readback'], true)));
  $checkIds = array_keys(array_filter($nodes, static fn(array $g): bool => $g['kind'] === 'check'));
  $hasHttp = count(array_filter($nodes, static fn(array $g): bool => $g['kind'] === 'http')) > 0;
  if ($fileIds !== [] && ($checkIds !== [] || $hasHttp)) {
    $nodes['__current_files'] = ['id'=>'__current_files','kind'=>'barrier','label'=>'Aktuelle Dateinachweise','depends_on'=>$fileIds];
  }
  if ($hasHttp && $checkIds !== []) {
    $nodes['__checks'] = ['id'=>'__checks','kind'=>'barrier','label'=>'Aktuelle Pruefungen','depends_on'=>$checkIds];
  }
  foreach ($nodes as &$node) {
    if (in_array($node['kind'], ['check','http'], true) && isset($nodes['__current_files'])) $node['depends_on'][] = '__current_files';
    if ($node['kind'] === 'http' && isset($nodes['__checks'])) $node['depends_on'][] = '__checks';
    $node['depends_on'] = array_values(array_unique($node['depends_on']));
  }
  unset($node);
  // Kahn ordering is iterative and linear in nodes/edges, with no total project-size cap.
  $indegree=[]; $children=[]; $queue=[];
  foreach ($nodes as $id=>$node) {
    $indegree[$id]=count($node['depends_on']);
    if ($indegree[$id]===0) $queue[]=$id;
    foreach ($node['depends_on'] as $dep) {
      if (!isset($nodes[$dep])) throw new CoreuiTaskGoalsRefusal('task_goal_dependency_missing', ['id'=>$id, 'value'=>$dep]);
      $children[$dep][]=$id;
    }
  }
  $ordered=[];
  for($i=0;$i<count($queue);$i++) {
    $id=$queue[$i]; $ordered[]=$nodes[$id];
    foreach ($children[$id] ?? [] as $child) if (--$indegree[$child]===0) $queue[]=$child;
  }
  if (count($ordered)!==count($nodes)) throw new CoreuiTaskGoalsRefusal('task_goal_cycle');
  return ['version'=>1,'goals'=>$ordered];
}

/** #374 (0.9.43): a refused coverage map, with the parts of the request or the quote the Core has to fix. */
final class CoreuiTaskGoalsCoverage extends InvalidArgumentException {
  public function __construct(string $code, public readonly array $detail = []) { parent::__construct($code); }
}

/** #374 (0.9.43): the most parts a request is cut into (coreui_task_goals_parts()). */
const COREUI_TASK_GOALS_MAX_PARTS = 60;

/** #374 (0.9.43): text compared with every run of white space as one space. */
function coreui_task_goals_norm(string $text): string {
  return trim((string)preg_replace('~[\s\p{Z}]+~u', ' ', $text));
}

/**
 * #374 (0.9.43): the parts of a person's request, cut by its structure only, never by the words of a language:
 * a fenced code block is one part; other text is cut at line breaks and after a sentence end (. ! ? ; or an
 * ellipsis followed by a space, or a full-width 。！？； directly). A part needs a letter; a bullet, a number or
 * punctuation alone asks for nothing. 'text' is the request with every run of white space as one space and its
 * parts joined by one space; each part has its byte range in it. At most COREUI_TASK_GOALS_MAX_PARTS parts: beyond
 * that, the parts between the first 30 and the last 29 form one part.
 */
function coreui_task_goals_parts(string $request): array {
  $request = str_replace(["\r\n", "\r"], "\n", $request);
  if (preg_match('//u', $request) !== 1) return ['text'=>'','parts'=>[]];
  $sentences = static fn(string $chunk): array => preg_split('~\n+|(?<=[.!?;\x{2026}])[ \t\x{00A0}]+|(?<=[\x{3002}\x{FF01}\x{FF1F}\x{FF1B}])~u',
    $chunk, -1, PREG_SPLIT_NO_EMPTY) ?: [];
  $pieces = []; $offset = 0;
  preg_match_all('~```[\s\S]*?(?:```|\z)~u', $request, $blocks, PREG_OFFSET_CAPTURE);
  foreach ($blocks[0] as [$block, $at]) {
    array_push($pieces, ...$sentences(substr($request, $offset, $at - $offset)));
    $pieces[] = $block;
    $offset = $at + strlen($block);
  }
  array_push($pieces, ...$sentences(substr($request, $offset)));
  $text = ''; $parts = [];
  foreach ($pieces as $piece) {
    $norm = coreui_task_goals_norm($piece);
    if ($norm === '') continue;
    if ($text !== '') $text .= ' ';
    $start = strlen($text);
    $text .= $norm;
    if (preg_match('~\p{L}~u', $norm) === 1) $parts[] = ['start'=>$start, 'end'=>strlen($text), 'text'=>$norm];
  }
  // A long pasted text stays a bounded map: the first and the last parts (where a request names what it wants) stay
  // parts of their own, everything between them is one part.
  if (count($parts) > COREUI_TASK_GOALS_MAX_PARTS) {
    $head = intdiv(COREUI_TASK_GOALS_MAX_PARTS, 2); $tail = COREUI_TASK_GOALS_MAX_PARTS - $head - 1;
    $from = $parts[$head]['start']; $to = $parts[count($parts) - $tail - 1]['end'];
    $parts = array_merge(array_slice($parts, 0, $head), [['start'=>$from, 'end'=>$to, 'text'=>substr($text, $from, $to - $from)]],
      array_slice($parts, -$tail));
  }
  foreach ($parts as $i => $part) $parts[$i] = ['id'=>'T' . ($i + 1)] + $part;
  return ['text'=>$text, 'parts'=>$parts];
}

/** #374 (0.9.43): the digest of a request's parts, so a stored map is used only with the parts it was made for. */
function coreui_task_goals_parts_sha(array $parts): string {
  return hash('sha256', json_encode(array_column($parts, 'text'), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
}

/**
 * #374 (0.9.43): the byte range of one quote in the request text: an exact passage that occurs once, or
 * {"from": passage, "to": passage} from the first one (which occurs once) to the end of the next "to" after it.
 */
function coreui_task_goals_span(string $text, mixed $item): array {
  $find = static function (mixed $quote, int $from, bool $once) use ($text): array {
    $q = is_string($quote) && preg_match('//u', $quote) === 1 ? coreui_task_goals_norm($quote) : '';
    if ($q === '' || preg_match('~[\p{L}\p{N}]~u', $q) !== 1) throw new CoreuiTaskGoalsCoverage('task_goal_quote_invalid');
    $at = strpos($text, $q, $from);
    if ($at === false) throw new CoreuiTaskGoalsCoverage('task_goal_quote_missing', ['quote'=>$q]);
    if ($once && strpos($text, $q, $at + 1) !== false) throw new CoreuiTaskGoalsCoverage('task_goal_quote_ambiguous', ['quote'=>$q]);
    return [$at, $at + strlen($q)];
  };
  if (is_array($item)) {
    if (array_diff(array_keys($item), ['from','to']) !== [] || !array_key_exists('from', $item) || !array_key_exists('to', $item)) {
      throw new CoreuiTaskGoalsCoverage('task_goal_quote_invalid');
    }
    [$start, $fromEnd] = $find($item['from'], 0, true);
    return [$start, $find($item['to'], $fromEnd, false)[1]];
  }
  return $find($item, 0, true);
}

/**
 * #374 (0.9.43): the plan's map onto the person's request. Every part of the request (coreui_task_goals_parts) is
 * met by a goal that quotes it in "covers" or is named in "context" as asking for no checkable result (a greeting,
 * background, a question answered in the reply); at least one part is met by a goal. The Core's quotes are
 * checked against the request and stored only as part numbers; the decision which part a goal meets stays the
 * Core's, the server makes sure that none is left out. Refused with the parts or the quote to fix.
 */
function coreui_task_goals_cover(array $input, array $manifest, string $request): array {
  if (($input['version'] ?? null) !== 2) throw new CoreuiTaskGoalsCoverage('task_goals_coverage_missing');
  ['text'=>$text, 'parts'=>$parts] = coreui_task_goals_parts($request);
  $resolve = static function (mixed $list) use ($text, $parts): array {
    if (!is_array($list) || !array_is_list($list) || $list === []) throw new CoreuiTaskGoalsCoverage('task_goal_quote_invalid');
    $ids = [];
    foreach ($list as $item) {
      [$start, $end] = coreui_task_goals_span($text, $item);
      $hit = [];
      foreach ($parts as $part) if ($part['start'] < $end && $start < $part['end']) $hit[] = $part['id'];
      if ($hit === []) throw new CoreuiTaskGoalsCoverage('task_goal_quote_no_part', ['quote'=>substr($text, $start, $end - $start)]);
      array_push($ids, ...$hit);
    }
    return array_values(array_unique($ids));
  };
  $byGoal = []; $covered = [];
  foreach ($input['goals'] as $goal) {
    if (!is_array($goal) || !array_key_exists('covers', $goal)) continue;
    $byGoal[(string)$goal['id']] = $resolve($goal['covers']);
    foreach ($byGoal[(string)$goal['id']] as $id) $covered[$id] = true;
  }
  $context = ($input['context'] ?? []) === [] ? [] : $resolve($input['context']);
  $missing = [];
  foreach ($parts as $part) {
    if (!isset($covered[$part['id']]) && !in_array($part['id'], $context, true)) $missing[] = ['id'=>$part['id'], 'text'=>$part['text']];
  }
  if ($missing !== []) throw new CoreuiTaskGoalsCoverage('task_goals_coverage_incomplete', ['parts'=>$missing]);
  if ($parts !== [] && $covered === []) throw new CoreuiTaskGoalsCoverage('task_goals_coverage_empty');
  $order = array_flip(array_column($parts, 'id'));
  $sort = static function (array $ids) use ($order): array { usort($ids, static fn(string $a, string $b): int => $order[$a] <=> $order[$b]); return $ids; };
  foreach ($manifest['goals'] as &$node) {
    if (isset($byGoal[$node['id']])) $node['covers'] = $sort($byGoal[$node['id']]);
  }
  unset($node);
  return ['version'=>2, 'goals'=>$manifest['goals'], 'request'=>['parts'=>count($parts),
    'parts_sha256'=>coreui_task_goals_parts_sha($parts),
    'context'=>$sort(array_values(array_filter($context, static fn(string $id): bool => !isset($covered[$id]))))]];
}

/** #374 (0.9.43): the Core's words for a refused plan, naming what to fix (pure). */
function coreui_task_goals_refusal(Throwable $e): string {
  $quote = static fn(string $q): string => '«' . (mb_strlen($q) > 160 ? mb_substr($q, 0, 160) . '…' : $q) . '»';
  $detail = $e instanceof CoreuiTaskGoalsCoverage || $e instanceof CoreuiTaskGoalsRefusal ? $e->detail : [];
  // #374 (0.9.50): a value the Core sent, short and on one line, so it sees what the server read.
  $shown = static function (mixed $value): string {
    $text = is_string($value) && preg_match('//u', $value) === 1 ? $value
      : (string)(json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) ?: '?');
    $text = trim((string)preg_replace('~[\x00-\x1f\x7f]+~u', ' ', $text));
    return '«' . (mb_strlen($text) > 60 ? mb_substr($text, 0, 60) . '…' : $text) . '»';
  };
  $names = static fn(array $list): string => implode(', ', array_map(static fn(mixed $f): string => '"' . (string)$f . '"', $list));
  $goal = 'Ziel ' . (int)($detail['goal'] ?? 0) . (isset($detail['id']) ? ' ' . $shown($detail['id']) : '');
  $none = 'Die Auftragsziele wurden nicht gespeichert: ';
  $again = ' Korrigiere das und lege die Ziele erneut fest.';
  if ($e instanceof JsonException) {
    return $none . 'Der Block ist kein gueltiges JSON (' . $shown($e->getMessage()) . '). Sende genau ein JSON-Objekt, '
      . 'ohne Kommentare und ohne Komma nach dem letzten Eintrag.' . $again;
  }
  return match ($e->getMessage()) {
    'task_goals_coverage_missing' => 'Die Auftragsziele wurden nicht gespeichert: Der Server verlangt version 2 mit "covers" '
      . '(woertliche Zitate der Teile deines Auftrags, die ein Ziel erfuellt) und "context" (Teile ohne pruefbares Ergebnis). '
      . 'Lege sie wie im Beispiel erneut fest.',
    'task_goals_coverage_incomplete' => 'Die Auftragsziele wurden nicht gespeichert: Diese Teile des Auftrags sind keinem Ziel '
      . 'und nicht dem Kontext zugeordnet: ' . implode('; ', array_map(static fn(array $p): string => $p['id'] . ' ' . $quote($p['text']),
        $detail['parts'] ?? [])) . '. Zitiere jeden Teil in "covers" des Ziels, das ihn erfuellt, oder in "context", wenn er kein '
      . 'pruefbares Ergebnis verlangt, und lege die Ziele erneut fest.',
    'task_goals_coverage_empty' => 'Die Auftragsziele wurden nicht gespeichert: Kein Ziel erfuellt einen Teil des Auftrags. '
      . 'Zitiere in "covers" die Teile, die das Ziel erfuellt.',
    'task_goal_quote_missing' => 'Die Auftragsziele wurden nicht gespeichert: Das Zitat ' . $quote((string)($detail['quote'] ?? ''))
      . ' steht nicht woertlich im Auftrag. Zitiere den Auftrag genau.',
    'task_goal_quote_ambiguous' => 'Die Auftragsziele wurden nicht gespeichert: Das Zitat ' . $quote((string)($detail['quote'] ?? ''))
      . ' steht mehrmals im Auftrag. Zitiere mehr Worte, damit es eindeutig ist.',
    'task_goal_quote_no_part' => 'Die Auftragsziele wurden nicht gespeichert: Das Zitat ' . $quote((string)($detail['quote'] ?? ''))
      . ' trifft keinen Teil des Auftrags mit Worten. Zitiere die Worte des Teils.',
    'task_goal_quote_invalid' => 'Die Auftragsziele wurden nicht gespeichert: "covers" und "context" brauchen eine Liste woertlicher '
      . 'Zitate (Text mit Worten) oder {"from":"Anfang","to":"Ende"} fuer einen langen Abschnitt.',
    // #374 (0.9.50): the plan's own form, with the goal and the value found.
    'task_goals_object_invalid' => $none . 'Der Block muss ein JSON-Objekt sein: {"version":2,"goals":[...],"context":[...]}.' . $again,
    'task_goals_version_invalid' => $none . '"version" muss die Zahl 2 sein, ohne Anfuehrungszeichen (gefunden: '
      . (!empty($detail['present']) ? $shown($detail['value'] ?? null) : 'kein "version"') . ').' . $again,
    'task_goals_fields_invalid' => $none . 'Auf oberster Ebene sind nur ' . $names((array)($detail['allowed'] ?? [])) . ' erlaubt, nicht '
      . $names((array)($detail['fields'] ?? [])) . '.' . $again,
    'task_goals_list_invalid' => $none . '"goals" muss eine nicht leere Liste von Zielen sein.' . $again,
    'task_goal_object_invalid' => $none . $goal . ' ist kein Objekt mit "id" und "kind".' . $again,
    'task_goal_fields_invalid' => $none . $goal . ' hat Felder, die es nicht gibt: ' . $names((array)($detail['fields'] ?? []))
      . '. Ein Ziel hat nur ' . $names((array)($detail['allowed'] ?? [])) . '.' . $again,
    'task_goal_id_invalid' => $none . $goal . ': "id" muss mit einem Buchstaben beginnen und darf nur Buchstaben, Ziffern, "_" und "-" '
      . 'enthalten, hoechstens 64 Zeichen (gefunden: ' . (!empty($detail['present']) ? $shown($detail['value'] ?? null) : 'keine "id"') . ').' . $again,
    'task_goal_id_duplicate' => $none . $goal . ': Diese "id" hat schon ein anderes Ziel. Jedes Ziel braucht eine eigene "id".' . $again,
    'task_goal_kind_invalid' => $none . $goal . ': "kind" muss "file", "readback", "check" oder "http" sein (gefunden: '
      . (!empty($detail['present']) ? $shown($detail['value'] ?? null) : 'kein "kind"') . ').' . $again,
    'task_goal_label_invalid' => $none . $goal . ': "label" muss ein kurzer Text in einer Zeile sein, ohne spitze Klammern und '
      . 'hoechstens 240 Zeichen.' . $again,
    'task_goal_dependencies_invalid' => $none . $goal . ': "depends_on" muss eine Liste der "id"s anderer Ziele sein'
      . (!empty($detail['self']) ? ', nicht die eigene' : '') . ' (gefunden: ' . $shown($detail['value'] ?? null) . ').' . $again,
    'task_goal_dependency_missing' => $none . 'Ziel ' . $shown($detail['id'] ?? '') . ' haengt von ' . $shown($detail['value'] ?? '')
      . ' ab, aber kein Ziel hat diese "id".' . $again,
    'task_goal_cycle' => $none . 'Die Ziele haengen in "depends_on" im Kreis voneinander ab. Kein Ziel darf ueber andere Ziele von '
      . 'sich selbst abhaengen.' . $again,
    'task_goal_tool_unavailable' => $none . $goal . ': Ein Ziel der Art "' . (string)($detail['kind'] ?? '') . '" ist in diesem Auftrag '
      . 'nicht moeglich, weil das Werkzeug fuer seinen Nachweis nicht verfuegbar ist. Lass es weg.' . $again,
    'task_goal_path_missing' => $none . $goal . ': Ein Ziel der Art "file" oder "readback" braucht "path" mit dem Pfad der Datei '
      . 'im Projekt.' . $again,
    'task_goal_input_extra' => $none . $goal . ': Ein Ziel der Art "file" oder "readback" hat nur "path", kein "input".' . $again,
    'task_goal_path_invalid' => $none . $goal . ': ' . $shown($detail['value'] ?? '') . ' ist kein Pfad im Projekt (relativ, ohne '
      . '"..", hoechstens acht Ordner tief).' . $again,
    'task_goal_path_type' => $none . $goal . ': ' . $shown($detail['value'] ?? '') . ' hat keine Dateiendung, die das Projekt '
      . 'speichert.' . $again,
    'task_goal_path_extra' => $none . $goal . ': Ein Ziel der Art "check" oder "http" hat nur "input", kein "path".' . $again,
    'task_goal_input_missing' => $none . $goal . ': Ein Ziel der Art "check" braucht in "input" den Pruefbefehl, ein Ziel der Art '
      . '"http" den Pfad der Vorschau wie "/".' . $again,
    'task_goal_input_lines' => $none . $goal . ': "input" muss eine einzige Zeile sein.' . $again,
    // #374 (0.9.50): refusals the plan cannot fix; the Core must not send it again.
    'task_goals_locked' => 'Fuer diesen Auftrag sind die Ziele schon festgelegt und lassen sich nicht mehr aendern. Lege keine neuen '
      . 'Ziele fest, sondern erfuelle die festgelegten und weise sie mit den Werkzeugen nach.',
    'task_goals_run_inactive', 'task_step_closed' => 'Die Auftragsziele wurden nicht gespeichert, weil dieser Auftrag oder sein '
      . 'Arbeitsschritt schon beendet ist. Lege sie nicht erneut fest.',
    default => 'Der Arbeitsplan konnte nicht bestaetigt werden. Nur erlaubte Ziele mit passenden Abhaengigkeiten fuer die aktive Aufgabe verwenden.',
  };
}

/**
 * #374 (0.9.50): the reason a refused plan's step shows in the details: its own code, so a screenshot of the work
 * timeline names what was refused; the general reason only for an error this file does not know (pure).
 */
function coreui_task_goals_refusal_reason(Throwable $e): string {
  if ($e instanceof JsonException) return 'task_goals_json_invalid';
  $code = $e->getMessage();
  return $e instanceof InvalidArgumentException || $e instanceof RuntimeException
    ? (preg_match('~\A(?:task_goals?_[a-z0-9_]{1,40}|task_step_closed)\z~D', $code) === 1 ? $code : 'task_goals_invalid')
    : 'task_goals_invalid';
}

/** #374 (0.9.43): the request's parts and the goals that meet them, for the Core after a saved plan (pure). */
function coreui_task_goals_parts_note(array $manifest, string $request): string {
  if (!is_array($manifest['request'] ?? null)) return '';
  $parts = coreui_task_goals_parts($request)['parts'];
  if ($parts === [] || !hash_equals((string)$manifest['request']['parts_sha256'], coreui_task_goals_parts_sha($parts))) return '';
  $map = [];
  foreach ((array)$manifest['goals'] as $goal) foreach ((array)($goal['covers'] ?? []) as $id) $map[$id][] = (string)$goal['id'];
  $lines = [];
  foreach ($parts as $part) {
    $text = mb_strlen($part['text']) > 160 ? mb_substr($part['text'], 0, 160) . '…' : $part['text'];
    $lines[] = $part['id'] . ' «' . $text . '»: ' . (isset($map[$part['id']]) ? implode(', ', $map[$part['id']]) : 'Kontext');
  }
  return "\nTeile des Auftrags und ihre Ziele:\n" . implode("\n", $lines);
}

/** Evaluate only server receipts and current owner-scoped file facts, never model status prose. */
function coreui_task_goals_evaluate(array $manifest, array $receipts, array $files): array {
  $byFile=[]; $byCall=[];
  usort($receipts,static fn(array $a,array $b): int => (int)($a['step_no'] ?? 0)<=> (int)($b['step_no'] ?? 0));
  foreach ($receipts as $receipt) {
    $proof=is_array($receipt['proof'] ?? null) ? $receipt['proof'] : [];
    if (is_string($proof['file_path'] ?? null)) $byFile[$proof['file_path']][]=$receipt;
    $byCall[(string)($receipt['tool_name'] ?? '') . ':' . (string)($receipt['input_sha256'] ?? '')][]=$receipt;
  }
  $states = [];
  foreach ((array)($manifest['goals'] ?? []) as $goal) {
    $id = (string)($goal['id'] ?? '');
    $state = ['id'=>$id,'status'=>'open','step'=>0,'reason'=>'proof_missing'];
    // #374 (0.9.43): what the goal is, for the Core's repair and the resumed run (server-owned fields only).
    $what = ['kind'=>(string)($goal['kind'] ?? '')] + (isset($goal['path']) ? ['path'=>(string)$goal['path']] : []);
    $after = 0;
    foreach ((array)($goal['depends_on'] ?? []) as $dep) {
      if (($states[$dep]['status'] ?? '') !== 'verified') { $state['reason'] = 'dependency_open'; break; }
      $after = max($after, (int)$states[$dep]['step']);
    }
    if ($state['reason'] === 'dependency_open') { $states[$id] = $state + $what; continue; }
    if (($goal['kind'] ?? '') === 'barrier') {
      $states[$id]=['id'=>$id,'status'=>'verified','step'=>$after,'reason'=>'dependencies_verified'] + $what; continue;
    }
    $candidates=in_array($goal['kind'] ?? '', ['file','readback'], true)
      ? ($byFile[(string)($goal['path'] ?? '')] ?? [])
      : ($byCall[(string)($goal['tool'] ?? '') . ':' . (string)($goal['input_sha256'] ?? '')] ?? []);
    foreach ($candidates as $receipt) {
      if ((int)($receipt['step_no'] ?? 0) <= $after) continue;
      if (in_array($goal['kind'] ?? '', ['check','http'], true)
          && ($receipt['tool_name'] ?? '') === ($goal['tool'] ?? null)
          && ($receipt['input_sha256'] ?? '') === ($goal['input_sha256'] ?? null)) {
        $state = ['id'=>$id,'status'=>'open','step'=>0,'reason'=>'latest_proof_failed'];
      }
      if (($receipt['state'] ?? '') !== 'verified') continue;
      $proof = is_array($receipt['proof'] ?? null) ? $receipt['proof'] : [];
      if (($proof['verified'] ?? false) !== true) continue;
      $kind = $goal['kind'] ?? '';
      $pass = false;
      if ($kind === 'file' || $kind === 'readback') {
        $path = (string)($goal['path'] ?? '');
        $file = $files[$path] ?? null;
        $tools = $kind === 'readback' ? ['pfile_read'] : ['pfile_write','pfile_edit','pfile_read'];
        $pass = is_array($file) && in_array($receipt['tool_name'] ?? '', $tools, true)
          && ($proof['file_path'] ?? null) === $path
          && preg_match('~^[a-f0-9]{64}$~D', (string)($file['sha256'] ?? '')) === 1
          && ($proof['file_sha256'] ?? null) === $file['sha256']
          && (int)($proof['file_revision'] ?? 0) > 0
          && (int)$proof['file_revision'] === (int)($file['revision'] ?? 0);
      } elseif (($receipt['tool_name'] ?? '') === ($goal['tool'] ?? null)
          && ($receipt['input_sha256'] ?? '') === ($goal['input_sha256'] ?? null)) {
        $pass = $kind === 'check' ? isset($proof['exit_code']) && $proof['exit_code'] === 0
          : ($kind === 'http' && isset($proof['http_code']) && is_int($proof['http_code'])
            && $proof['http_code'] >= 200 && $proof['http_code'] < 400);
      }
      if ($pass && (!in_array($kind, ['file','readback'], true) || $state['status'] !== 'verified')) $state = ['id'=>$id,'status'=>'verified','step'=>(int)$receipt['step_no'],'reason'=>'server_receipt'];
    }
    $states[$id] = $state + $what;
  }
  $complete = $states !== [] && count(array_filter($states, static fn(array $s): bool => $s['status'] === 'verified')) === count($states);
  $result = ['complete'=>$complete,'goals'=>array_values($states)];
  // #374 (0.9.43): each part of the request: verified once every goal that meets it is, context when the Core
  // named it as asking for no checkable result, open otherwise.
  $request = $manifest['request'] ?? null;
  if (is_array($request)) {
    $map = [];
    foreach ((array)($manifest['goals'] ?? []) as $goal) foreach ((array)($goal['covers'] ?? []) as $part) $map[(string)$part][] = (string)$goal['id'];
    $context = array_flip(array_map('strval', (array)($request['context'] ?? [])));
    $result['parts'] = [];
    for ($i = 1, $n = max(0, (int)($request['parts'] ?? 0)); $i <= $n; $i++) {
      $part = 'T' . $i; $goals = $map[$part] ?? [];
      $open = array_filter($goals, static fn(string $g): bool => ($states[$g]['status'] ?? '') !== 'verified');
      $result['parts'][] = ['id'=>$part, 'status'=>$goals === [] ? (isset($context[$part]) ? 'context' : 'open')
        : ($open === [] ? 'verified' : 'open'), 'goals'=>$goals];
    }
  }
  return $result;
}

/**
 * #374 (0.9.43): the Core's instruction when it wants to finish while registered goals have no current proof (pure).
 * $progress is coreui_task_goals_progress(); part texts are there only when they still fit the stored map.
 */
function coreui_task_open_goals_repair(array $progress): string {
  $kinds = ['file'=>'Datei', 'readback'=>'Datei gelesen', 'check'=>'Pruefung', 'http'=>'Vorschau'];
  $why = ['proof_missing'=>'noch kein aktueller Nachweis', 'dependency_open'=>'wartet auf ein offenes Ziel davor',
    'latest_proof_failed'=>'zuletzt fehlgeschlagen'];
  $lines = [];
  foreach ((array)($progress['goals'] ?? []) as $goal) {
    if (!is_array($goal) || ($goal['status'] ?? '') === 'verified' || !isset($kinds[$goal['kind'] ?? ''])) continue;
    $lines[] = '- ' . $goal['id'] . ' (' . $kinds[$goal['kind']] . (isset($goal['path']) ? ': ' . $goal['path'] : '') . '): '
      . ($why[$goal['reason'] ?? ''] ?? 'noch kein aktueller Nachweis');
  }
  if ($lines === []) return '';
  $parts = [];
  foreach ((array)($progress['parts'] ?? []) as $part) {
    if (is_array($part) && ($part['status'] ?? '') === 'open') {
      $parts[] = $part['id'] . (isset($part['text']) ? ' «' . $part['text'] . '»' : '');
    }
  }
  return "\n\n[CoreAI] Du willst den Auftrag abschliessen, aber diese Auftragsziele haben noch keinen aktuellen Nachweis:\n"
    . implode("\n", $lines) . "\n"
    . ($parts !== [] ? 'Damit sind diese Teile des Auftrags noch offen: ' . implode('; ', $parts) . ".\n" : '')
    . 'Liefere jetzt den naechsten Werkzeugmarker, der den fehlenden Nachweis bringt: die Datei schreiben oder lesen, '
    . 'die festgelegte Pruefung mit genau ihrem Befehl ausfuehren oder die Vorschau abrufen. Die Ziele selbst bleiben, '
    . 'wie sie festgelegt sind. Kannst du eines mit den erlaubten Werkzeugen nicht erreichen, antworte mit '
    . '[COREUI_TASK_BLOCKED] und nenne die Ursache.\n';
}

/**
 * #374 (0.9.44): the Core's instruction when it wants to finish a run that wrote or changed project files without
 * registered goals (pure). $missing is coreui_task_goals_missing(): the parts of the request with their words.
 */
function coreui_task_goals_missing_repair(array $missing): string {
  $parts = [];
  foreach ((array)($missing['parts'] ?? []) as $part) {
    if (is_array($part) && is_string($part['id'] ?? null) && is_string($part['text'] ?? null)) {
      $parts[] = '- ' . $part['id'] . ' «' . $part['text'] . '»';
    }
  }
  return "\n\n[CoreAI] Du hast in diesem Auftrag Projektdateien geschrieben oder geaendert, aber keine Auftragsziele "
    . 'festgelegt. Ein solcher Auftrag gilt erst als abgeschlossen, wenn seine Ziele festgelegt sind und jedes einen '
    . 'aktuellen Nachweis hat. Lege sie jetzt mit [AUFTRAGSZIELE] fest, wie im Werkzeugmenue beschrieben: die Dateien, '
    . 'Pruefungen und die Vorschau, die der Auftrag verlangt. '
    . ($parts !== [] ? "Ordne dabei jeden dieser Teile des Auftrags mit einem woertlichen Zitat in \"covers\" einem Ziel "
      . "oder in \"context\" dem Kontext zu:\n" . implode("\n", $parts) . "\n" : "Der Auftrag hat keinen Teil mit Worten, den du zuordnen musst.\n")
    . 'Schon bestaetigte Schritte dieses Auftrags zaehlen als Nachweis, solange der Dateistand aktuell ist. Kannst du '
    . 'die Ziele nicht festlegen, antworte mit [COREUI_TASK_BLOCKED] und nenne die Ursache.' . "\n";
}

/**
 * #374 (0.9.47): a plan from the steps this run has already proven, for a Core that answered the request for its plan
 * without one (pure). $files are the project files its verified writes and edits left (coreui_task_goals_missing());
 * $steps are the loop's steps, of which the checks and preview calls whose latest run passed count. Version 2 without
 * "covers": which part of the request a goal meets stays the Core's to say. Null when nothing is proven, or when the
 * goals tool could not take a goal (its tool is not allowed in this run).
 */
function coreui_task_goals_draft(array $files, array $steps, array $allowed): ?array {
  $goals = [];
  $usable = static fn(string $text): bool => $text !== '' && mb_strlen($text) <= 512 && preg_match('//u', $text) === 1
    && preg_match('~[\x00-\x1f\x7f]~', $text) !== 1 && stripos($text, 'AUFTRAGSZIELE') === false;
  if (in_array('pfile_read', $allowed, true)) {
    foreach (array_values(array_unique(array_filter($files, 'is_string'))) as $path) {
      if ($usable($path)) $goals[] = ['id'=>'datei_' . (count($goals) + 1), 'kind'=>'file', 'path'=>$path];
    }
  }
  $latest = [];
  foreach ($steps as $step) {
    $tool = is_array($step) ? (string)($step['tool'] ?? '') : '';
    if (!in_array($tool, COREUI_TASK_CHECK_TOOLS, true) || !in_array($tool, $allowed, true)) continue;
    $input = trim((string)($step['input'] ?? ''));
    if (!$usable($input)) continue;
    $outcome = (string)($step['outcome'] ?? '');
    $passed = in_array((string)($step['state'] ?? ''), ['success','verified'], true)
      && ($tool === 'prun' ? $outcome === 'Exitcode 0' : preg_match('~^HTTP [23]\d\d$~', $outcome) === 1);
    // The latest run of a call decides, in the order of the latest runs.
    unset($latest[$tool . "\n" . $input]);
    $latest[$tool . "\n" . $input] = ['tool'=>$tool, 'input'=>$input, 'passed'=>$passed];
  }
  $count = ['check'=>0, 'http'=>0];
  foreach ($latest as $call) {
    if (!$call['passed']) continue;
    $kind = $call['tool'] === 'prun' ? 'check' : 'http';
    $goals[] = ['id'=>($kind === 'check' ? 'pruefung_' : 'vorschau_') . ++$count[$kind], 'kind'=>$kind, 'input'=>$call['input']];
  }
  return $goals !== [] ? ['version'=>2, 'goals'=>$goals] : null;
}

/**
 * #374 (0.9.47): the second request for the plan, with the draft ready to send (pure). The Core only adds which goal
 * meets which part of the request; $missing is coreui_task_goals_missing().
 */
function coreui_task_goals_draft_repair(array $draft, array $missing): string {
  $parts = [];
  foreach ((array)($missing['parts'] ?? []) as $part) {
    if (is_array($part) && is_string($part['id'] ?? null) && is_string($part['text'] ?? null)) {
      $parts[] = '- ' . $part['id'] . ' «' . $part['text'] . '»';
    }
  }
  return "\n\n[CoreAI] Deine Antwort enthielt keine Auftragsziele, deshalb bleibt der Auftrag offen. CoreAI hat sie aus "
    . 'deinen bestaetigten Schritten vorbereitet (geschriebene Dateien, bestandene Pruefungen, abgerufene Vorschau):' . "\n"
    . '[AUFTRAGSZIELE]' . json_encode($draft, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . '[/AUFTRAGSZIELE]' . "\n"
    . 'Antworte jetzt nur mit diesem Block. '
    . ($parts !== [] ? 'Ergaenze darin die Zuordnung: Gib jedem Ziel, das einen Teil des Auftrags nachweist, "covers" mit dem '
      . 'woertlichen Zitat dieses Teils, und setze Teile ohne pruefbares Ergebnis (ein Gruss, eine Frage) als Liste in '
      . "\"context\". Diese Teile musst du zuordnen:\n" . implode("\n", $parts) . "\n"
      : "Der Auftrag hat keinen Teil mit Worten, den du zuordnen musst.\n")
    . 'Verlangt der Auftrag ein Ziel, das hier fehlt, ergaenze es; ein Ziel, das er nicht verlangt, darfst du entfernen. '
    . 'Kannst du die Ziele nicht festlegen, antworte mit [COREUI_TASK_BLOCKED] und nenne die Ursache.' . "\n";
}

function coreui_task_goals_frame(string $reply): string {
  return trim((string)preg_replace('~\A\s*\[COREUI_PUBLIC_PROGRESS\][^\r\n]{1,480}\[/COREUI_PUBLIC_PROGRESS\]\s*~u','',trim($reply),1));
}
function coreui_task_goals_attempt(string $reply): bool {
  return str_starts_with(coreui_task_goals_frame($reply),'[AUFTRAGSZIELE]');
}
function coreui_task_goals_extract(string $reply): ?string {
  $reply=coreui_task_goals_frame($reply);
  if (preg_match('~\A\s*\[AUFTRAGSZIELE\]([\s\S]+)\[/AUFTRAGSZIELE\]\s*\z~u', $reply, $m) !== 1) return null;
  // #374 (0.9.47): JSON in a code fence inside the block.
  return coreui_task_goals_unfence(trim($m[1]));
}

/** #374 (0.9.47): the JSON of a goals block without a code fence around it (pure). */
function coreui_task_goals_unfence(string $json): string {
  return preg_match('~\A```[A-Za-z]{0,12}[ \t]*\r?\n([\s\S]*?)\r?\n?[ \t]*```\z~', $json, $m) === 1 ? trim($m[1]) : $json;
}

/**
 * #374 (0.9.47): the goals block of a reply that does not start with it: after a sentence, or in a code fence. Only a
 * reply with exactly one opening and one closing marker, in that order, has one; its JSON loses a code fence around it.
 * Null otherwise (pure). Goals stay a plan the server checks, never permission for a tool.
 */
function coreui_task_goals_embedded(string $reply): ?string {
  if (substr_count($reply, '[AUFTRAGSZIELE]') !== 1 || substr_count($reply, '[/AUFTRAGSZIELE]') !== 1
      || preg_match('~\[AUFTRAGSZIELE\]([\s\S]+?)\[/AUFTRAGSZIELE\]~u', $reply, $m) !== 1) return null;
  $json = coreui_task_goals_unfence(trim($m[1]));
  return $json !== '' ? $json : null;
}

/** #374 (0.9.43): the request the menu's example plan is made for. */
const COREUI_TASK_GOALS_EXAMPLE = 'Baue mir eine Startseite, teste sie und zeig sie mir. Danke!';

function coreui_task_goals_menu(): string {
  // 0.9.31 (#374): the example's check was "npm test". A live run copied it for a static page without a
  // package.json, so its check could only fail. The example now checks its own files with a small test of its own.
  // #374 (0.9.43): version 2, with the map onto the request ("covers", "context"); the example fits COREUI_TASK_GOALS_EXAMPLE.
  // #374 (0.9.44): a run that writes or changes project files needs the plan to finish.
  return '[AUFTRAGSZIELE]{"version":2,"goals":[{"id":"datei","kind":"file","path":"index.html","covers":["eine Startseite"]},'
    . '{"id":"testdatei","kind":"file","path":"test_seite.py"},'
    . '{"id":"lesen","kind":"readback","path":"index.html","depends_on":["datei"]},'
    . '{"id":"test","kind":"check","input":"python -m unittest -v","depends_on":["lesen","testdatei"],"covers":["teste sie"]},'
    . '{"id":"vorschau","kind":"http","input":"/","depends_on":["test"],"covers":["zeig sie mir"]}],"context":["Danke"]}[/AUFTRAGSZIELE] '
    . 'legt vor der Ausfuehrung die pruefbaren Ziele dieses Nutzerauftrags fest (Beispiel fuer den Auftrag «'
    . COREUI_TASK_GOALS_EXAMPLE . '», anpassen). '
    . 'In "covers" zitierst du woertlich die Teile des Auftrags, die das Ziel erfuellt (kurz, aber eindeutig; fuer einen langen '
    . 'Abschnitt {"from":"erste Worte","to":"letzte Worte"}), in "context" die Teile, die kein pruefbares Ergebnis verlangen '
    . '(ein Gruss, Hintergrund, eine Frage, die du im Text beantwortest). Der Server teilt den Auftrag in Saetze und Zeilen und '
    . 'speichert die Ziele nur, wenn jeder Teil einem Ziel oder dem Kontext zugeordnet ist. '
    . 'Der Pruefbefehl muss zu den Dateien des Projekts passen: npm test nur mit einer package.json, die ein test-Skript hat; '
    . 'eine statische Seite pruefst du mit einem eigenen kleinen Test, der ihre Dateien einliest (wie test_seite.py oben). '
    . 'Ein Auftrag, der Projektdateien schreibt oder aendert, gilt nur mit festgelegten Zielen als abgeschlossen; lege sie '
    . 'deshalb vor der ersten Dateiaenderung fest. '
    . 'Nur erforderliche Ziele, alle benoetigten Abhaengigkeiten; neue Ziele erteilen keine Werkzeugfreigabe. '
    . 'Dateien brauchen ihren aktuellen Stand, Tests einen echten Exitcode 0 und die Vorschau eine erfolgreiche Serverantwort. '
    . 'Eine spaetere Dateiaenderung macht Nachweise des alten Stands ungueltig.';
}
