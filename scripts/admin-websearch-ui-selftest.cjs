// CoreAI 0.8.79: Admin Core > Betrieb > Kostenlose Ausweichsuche in a real browser (Playwright).
//   node scripts/admin-websearch-ui-selftest.cjs
// Serves the dedicated /admin/ page with a stand-in for admin.php that keeps what is saved (a key
// only as "stored", never sent back) and checks: nothing set up, switching on without a key is
// refused, saving sends exactly the form with the CSRF header, the key field is empty afterwards,
// usage and Tavily's plan facts in plain German, an account with pay-as-you-go refused, the test
// refuses unsaved changes, Tavily's test costs no credit and Ollama's counts, the limit and the
// pauses, an unreadable key, removing, an Admin never sees the card, a phone without sideways
// scrolling.
const {chromium} = require('playwright');
const fs = require('node:fs');
const path = require('node:path');
const assert = require('node:assert/strict');
const root = path.resolve(__dirname, '..');
const types = {'.html': 'text/html', '.css': 'text/css', '.js': 'text/javascript', '.png': 'image/png', '.woff2': 'font/woff2'};
const shots = process.env.COREUI_SHOTS || '';
const TAVILY_KEY = 'tvly-ui0123456789abcdef';

function server(level, start) {
  const calls = [];
  const fresh = (p, cap, max) => ({label: p === 'tavily' ? 'Tavily' : 'Ollama-Websuche', enabled: false, cap, cap_default: cap,
    cap_max: max, window_days: 31, has_key: false, key_unreadable: false, used: 0, blocked: '', paused_until: '', active: false,
    account: p === 'tavily' ? {} : {}, updated_at: ''});
  const box = Object.assign({tavily: fresh('tavily', 900, 1000), ollama: fresh('ollama', 300, 1000), keys: {}, paygo: false,
    usageFails: false}, start || {});
  const account = () => ({plan: 'Researcher', plan_usage: 12, plan_limit: 1000, key_usage: 12, key_limit: null, paygo: box.paygo,
    checked_at: '2026-12-07T11:00:00+00:00'});
  const providers = () => ({tavily: Object.assign({}, box.tavily), ollama: Object.assign({}, box.ollama)});
  const ok = extra => Object.assign({ok: true, providers: providers(), csrf_token: 'tok-web'}, extra || {});
  const fail = (status, error) => ({status, json: {ok: false, error, providers: providers()}});
  const api = {
    'auth.php': () => ({ok: true, user_id: 1, username: 'patrick@starlight.test', display_name: 'Patrick', permission_level: level, is_guest: false, csrf_token: 'tok', avatars: {}}),
    'profile.php': () => ({ok: true, csrf_token: 'tok', profile: {display_name: 'Patrick', assistant_name: 'Mara', avatars: {}}}),
    'user_settings.php': () => ({ok: true, csrf_token: 'tok', default_model: 'ember-coreui:latest', default_label: 'TCI: Mara Normal',
      core_label: 'TCI: Mara Normal', permission_level: level, settings: {system_prompt: '', memory_enabled: true, thinking_enabled: true,
        memory_limit: 16, num_predict: 6500, temperature: 1, provider: 'local', model_override: '', num_ctx: null},
      limits: {system_prompt_chars: 6000, num_ctx_choices: [4096, 8192], num_ctx_available: true}, external: {enabled: false, configured: false}}),
    'knowledge.php': () => ({ok: true, csrf_token: 'tok', sources: [], totals: {sources: 0, chunks: 0, global_chunks: 0}}),
    'memories.php': () => ({ok: true, items: []}),
    'health.php': () => ({ok: true, version: '0.8.79', model: 'ember-coreui:latest', checks: {database: true, schema: true, ollama: true, storage: true}}),
    'account_security.php': () => ({ok: true, sessions: []}),
    'update.php': () => ({ok: true, running: false, state: 'idle', phase: '', version: '0.8.79'}),
  };
  const handle = (action, body) => {
    if (action === 'websearch_settings') return {json: ok()};
    const p = body.provider;
    const s = box[p];
    if (action === 'websearch_save') {
      if (!Number.isInteger(body.cap) || body.cap < 1 || body.cap > s.cap_max) return fail(400, 'websearch_cap_invalid');
      if (body.key) {
        if (p === 'tavily' && !/^tvly-[A-Za-z0-9_-]{8,200}$/.test(body.key)) return fail(400, 'websearch_key_invalid');
        if (p === 'tavily' && box.usageFails) return fail(400, 'websearch_check_failed');
        if (p === 'tavily' && box.paygo) return fail(400, 'websearch_paygo_enabled');
        box.keys[p] = body.key;
        s.has_key = true;
        s.key_unreadable = false;
        if (s.blocked === 'paused_key' || s.blocked === 'paused_paygo') s.blocked = '';
        if (p === 'tavily') s.account = account();
      } else if (!s.has_key && body.enabled) {
        return fail(400, 'websearch_key_required');
      }
      s.enabled = body.enabled;
      s.cap = body.cap;
      s.active = s.enabled && s.has_key && !s.blocked;
      return {json: ok()};
    }
    if (action === 'websearch_key_delete') {
      delete box.keys[p];
      Object.assign(s, {has_key: false, key_unreadable: false, enabled: false, active: false, account: {}});
      return {json: ok()};
    }
    if (action === 'websearch_test') {
      if (p === 'tavily') {
        s.account = account();
        if (box.paygo) { s.blocked = 'paused_paygo'; s.active = false; return {json: ok({test: {ok: false, error: 'websearch_paygo_enabled', account: account()}})}; }
        return {json: ok({test: {ok: true, account: account()}})};
      }
      s.used += 1;
      // 0.8.80: a failed check carries the server's reason; the request was sent and counted.
      if (box.ollamaFail) {
        const error = box.ollamaFail === 'http_402' ? 'websearch_payment_required' : 'websearch_check_failed';
        if (error === 'websearch_payment_required') { s.blocked = 'paused_limit'; s.paused_until = '2026-12-08T12:00:00+00:00'; s.active = false; }
        return {json: ok({test: {ok: false, error, counted: true, detail: box.ollamaFail}})};
      }
      return {json: ok({test: {ok: true, results: 3}})};
    }
    return fail(404, 'unknown_action');
  };
  const route = async r => {
    const req = r.request();
    const url = new URL(req.url());
    const rel = decodeURIComponent(url.pathname.replace(/^\//, ''));
    if (rel.startsWith('api/')) {
      const key = rel.slice(4);
      const action = url.searchParams.get('action');
      const body = req.method() === 'POST' ? JSON.parse(req.postData() || '{}') : null;
      if (key === 'admin.php' && /^websearch_/.test(action || '')) {
        calls.push({action, method: req.method(), body, csrf: req.headers()['x-coreui-csrf'] || ''});
        if (level !== 0) return r.fulfill({status: 403, json: {ok: false, error: 'owner_only'}});
        const answer = handle(action, body || {});
        return r.fulfill({status: answer.status || 200, json: answer.json});
      }
      if (key === 'admin.php' && /^mail_/.test(action || '')) return r.fulfill({status: 403, json: {ok: false, error: 'owner_only'}});
      if (key === 'admin.php') return r.fulfill({json: {ok: true, csrf_token: 'tok', settings: {}, stats: {}, items: [], models: [], grants: {}, runs: [], run: null}});
      return r.fulfill({json: api[key] ? api[key](url) : {ok: true}});
    }
    const file = path.join(root, rel || 'index.html');
    if (!fs.existsSync(file)) return r.fulfill({status: 404, body: ''});
    return r.fulfill({contentType: types[path.extname(file)] || 'application/octet-stream', body: fs.readFileSync(file)});
  };
  return {calls, box, route};
}

async function open(browser, level, start, viewport) {
  const srv = server(level, start);
  // 0.8.88: a German browser, because the test checks the German texts ("Gespeichert." has an English text now).
  const page = await browser.newPage({viewport: viewport || {width: 1440, height: 900}, locale: 'de-DE'});
  const errors = [];
  page.on('pageerror', error => errors.push(error.message));
  await page.route('http://coreui.test/**', route => srv.route(route));
  await page.goto('http://coreui.test/admin/index.html#admin-betrieb');
  return {page, srv, errors};
}

// The switch is a styled checkbox: a person clicks its row, as in the other Admin Core tests.
async function setSwitch(page, id, on) {
  if (await page.isChecked('#' + id) !== on) await page.click('label[for="' + id + '"]');
  assert.equal(await page.isChecked('#' + id), on);
}
const text = (page, sel) => page.textContent(sel).then(t => t.trim());
async function waitText(page, sel, pattern) {
  await page.waitForFunction(([s, p]) => new RegExp(p).test(document.querySelector(s).textContent), [sel, pattern.source]);
  return text(page, sel);
}

(async () => {
  const browser = await chromium.launch({headless: true, executablePath: process.env.PW_CHROMIUM_PATH || undefined, args: ['--no-sandbox']});
  try {
    // The Inhaber, nothing set up yet.
    let {page, srv, errors} = await open(browser, 0);
    await page.waitForSelector('#websearchCard:not([hidden])');
    await waitText(page, '#websearchTavilyStatus', /Nicht eingerichtet/);
    assert.equal(await page.textContent('#adminWebsearchTitle'), 'Kostenlose Ausweichsuche');
    assert.equal(await text(page, '#websearchTavilyStatus'), 'Nicht eingerichtet. Ohne Schlüssel fragt CoreAI Tavily nie.');
    assert.equal(await text(page, '#websearchOllamaStatus'), 'Nicht eingerichtet. Ohne Schlüssel fragt CoreAI die Ollama-Websuche nie.');
    assert.match(await page.textContent('#websearchCard .cfg-card-note'), /kein Pay-as-you-go einschalten/);
    assert.match(await page.textContent('#websearchCard .cfg-card-note'), /Gesendet werden nur die Suchwörter/);
    assert.equal(await page.inputValue('#websearchTavilyCap'), '900');
    assert.equal(await page.getAttribute('#websearchTavilyCap', 'max'), '1000');
    assert.equal(await page.inputValue('#websearchOllamaCap'), '300');
    assert.equal(await page.isDisabled('#websearchTavilyTest'), true, 'nothing to test yet');
    assert.equal(await page.isVisible('#websearchTavilyDelete'), false, 'nothing to remove');
    assert.equal(await page.getAttribute('#websearchTavilyKey', 'type'), 'password');

    // Switching on without a key; a limit out of range never leaves the page.
    await setSwitch(page, 'websearchTavilyEnabled', true);
    await page.click('#websearchTavilySave');
    assert.equal(await waitText(page, '#websearchTavilyHint', /Schlüssel eingeben/), 'Zum Einschalten bitte einen Schlüssel eingeben.');
    await page.fill('#websearchTavilyCap', '1001');
    const before = srv.calls.length;
    await page.click('#websearchTavilySave');
    assert.equal(await text(page, '#websearchTavilyHint'), 'Die Grenze muss eine ganze Zahl zwischen 1 und 1000 sein.');
    assert.equal(srv.calls.length, before, 'no request for a limit above 1000');

    // A pay-as-you-go account is refused; the key stays unsaved.
    srv.box.paygo = true;
    await setSwitch(page, 'websearchTavilyEnabled', true);
    await page.fill('#websearchTavilyCap', '900');
    await page.fill('#websearchTavilyKey', TAVILY_KEY);
    await page.click('#websearchTavilySave');
    assert.equal(await waitText(page, '#websearchTavilyHint', /Pay-as-you-go/),
      'In diesem Tavily-Konto ist Pay-as-you-go eingeschaltet. CoreAI nutzt nur Konten ohne Bezahloption; der Schlüssel wird nicht verwendet.');
    assert.equal(srv.box.keys.tavily, undefined);
    srv.box.paygo = false;

    // Saving sends exactly the form, with the CSRF token of admin.php.
    await page.fill('#websearchTavilyKey', TAVILY_KEY);
    await setSwitch(page, 'websearchTavilyEnabled', true);
    await page.click('#websearchTavilySave');
    assert.equal(await waitText(page, '#websearchTavilyHint', /geprüft und gespeichert/), 'Schlüssel bei Tavily geprüft und gespeichert.');
    let post = srv.calls.filter(c => c.action === 'websearch_save').pop();
    assert.equal(post.csrf, 'tok-web');
    assert.deepEqual(post.body, {provider: 'tavily', enabled: true, cap: 900, key: TAVILY_KEY});
    assert.equal(await page.inputValue('#websearchTavilyKey'), '', 'the key never comes back');
    assert.equal(await page.getAttribute('#websearchTavilyKey', 'placeholder'), '•••••••• gespeichert');
    assert.equal(await page.getAttribute('#websearchTavilyKey', 'title'), 'Leer lassen behält den gespeicherten Schlüssel.');
    assert.match(await text(page, '#websearchTavilyStatus'),
      /^Aktiv: 0 von 900 Anfragen in den letzten 31 Tagen\. Tavily-Plan Researcher, Verbrauch laut Tavily 12 von 1\.000, kein Pay-as-you-go \(geprüft am 07\.12\.2026, \d{2}:00 Uhr\)\.$/);
    assert.equal(await page.getAttribute('#websearchTavilyStatus', 'data-state'), 'ready');
    assert.equal(await page.isVisible('#websearchTavilyDelete'), true);
    assert.equal(await page.isDisabled('#websearchTavilyTest'), false);
    const html = await page.content();
    assert.equal(html.includes(TAVILY_KEY), false, 'the key is nowhere on the page');
    if (shots) await page.locator('#websearchCard').screenshot({path: path.join(shots, 'admin-websearch-saved.png')});

    // Changing the limit keeps the stored key (empty field).
    await page.fill('#websearchTavilyCap', '500');
    await page.click('#websearchTavilyTest');
    assert.equal(await text(page, '#websearchTavilyHint'), 'Bitte zuerst speichern. Die Prüfung nutzt den gespeicherten Schlüssel.');
    assert.equal(srv.calls.some(c => c.action === 'websearch_test'), false, 'no test with unsaved changes');
    await page.click('#websearchTavilySave');
    assert.equal(await waitText(page, '#websearchTavilyHint', /^Gespeichert/), 'Gespeichert.');
    post = srv.calls.filter(c => c.action === 'websearch_save').pop();
    assert.deepEqual(post.body, {provider: 'tavily', enabled: true, cap: 500, key: ''});
    assert.equal(srv.box.keys.tavily, TAVILY_KEY, 'stored key kept');

    // Tavily's test: no credit; it finds pay-as-you-go switched on later.
    await page.click('#websearchTavilyTest');
    assert.match(await waitText(page, '#websearchTavilyHint', /gültig/),
      /^Schlüssel gültig\. Tavily-Plan Researcher, .*kein Pay-as-you-go .* Die Prüfung hat keinen Credit gekostet\.$/);
    assert.equal(await page.getAttribute('#websearchTavilyHint', 'data-state'), 'ok');
    srv.box.paygo = true;
    await page.click('#websearchTavilyTest');
    assert.equal(await waitText(page, '#websearchTavilyHint', /Pay-as-you-go/),
      'In diesem Tavily-Konto ist Pay-as-you-go eingeschaltet. CoreAI nutzt nur Konten ohne Bezahloption; der Schlüssel wird nicht verwendet. Die Prüfung hat keinen Credit gekostet.');
    assert.match(await text(page, '#websearchTavilyStatus'), /^Pay-as-you-go ist in diesem Tavily-Konto eingeschaltet\. CoreAI nutzt den Schlüssel nicht/);
    assert.equal(await page.getAttribute('#websearchTavilyStatus', 'data-state'), 'warn');
    srv.box.paygo = false;

    // Ollama: saved, the test is a real search and counts.
    await page.fill('#websearchOllamaKey', 'ollama-ui-key-0123456789abcdef');
    await setSwitch(page, 'websearchOllamaEnabled', true);
    await page.click('#websearchOllamaSave');
    assert.equal(await waitText(page, '#websearchOllamaHint', /^Schlüssel gespeichert/),
      'Schlüssel gespeichert. VERBINDUNG PRÜFEN testet ihn mit einer echten Suche.');
    await page.click('#websearchOllamaTest');
    assert.equal(await waitText(page, '#websearchOllamaHint', /Verbindung/), 'Verbindung steht: 3 Treffer. Die Prüfung zählt als eine Anfrage.');
    assert.equal(await text(page, '#websearchOllamaStatus'), 'Aktiv: 1 von 300 Anfragen in den letzten 31 Tagen.');
    assert.equal(srv.calls.filter(c => c.action === 'websearch_test').pop().csrf, 'tok-web');
    // A failed check names its reason and says that the request counted (0.8.80).
    srv.box.ollamaFail = 'http_502';
    await page.click('#websearchOllamaTest');
    assert.equal(await waitText(page, '#websearchOllamaHint', /fehlgeschlagen/), 'Die Prüfung ist fehlgeschlagen; der Schlüssel bleibt '
      + 'gespeichert. Bitte später erneut versuchen. Antwort des Dienstes: HTTP 502 (Störung beim Dienst). Die Anfrage wurde gezählt.');
    assert.equal(await page.getAttribute('#websearchOllamaHint', 'data-state'), 'error');
    srv.box.ollamaFail = 'curl_28';
    await page.click('#websearchOllamaTest');
    assert.equal(await waitText(page, '#websearchOllamaHint', /Wartezeit/), 'Die Prüfung ist fehlgeschlagen; der Schlüssel bleibt '
      + 'gespeichert. Bitte später erneut versuchen. Grund: keine Antwort innerhalb der Wartezeit. Die Anfrage wurde gezählt.');
    assert.equal(await text(page, '#websearchOllamaStatus'), 'Aktiv: 3 von 300 Anfragen in den letzten 31 Tagen.');
    // 402 Payment Required: an account without a free web search allowance; CoreAI never pays and waits a day.
    srv.box.ollamaFail = 'http_402';
    await page.click('#websearchOllamaTest');
    assert.equal(await waitText(page, '#websearchOllamaHint', /Bezahlung/), 'Der Dienst verlangt eine Bezahlung (HTTP 402): das Konto hat '
      + 'kein kostenloses Kontingent für die Websuche (mehr). CoreAI bezahlt nie und fragt den Dienst erst nach 24 Stunden wieder. '
      + 'Die Anfrage wurde gezählt.');
    assert.match(await text(page, '#websearchOllamaStatus'),
      /^Die Ollama-Websuche meldet, dass das kostenlose Kontingent des Kontos aufgebraucht ist\. Pause bis .+\. 4 von 300 Anfragen/);
    assert.equal(await page.getAttribute('#websearchOllamaStatus', 'data-state'), 'warn');
    srv.box.ollamaFail = '';

    // Removing asks first.
    page.once('dialog', d => { assert.equal(d.message(), 'Schlüssel entfernen? Danach fragt CoreAI die Ollama-Websuche nicht mehr.'); d.accept(); });
    await page.click('#websearchOllamaDelete');
    assert.equal(await waitText(page, '#websearchOllamaHint', /Entfernt/), 'Entfernt und ausgeschaltet.');
    assert.equal(await text(page, '#websearchOllamaStatus'), 'Nicht eingerichtet. Ohne Schlüssel fragt CoreAI die Ollama-Websuche nie.');
    assert.equal(await page.isChecked('#websearchOllamaEnabled'), false);
    const sizes = await page.$$eval('#websearchCard *', l => l.filter(n => n.offsetParent && n.textContent.trim())
      .map(n => parseFloat(getComputedStyle(n).fontSize)));
    assert.ok(Math.min(...sizes) >= 11, 'no text below 11px');
    assert.deepEqual(errors, [], 'no page errors');
    await page.close();

    // The limit reached, a pause, an unreadable key.
    ({page, srv, errors} = await open(browser, 0, {
      tavily: {label: 'Tavily', enabled: true, cap: 900, cap_default: 900, cap_max: 1000, window_days: 31, has_key: true, key_unreadable: false,
        used: 900, blocked: 'cap', paused_until: '', active: false, account: {}, updated_at: ''},
      ollama: {label: 'Ollama-Websuche', enabled: true, cap: 300, cap_default: 300, cap_max: 1000, window_days: 31, has_key: true,
        key_unreadable: false, used: 12, blocked: 'paused_rate', paused_until: '2026-12-07T11:05:00+00:00', active: false, account: {}, updated_at: ''}}));
    await waitText(page, '#websearchTavilyStatus', /Grenze erreicht/);
    assert.equal(await text(page, '#websearchTavilyStatus'),
      'Grenze erreicht: 900 von 900 Anfragen in den letzten 31 Tagen. CoreAI fragt Tavily erst wieder, wenn ältere Anfragen herausfallen.');
    assert.match(await text(page, '#websearchOllamaStatus'),
      /^Die Ollama-Websuche meldet zu viele Anfragen\. Pause bis 07\.12\.2026, \d{2}:05 Uhr\. 12 von 300 Anfragen in den letzten 31 Tagen\.$/);
    assert.equal(await page.getAttribute('#websearchOllamaStatus', 'data-state'), 'warn');
    assert.deepEqual(errors, []);
    await page.close();
    ({page, srv, errors} = await open(browser, 0, {
      tavily: {label: 'Tavily', enabled: true, cap: 900, cap_default: 900, cap_max: 1000, window_days: 31, has_key: false, key_unreadable: true,
        used: 3, blocked: '', paused_until: '', active: false, account: {}, updated_at: ''}}));
    await waitText(page, '#websearchTavilyStatus', /nicht mehr lesbar/);
    assert.equal(await text(page, '#websearchTavilyStatus'),
      'Der gespeicherte Schlüssel ist nicht mehr lesbar (Datenbank-Passwort des Servers geändert?). Bitte neu eingeben.');
    assert.equal(await page.isVisible('#websearchTavilyDelete'), true, 'an unreadable key can be removed');
    assert.equal(await page.isDisabled('#websearchTavilyTest'), true);
    assert.deepEqual(errors, []);
    await page.close();

    // An Admin: Betrieb yes, the fallback card never.
    ({page, srv, errors} = await open(browser, 1));
    await page.waitForSelector('#view-admin-betrieb:not([hidden])');
    for (let i = 0; i < 40 && !srv.calls.some(c => c.action === 'websearch_settings'); i++) await page.waitForTimeout(50);
    await page.waitForTimeout(150);
    assert.equal(srv.calls.some(c => c.action === 'websearch_settings'), true, 'asked once');
    assert.equal(await page.isVisible('#websearchCard'), false, 'hidden for an Admin');
    assert.deepEqual(errors, []);
    await page.close();

    // A phone: everything fits.
    ({page, srv, errors} = await open(browser, 0, {}, {width: 390, height: 844}));
    await waitText(page, '#websearchTavilyStatus', /Nicht eingerichtet/);
    await page.locator('#websearchCard').scrollIntoViewIfNeeded();
    assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth), 'no sideways scrolling');
    const box = await page.locator('#websearchCard').boundingBox();
    assert.ok(box.x >= 0 && box.x + box.width <= 390, 'card inside the screen');
    const key = await page.locator('#websearchTavilyKey').boundingBox();
    assert.ok(key.width >= 200, 'the key field is wide enough to paste into: ' + key.width);
    if (shots) await page.locator('#websearchCard').screenshot({path: path.join(shots, 'admin-websearch-phone.png')});
    assert.deepEqual(errors, []);
    await page.close();

    console.log('CoreAI Admin Core Ausweichsuche UI: setup, no switch-on without key, limit checked, pay-as-you-go refused, exact save with CSRF, '
      + 'key never shown, Tavily test without credit, Ollama test counted, limit and pauses, unreadable key, removing, hidden for Admins, phone OK');
  } finally {
    await browser.close();
  }
})().catch(error => { console.error(error); process.exit(1); });
