'use strict';
// CoreAI 0.8.83: the work steps in English, without a browser.
// Every step title the server stores (every coreui_work_record, coreui_pftools_record and $record
// call in api/*.php, the agent loop's "Schritt 2 von 6: ..." titles, the image progress titles, the
// browser worker's steps), every note js/coreui-work-events.js writes below a step (for each title,
// state and the details that change it), the notes the server writes before and after a tool step,
// the counters, the live line, the folded steps and the web list have English texts with no German
// left. What a step names (a search, a file, a command, an error class, a page title) stays as it
// is, and German stays German. A new title without an English text fails here; a title built in a
// new way has to be added to DYNAMIC below with examples.
// The page itself (Mara's own notes untouched, typing in English, switching back) is checked in a
// browser by scripts/ui-language-work-ui-selftest.cjs.
//   node scripts/ui-language-work-selftest.cjs
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const root = path.resolve(__dirname, '..');
const read = file => fs.readFileSync(path.join(root, file), 'utf8');

const win = {navigator: {language: 'en-US'}, CoreUIPreferences: {load: () => ({uiLanguage: 'en'})}, addEventListener() {}};
win.window = win;
const context = vm.createContext(win);
for (const file of ['js/coreui-ui-lang-en.js', 'js/coreui-ui-language.js', 'js/coreui-work-events.js']) {
  vm.runInContext(read(file), context, {filename: file});
}
const ui = win.CoreUIUiLanguage;
const work = win.CoreUIWorkEvents;
const en = text => ui.translate(text, 'en');
const GERMAN = /[äöüÄÖÜß„]|\b(?:und|oder|der|die|das|den|dem|des|nicht|mit|für|ist|sind|ein|eine|einen|ich|Ich|wird|wurde|werden|noch|auch|bei|zu|vom|von|im|nach|kein|keine|Datei|Dateien|Schritt|Schritte|Werkzeug|Antwort|Auftrag|Bild|Quelle|Fehler|gestartet|beendet|erkannt|gespeichert|gesichert|angefordert|fehlgeschlagen|Sek|Min|Webseite|Webseiten|Suchtreffer)\b/;
const misses = [];
function english(source, where) {
  const shown = en(source);
  if (shown === source || GERMAN.test(shown)) misses.push(where + ': ' + JSON.stringify(source) + ' -> ' + JSON.stringify(shown));
  return shown;
}

// --- Step titles the server stores ------------------------------------------------------------
// The title argument of each call: a string, a choice between strings, or (DYNAMIC) a title built
// from parts, for which examples stand here.
const DYNAMIC = {
  "$title": [], // passed on: the agent loop's step titles (below) and the closures that record them
  "count($references) . ' Referenzbilder fuer die Generierung erkannt'": ['3 Referenzbilder fuer die Generierung erkannt'],
  "coreui_image_progress_title($job)": ['Bild: Gewichte werden geladen', 'Bild: Beschreibung wird gelesen', 'Bild: Schritt 2 von 4',
    'Bild: Pixel werden berechnet', 'Bild wird erzeugt'],
  "'Skill geladen: ' . $id": ['Skill geladen: web-research'],
  "!$server ? 'Prozess gestartet' : ($verifiedHttp ? 'Server verifiziert, Port ' . (int)$proc['port'] : 'Serverprozess gestartet, HTTP noch nicht verifiziert')":
    ['Prozess gestartet', 'Server verifiziert, Port 5173', 'Serverprozess gestartet, HTTP noch nicht verifiziert'],
  "$proc['status'] === 'error' ? 'Prozess nicht gestartet' : 'Prozess gleich wieder beendet, Exitcode ' . (int)$proc['exit_code']":
    ['Prozess nicht gestartet', 'Prozess gleich wieder beendet, Exitcode 1'],
  "$active($proc) ? 'Prozess wird beendet' : 'Prozess beendet' . ($proc['exit_code'] !== null ? ', Exitcode ' . (int)$proc['exit_code'] : '')":
    ['Prozess wird beendet', 'Prozess beendet', 'Prozess beendet, Exitcode 0'],
  "'Server abgerufen, HTTP ' . (int)$answer['status']": ['Server abgerufen, HTTP 200'],
  "$run['status'] === 'done' && $exit!==null ? 'Projekt ausgefuehrt, Exitcode ' . $exit : 'Projektlauf ohne bestaetigten Exitcode'":
    ['Projekt ausgefuehrt, Exitcode 0', 'Projektlauf ohne bestaetigten Exitcode'],
  "$n === 1 ? '1 Datei im Projekt gespeichert' : $n . ' Dateien im Projekt gespeichert'": ['1 Datei im Projekt gespeichert', '4 Dateien im Projekt gespeichert'],
  // 0.9.69: the step of a partial answer of the personal TCI (api/personal_tci_rights.php).
  "COREUI_TCI_PARTIAL_TITLE": ['Teilergebnis: es fehlt noch etwas']
};
const usedDynamic = new Set();

