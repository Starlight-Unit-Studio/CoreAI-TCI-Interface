// CoreAI 0.8.57: Settings > Passwörter in a real browser (Playwright).
//   node scripts/browse-logins-ui-selftest.cjs        (COREUI_SHOTS=dir also writes screenshots)
// A stand-in for api/browse_logins.php keeps the saved sign-ins of Mara's browser and the password
// manager connections of one person. Checks:
// 1. The page loads its data only when it is opened; the list shows site, account (or "Selbst angemeldet"),
//    the days, the other sites of a sign-in, which account Mara uses, and every name as text, never markup.
// 2. "FÜR MARA VERWENDEN", "WIDERRUFEN", "ALLE WIDERRUFEN" (with a question first) and an error answer;
//    every change is a POST with JSON and the newest CSRF token.
// 3. Password managers: the services with their hints, connect (the token leaves the field and never shows
//    on the page), an error answer, "PRÜFEN" and "ENTFERNEN".
// 4. Research (Playwright) off: a note, no form, choose and check off, revoke and remove still work.
//    A guest: a note, nothing kept, no form. Migration 062 missing: an honest message.
// 5. Day and night, desktop and phone: nothing wider than the screen, 40 px targets, no text under 11 px, readable text.
const {chromium} = require('playwright');
const fs = require('node:fs');
const path = require('node:path');
const assert = require('node:assert/strict');
const root = path.resolve(__dirname, '..');
const types = {'.html': 'text/html', '.css': 'text/css', '.js': 'text/javascript', '.png': 'image/png', '.woff2': 'font/woff2',
  '.jpg': 'image/jpeg', '.webp': 'image/webp', '.svg': 'image/svg+xml'};
const shots = process.env.COREUI_SHOTS || '';
const PREFS = 'emberCoreUI.preferences.v1';
const SECRET = 'ops_SECRET-token-4711';
const MARKUP = '<img src=x onerror="window.__xss=1">';

// The settings page loads its module like every other one.
const html = fs.readFileSync(path.join(root, 'settings.html'), 'utf8');
assert.match(html, /<script src="\.\/js\/coreui-browser-logins\.js(\?v=[^"]+)?"><\/script>/, 'settings.html loads the Passwörter module');

const PROVIDERS = [
  {id: 'bitwarden', name: 'Bitwarden', token: false, hint: 'http://127.0.0.1:8087'},
  {id: 'onepassword', name: '1Password Connect', token: true, hint: 'https://connect.example.org'},
];

