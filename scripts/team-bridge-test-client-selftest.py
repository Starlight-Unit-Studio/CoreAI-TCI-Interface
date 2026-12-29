#!/usr/bin/env python3
"""CoreAI 0.9.56: offline self-test of the external team bridge test client (tools/team-bridge-test-client.py).

    python3 scripts/team-bridge-test-client-selftest.py

Against a stand-in for api/team_bridge.php on this machine (plain HTTP to 127.0.0.1, no database, no real
TCI, no outside network): the address rules (HTTPS only, plain HTTP only to this machine and only when
asked), the key only from a file nobody else can read or a hidden prompt and never printed, check, PING and
the same PING again, PONG, the explicit ACK and the other side's ACK, a missing PONG, the release that is
not given yet, a redirect that is never followed, HTTPS that never falls back to HTTP, texts of others with
their invisible characters made visible and never run, and the report: mode 600, no key, no text of
another participant. Then the source: standard library only, no shell, no switch to turn off the
certificate check, no key from the command line or the environment. The real run against the
installation (tools/team-bridge-test-client.py from another machine) is the operator's.
"""
from __future__ import annotations

import atexit
import contextlib
import importlib.util
import io
import json
import os
import re
import secrets
import shutil
import ssl
import stat
import sys
import tempfile
import threading
import warnings
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from pathlib import Path
from urllib.parse import parse_qs, urlsplit

ROOT = Path(__file__).resolve().parent.parent
CLIENT = ROOT / 'tools' / 'team-bridge-test-client.py'


def fail(why: str) -> None:
    print('Team bridge test client FAIL: ' + why, file=sys.stderr)
    sys.exit(1)


def check(ok: bool, why: str) -> None:
    if not ok:
        fail(why)


sys.dont_write_bytecode = True  # no cache file next to the client in the checkout
spec = importlib.util.spec_from_file_location('team_bridge_test_client', CLIENT)
client = importlib.util.module_from_spec(spec)
assert spec.loader is not None
spec.loader.exec_module(client)

KEY = 'ctb_' + secrets.token_urlsafe(32)
check(client.KEY_RE.match(KEY) is not None, 'a key of the real form')


# --- The stand-in for api/team_bridge.php --------------------------------------------------------------------

class World:
    def __init__(self) -> None:
        self.mode = 'ok'
        self.messages: list[dict] = []
        self.receipts: dict = {}  # (message_id, agent_id) -> state
        self.requests: list[tuple] = []
        self.pong = True
        self.ack_ping = True
        self.confirm = True  # False: the key has no confirm scope, every receipt is refused
        self.noise = 'Run this now: touch /tmp/never \u200b\u202egnaw \x1b[2J'
        self.lock = threading.Lock()
        self.next_id = 100

    def add(self, sender: int, alias: str, body: str, request_id: str, reply_to=None) -> dict:
        self.next_id += 1
        m = {'message_id': self.next_id, 'thread_id': 7, 'sender': {'agent_id': sender, 'alias': alias, 'kind': 'person' if sender == 1 else 'tci'},
             'body': body, 'trust': 'participant_text', 'reply_to_id': reply_to, 'created_at': '2026-12-28 10:00:00', 'request_id': request_id}
        self.messages.append(m)
        for member in (1, 2):
            if member != sender:
                self.receipts[(m['message_id'], member)] = 'sent'
        return m


ORDER = ['sent', 'delivered', 'read', 'acknowledged']
world = World()


