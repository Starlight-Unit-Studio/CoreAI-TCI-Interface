// CoreAI 0.8.45 (issue #274): the lasting work environment under "Ausführen", in a real browser (Playwright).
//   node scripts/project-env-ui-selftest.cjs
// The real js/coreui-project-files.js and styles with a stand-in for api/project_files.php. Checked: the
// line before the first command (root, times), the line after a command (active, size) with the reset
// button, a dismissed and a confirmed reset, a full environment refusing a command, a Nutzer's paused
// environment in GB that is never removed, the old text without the environment, a phone without
// sideways scrolling and the dark look. 0.8.46: a workspace without saved files offers Ausführen and
// Prozesse when the environment is on (a command there runs), and not without it.
'use strict';
const {chromium} = require('playwright');
const fs = require('node:fs');
const path = require('node:path');
const crypto = require('node:crypto');
const assert = require('node:assert/strict');
const root = path.resolve(__dirname, '..');
const PROJECT = 'e'.repeat(32);
const ORIGIN = 'http://coreui.test';

const files = {'app.py': 'print(1)\n'};
const sha = s => crypto.createHash('sha256').update(s, 'utf8').digest('hex');
const pub = p => ({path: p, size_bytes: Buffer.byteLength(files[p]), sha256: sha(files[p]), revision: 1, updated_at: '2026-12-02 09:00:00'});
const env = over => Object.assign({enabled: true, state: 'none', mode: 'root', size_bytes: 0, last_used_at: null, delete_at: null,
  pause_minutes: 30, delete_days: 7, max_mb: 8192}, over);
const st = {env: env({}), runs: [], nextId: 1, posts: [], fail: '', empty: false, listEnv: true};

function publicRun(r) {
  return {id: r.id, command: r.command, status: r.status, exit_code: r.exit_code, error: r.error, duration_ms: r.duration_ms,
    files_count: r.files_count, from_chat: false, created_at: '2026-12-02 09:00:00', finished_at: null, cancel_requested: false,
    stdout: r.stdout || '', stderr: r.stderr || ''};
}

const harness = `<!doctype html><html lang="de" data-coreui-theme="light"><head><meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<link rel="stylesheet" href="/css/console.css"><link rel="stylesheet" href="/css/coreui-theme.css">
<link rel="stylesheet" href="/css/coreui-projects.css"><link rel="stylesheet" href="/css/coreui-project-files.css">
<link rel="stylesheet" href="/css/coreui-project-theme.css"></head>
<body class="app-body project-home-active"><section class="project-home" id="coreuiProjectHome"><div class="project-home-content">
<section class="project-file-results" id="projectFilesPanel" aria-label="Projektdateien"></section>
</div></section><script src="/js/coreui-project-files.js"></script>
<script>window.CoreAIProjectFiles.open(${JSON.stringify(PROJECT)});</script></body></html>`;

const json = (r, status, body) => r.fulfill({status, contentType: 'application/json', body: JSON.stringify(body)});
async function route(r) {
  const req = r.request();
  const u = new URL(req.url());
  if (u.origin !== ORIGIN) return r.abort();
  if (u.pathname === '/harness.html') return r.fulfill({contentType: 'text/html', body: harness});
  if (u.pathname === '/api/project_files.php') {
    if (req.method() === 'POST') {
      const body = JSON.parse(req.postData() || '{}');
      st.posts.push(body);
      if (body.action === 'env_reset') {
        if (st.env.state === 'active' || st.env.state === 'paused') st.env = Object.assign({}, st.env, {state: 'resetting'});
        return json(r, 200, {ok: true, env: st.env, csrf_token: 'csrf'});
      }
      if (body.action === 'run') {
        // The worker: a full environment refuses, otherwise the command runs and the environment exists.
        const run = st.fail
          ? {id: st.nextId++, command: body.command, status: 'error', exit_code: null, error: st.fail, duration_ms: null, files_count: 0}
          : {id: st.nextId++, command: body.command, status: 'done', exit_code: 0, error: null, duration_ms: 800, files_count: 1, stdout: 'ok\n'};
        if (!st.fail) st.env = Object.assign({}, st.env, {state: 'active', size_bytes: 314572800, delete_at: '2026-12-09 09:00:00'});
        st.runs.unshift(run);
        return json(r, 202, {ok: true, run: publicRun(run)});
      }
      return json(r, 400, {ok: false, error: 'unknown_action'});
    }
    if (u.searchParams.has('env')) return json(r, 200, {ok: true, env: st.env, csrf_token: 'csrf'});
    if (u.searchParams.has('runs')) {
      return json(r, 200, {ok: true, ready: true, allowed: true, runs: st.runs.map(publicRun), suggestion: 'python app.py', csrf_token: 'csrf'});
    }
    if (u.searchParams.has('run')) {
      const run = st.runs.find(x => x.id === Number(u.searchParams.get('run')));
      return run ? json(r, 200, {ok: true, run: publicRun(run)}) : json(r, 404, {ok: false, error: 'run_not_found'});
    }
    const list = st.empty ? [] : Object.keys(files).sort().map(pub);
    return json(r, 200, {ok: true, files: list, count: list.length, bytes: st.empty ? 0 : 10,
      limits: {file_bytes: 524288, files: 200, project_bytes: 10485760, revisions: 20}, env_enabled: st.listEnv, csrf_token: 'csrf'});
  }
  const file = path.join(root, u.pathname);
  if (/^\/(css|js)\/[a-z0-9-]+\.(css|js)$/.test(u.pathname) && fs.existsSync(file)) {
    return r.fulfill({contentType: u.pathname.endsWith('.css') ? 'text/css' : 'text/javascript', body: fs.readFileSync(file)});
  }
  return r.fulfill({status: 404, body: ''});
}

