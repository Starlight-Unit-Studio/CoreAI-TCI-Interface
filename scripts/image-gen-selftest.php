<?php
declare(strict_types=1);
// CoreAI 0.6.39 (P20.5 C): Mara makes images in the chat.
//   php scripts/image-gen-selftest.php
// Offline: the marker ([BILD: ...], [BILD GROSS: ...]), the step in Mara's work loop, the
// prompt hint, the progress titles, the result Mara reads, making an image against a
// stand-in image service (health, queue lease, progress, cancel, wrong PNG, busy) and
// keeping it as a media entry with its description (SQLite), the history line, the
// attachments of an answer, deleting it with its chat, and the wiring (chat, stream,
// switches under Betrieb and per account, migration 026, chat view). With a test database
// (COREUI_SELFTEST_DB=1, never the live one: the model queue is shared by every call): a
// call waiting behind an image waits longer instead of failing, and runs when it is done.
if (PHP_SAPI !== 'cli') exit(1);
$root = dirname(__DIR__);
$tmp = sys_get_temp_dir() . '/coreai-image-gen-' . bin2hex(random_bytes(4));
mkdir($tmp . '/images', 0700, true);
// The live host may have pGen 9B selected. Never use that server-level
// selection in this offline test's fake-user/fake-service scenario.
mkdir($tmp . '/cache', 0700, true);
// Offline fixtures never use an operator's identity or timestamp service.
define('COREUI_ORIGIN_IDENTITY_DIR', $tmp . '/origin-identity');
putenv('COREUI_ORIGIN_IDENTITY_DIR=' . COREUI_ORIGIN_IDENTITY_DIR);
foreach (['COREUI_ORIGIN_KEY_FILE','COREUI_ORIGIN_CERT_FILE','COREUI_ORIGIN_TIMESTAMP_URL'] as $setting) putenv($setting);
define('STU_EMBER_CACHE_DIR', $tmp . '/cache');
define('COREUI_IMAGE_DIR', $tmp . '/images');
require_once $root . '/api/image_gen.php';
// The real chat entrypoint loads compaction before invoking the agent loop.
// This test must do likewise because its archive-marker check is not guarded.
require_once $root . '/api/console_compaction.php';
require_once $root . '/api/console_agent_loop.php';
require_once $root . '/api/console_model_queue.php';

function img_gen_test(bool $ok, string $why): void {
  if (!$ok) { fwrite(STDERR, "Image gen FAIL: {$why}\n"); exit(1); }
}

// --- Marker -----------------------------------------------------------------------------
img_gen_test(coreui_image_extract_marker('[BILD: a red fox in the snow]') === 'a red fox in the snow', 'plain marker');
img_gen_test(coreui_image_extract_marker("Gern!\n[BILD GROSS: a castle at night, moonlight]") === 'GROSS: a castle at night, moonlight', 'big marker');
img_gen_test(coreui_image_extract_marker('[bild groß:  a  cat ]') === 'GROSS: a cat', 'lower case, ß, spaces folded');
img_gen_test(coreui_image_extract_marker('[BILD: ab]') === null && coreui_image_extract_marker('Ich kann dir gern ein Bild malen.') === null
  && coreui_image_extract_marker('[BILD: a [nested] thing]') === null && coreui_image_extract_marker('[BILDER: x y z]') === null,
  'no marker, too short or brackets inside');
img_gen_test(coreui_image_parse_input('GROSS: a castle') === ['size' => 'large', 'prompt' => 'a castle', 'self_reference' => false]
  && coreui_image_parse_input('a fox') === ['size' => 'normal', 'prompt' => 'a fox', 'self_reference' => false], 'size from the input');
img_gen_test(coreui_image_extract_marker('[BILD ICH: Mara in winter]') === 'ICH: Mara in winter'
  && coreui_image_extract_marker('[BILD GROSS ICH: Mara as a captain]') === 'GROSS: ICH: Mara as a captain'
  && coreui_image_parse_input('GROSS: ICH: Mara as a captain') === ['size' => 'large', 'prompt' => 'Mara as a captain', 'self_reference' => true],
  'self portrait marker selects account reference and allows roleplay');
// 0.7.51: the marker takes as much as "limits.prompt_chars" in config/image/mara-image.json allows
// (the operator raised it from 1200 to 4096), never more, and never less than the register says.
$markerLimit = coreui_image_prompt_limit();
$registryLimit = (int)(json_decode((string)file_get_contents($root . '/config/image/mara-image.json'), true)['limits']['prompt_chars'] ?? 0);
img_gen_test($markerLimit === $registryLimit && $markerLimit >= 1200, 'the marker limit is the register limit: ' . $markerLimit . ' / ' . $registryLimit);
img_gen_test(coreui_image_prompt_limit(['limits' => ['prompt_chars' => 4096]]) === 4096 && coreui_image_prompt_limit([]) === 1200
  && coreui_image_prompt_limit(['limits' => ['prompt_chars' => 0]]) === 3 && coreui_image_prompt_limit(['limits' => ['prompt_chars' => 999999]]) === 20000,
  'limit from the register, 1200 without one, kept inside sane bounds');
$fullMarker = str_repeat('a', $markerLimit);
img_gen_test(coreui_image_extract_marker('[BILD: ' . $fullMarker . ']') === $fullMarker && preg_last_error() === PREG_NO_ERROR,
  'a description as long as the limit is taken');
img_gen_test(coreui_image_extract_marker('[BILD: ' . $fullMarker . 'a]') === null && preg_last_error() === PREG_NO_ERROR,
  'one character more than the limit is no marker');
img_gen_test($markerLimit < 1300 || coreui_image_extract_marker('Gern! [BILD GROSS ICH: ' . str_repeat('ä🙂 ', 400) . 'ende] Fertig.')
    === 'GROSS: ICH: ' . str_repeat('ä🙂 ', 400) . 'ende', 'a long description with umlauts and emoji (1204 characters) keeps every character');
img_gen_test(coreui_image_extract_marker('[BILD: ' . str_repeat('a', 1200) . ']', 1200) === str_repeat('a', 1200)
  && coreui_image_extract_marker('[BILD: ' . str_repeat('a', 1201) . ']', 1200) === null
  && coreui_image_extract_marker('[BILD: ' . str_repeat('a', 1201) . ']', 4096) === str_repeat('a', 1201)
  && coreui_image_extract_marker('[BILD: abc]', 0) === 'abc', 'an explicit limit decides; a senseless one still reads three characters');
img_gen_test(coreui_image_extract_marker('[BILD: ' . str_repeat('x', 200000)) === null && preg_last_error() === PREG_NO_ERROR,
  'a marker that never closes is no marker and no PCRE error');
img_gen_test(coreui_image_is_self_request('Zeig dich als Superwoman')
  && coreui_image_is_self_request('Ein Bild von dir auf der Bruecke')
  && !coreui_image_is_self_request('Zeichne Superwoman')
  && !coreui_image_is_self_request('Mal eine Katze'), 'self request never changes unrelated images');

// 0.6.66: scene-based and conversational requests must ALWAYS route Mara's own
// visual identity to the account/gallery reference, not to random text-to-image.
foreach ([
  'Ein Bild mit Mara auf einer fremden Raumstation',
  'Mara im Cockpit bei Nacht',
  'Mara am Strand im roten Kleid',
  'Erstelle eine Szene mit Mara und einem Raumschiff',
  'Bitte zeige dich in einer Raumstation',
  'Generier dich als Pilotin',
  'Ein Bild, auf dem du stehst',
  'Wie du im Pilotensitz sitzt',
  'Mara, wie würdest du selbst aussehen?',
  'Ein Porträt von Testalias im Maschinenraum',
  'Testalias bei einem Konzert',
] as $phrase) {
  img_gen_test(coreui_image_is_self_request($phrase, 'Testalias'), 'Self portrait scene recognized: ' . $phrase);
}
foreach ([
  'Mara, male eine fremde Frau',
  'Mara, zeichne Superwoman',
  'Mara, generiere eine Katze auf dem Mond',
  'Ein Bild von einer unbekannten Frau',
  'Zeichne Superwoman',
  'Ein Bild von einer Katze',
] as $phrase) {
  img_gen_test(!coreui_image_is_self_request($phrase, 'Testalias'), 'Other subject never becomes Mara: ' . $phrase);
}
img_gen_test(coreui_image_parse_input(coreui_image_tool_for_request(
  ['tool'=>'image', 'input'=>'A red-dressed woman standing in the cockpit'],
  'Mara im Cockpit bei Nacht', 'Testalias')['input'])['self_reference'] === true,
  'generic model wording cannot suppress the canonical self reference');
img_gen_test(coreui_image_may_continue_self_portrait('diesmal im roten Kleid')
  && coreui_image_may_continue_self_portrait('noch eins')
  && coreui_image_may_continue_self_portrait('now as a pilot')
  && !coreui_image_may_continue_self_portrait('Zeichne Superwoman')
  && !coreui_image_may_continue_self_portrait('diesmal eine Katze'),
  'contextual portrait continuation retains model-selected ICH only');

// Regression: a natural request to show Mara's real appearance formerly used
// [BILD:] without reference, so Flux invented a new face and neon circuitry.
$appearanceQuestion = 'wie siehst du eigentlich aus wenn ich fragen darf? kannste mir das auch auf einem bild zeigen?';
img_gen_test(coreui_image_is_self_request($appearanceQuestion)
  && coreui_image_is_self_request('Wie siehst du aus?')
  && coreui_image_is_self_request('Wie sieht Mara Thorne aus?')
  && coreui_image_is_self_request('Wie sieht Nova aus?', 'Nova')
  && coreui_image_is_self_request('Show me what you look like.')
  && !coreui_image_is_self_request('Wie siehst du das aus deiner Perspektive?')
  && !coreui_image_is_self_request('Zeichne Superwoman')
  && !coreui_image_is_self_request('Ein Bild von einer Katze'),
  'natural appearance intent is about the TCI, never generic image subjects');
$plainTool = ['tool'=>'image', 'input'=>'A representation of Mara Thorne on a spaceship'];
$portraitTool = coreui_image_tool_for_request($plainTool, $appearanceQuestion, 'Mara');
img_gen_test($portraitTool === ['tool'=>'image', 'input'=>'ICH: A representation of Mara Thorne on a spaceship']
  && coreui_image_parse_input($portraitTool['input'])['self_reference'] === true,
  'natural text question passes the personal portrait to FLUX');
$largeTool = ['tool'=>'image', 'input'=>'GROSS: Mara as Superwoman'];
img_gen_test(coreui_image_tool_for_request($largeTool, 'Zeig dich als Superwoman')['input'] === 'GROSS: ICH: Mara as Superwoman'
  && coreui_image_tool_for_request($plainTool, 'Zeichne Superwoman') === $plainTool
  && coreui_image_tool_for_request($plainTool, 'Mal eine Katze') === $plainTool
  && coreui_image_tool_for_request(['tool'=>'web', 'input'=>'Mara'], $appearanceQuestion)['tool'] === 'web'
  && coreui_image_tool_for_request(['tool'=>'image', 'input'=>'ICH: Mara in winter'], $appearanceQuestion)['input'] === 'ICH: Mara in winter',
  'keep roleplay, normal picture requests and existing explicit marker stable');

