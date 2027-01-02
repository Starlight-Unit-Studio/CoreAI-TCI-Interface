// CoreAI: TCI Interface - console-app.js
// Session-Persistenz via MariaDB (api/console_sessions.php)
// Nachrichten kommen aus stu_chat_messages via SSE und Fetch-Poll.
// Rohe Modellgedanken werden weder angezeigt noch aus der Historie uebernommen.
(function () {
  'use strict';

  // ── Konfiguration ────────────────────────────────────────
  var API_BASE          = new URL('./api', document.baseURI).pathname.replace(/\/$/, '');
  var CHANNEL           = 'console';       // Privater Ember-Kanal
  var POLL_FAST_MS      = 1500;   // während Ember antwortet
  var POLL_BG_MS        = 3000;   // Hintergrund-Poll
  var MAX_POLL_ATTEMPTS = 700;    // ~17,5 Minuten: lokale Gemma-4-Generierung plus Werkzeugpfad
  // 0.5.70 (#112): resilience for long chats, weak networks and WebViews.
  var POLL_HIDDEN_MS    = 15000;  // Hintergrund-Poll eines verdeckten Tabs
  var HISTORY_TIMEOUT_MS = 20000;
  var HISTORY_AUTO_RETRIES = 4;   // danach nur noch manuell
  var RENDER_LIMIT      = 240;    // gerenderte Datensaetze pro Sitzung (DOM-Grenze)
  var RENDER_STEP       = 120;
  var CACHE_KEEP_INACTIVE = 60;   // neueste Seite inaktiver Sitzungen bleibt sofort sichtbar
  var CACHE_MAX_SESSIONS = 12;
  // Phase 3a: SSE mit sicherem Denkstatus. Poll bleibt Fallback.
  var USE_STREAM        = (typeof window !== 'undefined' && 'EventSource' in window);
  var STREAM_IDLE_MS    = 780000; // Server sendet sichere Heartbeats; erst nach 13 Minuten ausweichen.
  var BROWSE_IDLE_MS    = 720000; // Mehrstufige lokale Recherche darf bis zu 12 Minuten dauern.
  // 0.9.64: app.html?area=tci is the page of the account's personal TCI: its own conversations, name,
  // picture and memories (api/personal_tci.php, js/coreui-personal-tci.js). The same chat, a second speaker.
  var TCI_MODE          = (function () {
    try { return new URLSearchParams(location.search).get('area') === 'tci'; } catch (e) { return false; }
  })();
  if (TCI_MODE) document.documentElement.classList.add('coreui-tci-mode');
  var uiPreferences     = window.CoreUIPreferences
    ? window.CoreUIPreferences.load()
    : { thinkingExpanded: false, liveFrameMotion: true };

  window.addEventListener('coreui:preferences', function (event) {
    if (event && event.detail) uiPreferences = event.detail;
  });
  // Source of truth is per-account server settings, not localStorage.
  // This setting only hides genuine model-generated follow-up controls.
  var showSuggestedPrompts = true;
  fetch('./api/personalization.php',{credentials:'include',cache:'no-store',
    headers:{'Accept':'application/json'}}).then(function (response) {
    return response.ok ? response.json() : null;
  }).then(function (data) {
    if (!data || !data.ok || !data.settings) return;
    showSuggestedPrompts = data.settings.suggested_prompts !== false;
    if (!showSuggestedPrompts) {
      Array.prototype.forEach.call(document.querySelectorAll('.ember-suggested-replies'),
        function (node) { if (node.parentNode) node.parentNode.removeChild(node); });
    }
  }).catch(function () { /* keep existing visible suggestions when settings are unavailable */ });


  var SAFE_THINKING_LINES = {
    'ANFRAGE WIRD ANALYSIERT': true,
    'KONTEXT WIRD ABGEGLICHEN': true,
    'ANTWORT WIRD FORMULIERT': true,
    'AUSGABE WIRD GEPRUEFT': true,
    'WERKZEUGPFAD WIRD AUSGEFUEHRT': true,
    'ANFRAGE ANALYSIERT': true,
    'KONTEXT ABGEGLICHEN': true,
    'AUSGABE GEPRUEFT': true,
    'ANTWORT BEREIT': true
  };
  var SAFE_THINKING_COMPLETE = 'ANFRAGE ANALYSIERT\nKONTEXT ABGEGLICHEN\nAUSGABE GEPRUEFT\nANTWORT BEREIT';

  // Zweite, clientseitige Schranke. Selbst bei einem alten Server oder einer alten
  // Datenbankzeile wird niemals beliebiger thinking_content in den DOM geschrieben.
  function safeThinkingText(value) {
    var raw = String(value || '').trim();
    if (!raw || raw === 'busy') return '';
    var result = [];
    raw.split(/\r?\n/).forEach(function (line) {
      var clean = String(line || '').trim();
      if (SAFE_THINKING_LINES[clean] && result.indexOf(clean) < 0) result.push(clean);
    });
    return result.length ? result.join('\n') : SAFE_THINKING_COMPLETE;
  }

  function appendSafeThinkingStatus(body, value) {
    if (!body) return;
    var safe = safeThinkingText(value);
    if (!safe) return;
    var current = String(body.textContent || '').split(/\r?\n/).filter(Boolean);
    safe.split(/\r?\n/).forEach(function (line) {
      if (current.indexOf(line) < 0) current.push(line);
    });
    body.textContent = current.join('\n');
    body.scrollTop = body.scrollHeight;
  }

  // Letzte Schranke fuer alte DB-Zeilen und rollende Upgrades. Neue Antworten
  // kommen bereits serverseitig bereinigt und werden erst nach Abschluss gesendet.
  function safeReplyText(value) {
    var text = String(value || '').trim();
    if (!text) return '';
    if (/<\/think>/i.test(text)) text = text.replace(/^.*?<\/think>/is, '').trim();
    text = text.replace(/<think>[\s\S]*$/i, '').trim();
    text = text.replace(/\[(?:WEB|BROWSE|ARCHIV|SKILL|DEEP|ERLEDIGEN|OFFEN):[^\]]*\]/gi, '').replace(/\[\/?PY\]/gi, '').trim();
    // Historical model replies sometimes contain enormous percent-encoded
    // data: HTML instead of a server-registered download. Keep the original
    // stored message intact but do not render the payload as a wall of text.
    if (text.length > 1800 && /href\s*=\s*["']?\s*data:(?:text\/html|application\/zip)/i.test(text)) {
      var start = text.search(/<a\s[^>]*?href\s*=\s*["']?\s*data:/i);
      if (start < 0) start = text.search(/href\s*=\s*["']?\s*data:/i);
      if (start >= 0) {
        return text.slice(0, Math.min(start, 650)).trim()
          + '\n\n[Diese alte Antwort enthielt nur einen langen data:-Link, keine echte Download-Datei. Bitte die Datei erneut erstellen lassen.]';
      }
    }

    var head = text.slice(0, 900).replace(/^[*"'„“«\s]+/, '').toLowerCase();
    var startsInternal = /^(?:response draft|selected response|final answer|refined(?: response)?|draft(?:\s*\d+)?|alternative|final decision|checking constraints?|constraint check|analysis|reasoning|plan|tone|self-correction|antwortsentwurf|ausgew(?:ae|ä)hlte antwort|endg(?:ue|ü)ltige antwort|analyse|(?:ue|ü)berlegung|pr(?:ue|ü)fung|selbstkorrektur)\s*:/.test(head);
    var highSignals = [
      /the user (?:is asking|asks|wants)/i,
      /actually,? the prompt (?:says|asks|requires)/i,
      /(?:system|developer) (?:prompt|instruction)/i,
      /let['’]?s (?:try|go with)\s*:/i,
      /(?:i|we) (?:need|should|must) to (?:answer|respond|mention|avoid|follow|ensure)/i,
      /der nutz(?:er|erin) (?:fragt|moechte|möchte|will)/i,
      /ich (?:muss|sollte) (?:antworten|erwaehnen|erwähnen|vermeiden|sicherstellen)/i,
      /(?:system|entwickler)[\s-]*(?:prompt|anweisung)/i
    ].filter(function (rx) { return rx.test(head); }).length;
    if (startsInternal || highSignals >= 1) {
      return 'Diese ältere Ausgabe enthielt einen internen Core-Entwurf und wurde ausgeblendet.';
    }
    return text;
  }

  // ── State ────────────────────────────────────────────────
  var state = {
    uid:          null,
    characterId:  null,
    charName:     null,
    userDisplayName: null,
    assistantName: 'Mara',
    userAvatarUrl: null,
    assistantAvatarUrl: null,
    tciState:      null,
    tci:           null,
    csrfToken:     '',
    sessions:        [],
    activeSessionId: null,
    viewEpoch:       0,
    drawerOpen:      false,
    waitingEmber:    false,
    pollTimers:      {},
    pollAttemptsBySession: {},
    bgTimer:         null,
    typingEl:        null,
    thinkingPanelEl: null,
    sendTimestamp:   0,
    sendTimestampBySession: {},
    // The last send per chat, for the server's 4 s turn spacing. Unlike
    // sendTimestampBySession it is not consumed by the response time.
    lastSendAtBySession: {},
    streamedIds:     {},
    pendingBySession: {},
    pendingCancelBySession: {},
    draftSessionPromise: null,
    draftSendRequested: false,
    activeAgentRunsBySession: {},
    finishedRunsBySession: {},
    agentStopEl: null,
    messageCacheBySession: {},
    liveWorkEventsBySession: {},
    lastCompletedWorkMessageBySession: {},
    historyHasMoreBySession: {},
    historyOldestBySession: {},
    historyAbort: null,
    historyFailuresBySession: {},
    historyRetryTimer: null,
    renderLimitBySession: {},
    sessionLru: [],
    pollFailuresBySession: {},
    bgFailures: 0,
    hiddenAt: 0,
    generationPollTimers: {},
    queuedTurnsBySession: {},
    variantSelectionBySession: {},
    branchBySession: {},
    editingMessage: null,
    showArchived: false,
    draftProjectId: null
  };

  // ── DOM refs ─────────────────────────────────────────────
  var drawerEl      = document.getElementById('drawer');
  var drawerOverlay = document.getElementById('drawerOverlay');
  var drawerClose   = document.getElementById('drawerClose');
  var btnDrawer     = document.getElementById('btnDrawer');
  var sessionListEl = document.getElementById('sessionList');
  var sessionCountEl = document.getElementById('sessionCount');
  var sessionArchiveToggle = document.getElementById('sessionArchiveToggle');
  var messagesInner = document.getElementById('messagesInner');
  var messagesArea  = document.getElementById('messagesArea');
  var welcomeScreen = document.getElementById('welcomeScreen');
  var welcomeGreeting = document.getElementById('welcomeGreeting');
  var welcomeError = document.getElementById('welcomeError');
  var jumpLatest    = document.getElementById('jumpLatest');
  var chatAiNote    = document.getElementById('chatAiNote');
  // 0.9.62: the end of a chat is the note below its last message, so following the chat stops below the
  // note and never cuts it off. Without a message, or while the feed is not shown, the latest row as before.
  function followEnd() {
    var row = state.typingEl || (messagesInner && messagesInner.lastElementChild);
    if (row && chatAiNote && chatAiNote.getClientRects().length) return chatAiNote;
    return row;
  }
  var chatFollow    = window.CoreUIChatFollow
    ? window.CoreUIChatFollow.create(messagesArea, jumpLatest,
        function () { return state.waitingEmber || !!state.typingEl; },
        followEnd,
        messagesInner)
    : null;
  // The four session insight controls exist only for an active conversation.
  // On the unsaved welcome screen they are hidden, not removed from the chat.
  var insightAside = document.getElementById('coreInsights');
  var insightChips = document.getElementById('insightChips');
  var insights = window.CoreUIInsights
    ? window.CoreUIInsights.create({
        aside: insightAside,
        chips: insightChips,
        apiBase: API_BASE
      })
    : null;
  function showSessionInsights(active) {
    if (insightAside) insightAside.hidden = !active;
    if (insightChips) insightChips.hidden = !active;
    if (!active && insights && typeof insights.setChip === 'function') insights.setChip('');
  }
  var inputEl       = document.getElementById('inputMessage');
  var btnSend       = document.getElementById('btnSend');
  // v1.1.1.89 - Anhang
  var fileInput     = document.getElementById('fileInput');
  var btnAttach     = document.getElementById('btnAttach');
  var attachList    = document.getElementById('attachList');
  var attachUploadState = document.getElementById('attachUploadState');
  var attachUploadName = document.getElementById('attachUploadName');
  var attachUploadSub = document.getElementById('attachUploadSub');
  var attachBar     = document.getElementById('attachBar');
  var attachBarFill = document.getElementById('attachBarFill');
  var composerEditState = document.getElementById('composerEditState');
  var composerEditLabel = document.getElementById('composerEditLabel');
  var composerEditCancel = document.getElementById('composerEditCancel');
  var MAX_MESSAGE_ATTACHMENTS = 10;
  var LONG_PASTE_THRESHOLD = 8000;
  var INLINE_TEXT_LIMIT = 12000;
  var AUTO_PASTE_MAX_BYTES = 256 * 1024 * 1024;
  var autoPasteSources = new WeakMap();
  var pendingSendAfterUpload = null;
  var pendingFiles  = [];
  var uploadQueue   = [];
  var uploadCurrentFile = null;
  var uploadXhr     = null;
  var btnNewSession = document.getElementById('btnNewSession');
  var btnSettings   = document.getElementById('btnSettings');
  var pinnedZone = document.getElementById('pinnedZone');
  var pinnedCountEl = document.getElementById('pinnedCount');
  var pinnedSessionListEl = document.getElementById('pinnedSessionList');
  var pinnedProjectListEl = document.getElementById('sidebarPinnedProjects');
  var pinnedEmptyEl = document.getElementById('sidebarPinnedEmpty');
  var sessionZoneLabel = document.getElementById('sessionZoneLabel');
  var btnLogout     = document.getElementById('btnLogout');
  var headerSessionName = document.getElementById('headerSessionName');
  var statusDot     = document.getElementById('statusDot');
  var statusLabel   = document.getElementById('statusLabel');

  // ── Status ───────────────────────────────────────────────
  function setStatus(type, label) {
    statusDot.className = 'status-dot' + (type ? ' ' + type : '');
    statusLabel.textContent = label || '';
    // The companion has its own lifecycle, independent of typing rows.
    var pets = window.CoreAIPets;
    if (!pets || typeof pets.setActivity !== 'function') return;
    var current = pets.getActivity();
    // Status changes, not arbitrary timers, drive Mara's work animation.
    // All accepted active generation labels count, not just "ANTWORTET".
    if (type === 'error') pets.setActivity('failed');
    else if (type === 'waiting' && /ANTWORTET|VERARBEITET|ERZEUGT|SETZT FORT/.test(label || '')) pets.setActivity('running');
    else if (type === 'online' && (current === 'running' || current === 'waiting')) pets.setActivity('review');
  }

  // ── Session-Zugriff ──────────────────────────────────────
  function activeSession() {
    var id = String(state.activeSessionId || '');
    return state.sessions.find(function(s) { return String(s.id) === id; }) || null;
  }

  // 0.8.31: the note names the assistant the person has set. 0.9.62: it stands at the end of the chat
  // and at the end of the welcome screen (every element marked data-ai-note), no longer above the input.
  function refreshChatAiNote() {
    var text = (state.assistantName || 'Mara') + ' ist eine KI und kann Fehler machen. Bricht ein Lauf ab, tippe unter der Antwort auf ↻.';
    Array.prototype.forEach.call(document.querySelectorAll('[data-ai-note]'), function(note) {
      if (note.textContent !== text) note.textContent = text;
    });
  }

  function refreshComposerPlaceholder() {
    refreshChatAiNote();
    if (!inputEl) return;
    var ses = activeSession();
    // Cosmetic only. The authenticated server session, not this label, owns
    // the tool/file permissions; both chat types may use general tools.
    if (TCI_MODE) {
      inputEl.placeholder = 'Schreibe eine Nachricht an ' + (state.tci ? state.tci.name : 'deine TCI') + '…';
      return;
    }
    inputEl.placeholder = (state.draftProjectId || (ses && ses.project_id))
      ? 'Nachricht im Projekt…'
      : 'Nachricht an ' + (state.assistantName || 'CoreAI') + '…';
  }

  function isActiveSession(sessionId) {
    return String(state.activeSessionId || '') === String(sessionId || '');
  }

  function activeSessionStorageKey() {
    return 'emberCoreUI.activeSession.' + (TCI_MODE ? 'tci.' : '') + String(state.uid || 'guest');
  }

  // 0.9.64: a cleaned address keeps the area, so a reload stays on the TCI's page.
  function cleanAddress() {
    return location.pathname + (TCI_MODE ? '?area=tci' : '') + location.hash;
  }

  // ── 0.9.64: the personal TCI ─────────────────────────────
  // The state comes from api/personal_tci.php; js/coreui-personal-tci.js draws its page, menu and dialogs
  // and reports every change back through CoreAIChatApp.tciChanged. The server decides who may talk to it.
  // 0.9.65: only the TCI's own page asks for the ready TCI (ensure=1); a look from Mara's page makes none.
  function loadTci(ensure) {
    return fetch(API_BASE + '/personal_tci.php?action=get' + (ensure ? '&ensure=1' : ''), { credentials: 'include', cache: 'no-store' })
      .then(function (r) {
        return r.json().catch(function () { return {}; }).then(function (d) {
          if (!r.ok || !d || !d.ok) throw new Error((d && d.error) || ('HTTP ' + r.status));
          return d;
        });
      });
  }

  function applyTciSpeaker() {
    if (!TCI_MODE) return;
    state.assistantName = state.tci ? String(state.tci.name || 'TCI') : 'TCI';
    state.assistantAvatarUrl = state.tci && state.tci.avatar_url ? String(state.tci.avatar_url) : null;
  }

  function tciUsable() {
    return !!(state.tci && state.tciState && state.tciState.available);
  }

  function applyTciState(d) {
    state.tciState = d && typeof d === 'object' ? d : { ok: false, available: false, reason: 'load_failed', tci: null };
    state.tci = state.tciState.tci && typeof state.tciState.tci === 'object' ? state.tciState.tci : null;
    applyTciSpeaker();
    var root = document.documentElement;
    root.classList.toggle('coreui-tci-none', TCI_MODE && !tciUsable());
    root.classList.toggle('coreui-tci-paused', TCI_MODE && tciUsable() && !!state.tci.paused);
    refreshComposerPlaceholder();
    try { window.dispatchEvent(new CustomEvent('coreai:personal-tci', { detail: { state: state.tciState } })); } catch (e) {}
  }

  function showTciHome(on) {
    var home = document.getElementById('tciHome');
    if (home) home.hidden = !on;
  }

  // 0.9.67: the personal TCI has one chat that goes on without end (api/personal_tci_store.php). Its page always
  // opens that chat; before the first message its start shows, and the first message makes the chat.
  function tciChatSession() {
    for (var i = 0; i < state.sessions.length; i++) {
      if (!state.sessions[i].archived) return state.sessions[i];
    }
    return null;
  }
  function openTciChat() {
    var chat = tciChatSession();
    if (chat) return selectSession(chat.id);
    showDraftChat();
    showTciNote(state.tciState && state.tciState.chat && state.tciState.chat.pending === 'tci_working'
      ? 'Ich arbeite gerade noch an etwas aus einer früheren Unterhaltung. Sobald ich fertig bin, beginnt unser Chat. Lade die Seite dann bitte neu.'
      : '');
    return Promise.resolve();
  }
  // A short line on the TCI's start (the chat could not be opened yet); '' hides it.
  function showTciNote(text) {
    var note = document.getElementById('tciHomeNote');
    if (!note || !TCI_MODE) return;
    note.textContent = text || '';
    note.hidden = !text;
  }

  // "Als Startbildschirm festlegen": opening CoreAI (after signing in, from the start page, a bookmark or a typed
  // address) opens the personal TCI. Moving inside CoreAI (a link from another page; the way back to Mara from the
  // TCI's page carries #mara), a reload, going back and links to a chat, a draft or the projects keep Mara's chat.
  // Nothing is stored on the device for it.
  function tciHomeArrival() {
    if (location.hash === '#mara') {
      try { history.replaceState(null, '', location.pathname + location.search); } catch (e) {}
      return false;
    }
    try {
      var nav = performance.getEntriesByType ? performance.getEntriesByType('navigation')[0] : null;
      if (nav && nav.type && nav.type !== 'navigate') return false;
    } catch (e) {}
    var from = String(document.referrer || '');
    if (!from) return true;
    try {
      var url = new URL(from);
      if (url.origin !== location.origin) return true;
      return /(?:^|\/)(?:login\.html|index\.html)?$/.test(url.pathname);
    } catch (e) {
      return false;
    }
  }
  function tciHomeRedirect() {
    var params = null;
    try { params = new URLSearchParams(location.search); } catch (e) {}
    if (TCI_MODE || state.guest || !params || params.get('session') || params.get('draft') || params.get('projects') || !tciHomeArrival()) {
      return Promise.resolve(false);
    }
    return loadTci().then(function (d) {
      if (!(d && d.available && d.tci && d.tci.home_screen)) return false;
      location.replace(location.pathname + '?area=tci' + location.hash);
      return true;
    }, function () { return false; });
  }

  function rememberActiveSession(sessionId) {
    try { localStorage.setItem(activeSessionStorageKey(), String(sessionId || '')); } catch (e) {}
    // 0.7.84 (P12 B): modules that belong to the open chat (its fixed skills) follow it.
    try { window.dispatchEvent(new CustomEvent('coreai:active-session', {detail: {id: String(sessionId || '')}})); } catch (e) {}
  }

  function rememberedActiveSession() {
    // 0.6.81: a notification opens its chat with ?session=cs_...; the address is cleaned afterwards.
    try {
      var linked = new URLSearchParams(location.search).get('session') || '';
      if (/^cs_[A-Za-z0-9]{6,64}$/.test(linked)) {
        rememberActiveSession(linked);
        history.replaceState(null, '', cleanAddress());
        return linked;
      }
    } catch (e) {}
    try { return localStorage.getItem(activeSessionStorageKey()) || ''; } catch (e) { return ''; }
  }

  function sessionById(sessionId) {
    var id = String(sessionId || '');
    return state.sessions.find(function(s) { return String(s.id) === id; }) || null;
  }

  function updateAgentCancelControl() {
    var ses = activeSession();
    var id = ses ? String(ses.id) : '';
    var working = !!(ses && state.pendingBySession[id]);
    var run = working && state.activeAgentRunsBySession[id];
    var cancelling = !!(working && (state.pendingCancelBySession[id] || (run && run.cancel_requested)));
    var inner = btnSend.closest ? btnSend.closest('.composer-inner') : null;
    if (inner) inner.classList.toggle('is-working', working);
    btnSend.classList.toggle('is-stop', working);
    btnSend.disabled = !!state.draftSessionPromise || cancelling;
    var label = working ? (cancelling ? 'Stopp angefordert' : 'Antwort von Mara stoppen')
      : (state.editingMessage ? 'Bearbeitete Nachricht speichern' : 'Nachricht senden');
    btnSend.setAttribute('aria-label', label);
    btnSend.title = label;
  }

  // A run this tab saw finish (or gave up on) must never be resurrected by
  // a poll snapshot that was taken a moment before it completed.
  function rememberFinishedRun(sessionId, runId) {
    if (!/^[a-f0-9]{32}$/.test(String(runId || ''))) return;
    var key = String(sessionId);
    if (!state.finishedRunsBySession[key]) state.finishedRunsBySession[key] = {};
    state.finishedRunsBySession[key][String(runId)] = true;
  }

  function clearAgentRun(sessionId) {
    var current = state.activeAgentRunsBySession[String(sessionId)];
    if (current) rememberFinishedRun(sessionId, current.id);
    delete state.activeAgentRunsBySession[String(sessionId)];
    delete state.pendingCancelBySession[String(sessionId)];
    updateAgentCancelControl();
  }

  // #374 (0.9.26): a turn that ends live without a saved answer (cancelled, broken off, failed) is drawn by the
  // same element a reload draws from the history: its steps and the text of how it ended, below the question.
  // Before, a passing system line said "Auftrag abgebrochen." and a reload showed the question with nothing
  // below it. A run that did save an answer, a turn that already has an answer (a new variant was cancelled)
  // and a question not in the cache keep the history load or the short line.
  function endTurnWithoutAnswer(ses, turnId, status, errorCode, answered) {
    if (!ses) return;
    var sessionId = String(ses.id);
    // Before the question's id is known the pending mark is just true (and Number(true) would be 1).
    var id = typeof turnId === 'number' || /^[1-9][0-9]*$/.test(String(turnId)) ? Number(turnId) : 0;
    var rows = state.messageCacheBySession[sessionId] || [];
    var question = id > 0 && !answered ? rows.find(function (row) {
      return Number(row.id) === id && !isEmberMsg(row);
    }) : null;
    if (question && rows.some(function (row) { return isEmberMsg(row) && Number(row.reply_to_id) === id; })) question = null;
    var bucket = state.liveWorkEventsBySession[sessionId];
    if (question) {
      var liveEvents = bucket && Number(bucket.turnId) === id && Array.isArray(bucket.events) ? bucket.events.slice() : [];
      question.failed_run = {status: status, error_code: errorCode || null, finished_at: new Date().toISOString(),
        work_events: liveEvents, images: keptImagesFromEvents(liveEvents)};
    }
    // The row is drawn before the reset, so a question queued meanwhile is sent and shown below it.
    delete state.pendingBySession[sessionId];
    var drawn = question && isActiveSession(sessionId) ? appendFailedTurnEl(question) : null;
    resetGenerationUi(ses, null);
    if (!isActiveSession(sessionId)) return;
    if (answered) {
      loadChatHistory(ses); // The history shows the saved answer and how its run ended.
    } else if (!drawn) {
      appendMessageEl('system', status === 'cancelled' ? 'Auftrag abgebrochen.' : 'Der Auftrag wurde unterbrochen.');
    }
    scrollToBottom();
  }

  // #374 (0.9.27): the images a run made before it ended without an answer, from its "Bild erzeugt" (and, after
  // a resume, "Bild bereits erstellt") steps, in the shape of an answer's attachments (pure). At most four.
  function keptImagesFromEvents(events) {
    var images = [];
    (events || []).forEach(function (event) {
      var uuid = String(event && event.meta && event.meta.image_uuid || '');
      if (!event || event.kind !== 'artifact' || !/^[a-f0-9]{32}$/.test(uuid) || images.length >= 4
          || (event.title !== 'Bild erzeugt' && event.title !== 'Bild bereits erstellt')) return;
      if (images.some(function (image) { return image.uuid === uuid; })) return;
      images.push({uuid: uuid, kind: 'image', generated: true, mime: 'image/png'});
    });
    return images;
  }

  function pollCancelledRun(ses, runId, attempt) {
    if (!ses || attempt > 90) return;
    var sessionId = String(ses.id);
    var current = state.activeAgentRunsBySession[sessionId];
    if (!current || current.id !== runId) return;
    var url = API_BASE + '/console_actions.php?action=run_status'
      + '&session_id=' + encodeURIComponent(sessionId)
      + '&run_id=' + encodeURIComponent(runId);
    fetch(url, { credentials:'include', cache:'no-store' })
      .then(function(r) { return r.json(); })
      .then(function(data) {
        var latest = state.activeAgentRunsBySession[sessionId];
        if (!latest || latest.id !== runId || !data || !data.ok) return;
        if (data.status === 'cancelled' || data.status === 'failed'
            || data.status === 'interrupted') {
          endTurnWithoutAnswer(ses, state.pendingBySession[sessionId], data.status, data.error_code,
            data.answered === true);
          return;
        }
        if (data.status === 'completed') {
          clearAgentRun(sessionId);
          return; // The normal reply poll delivers the persisted answer.
        }
        setTimeout(function() { pollCancelledRun(ses,runId,attempt+1); }, 1500);
      }).catch(function() {
        setTimeout(function() { pollCancelledRun(ses,runId,attempt+1); }, 1500);
      });
  }

  // #374 (0.9.46): waiting for an answer also ends a turn whose run the server ended without one. After a reload or a
  // lost connection (a server restart) the page only waited for an answer. The server ended the run of the lost worker
  // as interrupted after COREUI_AGENT_RUN_STALE_SECONDS, no answer came, and the page kept showing the last step with a
  // running clock until its poll budget ran out. Once a poll no longer names the turn's run, its status is asked (at
  // most every RUN_END_CHECK_POLLS polls, one request at a time); a run that ended ends the turn as the history shows it.
  var RUN_END_CHECK_POLLS = 4;
  function checkRunEndedWhileWaiting(ses, turnId, data) {
    if (!ses || !(Number(turnId) > 0)) return;
    var sessionId = String(ses.id);
    var run = state.activeAgentRunsBySession[sessionId];
    if (!run || !/^[a-f0-9]{32}$/.test(String(run.id || ''))) return;
    if (Number(state.pendingBySession[sessionId]) !== Number(turnId)) return;
    var active = data && data.active_run;
    if (active && String(active.id) === String(run.id)) { run.unseenPolls = 0; return; }
    run.unseenPolls = (Number(run.unseenPolls) || 0) + 1;
    if (run.statusCheck || (run.unseenPolls - 1) % RUN_END_CHECK_POLLS !== 0) return;
    run.statusCheck = true;
    var runId = String(run.id);
    fetch(API_BASE + '/console_actions.php?action=run_status'
      + '&session_id=' + encodeURIComponent(sessionId)
      + '&run_id=' + encodeURIComponent(runId), { credentials:'include', cache:'no-store' })
      .then(function(r) { return r.json(); })
      .then(function(status) {
        var latest = state.activeAgentRunsBySession[sessionId];
        if (latest && latest.id === runId) latest.statusCheck = false;
        if (!latest || latest.id !== runId || !status || !status.ok) return;
        if (Number(state.pendingBySession[sessionId]) !== Number(turnId)) return;
        if (['cancelled', 'failed', 'interrupted'].indexOf(String(status.status)) < 0) return;
        if (state.pollTimers[sessionId]) clearTimeout(state.pollTimers[sessionId]);
        delete state.pollTimers[sessionId];
        endTurnWithoutAnswer(ses, Number(turnId), String(status.status), status.error_code, status.answered === true);
        dbLoadSessions().then(renderSessionList).catch(function() {});
        scheduleBackgroundPoll();
      }).catch(function() {
        var latest = state.activeAgentRunsBySession[sessionId];
        if (latest && latest.id === runId) latest.statusCheck = false;
      });
  }

  function requestActiveRunCancel() {
    var ses = activeSession();
    if (!ses || !state.pendingBySession[ses.id]) return;
    var sessionId = String(ses.id);
    var run = state.activeAgentRunsBySession[sessionId];
    // Keep a Stop tap until the server reports its agent-run ID.
    if (!run) {
      state.pendingCancelBySession[sessionId] = true;
      updateAgentCancelControl();
      return;
    }
    if (run.cancel_requested) return;
    delete state.pendingCancelBySession[sessionId];
    var runId = String(run.id);
    run.cancel_requested = true;
    updateAgentCancelControl();
    postConsoleAction({
      action:'cancel_run',session_id:sessionId,run_id:runId
    }).then(function(data) {
      var current = state.activeAgentRunsBySession[sessionId];
      if (!current || current.id !== runId) return;
      current.cancel_requested = !!data.cancel_requested;
      updateAgentCancelControl();
      if (data.status === 'cancelled' || data.status === 'interrupted' || data.status === 'failed') {
        // The run ended (cancelled now, or it had already ended): the chat must not stay busy.
        endTurnWithoutAnswer(ses, state.pendingBySession[sessionId], data.status, data.error_code,
          data.answered === true);
      } else if (data.status === 'running' || data.status === 'waiting_tool') {
        pollCancelledRun(ses,runId,0);
      } else if (data.status === 'completed') {
        // Finished before the Stop arrived: the history load shows the saved reply.
        clearAgentRun(sessionId);
        resetGenerationUi(ses,null);
        if (isActiveSession(sessionId)) loadChatHistory(ses);
      } else {
        clearAgentRun(sessionId);
      }
    }).catch(function(error) {
      var current = state.activeAgentRunsBySession[sessionId];
      if (current && current.id === runId) current.cancel_requested = false;
      updateAgentCancelControl();
      generationActionError(error && error.message ? error.message : 'console_action_failed');
    });
  }

  function updateActivePendingUi() {
    var ses = activeSession();
    state.waitingEmber = !!(ses && state.pendingBySession[ses.id]);
    if (window.CoreAIPets && typeof window.CoreAIPets.setActivity === 'function') {
      if (state.waitingEmber) window.CoreAIPets.setActivity('running');
      else if (['running', 'waiting'].indexOf(window.CoreAIPets.getActivity()) >= 0) window.CoreAIPets.setActivity('review');
    }
    updateAgentCancelControl();
    if (chatFollow) chatFollow.refresh();
  }

  function updateWelcomeGreeting() {
    if (!welcomeGreeting) return;
    var hour = new Date().getHours();
    var greeting = hour < 11 ? 'Guten Morgen' : (hour < 18 ? 'Guten Tag' : 'Guten Abend');
    var name = String(state.userDisplayName || '').trim().split(/\s+/)[0];
    welcomeGreeting.textContent = greeting + (name ? ', ' + name : '') + '.';
    if (window.CoreUIWelcome) {
      var lang = window.CoreUIUiLanguage && window.CoreUIUiLanguage.current() === 'en' ? 'en' : 'de';
      welcomeGreeting.textContent = window.CoreUIWelcome.greeting(state.ownerWelcome, state.userDisplayName, hour, lang);
    }
  }

  var previousWelcomeSuggestions = [];
  window.addEventListener('coreui:account-state', function (event) {
    if (event.detail && typeof event.detail.welcome_greeting === 'string') {
      state.ownerWelcome = event.detail.welcome_greeting;
      updateWelcomeGreeting();
    }
  });
  function rotateWelcomeSuggestions() {
    if (!window.CoreUIWelcome) return;
    var lang = window.CoreUIUiLanguage && window.CoreUIUiLanguage.current() === 'en' ? 'en' : 'de';
    var selected = window.CoreUIWelcome.choose(lang, state.welcomeTools || {}, previousWelcomeSuggestions);
    var buttons = document.querySelectorAll('[data-welcome-prompt]');
    selected.forEach(function (item, i) {
      if (!buttons[i]) return;
      buttons[i].setAttribute('data-welcome-prompt', item.prompt);
      buttons[i].setAttribute('data-welcome-id', item.id);
      buttons[i].querySelector('.welcome-prompt-icon').textContent = item.icon;
      buttons[i].querySelector('span:last-child').textContent = item.label;
    });
    previousWelcomeSuggestions = selected.map(function (item) { return item.id; });
  }

  // A new chat is a view-only draft until the first real user turn.
  function showDraftChat() {
    state.draftProjectId = null;
    inputEl.placeholder = 'Nachricht an CoreAI…';
    if (TCI_MODE) refreshComposerPlaceholder();
    if (window.CoreAIProjects && window.CoreAIProjects.closeHome) window.CoreAIProjects.closeHome();
    if (state.draftSessionPromise) return;
    if (state.bgTimer) clearTimeout(state.bgTimer);
    if (state.historyAbort) state.historyAbort.abort();
    state.historyAbort = null;
    if (state.historyRetryTimer) clearTimeout(state.historyRetryTimer);
    state.historyRetryTimer = null;
    state.viewEpoch++;
    state.activeSessionId = null;
    rememberActiveSession('');
    if (state.editingMessage) clearMessageEdit(false);
    messagesInner.replaceChildren();
    if (state.liveBrowse) state.liveBrowse.close();
    state.typingEl = null;
    state.thinkingPanelEl = null;
    state.agentStopEl = null;
    if (chatFollow) chatFollow.reset();
    if (jumpLatest) jumpLatest.hidden = true;
    messagesArea.classList.add('is-welcome');
    showSessionInsights(false);
    // 0.9.64: on the TCI's page its own start (picture, name, menu) takes the place of Mara's welcome.
    if (welcomeScreen) welcomeScreen.hidden = TCI_MODE;
    if (TCI_MODE) showTciHome(true);
    if (welcomeError) { welcomeError.textContent = ''; welcomeError.hidden = true; }
    updateWelcomeGreeting();
    rotateWelcomeSuggestions();
    headerSessionName.textContent = 'NEUE VERBINDUNG';
    headerSessionName.removeAttribute('translate');
    setComposerText('');
    updateActivePendingUi();
    renderSessionList();
    setStatus('online', 'VERBUNDEN');
  }

  // Concurrent first turns must never create duplicate sessions.
  function ensureDraftSession() {
    var current = activeSession();
    if (current) return Promise.resolve(current);
    if (!state.characterId) return Promise.reject(new Error('character_missing'));
    if (state.draftSessionPromise) return state.draftSessionPromise;
    var epoch = state.viewEpoch;
    state.draftSessionPromise = dbCreateSession('SITZUNG ' + (state.sessions.length + 1), state.draftProjectId || '')
      .then(function(created) {
        if (state.viewEpoch !== epoch || activeSession()) throw new Error('draft_view_changed');
        return Promise.resolve(selectSession(created.id)).then(function() { return created; });
      })
      .finally(function() {
        state.draftSessionPromise = null;
        updateActivePendingUi();
      });
    updateActivePendingUi();
    return state.draftSessionPromise;
  }

  // ── DB: Sessions laden ───────────────────────────────────
  function dbLoadSessions(useRemembered) {
    // 0.9.64: the TCI's page lists its conversations only; without a TCI there are none to list.
    if (TCI_MODE && !(state.tci && state.tciState && state.tciState.available)) {
      state.sessions = [];
      state.activeSessionId = null;
      return Promise.resolve();
    }
    var url = API_BASE + '/console_sessions.php?action=list'
      + (TCI_MODE ? '&area=tci' : '')
      + (state.showArchived ? '&include_archived=1' : '');
    return fetch(url, {
      credentials: 'include'
    })
    .then(function(r) {
      return r.json().then(function(d) {
        if (!r.ok || !d || !d.ok || !Array.isArray(d.sessions)) {
          throw new Error((d && d.error) || 'session_list_failed');
        }
        return d;
      });
    })
    .then(function(d) {
      // Only the page start may adopt the remembered chat. A later list
      // refresh must not move the welcome screen into another tab's chat.
      var selected = String(state.activeSessionId || (useRemembered === true ? rememberedActiveSession() : ''));
      state.sessions = d.sessions;
      if (selected && sessionById(selected)) state.activeSessionId = selected;
      // Project navigation loads after login and whenever the session list
      // refreshes. The project's first pre-auth request may have failed.
      if (!TCI_MODE && window.CoreAIProjects && typeof window.CoreAIProjects.refresh === 'function') {
        window.CoreAIProjects.refresh().catch(function () {});
      }
    });
  }

  // ── DB: Neue Session anlegen ─────────────────────────────
  function dbCreateSession(title, projectId) {
    return fetch(API_BASE + '/console_sessions.php', {
      method: 'POST',
      credentials: 'include',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify(TCI_MODE ? { action: 'create', title: title || '', area: 'tci' }
        : { action: 'create', title: title || '', project_id: projectId || '' })
    })
    .then(function(r) { return r.json(); })
    .then(function(d) {
      if (d.ok) {
        var ses = d.session || d;
        // 0.9.67: the TCI's one chat may already be in the list (another tab sent the first message).
        if (TCI_MODE) state.sessions = state.sessions.filter(function (s) { return String(s.id) !== String(ses.id); });
        state.sessions.unshift(ses);
        return ses;
      }
      throw new Error(d.error || 'create_failed');
    });
  }

  function dbSessionAction(payload) {
    return fetch(API_BASE + '/console_sessions.php', {
      method: 'POST',
      credentials: 'include',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify(payload || {})
    }).then(function(r) { return r.json(); });
  }

  function dbMarkRead(sessionId, messageId) {
    if (!(messageId > 0)) return Promise.resolve();
    return dbSessionAction({ action: 'mark_read', id: sessionId, message_id: messageId })
      .catch(function() {});
  }

  function dbRenameSession(sessionId, title) {
    return dbSessionAction({ action: 'rename', id: sessionId, title: title });
  }

  function dbArchiveSession(sessionId) {
    return dbSessionAction({ action: 'archive', id: sessionId });
  }

  function dbRestoreSession(sessionId) {
    return dbSessionAction({ action: 'restore', id: sessionId });
  }

  function dbDeleteSession(sessionId, archiveFirst) {
    return dbSessionAction({
      action: 'delete_permanently',
      id: sessionId,
      confirmation: 'DELETE:' + String(sessionId || ''),
      archive_first: archiveFirst === true
    });
  }

  function clearSessionRuntime(sessionId) {
    sessionId = String(sessionId || '');
    if (state.pollTimers[sessionId]) clearTimeout(state.pollTimers[sessionId]);
    if (state.generationPollTimers[sessionId]) clearTimeout(state.generationPollTimers[sessionId]);
    delete state.pollTimers[sessionId];
    delete state.generationPollTimers[sessionId];
    delete state.pollAttemptsBySession[sessionId];
    delete state.pendingBySession[sessionId];
    delete state.sendTimestampBySession[sessionId];
    delete state.lastSendAtBySession[sessionId];
    (state.messageCacheBySession[sessionId] || []).forEach(function(message) {
      if (message && Number(message.id) > 0) delete state.streamedIds[Number(message.id)];
    });
    delete state.messageCacheBySession[sessionId];
    delete state.historyHasMoreBySession[sessionId];
    delete state.historyOldestBySession[sessionId];
    delete state.queuedTurnsBySession[sessionId];
    delete state.variantSelectionBySession[sessionId];
    if (state.editingMessage && String(state.editingMessage.session_id) === sessionId) clearMessageEdit(false);
  }

  // Both pinned chats and pinned projects share the same permanent section
  // directly under Projekte. Each module owns only its own list.
  function syncPinnedSection() {
    var chatCount = pinnedSessionListEl ? pinnedSessionListEl.children.length : 0;
    var projectCount = pinnedProjectListEl ? pinnedProjectListEl.children.length : 0;
    var count = chatCount + projectCount;
    if (pinnedZone) pinnedZone.hidden = false;
    if (pinnedCountEl) pinnedCountEl.textContent = String(count);
    if (pinnedEmptyEl) pinnedEmptyEl.hidden = count > 0;
  }

  // 0.8.54: chats under Heute, Gestern, Letzte 7 Tage, Letzte 30 Tage and then one heading per
  // month, by their last activity (updated_at moves only with a new message or a restore). The
  // order inside a group stays as it was; labels maps the first chat of each group to its heading.
  function groupSessionsByTime(list) {
    var time = window.CoreAITime;
    if (!time) return {sessions: list, labels: {}};
    var now = new Date();
    var ranked = list.map(function (s, index) {
      return {session: s, index: index, group: time.chatGroup(s.updated_at || s.created_at, now)};
    });
    ranked.sort(function (a, b) { return a.group.rank - b.group.rank || a.index - b.index; });
    var labels = {};
    var last = null;
    ranked.forEach(function (item) {
      if (item.group.key === last) return;
      last = item.group.key;
      labels[String(item.session.id)] = item.group.label;
    });
    state.timeLabelDay = time.dayKey(now);
    return {sessions: ranked.map(function (item) { return item.session; }), labels: labels};
  }

  function sessionGroupLabel(text) {
    var label = document.createElement('li');
    label.className = 'session-group-label';
    label.setAttribute('role', 'presentation');
    label.textContent = text;
    return label;
  }

  // ── Session-Liste rendern ────────────────────────────────
  function renderSessionList() {
    // 0.9.65: the list changed; the TCI's overview (js/coreui-personal-tci.js) lists the same conversations.
    try { window.dispatchEvent(new CustomEvent('coreai:sessions-rendered')); } catch (e) {}
    sessionListEl.innerHTML = '';
    if (pinnedSessionListEl) pinnedSessionListEl.replaceChildren();
    var standalone = state.sessions.filter(function(s) { return !s.project_id || !!s.archived; });
    // A pinned project chat is a shortcut too, even though it is absent from
    // the general recent-chat list and its project directory owns the source.
    var pinnedChats = state.sessions.filter(function(s) { return !!s.pinned && !s.archived; });
    var recentChats = standalone.filter(function(s) { return !s.pinned && !s.archived; });
    var archiveChats = standalone.filter(function(s) { return !!s.archived; });
    var activeCount = recentChats.length;
    if (sessionCountEl) sessionCountEl.textContent = String(state.showArchived ? archiveChats.length : activeCount).padStart(2, '0');
    if (sessionZoneLabel) sessionZoneLabel.textContent = state.showArchived ? 'Archiviert' : 'Letzte';
    if (sessionArchiveToggle) {
      sessionArchiveToggle.classList.toggle('active', state.showArchived);
      sessionArchiveToggle.setAttribute('aria-pressed', String(state.showArchived));
      sessionArchiveToggle.setAttribute('aria-label', state.showArchived ? 'Letzte Chats anzeigen' : 'Archivierte Chats anzeigen');
      sessionArchiveToggle.title = state.showArchived ? 'Letzte Chats anzeigen' : 'Archivierte Chats anzeigen';
    }
    // 0.8.54: the recent list (and the archive view) in groups by last activity.
    var grouped = groupSessionsByTime(state.showArchived ? archiveChats : recentChats);
    var shownSessions = pinnedChats.concat(grouped.sessions);
    shownSessions.forEach(function(s) {
      var li = document.createElement('li');
      li.className = 'session-item' + (isActiveSession(s.id) ? ' active' : '') + (s.archived ? ' archived' : '');
      li.setAttribute('data-session-id', String(s.id));

      var titleEl = document.createElement('div');
      titleEl.className = 'session-item-title';
      titleEl.appendChild(document.createTextNode(String(s.title || '')));

      var metaEl = document.createElement('div');
      metaEl.className = 'session-item-meta';
      var metaBits = [];
      if (s.updated_at) {
        metaBits.push(new Date(s.updated_at).toLocaleDateString('de-DE', {
          day: '2-digit', month: '2-digit', year: '2-digit'
        }));
      }
      metaBits.push(String(Number(s.message_count) || 0) + ' NACHRICHTEN');
      // 0.6.87: pinned chats (chat menu > Anpinnen) stay on top and say so.
      if (s.pinned && !s.archived) metaBits.unshift('ANGEPINNT');
      metaEl.textContent = metaBits.join(' // ');
      if (s.pinned && !s.archived) li.classList.add('pinned');

      if ((Number(s.unread_count) || 0) > 0) {
        var unread = document.createElement('span');
        unread.className = 'session-unread';
        unread.textContent = String(s.unread_count);
        unread.title = 'Neue Nachrichten';
        li.appendChild(unread);
      }

      var actions = document.createElement('div');
      actions.className = 'session-item-actions';
      var rename = document.createElement('button');
      rename.type = 'button';
      rename.className = 'session-action';
      rename.textContent = 'UMBENENNEN';
      rename.addEventListener('click', function(ev) {
        ev.stopPropagation();
        var next = window.prompt('Name der Sitzung', s.title || '');
        if (next === null || !next.trim()) return;
        dbRenameSession(s.id, next.trim()).then(function(d) {
          if (!d.ok) throw new Error(d.error || 'rename_failed');
          s.title = d.title;
          if (isActiveSession(s.id)) headerSessionName.textContent = s.title;
          if (isActiveSession(s.id)) headerSessionName.setAttribute('translate', 'no'); // a chat title stays as written
          renderSessionList();
        }).catch(function() {
          if (isActiveSession(s.id)) appendMessageEl('system', '\u26a0 Sitzung konnte nicht umbenannt werden.');
        });
      });
      var togglePin = document.createElement('button');
      togglePin.type = 'button';
      togglePin.className = 'session-action';
      togglePin.textContent = s.pinned ? 'LÖSEN' : 'ANPINNEN';
      togglePin.addEventListener('click', function(ev) {
        ev.stopPropagation();
        togglePin.disabled = true;
        dbSessionAction({action:'pin', id:s.id, pinned:!s.pinned}).then(function(d) {
          if (!d || !d.ok) throw new Error((d && d.error)||'pin_failed');
          return dbLoadSessions();
        }).then(renderSessionList).catch(function() {
          window.alert('Chat konnte nicht angepinnt oder gelöst werden.');
        }).finally(function() {togglePin.disabled=false;});
      });
      var archive = document.createElement('button');
      archive.type = 'button';
      archive.className = 'session-action';
      archive.textContent = s.archived ? 'WIEDERHERSTELLEN' : 'ARCHIVIEREN';
      archive.addEventListener('click', function(ev) {
        ev.stopPropagation();
        var restoring = !!s.archived;
        if (!restoring && state.pendingBySession[s.id]) {
          window.alert('Diese Sitzung verarbeitet noch eine Antwort. Bitte warte bis zum Abschluss.');
          return;
        }
        if (!restoring && !window.confirm('Sitzung "' + String(s.title || '') + '" archivieren? Der Verlauf bleibt erhalten.')) return;
        var wasActive = isActiveSession(s.id);
        var operation = restoring ? dbRestoreSession(s.id) : dbArchiveSession(s.id);
        operation.then(function(d) {
          if (!d.ok) throw new Error(d.error || 'archive_failed');
          if (!restoring) delete state.messageCacheBySession[s.id];
          return dbLoadSessions();
        }).then(function() {
          if (wasActive && !restoring) {
            var next = state.sessions.find(function(item) { return !item.archived && String(item.id) !== String(s.id); });
            state.activeSessionId = next ? next.id : null;
            if (next) {
              selectSession(next.id);
              return null;
            }
            showDraftChat();
            return null;
          } else {
            renderSessionList();
          }
        }).catch(function() {
          window.alert(restoring
            ? 'Sitzung konnte nicht wiederhergestellt werden.'
            : 'Sitzung konnte nicht archiviert werden.');
        });
      });

      // Active chats use the existing server-owned archive-first delete path;
      // archived chats follow exactly the same confirmation and cleanup.
      var permanentlyDelete = document.createElement('button');
      {
        permanentlyDelete.type = 'button';
        permanentlyDelete.className = 'session-action permanent-danger';
        permanentlyDelete.textContent = s.archived ? 'ENDGÜLTIG LÖSCHEN' : 'LÖSCHEN';
        permanentlyDelete.addEventListener('click', function(ev) {
          ev.stopPropagation();
          var title = String(s.title || 'Sitzung');
          if (!window.confirm(
            'Sitzung "' + title + '" endgültig löschen? Nachrichten, Browser-Recherchen und zugehörige Uploads werden aus CoreAI: TCI Interface entfernt.'
          )) return;
          var proof = window.prompt('Zur Bestätigung LÖSCHEN eingeben:');
          proof = String(proof || '').trim().toLocaleUpperCase('de-DE');
          // 0.8.82: the word asked for in the language shown counts as well (DELETE in English).
          var shownWord = window.CoreUIUiLanguage ? String(window.CoreUIUiLanguage.t('LÖSCHEN')).toLocaleUpperCase('de-DE') : 'LÖSCHEN';
          if (proof !== 'LÖSCHEN' && proof !== 'LOESCHEN' && proof !== shownWord) {
            if (proof !== '') window.alert('Löschung abgebrochen: Bestätigung stimmt nicht.');
            return;
          }

          if (state.pendingBySession[s.id] || s.working) {
            window.alert('Dieser Chat verarbeitet noch eine Antwort und kann momentan nicht gelöscht werden.');
            return;
          }
          permanentlyDelete.disabled = true;
          dbDeleteSession(s.id, !s.archived).then(function(d) {
            if (!d.ok || !d.deleted) throw new Error(d.error || 'delete_failed');
            clearSessionRuntime(s.id);
            return dbLoadSessions().then(function() {
              if (isActiveSession(s.id)) showDraftChat();
              else renderSessionList();
              var counts = d.counts || {};
              var fileWarning = (Number(counts.files_failed) || 0) > 0
                ? ' Hinweis: ' + String(Number(counts.files_failed)) + ' Datei(en) konnten nicht entfernt werden; bitte den Server-Preflight prüfen.'
                : '';
              window.alert(
                'Sitzung endgültig gelöscht. ' + String(Number(counts.messages_deleted) || 0)
                + ' Nachrichten und ' + String(Number(counts.browse_jobs_deleted) || 0)
                + ' Browser-Jobs wurden aus der Datenbank entfernt.' + fileWarning
              );
            });
          }).catch(function(err) {
            var code = String((err && err.message) || '');
            if (code === 'session_busy') {
              window.alert('Die Sitzung hat noch eine laufende Browser-Recherche und kann erst danach gelöscht werden.');
            } else if (code === 'session_must_be_archived') {
              window.alert('Die Sitzung muss vor dem endgültigen Löschen archiviert sein.');
            } else {
              window.alert('Sitzung konnte nicht endgültig gelöscht werden.');
            }
          }).finally(function() {
            permanentlyDelete.disabled = false;
          });
        });
      }
      if (!s.archived) {
        actions.appendChild(togglePin);
        actions.appendChild(rename);
      }
      actions.appendChild(archive);
      actions.appendChild(permanentlyDelete);

      var optionsToggle = document.createElement('button');
      optionsToggle.className = 'session-row-more';
      optionsToggle.type = 'button';
      optionsToggle.textContent = '···';
      optionsToggle.title = 'Chataktionen';
      optionsToggle.setAttribute('aria-label', 'Aktionen für '+String(s.title || 'Chat'));
      optionsToggle.setAttribute('aria-expanded', 'false');
      optionsToggle.addEventListener('click', function(ev) {
        ev.stopPropagation();
        var opening = !li.classList.contains('actions-open');
        document.querySelectorAll('.drawer .session-item.actions-open').forEach(function(other) {
          if (other !== li) {
            other.classList.remove('actions-open');
            var otherToggle=other.querySelector('.session-row-more');
            if (otherToggle) otherToggle.setAttribute('aria-expanded','false');
          }
        });
        li.classList.toggle('actions-open',opening);
        optionsToggle.setAttribute('aria-expanded',String(opening));
      });
      li.appendChild(titleEl);
      li.appendChild(metaEl);
      li.appendChild(optionsToggle);
      li.appendChild(actions);
      markSessionWorking(li, sessionIsWorking(s));

      li.addEventListener('click', function() {
        if (s.archived) return;
        selectSession(s.id);
        closeDrawer();
      });
      var target = !!s.pinned && !s.archived && pinnedSessionListEl ? pinnedSessionListEl : sessionListEl;
      if (target === sessionListEl && grouped.labels[String(s.id)]) target.appendChild(sessionGroupLabel(grouped.labels[String(s.id)]));
      target.appendChild(li);
    });
    if (window.CoreAIProjects && window.CoreAIProjects.updateSessions) window.CoreAIProjects.updateSessions(state.sessions);
    syncPinnedSection();
    // 0.6.87: the chat menu (js/coreui-chat-menu.js) follows the active chat.
    if (window.CoreAIChatMenu && typeof window.CoreAIChatMenu.sync === 'function') window.CoreAIChatMenu.sync();
  }

  // 0.6.19: a spinner in the chat list while Mara works in a chat: at once for a
  // turn sent from this tab (pendingBySession), and from the server for runs from
  // another tab, another device or before a reload (sessions[].working).
  function sessionIsWorking(s) {
    return !!(s && !s.archived && (state.pendingBySession[s.id] || s.working));
  }

  function markSessionWorking(li, working) {
    var title = li.querySelector('.session-item-title');
    var spinner = title ? title.querySelector('.session-working') : null;
    li.classList.toggle('working', !!working);
    if (working && title && !spinner) {
      spinner = document.createElement('span');
      spinner.className = 'session-working';
      spinner.setAttribute('role', 'img');
      spinner.setAttribute('aria-label', (state.assistantName || 'Mara') + ' arbeitet in diesem Chat');
      spinner.title = (state.assistantName || 'Mara') + ' arbeitet in diesem Chat';
      title.insertBefore(spinner, title.firstChild);
    } else if (!working && spinner) {
      spinner.remove();
    }
  }

  function refreshSessionWorking() {
    if (!sessionListEl) return;
    Array.prototype.forEach.call(sessionListEl.querySelectorAll('.session-item[data-session-id]'), function (li) {
      markSessionWorking(li, sessionIsWorking(sessionById(li.getAttribute('data-session-id'))));
    });
  }

  // The list is drawn again only when something visible changed, so a poll never swallows a click on its buttons.
  function sessionListSignature() {
    return JSON.stringify(state.sessions.map(function (s) {
      return [s.id, s.title, s.unread_count, s.message_count, !!s.archived];
    }));
  }

  var sessionWorkPollTimer = 0;
  function pollSessionWork() {
    clearTimeout(sessionWorkPollTimer);
    var anyWorking = state.sessions.some(function (s) { return s.working; });
    sessionWorkPollTimer = setTimeout(function () {
      if (document.visibilityState !== 'visible') { pollSessionWork(); return; }
      var before = sessionListSignature();
      dbLoadSessions().then(function () {
        if (sessionListSignature() !== before) renderSessionList(); else refreshSessionWorking();
      }).catch(function () {}).then(pollSessionWork);
    }, anyWorking ? 15000 : 60000);
  }
  setInterval(refreshSessionWorking, 1000);
  pollSessionWork();

  function netJson(url, opts) {
    if (window.CoreUINet) return window.CoreUINet.fetchJson(url, opts);
    return fetch(url, { credentials: 'include', cache: 'no-store' }).then(function (r) { return r.json(); });
  }

  function netOnline() {
    return window.CoreUINet ? window.CoreUINet.isOnline() : navigator.onLine !== false;
  }

  function netBackoff(attempt, baseMs, capMs) {
    return window.CoreUINet ? window.CoreUINet.backoff(attempt, baseMs, capMs)
      : Math.min(capMs, baseMs * Math.pow(2, Math.min(8, attempt)));
  }

  function netRecord(entry) {
    if (window.CoreUINet) window.CoreUINet.record(entry);
  }

  // 0.8.54: a line where a new day begins in the chat ("Heute", "Gestern", "Dienstag,
  // 1. Dezember 2026"). Each message row carries its instant (data-time). One observer on
  // the visible list keeps the lines in step with every way rows arrive (the whole history,
  // an older page, a live answer) without changing those paths; it watches only the list's
  // own children, so a streaming answer does not wake it.
  var messagesHost = messagesInner;
  var dayDividerObserver = null;

  // The first row in view stays where it was. Native scroll anchoring does not cover this:
  // an older page sets scrollTop itself, and the lines arrive after that, before the browser
  // picked a new anchor. Measured after the change, so a shift the browser already undid is 0.
  function firstRowInView() {
    if (!messagesArea || !messagesHost) return null;
    var top = messagesArea.getBoundingClientRect().top;
    var rows = messagesHost.querySelectorAll(':scope > .msg-row');
    for (var i = 0; i < rows.length; i++) {
      var box = rows[i].getBoundingClientRect();
      if (box.bottom > top) return {row: rows[i], top: box.top};
    }
    return null;
  }

  function syncDayDividers() {
    var time = window.CoreAITime;
    if (!time || !messagesHost) return;
    var anchor = firstRowInView();
    var now = new Date();
    var wanted = [];
    var lastDay = '';
    Array.prototype.forEach.call(messagesHost.querySelectorAll(':scope > .msg-row[data-time]'), function (row) {
      var at = row.getAttribute('data-time');
      var day = time.dayKey(at);
      if (!day || day === lastDay) return;
      lastDay = day;
      wanted.push({row: row, label: time.dayLabel(at, now)});
    });
    var old = Array.prototype.slice.call(messagesHost.querySelectorAll(':scope > .msg-day-divider'));
    // A line that is already right (same label, directly before its row) stays untouched.
    var keep = [];
    wanted.forEach(function (item) {
      var before = item.row.previousElementSibling;
      if (before && before.classList.contains('msg-day-divider') && before.getAttribute('data-day-label') === item.label) {
        keep.push(before);
        return;
      }
      var line = document.createElement('div');
      line.className = 'msg-day-divider';
      line.setAttribute('role', 'separator');
      line.setAttribute('aria-label', item.label);
      line.setAttribute('data-day-label', item.label);
      var text = document.createElement('span');
      text.textContent = item.label;
      line.appendChild(text);
      messagesHost.insertBefore(line, item.row);
    });
    old.forEach(function (line) {
      if (keep.indexOf(line) < 0 && line.parentNode) line.parentNode.removeChild(line);
    });
    if (dayDividerObserver) dayDividerObserver.takeRecords();
    if (anchor && anchor.row.isConnected && messagesArea) {
      var shift = anchor.row.getBoundingClientRect().top - anchor.top;
      if (shift) messagesArea.scrollTop += shift;
    }
    state.timeLabelDay = time.dayKey(now);
  }

  if (messagesHost && typeof MutationObserver === 'function') {
    dayDividerObserver = new MutationObserver(function () { syncDayDividers(); });
    dayDividerObserver.observe(messagesHost, {childList: true});
  }

  // After midnight "Heute" becomes "Gestern": the list and the lines are drawn again once.
  function refreshDayLabels() {
    var time = window.CoreAITime;
    if (!time || state.timeLabelDay === time.dayKey(new Date())) return;
    renderSessionList();
    syncDayDividers();
  }
  setInterval(refreshDayLabels, 60000);
  document.addEventListener('visibilitychange', function () {
    if (document.visibilityState === 'visible') refreshDayLabels();
  });

  // #112: inactive sessions keep only their newest page in memory; the
  // server stays the source of truth and returns the rest on demand.
  function trimSessionCaches(activeId) {
    activeId = String(activeId || '');
    state.sessionLru = [activeId].concat(state.sessionLru.filter(function (id) { return id !== activeId; }));
    Object.keys(state.messageCacheBySession).forEach(function (id) {
      if (id === activeId || state.pendingBySession[id]) return;
      var rank = state.sessionLru.indexOf(id);
      if (rank < 0 || rank >= CACHE_MAX_SESSIONS) {
        delete state.messageCacheBySession[id];
        delete state.historyHasMoreBySession[id];
        delete state.historyOldestBySession[id];
        return;
      }
      var rows = state.messageCacheBySession[id];
      if (!Array.isArray(rows) || rows.length <= CACHE_KEEP_INACTIVE) return;
      var kept = rows.slice(rows.length - CACHE_KEEP_INACTIVE);
      state.messageCacheBySession[id] = kept;
      state.historyHasMoreBySession[id] = true;
      state.historyOldestBySession[id] = Number(kept[0].id) || 0;
    });
    state.sessionLru = state.sessionLru.slice(0, CACHE_MAX_SESSIONS);
  }

  function selectSession(sessionId) {
    state.draftProjectId = null;
    if (window.CoreAIProjects && window.CoreAIProjects.closeHome) window.CoreAIProjects.closeHome();
    if (state.bgTimer) clearTimeout(state.bgTimer);
    // #112: a session switch cancels the previous history request and its retry.
    if (state.historyAbort) state.historyAbort.abort();
    state.historyAbort = null;
    if (state.historyRetryTimer) clearTimeout(state.historyRetryTimer);
    state.historyRetryTimer = null;
    state.viewEpoch++;
    state.activeSessionId = String(sessionId || '');
    delete state.renderLimitBySession[state.activeSessionId];
    trimSessionCaches(state.activeSessionId);
    if (chatFollow) chatFollow.reset();
    var ses = activeSession();
    refreshComposerPlaceholder();
    if (!ses) { showSessionInsights(false); return Promise.resolve(); }
    messagesArea.classList.remove('is-welcome');
    showSessionInsights(true);
    if (welcomeScreen) welcomeScreen.hidden = true;
    if (TCI_MODE) showTciHome(false);
    if (state.editingMessage && String(state.editingMessage.session_id) !== String(ses.id)) {
      clearMessageEdit(false);
    }

    rememberActiveSession(ses.id);
    if (insights) insights.refresh(ses.id);
    headerSessionName.textContent = ses.title;
    headerSessionName.setAttribute('translate', 'no'); // 0.8.82: a chat title stays as written
    messagesInner.innerHTML = '';
    state.typingEl = null;
    state.thinkingPanelEl = null;
    updateActivePendingUi();
    renderSessionList();

    // Bereits bestaetigte Daten sofort aus dem sitzungseigenen Cache anzeigen.
    // Ein kurzzeitiger API-Fehler darf einen vorhandenen Verlauf nicht optisch
    // verschwinden lassen.
    if (Array.isArray(state.messageCacheBySession[ses.id])) {
      try { renderHistory(ses); }
      catch (error) {
        // Cached UI can be malformed; a fresh authenticated GET must still run.
        console.error('[CoreAI] Cached conversation render failed:',error);
      }
    }
    return loadChatHistory(ses).then(function () { drainQueuedTurn(ses.id); });
  }

  function workEventMerge(serverEvents, liveEvents) {
    if (!window.CoreUIWorkEvents || !window.CoreUIWorkEvents.merge) {
      return Array.isArray(serverEvents) ? serverEvents : [];
    }
    return window.CoreUIWorkEvents.merge(serverEvents, liveEvents);
  }

  function rememberLiveWorkEvent(sessionId, turnId, runKey, raw) {
    if (!window.CoreUIWorkEvents || !window.CoreUIWorkEvents.normalize) return null;
    var event = window.CoreUIWorkEvents.normalize(raw);
    if (!event) return null;
    var bucket = state.liveWorkEventsBySession[sessionId];
    if (!bucket || bucket.turnId !== turnId || bucket.runKey !== runKey) {
      bucket = {turnId:turnId,runKey:runKey,events:[]};
      state.liveWorkEventsBySession[sessionId] = bucket;
    }
    bucket.events = workEventMerge(bucket.events,[event]);
    return event;
  }

  function liveWorkForReply(sessionId, turnId, runKey) {
    var bucket = state.liveWorkEventsBySession[sessionId];
    return bucket && bucket.turnId === turnId && bucket.runKey === runKey
      ? bucket.events : [];
  }

  function mergeSessionMessages(sessionId, rows) {
    var merged = {};
    (state.messageCacheBySession[sessionId] || []).concat(rows || []).forEach(function(m) {
      if (!m || Number(m.id) <= 0) return;
      var id = String(m.id);
      var prior = merged[id];
      if (isEmberMsg(m)) {
        var turnId = Number(m.reply_to_id) || 0;
        var pendingTurn = Number(state.pendingBySession[sessionId]) || 0;
        var bucket = state.liveWorkEventsBySession[sessionId];
        var liveEvents = bucket && pendingTurn === turnId && bucket.turnId === turnId
          ? bucket.events : [];
        var oldEvents = prior && Array.isArray(prior.work_events) ? prior.work_events : [];
        var combined = workEventMerge(m.work_events, workEventMerge(oldEvents,liveEvents));
        if (combined.length) {
          m = Object.assign({},m,{work_events:combined});
          if (liveEvents.length) state.lastCompletedWorkMessageBySession[sessionId] = Number(m.id);
        }
      }
      merged[id] = m;
    });
    state.messageCacheBySession[sessionId] = Object.keys(merged).map(function(id) {
      return merged[id];
    }).sort(function(a, b) { return Number(a.id) - Number(b.id); });
  }

  function renderMessageRecord(m) {
    var text = m.message || '';
    if (m.is_ember === true || isEmberMsg(m)) {
      appendMessageEl('ember', text, state.assistantName, m.thinking_content || null, m.attachments || m.attachment || null, m.created_at, m);
    } else if (String(m.character_name || '').toLowerCase() === 'system' || String(m.character_id || '').toLowerCase() === 'system') {
      appendMessageEl('system', text);
    } else {
      appendMessageEl('user', stripEmberPrefix(text), state.userDisplayName || m.character_name || state.charName, null, m.attachments || m.attachment || null, m.created_at, m);
      appendFailedTurnEl(m);
    }
  }

  // 0.8.80: the text of a turn that ended without a saved answer, live and after a reload. A plain chat has
  // no project order; the old text named one in every chat.
  // #374 (0.9.26): also a cancelled run and one that was never started (the page that sent the question was
  // gone before the run began, and nobody opened the chat within ten minutes).
  function failedReplyText(sessionId, events, status, errorCode) {
    // 0.9.67: the TCI's chat names the TCI and has no work path to point to (only small icons while it works).
    if (TCI_MODE) {
      var who = state.assistantName || 'TCI';
      if (status === 'cancelled' && errorCode === 'never_started') {
        return 'Diese Nachricht wurde nicht bearbeitet; ' + who + ' hat noch nicht daran gearbeitet. Du kannst sie erneut senden.';
      }
      if (status === 'cancelled') return 'Abgebrochen: ' + who + ' hat auf deinen Wunsch aufgehört, bevor eine Antwort gespeichert war.';
      if (status === 'interrupted') return '⚠ ' + who + ' wurde unterbrochen, bevor eine Antwort gespeichert war. Du kannst die Nachricht erneut senden.';
      return '⚠ ' + who + ' konnte gerade nicht antworten. Du kannst die Nachricht erneut senden.';
    }
    var failedSession = sessionById(sessionId);
    var projectRun = !!(failedSession && failedSession.project_id) || (events || []).some(function (event) {
      return /^Projekt/.test(String(event && event.title || ''));
    });
    if (status === 'cancelled' && errorCode === 'never_started') {
      return 'Dieser Auftrag wurde nicht gestartet; Mara hat noch nicht daran gearbeitet. Du kannst die Frage erneut senden.';
    }
    if (status === 'cancelled') {
      return 'Auftrag abgebrochen: Mara hat auf deinen Wunsch aufgehört, bevor sie eine Antwort gespeichert hat.'
        + (projectRun ? ' Bereits gesicherte Dateien bleiben erhalten.' : '');
    }
    // 0.9.26: a run without any recorded step has no work steps above to point to; its reason stands below.
    var stepless = !(events || []).length;
    if (status === 'interrupted') {
      if (stepless && !projectRun) return '⚠ Der Lauf wurde unterbrochen, bevor Mara eine Antwort speichern konnte.';
      return '⚠ Der Lauf wurde unterbrochen, bevor Mara eine Antwort speichern konnte. '
        + (projectRun ? 'Bereits gesicherte Dateien bleiben erhalten.' : 'Der Grund steht im Arbeitsweg darüber.');
    }
    if (stepless && !projectRun) return '⚠ Mara konnte keine Antwort speichern.';
    return projectRun
      ? '⚠ Mara konnte keine Antwort speichern. Der Projektauftrag ist nicht abgeschlossen. Bereits gesicherte Dateien bleiben erhalten.'
      : '⚠ Mara konnte keine Antwort speichern. Der Grund steht im Arbeitsweg darüber.';
  }

  // #374 (0.9.26): the reason of a run that ended without a recorded step (a lost server process, a Core that
  // never answered), as the message details name it. Nothing when there are steps (they hold the reason), for
  // a cancelled run (its text says what happened) and for an unknown code.
  function failedReasonEl(events, status, errorCode) {
    if ((events || []).length || status === 'cancelled') return null;
    var reason = runEndReason(errorCode);
    if (!reason) return null;
    var line = document.createElement('div');
    line.className = 'msg-failed-reason';
    var label = document.createElement('span');
    label.className = 'msg-failed-reason-label';
    label.textContent = 'GRUND';
    var value = document.createElement('span');
    value.textContent = reason;
    line.appendChild(label);
    line.appendChild(value);
    return line;
  }

  // 0.8.80: a question whose run failed before an answer was saved showed nothing after a reload; its
  // work steps (with the diagnostics behind the (i)) and the failure text come back below it.
  // #374 (0.9.26): a cancelled run and one without any recorded step are drawn too (the latter without a
  // timeline), so a question without an answer always says how its run ended.
  var TURN_END_STATES = ['failed', 'interrupted', 'cancelled'];
  function appendFailedTurnEl(record) {
    var run = record && record.failed_run;
    if (!run || TURN_END_STATES.indexOf(String(run.status || '')) < 0) return null;
    var events = Array.isArray(run.work_events) ? run.work_events : [];
    var sessionId = String(record.session_id || state.activeSessionId || '');
    if (Number(state.pendingBySession[sessionId]) === Number(record.id)) return null;
    // 0.9.26: a question that got an answer since (a new run, an edit) does not show an older end from the cache.
    var cached = state.messageCacheBySession && state.messageCacheBySession[sessionId];
    if (Array.isArray(cached) && cached.some(function (row) {
      return isEmberMsg(row) && Number(row.reply_to_id) === Number(record.id);
    })) return null;
    var row = document.createElement('div');
    // The language switch translates the text of an is-failed row (it is CoreAI's, not Mara's words).
    row.className = run.status === 'cancelled' ? 'msg-row ember is-failed is-cancelled' : 'msg-row ember is-failed';
    row.setAttribute('data-failed-turn', String(Number(record.id) || 0));
    var avatar = document.createElement('div');
    avatar.className = 'msg-avatar';
    applyMessageAvatar(avatar, 'ember', state.assistantName || 'Mara');
    row.appendChild(avatar);
    var content = document.createElement('div');
    content.className = 'msg-content';
    content.appendChild(buildTciMessageHeading());
    // 0.9.67: the TCI's chat shows no work path.
    if (window.CoreUIWorkEvents && events.length && !TCI_MODE) {
      var timeline = window.CoreUIWorkEvents.create({events: events});
      if (timeline) content.appendChild(timeline);
    }
    var bubble = document.createElement('div');
    bubble.className = 'msg-bubble';
    bubble.textContent = failedReplyText(sessionId, events, run.status, run.error_code);
    content.appendChild(bubble);
    var reasonEl = failedReasonEl(events, run.status, run.error_code);
    if (reasonEl) content.appendChild(reasonEl);
    // #374 (0.9.27): images the run had already made stay visible below its end (and stay in the account).
    var images = (Array.isArray(run.images) ? run.images : []).filter(function (image) {
      return image && image.kind === 'image' && /^[a-f0-9]{32}$/.test(String(image.uuid || ''));
    }).slice(0, 4);
    images.forEach(function (image) {
      content.appendChild(buildAttachmentEl(Object.assign({}, image, {generated: true})));
    });
    if (images.length) {
      var kept = document.createElement('div');
      kept.className = 'msg-failed-kept';
      kept.textContent = images.length === 1 ? 'Das fertige Bild bleibt erhalten.' : 'Die fertigen Bilder bleiben erhalten.';
      content.appendChild(kept);
    }
    // #374 (0.9.28): plan versions the run had already saved stay downloadable below its end, as in an answer.
    var plans = (Array.isArray(run.plans) ? run.plans : []).filter(function (plan) {
      return plan && plan.kind === 'plan' && /^[a-f0-9]{32}$/.test(String(plan.id || ''));
    });
    var planCards = plans.length && window.CoreUIArtifacts && typeof window.CoreUIArtifacts.render === 'function'
      ? window.CoreUIArtifacts.render(plans, 0) : null;
    if (planCards && planCards.childNodes.length) {
      content.appendChild(planCards);
      var keptPlan = document.createElement('div');
      keptPlan.className = 'msg-failed-kept';
      keptPlan.textContent = plans.length === 1 ? 'Der gesicherte Projektplan bleibt erhalten.'
        : 'Die gesicherten Planversionen bleiben erhalten.';
      content.appendChild(keptPlan);
    }
    // #374 (0.9.49): the task continues from its last verified step only when the person taps "Fortsetzen".
    var resumeEl = buildResumeHint(record, run, row);
    if (resumeEl) content.appendChild(resumeEl);
    var timeEl = document.createElement('div');
    timeEl.className = 'msg-time';
    var when = new Date(run.finished_at || record.created_at || Date.now());
    if (Number.isNaN(when.getTime())) when = new Date();
    timeEl.textContent = when.toLocaleTimeString('de-DE', {hour:'2-digit', minute:'2-digit'})
      + ', ' + when.toLocaleDateString('de-DE', {day:'2-digit', month:'2-digit', year:'2-digit'});
    content.appendChild(timeEl);
    row.setAttribute('data-time', when.toISOString());
    row.appendChild(content);
    messagesInner.appendChild(row);
    return row;
  }

  // #374 (0.9.49): the server offers "Fortsetzen" for the chat's newest question whose task was interrupted with a
  // verified checkpoint and no unconfirmed step (resume.available). Without the offer two reasons are explained;
  // the others show nothing extra (the text above already says how the run ended).
  var RESUME_REFUSED_TEXT = {
    unconfirmed_side_effect: 'Ein Schritt dieses Auftrags ist noch unbestätigt. Damit nichts doppelt passiert, kann Mara hier nicht fortsetzen.',
    checkpoint_already_resumed: 'Mara hat diesen Auftrag ab dem letzten bestätigten Schritt schon einmal fortgesetzt. Seitdem ist kein neuer Schritt bestätigt.'
  };

  function buildResumeHint(record, run, row) {
    var resume = run && run.resume;
    if (!resume || run.status !== 'interrupted' || !(Number(record && record.id) > 0)) return null;
    if (resume.available !== true) {
      var refused = RESUME_REFUSED_TEXT[String(resume.reason || '')];
      if (!refused) return null;
      var line = document.createElement('div');
      line.className = 'msg-failed-kept';
      line.textContent = refused;
      return line;
    }
    var hint = document.createElement('div');
    hint.className = 'msg-retry-hint msg-resume-hint';
    var note = document.createElement('span');
    note.textContent = 'Mara kann ab dem letzten bestätigten Schritt weitermachen.';
    var button = document.createElement('button');
    button.type = 'button';
    button.className = 'msg-retry-btn msg-resume-btn';
    button.textContent = 'Fortsetzen';
    button.setAttribute('aria-label', 'Auftrag ab dem letzten bestätigten Schritt fortsetzen');
    button.addEventListener('click', function () { resumeFailedTurn(record, row, button); });
    hint.appendChild(note);
    hint.appendChild(button);
    return hint;
  }

  // The tap opens the turn's stream with resume=1; the server checks the offer again before it touches the run
  // and answers resume_unavailable when it no longer holds (nothing is started then).
  function resumeFailedTurn(record, row, button) {
    var sessionId = String(record.session_id || state.activeSessionId || '');
    var ses = sessionById(sessionId);
    var turnId = Number(record.id) || 0;
    if (!ses || turnId <= 0) return;
    if (state.pendingBySession[sessionId]) {
      generationActionError('generation_busy');
      return;
    }
    button.disabled = true;
    delete record.failed_run;
    if (row && row.parentNode) row.parentNode.removeChild(row);
    state.pendingBySession[sessionId] = turnId;
    state.sendTimestamp = Date.now();
    state.sendTimestampBySession[sessionId] = state.sendTimestamp;
    if (isActiveSession(sessionId)) {
      updateActivePendingUi();
      setStatus('waiting', (state.assistantName || 'Mara').toUpperCase() + ' SETZT FORT\u2026');
      showTypingIndicator(true);
    }
    openStreamForReply(ses, turnId, null, String(record.character_id || state.characterId), {resume: true});
  }

  function isContinuationRecord(record) {
    return !!(record && record.generation && record.generation.mode === 'continue');
  }

  function variantSelectionForSession(sessionId) {
    if (!state.variantSelectionBySession[sessionId]) state.variantSelectionBySession[sessionId] = {};
    return state.variantSelectionBySession[sessionId];
  }

  // #112: very long chats render only their newest records; older cached
  // ones come back with the "older" button before the server is asked.
  function visibleRecords(ses) {
    var rows = state.messageCacheBySession[ses.id] || [];
    var limit = Number(state.renderLimitBySession[ses.id]) || RENDER_LIMIT;
    if (rows.length <= limit) return rows;
    var start = rows.length - limit;
    // Begin with a question so no reply loses its turn or its variants.
    while (start > 0 && isEmberMsg(rows[start])) start--;
    var firstId = Number(rows[start] && rows[start].id) || 0;
    return rows.slice(start).filter(function (record) {
      var turnId = Number(record && record.reply_to_id) || 0;
      return !(isEmberMsg(record) && turnId > 0 && turnId < firstId);
    });
  }

  function hiddenRecordCount(ses) {
    return Math.max(0, (state.messageCacheBySession[ses.id] || []).length - visibleRecords(ses).length);
  }

  function renderConversationRows(ses, onlyRows) {
    var rows = onlyRows || visibleRecords(ses);
    var groups = {};
    rows.forEach(function (record) {
      var turnId = Number(record && record.reply_to_id) || 0;
      if (turnId <= 0 || !isEmberMsg(record) || isContinuationRecord(record)) return;
      if (!groups[String(turnId)]) groups[String(turnId)] = [];
      groups[String(turnId)].push(record);
    });
    Object.keys(groups).forEach(function (turnId) {
      groups[turnId].sort(function (a, b) { return Number(a.id) - Number(b.id); });
    });

    var selection = variantSelectionForSession(ses.id);
    var selectedByTurn = {};
    Object.keys(groups).forEach(function (turnId) {
      var variants = groups[turnId];
      var selectedId = Number(selection[turnId]) || 0;
      var selectedIndex = variants.findIndex(function (record) { return Number(record.id) === selectedId; });
      if (selectedIndex < 0) selectedIndex = variants.length - 1;
      var selected = variants[selectedIndex];
      selection[turnId] = Number(selected.id) || 0;
      selectedByTurn[turnId] = selected;
    });

    var renderedPrimary = {};
    rows.forEach(function (record) {
      var turnId = Number(record && record.reply_to_id) || 0;
      if (turnId > 0 && isEmberMsg(record) && !isContinuationRecord(record)) {
        var key = String(turnId);
        if (renderedPrimary[key]) return;
        renderedPrimary[key] = true;
        var selected = selectedByTurn[key] || record;
        selected._variantGroup = groups[key] || [selected];
        selected._variantIndex = selected._variantGroup.findIndex(function (variant) {
          return Number(variant.id) === Number(selected.id);
        });
        renderMessageRecord(selected);
        return;
      }
      if (turnId > 0 && isEmberMsg(record) && isContinuationRecord(record)) {
        var sourceId = Number(record.generation && record.generation.source_response_id) || 0;
        var selectedSource = selectedByTurn[String(turnId)];
        if (sourceId > 0 && selectedSource && sourceId !== Number(selectedSource.id)) return;
      }
      renderMessageRecord(record);
    });
  }

  function renderQueuedTurns(ses) {
    var queued = state.queuedTurnsBySession[String(ses.id)] || [];
    queued.forEach(function (turn) {
      appendMessageEl(
        'user',
        String(turn.text || ''),
        state.userDisplayName || state.charName,
        null,
        null,
        turn.created_at,
        { queued: true, queue_id: turn.id, session_id: String(ses.id) }
      );
    });
  }

  // A full page navigation discards JS state. Rehydrate ONLY the existing,
  // authenticated server run; never re-open SSE or issue another inference.
  function recoverActiveRun(ses, data) {
    var run = data && data.active_run;
    if (!ses || !run || typeof run !== 'object') return false;
    var sessionId = String(ses.id);
    var turnId = Number(run.turn_id) || 0;
    var runId = String(run.id || '');
    var runKey = String(run.run_key || '');
    if (turnId <= 0 || !/^[a-f0-9]{32}$/.test(runId)
        || !/^[a-z0-9_-]{1,48}$/.test(runKey)
        || ['queued','running','waiting_tool'].indexOf(String(run.status)) < 0) return false;
    var records = state.messageCacheBySession[sessionId] || [];
    if (!records.some(function (row) {
      return Number(row.id) === turnId && !isEmberMsg(row);
    })) return false;
    // Stale snapshot: this run already finished here, already produced a saved
    // reply, or is the base run of a turn that already has its first reply.
    // Resurrecting it re-rendered the whole chat right after an answer.
    // #374 (0.9.29): the server offers to continue a run after the reports of its own browser tasks once per
    // verified checkpoint; this tab takes that offer once. Those reports are no answer of the run.
    var continuation = run.continuation === true && String(run.status) === 'queued' && runKey === 'base'
      && Number(run.resume_checkpoint) > 0;
    var finishedKey = continuation ? runId + '@' + Number(run.resume_checkpoint) : runId;
    var finished = state.finishedRunsBySession && state.finishedRunsBySession[sessionId];
    if (finished && finished[finishedKey]) return false;
    var ownResults = asyncResultIds(run, turnId);
    // #374 (0.9.45): the plan reply of the run's own Deep Research was its answer until the research was verified;
    // a history loaded before that still names the run on it. It is one of the run's results now, no answer.
    if (records.some(function (row) {
      return isEmberMsg(row) && ownResults.indexOf(Number(row.id)) < 0
        && ((row.agent_run && String(row.agent_run.id) === runId)
          || (runKey === 'base' && Number(row.reply_to_id) === turnId && !row.generation));
    })) return false;
    var oldTurn = Number(state.pendingBySession[sessionId]) || 0;
    if (oldTurn > 0 && oldTurn !== turnId) return false;
    if (state.pendingBySession[sessionId] === true) return false; // initial POST in flight
    var wasPending = !!state.pendingBySession[sessionId];
    if (continuation) {
      if (!state.finishedRunsBySession) state.finishedRunsBySession = {};
      if (!state.finishedRunsBySession[sessionId]) state.finishedRunsBySession[sessionId] = {};
      state.finishedRunsBySession[sessionId][finishedKey] = true;
    }
    if (!wasPending) state.pendingBySession[sessionId] = turnId;
    state.activeAgentRunsBySession[sessionId] = {
      id:runId,cancel_requested:run.cancel_requested === true
    };
    var prior = state.liveWorkEventsBySession[sessionId];
    var oldEvents = prior && prior.turnId === turnId && prior.runKey === runKey
      ? prior.events : [];
    var events = workEventMerge(oldEvents, data.active_work_events);
    state.liveWorkEventsBySession[sessionId] = {
      turnId:turnId,runKey:runKey,events:events
    };
    if (isActiveSession(sessionId)) {
      if (state.pendingCancelBySession[sessionId]) requestActiveRunCancel();
      else updateActivePendingUi();
      if (wasPending && state.thinkingPanelEl && window.CoreUIWorkEvents) {
        var body = state.thinkingPanelEl.querySelector('.work-body');
        if (body) events.forEach(function (event) {
          window.CoreUIWorkEvents.add(body,event);
        });
      }
    }
    return !wasPending || continuation;
  }

  function restoreLiveBrowse(ses, run) {
    if (!ses || !run || run.status !== 'waiting_tool') return;
    var sessionId = String(ses.id);
    var jobId = Number(run.browse_job_id);
    var activeRun = state.activeAgentRunsBySession[sessionId];
    if (!isActiveSession(sessionId) || !activeRun || activeRun.id !== String(run.id)
        || !Number.isSafeInteger(jobId) || jobId <= 0) return;
    openBrowseWindow(jobId, sessionId, run.browse_show_live === true, Number(run.turn_id), String(run.run_key || 'base'));
  }

  // Reattach to the EXISTING server-owned job. Only an unclaimed, queued
  // job needs its first SSE request; running jobs must only be observed.
  // The lock + queued->running transition on the server prevent duplicate work.
  function reconnectRecoveredRun(ses, run) {
    if (!ses || !run || !isActiveSession(String(ses.id))) return;
    var turnId = Number(run.turn_id) || 0;
    if (turnId <= 0) return;
    var runKey = String(run.run_key || 'base');
    var status = String(run.status || '');
    restoreLiveBrowse(ses, run);
    if (status === 'queued') {
      var turn = (state.messageCacheBySession[String(ses.id)] || []).find(function (row) {
        return Number(row.id) === turnId && !isEmberMsg(row);
      });
      if (!turn) return;
      var request = /^[a-f0-9]{32}$/.test(runKey)
        ? {id:runKey,character_id:String(turn.character_id || state.characterId)} : null;
      if (runKey !== 'base' && !request) return;
      openStreamForReply(ses,turnId,request,String(turn.character_id || state.characterId));
    } else if (/^[a-f0-9]{32}$/.test(runKey)) {
      startGenerationStatusPoll(ses,{id:runKey});
    } else if (runKey === 'base' && (status === 'running' || status === 'waiting_tool')) {
      startFastPoll(ses,turnId);
    }
  }

  // #374 (0.9.29): the reports of the run's own browser tasks the server names for the run of this turn.
  function asyncResultIds(run, turnId) {
    if (!run || Number(run.turn_id) !== Number(turnId) || !Array.isArray(run.async_results)) return [];
    return run.async_results.map(Number).filter(function (id) { return Number.isSafeInteger(id) && id > 0; });
  }

  // Build an authenticated history off-screen and commit its DOM in one
  // operation. An invalid work card must never erase the last usable chat.
  function renderHistory(ses) {
    if (!isActiveSession(ses.id)) return;
    var visibleInner = messagesInner;
    var draft = document.createElement('div');
    var priorTyping = state.typingEl;
    var priorThinking = state.thinkingPanelEl;
    var priorStop = state.agentStopEl;
    messagesInner = draft;
    try {
      state.typingEl = null;
      state.thinkingPanelEl = null;
      state.agentStopEl = null;
      appendOlderButton(ses);
      renderConversationRows(ses);
      placeBranchLine(ses);
      if (!state.messageCacheBySession[ses.id] || !state.messageCacheBySession[ses.id].length) {
        appendMessageEl('system', 'TERRA-NET VERBINDUNG HERGESTELLT. COREUI TERMINAL AKTIV.');
      }
      if (state.pendingBySession[ses.id]) {
        showTypingIndicator();
        setStatus('waiting', (state.assistantName || 'Mara').toUpperCase() + ' ANTWORTET\u2026');
      }
      renderQueuedTurns(ses);
    } catch (error) {
      state.typingEl = priorTyping;
      state.thinkingPanelEl = priorThinking;
      state.agentStopEl = priorStop;
      throw error;
    } finally {
      messagesInner = visibleInner;
    }
    // No intermediate blank frame: the previous messages stay untouched
    // until the entire new view was built successfully.
    visibleInner.replaceChildren.apply(visibleInner,Array.prototype.slice.call(draft.childNodes));
    var browse = state.liveBrowse;
    if (browse && !browse.panel.isConnected) {
      browse.close();
      // The same chat was only drawn again (a queued message, a variant, a
      // profile update): its research job still runs, so watch it in the new
      // typing row. Otherwise a later job error would never be noticed.
      if (browse.sessionId === String(ses.id) && state.typingEl
          && Number(state.pendingBySession[browse.sessionId]) === browse.turnId) {
        openBrowseWindow(browse.jobId, browse.sessionId, browse.showLive, browse.turnId, browse.runKey);
      }
    }
    if (chatFollow) chatFollow.refresh();
  }

  function appendOlderButton(ses) {
    var hidden = hiddenRecordCount(ses);
    if (hidden > 0 || state.historyHasMoreBySession[ses.id]) {
      var older = document.createElement('button');
      older.type = 'button';
      older.className = 'history-load-older';
      older.textContent = 'AELTERE NACHRICHTEN LADEN';
      older.disabled = !!state.pendingBySession[ses.id] && hidden === 0;
      older.addEventListener('click', function() {
        older.disabled = true;
        if (chatFollow && chatFollow.release) chatFollow.release();
        if (hiddenRecordCount(ses) > 0) {
          // Already in memory: show more without a request, keep the anchor.
          state.renderLimitBySession[ses.id] = visibleRecords(ses).length + RENDER_STEP;
          renderHistoryKeepingAnchor(ses);
          return;
        }
        loadChatHistory(ses, state.historyOldestBySession[ses.id] || 0, true);
      });
      messagesInner.insertBefore(older, messagesInner.firstChild);
    }
  }

  // #112: an older page is placed in front of the rows already on screen.
  // Existing nodes (live work view, previews, listeners) are moved, not
  // rebuilt, so the cost no longer grows with the length of the chat. A
  // turn whose replies straddle both parts needs the full grouped render.
  function prependOlderRecords(ses, oldestBefore) {
    if (!(oldestBefore > 0) || !messagesInner.querySelector('.msg-row')) return null;
    var cache = state.messageCacheBySession[ses.id] || [];
    var older = cache.filter(function (record) { return Number(record.id) < oldestBefore; });
    var olderTurns = {};
    older.forEach(function (record) {
      if (isEmberMsg(record) && Number(record.reply_to_id) > 0) olderTurns[String(record.reply_to_id)] = true;
    });
    var straddles = cache.some(function (record) {
      return Number(record.id) >= oldestBefore && isEmberMsg(record)
        && olderTurns[String(Number(record.reply_to_id) || 0)];
    });
    if (straddles) return null;
    var started = Date.now();
    var height = messagesArea ? messagesArea.scrollHeight : 0;
    var top = messagesArea ? messagesArea.scrollTop : 0;
    Array.prototype.slice.call(messagesInner.querySelectorAll(':scope > .history-load-older, :scope > .history-retry'))
      .forEach(function (node) { messagesInner.removeChild(node); });
    // Build the older rows off-screen, then insert them in one step.
    var visibleInner = messagesInner;
    var holder = document.createElement('div');
    messagesInner = holder;
    try {
      renderConversationRows(ses, older);
    } finally {
      messagesInner = visibleInner;
    }
    var fresh = document.createDocumentFragment();
    while (holder.firstChild) fresh.appendChild(holder.firstChild);
    messagesInner.insertBefore(fresh, messagesInner.firstChild);
    placeBranchLine(ses);
    appendOlderButton(ses);
    if (messagesArea) messagesArea.scrollTop = Math.max(0, messagesArea.scrollHeight - height + top);
    return Date.now() - started;
  }

  // Prepending keeps the message the reader looked at in place instead of
  // jumping to the oldest row.
  function renderHistoryKeepingAnchor(ses) {
    var height = messagesArea ? messagesArea.scrollHeight : 0;
    var top = messagesArea ? messagesArea.scrollTop : 0;
    var started = Date.now();
    renderHistory(ses);
    if (messagesArea) messagesArea.scrollTop = Math.max(0, messagesArea.scrollHeight - height + top);
    return Date.now() - started;
  }

  function clearHistoryRetry() {
    if (state.historyRetryTimer) clearTimeout(state.historyRetryTimer);
    state.historyRetryTimer = null;
    var bar = messagesInner && messagesInner.querySelector('.history-retry');
    if (bar && bar.parentNode) bar.parentNode.removeChild(bar);
  }

  // One visible notice with a manual retry instead of a new system line per
  // failure. Rendered messages and the composer draft stay untouched.
  function showHistoryRetry(ses, error, prepend) {
    clearHistoryRetry();
    var bar = document.createElement('div');
    bar.className = 'history-retry';
    bar.setAttribute('role', 'status');
    var text = document.createElement('p');
    var reason = window.CoreUINet ? window.CoreUINet.describe(error) : 'Der Verlauf konnte nicht geladen werden.';
    var cached = (state.messageCacheBySession[ses.id] || []).length > 0;
    text.textContent = '\u26a0 ' + reason + (cached ? ' Der zuletzt bestätigte Verlauf bleibt sichtbar.' : '');
    var button = document.createElement('button');
    button.type = 'button';
    button.textContent = 'ERNEUT LADEN';
    button.addEventListener('click', function () {
      state.historyFailuresBySession[ses.id] = 0;
      button.disabled = true;
      loadChatHistory(ses, prepend ? (state.historyOldestBySession[ses.id] || 0) : 0, !!prepend);
    });
    bar.appendChild(text);
    bar.appendChild(button);
    var older = messagesInner.querySelector('.history-load-older');
    if (prepend && older) {
      older.disabled = false;
      older.parentNode.insertBefore(bar, older.nextSibling);
    } else {
      messagesInner.appendChild(bar);
    }
  }

  // Bounded automatic retries with backoff; offline or hidden waits for the
  // online or visibility signal instead of spinning.
  function scheduleHistoryRetry(ses, failures) {
    if (failures > HISTORY_AUTO_RETRIES || !netOnline() || document.hidden) return;
    var epoch = state.viewEpoch;
    state.historyRetryTimer = setTimeout(function () {
      state.historyRetryTimer = null;
      if (epoch !== state.viewEpoch || !isActiveSession(ses.id)) return;
      loadChatHistory(ses);
    }, netBackoff(failures - 1, 2000, 30000));
  }

  // Exakte, serverseitig gefilterte History einer einzigen Sitzung.
  function loadChatHistory(ses, beforeId, prepend) {
    if (!state.characterId || !ses) return Promise.resolve();
    if (!prepend && !isActiveSession(ses.id)) {
      // A chat that is not open (its action finished in the background) must
      // not cancel the open chat's request or its status. Its next opening
      // loads it fresh from the server.
      var closedId = String(ses.id);
      delete state.messageCacheBySession[closedId];
      delete state.historyHasMoreBySession[closedId];
      delete state.historyOldestBySession[closedId];
      return Promise.resolve();
    }
    var epoch = state.viewEpoch;
    var url = API_BASE + '/console_messages.php?session_id=' + encodeURIComponent(ses.id)
      + '&character_id=' + encodeURIComponent(state.characterId)
      + '&limit=60';
    if (beforeId > 0) url += '&before_id=' + Number(beforeId);

    // #112: one abortable request per view; a newer load or a session
    // switch cancels it, a timeout ends it, the viewEpoch check stays.
    var controller = null;
    var oldestBefore = prepend ? Number(beforeId) || 0 : 0;
    if (!prepend) {
      if (state.historyAbort) state.historyAbort.abort();
      controller = typeof AbortController === 'function' ? new AbortController() : null;
      state.historyAbort = controller;
    }
    var started = Date.now();
    if (!prepend) setStatus('', 'LADE\u2026');
    return netJson(url, { signal: controller ? controller.signal : null, timeoutMs: HISTORY_TIMEOUT_MS,
      metric: prepend ? 'history_older' : 'history' })
    .then(function(d) {
      if (controller && state.historyAbort === controller) state.historyAbort = null;
      if (!d.ok || String(d.session_id || '') !== String(ses.id) || !Array.isArray(d.messages)) {
        throw new Error(d.error || 'history_failed');
      }
      if (!prepend) {
        // A history GET can race the send POST. Retain an already ACKed
        // pending user turn until the database snapshot catches up.
        var pendingId = Number(state.pendingBySession[ses.id]) || 0;
        var keep = (state.messageCacheBySession[ses.id] || []).filter(function (m) {
          return pendingId > 0 && Number(m.id) === pendingId && !isEmberMsg(m);
        });
        state.messageCacheBySession[ses.id] = keep;
      } else {
        // Newly loaded older rows are shown in full, the window grows with them.
        state.renderLimitBySession[ses.id] = visibleRecords(ses).length + d.messages.length;
      }
      mergeSessionMessages(ses.id, d.messages);
      if (!prepend) state.branchBySession[String(ses.id)] = d.branch && typeof d.branch === 'object' ? d.branch : null;
      state.historyFailuresBySession[ses.id] = 0;
      state.historyHasMoreBySession[ses.id] = !!d.has_more_before;
      state.historyOldestBySession[ses.id] = Number(d.oldest_id) || state.historyOldestBySession[ses.id] || 0;
      var newest = Number(d.last_id) || 0;
      if (newest > Number(ses.last_read_message_id || 0)) ses.last_read_message_id = newest;
      if (newest > Number(ses.last_message_id || 0)) ses.last_message_id = newest;
      ses.unread_count = 0;
      if (!isActiveSession(ses.id) || epoch !== state.viewEpoch) return;
      var resumed = !prepend && recoverActiveRun(ses, d);
      try {
        clearHistoryRetry();
        var renderMs;
        if (prepend) {
          renderMs = prependOlderRecords(ses, oldestBefore);
          if (renderMs === null) renderMs = renderHistoryKeepingAnchor(ses);
        } else {
          var renderStart = Date.now();
          renderHistory(ses);
          renderMs = Date.now() - renderStart;
        }
        netRecord({kind: 'history_render', records: d.messages.length,
          rendered: visibleRecords(ses).length, render_ms: renderMs, total_ms: Date.now() - started});
        if (!state.pendingBySession[ses.id]) setStatus('online', 'VERBUNDEN');
        if (!prepend) scrollToBottom();
        renderSessionList();
        if (resumed) reconnectRecoveredRun(ses, d.active_run);
        else restoreLiveBrowse(ses, d.active_run);
        scheduleBackgroundPoll();
      } catch (renderError) {
        // The HTTP request succeeded. Do not mislabel a DOM failure as a
        // server error or repeat the same broken render every few seconds.
        console.error('[CoreAI] Conversation display failed:',renderError);
        var problem = new Error('chat_render_failed');
        problem.kind = 'render';
        throw problem;
      }
    })
    .catch(function(error) {
      if (controller && state.historyAbort === controller) state.historyAbort = null;
      if (error && error.kind === 'aborted') return;
      if (!isActiveSession(ses.id) || epoch !== state.viewEpoch) return;
      var failures = (Number(state.historyFailuresBySession[ses.id]) || 0) + 1;
      state.historyFailuresBySession[ses.id] = failures;
      var hasCachedHistory = Array.isArray(state.messageCacheBySession[ses.id])
        && state.messageCacheBySession[ses.id].length > 0;
      var displayError = error && error.kind === 'render';
      // Only transport failures retry automatically. A broken UI would
      // otherwise cause the exact flashing / vanishing conversation loop.
      if (!displayError && hasCachedHistory && !messagesInner.querySelector('.msg-row')) {
        try { renderHistory(ses); }
        catch (renderError) {
          console.error('[CoreAI] Cached history fallback failed:',renderError);
          displayError = true;
          error = {kind:'render'};
        }
      }
      setStatus('error', displayError ? 'ANZEIGEFEHLER'
        : (netOnline() ? 'LADEFEHLER' : 'OFFLINE'));
      showHistoryRetry(ses, error, prepend);
      if (!displayError && !prepend) scheduleHistoryRetry(ses, failures);
      scheduleBackgroundPoll();
    });
  }

  // ── Hilfsfunktionen ──────────────────────────────────────
  function isEmberMsg(m) {
    return (m.character_name && m.character_name.toLowerCase() === 'ember') ||
           m.is_ember === true;
  }

  function stripEmberPrefix(text) {
    // "@Ember " am Anfang entfernen (case-insensitive)
    return text.replace(/^@ember\s*/i, '');
  }

  function profileInitials(value, fallback) {
    var clean = String(value || '').trim();
    if (!clean) return fallback;
    var parts = clean.split(/\s+/).filter(Boolean);
    if (parts.length > 1) return (parts[0].charAt(0) + parts[parts.length - 1].charAt(0)).toUpperCase();
    return clean.substring(0, 2).toUpperCase();
  }

  function applyMessageAvatar(element, role, name) {
    var isUser = role === 'user';
    var url = isUser ? state.userAvatarUrl : state.assistantAvatarUrl;
    element.textContent = profileInitials(name, isUser ? 'DU' : 'EM');
    element.classList.remove('has-image');
    if (!url) return;

    var image = document.createElement('img');
    image.className = 'msg-avatar-image';
    image.alt = '';
    image.decoding = 'async';
    image.loading = 'eager';
    image.addEventListener('load', function () {
      if (image.parentNode === element) element.classList.add('has-image');
    });
    image.addEventListener('error', function () {
      if (image.parentNode === element) element.removeChild(image);
      element.classList.remove('has-image');
    });
    element.appendChild(image);
    image.src = String(url);
  }

  // Suggested follow-ups are ordinary user questions presented as buttons.
  // Intentionally conservative: only the explicit closing question section,
  // never arbitrary lists in a model answer, is treated as interactive UI.
  function extractSuggestedReplies(markdown) {
    var source = String(markdown || '');
    if (!source || source.length > 18000) return [];
    var lines = source.split(/\r?\n/);
    var start = -1;
    for (var i = Math.max(0, lines.length - 18); i < lines.length; i++) {
      var heading = lines[i].trim().replace(/^#{1,6}\s*/, '').replace(/\*\*/g, '').replace(/^\d+[.)]\s*/, '');
      if (/^(?:was moechtest du als naechstes|was möchtest du als nächstes|wie soll es weitergehen|womit soll ich fortfahren|moechtest du als naechstes|möchtest du als nächstes)/i.test(heading)) start = i;
    }
    if (start < 0) return [];
    var choices = [];
    for (var j = start + 1; j < lines.length && j <= start + 12; j++) {
      var line = lines[j].trim();
      if (!line) continue;
      var match = line.match(/^(?:[-*•]|\d+[.)])\s+(.+)$/);
      if (!match) break;
      var label = match[1].replace(/\*\*/g, '').trim();
      if (!label || label.length > 180 || /[<>\[\]{}]/.test(label)) return [];
      if (!/[?？]$/.test(label)) label += '?';
      if (!choices.includes(label)) choices.push(label);
      if (choices.length >= 4) break;
    }
    // Only a closing suggestion block may become a control; narrative
    // continuing after the list is never interpreted as an action.
    var remainder = lines.slice(start + 1).filter(function (line) {
      return line.trim() && !/^(?:[-*•]|\d+[.)])\s+/.test(line.trim());
    });
    if (remainder.length) return [];
    return choices.length >= 2 ? choices : [];
  }

  function buildSuggestedReplyButtons(markdown, sessionId) {
    if (!sessionId || !showSuggestedPrompts) return null;
    var options = extractSuggestedReplies(markdown);
    if (!options.length) return null;
    var wrapper = document.createElement('div');
    wrapper.className = 'ember-suggested-replies';
    wrapper.setAttribute('role', 'group');
    wrapper.setAttribute('aria-label', 'Vorgeschlagene Antworten');
    options.forEach(function (label) {
      var button = document.createElement('button');
      button.type = 'button';
      button.className = 'ember-suggested-reply';
      button.textContent = label;
      button.addEventListener('click', function () {
        var ses = activeSession();
        if (!ses || String(ses.id) !== String(sessionId)) return;
        if (state.editingMessage) {
          clearMessageEdit(false);
          updateActivePendingUi();
        }
        setComposerText(label);
        sendMessage(label);
      });
      wrapper.appendChild(button);
    });
    return wrapper;
  }

  // The actual result receipt defines the available actions. Feedback is an
  // authenticated mutation, not a synthetic chat turn or a model instruction.
  function buildTciIndependentActions(text,sessionId,record) {
    if (!sessionId || !String(text || '').trim()) return null;
    var wrapper=document.createElement('div'); wrapper.className='ember-suggested-replies tci-independent-actions';
    wrapper.setAttribute('role','group'); wrapper.setAttribute('aria-label','Eigenständige TCI-Nachricht');
    var meta=record.tci_result_actions || null;
    var title=String(meta && meta.title || String(text).trim().split(/\r?\n/,1)[0].replace(/^#+\s*/,'')).slice(0,200);
    var kind=meta && meta.kind || 'legacy';
    var busy=false, error='';
    function active() { var ses=activeSession(); return ses && String(ses.id)===String(sessionId); }
    function button(label,fn,raw) {
      var b=document.createElement('button'); b.type='button'; b.className='ember-suggested-reply'; b.textContent=label;
      if (raw) b.setAttribute('data-no-translate','');
      b.disabled=busy; b.addEventListener('click',function () { if(active() && !busy) fn(); });
      wrapper.appendChild(b);
    }
    function draft(prefix,raw) {
      if (!inputEl || inputEl.disabled || state.editingMessage) return;
      var translated=window.CoreUIUiLanguage ? window.CoreUIUiLanguage.t(prefix) : prefix;
      setComposerText((inputEl.value?inputEl.value+'\n\n':'')+(raw?prefix:translated+' '+title));
      inputEl.focus();
    }
    function save(value,after) {
      if (!meta || !state.tci || !state.csrfToken) return;
      var tciId=String(state.tci.id); busy=true; error=''; render();
      fetch(API_BASE+'/personal_tci.php',{method:'POST',credentials:'include',cache:'no-store',
        headers:{'Content-Type':'application/json','X-CoreUI-CSRF':state.csrfToken},
        body:JSON.stringify({action:'result_feedback',id:Number(record.id),feedback:value})})
        .then(function(r){return r.json().then(function(d){if(!r.ok || !d.ok || !d.actions || Number(d.message_id)!==Number(record.id) || String(d.tci_id)!==tciId) throw new Error('feedback_failed'); return d;});})
        .then(function(d){
          if (!state.tci || String(state.tci.id)!==tciId) return;
          meta=d.actions; record.tci_result_actions=meta;
          (state.messageCacheBySession[sessionId]||[]).forEach(function(m){if(Number(m.id)===Number(record.id)) m.tci_result_actions=meta;});
          if (!wrapper.isConnected && active()) window.dispatchEvent(new CustomEvent('coreai:tci-result-feedback',{detail:d}));
          if (after && active()) after();
        }).catch(function(){error='Rückmeldung konnte nicht gespeichert werden.';})
        .finally(function(){busy=false;render();});
    }
    function follow(label,prefix) { button(label,function(){
      if (!inputEl || inputEl.disabled || state.editingMessage) return;
      save('interested',function(){draft(prefix);});
    }); }
    function download() {
      var filename=title.replace(/[^\p{L}\p{N}._ -]/gu,'_').slice(0,90).trim() || 'TCI';
      var url=URL.createObjectURL(new Blob([String(text)],{type:'text/markdown;charset=utf-8'}));
      var a=document.createElement('a'); a.href=url; a.download=filename+'.md'; document.body.appendChild(a); a.click(); a.remove(); setTimeout(function(){URL.revokeObjectURL(url);},1000);
    }
    function render() {
      wrapper.replaceChildren();
      if (showSuggestedPrompts) {
        if (kind==='checkin') {
          (Array.isArray(meta.replies)?meta.replies:[]).slice(0,3).forEach(function(reply){button(String(reply),function(){draft(String(reply),true);},true);});
        } else {
          button('Besprechen',function(){draft('Lass uns darüber sprechen:');});
          if (kind==='news') follow('Mehr erfahren','Erzähl mir mehr über:');
          if (kind==='idea') follow('Umsetzen','Lass uns diese Idee umsetzen:');
          if (kind==='task') follow('Weiterverfolgen','Lass uns diesen offenen Schritt weiterverfolgen:');
          if (kind==='research') follow('Vertiefen','Vertiefe dieses Ergebnis:');
        }
      }
      if (meta && kind!=='checkin') {
        if (kind==='news' && meta.feedback!=='interested') button('Mehr davon',function(){save('interested');});
        if (meta.feedback!=='dismissed') button(kind==='idea'?'Verwerfen':'Nicht interessiert',function(){save('dismissed');});
        if (kind==='task' && meta.feedback!=='resolved') button('Erledigt',function(){save('resolved');});
        if (meta.feedback) {
          var note=document.createElement('span'); note.className='msg-feedback-status'; note.setAttribute('role','status');
          note.textContent=({'interested':'Interesse gespeichert.','dismissed':'Nicht erneut vorschlagen.','resolved':'Als erledigt gespeichert.'})[meta.feedback] || '';
          wrapper.appendChild(note); button('Rückmeldung zurücknehmen',function(){save('');});
        }
      }
      if (kind==='research' || kind==='legacy') button('Als Markdown speichern',download);
      if (error || busy) { var status=document.createElement('span'); status.className='msg-feedback-status'; status.setAttribute('role','status'); status.textContent=error || 'Rückmeldung wird gespeichert…'; wrapper.appendChild(status); }
    }
    render();
    return wrapper.childElementCount?wrapper:null;
  }

  // Keep the loaded chat in sync if feedback was given in Feed/Ideas/Goals.
  window.addEventListener('coreai:tci-result-feedback',function(e){
    var d=e.detail, ses=activeSession();
    if (!TCI_MODE || !d || !ses || !state.tci || String(d.tci_id)!==String(state.tci.id)) return;
    var record=(state.messageCacheBySession[String(ses.id)]||[]).find(function(m){return Number(m.id)===Number(d.message_id);});
    if (!record) return;
    record.tci_result_actions=d.actions;
    var row=messagesInner.querySelector('[data-message-id="'+Number(record.id)+'"] .tci-independent-actions');
    if (row) { var changed=buildTciIndependentActions(record.message,String(ses.id),record); if(changed) row.replaceWith(changed); else row.remove(); }
  });

  // Same TCI identity in live, saved and browser work messages.
  // The display name remains account-specific, never hardcoded into HTML.
  function buildTciMessageHeading() {
    var heading = document.createElement('div');
    heading.className = 'msg-name msg-name-tci';
    var role = document.createElement('span');
    role.className = 'msg-core-role';
    role.textContent = 'TCI CORE:';
    var name = document.createElement('span');
    name.className = 'msg-core-persona';
    name.textContent = (state.assistantName || 'Mara').toUpperCase();
    heading.appendChild(role);
    heading.appendChild(name);
    return heading;
  }

  // Mirror the TCI heading for the human side of the conversation.
  // OPERATOR is the chat-side participant label, not an account permission.
  // The display name comes from the existing account/profile, never HTML.
  function buildOperatorMessageHeading(displayName) {
    var heading = document.createElement('div');
    heading.className = 'msg-name msg-name-operator';
    var role = document.createElement('span');
    role.className = 'msg-operator-role';
    role.textContent = 'OPERATOR:';
    var name = document.createElement('span');
    name.className = 'msg-operator-persona';
    name.textContent = String(displayName || state.userDisplayName || state.charName || 'DU').toUpperCase();
    heading.appendChild(role);
    heading.appendChild(name);
    return heading;
  }

  // ── DOM: Nachricht einfügen ──────────────────────────────
  // #374 (0.9.46): whether an earlier reply of this chat (in the page's cache) shows the card of this research. The
  // research service's own completion notice then becomes a line under it instead of a second card (pure on the cache).
  function researchCardShownBefore(record, researchId) {
    var dr = window.CoreAIDeepResearch;
    if (!record || !(Number(record.id) > 0) || !(Number(researchId) > 0) || !dr || !dr.notice) return false;
    var rows = state.messageCacheBySession[String(record.session_id || state.activeSessionId || '')] || [];
    return rows.some(function (row) {
      return isEmberMsg(row) && Number(row.id) < Number(record.id)
        && dr.match(row.message) === Number(researchId) && !dr.notice(row.message);
    });
  }

  function appendMessageEl(role, text, name, thinkingText, attachment, createdAt, record) {
    var row = document.createElement('div');
    row.className = 'msg-row ' + role;
    var messageId = record && Number(record.id) > 0 ? Number(record.id) : 0;
    if (messageId > 0) row.setAttribute('data-message-id', String(messageId));

    if (role === 'system') {
      var bubble = document.createElement('div');
      bubble.className = 'msg-bubble';
      bubble.textContent = text;
      row.appendChild(bubble);
      messagesInner.appendChild(row);
      return row;
    }

    // Avatar
    var avatar = document.createElement('div');
    avatar.className = 'msg-avatar';
    applyMessageAvatar(avatar, role, role === 'user'
      ? (name || state.userDisplayName || state.charName || 'DU')
      : (state.assistantName || 'Mara'));
    row.appendChild(avatar);

    // Content wrapper
    var content = document.createElement('div');
    content.className = 'msg-content';

    if (role === 'ember') {
      thinkingText = safeThinkingText(thinkingText);
      text = safeReplyText(text);
    }
    // 0.6.43: a tool chosen in the + menu ([[bild]], [[websuche]], ...) shows as a chip above
    // the person's bubble; the mark itself is no text of the message.
    var intentChip = null;
    if (role === 'user' && window.CoreAIComposerMenu) {
      var parsedIntent = window.CoreAIComposerMenu.parse(text);
      if (parsedIntent.intent) {
        text = parsedIntent.text.trim();
        intentChip = document.createElement('div');
        intentChip.className = 'msg-intent';
        intentChip.setAttribute('data-tool', parsedIntent.intent.tool);
        intentChip.innerHTML = window.CoreAIComposerMenu.icon(parsedIntent.intent.tool);
        var intentLabel = document.createElement('span');
        intentLabel.textContent = parsedIntent.label;
        intentChip.appendChild(intentLabel);
      }
    }

    // Echte, persistierte Arbeitsereignisse mit sicheren oeffentlichen
    // Fortschrittsnotizen bleiben Teil der Antwort; nur Schrittgruppen sind klappbar.
    var workTimeline = null;
    // 0.5.76: a plain answer without tools, notes, files or errors shows none.
    // 0.9.67: the TCI's chat shows none at all; while it works, small icons stand in the live row instead.
    if (role === 'ember' && !TCI_MODE && record && Array.isArray(record.work_events)
        && record.work_events.length > 0 && window.CoreUIWorkEvents
        && (typeof window.CoreUIWorkEvents.substantive !== 'function'
          || window.CoreUIWorkEvents.substantive(record.work_events))) {
      workTimeline = window.CoreUIWorkEvents.create({events: record.work_events});
    }

    var nameEl = role === 'ember' ? buildTciMessageHeading() : buildOperatorMessageHeading(name);
    content.appendChild(nameEl);
    if (intentChip) content.appendChild(intentChip);
    if (workTimeline) content.appendChild(workTimeline);

    var bubble = document.createElement('div');
    bubble.className = 'msg-bubble msg-markdown';
    // 0.7.38: a Deep Research plan is a card (js/coreui-deep-research.js), not text.
    // #374 (0.9.46): the research service's completion notice is one line where an earlier reply shows the card.
    var deepNotice = role === 'ember' && window.CoreAIDeepResearch && window.CoreAIDeepResearch.notice
      ? window.CoreAIDeepResearch.notice(text) : null;
    var deepLine = deepNotice && researchCardShownBefore(record, deepNotice.id);
    var deepCard = !deepLine && role === 'ember' && window.CoreAIDeepResearch ? window.CoreAIDeepResearch.card(text) : null;
    if (deepLine) {
      bubble.className = 'msg-bubble msg-deep-research';
      bubble.appendChild(window.CoreAIDeepResearch.noticeLine(deepNotice));
    } else if (deepCard) {
      bubble.className = 'msg-bubble msg-deep-research';
      bubble.appendChild(deepCard);
    } else if (window.CoreUIMarkdown && typeof window.CoreUIMarkdown.render === 'function') {
      window.CoreUIMarkdown.render(bubble, text);
    } else {
      bubble.textContent = text;
    }
    var attachments = Array.isArray(attachment) ? attachment : (attachment ? [attachment] : []);
    // Leere Blase unterdruecken, wenn nur Anhaenge gesendet wurden.
    if (text || attachments.length === 0) content.appendChild(bubble);
    // Move generated code out of the public answer into a folded work step.
    if (role === 'ember' && !TCI_MODE && window.CoreUIWorkEvents && window.CoreUIWorkEvents.tuckCode
        && bubble.querySelector('.md-codeblock')) {
      if (!workTimeline) {
        workTimeline = window.CoreUIWorkEvents.create({codeOnly:true});
        if (workTimeline) content.insertBefore(workTimeline,bubble);
      }
      window.CoreUIWorkEvents.tuckCode(workTimeline,bubble);
      if (!bubble.textContent.trim() && bubble.parentNode) bubble.parentNode.removeChild(bubble);
    }
    if (role === 'ember' && !deepCard && messageId > 0 && record && Number(record.reply_to_id) > 0) {
      var suggestionRow = buildSuggestedReplyButtons(text, String(record.session_id || (activeSession() && activeSession().id) || ''));
      if (suggestionRow) content.appendChild(suggestionRow);
    } else if (TCI_MODE && role==='ember' && !deepCard && !deepNotice && messageId>0 && record && !Number(record.reply_to_id)) {
      var independent=buildTciIndependentActions(text,String(record.session_id||(activeSession()&&activeSession().id)||''),record);
      if (independent) content.appendChild(independent);
    }

    // v1.1.1.89: Anhang darstellen. Bilder direkt, alles andere als Karte
    // mit Link auf den authentifizierten Auslieferungs-Endpunkt.
    attachments.slice(0, MAX_MESSAGE_ATTACHMENTS).forEach(function (item) {
      content.appendChild(buildAttachmentEl(item));
    });
    // The image is the result of Mara's work. Her own final prose belongs
    // *after* the confirmed generated image, not above the image card.
    // Ordinary user attachments and non-image messages keep their old order.
    if (role === 'ember' && attachments.some(function (item) {
      return item && item.kind === 'image' && item.generated === true;
    }) && bubble.parentNode === content) {
      content.appendChild(bubble);
      if (suggestionRow) content.appendChild(suggestionRow);
    }

    if (record && record.queued === true) {
      var queuedLabel = document.createElement('div');
      queuedLabel.className = 'msg-queued-label';
      queuedLabel.textContent = 'WARTET AUF DIE LAUFENDE ANTWORT';
      content.appendChild(queuedLabel);
    }

    // 0.8.31: a run that broke off gets a visible way to try it again, right at this answer.
    var retryHint = role === 'ember' ? buildRetryHint(record || null) : null;
    if (retryHint) content.appendChild(retryHint);
    var actions = buildMessageActions(role, text, record || null);
    if (actions) content.appendChild(actions);

    // Zeitstempel
    var timeEl = document.createElement('div');
    timeEl.className = 'msg-time';
    var now = createdAt ? new Date(createdAt) : new Date();
    if (Number.isNaN(now.getTime())) now = new Date();
    timeEl.textContent = now.toLocaleTimeString('de-DE', {hour:'2-digit', minute:'2-digit'})
      + ', ' + now.toLocaleDateString('de-DE', {day:'2-digit', month:'2-digit', year:'2-digit'});
    content.appendChild(timeEl);
    // 0.8.54: the instant of the row, for the line where a new day begins (syncDayDividers).
    row.setAttribute('data-time', now.toISOString());

    row.appendChild(content);
    messagesInner.appendChild(row);
    return row;
  }

  function clearMessageEdit(restoreFocus) {
    if (state.editingMessage && window.CoreAIComposerMenu) window.CoreAIComposerMenu.clear();
    state.editingMessage = null;
    updateComposerEmpty();
    if (composerEditState) composerEditState.hidden = true;
    if (composerEditLabel) composerEditLabel.textContent = 'NACHRICHT BEARBEITEN';
    if (restoreFocus && inputEl) inputEl.focus();
  }

  function beginMessageEdit(record, text) {
    var ses = activeSession();
    if (!record || !ses || Number(record.id) <= 0) return;
    if (state.pendingBySession[ses.id]) {
      generationActionError('generation_busy');
      return;
    }
    state.editingMessage = {
      session_id: String(ses.id),
      message_id: Number(record.id),
      original_text: String(text || '')
    };
    updateComposerEmpty();
    if (composerEditState) composerEditState.hidden = false;
    if (composerEditLabel) composerEditLabel.textContent = 'NACHRICHT #' + String(record.id) + ' BEARBEITEN';
    updateActivePendingUi();
    if (!inputEl) return;
    // 0.6.43: the tool chosen for this message comes back as the chip in the input field.
    if (window.CoreAIComposerMenu) text = window.CoreAIComposerMenu.loadFrom(String(record.message || ''), text);
    setComposerText(text);
    inputEl.focus();
    inputEl.setSelectionRange(inputEl.value.length, inputEl.value.length);
  }

  function removeQueuedTurn(sessionId, queueId) {
    var key = String(sessionId || '');
    state.queuedTurnsBySession[key] = (state.queuedTurnsBySession[key] || []).filter(function (turn) {
      return String(turn.id) !== String(queueId);
    });
    var ses = sessionById(key);
    if (ses && isActiveSession(key)) renderHistory(ses);
  }

  function selectResponseVariant(record, delta) {
    var ses = activeSession();
    var variants = record && Array.isArray(record._variantGroup) ? record._variantGroup : [];
    if (!ses || variants.length < 2) return;
    var current = variants.findIndex(function (variant) {
      return Number(variant.id) === Number(record.id);
    });
    if (current < 0) current = variants.length - 1;
    var next = Math.max(0, Math.min(variants.length - 1, current + delta));
    if (next === current) return;
    variantSelectionForSession(ses.id)[String(Number(record.reply_to_id) || 0)] = Number(variants[next].id) || 0;
    renderHistory(ses);
    var row = messagesInner.querySelector('[data-message-id="' + String(Number(variants[next].id) || 0) + '"]');
    if (row) row.scrollIntoView({ block: 'nearest' });
  }

  function actionIconPath(name) {
    var paths = {
      copy: 'M8 8h11v13H8z M5 3h11v3H6v11H3V3z',
      edit: 'M4 17.2V21h3.8L19 9.8 14.2 5 3 16.2z M20.7 7.1c.4-.4.4-1 0-1.4l-2.4-2.4a1 1 0 0 0-1.4 0L15 5.2 19.8 10z',
      // Filled thumb silhouettes preserve the original 15px action sizing.
      up: 'M1 21h4V9H1v12z M23 10c0-1.1-.9-2-2-2h-6.31l.95-4.57.03-.32c0-.41-.17-.79-.44-1.06L14.17 1 7.59 7.59C7.22 7.95 7 8.45 7 9v10c0 1.1.9 2 2 2h9c.83 0 1.54-.5 1.84-1.22l3.02-7.05c.09-.23.14-.47.14-.73v-2z',
      down: 'M1 3h4v12H1V3zm22 8c0 1.1-.9 2-2 2h-6.31l.95 4.57.03.32c0 .41-.17.79-.44 1.06L14.17 23l-6.58-6.59C7.22 16.05 7 15.55 7 15V5c0-1.1.9-2 2-2h9c.83 0 1.54.5 1.84 1.22l3.02 7.05c.09.23.14.47.14.73v-2z',
      retry: 'M18.4 5.6A9 9 0 1 0 21 12h-2.4a6.6 6.6 0 1 1-1.9-4.6L13 11h8V3z',
      more: 'M11 3h2v2h-2z M11 8h2v13h-2z',
      continue: 'M7 4l11 8L7 20z',
      previous: 'M15.5 5 8.5 12l7 7',
      next: 'M8.5 5l7 7-7 7',
      cancel: 'M5 5l14 14M19 5 5 19',
      // 0.7.74 (P09 C): three points on two lines, a branch.
      branch: 'M6 2.5a2.5 2.5 0 1 1 0 5 2.5 2.5 0 0 1 0-5z M6 16.5a2.5 2.5 0 1 1 0 5 2.5 2.5 0 0 1 0-5z M18 4.5a2.5 2.5 0 1 1 0 5 2.5 2.5 0 0 1 0-5z M5 7h2v10H5z M17 9h2v1c0 3.3-2.7 5-6 5H9.5c-1.4 0-2.5.6-2.5 1.5H5c0-2.2 2-3.5 4.5-3.5H13c2.2 0 4-1 4-3z'
    };
    return paths[name] || paths.more;
  }

  function createActionButton(icon, label) {
    var button = document.createElement('button');
    button.type = 'button';
    button.className = 'msg-action';
    button.title = label;
    button.setAttribute('aria-label', label);
    var svg = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
    svg.setAttribute('viewBox', '0 0 24 24');
    svg.setAttribute('aria-hidden', 'true');
    var path = document.createElementNS('http://www.w3.org/2000/svg', 'path');
    path.setAttribute('d', actionIconPath(icon));
    svg.appendChild(path);
    button.appendChild(svg);
    return button;
  }

  function copyMessageText(button, text) {
    var copier = window.CoreUIMarkdown && window.CoreUIMarkdown.copyText;
    var promise;
    if (typeof copier === 'function') promise = copier(String(text || ''), document);
    else if (navigator.clipboard && navigator.clipboard.writeText) promise = navigator.clipboard.writeText(String(text || ''));
    else promise = Promise.reject(new Error('copy_unavailable'));
    button.disabled = true;
    promise.then(function () {
      button.classList.add('success');
      button.setAttribute('aria-label', 'Kopiert');
    }).catch(function () {
      button.classList.add('error');
      button.setAttribute('aria-label', 'Kopieren fehlgeschlagen');
    }).finally(function () {
      setTimeout(function () {
        button.disabled = false;
        button.classList.remove('success', 'error');
        button.setAttribute('aria-label', 'Nachricht kopieren');
      }, 1300);
    });
  }

  function postConsoleAction(payload) {
    return fetch(API_BASE + '/console_actions.php', {
      method: 'POST',
      credentials: 'include',
      headers: {
        'Content-Type': 'application/json',
        'X-CoreUI-CSRF': state.csrfToken
      },
      body: JSON.stringify(payload || {})
    }).then(function (response) {
      return response.json().then(function (data) {
        if (!response.ok || !data || !data.ok) throw new Error((data && data.error) || 'console_action_failed');
        return data;
      });
    });
  }

  function toggleMessageFeedback(record, value, button, otherButton) {
    var ses = activeSession();
    if (!record || !ses || Number(record.id) <= 0 || !state.characterId) return;
    button.disabled = true;
    if (otherButton) otherButton.disabled = true;
    postConsoleAction({
      action: 'feedback',
      session_id: String(ses.id),
      message_id: Number(record.id),
      value: value,
      character_id: state.characterId
    }).then(function (data) {
      record.feedback = data.feedback || null;
      button.classList.toggle('active', record.feedback === value);
      button.setAttribute('aria-pressed', record.feedback === value ? 'true' : 'false');
      if (otherButton) {
        var otherActive = !!record.feedback && record.feedback !== value;
        otherButton.classList.toggle('active', otherActive);
        otherButton.setAttribute('aria-pressed', otherActive ? 'true' : 'false');
      }
      // The vote is already saved. React separately to avoid a long-running
      // model call holding the button or its green/red state hostage.
      var eventId = Number(data.event_id) || 0;
      if (eventId > 0) {
        var notice = document.createElement('span');
        notice.className = 'msg-feedback-status';
        notice.setAttribute('role', 'status');
        notice.textContent = (state.assistantName || 'Mara') + ' reagiert…';
        var noticeStays = false;
        var actions = button.closest('.msg-actions');
        if (actions) actions.appendChild(notice);
        postConsoleAction({
          action: 'feedback_reply',
          session_id: String(ses.id),
          event_id: eventId,
          character_id: state.characterId
        }).then(function (outcome) {
          if (outcome.status === 'done' && isActiveSession(ses.id)) {
            return loadChatHistory(ses).then(function () { scrollToBottom(); });
          }
          if (outcome.status === 'failed') {
            noticeStays = true;
            notice.textContent = 'Reaktion nicht moeglich. Bewertung bleibt gespeichert. Erneut tippen zum Wiederholen.';
            return;
          }
          notice.remove();
        }).catch(function () {
          noticeStays = true;
          notice.textContent = 'Mara konnte noch nicht reagieren. Deine Bewertung ist gespeichert.';
        }).finally(function () {
          // 0.8.82: decided by what happened, not by the words, which may be shown in another language.
          if (!noticeStays) notice.remove();
        });
      }
    }).catch(function (error) {
      button.classList.add('error');
      setTimeout(function () { button.classList.remove('error'); }, 1200);
      generationActionError(error && error.message ? error.message : 'console_action_failed');
    }).finally(function () {
      button.disabled = false;
      if (otherButton) otherButton.disabled = false;
    });
  }

  function generationActionError(error) {
    var map = {
      generation_busy: 'Eine Antwort wird bereits erzeugt.',
      session_busy: 'Die Sitzung fuehrt gerade ein Werkzeug aus.',
      message_actions_migration_required: 'Migration 008 fehlt. Bitte Preflight ausfuehren.',
      message_editing_migration_required: 'Migration 009 fehlt. Bitte Preflight ausfuehren.',
      message_unchanged: 'Der Text wurde nicht veraendert.',
      invalid_message: 'Die bearbeitete Nachricht ist leer oder zu lang.',
      too_short: 'Die bearbeitete Nachricht ist zu kurz.',
      source_turn_missing: 'Der zugehoerige Benutzer-Turn fehlt.',
      source_response_missing: 'Die Quellantwort ist nicht mehr verfuegbar.',
      generation_request_expired: 'Die Nachrichtenaktion ist abgelaufen. Bitte erneut starten.',
      expired: 'Die Nachrichtenaktion ist abgelaufen. Bitte erneut starten.',
      generation_status_failed: 'Der Status der Nachrichtenaktion konnte nicht geprüft werden.',
      browse_failed: 'Die Browser-Recherche ist fehlgeschlagen.',
      browse_result_missing: 'Die Browser-Recherche lieferte keine Antwort.',
      session_not_found: 'Die Sitzung ist nicht mehr aktiv.',
      csrf_failed: 'Die Sitzung wurde erneuert. Bitte Seite neu laden.',
      guest_limit_reached: 'Deine Gast-Nachrichten sind aufgebraucht. Mit einem eigenen Konto geht es weiter.',
      guest_network_limit: 'Die Gast-Nachrichten für dein Netzwerk sind für heute aufgebraucht. Mit einem eigenen Konto geht es weiter.',
      guest_daily_limit: 'Der Gast-Zugang ist für heute ausgelastet. Mit einem eigenen Konto geht es weiter.',
      daily_message_limit: 'Dein Tageslimit an Nachrichten ist erreicht. Es setzt sich 24 Stunden nach der ersten Nachricht zurück.'
    };
    if (/^guest_(?:limit_reached|network_limit|daily_limit)$/.test(String(error || ''))) guestLimitReached();
    appendMessageEl('system', '\u26a0 ' + (map[error] || 'Nachrichtenaktion fehlgeschlagen.'));
    scrollToBottom();
  }

  // 0.7.74 (P09 C): branch the chat off at Mara's reply. The server copies the messages up to
  // this reply into a new chat; the new chat opens, the original one is not changed.
  function branchError(error) {
    var map = {
      session_busy: 'Abzweigen geht, sobald die laufende Antwort fertig ist.',
      generation_busy: 'Abzweigen geht, sobald die laufende Antwort fertig ist.',
      session_limit_reached: 'Es gibt schon 100 aktive Chats. Archiviere einen, dann geht das Abzweigen.',
      branch_too_long: 'Dieser Chat ist zu lang zum Abzweigen.',
      branch_needs_reply: 'Abzweigen geht nur an einer Antwort von ' + (state.assistantName || 'Mara') + '.',
      message_not_found: 'Diese Antwort ist nicht mehr verfügbar.',
      session_not_found: 'Die Sitzung ist nicht mehr aktiv.',
      branch_migration_required: 'Migration 046 fehlt. Bitte Preflight ausfuehren.',
      csrf_failed: 'Die Sitzung wurde erneuert. Bitte Seite neu laden.'
    };
    appendMessageEl('system', '\u26a0 ' + (map[error] || 'Abzweigen fehlgeschlagen.'));
    scrollToBottom();
  }

  function branchFromReply(record, button) {
    var ses = activeSession();
    if (!record || !ses || Number(record.id) <= 0 || button.disabled) return;
    button.disabled = true;
    postConsoleAction({ action: 'branch', session_id: String(ses.id), message_id: Number(record.id) })
      .then(function (data) {
        var branch = data && data.session;
        if (!branch || !branch.id) throw new Error('branch_failed');
        state.sessions = [branch].concat(state.sessions.filter(function (s) { return String(s.id) !== String(branch.id); }));
        if (window.CoreAIProjects && typeof window.CoreAIProjects.refresh === 'function') {
          window.CoreAIProjects.refresh().catch(function () {});
        }
        return selectSession(branch.id);
      })
      .catch(function (error) {
        branchError(error && error.message ? error.message : 'branch_failed');
      })
      .finally(function () { button.disabled = false; });
  }

  // The line after the branch point: where this chat came from.
  function placeBranchLine(ses) {
    Array.prototype.slice.call(messagesInner.querySelectorAll(':scope > .chat-branch-line'))
      .forEach(function (node) { messagesInner.removeChild(node); });
    var info = ses && state.branchBySession[String(ses.id)];
    var point = Number(info && info.point_id) || 0;
    if (point <= 0) return;
    var row = messagesInner.querySelector('[data-message-id="' + String(point) + '"]');
    if (!row) return;
    while (row.parentNode && row.parentNode !== messagesInner) row = row.parentNode;
    if (row.parentNode !== messagesInner) return;
    var line = document.createElement('div');
    line.className = 'chat-branch-line';
    line.setAttribute('role', 'note');
    var text = document.createElement('span');
    text.className = 'chat-branch-line-text';
    var title = String(info.source_title || '');
    if (info.source_state === 'active' && title) text.textContent = 'Abgezweigt von \u201e' + title + '\u201c';
    else if (info.source_state === 'archived' && title) text.textContent = 'Abgezweigt von \u201e' + title + '\u201c (archiviert)';
    else text.textContent = 'Abgezweigt von einem Chat, der nicht mehr verfügbar ist';
    line.appendChild(text);
    var sourceId = String(info.source_id || '');
    if (info.source_state === 'active' && sourceId && sessionById(sourceId)) {
      var open = document.createElement('button');
      open.type = 'button';
      open.className = 'chat-branch-line-open';
      open.textContent = 'Ursprungschat öffnen';
      open.addEventListener('click', function () { selectSession(sourceId); });
      line.appendChild(open);
    }
    messagesInner.insertBefore(line, row.nextSibling);
  }

  function startGenerationAction(record, mode, button) {
    var ses = activeSession();
    if (!record || !ses || Number(record.id) <= 0 || Number(record.reply_to_id) <= 0) return;
    if (state.pendingBySession[ses.id]) {
      generationActionError('generation_busy');
      return;
    }
    button.disabled = true;
    postConsoleAction({
      action: 'prepare_generation',
      mode: mode,
      session_id: String(ses.id),
      source_response_id: Number(record.id),
      character_id: state.characterId
    }).then(function (data) {
      var request = data.request || {};
      if (!request.id) throw new Error('generation_request_missing');
      guestTurnCounted();
      state.pendingBySession[ses.id] = Number(request.trigger_message_id) || true;
      // The person may have opened another chat meanwhile: its view stays as it is.
      if (isActiveSession(ses.id)) {
        updateActivePendingUi();
        setStatus('waiting', (state.assistantName || 'Mara').toUpperCase() + (mode === 'continue' ? ' SETZT FORT\u2026' : ' ERZEUGT ALTERNATIVE\u2026'));
        showTypingIndicator(true);
      }
      openStreamForReply(ses, Number(request.trigger_message_id) || 0, request);
    }).catch(function (error) {
      generationActionError(error && error.message ? error.message : 'console_action_failed');
    }).finally(function () {
      button.disabled = false;
    });
  }

  // Timings are taken from server-observed events, never from a client-only
  // stopwatch. A saved event survives chat switches and browser reloads.
  function validDurationMs(value) {
    if (value === null || value === undefined || value === '') return null;
    var ms = Number(value);
    return Number.isFinite(ms) && ms > 0 && ms <= 100000000 ? Math.round(ms) : null;
  }

  function formatResponseDuration(ms) {
    var seconds = Number(ms) / 1000;
    var number = function (n) {
      return n.toLocaleString('de-DE', {minimumFractionDigits:1,maximumFractionDigits:1});
    };
    if (seconds < 60) return number(seconds) + ' s';
    var minutes = Math.floor(seconds / 60);
    return minutes + ' min ' + number(seconds - minutes * 60) + ' s';
  }

  function responseTimings(record) {
    var totalMs = validDurationMs(record && record.elapsed_ms);
    var totalLabel = 'GESAMTDAUER';
    var modelMs = 0;
    var hasModel = false;
    var events = record && Array.isArray(record.work_events) ? record.work_events : [];
    events.forEach(function (event) {
      var meta = event && event.meta && typeof event.meta === 'object' ? event.meta : {};
      if (event && event.kind === 'run' && event.state === 'success'
          && event.title === 'Antwort gespeichert') {
        var recorded = validDurationMs(meta.elapsed_ms);
        if (recorded !== null) totalMs = recorded;
      }
      if (event && event.kind === 'model' && event.state === 'success'
          && event.title === 'Modellstream empfangen') {
        var measured = validDurationMs(meta.duration_ms);
        if (measured !== null) {
          hasModel = true;
          modelMs += measured;
        }
      }
    });
    if (totalMs === null) {
      var agentDuration = validDurationMs(record && record.agent_run
        && record.agent_run.duration_ms);
      if (agentDuration !== null) {
        totalMs = agentDuration;
        totalLabel = 'AGENTENLAUFZEIT';
      }
    }
    return {
      total_ms:totalMs,total_label:totalLabel,
      model_ms:hasModel ? modelMs : null
    };
  }

  function buildMessageDetails(record) {
    var details = document.createElement('div');
    details.className = 'msg-action-details';
    details.hidden = true;
    var mode = record && record.generation && record.generation.mode;
    var modeLabel = mode === 'regenerate' ? 'ALTERNATIVE ANTWORT'
      : (mode === 'edit' ? 'NACH BEARBEITUNG NEU ERZEUGT'
      : (mode === 'continue' ? 'FORTSETZUNG' : 'NORMALE ANTWORT'));
    var timings = responseTimings(record);
    var values = [['TYP', modeLabel]];
    var agentRun = record && record.agent_run && typeof record.agent_run === 'object' ? record.agent_run : null;
    var task = agentRun && agentRun.task;
    var states = {
      queued:'Eingereiht', running:'In Bearbeitung',
      waiting_tool:'Wartet auf Werkzeug', completed:'Abgeschlossen',
      interrupted:'Unterbrochen', blocked:'Blockiert',
      failed:'Fehlgeschlagen', cancelled:'Abgebrochen'
    };
    // #374 (0.9.26): every answer with a run says how the run ended, also without a task journal (an
    // ordinary chat), and why when it did not finish: the run's error code, else the task's.
    var hasTask = !!(task && typeof task === 'object');
    var endStatus = String(hasTask ? task.status || '' : agentRun ? agentRun.status || '' : '');
    if (Object.prototype.hasOwnProperty.call(states,endStatus)) {
      values.push(['AUFTRAG',states[endStatus]]);
      var reason = runEndReason(agentRun && agentRun.error_code)
        || (hasTask ? runEndReason(task.error_code) : '');
      if (endStatus !== 'completed' && reason) values.push(['GRUND',reason]);
    }
    if (hasTask) {
      var checkpoint = Number(task.checkpoint_version);
      var verifiedStep = Number(task.last_verified_step);
      if (Number.isSafeInteger(checkpoint) && checkpoint > 0) {
        values.push(['CHECKPOINT','#' + String(checkpoint)]);
      }
      if (Number.isSafeInteger(verifiedStep) && verifiedStep > 0) {
        values.push(['BESTAETIGTER SCHRITT','#' + String(verifiedStep)]);
      }
    }
    if (timings.total_ms !== null) {
      values.push([timings.total_label, formatResponseDuration(timings.total_ms)]);
    }
    if (timings.model_ms !== null) {
      values.push(['CORE-ZEIT', formatResponseDuration(timings.model_ms)]);
    }
    values.push(
      ['NACHRICHT', '#' + String(Number(record && record.id) || 0)],
      ['TURN', '#' + String(Number(record && record.reply_to_id) || 0)]
    );
    values.forEach(function (entry) {
      var line = document.createElement('span');
      var key = document.createElement('b');
      key.textContent = entry[0] + ': ';
      line.appendChild(key);
      line.appendChild(document.createTextNode(entry[1]));
      details.appendChild(line);
    });
    return details;
  }

  // #374 (0.9.26): the reasons a run ends without finishing, as its error code names them (api/console_agent_runs.php,
  // api/core_call_outcome.php, api/console_task_jobs.php). An unknown code shows no reason rather than a code.
  var RUN_END_REASONS = {
    worker_lost:'Der Serverprozess der Antwort ging verloren',
    worker_exit:'Der Serverprozess endete vor dem Abschluss',
    unconfirmed_restart:'Der Serverprozess endete vor dem Abschluss',
    background_exception:'Fehler bei der Verarbeitung auf dem Server',
    request_interrupted:'Fehler bei der Verarbeitung auf dem Server',
    never_started:'Nicht gestartet',
    task_incomplete:'Die Aufgabe ist nicht vollständig erledigt',
    empty_response:'Keine auswertbare Antwort des Cores',
    model_queue_timeout:'Die Warteschlange des Cores blieb belegt',
    provider_credentials_missing:'Der Schlüssel des externen Adapters fehlt',
    provider_rate_limited:'Anfragelimit des Anbieters erreicht (HTTP 429)',
    provider_auth_refused:'Der Anbieter hat den Schlüssel abgelehnt',
    provider_context_exceeded:'Kontextfenster des Anbieters überschritten',
    provider_http_error:'HTTP-Fehler des Anbieters',
    provider_error:'Fehlermeldung des Anbieters',
    core_timeout:'Der Core hat nicht rechtzeitig geantwortet',
    transport_error:'Keine Verbindung zum Core',
    output_incomplete:'Die Antwort kam nicht vollständig an',
    output_filtered:'Ein Inhaltsfilter hat die Antwort zurückgehalten',
    output_limit_reached:'Die Ausgabegrenze war erreicht',
    reasoning_only:'Nur Denkstatus, kein Antworttext',
    empty_output:'Leere Antwort',
    browse_failed:'Die Browser-Aufgabe ist fehlgeschlagen',
    browse_result_missing:'Das Ergebnis der Browser-Aufgabe fehlt',
    async_source_missing:'Die Frage des Auftrags ist nicht mehr vorhanden',
    async_obligations_open:'Offene Prüfungen nach dem Werkzeugergebnis',
    // #374 (0.9.45): the research is verified, the answer to the request follows (api/console_task_jobs.php).
    async_research_continue:'Die Recherche ist fertig, die Antwort auf die Anfrage steht noch aus',
    async_worker_failed:'Die Hintergrundaufgabe ist fehlgeschlagen',
    async_cancelled:'Die Hintergrundaufgabe wurde abgebrochen',
    async_artifact_missing:'Das Ergebnis der Hintergrundaufgabe fehlt',
    async_citations_missing:'Die Quellen der Recherche fehlen',
    async_read_evidence_missing:'Die gelesenen Seiten sind nicht belegt',
    async_outcome_unknown:'Das Ergebnis der Hintergrundaufgabe ist unklar',
    // #374 (0.9.28): a plan that stayed a draft, a build without every requested file (api/console_native_tools.php).
    plan_incomplete:'Der Projektplan ist noch nicht vollständig',
    build_incomplete:'Der Projektbau hat nicht alle Dateien vollständig geliefert'
  };
  function runEndReason(code) {
    var key = String(code || '');
    return Object.prototype.hasOwnProperty.call(RUN_END_REASONS, key) ? RUN_END_REASONS[key] : '';
  }

  // 0.8.31: did this answer's run end without a confirmed finish? Run and task status from the
  // server, or a run error in its saved work timeline (also a tool reply that stayed unreadable).
  var RETRY_STATES = ['interrupted', 'failed'];
  function runNeedsRetry(record) {
    var run = record && record.agent_run;
    if (run && (RETRY_STATES.indexOf(String(run.status || '')) >= 0
        || (run.task && RETRY_STATES.indexOf(String(run.task.status || '')) >= 0))) return true;
    var events = record && Array.isArray(record.work_events) ? record.work_events : [];
    return events.some(function (event) {
      return !!event && ((event.kind === 'run' && event.state === 'error')
        || event.title === 'Korrektur nicht lesbar');
    });
  }

  function buildRetryHint(record) {
    if (!record || Number(record.id) <= 0 || Number(record.reply_to_id) <= 0 || !runNeedsRetry(record)) return null;
    var hint = document.createElement('div');
    hint.className = 'msg-retry-hint';
    var note = document.createElement('span');
    note.textContent = 'Dieser Lauf ist nicht abgeschlossen.';
    var button = document.createElement('button');
    button.type = 'button';
    button.className = 'msg-retry-btn';
    button.textContent = '↻ Erneut versuchen';
    button.setAttribute('aria-label', 'Lauf erneut versuchen');
    button.addEventListener('click', function () { startGenerationAction(record, 'regenerate', button); });
    hint.appendChild(note);
    hint.appendChild(button);
    return hint;
  }

  function buildMessageActions(role, text, record) {
    if (role !== 'user' && role !== 'ember') return null;
    var actions = document.createElement('div');
    actions.className = 'msg-actions';
    actions.setAttribute('role', 'toolbar');
    actions.setAttribute('aria-label', role === 'ember' ? 'Aktionen fuer ' + (state.assistantName || 'Mara') + '-Antwort' : 'Aktionen fuer Benutzernachricht');

    var copy = createActionButton('copy', 'Nachricht kopieren');
    copy.addEventListener('click', function () { copyMessageText(copy, text); });
    actions.appendChild(copy);

    if (role === 'user') {
      if (record && record.queued === true) {
        var cancelQueued = createActionButton('cancel', 'Vorgemerkte Nachricht entfernen');
        cancelQueued.addEventListener('click', function () {
          removeQueuedTurn(record.session_id, record.queue_id);
        });
        actions.appendChild(cancelQueued);
      } else if (record && Number(record.id) > 0) {
        var edit = createActionButton('edit', 'Diese Nachricht bearbeiten');
        edit.addEventListener('click', function () { beginMessageEdit(record, text); });
        actions.appendChild(edit);
      }
      return actions;
    }

    var messageId = Number(record && record.id) || 0;
    var turnId = Number(record && record.reply_to_id) || 0;
    if (messageId <= 0 || turnId <= 0) return actions;

    // 0.6.1: read aloud with Mara's voice (signed-in accounts, own answers).
    if (window.CoreAIVoiceRead) {
      var speak = window.CoreAIVoiceRead.button(record, state.activeSessionId);
      if (speak) actions.appendChild(speak);
    }

    var up = createActionButton('up', 'Antwort hilfreich');
    var down = createActionButton('down', 'Antwort nicht hilfreich');
    up.classList.add('is-feedback-up');
    down.classList.add('is-feedback-down');
    up.classList.toggle('active', record && record.feedback === 'up');
    down.classList.toggle('active', record && record.feedback === 'down');
    up.setAttribute('aria-pressed', record && record.feedback === 'up' ? 'true' : 'false');
    down.setAttribute('aria-pressed', record && record.feedback === 'down' ? 'true' : 'false');
    up.addEventListener('click', function () { toggleMessageFeedback(record, 'up', up, down); });
    down.addEventListener('click', function () { toggleMessageFeedback(record, 'down', down, up); });
    actions.appendChild(up);
    actions.appendChild(down);

    var regenerate = createActionButton('retry', 'Alternative Antwort erzeugen');
    if (runNeedsRetry(record)) regenerate.classList.add('is-retry-suggested');
    regenerate.addEventListener('click', function () { startGenerationAction(record, 'regenerate', regenerate); });
    actions.appendChild(regenerate);

    var continueButton = createActionButton('continue', 'Unvollstaendige Antwort fortsetzen');
    continueButton.addEventListener('click', function () { startGenerationAction(record, 'continue', continueButton); });
    actions.appendChild(continueButton);

    // 0.7.74 (P09 C): a new chat that goes on from this reply; this chat stays as it is.
    if (!TCI_MODE) {
      var branchButton = createActionButton('branch', 'In neuem Chat abzweigen');
      branchButton.classList.add('is-branch');
      branchButton.addEventListener('click', function () { branchFromReply(record, branchButton); });
      actions.appendChild(branchButton);
    }

    var variants = record && Array.isArray(record._variantGroup) ? record._variantGroup : [];
    if (variants.length > 1) {
      var variantIndex = Number(record._variantIndex);
      if (!Number.isFinite(variantIndex) || variantIndex < 0) variantIndex = variants.length - 1;
      var variantNav = document.createElement('span');
      variantNav.className = 'msg-variant-nav';
      var previousVariant = createActionButton('previous', 'Vorherige Antwortvariante');
      var nextVariant = createActionButton('next', 'Naechste Antwortvariante');
      previousVariant.disabled = variantIndex <= 0;
      nextVariant.disabled = variantIndex >= variants.length - 1;
      previousVariant.addEventListener('click', function () { selectResponseVariant(record, -1); });
      nextVariant.addEventListener('click', function () { selectResponseVariant(record, 1); });
      var variantCount = document.createElement('span');
      variantCount.className = 'msg-variant-count';
      variantCount.textContent = String(variantIndex + 1) + ' / ' + String(variants.length);
      variantNav.appendChild(previousVariant);
      variantNav.appendChild(variantCount);
      variantNav.appendChild(nextVariant);
      actions.appendChild(variantNav);
    }

    var details = buildMessageDetails(record);
    var info = createActionButton('more', 'Antwortdetails anzeigen');
    info.setAttribute('aria-expanded', 'false');
    info.addEventListener('click', function () {
      details.hidden = !details.hidden;
      info.classList.toggle('active', !details.hidden);
      info.setAttribute('aria-expanded', details.hidden ? 'false' : 'true');
    });
    actions.appendChild(info);
    actions.appendChild(details);
    return actions;
  }

  // Anhang-Element bauen (v1.1.1.89)
  function buildAttachmentEl(att) {
    var kind = att.kind || 'document';
    var url  = att.url || (att.uuid ? (API_BASE + '/console_media.php?uuid=' + encodeURIComponent(att.uuid)) : '');

    if (kind === 'image' && att.generated === true && url) {
      // 0.6.39 (P20.5): an image Mara made. Tapping opens it in full size; it can be saved.
      var figure = document.createElement('figure');
      figure.className = 'msg-generated';
      var open = document.createElement('a');
      open.className = 'msg-image-link';
      open.href = url;
      open.target = '_blank';
      open.rel = 'noopener';
      open.setAttribute('aria-label', 'Bild in voller Größe öffnen');
      var picture = document.createElement('img');
      picture.className = 'msg-image';
      picture.src = url;
      picture.alt = 'Bild von TCI: ' + (state.assistantName || 'Mara');
      picture.loading = 'lazy';
      picture.decoding = 'async';
      picture.setAttribute('data-file-name', att.name || ((state.assistantName || 'Mara') + '-Bild.png'));
      picture.setAttribute('data-file-size', String(att.size || 0));
      picture.setAttribute('data-file-mime', att.mime || 'image/png');
      open.appendChild(picture);
      figure.appendChild(open);
      var caption = document.createElement('figcaption');
      caption.className = 'msg-generated-caption';
      // The studio's mark sits in the image itself (api/image_gen.php); the line offers the download.
      var save = document.createElement('a');
      save.href = url;
      save.setAttribute('download', att.name || ((state.assistantName || 'Mara') + '-Bild.png'));
      save.textContent = 'Herunterladen';
      caption.appendChild(save);
      figure.appendChild(caption);
      return figure;
    }

    if (kind === 'image' && (att.image_url || url)) {
      var img = document.createElement('img');
      img.className = 'msg-image';
      img.src = att.image_url || url;
      img.alt = att.name || 'Bild';
      img.loading = 'lazy';
      img.decoding = 'async';
      img.tabIndex = 0;
      img.setAttribute('role', 'button');
      img.setAttribute('aria-label', (att.name || 'Bild') + ' vergrößern');
      img.setAttribute('data-file-name', att.name || 'CoreAI-Bild.png');
      img.setAttribute('data-file-size', String(att.size || 0));
      img.setAttribute('data-file-mime', att.mime || '');
      return img;
    }

    if (kind === 'video') {
      var vid = document.createElement('video');
      vid.className = 'msg-image msg-video';
      vid.src = url;
      vid.controls = true;
      vid.preload = 'metadata';
      // 0.6.35 (P20.2): the transcript of its sound track shows under it (coreui-voice-input.js).
      if (att.uuid) vid.setAttribute('data-uuid', String(att.uuid));
      return vid;
    }

    if (kind === 'audio') {
      var aud = document.createElement('audio');
      aud.className = 'msg-image msg-audio';
      aud.src = url;
      aud.controls = true;
      aud.preload = 'metadata';
      // 0.6.17: js/coreui-voice-input.js shows the transcript under it.
      if (att.uuid) aud.setAttribute('data-uuid', String(att.uuid));
      if (/^Sprachnachricht-/.test(String(att.name || ''))) aud.setAttribute('data-voice', '1');
      return aud;
    }

    var a = document.createElement('a');
    a.className = 'msg-file';
    a.href = url;
    a.target = '_blank';
    a.rel = 'noopener';

    var ic = document.createElement('span');
    ic.className = 'msg-file-icon';
    ic.textContent = KIND_ICON[kind] || '\uD83D\uDCCE';
    a.appendChild(ic);

    var meta = document.createElement('div');
    meta.className = 'msg-file-meta';
    var nm = document.createElement('span');
    nm.className = 'msg-file-name';
    nm.textContent = att.name || 'Datei';
    var sb = document.createElement('span');
    sb.className = 'msg-file-sub';
    sb.textContent = formatBytes(att.size) + (att.mime ? (' \u00b7 ' + att.mime) : '');
    meta.appendChild(nm);
    meta.appendChild(sb);
    a.appendChild(meta);
    return a;
  }

  // Aufklappbares, sicheres Denkstatus-Panel bauen
  function buildThinkingPanel(thinkingText) {
    var panel = document.createElement('div');
    panel.className = 'thinking-panel';

    var toggle = document.createElement('button');
    var startsOpen = uiPreferences.thinkingExpanded === true;
    toggle.className = 'thinking-toggle' + (startsOpen ? ' open' : '');
    toggle.setAttribute('aria-expanded', startsOpen ? 'true' : 'false');

    var icon = document.createElement('span');
    icon.className = 'thinking-toggle-icon';
    icon.textContent = '▶';

    var label = document.createElement('span');
    label.textContent = 'DENKSTATUS';

    toggle.appendChild(icon);
    toggle.appendChild(label);

    var body = document.createElement('div');
    body.className = 'thinking-body' + (startsOpen ? ' open' : '');
    body.textContent = thinkingText;

    toggle.addEventListener('click', function() {
      var isOpen = body.classList.contains('open');
      if (isOpen) {
        body.classList.remove('open');
        toggle.classList.remove('open');
        toggle.setAttribute('aria-expanded', 'false');
        icon.textContent = '▶';
      } else {
        body.classList.add('open');
        toggle.classList.add('open');
        toggle.setAttribute('aria-expanded', 'true');
        icon.textContent = '▶';
        scrollToBottom();
      }
    });

    panel.appendChild(toggle);
    panel.appendChild(body);
    return panel;
  }

  // A live timeline belongs to the SAME assistant message as the typing state.
  // It is replaced by the persisted response row, never kept as a second row.
  function showThinkingRunning(forceFollow) {
    if (state.typingEl) return;
    var row = document.createElement('div');
    row.className = 'msg-row ember';
    var avatar = document.createElement('div');
    avatar.className = 'msg-avatar';
    applyMessageAvatar(avatar, 'ember', state.assistantName || 'Mara');
    row.appendChild(avatar);

    var content = document.createElement('div');
    content.className = 'msg-content';
    content.appendChild(buildTciMessageHeading());

    var session = activeSession();
    var bucket = session && state.liveWorkEventsBySession[String(session.id)];
    state.thinkingPanelEl = window.CoreUIWorkEvents
      ? window.CoreUIWorkEvents.create({
          live:true,expanded:true,
          startedAt: session ? Number(state.sendTimestampBySession[String(session.id)]) || 0 : 0,
          events: bucket && bucket.turnId === Number(state.pendingBySession[String(session.id)])
            ? bucket.events : []
        })
      : null;
    if (state.thinkingPanelEl) content.appendChild(state.thinkingPanelEl);
    // Stop stays in the composer, not in the work timeline.
    state.agentStopEl = null;

    var bubble = document.createElement('div');
    bubble.className = 'msg-bubble';
    bubble.innerHTML = '<div class="typing-dots"><span></span><span></span><span></span></div>';
    content.appendChild(bubble);
    row.appendChild(content);
    messagesInner.appendChild(row);
    state.typingEl = row;
    // 0.6.41 (P20.5): a rebuilt row shows the image card again with what is known so far.
    if (window.CoreAIImageProgress && bucket && session
        && bucket.turnId === Number(state.pendingBySession[String(session.id)])) {
      window.CoreAIImageProgress.replay(row, bucket.events);
    }
    if (chatFollow) chatFollow.refresh();
    scrollToBottom(forceFollow === true);
  }

  function showTypingIndicator(forceFollow) {
    showThinkingRunning(forceFollow === true);
  }

  function removeTypingIndicator() {
    if (state.typingEl && state.typingEl.parentNode) {
      state.typingEl.parentNode.removeChild(state.typingEl);
    }
    state.typingEl = null;
    state.thinkingPanelEl = null;
    state.agentStopEl = null;
    if (chatFollow) chatFollow.refresh();
  }

  function scrollToBottom(force) {
    if (chatFollow) { chatFollow.follow(force === true); return; }
    requestAnimationFrame(function() {
      messagesArea.scrollTop = Math.max(0, messagesArea.scrollHeight - messagesArea.clientHeight);
    });
  }

  function showResponseTime(row, sessionId) {
    var sentAt = sessionId
      ? Number(state.sendTimestampBySession[String(sessionId)] || 0)
      : Number(state.sendTimestamp || 0);
    if (!sentAt) return;
    var elapsed = Math.round((Date.now() - sentAt) / 1000);
    if (sessionId) delete state.sendTimestampBySession[String(sessionId)];
    state.sendTimestamp = 0;
    var timeEl = row ? row.querySelector('.msg-time') : null;
    if (timeEl) {
      timeEl.textContent = '⏱ ' + elapsed + 's  ·  ' + timeEl.textContent;
    }
  }

  // ── Anhang (v1.1.1.89) ───────────────────────────────────
  var KIND_ICON = { image:'\uD83D\uDDBC', video:'\uD83C\uDFAC', audio:'\uD83C\uDFB5',
                    archive:'\uD83D\uDDDC', document:'\uD83D\uDCC4' };

  function formatBytes(n) {
    n = Number(n) || 0;
    if (n < 1024) return n + ' B';
    if (n < 1048576) return (n / 1024).toFixed(0) + ' KB';
    if (n < 1073741824) return (n / 1048576).toFixed(1) + ' MB';
    return (n / 1073741824).toFixed(2) + ' GB';
  }

  function attachmentSlotsUsed() {
    return pendingFiles.length + uploadQueue.length + (uploadCurrentFile ? 1 : 0);
  }

  function renderAttachmentList() {
    updateComposerEmpty();
    if (!attachList) return;
    attachList.innerHTML = '';
    pendingFiles.forEach(function (item, index) {
      var chip = document.createElement('div');
      chip.className = 'composer-attach';

      var icon = document.createElement('span');
      icon.className = 'attach-icon';
      icon.setAttribute('aria-hidden', 'true');
      icon.textContent = KIND_ICON[item.kind] || '\uD83D\uDCCE';

      var meta = document.createElement('span');
      meta.className = 'attach-meta';
      var name = document.createElement('span');
      name.className = 'attach-name';
      name.textContent = item.name || 'Datei';
      var sub = document.createElement('span');
      sub.className = 'attach-sub';
      sub.textContent = formatBytes(item.size) + ' \u00b7 bereit';
      meta.appendChild(name);
      meta.appendChild(sub);

      var remove = document.createElement('button');
      remove.className = 'attach-remove';
      remove.type = 'button';
      remove.setAttribute('aria-label', (item.name || 'Anhang') + ' entfernen');
      remove.textContent = '\u00d7';
      remove.addEventListener('click', function () {
        var removed = pendingFiles.splice(index, 1)[0] || null;
        renderAttachmentList();
        deleteUnreferencedUpload(removed);
      });

      // Uploaded images also get a preview before sending; the authenticated
      // image media URL is preferred when available.
      if (item.kind === 'image' && item.uuid) {
        var previewUrl = API_BASE + '/console_media.php?uuid=' + encodeURIComponent(item.uuid);
        var preview = document.createElement('button');
        preview.type = 'button';
        preview.className = 'attach-preview-button';
        preview.setAttribute('aria-label', (item.name || 'Bild') + ' anzeigen');
        var thumb = document.createElement('img');
        thumb.alt = item.name || 'Hochgeladenes Bild';
        thumb.src = previewUrl;
        thumb.loading = 'lazy';
        thumb.decoding = 'async';
        thumb.dataset.previewUrl = previewUrl;
        thumb.dataset.fileName = item.name || 'CoreAI-Bild.png';
        thumb.dataset.fileSize = String(item.size || 0);
        thumb.dataset.fileMime = item.mime || '';
        preview.appendChild(thumb);
        chip.appendChild(preview);
        preview.addEventListener('click', function () {
          if (window.CoreAIImageViewer) window.CoreAIImageViewer.open({
            src: previewUrl, name: item.name, size: item.size,
            mime: item.mime, origin: 'Hochgeladen'
          });
        });
      } else {
        chip.appendChild(icon);
      }
      chip.appendChild(meta);
      chip.appendChild(remove);
      attachList.appendChild(chip);
    });
    attachList.hidden = pendingFiles.length === 0;
    setFilesAvailable(attachmentSlotsUsed() < MAX_MESSAGE_ATTACHMENTS);
  }

  // 0.6.43: the + button also opens Mara's tools, so it stays usable; only the entries
  // Fotos, Kamera and Dateien follow the free slots and a running upload.
  function setFilesAvailable(yes) {
    if (window.CoreAIComposerMenu) {
      window.CoreAIComposerMenu.filesAvailable(yes);
      if (btnAttach) btnAttach.disabled = false;
    } else if (btnAttach) {
      btnAttach.disabled = !yes;
    }
  }

  // 0.6.43: the chosen tool's mark goes in front of the text that is sent (js/coreui-composer-menu.js).
  function composerIntentText(text, withFiles) {
    return window.CoreAIComposerMenu ? window.CoreAIComposerMenu.consume(text, !!withFiles) : String(text || '');
  }

  function showUploadState(file, sub) {
    if (!attachUploadState) return;
    attachUploadState.hidden = !file;
    if (attachUploadName) attachUploadName.textContent = file ? file.name : '';
    if (attachUploadSub) attachUploadSub.textContent = sub || '';
    if (attachBarFill) attachBarFill.style.width = file ? '0%' : '0%';
  }

  function clearAttachments() {
    if (uploadXhr) { try { uploadXhr.abort(); } catch (e) {} uploadXhr = null; }
    pendingFiles = [];
    uploadQueue = [];
    uploadCurrentFile = null;
    if (fileInput) fileInput.value = '';
    showUploadState(null, '');
    renderAttachmentList();
  }

  function restoreAttachments(items) {
    (items || []).forEach(function (item) {
      if (!item || !item.uuid) return;
      if (pendingFiles.some(function (saved) { return saved.uuid === item.uuid; })) return;
      if (pendingFiles.length < MAX_MESSAGE_ATTACHMENTS) pendingFiles.push(item);
    });
    renderAttachmentList();
  }

  function deleteUnreferencedUpload(item) {
    if (!item || !item.uuid || !state.csrfToken) return;
    fetch(API_BASE + '/console_upload.php', {
      method: 'POST',
      credentials: 'include',
      headers: {
        'Content-Type': 'application/json',
        'X-CoreUI-CSRF': state.csrfToken
      },
      body: JSON.stringify({ action: 'delete_unreferenced', uuid: item.uuid })
    }).catch(function () {
      // Die sichtbare Auswahl bleibt entfernt. Ein spaeterer Wartungslauf kann
      // einen seltenen verwaisten Upload gefahrlos anhand fehlender Referenzen loeschen.
    });
  }

  // Fehlercodes des Endpunkts in Klartext. Ohne das steht bei einem zu grossen
  // Video nur "Fehler" und man sucht an der falschen Stelle.
  var UPLOAD_ERRORS = {
    file_too_large:            'Datei ist zu gross.',
    file_too_large_ini:        'Datei ueberschreitet das Serverlimit.',
    post_too_large:            'Upload ueberschreitet das Serverlimit (post_max_size).',
    storage_dir_unavailable:   'Ablageordner fehlt (files/console_media).',
    storage_dir_not_writable:  'Ablageordner ist nicht beschreibbar.',
    not_authenticated:         'Nicht angemeldet.',
    empty_file:                'Datei ist leer.',
    move_failed:               'Datei konnte nicht gespeichert werden.',
    db_insert_failed:          'Datenbankfehler beim Speichern.'
  };

  // Pasted content is stored byte-for-byte in a normal, authenticated .md
  // attachment. Do not prepend a Markdown heading or silently trim the paste.
  function makeAutoPasteFile(text) {
    var now = new Date();
    var stamp = now.getFullYear() + '-' + String(now.getMonth() + 1).padStart(2, '0')
      + '-' + String(now.getDate()).padStart(2, '0') + '_'
      + String(now.getHours()).padStart(2, '0') + '-'
      + String(now.getMinutes()).padStart(2, '0') + '-'
      + String(now.getSeconds()).padStart(2, '0');
    return new File([text], 'eingefuegter-text-' + stamp + '.md',
      {type:'text/markdown;charset=utf-8'});
  }

  // 0.9.69: the smallest and largest height come from the style sheet (one line; about six lines, in the chat of the
  // person's TCI ten, css/coreui-personal-tci.css), so the box only grows when the text needs the room.
  function composerHeightLimit(name, fallback) {
    var value = parseFloat(window.getComputedStyle ? window.getComputedStyle(inputEl)[name] : '');
    return isFinite(value) && value > 0 ? value : fallback;
  }
  function resizeMessageComposer() {
    if (!inputEl) return;
    inputEl.style.height = 'auto';
    inputEl.style.height = Math.max(composerHeightLimit('minHeight', 32),
      Math.min(composerHeightLimit('maxHeight', 128), inputEl.scrollHeight)) + 'px';
  }

  // 0.5.83: every programmatic change goes through here. Setting .value fires
  // no input event, so after sending a long message the field kept its height.
  function setComposerText(text) {
    if (!inputEl) return;
    inputEl.value = String(text || '');
    resizeMessageComposer();
    updateComposerEmpty();
  }

  // 0.6.32: an empty input row (no text, no attachment, no edit) shows the live button in the
  // place of the send button (js/coreui-voice-live.js); typing turns it into send again.
  function updateComposerEmpty() {
    var inner = inputEl && inputEl.closest ? inputEl.closest('.composer-inner') : null;
    if (!inner) return;
    var empty = !String(inputEl.value || '').trim() && attachmentSlotsUsed() === 0 && !state.editingMessage;
    inner.classList.toggle('is-empty', empty);
  }

  function restoreFailedAutoPaste(file) {
    var source = file && autoPasteSources.get(file);
    if (typeof source !== 'string') return;
    autoPasteSources.delete(file);
    if (inputEl) {
      setComposerText(inputEl.value
        + (inputEl.value && !inputEl.value.endsWith('\n') ? '\n' : '') + source);
    }
  }

  function queueAutoTextAttachment(text, reportUnavailable) {
    var value = String(text || '');
    if (!value.trim() || state.waitingEmber || state.editingMessage) return false;
    if (attachmentSlotsUsed() >= MAX_MESSAGE_ATTACHMENTS) {
      if (reportUnavailable === true) {
        appendMessageEl('system', '⚠ Zehn Anhaenge sind bereits ausgewaehlt. Bitte erst einen entfernen, damit der lange Text als .md angehaengt werden kann.');
        scrollToBottom();
      }
      return false;
    }
    var file = makeAutoPasteFile(value);
    if (file.size <= 0 || file.size > AUTO_PASTE_MAX_BYTES) {
      appendMessageEl('system', '⚠ Der eingefuegte Text ist zu gross fuer einen Dateianhang.');
      scrollToBottom();
      return false;
    }
    autoPasteSources.set(file, value);
    uploadQueue.push(file);
    renderAttachmentList();
    processUploadQueue();
    return true;
  }

  function sendAfterCompletedUpload() {
    if (uploadXhr || uploadCurrentFile || uploadQueue.length || !pendingSendAfterUpload) return;
    var pending = pendingSendAfterUpload;
    pendingSendAfterUpload = null;
    var ses = activeSession();
    if ((ses && String(ses.id) === pending.sessionId)
        || (!ses && pending.sessionId === '__draft__')) sendMessage(pending.text);
  }

  function processUploadQueue() {
    if (uploadXhr || uploadCurrentFile || uploadQueue.length === 0) {
      renderAttachmentList();
      return;
    }

    var file = uploadQueue.shift();
    uploadCurrentFile = file;
    showUploadState(file, 'wird hochgeladen\u2026');
    setFilesAvailable(false);

    var fd = new FormData();
    fd.append('file', file);
    if (state.characterId) fd.append('character_id', state.characterId);

    var xhr = new XMLHttpRequest();
    uploadXhr = xhr;
    xhr.open('POST', API_BASE + '/console_upload.php', true);
    xhr.withCredentials = true;

    // Fortschritt ist bei 256-MB-Uploads keine Kosmetik: ohne Anzeige wirkt
    // die Console minutenlang eingefroren.
    xhr.upload.onprogress = function(e) {
      if (!e.lengthComputable || !attachBarFill) return;
      var pct = Math.round((e.loaded / e.total) * 100);
      attachBarFill.style.width = pct + '%';
      if (attachUploadSub) attachUploadSub.textContent = pct + '% \u00b7 ' + formatBytes(e.loaded) + ' / ' + formatBytes(e.total);
    };

    xhr.onload = function() {
      uploadXhr = null;
      uploadCurrentFile = null;
      showUploadState(null, '');
      var d = null;
      try { d = JSON.parse(xhr.responseText || '{}'); } catch (e) { d = null; }

      if (xhr.status >= 200 && xhr.status < 300 && d && d.ok) {
        if (pendingFiles.length < MAX_MESSAGE_ATTACHMENTS) pendingFiles.push(d);
        autoPasteSources.delete(file);
        renderAttachmentList();
        processUploadQueue();
        sendAfterCompletedUpload();
        return;
      }
      pendingSendAfterUpload = null;
      restoreFailedAutoPaste(file);
      var code = (d && d.error) || ('HTTP_' + xhr.status);
      var msg = UPLOAD_ERRORS[code] || ('Upload fehlgeschlagen (' + code + ')');
      if (code === 'file_too_large' && d && d.max_mb) msg = 'Datei ist zu gross (max. ' + d.max_mb + ' MB).';
      // 0.7.28: the account's storage limit (Settings > Speicher).
      if (code === 'storage_full') msg = 'Dein Speicher ist voll' + (d && d.used_label && d.limit_label ? ' (' + d.used_label + ' von ' + d.limit_label + ')' : '')
        + '. Unter Einstellungen > Speicher kannst du Dateien oder Bilder löschen.';
      appendMessageEl('system', '\u26a0 ' + msg);
      scrollToBottom();
      renderAttachmentList();
      processUploadQueue();
    };

    xhr.onerror = function() {
      uploadXhr = null;
      uploadCurrentFile = null;
      pendingSendAfterUpload = null;
      restoreFailedAutoPaste(file);
      showUploadState(null, '');
      appendMessageEl('system', '\u26a0 Upload fehlgeschlagen (Verbindung).');
      scrollToBottom();
      renderAttachmentList();
      processUploadQueue();
    };

    xhr.send(fd);
  }

  // 0.6.17 (P20.1): the microphone button sends a recording at once as a voice
  // message: it is uploaded like any attachment and sent with whatever is
  // already in the input field. Mara hears it herself on the server.
  window.CoreUIComposer = {
    sendVoice: function (file) {
      if (!file || !file.size) return 'empty';
      if (state.waitingEmber) return 'busy';
      if (state.editingMessage) return 'editing';
      if (attachmentSlotsUsed() >= MAX_MESSAGE_ATTACHMENTS) return 'full';
      var ses = activeSession();
      if (!ses && (state.draftSessionPromise || state.draftSendRequested)) return 'busy';
      if (ses && state.pendingBySession[ses.id]) return 'busy';
      uploadQueue.push(file);
      pendingSendAfterUpload = {text: inputEl ? String(inputEl.value || '') : '',
        sessionId: ses ? String(ses.id) : '__draft__'};
      renderAttachmentList();
      processUploadQueue();
      return 'ok';
    },
    // 0.6.62: Sora-style image edit requests reuse the EXISTING user upload pipeline,
    // server side account checks and one-at-a-time FLUX image tool. No new queue.
    sendImageEdit: function (files, instruction, size, disclosure) {
      if (!Array.isArray(files) || files.length < 1 || files.length > 2
          || typeof instruction !== 'string' || instruction.trim().length < 3
          || instruction.length > 1100) return 'invalid';
      if (files.some(function (file) {
        return !file || !(file instanceof File) || file.size < 1
          || file.size > 8 * 1024 * 1024
          || !/^image\/(?:png|jpeg|webp|gif)$/.test(file.type);
      })) return 'invalid';
      var ses = activeSession();
      if (!state.characterId) return 'no_session';
      if (!ses && (state.draftSessionPromise || state.draftSendRequested)) return 'busy';
      if (state.waitingEmber || (ses && state.pendingBySession[ses.id])) return 'busy';
      if (state.editingMessage) return 'editing';
      // Never discard an unsent draft or mix the edit with unrelated attachments.
      if (inputEl && String(inputEl.value || '').trim()) return 'draft';
      if (attachmentSlotsUsed() > 0) return 'full';
      if (window.CoreAIComposerMenu) window.CoreAIComposerMenu.set(
        'image', size === 'large' ? 'large' : 'normal', 1, null, disclosure === 'required' ? 'edit-disclose' : 'edit'
      );
      var text = instruction.trim();
      if (!window.CoreAIComposerMenu) {
        text = '[[bild' + (size === 'large' ? ':gross' : '')
          + (disclosure === 'required' ? ':edit-disclose]] ' : ':edit]] ') + text;
      }
      setComposerText(text);
      pendingSendAfterUpload = {text:text, sessionId:ses ? String(ses.id) : '__draft__'};
      files.forEach(function (file) { uploadQueue.push(file); });
      renderAttachmentList();
      processUploadQueue();
      return 'ok';
    },
    // 0.6.31 (P20.4): the live conversation works in the open chat and reloads it afterwards.
    liveContext: function () {
      var ses = activeSession();
      if (!state.characterId) return null;
      if (!ses) return {sessionId:'',characterId:String(state.characterId),lastMessageId:0,
        busy:!!(state.draftSessionPromise || state.draftSendRequested)};
      var last = Number(ses.last_message_id) || 0;
      (state.messageCacheBySession[ses.id] || []).forEach(function (m) { last = Math.max(last, Number(m && m.id) || 0); });
      return {sessionId: String(ses.id), characterId: String(state.characterId), lastMessageId: last,
        busy: !!(state.waitingEmber || state.pendingBySession[ses.id])};
    },
    ensureLiveSession: function () {
      return ensureDraftSession().then(function() { return window.CoreUIComposer.liveContext(); });
    },
    reload: function () {
      var ses = activeSession();
      return ses ? loadChatHistory(ses) : Promise.resolve();
    }
  };

  function queueFiles(fileList) {
    var selected = Array.prototype.slice.call(fileList || []);
    if (!selected.length) return;
    if (state.waitingEmber) {
      appendMessageEl('system', '\u231b ' + (state.assistantName || 'Mara') + ' antwortet gerade\u2026 Anhaenge bitte danach.');
      scrollToBottom();
      return;
    }
    var free = Math.max(0, MAX_MESSAGE_ATTACHMENTS - attachmentSlotsUsed());
    if (selected.length > free) {
      appendMessageEl('system', '\u26a0 Pro Nachricht sind maximal ' + MAX_MESSAGE_ATTACHMENTS + ' Dateien möglich.');
      scrollToBottom();
    }
    selected.slice(0, free).forEach(function (file) { uploadQueue.push(file); });
    if (fileInput) fileInput.value = '';
    renderAttachmentList();
    processUploadQueue();
  }

  // 0.6.43: with the + menu the button opens the menu (Fotos, Kamera, Dateien, Mara's tools).
  if (btnAttach && !window.CoreAIComposerMenu) btnAttach.addEventListener('click', function() { if (fileInput) fileInput.click(); });
  if (fileInput) fileInput.addEventListener('change', function(e) {
    queueFiles(e.target && e.target.files ? e.target.files : []);
  });

  // Desktop paste, Android clipboard and multiline editor. A long paste is
  // uploaded as one .md file, then the existing attachment pipeline binds
  // its UUID visibly to the SAME user message.
  if (inputEl) {
    inputEl.addEventListener('paste', function(e) {
      var clipboard = e.clipboardData;
      var text = clipboard && clipboard.getData ? clipboard.getData('text/plain') : '';
      if (!text || (text.length <= LONG_PASTE_THRESHOLD
          && inputEl.value.length + text.length <= INLINE_TEXT_LIMIT)) return;
      if (queueAutoTextAttachment(text, true)) e.preventDefault();
    });
    inputEl.addEventListener('input', function(e) {
      resizeMessageComposer();
      updateComposerEmpty();
      // Android may expose insertFromPaste only through InputEvent, not
      // ClipboardEvent.clipboardData. Convert 8k+ content in either case.
      var pasted = e && e.inputType === 'insertFromPaste';
      if (inputEl.value.length <= INLINE_TEXT_LIMIT
          && !(pasted && inputEl.value.length > LONG_PASTE_THRESHOLD)) return;
      // The unmodified text stays in the editor if the upload cannot start.
      var text = inputEl.value;
      if (queueAutoTextAttachment(text)) setComposerText('');
    });
    resizeMessageComposer();
    updateComposerEmpty();
  }

  // ── Nachricht senden ─────────────────────────────────────
  function queueTurnAfterCurrentReply(ses, text) {
    var sessionId = String(ses.id);
    if (!state.queuedTurnsBySession[sessionId]) state.queuedTurnsBySession[sessionId] = [];
    var turn = {
      id: 'queued_' + Date.now().toString(36) + '_' + Math.random().toString(36).slice(2, 9),
      text: String(text || '').trim(),
      created_at: new Date().toISOString()
    };
    state.queuedTurnsBySession[sessionId].push(turn);
    setComposerText('');
    renderHistory(ses);
    setStatus('waiting', 'NACHRICHT VORGEMERKT');
    scrollToBottom();
  }

  function restoreQueuedTurn(sessionId, turn) {
    if (!turn) return;
    var key = String(sessionId || '');
    if (!state.queuedTurnsBySession[key]) state.queuedTurnsBySession[key] = [];
    state.queuedTurnsBySession[key].unshift(turn);
    var ses = sessionById(key);
    if (ses && isActiveSession(key)) renderHistory(ses);
  }

  function drainQueuedTurn(sessionId) {
    var key = String(sessionId || '');
    var ses = sessionById(key);
    var queue = state.queuedTurnsBySession[key] || [];
    if (!ses || !isActiveSession(key) || state.pendingBySession[key] || queue.length === 0) return;
    // The server answers a turn only 4 s after the previous one in this chat.
    var elapsed = Date.now() - Number(state.lastSendAtBySession[key] || 0);
    var delay = Math.max(0, 4200 - elapsed);
    setTimeout(function () {
      if (!isActiveSession(key) || state.pendingBySession[key]) return;
      var nextQueue = state.queuedTurnsBySession[key] || [];
      var turn = nextQueue.shift();
      if (!turn) return;
      renderHistory(ses);
      sendMessage(turn.text, { from_queue: true, queued_turn: turn });
    }, delay);
  }

  function submitMessageEdit(text) {
    var edit = state.editingMessage;
    var ses = activeSession();
    if (!edit || !ses || String(edit.session_id) !== String(ses.id)) return;
    var revisedText = String(text || '').trim();
    if (!revisedText) return;
    if (state.pendingBySession[ses.id]) {
      generationActionError('generation_busy');
      return;
    }
    btnSend.disabled = true;
    postConsoleAction({
      action: 'edit_message',
      session_id: String(ses.id),
      message_id: Number(edit.message_id),
      message: revisedText
    }).then(function (data) {
      var request = data.request || {};
      if (!request.id) throw new Error('generation_request_missing');
      guestTurnCounted();
      var editedId = Number(data.message_id) || Number(edit.message_id);
      var rows = state.messageCacheBySession[ses.id] || [];
      state.messageCacheBySession[ses.id] = rows.filter(function (record) {
        return Number(record.id) <= editedId;
      }).map(function (record) {
        if (Number(record.id) === editedId) {
          record.message = String(data.message || revisedText);
          delete record.failed_run; // 0.9.26: the edited question starts a new run; its old end is gone.
        }
        return record;
      });
      ses.client_cursor = editedId;
      ses.last_message_id = editedId;
      ses.last_read_message_id = editedId;
      state.variantSelectionBySession[ses.id] = {};
      // Only this edit's own input row is emptied, not one in another chat.
      if (state.editingMessage === edit) {
        setComposerText('');
        clearMessageEdit(false);
      }
      state.pendingBySession[ses.id] = editedId;
      state.sendTimestampBySession[ses.id] = Date.now();
      if (isActiveSession(ses.id)) {
        updateActivePendingUi();
        renderHistory(ses);
        setStatus('waiting', (state.assistantName || 'Mara').toUpperCase() + ' VERARBEITET DIE AENDERUNG…');
        showTypingIndicator();
        scrollToBottom();
      }
      openStreamForReply(ses, editedId, request);
    }).catch(function (error) {
      var code = error && error.message ? error.message : 'console_action_failed';
      generationActionError(code);
    }).finally(function () {
      btnSend.disabled = false;
    });
  }

  // 0.5.77: Chat komprimieren. Mara folds older messages into a summary on
  // her own; this menu does it at once and offers the Markdown archive.
  var compactBtn = document.getElementById('compactBtn');
  var compactMenu = document.getElementById('compactMenu');
  var compactStatus = document.getElementById('compactStatus');
  var compactNowBtn = document.getElementById('compactNow');
  var compactArchive = document.getElementById('compactArchive');

  function compactShowArchive(sessionId, available) {
    if (!compactArchive) return;
    compactArchive.hidden = !available;
    if (available) {
      compactArchive.setAttribute('href', API_BASE + '/console_actions.php?action=archive&session_id=' + encodeURIComponent(sessionId));
    }
  }

  function compactSummaryText(folded) {
    return folded > 0 ? folded + ' ältere Nachrichten sind zusammengefasst und im Archiv.'
      : 'Noch nichts zusammengefasst: der Chat passt in das Kontextfenster von ' + (state.assistantName || 'Mara') + '.';
  }

  function openCompactMenu() {
    var ses = activeSession();
    if (!compactMenu || !ses) return Promise.resolve();
    compactMenu.hidden = false;
    if (compactBtn) compactBtn.setAttribute('aria-expanded', 'true');
    if (compactStatus) compactStatus.textContent = '';
    var sessionId = String(ses.id);
    return fetch(API_BASE + '/console_actions.php?action=compact_status&session_id=' + encodeURIComponent(sessionId),
      { credentials: 'include', cache: 'no-store' })
      .then(function (r) { return r.json(); })
      .then(function (d) {
        if (!d || !d.ok || !isActiveSession(sessionId)) return;
        if (compactStatus) compactStatus.textContent = compactSummaryText(Number(d.folded) || 0);
        compactShowArchive(sessionId, !!d.has_archive);
      })
      .catch(function () {});
  }

  function closeCompactMenu() {
    if (!compactMenu || compactMenu.hidden) return;
    compactMenu.hidden = true;
    if (compactBtn) compactBtn.setAttribute('aria-expanded', 'false');
  }

  function compactActiveSession() {
    var ses = activeSession();
    if (!ses || (compactNowBtn && compactNowBtn.disabled)) return Promise.resolve();
    var sessionId = String(ses.id);
    if (compactNowBtn) compactNowBtn.disabled = true;
    if (compactStatus) compactStatus.textContent = (state.assistantName || 'Mara') + ' fasst den älteren Verlauf zusammen … auf dem Prozessor kann das eine Minute dauern.';
    return postConsoleAction({ action: 'compact', session_id: sessionId }).then(function (d) {
      var folded = Number(d.folded) || 0;
      var text = folded > 0 ? 'Chat komprimiert: ' + folded + ' ältere Nachrichten zusammengefasst, insgesamt ' + (Number(d.total) || folded)
        + '. Die Mitschrift liegt im Archiv (.md).' : 'Noch nichts zu komprimieren: alles passt in das Kontextfenster von ' + (state.assistantName || 'Mara') + '.';
      if (compactStatus) compactStatus.textContent = text;
      compactShowArchive(sessionId, !!d.has_archive);
      if (folded > 0 && isActiveSession(sessionId)) {
        appendMessageEl('system', '\u2398 ' + text);
        scrollToBottom();
      }
    }).catch(function (error) {
      if (compactStatus) compactStatus.textContent = (error && error.message) === 'compact_failed'
        ? 'Die Zusammenfassung hat nicht geklappt. Die Mitschrift ist trotzdem im Archiv gesichert.'
        : 'Komprimieren gerade nicht möglich. Bitte noch einmal versuchen.';
    }).finally(function () {
      if (compactNowBtn) compactNowBtn.disabled = false;
    });
  }

  if (compactBtn) compactBtn.addEventListener('click', function (event) {
    event.stopPropagation();
    if (compactMenu && !compactMenu.hidden) closeCompactMenu();
    else openCompactMenu();
  });
  if (compactNowBtn) compactNowBtn.addEventListener('click', function (event) {
    event.stopPropagation();
    compactActiveSession();
  });
  document.addEventListener('click', function (event) {
    if (!compactMenu || compactMenu.hidden) return;
    if (compactMenu.contains(event.target) || (compactBtn && compactBtn.contains(event.target))) return;
    closeCompactMenu();
  });
  document.addEventListener('keydown', function (event) {
    if (event.key === 'Escape') closeCompactMenu();
  });

  function sendMessage(text, options) {
    options = options || {};
    if (state.editingMessage && !options.from_queue) {
      // The chip stays until the edit is saved (clearMessageEdit), so a failed save keeps it.
      submitMessageEdit(window.CoreAIComposerMenu ? window.CoreAIComposerMenu.marked(text, false) : text);
      return;
    }
    // 0.5.77: "/komprimieren" (or "/compact") is a command, not a message.
    if (!options.from_queue && /^\s*\/(?:komprimieren|compact)\s*$/i.test(String(text || ''))) {
      setComposerText('');
      openCompactMenu();
      compactActiveSession();
      return;
    }
    // Welcome is only a UI draft: the first real turn commits a session.
    if (!activeSession()) {
      var hasTurn = !!String(text || '').trim() || pendingFiles.length > 0
        || uploadQueue.length > 0 || !!uploadCurrentFile || !!uploadXhr;
      if (!hasTurn || state.draftSendRequested) return;
      state.draftSendRequested = true;
      ensureDraftSession().then(function() {
        state.draftSendRequested = false;
        sendMessage(text, options);
      }).catch(function(err) {
        state.draftSendRequested = false;
        // 0.9.67: the TCI's page shows its own start, not Mara's welcome with its error line.
        if (TCI_MODE) {
          var code = err && err.message ? String(err.message) : '';
          showTciNote(code === 'tci_working'
            ? 'Ich arbeite gerade noch an etwas aus einer früheren Unterhaltung. Sobald ich fertig bin, beginnt unser Chat. Lade die Seite dann bitte neu.'
            : code === 'tci_paused' ? 'Ich bin pausiert. Setze mich über das Menü fort, dann geht es weiter.'
            : 'Unser Chat konnte gerade nicht geöffnet werden. Versuche es bitte noch einmal.');
          return;
        }
        if (welcomeError) {
          welcomeError.textContent = 'Der neue Chat konnte nicht angelegt werden. Versuche es erneut.';
          welcomeError.hidden = false;
        }
      });
      return;
    }
    // Auch lange, langsam getippte Texte werden vor dem Senden verlustfrei
    // in eine echte Datei verwandelt. Nie die ersten 12k Zeichen wegschneiden.
    if (!options.from_queue && String(text || '').length > INLINE_TEXT_LIMIT) {
      var sesForPaste = activeSession();
      if (sesForPaste && queueAutoTextAttachment(text, true)) {
        pendingSendAfterUpload = {text:'',sessionId:String(sesForPaste.id)};
        setComposerText('');
      }
      return;
    }
    if (uploadXhr || uploadCurrentFile || uploadQueue.length > 0) {
      var pendingSession = activeSession();
      if (pendingSession) pendingSendAfterUpload = {
        text:String(text || ''),sessionId:String(pendingSession.id)
      };
      return; // Send automatically once all confirmed uploads are available.
    }
    // An attachment without accompanying text is a valid user turn.
    if ((!text || !text.trim()) && pendingFiles.length === 0) return;
    if (!state.characterId) {
      appendMessageEl('system', '\u26a0 Kein Charakter aktiv. Bitte erst im Spiel einloggen.');
      return;
    }
    var ses = activeSession();
    if (!ses) return;
    if (state.pendingBySession[ses.id]) {
      if (pendingFiles.length > 0) {
        appendMessageEl('system', '\u231b Anhaenge koennen erst nach der laufenden Antwort gesendet werden.');
        scrollToBottom();
        return;
      }
      queueTurnAfterCurrentReply(ses, composerIntentText(text, false));
      return;
    }
    var sessionId = String(ses.id);

    var userText = (options.from_queue ? String(text || '') : composerIntentText(text, pendingFiles.length > 0)).trim();
    var atts = options.from_queue ? [] : pendingFiles.slice(0, MAX_MESSAGE_ATTACHMENTS);
    var sentCreatedAt = new Date().toISOString();
    if (!options.from_queue) setComposerText('');
    btnSend.disabled = true;

    // Der private Kanal adressiert Ember serverseitig. Ein kuenstliches
    // @Ember-Praefix wuerde bei reinen Datei-Turns als einzelnes @ im
    // Modellprompt uebrig bleiben.
    var msgToSend = userText;
    var sentRow = appendMessageEl('user', userText, state.userDisplayName || state.charName, null, atts, sentCreatedAt);
    var acknowledged = false;
    // A turn the server did not take goes back into the input row; its
    // bubble must not look sent.
    function returnUnsentTurn() {
      if (options.from_queue || !isActiveSession(sessionId)) return;
      if (sentRow && sentRow.parentNode) sentRow.parentNode.removeChild(sentRow);
      if (!inputEl || String(inputEl.value || '').trim() || state.editingMessage) return;
      var restored = userText;
      var menu = window.CoreAIComposerMenu;
      if (menu && typeof menu.parse === 'function' && typeof menu.loadFrom === 'function'
          && menu.parse(userText).intent) restored = menu.loadFrom(userText, userText);
      setComposerText(restored);
    }
    if (!options.from_queue) clearAttachments();
    scrollToBottom(true); // A new user turn intentionally opens the latest view.

    setStatus('waiting', (state.assistantName || 'Mara').toUpperCase() + ' ANTWORTET\u2026');
    state.pendingBySession[sessionId] = true;
    state.waitingEmber = true;
    updateActivePendingUi();
    state.sendTimestamp = Date.now();
    state.sendTimestampBySession[sessionId] = state.sendTimestamp;
    state.lastSendAtBySession[sessionId] = state.sendTimestamp;
    // One explicit send owns the viewport; subsequent SSE work updates must
    // never re-enable following after the reader intentionally scrolls away.
    showTypingIndicator(true);

    var postBody = JSON.stringify({
      action:       'send',
      channel:      CHANNEL,
      session_id:   sessionId,
      character_id: state.characterId,
      message:      msgToSend,
      attachment_uuids: atts.map(function (item) { return item.uuid; }),
      client_tz:    clientTimezone(),
      ember_client_async: USE_STREAM
    });
    fetch(API_BASE + '/chat.php', {
      method: 'POST',
      credentials: 'include',
      headers: { 'Content-Type': 'application/json' },
      // Keep short sends alive when navigating to Settings before POST ACK.
      // The browser's keepalive upload limit is 64 KiB.
      keepalive: new TextEncoder().encode(postBody).length < 60000,
      body: postBody
    })
    .then(function(r) { return r.json(); })
    .then(function(d) {
      // The server stamps its turn spacing before it answers: count from here.
      state.lastSendAtBySession[sessionId] = Date.now();
      if (!d.ok || (d.session_id && String(d.session_id) !== sessionId)) {
        var errMap = {
          'character_not_found': '\u26a0 Charakter nicht gefunden.',
          'rate_limited':        '\u26a0 Zu viele Nachrichten.',
          'burst_limit':         '\u26a0 Zu schnell. Kurze Pause.',
          'muted':               '\u26a0 Charakter stummgeschaltet.',
          'sender_muted':        '\u26a0 Charakter stummgeschaltet.',
          'invalid_message':     '\u26a0 Nachricht ungültig.',
          'too_many_attachments':'\u26a0 Maximal zehn Dateien pro Nachricht.',
          'attachment_not_found':'\u26a0 Mindestens ein Anhang ist nicht mehr verfügbar.',
          'attachment_migration_required':'\u26a0 Die Anhang-Migration fehlt auf dem Server.',
          'message_store_failed':'\u26a0 Nachricht und Anhänge konnten nicht gespeichert werden.',
          'too_short':           '\u26a0 Nachricht zu kurz.',
          'banned':              '\u26a0 Konto gesperrt.',
          'not_authenticated':   '\u26a0 Sitzung beendet.',
          'guest_limit_reached': '\u26a0 Deine Gast-Nachrichten sind aufgebraucht. Mit einem eigenen Konto geht es weiter.',
          'guest_network_limit': '\u26a0 Die Gast-Nachrichten für dein Netzwerk sind für heute aufgebraucht. Mit einem eigenen Konto geht es weiter.',
          'guest_daily_limit':   '\u26a0 Der Gast-Zugang ist für heute ausgelastet. Mit einem eigenen Konto geht es weiter.',
          'guest_console_only':  '\u26a0 Als Gast chattest du nur im privaten CoreAI-Chat.',
          'duplicate_message':   '\u26a0 Diese Nachricht wurde gerade schon gesendet.',
          'tci_paused':          state.tci ? '\u26a0 ' + state.tci.name + ' ist pausiert. Setze sie fort, um ihr wieder zu schreiben.'
                                   : '\u26a0 Deine TCI ist pausiert. Setze sie fort, um ihr wieder zu schreiben.',
          'personal_tci_disabled':'\u26a0 Die persönliche TCI ist auf diesem Server ausgeschaltet.',
          'tci_not_found':       '\u26a0 Diese persönliche TCI gibt es nicht mehr.',
          'not_available_for_tci':'\u26a0 Das geht in Unterhaltungen mit deiner persönlichen TCI nicht.',
          // 0.9.67: the TCI's one chat goes on without end.
          'tci_chat_permanent':  '\u26a0 Der Chat mit deiner persönlichen TCI läuft immer weiter. Er lässt sich nicht einzeln archivieren, anheften oder löschen.',
          'tci_working':         '\u26a0 Deine TCI arbeitet gerade noch in einer früheren Unterhaltung. Lade die Seite gleich neu.',
          'daily_message_limit': '\u26a0 Dein Tageslimit an Nachrichten ist erreicht.'
            + (d.retry_at ? ' Wieder möglich ab ' + new Date(d.retry_at).toLocaleString('de-DE', { weekday: 'short', hour: '2-digit', minute: '2-digit' }) + '.' : '')
        };
        if (/^guest_(?:limit_reached|network_limit|daily_limit)$/.test(String(d.error || ''))) guestLimitReached();
        delete state.pendingBySession[sessionId];
        restoreAttachments(atts);
        if (options.from_queue) restoreQueuedTurn(sessionId, options.queued_turn);
        returnUnsentTurn();
        if (isActiveSession(sessionId)) {
          removeTypingIndicator();
          updateActivePendingUi();
          setStatus('online', 'VERBUNDEN');
          appendMessageEl('system', errMap[d.error] || ('\u26a0 ' + (d.error || 'Fehler')));
          scrollToBottom();
        }
        if (d.error === 'banned' || d.error === 'not_authenticated') {
          setTimeout(function () { location.replace('login.html'); }, 900);
        }
        return;
      }

      acknowledged = true;
      if (d.guest) {
        state.guest = d.guest;
        renderGuestQuota();
      }
      var sentMsgId = d.id || 0;
      state.pendingBySession[sessionId] = Number(sentMsgId) || true;
      updateActivePendingUi();
      if (sentMsgId > Number(ses.last_message_id || 0)) ses.last_message_id = sentMsgId;
      if (sentMsgId > Number(ses.last_read_message_id || 0)) ses.last_read_message_id = sentMsgId;
      ses.client_cursor = Math.max(Number(ses.client_cursor) || 0, sentMsgId);
      ses.unread_count = 0;
      ses.updated_at = sentCreatedAt;
      state.sessions.sort(function(a, b) {
        return new Date(b.updated_at || 0).getTime() - new Date(a.updated_at || 0).getTime();
      });
      dbMarkRead(sessionId, sentMsgId);
      if (sentMsgId > 0) {
        mergeSessionMessages(sessionId, [{
          id: sentMsgId,
          session_id: sessionId,
          reply_to_id: 0,
          character_id: state.characterId,
          character_name: state.charName,
          message: userText,
          is_ember: false,
          thinking_content: null,
          attachments: atts,
          attachment: atts[0] || null,
          created_at: sentCreatedAt
        }]);
      }
      if (d.session_title) {
        ses.title = d.session_title;
        if (isActiveSession(sessionId)) headerSessionName.textContent = ses.title;
      }
      renderSessionList();

      // Phase 3a: Streaming, wenn der Server bestätigt dass Ember antwortet (ember_pending).
      if (USE_STREAM && d.ember_pending) {
        openStreamForReply(ses, sentMsgId);
      } else {
        startFastPoll(ses, sentMsgId);
      }
    })
    .catch(function() {
      delete state.pendingBySession[sessionId];
      restoreAttachments(atts);
      if (options.from_queue) restoreQueuedTurn(sessionId, options.queued_turn);
      // A turn the server already confirmed stays sent (no second copy).
      if (!acknowledged) returnUnsentTurn();
      if (isActiveSession(sessionId)) {
        removeTypingIndicator();
        updateActivePendingUi();
        setStatus('error', 'FEHLER');
        appendMessageEl('system', '\u26a0 Verbindungsfehler.');
        scrollToBottom();
      }
    });
  }

  // ── Phase 3a: SSE mit sicherem Denkstatus ─────────────────
  // Oeffnet einen EventSource und fuellt Status + Antwort live. Rohe Thinking-
  // Tokens werden absichtlich verworfen, auch wenn ein alter Server sie sendet.
  // Fällt bei jedem Problem auf den normalen Poll zurück (der Server generiert
  // serverseitig zu Ende und legt die Antwort in der DB ab).
  function clientTimezone() {
    try {
      var zone = Intl.DateTimeFormat().resolvedOptions().timeZone;
      return typeof zone === 'string' && /^[A-Za-z0-9_+/-]{1,64}$/.test(zone)
        ? zone : '';
    } catch (ignored) {
      return '';
    }
  }

  function openStreamForReply(ses, userMsgId, generationRequest, characterIdOverride, streamOptions) {
    var sessionId = String(ses.id);
    var streamCharacterId = characterIdOverride || (generationRequest && generationRequest.character_id
      ? String(generationRequest.character_id)
      : state.characterId);
    var url = API_BASE + '/console_stream.php'
      + '?character_id=' + encodeURIComponent(streamCharacterId)
      + '&session_id=' + encodeURIComponent(sessionId);
    var zone = clientTimezone();
    if (zone) url += '&client_tz=' + encodeURIComponent(zone);
    if (generationRequest && generationRequest.id) {
      url += '&generation_request=' + encodeURIComponent(String(generationRequest.id));
    } else {
      url += '&after_id=' + (userMsgId || 0);
      // #374 (0.9.49): "Fortsetzen" in the row of an interrupted task.
      if (streamOptions && streamOptions.resume === true) url += '&resume=1';
    }

    var es;
    try { es = new EventSource(url, { withCredentials: true }); }
    catch (e) {
      if (generationRequest && generationRequest.id) startGenerationStatusPoll(ses, generationRequest);
      else startFastPoll(ses, userMsgId);
      return;
    }

    var streamDone = false;
    var workRunKey = generationRequest && generationRequest.id
      ? String(generationRequest.id) : 'base';
    var activeBucket = state.liveWorkEventsBySession[sessionId];
    if (!activeBucket || activeBucket.turnId !== Number(userMsgId)
        || activeBucket.runKey !== workRunKey) {
      state.liveWorkEventsBySession[sessionId] = {
        turnId:Number(userMsgId),runKey:workRunKey,events:[]
      };
    }

    function panelBody() {
      return isActiveSession(sessionId) && state.thinkingPanelEl
        ? state.thinkingPanelEl.querySelector('.work-body')
        : null;
    }
    function fallbackPoll() {
      if (streamDone) return;
      streamDone = true;
      clearTimeout(watchdog);
      try { es.close(); } catch (e) {}
      // Live-Reste so lassen - der Poll-Pfad (v1.1.1.17) finalisiert sauber aus der DB.
      if (generationRequest && generationRequest.id) startGenerationStatusPoll(ses, generationRequest);
      else startFastPoll(ses, userMsgId);
    }

    var watchdog;
    function armWatchdog() { clearTimeout(watchdog); watchdog = setTimeout(fallbackPoll, STREAM_IDLE_MS); }
    armWatchdog();

    es.addEventListener('thinking', function() {
      // Rollendes Update mit einem aelteren Endpoint: Payload strikt ignorieren.
      armWatchdog();
    });
    // Pre-P06 synthetic status labels are intentionally ignored.
    es.addEventListener('progress', function() { armWatchdog(); });
    es.addEventListener('work', function(ev) {
      armWatchdog();
      try {
        if (!window.CoreUIWorkEvents) return;
        var event = rememberLiveWorkEvent(sessionId,Number(userMsgId),
          workRunKey,JSON.parse(ev.data));
        // Keep the live timeline while a different chat is open. DOM stays scoped.
        if (!isActiveSession(sessionId)) return;
        if (insights && event) insights.observe(event);
        // 0.6.41 (P20.5): the image Mara paints, as a card with its real progress.
        if (event && state.typingEl && window.CoreAIImageProgress) window.CoreAIImageProgress.observe(state.typingEl, event);
        var body = panelBody();
        if (body && event) {
          window.CoreUIWorkEvents.add(body,event);
          scrollToBottom();
        }
      } catch (e) {}
    });
    // 0.6.42 (P20.5): a step preview of the image Mara paints, for the dots of its card.
    es.addEventListener('image_preview', function(ev) {
      armWatchdog();
      try {
        if (!isActiveSession(sessionId) || !state.typingEl || !window.CoreAIImageProgress) return;
        var shot = JSON.parse(ev.data) || {};
        window.CoreAIImageProgress.preview(state.typingEl, String(shot.image || ''));
      } catch (e) {}
    });
    es.addEventListener('source_preview', function(ev) {
      armWatchdog();
      try {
        if (!isActiveSession(sessionId) || !window.CoreUIWorkEvents) return;
        var body = panelBody();
        if (body && window.CoreUIWorkEvents.source(body,JSON.parse(ev.data))) {
          scrollToBottom(); // Respect a reader who scrolled away.
        }
      } catch (e) {}
    });
    es.addEventListener('agent_run', function(ev) {
      armWatchdog();
      try {
        var info = JSON.parse(ev.data) || {};
        if (!/^[a-f0-9]{32}$/.test(String(info.id || ''))) return;
        state.activeAgentRunsBySession[sessionId] = {id:String(info.id),cancel_requested:false};
        if (isActiveSession(sessionId) && state.pendingCancelBySession[sessionId]) requestActiveRunCancel();
        else updateAgentCancelControl();
      } catch (e) {}
    });
    es.addEventListener('cancelled', function(ev) {
      if (streamDone) return;
      streamDone = true;
      clearTimeout(watchdog);
      try { es.close(); } catch (e) {}
      var info = {};
      try { info = JSON.parse(ev.data) || {}; } catch (e) {}
      var current = state.activeAgentRunsBySession[sessionId];
      if (current && info.agent_run_id && current.id !== String(info.agent_run_id)) return;
      // The POST handler or status poll may have already completed the UI.
      if (!state.pendingBySession[sessionId]) return;
      endTurnWithoutAnswer(ses, userMsgId, 'cancelled', null, false);
    });
    es.addEventListener('heartbeat', function() {
      armWatchdog();
    });
    es.addEventListener('token', function() {
      // Kompatibilitaet mit alten Servern: rohe Fragmente niemals anzeigen.
      armWatchdog();
    });
    es.addEventListener('busy', function() {
      // Doppel-Trigger: es läuft schon eine Generierung -> Poll holt das Ergebnis.
      fallbackPoll();
    });
    es.addEventListener('done', function(ev) {
      if (streamDone) return;
      streamDone = true;
      clearTimeout(watchdog);
      try { es.close(); } catch (e) {}
      var data = {};
      try { data = JSON.parse(ev.data) || {}; } catch (e) {}
      if (!(data && Number(data.browse_job_id) > 0)) clearAgentRun(sessionId);
      // 0.6.81: a long answer while the tab is in the background; without Push on this
      // browser the page announces it itself (Benachrichtigungen > Antworten).
      if (window.CoreAINotify && data && typeof data.text === 'string' && data.text && !(Number(data.browse_job_id) > 0)) {
        window.CoreAINotify.answerDone({sessionId: sessionId, startedAt: Number(state.sendTimestampBySession[sessionId]) || 0,
          text: data.text, name: state.assistantName || 'Mara'});
      }
      finalizeStream(data, ses, userMsgId, generationRequest || null);
    });
    es.addEventListener('error', function(ev) {
      // A named server error ({"error":...}) ends this turn without a saved
      // reply; polling for one would wait for nothing. Only a bare connection
      // error means the server may still finish: then the poll fetches it.
      var payload = null;
      try { payload = ev && typeof ev.data === 'string' && ev.data ? JSON.parse(ev.data) : null; } catch (e) {}
      if (!payload || typeof payload !== 'object' || !payload.error) {
        fallbackPoll();
        return;
      }
      if (streamDone) return;
      streamDone = true;
      clearTimeout(watchdog);
      try { es.close(); } catch (e) {}
      if (!state.pendingBySession[sessionId]) return;
      clearAgentRun(sessionId);
      var code = String(payload.error);
      if (code === 'agent_run_completed') {
        // The run already ended; the history shows what it saved.
        resetGenerationUi(ses, null);
        if (isActiveSession(sessionId)) loadChatHistory(ses);
        return;
      }
      if (generationRequest && generationRequest.id) {
        resetGenerationUi(ses, code);
        return;
      }
      if (code === 'resume_unavailable') {
        // #374 (0.9.49): the task could not be continued safely and nothing was started; the history shows its row
        // as the server has it now (with the reason when it is one the row explains).
        resetGenerationUi(ses, null);
        if (isActiveSession(sessionId)) {
          loadChatHistory(ses).then(function () {
            if (!isActiveSession(sessionId)) return;
            appendMessageEl('system', 'Der Auftrag lässt sich gerade nicht sicher fortsetzen.');
            scrollToBottom();
          });
        }
        return;
      }
      if (code === 'turn_deleted') {
        // The question was changed: its old run is no end of the turn the chat shows.
        resetGenerationUi(ses, null);
        if (isActiveSession(sessionId)) {
          appendMessageEl('system', 'Der Auftrag wurde unterbrochen.');
          scrollToBottom();
        }
        return;
      }
      // A code the details know (model_queue_timeout, provider_rate_limited ...) is the reason below it.
      endTurnWithoutAnswer(ses, userMsgId, 'interrupted', runEndReason(code) ? code : null, false);
    });
  }

  function resetGenerationUi(ses, errorMessage) {
    if (!ses) return;
    var sessionId = String(ses.id);
    if (state.generationPollTimers[sessionId]) clearTimeout(state.generationPollTimers[sessionId]);
    delete state.generationPollTimers[sessionId];
    delete state.pendingBySession[sessionId];
    delete state.liveWorkEventsBySession[sessionId];
    clearAgentRun(sessionId);
    if (!isActiveSession(sessionId)) return;
    removeTypingIndicator();
    updateActivePendingUi();
    setStatus(errorMessage ? 'error' : 'online', errorMessage ? 'AKTION FEHLGESCHLAGEN' : 'VERBUNDEN');
    if (errorMessage) generationActionError(errorMessage);
    drainQueuedTurn(sessionId);
  }

  function startGenerationStatusPoll(ses, request) {
    if (!ses || !request || !request.id) return;
    var sessionId = String(ses.id);
    if (state.generationPollTimers[sessionId]) clearTimeout(state.generationPollTimers[sessionId]);
    var pollTimer;
    var statusUnavailableSince = null;

    function schedule(delay) {
      pollTimer = setTimeout(poll, delay);
      state.generationPollTimers[sessionId] = pollTimer;
    }

    function poll() {
      if (state.generationPollTimers[sessionId] !== pollTimer) return;
      var requestId = String(request.id);
      var url = API_BASE + '/console_actions.php?session_id=' + encodeURIComponent(sessionId)
        + '&request_id=' + encodeURIComponent(requestId);
      netJson(url, { timeoutMs: HISTORY_TIMEOUT_MS })
      .then(function (data) {
        if (state.generationPollTimers[sessionId] !== pollTimer) return;
        if (!data || !data.ok || String(data.session_id) !== sessionId
            || String(data.request_id) !== requestId) throw new Error('generation_status_failed');

        if (data.status === 'done' && Number(data.response_message_id) > 0) {
          if (data.mode === 'regenerate' || data.mode === 'edit') {
            variantSelectionForSession(sessionId)[String(Number(data.trigger_message_id) || 0)] =
              Number(data.response_message_id);
          }
          resetGenerationUi(ses, '');
          loadChatHistory(ses).then(scrollToBottom);
          return;
        }
        if (data.status === 'error' || data.status === 'expired') {
          resetGenerationUi(ses, data.error || data.status);
          return;
        }
        if (data.status === 'issued' && !request.stream_retry_started) {
          request.stream_retry_started = true;
          delete state.generationPollTimers[sessionId];
          openStreamForReply(ses, Number(data.trigger_message_id) || 0, request);
          return;
        }
        if (data.status !== 'issued' && data.status !== 'running') throw new Error('generation_status_failed');
        // The server expires generation requests. A reachable running request
        // can still be working after the ordinary chat's client poll budget.
        statusUnavailableSince = null;
        schedule(POLL_FAST_MS);
      })
      .catch(function () {
        if (state.generationPollTimers[sessionId] !== pollTimer) return;
        if (statusUnavailableSince === null) statusUnavailableSince = Date.now();
        if (Date.now() - statusUnavailableSince >= MAX_POLL_ATTEMPTS * POLL_FAST_MS) {
          resetGenerationUi(ses, 'generation_status_failed');
          return;
        }
        schedule(POLL_FAST_MS);
      });
    }

    schedule(0);
  }

  // An image-heavy chat must not rebuild every old image, avatar and work
  // panel just because ONE saved reply replaced its live typing row.
  // Build the verified message off-screen and replace only that row.
  function replaceTypingWithSavedReply(sessionId, responseId) {
    if (!isActiveSession(sessionId) || !state.typingEl
        || state.typingEl.parentNode !== messagesInner) return false;
    var saved = (state.messageCacheBySession[sessionId] || []).find(function (row) {
      return Number(row.id) === Number(responseId);
    });
    if (!saved || !isEmberMsg(saved)) return false;
    var host = messagesInner;
    var draft = document.createElement('div');
    try {
      messagesInner = draft;
      renderMessageRecord(saved);
    } catch (error) {
      console.error('[CoreAI] Final reply render failed:', error);
      return false;
    } finally {
      messagesInner = host;
    }
    if (draft.childNodes.length !== 1) return false;
    try {
      host.replaceChild(draft.firstChild, state.typingEl);
    } catch (error) {
      console.error('[CoreAI] Reply row replacement failed:', error);
      return false;
    }
    state.typingEl = null;
    state.thinkingPanelEl = null;
    state.agentStopEl = null;
    if (chatFollow) chatFollow.refresh();
    return true;
  }

  function finalizeStream(data, ses, userMsgId, generationRequest) {
    var sessionId = String(ses.id);
    if ((data && data.session_id && String(data.session_id) !== sessionId)
        || (data && data.reply_to_id && Number(data.reply_to_id) !== Number(userMsgId))) {
      if (generationRequest && generationRequest.id) startGenerationStatusPoll(ses, generationRequest);
      else startFastPoll(ses, userMsgId);
      return;
    }
    var text     = safeReplyText((data && typeof data.text === 'string') ? data.text : '');
    var thinking = safeThinkingText(
      (data && typeof data.thinking === 'string') ? data.thinking : ''
    );
    var emberId  = (data && data.id) ? (data.id | 0) : 0;
    var browseJobId = (data && data.browse_job_id) ? (data.browse_job_id | 0) : 0;
    var workRunKey = generationRequest && generationRequest.id
      ? String(generationRequest.id) : 'base';
    var savedWork = workEventMerge(data && data.work_events,
      liveWorkForReply(sessionId,Number(userMsgId),workRunKey));
    if (browseJobId <= 0) rememberFinishedRun(sessionId, data && data.agent_run_id);
    if (emberId > 0 && savedWork.length) {
      state.lastCompletedWorkMessageBySession[sessionId] = emberId;
    }
    if (browseJobId <= 0) delete state.pendingBySession[sessionId];
    if (emberId > 0) state.streamedIds[emberId] = true; // Poll darf diese ID nicht doppelt rendern
    if (emberId > 0 && text) {
      mergeSessionMessages(sessionId, [{
        id: emberId,
        session_id: sessionId,
        reply_to_id: Number(userMsgId) || 0,
        character_id: 'ember',
        character_name: state.assistantName || 'Mara',
        message: text,
        is_ember: true,
        thinking_content: thinking,
        work_events: savedWork,
        agent_run: data && /^[a-f0-9]{32}$/.test(String(data.agent_run_id || ''))
          ? {id:String(data.agent_run_id),key:workRunKey,
            task:data && data.agent_task && typeof data.agent_task === 'object'
              ? data.agent_task : null} : null,
        elapsed_ms: data && data.elapsed_ms,
        generation: data && data.generation_mode ? {
          mode: data.generation_mode,
          source_response_id: data.source_response_id || 0
        } : null,
        // 0.6.39 (P20.5): images Mara made in this answer show at once.
        attachments: data && Array.isArray(data.attachments) && data.attachments.length ? data.attachments : null,
        attachment: null,
        created_at: new Date().toISOString()
      }]);
      ses.client_cursor = Math.max(Number(ses.client_cursor) || 0, emberId);
      if (data && (data.generation_mode === 'regenerate' || data.generation_mode === 'edit')) {
        variantSelectionForSession(sessionId)[String(Number(userMsgId) || 0)] = emberId;
      }
    }
    if (emberId > 0 && browseJobId <= 0) {
      delete state.liveWorkEventsBySession[sessionId];
    }
    // A server-confirmed empty response is a terminal failure, not a live
    // operation. There is no saved assistant bubble to replace the typing
    // timeline, so freeze the verified work events and remove the ticker.
    if (emberId <= 0 && browseJobId <= 0) {
      delete state.liveWorkEventsBySession[sessionId];
      // 0.8.80: the question keeps its failed run, so a redraw of the chat shows it as a reload does.
      var failedQuestion = (state.messageCacheBySession[sessionId] || []).find(function (row) {
        return Number(row.id) === Number(userMsgId) && !isEmberMsg(row);
      });
      if (failedQuestion) { // 0.9.26: also without steps, as the history now sends it
        failedQuestion.failed_run = {status: 'failed', error_code: 'empty_response',
          finished_at: new Date().toISOString(), work_events: savedWork};
      }
      if (isActiveSession(sessionId) && state.typingEl) {
        var failedRow = state.typingEl;
        var failedContent = failedRow.querySelector('.msg-content');
        var liveTimeline = state.thinkingPanelEl;
        var verifiedTimeline = window.CoreUIWorkEvents && savedWork.length && !TCI_MODE
          ? window.CoreUIWorkEvents.create({events:savedWork,expanded:true}) : null;
        if (failedContent && liveTimeline && liveTimeline.parentNode && verifiedTimeline) {
          liveTimeline.parentNode.replaceChild(verifiedTimeline,liveTimeline);
        } else if (liveTimeline && liveTimeline.parentNode) {
          liveTimeline.parentNode.removeChild(liveTimeline);
        }
        var failedBubble = failedRow.querySelector('.msg-bubble');
        if (failedBubble) {
          failedBubble.textContent = failedReplyText(sessionId, savedWork, 'failed');
          var liveReason = failedReasonEl(savedWork, 'failed', 'empty_response');
          if (liveReason) failedBubble.parentNode.insertBefore(liveReason, failedBubble.nextSibling);
        }
        failedRow.classList.add('is-failed');
        state.typingEl = null;
        state.thinkingPanelEl = null;
        state.agentStopEl = null;
      }
      updateActivePendingUi();
      if (isActiveSession(sessionId)) {
        setStatus('error','ANTWORT FEHLGESCHLAGEN');
        scrollToBottom();
      }
      drainQueuedTurn(sessionId);
      return;
    }
    if (emberId > Number(ses.last_message_id || 0)) ses.last_message_id = emberId;
    if (insights && isActiveSession(sessionId)) insights.refresh(sessionId);

    if (!isActiveSession(sessionId)) {
      dbLoadSessions().then(renderSessionList).catch(function() {});
      return;
    }

    // The live timeline is part of the typing row. renderHistory() replaces it
    // with the saved reply and the matching immutable work events (no duplicate).

    // Eine gespeicherte Antwort wird aus dem sitzungseigenen Cache neu aufgebaut.
    // Dadurch verwenden Live-Antwort und History exakt denselben sicheren
    // Markdown-, Codeblock- und Aktionsleistenpfad.
    if (state.typingEl && text && emberId > 0 && browseJobId <= 0) {
      // Regeneration changes the selected variant and needs the full grouping
      // pass. Ordinary replies only replace their own typing row.
      if ((data && data.generation_mode) || !replaceTypingWithSavedReply(sessionId, emberId)) {
        if (state.typingEl && state.typingEl.parentNode) state.typingEl.parentNode.removeChild(state.typingEl);
        state.typingEl = null;
        state.thinkingPanelEl = null;
        state.agentStopEl = null;
        renderHistory(ses);
      }
      var finalRow = messagesInner.querySelector('[data-message-id="' + String(emberId) + '"]');
      if (finalRow) showResponseTime(finalRow, sessionId);
      // 0.6.1: read the new answer aloud when the account switched that on.
      if (window.CoreAIVoiceRead) window.CoreAIVoiceRead.onAnswer({ id: emberId, session_id: sessionId });
    } else if (state.typingEl && browseJobId <= 0) {
      var bubble = state.typingEl.querySelector('.msg-bubble');
      if (bubble) {
        if (text) bubble.textContent = text;
        else if (bubble.querySelector('.typing-dots')) bubble.textContent = '\u2026';
      }
      var content = state.typingEl.querySelector('.msg-content');
      if (content && !content.querySelector('.msg-time')) {
        var timeEl = document.createElement('div');
        timeEl.className = 'msg-time';
        var now = new Date();
        timeEl.textContent = now.toLocaleTimeString('de-DE', {hour:'2-digit', minute:'2-digit'})
          + ', ' + now.toLocaleDateString('de-DE', {day:'2-digit', month:'2-digit', year:'2-digit'});
        content.appendChild(timeEl);
        state.typingEl.setAttribute('data-time', now.toISOString());
        showResponseTime(state.typingEl, sessionId); // Antwortzeit voranstellen
      }
      state.typingEl = null;
    }

    if (emberId > 0) dbMarkRead(sessionId, emberId);

    updateActivePendingUi();

    // Browse-Turn: Live-Browser-Fenster öffnen (Phase 3b). Das Ergebnis kommt später per Poll.
    if (browseJobId > 0) {
      // Die FINALE Antwort kommt erst NACH dem Surfen (per Hintergrund-Poll). Bis dahin arbeitet
      // Ember weiter -> Status sichtbar "arbeitet" (amber) lassen, NICHT vorschnell auf grün.
      setStatus('waiting', (state.assistantName || 'Mara').toUpperCase() + ' ANTWORTET\u2026');
      savedWork.forEach(function (event) {
        rememberLiveWorkEvent(sessionId, Number(userMsgId), workRunKey, event);
        var body = state.thinkingPanelEl && state.thinkingPanelEl.querySelector('.work-body');
        if (body) window.CoreUIWorkEvents.add(body, event);
      });
      openBrowseWindow(browseJobId, sessionId, data.browse_show_live === true, Number(userMsgId), workRunKey);
      if (data && data.generation_request) {
        startGenerationStatusPoll(ses, { id: data.generation_request });
      }
    } else {
      setStatus('online', 'VERBUNDEN');
      drainQueuedTurn(sessionId);
    }

    scrollToBottom();
    dbLoadSessions().then(renderSessionList).catch(function() {});
    scheduleBackgroundPoll();
  }

  // ── Live-Browser-Agentenansicht ───────────────────────────
  // Das Browserbild IST die Rechercheflaeche. Technische Schritte erscheinen nur noch
  // als einzeiliger Status. Der Ghost-Cursor bleibt sichtbar; nur echte Playwright-
  // Klickkoordinaten loesen einen Klickimpuls aus.
  // 0.5.77: Waehrend Mara auf ihren Core wartet (Schritte der Art think), zeigt die
  // Ansicht "Mara ueberlegt" mit laufender Zeit und der Cursor liest die Seite mit,
  // statt eingefroren zu wirken. Der Stream setzt nach dem 15-Minuten-Deckel oder
  // einem Netzfehler an der letzten Stelle fort.
  var BROWSE_RECONNECT_MAX = 6;

  // 0.8.56: latest holt nur das neueste Bild (eine eben eingeblendete Ansicht braucht keinen Verlauf).
  function browseStreamUrl(jobId, sessionId, afterFrame, afterStep, visible, latest) {
    return API_BASE + '/console_browse_stream.php?job_id=' + (jobId | 0)
      + '&session_id=' + encodeURIComponent(String(sessionId || ''))
      + '&after_frame=' + Math.max(0, Number(afterFrame) || 0)
      + '&after_step=' + Math.max(0, Number(afterStep) || 0)
      + (visible ? '' : '&steps_only=1')
      + (latest ? '&latest=1' : '');
  }

  function browseThinkLabel(seconds) {
    var s = Math.max(0, Math.floor(Number(seconds) || 0));
    return s < 60 ? s + ' s' : Math.floor(s / 60) + ' min ' + (s % 60) + ' s';
  }

  // 0.8.56: Mara braucht die Person (Anmeldung, Pruefung, Uebernahme). Was die Person eingibt, geht
  // an console_browse_input.php; der Server versiegelt es fuer genau diese Pause des Browsers. Es
  // geht nie an Mara, nie in den Chat, und die Felder der Karte sind gleich nach dem Senden leer.
  var BROWSE_INPUT_KEYS = ['Enter', 'Backspace', 'Delete', 'Escape', 'ArrowUp', 'ArrowDown', 'ArrowLeft',
    'ArrowRight', 'Home', 'End', 'PageUp', 'PageDown'];
  var BROWSE_TEXT_MAX = 200;
  var BROWSE_SCROLL_MAX = 2400;
  // 0.8.57: Auswahl aus dem Passwortmanager (Anmeldekarte und Leiste beim Steuern).
  var BROWSE_PWM_BOX = '<div class="browse-pwm" role="group" aria-label="Passwortmanager" hidden>'
    + '<p class="browse-pwm-head"><strong>Aus deinem Passwortmanager</strong>'
    + '<button type="button" class="browse-pwm-close">Schließen</button></p>'
    + '<ul class="browse-pwm-list"></ul>'
    + '<p class="browse-pwm-state" role="status" hidden></p>'
    + '<div class="browse-pwm-confirm" hidden><p class="browse-pwm-question"></p>'
    + '<button type="button" class="browse-pwm-yes">Freigeben</button>'
    + '<button type="button" class="browse-pwm-no">Abbrechen</button></div>'
    + '</div>';

  function browseWaitLabel(seconds) {
    var s = Math.max(0, Math.floor(Number(seconds) || 0));
    return 'noch ' + Math.floor(s / 60) + ':' + (s % 60 < 10 ? '0' : '') + (s % 60);
  }

  function browseFieldLabel(field) {
    var label = String((field && field.label) || '').trim();
    if (label) return label;
    var type = String((field && field.type) || 'text');
    if (type === 'password') return 'Passwort';
    if (type === 'email') return 'E-Mail-Adresse';
    if (type === 'username') return 'Benutzername';
    if (type === 'tel') return 'Telefonnummer';
    return 'Eingabe';
  }

  function browseVerifyText(wait) {
    var host = String((wait && wait.host) || '') || 'Die Seite';
    if (wait && wait.reason === 'code') return host + ' fragt nach einem Bestätigungscode.';
    if (wait && wait.reason === 'passkey') return host + ' möchte einen Passkey.';
    return host + ' möchte prüfen, ob hier ein Mensch ist.';
  }

  function browseInputError(error) {
    var code = String((error && error.message) || '');
    if (code === 'browse_not_waiting' || code === 'browse_job_not_found') return 'Die Pause ist schon vorbei.';
    if (code === 'browse_not_allowed') return 'Der Browser ist für dein Konto nicht freigegeben.';
    if (code === 'browse_input_backlog') return 'Zu viele Eingaben auf einmal. Einen Moment, bitte.';
    if (code === 'browse_remember_not_allowed') return 'Gäste können keine Anmeldung speichern.';
    return 'Das kam nicht an. Bitte versuche es noch einmal.';
  }

  // 0.8.94: Mara's browser changes things on a website only with the person's say. The server keeps
  // every answer (api/console_browse_write.php); a confirmation counts once, for exactly what the
  // card shows, and is sealed for the browser of this pause.
  var BROWSE_WRITE_VERBS = {submit: 'Absenden', publish: 'Veröffentlichen', send: 'Senden', save: 'Speichern',
    'delete': 'Löschen', upload: 'Hochladen', accept: 'Zustimmen'};
  var BROWSE_WRITE_ARM_MS = 1000;

  function browseWriteTitle(wait) {
    var host = String((wait && wait.host) || '') || 'dieser Seite';
    if (!wait || wait.kind !== 'write_commit') return 'Änderungen auf ' + host + ' erlauben?';
    return (BROWSE_WRITE_VERBS[wait.action] || 'Ausführen') + ' auf ' + host + '?';
  }

  function browseWriteError(error) {
    var code = String((error && error.message) || '');
    if (code === 'browse_write_not_waiting' || code === 'browse_job_not_found') return 'Diese Anfrage ist schon vorbei.';
    if (code === 'browse_write_expired') return 'Diese Anfrage ist abgelaufen. Nichts wurde ausgeführt.';
    if (code === 'browse_write_site_gone') return 'Die Erlaubnis für diese Seite ist vorbei. Nichts wurde ausgeführt.';
    if (code === 'browse_write_not_allowed') return 'Dieser Auftrag darf nichts ändern.';
    if (code === 'browse_handoff_unavailable' || code === 'browse_write_migration_required') {
      return 'Die sichere Übergabe ist gerade nicht verfügbar. Nichts wurde ausgeführt.';
    }
    return browseInputError(error);
  }

  function postBrowseWrite(jobId, sessionId, seq, body) {
    var payload = {session_id: String(sessionId || ''), job_id: jobId | 0, seq: seq | 0};
    Object.keys(body || {}).forEach(function (key) { payload[key] = body[key]; });
    return fetch(API_BASE + '/console_browse_write.php', {
      method: 'POST',
      credentials: 'include',
      cache: 'no-store',
      headers: {'Content-Type': 'application/json', 'X-CoreUI-CSRF': state.csrfToken},
      body: JSON.stringify(payload)
    }).then(function (response) {
      return response.json().catch(function () { return {}; }).then(function (data) {
        if (!response.ok || !data || !data.ok) throw new Error((data && data.error) || ('HTTP ' + response.status));
        return data;
      });
    });
  }

  // 0.8.57: Antworten des Passwortmanagers auf der Anmeldekarte.
  function browsePwmError(error, host) {
    var code = String((error && error.message) || '');
    var known = {
      pwm_locked: 'Der Passwortmanager ist gesperrt. Entsperre ihn und versuche es noch einmal.',
      pwm_unreachable: 'Der Passwortmanager ist nicht erreichbar.',
      pwm_auth: 'Der Passwortmanager hat den Zugang abgelehnt. Prüfe das Token unter Einstellungen, Passwörter.',
      pwm_bad_answer: 'Der Passwortmanager hat unerwartet geantwortet.',
      pwm_token_lost: 'Das Token des Passwortmanagers lässt sich nicht mehr öffnen. Verbinde ihn neu.',
      pwm_entry_not_found: 'Diesen Eintrag gibt es nicht mehr.',
      pwm_entry_wrong_site: 'Dieser Eintrag gehört nicht zu ' + (host || 'dieser Seite') + '.',
      pwm_entry_empty: 'Der Eintrag hat keine passenden Angaben für diese Felder.',
      pwm_no_code: 'Dieser Eintrag hat keinen Einmalcode.',
      pwm_no_site: 'Für diese Seite gibt es keine Einträge.',
      pwm_endpoint_private: 'Die Adresse des Passwortmanagers ist für dein Konto nicht freigegeben.',
      pwm_endpoint_insecure: 'Der Passwortmanager braucht eine HTTPS-Adresse.',
      pwm_endpoint_unresolved: 'Die Adresse des Passwortmanagers ist unbekannt.',
      pwm_not_found: 'Diese Verbindung gibt es nicht mehr.'
    };
    if (known[code]) return known[code];
    return browseInputError(error);
  }

  function postBrowsePwm(jobId, sessionId, seq, body) {
    var payload = {session_id: String(sessionId || ''), job_id: jobId | 0, seq: seq | 0};
    Object.keys(body || {}).forEach(function (key) { payload[key] = body[key]; });
    return fetch(API_BASE + '/console_browse_pwm.php', {
      method: 'POST',
      credentials: 'include',
      cache: 'no-store',
      headers: {'Content-Type': 'application/json', 'X-CoreUI-CSRF': state.csrfToken},
      body: JSON.stringify(payload)
    }).then(function (response) {
      return response.json().catch(function () { return {}; }).then(function (data) {
        if (!response.ok || !data || !data.ok) throw new Error((data && data.error) || ('HTTP ' + response.status));
        return data;
      });
    });
  }

  function postBrowseInput(jobId, sessionId, seq, body) {
    var payload = {session_id: String(sessionId || ''), job_id: jobId | 0, seq: seq | 0};
    Object.keys(body || {}).forEach(function (key) { payload[key] = body[key]; });
    return fetch(API_BASE + '/console_browse_input.php', {
      method: 'POST',
      credentials: 'include',
      cache: 'no-store',
      headers: {'Content-Type': 'application/json', 'X-CoreUI-CSRF': state.csrfToken},
      body: JSON.stringify(payload)
    }).then(function (response) {
      return response.json().catch(function () { return {}; }).then(function (data) {
        if (!response.ok || !data || !data.ok) throw new Error((data && data.error) || ('HTTP ' + response.status));
        return data;
      });
    });
  }

  function openBrowseWindow(jobId, sessionId, showLive, turnId, runKey) {
    var current = state.liveBrowse;
    if (current && current.jobId === jobId && current.sessionId === sessionId
        && current.panel.isConnected) return;
    if (current) current.close();
    showTypingIndicator();
    var content = state.typingEl.querySelector('.msg-content');
    var visible = showLive && uiPreferences.showLiveBrowser !== false;
    var panel = visible ? buildBrowsePanel(content) : document.createElement('div');
    if (!visible) {
      panel.hidden = true;
      content.appendChild(panel);
    }
    var assistant   = state.assistantName || 'Mara';
    // 0.8.56: die Teile der Karte werden neu gebunden, wenn eine ausgeblendete Ansicht erscheint,
    // weil Mara die Person braucht.
    var head, urlLabel, status, shot, placeholder, placeholderText, cursor, think, sizeButton, stage;
    var thinkText, thinkTime;
    var loginBox, loginForm, loginFields, loginSite, loginTitle, loginNote, loginState, loginGo, loginSelf, loginSkip;
    var veil, veilText, steerBar, steerForm, steerText, steerSkip, steerDone, steerState;
    var loginKeep, loginRemember, loginPwm, loginOwn, loginOwnText, steerKeep, steerRemember, steerCode;
    var writeBox, writeTitle, writePage, writeText, writeTarget, writeLabel, writeFields, writeYes, writeNo, writeStop;
    var writeArmed = 0;       // 0.8.94: a confirmation counts only after the card was visible a moment
    // 0.5.79: kompakt im Chat, auf Wunsch gross. 0.8.55: gross heisst ueber dem Chat (wie in der
    // Vorlage). Die Karte selbst wandert in die Ebene und danach an ihren Platz zurueck, so bleiben
    // Stream, Bilder und Cursor dieselben.
    var overlay = null;
    var home = null;
    var focusBefore = null;
    function onOverlayKey(event) {
      // 0.8.56: waehrend die Person steuert, gehoert Escape der Seite; schliessen geht ueber den Knopf.
      if (event.key === 'Escape' && !steering) { event.preventDefault(); setExpanded(false); }
    }
    function stageRole() {
      if (!stage) return;
      var big = panel.classList.contains('expanded');
      if (!big && veil && !veil.hidden) {
        // Die Knoepfe von "Aktion erforderlich" liegen im Bild: das Bild selbst ist dann kein Knopf.
        stage.removeAttribute('role');
        stage.removeAttribute('tabindex');
        stage.removeAttribute('aria-label');
      } else if (!big) {
        stage.setAttribute('role', 'button');
        stage.setAttribute('tabindex', '0');
        stage.setAttribute('aria-label', 'Browser groß anzeigen');
      } else if (steering) {
        stage.setAttribute('role', 'application');
        stage.setAttribute('tabindex', '0');
        stage.setAttribute('aria-label', 'Browser steuern: ins Bild klicken, tippen, mit dem Mausrad scrollen');
      } else {
        stage.removeAttribute('role');
        stage.removeAttribute('tabindex');
        stage.removeAttribute('aria-label');
      }
    }
    function setExpanded(big) {
      if (big === panel.classList.contains('expanded')) return;
      // Before the preview loses its tab stop below (that would move the focus to the page).
      if (big) focusBefore = document.activeElement;
      panel.classList.toggle('expanded', big);
      if (sizeButton) {
        sizeButton.textContent = big ? '⤡' : '⤢';
        sizeButton.title = big ? 'Kleiner anzeigen' : 'Größer anzeigen';
        sizeButton.setAttribute('aria-label', sizeButton.title);
        sizeButton.setAttribute('aria-pressed', big ? 'true' : 'false');
      }
      stageRole();
      if (big) {
        home = document.createComment('browse-live');
        if (panel.parentNode) panel.parentNode.insertBefore(home, panel);
        overlay = document.createElement('div');
        overlay.className = 'browse-live-overlay';
        overlay.setAttribute('role', 'dialog');
        overlay.setAttribute('aria-modal', 'true');
        overlay.setAttribute('aria-label', 'Browser von ' + assistant);
        overlay.addEventListener('click', function (event) {
          if (event.target === overlay) setExpanded(false);
        });
        overlay.appendChild(panel);
        document.body.appendChild(overlay);
        document.addEventListener('keydown', onOverlayKey);
        if (steering && stage) stage.focus();
        else if (sizeButton) sizeButton.focus();
        return;
      }
      steerOpened = false;
      document.removeEventListener('keydown', onOverlayKey);
      // Zurueck an den Platz im Chat; ist die Zeile inzwischen ersetzt, endet die Karte hier.
      if (home && home.parentNode) home.parentNode.replaceChild(panel, home);
      else if (panel.parentNode) panel.parentNode.removeChild(panel);
      if (overlay && overlay.parentNode) overlay.parentNode.removeChild(overlay);
      overlay = null;
      home = null;
      if (focusBefore && focusBefore.isConnected && typeof focusBefore.focus === 'function') focusBefore.focus();
      focusBefore = null;
    }
    function bindPanel() {
      head            = panel.querySelector('.browse-live-state');
      urlLabel        = panel.querySelector('.browse-live-url');
      status          = panel.querySelector('.browse-live-status');
      shot            = panel.querySelector('.browse-live-shot');
      placeholder     = panel.querySelector('.browse-live-placeholder');
      placeholderText = panel.querySelector('.browse-live-placeholder strong');
      cursor          = panel.querySelector('.browse-ghost-cursor');
      think           = panel.querySelector('.browse-live-think');
      sizeButton      = panel.querySelector('.browse-live-size');
      stage           = panel.querySelector('.browse-live-stage');
      thinkText       = panel.querySelector('.browse-think-text');
      thinkTime       = panel.querySelector('.browse-think-time');
      loginBox        = panel.querySelector('.browse-live-login');
      loginForm       = panel.querySelector('.browse-login-form');
      loginFields     = panel.querySelector('.browse-login-fields');
      loginSite       = panel.querySelector('.browse-login-site');
      loginTitle      = panel.querySelector('.browse-login-title');
      loginNote       = panel.querySelector('.browse-login-note');
      loginState      = panel.querySelector('.browse-login-state');
      loginGo         = panel.querySelector('.browse-login-go');
      loginSelf       = panel.querySelector('.browse-login-self');
      loginSkip       = panel.querySelector('.browse-login-skip');
      veil            = panel.querySelector('.browse-live-veil');
      veilText        = panel.querySelector('.browse-veil-text');
      steerBar        = panel.querySelector('.browse-live-steer');
      steerForm       = panel.querySelector('.browse-steer-form');
      steerText       = panel.querySelector('.browse-steer-text');
      steerSkip       = panel.querySelector('.browse-steer-skip');
      steerDone       = panel.querySelector('.browse-steer-done');
      steerState      = panel.querySelector('.browse-steer-state');
      loginKeep       = panel.querySelector('.browse-login-keep');
      loginRemember   = panel.querySelector('.browse-login-remember');
      loginPwm        = panel.querySelector('.browse-login-pwm');
      loginOwn        = panel.querySelector('.browse-login-own');
      loginOwnText    = panel.querySelector('.browse-login-own-text');
      steerKeep       = panel.querySelector('.browse-steer-keep');
      steerRemember   = panel.querySelector('.browse-steer-remember');
      steerCode       = panel.querySelector('.browse-steer-code');
      writeBox        = panel.querySelector('.browse-live-write');
      writeTitle      = panel.querySelector('.browse-write-title');
      writePage       = panel.querySelector('.browse-write-page');
      writeText       = panel.querySelector('.browse-write-text');
      writeTarget     = panel.querySelector('.browse-write-target');
      writeLabel      = panel.querySelector('.browse-write-label');
      writeFields     = panel.querySelector('.browse-write-fields');
      writeYes        = panel.querySelector('.browse-write-yes');
      writeNo         = panel.querySelector('.browse-write-no');
      writeStop       = panel.querySelector('.browse-write-stop');
      if (writeYes) writeYes.addEventListener('click', function () {
        decideWrite(waitNow && waitNow.kind === 'write_commit' ? 'confirm' : 'allow');
      });
      if (writeNo) writeNo.addEventListener('click', function () { decideWrite('deny'); });
      if (writeStop) writeStop.addEventListener('click', function () { decideWrite('stop'); });
      if (sizeButton) sizeButton.addEventListener('click', function (event) {
        if (event && event.stopPropagation) event.stopPropagation();
        setExpanded(!panel.classList.contains('expanded'));
      });
      // Ein Tipp auf die Vorschau oeffnet sie gross (Enter und Leertaste ebenso). 0.8.56: gross und
      // waehrend die Person steuert, geht der Klick an die Seite.
      if (stage) {
        stage.addEventListener('click', function (event) {
          if (!panel.classList.contains('expanded')) { setExpanded(true); return; }
          if (steering) steerClick(event);
        });
        stage.addEventListener('keydown', function (event) {
          if (!panel.classList.contains('expanded')) {
            if (event.key === 'Enter' || event.key === ' ') {
              event.preventDefault();
              setExpanded(true);
            }
            return;
          }
          if (steering) steerKey(event);
        });
        stage.addEventListener('wheel', function (event) {
          if (steering && panel.classList.contains('expanded')) steerWheel(event);
        }, {passive: false});
      }
      if (loginForm) loginForm.addEventListener('submit', sendLogin);
      if (loginSelf) loginSelf.addEventListener('click', startSteering);
      if (loginSkip) loginSkip.addEventListener('click', function () { sendPerson({kind: 'skip'}, assistant + ' macht ohne Anmeldung weiter …'); });
      var veilGo = panel.querySelector('.browse-veil-go');
      var veilSkip = panel.querySelector('.browse-veil-skip');
      if (veilGo) veilGo.addEventListener('click', function (event) { event.stopPropagation(); startSteering(); });
      if (veilSkip) veilSkip.addEventListener('click', function (event) {
        event.stopPropagation();
        sendPerson({kind: 'skip'}, assistant + ' macht ohne diese Prüfung weiter …');
      });
      if (veil) veil.addEventListener('keydown', function (event) { event.stopPropagation(); });
      if (steerForm) steerForm.addEventListener('submit', function (event) {
        event.preventDefault();
        var text = steerText ? String(steerText.value || '') : '';
        if (steerText) steerText.value = '';
        if (text) sendSteer({kind: 'text', text: text.slice(0, BROWSE_TEXT_MAX)});
        else if (steerText) steerText.focus();
      });
      Array.prototype.forEach.call(panel.querySelectorAll('[data-browse-key]'), function (button) {
        button.addEventListener('click', function () {
          flushTyped();
          sendSteer({kind: 'key', key: button.getAttribute('data-browse-key')});
        });
      });
      Array.prototype.forEach.call(panel.querySelectorAll('[data-browse-scroll]'), function (button) {
        button.addEventListener('click', function () {
          sendSteer({kind: 'scroll', dy: Number(button.getAttribute('data-browse-scroll')) || 0});
        });
      });
      if (steerSkip) steerSkip.addEventListener('click', function () {
        flushTyped();
        sendPerson({kind: 'skip'}, waitNow && waitNow.kind === 'verify'
          ? assistant + ' macht ohne diese Prüfung weiter …' : assistant + ' macht ohne Anmeldung weiter …');
      });
      if (steerDone) steerDone.addEventListener('click', function () {
        flushTyped();
        var keep = !!(waitNow && waitNow.remember && steerRemember && steerRemember.checked);
        sendPerson(keep ? {kind: 'done', remember: true} : {kind: 'done'}, 'Du gibst die Kontrolle zurück …');
      });
      // 0.8.57: Passwortmanager (Anmeldung fuellen, Einmalcode) und die Rueckfrage zum CoreAI-Passwort.
      if (loginPwm) loginPwm.addEventListener('click', function () { openPwm('fill'); });
      if (steerCode) steerCode.addEventListener('click', function () { flushTyped(); openPwm('code'); });
      Array.prototype.forEach.call(panel.querySelectorAll('.browse-pwm-close'), function (button) {
        button.addEventListener('click', closePwm);
      });
      Array.prototype.forEach.call(panel.querySelectorAll('.browse-pwm-no'), function (button) {
        button.addEventListener('click', function () { pwmChoice = null; renderPwm(); });
      });
      Array.prototype.forEach.call(panel.querySelectorAll('.browse-pwm-yes'), function (button) {
        button.addEventListener('click', approvePwm);
      });
      var ownYes = panel.querySelector('.browse-login-own-yes');
      var ownNo = panel.querySelector('.browse-login-own-no');
      if (ownYes) ownYes.addEventListener('click', function () { submitLogin(true); });
      if (ownNo) ownNo.addEventListener('click', function () {
        pendingLogin = null;
        if (loginOwn) loginOwn.hidden = true;
        setPersonBusy(false);
        showPersonState('Nicht gesendet.', false);
      });
    }

    // 0.8.56: die Pause, die die Karte gerade zeigt (oeffentliche Daten: Seite, Feldnamen, Restzeit).
    var waitNow = null;
    var steering = false;     // die Person steuert das Bild ("Verifizierung abschließen", "Selbst steuern")
    var steerOpened = false;  // die grosse Ansicht ging fuers Steuern auf und schliesst danach wieder
    var waitUntil = 0;
    var waitTimer = null;
    var personBusy = false;
    var inputChain = Promise.resolve();
    var typed = '';
    var typedTimer = null;
    var wheelDy = 0;
    var wheelTimer = null;
    var frameW = 1280;
    var latestOnly = false;   // nach dem Einblenden: nur das neueste Bild, nicht den ganzen Verlauf
    var pendingLogin = null;  // 0.8.57: nur bis zur Antwort, falls die Person ihr CoreAI-Passwort bestaetigen soll
    var pwmMode = '';         // 'fill' (Anmeldekarte) oder 'code' (waehrend die Person steuert)
    var pwmEntries = [];
    var pwmChoice = null;

    function tickWait() {
      var left = Math.max(0, Math.round((waitUntil - Date.now()) / 1000));
      Array.prototype.forEach.call(panel.querySelectorAll('.browse-wait-time'), function (el) {
        el.textContent = browseWaitLabel(left);
      });
    }

    // In der Reihenfolge, in der die Person handelt (Text vor Enter).
    function send(body) {
      var seq = waitNow ? Number(waitNow.seq) || 0 : 0;
      var job = inputChain.then(function () { return postBrowseInput(jobId, sessionId, seq, body); });
      inputChain = job.catch(function () {});
      return job;
    }

    function showPersonState(text, warn) {
      Array.prototype.forEach.call(panel.querySelectorAll('.browse-person-state'), function (el) {
        el.textContent = text || '';
        el.hidden = !text;
        el.classList.toggle('warn', !!warn);
      });
    }

    function setPersonBusy(flag) {
      personBusy = !!flag;
      panel.classList.toggle('person-busy', personBusy);
      Array.prototype.forEach.call(panel.querySelectorAll(
        '.browse-live-login button, .browse-live-login input, .browse-live-veil button, .browse-live-steer button, .browse-live-steer input'
        + ', .browse-live-write button'
      ), function (el) { el.disabled = personBusy; });
      if (!personBusy && writeYes && Date.now() < writeArmed) writeYes.disabled = true;
    }

    // Klicks, Tasten, Text und Scrollen, waehrend die Person steuert. Eine abgelaufene Pause meldet
    // der Stream selbst, dafuer braucht es keinen Hinweis.
    function sendSteer(body) {
      if (!waitNow || !steering || personBusy) return;
      send(body).catch(function (error) {
        var code = String((error && error.message) || '');
        if (code !== 'browse_not_waiting') showPersonState(browseInputError(error), true);
      });
    }

    // Anmelden, ohne Anmeldung weiter, Kontrolle zurueckgeben: danach wartet die Karte auf Mara.
    function sendPerson(body, busyText) {
      if (!waitNow || personBusy) return;
      setPersonBusy(true);
      showPersonState(busyText, false);
      send(body).catch(function (error) {
        setPersonBusy(false);
        showPersonState(browseInputError(error), true);
      });
    }

    // 0.8.94: the write card. Site, page, button and field contents come from the page: text, never
    // markup, and never translated.
    function clearWrite() {
      writeArmed = 0;
      if (writeFields) { writeFields.textContent = ''; writeFields.hidden = true; }
      if (writeLabel) writeLabel.textContent = '';
      if (writeTarget) writeTarget.hidden = true;
    }

    function fillWrite(d) {
      clearWrite();
      var commit = d.kind === 'write_commit';
      var host = String(d.host || '');
      if (writeTitle) writeTitle.textContent = browseWriteTitle(d);
      if (writePage) writePage.textContent = String(d.page || d.origin || '');
      if (writeText) {
        writeText.textContent = commit
          ? assistant + ' führt das genau einmal aus, nur mit diesem Inhalt.'
          : assistant + ' möchte auf ' + (host || 'dieser Seite') + ' Felder ausfüllen und Auswahlen treffen. Was andere sehen'
            + ' (Absenden, Veröffentlichen, Löschen), bestätigst du jedes Mal einzeln. Die Erlaubnis gilt nur für diese Seite'
            + ' und höchstens 30 Minuten.';
      }
      if (writeTarget && writeLabel && commit && d.label) {
        writeLabel.textContent = String(d.label);
        writeTarget.hidden = false;
      }
      var fields = commit && Array.isArray(d.fields) ? d.fields : [];
      if (writeFields && fields.length) {
        fields.forEach(function (field) {
          var item = document.createElement('li');
          var said = document.createElement('span');
          said.setAttribute('data-no-translate', '');
          var name = document.createElement('strong');
          name.textContent = String(field.label || '') || '·';
          var value = document.createElement('span');
          value.className = 'browse-write-value';
          var preview = String(field.preview || '');
          value.textContent = preview || '(leer)';
          said.appendChild(name);
          said.appendChild(value);
          item.appendChild(said);
          var length = Number(field.length) || 0;
          if (length > preview.length) {
            var more = document.createElement('small');
            more.textContent = length + ' Zeichen insgesamt';
            item.appendChild(more);
          }
          writeFields.appendChild(item);
        });
        writeFields.hidden = false;
      }
      if (writeYes) writeYes.textContent = commit ? (BROWSE_WRITE_VERBS[d.action] || 'Ausführen') : 'Erlauben';
      if (writeNo) writeNo.textContent = commit ? 'Nicht ausführen' : 'Nicht erlauben';
      if (writeStop) writeStop.hidden = !commit;
      // A double click on the site card must not land on the confirmation that appears in its place.
      writeArmed = Date.now() + BROWSE_WRITE_ARM_MS;
      if (writeYes) {
        writeYes.disabled = true;
        var seq = Number(d.seq) || 0;
        setTimeout(function () {
          if (waitNow && Number(waitNow.seq) === seq && !personBusy && writeYes) writeYes.disabled = false;
        }, BROWSE_WRITE_ARM_MS + 20);
      }
    }

    function decideWrite(decision) {
      var d = waitNow;
      if (!d || personBusy || (d.kind !== 'write_site' && d.kind !== 'write_commit')) return;
      if ((decision === 'allow' || decision === 'confirm') && Date.now() < writeArmed) return;
      var busy = {
        allow: 'Erlaubt. ' + assistant + ' bereitet die Änderungen vor …',
        confirm: 'Bestätigt. ' + assistant + ' führt es genau einmal aus …',
        stop: 'Schreiben beendet. ' + assistant + ' ändert in diesem Auftrag nichts mehr …'
      }[decision] || (d.kind === 'write_commit'
        ? 'Nicht ausgeführt. ' + assistant + ' macht ohne diese Änderung weiter …'
        : 'Nicht erlaubt. ' + assistant + ' ändert hier nichts …');
      setPersonBusy(true);
      showPersonState(busy, false);
      postBrowseWrite(jobId, sessionId, Number(d.seq) || 0, {write_id: Number(d.write_id) || 0, decision: decision})
        .catch(function (error) {
          setPersonBusy(false);
          showPersonState(browseWriteError(error), true);
        });
    }

    function clearLogin() {
      if (!loginFields) return;
      Array.prototype.forEach.call(loginFields.querySelectorAll('input'), function (input) { input.value = ''; });
      loginFields.textContent = '';
    }

    // Die Felder der Seite, wie der Browser sie gefunden hat. Namen sind Text, nie Markup.
    function fillLogin(d) {
      clearLogin();
      var host = String(d.host || '');
      if (loginSite) loginSite.textContent = host ? host.replace(/^www\./i, '').charAt(0).toUpperCase() : '◇';
      if (loginTitle) loginTitle.textContent = host ? 'Bei ' + host + ' anmelden' : 'Anmeldung';
      if (loginNote) {
        loginNote.hidden = d.note !== 'again';
        loginNote.textContent = d.note === 'again' ? 'Die letzte Anmeldung hat nicht geklappt. Prüfe deine Angaben.' : '';
      }
      var named = false;
      (Array.isArray(d.fields) ? d.fields : []).forEach(function (field) {
        var n = String((field && field.n) || '');
        if (!/^[1-9]$/.test(n) || !loginFields) return;
        var type = String(field.type || 'text');
        // 0.8.57: das Geraet darf die Karte ausfuellen (Benutzername, Passwort).
        var fill = 'off';
        if (type === 'password') fill = 'current-password';
        else if (!named && (type === 'email' || type === 'username' || type === 'text')) { fill = 'username'; named = true; }
        else if (type === 'tel') fill = 'tel';
        var row = document.createElement('label');
        row.className = 'browse-login-field';
        var caption = document.createElement('span');
        caption.textContent = browseFieldLabel(field);
        var input = document.createElement('input');
        input.type = type === 'password' ? 'password' : type === 'email' ? 'email' : type === 'tel' ? 'tel' : 'text';
        input.setAttribute('data-browse-field', n);
        input.setAttribute('autocomplete', fill);
        if (fill === 'username' || fill === 'current-password') input.name = fill === 'username' ? 'username' : 'password';
        input.setAttribute('autocapitalize', 'off');
        input.setAttribute('autocorrect', 'off');
        input.spellcheck = false;
        input.maxLength = 512;
        row.appendChild(caption);
        row.appendChild(input);
        loginFields.appendChild(row);
      });
      if (loginGo) loginGo.hidden = !(loginFields && loginFields.children.length);
      if (loginKeep) loginKeep.hidden = !d.remember;
      if (loginRemember) loginRemember.checked = false;
      if (loginPwm) loginPwm.hidden = !(Number(d.managers) > 0 && loginFields && loginFields.children.length);
      if (loginOwn) loginOwn.hidden = true;
      pendingLogin = null;
      closePwm();
    }

    function sendLogin(event) {
      if (event) event.preventDefault();
      if (!waitNow || waitNow.kind !== 'login' || steering || personBusy || !loginFields) return;
      var inputs = loginFields.querySelectorAll('input[data-browse-field]');
      var fields = {};
      var filled = false;
      Array.prototype.forEach.call(inputs, function (input) {
        fields[input.getAttribute('data-browse-field')] = String(input.value || '');
        if (input.value !== '') filled = true;
      });
      if (!filled) {
        if (inputs.length) inputs[0].focus();
        return;
      }
      // Die Werte bleiben nicht in der Seite: gleich leeren, gesendet wird nur dieses eine Mal (0.8.57:
      // bis zur Antwort im Speicher, falls die Person ihr CoreAI-Passwort erst bestaetigen soll).
      Array.prototype.forEach.call(inputs, function (input) { input.value = ''; });
      pendingLogin = {fields: fields, remember: !!(waitNow.remember && loginRemember && loginRemember.checked)};
      fields = null;
      submitLogin(false);
    }

    function submitLogin(ownPasswordOk) {
      if (!waitNow || !pendingLogin) return;
      var body = {kind: 'login', fields: pendingLogin.fields};
      if (pendingLogin.remember) body.remember = true;
      if (ownPasswordOk) body.own_password_ok = true;
      if (loginOwn) loginOwn.hidden = true;
      setPersonBusy(true);
      showPersonState('Übergebe die Anmeldung an den Browser …', false);
      send(body).then(function () {
        pendingLogin = null;
      }, function (error) {
        var code = String((error && error.message) || '');
        setPersonBusy(false);
        if (code === 'browse_login_own_password' && !ownPasswordOk && loginOwn) {
          if (loginOwnText) loginOwnText.textContent = 'Das ist dein CoreAI-Passwort. Soll es wirklich an '
            + (String(waitNow && waitNow.host || '') || 'diese Seite') + ' gehen?';
          loginOwn.hidden = false;
          showPersonState('', false);
          var yes = panel.querySelector('.browse-login-own-yes');
          if (yes) yes.focus();
          return;
        }
        pendingLogin = null;
        showPersonState(browseInputError(error), true);
      });
      body = null;
    }

    // 0.8.57: Eintraege des Passwortmanagers fuer die Seite dieser Pause; gelesen wird ein Eintrag erst,
    // wenn die Person ihn freigibt, und er geht verschluesselt direkt an den Browser.
    function pwmBox() {
      return panel.querySelector(pwmMode === 'code' ? '.browse-live-steer .browse-pwm' : '.browse-live-login .browse-pwm');
    }

    function closePwm() {
      pwmMode = '';
      pwmEntries = [];
      pwmChoice = null;
      Array.prototype.forEach.call(panel.querySelectorAll('.browse-pwm'), function (box) {
        box.hidden = true;
        var list = box.querySelector('.browse-pwm-list');
        if (list) list.textContent = '';
      });
    }

    function pwmState(text, warn) {
      var box = pwmBox();
      var el = box && box.querySelector('.browse-pwm-state');
      if (!el) return;
      el.textContent = text || '';
      el.hidden = !text;
      el.classList.toggle('warn', !!warn);
    }

    function renderPwm() {
      var box = pwmBox();
      if (!box) return;
      var list = box.querySelector('.browse-pwm-list');
      var confirmBox = box.querySelector('.browse-pwm-confirm');
      var question = box.querySelector('.browse-pwm-question');
      if (list) {
        list.textContent = '';
        pwmEntries.forEach(function (entry, index) {
          var item = document.createElement('li');
          var button = document.createElement('button');
          button.type = 'button';
          button.className = 'browse-pwm-entry';
          var title = document.createElement('strong');
          title.textContent = String(entry.title || '');
          var meta = document.createElement('small');
          meta.textContent = [String(entry.account || ''), String(entry.manager_name || '')].filter(Boolean).join(' · ');
          button.appendChild(title);
          button.appendChild(meta);
          button.setAttribute('aria-pressed', pwmChoice === index ? 'true' : 'false');
          button.addEventListener('click', function () { pwmChoice = index; renderPwm(); });
          item.appendChild(button);
          list.appendChild(item);
        });
      }
      var chosen = pwmChoice !== null ? pwmEntries[pwmChoice] : null;
      if (confirmBox) confirmBox.hidden = !chosen;
      if (question && chosen) {
        var host = String(waitNow && waitNow.host || '') || 'diese Seite';
        question.textContent = pwmMode === 'code'
          ? 'Den aktuellen Code von „' + chosen.title + '“ in die Seite tippen? Klicke vorher in das Code-Feld.'
          : 'Anmeldung bei ' + host + ' mit „' + chosen.title + '“ ausfüllen? Die Werte gehen verschlüsselt direkt an den Browser.';
        var yes = confirmBox.querySelector('.browse-pwm-yes');
        if (yes) yes.focus();
      }
    }

    function openPwm(mode) {
      if (!waitNow || personBusy) return;
      closePwm();
      pwmMode = mode;
      var box = pwmBox();
      if (!box) return;
      box.hidden = false;
      var host = String(waitNow.host || '') || 'diese Seite';
      pwmState('Suche Einträge für ' + host + ' …', false);
      var seq = Number(waitNow.seq) || 0;
      postBrowsePwm(jobId, sessionId, seq, {action: 'list'}).then(function (data) {
        if (pwmMode !== mode || !waitNow || Number(waitNow.seq) !== seq) return;
        pwmEntries = Array.isArray(data.entries) ? data.entries : [];
        var problems = (Array.isArray(data.problems) ? data.problems : []).map(function (problem) {
          return String(problem.manager_name || 'Passwortmanager') + ': ' + browsePwmError(new Error(String(problem.error || '')), host);
        });
        renderPwm();
        var text = pwmEntries.length ? '' : 'Keine Einträge für ' + host + '.';
        pwmState([text].concat(problems).filter(Boolean).join(' '), problems.length > 0 && !pwmEntries.length);
      }, function (error) {
        if (pwmMode === mode) pwmState(browsePwmError(error, host), true);
      });
    }

    function approvePwm() {
      var chosen = pwmChoice !== null ? pwmEntries[pwmChoice] : null;
      if (!waitNow || !chosen || personBusy) return;
      var mode = pwmMode;
      var host = String(waitNow.host || '');
      var body = {action: mode === 'code' ? 'code' : 'fill', manager: Number(chosen.manager) || 0, ref: String(chosen.ref || '')};
      if (mode !== 'code' && waitNow.remember && loginRemember && loginRemember.checked) body.remember = true;
      var seq = Number(waitNow.seq) || 0;
      if (mode !== 'code') {
        setPersonBusy(true);
        showPersonState('Übergebe die Anmeldung an den Browser …', false);
      }
      closePwm();
      var job = inputChain.then(function () { return postBrowsePwm(jobId, sessionId, seq, body); });
      inputChain = job.catch(function () {});
      job.then(function () {
        if (mode === 'code') showPersonState('Code an die Seite übergeben.', false);
      }, function (error) {
        if (mode !== 'code') setPersonBusy(false);
        showPersonState(browsePwmError(error, host), true);
      });
    }

    function startSteering(event) {
      if (event && event.preventDefault) event.preventDefault();
      if (!waitNow || personBusy) return;
      if (waitNow.kind === 'login') {
        clearLogin();
        send({kind: 'takeover'}).catch(function (error) { showPersonState(browseInputError(error), true); });
      }
      steering = true;
      showWait(false);
      if (!panel.classList.contains('expanded')) {
        setExpanded(true);
        steerOpened = true;
      }
      if (stage) stage.focus();
    }

    function showWait(fresh) {
      var d = waitNow;
      if (!d) return;
      panel.classList.add('person');
      panel.classList.toggle('steering', steering);
      var write = d.kind === 'write_site' || d.kind === 'write_commit';
      if (head) {
        head.textContent = steering ? 'DU STEUERST' : d.kind === 'login' ? 'ANMELDUNG'
          : d.kind === 'write_site' ? 'ERLAUBNIS' : d.kind === 'write_commit' ? 'BESTÄTIGUNG' : 'AKTION';
      }
      if (writeBox) {
        if (write && (fresh || writeBox.hidden)) fillWrite(d);
        if (!write) clearWrite();
        writeBox.hidden = !write;
      }
      var login = d.kind === 'login' && !steering;
      if (loginBox) {
        if (login && (fresh || loginBox.hidden)) fillLogin(d);
        if (!login) clearLogin();
        loginBox.hidden = !login;
      }
      if (veil) {
        veil.hidden = !(d.kind === 'verify' && !steering);
        if (veilText) veilText.textContent = browseVerifyText(d);
      }
      if (steerBar) steerBar.hidden = !steering;
      if (steerSkip) steerSkip.textContent = d.kind === 'verify' ? 'Ohne Prüfung weiter' : 'Ohne Anmeldung weiter';
      if (steerKeep) steerKeep.hidden = !(steering && d.remember);
      if (steerRemember && fresh) steerRemember.checked = false;
      if (steerCode) steerCode.hidden = !(steering && Number(d.managers) > 0);
      if (!login && pwmMode === 'fill') closePwm();
      showPersonState('', false);
      stageRole();
      scrollToBottom();
    }

    function onWait(d) {
      if (!d || !d.kind) { endWait(); return; }
      if (!visible) promote();
      var fresh = !waitNow || Number(waitNow.seq) !== Number(d.seq);
      var changed = fresh || waitNow.kind !== d.kind;
      waitNow = d;
      waitUntil = Date.now() + Math.max(0, Number(d.seconds_left) || 0) * 1000;
      if (state.liveBrowse && state.liveBrowse.panel === panel) state.liveBrowse.waiting = true;
      if (!waitTimer) waitTimer = setInterval(tickWait, 1000);
      if (changed) {
        if (fresh) steering = false;
        if (d.kind === 'takeover') steering = true;
        setPersonBusy(false);
        showWait(fresh);
        if (steering && !panel.classList.contains('expanded')) {
          setExpanded(true);
          steerOpened = true;
        }
      }
      tickWait();
    }

    function endWait() {
      if (!waitNow && !panel.classList.contains('person')) return;
      waitNow = null;
      steering = false;
      typed = '';
      clearTimeout(typedTimer);
      typedTimer = null;
      wheelDy = 0;
      clearTimeout(wheelTimer);
      wheelTimer = null;
      if (waitTimer) { clearInterval(waitTimer); waitTimer = null; }
      if (state.liveBrowse && state.liveBrowse.panel === panel) state.liveBrowse.waiting = false;
      setPersonBusy(false);
      showPersonState('', false);
      clearLogin();
      pendingLogin = null;
      closePwm();
      if (loginOwn) loginOwn.hidden = true;
      if (loginBox) loginBox.hidden = true;
      clearWrite();
      if (writeBox) writeBox.hidden = true;
      if (veil) veil.hidden = true;
      if (steerBar) steerBar.hidden = true;
      if (steerText) steerText.value = '';
      panel.classList.remove('person', 'steering');
      if (head && !doneB) head.textContent = 'LIVE';
      var close = steerOpened;
      stageRole();
      if (close) setExpanded(false);
    }

    function stageShare(event) {
      var box = (shot && shot.classList.contains('ready') ? shot : stage).getBoundingClientRect();
      if (!box.width || !box.height) return null;
      return {x: clamp((event.clientX - box.left) / box.width, 0, 1), y: clamp((event.clientY - box.top) / box.height, 0, 1)};
    }

    function steerClick(event) {
      if (!waitNow || waitNow.kind === 'login') return;
      var at = stageShare(event);
      if (!at) return;
      flushTyped();
      if (cursor) {
        cursor.classList.add('active');
        cursor.style.left = (clamp(at.x, 0.015, 0.985) * 100) + '%';
        cursor.style.top = (clamp(at.y, 0.02, 0.98) * 100) + '%';
        pulseCursor();
      }
      sendSteer({kind: 'click', x: Math.round(at.x * 10000) / 10000, y: Math.round(at.y * 10000) / 10000});
      if (stage && document.activeElement !== stage) stage.focus();
    }

    function flushTyped() {
      clearTimeout(typedTimer);
      typedTimer = null;
      if (!typed) return;
      var text = typed;
      typed = '';
      sendSteer({kind: 'text', text: text});
    }

    // Tippen im Bild geht als Text an die Seite; Tab verlaesst das Bild (die Leiste hat einen
    // eigenen Tab-Knopf), Tastenkombinationen bleiben beim eigenen Browser.
    function steerKey(event) {
      if (!waitNow || waitNow.kind === 'login' || event.ctrlKey || event.metaKey || event.altKey) return;
      var key = String(event.key || '');
      if (key === 'Tab') return;
      if (key.length === 1 || /^[\uD800-\uDBFF][\uDC00-\uDFFF]$/.test(key)) {
        event.preventDefault();
        typed += key;
        if (typed.length >= BROWSE_TEXT_MAX) flushTyped();
        else {
          clearTimeout(typedTimer);
          typedTimer = setTimeout(flushTyped, 350);
        }
        return;
      }
      if (BROWSE_INPUT_KEYS.indexOf(key) >= 0) {
        event.preventDefault();
        flushTyped();
        sendSteer({kind: 'key', key: key});
      }
    }

    function steerWheel(event) {
      if (!waitNow || waitNow.kind === 'login' || !stage) return;
      event.preventDefault();
      var box = stage.getBoundingClientRect();
      var unit = event.deltaMode === 1 ? 40 : event.deltaMode === 2 ? 800 : 1;
      wheelDy += Number(event.deltaY || 0) * unit * (box.width > 0 ? frameW / box.width : 1);
      if (wheelTimer) return;
      wheelTimer = setTimeout(function () {
        wheelTimer = null;
        var dy = Math.round(clamp(wheelDy, -BROWSE_SCROLL_MAX, BROWSE_SCROLL_MAX));
        wheelDy = 0;
        if (dy) sendSteer({kind: 'scroll', dy: dy});
      }, 140);
    }

    // Die Live-Ansicht war ausgeblendet (Einstellung oder Auftrag), aber Mara braucht die Person:
    // die Karte erscheint, der Stream holt ab jetzt auch Bilder (nur das neueste, nicht den Verlauf).
    function promote() {
      if (visible || doneB) return;
      var hidden = panel;
      panel = buildBrowsePanel(content);
      if (hidden.parentNode) hidden.parentNode.removeChild(hidden);
      visible = true;
      bindPanel();
      if (state.liveBrowse && state.liveBrowse.panel === hidden) state.liveBrowse.panel = panel;
      latestOnly = true;
      reconnects = 0;
      reconnect(0, true);
    }

    bindPanel();

    var es = null;
    var doneB = false;
    var gotFrame = false;
    var frameQueue = [];
    var frameBusy = false;
    var lastFrameId = 0;
    var lastStepId = 0;
    var reconnects = 0;
    var reconnectTimer = null;
    var thinkingSince = 0;
    var thinkTimer = null;

    function clamp(value, min, max) {
      return Math.max(min, Math.min(max, value));
    }

    function pulseCursor() {
      if (!cursor) return;
      cursor.classList.remove('clicking');
      void cursor.offsetWidth;
      cursor.classList.add('clicking');
      setTimeout(function () { cursor.classList.remove('clicking'); }, 650);
    }

    function setStatusText(txt, warn) {
      if (!status || !txt) return;
      status.textContent = txt;
      status.title = txt;
      panel.classList.toggle('warned', !!warn);
    }

    function tickThinking() {
      if (!thinkingSince || !thinkTime) return;
      thinkTime.textContent = browseThinkLabel((Date.now() - thinkingSince) / 1000);
    }

    function startThinking(txt) {
      if (!thinkingSince) thinkingSince = Date.now();
      panel.classList.add('thinking');
      if (think) think.hidden = false;
      // Kurz im Bild (passt auch aufs Handy), der ganze Satz steht in der Fusszeile.
      if (thinkText) thinkText.textContent = (state.assistantName || 'Mara') + (/schreib/i.test(String(txt || '')) ? ' schreibt' : ' überlegt');
      tickThinking();
      if (!thinkTimer) thinkTimer = setInterval(tickThinking, 1000);
    }

    function stopThinking() {
      thinkingSince = 0;
      panel.classList.remove('thinking');
      panel.classList.remove('reading');
      if (think) think.hidden = true;
      if (thinkTimer) { clearInterval(thinkTimer); thinkTimer = null; }
    }

    function renderNextFrame() {
      if (frameBusy || !frameQueue.length || !shot) return;
      frameBusy = true;
      var d = frameQueue.shift();
      var hasCursor = typeof d.cx === 'number' && typeof d.cy === 'number'
        && Number(d.vw) > 0 && Number(d.vh) > 0;
      var isClick = d.click === true || Number(d.click) === 1;
      var nextSrc = 'data:image/jpeg;base64,' + String(d.b64 || '');
      var settled = false;

      function frameReady() {
        if (settled) return;
        settled = true;
        gotFrame = true;
        shot.classList.add('ready');
        if (placeholder) placeholder.classList.add('hidden');
        if (urlLabel && d.url) { urlLabel.textContent = d.url; urlLabel.title = d.url; }
        // 0.8.55: the preview keeps the shape of the browser window it shows (16:10 since 0.8.55,
        // 1280x900 from an older worker), so the picture and the cursor are never stretched.
        if (Number(d.vw) > 0 && Number(d.vh) > 0) {
          panel.style.setProperty('--browse-ratio', (Number(d.vw) / Number(d.vh)).toFixed(4));
          frameW = Number(d.vw);
        }
        // Waehrend Mara ueberlegt bleibt ihr Status stehen; neue Bilder zeigen nur die Seite.
        if (d.label && !thinkingSince) setStatusText(d.label, false);
        if (hasCursor && cursor) {
          cursor.classList.add('active');
          cursor.style.left = (clamp(Number(d.cx) / Number(d.vw), 0.015, 0.985) * 100) + '%';
          cursor.style.top  = (clamp(Number(d.cy) / Number(d.vh), 0.02, 0.98) * 100) + '%';
          // Erst gleitet der Cursor ans Ziel, dann der Klickimpuls.
          if (isClick) setTimeout(pulseCursor, 560);
        }
        scrollToBottom();
        setTimeout(function () {
          frameBusy = false;
          renderNextFrame();
        }, isClick ? 900 : 260);
      }
      function frameFailed() {
        if (settled) return;
        settled = true;
        frameBusy = false;
        renderNextFrame();
      }

      shot.onload = frameReady;
      shot.onerror = frameFailed;
      if (shot.src === nextSrc && shot.complete && shot.naturalWidth > 0) frameReady();
      else shot.src = nextSrc;
    }

    // 0.5.79: ein Schritt ohne Bild bewegt nur den Cursor (Mara liest die Zeilen entlang).
    function moveCursorOnly(d) {
      if (!cursor || typeof d.cx !== 'number' || typeof d.cy !== 'number' || !(Number(d.vw) > 0) || !(Number(d.vh) > 0)) return;
      cursor.classList.add('active');
      panel.classList.add('reading');
      cursor.style.left = (clamp(Number(d.cx) / Number(d.vw), 0.015, 0.985) * 100) + '%';
      cursor.style.top  = (clamp(Number(d.cy) / Number(d.vh), 0.02, 0.98) * 100) + '%';
    }

    function queueFrame(d) {
      if (!d) return;
      if (!d.b64) { moveCursorOnly(d); return; }
      // 0.8.56: waehrend Mara auf die Person wartet, zaehlt nur das neueste Bild (sie steuert danach).
      if (uiPreferences.liveFrameMotion === false || waitNow) frameQueue = [d];
      else frameQueue.push(d);
      // Bei sehr schnellem Surfen nur einen kleinen, aktuellen Verlauf behalten.
      if (frameQueue.length > 16) frameQueue.splice(1, frameQueue.length - 16);
      renderNextFrame();
    }

    function updateStep(d) {
      if (d && d.work_event && Number(state.pendingBySession[sessionId]) === turnId) {
        var event = rememberLiveWorkEvent(sessionId, turnId, runKey, d.work_event);
        var body = isActiveSession(sessionId) && state.thinkingPanelEl
          && state.thinkingPanelEl.querySelector('.work-body');
        if (event && body) window.CoreUIWorkEvents.add(body, event);
      }
      if (!visible) return;
      var txt = String((d && d.text) || '');
      if (!txt) return;
      var kind = d && d.kind ? String(d.kind) : 'step';
      if (kind === 'think') {
        startThinking(txt);
        setStatusText(txt, false);
        return;
      }
      stopThinking();
      setStatusText(txt, kind === 'warn');
    }

    function showQueued() {
      panel.classList.add('waiting');
      if (head) head.textContent = 'WARTET';
      if (placeholderText && !gotFrame) placeholderText.textContent = 'WARTET AUF ' + (state.assistantName || 'Mara').toUpperCase();
      setStatusText((state.assistantName || 'Mara') + ' ist noch beschäftigt, die Recherche startet gleich.', false);
    }

    function finishB(label) {
      if (doneB) return;
      doneB = true;
      clearTimeout(bWatch);
      clearTimeout(reconnectTimer);
      stopThinking();
      endWait();
      try { if (es) es.close(); } catch (e) {}
      if (state.liveBrowse && state.liveBrowse.panel === panel) state.liveBrowse = null;
      if (head) head.textContent = label;
      panel.classList.remove('running');
      panel.classList.add('complete');
      if (!gotFrame && status) status.textContent = 'Recherche beendet, kein Browserbild empfangen.';
    }
    function armBrowseWatch() {
      clearTimeout(bWatch);
      bWatch = setTimeout(function () { finishB('ZEITLIMIT'); }, BROWSE_IDLE_MS);
    }
    var bWatch;
    armBrowseWatch();

    // planned = der Server hat den Stream regulaer beendet (Deckel); zaehlt nicht als Fehler.
    function reconnect(delayMs, planned) {
      if (doneB) return;
      try { if (es) es.close(); } catch (e) {}
      es = null;
      if (!planned) {
        if (reconnects >= BROWSE_RECONNECT_MAX) {
          finishB('GETRENNT');
          setStatusText('Live-Verbindung verloren. Das Ergebnis kommt trotzdem in den Chat.', true);
          return;
        }
        reconnects++;
      }
      clearTimeout(reconnectTimer);
      reconnectTimer = setTimeout(connect, delayMs);
    }

    function connect() {
      if (doneB) return;
      try {
        es = new EventSource(browseStreamUrl(jobId, sessionId, lastFrameId, lastStepId, visible,
          latestOnly && lastFrameId === 0), { withCredentials: true });
      } catch (e) {
        if (head) head.textContent = 'OFFLINE';
        setStatusText('Live-Browser konnte nicht verbunden werden.', true);
        return;
      }
      es.addEventListener('step', function (ev) {
        armBrowseWatch();
        reconnects = 0;
        try {
          var d = JSON.parse(ev.data) || {};
          if (Number(d.id) > lastStepId) lastStepId = Number(d.id);
          updateStep(d);
        } catch (e) {}
      });
      es.addEventListener('frame', function (ev) {
        armBrowseWatch();
        reconnects = 0;
        try {
          var d = JSON.parse(ev.data) || {};
          if (Number(d.id) > lastFrameId) lastFrameId = Number(d.id);
          if (visible) queueFrame(d);
        } catch (e) {}
      });
      es.addEventListener('status', function (ev) {
        armBrowseWatch();
        try {
          var d = JSON.parse(ev.data) || {};
          if (d.status === 'queued') showQueued();
          else if (d.status === 'running') {
            panel.classList.remove('waiting');
            if (head && !waitNow) head.textContent = 'LIVE';
          }
        } catch (e) {}
      });
      // 0.8.56: Mara wartet auf die Person (Anmeldekarte, "Aktion erforderlich", Uebernahme) oder
      // nicht mehr (kind null). Kommt bei jeder Aenderung und alle 15 s mit der Restzeit.
      es.addEventListener('wait', function (ev) {
        armBrowseWatch();
        reconnects = 0;
        var d = null;
        try { d = JSON.parse(ev.data) || null; } catch (e) { return; }
        onWait(d);
      });
      es.addEventListener('done', function () { finishB('FERTIG ✓'); });
      es.addEventListener('timeout', function (ev) {
        // 15-Minuten-Deckel des Servers, der Auftrag laeuft weiter: nahtlos fortsetzen.
        try {
          var d = JSON.parse(ev.data) || {};
          if (Number(d.after_frame) > lastFrameId) lastFrameId = Number(d.after_frame);
          if (Number(d.after_step) > lastStepId) lastStepId = Number(d.after_step);
        } catch (e) {}
        reconnects = 0;
        reconnect(200, true);
      });
      es.addEventListener('error', function (ev) {
        // Ein benanntes Server-error beendet den Job. Ein reiner Netzwerkfehler
        // verbindet neu; das Ergebnis wird ohnehin im Chat gespeichert.
        var payload = null;
        try { payload = ev && ev.data ? JSON.parse(ev.data) : null; } catch (e) {}
        if (payload && payload.status === 'error') {
          finishB('ABGESCHLOSSEN');
          if (Number(state.pendingBySession[sessionId]) !== turnId) return;
          // 0.9.19: the job number goes along, so the person finds the cause in the browser worker's log.
          var failure = {kind:'commentary',state:'error',title:'Browserrecherche fehlgeschlagen',
            meta:{public_note:'Die Browserrecherche ist fehlgeschlagen. Der Browser-Worker hat den Auftrag mit einem Fehler beendet; die genaue Ursache steht in seinem Log.',source:'browser',job_id:jobId}};
          rememberLiveWorkEvent(sessionId, turnId, runKey, failure);
          var events = liveWorkForReply(sessionId, turnId, runKey);
          delete state.pendingBySession[sessionId];
          clearAgentRun(sessionId);
          if (state.pollTimers[sessionId]) clearTimeout(state.pollTimers[sessionId]);
          delete state.pollTimers[sessionId];
          if (isActiveSession(sessionId)) {
            var timeline = state.thinkingPanelEl;
            var work = window.CoreUIWorkEvents;
            if (timeline && timeline.parentNode && work) {
              timeline.parentNode.replaceChild(work.create({events:events,expanded:true}), timeline);
            }
            var bubble = state.typingEl && state.typingEl.querySelector('.msg-bubble');
            if (bubble) bubble.remove();
            state.typingEl = null;
            state.thinkingPanelEl = null;
            updateActivePendingUi();
            setStatus('error', 'RECHERCHEFEHLER');
          }
          drainQueuedTurn(sessionId);
          return;
        }
        if (payload && payload.error) {
          // Zugriff verweigert oder Sitzung weg: neu verbinden hilft nicht.
          finishB('ABGESCHLOSSEN');
          return;
        }
        reconnect(Math.min(15000, 1500 * Math.pow(2, reconnects)), false);
      });
    }

    state.liveBrowse = {jobId:jobId,sessionId:sessionId,panel:panel,waiting:false,
      showLive:showLive,turnId:turnId,runKey:runKey,close:function () {
      setExpanded(false);
      finishB('GETRENNT');
    }};
    connect();
  }

  // 0.8.55: the card after the reference screenshots, with CoreAI's own marks. Head: the mark with
  // its live dot, what happens right now as the title (cut with an ellipsis), "Browser von Mara",
  // the LIVE badge and the size button. Below: the preview in the shape of the browser window, a tap
  // opens it large over the chat. Foot: the address and the N-73 code.
  function buildBrowsePanel(content) {
    var name = state.assistantName || 'Mara';
    var panel = document.createElement('div');
    panel.className = 'browse-live running';
    panel.innerHTML = ''
      + '<div class="browse-live-chrome">'
      +   '<span class="browse-live-icon" aria-hidden="true"><span class="browse-live-mark">◇</span><span class="browse-live-dot"></span></span>'
      +   '<span class="browse-live-heading">'
      +     '<strong class="browse-live-status">Browser wird vorbereitet …</strong>'
      +     '<span class="browse-live-owner"></span>'
      +   '</span>'
      +   '<span class="browse-live-state">LIVE</span>'
      +   '<button type="button" class="browse-live-size" title="Größer anzeigen" aria-label="Größer anzeigen" aria-pressed="false">⤢</button>'
      + '</div>'
      + '<div class="browse-live-stage" role="button" tabindex="0" aria-label="Browser groß anzeigen">'
      +   '<div class="browse-live-placeholder"><span class="browse-live-orbit"></span>'
      +     '<strong>BROWSERKANAL WIRD SYNCHRONISIERT</strong><small>PLAYWRIGHT // SECURE VIEW</small></div>'
      +   '<img class="browse-live-shot" alt="" draggable="false">'
      +   '<span class="browse-scanline" aria-hidden="true"></span>'
      +   '<span class="browse-ghost-cursor active" aria-hidden="true"></span>'
      +   '<div class="browse-live-think" role="status" aria-live="polite" hidden>'
      +     '<span class="browse-think-dots" aria-hidden="true"><i></i><i></i><i></i></span>'
      +     '<span class="browse-think-text"></span>'
      +     '<span class="browse-think-time">0 s</span></div>'
      // 0.8.56: "Aktion erforderlich" liegt ueber dem Bild, bis die Person uebernimmt.
      +   '<div class="browse-live-veil" role="group" aria-label="Aktion erforderlich" hidden>'
      +     '<span class="browse-veil-mark" aria-hidden="true">◇</span>'
      +     '<strong class="browse-veil-title">Aktion erforderlich</strong>'
      +     '<span class="browse-veil-text"></span>'
      +     '<button type="button" class="browse-veil-go">Verifizierung abschließen</button>'
      +     '<span class="browse-veil-meta"><button type="button" class="browse-veil-skip">Ohne diese Prüfung weiter</button>'
      +       '<span class="browse-wait-time"></span></span>'
      +     '<span class="browse-person-state" role="status" hidden></span>'
      +   '</div>'
      + '</div>'
      // 0.8.56: die Anmeldekarte mit den Feldern der Seite und die Leiste, waehrend die Person steuert.
      + '<section class="browse-live-login" aria-label="Anmeldung" hidden>'
      +   '<div class="browse-login-head">'
      +     '<span class="browse-login-site" aria-hidden="true">◇</span>'
      +     '<span class="browse-login-heading"><strong class="browse-login-title">Anmeldung</strong>'
      +       '<small class="browse-login-safe"></small></span>'
      +     '<span class="browse-wait-time"></span>'
      +   '</div>'
      +   '<p class="browse-login-note" hidden></p>'
      +   '<form class="browse-login-form" autocomplete="on" novalidate>'
      +     '<div class="browse-login-fields"></div>'
      +     '<label class="browse-login-keep" hidden><input type="checkbox" class="browse-login-remember">'
      +       '<span>Angemeldet bleiben</span></label>'
      +     '<div class="browse-login-actions">'
      +       '<button type="submit" class="browse-login-go">Anmelden</button>'
      +       '<button type="button" class="browse-login-pwm" hidden>Passwortmanager</button>'
      +       '<button type="button" class="browse-login-self">Selbst steuern</button>'
      +       '<button type="button" class="browse-login-skip">Ohne Anmeldung weiter</button>'
      +     '</div>'
      +   '</form>'
      +   '<div class="browse-login-own" role="alertdialog" aria-label="CoreAI-Passwort" hidden>'
      +     '<p class="browse-login-own-text"></p>'
      +     '<button type="button" class="browse-login-own-yes">Trotzdem senden</button>'
      +     '<button type="button" class="browse-login-own-no">Abbrechen</button>'
      +   '</div>'
      +   BROWSE_PWM_BOX
      +   '<p class="browse-person-state browse-login-state" role="status" hidden></p>'
      + '</section>'
      // 0.8.94: Mara asks before she changes anything on a site, and before every action others see.
      + '<section class="browse-live-write" aria-label="Änderung im Browser" hidden>'
      +   '<div class="browse-write-head">'
      +     '<span class="browse-write-mark" aria-hidden="true">◇</span>'
      +     '<span class="browse-write-heading"><strong class="browse-write-title"></strong>'
      +       '<small class="browse-write-page" data-no-translate></small></span>'
      +     '<span class="browse-wait-time"></span>'
      +   '</div>'
      +   '<p class="browse-write-text"></p>'
      +   '<p class="browse-write-target" hidden><span>Knopf</span> <strong class="browse-write-label" data-no-translate></strong></p>'
      +   '<ul class="browse-write-fields" hidden></ul>'
      +   '<div class="browse-write-actions">'
      +     '<button type="button" class="browse-write-yes">Erlauben</button>'
      +     '<button type="button" class="browse-write-no">Nicht erlauben</button>'
      +     '<button type="button" class="browse-write-stop" hidden>Schreiben beenden</button>'
      +   '</div>'
      +   '<p class="browse-person-state browse-write-state" role="status" hidden></p>'
      + '</section>'
      + '<section class="browse-live-steer" aria-label="Browser steuern" hidden>'
      +   '<p class="browse-steer-hint"><strong>Du steuerst den Browser.</strong> <span class="browse-steer-note"></span></p>'
      +   '<form class="browse-steer-form" autocomplete="off">'
      +     '<input class="browse-steer-text" type="text" maxlength="200" placeholder="Text für die Seite" aria-label="Text für die Seite"'
      +       ' autocomplete="off" autocapitalize="off" spellcheck="false">'
      +     '<button type="submit" class="browse-steer-send">Senden</button>'
      +   '</form>'
      +   '<div class="browse-steer-keys">'
      +     '<button type="button" data-browse-key="Enter" title="Enter" aria-label="Enter drücken">↵</button>'
      +     '<button type="button" data-browse-key="Backspace" title="Zeichen löschen" aria-label="Zeichen löschen">⌫</button>'
      +     '<button type="button" data-browse-key="Tab" title="Zum nächsten Feld" aria-label="Zum nächsten Feld (Tab)">Tab</button>'
      +     '<button type="button" data-browse-scroll="-600" title="Nach oben" aria-label="Nach oben scrollen">↑</button>'
      +     '<button type="button" data-browse-scroll="600" title="Nach unten" aria-label="Nach unten scrollen">↓</button>'
      +   '</div>'
      +   '<div class="browse-steer-actions">'
      +     '<span class="browse-wait-time"></span>'
      +     '<button type="button" class="browse-steer-code" hidden>Code aus Passwortmanager</button>'
      +     '<label class="browse-steer-keep" hidden><input type="checkbox" class="browse-steer-remember">'
      +       '<span>Angemeldet bleiben</span></label>'
      +     '<button type="button" class="browse-steer-skip">Ohne Anmeldung weiter</button>'
      +     '<button type="button" class="browse-steer-done">Kontrolle zurückgeben</button>'
      +   '</div>'
      +   BROWSE_PWM_BOX
      +   '<p class="browse-person-state browse-steer-state" role="status" hidden></p>'
      + '</section>'
      + '<div class="browse-live-footer"><span class="browse-live-pulse"></span>'
      +   '<span class="browse-live-url">coreui://browser/verbinden</span>'
      +   '<span class="browse-live-code">N-73 // GHOST</span></div>';
    // The name comes from the account's settings: text, never markup.
    panel.querySelector('.browse-live-owner').textContent = 'Browser von ' + name;
    panel.querySelector('.browse-think-text').textContent = name + ' überlegt';
    panel.querySelector('.browse-live-shot').alt = 'Aktuelle Ansicht im Browser von ' + name;
    panel.querySelector('.browse-login-safe').textContent = 'Verschlüsselt direkt an den Browser. ' + name + ' liest nicht mit.';
    panel.querySelector('.browse-steer-note').textContent = name + ' wartet und liest nicht mit.';

    content.appendChild(panel);
    scrollToBottom();
    return panel;
  }

  function consoleMessagesUrl(ses, afterId) {
    return API_BASE + '/console_messages.php?session_id=' + encodeURIComponent(ses.id)
      + '&character_id=' + encodeURIComponent(state.characterId)
      + '&after_id=' + Math.max(0, Number(afterId) || 0)
      + '&limit=100';
  }

  function sessionClientCursor(ses) {
    var rows = state.messageCacheBySession[ses.id] || [];
    var cached = rows.length ? Number(rows[rows.length - 1].id) || 0 : 0;
    return Math.max(cached, Number(ses.client_cursor) || 0);
  }

  function ingestNewMessages(ses, rows) {
    var known = {};
    (state.messageCacheBySession[ses.id] || []).forEach(function(m) { known[String(m.id)] = true; });
    mergeSessionMessages(ses.id, rows);
    var newest = sessionClientCursor(ses);
    (rows || []).forEach(function(m) {
      var id = Number(m.id) || 0;
      if (id > newest) newest = id;
      if (!known[String(id)] && isActiveSession(ses.id) && !state.streamedIds[id]) {
        // Render the merged, verified record, not the pre-merge HTTP object:
        // it may be missing SSE work steps recovered from the live timeline.
        var saved = (state.messageCacheBySession[ses.id] || []).find(function(row) {
          return Number(row.id) === id;
        });
        renderMessageRecord(saved || m);
      }
    });
    ses.client_cursor = newest;
    ses.last_read_message_id = Math.max(Number(ses.last_read_message_id) || 0, newest);
    ses.last_message_id = Math.max(Number(ses.last_message_id) || 0, newest);
    ses.unread_count = 0;
    return newest;
  }

  // Fast Poll wartet auf die Antwort zu genau einem User-Turn.
  function startFastPoll(ses, userMsgId) {
    if (!ses) return;
    var sessionId = String(ses.id);
    state.pollAttemptsBySession[sessionId] = 0;
    if (state.pollTimers[sessionId]) clearTimeout(state.pollTimers[sessionId]);
    doPoll(ses, userMsgId);
  }

  function doPoll(ses, userMsgId) {
    if (!ses || !state.characterId) return;
    var sessionId = String(ses.id);
    // 0.8.56: while Mara's browser waits for the person (login card, verification, takeover), the
    // time is theirs and does not use up the budget for Mara's answer.
    var browse = state.liveBrowse;
    if (!(browse && browse.waiting && String(browse.sessionId) === sessionId)) {
      state.pollAttemptsBySession[sessionId] = Number(state.pollAttemptsBySession[sessionId] || 0) + 1;
    }
    if (state.pollAttemptsBySession[sessionId] > MAX_POLL_ATTEMPTS) {
      delete state.liveWorkEventsBySession[sessionId];
      delete state.pendingBySession[sessionId];
      delete state.pollTimers[sessionId];
      clearAgentRun(sessionId);
      if (isActiveSession(sessionId)) {
        removeTypingIndicator();
        updateActivePendingUi();
        setStatus('online', 'VERBUNDEN');
        appendMessageEl('system', '\u231b Es ist keine Antwort angekommen.');
        scrollToBottom();
      }
      drainQueuedTurn(sessionId);
      scheduleBackgroundPoll();
      return;
    }

    netJson(consoleMessagesUrl(ses, userMsgId), { timeoutMs: HISTORY_TIMEOUT_MS })
    .then(function(d) {
      if (Number(state.pendingBySession[sessionId]) !== Number(userMsgId)) return;
      if (!d.ok || String(d.session_id || '') !== sessionId || !Array.isArray(d.messages)) {
        throw new Error(d.error || 'poll_failed');
      }
      state.pollFailuresBySession[sessionId] = 0;
      var found = null;
      // #374 (0.9.29): a report of the run's own browser task is no answer while the run continues after it.
      var ownResults = asyncResultIds(d.active_run, userMsgId);
      d.messages.forEach(function(m) {
        if (isEmberMsg(m) && Number(m.reply_to_id) === Number(userMsgId)
            && ownResults.indexOf(Number(m.id)) < 0) found = m;
      });
      ingestNewMessages(ses, d.messages);
      if (recoverActiveRun(ses, d) && d.active_run.continuation === true) {
        // The run continues after its browser task's report: the continuation takes over from this poll.
        delete state.pollTimers[sessionId];
        if (isActiveSession(sessionId)) renderHistory(ses);
        reconnectRecoveredRun(ses, d.active_run);
        return;
      }
      var waitingTool = d.active_run && d.active_run.status === 'waiting_tool'
        && Number(d.active_run.turn_id) === Number(userMsgId);
      if (isActiveSession(sessionId) && window.CoreAIPets) {
        if (waitingTool) window.CoreAIPets.setActivity('waiting');
        else if (window.CoreAIPets.getActivity() === 'waiting') window.CoreAIPets.setActivity('running');
      }

      if (found && !waitingTool) {
        delete state.liveWorkEventsBySession[sessionId];
        clearAgentRun(sessionId);
        delete state.pendingBySession[sessionId];
        delete state.pollTimers[sessionId];
        if (isActiveSession(sessionId)) {
          removeTypingIndicator();
          updateActivePendingUi();
          setStatus('online', 'VERBUNDEN');
          scrollToBottom();
          if (insights) insights.refresh(sessionId);
        }
        dbLoadSessions().then(renderSessionList).catch(function() {});
        drainQueuedTurn(sessionId);
        scheduleBackgroundPoll();
      } else {
        state.pollTimers[sessionId] = setTimeout(function() { doPoll(ses, userMsgId); }, POLL_FAST_MS);
        if (!found) checkRunEndedWhileWaiting(ses, userMsgId, d);
      }
    })
    .catch(function() {
      if (Number(state.pendingBySession[sessionId]) !== Number(userMsgId)) return;
      // #112: an unreachable server is not "no answer". Offline attempts do
      // not use up the reply budget and retries back off (capped, jittered).
      var failures = (Number(state.pollFailuresBySession[sessionId]) || 0) + 1;
      state.pollFailuresBySession[sessionId] = failures;
      if (!netOnline()) {
        state.pollAttemptsBySession[sessionId] = Math.max(0, Number(state.pollAttemptsBySession[sessionId] || 0) - 1);
      }
      state.pollTimers[sessionId] = setTimeout(function() { doPoll(ses, userMsgId); },
        netBackoff(failures - 1, POLL_FAST_MS, 20000));
    });
  }

  // Background Poll liest ausschliesslich neue Nachrichten der aktiven Sitzung.
  function scheduleBackgroundPoll() {
    if (state.bgTimer) clearTimeout(state.bgTimer);
    // #112: failures back off up to a minute; a hidden tab polls slowly and
    // resynchronises at once when it becomes visible again.
    var delay = state.bgFailures > 0 ? netBackoff(state.bgFailures - 1, POLL_BG_MS, 60000) : POLL_BG_MS;
    if (document.hidden) delay = Math.max(delay, POLL_HIDDEN_MS);
    state.bgTimer = setTimeout(doBackgroundPoll, delay);
  }

  function doBackgroundPoll() {
    var ses = activeSession();
    if (!ses || !state.characterId) {
      scheduleBackgroundPoll();
      return;
    }
    var sessionId = String(ses.id);
    var cursor = sessionClientCursor(ses);
    if (!netOnline()) {
      state.bgFailures++;
      scheduleBackgroundPoll();
      return;
    }
    netJson(consoleMessagesUrl(ses, cursor), { timeoutMs: HISTORY_TIMEOUT_MS })
    .then(function(d) {
      if (!d.ok || String(d.session_id || '') !== sessionId || !Array.isArray(d.messages)) {
        state.bgFailures++;
        scheduleBackgroundPoll();
        return;
      }
      state.bgFailures = 0;
      // The connection works again: replace OFFLINE or LADEFEHLER.
      if (/^(?:OFFLINE|LADEFEHLER|VERBINDE)/.test(statusLabel.textContent || '')
          && !state.pendingBySession[sessionId] && !(Number(state.historyFailuresBySession[sessionId]) > 0)) {
        setStatus('online', 'VERBUNDEN');
      }
      var pendingTurnId = Number(state.pendingBySession[sessionId]) || 0;
      var receivedReply = false;
      var ownResults = asyncResultIds(d.active_run, pendingTurnId);
      d.messages.forEach(function(m) {
        if (pendingTurnId > 0 && isEmberMsg(m)
            && Number(m.reply_to_id) === pendingTurnId && ownResults.indexOf(Number(m.id)) < 0) receivedReply = true;
      });
      ingestNewMessages(ses, d.messages);
      var resumed = isActiveSession(sessionId) && recoverActiveRun(ses, d);
      if (resumed) {
        renderHistory(ses);
        reconnectRecoveredRun(ses, d.active_run);
      }
      var waitingTool = d.active_run && d.active_run.status === 'waiting_tool'
        && Number(d.active_run.turn_id) === pendingTurnId;
      if (isActiveSession(sessionId) && window.CoreAIPets) {
        if (waitingTool) window.CoreAIPets.setActivity('waiting');
        else if (window.CoreAIPets.getActivity() === 'waiting') window.CoreAIPets.setActivity('running');
      }
      if (receivedReply && !waitingTool && state.pendingBySession[sessionId]) {
        delete state.liveWorkEventsBySession[sessionId];
        clearAgentRun(sessionId);
        delete state.pendingBySession[sessionId];
        if (isActiveSession(sessionId)) {
          removeTypingIndicator();
          updateActivePendingUi();
          setStatus('online', 'VERBUNDEN');
        }
        drainQueuedTurn(sessionId);
      } else if (!receivedReply && typeof state.pendingBySession[sessionId] === 'number') {
        checkRunEndedWhileWaiting(ses, pendingTurnId, d);
      }
      if (d.messages.length && isActiveSession(sessionId)) scrollToBottom();
      scheduleBackgroundPoll();
    })
    .catch(function() {
      state.bgFailures++;
      scheduleBackgroundPoll();
    });
  }

  // #112: after the network returns or the tab is shown again, ask the
  // server for the current state. Only GET requests: a turn or an agent run
  // is reattached by its server-side id, never sent again.
  function resyncActiveSession(reason) {
    var ses = activeSession();
    if (!ses || !state.characterId) return;
    netRecord({kind: 'resync', reason: reason});
    var sessionId = String(ses.id);
    if (Number(state.historyFailuresBySession[sessionId]) > 0) {
      state.historyFailuresBySession[sessionId] = 0;
      loadChatHistory(ses);
      return;
    }
    var pendingTurn = Number(state.pendingBySession[sessionId]) || 0;
    if (pendingTurn > 0 && state.pollTimers[sessionId]) {
      clearTimeout(state.pollTimers[sessionId]);
      state.pollFailuresBySession[sessionId] = 0;
      doPoll(ses, pendingTurn);
    }
    state.bgFailures = 0;
    if (state.bgTimer) clearTimeout(state.bgTimer);
    doBackgroundPoll();
  }

  window.addEventListener('online', function () {
    if (activeSession() && !state.pendingBySession[String(activeSession().id)]) setStatus('', 'VERBINDE\u2026');
    resyncActiveSession('online');
  });
  window.addEventListener('offline', function () {
    setStatus('error', 'OFFLINE');
  });
  document.addEventListener('visibilitychange', function () {
    if (document.hidden) {
      state.hiddenAt = Date.now();
      return;
    }
    var away = state.hiddenAt ? Date.now() - state.hiddenAt : 0;
    state.hiddenAt = 0;
    if (away >= 10000) resyncActiveSession('visible');
  });

  // ── Auth & Charakter ─────────────────────────────────────
  function checkAuth() {
    setStatus('', 'VERBINDE\u2026');
    return fetch(API_BASE + '/auth.php?action=me', { credentials: 'include' })
      .then(function(r) { return r.json(); })
      .then(function(d) {
        if (!d.ok) { location.replace('login.html'); return Promise.reject('not_authenticated'); }
        state.uid = d.user_id;
        state.csrfToken = d.csrf_token || '';
        state.userDisplayName = d.display_name || null;
        state.ownerWelcome = typeof d.welcome_greeting === 'string' ? d.welcome_greeting : '';
        state.assistantName = d.assistant_name || 'Mara';
        state.userAvatarUrl = d.avatars && d.avatars.user ? d.avatars.user : null;
        state.assistantAvatarUrl = d.avatars && d.avatars.assistant ? d.avatars.assistant : null;
        applyTciSpeaker();
        refreshComposerPlaceholder();
        updateWelcomeGreeting();
        state.guest = d.is_guest && d.guest ? d.guest : null;
        renderGuestQuota();
        // Metadata only; a welcome view never requests inference or creates a stored chat.
        if (window.CoreAIComposerMenu && window.CoreAIComposerMenu.refresh) {
          return window.CoreAIComposerMenu.refresh().then(function (available) {
            state.welcomeTools = available && available.tools ? available.tools : {};
          });
        }
      });
  }

  // 0.5.77: a guest sees how many messages are left (the server counts).
  function renderGuestQuota() {
    var label = document.getElementById('composerLinkLabel');
    if (!label) return;
    var g = state.guest;
    label.textContent = g ? 'GAST · NOCH ' + Math.max(0, Number(g.left) || 0) + ' VON ' + (Number(g.limit) || 0) + ' NACHRICHTEN' : 'PRIVATE CORE LINK';
    label.setAttribute('data-guest', g ? (Number(g.left) > 0 ? 'open' : 'used') : '');
  }

  function guestTurnCounted() {
    if (!state.guest) return;
    state.guest.left = Math.max(0, (Number(state.guest.left) || 0) - 1);
    state.guest.used = (Number(state.guest.used) || 0) + 1;
    renderGuestQuota();
  }

  function guestLimitReached() {
    if (state.guest) state.guest.left = 0;
    renderGuestQuota();
  }

  function refreshRuntimeProfile() {
    if (!state.uid) return Promise.resolve();
    return fetch(API_BASE + '/profile.php', { credentials: 'include', cache: 'no-store' })
      .then(function(r) { return r.json(); })
      .then(function(d) {
        if (!d.ok || !d.profile) return;
        state.userDisplayName = d.profile.display_name || state.userDisplayName;
        state.assistantName = d.profile.assistant_name || state.assistantName || 'Mara';
        state.userAvatarUrl = d.profile.avatars && d.profile.avatars.user ? d.profile.avatars.user : null;
        state.assistantAvatarUrl = d.profile.avatars && d.profile.avatars.assistant ? d.profile.avatars.assistant : null;
        applyTciSpeaker();
        refreshComposerPlaceholder();
        updateWelcomeGreeting();
        var ses = activeSession();
        if (ses && isActiveSession(ses.id)) renderHistory(ses);
      })
      .catch(function() {});
  }

  function loadCharacter() {
    return fetch(API_BASE + '/storage.php?key=stu_active_character_id', { credentials: 'include' })
      .then(function(r) { return r.json(); })
      .then(function(d) {
        if (d && d.value) state.characterId = d.value;
        return fetch(API_BASE + '/storage.php?key=stu_characters', { credentials: 'include' });
      })
      .then(function(r) { return r.json(); })
      .then(function(d) {
        if (d && d.value) {
          var chars = [];
          try { chars = JSON.parse(d.value); } catch(e) {}
          if (Array.isArray(chars) && chars.length > 0) {
            if (!state.characterId) state.characterId = chars[0].id;
            var ac = chars.find(function(c) { return c.id === state.characterId; });
            state.charName = ac ? ac.name : chars[0].name;
          }
        }
        // Kein Charakter gefunden - wird in init() behandelt, kein Fehler werfen
      })
      .catch(function(err) {
        // storage.php Fehler - im Chat anzeigen für Diagnose
        appendMessageEl('system', '⚠ Charakter-Load fehlgeschlagen: ' + (err && err.message ? err.message : 'storage.php Fehler'));
      });
  }

  // ── Drawer ───────────────────────────────────────────────
  function openDrawer()  {
    state.drawerOpen = true;
    drawerEl.classList.add('open');
    drawerOverlay.classList.add('visible');
    renderSessionList();
  }
  function closeDrawer() {
    state.drawerOpen = false;
    drawerEl.classList.remove('open');
    drawerOverlay.classList.remove('visible');
  }

  // ── Logout ───────────────────────────────────────────────
  function doLogout() {
    fetch(API_BASE + '/auth.php?action=logout', { method: 'POST', credentials: 'include' })
      .finally(function() { location.replace('login.html'); });
  }

  // ── Events ───────────────────────────────────────────────
  btnDrawer.addEventListener('click', openDrawer);
  drawerOverlay.addEventListener('click', closeDrawer);
  drawerClose.addEventListener('click', closeDrawer);

  if (sessionArchiveToggle) {
    sessionArchiveToggle.addEventListener('click', function() {
      state.showArchived = !state.showArchived;
      sessionArchiveToggle.disabled = true;
      dbLoadSessions()
        .then(renderSessionList)
        .catch(function() {
          state.showArchived = !state.showArchived;
          renderSessionList();
        })
        .finally(function() { sessionArchiveToggle.disabled = false; });
    });
  }

  btnNewSession.addEventListener('click', function() {
    closeDrawer();
    // 0.9.67: the TCI's page has one chat; there is no new one.
    if (TCI_MODE) { openTciChat(); return; }
    showDraftChat();
  });

  Array.prototype.forEach.call(document.querySelectorAll('[data-welcome-prompt]'), function(button) {
    button.addEventListener('click', function() {
      if (state.draftSessionPromise || state.draftSendRequested) return;
      sendMessage(button.getAttribute('data-welcome-prompt'));
    });
  });

  if (btnSettings) {
    btnSettings.addEventListener('click', function() {
      closeDrawer();
      location.href = 'settings.html';
    });
  }

  btnLogout.addEventListener('click', doLogout);

  if (composerEditCancel) {
    composerEditCancel.addEventListener('click', function () {
      setComposerText('');
      clearMessageEdit(true);
      updateActivePendingUi();
    });
  }

  window.addEventListener('pageshow', function () { refreshRuntimeProfile(); });

  btnSend.addEventListener('click', function() {
    if (state.waitingEmber) requestActiveRunCancel();
    else sendMessage(inputEl.value);
  });
  var sendKeyHint = document.getElementById('composerSendKeyHint');
  function refreshComposerShortcutHint() {
    if (!sendKeyHint) return;
    var current = window.CoreUIPreferences ? window.CoreUIPreferences.load() : {sendKey: 'enter'};
    sendKeyHint.textContent = window.CoreUISendKeys ? window.CoreUISendKeys.hint(current)
      : 'ENTER SENDEN · SHIFT+ENTER ZEILENUMBRUCH · LANGER TEXT ALS .MD';
  }
  refreshComposerShortcutHint();
  window.addEventListener('coreui:preferences', refreshComposerShortcutHint);
  window.addEventListener('coreai:shortcuts', refreshComposerShortcutHint); // 0.7.29: Settings > Tastatur

  inputEl.addEventListener('keydown', function(e) {
    var prefs = window.CoreUIPreferences ? window.CoreUIPreferences.load() : {sendKey: 'enter'};
    var shouldSend = window.CoreUISendKeys ? window.CoreUISendKeys.shouldSend(e, prefs)
      : (e.key === 'Enter' && !e.shiftKey && !e.ctrlKey && !e.metaKey
        && !e.altKey && !e.isComposing && e.keyCode !== 229);
    if (shouldSend) {
      e.preventDefault();
      sendMessage(inputEl.value);
    }
    if (e.key === 'Escape' && state.editingMessage) {
      e.preventDefault();
      clearMessageEdit(true);
      setComposerText('');
      updateActivePendingUi();
    }
  });

  // 0.6.87: "Im Chat suchen" jumps to a hit, also one that is not loaded yet: older pages are
  // shown or fetched until the message is there (at most 30 steps).
  function revealMessage(messageId) {
    var ses = activeSession();
    var id = Number(messageId) || 0;
    if (!ses || id <= 0) return Promise.resolve(false);
    var selector = '[data-message-id="' + String(id) + '"]';
    var steps = 0;
    function attempt() {
      if (!isActiveSession(ses.id)) return Promise.resolve(false);
      var row = messagesInner.querySelector(selector);
      if (row) {
        if (chatFollow && chatFollow.release) chatFollow.release();
        if (row.scrollIntoView) row.scrollIntoView({block: 'center'});
        row.classList.add('chat-search-hit');
        setTimeout(function () { row.classList.remove('chat-search-hit'); }, 2400);
        return Promise.resolve(true);
      }
      if (steps++ >= 30) return Promise.resolve(false);
      if (chatFollow && chatFollow.release) chatFollow.release();
      if (hiddenRecordCount(ses) > 0) {
        state.renderLimitBySession[ses.id] = visibleRecords(ses).length + RENDER_STEP;
        renderHistoryKeepingAnchor(ses);
        return attempt();
      }
      if (!state.historyHasMoreBySession[ses.id]) return Promise.resolve(false);
      return loadChatHistory(ses, state.historyOldestBySession[ses.id] || 0, true).then(attempt);
    }
    return attempt();
  }

  // 0.6.87: what the chat menu needs from the app, nothing more.
  window.CoreAIChatApp = {
    apiBase: API_BASE,
    active: function () {
      var s = activeSession();
      return s && !s.archived ? {id: String(s.id), title: String(s.title || ''), pinned: !!s.pinned, busy: !!state.pendingBySession[s.id],
        assistant: String(state.assistantName || 'Mara')} : null;
    },
    getSessions: function () { return state.sessions.slice(); },
    ensureDevWorkspace: function () {
      var active = activeSession();
      if (!active || active.archived) return Promise.reject(new Error('Starte zuerst einen Chat, damit der Arbeitsbereich gespeichert werden kann.'));
      var sid=String(active.id);
      return fetch(API_BASE + '/console_sessions.php', {
        method:'POST', credentials:'include',cache:'no-store',
        headers:{'Content-Type':'application/json','X-COREUI-CSRF':state.csrfToken},
        body:JSON.stringify({action:'workspace_ensure',id:sid})
      }).then(function(r) {
        return r.json().catch(function(){return {};}).then(function(d){
          if (!r.ok || !d || !d.ok) throw new Error((d && d.error) || ('HTTP '+r.status));
          if (String(d.session_id)!==sid || !d.workspace || !/^[a-f0-9]{32}$/.test(String(d.workspace.project_id||'')))
            throw new Error('Ungültige Workspace-Zuordnung.');
          return d.workspace;
        });
      });
    },
    syncPinnedSection: syncPinnedSection,
    openDrawer: openDrawer,
    closeDrawer: closeDrawer,
    select: function (sessionId) { return selectSession(sessionId).then(function () { closeDrawer(); }); },
    // Project overview mounts this very same composer. Prepare a real draft
    // before showing it so attachments, voice, tools and send share one pipeline.
    prepareProjectDraft: function (projectId) {
      if (!/^[a-f0-9]{32}$/.test(String(projectId || '')) || state.draftSessionPromise) return false;
      showDraftChat();
      state.draftProjectId = String(projectId);
      inputEl.placeholder = 'Nachricht im Projekt…';
      return true;
    },
    startProjectChat: function (projectId, message) {
      if (!/^[a-f0-9]{32}$/.test(String(projectId || '')) || !String(message || '').trim()) return;
      showDraftChat();
      state.draftProjectId=String(projectId);
      closeDrawer();
      sendMessage(String(message));
    },
    refresh: function () { return dbLoadSessions().then(renderSessionList); },
    // 0.9.64: what the personal TCI's page (js/coreui-personal-tci.js) needs from the chat.
    tciMode: TCI_MODE,
    csrf: function () { return state.csrfToken; },
    tciState: function () { return state.tciState; },
    // 0.9.65: the TCI's conversations for its overview, newest first.
    tciSessions: function () {
      return state.sessions.filter(function (s) { return !s.archived; }).map(function (s) {
        return {id: String(s.id), title: String(s.title || ''), updated_at: String(s.updated_at || s.created_at || ''),
          busy: !!state.pendingBySession[s.id], active: isActiveSession(s.id)};
      });
    },
    // 0.9.67: the TCI's page has one chat; "new" opens that chat.
    newChat: function () {
      closeDrawer();
      return Promise.resolve(TCI_MODE ? openTciChat() : showDraftChat()).then(function () {
        if (inputEl && tciUsable()) inputEl.focus();
      });
    },
    tciChanged: function (d) {
      var before = state.tci ? String(state.tci.id) : '';
      var wasUsable = tciUsable();
      applyTciState(d);
      var after = state.tci ? String(state.tci.id) : '';
      if (before !== after || wasUsable !== tciUsable()) {
        // Made, deleted, switched on or off: its conversations are loaded anew (or there are none).
        state.sessions.forEach(function (s) { clearSessionRuntime(String(s.id)); delete state.messageCacheBySession[String(s.id)]; });
        state.sessions = [];
        state.activeSessionId = null;
        return dbLoadSessions().then(function () { return TCI_MODE ? openTciChat() : showDraftChat(); }, function () { showDraftChat(); });
      }
      var ses = activeSession();
      if (ses && isActiveSession(ses.id)) renderHistory(ses);
      renderSessionList();
      return Promise.resolve();
    },
    removed: function (sessionId) {
      var id = String(sessionId || '');
      clearSessionRuntime(id);
      delete state.messageCacheBySession[id];
      return dbLoadSessions().then(function () {
        if (TCI_MODE && (String(state.activeSessionId || '') === id || !activeSession())) return openTciChat();
        if (String(state.activeSessionId || '') === id || !activeSession()) showDraftChat();
        else renderSessionList();
      });
    },
    reveal: revealMessage,
    // 0.9.68: the request of an activity (the TCI's profile page): its one chat opens when no chat is open, then older
    // pages load until the message is there.
    revealMessage: function (messageId) {
      if (!TCI_MODE) return Promise.resolve(false);
      return Promise.resolve(activeSession() ? null : openTciChat()).then(function () { return revealMessage(messageId); });
    }
  };

  // 0.6.87: app.html?session=cs_... (a notification, a home screen link) opens that chat
  // instead of the empty start; the address is cleaned afterwards.
  function takeLinkedSession() {
    try {
      var linked = new URLSearchParams(location.search).get('session') || '';
      if (!/^cs_[A-Za-z0-9]{6,64}$/.test(linked)) return '';
      history.replaceState(null, '', cleanAddress());
      return linked;
    } catch (e) { return ''; }
  }

  // 0.7.0: app.html?draft=... (Settings > Personalisierung > Erinnerungszusammenfassung) opens
  // a new chat with the text in the input row; nothing is sent until the person sends it.
  function takeLinkedDraft() {
    try {
      var draft = new URLSearchParams(location.search).get('draft') || '';
      if (!draft.trim()) return '';
      history.replaceState(null, '', cleanAddress());
      return draft.slice(0, 4000);
    } catch (e) { return ''; }
  }

  // ── Init ─────────────────────────────────────────────────
  function init() {
    // Button sofort freischalten - nie durch einen Fehler blockiert lassen
    btnSend.disabled = false;
    // 0.7.1: the pet of Settings > Pets for Mara's work line (js/coreui-pets.js).
    if (window.CoreAIPets && typeof window.CoreAIPets.loadCurrent === 'function') window.CoreAIPets.loadCurrent();

    var redirected = false;
    checkAuth()
      .then(function () {
        if (TCI_MODE) {
          tciHomeRedirect();
          return loadTci(true).then(applyTciState, function () { applyTciState(null); });
        }
        return tciHomeRedirect().then(function (moved) { redirected = moved; });
      })
      .then(function () { if (!redirected) return loadCharacter(); })
      .then(function() {
        if (redirected) return;
        if (!state.characterId) {
          setStatus('error', 'KEIN CHARAKTER');
          appendMessageEl('system', '\u26a0 Kein Charakter gefunden. Bitte erst im Spiel einen Charakter anlegen.');
          scrollToBottom();
          return;
        }
        // Login starts with an unsaved draft; older conversations remain in the drawer.
        // 0.6.87: a linked chat (?session=) opens directly.
        var linked = takeLinkedSession();
        var draft = takeLinkedDraft();
        return dbLoadSessions(true)
          .then(function () {
            // 0.9.67: the TCI's page opens its one chat; a draft text from a link goes into its input row.
            if (TCI_MODE) {
              return openTciChat().then(function () {
                if (draft) { setComposerText(draft); if (inputEl) inputEl.focus(); }
              });
            }
            var target = linked ? sessionById(linked) : null;
            if (target && !target.archived) return selectSession(target.id);
            if (draft) {
              showDraftChat();
              setComposerText(draft);
              if (inputEl) inputEl.focus();
              return;
            }
            return showDraftChat();
          })
          .catch(function() {
            appendMessageEl('system', '\u26a0 Sitzungsdienst nicht verfuegbar. Bitte Migration 003 und Preflight pruefen.');
            scrollToBottom();
            setStatus('error', 'SITZUNGSFEHLER');
          });
      })
      .catch(function(err) {
        if (err !== 'not_authenticated') {
          setStatus('error', 'FEHLER');
          appendMessageEl('system', '\u26a0 Fehler: ' + (err && err.message ? err.message : String(err)));
          scrollToBottom();
        }
      });
  }

  init();

})();
