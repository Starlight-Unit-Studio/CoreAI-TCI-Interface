<?php
declare(strict_types=1);
// CoreAI 0.6.43: a tool chosen in the + menu of the input field.
//   php scripts/composer-intent-selftest.php
// Offline: the marks ([[bild]], [[bild:gross]], [[websuche]], [[recherche]]) are read only at
// the very start and taken out of the text; the chip labels; the instruction in Mara's prompt
// (and the friendly "not available" when the account may not use the tool); a reply without
// the tool's marker gets one with the person's own words; the endpoint's answer for accounts
// and guests; the archive and summary read "(Bild erstellen) ..." (SQLite); and the wiring
// (chat, stream, endpoint, nginx, page).
// 0.9.12 (#452): who gets the data of the web tools (SearXNG here, by public name or external, the
// fallbacks, DuckDuckGo for Deep Research, Open-Meteo) and of an external Core (provider, public host).
if (PHP_SAPI !== 'cli') exit(1);
$root = dirname(__DIR__);
require_once $root . '/api/image_gen.php';
require_once $root . '/api/console_compaction.php';
require_once $root . '/api/ai_settings.php';

function intent_test(bool $ok, string $why): void {
  if (!$ok) { fwrite(STDERR, "Composer intent FAIL: {$why}\n"); exit(1); }
}

// --- Marks --------------------------------------------------------------------------------
intent_test(coreui_composer_intent_peek('[[bild]] ein Fuchs') === ['tool' => 'image', 'size' => 'normal'], 'image');
intent_test(coreui_composer_intent_peek("  [[bild:gross]]\nein Schloss") === ['tool' => 'image', 'size' => 'large'], 'large image, leading space');
intent_test(coreui_composer_intent_peek('[[websuche]] Wetter') === ['tool' => 'web', 'size' => 'normal'], 'web');
intent_test(coreui_composer_intent_peek('[[recherche]] Fahrplan') === ['tool' => 'browse', 'size' => 'normal'], 'browse');
intent_test(coreui_composer_intent_peek('[[recherche]]') === ['tool' => 'browse', 'size' => 'normal'], 'a mark alone (files only)');
foreach (['Ein [[bild]] im Text', '[[BILD]] x', '[[bild:klein]] x', '[bild] x', '[[ bild ]] x', '', '[BILD: a fox]'] as $text) {
  intent_test(coreui_composer_intent_peek($text) === null, 'no mark: ' . $text);
}
intent_test(coreui_composer_intent_strip('[[bild]] ein Fuchs') === 'ein Fuchs', 'strip');
intent_test(coreui_composer_intent_strip("[[websuche]]\n\nWetter") === 'Wetter', 'strip the line break');
intent_test(coreui_composer_intent_strip('[[bild]] [[bild]] x') === '[[bild]] x', 'only the first mark');
intent_test(coreui_composer_intent_strip('ohne Marke') === 'ohne Marke', 'nothing to strip');
$m = '[[bild:gross]] ein Leuchtturm';
$taken = coreui_composer_intent_take($m);
intent_test($taken === ['tool' => 'image', 'size' => 'large'] && $m === 'ein Leuchtturm', 'take');
$m = 'nur Text';
intent_test(coreui_composer_intent_take($m) === null && $m === 'nur Text', 'take without a mark');

foreach (['edit','edit-kreativ','real','kreativ','disclose','edit-disclose'] as $mode) {
  $stored = '[[bild:gross:2:' . $mode . ']] text';
  intent_test(coreui_composer_intent_peek($stored) === ['tool'=>'image','size'=>'large','count'=>2,'image_mode'=>$mode]
    && coreui_composer_intent_strip($stored) === 'text', 'typed image depiction and operation survive storage');
}
intent_test(coreui_composer_intent_peek('[[bild:edit:real]] x') === null
  && coreui_composer_intent_peek('[[bild:edit-kreativ:2]] x') === null, 'invalid image intent combinations remain text');
intent_test(coreui_composer_intent_label(['tool'=>'image','size'=>'normal','image_mode'=>'edit']) === 'Bild bearbeiten',
  'editor intent has an accurate visible action label');

// 0.8.96: "Im Browser erledigen" is a browse intent with write.
intent_test(coreui_composer_intent_peek('[[browser-aufgabe]] Trag mich ins Formular ein') === ['tool' => 'browse', 'size' => 'normal', 'write' => true],
  'browser task mark');
intent_test(coreui_composer_intent_strip('[[browser-aufgabe]] x') === 'x' && coreui_composer_live_browser_selected('[[browser-aufgabe]] x'),
  'the browser task strips and opens the live view');
