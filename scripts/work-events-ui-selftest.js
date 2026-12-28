'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const path = require('node:path');

class Element {
  constructor(tag) {
    this.tag = tag;
    this.children = [];
    this.attributes = {};
    this.className = '';
    this.handlers = {};
    this.hidden = false;
    this._text = '';
  }
  set textContent(text) {
    this._text = String(text);
    this.children = [];
  }
  get textContent() {
    return this._text + this.children.map(child => child.textContent).join('');
  }
  appendChild(child) {
    this.children.push(child);
    return child;
  }
  setAttribute(name, value) { this.attributes[name] = String(value); }
  addEventListener(name, handler) { this.handlers[name] = handler; }
  querySelector(selector) {
    if (selector.startsWith('.')
        && this.className.split(' ').includes(selector.slice(1))) return this;
    if (selector.startsWith('[data-work-id=')
        && this.attributes['data-work-id'] === selector.match(/"([^"]+)"/)[1]) return this;
    for (const child of this.children) {
      const result = child.querySelector(selector);
      if (result) return result;
    }
    return null;
  }
  get firstChild() { return this.children[0]; }
  removeChild(child) { this.children.splice(this.children.indexOf(child), 1); }
}

const sandbox = {
  window: {},
  URL,
  document: {createElement: tag => new Element(tag)},
  fetch: () => { throw new Error('Never perform separate work-history HTTP requests'); },
};
vm.runInNewContext(fs.readFileSync(
  path.join(__dirname, '../js/coreui-work-events.js'), 'utf8'), sandbox);
const work = sandbox.window.CoreUIWorkEvents;
assert.equal(work.create({events: []}), null, 'no empty message card');
const timeline = work.create({
  expanded:false,
  events:[
    {id:1,kind:'tool',state:'running',title:'Python-Job eingereiht',
      meta:{job_id:13},time:'2026-10-20T21:34:07+00:00'},
    {id:2,kind:'tool',state:'error',title:'Python-Ausfuehrung fehlgeschlagen',
      meta:{exit_code:1,error_type:'FileNotFoundError',stderr:'SECRET'},time:'2026-10-20T21:34:09+00:00'},
  ],
});
assert(timeline);
const body = timeline.querySelector('.work-body');
assert.equal(body.hidden,false);
assert.equal(body.querySelector('.work-entries').children.length,2);
assert(!timeline.textContent.includes('SECRET'), 'never expose raw stderr');
assert.equal(timeline.querySelector('.work-toggle'),null,'no global collapse control');
work.add(body,{id:2,kind:'tool',state:'error',title:'Duplicated'});
assert.equal(body.querySelector('.work-entries').children.length,2,'SSE dedup');
work.add(body,{id:3,kind:'artifact',state:'info',
  title:'<script>alert(1)</script>',meta:{error_type:'output_missing'}});
assert(timeline.textContent.includes('<script>alert(1)</script>'));
assert.equal(body.querySelector('.work-entries').children.length,3);
// The empty-response branch must freeze a failed live timeline instead of
// leaving "Arbeite weiter" and its running ticker behind.
const consoleApp = fs.readFileSync(path.join(__dirname,'../js/console-app.js'),'utf8');
assert(consoleApp.includes("if (emberId <= 0 && browseJobId <= 0)")
  && consoleApp.includes('CoreUIWorkEvents.create({events:savedWork,expanded:true})')
  && consoleApp.includes("setStatus('error','ANTWORT FEHLGESCHLAGEN')"),
  'terminal empty-response path keeps verified events without live ticker');
// 0.8.80: the failure text comes from one function, live and after a reload
// (scripts/failed-turn-history-ui-selftest.cjs checks its texts in a browser).
assert(consoleApp.includes("failedBubble.textContent = failedReplyText(sessionId, savedWork, 'failed');")
  && consoleApp.includes('failedSession && failedSession.project_id'),
  'a plain chat is not told about a project order');
const streamSource = fs.readFileSync(path.join(__dirname,'../api/console_stream.php'),'utf8');
assert(streamSource.includes("'Keine auswertbare Core-Antwort'")
  && streamSource.includes("'empty_response'"),
  'backend records bounded diagnostic event before terminal failure');

const live=work.create({live:true,expanded:true});
assert(!live.textContent.includes('Arbeitsweg'),'no separate workflow heading');
assert(live && !live.querySelector('.work-body').hidden);
work.add(live.querySelector('.work-body'),{
  id:4,kind:'artifact',state:'success',title:'Datei gesichert',meta:{file_count:3}
});
assert(live.textContent.includes('Datei gesichert'));
work.add(live.querySelector('.work-body'),{
  id:5,kind:'model',state:'error',title:'JavaScript-Ausgabe abgeschnitten',
  meta:{file_name:'game.js',source_chars:4203,eval_count:1900,
    prompt_eval_count:733,code:'NEVER_DISPLAY_PRIVATE_SOURCE'}
});
assert(live.textContent.includes('Quelltext (Zeichen)4203'),
  'safe source length must be visible in technical details');
assert(live.textContent.includes('Ausgabe-Tokens1900')
  && live.textContent.includes('Eingabe-Tokens733'),
  'Ollama context/output counters must be visible');
assert(!live.textContent.includes('NEVER_DISPLAY_PRIVATE_SOURCE'),
  'private model source must be excluded by the work UI whitelist');
// The final answer replaces the live row, but the sanitized SSE events must
// remain available even when the first authenticated history response is empty.
const recovered = work.merge([], [
  {id:31,kind:'run',state:'running',title:'Auftrag gestartet',
    meta:{stderr:'SECRET'},time:'2026-10-21T08:00:00Z'},
  {id:32,kind:'model',state:'success',title:'Modellantwort erhalten',
    meta:{model:'gpt-oss:120b'},time:'2026-10-21T08:00:02Z'},
]);
assert.equal(recovered.length,2,'SSE snapshot preserved');
assert(!JSON.stringify(recovered).includes('SECRET'),'snapshot is sanitized');
const serverFirst = work.merge([
  {id:31,kind:'run',state:'success',title:'Serverseitig bestaetigt',
    meta:{},time:'2026-10-21T08:00:03Z'}
],recovered);
assert.equal(serverFirst.length,2,'server and live events deduplicated');
assert.equal(serverFirst[0].title,'Serverseitig bestaetigt','server wins duplicate ID');
const saved = work.create({events:serverFirst,expanded:true});
assert(saved,'completed message keeps its timeline');
assert.equal(saved.querySelector('.work-body').hidden,false,'just-finished work stays open');
assert.equal(saved.querySelector('.work-toggle'),null);
const reloaded = work.create({events:serverFirst,expanded:false});
assert.equal(reloaded.querySelector('.work-body').hidden,false,'history progress always visible');
// 0.5.56: Live and saved work should explain the next action and the blockers
// in plain, first-person public notes. These are derived from confirmed events,
// never private model reasoning, tool code, stderr, or prompts.
const steps = work.create({events:[
  {id:60,kind:'tool',state:'info',title:'Einzeldatei angefordert',
    meta:{file_name:'index.html',attempt:1,secret_prompt:'NOT_PUBLIC'}},
  {id:61,kind:'model',state:'error',title:'Quelldatei nicht lesbar',
    meta:{file_name:'index.html',done_reason:'length',thinking_chars:1900,
      raw_thinking:'NEVER_SHOW_INTERNAL_THOUGHTS'}},
],expanded:false});
assert(steps.textContent.includes('Ich fordere „index.html“ an'),
  'public progress note must explain the concrete file action');
assert(steps.textContent.includes('fehlt noch ein nutzbares Ergebnis'),
  'file blocker must be explained in first person');
assert.equal(steps.querySelector('.work-digest'),null,'no collapsed duplicate preview');
assert(steps.querySelector('.work-counts').textContent.includes('2 Schritte'),
  'collapsed summary must show work volume');
assert(!steps.textContent.includes('NEVER_SHOW_INTERNAL_THOUGHTS')
  && !steps.textContent.includes('NOT_PUBLIC'),
  'no private model thinking/prompt content in narrative');
assert(steps.textContent.includes('Core-Endgrundlength')
  && steps.textContent.includes('Denkstatus (Zeichen)1900'),
  'new bounded diagnostic fields are available after opening');
const liveNarration = work.create({live:true,expanded:true,events:[]});
work.add(liveNarration.querySelector('.work-body'),
  {id:62,kind:'tool',state:'running',title:'Python-Job eingereiht',meta:{job_id:123}});
assert(liveNarration.textContent.includes('isolierten Python-Worker'),
  'live SSE event must update first-person progress');
assert(liveNarration.querySelector('.work-counts').textContent.includes('1 Schritt'),
  'live counter must update when a new event arrives');
// 0.5.67: a full local context window (3250 + 846 = 4096) is named as such,
// with its size, instead of a generic "abgeschnitten".
const windowFull = work.create({events:[
  {id:64,kind:'tool',state:'info',title:'Kontextfenster ermittelt',
    meta:{context_tokens:4096,model:'ember-coreui:latest'}},
  {id:65,kind:'model',state:'error',title:'Quelldatei nicht lesbar',
    meta:{file_name:'index.html',reason:'context_window_full',context_tokens:4096,
      eval_count:846,prompt_eval_count:3250,done_reason:'length'}},
  {id:66,kind:'tool',state:'error',title:'Unvollstaendiger Python-Code nicht ausgefuehrt',
    meta:{reason:'output_truncated'}},
],expanded:true});
assert(windowFull.textContent.includes('Kontextfenster (4096 Tokens)'),
  'the detected window size must be explained');
