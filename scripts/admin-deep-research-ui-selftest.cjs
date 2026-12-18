// CoreAI 0.9.15: Admin Core > Betrieb > Deep Research in a real browser (Playwright).
//   node scripts/admin-deep-research-ui-selftest.cjs
// Serves the dedicated /admin/ page with a stand-in for admin.php that keeps what is saved, with
// the settings, defaults and bounds of api/deep_research_settings.php, and checks: the defaults,
// a value from api/config.local.php locked and never sent, a role Core the worker ignores or
// Ollama does not have marked as such, saving sends exactly the unlocked fields with the CSRF
// header, a number out of bounds never leaves the page, the server's field errors under their
// fields, the MCP search needs an address and a tool, restoring the defaults asks first, Ollama
// not reachable, a load error, the card in English, an Admin never sees it, a phone without
// sideways scrolling. 0.9.16: the search and browser settings of a run (0 free fallbacks and 0
// browser pages are allowed, switches off are sent as false, a value out of bounds stays here).
const {chromium} = require('playwright');
const fs = require('node:fs');
const path = require('node:path');
const assert = require('node:assert/strict');
const root = path.resolve(__dirname, '..');
const types = {'.html': 'text/html', '.css': 'text/css', '.js': 'text/javascript', '.png': 'image/png', '.woff2': 'font/woff2'};
const shots = process.env.COREUI_SHOTS || '';
const K = name => 'STU_DEEP_RESEARCH_' + name;

// The card's settings, as api/deep_research_settings.php defines them.
const php = fs.readFileSync(path.join(root, 'api/deep_research_settings.php'), 'utf8');
const block = php.slice(php.indexOf('const COREUI_DEEP_RESEARCH_SETTINGS = ['), php.indexOf('\n];', php.indexOf('const COREUI_DEEP_RESEARCH_SETTINGS')));
const SPEC = {};
for (const m of block.matchAll(/'(STU_DEEP_RESEARCH_[A-Z_]+)' => \['type' => '(\w+)', 'default' => ([^,\]]+)(?:, 'min' => (\d+), 'max' => (\d+))?/g)) {
  const raw = m[3].trim();
  SPEC[m[1]] = {type: m[2], default: raw === 'true' ? true : raw === 'false' ? false : /^\d+$/.test(raw) ? Number(raw) : raw.replace(/^'|'$/g, '')};
  if (m[4]) Object.assign(SPEC[m[1]], {min: Number(m[4]), max: Number(m[5])});
}
assert.equal(Object.keys(SPEC).length, 25, 'the 25 settings are read from api/deep_research_settings.php');
const FIELDS = ['query', 'q', 'text', 'search_query'];
const local = name => /^[A-Za-z0-9][A-Za-z0-9._:/-]{0,159}$/.test(name) && !name.startsWith('extern:') && !/(?:^|[:._-])cloud(?:$|[:._-])/i.test(name);