// The arguments of a call starting at "(" (strings and brackets respected).
function callArgs(src, open) {
  const args = [];
  let depth = 0, cur = '', quote = '';
  for (let i = open; i < src.length; i++) {
    const c = src[i];
    if (quote) {
      cur += c;
      if (c === '\\') { cur += src[++i]; continue; }
      if (c === quote) quote = '';
      continue;
    }
    if (c === "'" || c === '"') { quote = c; cur += c; continue; }
    if ('([{'.includes(c)) { depth++; if (depth === 1) continue; }
    if (')]}'.includes(c)) { depth--; if (depth === 0) { args.push(cur.trim()); return args; } }
    if (c === ',' && depth === 1) { args.push(cur.trim()); cur = ''; continue; }
    cur += c;
  }
  throw new Error('unclosed call');
}
function literals(code) {
  return [...code.matchAll(/'((?:[^'\\]|\\.)*)'/g)].map(m => m[1].replace(/\\(.)/g, '$1'));
}
// Outside strings: a concatenation dot makes a title "built"; a bare variable or call is one too.
function outsideStrings(code) { return code.replace(/'(?:[^'\\]|\\.)*'/g, "''"); }

// Comments blanked out (lines kept), strings left as they are.
function code(src) {
  let out = '', quote = '';
  for (let i = 0; i < src.length; i++) {
    const c = src[i];
    if (quote) {
      out += c;
      if (c === '\\') { out += src[++i]; continue; }
      if (c === quote) quote = '';
      continue;
    }
    if (c === "'" || c === '"') { quote = c; out += c; continue; }
    if (c === '/' && src[i + 1] === '*') {
      const end = src.indexOf('*/', i + 2);
      const stop = end < 0 ? src.length : end + 2;
      out += src.slice(i, stop).replace(/[^\n]/g, ' ');
      i = stop - 1;
      continue;
    }
    if ((c === '/' && src[i + 1] === '/') || (c === '#' && src[i + 1] !== '[')) {
      const end = src.indexOf('\n', i);
      const stop = end < 0 ? src.length : end;
      out += ' '.repeat(stop - i);
      i = stop - 1;
      continue;
    }
    out += c;
  }
  return out;
}

