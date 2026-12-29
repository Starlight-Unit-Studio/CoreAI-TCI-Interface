/* CoreAI: TCI Interface 0.9.64: the page of the account's personal TCI (app.html?area=tci).
   At the top its picture and name with its role, below the same chat as Mara's with its own
   conversations. The menu: Namen und Bild bearbeiten, Als Startbildschirm festlegen, Erinnerungen,
   Pausieren or Fortsetzen, Löschen. Without a TCI the page offers to make one. Everything goes through
   api/personal_tci.php (and api/memories.php?area=tci for its memories), which checks the account,
   the CSRF token and the owner's switch again; this file only draws what the server sends, always as
   text, never as HTML. The chat itself (js/console-app.js) owns the conversations. */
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
    avatar: $('tciHomeAvatar'), name: $('tciHomeName'), role: $('tciHomeRole'), state: $('tciHomeState'),
    lead: $('tciHomeLead'), head: $('tciHomeHead'), menuBtn: $('tciMenuBtn'), menu: $('tciMenu'),
    create: $('tciCreate'), createBtn: $('tciCreateBtn'), unavailable: $('tciUnavailable'),
    homeItem: $('tciMenuHome'), pauseLabel: $('tciMenuPauseLabel'),
    paused: $('tciPausedBar'), pausedText: $('tciPausedText'), resume: $('tciResumeBtn'),
    edit: $('tciEditDialog'), editTitle: $('tciEditTitle'), form: $('tciEditForm'), editAvatar: $('tciEditAvatar'),
    file: $('tciPictureFile'), pictureDelete: $('tciPictureDelete'), pictureNote: $('tciPictureNote'),
    fName: $('tciName'), fRole: $('tciRole'), fInstructions: $('tciInstructions'), fCount: $('tciInstructionsCount'),
    fMemories: $('tciReadMemories'), editError: $('tciEditError'), editSave: $('tciEditSave'),
    del: $('tciDeleteDialog'), delText: $('tciDeleteText'), delName: $('tciDeleteName'), delError: $('tciDeleteError'), delOk: $('tciDeleteOk'),
    mem: $('tciMemoriesDialog'), memLead: $('tciMemoriesLead'), memList: $('tciMemoriesList'), memEmpty: $('tciMemoriesEmpty'), memError: $('tciMemoriesError'),
    toast: $('tciToast')
  };
  var cropper = window.CoreUIProfileCrop ? window.CoreUIProfileCrop.create() : null;
  var current = null;        // the last state the server sent
  var pendingPicture = null; // picture and crop chosen before the TCI exists, sent right after it is made
  var previewUrl = '';
  var busy = false;
  var openDialog = null, lastFocus = null, toastTimer = null;

  var REASONS = {
    personal_tci_disabled: 'Die persönliche TCI ist auf diesem Server ausgeschaltet. Der Inhaber kann sie in Admin Core einschalten.',
    guest_not_allowed: 'Gastzugänge haben keine persönliche TCI.',
    migration_required: 'Für die persönliche TCI fehlt ein Datenbank-Update (Migration 075). Bitte den Inhaber, das Update auszuführen.',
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

  // --- The page -------------------------------------------------------------------------------------
  function render() {
    var t = tci();
    var reason = current ? String(current.reason || '') : 'load_failed';
    el.head.hidden = !t;
    el.create.hidden = !!t || !(current && current.available);
    el.unavailable.hidden = !(current && !current.available) && reason !== 'load_failed';
    el.unavailable.textContent = el.unavailable.hidden ? '' : (REASONS[reason] || REASONS.load_failed);
    if (t) {
      paintAvatar(el.avatar, t.avatar_url, t.name);
      el.name.textContent = t.name;
      el.role.textContent = t.role || 'Persönliche TCI';
      el.state.textContent = t.paused ? 'Pausiert' : '';
      el.state.hidden = !t.paused;
      el.lead.textContent = t.paused
        ? t.name + ' ist pausiert und nimmt keine neuen Nachrichten an. Über das Menü setzt du sie fort.'
        : 'Ich bin ' + t.name + ', deine persönliche TCI. Schreib mir, womit ich dir helfen kann.';
      el.lead.hidden = !usable() && !t.paused;
      el.homeItem.setAttribute('aria-checked', t.home_screen ? 'true' : 'false');
      el.pauseLabel.textContent = t.paused ? 'Fortsetzen' : 'Pausieren';
      el.menuBtn.setAttribute('aria-label', 'Menü von ' + t.name);
      el.menuBtn.title = 'Menü von ' + t.name;
      // Switched off by the owner: only the deletion stays (every account may delete its own TCI).
      Array.prototype.forEach.call(el.menu.querySelectorAll('[data-tci-action]'), function (item) {
        item.hidden = !usable() && item.getAttribute('data-tci-action') !== 'delete';
      });
    }
    var showPaused = !!(t && usable() && t.paused);
    el.paused.hidden = !showPaused;
    el.pausedText.textContent = showPaused ? 'Deine TCI ' + t.name + ' ist pausiert.' : '';
    // The header names the page; the browser tab names the TCI.
    var title = document.querySelector('.header-title');
    if (title) { title.textContent = 'PERSÖNLICHE TCI'; }
    document.title = 'CoreAI: TCI Interface - ' + (t ? t.name : 'Persönliche TCI');
  }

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
    if (openDialog) { e.preventDefault(); hide(); }
    else if (!el.menu.hidden) closeMenu(true);
  });

  // --- Make and edit --------------------------------------------------------------------------------
  function releasePreview() {
    if (previewUrl) { try { URL.revokeObjectURL(previewUrl); } catch (e) {} }
    previewUrl = '';
  }
  function countInstructions() {
    var max = current && current.limits ? Number(current.limits.instructions_chars) || 4000 : 4000;
    el.fCount.textContent = el.fInstructions.value.length + ' / ' + max;
  }
  function openEdit() {
    var t = tci();
    pendingPicture = null;
    releasePreview();
    el.editTitle.textContent = t ? 'Namen und Bild bearbeiten' : 'Persönliche TCI erstellen';
    el.editSave.textContent = t ? 'Speichern' : 'Erstellen';
    el.fName.value = t ? t.name : '';
    el.fRole.value = t ? (t.role || '') : '';
    el.fInstructions.value = t ? (t.instructions || '') : '';
    el.fMemories.checked = !!(t && t.read_account_memories);
    el.editError.textContent = '';
    el.pictureDelete.hidden = !(t && t.avatar_url);
    el.pictureNote.textContent = 'PNG oder JPG bis 4 MB. Das Bild wird quadratisch zugeschnitten.';
    paintAvatar(el.editAvatar, t ? t.avatar_url : '', t ? t.name : '');
    countInstructions();
    show(el.edit, el.fName);
  }
  el.createBtn.addEventListener('click', function () { if (usable() || (current && current.available)) openEdit(); });
  el.fInstructions.addEventListener('input', countInstructions);
  el.fName.addEventListener('input', function () { if (!tci() && !pendingPicture) paintAvatar(el.editAvatar, '', el.fName.value); });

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
        if (!tci()) {
          // Not made yet: the picture goes up right after the TCI is created.
          pendingPicture = {file: file, crop: crop};
          releasePreview();
          previewUrl = URL.createObjectURL(file);
          paintAvatar(el.editAvatar, previewUrl, el.fName.value);
          el.pictureNote.textContent = 'Das Bild wird gespeichert, sobald du die TCI erstellst.';
          return Promise.resolve();
        }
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
    if (busy) return;
    var name = el.fName.value.trim();
    if (!name) { el.editError.textContent = ERRORS.name_required; el.fName.focus(); return; }
    var made = !tci();
    busy = true;
    el.editSave.disabled = true;
    el.editError.textContent = '';
    post({action: 'save', name: name, role: el.fRole.value.trim(), instructions: el.fInstructions.value,
      read_account_memories: !!el.fMemories.checked})
      .then(function (d) {
        var picture = pendingPicture;
        pendingPicture = null;
        if (made && picture) {
          // The picture follows the new TCI; a refused picture keeps the TCI and says why.
          return uploadPicture(picture.file, picture.crop).then(null, function (err) {
            return changed(d).then(function () { say(err.message); });
          });
        }
        return changed(d);
      })
      .then(function () {
        releasePreview();
        busy = false;
        hide();
        var t = tci();
        say(made && t ? 'Deine persönliche TCI ' + t.name + ' ist erstellt.' : 'Gespeichert.');
        if (made) app.newChat();
      })
      .catch(function (err) {
        el.editError.textContent = err.message;
        if (err.code === 'name_required' || err.code === 'name_reserved' || err.code === 'name_taken') el.fName.focus();
      })
      .then(function () { busy = false; el.editSave.disabled = false; });
  });

  // --- Delete ---------------------------------------------------------------------------------------
  function openDelete() {
    var t = tci();
    if (!t) return;
    el.delText.textContent = t.name + ' wird mit allen Unterhaltungen, Erinnerungen und dem Bild endgültig gelöscht. '
      + 'Das lässt sich nicht rückgängig machen. Maras Chats bleiben, wie sie sind.';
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
      return changed(d).then(function () { say('Deine TCI ' + name + ' wurde gelöscht.'); });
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
