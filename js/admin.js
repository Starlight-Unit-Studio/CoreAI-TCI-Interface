/* CoreAI 0.6.71: isolated Admin Core controller on /admin/index.html.
   The server authorizes every API request; this page also keeps the private
   administration views hidden until the account role is confirmed. */
(function () {
  'use strict';

  var csrfToken = '';
  var actorLevel = 4;
  var actorId = 0;
  var flashTimer = 0;
  var runtimeState = {};
  var ready = false;
  var flash = document.getElementById('adminFlash');
  var identity = document.getElementById('adminIdentity');
  var navGroup = document.getElementById('adminNavGroup');
  var startAdmin = document.getElementById('startAdmin');
  var adminShell = document.getElementById('adminShell');
  var adminGate = document.getElementById('adminAccessGate');
  var adminMessage = document.getElementById('adminAccessMessage');
  var appRoot = window.EMBER_COREUI && window.EMBER_COREUI.projectUrl
    ? window.EMBER_COREUI.projectUrl : new URL('../', document.baseURI).href;
  function rootUrl(path) { return new URL(path, appRoot).href; }
  var VIEWS = {
    'admin-uebersicht': function () { return loadOverview(); },
    'admin-benutzer': function () { return loadUsers(); },
    'admin-zugang': function () { return loadOverview(); },
    'admin-betrieb': function () { return loadOverview(); },
    'admin-memory': function () { return loadMemories(); },
    'admin-lore': function () { return loadLore(false); },
    'admin-protokoll': function () { return loadLogs(); },
    'admin-audit': function () { return loadAudit(); },
    'admin-rechtliches': function () { return window.CoreUIAdminLegal.load(); }
  };

  function show(message, error) {
    if (!flash) return;
    flash.textContent = message;
    flash.classList.toggle('error', error === true);
    flash.classList.add('visible');
    clearTimeout(flashTimer);
    flashTimer = setTimeout(function () { flash.classList.remove('visible'); }, 3200);
  }

  function api(action, options, query) {
    options = options || {};
    var url = rootUrl('api/admin.php?action=' + encodeURIComponent(action));
    if (query) url += '&' + query;
    options.credentials = 'include';
    options.cache = 'no-store';
    options.headers = Object.assign({ 'Accept': 'application/json' }, options.headers || {});
    if (options.method === 'POST') {
      options.headers['Content-Type'] = 'application/json';
      options.headers['X-CoreUI-CSRF'] = csrfToken;
    }
    return fetch(url, options).then(function (response) {
      return response.json().catch(function () { return {}; }).then(function (data) {
        if (!response.ok || !data.ok) {
          var err = new Error(data.error || ('HTTP_' + response.status));
          err.data = data;
          if (response.status === 401) location.replace(rootUrl('login.html'));
          if (response.status === 403 && data.error === 'insufficient_permissions') hideAdmin();
          throw err;
        }
        return data;
      });
    });
  }

  function post(action, body) {
    return api(action, { method: 'POST', body: JSON.stringify(body || {}) });
  }

  function el(tag, className, text) {
    var node = document.createElement(tag);
    if (className) node.className = className;
    if (text != null) node.textContent = String(text);
    return node;
  }

  // 0.8.92: what a person or the server wrote (a name, an email, a fact, a lore text, an audit entry) stays as it is
  // when the page is shown in another language.
  function written(tag, className, text) {
    var node = el(tag, className, text);
    node.setAttribute('data-no-translate', '');
    return node;
  }

  function tabs() {
    return window.CoreAISettingsTabs && window.CoreAISettingsTabs.instance;
  }

  function showAdmin() {
    if (navGroup) {
      navGroup.dataset.authorized = '1';
      navGroup.hidden = false;
    }
    if (startAdmin) startAdmin.hidden = false;
    if (adminShell) adminShell.hidden = false;
    if (adminGate) adminGate.hidden = true;
    var menu = window.CoreAISettingsMenu && window.CoreAISettingsMenu.instance;
    if (menu) menu.refresh();
    var instance = tabs();
    if (instance) {
      var destination = instance.refresh();
      if (adminShell && destination === 'start') instance.show('admin-uebersicht');
    }
  }

  function hideAdmin(message) {
    ready = false;
    if (navGroup) {
      navGroup.dataset.authorized = '0';
      navGroup.hidden = true;
    }
    if (startAdmin) startAdmin.hidden = true;
    if (adminShell) adminShell.hidden = true;
    if (adminGate) adminGate.hidden = false;
    if (adminMessage) adminMessage.textContent = message || 'Kein Zugriff auf die Verwaltung.';
    var menu = window.CoreAISettingsMenu && window.CoreAISettingsMenu.instance;
    if (menu) menu.refresh();
    var instance = tabs();
    if (instance && /^admin-/.test(instance.current())) instance.show('start');
  }

  // A category loads its data when its tab opens.
  function onView(event) {
    var name = event && event.detail ? event.detail.view : '';
    if (ready && VIEWS[name]) VIEWS[name]();
  }

  function loadOverview() {
    return api('overview').then(function (data) {
      csrfToken = data.csrf_token || csrfToken;
      runtimeState = data.settings || {};
      // The figures also show on the start view tiles.
      Object.keys(data.stats || {}).forEach(function (key) {
        document.querySelectorAll('[data-stat="' + key + '"]').forEach(function (target) {
          target.textContent = String(data.stats[key]);
        });
      });
      fillRuntime(runtimeState);
      adminLevel = typeof data.permission_level === 'number' ? data.permission_level : adminLevel;
      showExternal(data.external || null);
      showGuestGuard(data.client_address || null);
      loadOperationalNotice();
      loadOwnerAppearance();
    }).catch(function (error) { show('Übersicht: ' + error.message, true); });
  }

  function localDateTime(value) {
    if (!value) return '';
    var normalized = String(value).replace(' ', 'T');
    return normalized.slice(0, 16);
  }

  function previewOwnerAppearance() {
    var classic = document.getElementById('ownerLoginLayout').value === 'classic';
    document.getElementById('ownerLoginPreview').setAttribute('data-layout', classic ? 'classic' : 'stage');
    document.getElementById('ownerLoginPreviewText').textContent = classic
      ? 'Klassisch: zentrierte Karte, Studio-Logo und ursprünglicher Hintergrund.'
      : 'Terra-Net: Mara, Konsole und Funktionskacheln neben der Anmeldung.';
    var welcome = document.getElementById('ownerWelcomePreview');
    var greeting = document.getElementById('ownerWelcomeGreeting').value;
    welcome.textContent = '';
    welcome.appendChild(greeting ? written('span', '', greeting) : document.createTextNode('Standard: Begrüßung nach Tageszeit und Name.'));
  }
  function loadOwnerAppearance() {
    var card = document.getElementById('ownerAppearance');
    if (!card || actorLevel !== 0) { if (card) card.hidden = true; return; }
    api('appearance').then(function (data) {
      document.getElementById('ownerLoginLayout').value = data.appearance.login_layout;
      document.getElementById('ownerWelcomeGreeting').value = data.appearance.welcome_greeting;
      card.hidden = false; previewOwnerAppearance();
    }).catch(function (error) { show(error.message, true); });
  }
  function saveOwnerAppearance() {
    post('appearance_save', {login_layout:document.getElementById('ownerLoginLayout').value,
      welcome_greeting:document.getElementById('ownerWelcomeGreeting').value})
      .then(function () { previewOwnerAppearance(); show('Vorgaben gespeichert.'); })
      .catch(function (error) { show(error.message, true); });
  }

  var noticeState = null, noticeServerClock = 0, noticeReceivedAt = 0;
  function renderNoticeStatus() {
    var status = document.getElementById('systemNoticeStatus');
    if (!status || !noticeState) return;
    var left = noticeState.expires_at ? Math.max(0, Math.ceil((noticeState.expires_at * 1000 - noticeServerClock - (performance.now() - noticeReceivedAt)) / 1000)) : null;
    status.textContent = !noticeState.active || left === 0 ? 'INAKTIV'
      : (left === null ? 'AKTIV BIS ZUR DEAKTIVIERUNG'
        : 'AKTIV: noch ' + Math.floor(left / 60) + ':' + String(left % 60).padStart(2,'0'));
  }
  function noticeResponse(data, fill) {
    noticeState = data.notice;
    noticeServerClock = Number(data.server_time) * 1000; noticeReceivedAt = performance.now();
    if (fill && noticeState) {
      document.getElementById('systemNoticeText').value = noticeState.text || '';
      document.getElementById('systemNoticeMinutes').value = noticeState.expires_at
        ? Math.max(0, Math.ceil((noticeState.expires_at - Number(data.server_time)) / 60)) : 0;
      previewNotice();
    }
    renderNoticeStatus();
  }
  function loadOperationalNotice() {
    return fetch(rootUrl('api/public_shell.php'), {credentials:'include',cache:'no-store'})
      .then(function (r) { return r.json(); }).then(function (data) { if (data.ok) noticeResponse(data, true); })
      .catch(function (error) { show(error.message, true); });
  }
  function previewNotice() {
    var preview = document.getElementById('systemNoticePreview');
    preview.textContent = '';
    preview.appendChild(written('span', '', document.getElementById('systemNoticeText').value));
  }
  function publishNotice() {
    var minutes = Number(document.getElementById('systemNoticeMinutes').value);
    if (!Number.isInteger(minutes) || minutes < 0 || minutes > 10080) {
      show('Dauer: 0 bis 10080 ganze Minuten.', true); return;
    }
    post('notice_publish', {text:document.getElementById('systemNoticeText').value, minutes:minutes})
      .then(function (data) { noticeResponse(data, true); if (window.CoreUIShell) window.CoreUIShell.refresh(); })
      .catch(function (error) { show(error.message, true); });
  }
  function disableNotice() {
    post('notice_disable', {}).then(function (data) {
      noticeResponse(data, true); if (window.CoreUIShell) window.CoreUIShell.refresh();
    }).catch(function (error) { show(error.message, true); });
  }
  function revokeLogins() {
    var keep = document.getElementById('keepCurrentLogin').checked;
    var message = keep ? 'Alle anderen Anmeldungen beenden, einschließlich weiterer Admin-Geräte und Gäste?'
      : 'ALLE Anmeldungen einschließlich dieser Anmeldung beenden?';
    if (!window.confirm(message)) return;
    var button = document.getElementById('revokeAllLogins'); button.disabled = true;
    post('sessions_revoke', {confirm:'REVOKE',keep_current:keep}).then(function (data) {
      var text = data.revoked_count + ' registrierte Anmeldungen beendet. Ältere Sitzungen sind ebenfalls ungültig.';
      document.getElementById('revokeLoginResult').textContent = text;
      if (!keep) location.replace(rootUrl('login.html?session=ended'));
    }).catch(function (error) { show(error.message, true); }).finally(function () { button.disabled = false; });
  }

  var ROLE_OPTIONS = [[0, 'INHABER'], [1, 'ADMIN'], [4, 'NUTZER']];
  // 0.5.83: models outside CoreAI and their releases per account (Inhaber only).
  var modelAccess = null;

  function loadModelAccess() {
    if (actorLevel !== 0) return Promise.resolve(null);
    return api('model_access').then(function (data) {
      modelAccess = data;
      return data;
    }).catch(function (error) {
      modelAccess = null;
      show('Cores: ' + error.message, true);
      return null;
    });
  }

  function grantsOf(user) {
    var grants = modelAccess && modelAccess.grants ? modelAccess.grants[String(user.id)] : null;
    return Array.isArray(grants) ? grants : [];
  }

  // Cell of the CORES column: the release button, or why there is none.
  function modelCell(user, row) {
    var cell = el('td', 'model-access-cell');
    if (Number(user.is_guest) === 1) { cell.appendChild(el('small', '', 'Standard-Core')); return cell; }
    if (Number(user.permission_level) === 0) { cell.appendChild(el('small', '', 'alle (Inhaber)')); return cell; }
    if (actorLevel !== 0 || !modelAccess) { cell.appendChild(el('small', '', 'nur Inhaber')); return cell; }
    var toggle = el('button', 'model-access-toggle', 'FREIGABEN (' + grantsOf(user).length + ')');
    toggle.type = 'button';
    toggle.setAttribute('aria-expanded', 'false');
    toggle.addEventListener('click', function () {
      var open = row.nextSibling && row.nextSibling.classList && row.nextSibling.classList.contains('model-access-row');
      closePanel(row);
      if (open) return;
      row.parentNode.insertBefore(modelPanel(user, toggle), row.nextSibling);
      toggle.setAttribute('aria-expanded', 'true');
    });
    cell.appendChild(toggle);
    return cell;
  }

  // One panel row under an account at a time (Core releases or deleting).
  function closePanel(row) {
    var next = row.nextSibling;
    if (next && next.classList && next.classList.contains('user-panel-row')) next.parentNode.removeChild(next);
    row.querySelectorAll('[aria-expanded="true"]').forEach(function (button) { button.setAttribute('aria-expanded', 'false'); });
  }

  // 0.5.84: who may be deleted by whom (the server checks the same):
  // never oneself or an Inhaber, an Admin only Nutzer and Gaeste.
  function canDelete(user) {
    var level = Number(user.permission_level);
    if (Number(user.id) === actorId || level === 0) return false;
    return actorLevel === 0 || (actorLevel === 1 && level > 1);
  }

  function accountName(user) {
    return String(user.username || user.id);
  }

  // 0.5.85: who may change whom under BEARBEITEN (the server checks the same):
  // the own account only for name and e-mail; never another Inhaber or Mara.
  function canManage(user) {
    var level = Number(user.permission_level);
    if (Number(user.id) === actorId) return true;
    if (level === 0) return false;
    return actorLevel === 0 || (actorLevel === 1 && level > 1);
  }

  // 0.5.85: own rules per account and the global tool switches (from the user list).
  var userPolicies = {};
  var globalTools = {};
  var policyReady = true;
  var TOOL_LABELS = [['web', 'Websuche'], ['browse', 'Browser'], ['python', 'Python'], ['image', 'Bilder']];
  var ctxChoices = [];
  // 0.6.86: plans (Free, Go, Plus, Pro) per account and what each template writes.
  var userPlans = {};
  var planCatalog = {};
  var planReady = true;
  var PLAN_OPTIONS = [['', 'Kein Plan'], ['free', 'Free'], ['go', 'Go'], ['plus', 'Plus'], ['pro', 'Pro']];
  // 0.7.28: storage (Settings > Speicher): bytes per account, the limit for all accounts (MiB, null = none).
  var storageUsed = {};
  var storageLimitMb = null;
  var storageReady = true;

  function gbLabel(bytes) {
    var gb = Number(bytes || 0) / 1073741824;
    return (gb >= 10 ? Math.round(gb) : Math.round(gb * 100) / 100).toString().replace('.', ',') + ' GB';
  }
  // GB in a field -> MiB for the server; '' for empty, 0 or nonsense.
  function gbToMb(value) {
    var gb = parseFloat(String(value || '').replace(',', '.'));
    return isFinite(gb) && gb > 0 ? String(Math.round(gb * 1024)) : '';
  }

  function ctxLabel(n) {
    n = Number(n) || 0;
    if (n >= 1048576 && n % 1048576 === 0) return (n / 1048576) + 'M';
    return Math.round(n / 1024) + 'K';
  }

  function policyOf(user) {
    return userPolicies[String(user.id)] || { tools: { web: true, browse: true, python: true }, daily_messages: null, max_num_ctx: null };
  }

  var MANAGE_ERRORS = {
    invalid_password: 'Das Passwort braucht mindestens 12 Zeichen.',
    invalid_username: 'Das ist keine gültige E-Mail.',
    invalid_display_name: 'Der Anzeigename darf nicht leer sein.',
    username_taken: 'Diese E-Mail gehört schon zu einem anderen Konto.',
    guest_account: 'Gäste haben kein Passwort und keine eigene E-Mail.',
    protected_account: 'Dieses Konto ist geschützt.',
    use_account_settings: 'Das eigene Passwort und die eigenen Geräte stehen im Tab Konto.',
    own_policy: 'Für das eigene Konto gelten die globalen Schalter unter Betrieb.',
    invalid_daily_messages: 'Nachrichten pro Tag: eine Zahl von 1 bis 100000, oder leer für ohne Grenze.',
    invalid_max_num_ctx: 'Dieses Kontextfenster gibt es nicht.',
    missing_schema_021: 'Migration 021 fehlt noch. Bitte das Update einspielen.',
    missing_schema_039: 'Migration 039 fehlt noch. Bitte das Update einspielen.',
    invalid_storage_mb: 'Speicher: eine Zahl in GB (bis 10240), 0 für ohne Grenze, oder leer für den Standard aller Konten.',
    missing_schema_031: 'Migration 031 fehlt noch. Bitte das Update einspielen.',
    invalid_plan: 'Diesen Plan gibt es nicht.'
  };

  // 0.6.86: what a plan template writes, in one line for Admin Core.
  function planText(key) {
    var def = planCatalog[key];
    if (!key || !def) return 'Kein Plan: Werkzeuge und Limits bleiben, wie sie sind.';
    var p = def.policy || {};
    var on = TOOL_LABELS.filter(function (tool) { return p.tools && p.tools[tool[0]]; }).map(function (tool) { return tool[1]; });
    return def.label + ': ' + (on.length ? on.join(', ') : 'keine Werkzeuge') + '; '
      + (p.daily_messages ? p.daily_messages + ' Nachrichten pro Tag' : 'Nachrichten ohne Grenze') + '; '
      + (p.max_num_ctx ? 'Kontextfenster bis ' + ctxLabel(p.max_num_ctx) : 'größtes Kontextfenster') + '.';
  }

  function manageError(prefix, error) {
    show(prefix + ': ' + (MANAGE_ERRORS[error.message] || error.message), true);
  }

  function editSection(title, note) {
    var box = el('section', 'user-edit-section');
    box.appendChild(el('h4', '', title));
    if (note) box.appendChild(el('p', 'model-access-note', note));
    return box;
  }

  function editField(box, label, input) {
    var wrap = el('label', 'user-edit-field');
    wrap.appendChild(el('span', '', label));
    wrap.appendChild(input);
    box.appendChild(wrap);
    return input;
  }

  // Row under an account: its settings in sections, each saved on its own.
  function editPanel(user, toggle) {
    var self = Number(user.id) === actorId;
    var guest = Number(user.is_guest) === 1;
    var tr = el('tr', 'user-panel-row user-edit-row');
    var td = el('td');
    td.colSpan = 7;
    var grid = el('div', 'user-edit-grid');

    // Name und E-Mail
    var identity = editSection('Name und E-Mail', guest ? 'Gäste behalten ihre automatische Kennung; nur der Name ist änderbar.' : '');
    var nameInput = document.createElement('input');
    nameInput.type = 'text';
    nameInput.maxLength = 64;
    nameInput.value = user.display_name || '';
    editField(identity, 'ANZEIGENAME', nameInput);
    var mailInput = document.createElement('input');
    mailInput.type = 'email';
    mailInput.value = user.username || '';
    mailInput.disabled = guest;
    editField(identity, 'LOGIN-E-MAIL', mailInput);
    var saveIdentity = el('button', 'settings-action compact', 'NAME UND E-MAIL SPEICHERN');
    saveIdentity.type = 'button';
    saveIdentity.addEventListener('click', function () {
      saveIdentity.disabled = true;
      post('user_identity', { user_id: Number(user.id), display_name: nameInput.value, username: mailInput.value }).then(function (data) {
        show('Konto ' + user.id + ': ' + (data.user && data.user.email_changed ? 'Name und E-Mail gespeichert. Anmeldung ab jetzt mit ' + data.user.username + '.' : 'Name gespeichert.'));
        return loadUsers();
      }).catch(function (error) { manageError('Name und E-Mail', error); saveIdentity.disabled = false; });
    });
    identity.appendChild(saveIdentity);
    grid.appendChild(identity);

    // Passwort und Anmeldungen (not for the own account: that is the Konto tab)
    var logins = Number(user.login_count) || 0;
    var access = editSection('Passwort und Anmeldungen', self
      ? 'Dein eigenes Passwort und deine Geräte verwaltest du im Tab Konto.'
      : 'Aktive Anmeldungen: ' + logins + '. Ein neues Passwort meldet das Konto auf allen Geräten ab.');
    if (!self) {
      if (!guest) {
        var pass = document.createElement('input');
        pass.type = 'password';
        pass.autocomplete = 'new-password';
        pass.minLength = 12;
        pass.placeholder = 'mindestens 12 Zeichen';
        editField(access, 'NEUES PASSWORT', pass);
        var setPass = el('button', 'settings-action compact', 'PASSWORT SETZEN');
        setPass.type = 'button';
        setPass.disabled = true;
        pass.addEventListener('input', function () { setPass.disabled = pass.value.length < 12; });
        setPass.addEventListener('click', function () {
          setPass.disabled = true;
          post('user_password', { user_id: Number(user.id), password: pass.value }).then(function (data) {
            pass.value = '';
            show('Konto ' + user.id + ': neues Passwort gesetzt, ' + (data.logins_ended || 0) + ' Anmeldungen beendet.');
            return loadUsers();
          }).catch(function (error) { manageError('Passwort', error); setPass.disabled = pass.value.length < 12; });
        });
        access.appendChild(setPass);
      }
      var logout = el('button', 'settings-action compact danger', 'ALLE GERÄTE ABMELDEN');
      logout.type = 'button';
      logout.disabled = logins === 0;
      logout.addEventListener('click', function () {
        logout.disabled = true;
        post('user_logout_all', { user_id: Number(user.id) }).then(function (data) {
          show('Konto ' + user.id + ': ' + (data.logins_ended || 0) + ' Anmeldungen beendet.');
          return loadUsers();
        }).catch(function (error) { manageError('Abmelden', error); logout.disabled = false; });
      });
      access.appendChild(logout);
    }
    grid.appendChild(access);

    // Werkzeuge (not for the own account: the switches under Betrieb apply there)
    if (!self) {
      var policy = policyOf(user);
      var tools = editSection('Werkzeuge', policyReady
        ? 'Haken weg sperrt ein Werkzeug nur für dieses Konto. Was unter Betrieb aus ist, bleibt für alle aus.'
        : MANAGE_ERRORS.missing_schema_021);
      var boxes = {};
      TOOL_LABELS.forEach(function (tool) {
        var label = el('label', 'model-access-choice user-tool-choice');
        var box = document.createElement('input');
        box.type = 'checkbox';
        box.value = tool[0];
        var globalOn = globalTools[tool[0]] !== false;
        box.checked = policy.tools[tool[0]] !== false;
        box.disabled = !globalOn || !policyReady;
        label.appendChild(box);
        label.appendChild(el('span', '', tool[1] + (globalOn ? '' : ' (global aus)')));
        tools.appendChild(label);
        boxes[tool[0]] = box;
      });
      var saveTools = el('button', 'settings-action compact', 'WERKZEUGE SPEICHERN');
      saveTools.type = 'button';
      saveTools.disabled = !policyReady;
      saveTools.addEventListener('click', function () {
        var chosen = {};
        TOOL_LABELS.forEach(function (tool) { chosen[tool[0]] = boxes[tool[0]].checked; });
        saveTools.disabled = true;
        post('user_policy', { user_id: Number(user.id), tools: chosen }).then(function (data) {
          userPolicies[String(user.id)] = data.policy;
          var off = TOOL_LABELS.filter(function (tool) { return !data.policy.tools[tool[0]]; }).map(function (tool) { return tool[1]; });
          show('Konto ' + user.id + ': ' + (off.length ? 'gesperrt: ' + off.join(', ') + '.' : 'alle Werkzeuge erlaubt.'));
        }).catch(function (error) { manageError('Werkzeuge', error); }).finally(function () { saveTools.disabled = !policyReady; });
      });
      tools.appendChild(saveTools);
      grid.appendChild(tools);

      // Limits: messages per day and the largest context window.
      var used = policy.daily_messages !== null && policy.used_today != null
        ? ' Heute gesendet: ' + policy.used_today + ' von ' + policy.daily_messages + '.' : '';
      var limits = editSection('Limits', policyReady
        ? 'Leer heißt ohne eigene Grenze. Das Tageslimit zählt 24 Stunden ab der ersten Nachricht.' + used
        : MANAGE_ERRORS.missing_schema_021);
      var daily = document.createElement('input');
      daily.type = 'number';
      daily.min = '1';
      daily.max = '100000';
      daily.step = '1';
      daily.placeholder = 'ohne Grenze';
      daily.value = policy.daily_messages != null ? String(policy.daily_messages) : '';
      daily.disabled = !policyReady;
      editField(limits, 'NACHRICHTEN PRO TAG', daily);
      var ctx = document.createElement('select');
      var none = el('option', '', 'ohne Grenze');
      none.value = '';
      ctx.appendChild(none);
      ctxChoices.forEach(function (n) {
        var option = el('option', '', 'bis ' + ctxLabel(n));
        option.value = String(n);
        if (Number(policy.max_num_ctx) === Number(n)) option.selected = true;
        ctx.appendChild(option);
      });
      ctx.disabled = !policyReady;
      editField(limits, 'GRÖSSTES KONTEXTFENSTER', ctx);
      // 0.7.28: storage: empty = the limit for all accounts (Betrieb), 0 = no limit, otherwise GB.
      var storage = document.createElement('input');
      storage.type = 'number';
      storage.min = '0';
      storage.max = '10240';
      storage.step = '0.5';
      storage.placeholder = storageLimitMb ? 'Standard: ' + gbLabel(storageLimitMb * 1048576) : 'Standard: ohne Grenze';
      storage.value = policy.storage_mb == null ? '' : (Number(policy.storage_mb) === 0 ? '0' : String(Math.round(Number(policy.storage_mb) / 1024 * 100) / 100));
      storage.disabled = !policyReady || !storageReady;
      editField(limits, 'SPEICHER (GB)', storage);
      var storageNote = el('p', 'admin-storage-note', 'Belegt: ' + gbLabel(storageUsed[String(user.id)] || 0)
        + '. Leer: Standard aller Konten. 0: ohne Grenze.' + (storageReady ? '' : ' ' + MANAGE_ERRORS.missing_schema_039));
      limits.appendChild(storageNote);
      var saveLimits = el('button', 'settings-action compact', 'LIMITS SPEICHERN');
      saveLimits.type = 'button';
      saveLimits.disabled = !policyReady;
      saveLimits.addEventListener('click', function () {
        var dailyValue = daily.value.trim() === '' ? null : Number(daily.value);
        var payload = { user_id: Number(user.id), daily_messages: dailyValue, max_num_ctx: ctx.value === '' ? null : Number(ctx.value) };
        if (storageReady) {
          var gbText = storage.value.trim();
          payload.storage_mb = gbText === '' ? null : (Number(gbText) === 0 ? 0 : Math.round(Number(gbText) * 1024));
        }
        saveLimits.disabled = true;
        post('user_policy', payload).then(function (data) {
          userPolicies[String(user.id)] = data.policy;
          var p = data.policy;
          var storageText = p.storage_mb == null ? 'Speicher wie alle Konten' : (Number(p.storage_mb) === 0 ? 'Speicher ohne Grenze' : 'Speicher ' + gbLabel(Number(p.storage_mb) * 1048576));
          show('Konto ' + user.id + ': ' + (p.daily_messages ? p.daily_messages + ' Nachrichten pro Tag' : 'kein Tageslimit') + ', '
            + (p.max_num_ctx ? 'Kontextfenster bis ' + ctxLabel(p.max_num_ctx) : 'Kontextfenster ohne Grenze') + ', ' + storageText + '.');
        }).catch(function (error) { manageError('Limits', error); }).finally(function () { saveLimits.disabled = !policyReady; });
      });
      limits.appendChild(saveLimits);
      grid.appendChild(limits);

      // 0.6.86: Plan: a template that fills Werkzeuge and Limits above (Settings > Konto shows it).
      if (!guest) {
        var planBox = editSection('Plan', planReady
          ? 'Eine Vorlage setzt Werkzeuge und Limits. Einzelne Änderungen danach bleiben möglich, der Plan heißt dann "angepasst". Alle Pläne sind kostenlos.'
          : MANAGE_ERRORS.missing_schema_031);
        var planSelect = document.createElement('select');
        planSelect.className = 'user-plan-select';
        PLAN_OPTIONS.forEach(function (choice) {
          var option = el('option', '', choice[1]);
          option.value = choice[0];
          if ((userPlans[String(user.id)] || '') === choice[0]) option.selected = true;
          planSelect.appendChild(option);
        });
        planSelect.disabled = !planReady || !policyReady;
        editField(planBox, 'PLAN', planSelect);
        var planInfo = el('p', 'model-access-note', planText(planSelect.value));
        planSelect.addEventListener('change', function () { planInfo.textContent = planText(planSelect.value); });
        planBox.appendChild(planInfo);
        var savePlan = el('button', 'settings-action compact', 'PLAN ÜBERNEHMEN');
        savePlan.type = 'button';
        savePlan.disabled = planSelect.disabled;
        savePlan.addEventListener('click', function () {
          savePlan.disabled = true;
          post('user_plan', { user_id: Number(user.id), plan: planSelect.value || null }).then(function (data) {
            userPlans[String(user.id)] = data.plan || '';
            userPolicies[String(user.id)] = data.policy;
            var p = data.policy || {};
            TOOL_LABELS.forEach(function (tool) { if (boxes[tool[0]]) boxes[tool[0]].checked = !!(p.tools && p.tools[tool[0]]); });
            daily.value = p.daily_messages != null ? String(p.daily_messages) : '';
            ctx.value = p.max_num_ctx != null ? String(p.max_num_ctx) : '';
            show('Konto ' + user.id + ': ' + (data.plan ? 'Plan ' + planCatalog[data.plan].label + ' übernommen, Werkzeuge und Limits gesetzt.' : 'kein Plan mehr, Werkzeuge und Limits bleiben.'));
          }).catch(function (error) { manageError('Plan', error); }).finally(function () { savePlan.disabled = planSelect.disabled; });
        });
        planBox.appendChild(savePlan);
        grid.insertBefore(planBox, tools);
      }
    }

    td.appendChild(grid);
    tr.appendChild(td);
    return tr;
  }

  var LEDGER_ERRORS = {
    erasure_ledger_unavailable: 'Die Löschliste ist nicht erreichbar. Ohne sie wird nichts gelöscht. Bitte CoreAI aktualisieren oder den Ordner var/account-erasure prüfen.',
    erasure_ledger_full: 'Die Löschliste ist nicht erreichbar. Ohne sie wird nichts gelöscht. Bitte CoreAI aktualisieren oder den Ordner var/account-erasure prüfen.',
    erasure_ledger_invalid: 'Die Löschliste ist beschädigt. Ohne sie wird nichts gelöscht; der Preflight zeigt, wie sie repariert wird.'
  };
  var DELETE_ERRORS = {
    erasure_ledger_unavailable: LEDGER_ERRORS.erasure_ledger_unavailable,
    erasure_ledger_full: LEDGER_ERRORS.erasure_ledger_full,
    erasure_ledger_invalid: LEDGER_ERRORS.erasure_ledger_invalid,
    account_file_erasure_migration_required: 'Die Dateilöschung ist noch nicht eingerichtet. Bitte zuerst CoreAI aktualisieren.',
    account_busy: 'Das Konto arbeitet gerade (laufende Antwort, Browser oder Python). Kurz warten und erneut löschen.',
    protected_account: 'Dieses Konto ist geschützt und kann nicht gelöscht werden.',
    self_delete_blocked: 'Das eigene Konto kann hier nicht gelöscht werden.',
    delete_confirmation_required: 'Die eingetippte Bestätigung stimmt nicht.',
    user_not_found: 'Das Konto gibt es nicht mehr.'
  };

  // Row under an account: what goes, the typed confirmation, then delete.
  function deletePanel(user, toggle) {
    var tr = el('tr', 'user-panel-row user-delete-row');
    var td = el('td');
    td.colSpan = 7;
    var who = (user.display_name || accountName(user)) + (user.username ? ' (' + user.username + ')' : '');
    td.appendChild(el('p', 'user-delete-title', 'Konto ' + who + ' endgültig löschen?'));
    td.appendChild(el('p', 'model-access-note', 'Gelöscht werden alle Chats mit Nachrichten, Anhängen und Dateien, hochgeladenes Wissen, '
      + 'Erinnerungen deiner CoreAI an dieses Konto, Profil und Avatare, Einstellungen, Core-Freigaben und alle Anmeldungen. '
      + 'Das lässt sich nicht rückgängig machen. Im Audit bleiben Kontonummer, Rolle und protokollierte Aktionen ohne Namen oder E-Mail.'));
    var label = el('label', 'user-delete-confirm');
    label.appendChild(el('span', '', 'Zum Bestätigen eintippen: '));
    label.appendChild(written('code', '', accountName(user)));
    var input = document.createElement('input');
    input.type = 'text';
    input.autocomplete = 'off';
    input.spellcheck = false;
    input.setAttribute('aria-label', 'Bestätigung: ' + accountName(user));
    label.appendChild(input);
    td.appendChild(label);
    var actions = el('div', 'user-delete-actions');
    var cancel = el('button', 'settings-action compact', 'ABBRECHEN');
    cancel.type = 'button';
    var confirm = el('button', 'settings-action compact danger', 'ENDGÜLTIG LÖSCHEN');
    confirm.type = 'button';
    confirm.disabled = true;
    actions.appendChild(cancel);
    actions.appendChild(confirm);
    td.appendChild(actions);
    tr.appendChild(td);

    input.addEventListener('input', function () {
      confirm.disabled = input.value.trim().toLowerCase() !== accountName(user).toLowerCase();
    });
    cancel.addEventListener('click', function () {
      tr.parentNode.removeChild(tr);
      toggle.setAttribute('aria-expanded', 'false');
      toggle.focus();
    });
    confirm.addEventListener('click', function () {
      confirm.disabled = true;
      cancel.disabled = true;
      post('user_delete', { user_id: Number(user.id), confirm: input.value.trim() }).then(function (data) {
        var d = data.deleted || {};
        if (d.files_queued) show('Das Konto ist gelöscht. Die Dateilöschung ist vorgemerkt; fehlgeschlagene Versuche werden wiederholt.');
        else show('Konto ' + accountName(user) + ' gelöscht: ' + (d.sessions_deleted || 0) + ' Chats, '
          + (d.messages_deleted || 0) + ' Nachrichten, ' + (d.files_deleted || 0) + ' Dateien.');
        return Promise.all([loadUsers(), loadOverview()]);
      }).catch(function (error) {
        show('Löschen: ' + (DELETE_ERRORS[error.message] || error.message), true);
        confirm.disabled = input.value.trim().toLowerCase() !== accountName(user).toLowerCase();
        cancel.disabled = false;
      });
    });
    setTimeout(function () { input.focus(); }, 0);
    return tr;
  }

  // Row under an account: one switch per model outside CoreAI, then save.
  function modelPanel(user, toggle) {
    var tr = el('tr', 'user-panel-row model-access-row');
    var td = el('td');
    td.colSpan = 7;
    var models = (modelAccess && modelAccess.models) || [];
    var granted = grantsOf(user);
    td.appendChild(el('p', 'model-access-note', models.length
      ? 'Fremde Cores außerhalb von CoreAI und externe Cores für ' + (user.display_name || user.username || ('Konto ' + user.id))
        + '. Die Cores der TCI brauchen keine Freigabe.'
      : 'Keine fremden Cores außerhalb von CoreAI in Ollama und keine externen Cores angeboten.'));
    if (modelAccess && modelAccess.ollama === false) {
      td.appendChild(el('p', 'model-access-note warn', 'Ollama-Liste gerade nicht erreichbar; gezeigt werden nur bestehende Freigaben.'));
    }
    var list = el('div', 'model-access-list');
    models.forEach(function (name) {
      var label = el('label', 'model-access-choice');
      var box = document.createElement('input');
      box.type = 'checkbox';
      box.value = name;
      box.checked = granted.indexOf(name) >= 0;
      label.appendChild(box);
      // 0.8.15: an external Core ("extern:<name>") from the external adapter.
      var external = /^extern:/i.test(name);
      label.appendChild(written('span', '', external ? name.replace(/^extern:/i, '') : name));
      if (external) label.appendChild(document.createTextNode(' (extern)'));
      list.appendChild(label);
    });
    td.appendChild(list);
    var save = el('button', 'settings-action compact', 'FREIGABEN SPEICHERN');
    save.type = 'button';
    save.disabled = models.length === 0;
    save.addEventListener('click', function () {
      var chosen = Array.prototype.slice.call(list.querySelectorAll('input:checked')).map(function (box) { return box.value; });
      save.disabled = true;
      post('model_access_save', { user_id: Number(user.id), models: chosen }).then(function (data) {
        if (modelAccess) {
          if (!modelAccess.grants || Array.isArray(modelAccess.grants)) modelAccess.grants = {};
          modelAccess.grants[String(user.id)] = data.models || [];
        }
        toggle.textContent = 'FREIGABEN (' + (data.models || []).length + ')';
        show('Freigaben für Benutzer ' + user.id + ' gespeichert.');
      }).catch(function (error) {
        show('Freigaben: ' + error.message, true);
      }).finally(function () { save.disabled = false; });
    });
    td.appendChild(save);
    tr.appendChild(td);
    return tr;
  }

  function roleName(level, guest) {
    if (guest) return 'GAST';
    var hit = ROLE_OPTIONS.filter(function (role) { return role[0] === Number(level); })[0];
    return hit ? hit[1] : 'NUTZER';
  }

  function loadUsers() {
    var q = document.getElementById('userSearch').value.trim();
    return Promise.all([api('users', null, 'limit=150&q=' + encodeURIComponent(q)), loadModelAccess()]).then(function (both) {
      var data = both[0];
      userPolicies = data.policies && !Array.isArray(data.policies) ? data.policies : {};
      globalTools = data.tools || {};
      ctxChoices = Array.isArray(data.ctx_choices) ? data.ctx_choices : [];
      policyReady = data.policy_ready !== false;
      userPlans = data.plans && !Array.isArray(data.plans) ? data.plans : {};
      planCatalog = data.plan_catalog && !Array.isArray(data.plan_catalog) ? data.plan_catalog : {};
      planReady = data.plan_ready !== false;
      storageUsed = data.storage_used && !Array.isArray(data.storage_used) ? data.storage_used : {};
      storageLimitMb = data.storage_limit_mb != null ? Number(data.storage_limit_mb) : null;
      storageReady = data.storage_ready !== false;
      var tbody = document.getElementById('userRows');
      tbody.innerHTML = '';
      (data.items || []).forEach(function (user) {
        var row = document.createElement('tr');
        row.appendChild(el('td', '', user.id));
        var account = el('td');
        var shownName = user.display_name || user.username;
        account.appendChild(shownName ? written('strong', '', shownName) : el('strong', '', 'ohne E-Mail'));
        account.appendChild(written('small', '', (user.username || '') + (user.character_name ? (' // ' + user.character_name) : '')));
        var planKey = userPlans[String(user.id)];
        if (planKey && planCatalog[planKey]) account.appendChild(el('small', 'user-plan', 'PLAN ' + String(planCatalog[planKey].label).toUpperCase()));
        row.appendChild(account);

        var levelCell = el('td');
        var level = document.createElement('select');
        // 0.5.79: CoreAI roles instead of the old game ranks; a guest stays a guest.
        var roles = Number(user.is_guest) === 1 ? [[4, 'GAST']] : ROLE_OPTIONS;
        roles.forEach(function (role) {
          var option = el('option', '', role[1]);
          option.value = String(role[0]);
          if (Number(user.permission_level) === role[0] || roles.length === 1) option.selected = true;
          level.appendChild(option);
        });
        level.disabled = roles.length === 1;
        levelCell.appendChild(level);
        row.appendChild(levelCell);

        var banCell = el('td');
        var until = document.createElement('input');
        until.type = 'datetime-local';
        until.value = localDateTime(user.banned_until);
        until.title = user.banned_reason || '';
        if (user.banned_reason) until.setAttribute('data-no-translate', '');
        banCell.appendChild(until);
        row.appendChild(banCell);
        row.appendChild(el('td', '', user.session_count || 0));
        row.appendChild(modelCell(user, row));
        var actionCell = el('td');
        var actions = actionCell.appendChild(el('div', 'user-actions'));
        var save = el('button', '', 'SPEICHERN');
        save.type = 'button';
        save.addEventListener('click', function () {
          var reason = '';
          if (until.value) reason = window.prompt('Interner Sperrgrund:', user.banned_reason || '') || '';
          post('user_update', {
            user_id: Number(user.id),
            permission_level: Number(level.value),
            banned_until: until.value,
            banned_reason: reason
          }).then(function () {
            show('Benutzer ' + user.id + ' gespeichert.');
            loadUsers();
          }).catch(function (error) { show('Benutzer: ' + error.message, true); });
        });
        actions.appendChild(save);
        if (canManage(user)) {
          var edit = el('button', 'user-edit-toggle', 'BEARBEITEN');
          edit.type = 'button';
          edit.setAttribute('aria-expanded', 'false');
          edit.addEventListener('click', function () {
            var open = row.nextSibling && row.nextSibling.classList && row.nextSibling.classList.contains('user-edit-row');
            closePanel(row);
            if (open) return;
            row.parentNode.insertBefore(editPanel(user, edit), row.nextSibling);
            edit.setAttribute('aria-expanded', 'true');
          });
          actions.appendChild(edit);
        }
        if (canDelete(user)) {
          var remove = el('button', 'danger user-delete-toggle', 'LÖSCHEN');
          remove.type = 'button';
          remove.setAttribute('aria-expanded', 'false');
          remove.addEventListener('click', function () {
            var open = row.nextSibling && row.nextSibling.classList && row.nextSibling.classList.contains('user-delete-row');
            closePanel(row);
            if (open) return;
            row.parentNode.insertBefore(deletePanel(user, remove), row.nextSibling);
            remove.setAttribute('aria-expanded', 'true');
          });
          actions.appendChild(remove);
        }
        row.appendChild(actionCell);
        tbody.appendChild(row);
      });
    }).catch(function (error) { show('Benutzer: ' + error.message, true); });
  }

  function createUser(event) {
    event.preventDefault();
    var button = document.querySelector('#adminUserForm button[type="submit"]');
    if (button) button.disabled = true;
    post('user_create', {
      display_name: document.getElementById('newUserDisplayName').value,
      username: document.getElementById('newUserEmail').value,
      password: document.getElementById('newUserPassword').value,
      permission_level: Number(document.getElementById('newUserLevel').value) || 4
    }).then(function (data) {
      document.getElementById('adminUserForm').reset();
      show('Benutzer #' + data.user.id + ' wurde mit eigenem CoreAI: TCI Interface-Profil angelegt.');
      return Promise.all([loadUsers(), loadOverview()]);
    }).catch(function (error) {
      var labels = {
        username_taken: 'Diese Login-E-Mail ist bereits vergeben.',
        invalid_password: 'Das Startpasswort muss mindestens 12 Zeichen lang sein.',
        protected_account: 'Diese Rolle darf dein Administrationskonto nicht vergeben.'
      };
      show(labels[error.message] || ('Benutzeranlage: ' + error.message), true);
    }).finally(function () { if (button) button.disabled = false; });
  }

  function resetMemoryForm() {
    document.getElementById('adminMemoryId').value = '0';
    document.getElementById('adminMemoryFact').value = '';
    document.getElementById('adminMemoryScope').value = 'global';
    document.getElementById('adminMemoryRelevance').value = '5';
    document.getElementById('adminMemoryUser').value = '0';
    document.getElementById('adminMemoryCharacter').value = '';
  }

  function editMemory(item) {
    document.getElementById('adminMemoryId').value = String(item.id || 0);
    document.getElementById('adminMemoryFact').value = item.fact || '';
    document.getElementById('adminMemoryScope').value = item.scope || 'global';
    document.getElementById('adminMemoryRelevance').value = String(item.relevance || 5);
    document.getElementById('adminMemoryUser').value = String(item.user_id || 0);
    document.getElementById('adminMemoryCharacter').value = item.character_id || '';
    document.getElementById('adminMemoryFact').focus();
    window.scrollTo({ top: 0, behavior: 'smooth' });
  }

  function loadMemories() {
    var q = document.getElementById('memorySearch').value.trim();
    var scope = document.getElementById('memoryScopeFilter').value;
    return api('memories', null, 'limit=250&q=' + encodeURIComponent(q) + '&scope=' + encodeURIComponent(scope)).then(function (data) {
      var list = document.getElementById('adminMemoryRows');
      list.innerHTML = '';
      (data.items || []).forEach(function (item) {
        var row = el('article', 'memory-admin-item');
        var body = el('div');
        body.appendChild(written('p', '', item.fact || ''));
        body.appendChild(written('small', '', '#' + item.id + ' // ' + String(item.scope || '').toUpperCase() + ' // REL.' + item.relevance + (item.username ? (' // ' + item.username) : '')));
        var actions = el('div', 'item-actions');
        var edit = el('button', '', 'EDIT');
        edit.addEventListener('click', function () { editMemory(item); });
        var remove = el('button', 'danger', 'LÖSCHEN');
        remove.addEventListener('click', function () {
          if (!window.confirm('Memory #' + item.id + ' wirklich löschen?')) return;
          post('memory_delete', { id: Number(item.id) }).then(function () {
            show('Memory gelöscht.');
            loadMemories();
          }).catch(function (error) { show('Memory: ' + error.message, true); });
        });
        actions.appendChild(edit);
        actions.appendChild(remove);
        row.appendChild(body);
        row.appendChild(actions);
        list.appendChild(row);
      });
      if (!(data.items || []).length) list.appendChild(el('div', 'admin-callout', 'KEINE MEMORY-EINTRÄGE GEFUNDEN'));
    }).catch(function (error) { show('Memory: ' + error.message, true); });
  }

  function saveMemory(event) {
    event.preventDefault();
    var body = {
      id: Number(document.getElementById('adminMemoryId').value) || 0,
      fact: document.getElementById('adminMemoryFact').value,
      scope: document.getElementById('adminMemoryScope').value,
      relevance: Number(document.getElementById('adminMemoryRelevance').value) || 5,
      user_id: Number(document.getElementById('adminMemoryUser').value) || 0,
      character_id: document.getElementById('adminMemoryCharacter').value.trim()
    };
    post('memory_upsert', body).then(function () {
      show('Memory gespeichert.');
      resetMemoryForm();
      loadMemories();
    }).catch(function (error) { show('Memory: ' + error.message, true); });
  }

  function renderLore(data) {
    var sourceBox = document.getElementById('loreSources');
    var select = document.getElementById('loreSourceFilter');
    sourceBox.innerHTML = '';
    var previous = select.value;
    select.innerHTML = '<option value="">ALLE QUELLEN</option>';
    (data.sources || []).forEach(function (source) {
      sourceBox.appendChild(written('span', 'lore-source', source.source + ' // ' + source.chunks + ' CHUNKS'));
      var option = written('option', '', source.source);
      option.value = source.source;
      select.appendChild(option);
    });
    select.value = previous;
    var results = document.getElementById('loreResults');
    results.innerHTML = '';
    (data.items || []).forEach(function (item) {
      var row = el('article', 'lore-item');
      var body = el('div');
      body.appendChild(written('p', '', item.chunk_text || ''));
      body.appendChild(written('small', '', item.source + ' // CHUNK ' + item.chunk_no + (item.title ? (' // ' + item.title) : '')));
      row.appendChild(body);
      results.appendChild(row);
    });
  }

  function loadLore(search) {
    var q = search ? document.getElementById('loreSearch').value.trim() : '';
    var source = search ? document.getElementById('loreSourceFilter').value : '';
    return api('lore', null, 'q=' + encodeURIComponent(q) + '&source=' + encodeURIComponent(source))
      .then(renderLore)
      .catch(function (error) { show('Lore: ' + error.message, true); });
  }

  function boolSetting(value) {
    return String(value) === '1';
  }

  // 0.5.78: can the server tell visitors apart? Behind a reverse proxy only if it
  // sends X-Forwarded-For; otherwise the per-network guest budget stays off.
  function showGuestGuard(client) {
    var note = document.getElementById('guestGuardNote');
    if (!note || !client) return;
    var title = document.getElementById('guestGuardTitle');
    var text = document.getElementById('guestGuardText');
    var known = client.source === 'direct' || client.source === 'forwarded';
    note.hidden = false;
    note.classList.toggle('amber', !known);
    title.textContent = known ? 'SCHUTZ VOR MEHRFACH-GÄSTEN AKTIV' : 'BESUCHER-ADRESSE NICHT ERKENNBAR';
    text.textContent = known
      ? 'Gäste aus demselben Netzwerk teilen sich ihr Kontingent für 24 Stunden; Browserdaten löschen bringt keine neuen Nachrichten. Ein Gerät kommt per Cookie in sein altes Gastkonto zurück.'
      : 'Der Reverse-Proxy meldet die Adresse der Besucher nicht, alle kommen scheinbar vom selben Rechner. Bis das behoben ist, wirken nur Gerätemerkmal, Tagesgrenze und Stundenlimit. Im Proxy ergänzen: proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;';
  }

  function fillRuntime(settings) {
    if (!settings) return;
    document.getElementById('registrationEnabled').checked = boolSetting(settings.registration_enabled);
    document.getElementById('guestEnabled').checked = boolSetting(settings.guest_enabled);
    document.getElementById('guestRetentionDays').value = settings.guest_retention_days != null ? settings.guest_retention_days : '30';
    document.getElementById('guestMessageLimit').value = settings.guest_message_limit || '5';
    document.getElementById('guestNetworkGuests').value = settings.guest_network_guests || '1';
    document.getElementById('guestDailyMessages').value = settings.guest_daily_messages != null ? settings.guest_daily_messages : '200';
    document.getElementById('guestToolWebEnabled').checked = settings.guest_tool_web_enabled == null ? true : boolSetting(settings.guest_tool_web_enabled);
    document.getElementById('guestToolBrowseEnabled').checked = settings.guest_tool_browse_enabled == null ? true : boolSetting(settings.guest_tool_browse_enabled);
    document.getElementById('guestToolPythonEnabled').checked = settings.guest_tool_python_enabled == null ? true : boolSetting(settings.guest_tool_python_enabled);
    document.getElementById('guestToolImageEnabled').checked = settings.guest_tool_image_enabled == null ? true : boolSetting(settings.guest_tool_image_enabled);
    document.getElementById('guestImageDailyLimit').value = settings.guest_image_daily_limit != null ? settings.guest_image_daily_limit : '3';
    document.getElementById('captchaEnabled').checked = settings.captcha_enabled == null ? true : boolSetting(settings.captcha_enabled);
    document.getElementById('maintenanceEnabled').checked = boolSetting(settings.maintenance_enabled);
    document.getElementById('memoryDefaultEnabled').checked = boolSetting(settings.memory_default_enabled);
    document.getElementById('promptLimit').value = settings.user_system_prompt_max_chars || '6000';
    // 0.7.28: storage for all accounts, kept in MiB, shown in GB.
    var storageMb = Number(settings.storage_limit_mb || 0);
    document.getElementById('storageLimitGb').value = storageMb > 0 ? String(Math.round(storageMb / 1024 * 100) / 100) : '';
    // 0.7.82: how long the files Mara made are kept (0 = always).
    var retention = String(settings.artifact_retention_days || '0');
    document.getElementById('artifactRetentionDays').value = ['0', '30', '90', '180', '365'].indexOf(retention) >= 0 ? retention : '0';
    document.getElementById('maintenanceMessage').value = settings.maintenance_message || '';
    document.getElementById('toolWebEnabled').checked = boolSetting(settings.tool_web_enabled);
    document.getElementById('toolBrowseEnabled').checked = boolSetting(settings.tool_browse_enabled);
    document.getElementById('toolPythonEnabled').checked = boolSetting(settings.tool_python_enabled);
    document.getElementById('toolImageEnabled').checked = settings.tool_image_enabled == null ? true : boolSetting(settings.tool_image_enabled);
  }

  // 0.8.11: the external adapter: what is missing, or ready; the key is never shown.
  // 0.8.15: external Cores instead of one Core name; the card saves itself (ADAPTER SPEICHERN).
  var EXTERNAL_MISSING = {
    base_url: 'Base-URL fehlt',
    base_url_invalid: 'Base-URL ungültig (HTTPS, oder http nur zu 127.0.0.1/localhost)',
    key: 'API-Schlüssel fehlt (im Feld API-SCHLÜSSEL einfügen)',
    key_unreadable: 'gespeicherter API-Schlüssel nicht mehr lesbar (die Serverkonfiguration hat sich geändert); bitte neu einfügen',
    models: 'noch kein externer Core angeboten (CORES VOM ANBIETER LADEN oder von Hand hinzufügen)'
  };
  var adminLevel = 4;
  // The card's state: the saved adapter, the Cores ticked in the card and the provider's list.
  var externalSaved = null;
  var externalModels = [];
  var providerModels = null;
  // 0.8.11: the key field: pasted by the Inhaber, kept sealed, never shown again.
  function showExternalKey(external) {
    var field = document.getElementById('externalKey');
    var hint = document.getElementById('externalKeyHint');
    var save = document.getElementById('externalKeySave');
    var remove = document.getElementById('externalKeyDelete');
    if (!field || !external) return;
    var server = external.key_source === 'server';
    var owner = adminLevel === 0;
    field.disabled = server || !owner;
    save.disabled = server || !owner;
    remove.hidden = !(owner && external.key_source === 'admin');
    field.placeholder = external.key_source === 'admin' ? 'Gespeichert. Zum Ersetzen neuen Schlüssel einfügen' : 'Schlüssel einfügen';
    hint.textContent = server
      ? 'Steht in der Serverkonfiguration (COREUI_EXTERNAL_API_KEY oder STU_EXTERNAL_API_KEY) und gilt vorrangig; hier nicht änderbar.'
      : (owner ? 'Einfach hier einfügen. Er wird verschlüsselt gespeichert und nie wieder angezeigt.'
        : 'Den Schlüssel setzt oder entfernt nur der Inhaber.')
        + (external.key_source === 'admin' ? ' Ein Schlüssel ist gespeichert.' : '');
  }
  var KEY_ERRORS = {
    external_key_invalid: 'Der Schlüssel muss 8 bis 400 Zeichen lang sein, ohne Leerzeichen.',
    external_key_in_server_config: 'Der Schlüssel steht in der Serverkonfiguration und gilt dort.',
    owner_only: 'Nur der Inhaber kann den Schlüssel setzen oder entfernen.'
  };
  function saveExternalKey() {
    var field = document.getElementById('externalKey');
    var value = field.value.trim();
    if (!value) { show('Externer Adapter: Bitte zuerst einen Schlüssel einfügen.', true); return; }
    post('external_api_key_save', { key: value }).then(function (data) {
      field.value = '';
      showExternal(data.external || null);
      show('API-Schlüssel verschlüsselt gespeichert.');
    }).catch(function (error) {
      show('Externer Adapter: ' + (KEY_ERRORS[error.message] || error.message), true);
    });
  }
  function deleteExternalKey() {
    if (!window.confirm('Den gespeicherten API-Schlüssel wirklich entfernen? Der externe Adapter ist dann aus, bis ein neuer eingefügt wird.')) return;
    post('external_api_key_delete', {}).then(function (data) {
      showExternal(data.external || null);
      show('API-Schlüssel entfernt.');
    }).catch(function (error) {
      show('Externer Adapter: ' + (KEY_ERRORS[error.message] || error.message), true);
    });
  }
  function missingText(keys) {
    return (keys || []).map(function (key) { return EXTERNAL_MISSING[key] || key; }).join(', ');
  }
  var externalContexts = {};
  function showExternal(external) {
    var status = document.getElementById('externalStatus');
    if (!status || !external) return;
    showExternalKey(external);
    // Unsaved changes in the card stay (for example while the key is saved).
    var keepForm = externalChanged();
    externalSaved = {
      enabled: external.enabled === true,
      label: String(external.label || 'OpenAI-kompatibel'),
      base_url: String(external.base_url || ''),
      models: Array.isArray(external.models) ? external.models.slice() : [],
      contexts: Object.keys(external.contexts || {}).reduce(function (out, name) {
        out[name] = String(external.contexts[name]); return out;
      }, {})
    };
    if (!keepForm) {
      document.getElementById('externalEnabled').checked = externalSaved.enabled;
      document.getElementById('externalLabel').value = externalSaved.label;
      document.getElementById('externalBaseUrl').value = externalSaved.base_url;
      externalModels = externalSaved.models.slice();
      externalContexts = Object.assign({}, externalSaved.contexts);
    }
    renderExternalModels();
    var owner = adminLevel === 0;
    ['externalEnabled', 'externalLabel', 'externalBaseUrl', 'externalModelName', 'externalModelAdd', 'externalSave'].forEach(function (id) {
      var node = document.getElementById(id);
      if (node) node.disabled = !owner;
    });
    var count = externalSaved.models.length;
    var cores = count === 1 ? '1 externen Core' : count + ' externen Cores';
    if (external.status === 'ready') {
      status.textContent = 'Bereit: ' + externalSaved.label + ' mit ' + cores
        + '. Sie stehen im Core-Menü des Chats unter EXTERNE CORES (der Inhaber sieht alle, andere Konten ihre Freigaben).';
    } else if (external.status === 'disabled') {
      status.textContent = (external.missing || []).length
        ? 'Aus. Alle Konten nutzen ihre lokalen Cores. Zum Einschalten fehlt noch: ' + missingText(external.missing) + '.'
        : 'Aus, aber eingerichtet (' + cores + '). Zum Nutzen den Schalter einschalten und ADAPTER SPEICHERN.';
    } else {
      status.textContent = 'Eingeschaltet, aber noch nicht vollständig: ' + missingText(external.missing)
        + '. Bis dahin bleibt jedes Konto lokal.';
    }
    if (!owner) status.textContent += ' Einrichten kann den Adapter nur der Inhaber.';
  }
  // The ticked Cores, then the rest of the provider's list (filtered); a ticked Core the provider
  // does not list is marked.
  function renderExternalModels() {
    var list = document.getElementById('externalModelList');
    var filter = document.getElementById('externalModelsFilter');
    if (!list) return;
    list.innerHTML = '';
    var needle = filter && !filter.hidden ? filter.value.trim().toLowerCase() : '';
    var names = externalModels.slice();
    (providerModels || []).forEach(function (name) { if (names.indexOf(name) < 0) names.push(name); });
    var owner = adminLevel === 0;
    names.forEach(function (name) {
      var ticked = externalModels.indexOf(name) >= 0;
      if (!ticked && needle && name.toLowerCase().indexOf(needle) < 0) return;
      var row = el('div', 'external-model-row');
      var label = el('label', 'model-access-choice external-model-choice');
      row.appendChild(label);
      var box = document.createElement('input');
      box.type = 'checkbox';
      box.value = name;
      box.checked = ticked;
      box.disabled = !owner;
      box.addEventListener('change', function () {
        var at = externalModels.indexOf(name);
        if (box.checked && at < 0) externalModels.push(name);
        if (!box.checked && at >= 0) externalModels.splice(at, 1);
        renderExternalModels();
      });
      label.appendChild(box);
      label.appendChild(written('span', '', name));
      if (ticked && providerModels && providerModels.length && providerModels.indexOf(name) < 0) {
        label.appendChild(el('span', 'external-model-note', 'nicht in der Liste des Anbieters'));
      }
      if (ticked) {
        var context = document.createElement('input');
        context.type = 'number'; context.min = '256'; context.max = '2147483647'; context.step = '1';
        context.inputMode = 'numeric'; context.placeholder = 'Kontext unbekannt'; context.disabled = !owner;
        context.value = externalContexts[name] == null ? '' : String(externalContexts[name]);
        context.setAttribute('aria-label', 'Kontextfenster für ' + name + ' (Betreiberangabe)');
        context.addEventListener('input', function () {
          if (context.value.trim() === '') delete externalContexts[name];
          else externalContexts[name] = context.value.trim();
        });
        var contextLabel = el('label', 'external-context-field');
        contextLabel.appendChild(el('span', '', 'Kontextfenster (Tokens, laut Anbieter)'));
        contextLabel.appendChild(context);
        row.appendChild(contextLabel);
      }
      list.appendChild(row);
    });
    externalModelsHint();
  }
  function externalModelsHint() {
    var hint = document.getElementById('externalModelsHint');
    if (!hint) return;
    var base = 'Welche Cores des Anbieters CoreAI anbietet (höchstens 50). Kontextfenster optional nach Anbieterangabe eintragen; leer bleibt unbekannt. ';
    hint.textContent = base + (providerModels
      ? externalModels.length + ' angeboten, ' + providerModels.length + ' beim Anbieter. Ändern wirkt nach ADAPTER SPEICHERN.'
      : (externalModels.length ? externalModels.length + ' angeboten. ' : '')
        + 'Mit Base-URL und Schlüssel lädt CORES VOM ANBIETER LADEN seine Liste.');
  }
  function externalForm() {
    return {
      enabled: document.getElementById('externalEnabled').checked,
      label: document.getElementById('externalLabel').value.trim() || 'OpenAI-kompatibel',
      base_url: document.getElementById('externalBaseUrl').value.trim().replace(/\/+$/, ''),
      models: externalModels.slice(),
      contexts: Object.keys(externalContexts).reduce(function (out, name) {
        if (externalModels.indexOf(name) >= 0) out[name] = externalContexts[name];
        return out;
      }, {})
    };
  }
  function externalChanged() {
    if (!externalSaved || adminLevel !== 0) return false;
    var form = externalForm();
    return form.enabled !== externalSaved.enabled || form.label !== externalSaved.label
      || form.base_url !== externalSaved.base_url.replace(/\/+$/, '') || JSON.stringify(form.models) !== JSON.stringify(externalSaved.models)
      || JSON.stringify(form.contexts) !== JSON.stringify(externalSaved.contexts);
  }
  var EXTERNAL_SAVE_ERRORS = {
    external_url_requires_https: 'Die Base-URL braucht HTTPS (http nur zu 127.0.0.1 oder localhost).',
    external_context_invalid: 'Das Kontextfenster braucht eine ganze Tokenzahl von 256 bis 2147483647. Leer bedeutet unbekannt.',
    external_model_invalid: 'Ein Core-Name darf nur Buchstaben, Ziffern und ._:/@+- enthalten (höchstens 153 Zeichen).',
    external_models_too_many: 'Höchstens 50 externe Cores.',
    owner_only: 'Einrichten kann den Adapter nur der Inhaber.'
  };
  // ADAPTER SPEICHERN; loading the list and the check save unsaved changes first, so they work
  // with what is in the card.
  function saveExternal(quiet) {
    var form = externalForm();
    return post('external_api_save', form).then(function (data) {
      showExternal(data.external || null);
      if (!quiet) show('Externer Adapter gespeichert.');
      return true;
    }).catch(function (error) {
      show('Externer Adapter: ' + (EXTERNAL_SAVE_ERRORS[error.message] || error.message), true);
      return false;
    });
  }
  function saveIfChanged() {
    return externalChanged() ? saveExternal(true) : Promise.resolve(true);
  }
  var EXTERNAL_LIST = {
    not_ready: 'Für die Liste fehlt noch: ',
    unreachable: 'Der Anbieter ist nicht erreichbar (Adresse, DNS oder Netz).',
    key_refused: 'Der Anbieter lehnt den Schlüssel ab.',
    rate_limited: 'Der Anbieter bremst gerade (zu viele Anfragen oder kein Guthaben).',
    http_error: 'Der Anbieter antwortet mit einem Fehler.',
    no_model_list: 'Der Anbieter zeigt keine Liste. Cores bitte von Hand hinzufügen.'
  };
  function providerText(t) {
    var text = EXTERNAL_LIST[t.reason] || ('Ergebnis: ' + (t.reason || 'unbekannt'));
    if (t.reason === 'not_ready') text += missingText(t.missing) + '.';
    if (t.http_code && t.reason !== 'not_ready') text += ' (HTTP ' + t.http_code + (t.elapsed_ms ? ', ' + t.elapsed_ms + ' ms' : '') + ')';
    if (t.message) text += ' Anbieter: ' + t.message;
    return text;
  }
  function loadExternalModels() {
    var button = document.getElementById('externalModelsLoad');
    var out = document.getElementById('externalTestResult');
    button.disabled = true;
    out.hidden = false;
    out.classList.remove('is-error');
    out.textContent = 'Lade die Cores des Anbieters …';
    return saveIfChanged().then(function (saved) {
      if (!saved) { out.hidden = true; return null; }
      return post('external_api_models', {}).then(function (data) {
        var list = data.list || {};
        if (list.ok && list.reason === 'listed') {
          providerModels = Array.isArray(list.ids) ? list.ids : [];
          var filter = document.getElementById('externalModelsFilter');
          if (filter) filter.hidden = providerModels.length < 8;
          renderExternalModels();
          out.textContent = providerModels.length + ' Cores beim Anbieter. Anhaken, was CoreAI anbieten soll, dann ADAPTER SPEICHERN.';
        } else {
          out.textContent = providerText(list);
          out.classList.toggle('is-error', !list.ok);
        }
      });
    }).catch(function (error) {
      out.textContent = 'Liste nicht geladen: ' + error.message;
      out.classList.add('is-error');
    }).then(function () { button.disabled = false; });
  }
  function addExternalModel() {
    var field = document.getElementById('externalModelName');
    var name = field.value.trim();
    if (!/^[A-Za-z0-9._:\/@+-]{1,153}$/.test(name)) {
      show('Externer Adapter: ' + EXTERNAL_SAVE_ERRORS.external_model_invalid, true);
      return;
    }
    if (externalModels.indexOf(name) < 0) externalModels.push(name);
    field.value = '';
    renderExternalModels();
  }
  var EXTERNAL_TEST = {
    connected: 'Verbindung steht. Noch kein externer Core angeboten.',
    models_listed: 'Verbindung steht; alle angebotenen Cores stehen in der Liste des Anbieters.',
    models_not_listed: 'Verbindung steht, aber diese angebotenen Cores stehen nicht in der Liste des Anbieters: ',
    no_model_list: 'Verbindung steht; der Anbieter zeigt keine Liste, die Cores werden beim ersten Chat geprüft.'
  };
  function testExternal() {
    var button = document.getElementById('externalTest');
    var out = document.getElementById('externalTestResult');
    button.disabled = true;
    out.hidden = false;
    out.classList.remove('is-error');
    out.textContent = 'Prüfe die Verbindung …';
    return saveIfChanged().then(function (saved) {
      if (!saved) { out.hidden = true; return null; }
      return post('external_api_test', {}).then(function (data) {
        var t = data.test || {};
        showExternal(data.external || null);
        var text = EXTERNAL_TEST[t.reason] ? EXTERNAL_TEST[t.reason] : providerText(t);
        if (t.reason === 'models_not_listed') text += (t.models_not_listed || []).join(', ') + '. Bitte die Namen prüfen.';
        if (t.reason === 'connected' && t.models_count) text = 'Verbindung steht; der Anbieter listet ' + t.models_count + ' Cores. Noch kein externer Core angeboten.';
        if (EXTERNAL_TEST[t.reason] && t.http_code) text += ' (HTTP ' + t.http_code + (t.elapsed_ms ? ', ' + t.elapsed_ms + ' ms' : '') + ')';
        if (t.ok && !t.enabled) text += ' Der Adapter ist noch aus: zum Nutzen den Schalter einschalten und ADAPTER SPEICHERN.';
        out.textContent = text;
        out.classList.toggle('is-error', !t.ok);
      });
    }).catch(function (error) {
      out.textContent = 'Prüfung fehlgeschlagen: ' + error.message;
      out.classList.add('is-error');
    }).then(function () { button.disabled = false; });
  }

  function saveRuntime() {
    var settings = {
      registration_enabled: document.getElementById('registrationEnabled').checked ? '1' : '0',
      guest_enabled: document.getElementById('guestEnabled').checked ? '1' : '0',
      guest_retention_days: document.getElementById('guestRetentionDays').value,
      guest_message_limit: document.getElementById('guestMessageLimit').value,
      guest_network_guests: document.getElementById('guestNetworkGuests').value,
      guest_daily_messages: document.getElementById('guestDailyMessages').value,
      guest_tool_web_enabled: document.getElementById('guestToolWebEnabled').checked ? '1' : '0',
      guest_tool_browse_enabled: document.getElementById('guestToolBrowseEnabled').checked ? '1' : '0',
      guest_tool_python_enabled: document.getElementById('guestToolPythonEnabled').checked ? '1' : '0',
      guest_tool_image_enabled: document.getElementById('guestToolImageEnabled').checked ? '1' : '0',
      guest_image_daily_limit: document.getElementById('guestImageDailyLimit').value,
      captcha_enabled: document.getElementById('captchaEnabled').checked ? '1' : '0',
      maintenance_enabled: document.getElementById('maintenanceEnabled').checked ? '1' : '0',
      memory_default_enabled: document.getElementById('memoryDefaultEnabled').checked ? '1' : '0',
      user_system_prompt_max_chars: document.getElementById('promptLimit').value,
      storage_limit_mb: gbToMb(document.getElementById('storageLimitGb').value),
      artifact_retention_days: document.getElementById('artifactRetentionDays').value,
      tool_web_enabled: document.getElementById('toolWebEnabled').checked ? '1' : '0',
      tool_browse_enabled: document.getElementById('toolBrowseEnabled').checked ? '1' : '0',
      tool_python_enabled: document.getElementById('toolPythonEnabled').checked ? '1' : '0',
      tool_image_enabled: document.getElementById('toolImageEnabled').checked ? '1' : '0',
      maintenance_message: document.getElementById('maintenanceMessage').value
    };
    // 0.8.15: the external adapter has its own button (ADAPTER SPEICHERN).
    post('settings_save', { settings: settings }).then(function (data) {
      runtimeState = data.settings || settings;
      fillRuntime(runtimeState);
      show('Runtime-Einstellungen gespeichert.');
    }).catch(function (error) {
      show('Runtime: ' + error.message, true);
    });
  }

  function loadLogs() {
    return api('logs', null, 'limit=1000').then(function (data) {
      var out = document.getElementById('logOutput');
      var lines = (data.lines || []).join('\n');
      // 0.8.92: the log lines stay as the server wrote them; only CoreAI's own note in their place is translated.
      if (lines) out.removeAttribute('data-ui-status'); else out.setAttribute('data-ui-status', '');
      out.textContent = lines || 'KEINE PROTOKOLLZEILEN';
      out.scrollTop = out.scrollHeight;
    }).catch(function (error) { show('Protokoll: ' + error.message, true); });
  }

  function clearLogs() {
    if (!window.confirm('Das CoreAI: TCI Interface-Fehlerprotokoll wirklich leeren?')) return;
    post('logs_clear', {}).then(function (data) {
      show('Protokoll geleert: ' + data.removed + ' sichtbare Zeilen.');
      loadLogs();
    }).catch(function (error) { show('Protokoll: ' + error.message, true); });
  }

  function fillAuditRetention(state) {
    var card = document.getElementById('auditRetentionCard');
    card.hidden = actorLevel !== 0;
    if (card.hidden) return;
    var days = document.getElementById('auditRetentionDays');
    days.value = state && state.configured ? String(state.days) : '';
    document.getElementById('auditRetentionState').textContent = state && state.configured
      ? (state.days === 0 ? 'Keine automatische Kürzung gewählt.' : 'Die gespeicherte Frist ist aktiv.')
      : 'Noch keine Frist gewählt. Empfehlung: 90 Tage.';
    document.getElementById('saveAuditRetention').disabled = !days.value;
  }

  function saveAuditRetention() {
    var days = document.getElementById('auditRetentionDays').value;
    if (actorLevel !== 0 || !days) return;
    if (!window.confirm(days === '0'
      ? 'Automatische Kürzung des Admin-Protokolls ausschalten?'
      : 'Diese Frist entfernt auch bereits vorhandene ältere Admin-Einträge unwiderruflich. Frist anwenden?')) return;
    var button = document.getElementById('saveAuditRetention');button.disabled = true;
    post('audit_retention_save', {days:days,confirm:'apply'}).then(function (data) {
      fillAuditRetention(data.retention);
      show('Aufbewahrungsfrist gespeichert. Backups bleiben davon unberührt.');
    }).catch(function () {
      show('Die Aufbewahrungsfrist konnte nicht gespeichert werden.', true);
    }).finally(function () { button.disabled = !document.getElementById('auditRetentionDays').value; });
  }

  // 0.9.8 (#453): leftovers of deleted accounts. Counts only; the owner removes them after a confirmation.
  function fillAccountOrphans(report) {
    var state = document.getElementById('accountOrphansState');
    var clean = document.getElementById('cleanAccountOrphans');
    if (!report) { state.textContent = 'Noch nicht geprüft.'; clean.disabled = true; return; }
    var found = Number(report.accounts) || 0;
    state.textContent = found === 0
      ? 'Keine Reste gelöschter Konten gefunden.'
      : 'Reste von ' + found + ' gelöschten Konten: ' + (Number(report.rows) || 0) + ' Datenbankzeilen in '
        + (Number(report.tables) || 0) + ' Tabellen, ' + (Number(report.audit_entries) || 0) + ' Protokolleinträge mit Namen, '
        + (Number(report.folders) || 0) + ' Ordner.';
    clean.disabled = found === 0;
  }

  function checkAccountOrphans() {
    if (actorLevel !== 0) return Promise.resolve(null);
    var button = document.getElementById('checkAccountOrphans');
    button.disabled = true;
    return api('account_orphans').then(function (data) {
      fillAccountOrphans(data.report);
    }).catch(function () {
      fillAccountOrphans(null);
      show('Die Prüfung auf Reste gelöschter Konten ist fehlgeschlagen.', true);
    }).finally(function () { button.disabled = false; });
  }

  function cleanAccountOrphans() {
    if (actorLevel !== 0) return;
    if (!window.confirm('Die gefundenen Reste gelöschter Konten werden unwiderruflich entfernt, Dateien über die Dateilöschung. Jetzt bereinigen?')) return;
    var clean = document.getElementById('cleanAccountOrphans');
    var check = document.getElementById('checkAccountOrphans');
    clean.disabled = true; check.disabled = true;
    var total = { cleaned: 0, skipped: 0, failed: 0 };
    var rounds = 0;
    function step(after) {
      return post('account_orphans_clean', { confirm: 'clean', after: after }).then(function (data) {
        var r = data.result || {};
        total.cleaned += Number(r.cleaned) || 0; total.skipped += Number(r.skipped) || 0; total.failed += Number(r.failed) || 0;
        rounds++;
        if (!r.done && rounds < 1000 && /^[0-9]+$/.test(String(r.next || ''))) return step(String(r.next));
        return null;
      });
    }
    step('0').then(function () {
      show('Bereinigt: ' + total.cleaned + ' Konten. Übersprungen: ' + total.skipped + '. Fehlgeschlagen: ' + total.failed + '.', total.failed > 0);
    }).catch(function (error) {
      show(error && error.message === 'account_file_erasure_migration_required'
        ? 'Die Dateilöschung ist noch nicht eingerichtet. Bitte zuerst CoreAI aktualisieren.'
        : 'Die Bereinigung ist fehlgeschlagen. Bitte versuche es erneut.', true);
    }).finally(function () {
      check.disabled = false;
      checkAccountOrphans();
    });
  }

  // 0.9.9 (#453): deleted accounts that came back with a restored backup. Counts only; the owner deletes them again.
  function fillErasureLedger(report, error) {
    var state = document.getElementById('erasureLedgerState');
    var held = document.getElementById('erasureLedgerHeld');
    var again = document.getElementById('redeleteErasureLedger');
    again.disabled = true;
    held.textContent = '';
    if (!report) {
      state.textContent = error ? (LEDGER_ERRORS[error] || 'Die Prüfung auf zurückgekehrte Konten ist fehlgeschlagen.') : 'Noch nicht geprüft.';
      return;
    }
    var back = Number(report.returned) || 0;
    state.textContent = back === 0 ? 'Keine gelöschten Konten zurückgekehrt.' : 'Zurückgekehrte gelöschte Konten: ' + back + '.';
    held.textContent = 'Vorgemerkte Löschungen: ' + (Number(report.held) || 0) + '. ' + (report.backups_known
      ? 'Backups des Updaters: ' + (Number(report.backups) || 0) + '.'
      : 'Die Backup-Liste des Updaters fehlt; alle Einträge bleiben erhalten.');
    again.disabled = back === 0;
  }

  function checkErasureLedger() {
    if (actorLevel !== 0) return Promise.resolve(null);
    var button = document.getElementById('checkErasureLedger');
    button.disabled = true;
    return api('erasure_ledger').then(function (data) {
      fillErasureLedger(data.report, '');
    }).catch(function (error) {
      fillErasureLedger(null, (error && error.message) || 'failed');
    }).finally(function () { button.disabled = false; });
  }

  function redeleteErasureLedger() {
    if (actorLevel !== 0) return;
    if (!window.confirm('Die zurückgekehrten Konten werden mit allen Inhalten erneut unwiderruflich gelöscht, Dateien über die Dateilöschung. Jetzt löschen?')) return;
    var again = document.getElementById('redeleteErasureLedger');
    var check = document.getElementById('checkErasureLedger');
    again.disabled = true; check.disabled = true;
    var total = { deleted: 0, skipped: 0, failed: 0 };
    var rounds = 0;
    function step(after) {
      return post('erasure_ledger_redelete', { confirm: 'delete', after: after }).then(function (data) {
        var r = data.result || {};
        total.deleted += Number(r.deleted) || 0; total.skipped += Number(r.skipped) || 0; total.failed += Number(r.failed) || 0;
        rounds++;
        if (!r.done && rounds < 1000 && /^[0-9]+$/.test(String(r.next || ''))) return step(String(r.next));
        return null;
      });
    }
    step('0').then(function () {
      show('Erneut gelöscht: ' + total.deleted + ' Konten. Übersprungen: ' + total.skipped + '. Fehlgeschlagen: ' + total.failed + '.', total.failed > 0);
    }).catch(function (error) {
      show(LEDGER_ERRORS[error && error.message] || 'Das erneute Löschen ist fehlgeschlagen. Bitte versuche es erneut.', true);
    }).finally(function () {
      check.disabled = false;
      checkErasureLedger();
    });
  }

  function loadAudit() {
    return api('audit', null, 'limit=200').then(function (data) {
      fillAuditRetention(data.retention);
      document.getElementById('accountOrphansCard').hidden = actorLevel !== 0;
      document.getElementById('erasureLedgerCard').hidden = actorLevel !== 0;
      var list = document.getElementById('auditRows');
      list.innerHTML = '';
      (data.items || []).forEach(function (item) {
        var row = el('article', 'audit-item');
        var body = el('div');
        body.appendChild(written('p', '', item.action_name + (item.target_type ? (' // ' + item.target_type + ':' + item.target_id) : '')));
        body.appendChild(written('small', '', (item.actor || ('UID ' + item.actor_user_id)) + ' // ' + item.created_at));
        row.appendChild(body);
        list.appendChild(row);
      });
    }).catch(function (error) { show('Audit: ' + error.message, true); });
  }

  function bind() {
    document.getElementById('saveOwnerAppearance').addEventListener('click', saveOwnerAppearance);
    document.getElementById('ownerLoginLayout').addEventListener('change', previewOwnerAppearance);
    document.getElementById('ownerWelcomeGreeting').addEventListener('input', previewOwnerAppearance);
    document.getElementById('resetOwnerGreeting').addEventListener('click', function () {
      document.getElementById('ownerWelcomeGreeting').value = ''; previewOwnerAppearance();
    });
    document.getElementById('systemNoticePublish').addEventListener('click', publishNotice);
    document.getElementById('systemNoticeDisable').addEventListener('click', disableNotice);
    document.getElementById('revokeAllLogins').addEventListener('click', revokeLogins);
    document.getElementById('systemNoticeText').addEventListener('input', previewNotice);
    setInterval(renderNoticeStatus, 1000);
    window.addEventListener('coreui:notice', function (event) { noticeResponse(event.detail, false); });
    document.getElementById('refreshOverview').addEventListener('click', loadOverview);
    document.getElementById('reloadUsers').addEventListener('click', loadUsers);
    document.getElementById('searchUsers').addEventListener('click', loadUsers);
    document.getElementById('adminUserForm').addEventListener('submit', createUser);
    document.getElementById('reloadAdminMemories').addEventListener('click', loadMemories);
    document.getElementById('searchAdminMemories').addEventListener('click', loadMemories);
    document.getElementById('adminMemoryForm').addEventListener('submit', saveMemory);
    document.getElementById('resetAdminMemory').addEventListener('click', resetMemoryForm);
    document.getElementById('reloadLore').addEventListener('click', function () { loadLore(false); });
    document.getElementById('searchLore').addEventListener('click', function () { loadLore(true); });
    document.getElementById('saveRuntime').addEventListener('click', saveRuntime);
    document.getElementById('externalTest').addEventListener('click', testExternal);
    document.getElementById('externalBaseUrl').addEventListener('change', function () {
      if (externalSaved && this.value.trim().replace(/\/+$/, '') !== externalSaved.base_url.replace(/\/+$/, '')) {
        externalContexts = {}; renderExternalModels();
      }
    });
    document.getElementById('externalSave').addEventListener('click', function () { saveExternal(false); });
    document.getElementById('externalModelsLoad').addEventListener('click', loadExternalModels);
    document.getElementById('externalModelAdd').addEventListener('click', addExternalModel);
    document.getElementById('externalModelName').addEventListener('keydown', function (event) {
      if (event.key === 'Enter') { event.preventDefault(); addExternalModel(); }
    });
    document.getElementById('externalModelsFilter').addEventListener('input', renderExternalModels);
    document.getElementById('externalKeySave').addEventListener('click', saveExternalKey);
    document.getElementById('externalKeyDelete').addEventListener('click', deleteExternalKey);
    document.getElementById('saveRuntimeAccess').addEventListener('click', saveRuntime);
    document.getElementById('reloadLogs').addEventListener('click', loadLogs);
    document.getElementById('clearLogs').addEventListener('click', clearLogs);
    document.getElementById('reloadAudit').addEventListener('click', loadAudit);
    document.getElementById('saveAuditRetention').addEventListener('click', saveAuditRetention);
    document.getElementById('checkAccountOrphans').addEventListener('click', checkAccountOrphans);
    document.getElementById('cleanAccountOrphans').addEventListener('click', cleanAccountOrphans);
    document.getElementById('checkErasureLedger').addEventListener('click', checkErasureLedger);
    document.getElementById('redeleteErasureLedger').addEventListener('click', redeleteErasureLedger);
    document.getElementById('auditRetentionDays').addEventListener('change', function () {
      document.getElementById('saveAuditRetention').disabled = !this.value;
    });
  }

  if (!navGroup) return;
  document.addEventListener('coreai:view', onView);
  fetch(rootUrl('api/auth.php?action=me'), { credentials: 'include', cache: 'no-store' })
    .then(function (response) { return response.json(); })
    .then(function (data) {
      // Never reveal the administration before the server confirms the role.
      if (!data.ok) {
        hideAdmin('Anmeldung erforderlich.');
        location.replace(rootUrl('login.html'));
        return null;
      }
      if (data.is_guest || Number(data.permission_level) > 1) {
        hideAdmin('Für dieses Konto ist die Verwaltung nicht freigegeben.');
        return null;
      }
      csrfToken = data.csrf_token || '';
      actorLevel = Number(data.permission_level);
      actorId = Number(data.user_id) || 0;
      window.CoreUIAdminLegal.init({api:api,post:post,show:show,role:actorLevel});
      var adminOption = document.querySelector('#newUserLevel option[value="1"]');
      if (adminOption && actorLevel > 0) adminOption.disabled = true;
      if (identity) {
        identity.textContent = '';
        identity.appendChild(data.username ? written('span', '', data.username) : el('span', '', 'ADMIN'));
        identity.appendChild(document.createTextNode(' // '));
        identity.appendChild(el('span', '', roleName(data.permission_level, false)));
      }
      bind();
      ready = true;
      // Showing the group opens an admin tab the address asked for; that tab loads its data itself.
      return loadOverview().then(showAdmin);
    })
    .catch(function (error) {
      hideAdmin('Verwaltung derzeit nicht erreichbar.');
      show('Admin-Initialisierung: ' + error.message, true);
    });
})();
