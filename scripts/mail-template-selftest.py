#!/usr/bin/env python3
"""Decode the actual PHP mail output using Python's independent MIME parser."""
import base64
import json
from email import policy
from email.parser import BytesParser
from html.parser import HTMLParser
from pathlib import Path
import subprocess

ROOT = Path(__file__).resolve().parents[1]


class Html(HTMLParser):
    def __init__(self):
        super().__init__(convert_charrefs=True)
        self.tags = []
        self.links = []
        self.images = []
        self.text = []

    def handle_starttag(self, tag, attrs):
        self.tags.append(tag)
        values = dict(attrs)
        assert not any(key.startswith('on') for key in values), "active HTML attribute"
        if tag == 'a':
            self.links.append(values.get('href', ''))
        if tag == 'img':
            self.images.append(values.get('src', ''))

    def handle_data(self, data):
        self.text.append(data)


def main():
    cases = [
        {'subject': 'CoreAI: Testmail', 'text': 'Der E-Mail-Versand funktioniert.\n\nAngefordert in Admin Core.'},
        {'subject': 'Sicherheitscode ✓', 'text': 'Dein Code: 001234\r\n\r\nhttps://coreai.example.test/reset?token=a%2Bb&next=%2Fapp'},
        {'subject': '<img src=x onerror=alert(1)>', 'text': '<script>alert(1)</script>\n.Zeile mit Punkt\njavascript:alert(1)\n\nhttps://coreai.example.test/confirm?token=' + 'a' * 420 + '&kind=email'},
        {'subject': 'Mara hat geantwortet', 'text': 'ÄÖÜ ß 😀\n\n  Einrückung\nCode: 000007\n\n'},
    ]
    php = r'''require 'api/mail_template.php';
$cases = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
$out = [];
foreach ($cases as $case) {
  $mime = coreui_mail_mime($case['subject'], $case['text'], 'Operator <Test>', 'support@example.test');
  $out[] = base64_encode("MIME-Version: 1.0\r\nContent-Type: " . $mime['content_type'] . "\r\n\r\n" . $mime['body']);
}
echo json_encode($out, JSON_THROW_ON_ERROR);'''
    run = subprocess.run(['php', '-r', php], cwd=ROOT, input=json.dumps(cases), text=True, capture_output=True, check=True)
    assert not run.stderr, run.stderr
    messages = json.loads(run.stdout)
    for case, encoded in zip(cases, messages, strict=True):
        raw = base64.b64decode(encoded)
        assert b'\n' not in raw.replace(b'\r\n', b''), 'bare LF in MIME'
        assert max(map(len, raw.split(b'\r\n'))) <= 998, 'SMTP line limit'
        msg = BytesParser(policy=policy.default).parsebytes(raw)
        assert msg.get_content_type() == 'multipart/related' and not msg.defects
        parts = list(msg.iter_parts())
        assert len(parts) == 2 and parts[0].get_content_type() == 'multipart/alternative'
        alternatives = list(parts[0].iter_parts())
        assert [p.get_content_type() for p in alternatives] == ['text/plain', 'text/html']
        assert all(not p.defects for p in msg.walk())
        plain = alternatives[0].get_payload(decode=True).decode('utf-8')
        expected = case['text'].replace('\r\n', '\n').replace('\r', '\n').replace('\n', '\r\n')
        assert plain == expected, (repr(plain), repr(expected))
        html = alternatives[1].get_payload(decode=True).decode('utf-8')
        parsed = Html()
        parsed.feed(html)
        assert 'script' not in parsed.tags and 'iframe' not in parsed.tags and 'form' not in parsed.tags
        assert parsed.images == ['cid:coreai-stu-logo'], 'no external image tracking'
        assert all(url.startswith(('https://', 'http://', 'mailto:')) for url in parsed.links)
        assert case['subject'] in ''.join(parsed.text), 'escaped subject must remain readable'
        assert 'CoreAI' in ''.join(parsed.text) and 'STΛRLIGHT UNIT STUDIOS' in ''.join(parsed.text)
        assert 'Operator <Test>' in ''.join(parsed.text), 'configured sender, not private studio signature'
        if 'https://' in case['text']:
            expected_url = 'https://' + case['text'].split('https://', 1)[1].split()[0]
            assert expected_url in parsed.links, 'confirmation link preserved'
        logo = parts[1]
        assert logo.get_content_type() == 'image/png' and logo['Content-ID'] == '<coreai-stu-logo>'
        assert logo.get_payload(decode=True) == (ROOT / 'images/watermark_logo.png').read_bytes()
        assert 'kontakt@starlight-unit.de' not in html and 'Stuttgarter Str.' not in html
    print('Mail template: MIME decoded, exact plain text and codes, safe HTML and links, inline logo and sender scope verified.')


if __name__ == '__main__':
    main()