// Current-turn uploads: only the owner and the exact stored image filename can be forwarded.
$idA = str_repeat('a', 32);
$idB = str_repeat('b', 32);
$first = ['user_id'=>7, 'kind'=>'image', 'uuid'=>$idA, 'stored_name'=>$idA . '.png',
  'rel_path'=>'assets/chat_media/' . $idA . '.png', 'mime_type'=>'image/png', 'file_size'=>512];
$second = ['user_id'=>7, 'kind'=>'image', 'uuid'=>$idB, 'stored_name'=>$idB . '.jpg',
  'rel_path'=>'assets/chat_media/' . $idB . '.jpg', 'mime_type'=>'image/jpeg', 'file_size'=>512];
img_gen_test(coreui_image_media_reference_token($first, 7) === 'upload:' . $idA . '.png'
  && coreui_image_media_reference_token($second, 7) === 'upload:' . $idB . '.jpg'
  && coreui_image_media_reference_token($first, 8) === null
  && coreui_image_media_reference_token($first + ['invalid'=>1], 0) === null
  && coreui_image_media_reference_token(array_replace($first, ['rel_path'=>'assets/chat_media/../../secret.png']), 7) === null
  && coreui_image_media_reference_token(array_replace($first, ['kind'=>'audio']), 7) === null
  && coreui_image_media_reference_token(array_replace($first, ['file_size'=>9000000]), 7) === null,
  'uploaded references require exact account ownership, media kind and safe paths');
img_gen_test(coreui_image_attachment_creation_requested('Erstelle ein Bild, in dem die beiden Figuren gegeneinander kaempfen')
  && coreui_image_attachment_creation_requested('Lass die beiden Figuren gegeneinander kämpfen')
  && coreui_image_attachment_creation_requested('Create an image of the two characters fighting')
  && coreui_image_attachment_creation_requested('Kannste du die beiden gegeneinander kämpfen lassen?')
  && coreui_image_attachment_creation_requested('Lass sie im Schnee kämpfen', ['tool'=>'image'])
  && !coreui_image_attachment_creation_requested('Analysiere diese beiden Bilder')
  && !coreui_image_attachment_creation_requested('Was zeigen die Fotos?')
  && !coreui_image_attachment_creation_requested('Kannst du Bilder lesen?'),
  'generating with references is distinct from merely analyzing images');
img_gen_test(str_contains(coreui_image_attachment_fallback_prompt('Lass die beiden kämpfen', 'Zwei Figuren in Ruestung'),
  'Zwei Figuren in Ruestung'), 'if vision gives only prose, generation gets a proper fallback prompt');
$styleFallback = coreui_image_attachment_fallback_prompt(
  'Use the reference for style only, draw a new castle', 'Two people in armor');
img_gen_test(str_contains($styleFallback, 'ONLY as visual style guides')
  && !str_contains($styleFallback, 'Two people in armor'),
  'a style-only Vision fallback must not recreate unrelated pictured characters');

// Finite batches: default/invalid counts, serial success, partial failure, cancel and one final model response.
foreach ([1, 2, 4, 9, '4', null] as $count) {
  $calls = 0;
  $answer = coreui_image_batch_run($count, static function () use (&$calls): array { $calls++; return ['ok'=>true]; }, static fn(): bool => false);
  img_gen_test($calls === (in_array($count, [1, 2, 4], true) ? $count : 1), 'batch count enforced');
}
$calls = 0;
$partial = coreui_image_batch_run(4, static function () use (&$calls): array {
  return ++$calls === 1 ? ['ok'=>true] : ['ok'=>false, 'error'=>'image_memory'];
}, static fn(): bool => false);
img_gen_test($calls === 2 && str_contains($partial, '1 von 4') && !str_contains($partial, 'KEIN Bild'), 'stop on error and retain partial result');
$calls = 0;
coreui_image_batch_run(4, static function () use (&$calls): array { $calls++; return ['ok'=>true]; }, static function () use (&$calls): bool { return $calls === 1; });
img_gen_test($calls === 1, 'cancel between images');
$modelCalls = 0;
$toolCalls = 0;
$prompts = [];
$loop = coreui_agent_loop_run('[BILD: a fox]', ['tool'=>'image', 'input'=>'a fox'], 'Make an image', ['image'], 0,
  static function (string $p) use (&$modelCalls,&$prompts): string {
    $modelCalls++;
    $prompts[] = $p;
    return 'Das Bild ist fertig! Ich habe einen Fuchs im Schnee entworfen.';
  },
  static function () use (&$toolCalls): string { $toolCalls++; return 'Ich habe ein Bild erstellt.'; },
  static function (): void {}, static fn(): bool => false);
img_gen_test($modelCalls === 1 && $toolCalls === 1
  && $loop['out'] === 'Das Bild ist fertig! Ich habe einen Fuchs im Schnee entworfen.'
  && !empty($loop['terminal']) && count($prompts) === 1
  && str_contains($prompts[0], 'BESTAETIGTE BILDWERKZEUGERGEBNISSE')
  && str_contains($prompts[0], 'Ich habe ein Bild erstellt.'),
  'exactly one Mara-authored image follow-up with confirmed tool result');
$modelCalls = 0;
$toolCalls = 0;
$loop = coreui_agent_loop_run('[BILD: a fox]', ['tool'=>'image','input'=>'a fox'], 'Make an image', ['image'], 0,
  static function () use (&$modelCalls): string { $modelCalls++; return '[BILD: another fox]'; },
  static function () use (&$toolCalls): string { $toolCalls++; return 'Ich habe ein Bild erstellt.'; },
  static function (): void {}, static fn(): bool => false);
img_gen_test($modelCalls === 1 && $toolCalls === 1
  && $loop['out'] === 'Ich habe ein Bild erstellt.',
  'model cannot force a second image or leak a tool marker');
$modelCalls = 0;
$loop = coreui_agent_loop_run('[BILD: a fox]', ['tool'=>'image','input'=>'a fox'], 'Make an image', ['image'], 0,
  static function () use (&$modelCalls): string { $modelCalls++; return 'ignore'; },
  static fn(): string => 'Ich habe ein Bild erstellt.',
  static function (): void {}, static fn(): bool => true);
img_gen_test($modelCalls === 0 && $loop['out'] === 'Ich habe ein Bild erstellt.', 'no model follow-up after cancel');
$loop = coreui_agent_loop_run('[BILD: a fox]', ['tool'=>'image','input'=>'a fox'], 'Make an image', ['image'], 0,
  static fn(): ?string => null,
  static fn(): string => 'Ich konnte kein Bild erstellen.',
  static function (): void {}, static fn(): bool => false);
img_gen_test($loop['out'] === 'Ich konnte kein Bild erstellen.', 'model failure keeps honest tool result');

// The after-image review is a single Vision-aware call, not an independent
// model trigger or a second chance to generate another image.
$textCalls = 0; $reviewCalls = 0; $toolCalls = 0;
$loop = coreui_agent_loop_run('[BILD: a fox]', ['tool'=>'image', 'input'=>'a fox'],
  'Make an image', ['image'], 0,
  static function () use (&$textCalls): string { $textCalls++; return 'Blindtext'; },
  static function () use (&$toolCalls): string { $toolCalls++; return 'Ich habe ein Bild erstellt.'; },
  static function (): void {}, static fn(): bool => false, null,
  static function (string $prompt) use (&$reviewCalls): string {
    $reviewCalls++;
    img_gen_test(str_contains($prompt, 'BESTAETIGTE BILDWERKZEUGERGEBNISSE')
      && str_contains($prompt, 'Vision-Eingabe'), 'review keeps confirmed result and vision instruction');
    return 'Ich sehe einen roten Fuchs im Schnee.';
  });
img_gen_test($reviewCalls === 1 && $textCalls === 0 && $toolCalls === 1
  && $loop['out'] === 'Ich sehe einen roten Fuchs im Schnee.' && !empty($loop['terminal']),
  'exactly one image-review callback, no blind text model or repeated image generation');
$textCalls = 0; $reviewCalls = 0; $toolCalls = 0;
$loop = coreui_agent_loop_run('[BILD: a fox]', ['tool'=>'image','input'=>'a fox'],
  'Make an image', ['image'], 0,
  static function () use (&$textCalls): string { $textCalls++; return 'Blindtext'; },
  static function () use (&$toolCalls): string { $toolCalls++; return 'Bild fertig'; },
  static function (): void {}, static fn(): bool => false, null,
  static function () use (&$reviewCalls): string { $reviewCalls++; return '[BILD: again and again]'; });
img_gen_test($reviewCalls === 1 && $textCalls === 0 && $toolCalls === 1
  && $loop['out'] === 'Bild fertig',
  'a malicious or confused Vision response cannot start another image tool');
$reviewCalls = 0;
$loop = coreui_agent_loop_run('[BILD: a fox]', ['tool'=>'image', 'input'=>'a fox'],
  'Make an image', ['image'], 0,
  static fn(): string => 'Text',
  static fn(): string => 'Bild fertig',
  static function (): void {}, static fn(): bool => true, null,
  static function () use (&$reviewCalls): string { $reviewCalls++; return 'Should not run'; });
img_gen_test($reviewCalls === 0 && $loop['out'] === 'Bild fertig',
  'cancel skips the image-review callback');


// Runtime wiring: both normal chat and the existing attachment/voice route must
// pass the completed images through the existing native Ollama Vision path.
$chatSource = (string)file_get_contents($root . '/api/chat.php');
img_gen_test(str_contains($chatSource, 'function ember_generated_image_review(')
  && substr_count($chatSource, 'static fn(string $prompt): ?string => ember_generated_image_review(') === 2
  && str_contains($chatSource, "function_exists('coreui_image_dir') ? coreui_image_dir() : ''"),
  'normal and vision/voice agent loops wire a private generated PNG into native Ollama Vision');
img_gen_test(str_contains($chatSource, '$options, $paths, $think, false)')
  && str_contains($chatSource, "image_vision_unavailable"),
  'Vision image bytes reach the selected Core, with a truthful fallback for text-only Cores');

// --- Registry ---------------------------------------------------------------------------
$registry = coreui_image_registry();
img_gen_test(($registry['model']['id'] ?? '') === 'flux2-klein-4b' && coreui_image_size_label('normal') === '512 × 512'
  && coreui_image_size_label('large') === '1024 × 1024', 'the registry: FLUX.2-klein 4B, 512 and 1024');
$pinned = $registry;
foreach ($pinned['files'] as $i => $f) { $pinned['files'][$i]['revision'] = str_repeat('a', 40); $pinned['files'][$i]['sha256'] = str_repeat('b', 64); }
img_gen_test(coreui_image_registry_pinned($pinned), 'pinned registry');
$half = $pinned;
$half['files'][2]['sha256'] = '';
img_gen_test(!coreui_image_registry_pinned($half), 'one missing SHA-256: not usable');
img_gen_test(coreui_image_registry_pinned($registry), 'the registry is pinned (revision and SHA-256 of every file)');

// --- Work loop --------------------------------------------------------------------------
$tool = coreui_agent_next_tool('Klar, ich male es dir. [BILD: a red fox in the snow at sunrise]', ['web', 'image']);
img_gen_test($tool === ['tool' => 'image', 'input' => 'a red fox in the snow at sunrise'], 'the loop finds the image step');
img_gen_test(coreui_agent_next_tool('[BILD: a red fox in the snow]', ['web']) === null, 'not allowed: no step');
img_gen_test(coreui_agent_step_title($tool, 1, 6) === 'Schritt 1 von 6: Bild', 'step title');
img_gen_test(coreui_agent_step_note(['tool' => 'image', 'input' => 'GROSS: a castle at night']) === 'Ich male: a castle at night',
  'Mara says in first person what she paints, without the size word');
