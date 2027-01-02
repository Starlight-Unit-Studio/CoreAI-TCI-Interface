// CoreAI 0.9.64: the personal TCI's page in a real browser (Playwright).
//   node scripts/personal-tci-ui-selftest.cjs [screenshot-dir]
// Serves app.html, team.html and admin/index.html with stand-ins for the APIs (only synthetic test data:
// the account "Test Person", the TCI "Nova"). Checks: the middle tab and the sidebar lead to the TCI's page
// and the team bridge is a tile in the areas; editing, the picture with its square crop, the menu (home
// screen, memories, pause and resume, delete with the name), the chat's own conversations (area=tci on list
// and create) and its error texts; a switched-off area, a guest and a missing migration; the home screen
// opens the TCI's page when CoreAI is opened; the owner's switch in Admin Core; English; the phone; no HTML
// from the server is ever drawn as HTML.
// 0.9.65: a ready TCI named TCI is there on the first visit (asked for with ensure=1 by its page only, never
// by Mara's); its own pet stands fixed at the top of the chat with its name below (dragging does not move
// it, Mara's movable pet is not on this page) and follows the chat's activity; figure and name open its
// overview (close, the menu above it, the pencil opens the edit dialog above it, its conversations open the
// chat); the pet choice (never Mara's pet) is sent with the save; Escape goes back one step at a time;
// after a deletion a new, empty TCI is there.
// 0.9.66: the overview is its profile page: its real state (Bereit, Arbeitet gerade, Pausiert), the pencil opens
// a small menu (Bild und Pet ändern, Namen bearbeiten), a bar with two areas (Unterhaltungen, Identität; arrow
// keys switch), Identität with two cards in its own voice: Persönlichkeit opens the dialog with four presets
// and its own words (the preselected one is kept as nothing), Gedächtnis opens its memories and counts them; the
// chat menu has Persönlichkeit too; switched off, the cards cannot be opened; English; the phone.
// 0.9.67: one chat without end: its page opens that chat (after a reload too), the first message makes it, "new" is
// that chat, there is no list of conversations and no tab bar (the profile page shows its identity at once); the
// chat has no tool bar, no Core choice, no Neuer Chat and no pin, archive or delete; while it works a small icon of
// what it does stands in the live row instead of the work path; a failed answer names the TCI; the note when it
// still works in an earlier conversation; the owner's Core for every TCI in Admin Core (installed Cores only).
// 0.9.68: the profile page has a bar with two areas again, Aktivitäten (first) and Identität (arrow keys switch). The
// activities come from the server (synthetic here): the person's words as their title (text, never HTML), status,
// latest message in the chat's step names, the time; sorted by the last update or by status; the count when more
// exist; a tap shows the history (Escape and "Alle Aktivitäten" go back), "Im Chat ansehen" shows the request in the
// chat; an open activity is read again after five seconds; a missing migration, a failed reading and a gone
// activity say so; switched off, nothing is read; English; the phone.
// 0.9.69: a third area Freigaben between them (its rights per tool with their levels, the active website permissions
// with Zurücknehmen, the history of the person's decisions; a change is sent with the token and says what it stopped);
// the decisions in an activity (a research plan to start or cancel, a website to allow, a submit to confirm, with
// Erlauben armed after a moment and Schreiben beenden always possible); a request done only in part has its own
// status; in the TCI's chat the + menu only attaches and the input starts with one line and grows up to ten.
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

// The pets as api/pets.php lists them: Mara's, two built-in ones and one of the account's own.
const PETS = {
  mara: {id: 'mara', name: 'Mara Thorne', url: './images/pets/mara.webp', frames: 8, frame_px: 192, sprite_version: 2, own: false},
  nova: {id: 'nova', name: 'Nova', url: './images/pets/nova.png', frames: 6, frame_px: 32, sprite_version: 0, own: false},
  komet: {id: 'komet', name: 'Komet', url: './images/pets/komet.png', frames: 6, frame_px: 32, sprite_version: 0, own: false},
  u5: {id: 'u5', name: 'Eigenes <i>Testpet</i>', url: './images/pets/luna.png', frames: 6, frame_px: 32, sprite_version: 0, own: true},
};
// Synthetic presets: the page shows what the server sends.
const PRESETS = [
  {id: 'herzlich', label: 'Herzlich und hilfsbereit', text: 'Herzlich und hilfsbereit. (Testvorlage)', text_en: 'Warm and helpful. (test preset)'},
  {id: 'direkt', label: 'Direkt und knapp', text: 'Direkt und knapp. (Testvorlage)', text_en: 'Direct and brief. (test preset)'},
  {id: 'frech', label: 'Frech und verspielt', text: 'Frech und verspielt. (Testvorlage)', text_en: 'Cheeky and playful. (test preset)'},
  {id: 'ruhig', label: 'Ruhig und sachlich', text: 'Ruhig und sachlich. (Testvorlage)', text_en: 'Calm and matter-of-fact. (test preset)'},
];
let madeTcis = 0;
function readyTci() {
  madeTcis++;
  return {id: 'tci_' + String(madeTcis).padStart(24, '0'), name: 'TCI', role: '', instructions: '', status: 'active', paused: false,
    home_screen: false, read_account_memories: false, avatar_url: null, pet: PETS.nova, pet_choice: 'nova', personality: ''};
}

// 0.9.68: synthetic activities as api/personal_tci.php sends them, with times counted back from now.
const MIN = 60 * 1000;
const ago = ms => new Date(Date.now() - ms).toISOString();
function step(kind, state, title, ms) { return {kind, state, title, time: ago(ms)}; }
function sampleActivities() {
  return [
    {id: 101, title: 'Suche Zugverbindungen nach Testhausen', state: 'attention', wait: 'login', created_at: ago(10 * MIN), updated_at: ago(3 * MIN),
      last: {title: 'Browserauftrag eingereiht', state: 'running', time: ago(3 * MIN)},
      history: [step('run', 'running', 'Auftrag gestartet', 10 * MIN), step('tool', 'running', 'Browserauftrag eingereiht', 9 * MIN),
        step('commentary', 'info', 'Website wird geöffnet', 8 * MIN), step('commentary', 'info', 'Browser meldet ein Hindernis', 3 * MIN)]},
    {id: 102, title: 'Erstelle eine Liste <b>fett</b>', state: 'done', wait: null, created_at: ago(4 * MIN), updated_at: ago(1 * MIN),
      last: {title: 'Antwort gespeichert', state: 'success', time: ago(1 * MIN)},
      history: [step('run', 'running', 'Auftrag gestartet', 4 * MIN), step('artifact', 'success', 'Datei aus Arbeitsordner uebernommen', 2 * MIN),
        step('run', 'success', 'Antwort gespeichert', 1 * MIN)]},
    {id: 103, title: '', state: 'failed', wait: null, created_at: ago(2 * 24 * 60 * MIN), updated_at: ago(2 * 24 * 60 * MIN),
      last: {title: 'Python-Zeitlimit erreicht', state: 'error', time: ago(2 * 24 * 60 * MIN)}, history: []},
    {id: 104, title: 'Bild von einem Leuchtturm', state: 'running', wait: null, created_at: ago(6 * MIN), updated_at: ago(5 * MIN),
      last: {title: 'Bild wird vorbereitet', state: 'running', time: ago(5 * MIN)}, history: [step('tool', 'running', 'Bild wird vorbereitet', 5 * MIN)]},
    {id: 105, title: 'Baue die Testseite weiter', state: 'paused', wait: null, created_at: ago(40 * MIN), updated_at: ago(20 * MIN),
      last: {title: 'Bestaetigter Projektstand wird fortgesetzt', state: 'running', time: ago(20 * MIN)}, history: []},
    {id: 106, title: 'Fasse den Testbericht zusammen', state: 'waiting', wait: null, created_at: ago(7 * MIN), updated_at: ago(7 * MIN),
      last: {title: 'Auftrag gestartet', state: 'running', time: ago(7 * MIN)}, history: []},
    {id: 107, title: 'Übersetze den Testtext', state: 'cancelled', wait: null, created_at: ago(26 * 60 * MIN), updated_at: ago(25 * 60 * MIN),
      last: {title: 'Auftrag auf Wunsch abgebrochen', state: 'info', time: ago(25 * 60 * MIN)}, history: []},
  ];
}

// 0.9.69: its rights, a website permission and decisions, as api/personal_tci.php sends them (synthetic hosts only).
const LEVELS = {web: ['allow', 'deny'], browse: ['allow', 'deny'], browse_write: ['allow', 'ask', 'deny'], research: ['auto', 'ask', 'deny'],
  image: ['allow', 'deny'], python: ['allow', 'deny']};
function sampleApprovals() {
  const defaults = {web: 'allow', browse: 'allow', browse_write: 'ask', research: 'auto', image: 'allow', python: 'allow'};
  return {ok: true, available: true, reason: '', rights: Object.keys(LEVELS).map(tool => ({tool, level: defaults[tool], levels: LEVELS[tool],
    default: defaults[tool], server: tool !== 'image'})),
    grants: [{job_id: 77, session_id: 'cs_tcitest1', origin: 'https://shop.example', host: 'shop.example', seconds_left: 1500,
      granted_at: ago(5 * MIN), activity: 101}],
    history: [{source: 'browser', event: 'site_granted', subject: '', host: 'shop.example', detail: '', time: ago(5 * MIN)},
      {source: 'research', event: 'started', subject: '', host: '', detail: 'Testfrage', time: ago(30 * MIN)}]};
}
function decisionActivities() {
  return [
    {id: 201, title: 'Recherchiere das Testthema', state: 'attention', wait: 'research_plan', created_at: ago(6 * MIN), updated_at: ago(2 * MIN),
      last: {title: 'Rechercheplan erstellt', state: 'info', time: ago(2 * MIN)}, history: [],
      decision: {type: 'research', id: 31, status: 'planned', title: 'Testthema', steps: ['Quellen sammeln', 'Bericht schreiben'], may_start: true}},
    {id: 202, title: 'Trag mich im Testformular ein', state: 'attention', wait: 'write_site', created_at: ago(4 * MIN), updated_at: ago(1 * MIN),
      last: {title: 'Browserauftrag eingereiht', state: 'running', time: ago(1 * MIN)}, history: [],
      decision: {type: 'browser', session_id: 'cs_tcitest1', job_id: 88, may_allow: true,
        wait: {seq: 3, kind: 'write_site', write_id: 12, origin: 'https://form.example', host: 'form.example', action: '', label: 'Anmeldung zum Testkurs',
          page: '', fields: [], seconds_left: 600}}},
    {id: 203, title: 'Sende das Testformular ab', state: 'attention', wait: 'write_commit', created_at: ago(3 * MIN), updated_at: ago(1 * MIN),
      last: {title: 'Browserauftrag eingereiht', state: 'running', time: ago(1 * MIN)}, history: [],
      decision: {type: 'browser', session_id: 'cs_tcitest1', job_id: 89, may_allow: false,
        wait: {seq: 5, kind: 'write_commit', write_id: 14, origin: 'https://form.example', host: 'form.example', action: 'submit', label: 'Formular absenden',
          page: '', fields: [{label: 'Name', length: 11, preview: 'Test Person'}], seconds_left: 600}}},
  ];
}

