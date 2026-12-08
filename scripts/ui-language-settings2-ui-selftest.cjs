// CoreAI 0.8.89: Settings in English, part 2, in a real browser (Playwright).
//   node scripts/ui-language-settings2-ui-selftest.cjs
// The real settings.html with its scripts and stylesheets; the server is a stand-in. The interface
// language is English in a de-DE browser. Visited: Sicherheit, Skills (the lists, a skill in the
// editor and its history), Archivierte Chats, Stimme, Speicher, Pets, Tastatur, Nutzung,
// Datenkontrollen and Passwörter (Mara's browser sign-ins and password managers). Checked on each: no
// German on the visible page outside the places that hold people's words; a few texts word for word,
// German figures and dates the English way; what people wrote stays as written, even when it is a word
// of the interface (the skill "Speichern", the chat "Einstellungen", the passkey "Arbeit", the person
// "Jörg"); the chat draft for a new pet is English; switching back to German brings the German page
// back; no page errors. Part 1 (General to Notifications) is scripts/ui-language-settings-ui-selftest.cjs.
'use strict';
const {chromium} = require('playwright');
const fs = require('node:fs');
const path = require('node:path');
const assert = require('node:assert/strict');
const root = path.resolve(__dirname, '..');
const ORIGIN = 'https://coreui.test';
const types = {'.html': 'text/html', '.css': 'text/css', '.js': 'text/javascript', '.png': 'image/png', '.woff2': 'font/woff2',
  '.jpg': 'image/jpeg', '.webp': 'image/webp', '.svg': 'image/svg+xml', '.json': 'application/json'};
// Words only German has, or umlauts, mark a text as German.
const GERMAN = /[äöüÄÖÜß„]|\b(?:und|oder|der|die|das|den|dem|des|nicht|mit|für|ist|sind|ein|eine|einen|ich|du|dein|deine|auf|wird|wurde|werden|noch|auch|bei|zu|vom|von|im|nach|kein|keine|Datei|Dateien|Bild|Bilder|Fehler|gespeichert|gelöscht|Einstellungen|Gerät|Geräte|Konto|Speichern|Löschen|Entfernen|Ändern|Hinzufügen|Nachricht|Nachrichten|Tage|Woche|seit|heute|aktiv|neu|automatisch|Mehr|Weniger|Inhaber|Sprache|Stimme|Sicherheit|Abbrechen|Schließen|Zurück|Aus|Ein|Standard|Begleitdatei|Begleitdateien|Kennung|Vorrang|Anleitung|Verlauf|Archiv|Speicher|Tasten|Uhr|übrig|Gesperrt|Verbunden|Favorit|Begriffe|Diktat|Stimmsequenz)\b/;
// What people wrote, with words of the interface in it: it must stay as written.
const SKILL = 'Speichern';
const CHAT = 'Einstellungen';
const PASSKEY = 'Arbeit';
const PERSON = 'Jörg';
const FILE = 'auswertung-märz.pdf';
const PROJECT = 'Projekt Nord';
// Names people gave, which also stand inside CoreAI's own sentences ("Edit Speichern"): left out before a
// sentence is checked for German.
const NAMES = [FILE, PROJECT, 'idp.example', 'example.org', 'Privat', 'l•••@example.test', 'lena@example.test',
  // A name that is also a word of the interface only where CoreAI's English sentence names it.
  'Edit ' + SKILL, '“' + SKILL + '”', '“' + CHAT + '”', 'Most often: ' + SKILL + ' ('];
const withoutNames = text => NAMES.reduce((rest, name) => rest.split(name).join('#'), text);
// Texts that read the same in German and English: names, brands, key names and words both languages share.
const SAME_BOTH = new Set(['Android / Chrome', 'Linux / Firefox', 'Passkey:', 'COREAI // SKILLS', 'Skills', 'Revision 3', 'NAME', 'Python', 'Normal',
  'ZIP', 'Eve', 'Bergisch Gladbach', 'Name', 'openpets.sh', 'Pets', 'Shift+Esc', 'Enter', 'Chat', 'App', 'TCI Core Normal', 'Tokens',
  'Bitwarden', 'Bitwarden · http://127.0.0.1:8087', 'http://127.0.0.1:8087', 'NAME (OPTIONAL)']);