const envLine = page => page.$eval('.project-env-line', el => el.textContent);
const waitLine = (page, text) => page.waitForFunction(t => {
  const line = document.querySelector('.project-env-line');
  return !!line && line.textContent === t;
}, text, {timeout: 15000});
const title = page => page.$eval('.project-run .project-preview-title small', el => el.textContent);
async function reopen(page) {
  await page.click('#projectRunClose');
  await page.click('#projectFilesRun');
  await page.waitForSelector('.project-run-command');
}

(async () => {
  const browser = await chromium.launch({headless: true, args: ['--no-sandbox']});
  try {
    const context = await browser.newContext({viewport: {width: 1100, height: 900}});
    await context.route(ORIGIN + '/**', route);
    const page = await context.newPage();
    const errors = [];
    page.on('pageerror', e => errors.push(e.message));
    await page.goto(ORIGIN + '/harness.html');
    await page.waitForSelector('#projectFilesRun');

    // Before the first command: created by it, root for the Inhaber, the times.
    await page.click('#projectFilesRun');
    await waitLine(page, 'Arbeitsumgebung: wird beim ersten Befehl angelegt · mit Systempaketen (root) · Pause nach 30 Min ohne Nutzung, gelöscht nach 7 Tagen');
    assert.equal(await title(page), 'In deiner dauerhaften Arbeitsumgebung: Installiertes bleibt für die nächsten Befehle, die gespeicherten Dateien kommen vorher hinein.');
    assert.equal(await page.$('#projectEnvReset'), null, 'nothing to reset yet');

    // A command: the environment exists now, with its size, and can be reset.
    await page.fill('.project-run-command', 'pip install requests && python app.py');
    await page.click('#projectRunStart');
    await waitLine(page, 'Arbeitsumgebung: aktiv · mit Systempaketen (root) · 300 MB · Pause nach 30 Min ohne Nutzung, gelöscht nach 7 Tagen');
    assert.ok(await page.$('#projectEnvReset'), 'the reset button');

    // Reset: dismissed changes nothing, confirmed asks the server.
    let asked = '';
    page.once('dialog', d => { asked = d.message(); d.dismiss(); });
    await page.click('#projectEnvReset');
    await page.waitForFunction(() => true);
    assert.ok(asked.startsWith('Arbeitsumgebung zurücksetzen?') && asked.includes('Die gespeicherten Projektdateien bleiben.'), 'asked first: ' + asked);
    assert.equal(st.posts.filter(p => p.action === 'env_reset').length, 0, 'dismissed: nothing sent');
    page.once('dialog', d => d.accept());
    await page.click('#projectEnvReset');
    await waitLine(page, 'Arbeitsumgebung: wird zurückgesetzt … · mit Systempaketen (root) · 300 MB · Pause nach 30 Min ohne Nutzung, gelöscht nach 7 Tagen');
    assert.deepEqual(st.posts.filter(p => p.action === 'env_reset'), [{action: 'env_reset', project_id: PROJECT}]);
    assert.equal(await page.$('#projectEnvReset'), null, 'no second reset while one is pending');

    // A full environment refuses a command with a clear message.
    st.env = env({state: 'active', size_bytes: 9 * 1073741824});
    st.fail = 'env_full';
    await reopen(page);
    await waitLine(page, 'Arbeitsumgebung: aktiv · mit Systempaketen (root) · 9,0 GB · Pause nach 30 Min ohne Nutzung, gelöscht nach 7 Tagen');
    await page.fill('.project-run-command', 'npm install');
    await page.click('#projectRunStart');
    await page.waitForFunction(() => {
      const line = document.querySelector('.project-run-status');
      return !!line && line.textContent.includes('Die Arbeitsumgebung ist voll. Setze sie zurück, dann startet der nächste Befehl eine neue.');
    });
    st.fail = '';

    // A Nutzer: no root, paused, 1,5 GB, never removed.
    st.env = env({state: 'paused', mode: 'user', size_bytes: 1610612736, pause_minutes: 45, delete_days: 0});
    await reopen(page);
    await waitLine(page, 'Arbeitsumgebung: pausiert, startet beim nächsten Befehl · 1,5 GB · Pause nach 45 Min ohne Nutzung');
    assert.ok(await page.$('#projectEnvReset'), 'a paused environment can be reset');

    // Phone and dark look with the row.
    await page.setViewportSize({width: 360, height: 780});
    const phone = await page.evaluate(() => ({scroll: document.documentElement.scrollWidth, view: window.innerWidth}));
    assert.ok(phone.scroll <= phone.view, 'no sideways scrolling on a phone: ' + JSON.stringify(phone));
    const box = await page.$eval('.project-env', el => { const r = el.getBoundingClientRect(); return {left: r.left, right: r.right}; });
    assert.ok(box.left >= 0 && box.right <= 360, 'the row fits a phone: ' + JSON.stringify(box));
    await page.evaluate(() => document.documentElement.setAttribute('data-coreui-theme', 'dark'));
    const dark = await page.$eval('.project-env-line', el => ({color: getComputedStyle(el).color,
      bg: getComputedStyle(el.closest('.project-run')).backgroundColor}));
    assert.notEqual(dark.color, dark.bg, 'readable in the dark look');
    if (process.env.COREAI_SHOT) await page.screenshot({path: process.env.COREAI_SHOT, fullPage: true});
    await page.setViewportSize({width: 1100, height: 900});

    // Without the environment (switched off or migration 059 missing): the old text, no row.
    st.env = {enabled: false, state: 'none', mode: 'user', size_bytes: 0, pause_minutes: 30, delete_days: 7, max_mb: 8192};
    await reopen(page);
    await page.waitForFunction(() => !document.querySelector('.project-env')
      && document.querySelector('.project-run .project-preview-title small').textContent.startsWith('Im Sandbox-Container'));
    assert.equal(await title(page), 'Im Sandbox-Container mit den gespeicherten Dateien. Was der Befehl an Dateien ändert, bleibt dort.');

    // 0.8.46: a fresh chat without saved files. With the environment: Ausführen and Prozesse, no Versionen, no ZIP.
    st.empty = true; st.listEnv = true; st.env = env({}); st.runs = [];
    await page.goto(ORIGIN + '/harness.html');
    await page.waitForSelector('#projectFilesRun');
    assert.ok(await page.$('#projectFilesProcs'), 'Prozesse without files');
    assert.equal(await page.$('#projectFilesVcs'), null, 'no Versionen without files');
    assert.equal(await page.$('.project-files-zip'), null, 'no ZIP without files');
    assert.equal(await page.$eval('.project-files-empty', el => el.textContent),
      'Noch keine Dateien. Was Mara in den Chats dieses Projekts baut, landet hier. Du kannst auch selbst eine Datei anlegen.');
    await page.click('#projectFilesRun');
    await waitLine(page, 'Arbeitsumgebung: wird beim ersten Befehl angelegt · mit Systempaketen (root) · Pause nach 30 Min ohne Nutzung, gelöscht nach 7 Tagen');
    await page.fill('.project-run-command', 'apt-get update');
    await page.click('#projectRunStart');
    await waitLine(page, 'Arbeitsumgebung: aktiv · mit Systempaketen (root) · 300 MB · Pause nach 30 Min ohne Nutzung, gelöscht nach 7 Tagen');
    assert.deepEqual(st.posts.filter(p => p.action === 'run').pop(), {action: 'run', project_id: PROJECT, command: 'apt-get update'});
    // Without the environment: nothing to run before the first file, as before.
    st.listEnv = false;
    await page.goto(ORIGIN + '/harness.html');
    await page.waitForSelector('#projectFilesNew');
    await page.waitForFunction(() => document.querySelector('.project-files-empty')
      && document.querySelector('.project-files-empty').textContent.startsWith('Noch keine Dateien.'));
    assert.equal(await page.$('#projectFilesRun'), null, 'no Ausführen without files and environment');
    assert.equal(await page.$('#projectFilesProcs'), null, 'no Prozesse without files and environment');
    assert.deepEqual(errors, []);
  } finally {
    await browser.close();
  }
  console.log('CoreAI Arbeitsumgebung UI: vor dem ersten Befehl, nach einem Befehl mit Groesse, Zuruecksetzen abgelehnt und bestaetigt, '
    + 'volle Umgebung, Nutzer pausiert, ohne Umgebung, Telefon, dunkel, Arbeitsbereich ohne Dateien OK');
})().catch(error => { console.error('CoreAI project env UI FAIL: ' + (error && error.stack || error)); process.exit(1); });
