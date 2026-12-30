// P06: operational events live inline in CoreAI's normal chat answer.
// Events are supplied by the authenticated message history (or SSE), not a
// second per-message HTTP request. Never render model-authored HTML here.
(function () {
  'use strict';

  var STATES = {running:true,success:true,error:true,info:true};
  var KINDS = {run:true,model:true,tool:true,artifact:true,error:true,commentary:true};
  var DETAIL_LABELS = {
    model:'Core', job_id:'Job', exit_code:'Exitcode', duration_ms:'Laufzeit (ms)',
    error_type:'Fehlertyp', ollama_version:'Ollama-Version', file_name:'Datei', file_count:'Dateien', attempt:'Versuch',
    // #374 (0.9.47)
    goal_count:'Ziele',
    http_code:'HTTP', curl_errno:'Transportfehler', provider:'Anbindung', reason:'Grund', source:'Quelle', elapsed_ms:'Dauer (ms)',
    source_chars:'Quelltext (Zeichen)', eval_count:'Ausgabe-Tokens',
    prompt_eval_count:'Eingabe-Tokens', plan_version:'Planversion',
    step:'Planungsabschnitt', done_reason:'Core-Endgrund',
    content_chars:'Antworttext (Zeichen)', thinking_chars:'Denkstatus (Zeichen)',
    first_reply_chars:'Erste Antwort (Zeichen)',
    continuation_segments:'Fortsetzungen', response_bytes:'Antwort (Bytes)',
    discarded_tool_body_bytes:'Verworfener Marker (Bytes)',
    marker_incomplete:'Marker unvollständig',
    context_tokens:'Kontextfenster (Tokens)',
    knowledge_hits:'Treffer', knowledge_sources:'Quellen',
    steps:'Bildschritte gesamt', image_px:'Bildbreite (Pixel)',
    image_phase:'Letzte bestätigte Bildphase', image_encoder:'Text-Encoder',
    reference_count:'Referenzbilder', time_limit_s:'Bild-Zeitlimit (s)',
    elapsed_s:'Bild-Laufzeit (s)', peak_rss_mb:'Maximaler Bild-RAM (MB)',
    // 0.8.59: the web search's own report (api/console_web_search.php).
    blocked_engines:'Abweisende Suchmaschinen', search_provider:'Suchquelle',
    // #374 (0.9.25): the provider's own wait and context limit for a refused request (numbers only).
    retry_after_s:'Wartezeit des Anbieters (s)', provider_context_tokens:'Kontextfenster des Anbieters (Tokens)'
  };

  // #374 (0.9.25): why a request to the Core brought no answer, by its class (api/core_call_outcome.php).
  var CORE_CALL_FAILURES = {
    provider_rate_limited:'Der Anbieter meldet zu viele Anfragen. Ich sende die Anfrage nicht automatisch erneut.',
    provider_auth_refused:'Der Anbieter hat den API-Schlüssel abgelehnt. Ich sende die Anfrage nicht erneut.',
    provider_credentials_missing:'Für den gewählten externen Core ist kein lesbarer API-Schlüssel hinterlegt. Ich habe nichts gesendet.',
    provider_context_exceeded:'Die Anfrage passt nicht in das Kontextfenster des Anbieters. Ich sende sie nicht gekürzt erneut.',
    provider_http_error:'Der Anbieter hat die Anfrage mit einem HTTP-Fehler abgelehnt. Ich sende sie nicht erneut.',
    provider_error:'Der Anbieter hat statt einer Antwort einen Fehler gemeldet. Ich sende die Anfrage nicht erneut.',
    core_timeout:'Mein Core hat zu lange nicht geantwortet. Ich starte die Anfrage nicht automatisch neu.',
    transport_error:'Die Verbindung zu meinem Core ist fehlgeschlagen. Ich starte die Anfrage nicht automatisch neu.',
    model_queue_timeout:'Mein Core war die ganze Wartezeit über belegt. Ich habe die Anfrage nicht gesendet.',
    output_incomplete:'Die Antwort meines Cores kam nicht vollständig an. Ich starte sie nicht automatisch neu.',
    output_filtered:'Ein Inhaltsfilter hat meine Antwort zurückgehalten. Ich sende die Anfrage nicht erneut.'
  };
  // #374 (0.9.25): why the external Core chosen in the Core menu does not answer this turn.
  var EXTERNAL_UNAVAILABLE = {
    provider_credentials_missing:'Für den gewählten externen Core ist kein lesbarer API-Schlüssel hinterlegt. Ich antworte mit dem Standard-Core.',
    provider_not_ready:'Der externe Adapter ist ausgeschaltet oder unvollständig eingerichtet. Ich antworte mit dem Standard-Core.',
    core_not_offered:'Der Anbieter bietet den gewählten externen Core nicht mehr an. Ich antworte mit dem Standard-Core.',
    core_not_released:'Der gewählte externe Core ist für dieses Konto nicht freigegeben. Ich antworte mit dem Standard-Core.'
  };

  // Bounded shape reasons of an unreadable tool reply (never model text).
  var TOOL_SHAPES = {
    multiple_tool_blocks:'mehrere Werkzeugblöcke in einer Antwort',
    tool_marker_in_code_fence:'Werkzeugblock in einem Codeblock',
    tool_block_unclosed:'schließender Marker fehlt',
    tool_markers_mismatched:'Marker passen nicht zusammen',
    tool_name_unknown:'unbekanntes Werkzeug',
    tool_body_too_short:'Inhalt zu kurz',
    tool_text_around_block:'Text mit Klammern oder Code um den Block',
    tool_marker_without_block:'Marker ohne Werkzeugblock'
  };

  // 0.8.15: what a refused work decision looked like (api/console_task_control.php, never model text).
  // #374 (0.9.46): why a project run stopped without a confirmed end, in my words. The live test showed the server's
  // code in the sentence ("Grund: task_completion_unverified"); the code stays in the step's details.
  var UNCONFIRMED_END = {
    task_completion_unverified:'Ich wollte den Auftrag abschließen, aber sein Abschluss ist nicht nachgewiesen: Es fehlen '
      + 'festgelegte Ziele oder ihre Nachweise. Deshalb unterbreche ich ihn, statt ihn als erledigt zu melden.',
    task_prose_unverified:'Ich habe geantwortet, ohne den Abschluss mit geprüften Schritten zu belegen. Deshalb unterbreche '
      + 'ich den Auftrag, statt ihn als erledigt zu melden.',
    task_blocked:'Mich blockiert etwas, das ich nicht selbst lösen kann. Deshalb unterbreche ich den Auftrag und nenne dir den Grund.',
    task_decision_invalid:'Meine Antwort war kein verwertbarer nächster Arbeitsschritt. Deshalb unterbreche ich den Auftrag, '
      + 'statt ihn als erledigt zu melden.'
  };
  var DECISION_SHAPES = {
    empty:'eine leere Antwort',
    prose_only:'nur Text ohne Werkzeugmarker und ohne Steuerblock',
    block_unclosed:'ein Steuerblock ohne passenden Abschluss-Marker',
    block_multiple:'mehrere oder vermischte Steuerblöcke',
    block_empty:'ein leerer Steuerblock',
    block_and_tool:'ein Steuerblock zusammen mit einem Werkzeugmarker',
    marker_unknown:'ein unbekannter Steuermarker',
    marker_malformed:'ein Steuermarker ohne gültige eckige Klammern',
    // 0.8.17
    tool_unclosed:'ein Werkzeugblock ohne Schlussmarker',
    command_multiline:'ein mehrzeiliger AUSFUEHREN-Aufruf',
    output_truncated:'eine an der Ausgabegrenze abgeschnittene Antwort',
    // #374 (0.9.47): a reply to the request for the plan that wanted to finish instead.
    done:'eine Abschlussmeldung'
  };

  var IMAGE_PHASES = {
    load:'Modellgewichte laden', text:'Bildbeschreibung verarbeiten',
    sampling:'Bild berechnen', decode:'Bildpixel dekodieren',
    done:'Bild abgeschlossen'
  };
  var IMAGE_FAILURES = {
    image_loading:'Die Bildgewichte werden noch geladen.',
    image_unreachable:'Der Bilddienst ist nicht erreichbar.',
    image_unavailable:'Der Bilddienst meldet sich nicht als bereit.',
    image_busy:'Der Bilddienst war bereits beschäftigt.',
    model_queue_timeout:'Die Warteschlange wurde nicht rechtzeitig frei.',
    image_memory:'Der verfügbare Arbeitsspeicher reicht nicht aus.',
    image_timeout:'Der Bildauftrag hat das erlaubte Zeitlimit überschritten.',
    image_worker_timeout:'Der Bildprozess hat sein Zeitlimit erreicht.',
    image_worker_exit:'Der Bildprozess wurde vorzeitig beendet.',
    image_worker_exception:'Der Bildprozess hat einen technischen Ausnahmefehler gemeldet.',
    image_png_missing:'Der Bildprozess endete ohne eine gültige Bilddatei.',
    image_png_invalid:'Die gelieferte PNG-Datei hat die technische Prüfung nicht bestanden.',
    image_job_lost:'Der Bildauftrag wurde beim Bilddienst nicht mehr gefunden.',
    storage_full:'Für das Bild ist nicht genügend Speicherplatz im Benutzerkonto frei.',
    storage_failed:'Das Bild konnte nicht dauerhaft gespeichert werden.',
    bad_prompt:'Die Bildbeschreibung ist leer, zu lang oder ungültig.',
    bad_size:'Die angeforderte Bildgröße ist nicht verfügbar.',
    bad_reference:'Die Bildreferenz ist ungültig.',
    reference_unavailable:'Mindestens ein benötigtes Referenzbild ist nicht verfügbar.',
    license_accept_required:'Die erforderliche Modelllizenz wurde für dieses Konto noch nicht bestätigt.',
    pgen_magic_unavailable:'pGen Engine Magic wird vorbereitet oder ist noch nicht bereit.',
    pgen_loading:'Das ausgewählte pGen-Bildmodell wird gerade vorbereitet.',
    pgen_unavailable:'Das ausgewählte Bildmodell ist nicht verfügbar.',
    guest_image_limit_reached:'Das tägliche Bildkontingent ist aufgebraucht.',
    guest_image_disabled:'Die Bildgenerierung für Gäste ist deaktiviert.',
    guest_image_quota_unavailable:'Das Gast-Bildkontingent konnte nicht geprüft werden.',
    cancelled:'Der Bildauftrag wurde abgebrochen.'
  };

  // 0.8.34: why a finished image could not be kept (api/image_gen.php, coreui_image_store_failed).
  var STORAGE_CAUSES = {
    image_dir_missing:'Der Bildordner auf dem Server fehlt und konnte nicht angelegt werden.',
    image_dir_not_writable:'Der Webserver darf nicht in den Bildordner auf dem Server schreiben.',
    image_write_failed:'Die Bilddatei konnte nicht vollständig auf den Server geschrieben werden.',
    media_insert_failed:'Der Eintrag des Bildes in der Datenbank ist fehlgeschlagen.'
  };

  // 0.8.59: the search names the engines that refused it and says when Wikipedia answered
  // directly, instead of a bare "no hits" (operator, 04.12.2026: every engine blocked).
  var ENGINE_NAMES = {brave:'Brave',duckduckgo:'DuckDuckGo',google:'Google',google_cse:'Google CSE',
    startpage:'Startpage',bing:'Bing',qwant:'Qwant',mojeek:'Mojeek',yahoo:'Yahoo',presearch:'Presearch',
    wikipedia:'Wikipedia',wikidata:'Wikidata',yandex:'Yandex',seznam:'Seznam',yep:'Yep',mwmbl:'Mwmbl',
    wiby:'Wiby',ecosia:'Ecosia'};
  var BLOCK_REASONS = {captcha:'CAPTCHA',too_many_requests:'zu viele Anfragen',access_denied:'Zugriff verweigert',
    timeout:'keine Antwort',suspended:'nach CAPTCHA pausiert',error:'Fehler'};
  function blockedEngines(value) {
    return String(value || '').split('/').map(function (part) {
      var m = /^([a-z0-9_]{1,30}):([a-z_]{1,20})$/.exec(part);
      if (!m || !BLOCK_REASONS[m[2]]) return '';
      var name = ENGINE_NAMES[m[1]] || (m[1].charAt(0).toUpperCase() + m[1].slice(1).replace(/_/g, ' '));
      return name + ' (' + BLOCK_REASONS[m[2]] + ')';
    }).filter(Boolean).join(', ');
  }
  // 0.8.79: a free fallback (Tavily, Ollama's web search) answered in SearXNG's place.
  var FREE_FALLBACKS = {tavily:'Tavily', ollama:'die Ollama-Websuche'};
  function webSearchNote(meta) {
    var hits = Number(meta.knowledge_hits) > 0;
    var wiki = meta.search_provider === 'wikipedia';
    var free = FREE_FALLBACKS[meta.search_provider] || '';
    var blocked = blockedEngines(meta.blocked_engines);
    var cause = meta.reason === 'research_search_backend_unavailable' ? 'Der Websuchdienst ist gerade nicht erreichbar.'
      : blocked ? 'Die Suchmaschinen haben die Suche abgewiesen: ' + blocked + '.' : '';
    if (hits) {
      if (free) return (cause ? cause + ' ' : '') + 'Ich habe über ' + free + ' gesucht und prüfe die Treffer.';
      if (wiki) return (cause ? cause + ' ' : '') + 'Ich habe direkt in Wikipedia nachgeschlagen und prüfe die Artikel.';
      return (cause ? cause + ' ' : '') + 'Ich habe Suchtreffer gefunden und prüfe ihre Angaben (Websuche).';
    }
    if (cause) return cause + (wiki ? ' Auch Wikipedia hatte keinen passenden Artikel.' : '');
    return 'Die Websuche hat keine verwertbaren Treffer geliefert.' + (wiki ? ' Auch Wikipedia hatte keinen passenden Artikel.' : '');
  }
  function imageFailureNote(event) {
    var meta = event.meta || {};
    var code = String(meta.reason || '');
    var note = IMAGE_FAILURES[code] || 'Der Bildauftrag ist fehlgeschlagen; der Dienst hat keinen genauer klassifizierbaren Grund geliefert.';
    if (code === 'image_worker_exit' && /^\d{1,3}$/.test(String(meta.exit_code || ''))) {
      note += ' Exitcode: ' + meta.exit_code + '.';
    }
    if (code === 'image_worker_exception' && meta.error_type) {
      note += ' Fehlerklasse: ' + meta.error_type + '.';
    }
    if (code === 'storage_failed' && STORAGE_CAUSES[meta.error_type]) {
      note += ' ' + STORAGE_CAUSES[meta.error_type];
    }
    var last = IMAGE_PHASES[meta.image_phase];
    if (last) {
      note += ' Zuletzt bestätigt: ' + last;
      if (meta.image_phase === 'sampling' && Number(meta.steps) > 0) {
        note += ' (Schritt ' + Math.max(0, Number(meta.step) || 0)
          + ' von ' + Number(meta.steps) + ')';
      }
      note += '.';
    }
    return note + ' Ein fertiges Bild wurde nicht bestätigt.';
  }

  // Das ist ein oeffentliches, aus bestaetigten Arbeitsereignissen
  // abgeleitetes Protokoll, nicht das private interne Modell-Reasoning.
  // Unbekannte Ereignisse erhalten keine erfundene Erklaerung.
  function workNote(event) {
    if (!event) return '';
    if (event.kind === 'commentary') {
      var note = event.meta.public_note || '';
      if (event.meta.source === 'agent_loop' && /^Ich suche nach:\s*/.test(note)) {
        return 'Ich prüfe dazu aktuelle Quellen und gleiche die Ergebnisse ab.';
      }
      return note;
    }
    if (event.meta.source === 'image' && /^Bild: /.test(event.title)) {
      var phase = String(event.meta.reason || '').replace(/^image_/, '');
      var phaseName = IMAGE_PHASES[phase];
      if (phaseName) return 'Ich bearbeite das Bild. Bestätigte Phase: ' + phaseName
        + (phase === 'sampling' && Number(event.meta.steps) > 0
          ? ', Schritt ' + Math.min(Number(event.meta.steps), Math.max(0, Number(event.meta.step) || 0))
            + ' von ' + Number(event.meta.steps) : '') + '.';
    }
    var file = event.meta.file_name ? '„' + event.meta.file_name + '“' : 'die angeforderte Datei';
    var windowSize = Number(event.meta.context_tokens) > 0
      ? ' (' + Number(event.meta.context_tokens) + ' Tokens)' : '';
    if (event.meta.reason === 'context_window_full' && event.state !== 'success') {
      return 'Mein Kontextfenster war ausgeschöpft' + windowSize + '. Auftrag, Denkphase und Antwort '
        + 'passten nicht gemeinsam hinein, deshalb endete die Ausgabe vorzeitig.';
    }
    // 0.6.22: older runs recorded one open step per part; they read like the new single step.
    if (/^Core schreibt die Aufnahme mit/.test(event.title)) return workNote({kind: event.kind, state: event.state,
      title: 'Aufnahme wird mitgeschrieben', meta: event.meta});
    switch (event.title) {
      case 'Anhang wird angesehen':
        return 'Ich sehe mir den Anhang an. Bilder, Videos und PDF-Seiten verarbeite ich über meinen Bildpfad.';
      case 'Aufnahme wird angehoert':
        return 'Ich höre mir deine Stimmsequenz an. Längere Sequenzen verarbeite ich in Abschnitten von höchstens 60 Sekunden.';
      case 'Aufnahme wird mitgeschrieben':
        return 'Ich erstelle zuerst eine Mitschrift deiner Stimmsequenz, damit ich auf deine aktuelle Nachricht eingehen kann. '
          + 'Die Mitschrift erscheint anschließend unter deiner Stimmsequenz.';
      case 'Tonspur wird mitgeschrieben':
        return 'Ich schreibe zuerst mit, was im Video gesprochen wird, und höre mir danach Bilder und Ton zusammen an. '
          + 'Die Mitschrift erscheint anschließend unter dem Video.';
      case 'Privates Wissen durchsucht':
        return Number(event.meta.knowledge_hits) > 0
          ? 'Ich habe in deinem hochgeladenen Wissen (RAG-Lite) gesucht und '
            + Number(event.meta.knowledge_hits) + ' passende Abschnitte aus '
            + Number(event.meta.knowledge_sources || 1) + ' Quelle(n) gefunden'
            + (event.meta.reason === 'followup_context' ? ', anhand des bisherigen Gesprächs' : '') + '.'
          : 'Ich habe in deinem hochgeladenen Wissen (RAG-Lite) gesucht, aber keinen passenden Abschnitt gefunden.';
      // 0.8.39: a question about CoreAI itself found its answer in Mara's handbook.
      case 'CoreAI-Handbuch nachgeschlagen':
        return 'Ich habe in meinem CoreAI-Handbuch nachgeschlagen und '
          + (Number(event.meta.knowledge_hits) === 1 ? 'einen passenden Abschnitt' : Number(event.meta.knowledge_hits) + ' passende Abschnitte')
          + ' zu deiner Frage gefunden.';
      case 'Kontextfenster ermittelt':
        return 'Mir steht ein Kontextfenster' + windowSize + ' zur Verfügung. Ich teile Auftrag '
          + 'und Plan pro Datei so zu, dass Platz für den eigentlichen Quelltext bleibt.';
      case 'Projektdateien geplant':
        return Array.isArray(event.meta.file_list) && event.meta.file_list.length
          ? 'Ich erstelle ' + event.meta.file_list.length + ' Dateien und prüfe jede einzeln: '
            + event.meta.file_list.join(', ') + '.'
          : 'Ich erstelle die Projektdateien einzeln und prüfe jede, bevor daraus ein ZIP entsteht.';
      case 'Werkzeugantwort nicht lesbar':
        return 'Meine Werkzeugantwort hatte eine Form, die ich nicht sicher auswerten kann'
          + (TOOL_SHAPES[event.meta.reason] ? ' (' + TOOL_SHAPES[event.meta.reason] + ')' : '')
          + '. Daraus führe ich nichts aus.';
      // 0.8.17: a turn with attached files has no plan or build tool; the answer stays text.
      // 0.8.30: the same tool block chosen in the reply and in its correction.
      case 'Werkzeugblock nach Korrektur bestaetigt':
        return 'Ich habe zweimal dasselbe Werkzeug gewählt. Ich führe den Werkzeugblock aus; der Text darum gehört nicht dazu.';
      case 'Werkzeugmarker ohne Werkzeug in diesem Zug entfernt':
        return 'Mit angehängten Dateien nutze ich in diesem Zug kein Plan- oder Bauwerkzeug. '
          + 'Meine Antwort steht deshalb als Text da; gespeichert oder gebaut habe ich nichts.';
      case 'Arbeitsabschluss auf gepruefte Werkzeugschritte gestuetzt':
      case 'Antwort ohne Steuerblock auf gepruefte Werkzeugschritte gestuetzt':
        return 'Ein Antwortentwurf stützt sich auf bestätigte Werkzeugschritte. Ob die Antwort gespeichert wurde, steht im folgenden Schritt.';
      // 0.8.17: a read-only tool that repeated itself leaves the run; the project work goes on.
      case 'Werkzeug fuer diesen Auftrag beendet: drei ergebnislose Wiederholungen':
        return 'Drei Versuche mit diesem Werkzeug haben keinen neuen Fortschritt gebracht. Ich arbeite mit dem vorhandenen Stand weiter.';
      case 'Werkzeug fuer diesen Auftrag beendet: dreimal dasselbe Ergebnis':
        return 'Dieses Werkzeug hat dreimal dasselbe Ergebnis geliefert. Ich nutze es in diesem Auftrag '
          + 'nicht mehr und arbeite mit dem vorhandenen Stand weiter.';
      case 'Werkzeugantwort wird einmal korrigiert':
        return 'Ich schreibe die Werkzeugantwort einmal in der vorgesehenen Form neu.';
      case 'Werkzeugantwort korrigiert':
        return 'Die korrigierte Antwort ist eindeutig. Ich setze sie jetzt um.';
      case 'Korrektur nicht lesbar':
        return 'Auch die Korrektur war nicht eindeutig'
          + (TOOL_SHAPES[event.meta.reason] ? ' (' + TOOL_SHAPES[event.meta.reason] + ')' : '')
          + '. Deshalb starte ich keine Aktion.';
      case 'Unvollstaendiger Python-Code nicht ausgefuehrt':
        return 'Mein Python-Skript wurde beim Schreiben abgeschnitten. Ich führe es deshalb nicht aus '
          + 'und behaupte keine Datei.';
      case 'Auftrag gestartet':
        return 'Ich übernehme den Auftrag und beginne mit den notwendigen Prüfungen.';
      case 'Kontext vorbereitet':
        return 'Ich habe den Kontext vorbereitet. Als Nächstes prüfe ich, welche Antwort oder Werkzeugaktion erforderlich ist.';
      case 'Modellstream vorbereitet':
        return 'Ich bereite meine Antwort vor. Sie ist noch nicht fertig.';
      case 'Modellstream gestartet':
      case 'Modellaufruf gestartet':
        return 'Ich bearbeite deine Anfrage.';
      case 'Modellstream abgeschnitten':
        return 'Meine Ausgabe endete vorzeitig. Ich kann nur den bestätigten Text weiterverwenden.';
      case 'Modellstream empfangen':
        return event.meta.reason === 'output_truncated'
          ? 'Meine Ausgabe ist unvollständig. Ich prüfe, ob ich sie sicher fortsetzen kann.'
          : 'Meine Antwort ist eingetroffen. Ich prüfe jetzt, ob sie vollständig und für den Auftrag verwendbar ist.';
      case 'Modellstream fehlgeschlagen':
        // #374 (0.9.25): a refused stream names its class (HTTP 429, refused or missing key, ...).
        if (Object.prototype.hasOwnProperty.call(CORE_CALL_FAILURES, event.meta.reason)) return CORE_CALL_FAILURES[event.meta.reason];
        return 'Ich konnte meine Antwort nicht vollständig abschließen. Ich prüfe die Ursache.';
      case 'Modellaufruf ohne Antwort':
        return 'Ich konnte meine Antwort nicht vollständig abschließen. Ich prüfe die Ursache.';
      // #374 (0.9.25): a request inside the work that brought no answer, and the run it ended.
      case 'Anfrage an den Core fehlgeschlagen':
        return Object.prototype.hasOwnProperty.call(CORE_CALL_FAILURES, event.meta.reason)
          ? CORE_CALL_FAILURES[event.meta.reason]
          : 'Meine Anfrage an den Core brachte keine Antwort. Ich sende sie nicht automatisch erneut.';
      case 'Auftrag nach fehlgeschlagener Anfrage an den Core unterbrochen':
        return 'Die Aufgabe ist nicht abgeschlossen. Die Ursache steht im Schritt darüber; bisherige Ergebnisse bleiben erhalten.';
      case 'Externer Core nicht verfuegbar, Standard-Core antwortet':
        return Object.prototype.hasOwnProperty.call(EXTERNAL_UNAVAILABLE, event.meta.reason)
          ? EXTERNAL_UNAVAILABLE[event.meta.reason]
          : 'Der gewählte externe Core ist gerade nicht verfügbar. Ich antworte mit dem Standard-Core.';
      case 'Kurze Werkzeugentscheidung nicht bestaetigt':
        return 'Ich konnte die Werkzeugentscheidung nicht sicher bestätigen. Deshalb starte ich keinen unbelegten Projektbau.';
      case 'Mara hat die Umsetzung des gespeicherten Plans gewaehlt':
        return 'Ich setze den bereits gespeicherten Projektplan um. Zuerst prüfe ich die Freigabe und die benötigten Quelldateien.';
      case 'Mara hat ein natives Werkzeug angefordert':
      case 'Mara hat selbst den Projekt-Writer aufgerufen':
        return 'Ich habe eine Werkzeugaktion gewählt und prüfe vor der Ausführung die Freigabe sowie den passenden Ausführungsweg.';
      case 'Freigegebenes Webprojekt im Quelltextmodus gestartet':
        return 'Der Projektbau ist freigegeben. Ich erstelle und prüfe die Quelldateien einzeln; erst danach darf daraus ein ZIP entstehen.';
      case 'Homepage-Projektdateien erkannt':
        return 'Die Dateistruktur ist erkannt. Ich lasse die erforderlichen Quelldateien einzeln erzeugen und verifizieren.';
      case 'Einzeldatei angefordert':
      case 'Fehlende Quelldatei angefordert':
        return 'Ich fordere ' + file + ' an. Sie fehlt noch als bestätigte Quelldatei und muss vor der ZIP-Ausgabe geprüft werden.';
      case 'Quelldatei wird erzeugt':
        return 'Ich lasse ' + file + ' erzeugen. Ob der Inhalt verwendbar ist, steht erst nach der Prüfung fest.';
      case 'Quelldatei empfangen':
        return 'Ich habe ' + file + ' als gültige Quelle erhalten. Für das fertige Projekt müssen auch alle übrigen Dateien bestätigt sein.';
      case 'Quelldatei erkannt':
        return 'Ich habe ' + file + ' erfasst. Für das ZIP wird anschließend die vollständige Dateiliste geprüft.';
      // #374 (0.9.48): a checked build file is saved in the project at once, or the reason it is not.
      case 'Datei im Projekt gespeichert':
        if (event.meta.reason === 'build_file_unchanged') {
          return 'In deinem Projekt steht ' + file + ' bereits mit genau diesem Inhalt.';
        }
        return 'Ich habe ' + file + ' sofort in deinem Projekt gespeichert. Die Datei bleibt erhalten, auch wenn der Auftrag später abbricht.';
      case 'Datei nicht im Projekt gespeichert':
        if (/^(?:no_checkpoint|tool_checkpoint_conflict|task_step_closed)$/.test(String(event.meta.reason || ''))) {
          return 'Ich habe ' + file + ' nicht in deinem Projekt gespeichert. Ich konnte diesen Schritt nicht sicher vormerken, deshalb überschreibe ich nichts.';
        }
        if (/^(?:project_full|storage_full)$/.test(String(event.meta.reason || ''))) {
          return 'Ich habe ' + file + ' nicht in deinem Projekt gespeichert. Der Speicher des Projekts ist voll.';
        }
        return 'Ich habe ' + file + ' nicht in deinem Projekt gespeichert. Den Grund findest du in den Details.';
      case 'Quelldatei nicht lesbar':
      case 'Quelldatei ausgeblieben':
        if (event.meta.reason === 'model_output_truncated'
            && Number(event.meta.source_chars) === 0) {
          return 'Ich habe für ' + file + ' noch keinen sichtbaren Quelltext erzeugt. Ich kann daraus keine Datei bestätigen; im Detail stehen Ausgabe- und Denkstatus-Längen.';
        }
        return 'Für ' + file + ' fehlt noch ein nutzbares Ergebnis. Ich prüfe den Fehlergrund; ein fertiges Dateipaket kann ich damit nicht bestätigen.';
      case 'JavaScript-Ausgabe fortgesetzt':
      case 'Fehlender JavaScript-Teil wird erzeugt':
      case 'Quelldatei-Ausgabe fortgesetzt':
      case 'Fehlender Quelltext-Teil wird erzeugt':
        return 'Die Quelldatei war noch nicht vollständig. Ich lasse den fehlenden Abschnitt ergänzen, statt die bisherige Quelle zu verwerfen.';
      case 'JavaScript-Teil empfangen':
      case 'Quelltext-Teil empfangen':
        return 'Der zusätzliche Quelltextabschnitt ist eingetroffen. Jetzt muss die zusammengesetzte Datei nochmals geprüft werden.';
      case 'JavaScript-Fortsetzung unbrauchbar':
      case 'Quelldatei-Fortsetzung unbrauchbar':
        return 'Die ergänzte Quelldatei ist nicht verwendbar. Ich kann diese Quelle noch nicht als vollständig bestätigen.';
      case 'Projektquellen vollstaendig':
        return 'Alle angeforderten Quelltexte sind vorhanden. Als Nächstes muss das Dateipaket erstellt und sein Ergebnis geprüft werden.';
      case 'Projektquellen unvollstaendig':
      case 'Dateipaket unvollstaendig':
        return 'Mir fehlen noch gültige Projektdateien. Ich liefere deshalb kein unvollständiges ZIP als fertiges Ergebnis aus.';
      case 'Projektmanifest nicht nutzbar':
        return 'Der freigegebene Auftrag enthält noch kein gültiges Dateimanifest. Ohne dieses starte ich keinen unsicheren Build.';
      case 'Projektdateien konnten nicht gepackt werden':
        return 'Die Quelldateien konnten nicht sicher verpackt werden. Ich muss erst den gemeldeten Grund klären.';
      case 'Websuche gestartet':
        return 'Ich suche im Web nach passenden Quellen (Websuche).';
      case 'Websuche beendet':
        return webSearchNote(event.meta);
      case 'Webquelle gefunden':
        return '';
      case 'Browserauftrag eingereiht':
        return 'Web wird durchsucht.';
      case 'Python-Job eingereiht':
        return 'Ich habe den Auftrag an den isolierten Python-Worker übergeben. Die Ausführung ist noch nicht bestätigt.';
      case 'Python-Ausfuehrung beendet':
        return 'Der Python-Worker ist erfolgreich fertig. Jetzt muss ich noch prüfen, welche Dateien wirklich registriert wurden.';
      case 'Python-Ausfuehrung fehlgeschlagen':
        return 'Der Python-Job ist fehlgeschlagen' + (event.meta.error_type ? ' (' + event.meta.error_type + ')' : '') + '. Ich prüfe die Diagnose, bevor ich eine Dateiausgabe behaupte.';
      case 'Python-Zeitlimit erreicht':
      case 'Dateiworker nicht erreichbar':
        return 'Der Dateiauftrag konnte nicht bestätigt abgeschlossen werden. Die Ausgabe darf daher nicht als fertig gelten.';
      case 'Korrekturversuch vorbereitet':
      case 'Dateiwerkzeug erneut angefordert':
      case 'Dateicode erneut angefordert':
        return 'Das erste Ergebnis hat noch nicht gereicht. Ich starte einen gezielten weiteren Versuch und prüfe das neue Ergebnis getrennt.';
      case 'Downloaddateien gesichert':
      case 'Reparierte Dateien gesichert':
        return 'Die erzeugten Dateien wurden als Downloads gesichert. Jetzt kann ich die bestätigten Ergebnisse ausliefern.';
      case 'Dateiregistrierung fehlgeschlagen':
      case 'Dateipaket nicht bereitgestellt':
      case 'Keine Downloaddatei bestaetigt':
        return 'Die Dateiübernahme wurde nicht bestätigt. Ich darf deshalb keinen funktionierenden Download versprechen.';
      case 'Markdown-Projektplan gespeichert':
      case 'Markdown-Projektplan abgeschlossen':
        return 'Ich habe die Projektplanung gespeichert. Bei der Umsetzung kann ich auf dieser Fassung aufbauen.';
      case 'Markdown-Planungsabschnitt gesichert':
        return 'Ich habe den bisherigen Planungsstand gesichert. Für einen fertigen Plan sind noch weitere Abschnitte erforderlich.';
      case 'Antwort blieb nach Fortsetzung unvollstaendig':
        return 'Meine Antwort ist trotz Fortsetzung noch unvollständig. Der vorhandene Teil bleibt erhalten; er ist kein bestätigter Abschluss.';
      case 'Modellstream unvollstaendig':
        if (event.meta.reason === 'provider_refused') {
          return 'Mein Core hat die Anfrage mit einem Fehler beendet. Ich starte sie nicht automatisch erneut.';
        }
        return 'Meine Antwortübertragung war unvollständig. Ich prüfe den Werkzeug- oder Ersatzweg, ohne den Abbruch zu verschweigen.';
      case 'Antwort gespeichert':
        return 'Die Antwort ist im privaten Verlauf gesichert. Die einzelnen Schritte bleiben im Verlauf verfügbar.';
      case 'Teilergebnis: es fehlt noch etwas':
        return 'Ich habe nicht alles herausgefunden. Im Chat steht, was noch fehlt.';
      case 'Abschluss nach sechs Aenderungen derselben Datei angefordert':
        return 'Ich habe dieselbe Datei jetzt sechsmal geändert. Ich prüfe, ob der Auftrag erfüllt ist, statt sie weiter umzubauen.';
      case 'Lauf nach zehn Aenderungen derselben Datei pausiert':
        return 'Ich habe dieselbe Datei zehnmal geändert, ohne fertig zu werden. Ich pausiere hier mit einem Zwischenstand; alle Änderungen bleiben gespeichert.';
      case 'Wiederholte Dateiänderung ohne Speicherung gestoppt':
        return 'Meine Änderung an dieser Datei passte zweimal nicht zum gespeicherten Stand. Ich höre hier auf, statt weiter zu raten; der gespeicherte Stand bleibt erhalten.';
      case 'Auftrag auf Wunsch abgebrochen':
        return 'Der Auftrag wurde auf Wunsch abgebrochen. Ich starte keine weitere Ausführung.';
      // 0.8.47: "Ich prüfe es jetzt mit mariadb --version." without the marker that runs it.
      case 'Angekuendigter Befehl ohne Marker':
        return 'Ich habe einen Befehl angekündigt, ohne ihn auszuführen. Ich setze jetzt den passenden Werkzeugaufruf, '
          + 'statt den Befehl aus meinem Text zu erraten.';
      case 'Befehl nach Rueckfrage angefordert':
        return 'Ich habe den Werkzeugaufruf nachgereicht. Der Befehl läuft jetzt in der Arbeitsumgebung.';
      case 'Angekuendigter Befehl blieb ohne Marker':
        return 'Auch im zweiten Anlauf kam kein gültiger Werkzeugaufruf. Ich habe nichts ausgeführt und sage das in meiner Antwort.';
      case 'Erste Antwort nicht als Arbeitsschritt uebernommen':
        return 'Meine erste Antwort war kein Schritt, den ich direkt ausführen kann. Ich bereite sie mit dem vollen Kontext neu vor.';
      // #374 (0.8.49): a check that failed in a run with changed files has to pass again before the end.
      case 'Offene Pruefung vor dem Abschluss':
        return 'Eine Prüfung ist nach einer Änderung fehlgeschlagen und seitdem nicht bestanden. Bevor ich abschließe, '
          + 'führe ich sie erneut aus oder nenne, was mich blockiert.';
      case 'Offene Pruefung wird erneut ausgefuehrt':
        return 'Ich führe die offene Prüfung jetzt erneut aus. Erst wenn sie bestanden ist, gilt der Auftrag als abgeschlossen.';
      // #374 (0.9.43): goals I fixed for the task still have no current proof when I want to finish.
      case 'Offene Auftragsziele vor dem Abschluss':
        return 'Für einige der Ziele, die ich für diesen Auftrag festgelegt habe, fehlt noch der Nachweis. Bevor ich abschließe, '
          + 'hole ich ihn oder nenne, was mich blockiert.';
      case 'Fehlender Nachweis wird geholt':
        return 'Ich hole jetzt den fehlenden Nachweis. Erst wenn alle Ziele nachgewiesen sind, gilt der Auftrag als abgeschlossen.';
      // #374 (0.9.44): a run that changed project files has no goals yet when I want to finish.
      case 'Auftragsziele fehlen vor dem Abschluss':
        return 'Ich habe Projektdateien geändert, aber noch nicht festgelegt, welche Ergebnisse ich prüfen muss. Bevor ich '
          + 'abschließe, lege ich die Ziele fest oder nenne, was mich blockiert.';
      case 'Auftragsziele werden nachgereicht':
        return 'Ich lege jetzt die Ziele des Auftrags fest. Erst wenn sie nachgewiesen sind, gilt der Auftrag als abgeschlossen.';
      // #374 (0.9.47): my reply to that request held no goals (its form, never its text), and the draft from my proven steps.
      case 'Antwort ohne Auftragsziele':
        return (Number(event.meta.attempt) === 2 ? 'Ich habe die Ziele auch mit der Vorlage nicht festgelegt.'
          : 'Ich habe die Ziele dabei nicht festgelegt.')
          + (Object.prototype.hasOwnProperty.call(DECISION_SHAPES, event.meta.error_type)
            ? ' Form meiner Antwort: ' + DECISION_SHAPES[event.meta.error_type] + '.' : '');
      case 'Zielvorlage aus bestaetigten Schritten':
        return 'Ich habe aus meinen bestätigten Schritten eine Vorlage mit '
          + (Number(event.meta.goal_count) === 1 ? '1 Ziel' : Math.max(0, Number(event.meta.goal_count) || 0) + ' Zielen')
          + ' vorbereitet. Damit lege ich die Ziele jetzt fest und ordne ihnen die Teile deines Auftrags zu.';
      // #374 (0.9.46): the end of a project run whose finish is not confirmed, by its reason.
      case 'Projektauftrag ohne bestaetigten Abschluss unterbrochen':
        // 0.8.15: a refused decision still names its form in words (its structure only, never the Core's text).
        return (Object.prototype.hasOwnProperty.call(UNCONFIRMED_END, event.meta.reason)
          ? UNCONFIRMED_END[event.meta.reason] : UNCONFIRMED_END.task_completion_unverified)
          + (event.meta.reason === 'task_decision_invalid' && DECISION_SHAPES[event.meta.error_type]
            ? ' Fehlertyp: ' + DECISION_SHAPES[event.meta.error_type] + '.' : '');
      // 0.6.39 (P20.5): Mara's images.
      case 'Bild erzeugt':
        return 'Das Bild ist fertig und hängt an meiner Antwort.';
      case 'Bild nicht erzeugt':
        return imageFailureNote(event);
      // #374 (0.9.27): a resumed run does not make an image again that it already made for the same request.
      case 'Bild bereits erstellt':
        return 'Dieses Bild hatte ich in diesem Auftrag schon erstellt. Ich erzeuge es nicht noch einmal; es hängt an meiner Antwort.';
      // #374 (0.9.28): a resumed run does not build the same plan again; the files of its verified build are attached.
      case 'Projektdateien bereits erstellt':
        return 'Diese Projektdateien hatte ich in diesem Auftrag schon erstellt. Ich baue sie nicht noch einmal; sie hängen an meiner Antwort.';
      default:
        // Future and plugin-defined work events also get a truthful note,
        // without shipping one dedicated model-specific UI workaround.
        var step = '„' + displayTitle(event.title) + '“';
        if (event.state === 'running') {
          return 'Ich führe gerade ' + step + ' aus. Der Abschluss steht noch aus.';
        }
        if (event.state === 'error') {
          var reason = event.meta.reason ? ' (Grund: ' + event.meta.reason + ')' : '';
          var type = event.meta.error_type ? ' (Fehlertyp: ' + (DECISION_SHAPES[event.meta.error_type] || event.meta.error_type) + ')' : '';
          return 'Der Schritt ' + step + ' ist fehlgeschlagen' + reason + type
            + '. Der Abschluss ist nicht bestätigt; weitere technische Angaben stehen im Detail.';
        }
        if (event.state === 'success') {
          return 'Der Schritt ' + step + ' wurde erfolgreich abgeschlossen. Darauf kann der weitere Ablauf aufbauen.';
        }
        return 'Der Arbeitsschritt ' + step + ' wurde dokumentiert. Der weitere Verlauf zeigt, welches Ergebnis folgte.';
    }
  }

  // 0.8.83: a note in Mara's own words (her public progress text) is never translated. Notes the
  // server writes itself (what she looks for, how a tool step ended, the browser's steps) are.
  var SERVER_NOTES = {agent_loop:1, verified_tool_result:1, browser:1};
  function ownNote(event, note) {
    return event.kind === 'commentary' && note === event.meta.public_note && SERVER_NOTES[event.meta.source] !== 1;
  }

  function el(tag, cls, value) {
    var item = document.createElement(tag);
    if (cls) item.className = cls;
    if (value !== undefined) item.textContent = String(value);
    return item;
  }

  // Only public http(s) pages. Never turn credentials or local hosts into requests.
  // Query/fragment are deliberately excluded from the public activity metadata.
  function researchURL(raw) {
    if (typeof raw !== 'string' || raw.length > 2048) return null;
    try {
      var url = new URL(raw);
      var host = url.hostname.toLowerCase();
      if (!/^https?:$/.test(url.protocol) || url.username || url.password
          || host.indexOf('.') < 0 || /^[0-9.]+$/.test(host) || host.indexOf(':') >= 0
          || /(?:^|\.)(?:localhost|local|internal|test|invalid)$/.test(host)
          || (url.port && url.port !== '80' && url.port !== '443')) return null;
      url.search = ''; url.hash = '';
      return url;
    } catch (e) { return null; }
  }
  // A single live source line replaces the tall per-page cards. The detail
  // list remains a user-expandable record, with hits distinct from visited pages.
  function researchList() {
    var list = el('div','work-research');
    list.setAttribute('aria-label','Suchtreffer und besuchte Webseiten');
    list.hidden = true;
    list._sites = [];
    var line = el('div','work-research-line');
    var label = el('span','work-research-label','');
    label.setAttribute('role','status');
    line.appendChild(label);
    var active = el('a','work-research-current');
    active.target = '_blank'; active.rel = 'noopener noreferrer';
    var mark = el('span','work-site-mark');
    var initial = el('span','work-research-initial','');
    var icon = el('img','work-site-icon');
    icon.alt = ''; icon.referrerPolicy = 'no-referrer'; icon.loading = 'lazy';
    icon.addEventListener('error',function () { icon.hidden = true; });
    mark.appendChild(initial);
    mark.appendChild(icon);
    active.appendChild(mark);
    var urlText = el('span','work-research-url','');
    active.appendChild(urlText);
    active.hidden = true;
    line.appendChild(active);
    var count = el('span','work-research-count','');
    line.appendChild(count);
    list.appendChild(line);
    var history = el('details','work-research-history');
    var summary = el('summary','work-research-summary','Webseiten');
    var items = el('div','work-research-items');
    history.appendChild(summary);
    history.appendChild(items);
    history.hidden = true;
    list.appendChild(history);
    list._label = label; list._active = active; list._activeIcon = icon;
    list._activeInitial = initial; list._activeUrl = urlText;
    list._count = count; list._summary = summary; list._items = items; list._history = history;
    return list;
  }
  // A WEB search is visible immediately, even before its first genuine hit.
  function researchStart(list) {
    if (!list) return;
    list.hidden = false;
    list._searchStarted = true;
    if (!list._sites.length) {
      list._label.textContent = 'Suche läuft ...';
      list._active.hidden = true;
      list._history.hidden = true;
      list._count.textContent = '';
    }
  }
  // 0.9.10 (#452): the CoreAI server fetches site icons (api/site_icon.php), so the sites Mara
  // visits or finds never see this browser's address. A missing icon keeps the letter.
  function siteIconURL(url) {
    return './api/site_icon.php?host=' + encodeURIComponent(url.hostname);
  }
  function showResearchSite(list, site) {
    if (!list || !site) return;
    var url = researchURL(site.url);
    if (!url) return;
    list._active.href = url.href;
    // A search hit is not a page Mara has actually opened.
    var description = site.visited ? 'Zuletzt besuchte Webseite' : 'Zuletzt gefundener Suchtreffer';
    list._active.title = description + ': ' + String(site.title || url.href).slice(0,160);
    list._active.setAttribute('aria-label',description + ': ' + String(site.title || url.hostname).slice(0,160));
    list._activeInitial.textContent = url.hostname.charAt(0).toUpperCase();
    list._activeUrl.textContent = (url.hostname + url.pathname).slice(0,180);
    list._activeIcon.hidden = false;
    list._activeIcon.src = siteIconURL(url);
    list._active.className = 'work-research-current';
    if (list._currentUrl !== url.href) {
      void list._active.offsetWidth;
      list._active.className += ' work-research-flip';
    }
    list._currentUrl = url.href;
  }
  function researchPage(list, raw, title, label) {
    var url = researchURL(raw);
    if (!list || !url || !list._items) return false;
    var sites = list._sites || (list._sites = []);
    var current = sites.find(function (site) { return site.url === url.href; });
    var visited = label !== 'Suchtreffer';
    if (visited) sites.forEach(function (site) {
      if (site.visited) site.status.textContent = 'Besucht';
    });
    if (!current) {
      var row = el('div','work-site');
      var mark = el('span','work-site-mark',url.hostname.charAt(0).toUpperCase());
      var icon = el('img','work-site-icon');
      icon.alt = ''; icon.referrerPolicy = 'no-referrer'; icon.loading = 'lazy';
      icon.addEventListener('error',function () { icon.hidden = true; });
      icon.src = siteIconURL(url);
      mark.appendChild(icon);
      row.appendChild(mark);
      var link = el('a','work-site-link');
      link.href = url.href; link.target = '_blank'; link.rel = 'noopener noreferrer';
      link.appendChild(el('span','work-site-title',String(title || url.hostname + url.pathname).slice(0,160)));
      link.appendChild(el('span','work-site-host',url.hostname));
      row.appendChild(link);
      var status = el('span','work-site-status');
      row.appendChild(status);
      list._items.appendChild(row);
      current = {url:url.href,row:row,status:status,visited:false,title:String(title || url.hostname + url.pathname).slice(0,160)};
      sites.push(current);
      if (sites.length > 30) list._items.removeChild(sites.shift().row);
    }
    if (visited) current.visited = true;
    current.status.textContent = current.visited ? (visited ? (label || 'Aktuelle Seite') : 'Besucht') : 'Suchtreffer';
    // Every displayed URL comes from a real source event, not a timer.
    var visits = sites.filter(function (site) { return site.visited; }).length;
    list._label.textContent = visits
      ? visits + (visits === 1 ? ' Webseite besucht' : ' Webseiten besucht')
      : sites.length + (sites.length === 1 ? ' Suchtreffer' : ' Suchtreffer');
    list._active.hidden = false;
    list._history.hidden = false;
    showResearchSite(list,current);
    list._count.textContent = String(sites.length);
    list._summary.textContent = visits
      ? visits + (visits === 1 ? ' Webseite besucht' : ' Webseiten besucht')
      : sites.length + (sites.length === 1 ? ' Suchtreffer' : ' Suchtreffer');
    list.hidden = false;
    return true;
  }
  function finishResearch(list) {
    if (!list || !list._sites) return;
    list._sites.forEach(function (site) {
      if (site.visited) site.status.textContent = 'Besucht';
    });
    var visited = list._sites.filter(function (site) { return site.visited; }).length;
    var total = list._sites.length;
    list._label.textContent = total
      ? (visited ? visited + (visited === 1 ? ' Website besucht' : ' Websites besucht')
          : total + (total === 1 ? ' Suchtreffer' : ' Suchtreffer'))
      : 'Keine Suchtreffer';
    list.hidden = false;
  }

  function normalize(raw) {
    if (!raw || !STATES[raw.state] || !KINDS[raw.kind]) return null;
    var title = String(raw.title || '').slice(0, 120);
    if (!title) return null;
    var meta = {};
    if (raw.meta && typeof raw.meta === 'object' && !Array.isArray(raw.meta)) {
      Object.keys(DETAIL_LABELS).forEach(function (key) {
        var value = raw.meta[key];
        if (typeof value === 'string' || (typeof value === 'number' && Number.isFinite(value)) || typeof value === 'boolean') {
          meta[key] = String(value).slice(0, 110);
        }
      });
    }
    // 0.8.59: the search report only in the shape the server writes it.
    if (meta.blocked_engines && !/^[a-z0-9_]{1,30}:(?:captcha|too_many_requests|access_denied|timeout|suspended|error)(?:\/[a-z0-9_]{1,30}:(?:captcha|too_many_requests|access_denied|timeout|suspended|error))*$/.test(meta.blocked_engines)) {
      delete meta.blocked_engines;
    }
    if (meta.search_provider && !/^(?:searxng|wikipedia|tavily|ollama)$/.test(meta.search_provider)) delete meta.search_provider;
    // 0.6.65: the image-progress view needs validated private media IDs.
    // These fields are intentionally NOT added to DETAIL_LABELS: the work
    // timeline must not print owner-only media UUIDs as diagnostic prose.
    if (raw.meta && raw.meta.source === 'image') {
      var imagePx = Number(raw.meta.image_px);
      var imageSteps = Number(raw.meta.steps);
      if (imagePx === 512 || imagePx === 1024) meta.image_px = String(imagePx);
      if (Number.isInteger(imageSteps) && imageSteps >= 1 && imageSteps <= 64)
        meta.steps = String(imageSteps);
      // #374 (0.9.27): also an image a resumed run reused instead of making it again.
      if (raw.kind === 'artifact' && (raw.state === 'success' && title === 'Bild erzeugt' || title === 'Bild bereits erstellt')) {
        var imageUuid = String(raw.meta.image_uuid || '');
        if (/^[a-f0-9]{32}$/.test(imageUuid)) meta.image_uuid = imageUuid;
      }
    }
    if (raw.meta) {
      var page = researchURL(raw.meta.page_url);
      if (page) {
        meta.page_url = page.href;
        meta.page_title = String(raw.meta.page_title || '').replace(/[\x00-\x1f]/g, '').slice(0, 160);
      }
    }
    // Planned project files for the task card: basenames only, never paths.
    if (raw.meta && Array.isArray(raw.meta.file_list)) {
      var planned = raw.meta.file_list.filter(function (name) {
        return typeof name === 'string' && /^[A-Za-z0-9][A-Za-z0-9._-]{0,90}$/.test(name);
      }).slice(0, 30);
      if (planned.length) meta.file_list = planned;
    }
    if (raw.kind === 'commentary' && raw.meta
        && typeof raw.meta.public_note === 'string') {
      var note = raw.meta.public_note.trim();
      if (note.length >= 12 && note.length <= 300
          && !/[<>\[\]{}\x00-\x1f]/.test(note)) meta.public_note = note;
    }
    if (raw.kind === 'commentary' && !meta.public_note) return null;
    return {
      id:Number(raw.id) || 0,kind:raw.kind,state:raw.state,
      title:title,meta:meta,time:String(raw.time || '').slice(0, 40)
    };
  }

  // Merge authenticated history with the SSE snapshot. Keep the server copy
  // authoritative, but do not lose live events if a reconnect returned no
  // timeline. Both sources pass the same strict public-event whitelist.
  function merge(serverEvents, liveEvents) {
    var combined = [];
    var seen = {};
    [serverEvents, liveEvents].forEach(function (source) {
      if (!Array.isArray(source)) return;
      source.forEach(function (raw) {
        var event = normalize(raw);
        if (!event) return;
        var key = event.id !== 0
          ? 'id:' + event.id
          : [event.kind,event.state,event.title,event.time].join('|');
        if (seen[key]) return;
        seen[key] = true;
        combined.push(event);
      });
    });
    return combined.slice(-150);
  }

  function localTime(raw) {
    if (!raw) return '';
    var when = new Date(raw);
    if (!Number.isNaN(when.getTime())) {
      return when.toLocaleTimeString('de-DE', {hour:'2-digit',minute:'2-digit',second:'2-digit'});
    }
    return /^\d\d:\d\d(?::\d\d)?$/.test(raw) ? raw : '';
  }

  // Live events can arrive in a single SSE burst. Serialize only their visible
  // presentation, never the authenticated storage or the actual tool execution.
  // Reloaded history and reduced-motion users see the complete text immediately.
  function motionEnabled(body) {
    if (!body._workLive || body.hidden || typeof window.setTimeout !== 'function'
        || document.hidden === true) return false;
    return !(typeof window.matchMedia === 'function'
      && window.matchMedia('(prefers-reduced-motion: reduce)').matches);
  }

  function followWork(body) {
    if (body && body._workLive && !body.hidden && body._workFollow !== false) {
      body.scrollTop = body.scrollHeight;
    }
  }

  // Starlight lore: an AI here is a Core, not "a model". Internal event
  // names, API fields and logs keep their technical identifiers; only the
  // visible label is phrased naturally.
  var DISPLAY_TITLES = {
    'Modellstream vorbereitet':'Ich bereite meine Antwort vor',
    'Modellstream gestartet':'Ich bearbeite deine Anfrage',
    'Modellaufruf gestartet':'Ich bearbeite deine Anfrage',
    'Modellstream empfangen':'Ich prüfe meine Antwort',
    'Modellantwort empfangen':'Ich prüfe meine Antwort',
    'Modellantwort erhalten':'Ich prüfe meine Antwort',
    'Modellstream abgeschnitten':'Meine Ausgabe wurde unterbrochen',
    'Modellstream fehlgeschlagen':'Meine Antwort ist unvollständig',
    'Modellaufruf ohne Antwort':'Ich konnte noch nicht antworten',
    'Modellstream unvollstaendig':'Meine Antwortübertragung ist unvollständig',
    'Modellwarteschlange nicht verfuegbar':'Meine Warteschlange ist nicht verfügbar',
    // #374 (0.9.25)
    'Anfrage an den Core fehlgeschlagen':'Mein Core konnte nicht antworten',
    'Auftrag nach fehlgeschlagener Anfrage an den Core unterbrochen':'Auftrag unterbrochen',
    'Externer Core nicht verfuegbar, Standard-Core antwortet':'Der externe Core ist nicht verfügbar',
    // 0.8.47: a command that was only announced, and what became of it.
    'Angekuendigter Befehl ohne Marker':'Ich habe einen Befehl nur angekündigt',
    'Befehl nach Rueckfrage angefordert':'Ich führe den Befehl jetzt aus',
    'Angekuendigter Befehl blieb ohne Marker':'Befehl nicht ausgeführt',
    'Erste Antwort nicht als Arbeitsschritt uebernommen':'Ich plane den Arbeitsschritt neu',
    // #374 (0.8.49): open checks before the end of a run.
    'Offene Pruefung vor dem Abschluss':'Offene Prüfung vor dem Abschluss',
    'Offene Pruefung wird erneut ausgefuehrt':'Ich wiederhole die offene Prüfung',
    // #374 (0.9.43): open goals before the end of a run.
    'Offene Auftragsziele vor dem Abschluss':'Offene Ziele vor dem Abschluss',
    'Fehlender Nachweis wird geholt':'Ich hole den fehlenden Nachweis',
    // #374 (0.9.44): a run that changed files without goals, before its end.
    'Auftragsziele fehlen vor dem Abschluss':'Ziele fehlen vor dem Abschluss',
    'Auftragsziele werden nachgereicht':'Ich lege die Ziele fest',
    // #374 (0.9.47)
    'Antwort ohne Auftragsziele':'Antwort ohne Ziele',
    'Zielvorlage aus bestaetigten Schritten':'Ich bereite die Ziele vor',
    // #374 (0.9.46)
    'Projektauftrag ohne bestaetigten Abschluss unterbrochen':'Projektauftrag ohne bestätigten Abschluss unterbrochen',
    // 0.9.69: the personal TCI answered and said what is still missing (api/personal_tci_rights.php).
    'Teilergebnis: es fehlt noch etwas':'Teilergebnis: Es fehlt noch etwas'
  };
  // 0.9.51: the work store keeps titles in plain ASCII (api/console_work_store.php refuses any other letter), so a
  // stored title spells "gueltigen" or "aendern". The view shows these words with their umlauts; only whole words of
  // this list change, so "Quelle", "neue" or "Steuerstatus" stay as they are, and the stored titles stay the same.
  var UMLAUT_WORDS = {
    Aenderung:'Änderung', Aenderungen:'Änderungen', aendern:'ändern', geaendert:'geändert',
    ausgefuehrt:'ausgeführt', ausfuehren:'ausführen', ausfuehrbarer:'ausführbarer', Ausfuehrung:'Ausführung',
    zusammengefuehrt:'zusammengeführt', zusammenfuehren:'zusammenführen', Zusammenfuehren:'Zusammenführen',
    vollstaendig:'vollständig', Vollstaendige:'Vollständige', unvollstaendig:'unvollständig',
    unvollstaendigem:'unvollständigem', Unvollstaendiger:'Unvollständiger',
    gepruefte:'geprüfte', geprueften:'geprüften', gestuetzt:'gestützt',
    bestaetigt:'bestätigt', bestaetigten:'bestätigten', Bestaetigter:'Bestätigter',
    geklaert:'geklärt', gueltigen:'gültigen', Arbeitsstaende:'Arbeitsstände', angehoert:'angehört',
    verfuegbar:'verfügbar', Verfuegbares:'Verfügbares', uebernommen:'übernommen', uebergeben:'übergeben',
    ausgewaehlt:'ausgewählt', gewaehlt:'gewählt', Dokumentlektuere:'Dokumentlektüre', Gewuenschte:'Gewünschte',
    naechsten:'nächsten', Naechster:'Nächster', Portraet:'Porträt', fuer:'für'
  };
  function displayTitle(title) {
    var text = String(title || '');
    if (Object.prototype.hasOwnProperty.call(DISPLAY_TITLES, text)) return DISPLAY_TITLES[text];
    // 0.8.43 (#115): a loaded skill is a work instruction Mara read, not a tool that ran.
    text = text.replace(/^Skill geladen: ([a-z0-9][a-z0-9-]{0,60})$/, 'Arbeitsanleitung geladen ($1)')
      .replace(/(^|: )Skill geladen$/, '$1Arbeitsanleitung geladen')
      .replace(/[A-Za-z]+/g, function (word) {
        return Object.prototype.hasOwnProperty.call(UMLAUT_WORDS, word) ? UMLAUT_WORDS[word] : word;
      });
    // Future titles: never show the word "Modell" in the interface.
    return text.replace(/Modellantwort/g, 'Antwort')
      .replace(/Modellstream/g, 'Antwortübertragung')
      .replace(/Modellaufruf/g, 'Verarbeitung')
      .replace(/Modell/g, 'Core');
  }

  // Claude-Code-like flow: Mara's meaningful progress reads as normal text,
  // routine operations fold into ONE muted, expandable line per sequence.
  var NARRATED = {
    'Kontextfenster ermittelt':1,'Projektdateien geplant':1,
    'Anhang wird angesehen':1,'Aufnahme wird angehoert':1,'Aufnahme wird mitgeschrieben':1,'Tonspur wird mitgeschrieben':1,'Privates Wissen durchsucht':1,
    'CoreAI-Handbuch nachgeschlagen':1,
    'Browserauftrag eingereiht':1,
    'Mara hat die Umsetzung des gespeicherten Plans gewaehlt':1,
    'Mara hat ein natives Werkzeug angefordert':1,
    'Mara hat selbst den Projekt-Writer aufgerufen':1,
    'Freigegebenes Webprojekt im Quelltextmodus gestartet':1,
    'Homepage-Projektdateien erkannt':1,'Projektquellen vollstaendig':1,
    'Downloaddateien gesichert':1,'Reparierte Dateien gesichert':1,'Projektdateien bereits erstellt':1,
    'Markdown-Projektplan gespeichert':1,'Markdown-Projektplan abgeschlossen':1,
    'Werkzeugantwort wird einmal korrigiert':1,'Werkzeugantwort korrigiert':1,
    'Korrekturversuch vorbereitet':1,'Unvollstaendiger Python-Code nicht ausgefuehrt':1,
    'Antwort blieb nach Fortsetzung unvollstaendig':1,'Auftrag auf Wunsch abgebrochen':1,
    'Bild erzeugt':1,
    // 0.8.33: the same file changed again and again in one run.
    'Abschluss nach sechs Aenderungen derselben Datei angefordert':1,
    'Lauf nach zehn Aenderungen derselben Datei pausiert':1
  };
  // 0.8.32: a rejected file change is told once, by Mara's own note after it; the raw tool
  // and step errors fold into the technical steps ("1 fehlgeschlagen") instead of two red lines.
  // 0.8.59: likewise a web step without hits: "Websuche beendet" already says why (blocked
  // engines, no service, Wikipedia without an article); the step error folds away.
  var WEB_MISSES = {research_no_search_results:1,research_search_engines_blocked:1,research_search_backend_unavailable:1};
  function isFoldedEditFailure(event) {
    return event.state === 'error' && (event.title === 'Projektdatei nicht geaendert'
      || /^Schritt [0-9]+(?: von [0-9]+)?: Projektdatei aendern$/.test(event.title)
      || /^Schritt [0-9]+(?: von [0-9]+)?: Websuche$/.test(event.title) && WEB_MISSES[event.meta.reason] === 1);
  }
  // The end of a search is told when it has news: no hits, blocked engines, no service, Wikipedia
  // or (0.8.79) a free fallback.
  function isWebSearchNews(event) {
    return event.title === 'Websuche beendet' && (!(Number(event.meta.knowledge_hits) > 0)
      || !!event.meta.reason || !!event.meta.blocked_engines || event.meta.search_provider === 'wikipedia'
      || !!FREE_FALLBACKS[event.meta.search_provider]);
  }
  function isNarration(event) {
    if (event && isFoldedEditFailure(event)) return false;
    return !!event && (event.kind === 'commentary' || event.state === 'error'
      || NARRATED[event.title] === 1 || !!event.meta.page_url || isWebSearchNews(event)
      || (event.kind === 'tool' && event.state === 'running'
        && event.title !== 'Websuche gestartet'
        && !/^Schritt [0-9]+(?: von [0-9]+)?: /.test(event.title)));
  }
  function stepLabel(event) {
    return displayTitle(event.title) + (event.meta.file_name ? ' · ' + event.meta.file_name : '');
  }
  function updateRun(run) {
    var count = run._runCount;
    var operations = run._runOperations || 0;
    var failed = run._runFailures || 0;
    var caption = operations > 0
      ? (operations === 1 ? '1 Werkzeugaktion' : operations + ' Werkzeugaktionen')
        + (failed ? ' · ' + failed + ' fehlgeschlagen' : '') + ' · Details anzeigen'
      : (count === 1 ? '1 technischer Schritt' : count + ' technische Schritte') + ' anzeigen';
    run._runToggle.textContent = '';
    run._runToggle.appendChild(el('span','work-run-text', caption));
    run._runToggle.appendChild(el('span','work-run-chevron','▸'));
    run._runToggle.setAttribute('aria-expanded', run._runOpen ? 'true' : 'false');
  }
  function setRunOpen(run, open) {
    run._runOpen = open;
    run._runRow.hidden = !open;
    run._runMembers.forEach(function (member) { member.hidden = !open; });
    updateRun(run);
  }

  // Project file checklist, derived only from confirmed public events.
  var FILE_DONE = {'Quelldatei erkannt':1,'Quelldatei empfangen':1,'Datei im Projekt gespeichert':1};
  function taskList(events) {
    var order = [];
    var states = {};
    function ensure(name) {
      if (Object.prototype.hasOwnProperty.call(states, name)) return;
      order.push(name);
      states[name] = 'pending';
    }
    events.forEach(function (event) {
      if (Array.isArray(event.meta.file_list)) event.meta.file_list.forEach(ensure);
      var name = event.meta.file_name;
      if (typeof name !== 'string' || !/\.(?:html?|css|js|json|svg)$/i.test(name)) return;
      ensure(name);
      if (FILE_DONE[event.title] === 1 && event.state !== 'error') states[name] = 'done';
      else if (states[name] !== 'done') states[name] = event.state === 'error' ? 'error' : 'running';
    });
    if (events.some(function (event) { return event.title === 'Projektquellen vollstaendig'; })) {
      order.forEach(function (name) { states[name] = 'done'; });
    }
    return order.map(function (name) { return {name:name,state:states[name]}; });
  }

  var ACTIVITY = {
    'Auftrag gestartet':'Ich starte den Auftrag','Kontext vorbereitet':'Kontext vorbereitet',
    'Modellstream vorbereitet':'Ich bereite meine Antwort vor','Modellstream gestartet':'Ich bearbeite deine Anfrage',
    'Modellaufruf gestartet':'Ich bearbeite deine Anfrage','Modellstream empfangen':'Ich prüfe die Antwort',
    'Einzeldatei angefordert':'Fordere {f} an','Fehlende Quelldatei angefordert':'Fordere {f} an',
    'Quelldatei wird erzeugt':'Schreibe {f}','Quelldatei empfangen':'Prüfe {f}',
    'Fehlender Quelltext-Teil wird erzeugt':'Setze {f} fort',
    'Fehlender JavaScript-Teil wird erzeugt':'Setze {f} fort',
    'Python-Job eingereiht':'Python läuft','Werkzeugantwort wird einmal korrigiert':'Korrigiere die Werkzeugantwort',
    'Mara hat selbst den Projekt-Writer aufgerufen':'Starte den Projekt-Writer',
    'Projektdateien geplant':'Plane die Projektdateien','Kontextfenster ermittelt':'Plane den Kontext',
    'Privates Wissen durchsucht':'Durchsuche dein Wissen','CoreAI-Handbuch nachgeschlagen':'Schlage im CoreAI-Handbuch nach','Anhang wird angesehen':'Ich sehe mir den Anhang an','Aufnahme wird angehoert':'Ich höre die Stimmsequenz an',
    'Aufnahme wird mitgeschrieben':'Ich schreibe die Stimmsequenz mit','Tonspur wird mitgeschrieben':'Ich schreibe den Ton des Videos mit',
    'Websuche gestartet':'Prüfe Webquellen','Websuche beendet':'Ordne Quellen ein'
  };
  function activity(event) {
    if (!event) return 'Warte auf den ersten Schritt';
    // 0.6.39 (P20.5): the image's real progress ("Bild: Schritt 2 von 4").
    if (/^Bild: /.test(String(event.title))) return 'Ich male · ' + String(event.title).slice(6);
    var text = ACTIVITY[event.title];
    if (!text) return event.state === 'running' ? displayTitle(event.title) : 'Arbeite weiter';
    return text.replace('{f}', event.meta.file_name || 'die Datei');
  }
  // 0.9.67: what kind of work the current step is, for the small icon the personal TCI's chat shows instead of the
  // work path (css/coreui-personal-tci.css draws it from data-activity).
  function activityKind(event) {
    var title = String(event && event.title || '');
    if (/^Bild/.test(title)) return 'image';
    if (/Websuche|Webquellen|Recherche/.test(title)) return 'search';
    if (/Browser|Webseite/.test(title)) return 'browse';
    if (/Wissen|Handbuch|Erinnerung/.test(title)) return 'knowledge';
    if (/Aufnahme|Tonspur|Stimm/.test(title)) return 'listen';
    if (/Anhang|Datei|Projekt|Python|Quell/.test(title)) return 'file';
    return 'think';
  }
  function formatDuration(ms) {
    var seconds = Math.max(0, Math.round(ms / 1000));
    var minutes = Math.floor(seconds / 60);
    seconds = seconds % 60;
    return minutes > 0 ? minutes + ' Min. ' + seconds + ' Sek.' : seconds + ' Sek.';
  }
  function formatTokens(count) {
    return count >= 1000
      ? String(Math.round(count / 100) / 10).replace('.', ',') + 'k Tokens'
      : count + ' Tokens';
  }
  function eventMs(event) {
    var when = event && event.time ? Date.parse(event.time) : NaN;
    return Number.isNaN(when) ? 0 : when;
  }

  function appendNow(body, event, animate, finished) {
    var entries = body.querySelector('.work-entries');
    if (!entries) {
      body.textContent = '';
      entries = el('div', 'work-entries');
      body.appendChild(entries);
    }
    if (event.id && entries.querySelector('[data-work-id="' + event.id + '"]')) return false;

    // The first public WEB note reads as Mara's own text; refinements stay
    // in the technical details so six searches do not produce six paragraphs.
    var webIntro = event.kind === 'commentary' && event.meta.source === 'agent_loop'
      && /^Ich suche nach:\s*/.test(event.meta.public_note || '');
    var narration = isNarration(event) && (!webIntro || !body._webIntroShown);
    if (webIntro) body._webIntroShown = true;
    // Only meaningful narration is typed; routine tool operations are folded.
    animate = animate && narration;
    var entry = el('div', 'work-entry work-' + event.state
      + (narration ? ' work-narration' : ' work-step'));
    if (event.id) entry.setAttribute('data-work-id', String(event.id));
    var icon = el('span', 'work-state',
      event.kind === 'commentary' ? '✎' : event.state === 'success' ? '\u2713' :
      event.state === 'error' ? '!' : event.state === 'running' ? '\u2022' : 'i');
    var info = el('div', 'work-info');
    var note = workNote(event);
    var title = el('div','work-title',narration ? displayTitle(event.title) : stepLabel(event));
    // Keep the operational event title available to assistive technology,
    // but avoid repeating it above the public chat-style note.
    if ((note || event.meta.page_url) && narration) title.className += ' work-title-with-note';
    info.appendChild(title);
    var noteText = null;
    var detailTarget = info;
    if (note) {
      var annotation = el('div',narration ? 'work-note' : 'work-note work-step-note');
      // Public progress is a normal chat paragraph; no provenance badges
      // or repetitive technical labels between paragraphs.
      noteText = el('p','work-note-text',animate ? '' : note);
      // 0.8.83: Mara's own words stay as she wrote them; js/coreui-ui-language.js translates the rest.
      if (ownNote(event, note)) noteText.setAttribute('data-no-translate','');
      annotation.appendChild(noteText);
      info.appendChild(annotation);
      detailTarget = annotation;
    }
    var keys = Object.keys(event.meta).filter(function (key) {
      return Object.prototype.hasOwnProperty.call(DETAIL_LABELS, key);
    });
    if (keys.length || event.time || event.state === 'error') {
      var details = el('details','work-detail');
      var summary = el('summary','work-detail-toggle','ⓘ');
      summary.setAttribute('aria-label','Technische Details');
      summary.title = 'Technische Details';
      details.appendChild(summary);
      var definition = el('dl','');
      keys.forEach(function (key) {
        // 0.8.38: "steps" of a project run are work steps, not image steps.
        definition.appendChild(el('dt','',event.meta.source === 'image' && key === 'step'
          ? 'Bestätigter Bildschritt'
          : (key === 'steps' && event.meta.source !== 'image' ? 'Arbeitsschritte gesamt' : DETAIL_LABELS[key])));
        definition.appendChild(el('dd','',event.meta[key]));
      });
      if (event.time) {
        definition.appendChild(el('dt','','Uhrzeit'));
        definition.appendChild(el('dd','',localTime(event.time)));
      }
      details.appendChild(definition);
      detailTarget.appendChild(details);
    }
    if (event.state === 'error') {
      var warning = el('span','work-warning','!');
      warning.setAttribute('role','img');
      warning.setAttribute('aria-label','Fehler');
      warning.title = 'Fehler';
      detailTarget.appendChild(warning);
    }
    if (narration) {
      entries._openRun = null;
      entry.appendChild(icon);
      entry.appendChild(info);
    } else {
      var row = el('div','work-step-row');
      row.appendChild(icon);
      row.appendChild(info);
      var run = entries._openRun;
      var completedAgentAction = event.kind === 'tool'
        && (event.state === 'success' || event.state === 'error')
        && /^Schritt [0-9]+(?: von [0-9]+)?: /.test(event.title);
      if (run) {
        if (completedAgentAction) {
          run._runOperations++;
          if (event.state === 'error') run._runFailures++;
        }
        entry.appendChild(row);
        entry.hidden = !run._runOpen;
        run._runMembers.push(entry);
        run._runCount++;
        run._runLatest = stepLabel(event);
        updateRun(run);
      } else {
        var runToggle = el('button','work-run-toggle');
        runToggle.type = 'button';
        entry.className += ' work-run-head';
        entry._runToggle = runToggle;
        entry._runRow = row;
        entry._runMembers = [];
        entry._runCount = 1;
        entry._runOperations = completedAgentAction ? 1 : 0;
        entry._runFailures = completedAgentAction && event.state === 'error' ? 1 : 0;
        entry._runLatest = stepLabel(event);
        entry._runOpen = false;
        runToggle.addEventListener('click', function () { setRunOpen(entry, !entry._runOpen); });
        row.hidden = true;
        entry.appendChild(runToggle);
        entry.appendChild(row);
        updateRun(entry);
        entries._openRun = entry;
      }
    }
    entries.appendChild(entry);
    while (entries.children.length > 150) entries.removeChild(entries.firstChild);
    followWork(body);
    if (typeof body._onWorkEvent === 'function') body._onWorkEvent(event);

    if (!animate || !noteText || !note) {
      if (typeof finished === 'function') finished();
      return true;
    }
    // 0.8.83: the note is typed in the language shown; once complete, the German source text
    // goes back into the page and the interface language shows it the same way.
    var language = window.CoreUIUiLanguage;
    var chars = Array.from(language && !noteText.hasAttribute('data-no-translate') ? language.translate(note) : note);
    var active = {node:noteText,full:note,timer:0,pos:0};
    body._workActive = active;
    noteText.className += ' work-note-typing';
    function typeNext() {
      if (body._workActive !== active) return;
      if (!motionEnabled(body) || body.isConnected === false) {
        flushWork(body);
        return;
      }
      // Faster display after reconnect bursts, without discarding a single step.
      var backlog = (body._workQueue || []).length;
      var take = Math.min(18, 2 + backlog * 2);
      active.pos = Math.min(chars.length,active.pos + take);
      noteText.textContent = chars.slice(0, active.pos).join('');
      followWork(body);
      if (active.pos < chars.length) {
        active.timer = window.setTimeout(typeNext,Math.max(20,40 - backlog * 2));
      } else {
        noteText.textContent = note;
        noteText.className = 'work-note-text';
        body._workActive = null;
        finished();
      }
    }
    active.timer = window.setTimeout(typeNext,32);
    return true;
  }

  function drainWorkQueue(body) {
    if (!body || body._workBusy || body._workDelayTimer
        || !Array.isArray(body._workQueue) || !body._workQueue.length) return;
    if (!motionEnabled(body)) {
      flushWork(body);
      return;
    }
    var event = body._workQueue.shift();
    body._workBusy = true;
    if (!appendNow(body,event,true,function () {
      body._workBusy = false;
      if (body._workQueue.length) {
        body._workDelayTimer = window.setTimeout(function () {
          body._workDelayTimer = 0;
          drainWorkQueue(body);
        },80);
      }
    })) {
      body._workBusy = false;
      drainWorkQueue(body);
    }
  }

  function flushWork(body) {
    if (!body) return;
    if (body._workDelayTimer && typeof window.clearTimeout === 'function')
      window.clearTimeout(body._workDelayTimer);
    body._workDelayTimer = 0;
    var active = body._workActive;
    if (active) {
      if (active.timer && typeof window.clearTimeout === 'function')
        window.clearTimeout(active.timer);
      active.node.textContent = active.full;
      active.node.className = 'work-note-text';
      body._workActive = null;
    }
    body._workBusy = false;
    var remaining = Array.isArray(body._workQueue) ? body._workQueue.splice(0) : [];
    remaining.forEach(function (event) { appendNow(body,event,false); });
  }

  function add(body, raw) {
    if (!body) return false;
    var event = normalize(raw);
    if (!event) return false;
    var entries = body.querySelector('.work-entries');
    if (event.id && body._workResearchIds && body._workResearchIds[event.id]) return false;
    if (event.id && entries && entries.querySelector('[data-work-id="' + event.id + '"]'))
      return false;
    if (body._workQueue && event.id && body._workQueue.some(function (pending) {
      return pending.id === event.id;
    })) return false;

    // WEB URLs update from actual SSE source events, never cosmetic autoplay.
    // Each URL is a search result unless a separate visit event confirms more.
    if (body._research && event.title === 'Websuche gestartet') {
      researchStart(body._research);
    }
    if (event.title === 'Websuche beendet' && body._research) {
      finishResearch(body._research);
    }
    if (event.title === 'Webquelle gefunden' && event.meta.page_url) {
      if (body._research) researchPage(body._research,event.meta.page_url,
        event.meta.page_title,'Suchtreffer');
      if (event.id) (body._workResearchIds || (body._workResearchIds = {}))[event.id] = true;
      if (typeof body._onWorkEvent === 'function') body._onWorkEvent(event);
      followWork(body);
      return true;
    }

    if (!motionEnabled(body)) {
      if (body._workQueue && body._workQueue.length) flushWork(body);
      return appendNow(body,event,false);
    }
    if (!body._workQueue) body._workQueue = [];
    body._workQueue.push(event);
    drainWorkQueue(body);
    return true;
  }

  // Dedicated source-preview SSE events carry publicly generated file content,
  // never Ollama thinking. This ephemeral view is not written to the work log.
  function source(body, raw) {
    if (!body || !body._workLive || !raw || typeof raw !== 'object') return false;
    if (['begin','chunk','end'].indexOf(raw.phase) < 0) return false;
    var filename = String(raw.file_name || '');
    var attempt = Number(raw.attempt) || 1;
    if (!/^[A-Za-z0-9][A-Za-z0-9._-]{0,90}\.(?:html?|css|js|json|svg)$/.test(filename)
        || !Number.isInteger(attempt) || attempt < 1 || attempt > 50) return false;
    var panel = body._workSourcePanel || null;
    if (raw.phase === 'begin') {
      if (panel && panel.parentNode) panel.parentNode.removeChild(panel);
      else if (panel && body.removeChild) body.removeChild(panel);
      panel = el('details','work-source');
      panel.setAttribute('aria-label','Quelltext-Schritt ' + filename);
      // The source is streamed continuously, but never expands the chat on its own.
      var header = el('summary','work-source-header');
      header.appendChild(el('span','work-source-file',filename));
      header.appendChild(el('span','work-source-status','Wird geschrieben · anzeigen'));
      panel.appendChild(header);
      var pre = el('pre','work-source-scroll');
      pre.appendChild(el('code','work-source-code'));
      panel.appendChild(pre);
      pre._sourceFollow = true;
      pre.addEventListener('scroll', function () {
        pre._sourceFollow = pre.scrollHeight - pre.clientHeight - pre.scrollTop < 56;
      }, {passive:true});
      body.appendChild(panel);
      body._workSourcePanel = panel;
      body._workSourceName = filename;
      body._workSourceAttempt = attempt;
      return true;
    }
    if (!panel || body._workSourceName !== filename
        || body._workSourceAttempt !== attempt) return false;
    if (raw.phase === 'end') {
      var status = panel.querySelector('.work-source-status');
      var codeOnEnd = panel.querySelector('.work-source-code');
      if (status) status.textContent = codeOnEnd && codeOnEnd.textContent
        ? 'Übertragung beendet · Prüfung läuft'
        : 'Kein sichtbarer Quelltext empfangen';
      return true;
    }
    if (typeof raw.text !== 'string' || !raw.text || raw.text.length > 2500)
      return false;
    var code = panel.querySelector('.work-source-code');
    if (!code) return false;
    code.textContent += raw.text; // Rendering must not hide the beginning of a valid file.
    var scroll = panel.querySelector('.work-source-scroll');
    if (scroll && panel.open && scroll._sourceFollow !== false) scroll.scrollTop = scroll.scrollHeight;
    if (panel.open) followWork(body);
    return true;
  }

  function create(options) {
    options = options || {};
    var initialEvents = merge(options.events, []);
    var live = !!options.live;
    var events = live ? [] : initialEvents;
    if (!live && events.length === 0 && !options.codeOnly) return null;
    var timeline = el('section','work-panel work-flow' + (live ? ' work-live' : ''));
    timeline.setAttribute('aria-label','Fortschritt deiner CoreAI');
    // 0.9.67: on the personal TCI's page a live row shows a small icon of what it is doing, not the steps.
    var iconOnly = live && !!(document.documentElement && document.documentElement.classList.contains('coreui-tci-mode'));
    var counters = el('span','work-counts');
    if (options.codeOnly) counters.hidden = true;
    var body = el('div','work-body');
    var research = researchList();
    body._research = research;
    body._workLive = live;
    body._workFollow = true;
    body.addEventListener('scroll', function () {
      var gap = body.scrollHeight - body.clientHeight - body.scrollTop;
      body._workFollow = gap < 65;
    }, {passive:true});
    body.hidden = false;
    if (live) body.appendChild(el('p','work-empty','Warte auf den ersten Arbeitsschritt ...'));
    var tasks = el('div','work-tasks');
    tasks.hidden = true;
    var status = live ? el('div','work-status') : null;
    var startedAt = Number(options.startedAt) || 0;
    function renderTasks() {
      var list = taskList(events);
      tasks.textContent = '';
      tasks.hidden = list.length < 2 || body.hidden;
      if (tasks.hidden) return;
      var done = list.filter(function (task) { return task.state === 'done'; }).length;
      tasks.appendChild(el('div','work-tasks-head','Projektdateien · ' + done + ' von ' + list.length + ' fertig'));
      var listEl = el('ul','work-task-list');
      list.forEach(function (task) {
        var item = el('li','work-task work-task-' + task.state);
        item.appendChild(el('span','work-task-mark',
          task.state === 'done' ? '\u2713' : task.state === 'error' ? '!' : ''));
        item.appendChild(el('span','work-task-name',task.name));
        listEl.appendChild(item);
      });
      tasks.appendChild(listEl);
    }

    // One live line like a terminal agent: what happens now, for how long,
    // and how many tokens Core has written in this run.
    function renderStatus() {
      if (!status) return;
      var tokens = events.reduce(function (sum, event) {
        return sum + (Number(event.meta.eval_count) || 0);
      }, 0);
      var start = startedAt || eventMs(events[0]) || Date.now();
      status.textContent = '';
      if (iconOnly) {
        timeline.setAttribute('data-activity', activityKind(events[events.length - 1]));
        var icon = el('span','work-status-icon');
        icon.setAttribute('aria-hidden','true');
        status.appendChild(icon);
      }
      // The persistent pet lives outside the transient work timeline.
      var dots = el('span','work-status-dots');
      dots.appendChild(el('i',''));
      dots.appendChild(el('i',''));
      dots.appendChild(el('i',''));
      status.appendChild(dots);
      status.appendChild(el('span','work-status-text',
        activity(events[events.length - 1]) + ' · ' + formatDuration(Date.now() - start)
        + (tokens > 0 ? ' · ' + formatTokens(tokens) : '')));
    }

    function updateSummary() {
      var countLabel = events.length + (events.length === 1 ? ' Schritt' : ' Schritte');
      var errors = events.filter(function (e) { return e.state === 'error'; }).length;
      var tools = events.filter(function (e) { return e.kind === 'tool'; }).length;
      var span = !live && events.length > 1
        ? eventMs(events[events.length - 1]) - eventMs(events[0]) : 0;
      counters.textContent = countLabel + (tools ? ' · ' + tools + (tools === 1 ? ' Werkzeug' : ' Werkzeuge') : '')
        + (errors ? ' · ' + errors + ' Fehler' : '')
        + (span >= 1000 && eventMs(events[0]) > 0 ? ' · ' + formatDuration(span) : '');
      renderTasks();
      renderStatus();
    }

    body._onWorkEvent = function (event) {
      events = merge(events,[event]);
      updateSummary();
    };
    updateSummary();
    initialEvents.forEach(function (event) { add(body,event); });
    if (!live && research._searchStarted) finishResearch(research);
    timeline.appendChild(research);
    timeline.appendChild(body);
    timeline.appendChild(tasks);
    timeline.appendChild(counters);
    if (status) {
      timeline.appendChild(status);
      if (typeof window.setInterval === 'function') {
        var detachedTicks = 0;
        var ticker = window.setInterval(function () {
          // The finished reply replaces the live row; stop with it. A row that
          // was replaced before it was ever shown stops after a few ticks.
          if (timeline.isConnected === false) {
            detachedTicks++;
            if (timeline._wasConnected || detachedTicks > 3) {
              window.clearInterval(ticker);
              return;
            }
          } else {
            detachedTicks = 0;
          }
          if (timeline.isConnected) timeline._wasConnected = true;
          renderStatus();
        }, 1000);
      }
    }
    return timeline;
  }

  // Finished assistant code fences belong to the same expandable step area.
  // Move existing, already safely rendered DOM nodes so copy controls survive.
  function tuckCode(timeline, bubble) {
    if (!timeline || !bubble || typeof bubble.querySelectorAll !== 'function') return false;
    var blocks = Array.prototype.slice.call(bubble.querySelectorAll('.md-codeblock'));
    var body = timeline.querySelector('.work-body');
    if (!body || !blocks.length) return false;
    var drawer = el('details','work-code-drawer');
    var summary = el('summary','work-code-summary',
      blocks.length === 1 ? '1 Codefenster anzeigen' : blocks.length + ' Codefenster anzeigen');
    var contents = el('div','work-code-contents');
    blocks.forEach(function (block) {
      if (block.parentNode) block.parentNode.removeChild(block);
      contents.appendChild(block);
    });
    drawer.appendChild(summary);
    drawer.appendChild(contents);
    body.appendChild(drawer);
    return true;
  }

  // 0.5.76: a plain answer (request, queue, one Core call, saved) needs no
  // Arbeitsweg under the finished reply. It appears once Mara used a tool,
  // wrote a note, corrected herself, made files, found private knowledge,
  // looked at an attachment, or something went wrong.
  function substantive(events) {
    return merge(events, []).some(function (e) {
      var meta = e.meta || {};
      if (e.title === 'Privates Wissen durchsucht' && e.state !== 'error' && !(Number(meta.knowledge_hits) > 0)) return false;
      if (e.state === 'error' || e.kind === 'commentary' || e.kind === 'artifact') return true;
      if (NARRATED[e.title] === 1 || meta.reason === 'context_window_full') return true;
      if (e.kind === 'tool') return e.title !== 'Privates Wissen durchsucht' || Number(meta.knowledge_hits) > 0;
      return e.title === 'Anhang wird angesehen' || e.title === 'Aufnahme wird angehoert';
    });
  }

  // 0.8.83: note() is the text below a step (scripts/ui-language-work-selftest.cjs checks its English).
  window.CoreUIWorkEvents = {create:create,add:add,source:source,flush:flushWork,normalize:normalize,
    merge:merge,displayTitle:displayTitle,note:workNote,substantive:substantive,
    researchList:researchList,researchPage:researchPage,
    researchStart:researchStart,finishResearch:finishResearch,
    tuckCode:tuckCode};
}());
