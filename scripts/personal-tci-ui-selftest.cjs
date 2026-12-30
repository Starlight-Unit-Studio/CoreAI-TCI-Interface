// CoreAI 0.9.64: the personal TCI's page in a real browser (Playwright).
//   node scripts/personal-tci-ui-selftest.cjs [screenshot-dir]
// Serves app.html, team.html and admin/index.html with stand-ins for the APIs (only synthetic test data:
// the account "Test Person", the TCI "Nova"). Checks: the middle tab and the sidebar lead to the TCI's page
// and the team bridge is a tile in the areas; without a TCI the page offers to make one; making, editing,
// the picture with its square crop, the menu (home screen, memories, pause and resume, delete with the
// name), the chat's own conversations (area=tci on list and create) and its error texts; a switched-off
// area, a guest and a missing migration; the home screen opens the TCI's page when CoreAI is opened; the owner's
// switch in Admin Core; English; the phone; no HTML from the server is ever drawn as HTML.
const {chromium} = require('playwright');
const fs = require('node:fs');
const path = require('node:path');
const zlib = require('node:zlib');
const assert = require('node:assert/strict');
const root = path.resolve(__dirname, '..');
const shots = process.argv[2] || '';
const types = {'.html': 'text/html', '.css': 'text/css', '.js': 'text/javascript', '.png': 'image/png', '.woff2': 'font/woff2', '.svg': 'image/svg+xml', '.webp': 'image/webp', '.json': 'application/json'};

// A small real PNG (64 x 48, one colour), made here so the test needs no file.
function png(w, h) {
  const crcTable = Array.from({length: 256}, (_, n) => { let c = n; for (let k = 0; k < 8; k++) c = c & 1 ? 0xedb88320 ^ (c >>> 1) : c >>> 1; return c >>> 0; });
  const crc = buf => { let c = 0xffffffff; for (const b of buf) c = crcTable[(c ^ b) & 0xff] ^ (c >>> 8); return (c ^ 0xffffffff) >>> 0; };
  const chunk = (type, data) => {
    const len = Buffer.alloc(4); len.writeUInt32BE(data.length);
    const td = Buffer.concat([Buffer.from(type), data]);
    const c = Buffer.alloc(4); c.writeUInt32BE(crc(td));
    return Buffer.concat([len, td, c]);
  };
  const ihdr = Buffer.alloc(13); ihdr.writeUInt32BE(w, 0); ihdr.writeUInt32BE(h, 4); ihdr[8] = 8; ihdr[9] = 2;
  const raw = Buffer.alloc((w * 3 + 1) * h);
  for (let y = 0; y < h; y++) for (let x = 0; x < w; x++) { const o = y * (w * 3 + 1) + 1 + x * 3; raw[o] = 60; raw[o + 1] = 120; raw[o + 2] = 220; }
  return Buffer.concat([Buffer.from([137, 80, 78, 71, 13, 10, 26, 10]), chunk('IHDR', ihdr), chunk('IDAT', zlib.deflateSync(raw)), chunk('IEND', Buffer.alloc(0))]);
}
const PICTURE = png(64, 48);

