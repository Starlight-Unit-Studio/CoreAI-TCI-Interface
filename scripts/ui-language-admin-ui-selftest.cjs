// CoreAI 0.8.92: Admin Core in English, in a real browser (Playwright).
//   node scripts/ui-language-admin-ui-selftest.cjs
// The real admin/index.html with its scripts and stylesheets; the server is a stand-in. The interface
// language is English in a de-DE browser and the account is the owner. Visited: Übersicht, Benutzer (the
// list, an account's settings, its access to Cores and deleting it), Zugang und Schutz, Betrieb (the system
// notice, appearance, the external adapter, the free fallback search, sending email, the voice and image
// samples, the image A/B test and removing CoreAI), Memory, Lore, Protokoll and Audit. Checked on each: no
// German on the visible page outside the places that hold people's words or what a test run recorded; a
// few texts word for word, German figures the English way; what people wrote stays as written, even when
// it is a word of the interface (the account "Speichern", the fact about "Löschen", the owner's notice and
// greeting); the phrase that confirms removing CoreAI stays German; switching back to German brings the
// German page back; no page errors. scripts/ui-language-admin-selftest.cjs checks every text without a browser.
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
const GERMAN = /[äöüÄÖÜß„]|\b(?:und|oder|der|die|das|den|dem|des|nicht|mit|für|ist|sind|ein|eine|einen|ich|du|dein|deine|auf|wird|wurde|werden|noch|auch|bei|zu|vom|von|im|nach|kein|keine|Datei|Dateien|Bild|Bilder|Fehler|gespeichert|gelöscht|Einstellungen|Gerät|Geräte|Konto|Konten|Speichern|Löschen|Entfernen|Ändern|Hinzufügen|Nachricht|Nachrichten|Tage|Woche|seit|heute|aktiv|neu|automatisch|Mehr|Weniger|Inhaber|Sprache|Stimme|Stimmen|Sicherheit|Abbrechen|Schließen|Zurück|Aus|Ein|Standard|Uhr|Benutzer|Freigaben|Protokoll|Anbieter|Schlüssel|Grenze|Kerne|Schritte|Satz|Lauf|Werkzeuge|Anfragen|Pause|Belegt|Gast|Gäste|Wartung|Meldung|Sperre|Verwaltung|Übersicht|Betrieb|Zugang|Schutz)\b/;
// What people wrote, with words of the interface in it: it must stay as written.
const OWNER = 'jörg@example.test';
const ACCOUNT = 'Speichern';
const FACT = 'Lena mag Löschen nicht, sie archiviert lieber.';
const NOTICE = 'Wartung heute ab 22 Uhr, bitte speichern.';
const GREETING = 'Willkommen zurück auf der Brücke';
const BAN = 'Spam im Gastchat';
// Names people gave, which also stand inside CoreAI's own sentences: left out before a sentence is checked for German.
// A text that is only the name is not left out: names stand in marked nodes, so such a text would be an untranslated word.
const NAMES = [OWNER, ACCOUNT, BAN, 'lena@example.test', 'gast-7f3a', 'Testanbieter', 'Kerstin', 'Zahlen', 'Begrüßung', 'Foto', 'Schrift'];
// The sentences of the voice test are the run's own record and stand in a title and in "Spoken as: ...".
const SAMPLE_SENTENCES = ['Hallo, ich bin Mara. Schön, dass du da bist.', 'Dein Kontextfenster ist auf zweiunddreißigtausendsiebenhundertachtundsechzig Tokens eingestellt.',
  'Dein Kontextfenster ist auf 32.768 Tokens eingestellt.'];
NAMES.push(...SAMPLE_SENTENCES);
const withoutNames = text => NAMES.reduce((rest, name) => rest === name ? rest : rest.split(name).join('#'), text);
// Texts that read the same in German and English: names, brands, codes and words both languages share.
// Fixed English public-document links retain their own language in both interfaces.
const SAME_BOTH = new Set(['Legal notice','Privacy','ADMIN CORE', 'MEMORIES', 'ADMIN', 'ID', 'CORES', 'Plan', 'PLAN', 'PLAN PLUS', 'Python', 'Limits', 'Free', 'Go', 'Plus', 'Pro', 'CAPTCHA', 'BROWSER', 'PYTHON',
  'COREAI: TCI INTERFACE', 'CoreAI: TCI Interface', 'OPTIONAL', 'PORT', 'RAM', 'Engine', 'APACHE-2.0', 'SYSTEM', 'COREAI ENTFERNEN', 'Terra-Net',
  'Test A · Qwen3-4B', 'Test B · Magic Uncensored', 'https://api.example.com/v1', 'smtp.example.com', 'coreai@example.com',
  'Memory (global)', 'EDIT', 'SCOPE', 'GLOBAL', 'USER', 'CHARACTER', 'Audit']);
// A whole figure with its unit reads the same in both languages.
const SAME_BOTH_LIKE = [/^\d+ (?:MB|GB|s)$/];
const read = file => fs.readFileSync(path.join(root, file), 'utf8');

// --- Stand-ins -----------------------------------------------------------------------------------
const SETTINGS = {registration_enabled: '1', guest_enabled: '1', guest_message_limit: '20', guest_network_guests: '1', guest_daily_messages: '200',
  captcha_enabled: '1', maintenance_enabled: '0', memory_default_enabled: '1', user_system_prompt_max_chars: '6000', maintenance_message: '',
  tool_web_enabled: '1', tool_browse_enabled: '0', tool_python_enabled: '1', tool_image_enabled: '1', storage_limit_mb: '20480', mara_file_days: '90',
  external_api_enabled: '0', external_api_label: 'OpenAI-kompatibel', external_api_base_url: '', external_api_model: ''};
const EXTERNAL = {configured: false, enabled: false, connection_ready: false, label: 'OpenAI-kompatibel', base_url: '', models: [], contexts: {},
  key_configured: false, key_source: '', missing: ['base_url', 'key', 'models'], status: 'disabled'};
