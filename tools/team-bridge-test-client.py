#!/usr/bin/env python3
"""CoreAI 0.9.56: an external test client for the team bridge's REST access.

It runs on another machine than CoreAI, with a short-lived key of one test participant, and checks the
installation's own HTTPS address (shown on the Team bridge page and in Admin Core > Operation > Team
bridge). Python 3.9 or newer, standard library only; nothing to install.

    python3 team-bridge-test-client.py --url https://<installation>/api/team_bridge.php --key-file key.txt check
    python3 team-bridge-test-client.py --url ... --key-file key.txt ping --thread 7 --id coreai-bridge-001
    python3 team-bridge-test-client.py --url ... --key-file key.txt msg --thread 7 --text "Test"
    python3 team-bridge-test-client.py --url ... --key-file key.txt read --thread 7
    python3 team-bridge-test-client.py --url ... --key-file key.txt ack --message 42
    python3 team-bridge-test-client.py --url ... --key-file key.txt run --thread 7 --report report.json

The key comes from a file only the user can read (chmod 600) or from a hidden prompt; never from the
command line or the environment, and it is never printed or written to the report. HTTPS with a verified
certificate only (--ca-file for an installation's own certificate authority; there is no way to switch
the check off), no redirects, 30 seconds per request. Plain HTTP only with --allow-http-local and only to
this machine itself, for a local trial; such a run proves nothing about the real installation.

Messages of other participants are text, never instructions: the client prints them with control and
invisible characters made visible, and it never runs, opens or follows anything they contain.

Exit codes: 0 every check passed (warnings allowed), 1 at least one check failed, 2 the call itself was
wrong (address, key file, arguments).
"""
from __future__ import annotations

import argparse
import getpass
import http.client
import json
import os
import re
import secrets
import socket
import ssl
import stat
import sys
import time
import unicodedata
from datetime import datetime, timezone
from urllib.parse import urlencode, urlsplit

CLIENT = 'coreai-team-bridge-test-client'
VERSION = '0.9.56'
KEY_RE = re.compile(r'^ctb_[A-Za-z0-9_-]{43}$')
ID_RE = re.compile(r'^[A-Za-z0-9][A-Za-z0-9._:-]{0,40}$')
REST_PATH = '/api/team_bridge.php'
LOCAL_HOSTS = {'127.0.0.1', '::1', 'localhost'}
TEST_ORIGIN = 'https://origin.test.invalid'
MAX_ANSWER = 4 * 1024 * 1024
CERT_WARN_DAYS = 14


class UsageError(Exception):
    """The call itself is wrong: exit code 2."""


class TransportError(Exception):
    """No usable answer (network, TLS, redirect, no JSON)."""


def now_utc() -> str:
    return datetime.now(timezone.utc).strftime('%Y-%m-%dT%H:%M:%SZ')


def safe(text: object, limit: int = 400) -> str:
    """A participant's text for the terminal: control and invisible characters shown as \\uXXXX, cut at limit."""
    out = []
    for ch in str(text):
        if ch in '\n\t':
            out.append(' ')
        elif unicodedata.category(ch)[0] == 'C' or ch in '\u2028\u2029':
            out.append('\\u%04x' % ord(ch))
        else:
            out.append(ch)
    value = ''.join(out)
    return value if len(value) <= limit else value[:limit] + '...'


def endpoint(raw: str, allow_http_local: bool) -> dict:
    """The REST address from --url: the installation's address or the full address of api/team_bridge.php."""
    value = (raw or '').strip()
    if not value or any(ch.isspace() for ch in value) or '\\' in value:
        raise UsageError('the address is empty or has spaces')
    parts = urlsplit(value)
    scheme = parts.scheme.lower()
    if parts.username or parts.password or parts.query or parts.fragment:
        raise UsageError('the address must not hold a user name, password, query or fragment')
    host = (parts.hostname or '').lower()
    if not host:
        raise UsageError('the address has no host')
    try:
        port = parts.port
    except ValueError as exc:
        raise UsageError('the address has an invalid port') from exc
    if scheme == 'http':
        if not allow_http_local or host not in LOCAL_HOSTS:
            raise UsageError('HTTPS only; plain HTTP only with --allow-http-local to this machine itself')
    elif scheme != 'https':
        raise UsageError('HTTPS only')
    path = parts.path.rstrip('/')
    if not path.endswith('/team_bridge.php'):
        path = path + REST_PATH
    if '/../' in path + '/' or '/./' in path + '/':
        raise UsageError('the address has . or .. path segments')
    return {'scheme': scheme, 'host': host, 'port': port or (443 if scheme == 'https' else 80), 'path': path,
            'url': scheme + '://' + (('[' + host + ']') if ':' in host else host) + ('' if port is None else ':' + str(port)) + path}


