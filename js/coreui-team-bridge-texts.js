/* CoreAI: TCI Interface 0.9.54: the texts of the team bridge, shared by the page (team.html) and the
   Admin Core card (0.9.56: with the items of the security check; 0.9.57: and the connect page, connect.html). The server answers with codes (api/team_bridge_store.php, api/team_bridge_tokens.php,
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
    read_not_allowed: 'In dieser Unterhaltung darf dieser Teilnehmer nur schreiben.',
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
    // 0.9.57: the OAuth sign-in of MCP applications (api/team_bridge_oauth_store.php, api/team_bridge_oauth_server.php).
    invalid_code: 'Der Verbindungscode ist falsch, abgelaufen oder schon benutzt.',
    invite_limit: 'Für diesen Teilnehmer sind schon zwei Verbindungscodes offen. Bitte zuerst einen zurückziehen.',
    request_expired: 'Die Anmeldung hat zu lange gedauert. Bitte in der Anwendung neu beginnen.',
    request_invalid: 'Diese Anmeldung gilt nicht mehr. Bitte in der Anwendung neu beginnen.',
    scope_not_allowed: 'Die Anwendung fragt nach Rechten, die dieser Verbindungscode nicht gibt.',
    unknown_client: 'Diese Anwendung ist nicht zugelassen, oder ihr Beschreibungsdokument ließ sich nicht lesen. Der Inhaber trägt erlaubte Anwendungen in Admin Core unter Betrieb > Team-Brücke ein; unter Letzte Anmeldeversuche steht dort, was CoreAI gesehen hat.',
    unknown_callback: 'Die Rücksprungadresse dieser Anwendung ist nicht zugelassen. Der Inhaber prüft sie in Admin Core unter Betrieb > Team-Brücke, unter Letzte Anmeldeversuche.',
    no_request: 'Diese Seite wurde ohne Anmeldung geöffnet.',
    foreign_origin: 'Diese Anfrage kam nicht von CoreAI selbst.',
    not_available: 'Diese Installation bietet die Anmeldung für MCP-Anwendungen nicht an.',
    code: 'Mit Verbindungscode',
    refresh: 'Erneuert',
    token_reuse: 'Ein Code oder Erneuerungsschlüssel kam ein zweites Mal. Die Verbindung ist beendet.',
    invalid_grant: 'Code oder Erneuerungsschlüssel ungültig.',
    invalid_client: 'Die Anwendung hat sich nicht ausgewiesen.',
    invalid_scope: 'Unzulässige Rechte angefragt.',
    network: 'Keine Verbindung zum Server.'
  };

  var ACTIONS = {
    status: 'Status abgefragt',
    threads_list: 'Unterhaltungen gelesen',
    messages_read: 'Nachrichten gelesen',
    message_send: 'Nachricht gesendet',
    receipt: 'Lesestatus gemeldet',
    thread_open: 'Unterhaltung eröffnet',
    thread_update: 'Unterhaltung geändert',
    dot_reply: 'TCI-Antwort',
    thread_close: 'Unterhaltung geschlossen',
    participant_add: 'Teilnehmer angelegt',
    participant_on: 'Teilnehmer eingeschaltet',
    participant_off: 'Teilnehmer abgeschaltet',
    participant_state: 'Teilnehmer umgeschaltet',
    tokens_list: 'Schlüssel angesehen',
    token_issue: 'Schlüssel ausgestellt',
    token_rotate: 'Schlüssel ersetzt',
    token_revoke: 'Schlüssel widerrufen',
    token_use: 'Mit Schlüssel angemeldet',
    oauth_list: 'Verbindungen angesehen',
    oauth_invite: 'Verbindungscode erstellt',
    oauth_invite_revoke: 'Verbindungscode zurückgezogen',
    oauth_connect: 'Anwendung verbunden',
    oauth_token: 'Zugang angefordert',
    oauth_disconnect: 'Verbindung getrennt'
  };

  var RESULTS = {ok: 'Ausgeführt', replayed: 'Wiederholt', refused: 'Abgelehnt'};

  var RECEIPTS = {sent: 'Ausstehend', delivered: 'Zugestellt', read: 'Gelesen', acknowledged: 'Bestätigt'};

  var TRANSPORTS = {session: 'Angemeldetes Konto', rest: 'REST-Schlüssel', mcp: 'MCP-Anmeldung', internal: 'Intern', dot: 'Persönliche TCI', test: 'Testverbindung'};

  var SCOPES = {read: 'Lesen', write: 'Schreiben', confirm: 'Bestätigen'};

  var TOKEN_STATES = {active: 'Gültig', expired: 'Abgelaufen', revoked: 'Widerrufen', rotated: 'Ersetzt'};

  /* 0.9.57: connection codes and connections of the OAuth sign-in, the ways an application proves who it is,
     and why Admin Core could not use an application's description document. */
  var INVITE_STATES = {open: 'Offen', used: 'Benutzt', revoked: 'Zurückgezogen', expired: 'Abgelaufen'};

  var CONNECTION_STATES = {active: 'Aktiv', revoked: 'Getrennt', reuse: 'Beendet: zweite Verwendung', expired: 'Abgelaufen'};

  var AUTH_METHODS = {private_key_jwt: 'Signierte Zusicherung (private_key_jwt)', none: 'Nur PKCE, ohne Geheimnis'};

  var PROBLEMS = {
    document_unreadable: 'Das Beschreibungsdokument ließ sich nicht lesen: keine öffentliche HTTPS-Adresse, keine Antwort, kein JSON oder größer als 32 KiB.',
    document_other_client: 'Das Dokument nennt als client_id eine andere Adresse als die, unter der es liegt.',
    document_secret: 'Das Dokument enthält ein Geheimnis. CoreAI nimmt keine Anwendung mit geteiltem Geheimnis an.',
    document_incomplete: 'Dem Dokument fehlen client_name oder redirect_uris.',
    document_auth_method: 'Das Dokument nennt keine Anmeldeart, die CoreAI annimmt (private_key_jwt oder none).',
    document_keys: 'Für private_key_jwt braucht das Dokument RS256 und jwks_uri auf derselben Adresse wie das Dokument.',
    document_refused: 'Das Dokument wurde abgelehnt.'
  };

  /* 0.9.62: the last sign-in attempts (api/team_bridge_oauth_store.php): the step and its result. */
  var ATTEMPT_STEPS = {authorize: 'Anfrage', connect: 'Anmeldeseite', token: 'Zugang'};

  var ATTEMPT_RESULTS = {
    started: 'Angenommen, weiter zur Anmeldeseite',
    connected: 'Mit dem Verbindungscode verbunden',
    declined: 'Auf der Anmeldeseite abgelehnt',
    issued: 'Zugang ausgestellt',
    client_not_listed: 'Die Anwendung steht nicht in der Liste',
    document_refused: 'Das Beschreibungsdokument wurde abgelehnt',
    no_common_callback: 'Keine Rücksprungadresse steht in der Liste und im Dokument',
    callback_not_accepted: 'Diese Rücksprungadresse ist nicht zugelassen',
    invalid_request: 'Die Anfrage ist unvollständig oder falsch',
    invalid_target: 'Die Anwendung nennt eine andere MCP-Adresse',
    invalid_scope: 'Die Anwendung fragt nach einer unbekannten Berechtigung',
    unsupported_response_type: 'Diese Art der Anmeldung bietet CoreAI nicht an',
    access_denied: 'Der Zugang von außen ist nicht freigegeben',
    temporarily_unavailable: 'Die Team-Brücke ist angehalten',
    invalid_client: 'Die Anwendung wurde nicht erkannt, oder ihr Nachweis stimmt nicht',
    invalid_grant: 'Der Code oder der Erneuerungsschlüssel gilt nicht',
    unsupported_grant_type: 'Diese Art der Anfrage bietet CoreAI nicht an'
  };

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
    inviteState: function (code) { return pick(INVITE_STATES, code); },
    connectionState: function (code) { return pick(CONNECTION_STATES, code); },
    authMethod: function (code) { return pick(AUTH_METHODS, code); },
    problem: function (code) { return pick(PROBLEMS, code); },
    attemptStep: function (code) { return pick(ATTEMPT_STEPS, code); },
    attemptResult: function (code) { return pick(ATTEMPT_RESULTS, code); },
    isProblem: function (code) { return Object.prototype.hasOwnProperty.call(PROBLEMS, String(code || '')); },
    check: function (code, ok) {
      var key = String(code || '');
      return Object.prototype.hasOwnProperty.call(CHECKS, key) ? CHECKS[key][ok ? 0 : 1] : key;
    },
    when: when,
    codes: Object.freeze({reasons: Object.keys(REASONS), actions: Object.keys(ACTIONS), results: Object.keys(RESULTS),
      receipts: Object.keys(RECEIPTS), transports: Object.keys(TRANSPORTS), scopes: Object.keys(SCOPES), tokenStates: Object.keys(TOKEN_STATES),
      checks: Object.keys(CHECKS), inviteStates: Object.keys(INVITE_STATES), connectionStates: Object.keys(CONNECTION_STATES),
      authMethods: Object.keys(AUTH_METHODS), problems: Object.keys(PROBLEMS), attemptSteps: Object.keys(ATTEMPT_STEPS),
      attemptResults: Object.keys(ATTEMPT_RESULTS)})
  });
})(typeof window !== 'undefined' ? window : this);