const PLAN_CATALOG = {
  free: {label: 'Free', policy: {tools: {web: true, browse: false, python: false, image: false}, daily_messages: null, max_num_ctx: 8192}},
  go: {label: 'Go', policy: {tools: {web: true, browse: false, python: false, image: true}, daily_messages: null, max_num_ctx: 16384}},
  plus: {label: 'Plus', policy: {tools: {web: true, browse: true, python: true, image: true}, daily_messages: 200, max_num_ctx: 131072}},
  pro: {label: 'Pro', policy: {tools: {web: true, browse: true, python: true, image: true}, daily_messages: null, max_num_ctx: null}}};
const USERS = {ok: true, items: [
  {id: 1, username: OWNER, display_name: 'Jörg', permission_level: 0, is_guest: 0, session_count: 3},
  {id: 2, username: 'gast-7f3a', display_name: 'Gast', permission_level: 4, is_guest: 1, session_count: 1, banned_until: '2026-12-31 12:00:00', banned_reason: BAN},
  {id: 3, username: 'lena@example.test', display_name: ACCOUNT, character_name: 'Mara', permission_level: 4, is_guest: 0, session_count: 2, login_count: 2}],
  policies: {3: {tools: {web: true, browse: true, python: false, image: true}, daily_messages: 40, max_num_ctx: 16384, used_today: 12, storage_mb: null}},
  storage_used: {3: 1610612736}, storage_limit_mb: 20480, storage_ready: true, tools: {web: true, browse: false, python: true, image: true}, policy_ready: true,
  ctx_choices: [4096, 8192, 16384, 32768, 65536, 131072, 1048576], plans: {3: 'plus'}, plan_ready: true, plan_catalog: PLAN_CATALOG};
const WEB = {ok: true, csrf_token: 'tok-web', providers: {
  tavily: {label: 'Tavily', enabled: true, cap: 900, cap_default: 900, cap_max: 1000, window_days: 31, has_key: true, key_unreadable: false, used: 1204,
    blocked: '', paused_until: '', active: true, updated_at: '2026-12-01T09:00:00+00:00',
    account: {plan: 'Researcher', plan_usage: 1204, plan_limit: 2000, key_usage: 12, key_limit: null, paygo: false, checked_at: '2026-12-07T08:15:00+00:00'}},
  ollama: {label: 'Ollama-Websuche', enabled: false, cap: 300, cap_default: 300, cap_max: 1000, window_days: 31, has_key: false, key_unreadable: false, used: 0,
    blocked: '', paused_until: '', active: false, account: {}, updated_at: ''}}};
const MAIL = {ok: true, csrf_token: 'tok-mail', test_address: OWNER, mail: {source: 'db', ready: true, host: 'smtp.example.com', port: 587, security: 'starttls',
  user: 'coreai@example.com', has_password: true, password_unreadable: false, from: 'coreai@example.com', from_name: 'CoreAI: TCI Interface',
  updated_at: '2026-11-09T09:30:00+00:00'}};
const SENTENCES = [
  {id: 's1', topic: 'Begrüßung', text: 'Hallo, ich bin Mara. Schön, dass du da bist.', spoken: 'Hallo, ich bin Mara. Schön, dass du da bist.'},
  {id: 's2', topic: 'Zahlen', text: 'Dein Kontextfenster ist auf 32.768 Tokens eingestellt.',
    spoken: 'Dein Kontextfenster ist auf zweiunddreißigtausendsiebenhundertachtundsechzig Tokens eingestellt.'}];
const sample = (voice, sid, rtf) => ({sentence: sid, file: voice + '-4c-' + sid + '.wav', synth_s: 0.5, audio_s: 2.5, rtf, first_audio_s: 0.12});
const TTS_RUN = {stamp: '20261204-153000', created_at: '2026-12-04T14:30:00+00:00', sample_cores: 4, sentences: SENTENCES, errors: 1,
  voices: [
    {id: 'piper-kerstin', group: 'piper', engine: 'piper', label: 'Kerstin', model: 'Piper, Kerstin (low, 16 kHz)', gender: 'weiblich', status: 'frei',
      voice_license: 'CC0 1.0 (Datensatz Kerstin, eigens für Sprachsynthese aufgenommen)', weights_license: 'MIT (rhasspy/piper-voices)', code_license: 'GPL-3.0-or-later',
      origin: 'https://huggingface.co/rhasspy/piper-voices (de_DE-kerstin-low)', note: 'Nur in niedriger Qualität (16 kHz) verfügbar.', ok: true, error: '',
      cores: 4, load_s: 1.234, peak_rss_mb: 1912.4, rtf_median: 0.214, first_audio_median_s: 0.118, samples: [sample('piper-kerstin', 's1', 0.21), sample('piper-kerstin', 's2', 0.22)]},
    {id: 'chatterbox-de', group: 'chatterbox', engine: 'chatterbox', label: 'Chatterbox Multilingual', model: 'Chatterbox Multilingual', gender: 'weiblich',
      status: 'pruefen', voice_license: 'MIT', weights_license: 'MIT', code_license: 'MIT', origin: 'resemble-ai/chatterbox', note: '', ok: false,
      error: 'RuntimeError: SHA-256 weicht ab', cores: 4, load_s: null, peak_rss_mb: 120, rtf_median: null, first_audio_median_s: null, samples: []}],
  groups: [{id: 'piper', label: 'Piper', engine_label: 'Piper', package: 'piper-tts==1.2.0', code_license: 'GPL-3.0-or-later', code_note: 'Nur als eigener Prozess.',
    files: 2, runs: [{cores: 4, ok: true, error: '', load_s: 1.234, warmup_s: 0.35, peak_rss_mb: 1912.4, rtf_median: 0.214, first_audio_median_s: 0.118}]},
  {id: 'chatterbox', label: 'Chatterbox Multilingual', engine_label: 'Chatterbox Multilingual', package: 'chatterbox-tts==0.1.7', code_license: 'MIT', code_note: '',
    files: 9, runs: [{cores: 4, ok: false, error: '', load_s: null, warmup_s: null, peak_rss_mb: 120, rtf_median: null, first_audio_median_s: null}]}]};
