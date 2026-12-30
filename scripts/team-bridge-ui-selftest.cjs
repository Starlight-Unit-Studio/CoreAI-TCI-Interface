// CoreAI 0.9.54: the team bridge page (team.html), its Admin Core card and (0.9.57) its connect page (connect.html)
// in a real browser (Playwright).
//   node scripts/team-bridge-ui-selftest.cjs
// Serves the pages with a stand-in for api/team_bridge.php (the session path, with the answers and codes of
// api/team_bridge_api.php and api/team_bridge_store.php) and for the team_bridge_* actions of api/admin.php.
// Only synthetic test participants. Checks the page: the conversation with receipts per recipient, a message
// shown as text (never as HTML), read receipts on opening, the confirm button, sending with the CSRF header and
// a request key, a send without an answer sent again with the same key (one message on the server), the limit
// per message counted in bytes, a 429, a new conversation, participants switched off only after asking, keys
// shown once and cleared, the paused, closed and unreachable states, English, a phone without sideways
// scrolling. And the card: for the Inhaber only, the exact save body, the stop asks first, the log without text,
// English. 0.9.56: keys of hours or at most seven days, whether the access from outside is released and the
// address TCIs use (from the server, never typed in), and on the card the release after the security check,
// ended by choosing another account, impossible while the check fails. 0.9.57: connection codes for a TCI that
// signs in over MCP (shown once, at most two open, withdrawn, connections ended only after asking), the
// applications that may sign in on the card (the exact save body, the check of a document beside the entry),
// and the connect page with a stand-in for api/team_bridge_oauth.php: who asks shown as text, the code checked
// before connecting, back to the application's own callback only, refused codes, ended requests, no CoreAI
// sign-in sent, English, a phone. 0.9.62: the last sign-in attempts on the card, as text, an application
// taken over into the form without saving it, the list emptied with an empty body, English.
const {chromium} = require('playwright');
const fs = require('node:fs');
const path = require('node:path');
const assert = require('node:assert/strict');
const root = path.resolve(__dirname, '..');
const types = {'.html': 'text/html', '.css': 'text/css', '.js': 'text/javascript', '.png': 'image/png', '.woff2': 'font/woff2', '.svg': 'image/svg+xml'};
const shots = process.env.COREUI_SHOTS || '';
const XSS = '<img src=x onerror="window.__teamXss=1"><script>window.__teamXss=2</script>**fett** & Grüße';
const KEY_RE = /^ctb_[A-Za-z0-9_-]{20,}$/;

// --- The stand-in for api/team_bridge.php ------------------------------------------------------------------

function bridge(start) {
  const o = Object.assign({open: true, paused: false, limits: {body_bytes: 8192, read_max: 50, sends_per_minute: 10}, fail: null,
    level: 0, threads: true, external: false, endpoint: 'https://bridge.test.invalid/api/team_bridge.php'}, start || {});
  const t0 = '2026-12-28 10:00:00';
  const agents = [
    {agent_id: 1, alias: 'Inhaber', kind: 'person', transport: 'session', is_test: false, enabled: true, role: 'owner', last_activity_at: t0},
    {agent_id: 2, alias: 'Test Alpha', kind: 'tci', transport: 'test', is_test: true, enabled: true, role: 'member', last_activity_at: t0},
    {agent_id: 3, alias: 'Test Beta', kind: 'tci', transport: 'rest', is_test: true, enabled: true, role: 'member', last_activity_at: null},
    {agent_id: 4, alias: 'Test Gamma', kind: 'tci', transport: 'test', is_test: true, enabled: false, role: 'member', last_activity_at: null},
  ];
  const threads = [];
  const messages = [];
  const tokens = [{token_id: 11, agent_id: 2, hint: 'ctb_…a1b2', audience: 'rest', scopes: ['read', 'write', 'confirm'], state: 'active',
    created_at: t0, expires_at: '2027-01-04 10:00:00', last_used_at: null, revoked_at: null, replaced_by: null}];
  // 0.9.57: Test Alpha (a test connection) has a connection made with a code, one ended and one used code.
  const invites = [{invite_id: 31, agent_id: 2, hint: 'QRST', scopes: ['read', 'write'], grant_days: 3, state: 'used', created_at: t0,
    expires_at: '2026-12-28 10:15:00', used_at: '2026-12-28 10:03:00'}];
  const grants = [
    {connection_id: 41, agent_id: 2, client_id: 'https://client.test.invalid/oauth/client.json', client_host: 'client.test.invalid', scopes: ['read', 'write'],
      state: 'active', created_at: '2026-12-28 10:03:00', expires_at: '2026-12-31 10:03:00', last_used_at: '2026-12-28 10:20:00', revoked_at: null},
    {connection_id: 40, agent_id: 2, client_id: 'https://old.test.invalid/client.json', client_host: 'old.test.invalid', scopes: ['read'],
      state: 'reuse', created_at: t0, expires_at: '2027-01-04 10:00:00', last_used_at: null, revoked_at: '2026-12-28 10:02:00'}];
  let nextId = 100;
  if (o.threads) {
    threads.push({thread_id: 7, subject: 'Test Abstimmung', state: 'open', created_at: t0, updated_at: '2026-12-28 10:05:00', closed_at: null,
      members: [{agent_id: 1, permission: 'write'}, {agent_id: 2, permission: 'write'}, {agent_id: 3, permission: 'read'}]});
    messages.push({message_id: 21, thread_id: 7, sender: 2, body: XSS, created_at: '2026-12-28 10:01:00', request_id: 'a-1',
      receipts: {1: 'delivered', 3: 'sent'}});
    messages.push({message_id: 22, thread_id: 7, sender: 1, body: 'Erste Nachricht', created_at: '2026-12-28 10:02:00', request_id: 'web-old',
      receipts: {2: 'read', 3: 'delivered'}});
  }
  const calls = [];
  const agent = id => agents.find(a => a.agent_id === id);
  const agentOut = a => ({agent_id: a.agent_id, alias: a.alias, kind: a.kind, transport: a.transport, is_test: a.is_test, enabled: a.enabled, role: a.role});
  const threadOut = t => ({thread_id: t.thread_id, subject: t.subject, state: t.state, created_at: t.created_at, updated_at: t.updated_at, closed_at: t.closed_at,
    permission: (t.members.find(m => m.agent_id === 1) || {}).permission || 'read',
    members: t.members.map(m => Object.assign(agentOut(agent(m.agent_id)), {permission: m.permission})),
    unacknowledged: messages.filter(m => m.thread_id === t.thread_id && m.sender !== 1 && m.receipts[1] !== 'acknowledged').length});
  const stamp = state => ({state, delivered_at: state === 'sent' ? null : '2026-12-28 10:06:00', read_at: /read|acknowledged/.test(state) ? '2026-12-28 10:07:00' : null,
    acknowledged_at: state === 'acknowledged' ? '2026-12-28 10:08:00' : null});
  const messageOut = m => {
    const s = agent(m.sender);
    const out = {message_id: m.message_id, thread_id: m.thread_id, sender: {agent_id: s.agent_id, alias: s.alias, kind: s.kind}, body: m.body,
      trust: 'participant_text', reply_to_id: null, created_at: m.created_at};
    if (m.sender === 1) {
      out.request_id = m.request_id;
      out.receipts = Object.entries(m.receipts).map(([id, state]) => Object.assign({agent_id: Number(id), alias: agent(Number(id)).alias}, stamp(state)));
    } else {
      out.my_receipt = stamp(m.receipts[1] || 'sent');
    }
    return out;
  };
  const refuse = (error, status) => ({status, json: {ok: false, error}});
  const handle = (action, method, q, body) => {
    if (o.fail && (o.fail.action === action || o.fail.action === '*')) return refuse(o.fail.error, o.fail.status);
    if (!o.open) return refuse('bridge_closed', 403);
    const write = ['send', 'receipt', 'thread_open', 'thread_update', 'thread_close', 'participant_add', 'token_issue', 'token_rotate'];
    if (o.paused && write.includes(action)) return refuse('bridge_paused', 503);
    const thread = threads.find(t => t.thread_id === Number(q.thread_id));
    switch (action) {
      case 'status':
        return {json: {ok: true, bridge: {open: true, paused: o.paused, limits: o.limits, external: o.external, endpoint: o.endpoint}, me: agentOut(agents[0]),
          personal_tci: {name: "Test Dot", active: true, available: true, agent_id: agents.find(a=>a.transport==="dot")?.agent_id ?? null}, participants: agents.map(a => Object.assign(agentOut(a), {last_activity_at: a.last_activity_at}))}};
      case 'threads':
        return {json: {ok: true, threads: threads.map(threadOut)}};
      case 'messages': {
        if (!thread) return refuse('not_found', 404);
        const after = Number(q.cursor || 0);
        const limit = Number(q.limit || 50);
        const list = messages.filter(m => m.thread_id === thread.thread_id && m.message_id > after);
        const page = list.slice(0, limit);
        const last = page.length ? page[page.length - 1].message_id : null;
        return {json: {ok: true, thread_id: thread.thread_id, messages: page.map(messageOut), next_cursor: list.length > limit ? last : null,
          last_cursor: last !== null ? last : (after || null)}};
      }
      case 'send': {
        if (!thread) return refuse('not_found', 404);
        if (o.rate) return refuse('rate_limited', 429);
        if (Buffer.byteLength(body.body, 'utf8') > o.limits.body_bytes) return refuse('body_too_long', 422);
        const same = messages.find(m => m.sender === 1 && m.request_id === body.request_id);
        if (same) {
          if (same.body !== body.body || same.thread_id !== thread.thread_id) return refuse('request_id_conflict', 409);
          return {json: {ok: true, message: messageOut(same), replayed: true}};
        }
        const m = {message_id: nextId++, thread_id: thread.thread_id, sender: 1, body: body.body, created_at: '2026-12-28 10:09:00', request_id: body.request_id,
          receipts: Object.fromEntries(thread.members.filter(x => x.agent_id !== 1).map(x => [x.agent_id, 'sent']))};
        messages.push(m);
        // The message is kept, but the answer is lost on the way back.
        if (o.lose) { o.lose = false; return refuse('temporarily_unavailable', 503); }
        return {status: 201, json: {ok: true, message: messageOut(m), replayed: false}};
      }
      case 'receipt': {
        const m = messages.find(x => x.message_id === Number(q.message_id));
        if (!m) return refuse('not_found', 404);
        if (m.sender === 1) return refuse('own_message', 422);
        const order = ['sent', 'delivered', 'read', 'acknowledged'];
        const now = m.receipts[1] || 'sent';
        const next = order.indexOf(body.status) > order.indexOf(now) ? body.status : now;
        m.receipts[1] = next;
        return {json: Object.assign({ok: true, message_id: m.message_id}, stamp(next), {replayed: next === now})};
      }
      case 'thread_open':
      case 'thread_update': {
        const members = [...body.members];
        if (body.dot_permission) {
          let dot = agents.find(a=>a.transport==='dot');
          if (!dot) { dot={agent_id:nextId++,alias:'Test Dot',kind:'tci',transport:'dot',is_test:false,enabled:true,role:'member',last_activity_at:null}; agents.push(dot); }
          members.push({agent_id:dot.agent_id,permission:body.dot_permission});
        }
        if (action==='thread_update') {
          if (!thread) return refuse('not_found',404);
          if (thread.state!=='open') return refuse('thread_closed',409);
          thread.subject=body.subject; thread.members=[{agent_id:1,permission:'write'},...members];
          return {json:{ok:true,thread:threadOut(thread)}};
        }
        const t = {thread_id: nextId++, subject: body.subject, state: 'open', created_at: '2026-12-28 10:10:00', updated_at: '2026-12-28 10:10:00', closed_at: null,
          members: [{agent_id: 1, permission: 'write'}].concat(members)};
        threads.unshift(t);
        return {status: 201, json: {ok: true, thread: threadOut(t)}};
      }
      case 'thread_close':
        if (!thread) return refuse('not_found', 404);
        thread.state = 'closed';
        thread.closed_at = '2026-12-28 10:11:00';
        return {json: {ok: true, thread: threadOut(thread)}};
      case 'participant_add': {
        if (agents.some(a => a.alias.toLowerCase() === String(body.alias).toLowerCase())) return refuse('alias_taken', 409);
        const a = {agent_id: nextId++, alias: body.alias, kind: 'tci', transport: body.transport, is_test: body.transport === 'test' || body.is_test,
          enabled: true, role: 'member', last_activity_at: null};
        agents.push(a);
        return {status: 201, json: {ok: true, participant: agentOut(a)}};
      }
      case 'participant_state': {
        const a = agent(Number(q.agent_id));
        if (!a) return refuse('unknown_participant', 404);
        a.enabled = body.enabled;
        return {json: {ok: true, participant: agentOut(a)}};
      }
      case 'tokens':
        return {json: {ok: true, tokens: tokens.filter(k => k.agent_id === Number(q.agent_id))}};
      case 'token_issue': {
        const active = tokens.filter(k => k.agent_id === Number(q.agent_id) && k.state === 'active');
        if (active.length >= 2) return refuse('token_limit', 409);
        const raw = 'ctb_' + 'Kx7' + String(nextId).padStart(4, '0') + 'secretPartOnlyOnce_' + nextId;
        const k = {token_id: nextId++, agent_id: Number(q.agent_id), hint: 'ctb_…' + raw.slice(-4), audience: 'rest', scopes: body.scopes, state: 'active',
          created_at: '2026-12-28 10:12:00', expires_at: '2027-01-04 10:12:00', last_used_at: null, revoked_at: null, replaced_by: null};
        tokens.push(k);
        o.issued = (o.issued || []).concat(raw);
        return {status: 201, json: {ok: true, token: raw, token_info: k}};
      }
      case 'token_revoke': {
        const k = tokens.find(x => x.token_id === Number(q.token_id));
        if (!k) return refuse('not_found', 404);
        k.state = 'revoked';
        k.revoked_at = '2026-12-28 10:13:00';
        return {json: {ok: true, token: k}};
      }
      // 0.9.57: as api/team_bridge_oauth_store.php: codes only for a TCI that signs in over MCP (or a test one).
      case 'connections':
        return {json: {ok: true, invites: invites.filter(i => i.agent_id === Number(q.agent_id)), connections: grants.filter(g => g.agent_id === Number(q.agent_id))}};
      case 'connect_code': {
        const a = agent(Number(q.agent_id));
        if (!a) return refuse('not_found', 404);
        if (o.paused) return refuse('bridge_paused', 503);
        if (!['mcp', 'test'].includes(a.transport)) return refuse('invalid_participant', 422);
        if (Object.keys(body).sort().join(',') !== 'days,scopes' || ![1, 3, 7].includes(body.days)) return refuse('invalid_ttl', 422);
        if (invites.filter(i => i.agent_id === a.agent_id && i.state === 'open').length >= 2) return refuse('invite_limit', 409);
        const code = ['H3NB-TV8Y-CD5E', 'R2SL-MG6K-UF7A', 'W9QE-ZP4J-XB2N'][(o.codes || []).length];
        const i = {invite_id: nextId++, agent_id: a.agent_id, hint: code.slice(0, 4), scopes: body.scopes, grant_days: body.days, state: 'open',
          created_at: '2026-12-28 10:30:00', expires_at: '2026-12-28 10:45:00', used_at: null};
        invites.unshift(i);
        o.codes = (o.codes || []).concat(code);
        return {status: 201, json: {ok: true, code, invite: i}};
      }
      case 'connect_code_revoke': {
        const i = invites.find(x => x.invite_id === Number(q.invite_id));
        if (!i) return refuse('not_found', 404);
        const replayed = i.state !== 'open';
        if (!replayed) i.state = 'revoked';
        return {json: {ok: true, invite: i, replayed}};
      }
      case 'disconnect': {
        const g = grants.find(x => x.connection_id === Number(q.connection_id));
        if (!g) return refuse('not_found', 404);
        const replayed = g.state !== 'active';
        if (!replayed) { g.state = 'revoked'; g.revoked_at = '2026-12-28 10:31:00'; }
        return {json: {ok: true, connection: g, replayed}};
      }
      default:
        return refuse('unknown_action', 404);
    }
  };
  return {o, calls, agents, threads, messages, tokens, invites, grants, handle};
}

// --- The stand-in for the team_bridge_* actions of api/admin.php ---------------------------------------------