assert(windowFull.textContent.includes('Mein Kontextfenster war ausgeschöpft (4096 Tokens)'),
  'a full window must not be shown as a generic truncation');
assert(windowFull.textContent.includes('Kontextfenster (Tokens)4096'),
  'the window size must be available in the details');
assert(windowFull.textContent.includes('führe es deshalb nicht aus'),
  'blocked incomplete Python must be explained truthfully');

// 0.5.67: an unreadable cloud tool reply names its bounded reason and the
// single self-correction, never the private model text.
const toolFix = work.create({events:[
  {id:67,kind:'tool',state:'error',title:'Werkzeugantwort nicht lesbar',
    meta:{reason:'multiple_tool_blocks',response_bytes:2777,model:'gemma4:31b-cloud'}},
  {id:68,kind:'model',state:'running',title:'Werkzeugantwort wird einmal korrigiert',
    meta:{reason:'multiple_tool_blocks'}},
  {id:69,kind:'tool',state:'success',title:'Werkzeugantwort korrigiert',
    meta:{reason:'tool_reply_corrected'}},
],expanded:true});
assert(toolFix.textContent.includes('mehrere Werkzeugblöcke in einer Antwort')
  && toolFix.textContent.includes('Daraus führe ich nichts aus')
  && toolFix.textContent.includes('einmal in der vorgesehenen Form neu')
  && toolFix.textContent.includes('Ich setze sie jetzt um'),
  'tool reply correction must be narrated with its reason');

// 0.5.68: Claude-Code-like flow. Routine steps fold into one muted line per
// sequence, Mara's narration stays readable text, a task card lists files.
const flow = work.create({events:[
  {id:201,kind:'run',state:'info',title:'Auftrag gestartet',meta:{}},
  {id:202,kind:'model',state:'running',title:'Modellstream gestartet',meta:{model:'gemma4:31b-cloud'}},
  {id:203,kind:'tool',state:'info',title:'Projektdateien geplant',
    meta:{file_count:3,file_list:['index.html','style.css','main.js','../evil']}},
  {id:204,kind:'tool',state:'info',title:'Einzeldatei angefordert',meta:{file_name:'index.html',attempt:1}},
  {id:205,kind:'model',state:'success',title:'Quelldatei empfangen',
    meta:{file_name:'index.html',eval_count:1200}},
  {id:206,kind:'tool',state:'info',title:'Einzeldatei angefordert',meta:{file_name:'style.css',attempt:1}},
],expanded:true});
const flowEntries = flow.querySelector('.work-entries');
assert.equal(flowEntries.children.length,6,'every event keeps exactly one entry');
const firstRun = flowEntries.children[0];
assert(firstRun.className.includes('work-run-head'),'a routine sequence starts a folded run');
assert.equal(firstRun.querySelector('.work-run-toggle').textContent,'2 technische Schritte anzeigen▸');
assert.equal(flowEntries.children[1].hidden,true,'folded steps stay hidden');
firstRun.querySelector('.work-run-toggle').handlers.click();
assert.equal(flowEntries.children[1].hidden,false,'expanding a run shows each step');
assert(flowEntries.children[2].className.includes('work-narration'),'a planned file list is narrated');
assert(flow.textContent.includes('Ich erstelle 3 Dateien und prüfe jede einzeln: index.html, style.css, main.js.'));
assert(!flow.textContent.includes('../evil'),'only safe basenames reach the file list');
assert(flowEntries.children[3].querySelector('.work-run-toggle').textContent
  .startsWith('3 technische Schritte anzeigen'),'a new run follows the narration');
const tasksCard = flow.querySelector('.work-tasks');
assert.equal(tasksCard.hidden,false,'two or more files show a task card');
assert(tasksCard.textContent.includes('Projektdateien · 1 von 3 fertig'));
assert(tasksCard.querySelector('.work-task-done').textContent.includes('index.html'));
assert(tasksCard.querySelector('.work-task-running').textContent.includes('style.css'));
assert(tasksCard.querySelector('.work-task-pending').textContent.includes('main.js'));
const liveStatus = work.create({live:true,expanded:true,startedAt:Date.now() - 125000});
work.add(liveStatus.querySelector('.work-body'),{id:220,kind:'model',state:'running',
  title:'Quelldatei wird erzeugt',meta:{file_name:'gallery.html',eval_count:4200}});
assert(liveStatus.querySelector('.work-status').textContent
  .includes('Schreibe gallery.html · 2 Min. 5 Sek. · 4,2k Tokens'),
  'the live status names the activity, elapsed time and tokens');
assert.equal(saved.querySelector('.work-status'),null,'a finished reply has no live status line');

// Public project commentary stays readable between actual tool events like a
// continuous terminal-agent run; its commands remain expandable and sourced
// from verified tool events, not a displayed private chain of thought.
const narratedRun = work.create({events:[
  {id:810,kind:'commentary',state:'info',title:'Mara meldet ihren naechsten Schritt',
    meta:{source:'model_public_text',
      public_note:'Ich habe die Projektdateien untersucht und prüfe jetzt den JavaScript-Test.',
      raw_thinking:'PRIVATE_INTERNAL_TEXT'}},
  {id:811,kind:'tool',state:'running',title:'Schritt 2: Projekt ausfuehren',
    meta:{reason:'agent_loop'}},
  {id:812,kind:'tool',state:'success',title:'Schritt 2: Projekt ausfuehren',
    meta:{reason:'verified_tool_result'}},
  {id:813,kind:'commentary',state:'info',title:'Mara ordnet das Werkzeugergebnis ein',
    meta:{source:'verified_tool_result',
      public_note:'Der ausgeführte Befehl endete mit Exitcode 0. Ich prüfe nun die Auswirkungen.'}},
  {id:814,kind:'commentary',state:'info',title:'Mara meldet ihren naechsten Schritt',
    meta:{source:'model_public_text',
      public_note:'Die Prüfung ist abgeschlossen, jetzt prüfe ich den gespeicherten Arbeitsstand.'}}
]});
const narratedEntries = narratedRun.querySelector('.work-entries');
assert(narratedEntries.children[0].className.includes('work-narration'),
  'the next action is an inline Mara paragraph');
assert.equal(narratedEntries.children[1].querySelector('.work-run-toggle').textContent,
  '1 Werkzeugaktion · Details anzeigen▸',
  'only an actually returned tool event contributes to the action count');
assert(narratedEntries.children[2].hidden,'technical success details stay folded');
assert(narratedEntries.children[3].textContent.includes('Exitcode 0')
  && narratedEntries.children[4].textContent.includes('Arbeitsstand'),
  'verified tool outcome and following Mara commentary appear without manual expansion');
assert(!narratedRun.textContent.includes('PRIVATE_INTERNAL_TEXT'),
  'private reasoning remains excluded from persistent work view');

// Issue #115 and Starlight lore: the interface says "Core", never "Modell"
// or "Core-Aufruf". Internal event names stay unchanged.
const coreTitles = ['Modellstream vorbereitet','Modellstream gestartet','Modellaufruf gestartet',
  'Modellstream empfangen','Modellantwort empfangen','Modellstream abgeschnitten',
  'Modellstream fehlgeschlagen','Modellaufruf ohne Antwort','Modellstream unvollstaendig',
  'Modellwarteschlange nicht verfuegbar','Modellprobe kuenftig'];
const coreWording = work.create({expanded:true,events:coreTitles.map((title,n)=>({
  id:400+n,kind:'model',state:n%3 ? 'info' : 'error',title,meta:{model:'gemma4:31b-cloud'}}))});
assert(!/Modell|Core-Aufruf|Core-Übertragung/.test(coreWording.textContent),
  'no "Modell" or "Core-Aufruf" anywhere in the visible work history');
assert(coreWording.textContent.includes('Ich bereite meine Antwort vor. Sie ist noch nicht fertig.')
  && coreWording.textContent.includes('Ich bearbeite deine Anfrage.')
  && coreWording.textContent.includes('Ich konnte meine Antwort nicht vollständig abschließen. Ich prüfe die Ursache.'),
  'the #115 sentences are phrased naturally');
assert.equal(work.displayTitle('Modellstream gestartet'),'Ich bearbeite deine Anfrage');
// #374 (0.9.25): a request to the Core without an answer names its class, in Mara's words, without "Modell".
const coreCallNote = (title, reason) => work.note(work.normalize({id:950,kind:'model',state:'error',title,meta:{reason}}));
assert.equal(coreCallNote('Anfrage an den Core fehlgeschlagen','provider_rate_limited'),
  'Der Anbieter meldet zu viele Anfragen. Ich sende die Anfrage nicht automatisch erneut.');
assert.equal(coreCallNote('Modellstream fehlgeschlagen','provider_auth_refused'),
  'Der Anbieter hat den API-Schlüssel abgelehnt. Ich sende die Anfrage nicht erneut.');
