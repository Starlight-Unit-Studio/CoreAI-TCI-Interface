'use strict';
// CoreAI 0.6.71: isolated DE/EN locale and browser-auto regression.
// 0.8.82: the engine (js/coreui-ui-language.js) and the English texts (js/coreui-ui-lang-en.js) are
// separate files. Without a browser: lookups (exact, capitals, signs around a text, patterns, the
// German source untouched), the automatic choice (German browsers German, every other browser
// English), every German text and label of app.html has its English text, the language file is
// sound (no key twice, no German letters in an English text, only patterns), the eight pages load
// the language file before the engine, the browser's own boxes show the translation, and the
// preferences use the engine's choice. The page itself (chat content untouched, texts drawn later,
// switching back) is checked in a browser by scripts/ui-language-en-ui-selftest.cjs.
//   node scripts/ui-language-selftest.cjs
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const root = path.resolve(__dirname, '..');
const read = file => fs.readFileSync(path.join(root, file), 'utf8');
const engineSrc = read('js/coreui-ui-language.js');
const localeSrc = read('js/coreui-ui-lang-en.js');
new vm.Script(engineSrc);
new vm.Script(localeSrc);

// A window without a page: the language file first (as on the pages), then the engine.
function load(prefs, browser, order) {
  const boxes = [];
  const win = {navigator: {language: browser || 'de-DE'}, CoreUIPreferences: {load: () => prefs},
    alert: m => { boxes.push(['alert', m]); }, confirm: m => { boxes.push(['confirm', m]); return true; },
    prompt: (m, d) => { boxes.push(['prompt', m, d]); return d; }};
  const context = vm.createContext({window: win, WeakMap, Object, String, RegExp, Array, Math, Number, JSON});
  for (const src of (order === 'engine-first' ? [engineSrc, localeSrc] : [localeSrc, engineSrc])) vm.runInContext(src, context);
  return {ui: win.CoreUIUiLanguage, win, boxes};
}

const prefs = {uiLanguage: 'en'};
const {ui, win, boxes} = load(prefs);
const en = text => ui.translate(text, 'en');

// Lookups.
assert.equal(en('Allgemein'), 'General');
assert.equal(en('EINSTELLUNGEN'), 'SETTINGS', 'capitals of a known text');
assert.equal(en('ABBRECHEN'), 'CANCEL', 'capitals of "Abbrechen"');
assert.equal(en('  Neuer Chat\n  '), '  New chat\n  ', 'spaces around a text stay');
assert.equal(en('⚠ Nachricht zu kurz.'), '⚠ Message too short.', 'a sign before a text stays');
assert.equal(en('**fett**'), '**bold**', 'signs on both sides stay');
assert.equal(en('Fallen ältere Nachrichten aus dem Kontextfenster, fasst sie den Verlauf selbst zusammen. Die wörtliche\n          Mitschrift bleibt als .md-Archiv, bis du den Chat löschst; deine CoreAI schlägt darin nach, wenn ihr ein Detail fehlt.'),
  'When older messages fall out of the context window, your CoreAI summarizes the history itself. The verbatim transcript stays as an .md archive until you delete the chat; your CoreAI looks things up there when it misses a detail.',
  'line breaks inside a text of the page count as spaces');
assert.equal(en('My private message to Mara'), 'My private message to Mara', 'an unknown text stays as it is');
assert.equal(en('Mara'), 'Mara');
assert.equal(ui.translate('Allgemein', 'de'), 'Allgemein', 'German is the source and needs no file');
assert.equal(ui.translate('Allgemein', 'xx'), 'Allgemein', 'a language without a file shows the source');
// Patterns keep what they capture.
assert.equal(en('Nachricht an Mara…'), 'Message Mara…');
assert.equal(en('Nora ist eine KI und kann Fehler machen. Bricht ein Lauf ab, tippe unter der Antwort auf ↻.'),
  'Nora is an AI and can make mistakes. If a run breaks off, tap ↻ under the answer.', 'another TCI name stays');
assert.equal(en('Abgezweigt von „Neuer Chat“ (archiviert)'), 'Branched from “Neuer Chat” (archived)', 'a chat title inside a text stays German');
assert.equal(en('Sitzung "Wetter in Köln" archivieren? Der Verlauf bleibt erhalten.'), 'Archive the chat "Wetter in Köln"? The history is kept.');
assert.equal(en('⚠ Pro Nachricht sind maximal 10 Dateien möglich.'), '⚠ At most 10 files are possible per message.');
assert.equal(en('Gesperrte Chats (3)'), 'Locked chats (3)', 'a count in brackets');
assert.equal(en('Geöffnet · heute 14:05'), 'Open · today 14:05', 'parts joined by a dot');
assert.equal(en('plan.pdf · 2 KB'), 'plan.pdf · 2 KB', 'parts without a translation stay together');
assert.equal(en('Dienstag, 1. Dezember 2026'), 'Tuesday, December 1, 2026');
assert.equal(en('Dezember 2026'), 'December 2026');
assert.equal(en('Dein Tageslimit an Nachrichten ist erreicht. Wieder möglich ab Mo., 14:05.'),
  'Your daily message limit is reached. Possible again from Mon, 14:05.');
