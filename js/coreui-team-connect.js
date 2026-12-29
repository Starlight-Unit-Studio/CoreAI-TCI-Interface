/* CoreAI: TCI Interface 0.9.57: the connect page of the team bridge's OAuth sign-in (connect.html).
   An application that signs in for a TCI (OAuth 2.1 with PKCE) sends the browser to /oauth/authorize; CoreAI
   checks the request and sends it here with the request sealed in the address's fragment (#request=...),
   or with a reason when it cannot go on (#error=...). The page asks api/team_bridge_oauth.php who asks and
   for what (step pending), shows what a connection code gives (preview), and then confirms (approve) or
   refuses (deny); the server answers with the address to go back to, always the application's own callback.
   The page never sends the CoreAI sign-in (credentials: omit), keeps the code only in its field and nothing
   in storage. Everything the server or the application names is written as text, never as HTML. */
(function () {
  'use strict';

  var apiRoot = window.EMBER_COREUI && window.EMBER_COREUI.apiUrl
    ? window.EMBER_COREUI.apiUrl : new URL('./api/', document.baseURI).href;
  var API = new URL('team_bridge_oauth.php', apiRoot).href;
  var T = window.CoreUITeamBridgeTexts;
  var $ = function (id) { return document.getElementById(id); };
  var el = {
    status: $('connectStatus'), request: $('connectRequest'), client: $('connectClient'), host: $('connectHost'), back: $('connectBack'),
    asks: $('connectAsks'), refresh: $('connectRefresh'), form: $('connectForm'), code: $('connectCode'), check: $('connectCheck'),
    hint: $('connectHint'), preview: $('connectPreview'), participant: $('connectParticipant'), scopes: $('connectScopes'),
    days: $('connectDays'), approve: $('connectApprove'), deny: $('connectDeny'), error: $('connectError'), errorText: $('connectErrorText')
  };
  if (!el.status || !T) return;

  // What a code was checked for; the "connect" button works only for the code in the field now.
  var s = {request: '', checked: '', busy: false, done: false};
  // A request that cannot go on any more: shown as the end of the page, not as a hint.
  var FINAL = ['request_invalid', 'request_expired', 'unknown_client', 'unknown_callback', 'invalid_request', 'no_request', 'foreign_origin', 'not_available'];

  function reason(code) {
    var text = T.reason(code);
    return text !== code ? text : 'Fehler: ' + (code || 'unbekannt');
  }

  function banner(text, kind) {
    el.status.textContent = text || '';
    el.status.hidden = !text;
    if (kind) el.status.setAttribute('data-state', kind); else el.status.removeAttribute('data-state');
  }

  function hint(text, kind) {
    el.hint.textContent = text || '';
    if (kind) el.hint.setAttribute('data-state', kind); else el.hint.removeAttribute('data-state');
  }

  function stop(code) {
    s.done = true;
    banner('');
    el.request.hidden = true;
    el.code.value = '';
    el.errorText.textContent = reason(code);
    el.error.hidden = false;
  }

  /* The sealed request or the reason from the address. Only these two names; anything else is no request. */
  function fragment() {
    var raw = String(window.location.hash || '').replace(/^#/, '');
    var m = /^(request|error)=([A-Za-z0-9._~%-]{1,8192})$/.exec(raw);
    if (!m) return {error: 'no_request'};
    var value;
    try { value = decodeURIComponent(m[2]); } catch (e) { return {error: 'no_request'}; }
    return m[1] === 'request' ? {request: value} : {error: /^[a-z_]{1,40}$/.test(value) ? value : 'invalid_request'};
  }

  function post(step, body) {
    return fetch(API + '?step=' + encodeURIComponent(step), {
      method: 'POST', credentials: 'omit', cache: 'no-store', redirect: 'error', referrerPolicy: 'no-referrer',
      headers: {'Accept': 'application/json', 'Content-Type': 'application/json'}, body: JSON.stringify(body)
    }).catch(function () {
      var e = new Error('network'); e.code = 'network'; throw e;
    }).then(function (response) {
      return response.json().catch(function () { return {}; }).then(function (data) {
        if (!response.ok || !data || data.ok !== true) {
          var e = new Error('refused');
          e.code = data && typeof data.error === 'string' ? data.error : (response.status === 503 ? 'temporarily_unavailable' : 'HTTP ' + response.status);
          throw e;
        }
        return data;
      });
    });
  }

  /* Back to the application: only an HTTPS address the server named (its callback). */
  function leave(data, text) {
    var target = data && typeof data.redirect === 'string' ? data.redirect : '';
    if (!/^https:\/\/[^\s]+$/.test(target)) { stop('request_invalid'); return; }
    s.done = true;
    el.code.value = '';
    s.checked = '';
    el.preview.hidden = true;
    el.approve.disabled = true;
    el.deny.disabled = true;
    el.check.disabled = true;
    el.code.disabled = true;
    banner(text, 'ready');
    window.location.assign(target);
  }

  function scopeList(list) {
    return (list || []).map(function (code) { return T.scope(code); }).join(', ');
  }

  function typed() {
    return String(el.code.value || '').trim();
  }

  function codeLooksRight(value) {
    return /^[A-Za-z0-9]{4}-?[A-Za-z0-9]{4}-?[A-Za-z0-9]{4}$/.test(value.replace(/\s+/g, ''));
  }

  function busy(on) {
    s.busy = on;
    el.check.disabled = on;
    el.deny.disabled = on;
    el.approve.disabled = on || !s.checked || s.checked !== typed();
  }

  function failed(error) {
    var code = error && error.code ? error.code : 'network';
    if (FINAL.indexOf(code) !== -1) { stop(code); return; }
    hint(reason(code), 'error');
  }

  function check() {
    if (s.busy || s.done) return;
    var code = typed();
    s.checked = '';
    el.preview.hidden = true;
    if (!codeLooksRight(code)) { hint(reason('invalid_code'), 'error'); busy(false); return; }
    busy(true);
    hint('Code wird geprüft …');
    post('preview', {request: s.request, code: code}).then(function (d) {
      if (typed() !== code) return;
      s.checked = code;
      el.participant.textContent = String(d.participant || '');
      el.scopes.textContent = scopeList(d.scopes);
      el.days.textContent = d.days === 1 ? '1 Tag' : String(d.days) + ' Tage';
      el.preview.hidden = false;
      hint('Der Code passt. Prüfe die Angaben und verbinde dann.', 'ok');
    }).catch(failed).then(function () { busy(false); });
  }

  function approve() {
    if (s.busy || s.done || !s.checked || s.checked !== typed()) return;
    busy(true);
    hint('Wird verbunden …');
    post('approve', {request: s.request, code: s.checked}).then(function (d) {
      hint('');
      leave(d, 'Verbunden. Du wirst zur Anwendung zurückgeleitet …');
    }).catch(failed).then(function () { if (!s.done) busy(false); });
  }

  function deny() {
    if (s.busy || s.done) return;
    busy(true);
    hint('');
    post('deny', {request: s.request}).then(function (d) {
      leave(d, 'Abgelehnt. Du wirst zur Anwendung zurückgeleitet …');
    }).catch(failed).then(function () { if (!s.done) busy(false); });
  }

  el.form.addEventListener('submit', function (event) { event.preventDefault(); check(); });
  el.code.addEventListener('input', function () {
    // Another code than the checked one: check again before connecting.
    if (s.checked && s.checked !== typed()) { s.checked = ''; el.preview.hidden = true; hint(''); }
    el.approve.disabled = s.busy || !s.checked || s.checked !== typed();
  });
  el.approve.addEventListener('click', approve);
  el.deny.addEventListener('click', deny);
  window.addEventListener('pagehide', function () { el.code.value = ''; });

  // --- Start ---------------------------------------------------------------------------------------

  var start = fragment();
  if (start.error) { stop(start.error); return; }
  s.request = start.request;
  post('pending', {request: s.request}).then(function (d) {
    var client = d.client || {};
    el.client.textContent = String(client.name || '');
    el.host.textContent = String(client.host || '');
    el.back.textContent = String(d.redirect_host || '');
    el.asks.textContent = scopeList(d.asks);
    el.refresh.hidden = !d.refresh;
    banner('');
    el.request.hidden = false;
    el.approve.disabled = true;
    if (typeof el.code.focus === 'function') el.code.focus();
  }).catch(function (error) {
    var code = error && error.code ? error.code : 'network';
    if (code === 'network' || code === 'temporarily_unavailable') { banner(reason(code), 'error'); return; }
    stop(FINAL.indexOf(code) !== -1 ? code : 'request_invalid');
  });
})();
