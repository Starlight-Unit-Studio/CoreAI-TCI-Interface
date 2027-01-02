/* CoreAI: TCI Interface 0.9.64: the page of the account's personal TCI (app.html?area=tci).
   The same chat as Mara's with its own conversations. The menu: Namen, Bild und Pet bearbeiten, Als
   Startbildschirm festlegen, Erinnerungen, Pausieren or Fortsetzen, Löschen. Everything goes through
   api/personal_tci.php (and api/memories.php?area=tci for its memories), which checks the account,
   the CSRF token and the owner's switch again; this file only draws what the server sends, always as
   text, never as HTML. The chat itself (js/console-app.js) owns the conversations.
   0.9.65: a ready TCI named TCI is there when the page opens (the server makes it); the person changes it
   afterwards. Its own pet stands fixed at the top of the chat with its name below (it cannot be moved,
   unlike Mara's pet, which stays away from this page). Figure and name open its overview: close, the menu,
   the figure with a pencil to edit it, its name and role, and its conversations.
   0.9.66: the overview is its profile page: its real state below the name (Bereit, Arbeitet gerade, Pausiert),
   the pencil opens a small menu (Bild und Pet ändern, Namen bearbeiten), and a bar switches between two areas:
   Unterhaltungen and Identität. Identität holds two cards in its own voice: Persönlichkeit (Wie ich mit dir
   spreche, opens the personality dialog) and Gedächtnis (Was ich mir über dich merke, opens its memories).
   0.9.67: the TCI has one chat that goes on without end (js/console-app.js opens it), so the profile page has
   no bar and no list of conversations: Identität stands directly below the name.
   0.9.68: a bar with two areas again: Aktivitäten (each request it really worked on, read from the runs of its
   chat by api/personal_tci.php?action=activities, with its status, its history and its latest message; Im Chat
   ansehen shows the request in the chat) and Identität. */
