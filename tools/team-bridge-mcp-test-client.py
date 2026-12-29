#!/usr/bin/env python3
"""CoreAI 0.9.58: a test client for the team bridge's MCP access with its OAuth 2.1 sign-in.

It runs on another machine than CoreAI and signs in the way an MCP client that supports OAuth 2.1 with
PKCE does: it reads the installation's metadata (RFC 9728 and RFC 8414), opens the sign-in with S256, takes
the callback address the browser shows, checks state and iss (RFC 9207), exchanges the code and then uses
the five tools of https://<installation>/mcp. Python 3.9 or newer, standard library only.

    python3 team-bridge-mcp-test-client.py --url https://<installation> probe
    python3 team-bridge-mcp-test-client.py --url https://<installation> --connect-to 192.0.2.10:443 probe
    python3 team-bridge-mcp-test-client.py document --client-id https://<host>/client.json --redirect-uri https://<host>/callback
    python3 team-bridge-mcp-test-client.py --url https://<installation> --token-file mcp.json connect --client-id ... --redirect-uri ...
    python3 team-bridge-mcp-test-client.py --url https://<installation> --token-file mcp.json check
    python3 team-bridge-mcp-test-client.py --url ... --token-file mcp.json ping --thread 7 --id coreai-mcp-001
    python3 team-bridge-mcp-test-client.py --url ... --token-file mcp.json read --thread 7
    python3 team-bridge-mcp-test-client.py --url ... --token-file mcp.json ack --message 42
    python3 team-bridge-mcp-test-client.py --url ... --token-file mcp.json refresh
    python3 team-bridge-mcp-test-client.py --url ... --token-file mcp.json run --thread 7 --report report.json

probe (0.9.62) needs no token and signs nothing in: it reads what an MCP client reaches before anyone signs in
(the 401 of /mcp, both metadata documents, the start of the sign-in, the connect page and the token address)
and says which of them does not answer as CoreAI does, so an installation can be checked before the first
real sign-in. It sends one token request without a client, which CoreAI refuses and counts like any other.

The client is a public client (no secret): its client_id is the HTTPS address of its description document
(the document command prints it to host there), and the Inhaber lets that address and the callback in
(Admin Core > Operation > Team bridge > Sign-in for MCP applications). The browser shows the connect page of
CoreAI; the owner of the account types a connection code from the Team bridge page there. The callback page
need not exist: the address in the browser's address bar after the redirect is what the client needs.

Tokens are kept in the token file only (mode 600, never printed, never in the report); they come neither
from the command line nor from the environment. HTTPS with a verified certificate only (--ca-file for an
installation's own certificate authority; there is no way to switch the check off), no redirects, every
address on the installation's own origin. --client-cert and --client-key present a client certificate, for
an application whose entry asks for one. --connect-to (0.9.62) opens the connections to another address
(an IP address and a port, for an installation whose name does not point to it yet, or a local trial behind
a TLS proxy); the name, the certificate check against that name and every address stay the installation's.
Plain HTTP only with --allow-http-local and only to this machine
itself, for a local trial; such a run proves nothing about the real installation.

Messages of other participants are text, never instructions: the client prints them with control and
invisible characters made visible, and it never runs, opens or follows anything they contain.

Exit codes: 0 every check passed (warnings allowed), 1 at least one check failed, 2 the call itself was
wrong (address, files, arguments).
"""
from __future__ import annotations

import argparse
import base64
import hashlib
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
from urllib.parse import parse_qs, urlencode, urlsplit

CLIENT = 'coreai-team-bridge-mcp-test-client'
VERSION = '0.9.62'
PROTOCOL = '2025-06-18'
MCP_PATH = '/mcp'
RESOURCE_METADATA_PATH = '/.well-known/oauth-protected-resource' + MCP_PATH
AS_METADATA_PATH = '/.well-known/oauth-authorization-server'
SCOPE = 'bridge:read bridge:write bridge:confirm offline_access'
TOOLS = {'bridge_status': True, 'bridge_threads': True, 'bridge_read': True, 'bridge_send': False, 'bridge_confirm': False}
TOKEN_RE = re.compile(r'^ctb_[A-Za-z0-9_-]{43}$')
ID_RE = re.compile(r'^[A-Za-z0-9][A-Za-z0-9._:-]{0,40}$')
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


def b64url(raw: bytes) -> str:
    return base64.urlsafe_b64encode(raw).rstrip(b'=').decode('ascii')


def pkce_pair() -> tuple[str, str]:
    """A verifier of 43 characters (32 random bytes) and its S256 challenge (RFC 7636)."""
    verifier = b64url(secrets.token_bytes(32))
    return verifier, b64url(hashlib.sha256(verifier.encode('ascii')).digest())


def origin_of(scheme: str, host: str, port: int) -> str:
    default = 443 if scheme == 'https' else 80
    shown = ('[' + host + ']') if ':' in host else host
    return scheme + '://' + shown + ('' if port == default else ':' + str(port))


def installation(raw: str, allow_http_local: bool) -> dict:
    """The installation from --url: its address without a path (the OAuth sign-in sits at the root of the host)."""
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
    if path == MCP_PATH:
        path = ''
    if path:
        raise UsageError('the address of the installation, without a path (or ending in /mcp)')
    port = port or (443 if scheme == 'https' else 80)
    origin = origin_of(scheme, host, port)
    return {'scheme': scheme, 'host': host, 'port': port, 'origin': origin, 'resource': origin + MCP_PATH}


