<?php
declare(strict_types=1);

/** Shared transactional mail presentation, based on the STU corporate mail layout.
 * Transport settings and recipients stay with mailer.php. No remote assets,
 * account-specific studio signature or request-derived host names enter here.
 */
function coreui_mail_html(string $subject, string $text, string $sender, string $from): string {
  $escape = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
  $text = str_replace(["\r\n", "\r"], "\n", $text);
  $paragraphs = preg_split('~\n[\t ]*\n~', $text) ?: [$text];
  $body = '';
  foreach ($paragraphs as $paragraph) {
    // Linkify only HTTP(S) URLs in plain text. Escape both the link target and
    // its complete visible text; message bodies are never trusted HTML.
    $pieces = preg_split('~(https?://[^\s<>"\x00-\x1f]+)~iu', $paragraph, -1, PREG_SPLIT_DELIM_CAPTURE);
    $html = '';
    foreach ($pieces ?: [$paragraph] as $i => $piece) {
      if ($i % 2 === 1 && filter_var($piece, FILTER_VALIDATE_URL)) {
        $safe = $escape($piece);
        $html .= '<a href="' . $safe . '" style="color:#285ec5;text-decoration:underline;overflow-wrap:anywhere;word-break:break-all;">' . $safe . '</a>';
      } else {
        $html .= nl2br($escape($piece), false);
      }
    }
    $body .= '<p style="margin:0 0 18px;white-space:pre-wrap;overflow-wrap:anywhere;word-wrap:break-word;">' . $html . '</p>';
  }
  $title = $escape($subject);
  $name = $escape($sender);
  $address = $escape($from);
  return '<!doctype html><html lang="de"><head><meta charset="utf-8">'
    . '<meta name="viewport" content="width=device-width,initial-scale=1">'
    . '<meta name="color-scheme" content="light"><title>' . $title . '</title></head>'
    . '<body style="margin:0;padding:0;background-color:#eef4ff;font-family:Arial,Helvetica,sans-serif;-webkit-text-size-adjust:100%;">'
    . '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="width:100%;border-collapse:collapse;">'
    . '<tr><td align="center" style="padding:16px 10px;">'
    . '<!--[if mso]><table role="presentation" width="640" cellspacing="0" cellpadding="0" border="0"><tr><td><![endif]-->'
    . '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" bgcolor="#ffffff" style="width:100%;max-width:640px;border-collapse:collapse;background-color:#ffffff;">'
    . '<tr><td bgcolor="#17263f" style="padding:24px 20px 22px;background-color:#17263f;color:#eef4ff;border-top:3px solid #5b92ff;border-bottom:3px solid #e29b39;">'
    . '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="width:100%;border-collapse:collapse;"><tr>'
    . '<td width="64" valign="middle" style="width:64px;padding-right:14px;"><img src="cid:coreai-stu-logo" width="56" height="56" alt="STU" style="display:block;width:56px;height:56px;border:0;color:#eef4ff;"></td>'
    . '<td valign="middle"><div style="font-size:10px;font-weight:bold;line-height:1.5;letter-spacing:1px;color:#91b7ff;">ST&#923;RLIGHT UNIT STUDIOS</div>'
    . '<div style="margin-top:5px;font-size:23px;font-weight:bold;line-height:1.25;color:#eef4ff;">CoreAI</div>'
    . '<div style="margin-top:4px;font-size:11px;line-height:1.5;letter-spacing:1px;color:#f0b96b;">TCI INTERFACE</div></td></tr></table></td></tr>'
    . '<tr><td style="padding:26px 20px 8px;color:#172d45;font-size:16px;line-height:1.6;overflow-wrap:anywhere;word-wrap:break-word;">'
    . '<h1 style="margin:0 0 22px;font-size:21px;line-height:1.35;color:#172d45;overflow-wrap:anywhere;">' . $title . '</h1>' . $body . '</td></tr>'
    . '<tr><td style="padding:8px 20px 24px;color:#50627a;font-size:12px;line-height:1.6;overflow-wrap:anywhere;">'
    . '<div style="padding-top:16px;border-top:1px solid #e29b39;"><strong style="color:#285ec5;">' . $name . '</strong><br>'
    . '<a href="mailto:' . $address . '" style="color:#285ec5;overflow-wrap:anywhere;">' . $address . '</a></div>'
    . '<p style="margin:14px 0 0;">Automatische Nachricht von CoreAI: TCI Interface.</p></td></tr></table>'
    . '<!--[if mso]></td></tr></table><![endif]--></td></tr></table></body></html>';
}

/** RFC 2046 alternatives with an embedded, local logo. Plain text stays intact. */
function coreui_mail_mime(string $subject, string $text, string $sender, string $from): array {
  $alternative = 'coreai_alt_' . bin2hex(random_bytes(18));
  $related = 'coreai_related_' . bin2hex(random_bytes(18));
  $crlf = static fn(string $s): string => (string)preg_replace('~\r\n|\r|\n~', "\r\n", $s);
  $part = static function (string $boundary, string $type, string $body) use ($crlf): string {
    return '--' . $boundary . "\r\nContent-Type: " . $type . "; charset=utf-8\r\n"
      . "Content-Transfer-Encoding: quoted-printable\r\n\r\n"
      . quoted_printable_encode($crlf($body)) . "\r\n";
  };
  $body = '--' . $related . "\r\nContent-Type: multipart/alternative; boundary=\"" . $alternative . "\"\r\n\r\n"
    . $part($alternative, 'text/plain', $text)
    . $part($alternative, 'text/html', coreui_mail_html($subject, $text, $sender, $from))
    . '--' . $alternative . "--\r\n";
  $logo = @file_get_contents(dirname(__DIR__) . '/images/watermark_logo.png');
  if (is_string($logo) && str_starts_with($logo, "\x89PNG\r\n\x1a\n")) {
    $body .= '--' . $related . "\r\nContent-Type: image/png; name=\"CoreAI-STU.png\"\r\n"
      . "Content-Transfer-Encoding: base64\r\nContent-ID: <coreai-stu-logo>\r\n"
      . "Content-Disposition: inline; filename=\"CoreAI-STU.png\"\r\n\r\n"
      . chunk_split(base64_encode($logo), 76, "\r\n");
  }
  $body .= '--' . $related . "--\r\n";
  return ['content_type'=>'multipart/related; type="multipart/alternative"; boundary="' . $related . '"', 'body'=>$body];
}