assert.equal(coreCallNote('Modellstream fehlgeschlagen','stream_timeout'),
  'Ich konnte meine Antwort nicht vollständig abschließen. Ich prüfe die Ursache.', 'other stream reasons keep the old note');
assert.equal(coreCallNote('Anfrage an den Core fehlgeschlagen','something_else'),
  'Meine Anfrage an den Core brachte keine Antwort. Ich sende sie nicht automatisch erneut.');
assert.equal(coreCallNote('Externer Core nicht verfuegbar, Standard-Core antwortet','provider_credentials_missing'),
  'Für den gewählten externen Core ist kein lesbarer API-Schlüssel hinterlegt. Ich antworte mit dem Standard-Core.');
const coreCallRun = work.create({expanded:true,events:[
  {id:960,kind:'model',state:'error',title:'Anfrage an den Core fehlgeschlagen',
    meta:{reason:'provider_context_exceeded',provider:'external',http_code:400,provider_context_tokens:32768,context_tokens:131072}},
  {id:961,kind:'model',state:'error',title:'Anfrage an den Core fehlgeschlagen',meta:{reason:'provider_rate_limited',http_code:429,retry_after_s:30}},
  {id:962,kind:'run',state:'info',title:'Auftrag nach fehlgeschlagener Anfrage an den Core unterbrochen',meta:{reason:'provider_rate_limited'}},
  {id:963,kind:'model',state:'info',title:'Externer Core nicht verfuegbar, Standard-Core antwortet',meta:{reason:'core_not_offered'}}]});
assert(!/Modell|Core-Aufruf|\u2013|\u2014/.test(coreCallRun.textContent)
  && coreCallRun.textContent.includes('Mein Core konnte nicht antworten')
  && coreCallRun.textContent.includes('Auftrag unterbrochen')
  && coreCallRun.textContent.includes('Der externe Core ist nicht verfügbar')
  && coreCallRun.textContent.includes('Die Anfrage passt nicht in das Kontextfenster des Anbieters.')
  && coreCallRun.textContent.includes('Der Anbieter bietet den gewählten externen Core nicht mehr an.'),
  'a failed request to the Core, its run and an unusable external Core read naturally: ' + coreCallRun.textContent);
assert.equal(work.note(work.normalize({id:900,kind:'error',state:'error',
  title:'Modellstream unvollstaendig',meta:{reason:'provider_refused',error_type:'ollama_architecture'}})),
  'Mein Core hat die Anfrage mit einem Fehler beendet. Ich starte sie nicht automatisch erneut.',
  'provider errors do not claim a broken transfer or a tool fallback');
// 0.8.43 (#115): a loaded skill reads as a work instruction with its real name, not as a tool.
assert.equal(work.displayTitle('Skill geladen: werkzeuge'),'Arbeitsanleitung geladen (werkzeuge)');
assert.equal(work.displayTitle('Skill geladen: ger-language'),'Arbeitsanleitung geladen (ger-language)');
assert.equal(work.displayTitle('Schritt 1 von 6: Skill geladen'),'Schritt 1 von 6: Arbeitsanleitung geladen');
assert.equal(work.displayTitle('Skill geladen'),'Arbeitsanleitung geladen');
assert.equal(work.displayTitle('Skill geladen: <b>x</b>'),'Skill geladen: <b>x</b>','only a real skill id is named');
assert.equal(work.normalize({id:1,kind:'model',state:'info',title:'Modellstream gestartet'}).title,
  'Modellstream gestartet','the stored event name itself is not renamed');

const futureTool = work.create({events:[{id:71,kind:'tool',state:'running',
  title:'Neuen Repository-Pruefschritt gestartet'}],expanded:false});
assert(futureTool.textContent.includes('Ich führe gerade „Neuen Repository-Pruefschritt gestartet“ aus'),
  'future tool events must receive a generic evidence-based explanation');


// 0.5.56: optional in-band, genuinely public commentary must be
// separate from automatically explained server events.
const modelPublic = work.create({events:[{
  id:72,kind:'commentary',state:'info',title:'Mara meldet ihren naechsten Schritt',
  meta:{public_note:'Ich pruefe zuerst die vorhandene HTML-Datei.',
    source:'model_public_text',raw_thinking:'DO_NOT_LEAK'}
}],expanded:false});
assert(modelPublic && modelPublic.textContent.includes('Ich pruefe zuerst die vorhandene HTML-Datei.'));
assert(!modelPublic.textContent.includes('Öffentliche Zwischenmeldung'),
  'only public prose appears, without provenance badge');
assert(!modelPublic.textContent.includes('DO_NOT_LEAK'));
assert(!modelPublic.textContent.includes('Automatisch erläutert'));
assert.equal(work.normalize({id:73,kind:'commentary',state:'info',
  title:'Mara meldet ihren naechsten Schritt',meta:{raw_thinking:'SECRET'}}),null);
assert.equal(modelPublic.querySelector('.work-chevron'),null,'no outer disclosure arrow');

// 0.7.61: image failures explain a recognized root category and their last
// confirmed worker phase. They never echo raw job logs, prompts or private IDs.
const imageFailure = work.create({events:[{
  id: 280,kind:'tool',state:'error',title:'Bild nicht erzeugt',
  meta:{source:'image',reason:'image_worker_exit',exit_code:137,
    image_phase:'sampling',step:2,steps:4,model:'flux2-klein-9b',
    image_encoder:'ponpoke-uncensored-q8_0',image_px:1024,
    reference_count:5,time_limit_s:1000,elapsed_s:999,peak_rss_mb:17792,
    raw_log:'SECRET-JOB-LOG',prompt:'SECRET-PROMPT'},
  time:'2026-11-15T12:38:22Z'
}]});
assert(imageFailure.textContent.includes('Exitcode: 137')
  && imageFailure.textContent.includes('Zuletzt bestätigt: Bild berechnen')
  && imageFailure.textContent.includes('Schritt 2 von 4'),
  'image errors report a specific confirmed cause and phase');
assert(imageFailure.textContent.includes('FLUX') === false
  && imageFailure.textContent.includes('ponpoke-uncensored-q8_0'),
  'technical model details are kept without inventing a prose model label');
assert(imageFailure.textContent.includes('Referenzbilder5')
  && imageFailure.textContent.includes('Bild-Zeitlimit (s)1000')
  && imageFailure.textContent.includes('Bild-Laufzeit (s)999')
  && imageFailure.textContent.includes('Maximaler Bild-RAM (MB)17792'),
  'owner can read bounded worker runtime and 5 reference pictures');
assert(!imageFailure.textContent.includes('SECRET'),
  'raw worker logs and image prompts must not appear in the work trail');
const unknownImageFailure = work.create({events:[{
  id: 281,kind:'tool',state:'error',title:'Bild nicht erzeugt',
  meta:{source:'image',reason:'image_failed'}
}]});
assert(unknownImageFailure.textContent.includes('keinen genauer klassifizierbaren Grund'),
  'unknown image errors are never falsely classified');
const genericFailure = work.create({events:[{
  id: 282,kind:'tool',state:'error',title:'Unbekanntes Werkzeug fehlgeschlagen',
  meta:{reason:'response_invalid',error_type:'ValueError'}
}]});
assert(genericFailure.textContent.includes('Grund: response_invalid')
  && genericFailure.textContent.includes('Fehlertyp: ValueError'),
  'generic errors show available verified metadata without inventing causes');
// 0.8.15: a refused work decision names its form in words (structure only, never model text).
const decisionFailure = work.create({events:[{
  id: 283,kind:'run',state:'error',title:'Projektauftrag ohne bestaetigten Abschluss unterbrochen',
  meta:{reason:'task_decision_invalid',error_type:'block_unclosed',step:24}
}]});
// #374 (0.9.46): the stop of a project run is told by its reason, the form in words after it; the server's
// code stays in the step's details instead of the sentence.
assert(decisionFailure.textContent.includes('Meine Antwort war kein verwertbarer nächster Arbeitsschritt. Deshalb unterbreche ich den Auftrag, '
    + 'statt ihn als erledigt zu melden. Fehlertyp: ein Steuerblock ohne passenden Abschluss-Marker.')
  && !decisionFailure.textContent.includes('Grund: task_decision_invalid'),
  'the form of a refused decision is readable');
assert(decisionFailure.textContent.includes('task_decision_invalid'), 'the reason code stays in the step details');
// 0.8.17: a cut answer and an unclosed tool block are named; two new notes read in Mara's words.
const cutFailure = work.create({events:[
  {id: 284,kind:'run',state:'error',title:'Projektauftrag ohne bestaetigten Abschluss unterbrochen',
    meta:{reason:'task_decision_invalid',error_type:'output_truncated',done_reason:'length',step:23}},
  {id: 285,kind:'run',state:'error',title:'Projektauftrag ohne bestaetigten Abschluss unterbrochen',
    meta:{reason:'task_decision_invalid',error_type:'tool_unclosed',step:9}},
  {id: 286,kind:'tool',state:'info',title:'Werkzeugmarker ohne Werkzeug in diesem Zug entfernt',
    meta:{reason:'native_tool_not_offered'}},
  {id: 287,kind:'tool',state:'info',title:'Werkzeug fuer diesen Auftrag beendet: dreimal dasselbe Ergebnis',
    meta:{reason:'repeated_identical_tool_disabled',source:'web'}},
  {id: 288,kind:'model',state:'info',title:'Antwort ohne Steuerblock auf gepruefte Werkzeugschritte gestuetzt',
    meta:{reason:'task_prose_answer',step:11}}
]});
// 0.8.18: a plain answer accepted on confirmed tool steps reads in Mara's words.
assert(cutFailure.textContent.includes('Ob die Antwort gespeichert wurde, steht im folgenden Schritt.'),
  'a draft is narrated without asserting completion: ' + cutFailure.textContent);