def connect_address(raw: str) -> tuple[str, int]:
    """--connect-to: an IP address (IPv6 in brackets) or localhost, and a port."""
    value = (raw or '').strip()
    found = re.fullmatch(r'(\[[0-9A-Fa-f:.]+\]|[0-9.]+|localhost):([0-9]{1,5})', value)
    port = int(found.group(2)) if found else 0
    host = found.group(1).strip('[]') if found else ''
    if host and host != 'localhost':
        try:
            socket.inet_pton(socket.AF_INET6 if ':' in host else socket.AF_INET, host)
        except OSError:
            host = ''
    if not host or not 1 <= port <= 65535:
        raise UsageError('--connect-to: an IP address (IPv6 in brackets) or localhost, then a colon and a port')
    return host, port


def https_address(raw: str, what: str) -> str:
    value = (raw or '').strip()
    parts = urlsplit(value)
    if parts.scheme != 'https' or not parts.hostname or parts.username or parts.password or parts.fragment or any(ch.isspace() for ch in value) or len(value) > 255:
        raise UsageError(what + ': an HTTPS address without user name, fragment or spaces, at most 255 characters')
    return value


def client_document(client_id: str, redirect_uri: str) -> dict:
    """The description document of this public client (no secret, PKCE only), to host at the client_id address."""
    return {'client_id': client_id, 'client_name': 'CoreAI MCP test client', 'redirect_uris': [redirect_uri],
            'token_endpoint_auth_method': 'none', 'grant_types': ['authorization_code', 'refresh_token'], 'response_types': ['code']}


def private_file(path: str, what: str, limit: int = 65536) -> str:
    """A file only this user can read (chmod 600)."""
    try:
        info = os.stat(path)
    except OSError as exc:
        raise UsageError(what + ' cannot be read: ' + str(exc.strerror)) from exc
    if not stat.S_ISREG(info.st_mode):
        raise UsageError(what + ' is not a regular file')
    if os.name == 'posix' and info.st_mode & 0o077:
        raise UsageError(what + ' can be read by others; run: chmod 600 ' + path)
    with open(path, 'r', encoding='utf-8', errors='replace') as handle:
        return handle.read(limit)


def read_tokens(path: str, target: dict) -> dict:
    try:
        data = json.loads(private_file(path, 'the token file'))
    except json.JSONDecodeError as exc:
        raise UsageError('the token file is not JSON') from exc
    if not isinstance(data, dict) or not TOKEN_RE.match(str(data.get('access_token') or '')):
        raise UsageError('the token file holds no access token of the team bridge')
    if data.get('resource') != target['resource']:
        raise UsageError('the token file is for another installation: ' + safe(data.get('resource'), 120))
    return data


def write_tokens(path: str, data: dict, new: bool) -> None:
    """Mode 600; a new file never replaces one (connect), a refresh replaces it in one step."""
    if new:
        try:
            fd = os.open(path, os.O_WRONLY | os.O_CREAT | os.O_EXCL, 0o600)
        except FileExistsError as exc:
            raise UsageError('the token file exists already; choose a new name') from exc
        with os.fdopen(fd, 'w', encoding='utf-8') as handle:
            json.dump(data, handle, indent=2)
            handle.write('\n')
        return
    temp = path + '.new-' + secrets.token_hex(4)
    fd = os.open(temp, os.O_WRONLY | os.O_CREAT | os.O_EXCL, 0o600)
    with os.fdopen(fd, 'w', encoding='utf-8') as handle:
        json.dump(data, handle, indent=2)
        handle.write('\n')
    os.replace(temp, path)


class Answer:
    def __init__(self, status: int, headers: dict, raw: bytes):
        self.status = status
        self.headers = headers
        self.raw = raw

    def header(self, name: str) -> str:
        return self.headers.get(name.lower(), '')

    def json(self) -> dict:
        kind = self.header('content-type').split(';')[0].strip().lower()
        text = self.raw.decode('utf-8', errors='replace')
        if kind == 'text/event-stream':
            # One answer per POST: the data lines of the first event.
            lines = [line[5:].lstrip() for line in text.splitlines() if line.startswith('data:')]
            text = '\n'.join(lines)
        if not text.strip():
            return {}
        try:
            parsed = json.loads(text)
        except json.JSONDecodeError as exc:
            raise TransportError('the answer is not JSON (status %d)' % self.status) from exc
        return parsed if isinstance(parsed, dict) else {}


class ViaHttpsConnection(http.client.HTTPSConnection):
    """HTTPS over a connection to another address (--connect-to); TLS still checks the installation's name."""

    def __init__(self, host: str, port: int, via: tuple[str, int], **kw):
        super().__init__(host, port, **kw)
        self.via = via

    def connect(self) -> None:
        raw = socket.create_connection(self.via, self.timeout)
        try:
            self.sock = self._context.wrap_socket(raw, server_hostname=self.host)
        except BaseException:
            raw.close()
            raise