assert.equal(en('Core Qwen · extern, wird geladen. Core auswählen'), 'Core Qwen · external, loading. Choose Core');
assert.equal(en('Die Seite fragt nach einem Bestätigungscode.'), 'The page is asking for a confirmation code.', 'a known text inside a pattern is translated too');
assert.equal(en('login.example.org fragt nach einem Bestätigungscode.'), 'login.example.org is asking for a confirmation code.', 'an address stays');
assert.equal(en('Sitzung endgültig gelöscht. 4 Nachrichten und 1 Browser-Jobs wurden aus der Datenbank entfernt. Hinweis: 2 Datei(en) konnten nicht entfernt werden; bitte den Server-Preflight prüfen.'),
  'Chat deleted permanently. 4 messages and 1 browser jobs were removed from the database. Note: 2 file(s) could not be removed; please check the server preflight.');
assert.equal(en('Zur Bestätigung LÖSCHEN eingeben:'), 'Type DELETE to confirm:');
assert.equal(ui.t('LÖSCHEN'), 'DELETE', 't() uses the saved choice; the delete prompts accept this word too');

// The browser's own boxes: the message is translated, what is typed or offered stays.
win.confirm('Chat löschen?');
win.prompt('Name der Sitzung', 'Abbrechen');
win.alert('Link kopiert.');
assert.deepEqual(boxes, [['confirm', 'Delete chat?'], ['prompt', 'Chat name', 'Abbrechen'], ['alert', 'Link copied.']]);
prefs.uiLanguage = 'de';
win.confirm('Chat löschen?');
assert.deepEqual(boxes[3], ['confirm', 'Chat löschen?'], 'German stays German');

// The language shown.
assert.equal(ui.current(), 'de');
prefs.uiLanguage = 'en';
assert.equal(ui.current(), 'en');
assert.equal(ui.current('de'), 'de', 'a choice passed (not saved yet) counts');
prefs.uiLanguage = 'auto';
win.navigator.language = 'en-GB';
assert.equal(ui.current(), 'en', 'browser automatic detection');
win.navigator.language = 'de-DE';
assert.equal(ui.current(), 'de');
win.navigator.language = 'de-AT';
assert.equal(ui.current(), 'de', 'every German browser');
win.navigator.language = 'fr-FR';
assert.equal(ui.current(), 'en', 'a browser in a language CoreAI does not have gets English, not German');
prefs.uiLanguage = 'xx';
assert.equal(ui.current(), 'de', 'an unknown saved choice falls back to German');
assert.deepEqual(Array.from(ui.languages()), ['de', 'en']);
// Loaded the other way round, the language file registers itself.
assert.equal(load({uiLanguage: 'en'}, 'de-DE', 'engine-first').ui.translate('Allgemein', 'en'), 'General');

// Every German text and label of app.html has its English text.
const app = read('app.html');
const body = app.slice(app.indexOf('<body'));
const found = new Set();
const markup = body.replace(/<script[\s\S]*?<\/script>/g, '').replace(/<style[\s\S]*?<\/style>/g, '');
for (const m of markup.matchAll(/\b(?:placeholder|title|aria-label)="([^"]+)"/g)) found.add(m[1]);
for (const m of markup.matchAll(/>([^<>]+)</g)) found.add(m[1].replace(/&gt;/g, '>').replace(/&lt;/g, '<').replace(/&amp;/g, '&').replace(/\s+/g, ' ').trim());
// Names, brands, glyphs and things that read the same in English (0.9.60: the tab Start and the entry Admin Core;
// 0.9.64: optional beside a field of the personal TCI; 0.9.65: Pet above its pet choice).
const SAME = new Set(['CoreAI', 'CoreAI: TCI Interface', 'NARU-YONE', 'IRENU-ATHAR', 'SEKHEN-KUN', 'QUANTUM SOFTWARE', 'COREAI:', 'TCI INTERFACE',
  'SHA ANU-RESH · IRENU-ATHAR SEKHEN-KUN · CORE N-73 ·', 'COREAI: TCI INTERFACE // PRIVATE', 'CORE CHANNEL', 'LINK', 'PRIVATE', 'NODE',
  'LOCAL', 'CHANNEL // CONSOLE', 'TRANSMISSION', 'PRIVATE CORE LINK', 'Core', 'CORE', 'Status', 'Name', 'Chats', 'Filter', 'Code', 'Enter',
  'Shift+Enter', 'Ollama', 'Hugging Face', 'Ollama + Hugging Face', 'PGEN CORE', 'QUANTUM GEN ENGINE', 'pGen Engine Standard (4B)',
  'pGen Engine Magic (4B)', 'pGen Engine Standard (9B)', 'pGen Engine Magic (9B)', 'UPDATES', 'AUTO-UPDATE', '(OPTIONAL)',
  'FLUX Non-Commercial License v2.1', 'Normal', '.md', 'COREAI // WORKSPACE', 'Text', 'Android (Chrome):', 'Computer:',
  'Navigation', '© 2023-2026 Patrick Schildgen · Starlight Unit Studios', 'Start', 'Admin Core', '> Text', '[Text](https://…)', '`Code`', '```', '##', '######', '| A | B |', '| --- | --- |', '---', '\\*', '/komprimieren', '+', 'optional', 'Pet', 'Feed']);