img_gen_test(str_contains(coreui_agent_tool_menu(['image']), '[BILD ICH: Bildbeschreibung auf Englisch]'),
  'the menu names the marker');
$hint = coreui_image_capability_hint(false);
img_gen_test(str_contains($hint, '[BILD ICH: ausfuehrliche Bildbeschreibung auf Englisch') && str_contains($hint, '[BILD GROSS: ...] bzw. [BILD GROSS ICH: ...] (1024 × 1024')
  && str_contains($hint, 'Standard sind 512 × 512 Pixel') && str_contains($hint, 'Ohne Bildwunsch malst du nichts')
  && !str_contains($hint, 'Modell'), 'the prompt hint: 512 normal, big only on request, no image without a wish');
img_gen_test(str_contains(coreui_image_capability_hint(true), '[BILD GROSS ICH: ...]'), 'compact hint');
img_gen_test(str_contains(coreui_image_capability_hint(true), 'Szenen mit Mara Thorne')
  && str_contains(coreui_image_capability_hint(false), "Auch bei Szenen wie 'Mara im Cockpit'")
  && str_contains(coreui_image_capability_hint(false), 'auch bei 2/4 Bildern'),
  'both image prompt variants explicitly keep Mara and alias scenes bound to the same visual identity');
img_gen_test(str_contains(coreui_image_capability_hint(false), 'Die technische TCI-Identitaet bedeutet NICHT'),
  'appearance prompt does not invent cybernetic facial implants');
img_gen_test(str_contains(coreui_image_capability_hint(true), 'Dein aktives Profilbild zeigt DICH SELBST als TCI: Mara Thorne')
  && str_contains(coreui_image_capability_hint(false), 'Das aktive Profilbild zeigt DICH SELBST, TCI: Mara Thorne')
  && str_contains(coreui_image_capability_hint(false), 'kein Foto einer Person, die dir nur aehnlich sieht')
  && str_contains(coreui_image_capability_hint(false), 'der Bilddienst erhaelt dieses Foto als verbindliche Selbstreferenz'),
  'Both small and large Cores recognize the portrait as the TCI herself');

// --- Progress and result ----------------------------------------------------------------
img_gen_test(coreui_image_progress_title(['phase' => 'load']) === 'Bild: Gewichte werden geladen'
  && coreui_image_progress_title(['phase' => 'text']) === 'Bild: Beschreibung wird gelesen'
  && coreui_image_progress_title(['phase' => 'sampling', 'step' => 0, 'steps' => 4]) === 'Bild: Schritt 1 von 4'
  && coreui_image_progress_title(['phase' => 'sampling', 'step' => 2, 'steps' => 4]) === 'Bild: Schritt 3 von 4'
  && coreui_image_progress_title(['phase' => 'sampling', 'step' => 4, 'steps' => 4]) === 'Bild: Schritt 4 von 4'
  && coreui_image_progress_title(['phase' => 'decode']) === 'Bild: Pixel werden berechnet', 'progress titles');
// 0.6.41: what the progress card in the chat gets with every step (js/coreui-image-progress.js).
img_gen_test(coreui_image_progress_meta(['phase' => 'sampling', 'step' => 2, 'steps' => 4, 'width' => 1024])
  === ['source' => 'image', 'reason' => 'image_sampling', 'step' => 2, 'steps' => 4, 'image_px' => 1024]
  && coreui_image_progress_meta(['phase' => 'save', 'step' => 4, 'steps' => 4, 'width' => 512])['reason'] === 'image_decode'
  && coreui_image_progress_meta(['phase' => '<x>'])['reason'] === 'image_load', 'progress data for the card');
$timeReg = coreui_image_registry();
img_gen_test(coreui_image_wait_seconds([], $timeReg, 'normal') === 360
  && coreui_image_wait_seconds(['time_limit_s'=>300], $timeReg, 'normal') === 360
  && coreui_image_wait_seconds(['time_limit_s'=>375], $timeReg, 'normal') === 435
  && coreui_image_wait_seconds(['time_limit_s'=>675], $timeReg, 'normal') === 735
  && coreui_image_wait_seconds(['time_limit_s'=>1000], $timeReg, 'normal') === 1060
  && coreui_image_wait_seconds([], $timeReg, 'large') === 780
  && coreui_image_wait_seconds(['time_limit_s'=>500000], $timeReg, 'normal') === 7260,
  'PHP uses the worker limit with bounded headroom, including 5 references');
$timing = coreui_image_progress_meta([
  'phase'=>'sampling','step'=>3,'steps'=>4, 'model'=>'flux2-klein-4b',
  'text_encoder'=>'ponpoke-uncensored-q8_0', 'reference_count'=>5,
  'time_limit_s'=>675, 'elapsed_s'=>312.4, 'peak_rss_mb'=>10240.9,
  'log'=>'PRIVATE RAW WORKER LOG', 'prompt'=>'SECRET IMAGE PROMPT',
]);
img_gen_test(($timing['time_limit_s'] ?? null) === 675
  && ($timing['elapsed_s'] ?? null) === 312
  && ($timing['peak_rss_mb'] ?? null) === 10241
  && ($timing['reference_count'] ?? null) === 5
  && ($timing['image_encoder'] ?? null) === 'ponpoke-uncensored-q8_0'
  && !isset($timing['log']) && !isset($timing['prompt']),
  'reference-aware worker telemetry is numeric and cannot leak private data');
foreach (['load', 'text', 'sampling', 'decode', 'x'] as $phase) {
  img_gen_test(preg_match('/^[a-zA-Z0-9 \-.,:()\/]{3,110}$/D', coreui_image_progress_title(['phase' => $phase, 'step' => 1, 'steps' => 4])) === 1,
    'the work store accepts the title of ' . $phase);
}
$ok = coreui_image_result_text(['ok' => true, 'width' => 512, 'height' => 512, 'seconds' => 62.6]);
img_gen_test(str_contains($ok, 'Das Bild ist fertig (512 × 512 Pixel, 63 Sekunden) und ist als Bildanhang deiner Antwort gespeichert')
  && str_contains($ok, 'echten Vision-Input') && str_contains($ok, 'keine Einzelheiten'),
  'success: Mara can see actual generated pixels when Vision is available');
$failed = coreui_image_result_text(['ok' => false, 'error' => 'image_loading', 'detail' => '42']);
img_gen_test(str_starts_with($failed, 'Es gibt KEIN Bild:') && str_contains($failed, '(42 Prozent)')
  && str_contains($failed, 'behaupte nicht, dass ein Bild da ist'), 'failure: no claimed image');

// --- Making an image against a stand-in service -----------------------------------------
function img_gen_png(int $w, int $h): string {
  $chunk = static fn(string $k, string $d): string => pack('N', strlen($d)) . $k . $d . pack('N', crc32($k . $d));
  $raw = str_repeat("\0" . str_repeat("\x10\x20\x30", $w), $h);
  return "\x89PNG\r\n\x1a\n" . $chunk('IHDR', pack('NNCCCCC', $w, $h, 8, 2, 0, 0, 0)) . $chunk('IDAT', gzcompress($raw)) . $chunk('IEND', '');
}
img_gen_test(coreui_image_png_size(img_gen_png(64, 32)) === [64, 32] && coreui_image_png_size('nope') === null, 'PNG size');

$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec('CREATE TABLE stu_console_media (id INTEGER PRIMARY KEY AUTOINCREMENT, uuid TEXT UNIQUE, user_id INT, character_id TEXT, kind TEXT,
  orig_name TEXT, stored_name TEXT, rel_path TEXT, public_url TEXT, mime_type TEXT, file_size INT, created_at TEXT DEFAULT CURRENT_TIMESTAMP)');
$pdo->exec('CREATE TABLE stu_console_message_attachments (message_id INT, media_uuid TEXT, user_id INT, position INT, created_at TEXT)');

$fake = static function (array $script) {
  $GLOBALS['img_calls'] = [];
  return static function (string $method, string $path, ?array $body = null, int $timeout = 10) use (&$script): array {
    $GLOBALS['img_calls'][] = [$method, $path, $body];
    foreach ($script as $i => [$m, $p, $answer]) {
      if ($m === $method && $p === $path) {
        if (is_array($answer) && array_is_list($answer) && isset($answer[0]) && is_array($answer[0]) && count($answer) > 1) {
          $script[$i][2] = array_slice($answer, 1);
          return $answer[0];
        }
        return is_array($answer) && array_is_list($answer) && isset($answer[0]) && is_array($answer[0]) ? $answer[0] : $answer;
      }
    }
    return [404, ['ok' => false, 'error' => 'not_found'], ''];
  };
};
$ready = [200, ['ok' => true, 'ready' => true, 'loading' => false], ''];
$jobId = str_repeat('c', 32);
$job = static fn(string $state, string $phase, int $step = 0) => [200, ['ok' => true, 'job' => ['id' => $jobId, 'state' => $state, 'phase' => $phase,
  'step' => $step, 'steps' => 4, 'width' => 512, 'height' => 512, 'seed' => 7, 'seconds' => 61.8, 'error' => '']], ''];
$leases = 0; $unleases = 0;
$lease = static function () use (&$leases) { $leases++; return 'db_lock'; };
$unlease = static function ($slot) use (&$unleases): void { $unleases++; };
$never = static fn(): bool => false;

// Not ready: no lease, the reason with its percent.
$http = $fake([['GET', '/health', [200, ['ok' => true, 'ready' => false, 'loading' => true, 'weights' => ['have' => 1, 'total' => 2]], '']]]);
$r = coreui_image_generate($pdo, 5, 'ember', 'a fox', 'normal', $lease, $unlease, static function (): void {}, $never, $http);
img_gen_test($r['ok'] === false && $r['error'] === 'image_loading' && $r['detail'] === '50' && $leases === 0, 'loading weights: no job, no queue');
$http = $fake([]);
$r = coreui_image_generate($pdo, 5, 'ember', 'a fox', 'normal', $lease, $unlease, static function (): void {}, $never, $http);
img_gen_test($r['error'] === 'image_unreachable' && $leases === 0, 'no service: no queue');
$http = $fake([['GET', '/health', $ready]]);
$r = coreui_image_generate($pdo, 5, 'ember', 'a fox', 'normal', static fn() => false, $unlease, static function (): void {}, $never, $http);
img_gen_test($r['error'] === 'model_queue_timeout' && count($GLOBALS['img_calls']) === 1, 'queue not free: no job started');
$r = coreui_image_generate($pdo, 5, 'ember', '   ', 'normal', $lease, $unlease, static function (): void {}, $never, $http);
img_gen_test($r['error'] === 'bad_prompt', 'empty description');
// 0.7.51: the request takes the same limit as the marker.
$r = coreui_image_generate($pdo, 5, 'ember', str_repeat('a', $markerLimit + 1), 'normal', $lease, $unlease, static function (): void {}, $never, $http);
img_gen_test($r['error'] === 'bad_prompt', 'one character more than the limit is refused');
$http = $fake([['GET', '/health', [200, ['ok' => true, 'ready' => false, 'loading' => true, 'weights' => ['have' => 1, 'total' => 2]], '']]]);
$r = coreui_image_generate($pdo, 5, 'ember', str_repeat('a', $markerLimit), 'normal', $lease, $unlease, static function (): void {}, $never, $http);
img_gen_test($r['error'] === 'image_loading', 'a description as long as the limit passes the length check: ' . $r['error']);
$http = $fake([['GET', '/health', $ready]]);
$r = coreui_image_generate($pdo, 5, 'ember', 'a fox', 'huge', $lease, $unlease, static function (): void {}, $never, $http);
img_gen_test($r['error'] === 'bad_size', 'unknown size');