assert(cutFailure.textContent.includes('Fehlertyp: eine an der Ausgabegrenze abgeschnittene Antwort')
  && cutFailure.textContent.includes('Fehlertyp: ein Werkzeugblock ohne Schlussmarker')
  && cutFailure.textContent.includes('Mit angehängten Dateien nutze ich in diesem Zug kein Plan- oder Bauwerkzeug')
  && cutFailure.textContent.includes('Ich nutze es in diesem Auftrag nicht mehr und arbeite mit dem vorhandenen Stand weiter'),
  'cut answers, unclosed blocks and the two 0.8.17 notes are readable: ' + cutFailure.textContent);
// 0.8.30: a tool block chosen in the reply and again in its correction runs without the text around it.
const confirmedBlock = work.create({events:[{
  id: 2881,kind:'tool',state:'info',title:'Werkzeugblock nach Korrektur bestaetigt',
  meta:{reason:'tool_block_confirmed'}
}]});
assert(confirmedBlock.textContent.includes('Ich habe zweimal dasselbe Werkzeug gewählt. Ich führe den Werkzeugblock aus; der Text darum gehört nicht dazu.'),
  'a confirmed tool block is narrated in Mara\'s words: ' + confirmedBlock.textContent);

// 0.8.32: a rejected file change is told once by Mara's note; the raw tool and step errors fold
// into the technical steps and are counted there. Other errors stay visible, and so does a stop.
const editNote = 'Dateiänderung nicht gespeichert: SUCHEN-Text stimmt nicht mit dem gespeicherten Dateiinhalt überein. '
  + 'Der gespeicherte Stand bleibt erhalten. Ich lese die Datei neu und setze die Änderung genau am gespeicherten Text an.';
const rejectedEdit = work.create({events:[
  {id:2901,kind:'commentary',state:'info',title:'Mara meldet ihren naechsten Schritt',meta:{public_note:'Ich ändere die Datei main.js',source:'agent_loop'}},
  {id:2902,kind:'tool',state:'running',title:'Schritt 3: Projektdatei aendern',meta:{step:3,reason:'agent_loop'}},
  {id:2903,kind:'tool',state:'error',title:'Projektdatei nicht geaendert',meta:{source:'project_files'}},
  {id:2904,kind:'tool',state:'error',title:'Schritt 3: Projektdatei aendern',meta:{step:3,reason:'tool_result_error'}},
  {id:2905,kind:'commentary',state:'info',title:'Mara ordnet das Werkzeugergebnis ein',meta:{public_note:editNote,source:'verified_tool_result'}},
  {id:2906,kind:'tool',state:'info',title:'Datei nach fehlgeschlagener Änderung erneut lesen',meta:{reason:'edit_recovery_read',step:3}},
]});
// Only the lines shown without opening the technical steps.
const shownLines = node => node.className.split(' ').includes('work-narration') ? [node.textContent]
  : node.className.split(' ').includes('work-run-head') ? [node.children[0].textContent]
  : node.children.flatMap(shownLines);
const rejectedShown = shownLines(rejectedEdit);
const rejectedText = rejectedShown.join('\n');
assert.equal(rejectedText.split(editNote).length - 1, 1, 'the rejected change is told once: ' + rejectedText);
assert(!rejectedText.includes('ist fehlgeschlagen') && !rejectedText.includes('Abschluss ist nicht bestätigt'),
  'no red duplicate lines for the same rejected change: ' + rejectedText);
assert(rejectedText.includes('1 Werkzeugaktion · 1 fehlgeschlagen · Details anzeigen'),
  'the failure is still counted in the technical steps: ' + rejectedText);
// 0.9.51: the stored title "Schritt 3: Projektdatei aendern" is shown with its umlaut.
assert(rejectedEdit.textContent.includes('Der Schritt „Schritt 3: Projektdatei ändern“ ist fehlgeschlagen')
  && !rejectedEdit.textContent.includes('aendern'),
  'the step error stays in the technical details, with the umlaut of the shown step');
const otherErrors = shownLines(work.create({events:[
  {id:2911,kind:'tool',state:'error',title:'Schritt 4: Projektdatei lesen',meta:{step:4,reason:'tool_result_error'}},
  {id:2912,kind:'tool',state:'error',title:'Wiederholte Dateiänderung ohne Speicherung gestoppt',meta:{reason:'same_file_edit_rejected_twice',step:5}},
]})).join('\n');
assert(otherErrors.includes('Der Schritt „Schritt 4: Projektdatei lesen“ ist fehlgeschlagen'),
  'any other failed step is still shown: ' + otherErrors);
assert(otherErrors.includes('Meine Änderung an dieser Datei passte zweimal nicht zum gespeicherten Stand. Ich höre hier auf, statt weiter zu raten; der gespeicherte Stand bleibt erhalten.'),
  'the stop after two rejected changes is told in Mara\'s words: ' + otherErrors);

// 0.8.59: a blocked search names the engines and Wikipedia; the step error folds into the
// technical steps (operator, 04.12.2026: red "Schritt 1 von 6: Websuche ist fehlgeschlagen" lines).
const blockedSearch = shownLines(work.create({events:[
  {id:2931,kind:'tool',state:'running',title:'Schritt 1 von 6: Websuche',meta:{step:1,reason:'agent_loop'}},
  {id:2932,kind:'tool',state:'running',title:'Websuche gestartet',meta:{source:'web'}},
  {id:2933,kind:'tool',state:'info',title:'Websuche beendet',meta:{knowledge_hits:0,source:'web',
    reason:'research_search_engines_blocked',search_provider:'wikipedia',
    blocked_engines:'brave:too_many_requests/duckduckgo:captcha/google_cse:too_many_requests/startpage:suspended'}},
  {id:2934,kind:'tool',state:'error',title:'Schritt 1 von 6: Websuche',meta:{step:1,reason:'research_search_engines_blocked'}},
]})).join('\n');
assert(blockedSearch.includes('Die Suchmaschinen haben die Suche abgewiesen: Brave (zu viele Anfragen), DuckDuckGo (CAPTCHA), '
  + 'Google CSE (zu viele Anfragen), Startpage (nach CAPTCHA pausiert). Auch Wikipedia hatte keinen passenden Artikel.'),
  'the blocked engines are named: ' + blockedSearch);
// The raw reason stays in the folded details (after ⓘ), never in the sentence itself.
assert(!blockedSearch.includes('ist fehlgeschlagen')
  && !blockedSearch.split('\n').some(line => line.split('ⓘ')[0].includes('research_search_engines_blocked')),
  'no red step line and no raw reason for a blocked search: ' + blockedSearch);
const wikiHelped = work.create({events:[{id:2941,kind:'tool',state:'info',title:'Websuche beendet',meta:{knowledge_hits:2,
  source:'web',search_provider:'wikipedia',blocked_engines:'duckduckgo:captcha'}}]}).textContent;
assert(wikiHelped.includes('Die Suchmaschinen haben die Suche abgewiesen: DuckDuckGo (CAPTCHA). Ich habe direkt in Wikipedia nachgeschlagen und prüfe die Artikel.'),
  'Wikipedia answered directly: ' + wikiHelped);
const wikiOutage = work.create({events:[{id:2942,kind:'tool',state:'info',title:'Websuche beendet',meta:{knowledge_hits:1,
  source:'web',search_provider:'wikipedia',reason:'research_search_backend_unavailable'}}]}).textContent;
assert(wikiOutage.includes('Der Websuchdienst ist gerade nicht erreichbar. Ich habe direkt in Wikipedia nachgeschlagen und prüfe die Artikel.'),
  'an outage with Wikipedia hits: ' + wikiOutage);
const forged = work.create({events:[{id:2943,kind:'tool',state:'info',title:'Websuche beendet',meta:{knowledge_hits:0,
  source:'web',blocked_engines:'<img src=x>:captcha/brave:password'}}]}).textContent;
assert(forged.includes('Die Websuche hat keine verwertbaren Treffer geliefert.') && !forged.includes('<img') && !forged.includes('password'),
  'malformed engine lists are ignored: ' + forged);
const otherWebError = shownLines(work.create({events:[
  {id:2951,kind:'tool',state:'error',title:'Schritt 2: Websuche',meta:{step:2,reason:'tool_result_error'}},
]})).join('\n');
assert(otherWebError.includes('Der Schritt „Schritt 2: Websuche“ ist fehlgeschlagen'),
  'any other web step failure stays visible: ' + otherWebError);

