<?php
declare(strict_types=1);

/*
 * CoreAI 0.6.43: a tool chosen in the + menu of the input field.
 *
 * 0.8.96: [[browser-aufgabe]] ("Im Browser erledigen") is the browser with changes: Mara may fill
 * in forms on a website the person allows, and the person confirms every submit, post, save or
 * delete in the browser card (api/browse_write.php). The intent is a browse intent with
 * 'write' => true, so the live view and the work loop treat it as the browser.
 *
 * The page puts a short mark in front of the message: [[bild]], [[bild:gross]], [[websuche]]
 * or [[recherche]]. It is stored with the message, so the chip stays in the person's bubble,
 * after a reload, an edit or a new answer. For Mara the mark becomes a clear instruction
 * (paint, search, research) and is never part of the text she reads; if she still answers
 * without the tool's marker, the step is started with the person's own words. A tool the
 * account may not use is not forced: Mara is told it is not available and says so.
 */

// 0.9.12 (#452): the public-name and public-address checks of the site icons decide whether a
// data flow hint may name a host (coreui_composer_data_flow below).
require_once __DIR__ . '/site_icon_store.php';

const COREUI_COMPOSER_INTENT_RE ='~^\s*\[\[(bild(?::gross)?(?::[124])?(?::(?:edit|edit-kreativ|real|kreativ|disclose|edit-disclose))?|websuche|recherche|browser-aufgabe|deep-research(?:-edit:\d{1,18})?)\]\]\s*~u';

/** The tool chosen for a message (pure): ['tool' => image|web|browse|deep, 'size' => normal|large] or null;
 *  [[browser-aufgabe]] adds 'write' => true to the browse intent. */
function coreui_composer_intent_peek(string $message): ?array {
  if (preg_match(COREUI_COMPOSER_INTENT_RE, $message, $m) !== 1) return null;
  if (preg_match('~^bild(?::gross)?(?::([124]))?(?::(edit|edit-kreativ|real|kreativ|disclose|edit-disclose))?$~', $m[1], $count) === 1) {
    $intent = ['tool' => 'image', 'size' => str_contains($m[1], ':gross') ? 'large' : 'normal'];
    if (($count[1] ?? '') !== '') $intent['count'] = (int)$count[1];
    if (($count[2] ?? '') !== '') $intent['image_mode'] = $count[2];
    return $intent;
  }
  // 0.7.38: Deep Research; [[deep-research-edit:ID]] changes the plan of run ID.
  if (preg_match('~^deep-research(?:-edit:(\d+))?$~', $m[1], $deep) === 1) {
    return ['tool' => 'deep', 'size' => 'normal'] + (isset($deep[1]) ? ['edit' => (int)$deep[1]] : []);
  }
  return match ($m[1]) {
    'bild' => ['tool' => 'image', 'size' => 'normal'],
    'bild:gross' => ['tool' => 'image', 'size' => 'large'],
    'websuche' => ['tool' => 'web', 'size' => 'normal'],
    'browser-aufgabe' => ['tool' => 'browse', 'size' => 'normal', 'write' => true],
    default => ['tool' => 'browse', 'size' => 'normal'],
  };
}

/** Whether the account holder asked for the browser view for this message. */
function coreui_composer_live_browser_selected(string $message): bool {
  return (coreui_composer_intent_peek($message)['tool'] ?? '') === 'browse';
}

/** The message without its mark (pure). */
function coreui_composer_intent_strip(string $message): string {
  return (string)preg_replace(COREUI_COMPOSER_INTENT_RE, '', $message, 1);
}

/** Reads the mark and takes it out of the message. */
function coreui_composer_intent_take(string &$message): ?array {
  $intent = coreui_composer_intent_peek($message);
  if ($intent !== null) $message = coreui_composer_intent_strip($message);
  return $intent;
}

/** The message for archives and summaries (pure): the mark as a readable note, "(Bild erstellen) ein Fuchs". */
function coreui_composer_intent_readable(string $message): string {
  $intent = coreui_composer_intent_peek($message);
  if ($intent === null) return $message;
  $rest = trim(coreui_composer_intent_strip($message));
  return '(' . coreui_composer_intent_label($intent) . ')' . ($rest !== '' ? ' ' . $rest : '');
}