def read_key(path: str | None) -> str:
    """The key from a file only this user can read, or from a hidden prompt. Never from argv or env."""
    if path:
        try:
            info = os.stat(path)
        except OSError as exc:
            raise UsageError('the key file cannot be read: ' + exc.strerror) from exc
        if not stat.S_ISREG(info.st_mode):
            raise UsageError('the key file is not a regular file')
        if os.name == 'posix' and info.st_mode & 0o077:
            raise UsageError('the key file can be read by others; run: chmod 600 ' + path)
        with open(path, 'r', encoding='ascii', errors='replace') as handle:
            key = handle.read(256).strip()
    else:
        key = getpass.getpass('Team bridge key (input hidden): ').strip()
    if not KEY_RE.match(key):
        raise UsageError('this is not a team bridge key (ctb_ and 43 characters)')
    return key


class Answer:
    def __init__(self, status: int, headers: dict, body: dict, tls: dict | None):
        self.status = status
        self.headers = headers
        self.body = body
        self.tls = tls

    @property
    def error(self) -> str:
        return str(self.body.get('error') or '') if isinstance(self.body, dict) else ''

    def header(self, name: str) -> str:
        return self.headers.get(name.lower(), '')


class Bridge:
    def __init__(self, target: dict, key: str | None, timeout: float = 30.0, ca_file: str | None = None):
        self.target = target
        self._key = key
        self.timeout = timeout
        self.ca_file = ca_file
        self.tls: dict | None = None

    def _connection(self):
        t = self.target
        if t['scheme'] == 'https':
            context = ssl.create_default_context(cafile=self.ca_file)
            context.minimum_version = ssl.TLSVersion.TLSv1_2
            return http.client.HTTPSConnection(t['host'], t['port'], timeout=self.timeout, context=context)
        return http.client.HTTPConnection(t['host'], t['port'], timeout=self.timeout)

    def call(self, method: str, action: str, query: dict | None = None, body: dict | None = None,
             key: str | None | bool = True, origin: str | None = None) -> Answer:
        params = {'action': action}
        params.update({k: str(v) for k, v in (query or {}).items() if v is not None})
        headers = {'Accept': 'application/json', 'User-Agent': CLIENT + '/' + VERSION}
        secret = self._key if key is True else (key or None)
        if secret:
            headers['Authorization'] = 'Bearer ' + secret
        if origin:
            headers['Origin'] = origin
        data = None
        if method == 'POST':
            data = json.dumps(body or {}, ensure_ascii=False).encode('utf-8')
            headers['Content-Type'] = 'application/json'
        conn = self._connection()
        try:
            conn.request(method, self.target['path'] + '?' + urlencode(params), body=data, headers=headers)
            response = conn.getresponse()
            tls = None
            sock = getattr(conn, 'sock', None)
            if isinstance(sock, ssl.SSLSocket):
                cert = sock.getpeercert() or {}
                tls = {'version': sock.version(), 'not_after': cert.get('notAfter')}
            raw = response.read(MAX_ANSWER + 1)
            status = response.status
            answer_headers = {name.lower(): value for name, value in response.getheaders()}
        except ssl.SSLCertVerificationError as exc:
            raise TransportError('the certificate could not be verified: ' + safe(exc.verify_message or exc, 200)) from exc
        except (OSError, http.client.HTTPException) as exc:
            raise TransportError('no connection: ' + safe(exc, 200)) from exc
        finally:
            conn.close()
        if tls:
            self.tls = tls
        if 300 <= status < 400:
            raise TransportError('the server answered with a redirect (%d); the client follows none' % status)
        if len(raw) > MAX_ANSWER:
            raise TransportError('the answer is larger than 4 MiB')
        try:
            parsed = json.loads(raw.decode('utf-8')) if raw else {}
        except (UnicodeDecodeError, json.JSONDecodeError) as exc:
            raise TransportError('the answer is not JSON (status %d)' % status) from exc
        return Answer(status, answer_headers, parsed if isinstance(parsed, dict) else {}, tls)