// 0.8.33: the check after six changes of one file and the pause after ten, in Mara's words.
const churn = shownLines(work.create({events:[
  {id:2921,kind:'model',state:'info',title:'Abschluss nach sechs Aenderungen derselben Datei angefordert',meta:{reason:'same_file_change_check',step:6}},
  {id:2922,kind:'tool',state:'info',title:'Lauf nach zehn Aenderungen derselben Datei pausiert',meta:{reason:'same_file_changed_repeatedly',step:10}},
]})).join('\n');
assert(churn.includes('Ich habe dieselbe Datei jetzt sechsmal geändert. Ich prüfe, ob der Auftrag erfüllt ist, statt sie weiter umzubauen.')
  && churn.includes('Ich habe dieselbe Datei zehnmal geändert, ohne fertig zu werden. Ich pausiere hier mit einem Zwischenstand; alle Änderungen bleiben gespeichert.'),
  'the check and the pause are told, not folded away: ' + churn);

const searchOutage = work.create({events:[{
  id:289, kind:'tool', state:'info', title:'Websuche beendet',
  meta:{reason:'research_search_backend_unavailable',knowledge_hits:0,source:'web'}
}]});
assert(searchOutage.textContent.includes('Der Websuchdienst ist gerade nicht erreichbar.'),
  'a search outage is distinguished from a valid empty result');

// 0.5.62: actual source-code chunks display below the same live work
// timeline. They are never loaded into saved events or rendered as HTML.
const liveCode = work.create({live:true,expanded:true});
const liveCodeBody = liveCode.querySelector('.work-body');
assert.equal(work.source(liveCodeBody,{phase:'begin',file_name:'index.html',attempt:1}),true);
assert.equal(work.source(liveCodeBody,{phase:'chunk',file_name:'index.html',
  attempt:1,text:'<!DOCTYPE html>\\n<html lang="de">'}),true);
assert(liveCode.textContent.includes('<!DOCTYPE html>') && liveCode.textContent.includes('index.html'));
assert.equal(work.source(liveCodeBody,{phase:'chunk',file_name:'../passwd',attempt:1,text:'SECRET'}),false);
assert.equal(work.source(liveCodeBody,{phase:'chunk',file_name:'index.html',
  attempt:1,text:'<script>not-html-executed</script>'}),true);
assert(liveCode.textContent.includes('<script>not-html-executed</script>'));
assert(!liveCode.textContent.includes('SECRET'));
assert.equal(work.source(liveCodeBody,{phase:'end',file_name:'index.html',attempt:1}),true);
assert(liveCode.textContent.includes('Prüfung läuft'));
const oldCodePanel=liveCodeBody.querySelector('.work-source');
assert.equal(work.source(liveCodeBody,{phase:'begin',file_name:'styles.css',attempt:1}),true);
assert.equal(liveCodeBody.querySelector('.work-source-file').textContent,'styles.css');
assert(!liveCode.textContent.includes('not-html-executed'), 'preview replaces previous file');
assert.equal(work.source(liveCodeBody,{phase:'chunk',file_name:'index.html',attempt:1,text:'stale'}),false);
const history=work.create({events:[{id:180,kind:'model',state:'success',
  title:'Modellstream empfangen',meta:{model:'gpt-oss:120b'}}],expanded:true});
assert(!history.querySelector('.work-source'), 'private source preview is not reloaded as history');

// 0.5.60: SSE bursts must reveal one work event at a time, writing the
// complete safe public note before displaying the next event. Storage is not
// delayed, only its visual presentation.
const timers = [];
let timerId = 0;
sandbox.window.setTimeout = fn => {
  const timer = {id:++timerId,fn,cancelled:false};
  timers.push(timer);
  return timer.id;
};
sandbox.window.clearTimeout = id => {
  const entry = timers.find(timer => timer.id === id);
  if (entry) entry.cancelled = true;
};
sandbox.window.matchMedia = () => ({matches:false});
function tickWork(max = 1500) {
  let count = 0;
  while (timers.length && count < max) {
    const timer = timers.shift();
    if (!timer.cancelled) timer.fn();
    count++;
  }
  assert(count < max,'typing animation must terminate');
}
const queued = work.create({live:true,expanded:true});
const queuedBody = queued.querySelector('.work-body');
// 0.5.68: only Mara's narration is typed; routine steps fold at once.
const taskTitles = ['Mara hat die Umsetzung des gespeicherten Plans gewaehlt',
  'Freigegebenes Webprojekt im Quelltextmodus gestartet',
  'Homepage-Projektdateien erkannt','Projektquellen vollstaendig'];
taskTitles.forEach((title,n) => work.add(queuedBody,{
  id:101+n,kind:'run',state:'info',title,meta:{}
}));
assert.equal(queuedBody.querySelector('.work-entries').children.length,1,
  'a burst may display only its first step initially');
const firstNote = queuedBody.querySelector('.work-note-text');
assert.equal(firstNote.textContent,'','first explanation begins empty');
assert.equal(work.add(queuedBody,{id:104,kind:'run',state:'info',
  title:'Projektquellen vollstaendig',meta:{}}),false,
  'SSE duplicates already pending must not produce two rows');
assert.equal(queuedBody._workQueue.length,3,'remaining steps stay queued');
const firstTick = timers.shift();
assert(firstTick && !firstTick.cancelled);
firstTick.fn();
assert(firstNote.textContent.length>0
  && firstNote.textContent.length<90,'safe note appears gradually');
assert.equal(queuedBody.querySelector('.work-entries').children.length,1,
  'second event must wait until first note is complete');
tickWork();
assert.equal(queuedBody.querySelector('.work-entries').children.length,4);
assert(queuedBody.textContent.includes('Ich setze den bereits gespeicherten Projektplan um')
  && queuedBody.textContent.includes('Alle angeforderten Quelltexte sind vorhanden'),
  'typed steps must retain complete safe narratives');
assert(queued.querySelector('.work-counts').textContent.includes('4 Schritte'));
assert.equal(queuedBody._workQueue.length,0,'no SSE events silently discarded');

// Collapse during an animation: finish all queued notes immediately.
const collapsedLive = work.create({live:true,expanded:true});
const collapsedBody = collapsedLive.querySelector('.work-body');
taskTitles.forEach((title,n) => work.add(collapsedBody,{
  id:121+n,kind:'run',state:'info',title,meta:{}
}));
work.flush(collapsedBody);
assert.equal(collapsedLive.querySelector('.work-toggle'),null);
assert.equal(collapsedBody.hidden,false);
assert.equal(collapsedBody.querySelector('.work-entries').children.length,4);
assert(!collapsedBody.textContent.includes('SECRET'));
assert.equal(collapsedBody._workQueue.length,0);
tickWork();

// Motion-accessibility: on reduced-motion devices, all steps render without
// an animation and saved work never retypes after a reload.
sandbox.window.matchMedia = () => ({matches:true});
const reduced = work.create({live:true,expanded:true});
const reducedBody = reduced.querySelector('.work-body');
taskTitles.forEach((title,n) => work.add(reducedBody,{
  id:141+n,kind:'run',state:'info',title,meta:{}
}));
assert.equal(reducedBody.querySelector('.work-entries').children.length,4);
assert.equal(timers.length,0);
const finishedHistory = work.create({expanded:true,events:taskTitles.map((title,n)=>({
  id:141+n,kind:'run',state:'info',title,meta:{}
}))});
// 0.9.51: the stored title "Projektquellen vollstaendig" is shown with its umlaut.
assert(finishedHistory.textContent.includes('Projektquellen vollständig'),
  'saved history renders synchronously and in order');
// 0.5.76: a plain answer shows no Arbeitsweg, real work and errors do.
const plain = [
  {id: 1, kind: 'run', state: 'running', title: 'Auftrag gestartet', meta: {}},
  {id: 2, kind: 'run', state: 'success', title: 'Kontext vorbereitet', meta: {}},
  {id: 3, kind: 'tool', state: 'info', title: 'Privates Wissen durchsucht', meta: {knowledge_hits: 0, knowledge_sources: 0}},
  {id: 4, kind: 'model', state: 'running', title: 'Modellstream gestartet', meta: {}},
  {id: 5, kind: 'run', state: 'success', title: 'Antwort gespeichert', meta: {}},
];
assert.equal(work.substantive(plain), false, 'a plain answer needs no Arbeitsweg');
const withHits = plain.map(e => e.id === 3
  ? {...e, state: 'success', meta: {knowledge_hits: 4, knowledge_sources: 2}} : e);
assert.equal(work.substantive(withHits), true, 'private knowledge hits are shown');
assert.equal(work.substantive([...plain, {id: 6, kind: 'tool', state: 'error', title: 'Werkzeugantwort nicht lesbar',
  meta: {reason: 'tool_marker_without_block'}}]), true, 'errors are shown');
assert.equal(work.substantive([...plain, {id: 7, kind: 'artifact', state: 'success', title: 'Downloaddateien gesichert',
  meta: {}}]), true, 'files are shown');
assert.equal(work.substantive([...plain, {id: 8, kind: 'model', state: 'running', title: 'Werkzeugantwort wird einmal korrigiert',
  meta: {}}]), true, 'a correction round is shown');
