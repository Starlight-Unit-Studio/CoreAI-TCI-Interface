// CoreAI 0.8.88: Settings in English, part 1, in a real browser (Playwright).
//   node scripts/ui-language-settings-ui-selftest.cjs
// The real settings.html with its scripts and stylesheets; the server is a stand-in. The interface
// language is English in a de-DE browser. Visited: Allgemein, Darstellung, Profil (with the overview),
// KI-Profil (with the context window), Personalisierung (with Mara's summary), Wissen, Memory, Konto
// (with a plan), System (with the update card) and Benachrichtigungen, and the category list beside
// them. Checked on each: no German on the visible page outside the places that hold people's words;
// a few texts word for word, German numbers the English way; what people wrote stays as written, even
// when it is a word of the interface (the name "Hell", the memory fact "Abbrechen", the source
// "Einstellungen", Mara's German summary, the chat "Speichern"); switching back to German brings the
// German page back; no page errors. The sections from Sicherheit on follow in 0.8.87.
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
const GERMAN = /[äöüÄÖÜß„]|\b(?:und|oder|der|die|das|den|dem|des|nicht|mit|für|ist|sind|ein|eine|einen|ich|du|dein|deine|auf|wird|wurde|werden|noch|auch|bei|zu|vom|von|im|nach|kein|keine|Datei|Dateien|Bild|Bilder|Fehler|gespeichert|gelöscht|Einstellungen|Erinnerung|Erinnerungen|Gerät|Geräte|Konto|Profil|Speichern|Löschen|Entfernen|Ändern|Hinzufügen|Wissen|Quelle|Quellen|Kontextfenster|geschätzt|Nachrichten|Tage|Woche|seit|heute|aktiv|neu|automatisch|Mehr|Weniger|Gast|Nutzer|Inhaber|Allgemein|Darstellung|Sprache|Stimme|Sicherheit|Datenschutz|Hell|Dunkel|Abbrechen|Schließen|Zurück|Aus|Ein|Standard)\b/;
// What people wrote, with words of the interface in it: it must stay as written.
const NAME = 'Hell';
const FACT = 'Abbrechen';
const SOURCE = 'Einstellungen';
const CHAT = 'Speichern';
const EMAIL = 'hell.müller@example.test';
// Names people gave, which also stand inside CoreAI's own sentences ("Emails go to …"): left out before a
// sentence is checked for German.
const NAMES = [EMAIL, 'einstellungen.pdf'];
const withoutNames = text => NAMES.reduce((rest, name) => rest.split(name).join('#'), text);
const SUMMARY = '## Überblick\nDu baust ein Browserspiel und arbeitest gern konzentriert.\n\n## Vorlieben\nMorgens trinkst du grünen Tee.';

