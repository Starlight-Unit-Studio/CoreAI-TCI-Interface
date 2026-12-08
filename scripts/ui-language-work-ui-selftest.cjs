// CoreAI 0.8.83: the work steps in English in a real browser (Playwright).
//   node scripts/ui-language-work-ui-selftest.cjs
// A page with the real scripts (js/coreui-ui-lang-en.js, js/coreui-ui-language.js,
// js/coreui-work-events.js) and the real stylesheet shows the work steps of a saved answer and of an
// answer in progress. Checks: step titles, notes, counters, the live line, labels and the web list in
// English; Mara's own note, web page titles, file names and the values in a step's details stay as
// written, even where they are words the interface knows; a note typed in while Mara works shows
// English from its first letter, Mara's own note is typed as she wrote it; switching back to German
// restores every German text, the typed notes included; no page errors.
const {chromium} = require('playwright');
const fs = require('node:fs');
const path = require('node:path');
const assert = require('node:assert/strict');
const root = path.resolve(__dirname, '..');
const types = {'.css': 'text/css', '.js': 'text/javascript', '.html': 'text/html'};
// Words only German has, or umlauts, mark a text as German.
const GERMAN = /[äöüÄÖÜß„]|\b(?:und|oder|der|die|das|den|dem|nicht|mit|für|ist|ein|eine|ich|Ich|wird|wurde|noch|von|im|Datei|Schritt|Schritte|Werkzeug|Fehler|Sek|Webseite|Webseiten|Suchtreffer|Uhrzeit|Grund|Quelle|Fortschritt)\b/;

const PAGE = `<!doctype html><html lang="de"><head><meta charset="utf-8">
<link rel="stylesheet" href="/css/console.css"></head>
<body><div id="messages"></div>
<script src="/js/coreui-ui-lang-en.js"></script>
<script src="/js/coreui-ui-language.js"></script>
<script src="/js/coreui-work-events.js"></script></body></html>`;

// German texts chosen so that they are texts the interface knows: where Mara, a web page or a Core
// wrote them, they must stay.
const OWN_NOTE = 'Ich bearbeite deine Anfrage.';
const PAGE_TITLE = 'Einstellungen';
const CORE_NAME = 'Quelle';
const FILE = 'src/Übersicht.js';
const SEARCH = 'Quartalsbericht Köln';
const SAVED = [
  {id: 1, kind: 'run', state: 'running', title: 'Auftrag gestartet', meta: {}, time: '2026-12-08T08:00:00Z'},
  {id: 2, kind: 'commentary', state: 'info', title: 'Mara meldet ihren naechsten Schritt',
    meta: {public_note: OWN_NOTE, source: 'model_public_text'}, time: '2026-12-08T08:00:01Z'},
  {id: 3, kind: 'commentary', state: 'info', title: 'Mara meldet ihren naechsten Schritt',
    meta: {public_note: 'Ich schaue im Archiv nach: ' + SEARCH, source: 'agent_loop'}, time: '2026-12-08T08:00:02Z'},
  {id: 4, kind: 'tool', state: 'running', title: 'Websuche gestartet', meta: {}, time: '2026-12-08T08:00:03Z'},
  {id: 5, kind: 'tool', state: 'info', title: 'Webquelle gefunden',
    meta: {page_url: 'https://example.org/wetter', page_title: PAGE_TITLE}, time: '2026-12-08T08:00:04Z'},
  {id: 6, kind: 'tool', state: 'success', title: 'Websuche beendet', meta: {knowledge_hits: 3}, time: '2026-12-08T08:00:05Z'},
  {id: 7, kind: 'tool', state: 'success', title: 'Schritt 2 von 6: Projektdatei lesen',
    meta: {file_name: FILE, reason: 'verified_tool_result', model: CORE_NAME, step: 2}, time: '2026-12-08T08:00:06Z'},
  {id: 8, kind: 'tool', state: 'error', title: 'Schritt 3 von 6: Projektdatei aendern',
    meta: {reason: 'tool_result_error', step: 3}, time: '2026-12-08T08:00:07Z'},
  {id: 9, kind: 'tool', state: 'success', title: 'Projektdateien geplant',
    meta: {file_list: ['index.html', 'style.css']}, time: '2026-12-08T08:00:08Z'},
  {id: 10, kind: 'model', state: 'error', title: 'Keine auswertbare Core-Antwort',
    meta: {reason: 'empty_response', http_code: 200, eval_count: 235, done_reason: 'stop', model: CORE_NAME}, time: '2026-12-08T08:00:09Z'}
];

