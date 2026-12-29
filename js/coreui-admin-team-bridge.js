/* CoreAI: TCI Interface 0.9.54: Admin Core > Betrieb > Team-Brücke.
   The Inhaber opens the bridge for one account (or for none), pauses it and sets its limits
   (api/admin.php team_bridge_settings and team_bridge_save; api/team_bridge_store.php checks
   everything again). The card shows the opened account's participants and its newest log rows:
   time, participant, action, result and reason, never a message, a subject or a key. 0.9.56: the
   release of the access from outside, with the security check the server runs before it releases
   (api/team_bridge_store.php coreui_team_bridge_external_check). Everything
   the server sends is written as text, never as HTML. Admins never see the card; the server
   answers them owner_only anyway. */
(function () {
  'use strict';

  var apiRoot = window.EMBER_COREUI && window.EMBER_COREUI.apiUrl
    ? window.EMBER_COREUI.apiUrl : new URL('../api/', document.baseURI).href;
  var ADMIN_API = new URL('admin.php', apiRoot).href;
  var T = window.CoreUITeamBridgeTexts;

  var card = document.getElementById('teamBridgeCard');
  if (!card || !T) return;
  var form = document.getElementById('teamBridgeForm');
  var status = document.getElementById('teamBridgeStatus');
  var account = document.getElementById('teamBridgeAccount');
  var paused = document.getElementById('teamBridgePaused');
  var external = document.getElementById('teamBridgeExternal');
  var checkStatus = document.getElementById('teamBridgeCheckStatus');
  var checks = document.getElementById('teamBridgeChecks');
  var endpointRow = document.getElementById('teamBridgeEndpointRow');
  var endpoint = document.getElementById('teamBridgeEndpoint');
  var save = document.getElementById('teamBridgeSave');
  var stop = document.getElementById('teamBridgeStop');
  var hintEl = document.getElementById('teamBridgeHint');
  var limits = Array.prototype.slice.call(form.querySelectorAll('[data-limit]'));
  var participantsBody = document.getElementById('teamBridgeParticipants');
  var participantsWrap = document.getElementById('teamBridgeParticipantsWrap');
  var participantsEmpty = document.getElementById('teamBridgeParticipantsEmpty');
  var logBody = document.getElementById('teamBridgeLog');
  var logWrap = document.getElementById('teamBridgeLogWrap');
  var logEmpty = document.getElementById('teamBridgeLogEmpty');
  var counts = document.getElementById('teamBridgeCounts');

  var state = null;
  var csrf = '';
  var loaded = false;
  var loading = false;
  var busy = false;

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
          var text = T.reason(code);
          var err = new Error(code && text !== code ? text : 'Fehler: ' + (code || 'HTTP ' + response.status));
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

  function cell(row, text, written) {
    var td = document.createElement('td');
    td.textContent = text;
    // A name a person gave stays as written in every interface language.
    if (written) td.setAttribute('data-no-translate', '');
    row.appendChild(td);
    return td;
  }

  function renderParticipants(list) {
    participantsBody.textContent = '';
    participantsWrap.hidden = !list.length;
    participantsEmpty.hidden = !!list.length;
    list.forEach(function (p) {
      var row = document.createElement('tr');
      cell(row, String(p.agent_id));
      cell(row, String(p.alias), true);
      cell(row, p.kind === 'person' ? 'Konto' : (p.is_test ? 'TCI (Test)' : 'TCI'));
      cell(row, T.transport(p.transport));
      cell(row, p.enabled ? 'Eingeschaltet' : 'Abgeschaltet');
      participantsBody.appendChild(row);
    });
  }

  function renderLog(list, n) {
    logBody.textContent = '';
    logWrap.hidden = !list.length;
    logEmpty.hidden = !!list.length;
    counts.textContent = 'Letzte 24 Stunden: ' + (n.ok || 0) + ' ausgeführt, ' + (n.replayed || 0) + ' wiederholt, ' + (n.refused || 0) + ' abgelehnt.';
    list.forEach(function (e) {
      var row = document.createElement('tr');
      cell(row, T.when(e.occurred_at));
      if (e.alias) cell(row, String(e.alias), true); else cell(row, e.agent_id ? 'Nr. ' + e.agent_id : 'Unbekannt');
      cell(row, T.action(e.action));
      cell(row, T.result(e.result)).setAttribute('data-result', String(e.result));
      cell(row, e.reason ? T.reason(e.reason) : '');
      logBody.appendChild(row);
    });
  }

  /* The security check: required items first as the server sends them; a hint is shown, never required. */
  function renderCheck(check, released) {
    checks.textContent = '';
    var items = check && check.items ? check.items : [];
    items.forEach(function (item) {
      var li = document.createElement('li');
      li.setAttribute('data-ok', item.ok ? 'yes' : 'no');
      li.setAttribute('data-required', item.required ? 'yes' : 'no');
      var label = document.createElement('strong');
      label.textContent = item.required ? (item.ok ? 'Erfüllt' : 'Fehlt') : (item.ok ? 'Hinweis erfüllt' : 'Hinweis');
      li.appendChild(label);
      li.appendChild(document.createTextNode(' '));
      var text = document.createElement('span');
      text.textContent = T.check(item.id, !!item.ok);
      li.appendChild(text);
      checks.appendChild(li);
    });
    var ready = !!(check && check.ready);
    if (released) checkStatus.textContent = 'Zugang von außen: freigegeben. TCIs kommen mit ihrem Schlüssel herein.';
    else if (ready) checkStatus.textContent = 'Zugang von außen: nicht freigegeben. Die Sicherheitsprüfung ist bestanden; du kannst ihn freigeben.';
    else checkStatus.textContent = 'Zugang von außen: nicht freigegeben. Die Sicherheitsprüfung ist nicht bestanden.';
    checkStatus.setAttribute('data-state', released ? 'ready' : 'warn');
    endpointRow.hidden = !(check && check.endpoint);
    endpoint.textContent = check && check.endpoint ? String(check.endpoint) : '';
    external.disabled = !released && !ready;
  }

  function render(data) {
    if (!data || !data.team_bridge || !data.team_bridge.setting) return false;
    state = data.team_bridge;
    card.hidden = false;
    var setting = state.setting;
    var opened = setting.accounts && setting.accounts.length ? setting.accounts[0] : null;
    while (account.options.length > 1) account.remove(1);
    (state.accounts || []).forEach(function (a) {
      var option = document.createElement('option');
      option.value = String(a.user_id);
      option.textContent = '#' + a.user_id + ' ' + a.username;
      option.setAttribute('data-no-translate', '');
      account.appendChild(option);
    });
    account.value = opened === null ? '' : String(opened);
    paused.checked = !!setting.paused;
    external.checked = !!setting.external;
    renderCheck(state.external_check, !!setting.external);
    limits.forEach(function (input) {
      var key = input.getAttribute('data-limit');
      var bounds = state.bounds && state.bounds[key];
      input.value = String(setting.limits[key]);
      if (bounds) { input.min = String(bounds[0]); input.max = String(bounds[1]); }
      if (state.defaults && state.defaults[key] !== undefined) input.placeholder = String(state.defaults[key]);
      input.removeAttribute('aria-invalid');
    });
    var text;
    if (opened === null) text = 'Geschlossen: für kein Konto geöffnet.';
    else if (setting.paused) text = 'Angehalten für Konto ' + opened + '. Niemand sendet; das Konto liest weiter.';
    else text = 'Geöffnet für Konto ' + opened + '.';
    if (!setting.valid && opened === null) text += ' Noch nie eingestellt.';
    status.textContent = text;
    status.setAttribute('data-state', opened === null ? 'warn' : (setting.paused ? 'warn' : 'ready'));
    stop.disabled = opened === null || !!setting.paused;
    renderParticipants(state.participants || []);
    renderLog(state.log || [], state.log_counts || {});
    return true;
  }

  /* What the form holds. A number outside its bounds is marked here already; the server checks again. */
  function collect() {
    var out = {account_id: account.value ? Number(account.value) : null, paused: !!paused.checked, external: !!external.checked, limits: {}};
    var bad = null;
    limits.forEach(function (input) {
      var key = input.getAttribute('data-limit');
      var raw = String(input.value || '').trim();
      var n = /^\d{1,6}$/.test(raw) ? Number(raw) : NaN;
      var bounds = state && state.bounds ? state.bounds[key] : null;
      if (isNaN(n) || (bounds && (n < bounds[0] || n > bounds[1]))) {
        input.setAttribute('aria-invalid', 'true');
        if (!bad) bad = input;
      } else {
        input.removeAttribute('aria-invalid');
        out.limits[key] = n;
      }
    });
    return bad ? {bad: bad} : {value: out};
  }

  function run(button, value, pending, done) {
    if (busy) return;
    busy = true;
    button.disabled = true;
    hint(pending);
    request('team_bridge_save', {team_bridge: value}).then(function (data) {
      render(data);
      hint(done, 'ok');
    }).catch(function (error) {
      hint(error.message, 'error');
    }).then(function () {
      busy = false;
      button.disabled = false;
      if (state) stop.disabled = !(state.setting.accounts || []).length || !!state.setting.paused;
    });
  }

  function load() {
    if (loading) return;
    loading = true;
    request('team_bridge_settings').then(function (data) {
      loaded = true;
      if (!render(data)) card.hidden = true;
    }).catch(function (error) {
      if (error.status === 403 || error.status === 401) { card.hidden = true; loaded = true; return; }
      card.hidden = false;
      status.textContent = 'Team-Brücke: ' + error.message;
      status.setAttribute('data-state', 'warn');
    }).then(function () { loading = false; });
  }

  /* Another account (or none) needs a release of its own: the switch goes off; the server ends it too. */
  account.addEventListener('change', function () {
    var opened = state && state.setting.accounts && state.setting.accounts.length ? String(state.setting.accounts[0]) : '';
    if (account.value !== opened && external.checked) {
      external.checked = false;
      hint('Ein anderes Konto braucht eine eigene Freigabe des Zugangs von außen.', 'warn');
    }
  });

  form.addEventListener('submit', function (event) {
    event.preventDefault();
    if (!state) return;
    var c = collect();
    if (c.bad) {
      hint(T.reason('invalid_settings'), 'error');
      if (typeof c.bad.focus === 'function') c.bad.focus();
      return;
    }
    run(save, c.value, 'Wird gespeichert …', 'Gespeichert. Die Team-Brücke nutzt die Werte ab sofort.');
  });
  stop.addEventListener('click', function () {
    if (!state || !(state.setting.accounts || []).length) return;
    if (!window.confirm('Team-Brücke jetzt anhalten? Danach sendet niemand mehr, bis du sie wieder freigibst.')) return;
    run(stop, {account_id: state.setting.accounts[0], paused: true, limits: state.setting.limits}, 'Wird angehalten …', 'Angehalten. Niemand sendet mehr.');
  });

  document.addEventListener('coreai:view', function (event) {
    var view = event && event.detail ? event.detail.view : '';
    if (view === 'admin-betrieb' && !loaded) load();
  });
  var tabs = window.CoreAISettingsTabs && window.CoreAISettingsTabs.instance;
  if (tabs && typeof tabs.current === 'function' && tabs.current() === 'admin-betrieb') load();
})();