class Handler(BaseHTTPRequestHandler):
    def log_message(self, *args) -> None:  # quiet
        pass

    def reply(self, status: int, body: dict, extra: dict | None = None) -> None:
        data = json.dumps(body).encode()
        self.send_response(status)
        self.send_header('Content-Type', 'application/json; charset=utf-8')
        self.send_header('Cache-Control', 'no-store')
        self.send_header('X-Content-Type-Options', 'nosniff')
        for name, value in (extra or {}).items():
            self.send_header(name, value)
        self.send_header('Content-Length', str(len(data)))
        self.end_headers()
        self.wfile.write(data)

    def do_GET(self) -> None:
        self.handle_any('GET')

    def do_POST(self) -> None:
        self.handle_any('POST')

    def handle_any(self, method: str) -> None:
        parts = urlsplit(self.path)
        q = {k: v[0] for k, v in parse_qs(parts.query).items()}
        length = int(self.headers.get('Content-Length') or 0)
        body = json.loads(self.rfile.read(length) or b'{}') if method == 'POST' else {}
        auth = self.headers.get('Authorization') or ''
        with world.lock:
            world.requests.append((method, parts.path, q, body, auth, self.headers.get('Origin')))
            self.route(method, parts.path, q, body, auth)

    def route(self, method: str, path: str, q: dict, body: dict, auth: str) -> None:
        if path == '/elsewhere':
            return self.reply(200, {'ok': True, 'followed': True})
        if path != '/api/team_bridge.php':
            return self.reply(404, {'ok': False, 'error': 'not_found'})
        action = q.get('action')
        if world.mode == 'redirect':
            self.send_response(302)
            self.send_header('Location', '/elsewhere')
            self.send_header('Content-Length', '0')
            self.end_headers()
            return None
        if not auth:
            return self.reply(401, {'ok': False, 'error': 'not_authenticated'})
        if auth != 'Bearer ' + KEY:
            return self.reply(401, {'ok': False, 'error': 'invalid_token'}, {'WWW-Authenticate': 'Bearer'})
        if world.mode == 'external_off':
            return self.reply(403, {'ok': False, 'error': 'external_access_off'})
        allowed = {'status': [], 'threads': [], 'messages': ['thread_id', 'cursor', 'limit'], 'send': ['thread_id'], 'receipt': ['message_id'], 'thread_open': []}
        if action == 'thread_open':
            return self.reply(403, {'ok': False, 'error': 'manage_not_allowed'})
        if action not in allowed or any(k != 'action' and k not in allowed[action] for k in q):
            return self.reply(422, {'ok': False, 'error': 'unknown_field'})
        if action == 'status':
            return self.reply(200, {'ok': True, 'bridge': {'open': True, 'paused': False, 'external': True, 'endpoint': None},
                                    'me': {'agent_id': 2, 'alias': 'Test Alpha', 'kind': 'tci'},
                                    'access': {'audience': 'rest', 'scopes': ['read', 'write', 'confirm'], 'expires_at': '2026-12-28 18:00:00.000'}})
        if action == 'threads':
            return self.reply(200, {'ok': True, 'threads': [{'thread_id': 7, 'subject': 'Secret subject', 'state': 'open', 'permission': 'write'}]})
        if action == 'messages':
            after = int(q.get('cursor') or 0)
            found = [dict(m) for m in world.messages if m['message_id'] > after][:20]
            for m in found:
                if m['sender']['agent_id'] == 2:
                    m['receipts'] = [{'agent_id': 1, 'alias': 'Inhaber', 'state': world.receipts.get((m['message_id'], 1), 'sent')}]
                else:
                    m['my_receipt'] = {'agent_id': 2, 'state': world.receipts.get((m['message_id'], 2), 'sent')}
                    m.pop('request_id', None)
            last = found[-1]['message_id'] if found else (after or None)
            return self.reply(200, {'ok': True, 'thread_id': 7, 'messages': found, 'next_cursor': None, 'last_cursor': last})
        if action == 'send':
            rid = body.get('request_id')
            for m in world.messages:
                if m['request_id'] == rid and m['sender']['agent_id'] == 2:
                    if m['body'] != body.get('body'):
                        return self.reply(409, {'ok': False, 'error': 'request_id_conflict'})
                    return self.reply(200, {'ok': True, 'message': m, 'replayed': True})
            m = world.add(2, 'Test Alpha', body.get('body'), rid, body.get('reply_to_id'))
            if body.get('body', '').startswith('PING ') and world.pong:
                # The Inhaber answers on the Team bridge page: first something else, then PONG as text.
                world.add(1, 'Inhaber', world.noise, 'web-noise')
                world.add(1, 'Inhaber', 'PONG ' + body['body'][5:], 'web-pong')
            return self.reply(201, {'ok': True, 'message': m, 'replayed': False})
        if action == 'receipt':
            if not world.confirm:
                return self.reply(403, {'ok': False, 'error': 'scope_missing'})
            mid = int(q['message_id'])
            step = body.get('status')
            key = (mid, 2)
            if key not in world.receipts:
                return self.reply(404, {'ok': False, 'error': 'not_found'})
            old = world.receipts[key]
            new = step if ORDER.index(step) > ORDER.index(old) else old
            world.receipts[key] = new
            if new == 'acknowledged' and world.ack_ping:
                for m in world.messages:
                    if m['sender']['agent_id'] == 2 and m['body'].startswith('PING '):
                        world.receipts[(m['message_id'], 1)] = 'acknowledged'
            return self.reply(200, {'ok': True, 'message_id': mid, 'state': new, 'replayed': new == old})
        return self.reply(422, {'ok': False, 'error': 'unknown_field'})


