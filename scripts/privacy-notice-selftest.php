<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/api/privacy_notice_view.php';

function privacy_check(bool $ok, string $message): void {
  if (!$ok) throw new RuntimeException($message);
}
$de = coreui_privacy_notice_render('de', '');
$en = coreui_privacy_notice_render('en', '');
privacy_check(str_contains($de, 'lang="de"') && str_contains($de, 'noch keine Datenschutzerkl'), 'Missing German operator notice must be explicit');
privacy_check(str_contains($en, 'lang="en"') && str_contains($en, 'has not provided a privacy notice'), 'Missing English operator notice must be explicit');
privacy_check(!str_contains($en, 'Starlight Unit Studios'), 'Self-hosted default must not assume a studio controller');
privacy_check(coreui_privacy_notice_language(['en']) === 'de' && coreui_privacy_notice_language('<script>') === 'de', 'Invalid language must fall back safely');
$custom = coreui_privacy_notice_render('en', "Operator & Co\n<script>alert(1)</script>");
privacy_check(str_contains($custom, 'Operator &amp; Co') && str_contains($custom, '&lt;script&gt;') && !str_contains($custom, '<script>'), 'Operator notice must be escaped');
privacy_check(!str_contains($custom, 'has not provided a privacy notice'), 'Configured notice must replace missing notice');
privacy_check(str_contains($custom, 'External services may receive data'), 'External data paths must be explained');
privacy_check(str_contains($custom, 'initial-scale=1') && !str_contains($custom, 'user-scalable=no'), 'Page must support mobile zoom');
echo "PASS: privacy notice rendering, operator separation and escaping\n";