const IMAGE_RUN = {stamp: '20261205-101500', errors: 1, host: 'AMD EPYC, 16 Kerne, 64 GB RAM',
  runtime: {tag: 'master-1046-d308544', commit: 'd30854463dbc75fb3671209b79016bb0d8ac321e', license: 'MIT (stable-diffusion.cpp und ggml)'},
  prompts: [{id: 'p1', topic: 'Foto', seed: 42, text: 'A red fox sitting in a snowy forest at sunrise'},
    {id: 'p2', topic: 'Schrift', seed: 7, text: 'A chalkboard with the words "CoreAI" in white chalk'}],
  groups: [{id: 'zimage-turbo', label: 'Z-Image-Turbo (6B, Q8_0)', origin: 'Tongyi-MAI (Alibaba); GGUF von leejet, dem Autor von stable-diffusion.cpp',
    license: 'Apache-2.0', steps: 8, threads: 16, ok: true, error: '',
    images: [{prompt: 'p1', size: '512x512', ok: true, file: 'zimage-p1-512.png', wall_s: 1234.4, sampling_s: 1100.2, load_s: 12.4, text_s: 3.1, decode_s: 4, peak_rss_mb: 7987},
      {prompt: 'p2', size: '512x512', ok: false, file: '', error: 'out_of_memory'}],
    files: [{role: 'diffusion_model', repo: 'leejet/Z-Image-Turbo-GGUF', path: 'z_image_turbo-Q8_0.gguf', revision: 'abcdef1234567890', sha256: '0123456789abcdef0123', license: 'Apache-2.0'}]}]};
const IMAGE_RUNS = {ok: true, runs: [{stamp: IMAGE_RUN.stamp, images: 2, made: 1}, {stamp: '20261201-080000', images: 2, made: 2}], run: IMAGE_RUN};
const AB = {ok: true, state: 'completed', active: '', comparison: 'ponpoke_path_suspected', csrf_token: 'csrf-ab',
  cases: {qwen: {state: 'success', seconds: 62.3, peak_rss_mb: 9600, png_valid: true},
    ponpoke: {state: 'failed', error_code: 'image_worker_exit', exit_code: 137, error_type: 'MemoryError', seconds: 12, peak_rss_mb: 15800}}};
const now = Math.floor(Date.now() / 1000);

const admin = url => {
  const action = url.searchParams.get('action');
  switch (action) {
    case 'overview': return {ok: true, csrf_token: 'tok', settings: SETTINGS, permission_level: 0, client_address: {source: 'remote'}, external: EXTERNAL,
      stats: {users: 1204, sessions: 48, messages: 31200, memories: 96, lore_chunks: 310, user_knowledge_chunks: 42, browse_active: 0}};
    case 'users': return USERS;
    case 'model_access': return {ok: true, models: ['extern:cloud-core-1', 'llama3.2:latest'], grants: {3: ['llama3.2:latest']}, ollama: true};
    case 'memories': return {ok: true, items: [{id: 5, fact: FACT, scope: 'user', relevance: 4, username: 'lena@example.test'}]};
    case 'lore': return {ok: true, sources: [{source: 'kanon-und-regeln.docx', chunks: 12}],
      items: [{chunk_text: 'Mara Thorne ist eine Terranische Kognitive Intelligenz.', source: 'kanon-und-regeln.docx', chunk_no: 1, title: 'Einleitung'}]};
    case 'logs': return {ok: true, lines: ['[2026-12-07 09:15] Fehler: Verbindung abgelehnt']};
    case 'audit': return {ok: true, items: [{action_name: 'user_update', target_type: 'user', target_id: 3, actor: 'jörg', created_at: '2026-12-07 09:15:00'}]};
    case 'appearance': return {ok: true, appearance: {login_layout: 'stage', welcome_greeting: GREETING}};
    case 'websearch_settings': return WEB;
    case 'mail_settings': return MAIL;
    case 'tts_runs': return {ok: true, runs: [{stamp: TTS_RUN.stamp, created_at: TTS_RUN.created_at, voices: 2, spoken: 1, errors: 1}], run: TTS_RUN};
    case 'image_runs': return IMAGE_RUNS;
    case 'image_ab_status': return AB;
    case 'uninstall_status': return {ok: true, owner: true, available: true, queued: false, csrf_token: 'tok-un'};
    default: return {ok: true, csrf_token: 'tok'};
  }
};
const api = {
  'auth.php': () => ({ok: true, user_id: 1, username: OWNER, display_name: 'Jörg', permission_level: 0, is_guest: false, csrf_token: 'tok', avatars: {}}),
  'profile.php': () => ({ok: true, csrf_token: 'tok', profile: {display_name: 'Jörg', assistant_name: 'Mara', avatars: {}}}),
  'public_shell.php': () => ({ok: true, server_time: now, notice: {active: true, text: NOTICE, expires_at: now + 3600}}),
  'health.php': () => ({ok: true, version: '0.8.92', model: 'ember-core:e4b', checks: {database: true, schema: true, ollama: true, storage: true}}),
  'update.php': () => ({ok: true, running: false, state: 'idle', phase: '', version: '0.8.92'}),
  'admin.php': admin
};