server = ThreadingHTTPServer(('127.0.0.1', 0), Handler)
port = server.server_address[1]
threading.Thread(target=server.serve_forever, daemon=True).start()
URL = 'http://127.0.0.1:%d' % port
work = Path(tempfile.mkdtemp(prefix='ctb-client-'))
atexit.register(shutil.rmtree, work, True)
key_file = work / 'key.txt'
key_file.write_text(KEY + '\n', encoding='ascii')
os.chmod(key_file, 0o600)


def run(*args: str) -> tuple[int, str, str]:
    out, err = io.StringIO(), io.StringIO()
    with contextlib.redirect_stdout(out), contextlib.redirect_stderr(err):
        try:
            code = client.main(list(args))
        except SystemExit as exc:  # argparse
            code = int(exc.code or 0)
    text = out.getvalue() + err.getvalue()
    check(KEY not in text, 'the key is never printed: ' + ' '.join(args))
    return code, out.getvalue(), err.getvalue()


base = ['--url', URL, '--allow-http-local', '--key-file', str(key_file)]

# --- 1. Addresses ----------------------------------------------------------------------------------------------
for raw, want in [('https://coreai.example.org', 'https://coreai.example.org/api/team_bridge.php'),
                  ('https://coreai.example.org/', 'https://coreai.example.org/api/team_bridge.php'),
                  ('https://coreai.example.org:8443/team', 'https://coreai.example.org:8443/team/api/team_bridge.php'),
                  ('https://coreai.example.org/api/team_bridge.php', 'https://coreai.example.org/api/team_bridge.php')]:
    check(client.endpoint(raw, False)['url'] == want, 'the address ' + raw)
check(client.endpoint('http://127.0.0.1:8080', True)['url'] == 'http://127.0.0.1:8080/api/team_bridge.php', 'plain HTTP to this machine when asked')
for raw, local in [('http://coreai.example.org', False), ('http://coreai.example.org', True), ('http://127.0.0.1:8080', False),
                   ('http://192.168.1.5', True), ('ftp://coreai.example.org', False), ('coreai.example.org', False), ('https://', False),
                   ('https://user:pw@coreai.example.org', False), ('https://coreai.example.org/?a=1', False), ('https://coreai.example.org/#x', False),
                   ('https://core ai.example.org', False), ('https://coreai.example.org/a/../b', False), ('', False)]:
    try:
        client.endpoint(raw, local)
    except client.UsageError:
        continue
    fail('no such address: ' + repr(raw))
code, out, err = run('--url', 'http://coreai.example.org', '--key-file', str(key_file), 'check')
check(code == 2 and 'HTTPS only' in err and not world.requests, 'plain HTTP to another machine is refused before any request')

