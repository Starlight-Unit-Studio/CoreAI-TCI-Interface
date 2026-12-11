#!/usr/bin/env python3
"""Explicit Studio-side signing with an existing authorized local key. Creates no keys."""
import argparse
import hashlib
import json
import os
from pathlib import Path
import subprocess
import sys
import time
from release_verification.crypto import VerificationError, sign
from release_verification.verify import validate_exception
from release_verification.manifest import (canonical, load_json, source_path, validate_release, PRODUCT, PROFILE, INSTALL_EXCLUDES, PRIVATE_PREFIXES, RELEASE_DOMAIN, EXCEPTION_DOMAIN)


def git(root, *args):
    command = ['git', '-c', 'core.fsmonitor=false', '-c', 'core.hooksPath=/dev/null', '-C', str(root), *args]
    result = subprocess.run(command, stdin=subprocess.DEVNULL, stdout=subprocess.PIPE, stderr=subprocess.PIPE, timeout=60)
    if result.returncode:
        raise VerificationError('source_git_check_failed')
    return result.stdout


def committed_source(root, rules):
    root = root.resolve()
    git(root, 'diff', '--no-ext-diff', '--no-textconv', '--exit-code', 'HEAD', '--')
    commit = git(root, 'rev-parse', 'HEAD').decode().strip()
    files = {}
    contents = {}
    for record in git(root, 'ls-tree', '-r', '-z', '--full-tree', commit).split(b'\x00'):
        if not record:
            continue
        metadata, raw_path = record.split(b'\t', 1)
        mode, kind, oid = metadata.decode('ascii').split(' ')
        path = raw_path.decode('utf-8')
        if path.startswith(INSTALL_EXCLUDES):
            continue
        if path.startswith(PRIVATE_PREFIXES) and path.endswith('/.gitkeep'):
            continue
        source_path(path)
        if kind != 'blob' or mode not in ('100644', '100755'):
            raise VerificationError('unsupported_source_entry')
        # Hash immutable Git objects, never a working tree that can change during signing.
        blob = git(root, 'cat-file', 'blob', oid)
        files[path] = hashlib.sha256(blob).hexdigest()
        if path in rules or path == 'VERSION':
            contents[path] = blob
    version = contents.get('VERSION', b'').decode('utf-8').strip()
    payload = validate_release({'schema':'coreai.release.v1','product':PRODUCT,'profile':PROFILE,'version':version,
                               'commit':commit,'files':files,'protected':rules})
    for path, rule in rules.items():
        if any(marker.encode('utf-8') not in contents[path] for marker in rule['markers']):
            raise VerificationError('protected_marker_missing_at_signing')
    # Detect tracked changes that happened during hashing too.
    git(root, 'diff', '--no-ext-diff', '--no-textconv', '--exit-code', 'HEAD', '--')
    if git(root, 'rev-parse', 'HEAD').decode().strip() != commit:
        raise VerificationError('source_changed_during_signing')
    return payload


def main(argv=None):
    parser = argparse.ArgumentParser(description=__doc__)
    modes = parser.add_subparsers(dest='mode', required=True)
    release = modes.add_parser('release')
    release.add_argument('--root', type=Path, required=True)
    release.add_argument('--rules', type=Path, required=True)
    exception = modes.add_parser('exception')
    exception.add_argument('--receipt', type=Path, required=True, help='Previously reviewed, exact-release permission metadata')
    for command in (release, exception):
        command.add_argument('--key', type=Path, required=True, help='Existing private Ed25519 PEM key, owned by this user, mode 0600; no provider URI')
        command.add_argument('--output', type=Path, required=True)
    args = parser.parse_args(argv)
    try:
        if args.mode == 'release':
            if args.output.resolve().is_relative_to(args.root.resolve()):
                raise VerificationError('output_must_be_outside_source')
            payload = committed_source(args.root, load_json(args.rules))
            domain = RELEASE_DOMAIN
        else:
            payload = load_json(args.receipt)
            if not isinstance(payload, dict):
                raise VerificationError('invalid_exception')
            validate_exception(payload, payload.get('release_id'), int(time.time()))
            domain = EXCEPTION_DOMAIN
        envelope = {'payload':payload,'signature':sign(canonical(payload),domain,args.key)}
        # Never overwrite an existing signed artifact; historical artifact pairs remain immutable.
        with os.fdopen(os.open(args.output, os.O_WRONLY|os.O_CREAT|os.O_EXCL|os.O_NOFOLLOW, 0o600), 'w', encoding='utf-8') as output:
            json.dump(envelope, output, ensure_ascii=False, sort_keys=True, indent=2)
            output.write('\n')
        print('Signed offline metadata written; trust requires an independently authenticated public anchor.')
        return 0
    except (VerificationError, OSError, ValueError, TypeError, subprocess.TimeoutExpired):
        print('Release signing refused: check clean committed source, protection rules, authorized key custody and a new output path.', file=sys.stderr)
        return 1


if __name__ == '__main__':
    sys.exit(main())
