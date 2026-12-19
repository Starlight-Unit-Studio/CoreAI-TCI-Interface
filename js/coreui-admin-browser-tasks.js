/* CoreAI: TCI Interface 0.9.17: Admin Core > Betrieb > Browser-Aufgaben.
   How long Mara waits for the person when a page asks for a sign-in, a code or a check during
   Recherche or Im Browser erledigen, saved by the Inhaber (api/browser_task_settings.php). The
   browser worker reads them at the start of every browser task. A value set in
   api/config.local.php wins: its field is locked and never sent.
   Admins never see the card; the server answers them owner_only anyway. */
(function () {
  'use strict';

  var apiRoot = window.EMBER_COREUI && window.EMBER_COREUI.apiUrl
    ? window.EMBER_COREUI.apiUrl : new URL('../api/', document.baseURI).href;
  var ADMIN_API = new URL('admin.php', apiRoot).href;

  var card = document.getElementById('browserTaskCard');
  if (!card) return;
  var form = document.getElementById('browserTaskForm');
  var status = document.getElementById('browserTaskStatus');
  var save = document.getElementById('browserTaskSave');
  var reset = document.getElementById('browserTaskReset');
  var hintEl = document.getElementById('browserTaskHint');
  var inputs = Array.prototype.slice.call(form.querySelectorAll('[data-setting]'));

  var ERRORS = {
    browser_task_invalid: 'Bitte die markierten Felder prüfen.',
    browser_task_failed: 'Das hat nicht geklappt. Details stehen im Fehlerprotokoll.',
    owner_only: 'Nur der Inhaber kann die Browser-Aufgaben einstellen.',
    csrf_failed: 'Die Sitzung ist abgelaufen. Bitte die Seite neu laden.'
  };
  var FIELD_ERRORS = {
    range: 'Liegt außerhalb des erlaubten Bereichs.',
    invalid: 'Ungültiger Wert.',
    unknown: 'Ungültiger Wert.'
  };
  var LOCKED = 'Festgelegt in api/config.local.php; ändern nur dort.';

  var state = null;
  var csrf = '';
  var loaded = false;
  var loading = false;
  var busy = false;

  function request(action, body) {
    var opts = { credentials: 'include', cache: 'no-store', headers: { 'Accept': 'application/json' } };
    if (body) {
      opts.method = 'POST';
      opts.headers['Content-Type'] = 'application/json';
      opts.headers['X-CoreUI-CSRF'] = csrf;
      opts.body = JSON.stringify(body);
    }
    return fetch(ADMIN_API + '?action=' + action, opts).then(function (response) {
      return response.json().catch(function () { return {}; }).then(function (data) {
        if (data && data.csrf_token) csrf = data.csrf_token;
        if (!response.ok || !data.ok) {
          var err = new Error(ERRORS[data.error] || ('Fehler: ' + (data.error || ('HTTP ' + response.status))));
          err.status = response.status;
          err.data = data;
          throw err;
        }
        return data;
      });
    });
  }

  function hint(text, kind) {
    hintEl.textContent = text || '';
    if (kind) hintEl.setAttribute('data-state', kind); else hintEl.removeAttribute('data-state');
  }

  function when(iso) {
    var d = iso ? new Date(iso) : null;
    if (!d || isNaN(d.getTime())) return '';
    return d.toLocaleDateString('de-DE', { day: '2-digit', month: '2-digit', year: 'numeric' }) + ', '
      + d.toLocaleTimeString('de-DE', { hour: '2-digit', minute: '2-digit' }) + ' Uhr';
  }

  /* One note under a field (the lock or an error), made once; styled like the Deep Research card. */
  function note(input, kind, text) {
    var label = input.closest('label') || input.parentNode;
    var el = label.querySelector('.deep-research-' + kind);
    if (!text) {
      if (el) el.remove();
      return;
    }
    if (!el) {
      el = document.createElement('small');
      el.className = 'deep-research-' + kind;
      label.appendChild(el);
    }
    el.textContent = text;
  }

  function clearErrors() {
    inputs.forEach(function (input) {
      input.removeAttribute('aria-invalid');
      note(input, 'error', '');
    });
  }

  function savedCount() {
    return state ? Object.keys(state.fields).filter(function (k) { return state.fields[k].source === 'saved'; }).length : 0;
  }

  function render(data) {
    state = data.browser_tasks || state;
    if (!state || !state.fields) return;
    card.hidden = false;
    clearErrors();
    var locked = 0;
    inputs.forEach(function (input) {
      var field = state.fields[input.getAttribute('data-setting')];
      if (!field) return;
      if (field.locked) locked++;
      input.value = String(field.value === null || field.value === undefined ? '' : field.value);
      input.min = String(field.min);
      input.max = String(field.max);
      input.placeholder = String(field.default);
      input.disabled = !!field.locked;
      note(input, 'lock', field.locked ? LOCKED : '');
    });
    var saved = savedCount();
    var parts = [];
    if (!saved && !locked) parts.push('Alle Werte sind Standardwerte.');
    if (saved) parts.push(state.updated_at ? 'Eigene Werte gespeichert am ' + when(state.updated_at) + '.' : 'Eigene Werte gespeichert.');
    if (locked) parts.push('Werte aus api/config.local.php sind gesperrt.');
    status.textContent = parts.join(' ');
    status.setAttribute('data-state', 'ready');
    reset.disabled = !saved;
  }

  /* What the form holds, for the settings the card may change. A number outside its bounds is
     marked here already; the server checks everything again. */
  function collect() {
    var values = {};
    var errors = {};
    inputs.forEach(function (input) {
      var key = input.getAttribute('data-setting');
      var field = state && state.fields[key];
      if (!field || field.locked) return;
      var raw = String(input.value || '').trim();
      if (!/^\d{1,9}$/.test(raw)) { errors[key] = 'invalid'; return; }
      var n = Number(raw);
      if (n < field.min || n > field.max) { errors[key] = 'range'; return; }
      values[key] = n;
    });
    return { values: values, errors: errors };
  }

  function showErrors(fields) {
    var first = null;
    Object.keys(fields || {}).forEach(function (key) {
      var input = form.querySelector('[data-setting="' + key + '"]');
      if (!input) return;
      input.setAttribute('aria-invalid', 'true');
      note(input, 'error', FIELD_ERRORS[fields[key]] || FIELD_ERRORS.invalid);
      if (!first) first = input;
    });
    if (first && typeof first.focus === 'function' && !first.disabled) first.focus();
  }

  function run(button, action, body, pending, doneText) {
    if (busy) return;
    busy = true;
    button.disabled = true;
    hint(pending);
    request(action, body).then(function (data) {
      render(data);
      hint(doneText, 'ok');
    }).catch(function (error) {
      clearErrors();
      if (error.data && error.data.fields) showErrors(error.data.fields);
      hint(error.message, 'error');
    }).then(function () {
      busy = false;
      button.disabled = false;
      if (button === reset && state) reset.disabled = !savedCount();
    });
  }

  function load() {
    if (loading) return;
    loading = true;
    request('browser_task_settings').then(function (data) {
      loaded = true;
      render(data);
    }).catch(function (error) {
      if (error.status === 403 || error.status === 401) { card.hidden = true; loaded = true; return; }
      card.hidden = false;
      status.textContent = 'Browser-Aufgaben: ' + error.message;
      status.setAttribute('data-state', 'warn');
    }).then(function () { loading = false; });
  }

  form.addEventListener('submit', function (event) {
    event.preventDefault();
    if (!state) return;
    clearErrors();
    var c = collect();
    if (Object.keys(c.errors).length) {
      showErrors(c.errors);
      hint(ERRORS.browser_task_invalid, 'error');
      return;
    }
    run(save, 'browser_task_save', { values: c.values }, 'Wird gespeichert …', 'Gespeichert. Jeder Auftrag, der jetzt startet, nutzt diese Werte.');
  });
  reset.addEventListener('click', function () {
    if (!window.confirm('Beide Wartezeiten auf den Standard zurücksetzen? Werte aus api/config.local.php bleiben.')) return;
    run(reset, 'browser_task_reset', {}, 'Wird zurückgesetzt …', 'Auf den Standard zurückgesetzt.');
  });

  document.addEventListener('coreai:view', function (event) {
    var view = event && event.detail ? event.detail.view : '';
    if (view === 'admin-betrieb' && !loaded) load();
  });
  var tabs = window.CoreAISettingsTabs && window.CoreAISettingsTabs.instance;
  if (tabs && typeof tabs.current === 'function' && tabs.current() === 'admin-betrieb') load();
})();