assert.equal(work.substantive([...plain, {id: 9, kind: 'model', state: 'running', title: 'Anhang wird angesehen',
  meta: {}}]), true, 'looking at an attachment is shown');
assert.equal(work.substantive([]), false);
const app = fs.readFileSync(path.join(__dirname, '../js/console-app.js'), 'utf8');
assert(app.includes('window.CoreUIWorkEvents.substantive(record.work_events)'),
  'finished replies only get an Arbeitsweg with real work');

sandbox.window.setTimeout = undefined;
sandbox.window.clearTimeout = undefined;
sandbox.window.matchMedia = undefined;

console.log('P06 inline work-history UI selftest: OK');

// 0.5.87: warnings after info; source cards never claim search hits were read.
const failed = work.create({events:[{id:900,kind:'tool',state:'error',title:'Python-Ausfuehrung fehlgeschlagen',meta:{}}]});
const warning = failed.querySelector('.work-warning');
assert(warning && warning.attributes['aria-label'] === 'Fehler');
const note = failed.querySelector('.work-note');
assert.equal(note.children[note.children.length-2].className,'work-detail');
assert.equal(note.children[note.children.length-1],warning);
const found = work.create({events:[{id:901,kind:'tool',state:'info',title:'Webquelle gefunden',
  meta:{page_url:'https://example.org/news?token=SECRET#top',page_title:'Example news'}}]});
assert(found.textContent.includes('Suchtreffer'));
assert.equal(found.querySelector('.work-site-link').href,'https://example.org/news');
assert(!found.textContent.includes('SECRET'));
assert.equal(found.querySelector('.work-site-icon').referrerPolicy,'no-referrer');
// 0.9.10 (#452): the CoreAI server fetches site icons; the browser never asks the website itself.
const siteIcons = [];
(function collect(node) {
  if (node.className.split(' ').includes('work-site-icon')) siteIcons.push(node);
  node.children.forEach(collect);
})(found);
assert.equal(siteIcons.length,2,'current site and search hit row each show an icon');
for (const icon of siteIcons) {
  assert.equal(icon.src,'./api/site_icon.php?host=example.org','site icons come through the server');
}
const research = work.researchList();
assert(work.researchPage(research,'https://example.org/a','','Aktuelle Seite'));
work.researchPage(research,'https://example.org/a','','Aktuelle Seite');
assert.equal(research._sites.length,1,'repeated browser frames deduplicated');
work.researchPage(research,'https://example.net/b','','Aktuelle Seite');
assert.equal(research._sites[0].status.textContent,'Besucht');
assert.equal(research._sites[1].status.textContent,'Aktuelle Seite');
work.finishResearch(research);
assert(research._sites.every(site=>site.status.textContent === 'Besucht'));
for (const bad of ['javascript:alert(1)','http://localhost/a','http://127.0.0.1/a',
  'http://2130706433/a','https://user:secret@example.org/a','https://x.internal/a']) {
  assert.equal(work.researchPage(research,bad,'',''),false,bad);
}
found.querySelector('.work-site-icon').handlers.error();
assert.equal(found.querySelector('.work-site-icon').hidden,true,'missing favicon keeps fallback');
assert(found.querySelector('.work-research-current'),'web source is shown as a compact event-driven source line');
assert(found.querySelector('.work-research-history'),'source list is initially collapsed');
assert.equal(found.querySelector('.work-research-history').tag,'details');
assert.equal(found.querySelector('.work-research-history').hidden,false,
  'a saved source must reveal its expandable source list, not crash on undefined');
assert.equal(found.querySelector('.work-research-current').hidden,false,
  'a found URL must make its favicon and link visible');
assert.equal(found.querySelector('.work-research-url').textContent,'example.org/news');
assert.equal(research._currentUrl,'https://example.net/b');
assert.equal(research._activeIcon.src,'./api/site_icon.php?host=example.net','current site icon comes through the server');
assert.equal(research.querySelector('.work-research-url').textContent,'example.net/b');
assert.equal(research.querySelector('.work-research-label').textContent,'2 Websites besucht');
assert.equal(found.querySelector('.work-research-label').textContent,'1 Suchtreffer','WEB does not mistake a search hit for a page visit');
assert(found.querySelector('.work-research-current').title.includes('Zuletzt gefundener Suchtreffer'));
assert(!found.querySelector('.work-research-label').textContent.includes('besucht'));
assert(!found.querySelector('.work-research-current').title.includes('besuchte Webseite'));
const codeFold = work.create({live:true,codeOnly:true});
assert(work.source(codeFold.querySelector('.work-body'),{phase:'begin',file_name:'index.html',attempt:1}));
assert.equal(codeFold.querySelector('.work-source').tag,'details');
assert.equal(codeFold.querySelector('.work-source').open,undefined,'live source is folded by default');
assert(app.includes('window.CoreUIWorkEvents.tuckCode(workTimeline,bubble)'), 'finished answer code moves to steps');


// 0.5.89: WEB results must jump the typing queue on the SSE event itself.
const delayedWeb = [];
const tickerWeb = [];
sandbox.window.setTimeout = fn => { delayedWeb.push(fn); return delayedWeb.length; };
sandbox.window.clearTimeout = () => {};
sandbox.window.setInterval = (fn,ms) => { tickerWeb.push({fn,ms}); return tickerWeb.length; };
sandbox.window.clearInterval = () => {};
sandbox.document.hidden = false;
const realtime = work.create({live:true,startedAt:Date.now()});
const realtimeBody = realtime.querySelector('.work-body');
const liveResearch = realtime.querySelector('.work-research');
work.add(realtimeBody,{id:990,kind:'commentary',state:'info',
  title:'Mara meldet ihren naechsten Schritt',
  meta:{source:'agent_loop',public_note:'Ich suche nach: Markenrecht Namensschutz'}});
assert.equal(realtimeBody._workBusy,true,'narration still typing');
work.add(realtimeBody,{id:991,kind:'tool',state:'running',title:'Websuche gestartet',meta:{source:'web'}});
assert.equal(liveResearch.hidden,false,'web activity is shown at search start');
assert.equal(liveResearch._label.textContent,'Suche läuft ...');
work.add(realtimeBody,{id:992,kind:'tool',state:'info',title:'Webquelle gefunden',
  meta:{page_url:'https://example.org/a?private=1',page_title:'Quelle A'}});
assert.equal(liveResearch._sites.length,1,'first source is shown without draining the narration');
assert.equal(liveResearch._currentUrl,'https://example.org/a');
assert.equal(liveResearch._label.textContent,'1 Suchtreffer');
assert.equal(realtimeBody._workQueue.length,1,'only the technical tool start is queued');
work.add(realtimeBody,{id:993,kind:'tool',state:'info',title:'Webquelle gefunden',
  meta:{page_url:'https://example.net/b',page_title:'Quelle B'}});
assert.equal(liveResearch._sites.length,2);
assert.equal(liveResearch._label.textContent,'2 Suchtreffer');
assert.equal(liveResearch._currentUrl,'https://example.net/b');
assert(!tickerWeb.some(timer => timer.ms === 1600), 'WEB source carousel has no cosmetic rotation timer');
const latestRealSource = liveResearch._currentUrl;
tickerWeb.forEach(timer => timer.fn());
assert.equal(liveResearch._currentUrl,latestRealSource,'status updates cannot invent a different active source');
assert.equal(liveResearch.querySelector('.work-research-current').attributes['aria-label'],
  'Zuletzt gefundener Suchtreffer: Quelle B');
work.add(realtimeBody,{id:996,kind:'tool',state:'info',title:'Webquelle gefunden',
  meta:{page_url:'https://example.com/c?secret=removed',page_title:'Quelle C'}});
assert.equal(liveResearch._currentUrl,'https://example.com/c','a new genuine source event updates the highlighted URL');
assert.equal(liveResearch._label.textContent,'3 Suchtreffer');
work.add(realtimeBody,{id:997,kind:'tool',state:'info',title:'Websuche beendet',meta:{knowledge_hits:3}});
assert.equal(liveResearch._currentUrl,'https://example.com/c','finishing a search must not scroll through older hits');
assert.equal(liveResearch._label.textContent,'3 Suchtreffer');
work.add(realtimeBody,{id:994,kind:'tool',state:'success',title:'Schritt 1 von 6: Websuche',meta:{}});
work.add(realtimeBody,{id:995,kind:'commentary',state:'info',
  title:'Mara meldet ihren naechsten Schritt',
  meta:{source:'agent_loop',public_note:'Ich suche nach: zweite Suchanfrage'}});
work.flush(realtimeBody);
const visibleNotes = realtimeBody.querySelector('.work-entries').children
  .filter(node => node.className.includes('work-narration'));
assert.equal(visibleNotes.length,1,'repeated search steps do not flood the chat');
assert(visibleNotes[0].textContent.includes('Ich prüfe dazu aktuelle Quellen'),'prose sounds like Mara');
assert(!liveResearch.textContent.includes('Web wird durchsucht'));
const noResults = work.create({live:true}).querySelector('.work-research');
work.researchStart(noResults);
assert.equal(noResults.hidden,false);
assert.equal(noResults._active.hidden,true,'no fictitious source before actual WEB results');