const titles = new Set();
let calls = 0;
for (const file of fs.readdirSync(path.join(root, 'api')).filter(name => name.endsWith('.php')).sort()) {
  const src = code(read('api/' + file));
  for (const m of src.matchAll(/(coreui_work_record|coreui_pftools_record|\$record)\s*\(/g)) {
    if (/function\s+$/.test(src.slice(Math.max(0, m.index - 12), m.index))) continue;
    const args = callArgs(src, m.index + m[0].length - 1);
    const index = m[1] === 'coreui_work_record' ? 3 : m[1] === 'coreui_pftools_record' ? 2 : file === 'ember_attachments.php' ? 1 : 2;
    const where = file + ':' + (src.slice(0, m.index).split('\n').length);
    assert.ok(args.length > index, where + ': a work step call with its title');
    calls++;
    const arg = args[index].replace(/\s+/g, ' ');
    const bare = outsideStrings(arg);
    if (/^'(?:[^'\\]|\\.)*'$/.test(arg)) titles.add(literals(arg)[0]);
    else if (bare.includes('?') && !/\s\.\s|'\.|\.'|\)\.|\.\(|\.\$/.test(bare)) {
      // A choice between strings: the strings after the condition.
      literals(arg.slice(arg.indexOf('?'))).forEach(title => titles.add(title));
    } else {
      assert.ok(Object.prototype.hasOwnProperty.call(DYNAMIC, arg), where + ': a built step title needs examples in DYNAMIC: ' + arg);
      usedDynamic.add(arg);
      DYNAMIC[arg].forEach(title => titles.add(title));
    }
  }
}
assert.ok(calls >= 150, 'all work step calls found (' + calls + ')');
for (const key of Object.keys(DYNAMIC)) assert.ok(usedDynamic.has(key), 'DYNAMIC example still in use: ' + key);
// The image progress titles are the ones api/image_gen.php writes.
const imageGen = read('api/image_gen.php');
for (const title of ['Bild: Gewichte werden geladen', 'Bild: Beschreibung wird gelesen', "'Bild: Schritt '", 'Bild: Pixel werden berechnet', 'Bild wird erzeugt']) {
  assert.ok(imageGen.includes(title.replace(/^'|'$/g, '')), 'image progress title in api/image_gen.php: ' + title);
}

// The agent loop's steps: "Schritt 2 von 6: Websuche".
const loop = read('api/console_agent_loop.php');
const stepFn = loop.slice(loop.indexOf('function coreui_agent_step_title('), loop.indexOf('function coreui_agent_step_note('));
const tools = [...stepFn.matchAll(/'[a-z_]+'=>'([^']+)'/g)].map(m => m[1]);
assert.ok(tools.length >= 20 && stepFn.includes("?? 'Werkzeug'"), 'agent loop tool names read');
for (const tool of tools.concat('Werkzeug')) { titles.add('Schritt 2 von 6: ' + tool); titles.add('Schritt 3: ' + tool); }

// The browser worker's steps (api/console_work_store.php) and the browser failure in the page.
const store = read('api/console_work_store.php');
const browserFn = store.slice(store.indexOf('function coreui_work_browser_step('), store.indexOf('function coreui_work_map_for_responses('));
const browserTitles = [...browserFn.matchAll(/(?:\) =>|\$title = )\s*'([^']+)'/g)].map(m => m[1]);
assert.ok(browserTitles.length >= 6, 'browser step titles read');
browserTitles.forEach(title => titles.add(title));
assert.match(read('js/console-app.js'), /title:'Browserrecherche fehlgeschlagen',\s*meta:\{public_note:'Die Browserrecherche ist fehlgeschlagen\. Der Browser-Worker hat den Auftrag mit einem Fehler beendet; die genaue Ursache steht in seinem Log\.',source:'browser',job_id:jobId\}/,
  'the browser failure in the page is a note of the browser with its job number, not Mara\'s own words');
titles.add('Browserrecherche fehlgeschlagen');

// The titles js/coreui-work-events.js itself knows (notes, display titles, folded steps).
const workSrc = read('js/coreui-work-events.js');
[...workSrc.matchAll(/case '([^']+)':/g)].forEach(m => titles.add(m[1]));
assert.ok(titles.size >= 230, 'step titles collected (' + titles.size + ')');
for (const title of titles) english(work.displayTitle(title), 'title');
// 0.9.51: the store keeps titles in ASCII ("gueltigen", "aendern"); the view shows every word with its umlaut.
// Words that really are spelled with ae, oe or ue (Quelle, Steuerstatus, dauerhaft, zuerst) stay. A new title with
// an ASCII spelling fails here until its word is in UMLAUT_WORDS of js/coreui-work-events.js.
const REAL_SPELLING = /quell|steuer|dauer|zuerst|^neue[nrs]?$|aktuell/i;
const asciiSpelled = [];
for (const title of titles) {
  const shown = work.displayTitle(title);
  const words = (shown.match(/[A-Za-zÄÖÜäöüß]+/g) || []).filter(w => /ae|oe|ue/i.test(w) && !REAL_SPELLING.test(w));
  if (words.length) asciiSpelled.push(JSON.stringify(title) + ' -> ' + JSON.stringify(shown));
  assert.ok(!/Model|\u2013|\u2014/.test(shown), 'a shown title says Core and has no long dash: ' + shown);
}
assert.deepEqual(asciiSpelled, [], 'every shown step title has its umlauts');
assert.equal(work.displayTitle('Schritt 3: Projektdatei aendern'), 'Schritt 3: Projektdatei ändern', 'a numbered step with its umlaut');
assert.equal(work.displayTitle('Quelldatei vollstaendig gelesen'), 'Quelldatei vollständig gelesen', 'whole words only: Quelldatei stays');