foreach (['[[browser-aufgabe:x]] y', '[[Browser-Aufgabe]] y', 'Bitte [[browser-aufgabe]]', '[[browseraufgabe]] y'] as $text) {
  intent_test(coreui_composer_intent_peek($text) === null, 'no browser task mark: ' . $text);
}
intent_test(coreui_composer_intent_label(['tool' => 'browse', 'write' => true]) === 'Im Browser erledigen'
  && coreui_composer_intent_readable('[[browser-aufgabe]] Formular') === '(Im Browser erledigen) Formular', 'browser task label');
$taskHint = coreui_composer_intent_hint(['tool' => 'browse', 'size' => 'normal', 'write' => true], true);
intent_test(str_starts_with($taskHint, 'AUSWAHL IM MENUE: Die Person hat "Im Browser erledigen" gewaehlt.')
  && str_contains($taskHint, '[BROWSE: was du auf welcher Webseite erledigen sollst')
  && str_contains($taskHint, 'bestaetigt jedes Absenden, Senden, Speichern oder Loeschen selbst')
  && str_contains($taskHint, 'Kaufen, bezahlen, bestellen und Konten anlegen gibt es nie.'), 'browser task instruction');
intent_test(str_contains(coreui_composer_intent_hint(['tool' => 'browse', 'write' => true], false), '(Aufgaben im Browser zu erledigen)'), 'browser task off');
intent_test(coreui_composer_intent_ensure(['tool' => 'browse', 'write' => true], 'Mach ich.', 'Trag mich bei example.org ein', true)
  === '[BROWSE: Trag mich bei example.org ein]', 'browser task: the browser marker with the person\'s words');
$t = coreui_composer_tools_answer(false, true, true, true, null, true);
intent_test($t['tools']['task'] === ['on' => true, 'why' => ''], 'browser task on');
intent_test(coreui_composer_tools_answer(false, true, true, true)['tools']['task'] === ['on' => false, 'why' => 'Auf diesem Server noch nicht eingerichtet'],
  'browser task without migration 066');
intent_test(coreui_composer_tools_answer(true, true, true, true, null, true)['tools']['task'] === ['on' => false, 'why' => 'Nicht für Gäste'],
  'browser task never for guests');
intent_test(coreui_composer_tools_answer(false, true, true, false, null, true)['tools']['task'] === ['on' => false, 'why' => 'Für dein Konto gerade nicht freigegeben'],
  'browser task needs the browser');

// --- Labels and readable form --------------------------------------------------------------
intent_test(coreui_composer_intent_label(['tool' => 'image', 'size' => 'normal']) === 'Bild erstellen', 'label image');
intent_test(coreui_composer_intent_label(['tool' => 'image', 'size' => 'large']) === 'Bild erstellen (groß)', 'label large');
intent_test(coreui_composer_intent_label(['tool' => 'web']) === 'Websuche' && coreui_composer_intent_label(['tool' => 'browse']) === 'Recherche', 'labels');
intent_test(coreui_composer_intent_label([]) === '', 'no label');
intent_test(coreui_composer_intent_readable('[[bild:gross]] ein Leuchtturm') === '(Bild erstellen (groß)) ein Leuchtturm', 'readable');
intent_test(coreui_composer_intent_readable('[[websuche]]') === '(Websuche)', 'readable without text');
intent_test(coreui_composer_intent_readable('Hallo [[bild]]') === 'Hallo [[bild]]', 'readable without a mark');

// --- Mara's instruction ---------------------------------------------------------------------
$hint = coreui_composer_intent_hint(['tool' => 'image', 'size' => 'normal'], true);
intent_test(str_contains($hint, 'Mara bzw. dein Rufname')
  && str_contains($hint, 'erfinde kein anderes Gesicht'),
  'image composer explains named self-portraits using the account visual identity');
intent_test(str_starts_with($hint, 'AUSWAHL IM MENUE: Die Person hat "Bild erstellen" gewaehlt.')
  && str_contains($hint, 'antworte NUR mit [BILD: ...] oder [BILD ICH: ...] und sonst nichts.'), 'image instruction');
intent_test(str_contains(coreui_composer_intent_hint(['tool' => 'image', 'size' => 'large'], true), '[BILD GROSS: ...] oder [BILD GROSS ICH: ...]'),
  'large image instruction');
intent_test(str_contains(coreui_composer_intent_hint(['tool' => 'web'], true), 'antworte NUR mit [WEB: genaue Suchbegriffe] und sonst nichts.'), 'web instruction');
intent_test(str_contains(coreui_composer_intent_hint(['tool' => 'browse'], true), 'antworte NUR mit [BROWSE: was du herausfinden sollst] und sonst nichts.'),
  'browse instruction');