(async () => {
  const browser = await chromium.launch();
  try {
    const context = await browser.newContext({viewport: {width: 1100, height: 900}, locale: 'de-DE'});
    await context.addInitScript(() => {
      window.__prefs = {uiLanguage: 'en'};
      window.CoreUIPreferences = {load: () => window.__prefs};
    });
    await context.route('https://coreui.test/**', route => {
      const file = new URL(route.request().url()).pathname;
      if (file === '/work.html') return route.fulfill({contentType: 'text/html', body: PAGE});
      const full = path.join(root, file);
      if (!full.startsWith(root + path.sep) || !fs.existsSync(full)) return route.fulfill({status: 404, body: ''});
      return route.fulfill({contentType: types[path.extname(full)] || 'application/octet-stream', body: fs.readFileSync(full)});
    });
    const page = await context.newPage();
    const errors = [];
    page.on('pageerror', error => errors.push(String(error && (process.env.COREUI_DEBUG ? error.stack : error.message) || error)));
    await page.goto('https://coreui.test/work.html');
    assert.equal(await page.evaluate(() => document.documentElement.lang), 'en', 'the page is English');

    // A saved answer: its work steps as the chat shows them.
    await page.evaluate(events => {
      const row = document.createElement('div');
      row.className = 'msg-row ember';
      const content = document.createElement('div');
      content.className = 'msg-content';
      const timeline = window.CoreUIWorkEvents.create({events});
      timeline.id = 'saved';
      content.appendChild(timeline);
      row.appendChild(content);
      document.getElementById('messages').appendChild(row);
      // Folded steps and details opened, so everything is on the page.
      timeline.querySelectorAll('.work-run-toggle').forEach(button => button.click());
      timeline.querySelectorAll('details').forEach(details => { details.open = true; });
    }, SAVED);
    await page.waitForTimeout(100);

    // Every text and label CoreAI wrote, outside the places that keep what others wrote.
    const read = selector => page.evaluate(selector => {
      const timeline = document.querySelector(selector);
      const keep = '[data-no-translate], .work-site-title, .work-site-host, .work-research-url, .work-task-name, dd';
      const texts = [];
      const walker = document.createTreeWalker(timeline, NodeFilter.SHOW_TEXT);
      let node;
      while ((node = walker.nextNode())) {
        const text = node.nodeValue.trim();
        if (text && !node.parentElement.closest(keep)) texts.push(text);
      }
      [timeline, ...timeline.querySelectorAll('[aria-label], [title]')].forEach(element => {
        if (element.closest(keep)) return;
        ['aria-label', 'title'].forEach(name => { if (element.getAttribute(name)) texts.push(element.getAttribute(name)); });
      });
      return {texts, own: [...timeline.querySelectorAll('[data-no-translate]')].map(node => node.textContent),
        sites: [...timeline.querySelectorAll('.work-site-title')].map(node => node.textContent),
        values: [...timeline.querySelectorAll('dd')].map(node => node.textContent),
        tasks: [...timeline.querySelectorAll('.work-task-name')].map(node => node.textContent)};
    }, selector);
    const saved = await read('#saved');
    // What Mara looks for and the file name stay as written inside an English text.
    const german = saved.texts.filter(text => GERMAN.test(text.replace(FILE, '').replace(SEARCH, '')));
    assert.deepEqual(german, [], 'no German left in the work steps: ' + JSON.stringify(german));
    const all = saved.texts.join('\n');
    for (const text of ['Task started', 'I am looking in the archive for: Quartalsbericht Köln', 'Web search finished',
      'Step 2 of 6: Read project file · ' + FILE, 'Step 3 of 6: Change project file', 'No Core answer that can be evaluated',
      'Project files planned', 'I am creating 2 files and checking each one: index.html, style.css.', 'Project files · 0 of 3 done',
      'Reason', 'Output tokens', 'Core finish reason', 'Time', 'Technical details', 'Progress of your CoreAI', 'Search hit']) {
      assert.ok(saved.texts.includes(text) || all.includes(text), 'English shown: ' + text + '\n' + all);
    }
    assert.ok(/^\d+ steps · \d+ tools · 2 errors · 9 sec$/.test(saved.texts.find(text => / steps · /.test(text)) || ''), 'counters in English');
    assert.deepEqual(saved.own, [OWN_NOTE], 'Mara\'s own note stays as she wrote it');
    assert.deepEqual(saved.sites, [PAGE_TITLE], 'a web page title stays as it is');
    assert.ok(saved.values.includes(CORE_NAME) && saved.values.includes('verified_tool_result') && saved.values.includes('stop'),
      'values in the details stay as they are: ' + JSON.stringify(saved.values));
    assert.deepEqual(saved.tasks, [FILE, 'index.html', 'style.css'], 'file names stay');

    // An answer in progress: notes are typed in.
    const typed = await page.evaluate(async ([ownNote]) => {
      const timeline = window.CoreUIWorkEvents.create({live: true, expanded: true});
      timeline.id = 'live';
      document.getElementById('messages').appendChild(timeline);
      const body = timeline.querySelector('.work-body');
      const seen = [];
      const watch = new MutationObserver(() => {
        timeline.querySelectorAll('.work-note-text').forEach(node => { if (node.textContent) seen.push(node.textContent); });
      });
      watch.observe(timeline, {childList: true, subtree: true, characterData: true});
      window.CoreUIWorkEvents.add(body, {id: 21, kind: 'tool', state: 'success', title: 'Kontextfenster ermittelt',
        meta: {context_tokens: 8192}, time: new Date().toISOString()});
      window.CoreUIWorkEvents.add(body, {id: 22, kind: 'commentary', state: 'info', title: 'Mara meldet ihren naechsten Schritt',
        meta: {public_note: ownNote, source: 'model_public_text'}, time: new Date().toISOString()});
      const typing = [];
      for (let i = 0; i < 200 && !body.querySelector('[data-no-translate].work-note-text:not(.work-note-typing)'); i++) {
        const now = body.querySelector('.work-note-typing');
        if (now) typing.push(now.textContent);
        await new Promise(resolve => setTimeout(resolve, 15));
      }
      await new Promise(resolve => setTimeout(resolve, 1200));
      watch.disconnect();
      return {seen, typing, notes: [...body.querySelectorAll('.work-note-text')].map(node => node.textContent),
        status: (timeline.querySelector('.work-status-text') || {}).textContent || ''};
    }, [OWN_NOTE]);
    const window8192 = 'I have a context window of 8192 tokens available. I split the task and plan per file so that room is left for the actual source code.';
    assert.ok(typed.typing.length > 2, 'the notes were typed in');
    const typedGerman = typed.seen.filter(text => text !== OWN_NOTE && !OWN_NOTE.startsWith(text) && GERMAN.test(text));
    assert.deepEqual(typedGerman, [], 'a typed note shows English from its first letter: ' + JSON.stringify(typedGerman.slice(0, 3)));
    assert.ok(typed.seen.some(text => text.length > 3 && window8192.startsWith(text) && text !== window8192), 'the English note appeared letter by letter');
    assert.deepEqual(typed.notes, [window8192, OWN_NOTE], 'typed notes end in English, Mara\'s own as she wrote it');
    assert.ok(/ · \d+ sec$/.test(typed.status) && !GERMAN.test(typed.status), 'live line in English: ' + typed.status);

    // Back to German: every text as CoreAI wrote it.
    await page.evaluate(() => { window.__prefs.uiLanguage = 'de'; window.dispatchEvent(new Event('coreui:preferences')); });
    await page.waitForTimeout(1200);
    const de = await page.evaluate(() => ({
      lang: document.documentElement.lang,
      saved: document.querySelector('#saved').textContent,
      label: document.querySelector('#saved').getAttribute('aria-label'),
      notes: [...document.querySelectorAll('#live .work-note-text')].map(node => node.textContent),
      status: (document.querySelector('#live .work-status-text') || {}).textContent || ''
    }));
    assert.equal(de.lang, 'de');
    for (const text of ['Auftrag gestartet', 'Ich schaue im Archiv nach: Quartalsbericht Köln', 'Schritt 2 von 6: Projektdatei lesen · ' + FILE,
      'Keine auswertbare Core-Antwort', 'Projektdateien · 0 von 3 fertig', 'Ausgabe-Tokens', OWN_NOTE, PAGE_TITLE]) {
      assert.ok(de.saved.includes(text), 'German again: ' + text);
    }
    assert.equal(de.label, 'Fortschritt deiner CoreAI');
    assert.deepEqual(de.notes, ['Mir steht ein Kontextfenster (8192 Tokens) zur Verfügung. Ich teile Auftrag und Plan pro Datei so zu, dass Platz für den eigentlichen Quelltext bleibt.', OWN_NOTE],
      'typed notes German again');
    assert.ok(/ · \d+ Sek\.$/.test(de.status), 'live line German again: ' + de.status);
    assert.deepEqual(errors, [], 'no page errors: ' + errors.join(' | '));
    console.log('CoreAI work steps in English (browser): titles, notes, counters, live line and labels translated; Mara\'s own notes, page titles, file names and detail values kept; typed notes English from the first letter; German again OK');
  } finally {
    await browser.close();
  }
})().catch(error => { console.error(error && error.stack || error); process.exit(1); });