// --- Notes below the steps --------------------------------------------------------------------
const table = name => {
  const start = workSrc.indexOf('var ' + name + ' = {');
  assert.ok(start >= 0, name);
  return vm.runInNewContext('(' + workSrc.slice(workSrc.indexOf('{', start), workSrc.indexOf('};', start) + 1) + ')');
};
const IMAGE_FAILURES = table('IMAGE_FAILURES'), IMAGE_PHASES = table('IMAGE_PHASES'), STORAGE_CAUSES = table('STORAGE_CAUSES');
const TOOL_SHAPES = table('TOOL_SHAPES'), DECISION_SHAPES = table('DECISION_SHAPES'), DETAIL_LABELS = table('DETAIL_LABELS');
const ACTIVITY = table('ACTIVITY'), DISPLAY_TITLES = table('DISPLAY_TITLES');
const metas = [
  {},
  {file_name: 'index.html', knowledge_hits: '3', knowledge_sources: '2', context_tokens: '8192'},
  {file_name: 'app.js', reason: 'model_output_truncated', source_chars: '0'},
  {knowledge_hits: '1'},
  {knowledge_hits: '2', reason: 'followup_context'},
  {reason: 'output_truncated'},
  {reason: 'provider_refused', error_type: 'ollama_architecture'},
  {reason: 'context_window_full', context_tokens: '32768'},
  {reason: 'some_code', error_type: 'block_unclosed'},
  {error_type: 'ValueError'}
].concat(Object.keys(TOOL_SHAPES).map(reason => ({reason})));
let notes = 0;
function check(raw, where) {
  const event = work.normalize(raw);
  assert.ok(event, where + ': a valid step');
  const note = work.note(event);
  if (!note) return;
  notes++;
  english(note, where + ' note');
}
// The handbook step always carries its hit count (api/chat.php).
assert.match(read('api/chat.php'), /'CoreAI-Handbuch nachgeschlagen',\s*\['reason'=>'handbook', 'knowledge_hits'=>count\(\$ids\)\]/, 'handbook hits recorded');
for (const title of titles) {
  for (const state of ['running', 'success', 'error', 'info']) {
    metas.forEach((meta, i) => {
      if (title === 'CoreAI-Handbuch nachgeschlagen' && !meta.knowledge_hits) return;
      check({kind: 'tool', state, title, meta}, title + ' [' + state + ' ' + i + ']');
    });
  }
}
// The web search: hits, Wikipedia, free fallbacks, refusing engines, no service.
const blocked = 'google:captcha/brave:too_many_requests/qwant:suspended/bing:access_denied/mojeek:timeout/yahoo:error';
for (const hits of ['0', '4']) {
  for (const provider of ['', 'searxng', 'wikipedia', 'tavily', 'ollama']) {
    for (const extra of [{}, {blocked_engines: blocked}, {reason: 'research_search_backend_unavailable'}]) {
      check({kind: 'tool', state: 'success', title: 'Websuche beendet', meta: Object.assign({knowledge_hits: hits, search_provider: provider}, extra)},
        'web search ' + hits + ' ' + provider + ' ' + JSON.stringify(extra));
    }
  }
}
// Images: every failure, its exit code or error class, every phase, a step.
for (const reason of Object.keys(IMAGE_FAILURES).concat('unknown_image_failure')) {
  for (const extra of [{}, {exit_code: '137', error_type: 'RuntimeError'}, {error_type: 'image_dir_not_writable'}]) {
    for (const phase of [''].concat(Object.keys(IMAGE_PHASES))) {
      check({kind: 'artifact', state: 'error', title: 'Bild nicht erzeugt',
        meta: Object.assign({source: 'image', reason, image_phase: phase, steps: '8', step: '3'}, extra)}, 'image ' + reason + ' ' + phase);
    }
  }
}
Object.keys(STORAGE_CAUSES).forEach(cause => check({kind: 'artifact', state: 'error', title: 'Bild nicht erzeugt',
  meta: {source: 'image', reason: 'storage_failed', error_type: cause}}, 'image storage ' + cause));