function raster(today) {
  const out = [];
  const end = new Date(today + 'T12:00:00Z');
  for (let i = 370; i >= 0; i--) {
    const d = new Date(end.getTime() - i * 86400000).toISOString().slice(0, 10);
    out.push({d, m: i % 7 === 0 ? 0 : (i % 4) + 1, t: d >= '2026-11-01' ? 12000 + i * 10 : 0});
  }
  return out;
}
const STATS = {
  ok: true,
  profile: {display_name: NAME, assistant_name: 'Mara', avatar: null, role: 'Inhaber', member_since: '2026-03-14'},
  stats: {
    today: '2026-12-07',
    tokens: {ready: true, since: '2026-11-01', total: 2100000000, peak: 195400000, peak_day: '2026-12-01'},
    longest_task_seconds: 6600, streak: {longest: 27, current: 1, active_days: 140}, messages: 4321, chats: 87,
    raster: raster('2026-12-07'),
    tools: [{id: 'web', label: 'Websuche', count: 120}, {id: 'image', label: 'Bilder', count: 44}, {id: 'python', label: 'Python', count: 12}],
    made: {images: 44, files: 9, latest: [{type: 'file', uuid: '', name: 'bericht.pdf', session: 'cs_files012345678', at: '2026-12-06 18:00:00'}]},
    insights: {calls: 300, fast_share: 1, top_core: {label: 'TCI Core Normal', share: 62}, top_thinking: {label: 'Hoch', share: 37},
      skills_found: 15, skills_used: 390}
  }
};
const PLANS = [
  {key: 'free', label: 'Free', tagline: 'Für den Einstieg: unbegrenzt schreiben, mit Websuche.',
    features: ['Unbegrenzte Textchats', 'Websuche', 'Ohne Recherche im Browser, Python und Bilderstellung', 'Kontextfenster bis 8K']},
  {key: 'go', label: 'Go', tagline: 'Mehr Gedächtnis im Chat und Bilder erstellen.',
    features: ['Unbegrenzte Textchats', 'Websuche und Bilderstellung', 'Ohne Recherche im Browser und Python', 'Kontextfenster bis 16K']},
  {key: 'plus', label: 'Plus', tagline: 'Das volle Werkzeugpaket.',
    features: ['Bis zu 1.000 Nachrichten pro Tag', 'Alle Werkzeuge: Websuche, Recherche im Browser, Python und Bilderstellung', 'Kontextfenster bis 64K']},
  {key: 'pro', label: 'Pro', tagline: 'Alles, mit dem größten Kontextfenster dieses Servers.',
    features: ['Unbegrenzte Textchats', 'Alle Werkzeuge: Websuche, Recherche im Browser, Python und Bilderstellung', 'Größtes Kontextfenster dieses Servers (128K)']}
];
const ACCOUNT = {display_name: NAME, email: EMAIL, guest: false, username: 'hell', username_ready: true, username_suggestion: '',
  plan_ready: true, plan: {key: 'plus', label: 'Plus', customized: true, daily_messages: 1000, used_today: 3, max_num_ctx: 65536, role: 'Inhaber',
    features: PLANS[2].features, note: 'Für dich als Inhaber gelten keine Limits. Pläne vergibst du in Admin Core unter Benutzer.', server_off: ['Python'], plans: PLANS}};
const CONTEXT = {model: 'ember-core:e4b', applicable: true, method: 'metadata', memory_label: 'RAM', processor: 'cpu', loaded_context: 0,
  default_context: 32768, trained_context: 131072, available_gb: 12.5,
  stops: [4096, 8192, 16384, 32768, 65536, 131072].map((tokens, i) => ({tokens, low_gb: [3.5, 4, 5, 7, 11, 18.5][i], high_gb: [4, 5, 6, 8, 13, 21][i],
    warn: i === 5})),
  default: {tokens: 32768, low_gb: 7, high_gb: 8, warn: false}};