function server(opts) {
  const o = Object.assign({reason: '', guest: false, tci: null, level: 0, memories: null}, opts || {});
  const st = {tci: o.tci, calls: [], posts: [], sessions: [], memories: o.memories || [
    {id: 41, fact: 'Mag kurze Antworten <b>ohne</b> Umschweife', updated_at: '2026-12-28T09:00:00Z'},
    {id: 42, fact: 'Arbeitet an einem Testprojekt', updated_at: '2026-12-27T09:00:00Z'},
  ], admin: {schema_ready: true, enabled: true, saved: false, tci_count: 3}};
  const state = () => ({ok: true, available: !o.reason, reason: o.reason, tci: st.tci,
    limits: {name_chars: 48, role_chars: 160, instructions_chars: 4000, picture_mb: 4}});
  const fail = (error, status) => ({status, body: {ok: false, error}});
  function handle(method, url, body, headers, raw) {
    const file = url.pathname;
    st.calls.push(method + ' ' + file + url.search);
    if (method === 'POST') st.posts.push({file, body, csrf: headers['x-coreui-csrf'] || '', raw});
    if (file === '/api/auth.php') return {ok: true, user_id: 7, csrf_token: 'tok-tci', display_name: 'Test Person', assistant_name: 'Mara',
      permission_level: o.level, is_guest: o.guest, guest: o.guest ? {left: 3, limit: 5, used: 2} : null, avatars: {}};
    if (file === '/api/storage.php') {
      const key = url.searchParams.get('key');
      if (key === 'stu_active_character_id') return {ok: true, value: 'operator_7'};
      if (key === 'stu_characters') return {ok: true, value: JSON.stringify([{id: 'operator_7', name: 'Test Person'}])};
      return {ok: true, value: null};
    }
    if (file === '/api/personal_tci.php') {
      if (method === 'GET') return state();
      if (o.reason && body && body.action !== 'delete') return fail(o.reason, 403);
      if (raw && raw.includes('name="action"')) {
        // The picture: multipart with action, file and crop.
        if (!st.tci) return fail('tci_not_found', 404);
        st.tci = Object.assign({}, st.tci, {avatar_url: 'api/profile_media.php?slot=tci&v=uuid-1'});
        return state();
      }
      const a = body && body.action;
      if (a === 'save') {
        const name = String(body.name || '').trim();
        if (!name) return fail('name_required', 422);
        if (['mara', 'mara thorne', 'ember'].includes(name.toLowerCase())) return fail('name_reserved', 422);
        if (typeof body.read_account_memories !== 'boolean') return fail('invalid_input', 422);
        st.tci = Object.assign({id: 'tci_0123456789abcdef01234567', status: 'active', paused: false, home_screen: false, avatar_url: null},
          st.tci || {}, {name, role: String(body.role || ''), instructions: String(body.instructions || ''), read_account_memories: body.read_account_memories});
        return state();
      }
      if (!st.tci) return fail('tci_not_found', 404);
      if (a === 'pause' || a === 'resume') { st.tci = Object.assign({}, st.tci, {status: a === 'pause' ? 'paused' : 'active', paused: a === 'pause'}); return state(); }
      if (a === 'home_screen') {
        if (typeof body.on !== 'boolean') return fail('invalid_input', 422);
        st.tci = Object.assign({}, st.tci, {home_screen: body.on});
        return state();
      }
      if (a === 'picture_delete') { st.tci = Object.assign({}, st.tci, {avatar_url: null}); return state(); }
      if (a === 'delete') {
        if (String(body.confirm_name || '').trim().toLowerCase() !== st.tci.name.toLowerCase()) return fail('confirm_name_mismatch', 422);
        st.tci = null;
        st.sessions = [];
        return Object.assign(state(), {deleted: {sessions: 1}});
      }
      return fail('unknown_action', 404);
    }
    if (file === '/api/console_sessions.php') {
      if (method === 'GET' && url.searchParams.get('action') === 'list') {
        return {ok: true, sessions: url.searchParams.get('area') === 'tci' ? st.sessions : [], csrf_token: 'tok-tci'};
      }
      if (method === 'GET' && url.searchParams.get('action') === 'projects') return {ok: true, projects: [], csrf_token: 'tok-tci'};
      if (method === 'POST' && body && body.action === 'create') {
        const ses = {id: 'cs_tcitest' + (st.sessions.length + 1), title: body.title, project_id: null, pinned: false, archived: false,
          created_at: '2026-12-29 10:00:00', updated_at: '2026-12-29 10:00:00', message_count: 0};
        if (body.area === 'tci') st.sessions.unshift(ses);
        return {ok: true, session: ses};
      }
      return {ok: true};
    }
    if (file === '/api/skill_packages.php') return {ok: true, options: [], chosen: []};
    if (file === '/api/console_messages.php') return {ok: true, session_id: url.searchParams.get('session_id'), messages: [], last_id: 0, oldest_id: 0, has_more_before: false};
    if (file === '/api/chat.php' && method === 'POST') return {ok: false, error: 'tci_paused', session_id: body && body.session_id};
    if (file === '/api/memories.php') {
      if (method === 'GET') return url.searchParams.get('area') === 'tci' ? {ok: true, items: st.memories} : {ok: true, items: []};
      if (body && body.action === 'delete') { st.memories = st.memories.filter(m => m.id !== body.id); return {ok: true, deleted: true}; }
    }
    if (file === '/api/admin.php') {
      const action = url.searchParams.get('action');
      if (action === 'personal_tci_settings' || action === 'personal_tci_save') {
        if (o.level !== 0) return fail('owner_only', 403);
        if (action === 'personal_tci_save') {
          if (typeof body.enabled !== 'boolean') return fail('invalid_input', 400);
          st.admin = Object.assign({}, st.admin, {enabled: body.enabled, saved: true});
        }
        return {ok: true, personal_tci: st.admin, csrf_token: 'tok-admin'};
      }
      return {ok: false, error: 'not_in_test'};
    }
    return {ok: true};
  }
  return {st, handle};
}

async function open(browser, page, opts) {
  const o = Object.assign({viewport: {width: 1280, height: 860}, mobile: false, lang: '', scheme: 'light'}, opts || {});
  const srv = o.srv || server(o.server);
  const ctx = o.ctx || await browser.newContext({viewport: o.viewport, isMobile: o.mobile, hasTouch: o.mobile, locale: 'de-DE', colorScheme: o.scheme});
  const errors = [];
  if (!o.ctx) {
    if (o.lang) await ctx.addInitScript(lang => { try { localStorage.setItem('emberCoreUI.preferences.v1', JSON.stringify({uiLanguage: lang})); } catch (e) { /* none */ } }, o.lang);
    await ctx.route('**/*', async route => {
      const req = route.request();
      const url = new URL(req.url());
      if (url.hostname !== 'coreui.test') return route.abort();
      if (url.pathname.startsWith('/api/')) {
        if (url.pathname === '/api/profile_media.php') return route.fulfill({contentType: 'image/png', body: PICTURE});
        const buf = req.method() === 'POST' ? (req.postDataBuffer() || Buffer.alloc(0)) : Buffer.alloc(0);
        const raw = buf.toString('latin1');
        let body = null;
        try { body = req.method() === 'POST' && !raw.includes('Content-Disposition') ? JSON.parse(buf.toString('utf8') || '{}') : null; } catch (e) { body = {}; }
        const out = srv.handle(req.method(), url, body, req.headers(), raw.includes('Content-Disposition') ? raw : '');
        const status = out && out.status && out.body ? out.status : 200;
        return route.fulfill({status, contentType: 'application/json', body: JSON.stringify(out && out.body && out.status ? out.body : out)});
      }
      const file = path.join(root, decodeURIComponent(url.pathname));
      if (!file.startsWith(root) || !fs.existsSync(file) || fs.statSync(file).isDirectory()) return route.fulfill({status: 404, body: ''});
      return route.fulfill({contentType: types[path.extname(file)] || 'application/octet-stream', body: fs.readFileSync(file)});
    });
  }
  const tab = o.tab || await ctx.newPage();
  if (!o.tab) tab.on('pageerror', e => errors.push(String(e && e.stack || e).split('\n').slice(0, 3).join(' | ')));
  await tab.goto('https://coreui.test/' + page);
  await tab.waitForTimeout(1100);
  return {ctx, tab, srv, errors};
}