/** The label of the chip (pure). */
function coreui_composer_intent_label(array $intent): string {
  return match ((string)($intent['tool'] ?? '')) {
    'image' => (str_starts_with((string)($intent['image_mode'] ?? ''), 'edit') ? 'Bild bearbeiten' : 'Bild erstellen')
      . (($intent['size'] ?? '') === 'large' ? ' (groß)' : '')
      . (isset($intent['count']) ? ' · ' . (int)$intent['count'] . ((int)$intent['count'] === 1 ? ' Bild' : ' Bilder') : ''),
    'web' => 'Websuche',
    'browse' => !empty($intent['write']) ? 'Im Browser erledigen' : 'Recherche',
    'deep' => isset($intent['edit']) ? 'Deep Research · Plan ändern' : 'Deep Research',
    default => '',
  };
}

/** The instruction in Mara's prompt (pure); $allowed says whether the account may use the tool. */
function coreui_composer_intent_hint(array $intent, bool $allowed): string {
  $tool = (string)($intent['tool'] ?? '');
  if (!$allowed) {
    $what = $tool === 'image' ? 'Bilder zu malen' : ($tool === 'web' || $tool === 'deep' ? 'im Netz zu suchen'
      : (!empty($intent['write']) ? 'Aufgaben im Browser zu erledigen' : 'Webseiten zu recherchieren'));
    return "AUSWAHL IM MENUE: Die Person moechte, dass du ein Werkzeug nutzt, das fuer dieses Konto gerade nicht freigegeben ist ("
      . $what . "). Sag das kurz und freundlich und hilf, so gut es ohne geht.";
  }
  return match ($tool) {
    'image' => "AUSWAHL IM MENUE: Die Person hat \"Bild erstellen\" gewaehlt. Male ein Bild zu ihrer Nachricht. Fuer dich selbst (auch im Rollenspiel, oder wenn Mara bzw. dein Rufname das Motiv einer Szene ist) nutze den Marker mit ICH und dein festes Referenzportraet; erfinde kein anderes Gesicht. Eine Anrede an dich allein macht eine fremde Frau nicht zu dir. Bei fremden Motiven nie ICH: antworte NUR mit "
      . (($intent['size'] ?? '') === 'large' ? '[BILD GROSS: ...] oder [BILD GROSS ICH: ...]' : '[BILD: ...] oder [BILD ICH: ...]')
      . " und sonst nichts.",
    'web' => "AUSWAHL IM MENUE: Die Person hat \"Websuche\" gewaehlt. Suche zuerst im Netz: antworte NUR mit [WEB: genaue Suchbegriffe] und sonst nichts.",
    // Deep Research never reaches the prompt (coreui_dr_reply answers with a plan); this is a safe default.
    'deep' => "AUSWAHL IM MENUE: Die Person hat \"Deep Research\" gewaehlt. Antworte kurz, dass du einen Rechercheplan erstellst.",
    default => !empty($intent['write'])
      ? "AUSWAHL IM MENUE: Die Person hat \"Im Browser erledigen\" gewaehlt. Erledige die Aufgabe selbst im Browser: "
        . "antworte NUR mit [BROWSE: was du auf welcher Webseite erledigen sollst, mit allen Angaben aus ihrer Nachricht] "
        . "und sonst nichts. Formulare fuellst du dort aus; die Person erlaubt jede Webseite und bestaetigt jedes "
        . "Absenden, Senden, Speichern oder Loeschen selbst. Kaufen, bezahlen, bestellen und Konten anlegen gibt es nie."
      : "AUSWAHL IM MENUE: Die Person hat \"Recherche\" gewaehlt. Lies selbst Webseiten: antworte NUR mit "
        . "[BROWSE: was du herausfinden sollst] und sonst nichts.",
  };
}

/**
 * Mara's first reply with the chosen tool's marker (pure): unchanged when it has one, else the
 * marker with the person's own words. Nothing is forced when the account may not use the tool.
 */