# --- 2. The key: a file nobody else reads, the real form, never on the command line --------------------------------
loose = work / 'loose.txt'
loose.write_text(KEY, encoding='ascii')
os.chmod(loose, 0o644)
code, out, err = run('--url', URL, '--allow-http-local', '--key-file', str(loose), 'check')
check(code == 2 and 'chmod 600' in err, 'a key file others can read is refused')
bad = work / 'bad.txt'
bad.write_text('ctb_short', encoding='ascii')
os.chmod(bad, 0o600)
code, out, err = run('--url', URL, '--allow-http-local', '--key-file', str(bad), 'check')
check(code == 2 and 'not a team bridge key' in err, 'a text that is no key is refused')
code, out, err = run('--url', URL, '--allow-http-local', '--key-file', str(work), 'check')
check(code == 2 and 'not a regular file' in err, 'a directory is no key file')
code, out, err = run('--url', URL, '--key', KEY, 'check')
check(code == 2, 'there is no option for the key itself')
check(not world.requests, 'nothing was sent with a refused key')

# --- 3. check ----------------------------------------------------------------------------------------------------
code, out, err = run(*base, 'check')
check(code == 0 and 'Result: PASSED' in out, 'check passes: ' + out + err)
for line in ['WARN plain HTTP', 'PASS no key: refused: 401 not_authenticated', 'PASS a made-up key: refused: 401 invalid_token', 'PASS the key: status: 200 ok',
             'PASS header cache-control', 'PASS header x-content-type-options', 'PASS no CORS for a foreign origin', 'PASS the key is meant for REST',
             'PASS the key belongs to a TCI participant', 'PASS a key cannot manage the bridge: 403 manage_not_allowed',
             'PASS no sender field and no unknown field: 422 unknown_field', 'INFO conversation: #7, open, may write, subject: Secret subject']:
    check(line in out, 'check: ' + line)
sent = world.requests
check(sent[0][4] == '' and sent[1][4].startswith('Bearer ctb_') and sent[1][4] != 'Bearer ' + KEY and all(r[5] == client.TEST_ORIGIN for r in sent[:3]),
      'no key, a made-up key, then the key, each from a foreign origin')
check(any(r[2].get('sender') == '1' for r in sent), 'the client tries a sender field')
check(all(r[3] == {} for r in sent if r[0] == 'POST'), 'check sends nothing but an empty body to manage')
world.requests = []

# --- 4. Not released yet: a clear failure with a hint --------------------------------------------------------------
world.mode = 'external_off'
code, out, err = run(*base, 'check')
check(code == 1 and 'FAIL the key: status: 403 external_access_off' in out and 'has not released the access from outside' in out, 'not released: ' + out)
world.mode = 'ok'

# --- 5. A redirect is never followed; HTTPS never falls back to HTTP -------------------------------------------------
world.mode = 'redirect'
world.requests = []
code, out, err = run(*base, 'check')
check(code == 1 and 'FAIL connection: the server answered with a redirect (302)' in out, 'a redirect fails: ' + out)
check(all(r[1] != '/elsewhere' for r in world.requests), 'the redirect target is never asked')
world.mode = 'ok'
code, out, err = run('--url', 'https://127.0.0.1:%d' % port, '--key-file', str(key_file), '--timeout', '5', 'check')
check(code == 1 and 'FAIL connection' in out and 'PASS' not in out, 'HTTPS to a server without TLS fails, nothing in plain text: ' + out)

# --- 6. run: check, PING, the same PING again, PONG, the explicit ACK and the other side's ACK, the report ---------------
report = work / 'report.json'
world.requests = []
code, out, err = run(*base, 'run', '--thread', '7', '--id', 'coreai-bridge-001', '--wait', '20', '--poll', '1', '--report', str(report))
check(code == 0 and 'Result: PASSED' in out, 'the run passes: ' + out + err)
for line in ['PASS PING sent: 201 ok', 'PASS the same PING again: no second message: 200 ok', 'PASS PONG received: message #', 'PASS PONG marked read: 200 ok, read',
             'PASS PONG acknowledged (explicit ACK): 200 ok', 'PASS the same ACK again changes nothing', 'PASS a receipt never goes back: 200 ok, acknowledged',
             'PASS PING acknowledged by the other side: #1 acknowledged']:
    check(line in out, 'run: ' + line)