const api = {
  'auth.php': () => ({ok: true, user_id: 1, username: EMAIL, display_name: NAME, permission_level: 0, is_guest: false,
    csrf_token: 'tok', avatars: {}}),
  'user_settings.php': url => {
    if (url.searchParams.has('context_model')) return {ok: true, context: CONTEXT};
    if (url.searchParams.has('general')) return {ok: true, csrf_token: 'tok', available: true, auto_core_allowed: true, core_label: 'TCI Core Normal',
      general: {auto_higher_core: false, thinking_level: 'max'}, reasoning: {levels: ['low', 'medium', 'high']}};
    return {ok: true, csrf_token: 'tok', default_model: 'ember-core:e4b', default_label: 'TCI Core Normal', core_label: 'TCI Core Normal',
      permission_level: 0, settings: {system_prompt: '', memory_enabled: true, thinking_enabled: true, memory_limit: 16, num_predict: 6500,
        temperature: 1, provider: 'local', model_override: '', num_ctx: null, main_language: 'de'},
      limits: {system_prompt_chars: 6000, num_ctx_choices: [4096, 8192, 16384, 32768, 65536, 131072], num_ctx_available: true,
        language_available: true},
      external: {enabled: false, configured: false}};
  },
  'profile.php': url => url.searchParams.get('view') === 'account' ? {ok: true, csrf_token: 'tok', account: ACCOUNT}
    : {ok: true, csrf_token: 'tok', profile: {display_name: NAME, assistant_name: 'Mara', avatars: {}}},
  'profile_stats.php': () => STATS,
  'health.php': () => ({ok: true, version: '0.8.88', model: 'ember-core:e4b', checks: {database: true, schema: true, ollama: true, storage: true}}),
  'knowledge.php': () => ({ok: true, csrf_token: 'tok', sources: [{uuid: 'a', title: SOURCE, original_name: 'einstellungen.pdf', chunk_count: 12,
    file_size: 182000, status: 'ready', created_at: '2026-12-01 09:00:00'}], totals: {sources: 1, chunks: 12, global_chunks: 310}}),
  'memories.php': () => ({ok: true, origin_ready: true, items: [
    {id: 1, fact: FACT, relevance: 5, scope: 'user', updated_at: '2026-11-28T12:00:00+00:00',
      origin: {kind: 'chat', chat: {id: 'cs_tee12345', title: CHAT, archived: false}, chat_deleted: false}},
    {id: 2, fact: 'Mara ist die Stimme von CoreAI.', relevance: 9, scope: 'global', updated_at: '2026-11-20T12:00:00+00:00', origin: {kind: 'admin'}},
    {id: 3, fact: 'Hell plant ein Brettspiel.', relevance: 5, scope: 'user', updated_at: '2026-11-21T12:00:00+00:00',
      origin: {kind: 'chat', chat: {id: 'cs_alt12345', title: 'Einstellungen', archived: true}, chat_deleted: false}},
    {id: 4, fact: 'Hell trinkt Tee.', relevance: 5, scope: 'user', updated_at: '2026-11-22T12:00:00+00:00', origin: {kind: 'chat', chat: null, chat_deleted: true}},
    {id: 5, fact: 'Hell mag dunkle Seiten.', relevance: 5, scope: 'character', created_at: '2026-11-23T12:00:00+00:00', origin: {kind: 'manual'}}]}),
  'personalization.php': () => ({ok: true, csrf_token: 'tok', schema_available: true, memory_enabled: true,
    available: {web: true, browse: true, image: true, lockdown: false}, references: {portrait: null, body: null},
    settings: {tone: 'standard', warmth: 'mehr', enthusiasm: 'standard', emoji: 'weniger', visual_answers: 'mehr', headings_lists: 'weniger',
      adapt_style: false, quick_answers: false, suggested_prompts: true, web_search: true, browse_search: true, knowledge_search: true,
      voice_history: true, live_voice: true, custom_instructions: '', nickname: '', occupation: '', about: '', role: '',
      reference_portrait: '', reference_body: ''}}),
  'memory_summary.php': () => ({ok: true, ready: true, memory_enabled: true, fact_count: 4, fresh: true, csrf_token: 'tok',
    summary: {markdown: SUMMARY, fact_count: 4, created_at: '2026-12-07T08:00:00+01:00'}}),
  'notifications.php': () => ({ok: true, ready: true, owner: true, csrf_token: 'tok', answer_seconds: 45,
    prefs: {answers: 'push', security: 'email', updates: 'push', news: 'push', tasks: 'push', agents: 'email', library: 'email', projects: 'email',
      workspace: 'email', code: 'push', tips: 'push,email', requests: 'email'},
    categories: {answers: {planned: false}, security: {planned: false}, updates: {planned: false, owner: true}, news: {planned: false},
      tasks: {planned: true}, agents: {planned: true}, library: {planned: true}, projects: {planned: true}, workspace: {planned: true},
      code: {planned: true}, tips: {planned: true}, requests: {planned: true}},
    push: {available: true, public_key: 'BP4z9KsN6nGRTbVYI_c7VJSPQTBtkgcy27mlmlMoZIIgDll6e3vCYLocInmYWAmS6TlzAC8wEqKK6PBru3jl7A8',
      devices: [{id: 3, key: 'aaaaaaaaaaaaaaaa', label: 'Windows / Firefox', created_at: '2026-11-01 10:00:00'}]},
    email: {available: true, address: EMAIL}}),
  'update.php': () => ({ok: true, running: false, state: 'idle', phase: '', version: '0.8.88', owner: true, csrf_token: 'tok',
    update: {installed: true, state: 'idle', phase: '', running: false, queued_seconds: 0, stalled: false, message: '', available: true,
      current_version: '0.8.88', current_commit: 'aaaaaaa', latest_version: '0.8.87', latest_commit: 'bbbbbbb', notes: '', checked_at: '2026-12-08T08:00:00Z',
      check_error: '', checking: false, started_at: '', finished_at: '', from_version: '', to_version: '', restart_ollama: false, auto_enabled: false,
      // "Später" was chosen: no reminder window over the page, and the card says so.
      snooze_until: Math.floor(Date.now() / 1000) + 25 * 60}}),
  'account_security.php': () => ({ok: true, csrf_token: 'tok', sessions: []}),
  'admin.php': () => ({ok: true, csrf_token: 'tok', settings: {}, stats: {}, items: [], models: [], grants: {}})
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
      if (rel.startsWith('api/')) {
        const handler = api[rel.slice(4)];
        if (route.request().method() === 'POST') {
          // Mara writes her summary when the dialog opens.
          if (rel === 'api/memory_summary.php') return route.fulfill({json: api['memory_summary.php']()});
          return route.fulfill({json: {ok: true, csrf_token: 'tok'}});
        }
        return route.fulfill({json: handler ? handler(url) : {ok: true}});
      }
      const file = path.join(root, rel || 'index.html');
      if (!file.startsWith(root) || !fs.existsSync(file) || fs.statSync(file).isDirectory()) return route.fulfill({status: 404, body: ''});
      return route.fulfill({contentType: types[path.extname(file)] || 'application/octet-stream', body: fs.readFileSync(file)});
    });
    const page = await context.newPage();
    const errors = [];
    page.on('pageerror', error => errors.push(String(error && error.message || error)));
    await page.goto(ORIGIN + '/settings.html#start');
    await page.waitForFunction(() => !document.getElementById('healthSummary').classList.contains('checking'));
    assert.equal(await page.evaluate(() => document.documentElement.lang), 'en', 'the page is English');

    // What the engine keeps as written, and the footer link to the German privacy notice (lang="de", beside the English one).
    const KEEP = '[data-no-translate], textarea, input, pre, [contenteditable], :not(html)[lang="de"]';
    const settle = () => page.waitForTimeout(250);
    const show = async view => {
      await page.evaluate(v => { location.hash = v; }, view);
      await page.waitForFunction(v => { const s = document.getElementById('view-' + v); return s && !s.hidden; }, view);
      await settle();
    };
    const scope = view => ['.settings-header', '#cfgNav', '#view-' + view, '.settings-footer'];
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
      return {shown, wrote};
    };
    const language = async lang => {
      await page.evaluate(lang => {
        localStorage.setItem('emberCoreUI.preferences.v1', JSON.stringify({uiLanguage: lang}));
        window.dispatchEvent(new CustomEvent('coreui:preferences'));
      }, lang);
      await settle();
    };

    // --- Allgemein, Darstellung --------------------------------------------------------------------
    await check('start', ['TERRAN SYSTEM CONFIGURATION', 'Privacy', 'General', 'Appearance', 'Notifications', 'Security and sign-in', 'Data controls', 'Language',
      'The choice takes effect at once and is saved in this browser. English covers every page of the interface; notifications and emails from the server follow. '
        + 'Mara\'s answer language stays separate.',
      'Available effort levels for TCI Core Normal. Thinking off in the chat always comes first. No unknown levels are sent to Ollama.',
      'max (not available with this Core)', 'Core default (thinking on/off)', 'Low', 'Medium', 'High']);
    await show('anzeige');
    await check('anzeige', ['CHOOSE COLOUR SCHEME', 'Light', 'Dark', 'Use the device setting']);

    // --- Profil: the overview, German figures the English way, the name as written -------------------
    await show('profil');
    await page.waitForFunction(() => !document.getElementById('profileOverview').hasAttribute('aria-busy'));
    await settle();
    await check('profil', ['Owner · member since March 2026', '2.1 bn', '195.4 m', '1 h 50 min', '27 days', '1 day',
      'CoreAI has counted tokens since 01/11/2026. Streaks and tasks come from your whole history.', 'Tokens (counted since 01/11/2026)',
      'Made by Mara', '44 images · 9 files', 'Messages in total', '4,321', '120×', 'Web search', 'High · 37 %', '1 % of runs',
      'Peak day: 01/12/2026'], [NAME, 'bericht.pdf']);
    const dots = await page.$$eval('#poRaster .po-dot:not(.empty)', list => list.map(dot => dot.title));
    assert.ok(dots.length === 371 && dots.every(title => /^(?:Mon|Tue|Wed|Thu|Fri|Sat|Sun), \d\d\/\d\d\/\d{4}: [\d,]+ (?:message|token)s?$/.test(title)),
      'the days in English: ' + dots.slice(0, 3).join(' | '));
    assert.ok(dots.every(title => !/(?:^|\D)1 (?:messages|tokens)$/.test(title)) && dots.some(title => / 1 message$/.test(title)), 'one message, not one messages');
    assert.ok(dots.includes('Mon, 07/12/2025: 0 messages') || dots.some(title => /: 0 messages$/.test(title)), 'no messages on a day');
    assert.ok(dots.some(title => /: 1[0-9],[0-9]{3} tokens$/.test(title)), 'tokens with English figures: ' + dots[dots.length - 1]);

    // --- KI-Profil: the context window, German numbers the English way -----------------------------
    await show('ki-profil');
    await page.waitForFunction(() => /Core default:/.test(document.getElementById('view-ki-profil').textContent));
    await check('ki-profil', ['Core default: 32,768 tokens · estimate: about 7 to 8 GB RAM', 'about 18.5 to 21 GB RAM', 'too little RAM?',
      'chosen: Core default · used for requests: 32,768 tokens · loaded by Ollama: not loaded at the moment · training window: 131,072 tokens',
      'Main language for your CoreAI\'s answers and for reading aloud. If you write in another language, your CoreAI answers in that one. '
        + 'You choose the language of buttons and menus under General.']);

    // --- Personalisierung: Mara's summary stays as she wrote it -------------------------------------
    await show('personalisierung');
    await check('personalisierung', ['Memory summary', 'Warmth', 'More', 'Less', 'Reference photos', 'Custom instructions']);
    await page.click('#pzSummaryOpen');
    await page.waitForFunction(() => /Überblick/.test(document.getElementById('pzSummaryText').textContent));
    const pz = await check('personalisierung', []);
    const summaryShown = await page.$eval('#pzSummaryText', box => [...box.children].map(node => node.textContent));
    assert.deepEqual(summaryShown, ['Überblick', 'Du baust ein Browserspiel und arbeitest gern konzentriert.', 'Vorlieben', 'Morgens trinkst du grünen Tee.'],
      'the summary stays as Mara wrote it');
    assert.ok(pz.wrote.some(text => text.startsWith('Überblick')), 'the summary is marked as written');
    await page.click('#pzSummaryClose');

    // --- Wissen, Memory: sources and facts as written -----------------------------------------------
    await show('wissen');
    await check('wissen', ['My sources', '12 CHUNKS // 178 KB // READY', 'DELETE', '310 CHUNKS'], [SOURCE]);
    await show('memory');
    await page.waitForSelector('#memoryList .memory-origin');
    await check('memory', ['PERSONAL // REL.5 // 28/11/2026', 'GLOBAL // REL.9 // 20/11/2026', 'CHARACTER // REL.5 // 23/11/2026', 'FROM THE CHAT',
      'FROM THE ARCHIVED CHAT', 'FROM A DELETED CHAT', 'ADDED BY AN ADMIN', 'ADDED BY YOU'], [FACT, CHAT, 'Einstellungen', 'Hell plant ein Brettspiel.']);
    // A chat title stands in a <q>: English quotation marks on an English page.
    assert.deepEqual(await page.$$eval('#memoryList .memory-origin q', titles => titles.map(q => [q.textContent, q.hasAttribute('data-no-translate')])),
      [[CHAT, true], ['Einstellungen', true]], 'chat titles as written, in quotation marks of the page language');

    // --- Konto: the name, the username, the email and the plan --------------------------------------
    await show('konto');
    await page.waitForFunction(() => document.getElementById('acctPlan').textContent === 'Plus');
    await check('konto', ['ACCOUNT AND ACCESS', 'Name', 'Username', 'Email', 'Plan'], [NAME, '@hell', EMAIL]);
    await page.click('#acctPlanOpen');
    await settle();
    await check('konto', ['Your plan', 'YOUR PLAN (ADJUSTED)', 'Up to 1,000 messages a day',
      'All tools: web search, research in the browser, Python and image creation', 'Context window up to 64K',
      'Sent today: 3 of 1000 messages. The daily limit counts 24 hours from the first message.',
      'Off for everyone on this server right now: Python.',
      'As the owner you have no limits. You assign plans in Admin Core under Users.', 'Free', 'Go', 'Pro',
      'The owner or an admin assigns plans in Admin Core under Users. All plans are free.']);
    await page.click('#acctPlanBack');

    // --- System, Benachrichtigungen ------------------------------------------------------------------
    await show('system');
    await page.waitForFunction(() => /0\.8\.87/.test(document.getElementById('view-system').textContent));
    await settle();
    await check('system', ['OWNER ONLY', 'CoreAI Update', 'New version 0.8.87 available. Last checked: 08/12/26, 09:00.', 'CHECK NOW']);
    await show('benachrichtigungen');
    await page.waitForFunction(() => /Windows \/ Firefox/.test(document.getElementById('view-benachrichtigungen').textContent));
    await check('benachrichtigungen', ['Emails go to ' + EMAIL + '.', 'Windows / Firefox', 'since 01/11/2026', 'Remove push for Windows / Firefox',
      'SEND TEST', 'Responses', 'Security']);

    // --- Back to German --------------------------------------------------------------------------------
    await language('de');
    assert.equal(await page.evaluate(() => document.documentElement.lang), 'de', 'the page is German again');
    const german = await texts('benachrichtigungen');
    for (const text of ['Allgemein', 'Darstellung', 'Benachrichtigungen', 'E-Mails gehen an ' + EMAIL + '.', 'Push für Windows / Firefox entfernen']) {
      assert.ok(german.includes(text), 'German again: ' + text + '\n' + german.join('\n'));
    }
    await show('profil');
    const profileDe = await texts('profil');
    for (const text of ['Inhaber · dabei seit März 2026', '2,1 Mrd.', '4.321', 'Nachrichten insgesamt', '44 Bilder · 9 Dateien']) {
      assert.ok(profileDe.includes(text), 'German again: ' + text + '\n' + profileDe.join('\n'));
    }
    assert.equal(await page.$eval('#profileOverviewName', node => node.textContent), NAME, 'the name stays as written in German too');
    await show('memory');
    assert.ok((await written('memory')).includes(FACT), 'the fact stays as written in German too');
    await language('en');
    assert.equal(await page.$eval('#profileOverviewName', node => node.textContent), NAME, 'the name stays as written after switching back');
    assert.deepEqual(errors, [], 'no page errors');
  } finally {
    await browser.close();
  }
  console.log('CoreAI settings in English (part 1) in a browser: Allgemein, Darstellung, Profil, KI-Profil, Personalisierung, Wissen, Memory, '
    + 'Konto with its plan, System and Benachrichtigungen in English, German figures the English way, what people wrote kept, German again OK');
})().catch(error => { console.error('CoreAI settings in English (part 1) FAIL: ' + (error && error.stack || error)); process.exit(1); });