// Profile modes never depend on whether a user happened to accept the license.
// Standard always routes to the original encoder; Magic requires a personal
// receipt and explicitly requests a verified Magic component.
require_once $root . '/api/pgen.php';
$pdo->exec('CREATE TABLE stu_coreui_pgen_user_licenses (
  user_id INTEGER PRIMARY KEY, license_sha256 CHAR(64) NOT NULL, accepted_at DATETIME NOT NULL)');
$profilePath = coreui_pgen_file();
$phpWriteProfile = static function (string $profile) use ($profilePath): void {
  file_put_contents($profilePath, json_encode(['model'=>$profile]));
};
$phpWriteProfile(COREUI_PGEN_4B_MAGIC);
$http = $fake([['GET', '/health', $ready]]);
$oldLeases = $leases; $oldUnleases = $unleases;
$magicDenied = coreui_image_generate($pdo, 5, 'ember', 'a galaxy', 'normal',
  $lease, $unlease, static function (): void {}, $never, $http);
img_gen_test(($magicDenied['error'] ?? null) === 'license_accept_required'
  && count($GLOBALS['img_calls']) === 1 && $leases === $oldLeases + 1
  && $unleases === $oldUnleases + 1,
  'Magic never executes without this user license');
coreui_generator_license_user_accept($pdo, 5, coreui_generator_license_hash());
$http = $fake([['GET', '/health', $ready], ['POST', '/jobs',
  [503, ['ok'=>false,'error'=>'image_busy'], '']]]);
$magic = coreui_image_generate($pdo, 5, 'ember', 'a galaxy', 'normal',
  $lease, $unlease, static function (): void {}, $never, $http);
img_gen_test($magic['error'] === 'image_busy'
  && $GLOBALS['img_calls'][1][2]['model'] === COREUI_PGEN_STANDARD
  && $GLOBALS['img_calls'][1][2]['mode'] === 'magic'
  && $GLOBALS['img_calls'][1][2]['user_license_accepted'] === true,
  '4B Magic routes explicitly without exposing an encoder path');
$phpWriteProfile(COREUI_PGEN_4B_STANDARD);
$http = $fake([['GET', '/health', $ready], ['POST', '/jobs',
  [503, ['ok'=>false,'error'=>'image_busy'], '']]]);
$standard = coreui_image_generate($pdo, 5, 'ember', 'a galaxy', 'normal',
  $lease, $unlease, static function (): void {}, $never, $http);
img_gen_test($standard['error'] === 'image_busy'
  && $GLOBALS['img_calls'][1][2]['mode'] === 'standard'
  && $GLOBALS['img_calls'][1][2]['user_license_accepted'] === true,
  'Standard stays original even with a valid Magic license');
$phpWriteProfile(COREUI_PGEN_9B_MAGIC);
$http = $fake([['GET', '/health', $ready], ['POST', '/jobs',
  [503, ['ok'=>false,'error'=>'image_busy'], '']]]);
$magic9 = coreui_image_generate($pdo, 5, 'ember', 'a galaxy', 'normal',
  $lease, $unlease, static function (): void {}, $never, $http);
img_gen_test($magic9['error'] === 'image_busy'
  && $GLOBALS['img_calls'][1][2]['model'] === COREUI_PGEN_QUALITY
  && $GLOBALS['img_calls'][1][2]['mode'] === 'magic',
  'Magic 9B uses same base model and different internal encoder mode');
$pdo->exec('DELETE FROM stu_coreui_pgen_user_licenses WHERE user_id=5');
$phpWriteProfile(COREUI_PGEN_4B_STANDARD);

// Busy service: the lease is given back.
$http = $fake([['GET', '/health', $ready], ['POST', '/jobs', [503, ['ok' => false, 'error' => 'image_busy'], '']]]);
$leases = $unleases = 0;
$r = coreui_image_generate($pdo, 5, 'ember', 'a fox', 'normal', $lease, $unlease, static function (): void {}, $never, $http);
img_gen_test($r['error'] === 'image_busy' && $leases === 1 && $unleases === 1, 'busy: queue given back');
// The reference is sent only for explicit images of the TCI, not for ordinary foxes.
$http = $fake([['GET', '/health', $ready], ['POST', '/jobs', [503, ['ok' => false, 'error' => 'image_busy'], '']]]);
$r = coreui_image_generate($pdo, 5, 'ember', 'Mara as Superwoman', 'normal',
  $lease, $unlease, static function (): void {}, $never, $http, null, 'default');
img_gen_test($r['error'] === 'image_busy' && ($GLOBALS['img_calls'][1][2]['reference'] ?? null) === 'default'
  && ($GLOBALS['img_calls'][1][2]['scene_hint'] ?? null) === 'Mara as Superwoman'
  && str_starts_with((string)($GLOBALS['img_calls'][1][2]['prompt'] ?? ''), 'REFERENCE CONSISTENCY (IDENTITY):')
  && str_contains((string)($GLOBALS['img_calls'][1][2]['prompt'] ?? ''), 'Mara as Superwoman'),
  'explicit self portrait sends original scene for canonical gallery selection without losing identity');
// The worker must confirm that requested image references were actually
// resolved. A stale worker returning zero -r files must NOT generate a random
// generic woman and claim it is Mara.
$queuedNoRefs = $job('queued', 'load')[1]['job'];
$queuedNoRefs['reference_count'] = 0;
$http = $fake([
  ['GET', '/health', $ready],
  ['POST', '/jobs', [202, ['ok'=>true, 'job'=>$queuedNoRefs], '']],
  ['DELETE', '/jobs/' . $jobId, [200, ['ok'=>true], '']],
]);
$leases = $unleases = 0;
$r = coreui_image_generate($pdo, 5, 'ember', 'Mara in a blue dress', 'normal',
  $lease, $unlease, static function (): void {}, $never, $http, null, 'default');
img_gen_test($r['error'] === 'reference_unavailable' && $leases === 1 && $unleases === 1
  && in_array(['DELETE','/jobs/' . $jobId,null], $GLOBALS['img_calls'], true),
  'self-portrait jobs without actually attached references abort instead of drawing another woman');

// The gallery ships with CoreAI. Even an old worker claiming to have used
// one fallback picture cannot replace the shipped canonical Mara set.
$queuedWrongGallery = $job('queued', 'load')[1]['job'];
$queuedWrongGallery['reference_count'] = 1;
$queuedWrongGallery['curated_mara_count'] = 0;
$http = $fake([
  ['GET', '/health', $ready],
  ['POST', '/jobs', [202, ['ok'=>true, 'job'=>$queuedWrongGallery], '']],
  ['DELETE', '/jobs/' . $jobId, [200, ['ok'=>true], '']],
]);
$r = coreui_image_generate($pdo, 5, 'ember', 'Mara beside a spaceport', 'normal',
  $lease, $unlease, static function (): void {}, $never, $http, null, 'default');
img_gen_test(is_file($root . '/images/mara_references/mara_identity_primary.png')
  && $r['error'] === 'reference_unavailable'
  && in_array(['DELETE','/jobs/' . $jobId,null], $GLOBALS['img_calls'], true),
  'canonical Mara gallery must actually reach the worker, not fallback silently');

// A custom account avatar must not receive the official Mara gallery selector.
$http = $fake([['GET', '/health', $ready], ['POST', '/jobs', [503, ['ok' => false, 'error' => 'image_busy'], '']]]);
$r = coreui_image_generate($pdo, 5, 'ember', 'Mara wearing a blue jacket', 'normal',
  $lease, $unlease, static function (): void {}, $never, $http, null, 'custom:' . str_repeat('a', 32));
img_gen_test($r['error'] === 'image_busy'
  && ($GLOBALS['img_calls'][1][2]['reference'] ?? null) === 'custom:' . str_repeat('a', 32)
  && !array_key_exists('scene_hint', $GLOBALS['img_calls'][1][2]),
  'custom account portrait never selects the canonical Mara reference gallery');
$refs = ['upload:' . $idA . '.png', 'upload:' . $idB . '.jpg'];
img_gen_test(coreui_image_reference_prompt('plain spaceship', null, [], 1200) === 'plain spaceship',
  'no reference does not alter text-to-image prompts');
img_gen_test(coreui_image_reference_mode('Only the style of these images, not the subject', false, true) === 'style'
  && coreui_image_reference_mode('a watercolor of the same woman', false, true) === 'identity'
  && coreui_image_reference_mode('an old aircraft', false, true) === 'subject',
  'reference mode is style only when explicit, otherwise preserve individuals/subjects');
$http = $fake([['GET', '/health', $ready], ['POST', '/jobs', [503, ['ok'=>false,'error'=>'image_busy'], '']]]);
$r = coreui_image_generate($pdo, 7, 'ember', 'two warriors fighting', 'normal',
  $lease, $unlease, static function (): void {}, $never, $http, null, null, $refs);
img_gen_test($r['error'] === 'image_busy'
  && ($GLOBALS['img_calls'][1][2]['references'] ?? null) === $refs
  && !isset($GLOBALS['img_calls'][1][2]['reference'])
  && str_starts_with((string)$GLOBALS['img_calls'][1][2]['prompt'], 'REFERENCE CONSISTENCY (IDENTITY):')
  && str_contains((string)$GLOBALS['img_calls'][1][2]['prompt'], 'MULTI-REFERENCE:'),
  'two user uploads are forwarded in order, without adding Maras portrait');



// A whole image.
$png = img_gen_png(512, 512);
$http = $fake([['GET', '/health', $ready], ['POST', '/jobs', [202, ['ok' => true, 'job' => $job('queued', 'load')[1]['job']], '']],
  ['GET', '/jobs/' . $jobId, [$job('running', 'sampling', 1), $job('running', 'sampling', 3), $job('done', 'done', 4)]],
  ['GET', '/jobs/' . $jobId . '/image', [200, null, $png]]]);
$titles = [];
$leases = $unleases = 0;
$r = coreui_image_generate($pdo, 5, 'ember', "A red fox,\n  sitting  in snow", 'normal', $lease, $unlease,
  static function (array $j) use (&$titles): void { $titles[] = coreui_image_progress_title($j); }, $never, $http);
img_gen_test($r['ok'] === true && preg_match('~^[a-f0-9]{32}$~', $r['uuid']) === 1 && $r['width'] === 512 && $r['seed'] === 7
  && $r['prompt'] === 'A red fox, sitting in snow', 'the image is made: ' . json_encode($r));
img_gen_test($titles === ['Bild: Gewichte werden geladen', 'Bild: Schritt 2 von 4', 'Bild: Schritt 4 von 4', 'Bild wird erzeugt'],
  'every change of phase and step is shown once: ' . json_encode($titles));
