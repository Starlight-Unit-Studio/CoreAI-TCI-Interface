// CoreAI 0.9.17: Admin Core > Betrieb > Browser-Aufgaben in a real browser (Playwright).
//   node scripts/admin-browser-task-ui-selftest.cjs
// Serves the dedicated /admin/ page with a stand-in for admin.php that keeps what is saved, with the
// settings, defaults and bounds of api/browser_task_settings.php, and checks: the defaults, a value
// from api/config.local.php locked and never sent, saving sends exactly the unlocked fields with the
// CSRF header, a number out of bounds never leaves the page, the server's field errors under their
// fields, restoring the defaults asks first, a load error, the card in English, an Admin never sees
// it, a phone without sideways scrolling, and the Deep Research card next to it keeps working.
const {chromium} = require('playwright');
const fs = require('node:fs');
const path = require('node:path');
const assert = require('node:assert/strict');
const root = path.resolve(__dirname, '..');
const types = {'.html': 'text/html', '.css': 'text/css', '.js': 'text/javascript', '.png': 'image/png', '.woff2': 'font/woff2'};
const shots = process.env.COREUI_SHOTS || '';
const T = 'STU_EMBER_BROWSE_TAKEOVER_TIMEOUT';
const A = 'STU_EMBER_BROWSE_TAKEOVER_TOTAL';

// The card's settings, as api/browser_task_settings.php defines them.
const php = fs.readFileSync(path.join(root, 'api/browser_task_settings.php'), 'utf8');
const block = php.slice(php.indexOf('const COREUI_BROWSER_TASK_SETTINGS = ['), php.indexOf('\n];', php.indexOf('const COREUI_BROWSER_TASK_SETTINGS')));
const SPEC = {};
for (const m of block.matchAll(/'(STU_EMBER_BROWSE_[A-Z_]+)' => \['type' => 'int', 'default' => (\d+), 'min' => (\d+), 'max' => (\d+)\]/g)) {
  SPEC[m[1]] = {default: Number(m[2]), min: Number(m[3]), max: Number(m[4])};
}
assert.deepEqual(SPEC, {[T]: {default: 600, min: 10, max: 900}, [A]: {default: 900, min: 10, max: 1500}},
  'the two waiting times are read from api/browser_task_settings.php');