$offHint = coreui_composer_intent_hint(['tool' => 'image', 'size' => 'normal'], false);
intent_test(str_contains($offHint, 'gerade nicht freigegeben ist (Bilder zu malen)') && str_contains($offHint, 'Sag das kurz und freundlich')
  && !str_contains($offHint, '[BILD'), 'a tool that is off: say so, no marker');
intent_test(str_contains(coreui_composer_intent_hint(['tool' => 'web'], false), '(im Netz zu suchen)'), 'web off');
intent_test(str_contains(coreui_composer_intent_hint(['tool' => 'browse'], false), '(Webseiten zu recherchieren)'), 'browse off');
foreach ([$hint, $offHint] as $h) intent_test(!preg_match('/Modell/u', $h), 'no "Modell" in the instruction');

// --- Not left to chance ---------------------------------------------------------------------
$img = ['tool' => 'image', 'size' => 'normal'];
intent_test(coreui_composer_intent_ensure($img, '[BILD: a red fox in the snow]', 'ein Fuchs', true) === '[BILD: a red fox in the snow]', 'marker kept');
intent_test(coreui_composer_intent_ensure($img, '[BILD: Mara as Superwoman]', 'Zeig dich als Superwoman', true)
  === '[BILD ICH: Mara as Superwoman]', 'old marker upgraded only for explicit self portrait');
intent_test(coreui_composer_intent_ensure($img, '[BILD: faithful photo of Mara Thorne]', 
  'wie siehst du eigentlich aus wenn ich fragen darf? kannste mir das auch auf einem bild zeigen?', true)
  === '[BILD ICH: faithful photo of Mara Thorne]',
  'natural Mara appearance request with image chip still upgrades to reference');
intent_test(coreui_composer_intent_ensure($img, '[BILD ICH: Superwoman over the city]', 'Zeichne Superwoman', true)
  === '[BILD: Superwoman over the city]', 'fictional role cannot force a Mara reference onto unrelated pictures');
intent_test(coreui_composer_intent_ensure($img, '[BILD: a woman with black hair in a spaceship]', 'Mara im Cockpit', true)
  === '[BILD ICH: a woman with black hair in a spaceship]',
  'scene-based Mara requests upgrade generic generated prompts to canonical references');
intent_test(coreui_composer_intent_ensure($img, '[BILD: red dress, cinematic lighting]', 'Ein Bild mit Testalias am Strand', true, 'Testalias')
  === '[BILD ICH: red dress, cinematic lighting]',
  'the account assistant nickname selects its own portrait identity');
intent_test(coreui_composer_intent_ensure($img, '[BILD ICH: Mara in a red evening gown]', 'diesmal im roten Kleid', true)
  === '[BILD ICH: Mara in a red evening gown]',
  'elliptical follow-up does not silently discard an explicit ICH identity marker');
intent_test(coreui_composer_intent_ensure(['tool'=>'image','size'=>'large'], '[BILD GROSS ICH: Mara on a bridge]',
  'noch eins', true) === '[BILD GROSS ICH: Mara on a bridge]',
  'repeated larger portrait keeps the previously chosen ICH binding');
intent_test(coreui_composer_intent_ensure($img, '[BILD ICH: generic woman]', 'Mara, male eine fremde Frau', true)
  === '[BILD: generic woman]', 'vocative Mara plus a DIFFERENT requested woman does not use her photo');

intent_test(coreui_composer_intent_ensure($img, 'Gern male ich dir einen Fuchs!', 'ein roter Fuchs im Schnee', true)
  === '[BILD: ein roter Fuchs im Schnee]', 'no marker: the person\'s words');
intent_test(coreui_composer_intent_ensure(['tool' => 'image', 'size' => 'large'], 'Klar!', 'ein [Schloss] bei Nacht', true)
  === '[BILD GROSS: ein Schloss bei Nacht]', 'large, brackets out of the words');
intent_test(coreui_composer_intent_ensure($img, 'Gern!', 'Zeig dich als Superwoman', true)
  === '[BILD ICH: Zeig dich als Superwoman]', 'self portrait from composer intent');
intent_test(coreui_composer_intent_ensure($img, 'Gern!', 'Nova als Superwoman', true, 'Nova')
  === '[BILD ICH: Nova als Superwoman]', 'renamed TCI in roleplay keeps personal reference');