const SAME_BOTH_LIKE = [/^\d+ (?:KB|MB|GB)$/];
const read = file => fs.readFileSync(path.join(root, file), 'utf8');
const ID = '1'.repeat(32);

// --- Stand-ins -----------------------------------------------------------------------------------
const TOOLS = {web: 'Websuche', browse: 'Browser-Recherche', python: 'Python', image: 'Bilder', files: 'Projektdateien', run: 'Ausführen im Projekt'};
const SKILLS = {ok: true, ready: true, csrf_token: 'tok', sharing: true, can_share: true, revisions: true, tools: TOOLS,
  limits: {skills: 50, files: 20, body_bytes: 4000, file_bytes: 8000, triggers: 12}, projects: [{id: 'p'.repeat(32), name: PROJECT}],
  skills: [{id: ID, slug: 'speichern', title: SKILL, description: 'Speichert die Woche als Bericht.', triggers: ['bericht'], requires: ['web', 'python'],
    project: null, enabled: true, shared: false, priority: 'high', revision: 3, missing: ['references/plan.md'],
    files: [{path: 'templates/bericht.md', kind: 'template', size_bytes: 1234}]}],
  builtin: [{id: 'tabellen', title: 'Tabellen', category: 'Daten', description: 'Tabellen lesen und auswerten.', required: true, references: 2}],
  shared: [{id: '2'.repeat(32), slug: 'protokoll', title: 'Protokoll', description: 'Ein Sitzungsprotokoll.', triggers: [], requires: [], enabled: true,
    files: [], missing: [], shared: true, priority: 'normal', owner: PERSON, used: false, shadowed_by: null}]};
const SKILL_FULL = Object.assign({}, SKILLS.skills[0], {body: 'Schreibe knapp. Nutze templates/bericht.md und references/plan.md.',
  files: [{path: 'templates/bericht.md', kind: 'template', size_bytes: 1234, content: '# Bericht'}]});
const HISTORY = {ok: true, revision: 3, keep: 20, revisions: [
  {rev: 3, kind: 'save', label: 'Gespeichert', note: '', by: 'du', created_at: '2026-12-07 09:15:00', current: true,
    changes: {fields: ['title', 'description'], body: true, files: {added: [], removed: [], changed: []}}},
  {rev: 2, kind: 'file', label: 'Begleitdatei', note: 'templates/bericht.md', by: PERSON, created_at: '2026-12-06 18:00:00', current: false,
    changes: {fields: [], body: false, files: {added: ['templates/bericht.md'], removed: [], changed: []}}},
  {rev: 1, kind: 'create', label: 'Angelegt', note: 'Stand vor den Revisionen', by: 'ein gelöschtes Konto', created_at: '2026-12-01 08:00:00', current: false,
    changes: {fields: [], body: false, files: {added: [], removed: [], changed: []}}}]};
const SECURITY = {ok: true, csrf_token: 'tok', account: {email: 'lena@example.test'},
  security: {ready: true, methods: {ready: true, totp: true, email: false, passkeys: 1, recovery_left: 7, advanced: false, lockdown: false},
    passkeys: [{id: 5, label: PASSKEY, created_at: '2026-12-03 10:00:00', last_used_at: '2026-12-07 09:15:00'}], passkey_rp_id: 'coreui.test',
    email_available: true, email_hint: 'l•••@example.test',
    history: [{kind: 'login', label: 'Anmeldung', device: 'Android / Chrome', detail: 'Passkey: ' + PASSKEY, at: '2026-12-07 09:15:00'},
      {kind: 'passkey_added', label: 'Passkey hinzugefügt', device: 'Linux / Firefox', detail: PASSKEY, at: '2026-12-03 10:00:00'},
      {kind: 'login_failed', label: 'Fehlgeschlagene Anmeldung', device: 'Linux / Firefox', detail: 'Passwort', at: '2026-12-02 08:10:00'}]},
  sessions: [{id: 1, device_label: 'Android / Chrome', current: true, last_seen_at: '2026-12-07 09:00:00', expires_at: '2027-01-06 09:00:00'}]};