(async () => {
  const browser = await chromium.launch({headless: true, executablePath: process.env.PW_CHROMIUM_PATH || undefined, args: ['--no-sandbox']});
  try {
    const context = await browser.newContext({viewport: {width: 1280, height: 900}, locale: 'de-DE', timezoneId: 'Europe/Berlin'});
    const deletionRequests = [];
    const retentionRequests = [];
    const noticeRequests = [];
    // 0.9.8 (#453): the leftover report and the owner's clean-up.
    const orphanReports = [];
    const orphanCleanups = [];
    const ledgerReports = [];
    const ledgerDeletes = [];
    let noticeReads = 0;
    let fixtureRole = 0;
    let noticeState = {source:'configuration',updated_at:null,revision:'a'.repeat(64),texts:{privacy:{de:'Eigene Datenwege <script>keine Ausführung</script>',en:'Own provider choices'},imprint:{de:'Eigener Betreiber ?lang=de',en:'Independent operator'}}};
    let auditPolicy = {configured:false,days:null,recommended_days:90};
    let accountDeleted = false;
    await context.addInitScript(() => {
      try {
        if (!sessionStorage.getItem('selftest-started')) {
          sessionStorage.setItem('selftest-started', '1');
          localStorage.setItem('emberCoreUI.preferences.v1', JSON.stringify({uiLanguage: 'en'}));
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
            // The engine translates the placeholder and title of a field, unless the field is marked as written.
            if (el.closest(keep) && (!el.matches('textarea, input') || el.closest('[data-no-translate], [translate="no"]'))) continue;
            if (!visible(el)) continue;
            for (const name of ['aria-label', 'title', 'placeholder']) if (el.getAttribute(name)) texts.push(el.getAttribute(name));
          }
          for (const select of box.querySelectorAll('select')) {
            if (!visible(select)) continue;
            for (const option of select.options) {
              if (option.textContent.trim() && !option.closest(keep)) texts.push(option.textContent.replace(/\s+/g, ' ').trim());
            }
          }
        }
        return texts;
      };
    });
    await context.route(ORIGIN + '/**', async route => {
      const url = new URL(route.request().url());
      const rel = decodeURIComponent(url.pathname.replace(/^\//, ''));
      if (rel.startsWith('api/')) {
        if (route.request().method() === 'POST') {
          const body = JSON.parse(route.request().postData() || '{}');
          if (rel === 'api/admin.php' && url.searchParams.get('action') === 'legal_notices_publish') {
            noticeRequests.push({body,csrf:route.request().headers()['x-coreui-csrf']});
            if (noticeRequests.length===1) return route.fulfill({status:503,json:{ok:false,error:'legal_notice_unavailable'}});
            noticeState={source:'published',updated_at:1796986800,revision:'b'.repeat(64),texts:body.texts};
            return route.fulfill({json:{ok:true,notices:noticeState}});
          }
          if (rel === 'api/admin.php' && url.searchParams.get('action') === 'audit_retention_save') {
            retentionRequests.push({body,csrf:route.request().headers()['x-coreui-csrf']});
            if (retentionRequests.length === 1) return route.fulfill({status:500,json:{ok:false,error:'audit_retention_save_failed'}});
            auditPolicy={configured:true,days:Number(body.days),selected_at:1796986800,recommended_days:90};
            return route.fulfill({json:{ok:true,retention:auditPolicy}});
          }
          if (rel === 'api/admin.php' && url.searchParams.get('action') === 'account_orphans_clean') {
            orphanCleanups.push({body,csrf:route.request().headers()['x-coreui-csrf']});
            if (orphanCleanups.length === 1) return route.fulfill({json:{ok:true,result:{cleaned:10,skipped:0,failed:0,next:'215',done:false}}});
            if (orphanCleanups.length === 2) return route.fulfill({json:{ok:true,result:{cleaned:1,skipped:1,failed:0,next:'240',done:true}}});
            return route.fulfill({status:500,json:{ok:false,error:'orphan_cleanup_failed'}});
          }
          if (rel === 'api/admin.php' && url.searchParams.get('action') === 'erasure_ledger_redelete') {
            ledgerDeletes.push({body,csrf:route.request().headers()['x-coreui-csrf']});
            if (ledgerDeletes.length === 1) return route.fulfill({json:{ok:true,result:{deleted:10,skipped:0,failed:0,next:'300',done:false}}});
            if (ledgerDeletes.length === 2) return route.fulfill({json:{ok:true,result:{deleted:1,skipped:1,failed:0,next:'320',done:true}}});
            return route.fulfill({status:503,json:{ok:false,error:'erasure_ledger_unavailable'}});
          }
          if (rel === 'api/admin.php' && url.searchParams.get('action') === 'user_delete') {
            deletionRequests.push({body,csrf:route.request().headers()['x-coreui-csrf']});
            if (deletionRequests.length === 1) return route.fulfill({status:503,json:{ok:false,error:'account_file_erasure_migration_required'}});
            accountDeleted = true;
            return route.fulfill({json:{ok:true,deleted:{files_deleted:0,files_queued:true}}});
          }
          return route.fulfill({json: {ok: true, csrf_token: 'tok'}});
        }
        if (rel === 'api/admin.php' && url.searchParams.get('action') === 'users' && accountDeleted) {
          return route.fulfill({json:{...USERS,items:USERS.items.filter(user=>user.id!==3)}});
        }
        if (rel === 'api/admin.php' && url.searchParams.get('action') === 'audit') {
          return route.fulfill({json:{...admin(url),retention:auditPolicy}});
        }
        if (rel === 'api/admin.php' && url.searchParams.get('action') === 'account_orphans') {
          orphanReports.push(fixtureRole);
          return route.fulfill({json:{ok:true,report:orphanReports.length === 1
            ? {accounts:3,rows:41,tables:6,audit_entries:2,folders:1,checked_at:1797286400}
            : {accounts:1,rows:2,tables:2,audit_entries:0,folders:0,checked_at:1797286460}}});
        }
        if (rel === 'api/admin.php' && url.searchParams.get('action') === 'erasure_ledger') {
          ledgerReports.push(fixtureRole);
          if (ledgerReports.length === 1) return route.fulfill({status:503,json:{ok:false,error:'erasure_ledger_invalid'}});
          const reports = [null,
            {returned:2,held:5,backups_known:true,backups:5,oldest_backup:1797000000,checked_at:'2026-12-14T10:00:00+00:00'},
            {returned:1,held:4,backups_known:false,backups:null,oldest_backup:null,checked_at:'2026-12-14T10:01:00+00:00'},
            {returned:0,held:4,backups_known:true,backups:0,oldest_backup:null,checked_at:'2026-12-14T10:02:00+00:00'}];
          return route.fulfill({json:{ok:true,report:reports[Math.min(ledgerReports.length - 1, 3)]}});
        }
        if (rel === 'api/auth.php') return route.fulfill({json:{...api['auth.php'](url),permission_level:fixtureRole}});
        if (rel === 'api/admin.php' && url.searchParams.get('action') === 'legal_notices') {
          noticeReads++;
          return route.fulfill({json:{ok:true,notices:noticeState}});
        }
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
    await page.goto(ORIGIN + '/admin/index.html#admin-uebersicht');
    await page.waitForFunction(() => !document.getElementById('adminNavGroup').hidden && /\/\//.test(document.getElementById('adminIdentity').textContent));
    assert.equal(await page.evaluate(() => document.documentElement.lang), 'en', 'the page is English');

    const KEEP = '[data-no-translate], [translate="no"], textarea, input, pre:not([data-ui-status]), [contenteditable], :not(html)[lang="de"]';
    const settle = () => page.waitForTimeout(300);
    const show = async view => {
      await page.click('#tab-' + view);
      await page.waitForFunction(v => { const s = document.getElementById('view-' + v); return s && !s.hidden; }, view);
      await settle();
    };
    const scope = view => ['#view-' + view];
    const texts = view => page.evaluate(([keep, list]) => window.__texts(keep, list), [KEEP, scope(view)]);
    const written = view => page.evaluate(sel => [...document.querySelectorAll(sel + ' [data-no-translate], ' + sel + ' [translate="no"]')]
      .filter(el => !el.closest('[hidden]')).map(el => el.textContent.replace(/\s+/g, ' ').trim()).filter(Boolean), '#view-' + view);
    const language = async lang => {
      await page.evaluate(lang => {
        localStorage.setItem('emberCoreUI.preferences.v1', JSON.stringify({uiLanguage: lang}));
        window.dispatchEvent(new CustomEvent('coreui:preferences'));
      }, lang);
      await settle();
    };
    const check = async (view, wanted, kept) => {
      const shown = await texts(view);
      if (process.env.DUMP) console.log('--- ' + view + '\n' + shown.join('\n'));
      const left = shown.filter(text => GERMAN.test(withoutNames(text)));
      assert.deepEqual(left, [], view + ': German left: ' + JSON.stringify(left));
      for (const text of wanted || []) assert.ok(shown.includes(text), view + ' shows ' + JSON.stringify(text) + '\n' + shown.join('\n'));
      const wrote = await written(view);
      for (const text of kept || []) assert.ok(wrote.includes(text), view + ' keeps ' + JSON.stringify(text) + ' as written: ' + JSON.stringify(wrote));
      // The same page in German: a text with words that reads the same in both languages is a text the
      // English file does not know, unless it is a name or a word English shares (SAME_BOTH).
      await language('de');
      const german = new Set(await texts(view));
      await language('en');
      const same = [...new Set(shown)].filter(text => german.has(text) && /[A-Za-zÄÖÜäöüß]/.test(text) && !SAME_BOTH.has(text)
        && !SAME_BOTH_LIKE.some(re => re.test(text)));
      if (process.env.COLLECT) { if (same.length) console.log('SAME ' + view + ' ' + JSON.stringify(same)); }
      else assert.deepEqual(same, [], view + ': the same in German and English: ' + JSON.stringify(same));
      return {shown, wrote};
    };

    // --- Übersicht: who is signed in -----------------------------------------------------------------
    await page.waitForFunction(() => document.querySelector('[data-stat="users"]').textContent !== '');
    await settle();
    await check('admin-uebersicht', ['OWNER', 'Overview'], [OWNER]);
    assert.equal(await page.textContent('#adminIdentity'), OWNER + ' // OWNER');

    // --- Benutzer: the list, an account's settings, its access to Cores, deleting it ------------------
    await show('admin-benutzer');
    await page.waitForFunction(() => document.querySelectorAll('#userRows > tr').length === 3);
    await settle();
    await check('admin-benutzer', ['PLAN PLUS', 'ACCESS (1)', 'all (owner)', 'standard Core'], [ACCOUNT, OWNER, 'lena@example.test // Mara']);
    assert.equal(await page.getAttribute('#userRows tr:nth-child(2) input[type="datetime-local"]', 'title'), BAN, 'why an account is banned stays as written');
    await page.click('#userRows tr:nth-child(3) .user-edit-toggle');
    await page.waitForSelector('.user-edit-row');
    await settle();
    await check('admin-benutzer', ['Browser (off globally)', 'Used: 1.5 GB. Empty: the default of all accounts. 0: no limit.',
      'Plus: Web search, Browser, Python, Images; 200 messages per day; context window up to 128K.'], [ACCOUNT]);
    await page.click('#userRows tr:nth-child(3) .user-edit-toggle');
    await page.click('#userRows tr:nth-child(3) .model-access-toggle');
    await page.waitForSelector('.model-access-row');
    await settle();
    await check('admin-benutzer', ['Cores from outside CoreAI and external Cores for ' + ACCOUNT + '. The Cores of the TCI need no access.', '(external)'],
      ['cloud-core-1', 'llama3.2:latest']);
    await page.click('#userRows tr:nth-child(3) .model-access-toggle');
    await page.click('#userRows tr:nth-child(3) .user-delete-toggle');
    await page.waitForSelector('.user-delete-row');
    await settle();
    await check('admin-benutzer', ['Delete the account ' + ACCOUNT + ' (lena@example.test) for good?', 'Confirmation: lena@example.test'], ['lena@example.test']);
    assert.equal(await page.isDisabled('.user-delete-actions .danger'),true,'typed identity required');
    await page.fill('.user-delete-confirm input','lena@example.test');
    await page.click('.user-delete-actions .danger');
    await page.waitForFunction(()=>document.querySelector('.admin-flash, #adminFlash')?.textContent.includes('update CoreAI first'));
    assert.doesNotMatch(await page.textContent('#adminFlash'),GERMAN,'schema refusal is translated');
    assert.equal(accountDeleted,false,'missing migration keeps the account');
    assert.equal(await page.locator('#userRows > tr').count(),4,'account and confirmation remain after refusal');
    await page.click('.user-delete-actions .danger');
    await page.waitForFunction(()=>document.querySelectorAll('#userRows > tr').length===2);
    await settle();
    assert.equal(deletionRequests.length,2,'one request per explicit attempt');
    for (const request of deletionRequests) {
      assert.equal(request.body.user_id,3); assert.equal(request.body.confirm,'lena@example.test'); assert.equal(request.csrf,'tok');
    }
    assert.equal(await page.textContent('#adminFlash'),'The account has been deleted. File erasure is queued; failed attempts will be retried.');
    await check('admin-benutzer');

    // --- Zugang und Schutz, Betrieb ------------------------------------------------------------------
    await show('admin-zugang');
    await check('admin-zugang', ['Abuse protection', 'VISITOR ADDRESS NOT RECOGNISABLE']);
    await show('admin-betrieb');
    await page.waitForFunction(() => document.querySelectorAll('#ttsVoices .tts-voice').length === 2 && document.querySelectorAll('#imageModels .img-model').length === 1
      && /Researcher/.test(document.getElementById('view-admin-betrieb').textContent) && !document.getElementById('imageAbCard').hidden);
    await settle();
    const ops = await check('admin-betrieb', [
      'Run of 05/12/2026, 10:15: 1 of 2 images created, 1 error (see report.md).', '8 steps, 16 threads', '1,234 s in total, steps 1,100 s', '7.8 GB',
      'No image: out_of_memory', 'Run of 04/12/2026, 15:30: 1 of 2 voices spoke, samples with 4 CPU cores, 1 error (see report.md).', '0.21', '1.2 s', '1,912 MB',
      'Sentence 1 missing', 'Off. All accounts use their local Cores. Still missing to switch it on: base URL missing, API key missing (paste it in the API KEY field), '
        + 'no external Core on offer yet (LOAD CORES FROM THE PROVIDER or add one by hand).',
      'Active: 1,204 of 900 requests in the last 31 days. Tavily plan Researcher, usage according to Tavily 1,204 of 2,000, no pay-as-you-go (checked on 07/12/2026, 09:15).',
      'Not set up. Without a key CoreAI never asks Ollama web search.', 'Set up: smtp.example.com:587, STARTTLS, signing in as coreai@example.com. Saved on 09/11/2026, 10:30.',
      'Image created successfully and PNG checked · Run time: 62.3 s · RAM peak: 9.4 GiB', 'Ready. The data is moved to a private archive, not deleted.',
      'TYPE COREAI ENTFERNEN TO CONFIRM'],
      [GREETING, 'Z-Image-Turbo (6B, Q8_0)', 'Kerstin', 'Begrüßung:', 'Hallo, ich bin Mara. Schön, dass du da bist.']);
    // The commands to start a test run are hidden once runs exist; they are never translated either way.
    assert.deepEqual(await page.evaluate(() => [...document.querySelectorAll('#view-admin-betrieb code')]
      .filter(code => /spike\.sh/.test(code.textContent)).map(code => code.getAttribute('translate') + ' ' + code.textContent)),
      ['no sudo bash /opt/ember-coreui/scripts/tts-spike.sh', 'no sudo bash /opt/ember-coreui/scripts/image-spike.sh'], 'the commands stay as written');
    assert.ok(ops.shown.some(text => /^ACTIVE: \d+:\d\d left$/.test(text)), 'the notice says how long it is on: ' + ops.shown.join(' | '));
    assert.equal(await page.inputValue('#systemNoticeText'), NOTICE, 'the notice keeps its text');
    assert.equal(await page.textContent('#systemNoticePreview'), NOTICE, 'the preview of the notice stays as written');
    assert.equal(await page.getAttribute('#uninstallConfirm, [placeholder="COREAI ENTFERNEN"]', 'placeholder'), 'COREAI ENTFERNEN', 'the confirmation phrase stays German');
    // The owner's notice runs across every page as written.
    assert.equal(await page.evaluate(() => document.querySelector('.coreui-system-ticker-readable').textContent), NOTICE);
    assert.equal(await page.evaluate(() => document.querySelector('.coreui-system-ticker').hasAttribute('data-no-translate')), true);

    // --- Memory, Lore, Protokoll, Audit --------------------------------------------------------------
    await show('admin-memory');
    await page.waitForSelector('#adminMemoryRows .memory-admin-item');
    await settle();
    await check('admin-memory', [], [FACT, '#5 // USER // REL.4 // lena@example.test']);
    await show('admin-lore');
    await page.waitForSelector('#loreResults .lore-item');
    await settle();
    await check('admin-lore', [], ['kanon-und-regeln.docx // 12 CHUNKS', 'Mara Thorne ist eine Terranische Kognitive Intelligenz.']);
    await show('admin-protokoll');
    await page.waitForFunction(() => /Verbindung abgelehnt/.test(document.getElementById('logOutput').textContent));
    await settle();
    await check('admin-protokoll', []);
    assert.equal(await page.textContent('#logOutput'), '[2026-12-07 09:15] Fehler: Verbindung abgelehnt', 'the log lines stay as the server wrote them');
    assert.equal(await page.evaluate(() => document.getElementById('logOutput').hasAttribute('data-ui-status')), false);
    await show('admin-audit');
    await page.waitForSelector('#auditRows .audit-item');
    await settle();
    await check('admin-audit', [], ['user_update // user:3', 'jörg // 2026-12-07 09:15:00']);

    assert.equal(retentionRequests.length,0,'opening audit never selects a retention policy');
    assert.equal(await page.inputValue('#auditRetentionDays'),'');
    assert.equal(await page.isDisabled('#saveAuditRetention'),true);
    await check('admin-audit',['No retention period selected. Suggestion: 90 days.','After 180 days','After 365 days']);
    await page.selectOption('#auditRetentionDays','90');
    page.once('dialog',dialog=>dialog.dismiss());
    await page.click('#saveAuditRetention');await settle();
    assert.equal(retentionRequests.length,0,'cancelling activation sends no request');
    page.once('dialog',dialog=>dialog.accept());
    await page.click('#saveAuditRetention');await settle();
    assert.equal(await page.textContent('#adminFlash'),'The retention period could not be saved.');
    assert.equal(await page.inputValue('#auditRetentionDays'),'90','failed save preserves choice for retry');
    page.once('dialog',dialog=>dialog.accept());
    await page.click('#saveAuditRetention');await settle();
    assert.equal(await page.textContent('#adminFlash'),'Retention period saved. Backups are unaffected.');
    assert.equal(retentionRequests.length,2);
    for (const request of retentionRequests) assert.deepEqual(request,{body:{days:'90',confirm:'apply'},csrf:'tok'});
    await page.click('#reloadAudit');await settle();
    assert.equal(await page.inputValue('#auditRetentionDays'),'90','saved policy restored on reload');
    await page.selectOption('#auditRetentionDays','0');
    page.once('dialog',dialog=>dialog.accept());
    await page.click('#saveAuditRetention');await settle();
    await check('admin-audit',['No automatic pruning selected.']);

    // 0.9.8 (#453): leftovers of deleted accounts. Opening the view checks nothing; the owner checks, confirms and
    // cleans up in batches with the cursor the server returns; a failure is reported and the report is read again.
    assert.equal(orphanReports.length, 0, 'opening audit runs no leftover check');
    assert.equal(await page.isVisible('#accountOrphansCard'), true, 'the owner sees the leftover card');
    assert.equal(await page.isDisabled('#cleanAccountOrphans'), true, 'nothing to remove before a check');
    await check('admin-audit', ['Leftovers of deleted accounts', 'Not checked yet.', 'CHECK', 'REMOVE LEFTOVERS']);
    await page.click('#checkAccountOrphans'); await settle();
    assert.equal(await page.textContent('#accountOrphansState'),
      'Leftovers of 3 deleted accounts: 41 database rows in 6 tables, 2 audit records with names, 1 folder.');
    assert.equal(await page.isDisabled('#cleanAccountOrphans'), false);
    page.once('dialog', dialog => dialog.dismiss());
    await page.click('#cleanAccountOrphans'); await settle();
    assert.equal(orphanCleanups.length, 0, 'cancelling the confirmation sends no request');
    let orphanQuestion = '';
    page.once('dialog', dialog => { orphanQuestion = dialog.message(); dialog.accept(); });
    await page.click('#cleanAccountOrphans'); await settle();
    assert.equal(orphanQuestion, 'The leftovers of deleted accounts that were found will be removed permanently, files through file erasure. Clean up now?');
    assert.deepEqual(orphanCleanups, [{body:{confirm:'clean',after:'0'},csrf:'tok'}, {body:{confirm:'clean',after:'215'},csrf:'tok'}],
      'two batches, the second from the cursor of the first');
    assert.equal(await page.textContent('#adminFlash'), 'Cleaned: 11 accounts. Skipped: 1. Failed: 0.');
    assert.equal(orphanReports.length, 2, 'the report is read again after the clean-up');
    assert.equal(await page.textContent('#accountOrphansState'),
      'Leftovers of 1 deleted account: 2 database rows in 2 tables, 0 audit records with names, 0 folders.');
    page.once('dialog', dialog => dialog.accept());
    await page.click('#cleanAccountOrphans'); await settle();
    assert.equal(await page.textContent('#adminFlash'), 'The cleanup failed. Please try again.');
    assert.equal(orphanCleanups.length, 3, 'a failed batch is not repeated on its own');
    assert.equal(await page.isDisabled('#checkAccountOrphans'), false, 'the check stays available after a failure');

    // 0.9.9 (#453): deleted accounts that came back with a restored backup. Opening checks nothing; a damaged
    // ledger is named; the owner confirms and deletes again in batches; a missing ledger stops it with its reason.
    assert.equal(ledgerReports.length, 0, 'opening audit runs no ledger check');
    assert.equal(await page.isVisible('#erasureLedgerCard'), true, 'the owner sees the ledger card');
    assert.equal(await page.isDisabled('#redeleteErasureLedger'), true, 'nothing to delete before a check');
    await check('admin-audit', ['Deleted accounts that came back', 'DELETE AGAIN',
      'The updater keeps the last five backups, none older than 90 days. Copies outside CoreAI are not covered; after restoring from such a copy, check here.']);
    await page.click('#checkErasureLedger'); await settle();
    assert.equal(await page.textContent('#erasureLedgerState'),
      'The deletion ledger is damaged. Without it nothing is deleted; the preflight shows how to repair it.');
    assert.equal(await page.isDisabled('#redeleteErasureLedger'), true, 'nothing to delete with a damaged ledger');
    await page.click('#checkErasureLedger'); await settle();
    assert.equal(await page.textContent('#erasureLedgerState'), 'Deleted accounts that came back: 2.');
    assert.equal(await page.textContent('#erasureLedgerHeld'), 'Recorded deletions: 5. Updater backups: 5.');
    assert.equal(await page.isDisabled('#redeleteErasureLedger'), false);
    page.once('dialog', dialog => dialog.dismiss());
    await page.click('#redeleteErasureLedger'); await settle();
    assert.equal(ledgerDeletes.length, 0, 'cancelling the confirmation sends no request');
    let ledgerQuestion = '';
    page.once('dialog', dialog => { ledgerQuestion = dialog.message(); dialog.accept(); });
    await page.click('#redeleteErasureLedger'); await settle();
    assert.equal(ledgerQuestion, 'The accounts that came back will be deleted again permanently with all their content, files through file erasure. Delete now?');
    assert.deepEqual(ledgerDeletes, [{body:{confirm:'delete',after:'0'},csrf:'tok'}, {body:{confirm:'delete',after:'300'},csrf:'tok'}],
      'two batches, the second from the cursor of the first');
    assert.equal(await page.textContent('#adminFlash'), 'Deleted again: 11 accounts. Skipped: 1. Failed: 0.');
    assert.equal(ledgerReports.length, 3, 'the ledger is read again after deleting');
    assert.equal(await page.textContent('#erasureLedgerState'), 'Deleted accounts that came back: 1.');
    assert.equal(await page.textContent('#erasureLedgerHeld'), "Recorded deletions: 4. The updater's backup list is missing; every entry is kept.");
    page.once('dialog', dialog => dialog.accept());
    await page.click('#redeleteErasureLedger'); await settle();
    assert.equal(await page.textContent('#adminFlash'),
      'The deletion ledger cannot be reached. Without it nothing is deleted. Please update CoreAI or check the var/account-erasure folder.');
    assert.equal(ledgerDeletes.length, 3, 'a failed batch is not repeated on its own');
    assert.equal(await page.textContent('#erasureLedgerState'), 'No deleted accounts have come back.');
    assert.equal(await page.textContent('#erasureLedgerHeld'), 'Recorded deletions: 4. Updater backups: 0.');
    assert.equal(await page.isDisabled('#redeleteErasureLedger'), true, 'nothing left to delete');
    assert.equal(await page.isDisabled('#checkErasureLedger'), false, 'the check stays available');

    // --- Installation-owned legal information, with no automatic publication ---------------------------
    await show('admin-rechtliches');
    await page.waitForFunction(()=>!document.getElementById('legalEditorFields').hidden);
    await settle();
    await check('admin-rechtliches',['Legal information','Text preview','PUBLISH NOTICES']);
    assert.equal(noticeReads,1);assert.equal(noticeRequests.length,0);
    assert.equal(await page.locator('#view-admin-rechtliches a[lang="en"]').nth(0).getAttribute('href'),'../api/privacy_notice.php?document=imprint&lang=en');
    assert.equal(await page.locator('#view-admin-rechtliches a[lang="en"]').nth(1).getAttribute('href'),'../api/privacy_notice.php?lang=en');
    assert.equal(await page.inputValue('#legalPrivacyDe'),noticeState.texts.privacy.de,'operator text stays German');
    await page.fill('#legalImprintDe','Neuer Betreiber <img src=x onerror=alert(1)>');
    await page.selectOption('#legalPreviewChoice','imprint:de');await settle();
    assert.equal(await page.textContent('#legalTextPreview'),'Neuer Betreiber <img src=x onerror=alert(1)>');
    assert.equal(await page.locator('#legalTextPreview img').count(),0,'preview is plain text');
    page.once('dialog',dialog=>dialog.dismiss());await page.click('#publishLegalNotices');await settle();
    assert.equal(noticeRequests.length,0,'cancel leaves publication untouched');
    page.once('dialog',dialog=>dialog.accept());await page.click('#publishLegalNotices');await settle();
    assert.equal(await page.textContent('#adminFlash'),'The legal information could not be published. Your input is preserved.');
    assert.equal(await page.inputValue('#legalImprintDe'),'Neuer Betreiber <img src=x onerror=alert(1)>');
    page.once('dialog',dialog=>dialog.accept());await page.click('#publishLegalNotices');await settle();
    assert.equal(await page.textContent('#adminFlash'),'Legal information published.');
    assert.equal(noticeRequests.length,2);
    for (const request of noticeRequests) {
      assert.equal(request.csrf,'tok');assert.equal(request.body.confirm,'publish');assert.equal(request.body.revision,'a'.repeat(64));
      assert.equal(request.body.texts.privacy.de,noticeState.texts.privacy.de);
      assert.equal(request.body.texts.imprint.en,'Independent operator');
      assert.equal(request.body.texts.imprint.de,'Neuer Betreiber <img src=x onerror=alert(1)>');
    }
    await page.click('#reloadLegalNotices');await settle();
    assert.equal(await page.inputValue('#legalImprintDe'),noticeState.texts.imprint.de,'published text reloads');
    await page.setViewportSize({width:390,height:844});
    await page.evaluate(()=>window.dispatchEvent(new Event('resize')));await settle();
    assert.ok(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+1),'legal editor fits a phone');
    await page.setViewportSize({width:1280,height:900});await settle();

    // --- Back to German --------------------------------------------------------------------------------
    await language('de');
    assert.equal(await page.evaluate(() => document.documentElement.lang), 'de', 'the page is German again');
    await show('admin-betrieb');
    const opsDe = await texts('admin-betrieb');
    for (const text of ['Lauf vom 05.12.2026, 10:15 Uhr: 1 von 2 Bildern erzeugt, 1 Fehler (siehe report.md).', 'ZUR BESTÄTIGUNG COREAI ENTFERNEN EINGEBEN', '0,21']) {
      assert.ok(opsDe.includes(text), 'German again: ' + text + '\n' + opsDe.join('\n'));
    }
    await show('admin-uebersicht');
    assert.equal(await page.textContent('#adminIdentity'), OWNER + ' // INHABER');
    fixtureRole=1;
    await page.reload();await page.waitForFunction(()=>/ADMIN/.test(document.getElementById('adminIdentity').textContent));
    assert.equal(await page.locator('#tab-admin-rechtliches').isVisible(),false,'ordinary admin cannot open publisher');
    const readsBefore=noticeReads;
    await page.goto(ORIGIN+'/admin/index.html#admin-rechtliches');await settle();
    assert.equal(noticeReads,readsBefore,'direct hash does not fetch owner text for another role');
    await page.goto(ORIGIN+'/admin/index.html#admin-audit');await page.waitForSelector('#auditRows .audit-item');await settle();
    assert.equal(await page.isVisible('#accountOrphansCard'),false,'an ordinary admin does not see the leftover card');
    assert.equal(orphanReports.filter(role=>role!==0).length,0,'no leftover check for another role');
    assert.equal(await page.isVisible('#erasureLedgerCard'),false,'an ordinary admin does not see the ledger card');
    assert.equal(ledgerReports.filter(role=>role!==0).length,0,'no ledger check for another role');
    assert.deepEqual(errors, [], 'no page errors');
  } finally {
    await browser.close();
  }
  console.log('CoreAI Admin Core in English in a browser: overview, users with settings, access and deleting, access and protection, operation with the '
    + 'samples, the fallback search, email, the A/B test and removing CoreAI, memory, lore, log and audit in English, German figures the '
    + 'English way, what people wrote and what a test run recorded kept, the confirmation phrase German, German again OK');
})().catch(error => { console.error('CoreAI Admin Core in English FAIL: ' + (error && error.stack || error)); process.exit(1); });