function loginsServer(mode) {
  let issued = 0;
  const st = {mode, gets: 0, posts: [], tokens: [], fail: {}, checkResult: 'locked',
    sessions: [
      {id: 11, site: 'example.org', account: 'ma•••@example.org', active: true, also: ['idp.example'], cookies: 14, bytes: 5120,
        expires_at: '2027-01-30 10:00:00', saved_at: '2026-11-30 10:00:00', created_at: '2026-11-30 10:00:00', used_at: '2026-12-02 08:00:00'},
      {id: 12, site: 'example.org', account: 'le•••@example.org', active: false, also: [], cookies: 9, bytes: 3100,
        expires_at: null, saved_at: '2026-11-29 09:00:00', created_at: '2026-11-29 09:00:00', used_at: null},
      {id: 13, site: 'forum.test', account: '', active: true, also: [], cookies: 3, bytes: 900,
        expires_at: null, saved_at: '2026-11-28 18:30:00', created_at: '2026-11-28 18:30:00', used_at: null},
      {id: 14, site: MARKUP, account: '<b>fett</b>', active: true, also: ['<i>x</i>'], cookies: 1, bytes: 100,
        expires_at: null, saved_at: '2026-11-27 12:00:00', created_at: '2026-11-27 12:00:00', used_at: null},
    ],
    managers: [
      {id: 3, provider: 'bitwarden', provider_name: 'Bitwarden', label: 'Privat <i>Tresor</i>', endpoint: 'http://127.0.0.1:8087',
        token: false, status: 'ok', created_at: '2026-11-20 10:00:00', used_at: null},
      {id: 4, provider: 'onepassword', provider_name: '1Password Connect', label: '', endpoint: 'https://connect.example.org',
        token: true, status: '', created_at: '2026-11-21 10:00:00', used_at: null},
      {id: 5, provider: 'bitwarden', provider_name: 'Bitwarden', label: 'Laptop', endpoint: 'http://10.0.0.5:8087',
        token: false, status: 'pwm_locked', created_at: '2026-11-22 10:00:00', used_at: null},
    ]};
  if (mode === 'guest') st.sessions = [];
  function token() { issued += 1; const t = 'bl-csrf-' + issued; st.tokens.push(t); return t; }
  function state(extra) {
    return Object.assign({ok: true, guest: mode === 'guest', allowed: mode === 'normal', sessions: st.sessions.map(s => Object.assign({}, s)),
      managers: st.managers.map(m => Object.assign({}, m)), providers: PROVIDERS, csrf_token: token()}, extra || {});
  }
  const fail = (status, error) => ({status, json: {ok: false, error}});
  function handle(method, headers, body) {
    if (mode === 'migration') return fail(503, 'browse_sessions_migration_required');
    if (method === 'GET') { st.gets += 1; return {status: 200, json: state()}; }
    st.posts.push({body, csrf: headers['x-coreui-csrf'], type: headers['content-type'], expected: st.tokens[st.tokens.length - 1]});
    if (st.fail[body.action]) { const f = st.fail[body.action]; delete st.fail[body.action]; return fail(f.status, f.error); }
    const sIndex = st.sessions.findIndex(s => s.id === body.id);
    const mIndex = st.managers.findIndex(m => m.id === body.id);
    if (body.action === 'revoke') {
      if (sIndex < 0) return fail(404, 'not_found');
      st.sessions.splice(sIndex, 1);
      return {status: 200, json: state()};
    }
    if (body.action === 'revoke_all') { st.sessions = []; return {status: 200, json: state()}; }
    if (body.action === 'pwm_remove') {
      if (mIndex < 0) return fail(404, 'not_found');
      st.managers.splice(mIndex, 1);
      return {status: 200, json: state()};
    }
    // The real endpoint refuses these for a guest and while Playwright is off; the page must not offer them.
    if (mode === 'guest') return fail(403, 'guest_not_allowed');
    if (mode !== 'normal') return fail(403, 'browse_not_allowed');
    if (body.action === 'activate') {
      if (sIndex < 0) return fail(404, 'not_found');
      const site = st.sessions[sIndex].site;
      st.sessions.forEach(s => { if (s.site === site) s.active = s.id === body.id; });
      return {status: 200, json: state()};
    }
    if (body.action === 'pwm_add') {
      const provider = PROVIDERS.find(p => p.id === body.provider);
      if (!provider) return fail(400, 'pwm_provider_unknown');
      st.managers.push({id: 9, provider: provider.id, provider_name: provider.name, label: String(body.label || ''),
        endpoint: String(body.endpoint || ''), token: body.token !== '', status: 'ok', created_at: '2026-12-04 09:00:00', used_at: null});
      return {status: 200, json: state({checked: 'ok', checked_id: 9})};
    }
    if (body.action === 'pwm_test') {
      if (mIndex < 0) return fail(404, 'not_found');
      st.managers[mIndex].status = st.checkResult;
      return {status: 200, json: state({checked: st.checkResult, checked_id: body.id})};
    }
    return fail(400, 'invalid_action');
  }
  return {st, handle};
}

