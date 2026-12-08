// CoreAI 0.8.85: the project file editor in English, in a real browser (Playwright).
//   node scripts/ui-language-chat-ui-selftest.cjs
// The real js/coreui-project-files.js with the language engine and its English texts, in a de-DE browser
// whose interface language is English, and a stand-in for api/project_files.php. Each view (the file
// list, a file with its history and a comparison, versions with working states, a version and what it
// changed, a merge with a conflict, a command with its output, the environment, a running process) is
// read in English and in German: every text CoreAI writes is English and none reads the same in both
// languages, unless it is a number, a size or a word both share. Checked too: "Sichern" is Commit here;
// what people wrote stays exactly as written, even with German words in it (file and folder names,
// paths, version descriptions, working state names, commands, the output and the code lines); switching
// back to German brings back every German text; no page errors.
'use strict';
const {chromium} = require('playwright');
const fs = require('node:fs');
const path = require('node:path');
const crypto = require('node:crypto');
const assert = require('node:assert/strict');
const root = path.resolve(__dirname, '..');
const PROJECT = 'e'.repeat(32);
const ORIGIN = 'http://coreui.test';
// Words only German has, or umlauts, mark a text as German.
const GERMAN = /[äöüÄÖÜß„]|\b(?:und|oder|der|die|das|den|dem|des|nicht|mit|für|ist|sind|ein|eine|ich|wird|wurde|noch|von|im|bei|nach|zu|Datei|Dateien|Fehler|Projekt|Stand|Arbeitsstand|Arbeitsstände|Arbeitsumgebung|Ausgabe|Befehl|Prozess|Prozesse|Läuft|Beendet|Sichern|Speichern|Verlauf|Vorschau|Zeile|Zeilen|Konflikt|Konflikte|Fassung|Zusammenführen|Versionen|Umbenennen|Löschen|Vergleichen|Wiederherstellen|Schließen|Abbrechen|Starten|Alle|neu|geändert|gelöscht|aktiv|automatisch|heute|gestern)\b/;

// What people wrote, with German words in it: it must stay as written.
const APP = ['// Übersicht der Einträge', 'const titel = "Übersicht";']
  .concat(Array.from({length: 18}, (x, i) => 'zeile(' + (i + 1) + ');')).join('\n') + '\n';
const OLD = APP.replace('"Übersicht"', '"Überblick"');
const NOTES = '# Notizen\n\nSichern und Löschen bleiben stehen.\n';
const sha = s => crypto.createHash('sha256').update(s, 'utf8').digest('hex');
const files = {'src/app.js': APP, 'Übersicht/notizen.md': NOTES};
const pub = p => ({path: p, size_bytes: Buffer.byteLength(files[p]), sha256: sha(files[p]), revision: p === 'src/app.js' ? 3 : 1,
  updated_at: '2026-11-17 09:00:00'});
const revisions = [
  {revision: 3, path: 'src/app.js', content: APP, source: 'edit', created_at: '2026-11-17 09:00:00'},
  {revision: 2, path: 'src/app.js', content: OLD, source: 'build', created_at: '2026-11-16 18:00:00'},
  {revision: 1, path: 'src/alt-übersicht.js', content: OLD, source: 'create', created_at: '2026-11-16 17:00:00'}
];
const COMMITS = [
  {id: 2, parent_id: 1, message: 'Titel geändert und Übersicht ergänzt', author: 'person', files_count: 2, bytes: 1, branch_id: 1,
    created_at: '2026-11-17 09:05:00'},
  {id: 1, parent_id: null, message: 'Ausgangsstand', author: 'auto', files_count: 2, bytes: 1, branch_id: 1, created_at: '2026-11-17 09:00:00'}
];
const VCS = {
  active: {id: 1, name: 'main', head_commit_id: 2, active: true, updated_at: '2026-11-17 09:05:00', unsaved: true},
  branches: [
    {id: 1, name: 'main', head_commit_id: 2, active: true, updated_at: '2026-11-17 09:05:00', unsaved: true},
    {id: 2, name: 'neue-übersicht', head_commit_id: 3, active: false, updated_at: '2026-11-17 09:10:00', unsaved: true},
    // A name that is a word of the interface: it stays a name.
    {id: 3, name: 'Verlauf', head_commit_id: 2, active: false, updated_at: '2026-11-17 09:12:00', unsaved: false, merged: true}
  ],
  status: {added: ['Übersicht/notizen.md'], modified: ['src/app.js'], deleted: [], clean: false},
  log: COMMITS,
  limits: {branches: 10, commits: 200, used_commits: 3},
  can_merge: true
};
const MERGE = {
  into: {id: 1, name: 'main'}, from: {id: 2, name: 'neue-übersicht', unsaved: true}, base_commit_id: 1, theirs_head: 3,
  ours_tree: 'a'.repeat(64), unsaved: true,
  changes: {added: [], modified: ['src/app.js', 'Übersicht/notizen.md'], deleted: [], clean: false},
  merged: ['Übersicht/notizen.md'],
  conflicts: [{path: 'src/app.js', kind: 'content', count: 2, ours: APP, theirs: OLD,
    merged: APP.replace('const titel = "Übersicht";', '<<<<<<< main\nconst titel = "Übersicht";\n=======\nconst titel = "Überblick";\n>>>>>>> neue-übersicht')}],
  message: 'Zusammengeführt: neue-übersicht'
};
const RUN = {id: 1, command: 'npm test -- --grep "Übersicht"', status: 'done', exit_code: 0, error: null, duration_ms: 3400, files_count: 2,
  from_chat: false, created_at: '2026-11-17 09:00:00', finished_at: '2026-11-17 09:00:04', cancel_requested: false,
  stdout: 'Alle Tests bestanden: Übersicht geladen\n', stderr: ''};