Object.keys(IMAGE_PHASES).forEach(phase => check({kind: 'tool', state: 'running', title: 'Bild: Schritt 2 von 4',
  meta: {source: 'image', reason: 'image_' + phase, steps: '4', step: '2'}}, 'image progress ' + phase));
Object.keys(DECISION_SHAPES).forEach(type => check({kind: 'tool', state: 'error', title: 'Arbeitsentscheidung ohne gueltigen Steuerstatus',
  meta: {reason: 'decision_invalid', error_type: type}}, 'decision ' + type));
check({kind: 'tool', state: 'success', title: 'Projektdateien geplant', meta: {file_list: ['index.html', 'style.css', 'app.js']}}, 'planned files');
assert.ok(notes >= 2000, 'notes checked (' + notes + ')');

// The notes the server writes before and after a tool step (api/console_agent_loop.php).
const noteFn = loop.slice(loop.indexOf('function coreui_agent_step_note('), loop.indexOf('function coreui_agent_public_progress_note('));
const fixed = [...noteFn.slice(noteFn.indexOf('$fixed'), noteFn.indexOf('];', noteFn.indexOf('$fixed'))).matchAll(/'[a-z_]+'=>'([^']+)'/g)].map(m => m[1]);
const prefixes = [...noteFn.slice(noteFn.indexOf('$prefix'), noteFn.indexOf('];', noteFn.indexOf('$prefix'))).matchAll(/'[a-z_]+'=>'([^']+)'/g)].map(m => m[1]);
assert.ok(fixed.length >= 5 && prefixes.length >= 15, 'step notes read');
fixed.forEach(text => english(text, 'step note'));
for (const prefix of prefixes) {
  const shown = english(prefix + 'quarterly-report Q3.md', 'step note');
  assert.ok(shown.endsWith('quarterly-report Q3.md'), 'what Mara looks for stays: ' + shown);
}
const resultFn = loop.slice(loop.indexOf('function coreui_agent_public_result_note('), loop.indexOf('function coreui_agent_step_label('));
const reasonFn = loop.slice(loop.indexOf('function coreui_agent_edit_failure_reason('), loop.indexOf('function coreui_agent_file_target('));
const reasons = [...reasonFn.matchAll(/return '([^']+)';/g)].map(m => m[1]);
assert.ok(reasons.length >= 10, 'edit failure reasons read');
assert.ok(resultFn.includes("'Dateiänderung nicht gespeichert: ' . $reason . '. Der gespeicherte Stand bleibt erhalten.'"), 'edit failure note shape');
assert.ok(resultFn.includes("' Ich lese die Datei neu und setze die Änderung genau am gespeicherten Text an.'"), 'reread sentence');
for (const reason of reasons) {
  for (const reread of ['', ' Ich lese die Datei neu und setze die Änderung genau am gespeicherten Text an.']) {
    english('Dateiänderung nicht gespeichert: ' + reason + '. Der gespeicherte Stand bleibt erhalten.' + reread, 'edit failure');
  }
}
literals(resultFn).filter(text => text.length > 40 && /^[A-ZÄÖÜ]/.test(text) && !text.startsWith('Dateiänderung')).forEach(text => english(text, 'result note'));
browserTitles.forEach(title => english(title + '.', 'browser note'));
english('Die Browserrecherche ist fehlgeschlagen.', 'browser note');
english('Die Browserrecherche ist fehlgeschlagen. Der Browser-Worker hat den Auftrag mit einem Fehler beendet; die genaue Ursache steht in seinem Log.', 'browser note');