const ARCHIVED = {ok: true, projects_ready: false, count: 2, sessions: [
  {id: 'cs_aaaaaaaa1', title: CHAT, created_at: '2026-11-05T09:00:00+01:00', updated_at: '2026-12-01T07:45:00+01:00', archived_at: '2026-12-02T08:00:00+01:00',
    message_count: 12, project: null},
  {id: 'cs_bbbbbbbb2', title: 'Reise', created_at: '2026-11-03T13:00:00+01:00', updated_at: '2026-11-03T13:10:00+01:00', archived_at: '2026-11-08T08:00:00+01:00',
    message_count: 4, cloud: true, project: null}]};
const registry = JSON.parse(read('config/voice/mara-voice.json'));
const VOICES = registry.choices.voices.map(v => ({name: v.name, label: v.label, gender: v.gender, license: v.license, origin: v.origin, languages: ['de', 'en']}));
const VOICE = {ok: true, voices: VOICES, default_voice: 'eve', chosen: {de: 'eve', en: 'eve'}, input_language: '', input_languages: ['de', 'en', 'fr'],
  main_language: 'de', dictation: true, auto_read: false, prefs_ready: true, recordings_key: 'aaaabbbbccccddddeeeeffff', csrf_token: 'tok'};
const VOICE_INPUT = {ok: true, allowed: true, hears: true, ready: true, max_seconds: 120, terms: ['Bergisch Gladbach', 'Thorne'], terms_ready: true, terms_max: 40,
  dictation: true, recordings_key: 'aaaabbbbccccddddeeeeffff', csrf_token: 'tok'};
const chatRef = {id: 'sess1', title: CHAT, project_id: 'p'.repeat(32), project: PROJECT};
const FILES = [
  {id: 'a:' + 'c'.repeat(32), name: FILE, kind: 'mara', size: 1258291, created: '2026-12-01 10:00:00', expires_at: '2027-01-08 10:00:00',
    url: 'api/console_artifact.php?id=x', thumb: '', chat: chatRef, favorite: false},
  {id: 'd'.repeat(32), name: 'ton.webm', kind: 'audio', size: 22000, created: '2026-11-10 08:00:00', url: 'api/console_media.php?uuid=2', thumb: '', chat: null, favorite: true}];
const STORAGE = {ok: true, used: 6810000000, limit: 20 * 1073741824, files: {count: 2, bytes: 1280291}, images: {count: 0, bytes: 0}, disk_free: null,
  favorites_ready: true, references: {portrait: null, body: null}, csrf_token: 'tok'};