const ENV = {enabled: true, state: 'active', mode: 'root', size_bytes: 1288490189, last_used_at: '2026-11-17 09:00:00', delete_at: null,
  pause_minutes: 30, delete_days: 14, max_mb: 8192};
const PROC = {id: 1, command: 'npm run dev -- --title "Übersicht"', port: 5173, status: 'running', exit_code: null, error: null, files_count: 2,
  created_at: '2026-11-17 09:00:00', started_at: '2026-11-17 09:00:01', finished_at: null, stop_requested: false};
const PROC_OUT = 'Server läuft auf Port 5173\n';
const ENDED = {id: 2, command: 'python3 prüfe_übersicht.py', port: null, status: 'exited', exit_code: 1, error: null, files_count: 2,
  created_at: '2026-11-17 08:00:00', started_at: '2026-11-17 08:00:01', finished_at: '2026-11-17 08:00:09', stop_requested: false, output_end: 0};

const harness = `<!doctype html><html lang="de" data-coreui-theme="light"><head><meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<link rel="stylesheet" href="/css/console.css"><link rel="stylesheet" href="/css/coreui-theme.css">
<link rel="stylesheet" href="/css/coreui-projects.css"><link rel="stylesheet" href="/css/coreui-project-files.css">
<link rel="stylesheet" href="/css/coreui-project-theme.css"></head>
<body class="app-body project-home-active"><section class="project-home" id="coreuiProjectHome"><div class="project-home-content">
<section class="project-file-results" id="projectFilesPanel" aria-label="Projektdateien"></section>
</div></section>
<script src="/js/coreui-ui-lang-en.js"></script>
<script src="/js/coreui-ui-language.js"></script>
<script src="/js/coreui-project-files.js"></script>
<script>window.CoreAIProjectFiles.open(${JSON.stringify(PROJECT)});</script></body></html>`;

