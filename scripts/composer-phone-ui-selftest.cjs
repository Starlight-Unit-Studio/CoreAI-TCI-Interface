'use strict';
// CoreAI 0.9.63: the input box on the phone, after the reference screenshots (js/coreui-composer-phone.js).
// A real browser on the real chat page with synthetic data: below 900 pixels one box with the text
// on top and plus, the Core with its thinking level, microphone and send below it; the thinking bar
// above the box; the Core list from the bottom edge with check mark, folded external Cores, legend
// and Fertig; compressing in the chat menu; on a project's page the windows open below the box and
// Fertig stays reachable. On the PC the line below the box stays as it was.
const {chromium} = require('playwright');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const root = path.resolve(__dirname, '..');
const types = {'.css': 'text/css', '.js': 'text/javascript', '.png': 'image/png', '.svg': 'image/svg+xml',
  '.woff2': 'font/woff2', '.html': 'text/html', '.webp': 'image/webp', '.jpg': 'image/jpeg', '.json': 'application/json'};
const CHATS = [{id: 'cs_phone01', title: 'Testgespräch', updated_at: '2026-12-29T18:00:00+01:00',
  last_message_at: '2026-12-29T18:00:00+01:00', message_count: 2}];
const MESSAGES = [
  {id: 11, message: 'Was ist ein Changelog?', character_name: 'Test', is_ember: false, created_at: '2026-12-29T18:00:00+01:00'},
  {id: 12, message: 'Eine Liste, in der für jede Version steht, was sich geändert hat.', character_name: 'ember', is_ember: true,
    created_at: '2026-12-29T18:00:05+01:00'},
];
const MODELS = {ok: true, default_model: 'ember-coreui:e4b', default_label: 'TCI Core Normal',
  models: [{name: 'ember-coreui:e2b', parameter_size: '5.1B'}, {name: 'ember-coreui:e4b', parameter_size: '8B', mara: true},
    {name: 'ember-coreui:12b', parameter_size: '12B'}],
  external: [{name: 'extern:partner-a', label: 'Partner Core A', provider: 'Testanbieter'}]};
const PROJECT = {id: '0123456789abcdef0123456789abcdef', name: 'Testprojekt', description: '', instructions: '',
  memory_scope: 'project', pinned: false, created_at: '2026-12-01 10:00:00', updated_at: '2026-12-01 10:00:00'};
const LABELS = {'ember-coreui:12b': 'TCI Core Plus', 'ember-coreui:e2b': 'TCI Core Schnell', 'extern:partner-a': 'Partner Core A'};