const catalog = [...read('api/pets_store.php').match(/function coreui_pet_catalog\(\): array \{\s+return \[([\s\S]*?)\];/)[1]
  .matchAll(/'([a-z]+)' => \['([^']+)', '([^']+)'\]/g)].map(m => ({id: m[1], name: m[2], description: m[3]}));
assert.ok(catalog.length >= 9, 'the built-in pets are found');
const PETS = {ok: true, selected: 'nova', upload_ready: true, csrf_token: 'tok', own: [], library: [],
  builtin: catalog.map(p => ({id: p.id, name: p.name, description: p.description, url: './images/pets/' + p.id + (p.id === 'mara' ? '.webp' : '.png'),
    frames: p.id === 'mara' ? 8 : 6, frame_px: p.id === 'mara' ? 192 : 32, sprite_version: p.id === 'mara' ? 2 : 0, own: false}))};
const TODAY = '2026-12-07';
const addDays = (d, n) => { const t = new Date(d + 'T12:00:00Z'); t.setUTCDate(t.getUTCDate() + n); return t.toISOString().slice(0, 10); };
const WEEK = Array.from({length: 7}, (_, i) => addDays(TODAY, i - 6));
const spread = values => { const out = new Array(7).fill(0); values.forEach(([i, v]) => { out[6 - i] = v; }); return out; };
const USAGE_OVERVIEW = {ok: true, today: TODAY,
  plan: {label: 'Plus', role: 'Nutzer', note: 'Deinen Plan legt der Inhaber oder ein Admin in Admin Core fest. Alle Pläne sind kostenlos.',
    features: ['Bis zu 1.000 Nachrichten pro Tag', 'Websuche und Bilderstellung', 'Ohne Recherche im Browser und Python', 'Kontextfenster bis 64K'],
    server_off: ['Python'], max_num_ctx: 65536},
  daily: {limit: 1000, used: 18, left: 982, reset_at: new Date(Date.now() + (3 * 3600 + 20 * 60 - 10) * 1000).toISOString(), started: true},
  storage: {used: 1288490189, limit: 5368709120},
  hours: Array.from({length: 24}, (_, h) => (h === 9 ? 2 : h === 14 ? 4 : 0)),
  week: WEEK.map((d, i) => ({d, n: [0, 0, 1, 0, 6, 6, 5][i]})), messages_today: 5, tokens_today: 12400};
const USAGE_ANALYTICS = {ok: true, range: {days: 7, back: 0, from: WEEK[0], to: WEEK[6], list: WEEK, latest: true, oldest: false},
  tokens: {ready: true, since: '2026-11-04', total: 12400,
    by_core: [{label: 'TCI Core Normal', total: 12400, days: spread([[0, 12000], [3, 400]])}],
    by_thinking: [{label: 'Denken an', total: 12400, days: spread([[0, 12000], [3, 400]])}]},
  tools: {total: 1204, series: [{id: 'web', label: 'Websuche', total: 1203, days: spread([[0, 1203]])}, {id: 'python', label: 'Python', total: 1, days: spread([[0, 1]])}]},
  skills: {days: spread([[0, 1]]), total: 1, names: [{name: SKILL, n: 1}]},
  messages: {total: 18, days: spread([[0, 5], [1, 6], [2, 6], [4, 1]]), series: [{id: 'text', label: 'Text', total: 17, days: spread([[0, 4], [1, 6], [2, 6], [4, 1]])},
    {id: 'voice', label: 'Stimmsequenzen', total: 1, days: spread([[0, 1]])}]}};
const USAGE_CHATS = {ok: true, offset: 0, has_more: false, total_messages: 18, items: [
  {id: 'cs_plan0001', title: CHAT, locked: false, archived: false, messages: 12, share: 66.7, tools: 2, last: TODAY + ' 14:05:00'},
  {id: 'cs_new00001', title: 'Neuer Chat', locked: false, archived: false, messages: 5, share: 27.8, tools: 0, last: TODAY + ' 11:45:00'},
  {id: '', title: 'Gesperrter Chat', locked: true, archived: false, messages: 1, share: 5.6, tools: 0, last: TODAY}]};
const LOGINS = {ok: true, guest: false, allowed: true, csrf_token: 'tok',
  providers: [{id: 'bitwarden', name: 'Bitwarden', token: false, hint: 'http://127.0.0.1:8087'}],
  sessions: [{id: 11, site: 'example.org', account: 'ma•••@example.org', active: true, also: ['idp.example'], cookies: 14, bytes: 5120,
    expires_at: '2027-01-03 10:00:00', saved_at: '2026-12-03 10:00:00', created_at: '2026-12-03 10:00:00', used_at: '2026-12-07 08:00:00'}],
  managers: [{id: 3, provider: 'bitwarden', provider_name: 'Bitwarden', label: 'Privat', endpoint: 'http://127.0.0.1:8087', token: false,
    status: 'pwm_locked', created_at: '2026-11-20 10:00:00', used_at: null}]};

const api = {
  'auth.php': () => ({ok: true, user_id: 1, username: 'lena@example.test', display_name: 'Lena', permission_level: 0, is_guest: false, csrf_token: 'tok', avatars: {}}),
  'profile.php': () => ({ok: true, csrf_token: 'tok', profile: {display_name: 'Lena', assistant_name: 'Mara', avatars: {}}}),
  'user_settings.php': () => ({ok: true, csrf_token: 'tok', default_model: 'ember-core:e4b', default_label: 'TCI Core Normal', core_label: 'TCI Core Normal',
    permission_level: 0, settings: {system_prompt: '', memory_enabled: true, thinking_enabled: true, memory_limit: 16, num_predict: 6500, temperature: 1,
      provider: 'local', model_override: '', num_ctx: null, main_language: 'de'},
    limits: {system_prompt_chars: 6000, num_ctx_choices: [4096], num_ctx_available: true, language_available: true}, external: {enabled: false, configured: false}}),
  'health.php': () => ({ok: true, version: '0.8.89', model: 'ember-core:e4b', checks: {database: true, schema: true, ollama: true, storage: true}}),
  'knowledge.php': () => ({ok: true, csrf_token: 'tok', sources: [], totals: {sources: 0, chunks: 0, global_chunks: 0}}),
  'memories.php': () => ({ok: true, items: []}),
  'account_security.php': () => SECURITY,
  'skill_packages.php': url => {
    const action = url.searchParams.get('action');
    if (action === 'get') return {ok: true, skill: SKILL_FULL};
    if (action === 'history') return HISTORY;
    return SKILLS;
  },
  'console_sessions.php': url => url.searchParams.get('action') === 'data_summary'
    ? {ok: true, csrf_token: 'tok', active: 4, archived: 12, locked: 2} : ARCHIVED,
  'voice.php': () => VOICE,
  'voice_input.php': () => VOICE_INPUT,
  'files.php': url => url.searchParams.get('action') === 'summary' ? STORAGE
    : {ok: true, items: url.searchParams.get('view') === 'images' ? [] : FILES, has_more: false, total: 2, folders: []},
  'pets.php': () => PETS,
  'usage.php': url => ({overview: USAGE_OVERVIEW, analytics: USAGE_ANALYTICS, chats: USAGE_CHATS})[url.searchParams.get('action')] || {ok: false},
  'browse_logins.php': () => LOGINS
};

(async () => {
  const browser = await chromium.launch({headless: true, executablePath: process.env.PW_CHROMIUM_PATH || undefined, args: ['--no-sandbox']});
  try {
    const context = await browser.newContext({viewport: {width: 1280, height: 900}, locale: 'de-DE', timezoneId: 'Europe/Berlin'});
    await context.addInitScript(() => {
      try {
        if (!sessionStorage.getItem('selftest-started')) {
          sessionStorage.setItem('selftest-started', '1');
          localStorage.setItem('emberCoreUI.preferences.v1', JSON.stringify({uiLanguage: 'en'}));
          localStorage.setItem('coreai:expert-settings:v1', '1');
        }
      } catch (e) { /* no storage */ }
      // Every visible text and label on the page, outside the places that keep what people wrote.
      window.__texts = (keep, scope) => {
        const visible = el => !!el && !el.closest('[hidden]') && el.checkVisibility({checkOpacity: false, checkVisibilityCSS: true});
        const texts = [];
        for (const box of scope.map(sel => document.querySelector(sel)).filter(Boolean)) {
          const walker = document.createTreeWalker(box, NodeFilter.SHOW_TEXT);
          let node;
          while ((node = walker.nextNode())) {
            const text = node.nodeValue.replace(/\s+/g, ' ').trim();
            const el = node.parentElement;
            if (!text || el.closest(keep) || el.closest('script, style, template, option') || !visible(el)) continue;
            texts.push(text);
          }
          for (const el of [box, ...box.querySelectorAll('[aria-label], [title], [placeholder]')]) {
            if (el.closest(keep) && !el.matches('textarea, input')) continue;
            if (!visible(el)) continue;
            for (const name of ['aria-label', 'title', 'placeholder']) if (el.getAttribute(name)) texts.push(el.getAttribute(name));
          }
          for (const select of box.querySelectorAll('select')) {
            if (!visible(select)) continue;
            for (const option of select.options) if (option.textContent.trim()) texts.push(option.textContent.replace(/\s+/g, ' ').trim());
          }
        }
        return texts;
      };
    });
    await context.route(ORIGIN + '/**', async route => {
      const url = new URL(route.request().url());
      const rel = decodeURIComponent(url.pathname.replace(/^\//, ''));
      // "Pet mit Mara erstellen" opens the chat with a draft: only the address counts here.
      if (rel === 'app.html') return route.fulfill({contentType: 'text/html', body: '<!doctype html><title>chat</title>'});
      if (rel.startsWith('api/')) {
        if (route.request().method() === 'POST') return route.fulfill({json: {ok: true, csrf_token: 'tok'}});
        const handler = api[rel.slice(4)];
        return route.fulfill({json: handler ? handler(url) : {ok: true}});
      }
      const file = path.join(root, rel || 'index.html');
      if (!file.startsWith(root) || !fs.existsSync(file) || fs.statSync(file).isDirectory()) return route.fulfill({status: 404, body: ''});
      return route.fulfill({contentType: types[path.extname(file)] || 'application/octet-stream', body: fs.readFileSync(file)});
    });
    const page = await context.newPage();
    const errors = [];
    page.on('pageerror', error => errors.push(String(error && error.message || error)));
    await page.goto(ORIGIN + '/settings.html#sicherheit');
    await page.waitForFunction(() => !document.getElementById('healthSummary').classList.contains('checking'));
    assert.equal(await page.evaluate(() => document.documentElement.lang), 'en', 'the page is English');

    const KEEP = '[data-no-translate], textarea, input, pre, [contenteditable], :not(html)[lang="de"]';
    const settle = () => page.waitForTimeout(300);
    const show = async view => {
      await page.evaluate(v => { location.hash = v; }, view);
      await page.waitForFunction(v => { const s = document.getElementById('view-' + v); return s && !s.hidden; }, view);
      await settle();
    };
    const scope = view => ['#view-' + view];
    const texts = view => page.evaluate(([keep, list]) => window.__texts(keep, list), [KEEP, scope(view)]);
    const written = view => page.evaluate(sel => [...document.querySelectorAll(sel + ' [data-no-translate]')]
      .filter(el => !el.closest('[hidden]')).map(el => el.textContent.replace(/\s+/g, ' ').trim()).filter(Boolean), '#view-' + view);
    const check = async (view, wanted, kept) => {
      const shown = await texts(view);
      if (process.env.DUMP) console.log('--- ' + view + '\n' + shown.join('\n'));
      const left = shown.filter(text => GERMAN.test(withoutNames(text)));
      assert.deepEqual(left, [], view + ': German left: ' + JSON.stringify(left));
      for (const text of wanted || []) assert.ok(shown.includes(text), view + ' shows ' + JSON.stringify(text) + '\n' + shown.join('\n'));
      const wrote = await written(view);
      for (const text of kept || []) assert.ok(wrote.includes(text), view + ' keeps ' + JSON.stringify(text) + ' as written: ' + JSON.stringify(wrote));
      // The same page in German: a text with words that reads the same in both languages is a text the
      // English file does not know, unless it is a name or a word English shares (SAME_BOTH). This finds
      // German no word list catches ("Eingabefeld fokussieren").
      await language('de');
      const german = new Set(await texts(view));
      await language('en');
      const same = [...new Set(shown)].filter(text => german.has(text) && /[A-Za-zÄÖÜäöüß]/.test(text) && !SAME_BOTH.has(text)
        && !SAME_BOTH_LIKE.some(re => re.test(text)));
      if (process.env.COLLECT) { if (same.length) console.log('SAME ' + view + ' ' + JSON.stringify(same)); }
      else assert.deepEqual(same, [], view + ': the same in German and English: ' + JSON.stringify(same));
      return {shown, wrote};
    };
    const language = async lang => {
      await page.evaluate(lang => {
        localStorage.setItem('emberCoreUI.preferences.v1', JSON.stringify({uiLanguage: lang}));
        window.dispatchEvent(new CustomEvent('coreui:preferences'));
      }, lang);
      await settle();
    };

    // --- Sicherheit: a passkey keeps its name ------------------------------------------------------
    await page.waitForFunction(() => /Arbeit/.test(document.getElementById('view-sicherheit').textContent));
    await settle();
    await check('sicherheit', ['7 of 10 left']);
    const sub = async name => {
      await page.click('[data-sec-open="' + name + '"]');
      await page.waitForSelector('#secSub-' + name + ':not([hidden])');
      await settle();
    };
    const back = async name => { await page.click('#secSub-' + name + ' [data-sec-back]'); await settle(); };
    await sub('passkeys');
    await check('sicherheit', ['Added: 3 December 2026 · Last used: 7 December 2026, 09:15'], [PASSKEY]);
    await back('passkeys');
    await sub('history');
    const history = await check('sicherheit', [], [PASSKEY]);
    assert.ok(history.shown.some(text => /^Passkey:/.test(text)), 'the sign-in history says "Passkey:" before the name: ' + history.shown.join(' | '));
    await back('history');

    // --- Skills: the lists, a skill in the editor and its history ----------------------------------
    await show('skills');
    await page.waitForSelector('#skOwn [data-skill="speichern"]');
    await check('skills', ['high priority', 'always on', '2 references', 'needs web search, Python', '1 companion file'], [SKILL, 'speichern', 'Tabellen', PERSON]);
    await page.click('#skOwn [data-skill="speichern"] .sec-open');
    await page.waitForSelector('#skHistory');
    await settle();
    await check('skills', ['1,234 bytes', 'The instructions name files that are missing: references/plan.md. Create them below or change the instructions.'],
      [SKILL, 'templates/bericht.md']);
    await page.click('#skHistory');
    await page.waitForSelector('.sk-rev-row[data-rev="3"]');
    await settle();
    await check('skills', ['Revision 3 · Saved · current', 'Revision 2 · Companion file', 'Revision 1 · Created', 'by you', 'by a deleted account',
      'Changed: Name, Description, Instructions', 'As it was before revisions',
      'Every change is a fixed revision. Restoring adds a new revision on top, nothing is lost. The last 20 are kept.'], [SKILL, PERSON, 'templates/bericht.md']);
    await page.click('#skBack');
    await settle();
    await page.click('#skBack');
    await settle();

    // --- Archivierte Chats, Stimme, Speicher ------------------------------------------------------
    await show('archivierte-chats');
    await page.waitForFunction(() => /Reise/.test(document.getElementById('view-archivierte-chats').textContent));
    await settle();
    await check('archivierte-chats', [], [CHAT, 'Reise']);
    await show('stimme');
    await page.waitForFunction(() => /2 (?:of|von) 40/.test(document.getElementById('view-stimme').textContent));
    await settle();
    await check('stimme', ['2 of 40 terms']);
    await show('speicher');
    await page.waitForFunction(() => document.getElementById('stUsage').textContent.length > 0);
    await settle();
    await check('speicher', ['6.34 GB of 20 GB used']);
    await page.click('[data-st-open="files"] .sec-copy');
    await page.waitForFunction(() => /auswertung/.test(document.getElementById('view-speicher').textContent));
    await settle();
    await check('speicher', [], [FILE, PROJECT, CHAT]);

    // --- Pets: the names stay, the draft for a new pet is English ---------------------------------
    await show('pets');
    await page.waitForSelector('#petRows .coreai-pet');
    await settle();
    await check('pets', ['A little star sparkling with ideas.', 'Create a pet with Mara'], ['Nova', 'Mara Thorne']);

    // --- Tastatur, Nutzung, Datenkontrollen, Passwörter ---------------------------------------------
    await show('tastatur');
    await check('tastatur', []);
    await show('nutzung');
    await page.waitForFunction(() => /1[.,]000/.test(document.getElementById('nuLimits').textContent));
    await settle();
    await check('nutzung', ['18 messages of 1,000 used.', '98 % left', 'Until reset: 3 h 20 min', 'Today · 12,400 tokens']);
    await page.click('#nuTab-analytics');
    await page.waitForFunction(() => /Einstellungen/.test(document.getElementById('nuAnalytics').textContent));
    await settle();
    await check('nutzung', ['7 d', '30 d', 'Tools called: 1,204', '1,203 calls', '1 call', 'Token history 1-7 Dec 2026: 12,400 tokens', 'Thursday, 3 Dec',
      '1 message', 'This is how many tokens your Cores have read and written. Counted since 4 Nov 2026.', 'New chat', 'Locked chat'], [CHAT]);
    await page.click('#nuTab-overview');
    await settle();
    await show('datenkontrollen');
    await page.waitForFunction(() => /12/.test(document.getElementById('dcArchivedNote').textContent));
    await settle();
    await check('datenkontrollen', ['12 chats in the archive.', '4 chats are active. You can restore them from the archive.',
      '16 chats with their messages and files. 2 locked chats stay untouched.']);
    await show('passwoerter');
    await page.waitForFunction(() => /example\.org/.test(document.getElementById('view-passwoerter').textContent));
    await settle();
    await check('passwoerter', [], ['example.org', 'ma•••@example.org', 'Privat']);

    // The chat draft of "Pet mit Mara erstellen" is in the interface language.
    await show('pets');
    await Promise.all([page.waitForURL(/app\.html\?draft=/), page.click('#petCreate')]);
    assert.equal(new URL(page.url()).searchParams.get('draft'), 'Help me design my own pet for CoreAI. A pet can be a transparent strip of square frames '
      + 'or an OpenPet v1/v2 atlas with 9 or 11 state rows. An OpenPet atlas has 8 columns of 192 × 208 pixels each. My pet should look like this: ');
    await page.goto(ORIGIN + '/settings.html#nutzung');
    await page.waitForFunction(() => /1[.,]000/.test(document.getElementById('nuLimits').textContent));
    await settle();

    // --- Back to German --------------------------------------------------------------------------------
    await language('de');
    assert.equal(await page.evaluate(() => document.documentElement.lang), 'de', 'the page is German again');
    const usageDe = await texts('nutzung');
    for (const text of ['18 Nachrichten von 1.000 verwendet.', '98 % übrig']) {
      assert.ok(usageDe.includes(text), 'German again: ' + text + '\n' + usageDe.join('\n'));
    }
    await show('datenkontrollen');
    const dataDe = await texts('datenkontrollen');
    for (const text of ['12 Chats im Archiv.', '4 Chats sind aktiv. Du kannst sie im Archiv wiederherstellen.']) {
      assert.ok(dataDe.includes(text), 'German again: ' + text + '\n' + dataDe.join('\n'));
    }
    await show('skills');
    assert.ok((await written('skills')).includes(SKILL), 'the skill keeps its name in German too');
    assert.deepEqual(errors, [], 'no page errors');
  } finally {
    await browser.close();
  }
  console.log('CoreAI settings in English (part 2) in a browser: Sicherheit, Skills with the editor and the history, Archivierte Chats, Stimme, '
    + 'Speicher, Pets, Tastatur, Nutzung, Datenkontrollen and Passwörter in English, German figures the English way, what people wrote kept, '
    + 'the pet draft in English, German again OK');
})().catch(error => { console.error('CoreAI settings in English (part 2) FAIL: ' + (error && error.stack || error)); process.exit(1); });
