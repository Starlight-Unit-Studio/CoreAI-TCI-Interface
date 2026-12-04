<?php
declare(strict_types=1);
// Pure protocol regressions shared by sync, SSE, the work loop and output filtering.
if (PHP_SAPI !== 'cli') exit(1);
$root = dirname(__DIR__);
define('STU_CHAT_LIB',1);
require_once $root . '/api/chat.php';
function protocol_test(bool $ok, string $why): void {
  if (!$ok) throw new RuntimeException('Document protocol FAIL: ' . $why);
}
$chat = (string)file_get_contents($root . '/api/chat.php');
$id = str_repeat('a',32);
$request = ['id'=>$id,'offset'=>0];
$json = json_encode($request,JSON_THROW_ON_ERROR);
$canonical = '[DOKUMENT: ' . $json . ']';
$announced = "Ich lese jetzt die gespeicherten Textabschnitte.\n\n[ DOKUMENT:\n" . $json . ' ]';
$notes = 'Literal ] } { and "quoted" \\ [WEB: find] [BROWSE: page] [PY]code[/PY] [ DOKUMENT: example ] `code`';
$search = ['id'=>$id,'action'=>'search','query'=>$notes,'notes'=>"Working notes: Grüße αβγ\nKeep this complete."];
$variants = [
  [$canonical,$request],
  ['[ DOKUMENT:' . "\n" . $json . ' ]',$request],
  [$announced,$request],
  ["Ich lese jetzt weiter. 😅\r\n\r\n\t[\r\n dokument \t:\r\n" . json_encode($request,JSON_PRETTY_PRINT) . "\r\n ]\r\n",$request],
  ['[COREUI_PUBLIC_PROGRESS]Ich lese den Anhang.[/COREUI_PUBLIC_PROGRESS]' . $canonical,$request],
  ['[COREUI_PUBLIC_PROGRESS]Ich lese den Anhang.[/COREUI_PUBLIC_PROGRESS]' . "\n" . $announced,$request],
  ["Ich suche im Original.\n[ DOKUMENT :\n" . json_encode($search,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE) . "\n]",$search],
];
$all = ['document','web','browse','python','pfile_read','pfile_edit','pfile_write','prun'];
foreach ($variants as [$reply,$expected]) {
  $parsed = coreui_documents_parse($reply);
  protocol_test(count($parsed['markers']) === 1 && coreui_documents_attempt($reply), 'formatted request is recognized once');
  protocol_test(is_string($parsed['input']) && json_decode($parsed['input'],true) === $expected, 'JSON fields survive formatting and quote-aware scanning intact');
  $tool = coreui_agent_next_tool($reply,$all);
  protocol_test($tool !== null && $tool['tool'] === 'document' && json_decode($tool['input'],true) === $expected, 'shared loop selects the real document operation');
  protocol_test(ember_agent_loop_first_tool($reply,$all) === $tool, 'stream first-decision handoff uses the same operation as sync');
  $sanitized = ember_sanitize_public_reply($reply,'');
  $handoff = ember_agent_loop_first_tool($sanitized,$all);
  protocol_test($handoff !== null && $handoff['tool'] === 'document' && json_decode($handoff['input'],true) === $expected, 'real pre-dispatch public sanitization preserves the complete request for streaming handoff');
  protocol_test(coreui_agent_next_tool($reply,array_diff($all,['document'])) === null, 'unavailable document access cannot fall through to another tool');
  protocol_test(ember_extract_web_marker($reply) === null && ember_extract_browse_marker($reply) === null && ember_py_extract_marker($reply) === null, 'literal argument markers do not become pre-loop browser, web or Python operations');
  $public = ember_strip_stray_tool_markers($reply);
  protocol_test(!str_contains($public,$id) && !preg_match('/\[\s*DOKUMENT\s*:/iu',$public), 'unexecuted protocol payload never reaches public output');
}
protocol_test(trim(ember_strip_stray_tool_markers($canonical)) === '', 'canonical filtering contract retained');
$quoted = [
  '`' . $canonical . '`', '``' . $canonical . '``',
  "```json\n" . $canonical . "\n```", "~~~text\n" . $announced . "\n~~~",
  "```\n" . $announced, '> ' . $canonical,
  "Example:\n    > " . $canonical,
];
foreach ($quoted as $reply) {
  protocol_test(!coreui_documents_attempt($reply) && coreui_documents_extract($reply) === null, 'quoted examples are inert');
  protocol_test(coreui_documents_strip_markers($reply) === $reply, 'quoted explanations remain intact');
}
$invalid = [
  'Example: ' . $canonical,
  '"' . $canonical . '"', '- ' . $canonical, $canonical . ' extra',
  $canonical . "\n" . $canonical,
  '[DOKUMENT: ' . json_encode($request+['notes'=>'Literal ``` and ~~~ remain JSON data']) . "]\n" . $canonical,
  "[WEB: another operation]\n" . $canonical,
  "[PY]code[/PY]\n" . $canonical,
  '[ DOKUMENT... ] Internal formatting deliberation.',
  '[DOKUMENT] Placeholder.',
  '[ DOKUMENT… ] Internal formatting deliberation.',
  '[ DOKUMENT: {"id":"../../etc/passwd"}]',
  '[ DOKUMENT: {"id":"' . $id . '","offset":"0"}]',
  '[ DOKUMENT: {"id":"' . $id . '","offset":10}]',
  '[ DOKUMENT: {"id":"' . $id . '","action":"write"}]',
  '[ DOKUMENT: {"id":"' . $id . '","query":"[WEB: find]",bad}]',
  "[ DOKUMENT:\n{broken [BROWSE: page] [PY]code[/PY]",
  '[ DOKUMENT: ' . json_encode(['id'=>$id,'notes'=>str_repeat('x',16001)]) . ' ]',
];
foreach ($invalid as $reply) {
  protocol_test(coreui_documents_attempt($reply) && coreui_documents_extract($reply) === null, 'invalid or ambiguous control block stays non-executable');
  protocol_test(coreui_agent_next_tool($reply,$all) === null && ember_agent_loop_first_tool($reply,$all) === null, 'no mixed-tool or malformed-argument fallback dispatch');
  protocol_test(!str_contains(coreui_documents_strip_markers($reply),$id), 'invalid raw control payload is removed too');
}
// Every cut-off of the canonical command is incomplete and must stay inert.
for ($i=0;$i<strlen($canonical);$i++) protocol_test(coreui_documents_extract(substr($canonical,0,$i)) === null, 'truncated command never executes');
// A quoted command does not hide a distinct, actual terminal block.
$explained = "Syntax: `" . $canonical . "`\n\n" . $announced;
protocol_test(coreui_documents_extract($explained) === $json, 'a real unquoted call after a quoted explanation still executes once');
$filtered = coreui_documents_strip_markers($explained);
protocol_test(substr_count($filtered,$id) === 1 && str_contains($filtered,'`'.$canonical.'`'), 'filter removes the actual control span and preserves the quoted one');
// The public filter must delegate to the protocol parser, without a second grammar.
protocol_test(str_contains($chat,"coreui_documents_strip_markers(\$out)") && !str_contains($chat,'|\\[DOKUMENT:'), 'public filtering shares the parser rather than maintaining a divergent regex');
echo "Document protocol: formatted and announced calls, complete JSON, shared dispatch, inert quotations, malformed/mixed requests and public filtering verified.\n";
