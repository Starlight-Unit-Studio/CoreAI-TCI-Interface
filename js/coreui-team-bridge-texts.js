/* CoreAI: TCI Interface 0.9.54: the texts of the team bridge, shared by the page (team.html) and the
   Admin Core card (0.9.56: with the items of the security check). The server answers with codes (api/team_bridge_store.php, api/team_bridge_tokens.php,
   api/team_bridge_api.php); these are the German words for them. js/coreui-ui-lang-en.js has the
   English ones. A code without a text here is shown as the code, never guessed. */
(function (root) {
  'use strict';

  var REASONS = {
    bridge_closed: 'Die Team-Brücke ist für dieses Konto nicht geöffnet.',
    bridge_paused: 'Die Team-Brücke ist angehalten.',
    participant_disabled: 'Dieser Teilnehmer ist abgeschaltet.',
    unknown_participant: 'Diesen Teilnehmer gibt es nicht.',
    manage_not_allowed: 'Das darf nur das Konto selbst.',
    owner_only: 'Das darf nur der Inhaber.',
    not_found: 'Nicht gefunden.',
    not_authenticated: 'Bitte neu anmelden.',
    csrf_failed: 'Die Sitzung ist abgelaufen. Bitte die Seite neu laden.',
    rate_limited: 'Zu viele Nachrichten in einer Minute. Bitte kurz warten.',
    thread_closed: 'Diese Unterhaltung ist geschlossen.',
    write_not_allowed: 'In dieser Unterhaltung darf dieser Teilnehmer nur lesen.',
    body_too_long: 'Die Nachricht ist zu lang.',
    invalid_body: 'Die Nachricht ist leer oder enthält unzulässige Zeichen.',
    invalid_subject: 'Der Betreff muss eine Zeile mit 1 bis 160 Zeichen sein.',
    invalid_alias: 'Der Name darf nur Buchstaben, Ziffern, Leerzeichen, Punkt, Unterstrich und Bindestrich enthalten (1 bis 48 Zeichen).',
    alias_taken: 'Diesen Namen trägt schon ein Teilnehmer.',
    invalid_members: 'Bitte mindestens einen eingeschalteten Teilnehmer wählen.',
    invalid_transport: 'Diese Verbindungsart gibt es nicht.',
    invalid_receipt: 'Diesen Lesestatus gibt es nicht.',
    own_message: 'Eine eigene Nachricht bestätigt man nicht.',
    own_participant: 'Das eigene Konto lässt sich hier nicht ändern.',
    invalid_participant: 'Dieser Teilnehmer kann keinen Schlüssel bekommen.',
    invalid_scopes: 'Bitte mindestens ein Recht wählen.',
    invalid_ttl: 'Die Gültigkeit muss zwischen 1 Stunde und 7 Tagen liegen.',
    token_limit: 'Dieser Teilnehmer hat schon zwei gültige Schlüssel. Bitte zuerst einen widerrufen.',
    token_inactive: 'Dieser Schlüssel gilt nicht mehr.',
    request_id_conflict: 'Diese Sendung wurde mit einem anderen Inhalt schon einmal geschickt.',
    invalid_settings: 'Bitte die Werte prüfen.',
    limit_too_high: 'Zu viele auf einmal angefragt.',
    team_bridge_failed: 'Das hat nicht geklappt. Details stehen im Fehlerprotokoll.',
    team_bridge_unavailable: 'Die Team-Brücke ist gerade nicht erreichbar. Details stehen im Fehlerprotokoll.',
    maintenance_mode: 'CoreAI wird gerade gewartet.',
    temporarily_unavailable: 'Die Team-Brücke ist gerade nicht erreichbar. Bitte später erneut versuchen.',
    invalid_reply: 'Die Nachricht, auf die geantwortet wird, gibt es in dieser Unterhaltung nicht.',
    invalid_request_id: 'Der Sendeschlüssel ist ungültig.',
    invalid_request: 'Die Anfrage ist ungültig.',
    unknown_field: 'Die Anfrage enthält ein unbekanntes Feld.',
    invalid_json: 'Die Anfrage ist kein gültiges JSON-Objekt.',
    request_too_large: 'Die Anfrage ist zu groß.',
    unsupported_media_type: 'Die Anfrage muss JSON sein.',
    method_not_allowed: 'Diese Anfrageart ist hier nicht erlaubt.',
    unknown_action: 'Diese Aktion gibt es nicht.',
    scope_missing: 'Dem Schlüssel fehlt dieses Recht.',
    too_many_attempts: 'Zu viele fehlgeschlagene Anmeldungen. Bitte später erneut versuchen.',
    account_locked: 'Das Konto ist gesperrt.',
    invalid_token: 'Der Schlüssel ist ungültig.',
    token_expired: 'Der Schlüssel ist abgelaufen.',
    token_revoked: 'Der Schlüssel wurde widerrufen.',
    invalid_audience: 'Diesen Einsatzbereich für einen Schlüssel gibt es nicht.',
    external_access_off: 'Der Zugang von außen ist nicht freigegeben. Der Inhaber gibt ihn in Admin Core nach der Sicherheitsprüfung frei.',
    security_check_failed: 'Die Sicherheitsprüfung ist nicht bestanden. Erst wenn alle Pflichtpunkte erfüllt sind, lässt sich der Zugang von außen freigeben.',
    network: 'Keine Verbindung zum Server.'
  };

  var ACTIONS = {
    status: 'Status abgefragt',
    threads_list: 'Unterhaltungen gelesen',
    messages_read: 'Nachrichten gelesen',
    message_send: 'Nachricht gesendet',
    receipt: 'Lesestatus gemeldet',
    thread_open: 'Unterhaltung eröffnet',
    thread_close: 'Unterhaltung geschlossen',
    participant_add: 'Teilnehmer angelegt',
    participant_on: 'Teilnehmer eingeschaltet',
    participant_off: 'Teilnehmer abgeschaltet',
    participant_state: 'Teilnehmer umgeschaltet',
    tokens_list: 'Schlüssel angesehen',
    token_issue: 'Schlüssel ausgestellt',
    token_rotate: 'Schlüssel ersetzt',
    token_revoke: 'Schlüssel widerrufen',
    token_use: 'Mit Schlüssel angemeldet'
  };

  var RESULTS = {ok: 'Ausgeführt', replayed: 'Wiederholt', refused: 'Abgelehnt'};

  var RECEIPTS = {sent: 'Ausstehend', delivered: 'Zugestellt', read: 'Gelesen', acknowledged: 'Bestätigt'};

  var TRANSPORTS = {session: 'Angemeldetes Konto', rest: 'REST-Schlüssel', mcp: 'MCP', internal: 'Intern', test: 'Testverbindung'};

  var SCOPES = {read: 'Lesen', write: 'Schreiben', confirm: 'Bestätigen'};

  var TOKEN_STATES = {active: 'Gültig', expired: 'Abgelaufen', revoked: 'Widerrufen', rotated: 'Ersetzt'};

  /* 0.9.56: the items of the security check before the access from outside is released
     (api/team_bridge_store.php): [text when it is met, text when it is not]. */
  var CHECKS = {
    https_address: ['Die Installation hat eine HTTPS-Adresse.',
      'Die Installation hat keine nutzbare HTTPS-Adresse. Sie steht in api/config.local.php (STU_PUBLIC_BASE_URL).'],
    account_ready: ['Das geöffnete Konto ist bereit.',
      'Die Brücke ist für kein Konto geöffnet, oder das Konto ist gesperrt oder im Sperrmodus.'],
    short_keys: ['Jeder gültige Schlüssel endet innerhalb von 7 Tagen.',
      'Mindestens ein gültiger Schlüssel gilt länger als 7 Tage. Bitte ihn auf der Seite Team-Brücke widerrufen.'],
    limits: ['Die Grenzen sind nicht lockerer als die Standardwerte.',
      'Mindestens eine Grenze ist lockerer als der Standardwert.'],
    request_https: ['Diese Seite kam über HTTPS.',
      'Diese Seite kam nicht erkennbar über HTTPS.'],
    request_host: ['Diese Seite kam über die Adresse der Installation.',
      'Diese Seite kam über eine andere Adresse als die der Installation.'],
    second_factor: ['Das geöffnete Konto meldet sich mit einem zweiten Faktor an.',
      'Das geöffnete Konto hat keinen zweiten Faktor. Empfohlen: Passkey oder Bestätigungscode in den Sicherheitseinstellungen.']
  };

  function pick(map, code) {
    var key = String(code || '');
    return Object.prototype.hasOwnProperty.call(map, key) ? map[key] : key;
  }

  /* A time from the server ("2026-12-07 09:15:30.123", the database's time, or ISO) the German way. */
  function when(value) {
    if (!value) return '';
    var text = String(value);
    var d = new Date(/^\d{4}-\d\d-\d\d \d/.test(text) ? text.replace(' ', 'T') : text);
    if (isNaN(d.getTime())) return '';
    return d.toLocaleDateString('de-DE', {day: '2-digit', month: '2-digit', year: 'numeric'}) + ', '
      + d.toLocaleTimeString('de-DE', {hour: '2-digit', minute: '2-digit'}) + ' Uhr';
  }

  root.CoreUITeamBridgeTexts = Object.freeze({
    reason: function (code) { return pick(REASONS, code); },
    action: function (code) { return pick(ACTIONS, code); },
    result: function (code) { return pick(RESULTS, code); },
    receipt: function (code) { return pick(RECEIPTS, code); },
    transport: function (code) { return pick(TRANSPORTS, code); },
    scope: function (code) { return pick(SCOPES, code); },
    tokenState: function (code) { return pick(TOKEN_STATES, code); },
    check: function (code, ok) {
      var key = String(code || '');
      return Object.prototype.hasOwnProperty.call(CHECKS, key) ? CHECKS[key][ok ? 0 : 1] : key;
    },
    when: when,
    codes: Object.freeze({reasons: Object.keys(REASONS), actions: Object.keys(ACTIONS), results: Object.keys(RESULTS),
      receipts: Object.keys(RECEIPTS), transports: Object.keys(TRANSPORTS), scopes: Object.keys(SCOPES), tokenStates: Object.keys(TOKEN_STATES),
      checks: Object.keys(CHECKS)})
  });
})(typeof window !== 'undefined' ? window : this);