function server(level, start) {
  const calls = [];
  const box = Object.assign({file: {}, saved: {}, updated_at: '', fail: 0, refuse: null}, start || {});
  const state = () => {
    const fields = {};
    for (const [key, spec] of Object.entries(SPEC)) {
      const locked = key in box.file;
      fields[key] = {type: 'int', value: locked ? box.file[key] : (key in box.saved ? box.saved[key] : spec.default), default: spec.default,
        source: locked ? 'file' : key in box.saved ? 'saved' : 'default', locked, min: spec.min, max: spec.max};
    }
    return {fields, updated_at: box.updated_at};
  };
  const ok = () => ({status: 200, json: {ok: true, browser_tasks: state(), csrf_token: 'tok-bt'}});
  const handle = (action, body) => {
    if (box.fail) return {status: box.fail, json: {ok: false, error: 'browser_task_failed', csrf_token: 'tok-bt'}};
    if (action === 'browser_task_settings') return ok();
    if (action === 'browser_task_reset') { box.saved = {}; box.updated_at = ''; return ok(); }
    if (action !== 'browser_task_save') return {status: 404, json: {ok: false, error: 'unknown_action'}};
    // The server's rules (api/browser_task_settings.php checks all of them); box.refuse stands for a refusal of its own.
    if (box.refuse) return {status: 400, json: {ok: false, error: 'browser_task_invalid', fields: box.refuse, csrf_token: 'tok-bt'}};
    const errors = {};
    const next = {};
    for (const [key, spec] of Object.entries(SPEC)) {
      if (key in box.file) continue;
      if (!(key in body.values)) { if (key in box.saved) next[key] = box.saved[key]; continue; }
      const value = body.values[key];
      if (!Number.isInteger(value) || value < spec.min || value > spec.max) { errors[key] = 'range'; continue; }
      if (value !== spec.default) next[key] = value;
    }
    if (Object.keys(errors).length) return {status: 400, json: {ok: false, error: 'browser_task_invalid', fields: errors, csrf_token: 'tok-bt'}};
    box.saved = next;
    box.updated_at = Object.keys(next).length ? '2026-12-18T10:30:00Z' : '';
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
    'health.php': () => ({ok: true, version: '0.9.17', model: 'ember-coreui:latest', checks: {database: true, schema: true, ollama: true, storage: true}}),
    'account_security.php': () => ({ok: true, sessions: []}),
    'update.php': () => ({ok: true, running: false, state: 'idle', phase: '', version: '0.9.17'}),
  };
  const route = async r => {
    const req = r.request();
    const url = new URL(req.url());
    const rel = decodeURIComponent(url.pathname.replace(/^\//, ''));
    if (rel.startsWith('api/')) {
      const key = rel.slice(4);
      const action = url.searchParams.get('action');
      const body = req.method() === 'POST' ? JSON.parse(req.postData() || '{}') : null;
      if (key === 'admin.php' && /^browser_task_/.test(action || '')) {
        calls.push({action, method: req.method(), body, csrf: req.headers()['x-coreui-csrf'] || ''});
        if (level !== 0) return r.fulfill({status: 403, json: {ok: false, error: 'owner_only'}});
        const answer = handle(action, body || {});
        return r.fulfill({status: answer.status, json: answer.json});
      }
      if (key === 'admin.php' && action === 'deep_research_settings') {
        calls.push({action, method: req.method(), body, csrf: ''});
        return r.fulfill({status: level === 0 ? 500 : 403, json: {ok: false, error: level === 0 ? 'deep_research_failed' : 'owner_only'}});
      }
      if (key === 'admin.php' && /^(mail_|websearch_)/.test(action || '')) return r.fulfill({status: 403, json: {ok: false, error: 'owner_only'}});
      // The owner's appearance card asks too; without its answer js/admin.js shows an error over the page.
      if (key === 'admin.php' && action === 'appearance') return r.fulfill({json: {ok: true, csrf_token: 'tok', appearance: {login_layout: 'stage', welcome_greeting: ''}}});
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

const sel = key => '#browserTaskForm [data-setting="' + key + '"]';
const text = (page, s) => page.textContent(s).then(t => t.replace(/\s+/g, ' ').trim());
async function waitText(page, s, pattern) {
  await page.waitForFunction(([q, p]) => { const el = document.querySelector(q); return !!el && new RegExp(p).test(el.textContent); }, [s, pattern.source]);
  return text(page, s);
}
const noteOf = (page, key, kind) => page.$eval(sel(key), (el, k) => {
  const n = (el.closest('label') || el.parentNode).querySelector('.deep-research-' + k);
  return n ? n.textContent : '';
}, kind);
const posts = srv => srv.calls.filter(c => c.action === 'browser_task_save');

(async () => {
  const browser = await chromium.launch({headless: true, executablePath: process.env.PW_CHROMIUM_PATH || undefined, args: ['--no-sandbox']});
  try {
    // The Inhaber, nothing saved: the defaults and the bounds of the worker.
    let {page, srv, errors, context} = await open(browser, 0);
    await page.waitForSelector('#browserTaskCard:not([hidden])');
    assert.equal(await waitText(page, '#browserTaskStatus', /Standardwerte/), 'Alle Werte sind Standardwerte.');
    assert.equal(await text(page, '#adminBrowserTaskTitle'), 'Browser-Aufgaben');
    assert.match(await text(page, '#browserTaskCard .cfg-card-note'), /Deep Research wartet nie auf die Person\. Jeder Auftrag, der danach startet, nutzt die gespeicherten Werte; ein laufender behält seine\./);
    assert.equal(await page.inputValue(sel(T)), '600');
    assert.equal(await page.inputValue(sel(A)), '900');
    assert.deepEqual([await page.getAttribute(sel(T), 'min'), await page.getAttribute(sel(T), 'max')], ['10', '900']);
    assert.deepEqual([await page.getAttribute(sel(A), 'min'), await page.getAttribute(sel(A), 'max')], ['10', '1500']);
    assert.equal(await page.isDisabled('#browserTaskReset'), true, 'nothing saved: nothing to restore');
    assert.equal(await page.$$eval('#browserTaskForm [disabled]', l => l.length), 1, 'only the restore button is off');
    assert.deepEqual(srv.calls.filter(c => c.action.startsWith('browser_task_')).map(c => [c.action, c.method]), [['browser_task_settings', 'GET']]);
    // The Deep Research card next to it still loads on its own (here with an error) and does not get in the way.
    assert.equal(await waitText(page, '#deepResearchStatus', /Fehlerprotokoll/), 'Deep Research: Das hat nicht geklappt. Details stehen im Fehlerprotokoll.');
    assert.equal(await page.$$eval('#deepResearchCard [data-setting^="STU_EMBER_BROWSE_"]', l => l.length), 0, 'the waiting times are not in the Deep Research card');

    // A number out of bounds or empty never leaves the page.
    await page.fill(sel(T), '9');
    await page.fill(sel(A), '');
    let before = srv.calls.length;
    await page.click('#browserTaskSave');
    assert.equal(await text(page, '#browserTaskHint'), 'Bitte die markierten Felder prüfen.');
    assert.equal(srv.calls.length, before, 'no request for a value out of bounds');
    assert.equal(await page.getAttribute(sel(T), 'aria-invalid'), 'true');
    assert.equal(await noteOf(page, T, 'error'), 'Liegt außerhalb des erlaubten Bereichs.');
    assert.equal(await noteOf(page, A, 'error'), 'Ungültiger Wert.');
    assert.equal(await page.evaluate(() => document.activeElement.getAttribute('data-setting')), T, 'the first marked field has the focus');
    await page.fill(sel(A), '1501');
    await page.fill(sel(T), '10');
    await page.click('#browserTaskSave');
    assert.equal(await noteOf(page, A, 'error'), 'Liegt außerhalb des erlaubten Bereichs.');
    assert.equal(await noteOf(page, T, 'error'), '', 'the lowest pause is allowed');
    assert.equal(srv.calls.length, before, 'still no request');

    // Saving sends both fields as whole numbers, with the CSRF token of admin.php.
    await page.fill(sel(T), '120');
    await page.fill(sel(A), '1500');
    await page.click('#browserTaskSave');
    assert.equal(await waitText(page, '#browserTaskHint', /Gespeichert/), 'Gespeichert. Jeder Auftrag, der jetzt startet, nutzt diese Werte.');
    let post = posts(srv).pop();
    assert.equal(post.method, 'POST');
    assert.equal(post.csrf, 'tok-bt', 'the token from the card\'s own answer');
    assert.deepEqual(post.body, {values: {[T]: 120, [A]: 1500}});
    assert.deepEqual(srv.box.saved, {[T]: 120, [A]: 1500});
    assert.equal(await text(page, '#browserTaskStatus'), 'Eigene Werte gespeichert am 18.12.2026, 11:30 Uhr.');
    assert.equal(await page.isDisabled('#browserTaskReset'), false, 'something saved: it can be restored');
    assert.equal(await noteOf(page, T, 'error'), '');
    assert.equal(await page.getAttribute(sel(T), 'aria-invalid'), null);

    // The server's own refusal is shown under its field and keeps the token.
    srv.box.refuse = {[A]: 'range'};
    await page.fill(sel(A), '1400');
    await page.click('#browserTaskSave');
    assert.equal(await waitText(page, '#browserTaskHint', /markierten/), 'Bitte die markierten Felder prüfen.');
    assert.equal(await noteOf(page, A, 'error'), 'Liegt außerhalb des erlaubten Bereichs.');
    assert.equal(posts(srv).pop().csrf, 'tok-bt', 'a refusal keeps the token');
    srv.box.refuse = null;

    // Restoring the defaults asks first; no means nothing happens.
    let asked = [];
    page.once('dialog', dialog => { asked.push(dialog.message()); dialog.dismiss(); });
    before = srv.calls.length;
    await page.click('#browserTaskReset');
    await page.waitForTimeout(100);
    assert.deepEqual(asked, ['Beide Wartezeiten auf den Standard zurücksetzen? Werte aus api/config.local.php bleiben.']);
    assert.equal(srv.calls.length, before, 'no means no request');
    page.once('dialog', dialog => dialog.accept());
    await page.click('#browserTaskReset');
    assert.equal(await waitText(page, '#browserTaskHint', /Standard zurückgesetzt/), 'Auf den Standard zurückgesetzt.');
    assert.equal(srv.calls.pop().action, 'browser_task_reset');
    assert.deepEqual(srv.box.saved, {});
    assert.equal(await page.inputValue(sel(A)), '900');
    assert.equal(await text(page, '#browserTaskStatus'), 'Alle Werte sind Standardwerte.');
    assert.equal(await page.isDisabled('#browserTaskReset'), true);
    assert.deepEqual(errors, []);
    await context.close();

    // A value from api/config.local.php: shown locked and never sent.
    ({page, srv, errors, context} = await open(browser, 0, {file: {[T]: 300}, saved: {[A]: 1200}, updated_at: '2026-12-18T08:15:00Z'}));
    assert.equal(await waitText(page, '#browserTaskStatus', /gesperrt/), 'Eigene Werte gespeichert am 18.12.2026, 09:15 Uhr. Werte aus api/config.local.php sind gesperrt.');
    assert.equal(await page.inputValue(sel(T)), '300');
    assert.equal(await page.isDisabled(sel(T)), true);
    assert.equal(await noteOf(page, T, 'lock'), 'Festgelegt in api/config.local.php; ändern nur dort.');
    assert.equal(await noteOf(page, A, 'lock'), '');
    assert.equal(await page.inputValue(sel(A)), '1200');
    await page.fill(sel(A), '1000');
    await page.click('#browserTaskSave');
    await waitText(page, '#browserTaskHint', /Gespeichert/);
    assert.deepEqual(posts(srv).pop().body, {values: {[A]: 1000}}, 'the locked field is never sent');
    assert.deepEqual(srv.box.saved, {[A]: 1000});
    assert.deepEqual(errors, []);
    await context.close();

    // A load error is named on the card.
    ({page, srv, errors, context} = await open(browser, 0, {fail: 500}));
    assert.equal(await waitText(page, '#browserTaskStatus', /Fehlerprotokoll/), 'Browser-Aufgaben: Das hat nicht geklappt. Details stehen im Fehlerprotokoll.');
    assert.equal(await page.isVisible('#browserTaskCard'), true);
    assert.equal(await page.getAttribute('#browserTaskStatus', 'data-state'), 'warn');
    assert.deepEqual(errors, []);
    await context.close();

    // The card in English.
    ({page, srv, errors, context} = await open(browser, 0, {file: {[A]: 1100}, saved: {[T]: 120}, updated_at: '2026-12-18T08:15:00Z'}, {lang: 'en'}));
    assert.equal(await waitText(page, '#browserTaskStatus', /locked/), 'Own values saved on 18/12/2026, 09:15. Values from api/config.local.php are locked.');
    assert.equal(await text(page, '#adminBrowserTaskTitle'), 'Browser tasks');
    assert.equal(await text(page, '#browserTaskReset'), 'RESTORE DEFAULTS');
    assert.equal(await text(page, '#browserTaskSave'), 'SAVE');
    assert.equal(await noteOf(page, A, 'lock'), 'Set in api/config.local.php; change it only there.');
    assert.equal(await page.$eval(sel(T), el => el.closest('label').querySelector('strong').textContent), 'WAITING TIME PER PAUSE (SECONDS)');
    assert.equal(await page.$eval(sel(A), el => el.closest('label').querySelector('small').textContent),
      'How long Mara waits in one task in total, over all its pauses; after that she does not wait again in this task. '
      + 'No pause lasts longer than what is left of this time. 10 to 1500, default 900.');
    assert.match(await text(page, '#browserTaskCard .cfg-card-note'), /^How long Mara waits for the person when a page asks for a sign-in, a confirmation code or a check during Research or Do it in the browser\./);
    const english = await text(page, '#browserTaskCard');
    assert.doesNotMatch(english, /\b(Wartezeit|Pause|Auftrag|Sekunden|Person|wartet|Prüfung|Anmeldung|Recherche|erledigen|gesperrt|gespeichert|Standard|Uhr|Inhaber)\b/,
      'no German left: ' + english);
    await page.fill(sel(T), '1000');
    await page.click('#browserTaskSave');
    assert.equal(await text(page, '#browserTaskHint'), 'Please check the marked fields.');
    assert.equal(await noteOf(page, T, 'error'), 'Outside the permitted range.');
    await page.fill(sel(T), '200');
    await page.click('#browserTaskSave');
    assert.equal(await waitText(page, '#browserTaskHint', /Saved/), 'Saved. Every task that starts now uses these values.');
    assert.deepEqual(errors, []);
    await context.close();

    // The load error in English.
    ({page, srv, errors, context} = await open(browser, 0, {fail: 500}, {lang: 'en'}));
    assert.equal(await waitText(page, '#browserTaskStatus', /log/), 'Browser tasks: That did not work. The details are in the error log.');
    assert.deepEqual(errors, []);
    await context.close();

    // An Admin: Betrieb yes, the browser task card never.
    ({page, srv, errors, context} = await open(browser, 1));
    await page.waitForSelector('#view-admin-betrieb:not([hidden])');
    for (let i = 0; i < 40 && !srv.calls.some(c => c.action === 'browser_task_settings'); i++) await page.waitForTimeout(50);
    await page.waitForTimeout(150);
    assert.equal(srv.calls.filter(c => c.action === 'browser_task_settings').length, 1, 'asked once');
    assert.equal(await page.isVisible('#browserTaskCard'), false, 'hidden for an Admin');
    assert.deepEqual(errors, []);
    await context.close();

    // A phone: everything fits.
    ({page, srv, errors, context} = await open(browser, 0, {}, {viewport: {width: 390, height: 844}}));
    await waitText(page, '#browserTaskStatus', /Standardwerte/);
    await page.locator('#browserTaskCard').scrollIntoViewIfNeeded();
    assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth), 'no sideways scrolling');
    const card = await page.locator('#browserTaskCard').boundingBox();
    assert.ok(card.x >= 0 && card.x + card.width <= 390, 'card inside the screen');
    for (const key of [T, A]) {
      const field = await page.locator(sel(key)).boundingBox();
      assert.ok(field.width >= 200 && field.x >= 0 && field.x + field.width <= 390, key + ' fits and is wide enough: ' + JSON.stringify(field));
    }
    if (shots) await page.locator('#browserTaskCard').screenshot({path: path.join(shots, 'admin-browser-tasks-phone.png')});
    assert.deepEqual(errors, []);
    await context.close();

    console.log('CoreAI Admin Core browser task UI 0.9.17: defaults and bounds, file values locked and never sent, exact save with CSRF, '
      + 'bounds checked before sending, field errors, restore asks first, load error, English, hidden for Admins, phone, '
      + 'Deep Research card unaffected OK');
  } finally {
    await browser.close();
  }
})().catch(error => { console.error(error); process.exit(1); });