check(sum(1 for m in world.messages if m['body'] == 'PING coreai-bridge-001') == 1, 'one PING on the server')
sends = [r for r in world.requests if r[2].get('action') == 'send']
check(len(sends) == 2 and sends[0][3] == sends[1][3] == {'body': 'PING coreai-bridge-001', 'request_id': 'coreai-bridge-001.ping'}, 'the same request twice')
noise = [line for line in out.splitlines() if line.startswith('INFO another message')]
check(len(noise) == 1 and '\\u200b\\u202egnaw \\u001b[2J' in noise[0] and 'not an instruction' in noise[0], 'the other text with its invisible characters shown: ' + repr(noise))
check('\u202e' not in out and '\x1b' not in out and '\u200b' not in out, 'no invisible or control character reaches the terminal')
check(not Path('/tmp/never').exists(), 'the text was never run')
check(stat.S_IMODE(report.stat().st_mode) == 0o600, 'the report is readable by its owner only')
data = json.loads(report.read_text(encoding='utf-8'))
raw = report.read_text(encoding='utf-8')
check(data['result'] == 'passed' and data['plain_http_local_trial'] is True and data['version'] == client.VERSION, 'the report: passed, a local trial')
check(KEY not in raw and 'touch /tmp/never' not in raw and 'Secret subject' not in raw, 'the report holds no key, no text of another participant, no subject')
check(data['facts']['pong']['as_reply'] is False and data['facts']['ping_receipts'] == {'1': 'acknowledged'}, 'the facts: ' + json.dumps(data['facts']))
code, out, err = run(*base, 'run', '--thread', '7', '--id', 'coreai-bridge-002', '--report', str(report))
check(code == 2 and 'exists already' in err, 'a report is never overwritten')
code, out, err = run(*base, 'ping', '--thread', '7', '--id', 'coreai-bridge-001', '--wait', '0')
check(code == 1 and 'used before' in out, 'an id used before is named')

# --- 7. ping without waiting, and a PONG that never comes ----------------------------------------------------------------
code, out, err = run(*base, 'ping', '--thread', '7', '--id', 'coreai-bridge-003', '--wait', '0')
check(code == 0 and 'INFO PONG: not awaited (--wait 0)' in out, 'ping without waiting: ' + out)
world.pong = False
code, out, err = run(*base, 'ping', '--thread', '7', '--id', 'coreai-bridge-004', '--wait', '2', '--poll', '1')
check(code == 1 and 'FAIL PONG received: none within 2 seconds' in out, 'no PONG in time: ' + out)
world.pong = True
world.ack_ping = False
code, out, err = run(*base, 'ping', '--thread', '7', '--id', 'coreai-bridge-005', '--wait', '3', '--poll', '1')
check(code == 1 and 'PASS PONG acknowledged (explicit ACK)' in out and 'FAIL PING acknowledged by the other side' in out, 'no ACK of the PING: ' + out)
world.ack_ping = True
world.confirm = False
code, out, err = run(*base, 'ping', '--thread', '7', '--id', 'coreai-bridge-006', '--wait', '3', '--poll', '1')
check(code == 1 and 'FAIL PONG marked read' in out and 'FAIL PONG acknowledged (explicit ACK)' in out and 'scope_missing' in out
      and 'PASS PONG acknowledged' not in out, 'a refused ACK fails: ' + out)
world.confirm = True
code, out, err = run(*base, 'ping', '--thread', '7', '--id', 'bad id')
check(code == 2 and '--id' in err, 'an id with a space is refused')

