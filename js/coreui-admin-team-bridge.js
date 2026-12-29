/* CoreAI: TCI Interface 0.9.54: Admin Core > Betrieb > Team-Brücke.
   The Inhaber opens the bridge for one account (or for none), pauses it and sets its limits
   (api/admin.php team_bridge_settings and team_bridge_save; api/team_bridge_store.php checks
   everything again). The card shows the opened account's participants and its newest log rows:
   time, participant, action, result and reason, never a message, a subject or a key. 0.9.56: the
   release of the access from outside, with the security check the server runs before it releases
   (api/team_bridge_store.php coreui_team_bridge_external_check). 0.9.57: the applications that may
   sign in for a TCI over MCP with OAuth 2.1 and PKCE (api/admin.php team_bridge_oauth_save and
   team_bridge_oauth_check; api/team_bridge_oauth_store.php checks everything again), each with the
   address of its description document and its callbacks, and the check of a document. 0.9.62: the
   last sign-in attempts as CoreAI saw them (step, application, callback, result), with a button that
   copies an application not yet listed into the form above (the owner still checks and saves it), and
   one that empties the list (team_bridge_oauth_attempts_clear). Everything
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
  var oauthStatus = document.getElementById('teamBridgeOauthStatus');
  var oauthUrls = document.getElementById('teamBridgeOauthUrls');
  var oauthIssuer = document.getElementById('teamBridgeOauthIssuer');
  var oauthResource = document.getElementById('teamBridgeOauthResource');
  var oauthForm = document.getElementById('teamBridgeOauthForm');
  var oauthClients = document.getElementById('teamBridgeOauthClients');
  var oauthEmpty = document.getElementById('teamBridgeOauthEmpty');
  var oauthAdd = document.getElementById('teamBridgeOauthAdd');
  var oauthSave = document.getElementById('teamBridgeOauthSave');
  var oauthHint = document.getElementById('teamBridgeOauthHint');
  var attemptsWrap = document.getElementById('teamBridgeAttemptsWrap');
  var attemptsBody = document.getElementById('teamBridgeAttempts');
  var attemptsEmpty = document.getElementById('teamBridgeAttemptsEmpty');
  var attemptsClear = document.getElementById('teamBridgeAttemptsClear');
  var attemptsHint = document.getElementById('teamBridgeAttemptsHint');

  var state = null;
  var oauth = null;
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

  // --- 0.9.57: the applications that may sign in (OAuth 2.1 with PKCE) ----------------------------

  function oauthHintSet(text, kind) {
    oauthHint.textContent = text || '';
    if (kind) oauthHint.setAttribute('data-state', kind); else oauthHint.removeAttribute('data-state');
  }

  function lines(value) {
    return String(value || '').split(/\r?\n/).map(function (line) { return line.trim(); }).filter(function (line) { return line !== ''; });
  }

  function renderOauthStatus() {
    if (!oauth) return;
    var released = !!(state && state.setting && state.setting.external);
    var text;
    if (!oauth.available) {
      text = 'Diese Installation bietet die Anmeldung nicht an. Sie braucht eine HTTPS-Adresse ohne Unterpfad (STU_PUBLIC_BASE_URL in api/config.local.php).';
    } else {
      text = (released ? '' : 'Der Zugang von außen ist nicht freigegeben, deshalb meldet sich gerade keine Anwendung an. ')
        + 'Zugelassene Anwendungen: ' + (oauth.clients || []).length + '. Aktive Verbindungen: ' + (oauth.active_connections || 0) + '.';
    }
    oauthStatus.textContent = text;
    oauthStatus.setAttribute('data-state', oauth.available && released ? 'ready' : 'warn');
  }

  function fieldHead(title, note) {
    var head = document.createElement('span');
    var strong = document.createElement('strong');
    strong.textContent = title;
    var small = document.createElement('small');
    small.textContent = note;
    head.appendChild(strong);
    head.appendChild(small);
    return head;
  }

  /* One application: the address of its description document and its callbacks, one per line. */
  function clientEntry(client) {
    var box = document.createElement('fieldset');
    box.className = 'team-bridge-client';
    var idLabel = document.createElement('label');
    idLabel.className = 'settings-field';
    idLabel.appendChild(fieldHead('ADRESSE DES BESCHREIBUNGSDOKUMENTS', 'HTTPS, genau so, wie die Anwendung sie als client_id angibt.'));
    var id = document.createElement('input');
    id.type = 'url';
    id.setAttribute('data-field', 'client_id');
    id.setAttribute('data-no-translate', '');
    id.maxLength = 255;
    id.spellcheck = false;
    id.autocomplete = 'off';
    id.placeholder = 'https://';
    id.value = client ? String(client.client_id) : '';
    idLabel.appendChild(id);
    box.appendChild(idLabel);
    var uriLabel = document.createElement('label');
    uriLabel.className = 'settings-field';
    uriLabel.appendChild(fieldHead('RÜCKSPRUNGADRESSEN', 'Eine je Zeile, höchstens ' + Number(oauth ? oauth.max_redirects : 4) + ', jede genau so, wie die Anwendung sie angibt.'));
    var uris = document.createElement('textarea');
    uris.rows = 2;
    uris.spellcheck = false;
    uris.setAttribute('data-field', 'redirect_uris');
    uris.setAttribute('data-no-translate', '');
    uris.value = client ? (client.redirect_uris || []).join('\n') : '';
    uriLabel.appendChild(uris);
    box.appendChild(uriLabel);
    // 0.9.58: optional, in addition to the sign-in: the client certificate the application shows. Both fields, or none.
    var dnsLabel = document.createElement('label');
    dnsLabel.className = 'settings-field';
    dnsLabel.appendChild(fieldHead('NAME IM CLIENTZERTIFIKAT', 'Freiwillig. Der DNS-Name, den das Zertifikat der Anwendung tragen muss. Leer lassen: kein Zertifikat verlangt.'));
    var dns = document.createElement('input');
    dns.type = 'text';
    dns.setAttribute('data-field', 'cert_dns_name');
    dns.setAttribute('data-no-translate', '');
    dns.maxLength = 253;
    dns.spellcheck = false;
    dns.autocomplete = 'off';
    dns.value = client && client.cert ? String(client.cert.dns_name) : '';
    dnsLabel.appendChild(dns);
    box.appendChild(dnsLabel);
    var caLabel = document.createElement('label');
    caLabel.className = 'settings-field';
    caLabel.appendChild(fieldHead('AUSSTELLER DES CLIENTZERTIFIKATS', 'Zwischen- und Wurzelzertifikat im PEM-Format, höchstens ' + Number(oauth ? oauth.cert_ca_max : 4)
      + '. Gilt zusätzlich zur Anmeldung und nur, wenn der Webserver davor das Zertifikat weiterreicht.'));
    var ca = document.createElement('textarea');
    ca.rows = 3;
    ca.spellcheck = false;
    ca.setAttribute('data-field', 'cert_ca');
    ca.setAttribute('data-no-translate', '');
    ca.placeholder = '-----BEGIN CERTIFICATE-----';
    ca.value = client && client.cert ? String(client.cert.ca) : '';
    caLabel.appendChild(ca);
    box.appendChild(caLabel);
    var actions = document.createElement('div');
    actions.className = 'form-actions';
    var check = document.createElement('button');
    check.type = 'button';
    check.className = 'settings-action compact';
    check.textContent = 'PRÜFEN';
    var remove = document.createElement('button');
    remove.type = 'button';
    remove.className = 'settings-action compact';
    remove.textContent = 'ENTFERNEN';
    actions.appendChild(check);
    actions.appendChild(remove);
    box.appendChild(actions);
    var result = document.createElement('div');
    result.className = 'team-bridge-client-check';
    result.setAttribute('role', 'status');
    result.hidden = true;
    box.appendChild(result);
    check.addEventListener('click', function () { checkClient(box, check); });
    remove.addEventListener('click', function () {
      box.remove();
      oauthEmpty.hidden = !!oauthClients.children.length;
      oauthAdd.disabled = !oauth || oauthClients.children.length >= oauth.max_clients;
      oauthHintSet('Entfernt. Erst nach dem Speichern gilt die Liste.', 'warn');
    });
    return box;
  }

  function renderOauth(data) {
    if (!data) return;
    oauth = data;
    renderOauthStatus();
    oauthUrls.hidden = !oauth.urls;
    oauthIssuer.textContent = oauth.urls ? String(oauth.urls.issuer) : '';
    oauthResource.textContent = oauth.urls ? String(oauth.urls.resource) : '';
    oauthClients.textContent = '';
    (oauth.clients || []).forEach(function (client) { oauthClients.appendChild(clientEntry(client)); });
    oauthEmpty.hidden = !!(oauth.clients || []).length;
    oauthAdd.disabled = oauthClients.children.length >= oauth.max_clients;
    renderAttempts(oauth.attempts || []);
  }

  // --- 0.9.62: the last sign-in attempts ---------------------------------------------------------

  function attemptsHintSet(text, kind) {
    attemptsHint.textContent = text || '';
    if (kind) attemptsHint.setAttribute('data-state', kind); else attemptsHint.removeAttribute('data-state');
  }

  /* A label and an address or a technical hint as code, which stays as written in every language. */
  function addressLine(target, label, value) {
    var p = document.createElement('p');
    if (label) {
      var small = document.createElement('small');
      small.textContent = label;
      p.appendChild(small);
    }
    var code = document.createElement('code');
    code.textContent = String(value);
    code.setAttribute('data-no-translate', '');
    p.appendChild(code);
    target.appendChild(p);
  }

  /* The entry of the form above that holds this application, if there is one. */
  function entryFor(clientId) {
    var found = null;
    Array.prototype.forEach.call(oauthClients.children, function (box) {
      var id = box.querySelector('[data-field="client_id"]');
      if (id && String(id.value || '').trim() === clientId) found = box;
    });
    return found;
  }

  /* Copies an attempt's application and callback into the form; nothing is saved here. */
  function takeOver(a) {
    var box = entryFor(a.client_id);
    if (!box) {
      if (!oauth || oauthClients.children.length >= oauth.max_clients) {
        attemptsHintSet('Die Liste ist voll. Bitte erst eine Anwendung entfernen.', 'error');
        return;
      }
      box = clientEntry({client_id: a.client_id, redirect_uris: []});
      oauthClients.appendChild(box);
      oauthEmpty.hidden = true;
      oauthAdd.disabled = oauthClients.children.length >= oauth.max_clients;
    }
    var uris = box.querySelector('[data-field="redirect_uris"]');
    var list = lines(uris.value);
    if (a.redirect_uri && list.indexOf(a.redirect_uri) === -1) {
      if (list.length >= (oauth ? oauth.max_redirects : 4)) {
        attemptsHintSet('Diese Anwendung hat schon die größte Zahl an Rücksprungadressen.', 'error');
        return;
      }
      list.push(a.redirect_uri);
      uris.value = list.join('\n');
    }
    attemptsHintSet('Übernommen. Bitte die Anwendung PRÜFEN und dann ANWENDUNGEN SPEICHERN.', 'warn');
    oauthHintSet('Erst nach dem Speichern gilt die Liste.', 'warn');
    var check = box.querySelector('.form-actions button');
    if (check && typeof check.focus === 'function') check.focus();
  }

  function renderAttempts(list) {
    attemptsBody.textContent = '';
    attemptsWrap.hidden = !list.length;
    attemptsEmpty.hidden = !!list.length;
    attemptsClear.hidden = !list.length;
    list.forEach(function (a) {
      var row = document.createElement('tr');
      row.setAttribute('data-result', String(a.result));
      cell(row, T.when(a.last));
      cell(row, T.attemptStep(a.step));
      var app = document.createElement('td');
      addressLine(app, '', a.client_id);
      if (a.redirect_uri) addressLine(app, 'Rücksprungadresse', a.redirect_uri);
      row.appendChild(app);
      var result = document.createElement('td');
      var what = document.createElement('p');
      what.textContent = T.attemptResult(a.result);
      result.appendChild(what);
      if (a.detail && T.isProblem(a.detail)) {
        var problem = document.createElement('small');
        problem.textContent = T.problem(a.detail);
        result.appendChild(problem);
      } else if (a.detail) {
        addressLine(result, 'Hinweis von CoreAI', a.detail);
      }
      if (a.resource) addressLine(result, 'Genannte MCP-Adresse', a.resource);
      row.appendChild(result);
      cell(row, String(a.count));
      var act = document.createElement('td');
      var canTake = a.step === 'authorize' && a.redirect_uri && (!a.listed || a.result === 'callback_not_accepted');
      if (canTake) {
        var take = document.createElement('button');
        take.type = 'button';
        take.className = 'settings-action compact';
        take.textContent = 'IN DIE LISTE ÜBERNEHMEN';
        take.addEventListener('click', function () { takeOver(a); });
        act.appendChild(take);
      }
      row.appendChild(act);
      attemptsBody.appendChild(row);
    });
  }

  attemptsClear.addEventListener('click', function () {
    if (busy) return;
    busy = true;
    attemptsClear.disabled = true;
    request('team_bridge_oauth_attempts_clear', {}).then(function (data) {
      // Only the list below is drawn again: unsaved changes in the form above stay.
      if (oauth && data.team_bridge_oauth) oauth.attempts = data.team_bridge_oauth.attempts || [];
      renderAttempts(data.team_bridge_oauth ? data.team_bridge_oauth.attempts || [] : []);
      attemptsHintSet('Die Liste ist leer.', 'ok');
    }).catch(function (error) {
      attemptsHintSet(error.message, 'error');
    }).then(function () {
      busy = false;
      attemptsClear.disabled = false;
    });
  });

  function line(target, label, value, match) {
    var p = document.createElement('p');
    p.style.margin = '0';
    if (label) p.appendChild(document.createTextNode(label));
    if (value !== undefined) {
      var code = document.createElement('code');
      code.textContent = String(value);
      code.setAttribute('data-no-translate', '');
      p.appendChild(code);
    }
    if (match) {
      var mark = document.createElement('strong');
      mark.setAttribute('data-match', match === 'yes' ? 'yes' : 'no');
      mark.textContent = match === 'yes' ? ' eingetragen' : ' nicht eingetragen';
      p.appendChild(mark);
    }
    target.appendChild(p);
  }

  /* What the application's document says, beside what this entry holds (both compared exactly). */
  function checkClient(box, button) {
    var id = box.querySelector('[data-field="client_id"]');
    var listed = lines(box.querySelector('[data-field="redirect_uris"]').value);
    var result = box.querySelector('.team-bridge-client-check');
    var value = String(id.value || '').trim();
    result.textContent = '';
    result.removeAttribute('data-state');
    result.hidden = false;
    if (!/^https:\/\/\S+$/.test(value)) {
      id.setAttribute('aria-invalid', 'true');
      result.setAttribute('data-state', 'error');
      result.textContent = 'Bitte eine HTTPS-Adresse eintragen.';
      return;
    }
    id.removeAttribute('aria-invalid');
    button.disabled = true;
    result.textContent = 'Dokument wird gelesen …';
    request('team_bridge_oauth_check', {client_id: value}).then(function (data) {
      var c = data.check || {};
      result.textContent = '';
      if (!c.ok) {
        result.setAttribute('data-state', 'error');
        line(result, T.problem(c.problem));
        return;
      }
      line(result, 'Dokument gelesen: ', c.client_name);
      line(result, 'Anmeldeart: ' + T.authMethod(c.auth_method));
      line(result, 'Rücksprungadressen im Dokument:');
      (c.document_redirect_uris || []).forEach(function (uri) {
        line(result, '', uri, listed.indexOf(uri) !== -1 ? 'yes' : 'no');
      });
      listed.forEach(function (uri) {
        if ((c.document_redirect_uris || []).indexOf(uri) === -1) line(result, 'Nicht im Dokument, gilt deshalb nicht: ', uri);
      });
      if (!c.listed) line(result, 'Noch nicht gespeichert. Erst nach dem Speichern gilt die Liste.');
    }).catch(function (error) {
      result.setAttribute('data-state', 'error');
      result.textContent = error.message;
    }).then(function () { button.disabled = false; });
  }

  /* The list as the form holds it; an entry left empty is dropped, a half-filled one is marked. */
  function collectOauth() {
    var out = [];
    var bad = null;
    Array.prototype.forEach.call(oauthClients.children, function (box) {
      var id = box.querySelector('[data-field="client_id"]');
      var uris = box.querySelector('[data-field="redirect_uris"]');
      var dns = box.querySelector('[data-field="cert_dns_name"]');
      var ca = box.querySelector('[data-field="cert_ca"]');
      var value = String(id.value || '').trim();
      var list = lines(uris.value);
      var dnsValue = String(dns.value || '').trim().toLowerCase();
      var caValue = String(ca.value || '').trim();
      var certWanted = dnsValue !== '' || caValue !== '';
      if (value === '' && !list.length && !certWanted) return;
      var idOk = /^https:\/\/\S+$/.test(value) && value.length <= 255;
      var urisOk = list.length >= 1 && list.length <= (oauth ? oauth.max_redirects : 4) && list.every(function (u) { return /^https:\/\/\S+$/.test(u) && u.length <= 255; });
      // As api/team_bridge_client_cert.php: a DNS name of two labels or more, no wildcard, no address; the server checks the certificates themselves.
      var dnsOk = !certWanted || (dnsValue.length <= 253 && /^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z](?:[a-z0-9-]{0,61}[a-z0-9])?$/.test(dnsValue));
      var caOk = !certWanted || (caValue.indexOf('-----BEGIN CERTIFICATE-----') !== -1 && caValue.length <= 16384);
      [[id, idOk], [uris, urisOk], [dns, dnsOk], [ca, caOk]].forEach(function (pair) {
        if (pair[1]) pair[0].removeAttribute('aria-invalid'); else pair[0].setAttribute('aria-invalid', 'true');
      });
      if (!idOk || !urisOk || !dnsOk || !caOk) {
        if (!bad) bad = !idOk ? id : !urisOk ? uris : !dnsOk ? dns : ca;
        return;
      }
      var entry = {client_id: value, redirect_uris: list};
      if (certWanted) entry.cert = {dns_name: dnsValue, ca: caValue};
      out.push(entry);
    });
    return bad ? {bad: bad} : {value: out};
  }

  oauthAdd.addEventListener('click', function () {
    if (!oauth || oauthClients.children.length >= oauth.max_clients) return;
    var entry = clientEntry(null);
    oauthClients.appendChild(entry);
    oauthEmpty.hidden = true;
    oauthAdd.disabled = oauthClients.children.length >= oauth.max_clients;
    var first = entry.querySelector('input');
    if (first && typeof first.focus === 'function') first.focus();
  });

  oauthForm.addEventListener('submit', function (event) {
    event.preventDefault();
    if (!oauth || busy) return;
    var c = collectOauth();
    if (c.bad) {
      oauthHintSet(T.reason('invalid_settings'), 'error');
      if (typeof c.bad.focus === 'function') c.bad.focus();
      return;
    }
    busy = true;
    oauthSave.disabled = true;
    oauthHintSet('Wird gespeichert …');
    request('team_bridge_oauth_save', {clients: c.value}).then(function (data) {
      renderOauth(data.team_bridge_oauth);
      oauthHintSet('Gespeichert. Die Anmeldung nutzt die Liste ab sofort.', 'ok');
    }).catch(function (error) {
      oauthHintSet(error.message, 'error');
    }).then(function () {
      busy = false;
      oauthSave.disabled = false;
    });
  });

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
    if (data.team_bridge_oauth) renderOauth(data.team_bridge_oauth); else renderOauthStatus();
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