function server(opts) {
  const o = Object.assign({reason: '', guest: false, tci: null, level: 0, memories: null, ensure: true, pending: '',
    activities: [], activitiesTotal: 0, activitiesFail: false, activitiesMigration: false, gone: [], sessions: [], messages: [],
    approvals: null}, opts || {});
  const st = {tci: o.tci, calls: [], posts: [], sessions: o.sessions.slice(), activities: o.activities, activitiesFail: o.activitiesFail, gone: o.gone,
    approvals: o.approvals || sampleApprovals(),
    memories: o.memories || [
    {id: 41, fact: 'Mag kurze Antworten <b>ohne</b> Umschweife', updated_at: '2026-12-28T09:00:00Z'},
    {id: 42, fact: 'Arbeitet an einem Testprojekt', updated_at: '2026-12-27T09:00:00Z'},
  ], admin: {schema_ready: true, enabled: true, saved: false, tci_count: 3, core: '', standard_core: 'ember-coreui:latest',
    cores: [{name: 'ember-coreui:latest', label: 'ember-coreui:latest', cloud: false}, {name: 'gemma4:26b-cloud', label: 'Gemma 4', cloud: true}, {name:'extern:api/model', label:'api/model', external:true, cloud:false, provider:'API Test'}]}};
  // 0.9.67: like the server, the state carries the TCI's one chat ('' before its first message).
  const state = () => ({ok: true, available: !o.reason, reason: o.reason, tci: st.tci,
    chat: st.tci && !o.reason ? {id: st.sessions[0] ? st.sessions[0].id : '', pending: o.pending} : null,
    limits: {name_chars: 48, role_chars: 160, instructions_chars: 4000, picture_mb: 4, personality_chars: 2000}, personality_presets: PRESETS});
  const fail = (error, status) => ({status, body: {ok: false, error}});
  function handle(method, url, body, headers, raw) {
    const file = url.pathname;
    st.req = {method, url, body};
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
    if (file === '/api/pets.php') {
      if (url.searchParams.get('action') === 'current') return {ok: true, pet: PETS.mara};
      return {ok: true, builtin: [PETS.mara, PETS.nova, PETS.komet], library: [], own: [PETS.u5], selected: 'mara', csrf_token: 'tok-tci'};
    }
    if (file === '/api/personal_tci.php') {
      // Like the server: only its page asks for the ready TCI (ensure=1), and every answer to a POST has one.
      const ensure = () => { if (!st.tci && !o.reason && o.ensure) st.tci = readyTci(); };
      const workspaceState=()=>({ok:true,tci_id:st.tci.id,feed:o.feed||[],ideas:o.ideas||[],goal_suggestions:o.goalSuggestions||[],goals:st.goals||[],paused:false,auto_feed_enabled:!!st.autoFeed,auto_feed_repeat_minutes:st.autoFeedRepeat||60,initiative_enabled:!!st.bgEnabled,proactive:st.proactive||{on:false,public_web:false,start:'00:00',end:'00:00',timezone:'UTC',taboos:''},auto_feed_status:st.autoFeed?'queued':''});
      if (method === 'GET' && url.searchParams.get('action') === 'workspace') return workspaceState();
      if (method === 'POST' && body?.action === 'workspace_feed_auto') { st.autoFeed=body.on; if (body.on && body.repeat_minutes) st.autoFeedRepeat=body.repeat_minutes; return workspaceState(); }
      if (method === 'POST' && body?.action === 'workspace_initiative') { st.bgEnabled=body.on; return workspaceState(); }
      if (method === 'POST' && body?.action === 'workspace_proactive') { st.proactive={on:body.on,public_web:body.public_web,start:body.start,end:body.end,timezone:body.timezone,taboos:body.taboos}; return workspaceState(); }
      if (method === 'POST' && body?.action === 'result_feedback') {
        if (st.feedbackFail) return fail('personal_tci_failed',500);
        const item=o.messages.find(x=>x.id===body.id);
        const ws=[...(o.feed||[]),...(o.ideas||[]),...(o.goalSuggestions||[])].find(x=>x.message_id===body.id);
        const actions=item?.tci_result_actions || ws?.actions;
        if (!actions) return fail('activity_not_found',404);
        actions.feedback=body.feedback;
        if (ws?.actions) ws.actions.feedback=body.feedback;
        return {ok:true,tci_id:st.tci.id,message_id:body.id,actions};
      }
      if (method === 'POST' && body?.action === 'workspace_goal') {
        st.goals=st.goals||[];
        if (body.operation==='save') {
          const goal={id:body.id||(10+st.goals.length),title:body.title,note:body.note,category:body.category,completed:false};
          if (body.id) Object.assign(st.goals.find(x=>x.id===body.id),goal); else st.goals.push(goal);
        } else if (body.operation==='delete') st.goals=st.goals.filter(x=>x.id!==body.id);
        else st.goals.find(x=>x.id===body.id).completed=body.operation==='complete';
        return workspaceState();
      }
      if (method === 'POST' && body?.action === 'workspace_feed_create') {
        return {ok:true,tci_id:st.tci.id,available:true,items:[],paused:false};
      }
      if (method === 'GET' && url.searchParams.get('action') === 'background') {
        return {ok:true, tci_id:st.tci.id, available:!!o.background, enabled:!!st.bgEnabled, items:st.bgItems||[], paused:false};
      }
      if (method === 'POST' && body && String(body.action).startsWith('background_')) {
        st.bgItems = st.bgItems || [];
        if (body.action === 'background_enable') st.bgEnabled = body.on;
        if (body.action === 'background_create') st.bgItems.push({id:900,goal:body.goal,status:'queued',origin:'manual',priority:1,result_message_id:0,repeat_minutes:body.repeat_minutes});
        if (body.action === 'background_edit') {
          const item = st.bgItems.find(x=>x.id===body.id);
          if (!item || item.origin!=='manual') return fail('activity_not_found',404);
          Object.assign(item,{goal:body.goal,repeat_minutes:body.repeat_minutes,status:item.status==='paused'?'paused':'queued',error:'',next_run_at:null});
        }
        if (body.action === 'background_delete') st.bgItems=st.bgItems.filter(x=>x.id!==body.id);
        if (body.action === 'background_update') {
          const item = st.bgItems.find(x=>x.id===body.id);
          if (!item) return fail('activity_not_found',404);
          const ops = {pause:'paused',resume:'queued',cancel:'cancelled',retry:'queued',retry_hourly:'queued',retry_daily:'queued'};
          if (ops[body.operation]) {
            item.status=ops[body.operation];
            if (body.operation.startsWith('retry')) {
              item.error=''; item.next_run_at=null;
              if (body.operation==='retry_hourly') item.repeat_minutes=60;
              if (body.operation==='retry_daily') item.repeat_minutes=1440;
            }
          }
          else item.priority=body.operation==='high'?2:1;
        }
        return {ok:true,tci_id:st.tci.id,available:!!o.background,enabled:!!st.bgEnabled,items:st.bgItems,paused:false};
      }
      // 0.9.68: its activities, and one with its history; the list never carries the history.
      if (method === 'GET' && url.searchParams.get('action') === 'activities') {
        if (o.reason) return fail(o.reason, 403);
        if (!st.tci) return fail('tci_not_found', 404);
        if (st.activitiesFail) return fail('personal_tci_failed', 500);
        return {ok: true, available: !o.activitiesMigration, reason: o.activitiesMigration ? 'migration_required' : '', tci_id: st.tci.id,
          items: st.activities.map(a => { const c = Object.assign({}, a); delete c.history; return c; }),
          total: o.activitiesTotal || st.activities.length};
      }
      if (method === 'GET' && url.searchParams.get('action') === 'activity') {
        // An activity that went between the list and its reading (its request was deleted) is not found.
        const a = st.gone.includes(Number(url.searchParams.get('id'))) ? null : st.activities.find(x => String(x.id) === url.searchParams.get('id'));
        return a ? {ok: true, tci_id: st.tci.id, activity: a} : fail('activity_not_found', 404);
      }
      // 0.9.69: its rights, its website permissions and the history of the person's decisions.
      if (method === 'GET' && url.searchParams.get('action') === 'approvals') {
        if (!st.tci) return fail('tci_not_found', 404);
        return Object.assign({tci_id: st.tci.id}, st.approvals);
      }
      const sent = method === 'POST' ? st.posts[st.posts.length - 1].body : null;
      if (sent && sent.action === 'set_right') {
        const r = st.approvals.rights.find(x => x.tool === sent.tool);
        if (!r || !r.levels.includes(sent.level)) return fail('invalid_input', 422);
        const before = r.level, changed = before !== sent.level;
        r.level = sent.level;
        if (changed) st.approvals.history.unshift({source: 'right', event: sent.level, subject: sent.tool, host: '', detail: before, time: new Date().toISOString()});
        const effects = sent.tool === 'browse_write' && sent.level === 'deny' ? {writing_stopped: true, tasks_stopped: false} : {};
        if (effects.writing_stopped) st.approvals.grants = [];
        return Object.assign({tci_id: st.tci.id}, st.approvals, {changed, effects});
      }
      if (method === 'GET') { if (url.searchParams.get('ensure') === '1') ensure(); return state(); }
      const answer = out => { if (!out.status) ensure(); return out.status ? out : Object.assign(state(), out.deleted ? {deleted: out.deleted} : {}); };
      return answer(post());
    }
    return other();
  }
  function post() {
    const body = st.posts[st.posts.length - 1].body, raw = st.posts[st.posts.length - 1].raw;
    {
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
        if ('pet' in body && body.pet === 'mara') return fail('pet_not_allowed', 422);
        if ('pet' in body && body.pet !== 'none' && !PETS[body.pet]) return fail('pet_not_found', 422);
        const pet = 'pet' in body ? (body.pet === 'none' ? {pet: null, pet_choice: 'none'} : {pet: PETS[body.pet], pet_choice: body.pet}) : {};
        st.tci = Object.assign({id: 'tci_0123456789abcdef01234567', status: 'active', paused: false, home_screen: false, avatar_url: null},
          st.tci || {}, {name, role: String(body.role || ''), instructions: String(body.instructions || ''), read_account_memories: body.read_account_memories}, pet);
        return state();
      }
      if (!st.tci) return fail('tci_not_found', 404);
      if (a === 'personality') {
        // Like the server: a text, at most 2000 characters; the preselected one (either language) is kept as nothing.
        if (typeof body.text !== 'string') return fail('invalid_input', 422);
        const own = body.text.replace(/\r\n?/g, '\n').trim();
        if ([...own].length > 2000) return fail('too_long', 422);
        st.tci = Object.assign({}, st.tci, {personality: own === PRESETS[0].text || own === PRESETS[0].text_en ? '' : own});
        return state();
      }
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
        // Its memories go with it; the next count of the new TCI's memories fails once on purpose.
        st.memories = [];
        st.memHold = true;
        return {deleted: {sessions: 1}};
      }
      return fail('unknown_action', 404);
    }
  }
  function other() {
    const {method, url, body} = st.req, file = url.pathname;
    if (file === '/api/console_sessions.php') {
      if (method === 'GET' && url.searchParams.get('action') === 'list') {
        return {ok: true, sessions: url.searchParams.get('area') === 'tci' ? st.sessions : [], csrf_token: 'tok-tci'};
      }
      if (method === 'GET' && url.searchParams.get('action') === 'projects') return {ok: true, projects: [], csrf_token: 'tok-tci'};
      // 0.9.67: the TCI's one chat is never archived, pinned or deleted on its own.
      if (method === 'POST' && body && ['archive', 'restore', 'pin', 'delete', 'delete_permanently'].includes(body.action)
          && st.sessions.some(x => x.id === body.id)) return fail('tci_chat_permanent', 409);
      // Its first message makes its one chat; every later one gets the same chat.
      if (method === 'POST' && body && body.action === 'create' && body.area === 'tci') {
        if (o.pending) return fail(o.pending, 409);
        if (st.sessions[0]) return {ok: true, session: st.sessions[0]};
      }
      if (method === 'POST' && body && body.action === 'create') {
        const ses = {id: 'cs_tcitest' + (st.sessions.length + 1), title: body.title, project_id: null, pinned: false, archived: false,
          created_at: '2026-12-29 10:00:00', updated_at: '2026-12-29 10:00:00', message_count: 0};
        if (body.area === 'tci') st.sessions.unshift(ses);
        return {ok: true, session: ses};
      }
      return {ok: true};
    }
    if (file === '/api/skill_packages.php') return {ok: true, options: [], chosen: []};
    // 0.9.69: a decision from an activity goes to the endpoint of its task, as in the chat.
    if (file === '/api/deep_research.php' && method === 'POST') {
      const a = st.activities.find(x => x.decision && x.decision.type === 'research' && x.decision.id === body.id);
      if (!a) return fail('not_found', 404);
      Object.assign(a, {state: body.action === 'start' ? 'running' : 'cancelled', wait: null, decision: null});
      return {ok: true};
    }
    if (file === '/api/console_browse_write.php' && method === 'POST') {
      if (body.decision === 'stop') { st.approvals.grants = st.approvals.grants.filter(g => g.job_id !== body.job_id); return {ok: true}; }
      const a = st.activities.find(x => x.decision && x.decision.type === 'browser' && x.decision.job_id === body.job_id);
      if (!a || body.seq !== a.decision.wait.seq || body.write_id !== a.decision.wait.write_id) return fail('browse_write_not_waiting', 409);
      Object.assign(a, {state: 'running', wait: null, decision: null});
      return {ok: true};
    }
    if (file === '/api/console_messages.php') {
      const mine = st.sessions.some(x => x.id === url.searchParams.get('session_id')) ? o.messages : [];
      return {ok: true, session_id: url.searchParams.get('session_id'), messages: mine, last_id: mine.length ? mine[mine.length - 1].id : 0,
        oldest_id: mine.length ? mine[0].id : 0, has_more_before: false};
    }
    if (file === '/api/chat.php' && method === 'POST') return {ok: false, error: 'tci_paused', session_id: body && body.session_id};
    if (file === '/api/memories.php') {
      if (method === 'GET' && st.memHold) return fail('unavailable', 503);
      if (method === 'GET') return url.searchParams.get('area') === 'tci' ? {ok: true, items: st.memories} : {ok: true, items: []};
      if (body && body.action === 'delete') { st.memories = st.memories.filter(m => m.id !== body.id); return {ok: true, deleted: true}; }
    }
    if (file === '/api/admin.php') {
      const action = url.searchParams.get('action');
      if (action === 'personal_tci_settings' || action === 'personal_tci_save') {
        if (o.level !== 0) return fail('owner_only', 403);
        if (action === 'personal_tci_save') {
          if (typeof body.enabled !== 'boolean') return fail('invalid_input', 400);
          if ('core' in body && body.core !== '' && !st.admin.cores.some(c => c.name === body.core)) return fail('invalid_core', 400);
          st.admin = Object.assign({}, st.admin, {enabled: body.enabled, saved: true}, 'core' in body ? {core: body.core} : {});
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
    // 0. 0.9.67 in the page's code: a failed answer in the TCI's chat names the TCI and points to no work path, and
    //    the TCI's chat draws no work path at all (only the live icon).
    {
      const app = fs.readFileSync(path.join(root, 'js', 'console-app.js'), 'utf8');
      const branch = app.slice(app.indexOf('function failedReplyText('), app.indexOf('var failedSession = sessionById(sessionId);'));
      ok(/if \(TCI_MODE\) \{\n\s+var who = state\.assistantName \|\| 'TCI';/.test(branch)
        && branch.includes("return '\u26a0 ' + who + ' konnte gerade nicht antworten. Du kannst die Nachricht erneut senden.';")
        && branch.includes("return '\u26a0 ' + who + ' wurde unterbrochen, bevor eine Antwort gespeichert war. Du kannst die Nachricht erneut senden.';")
        && !/Arbeitsweg|Fortschritt/.test(branch), 'code: a failed answer names the TCI, no work path');
      ok(app.includes("if (role === 'ember' && !TCI_MODE && record && Array.isArray(record.work_events)")
        && app.includes("if (window.CoreUIWorkEvents && events.length && !TCI_MODE) {")
        && app.includes("var verifiedTimeline = window.CoreUIWorkEvents && savedWork.length && !TCI_MODE"), 'code: the TCI\'s chat draws no work path');
      ok(app.includes("'tci_chat_permanent':  '\\u26a0 Der Chat mit deiner persönlichen TCI läuft immer weiter. Er lässt sich nicht einzeln archivieren, anheften oder löschen.',"),
        'code: the refusal of a chat action says why');
    }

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
      ok(!srv.st.calls.some(c => /personal_tci\.php.*ensure=1/.test(c)), 'chat: Mara\u2019s page never asks for a ready TCI');
      eq(srv.st.tci, null, 'chat: no TCI made by Mara\u2019s page');
      ok(!(await shown(tab, '#tciPetBtn')), 'chat: no TCI pet on Mara\u2019s chat');
      ok(await shown(tab, '.coreai-pet-dock'), 'chat: Mara\u2019s movable pet is there');
      ok(await shown(tab, '#btnNewSession') && await shown(tab, '#coreModeChip') && await shown(tab, '#reasonEffortChip'),
        'chat: Mara\u2019s chat keeps Neuer Chat and its Core and thinking choice');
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

    // 3. The TCI's page on the first visit: a ready TCI named TCI, its own pet fixed at the top with its name.
    const made = server();
    let {ctx, tab, srv, errors} = await open(browser, 'app.html?area=tci', {srv: made});
    ok(await tab.evaluate(() => document.documentElement.classList.contains('coreui-tci-mode')), 'tci: the mode is on');
    ok(srv.st.calls.includes('GET /api/personal_tci.php?action=get&ensure=1'), 'tci: its page asks for the ready TCI');
    eq(srv.st.tci && srv.st.tci.name, 'TCI', 'tci: a ready TCI named TCI');
    ok(!(await tab.$('#tciCreate')) && !(await tab.$('#tciCreateBtn')), 'tci: nothing to make any more');
    ok(!(await shown(tab, '#welcomeScreen')), 'tci: no Mara welcome');
    ok(await shown(tab, '#inputMessage'), 'tci: the input row at once');
    ok(srv.st.calls.includes('GET /api/console_sessions.php?action=list&area=tci'), 'tci: its own conversations');
    // 0.9.67: no Neuer Chat, no chat list, no tool bar and no Core choice (the owner chooses its Core in Admin Core).
    eq(await tab.evaluate(() => ['#btnNewSession', '#pinnedZone', '.session-zone', '#insightChips', '#coreInsights', '#composerCoreBtn',
      '#reasonEffortChip', '#coreModeChip'].filter(sel => { const n = document.querySelector(sel); return !n || getComputedStyle(n).display !== 'none'; })),
      [], 'tci: no Neuer Chat, no chat list, no tool bar, no Core choice');
    eq(await tab.evaluate(() => ['pin', 'archive', 'delete', 'lock', 'share', 'project', 'home'].filter(a => {
      const n = document.querySelector('#chatMenu [data-chat-action="' + a + '"]'); return !n || getComputedStyle(n).display !== 'none'; })),
      [], 'tci: its chat cannot be pinned, archived, deleted, locked, shared or moved');
    ok(!(await tab.evaluate(() => window.CoreAIChatApp.active())), 'tci: before its first message there is no chat yet');
    eq(await text(tab, '.header-title'), 'PERSÖNLICHE TCI', 'tci: the header names the page');
    eq(await tab.getAttribute('#sidebarPersonalTci', 'aria-current'), 'page', 'tci: the sidebar marks the page');
    ok(!(await shown(tab, '#sidebarProjectsToggle')), 'tci: no projects in the sidebar');
    ok(await shown(tab, '#tciPetBtn'), 'pet: at the top of the chat');
    eq(await text(tab, '#tciPetName'), 'TCI', 'pet: its name below the pet');
    eq(await tab.getAttribute('#tciPetFigure .coreai-pet', 'data-pet'), 'nova', 'pet: the preselected pet');
    eq(await tab.$$eval('#tciPetFigure .coreai-pet', l => l.length), 1, 'pet: one figure');
    ok(!(await shown(tab, '.coreai-pet-dock')), 'pet: Mara\u2019s movable pet is not on this page');
    eq(await tab.getAttribute('#tciPetBtn', 'aria-label'), 'Übersicht von TCI öffnen', 'pet: it says what a tap does');
    eq(await text(tab, '#tciHomeLead'), 'Ich bin deine persönliche TCI. Schreib mir, womit ich dir helfen kann. Tippe oben auf meinen Namen, um mir einen eigenen Namen, ein Bild und ein Pet zu geben.', 'tci: the untouched TCI says how to change it');
    eq(await text(tab, '#tciHome [data-ai-note]'), 'TCI ist eine KI und kann Fehler machen. Bricht ein Lauf ab, tippe unter der Antwort auf ↻.', 'tci: the note names it');
    {
      // Centred over the chat, right below the header; dragging does not move it.
      const box = await tab.locator('#tciPetBtn').boundingBox();
      const shell = await tab.locator('.app-shell').boundingBox();
      const head = await tab.locator('.app-header').boundingBox();
      ok(Math.abs((box.x + box.width / 2) - (shell.x + shell.width / 2)) <= 2, 'pet: centred over the chat');
      ok(box.y >= head.y + head.height - 1 && box.y <= head.y + head.height + 16, 'pet: right below the header');
      await tab.mouse.move(box.x + box.width / 2, box.y + 20);
      await tab.mouse.down();
      await tab.mouse.move(box.x + box.width / 2 - 160, box.y + 260, {steps: 8});
      await tab.mouse.up();
      await tab.waitForTimeout(200);
      const after = await tab.locator('#tciPetBtn').boundingBox();
      eq([Math.round(after.x), Math.round(after.y)], [Math.round(box.x), Math.round(box.y)], 'pet: dragging does not move it');
      if (!(await tab.locator('#tciOverview').isHidden())) await tab.click('#tciOverviewClose');
      await tab.evaluate(() => { const m = document.getElementById('messagesArea'); m.scrollTop = m.scrollHeight; });
      const scrolled = await tab.locator('#tciPetBtn').boundingBox();
      eq(Math.round(scrolled.y), Math.round(box.y), 'pet: it does not scroll with the chat');
    }
    // It follows the chat: working, then back.
    await tab.evaluate(() => window.CoreAIPets.setActivity('running'));
    eq(await tab.getAttribute('#tciPetFigure .coreai-pet', 'data-state'), 'running', 'pet: works with the chat');
    await tab.evaluate(() => window.CoreAIPets.setActivity('idle'));
    eq(await tab.getAttribute('#tciPetFigure .coreai-pet', 'data-state'), 'idle', 'pet: idle again');
    if (shots) await tab.screenshot({path: path.join(shots, 'personal-tci-ready.png')});

    // 4. Its name opens the overview: close, menu, the figure with the pencil, the name, its conversations.
    await tab.click('#tciPetName');
    ok(await shown(tab, '#tciOverview'), 'overview: the name opens it');
    eq(await tab.getAttribute('#tciPetBtn', 'aria-expanded'), 'true', 'overview: the button says so');
    ok(await shown(tab, '#tciOverviewClose') && await shown(tab, '#tciMenuBtn') && await shown(tab, '#tciOverviewEdit'), 'overview: close, menu and pencil');
    eq(await text(tab, '#tciOverviewName'), 'TCI', 'overview: the name');
    eq(await text(tab, '#tciOverviewRole'), 'Persönliche TCI', 'overview: what it is without a role');
    eq(await tab.getAttribute('#tciOverviewFigure .coreai-pet', 'data-pet'), 'nova', 'overview: the pet, bigger');
    // 0.9.66: the profile page with its real state. 0.9.67: one chat without end: no list of conversations, no new
    // conversation. 0.9.68: a bar with two areas, Aktivitäten first (here none yet), then Identität.
    eq([await text(tab, '#tciOverviewState'), await tab.getAttribute('#tciOverviewState', 'data-state')], ['Bereit', 'ready'], 'profile: ready');
    eq(await tab.evaluate(() => ['tciOverviewList', 'tciOverviewNew', 'tciOverviewEmpty', 'tciPanelChats', 'tciTabChats']
      .filter(id => document.getElementById(id))), [], 'profile: no list of conversations and no new conversation');
    eq(await tab.$$eval('#tciOverview [role="tab"]', l => l.map(n => [n.id, n.textContent.trim(), n.getAttribute('aria-selected')])),
      [['tciTabActivities', 'Aktivitäten', 'true'], ['tciTabApprovals', 'Freigaben', 'false'], ['tciTabIdentity', 'Identität', 'false']],
      'profile: the bar with three areas, Aktivitäten first, then Freigaben (0.9.69) and Identität');
    ok(await shown(tab, '#tciPanelActivities') && !(await shown(tab, '#tciPanelIdentity')), 'profile: Aktivitäten is shown');
    await tab.waitForFunction(() => /^Noch keine/.test(document.getElementById('tciActivitiesNote').textContent));
    eq(await text(tab, '#tciActivitiesNote'), 'Noch keine Aktivitäten. Wenn du mir etwas aufträgst, erscheint es hier.', 'activities: none yet');
    ok(srv.st.calls.includes('GET /api/personal_tci.php?action=activities'), 'activities: read from the server');
    eq(await tab.$$eval('#tciActivitiesSort option', l => l.map(n => [n.value, n.textContent])), [['updated', 'Zuletzt aktualisiert'], ['status', 'Status']],
      'activities: sorted by the last update or by status');
    if (shots) await tab.screenshot({path: path.join(shots, 'personal-tci-overview.png')});
    await tab.focus('#tciTabActivities');
    await tab.keyboard.press('ArrowRight');
    eq(await tab.evaluate(() => [document.activeElement.id, document.getElementById('tciTabApprovals').getAttribute('aria-selected'),
      document.getElementById('tciPanelApprovals').hidden, document.getElementById('tciPanelActivities').hidden]),
      ['tciTabApprovals', 'true', false, true], 'profile: the arrow keys switch to Freigaben');
    await tab.keyboard.press('ArrowRight');
    eq(await tab.evaluate(() => [document.activeElement.id, document.getElementById('tciTabIdentity').getAttribute('aria-selected'),
      document.getElementById('tciPanelIdentity').hidden, document.getElementById('tciPanelApprovals').hidden]),
      ['tciTabIdentity', 'true', false, true], 'profile: and on to Identität');
    await tab.keyboard.press('Home');
    eq(await tab.evaluate(() => document.activeElement.id), 'tciTabActivities', 'profile: Home goes to Aktivitäten');
    await tab.click('#tciTabIdentity');
    ok(await shown(tab, '#tciPanelIdentity'), 'profile: Identität by a tap');
    await tab.keyboard.press('Escape');
    ok(!(await shown(tab, '#tciOverview')), 'overview: Escape closes it');
    eq(await tab.evaluate(() => document.activeElement && document.activeElement.id), 'tciPetBtn', 'overview: the focus goes back');
    await tab.click('#tciPetFigure');
    ok(await shown(tab, '#tciOverview'), 'overview: the pet opens it too');
    // 0.9.66: the pencil opens a small menu (picture and pet, or the name); Escape closes the menu only.
    await tab.click('#tciOverviewEdit');
    ok(await shown(tab, '#tciEditMenu') && !(await shown(tab, '#tciEditDialog')), 'pencil: a small menu first');
    eq(await tab.getAttribute('#tciOverviewEdit', 'aria-expanded'), 'true', 'pencil: the badge says so');
    eq(await tab.$$eval('#tciEditMenu [data-tci-edit]', l => l.map(n => n.textContent.trim())), ['Bild und Pet ändern', 'Namen bearbeiten'], 'pencil: its two items');
    ok(await tab.evaluate(() => { const b = document.querySelector('#tciEditMenu [data-tci-edit="name"]').getBoundingClientRect();
      const n = document.elementFromPoint(b.left + b.width / 2, b.top + b.height / 2); return !!(n && n.closest('#tciEditMenu')); }), 'pencil: the menu above the overview');
    eq(await tab.evaluate(() => document.activeElement && document.activeElement.getAttribute('data-tci-edit')), 'picture', 'pencil: the focus on its first item');
    await tab.keyboard.press('ArrowDown');
    eq(await tab.evaluate(() => document.activeElement && document.activeElement.getAttribute('data-tci-edit')), 'name', 'pencil: the arrow keys move through it');
    await tab.keyboard.press('Escape');
    ok(!(await shown(tab, '#tciEditMenu')) && await shown(tab, '#tciOverview'), 'pencil: Escape closes the menu only');
    eq(await tab.evaluate(() => document.activeElement && document.activeElement.id), 'tciOverviewEdit', 'pencil: the focus goes back to it');
    // The edit dialog above the overview, with the pet choice.
    await tab.click('#tciOverviewEdit');
    await tab.click('#tciEditMenu [data-tci-edit="name"]');
    ok(await shown(tab, '#tciEditDialog') && !(await shown(tab, '#tciEditMenu')), 'edit: Namen bearbeiten opens it');
    await tab.waitForFunction(id => document.activeElement && document.activeElement.id === id, 'tciName');
    ok(true, 'edit: at the name');
    ok(await tab.evaluate(() => { const b = document.querySelector('#tciEditDialog .chat-dialog-box').getBoundingClientRect();
      const n = document.elementFromPoint(b.left + b.width / 2, b.top + 20); return !!(n && n.closest('#tciEditDialog')); }), 'edit: above the overview');
    eq(await text(tab, '#tciEditTitle'), 'Namen, Bild und Pet bearbeiten', 'edit: its title');
    eq(await text(tab, '#tciEditSave'), 'Speichern', 'edit: its button');
    eq(await tab.inputValue('#tciName'), 'TCI', 'edit: the ready name');
    await tab.waitForFunction(() => document.querySelectorAll('#tciPetOptions input').length > 0);
    eq(await tab.$$eval('#tciPetOptions input', l => l.map(n => n.value)), ['none', 'nova', 'komet', 'u5'], 'edit: the pets, never Mara\u2019s');
    eq(await tab.$eval('#tciPetOptions input:checked', n => n.value), 'nova', 'edit: its pet is chosen');
    eq(await tab.$$eval('#tciPetOptions i', l => l.length), 0, 'edit: an own pet\u2019s name is text, never HTML');
    ok(srv.st.calls.includes('GET /api/pets.php'), 'edit: the pets from the pet list');
    await tab.fill('#tciName', '');
    await tab.click('#tciEditSave');
    eq(await text(tab, '#tciEditError'), 'Bitte gib einen Namen ein.', 'edit: a name is needed');
    eq(posts(srv, 'save').length, 0, 'edit: nothing sent without a name');
    await tab.fill('#tciName', 'Mara');
    await tab.click('#tciEditSave');
    await tab.waitForFunction(() => document.getElementById('tciEditError').textContent.length > 0 && document.getElementById('tciEditError').textContent !== 'Bitte gib einen Namen ein.');
    eq(await text(tab, '#tciEditError'), 'Diesen Namen trägt schon Mara. Bitte wähle einen anderen.', 'edit: Mara\u2019s name is refused');
    // The picture of the TCI goes up at once, cropped square.
    await tab.setInputFiles('#tciPictureFile', {name: 'nova.png', mimeType: 'image/png', buffer: PICTURE});
    await tab.waitForSelector('#profileCropDialog:not([hidden])');
    eq(await text(tab, '#profileCropTitle'), 'Bild der persönlichen TCI zuschneiden', 'picture: the crop names the TCI');
    eq(await tab.$$eval('[data-crop-ratio]', l => l.filter(b => !b.hidden).map(b => b.dataset.cropRatio)), ['1:1'], 'picture: square only');
    await tab.waitForFunction(() => /verschieben/.test(document.getElementById('profileCropStatus').textContent));
    await tab.click('#profileCropApply');
    await tab.waitForSelector('#profileCropDialog[hidden]', {state: 'attached'});
    await tab.waitForFunction(() => document.getElementById('tciPictureNote').textContent === 'Bild gespeichert.');
    const upload = srv.st.posts.find(p => p.raw);
    ok(upload && /name="action"\r\n\r\npicture/.test(upload.raw) && /name="file"; filename="nova.png"/.test(upload.raw), 'picture: sent at once');
    const crop = JSON.parse(/name="crop"\r\n\r\n([^\r]+)/.exec(upload.raw)[1]);
    ok(Math.abs(crop.w * 64 - crop.h * 48) <= 2 && crop.w > 0 && crop.x >= 0 && crop.x + crop.w <= 1.00001, 'picture: a square crop ' + JSON.stringify(crop));
    eq(upload.csrf, 'tok-tci', 'picture: with the CSRF token');
    ok(await shown(tab, '#tciPictureDelete'), 'picture: it can be removed');
    await tab.fill('#tciName', 'Nova <b>Test</b>');
    await tab.fill('#tciRole', 'Assistenz für Termine');
    await tab.fill('#tciInstructions', 'Antworte kurz.');
    eq(await text(tab, '#tciInstructionsCount'), '14 / 4000', 'edit: the count of the instructions');
    await tab.check('#tciReadMemories');
    await tab.click('#tciPetOptions label:has(input[value="komet"])');
    await tab.click('#tciEditSave');
    await tab.waitForSelector('#tciEditDialog[hidden]', {state: 'attached'});
    const save = posts(srv, 'save').slice(-1)[0];
    eq(save.body, {action: 'save', name: 'Nova <b>Test</b>', role: 'Assistenz für Termine', instructions: 'Antworte kurz.', read_account_memories: true, pet: 'komet'}, 'edit: what is sent');
    eq(save.csrf, 'tok-tci', 'edit: with the CSRF token');
    eq(await text(tab, '#tciToast'), 'Gespeichert.', 'edit: the toast');
    ok(await shown(tab, '#tciOverview'), 'edit: the overview stays open below');
    eq(await text(tab, '#tciOverviewName'), 'Nova <b>Test</b>', 'edit: the overview has the new name');
    eq(await text(tab, '#tciOverviewRole'), 'Assistenz für Termine', 'edit: and the role');
    eq(await tab.getAttribute('#tciOverviewFigure .coreai-pet', 'data-pet'), 'komet', 'edit: and the new pet');
    await tab.click('#tciOverviewEdit');
    await tab.click('#tciEditMenu [data-tci-edit="picture"]');
    ok(await shown(tab, '#tciEditDialog'), 'edit: Bild und Pet ändern opens it');
    await tab.waitForFunction(id => document.activeElement && document.activeElement.id === id, 'tciPictureFile');
    ok(true, 'edit: at the picture');
    await tab.keyboard.press('Escape');
    ok(!(await shown(tab, '#tciEditDialog')) && await shown(tab, '#tciOverview'), 'edit: Escape closes the dialog only');

    // 4b. 0.9.66: Identität: two cards in its own voice; Persönlichkeit with presets and own words, Gedächtnis.
    ok(await shown(tab, '#tciPanelIdentity'), 'identity: the area is shown');
    eq([await text(tab, '#tciCardPersonality .tci-id-card-title'), await text(tab, '#tciCardPersonality .tci-id-card-sub'),
      await text(tab, '#tciCardMemories .tci-id-card-title'), await text(tab, '#tciCardMemories .tci-id-card-sub')],
      ['Persönlichkeit', 'Wie ich mit dir spreche', 'Gedächtnis', 'Was ich mir über dich merke'], 'identity: the cards in its own voice');
    eq(await text(tab, '#tciCardPersonalityMeta'), 'Herzlich und hilfsbereit', 'identity: the preselected personality');
    await tab.waitForFunction(() => document.getElementById('tciCardMemoriesMeta').textContent === '2 Erinnerungen');
    ok(srv.st.calls.includes('GET /api/memories.php?area=tci&limit=250'), 'identity: its own memories counted');
    eq(await text(tab, '#tciIdentityNote'), 'Ich darf auch lesen, was Mara über dich weiß. Das änderst du über den Stift.', 'identity: says what it may read');
    eq(await tab.getAttribute('#tciCardPersonality', 'aria-label'), 'Persönlichkeit von Nova <b>Test</b> öffnen', 'identity: the card names it');
    if (shots) await tab.screenshot({path: path.join(shots, 'personal-tci-identity.png')});
    await tab.click('#tciCardPersonality');
    ok(await shown(tab, '#tciPersonalityDialog'), 'personality: the card opens it');
    ok(await tab.evaluate(() => { const b = document.querySelector('#tciPersonalityDialog .chat-dialog-box').getBoundingClientRect();
      const n = document.elementFromPoint(b.left + b.width / 2, b.top + 20); return !!(n && n.closest('#tciPersonalityDialog')); }), 'personality: above the overview');
    eq(await text(tab, '#tciPersonalityLead'), 'Beschreibe in eigenen Worten, wie Nova <b>Test</b> mit dir spricht. Eine Vorlage füllt das Feld, danach kannst du es anpassen.', 'personality: the lead names it');
    eq(await tab.$$eval('#tciPersonalityPresets button', l => l.map(n => [n.textContent, n.getAttribute('aria-pressed')])),
      [['Herzlich und hilfsbereit', 'true'], ['Direkt und knapp', 'false'], ['Frech und verspielt', 'false'], ['Ruhig und sachlich', 'false']], 'personality: four presets, the preselected one marked');
    eq(await tab.inputValue('#tciPersonalityText'), PRESETS[0].text, 'personality: the preselected text');
    eq(await text(tab, '#tciPersonalityCount'), PRESETS[0].text.length + ' / 2000', 'personality: the count');
    eq(await tab.getAttribute('#tciPersonalityText', 'maxlength'), '2000', 'personality: at most 2000 characters');
    if (shots) await tab.screenshot({path: path.join(shots, 'personal-tci-personality.png')});
    await tab.click('#tciPersonalityPresets button:nth-child(3)');
    eq(await tab.inputValue('#tciPersonalityText'), PRESETS[2].text, 'personality: a preset fills the field');
    eq(await tab.$$eval('#tciPersonalityPresets button[aria-pressed="true"]', l => l.map(n => n.textContent)), ['Frech und verspielt'], 'personality: and is marked');
    await tab.fill('#tciPersonalityText', 'Sei geduldig <b>und</b> ehrlich.');
    eq(await tab.$$eval('#tciPersonalityPresets button[aria-pressed="true"]', l => l.length), 0, 'personality: own words mark no preset');
    await tab.click('#tciPersonalitySave');
    await tab.waitForSelector('#tciPersonalityDialog[hidden]', {state: 'attached'});
    const pers = posts(srv, 'personality').slice(-1)[0];
    eq([pers.body, pers.csrf], [{action: 'personality', text: 'Sei geduldig <b>und</b> ehrlich.'}, 'tok-tci'], 'personality: what is sent, with the token');
    eq(await text(tab, '#tciToast'), 'Persönlichkeit gespeichert.', 'personality: the toast');
    eq(await text(tab, '#tciCardPersonalityMeta'), 'In deinen Worten', 'identity: the card says own words');
    eq(await tab.evaluate(() => document.activeElement && document.activeElement.id), 'tciCardPersonality', 'personality: the focus goes back to the card');
    await tab.click('#tciCardPersonality');
    eq(await tab.inputValue('#tciPersonalityText'), 'Sei geduldig <b>und</b> ehrlich.', 'personality: its own words come back');
    eq(await tab.$$eval('#tciPersonalityDialog b, #tciPanelIdentity b', l => l.length), 0, 'personality: text, never HTML');
    await tab.click('#tciPersonalityPresets button:first-child');
    await tab.click('#tciPersonalitySave');
    await tab.waitForSelector('#tciPersonalityDialog[hidden]', {state: 'attached'});
    eq(srv.st.tci.personality, '', 'personality: the preselected one again is kept as nothing');
    eq(await text(tab, '#tciCardPersonalityMeta'), 'Herzlich und hilfsbereit', 'identity: the card names it again');
    // Gedächtnis opens its memories.
    await tab.click('#tciCardMemories');
    await tab.waitForFunction(() => document.querySelectorAll('#tciMemoriesList li').length === 2);
    ok(await shown(tab, '#tciMemoriesDialog'), 'memory: the card opens its memories');
    await tab.keyboard.press('Escape');
    ok(!(await shown(tab, '#tciMemoriesDialog')) && await shown(tab, '#tciPanelIdentity'), 'memory: Escape goes back to Identität');
    await tab.click('#tciOverviewClose');
    ok(!(await shown(tab, '#tciOverview')), 'overview: X closes it');
    eq(await text(tab, '#tciPetName'), 'Nova <b>Test</b>', 'page: the name below the pet');
    eq(await tab.getAttribute('#tciPetFigure .coreai-pet', 'data-pet'), 'komet', 'page: the new pet at the top');
    eq(await tab.$$eval('#tciPetbar b, #tciHome b, #tciOverview b', l => l.length), 0, 'page: the name is text, never HTML');
    eq(await text(tab, '#tciHomeLead'), 'Ich bin Nova <b>Test</b>, deine persönliche TCI. Schreib mir, womit ich dir helfen kann.', 'page: the lead in the first person');
    eq(await text(tab, '#tciHome [data-ai-note]'), 'Nova <b>Test</b> ist eine KI und kann Fehler machen. Bricht ein Lauf ab, tippe unter der Antwort auf ↻.', 'page: the note names the TCI');
    eq(await tab.getAttribute('#inputMessage', 'placeholder'), 'Schreibe eine Nachricht an Nova <b>Test</b>…', 'page: the placeholder names the TCI');
    ok(/Nova/.test(await tab.title()), 'page: the browser tab names it');
    if (shots) await tab.screenshot({path: path.join(shots, 'personal-tci-page.png')});

    // 5. Its one chat: the first message makes it; a refusal names the TCI; "new" is that chat; a reload opens it.
    await tab.fill('#inputMessage', 'Hallo Nova');
    await tab.click('#btnSend');
    await tab.waitForFunction(() => /ist pausiert\. Setze sie fort/.test(document.getElementById('messagesInner').textContent));
    const create = srv.st.posts.find(p => p.file === '/api/console_sessions.php' && p.body && p.body.action === 'create');
    eq(create && create.body.area, 'tci', 'chat: the conversation belongs to the TCI');
    ok(create && !('project_id' in create.body), 'chat: never in a project');
    ok(/Nova <b>Test<\/b> ist pausiert\. Setze sie fort, um ihr wieder zu schreiben\./.test(await text(tab, '#messagesInner')), 'chat: the paused refusal names the TCI');
    ok(!(await shown(tab, '#tciHome')), 'chat: the start makes room for the conversation');
    ok(await shown(tab, '#tciPetBtn'), 'chat: the pet stays above the conversation');
    eq(await tab.$$eval('#messagesInner .is-branch', l => l.length), 0, 'chat: no branching');
    eq(srv.st.sessions.length, 1, 'chat: its one chat');
    const chatId = srv.st.sessions[0].id;
    eq(await tab.evaluate(() => window.CoreAIChatApp.active() && window.CoreAIChatApp.active().id), chatId, 'chat: that chat is open');
    await tab.evaluate(() => window.CoreAIChatApp.newChat());
    await tab.waitForTimeout(300);
    eq(await tab.evaluate(() => window.CoreAIChatApp.active() && window.CoreAIChatApp.active().id), chatId, 'chat: "new" opens its one chat');
    ok(!(await shown(tab, '#tciHome')), 'chat: its start does not come back');
    eq(srv.st.posts.filter(p => p.file === '/api/console_sessions.php' && p.body && p.body.action === 'create').length, 1, 'chat: never a second chat');
    await tab.click('#tciPetBtn');
    // 0.9.66: while its chat works, the profile says so.
    await tab.evaluate(() => { const a = window.CoreAIChatApp; a.__list = a.tciSessions;
      a.tciSessions = function () { return a.__list().map(x => Object.assign({}, x, {busy: true})); };
      window.dispatchEvent(new Event('coreai:sessions-rendered')); });
    eq([await text(tab, '#tciOverviewState'), await tab.getAttribute('#tciOverviewState', 'data-state')], ['Arbeitet gerade', 'working'], 'profile: working');
    await tab.evaluate(() => { const a = window.CoreAIChatApp; a.tciSessions = a.__list; delete a.__list;
      window.dispatchEvent(new Event('coreai:sessions-rendered')); });
    eq(await text(tab, '#tciOverviewState'), 'Bereit', 'profile: ready again');
    await tab.click('#tciOverviewClose');
    // While it works: a small icon of what it is doing in the live row, never the work path.
    const live = await tab.evaluate(() => {
      const row = document.createElement('div'); row.className = 'msg-row ember';
      const content = document.createElement('div'); content.className = 'msg-content'; row.appendChild(content);
      const panel = window.CoreUIWorkEvents.create({live: true, expanded: true, events: [
        {kind: 'tool', state: 'success', title: 'Wissen durchsuchen', at: new Date().toISOString()},
        {kind: 'tool', state: 'running', title: 'Websuche', at: new Date().toISOString()}]});
      content.appendChild(panel);
      document.getElementById('messagesInner').appendChild(row);
      return new Promise(done => setTimeout(() => {
        const icon = panel.querySelector('.work-status .work-status-icon');
        const out = {activity: panel.getAttribute('data-activity'), icon: !!icon && icon.getAttribute('aria-hidden') === 'true',
          iconMask: icon ? getComputedStyle(icon).maskImage || getComputedStyle(icon).webkitMaskImage || '' : '',
          steps: Array.from(panel.children).filter(n => !n.classList.contains('work-status')).filter(n => getComputedStyle(n).display !== 'none').length,
          text: (panel.querySelector('.work-status-text') || {}).textContent || '',
          textBox: (() => { const t = panel.querySelector('.work-status-text'); if (!t) return -1; const r = t.getBoundingClientRect(); return r.width * r.height; })()};
        row.remove();
        done(out);
      }, 250));
    });
    eq([live.activity, live.icon, live.steps], ['search', true, 0], 'chat: while it works, a search icon and no work path ' + JSON.stringify(live));
    ok(/svg/.test(live.iconMask), 'chat: the icon is drawn');
    ok(live.text.length > 0 && live.textBox <= 1, 'chat: what it does stays readable for a screen reader only');
    // A reload opens its one chat at once.
    await tab.reload();
    await tab.waitForTimeout(1100);
    eq(await tab.evaluate(() => window.CoreAIChatApp.active() && window.CoreAIChatApp.active().id), chatId, 'chat: a reload opens its one chat');
    ok(!(await shown(tab, '#tciHome')) && await shown(tab, '#tciPetBtn'), 'chat: and not its start');

    // 6. The menu, from the overview: home screen, pause and resume, memories; Escape goes back one step.
    await tab.click('#tciPetBtn');
    await tab.click('#tciMenuBtn');
    ok(await shown(tab, '#tciMenu'), 'menu: opens');
    ok(await tab.evaluate(() => { const b = document.querySelector('#tciMenu [data-tci-action="edit"]').getBoundingClientRect();
      const n = document.elementFromPoint(b.left + b.width / 2, b.top + b.height / 2); return !!(n && n.closest('#tciMenu')); }), 'menu: above the overview');
    eq(await tab.$$eval('#tciMenu [data-tci-action]', l => l.filter(n => !n.hidden).map(n => n.textContent.trim().replace(/✓$/, ''))),
      ['Namen, Bild und Pet bearbeiten', 'Als Startbildschirm festlegen', 'Persönlichkeit', 'Erinnerungen', 'Pausieren', 'Löschen'], 'menu: its items');
    eq(await tab.getAttribute('#tciMenuHome', 'aria-checked'), 'false', 'menu: not the home screen yet');
    await tab.click('#tciMenu [data-tci-action="home"]');
    await tab.waitForFunction(() => document.getElementById('tciMenuHome').getAttribute('aria-checked') === 'true');
    eq(posts(srv, 'home_screen')[0].body, {action: 'home_screen', on: true}, 'menu: home screen on');
    eq(await text(tab, '#tciToast'), 'Nova <b>Test</b> ist jetzt dein Startbildschirm.', 'menu: home screen toast');
    await tab.click('#tciMenuBtn');
    await tab.click('#tciMenu [data-tci-action="pause"]');
    await tab.waitForSelector('#tciPausedBar:not([hidden])', {state: 'attached'});
    ok(await shown(tab, '#tciOverviewState') && await text(tab, '#tciOverviewState') === 'Pausiert'
      && await tab.getAttribute('#tciOverviewState', 'data-state') === 'paused', 'pause: the overview says so');
    await tab.click('#tciMenuBtn');
    eq(await text(tab, '#tciMenuPauseLabel'), 'Fortsetzen', 'pause: the menu offers to resume');
    await tab.keyboard.press('Escape');
    ok(!(await shown(tab, '#tciMenu')) && await shown(tab, '#tciOverview'), 'Escape: first the menu, the overview stays');
    await tab.keyboard.press('Escape');
    ok(!(await shown(tab, '#tciOverview')), 'Escape: then the overview');
    eq(await text(tab, '#tciPausedText'), 'Deine TCI Nova <b>Test</b> ist pausiert.', 'pause: the bar');
    ok(!(await shown(tab, '#inputMessage')), 'pause: no input row');
    eq(await text(tab, '#tciHomeState'), 'Pausiert', 'pause: the state on the page');
    ok(/ist pausiert und nimmt keine neuen Nachrichten an/.test(await text(tab, '#tciHomeLead')), 'pause: the lead says so');
    if (shots) await tab.screenshot({path: path.join(shots, 'personal-tci-paused.png')});
    await tab.click('#tciResumeBtn');
    await tab.waitForSelector('#tciPausedBar[hidden]', {state: 'attached'});
    ok(await shown(tab, '#inputMessage'), 'resume: the input row is back');
    eq(posts(srv, 'pause').length + posts(srv, 'resume').length, 2, 'pause and resume sent');
    // No pet: the picture stands there instead (and the choice is kept for the dialog).
    await tab.click('#tciPetBtn');
    await tab.click('#tciMenuBtn');
    await tab.click('#tciMenu [data-tci-action="edit"]');
    await tab.waitForFunction(() => document.querySelectorAll('#tciPetOptions input').length > 0);
    eq(await tab.$eval('#tciPetOptions input:checked', n => n.value), 'komet', 'edit: the chosen pet');
    eq(await tab.isChecked('#tciReadMemories'), true, 'edit: the memory choice');
    await tab.click('#tciPetOptions label:has(input[value="none"])');
    await tab.fill('#tciName', 'Nova');
    await tab.fill('#tciRole', '');
    await tab.uncheck('#tciReadMemories');
    await tab.click('#tciEditSave');
    await tab.waitForSelector('#tciEditDialog[hidden]', {state: 'attached'});
    eq(posts(srv, 'save').slice(-1)[0].body, {action: 'save', name: 'Nova', role: '', instructions: 'Antworte kurz.', read_account_memories: false, pet: 'none'}, 'edit: no pet is sent');
    eq(await text(tab, '#tciOverviewName'), 'Nova', 'edit: the new name');
    eq(await text(tab, '#tciOverviewRole'), 'Persönliche TCI', 'edit: without a role it says what it is');
    await tab.waitForFunction(() => document.querySelector('#tciPetFigure .tci-figure-avatar img') && !document.querySelector('#tciPetFigure .coreai-pet'));
    ok(true, 'page: without a pet its picture stands at the top');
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
    ok(!(await shown(tab, '#tciMemoriesDialog')) && await shown(tab, '#tciOverview'), 'memories: Escape closes the dialog only');
    // 0.9.66: the chat menu opens the same personality dialog.
    await tab.click('#tciMenuBtn');
    await tab.click('#tciMenu [data-tci-action="personality"]');
    ok(await shown(tab, '#tciPersonalityDialog'), 'menu: Persönlichkeit opens the dialog');
    eq(await text(tab, '#tciPersonalityLead'), 'Beschreibe in eigenen Worten, wie Nova mit dir spricht. Eine Vorlage füllt das Feld, danach kannst du es anpassen.', 'menu: the dialog names it');
    await tab.keyboard.press('Escape');
    ok(!(await shown(tab, '#tciPersonalityDialog')) && await shown(tab, '#tciOverview'), 'menu: Escape closes the personality dialog only');

    // 7. Delete: only with the name; afterwards a new, empty TCI named TCI is there.
    await tab.click('#tciMenuBtn');
    await tab.click('#tciMenu [data-tci-action="delete"]');
    eq(await text(tab, '#tciDeleteText'), 'Nova wird mit allen Unterhaltungen, Erinnerungen und dem Bild endgültig gelöscht. Das lässt sich nicht rückgängig machen. Danach ist eine neue, leere TCI mit dem Namen TCI da. Maras Chats bleiben, wie sie sind.', 'delete: what goes and what comes');
    eq(await tab.isDisabled('#tciDeleteOk'), true, 'delete: not without the name');
    await tab.fill('#tciDeleteName', 'Nov');
    eq(await tab.isDisabled('#tciDeleteOk'), true, 'delete: not with a wrong name');
    await tab.fill('#tciDeleteName', 'nova');
    eq(await tab.isDisabled('#tciDeleteOk'), false, 'delete: the name in any case');
    if (shots) await tab.screenshot({path: path.join(shots, 'personal-tci-delete.png')});
    const oldId = srv.st.tci.id;
    await tab.click('#tciDeleteOk');
    await tab.waitForFunction(() => document.getElementById('tciPetName').textContent === 'TCI');
    eq(posts(srv, 'delete')[0].body, {action: 'delete', confirm_name: 'nova'}, 'delete: sent with the name');
    eq(await text(tab, '#tciToast'), 'Deine TCI Nova wurde gelöscht. Eine neue, leere TCI ist da.', 'delete: the toast');
    ok(srv.st.tci && srv.st.tci.id !== oldId && srv.st.tci.name === 'TCI', 'delete: a new TCI with a new id');
    ok(!(await shown(tab, '#tciOverview')), 'delete: the overview is closed');
    ok(await shown(tab, '#inputMessage'), 'delete: the new TCI can be written to at once');
    eq(await tab.getAttribute('#tciPetFigure .coreai-pet', 'data-pet'), 'nova', 'delete: the new TCI has the preselected pet');
    ok(srv.st.sessions.length === 0 && await shown(tab, '#tciHome') && !(await tab.evaluate(() => window.CoreAIChatApp.active())),
      'delete: the new TCI\'s start, nothing of the old one\'s chat');
    // The memory card of the new TCI never shows the old one's count, not even when its own count fails.
    const memCalls = srv.st.calls.filter(c => c === 'GET /api/memories.php?area=tci&limit=250').length;
    await tab.click('#tciPetBtn');
    // 0.9.68: after the reload above the profile page opens with Aktivitäten again; Identität counts the memories.
    await tab.click('#tciTabIdentity');
    for (let i = 0; i < 50 && srv.st.calls.filter(c => c === 'GET /api/memories.php?area=tci&limit=250').length <= memCalls; i++) await tab.waitForTimeout(40);
    await tab.waitForTimeout(150);
    ok(srv.st.calls.filter(c => c === 'GET /api/memories.php?area=tci&limit=250').length > memCalls, 'delete: the new TCI\'s memories counted again');
    eq(await text(tab, '#tciCardMemoriesMeta'), 'Öffnen', 'delete: never the old count');
    srv.st.memHold = false;
    await tab.click('#tciOverviewClose');
    await tab.click('#tciPetBtn');
    await tab.waitForFunction(() => document.getElementById('tciCardMemoriesMeta').textContent === 'Noch nichts gemerkt');
    ok(true, 'delete: the new TCI has nothing remembered');
    await tab.click('#tciOverviewClose');
    ok(!errors.length, 'tci: no page error ' + errors.join(' '));
    await ctx.close();

    // 7b. 0.9.68: its activities on the profile page, from the server's real states (synthetic here).
    {
      const tci = {id: 'tci_0123456789abcdef01234567', name: 'Nova', role: '', instructions: '', status: 'active', paused: false,
        home_screen: false, read_account_memories: false, avatar_url: null, pet: PETS.nova, pet_choice: 'nova', personality: ''};
      const chat = {id: 'cs_tcitest1', title: 'Nova', project_id: null, pinned: false, archived: false,
        created_at: '2026-12-29 10:00:00', updated_at: '2026-12-29 10:00:00', message_count: 2};
      const messages = [
        {id: 101, message: 'Suche Zugverbindungen nach Testhausen', character_name: 'Test Person', is_ember: false, created_at: ago(10 * MIN)},
        {id: 108, message: 'Ich schaue nach.', character_name: 'ember', is_ember: true, reply_to_id: 101, created_at: ago(9 * MIN)},
        {id: 109, message: 'Vorbereiteter Entwurf\n\nKonkreter lokaler Vorschlag.', character_name: 'ember', is_ember: true, reply_to_id: null, created_at: ago(8 * MIN), tci_result_actions:{kind:'research',title:'Vorbereiteter Entwurf',feedback:'',replies:[]}},
        {id: 110, message: 'Heizungsförderung: Artikel', character_name:'ember',is_ember:true,reply_to_id:null,created_at:ago(7*MIN),tci_result_actions:{kind:'news',title:'Heizungsförderung: Artikel',feedback:'',replies:[]}},
        {id: 111, message: 'Eine passende Idee', character_name:'ember',is_ember:true,reply_to_id:null,created_at:ago(6*MIN),tci_result_actions:{kind:'idea',title:'Eine passende Idee',feedback:'',replies:[]}},
        {id: 112, message: 'Ein offener Schritt', character_name:'ember',is_ember:true,reply_to_id:null,created_at:ago(5*MIN),tci_result_actions:{kind:'task',title:'Ein offener Schritt',feedback:'',replies:[]}},
        {id: 113, message: 'Guten Morgen!', character_name:'ember',is_ember:true,reply_to_id:null,created_at:ago(4*MIN),tci_result_actions:{kind:'checkin',title:'Guten Morgen',feedback:'',replies:['Guten Morgen, Nova!','Was steht an?']}},
      ];
      const o = await open(browser, 'app.html?area=tci', {server: {tci, sessions: [chat], messages, activities: sampleActivities(), activitiesTotal: 64, gone: [104]}});
      const {tab, srv} = o;
      await tab.waitForSelector('[data-message-id="101"]', {state: 'attached'});
      ok(true, 'activities: its one chat is open');
      const proactive=tab.locator('[data-message-id="109"]');
      await proactive.getByRole('button',{name:'Besprechen',exact:true}).waitFor();
      eq(await tab.locator('[data-message-id="108"] .tci-independent-actions').count(),0,'companion: ordinary replies have no independent actions');
      await tab.fill('#inputMessage','Mein Entwurf');
      const postsBefore=srv.st.posts.length;
      await proactive.getByRole('button',{name:'Besprechen',exact:true}).click();
      eq(await tab.locator('#inputMessage').inputValue(),'Mein Entwurf\n\nLass uns darüber sprechen: Vorbereiteter Entwurf','companion: follow-up preserves composer');
      eq(srv.st.posts.length,postsBefore,'companion: follow-up does not send');
      const download=tab.waitForEvent('download');
      await proactive.getByRole('button',{name:'Als Markdown speichern',exact:true}).click();
      eq((await download).suggestedFilename(),'Vorbereiteter Entwurf.md','companion: Markdown download');
      const news=tab.locator('[data-message-id="110"]');
      eq(await news.getByRole('button',{name:'Erledigt',exact:true}).count(),0,'feedback: news is not a task');
      eq(await news.getByRole('button',{name:'Als Markdown speichern',exact:true}).count(),0,'feedback: no generic download on news');
      await tab.fill('#inputMessage','Mein Entwurf');
      await news.getByRole('button',{name:'Nicht interessiert',exact:true}).click();
      await news.getByText('Nicht erneut vorschlagen.',{exact:true}).waitFor();
      eq(posts(srv,'result_feedback').slice(-1).map(p=>[p.body,p.csrf]),[[{action:'result_feedback',id:110,feedback:'dismissed'},'tok-tci']],'feedback: direct authenticated mutation, no chat turn');
      eq(await tab.locator('#inputMessage').inputValue(),'Mein Entwurf','feedback: negative vote preserves draft');
      eq(srv.st.posts.filter(p=>p.file==='/api/chat.php').length,0,'feedback: no synthetic chat message');
      await news.getByRole('button',{name:'Rückmeldung zurücknehmen',exact:true}).click();
      await news.getByRole('button',{name:'Nicht interessiert',exact:true}).waitFor();
      eq(posts(srv,'result_feedback').slice(-1)[0].body.feedback,'','feedback: explicit undo');
      srv.st.feedbackFail=true;
      await news.getByRole('button',{name:'Nicht interessiert',exact:true}).click();
      await news.getByText('Rückmeldung konnte nicht gespeichert werden.',{exact:true}).waitFor();
      eq(await news.getByText('Nicht erneut vorschlagen.',{exact:true}).count(),0,'feedback: failed save does not pretend to learn');
      srv.st.feedbackFail=false;
      await news.getByRole('button',{name:'Mehr davon',exact:true}).click();
      await news.getByText('Interesse gespeichert.',{exact:true}).waitFor();
      const idea=tab.locator('[data-message-id="111"]');
      const task=tab.locator('[data-message-id="112"]');
      await idea.getByRole('button',{name:'Verwerfen',exact:true}).click();
      await idea.getByText('Nicht erneut vorschlagen.',{exact:true}).waitFor();
      await task.getByRole('button',{name:'Erledigt',exact:true}).click();
      await task.getByText('Als erledigt gespeichert.',{exact:true}).waitFor();
      const spontaneous=tab.locator('[data-message-id="113"]');
      await tab.fill('#inputMessage','');
      await spontaneous.getByRole('button',{name:'Guten Morgen, Nova!',exact:true}).click();
      eq(await tab.locator('#inputMessage').inputValue(),'Guten Morgen, Nova!','feedback: model-selected conversational reply remains an editable draft');
      eq(await spontaneous.getByRole('button',{name:'Nicht interessiert',exact:true}).count(),0,'feedback: no irrelevant feedback for a spontaneous greeting');
      await tab.reload();
      await news.getByText('Interesse gespeichert.',{exact:true}).waitFor();
      await task.getByText('Als erledigt gespeichert.',{exact:true}).waitFor();
      ok(true,'feedback: server state restored after reload');
      await tab.fill('#inputMessage','');
      await tab.click('#tciPetBtn');
      await tab.waitForSelector('#tciActivitiesList .tci-activity');
      const rows = () => tab.$$eval('#tciActivitiesList .tci-activity', l => l.map(n => [n.getAttribute('data-activity-id'),
        n.querySelector('.tci-activity-title').textContent, n.querySelector('.tci-activity-chip').getAttribute('data-state'),
        n.querySelector('.tci-activity-chip span').textContent, (n.querySelector('.tci-activity-last') || {}).textContent || '',
        n.querySelector('.tci-activity-time').textContent]));
      const list = await rows();
      const row = id => list.find(r => r[0] === id);
      eq(list.map(r => r[0]), ['102', '101', '104', '106', '105', '107', '103'], 'activities: the last updated first');
      eq(list.map(r => [r[0], r[2], r[3]]), [['102', 'done', 'Erledigt'], ['101', 'attention', 'Aufmerksamkeit erforderlich'], ['104', 'running', 'Läuft'],
        ['106', 'waiting', 'Wartet'], ['105', 'paused', 'Pausiert'], ['107', 'cancelled', 'Abgebrochen'], ['103', 'failed', 'Fehlgeschlagen']],
        'activities: each status with its word');
      eq(row('102')[1], 'Erstelle eine Liste <b>fett</b>', 'activities: the person\u2019s words as their title');
      eq(await tab.$$eval('#tciActivitiesList b', l => l.length), 0, 'activities: text, never HTML');
      eq(await tab.getAttribute('#tciActivitiesList [data-activity-id="102"] .tci-activity-title', 'data-no-translate'), '', 'activities: the person\u2019s words are never translated');
      eq(row('103')[1], 'Auftrag ohne Text', 'activities: a request without text');
      eq(row('101')[4], 'Ich brauche deine Anmeldung auf der Website.', 'activities: what it needs the person for');
      eq(row('105')[4], 'Bestätigter Projektstand wird fortgesetzt', 'activities: the latest message in the chat\u2019s step names');
      eq(row('103')[4], 'Python-Zeitlimit erreicht', 'activities: a failure says what failed');
      ok(/^\d\d:\d\d$|^\d\d\.\d\d\.\d{4}$/.test(row('102')[5]) && /^\d\d\.\d\d\.\d{4}$/.test(row('103')[5]), 'activities: the time today, the date before');
      eq(await text(tab, '#tciActivitiesNote'), 'Hier stehen die 7 zuletzt aktualisierten von 64 Aktivitäten.', 'activities: how many there are');
      await tab.selectOption('#tciActivitiesSort', 'status');
      eq((await rows()).map(r => r[0]), ['101', '104', '106', '105', '103', '107', '102'], 'activities: by status, what needs the person first');
      await tab.selectOption('#tciActivitiesSort', 'updated');
      eq((await rows()).map(r => r[0]), ['102', '101', '104', '106', '105', '107', '103'], 'activities: back to the last update');
      if (shots) await tab.screenshot({path: path.join(shots, 'personal-tci-activities.png')});

      // One activity: its history, read again while it is open.
      await tab.click('#tciActivitiesList [data-activity-id="101"]');
      await tab.waitForFunction(() => document.querySelectorAll('#tciActivityHistory li[data-state]').length === 4);
      ok(!(await shown(tab, '#tciActivitiesListView')) && await shown(tab, '#tciActivityDetail'), 'activity: its view instead of the list');
      eq(await tab.evaluate(() => document.activeElement && document.activeElement.id), 'tciActivityBack', 'activity: the focus on the way back');
      eq([await text(tab, '#tciActivityDetailTitle'), await tab.getAttribute('#tciActivityDetailState', 'data-state'), await text(tab, '#tciActivityDetailStateText'),
        await text(tab, '#tciActivityDetailNote'), await text(tab, '#tciActivityDetailLast')],
        ['Suche Zugverbindungen nach Testhausen', 'attention', 'Aufmerksamkeit erforderlich', 'Ich brauche deine Anmeldung auf der Website.', 'Browserauftrag eingereiht'],
        'activity: title, status, what it needs, latest message');
      ok(/^\d\d\.\d\d\.\d{4}, \d\d:\d\d$/.test(await text(tab, '#tciActivityDetailCreated')) && /^\d\d\.\d\d\.\d{4}, \d\d:\d\d$/.test(await text(tab, '#tciActivityDetailUpdated')),
        'activity: begun and updated with date and time');
      const history = () => tab.$$eval('#tciActivityHistory li[data-state]', l => l.map(n => [n.getAttribute('data-state'), n.querySelector('span').textContent, n.querySelector('time').textContent]));
      let steps = await history();
      eq(steps.map(h => [h[0], h[1]]), [['running', 'Auftrag gestartet'], ['running', 'Browserauftrag eingereiht'], ['info', 'Website wird geöffnet'],
        ['info', 'Browser meldet ein Hindernis']], 'activity: its history, the oldest first');
      ok(steps.every(h => /^\d\d:\d\d$|^\d\d\.\d\d\.\d{4}, \d\d:\d\d$/.test(h[2])), 'activity: each step with its time');
      ok(await shown(tab, '#tciActivityOpen'), 'activity: Im Chat ansehen');
      if (shots) await tab.screenshot({path: path.join(shots, 'personal-tci-activity.png')});
      const reads = () => srv.st.calls.filter(c => c === 'GET /api/personal_tci.php?action=activity&id=101').length;
      eq(reads(), 1, 'activity: read once when opened');
      Object.assign(srv.st.activities[0], {state: 'done', wait: null, updated_at: ago(0), last: {title: 'Antwort gespeichert', state: 'success', time: ago(0)}});
      srv.st.activities[0].history.push(step('run', 'success', 'Antwort gespeichert', 0));
      await tab.waitForFunction(() => document.getElementById('tciActivityDetailState').getAttribute('data-state') === 'done', null, {timeout: 8000});
      ok(reads() === 2, 'activity: read again after five seconds while it needs the person');
      eq([await text(tab, '#tciActivityDetailStateText'), await tab.locator('#tciActivityDetailNote').isHidden(), await text(tab, '#tciActivityDetailLast'),
        (await history()).length], ['Erledigt', true, 'Antwort gespeichert', 5], 'activity: the new state from the server');
      await tab.keyboard.press('Escape');
      ok(await shown(tab, '#tciActivitiesListView') && await shown(tab, '#tciOverview'), 'activity: Escape goes back to the list only');
      eq(await tab.evaluate(() => document.activeElement && document.activeElement.getAttribute('data-activity-id')), '101', 'activity: the focus on its row');
      await tab.waitForFunction(() => document.querySelector('#tciActivitiesList [data-activity-id="101"] .tci-activity-chip').getAttribute('data-state') === 'done');
      ok(true, 'activity: the list shows its new state');

      // An activity that is gone in the meantime, and the way back.
      await tab.click('#tciActivitiesList [data-activity-id="104"]');
      await tab.waitForFunction(() => document.getElementById('tciActivityDetailNote').textContent === 'Diese Aktivität gibt es nicht mehr.');
      ok(!(await shown(tab, '#tciActivityOpen')) && (await tab.$$eval('#tciActivityHistory li', l => l.length)) === 0, 'gone: says so, nothing to show in the chat');
      await tab.click('#tciActivityBack');
      ok(await shown(tab, '#tciActivitiesListView'), 'gone: Alle Aktivitäten goes back');
      eq(await tab.evaluate(() => document.activeElement && document.activeElement.getAttribute('data-activity-id')), '104', 'gone: the focus on its row');

      // Im Chat ansehen: the overview closes and the chat shows the request.
      await tab.click('#tciActivitiesList [data-activity-id="101"]');
      await tab.waitForFunction(() => document.querySelectorAll('#tciActivityHistory li[data-state]').length === 5);
      ok(await shown(tab, '#tciActivityOpen'), 'chat: Im Chat ansehen is there again');
      await tab.click('#tciActivityOpen');
      await tab.waitForFunction(() => { const n = document.querySelector('[data-message-id="101"]'); return n && n.classList.contains('chat-search-hit'); });
      ok(!(await shown(tab, '#tciOverview')), 'chat: the overview is closed');
      ok(await tab.evaluate(() => { const r = document.querySelector('[data-message-id="101"]').getBoundingClientRect(); return r.bottom > 0 && r.top < innerHeight; }),
        'chat: the request is in view');
      ok(await tab.locator('#tciToast').isHidden() || await text(tab, '#tciToast') !== 'Diese Nachricht ist im Chat gerade nicht zu finden.', 'chat: no note when it is found');
      await tab.click('#tciPetBtn');
      await tab.waitForSelector('#tciActivitiesList [data-activity-id="106"]');
      await tab.click('#tciActivitiesList [data-activity-id="106"]');
      await tab.waitForFunction(() => document.getElementById('tciActivityDetailTitle').textContent === 'Fasse den Testbericht zusammen');
      await tab.click('#tciActivityOpen');
      await tab.waitForFunction(() => document.getElementById('tciToast').textContent === 'Diese Nachricht ist im Chat gerade nicht zu finden.');
      ok(!(await shown(tab, '#tciOverview')), 'chat: a request that is not in the chat says so');

      // Nothing is read while the overview is closed.
      const before = srv.st.calls.filter(c => /action=activit/.test(c)).length;
      await tab.waitForTimeout(5600);
      eq(srv.st.calls.filter(c => /action=activit/.test(c)).length, before, 'activities: nothing read while the overview is closed');
      ok(!o.errors.length, 'activities: no page error ' + o.errors.join(' '));
      await o.ctx.close();
    }

    // 0.9.73: API status in the private chat, including a denied account.
    for (const available of [true,false]) {
      const o=await open(browser,'app.html?area=tci',{server:{tci:{...readyTci(),external_core:{name:'api/model',available}}},viewport:{width:390,height:844},mobile:true});
      await o.tab.locator('#tciExternalNote').waitFor({state:'visible'});
      eq(await text(o.tab,'#tciExternalCore'),'API: api/model','external Core name');
      eq(await text(o.tab,'#tciExternalText'),available?'Nachrichten und ausdrücklich erteilte Aufgaben können an den API-Anbieter übertragen werden.':'Externer Core nicht verfügbar. Im Chat antwortet der Standard-Core.','external Core disclosure and fallback');
      await o.ctx.close();
    }

    // 0.9.72: the personal TCI's background controls on a phone.
    {
      const o = await open(browser,'app.html?area=tci',{server:{tci:readyTci(),background:true},viewport:{width:390,height:844},mobile:true});
      const {tab,srv}=o;
      srv.st.bgItems=[
        {id:899,goal:'Failed news task',status:'failed',origin:'manual',priority:1,result_message_id:0,repeat_minutes:0,error:'invalid_plan'},
        {id:898,goal:'Scheduled news task',status:'queued',origin:'manual',priority:1,result_message_id:0,repeat_minutes:1440,next_run_at:new Date(Date.now()+3600000).toISOString(),error:'no_new_sources'},
        {id:897,goal:'Eigeninitiative',status:'failed',origin:'initiative',priority:0,result_message_id:0,repeat_minutes:0,error:'invalid_plan'},
        {id:896,goal:'Old completed work',status:'done',origin:'manual',priority:1,result_message_id:501,repeat_minutes:0}
      ];
      await tab.click('#tciPetBtn');
      await tab.locator('#tciBackground').waitFor({state:'visible'});
      ok(!(await tab.locator('#tciBackgroundEnabled').isChecked()),'background: opt-in is off initially');
      await tab.locator('#tciBackgroundEnabled').check();
      await tab.waitForFunction(()=>document.querySelector('#tciBackgroundEnabled').checked && !document.querySelector('#tciBackgroundEnabled').disabled);
      eq(await tab.locator('#tciBackgroundRepeat').inputValue(),'0','background: one-off is the default');
      await tab.selectOption('#tciBackgroundRepeat','60');
      await tab.fill('#tciBackgroundGoal','<b>Private task</b>');
      await tab.click('#tciBackgroundAdd');
      const card=tab.locator('[data-background-id="900"]');
      await card.waitFor({state:'visible'});
      eq(await card.locator('strong').textContent(),'<b>Private task</b>','background: title is text, not HTML');
      await card.getByText('Stündlich',{exact:true}).waitFor();
      eq(srv.st.posts.find(p=>p.body?.action==='background_create').body.repeat_minutes,60,'background: hourly interval explicitly sent');
      const scheduled=tab.locator('[data-background-id="898"]');
      await scheduled.getByText('Nächster Lauf:',{exact:true}).waitFor();
      await scheduled.getByText('Keine neuen Quellen seit dem letzten Bericht.',{exact:true}).waitFor();
      const old=tab.locator('[data-background-id="899"]');
      await old.getByText('Der Core konnte keinen gültigen Arbeitsplan erstellen.',{exact:true}).waitFor();
      await card.getByRole('button',{name:'Hohe Priorität',exact:true}).click();
      await card.getByRole('button',{name:'Normale Priorität',exact:true}).waitFor();
      await card.getByRole('button',{name:'Pausieren',exact:true}).click();
      await card.getByRole('button',{name:'Fortsetzen',exact:true}).click();
      await card.getByRole('button',{name:'Abbrechen',exact:true}).click();
      await card.getByText('Abgebrochen',{exact:true}).waitFor();
      await old.getByRole('button',{name:'Stündlich wiederholen',exact:true}).click();
      await old.getByText('Stündlich',{exact:true}).waitFor();
      await old.getByText('Wartet',{exact:true}).waitFor();
      // Edit a cancelled task, cancel the draft once, then explicitly restart it.
      await card.getByRole('button',{name:'Bearbeiten',exact:true}).click();
      eq(await tab.locator('#tciBgEditGoal').inputValue(),'<b>Private task</b>','background edit: prefilled existing text');
      eq(await tab.locator('#tciBgEditRepeat').inputValue(),'60','background edit: prefilled interval');
      await tab.fill('#tciBgEditGoal','Discard this edit');
      await card.getByRole('button',{name:'Abbrechen',exact:true}).click();
      eq(await card.locator('strong').textContent(),'<b>Private task</b>','background edit: cancel leaves task unchanged');
      await card.getByRole('button',{name:'Bearbeiten',exact:true}).click();
      await tab.fill('#tciBgEditGoal','Revised private task');
      await tab.selectOption('#tciBgEditRepeat','1440');
      await card.getByRole('button',{name:'Speichern und starten',exact:true}).click();
      await card.getByText('Revised private task',{exact:true}).waitFor();
      await card.getByText('Täglich',{exact:true}).waitFor();
      const completed=tab.locator('[data-background-id="896"]');
      await completed.getByRole('button',{name:'Im Chat ansehen',exact:true}).waitFor();
      await completed.getByRole('button',{name:'Bearbeiten',exact:true}).click();
      await tab.fill('#tciBgEditGoal','Updated completed work');
      await completed.getByRole('button',{name:'Speichern und starten',exact:true}).click();
      await completed.getByText('Updated completed work',{exact:true}).waitFor();
      await completed.getByRole('button',{name:'Im Chat ansehen',exact:true}).waitFor();
      // No request on cancelled confirmation; actual deletion removes the card.
      const initiative=tab.locator('[data-background-id="897"]');
      eq(await initiative.getByRole('button',{name:'Bearbeiten',exact:true}).count(),0,'background: autonomous initiative is not editable');
      tab.once('dialog',d=>d.dismiss());
      await initiative.getByRole('button',{name:'Löschen',exact:true}).click();
      await initiative.waitFor({state:'visible'});
      tab.once('dialog',d=>d.accept());
      await initiative.getByRole('button',{name:'Löschen',exact:true}).click();
      await initiative.waitFor({state:'detached'});
      tab.once('dialog',d=>d.accept());
      await completed.getByRole('button',{name:'Löschen',exact:true}).click();
      await completed.waitFor({state:'detached'});
      const edits=srv.st.posts.filter(p=>p.body?.action==='background_edit').map(p=>[p.body.id,p.body.goal,p.body.repeat_minutes]);
      eq(edits,[[900,'Revised private task',1440],[896,'Updated completed work',0]],'background: edited text and recurrence sent for same id');
      eq(srv.st.posts.filter(p=>String(p.body?.action).startsWith('background_')).map(p=>[p.body.action,p.body.operation||'',p.csrf]),
        [['background_enable','','tok-tci'],['background_create','','tok-tci'],['background_update','high','tok-tci'],
        ['background_update','pause','tok-tci'],['background_update','resume','tok-tci'],['background_update','cancel','tok-tci'],['background_update','retry_hourly','tok-tci'],
        ['background_edit','','tok-tci'],['background_edit','','tok-tci'],['background_delete','','tok-tci'],['background_delete','','tok-tci']],
        'background: controls use authenticated POST with CSRF');
      ok(!o.errors.length,'background: no page errors '+o.errors.join(' '));
      await o.ctx.close();
    }

    // Private TCI workspace lives in the drawer and uses the same server scope.
    {
      const o=await open(browser,'app.html?area=tci',{server:{tci:readyTci(),feed:[{message_id:501,title:'<b>News</b>',text:'Synthetic summary',sources:['https://news.example/article','javascript:alert(1)'],actions:{kind:'news',title:'<b>News</b>',feedback:'',replies:[]}}],ideas:[{message_id:502,title:'Synthetic idea',text:'Local follow-up'}],goalSuggestions:[{message_id:503,title:'Suggested project',text:'Next step'}]},viewport:{width:390,height:844},mobile:true});
      const {tab,srv}=o;
      await tab.click('#btnDrawer');
      await tab.locator('#sidebarTciFeed').waitFor();
      eq(await tab.locator('#sidebarTciTeamBridge').getAttribute('href'),'team.html','workspace: actual team bridge route');
      await tab.click('#sidebarTciFeed');
      await tab.getByText('Synthetic summary',{exact:true}).waitFor();
      eq(await tab.locator('#tciWorkspaceList strong').textContent(),'<b>News</b>','workspace: source title is plain text');
      eq(await tab.locator('#tciWorkspaceList a').count(),1,'workspace: only HTTP(S) links rendered');
      await tab.locator('#tciWorkspaceList').getByRole('button',{name:'Nicht interessiert',exact:true}).click();
      await tab.locator('#tciWorkspaceList').getByText('Nicht erneut vorschlagen.',{exact:true}).waitFor();
      eq(posts(srv,'result_feedback').slice(-1)[0].body,{action:'result_feedback',id:501,feedback:'dismissed'},'workspace: same persisted feedback in Feed');
      eq(await tab.locator('#tciFeedAutoRepeat').inputValue(),'60','workspace: hourly automatic feed default');
      await tab.check('#tciFeedAuto');
      await tab.getByText('Einstellung gespeichert.',{exact:true}).waitFor();
      ok(srv.st.autoFeed && srv.st.autoFeedRepeat===60 && !srv.st.posts.some(p=>p.body?.action==='workspace_feed_create'),'workspace: automatic hourly feed without topic input');
      await tab.locator('#tciFeedAutoRepeat').selectOption('180');
      await tab.getByText('Einstellung gespeichert.',{exact:true}).waitFor();
      eq(srv.st.autoFeedRepeat,180,'workspace: interval change uses automatic feed action');
      ok(await tab.locator('#tciFeedAuto').isChecked(),'workspace: changing interval keeps feed enabled');
      await tab.locator('#tciFeedManual summary').click();
      await tab.fill('#tciFeedTopic','Science');
      await tab.locator('#tciFeedForm button[type=submit]').click();
      await tab.getByText('Feed-Thema hinzugefügt.',{exact:true}).waitFor();
      eq(srv.st.posts.find(p=>p.body?.action==='workspace_feed_create').body.repeat_minutes,1440,'workspace: explicit daily feed');
      await tab.click('#tciWorkspaceClose'); await tab.click('#btnDrawer'); await tab.click('#sidebarTciIdeas');
      await tab.getByText('Synthetic idea',{exact:true}).waitFor();
      await tab.check('#tciIdeasAuto');
      await tab.getByText('Einstellung gespeichert.',{exact:true}).waitFor();
      await tab.check('#tciProactiveOn');
      await tab.check('#tciProactiveWeb');
      await tab.fill('#tciProactiveStart','09:00');
      await tab.fill('#tciProactiveEnd','20:00');
      await tab.fill('#tciProactiveZone','Europe/Berlin');
      await tab.fill('#tciProactiveTaboos','A private taboo');
      await tab.click('#tciProactiveSave');
      await tab.getByText('Einstellung gespeichert.',{exact:true}).waitFor();
      ok(srv.st.proactive.on && srv.st.proactive.public_web && srv.st.proactive.start==='09:00' && srv.st.proactive.end==='20:00' && srv.st.proactive.timezone==='Europe/Berlin' && srv.st.proactive.taboos==='A private taboo','workspace: separate companion opt-in, time window and taboos');

      await tab.click('#tciWorkspaceClose'); await tab.click('#btnDrawer'); await tab.click('#sidebarTciGoals');
      await tab.getByText('Noch keine Ziele.',{exact:true}).waitFor();
      await tab.fill('#tciGoalTitle','Private goal');
      await tab.fill('#tciGoalNote','Progress');
      await tab.click('#tciGoalSave');
      const goal=tab.locator('[data-workspace-id="10"]');
      await goal.getByText('Private goal',{exact:true}).waitFor();
      await goal.getByRole('button',{name:'Abschließen',exact:true}).click();
      await goal.getByText('Erledigt',{exact:true}).waitFor();
      await goal.getByRole('button',{name:'Wieder öffnen',exact:true}).click();
      await goal.getByText('Offen',{exact:true}).waitFor();
      await tab.reload(); await tab.click('#btnDrawer'); await tab.click('#sidebarTciGoals');
      await goal.getByText('Progress',{exact:true}).waitFor();
      ok(await tab.locator('#tciGoalsAuto').isChecked(),'workspace: initiative setting shared across views');
      await tab.getByRole('button',{name:'Als Ziel übernehmen',exact:true}).click();
      await tab.locator('#tciWorkspaceList').getByText('Suggested project',{exact:true}).waitFor();
      eq(await tab.locator('#tciGoalSuggestions li').count(),0,'workspace: adopted suggestion is hidden');
      await tab.click('#tciWorkspaceClose'); await tab.click('#btnDrawer'); await tab.click('#sidebarTciFeed');
      await tab.getByText('Synthetic summary',{exact:true}).waitFor();
      ok(await tab.locator('#tciFeedAuto').isChecked(),'workspace: automatic feed consent persists');
      eq(await tab.locator('#tciFeedAutoRepeat').inputValue(),'180','workspace: selected automatic interval persists');
      ok(srv.st.posts.filter(p=>p.body?.action==='workspace_goal').every(p=>p.csrf==='tok-tci'),'workspace: authenticated changes');
      ok(!o.errors.length,'workspace: no page errors '+o.errors.join(' '));
      await o.ctx.close();
    }

    // 7c. A missing migration, a failed reading (tried again when the area opens again), English.
    {
      const tci = {id: 'tci_0123456789abcdef01234567', name: 'Nova', role: '', instructions: '', status: 'active', paused: false,
        home_screen: false, read_account_memories: false, avatar_url: null, pet: PETS.nova, pet_choice: 'nova', personality: ''};
      let o = await open(browser, 'app.html?area=tci', {server: {tci, activitiesMigration: true}});
      await o.tab.click('#tciPetBtn');
      await o.tab.waitForFunction(() => /Datenbank-Update/.test(document.getElementById('tciActivitiesNote').textContent));
      eq([await text(o.tab, '#tciActivitiesNote'), await o.tab.$$eval('#tciActivitiesList li', l => l.length)],
        ['Für die Aktivitäten fehlt ein Datenbank-Update. Bitte den Inhaber, das Update auszuführen.', 0], 'migration: says why, no list');
      ok(!o.errors.length, 'migration: no page error ' + o.errors.join(' '));
      await o.ctx.close();
      o = await open(browser, 'app.html?area=tci', {server: {tci, activities: sampleActivities(), activitiesFail: true}});
      await o.tab.click('#tciPetBtn');
      await o.tab.waitForFunction(() => /nicht geladen/.test(document.getElementById('tciActivitiesNote').textContent));
      eq(await text(o.tab, '#tciActivitiesNote'), 'Die Aktivitäten konnten nicht geladen werden. Versuche es gleich noch einmal.', 'failed: says so');
      o.srv.st.activitiesFail = false;
      await o.tab.click('#tciTabIdentity');
      await o.tab.click('#tciTabActivities');
      await o.tab.waitForFunction(() => document.querySelectorAll('#tciActivitiesList .tci-activity').length === 7);
      ok(await o.tab.locator('#tciActivitiesNote').isHidden(), 'failed: read again when the area opens again');
      ok(!o.errors.length, 'failed: no page error ' + o.errors.join(' '));
      await o.ctx.close();
      o = await open(browser, 'app.html?area=tci', {server: {tci, activities: sampleActivities(), activitiesTotal: 64}, lang: 'en'});
      await o.tab.click('#tciPetBtn');
      await o.tab.waitForFunction(() => /^Showing the 7/.test(document.getElementById('tciActivitiesNote').textContent));
      eq(await text(o.tab, '#tciActivitiesNote'), 'Showing the 7 last updated of 64 activities.', 'en: how many there are');
      const en = await o.tab.$$eval('#tciActivitiesList .tci-activity', l => l.map(n => [n.getAttribute('data-activity-id'), n.querySelector('.tci-activity-title').textContent,
        n.querySelector('.tci-activity-chip span').textContent, (n.querySelector('.tci-activity-last') || {}).textContent || '']));
      eq(en.map(r => r[2]), ['Done', 'Needs your attention', 'Running', 'Waiting', 'Paused', 'Cancelled', 'Failed'], 'en: each status');
      eq(en.find(r => r[0] === '101').slice(1), ['Suche Zugverbindungen nach Testhausen', 'Needs your attention', 'I need you to sign in on the website.'],
        'en: the person\u2019s words stay as written, what it needs in English');
      eq(en.find(r => r[0] === '103')[1], 'Request without text', 'en: a request without text');
      await o.tab.click('#tciActivitiesList [data-activity-id="105"]');
      await o.tab.waitForFunction(() => document.getElementById('tciActivityDetailTitle').textContent === 'Baue die Testseite weiter');
      await o.tab.waitForFunction(() => /^I was interrupted/.test(document.getElementById('tciActivityDetailNote').textContent));
      eq([await text(o.tab, '#tciActivityBack'), await text(o.tab, '#tciActivityDetailStateText'), await text(o.tab, '#tciActivityDetailNote'),
        await text(o.tab, '#tciActivityOpen'), await o.tab.$$eval('#tciActivityDetail dt, #tciActivityDetail h4', l => l.map(n => n.textContent.trim()))],
        ['All activities', 'Paused', 'I was interrupted before I was done. The chat shows whether I can carry on.', 'View in chat',
          ['Started', 'Last updated', 'Latest message', 'History']], 'en: an activity');
      await o.tab.waitForFunction(() => document.querySelector('#tciActivityHistory li') && /No steps/.test(document.querySelector('#tciActivityHistory li').textContent));
      eq(await text(o.tab, '#tciActivityHistory li'), 'No steps recorded yet.', 'en: no steps yet');
      ok(!o.errors.length, 'en activities: no page error ' + o.errors.join(' '));
      await o.ctx.close();
    }

    // 7d. 0.9.69: Freigaben (its rights, the website permissions, the history of the person's decisions), the decisions in
    // an activity, a request it only partly finished, and its chat: the + menu only attaches, the input grows with the text.
    {
      const tci = {id: 'tci_0123456789abcdef01234567', name: 'Nova', role: '', instructions: '', status: 'active', paused: false,
        home_screen: false, read_account_memories: false, avatar_url: null, pet: PETS.nova, pet_choice: 'nova', personality: ''};
      const chat = {id: 'cs_tcitest1', title: 'Nova', project_id: null, pinned: false, archived: false,
        created_at: '2026-12-29 10:00:00', updated_at: '2026-12-29 10:00:00', message_count: 0};
      const acts = decisionActivities().concat([{id: 204, title: 'Wie wird das Wetter an zwei Testorten?', state: 'partial', wait: null,
        created_at: ago(9 * MIN), updated_at: ago(8 * MIN), last: {title: 'Teilergebnis: Es fehlt noch etwas', state: 'info', time: ago(8 * MIN)},
        history: [step('commentary', 'info', 'Ich hole jetzt noch die Stunden für den zweiten Ort.', 9 * MIN),
          step('run', 'info', 'Teilergebnis: Es fehlt noch etwas', 8 * MIN)]}]);
      const o = await open(browser, 'app.html?area=tci', {server: {tci, sessions: [chat], activities: acts}});
      const {tab, srv} = o;

      // The chat: the + menu offers attachments only; the input is one line and grows up to ten.
      await tab.waitForSelector('#btnAttach');
      await tab.click('#btnAttach');
      await tab.waitForSelector('#composerMenu');
      eq([await tab.getAttribute('#composerMenu', 'aria-label'), await tab.$$eval('#composerMenu [role="menuitem"], #composerMenu [role="menuitemcheckbox"]',
        l => l.length > 0), await tab.$$eval('#composerMenu', l => /Werkzeuge|Websuche|Deep Research|Browser/.test(l[0].textContent))],
        ['Anhängen', true, false], 'chat: the + menu only attaches, no tool to choose');
      await tab.keyboard.press('Escape');
      const height = () => tab.evaluate(() => document.getElementById('inputMessage').getBoundingClientRect().height);
      const line = await tab.evaluate(() => parseFloat(getComputedStyle(document.getElementById('inputMessage')).lineHeight) || 20);
      const one = await height();
      await tab.fill('#inputMessage', 'Zeile\n'.repeat(4) + 'Zeile');
      const five = await height();
      await tab.fill('#inputMessage', 'Zeile\n'.repeat(30) + 'Zeile');
      const many = await height();
      ok(one < line * 2.2, 'chat: the input starts with one line (' + one + ' px)');
      ok(five > one + line * 2, 'chat: it grows with the text (' + five + ' px)');
      ok(many < line * 11.5 && many >= five, 'chat: at most about ten lines, then it scrolls (' + many + ' px)');
      await tab.fill('#inputMessage', '');

      // Freigaben: what it may do, the website permissions, the history.
      await tab.click('#tciPetBtn');
      await tab.click('#tciTabApprovals');
      await tab.waitForFunction(() => document.querySelectorAll('#tciRightsList .tci-right').length === 6);
      ok(srv.st.calls.includes('GET /api/personal_tci.php?action=approvals'), 'approvals: read from the server');
      ok(await shown(tab, '#tciPanelApprovals') && !(await shown(tab, '#tciPanelActivities')), 'approvals: its area is shown');
      const rights = () => tab.$$eval('#tciRightsList .tci-right', l => l.map(n => [n.getAttribute('data-tool'), n.querySelector('.tci-right-name').textContent,
        n.querySelector('select').value, n.querySelector('select').disabled, [...n.querySelectorAll('option')].map(x => x.textContent)]));
      const r = await rights();
      eq(r.map(x => x.slice(0, 4)), [['web', 'Websuche', 'allow', false], ['browse', 'Webseiten ansehen', 'allow', false],
        ['browse_write', 'Auf Webseiten handeln', 'ask', false], ['research', 'Gründliche Recherche', 'auto', false],
        ['image', 'Bilder erstellen', 'allow', true], ['python', 'Code ausführen', 'allow', false]],
        'approvals: each right with its level; one is switched off on this server');
      eq([r[2][4], r[3][4]], [['Erlaubt', 'Nur mit deiner Freigabe', 'Nicht erlaubt'], ['Startet von selbst', 'Wartet auf deinen Start', 'Nicht erlaubt']],
        'approvals: the levels in words');
      eq(await text(tab, '#tciRightsList [data-tool="image"] .tci-right-sub'), 'Auf diesem Server abgeschaltet.', 'approvals: why it cannot be changed');
      eq(await tab.$$eval('#tciGrantsList .tci-grant', l => l.map(n => n.querySelector('strong').textContent + ' ' + n.querySelector('small').textContent)),
        ['shop.example noch 25 Min.'], 'approvals: an active website permission with its time left');
      eq(await tab.$$eval('#tciApprovalsHistory li span', l => l.map(n => n.textContent)), ['Website erlaubt: shop.example', 'Recherche gestartet: Testfrage'],
        'approvals: the history of decisions');
      if (shots) await tab.screenshot({path: path.join(shots, 'personal-tci-approvals.png')});
      await tab.selectOption('#tciRight_research', 'ask');
      await tab.waitForFunction(() => document.getElementById('tciToast').textContent === 'Gespeichert. Das gilt ab sofort.');
      eq(srv.st.posts.filter(p => p.file === '/api/personal_tci.php' && p.body && p.body.action === 'set_right').map(p => [p.body.tool, p.body.level, p.csrf]),
        [['research', 'ask', 'tok-tci']], 'approvals: one change, sent with the token');
      await tab.waitForFunction(() => /^Gründliche Recherche/.test(document.querySelector('#tciApprovalsHistory li span').textContent));
      eq(await text(tab, '#tciApprovalsHistory li span'), 'Gründliche Recherche: Wartet auf deinen Start (vorher Startet von selbst)',
        'approvals: the change is first in the history');
      eq(await text(tab, '#tciGrantsList .tci-grant button'), 'Zurücknehmen', 'approvals: a permission is taken back with its own button');
      await tab.click('#tciGrantsList .tci-grant button');
      await tab.waitForFunction(() => document.getElementById('tciToast').textContent === 'Widerrufen. Auf shop.example ändere ich nichts mehr.');
      eq(srv.st.posts.filter(p => p.file === '/api/console_browse_write.php').map(p => p.body),
        [{session_id: 'cs_tcitest1', job_id: 77, decision: 'stop'}], 'approvals: a revoked permission ends the writing of that task');
      await tab.waitForFunction(() => document.querySelector('#tciGrantsList .tci-approvals-empty'));
      eq(await text(tab, '#tciGrantsList'), 'Gerade darf ich auf keiner Website handeln.', 'approvals: no website permission left');
      await tab.selectOption('#tciRight_browse_write', 'allow');
      await tab.waitForFunction(() => document.getElementById('tciRight_browse_write').value==='allow' && !document.getElementById('tciRight_browse_write').disabled);
      eq(srv.st.posts.filter(p=>p.file==='/api/personal_tci.php' && p.body && p.body.action==='set_right').slice(-1).map(p=>[p.body.tool,p.body.level,p.csrf]),[['browse_write','allow','tok-tci']],'approvals: opt in saved with CSRF');
      eq((await text(tab,'[data-tool="browse_write"] .tci-right-sub')).includes('jedes Absenden frage ich dich weiterhin'),true,'approvals: actual limits explained');
      await tab.selectOption('#tciRight_browse_write', 'deny');
      await tab.waitForFunction(() => /In laufenden/.test(document.getElementById('tciToast').textContent));
      eq(await text(tab, '#tciToast'), 'Gespeichert. Das gilt ab sofort. In laufenden Aufträgen ändere ich nichts mehr.', 'approvals: what the change stopped');

      // The decisions in an activity: a research plan, a website and a submit.
      await tab.click('#tciTabActivities');
      await tab.waitForSelector('#tciActivitiesList [data-activity-id="204"]');
      eq(await text(tab, '#tciActivitiesList [data-activity-id="204"] .tci-activity-chip span'), 'Teilweise erledigt', 'partial: its own status');
      await tab.click('#tciActivitiesList [data-activity-id="204"]');
      await tab.waitForFunction(() => document.querySelectorAll('#tciActivityHistory li[data-state]').length === 2);
      eq([await text(tab, '#tciActivityDetailNote'), await tab.$$eval('#tciActivityHistory li span', l => l.map(n => n.textContent)),
        await tab.locator('#tciActivityDecision').isHidden()],
        ['Ich habe nicht alles herausgefunden. Im Chat steht, was noch fehlt.', ['Ich hole jetzt noch die Stunden für den zweiten Ort.',
          'Teilergebnis: Es fehlt noch etwas'], true], 'partial: what is missing is in the chat, its own words in the history, nothing to decide');
      await tab.click('#tciActivityBack');
      await tab.click('#tciActivitiesList [data-activity-id="201"]');
      await tab.waitForFunction(() => !document.getElementById('tciActivityDecision').hidden);
      const decision = () => tab.$$eval('#tciActivityDecision button', l => l.map(n => [n.textContent, n.disabled]));
      eq([await text(tab, '#tciActivityDecision .tci-decision-title'), await tab.$$eval('#tciActivityDecision .tci-decision-steps li', l => l.map(n => n.textContent)),
        await decision()], ['Rechercheplan: Testthema', ['Quellen sammeln', 'Bericht schreiben'], [['Starten', false], ['Abbrechen', false]]],
        'decision: the research plan with Starten and Abbrechen');
      await tab.click('#tciActivityDecision button.is-primary');
      await tab.waitForFunction(() => document.getElementById('tciToast').textContent === 'Ich fange mit der Recherche an.');
      eq(srv.st.posts.filter(p => p.file === '/api/deep_research.php').map(p => [p.body.action, p.body.id, p.csrf]), [['start', 31, 'tok-tci']],
        'decision: the start goes to the research endpoint with the token');
      await tab.waitForFunction(() => document.getElementById('tciActivityDecision').hidden
        && document.getElementById('tciActivityDetailState').getAttribute('data-state') === 'running');
      ok(true, 'decision: read again, the research runs and nothing waits any more');
      await tab.click('#tciActivityBack');
      await tab.click('#tciActivitiesList [data-activity-id="202"]');
      await tab.waitForFunction(() => !document.getElementById('tciActivityDecision').hidden);
      eq([await text(tab, '#tciActivityDecision .tci-decision-title'), await text(tab, '#tciActivityDecision .tci-decision-hint'), await decision()],
        ['Darf ich auf form.example etwas ändern?', 'Anmeldung zum Testkurs', [['Erlauben', true], ['Ablehnen', false]]],
        'decision: which website, what for; Erlauben waits a moment so a double tap cannot allow it');
      await tab.waitForFunction(() => !document.querySelector('#tciActivityDecision button.is-primary').disabled, null, {timeout: 4000});
      await tab.click('#tciActivityDecision button.is-primary');
      await tab.waitForFunction(() => document.getElementById('tciToast').textContent === 'Erlaubt. Ich bereite die Änderungen vor.');
      eq(srv.st.posts.filter(p => p.file === '/api/console_browse_write.php' && p.body.job_id === 88).map(p => p.body),
        [{session_id: 'cs_tcitest1', job_id: 88, decision: 'allow', seq: 3, write_id: 12}], 'decision: the permission for exactly this question');
      await tab.click('#tciActivityBack');
      await tab.click('#tciActivitiesList [data-activity-id="203"]');
      await tab.waitForFunction(() => !document.getElementById('tciActivityDecision').hidden);
      eq([await text(tab, '#tciActivityDecision .tci-decision-title'), await tab.$$eval('#tciActivityDecision .tci-decision-fields li', l => l.map(n => n.textContent)),
        await tab.$$eval('#tciActivityDecision .tci-decision-hint', l => l.map(n => n.textContent)), await decision()],
        ['Absenden auf form.example?', ['NameTest Person'], ['Formular absenden', 'Auf Webseiten handeln darf ich gerade nicht. Du kannst es unter Freigaben ändern.'],
          [['Bestätigen', true], ['Nicht ausführen', false], ['Schreiben beenden', false]]],
        'decision: a submit with its fields; without the right it cannot be confirmed, stopping always works');
      await tab.click('#tciActivityDecision button:has-text("Schreiben beenden")');
      await tab.waitForFunction(() => document.getElementById('tciToast').textContent === 'Schreiben beendet. In diesem Auftrag ändere ich nichts mehr.');
      eq(srv.st.posts.filter(p => p.file === '/api/console_browse_write.php' && p.body.job_id === 89).map(p => p.body),
        [{session_id: 'cs_tcitest1', job_id: 89, decision: 'stop'}], 'decision: stopping needs no question number');
      ok(!o.errors.length, 'approvals and decisions: no page error ' + o.errors.join(' '));
      await o.ctx.close();
    }

    // 8. The home screen: opening CoreAI (a new tab, a typed address, after signing in) opens the TCI's page;
    //    moving inside CoreAI, the way back to Mara (#mara), a reload and a link to a chat keep Mara's chat.
    //    Nothing is stored on the device for it.
    {
      const tci = {id: 'tci_0123456789abcdef01234567', name: 'Nova', role: '', instructions: '', status: 'active', paused: false,
        home_screen: true, read_account_memories: false, avatar_url: null};
      const o = await open(browser, 'app.html', {server: {tci}});
      await o.tab.waitForURL(/area=tci/);
      ok(/\/app\.html\?area=tci$/.test(o.tab.url()), 'home: a new tab opens the TCI\u2019s page');
      await o.tab.waitForFunction(() => document.getElementById('tciPetName').textContent === 'Nova');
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
      // The look from Mara's page for the home screen makes no TCI.
      const none = await open(browser, 'app.html', {viewport: {width: 1280, height: 860}});
      ok(none.srv.st.calls.some(c => c === 'GET /api/personal_tci.php?action=get') && none.srv.st.tci === null, 'home: Mara\u2019s look at the home screen makes no TCI');
      await none.ctx.close();
    }

    // 9. Not available: switched off (with and without a TCI), a guest, the migration missing, no TCI made.
    {
      const tci = {id: 'tci_0123456789abcdef01234567', name: 'Nova', role: 'Test', instructions: '', status: 'active', paused: false,
        home_screen: false, read_account_memories: false, avatar_url: null};
      let o = await open(browser, 'app.html?area=tci', {server: {reason: 'personal_tci_disabled'}});
      eq(await text(o.tab, '#tciUnavailable'), 'Die persönliche TCI ist auf diesem Server ausgeschaltet. Der Inhaber kann sie in Admin Core einschalten.', 'off: says why');
      ok(!(await shown(o.tab, '#tciPetBtn')) && !(await shown(o.tab, '#inputMessage')), 'off: no TCI, nothing to write');
      eq(o.srv.st.tci, null, 'off: no ready TCI is made');
      await o.ctx.close();
      o = await open(browser, 'app.html?area=tci', {server: {reason: 'personal_tci_disabled', tci}});
      ok(await shown(o.tab, '#tciPetBtn') && !(await shown(o.tab, '#inputMessage')), 'off with a TCI: its pet and name, no input row');
      await o.tab.click('#tciPetBtn');
      ok(!(await shown(o.tab, '#tciOverviewEdit')), 'off with a TCI: no pencil');
      eq(await o.tab.$$eval('#tciPanelIdentity .tci-id-card', l => l.map(n => n.disabled)), [true, true], 'off with a TCI: the cards cannot be opened');
      ok(!o.srv.st.calls.some(c => /memories\.php/.test(c)), 'off with a TCI: its memories are not read');
      ok(!o.srv.st.calls.some(c => /action=activit/.test(c)), 'off with a TCI: its activities are not read');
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
      ok(/fehlt ein Datenbank-Update\. Bitte den Inhaber, das Update auszuführen\./.test(await text(o.tab, '#tciUnavailable')), 'migration: says what is missing');
      ok(!o.errors.length, 'not available: no page error ' + o.errors.join(' '));
      await o.ctx.close();
      // Switched on, but no TCI came back: the page says so and offers nothing to write to.
      o = await open(browser, 'app.html?area=tci', {server: {ensure: false}});
      eq(await text(o.tab, '#tciUnavailable'), 'Die persönliche TCI konnte nicht geladen werden. Bitte lade die Seite neu.', 'no TCI: says so');
      ok(!(await shown(o.tab, '#tciPetBtn')) && !(await shown(o.tab, '#inputMessage')), 'no TCI: no pet, no input row');
      ok(!o.errors.length, 'no TCI: no page error ' + o.errors.join(' '));
      await o.ctx.close();
    }

    // 10. The phone on the TCI's page: the middle tab is current, Start goes to Mara, the areas, no sideways
    //     scrolling, the pet centred at the top, the overview over the whole screen.
    {
      const tci = {id: 'tci_0123456789abcdef01234567', name: 'Nova', role: 'Assistenz', instructions: '', status: 'active', paused: false,
        home_screen: false, read_account_memories: false, avatar_url: null};
      for (const scheme of ['light', 'dark']) {
        const o = await open(browser, 'app.html?area=tci', {server: {tci, activities: sampleActivities()}, viewport: {width: 390, height: 844}, mobile: true, scheme});
        eq(await o.tab.getAttribute('#appTabTci', 'aria-current'), 'page', 'phone tci: the middle tab is current ' + scheme);
        eq(await o.tab.getAttribute('#appTabHome', 'aria-current'), null, 'phone tci: Start is not ' + scheme);
        ok(await sideways(o.tab) <= 0, 'phone tci: no sideways scrolling ' + scheme);
        const pet = await o.tab.locator('#tciPetBtn').boundingBox();
        ok(pet && pet.x >= 0 && pet.x + pet.width <= 390 && Math.abs(pet.x + pet.width / 2 - 195) <= 2, 'phone tci: the pet centred ' + scheme);
        ok(!(await shown(o.tab, '.coreai-pet-dock')), 'phone tci: no movable pet ' + scheme);
        if (shots) await o.tab.screenshot({path: path.join(shots, 'personal-tci-phone-' + scheme + '.png')});
        await o.tab.click('#tciPetBtn');
        const sheet = await o.tab.locator('#tciOverview .tci-overview-panel').boundingBox();
        ok(sheet && sheet.x <= 0.5 && sheet.y <= 0.5 && sheet.width >= 389 && sheet.height >= 843, 'phone tci: the overview fills the screen ' + scheme);
        ok(await sideways(o.tab) <= 0, 'phone tci: the overview without sideways scrolling ' + scheme);
        if (shots) await o.tab.screenshot({path: path.join(shots, 'personal-tci-overview-phone-' + scheme + '.png')});
        // 0.9.68: the bar fits; the activities first. 0.9.69: three areas, Freigaben between them and Identität.
        const bar = await o.tab.$$eval('#tciOverview [role="tab"]', l => l.map(n => { const r = n.getBoundingClientRect(); return [r.left, r.right, r.height]; }));
        ok(bar.length === 3 && bar.every(b => b[0] >= 0 && b[1] <= 390 && b[2] >= 44), 'phone tci: the bar with three areas fits ' + scheme + ' ' + JSON.stringify(bar));
        await o.tab.waitForSelector('#tciActivitiesList .tci-activity');
        const rows = await o.tab.$$eval('#tciActivitiesList .tci-activity', l => l.map(n => { const r = n.getBoundingClientRect();
          const t = n.querySelector('.tci-activity-title').getBoundingClientRect(), c = n.querySelector('.tci-activity-chip').getBoundingClientRect();
          return [r.left, r.right, r.height, c.top >= t.bottom - 1, n.scrollWidth <= n.clientWidth + 1]; }));
        ok(rows.length === 7 && rows.every(r => r[0] >= 0 && r[1] <= 390 && r[2] >= 44 && r[3] && r[4]),
          'phone tci: the activities fit, the status below the title ' + scheme + ' ' + JSON.stringify(rows.slice(0, 2)));
        ok(await sideways(o.tab) <= 0, 'phone tci: Aktivitäten without sideways scrolling ' + scheme);
        if (shots) await o.tab.screenshot({path: path.join(shots, 'personal-tci-activities-phone-' + scheme + '.png')});
        await o.tab.click('#tciActivitiesList [data-activity-id="101"]');
        await o.tab.waitForFunction(() => document.querySelectorAll('#tciActivityHistory li[data-state]').length === 4);
        ok(await sideways(o.tab) <= 0 && await shown(o.tab, '#tciActivityOpen'), 'phone tci: an activity without sideways scrolling ' + scheme);
        if (shots) await o.tab.screenshot({path: path.join(shots, 'personal-tci-activity-phone-' + scheme + '.png')});
        await o.tab.click('#tciActivityBack');
        // 0.9.69: Freigaben on the phone: each choice fits and is big enough to tap.
        await o.tab.click('#tciTabApprovals');
        await o.tab.waitForFunction(() => document.querySelectorAll('#tciRightsList .tci-right').length === 6);
        const choices = await o.tab.$$eval('#tciRightsList select, #tciGrantsList button', l => l.map(n => { const r = n.getBoundingClientRect(); return [r.left, r.right, r.height]; }));
        ok(choices.length === 7 && choices.every(c => c[0] >= 0 && c[1] <= 390 && c[2] >= 36), 'phone tci: Freigaben fit, big enough to tap ' + scheme + ' ' + JSON.stringify(choices.slice(0, 2)));
        ok(await sideways(o.tab) <= 0, 'phone tci: Freigaben without sideways scrolling ' + scheme);
        if (shots) await o.tab.screenshot({path: path.join(shots, 'personal-tci-approvals-phone-' + scheme + '.png')});
        await o.tab.click('#tciTabIdentity');
        eq((await o.tab.$$eval('#tciPanelIdentity .tci-id-card', l => l.map(n => n.getBoundingClientRect().height))).every(h => h >= 44), true, 'phone tci: the cards big enough to tap ' + scheme);
        await o.tab.waitForFunction(() => document.getElementById('tciCardMemoriesMeta').textContent === '2 Erinnerungen');
        const cards = await o.tab.$$eval('#tciPanelIdentity .tci-id-card', l => l.map(n => { const r = n.getBoundingClientRect(); return [r.left, r.right, r.height, n.scrollWidth <= n.clientWidth]; }));
        ok(cards.length === 2 && cards.every(c => c[0] >= 0 && c[1] <= 390 && c[2] >= 140 && c[3]) && cards[0][1] <= cards[1][0], 'phone tci: two cards side by side ' + scheme + ' ' + JSON.stringify(cards));
        ok(await sideways(o.tab) <= 0, 'phone tci: Identität without sideways scrolling ' + scheme);
        if (shots) await o.tab.screenshot({path: path.join(shots, 'personal-tci-identity-phone-' + scheme + '.png')});
        await o.tab.click('#tciOverviewClose');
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

    // 11. The team bridge page: the middle tab leads to the TCI, the bridge is a tile in the areas.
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

    // 12. English.
    {
      const o = await open(browser, 'app.html?area=tci', {lang: 'en'});
      await o.tab.waitForFunction(() => /^I am your personal TCI\./.test(document.getElementById('tciHomeLead').textContent));
      eq(await text(o.tab, '#tciHomeLead'), 'I am your personal TCI. Tell me how I can help you. Tap my name at the top to give me a name of my own, a picture and a pet.', 'en: the ready TCI');
      await o.tab.waitForFunction(() => document.getElementById('tciPetBtn').getAttribute('aria-label') === 'Open the overview of TCI');
      ok(true, 'en: the pet says what a tap does');
      await o.tab.click('#tciPetBtn');
      eq(await o.tab.getAttribute('#tciOverviewClose', 'aria-label'), 'Close the overview', 'en: close');
      eq(await o.tab.$$eval('#tciOverview [role="tab"]', l => l.map(n => n.textContent.trim())), ['Activities', 'Approvals', 'Identity'], 'en: the three areas');
      eq(await o.tab.getAttribute('#tciOverview [role="tablist"]', 'aria-label'), 'Areas of the personal TCI', 'en: the bar');
      eq(await text(o.tab, '#tciOverviewState'), 'Ready', 'en: ready');
      await o.tab.waitForFunction(() => /^No activities/.test(document.getElementById('tciActivitiesNote').textContent));
      eq(await text(o.tab, '#tciActivitiesNote'), 'No activities yet. When you give me something to do, it appears here.', 'en: no activities yet');
      eq(await o.tab.$$eval('#tciActivitiesSort option', l => l.map(n => n.textContent)), ['Last updated', 'Status'], 'en: the sort');
      eq(await text(o.tab, '.tci-activities-sort > span'), 'Sort by', 'en: its label');
      await o.tab.click('#tciOverviewEdit');
      eq(await o.tab.$$eval('#tciEditMenu [data-tci-edit]', l => l.map(n => n.textContent.trim())), ['Change picture and pet', 'Edit name'], 'en: the pencil menu');
      await o.tab.click('#tciEditMenu [data-tci-edit="name"]');
      await o.tab.waitForFunction(() => document.querySelectorAll('#tciPetOptions input').length > 0);
      eq(await text(o.tab, '#tciEditTitle'), 'Edit name, picture and pet', 'en: the dialog title');
      eq(await text(o.tab, '#tciPetOptions label:first-child .tci-pet-option-name'), 'No pet', 'en: no pet');
      eq(await text(o.tab, '#tciPetChoice legend'), 'Pet stands at the top of the chat', 'en: the pet choice');
      await o.tab.fill('#tciName', 'Nova');
      await o.tab.click('#tciEditSave');
      await o.tab.waitForSelector('#tciEditDialog[hidden]', {state: 'attached'});
      await o.tab.click('#tciOverviewClose');
      await o.tab.waitForFunction(() => /^I am Nova, your personal TCI\./.test(document.getElementById('tciHomeLead').textContent));
      eq(await o.tab.getAttribute('#inputMessage', 'placeholder'), 'Write a message to Nova…', 'en: the placeholder');
      await o.tab.click('#tciPetBtn');
      await o.tab.click('#tciTabIdentity');
      eq([await text(o.tab, '#tciCardPersonality .tci-id-card-title'), await text(o.tab, '#tciCardPersonality .tci-id-card-sub'),
        await text(o.tab, '#tciCardMemories .tci-id-card-title'), await text(o.tab, '#tciCardMemories .tci-id-card-sub')],
        ['Personality', 'How I talk with you', 'Memory', 'What I remember about you'], 'en: the cards');
      eq(await text(o.tab, '#tciCardPersonalityMeta'), 'Warm and helpful', 'en: the preselected personality');
      await o.tab.waitForFunction(() => document.getElementById('tciCardMemoriesMeta').textContent === '2 memories');
      ok(true, 'en: its memories counted');
      eq(await text(o.tab, '#tciIdentityNote'), 'I only know what you tell me yourself. I do not read what Mara knows about you.', 'en: what it reads');
      eq(await o.tab.getAttribute('#tciCardPersonality', 'aria-label'), 'Open the personality of Nova', 'en: the card names it');
      await o.tab.click('#tciCardPersonality');
      eq(await text(o.tab, '#tciPersonalityTitle'), 'Personality', 'en: the dialog');
      eq(await text(o.tab, '#tciPersonalityLead'), 'Describe in your own words how Nova talks with you. A preset fills the field; you can change it afterwards.', 'en: the lead');
      eq(await o.tab.$$eval('#tciPersonalityPresets button', l => l.map(n => n.textContent)), ['Warm and helpful', 'Direct and brief', 'Cheeky and playful', 'Calm and matter-of-fact'], 'en: the presets');
      eq(await o.tab.inputValue('#tciPersonalityText'), PRESETS[0].text_en, 'en: the preselected text in English');
      eq(await o.tab.$$eval('#tciPersonalityPresets button[aria-pressed="true"]', l => l.length), 1, 'en: the preselected one marked');
      eq(await text(o.tab, '#tciPersonalityDialog label[for="tciPersonalityText"] > span'), 'How your TCI talks with you', 'en: the field');
      eq(await text(o.tab, '#tciPersonalityDialog .tci-personality-note'), 'Your TCI always writes like a person in a chat. Here you choose its tone.', 'en: the note');
      await o.tab.click('#tciPersonalitySave');
      await o.tab.waitForSelector('#tciPersonalityDialog[hidden]', {state: 'attached'});
      eq(await text(o.tab, '#tciToast'), 'Personality saved.', 'en: saved');
      eq(posts(o.srv, 'personality').slice(-1)[0].body, {action: 'personality', text: PRESETS[0].text_en}, 'en: the English preset is sent');
      eq(o.srv.st.tci.personality, '', 'en: and kept as the preselected one');
      // 0.9.69: Freigaben in English; a website and the person's words stay as given.
      await o.tab.click('#tciTabApprovals');
      await o.tab.waitForFunction(() => document.querySelectorAll('#tciRightsList .tci-right').length === 6
        && document.querySelector('#tciRightsList .tci-right-name').textContent === 'Web search');
      eq(await o.tab.$$eval('#tciRightsList .tci-right-name', l => l.map(n => n.textContent)),
        ['Web search', 'View web pages', 'Act on web pages', 'Thorough research', 'Create images', 'Run code'], 'en: the rights');
      eq(await o.tab.$$eval('#tciRight_research option', l => l.map(n => n.textContent)), ['Starts on its own', 'Waits for you to start it', 'Not allowed'], 'en: the levels');
      eq(await text(o.tab, '#tciRightsList [data-tool="image"] .tci-right-sub'), 'Switched off on this server.', 'en: switched off');
      eq(await text(o.tab, '#tciGrantsList .tci-grant small'), '25 min left', 'en: the time left');
      eq(await text(o.tab, '#tciGrantsList .tci-grant button'), 'Take back', 'en: the button that takes a permission back');
      eq(await o.tab.$$eval('#tciApprovalsHistory li span', l => l.map(n => n.textContent)), ['Website allowed: shop.example', 'Research started: Testfrage'],
        'en: the history, the website and the person’s words as given');
      await o.tab.selectOption('#tciRight_browse_write', 'deny');
      await o.tab.waitForFunction(() => /^Saved\./.test(document.getElementById('tciToast').textContent));
      eq(await text(o.tab, '#tciToast'), 'Saved. This applies right away. I no longer change anything in running tasks.', 'en: saved with what it stopped');
      await o.tab.waitForFunction(() => /^Act on web pages/.test(document.querySelector('#tciApprovalsHistory li span').textContent));
      eq(await text(o.tab, '#tciApprovalsHistory li span'), 'Act on web pages: Not allowed (before: Only with your approval)', 'en: a change in the history');
      await o.tab.click('#tciMenuBtn');
      eq(await o.tab.$$eval('#tciMenu [data-tci-action]', l => l.map(n => n.textContent.trim().replace(/✓$/, ''))),
        ['Edit name, picture and pet', 'Set as home screen', 'Personality', 'Memories', 'Pause', 'Delete'], 'en: the menu');
      ok(!o.errors.length, 'en: no page error ' + o.errors.join(' '));
      await o.ctx.close();
    }

    // 13. Admin Core: the owner's switch; an admin never sees it.
    {
      const o = await open(browser, 'admin/index.html#admin-betrieb', {server: {level: 0}});
      await o.tab.waitForSelector('#personalTciCard:not([hidden])', {state: 'attached'});
      eq(await text(o.tab, '#personalTciStatus'), 'Eingeschaltet · 3 Konten haben eine persönliche TCI · Core: Standard-Core', 'admin: the state');
      eq(await o.tab.isChecked('#personalTciEnabled'), true, 'admin: on');
      // 0.9.67: the Core every TCI answers with: the standard Core or one installed on this server.
      eq(await o.tab.$$eval('#personalTciCore option', l => l.map(n => [n.value, n.textContent])),
        [['', 'Standard-Core (ember-coreui:latest)'], ['ember-coreui:latest', 'ember-coreui:latest'], ['gemma4:26b-cloud', 'Gemma 4 (gemma4:26b-cloud) · Cloud'], ['extern:api/model','api/model · API']],
        'admin: the standard Core and the installed Cores');
      eq(await o.tab.inputValue('#personalTciCore'), '', 'admin: the standard Core chosen');
      eq(await text(o.tab, 'label[for="personalTciCore"] strong'), 'CORE DER TCIS', 'admin: the field');
      await o.tab.evaluate(() => { const b = document.getElementById('personalTciEnabled'); b.checked = false; });
      await o.tab.evaluate(() => document.getElementById('personalTciForm').requestSubmit());
      await o.tab.waitForFunction(() => /ausgeschaltet/.test(document.getElementById('personalTciHint').textContent));
      const p = o.srv.st.posts.find(x => x.file === '/api/admin.php');
      eq([p.body, p.csrf], [{enabled: false, core: ''}, 'tok-admin'], 'admin: sends the switch and the Core with the token');
      eq(await text(o.tab, '#personalTciStatus'), 'Ausgeschaltet · 3 Konten haben eine persönliche TCI · Core: Standard-Core', 'admin: the new state');
      await o.tab.evaluate(() => { document.getElementById('personalTciEnabled').checked = true; });
      await o.tab.selectOption('#personalTciCore', 'gemma4:26b-cloud');
      await o.tab.evaluate(() => document.getElementById('personalTciForm').requestSubmit());
      await o.tab.waitForFunction(() => /Core: gemma4:26b-cloud/.test(document.getElementById('personalTciStatus').textContent));
      eq(o.srv.st.posts.filter(x => x.file === '/api/admin.php').slice(-1)[0].body, {enabled: true, core: 'gemma4:26b-cloud'}, 'admin: the chosen Core is sent');
      eq(await o.tab.inputValue('#personalTciCore'), 'gemma4:26b-cloud', 'admin: and stays chosen');
      // A Core that is not installed (any more): the server refuses it and says why.
      await o.tab.evaluate(() => { const s = document.getElementById('personalTciCore'); const x = document.createElement('option');
        x.value = 'weg:latest'; x.textContent = 'weg:latest'; s.appendChild(x); s.value = 'weg:latest'; });
      await o.tab.evaluate(() => document.getElementById('personalTciForm').requestSubmit());
      await o.tab.waitForFunction(() => /nicht installiert/.test(document.getElementById('personalTciHint').textContent));
      eq(await text(o.tab, '#personalTciHint'), 'Dieser Core ist nicht installiert oder nicht freigegeben. Bitte wähle einen aus der Liste.', 'admin: a Core that is not installed is refused');
      eq(o.srv.st.admin.core, 'gemma4:26b-cloud', 'admin: nothing changed');
      await o.tab.selectOption('#personalTciCore','extern:api/model');
      await o.tab.evaluate(() => document.getElementById('personalTciForm').requestSubmit());
      await o.tab.waitForFunction(() => /Core: extern:api\/model/.test(document.getElementById('personalTciStatus').textContent));
      const apiPost=o.srv.st.posts.filter(x=>x.file==='/api/admin.php').slice(-1)[0];
      eq([apiPost.body,apiPost.csrf],[{enabled:true,core:'extern:api/model'},'tok-admin'],'admin: API choice saved via CSRF-protected endpoint');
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
