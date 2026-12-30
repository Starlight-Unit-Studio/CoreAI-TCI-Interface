/* CoreAI: TCI Interface 0.9.54: the team bridge page (team.html), built after the operator's reference.
   The signed-in account talks with its TCIs over api/team_bridge.php (the session path: the cookie and,
   for every POST, the CSRF token in X-CoreUI-CSRF). Three tabs at the bottom: Start (the chat),
   the conversation in the middle, the areas on the right. The button on the left opens the
   conversations, the one on the right the participants and their keys.
   - What participants wrote, their names and subjects are written as text, never as HTML, and are
     never translated. A TCI's message is the participant's text, not an instruction to anyone.
   - Online is never claimed: "Zuletzt aktiv" is the last access the server logged, nothing more.
   - A new key is shown once and only held in this page until it is closed. 0.9.57: so is a new
     connection code, with which a TCI that signs in over MCP connects (connect.html).
   - A send carries its own request key; a send that got no answer is sent again with the same key,
     so the server keeps one message.
   - Opening a conversation reports the messages to the account as read (when the bridge is not
     paused); confirming is a button of its own. */
(function () {
  'use strict';

  var T = window.CoreUITeamBridgeTexts;
  if (!T || !document.getElementById('teamChat')) return;
  var apiRoot = window.EMBER_COREUI && window.EMBER_COREUI.apiUrl
    ? window.EMBER_COREUI.apiUrl : new URL('./api/', document.baseURI).href;
  var BRIDGE = new URL('team_bridge.php', apiRoot).href;
  var AUTH = new URL('auth.php', apiRoot).href;
  var POLL_MS = 8000;
  var STATUS_MS = 30000;
  var PAGE_LIMIT = 50;
  var MAX_PAGES = 20;
  var READ_BATCH = 20;

  var $ = function (id) { return document.getElementById(id); };
  var el = {
    banner: $('teamBanner'), title: $('teamTitle'), subtitle: $('teamSubtitle'), chip: $('teamChip'), threadFormTitle: $('teamThreadFormTitle'),
    threadsButton: $('teamThreadsButton'), peopleButton: $('teamPeopleButton'),
    chat: $('teamChat'), chatEmpty: $('teamChatEmpty'), chatEmptyText: $('teamChatEmptyText'),
    emptyNewThread: $('teamEmptyNewThread'), emptyPeople: $('teamEmptyPeople'),
    members: $('teamMembers'), messages: $('teamMessages'), closedNote: $('teamClosedNote'),
    composer: $('teamComposer'), input: $('teamInput'), send: $('teamSend'), composerHint: $('teamComposerHint'),
    threads: $('teamThreads'), threadList: $('teamThreadList'), threadsEmpty: $('teamThreadsEmpty'),
    newThreadButton: $('teamNewThreadButton'), newThread: $('teamNewThread'), newSubject: $('teamNewSubject'),
    newMembers: $('teamNewMembers'), newThreadSave: $('teamNewThreadSave'), newThreadCancel: $('teamNewThreadCancel'),
    newThreadHint: $('teamNewThreadHint'),
    people: $('teamPeople'), peopleList: $('teamPeopleList'), addPersonButton: $('teamAddPersonButton'),
    addPerson: $('teamAddPerson'), addAlias: $('teamAddAlias'), addTransport: $('teamAddTransport'), addTest: $('teamAddTest'),
    addPersonSave: $('teamAddPersonSave'), addPersonCancel: $('teamAddPersonCancel'), addPersonHint: $('teamAddPersonHint'),
    secret: $('teamSecret'), secretValue: $('teamSecretValue'), secretCopy: $('teamSecretCopy'), secretClose: $('teamSecretClose'),
    secretHint: $('teamSecretHint'),
    code: $('teamCode'), codeValue: $('teamCodeValue'), codeCopy: $('teamCodeCopy'), codeClose: $('teamCodeClose'), codeHint: $('teamCodeHint'),
    access: $('teamAccess'), accessState: $('teamAccessState'), accessAddress: $('teamAccessAddress'), accessMissing: $('teamAccessMissing'), accessEndpoint: $('teamAccessEndpoint'),
    areas: $('teamAreas'), tileThreads: $('teamTileThreads'), tilePeople: $('teamTilePeople'), tileAdmin: $('teamTileAdmin'),
    // 0.9.64: the middle tab is the personal TCI (a link); the team bridge lives in the areas, its tile leads back.
    tileChat: $('teamTileChat'), tabAreas: $('teamTabAreas'),
    // 0.9.60: the sidebar on the PC (the same as in Mara's chat) with the conversations in place of the chat list.
    sideList: $('teamSideThreadList'), sideEmpty: $('teamSideThreadsEmpty'), sideNewThread: $('teamSideNewThread'),
    sideSettings: $('btnSettings'), sideLogout: $('btnLogout')
  };

  var s = {
    csrf: '', bridge: null, me: null, participants: [], personalTci: null, threads: [], thread: null, messages: [], cursor: null,
    view: 'chat', editingThread: null, pending: null, reading: false, keys: {}, conns: {}, pollTimer: 0, statusTimer: 0, loadingThread: 0, state: 'loading'
  };

  // --- Server ------------------------------------------------------------------------------------

  function fail(code, status) {
    var err = new Error(code);
    err.code = code;
    err.status = status || 0;
    return err;
  }

  function api(action, query, body) {
    var url = new URL(BRIDGE);
    url.searchParams.set('action', action);
    Object.keys(query || {}).forEach(function (key) {
      if (query[key] !== null && query[key] !== undefined) url.searchParams.set(key, String(query[key]));
    });
    var opts = {credentials: 'include', cache: 'no-store', headers: {'Accept': 'application/json'}};
    if (body) {
      opts.method = 'POST';
      opts.headers['Content-Type'] = 'application/json';
      opts.headers['X-CoreUI-CSRF'] = s.csrf;
      opts.body = JSON.stringify(body);
    }
    return fetch(url.href, opts).catch(function () { throw fail('network'); }).then(function (response) {
      return response.json().catch(function () { return {}; }).then(function (data) {
        if (!response.ok || !data || data.ok !== true) {
          var code = data && data.error ? String(data.error) : 'HTTP ' + response.status;
          if (code === 'not_authenticated' || response.status === 401 && !data.error) { location.replace('login.html'); }
          throw fail(code, response.status);
        }
        return data;
      });
    });
  }

  function reason(error) {
    var code = error && error.code ? error.code : String(error && error.message || '');
    var text = T.reason(code);
    return text !== code ? text : 'Fehler: ' + code;
  }

  // --- Small helpers -----------------------------------------------------------------------------

  function node(tag, cls, text, written) {
    var n = document.createElement(tag);
    if (cls) n.className = cls;
    if (text !== undefined && text !== null) n.textContent = String(text);
    // What a person or a TCI wrote stays as written in every interface language.
    if (written) n.setAttribute('data-no-translate', '');
    return n;
  }

  function button(text, cls, onClick) {
    var b = node('button', cls || 'team-action quiet', text);
    b.type = 'button';
    b.addEventListener('click', onClick);
    return b;
  }

  function hint(target, text, kind) {
    target.textContent = text || '';
    if (kind) target.setAttribute('data-state', kind); else target.removeAttribute('data-state');
  }

  function requestId() {
    var bytes = new Uint8Array(12);
    if (window.crypto && window.crypto.getRandomValues) window.crypto.getRandomValues(bytes);
    else for (var i = 0; i < bytes.length; i++) bytes[i] = Math.floor(Math.random() * 256);
    return 'web-' + Array.prototype.map.call(bytes, function (b) { return ('0' + b.toString(16)).slice(-2); }).join('');
  }

  function participant(id) {
    for (var i = 0; i < s.participants.length; i++) if (s.participants[i].agent_id === id) return s.participants[i];
    return null;
  }

  function canWrite() {
    return s.state === 'open' && s.thread && s.thread.state === 'open' && s.thread.permission === 'write';
  }

  // --- Views -------------------------------------------------------------------------------------

  function show(view) {
    s.view = view;
    el.chat.hidden = view !== 'chat';
    el.threads.hidden = view !== 'threads';
    el.people.hidden = view !== 'people';
    el.areas.hidden = view !== 'areas';
    el.threadsButton.setAttribute('aria-expanded', view === 'threads' ? 'true' : 'false');
    el.peopleButton.setAttribute('aria-expanded', view === 'people' ? 'true' : 'false');
    el.tabAreas.setAttribute('aria-expanded', view === 'areas' ? 'true' : 'false');
    if (view === 'people') renderPeople();
    if (view === 'threads') {
      renderThreads();
      // Fresh counts each time the list opens.
      if (s.state === 'open' || s.state === 'paused') loadThreads();
    }
  }

  function banner(text, kind) {
    el.banner.hidden = !text;
    el.banner.textContent = text || '';
    if (kind) el.banner.setAttribute('data-state', kind); else el.banner.removeAttribute('data-state');
  }

  function setState(state, error) {
    s.state = state;
    var open = state === 'open' || state === 'paused';
    el.threadsButton.disabled = !open;
    el.peopleButton.disabled = !open;
    el.tileThreads.disabled = !open;
    el.tilePeople.disabled = !open;
    el.addPersonButton.disabled = state !== 'open';
    el.newThreadButton.disabled = state !== 'open';
    if (el.sideNewThread) el.sideNewThread.disabled = state !== 'open';
    if (state === 'open') banner('');
    else if (state === 'paused') banner('Die Team-Brücke ist angehalten. Du kannst lesen und Teilnehmer abschalten; gesendet wird nichts.', 'warn');
    else if (state === 'closed') banner('Die Team-Brücke ist für dein Konto nicht geöffnet. Der Inhaber öffnet sie in Admin Core unter Betrieb > Team-Brücke.', 'warn');
    else if (state === 'error') {
      var why = reason(error);
      banner(/^Die Team-Brücke ist gerade nicht erreichbar\./.test(why) ? why : 'Die Team-Brücke ist gerade nicht erreichbar. ' + why, 'error');
    }
    else banner('Team-Brücke wird geladen …');
    renderChat();
  }

  // --- The conversation --------------------------------------------------------------------------

  function memberCount(thread) { return (thread.members || []).length; }

  function renderHeader() {
    var thread = s.thread;
    el.chip.disabled = !(thread && thread.state === 'open' && s.state === 'open' && s.me && s.me.role === 'owner');
    if (!thread) {
      el.title.textContent = 'Team-Brücke';
      el.title.removeAttribute('data-no-translate');
      el.subtitle.textContent = s.state === 'open' || s.state === 'paused'
        ? (s.threads.length ? 'Keine Unterhaltung gewählt' : 'Noch keine Unterhaltung') : 'COREAI: TCI INTERFACE // N-73 // v' + ((window.EMBER_COREUI && window.EMBER_COREUI.version) || '');
      return;
    }
    el.title.textContent = thread.subject;
    el.title.setAttribute('data-no-translate', '');
    el.subtitle.textContent = memberCount(thread) + ' Teilnehmer · ' + (thread.state === 'open' ? 'Offen' : 'Geschlossen');
  }

  function renderMembers() {
    var thread = s.thread;
    el.members.textContent = '';
    el.members.hidden = !thread;
    if (!thread) return;
    (thread.members || []).forEach(function (m) {
      var chip = node('span', 'team-member' + (m.enabled ? '' : ' off'));
      chip.appendChild(node('strong', '', s.me && m.agent_id === s.me.agent_id ? 'Du' : m.alias, !(s.me && m.agent_id === s.me.agent_id)));
      var notes = [];
      if (m.is_test) notes.push('Test');
      if (m.permission === 'read') notes.push('Lesen');
      if (m.permission === 'send') notes.push('Nur schreiben');
      if (!m.enabled) notes.push('Abgeschaltet');
      if (notes.length) chip.appendChild(node('small', '', notes.join(' · ')));
      el.members.appendChild(chip);
    });
    if (thread.state === 'open' && s.state === 'open') {
      el.members.appendChild(button('SCHLIESSEN', 'team-action quiet small', closeThread));
    }
  }

  function receiptLine(message) {
    var list = message.receipts || [];
    if (!list.length) return null;
    var line = node('p', 'team-receipts');
    list.forEach(function (r, i) {
      if (i) line.appendChild(document.createTextNode(' · '));
      var item = node('span', 'team-receipt', null);
      item.setAttribute('data-receipt', r.state);
      item.appendChild(node('span', '', r.alias, true));
      item.appendChild(document.createTextNode(': '));
      item.appendChild(node('span', '', T.receipt(r.state)));
      line.appendChild(item);
    });
    return line;
  }

  function messageItem(message) {
    var mine = s.me && message.sender.agent_id === s.me.agent_id;
    var li = node('li', 'team-message ' + (mine ? 'mine' : 'theirs'));
    li.setAttribute('data-message-id', String(message.message_id));
    if (!mine) {
      var sender = participant(message.sender.agent_id);
      var head = node('p', 'team-sender');
      head.appendChild(node('strong', '', message.sender.alias, true));
      if (sender && sender.is_test) head.appendChild(node('small', '', 'Test'));
      li.appendChild(head);
    }
    li.appendChild(node('div', 'team-bubble', message.body, true));
    var meta = node('p', 'team-meta');
    meta.appendChild(node('span', '', T.when(message.created_at)));
    if (message.pending) meta.appendChild(node('span', '', message.failed ? 'Nicht gesendet' : 'Wird gesendet …'));
    li.appendChild(meta);
    if (mine) {
      var line = receiptLine(message);
      if (line) li.appendChild(line);
    } else if (message.my_receipt) {
      var own = node('p', 'team-receipts');
      if (message.my_receipt.state === 'acknowledged') own.appendChild(node('span', '', 'Von dir bestätigt'));
      else if (s.state === 'open') own.appendChild(button('BESTÄTIGEN', 'team-action quiet small', function () { acknowledge(message); }));
      li.appendChild(own);
    }
    return li;
  }

  function renderMessages() {
    el.messages.textContent = '';
    s.messages.forEach(function (m) { el.messages.appendChild(messageItem(m)); });
    if (s.pending) el.messages.appendChild(messageItem(s.pending));
    el.messages.hidden = !s.thread;
    var last = el.messages.lastElementChild;
    if (last && typeof last.scrollIntoView === 'function') last.scrollIntoView({block: 'end'});
  }

  function renderComposer() {
    var thread = s.thread;
    el.composer.hidden = !thread || thread.state !== 'open' || thread.permission !== 'write' || s.state === 'closed' || s.state === 'error';
    el.closedNote.hidden = !thread || thread.state === 'open';
    var allowed = canWrite();
    el.input.disabled = !allowed;
    el.send.disabled = !allowed || !!(s.pending && !s.pending.failed);
    el.input.placeholder = thread ? 'Schreibe eine Nachricht an ' + thread.subject : 'Nachricht schreiben';
    if (s.state === 'paused' && thread && thread.state === 'open') hint(el.composerHint, 'Angehalten: Senden ist gerade nicht möglich.', 'warn');
  }

  function renderChat() {
    renderHeader();
    var open = s.state === 'open' || s.state === 'paused';
    var empty = '';
    if (s.state === 'closed') empty = 'Für dein Konto ist die Team-Brücke nicht geöffnet. Sobald der Inhaber sie öffnet, erscheinen hier deine Unterhaltungen.';
    else if (s.state === 'error') empty = 'Gerade ist keine Verbindung zur Team-Brücke möglich. Die Seite versucht es gleich erneut.';
    else if (open && !s.thread) {
      var tcis = s.participants.filter(function (p) { return p.kind !== 'person'; });
      if (s.threads.length) empty = 'Wähle links eine Unterhaltung.';
      else empty = 'Noch keine Unterhaltung. Eröffne eine, um mit deinen Teilnehmern zu schreiben.';
    }
    el.chatEmpty.hidden = !empty;
    el.chatEmptyText.textContent = empty;
    el.emptyNewThread.hidden = !(open && !s.thread && s.state === 'open');
    el.emptyPeople.hidden = !(open && !s.thread && !s.threads.length);
    renderMembers();
    renderMessages();
    renderComposer();
  }

  // --- Loading -----------------------------------------------------------------------------------

  function loadMe() {
    return fetch(AUTH + '?action=me', {credentials: 'include', cache: 'no-store'}).then(function (r) { return r.json(); }).then(function (d) {
      if (!d || !d.ok) { location.replace('login.html'); throw fail('not_authenticated'); }
      s.csrf = d.csrf_token || s.csrf;
      el.tileAdmin.hidden = !!d.is_guest || !(Number(d.permission_level) <= 1);
      // Guests have no personal TCI (api/personal_tci.php refuses them anyway).
      if (d.is_guest) Array.prototype.forEach.call(document.querySelectorAll('[data-coreui-tci-link]'), function (n) { n.hidden = true; });
    });
  }

  function loadStatus() {
    return api('status').then(function (d) {
      s.bridge = d.bridge;
      s.me = d.me;
      s.participants = d.participants || [];
      s.personalTci = d.personal_tci || null;
      setState(d.bridge && d.bridge.paused ? 'paused' : 'open');
      if (s.view === 'people') renderPeople();
      return true;
    }).catch(function (error) {
      if (error.code === 'bridge_closed') { s.thread = null; s.threads = []; s.messages = []; setState('closed'); return false; }
      if (error.code === 'bridge_paused') { setState('paused'); return false; }
      setState('error', error);
      return false;
    });
  }

  function loadThreads() {
    return api('threads').then(function (d) {
      s.threads = d.threads || [];
      if (s.thread) {
        var fresh = s.threads.filter(function (t) { return t.thread_id === s.thread.thread_id; })[0];
        if (fresh) s.thread = fresh;
      }
      renderThreads();
      renderChat();
    }).catch(function (error) {
      if (s.view === 'threads') hint(el.newThreadHint, reason(error), 'error');
    });
  }

  function mergeMessages(list) {
    var byId = {};
    s.messages.forEach(function (m, i) { byId[m.message_id] = i; });
    list.forEach(function (m) {
      if (byId[m.message_id] !== undefined) s.messages[byId[m.message_id]] = m;
      else { byId[m.message_id] = s.messages.length; s.messages.push(m); }
    });
    s.messages.sort(function (a, b) { return a.message_id - b.message_id; });
  }

  /* Every message after the cursor, page by page (at most MAX_PAGES pages at once). */
  function fetchAfter(threadId, cursor, pages) {
    return api('messages', {thread_id: threadId, cursor: cursor, limit: PAGE_LIMIT}).then(function (d) {
      if (!s.thread || s.thread.thread_id !== threadId) return;
      mergeMessages(d.messages || []);
      s.cursor = d.last_cursor || s.cursor;
      if (d.next_cursor && pages < MAX_PAGES) return fetchAfter(threadId, d.next_cursor, pages + 1);
    });
  }

  function openThread(thread) {
    s.thread = thread;
    s.messages = [];
    s.cursor = null;
    s.pending = null;
    hint(el.composerHint, '');
    show('chat');
    renderChat();
    renderSideThreads();
    var ticket = ++s.loadingThread;
    return fetchAfter(thread.thread_id, null, 1).then(function () {
      if (ticket !== s.loadingThread) return;
      renderChat();
      markRead();
    }).catch(function (error) {
      hint(el.composerHint, reason(error), 'error');
    });
  }

  /* The server's answer to a receipt: the account's own state of that message. */
  function ownReceipt(d) {
    s.messages.forEach(function (m) {
      if (m.message_id !== d.message_id || !m.my_receipt) return;
      m.my_receipt.state = d.state;
      m.my_receipt.delivered_at = d.delivered_at;
      m.my_receipt.read_at = d.read_at;
      m.my_receipt.acknowledged_at = d.acknowledged_at;
    });
  }

  /* Reports the messages of others to the account as read, a few at a time, one after the other. */
  function markRead() {
    if (s.reading || s.state !== 'open' || !s.thread) return;
    var due = s.messages.filter(function (m) {
      return m.my_receipt && (m.my_receipt.state === 'sent' || m.my_receipt.state === 'delivered');
    }).slice(0, READ_BATCH);
    if (!due.length) return;
    s.reading = true;
    var step = function (i) {
      if (i >= due.length || s.state !== 'open') return Promise.resolve();
      return api('receipt', {message_id: due[i].message_id}, {status: 'read'}).then(function (d) {
        ownReceipt(d);
      }).catch(function () { /* the next round tries again */ }).then(function () { return step(i + 1); });
    };
    step(0).then(function () { s.reading = false; renderMessages(); });
  }

  function acknowledge(message) {
    api('receipt', {message_id: message.message_id}, {status: 'acknowledged'}).then(function (d) {
      ownReceipt(d);
      renderMessages();
    }).catch(function (error) { hint(el.composerHint, reason(error), 'error'); });
  }

  function poll() {
    if (document.hidden || !s.thread || (s.state !== 'open' && s.state !== 'paused')) return;
    var threadId = s.thread.thread_id;
    fetchAfter(threadId, s.cursor, 1).then(function () { renderMessages(); markRead(); }).catch(function () { /* shown by the status round */ });
  }

  function refresh() {
    if (document.hidden) return;
    loadStatus().then(function (open) { if (open || s.state === 'paused') return loadThreads(); });
  }

  // --- Sending -----------------------------------------------------------------------------------

  function send(text) {
    var thread = s.thread;
    if (!thread || !canWrite()) return;
    // The same text again after a send without an answer keeps its request key: one message on the server.
    var again = s.pending && s.pending.failed && s.pending.body === text && s.pending.thread_id === thread.thread_id;
    var id = again ? s.pending.request_id : requestId();
    s.pending = {message_id: Number.MAX_SAFE_INTEGER, thread_id: thread.thread_id, body: text, request_id: id, pending: true, failed: false,
      created_at: new Date().toISOString(), sender: {agent_id: s.me.agent_id, alias: s.me.alias, kind: 'person'}, receipts: []};
    hint(el.composerHint, '');
    renderMessages();
    renderComposer();
    api('send', {thread_id: thread.thread_id}, {body: text, request_id: id}).then(function (d) {
      s.pending = null;
      if (d.message) mergeMessages([d.message]);
      el.input.value = '';
      autosize();
      hint(el.composerHint, d.replayed ? 'Schon gesendet; die Nachricht steht nur einmal in der Unterhaltung.' : '', d.replayed ? 'ok' : null);
    }).catch(function (error) {
      // bridge_paused and maintenance_mode come with 503 too, but they are clear answers: nothing was kept.
      var lost = error.code === 'network' || error.code === 'temporarily_unavailable'
        || (error.status >= 500 && error.code !== 'bridge_paused' && error.code !== 'maintenance_mode');
      if (lost) {
        s.pending.failed = true; // the key stays for the next try
        hint(el.composerHint, 'Keine Antwort vom Server. Erneut senden schickt dieselbe Nachricht, nicht eine zweite.', 'error');
      } else {
        s.pending = null;
        hint(el.composerHint, reason(error), 'error');
        if (error.code === 'bridge_paused' || error.code === 'thread_closed' || error.code === 'participant_disabled') refresh();
      }
    }).then(function () { renderMessages(); renderComposer(); });
  }

  function autosize() {
    el.input.style.height = 'auto';
    el.input.style.height = Math.min(el.input.scrollHeight, 180) + 'px';
  }

  // --- Conversations -----------------------------------------------------------------------------

  function renderThreads() {
    el.threadList.textContent = '';
    el.threadsEmpty.hidden = !!s.threads.length;
    s.threads.forEach(function (t) {
      var li = node('li', 'team-row' + (s.thread && s.thread.thread_id === t.thread_id ? ' current' : ''));
      var open = node('button', 'team-row-main');
      open.type = 'button';
      open.appendChild(node('strong', '', t.subject, true));
      var parts = [memberCount(t) + ' Teilnehmer', t.state === 'open' ? 'Offen' : 'Geschlossen'];
      if (t.unacknowledged) parts.push(t.unacknowledged + ' unbestätigt');
      open.appendChild(node('small', '', parts.join(' · ')));
      open.appendChild(node('small', '', 'Zuletzt: ' + T.when(t.updated_at)));
      open.addEventListener('click', function () { openThread(t); });
      li.appendChild(open);
      el.threadList.appendChild(li);
    });
    renderSideThreads();
  }

  /* 0.9.60: the same conversations in the sidebar on the PC, one row each, like the chats in Mara's sidebar. */
  function renderSideThreads() {
    if (!el.sideList) return;
    el.sideList.textContent = '';
    if (el.sideEmpty) el.sideEmpty.hidden = !!s.threads.length;
    s.threads.forEach(function (t) {
      var current = !!(s.thread && s.thread.thread_id === t.thread_id);
      var li = node('li', 'team-side-row' + (current ? ' current' : ''));
      var open = node('button', 'team-side-open');
      open.type = 'button';
      if (current) open.setAttribute('aria-current', 'true');
      open.appendChild(node('strong', '', t.subject, true));
      var parts = [t.state === 'open' ? 'Offen' : 'Geschlossen'];
      if (t.unacknowledged) parts.push(t.unacknowledged + ' unbestätigt');
      open.appendChild(node('small', '', parts.join(' · ')));
      open.addEventListener('click', function () { openThread(t); });
      li.appendChild(open);
      el.sideList.appendChild(li);
    });
  }

  function renderNewMembers(thread) {
    el.newMembers.textContent = '';
    var tcis = s.participants.filter(function (p) { return p.kind !== 'person'; });
    // Choose only the current personal TCI, not a global identity. Keep stale members removable.
    var current = s.personalTci;
    tcis = tcis.filter(function (p) {
      return p.transport !== 'dot' || (current && current.agent_id === p.agent_id)
        || (thread && (thread.members || []).some(function (m) { return m.agent_id === p.agent_id; }));
    });
    if (current && current.agent_id === null) {
      tcis.unshift({agent_id: 'dot', alias: current.name, transport: 'dot', enabled: current.available});
    }
    if (!current) el.newMembers.appendChild(node('p', 'team-note', 'Öffne zuerst deine persönliche TCI, um sie hier hinzuzufügen.'));
    tcis.forEach(function (p) {
      var existing = thread && (thread.members || []).filter(function (m) { return m.agent_id === p.agent_id; })[0];
      var row = node('label', 'team-pick');
      var name = node('span', '');
      name.appendChild(node('strong', '', p.alias, true));
      if (p.transport === 'dot') name.appendChild(node('small', '', 'Persönliche TCI'));
      if (p.is_test) name.appendChild(node('small', '', 'Test'));
      if (!p.enabled) name.appendChild(node('small', '', 'Abgeschaltet'));
      row.appendChild(name);
      var select = document.createElement('select');
      select.setAttribute(p.agent_id === 'dot' ? 'data-dot' : 'data-agent', String(p.agent_id));
      [['', 'Nicht dabei'], ['read', 'Nur lesen'], ['send', 'Nur schreiben'], ['write', 'Lesen und schreiben']].forEach(function (o) {
        var option = node('option', '', o[1]);
        option.value = o[0];
        if (!p.enabled && o[0] && (!existing || o[0] !== existing.permission)) option.disabled = true;
        select.appendChild(option);
      });
      select.disabled = !p.enabled && !existing;
      select.value = existing ? existing.permission : '';
      row.appendChild(select);
      el.newMembers.appendChild(row);
    });
  }

  function openThreadForm(thread) {
    if (s.state !== 'open') return;
    s.editingThread = thread ? thread.thread_id : null;
    show('threads');
    el.newThread.hidden = false;
    el.threadFormTitle.textContent = thread ? 'Unterhaltungseinstellungen' : 'Neue Unterhaltung';
    el.newThreadSave.textContent = thread ? 'SPEICHERN' : 'ERÖFFNEN';
    el.newSubject.value = thread ? thread.subject : '';
    hint(el.newThreadHint, '');
    renderNewMembers(thread);
    el.newSubject.focus();
    if (el.newThread.scrollIntoView) el.newThread.scrollIntoView({block: 'nearest'});
  }

  function openNewThread() { openThreadForm(null); }

  function closeThread() {
    var thread = s.thread;
    if (!thread || !window.confirm('Diese Unterhaltung schließen? Danach schreibt niemand mehr hinein; lesen bleibt möglich.')) return;
    api('thread_close', {thread_id: thread.thread_id}, {}).then(function (d) {
      s.thread = d.thread;
      return loadThreads();
    }).catch(function (error) { hint(el.composerHint, reason(error), 'error'); }).then(renderChat);
  }

  // --- Participants and keys ---------------------------------------------------------------------

  /* 0.9.56: whether TCIs outside CoreAI get in at all, and the address they use (the installation's own
     HTTPS address, from the server; never typed in here). Shown to the account itself only. */
  function renderAccess() {
    var b = s.bridge;
    var show = !!(b && s.me && s.me.role === 'owner' && (s.state === 'open' || s.state === 'paused'));
    el.access.hidden = !show;
    if (!show) return;
    if (b.external) {
      el.accessState.textContent = 'Zugang von außen: freigegeben. TCIs kommen mit ihrem Schlüssel über die Adresse unten herein.';
      el.accessState.setAttribute('data-state', 'ready');
    } else {
      el.accessState.textContent = 'Zugang von außen: nicht freigegeben. Schlüssel funktionieren erst, wenn der Inhaber ihn in Admin Core nach der Sicherheitsprüfung freigibt.';
      el.accessState.setAttribute('data-state', 'warn');
    }
    el.accessAddress.hidden = !b.endpoint;
    el.accessEndpoint.textContent = b.endpoint ? String(b.endpoint) : '';
    el.accessMissing.hidden = !!b.endpoint;
    el.accessMissing.textContent = b.endpoint ? '' : T.check('https_address', false);
  }

  function renderPeople() {
    renderAccess();
    el.peopleList.textContent = '';
    s.participants.forEach(function (p) {
      var li = node('li', 'team-row team-person' + (p.enabled ? '' : ' off'));
      var head = node('div', 'team-row-main');
      var name = node('strong', '', p.kind === 'person' ? 'Du' : p.alias, p.kind !== 'person');
      // The account's own name as it was saved, beside "Du".
      if (p.kind === 'person') name.appendChild(node('span', 'team-own-alias', ' ' + p.alias, true));
      head.appendChild(name);
      var parts = [p.kind === 'person' ? 'Konto' : 'TCI', T.transport(p.transport)];
      if (p.is_test) parts.push('Testteilnehmer');
      parts.push(p.enabled ? 'Eingeschaltet' : 'Abgeschaltet');
      head.appendChild(node('small', '', parts.join(' · ')));
      if (p.kind !== 'person') head.appendChild(node('small', '', p.last_activity_at ? 'Zuletzt aktiv: ' + T.when(p.last_activity_at) : 'Noch nie verbunden'));
      li.appendChild(head);
      if (p.kind !== 'person') {
        var actions = node('div', 'team-row-actions');
        if (p.enabled) actions.appendChild(button('ABSCHALTEN', 'team-action quiet small', function () { setEnabled(p, false); }));
        else if (s.state === 'open' && (p.transport !== 'dot' || (s.personalTci && s.personalTci.agent_id === p.agent_id && s.personalTci.active))) actions.appendChild(button('EINSCHALTEN', 'team-action quiet small', function () { setEnabled(p, true); }));
        if (p.transport === 'rest' || p.transport === 'test') {
          actions.appendChild(button(s.keys[p.agent_id] ? 'SCHLÜSSEL AUSBLENDEN' : 'SCHLÜSSEL', 'team-action quiet small', function () { toggleKeys(p); }));
        }
        // 0.9.57: a TCI that signs in over MCP (a synthetic test one too) connects with a connection code.
        if (p.transport === 'mcp' || p.transport === 'test') {
          actions.appendChild(button(s.conns[p.agent_id] ? 'VERBINDUNGEN AUSBLENDEN' : 'VERBINDUNGEN', 'team-action quiet small', function () { toggleConns(p); }));
        }
        li.appendChild(actions);
        if (s.keys[p.agent_id]) li.appendChild(keysBlock(p));
        if (s.conns[p.agent_id]) li.appendChild(connsBlock(p));
      }
      el.peopleList.appendChild(li);
    });
  }

  function setEnabled(p, enabled) {
    if (!enabled && !window.confirm('„' + p.alias + '“ abschalten? Der Teilnehmer liest und schreibt dann nicht mehr, auch nicht mit seinem Schlüssel.')) return;
    api('participant_state', {agent_id: p.agent_id}, {enabled: enabled}).then(function () {
      return loadStatus();
    }).catch(function (error) { hint(el.addPersonHint, reason(error), 'error'); }).then(renderPeople);
  }

  function toggleKeys(p) {
    if (s.keys[p.agent_id]) { delete s.keys[p.agent_id]; renderPeople(); return; }
    s.keys[p.agent_id] = {loading: true, list: [], hint: ''};
    renderPeople();
    loadKeys(p);
  }

  function loadKeys(p) {
    return api('tokens', {agent_id: p.agent_id}).then(function (d) {
      if (s.keys[p.agent_id]) s.keys[p.agent_id] = {loading: false, list: d.tokens || [], hint: ''};
    }).catch(function (error) {
      if (s.keys[p.agent_id]) s.keys[p.agent_id] = {loading: false, list: [], hint: reason(error)};
    }).then(renderPeople);
  }

  function keysBlock(p) {
    var box = s.keys[p.agent_id];
    var wrap = node('div', 'team-keys');
    if (box.loading) { wrap.appendChild(node('p', 'team-note', 'Schlüssel werden geladen …')); return wrap; }
    if (box.hint) wrap.appendChild(node('p', 'team-hint', box.hint)).setAttribute('data-state', 'error');
    if (!box.list.length) wrap.appendChild(node('p', 'team-note', 'Noch kein Schlüssel.'));
    box.list.forEach(function (k) {
      var row = node('div', 'team-key' + (k.state === 'active' ? '' : ' off'));
      row.appendChild(node('code', '', k.hint, true));
      var info = [T.tokenState(k.state), (k.scopes || []).map(T.scope).join(', '), 'Gültig bis ' + T.when(k.expires_at)];
      info.push(k.last_used_at ? 'Zuletzt benutzt: ' + T.when(k.last_used_at) : 'Noch nie benutzt');
      row.appendChild(node('small', '', info.join(' · ')));
      if (k.state === 'active') {
        var actions = node('span', 'team-row-actions');
        if (s.state === 'open') actions.appendChild(button('ERSETZEN', 'team-action quiet small', function () { rotateKey(p, k); }));
        actions.appendChild(button('WIDERRUFEN', 'team-action quiet small', function () { revokeKey(p, k); }));
        row.appendChild(actions);
      }
      wrap.appendChild(row);
    });
    if (s.state === 'open' && p.enabled) wrap.appendChild(issueForm(p));
    return wrap;
  }

  function issueForm(p) {
    var form = node('div', 'team-issue');
    var scopes = node('div', 'team-scopes');
    [['read', true], ['write', true], ['confirm', true]].forEach(function (sc) {
      var label = node('label', 'team-check');
      var box = document.createElement('input');
      box.type = 'checkbox';
      box.checked = sc[1];
      box.setAttribute('data-scope', sc[0]);
      label.appendChild(box);
      label.appendChild(node('span', '', T.scope(sc[0])));
      scopes.appendChild(label);
    });
    form.appendChild(scopes);
    // 0.9.56: short-lived; a key lasts at most seven days (the security check of the access from outside asks the same).
    var ttl = document.createElement('select');
    [['h2', '2 Stunden'], ['h8', '8 Stunden'], ['d1', '1 Tag'], ['d7', '7 Tage']].forEach(function (o) {
      var option = node('option', '', 'Gültig ' + o[1]);
      option.value = o[0];
      if (o[0] === 'h8') option.selected = true;
      ttl.appendChild(option);
    });
    form.appendChild(ttl);
    form.appendChild(button('NEUER SCHLÜSSEL', 'team-action small', function () {
      var chosen = Array.prototype.filter.call(scopes.querySelectorAll('[data-scope]'), function (b) { return b.checked; })
        .map(function (b) { return b.getAttribute('data-scope'); });
      if (!chosen.length) { s.keys[p.agent_id].hint = T.reason('invalid_scopes'); renderPeople(); return; }
      var body = {scopes: chosen};
      body[ttl.value.charAt(0) === 'h' ? 'ttl_hours' : 'ttl_days'] = Number(ttl.value.slice(1));
      api('token_issue', {agent_id: p.agent_id}, body).then(function (d) {
        showSecret(d.token);
        return loadKeys(p);
      }).catch(function (error) { s.keys[p.agent_id].hint = reason(error); renderPeople(); });
    }));
    return form;
  }

  function rotateKey(p, k) {
    if (!window.confirm('Diesen Schlüssel ersetzen? Der alte gilt danach nicht mehr; der neue wird einmal angezeigt.')) return;
    api('token_rotate', {token_id: k.token_id}, {}).then(function (d) {
      showSecret(d.token);
      return loadKeys(p);
    }).catch(function (error) { s.keys[p.agent_id].hint = reason(error); renderPeople(); });
  }

  function revokeKey(p, k) {
    if (!window.confirm('Diesen Schlüssel widerrufen? Die TCI kann ihn danach nicht mehr benutzen.')) return;
    api('token_revoke', {token_id: k.token_id}, {}).then(function () { return loadKeys(p); })
      .catch(function (error) { s.keys[p.agent_id].hint = reason(error); renderPeople(); });
  }

  /* The new key, once. It lives in this element only until the person closes it. */
  function showSecret(token) {
    if (!token) return;
    el.secretValue.textContent = String(token);
    hint(el.secretHint, '');
    el.secret.hidden = false;
    if (typeof el.secret.scrollIntoView === 'function') el.secret.scrollIntoView({block: 'nearest'});
  }

  function closeSecret() {
    el.secretValue.textContent = '';
    el.secret.hidden = true;
  }

  // --- 0.9.57: connection codes and connections (the OAuth sign-in of MCP applications) ----------

  function toggleConns(p) {
    if (s.conns[p.agent_id]) { delete s.conns[p.agent_id]; renderPeople(); return; }
    s.conns[p.agent_id] = {loading: true, invites: [], connections: [], hint: ''};
    renderPeople();
    loadConns(p);
  }

  function loadConns(p) {
    return api('connections', {agent_id: p.agent_id}).then(function (d) {
      if (s.conns[p.agent_id]) s.conns[p.agent_id] = {loading: false, invites: d.invites || [], connections: d.connections || [], hint: ''};
    }).catch(function (error) {
      if (s.conns[p.agent_id]) s.conns[p.agent_id] = {loading: false, invites: [], connections: [], hint: reason(error)};
    }).then(renderPeople);
  }

  function connHint(p, error) {
    if (s.conns[p.agent_id]) s.conns[p.agent_id].hint = reason(error);
    renderPeople();
  }

  function connsBlock(p) {
    var box = s.conns[p.agent_id];
    var wrap = node('div', 'team-keys team-conns');
    if (box.loading) { wrap.appendChild(node('p', 'team-note', 'Verbindungen werden geladen …')); return wrap; }
    if (box.hint) wrap.appendChild(node('p', 'team-hint', box.hint)).setAttribute('data-state', 'error');
    wrap.appendChild(node('p', 'team-note', 'Eine Anwendung mit MCP verbindet sich für diese TCI erst, wenn du ihre Anmeldung auf der Freigabeseite mit einem Verbindungscode bestätigst.'));
    if (!box.connections.length && !box.invites.length) wrap.appendChild(node('p', 'team-note', 'Noch keine Verbindung.'));
    box.connections.forEach(function (c) {
      var row = node('div', 'team-conn' + (c.state === 'active' ? '' : ' off'));
      row.appendChild(node('code', '', c.client_host, true));
      var info = [T.connectionState(c.state), (c.scopes || []).map(T.scope).join(', '), 'Gültig bis ' + T.when(c.expires_at)];
      info.push(c.last_used_at ? 'Zuletzt benutzt: ' + T.when(c.last_used_at) : 'Noch nie benutzt');
      row.appendChild(node('small', '', info.join(' · ')));
      if (c.state === 'active') {
        var actions = node('span', 'team-row-actions');
        actions.appendChild(button('TRENNEN', 'team-action quiet small', function () { disconnect(p, c); }));
        row.appendChild(actions);
      }
      wrap.appendChild(row);
    });
    box.invites.forEach(function (i) {
      var row = node('div', 'team-conn' + (i.state === 'open' ? '' : ' off'));
      row.appendChild(node('code', '', i.hint + '-…', true));
      var info = ['Verbindungscode', T.inviteState(i.state), (i.scopes || []).map(T.scope).join(', ')];
      info.push(i.grant_days === 1 ? 'Verbindung gilt 1 Tag' : 'Verbindung gilt ' + i.grant_days + ' Tage');
      if (i.state === 'open') info.push('Gültig bis ' + T.when(i.expires_at));
      row.appendChild(node('small', '', info.join(' · ')));
      if (i.state === 'open') {
        var actions = node('span', 'team-row-actions');
        actions.appendChild(button('ZURÜCKZIEHEN', 'team-action quiet small', function () { withdrawCode(p, i); }));
        row.appendChild(actions);
      }
      wrap.appendChild(row);
    });
    if (s.state === 'open' && p.enabled) wrap.appendChild(codeForm(p));
    return wrap;
  }

  function codeForm(p) {
    var form = node('div', 'team-issue');
    var scopes = node('div', 'team-scopes');
    ['read', 'write', 'confirm'].forEach(function (sc) {
      var label = node('label', 'team-check');
      var box = document.createElement('input');
      box.type = 'checkbox';
      box.checked = true;
      box.setAttribute('data-scope', sc);
      label.appendChild(box);
      label.appendChild(node('span', '', T.scope(sc)));
      scopes.appendChild(label);
    });
    form.appendChild(scopes);
    // How long the connection made with the code lasts: at most seven days, then the application signs in again.
    var days = document.createElement('select');
    [1, 3, 7].forEach(function (n) {
      var option = node('option', '', n === 1 ? 'Verbindung gilt 1 Tag' : 'Verbindung gilt ' + n + ' Tage');
      option.value = String(n);
      if (n === 7) option.selected = true;
      days.appendChild(option);
    });
    form.appendChild(days);
    form.appendChild(button('NEUER VERBINDUNGSCODE', 'team-action small', function () {
      var chosen = Array.prototype.filter.call(scopes.querySelectorAll('[data-scope]'), function (b) { return b.checked; })
        .map(function (b) { return b.getAttribute('data-scope'); });
      if (!chosen.length) { s.conns[p.agent_id].hint = T.reason('invalid_scopes'); renderPeople(); return; }
      api('connect_code', {agent_id: p.agent_id}, {scopes: chosen, days: Number(days.value)}).then(function (d) {
        showCode(d.code);
        return loadConns(p);
      }).catch(function (error) { connHint(p, error); });
    }));
    return form;
  }

  function withdrawCode(p, i) {
    api('connect_code_revoke', {invite_id: i.invite_id}, {}).then(function () { return loadConns(p); })
      .catch(function (error) { connHint(p, error); });
  }

  function disconnect(p, c) {
    if (!window.confirm('Diese Verbindung trennen? Die Anwendung kommt danach nicht mehr herein, auch nicht mit ihrem Erneuerungsschlüssel.')) return;
    api('disconnect', {connection_id: c.connection_id}, {}).then(function () { return loadConns(p); })
      .catch(function (error) { connHint(p, error); });
  }

  /* The new connection code, once. It lives in this element only until the person closes it. */
  function showCode(code) {
    if (!code) return;
    el.codeValue.textContent = String(code);
    hint(el.codeHint, '');
    el.code.hidden = false;
    if (typeof el.code.scrollIntoView === 'function') el.code.scrollIntoView({block: 'nearest'});
  }

  function closeCode() {
    el.codeValue.textContent = '';
    el.code.hidden = true;
  }

  // --- Events ------------------------------------------------------------------------------------

  el.composer.addEventListener('submit', function (event) {
    event.preventDefault();
    var text = el.input.value;
    if (!text.trim()) return;
    var limit = s.bridge && s.bridge.limits ? s.bridge.limits.body_bytes : 8192;
    if (new TextEncoder().encode(text).length > limit) { hint(el.composerHint, T.reason('body_too_long'), 'error'); return; }
    send(text);
  });
  el.input.addEventListener('input', autosize);
  el.input.addEventListener('keydown', function (event) {
    if (event.key === 'Enter' && !event.shiftKey && !event.isComposing) {
      event.preventDefault();
      if (typeof el.composer.requestSubmit === 'function') el.composer.requestSubmit();
    }
  });

  el.threadsButton.addEventListener('click', function () { show(s.view === 'threads' ? 'chat' : 'threads'); });
  el.peopleButton.addEventListener('click', function () { show(s.view === 'people' ? 'chat' : 'people'); });
  el.tabAreas.addEventListener('click', function () { show(s.view === 'areas' ? 'chat' : 'areas'); });
  el.tileChat.addEventListener('click', function () { show('chat'); });
  el.tileThreads.addEventListener('click', function () { show('threads'); });
  el.tilePeople.addEventListener('click', function () { show('people'); });
  el.emptyNewThread.addEventListener('click', openNewThread);
  el.emptyPeople.addEventListener('click', function () { show('people'); openAddPerson(); });
  el.newThreadButton.addEventListener('click', openNewThread);
  if (el.sideNewThread) el.sideNewThread.addEventListener('click', openNewThread);
  if (el.sideSettings) el.sideSettings.addEventListener('click', function () { location.href = 'settings.html'; });
  if (el.sideLogout) el.sideLogout.addEventListener('click', function () {
    fetch(AUTH + '?action=logout', {method: 'POST', credentials: 'include'}).finally(function () { location.replace('login.html'); });
  });
  el.chip.addEventListener('click', function () { if (!el.chip.disabled) openThreadForm(s.thread); });
  el.newThreadCancel.addEventListener('click', function () { el.newThread.hidden = true; if (s.editingThread !== null) show('chat'); s.editingThread = null; });

  el.newThread.addEventListener('submit', function (event) {
    event.preventDefault();
    var members = Array.prototype.map.call(el.newMembers.querySelectorAll('select[data-agent]'), function (sel) {
      return sel.value ? {agent_id: Number(sel.getAttribute('data-agent')), permission: sel.value} : null;
    }).filter(Boolean);
    var dot = el.newMembers.querySelector('select[data-dot]');
    var body = {subject: el.newSubject.value, members: members};
    if (dot && dot.value) body.dot_permission = dot.value;
    if (!members.length && !body.dot_permission && s.editingThread === null) { hint(el.newThreadHint, T.reason('invalid_members'), 'error'); return; }
    el.newThreadSave.disabled = true;
    var editing = s.editingThread;
    hint(el.newThreadHint, editing !== null ? 'Wird gespeichert …' : 'Wird eröffnet …');
    api(editing !== null ? 'thread_update' : 'thread_open', editing !== null ? {thread_id: editing} : null, body).then(function (d) {
      s.editingThread = null;
      el.newThread.hidden = true;
      hint(el.newThreadHint, '');
      return loadStatus().then(loadThreads).then(function () { return openThread(d.thread); });
    }).catch(function (error) { hint(el.newThreadHint, reason(error), 'error'); })
      .then(function () { el.newThreadSave.disabled = false; });
  });

  function openAddPerson() {
    if (s.state !== 'open') return;
    el.addPerson.hidden = false;
    el.addAlias.value = '';
    hint(el.addPersonHint, '');
    el.addAlias.focus();
  }
  el.addPersonButton.addEventListener('click', openAddPerson);
  el.addPersonCancel.addEventListener('click', function () { el.addPerson.hidden = true; });
  el.addTransport.addEventListener('change', function () {
    // A test connection is always a test participant.
    if (el.addTransport.value === 'test') el.addTest.checked = true;
    el.addTest.disabled = el.addTransport.value === 'test';
  });
  el.addTest.disabled = el.addTransport.value === 'test';
  el.addPerson.addEventListener('submit', function (event) {
    event.preventDefault();
    el.addPersonSave.disabled = true;
    hint(el.addPersonHint, 'Wird angelegt …');
    api('participant_add', null, {alias: el.addAlias.value, transport: el.addTransport.value, is_test: !!el.addTest.checked}).then(function () {
      el.addPerson.hidden = true;
      hint(el.addPersonHint, 'Angelegt.', 'ok');
      return loadStatus();
    }).catch(function (error) { hint(el.addPersonHint, reason(error), 'error'); })
      .then(function () { el.addPersonSave.disabled = false; renderPeople(); renderChat(); });
  });

  el.secretCopy.addEventListener('click', function () {
    var text = el.secretValue.textContent;
    if (!text || !navigator.clipboard || typeof navigator.clipboard.writeText !== 'function') {
      hint(el.secretHint, 'Kopieren geht hier nicht. Bitte den Schlüssel markieren und kopieren.', 'warn');
      return;
    }
    navigator.clipboard.writeText(text).then(function () { hint(el.secretHint, 'Kopiert.', 'ok'); },
      function () { hint(el.secretHint, 'Kopieren geht hier nicht. Bitte den Schlüssel markieren und kopieren.', 'warn'); });
  });
  el.secretClose.addEventListener('click', closeSecret);
  window.addEventListener('pagehide', closeSecret);
  el.codeCopy.addEventListener('click', function () {
    var text = el.codeValue.textContent;
    if (!text || !navigator.clipboard || typeof navigator.clipboard.writeText !== 'function') {
      hint(el.codeHint, 'Kopieren geht hier nicht. Bitte den Code markieren und kopieren.', 'warn');
      return;
    }
    navigator.clipboard.writeText(text).then(function () { hint(el.codeHint, 'Kopiert.', 'ok'); },
      function () { hint(el.codeHint, 'Kopieren geht hier nicht. Bitte den Code markieren und kopieren.', 'warn'); });
  });
  el.codeClose.addEventListener('click', closeCode);
  window.addEventListener('pagehide', closeCode);

  document.addEventListener('visibilitychange', function () { if (!document.hidden) { refresh(); poll(); } });

  // --- Start -------------------------------------------------------------------------------------

  setState('loading');
  loadMe().then(loadStatus).then(function (open) {
    if (!open && s.state !== 'paused') return;
    return loadThreads().then(function () {
      if (!s.thread && s.threads.length) {
        var first = s.threads.filter(function (t) { return t.state === 'open'; })[0] || s.threads[0];
        return openThread(first);
      }
    });
  }).catch(function () { /* the banner says what is wrong */ }).then(function () {
    s.pollTimer = window.setInterval(poll, POLL_MS);
    s.statusTimer = window.setInterval(refresh, STATUS_MS);
  });
})();
