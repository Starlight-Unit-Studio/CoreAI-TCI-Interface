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
   spreche, opens the personality dialog) and Gedächtnis (Was ich mir über dich merke, opens its memories). */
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
    petbar: $('tciPetbar'), petBtn: $('tciPetBtn'), petFigure: $('tciPetFigure'), petName: $('tciPetName'),
    ov: $('tciOverview'), ovClose: $('tciOverviewClose'), ovFigure: $('tciOverviewFigure'), ovEdit: $('tciOverviewEdit'),
    ovName: $('tciOverviewName'), ovRole: $('tciOverviewRole'), ovState: $('tciOverviewState'), ovStateText: $('tciOverviewStateText'),
    ovList: $('tciOverviewList'), ovEmpty: $('tciOverviewEmpty'), ovNew: $('tciOverviewNew'),
    tabChats: $('tciTabChats'), tabIdentity: $('tciTabIdentity'), panelChats: $('tciPanelChats'), panelIdentity: $('tciPanelIdentity'),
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
    var reason = !current ? 'load_failed' : (!current.available ? String(current.reason || '') : (t ? '' : 'load_failed'));
    el.unavailable.hidden = !reason;
    el.unavailable.textContent = reason ? (REASONS[reason] || REASONS.load_failed) : '';
    el.petbar.hidden = !t;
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
  function sessionWhen(iso) {
    var d = iso ? new Date(String(iso).replace(' ', 'T')) : null;
    if (!d || isNaN(d.getTime())) return '';
    return d.toLocaleString(document.documentElement.lang === 'en' ? 'en-GB' : 'de-DE',
      {day: '2-digit', month: '2-digit', year: 'numeric', hour: '2-digit', minute: '2-digit'});
  }
  function renderOverview() {
    var t = tci();
    if (!t) return;
    paintFigure(el.ovFigure, t, 'overview');
    el.ovName.textContent = t.name;
    el.ovRole.textContent = t.role || 'Persönliche TCI';
    renderOverviewList();
    renderIdentity();
  }
  // 0.9.66: what it is doing right now, as the server and the chat know it.
  function renderOverviewState(list) {
    var t = tci();
    if (!t) return;
    var working = list.some(function (s) { return !!s.busy; });
    var state = t.paused ? 'paused' : working ? 'working' : 'ready';
    el.ovState.setAttribute('data-state', state);
    el.ovStateText.textContent = state === 'paused' ? 'Pausiert' : state === 'working' ? 'Arbeitet gerade' : 'Bereit';
  }
  function renderOverviewList() {
    var list = typeof app.tciSessions === 'function' ? app.tciSessions() : [];
    list.sort(function (a, b) { return (Date.parse(String(b.updated_at).replace(' ', 'T')) || 0) - (Date.parse(String(a.updated_at).replace(' ', 'T')) || 0); });
    el.ovList.replaceChildren();
    list.forEach(function (s) {
      var li = document.createElement('li');
      var button = document.createElement('button');
      button.type = 'button';
      button.className = 'tci-overview-chat';
      if (s.active) button.setAttribute('aria-current', 'true');
      var copy = document.createElement('span');
      copy.className = 'tci-overview-chat-copy';
      var title = document.createElement('strong');
      title.textContent = s.title || 'Unterhaltung';
      copy.appendChild(title);
      if (s.busy) {
        var status = document.createElement('span');
        status.className = 'tci-overview-chat-status';
        status.textContent = 'Arbeitet gerade';
        copy.appendChild(status);
      }
      var when = sessionWhen(s.updated_at);
      if (when) {
        var meta = document.createElement('small');
        meta.textContent = 'Zuletzt aktiv: ' + when;
        copy.appendChild(meta);
      }
      button.appendChild(copy);
      var icon = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
      icon.setAttribute('viewBox', '0 0 24 24');
      icon.setAttribute('aria-hidden', 'true');
      var path = document.createElementNS('http://www.w3.org/2000/svg', 'path');
      path.setAttribute('d', 'M5 5h14v10H9l-4 4z');
      icon.appendChild(path);
      button.appendChild(icon);
      button.addEventListener('click', function () {
        closeOverview(false);
        Promise.resolve(app.select(s.id)).catch(function () {});
      });
      li.appendChild(button);
      el.ovList.appendChild(li);
    });
    el.ovEmpty.hidden = list.length > 0;
    renderOverviewState(list);
  }

  // --- 0.9.66: the two areas of the profile page ----------------------------------------------------
  var overviewTab = 'chats';
  var memoryCount = null;    // loaded when Identität opens; null while unknown
  var memoryCountOf = null;  // the TCI the count belongs to (a new TCI after a deletion starts unknown)
  function selectTab(name, focus) {
    overviewTab = name === 'identity' ? 'identity' : 'chats';
    [[el.tabChats, el.panelChats, 'chats'], [el.tabIdentity, el.panelIdentity, 'identity']].forEach(function (row) {
      var on = row[2] === overviewTab;
      row[0].setAttribute('aria-selected', on ? 'true' : 'false');
      row[0].tabIndex = on ? 0 : -1;
      row[1].hidden = !on;
      if (on && focus) row[0].focus();
    });
    if (overviewTab === 'identity') { renderIdentity(); loadMemoryCount(); }
  }
  [el.tabChats, el.tabIdentity].forEach(function (tab) {
    tab.addEventListener('click', function () { selectTab(tab.getAttribute('data-tci-tab'), false); });
    tab.addEventListener('keydown', function (e) {
      if (e.key === 'ArrowLeft' || e.key === 'ArrowRight' || e.key === 'Home' || e.key === 'End') {
        e.preventDefault();
        var next = e.key === 'Home' ? 'chats' : e.key === 'End' ? 'identity' : overviewTab === 'chats' ? 'identity' : 'chats';
        selectTab(next, true);
      }
    });
  });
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
    selectTab(overviewTab, false);
    el.ov.hidden = false;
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
    el.ov.hidden = true;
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
  el.ovNew.addEventListener('click', function () { closeOverview(false); app.newChat(); });
  window.addEventListener('coreai:sessions-rendered', function () { if (!el.ov.hidden) renderOverviewList(); });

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
    // One step back at a time: the dialog, then a menu, then the overview.
    if (openDialog) { e.preventDefault(); hide(); }
    else if (!el.menu.hidden) closeMenu(true);
    else if (!el.editMenu.hidden) { e.preventDefault(); closeEditMenu(true); }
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