const emptyWebHistory = work.create({events:[
  {id:997,kind:'tool',state:'running',title:'Websuche gestartet',meta:{}},
  {id:998,kind:'tool',state:'info',title:'Websuche beendet',meta:{knowledge_hits:0}}
]});
assert.equal(emptyWebHistory.querySelector('.work-research-label').textContent,
  'Keine Suchtreffer','finished empty searches must not look like ongoing work');

// 0.6.22: the transcript before the answer is one step with an end. An open step per part was told as
// "Ich führe gerade „Core schreibt die Aufnahme mit (Teil 1 von 1)“ aus. Der Abschluss steht noch aus." (operator, 06.11.2026).
const voice = work.create({events:[
  {id:1001,kind:'run',state:'running',title:'Auftrag gestartet',meta:{}},
  {id:1002,kind:'tool',state:'running',title:'Aufnahme wird mitgeschrieben',meta:{parts:1}},
  {id:1003,kind:'tool',state:'success',title:'Aufnahme mitgeschrieben',meta:{parts:1}},
  {id:1004,kind:'model',state:'running',title:'Aufnahme wird angehoert',meta:{}},
],expanded:true});
assert(voice.textContent.includes('Ich erstelle zuerst eine Mitschrift deiner Stimmsequenz, damit ich auf deine aktuelle Nachricht eingehen kann.'),
  'the transcript step is told plainly');
assert(!voice.textContent.includes('Der Abschluss steht noch aus'), 'no open step left in a voice turn');
const oldVoice = work.create({events:[
  {id:1101,kind:'tool',state:'running',title:'Core schreibt die Aufnahme mit (Teil 1 von 1)',meta:{}},
],expanded:true});
assert(oldVoice.textContent.includes('Ich erstelle zuerst eine Mitschrift deiner Stimmsequenz') && !oldVoice.textContent.includes('Der Abschluss steht noch aus'),
  'older runs from 0.6.20 and 0.6.21 read the same');
assert(work.substantive([{id:1,kind:'tool',state:'running',title:'Aufnahme wird mitgeschrieben',meta:{}}]),
  'a voice turn keeps its work path under the answer');
console.log('CoreAI work events: transcript step of a voice message told with its end OK');

// 0.8.47: "Ich prüfe es jetzt mit mariadb --version." without the marker that runs it, and what became of it.
assert.equal(work.displayTitle('Angekuendigter Befehl ohne Marker'), 'Ich habe einen Befehl nur angekündigt');
assert.equal(work.displayTitle('Befehl nach Rueckfrage angefordert'), 'Ich führe den Befehl jetzt aus');
assert.equal(work.displayTitle('Angekuendigter Befehl blieb ohne Marker'), 'Befehl nicht ausgeführt');
assert.equal(work.displayTitle('Erste Antwort nicht als Arbeitsschritt uebernommen'), 'Ich plane den Arbeitsschritt neu');
const announced = work.create({events:[
  {id:1201,kind:'run',state:'info',title:'Erste Antwort nicht als Arbeitsschritt uebernommen',meta:{reason:'first_reply_not_reused',source:'python'}},
  {id:1202,kind:'model',state:'info',title:'Angekuendigter Befehl ohne Marker',meta:{reason:'announced_without_marker',content_chars:44}},
  {id:1203,kind:'model',state:'success',title:'Befehl nach Rueckfrage angefordert',meta:{reason:'announced_marker_repaired'}},
  {id:1204,kind:'model',state:'info',title:'Angekuendigter Befehl blieb ohne Marker',meta:{reason:'announced_marker_missing'}},
],expanded:true});
for (const sentence of [
  'Meine erste Antwort war kein Schritt, den ich direkt ausführen kann. Ich bereite sie mit dem vollen Kontext neu vor.',
  'Ich habe einen Befehl angekündigt, ohne ihn auszuführen. Ich setze jetzt den passenden Werkzeugaufruf, statt den Befehl aus meinem Text zu erraten.',
  'Ich habe den Werkzeugaufruf nachgereicht. Der Befehl läuft jetzt in der Arbeitsumgebung.',
  'Auch im zweiten Anlauf kam kein gültiger Werkzeugaufruf. Ich habe nichts ausgeführt und sage das in meiner Antwort.',
]) assert(announced.textContent.includes(sentence), 'announced command step told plainly: ' + sentence);
assert(!/wurde dokumentiert|Modell/.test(announced.textContent), 'no generic note and no "Modell" for the new steps');
// #374 (0.8.49): open checks before the end of a run.
assert.equal(work.displayTitle('Offene Pruefung vor dem Abschluss'), 'Offene Prüfung vor dem Abschluss');
assert.equal(work.displayTitle('Offene Pruefung wird erneut ausgefuehrt'), 'Ich wiederhole die offene Prüfung');
const openChecks = work.create({events:[
  {id:1301,kind:'model',state:'info',title:'Offene Pruefung vor dem Abschluss',meta:{reason:'task_open_checks',step:3,count:1}},
  {id:1302,kind:'model',state:'success',title:'Offene Pruefung wird erneut ausgefuehrt',meta:{reason:'task_open_checks_rerun',step:3}},
],expanded:true});
for (const sentence of [
  'Eine Prüfung ist nach einer Änderung fehlgeschlagen und seitdem nicht bestanden. Bevor ich abschließe, führe ich sie erneut aus oder nenne, was mich blockiert.',
  'Ich führe die offene Prüfung jetzt erneut aus. Erst wenn sie bestanden ist, gilt der Auftrag als abgeschlossen.',
]) assert(openChecks.textContent.includes(sentence), 'open check step told plainly: ' + sentence);
assert(!/wurde dokumentiert|Modell|Pruefung/.test(openChecks.textContent), 'no generic note, no "Modell" and no ASCII title');
// #374 (0.9.43): goals without proof before the end of a run.
assert.equal(work.displayTitle('Offene Auftragsziele vor dem Abschluss'), 'Offene Ziele vor dem Abschluss');
assert.equal(work.displayTitle('Fehlender Nachweis wird geholt'), 'Ich hole den fehlenden Nachweis');
const openGoals = work.create({events:[
  {id:1311,kind:'model',state:'info',title:'Offene Auftragsziele vor dem Abschluss',meta:{reason:'task_open_goals',step:4,count:2}},
  {id:1312,kind:'model',state:'success',title:'Fehlender Nachweis wird geholt',meta:{reason:'task_open_goals_step',step:4}},
],expanded:true});
for (const sentence of [
  'Für einige der Ziele, die ich für diesen Auftrag festgelegt habe, fehlt noch der Nachweis. Bevor ich abschließe, hole ich ihn oder nenne, was mich blockiert.',
  'Ich hole jetzt den fehlenden Nachweis. Erst wenn alle Ziele nachgewiesen sind, gilt der Auftrag als abgeschlossen.',
  'Offene Ziele vor dem Abschluss', 'Ich hole den fehlenden Nachweis',
]) assert(openGoals.textContent.includes(sentence), 'open goals step told plainly: ' + sentence);
assert(!/wurde dokumentiert|Model|Auftragsziele vor|wird geholt/.test(openGoals.textContent), 'no generic note, no Core called a model and no server title');
// #374 (0.9.44): a run that changed files without goals, before its end.
assert.equal(work.displayTitle('Auftragsziele fehlen vor dem Abschluss'), 'Ziele fehlen vor dem Abschluss');
assert.equal(work.displayTitle('Auftragsziele werden nachgereicht'), 'Ich lege die Ziele fest');
const missingGoals = work.create({events:[
  {id:1321,kind:'model',state:'info',title:'Auftragsziele fehlen vor dem Abschluss',meta:{reason:'task_goals_missing',step:3,count:2}},
  {id:1322,kind:'model',state:'success',title:'Auftragsziele werden nachgereicht',meta:{reason:'task_goals_missing_step',step:3}},
],expanded:true});
for (const sentence of [
  'Ich habe Projektdateien geändert, aber noch nicht festgelegt, welche Ergebnisse ich prüfen muss. Bevor ich abschließe, lege ich die Ziele fest oder nenne, was mich blockiert.',
  'Ich lege jetzt die Ziele des Auftrags fest. Erst wenn sie nachgewiesen sind, gilt der Auftrag als abgeschlossen.',
  'Ziele fehlen vor dem Abschluss', 'Ich lege die Ziele fest',
]) assert(missingGoals.textContent.includes(sentence), 'missing goals step told plainly: ' + sentence);
assert(!/wurde dokumentiert|Model|Auftragsziele fehlen|nachgereicht/.test(missingGoals.textContent), 'no generic note, no Core called a model and no server title');
// #374 (0.9.47): my reply to the request without goals (its form only) and the plan drafted from my proven steps.
assert.equal(work.displayTitle('Antwort ohne Auftragsziele'), 'Antwort ohne Ziele');
assert.equal(work.displayTitle('Zielvorlage aus bestaetigten Schritten'), 'Ich bereite die Ziele vor');
const draftGoals = work.create({events:[
  {id:1331,kind:'model',state:'info',title:'Antwort ohne Auftragsziele',meta:{reason:'task_goals_unanswered',step:3,attempt:1,error_type:'done',content_chars:120}},
  {id:1332,kind:'model',state:'info',title:'Zielvorlage aus bestaetigten Schritten',meta:{reason:'task_goals_draft',step:3,goal_count:4}},
  {id:1333,kind:'model',state:'info',title:'Antwort ohne Auftragsziele',meta:{reason:'task_goals_unanswered',step:3,attempt:2,error_type:'prose_only',content_chars:80}},
],expanded:true});
for (const sentence of [
  'Ich habe die Ziele dabei nicht festgelegt. Form meiner Antwort: eine Abschlussmeldung.',
  'Ich habe aus meinen bestätigten Schritten eine Vorlage mit 4 Zielen vorbereitet. Damit lege ich die Ziele jetzt fest und ordne ihnen die Teile deines Auftrags zu.',
  'Ich habe die Ziele auch mit der Vorlage nicht festgelegt. Form meiner Antwort: nur Text ohne Werkzeugmarker und ohne Steuerblock.',
  'Antwort ohne Ziele', 'Ich bereite die Ziele vor',
]) assert(draftGoals.textContent.includes(sentence), 'reply without goals and the draft told plainly: ' + sentence);
assert(!/wurde dokumentiert|Model|Auftragsziele|bestaetigten|Antwort: (?:done|prose_only)/.test(draftGoals.textContent),
  'no generic note, no Core called a model, no server title and no raw form code in the sentence (the codes stay in the details)');