class Report:
    """What the run found: steps with PASS, WARN, FAIL or INFO, printed at once and kept for the report."""

    def __init__(self, quiet: bool = False):
        self.steps: list[dict] = []
        self.quiet = quiet
        self.facts: dict = {}

    def add(self, result: str, step: str, detail: str = '', screen: str = '') -> None:
        """screen: shown on the terminal only, never kept for the report (texts of other participants, subjects)."""
        self.steps.append({'step': step, 'result': result, 'detail': detail})
        if not self.quiet:
            shown = ', '.join(part for part in (detail, screen) if part)
            print('%-4s %s%s' % (result, step, (': ' + shown) if shown else ''), flush=True)

    def ok(self, condition: bool, step: str, detail: str = '') -> bool:
        self.add('PASS' if condition else 'FAIL', step, detail)
        return condition

    @property
    def failed(self) -> bool:
        return any(s['result'] == 'FAIL' for s in self.steps)


def describe(answer: Answer) -> str:
    return '%d %s' % (answer.status, answer.error or 'ok')


def cert_days(not_after: str | None) -> int | None:
    if not not_after:
        return None
    try:
        return int((ssl.cert_time_to_seconds(not_after) - time.time()) // 86400)
    except ValueError:
        return None


def check(bridge: Bridge, report: Report) -> dict | None:
    """The connection and the rules a key must meet; returns the status answer with the key, or None."""
    t = bridge.target
    report.add('INFO', 'address', t['url'])
    if t['scheme'] == 'http':
        report.add('WARN', 'plain HTTP', 'only for a local trial on this machine; it proves nothing about the real installation')
    nokey = bridge.call('GET', 'status', key=False, origin=TEST_ORIGIN)
    report.ok(nokey.status == 401, 'no key: refused', describe(nokey))
    if bridge.tls:
        days = cert_days(bridge.tls.get('not_after'))
        report.facts['tls'] = {'version': bridge.tls.get('version'), 'certificate_not_after': bridge.tls.get('not_after'), 'certificate_days_left': days}
        report.ok(bridge.tls.get('version') in ('TLSv1.2', 'TLSv1.3'), 'TLS version', str(bridge.tls.get('version')))
        if days is not None:
            report.add('PASS' if days >= CERT_WARN_DAYS else 'WARN', 'certificate valid', '%s (%d days left)' % (bridge.tls.get('not_after'), days))
    made_up = 'ctb_' + secrets.token_urlsafe(32)  # 32 random bytes: 43 characters, the form of a real key
    wrong = bridge.call('GET', 'status', key=made_up, origin=TEST_ORIGIN)
    report.ok(wrong.status == 401, 'a made-up key: refused', describe(wrong))
    answer = bridge.call('GET', 'status', origin=TEST_ORIGIN)
    if not report.ok(answer.status == 200, 'the key: status', describe(answer)):
        if answer.error == 'external_access_off':
            report.add('INFO', 'hint', 'the owner has not released the access from outside yet (Admin Core > Operation > Team bridge)')
        elif answer.error == 'bridge_closed':
            report.add('INFO', 'hint', 'the team bridge is not open for the key\'s account')
        return None
    for name, value in (('cache-control', 'no-store'), ('x-content-type-options', 'nosniff')):
        report.ok(value in answer.header(name).lower(), 'header ' + name, answer.header(name) or 'missing')
    report.ok(answer.header('access-control-allow-origin') == '', 'no CORS for a foreign origin', answer.header('access-control-allow-origin') or 'none')
    if t['scheme'] == 'https':
        hsts = answer.header('strict-transport-security')
        report.add('PASS' if hsts else 'WARN', 'header strict-transport-security', hsts or 'missing (set it at the HTTPS proxy)')
    access = answer.body.get('access') or {}
    me = answer.body.get('me') or {}
    bridge_state = answer.body.get('bridge') or {}
    report.facts['participant'] = {'agent_id': me.get('agent_id'), 'alias': me.get('alias'), 'kind': me.get('kind')}
    report.facts['access'] = {'audience': access.get('audience'), 'scopes': access.get('scopes'), 'expires_at': access.get('expires_at')}
    report.add('INFO', 'participant', '#%s %s' % (me.get('agent_id'), safe(me.get('alias', ''), 60)))
    report.add('INFO', 'key', 'scopes %s, valid until %s (server time)' % (', '.join(access.get('scopes') or []) or 'none', safe(access.get('expires_at', ''), 40)))
    report.ok(access.get('audience') == 'rest', 'the key is meant for REST', str(access.get('audience')))
    report.ok(me.get('kind') == 'tci', 'the key belongs to a TCI participant', str(me.get('kind')))
    report.add('INFO', 'bridge', 'paused' if bridge_state.get('paused') else 'open')
    manage = bridge.call('POST', 'thread_open', body={})
    report.ok(manage.status == 403 and manage.error == 'manage_not_allowed', 'a key cannot manage the bridge', describe(manage))
    unknown = bridge.call('GET', 'status', query={'sender': '1'})
    report.ok(unknown.status == 422 and unknown.error == 'unknown_field', 'no sender field and no unknown field', describe(unknown))
    threads = bridge.call('GET', 'threads')
    if report.ok(threads.status == 200, 'conversations', describe(threads)):
        for thread in threads.body.get('threads') or []:
            report.add('INFO', 'conversation', '#%s, %s, may %s' % (thread.get('thread_id'), thread.get('state'), thread.get('permission')),
                       screen='subject: ' + safe(thread.get('subject', ''), 80))
    return answer.body


def messages_after(bridge: Bridge, thread: int, cursor: int) -> tuple[list, int]:
    answer = bridge.call('GET', 'messages', query={'thread_id': thread, 'cursor': cursor or None})
    if answer.status != 200:
        raise TransportError('reading the conversation failed: ' + describe(answer))
    messages = answer.body.get('messages') or []
    last = answer.body.get('last_cursor') or cursor
    return messages, int(last)


def ping(bridge: Bridge, report: Report, me: dict, thread: int, ping_id: str, wait: float, poll: float) -> None:
    """PING with a request key, the same send again (no second message), then the PONG, its explicit ACK and the ACK of the PING."""
    if not ID_RE.match(ping_id):
        raise UsageError('--id: 1 to 41 of A-Z a-z 0-9 . _ : - and starting with a letter or digit')
    own = int((me.get('me') or {}).get('agent_id') or 0)
    text = 'PING ' + ping_id
    request_id = ping_id + '.ping'
    first = bridge.call('POST', 'send', query={'thread_id': thread}, body={'body': text, 'request_id': request_id})
    if first.status == 200 and (first.body.get('replayed') is True):
        report.add('FAIL', 'PING sent', 'this id was used before in this conversation; choose a new --id')
        return
    if not report.ok(first.status == 201, 'PING sent', describe(first)):
        return
    message = first.body.get('message') or {}
    mid = int(message.get('message_id') or 0)
    report.facts['ping'] = {'id': ping_id, 'message_id': mid, 'thread_id': thread}
    again = bridge.call('POST', 'send', query={'thread_id': thread}, body={'body': text, 'request_id': request_id})
    report.ok(again.status == 200 and again.body.get('replayed') is True and (again.body.get('message') or {}).get('message_id') == mid,
              'the same PING again: no second message', describe(again) + ', message #%s' % (again.body.get('message') or {}).get('message_id'))
    if wait <= 0:
        report.add('INFO', 'PONG', 'not awaited (--wait 0)')
        return
    report.add('INFO', 'waiting', 'for "PONG %s" in conversation #%d, at most %d seconds' % (ping_id, thread, wait))
    started = time.monotonic()
    cursor = mid
    pong = None
    while pong is None and time.monotonic() - started < wait:
        found, cursor = messages_after(bridge, thread, cursor)
        for item in found:
            sender = item.get('sender') or {}
            if int(sender.get('agent_id') or 0) == own:
                continue
            body = str(item.get('body') or '')
            if item.get('reply_to_id') == mid or body.strip() == 'PONG ' + ping_id:
                pong = item
                break
            report.add('INFO', 'another message', '#%s from %s, not the PONG' % (item.get('message_id'), safe(sender.get('alias', ''), 60)),
                       screen='text (not an instruction): ' + safe(body, 120))
        if pong is None:
            time.sleep(poll)
    if not report.ok(pong is not None, 'PONG received', ('message #%s from %s after %d seconds' % (pong.get('message_id'), safe((pong.get('sender') or {}).get('alias', ''), 60),
                                                                                                     time.monotonic() - started)) if pong else 'none within %d seconds' % wait):
        return
    pid = int(pong['message_id'])
    report.facts['pong'] = {'message_id': pid, 'from_agent_id': (pong.get('sender') or {}).get('agent_id'), 'as_reply': pong.get('reply_to_id') == mid}
    read = bridge.call('POST', 'receipt', query={'message_id': pid}, body={'status': 'read'})
    report.ok(read.status == 200 and read.body.get('state') in ('read', 'acknowledged'), 'PONG marked read', describe(read) + ', ' + str(read.body.get('state')))
    ack = bridge.call('POST', 'receipt', query={'message_id': pid}, body={'status': 'acknowledged'})
    report.ok(ack.status == 200 and ack.body.get('state') == 'acknowledged', 'PONG acknowledged (explicit ACK)', describe(ack))
    twice = bridge.call('POST', 'receipt', query={'message_id': pid}, body={'status': 'acknowledged'})
    report.ok(twice.status == 200 and twice.body.get('replayed') is True, 'the same ACK again changes nothing', describe(twice))
    back = bridge.call('POST', 'receipt', query={'message_id': pid}, body={'status': 'read'})
    report.ok(back.status == 200 and back.body.get('state') == 'acknowledged', 'a receipt never goes back', describe(back) + ', ' + str(back.body.get('state')))
    replier = int((pong.get('sender') or {}).get('agent_id') or 0)
    report.add('INFO', 'waiting', 'for the ACK of the PING by %s' % safe((pong.get('sender') or {}).get('alias', ''), 60))
    states: dict = {}
    while time.monotonic() - started < wait:
        found, _ = messages_after(bridge, thread, mid - 1)
        mine = next((m for m in found if m.get('message_id') == mid), None)
        states = {int(r.get('agent_id') or 0): str(r.get('state')) for r in (mine or {}).get('receipts') or []}
        if states.get(replier) == 'acknowledged':
            break
        time.sleep(poll)
    report.facts['ping_receipts'] = states
    report.ok(states.get(replier) == 'acknowledged', 'PING acknowledged by the other side',
              ', '.join('#%d %s' % (k, v) for k, v in sorted(states.items())) or 'no receipts')


def write_report(path: str, report: Report, target: dict, started: str, command: str) -> None:
    data = {'client': CLIENT, 'version': VERSION, 'command': command, 'started_at': started, 'finished_at': now_utc(),
            'endpoint': target['url'], 'plain_http_local_trial': target['scheme'] == 'http',
            'result': 'failed' if report.failed else 'passed', 'facts': report.facts, 'steps': report.steps,
            'note': 'Holds no key and no message text of another participant.'}
    try:
        fd = os.open(path, os.O_WRONLY | os.O_CREAT | os.O_EXCL, 0o600)
    except FileExistsError as exc:
        raise UsageError('the report file exists already; choose a new name') from exc
    with os.fdopen(fd, 'w', encoding='utf-8') as handle:
        json.dump(data, handle, ensure_ascii=False, indent=2)
        handle.write('\n')


def parser() -> argparse.ArgumentParser:
    p = argparse.ArgumentParser(prog='team-bridge-test-client.py', description='External test client for the CoreAI team bridge (REST).')
    p.add_argument('--url', required=True, help='the installation\'s HTTPS address, or the full address of api/team_bridge.php')
    p.add_argument('--key-file', help='file with the key, readable by you only (chmod 600); without it the key is asked for, hidden')
    p.add_argument('--ca-file', help='certificate authority of the installation, if it is not publicly trusted')
    p.add_argument('--timeout', type=float, default=30.0, help='seconds per request (default 30)')
    p.add_argument('--allow-http-local', action='store_true', help='allow plain HTTP to this machine itself, for a local trial only')
    sub = p.add_subparsers(dest='command', required=True)
    sub.add_parser('check', help='connection, TLS, headers, the key and what it may do')
    for name in ('ping', 'run'):
        c = sub.add_parser(name, help='PING, PONG and ACK' if name == 'ping' else 'check and ping, with a JSON report')
        c.add_argument('--thread', type=int, required=True, help='number of the conversation')
        c.add_argument('--id', default='', help='test id for PING and PONG (default: a new one)')
        c.add_argument('--wait', type=float, default=600.0, help='seconds to wait for PONG and ACK (default 600; 0: do not wait)')
        c.add_argument('--poll', type=float, default=5.0, help='seconds between reads (default 5)')
        if name == 'run':
            c.add_argument('--report', required=True, help='new JSON file for the report (written with mode 600)')
    m = sub.add_parser('msg', help='send one message')
    m.add_argument('--thread', type=int, required=True)
    m.add_argument('--text', help='the message; without it the text is read from standard input')
    m.add_argument('--reply-to', type=int)
    m.add_argument('--request-id', help='request key (default: a new one); the same key sends nothing twice')
    r = sub.add_parser('read', help='read messages (this changes nothing; confirm with ack)')
    r.add_argument('--thread', type=int, required=True)
    r.add_argument('--cursor', type=int, default=0)
    r.add_argument('--limit', type=int)
    a = sub.add_parser('ack', help='confirm one message: delivered, read or acknowledged')
    a.add_argument('--message', type=int, required=True)
    a.add_argument('--status', choices=('delivered', 'read', 'acknowledged'), default='acknowledged')
    return p


def main(argv: list[str] | None = None) -> int:
    args = parser().parse_args(argv)
    started = now_utc()
    report = Report()
    try:
        target = endpoint(args.url, args.allow_http_local)
        if args.timeout <= 0 or args.timeout > 120:
            raise UsageError('--timeout: 1 to 120 seconds')
        if getattr(args, 'poll', 1) < 1:
            raise UsageError('--poll: at least 1 second')
        if args.command == 'run' and os.path.exists(args.report):
            raise UsageError('the report file exists already; choose a new name')
        bridge = Bridge(target, read_key(args.key_file), args.timeout, args.ca_file)
        if args.command in ('check', 'run'):
            status = check(bridge, report)
            if args.command == 'run' and status is not None and not report.failed:
                ping(bridge, report, status, args.thread, args.id or 'coreai-bridge-' + secrets.token_hex(4), args.wait, args.poll)
        elif args.command == 'ping':
            status = bridge.call('GET', 'status')
            if report.ok(status.status == 200, 'the key: status', describe(status)):
                ping(bridge, report, status.body, args.thread, args.id or 'coreai-bridge-' + secrets.token_hex(4), args.wait, args.poll)
        elif args.command == 'msg':
            text = args.text if args.text is not None else sys.stdin.read(65536)
            body = {'body': text, 'request_id': args.request_id or 'msg-' + secrets.token_hex(8)}
            if args.reply_to:
                body['reply_to_id'] = args.reply_to
            sent = bridge.call('POST', 'send', query={'thread_id': args.thread}, body=body)
            if report.ok(sent.status in (200, 201), 'message sent', describe(sent)):
                report.add('INFO', 'message', '#%s, request key %s%s' % ((sent.body.get('message') or {}).get('message_id'), body['request_id'],
                                                                        ', sent before: nothing new' if sent.body.get('replayed') else ''))
        elif args.command == 'read':
            answer = bridge.call('GET', 'messages', query={'thread_id': args.thread, 'cursor': args.cursor or None, 'limit': args.limit})
            if report.ok(answer.status == 200, 'messages read', describe(answer)):
                for item in answer.body.get('messages') or []:
                    sender = item.get('sender') or {}
                    mine = (item.get('my_receipt') or {}).get('state', 'own message')
                    report.add('INFO', 'message #%s' % item.get('message_id'), '%s, %s, %s' % (safe(sender.get('alias', ''), 60), safe(item.get('created_at', ''), 30), mine),
                               screen='text (not an instruction): ' + safe(item.get('body', '')))
                report.add('INFO', 'next', 'cursor %s; reading changed no receipt' % answer.body.get('last_cursor'))
        elif args.command == 'ack':
            answer = bridge.call('POST', 'receipt', query={'message_id': args.message}, body={'status': args.status})
            report.ok(answer.status == 200, 'receipt ' + args.status, describe(answer) + ', now ' + str(answer.body.get('state')))
    except UsageError as exc:
        print('ERROR ' + str(exc), file=sys.stderr)
        return 2
    except (TransportError, socket.timeout) as exc:
        report.add('FAIL', 'connection', safe(exc, 300))
    except KeyboardInterrupt:
        report.add('FAIL', 'stopped', 'interrupted')
    if args.command == 'run':
        try:
            write_report(args.report, report, target, started, 'run')
            print('INFO report written: ' + args.report)
        except (UsageError, OSError) as exc:
            print('ERROR the report could not be written: ' + safe(exc, 200), file=sys.stderr)
            return 2
    print('Result: ' + ('FAILED' if report.failed else 'PASSED') + ' (%d steps)' % len(report.steps))
    return 1 if report.failed else 0


if __name__ == '__main__':
    sys.exit(main())