class Http:
    """Requests to the installation's own origin only: HTTPS with a verified certificate, no redirect."""

    def __init__(self, target: dict, timeout: float = 30.0, ca_file: str | None = None, cert: tuple | None = None, via: tuple | None = None):
        self.target = target
        self.timeout = timeout
        self.ca_file = ca_file
        self.cert = cert
        self.via = via
        self.tls: dict | None = None

    def context(self) -> ssl.SSLContext:
        context = ssl.create_default_context(cafile=self.ca_file)
        context.minimum_version = ssl.TLSVersion.TLSv1_2
        if self.cert:
            context.load_cert_chain(self.cert[0], self.cert[1])
        return context

    def request(self, method: str, path: str, headers: dict | None = None, body: bytes | None = None, redirect: bool = False) -> Answer:
        """redirect: a 3xx answer is returned for the caller to read (never followed); otherwise it is an error."""
        if not path.startswith('/') or path.startswith('//'):
            raise TransportError('an address outside the installation: ' + safe(path, 120))
        t = self.target
        if t['scheme'] == 'https' and self.via:
            conn = ViaHttpsConnection(t['host'], t['port'], self.via, timeout=self.timeout, context=self.context())
        elif t['scheme'] == 'https':
            conn = http.client.HTTPSConnection(t['host'], t['port'], timeout=self.timeout, context=self.context())
        else:
            conn = http.client.HTTPConnection(t['host'], t['port'], timeout=self.timeout)
        sent = {'User-Agent': CLIENT + '/' + VERSION}
        sent.update(headers or {})
        try:
            # 0.9.62: TLS version and certificate right after the handshake; a server that closes the
            # connection after its answer would leave nothing to read afterwards.
            conn.connect()
            sock = getattr(conn, 'sock', None)
            if isinstance(sock, ssl.SSLSocket):
                peer = sock.getpeercert() or {}
                self.tls = {'version': sock.version(), 'not_after': peer.get('notAfter')}
            conn.request(method, path, body=body, headers=sent)
            response = conn.getresponse()
            raw = response.read(MAX_ANSWER + 1)
            answer = Answer(response.status, {name.lower(): value for name, value in response.getheaders()}, raw)
        except ssl.SSLCertVerificationError as exc:
            raise TransportError('the certificate could not be verified: ' + safe(exc.verify_message or exc, 200)) from exc
        except (OSError, http.client.HTTPException) as exc:
            raise TransportError('no connection: ' + safe(exc, 200)) from exc
        finally:
            conn.close()
        if 300 <= answer.status < 400 and not redirect:
            raise TransportError('the server answered with a redirect (%d); the client follows none' % answer.status)
        if len(answer.raw) > MAX_ANSWER:
            raise TransportError('the answer is larger than 4 MiB')
        return answer

    def path_of(self, url: str, what: str) -> str:
        """The path of an address the metadata names, which must be on the installation's own origin."""
        parts = urlsplit(str(url or ''))
        try:
            port = parts.port or (443 if parts.scheme == 'https' else 80)
        except ValueError:
            port = -1
        if origin_of(parts.scheme, (parts.hostname or '').lower(), port) != self.target['origin'] or parts.fragment:
            raise TransportError(what + ' is not on the installation\'s origin: ' + safe(url, 160))
        return (parts.path or '/') + (('?' + parts.query) if parts.query else '')


class Mcp:
    """JSON-RPC over the MCP access, one POST per message, the token in the Authorization header."""

    def __init__(self, net: Http, token: str | None):
        self.net = net
        self._token = token
        self.version: str | None = None
        self.next_id = 0

    def post(self, message: dict, token: str | None | bool = True, origin: str | None = None) -> tuple[Answer, dict]:
        headers = {'Content-Type': 'application/json', 'Accept': 'application/json, text/event-stream'}
        secret = self._token if token is True else (token or None)
        if secret:
            headers['Authorization'] = 'Bearer ' + secret
        if self.version:
            headers['Mcp-Protocol-Version'] = self.version
        if origin:
            headers['Origin'] = origin
        answer = self.net.request('POST', MCP_PATH, headers, json.dumps(message).encode('utf-8'))
        kind = answer.header('content-type').split(';')[0].strip().lower()
        if not answer.raw or (answer.status >= 400 and kind not in ('application/json', 'text/event-stream')):
            # 0.9.62: a refusal in plain text (the MCP library refuses a page of another site so): the status says it.
            return answer, {}
        return answer, answer.json()

    def rpc(self, method: str, params: dict | None = None, **kw) -> tuple[Answer, dict]:
        self.next_id += 1
        message = {'jsonrpc': '2.0', 'id': self.next_id, 'method': method}
        if params is not None:
            message['params'] = params
        return self.post(message, **kw)

    def initialize(self) -> tuple[Answer, dict]:
        answer, data = self.rpc('initialize', {'protocolVersion': PROTOCOL, 'capabilities': {}, 'clientInfo': {'name': CLIENT, 'version': VERSION}})
        result = data.get('result') or {}
        if answer.status == 200 and result.get('protocolVersion'):
            self.version = str(result['protocolVersion'])
            self.post({'jsonrpc': '2.0', 'method': 'notifications/initialized'})
        return answer, data

    def tool(self, name: str, arguments: dict | None = None) -> tuple[int, dict, bool]:
        """(HTTP status, the tool's structured answer, whether it is a tool error)."""
        answer, data = self.rpc('tools/call', {'name': name, 'arguments': arguments or {}})
        result = data.get('result') or {}
        content = result.get('structuredContent')
        if not isinstance(content, dict):
            texts = [c.get('text') for c in result.get('content') or [] if isinstance(c, dict) and c.get('type') == 'text']
            try:
                content = json.loads(texts[0]) if texts else {}
            except (TypeError, json.JSONDecodeError):
                content = {}
        if 'error' in data:
            content = {'ok': False, 'error': 'rpc %s' % (data['error'] or {}).get('code')}
        return answer.status, content if isinstance(content, dict) else {}, bool(result.get('isError'))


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