intent_test(coreui_composer_intent_ensure($img, 'Klar!', 'ab', true) === 'Klar!', 'too few words: nothing forced');
intent_test(coreui_composer_intent_ensure($img, 'Klar!', '', true) === 'Klar!', 'a Stimmsequenz: Mara heard it, nothing forced');
intent_test(coreui_composer_intent_ensure($img, 'Das darf ich hier nicht.', 'ein Fuchs', false) === 'Das darf ich hier nicht.', 'off: nothing forced');
intent_test(coreui_composer_intent_ensure(['tool' => 'web'], 'Moment.', "Wetter\n  Köln morgen", true) === '[WEB: Wetter Köln morgen]', 'web');
intent_test(coreui_composer_intent_ensure(['tool' => 'web'], '[WEB: Wetter Köln]', 'x y z', true) === '[WEB: Wetter Köln]', 'web marker kept');
intent_test(coreui_composer_intent_ensure(['tool' => 'browse'], 'Ich schaue nach.', 'Öffnungszeiten Zoo Köln', true)
  === '[BROWSE: Öffnungszeiten Zoo Köln]', 'browse');
intent_test(coreui_composer_intent_ensure(['tool' => 'browse'], '[browse: Zoo Köln Zeiten]', 'x y z', true) === '[browse: Zoo Köln Zeiten]', 'browse marker kept');
$long = str_repeat('Wort ', 400);
intent_test(mb_strlen(coreui_composer_intent_ensure(['tool' => 'web'], 'x', $long, true)) <= 300 + 7, 'web words capped');
intent_test(mb_strlen(coreui_composer_intent_ensure($img, 'x', $long, true)) <= 1000 + 8, 'image words capped');

// --- The endpoint's answer ------------------------------------------------------------------
$a = coreui_composer_tools_answer(false, true, true, false);
intent_test($a['ok'] === true && $a['guest'] === false && $a['tools']['image'] === ['on' => true, 'why' => '']
  && $a['tools']['browse'] === ['on' => false, 'why' => 'Für dein Konto gerade nicht freigegeben']
  && $a['tools']['deep'] === ['on' => true, 'why' => '']
  && $a['planned'] === ['connectors'], 'account answer (0.7.38: Deep Research is a real tool, only connectors are planned)');
$g = coreui_composer_tools_answer(true, true, true, true, ['enabled'=>true, 'limit'=>3, 'used'=>0, 'left'=>3]);
intent_test($g['tools']['image'] === ['on' => true, 'why' => '', 'limit'=>3, 'left'=>3]
  && $g['tools']['web']['on'] === true && $g['tools']['deep']['on'] === false, 'guests may paint within the owner-approved image budget, no Deep Research');
$gFull = coreui_composer_tools_answer(true, false, true, false, ['enabled'=>true, 'limit'=>3, 'used'=>3, 'left'=>0]);
intent_test($gFull['tools']['image'] === ['on'=>false, 'why'=>'Bildlimit für heute erreicht', 'limit'=>3, 'left'=>0]
  && $gFull['tools']['browse']['on'] === false, 'guest image menu reports the daily limit');
$gOff = coreui_composer_tools_answer(true, false, false, false, ['enabled'=>false, 'limit'=>0, 'left'=>0]);
intent_test($gOff['tools']['image']['on'] === false
  && $gOff['tools']['web']['why'] === 'Im Admin Core für Gäste deaktiviert',
  'guest image switch and web tools can be disabled independently');

// --- 0.9.12 (#452): who gets the data of the web tools ----------------------------------------
$local = coreui_composer_data_flow('http://127.0.0.1:18889/search', [], true, true);
intent_test($local === ['searxng' => ['where' => 'installation', 'host' => ''], 'fallback' => ['Wikipedia'],
  'deep_fallback' => ['Wikipedia', 'DuckDuckGo'], 'weather' => ['Open-Meteo'], 'mcp' => null],
  'the default installation: SearXNG here, Wikipedia, DuckDuckGo for Deep Research, no MCP tool');
foreach (['http://searxng:8080/search', 'http://localhost:8888/search', 'http://10.0.0.5/search', 'http://[::1]:8080/search',
    'http://search.lan/search', 'http://searx.internal/search', 'http://192.168.1.20:8888/search', ''] as $url) {
  intent_test(coreui_composer_data_flow($url, [], false, false)['searxng'] === ['where' => 'installation', 'host' => ''],
    'a private or local SearXNG stays "this installation": ' . $url);
}
intent_test(coreui_composer_data_flow('https://Search.Example.org/search?q=', [], false, false)['searxng'] === ['where' => 'host', 'host' => 'search.example.org'],
  'a public SearXNG name is named');