assert(draftGoals.textContent.includes('Fehlertypdone') && draftGoals.textContent.includes('Ziele4'), 'the details keep the form and the number of goals');
const oneDraft = work.create({events:[
  {id:1341,kind:'model',state:'info',title:'Zielvorlage aus bestaetigten Schritten',meta:{reason:'task_goals_draft',step:2,goal_count:1}},
  {id:1342,kind:'model',state:'info',title:'Antwort ohne Auftragsziele',meta:{reason:'task_goals_unanswered',step:2,attempt:1,error_type:'unknown_form'}},
],expanded:true});
assert(oneDraft.textContent.includes('eine Vorlage mit 1 Ziel vorbereitet.') && oneDraft.textContent.includes('Ich habe die Ziele dabei nicht festgelegt.')
  && !oneDraft.textContent.includes('Form meiner Antwort: unknown_form'), 'one goal in the singular; an unknown form is not shown as a code');
// #374 (0.9.48): a checked build file saved in the project at once, or why it is not; a saved file is done in the list.
const savedBuild = work.create({events:[
  {id:1351,kind:'tool',state:'info',title:'Projektdateien geplant',meta:{file_count:3,file_list:['index.html','style.css','main.js']}},
  {id:1352,kind:'artifact',state:'success',title:'Datei im Projekt gespeichert',meta:{file_name:'index.html',reason:'build_file_saved'}},
  {id:1353,kind:'artifact',state:'success',title:'Datei im Projekt gespeichert',meta:{file_name:'style.css',reason:'build_file_unchanged'}},
  {id:1354,kind:'artifact',state:'error',title:'Datei nicht im Projekt gespeichert',meta:{file_name:'main.js',reason:'no_checkpoint'}},
],expanded:true});
for (const sentence of [
  'Ich habe „index.html“ sofort in deinem Projekt gespeichert. Die Datei bleibt erhalten, auch wenn der Auftrag später abbricht.',
  'In deinem Projekt steht „style.css“ bereits mit genau diesem Inhalt.',
  'Ich habe „main.js“ nicht in deinem Projekt gespeichert. Ich konnte diesen Schritt nicht sicher vormerken, deshalb überschreibe ich nichts.',
  'Datei im Projekt gespeichert', 'Datei nicht im Projekt gespeichert', 'Projektdateien · 2 von 3 fertig',
]) assert(savedBuild.textContent.includes(sentence), 'a saved build file told plainly: ' + sentence);
assert(savedBuild.querySelector('.work-task-done').textContent.includes('index.html')
  && savedBuild.querySelector('.work-task-error').textContent.includes('main.js'), 'a saved file is done, a file not saved is marked');
assert(!/ist fehlgeschlagen \(Grund: |wurde dokumentiert|Model/.test(savedBuild.textContent), 'no generic failed-step sentence with the code');
for (const [reason, sentence] of [['storage_full', 'Der Speicher des Projekts ist voll.'], ['project_full', 'Der Speicher des Projekts ist voll.'],
    ['write_failed', 'Den Grund findest du in den Details.'], ['not_text', 'Den Grund findest du in den Details.']]) {
  const notSaved = work.create({events:[{id:1361,kind:'artifact',state:'error',title:'Datei nicht im Projekt gespeichert',
    meta:{file_name:'index.html',reason}}],expanded:true});
  assert(notSaved.textContent.includes('Ich habe „index.html“ nicht in deinem Projekt gespeichert. ' + sentence), 'the reason told plainly (' + reason + ')');
}
// #374 (0.9.46): the end of a project run without a confirmed finish, by its reason and without the server's code.
assert.equal(work.displayTitle('Projektauftrag ohne bestaetigten Abschluss unterbrochen'), 'Projektauftrag ohne bestätigten Abschluss unterbrochen');
for (const [reason, sentence] of [
  ['task_completion_unverified', 'Ich wollte den Auftrag abschließen, aber sein Abschluss ist nicht nachgewiesen: Es fehlen festgelegte Ziele oder ihre Nachweise. Deshalb unterbreche ich ihn, statt ihn als erledigt zu melden.'],
  ['task_prose_unverified', 'Ich habe geantwortet, ohne den Abschluss mit geprüften Schritten zu belegen. Deshalb unterbreche ich den Auftrag, statt ihn als erledigt zu melden.'],
  ['task_blocked', 'Mich blockiert etwas, das ich nicht selbst lösen kann. Deshalb unterbreche ich den Auftrag und nenne dir den Grund.'],
  ['task_decision_invalid', 'Meine Antwort war kein verwertbarer nächster Arbeitsschritt. Deshalb unterbreche ich den Auftrag, statt ihn als erledigt zu melden.'],
  ['something_new', 'Ich wollte den Auftrag abschließen, aber sein Abschluss ist nicht nachgewiesen: Es fehlen festgelegte Ziele oder ihre Nachweise. Deshalb unterbreche ich ihn, statt ihn als erledigt zu melden.'],
]) {
  const stopped = work.create({events:[
    {id:1331,kind:'run',state:'error',title:'Projektauftrag ohne bestaetigten Abschluss unterbrochen',
      meta:{reason, step:11, error_type: reason === 'task_decision_invalid' ? 'prose_only' : undefined}},
  ],expanded:true});
  assert(stopped.textContent.includes(sentence), 'the unconfirmed end told plainly (' + reason + ')');
  assert(stopped.textContent.includes('Projektauftrag ohne bestätigten Abschluss unterbrochen'), 'the step title with its umlaut');
  assert(!/ist fehlgeschlagen \(Grund: |bestaetigten|wurde dokumentiert|Model/.test(stopped.textContent),
    'no generic failed-step sentence with the code, no ASCII spelling (' + reason + ')');
}
console.log('CoreAI work events: an announced command and its correction told in Mara\'s words OK');

// 0.9.51: the stored ASCII titles keep their spelling (the store refuses other letters); only the view shows the
// umlauts, in the step line and in the sentence about the step.
const stored = work.normalize({id:3101,kind:'tool',state:'error',title:'Schritt 4 von 6: Projektdatei aendern',meta:{step:4,reason:'tool_result_error'}});
assert.equal(stored.title, 'Schritt 4 von 6: Projektdatei aendern', 'the stored title stays as it was saved');
assert.equal(work.displayTitle(stored.title), 'Schritt 4 von 6: Projektdatei ändern', 'the shown title has its umlaut');
assert.equal(work.displayTitle('Arbeitsentscheidung ohne gueltigen Steuerstatus'), 'Arbeitsentscheidung ohne gültigen Steuerstatus',
  'whole words only: Steuerstatus stays');
assert.equal(work.displayTitle('Werkzeug fuer diesen Auftrag beendet: drei ergebnislose Wiederholungen'),
  'Werkzeug für diesen Auftrag beendet: drei ergebnislose Wiederholungen');
assert.equal(work.displayTitle('Vollstaendige Quelle sicher uebernommen'), 'Vollständige Quelle sicher übernommen');
assert.equal(work.displayTitle('Skill geladen: web-research'), 'Arbeitsanleitung geladen (web-research)', 'a skill name stays as it is');
const umlautRun = work.create({events:[
  {id:3102,kind:'tool',state:'error',title:'Projektdatei nicht geaendert',meta:{source:'project_files'}},
  {id:3103,kind:'tool',state:'success',title:'Projektquellen vollstaendig',meta:{source:'project_files'}}
]});
assert(umlautRun.textContent.includes('Projektdatei nicht geändert') && umlautRun.textContent.includes('Projektquellen vollständig'),
  'the shown steps have their umlauts: ' + umlautRun.textContent);
assert(!/geaendert|vollstaendig/.test(umlautRun.textContent), 'no ASCII spelling in the shown steps: ' + umlautRun.textContent);
console.log('CoreAI work events: stored step titles shown with their umlauts, stored spelling unchanged OK');