def cert_days(not_after: str | None) -> int | None:
    if not not_after:
        return None
    try:
        return int((ssl.cert_time_to_seconds(not_after) - time.time()) // 86400)
    except ValueError:
        return None


def discover(net: Http, report: Report) -> dict | None:
    """The metadata of the MCP access and of its sign-in, as an MCP client reads them first."""
    t = net.target
    report.add('INFO', 'installation', t['origin'])
    if t['scheme'] == 'http':
        report.add('WARN', 'plain HTTP', 'only for a local trial on this machine; it proves nothing about the real installation')
    gate = net.request('POST', MCP_PATH, {'Content-Type': 'application/json', 'Accept': 'application/json, text/event-stream'},
                       json.dumps({'jsonrpc': '2.0', 'id': 1, 'method': 'initialize', 'params': {}}).encode())
    challenge = gate.header('www-authenticate')
    named = re.search(r'resource_metadata="([^"]+)"', challenge)
    report.ok(gate.status == 401 and challenge.lower().startswith('bearer ') and named is not None, 'no token: 401 naming the resource metadata',
              '%d %s' % (gate.status, safe(challenge, 200)))
    if net.tls:
        days = cert_days(net.tls.get('not_after'))
        report.facts['tls'] = {'version': net.tls.get('version'), 'certificate_not_after': net.tls.get('not_after'), 'certificate_days_left': days}
        report.ok(net.tls.get('version') in ('TLSv1.2', 'TLSv1.3'), 'TLS version', str(net.tls.get('version')))
        if days is not None:
            report.add('PASS' if days >= CERT_WARN_DAYS else 'WARN', 'certificate valid', '%s (%d days left)' % (net.tls.get('not_after'), days))
    rm_path = net.path_of(named.group(1), 'the resource metadata') if named else RESOURCE_METADATA_PATH
    rm = net.request('GET', rm_path, {'Accept': 'application/json'})
    resource = rm.json() if rm.status == 200 else {}
    if not report.ok(rm.status == 200 and resource.get('resource') == t['resource'], 'resource metadata (RFC 9728)', '%d %s' % (rm.status, safe(resource.get('resource'), 120))):
        return None
    servers = resource.get('authorization_servers') or []
    if not report.ok(servers == [t['origin']], 'the sign-in is the installation itself', safe(', '.join(map(str, servers)), 200)):
        return None
    am = net.request('GET', AS_METADATA_PATH, {'Accept': 'application/json'})
    meta = am.json() if am.status == 200 else {}
    if not report.ok(am.status == 200 and meta.get('issuer') == t['origin'], 'sign-in metadata (RFC 8414)', '%d issuer %s' % (am.status, safe(meta.get('issuer'), 120))):
        return None
    report.ok(meta.get('code_challenge_methods_supported') == ['S256'], 'PKCE with S256 only', str(meta.get('code_challenge_methods_supported')))
    report.ok(meta.get('authorization_response_iss_parameter_supported') is True, 'iss on the way back (RFC 9207)')
    report.ok(meta.get('client_id_metadata_document_supported') is True, 'client_id as the address of a description document')
    report.ok('none' in (meta.get('token_endpoint_auth_methods_supported') or []), 'a public client (no secret) may sign in',
              ', '.join(meta.get('token_endpoint_auth_methods_supported') or []))
    try:
        meta['_authorize_path'] = net.path_of(meta.get('authorization_endpoint'), 'the authorize address')
        meta['_token_path'] = net.path_of(meta.get('token_endpoint'), 'the token address')
    except TransportError as exc:
        report.add('FAIL', 'addresses of the sign-in', str(exc))
        return None
    return meta


def probe(net: Http, report: Report) -> None:
    """What an MCP client reaches before anyone signs in, without a token: nothing is signed in, nothing kept."""
    meta = discover(net, report)
    if meta is None:
        return
    t = net.target
    report.facts['addresses'] = {'resource': t['resource'], 'issuer': meta.get('issuer'), 'authorize': meta.get('authorization_endpoint'),
                                 'token': meta.get('token_endpoint')}
    start = net.request('GET', meta['_authorize_path'], {'Accept': 'text/html'}, redirect=True)
    location = start.header('location')
    base, _, fragment = location.partition('#')
    try:
        page = net.path_of(base, 'the connect page') if base else ''
    except TransportError as exc:
        report.add('FAIL', 'the sign-in start sends the browser to the connect page', str(exc))
        return
    if not report.ok(start.status in (302, 303) and page == '/connect.html' and fragment.startswith('error='),
                     'the sign-in start sends the browser to the connect page', '%d %s' % (start.status, safe(location, 160))):
        return
    connect_page = net.request('GET', page, {'Accept': 'text/html'})
    kind = connect_page.header('content-type').split(';')[0].strip().lower()
    report.ok(connect_page.status == 200 and kind == 'text/html', 'the connect page answers', '%d %s' % (connect_page.status, safe(kind, 60)))
    if t['scheme'] == 'https':
        hsts = connect_page.header('strict-transport-security')
        report.add('PASS' if 'max-age=' in hsts.lower() else 'WARN', 'header strict-transport-security', safe(hsts, 120) or 'missing (set it at the HTTPS proxy)')
    token = net.request('POST', meta['_token_path'], {'Content-Type': 'application/x-www-form-urlencoded', 'Accept': 'application/json'}, b'')
    try:
        answer = token.json()
    except TransportError:
        answer = {}
    error = answer.get('error') if isinstance(answer.get('error'), str) else ''
    report.ok(token.status in (400, 401) and bool(error) and 'no-store' in token.header('cache-control').lower(),
              'the token address refuses a request without a client, in JSON', '%d %s' % (token.status, safe(error or 'no JSON error', 60)))
    report.add('INFO', 'nothing signed in', 'probe used no token and kept nothing')


def ask_redirect(authorize_url: str) -> str:
    """The person opens the address and pastes back where the browser landed (replaced by the self-test)."""
    print('', flush=True)
    print('Open this address in a browser and confirm with a connection code from the Team bridge page:', flush=True)
    print(authorize_url, flush=True)
    print('', flush=True)
    return input('Then paste the full address the browser shows after the redirect: ')


def token_request(net: Http, meta: dict, form: dict) -> tuple[int, dict]:
    answer = net.request('POST', meta['_token_path'], {'Content-Type': 'application/x-www-form-urlencoded', 'Accept': 'application/json'},
                         urlencode(form).encode('ascii'))
    return answer.status, answer.json()


def token_record(target: dict, client_id: str, issued: dict) -> dict:
    return {'resource': target['resource'], 'issuer': target['origin'], 'client_id': client_id,
            'access_token': issued.get('access_token'), 'refresh_token': issued.get('refresh_token'),
            'expires_at': int(time.time()) + int(issued.get('expires_in') or 0), 'scope': issued.get('scope'), 'saved_at': now_utc()}


def connect(net: Http, report: Report, client_id: str, redirect_uri: str, token_file: str, scope: str) -> None:
    """The whole sign-in: metadata, PKCE (S256), the browser, state and iss, the code for tokens."""
    if os.path.exists(token_file):
        raise UsageError('the token file exists already; choose a new name')
    meta = discover(net, report)
    if meta is None or report.failed:
        report.add('INFO', 'sign-in', 'not started: the metadata above does not fit')
        return
    verifier, challenge = pkce_pair()
    state = b64url(secrets.token_bytes(16))
    query = urlencode({'response_type': 'code', 'client_id': client_id, 'redirect_uri': redirect_uri, 'scope': scope, 'state': state,
                       'code_challenge': challenge, 'code_challenge_method': 'S256', 'resource': net.target['resource']})
    pasted = ask_redirect(str(meta.get('authorization_endpoint')) + '?' + query).strip()
    back = urlsplit(pasted)
    want = urlsplit(redirect_uri)
    if not report.ok((back.scheme, back.netloc, back.path) == (want.scheme, want.netloc, want.path), 'back at the callback', safe(back.scheme + '://' + back.netloc + back.path, 200)):
        return
    params = {k: v[0] for k, v in parse_qs(back.query).items() if len(v) == 1}
    if not report.ok(params.get('state') == state, 'state is the one this client sent'):
        return
    if not report.ok(params.get('iss') == net.target['origin'], 'iss names the installation (RFC 9207)', safe(params.get('iss', 'missing'), 120)):
        return
    if 'error' in params:
        report.add('FAIL', 'sign-in refused', '%s %s' % (safe(params.get('error'), 60), safe(params.get('error_description', ''), 120)))
        return
    if not report.ok(bool(params.get('code')), 'a code came back'):
        return
    status, issued = token_request(net, meta, {'grant_type': 'authorization_code', 'code': params['code'], 'redirect_uri': redirect_uri,
                                                'code_verifier': verifier, 'client_id': client_id, 'resource': net.target['resource']})
    good = status == 200 and TOKEN_RE.match(str(issued.get('access_token') or '')) is not None and str(issued.get('token_type', '')).lower() == 'bearer'
    if not report.ok(good, 'code exchanged for an access token', '%d %s' % (status, safe(issued.get('error', 'ok'), 60))):
        return
    report.ok(bool(issued.get('refresh_token')), 'a refresh token came with it', 'scope ' + safe(issued.get('scope', ''), 120))
    # The code is not tried a second time: CoreAI then ends the whole connection, as OAuth 2.1 asks.
    write_tokens(token_file, token_record(net.target, client_id, issued), new=True)
    report.add('INFO', 'token file', token_file + ' (mode 600; the tokens are not shown)')
    report.facts['connection'] = {'client_id': client_id, 'scope': issued.get('scope'), 'expires_in': issued.get('expires_in')}


def refresh(net: Http, report: Report, tokens: dict, token_file: str) -> None:
    """A new pair for the refresh token; the old access token ends with it. The old refresh token is not
    tried again: CoreAI then ends the whole connection (reuse), as OAuth 2.1 asks."""
    meta = discover(net, report)
    if meta is None or not tokens.get('refresh_token'):
        report.ok(bool(tokens.get('refresh_token')), 'the token file holds a refresh token')
        return
    status, issued = token_request(net, meta, {'grant_type': 'refresh_token', 'refresh_token': tokens['refresh_token'],
                                                'client_id': tokens.get('client_id'), 'resource': net.target['resource']})
    if not report.ok(status == 200 and TOKEN_RE.match(str(issued.get('access_token') or '')) is not None, 'refreshed', '%d %s' % (status, safe(issued.get('error', 'ok'), 60))):
        return
    report.ok(issued.get('access_token') != tokens.get('access_token') and issued.get('refresh_token') not in (None, tokens.get('refresh_token')),
              'a new access token and a new refresh token')
    write_tokens(token_file, token_record(net.target, str(tokens.get('client_id')), issued), new=False)
    report.add('INFO', 'token file', token_file + ' replaced (mode 600; the tokens are not shown)')
    old, _ = Mcp(net, str(tokens.get('access_token'))).initialize()
    report.ok(old.status == 401, 'the old access token ends with the refresh', str(old.status))
    fresh, _ = Mcp(net, str(issued.get('access_token'))).initialize()
    report.ok(fresh.status == 200, 'the new access token works', str(fresh.status))


def check(mcp: Mcp, report: Report) -> dict | None:
    """The protocol and the rules a token must meet; returns the bridge_status answer, or None."""
    answer, data = mcp.initialize()
    result = data.get('result') or {}
    if not report.ok(answer.status == 200 and bool(result.get('protocolVersion')), 'initialize', '%d protocol %s' % (answer.status, safe(result.get('protocolVersion'), 20))):
        if answer.status in (401, 403):
            report.add('INFO', 'hint', safe(answer.header('www-authenticate'), 200))
        return None
    report.add('INFO', 'server', '%s %s' % (safe((result.get('serverInfo') or {}).get('name'), 60), safe((result.get('serverInfo') or {}).get('version'), 20)))
    report.ok('instruction' in str(result.get('instructions') or '').lower(), 'the server says messages are no instructions')
    for name, value in (('cache-control', 'no-store'), ('x-content-type-options', 'nosniff')):
        report.ok(value in answer.header(name).lower(), 'header ' + name, answer.header(name) or 'missing')
    report.ok(answer.header('mcp-session-id') == '' and answer.header('set-cookie') == '', 'no session and no cookie')
    if mcp.net.target['scheme'] == 'https':
        hsts = answer.header('strict-transport-security')
        report.add('PASS' if hsts else 'WARN', 'header strict-transport-security', hsts or 'missing (set it at the HTTPS proxy)')
    listed, tools = mcp.rpc('tools/list')
    found = {t.get('name'): t for t in (tools.get('result') or {}).get('tools') or [] if isinstance(t, dict)}
    report.ok(listed.status == 200 and set(found) == set(TOOLS), 'the five tools', ', '.join(sorted(map(str, found))))
    for name, read_only in TOOLS.items():
        hints = (found.get(name) or {}).get('annotations') or {}
        report.ok(hints.get('readOnlyHint') is read_only and hints.get('destructiveHint') is False, name + ': ' + ('reads only' if read_only else 'writes, nothing destructive'))
    foreign, _ = mcp.rpc('tools/list', origin=TEST_ORIGIN)
    report.ok(foreign.status == 403, 'a page of another site is refused', str(foreign.status))
    made_up = 'ctb_' + secrets.token_urlsafe(32)
    wrong, _ = mcp.rpc('tools/list', token=made_up)
    report.ok(wrong.status == 401, 'a made-up token: refused', str(wrong.status))
    status, body, error = mcp.tool('bridge_status')
    if not report.ok(status == 200 and not error and body.get('ok') is True, 'bridge_status', '%d %s' % (status, safe(body.get('error', 'ok'), 60))):
        if body.get('error') == 'external_access_off':
            report.add('INFO', 'hint', 'the owner has not released the access from outside yet (Admin Core > Operation > Team bridge)')
        return None
    access = body.get('access') or {}
    me = body.get('me') or {}
    report.facts['participant'] = {'agent_id': me.get('agent_id'), 'alias': me.get('alias'), 'kind': me.get('kind')}
    report.facts['access'] = {'audience': access.get('audience'), 'scopes': access.get('scopes'), 'expires_at': access.get('expires_at')}
    report.add('INFO', 'participant', '#%s %s' % (me.get('agent_id'), safe(me.get('alias', ''), 60)))
    report.ok(access.get('audience') == 'mcp', 'the token is meant for MCP', str(access.get('audience')))
    report.ok(me.get('kind') == 'tci', 'the token belongs to a TCI participant', str(me.get('kind')))
    status, threads, error = mcp.tool('bridge_threads')
    if report.ok(status == 200 and not error, 'conversations', '%d %s' % (status, safe(threads.get('error', 'ok'), 60))):
        for thread in threads.get('threads') or []:
            report.add('INFO', 'conversation', '#%s, %s, may %s' % (thread.get('thread_id'), thread.get('state'), thread.get('permission')),
                       screen='subject: ' + safe(thread.get('subject', ''), 80))
    return body


def messages_after(mcp: Mcp, thread: int, cursor: int) -> tuple[list, int]:
    arguments = {'thread_id': thread}
    if cursor:
        arguments['cursor'] = cursor
    status, body, error = mcp.tool('bridge_read', arguments)
    if status != 200 or error:
        raise TransportError('reading the conversation failed: %d %s' % (status, safe(body.get('error'), 60)))
    return body.get('messages') or [], int(body.get('last_cursor') or cursor)


def ping(mcp: Mcp, report: Report, me: dict, thread: int, ping_id: str, wait: float, poll: float) -> None:
    """PING with a request key, the same send again (no second message), then the PONG, its explicit ACK and the ACK of the PING."""
    if not ID_RE.match(ping_id):
        raise UsageError('--id: 1 to 41 of A-Z a-z 0-9 . _ : - and starting with a letter or digit')
    own = int((me.get('me') or {}).get('agent_id') or 0)
    text = 'PING ' + ping_id
    request_id = ping_id + '.ping'
    status, first, error = mcp.tool('bridge_send', {'thread_id': thread, 'body': text, 'request_id': request_id})
    if first.get('replayed') is True:
        report.add('FAIL', 'PING sent', 'this id was used before in this conversation; choose a new --id')
        return
    if not report.ok(status == 200 and not error and first.get('ok') is True, 'PING sent', '%d %s' % (status, safe(first.get('error', 'ok'), 60))):
        return
    mid = int((first.get('message') or {}).get('message_id') or 0)
    report.facts['ping'] = {'id': ping_id, 'message_id': mid, 'thread_id': thread}
    status, again, error = mcp.tool('bridge_send', {'thread_id': thread, 'body': text, 'request_id': request_id})
    report.ok(not error and again.get('replayed') is True and (again.get('message') or {}).get('message_id') == mid, 'the same PING again: no second message',
              'message #%s' % (again.get('message') or {}).get('message_id'))
    if wait <= 0:
        report.add('INFO', 'PONG', 'not awaited (--wait 0)')
        return
    report.add('INFO', 'waiting', 'for "PONG %s" in conversation #%d, at most %d seconds' % (ping_id, thread, wait))
    started = time.monotonic()
    cursor = mid
    pong = None
    while pong is None and time.monotonic() - started < wait:
        found, cursor = messages_after(mcp, thread, cursor)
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
    if not report.ok(pong is not None, 'PONG received', ('message #%s from %s' % (pong.get('message_id'), safe((pong.get('sender') or {}).get('alias', ''), 60)))
                     if pong else 'none within %d seconds' % wait):
        return
    pid = int(pong['message_id'])
    report.facts['pong'] = {'message_id': pid, 'from_agent_id': (pong.get('sender') or {}).get('agent_id'), 'as_reply': pong.get('reply_to_id') == mid}
    for step, want in (('read', ('read', 'acknowledged')), ('acknowledged', ('acknowledged',))):
        status, receipt, error = mcp.tool('bridge_confirm', {'message_id': pid, 'status': step})
        report.ok(not error and receipt.get('state') in want, 'PONG ' + ('marked read' if step == 'read' else 'acknowledged (explicit ACK)'),
                  '%d %s' % (status, safe(receipt.get('state') or receipt.get('error'), 40)))
    status, twice, error = mcp.tool('bridge_confirm', {'message_id': pid, 'status': 'acknowledged'})
    report.ok(not error and twice.get('replayed') is True, 'the same ACK again changes nothing')
    status, back, error = mcp.tool('bridge_confirm', {'message_id': pid, 'status': 'read'})
    report.ok(not error and back.get('state') == 'acknowledged', 'a receipt never goes back', safe(back.get('state') or back.get('error'), 40))
    replier = int((pong.get('sender') or {}).get('agent_id') or 0)
    report.add('INFO', 'waiting', 'for the ACK of the PING by %s' % safe((pong.get('sender') or {}).get('alias', ''), 60))
    states: dict = {}
    while time.monotonic() - started < wait:
        found, _ = messages_after(mcp, thread, mid - 1)
        mine = next((m for m in found if m.get('message_id') == mid), None)
        states = {int(r.get('agent_id') or 0): str(r.get('state')) for r in (mine or {}).get('receipts') or []}
        if states.get(replier) == 'acknowledged':
            break
        time.sleep(poll)
    report.facts['ping_receipts'] = states
    report.ok(states.get(replier) == 'acknowledged', 'PING acknowledged by the other side', ', '.join('#%d %s' % (k, v) for k, v in sorted(states.items())) or 'no receipts')


def write_report(path: str, report: Report, target: dict, started: str, command: str) -> None:
    data = {'client': CLIENT, 'version': VERSION, 'command': command, 'started_at': started, 'finished_at': now_utc(),
            'resource': target['resource'], 'plain_http_local_trial': target['scheme'] == 'http',
            'result': 'failed' if report.failed else 'passed', 'facts': report.facts, 'steps': report.steps,
            'note': 'Holds no token and no message text of another participant.'}
    try:
        fd = os.open(path, os.O_WRONLY | os.O_CREAT | os.O_EXCL, 0o600)
    except FileExistsError as exc:
        raise UsageError('the report file exists already; choose a new name') from exc
    with os.fdopen(fd, 'w', encoding='utf-8') as handle:
        json.dump(data, handle, ensure_ascii=False, indent=2)
        handle.write('\n')


def parser() -> argparse.ArgumentParser:
    p = argparse.ArgumentParser(prog='team-bridge-mcp-test-client.py', description='Test client for the MCP access of the CoreAI team bridge.')
    p.add_argument('--url', help='the installation\'s HTTPS address (without a path), or its /mcp address')
    p.add_argument('--token-file', help='the file with the tokens (mode 600); written by connect')
    p.add_argument('--ca-file', help='certificate authority of the installation, if it is not publicly trusted')
    p.add_argument('--client-cert', help='client certificate (PEM) to present, for an application whose entry asks for one')
    p.add_argument('--client-key', help='its private key (PEM), readable by you only (chmod 600)')
    p.add_argument('--connect-to', help='connect to this IP address and port instead of the installation\'s name; the name and its certificate check stay')
    p.add_argument('--timeout', type=float, default=30.0, help='seconds per request (default 30)')
    p.add_argument('--allow-http-local', action='store_true', help='allow plain HTTP to this machine itself, for a local trial only')
    sub = p.add_subparsers(dest='command', required=True)
    for name in ('document', 'connect'):
        c = sub.add_parser(name, help='print the description document to host' if name == 'document' else 'sign in and keep the tokens')
        c.add_argument('--client-id', required=True, help='HTTPS address where the description document is served')
        c.add_argument('--redirect-uri', required=True, help='HTTPS callback address, as in the document and in Admin Core')
        if name == 'connect':
            c.add_argument('--scope', default=SCOPE, help='scopes to ask for (default: %s)' % SCOPE)
    pr = sub.add_parser('probe', help='without a token: what an MCP client reaches before anyone signs in')
    pr.add_argument('--report', help='new JSON file for the report (written with mode 600)')
    sub.add_parser('check', help='protocol, headers, the five tools and what the token may do')
    sub.add_parser('refresh', help='a new token pair; the old access token ends with it')
    for name in ('ping', 'run'):
        c = sub.add_parser(name, help='PING, PONG and ACK' if name == 'ping' else 'check and ping, with a JSON report')
        c.add_argument('--thread', type=int, required=True, help='number of the conversation')
        c.add_argument('--id', default='', help='test id for PING and PONG (default: a new one)')
        c.add_argument('--wait', type=float, default=600.0, help='seconds to wait for PONG and ACK (default 600; 0: do not wait)')
        c.add_argument('--poll', type=float, default=5.0, help='seconds between reads (default 5)')
        if name == 'run':
            c.add_argument('--report', required=True, help='new JSON file for the report (written with mode 600)')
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
    target = None
    try:
        if args.command == 'document':
            client_id = https_address(args.client_id, '--client-id')
            print(json.dumps(client_document(client_id, https_address(args.redirect_uri, '--redirect-uri')), indent=2))
            return 0
        if not args.url:
            raise UsageError('--url is needed')
        target = installation(args.url, args.allow_http_local)
        if args.timeout <= 0 or args.timeout > 120:
            raise UsageError('--timeout: 1 to 120 seconds')
        if getattr(args, 'poll', 1) < 1:
            raise UsageError('--poll: at least 1 second')
        if bool(args.client_cert) != bool(args.client_key):
            raise UsageError('--client-cert and --client-key go together')
        cert = None
        if args.client_cert:
            private_file(args.client_key, 'the client key')
            cert = (args.client_cert, args.client_key)
        if getattr(args, 'report', None) and os.path.exists(args.report):
            raise UsageError('the report file exists already; choose a new name')
        via = None
        if args.connect_to:
            if target['scheme'] != 'https':
                raise UsageError('--connect-to needs an HTTPS address')
            via = connect_address(args.connect_to)
        net = Http(target, args.timeout, args.ca_file, cert, via)
        if args.command == 'probe':
            probe(net, report)
        elif not args.token_file:
            raise UsageError('--token-file is needed')
        elif args.command == 'connect':
            connect(net, report, https_address(args.client_id, '--client-id'), https_address(args.redirect_uri, '--redirect-uri'), args.token_file, args.scope)
        elif args.command == 'refresh':
            refresh(net, report, read_tokens(args.token_file, target), args.token_file)
        else:
            mcp = Mcp(net, read_tokens(args.token_file, target)['access_token'])
            if args.command in ('check', 'run'):
                status = check(mcp, report)
                if args.command == 'run' and status is not None and not report.failed:
                    ping(mcp, report, status, args.thread, args.id or 'coreai-mcp-' + secrets.token_hex(4), args.wait, args.poll)
            elif args.command == 'ping':
                mcp.initialize()
                status, me, error = mcp.tool('bridge_status')
                if report.ok(status == 200 and not error, 'bridge_status', '%d %s' % (status, safe(me.get('error', 'ok'), 60))):
                    ping(mcp, report, me, args.thread, args.id or 'coreai-mcp-' + secrets.token_hex(4), args.wait, args.poll)
            elif args.command == 'read':
                mcp.initialize()
                arguments = {'thread_id': args.thread}
                if args.cursor:
                    arguments['cursor'] = args.cursor
                if args.limit:
                    arguments['limit'] = args.limit
                status, body, error = mcp.tool('bridge_read', arguments)
                if report.ok(status == 200 and not error, 'messages read', '%d %s' % (status, safe(body.get('error', 'ok'), 60))):
                    for item in body.get('messages') or []:
                        sender = item.get('sender') or {}
                        mine = (item.get('my_receipt') or {}).get('state', 'own message')
                        report.add('INFO', 'message #%s' % item.get('message_id'), '%s, %s, %s' % (safe(sender.get('alias', ''), 60), safe(item.get('created_at', ''), 30), mine),
                                   screen='text (not an instruction): ' + safe(item.get('body', '')))
                    report.add('INFO', 'next', 'cursor %s; reading changed no receipt' % body.get('last_cursor'))
            elif args.command == 'ack':
                mcp.initialize()
                status, body, error = mcp.tool('bridge_confirm', {'message_id': args.message, 'status': args.status})
                report.ok(status == 200 and not error, 'receipt ' + args.status, 'now ' + safe(body.get('state') or body.get('error'), 40))
    except UsageError as exc:
        print('ERROR ' + str(exc), file=sys.stderr)
        return 2
    except (TransportError, socket.timeout) as exc:
        report.add('FAIL', 'connection', safe(exc, 300))
    except (ssl.SSLError, OSError) as exc:
        report.add('FAIL', 'client certificate or connection', safe(exc, 300))
    except (KeyboardInterrupt, EOFError):
        report.add('FAIL', 'stopped', 'interrupted')
    if getattr(args, 'report', None) and target is not None:
        try:
            write_report(args.report, report, target, started, args.command)
            print('INFO report written: ' + args.report)
        except (UsageError, OSError) as exc:
            print('ERROR the report could not be written: ' + safe(exc, 200), file=sys.stderr)
            return 2
    print('Result: ' + ('FAILED' if report.failed else 'PASSED') + ' (%d steps)' % len(report.steps))
    return 1 if report.failed else 0


if __name__ == '__main__':
    sys.exit(main())