intent_test(coreui_composer_data_flow('https://9.9.9.9/search', [], false, false)['searxng'] === ['where' => 'external', 'host' => '']
  && coreui_composer_data_flow('https://[2606:4700:4700::1111]/search', [], false, false)['searxng'] === ['where' => 'external', 'host' => '']
  && coreui_composer_data_flow('https://203.0.113.9/search', [], false, false)['searxng']['where'] === 'installation',
  'a public address is external and not named; a documentation or private range is no public address');
$all = coreui_composer_data_flow('http://127.0.0.1:18889/search', ['ollama', 'tavily', 'unknown'], true, false);
intent_test($all['fallback'] === ['Tavily', 'Ollama-Websuche', 'Wikipedia'] && $all['deep_fallback'] === $all['fallback'],
  'the fallbacks in the order they are asked, unknown names left out, no DuckDuckGo when the backup search is off');
intent_test(coreui_composer_data_flow('http://127.0.0.1:18889/search', ['tavily'], false, false)['fallback'] === ['Tavily'], 'Wikipedia switched off');
intent_test(!str_contains(json_encode($all), 'key') && !str_contains(json_encode(coreui_composer_data_flow('https://user:pw@search.example.org:8443/x', [], false, false)), 'pw'),
  'no key, no user, no password, no port in the flow');
$withFlow = coreui_composer_tools_answer(false, true, true, true, null, true, $local);
intent_test($withFlow['flow'] === $local && !array_key_exists('flow', coreui_composer_tools_answer(false, true, true, true, null, true)),
  'the answer carries the flow only when the endpoint gives it');
foreach ([[true, false, true], [false, true, false], ['1', false, true], ['0', true, false], ['', true, false], ['ja', false, true], ['nein', true, false],
    ['on', false, true], ['off', true, false], ['TRUE', false, true], ['False', true, false], ['vielleicht', true, true], ['vielleicht', false, false],
    [null, true, false], [1, false, true], [0, true, false]] as [$value, $default, $want]) {
  intent_test(coreui_composer_config_switch($value, $default) === $want, 'switch ' . var_export($value, true) . ' reads like the worker');
}
// 0.9.13: the MCP tool Deep Research asks with every search, exactly when the worker asks it.
$mcpOn = fn(array $over = []) => coreui_composer_mcp_endpoint(...array_values(array_merge(
  ['enabled' => true, 'url' => 'https://mcp.example.org/rpc', 'tool' => 'search_articles', 'field' => 'query', 'private' => false], $over)));
intent_test($mcpOn() === 'https://mcp.example.org/rpc' && $mcpOn(['enabled' => '1']) !== '' && $mcpOn(['tool' => ' Find_Docs '])
  !== '' && $mcpOn(['field' => '']) !== '' && $mcpOn(['field' => 'search_query']) !== '', 'a switched-on, valid MCP tool is named');
// 0.9.32: the tool names of free public MCP servers count too (a reading word as one part of the name), up to 80
// characters; until 0.9.32 "search" alone and names up to 77 characters with another start were refused.
foreach (['web_search_exa', 'microsoft_docs_search', 'aws___search_documentation', 'search_cloudflare_documentation', 'query-docs',
    'search', 'search_' . str_repeat('a', 73)] as $tool) {
  intent_test($mcpOn(['tool' => $tool]) === 'https://mcp.example.org/rpc', 'a read-only MCP tool of a public server is named: ' . $tool);
}
foreach ([['enabled' => false], ['enabled' => '0'], ['enabled' => null], ['url' => 'http://mcp.example.org/rpc'], ['url' => ''],
    ['url' => 'HTTPS://mcp.example.org/rpc'], ['tool' => 'delete_user'], ['tool' => 'get_and_delete'], ['tool' => 'execute_query'],
    ['tool' => 'deep_researcher_start'], ['tool' => 'web_search-send'], ['tool' => '_search'], ['tool' => 'searchengine'], ['tool' => 'search x'],
    ['tool' => "search_x\nread_y"], ['tool' => 'search_' . str_repeat('a', 74)], ['field' => 'prompt'], ['url' => 'https://10.0.0.5/rpc'],
    ['url' => 'https://mcp.lan/rpc'], ['url' => 'https://localhost/rpc']] as $over) {
  intent_test($mcpOn($over) === '', 'no MCP line when the worker would not ask it: ' . json_encode($over));
}
intent_test($mcpOn(['url' => 'https://10.0.0.5/rpc', 'private' => true]) === 'https://10.0.0.5/rpc'
  && $mcpOn(['url' => 'https://mcp.lan/rpc', 'private' => 'true']) === 'https://mcp.lan/rpc',
  'an MCP server in this network counts only when the browser may reach private addresses');