function api(mode) {
  const level = 4;
  return {
    'auth.php': {ok: true, user_id: mode === 'guest' ? 7 : 9, username: mode === 'guest' ? 'gast-7f3a' : 'lena@example.test',
      display_name: mode === 'guest' ? 'Gast' : 'Lena', permission_level: level, is_guest: mode === 'guest', csrf_token: 'tok', avatars: {}},
    'profile.php': {ok: true, csrf_token: 'tok', profile: {display_name: 'Lena', assistant_name: 'Mara', avatars: {}}},
    'user_settings.php': {ok: true, csrf_token: 'tok', default_model: 'ember-core:e4b', default_label: 'TCI Core Normal', core_label: 'TCI Core Normal',
      permission_level: level, settings: {system_prompt: '', memory_enabled: true, thinking_enabled: true, memory_limit: 16, num_predict: 6500,
        temperature: 1, provider: 'local', model_override: '', num_ctx: null, main_language: 'de'},
      limits: {system_prompt_chars: 6000, num_ctx_choices: [4096], num_ctx_available: true, language_available: true}, external: {enabled: false, configured: false}},
    'knowledge.php': {ok: true, csrf_token: 'tok', sources: [], totals: {sources: 0, chunks: 0, global_chunks: 0}},
    'memories.php': {ok: true, items: []},
    'account_security.php': {ok: true, sessions: [], csrf_token: 'tok'},
    'health.php': {ok: true, version: '0.8.57', model: 'ember-core:e4b', checks: {database: true, schema: true, ollama: true, storage: true}},
  };
}

// Relative luminance and contrast (WCAG 2.1) of an element's text over the backgrounds behind it.
function contrastOf(el, base) {
  function rgba(c) { const m = c.match(/[\d.]+/g).map(Number); return {r: m[0], g: m[1], b: m[2], a: m.length > 3 ? m[3] : 1}; }
  function over(top, under) { return {r: top.r * top.a + under.r * (1 - top.a), g: top.g * top.a + under.g * (1 - top.a), b: top.b * top.a + under.b * (1 - top.a), a: 1}; }
  function lum(c) { return [c.r, c.g, c.b].map(v => { v /= 255; return v <= 0.03928 ? v / 12.92 : Math.pow((v + 0.055) / 1.055, 2.4); })
    .reduce((s, v, i) => s + v * [0.2126, 0.7152, 0.0722][i], 0); }
  const chain = [];
  for (let node = el; node && node.nodeType === 1; node = node.parentElement) chain.unshift(rgba(getComputedStyle(node).backgroundColor));
  let bg = rgba(base);
  chain.forEach(c => { bg = over(c, bg); });
  const fg = over(rgba(getComputedStyle(el).color), bg);
  const a = lum(fg), b = lum(bg);
  return (Math.max(a, b) + 0.05) / (Math.min(a, b) + 0.05);
}

