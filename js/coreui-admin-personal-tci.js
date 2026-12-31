/* CoreAI: TCI Interface 0.9.64: Admin Core > Betrieb > Persönliche TCI.
   The Inhaber switches the personal TCI area on or off for every account (api/admin.php
   personal_tci_settings and personal_tci_save; api/personal_tci_store.php checks it on every request).
   The card shows only whether the area is on and how many accounts have a TCI, never a name, a picture,
   an instruction or a conversation. Admins never see the card; the server answers them owner_only anyway.
   0.9.67: the owner also chooses the Core every TCI answers with (CORE DER TCIS: the standard Core or one
   installed in Ollama on this server); the accounts have no Core choice in the TCI's chat. */
(function () {
  'use strict';

  var apiRoot = window.EMBER_COREUI && window.EMBER_COREUI.apiUrl
    ? window.EMBER_COREUI.apiUrl : new URL('../api/', document.baseURI).href;
  var ADMIN_API = new URL('admin.php', apiRoot).href;
  var card = document.getElementById('personalTciCard');
  if (!card) return;
  var form = document.getElementById('personalTciForm');
  var status = document.getElementById('personalTciStatus');
  var enabled = document.getElementById('personalTciEnabled');
  var coreSelect = document.getElementById('personalTciCore');
  var save = document.getElementById('personalTciSave');
  var hintEl = document.getElementById('personalTciHint');
  var csrf = '', busy = false, loaded = false;

  var REASONS = {
    owner_only: 'Nur der Inhaber kann das einstellen.',
    migration_required: 'Migration 075 fehlt. Bitte das Update oder den Preflight ausführen.',
    invalid_input: 'Die Eingabe ist ungültig.',
    invalid_core: 'Dieser Core ist nicht installiert oder nicht freigegeben. Bitte wähle einen aus der Liste.',
    core_list_unavailable: 'Die Liste der Cores ist gerade nicht erreichbar. Bitte versuche es gleich noch einmal.',
    csrf_failed: 'Die Sitzung wurde geändert. Bitte lade die Seite neu.',
    personal_tci_failed: 'Das hat nicht geklappt. Bitte versuche es noch einmal.'
  };

  function request(action, body) {
    var opts = {credentials: 'include', cache: 'no-store', headers: {'Accept': 'application/json'}};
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
          var code = data && data.error ? data.error : '';
          var err = new Error(REASONS[code] || ('Fehler: ' + (code || 'HTTP ' + response.status)));
          err.status = response.status;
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

  function option(value, text) {
    var o = document.createElement('option');
    o.value = value;
    o.textContent = text;
    coreSelect.appendChild(o);
  }

  // The standard Core first (its name in brackets), then every installed Core; a saved Core that is no longer
  // installed stays visible and selected, marked as such.
  function renderCores(p) {
    if (!coreSelect) return;
    while (coreSelect.options.length > 1) coreSelect.remove(1);
    coreSelect.options[0].textContent = p.standard_core ? 'Standard-Core (' + p.standard_core + ')' : 'Standard-Core';
    var cores = Array.isArray(p.cores) ? p.cores : [];
    cores.forEach(function (core) {
      if (!core || !core.name) return;
      var label = core.label && core.label !== core.name ? core.label + ' (' + core.name + ')' : core.name;
      option(core.name, core.external ? (core.label || core.name) + ' · API' : (core.cloud ? label + ' · Cloud' : label));
    });
    var saved = p.core || '';
    var known = Array.prototype.some.call(coreSelect.options, function (o) { return o.value === saved; });
    if (saved && !known) option(saved, saved + (saved.indexOf('extern:') === 0 ? ' (nicht verfügbar)' : (cores.length ? ' (nicht installiert)' : '')));
    coreSelect.value = saved;
    coreSelect.disabled = !p.schema_ready;
  }

  function render(data) {
    var p = data && data.personal_tci;
    if (!p) return false;
    card.hidden = false;
    enabled.checked = !!p.enabled;
    enabled.disabled = !p.schema_ready;
    save.disabled = !p.schema_ready;
    renderCores(p);
    var count = Number(p.tci_count) || 0;
    if (!p.schema_ready) {
      status.textContent = 'Migration 075 fehlt. Nach dem Update lässt sich der Bereich einschalten.';
      status.setAttribute('data-state', 'warn');
    } else {
      status.textContent = (p.enabled ? 'Eingeschaltet' : 'Ausgeschaltet') + ' · '
        + (count === 1 ? '1 Konto hat eine persönliche TCI' : count + ' Konten haben eine persönliche TCI')
        + ' · Core: ' + (p.core || 'Standard-Core');
      status.setAttribute('data-state', p.enabled ? 'ready' : 'warn');
    }
    return true;
  }

  function load() {
    request('personal_tci_settings').then(function (data) {
      loaded = true;
      if (!render(data)) card.hidden = true;
    }).catch(function (error) {
      if (error.status === 403 || error.status === 401) { card.hidden = true; loaded = true; return; }
      card.hidden = false;
      status.textContent = 'Persönliche TCI: ' + error.message;
      status.setAttribute('data-state', 'warn');
    });
  }

  form.addEventListener('submit', function (event) {
    event.preventDefault();
    if (busy || !loaded) return;
    busy = true;
    save.disabled = true;
    hint('Wird gespeichert …');
    var on = !!enabled.checked;
    var body = {enabled: on};
    if (coreSelect && !coreSelect.disabled) body.core = coreSelect.value;
    request('personal_tci_save', body).then(function (data) {
      render(data);
      hint(on ? 'Gespeichert. Persönliche TCIs sind ab sofort erlaubt.' : 'Gespeichert. Persönliche TCIs sind ab sofort ausgeschaltet.', 'ok');
    }).catch(function (error) {
      hint(error.message, 'error');
    }).then(function () { busy = false; save.disabled = false; });
  });

  // Only when the owner opens Betrieb, like the Team-Brücke card: an account without access sends no admin request.
  document.addEventListener('coreai:view', function (event) {
    var view = event && event.detail ? event.detail.view : '';
    if (view === 'admin-betrieb' && !loaded) load();
  });
  var tabs = window.CoreAISettingsTabs && window.CoreAISettingsTabs.instance;
  if (tabs && typeof tabs.current === 'function' && tabs.current() === 'admin-betrieb') load();
})();