function coreui_composer_intent_ensure(array $intent, string $reply, string $userText, bool $allowed, string $assistantName = 'Mara'): string {
  if (!$allowed) return $reply;
  $tool = (string)($intent['tool'] ?? '');
  $has = match ($tool) {
    'image' => function_exists('coreui_image_extract_marker') && coreui_image_extract_marker($reply) !== null,
    'web' => preg_match('~\[WEB:\s*[^\]]{2,}\]~iu', $reply) === 1,
    'browse' => preg_match('~\[BROWSE:\s*[^\]]{2,}\]~iu', $reply) === 1,
    default => true,
  };
  if ($has) {
    // If the requested subject is explicitly this account's TCI, preserve that
    // intent even if the Core used the old generic image marker.
    if ($tool === 'image' && trim($userText) !== ''
        && function_exists('coreui_image_is_self_request')
        && function_exists('coreui_image_extract_marker') && function_exists('coreui_image_parse_input')) {
      $parsed = coreui_image_parse_input((string)coreui_image_extract_marker($reply));
      $wantsSelf = coreui_image_is_self_request($userText, $assistantName);
      $hasSelf = (bool)($parsed['self_reference'] ?? false);
      // Upgrade unmarked portraits deterministically. Only downgrade a
      // mismarked generic request when it is NOT an elliptical continuation
      // ("diesmal im roten Kleid", "noch eins") of a self-portrait that the
      // Core already identified from the conversation. Never discard that
      // ICH binding simply because an abbreviated follow-up omits "Mara".
      if (($wantsSelf && !$hasSelf)
          || (!$wantsSelf && $hasSelf && !coreui_image_may_continue_self_portrait($userText))) {
        return '[BILD' . ($parsed['size'] === 'large' ? ' GROSS' : '')
          . ($wantsSelf ? ' ICH' : '') . ': ' . $parsed['prompt'] . ']';
      }
    }
    return $reply;
  }
  $words = trim((string)preg_replace('~\s+~u', ' ', (string)preg_replace('~[\[\]]+~u', ' ', $userText)));
  if (mb_strlen($words) < 3) return $reply;
  $words = mb_substr($words, 0, $tool === 'image' ? 1000 : 300);
  $self = $tool === 'image' && function_exists('coreui_image_is_self_request') && coreui_image_is_self_request($words, $assistantName);
  return match ($tool) {
    'image' => '[BILD' . (($intent['size'] ?? '') === 'large' ? ' GROSS' : '') . ($self ? ' ICH' : '') . ': ' . $words . ']',
    'web' => '[WEB: ' . $words . ']',
    default => '[BROWSE: ' . $words . ']',
  };
}

/**
 * The answer of api/composer_tools.php (pure). 0.8.96: $task is "Im Browser erledigen" (the browser
 * with the person's confirmation for changes): never for guests, needs the browser and migration 066.
 */
function coreui_composer_tools_answer(bool $guest, bool $image, bool $web, bool $browse, ?array $imageQuota = null, bool $task = false,
    ?array $flow = null): array {
  $off = $guest ? 'Im Admin Core für Gäste deaktiviert' : 'Für dein Konto gerade nicht freigegeben';
  $imageOff = $off;
  if ($guest && is_array($imageQuota) && (int)($imageQuota['limit'] ?? 0) > 0
      && (int)($imageQuota['left'] ?? 0) < 1 && !empty($imageQuota['enabled'])) {
    $imageOff = 'Bildlimit für heute erreicht';
  }
  $imageTool = ['on' => $image, 'why' => $image ? '' : $imageOff];
  if ($guest && is_array($imageQuota)) {
    $imageTool['limit'] = max(0, (int)($imageQuota['limit'] ?? 0));
    $imageTool['left'] = max(0, (int)($imageQuota['left'] ?? 0));
  }
  // 0.7.38: Deep Research needs the web search and is not for guests.
  $deep = $web && !$guest;
  $task = $task && $browse && !$guest;
  $answer = ['ok' => true, 'guest' => $guest, 'tools' => [
    'image' => $imageTool,
    'web' => ['on' => $web, 'why' => $web ? '' : $off],
    'browse' => ['on' => $browse, 'why' => $browse ? '' : $off],
    'task' => ['on' => $task, 'why' => $task ? '' : ($guest ? 'Nicht für Gäste' : ($browse ? 'Auf diesem Server noch nicht eingerichtet' : $off))],
    'deep' => ['on' => $deep, 'why' => $deep ? '' : ($guest ? 'Nicht für Gäste' : 'Braucht die Websuche, die für dein Konto gerade nicht freigegeben ist')],
  ], 'planned' => ['connectors']];
  // 0.9.12 (#452): who gets the data of the web tools (coreui_composer_data_flow).
  if ($flow !== null) $answer['flow'] = $flow;
  return $answer;
}