const missing = [];
for (const text of found) {
  if (!text || !/[A-Za-zÄÖÜäöüß]{2}/.test(text) || SAME.has(text) || /^TERRA-NET MATRIX \/\/ N-73 \/\/ v\d+\.\d+\.\d+$/.test(text)) continue;
  if (en(text) === text) missing.push(text);
}
assert.deepEqual(missing, [], 'app.html texts without an English text');

// The language file is sound.
const textsBlock = localeSrc.slice(localeSrc.indexOf('var texts = {'), localeSrc.indexOf('// @texts-end'));
const keys = [...textsBlock.matchAll(/^\s*'((?:[^'\\]|\\.)*)':\s/gm)].map(m => m[1]);
assert.ok(keys.length > 600, 'the English file has the chat page texts (' + keys.length + ')');
const twice = keys.filter((k, i) => keys.indexOf(k) !== i);
assert.deepEqual(twice, [], 'no German text twice in the language file');
const locale = load({uiLanguage: 'en'}).win.CoreUIUiLocales.en;
assert.equal(Object.keys(locale.texts).length, keys.length);
for (const [de, english] of Object.entries(locale.texts)) {
  assert.equal(typeof english, 'string', de);
  assert.ok(english.trim().length > 0, 'an English text for ' + de);
  assert.doesNotMatch(english, /[äöüÄÖÜß]/, 'no German letters in the English text of ' + de);
}
for (const rule of locale.patterns) {
  assert.ok(rule[0] instanceof RegExp || Object.prototype.toString.call(rule[0]) === '[object RegExp]', 'a pattern is a RegExp');
  assert.ok(typeof rule[1] === 'string' || typeof rule[1] === 'function', 'a pattern has a text or a function');
}

// The eight pages (0.9.54: with team.html, 0.9.57: with connect.html) load the English texts and then the engine.
for (const file of ['index.html', 'login.html', 'app.html', 'settings.html', 'protocols.html', 'team.html', 'connect.html', 'admin/index.html']) {
  const page = read(file);
  assert.match(page, /coreui-ui-language\.js\?v=\d{25}/, file + ' loads locale');
  assert.match(page, /coreui-ui-lang-en\.js\?v=\d{25}"><\/script>\s*<script src="[^"]*coreui-ui-language\.js/, file + ' loads the English texts first');
}
const prefsSrc = read('js/coreui-preferences.js');
assert.match(prefsSrc, /uiLanguage: source\.uiLanguage === 'de' \|\| source\.uiLanguage === 'en'/);
assert.match(prefsSrc, /window\.CoreUIUiLanguage\.current\(prefs\.uiLanguage\)/, 'the page language follows the engine');
assert.match(read('settings.html'), /<option value="auto">Automatisch erkennen<\/option>/);
// Words typed for a check accept the word shown, and nothing decides by reading a translated text.
assert.match(read('js/console-app.js'), /proof !== shownWord/);
assert.match(read('js/coreui-projects.js'), /proof!==shownWord/);
assert.match(read('js/coreui-data-controls.js'), /return typed === 'LÖSCHEN' \|\| typed === shown;/);
// The Data controls dialog reads "Type DELETE to confirm." in English.
assert.deepEqual(['Gib zum Bestätigen ', 'LÖSCHEN', ' ein.'].map(en), ['Type ', 'DELETE', ' to confirm.']);
assert.doesNotMatch(read('js/console-app.js'), /notice\.textContent\.includes\('nicht'\)/);
for (const file of ['scripts/preflight.sh', 'scripts/preflight-native.sh']) {
  const text = read(file);
  assert.ok(text.includes('js/coreui-ui-lang-en.js'), file + ' requires the English texts');
  assert.ok(text.includes('scripts/ui-language-en-ui-selftest.cjs'), file + ' runs the browser test');
}
console.log('CoreAI UI languages: English/German toggle, browser detection, safe targeted text and eight entrypoints OK');