function server() {
  const st = {override: '', level: 'medium', thinking: true, writes: [], compact: 0};
  return {st, handle(method, url, body) {
    const file = url.pathname;
    if (file === '/api/auth.php') return {ok: true, user_id: 1, csrf_token: 'token', display_name: 'Test', assistant_name: 'Mara'};
    if (file === '/api/storage.php') {
      const key = url.searchParams.get('key');
      if (key === 'stu_active_character_id') return {ok: true, value: 'c1'};
      if (key === 'stu_characters') return {ok: true, value: JSON.stringify([{id: 'c1', name: 'Test'}])};
      return {ok: true, value: null};
    }
    if (file === '/api/user_settings.php') {
      if (method === 'POST') {
        st.writes.push(body);
        if (body.action === 'core') {
          st.override = String(body.model_override || '');
          return {ok: true, model_override: st.override, model: st.override || MODELS.default_model, label: LABELS[st.override] || '',
            preload: st.override.startsWith('extern:') ? 'external' : 'loaded'};
        }
        if (body.action === 'general') { st.level = body.settings.thinking_level; return {ok: true}; }
        if (body.action === 'thinking') { st.thinking = body.thinking_enabled === true; return {ok: true, thinking_enabled: st.thinking}; }
        return {ok: false, error: 'unknown_action'};
      }
      if (url.searchParams.get('core_status')) return {ok: true, loaded: ['ember-coreui:e4b']};
      if (url.searchParams.get('general')) return {ok: true, available: true, model: st.override || MODELS.default_model, csrf_token: 'token',
        reasoning: {levels: ['low', 'medium', 'high'], default_level: 'medium'}, general: {thinking_level: st.level}};
      return {ok: true, settings: {thinking_enabled: st.thinking, model_override: st.override}, default_model: MODELS.default_model,
        default_label: MODELS.default_label, csrf_token: 'token', permission_level: 1};
    }
    if (file === '/api/models.php') return MODELS;
    if (file === '/api/voice_input.php') return {ok: true, allowed: true, hears: true, ready: true, dictation: true, max_seconds: 120, csrf_token: 'token'};
    if (file === '/api/console_actions.php' && url.searchParams.get('action') === 'compact_status') { st.compact++; return {ok: true, folded: 0, has_archive: false}; }
    if (file === '/api/console_sessions.php' && url.searchParams.get('action') === 'list') return {ok: true, sessions: CHATS};
    if (file === '/api/console_sessions.php' && url.searchParams.get('action') === 'projects') return {ok: true, csrf_token: 'token', projects: [PROJECT]};
    if (file === '/api/console_messages.php') return {ok: true, session_id: url.searchParams.get('session_id'), messages: MESSAGES,
      last_id: 12, oldest_id: 11, has_more_before: false};
    if (file === '/api/skill_packages.php') return {ok: true, options: [], chosen: []};
    return {ok: true};
  }};
}

async function open(browser, {viewport, mobile, locale}) {
  const srv = server();
  const context = await browser.newContext({viewport, isMobile: !!mobile, hasTouch: !!mobile, locale: locale || 'de-DE'});
  await context.route('https://coreui.test/**', route => {
    const req = route.request();
    const url = new URL(req.url());
    if (url.pathname.startsWith('/api/')) {
      let body = null;
      try { body = req.method() === 'POST' ? JSON.parse(req.postData() || '{}') : null; } catch (e) { body = {}; }
      return route.fulfill({contentType: 'application/json', body: JSON.stringify(srv.handle(req.method(), url, body))});
    }
    const local = path.join(root, decodeURIComponent(url.pathname));
    if (local.startsWith(root + path.sep) && fs.existsSync(local) && fs.statSync(local).isFile()) {
      return route.fulfill({contentType: types[path.extname(local)] || 'application/octet-stream', body: fs.readFileSync(local)});
    }
    return route.fulfill({status: 404, body: ''});
  });
  const page = await context.newPage();
  const errors = [];
  page.on('pageerror', e => errors.push(e.message));
  await page.goto('https://coreui.test/app.html?session=cs_phone01');
  await page.waitForFunction(() => window.CoreUIReasoningEffort && window.CoreUIReasoningEffort.instance
    && window.CoreUIReasoningEffort.instance.state().ready && document.getElementById('composerCoreLevel').textContent !== ''
    && !/Lädt|Loading/.test(document.getElementById('composerCoreLevel').textContent));
  await page.waitForFunction(() => document.querySelector('#coreModeList .core-mode-option'));
  return {context, page, srv, errors};
}

// Several boxes are measured in one step, so a page that scrolls in between cannot tear them apart.
const rects = (page, ...sels) => page.evaluate(list => list.map(s => {
  const el = document.querySelector(s);
  if (!el) return null;
  const r = el.getBoundingClientRect(), cs = getComputedStyle(el);
  return {shown: el.getClientRects().length > 0 && cs.visibility !== 'hidden', left: r.left, right: r.right, top: r.top,
    bottom: r.bottom, width: r.width, height: r.height, position: cs.position};
}), sels);
const rect = async (page, sel) => (await rects(page, sel))[0];
const text = (page, sel) => page.evaluate(s => document.querySelector(s).textContent.trim(), sel);
const focused = page => page.evaluate(() => document.activeElement && document.activeElement.id);