/**
 * 0.9.12 (#452): a switch of config.local.php read the way the workers read it (cfg_bool in
 * tools/ember_browse_worker.py), so the hint and the worker agree: true, 1, "yes", "on" or "ja"
 * is on, false, 0, "", "no", "off" or "nein" is off, anything else is the default.
 */
function coreui_composer_config_switch(mixed $value, bool $default): bool {
  if (is_bool($value)) return $value;
  $text = strtolower(trim((string)(is_scalar($value) ? $value : '')));
  if (in_array($text, ['1', 'true', 'yes', 'on', 'ja'], true)) return true;
  if (in_array($text, ['0', 'false', 'no', 'off', 'nein', ''], true)) return false;
  return $default;
}

/**
 * 0.9.12 (#452): who gets the data of the web tools on this installation, for one short line under
 * Websuche, Recherche, Im Browser erledigen and Deep Research in the + menu (pure).
 *
 * $searchUrl is the SearXNG address (STU_EMBER_WEB_URL). $fallbacks are the names of the providers
 * the Inhaber switched on (the keys of coreui_websearch_active(), never a key itself); they and
 * Wikipedia ($wikipedia, STU_EMBER_WEB_WIKIPEDIA) are asked only when SearXNG finds nothing or is
 * not reachable. $backup is Deep Research's public backup search (STU_DEEP_RESEARCH_BACKUP_SEARCH):
 * DuckDuckGo, after all of them, when they found nothing. Weather questions in the web search go
 * to Open-Meteo (place name only). 0.9.13: $mcpUrl is the MCP endpoint Deep Research asks in
 * addition to every search (coreui_composer_mcp_endpoint()), '' when it asks none; 'mcp' is then
 * null, otherwise named like SearXNG.
 *
 * 'searxng' => ['where' => 'installation'|'host'|'external', 'host' => ...]: this server, a name
 * without a public suffix or an address in a private network is "installation"; a public name is
 * "host" and named; a public address is "external" and not named.
 */
function coreui_composer_data_flow(string $searchUrl, array $fallbacks, bool $wikipedia, bool $backup, string $mcpUrl = ''): array {
  $then = [];
  foreach (['tavily' => 'Tavily', 'ollama' => 'Ollama-Websuche'] as $provider => $label) {
    if (in_array($provider, $fallbacks, true)) $then[] = $label;
  }
  if ($wikipedia) $then[] = 'Wikipedia';
  return [
    'searxng' => coreui_composer_where($searchUrl),
    'fallback' => $then,
    'deep_fallback' => $backup ? array_merge($then, ['DuckDuckGo']) : $then,
    'weather' => ['Open-Meteo'],
    'mcp' => $mcpUrl === '' ? null : coreui_composer_where($mcpUrl),
  ];
}

/** 0.9.13: where the host of $url lies, as coreui_composer_data_flow() names it (pure). */
function coreui_composer_where(string $url): array {
  $host = strtolower(trim((string)parse_url($url, PHP_URL_HOST), '[]'));
  if ($host !== '' && filter_var($host, FILTER_VALIDATE_IP) !== false) {
    return ['where' => coreui_site_icon_ip_public($host) ? 'external' : 'installation', 'host' => ''];
  }
  $public = $host !== '' ? coreui_site_icon_host($host) : null;
  return $public !== null ? ['where' => 'host', 'host' => $public] : ['where' => 'installation', 'host' => ''];
}