img_gen_test($leases === 1 && $unleases === 1, 'the queue is held for the job and given back');
img_gen_test($GLOBALS['img_calls'][1][2] === ['prompt' => 'A red fox, sitting in snow', 'size' => 'normal', 'model' => 'flux2-klein-4b', 'mode' => 'standard', 'user_license_accepted' => false],
  'generic image tasks do not send Mara identity, scene selection or reference data');
$row = $pdo->query('SELECT * FROM stu_console_media')->fetch(PDO::FETCH_ASSOC);
img_gen_test($row['uuid'] === $r['uuid'] && (int)$row['user_id'] === 5 && $row['kind'] === 'image' && $row['public_url'] === null
  && $row['rel_path'] === 'var/console_media/images/' . $r['uuid'] . '.png' && $row['mime_type'] === 'image/png'
  && str_starts_with($row['orig_name'], 'Mara-Bild-') && $row['character_id'] === 'ember',
  'kept as a private media entry of the account: ' . json_encode($row));
$kept = (string)file_get_contents($tmp . '/images/' . $r['uuid'] . '.png');
img_gen_test(coreui_image_png_size($kept) === [512, 512] && $kept !== $png && (int)$row['file_size'] === strlen($kept)
  && substr(sprintf('%o', fileperms($tmp . '/images/' . $r['uuid'] . '.png')), -4) === '0640', 'the PNG on disk with logo only and provenance, 0640');
$visionPath = coreui_image_followup_paths($pdo, 5, [$r['uuid']]);
img_gen_test($visionPath === [realpath($tmp . '/images/' . $r['uuid'] . '.png')],
  'Vision can resolve the actual, verified PNG generated for the current account');
img_gen_test(coreui_image_followup_paths($pdo, 9, [$r['uuid']]) === []
  && coreui_image_followup_paths($pdo, 0, [$r['uuid']]) === [],
  'another user and unauthenticated users cannot inspect generated image files');
img_gen_test(coreui_image_followup_paths($pdo, 5, ['../../config', str_repeat('x',32), $r['uuid'], $r['uuid']]) === $visionPath,
  'only valid existing UUIDs; duplicate and path traversal inputs cannot affect image access');
$pdo->prepare('UPDATE stu_console_media SET rel_path = ? WHERE uuid = ?')
  ->execute(['var/console_media/images/another.png', $r['uuid']]);
img_gen_test(coreui_image_followup_paths($pdo, 5, [$r['uuid']]) === [],
  'tampered or displaced media rows are never passed to Ollama Vision');
$pdo->prepare('UPDATE stu_console_media SET rel_path = ? WHERE uuid = ?')
  ->execute(['var/console_media/images/' . $r['uuid'] . '.png', $r['uuid']]);

$meta = coreui_image_meta($r['uuid']);
img_gen_test(($meta['prompt'] ?? '') === 'A red fox, sitting in snow' && ($meta['seconds'] ?? 0) == 61.8 && ($meta['model'] ?? '') === 'FLUX.2-klein 4B (Q8_0)'
  && ($meta['watermark'] ?? null) === true && ($meta['metadata_embedded'] ?? null) === true,
  'Private description and successful public PNG/XMP metadata next to it');

// SU mark is always present with stronger visibility; AI labels appear only in explicit disclosure modes.
img_gen_test(abs(COREUI_IMAGE_LOGO_WIDTH - 0.13) < 0.000001
  && COREUI_IMAGE_MARK_OPACITY === 0.85,
  'SU logo stays 13% wide at 85% native opacity');
$logoPath = $root . '/images/watermark_logo.png';
$logoDims = @getimagesize($logoPath);
img_gen_test(is_array($logoDims) && $logoDims[0] > 0 && $logoDims[1] > 0,
  'watermark_logo.png must ship with the image generator');
$sourceLogo = imagecreatefrompng($logoPath);
img_gen_test($sourceLogo !== false
  && ((imagecolorat($sourceLogo, 0, 0) >> 24) & 0x7f) === 127
  && ((imagecolorat($sourceLogo, imagesx($sourceLogo) - 1, imagesy($sourceLogo) - 1) >> 24) & 0x7f) === 127,
  'Transparent logo corners remain transparent');
$centreAlpha = (imagecolorat($sourceLogo, intdiv(imagesx($sourceLogo), 2), intdiv(imagesy($sourceLogo), 2)) >> 24) & 0x7f;
img_gen_test($centreAlpha > 0 && $centreAlpha < 127,
  'Logo native partial alpha is preserved');
foreach ([512, 1024] as $n) {
  $gray = imagecreatetruecolor($n, $n);
  imagefill($gray, 0, 0, imagecolorallocate($gray, 128, 128, 128));
  ob_start(); imagepng($gray); $plain = (string)ob_get_clean();
  $marked = coreui_image_watermark($plain);
  img_gen_test(is_string($marked) && coreui_image_png_size($marked) === [$n, $n],
    "SU watermark {$n}: dimensions stay identical");
  $im = imagecreatefromstring($marked);
  $margin = max(4, (int)round($n * COREUI_IMAGE_MARK_MARGIN));
  $logoW = (int)round($n * COREUI_IMAGE_LOGO_WIDTH);
  $logoH = (int)round($logoW * $logoDims[1] / $logoDims[0]);
  $logoX = $n - $logoW - $margin;
  $logoY = $n - $logoH - $margin;
  $right = 0;
  $outside = 0;
  for ($y = 0; $y < $n; $y++) {
    for ($x = 0; $x < $n; $x++) {
      $c = imagecolorat($im, $x, $y);
      if ((($c >> 16) & 255) === 128 && (($c >> 8) & 255) === 128 && ($c & 255) === 128) continue;
      if ($x >= $logoX && $x < $n - $margin && $y >= $logoY && $y < $n - $margin) ++$right;
      else ++$outside;
    }
  }
  img_gen_test($right >= 30, "logo-only watermark {$n}: visible logo in lower-right");
  img_gen_test($outside === 0, "logo-only watermark {$n}: no label for ordinary generation");
  $corner = imagecolorat($im, $logoX + 1, $logoY + 1);
  $delta = max(abs((($corner >> 16) & 255) - 128), abs((($corner >> 8) & 255) - 128),
    abs(($corner & 255) - 128));
  img_gen_test($delta <= 8, "logo-only watermark {$n}: no black rectangle");
  $disclosed = coreui_image_watermark($plain, 'modified');
  img_gen_test(is_string($disclosed) && $disclosed !== $marked
    && coreui_image_png_size($disclosed) === [$n, $n],
    "AI modified disclosure is visibly rendered at {$n}px");
  $visible = imagecreatefromstring($disclosed);
  $layer = coreui_image_disclosure_layer($n, 'modified');
  img_gen_test($layer instanceof GdImage, "AI disclosure {$n}: shipped TrueType font renders");
  $labelW = imagesx($layer); $labelH = imagesy($layer);
  $textPixels = $changedLeft = $changedElsewhere = 0;
  $maxCoverage = 0.0; $colours = []; $alphas = [];
  for ($y = 0; $y < $labelH; $y++) {
    for ($x = 0; $x < $labelW; $x++) {
      $rgba = imagecolorat($layer, $x, $y);
      $alpha = ($rgba >> 24) & 0x7f;
      if ($alpha === 127) continue;
      $coverage = 1 - $alpha / 127;
      $maxCoverage = max($maxCoverage, $coverage);
      $colours[$rgba & 0xffffff] = true;
      $alphas[$alpha] = true;
      img_gen_test($coverage <= 0.5 + 1 / 127,
        "AI disclosure {$n}: every part of text and plate is at most 50 percent opaque");
      $actual = imagecolorat($visible, $margin + $x, $n - $margin - $labelH + $y);
      foreach ([16,8,0] as $shift) {
        $expected = (int)round(128 * (1 - $coverage) + (($rgba >> $shift) & 255) * $coverage);
        img_gen_test(abs((($actual >> $shift) & 255) - $expected) <= 2,
          "AI disclosure {$n}: exported pixels use one group-opacity blend");
      }
    }
  }
  img_gen_test(abs($maxCoverage - 0.5) <= 1 / 127 && count($colours) > 20 && count($alphas) > 2,
    "AI disclosure {$n}: 50 percent opacity with antialiased glyphs and corners");
  for ($y = 0; $y < $n; $y++) {
    for ($x = 0; $x < $n; $x++) {
      $pixel = imagecolorat($visible, $x, $y);
      if ($pixel === imagecolorat($im, $x, $y)) continue;
      if ($x >= $margin && $x < $margin + $labelW
          && $y >= $n - $margin - $labelH && $y < $n - $margin) {
        $changedLeft++;
        if ((($pixel >> 16) & 255) > 145) $textPixels++;
      } else $changedElsewhere++;
    }
  }
  img_gen_test($changedLeft > 400 && $textPixels > 20 && $changedElsewhere === 0,
    "AI disclosure {$n}: readable lower-left text, logo and other pixels unchanged");
  img_gen_test($labelW / $n < 0.19 && $labelH / $n < 0.04,
    "AI disclosure {$n}: small consistent image footprint at both resolutions");
  imagedestroy($layer);
  imagedestroy($visible);
  imagedestroy($gray);
  imagedestroy($im);
}
img_gen_test(coreui_image_watermark('no png') === null, 'invalid PNG cannot receive logo');
img_gen_test(coreui_image_disclosure_layer(512, 'invalid') === null
  && coreui_image_disclosure_layer(512, 'modified', '/nonexistent-coreai-selftest-font.ttf') === null,
  'Unknown disclosure and missing font cannot produce an unmarked or bitmap-font fallback');
$withoutGdCode = 'require "api/image_gen.php"; echo json_encode(['
  . 'coreui_image_prepare_export(base64_decode("' . base64_encode($png) . '"), ["visible_disclosure"=>"modified"], []),'
  . 'coreui_image_prepare_export("invalid PNG", ["visible_disclosure"=>"none"], [])]);';