const posts = [];
const json = (r, status, body) => r.fulfill({status, contentType: 'application/json', body: JSON.stringify(body)});
async function route(r) {
  const req = r.request();
  const u = new URL(req.url());
  if (u.origin !== ORIGIN) return r.abort();
  if (u.pathname === '/harness.html') return r.fulfill({contentType: 'text/html', body: harness});
  if (u.pathname === '/api/project_files.php') {
    const q = u.searchParams;
    if (req.method() === 'POST') {
      posts.push(JSON.parse(req.postData() || '{}'));
      return json(r, 409, {ok: false, error: 'merge_changed'});
    }
    if (q.has('vcs')) return json(r, 200, Object.assign({ok: true, ready: true, csrf_token: 'csrf'}, VCS));
    if (q.has('vcs_merge')) return json(r, 200, {ok: true, merge: MERGE});
    if (q.has('vcs_commit')) {
      const c = COMMITS.find(x => x.id === Number(q.get('vcs_commit')));
      return json(r, 200, {ok: true, commit: c, changes: {added: ['Übersicht/notizen.md'], modified: ['src/app.js'], deleted: [], clean: false}});
    }
    if (q.has('vcs_file')) {
      const p = q.get('path');
      return json(r, 200, {ok: true, file: {path: p, exists: true, content: q.get('vcs_file') === '1' ? OLD : APP}});
    }
    if (q.has('runs')) return json(r, 200, {ok: true, ready: true, allowed: true, runs: [RUN], suggestion: 'npm test', csrf_token: 'csrf'});
    if (q.has('run')) return json(r, 200, {ok: true, run: RUN});
    if (q.has('env')) return json(r, 200, {ok: true, env: ENV, csrf_token: 'csrf'});
    if (q.has('procs')) return json(r, 200, {ok: true, ready: true, allowed: true, procs: [Object.assign({output_end: PROC_OUT.length}, PROC), ENDED], csrf_token: 'csrf'});
    if (q.has('proc')) {
      return json(r, 200, {ok: true, proc: Object.assign({output_end: PROC_OUT.length, output: PROC_OUT, output_from: 0, output_cut: false}, PROC)});
    }
    if (q.has('revision')) {
      const rev = revisions.find(x => x.revision === Number(q.get('revision')));
      return json(r, 200, {ok: true, revision: Object.assign({size_bytes: Buffer.byteLength(rev.content), sha256: sha(rev.content)}, rev)});
    }
    if (q.has('path')) {
      const p = q.get('path');
      return json(r, 200, {ok: true, file: Object.assign(pub(p), {content: files[p], revisions: (p === 'src/app.js' ? revisions : [revisions[2]])
        .map(x => ({revision: x.revision, path: x.path, size_bytes: Buffer.byteLength(x.content), sha256: sha(x.content), source: x.source,
          created_at: x.created_at}))})});
    }
    const list = Object.keys(files).sort().map(pub);
    return json(r, 200, {ok: true, files: list, count: list.length, bytes: 12700,
      limits: {file_bytes: 524288, files: 200, project_bytes: 10485760, revisions: 3}, csrf_token: 'csrf'});
  }
  const file = path.join(root, u.pathname);
  if (/^\/(css|js)\/[a-z0-9-]+\.(css|js)$/.test(u.pathname) && fs.existsSync(file)) {
    return r.fulfill({contentType: u.pathname.endsWith('.css') ? 'text/css' : 'text/javascript', body: fs.readFileSync(file)});
  }
  return r.fulfill({status: 404, body: ''});
}

// Texts that read the same in English and German: no letters, numbers with a unit, a size, a port,
// the short file kind in front of a file name (JS, MD).
const SAME = /^(?:[^A-Za-zÄÖÜäöüß]*|\d+(?:[.,]\d+)? ?(?:B|KB|MB|GB|s|%)|v?\d[\w.:-]*|[A-Z0-9]{1,5})$/;
// The command the project suggests stands in the empty command field: code, the same in both languages.
const SHARED = new Set(['main', 'Port 5173', 'ZIP', 'Git', 'root', 'npm test']);
// What the engine keeps as written: marked elements, output blocks and text fields (js/coreui-ui-language.js).
const KEEP = '[data-no-translate], pre, textarea';
// Names and paths people gave, which also stand inside CoreAI's own sentences ("Merge “neue-übersicht”
// into “main”"): left out before a sentence is checked for German, and checked to be kept as written.
const NAMES = ['src/alt-übersicht.js', 'Übersicht/notizen.md', 'neue-übersicht', 'Übersicht'];
const withoutNames = text => NAMES.reduce((rest, name) => rest.split(name).join('#'), text);