// --- Labels, counters, the live line, folded steps, the web list ------------------------------
Object.keys(DETAIL_LABELS).forEach(key => { if (!['Core', 'Job', 'HTTP'].includes(DETAIL_LABELS[key])) english(DETAIL_LABELS[key], 'detail ' + key); });
['Bestätigter Bildschritt', 'Arbeitsschritte gesamt', 'Uhrzeit', 'Technische Details', 'Fehler', 'Fortschritt deiner CoreAI',
  'Suchtreffer und besuchte Webseiten', 'Webseiten', 'Besucht', 'Aktuelle Seite', 'Suchtreffer', 'Keine Suchtreffer', 'Suche läuft ...',
  'Warte auf den ersten Arbeitsschritt ...', 'Warte auf den ersten Schritt', 'Arbeite weiter', 'Wird geschrieben · anzeigen',
  'Übertragung beendet · Prüfung läuft', 'Kein sichtbarer Quelltext empfangen'].forEach(text => english(text, 'label'));
Object.values(DISPLAY_TITLES).forEach(text => english(text, 'display title'));
for (const text of Object.values(ACTIVITY)) {
  english(text.replace('{f}', 'index.html'), 'live line');
  english(text.replace('{f}', 'die Datei'), 'live line');
}
const exact = {
  'Schritt 2 von 6: Websuche': 'Step 2 of 6: Web search',
  'Schritt 3: Arbeitsanleitung geladen': 'Step 3: Work instructions loaded',
  'Arbeitsanleitung geladen (web-research)': 'Work instructions loaded (web-research)',
  'Bild: Schritt 2 von 4': 'Image: step 2 of 4',
  '3 Schritte · 1 Werkzeug · 2 Fehler · 1 Min. 4 Sek.': '3 steps · 1 tool · 2 errors · 1 min 4 sec',
  '1 Schritt · 2 Werkzeuge · 1 Fehler · 9 Sek.': '1 step · 2 tools · 1 error · 9 sec',
  '1 Werkzeugaktion · 2 fehlgeschlagen · Details anzeigen': '1 tool action · 2 failed · Show details',
  '4 Werkzeugaktionen · Details anzeigen': '4 tool actions · Show details',
  '1 technischer Schritt anzeigen': 'Show 1 technical step',
  '5 technische Schritte anzeigen': 'Show 5 technical steps',
  '1 Codefenster anzeigen': 'Show 1 code window',
  '3 Codefenster anzeigen': 'Show 3 code windows',
  'Projektdateien · 2 von 5 fertig': 'Project files · 2 of 5 done',
  'Ich bearbeite deine Anfrage · 12 Sek. · 1,2k Tokens': 'I am working on your request · 12 sec · 1.2k tokens',
  'Ich male · Schritt 2 von 4 · 30 Sek. · 3k Tokens': 'I am painting · Step 2 of 4 · 30 sec · 3k tokens',
  'Schritt 2 von 6: Websuche · 2 Min. 0 Sek. · 512 Tokens': 'Step 2 of 6: Web search · 2 min 0 sec · 512 tokens',
  'Projektdatei gelesen · src/app.js': 'Project file read · src/app.js',
  '1 Webseite besucht': '1 web page visited',
  '3 Webseiten besucht': '3 web pages visited',
  '2 Websites besucht': '2 web pages visited',
  '1 Suchtreffer': '1 search hit',
  '7 Suchtreffer': '7 search hits',
  'Zuletzt besuchte Webseite: Wetter heute - Köln': 'Last visited web page: Wetter heute - Köln',
  'Fordere index.html an': 'Requesting index.html',
  'Fordere die Datei an': 'Requesting the file',
  'Ich fordere „index.html“ an. Sie fehlt noch als bestätigte Quelldatei und muss vor der ZIP-Ausgabe geprüft werden.':
    'I am requesting “index.html”. It is still missing as a confirmed source file and must be checked before the ZIP is delivered.',
  'Die Suchmaschinen haben die Suche abgewiesen: Google (CAPTCHA), Brave (zu viele Anfragen). Auch Wikipedia hatte keinen passenden Artikel.':
    'The search engines refused the search: Google (CAPTCHA), Brave (too many requests). Wikipedia had no matching article either.',
  'Der Schritt „Schritt 2 von 6: Websuche“ ist fehlgeschlagen (Grund: research_no_search_results). Der Abschluss ist nicht bestätigt; weitere technische Angaben stehen im Detail.':
    'The step “Step 2 of 6: Web search” failed (reason: research_no_search_results). Its end is not confirmed; more technical information is in the details.',
  'Ich lese die Datei src/Über.js': 'I am reading the file src/Über.js',
  'Ich male: Ein Hund unter der Brücke. Abends.': 'I am painting: Ein Hund unter der Brücke. Abends.',
  'Server abgerufen, HTTP 404': 'Server fetched, HTTP 404'
};
for (const [source, shown] of Object.entries(exact)) assert.equal(en(source), shown, source);
// German stays German, and a text CoreAI does not know stays as it is.
assert.equal(ui.translate('Schritt 2 von 6: Websuche', 'de'), 'Schritt 2 von 6: Websuche');
assert.equal(en('Mara hat ihre eigene Notiz geschrieben.'), 'Mara hat ihre eigene Notiz geschrieben.');
assert.equal(en('Ein Satz. Noch ein Satz.'), 'Ein Satz. Noch ein Satz.', 'sentences nobody knows stay as they are');
// A text of several sentences is English only when every sentence is: "Aus." alone is known, the
// rest is not, so the whole text stays German instead of "Off. Alle Konten ...". (0.8.92: Admin Core
// knows "Alle Konten nutzen ihre lokalen Cores." now, so the unknown sentence is another one.)
assert.equal(en('Aus'), 'Off');
assert.equal(en('Aus. Alle Konten nutzen ihre eigenen Lampen.'), 'Aus. Alle Konten nutzen ihre eigenen Lampen.', 'no half-English sentences');
assert.equal(en('Aus. Alle Konten nutzen ihre lokalen Cores.'), 'Off. All accounts use their local Cores.', 'every sentence known: all English');
assert.equal(en('Dokumente von Lena · 3 Dateien'), 'Documents by Lena · 3 Dateien', '"von" works inside one part, never across parts');