function server(level, start) {
  const calls = [];
  const box = Object.assign({file: {}, saved: {}, updated_at: '', cores: ['gemma3:12b', 'qwen3:32b'], fail: 0}, start || {});
  const state = () => {
    const fields = {};
    for (const [key, spec] of Object.entries(SPEC)) {
      const locked = key in box.file;
      const value = locked ? box.file[key] : (key in box.saved ? box.saved[key] : spec.default);
      fields[key] = Object.assign({type: spec.type, value, default: spec.default, source: locked ? 'file' : key in box.saved ? 'saved' : 'default', locked},
        spec.type === 'int' ? {min: spec.min, max: spec.max} : {}, spec.type === 'field' ? {choices: FIELDS} : {},
        spec.type === 'core' ? {ignored: value !== '' && !local(String(value))} : {});
    }
    return {fields, cores: box.cores, updated_at: box.updated_at};
  };
  const ok = () => ({status: 200, json: {ok: true, deep_research: state(), csrf_token: 'tok-dr'}});
  const handle = (action, body) => {
    if (box.fail) return {status: box.fail, json: {ok: false, error: 'deep_research_failed', csrf_token: 'tok-dr'}};
    if (action === 'deep_research_settings') return ok();
    if (action === 'deep_research_reset') { box.saved = {}; box.updated_at = ''; return ok(); }
    if (action !== 'deep_research_save') return {status: 404, json: {ok: false, error: 'unknown_action'}};
    // The server's rules for the cases below (api/deep_research_settings.php checks all of them).
    const errors = {};
    const next = {};
    for (const [key, spec] of Object.entries(SPEC)) {
      if (key in box.file) continue;
      if (!(key in body.values)) { if (key in box.saved) next[key] = box.saved[key]; continue; }
      const value = body.values[key];
      if (spec.type === 'int' && (!Number.isInteger(value) || value < spec.min || value > spec.max)) { errors[key] = 'range'; continue; }
      if (spec.type === 'core' && value && value !== box.saved[key] && !(box.cores || []).includes(value)) { errors[key] = box.cores ? 'not_installed' : 'cores_unavailable'; continue; }
      if (spec.type === 'url' && value && /^https:\/\/(?:192\.168\.|10\.|127\.)/.test(value)) { errors[key] = 'private'; continue; }
      if (value !== spec.default) next[key] = value;
    }
    const used = key => key in box.file ? box.file[key] : next[key];
    if (used(K('MCP_ENABLED'))) for (const key of [K('MCP_URL'), K('MCP_READ_TOOL')]) if (!used(key) && !errors[key]) errors[key] = 'required';
    if (Object.keys(errors).length) return {status: 400, json: {ok: false, error: 'deep_research_invalid', fields: errors, csrf_token: 'tok-dr'}};
    box.saved = next;
    box.updated_at = Object.keys(next).length ? '2026-12-18T08:15:00Z' : '';
    return ok();
  };
  const api = {
    'auth.php': () => ({ok: true, user_id: 1, username: 'owner@coreai.test', display_name: 'Inhaber', permission_level: level, is_guest: false, csrf_token: 'tok', avatars: {}}),
    'profile.php': () => ({ok: true, csrf_token: 'tok', profile: {display_name: 'Inhaber', assistant_name: 'Mara', avatars: {}}}),
    'user_settings.php': () => ({ok: true, csrf_token: 'tok', default_model: 'ember-coreui:latest', default_label: 'TCI: Mara Normal',
      core_label: 'TCI: Mara Normal', permission_level: level, settings: {system_prompt: '', memory_enabled: true, thinking_enabled: true,
        memory_limit: 16, num_predict: 6500, temperature: 1, provider: 'local', model_override: '', num_ctx: null},
      limits: {system_prompt_chars: 6000, num_ctx_choices: [4096, 8192], num_ctx_available: true}, external: {enabled: false, configured: false}}),
    'knowledge.php': () => ({ok: true, csrf_token: 'tok', sources: [], totals: {sources: 0, chunks: 0, global_chunks: 0}}),
    'memories.php': () => ({ok: true, items: []}),
    'health.php': () => ({ok: true, version: '0.9.15', model: 'ember-coreui:latest', checks: {database: true, schema: true, ollama: true, storage: true}}),
    'account_security.php': () => ({ok: true, sessions: []}),
    'update.php': () => ({ok: true, running: false, state: 'idle', phase: '', version: '0.9.15'}),
  };
  const route = async r => {
    const req = r.request();
    const url = new URL(req.url());
    const rel = decodeURIComponent(url.pathname.replace(/^\//, ''));
    if (rel.startsWith('api/')) {
      const key = rel.slice(4);
      const action = url.searchParams.get('action');
      const body = req.method() === 'POST' ? JSON.parse(req.postData() || '{}') : null;
      if (key === 'admin.php' && /^deep_research_/.test(action || '')) {
        calls.push({action, method: req.method(), body, csrf: req.headers()['x-coreui-csrf'] || ''});
        if (level !== 0) return r.fulfill({status: 403, json: {ok: false, error: 'owner_only'}});
        const answer = handle(action, body || {});
        return r.fulfill({status: answer.status, json: answer.json});
      }
      if (key === 'admin.php' && /^(mail_|websearch_)/.test(action || '')) return r.fulfill({status: 403, json: {ok: false, error: 'owner_only'}});
      if (key === 'admin.php') return r.fulfill({json: {ok: true, csrf_token: 'tok', settings: {}, stats: {}, items: [], models: [], grants: {}, runs: [], run: null}});
      return r.fulfill({json: api[key] ? api[key](url) : {ok: true}});
    }
    const file = path.join(root, rel || 'index.html');
    if (!fs.existsSync(file)) return r.fulfill({status: 404, body: ''});
    return r.fulfill({contentType: types[path.extname(file)] || 'application/octet-stream', body: fs.readFileSync(file)});
  };
  return {calls, box, route};
}

async function open(browser, level, start, options) {
  const srv = server(level, start);
  const o = options || {};
  // A German browser in Berlin: the test reads the German texts and a fixed local time.
  const context = await browser.newContext({viewport: o.viewport || {width: 1440, height: 900}, locale: 'de-DE', timezoneId: 'Europe/Berlin'});
  if (o.lang) {
    await context.addInitScript(lang => {
      try { localStorage.setItem('emberCoreUI.preferences.v1', JSON.stringify({uiLanguage: lang})); } catch (e) { /* no storage */ }
    }, o.lang);
  }
  const page = await context.newPage();
  const errors = [];
  page.on('pageerror', error => errors.push(error.message));
  await page.route('http://coreui.test/**', route => srv.route(route));
  await page.goto('http://coreui.test/admin/index.html#admin-betrieb');
  return {page, srv, errors, context};
}

const sel = key => '#deepResearchForm [data-setting="' + K(key) + '"]';
const text = (page, s) => page.textContent(s).then(t => t.replace(/\s+/g, ' ').trim());
async function waitText(page, s, pattern) {
  await page.waitForFunction(([q, p]) => { const el = document.querySelector(q); return !!el && new RegExp(p).test(el.textContent); }, [s, pattern.source]);
  return text(page, s);
}
const noteOf = (page, key, kind) => page.$eval(sel(key), (el, k) => {
  const n = (el.closest('label') || el.parentNode).querySelector('.deep-research-' + k);
  return n ? n.textContent : '';
}, kind);
const options = (page, key) => page.$$eval(sel(key) + ' option', l => l.map(o => [o.value, o.textContent]));
async function setSwitch(page, key, on) {
  if (await page.isChecked(sel(key)) !== on) await page.click(sel(key) + ' ~ i');
  assert.equal(await page.isChecked(sel(key)), on);
}

(async () => {
  const browser = await chromium.launch({headless: true, executablePath: process.env.PW_CHROMIUM_PATH || undefined, args: ['--no-sandbox']});
  try {
    // The Inhaber, nothing saved: the defaults, the installed local Cores.
    let {page, srv, errors, context} = await open(browser, 0);
    await page.waitForSelector('#deepResearchCard:not([hidden])');
    assert.equal(await waitText(page, '#deepResearchStatus', /Standardwerte/), 'Alle Werte sind Standardwerte.');
    assert.equal(await text(page, '#adminDeepResearchTitle'), 'Deep Research');
    assert.match(await text(page, '#deepResearchCard .cfg-card-note'), /Jeder Lauf, der danach startet, nutzt die gespeicherten Werte; ein laufender behält seine\./);
    assert.equal(await page.inputValue(sel('MAX_MINUTES')), '30');
    assert.equal(await page.getAttribute(sel('MAX_MINUTES'), 'max'), '120');
    assert.equal(await page.inputValue(sel('REPORT_CHARS')), '14000');
    assert.equal(await page.isChecked(sel('HYBRID')), true);
    assert.equal(await page.isChecked(sel('PYTHON_ENABLED')), true);
    assert.equal(await page.isChecked(sel('MCP_ENABLED')), false);
    assert.equal(await page.inputValue(sel('MCP_QUERY_FIELD')), 'query');
    // 0.9.16: the search and the browser of a run.
    assert.equal(await page.inputValue(sel('RESULTS_PER_QUERY')), '10');
    assert.equal(await page.inputValue(sel('FREE_FALLBACKS')), '6');
    assert.equal(await page.getAttribute(sel('FREE_FALLBACKS'), 'min'), '0');
    assert.equal(await page.getAttribute(sel('FREE_FALLBACKS'), 'max'), '50');
    assert.equal(await page.isChecked(sel('BACKUP_SEARCH')), true);
    assert.equal(await page.inputValue(sel('BACKUP_SEARCHES')), '4');
    assert.equal(await page.inputValue(sel('BROWSER_PAGES_PER_STEP')), '2');
    assert.equal(await page.isChecked(sel('VISUAL_ENABLED')), true);
    assert.equal(await page.inputValue(sel('BROWSER_ACTIONS')), '2');
    assert.equal(await page.getAttribute(sel('BROWSER_ACTIONS'), 'max'), '4');
    assert.deepEqual(await page.$$eval('#deepResearchForm .deep-research-group', l => l.map(h => h.textContent)),
      ['Grenzen eines Laufs', 'Suche', 'Browser', 'Lead/Worker-Modus', 'Rollen-Cores', 'Python-Auswertung', 'MCP-Suche']);
    assert.deepEqual(await options(page, 'LEAD_MODEL'), [['', 'Core des Laufs'], ['gemma3:12b', 'gemma3:12b'], ['qwen3:32b', 'qwen3:32b']]);
    assert.equal(await page.inputValue(sel('LEAD_MODEL')), '');
    assert.equal(await page.isDisabled('#deepResearchReset'), true, 'nothing saved: nothing to restore');
    assert.equal(await page.$$eval('#deepResearchForm [disabled]', l => l.length), 1, 'only the restore button is off');
    assert.equal(srv.calls[0].action, 'deep_research_settings');
    assert.equal(srv.calls[0].method, 'GET');

    // A number out of bounds or empty never leaves the page.
    await page.fill(sel('PAGES_PER_STEP'), '11');
    await page.fill(sel('IO_WORKERS'), '');
    await page.fill(sel('BROWSER_ACTIONS'), '5');
    let before = srv.calls.length;
    await page.click('#deepResearchSave');
    assert.equal(await text(page, '#deepResearchHint'), 'Bitte die markierten Felder prüfen.');
    assert.equal(srv.calls.length, before, 'no request for a value out of bounds');
    assert.equal(await page.getAttribute(sel('PAGES_PER_STEP'), 'aria-invalid'), 'true');
    assert.equal(await noteOf(page, 'PAGES_PER_STEP', 'error'), 'Liegt außerhalb des erlaubten Bereichs.');
    assert.equal(await noteOf(page, 'IO_WORKERS', 'error'), 'Ungültiger Wert.');
    assert.equal(await noteOf(page, 'BROWSER_ACTIONS', 'error'), 'Liegt außerhalb des erlaubten Bereichs.');
    assert.equal(await page.evaluate(() => document.activeElement.getAttribute('data-setting')), K('PAGES_PER_STEP'), 'the first marked field has the focus');

    // Saving sends every unlocked field, with the CSRF token of admin.php.
    await page.fill(sel('PAGES_PER_STEP'), '7');
    await page.fill(sel('IO_WORKERS'), '3');
    await page.fill(sel('BROWSER_ACTIONS'), '3');
    await page.fill(sel('FREE_FALLBACKS'), '0');
    await page.selectOption(sel('LEAD_MODEL'), 'qwen3:32b');
    await setSwitch(page, 'HYBRID', false);
    await setSwitch(page, 'BACKUP_SEARCH', false);
    await setSwitch(page, 'VISUAL_ENABLED', false);
    await page.click('#deepResearchSave');
    assert.equal(await waitText(page, '#deepResearchHint', /^Gespeichert/), 'Gespeichert. Jeder Lauf, der jetzt startet, nutzt diese Werte.');
    let post = srv.calls.filter(c => c.action === 'deep_research_save').pop();
    assert.equal(post.csrf, 'tok-dr');
    assert.deepEqual(Object.keys(post.body), ['values']);
    assert.deepEqual(post.body.values, {
      [K('MAX_MINUTES')]: 30, [K('QUERIES_PER_STEP')]: 4, [K('PAGES_PER_STEP')]: 7, [K('CORE_TIMEOUT')]: 420, [K('REPORT_CHARS')]: 14000,
      [K('HYBRID')]: false, [K('IO_WORKERS')]: 3, [K('DEPTH_ROUNDS')]: 2, [K('EXTRA_WORKERS')]: 2, [K('LEAD_MODEL')]: 'qwen3:32b',
      [K('WORKER_MODEL')]: '', [K('CITATION_MODEL')]: '', [K('PYTHON_ENABLED')]: true, [K('PYTHON_WAIT')]: 35,
      [K('MCP_ENABLED')]: false, [K('MCP_URL')]: '', [K('MCP_READ_TOOL')]: '', [K('MCP_QUERY_FIELD')]: 'query',
      [K('RESULTS_PER_QUERY')]: 10, [K('FREE_FALLBACKS')]: 0, [K('BACKUP_SEARCH')]: false, [K('BACKUP_SEARCHES')]: 4,
      [K('BROWSER_PAGES_PER_STEP')]: 2, [K('VISUAL_ENABLED')]: false, [K('BROWSER_ACTIONS')]: 3});
    assert.deepEqual(srv.box.saved, {[K('PAGES_PER_STEP')]: 7, [K('HYBRID')]: false, [K('LEAD_MODEL')]: 'qwen3:32b',
      [K('FREE_FALLBACKS')]: 0, [K('BACKUP_SEARCH')]: false, [K('VISUAL_ENABLED')]: false, [K('BROWSER_ACTIONS')]: 3});
    assert.equal(await page.inputValue(sel('FREE_FALLBACKS')), '0', 'a saved 0 is shown as 0');
    assert.equal(await page.isChecked(sel('VISUAL_ENABLED')), false);
    assert.equal(await text(page, '#deepResearchStatus'), 'Eigene Werte gespeichert am 18.12.2026, 09:15 Uhr.');
    assert.equal(await page.isDisabled('#deepResearchReset'), false);
    assert.equal(await page.getAttribute(sel('PAGES_PER_STEP'), 'aria-invalid'), null, 'the marks are gone');

    // The MCP search switched on needs an address and a tool; the server's errors stand under their fields.
    await setSwitch(page, 'MCP_ENABLED', true);
    await page.click('#deepResearchSave');
    assert.equal(await waitText(page, '#deepResearchHint', /markierten/), 'Bitte die markierten Felder prüfen.');
    assert.equal(await page.getAttribute('#deepResearchHint', 'data-state'), 'error');
    assert.equal(await noteOf(page, 'MCP_URL', 'error'), 'Für die MCP-Suche nötig.');
    assert.equal(await noteOf(page, 'MCP_READ_TOOL', 'error'), 'Für die MCP-Suche nötig.');
    assert.equal(await page.evaluate(() => document.activeElement.getAttribute('data-setting')), K('MCP_URL'));
    assert.equal(srv.calls.filter(c => c.action === 'deep_research_save').pop().csrf, 'tok-dr', 'a refusal keeps the token');
    await page.fill(sel('MCP_URL'), 'https://192.168.1.2/mcp');
    await page.fill(sel('MCP_READ_TOOL'), 'search_web');
    await page.click('#deepResearchSave');
    await page.waitForFunction(k => /Netz dieser Installation/.test((document.querySelector('[data-setting="' + k + '"]').closest('label').querySelector('.deep-research-error') || {}).textContent || ''), K('MCP_URL'));
    assert.equal(await noteOf(page, 'MCP_URL', 'error'),
      'Diese Adresse liegt im Netz dieser Installation; der Worker lehnt sie ab, solange STU_EMBER_BROWSE_ALLOW_PRIVATE aus ist.');
    assert.equal(await noteOf(page, 'MCP_READ_TOOL', 'error'), '', 'a fixed field loses its note');
    await page.fill(sel('MCP_URL'), 'https://mcp.example.com/mcp');
    await page.selectOption(sel('MCP_QUERY_FIELD'), 'q');
    await page.click('#deepResearchSave');
    await waitText(page, '#deepResearchHint', /^Gespeichert/);
    assert.equal(srv.box.saved[K('MCP_URL')], 'https://mcp.example.com/mcp');
    assert.equal(srv.box.saved[K('MCP_QUERY_FIELD')], 'q');
    if (shots) await page.locator('#deepResearchCard').screenshot({path: path.join(shots, 'admin-deep-research-saved.png')});

    // Restoring the defaults asks first; cancelling sends nothing.
    before = srv.calls.length;
    page.once('dialog', d => d.dismiss());
    await page.click('#deepResearchReset');
    await page.waitForTimeout(100);
    assert.equal(srv.calls.length, before, 'cancelled: nothing sent');
    page.once('dialog', d => {
      assert.equal(d.message(), 'Alle hier gespeicherten Werte auf den Standard zurücksetzen? Werte aus api/config.local.php bleiben.');
      d.accept();
    });
    await page.click('#deepResearchReset');
    assert.equal(await waitText(page, '#deepResearchHint', /^Auf den Standard/), 'Auf den Standard zurückgesetzt.');
    post = srv.calls.filter(c => c.action === 'deep_research_reset').pop();
    assert.equal(post.csrf, 'tok-dr');
    assert.deepEqual(post.body, {});
    assert.equal(await text(page, '#deepResearchStatus'), 'Alle Werte sind Standardwerte.');
    assert.equal(await page.isDisabled('#deepResearchReset'), true);
    assert.equal(await page.inputValue(sel('PAGES_PER_STEP')), '4');
    assert.equal(await page.inputValue(sel('LEAD_MODEL')), '');
    assert.equal(await page.inputValue(sel('FREE_FALLBACKS')), '6');
    assert.equal(await page.isChecked(sel('BACKUP_SEARCH')), true);
    assert.equal(await page.isChecked(sel('VISUAL_ENABLED')), true);
    const sizes = await page.$$eval('#deepResearchCard *', l => l.filter(n => n.offsetParent && n.textContent.trim())
      .map(n => parseFloat(getComputedStyle(n).fontSize)));
    assert.ok(Math.min(...sizes) >= 11, 'no text below 11px');
    assert.deepEqual(errors, [], 'no page errors');
    await context.close();

    // Values from api/config.local.php are locked and never sent; Cores the worker ignores or Ollama lacks are marked.
    ({page, srv, errors, context} = await open(browser, 0, {
      file: {[K('MAX_MINUTES')]: 60, [K('LEAD_MODEL')]: 'qwen3-coder:480b-cloud', [K('MCP_ENABLED')]: true, [K('MCP_URL')]: 'https://mcp.example.com/mcp'},
      saved: {[K('WORKER_MODEL')]: 'old:1b', [K('MCP_READ_TOOL')]: 'search_web'}, updated_at: '2026-12-18T08:15:00Z'}));
    assert.equal(await waitText(page, '#deepResearchStatus', /gesperrt/),
      'Eigene Werte gespeichert am 18.12.2026, 09:15 Uhr. Werte aus api/config.local.php sind gesperrt.');
    assert.equal(await page.isDisabled(sel('MAX_MINUTES')), true);
    assert.equal(await page.inputValue(sel('MAX_MINUTES')), '60');
    assert.equal(await noteOf(page, 'MAX_MINUTES', 'lock'), 'Festgelegt in api/config.local.php; ändern nur dort.');
    assert.equal(await noteOf(page, 'QUERIES_PER_STEP', 'lock'), '');
    assert.equal(await page.isDisabled(sel('LEAD_MODEL')), true);
    assert.deepEqual((await options(page, 'LEAD_MODEL')).pop(), ['qwen3-coder:480b-cloud', 'qwen3-coder:480b-cloud (übergangen)']);
    assert.equal(await page.inputValue(sel('LEAD_MODEL')), 'qwen3-coder:480b-cloud');
    assert.equal(await noteOf(page, 'LEAD_MODEL', 'state'),
      'Diesen Core übergeht der Worker (Cloud-Core, extern: oder ungültiger Name); es antwortet der Core des Laufs.');
    assert.deepEqual((await options(page, 'WORKER_MODEL')).pop(), ['old:1b', 'old:1b (nicht installiert)']);
    assert.equal(await page.inputValue(sel('WORKER_MODEL')), 'old:1b');
    assert.equal(await noteOf(page, 'WORKER_MODEL', 'state'), 'In Ollama nicht installiert; bis dahin antwortet der Core des Laufs.');
    assert.equal(await page.isChecked(sel('MCP_ENABLED')), true);
    assert.equal(await page.isDisabled(sel('MCP_ENABLED')), true);
    await page.fill(sel('DEPTH_ROUNDS'), '4');
    await page.click('#deepResearchSave');
    await waitText(page, '#deepResearchHint', /^Gespeichert/);
    post = srv.calls.filter(c => c.action === 'deep_research_save').pop();
    for (const key of ['MAX_MINUTES', 'LEAD_MODEL', 'MCP_ENABLED', 'MCP_URL']) assert.equal(K(key) in post.body.values, false, key + ' is never sent');
    assert.equal(Object.keys(post.body.values).length, 21);
    assert.equal(post.body.values[K('WORKER_MODEL')], 'old:1b', 'a saved Core Ollama lacks keeps its place');
    assert.equal(post.body.values[K('DEPTH_ROUNDS')], 4);
    assert.deepEqual(srv.box.saved, {[K('DEPTH_ROUNDS')]: 4, [K('WORKER_MODEL')]: 'old:1b', [K('MCP_READ_TOOL')]: 'search_web'});
    assert.deepEqual(errors, []);
    await context.close();

    // Ollama not reachable: the saved Core stays, the card says why nothing new can be chosen.
    ({page, srv, errors, context} = await open(browser, 0, {cores: null, saved: {[K('CITATION_MODEL')]: 'gemma3:12b'}, updated_at: '2026-12-18T08:15:00Z'}));
    assert.equal(await waitText(page, '#deepResearchStatus', /Ollama/), 'Eigene Werte gespeichert am 18.12.2026, 09:15 Uhr. Die installierten Cores '
      + 'ließen sich nicht laden (Ollama nicht erreichbar). Gespeicherte Rollen-Cores bleiben; eine neue Wahl geht erst wieder mit Ollama.');
    assert.equal(await page.getAttribute('#deepResearchStatus', 'data-state'), 'warn');
    assert.deepEqual(await options(page, 'CITATION_MODEL'), [['', 'Core des Laufs'], ['gemma3:12b', 'gemma3:12b']]);
    assert.deepEqual(await options(page, 'LEAD_MODEL'), [['', 'Core des Laufs']]);
    assert.equal(await noteOf(page, 'CITATION_MODEL', 'state'), '', 'unknown, not called missing');
    assert.deepEqual(errors, []);
    await context.close();

    // A load error is named on the card.
    ({page, srv, errors, context} = await open(browser, 0, {fail: 500}));
    assert.equal(await waitText(page, '#deepResearchStatus', /Fehlerprotokoll/), 'Deep Research: Das hat nicht geklappt. Details stehen im Fehlerprotokoll.');
    assert.equal(await page.isVisible('#deepResearchCard'), true);
    assert.deepEqual(errors, []);
    await context.close();

    // The card in English.
    ({page, srv, errors, context} = await open(browser, 0, {file: {[K('PYTHON_WAIT')]: 50}, saved: {[K('WORKER_MODEL')]: 'old:1b'},
      updated_at: '2026-12-18T08:15:00Z'}, {lang: 'en'}));
    assert.equal(await waitText(page, '#deepResearchStatus', /locked/), 'Own values saved on 18/12/2026, 09:15. Values from api/config.local.php are locked.');
    assert.equal(await text(page, '#deepResearchReset'), 'RESTORE DEFAULTS');
    assert.equal(await text(page, '#deepResearchSave'), 'SAVE');
    assert.equal((await options(page, 'LEAD_MODEL'))[0][1], "The run's own Core");
    assert.deepEqual((await options(page, 'WORKER_MODEL')).pop(), ['old:1b', 'old:1b (not installed)']);
    assert.equal(await noteOf(page, 'PYTHON_WAIT', 'lock'), 'Set in api/config.local.php; change it only there.');
    assert.equal(await noteOf(page, 'WORKER_MODEL', 'state'), "Not installed in Ollama; until it is, the run's own Core answers.");
    assert.deepEqual(await page.$$eval('#deepResearchForm .deep-research-group', l => l.map(h => h.textContent)),
      ['Limits of a run', 'Search', 'Browser', 'Lead/Worker mode', 'Role Cores', 'Python analysis', 'MCP search']);
    assert.equal(await page.$eval(sel('BACKUP_SEARCH'), el => el.closest('label').querySelector('strong').textContent), 'BACKUP SEARCH VIA DUCKDUCKGO');
    assert.equal(await page.$eval(sel('FREE_FALLBACKS'), el => el.closest('label').querySelector('small').textContent),
      'How often a run may ask Tavily or Ollama web search when SearXNG finds nothing or cannot be reached; only services switched on '
      + 'under Free fallback search. 0 turns them off for Deep Research. 0 to 50, default 6.');
    const english = await text(page, '#deepResearchCard');
    assert.doesNotMatch(english, /\b(Laufzeit|Lauf|Seiten|Schritt|Suchen|Suche|Treffer|Ersatzsuchen?|Ausweichsuche|Bildauswertung|Browserseiten?|gesperrt|gespeichert|Standard|Uhr|Werkzeug|Feld)\b/,
      'no German left: ' + english);
    await page.fill(sel('REPORT_CHARS'), '40000');
    await page.click('#deepResearchSave');
    assert.equal(await text(page, '#deepResearchHint'), 'Please check the marked fields.');
    assert.equal(await noteOf(page, 'REPORT_CHARS', 'error'), 'Outside the permitted range.');
    assert.deepEqual(errors, []);
    await context.close();

    // An Admin: Betrieb yes, the Deep Research card never.
    ({page, srv, errors, context} = await open(browser, 1));
    await page.waitForSelector('#view-admin-betrieb:not([hidden])');
    for (let i = 0; i < 40 && !srv.calls.some(c => c.action === 'deep_research_settings'); i++) await page.waitForTimeout(50);
    await page.waitForTimeout(150);
    assert.equal(srv.calls.filter(c => c.action === 'deep_research_settings').length, 1, 'asked once');
    assert.equal(await page.isVisible('#deepResearchCard'), false, 'hidden for an Admin');
    assert.deepEqual(errors, []);
    await context.close();

    // A phone: everything fits.
    ({page, srv, errors, context} = await open(browser, 0, {}, {viewport: {width: 390, height: 844}}));
    await waitText(page, '#deepResearchStatus', /Standardwerte/);
    await page.locator('#deepResearchCard').scrollIntoViewIfNeeded();
    assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth), 'no sideways scrolling');
    const card = await page.locator('#deepResearchCard').boundingBox();
    assert.ok(card.x >= 0 && card.x + card.width <= 390, 'card inside the screen');
    for (const key of ['MCP_URL', 'LEAD_MODEL', 'MAX_MINUTES', 'FREE_FALLBACKS', 'BROWSER_ACTIONS']) {
      const field = await page.locator(sel(key)).boundingBox();
      assert.ok(field.width >= 200 && field.x >= 0 && field.x + field.width <= 390, key + ' fits and is wide enough: ' + JSON.stringify(field));
    }
    if (shots) await page.locator('#deepResearchCard').screenshot({path: path.join(shots, 'admin-deep-research-phone.png')});
    assert.deepEqual(errors, []);
    await context.close();

    console.log('CoreAI Admin Core Deep Research UI 0.9.16: defaults, search and browser settings, file values locked and never sent, ignored and missing role Cores marked, '
      + 'exact save with CSRF, bounds checked before sending, field errors, MCP needs address and tool, restore asks first, Ollama not '
      + 'reachable, load error, English, hidden for Admins, phone OK');
  } finally {
    await browser.close();
  }
})().catch(error => { console.error(error); process.exit(1); });
