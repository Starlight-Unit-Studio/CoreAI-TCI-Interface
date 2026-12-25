/* CoreAI: TCI Interface 0.9.15: Admin Core > Betrieb > Deep Research.
   The limits, the role Cores and the MCP search of Deep Research, saved by the Inhaber
   (api/deep_research_settings.php). The browser worker reads them at the start of every run.
   A value set in api/config.local.php wins: its field is locked and never sent. A role Core can
   only be one installed in this server's Ollama (never a cloud Core or an external Core).
   Admins never see the card; the server answers them owner_only anyway. */
(function () {
  'use strict';

  var apiRoot = window.EMBER_COREUI && window.EMBER_COREUI.apiUrl
    ? window.EMBER_COREUI.apiUrl : new URL('../api/', document.baseURI).href;
  var ADMIN_API = new URL('admin.php', apiRoot).href;

  var card = document.getElementById('deepResearchCard');
  if (!card) return;
  var form = document.getElementById('deepResearchForm');
  var status = document.getElementById('deepResearchStatus');
  var save = document.getElementById('deepResearchSave');
  var reset = document.getElementById('deepResearchReset');
  var hintEl = document.getElementById('deepResearchHint');
  var inputs = Array.prototype.slice.call(form.querySelectorAll('[data-setting]'));

  var ERRORS = {
    deep_research_invalid: 'Bitte die markierten Felder prüfen.',
    deep_research_failed: 'Das hat nicht geklappt. Details stehen im Fehlerprotokoll.',
    owner_only: 'Nur der Inhaber kann Deep Research einstellen.',
    csrf_failed: 'Die Sitzung ist abgelaufen. Bitte die Seite neu laden.'
  };
  var FIELD_ERRORS = {
    range: 'Liegt außerhalb des erlaubten Bereichs.',
    invalid: 'Ungültiger Wert.',
    unknown: 'Ungültiger Wert.',
    not_local: 'Nur ein Core, der in Ollama auf diesem Server installiert ist; kein Cloud-Core und kein externer Core.',
    not_installed: 'Dieser Core ist in Ollama nicht installiert.',
    cores_unavailable: 'Ollama ist gerade nicht erreichbar; eine neue Wahl geht erst wieder, wenn die installierten Cores geladen werden können.',
    https: 'Bitte eine https://-Adresse mit Servernamen eingeben.',
    private: 'Diese Adresse liegt im Netz dieser Installation; der Worker lehnt sie ab, solange STU_EMBER_BROWSE_ALLOW_PRIVATE aus ist.',
    tool: 'Nur ein lesendes Werkzeug: ein Teil des Namens (getrennt mit _ oder -) ist search, find, list, get, read, fetch, query, lookup oder retrieve, und keiner ist ein schreibendes Wort wie delete, create, update oder send.',
    field: 'Bitte einen der angebotenen Feldnamen wählen.',
    required: 'Für die MCP-Suche nötig.'
  };
  var LOCKED = 'Festgelegt in api/config.local.php; ändern nur dort.';
  var IGNORED = 'Diesen Core übergeht der Worker (Cloud-Core, extern: oder ungültiger Name); es antwortet der Core des Laufs.';
  var MISSING = 'In Ollama nicht installiert; bis dahin antwortet der Core des Laufs.';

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
          err.code = data.error || '';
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

  /* One note under a field (the lock, an ignored or missing Core, an error), made once. */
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

  function option(select, value, text) {
    var o = document.createElement('option');
    o.value = value;
    o.textContent = text;
    select.appendChild(o);
  }

  /* The role Core lists: the run's own Core, every local Core Ollama lists, and a saved or locked
     name Ollama does not list (marked, so it is never mistaken for an installed one). */
  function fillCores(select, field, cores) {
    var value = String(field.value || '');
    while (select.options.length > 1) select.remove(1);
    (cores || []).forEach(function (name) { option(select, name, name); });
    if (value && (cores || []).indexOf(value) < 0) {
      option(select, value, value + (field.ignored ? ' (übergangen)' : (cores ? ' (nicht installiert)' : '')));
    }
    select.value = value;
  }

  function fillChoice(select, field) {
    var value = String(field.value || '');
    var known = Array.prototype.some.call(select.options, function (o) { return o.value === value; });
    if (value && !known) option(select, value, value);
    select.value = value;
  }

  function render(data) {
    state = data.deep_research || state;
    if (!state) return;
    card.hidden = false;
    clearErrors();
    var saved = 0;
    var locked = 0;
    inputs.forEach(function (input) {
      var key = input.getAttribute('data-setting');
      var field = state.fields[key];
      if (!field) return;
      if (field.source === 'saved') saved++;
      if (field.locked) locked++;
      if (field.type === 'bool') input.checked = !!field.value;
      else if (field.type === 'core') fillCores(input, field, state.cores);
      else if (field.type === 'field') fillChoice(input, field);
      else input.value = String(field.value === null || field.value === undefined ? '' : field.value);
      if (field.type === 'int') {
        input.min = String(field.min);
        input.max = String(field.max);
        input.placeholder = String(field.default);
      }
      input.disabled = !!field.locked;
      note(input, 'lock', field.locked ? LOCKED : '');
      var why = '';
      if (field.type === 'core' && field.value) {
        if (field.ignored) why = IGNORED;
        else if (state.cores && state.cores.indexOf(field.value) < 0) why = MISSING;
      }
      note(input, 'state', why);
    });
    var parts = [];
    if (!saved && !locked) parts.push('Alle Werte sind Standardwerte.');
    if (saved) parts.push(state.updated_at ? 'Eigene Werte gespeichert am ' + when(state.updated_at) + '.' : 'Eigene Werte gespeichert.');
    if (locked) parts.push('Werte aus api/config.local.php sind gesperrt.');
    if (state.cores === null) {
      parts.push('Die installierten Cores ließen sich nicht laden (Ollama nicht erreichbar). Gespeicherte Rollen-Cores bleiben; eine neue Wahl geht erst wieder mit Ollama.');
    }
    status.textContent = parts.join(' ');
    status.setAttribute('data-state', state.cores === null ? 'warn' : 'ready');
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
      if (field.type === 'bool') { values[key] = input.checked; return; }
      var raw = String(input.value || '').trim();
      if (field.type === 'int') {
        if (!/^\d{1,9}$/.test(raw)) { errors[key] = 'invalid'; return; }
        var n = Number(raw);
        if (n < field.min || n > field.max) { errors[key] = 'range'; return; }
        values[key] = n;
        return;
      }
      values[key] = raw;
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
      if (button === reset && state) {
        reset.disabled = !Object.keys(state.fields).some(function (k) { return state.fields[k].source === 'saved'; });
      }
    });
  }

  function load() {
    if (loading) return;
    loading = true;
    request('deep_research_settings').then(function (data) {
      loaded = true;
      render(data);
    }).catch(function (error) {
      if (error.status === 403 || error.status === 401) { card.hidden = true; loaded = true; return; }
      card.hidden = false;
      status.textContent = 'Deep Research: ' + error.message;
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
      hint(ERRORS.deep_research_invalid, 'error');
      return;
    }
    run(save, 'deep_research_save', { values: c.values }, 'Wird gespeichert …', 'Gespeichert. Jeder Lauf, der jetzt startet, nutzt diese Werte.');
  });
  reset.addEventListener('click', function () {
    if (!window.confirm('Alle hier gespeicherten Werte auf den Standard zurücksetzen? Werte aus api/config.local.php bleiben.')) return;
    run(reset, 'deep_research_reset', {}, 'Wird zurückgesetzt …', 'Auf den Standard zurückgesetzt.');
  });

  document.addEventListener('coreai:view', function (event) {
    var view = event && event.detail ? event.detail.view : '';
    if (view === 'admin-betrieb' && !loaded) load();
  });
  var tabs = window.CoreAISettingsTabs && window.CoreAISettingsTabs.instance;
  if (tabs && typeof tabs.current === 'function' && tabs.current() === 'admin-betrieb') load();
})();