// 0.9.46 (#374): why a project run stopped without a confirmed end, drawn by the work view itself, in English.
for (const [reason, shown] of [
  ['task_completion_unverified', 'I wanted to finish the task, but its end is not proven: goals or their proof are missing. So I am interrupting it instead of reporting it as done.'],
  ['task_prose_unverified', 'I answered without backing the end with checked steps. So I am interrupting the task instead of reporting it as done.'],
  ['task_blocked', 'Something is blocking me that I cannot solve myself. So I am interrupting the task and telling you why.'],
  ['task_decision_invalid', 'My answer was not a usable next step. So I am interrupting the task instead of reporting it as done. Error type: a control block without a matching closing marker.'],
]) {
  const note = work.note({id: 1, kind: 'run', state: 'error', title: 'Projektauftrag ohne bestaetigten Abschluss unterbrochen',
    meta: {reason, step: 3, error_type: 'block_unclosed'}});
  assert.ok(/^(?:Ich |Mich |Meine )/.test(note), 'the reason is told in Mara\'s words: ' + reason + ': ' + note);
  assert.equal(en(note), shown, 'the reason in English: ' + reason);
}
assert.equal(en(work.displayTitle('Projektauftrag ohne bestaetigten Abschluss unterbrochen')), 'Project task interrupted without a confirmed end');