function admin(start) {
  const ready = [
    {id: 'https_address', required: true, ok: true}, {id: 'account_ready', required: true, ok: true},
    {id: 'short_keys', required: true, ok: true, active: 1, long: 0, max_days: 7}, {id: 'limits', required: false, ok: true, looser: []},
    {id: 'request_https', required: false, ok: true}, {id: 'request_host', required: false, ok: false}, {id: 'second_factor', required: false, ok: false},
  ];
  const box = Object.assign({accounts: [1], paused: false, limits: {body_bytes: 8192, read_max: 50, sends_per_minute: 10}, valid: true, fail: 0,
    external: false, check: {ready: true, items: ready, endpoint: 'https://bridge.test.invalid/api/team_bridge.php'},
    // 0.9.57: the applications that may sign in (api/team_bridge_oauth_store.php coreui_team_bridge_oauth_admin_state).
    oauth: {available: true, urls: {issuer: 'https://bridge.test.invalid', authorize: 'https://bridge.test.invalid/oauth/authorize',
      token: 'https://bridge.test.invalid/oauth/token', resource: 'https://bridge.test.invalid/mcp',
      as_metadata: 'https://bridge.test.invalid/.well-known/oauth-authorization-server',
      resource_metadata: 'https://bridge.test.invalid/.well-known/oauth-protected-resource/mcp'},
    clients: [{client_id: 'https://client.test.invalid/oauth/client.json', redirect_uris: ['https://client.test.invalid/callback']}],
    max_clients: 4, max_redirects: 4, cert_ca_max: 4, active_connections: 1, attempts_days: 7,
    // 0.9.62: the last sign-in attempts, newest first (coreui_team_bridge_oauth_attempts); the times are UTC.
    attempts: [
      {step: 'token', client_id: 'https://client.test.invalid/oauth/client.json', redirect_uri: '', result: 'issued', detail: '', resource: '',
        first: '2026-12-28T09:09:00Z', last: '2026-12-28T09:09:00Z', count: 1, listed: true},
      {step: 'authorize', client_id: 'https://stranger.test.invalid/<b>client</b>.json', redirect_uri: 'https://stranger.test.invalid/cb',
        result: 'client_not_listed', detail: '', resource: '', first: '2026-12-28T09:05:00Z', last: '2026-12-28T09:08:00Z', count: 2, listed: false},
      {step: 'authorize', client_id: 'https://client.test.invalid/oauth/client.json', redirect_uri: 'https://client.test.invalid/other',
        result: 'callback_not_accepted', detail: '', resource: '', first: '2026-12-28T09:07:00Z', last: '2026-12-28T09:07:00Z', count: 1, listed: true},
      {step: 'authorize', client_id: 'https://secret.test.invalid/client.json', redirect_uri: 'https://secret.test.invalid/cb',
        result: 'document_refused', detail: 'document_secret', resource: '', first: '2026-12-28T09:06:00Z', last: '2026-12-28T09:06:00Z', count: 1, listed: false},
      {step: 'authorize', client_id: 'https://client.test.invalid/oauth/client.json', redirect_uri: 'https://client.test.invalid/callback',
        result: 'invalid_target', detail: '<i>resource is not this server</i>', resource: 'https://elsewhere.test.invalid/mcp',
        first: '2026-12-28T09:04:00Z', last: '2026-12-28T09:04:00Z', count: 1, listed: true},
      {step: 'connect', client_id: 'https://client.test.invalid/oauth/client.json', redirect_uri: 'https://client.test.invalid/callback',
        result: 'declined', detail: '', resource: '', first: '2026-12-28T09:03:00Z', last: '2026-12-28T09:03:00Z', count: 1, listed: true}]},
    documents: {
      'https://client.test.invalid/oauth/client.json': {ok: true, client_id: 'https://client.test.invalid/oauth/client.json', client_name: '<b>Test-Client</b>',
        auth_method: 'private_key_jwt', document_redirect_uris: ['https://client.test.invalid/callback', 'https://client.test.invalid/other']},
      'https://secret.test.invalid/client.json': {ok: false, problem: 'document_secret'}}}, start || {});
  const state = () => ({
    setting: {valid: box.valid, accounts: box.accounts, paused: box.paused, limits: box.limits, external: box.external},
    external_check: box.check,
    defaults: {body_bytes: 8192, read_max: 50, sends_per_minute: 10},
    bounds: {body_bytes: [512, 32768], read_max: [1, 200], sends_per_minute: [1, 120]},
    accounts: [{user_id: 1, username: 'inhaber'}, {user_id: 5, username: '<b>konto-fünf</b>'}],
    participants: box.accounts.length ? [
      {agent_id: 1, alias: 'Inhaber', kind: 'person', transport: 'session', is_test: false, enabled: true, role: 'owner'},
      {agent_id: 2, alias: 'Test Alpha', kind: 'tci', transport: 'test', is_test: true, enabled: true, role: 'member'},
      {agent_id: 3, alias: 'Test Beta', kind: 'tci', transport: 'rest', is_test: true, enabled: false, role: 'member'},
    ] : [],
    log: box.accounts.length ? [
      {log_id: 9, agent_id: 3, alias: 'Test Beta', action: 'message_send', resource: 'thread', resource_id: 7, result: 'refused', reason: 'rate_limited', occurred_at: '2026-12-28 10:04:00'},
      {log_id: 8, agent_id: 2, alias: 'Test Alpha', action: 'receipt', resource: 'message', resource_id: 21, result: 'replayed', reason: '', occurred_at: '2026-12-28 10:03:00'},
      {log_id: 7, agent_id: 99, alias: null, action: 'token_use', resource: '', resource_id: null, result: 'refused', reason: 'token_revoked', occurred_at: '2026-12-28 10:02:00'},
      {log_id: 6, agent_id: 1, alias: 'Inhaber', action: 'message_send', resource: 'thread', resource_id: 7, result: 'ok', reason: '', occurred_at: '2026-12-28 10:01:00'},
    ] : [],
    log_counts: box.accounts.length ? {ok: 1, replayed: 1, refused: 2} : {ok: 0, replayed: 0, refused: 0},
  });
  const handle = (action, body) => {
    if (box.fail) return {status: box.fail, json: {ok: false, error: 'team_bridge_unavailable', csrf_token: 'tok-tb'}};
    if (action === 'team_bridge_settings') return {json: {ok: true, team_bridge: state(), team_bridge_oauth: box.oauth, csrf_token: 'tok-tb'}};
    if (action === 'team_bridge_oauth_check') {
      if (Object.keys(body).join(',') !== 'client_id') return {status: 422, json: {ok: false, error: 'invalid_settings', csrf_token: 'tok-tb'}};
      const found = box.documents[body.client_id] || {ok: false, problem: 'document_unreadable'};
      const listed = box.oauth.clients.some(c => c.client_id === body.client_id);
      return {json: {ok: true, check: Object.assign({listed}, found), csrf_token: 'tok-tb'}};
    }
    if (action === 'team_bridge_oauth_attempts_clear') {
      if (Object.keys(body).length) return {status: 422, json: {ok: false, error: 'invalid_settings', csrf_token: 'tok-tb'}};
      box.oauth = Object.assign({}, box.oauth, {attempts: []});
      return {json: {ok: true, team_bridge_oauth: box.oauth, csrf_token: 'tok-tb'}};
    }
    if (action === 'team_bridge_oauth_save') {
      const list = body.clients;
      // 0.9.58: an entry may carry a client certificate rule, exactly its two fields.
      const good = Object.keys(body).join(',') === 'clients' && Array.isArray(list) && list.length <= 4 && list.every(c => (Object.keys(c).sort().join(',') === 'client_id,redirect_uris'
        || (Object.keys(c).sort().join(',') === 'cert,client_id,redirect_uris' && c.cert && Object.keys(c.cert).sort().join(',') === 'ca,dns_name'
          && typeof c.cert.dns_name === 'string' && typeof c.cert.ca === 'string'))
        && /^https:\/\//.test(c.client_id) && Array.isArray(c.redirect_uris) && c.redirect_uris.length >= 1 && c.redirect_uris.length <= 4);
      if (!good) return {status: 422, json: {ok: false, error: 'invalid_settings', csrf_token: 'tok-tb'}};
      box.oauth = Object.assign({}, box.oauth, {clients: list});
      return {json: {ok: true, team_bridge_oauth: box.oauth, csrf_token: 'tok-tb'}};
    }
    if (action !== 'team_bridge_save') return {status: 404, json: {ok: false, error: 'unknown_action'}};
    const tb = body.team_bridge || {};
    const keys = Object.keys(tb).sort().join(',');
    if (keys !== 'account_id,limits,paused' && keys !== 'account_id,external,limits,paused') return {status: 422, json: {ok: false, error: 'invalid_settings', csrf_token: 'tok-tb'}};
    // As api/team_bridge_store.php: without the field the release stays for the same account; never without the check.
    const same = tb.account_id !== null && box.accounts.length === 1 && box.accounts[0] === tb.account_id;
    const external = tb.account_id !== null && ('external' in tb ? tb.external === true : box.external && same);
    if (external && !box.check.ready) return {status: 422, json: {ok: false, error: 'security_check_failed', csrf_token: 'tok-tb'}};
    box.external = external;
    box.accounts = tb.account_id === null ? [] : [tb.account_id];
    box.paused = tb.paused;
    box.limits = tb.limits;
    box.valid = true;
    return {json: {ok: true, team_bridge: state(), csrf_token: 'tok-tb'}};
  };
  return {box, handle};
}

// --- 0.9.57: the stand-in for the connect page's steps of api/team_bridge_oauth.php ---------------------------
// As api/team_bridge_oauth_server.php coreui_team_bridge_oauth_connect: the sealed request checked on every
// step, the code read as the store reads it (case, spaces and dashes do not matter), wrong codes counted, the
// way back always the client's callback with state and iss.

const SEALED = 'czE6' + 'A'.repeat(1200) + '_-x';
const CODE = 'K7M2-PQ4R-WX9Z';
function connect(start) {
  const o = Object.assign({request: SEALED, code: CODE, tries: 0, maxTries: 5, used: false, pending: null, expired: false,
    client: {name: '<img src=x onerror="window.__connectXss=1">Test-Client & Co', host: 'client.test.invalid', client_id: 'https://client.test.invalid/oauth/client.json'},
    callback: 'https://client.test.invalid/callback', state: 'st-123', asks: ['read', 'write'], refresh: true, participant: 'Test Alpha',
    scopes: ['read', 'write'], days: 3}, start || {});
  const calls = [];
  const iss = '&iss=' + encodeURIComponent('http://coreui.test');
  const handle = (step, body) => {
    const keys = Object.keys(body || {});
    if (keys.some(k => k !== 'request' && k !== 'code')) return {status: 422, json: {ok: false, error: 'unknown_field'}};
    if (o.pending && step === 'pending') return {status: o.pending.status, json: {ok: false, error: o.pending.error}};
    if (o.expired) return {status: 410, json: {ok: false, error: 'request_expired'}};
    if (body.request !== o.request || o.used) return {status: 409, json: {ok: false, error: 'request_invalid'}};
    if (step === 'deny') return {json: {ok: true, redirect: o.callback + '?error=access_denied&error_description=the+connection+was+not+confirmed&state=' + o.state + iss}};
    if (step === 'pending') return {json: {ok: true, client: o.client, redirect_host: 'client.test.invalid', asks: o.asks, refresh: o.refresh,
      resource: 'http://coreui.test/mcp'}};
    if (o.tries >= o.maxTries) return {status: 429, json: {ok: false, error: 'too_many_attempts'}};
    const typed = String(body.code || '').replace(/[\s-]+/g, '').toUpperCase();
    if (typed !== o.code.replace(/-/g, '')) { o.tries++; return {status: 403, json: {ok: false, error: 'invalid_code'}}; }
    if (step === 'preview') return {json: {ok: true, participant: o.participant, scopes: o.scopes, days: o.days, refresh: o.refresh}};
    if (step === 'approve') { o.used = true; return {json: {ok: true, redirect: o.callback + '?code=def50200abc&state=' + o.state + iss}}; }
    return {status: 404, json: {ok: false, error: 'unknown_action'}};
  };
  return {o, calls, handle};
}

function server(level, bridgeStart, adminStart, connectStart) {
  const b = bridge(bridgeStart);
  const a = admin(adminStart);
  const c = connect(connectStart);
  const adminCalls = [];
  const api = {
    'auth.php': () => ({ok: true, user_id: 1, username: 'inhaber', display_name: 'Inhaber', permission_level: level, is_guest: false, csrf_token: 'tok-team', avatars: {}}),
    'profile.php': () => ({ok: true, csrf_token: 'tok', profile: {display_name: 'Inhaber', assistant_name: 'Mara', avatars: {}}}),
    'user_settings.php': () => ({ok: true, csrf_token: 'tok', default_model: 'ember-coreui:latest', default_label: 'TCI: Mara Normal',
      core_label: 'TCI: Mara Normal', permission_level: level, settings: {system_prompt: '', memory_enabled: true, thinking_enabled: true,
        memory_limit: 16, num_predict: 6500, temperature: 1, provider: 'local', model_override: '', num_ctx: null},
      limits: {system_prompt_chars: 6000, num_ctx_choices: [4096, 8192], num_ctx_available: true}, external: {enabled: false, configured: false}}),
    'knowledge.php': () => ({ok: true, csrf_token: 'tok', sources: [], totals: {sources: 0, chunks: 0, global_chunks: 0}}),
    'memories.php': () => ({ok: true, items: []}),
    'health.php': () => ({ok: true, version: '0.9.54', model: 'ember-coreui:latest', checks: {database: true, schema: true, ollama: true, storage: true}}),
    'account_security.php': () => ({ok: true, sessions: []}),
    'update.php': () => ({ok: true, running: false, state: 'idle', phase: '', version: '0.9.54'}),
  };
  const route = async r => {
    const req = r.request();
    const url = new URL(req.url());
    const rel = decodeURIComponent(url.pathname.replace(/^\//, ''));
    if (rel.startsWith('api/')) {
      const key = rel.slice(4);
      const action = url.searchParams.get('action') || '';
      const body = req.method() === 'POST' ? JSON.parse(req.postData() || '{}') : null;
      const csrf = req.headers()['x-coreui-csrf'] || '';
      if (key === 'team_bridge.php') {
        const q = Object.fromEntries(url.searchParams.entries());
        b.calls.push({action, method: req.method(), query: q, body, csrf});
        const answer = b.handle(action, req.method(), q, body || {});
        return r.fulfill({status: answer.status || 200, json: answer.json});
      }
      if (key === 'team_bridge_oauth.php') {
        const step = url.searchParams.get('step') || '';
        const headers = req.headers();
        c.calls.push({step, method: req.method(), body, raw: req.postData(), cookie: headers.cookie || '', origin: headers.origin || '',
          referer: headers.referer || '', type: headers['content-type'] || '', query: url.search});
        if (req.method() !== 'POST') return r.fulfill({status: 405, json: {ok: false, error: 'method_not_allowed'}});
        const answer = c.handle(step, body || {});
        return r.fulfill({status: answer.status || 200, json: answer.json});
      }
      if (key === 'admin.php' && /^team_bridge_/.test(action)) {
        adminCalls.push({action, method: req.method(), body, csrf});
        if (level !== 0) return r.fulfill({status: 403, json: {ok: false, error: 'owner_only'}});
        const answer = a.handle(action, body || {});
        return r.fulfill({status: answer.status || 200, json: answer.json});
      }
      if (key === 'admin.php' && /^(mail_|websearch_|deep_research_|browser_task_)/.test(action)) return r.fulfill({status: 403, json: {ok: false, error: 'owner_only'}});
      if (key === 'admin.php' && action === 'appearance') return r.fulfill({json: {ok: true, csrf_token: 'tok', appearance: {login_layout: 'stage', welcome_greeting: ''}}});
      if (key === 'admin.php') return r.fulfill({json: {ok: true, csrf_token: 'tok', settings: {}, stats: {}, items: [], models: [], grants: {}, runs: [], run: null}});
      return r.fulfill({json: api[key] ? api[key](url) : {ok: true}});
    }
    const file = path.join(root, rel || 'index.html');
    if (!file.startsWith(root) || !fs.existsSync(file) || fs.statSync(file).isDirectory()) return r.fulfill({status: 404, body: ''});
    return r.fulfill({contentType: types[path.extname(file)] || 'application/octet-stream', body: fs.readFileSync(file)});
  };
  return {b, a, c, adminCalls, route};
}

async function open(browser, target, level, bridgeStart, adminStart, options) {
  const o = options || {};
  const srv = server(level, bridgeStart, adminStart, o.connect);
  // A German browser in Berlin: fixed texts and a fixed local time.
  const contextOptions = o.device ? Object.assign({}, o.device) : {viewport: o.viewport || {width: 1280, height: 860}};
  const context = await browser.newContext(Object.assign(contextOptions, {locale: 'de-DE', timezoneId: 'Europe/Berlin'}));
  if (o.lang) {
    await context.addInitScript(lang => {
      try { localStorage.setItem('emberCoreUI.preferences.v1', JSON.stringify({uiLanguage: lang})); } catch (e) { /* no storage */ }
    }, o.lang);
  }
  // 0.9.57: a CoreAI sign-in in the browser, which the connect page must never send.
  await context.addCookies([{name: 'EMBERSESSID', value: 'signed-in-session', domain: 'coreui.test', path: '/', httpOnly: true}]);
  const page = await context.newPage();
  const errors = [];
  page.on('pageerror', error => errors.push(error.message));
  await page.route('http://coreui.test/**', route => srv.route(route));
  // The application the connect page sends the browser back to.
  srv.back = [];
  await page.route('https://client.test.invalid/**', route => {
    srv.back.push(route.request().url());
    return route.fulfill({contentType: 'text/html', body: '<!DOCTYPE html><title>back</title><p id="back">back</p>'});
  });
  await page.goto('http://coreui.test/' + target);
  return {page, srv, errors, context};
}

const clean = t => String(t || '').replace(/\s+/g, ' ').trim();
const text = (page, s) => page.textContent(s).then(clean);
async function waitText(page, s, pattern) {
  await page.waitForFunction(([q, p]) => { const el = document.querySelector(q); return !!el && new RegExp(p).test(el.textContent); }, [s, pattern.source]);
  return text(page, s);
}
async function until(fn, what) {
  for (let i = 0; i < 80; i++) { if (await fn()) return; await new Promise(r => setTimeout(r, 50)); }
  assert.fail('timed out: ' + what);
}
const of = (srv, action) => srv.b.calls.filter(c => c.action === action);
const bubbles = page => page.$$eval('#teamMessages .team-message', l => l.map(li => ({
  id: li.getAttribute('data-message-id'), mine: li.classList.contains('mine'),
  body: li.querySelector('.team-bubble').textContent, receipts: (li.querySelector('.team-receipts') || {}).textContent || ''})));
// Visible text outside what people wrote, for the check that no German is left in English.
const ownWords = page => page.evaluate(() => {
  const out = [];
  const walk = n => {
    if (n.nodeType === 3) { out.push(n.nodeValue); return; }
    if (n.nodeType !== 1 || n.hasAttribute('data-no-translate') || /^(SCRIPT|STYLE|svg)$/i.test(n.tagName) || n.hidden) return;
    if (n.tagName === 'INPUT' || n.tagName === 'TEXTAREA') out.push(n.getAttribute('placeholder') || '');
    if (n.getAttribute('aria-label')) out.push(n.getAttribute('aria-label'));
    for (const c of n.childNodes) walk(c);
  };
  walk(document.body);
  return out.join(' ').replace(/\s+/g, ' ');
});
const GERMAN = /[äöüÄÖÜß]|\b(Teilnehmer|Unterhaltung|Unterhaltungen|Schlüssel|Nachricht|Gültig|Zuletzt|Konto|Bestätigen|BESTÄTIGEN|Lesen|Schreiben|Eingeschaltet|Abgeschaltet|Offen|Geschlossen|Gelesen|Zugestellt|Ausstehend|Bereiche|Einstellungen|Protokolle|Testverbindung|Testteilnehmer|Noch|nie|Wird|und|der|die|das)\b/;

(async () => {
  const browser = await chromium.launch({headless: true, executablePath: process.env.PW_CHROMIUM_PATH || undefined, args: ['--no-sandbox']});
  try {
    // 1. The Inhaber's account, the bridge open: the first open conversation is shown.
    let {page, srv, errors, context} = await open(browser, 'team.html', 0);
    await waitText(page, '#teamTitle', /Test Abstimmung/);
    assert.equal(await text(page, '#teamSubtitle'), '3 Teilnehmer · Offen');
    assert.equal(await page.isHidden('#teamBanner'), true, 'no banner while the bridge is open');
    assert.equal(await page.getAttribute('#teamTitle', 'data-no-translate'), '', 'the subject stays as written');
    assert.deepEqual(await page.$$eval('#teamMembers .team-member', l => l.map(x => x.textContent.replace(/\s+/g, ' ').trim())),
      ['Du', 'Test AlphaTest', 'Test BetaTest · Lesen']);
    assert.equal(await page.isVisible('#teamMembers button'), true, 'the conversation can be closed');
    let list = await bubbles(page);
    assert.deepEqual(list.map(m => [m.id, m.mine]), [['21', false], ['22', true]]);
    // A message is the participant's text: written as text, never run as HTML.
    assert.equal(list[0].body, XSS);
    assert.equal(await page.$$eval('#teamMessages img, #teamMessages script, #teamMessages b', l => l.length), 0, 'no element from a message');
    assert.equal(await page.evaluate(() => window.__teamXss), undefined, 'nothing from a message ran');
    assert.equal(await page.getAttribute('#teamMessages .team-message.theirs .team-bubble', 'data-no-translate'), '');
    assert.equal(await text(page, '#teamMessages .team-message.theirs .team-sender'), 'Test AlphaTest');
    // The own message: a state per recipient.
    assert.equal(clean(list[1].receipts), 'Test Alpha: Gelesen · Test Beta: Zugestellt');
    assert.deepEqual(await page.$$eval('#teamMessages .mine [data-receipt]', l => l.map(x => x.getAttribute('data-receipt'))), ['read', 'delivered']);
    // Opening reported the other participant's message as read, with the token of auth.php.
    await until(() => of(srv, 'receipt').length === 1, 'the read receipt');
    let receipt = of(srv, 'receipt')[0];
    assert.deepEqual([receipt.method, receipt.query.message_id, receipt.body, receipt.csrf], ['POST', '21', {status: 'read'}, 'tok-team']);
    assert.equal(srv.b.messages[0].receipts[1], 'read');
    await page.waitForSelector('#teamMessages .theirs .team-receipts button');
    assert.equal(await text(page, '#teamMessages .theirs .team-receipts button'), 'BESTÄTIGEN');
    await page.click('#teamMessages .theirs .team-receipts button');
    assert.equal(await waitText(page, '#teamMessages .theirs .team-receipts', /bestätigt/), 'Von dir bestätigt');
    assert.deepEqual(of(srv, 'receipt').map(c => c.body.status), ['read', 'acknowledged']);
    assert.equal(srv.b.messages[0].receipts[1], 'acknowledged');
    // Reading changes nothing on the server: only the receipts above were POSTs.
    assert.deepEqual([...new Set(srv.b.calls.filter(c => c.method === 'POST').map(c => c.action))], ['receipt']);
    assert.ok(of(srv, 'messages').every(c => c.method === 'GET' && c.query.limit === '50'), 'pages of 50');

    // Sending: with the CSRF header and a request key of its own.
    assert.equal(await page.getAttribute('#teamInput', 'placeholder'), 'Schreibe eine Nachricht an Test Abstimmung');
    await page.fill('#teamInput', 'Zeile eins');
    await page.press('#teamInput', 'Shift+Enter');
    await page.type('#teamInput', 'Zeile zwei');
    assert.equal(of(srv, 'send').length, 0, 'Shift+Enter makes a new line, it does not send');
    await page.press('#teamInput', 'Enter');
    await until(() => of(srv, 'send').length === 1, 'the send');
    let sent = of(srv, 'send')[0];
    assert.equal(sent.csrf, 'tok-team');
    assert.equal(sent.query.thread_id, '7');
    assert.deepEqual(Object.keys(sent.body).sort(), ['body', 'request_id'], 'no sender, no account in a send');
    assert.equal(sent.body.body, 'Zeile eins\nZeile zwei');
    assert.match(sent.body.request_id, /^web-[0-9a-f]{24}$/);
    // The answer came: the field is empty and the message carries the server's number.
    await page.waitForFunction(() => document.getElementById('teamInput').value === ''
      && document.querySelectorAll('#teamMessages .team-message').length === 3
      && document.querySelector('#teamMessages .team-message:last-child').getAttribute('data-message-id') === '100');
    list = await bubbles(page);
    assert.equal(list[2].body, 'Zeile eins\nZeile zwei');
    assert.equal(clean(list[2].receipts), 'Test Alpha: Ausstehend · Test Beta: Ausstehend');

    // A send whose answer got lost: sent again with the same key, the server keeps one message.
    srv.b.o.lose = true;
    await page.fill('#teamInput', 'Zweiter Versuch');
    await page.click('#teamSend');
    assert.equal(await waitText(page, '#teamComposerHint', /Keine Antwort/), 'Keine Antwort vom Server. Erneut senden schickt dieselbe Nachricht, nicht eine zweite.');
    assert.match(await text(page, '#teamMessages .team-message:last-child .team-meta'), /Nicht gesendet$/);
    assert.equal(await page.inputValue('#teamInput'), 'Zweiter Versuch', 'the text stays for the next try');
    await page.click('#teamSend');
    assert.equal(await waitText(page, '#teamComposerHint', /Schon gesendet/), 'Schon gesendet; die Nachricht steht nur einmal in der Unterhaltung.');
    const tries = of(srv, 'send').slice(1);
    assert.equal(tries.length, 2);
    assert.equal(tries[0].body.request_id, tries[1].body.request_id, 'the same key on the second try');
    assert.notEqual(tries[0].body.request_id, sent.body.request_id, 'a new message has a new key');
    assert.equal(srv.b.messages.filter(m => m.body === 'Zweiter Versuch').length, 1, 'one message on the server');
    list = await bubbles(page);
    assert.equal(list.filter(m => m.body === 'Zweiter Versuch').length, 1, 'shown once');
    assert.equal(await page.$$eval('#teamMessages .team-meta', l => l.filter(x => /Nicht gesendet|Wird gesendet/.test(x.textContent)).length), 0);

    // A text over the limit never leaves the page; the limit counts bytes, not letters.
    let before = of(srv, 'send').length;
    await page.fill('#teamInput', 'ä'.repeat(4097));
    await page.click('#teamSend');
    assert.equal(await text(page, '#teamComposerHint'), 'Die Nachricht ist zu lang.');
    assert.equal(of(srv, 'send').length, before, '8194 bytes in 4097 letters stay here');
    await page.fill('#teamInput', 'ä'.repeat(4096));
    await page.click('#teamSend');
    await until(() => of(srv, 'send').length === before + 1, 'exactly 8192 bytes go');
    await page.waitForFunction(() => document.getElementById('teamInput').value === '');

    // Too many in a minute: the server's 429 is named, the text stays.
    srv.b.o.rate = true;
    await page.fill('#teamInput', 'Noch eine');
    await page.click('#teamSend');
    assert.equal(await waitText(page, '#teamComposerHint', /Minute/), 'Zu viele Nachrichten in einer Minute. Bitte kurz warten.');
    assert.equal(await page.inputValue('#teamInput'), 'Noch eine');
    assert.equal(await page.isDisabled('#teamSend'), false, 'it can be sent again later');
    srv.b.o.rate = false;

    // The conversations: the list and a new one with a writing and a reading participant.
    await page.click('#teamThreadsButton');
    await page.waitForSelector('#teamThreads:not([hidden])');
    assert.equal(await page.getAttribute('#teamThreadsButton', 'aria-expanded'), 'true');
    // Opening the list asks again: the confirmed message no longer counts.
    await until(async () => of(srv, 'threads').length >= 2, 'the list asked again');
    assert.equal(await waitText(page, '#teamThreadList li', /^(?![\s\S]*unbestätigt)/), 'Test Abstimmung3 Teilnehmer · OffenZuletzt: 28.12.2026, 10:05 Uhr');
    await page.click('#teamNewThreadButton');
    await page.waitForSelector('#teamNewThread:not([hidden])');
    assert.deepEqual(await page.$$eval('#teamNewMembers select[data-agent]', l => l.map(x => [x.getAttribute('data-agent'), x.disabled])),
      [['2', false], ['3', false], ['4', true]], 'a switched-off participant cannot be chosen');
    assert.deepEqual(await page.$$eval('#teamNewMembers select[data-agent="2"] option', l => l.map(x => [x.value, x.textContent])),
      [['', 'Nicht dabei'], ['read', 'Nur lesen'], ['send', 'Nur schreiben'], ['write', 'Lesen und schreiben']], 'the write membership also allows reading');
    before = srv.b.calls.length;
    await page.fill('#teamNewSubject', 'Zweite Runde');
    await page.click('#teamNewThreadSave');
    assert.equal(await text(page, '#teamNewThreadHint'), 'Bitte mindestens einen eingeschalteten Teilnehmer wählen.');
    assert.equal(srv.b.calls.length, before, 'no conversation without a participant');
    await page.selectOption('#teamNewMembers select[data-agent="2"]', 'write');
    await page.selectOption('#teamNewMembers select[data-agent="3"]', 'read');
    await page.click('#teamNewThreadSave');
    await waitText(page, '#teamTitle', /Zweite Runde/);
    assert.deepEqual(of(srv, 'thread_open')[0].body, {subject: 'Zweite Runde', members: [{agent_id: 2, permission: 'write'}, {agent_id: 3, permission: 'read'}]});
    assert.equal(await text(page, '#teamSubtitle'), '3 Teilnehmer · Offen');
    assert.equal(await page.isVisible('#teamChat'), true);
    assert.equal(await page.$$eval('#teamMessages .team-message', l => l.length), 0);

    // Closing a conversation asks first.
    let asked = [];
    page.once('dialog', d => { asked.push(d.message()); d.dismiss(); });
    await page.click('#teamMembers button');
    await page.waitForTimeout(100);
    assert.equal(of(srv, 'thread_close').length, 0, 'no means no');
    page.once('dialog', d => { asked.push(d.message()); d.accept(); });
    await page.click('#teamMembers button');
    await waitText(page, '#teamSubtitle', /Geschlossen/);
    assert.deepEqual(asked, Array(2).fill('Diese Unterhaltung schließen? Danach schreibt niemand mehr hinein; lesen bleibt möglich.'));
    assert.equal(await page.isVisible('#teamClosedNote'), true);
    assert.equal(await page.isVisible('#teamComposer'), false, 'no field in a closed conversation');

    // The participants: no online display, the last access only.
    await page.click('#teamPeopleButton');
    await page.waitForSelector('#teamPeople:not([hidden])');
    const rows = await page.$$eval('#teamPeopleList > li', l => l.map(li => li.querySelector('.team-row-main').textContent.replace(/\s+/g, ' ').trim()));
    assert.deepEqual(rows, [
      'Du InhaberKonto · Angemeldetes Konto · Eingeschaltet',
      'Test AlphaTCI · Testverbindung · Testteilnehmer · EingeschaltetZuletzt aktiv: 28.12.2026, 10:00 Uhr',
      'Test BetaTCI · REST-Schlüssel · Testteilnehmer · EingeschaltetNoch nie verbunden',
      'Test GammaTCI · Testverbindung · Testteilnehmer · AbgeschaltetNoch nie verbunden',
    ]);
    assert.doesNotMatch(await text(page, '#teamPeopleList'), /online|verbunden(?<!nie verbunden)/i, 'online is never claimed');
    assert.match(await text(page, '#teamPeople'), /eine Online-Anzeige gibt es nicht\./, 'and the page says so');
    assert.equal(await page.$$eval('#teamPeopleList > li:first-child button', l => l.length), 0, 'the account itself has no buttons here');
    // 0.9.56: whether TCIs get in from outside, and the address they use (from the server).
    assert.equal(await page.isVisible('#teamAccess'), true);
    assert.equal(await text(page, '#teamAccessState'),
      'Zugang von außen: nicht freigegeben. Schlüssel funktionieren erst, wenn der Inhaber ihn in Admin Core nach der Sicherheitsprüfung freigibt.');
    assert.equal(await text(page, '#teamAccessAddress'), 'Adresse für die TCI und den Testclient: https://bridge.test.invalid/api/team_bridge.php');
    assert.equal(await page.getAttribute('#teamAccessEndpoint', 'data-no-translate'), '');
    assert.equal(await page.isHidden('#teamAccessMissing'), true);

    // Switching off asks first and names the participant.
    asked = [];
    page.once('dialog', d => { asked.push(d.message()); d.dismiss(); });
    await page.click('#teamPeopleList > li:nth-child(3) button:has-text("ABSCHALTEN")');
    await page.waitForTimeout(100);
    assert.equal(of(srv, 'participant_state').length, 0, 'no means no');
    page.once('dialog', d => { asked.push(d.message()); d.accept(); });
    await page.click('#teamPeopleList > li:nth-child(3) button:has-text("ABSCHALTEN")');
    await until(() => of(srv, 'participant_state').length === 1, 'the switch');
    assert.equal(asked[0], '„Test Beta“ abschalten? Der Teilnehmer liest und schreibt dann nicht mehr, auch nicht mit seinem Schlüssel.');
    assert.deepEqual([of(srv, 'participant_state')[0].query.agent_id, of(srv, 'participant_state')[0].body], ['3', {enabled: false}]);
    await waitText(page, '#teamPeopleList > li:nth-child(3) .team-row-main', /Abgeschaltet/);
    await page.click('#teamPeopleList > li:nth-child(3) button:has-text("EINSCHALTEN")');
    await waitText(page, '#teamPeopleList > li:nth-child(3) .team-row-main', /Eingeschaltet/);
    assert.deepEqual(of(srv, 'participant_state')[1].body, {enabled: true}, 'switching on does not ask');

    // Keys: the list without secrets; a new key shown once, then gone from the page.
    await page.click('#teamPeopleList > li:nth-child(2) button:has-text("SCHLÜSSEL")');
    await page.waitForSelector('#teamPeopleList > li:nth-child(2) .team-key');
    assert.equal(await text(page, '#teamPeopleList > li:nth-child(2) .team-key'),
      'ctb_…a1b2Gültig · Lesen, Schreiben, Bestätigen · Gültig bis 04.01.2027, 10:00 Uhr · Noch nie benutztERSETZENWIDERRUFEN');
    assert.deepEqual(await page.$$eval('#teamPeopleList > li:nth-child(2) .team-issue select option', l => l.map(x => [x.value, x.textContent, x.selected])),
      [['h2', 'Gültig 2 Stunden', false], ['h8', 'Gültig 8 Stunden', true], ['d1', 'Gültig 1 Tag', false], ['d7', 'Gültig 7 Tage', false]],
      'short-lived: eight hours unless chosen otherwise, seven days at most');
    await page.uncheck('#teamPeopleList > li:nth-child(2) [data-scope="confirm"]');
    await page.selectOption('#teamPeopleList > li:nth-child(2) .team-issue select', 'd7');
    await page.click('#teamPeopleList > li:nth-child(2) button:has-text("NEUER SCHLÜSSEL")');
    await page.waitForSelector('#teamSecret:not([hidden])');
    const issued = of(srv, 'token_issue')[0];
    assert.deepEqual([issued.query.agent_id, issued.body, issued.csrf], ['2', {scopes: ['read', 'write'], ttl_days: 7}, 'tok-team']);
    const secret = srv.b.o.issued[0];
    assert.match(secret, KEY_RE);
    assert.equal(await text(page, '#teamSecretValue'), secret);
    assert.equal(await page.getAttribute('#teamSecretValue', 'data-no-translate'), '');
    assert.equal(await page.evaluate(k => document.body.innerHTML.split(k).length - 1, secret), 1, 'the key in one place only');
    assert.equal(await page.evaluate(k => JSON.stringify(Object.assign({}, localStorage, sessionStorage)).includes(k), secret), false, 'never stored');
    await waitText(page, '#teamPeopleList > li:nth-child(2) .team-keys', new RegExp(secret.slice(-4)));
    assert.equal(await page.$$eval('#teamPeopleList > li:nth-child(2) .team-key', l => l.length), 2);
    await page.click('#teamSecretClose');
    assert.equal(await page.isHidden('#teamSecret'), true);
    assert.equal(await page.textContent('#teamSecretValue'), '');
    assert.equal(await page.evaluate(k => document.documentElement.outerHTML.includes(k), secret), false, 'the key is gone from the page');
    // A third valid key: the server's refusal is shown by the keys.
    await page.click('#teamPeopleList > li:nth-child(2) button:has-text("NEUER SCHLÜSSEL")');
    assert.equal(await waitText(page, '#teamPeopleList > li:nth-child(2) .team-keys .team-hint', /zwei/),
      'Dieser Teilnehmer hat schon zwei gültige Schlüssel. Bitte zuerst einen widerrufen.');
    assert.equal(await page.isHidden('#teamSecret'), true);
    assert.deepEqual(of(srv, 'token_issue')[1].body, {scopes: ['read', 'write', 'confirm'], ttl_hours: 8}, 'hours are sent as hours');
    // Revoking asks first.
    asked = [];
    page.once('dialog', d => { asked.push(d.message()); d.accept(); });
    await page.click('#teamPeopleList > li:nth-child(2) .team-key:first-of-type button:has-text("WIDERRUFEN")');
    await until(() => of(srv, 'token_revoke').length === 1, 'the revoke');
    assert.deepEqual(asked, ['Diesen Schlüssel widerrufen? Die TCI kann ihn danach nicht mehr benutzen.']);
    assert.equal(of(srv, 'token_revoke')[0].query.token_id, '11');
    await waitText(page, '#teamPeopleList > li:nth-child(2) .team-key.off', /Widerrufen/);

    // 0.9.57: connection codes and connections of a TCI that signs in over MCP (Test Alpha, a test connection).
    await page.click('#teamPeopleList > li:nth-child(2) button:has-text("SCHLÜSSEL AUSBLENDEN")');
    assert.deepEqual(await page.$$eval('#teamPeopleList > li:nth-child(3) button', l => l.map(b => b.textContent)), ['ABSCHALTEN', 'SCHLÜSSEL'],
      'a REST participant has keys, no connection codes');
    await page.click('#teamPeopleList > li:nth-child(2) button:has-text("VERBINDUNGEN")');
    const CONNS = '#teamPeopleList > li:nth-child(2) .team-conns';
    await page.waitForSelector(CONNS + ' .team-conn');
    assert.deepEqual(await page.$$eval(CONNS + ' .team-conn', l => l.map(x => x.textContent)), [
      'client.test.invalidAktiv · Lesen, Schreiben · Gültig bis 31.12.2026, 10:03 Uhr · Zuletzt benutzt: 28.12.2026, 10:20 UhrTRENNEN',
      'old.test.invalidBeendet: zweite Verwendung · Lesen · Gültig bis 04.01.2027, 10:00 Uhr · Noch nie benutzt',
      'QRST-…Verbindungscode · Benutzt · Lesen, Schreiben · Verbindung gilt 3 Tage']);
    assert.deepEqual(await page.$$eval(CONNS + ' .team-conn code', l => l.map(x => x.getAttribute('data-no-translate'))), ['', '', ''], 'addresses and codes as written');
    assert.deepEqual(of(srv, 'connections').map(c => [c.method, c.query.agent_id]), [['GET', '2']]);
    assert.deepEqual(await page.$$eval(CONNS + ' .team-issue select option', l => l.map(x => [x.value, x.textContent, x.selected])),
      [['1', 'Verbindung gilt 1 Tag', false], ['3', 'Verbindung gilt 3 Tage', false], ['7', 'Verbindung gilt 7 Tage', true]], 'seven days at most');
    await page.uncheck(CONNS + ' [data-scope="confirm"]');
    await page.selectOption(CONNS + ' .team-issue select', '3');
    await page.click(CONNS + ' button:has-text("NEUER VERBINDUNGSCODE")');
    await page.waitForSelector('#teamCode:not([hidden])');
    const made = of(srv, 'connect_code')[0];
    assert.deepEqual([made.method, made.query.agent_id, made.body, made.csrf], ['POST', '2', {scopes: ['read', 'write'], days: 3}, 'tok-team']);
    const code = srv.b.o.codes[0];
    assert.equal(await text(page, '#teamCodeValue'), code);
    assert.equal(await page.getAttribute('#teamCodeValue', 'data-no-translate'), '');
    assert.equal(await text(page, '#teamCode h3'), 'Neuer Verbindungscode');
    assert.equal(await page.evaluate(k => document.body.innerHTML.split(k).length - 1, code), 1, 'the code in one place only');
    assert.equal(await page.evaluate(k => JSON.stringify(Object.assign({}, localStorage, sessionStorage)).includes(k), code), false, 'never stored');
    await waitText(page, CONNS, /Offen/);
    assert.equal(clean(await page.locator(CONNS + ' .team-conn').nth(2).textContent()),
      'H3NB-…Verbindungscode · Offen · Lesen, Schreiben · Verbindung gilt 3 Tage · Gültig bis 28.12.2026, 10:45 UhrZURÜCKZIEHEN');
    await page.click('#teamCodeClose');
    assert.equal(await page.isHidden('#teamCode'), true);
    assert.equal(await page.evaluate(k => document.documentElement.outerHTML.includes(k), code), false, 'the code is gone from the page');
    // A second open code, then a third: refused by the server and named by the connections.
    await page.click(CONNS + ' button:has-text("NEUER VERBINDUNGSCODE")');
    await page.waitForSelector('#teamCode:not([hidden])');
    assert.equal(await text(page, '#teamCodeValue'), srv.b.o.codes[1]);
    await page.click('#teamCodeClose');
    assert.deepEqual(of(srv, 'connect_code')[1].body, {scopes: ['read', 'write', 'confirm'], days: 7});
    await waitText(page, CONNS, /R2SL/);
    await page.click(CONNS + ' button:has-text("NEUER VERBINDUNGSCODE")');
    assert.equal(await waitText(page, CONNS + ' .team-hint', /zwei/), 'Für diesen Teilnehmer sind schon zwei Verbindungscodes offen. Bitte zuerst einen zurückziehen.');
    assert.equal(await page.isHidden('#teamCode'), true);
    assert.equal(await text(page, '#teamCodeValue'), '');
    // Withdrawing a code needs no question; ending a connection asks first.
    assert.match(clean(await page.locator(CONNS + ' .team-conn').nth(2).textContent()), /^R2SL-…Verbindungscode · Offen/);
    await page.locator(CONNS + ' .team-conn').nth(2).locator('button:has-text("ZURÜCKZIEHEN")').click();
    await until(() => of(srv, 'connect_code_revoke').length === 1, 'the withdrawal');
    const withdrawn = of(srv, 'connect_code_revoke')[0];
    assert.deepEqual([withdrawn.method, withdrawn.query.invite_id, withdrawn.body, withdrawn.csrf],
      ['POST', String(srv.b.invites.find(i => i.hint === 'R2SL').invite_id), {}, 'tok-team']);
    await waitText(page, CONNS, /Zurückgezogen/);
    asked = [];
    page.once('dialog', d => { asked.push(d.message()); d.dismiss(); });
    await page.click(CONNS + ' button:has-text("TRENNEN")');
    await page.waitForTimeout(100);
    assert.deepEqual(asked, ['Diese Verbindung trennen? Die Anwendung kommt danach nicht mehr herein, auch nicht mit ihrem Erneuerungsschlüssel.']);
    assert.equal(of(srv, 'disconnect').length, 0, 'nothing ended without a yes');
    page.once('dialog', d => d.accept());
    await page.click(CONNS + ' button:has-text("TRENNEN")');
    await until(() => of(srv, 'disconnect').length === 1, 'the disconnect');
    assert.deepEqual([of(srv, 'disconnect')[0].query.connection_id, of(srv, 'disconnect')[0].body], ['41', {}]);
    await waitText(page, CONNS, /Getrennt/);
    assert.equal(clean(await page.locator(CONNS + ' .team-conn').nth(0).textContent()),
      'client.test.invalidGetrennt · Lesen, Schreiben · Gültig bis 31.12.2026, 10:03 Uhr · Zuletzt benutzt: 28.12.2026, 10:20 Uhr');
    await page.click('#teamPeopleList > li:nth-child(2) button:has-text("VERBINDUNGEN AUSBLENDEN")');
    assert.equal(await page.$$eval('.team-conns', l => l.length), 0);

    // A new participant; a taken name is named.
    await page.click('#teamAddPersonButton');
    await page.waitForSelector('#teamAddPerson:not([hidden])');
    assert.equal(await page.isChecked('#teamAddTest'), true);
    assert.equal(await page.isDisabled('#teamAddTest'), true, 'a test connection is always a test participant');
    await page.fill('#teamAddAlias', 'test alpha');
    await page.click('#teamAddPersonSave');
    assert.equal(await waitText(page, '#teamAddPersonHint', /Namen/), 'Diesen Namen trägt schon ein Teilnehmer.');
    await page.selectOption('#teamAddTransport', 'rest');
    assert.equal(await page.isDisabled('#teamAddTest'), false);
    await page.fill('#teamAddAlias', 'Test Delta');
    await page.click('#teamAddPersonSave');
    assert.equal(await waitText(page, '#teamAddPersonHint', /Angelegt/), 'Angelegt.');
    assert.deepEqual(of(srv, 'participant_add').map(c => c.body), [
      {alias: 'test alpha', transport: 'test', is_test: true}, {alias: 'Test Delta', transport: 'rest', is_test: true}]);
    assert.match(await text(page, '#teamPeopleList'), /Test DeltaTCI · REST-Schlüssel · Testteilnehmer · EingeschaltetNoch nie verbunden/);
    // 0.9.57: a TCI that signs in over MCP: connection codes, no keys.
    await page.click('#teamAddPersonButton');
    await page.waitForSelector('#teamAddPerson:not([hidden])');
    await page.selectOption('#teamAddTransport', 'mcp');
    assert.equal(await page.$eval('#teamAddTransport', s => s.selectedOptions[0].textContent), 'MCP-Anmeldung');
    await page.fill('#teamAddAlias', 'Test Epsilon');
    await page.click('#teamAddPersonSave');
    await until(() => of(srv, 'participant_add').length === 3, 'the third participant');
    assert.deepEqual(of(srv, 'participant_add')[2].body, {alias: 'Test Epsilon', transport: 'mcp', is_test: true});
    await waitText(page, '#teamPeopleList', /Test Epsilon/);
    assert.match(await text(page, '#teamPeopleList'), /Test EpsilonTCI · MCP-Anmeldung · Testteilnehmer · EingeschaltetNoch nie verbunden/);
    assert.deepEqual(await page.$$eval('#teamPeopleList > li:last-child button', l => l.map(b => b.textContent)), ['ABSCHALTEN', 'VERBINDUNGEN']);

    // 0.9.60: on the PC the sidebar of the chat is the way around CoreAI; no tabs. 0.9.61: Admin Core is no row there.
    assert.equal(await page.isVisible('#teamDrawer'), true);
    assert.equal(await page.isVisible('.team-tabs'), false, 'no tabs beside the sidebar');
    assert.equal(await page.$$eval('#teamDrawer a[href^="admin"]', l => l.length), 0, 'no Admin Core in the sidebar');
    // The areas: the tab bar, the tiles, Admin Core for the Inhaber (below 900 pixels, where the sidebar folds away).
    await page.setViewportSize({width: 820, height: 860});
    assert.equal(await page.isVisible('#teamDrawer'), false);
    await page.click('#teamTabAreas');
    await page.waitForSelector('#teamAreas:not([hidden])');
    assert.equal(await page.getAttribute('#teamTabAreas', 'aria-current'), 'page');
    // 0.9.64: the middle tab is the personal TCI (its own page); the team bridge is the first tile in the areas.
    assert.equal(await page.getAttribute('#teamTabTci', 'aria-current'), null);
    assert.equal(await page.getAttribute('#teamTabTci', 'href'), 'app.html?area=tci');
    assert.equal(await page.getAttribute('#teamTabAreas', 'aria-expanded'), 'true');
    assert.equal(await page.isVisible('#teamTileChat'), true);
    assert.equal(await page.isVisible('#teamTileAdmin'), true);
    assert.equal(await page.getAttribute('#teamTileAdmin', 'href'), 'admin/');
    assert.equal(await text(page, '.team-footer'), '© 2023-2026 Patrick Schildgen · Starlight Unit Studios. Alle Rechte vorbehalten.');
    await page.click('#teamTileThreads');
    await page.waitForSelector('#teamThreads:not([hidden])');
    await page.click('#teamTabAreas');
    await page.waitForSelector('#teamAreas:not([hidden])');
    await page.click('#teamTileChat');
    await page.waitForSelector('#teamChat:not([hidden])');
    assert.equal(await page.getAttribute('#teamTabAreas', 'aria-expanded'), 'false');
    // A second tap on the areas tab closes them again, back to the conversation.
    await page.click('#teamTabAreas');
    await page.waitForSelector('#teamAreas:not([hidden])');
    await page.click('#teamTabAreas');
    await page.waitForSelector('#teamChat:not([hidden])');
    await page.setViewportSize({width: 1280, height: 860});
    // Every POST carried the token; no request named a sender or an account.
    assert.ok(srv.b.calls.filter(c => c.method === 'POST').every(c => c.csrf === 'tok-team'));
    assert.ok(srv.b.calls.every(c => !/sender|owner|user_id|account/.test(JSON.stringify([Object.keys(c.query), c.body && Object.keys(c.body)]))));
    if (shots) await page.screenshot({path: path.join(shots, 'team-bridge-desktop.png')});
    assert.deepEqual(errors, []);
    await context.close();

    // 2. Paused: reading yes, nothing that writes, no read receipts.
    ({page, srv, errors, context} = await open(browser, 'team.html', 1, {paused: true}));
    await waitText(page, '#teamTitle', /Test Abstimmung/);
    assert.equal(await waitText(page, '#teamBanner', /angehalten/), 'Die Team-Brücke ist angehalten. Du kannst lesen und Teilnehmer abschalten; gesendet wird nichts.');
    assert.equal(await page.getAttribute('#teamBanner', 'data-state'), 'warn');
    await page.waitForFunction(() => document.querySelectorAll('#teamMessages .team-message').length === 2);
    await page.waitForTimeout(200);
    assert.equal(of(srv, 'receipt').length, 0, 'no read receipt while paused');
    assert.equal(await page.isDisabled('#teamInput'), true);
    assert.equal(await page.isDisabled('#teamSend'), true);
    assert.equal(await text(page, '#teamComposerHint'), 'Angehalten: Senden ist gerade nicht möglich.');
    assert.equal(await page.$$eval('#teamMessages button, #teamMembers button', l => l.length), 0, 'no confirm, no close');
    await page.click('#teamPeopleButton');
    assert.equal(await page.isDisabled('#teamAddPersonButton'), true);
    assert.equal(await page.$$eval('#teamPeopleList button', l => l.filter(b => b.textContent === 'ABSCHALTEN').length), 2, 'switching off stays possible');
    assert.equal(await page.$$eval('#teamPeopleList button', l => l.filter(b => b.textContent === 'EINSCHALTEN').length), 0, 'switching on waits');
    await page.click('#teamPeopleList > li:nth-child(2) button:has-text("SCHLÜSSEL")');
    await page.waitForSelector('#teamPeopleList > li:nth-child(2) .team-key');
    assert.equal(await page.$$eval('#teamPeopleList .team-issue', l => l.length), 0, 'no new key while paused');
    assert.deepEqual(await page.$$eval('#teamPeopleList .team-key button', l => l.map(b => b.textContent)), ['WIDERRUFEN'], 'revoking stays possible');
    // 0.9.57: no new connection code while paused; ending a connection stays possible.
    await page.click('#teamPeopleList > li:nth-child(2) button:has-text("VERBINDUNGEN")');
    await page.waitForSelector('#teamPeopleList > li:nth-child(2) .team-conn');
    assert.equal(await page.$$eval('#teamPeopleList .team-conns .team-issue', l => l.length), 0, 'no new code while paused');
    assert.deepEqual(await page.$$eval('#teamPeopleList .team-conn button', l => l.map(b => b.textContent)), ['TRENNEN'], 'ending stays possible');
    assert.equal(await page.$$eval('#teamDrawer a[href^="admin"]', l => l.length), 0, 'no Admin Core in the sidebar for an Admin either');
    await page.setViewportSize({width: 820, height: 860});
    await page.click('#teamTabAreas');
    assert.equal(await page.isVisible('#teamTileAdmin'), true, 'an Admin sees the tile too');
    assert.deepEqual(errors, []);
    await context.close();

    // A send refused because the bridge was paused meanwhile: named, not taken for a lost answer.
    ({page, srv, errors, context} = await open(browser, 'team.html', 2));
    await waitText(page, '#teamTitle', /Test Abstimmung/);
    assert.equal(await page.isHidden('#teamTileAdmin'), true, 'no Admin Core tile for a normal account');
    assert.equal(await page.$$eval('#teamDrawer a[href^="admin"]', l => l.length), 0, 'no Admin Core in the sidebar for a normal account');
    srv.b.o.fail = {action: 'send', error: 'bridge_paused', status: 503};
    await page.fill('#teamInput', 'Kurz vor der Pause');
    await page.click('#teamSend');
    assert.equal(await waitText(page, '#teamComposerHint', /angehalten/), 'Die Team-Brücke ist angehalten.');
    assert.equal(await page.$$eval('#teamMessages .team-meta', l => l.filter(x => /Nicht gesendet/.test(x.textContent)).length), 0);
    assert.deepEqual(errors, []);
    await context.close();

    // 3. Not open for this account: said so, nothing else asked.
    ({page, srv, errors, context} = await open(browser, 'team.html', 0, {open: false}));
    assert.equal(await waitText(page, '#teamBanner', /nicht geöffnet/),
      'Die Team-Brücke ist für dein Konto nicht geöffnet. Der Inhaber öffnet sie in Admin Core unter Betrieb > Team-Brücke.');
    assert.equal(await text(page, '#teamChatEmptyText'),
      'Für dein Konto ist die Team-Brücke nicht geöffnet. Sobald der Inhaber sie öffnet, erscheinen hier deine Unterhaltungen.');
    assert.equal(await page.isDisabled('#teamThreadsButton'), true);
    assert.equal(await page.isDisabled('#teamPeopleButton'), true);
    assert.equal(await page.isHidden('#teamComposer'), true);
    await page.waitForTimeout(150);
    assert.deepEqual(srv.b.calls.map(c => c.action), ['status'], 'nothing but the status');
    assert.deepEqual(errors, []);
    await context.close();

    // 4. Unreachable: the reason, no conversation pretended.
    ({page, srv, errors, context} = await open(browser, 'team.html', 0, {fail: {action: '*', error: 'temporarily_unavailable', status: 503}}));
    assert.equal(await waitText(page, '#teamBanner', /erreichbar/), 'Die Team-Brücke ist gerade nicht erreichbar. Bitte später erneut versuchen.');
    assert.equal(await page.getAttribute('#teamBanner', 'data-state'), 'error');
    assert.equal(await text(page, '#teamChatEmptyText'), 'Gerade ist keine Verbindung zur Team-Brücke möglich. Die Seite versucht es gleich erneut.');
    assert.equal(await page.isHidden('#teamComposer'), true);
    assert.deepEqual(errors, []);
    await context.close();

    // 5. No participant yet: the way to the first one.
    ({page, srv, errors, context} = await open(browser, 'team.html', 0, {threads: false}));
    await waitText(page, '#teamSubtitle', /Noch keine Unterhaltung/);
    srv.b.agents.splice(1);
    await page.evaluate(() => document.dispatchEvent(new Event('visibilitychange')));
    assert.equal(await waitText(page, '#teamChatEmptyText', /Eröffne eine/), 'Noch keine Unterhaltung. Eröffne eine, um mit deinen Teilnehmern zu schreiben.');
    assert.equal(await page.isVisible('#teamEmptyPeople'), true);
    assert.equal(await page.isVisible('#teamEmptyNewThread'), true, 'The personal Dot is available without an external participant');
    await page.click('#teamEmptyNewThread');
    await page.fill('#teamNewSubject','Group with Test Dot');
    assert.match(await text(page,'#teamNewMembers'),/Test Dot/);
    await page.selectOption('#teamNewMembers select[data-dot]','write');
    await page.click('#teamNewThreadSave');
    await waitText(page,'#teamTitle',/Group with Test Dot/);
    assert.equal(of(srv,'thread_open')[0].body.dot_permission,'write');
    await page.click('#teamChip');
    assert.equal(await text(page,'#teamThreadFormTitle'),'Unterhaltungseinstellungen');
    await page.fill('#teamNewSubject','Renamed group');
    await page.selectOption('#teamNewMembers select[data-agent]','read');
    await page.click('#teamNewThreadSave');
    await waitText(page,'#teamTitle',/Renamed group/);
    assert.equal(of(srv,'thread_update')[0].body.members[0].permission,'read');
    await page.click('#teamPeopleButton');

    assert.deepEqual(errors, []);
    await context.close();

    // 6. English: every word of the page, never what participants wrote.
    ({page, srv, errors, context} = await open(browser, 'team.html', 0, {}, {}, {lang: 'en'}));
    await waitText(page, '#teamTitle', /Test Abstimmung/);
    await waitText(page, '#teamSubtitle', /participants/);
    assert.equal(await text(page, '#teamSubtitle'), '3 participants · Open');
    await page.waitForSelector('#teamMessages .theirs .team-receipts button');
    assert.equal(await text(page, '#teamMessages .theirs .team-receipts button'), 'CONFIRM');
    list = await bubbles(page);
    assert.equal(list[0].body, XSS, 'a message is never translated');
    assert.equal(clean(list[1].receipts), 'Test Alpha: Read · Test Beta: Delivered');
    assert.equal(await page.getAttribute('#teamInput', 'placeholder'), 'Write a message to Test Abstimmung');
    assert.deepEqual(await page.$$eval('#teamMembers .team-member', l => l.map(x => x.textContent.replace(/\s+/g, ' ').trim())),
      ['You', 'Test AlphaTest', 'Test BetaTest · Read']);
    assert.equal(await text(page, '#teamMembers button'), 'CLOSE');
    let english = await ownWords(page);
    assert.doesNotMatch(english, GERMAN, 'no German left in the conversation: ' + english);
    await page.click('#teamThreadsButton');
    await waitText(page, '#teamThreadList', /Last active/);
    assert.equal(await text(page, '#teamThreadList li'), 'Test Abstimmung3 participants · Open · 1 unconfirmedLast active: 28/12/2026, 10:05');
    await page.click('#teamNewThreadButton');
    await page.waitForSelector('#teamNewThread:not([hidden])');
    assert.deepEqual(await page.$$eval('#teamNewMembers select[data-agent="2"] option', l => l.map(x => [x.value, x.textContent])),
      [['', 'Not included'], ['read', 'Read only'], ['send', 'Write only'], ['write', 'Read and write']]);
    english = await ownWords(page);
    assert.doesNotMatch(english, GERMAN, 'no German left in the conversations: ' + english);
    await page.click('#teamPeopleButton');
    await waitText(page, '#teamPeopleList', /Last active/);
    assert.match(await text(page, '#teamPeopleList'), /^You InhaberAccount · Signed-in account · OnTest AlphaTCI · Test connection · Test participant · OnLast active: 28\/12\/2026, 10:00/);
    await page.click('#teamPeopleList > li:nth-child(2) button:has-text("KEYS")');
    await waitText(page, '#teamPeopleList > li:nth-child(2) .team-key', /Valid until/);
    assert.equal(await text(page, '#teamPeopleList > li:nth-child(2) .team-key'),
      'ctb_…a1b2Valid · Read, Write, Confirm · Valid until 04/01/2027, 10:00 · Never usedREPLACEREVOKE');
    assert.deepEqual(await page.$$eval('#teamPeopleList .team-issue select option', l => l.map(x => x.textContent)),
      ['Valid for 2 hours', 'Valid for 8 hours', 'Valid for 1 day', 'Valid for 7 days']);
    // 0.9.57: the connections in English; the addresses and codes stay as written.
    await page.click('#teamPeopleList > li:nth-child(2) button:has-text("CONNECTIONS")');
    await page.waitForSelector('#teamPeopleList > li:nth-child(2) .team-conn');
    assert.deepEqual(await page.$$eval('#teamPeopleList > li:nth-child(2) .team-conn', l => l.map(x => x.textContent)), [
      'client.test.invalidActive · Read, Write · Valid until 31/12/2026, 10:03 · Last used: 28/12/2026, 10:20DISCONNECT',
      'old.test.invalidEnded: used a second time · Read · Valid until 04/01/2027, 10:00 · Never used',
      'QRST-…Connection code · Used · Read, Write · Connection lasts 3 days']);
    assert.deepEqual(await page.$$eval('#teamPeopleList .team-conns .team-issue select option', l => l.map(x => x.textContent)),
      ['Connection lasts 1 day', 'Connection lasts 3 days', 'Connection lasts 7 days']);
    assert.equal(await text(page, '#teamPeopleList .team-conns button:has-text("CONNECTION CODE")'), 'NEW CONNECTION CODE');
    await page.click('#teamPeopleList .team-conns button:has-text("NEW CONNECTION CODE")');
    await page.waitForSelector('#teamCode:not([hidden])');
    assert.equal(await text(page, '#teamCode h3'), 'New connection code');
    assert.equal(await text(page, '#teamCodeValue'), srv.b.o.codes[0], 'the code stays as written');
    english = await ownWords(page);
    assert.doesNotMatch(english, GERMAN, 'no German left with the connections: ' + english);
    asked = [];
    page.once('dialog', d => { asked.push(d.message()); d.dismiss(); });
    await page.click('#teamPeopleList .team-conns button:has-text("DISCONNECT")');
    await page.waitForTimeout(100);
    assert.deepEqual(asked, ['End this connection? The application can no longer get in afterwards, not even with its refresh token.']);
    await page.click('#teamCodeClose');
    assert.equal(await text(page, '#teamAccessState'),
      'Access from outside: not released. Keys work only once the owner releases it in Admin Core after the security check.');
    assert.equal(await text(page, '#teamAccessAddress'), 'Address for the TCI and the test client: https://bridge.test.invalid/api/team_bridge.php');
    await page.click('#teamAddPersonButton');
    english = await ownWords(page);
    assert.doesNotMatch(english, GERMAN, 'no German left with the participants: ' + english);
    asked = [];
    page.once('dialog', d => { asked.push(d.message()); d.dismiss(); });
    await page.click('#teamPeopleList > li:nth-child(3) button:has-text("SWITCH OFF")');
    await page.waitForTimeout(100);
    // The browser's own box asks in English too; the name stays as written.
    assert.deepEqual(asked, ['Switch off “Test Beta”? The participant then no longer reads or writes, not even with its key.']);
    await page.setViewportSize({width: 820, height: 860});
    await page.click('#teamTabAreas');
    english = await ownWords(page);
    assert.doesNotMatch(english, GERMAN, 'no German left in the areas: ' + english);
    assert.equal(await text(page, '.team-footer'), '© 2023-2026 Patrick Schildgen · Starlight Unit Studios. All rights reserved.');
    assert.deepEqual(errors, []);
    await context.close();

    // The states in English.
    ({page, srv, errors, context} = await open(browser, 'team.html', 0, {paused: true}, {}, {lang: 'en'}));
    assert.equal(await waitText(page, '#teamBanner', /paused/), 'The team bridge is paused. You can read and switch participants off; nothing is sent.');
    await waitText(page, '#teamComposerHint', /Paused/);
    assert.equal(await text(page, '#teamComposerHint'), 'Paused: sending is not possible right now.');
    await context.close();
    ({page, srv, errors, context} = await open(browser, 'team.html', 0, {open: false}, {}, {lang: 'en'}));
    assert.equal(await waitText(page, '#teamBanner', /not open/), 'The team bridge is not open for your account. The owner opens it in Admin Core under Operation > Team bridge.');
    await context.close();
    ({page, srv, errors, context} = await open(browser, 'team.html', 0, {fail: {action: '*', error: 'network_gone', status: 500}}, {}, {lang: 'en'}));
    assert.equal(await waitText(page, '#teamBanner', /reached/), 'The team bridge cannot be reached right now. Error: network_gone');
    assert.deepEqual(errors, []);
    await context.close();

    // 7. A phone: everything fits, the tabs stay at the bottom.
    ({page, srv, errors, context} = await open(browser, 'team.html', 0, {}, {}, {viewport: {width: 390, height: 844}}));
    await waitText(page, '#teamTitle', /Test Abstimmung/);
    await page.waitForFunction(() => document.querySelectorAll('#teamMessages .team-message').length === 2);
    for (const view of ['chat', 'threads', 'people', 'areas']) {
      if (view === 'threads') await page.click('#teamThreadsButton');
      if (view === 'people') { await page.click('#teamPeopleButton'); await page.click('#teamPeopleList > li:nth-child(2) button:has-text("SCHLÜSSEL")'); await page.waitForSelector('.team-key'); }
      if (view === 'areas') await page.click('#teamTabAreas');
      assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth), 'no sideways scrolling: ' + view);
      const tabs = await page.locator('.team-tabs').boundingBox();
      assert.ok(tabs && tabs.y + tabs.height <= 844 + 1 && tabs.y > 600 && tabs.x >= 0 && tabs.x + tabs.width <= 390, 'tabs at the bottom: ' + view + JSON.stringify(tabs));
      if (shots) await page.screenshot({path: path.join(shots, 'team-bridge-phone-' + view + '.png')});
    }
    await page.click('#teamTileChat');
    await page.waitForSelector('#teamChat:not([hidden])');
    const bubble = await page.locator('#teamMessages .theirs .team-bubble').boundingBox();
    assert.ok(bubble.x >= 0 && bubble.x + bubble.width <= 390, 'a long message wraps');
    const field = await page.locator('#teamInput').boundingBox();
    assert.ok(field.width >= 200 && field.x >= 0 && field.x + field.width <= 390, 'the field fits: ' + JSON.stringify(field));
    assert.deepEqual(errors, []);
    await context.close();

    // 8. Admin Core > Betrieb > Team-Brücke: the Inhaber.
    ({page, srv, errors, context} = await open(browser, 'admin/index.html#admin-betrieb', 0));
    await page.waitForSelector('#teamBridgeCard:not([hidden])');
    assert.equal(await waitText(page, '#teamBridgeStatus', /Konto/), 'Geöffnet für Konto 1.');
    assert.equal(await text(page, '#adminTeamBridgeTitle'), 'Team-Brücke');
    assert.deepEqual(await page.$$eval('#teamBridgeAccount option', l => l.map(o => [o.value, o.textContent])),
      [['', 'Für kein Konto (geschlossen)'], ['1', '#1 inhaber'], ['5', '#5 <b>konto-fünf</b>']], 'a name is text');
    assert.equal(await page.$$eval('#teamBridgeAccount b', l => l.length), 0);
    assert.equal(await page.inputValue('#teamBridgeAccount'), '1');
    assert.deepEqual(await page.$$eval('#teamBridgeForm [data-limit]', l => l.map(x => [x.getAttribute('data-limit'), x.value, x.min, x.max])),
      [['body_bytes', '8192', '512', '32768'], ['read_max', '50', '1', '200'], ['sends_per_minute', '10', '1', '120']]);
    assert.deepEqual(await page.$$eval('#teamBridgeParticipants tr', l => l.map(r => Array.from(r.cells, c => c.textContent))), [
      ['1', 'Inhaber', 'Konto', 'Angemeldetes Konto', 'Eingeschaltet'],
      ['2', 'Test Alpha', 'TCI (Test)', 'Testverbindung', 'Eingeschaltet'],
      ['3', 'Test Beta', 'TCI (Test)', 'REST-Schlüssel', 'Abgeschaltet']]);
    assert.deepEqual(await page.$$eval('#teamBridgeLog tr', l => l.map(r => Array.from(r.cells, c => c.textContent))), [
      ['28.12.2026, 10:04 Uhr', 'Test Beta', 'Nachricht gesendet', 'Abgelehnt', 'Zu viele Nachrichten in einer Minute. Bitte kurz warten.'],
      ['28.12.2026, 10:03 Uhr', 'Test Alpha', 'Lesestatus gemeldet', 'Wiederholt', ''],
      ['28.12.2026, 10:02 Uhr', 'Nr. 99', 'Mit Schlüssel angemeldet', 'Abgelehnt', 'Der Schlüssel wurde widerrufen.'],
      ['28.12.2026, 10:01 Uhr', 'Inhaber', 'Nachricht gesendet', 'Ausgeführt', '']]);
    assert.equal(await text(page, '#teamBridgeCounts'), 'Letzte 24 Stunden: 1 ausgeführt, 1 wiederholt, 2 abgelehnt.');
    assert.doesNotMatch(await text(page, '#teamBridgeCard'), /Test Abstimmung|Erste Nachricht|ctb_/, 'no subject, no text, no key');
    // 0.9.56: the security check and the release of the access from outside.
    assert.equal(await page.isChecked('#teamBridgeExternal'), false);
    assert.equal(await page.isDisabled('#teamBridgeExternal'), false);
    assert.equal(await text(page, '#teamBridgeCheckStatus'), 'Zugang von außen: nicht freigegeben. Die Sicherheitsprüfung ist bestanden; du kannst ihn freigeben.');
    assert.deepEqual(await page.$$eval('#teamBridgeChecks li', l => l.map(li => [li.getAttribute('data-required'), li.getAttribute('data-ok'), li.textContent])), [
      ['yes', 'yes', 'Erfüllt Die Installation hat eine HTTPS-Adresse.'],
      ['yes', 'yes', 'Erfüllt Das geöffnete Konto ist bereit.'],
      ['yes', 'yes', 'Erfüllt Jeder gültige Schlüssel endet innerhalb von 7 Tagen.'],
      ['no', 'yes', 'Hinweis erfüllt Die Grenzen sind nicht lockerer als die Standardwerte.'],
      ['no', 'yes', 'Hinweis erfüllt Diese Seite kam über HTTPS.'],
      ['no', 'no', 'Hinweis Diese Seite kam über eine andere Adresse als die der Installation.'],
      ['no', 'no', 'Hinweis Das geöffnete Konto hat keinen zweiten Faktor. Empfohlen: Passkey oder Bestätigungscode in den Sicherheitseinstellungen.']]);
    assert.equal(await text(page, '#teamBridgeEndpoint'), 'https://bridge.test.invalid/api/team_bridge.php');
    await page.click('label[for="teamBridgeExternal"] strong');
    assert.equal(await page.isChecked('#teamBridgeExternal'), true);
    await page.click('#teamBridgeSave');
    await waitText(page, '#teamBridgeCheckStatus', /: freigegeben/);
    let save = srv.adminCalls.filter(c => c.method === 'POST').pop();
    assert.deepEqual(save.body, {team_bridge: {account_id: 1, paused: false, external: true, limits: {body_bytes: 8192, read_max: 50, sends_per_minute: 10}}});
    assert.equal(await text(page, '#teamBridgeCheckStatus'), 'Zugang von außen: freigegeben. TCIs kommen mit ihrem Schlüssel herein.');
    assert.equal(await page.getAttribute('#teamBridgeCheckStatus', 'data-state'), 'ready');
    // A limit out of bounds never leaves the page.
    await page.fill('#teamBridgeForm [data-limit="read_max"]', '201');
    await page.click('#teamBridgeSave');
    assert.equal(await text(page, '#teamBridgeHint'), 'Bitte die Werte prüfen.');
    assert.equal(srv.adminCalls.filter(c => c.method === 'POST').length, 1, 'only the release was sent');
    assert.equal(await page.getAttribute('#teamBridgeForm [data-limit="read_max"]', 'aria-invalid'), 'true');
    // Saving: exactly the four fields, with the card's own token. Another account ends the release.
    await page.fill('#teamBridgeForm [data-limit="read_max"]', '20');
    await page.selectOption('#teamBridgeAccount', '5');
    assert.equal(await page.isChecked('#teamBridgeExternal'), false, 'another account needs its own release');
    assert.equal(await text(page, '#teamBridgeHint'), 'Ein anderes Konto braucht eine eigene Freigabe des Zugangs von außen.');
    await page.click('#teamBridgeSave');
    assert.equal(await waitText(page, '#teamBridgeHint', /Gespeichert/), 'Gespeichert. Die Team-Brücke nutzt die Werte ab sofort.');
    save = srv.adminCalls.filter(c => c.method === 'POST').pop();
    assert.deepEqual([save.action, save.csrf, save.body], ['team_bridge_save', 'tok-tb',
      {team_bridge: {account_id: 5, paused: false, external: false, limits: {body_bytes: 8192, read_max: 20, sends_per_minute: 10}}}]);
    assert.equal(await text(page, '#teamBridgeStatus'), 'Geöffnet für Konto 5.');
    assert.equal(await text(page, '#teamBridgeCheckStatus'), 'Zugang von außen: nicht freigegeben. Die Sicherheitsprüfung ist bestanden; du kannst ihn freigeben.');
    // Released again for this account: pausing at once keeps it (the stop sends no release field).
    await page.click('label[for="teamBridgeExternal"] strong');
    await page.click('#teamBridgeSave');
    await waitText(page, '#teamBridgeCheckStatus', /: freigegeben/);
    // Pausing at once asks first.
    asked = [];
    page.once('dialog', d => { asked.push(d.message()); d.dismiss(); });
    await page.click('#teamBridgeStop');
    await page.waitForTimeout(100);
    assert.equal(srv.adminCalls.filter(c => c.method === 'POST').length, 3, 'no means no');
    page.once('dialog', d => { asked.push(d.message()); d.accept(); });
    await page.click('#teamBridgeStop');
    assert.equal(await waitText(page, '#teamBridgeHint', /Angehalten/), 'Angehalten. Niemand sendet mehr.');
    assert.deepEqual(asked, Array(2).fill('Team-Brücke jetzt anhalten? Danach sendet niemand mehr, bis du sie wieder freigibst.'));
    save = srv.adminCalls.filter(c => c.method === 'POST').pop();
    assert.deepEqual(save.body, {team_bridge: {account_id: 5, paused: true, limits: {body_bytes: 8192, read_max: 20, sends_per_minute: 10}}});
    assert.equal(await text(page, '#teamBridgeStatus'), 'Angehalten für Konto 5. Niemand sendet; das Konto liest weiter.');
    assert.equal(await page.isChecked('#teamBridgePaused'), true);
    assert.equal(await page.isDisabled('#teamBridgeStop'), true, 'already paused');
    assert.equal(await page.isChecked('#teamBridgeExternal'), true, 'pausing keeps the release');
    // Closing for every account.
    await page.selectOption('#teamBridgeAccount', '');
    await page.click('#teamBridgeSave');
    await waitText(page, '#teamBridgeStatus', /Geschlossen/);
    assert.equal(await text(page, '#teamBridgeStatus'), 'Geschlossen: für kein Konto geöffnet.');
    assert.equal(srv.adminCalls.filter(c => c.method === 'POST').pop().body.team_bridge.account_id, null);
    assert.equal(await page.isChecked('#teamBridgeExternal'), false, 'closing ends the release');
    assert.equal(await page.isVisible('#teamBridgeParticipantsEmpty'), true);
    assert.equal(await page.isVisible('#teamBridgeLogEmpty'), true);
    assert.equal(await page.getAttribute('a[href="../team.html"]', 'href'), '../team.html');
    // 0.9.57: the applications that may sign in. The addresses come from the server; an entry is checked against
    // the application's own document, and the list is saved with exactly its two fields per application.
    assert.equal(await text(page, '#teamBridgeOauthStatus'),
      'Der Zugang von außen ist nicht freigegeben, deshalb meldet sich gerade keine Anwendung an. Zugelassene Anwendungen: 1. Aktive Verbindungen: 1.');
    assert.equal(await page.getAttribute('#teamBridgeOauthStatus', 'data-state'), 'warn');
    assert.equal(await text(page, '#teamBridgeOauthIssuer'), 'https://bridge.test.invalid');
    assert.equal(await text(page, '#teamBridgeOauthResource'), 'https://bridge.test.invalid/mcp');
    assert.deepEqual(await page.$$eval('#teamBridgeOauthClients .team-bridge-client', l => l.map(f => [f.querySelector('[data-field="client_id"]').value,
      f.querySelector('[data-field="redirect_uris"]').value])), [['https://client.test.invalid/oauth/client.json', 'https://client.test.invalid/callback']]);
    assert.equal(await page.isHidden('#teamBridgeOauthEmpty'), true);
    const entry = '#teamBridgeOauthClients .team-bridge-client';
    await page.click(entry + ' button:has-text("PRÜFEN")');
    await waitText(page, entry + ' .team-bridge-client-check', /Anmeldeart/);
    assert.deepEqual(await page.$$eval(entry + ' .team-bridge-client-check p', l => l.map(x => x.textContent)), [
      'Dokument gelesen: <b>Test-Client</b>', 'Anmeldeart: Signierte Zusicherung (private_key_jwt)', 'Rücksprungadressen im Dokument:',
      'https://client.test.invalid/callback eingetragen', 'https://client.test.invalid/other nicht eingetragen']);
    assert.equal(await page.$$eval(entry + ' .team-bridge-client-check b', l => l.length), 0, 'the name of the document is text');
    let check = srv.adminCalls.filter(c => c.action === 'team_bridge_oauth_check').pop();
    assert.deepEqual([check.method, check.csrf, check.body], ['POST', 'tok-tb', {client_id: 'https://client.test.invalid/oauth/client.json'}]);
    // A second application with a secret in its document: refused by the check, named.
    await page.click('#teamBridgeOauthAdd');
    const second = '#teamBridgeOauthClients .team-bridge-client:nth-child(2)';
    await page.fill(second + ' [data-field="client_id"]', 'http://plain.test.invalid/client.json');
    await page.click(second + ' button:has-text("PRÜFEN")');
    assert.equal(await text(page, second + ' .team-bridge-client-check'), 'Bitte eine HTTPS-Adresse eintragen.');
    assert.equal(srv.adminCalls.filter(c => c.action === 'team_bridge_oauth_check').length, 1, 'no check without HTTPS');
    await page.fill(second + ' [data-field="client_id"]', 'https://secret.test.invalid/client.json');
    await page.fill(second + ' [data-field="redirect_uris"]', 'https://secret.test.invalid/cb\n\n  https://secret.test.invalid/cb2  ');
    await page.click(second + ' button:has-text("PRÜFEN")');
    assert.equal(await waitText(page, second + ' .team-bridge-client-check', /Geheimnis/),
      'Das Dokument enthält ein Geheimnis. CoreAI nimmt keine Anwendung mit geteiltem Geheimnis an.');
    // A half-filled entry never leaves the page; an empty one is dropped.
    await page.click('#teamBridgeOauthAdd');
    await page.fill('#teamBridgeOauthClients .team-bridge-client:nth-child(3) [data-field="client_id"]', 'https://half.test.invalid/client.json');
    await page.click('#teamBridgeOauthSave');
    assert.equal(await text(page, '#teamBridgeOauthHint'), 'Bitte die Werte prüfen.');
    assert.equal(srv.adminCalls.filter(c => c.action === 'team_bridge_oauth_save').length, 0);
    assert.equal(await page.getAttribute('#teamBridgeOauthClients .team-bridge-client:nth-child(3) [data-field="redirect_uris"]', 'aria-invalid'), 'true');
    await page.fill('#teamBridgeOauthClients .team-bridge-client:nth-child(3) [data-field="client_id"]', '');
    await page.click('#teamBridgeOauthSave');
    assert.equal(await waitText(page, '#teamBridgeOauthHint', /Gespeichert/), 'Gespeichert. Die Anmeldung nutzt die Liste ab sofort.');
    let oauthSave = srv.adminCalls.filter(c => c.action === 'team_bridge_oauth_save').pop();
    assert.deepEqual([oauthSave.method, oauthSave.csrf, oauthSave.body], ['POST', 'tok-tb', {clients: [
      {client_id: 'https://client.test.invalid/oauth/client.json', redirect_uris: ['https://client.test.invalid/callback']},
      {client_id: 'https://secret.test.invalid/client.json', redirect_uris: ['https://secret.test.invalid/cb', 'https://secret.test.invalid/cb2']}]}]);
    assert.equal(await page.$$eval('#teamBridgeOauthClients .team-bridge-client', l => l.length), 2, 'drawn again from the answer');
    assert.match(await text(page, '#teamBridgeOauthStatus'), /Zugelassene Anwendungen: 2\./);
    // 0.9.58: an application's optional client certificate: both fields or none, and kept when the list is saved again.
    const firstEntry = '#teamBridgeOauthClients .team-bridge-client:nth-child(1)';
    assert.deepEqual(await page.$$eval(firstEntry + ' .settings-field strong', l => l.map(x => x.textContent)),
      ['ADRESSE DES BESCHREIBUNGSDOKUMENTS', 'RÜCKSPRUNGADRESSEN', 'NAME IM CLIENTZERTIFIKAT', 'AUSSTELLER DES CLIENTZERTIFIKATS']);
    assert.deepEqual(await page.$$eval(firstEntry + ' .settings-field small', l => l.slice(2).map(x => x.textContent)), [
      'Freiwillig. Der DNS-Name, den das Zertifikat der Anwendung tragen muss. Leer lassen: kein Zertifikat verlangt.',
      'Zwischen- und Wurzelzertifikat im PEM-Format, höchstens 4. Gilt zusätzlich zur Anmeldung und nur, wenn der Webserver davor das Zertifikat weiterreicht.']);
    assert.deepEqual(await page.$$eval(firstEntry + ' [data-field^="cert_"]', l => l.map(f => f.value)), ['', ''], 'no rule: both fields empty');
    const savesBefore = srv.adminCalls.filter(c => c.action === 'team_bridge_oauth_save').length;
    await page.fill(firstEntry + ' [data-field="cert_dns_name"]', 'Client.Test.Invalid');
    await page.click('#teamBridgeOauthSave');
    assert.equal(await text(page, '#teamBridgeOauthHint'), 'Bitte die Werte prüfen.');
    assert.equal(await page.getAttribute(firstEntry + ' [data-field="cert_ca"]', 'aria-invalid'), 'true', 'a name without issuers is marked');
    const pem = '-----BEGIN CERTIFICATE-----\nMIIBtest\n-----END CERTIFICATE-----';
    await page.fill(firstEntry + ' [data-field="cert_ca"]', pem);
    for (const wrong of ['*.test.invalid', '192.0.2.1', 'localhost']) {
      await page.fill(firstEntry + ' [data-field="cert_dns_name"]', wrong);
      await page.click('#teamBridgeOauthSave');
      assert.equal(await page.getAttribute(firstEntry + ' [data-field="cert_dns_name"]', 'aria-invalid'), 'true', 'no wildcard, address or single label: ' + wrong);
    }
    assert.equal(srv.adminCalls.filter(c => c.action === 'team_bridge_oauth_save').length, savesBefore, 'nothing half-filled leaves the page');
    await page.fill(firstEntry + ' [data-field="cert_dns_name"]', 'Client.Test.Invalid');
    await page.click('#teamBridgeOauthSave');
    await waitText(page, '#teamBridgeOauthHint', /Gespeichert/);
    const withCert = [
      {client_id: 'https://client.test.invalid/oauth/client.json', redirect_uris: ['https://client.test.invalid/callback'], cert: {dns_name: 'client.test.invalid', ca: pem}},
      {client_id: 'https://secret.test.invalid/client.json', redirect_uris: ['https://secret.test.invalid/cb', 'https://secret.test.invalid/cb2']}];
    assert.deepEqual(srv.adminCalls.filter(c => c.action === 'team_bridge_oauth_save').pop().body, {clients: withCert}, 'the rule goes with its application');
    assert.deepEqual(await page.$$eval(firstEntry + ' [data-field^="cert_"]', l => l.map(f => f.value)), ['client.test.invalid', pem], 'drawn again with its rule');
    await page.click('#teamBridgeOauthSave');
    await waitText(page, '#teamBridgeOauthHint', /Gespeichert/);
    assert.deepEqual(srv.adminCalls.filter(c => c.action === 'team_bridge_oauth_save').pop().body, {clients: withCert}, 'saving again keeps the rule');
    await page.fill(firstEntry + ' [data-field="cert_dns_name"]', '');
    await page.fill(firstEntry + ' [data-field="cert_ca"]', '  ');
    await page.click('#teamBridgeOauthSave');
    await waitText(page, '#teamBridgeOauthHint', /Gespeichert/);
    assert.deepEqual(srv.adminCalls.filter(c => c.action === 'team_bridge_oauth_save').pop().body.clients[0],
      {client_id: 'https://client.test.invalid/oauth/client.json', redirect_uris: ['https://client.test.invalid/callback']}, 'both emptied: no rule');
    // At most four applications; removing one counts only once saved.
    await page.click('#teamBridgeOauthAdd');
    await page.click('#teamBridgeOauthAdd');
    assert.equal(await page.isDisabled('#teamBridgeOauthAdd'), true, 'four at most');
    await page.click('#teamBridgeOauthClients .team-bridge-client:nth-child(4) button:has-text("ENTFERNEN")');
    assert.equal(await page.isDisabled('#teamBridgeOauthAdd'), false);
    assert.equal(await text(page, '#teamBridgeOauthHint'), 'Entfernt. Erst nach dem Speichern gilt die Liste.');
    if (shots) await page.locator('#teamBridgeCard').screenshot({path: path.join(shots, 'admin-team-bridge.png')});
    assert.deepEqual(errors, []);
    await context.close();

    // Never set up: closed, and said so.
    ({page, srv, errors, context} = await open(browser, 'admin/index.html#admin-betrieb', 0, {}, {accounts: [], valid: false}));
    assert.equal(await waitText(page, '#teamBridgeStatus', /Geschlossen/), 'Geschlossen: für kein Konto geöffnet. Noch nie eingestellt.');
    assert.equal(await page.isDisabled('#teamBridgeStop'), true);
    await context.close();

    // A failed check: the release cannot be switched on, and the card says what is missing.
    ({page, srv, errors, context} = await open(browser, 'admin/index.html#admin-betrieb', 0, {}, {check: {ready: false, endpoint: null, items: [
      {id: 'https_address', required: true, ok: false}, {id: 'account_ready', required: true, ok: true},
      {id: 'short_keys', required: true, ok: false, active: 2, long: 1, max_days: 7}]}}));
    assert.equal(await waitText(page, '#teamBridgeCheckStatus', /bestanden/), 'Zugang von außen: nicht freigegeben. Die Sicherheitsprüfung ist nicht bestanden.');
    assert.equal(await page.isDisabled('#teamBridgeExternal'), true);
    assert.deepEqual(await page.$$eval('#teamBridgeChecks li', l => l.map(li => li.textContent)), [
      'Fehlt Die Installation hat keine nutzbare HTTPS-Adresse. Sie steht in api/config.local.php (STU_PUBLIC_BASE_URL).',
      'Erfüllt Das geöffnete Konto ist bereit.',
      'Fehlt Mindestens ein gültiger Schlüssel gilt länger als 7 Tage. Bitte ihn auf der Seite Team-Brücke widerrufen.']);
    assert.equal(await page.isHidden('#teamBridgeEndpointRow'), true, 'no address without HTTPS');
    assert.deepEqual(errors, []);
    await context.close();

    // 0.9.57: an installation without an HTTPS address without a sub-path offers no sign-in.
    ({page, srv, errors, context} = await open(browser, 'admin/index.html#admin-betrieb', 0, {}, {external: true, oauth: {available: false, urls: null,
      clients: [], max_clients: 4, max_redirects: 4, active_connections: 0}}));
    assert.equal(await waitText(page, '#teamBridgeOauthStatus', /Unterpfad/),
      'Diese Installation bietet die Anmeldung nicht an. Sie braucht eine HTTPS-Adresse ohne Unterpfad (STU_PUBLIC_BASE_URL in api/config.local.php).');
    assert.equal(await page.isHidden('#teamBridgeOauthUrls'), true);
    assert.equal(await page.isVisible('#teamBridgeOauthEmpty'), true);
    await context.close();
    // Released and offered: ready.
    ({page, srv, errors, context} = await open(browser, 'admin/index.html#admin-betrieb', 0, {}, {external: true}));
    assert.equal(await waitText(page, '#teamBridgeOauthStatus', /Zugelassene/), 'Zugelassene Anwendungen: 1. Aktive Verbindungen: 1.');
    assert.equal(await page.getAttribute('#teamBridgeOauthStatus', 'data-state'), 'ready');
    assert.deepEqual(errors, []);
    await context.close();

    // 0.9.62: the last sign-in attempts. What CoreAI saw, as text; an application not yet listed (or a callback not
    // accepted) is copied into the form, never saved by itself; the list is emptied with exactly an empty body.
    ({page, srv, errors, context} = await open(browser, 'admin/index.html#admin-betrieb', 0, {}, {external: true}));
    await waitText(page, '#teamBridgeOauthStatus', /Zugelassene/);
    const attemptRows = () => page.$$eval('#teamBridgeAttempts tr', l => l.map(r => ({result: r.getAttribute('data-result'),
      cells: Array.from(r.cells, c => Array.from(c.querySelectorAll('p, small, code')).length
        ? Array.from(c.children, x => Array.from(x.childNodes, n => n.textContent).join('|')) : [c.textContent]),
      button: r.querySelector('button') ? r.querySelector('button').textContent : null})));
    assert.equal(await page.isVisible('#teamBridgeAttemptsWrap'), true);
    assert.equal(await page.isHidden('#teamBridgeAttemptsEmpty'), true);
    assert.deepEqual(await page.$$eval('#teamBridgeAttemptsWrap th', l => l.map(x => x.textContent)), ['ZEIT', 'SCHRITT', 'ANWENDUNG', 'ERGEBNIS', 'ANZAHL', '']);
    assert.deepEqual(await attemptRows(), [
      {result: 'issued', cells: [['28.12.2026, 10:09 Uhr'], ['Zugang'], ['https://client.test.invalid/oauth/client.json'], ['Zugang ausgestellt'], ['1'], ['']], button: null},
      {result: 'client_not_listed', cells: [['28.12.2026, 10:08 Uhr'], ['Anfrage'],
        ['https://stranger.test.invalid/<b>client</b>.json', 'Rücksprungadresse|https://stranger.test.invalid/cb'],
        ['Die Anwendung steht nicht in der Liste'], ['2'], ['IN DIE LISTE ÜBERNEHMEN']], button: 'IN DIE LISTE ÜBERNEHMEN'},
      {result: 'callback_not_accepted', cells: [['28.12.2026, 10:07 Uhr'], ['Anfrage'],
        ['https://client.test.invalid/oauth/client.json', 'Rücksprungadresse|https://client.test.invalid/other'],
        ['Diese Rücksprungadresse ist nicht zugelassen'], ['1'], ['IN DIE LISTE ÜBERNEHMEN']], button: 'IN DIE LISTE ÜBERNEHMEN'},
      {result: 'document_refused', cells: [['28.12.2026, 10:06 Uhr'], ['Anfrage'],
        ['https://secret.test.invalid/client.json', 'Rücksprungadresse|https://secret.test.invalid/cb'],
        ['Das Beschreibungsdokument wurde abgelehnt', 'Das Dokument enthält ein Geheimnis. CoreAI nimmt keine Anwendung mit geteiltem Geheimnis an.'],
        ['1'], ['IN DIE LISTE ÜBERNEHMEN']], button: 'IN DIE LISTE ÜBERNEHMEN'},
      {result: 'invalid_target', cells: [['28.12.2026, 10:04 Uhr'], ['Anfrage'],
        ['https://client.test.invalid/oauth/client.json', 'Rücksprungadresse|https://client.test.invalid/callback'],
        ['Die Anwendung nennt eine andere MCP-Adresse', 'Hinweis von CoreAI|<i>resource is not this server</i>',
          'Genannte MCP-Adresse|https://elsewhere.test.invalid/mcp'], ['1'], ['']], button: null},
      {result: 'declined', cells: [['28.12.2026, 10:03 Uhr'], ['Anmeldeseite'],
        ['https://client.test.invalid/oauth/client.json', 'Rücksprungadresse|https://client.test.invalid/callback'],
        ['Auf der Anmeldeseite abgelehnt'], ['1'], ['']], button: null}]);
    assert.equal(await page.$$eval('#teamBridgeAttempts b, #teamBridgeAttempts i', l => l.length), 0, 'what CoreAI saw is text');
    assert.equal(await page.isVisible('#teamBridgeAttemptsClear'), true);
    // Taking over a stranger: a new entry with its address and callback; nothing is sent.
    const callsBefore = srv.adminCalls.length;
    await page.click('#teamBridgeAttempts tr:nth-child(2) button');
    const entries = () => page.$$eval('#teamBridgeOauthClients .team-bridge-client', l => l.map(f => [f.querySelector('[data-field="client_id"]').value,
      f.querySelector('[data-field="redirect_uris"]').value]));
    assert.deepEqual(await entries(), [['https://client.test.invalid/oauth/client.json', 'https://client.test.invalid/callback'],
      ['https://stranger.test.invalid/<b>client</b>.json', 'https://stranger.test.invalid/cb']]);
    assert.equal(await text(page, '#teamBridgeAttemptsHint'), 'Übernommen. Bitte die Anwendung PRÜFEN und dann ANWENDUNGEN SPEICHERN.');
    assert.equal(await text(page, '#teamBridgeOauthHint'), 'Erst nach dem Speichern gilt die Liste.');
    assert.equal(await page.evaluate(() => document.activeElement && document.activeElement.textContent), 'PRÜFEN', 'on to the check');
    // Taking it over again changes nothing; a callback not accepted goes to the entry already listed.
    await page.click('#teamBridgeAttempts tr:nth-child(2) button');
    await page.click('#teamBridgeAttempts tr:nth-child(3) button');
    assert.deepEqual(await entries(), [['https://client.test.invalid/oauth/client.json', 'https://client.test.invalid/callback\nhttps://client.test.invalid/other'],
      ['https://stranger.test.invalid/<b>client</b>.json', 'https://stranger.test.invalid/cb']]);
    assert.equal(srv.adminCalls.length, callsBefore, 'taking over sends nothing');
    // The list is full at four: a fifth application is not taken over.
    await page.click('#teamBridgeAttempts tr:nth-child(4) button');
    await page.click('#teamBridgeOauthAdd');
    assert.equal(await page.isDisabled('#teamBridgeOauthAdd'), true);
    await page.evaluate(() => { document.querySelector('#teamBridgeOauthClients .team-bridge-client:nth-child(2) [data-field="client_id"]').value = 'https://other.test.invalid/c.json'; });
    await page.click('#teamBridgeAttempts tr:nth-child(2) button');
    assert.equal(await text(page, '#teamBridgeAttemptsHint'), 'Die Liste ist voll. Bitte erst eine Anwendung entfernen.');
    assert.equal(await page.$$eval('#teamBridgeOauthClients .team-bridge-client', l => l.length), 4);
    // Emptying the list: exactly an empty body, the form above keeps what is not saved yet.
    await page.click('#teamBridgeAttemptsClear');
    assert.equal(await waitText(page, '#teamBridgeAttemptsHint', /leer/), 'Die Liste ist leer.');
    const cleared = srv.adminCalls.filter(c => c.action === 'team_bridge_oauth_attempts_clear');
    assert.deepEqual(cleared.map(c => [c.method, c.csrf, c.body]), [['POST', 'tok-tb', {}]]);
    assert.equal(await page.isHidden('#teamBridgeAttemptsWrap'), true);
    assert.equal(await page.isVisible('#teamBridgeAttemptsEmpty'), true);
    assert.equal(await text(page, '#teamBridgeAttemptsEmpty'), 'Noch keine Anmeldeversuche.');
    assert.equal(await page.isHidden('#teamBridgeAttemptsClear'), true);
    assert.equal(await page.$$eval('#teamBridgeOauthClients .team-bridge-client', l => l.length), 4, 'the unsaved form stays');
    assert.equal(srv.adminCalls.filter(c => c.action === 'team_bridge_oauth_save').length, 0, 'nothing saved by itself');
    if (shots) await page.locator('#teamBridgeCard').screenshot({path: path.join(shots, 'admin-team-bridge-attempts.png')});
    assert.deepEqual(errors, []);
    await context.close();
    // A refused clear is named and the list stays.
    ({page, srv, errors, context} = await open(browser, 'admin/index.html#admin-betrieb', 0, {}, {external: true}));
    await waitText(page, '#teamBridgeOauthStatus', /Zugelassene/);
    srv.a.box.fail = 500;
    await page.click('#teamBridgeAttemptsClear');
    assert.equal(await waitText(page, '#teamBridgeAttemptsHint', /Fehlerprotokoll/), 'Die Team-Brücke ist gerade nicht erreichbar. Details stehen im Fehlerprotokoll.');
    assert.equal(await page.$$eval('#teamBridgeAttempts tr', l => l.length), 6);
    assert.equal(await page.isDisabled('#teamBridgeAttemptsClear'), false);
    await context.close();

    // A load error is named on the card.
    ({page, srv, errors, context} = await open(browser, 'admin/index.html#admin-betrieb', 0, {}, {fail: 500}));
    assert.equal(await waitText(page, '#teamBridgeStatus', /Fehlerprotokoll/), 'Team-Brücke: Die Team-Brücke ist gerade nicht erreichbar. Details stehen im Fehlerprotokoll.');
    assert.deepEqual(errors, []);
    await context.close();

    // The card in English.
    ({page, srv, errors, context} = await open(browser, 'admin/index.html#admin-betrieb', 0, {}, {}, {lang: 'en'}));
    await page.waitForSelector('#teamBridgeCard:not([hidden])');
    assert.equal(await waitText(page, '#teamBridgeStatus', /account/), 'Open for account 1.');
    assert.equal(await text(page, '#adminTeamBridgeTitle'), 'Team bridge');
    assert.equal(await text(page, '#teamBridgeCounts'), 'Last 24 hours: 1 done, 1 repeated, 2 refused.');
    assert.equal(await text(page, '#teamBridgeCheckStatus'), 'Access from outside: not released. The security check has passed; you can release it.');
    assert.equal(await text(page, '#teamBridgeChecks li:first-child'), 'Met The installation has an HTTPS address.');
    assert.deepEqual(await page.$$eval('#teamBridgeLog tr', l => l.map(r => Array.from(r.cells, c => c.textContent))), [
      ['28/12/2026, 10:04', 'Test Beta', 'Message sent', 'Refused', 'Too many messages in one minute. Please wait a moment.'],
      ['28/12/2026, 10:03', 'Test Alpha', 'Read state reported', 'Repeated', ''],
      ['28/12/2026, 10:02', 'No. 99', 'Signed in with a key', 'Refused', 'The key was revoked.'],
      ['28/12/2026, 10:01', 'Inhaber', 'Message sent', 'Done', '']]);
    assert.deepEqual(await page.$$eval('#teamBridgeParticipants tr', l => l.map(r => Array.from(r.cells, c => c.textContent))), [
      ['1', 'Inhaber', 'Account', 'Signed-in account', 'On'],
      ['2', 'Test Alpha', 'TCI (test)', 'Test connection', 'On'],
      ['3', 'Test Beta', 'TCI (test)', 'REST key', 'Off']]);
    english = await page.evaluate(() => {
      const card = document.getElementById('teamBridgeCard').cloneNode(true);
      card.querySelectorAll('[data-no-translate], option').forEach(n => n.remove());
      return card.textContent.replace(/\s+/g, ' ');
    });
    assert.doesNotMatch(english, GERMAN, 'no German left on the card: ' + english);
    // 0.9.57: the applications in English; addresses stay as written.
    assert.equal(await text(page, '#teamBridgeOauthStatus'),
      'The access from outside is not released, so no application signs in right now. Allowed applications: 1. Active connections: 1.');
    await page.click('#teamBridgeOauthClients .team-bridge-client button:has-text("CHECK")');
    await waitText(page, '#teamBridgeOauthClients .team-bridge-client-check', /Sign-in method/);
    assert.deepEqual(await page.$$eval('#teamBridgeOauthClients .team-bridge-client-check p', l => l.map(x => x.textContent)), [
      'Document read: <b>Test-Client</b>', 'Sign-in method: Signed assertion (private_key_jwt)', 'Callback addresses in the document:',
      'https://client.test.invalid/callback entered', 'https://client.test.invalid/other not entered']);
    english = await page.evaluate(() => {
      const card = document.getElementById('teamBridgeCard').cloneNode(true);
      card.querySelectorAll('[data-no-translate], option, code').forEach(n => n.remove());
      return card.textContent.replace(/\s+/g, ' ');
    });
    assert.doesNotMatch(english, GERMAN, 'no German left with the applications: ' + english);
    // 0.9.62: the last sign-in attempts in English; addresses and CoreAI's hints stay as written.
    assert.deepEqual(await page.$$eval('#teamBridgeAttemptsWrap th', l => l.map(x => x.textContent)), ['TIME', 'STEP', 'APPLICATION', 'RESULT', 'COUNT', '']);
    assert.deepEqual(await page.$$eval('#teamBridgeAttempts tr', l => l.map(r => [r.cells[0].textContent, r.cells[1].textContent,
      Array.from(r.cells[3].children, x => Array.from(x.childNodes, n => n.textContent).join('|')), r.querySelector('button') ? r.querySelector('button').textContent : null])), [
      ['28/12/2026, 10:09', 'Access', ['Access issued'], null],
      ['28/12/2026, 10:08', 'Request', ['The application is not on the list'], 'ADD TO THE LIST'],
      ['28/12/2026, 10:07', 'Request', ['This callback address is not allowed'], 'ADD TO THE LIST'],
      ['28/12/2026, 10:06', 'Request', ['The description document was refused', 'The document holds a secret. CoreAI accepts no application with a shared secret.'], 'ADD TO THE LIST'],
      ['28/12/2026, 10:04', 'Request', ['The application names another MCP address', 'Hint from CoreAI|<i>resource is not this server</i>',
        'MCP address named|https://elsewhere.test.invalid/mcp'], null],
      ['28/12/2026, 10:03', 'Connect page', ['Declined on the connect page'], null]]);
    assert.equal(await page.$$eval('#teamBridgeAttempts tr:nth-child(2) td:nth-child(3) small', l => l.map(x => x.textContent).join()), 'Callback address');
    await page.click('#teamBridgeAttempts tr:nth-child(2) button');
    assert.equal(await text(page, '#teamBridgeAttemptsHint'), 'Added. Please CHECK the application and then SAVE APPLICATIONS.');
    assert.equal(await text(page, '#teamBridgeOauthHint'), 'The list applies only once it is saved.');
    english = await page.evaluate(() => {
      const card = document.getElementById('teamBridgeCard').cloneNode(true);
      card.querySelectorAll('[data-no-translate], option, code, textarea, input').forEach(n => n.remove());
      return card.textContent.replace(/\s+/g, ' ');
    });
    assert.doesNotMatch(english, GERMAN, 'no German left with the attempts: ' + english);
    await page.click('#teamBridgeAttemptsClear');
    assert.equal(await waitText(page, '#teamBridgeAttemptsHint', /empty/), 'The list is empty.');
    assert.equal(await text(page, '#teamBridgeAttemptsEmpty'), 'No sign-in attempts yet.');
    await page.click('#teamBridgeSave');
    assert.equal(await waitText(page, '#teamBridgeHint', /Saved/), 'Saved. The team bridge uses these values from now on.');
    assert.deepEqual(errors, []);
    await context.close();

    // An Admin: Betrieb yes, the card never.
    ({page, srv, errors, context} = await open(browser, 'admin/index.html#admin-betrieb', 1));
    await page.waitForSelector('#view-admin-betrieb:not([hidden])');
    await until(() => srv.adminCalls.some(c => c.action === 'team_bridge_settings'), 'the card asks once');
    await page.waitForTimeout(150);
    assert.equal(srv.adminCalls.length, 1);
    assert.equal(await page.isVisible('#teamBridgeCard'), false, 'hidden for an Admin');
    assert.deepEqual(errors, []);
    await context.close();

    // The card on a phone.
    ({page, srv, errors, context} = await open(browser, 'admin/index.html#admin-betrieb', 0, {}, {}, {viewport: {width: 390, height: 844}}));
    await waitText(page, '#teamBridgeStatus', /Konto/);
    await page.locator('#teamBridgeCard').scrollIntoViewIfNeeded();
    assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth), 'no sideways scrolling');
    const card = await page.locator('#teamBridgeCard').boundingBox();
    assert.ok(card.x >= 0 && card.x + card.width <= 390, 'card inside the screen');
    if (shots) await page.locator('#teamBridgeCard').screenshot({path: path.join(shots, 'admin-team-bridge-phone.png')});
    assert.deepEqual(errors, []);
    await context.close();

    // 9. 0.9.57: the connect page. Who asks is text; the code is checked first; back only to the client's callback.
    const CONNECT = 'connect.html#request=' + SEALED;
    const BACK = 'https://client.test.invalid/callback?';
    const ISS = '&iss=' + encodeURIComponent('http://coreui.test');
    ({page, srv, errors, context} = await open(browser, CONNECT, 0));
    await page.waitForSelector('#connectRequest:not([hidden])');
    assert.equal(await page.isHidden('#connectStatus'), true);
    assert.equal(await page.textContent('#connectClient'), '<img src=x onerror="window.__connectXss=1">Test-Client & Co', 'the name is text');
    assert.equal(await page.$$eval('#connectRequest img', l => l.length), 0);
    assert.equal(await page.evaluate(() => window.__connectXss), undefined);
    assert.deepEqual([await text(page, '#connectHost'), await text(page, '#connectBack'), await text(page, '#connectAsks')],
      ['client.test.invalid', 'client.test.invalid', 'Lesen, Schreiben']);
    assert.deepEqual(await page.$$eval('#connectClient, #connectHost, #connectBack, #connectParticipant, #connectCode', l => l.map(x => x.getAttribute('data-no-translate'))),
      ['', '', '', '', ''], 'names, addresses and the code as written');
    assert.equal(await page.isVisible('#connectRefresh'), true);
    assert.equal(await page.isDisabled('#connectApprove'), true, 'no connection before the code is checked');
    assert.equal(await page.isHidden('#connectPreview'), true);
    assert.deepEqual(await page.$eval('#connectCode', i => [i.autocomplete, i.maxLength, i.spellcheck]), ['off', 20, false]);
    assert.equal(await page.title(), 'CoreAI: TCI Interface - Verbindung bestätigen');
    let call = srv.c.calls[0];
    assert.deepEqual([call.step, call.method, call.query, call.raw, call.type], ['pending', 'POST', '?step=pending', JSON.stringify({request: SEALED}), 'application/json']);
    assert.equal(call.cookie, '', 'the CoreAI sign-in is never sent');
    assert.equal(call.referer, '', 'no referrer');
    // A code in the wrong form is not sent; a wrong code is refused by the server.
    await page.fill('#connectCode', 'abc');
    await page.click('#connectCheck');
    assert.equal(await text(page, '#connectHint'), 'Der Verbindungscode ist falsch, abgelaufen oder schon benutzt.');
    assert.equal(srv.c.calls.length, 1);
    await page.fill('#connectCode', 'AAAA-BBBB-CCCC');
    await page.click('#connectCheck');
    await until(() => srv.c.calls.length === 2, 'the wrong code');
    assert.equal(await waitText(page, '#connectHint', /falsch/), 'Der Verbindungscode ist falsch, abgelaufen oder schon benutzt.');
    assert.equal(await page.getAttribute('#connectHint', 'data-state'), 'error');
    assert.deepEqual([srv.c.calls[1].step, srv.c.calls[1].body], ['preview', {request: SEALED, code: 'AAAA-BBBB-CCCC'}]);
    assert.equal(await page.isDisabled('#connectApprove'), true);
    // The right code, typed small and with spaces: what it gives is shown before connecting.
    await page.fill('#connectCode', 'k7m2 pq4r wx9z');
    await page.click('#connectCheck');
    assert.equal(await waitText(page, '#connectHint', /passt/), 'Der Code passt. Prüfe die Angaben und verbinde dann.');
    assert.deepEqual([await text(page, '#connectParticipant'), await text(page, '#connectScopes'), await text(page, '#connectDays')], ['Test Alpha', 'Lesen, Schreiben', '3 Tage']);
    assert.equal(await page.isDisabled('#connectApprove'), false);
    // Another code in the field: checked again first.
    await page.fill('#connectCode', 'k7m2 pq4r wx9y');
    assert.equal(await page.isDisabled('#connectApprove'), true);
    assert.equal(await page.isHidden('#connectPreview'), true);
    // Even with the button forced on, nothing connects for a code that was not checked as it stands.
    await page.evaluate(() => { const b = document.getElementById('connectApprove'); b.disabled = false; b.click(); });
    await page.waitForTimeout(100);
    assert.equal(srv.c.calls.filter(c => c.step === 'approve').length, 0, 'no approve for an unchecked code');
    await page.fill('#connectCode', 'k7m2 pq4r wx9z');
    assert.equal(await page.isDisabled('#connectApprove'), true, 'the same code again is checked again');
    await page.click('#connectCheck');
    await waitText(page, '#connectHint', /passt/);
    if (shots) await page.screenshot({path: path.join(shots, 'team-bridge-connect.png')});
    await page.click('#connectApprove');
    await until(() => srv.back.length === 1, 'back to the application');
    assert.equal(srv.back[0], BACK + 'code=def50200abc&state=st-123' + ISS, 'its own callback with code, state and iss');
    const approved = srv.c.calls.find(c => c.step === 'approve');
    assert.deepEqual([approved.raw, approved.method], [JSON.stringify({request: SEALED, code: 'k7m2 pq4r wx9z'}), 'POST']);
    assert.deepEqual(srv.c.calls.map(c => c.step), ['pending', 'preview', 'preview', 'preview', 'approve']);
    assert.ok(srv.c.calls.every(c => c.cookie === '' && c.method === 'POST' && c.type === 'application/json'), 'no request sent the sign-in');
    assert.deepEqual(errors, []);
    await context.close();

    // Declining goes back too, with access_denied and without a code.
    ({page, srv, errors, context} = await open(browser, CONNECT, 0));
    await page.waitForSelector('#connectRequest:not([hidden])');
    await page.click('#connectDeny');
    await until(() => srv.back.length === 1, 'back after declining');
    assert.equal(srv.back[0], BACK + 'error=access_denied&error_description=the+connection+was+not+confirmed&state=st-123' + ISS);
    assert.deepEqual(srv.c.calls.map(c => [c.step, c.raw]), [['pending', JSON.stringify({request: SEALED})], ['deny', JSON.stringify({request: SEALED})]]);
    assert.deepEqual(errors, []);
    await context.close();

    // A reason from CoreAI, no request at all, an ended request: the end of the page, nothing asked or sent.
    for (const [target, start, expected, steps] of [
      ['connect.html#error=unknown_client', {}, 'Diese Anwendung ist nicht zugelassen, oder ihr Beschreibungsdokument ließ sich nicht lesen. Der Inhaber trägt erlaubte Anwendungen in Admin Core unter Betrieb > Team-Brücke ein; unter Letzte Anmeldeversuche steht dort, was CoreAI gesehen hat.', []],
      ['connect.html#error=unknown_callback', {}, 'Die Rücksprungadresse dieser Anwendung ist nicht zugelassen. Der Inhaber prüft sie in Admin Core unter Betrieb > Team-Brücke, unter Letzte Anmeldeversuche.', []],
      ['connect.html', {}, 'Diese Seite wurde ohne Anmeldung geöffnet.', []],
      ['connect.html#other=1', {}, 'Diese Seite wurde ohne Anmeldung geöffnet.', []],
      [CONNECT, {expired: true}, 'Die Anmeldung hat zu lange gedauert. Bitte in der Anwendung neu beginnen.', ['pending']],
      ['connect.html#request=czE6other', {}, 'Diese Anmeldung gilt nicht mehr. Bitte in der Anwendung neu beginnen.', ['pending']],
      [CONNECT, {pending: {status: 403, error: 'foreign_origin'}}, 'Diese Anfrage kam nicht von CoreAI selbst.', ['pending']],
    ]) {
      ({page, srv, errors, context} = await open(browser, target, 0, {}, {}, {connect: start}));
      await page.waitForSelector('#connectError:not([hidden])');
      assert.equal(await text(page, '#connectErrorText'), expected, target);
      assert.equal(await page.isHidden('#connectRequest'), true);
      assert.equal(await page.isHidden('#connectStatus'), true);
      await page.waitForTimeout(100);
      assert.deepEqual(srv.c.calls.map(c => c.step), steps, target);
      assert.deepEqual(errors, []);
      await context.close();
    }

    // Unreachable: said so in the banner, nothing pretended.
    ({page, srv, errors, context} = await open(browser, CONNECT, 0, {}, {}, {connect: {pending: {status: 503, error: 'temporarily_unavailable'}}}));
    assert.equal(await waitText(page, '#connectStatus', /erreichbar/), 'Die Team-Brücke ist gerade nicht erreichbar. Bitte später erneut versuchen.');
    assert.equal(await page.getAttribute('#connectStatus', 'data-state'), 'error');
    assert.equal(await page.isHidden('#connectRequest'), true);
    await context.close();

    // Too many wrong codes: named, the request stays; a request spent meanwhile ends the page; never back to anything but HTTPS.
    ({page, srv, errors, context} = await open(browser, CONNECT, 0, {}, {}, {connect: {maxTries: 0}}));
    await page.waitForSelector('#connectRequest:not([hidden])');
    await page.fill('#connectCode', CODE);
    await page.click('#connectCheck');
    assert.equal(await waitText(page, '#connectHint', /Zu viele/), 'Zu viele fehlgeschlagene Anmeldungen. Bitte später erneut versuchen.');
    assert.equal(await page.isVisible('#connectRequest'), true);
    srv.c.o.maxTries = 5;
    await page.click('#connectCheck');
    await waitText(page, '#connectHint', /passt/);
    srv.c.o.used = true;
    await page.click('#connectApprove');
    assert.equal(await waitText(page, '#connectErrorText', /gilt nicht mehr/), 'Diese Anmeldung gilt nicht mehr. Bitte in der Anwendung neu beginnen.');
    assert.equal(await page.inputValue('#connectCode'), '', 'the code is cleared');
    assert.deepEqual(srv.back, []);
    await context.close();
    ({page, srv, errors, context} = await open(browser, CONNECT, 0, {}, {}, {connect: {callback: 'javascript:window.__left=1//'}}));
    await page.waitForSelector('#connectRequest:not([hidden])');
    await page.fill('#connectCode', CODE);
    await page.click('#connectCheck');
    await waitText(page, '#connectHint', /passt/);
    await page.click('#connectApprove');
    assert.equal(await waitText(page, '#connectErrorText', /gilt nicht mehr/), 'Diese Anmeldung gilt nicht mehr. Bitte in der Anwendung neu beginnen.');
    assert.equal(await page.evaluate(() => window.__left), undefined, 'no address but HTTPS is followed');
    assert.equal(new URL(page.url()).pathname, '/connect.html');
    assert.deepEqual(errors, []);
    await context.close();

    // The connect page in English; what the application and the participant are called stays as written.
    ({page, srv, errors, context} = await open(browser, CONNECT, 0, {}, {}, {lang: 'en'}));
    await page.waitForSelector('#connectRequest:not([hidden])');
    assert.equal(await text(page, '#connectTitle'), 'Confirm connection');
    assert.equal(await text(page, '#connectAsk'), 'An application wants to connect to the team bridge for a TCI.');
    assert.equal(await text(page, '#connectAsks'), 'Read, Write');
    assert.equal(await page.textContent('#connectClient'), '<img src=x onerror="window.__connectXss=1">Test-Client & Co');
    await page.fill('#connectCode', 'AAAA-BBBB-CCCC');
    await page.click('#connectCheck');
    assert.equal(await waitText(page, '#connectHint', /wrong/), 'The connection code is wrong, has expired or was already used.');
    await page.fill('#connectCode', CODE);
    await page.click('#connectCheck');
    assert.equal(await waitText(page, '#connectHint', /fits/), 'The code fits. Check the details, then connect.');
    assert.deepEqual([await text(page, '#connectParticipant'), await text(page, '#connectScopes'), await text(page, '#connectDays')], ['Test Alpha', 'Read, Write', '3 days']);
    english = await ownWords(page);
    assert.doesNotMatch(english, GERMAN, 'no German left on the connect page: ' + english);
    assert.equal(await text(page, '.team-footer'), '© 2023-2026 Patrick Schildgen · Starlight Unit Studios. All rights reserved.');
    await context.close();
    ({page, srv, errors, context} = await open(browser, 'connect.html', 0, {}, {}, {lang: 'en'}));
    assert.equal(await waitText(page, '#connectErrorText', /without/), 'This page was opened without a sign-in.');
    assert.equal(await text(page, '#connectErrorTitle'), 'No connection possible');
    english = await ownWords(page);
    assert.doesNotMatch(english, GERMAN, 'no German left on the end of the connect page: ' + english);
    assert.deepEqual(errors, []);
    await context.close();

    // The connect page on a phone.
    ({page, srv, errors, context} = await open(browser, CONNECT, 0, {}, {}, {viewport: {width: 390, height: 844}}));
    await page.waitForSelector('#connectRequest:not([hidden])');
    await page.fill('#connectCode', CODE);
    await page.click('#connectCheck');
    await waitText(page, '#connectHint', /passt/);
    assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth), 'no sideways scrolling');
    for (const id of ['#connectRequest', '#connectApprove', '#connectDeny']) {
      const box = await page.locator(id).boundingBox();
      assert.ok(box && box.x >= 0 && box.x + box.width <= 390, id + ' inside the screen');
    }
    if (shots) await page.screenshot({path: path.join(shots, 'team-bridge-connect-phone.png'), fullPage: true});
    assert.deepEqual(errors, []);
    await context.close();

    console.log('CoreAI team bridge UI 0.9.62: conversation with receipts per recipient, messages as text, read on opening, confirm, '
      + 'send with CSRF and request key, lost answer sent again as one message, byte limit, 429, new and closed conversation, '
      + 'switch-off asks first, keys of hours or days shown once and cleared, connection codes shown once (two open at most, withdrawn, '
      + 'none while paused), connections ended only after asking, access from outside and its address, paused, closed and unreachable, '
      + 'English, phone; Admin Core card for the Inhaber only, release after the check, ended by another account, exact save, stop asks '
      + 'first, log without text, allowed applications checked against their document and saved exactly, their optional client certificate '
      + '(both fields or none, kept on saving again), the last sign-in attempts taken over and emptied, English; connect page with '
      + 'who asks as text, code checked first, back only to the HTTPS callback with state and iss, declined, ended and refused requests, '
      + 'no sign-in or referrer sent, English, phone OK');
  } finally {
    await browser.close();
  }
})().catch(error => { console.error(error); process.exit(1); });
