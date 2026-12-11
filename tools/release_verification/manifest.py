"""Strict manifests and read-only no-follow source access; runtime/user stores are excluded."""
import hashlib
import json
import os
from pathlib import Path
import re
import stat
from .crypto import VerificationError

PRODUCT = 'CoreAI: TCI Interface'
PROFILE = 'coreai.install-source.v1'
INSTALL_EXCLUDES = ('.github/', 'releases/')
RELEASE_DOMAIN = b'CoreAI release manifest v1\x00'
EXCEPTION_DOMAIN = b'CoreAI release exception v1\x00'
PRIVATE_PREFIXES = ('var/', 'logs/', 'uploads/', 'assets/chat_media/', 'assets/profile_photos/', '.git/')


def duplicate_free(pairs):
    result = {}
    for key, value in pairs:
        if key in result:
            raise VerificationError('duplicate_json_key')
        result[key] = value
    return result


def load_json(path):
    with open(path, 'rb') as handle:
        raw = handle.read(16*1024*1024+1)
    if len(raw) > 16*1024*1024:
        raise VerificationError('manifest_too_large')
    try:
        return json.loads(raw, object_pairs_hook=duplicate_free,
                          parse_constant=lambda _: (_ for _ in ()).throw(VerificationError('invalid_json')))
    except (ValueError, UnicodeError, RecursionError):
        raise VerificationError('invalid_json') from None


def canonical(value):
    try:
        return json.dumps(value, sort_keys=True, ensure_ascii=False, separators=(',', ':'), allow_nan=False).encode('utf-8')
    except (UnicodeError, ValueError, TypeError, RecursionError):
        raise VerificationError('invalid_json') from None


def source_path(path):
    if not isinstance(path, str) or not path or '\\' in path or any(ord(c) < 32 or ord(c) == 127 for c in path):
        raise VerificationError('unsafe_source_path')
    if any(p in ('', '.', '..') for p in path.split('/')) or path.startswith(PRIVATE_PREFIXES+INSTALL_EXCLUDES) or path in ('api/config.local.php', '.git', '.env'):
        raise VerificationError('unsafe_source_path')
    return path


def source_descriptor(root, path):
    parts = source_path(path).split('/')
    directory = os.open(Path(root).resolve(), os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW)
    try:
        for part in parts[:-1]:
            child = os.open(part, os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW, dir_fd=directory)
            os.close(directory)
            directory = child
        fd = os.open(parts[-1], os.O_RDONLY | os.O_NOFOLLOW | os.O_NONBLOCK, dir_fd=directory)
        info = os.fstat(fd)
        if not stat.S_ISREG(info.st_mode) or info.st_nlink != 1:
            os.close(fd)
            raise VerificationError('unsafe_source_path')
        return fd
    finally:
        os.close(directory)


def inspect_file(root, path, markers=()):
    """Stream hashes and marker matches, retaining only enough overlap for boundary matches."""
    fd = source_descriptor(root, path)
    digest = hashlib.sha256()
    tokens = [m.encode('utf-8') for m in markers]
    seen = [False]*len(tokens)
    overlap = max((len(t) for t in tokens), default=1)-1
    tail = b''
    try:
        while True:
            chunk = os.read(fd, 1024*1024)
            if not chunk:
                break
            digest.update(chunk)
            search = tail + chunk
            seen = [previous or token in search for previous, token in zip(seen, tokens)]
            tail = search[-overlap:] if overlap else b''
    finally:
        os.close(fd)
    return digest.hexdigest(), [m for m, found in zip(markers, seen) if not found]


def validate_release(data):
    if not isinstance(data, dict) or set(data) != {'schema', 'product', 'profile', 'version', 'commit', 'files', 'protected'}:
        raise VerificationError('invalid_manifest')
    if data['schema'] != 'coreai.release.v1' or data['product'] != PRODUCT or data['profile'] != PROFILE:
        raise VerificationError('invalid_manifest')
    if not isinstance(data['version'], str) or not re.fullmatch(r'\d{1,3}\.[0-9]\.\d{1,2}', data['version']):
        raise VerificationError('invalid_manifest')
    if not isinstance(data['commit'], str) or not re.fullmatch(r'[a-f0-9]{40}', data['commit']):
        raise VerificationError('invalid_manifest')
    if not isinstance(data['files'], dict) or not data['files'] or not isinstance(data['protected'], dict) or not data['protected']:
        raise VerificationError('invalid_manifest')
    for path, digest in data['files'].items():
        source_path(path)
        if not isinstance(digest, str) or not re.fullmatch(r'[a-f0-9]{64}', digest):
            raise VerificationError('invalid_manifest')
    for path, rule in data['protected'].items():
        if path not in data['files'] or not isinstance(rule, dict) or set(rule) != {'mode', 'markers'} or rule['mode'] not in ('exact', 'markers'):
            raise VerificationError('invalid_manifest')
        if not isinstance(rule['markers'], list) or not rule['markers'] or any(not isinstance(m, str) or not m or len(m)>4096 for m in rule['markers']):
            raise VerificationError('invalid_manifest')
    return data


def build(root, version, commit, paths, protected):
    files = {path: inspect_file(root, path)[0] for path in sorted(set(paths))}
    payload = validate_release({'schema': 'coreai.release.v1', 'product': PRODUCT, 'profile':PROFILE, 'version': version,
                               'commit': commit, 'files': files, 'protected': protected})
    for path, rule in protected.items():
        if inspect_file(root, path, rule['markers'])[1]:
            raise VerificationError('protected_marker_missing_at_signing')
    return payload
