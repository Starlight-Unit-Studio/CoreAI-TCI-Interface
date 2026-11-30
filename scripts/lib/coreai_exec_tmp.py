"""CoreAI 0.8.37: a temporary folder in which a self-test may run its stand-in programs.

A hardened host mounts /tmp with noexec; a test that wrote a stand-in sd-cli or used a /tmp folder
as the sandbox's /work then failed with "Permission denied" although CoreAI itself works. The first
candidate where a small probe program really runs is used: TMPDIR, the system temp folder, /tmp,
/var/tmp, /dev/shm, then the project's own var/cache. Without any, None (the default applies).
"""
import os
import shutil
import subprocess
import tempfile


def exec_tmp_base(root=None):
    candidates = [os.environ.get('TMPDIR'), tempfile.gettempdir(), '/tmp', '/var/tmp', '/dev/shm']
    if root:
        candidates.append(os.path.join(str(root), 'var', 'cache'))
    seen = set()
    for base in candidates:
        if not base or base in seen or not os.path.isdir(base) or not os.access(base, os.W_OK):
            continue
        seen.add(base)
        try:
            probe_dir = tempfile.mkdtemp(prefix='.coreai-exec-probe-', dir=base)
        except OSError:
            continue
        try:
            probe = os.path.join(probe_dir, 'probe')
            with open(probe, 'w', encoding='utf-8') as handle:
                handle.write('#!/bin/sh\nexit 0\n')
            os.chmod(probe, 0o700)
            if subprocess.run([probe], stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL, timeout=10).returncode == 0:
                return base
        except (OSError, subprocess.SubprocessError):
            pass
        finally:
            shutil.rmtree(probe_dir, ignore_errors=True)
    return None