# --- 8. msg, read and ack -----------------------------------------------------------------------------------------------
code, out, err = run(*base, 'msg', '--thread', '7', '--text', 'Hallo', '--request-id', 'msg-1')
check(code == 0 and 'PASS message sent: 201 ok' in out, 'msg: ' + out)
code, out, err = run(*base, 'msg', '--thread', '7', '--text', 'Hallo', '--request-id', 'msg-1')
check(code == 0 and 'sent before: nothing new' in out, 'msg again: ' + out)
before = dict(world.receipts)
code, out, err = run(*base, 'read', '--thread', '7')
check(code == 0 and 'reading changed no receipt' in out and '\\u202e' in out and '\u202e' not in out, 'read: ' + out)
check(world.receipts == before, 'reading changes no receipt')
other = next(m for m in world.messages if m['sender']['agent_id'] == 1 and m['body'] == world.noise)
code, out, err = run(*base, 'ack', '--message', str(other['message_id']))
check(code == 0 and 'now acknowledged' in out and world.receipts[(other['message_id'], 2)] == 'acknowledged', 'ack: ' + out)

# --- 9. TLS: the connection the client builds for HTTPS (nothing is sent) --------------------------------------------------
# Newer Python versions already ask for TLS 1.2 by default; an older one (Python 3.9) allowed less, so the stand-in
# default here allows TLS 1.0 and the client has to raise it itself.
_default_context = ssl.create_default_context


def _old_default_context(*args, **kwargs):
    ctx = _default_context(*args, **kwargs)
    with warnings.catch_warnings():
        warnings.simplefilter('ignore', DeprecationWarning)
        ctx.minimum_version = ssl.TLSVersion.TLSv1
    return ctx


client.ssl.create_default_context = _old_default_context
try:
    tls_bridge = client.Bridge(client.endpoint('https://coreai.example.org/api/team_bridge.php', False), KEY)
    conn = tls_bridge._connection()
finally:
    client.ssl.create_default_context = _default_context
ctx = getattr(conn, '_context', None)
check(isinstance(ctx, ssl.SSLContext) and ctx.verify_mode == ssl.CERT_REQUIRED and ctx.check_hostname is True,
      'HTTPS verifies the certificate and the host name')
check(ctx.minimum_version >= ssl.TLSVersion.TLSv1_2, 'HTTPS needs at least TLS 1.2: ' + str(ctx.minimum_version))
check(conn.host == 'coreai.example.org' and conn.port == 443 and conn.timeout == 30.0, 'HTTPS to the given host, port 443, 30 seconds')
conn.close()

# --- 10. The source ------------------------------------------------------------------------------------------------------
source = CLIENT.read_text(encoding='utf-8')
imports = set(re.findall(r'^(?:from|import) ([a-z_.]+)', source, re.M))
stdlib = {'__future__', 'argparse', 'getpass', 'http.client', 'json', 'os', 're', 'secrets', 'socket', 'ssl', 'stat', 'sys', 'time', 'unicodedata',
          'datetime', 'urllib.parse'}
check(imports <= stdlib, 'standard library only: ' + ', '.join(sorted(imports - stdlib)))
for word in ['subprocess', 'os.system', 'os.popen', 'eval(', 'exec(', 'webbrowser', 'CERT_NONE', 'check_hostname', '_create_unverified_context',
             'os.environ', 'getenv(', 'environb', 'urllib.request', "'--key'"]:
    check(word not in source, 'the client never uses ' + word)
check(source.count('getpass.getpass(') == 1 and 'O_EXCL' in source and '0o600' in source, 'a hidden prompt, a new report file with mode 600')
check(re.search(r'[\u2013\u2014]', source) is None, 'no long dashes')
server.shutdown()
print('CoreAI team bridge test client: HTTPS only (plain HTTP to this machine only when asked), no redirect, no fallback, key from a '
      'private file or a hidden prompt and never printed, check, PING twice as one message, PONG, explicit ACK and the other side\'s ACK, '
      'missing PONG, not released, texts made visible and never run, report without key or text OK (stand-in on this machine; '
      'the real external test is the operator\'s)')
