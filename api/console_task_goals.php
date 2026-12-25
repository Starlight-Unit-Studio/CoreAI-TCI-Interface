<?php
declare(strict_types=1);

/** Typed obligations are a verification plan, never authorization to execute a tool. */
function coreui_task_goals_normalise(array $input, array $allowed): array {
  if (array_diff(array_keys($input), ['version','goals']) !== [] || ($input['version'] ?? null) !== 1
      || !is_array($input['goals'] ?? null) || !array_is_list($input['goals']) || $input['goals'] === []) {
    throw new InvalidArgumentException('task_goals_invalid');
  }
  $nodes = [];
  foreach ($input['goals'] as $goal) {
    if (!is_array($goal) || array_diff(array_keys($goal), ['id','kind','path','input','label','depends_on']) !== []) {
      throw new InvalidArgumentException('task_goal_fields_invalid');
    }
    $id = $goal['id'] ?? null;
    $kind = $goal['kind'] ?? null;
    $label = $goal['label'] ?? '';
    if (!is_string($id) || preg_match('~^[a-zA-Z][a-zA-Z0-9_-]{0,63}$~D', $id) !== 1 || str_starts_with($id, '__') || isset($nodes[$id])
        || !in_array($kind, ['file','readback','check','http'], true)
        || !is_string($label) || preg_match('//u', $label) !== 1 || mb_strlen($label) > 240
        || preg_match('~[\x00-\x1f\x7f<>]~u', $label) === 1) throw new InvalidArgumentException('task_goal_invalid');
    $deps = $goal['depends_on'] ?? [];
    if (!is_array($deps) || !array_is_list($deps)) throw new InvalidArgumentException('task_goal_dependencies_invalid');
    foreach ($deps as $dep) {
      if (!is_string($dep) || $dep === $id || preg_match('~^[a-zA-Z][a-zA-Z0-9_-]{0,63}$~D', $dep) !== 1) {
        throw new InvalidArgumentException('task_goal_dependencies_invalid');
      }
    }
    $labels=['file'=>'Datei vorhanden','readback'=>'Dateistand gelesen','check'=>'Pruefung bestanden','http'=>'Vorschau erreichbar'];
    $node = ['id'=>$id,'kind'=>$kind,'label'=>$labels[$kind],'depends_on'=>array_values(array_unique($deps))];
    if (in_array($kind, ['file','readback'], true)) {
      if (!in_array('pfile_read', $allowed, true) || !is_string($goal['path'] ?? null)
          || isset($goal['input'])) throw new InvalidArgumentException('task_goal_not_allowed');
      $node['path'] = coreui_pfiles_path($goal['path']);
    } else {
      $tool = $kind === 'check' ? 'prun' : 'pserver_fetch';
      if (!in_array($tool, $allowed, true) || !is_string($goal['input'] ?? null)
          || trim($goal['input']) === '' || preg_match('~[\x00\r\n]~', $goal['input']) === 1 || isset($goal['path'])) throw new InvalidArgumentException('task_goal_not_allowed');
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
      if (!isset($nodes[$dep])) throw new InvalidArgumentException('task_goal_dependency_missing');
      $children[$dep][]=$id;
    }
  }
  $ordered=[];
  for($i=0;$i<count($queue);$i++) {
    $id=$queue[$i]; $ordered[]=$nodes[$id];
    foreach ($children[$id] ?? [] as $child) if (--$indegree[$child]===0) $queue[]=$child;
  }
  if (count($ordered)!==count($nodes)) throw new InvalidArgumentException('task_goal_cycle');
  return ['version'=>1,'goals'=>$ordered];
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
    $after = 0;
    foreach ((array)($goal['depends_on'] ?? []) as $dep) {
      if (($states[$dep]['status'] ?? '') !== 'verified') { $state['reason'] = 'dependency_open'; break; }
      $after = max($after, (int)$states[$dep]['step']);
    }
    if ($state['reason'] === 'dependency_open') { $states[$id] = $state; continue; }
    if (($goal['kind'] ?? '') === 'barrier') {
      $states[$id]=['id'=>$id,'status'=>'verified','step'=>$after,'reason'=>'dependencies_verified']; continue;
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
    $states[$id] = $state;
  }
  $complete = $states !== [] && count(array_filter($states, static fn(array $s): bool => $s['status'] === 'verified')) === count($states);
  return ['complete'=>$complete,'goals'=>array_values($states)];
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
  return trim($m[1]);
}

function coreui_task_goals_menu(): string {
  // 0.9.31 (#374): the example's check was "npm test". A live run copied it for a static page without a
  // package.json, so its check could only fail. The example now checks its own files with a small test of its own.
  return '[AUFTRAGSZIELE]{"version":1,"goals":[{"id":"datei","kind":"file","path":"index.html","label":"Seite gespeichert"},'
    . '{"id":"testdatei","kind":"file","path":"test_seite.py","label":"Abnahmetest gespeichert"},'
    . '{"id":"lesen","kind":"readback","path":"index.html","depends_on":["datei"]},'
    . '{"id":"test","kind":"check","input":"python -m unittest -v","depends_on":["lesen","testdatei"]},'
    . '{"id":"vorschau","kind":"http","input":"/","depends_on":["test"]}]}[/AUFTRAGSZIELE] '
    . 'legt vor der Ausfuehrung die pruefbaren Ziele dieses Nutzerauftrags fest (Beispiel anpassen). '
    . 'Der Pruefbefehl muss zu den Dateien des Projekts passen: npm test nur mit einer package.json, die ein test-Skript hat; '
    . 'eine statische Seite pruefst du mit einem eigenen kleinen Test, der ihre Dateien einliest (wie test_seite.py oben). '
    . 'Nur erforderliche Ziele, alle benoetigten Abhaengigkeiten; neue Ziele erteilen keine Werkzeugfreigabe. '
    . 'Dateien brauchen ihren aktuellen Stand, Tests einen echten Exitcode 0 und die Vorschau eine erfolgreiche Serverantwort. '
    . 'Eine spaetere Dateiaenderung macht Nachweise des alten Stands ungueltig.';
}