// 0.9.47 (#374): a reply without goals (its form) and the plan drafted from the proven steps, in English.
for (const [meta, shown] of [
  [{attempt: 1, error_type: 'done'}, 'I did not set the goals in that answer. Form of my answer: a finish message.'],
  [{attempt: 2, error_type: 'prose_only'}, 'I did not set the goals with the draft either. Form of my answer: only text, without a tool marker or control block.'],
  [{attempt: 1, error_type: 'empty'}, 'I did not set the goals in that answer. Form of my answer: an empty answer.'],
  [{attempt: 2, error_type: 'output_truncated'}, 'I did not set the goals with the draft either. Form of my answer: an answer cut off at the output limit.'],
]) {
  const note = work.note({id: 2, kind: 'model', state: 'info', title: 'Antwort ohne Auftragsziele', meta: Object.assign({reason: 'task_goals_unanswered', step: 3}, meta)});
  assert.ok(/^Ich /.test(note), 'told in Mara\'s words: ' + note);
  assert.equal(en(note), shown, 'a reply without goals in English: ' + JSON.stringify(meta));
}
for (const [count, shown] of [[1, 'From my confirmed steps I prepared a draft with 1 goal.'], [5, 'From my confirmed steps I prepared a draft with 5 goals.']]) {
  const note = work.note({id: 3, kind: 'model', state: 'info', title: 'Zielvorlage aus bestaetigten Schritten', meta: {reason: 'task_goals_draft', step: 3, goal_count: count}});
  assert.equal(en(note), shown + ' With it I am setting the goals now and assigning the parts of your request to them.', 'the draft in English: ' + count);
}
assert.equal(en(work.displayTitle('Antwort ohne Auftragsziele')), 'Answer without goals');
assert.equal(en(work.displayTitle('Zielvorlage aus bestaetigten Schritten')), 'I am preparing the goals');
assert.equal(en('Ziele'), 'Goals', 'the detail label of the number of goals');

// 0.9.48 (#374): a checked build file saved in the project at once, or the reason it is not, in English.
for (const [title, meta, shown] of [
  ['Datei im Projekt gespeichert', {reason: 'build_file_saved'}, 'I saved \u201cindex.html\u201d in your project right away. The file stays, even if the task stops later.'],
  ['Datei im Projekt gespeichert', {reason: 'build_file_unchanged'}, 'Your project already holds \u201cindex.html\u201d with exactly this content.'],
  ['Datei nicht im Projekt gespeichert', {reason: 'no_checkpoint'}, 'I did not save \u201cindex.html\u201d in your project. I could not safely record this step, so I overwrite nothing.'],
  ['Datei nicht im Projekt gespeichert', {reason: 'storage_full'}, 'I did not save \u201cindex.html\u201d in your project. The project storage is full.'],
  ['Datei nicht im Projekt gespeichert', {reason: 'write_failed'}, 'I did not save \u201cindex.html\u201d in your project. You find the reason in the details.'],
]) {
  const note = work.note({id: 4, kind: 'artifact', state: title === 'Datei im Projekt gespeichert' ? 'success' : 'error', title, meta: Object.assign({file_name: 'index.html'}, meta)});
  assert.ok(/^(?:Ich |In deinem Projekt )/.test(note) && !/Model|\u2013|\u2014/.test(note), 'told in Mara\'s words: ' + note);
  assert.equal(en(note), shown, 'a saved build file in English: ' + JSON.stringify(meta));
}
assert.equal(en(work.displayTitle('Datei im Projekt gespeichert')), 'File saved in the project');
assert.equal(en(work.displayTitle('Datei nicht im Projekt gespeichert')), 'File not saved in the project');

// --- The page keeps what is not CoreAI's own text ---------------------------------------------
const engineSrc = read('js/coreui-ui-language.js');
for (const zone of ['.work-site-title', '.work-site-host', '.work-research-url', '.work-source-file', '.work-task-name', '.work-flow dd']) {
  assert.ok(engineSrc.includes("'" + zone + "'"), 'the engine leaves ' + zone + ' as it is');
}
assert.match(workSrc, /var SERVER_NOTES = \{agent_loop:1, verified_tool_result:1, browser:1\};/, 'notes the server writes are translated');
assert.match(workSrc, /if \(ownNote\(event, note\)\) noteText\.setAttribute\('data-no-translate',''\);/, 'Mara\'s own note stays as she wrote it');
assert.match(workSrc, /language\.translate\(note\) : note\);/, 'a note is typed in the language shown');

if (misses.length) {
  console.error(misses.slice(0, 60).join('\n'));
  console.error(misses.length + ' work step texts without English');
  process.exit(1);
}
console.log('CoreAI work steps in English: ' + titles.size + ' step titles, ' + notes + ' notes, server notes, counters and the web list translated; names, files and searches kept OK');