(async () => {
  const browser = await chromium.launch({headless: true,
    ...(process.env.COREAI_BROWSER_EXECUTABLE ? {executablePath: process.env.COREAI_BROWSER_EXECUTABLE} : {})});
  try {
    // --- Phone ---------------------------------------------------------------------------------------------
    let {context, page, srv, errors} = await open(browser, {viewport: {width: 412, height: 915}, mobile: true});
    await page.waitForSelector('#btnMic');
    assert.equal((await rect(page, '#composerHint')).shown, false, 'the line below the box is gone on the phone');
    for (const id of ['#reasonEffortChip', '#coreModeChip', '#coreLegendBtn', '#compactBtn']) {
      assert.equal((await rect(page, id)).shown, false, id + ' is not shown on the phone');
    }
    const inner = await rect(page, '.composer-inner');
    const field = await rect(page, '.composer-field');
    const parts = {plus: await rect(page, '#btnAttach'), core: await rect(page, '#composerCoreBtn'),
      mic: await rect(page, '#btnMic'), send: await rect(page, '.composer-inner > .composer-send:not([hidden])')};
    assert.ok(field.width >= inner.width - 4, 'the text has the full width of the box: ' + JSON.stringify({field, inner}));
    for (const [name, part] of Object.entries(parts)) {
      assert.ok(part && part.shown, name + ' is shown');
      assert.ok(part.top >= field.bottom - 1 && part.bottom <= inner.bottom + 1, name + ' sits in the row below the text');
    }
    assert.ok(parts.plus.right <= parts.core.left && parts.core.right <= parts.mic.left && parts.mic.right <= parts.send.left + 1,
      'plus, Core, microphone and send in this order: ' + JSON.stringify(parts));
    const composer = await rect(page, 'footer.composer');
    assert.ok(composer.height <= 104, 'the input area is lower than the old box with its line (110 pixels): ' + composer.height);
    assert.equal(await text(page, '#composerCoreName'), await text(page, '#coreModeName'), 'the Core name mirrors the Core picker');
    assert.equal(await text(page, '#composerCoreName'), 'Core Normal');
    assert.equal(await text(page, '#composerCoreLevel'), 'Mittel', 'the thinking level mirrors the thinking chip');
    assert.equal(await page.getAttribute('#composerCoreBtn', 'aria-label'), 'Core Normal, Denken: Mittel. Denken und Core wählen');
    assert.equal(await page.getAttribute('#composerCoreBtn', 'aria-expanded'), 'false');

    // The thinking bar opens above the box, with the Core and its level above the bar.
    await page.tap('#composerCoreBtn');
    await page.waitForSelector('#reasonEffortMenu:not([hidden])');
    assert.equal(await page.getAttribute('#composerCoreBtn', 'aria-expanded'), 'true');
    const bar = await rect(page, '#reasonEffortMenu');
    assert.ok(bar.bottom <= inner.top && bar.left >= 0 && bar.right <= 412 && bar.top >= 0, 'the bar sits above the box: ' + JSON.stringify(bar));
    for (const sel of ['#reasonEffortMenu .reason-effort-head', '#reasonEffortIntro', '#reasonEffortValue', '#reasonEffortNote']) {
      assert.equal((await rect(page, sel)).shown, false, sel + ' is not shown in the bar');
    }
    assert.equal((await rect(page, '#reasonEffortCore')).shown, true);
    assert.equal(await text(page, '#reasonEffortCoreName'), 'Core Normal');
    assert.equal(await text(page, '#reasonEffortCoreLevel'), 'Mittel');
    assert.deepEqual(await page.$$eval('#reasonEffortScale span', l => l.map(x => x.textContent)), ['Aus', 'Gering', 'Mittel', 'Hoch']);
    const slider = await rect(page, '#reasonEffortSlider');
    await page.touchscreen.tap(slider.right - 12, slider.top + slider.height / 2);
    await page.waitForFunction(() => document.getElementById('composerCoreLevel').textContent === 'Hoch');
    assert.deepEqual(srv.st.writes.filter(w => w.action === 'general').map(w => w.settings.thinking_level), ['high'], 'a tap on the bar saves the level');
    assert.equal(await text(page, '#reasonEffortCoreLevel'), 'Hoch');
    assert.equal(await page.isVisible('#reasonEffortMenu'), true, 'the bar stays open after saving');
    await page.tap('#composerCoreBtn');
    await page.waitForSelector('#reasonEffortMenu', {state: 'hidden'});
    assert.equal(await page.getAttribute('#composerCoreBtn', 'aria-expanded'), 'false', 'a second tap closes the bar');

    // A tap on the Core in the bar opens the Core list from the bottom edge.
    await page.tap('#composerCoreBtn');
    await page.waitForSelector('#reasonEffortMenu:not([hidden])');
    await page.tap('#reasonEffortCore');
    await page.waitForSelector('#coreModeMenu:not([hidden])');
    assert.equal(await page.isHidden('#reasonEffortMenu'), true, 'the bar closes when the list opens');
    let sheet = await rect(page, '#coreModeMenu');
    const box = await rect(page, 'footer.composer');
    assert.ok(sheet.position === 'fixed' && sheet.left === 0 && Math.round(sheet.right) === 412 && Math.round(sheet.bottom) === Math.round(box.bottom)
      && sheet.top > 0, 'the list opens as a sheet from the bottom edge, like the plus menu: ' + JSON.stringify(sheet));
    assert.equal(await text(page, '#coreModeTitle'), 'Core auswählen');
    assert.equal((await rect(page, '#coreModeTitle')).shown, true);
    assert.equal((await rect(page, '#coreModeListLabel')).shown, false, 'the title stands in for the kicker');
    assert.equal(await page.getAttribute('#coreModeMenu [aria-checked="true"]', 'data-value'), '', 'the standard Core is chosen');
    assert.equal(await text(page, '#coreModeMenu [aria-checked="true"] .core-mode-check'), '✓', 'a check mark at the chosen Core');
    assert.equal((await rect(page, '#coreModeExternalToggle')).shown, true);
    assert.equal(await page.getAttribute('#coreModeExternalToggle', 'aria-expanded'), 'false');
    assert.equal((await rect(page, '#coreModeExternalList')).shown, false, 'the external Cores are folded away');
    assert.equal((await rect(page, '#coreModeLegend')).shown, true);
    assert.equal((await rect(page, '#coreModeDone')).shown, true);
    assert.equal(await text(page, '#coreModeDone'), 'Fertig');

    // Choosing keeps the list open with the check mark at the new Core; the box shows it.
    await page.tap('#coreModeList [data-value="ember-coreui:12b"]');
    await page.waitForFunction(() => document.getElementById('composerCoreName').textContent === 'Core Plus');
    assert.deepEqual(srv.st.writes.filter(w => w.action === 'core').map(w => w.model_override), ['ember-coreui:12b']);
    assert.equal(await page.isVisible('#coreModeMenu'), true, 'the list stays open after choosing');
    assert.equal(await page.getAttribute('#coreModeMenu [aria-checked="true"]', 'data-value'), 'ember-coreui:12b');
    await page.tap('#coreModeDone');
    await page.waitForSelector('#coreModeMenu', {state: 'hidden'});
    assert.equal(await focused(page), 'composerCoreBtn', 'Fertig closes the list and goes back to the box');
    assert.equal(await page.getAttribute('#composerCoreBtn', 'aria-expanded'), 'false');

    // Unfolding the external Cores, choosing one: the next time the list opens they are unfolded.
    await page.tap('#composerCoreBtn');
    await page.tap('#reasonEffortCore');
    await page.waitForSelector('#coreModeMenu:not([hidden])');
    await page.tap('#coreModeExternalToggle');
    assert.equal(await page.getAttribute('#coreModeExternalToggle', 'aria-expanded'), 'true');
    assert.equal((await rect(page, '#coreModeExternalList')).shown, true, 'a tap unfolds the external Cores');
    await page.tap('#coreModeExternalList [data-value="extern:partner-a"]');
    await page.waitForFunction(() => /Partner Core A/.test(document.getElementById('composerCoreName').textContent));
    await page.tap('#coreModeDone');
    await page.waitForSelector('#coreModeMenu', {state: 'hidden'});
    await page.tap('#composerCoreBtn');
    await page.tap('#reasonEffortCore');
    await page.waitForSelector('#coreModeMenu:not([hidden])');
    assert.equal(await page.getAttribute('#coreModeExternalToggle', 'aria-expanded'), 'true', 'a chosen external Core keeps its group unfolded');
    assert.equal((await rect(page, '#coreModeExternalList')).shown, true);

    // The legend from the list, as a sheet too, with its own Fertig.
    await page.tap('#coreModeLegend');
    await page.waitForSelector('#coreLegend:not([hidden])');
    assert.equal(await page.isHidden('#coreModeMenu'), true, 'the list closes when the legend opens');
    sheet = await rect(page, '#coreLegend');
    assert.ok(sheet.position === 'fixed' && sheet.left === 0 && Math.round(sheet.right) === 412, 'the legend opens as a sheet: ' + JSON.stringify(sheet));
    // The legend is longer than its sheet; Fertig stays at the lower edge without scrolling.
    const legendScroll = await page.evaluate(() => { const l = document.getElementById('coreLegend'); return {top: l.scrollTop, more: l.scrollHeight - l.clientHeight}; });
    assert.ok(legendScroll.top === 0 && legendScroll.more > 100, 'the legend scrolls inside its sheet: ' + JSON.stringify(legendScroll));
    let legendDone = await rect(page, '#coreLegendDone');
    assert.ok(legendDone.shown && legendDone.top >= sheet.top && legendDone.bottom <= sheet.bottom + 1 && legendDone.bottom >= sheet.bottom - 2,
      'Fertig stands at the lower edge of the legend without scrolling: ' + JSON.stringify({legendDone, sheet}));
    await page.tap('#coreLegendDone');
    await page.waitForSelector('#coreLegend', {state: 'hidden'});
    assert.equal(await focused(page), 'composerCoreBtn');

    // Escape closes the bar and goes back to the Core in the box (the chips below the box are hidden).
    await page.tap('#composerCoreBtn');
    await page.waitForSelector('#reasonEffortMenu:not([hidden])');
    await page.focus('#reasonEffortSlider');
    assert.equal(await focused(page), 'reasonEffortSlider');
    await page.keyboard.press('Escape');
    await page.waitForSelector('#reasonEffortMenu', {state: 'hidden'});
    await page.waitForFunction(() => document.activeElement && document.activeElement.id === 'composerCoreBtn');
    assert.equal(await page.getAttribute('#composerCoreBtn', 'aria-expanded'), 'false');

    // Compressing from the chat menu: the same window, above the box.
    await page.tap('#chatMenuBtn');
    await page.waitForSelector('#chatMenu:not([hidden])');
    assert.equal(await page.isVisible('[data-chat-action="compact"]'), true);
    await page.tap('[data-chat-action="compact"]');
    await page.waitForSelector('#compactMenu:not([hidden])');
    await page.waitForFunction(() => document.getElementById('compactStatus').textContent !== '');
    const compact = await rect(page, '#compactMenu');
    assert.ok(compact.bottom <= inner.top && compact.left >= 0 && compact.right <= 412, 'the compress window sits above the box: ' + JSON.stringify(compact));
    assert.equal(srv.st.compact, 1, 'the window asked for the compress state once');
    assert.equal(await page.evaluate(() => document.documentElement.scrollWidth), 412, 'no sideways scrolling');
    assert.deepEqual(errors, []);
    await context.close();

    // --- Phone on a project's page: the box sits higher, the windows open below it and Fertig stays reachable ---
    // (Opened through the project list's own call once the chat has loaded, as a tap in the sidebar does.)
    ({context, page, srv, errors} = await open(browser, {viewport: {width: 412, height: 915}, mobile: true}));
    await page.evaluate(id => window.CoreAIProjects.openProject(id), PROJECT.id);
    await page.waitForFunction(() => document.body.classList.contains('project-home-active') && document.querySelector('#projectComposerSlot > .composer'));
    assert.equal((await rect(page, '#composerCoreBtn')).shown, true, 'the Core sits in the box on the project page too');
    assert.equal((await rect(page, '#composerHint')).shown, false);
    const area = () => page.evaluate(() => { const r = document.querySelector('#coreuiProjectHome .project-home-content').getBoundingClientRect(); return {top: r.top, bottom: r.bottom}; });
    const inArea = async sel => { const a = await area(), r = await rect(page, sel); return r.shown && r.top >= a.top - 1 && r.bottom <= a.bottom + 1; };
    await page.tap('#composerCoreBtn');
    await page.waitForSelector('#reasonEffortMenu:not([hidden])');
    let [projectBox, projectBar] = await rects(page, 'footer.composer', '#reasonEffortMenu');
    assert.ok(projectBar.top >= projectBox.bottom, 'the thinking bar opens below the box on the project page');
    await page.tap('#reasonEffortCore');
    await page.waitForSelector('#coreModeMenu:not([hidden])');
    [projectBox, sheet] = await rects(page, 'footer.composer', '#coreModeMenu');
    assert.ok(sheet.position === 'absolute' && sheet.top >= projectBox.bottom, 'the Core list opens below the box: ' + JSON.stringify({sheet, projectBox}));
    await page.waitForFunction(() => { const d = document.getElementById('coreModeDone').getBoundingClientRect();
      const a = document.querySelector('#coreuiProjectHome .project-home-content').getBoundingClientRect(); return d.bottom <= a.bottom + 1 && d.top >= a.top - 1; });
    assert.ok(await inArea('#coreModeDone'), 'the page scrolls the list into view, so Fertig is not cut off');
    const doneBox = await rect(page, '#coreModeDone'), linkBox = await rect(page, '#coreModeLegend');
    assert.ok(doneBox.top >= linkBox.bottom, 'Fertig stands below the legend link, not over it: ' + JSON.stringify({doneBox, linkBox}));
    await page.tap('#coreModeLegend');
    await page.waitForSelector('#coreLegend:not([hidden])');
    [projectBox, sheet] = await rects(page, 'footer.composer', '#coreLegend');
    assert.ok(sheet.top >= projectBox.bottom, 'the legend opens below the box: ' + JSON.stringify({sheet, projectBox}));
    await page.waitForFunction(() => { const d = document.getElementById('coreLegendDone').getBoundingClientRect();
      const a = document.querySelector('#coreuiProjectHome .project-home-content').getBoundingClientRect(); return d.bottom <= a.bottom + 1 && d.top >= a.top - 1; });
    [legendDone, sheet] = await rects(page, '#coreLegendDone', '#coreLegend');
    assert.ok(sheet.top >= 0, 'once in view the legend does not run off the top of the screen: ' + JSON.stringify(sheet));
    assert.ok(await inArea('#coreLegendDone') && legendDone.bottom <= sheet.bottom + 1, 'Fertig of the legend is reachable: ' + JSON.stringify({legendDone, sheet}));
    await page.tap('#coreLegendDone');
    await page.waitForSelector('#coreLegend', {state: 'hidden'});
    assert.equal(await page.evaluate(() => document.documentElement.scrollWidth), 412, 'no sideways scrolling');
    assert.deepEqual(errors, []);
    await context.close();

    // --- Phone in English: the box shows what the picker and the bar show, the label in English ---------------
    ({context, page, srv, errors} = await open(browser, {viewport: {width: 412, height: 915}, mobile: true, locale: 'en-GB'}));
    await page.waitForFunction(() => document.getElementById('composerCoreLevel').textContent === 'Medium');
    assert.equal(await text(page, '#composerCoreName'), await text(page, '#coreModeName'));
    assert.equal(await page.getAttribute('#composerCoreBtn', 'aria-label'), 'Core Normal, thinking: Medium. Choose thinking and Core');
    await page.tap('#composerCoreBtn');
    await page.tap('#reasonEffortCore');
    await page.waitForSelector('#coreModeMenu:not([hidden])');
    assert.equal(await text(page, '#coreModeTitle'), 'Choose Core');
    assert.equal(await text(page, '#coreModeExternalToggle'), 'External Cores');
    assert.equal(await text(page, '#coreModeLegend'), 'Legend: Core tiers, formatting and commands');
    assert.equal(await text(page, '#coreModeDone'), 'Done');
    assert.deepEqual(errors, []);
    await context.close();

    // --- Tablet: the list opens above the box, as a window -------------------------------------------------------
    ({context, page, srv, errors} = await open(browser, {viewport: {width: 760, height: 1024}, mobile: true}));
    await page.tap('#composerCoreBtn');
    await page.tap('#reasonEffortCore');
    await page.waitForSelector('#coreModeMenu:not([hidden])');
    sheet = await rect(page, '#coreModeMenu');
    const tabletInner = await rect(page, '.composer-inner');
    assert.ok(sheet.position === 'absolute' && sheet.bottom <= tabletInner.top && sheet.width <= 420 && sheet.top >= 0,
      'on a tablet the list is a window above the box: ' + JSON.stringify(sheet));
    assert.deepEqual(errors, []);
    await context.close();

    // --- PC: nothing changes ---------------------------------------------------------------------------------
    ({context, page, srv, errors} = await open(browser, {viewport: {width: 1280, height: 860}}));
    assert.equal((await rect(page, '#composerCoreBtn')).shown, false, 'no Core in the box on the PC');
    assert.equal((await rect(page, '#composerHint')).shown, true, 'the line below the box stays on the PC');
    for (const id of ['#reasonEffortChip', '#coreModeChip', '#coreLegendBtn', '#compactBtn']) {
      assert.equal((await rect(page, id)).shown, true, id + ' stays on the PC');
    }
    assert.equal((await rect(page, '.composer-field-label')).shown, true, 'TRANSMISSION stays on the PC');
    await page.click('#reasonEffortChip');
    await page.waitForSelector('#reasonEffortMenu:not([hidden])');
    assert.equal((await rect(page, '#reasonEffortCore')).shown, false, 'no Core above the bar on the PC');
    assert.equal((await rect(page, '#reasonEffortMenu .reason-effort-head')).shown, true);
    assert.equal((await rect(page, '#reasonEffortValue')).shown, true);
    await page.click('#coreModeChip');
    await page.waitForSelector('#coreModeMenu:not([hidden])');
    for (const id of ['#coreModeTitle', '#coreModeExternalToggle', '#coreModeLegend', '#coreModeDone']) {
      assert.equal((await rect(page, id)).shown, false, id + ' is for the phone only');
    }
    assert.equal((await rect(page, '#coreModeListLabel')).shown, true);
    assert.equal((await rect(page, '#coreModeExternalList')).shown, true, 'the external Cores are not folded on the PC');
    assert.equal((await rect(page, '#coreModeMenu')).position, 'absolute');
    await page.click('#chatMenuBtn');
    await page.waitForSelector('#chatMenu:not([hidden])');
    assert.equal(await page.isVisible('[data-chat-action="compact"]'), false, 'no compress entry in the chat menu on the PC');
    assert.deepEqual(errors, []);
    await context.close();
  } finally {
    await browser.close();
  }
  console.log('CoreAI phone input box: one box with the text on top and plus, Core with thinking level, microphone and send below it; '
    + 'thinking bar above the box; Core list from the bottom edge with check mark, folded external Cores, legend and Done; '
    + 'compressing in the chat menu; windows below the box on a project page; English labels; tablet window; PC unchanged OK');
})().catch(error => { console.error(error); process.exit(1); });