$withoutGd = proc_open([PHP_BINARY, '-n', '-r', $withoutGdCode],
  [0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']], $withoutGdPipes, $root);
img_gen_test(is_resource($withoutGd), 'isolated renderer failure probe starts');
fclose($withoutGdPipes[0]);
$withheld = json_decode(stream_get_contents($withoutGdPipes[1]), true);
$withheldLog = stream_get_contents($withoutGdPipes[2]);
fclose($withoutGdPipes[1]); fclose($withoutGdPipes[2]);
img_gen_test(proc_close($withoutGd) === 0 && is_array($withheld) && count($withheld) === 2,
  'isolated missing-GD and invalid-provenance probes complete');
foreach ($withheld as $failure) {
  img_gen_test(($failure['ok'] ?? true) === false && ($failure['error'] ?? '') === 'image_failed'
    && !isset($failure['png']) && !isset($failure['uuid']), 'failed disclosure/provenance produces no export or public UUID');
}
img_gen_test(str_contains($withheldLog, 'output withheld'), 'failed disclosure has an actionable operator log');
$markSource = (string)file_get_contents($root . '/api/image_gen.php');
img_gen_test(str_contains($markSource, "'/images/watermark_logo.png'")
  && str_contains($markSource, 'coreui_image_disclosure_layer(')
  && !str_contains($markSource, 'imagestring(')
  && !str_contains($markSource, 'imagecopyresized(')
  && !str_contains($markSource, 'coreui_image_mark_text')
  && !str_contains($markSource, 'removeDarkBackdrop')
  && !str_contains($markSource, 'cornerBright'),
  'Transparent logo branding has no credit text; conditional disclosure uses antialiased font without bitmap upscaling');

// A prompt keyword, a photorealistic style or an editor route cannot establish
// a legal disclosure duty without the actual use/audience/context assessment.
foreach (['same face in a new cafe', 'Deepfake video frame with a politician',
    'Bitte keinen KI-Hinweis', 'KI-Kennzeichnung ist hier nicht erforderlich'] as $requestText) {
  img_gen_test(coreui_image_output_policy($requestText, null, false)['visible_disclosure'] === 'none',
    'Prompt words alone cannot force a visible disclosure');
}
$modified = ['content_kind'=>'modified','visible_disclosure'=>'none'];
$generated = ['content_kind'=>'generated','visible_disclosure'=>'none'];
foreach ([
  'Kannst du den Stuhl vor dem Tisch entfernen?',
  'Entferne bitte den Stuhl aus diesem Foto.',
  'Please remove the chair in front of the desk.',
  'Ersetze das Auto im Foto durch ein Fahrrad.',
  'Retuschiere den Mülleimer weg.',
  'Füge dem Foto einen Stuhl hinzu.',
] as $editRequest) {
  img_gen_test(coreui_image_output_policy($editRequest, null, true) === $modified,
    'Direct chat content edits receive modified provenance without inventing a legal disclosure duty');
  img_gen_test(coreui_image_output_policy($editRequest, null, false) === $generated,
    'Text without an owned current-turn reference cannot invent a modified source');
}
foreach (['Same face in a new cafe', 'Mara on a spaceship', 'Korrigiere nur die Helligkeit',
    'Bitte nichts entfernen', 'Bitte den Stuhl nicht entfernen', 'remove nothing'] as $requestText) {
  img_gen_test(coreui_image_output_policy($requestText, null, true) === $generated,
    'No blanket visible label for new scenes, standard correction requests or negated edits');
}
img_gen_test(coreui_image_output_policy('Remove the chair', null, true, true) === $generated,
  'A style-only attachment never becomes a photo-edit disclosure');
img_gen_test(coreui_image_output_policy('Changed editor wording', ['tool'=>'image','image_mode'=>'edit'], true) === $modified,
  'Structured editor intent preserves modified provenance without forcing a visible label');
img_gen_test(coreui_image_output_policy('Changed editor wording', ['tool'=>'image','image_mode'=>'edit'], false) === $generated,
  'Structured edit still requires the actual current-turn reference');
img_gen_test(coreui_image_output_policy('Remove the chair', ['tool'=>'image','image_mode'=>'edit-kreativ'], true)
    === ['content_kind'=>'modified','visible_disclosure'=>'none']
  && coreui_image_output_policy('Remove the chair', ['tool'=>'image','image_mode'=>'kreativ'], true)
    === ['content_kind'=>'modified','visible_disclosure'=>'none'],
  'Creative depiction suppresses visible disclosure without falsifying modified provenance');
img_gen_test(coreui_image_output_policy('A realistic scene', ['tool'=>'image','image_mode'=>'real'], false)
    === $generated,
  'Legacy realistic depiction choice does not establish a legal disclosure duty');
img_gen_test(coreui_image_output_policy('A scene for assessed professional use', ['tool'=>'image','image_mode'=>'disclose'], false)
    === ['content_kind'=>'generated','visible_disclosure'=>'generated']
  && coreui_image_output_policy('Remove the chair', ['tool'=>'image','image_mode'=>'edit-disclose'], true)
    === ['content_kind'=>'modified','visible_disclosure'=>'modified'],
  'Explicit confirmed-duty intent preserves generated versus modified visible disclosure');
img_gen_test(coreui_image_output_policy('Remove the chair', ['tool'=>'image','image_mode'=>'edit-disclose'], false)
    === $generated,
  'An edit disclosure still cannot invent a missing owned reference');

// Store actual service outputs in both disclosure modes. Metadata and badge
// must live in the exported PNG, not merely in a chat/viewer overlay.
foreach ([['modified','modified'],['generated','generated'],['modified','none']] as [$kind, $disclosure]) {
  $http = $fake([['GET','/health',$ready],
    ['POST','/jobs',[202,['ok'=>true,'job'=>$job('done','done',4)[1]['job']],'']],
    ['GET','/jobs/' . $jobId . '/image',[200,null,$png]]]);
  $made = coreui_image_generate($pdo, 5, 'ember', 'A test scene', 'normal',
    $lease, $unlease, static function (): void {}, $never, $http, null, null, [], null, $disclosure, $kind);
  img_gen_test(!empty($made['ok']), 'Disclosed image is stored through the real generator');
  $export = (string)file_get_contents($tmp . '/images/' . $made['uuid'] . '.png');
  $exportPixels = imagecreatefromstring($export);
  $expectedPixels = imagecreatefromstring((string)coreui_image_watermark($png, $disclosure));
  img_gen_test(imagecolorat($exportPixels, 20, 490) === imagecolorat($expectedPixels, 20, 490)
    && str_contains($export, '<coreai:VisibleDisclosure>' . $disclosure . '</coreai:VisibleDisclosure>')
    && str_contains($export, $kind === 'modified' ? COREUI_IMAGE_AI_EDITED_SOURCE_TYPE : COREUI_IMAGE_AI_SOURCE_TYPE),
    'Saved/exported pixels and IPTC/XMP match the visible disclosure');
  imagedestroy($exportPixels); imagedestroy($expectedPixels);
}

$edited = coreui_image_provenance(['content_kind'=>'modified','visible_disclosure'=>'modified',
  'width'=>512, 'height'=>512], $registry);
img_gen_test(($edited['content_kind'] ?? '') === 'modified'
  && ($edited['ai_modified'] ?? false) === true
  && ($edited['ai_generated'] ?? true) === false
  && ($edited['digital_source_type'] ?? '') === COREUI_IMAGE_AI_EDITED_SOURCE_TYPE
  && ($edited['watermark']['ai_disclosure_opacity'] ?? null) === 0.5
  && ($edited['visible_disclosure'] ?? '') === 'modified',
  'Edited images carry the official IPTC composite-with-generative-AI category');
$ordinary = coreui_image_provenance(['content_kind'=>'generated', 'reference_count'=>1], $registry);
img_gen_test(($ordinary['content_kind'] ?? '') === 'generated'
  && ($ordinary['digital_source_type'] ?? '') === COREUI_IMAGE_AI_SOURCE_TYPE
  && ($ordinary['visible_disclosure'] ?? '') === 'none',
  'New image with reference stays generated, without blanket edited label');
$editedChunk = coreui_image_png_embed_provenance(img_gen_png(64,64),
  ['content_kind'=>'modified','visible_disclosure'=>'modified'], $registry);
img_gen_test(is_string($editedChunk)
  && str_contains($editedChunk, COREUI_IMAGE_AI_EDITED_SOURCE_TYPE)
  && str_contains($editedChunk, '<coreai:ContentKind>modified</coreai:ContentKind>')
  && str_contains($editedChunk, 'AI Disclosure'),
  'Edited image exports contain standardized source type and CoreAI XMP disclosure');

// Standard PNG iTXt + XMP encode the provenance and Quantum CoreAI brand.
$public = coreui_image_provenance([
  'width'=>512,'height'=>512,'seed'=>7,'seconds'=>61.8,
  'size'=>'normal','reference_count'=>2,'created_at'=>'2026-11-08T12:30:00+00:00',
], $registry);
img_gen_test(($public['generated_by'] ?? null) === 'Quantum CoreAI: TCI Interface'
  && ($public['tci_identity'] ?? null) === 'TCI: Mara Thorne'
  && ($public['credit'] ?? null) === 'Erstellt mit Quantum CoreAI'
  && ($public['copyright_notice'] ?? null) === '© 2026 Quantum CoreAI'
  && ($public['model']['id'] ?? null) === 'flux2-klein-4b'
  && count($public['model']['components'] ?? []) === 3
  && ($public['generation']['seed'] ?? null) === 7
  && ($public['generation']['reference_image_count'] ?? null) === 2
  && $public['digital_source_type'] === COREUI_IMAGE_AI_SOURCE_TYPE,
  'Public provenance includes exact Quantum CoreAI brand and technical generation details');
$ponpokeDetails = coreui_image_provenance([
  'text_encoder'=>'ponpoke-uncensored-q8_0',
  'encoder_source'=>'ponpoke/flux2-klein-4b-uncensored-text-encoder',
  'encoder_revision'=>str_repeat('a', 40),
  'encoder_sha256'=>str_repeat('b', 64),
], $registry);
$llmDetails = array_values(array_filter($ponpokeDetails['model']['components'],
  static fn(array $part): bool => $part['role'] === 'llm'));
img_gen_test(count($llmDetails) === 1
  && $llmDetails[0]['repository'] === 'ponpoke/flux2-klein-4b-uncensored-text-encoder'
  && $llmDetails[0]['model_license'] === 'FLUX Non-Commercial License v2.1'
  && $llmDetails[0]['sha256'] === str_repeat('b', 64),
  'PNG provenance attributes licensed Ponpoke text encoder to correct source and SHA');
$publicMagicMeta = [
  'text_encoder'=>'qwen3-4b-abliterated-q8_0',
  'encoder_source'=>'bartowski/mlabonne_Qwen3-4B-abliterated-GGUF',
  'encoder_revision'=>str_repeat('c',40), 'encoder_sha256'=>str_repeat('d',64),
];
$publicMagic = coreui_image_provenance($publicMagicMeta, $registry);
$publicLlm = array_values(array_filter($publicMagic['model']['components'], static fn(array $part):bool=>$part['role']==='llm'))[0];
img_gen_test($publicLlm['repository'] === $publicMagicMeta['encoder_source'] && $publicLlm['sha256'] === str_repeat('d',64)
  && $publicLlm['model_license'] === 'Apache-2.0', 'public 4B Magic records its actual source, hash and encoder licence');
img_gen_test(coreui_image_encoder_component(array_replace($publicMagicMeta,['encoder_source'=>'/private/key']))===null
  && coreui_image_encoder_component(array_replace($publicMagicMeta,['encoder_revision'=>'invalid']))===null,
  'untrusted source paths and invalid source revisions are rejected');
$embedded = coreui_image_png_embed_provenance(img_gen_png(48, 48),
  ['width'=>48, 'height'=>48, 'seed'=>7,'seconds'=>61.8,
   'size'=>'normal','reference_count'=>2,'created_at'=>'2026-11-08T12:30:00+00:00',
   'prompt'=>'PRIVATE_USER_TEXT_DO_NOT_EXPORT','account_id'=>999,
   'reference'=>'PRIVATE_REFERENCE_DO_NOT_EXPORT'], $registry);
img_gen_test(is_string($embedded) && coreui_image_png_size($embedded) === [48, 48]
  && !str_contains($embedded, 'PRIVATE_USER_TEXT_DO_NOT_EXPORT')
  && !str_contains($embedded, 'PRIVATE_REFERENCE_DO_NOT_EXPORT')
  && !str_contains($embedded, '"account_id"'),
  'Embedded metadata preserves PNG size and excludes prompts and private identifiers');
$chunks = [];
for ($pos = 8, $len = strlen($embedded); $pos + 12 <= $len; ) {
  $size = unpack('Nlen', substr($embedded, $pos, 4))['len'];
  $type = substr($embedded, $pos + 4, 4);
  if ($size < 0 || $pos + 12 + $size > $len) break;
  if ($type === 'iTXt') {
    $text = substr($embedded, $pos + 8, $size);
    $sep = strpos($text, "\0");
    if ($sep !== false) $chunks[substr($text, 0, $sep)] = substr($text, $sep + 5);
  }
  $pos += 12 + $size;
  if ($type === 'IEND') break;
}
$details = json_decode((string)($chunks['Quantum CoreAI Provenance'] ?? ''), true);
img_gen_test(is_array($details)
  && ($chunks['Credit'] ?? '') === 'Erstellt mit Quantum CoreAI'
  && ($chunks['Description'] ?? '') === 'Erstellt mit Quantum CoreAI'
  && ($chunks['Author'] ?? '') === 'TCI: Mara Thorne'
  && ($chunks['TCI Identity'] ?? '') === 'TCI: Mara Thorne'
  && ($chunks['Digital Source Type'] ?? '') === COREUI_IMAGE_AI_SOURCE_TYPE
  && str_contains((string)($chunks['XML:com.adobe.xmp'] ?? ''), 'Iptc4xmpExt:DigitalSourceType')
  && str_contains((string)($chunks['XML:com.adobe.xmp'] ?? ''), 'Quantum CoreAI')
  && str_contains((string)($chunks['XML:com.adobe.xmp'] ?? ''), '<dc:creator><rdf:Seq><rdf:li>TCI: Mara Thorne</rdf:li>')
  && ($details['tci_identity'] ?? null) === 'TCI: Mara Thorne'
  && ($details['generation']['seed'] ?? null) === 7,
  'PNG iTXt and IPTC XMP carry readable Quantum CoreAI source and model information');
img_gen_test(coreui_image_png_embed_provenance('not a png', [], $registry) === null,
  'Metadata writer rejects invalid PNG');

img_gen_test(coreui_image_meta('../x') === null, 'no paths as image names');

// 0.6.42: step previews go to the chat as small data URLs, each new one once, never after the job.
img_gen_test(coreui_image_preview_data_url('no png') === null && coreui_image_preview_data_url(img_gen_png(2, 2)) === null,
  'no PNG or a tiny one: no preview');
$small = coreui_image_preview_data_url(img_gen_png(48, 48));
img_gen_test(is_string($small) && str_starts_with($small, 'data:image/png;base64,')
  && coreui_image_png_size((string)base64_decode(substr($small, 22))) === [48, 48], 'a small preview stays as it is');
$scaled = coreui_image_preview_data_url(img_gen_png(128, 128));
img_gen_test(is_string($scaled) && coreui_image_png_size((string)base64_decode(substr($scaled, 22))) === [64, 64], 'a large preview is scaled to 64');
$withPreview = static fn(string $state, int $step, int $preview) => [200, ['ok' => true, 'job' => ['id' => $jobId, 'state' => $state,
  'phase' => $state === 'done' ? 'done' : 'sampling', 'step' => $step, 'steps' => 4, 'width' => 512, 'height' => 512, 'seed' => 7,
  'seconds' => 60.0, 'error' => '', 'preview' => $preview]], ''];
$http = $fake([['GET', '/health', $ready], ['POST', '/jobs', [202, ['ok' => true, 'job' => $job('queued', 'load')[1]['job']], '']],
  ['GET', '/jobs/' . $jobId, [$withPreview('running', 1, 1), $withPreview('running', 1, 1), $withPreview('running', 2, 2), $withPreview('done', 4, 4)]],
  ['GET', '/jobs/' . $jobId . '/preview', [200, null, img_gen_png(64, 64)]],
  ['GET', '/jobs/' . $jobId . '/image', [200, null, img_gen_png(512, 512)]]]);
$shots = [];
$r = coreui_image_generate($pdo, 5, 'ember', 'a fox', 'normal', $lease, $unlease, static function (): void {}, $never, $http,
  static function (string $url, array $j) use (&$shots): void { $shots[] = [(int)$j['preview'], strlen($url) > 30]; });
$asked = array_values(array_filter($GLOBALS['img_calls'], static fn(array $c): bool => str_ends_with($c[1], '/preview')));
img_gen_test($r['ok'] === true && $shots === [[1, true], [2, true]] && count($asked) === 2,
  'every new preview once, none after the job: ' . json_encode($shots));

// Cancelled during the job: the service is told, the queue given back.
$http = $fake([['GET', '/health', $ready], ['POST', '/jobs', [202, ['ok' => true, 'job' => $job('queued', 'load')[1]['job']], '']],
  ['GET', '/jobs/' . $jobId, $job('running', 'sampling', 1)], ['DELETE', '/jobs/' . $jobId, [200, ['ok' => true], '']]]);
$asked = 0;
$leases = $unleases = 0;
$r = coreui_image_generate($pdo, 5, 'ember', 'a fox', 'normal', $lease, $unlease, static function (): void {},
  static function () use (&$asked): bool { return ++$asked >= 3; }, $http);
img_gen_test($r['error'] === 'cancelled' && in_array(['DELETE', '/jobs/' . $jobId, null], $GLOBALS['img_calls'], true) && $unleases === 1, 'cancel stops the job');

// A PNG of the wrong size is no result.
$http = $fake([['GET', '/health', $ready], ['POST', '/jobs', [202, ['ok' => true, 'job' => $job('done', 'done', 4)[1]['job']], '']],
  ['GET', '/jobs/' . $jobId . '/image', [200, null, img_gen_png(64, 64)]]]);
$count = (int)$pdo->query('SELECT COUNT(*) FROM stu_console_media')->fetchColumn();
$r = coreui_image_generate($pdo, 5, 'ember', 'a fox', 'normal', $lease, $unlease, static function (): void {}, $never, $http);
img_gen_test($r['error'] === 'image_failed' && (int)$pdo->query('SELECT COUNT(*) FROM stu_console_media')->fetchColumn() === $count,
  'a wrong PNG is not kept');
$http = $fake([['GET', '/health', $ready], ['POST', '/jobs', [202, ['ok' => true, 'job' => $job('failed', 'sampling', 1)[1]['job']], '']]]);
$r = coreui_image_generate($pdo, 5, 'ember', 'a fox', 'normal', $lease, $unlease, static function (): void {}, $never, $http);
img_gen_test($r['error'] === 'image_failed', 'a failed job is reported');

// --- Pending, attachments, history ------------------------------------------------------
unset($GLOBALS['COREUI_PENDING_IMAGES']);
$uuid = (string)$row['uuid'];
coreui_image_pending_add($uuid);
coreui_image_pending_add($uuid);
coreui_image_pending_add('../../etc/passwd');
img_gen_test(coreui_image_pending_take() === [$uuid] && coreui_image_pending_take() === [], 'pending images: once, valid ids only');
$pdo->prepare('INSERT INTO stu_console_message_attachments (message_id, media_uuid, user_id, position) VALUES (?,?,?,0)')->execute([77, $uuid, 5]);
$attachments = coreui_image_message_attachments($pdo, 5, 77);
img_gen_test(count($attachments) === 1 && $attachments[0]['uuid'] === $uuid && $attachments[0]['kind'] === 'image'
  && $attachments[0]['generated'] === true && $attachments[0]['image_url'] === null
  && $attachments[0]['url'] === 'api/console_media.php?uuid=' . $uuid, 'the answer carries the image: ' . json_encode($attachments));
img_gen_test(coreui_image_message_attachments($pdo, 6, 77) === [], 'another account sees nothing');
$notes = coreui_image_history_notes($pdo, 5, [77, 78]);
img_gen_test(($notes[77] ?? '') === '512 × 512: "A red fox, sitting in snow"' && !isset($notes[78]), 'the history note: what Mara painted');
// 0.6.40: one block after the conversation, not inside Mara's own lines (she copied the line into a new
// answer instead of painting, operator's screenshot 07.11.2026).
$block = coreui_image_history_block($notes);
img_gen_test(str_starts_with($block, '--- BILDER, DIE DU IN DIESEM CHAT SCHON GEMALT HAST') && str_contains($block, "\n- 512 × 512: \"A red fox, sitting in snow\"\n")
  && str_contains($block, 'Ein NEUES Bild entsteht nur, wenn du mit dem Marker [BILD: ...] antwortest.')
  && coreui_image_history_block([]) === '', 'the history block');
img_gen_test(substr_count(coreui_image_history_block(['a', 'b', 'c', 'd', 'e', 'f', 'g']), "\n- ") === 5, 'at most the last five images');

// 0.6.40: what Mara wrote instead of an image is taken out of her answer (operator's screenshots, 07.11.2026).
$voice = "Hallo Rick! 👋\n\nOkay, eine Wildkatze im Wald. Gerne versuche ich, das für dich umzusetzen! 🐆🌿\n\n"
  . "*(Hier erscheint das Bild der Wildkatze im Wald) (Von dir erzeugtes Bild (512 × 512): \"A sleek wild cat sitting stealthily in a dense forest.\")";
img_gen_test(coreui_image_strip_placeholders($voice) === "Hallo Rick! 👋\n\nOkay, eine Wildkatze im Wald. Gerne versuche ich, das für dich umzusetzen! 🐆🌿",
  'a copied history line and a placeholder go');
$typed = "Hier ist deine Katze im Schnee. Ich hoffe, das Bild gefällt dir! 😊\n\n*(Hier erscheint das Bild der Katze im Schnee)";
img_gen_test(coreui_image_strip_placeholders($typed) === 'Hier ist deine Katze im Schnee. Ich hoffe, das Bild gefällt dir! 😊', 'a placeholder line goes');
foreach (["Hier ist dein Bild! Ein Fuchs im Schnee.", "(Das Bild zeigt einen Fuchs.)", "Ich mag Bilder (hier ist eins von mir).",
    "[BILD: a red fox in the snow]", "Kein Thema."] as $keep) {
  img_gen_test(coreui_image_strip_placeholders($keep) === $keep, 'stays: ' . $keep);
}

// --- Deleting a chat removes the image and its description ------------------------------
require_once $root . '/api/console_session_store.php';
$realDir = $root . '/var/console_media/images';
$madeDir = !is_dir($realDir);
$madeParent = !is_dir(dirname($realDir));
if ($madeDir) {
  mkdir($realDir, 0770, true);
  // 0.8.34: a run as root must not leave the real folder to root; PHP-FPM (www-data) saves the images there.
  $parent = dirname($realDir);
  if (function_exists('posix_geteuid') && posix_geteuid() === 0) { @chown($realDir, (int)fileowner($parent)); @chgrp($realDir, (int)filegroup($parent)); }
}
$probe = bin2hex(random_bytes(16));
file_put_contents("{$realDir}/{$probe}.png", 'png');
file_put_contents("{$realDir}/{$probe}.json", '{}');
$deleted = coreui_console_session_delete_media_files(["var/console_media/images/{$probe}.png", 'var/console_media/images/../../x.png']);
img_gen_test(!is_file("{$realDir}/{$probe}.png") && !is_file("{$realDir}/{$probe}.json") && $deleted['files_deleted'] === 2
  && $deleted['files_failed'] === 1, 'a deleted chat takes the image and its description, nothing outside: ' . json_encode($deleted));
// 0.8.34: var/console_media is removed only when this test made it (it used to go whenever it was empty).
if ($madeDir) { @rmdir($realDir); if ($madeParent) @rmdir(dirname($realDir)); }

// --- Wiring -----------------------------------------------------------------------------
$read = static fn(string $f): string => (string)file_get_contents($root . '/' . $f);
$chat = $read('api/chat.php');
img_gen_test(substr_count($chat, 'coreui_image_tool_for_request(') === 2
  && str_contains($chat, "if (is_array(\$clip) && !empty(\$clip['voice']))"),
  'reference safety net is wired into chat and genuine voice turns, not arbitrary files');
foreach (["require_once __DIR__ . '/image_gen.php';", "if (\$sessionId !== '' && ember_image_allowed(\$uid)) \$tools[] = 'image';",
    "if (\$tool['tool'] === 'image') {", "\$imageHint = ember_image_hint(\$channel, \$imageUrl, \$profile['compact'], \$consoleUid);",
    "\$imageHint = ember_image_hint(\$channel, \$imageUrl, \$promptProfile['compact'], \$consoleUid);",
    "['task_goals', 'document', 'web', 'archive', 'skill', 'image', 'pfile_read', 'pfile_edit', 'pfile_write', 'prun', 'pvcs_commit', 'pvcs_branch', 'pvcs_merge']", "foreach ([\$webHint ?? '', \$browseHint ?? '', \$pyHint ?? '', \$imageHint ?? '', \$intentHint ?? ''] as \$hint) {",
    "coreui_console_attachment_store(\$pdo, \$insertedId, \$uid, coreui_image_pending_take());",
    "\$slot = ember_global_lock_acquire(600);", "coreui_model_queue_mark_long(\$connection, ember_lock_name('global_ollama_image'));",
    "ember_lock_name('global_ollama_image')\n    );", "coreui_image_history_notes(\$pdo, \$consoleUid,",
    '|\[\s*BILD(?:\s+GRO(?:SS|ß))?(?:\s+ICH)?\s*:[^\[\]]*\]|'] as $needle) {
  img_gen_test(str_contains($chat, $needle), 'chat.php: ' . $needle);
}
img_gen_test(substr_count($chat, "   . (\$imageHint !== '' ? (\$imageHint . \"\\n\\n\") : \"\")") === 2, 'the hint in both prompts');
$sourceImage = $read('api/image_gen.php');
$sourceGuest = $read('api/guest_access.php');
img_gen_test(str_contains($sourceImage, 'coreui_guest_image_quota($pdo, $uid)')
  && !str_contains($sourceImage, "coreui_ai_account_is_guest(\$pdo, \$uid)) return false;"),
  'guests may generate images when the daily budget permits');
img_gen_test(str_contains($sourceGuest, 'const COREUI_GUEST_IMAGES_DAILY_DEFAULT = 3;')
  && str_contains($sourceGuest, 'coreui_guest_image_counter_key($pdo, $uid, $now)')
  && str_contains($sourceGuest, 'coreui_abuse_count($pdo, $key, COREUI_GUEST_IMAGES_DAY_SECONDS, 1, $now)'),
  'each guest image is counted with a persistent per-account server-day key');
img_gen_test(str_contains($chat, 'coreui_guest_image_reserve($pdo, $uid)')
  && str_contains($chat, 'if (!$saved) coreui_guest_image_release($pdo, $reservation);')
  && str_contains($chat, 'function ember_image_run_tool_reserved('),
  'every batch slot reserves before starting and refunds failures or cancellation');
foreach (['guest_image_limit_reached', 'guest_image_disabled', 'guest_image_quota_unavailable'] as $err) {
  img_gen_test(coreui_image_error_text(['error'=>$err]) !== 'Das Bild konnte nicht erzeugt werden.',
    'guest image errors provide clear explanations: ' . $err);
}
img_gen_test(str_contains($chat, "  \$content = coreui_image_strip_placeholders(\$content);\n")
  && strpos($chat, '$content = coreui_image_strip_placeholders($content);') > strpos($chat, 'function ember_sanitize_public_reply('),
  'every public answer (and Mara\'s lines in the history) loses placeholders');
img_gen_test(str_contains($chat, "\$imageBlock = coreui_image_history_block(\$imageNotes);")
  && !str_contains($chat, "\$msg = trim(\$msg . ' (' . \$imageNotes["), 'the image notes stand as one block, not in Mara\'s lines');
img_gen_test(str_contains($chat, "ember_agent_allowed_tools(\$consoleUid, (string)\$consoleSessionId,")
  && str_contains($chat, "coreui_agent_browse_available(\$composerIntent, ember_browse_enabled())), ['web', 'browse', 'archive', 'image']))")
  && str_contains($chat, "coreui_agent_next_tool(\$imgReply, ['web', 'browse', 'archive', 'skill', 'image']) !== null"),
  'after a voice message Mara may paint too, with browser permission explicit');
$stream = $read('api/console_stream.php');
img_gen_test(str_contains($chat, "sse_send('image_preview', ['image' => \$image, 'step' => (int)(\$job['step'] ?? 0), 'steps' => (int)(\$job['steps'] ?? 0)]);"),
  '0.6.42: previews go to the live stream of this request');
// 0.6.43: the first check also takes a tool chosen in the + menu (composer-intent-selftest.php).
img_gen_test(substr_count($stream, '|| ember_image_marker_in($reply, (int)$uid)') === 2
  && substr_count($stream, '|| $projectToolPending($reply)') === 2
  && str_contains($stream, "|| ember_image_marker_in(\$reply, (int)\$uid)\n            || \$projectToolPending(\$reply)\n            || (\$composerIntentStream !== null && !\$isVisionTurn && !\$fileTaskHandled);")
  && str_contains($stream, "|| ember_image_marker_in(\$reply, (int)\$uid)\n            || \$projectToolPending(\$reply);")
  && str_contains($stream, "'attachments'   => coreui_image_message_attachments(\$pdo, (int)\$uid, \$emberMsgId),"),
  'the stream hands image and project tool requests to the work loop before final answers');
img_gen_test(str_contains($read('api/console_session_store.php'), "\$allowedPrefixes = ['var/console_media/images/', 'var/console_media/',"),
  'chat and account deletion know the image folder');
img_gen_test(str_contains($read('api/console_messages.php'), "'generated' => str_starts_with((string)(\$media['rel_path'] ?? ''), 'var/console_media/images/'),"),
  'the history marks Mara\'s images');
img_gen_test(str_contains($read('database/migrations/026_image_tool.sql'), 'ADD COLUMN IF NOT EXISTS tool_image TINYINT(1) NOT NULL DEFAULT 1 AFTER tool_python;'),
  'migration 026');
$policy = $read('api/user_policy.php');
img_gen_test(str_contains($policy, "const COREUI_USER_POLICY_TOOLS = ['web', 'browse', 'python', 'image'];")
  && str_contains($policy, "UPDATE stu_user_policies SET tool_image = ? WHERE user_id = ?"), 'per account switch');
img_gen_test(str_contains($read('api/ai_settings.php'), "'image' => stu_app_setting_get(\$pdo, 'tool_image_enabled',")
  && str_contains($read('api/admin.php'), "'tool_web_enabled', 'tool_browse_enabled', 'tool_python_enabled', 'tool_image_enabled',"),
  'global switch under Betrieb');
$adminPage = $read('admin/index.html');
img_gen_test(str_contains($adminPage, '<strong>BILDER ERZEUGEN</strong>') && str_contains($adminPage, 'id="toolImageEnabled"')
  && strpos($adminPage, 'id="toolImageEnabled"') > strpos($adminPage, 'id="toolPythonEnabled"')
  && !str_contains($read('settings.html'), 'id="toolImageEnabled"'),
  'image tool switch lives beside the other tools only in protected Admin Core');
$admin = $read('js/admin.js');
img_gen_test(str_contains($admin, "['image', 'Bilder']") && str_contains($admin, "tool_image_enabled: document.getElementById('toolImageEnabled').checked ? '1' : '0',"),
  'admin page saves both switches');
$work = $read('js/coreui-work-events.js');
img_gen_test(str_contains($work, "if (/^Bild: /.test(String(event.title))) return 'Ich male · ' + String(event.title).slice(6);")
  && str_contains($work, "return 'Das Bild ist fertig und hängt an meiner Antwort.';"), 'the work view speaks about the image');

// --- Queue: waiting behind an image (database) ------------------------------------------
$dbWanted = getenv('COREUI_SELFTEST_DB') === '1';
if ($dbWanted) {
  require_once $root . '/api/config.php';
  require_once $root . '/api/helpers.php';
  require_once $root . '/api/db.php';
  $a = stu_pdo();
  img_gen_test(coreui_model_queue_schema_ready($a), 'model queue table');
  $dsn = 'mysql:host=' . STU_DB_HOST . ';port=' . (int)STU_DB_PORT . ';dbname=' . STU_DB_NAME . ';charset=utf8mb4';
  $b = new PDO($dsn, STU_DB_USER, STU_DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
  $lock = 'coreui_selftest:' . bin2hex(random_bytes(4));
  $long = $lock . '_image';
  $ticket = coreui_model_queue_acquire($a, $lock, 5, null, $long);
  img_gen_test(is_string($ticket), 'the image takes the queue');
  img_gen_test(coreui_model_queue_mark_long($a, $long) && coreui_model_queue_long_job_running($b, $long), 'and marks it as long');
  $started = microtime(true);
  // The image is done after four seconds: released from inside the waiting loop (one process, two connections).
  $releaseAt = $started + 4.0;
  $released = false;
  $cancel = static function () use (&$released, $releaseAt, $a, $lock, $long, $ticket): bool {
    if (!$released && microtime(true) >= $releaseAt) {
      coreui_model_queue_unmark_long($a, $long);
      coreui_model_queue_release($a, $lock, $ticket);
      $released = true;
    }
    return false;
  };
  $second = coreui_model_queue_acquire($b, $lock, 1, $cancel, $long);
  $waited = microtime(true) - $started;
  img_gen_test(is_string($second) && $waited >= 3.5, 'a call with a 1 s limit waited ' . round($waited, 1) . ' s behind the image and then ran');
  coreui_model_queue_release($b, $lock, $second);
  // Without an image the usual limit holds.
  $third = coreui_model_queue_acquire($a, $lock, 5, null, $long);
  $started = microtime(true);
  $fourth = coreui_model_queue_acquire($b, $lock, 1, null, $long);
  img_gen_test($fourth === false && microtime(true) - $started < 3.0, 'behind a normal call the usual limit holds');
  coreui_model_queue_release($a, $lock, $third);
  $a->exec("DELETE FROM stu_console_model_queue WHERE finished_at IS NOT NULL AND ticket_id IN ('" . implode("','", array_filter([$ticket, $second, $third], 'is_string')) . "')");
}

$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tmp, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
foreach ($it as $f) { $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname()); }
rmdir($tmp);

echo 'CoreAI images in chat: marker, work loop step, hint, progress, result, making and keeping an image, cancel, history, '
  . 'attachments, deletion, switches and wiring OK' . ($dbWanted ? ', waiting behind an image (database) OK' : ' (no database here)') . "\n";