async function open(browser, mode, options) {
  const opts = Object.assign({viewport: {width: 1440, height: 1000}, theme: '', hash: 'passwoerter'}, options || {});
  const srv = loginsServer(mode);
  const replies = api(mode);
  const context = await browser.newContext({viewport: opts.viewport, locale: 'de-DE', timezoneId: 'Europe/Berlin'});
  if (opts.theme) await context.addInitScript(([k, v]) => localStorage.setItem(k, v), [PREFS, JSON.stringify({theme: opts.theme})]);
  await context.route('https://coreui.test/**', async route => {
    const req = route.request();
    const url = new URL(req.url());
    const rel = decodeURIComponent(url.pathname.replace(/^\//, ''));
    if (rel === 'api/browse_logins.php') {
      const out = srv.handle(req.method(), req.headers(), req.method() === 'POST' ? JSON.parse(req.postData() || '{}') : null);
      return route.fulfill({status: out.status, json: out.json});
    }
    if (rel.startsWith('api/')) return route.fulfill({json: replies[rel.slice(4)] || {ok: true}});
    const file = path.join(root, rel || 'index.html');
    if (!fs.existsSync(file)) return route.fulfill({status: 404, body: ''});
    return route.fulfill({contentType: types[path.extname(file)] || 'application/octet-stream', body: fs.readFileSync(file)});
  });
  const page = await context.newPage();
  const errors = [];
  page.on('pageerror', e => errors.push(e.message));
  await page.goto('https://coreui.test/settings.html#' + opts.hash);
  await page.waitForFunction(() => !document.getElementById('healthSummary').classList.contains('checking'));
  return {context, page, errors, srv};
}

const texts = (page, selector) => page.$$eval(selector, list => list.map(x => x.textContent));
const status = page => page.evaluate(() => {
  const el = document.getElementById('blStatus');
  return {text: el.textContent, state: el.getAttribute('data-state')};
});
async function waitStatus(page, text) {
  await page.waitForFunction(t => document.getElementById('blStatus').textContent === t, text);
  return status(page);
}
function lastPost(srv) {
  const post = srv.st.posts[srv.st.posts.length - 1];
  assert.ok(post, 'a POST reached the server');
  assert.equal(post.csrf, post.expected, 'the POST carries the newest CSRF token: ' + post.body.action);
  assert.match(post.type || '', /^application\/json/, 'the POST is JSON: ' + post.body.action);
  return post.body;
}

(async () => {
  const browser = await chromium.launch({headless: true, executablePath: process.env.PW_CHROMIUM_PATH || undefined, args: ['--no-sandbox']});
  try {
    // --- 1. Loaded only when opened; the list ---------------------------------------------------------------------
    let {context, page, errors, srv} = await open(browser, 'normal', {hash: 'start'});
    await page.waitForTimeout(150);
    assert.equal(srv.st.gets, 0, 'the sign-ins are not loaded while another settings page is open');
    await page.click('#tab-passwoerter');
    await page.waitForSelector('#blSessionList .bl-session');
    assert.equal(srv.st.gets, 1, 'opening Passwörter loads the sign-ins once');
    await context.close();

    ({context, page, errors, srv} = await open(browser, 'normal'));
    await page.waitForSelector('#blSessionList .bl-session');
    assert.equal(await page.locator('#blNotice').isVisible(), false, 'no note for an account with Research (Playwright)');
    assert.equal(await page.locator('#blManagerForm').isVisible(), true, 'the form to connect a password manager is there');
    assert.equal(await page.locator('#blRevokeAll').isVisible(), true);
    assert.equal(await page.textContent('#blRevokeAll'), 'ALLE WIDERRUFEN');
    assert.equal(await page.$$eval('#blSessionList .bl-session', l => l.length), 4);
    assert.deepEqual(await texts(page, '#blSessionList .bl-session strong'), ['example.org', 'example.org', 'forum.test', MARKUP]);
    assert.deepEqual(await texts(page, '#blSessionList .bl-account'), ['ma•••@example.org', 'le•••@example.org', 'Selbst angemeldet', '<b>fett</b>']);
    assert.deepEqual(await texts(page, '#blSessionList .bl-session small'), [
      'Gespeichert: 30. November 2026 · Zuletzt genutzt: 2. Dezember 2026 · Gültig bis: 30. Januar 2027 · Mit idp.example',
      'Gespeichert: 29. November 2026',
      'Gespeichert: 28. November 2026',
      'Gespeichert: 27. November 2026 · Mit <i>x</i>']);
    assert.deepEqual(await page.$$eval('#blSessionList .bl-session', l => l.map(x => x.classList.contains('is-active'))), [true, false, true, true]);
    assert.deepEqual(await page.$$eval('#blSessionList .bl-session', l => l.map(x => Array.from(x.querySelectorAll('.sec-item-actions > *')).map(b => b.textContent))),
      [['FÜR MARA AKTIV', 'WIDERRUFEN'], ['FÜR MARA VERWENDEN', 'WIDERRUFEN'], ['FÜR MARA AKTIV', 'WIDERRUFEN'], ['FÜR MARA AKTIV', 'WIDERRUFEN']]);
    assert.equal(await page.$$eval('#view-passwoerter img, #view-passwoerter b, #view-passwoerter i', l => l.length), 0, 'names are text, never markup');
    assert.equal(await page.evaluate(() => window.__xss), undefined, 'no script from a name runs');
    // Nothing secret reaches the page: no cookies, no state, no token.
    assert.doesNotMatch(await page.textContent('#view-passwoerter'), /cookie|5120|bytes/i);

    // Password managers and the services.
    assert.deepEqual(await texts(page, '#blManagerList .bl-manager strong'), ['Privat <i>Tresor</i>', '1Password Connect', 'Laptop']);
    assert.deepEqual(await texts(page, '#blManagerList .bl-manager small'),
      ['Bitwarden · http://127.0.0.1:8087', '1Password Connect · https://connect.example.org', 'Bitwarden · http://10.0.0.5:8087']);
    assert.deepEqual(await texts(page, '#blManagerList .bl-check'), ['Verbunden', 'Noch nicht geprüft', 'Gesperrt: entsperre den Tresor']);
    assert.deepEqual(await page.$$eval('#blManagerList .bl-check', l => l.map(x => x.className)), ['bl-check ok', 'bl-check', 'bl-check warn']);
    assert.deepEqual(await page.$$eval('#blManagerList .bl-manager', l => l.map(x => Array.from(x.querySelectorAll('button')).map(b => b.textContent + (b.disabled ? ' (aus)' : '')))),
      [['PRÜFEN', 'ENTFERNEN'], ['PRÜFEN', 'ENTFERNEN'], ['PRÜFEN', 'ENTFERNEN']]);
    assert.deepEqual(await page.$$eval('#blProvider option', l => l.map(x => [x.value, x.textContent])), [['bitwarden', 'Bitwarden'], ['onepassword', '1Password Connect']]);
    assert.equal(await page.textContent('#blTokenLabel'), 'ZUGANGSTOKEN (OPTIONAL)');
    assert.equal(await page.getAttribute('#blEndpoint', 'placeholder'), 'http://127.0.0.1:8087');
    assert.match(await page.textContent('#blProviderHint'), /^Bitwarden und Vaultwarden: der Dienst „bw serve“/);
    await page.selectOption('#blProvider', 'onepassword');
    assert.equal(await page.textContent('#blTokenLabel'), 'ZUGANGSTOKEN');
    assert.equal(await page.getAttribute('#blEndpoint', 'placeholder'), 'https://connect.example.org');
    assert.match(await page.textContent('#blProviderHint'), /^1Password Connect: die Adresse deines Connect-Servers/);
    assert.equal(await page.getAttribute('#blToken', 'type'), 'password', 'the token is typed into a password field');
    assert.equal(await page.getAttribute('#blToken', 'autocomplete'), 'new-password');
    if (shots) await page.locator('#view-passwoerter').screenshot({path: path.join(shots, 'passwoerter-list.png')});

    // --- 2. Choose, revoke, revoke all ----------------------------------------------------------------------------
    await page.click('#blSessionList [data-session="12"] button:has-text("FÜR MARA VERWENDEN")');
    assert.deepEqual(await waitStatus(page, 'Mara nutzt jetzt dieses Konto auf example.org.'), {text: 'Mara nutzt jetzt dieses Konto auf example.org.', state: 'ok'});
    assert.deepEqual(lastPost(srv), {action: 'activate', id: 12});
    assert.deepEqual(await page.$$eval('#blSessionList .bl-session', l => l.map(x => x.getAttribute('data-session') + ':' + x.classList.contains('is-active'))),
      ['11:false', '12:true', '13:true', '14:true'], 'the list shows the account Mara uses now');

    await page.click('#blSessionList [data-session="13"] button:has-text("WIDERRUFEN")');
    await waitStatus(page, 'Die Anmeldung bei forum.test ist widerrufen.');
    assert.deepEqual(lastPost(srv), {action: 'revoke', id: 13});
    assert.equal(await page.locator('#blSessionList [data-session="13"]').count(), 0);

    // A sign-in that is already gone: an honest message, the button works again.
    srv.st.fail.revoke = {status: 404, error: 'not_found'};
    await page.click('#blSessionList [data-session="14"] button:has-text("WIDERRUFEN")');
    assert.deepEqual(await waitStatus(page, 'Diesen Eintrag gibt es nicht mehr.'), {text: 'Diesen Eintrag gibt es nicht mehr.', state: 'error'});
    assert.equal(await page.locator('#blSessionList [data-session="14"] button:has-text("WIDERRUFEN")').isDisabled(), false);

    // Revoke all asks first; cancel sends nothing.
    const before = srv.st.posts.length;
    const asked = [];
    page.once('dialog', d => { asked.push(d.message()); d.dismiss(); });
    await page.click('#blRevokeAll');
    await page.waitForTimeout(150);
    assert.deepEqual(asked, ['Alle gespeicherten Anmeldungen von Maras Browser widerrufen?']);
    assert.equal(srv.st.posts.length, before, 'cancel sends nothing');
    page.once('dialog', d => d.accept());
    await page.click('#blRevokeAll');
    await waitStatus(page, 'Alle Anmeldungen sind widerrufen.');
    assert.deepEqual(lastPost(srv), {action: 'revoke_all'});
    assert.deepEqual(await texts(page, '#blSessionList li'), ['Noch keine gespeicherte Anmeldung. Wähle auf der Anmeldekarte im Chat „Angemeldet bleiben“.']);
    assert.equal(await page.locator('#blRevokeAll').isVisible(), false, 'nothing left to revoke');

    // --- 3. Password managers -----------------------------------------------------------------------------------
    // An address the server refuses: its message, the button works again.
    srv.st.fail.pwm_add = {status: 400, error: 'pwm_endpoint_insecure'};
    await page.fill('#blLabel', 'Firma');
    await page.fill('#blEndpoint', 'http://connect.example.org');
    await page.fill('#blToken', SECRET);
    await page.click('#blManagerAdd');
    assert.deepEqual(await waitStatus(page, 'Eine Adresse im Internet braucht HTTPS.'), {text: 'Eine Adresse im Internet braucht HTTPS.', state: 'error'});
    assert.equal(await page.locator('#blManagerAdd').isDisabled(), false);
    await page.fill('#blEndpoint', 'https://connect.example.org');
    await page.click('#blManagerAdd');
    await waitStatus(page, 'Verbunden. Prüfung: Verbunden');
    assert.deepEqual(lastPost(srv), {action: 'pwm_add', provider: 'onepassword', label: 'Firma', endpoint: 'https://connect.example.org', token: SECRET});
    assert.deepEqual(await page.evaluate(() => ['blToken', 'blLabel', 'blEndpoint'].map(id => document.getElementById(id).value)), ['', '', ''],
      'the token leaves the field once it is sent');
    assert.equal(await page.evaluate(s => document.documentElement.outerHTML.includes(s), SECRET), false, 'the token is nowhere on the page');
    assert.deepEqual(await texts(page, '#blManagerList .bl-manager strong'), ['Privat <i>Tresor</i>', '1Password Connect', 'Laptop', 'Firma']);

    await page.click('#blManagerList [data-manager="3"] button:has-text("PRÜFEN")');
    assert.deepEqual(await waitStatus(page, 'Privat <i>Tresor</i>: Gesperrt: entsperre den Tresor'),
      {text: 'Privat <i>Tresor</i>: Gesperrt: entsperre den Tresor', state: 'error'});
    assert.deepEqual(lastPost(srv), {action: 'pwm_test', id: 3});
    assert.equal(await page.textContent('#blManagerList [data-manager="3"] .bl-check'), 'Gesperrt: entsperre den Tresor');
    srv.st.checkResult = 'ok';
    await page.click('#blManagerList [data-manager="4"] button:has-text("PRÜFEN")');
    assert.deepEqual(await waitStatus(page, '1Password Connect: Verbunden'), {text: '1Password Connect: Verbunden', state: 'ok'});

    await page.click('#blManagerList [data-manager="5"] button:has-text("ENTFERNEN")');
    await waitStatus(page, 'Die Verbindung ist entfernt.');
    assert.deepEqual(lastPost(srv), {action: 'pwm_remove', id: 5});
    assert.equal(await page.locator('#blManagerList [data-manager="5"]').count(), 0);
    assert.deepEqual(errors, []);
    await context.close();

    // --- 4. Playwright off, a guest, migration missing -----------------------------------------------------------
    ({context, page, errors, srv} = await open(browser, 'off'));
    await page.waitForSelector('#blSessionList .bl-session');
    assert.equal(await page.locator('#blNotice').isVisible(), true);
    assert.equal(await page.textContent('#blNoticeTitle'), 'Research (Playwright) ist für dein Konto aus');
    assert.equal(await page.textContent('#blNoticeText'),
      'Gespeicherte Anmeldungen und Passwortmanager werden dann nicht genutzt. Widerrufen und entfernen kannst du sie trotzdem.');
    assert.equal(await page.locator('#blManagerForm').isVisible(), false, 'no new connection while Playwright is off');
    assert.equal(await page.locator('#blSessionList [data-session="12"] button:has-text("FÜR MARA VERWENDEN")').isDisabled(), true);
    assert.deepEqual(await page.$$eval('#blManagerList button', l => l.map(b => b.textContent + (b.disabled ? ' (aus)' : ''))),
      ['PRÜFEN (aus)', 'ENTFERNEN', 'PRÜFEN (aus)', 'ENTFERNEN', 'PRÜFEN (aus)', 'ENTFERNEN']);
    await page.click('#blSessionList [data-session="11"] button:has-text("WIDERRUFEN")');
    await waitStatus(page, 'Die Anmeldung bei example.org ist widerrufen.');
    assert.deepEqual(lastPost(srv), {action: 'revoke', id: 11});
    await page.click('#blManagerList [data-manager="4"] button:has-text("ENTFERNEN")');
    await waitStatus(page, 'Die Verbindung ist entfernt.');
    assert.deepEqual(srv.st.posts.map(p => p.body.action), ['revoke', 'pwm_remove'], 'only revoking and removing were sent');
    if (shots) await page.locator('#view-passwoerter').screenshot({path: path.join(shots, 'passwoerter-off.png')});
    assert.deepEqual(errors, []);
    await context.close();

    ({context, page, errors, srv} = await open(browser, 'guest'));
    await page.waitForSelector('#blSessionList li');
    assert.equal(await page.textContent('#blNoticeTitle'), 'Als Gast nicht verfügbar');
    assert.equal(await page.textContent('#blNoticeText'), 'Gäste können keine Anmeldungen speichern und keine Passwortmanager verbinden.');
    assert.deepEqual(await texts(page, '#blSessionList li'), ['Gäste behalten keine Anmeldungen.']);
    assert.equal(await page.locator('#blManagerForm').isVisible(), false);
    assert.equal(await page.locator('#blRevokeAll').isVisible(), false);
    assert.equal(srv.st.posts.length, 0);
    assert.deepEqual(errors, []);
    await context.close();

    ({context, page, errors, srv} = await open(browser, 'migration'));
    await waitStatus(page, 'Das Update ist noch nicht vollständig eingespielt (Datenbank-Migration 062).');
    assert.equal(await page.getAttribute('#blStatus', 'data-state'), 'error');
    assert.deepEqual(errors, []);
    await context.close();

    // --- 5. Day and night, desktop and phone ---------------------------------------------------------------------
    for (const [theme, viewport] of [['light', {width: 1440, height: 1000}], ['dark', {width: 1440, height: 1000}],
      ['light', {width: 390, height: 844}], ['dark', {width: 390, height: 844}]]) {
      const where = theme + ' ' + viewport.width;
      ({context, page, errors, srv} = await open(browser, 'normal', {theme, viewport}));
      await page.waitForSelector('#blSessionList .bl-session');
      assert.equal(await page.getAttribute('html', 'data-coreui-theme'), theme, where + ': theme');
      assert.ok(await page.evaluate(() => document.scrollingElement.scrollWidth <= window.innerWidth), where + ': nothing wider than the screen');
      const wide = await page.$$eval('#view-passwoerter *', list => list.filter(el => {
        const r = el.getBoundingClientRect();
        return r.width > 0 && (r.right > window.innerWidth + 0.5 || r.left < -0.5);
      }).map(el => el.id || el.className || el.tagName));
      assert.deepEqual(wide, [], where + ': every element inside the screen');
      const small = await page.$$eval('#view-passwoerter button, #view-passwoerter select, #view-passwoerter input', list => list.filter(el => {
        const r = el.getBoundingClientRect();
        return r.width > 0 && r.height > 0 && (r.height + 0.01 < 40 || r.width + 0.01 < 40);
      }).map(el => (el.id || el.textContent) + ' ' + Math.round(el.getBoundingClientRect().height)));
      assert.deepEqual(small, [], where + ': 40 px targets');
      const tiny = await page.$$eval('#view-passwoerter *', list => list.filter(el => {
        const own = Array.from(el.childNodes).some(n => n.nodeType === 3 && n.textContent.trim());
        return own && el.getClientRects().length && parseFloat(getComputedStyle(el).fontSize) < 11;
      }).map(el => el.textContent.trim().slice(0, 30)));
      assert.deepEqual(tiny, [], where + ': no text under 11 px, like every settings page');
      const base = theme === 'dark' ? 'rgb(12,20,39)' : 'rgb(255,255,255)';
      // The page's own text: names, accounts, days, states, notes. The buttons use the shared settings button style.
      const low = await page.$$eval(['.bl-session strong', '.bl-account', '.bl-session small', '.bl-badge', '.bl-manager strong',
        '.bl-manager small', '.bl-check', '#blNoticeTitle', '#blNoticeText', '#blStatus', '.bl-form-title', '#view-passwoerter .sec-copy strong',
        '#view-passwoerter .sec-copy small', '#view-passwoerter .sec-heading', '#view-passwoerter h2', '#blProviderHint', '#view-passwoerter .sec-empty']
        .map(s => s.startsWith('#view-passwoerter') ? s : '#view-passwoerter ' + s).join(', '), (list, args) => {
        const contrastOf = new Function('return ' + args.fn)();
        return list.filter(el => {
          const own = Array.from(el.childNodes).some(n => n.nodeType === 3 && n.textContent.trim());
          if (!own || !el.getClientRects().length || el.disabled || el.closest('[hidden]')) return false;
          const style = getComputedStyle(el);
          const size = parseFloat(style.fontSize);
          const large = size >= 24 || (size >= 18.66 && parseInt(style.fontWeight, 10) >= 700);
          return contrastOf(el, args.base) < (large ? 3 : 4.5);
        }).map(el => el.textContent.trim().slice(0, 40) + ' ' + contrastOf(el, args.base).toFixed(2));
      }, {fn: contrastOf.toString(), base});
      assert.deepEqual(low, [], where + ': readable text');
      if (shots) await page.screenshot({path: path.join(shots, `passwoerter-${viewport.width < 500 ? 'phone' : 'desktop'}-${theme}.png`), fullPage: true});
      assert.deepEqual(errors, [], where + ': no script errors');
      await context.close();
    }
  } finally {
    await browser.close();
  }
  console.log('CoreAI Passwörter UI: loads on opening, sign-ins and managers as text, choose/revoke/revoke all with a question, connect without leaving the token, check and remove, Playwright off and guest notes, migration message, day and night on desktop and phone');
})().catch(err => { console.error(err); process.exit(1); });