(async () => {
  const browser = await chromium.launch({headless: true, args: ['--no-sandbox']});
  try {
    const context = await browser.newContext({viewport: {width: 1200, height: 900}, locale: 'de-DE'});
    await context.addInitScript(() => {
      window.__prefs = {uiLanguage: 'en'};
      window.CoreUIPreferences = {load: () => window.__prefs};
      // Every text and label CoreAI wrote in the panel, outside the places that keep what people wrote.
      window.__texts = keep => {
        const box = document.getElementById('projectFilesPanel');
        const texts = [];
        const walker = document.createTreeWalker(box, NodeFilter.SHOW_TEXT);
        let node;
        while ((node = walker.nextNode())) {
          const text = node.nodeValue.replace(/\s+/g, ' ').trim();
          if (text && !node.parentElement.closest(keep) && !node.parentElement.closest('[hidden]')) texts.push(text);
        }
        [box, ...box.querySelectorAll('[aria-label], [title], [placeholder]')].forEach(element => {
          if (element.closest(keep) && element.closest(keep) !== element.closest('textarea, input')) return;
          if (element.closest('[hidden]')) return;
          ['aria-label', 'title', 'placeholder'].forEach(name => { if (element.getAttribute(name)) texts.push(element.getAttribute(name)); });
        });
        return texts;
      };
      // What people wrote, as shown.
      window.__written = () => [...document.querySelectorAll('#projectFilesPanel [data-no-translate], #projectFilesPanel pre')]
        .map(node => node.textContent);
    });
    await context.route(ORIGIN + '/**', route);
    const page = await context.newPage();
    const errors = [];
    page.on('pageerror', error => errors.push(String(error && error.message || error)));
    page.on('dialog', dialog => { dialogs.push(dialog.message()); dialog.dismiss(); });
    const dialogs = [];
    await page.goto(ORIGIN + '/harness.html');
    await page.waitForSelector('.project-file-row');
    assert.equal(await page.evaluate(() => document.documentElement.lang), 'en', 'the page is English');
    assert.equal(await page.evaluate(() => document.getElementById('projectFilesPanel').getAttribute('data-ui-context')), 'files',
      'the editor translates with its own words (Commit, Branch, Revision)');

    const settle = () => page.waitForTimeout(150);
    const language = async lang => {
      await page.evaluate(lang => { window.__prefs = {uiLanguage: lang}; window.dispatchEvent(new Event('coreui:preferences')); }, lang);
      await settle();
    };
    const texts = () => page.evaluate(keep => window.__texts(keep), KEEP);
    const written = () => page.evaluate(() => window.__written());
    const digits = list => list.map(text => text.replace(/\d/g, '#'));
    // A view in English and in German, text by text.
    const english = async where => {
      await settle();
      const shown = await texts();
      const wroteEn = await written();
      await language('de');
      const german = await texts();
      assert.deepEqual(await written(), wroteEn, where + ': what people wrote is the same in both languages');
      await language('en');
      assert.deepEqual(digits(await texts()), digits(shown), where + ': the same English again after German');
      assert.equal(german.length, shown.length, where + ': as many texts in German as in English');
      const neutral = text => text.split(/ · |, /).every(part => SAME.test(part) || SHARED.has(part));
      const left = shown.filter((text, i) => text === german[i] && !neutral(text));
      assert.deepEqual(left, [], where + ': the same in English and German: ' + JSON.stringify(left));
      const leftGerman = shown.filter(text => GERMAN.test(withoutNames(text)));
      assert.deepEqual(leftGerman, [], where + ': German left: ' + JSON.stringify(leftGerman));
      return {shown, german, wrote: wroteEn};
    };
    const has = (list, wanted, where) => {
      for (const text of wanted) assert.ok(list.includes(text), where + ' shows ' + JSON.stringify(text) + '\n' + list.join('\n'));
    };

    // --- The file list: folder and file names stay -------------------------------------------------
    let view = await english('the file list');
    has(view.shown, ['2 files · 12 KB of 10.0 MB', '245 B · Revision 3 · 17/11/2026, 09:00'], 'the file list');
    has(view.german, ['2 Dateien · 12 KB von 10,0 MB', '245 B · Stand 3 · 17.11.2026, 09:00'], 'the German file list');
    has(view.wrote, ['Übersicht', 'notizen.md', 'app.js'], 'the file list');

    // --- A file with its history and a comparison --------------------------------------------------
    await page.click('.project-file-row[data-path="src/app.js"]');
    await page.waitForSelector('.project-file-editor');
    assert.equal(await page.$eval('.project-file-editor', area => area.value), APP, 'the code stays as written');
    await page.click('text=History');
    await page.waitForSelector('[data-revision="2"]');
    view = await english('a file with its history');
    has(view.shown, ['Revision 3 (current)', 'Revision 2', 'Built by Mara · 16/11/2026, 18:00 · 245 B', 'The last 3 revisions are kept.',
      'Content of src/app.js', 'Newly created · 16/11/2026, 17:00 · 245 B · formerly src/alt-übersicht.js'], 'the history');
    has(view.wrote, ['src/app.js'], 'the file title');
    await page.click('[data-revision="2"]');
    await page.waitForSelector('.project-diff-row');
    view = await english('a comparison');
    has(view.shown, ['Revision 2 → current revision 3'], 'the comparison');
    assert.ok(view.shown.some(text => /^\d+ unchanged lines$/.test(text)), 'the unchanged lines in English: ' + JSON.stringify(view.shown));
    assert.ok(view.wrote.includes('const titel = "Übersicht";') && view.wrote.includes('const titel = "Überblick";'), 'the code lines stay');

    // --- Versions: Commit, branches, a version and what it changed ---------------------------------
    await page.click('.project-files-back');
    await page.waitForSelector('#projectFilesVcs');
    await page.click('#projectFilesVcs');
    await page.waitForSelector('.project-vcs-log .project-vcs-commit');
    view = await english('the versions');
    assert.equal(await page.$eval('#projectVcsCommit', button => button.textContent), 'Commit', 'Sichern is Commit in the project files');
    has(view.shown, ['Versions', 'Commit'], 'the versions');
    assert.ok(view.shown.some(text => /^Uncommitted changes \(2\)$/.test(text)), 'the status in English: ' + JSON.stringify(view.shown));
    has(view.wrote, ['Titel geändert und Übersicht ergänzt', 'Ausgangsstand', 'neue-übersicht', 'main', 'Verlauf'], 'the versions');
    assert.equal(await page.$eval('[data-branch="Verlauf"] code', node => node.textContent), 'Verlauf', 'a branch called Verlauf is no History');
    await page.click('[data-show="2"]');
    await page.waitForSelector('.project-vcs-view .project-vcs-change');
    view = await english('a version');
    has(view.wrote, ['Titel geändert und Übersicht ergänzt', 'Übersicht/notizen.md', 'src/app.js'], 'a version');
    has(view.shown, ['new', 'changed'], 'a version');

    // --- A merge with a conflict -------------------------------------------------------------------
    await page.click('#projectVcsClose');
    await page.click('#projectFilesVcs');
    await page.waitForSelector('[data-merge="neue-übersicht"]');
    await page.click('[data-merge="neue-übersicht"]');
    await page.waitForSelector('.project-file-compare-head');
    view = await english('a merge');
    has(view.shown, ['Merge “neue-übersicht” into “main”', 'Merged line by line: Übersicht/notizen.md',
      'Uncommitted changes of “neue-übersicht” do not come along, only its committed versions.',
      'My version (“main”)', 'Version of “neue-übersicht”', 'Resolution for src/app.js', '1 conflict still has no resolution.',
      'both changed the same lines (2 places)', '1 conflict', 'Coming over'], 'a merge');

    // --- A command with its output, the environment, a running process ----------------------------
    await page.click('.project-file-compare-head button');
    await page.click('#projectVcsClose');
    await page.click('#projectFilesRun');
    await page.waitForSelector('.project-run-command');
    await page.waitForFunction(() => /Environment|Arbeitsumgebung/.test(document.getElementById('projectFilesPanel').textContent));
    view = await english('a command');
    assert.ok(view.shown.some(text => /^Environment: active · with system packages \(root\) · 1\.2 GB · Pause after 30 min without use, deleted after 14 days$/.test(text)),
      'the environment in English: ' + JSON.stringify(view.shown));
    assert.ok(view.wrote.some(text => text.includes('npm test -- --grep "Übersicht"')), 'the command stays as written');
    await page.click('#projectRunClose');
    await page.click('#projectFilesProcs');
    await page.waitForSelector('.project-proc-status');
    await page.waitForSelector('.project-proc-item[data-proc="2"]');
    view = await english('the processes');
    has(view.shown, ['· Running · Port 5173', 'Ended with exit code 1', 'Recent processes'], 'the processes');
    assert.ok(view.wrote.includes('npm run dev -- --title "Übersicht"') && view.wrote.includes('python3 prüfe_übersicht.py'),
      'the process commands stay as written');
    assert.ok(view.wrote.some(text => text.includes('Server läuft auf Port 5173')), 'the process output stays as written');

    // --- Dialogs: English, with the names as written -----------------------------------------------
    await page.click('#projectProcClose');
    await page.click('#projectFilesVcs');
    await page.waitForSelector('[data-delete="neue-übersicht"]');
    await page.click('[data-delete="neue-übersicht"]');
    await settle();
    assert.deepEqual(dialogs, ['Delete the branch “neue-übersicht”? Versions that exist only there go with it.'], 'the dialog in English');
    assert.equal(posts.length, 0, 'nothing is deleted when the dialog is cancelled');

    // --- Back to German ----------------------------------------------------------------------------
    await language('de');
    assert.equal(await page.evaluate(() => document.documentElement.lang), 'de');
    assert.equal(await page.$eval('#projectVcsCommit', button => button.textContent), 'Sichern', 'Sichern again in German');
    assert.deepEqual(errors, [], 'no page errors');
  } finally {
    await browser.close();
  }
  console.log('CoreAI project file editor in English: file list, history, comparison, versions, a version, a merge, a command, '
    + 'the environment, a process and a dialog in English, Commit here, what people wrote kept, German again OK');
})().catch(error => { console.error('CoreAI project file editor in English FAIL: ' + (error && error.stack || error)); process.exit(1); });