const shown = (tab, sel) => tab.evaluate(s => {
  const n = document.querySelector(s);
  if (!n || n.closest('[hidden]')) return false;
  const cs = getComputedStyle(n);
  if (cs.display === 'none' || cs.visibility === 'hidden') return false;
  const r = n.getBoundingClientRect();
  return r.width > 0 && r.height > 0;
}, sel);
const text = (tab, sel) => tab.evaluate(s => { const n = document.querySelector(s); return n ? n.textContent.replace(/\s+/g, ' ').trim() : null; }, sel);
const sideways = tab => tab.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
const posts = (srv, action) => srv.st.posts.filter(p => p.file === '/api/personal_tci.php' && p.body && p.body.action === action);

(async () => {
  const browser = await chromium.launch();
  let checks = 0;
  const ok = (cond, what) => { assert.ok(cond, what); checks++; };
  const eq = (a, b, what) => { assert.deepEqual(a, b, what); checks++; };
  try {
    // 1. Mara's chat: the way to the TCI in the sidebar, the team bridge as before; Mara's list without area.
    {
      const {ctx, tab, srv, errors} = await open(browser, 'app.html');
      ok(await shown(tab, '#sidebarPersonalTci'), 'chat: the personal TCI in the sidebar');
      eq(await tab.getAttribute('#sidebarPersonalTci', 'href'), 'app.html?area=tci', 'chat: the sidebar link');
      ok(await shown(tab, '#sidebarTeamBridge'), 'chat: the team bridge stays in the sidebar');
      ok(!(await shown(tab, '#tciHome')), 'chat: no TCI page on Mara\u2019s chat');
      ok(!(await shown(tab, '#sidebarMaraChat')), 'chat: no way back to Mara on her own chat');
      ok(await shown(tab, '#welcomeScreen'), 'chat: Mara\u2019s welcome');
      ok(srv.st.calls.some(c => c === 'GET /api/console_sessions.php?action=list'), 'chat: Mara\u2019s list has no area');
      ok(!srv.st.calls.some(c => /area=tci/.test(c)), 'chat: nothing of the TCI listed');
      eq(await tab.evaluate(() => document.documentElement.classList.contains('coreui-tci-mode')), false, 'chat: not in TCI mode');
      eq(await tab.locator('#tciEditDialog').isHidden(), true, 'chat: the dialogs stay closed');
      ok(!errors.length, 'chat: no page error ' + errors.join(' '));
      await ctx.close();
    }

    // 2. The phone: the middle tab is the TCI, the team bridge a tile in the areas.
    {
      const {ctx, tab, errors} = await open(browser, 'app.html', {viewport: {width: 390, height: 844}, mobile: true});
      ok(await shown(tab, '#appTabTci'), 'phone: the middle tab');
      eq(await tab.getAttribute('#appTabTci', 'href'), 'app.html?area=tci', 'phone: the middle tab leads to the TCI');
      eq(await tab.$$eval('#appTabs > *', l => l.map(n => n.id)), ['appTabHome', 'appTabTci', 'appTabAreas'], 'phone: Start, TCI, Bereiche');
      eq(await tab.getAttribute('#appTabHome', 'aria-current'), 'page', 'phone: Start is current on Mara\u2019s chat');
      ok(!(await tab.$('#appTabTeam')), 'phone: no team bridge tab any more');
      await tab.click('#appTabAreas');
      ok(await shown(tab, '#appAreas a.coreui-tile[href="team.html"]'), 'phone: the team bridge tile in the areas');
      ok(await sideways(tab) <= 0, 'phone: no sideways scrolling');
      ok(!errors.length, 'phone: no page error ' + errors.join(' '));
      await ctx.close();
    }

    // 3. The TCI's page without a TCI: the way to make one, no input row.
    const made = server();
    let {ctx, tab, srv, errors} = await open(browser, 'app.html?area=tci', {srv: made});
    ok(await tab.evaluate(() => document.documentElement.classList.contains('coreui-tci-mode')), 'tci: the mode is on');
    ok(await shown(tab, '#tciCreate'), 'tci: the way to make one');
    ok(!(await shown(tab, '#welcomeScreen')), 'tci: no Mara welcome');
    ok(!(await shown(tab, '#inputMessage')), 'tci: no input row without a TCI');
    ok(!srv.st.calls.some(c => /console_sessions\.php\?action=list/.test(c)), 'tci: no list without a TCI');
    eq(await text(tab, '.header-title'), 'PERSÖNLICHE TCI', 'tci: the header names the page');
    eq(await tab.getAttribute('#sidebarPersonalTci', 'aria-current'), 'page', 'tci: the sidebar marks the page');
    ok(!(await shown(tab, '#sidebarProjectsToggle')), 'tci: no projects in the sidebar');
    ok(!(await shown(tab, '#tciHome [data-ai-note]')), 'tci: no note about a TCI that is not there yet');
    if (shots) await tab.screenshot({path: path.join(shots, 'personal-tci-create.png')});
    await tab.click('#tciCreateBtn');
    ok(await shown(tab, '#tciEditDialog'), 'make: the dialog');
    eq(await text(tab, '#tciEditTitle'), 'Persönliche TCI erstellen', 'make: its title');
    eq(await text(tab, '#tciEditSave'), 'Erstellen', 'make: its button');
    await tab.click('#tciEditSave');
    eq(await text(tab, '#tciEditError'), 'Bitte gib einen Namen ein.', 'make: a name is needed');
    eq(posts(srv, 'save').length, 0, 'make: nothing sent without a name');
    await tab.fill('#tciName', 'Mara');
    await tab.click('#tciEditSave');
    await tab.waitForFunction(() => document.getElementById('tciEditError').textContent.length > 0 && document.getElementById('tciEditError').textContent !== 'Bitte gib einen Namen ein.');
    eq(await text(tab, '#tciEditError'), 'Diesen Namen trägt schon Mara. Bitte wähle einen anderen.', 'make: Mara\u2019s name is refused');
    // A picture before the TCI exists: cropped square, sent right after it is made.
    await tab.setInputFiles('#tciPictureFile', {name: 'nova.png', mimeType: 'image/png', buffer: PICTURE});
    await tab.waitForSelector('#profileCropDialog:not([hidden])');
    eq(await text(tab, '#profileCropTitle'), 'Bild der persönlichen TCI zuschneiden', 'picture: the crop names the TCI');
    eq(await tab.$$eval('[data-crop-ratio]', l => l.filter(b => !b.hidden).map(b => b.dataset.cropRatio)), ['1:1'], 'picture: square only');
    await tab.waitForFunction(() => /verschieben/.test(document.getElementById('profileCropStatus').textContent));
    await tab.click('#profileCropApply');
    await tab.waitForSelector('#profileCropDialog[hidden]', {state: 'attached'});
    eq(await text(tab, '#tciPictureNote'), 'Das Bild wird gespeichert, sobald du die TCI erstellst.', 'picture: kept until the TCI is made');
    ok(!srv.st.posts.some(p => p.raw), 'picture: not sent before the TCI exists');
    await tab.fill('#tciName', 'Nova <b>Test</b>');
    await tab.fill('#tciRole', 'Assistenz für Termine');
    await tab.fill('#tciInstructions', 'Antworte kurz.');
    eq(await text(tab, '#tciInstructionsCount'), '14 / 4000', 'make: the count of the instructions');
    await tab.check('#tciReadMemories');
    await tab.click('#tciEditSave');
    await tab.waitForSelector('#tciEditDialog[hidden]', {state: 'attached'});
    const save = posts(srv, 'save')[1];
    eq(save.body, {action: 'save', name: 'Nova <b>Test</b>', role: 'Assistenz für Termine', instructions: 'Antworte kurz.', read_account_memories: true}, 'make: what is sent');
    eq(save.csrf, 'tok-tci', 'make: with the CSRF token');
    const upload = srv.st.posts.find(p => p.raw);
    ok(upload && /name="action"\r\n\r\npicture/.test(upload.raw) && /name="file"; filename="nova.png"/.test(upload.raw), 'picture: sent after making');
    const crop = JSON.parse(/name="crop"\r\n\r\n([^\r]+)/.exec(upload.raw)[1]);
    ok(Math.abs(crop.w * 64 - crop.h * 48) <= 2 && crop.w > 0 && crop.x >= 0 && crop.x + crop.w <= 1.00001, 'picture: a square crop ' + JSON.stringify(crop));
    eq(upload.csrf, 'tok-tci', 'picture: with the CSRF token');
    // The page of the TCI: name as text, role, lead, the input row with its name.
    await tab.waitForFunction(() => document.getElementById('tciHomeName').textContent === 'Nova <b>Test</b>');
    eq(await tab.$$eval('#tciHome b', l => l.length), 0, 'page: the name is text, never HTML');
    eq(await text(tab, '#tciHomeRole'), 'Assistenz für Termine', 'page: the role');
    eq(await text(tab, '#tciHomeLead'), 'Ich bin Nova <b>Test</b>, deine persönliche TCI. Schreib mir, womit ich dir helfen kann.', 'page: the lead in the first person');
    ok(await shown(tab, '#inputMessage'), 'page: the input row');
    eq(await text(tab, '#tciHome [data-ai-note]'), 'Nova <b>Test</b> ist eine KI und kann Fehler machen. Bricht ein Lauf ab, tippe unter der Antwort auf ↻.', 'page: the note names the TCI');
    eq(await tab.getAttribute('#inputMessage', 'placeholder'), 'Schreibe eine Nachricht an Nova <b>Test</b>…', 'page: the placeholder names the TCI');
    await tab.waitForFunction(() => document.querySelector('#tciHomeAvatar img') && document.getElementById('tciHomeAvatar').classList.contains('has-image'));
    ok(true, 'page: the picture');
    ok(srv.st.calls.includes('GET /api/console_sessions.php?action=list&area=tci'), 'page: its own conversations');
    ok(/Persönliche TCI|Nova/.test(await tab.title()), 'page: the browser tab names it');
    eq(await text(tab, '#tciToast'), 'Deine persönliche TCI Nova <b>Test</b> ist erstellt.', 'make: the toast');
    if (shots) await tab.screenshot({path: path.join(shots, 'personal-tci-page.png')});

    // 4. Its chat: the first message makes a conversation of the TCI; a refusal names it.
    await tab.fill('#inputMessage', 'Hallo Nova');
    await tab.click('#btnSend');
    await tab.waitForFunction(() => /ist pausiert\. Setze sie fort/.test(document.getElementById('messagesInner').textContent));
    const create = srv.st.posts.find(p => p.file === '/api/console_sessions.php' && p.body && p.body.action === 'create');
    eq(create && create.body.area, 'tci', 'chat: the conversation belongs to the TCI');
    ok(create && !('project_id' in create.body), 'chat: never in a project');
    ok(/Nova <b>Test<\/b> ist pausiert\. Setze sie fort, um ihr wieder zu schreiben\./.test(await text(tab, '#messagesInner')), 'chat: the paused refusal names the TCI');
    ok(!(await shown(tab, '#tciHome')), 'chat: the start makes room for the conversation');
    eq(await tab.$$eval('#messagesInner .is-branch', l => l.length), 0, 'chat: no branching');
    await tab.click('#btnNewSession');
    await tab.waitForTimeout(300);
    ok(await shown(tab, '#tciHome'), 'chat: Neuer Chat shows the TCI\u2019s start again');

    // 5. The menu: home screen, pause and resume, edit, memories.
    await tab.click('#tciMenuBtn');
    ok(await shown(tab, '#tciMenu'), 'menu: opens');
    eq(await tab.$$eval('#tciMenu [data-tci-action]', l => l.filter(n => !n.hidden).map(n => n.textContent.trim().replace(/✓$/, ''))),
      ['Namen und Bild bearbeiten', 'Als Startbildschirm festlegen', 'Erinnerungen', 'Pausieren', 'Löschen'], 'menu: its items');
    eq(await tab.getAttribute('#tciMenuHome', 'aria-checked'), 'false', 'menu: not the home screen yet');
    await tab.click('#tciMenu [data-tci-action="home"]');
    await tab.waitForFunction(() => document.getElementById('tciMenuHome').getAttribute('aria-checked') === 'true');
    eq(posts(srv, 'home_screen')[0].body, {action: 'home_screen', on: true}, 'menu: home screen on');
    eq(await text(tab, '#tciToast'), 'Nova <b>Test</b> ist jetzt dein Startbildschirm.', 'menu: home screen toast');
    await tab.click('#tciMenuBtn');
    await tab.click('#tciMenu [data-tci-action="pause"]');
    await tab.waitForSelector('#tciPausedBar:not([hidden])');
    eq(await text(tab, '#tciPausedText'), 'Deine TCI Nova <b>Test</b> ist pausiert.', 'pause: the bar');
    ok(!(await shown(tab, '#inputMessage')), 'pause: no input row');
    eq(await text(tab, '#tciHomeState'), 'Pausiert', 'pause: the state at the name');
    ok(/ist pausiert und nimmt keine neuen Nachrichten an/.test(await text(tab, '#tciHomeLead')), 'pause: the lead says so');
    await tab.click('#tciMenuBtn');
    eq(await text(tab, '#tciMenuPauseLabel'), 'Fortsetzen', 'pause: the menu offers to resume');
    await tab.keyboard.press('Escape');
    ok(!(await shown(tab, '#tciMenu')), 'menu: Escape closes it');
    if (shots) await tab.screenshot({path: path.join(shots, 'personal-tci-paused.png')});
    await tab.click('#tciResumeBtn');
    await tab.waitForSelector('#tciPausedBar[hidden]', {state: 'attached'});
    ok(await shown(tab, '#inputMessage'), 'resume: the input row is back');
    eq(posts(srv, 'pause').length + posts(srv, 'resume').length, 2, 'pause and resume sent');
    // Edit: the form holds the values; a picture of an existing TCI goes up at once.
    await tab.click('#tciMenuBtn');
    await tab.click('#tciMenu [data-tci-action="edit"]');
    eq(await text(tab, '#tciEditTitle'), 'Namen und Bild bearbeiten', 'edit: its title');
    eq(await tab.inputValue('#tciName'), 'Nova <b>Test</b>', 'edit: the name');
    eq(await tab.inputValue('#tciInstructions'), 'Antworte kurz.', 'edit: the instructions');
    eq(await tab.isChecked('#tciReadMemories'), true, 'edit: the memory choice');
    ok(await shown(tab, '#tciPictureDelete'), 'edit: the picture can be removed');
    await tab.fill('#tciName', 'Nova');
    await tab.fill('#tciRole', '');
    await tab.uncheck('#tciReadMemories');
    await tab.click('#tciEditSave');
    await tab.waitForSelector('#tciEditDialog[hidden]', {state: 'attached'});
    eq(posts(srv, 'save').slice(-1)[0].body, {action: 'save', name: 'Nova', role: '', instructions: 'Antworte kurz.', read_account_memories: false}, 'edit: what is sent');
    eq(await text(tab, '#tciHomeName'), 'Nova', 'edit: the new name');
    eq(await text(tab, '#tciHomeRole'), 'Persönliche TCI', 'edit: without a role it says what it is');
    // Memories: its own only, written as text, deletable.
    await tab.click('#tciMenuBtn');
    await tab.click('#tciMenu [data-tci-action="memories"]');
    await tab.waitForFunction(() => document.querySelectorAll('#tciMemoriesList li').length === 2);
    ok(srv.st.calls.includes('GET /api/memories.php?area=tci&limit=250'), 'memories: its own');
    eq(await tab.$$eval('#tciMemoriesList b', l => l.length), 0, 'memories: text, never HTML');
    ok(/Das hat sich Nova über dich gemerkt\./.test(await text(tab, '#tciMemoriesLead')), 'memories: the lead names it');
    await tab.click('#tciMemoriesList li:first-child .tci-memory-delete');
    await tab.waitForFunction(() => document.querySelectorAll('#tciMemoriesList li').length === 1);
    const memDel = srv.st.posts.find(p => p.file === '/api/memories.php');
    eq([memDel.body, memDel.csrf], [{action: 'delete', id: 41}, 'tok-tci'], 'memories: delete sends the id with the token');
    await tab.keyboard.press('Escape');
    ok(!(await shown(tab, '#tciMemoriesDialog')), 'memories: Escape closes');

    // 6. Delete: only with the name; afterwards the way to make one again.
    await tab.click('#tciMenuBtn');
    await tab.click('#tciMenu [data-tci-action="delete"]');
    ok(/Nova wird mit allen Unterhaltungen, Erinnerungen und dem Bild endgültig gelöscht\./.test(await text(tab, '#tciDeleteText')), 'delete: what goes');
    eq(await tab.isDisabled('#tciDeleteOk'), true, 'delete: not without the name');
    await tab.fill('#tciDeleteName', 'Nov');
    eq(await tab.isDisabled('#tciDeleteOk'), true, 'delete: not with a wrong name');
    await tab.fill('#tciDeleteName', 'nova');
    eq(await tab.isDisabled('#tciDeleteOk'), false, 'delete: the name in any case');
    if (shots) await tab.screenshot({path: path.join(shots, 'personal-tci-delete.png')});
    await tab.click('#tciDeleteOk');
    await tab.waitForSelector('#tciCreate:not([hidden])');
    eq(posts(srv, 'delete')[0].body, {action: 'delete', confirm_name: 'nova'}, 'delete: sent with the name');
    eq(await text(tab, '#tciToast'), 'Deine TCI Nova wurde gelöscht.', 'delete: the toast');
    ok(!(await shown(tab, '#inputMessage')), 'delete: no input row afterwards');
    ok(!errors.length, 'tci: no page error ' + errors.join(' '));
    await ctx.close();

    // 7. The home screen: opening CoreAI (a new tab, a typed address, after signing in) opens the TCI's page;
    //    moving inside CoreAI, the way back to Mara (#mara), a reload and a link to a chat keep Mara's chat.
    //    Nothing is stored on the device for it.
    {
      const tci = {id: 'tci_0123456789abcdef01234567', name: 'Nova', role: '', instructions: '', status: 'active', paused: false,
        home_screen: true, read_account_memories: false, avatar_url: null};
      const o = await open(browser, 'app.html', {server: {tci}});
      await o.tab.waitForURL(/area=tci/);
      ok(/\/app\.html\?area=tci$/.test(o.tab.url()), 'home: a new tab opens the TCI\u2019s page');
      await o.tab.waitForFunction(() => document.getElementById('tciHomeName').textContent === 'Nova');
      ok(await shown(o.tab, '#sidebarMaraChat'), 'home: the way back to Mara in the sidebar');
      eq(await o.tab.getAttribute('#sidebarMaraChat', 'href'), 'app.html#mara', 'home: it keeps Mara\u2019s chat');
      await Promise.all([o.tab.waitForURL(/\/app\.html(#mara)?$/), o.tab.click('#sidebarMaraChat')]);
      await o.tab.waitForTimeout(900);
      ok(/\/app\.html$/.test(o.tab.url()), 'home: Maras Chat stays with Mara, the mark is gone ' + o.tab.url());
      ok(await shown(o.tab, '#welcomeScreen') && !(await shown(o.tab, '#sidebarMaraChat')), 'home: Mara\u2019s welcome, no way back to herself');
      await o.tab.reload();
      await o.tab.waitForTimeout(900);
      ok(/\/app\.html$/.test(o.tab.url()), 'home: a reload keeps Mara\u2019s chat');
      await o.tab.goto('https://coreui.test/app.html?area=tci');
      await o.tab.waitForTimeout(700);
      await Promise.all([o.tab.waitForURL(/\/app\.html$/), o.tab.evaluate(() => { location.href = 'app.html'; })]);
      await o.tab.waitForTimeout(900);
      ok(/\/app\.html$/.test(o.tab.url()), 'home: a link inside CoreAI keeps Mara\u2019s chat');
      await o.tab.goto('https://coreui.test/protocols.html');
      await o.tab.goto('https://coreui.test/app.html', {referer: 'https://coreui.test/protocols.html'});
      await o.tab.waitForTimeout(900);
      ok(/\/app\.html$/.test(o.tab.url()), 'home: coming from another page of CoreAI keeps Mara\u2019s chat');
      await o.tab.goto('https://coreui.test/app.html', {referer: 'https://coreui.test/login.html'});
      await o.tab.waitForURL(/area=tci/);
      ok(true, 'home: after signing in the TCI\u2019s page opens');
      await o.tab.goto('https://coreui.test/team.html');
      await o.tab.goto('https://coreui.test/app.html');
      await o.tab.waitForURL(/area=tci/);
      ok(true, 'home: a typed address opens the TCI\u2019s page');
      await o.tab.goto('https://coreui.test/app.html?session=cs_tcitest1', {referer: 'https://coreui.test/login.html'});
      await o.tab.waitForTimeout(900);
      ok(!/area=tci/.test(o.tab.url()), 'home: a link to a chat keeps that chat');
      ok(await o.tab.evaluate(() => { try { return sessionStorage.length === 0; } catch (e) { return true; } }), 'home: nothing in the session storage');
      ok(!o.errors.length, 'home: no page error ' + o.errors.join(' '));
      await o.ctx.close();
      const p = await open(browser, 'app.html?area=tci', {server: {tci}, viewport: {width: 390, height: 844}, mobile: true});
      await Promise.all([p.tab.waitForURL(/\/app\.html(#mara)?$/), p.tab.click('#appTabHome')]);
      await p.tab.waitForTimeout(900);
      ok(/\/app\.html$/.test(p.tab.url()), 'home: the Start tab stays with Mara ' + p.tab.url());
      await p.ctx.close();
      const off = await open(browser, 'app.html', {server: {tci: Object.assign({}, tci, {home_screen: false})}});
      ok(/\/app\.html$/.test(off.tab.url()) && await shown(off.tab, '#welcomeScreen'), 'home: without the choice Mara\u2019s chat opens');
      await off.ctx.close();
    }

    // 8. Not available: switched off (with and without a TCI), a guest, the migration missing.
    {
      const tci = {id: 'tci_0123456789abcdef01234567', name: 'Nova', role: 'Test', instructions: '', status: 'active', paused: false,
        home_screen: false, read_account_memories: false, avatar_url: null};
      let o = await open(browser, 'app.html?area=tci', {server: {reason: 'personal_tci_disabled'}});
      eq(await text(o.tab, '#tciUnavailable'), 'Die persönliche TCI ist auf diesem Server ausgeschaltet. Der Inhaber kann sie in Admin Core einschalten.', 'off: says why');
      ok(!(await shown(o.tab, '#tciCreate')) && !(await shown(o.tab, '#inputMessage')), 'off: nothing to make or write');
      await o.ctx.close();
      o = await open(browser, 'app.html?area=tci', {server: {reason: 'personal_tci_disabled', tci}});
      ok(await shown(o.tab, '#tciHomeHead') && !(await shown(o.tab, '#inputMessage')), 'off with a TCI: its name, no input row');
      await o.tab.click('#tciMenuBtn');
      eq(await o.tab.$$eval('#tciMenu [data-tci-action]', l => l.filter(n => !n.hidden).map(n => n.getAttribute('data-tci-action'))), ['delete'], 'off with a TCI: only delete');
      ok(!o.srv.st.calls.some(c => /console_sessions\.php\?action=list/.test(c)), 'off with a TCI: no list');
      await o.ctx.close();
      o = await open(browser, 'app.html?area=tci', {server: {reason: 'guest_not_allowed', guest: true}, viewport: {width: 390, height: 844}, mobile: true});
      eq(await text(o.tab, '#tciUnavailable'), 'Gastzugänge haben keine persönliche TCI.', 'guest: says why');
      await o.ctx.close();
      o = await open(browser, 'app.html', {server: {reason: 'guest_not_allowed', guest: true}, viewport: {width: 390, height: 844}, mobile: true});
      ok(!(await shown(o.tab, '#appTabTci')), 'guest: no TCI tab');
      ok(!(await o.tab.evaluate(() => !document.querySelector('[data-coreui-tci-link].coreui-side-link-row').hidden)), 'guest: no TCI row in the sidebar');
      await o.ctx.close();
      o = await open(browser, 'app.html?area=tci', {server: {reason: 'migration_required'}});
      ok(/Migration 075/.test(await text(o.tab, '#tciUnavailable')), 'migration: says what is missing');
      ok(!o.errors.length, 'not available: no page error ' + o.errors.join(' '));
      await o.ctx.close();
    }

    // 9. The phone on the TCI's page: the middle tab is current, Start goes to Mara, the areas, no sideways scrolling.
    {
      const tci = {id: 'tci_0123456789abcdef01234567', name: 'Nova', role: 'Assistenz', instructions: '', status: 'active', paused: false,
        home_screen: false, read_account_memories: false, avatar_url: null};
      for (const scheme of ['light', 'dark']) {
        const o = await open(browser, 'app.html?area=tci', {server: {tci}, viewport: {width: 390, height: 844}, mobile: true, scheme});
        eq(await o.tab.getAttribute('#appTabTci', 'aria-current'), 'page', 'phone tci: the middle tab is current ' + scheme);
        eq(await o.tab.getAttribute('#appTabHome', 'aria-current'), null, 'phone tci: Start is not ' + scheme);
        ok(await sideways(o.tab) <= 0, 'phone tci: no sideways scrolling ' + scheme);
        const head = await o.tab.locator('#tciHomeAvatar').boundingBox();
        ok(head && head.x >= 0 && head.x + head.width <= 390, 'phone tci: the picture fits ' + scheme);
        if (shots) await o.tab.screenshot({path: path.join(shots, 'personal-tci-phone-' + scheme + '.png')});
        await o.tab.click('#appTabAreas');
        ok(await shown(o.tab, '#appAreas'), 'phone tci: the areas ' + scheme);
        ok(!(await shown(o.tab, '#appTileProjects')), 'phone tci: no projects tile ' + scheme);
        await o.tab.click('#appTabTci');
        ok(!(await shown(o.tab, '#appAreas')), 'phone tci: the middle tab closes the areas ' + scheme);
        if (scheme === 'light') {
          await o.tab.click('#appTabHome');
          await o.tab.waitForURL(/\/app\.html(#mara)?$/);
          ok(true, 'phone tci: Start leads to Mara\u2019s chat');
        }
        ok(!o.errors.length, 'phone tci: no page error ' + o.errors.join(' '));
        await o.ctx.close();
      }
    }

    // 10. The team bridge page: the middle tab leads to the TCI, the bridge is a tile in the areas.
    {
      const o = await open(browser, 'team.html', {viewport: {width: 390, height: 844}, mobile: true});
      eq(await o.tab.getAttribute('#teamTabTci', 'href'), 'app.html?area=tci', 'team: the middle tab');
      ok(!(await o.tab.$('#teamTabChat')), 'team: no team bridge tab any more');
      eq(await o.tab.getAttribute('#teamTabAreas', 'aria-current'), 'page', 'team: the areas tab is current');
      await o.tab.click('#teamTabAreas');
      await o.tab.waitForSelector('#teamAreas:not([hidden])');
      eq(await o.tab.getAttribute('#teamTabAreas', 'aria-expanded'), 'true', 'team: the areas open');
      await o.tab.click('#teamTileChat');
      await o.tab.waitForSelector('#teamChat:not([hidden])');
      ok(true, 'team: the tile Team-Brücke leads back');
      await o.tab.setViewportSize({width: 1280, height: 860});
      eq(await o.tab.getAttribute('#teamSideTci', 'href'), 'app.html?area=tci', 'team: the TCI in the sidebar');
      ok(!o.errors.length, 'team: no page error ' + o.errors.join(' '));
      await o.ctx.close();
    }

    // 11. English.
    {
      const o = await open(browser, 'app.html?area=tci', {lang: 'en'});
      await o.tab.waitForFunction(() => /Create personal TCI/.test(document.getElementById('tciCreateBtn').textContent));
      eq(await text(o.tab, '#tciCreate h2'), 'Your personal TCI', 'en: the heading');
      await o.tab.click('#tciCreateBtn');
      await o.tab.fill('#tciName', 'Nova');
      await o.tab.click('#tciEditSave');
      await o.tab.waitForSelector('#tciEditDialog[hidden]', {state: 'attached'});
      await o.tab.waitForFunction(() => /^I am Nova, your personal TCI\./.test(document.getElementById('tciHomeLead').textContent));
      eq(await o.tab.getAttribute('#inputMessage', 'placeholder'), 'Write a message to Nova…', 'en: the placeholder');
      await o.tab.click('#tciMenuBtn');
      eq(await o.tab.$$eval('#tciMenu [data-tci-action]', l => l.map(n => n.textContent.trim().replace(/✓$/, ''))),
        ['Edit name and picture', 'Set as home screen', 'Memories', 'Pause', 'Delete'], 'en: the menu');
      ok(!o.errors.length, 'en: no page error ' + o.errors.join(' '));
      await o.ctx.close();
    }

    // 12. Admin Core: the owner's switch; an admin never sees it.
    {
      const o = await open(browser, 'admin/index.html#admin-betrieb', {server: {level: 0}});
      await o.tab.waitForSelector('#personalTciCard:not([hidden])', {state: 'attached'});
      eq(await text(o.tab, '#personalTciStatus'), 'Eingeschaltet · 3 Konten haben eine persönliche TCI', 'admin: the state');
      eq(await o.tab.isChecked('#personalTciEnabled'), true, 'admin: on');
      await o.tab.evaluate(() => { const b = document.getElementById('personalTciEnabled'); b.checked = false; });
      await o.tab.evaluate(() => document.getElementById('personalTciForm').requestSubmit());
      await o.tab.waitForFunction(() => /ausgeschaltet/.test(document.getElementById('personalTciHint').textContent));
      const p = o.srv.st.posts.find(x => x.file === '/api/admin.php');
      eq([p.body, p.csrf], [{enabled: false}, 'tok-admin'], 'admin: sends the switch with the token');
      eq(await text(o.tab, '#personalTciStatus'), 'Ausgeschaltet · 3 Konten haben eine persönliche TCI', 'admin: the new state');
      ok(!(await o.tab.evaluate(() => /Nova|Test Person/.test(document.getElementById('personalTciCard').textContent))), 'admin: no names');
      await o.ctx.close();
      const a = await open(browser, 'admin/index.html#admin-betrieb', {server: {level: 1}});
      await a.tab.waitForTimeout(400);
      eq(await a.tab.locator('#personalTciCard').isHidden(), true, 'admin: an admin does not see the card');
      await a.ctx.close();
    }
    console.log('personal-tci-ui-selftest: PASS (' + checks + ' checks)');
  } finally {
    await browser.close();
  }
})().catch(err => { console.error('personal-tci-ui-selftest: FAIL ' + (err && err.stack || err)); process.exit(1); });