// The same lists are in scripts/worker-config-selftest.py, checked there against the worker's host_is_private().
$surelyLocal = ['', 'localhost', 'LOCALHOST.', 'api.localhost', 'mcp.local', 'MCP.Local.', 'mcp.internal', 'mcp.lan', 'mcp.home.arpa',
  '0.0.0.0', '10.1.2.3', '127.0.0.1', '172.16.0.1', '172.31.255.255', '192.168.1.10', '169.254.169.254',
  '::1', '[::1]', '::', 'fd00::1', 'fc12:3456::1', 'fe80::1', 'febf::1'];
$askedByDns = ['mcp.example.org', 'mcp.corp', 'mcp', 'mcp.home', 'local.example.org', 'mcp.localdomain', '8.8.8.8', '100.64.0.1',
  '172.15.0.1', '172.32.0.1', '192.169.0.1', '169.255.0.1', '11.0.0.1', '2001:db8::1', 'fec0::1', '::ffff:10.0.0.1', '2606:4700::1111'];
foreach ($surelyLocal as $host) intent_test(coreui_composer_host_surely_local($host), 'the worker refuses without DNS: ' . $host);
foreach ($askedByDns as $host) intent_test(!coreui_composer_host_surely_local($host), 'the worker may ask it after DNS: ' . $host);
intent_test($mcpOn(['url' => 'https://mcp.corp/rpc']) === 'https://mcp.corp/rpc' && $mcpOn(['url' => 'https://100.64.0.1/rpc']) !== ''
  && $mcpOn(['url' => 'https://[fd00::1]/rpc']) === '' && $mcpOn(['url' => 'https://[fd00::1]/rpc', 'private' => '1']) !== ''
  && $mcpOn(['url' => 'https:///rpc', 'private' => true]) === '' && $mcpOn(['url' => 'https://', 'private' => true]) === '',
  'a name the worker resolves itself is named, a sure local address only with private access, an address without host never');
$corp = coreui_composer_data_flow('http://127.0.0.1:18889/search', [], true, true, $mcpOn(['url' => 'https://mcp.corp/rpc']));
intent_test(($corp['mcp']['where'] ?? '') === 'installation', 'a name without a public ending is named as a server of this installation');
$withMcp = coreui_composer_data_flow('http://127.0.0.1:18889/search', [], true, true, 'https://MCP.Example.org/rpc');
intent_test($withMcp['mcp'] === ['where' => 'host', 'host' => 'mcp.example.org']
  && coreui_composer_data_flow('', [], true, true, 'https://9.9.9.9/rpc')['mcp'] === ['where' => 'external', 'host' => '']
  && coreui_composer_data_flow('', [], true, true, 'https://10.0.0.5/rpc')['mcp'] === ['where' => 'installation', 'host' => '']
  && $withMcp['deep_fallback'] === ['Wikipedia', 'DuckDuckGo'],
  'the MCP tool is named like SearXNG, apart from the fallbacks');
$toolsEndpoint = (string)file_get_contents($root . '/api/composer_tools.php');
intent_test(str_contains($toolsEndpoint, '$flow = coreui_composer_data_flow(ember_web_url(), array_keys(coreui_websearch_active($pdo)), coreui_web_wikipedia_enabled(),')
  // 0.9.16: the backup search a run uses, from api/config.local.php or Admin Core.
  && str_contains($toolsEndpoint, "coreui_composer_config_switch(\$research['STU_DEEP_RESEARCH_BACKUP_SEARCH'], true), \$mcp);")
  && !str_contains($toolsEndpoint, "ember_cfg('STU_DEEP_RESEARCH_BACKUP_SEARCH'")
  // 0.9.15: the MCP values a run uses: api/config.local.php first, then Admin Core > Betrieb > Deep Research.
  && str_contains($toolsEndpoint, "require_once __DIR__ . '/deep_research_settings.php';")
  && str_contains($toolsEndpoint, '$research = coreui_deep_research_effective($pdo);')
  && str_contains($toolsEndpoint, "\$mcp = coreui_composer_mcp_endpoint(\$research['STU_DEEP_RESEARCH_MCP_ENABLED'], \$research['STU_DEEP_RESEARCH_MCP_URL'],")
  && str_contains($toolsEndpoint, "\$research['STU_DEEP_RESEARCH_MCP_READ_TOOL'], \$research['STU_DEEP_RESEARCH_MCP_QUERY_FIELD'],")
  && !str_contains($toolsEndpoint, "ember_cfg('STU_DEEP_RESEARCH_MCP_")
  && str_contains($toolsEndpoint, "ember_cfg('STU_EMBER_BROWSE_ALLOW_PRIVATE', false));")
  && str_contains($toolsEndpoint, 'ember_browse_task_allowed($uid), $flow));'),
  'the endpoint builds the flow from the search address, the providers switched on (names only), Wikipedia, the backup search and the MCP tool');