(function () {
  'use strict';
  var $ = function (id) { return document.getElementById(id); };
  var app = window.CoreAIChatApp;
  if (!app || !app.tciMode) return;

  var API = app.apiBase + '/personal_tci.php';
  var MEMORIES = app.apiBase + '/memories.php';
  var home = $('tciHome');
  if (!home) return;
  var el = {
    state: $('tciHomeState'), lead: $('tciHomeLead'), menuBtn: $('tciMenuBtn'), menu: $('tciMenu'),
    unavailable: $('tciUnavailable'), homeItem: $('tciMenuHome'), pauseLabel: $('tciMenuPauseLabel'),
    externalNote: $('tciExternalNote'), externalCore: $('tciExternalCore'), externalText: $('tciExternalText'),
    petbar: $('tciPetbar'), petBtn: $('tciPetBtn'), petFigure: $('tciPetFigure'), petName: $('tciPetName'),
    ov: $('tciOverview'), ovClose: $('tciOverviewClose'), ovFigure: $('tciOverviewFigure'), ovEdit: $('tciOverviewEdit'),
    ovName: $('tciOverviewName'), ovRole: $('tciOverviewRole'), ovState: $('tciOverviewState'), ovStateText: $('tciOverviewStateText'),
    panelIdentity: $('tciPanelIdentity'), tabActivities: $('tciTabActivities'), tabIdentity: $('tciTabIdentity'),
    tabApprovals: $('tciTabApprovals'), panelApprovals: $('tciPanelApprovals'), rightsList: $('tciRightsList'),
    grantsList: $('tciGrantsList'), apprHistory: $('tciApprovalsHistory'), apprNote: $('tciApprovalsNote'),
    actDecision: $('tciActivityDecision'),
    panelActivities: $('tciPanelActivities'), actListView: $('tciActivitiesListView'), actSort: $('tciActivitiesSort'),
    actList: $('tciActivitiesList'), actNote: $('tciActivitiesNote'), actDetail: $('tciActivityDetail'), actBack: $('tciActivityBack'),
    actTitle: $('tciActivityDetailTitle'), actState: $('tciActivityDetailState'), actStateText: $('tciActivityDetailStateText'),
    actDetailNote: $('tciActivityDetailNote'), actCreated: $('tciActivityDetailCreated'), actUpdated: $('tciActivityDetailUpdated'),
    actLast: $('tciActivityDetailLast'), actHistory: $('tciActivityHistory'), actOpen: $('tciActivityOpen'),
    cardPers: $('tciCardPersonality'), cardPersMeta: $('tciCardPersonalityMeta'), cardMem: $('tciCardMemories'),
    cardMemMeta: $('tciCardMemoriesMeta'), idNote: $('tciIdentityNote'), editMenu: $('tciEditMenu'),
    petOptions: $('tciPetOptions'), petNote: $('tciPetNote'),
    paused: $('tciPausedBar'), pausedText: $('tciPausedText'), resume: $('tciResumeBtn'),
    edit: $('tciEditDialog'), editTitle: $('tciEditTitle'), form: $('tciEditForm'), editAvatar: $('tciEditAvatar'),
    file: $('tciPictureFile'), pictureDelete: $('tciPictureDelete'), pictureNote: $('tciPictureNote'),
    fName: $('tciName'), fRole: $('tciRole'), fInstructions: $('tciInstructions'), fCount: $('tciInstructionsCount'),
    fMemories: $('tciReadMemories'), editError: $('tciEditError'), editSave: $('tciEditSave'),
    del: $('tciDeleteDialog'), delText: $('tciDeleteText'), delName: $('tciDeleteName'), delError: $('tciDeleteError'), delOk: $('tciDeleteOk'),
    pers: $('tciPersonalityDialog'), persForm: $('tciPersonalityForm'), persLead: $('tciPersonalityLead'),
    persPresets: $('tciPersonalityPresets'), persText: $('tciPersonalityText'), persCount: $('tciPersonalityCount'),
    persError: $('tciPersonalityError'), persSave: $('tciPersonalitySave'),
    mem: $('tciMemoriesDialog'), memLead: $('tciMemoriesLead'), memList: $('tciMemoriesList'), memEmpty: $('tciMemoriesEmpty'), memError: $('tciMemoriesError'),
    background: $('tciBackground'), bgEnabled: $('tciBackgroundEnabled'), bgForm: $('tciBackgroundForm'),
    bgGoal: $('tciBackgroundGoal'), bgRepeat: $('tciBackgroundRepeat'), bgAdd: $('tciBackgroundAdd'), bgList: $('tciBackgroundList'), bgNote: $('tciBackgroundNote'),
    toast: $('tciToast')
  };
  var cropper = window.CoreUIProfileCrop ? window.CoreUIProfileCrop.create() : null;
  var pets = window.CoreAIPets && typeof window.CoreAIPets.make === 'function' ? window.CoreAIPets : null;
  var current = null;        // the last state the server sent
  var busy = false;
  var openDialog = null, lastFocus = null, toastTimer = null;
  var petCatalog = null;     // api/pets.php: the pets the TCI may have, loaded when the edit dialog opens
  var paintedKey = {bar: '', overview: ''};
  var compact = window.matchMedia ? window.matchMedia('(max-width: 760px)') : null;

  var REASONS = {
    personal_tci_disabled: 'Die persönliche TCI ist auf diesem Server ausgeschaltet. Der Inhaber kann sie in Admin Core einschalten.',
    guest_not_allowed: 'Gastzugänge haben keine persönliche TCI.',
    migration_required: 'Für die persönliche TCI fehlt ein Datenbank-Update. Bitte den Inhaber, das Update auszuführen.',
    load_failed: 'Die persönliche TCI konnte nicht geladen werden. Bitte lade die Seite neu.'
  };
  var ERRORS = {
    name_required: 'Bitte gib einen Namen ein.',
    name_reserved: 'Diesen Namen trägt schon Mara. Bitte wähle einen anderen.',
    name_taken: 'So heißt schon ein Charakter in deinem Konto. Bitte wähle einen anderen Namen.',
    too_long: 'Ein Feld ist zu lang. Bitte kürze es.',
    invalid_input: 'Die Eingabe ist ungültig.',
    tci_not_found: 'Diese persönliche TCI gibt es nicht mehr. Bitte lade die Seite neu.',
    tci_working: 'Deine TCI arbeitet gerade noch. Warte, bis sie fertig ist, und lösche sie dann.',
    confirm_name_mismatch: 'Der Name stimmt nicht. Gib ihn genau so ein, wie er oben steht.',
    personal_tci_disabled: REASONS.personal_tci_disabled,
    guest_not_allowed: REASONS.guest_not_allowed,
    migration_required: REASONS.migration_required,
    csrf_failed: 'Die Sitzung wurde geändert. Bitte lade die Seite neu.',
    not_authenticated: 'Du bist nicht mehr angemeldet. Bitte melde dich neu an.',
    avatar_file_too_large: 'Das Bild ist größer als 4 MB.',
    avatar_type_not_allowed: 'Erlaubt sind PNG- und JPG-Bilder.',
    avatar_crop_invalid: 'Der Ausschnitt ist ungültig. Bitte wähle ihn neu.',
    avatar_crop_too_small: 'Der Ausschnitt ist zu klein.',
    avatar_crop_must_be_square: 'Der Ausschnitt muss quadratisch sein.',
    upload_failed: 'Das Bild konnte nicht hochgeladen werden.',
    pet_not_allowed: 'Maras Pet bleibt bei Mara. Bitte wähle ein anderes.',
    pet_not_found: 'Dieses Pet gibt es nicht mehr. Bitte wähle ein anderes.',
    activity_not_found: 'Diese Aktivität gibt es nicht mehr.',
    background_limit: 'Es sind bereits zu viele Hintergrundaufgaben offen.',
    tci_paused: 'Deine TCI ist pausiert.',
    daily_message_limit: 'Dein Tageslimit ist erreicht.',
    tci_right_denied: 'Das darf ich gerade nicht. Du kannst es unter Freigaben ändern.',
    browse_not_allowed: 'Der Browser ist für dein Konto gerade nicht freigegeben.',
    browse_write_not_waiting: 'Diese Anfrage ist schon vorbei.',
    browse_job_not_found: 'Diese Anfrage ist schon vorbei.',
    browse_write_expired: 'Diese Anfrage ist abgelaufen. Nichts wurde ausgeführt.',
    browse_write_site_gone: 'Die Erlaubnis für diese Seite ist vorbei. Nichts wurde ausgeführt.',
    browse_write_not_allowed: 'Dieser Auftrag darf nichts ändern.',
    browse_handoff_unavailable: 'Die sichere Übergabe ist gerade nicht verfügbar. Nichts wurde ausgeführt.',
    wrong_state: 'Das geht in diesem Zustand nicht mehr.',
    personal_tci_failed: 'Das hat nicht geklappt. Bitte versuche es noch einmal.'
  };
  function errorText(code) { return ERRORS[code] || ('Das hat nicht geklappt (' + (code || 'Fehler') + ').'); }

  function tci() { return current && current.tci ? current.tci : null; }
  function usable() { return !!(current && current.available && current.tci); }

  // --- Requests -------------------------------------------------------------------------------------
  function post(body, form) {
    var opts = {method: 'POST', credentials: 'include', cache: 'no-store', headers: {'X-COREUI-CSRF': app.csrf()}};
    if (form) opts.body = form;
    else { opts.headers['Content-Type'] = 'application/json'; opts.body = JSON.stringify(body); }
    return fetch(API, opts).then(function (r) {
      return r.json().catch(function () { return {}; }).then(function (d) {
        if (!r.ok || !d || !d.ok) {
          var err = new Error(errorText(d && d.error));
          err.code = d && d.error ? d.error : '';
          throw err;
        }
        return d;
      });
    });
  }
  function changed(d) { return Promise.resolve(app.tciChanged(d)); }

  // --- The picture ----------------------------------------------------------------------------------
  function initials(name) {
    var clean = String(name || '').trim();
    if (!clean) return 'TCI';
    if (/^[A-Z0-9]{2,3}$/.test(clean)) return clean;
    var parts = clean.split(/\s+/);
    return (parts.length > 1 ? parts[0].charAt(0) + parts[parts.length - 1].charAt(0) : clean.substring(0, 2)).toUpperCase();
  }
  function paintAvatar(node, url, name) {
    if (!node) return;
    node.replaceChildren();
    node.classList.remove('has-image');
    node.textContent = initials(name);
    if (!url) return;
    var img = document.createElement('img');
    img.alt = '';
    img.decoding = 'async';
    img.addEventListener('load', function () { if (img.parentNode === node) node.classList.add('has-image'); });
    img.addEventListener('error', function () { if (img.parentNode === node) node.removeChild(img); node.classList.remove('has-image'); });
    node.appendChild(img);
    img.src = String(url);
  }

  // --- The figure: its pet, or without one its picture (or its initials) ------------------------------
  function figureSize(where) {
    var small = !!(compact && compact.matches);
    return where === 'overview' ? (small ? 104 : 120) : (small ? 52 : 60);
  }
  function paintFigure(node, t, where) {
    if (!node) return;
    var size = figureSize(where);
    var pet = t && t.pet && t.pet.url && pets ? t.pet : null;
    var key = t ? [size, pet ? pet.id + '|' + pet.url + '|' + (pet.sprite_version || 0) : '-', t.avatar_url || '', t.name].join('\n') : '';
    if (paintedKey[where] === key && node.firstChild) return;
    paintedKey[where] = key;
    node.replaceChildren();
    node.classList.toggle('has-pet', !!pet);
    if (!t) return;
    if (pet) {
      var sprite = pets.make(pet, size, 'tci-pet-sprite');
      if (sprite) {
        if (typeof pets.getActivity === 'function') pets.setState(sprite, pets.getActivity());
        node.appendChild(sprite);
        return;
      }
      node.classList.remove('has-pet');
    }
    var circle = document.createElement('span');
    circle.className = 'tci-avatar tci-figure-avatar';
    circle.style.width = circle.style.height = size + 'px';
    circle.style.fontSize = Math.round(size * 0.3) + 'px';
    paintAvatar(circle, t.avatar_url, t.name);
    node.appendChild(circle);
  }
  // The pet follows the chat: it works while the TCI answers, waits for a tool, cheers when it is done.
  document.addEventListener('coreai:pet-activity', function (e) {
    if (!pets) return;
    var next = e && e.detail ? e.detail.state : 'idle';
    Array.prototype.forEach.call(document.querySelectorAll('.tci-pet-sprite'), function (node) { pets.setState(node, next); });
  });
  if (compact && typeof compact.addEventListener === 'function') {
    compact.addEventListener('change', function () { paintedKey.bar = paintedKey.overview = ''; render(); });
  }

  // --- The page -------------------------------------------------------------------------------------
  // Untouched since the server made it: named TCI, no role, no instructions, no picture.
  function untouched(t) {
    return !!t && t.name === 'TCI' && !t.role && !t.instructions && !t.avatar_url;
  }
  function render() {
    var t = tci();
    if (background && (!t || background.tci_id !== t.id)) { background=null; bgEditing=null; bgEpoch++; renderBackground(); }
    var reason = !current ? 'load_failed' : (!current.available ? String(current.reason || '') : (t ? '' : 'load_failed'));
    el.unavailable.hidden = !reason;
    el.unavailable.textContent = reason ? (REASONS[reason] || REASONS.load_failed) : '';
    el.petbar.hidden = !t;
    var external = t && usable() && t.external_core;
    el.externalNote.hidden = !external;
    el.externalCore.textContent = external ? 'API: ' + external.name : '';
    el.externalText.textContent = external ? (external.available
      ? 'Nachrichten und ausdrücklich erteilte Aufgaben können an den API-Anbieter übertragen werden.'
      : 'Externer Core nicht verfügbar. Im Chat antwortet der Standard-Core.') : '';
    el.state.hidden = !(t && t.paused);
    el.state.textContent = t && t.paused ? 'Pausiert' : '';
    el.lead.hidden = !(t && usable());
    if (t) {
      el.lead.textContent = t.paused
        ? t.name + ' ist pausiert und nimmt keine neuen Nachrichten an. Über das Menü setzt du sie fort.'
        : untouched(t)
          ? 'Ich bin deine persönliche TCI. Schreib mir, womit ich dir helfen kann. Tippe oben auf meinen Namen, um mir einen eigenen Namen, ein Bild und ein Pet zu geben.'
          : 'Ich bin ' + t.name + ', deine persönliche TCI. Schreib mir, womit ich dir helfen kann.';
      paintFigure(el.petFigure, t, 'bar');
      el.petName.textContent = t.name;
      el.petBtn.setAttribute('aria-label', 'Übersicht von ' + t.name + ' öffnen');
      el.petBtn.title = 'Übersicht von ' + t.name + ' öffnen';
      el.homeItem.setAttribute('aria-checked', t.home_screen ? 'true' : 'false');
      el.pauseLabel.textContent = t.paused ? 'Fortsetzen' : 'Pausieren';
      el.menuBtn.setAttribute('aria-label', 'Menü von ' + t.name);
      el.menuBtn.title = 'Menü von ' + t.name;
      // Switched off by the owner: only the deletion stays (every account may delete its own TCI).
      Array.prototype.forEach.call(el.menu.querySelectorAll('[data-tci-action]'), function (item) {
        item.hidden = !usable() && item.getAttribute('data-tci-action') !== 'delete';
      });
      el.ovEdit.hidden = !usable();
      el.cardPers.disabled = el.cardMem.disabled = !usable();
      if (!el.ov.hidden) renderOverview();
    } else {
      paintFigure(el.petFigure, null, 'bar');
      if (!el.ov.hidden) closeOverview(false);
    }
    var showPaused = !!(t && usable() && t.paused);
    el.paused.hidden = !showPaused;
    el.pausedText.textContent = showPaused ? 'Deine TCI ' + t.name + ' ist pausiert.' : '';
    // The header names the page; the browser tab names the TCI.
    var title = document.querySelector('.header-title');
    if (title) { title.textContent = 'PERSÖNLICHE TCI'; }
    document.title = 'CoreAI: TCI Interface - ' + (t ? t.name : 'Persönliche TCI');
  }

  // --- The overview ---------------------------------------------------------------------------------
  var overviewFocus = null;
  function renderOverview() {
    var t = tci();
    if (!t) return;
    paintFigure(el.ovFigure, t, 'overview');
    el.ovName.textContent = t.name;
    el.ovRole.textContent = t.role || 'Persönliche TCI';
    renderOverviewState();
    renderIdentity();
    if (activities && activities.of !== t.id) { activities = null; if (activityOpen) closeActivity(false); }
  }
  // 0.9.66: what it is doing right now, as the server and the chat know it. 0.9.67: from its one chat.
  function renderOverviewState() {
    var t = tci();
    if (!t) return;
    var list = typeof app.tciSessions === 'function' ? app.tciSessions() : [];
    var working = list.some(function (s) { return !!s.busy; });
    var state = t.paused ? 'paused' : working ? 'working' : 'ready';
    el.ovState.setAttribute('data-state', state);
    el.ovStateText.textContent = state === 'paused' ? 'Pausiert' : state === 'working' ? 'Arbeitet gerade' : 'Bereit';
    // 0.9.68: when it starts or ends a run, its activities are read again at once.
    if (lastWorking !== null && lastWorking !== working) refreshActivities();
    lastWorking = working;
  }
  var lastWorking = null;

  // --- 0.9.68: the areas of the profile page (0.9.69: Aktivitäten, Freigaben, Identität) ---------------
  var TABS = ['activities', 'approvals', 'identity'];
  var overviewTab = 'activities';
  function selectTab(name, focus) {
    overviewTab = TABS.indexOf(name) >= 0 ? name : 'activities';
    [[el.tabActivities, el.panelActivities, 'activities'], [el.tabApprovals, el.panelApprovals, 'approvals'],
      [el.tabIdentity, el.panelIdentity, 'identity']].forEach(function (row) {
      var on = row[2] === overviewTab;
      row[0].setAttribute('aria-selected', on ? 'true' : 'false');
      row[0].tabIndex = on ? 0 : -1;
      row[1].hidden = !on;
      if (on && focus) row[0].focus();
    });
    if (overviewTab === 'identity') { renderIdentity(); loadMemoryCount(); }
    if (overviewTab === 'approvals') loadApprovals();
    refreshActivities();
  }
  [el.tabActivities, el.tabApprovals, el.tabIdentity].forEach(function (tab) {
    tab.addEventListener('click', function () { selectTab(tab.getAttribute('data-tci-tab'), false); });
    tab.addEventListener('keydown', function (e) {
      if (e.key === 'ArrowLeft' || e.key === 'ArrowRight' || e.key === 'Home' || e.key === 'End') {
        e.preventDefault();
        var at = TABS.indexOf(overviewTab);
        var next = e.key === 'Home' ? 0 : e.key === 'End' ? TABS.length - 1
          : (at + (e.key === 'ArrowRight' ? 1 : TABS.length - 1)) % TABS.length;
        selectTab(TABS[next], true);
      }
    });
  });

  // --- 0.9.68: its activities, from its real runs ----------------------------------------------------
  var ACTIVITY_STATES = {
    attention: 'Aufmerksamkeit erforderlich', running: 'Läuft', waiting: 'Wartet', paused: 'Pausiert',
    partial: 'Teilweise erledigt', failed: 'Fehlgeschlagen', cancelled: 'Abgebrochen', done: 'Erledigt'
  };
  // The status sort: what needs the person first, what is done last (as the server orders its states).
  var ACTIVITY_ORDER = ['attention', 'running', 'waiting', 'paused', 'partial', 'failed', 'cancelled', 'done'];
  var ACTIVITY_OPEN = {attention: 1, running: 1, waiting: 1};
  // What the person is needed for while an activity needs their attention.
  var ACTIVITY_WAITS = {
    login: 'Ich brauche deine Anmeldung auf der Website.',
    verify: 'Die Website will eine Bestätigung von dir.',
    takeover: 'Du steuerst gerade die Website.',
    write_site: 'Ich warte auf deine Freigabe für diese Website.',
    write_commit: 'Ich warte auf deine Freigabe, bevor ich etwas absende.',
    research_plan: 'Mein Rechercheplan wartet auf deinen Start.'
  };
  var activities = null;     // {items, total, available, of: the TCI's id}; null while unknown
  var activitySort = 'updated';
  var activityOpen = 0;      // the id of the request shown with its history, 0 while the list shows
  var activityDetail = null; // its last answer from the server
  var activityTimer = null;
  var activityLoading = false;

  function pad2(n) { return (n < 10 ? '0' : '') + n; }
  // Today only its time, another day its date; with full, the date and the time.
  function when(iso, full) {
    var d = iso ? new Date(iso) : null;
    if (!d || isNaN(d.getTime())) return '';
    var now = new Date();
    var time = pad2(d.getHours()) + ':' + pad2(d.getMinutes());
    var date = pad2(d.getDate()) + '.' + pad2(d.getMonth() + 1) + '.' + d.getFullYear();
    var today = d.getFullYear() === now.getFullYear() && d.getMonth() === now.getMonth() && d.getDate() === now.getDate();
    if (full) return today && full === 'step' ? time : date + ', ' + time;
    return today ? time : date;
  }
  // A step as the chat's work view names it (js/coreui-work-events.js: umlauts, never the word for the Core).
  function stepTitle(title) {
    var work = window.CoreUIWorkEvents;
    return work && typeof work.displayTitle === 'function' ? work.displayTitle(title) : String(title || '');
  }
  function activityLine(a) {
    if (a.state === 'attention' && ACTIVITY_WAITS[a.wait]) return ACTIVITY_WAITS[a.wait];
    return a.last && a.last.title ? stepTitle(a.last.title) : '';
  }
  function paintChip(node, label, state) {
    var known = Object.prototype.hasOwnProperty.call(ACTIVITY_STATES, state);
    node.setAttribute('data-state', known ? state : 'failed');
    label.textContent = known ? ACTIVITY_STATES[state] : ACTIVITY_STATES.failed;
  }
  // The person's own words stay as they wrote them; a request without text gets a name of its own.
  function paintTitle(node, title) {
    if (title) { node.setAttribute('data-no-translate', ''); node.textContent = title; }
    else { node.removeAttribute('data-no-translate'); node.textContent = 'Auftrag ohne Text'; }
  }
  function sortedActivities() {
    var list = activities && Array.isArray(activities.items) ? activities.items.slice() : [];
    list.sort(function (a, b) {
      if (activitySort === 'status') {
        var byState = ACTIVITY_ORDER.indexOf(a.state) - ACTIVITY_ORDER.indexOf(b.state);
        if (byState !== 0) return byState;
      }
      var at = Date.parse(a.updated_at || '') || 0, bt = Date.parse(b.updated_at || '') || 0;
      return bt - at || Number(b.id) - Number(a.id);
    });
    return list;
  }
  function activityNote(text) {
    el.actNote.textContent = text || '';
    el.actNote.hidden = !text;
  }
  function renderActivities() {
    el.actList.replaceChildren();
    if (!activities) return;
    if (!activities.available) {
      activityNote('Für die Aktivitäten fehlt ein Datenbank-Update. Bitte den Inhaber, das Update auszuführen.');
      return;
    }
    sortedActivities().forEach(function (a) {
      var li = document.createElement('li');
      var row = document.createElement('button');
      row.type = 'button';
      row.className = 'tci-activity';
      row.setAttribute('data-activity-id', String(a.id));
      var main = document.createElement('span');
      main.className = 'tci-activity-main';
      var title = document.createElement('span');
      title.className = 'tci-activity-title';
      paintTitle(title, a.title);
      main.appendChild(title);
      var lineText = activityLine(a);
      if (lineText) {
        var line = document.createElement('span');
        line.className = 'tci-activity-last';
        line.textContent = lineText;
        main.appendChild(line);
      }
      var side = document.createElement('span');
      side.className = 'tci-activity-side';
      var chip = document.createElement('span');
      chip.className = 'tci-activity-chip';
      var light = document.createElement('i');
      light.setAttribute('aria-hidden', 'true');
      var label = document.createElement('span');
      chip.appendChild(light);
      chip.appendChild(label);
      paintChip(chip, label, a.state);
      var time = document.createElement('time');
      time.className = 'tci-activity-time';
      time.dateTime = a.updated_at || '';
      time.textContent = when(a.updated_at, false);
      side.appendChild(chip);
      side.appendChild(time);
      row.appendChild(main);
      row.appendChild(side);
      li.appendChild(row);
      el.actList.appendChild(li);
    });
    var shown = activities.items.length;
    if (!shown) activityNote('Noch keine Aktivitäten. Wenn du mir etwas aufträgst, erscheint es hier.');
    else if (activities.total > shown) activityNote('Hier stehen die ' + shown + ' zuletzt aktualisierten von ' + activities.total + ' Aktivitäten.');
    else activityNote('');
  }
  function getJson(url) {
    return fetch(url, {credentials: 'include', cache: 'no-store'}).then(function (r) {
      return r.json().catch(function () { return {}; }).then(function (d) {
        if (!r.ok || !d || !d.ok) {
          var err = new Error(errorText(d && d.error));
          err.code = d && d.error ? d.error : 'load_failed';
          throw err;
        }
        return d;
      });
    });
  }
  // Private workspace: a view of actual worker results and manually tracked goals.
  var ws = $('tciWorkspace'), wsList = $('tciWorkspaceList'), wsNote = $('tciWorkspaceNote');
  var wsView = '', wsData = null, wsEpoch = 0, wsWriting = false, wsGoalId = 0;
  var WS_LABELS = {feed:'Feed', ideas:'Ideen', goals:'Ziele'};
  var GOAL_CATEGORIES = {health:'Gesundheit',relationships:'Beziehungen',finance:'Finanzen',career:'Karriere',interests:'Interessen',productivity:'Produktivität',other:'Etwas anderes'};
  function workspaceNote(message) {
    wsNote.textContent = message || ''; wsNote.hidden = !message;
  }
  function workspaceResetGoal() {
    wsGoalId = 0; $('tciGoalForm').reset(); $('tciGoalCancel').hidden = true;
  }
  function closeWorkspace(focus) {
    if (ws.hidden) return;
    wsEpoch++; ws.hidden = true; wsData = null; wsWriting = false;
    wsList.replaceChildren(); $('tciGoalSuggestions').replaceChildren(); workspaceResetGoal(); $('tciFeedForm').reset(); workspaceNote('');
    document.documentElement.classList.remove('coreui-tci-overview-open');
    if (focus) $('btnDrawer').focus();
  }
  function workspaceOpen(view) {
    if (!WS_LABELS[view]) return;
    app.closeDrawer(); closeOverview(false);
    wsEpoch++; wsView = view; wsData = null; wsWriting = false; workspaceResetGoal();
    $('tciWorkspaceTitle').textContent = WS_LABELS[view];
    ['Feed','Ideas','Goals'].forEach(function (name) { $('tciWorkspace'+name).hidden = name.toLowerCase() !== view; });
    ws.hidden = false; document.documentElement.classList.add('coreui-tci-overview-open');
    wsList.replaceChildren(); $('tciGoalSuggestions').replaceChildren(); workspaceLoad(); $('tciWorkspaceClose').focus();
  }
  function workspaceLoad() {
    var epoch = wsEpoch, id = tci() && tci().id;
    workspaceNote('Wird geladen …');
    if (!usable()) { workspaceNote('Die persönliche TCI ist nicht verfügbar.'); workspaceControls(); return; }
    getJson(API+'?action=workspace').then(function (d) {
      if (epoch !== wsEpoch || ws.hidden || !tci() || tci().id !== id || d.tci_id !== id) return;
      wsData = d; workspaceNote(''); renderWorkspace();
    }).catch(function (err) {
      if (epoch === wsEpoch) { workspaceNote(err.message); workspaceControls(); }
    });
    workspaceControls();
  }
  function workspaceControls() {
    var disabled = !wsData || wsWriting;
    Array.prototype.forEach.call(ws.querySelectorAll('form input, form select, form textarea, form button'),function (n) {
      n.disabled = disabled || (n.closest('#tciFeedForm') && !!(wsData && wsData.paused));
    });
    Array.prototype.forEach.call(ws.querySelectorAll('#tciWorkspaceList button, #tciGoalSuggestions button'), function (b) { b.disabled = disabled; });
    var feed = $('tciFeedAuto');
    feed.disabled = disabled || (!!(wsData && wsData.paused) && !wsData.auto_feed_enabled);
    $('tciFeedAutoRepeat').disabled = disabled || !!(wsData && wsData.paused);
    ['tciIdeasAuto','tciGoalsAuto'].forEach(function (id) { $(id).disabled = disabled || (!!(wsData && wsData.paused) && !wsData.initiative_enabled); });
    $('tciProactiveOn').disabled = disabled || !wsData || !wsData.initiative_enabled || (!!wsData.paused && !(wsData.proactive && wsData.proactive.on));
    ['tciProactiveWeb','tciProactiveStart','tciProactiveEnd','tciProactiveZone','tciProactiveTaboos','tciProactiveSave'].forEach(function(id) { $(id).disabled=disabled; });
  }
  function workspaceMutation(body, success, after) {
    if (!usable() || !wsData || wsWriting) return;
    var epoch = wsEpoch, id = tci().id;
    wsWriting = true; workspaceControls(); workspaceNote('');
    post(body).then(function (d) {
      if (epoch !== wsEpoch || !tci() || id !== tci().id || d.tci_id !== id) return;
      if (body.action === 'workspace_goal' || body.action === 'workspace_feed_auto' || body.action === 'workspace_initiative' || body.action === 'workspace_proactive') wsData = d;
      if (body.action === 'result_feedback') {
        ['feed','ideas','goal_suggestions'].forEach(function(key){(wsData[key]||[]).forEach(function(item){if(Number(item.message_id)===Number(d.message_id)) item.actions=d.actions;});});
        window.dispatchEvent(new CustomEvent('coreai:tci-result-feedback',{detail:d}));
      }
      if (body.action === 'workspace_goal') workspaceResetGoal();
      if (after) after();
      renderWorkspace(); workspaceNote(success);
    }).catch(function (err) {
      if (epoch === wsEpoch) { renderWorkspace(); workspaceNote(err.message); }
    }).then(function () {
      if (epoch === wsEpoch) { wsWriting = false; workspaceControls(); }
    });
  }
  function workspaceButton(parent,label,fn) {
    var b=node('button','',label); b.type='button'; b.addEventListener('click',fn); parent.appendChild(b);
  }
  function workspaceFeedback(actions,item) {
    var a=item.actions;
    if (!a || a.kind==='checkin') return;
    function save(value){workspaceMutation({action:'result_feedback',id:Number(item.message_id),feedback:value},'Rückmeldung gespeichert.');}
    if (a.kind==='news' && a.feedback!=='interested') workspaceButton(actions,'Mehr davon',function(){save('interested');});
    if (a.feedback!=='dismissed') workspaceButton(actions,a.kind==='idea'?'Verwerfen':'Nicht interessiert',function(){save('dismissed');});
    if (a.kind==='task' && a.feedback!=='resolved') workspaceButton(actions,'Erledigt',function(){save('resolved');});
    if (a.feedback) {
      actions.appendChild(node('span','tci-activities-note',({interested:'Interesse gespeichert.',dismissed:'Nicht erneut vorschlagen.',resolved:'Als erledigt gespeichert.'})[a.feedback]||''));
      workspaceButton(actions,'Rückmeldung zurücknehmen',function(){save('');});
    }
  }
  function workspaceDownload(item) {
    var name=String(item.title || 'TCI').replace(/[^\p{L}\p{N}._ -]/gu,'_').slice(0,90).trim() || 'TCI';
    var url=URL.createObjectURL(new Blob([String(item.text || '')],{type:'text/markdown;charset=utf-8'}));
    var a=document.createElement('a'); a.href=url; a.download=name+'.md'; document.body.appendChild(a); a.click(); a.remove(); setTimeout(function(){URL.revokeObjectURL(url);},1000);
  }
  function workspaceText(text) { return window.CoreUIUiLanguage ? window.CoreUIUiLanguage.t(text) : text; }
  function workspaceDiscuss(text, messageId) {
    if (!usable() || !wsData || wsData.paused) return;
    closeWorkspace(false);
    Promise.resolve(messageId ? app.revealMessage(messageId) : app.newChat()).then(function () {
      var input = $('inputMessage');
      if (!input || input.disabled) return;
      // Preserve any draft the user had before opening the workspace.
      input.value = (input.value ? input.value+'\n\n' : '')+text;
      input.dispatchEvent(new Event('input',{bubbles:true})); input.focus();
    }).catch(function () { say('Der Chat konnte nicht geöffnet werden.'); });
  }
  function renderWorkspace() {
    wsList.replaceChildren();
    if (!wsData || ws.hidden) { workspaceControls(); return; }
    $('tciFeedAuto').checked = wsData.auto_feed_enabled === true;
    $('tciFeedAutoRepeat').value = String(wsData.auto_feed_repeat_minutes || 60);
    $('tciIdeasAuto').checked = $('tciGoalsAuto').checked = wsData.initiative_enabled === true;
    var proactive=wsData.proactive || {};
    $('tciProactiveOn').checked=proactive.on===true;
    $('tciProactiveWeb').checked=proactive.public_web===true;
    $('tciProactiveStart').value=proactive.start || '00:00';
    $('tciProactiveEnd').value=proactive.end || '00:00';
    $('tciProactiveZone').value=proactive.timezone || (Intl.DateTimeFormat().resolvedOptions().timeZone || 'UTC');
    $('tciProactiveTaboos').value=proactive.taboos || '';
    var status = $('tciFeedAutoStatus'); status.replaceChildren();
    if (wsData.auto_feed_enabled) {
      status.appendChild(node('span','',wsData.paused?'Pausiert':(BG_STATES[wsData.auto_feed_status] || 'Wartet')));
      var next = new Date(wsData.auto_feed_next || '');
      if (!isNaN(next.getTime()) && !wsData.paused) {
        status.appendChild(document.createTextNode(' · '));
        status.appendChild(node('span','','Nächster Lauf:'));
        var stamp=node('time','',' '+next.toLocaleString(document.documentElement.lang === 'en' ? 'en-GB' : 'de-DE',{dateStyle:'short',timeStyle:'short'}));
        stamp.dateTime=next.toISOString(); status.appendChild(stamp);
      }
      if (wsData.auto_feed_error) status.appendChild(node('p','',backgroundError(wsData.auto_feed_error)));
    }
    var suggestions=$('tciGoalSuggestions'); suggestions.replaceChildren();
    if (wsView==='goals') {
      var existing=Array.isArray(wsData.goals)?wsData.goals:[];
      (Array.isArray(wsData.goal_suggestions)?wsData.goal_suggestions:[]).forEach(function (item) {
        var title=String(item.title || '').slice(0,200);
        if (!title || existing.some(function (goal) { return goal.title===title; })) return;
        var card=node('li','tci-background-card');
        card.appendChild(node('span','tci-activities-note','Zielvorschlag'));
        var heading=node('strong','',title); heading.setAttribute('data-no-translate',''); card.appendChild(heading);
        var note=node('p','tci-workspace-text',String(item.text || '')); note.setAttribute('data-no-translate',''); card.appendChild(note);
        var actions=node('div','tci-workspace-actions');
        workspaceButton(actions,'Als Ziel übernehmen',function () {
          workspaceMutation({action:'workspace_goal',operation:'save',id:0,title:title,note:String(item.text || '').slice(0,4000),category:'other'},'Ziel gespeichert.');
        });
        workspaceFeedback(actions,item);
        card.appendChild(actions); suggestions.appendChild(card);
      });
    }
    var entries=Array.isArray(wsData[wsView])?wsData[wsView]:[];
    if (!entries.length) wsList.appendChild(node('li','tci-activities-note',
      wsView==='feed'?'Noch keine Feed-Ergebnisse.':wsView==='ideas'?'Noch keine Ideen aus der Eigeninitiative.':'Noch keine Ziele.'));
    entries.forEach(function (item) {
      var card=node('li','tci-background-card'); card.setAttribute('data-workspace-id',String(item.id || item.message_id));
      var title=node('strong','',String(item.title || '')); title.setAttribute('data-no-translate',''); card.appendChild(title);
      var actions=node('div','tci-workspace-actions');
      if (wsView==='goals') {
        card.appendChild(node('span','tci-activities-note',GOAL_CATEGORIES[item.category] || GOAL_CATEGORIES.other));
        card.appendChild(node('strong','',item.completed?'Erledigt':'Offen'));
        var note=node('p','tci-workspace-text',String(item.note || '')); note.setAttribute('data-no-translate',''); card.appendChild(note);
        workspaceButton(actions,item.completed?'Wieder öffnen':'Abschließen',function () { workspaceMutation({action:'workspace_goal',operation:item.completed?'reopen':'complete',id:item.id},'Ziel gespeichert.'); });
        workspaceButton(actions,'Bearbeiten',function () {
          wsGoalId=item.id; $('tciGoalTitle').value=item.title; $('tciGoalCategory').value=item.category; $('tciGoalNote').value=item.note; $('tciGoalCancel').hidden=false; $('tciGoalTitle').focus();
        });
        workspaceButton(actions,'Löschen',function () { if(window.confirm('Dieses Ziel löschen?')) workspaceMutation({action:'workspace_goal',operation:'delete',id:item.id},'Ziel gelöscht.'); });
        if (!wsData.paused) workspaceButton(actions,'Besprechen',function () { workspaceDiscuss(workspaceText('Ich möchte dieses Ziel mit dir besprechen:')+' '+item.title+'\n'+item.note,0); });
      } else {
        card.appendChild(node('span','tci-activities-note',String(item.created_at || '')));
        // Links are actual read-only evidence. The report remains a plain text view.
        var body=node('p','tci-workspace-text',String(item.text || '')); body.setAttribute('data-no-translate',''); card.appendChild(body);
        var sources=node('div','tci-workspace-sources');
        (Array.isArray(item.sources)?item.sources:[]).forEach(function (url) {
          try {
            var parsed=new URL(url);
            if (parsed.protocol!=='https:' && parsed.protocol!=='http:') return;
            var a=node('a','',parsed.hostname); a.href=parsed.href; a.target='_blank'; a.rel='noopener noreferrer'; a.title=parsed.href; sources.appendChild(a);
          } catch (_) {}
        });
        if (sources.childElementCount) card.appendChild(sources);
        workspaceButton(actions,'Im Chat ansehen',function () { closeWorkspace(false); app.revealMessage(item.message_id); });
        if (item.proposal_type==='draft') workspaceButton(actions,'Entwurf herunterladen',function () { workspaceDownload(item); });
        if (!wsData.paused) {
          workspaceButton(actions,'Diskutieren',function () { workspaceDiscuss(workspaceText('Ich möchte diesen Eintrag mit dir besprechen:')+' '+item.title,item.message_id); });
          if (wsView==='ideas') workspaceButton(actions,'Als Aufgabe übernehmen',function () {
            workspaceMutation({action:'background_create',goal:(workspaceText('Setze diese Idee um:')+' '+item.title+'\n'+item.text).slice(0,2000),repeat_minutes:0},'Auftrag hinzugefügt.');
          });
        }
      }
      if (wsView!=='goals') workspaceFeedback(actions,item);
      card.appendChild(actions); wsList.appendChild(card);
    });
    workspaceControls();
  }
  Array.prototype.forEach.call(document.querySelectorAll('[data-tci-workspace]'),function (b) {
    b.addEventListener('click',function () { workspaceOpen(b.getAttribute('data-tci-workspace')); });
  });
  $('tciWorkspaceClose').addEventListener('click',function () { closeWorkspace(true); });
  ws.addEventListener('click',function (e) { if (e.target===ws) closeWorkspace(true); });
  [$('tciFeedActivities'),$('tciIdeasActivities')].forEach(function (b) {
    b.addEventListener('click',function () { closeWorkspace(false); overviewTab='activities'; openOverview(); });
  });
  $('tciFeedAuto').addEventListener('change',function () {
    workspaceMutation({action:'workspace_feed_auto',on:this.checked,repeat_minutes:Number($('tciFeedAutoRepeat').value)},'Einstellung gespeichert.');
  });
  $('tciFeedAutoRepeat').addEventListener('change',function () {
    // When off, choose the interval without enabling web research; it is saved
    // together with the explicit opt-in when the checkbox is turned on.
    if (wsData && wsData.auto_feed_enabled) workspaceMutation({action:'workspace_feed_auto',on:true,repeat_minutes:Number(this.value)},'Einstellung gespeichert.');
  });
  ['tciIdeasAuto','tciGoalsAuto'].forEach(function (id) {
    $(id).addEventListener('change',function () { workspaceMutation({action:'workspace_initiative',on:this.checked},'Einstellung gespeichert.'); });
  });
  $('tciProactiveForm').addEventListener('submit',function (e) {
    e.preventDefault();
    workspaceMutation({action:'workspace_proactive',on:$('tciProactiveOn').checked,public_web:$('tciProactiveWeb').checked,start:$('tciProactiveStart').value,end:$('tciProactiveEnd').value,timezone:$('tciProactiveZone').value.trim(),taboos:$('tciProactiveTaboos').value},'Einstellung gespeichert.');
  });
  $('tciFeedForm').addEventListener('submit',function (e) {
    e.preventDefault(); var topic=$('tciFeedTopic').value.trim();
    if (topic) workspaceMutation({action:'workspace_feed_create',topic:topic,repeat_minutes:Number($('tciFeedRepeat').value)},'Feed-Thema hinzugefügt.',function () { $('tciFeedForm').reset(); });
  });
  $('tciGoalForm').addEventListener('submit',function (e) {
    e.preventDefault(); workspaceMutation({action:'workspace_goal',operation:'save',id:wsGoalId,title:$('tciGoalTitle').value,note:$('tciGoalNote').value,category:$('tciGoalCategory').value},'Ziel gespeichert.');
  });
  $('tciGoalCancel').addEventListener('click',workspaceResetGoal);
  window.addEventListener('coreai:personal-tci',function (e) {
    var next=e && e.detail && e.detail.state;
    if (!ws.hidden && (!next || !next.available || !next.tci || (wsData && wsData.tci_id!==next.tci.id))) closeWorkspace(false);
  });
  document.addEventListener('keydown',function (e) {
    if (e.key==='Escape' && !ws.hidden) { e.preventDefault(); closeWorkspace(true); }
    if (e.key==='Tab' && !ws.hidden) {
      var nodes=Array.prototype.filter.call(ws.querySelectorAll('button,a,input,select,textarea,summary'),function (n) { return !n.disabled && n.getClientRects().length; });
      if (!nodes.length) return;
      if (e.shiftKey && document.activeElement===nodes[0]) { e.preventDefault(); nodes[nodes.length-1].focus(); }
      else if (!e.shiftKey && document.activeElement===nodes[nodes.length-1]) { e.preventDefault(); nodes[0].focus(); }
    }
  });

  // Persistent background tasks have their own receipts, not invented chat turns.
  var background = null, bgLoading = false, bgWriting = false, bgEpoch = 0, bgEditing = null;
  var BG_STATES = {queued:'Wartet', running:'Läuft', paused:'Pausiert', done:'Erledigt', failed:'Fehlgeschlagen', cancelled:'Abgebrochen'};
  function bgNote(text) {
    el.bgNote.textContent = text || '';
    el.bgNote.hidden = !text;
  }
  function bgButton(label, fn) {
    var button = document.createElement('button');
    button.type = 'button'; button.textContent = label;
    button.disabled = bgWriting;
    button.addEventListener('click', fn);
    return button;
  }
  function bgEditCard(card, item) {
    var draft = bgEditing;
    var form = document.createElement('form'); form.className = 'tci-background-form';
    form.setAttribute('data-background-edit', '');
    var goal = document.createElement('textarea');
    goal.id = 'tciBgEditGoal'; goal.rows = 4; goal.maxLength = 2000; goal.required = true; goal.value = draft.goal;
    goal.disabled = bgWriting;
    var goalLabel = node('label', '', 'Auftrag im Hintergrund'); goalLabel.htmlFor = goal.id;
    goal.addEventListener('input', function () { draft.goal = goal.value; });
    var repeat = el.bgRepeat.cloneNode(true); repeat.id = 'tciBgEditRepeat'; repeat.value = String(draft.repeat);
    repeat.disabled = bgWriting;
    var repeatLabel = node('label', '', 'Wiederholung'); repeatLabel.htmlFor = repeat.id;
    repeat.addEventListener('change', function () { draft.repeat = Number(repeat.value); });
    var restart = ['done','failed','cancelled'].indexOf(item.status) >= 0;
    var hint = node('p', 'tci-activities-note', restart
      ? 'Der Auftrag wird mit den gespeicherten Angaben neu gestartet. Bisherige Chatnachrichten bleiben erhalten.'
      : 'Änderungen starten die Verarbeitung neu. Pausierte Aufträge bleiben pausiert.');
    var controls = document.createElement('div'); controls.className = 'tci-background-actions';
    var save = document.createElement('button'); save.type = 'submit';
    save.textContent = restart ? 'Speichern und starten' : 'Auftrag speichern';
    save.disabled = bgWriting || (background.paused && item.status !== 'paused');
    controls.appendChild(save);
    controls.appendChild(bgButton('Abbrechen', function () { bgEditing=null; renderBackground(); loadBackground(); }));
    form.append(goalLabel, goal, repeatLabel, repeat, hint, controls);
    form.addEventListener('submit', function (e) {
      e.preventDefault();
      if (!draft.goal.trim() || save.disabled) return;
      mutateBackground({action:'background_edit',id:item.id,goal:draft.goal.trim(),repeat_minutes:draft.repeat});
    });
    card.appendChild(form);
  }
  function backgroundError(code) {
        var errors = {
          capability_unavailable:'Ein benötigtes Werkzeug ist nicht verfügbar oder nicht erlaubt.',
          core_unavailable:'Der ausgewählte TCI-Core ist nicht verfügbar.',
          core_no_response:'Der Core hat keine verwertbare Antwort geliefert.',
          invalid_plan:'Der Core konnte keinen gültigen Arbeitsplan erstellen.',
          daily_message_limit:'Das tägliche Nachrichtenlimit ist erreicht.',
          source_missing:'Der ursprüngliche Auftrag oder Gesprächsbezug fehlt.',
          source_changed:'Der ursprüngliche Auftrag wurde während der Bearbeitung geändert.',
          empty_result:'Der Core hat kein verwertbares Ergebnis erstellt.',
          worker_lost:'Die Verarbeitung wurde unterbrochen.',
          worker_error:'Interner Fehler im Hintergrunddienst.',
          worker_bootstrap:'Der Hintergrunddienst konnte nicht gestartet werden.',
          worker_core:'Der Core konnte nicht für den Auftrag vorbereitet werden.',
          worker_plan:'Fehler bei der Erstellung des Arbeitsplans.',
          worker_search:'Fehler beim Abrufen der Quellen.',
          worker_report:'Fehler bei der Erstellung des Berichts.',
          worker_publish:'Fehler beim Speichern des Ergebnisses im Chat.',
          web_no_results:'Die Websuche hat keine verwertbaren Quellen gefunden.',
          no_new_sources:'Keine neuen Quellen seit dem letzten Bericht.',
          no_topic:'Noch kein passendes öffentliches Thema erkannt.',
          no_relevant_sources:'Keine neuen passenden Ergebnisse gefunden.',
          no_news_articles:'Keine konkreten Nachrichtenartikel gefunden.',
          invalid_news_report:'Keine verwertbare Nachrichtenzusammenfassung erstellt.'
        };
    return errors[code] || 'Der Auftrag konnte nicht abgeschlossen werden.';
  }
  function renderBackground() {
    var valid = background && tci() && background.tci_id === tci().id && background.available === true;
    el.background.hidden = !valid;
    if (!valid) { el.bgList.replaceChildren(); return; }
    // Keep the user's choice while the POST is pending; restore the authoritative
    // server state when it succeeds or fails. Do not bounce the checkbox on tap.
    if (!bgWriting) el.bgEnabled.checked = background.enabled === true;
    el.bgEnabled.disabled = bgWriting;
    el.bgGoal.disabled = el.bgRepeat.disabled = el.bgAdd.disabled = bgWriting || background.paused === true;
    var items = Array.isArray(background.items) ? background.items : [];
    el.bgList.replaceChildren();
    items.forEach(function (item) {
      var card = document.createElement('li');
      card.className = 'tci-background-card'; card.setAttribute('data-background-id', String(item.id));
      var title = document.createElement('strong');
      if (item.origin !== 'feed') title.setAttribute('data-no-translate', '');
      title.textContent = item.origin==='feed'?'Automatischer Feed':String(item.goal || '');
      card.appendChild(title);
      var status = document.createElement('span');
      status.appendChild(node('span', '', BG_STATES[item.status] || BG_STATES.failed));
      if (item.origin === 'initiative') { status.appendChild(document.createTextNode(' · ')); status.appendChild(node('span','','Eigeninitiative')); }
      if (Number(item.priority) === 2) { status.appendChild(document.createTextNode(' · ')); status.appendChild(node('span','','Hohe Priorität')); }
      var repeat = Number(item.repeat_minutes || 0);
      var repeatLabels = {60:'Stündlich',180:'Alle 3 Stunden',360:'Alle 6 Stunden',1440:'Täglich'};
      if (repeatLabels[repeat]) {
        status.appendChild(document.createTextNode(' · '));
        status.appendChild(node('span', '', repeatLabels[repeat]));
      }
      card.appendChild(status);
      if (item.status === 'queued' && item.next_run_at) {
        var next = new Date(item.next_run_at);
        if (!isNaN(next.getTime())) {
          var timing = document.createElement('p'); timing.className = 'tci-activities-note';
          timing.appendChild(node('span', '', 'Nächster Lauf:'));
          var stamp = document.createElement('time'); stamp.dateTime = next.toISOString();
          stamp.textContent = ' ' + next.toLocaleString(document.documentElement.lang === 'en' ? 'en-GB' : 'de-DE', {dateStyle:'short',timeStyle:'short'});
          timing.appendChild(stamp); card.appendChild(timing);
        }
      }
      // The edit draft lives independently of the polled task list.
      if (bgEditing && bgEditing.id === item.id) {
        bgEditCard(card, item); el.bgList.appendChild(card); return;
      }
      var actions = document.createElement('div'); actions.className = 'tci-background-actions';
      function op(name, label) { actions.appendChild(bgButton(label, function () { mutateBackground({action:'background_update',id:item.id,operation:name}); })); }
      if (item.origin==='feed') actions.appendChild(bgButton('Feed verwalten',function () { closeOverview(false); workspaceOpen('feed'); }));
      else {
      if (item.status === 'queued' || item.status === 'running') op('pause','Pausieren');
      if (item.status === 'paused') op('resume','Fortsetzen');
      if (item.status === 'queued' || item.status === 'paused') op(Number(item.priority) === 2 ? 'normal' : 'high', Number(item.priority) === 2 ? 'Normale Priorität' : 'Hohe Priorität');
      if (['queued','running','paused'].indexOf(item.status) >= 0) op('cancel','Abbrechen');
      }
      if (item.origin === 'manual') actions.appendChild(bgButton('Bearbeiten', function () {
        bgEditing={id:item.id,goal:String(item.goal||''),repeat:repeat}; bgEpoch++; bgNote(''); renderBackground();
        var field=document.getElementById('tciBgEditGoal'); if (field) field.focus();
      }));
      if (item.origin !== 'feed' || ['done','failed','cancelled'].indexOf(item.status) >= 0) {
        actions.appendChild(bgButton('Löschen', function () {
          if (window.confirm('Diesen Auftrag löschen? Bisherige Chatnachrichten bleiben erhalten.')) {
            if (bgEditing && bgEditing.id===item.id) bgEditing=null;
            mutateBackground({action:'background_delete',id:item.id});
          }
        }));
      }
      if (Number(item.result_message_id) > 0) actions.appendChild(bgButton('Im Chat ansehen', function () {
        closeOverview(false);
        app.revealMessage(Number(item.result_message_id));
      }));
      if (item.status === 'failed' || (item.status === 'queued' && item.error)) {
        var hint = node('p', 'tci-activities-note', backgroundError(item.error));
        card.appendChild(hint);
        if (item.status === 'failed' && item.origin === 'manual') {
          op('retry','Erneut versuchen');
          if (!repeat) {
            op('retry_hourly','Stündlich wiederholen');
            op('retry_daily','Täglich wiederholen');
          }
        }
      }
      card.appendChild(actions); el.bgList.appendChild(card);
    });
  }
  function loadBackground() {
    if (!activitiesShown() || bgLoading || bgWriting || bgEditing) return;
    var id = tci().id, epoch = bgEpoch;
    bgLoading = true;
    getJson(API + '?action=background').then(function (d) {
      if (!tci() || tci().id !== id || epoch !== bgEpoch || d.tci_id !== id) return;
      background = d; renderBackground();
    }).catch(function () {}).then(function () { bgLoading = false; });
  }
  function mutateBackground(body) {
    if (!usable() || bgWriting) return;
    var id = tci().id;
    bgWriting = true; bgEpoch++; renderBackground(); bgNote('');
    post(body).then(function (d) {
      if (!tci() || tci().id !== id || d.tci_id !== id) return;
      background = d;
      if (body.action === 'background_edit') bgEditing=null;
      if (body.action === 'background_edit') bgNote('Auftrag gespeichert.');
      if (body.action === 'background_delete') bgNote('Auftrag gelöscht.');
      if (body.action === 'background_create') { el.bgGoal.value = ''; el.bgRepeat.value = '0'; }
      if (body.action === 'background_create' && app.refresh) app.refresh();
    }).catch(function (err) {
      if (tci() && tci().id === id) bgNote(err.message);
    }).then(function () { bgWriting = false; renderBackground(); scheduleActivities(); });
  }
  el.bgEnabled.addEventListener('change', function () { mutateBackground({action:'background_enable',on:el.bgEnabled.checked}); });
  el.bgForm.addEventListener('submit', function (e) {
    e.preventDefault();
    var goal = el.bgGoal.value.trim();
    if (goal) mutateBackground({action:'background_create',goal:goal,repeat_minutes:Number(el.bgRepeat.value)});
  });

  function activitiesShown() { return !el.ov.hidden && overviewTab === 'activities' && usable(); }
  function refreshActivities() {
    if (!activitiesShown()) { scheduleActivities(); return; }
    if (activityOpen) loadActivity(activityOpen); else { loadActivities(); loadBackground(); }
  }
  function loadActivities() {
    if (!activitiesShown() || activityLoading) return;
    var forId = tci().id;
    if (activities && activities.of !== forId) activities = null;
    if (!activities) { el.actList.replaceChildren(); activityNote('Aktivitäten werden geladen …'); }
    activityLoading = true;
    getJson(API + '?action=activities').then(function (d) {
      if (!tci() || tci().id !== forId) return;
      activities = {items: Array.isArray(d.items) ? d.items : [], total: Number(d.total) || 0,
        available: d.available !== false, of: forId};
      renderActivities();
    }).catch(function (err) {
      // A list already shown stays until the next reading works; a general failure gets the activities' own words.
      var general = !err.code || err.code === 'load_failed' || err.code === 'personal_tci_failed' || !ERRORS[err.code];
      if (!activities) activityNote(general ? 'Die Aktivitäten konnten nicht geladen werden. Versuche es gleich noch einmal.' : err.message);
    }).then(function () { activityLoading = false; scheduleActivities(); });
  }
  function scheduleActivities() {
    if (activityTimer) { clearTimeout(activityTimer); activityTimer = null; }
    if (!activitiesShown()) return;
    var items = activityOpen && activityDetail ? [activityDetail] : (activities && activities.items) || [];
    var open = items.some(function (a) { return ACTIVITY_OPEN[a.state] === 1; })
      || !!(background && background.items && background.items.some(function(a) { return a.status === 'running' || (a.status === 'queued' && (!a.next_run_at || Date.parse(a.next_run_at) <= Date.now())); }));
    activityTimer = setTimeout(function () { activityTimer = null; refreshActivities(); }, open ? 5000 : 30000);
  }
  el.actSort.addEventListener('change', function () {
    activitySort = el.actSort.value === 'status' ? 'status' : 'updated';
    renderActivities();
  });
  el.actList.addEventListener('click', function (e) {
    var row = e.target.closest ? e.target.closest('[data-activity-id]') : null;
    if (row) openActivity(Number(row.getAttribute('data-activity-id')) || 0);
  });

  // One activity with its history.
  function renderDetail(a, history) {
    paintTitle(el.actTitle, a.title);
    paintChip(el.actState, el.actStateText, a.state);
    var note = a.state === 'attention' && ACTIVITY_WAITS[a.wait] ? ACTIVITY_WAITS[a.wait]
      : a.state === 'paused' ? 'Ich wurde unterbrochen, bevor ich fertig war. Im Chat siehst du, ob ich weitermachen kann.'
      : a.state === 'partial' ? 'Ich habe nicht alles herausgefunden. Im Chat steht, was noch fehlt.' : '';
    el.actDetailNote.textContent = note;
    el.actDetailNote.hidden = !note;
    el.actCreated.textContent = when(a.created_at, true);
    el.actUpdated.textContent = when(a.updated_at, true);
    el.actLast.textContent = a.last && a.last.title ? stepTitle(a.last.title) : 'Noch keine Schritte aufgezeichnet.';
    renderDecision(a);
    el.actHistory.replaceChildren();
    if (!Array.isArray(history)) {
      var wait = document.createElement('li');
      wait.className = 'tci-activity-history-note';
      wait.textContent = 'Verlauf wird geladen …';
      el.actHistory.appendChild(wait);
      return;
    }
    if (!history.length) {
      var none = document.createElement('li');
      none.className = 'tci-activity-history-note';
      none.textContent = 'Noch keine Schritte aufgezeichnet.';
      el.actHistory.appendChild(none);
    }
    history.forEach(function (step) {
      var li = document.createElement('li');
      li.setAttribute('data-state', String(step.state || 'info'));
      var time = document.createElement('time');
      time.dateTime = step.time || '';
      time.textContent = when(step.time, 'step');
      var text = document.createElement('span');
      text.textContent = stepTitle(step.title);
      li.appendChild(time);
      li.appendChild(text);
      el.actHistory.appendChild(li);
    });
  }
  // 0.9.69: what waits for the person right here (the same request as in the chat; the server checks it again).
  var BROWSE_VERBS = {submit: 'Absenden', publish: 'Veröffentlichen', send: 'Senden', save: 'Speichern',
    'delete': 'Löschen', upload: 'Hochladen', accept: 'Zustimmen'};
  var ARM_MS = 1000;
  var decisionKey = '';      // the request the box shows, so a refresh keeps its armed buttons
  var decisionBusy = false;
  function node(tag, cls, text) {
    var n = document.createElement(tag);
    if (cls) n.className = cls;
    if (text != null) n.textContent = text;
    return n;
  }
  function decisionButton(label, primary, onClick, disabled) {
    var b = node('button', 'tci-decision-btn' + (primary ? ' is-primary' : ''), label);
    b.type = 'button';
    b.disabled = !!disabled || decisionBusy;
    b.addEventListener('click', onClick);
    return b;
  }
  function decisionDone(text, id) {
    decisionBusy = false;
    decisionKey = '';
    say(text);
    if (activityOpen === id) loadActivity(id);
  }
  function decisionFailed(err) {
    decisionBusy = false;
    decisionKey = '';
    say(err && err.message ? err.message : errorText(''));
    if (activityOpen) loadActivity(activityOpen);
  }
  function postTo(url, body) {
    return fetch(url, {method: 'POST', credentials: 'include', cache: 'no-store',
      headers: {'Content-Type': 'application/json', 'X-COREUI-CSRF': app.csrf()}, body: JSON.stringify(body)})
      .then(function (r) {
        return r.json().catch(function () { return {}; }).then(function (d) {
          if (!r.ok || !d || !d.ok) {
            var err = new Error(errorText(d && d.error));
            err.code = d && d.error ? d.error : '';
            throw err;
          }
          return d;
        });
      });
  }
  function decideResearch(d, action) {
    if (decisionBusy) return;
    var id = activityOpen;
    decisionBusy = true;
    renderDecision(activityDetail || {decision: d});
    postTo(app.apiBase + '/deep_research.php', {action: action, id: Number(d.id) || 0}).then(function () {
      decisionDone(action === 'start' ? 'Ich fange mit der Recherche an.' : 'Die Recherche ist abgebrochen.', id);
    }).catch(decisionFailed);
  }
  function decideBrowser(d, decision) {
    if (decisionBusy) return;
    var id = activityOpen;
    var w = d.wait || {};
    var body = {session_id: String(d.session_id || ''), job_id: Number(d.job_id) || 0, decision: decision};
    if (decision !== 'stop') { body.seq = Number(w.seq) || 0; body.write_id = Number(w.write_id) || 0; }
    decisionBusy = true;
    renderDecision(activityDetail || {decision: d});
    postTo(app.apiBase + '/console_browse_write.php', body).then(function () {
      decisionDone({allow: 'Erlaubt. Ich bereite die Änderungen vor.', confirm: 'Bestätigt. Ich führe es genau einmal aus.',
        stop: 'Schreiben beendet. In diesem Auftrag ändere ich nichts mehr.'}[decision]
        || (w.kind === 'write_commit' ? 'Nicht ausgeführt. Ich mache ohne diese Änderung weiter.' : 'Nicht erlaubt. Ich ändere hier nichts.'), id);
    }).catch(decisionFailed);
  }
  function renderDecision(a) {
    var box = el.actDecision;
    var d = a && a.decision;
    box.replaceChildren();
    if (!d || (d.type !== 'research' && d.type !== 'browser')) { box.hidden = true; decisionKey = ''; return; }
    var key = d.type === 'research' ? 'r' + d.id + d.status : 'b' + d.job_id + ':' + ((d.wait && d.wait.seq) || 0);
    var fresh = key !== decisionKey;
    decisionKey = key;
    var actions = node('div', 'tci-decision-actions');
    if (d.type === 'research') {
      box.appendChild(node('p', 'tci-decision-title', d.title ? 'Rechercheplan: ' + d.title : 'Rechercheplan'));
      if (Array.isArray(d.steps) && d.steps.length) {
        var steps = node('ol', 'tci-decision-steps');
        d.steps.slice(0, 12).forEach(function (step) { steps.appendChild(node('li', '', String(step))); });
        box.appendChild(steps);
      }
      if (d.status === 'editing') box.appendChild(node('p', 'tci-decision-hint', 'Ich überarbeite den Plan gerade nach deiner Nachricht.'));
      else if (!d.may_start) box.appendChild(node('p', 'tci-decision-hint', 'Eine gründliche Recherche darf ich gerade nicht starten. Du kannst es unter Freigaben ändern.'));
      if (d.status === 'planned') actions.appendChild(decisionButton('Starten', true, function () { decideResearch(d, 'start'); }, !d.may_start));
      actions.appendChild(decisionButton('Abbrechen', false, function () { decideResearch(d, 'cancel'); }));
    } else {
      var w = d.wait || {};
      var host = String(w.host || '') || 'dieser Seite';
      var commit = w.kind === 'write_commit';
      box.appendChild(node('p', 'tci-decision-title', commit ? (BROWSE_VERBS[w.action] || 'Ausführen') + ' auf ' + host + '?'
        : 'Darf ich auf ' + host + ' etwas ändern?'));
      if (w.label) box.appendChild(node('p', 'tci-decision-hint', String(w.label)));
      if (commit && Array.isArray(w.fields) && w.fields.length) {
        var fields = node('ul', 'tci-decision-fields');
        w.fields.forEach(function (f) {
          var li = node('li');
          li.appendChild(node('strong', '', String(f.label || 'Feld')));
          li.appendChild(node('span', '', String(f.preview || '')));
          fields.appendChild(li);
        });
        box.appendChild(fields);
      }
      if (!d.may_allow) box.appendChild(node('p', 'tci-decision-hint', 'Auf Webseiten handeln darf ich gerade nicht. Du kannst es unter Freigaben ändern.'));
      var yes = decisionButton(commit ? 'Bestätigen' : 'Erlauben', true, function () { decideBrowser(d, commit ? 'confirm' : 'allow'); }, !d.may_allow);
      actions.appendChild(yes);
      actions.appendChild(decisionButton(commit ? 'Nicht ausführen' : 'Ablehnen', false, function () { decideBrowser(d, 'deny'); }));
      if (commit) actions.appendChild(decisionButton('Schreiben beenden', false, function () { decideBrowser(d, 'stop'); }));
      // A double tap on the list must not land on a confirmation that just appeared.
      if (fresh && d.may_allow && !decisionBusy) {
        yes.disabled = true;
        var armedFor = key;
        setTimeout(function () { if (decisionKey === armedFor && !decisionBusy) yes.disabled = false; }, ARM_MS);
      }
    }
    box.appendChild(actions);
    box.hidden = false;
  }
  function openActivity(id) {
    if (!id) return;
    var known = null;
    ((activities && activities.items) || []).forEach(function (a) { if (Number(a.id) === id) known = a; });
    if (!known) return;
    activityOpen = id;
    activityDetail = null;
    el.actOpen.hidden = false;
    renderDetail(known, null);
    el.actListView.hidden = true;
    el.actDetail.hidden = false;
    el.actBack.focus();
    loadActivity(id);
  }
  function closeActivity(focusRow) {
    var id = activityOpen;
    activityOpen = 0;
    activityDetail = null;
    el.actDetail.hidden = true;
    el.actListView.hidden = false;
    renderActivities();
    if (focusRow) {
      var row = el.actList.querySelector('[data-activity-id="' + String(id) + '"]');
      (row || el.tabActivities).focus();
    }
    refreshActivities();
  }
  function loadActivity(id) {
    if (!activitiesShown() || activityLoading) return;
    var forId = tci().id;
    activityLoading = true;
    getJson(API + '?action=activity&id=' + encodeURIComponent(String(id))).then(function (d) {
      if (activityOpen !== id || !tci() || tci().id !== forId || !d.activity) return;
      activityDetail = d.activity;
      // The list shows the same state when the person goes back.
      if (activities && Array.isArray(activities.items)) {
        activities.items = activities.items.map(function (a) {
          if (Number(a.id) !== id) return a;
          var copy = {};
          Object.keys(d.activity).forEach(function (k) { if (k !== 'history') copy[k] = d.activity[k]; });
          return copy;
        });
      }
      renderDetail(d.activity, Array.isArray(d.activity.history) ? d.activity.history : []);
    }).catch(function (err) {
      if (activityOpen !== id) return;
      if (err.code === 'activity_not_found') {
        el.actDetailNote.textContent = err.message;
        el.actDetailNote.hidden = false;
        el.actHistory.replaceChildren();
        el.actOpen.hidden = true;
      } else if (!activityDetail) {
        el.actHistory.replaceChildren();
        var fail = document.createElement('li');
        fail.className = 'tci-activity-history-note';
        fail.textContent = 'Der Verlauf konnte nicht geladen werden. Versuche es gleich noch einmal.';
        el.actHistory.appendChild(fail);
      }
    }).then(function () { activityLoading = false; scheduleActivities(); });
  }
  el.actBack.addEventListener('click', function () { closeActivity(true); });
  // The request in the chat: the overview closes and the chat shows it (older pages are loaded until it is there).
  el.actOpen.addEventListener('click', function () {
    var id = activityOpen;
    if (!id) return;
    closeOverview(false);
    var shown = typeof app.revealMessage === 'function' ? app.revealMessage(id) : null;
    Promise.resolve(shown).then(function (found) {
      if (!found) say('Diese Nachricht ist im Chat gerade nicht zu finden.');
    });
  });


  // --- 0.9.69: Freigaben, what the TCI may do (api/personal_tci_rights.php) ---------------------------
  // The server decides; the page only shows its levels. The system's own safety rules always come first.
  var RIGHT_NAMES = {
    web: ['Websuche', 'Im Netz nach aktuellen Antworten suchen.'],
    browse: ['Webseiten ansehen', 'Webseiten im Browser öffnen und lesen.'],
    browse_write: ['Auf Webseiten handeln', 'Mit Erlaubt fülle ich Formulare auf einer im Auftrag genannten HTTPS-Website ohne Rückfrage aus. Eingaben können bereits an die Website übertragen werden. Für andere Websites und jedes Absenden frage ich dich weiterhin.'],
    research: ['Gründliche Recherche', 'Viele Quellen durchsehen und einen Bericht schreiben.'],
    image: ['Bilder erstellen', 'Bilder nach deiner Beschreibung machen.'],
    python: ['Code ausführen', 'Kleine Programme zum Rechnen und Auswerten ausführen.']
  };
  var LEVEL_NAMES = {allow: 'Erlaubt', ask: 'Nur mit deiner Freigabe', auto: 'Startet von selbst', deny: 'Nicht erlaubt'};
  var LEVEL_FOR = {research: {ask: 'Wartet auf deinen Start'}};
  var HISTORY_TEXT = {
    site_granted: 'Website erlaubt', site_auto_granted: 'Website für Formularentwurf automatisch erlaubt', site_denied: 'Website abgelehnt', site_expired: 'Erlaubnis abgelaufen',
    site_revoked: 'Erlaubnis widerrufen', commit_confirmed: 'Absenden bestätigt', commit_denied: 'Absenden abgelehnt',
    commit_expired: 'Rückfrage abgelaufen', commit_changed: 'Seite hatte sich geändert, nichts abgesendet',
    commit_done: 'Abgesendet', commit_failed: 'Absenden fehlgeschlagen', commit_unclear: 'Absenden nicht sicher bestätigt',
    write_stopped: 'Schreiben beendet', started: 'Recherche gestartet', stopped: 'Recherche abgebrochen'
  };
  var approvals = null;      // the server's last answer for this TCI
  var approvalsBusy = false;
  var approvalsTimer = null; // while the area shows: read again, so a website permission that ran out leaves the list
  function levelName(tool, level) { return (LEVEL_FOR[tool] && LEVEL_FOR[tool][level]) || LEVEL_NAMES[level] || level; }
  function approvalsNote(text) {
    el.apprNote.textContent = text || '';
    el.apprNote.hidden = !text;
  }
  function historyText(item) {
    if (item.source === 'right') {
      var name = RIGHT_NAMES[item.subject] ? RIGHT_NAMES[item.subject][0] : item.subject;
      return name + ': ' + levelName(item.subject, item.event)
        + (item.detail ? ' (vorher ' + levelName(item.subject, item.detail) + ')' : '');
    }
    var text = HISTORY_TEXT[item.event] || item.event;
    if (item.source === 'browser' && item.host) return text + ': ' + item.host;
    if (item.source === 'research' && item.detail) return text + ': ' + item.detail;
    return text;
  }
  function renderApprovals() {
    el.rightsList.replaceChildren();
    el.grantsList.replaceChildren();
    el.apprHistory.replaceChildren();
    if (!approvals) return;
    if (!approvals.available) approvalsNote(REASONS.migration_required);
    else approvalsNote('');
    (approvals.rights || []).forEach(function (r) {
      var names = RIGHT_NAMES[r.tool] || [r.tool, ''];
      var li = node('li', 'tci-right');
      li.setAttribute('data-tool', r.tool);
      var label = node('label', 'tci-right-label');
      var id = 'tciRight_' + r.tool;
      label.htmlFor = id;
      label.appendChild(node('span', 'tci-right-name', names[0]));
      label.appendChild(node('span', 'tci-right-sub', r.server ? names[1] : 'Auf diesem Server abgeschaltet.'));
      var select = document.createElement('select');
      select.id = id;
      select.className = 'tci-right-level';
      (r.levels || []).forEach(function (level) {
        var o = document.createElement('option');
        o.value = level;
        o.textContent = levelName(r.tool, level);
        select.appendChild(o);
      });
      select.value = r.level;
      select.disabled = !r.server || !approvals.available || approvalsBusy;
      select.addEventListener('change', function () { setRight(r.tool, select.value); });
      li.appendChild(label);
      li.appendChild(select);
      el.rightsList.appendChild(li);
    });
    var grants = approvals.grants || [];
    if (!grants.length) el.grantsList.appendChild(node('li', 'tci-approvals-empty', 'Gerade darf ich auf keiner Website handeln.'));
    grants.forEach(function (g) {
      var li = node('li', 'tci-grant');
      var text = node('span', 'tci-grant-text');
      text.appendChild(node('strong', '', g.host || g.origin || 'Website'));
      var minutes = Math.max(1, Math.round((Number(g.seconds_left) || 0) / 60));
      text.appendChild(node('small', '', 'noch ' + minutes + ' Min.'));
      li.appendChild(text);
      var revoke = decisionButton('Zurücknehmen', false, function () { revokeGrant(g, revoke); });
      revoke.disabled = approvalsBusy;
      li.appendChild(revoke);
      el.grantsList.appendChild(li);
    });
    var history = approvals.history || [];
    if (!history.length) el.apprHistory.appendChild(node('li', 'tci-approvals-empty', 'Noch keine Entscheidungen.'));
    history.forEach(function (item) {
      var li = node('li');
      li.setAttribute('data-source', String(item.source || ''));
      var time = document.createElement('time');
      time.dateTime = item.time || '';
      time.textContent = when(item.time, 'step');
      li.appendChild(time);
      li.appendChild(node('span', '', historyText(item)));
      el.apprHistory.appendChild(li);
    });
  }
  function approvalsShown() { return !el.ov.hidden && overviewTab === 'approvals' && usable(); }
  function loadApprovals() {
    if (!approvalsShown() || approvalsBusy) return;
    var forId = tci().id;
    if (approvals && approvals.tci_id !== forId) approvals = null;
    if (!approvals) { renderApprovals(); approvalsNote('Freigaben werden geladen …'); }
    if (approvalsTimer) { clearTimeout(approvalsTimer); approvalsTimer = null; }
    getJson(API + '?action=approvals').then(function (d) {
      if (!tci() || tci().id !== forId) return;
      approvals = d;
      renderApprovals();
    }).catch(function (err) {
      if (!approvals) approvalsNote(err.code && ERRORS[err.code] ? err.message : 'Die Freigaben konnten nicht geladen werden. Versuche es gleich noch einmal.');
    }).then(function () {
      if (approvalsShown() && !approvalsTimer) approvalsTimer = setTimeout(function () { approvalsTimer = null; loadApprovals(); }, 30000);
    });
  }
  function effectsText(e) {
    var parts = [];
    if (e && e.writing_stopped) parts.push('In laufenden Aufträgen ändere ich nichts mehr.');
    if (e && e.tasks_stopped) parts.push('Laufende Browser-Aufträge sind beendet.');
    if (e && e.research_stopped) parts.push('Laufende Recherchen sind abgebrochen.');
    if (e && e.plans_waiting) parts.push('Offene Recherchepläne warten jetzt auf deinen Start.');
    return parts.join(' ');
  }
  function setRight(tool, level) {
    if (approvalsBusy || !usable()) return;
    approvalsBusy = true;
    renderApprovals();
    post({action: 'set_right', tool: tool, level: level}).then(function (d) {
      approvals = d;
      var more = effectsText(d.effects);
      say(d.changed ? 'Gespeichert. Das gilt ab sofort.' + (more ? ' ' + more : '') : 'Das war schon so eingestellt.');
    }).catch(function (err) { say(err.message); }).then(function () {
      approvalsBusy = false;
      renderApprovals();
      loadApprovals();
    });
  }
  function revokeGrant(g, button) {
    if (approvalsBusy) return;
    approvalsBusy = true;
    if (button) button.disabled = true;
    postTo(app.apiBase + '/console_browse_write.php', {session_id: String(g.session_id || ''), job_id: Number(g.job_id) || 0, decision: 'stop'})
      .then(function () { say('Widerrufen. Auf ' + (g.host || 'dieser Website') + ' ändere ich nichts mehr.'); })
      .catch(function (err) { say(err.message); })
      .then(function () { approvalsBusy = false; loadApprovals(); });
  }

  // --- 0.9.66: the identity on the profile page (0.9.67: shown directly, without a bar of areas) -----
  var memoryCount = null;    // loaded when the profile page opens; null while unknown
  var memoryCountOf = null;  // the TCI the count belongs to (a new TCI after a deletion starts unknown)
  function presetFor(text) {
    var list = personalityPresets();
    if (!text) return list[0] || null;
    var clean = String(text).trim();
    for (var i = 0; i < list.length; i++) {
      if (clean === String(list[i].text || '').trim() || clean === String(list[i].text_en || '').trim()) return list[i];
    }
    return null;
  }
  function renderIdentity() {
    var t = tci();
    if (!t) return;
    if (memoryCountOf !== t.id) { memoryCount = null; memoryCountOf = t.id; }
    var preset = presetFor(t.personality || '');
    el.cardPersMeta.textContent = preset ? String(preset.label || '') : 'In deinen Worten';
    el.cardPers.setAttribute('aria-label', 'Persönlichkeit von ' + t.name + ' öffnen');
    el.cardMem.setAttribute('aria-label', 'Gedächtnis von ' + t.name + ' öffnen');
    el.cardMemMeta.textContent = memoryCount === null ? 'Öffnen' : memoryCount === 0 ? 'Noch nichts gemerkt'
      : memoryCount === 1 ? '1 Erinnerung' : memoryCount >= 250 ? '250 oder mehr Erinnerungen' : memoryCount + ' Erinnerungen';
    el.idNote.textContent = t.read_account_memories
      ? 'Ich darf auch lesen, was Mara über dich weiß. Das änderst du über den Stift.'
      : 'Ich kenne nur, was du mir selbst erzählst. Was Mara über dich weiß, lese ich nicht.';
  }
  function loadMemoryCount() {
    if (!usable()) return;
    var forId = tci().id;
    fetch(MEMORIES + '?area=tci&limit=250', {credentials: 'include', cache: 'no-store'}).then(function (r) {
      return r.json().catch(function () { return {}; }).then(function (d) {
        if (!tci() || tci().id !== forId) return;
        if (r.ok && d && d.ok && Array.isArray(d.items)) { memoryCount = d.items.length; memoryCountOf = forId; renderIdentity(); }
      });
    }).catch(function () {});
  }
  el.cardPers.addEventListener('click', function () { if (usable()) openPersonality(); });
  el.cardMem.addEventListener('click', function () { if (usable()) openMemories(); });

  // --- 0.9.66: the pencil: picture and pet, or the name ---------------------------------------------
  function closeEditMenu(focusBadge) {
    if (el.editMenu.hidden) return;
    el.editMenu.hidden = true;
    el.ovEdit.setAttribute('aria-expanded', 'false');
    if (focusBadge) el.ovEdit.focus();
  }
  function openEditMenu() {
    var box = el.ovEdit.getBoundingClientRect();
    el.editMenu.hidden = false;
    el.editMenu.style.top = Math.round(box.bottom + 6) + 'px';
    el.editMenu.style.left = Math.max(8, Math.min(Math.round(box.left), window.innerWidth - 8 - el.editMenu.offsetWidth)) + 'px';
    el.ovEdit.setAttribute('aria-expanded', 'true');
    var first = el.editMenu.querySelector('[data-tci-edit]');
    if (first) first.focus();
  }
  el.editMenu.addEventListener('keydown', function (e) {
    var items = Array.prototype.slice.call(el.editMenu.querySelectorAll('[data-tci-edit]'));
    var i = items.indexOf(document.activeElement);
    if (e.key === 'ArrowDown') { e.preventDefault(); items[(i + 1) % items.length].focus(); }
    if (e.key === 'ArrowUp') { e.preventDefault(); items[(i - 1 + items.length) % items.length].focus(); }
  });
  el.editMenu.addEventListener('click', function (e) {
    var item = e.target.closest ? e.target.closest('[data-tci-edit]') : null;
    if (!item || busy) return;
    closeEditMenu(false);
    openEdit(item.getAttribute('data-tci-edit'));
  });
  document.addEventListener('click', function (e) {
    if (!el.editMenu.hidden && !el.editMenu.contains(e.target) && !el.ovEdit.contains(e.target)) closeEditMenu(false);
  });
  window.addEventListener('resize', function () { closeEditMenu(false); });
  function openOverview() {
    if (!tci() || !el.ov.hidden) return;
    overviewFocus = document.activeElement;
    renderOverview();
    el.ov.hidden = false;
    // 0.9.68: the area shown last (Aktivitäten first); Identität loads its memory count itself.
    selectTab(overviewTab, false);
    document.documentElement.classList.add('coreui-tci-overview-open');
    el.petBtn.setAttribute('aria-expanded', 'true');
    var sprite = el.petFigure.querySelector('.tci-pet-sprite');
    if (sprite && pets && typeof pets.playTemporary === 'function') pets.playTemporary(sprite, 'waving', 900);
    setTimeout(function () { el.ovClose.focus(); }, 0);
  }
  function closeOverview(focusBack) {
    if (el.ov.hidden) return;
    closeMenu(false);
    closeEditMenu(false);
    bgEditing=null; bgEpoch++;
    el.ov.hidden = true;
    if (activityOpen) closeActivity(false);
    scheduleActivities();
    document.documentElement.classList.remove('coreui-tci-overview-open');
    el.petBtn.setAttribute('aria-expanded', 'false');
    if (focusBack) {
      var back = overviewFocus && document.contains(overviewFocus) ? overviewFocus : el.petBtn;
      if (back && back.focus) back.focus();
    }
    overviewFocus = null;
  }
  el.petBtn.addEventListener('click', function () { openOverview(); });
  el.ovClose.addEventListener('click', function () { closeOverview(true); });
  el.ov.addEventListener('click', function (e) { if (e.target === el.ov) closeOverview(true); });
  el.ovEdit.addEventListener('click', function (e) {
    e.stopPropagation();
    if (!usable()) return;
    if (el.editMenu.hidden) openEditMenu(); else closeEditMenu(true);
  });
  window.addEventListener('coreai:sessions-rendered', function () { if (!el.ov.hidden) renderOverviewState(); });

  window.addEventListener('coreai:personal-tci', function (e) {
    current = e && e.detail ? e.detail.state : null;
    render();
  });
  current = app.tciState();
  if (current) render();

  // --- Toast ----------------------------------------------------------------------------------------
  function say(text) {
    if (!el.toast) return;
    el.toast.textContent = text;
    el.toast.hidden = false;
    if (toastTimer) clearTimeout(toastTimer);
    toastTimer = setTimeout(function () { el.toast.hidden = true; }, 3200);
  }

  // --- Menu -----------------------------------------------------------------------------------------
  function closeMenu(focusButton) {
    if (el.menu.hidden) return;
    el.menu.hidden = true;
    el.menuBtn.setAttribute('aria-expanded', 'false');
    if (focusButton) el.menuBtn.focus();
  }
  function openMenu() {
    var box = el.menuBtn.getBoundingClientRect();
    el.menu.hidden = false;
    el.menu.style.top = Math.round(box.bottom + 6) + 'px';
    el.menu.style.left = Math.max(8, Math.round(Math.min(box.right, window.innerWidth - 8) - el.menu.offsetWidth)) + 'px';
    el.menuBtn.setAttribute('aria-expanded', 'true');
    var first = el.menu.querySelector('[data-tci-action]:not([hidden])');
    if (first) first.focus();
  }
  el.menuBtn.addEventListener('click', function (e) {
    e.stopPropagation();
    if (el.menu.hidden) openMenu(); else closeMenu(true);
  });
  document.addEventListener('click', function (e) {
    if (!el.menu.hidden && !el.menu.contains(e.target) && e.target !== el.menuBtn) closeMenu(false);
  });
  window.addEventListener('resize', function () { closeMenu(false); });
  el.menu.addEventListener('keydown', function (e) {
    var items = Array.prototype.filter.call(el.menu.querySelectorAll('[data-tci-action]'), function (n) { return !n.hidden; });
    var i = items.indexOf(document.activeElement);
    if (e.key === 'ArrowDown') { e.preventDefault(); items[(i + 1) % items.length].focus(); }
    if (e.key === 'ArrowUp') { e.preventDefault(); items[(i - 1 + items.length) % items.length].focus(); }
  });
  el.menu.addEventListener('click', function (e) {
    var item = e.target.closest ? e.target.closest('[data-tci-action]') : null;
    if (!item || busy) return;
    var action = item.getAttribute('data-tci-action');
    closeMenu(false);
    if (action === 'edit') openEdit();
    else if (action === 'home') toggleHome();
    else if (action === 'personality') openPersonality();
    else if (action === 'memories') openMemories();
    else if (action === 'pause') togglePause();
    else if (action === 'delete') openDelete();
  });

  function toggleHome() {
    var t = tci();
    if (!t) return;
    var on = !t.home_screen;
    busy = true;
    post({action: 'home_screen', on: on}).then(changed).then(function () {
      say(on ? t.name + ' ist jetzt dein Startbildschirm.' : 'Der Startbildschirm ist wieder Maras Chat.');
    }).catch(function (err) { say(err.message); }).then(function () { busy = false; });
  }
  function togglePause() {
    var t = tci();
    if (!t) return;
    var pause = !t.paused;
    busy = true;
    post({action: pause ? 'pause' : 'resume'}).then(changed).then(function () {
      say(pause ? 'Deine TCI ' + t.name + ' ist pausiert.' : 'Deine TCI ' + t.name + ' arbeitet wieder.');
    }).catch(function (err) { say(err.message); }).then(function () { busy = false; });
  }
  el.resume.addEventListener('click', function () { if (!busy) togglePause(); });

  // --- Dialogs --------------------------------------------------------------------------------------
  function show(dialog, focus) {
    lastFocus = document.activeElement;
    openDialog = dialog;
    dialog.hidden = false;
    if (focus) setTimeout(function () { focus.focus(); }, 0);
  }
  function hide() {
    if (!openDialog || busy) return;
    openDialog.hidden = true;
    openDialog = null;
    if (lastFocus && lastFocus.focus && document.contains(lastFocus)) lastFocus.focus();
  }
  Array.prototype.forEach.call(document.querySelectorAll('[data-tci-close]'), function (b) { b.addEventListener('click', hide); });
  Array.prototype.forEach.call(document.querySelectorAll('.tci-dialog'), function (dialog) {
    dialog.addEventListener('click', function (e) { if (e.target === dialog) hide(); });
  });
  document.addEventListener('keydown', function (e) {
    if (e.key !== 'Escape') return;
    var crop = $('profileCropDialog');
    if (crop && !crop.hidden) return; // the cropper closes itself first
    // One step back at a time: the dialog, then a menu, then (0.9.68) an open activity, then the overview.
    if (openDialog) { e.preventDefault(); hide(); }
    else if (!el.menu.hidden) closeMenu(true);
    else if (!el.editMenu.hidden) { e.preventDefault(); closeEditMenu(true); }
    else if (!el.ov.hidden && activityOpen) { e.preventDefault(); closeActivity(true); }
    else if (!el.ov.hidden) { e.preventDefault(); closeOverview(true); }
  });

  // --- Edit: picture, pet, name, role, instructions, memory choice -----------------------------------
  function countInstructions() {
    var max = current && current.limits ? Number(current.limits.instructions_chars) || 4000 : 4000;
    el.fCount.textContent = el.fInstructions.value.length + ' / ' + max;
  }
  // 0.9.66: from the pencil, 'picture' starts at the picture and pet, 'name' at the name.
  function openEdit(start) {
    var t = tci();
    if (!t) return;
    el.fName.value = t.name;
    el.fRole.value = t.role || '';
    el.fInstructions.value = t.instructions || '';
    el.fMemories.checked = !!t.read_account_memories;
    el.editError.textContent = '';
    el.pictureDelete.hidden = !t.avatar_url;
    el.pictureNote.textContent = 'PNG oder JPG bis 4 MB. Das Bild wird quadratisch zugeschnitten.';
    paintAvatar(el.editAvatar, t.avatar_url, t.name);
    countInstructions();
    showPets(t.pet_choice || 'none');
    show(el.edit, start === 'picture' ? el.file : el.fName);
    if (start === 'picture') setTimeout(function () { el.edit.querySelector('.tci-edit-picture').scrollIntoView({block: 'nearest'}); }, 0);
  }
  el.fInstructions.addEventListener('input', countInstructions);

  // The pets the TCI may have: none, the built-in ones except Mara's, the shared library, the account's own.
  function petChoices() {
    if (!petCatalog) return [];
    var out = [{id: 'none', name: 'Kein Pet', pet: null}];
    ['builtin', 'library', 'own'].forEach(function (group) {
      (Array.isArray(petCatalog[group]) ? petCatalog[group] : []).forEach(function (pet) {
        if (!pet || !pet.id || pet.id === 'mara') return;
        out.push({id: String(pet.id), name: String(pet.name || pet.id), pet: pet});
      });
    });
    return out;
  }
  function drawPetOptions(selected) {
    el.petOptions.replaceChildren();
    var choices = petChoices();
    if (!choices.some(function (c) { return c.id === selected; })) selected = choices.length > 1 ? choices[1].id : 'none';
    choices.forEach(function (choice) {
      var label = document.createElement('label');
      label.className = 'tci-pet-option';
      var input = document.createElement('input');
      input.type = 'radio';
      input.name = 'tciPet';
      input.value = choice.id;
      input.checked = choice.id === selected;
      var figure = document.createElement('span');
      figure.className = 'tci-pet-option-figure';
      figure.setAttribute('aria-hidden', 'true');
      var sprite = choice.pet && pets ? pets.make(choice.pet, 40) : null;
      if (sprite) figure.appendChild(sprite);
      else figure.textContent = '∅';
      var name = document.createElement('span');
      name.className = 'tci-pet-option-name';
      name.textContent = choice.name;
      if (choice.id !== 'none') name.setAttribute('translate', 'no');
      label.appendChild(input);
      label.appendChild(figure);
      label.appendChild(name);
      el.petOptions.appendChild(label);
    });
  }
  function showPets(selected) {
    if (petCatalog) { el.petNote.textContent = ''; drawPetOptions(selected); return; }
    el.petOptions.replaceChildren();
    el.petNote.textContent = 'Pets werden geladen …';
    fetch('./api/pets.php', {credentials: 'include', cache: 'no-store', headers: {'Accept': 'application/json'}})
      .then(function (r) { return r.json().catch(function () { return {}; }).then(function (d) {
        if (!r.ok || !d || !d.ok) throw new Error('pets');
        petCatalog = {builtin: d.builtin, library: d.library, own: d.own};
      }); })
      .then(function () {
        el.petNote.textContent = '';
        var t = tci();
        drawPetOptions(t ? (t.pet_choice || 'none') : selected);
      }, function () {
        // Without the list the pet stays as it is; the rest can still be saved.
        el.petNote.textContent = 'Die Pets konnten nicht geladen werden. Das Pet bleibt, wie es ist.';
      });
  }
  function chosenPet() {
    var checked = el.petOptions.querySelector('input[name="tciPet"]:checked');
    return petCatalog && checked ? String(checked.value) : null;
  }

  function uploadPicture(file, crop) {
    var form = new FormData();
    form.append('action', 'picture');
    form.append('file', file, file.name || 'tci');
    form.append('crop', JSON.stringify(crop));
    return post(null, form).then(changed);
  }
  el.file.addEventListener('change', function () {
    var file = el.file.files && el.file.files[0];
    el.file.value = '';
    if (!file) return;
    if (['image/png', 'image/jpeg'].indexOf(file.type) < 0 || file.size > 4 * 1024 * 1024) {
      el.editError.textContent = 'Erlaubt sind PNG- und JPG-Bilder bis 4 MB.';
      return;
    }
    el.editError.textContent = '';
    if (!cropper) { el.editError.textContent = 'Das Zuschneiden ist auf dieser Seite nicht verfügbar.'; return; }
    var opened = cropper.open({
      slot: 'tci',
      file: file,
      onConfirm: function (crop) {
        return uploadPicture(file, crop).then(function () {
          var t = tci();
          paintAvatar(el.editAvatar, t ? t.avatar_url : '', t ? t.name : '');
          el.pictureDelete.hidden = !(t && t.avatar_url);
          el.pictureNote.textContent = 'Bild gespeichert.';
        });
      }
    });
    if (!opened) el.editError.textContent = 'Das Zuschneiden konnte nicht geöffnet werden.';
  });
  el.pictureDelete.addEventListener('click', function () {
    if (busy || !tci()) return;
    busy = true;
    post({action: 'picture_delete'}).then(changed).then(function () {
      var t = tci();
      paintAvatar(el.editAvatar, '', t ? t.name : '');
      el.pictureDelete.hidden = true;
      el.pictureNote.textContent = 'Bild entfernt.';
    }).catch(function (err) { el.editError.textContent = err.message; }).then(function () { busy = false; });
  });

  el.form.addEventListener('submit', function (e) {
    e.preventDefault();
    if (busy || !tci()) return;
    var name = el.fName.value.trim();
    if (!name) { el.editError.textContent = ERRORS.name_required; el.fName.focus(); return; }
    busy = true;
    el.editSave.disabled = true;
    el.editError.textContent = '';
    var body = {action: 'save', name: name, role: el.fRole.value.trim(), instructions: el.fInstructions.value,
      read_account_memories: !!el.fMemories.checked};
    var pet = chosenPet();
    if (pet !== null) body.pet = pet;
    post(body)
      .then(changed)
      .then(function () {
        busy = false;
        hide();
        say('Gespeichert.');
      })
      .catch(function (err) {
        el.editError.textContent = err.message;
        if (err.code === 'name_required' || err.code === 'name_reserved' || err.code === 'name_taken') el.fName.focus();
      })
      .then(function () { busy = false; el.editSave.disabled = false; });
  });

  // --- 0.9.66: Persönlichkeit: how the TCI talks with the person, in their own words -----------------
  function personalityPresets() {
    return current && Array.isArray(current.personality_presets) ? current.personality_presets : [];
  }
  function presetText(preset) {
    return document.documentElement.lang === 'en' && preset.text_en ? String(preset.text_en) : String(preset.text || '');
  }
  function countPersonality() {
    var max = current && current.limits ? Number(current.limits.personality_chars) || 2000 : 2000;
    el.persCount.textContent = el.persText.value.length + ' / ' + max;
  }
  function markPreset() {
    var value = el.persText.value.trim();
    var presets = personalityPresets();
    Array.prototype.forEach.call(el.persPresets.children, function (button, i) {
      button.setAttribute('aria-pressed', presets[i] && presetText(presets[i]) === value ? 'true' : 'false');
    });
  }
  function openPersonality() {
    var t = tci();
    if (!t) return;
    var presets = personalityPresets();
    el.persLead.textContent = 'Beschreibe in eigenen Worten, wie ' + t.name + ' mit dir spricht. '
      + 'Eine Vorlage füllt das Feld, danach kannst du es anpassen.';
    el.persPresets.replaceChildren();
    presets.forEach(function (preset) {
      var button = document.createElement('button');
      button.type = 'button';
      button.className = 'tci-personality-preset';
      button.textContent = String(preset.label || '');
      button.setAttribute('aria-pressed', 'false');
      button.addEventListener('click', function () {
        el.persText.value = presetText(preset);
        el.persError.textContent = '';
        countPersonality();
        markPreset();
        el.persText.focus();
      });
      el.persPresets.appendChild(button);
    });
    // '' from the server: it keeps the preselected personality, shown in the interface's language.
    el.persText.value = t.personality || (presets[0] ? presetText(presets[0]) : '');
    el.persError.textContent = '';
    countPersonality();
    markPreset();
    show(el.pers, el.persText);
  }
  el.persText.addEventListener('input', function () { countPersonality(); markPreset(); });
  el.persForm.addEventListener('submit', function (e) {
    e.preventDefault();
    if (busy || !tci()) return;
    busy = true;
    el.persSave.disabled = true;
    el.persError.textContent = '';
    post({action: 'personality', text: el.persText.value})
      .then(changed)
      .then(function () {
        busy = false;
        hide();
        say('Persönlichkeit gespeichert.');
      })
      .catch(function (err) { el.persError.textContent = err.message; })
      .then(function () { busy = false; el.persSave.disabled = false; });
  });

  // --- Delete ---------------------------------------------------------------------------------------
  function openDelete() {
    var t = tci();
    if (!t) return;
    el.delText.textContent = t.name + ' wird mit allen Unterhaltungen, Erinnerungen und dem Bild endgültig gelöscht. '
      + 'Das lässt sich nicht rückgängig machen. Danach ist eine neue, leere TCI mit dem Namen TCI da. Maras Chats bleiben, wie sie sind.';
    el.delName.value = '';
    el.delName.setAttribute('placeholder', t.name);
    el.delError.textContent = '';
    el.delOk.disabled = true;
    show(el.del, el.delName);
  }
  el.delName.addEventListener('input', function () {
    var t = tci();
    el.delOk.disabled = !t || el.delName.value.trim().toLowerCase() !== String(t.name).trim().toLowerCase();
  });
  el.delOk.addEventListener('click', function () {
    var t = tci();
    if (!t || busy || el.delOk.disabled) return;
    busy = true;
    el.delOk.disabled = true;
    el.delError.textContent = '';
    var name = t.name;
    post({action: 'delete', confirm_name: el.delName.value.trim()}).then(function (d) {
      busy = false;
      hide();
      closeOverview(false);
      return changed(d).then(function () { say('Deine TCI ' + name + ' wurde gelöscht. Eine neue, leere TCI ist da.'); });
    }).catch(function (err) {
      el.delError.textContent = err.message;
      el.delOk.disabled = false;
    }).then(function () { busy = false; });
  });

  // --- Memories -------------------------------------------------------------------------------------
  function memoryDate(iso) {
    var d = iso ? new Date(iso) : null;
    if (!d || isNaN(d.getTime())) return '';
    return d.toLocaleDateString(document.documentElement.lang === 'en' ? 'en-GB' : 'de-DE', {day: '2-digit', month: '2-digit', year: 'numeric'});
  }
  function loadMemories() {
    el.memList.replaceChildren();
    el.memEmpty.hidden = true;
    el.memError.textContent = '';
    return fetch(MEMORIES + '?area=tci&limit=250', {credentials: 'include', cache: 'no-store'}).then(function (r) {
      return r.json().catch(function () { return {}; }).then(function (d) {
        if (!r.ok || !d || !d.ok || !Array.isArray(d.items)) throw new Error(errorText(d && d.error));
        d.items.forEach(function (item) {
          var li = document.createElement('li');
          var text = document.createElement('span');
          text.className = 'tci-memory-text';
          text.textContent = String(item.fact || '');
          var when = document.createElement('small');
          when.textContent = memoryDate(item.updated_at || item.created_at);
          var remove = document.createElement('button');
          remove.type = 'button';
          remove.className = 'tci-memory-delete';
          remove.textContent = 'Löschen';
          remove.setAttribute('aria-label', 'Erinnerung löschen');
          remove.addEventListener('click', function () { deleteMemory(item.id, li, remove); });
          li.appendChild(text);
          li.appendChild(when);
          li.appendChild(remove);
          el.memList.appendChild(li);
        });
        el.memEmpty.hidden = d.items.length > 0;
      });
    }).catch(function (err) { el.memError.textContent = err.message; });
  }
  function deleteMemory(id, row, button) {
    button.disabled = true;
    fetch(MEMORIES, {method: 'POST', credentials: 'include', cache: 'no-store',
      headers: {'Content-Type': 'application/json', 'X-COREUI-CSRF': app.csrf()},
      body: JSON.stringify({action: 'delete', id: Number(id)})})
      .then(function (r) { return r.json().catch(function () { return {}; }).then(function (d) {
        if (!r.ok || !d || !d.ok) throw new Error(errorText(d && d.error));
        row.remove();
        el.memEmpty.hidden = el.memList.children.length > 0;
        if (memoryCount !== null) { memoryCount = Math.max(0, memoryCount - 1); renderIdentity(); }
      }); })
      .catch(function (err) { button.disabled = false; el.memError.textContent = err.message; });
  }
  function openMemories() {
    var t = tci();
    if (!t) return;
    el.memLead.textContent = 'Das hat sich ' + t.name + ' über dich gemerkt. Maras Erinnerungen findest du unter Einstellungen > Memory.';
    show(el.mem, el.mem.querySelector('.chat-dialog-close'));
    loadMemories();
  }
})();