/**
 * 0.9.13: true only for a host the browser worker refuses without asking DNS (host_is_private()
 * in tools/ember_browse_worker.py): no host, localhost and the local name endings, and loopback,
 * private, link-local and unspecified addresses. A subset of the worker's rule, so a server this
 * says yes to is never asked (pure).
 */
function coreui_composer_host_surely_local(string $host): bool {
  $h = rtrim(strtolower(trim($host, " \t[]")), '.');
  if ($h === '') return true;
  if (filter_var($h, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
    $o = array_map('intval', explode('.', $h));
    return $o[0] === 0 || $o[0] === 10 || $o[0] === 127 || ($o[0] === 172 && $o[1] >= 16 && $o[1] <= 31)
      || ($o[0] === 192 && $o[1] === 168) || ($o[0] === 169 && $o[1] === 254);
  }
  if (filter_var($h, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
    $bin = (string)inet_pton($h);
    if (strlen($bin) !== 16) return false;
    if (ltrim(substr($bin, 0, 15), "\0") === '' && ord($bin[15]) <= 1) return true;
    return (ord($bin[0]) & 0xfe) === 0xfc || (ord($bin[0]) === 0xfe && (ord($bin[1]) & 0xc0) === 0x80);
  }
  return $h === 'localhost' || preg_match('~\.(?:localhost|local|internal|lan|home\.arpa)$~D', $h) === 1;
}

/**
 * 0.9.32: a read-only MCP tool name (pure), as tools/coreai_research_mcp.py accepts it (READ_TOOL_PATTERN, the same
 * pattern): one of its parts, split at "_" or "-", is a reading word (search, find, list, get, read, fetch, query,
 * lookup, retrieve) and none is a writing word (delete, create, send, update and others), up to 80 characters,
 * ending with a letter or digit.
 * Until 0.9.32 the name had to start with search_, find_, list_, get_ or read_.
 */
const COREUI_MCP_READ_TOOL = '~^(?=(?:.*[_-])?(?:search|find|list|get|read|fetch|query|lookup|retrieve)(?:[_-]|$))(?!(?:.*[_-])?(?:add|apply|approve|buy|cancel|clear|commit|create|delete|deploy|destroy|disable|drop|edit|enable|exec|execute|grant|insert|install|invite|kill|merge|modify|move|pay|publish|purge|push|put|reject|remove|rename|replace|reset|restart|revoke|run|save|schedule|send|set|share|start|stop|submit|subscribe|sync|transfer|trigger|uninstall|unsubscribe|update|upload|upsert|write)(?:[_-]|$))[a-z](?:[a-z0-9_-]{0,78}[a-z0-9])?\z~i';

function coreui_mcp_read_tool(string $tool): bool {
  return preg_match(COREUI_MCP_READ_TOOL, $tool) === 1;
}

/**
 * 0.9.13: the MCP endpoint Deep Research asks with every search, or '' (pure). Mirrors the worker
 * (tools/coreai_research_mcp.py and its navigation guard): STU_DEEP_RESEARCH_MCP_ENABLED on, an
 * https:// address with a host, a read-only tool name and an allowed argument name. Without
 * STU_EMBER_BROWSE_ALLOW_PRIVATE only a host the worker surely refuses is left out. The worker also
 * asks DNS, so a name that resolves to a private address is still named here although the worker
 * refuses it: the line then says more leaves the server than does, never less.
 */
function coreui_composer_mcp_endpoint(mixed $enabled, mixed $url, mixed $tool, mixed $field, mixed $allowPrivate): string {
  if (!coreui_composer_config_switch($enabled, false)) return '';
  $url = trim((string)$url);
  $tool = trim((string)$tool);
  $field = (string)$field === '' ? 'query' : (string)$field;
  if (!str_starts_with($url, 'https://') || !coreui_mcp_read_tool($tool)
    || !in_array($field, ['query', 'q', 'text', 'search_query'], true)) return '';
  $host = (string)parse_url($url, PHP_URL_HOST);
  if (trim($host, '[]') === '') return '';
  if (coreui_composer_host_surely_local($host) && !coreui_composer_config_switch($allowPrivate, false)) return '';
  return $url;
}