// The external Cores: the provider the Inhaber named and its public host, never the address itself.
intent_test(coreui_ai_external_via(['label' => 'Acme KI', 'base_url' => 'https://api.acme.example/v1']) === ['label' => 'Acme KI', 'host' => 'api.acme.example'],
  'an external provider with its public host');
intent_test(coreui_ai_external_via(['label' => COREUI_PROVIDER_LABEL_DEFAULT, 'base_url' => 'http://192.168.0.4:8000/v1']) === ['label' => '', 'host' => '']
  && coreui_ai_external_via(['label' => 'Labor', 'base_url' => 'http://gpu-box:8000/v1']) === ['label' => 'Labor', 'host' => '']
  && coreui_ai_external_via(['label' => 'Labor', 'base_url' => 'https://203.0.113.9/v1']) === ['label' => 'Labor', 'host' => ''],
  'the default name names no provider; a private name or any address stays unnamed');
$modelsEndpoint = (string)file_get_contents($root . '/api/models.php');
intent_test(str_contains($modelsEndpoint, "'external_via'=>\$externalCores !== [] ? coreui_ai_external_via(\$externalCapability) : null,")
  && str_contains($modelsEndpoint, '$externalCores = coreui_ai_external_cores(stu_pdo(), (int)$uid, $externalCapability);'),
  'api/models.php names the provider only when the account has external Cores');

