#!/usr/bin/env python3
"""Exercise the actual anonymous PHP endpoint in an isolated app, never the deployment."""
import json
import os
from pathlib import Path
import shutil
import socket
import subprocess
import tempfile
import time
import urllib.error
import urllib.request

ROOT = Path(__file__).resolve().parents[1]

def main():
    php = shutil.which('php')
    if not php:
        raise RuntimeError('PHP CLI is required for public legal notice HTTP regressions')
    with tempfile.TemporaryDirectory(prefix='coreai-legal-http-') as tmp:
        app = Path(tmp)
        (app / 'api').mkdir()
        for name in ('privacy_notice.php', 'privacy_notice_view.php', 'legal_notice_store.php', 'config.php'):
            shutil.copyfile(ROOT / 'api' / name, app / 'api' / name)
        # Fixture-only configuration. No live account, DB connection, session or provider key is needed.
        (app / 'api/config.local.php').write_text("<?php\ndefine('STU_PRIVACY_NOTICE_DE','Own local privacy fixture');\n")
        with socket.socket() as sock:
            sock.bind(('127.0.0.1', 0))
            port = sock.getsockname()[1]
        process = subprocess.Popen([php, '-S', f'127.0.0.1:{port}', '-t', str(app)], stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
        base = f'http://127.0.0.1:{port}/api/privacy_notice.php'
        opener = urllib.request.build_opener(urllib.request.ProxyHandler({}))
        def request(query='', method='GET'):
            try:
                with opener.open(urllib.request.Request(base + query, method=method), timeout=3) as response:
                    return response.status, response.headers, response.read().decode('utf-8')
            except urllib.error.HTTPError as error:
                return error.code, error.headers, error.read().decode('utf-8')
        try:
            for _ in range(60):
                try:
                    request()
                    break
                except (urllib.error.URLError, ConnectionError):
                    if process.poll() is not None:
                        raise RuntimeError('Fixture PHP server exited')
                    time.sleep(0.05)
            else:
                raise RuntimeError('Fixture PHP server did not start')
            code, headers, body = request('?lang=de')
            assert code == 200 and 'Own local privacy fixture' in body
            assert 'no-store' in headers['Cache-Control'] and "default-src 'none'" in headers['Content-Security-Policy']
            assert headers.get('Set-Cookie') is None, 'public notice must not start a session'
            assert 'has not provided a privacy notice' in request('?lang=en')[2]
            assert 'has not provided a legal notice' in request('?document=imprint&lang=en')[2]
            code, headers, body = request('?lang=en', 'HEAD')
            assert code == 200 and body == ''
            for method in ('POST', 'PUT', 'DELETE'):
                code, headers, body = request('', method)
                assert code == 405 and headers['Allow'] == 'GET, HEAD' and body == ''
            directory = app / 'var/legal_notices'
            directory.mkdir(parents=True)
            texts = {'privacy': {'de': 'Own privacy DE <script>bad()</script>', 'en': 'Own privacy EN'},
                     'imprint': {'de': 'Own imprint DE', 'en': 'Privacy notice kept verbatim ?lang=de'}}
            publication = directory / 'published.json'
            publication.write_text(json.dumps({'version': 1, 'updated_at': 1, 'texts': texts}))
            for kind in ('privacy', 'imprint'):
                for lang in ('de', 'en'):
                    code, headers, body = request(f'?document={kind}&lang={lang}')
                    assert code == 200 and f'<html lang="{lang}">' in body
                    assert 'Starlight Unit Studios' not in body and '<script>' not in body
                    if kind == 'imprint':
                        assert '?document=imprint&amp;lang=en' in body
                        assert texts[kind][lang] in body
            assert '&lt;script&gt;' in request('?lang=de')[2]
            assert request('?lang[]=en')[0] == 200, 'invalid language falls back safely'
            publication.write_text('broken')
            assert request('?lang=de')[0] == 503, 'corrupt publication must not silently resurrect a former notice'
            assert 'Own local privacy fixture' not in request('?lang=de')[2]
            print('Public legal notices: real anonymous GET/HEAD, four documents, config fallback, escaped content, CSP, no sessions, method refusal and corrupt-store HTTP 503 verified')
        finally:
            process.terminate()
            try:
                process.wait(timeout=5)
            except subprocess.TimeoutExpired:
                process.kill()
                process.wait(timeout=5)

if __name__ == '__main__':
    main()
