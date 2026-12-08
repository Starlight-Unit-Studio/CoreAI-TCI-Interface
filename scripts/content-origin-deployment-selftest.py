#!/usr/bin/env python3
"""Exercise the resolved Compose mounts in the built PHP image, without models/DB."""
from __future__ import annotations

import json
import os
from pathlib import Path
import shutil
import subprocess
import sys
import tempfile

ROOT = Path(__file__).resolve().parents[1]
TARGET = '/var/www/coreui/var/content-origin'


def run(command, **kwargs):
    return subprocess.run(command, text=True, capture_output=True, timeout=60, **kwargs)


def require(condition, reason):
    if not condition:
        raise AssertionError(reason)


def main():
    image = sys.argv[1] if len(sys.argv) > 1 else 'coreai-origin-php-test'
    with tempfile.TemporaryDirectory(prefix='coreai-origin-deployment-') as name:
        work = Path(name)
        env_file = work/'compose.env'
        env_file.write_text('COREUI_DB_NAME=fixture\nCOREUI_DB_USER=fixture\nCOREUI_DB_PASS=fixture\n'
                            'COREUI_DB_ROOT_PASS=fixture\nCOREUI_HTTP_PORT=19080\nCOREUI_PHP_PORT=19000\n'
                            'COREUI_DB_PORT=19306\nCOREUI_SEARXNG_PORT=19889\n')
        resolved = run(['docker', 'compose', '--env-file', str(env_file), '--file', str(ROOT/'compose.yaml'),
                        'config', '--format', 'json'], cwd=ROOT)
        require(resolved.returncode == 0, 'Compose configuration could not be resolved: '+resolved.stderr)
        volumes = json.loads(resolved.stdout)['services']['php']['volumes']
        code = next(v for v in volumes if v['target'] == '/var/www/coreui')
        require(code.get('read_only') is True, 'PHP source tree must remain read-only')
        identity = next((v for v in volumes if v['target'] == TARGET), None)
        require(identity is not None, 'PHP installation identity needs a dedicated persistent bind mount')
        require(identity['type'] == 'bind' and identity['source'] == str(ROOT/'var/content-origin'),
                'PHP must use the installation identity, not a temporary or container-local key')
        require(not identity.get('read_only', False), 'PHP installation identity mount must be writable')
        # Copy only production bridge files, never a developer's local config or identity.
        source = work/'source'
        for path in ('VERSION', 'api/config.php', 'api/content_origin.php', 'tools/content-origin.py',
                     'scripts/content-origin-runtime-check.php'):
            target = source/path
            target.parent.mkdir(parents=True, exist_ok=True)
            shutil.copyfile(ROOT/path, target)
        shutil.copytree(ROOT/'tools/content_origin', source/'tools/content_origin', ignore=shutil.ignore_patterns('__pycache__'))
        (source/'var/content-origin').mkdir(parents=True)
        directory = work/'identity'
        directory.mkdir()
        prepared = run(['docker', 'run', '--rm', '--volume', f'{directory}:/identity', image,
                        'sh', '-ec', 'chown 33:33 /identity; chmod 0770 /identity'])
        require(prepared.returncode == 0, 'Could not prepare isolated service-account identity directory')
        base = ['docker', 'run', '--rm', '--user', '33:33', '--read-only',
                '--tmpfs', '/tmp:rw,noexec,nosuid,size=64m',
                '--volume', f'{source}:{code["target"]}:ro']

        def probe(read_only=False, mount=True):
            mode = 'ro' if read_only else 'rw'
            binding = ['--volume', f'{directory}:{identity["target"]}:{mode}'] if mount else []
            return run(base + binding + [image,
                              'php', 'scripts/content-origin-runtime-check.php'])

        def state():
            # Only a digest and file metadata leave the container, never the key.
            program = '$p="'+TARGET+'/identity.pem"; echo json_encode(file_exists($p) ? [hash_file("sha256",$p),fileperms($p)&0777,fileowner($p)] : null);'
            result = run(base + ['--volume', f'{directory}:{TARGET}:ro', image, 'php', '-r', program])
            require(result.returncode == 0, 'Could not inspect probe identity metadata')
            return json.loads(result.stdout)

        try:
            # Reproduce the broken deployment, rather than only testing temporary keys.
            missing = probe(mount=False)
            require(missing.returncode != 0 and 'not writable by PHP' in missing.stderr,
                    'A missing dedicated identity mount must fail the runtime gate')
            blocked = probe(read_only=True)
            require(blocked.returncode != 0 and 'not writable by PHP' in blocked.stderr,
                    'A read-only installation identity must fail the runtime gate')
            require(state() is None, 'Failed probe must not replace/create an identity elsewhere')
            first = probe()
            require(first.returncode == 0, 'Signing with Compose mounts failed: '+first.stderr)
            before = state()
            require(before[1:] == [0o600, 33], 'Signing key must be private and owned by PHP')
            second = probe()
            require(second.returncode == 0, 'Repeated signing failed: '+second.stderr)
            require(state() == before, 'Container recreation must retain the exact installation identity')
            blocked_again = probe(read_only=True)
            require(blocked_again.returncode != 0, 'An existing key must not hide a read-only mount')
            require(state() == before, 'Failed probe must preserve the existing identity')
        finally:
            # Restore the host test account's directory so TemporaryDirectory can clean up on failure too.
            cleanup = 'rm -f /identity/identity.pem /identity/.lock; chown '+str(os.getuid())+':'+str(os.getgid())+' /identity; chmod 0700 /identity'
            cleaned = run(['docker', 'run', '--rm', '--volume', f'{directory}:/identity', image, 'sh', '-ec', cleanup])
            require(cleaned.returncode == 0, 'Could not remove isolated signing fixtures')
    print('Content origin deployment: Compose mounts, read-only rejection, UID 33 signing and persistent identity verified.')


if __name__ == '__main__':
    main()