// --- Archive and summary (SQLite) -----------------------------------------------------------
// 0.8.53: the archive reads UNIX_TIMESTAMP(created_at); SQLite reads the stored time as UTC.
final class IntentTestPdo extends PDO {
  public function prepare(string $query, array $options = []): PDOStatement|false {
    $query = (string)preg_replace('~UNIX_TIMESTAMP\(((?:[^()]|\([^()]*\))*)\)~', "CAST(strftime('%s', $1) AS INTEGER)", $query);
    return parent::prepare($query, $options);
  }
}
$pdo = new IntentTestPdo('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->exec('CREATE TABLE stu_chat_messages (id INTEGER PRIMARY KEY, channel TEXT, user_id INT, session_id TEXT, alliance_id INT,
  deleted_at TEXT, character_id TEXT, character_name TEXT, message TEXT, created_at TEXT)');
$ins = $pdo->prepare("INSERT INTO stu_chat_messages (id, channel, user_id, session_id, character_id, character_name, message, created_at)
  VALUES (?, 'console', 7, 'cs_a', ?, ?, ?, '2026-11-07 10:00:00')");
$ins->execute([1, 'c1', 'Lena', '[[bild]] ein Fuchs']);
$ins->execute([2, 'ember', 'Mara', '[[bild]] bleibt wie es ist']);
$ins->execute([3, 'c1', 'Lena', 'Danke!']);
$rows = coreui_compact_messages($pdo, 7, 'cs_a', 0);
intent_test(array_column($rows, 'message') === ['(Bild erstellen) ein Fuchs', '[[bild]] bleibt wie es ist', 'Danke!'], 'archive rows');
$md = coreui_compact_markdown($rows);
intent_test(str_contains($md, "(Bild erstellen) ein Fuchs\n") && !str_contains($md, '[[bild]] ein Fuchs'), 'archive markdown');
intent_test(str_contains(coreui_compact_prompt('', $rows, 4000), 'Nutzer: (Bild erstellen) ein Fuchs'), 'summary prompt');

// --- Wiring ---------------------------------------------------------------------------------
$chat = (string)file_get_contents($root . '/api/chat.php');
intent_test(str_contains($chat, "require_once __DIR__ . '/console_composer_intent.php';"), 'chat loads the library');
intent_test(substr_count($chat, "\$composerIntent = \$channel === 'console' ? coreui_composer_intent_take(\$userMsg) : null;") === 2,
  'both prompt builders take the mark out');
intent_test(substr_count($chat, "\$intentHint = ember_composer_intent_hint(\$composerIntent, \$imageUrl, \$consoleUid);") === 2, 'both build the instruction');
intent_test(str_contains($chat, "foreach ([\$webHint ?? '', \$browseHint ?? '', \$pyHint ?? '', \$imageHint ?? '', \$intentHint ?? ''] as \$hint) {"),
  'the work loop gets the prompt without the instruction');
intent_test(str_contains($chat, "'image' => ember_image_allowed(\$uid),") && str_contains($chat, "'web' => ember_web_enabled(),")
  && str_contains($chat, "'browse' => empty(\$intent['write']) ? ember_browse_enabled() : ember_browse_task_allowed(\$uid),"),
  'the same switches as the work loop (0.8.96: the browser task also needs a non-guest account and migration 066)');
intent_test(str_contains($chat, "\$known[\$uid] = !coreui_ai_account_is_guest(\$pdo, \$uid) && coreui_browse_write_ready(\$pdo);")
  && str_contains($chat, "if (\$uid <= 0 || !ember_browse_enabled()) return false;"), 'browser task: browser on, no guest, migration 066');
// 0.9.69: or the browser task the person's own TCI starts itself ([ERLEDIGEN: ...]), only from its bound goal; the
// browser right of the TCI is part of ember_browse_task_allowed().
intent_test(str_contains($chat, "\$tciTask = function_exists('coreui_tci_task_goal_is') && coreui_tci_task_goal_is(\$goal);")
  && str_contains($chat, "\$writeScope = ((((\$triggerIntent['tool'] ?? '') === 'browse' && !empty(\$triggerIntent['write'])) || \$tciTask)\n    && ember_browse_task_allowed((int)\$recipientUid)) ? 'write' : null;")
  && str_contains($chat, "\$triggerIntent = is_string(\$triggerMessage) ? coreui_composer_intent_peek(\$triggerMessage) : null;")
  && str_contains($chat, '. ($writeScope !== null ? ", write_scope" : "") . ($speakerSystem !== \'\' ? ", speaker_system" : "") . ")')
  && str_contains($chat, "\$writeScope !== null ? [\$writeScope] : [], \$speakerSystem !== '' ? [\$speakerSystem] : []));"),
  'only the person\'s own [[browser-aufgabe]] message makes a write job; research jobs keep the old insert (0.9.67: a TCI\'s job adds its system text only)');
intent_test(substr_count($chat, "write_scope") === 2, 'chat.php sets write_scope nowhere else');
intent_test(str_contains($chat, "\$maxSteps = \$writeScope === 'write' ? 24 : 12;")
  && str_contains($chat, "\$triggerUid, \$maxSteps, \$model, \$numCtx, \$contextJson],")
  && substr_count($chat, "\$maxSteps") === 3, 'a browser task gets 24 steps, every other browser job 12 as before');
intent_test(str_contains($chat, "if (\$composerIntent !== null && !\$fileTask && \$imageUrl === null && is_string(\$out)) {"), 'ensure runs before the tools');
intent_test(str_contains($chat, "      coreui_composer_intent_strip(\$message)\n"), 'the chat title without the mark');
$stream = (string)file_get_contents($root . '/api/console_stream.php');
intent_test(str_contains($stream, "\$fileTaskHandled = !\$isVisionTurn && \$attachmentIds === [] && \$composerIntentStream === null")
  && str_contains($stream, "|| (\$composerIntentStream !== null && !\$isVisionTurn && !\$fileTaskHandled);"), 'the stream takes the tool path');
$endpoint = (string)file_get_contents($root . '/api/composer_tools.php');
intent_test(str_contains($endpoint, "define('STU_CHAT_LIB', 1);") && str_contains($endpoint, "header('Cache-Control: private, no-store');"), 'endpoint');
foreach (['config/nginx.conf.template', 'config/runtime/nginx.conf.template'] as $f) {
  intent_test(str_contains((string)file_get_contents($root . '/' . $f), '|composer_tools|'), $f);
}
foreach (['scripts/preflight.sh', 'scripts/preflight-native.sh'] as $f) {
  $pre = (string)file_get_contents($root . '/' . $f);
  foreach (['api/console_composer_intent.php', 'api/composer_tools.php', 'js/coreui-composer-menu.js'] as $need) {
    intent_test(str_contains($pre, $need), $f . ' lists ' . $need);
  }
}

echo "CoreAI composer intent: marks only at the start, strip/take, labels, readable archive form, Mara's instruction (and 'not available'), "
  . "marker with the person's words, endpoint answer for accounts and guests, data flow of the web tools and external Cores, "
  . "archive and summary (SQLite), wiring OK\n";

foreach ([1, 2, 4] as $count) {
  foreach (['', ':gross'] as $size) {
    $parsed = coreui_composer_intent_peek('[[bild' . $size . ':' . $count . ']] fox');
    if (($parsed['count'] ?? null) !== $count || coreui_composer_intent_strip('[[bild' . $size . ':' . $count . ']] fox') !== 'fox') throw new RuntimeException('Image count round trip');
  }
}
if (coreui_composer_intent_peek('[[bild:8]] fox') !== null) throw new RuntimeException('Invalid count accepted');
