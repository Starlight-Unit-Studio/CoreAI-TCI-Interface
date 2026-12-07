"""Finalise eligible stopped-sandbox artifacts, before their durable hash is recorded."""
from __future__ import annotations

import hashlib
import json
import os
from pathlib import Path
import subprocess
import tempfile

SUFFIXES = {'.png','.jpg','.jpeg','.webp','.wav','.mp3','.mp4','.pdf','.flac','.svg','.md','.docx'}


def finalizer(root: Path, inputs):
    originals = {f.get('sha256') for f in inputs if isinstance(f,dict)}
    version = (root / 'VERSION').read_text().strip()
    directory = Path(os.environ.get('COREUI_ORIGIN_IDENTITY_DIR', str(root / 'var/content-origin')))

    def finish(name: str, data: bytes) -> bytes:
        suffix = Path(name).suffix.lower()
        if suffix not in SUFFIXES or hashlib.sha256(data).hexdigest() in originals:
            return data
        # Source/configuration files and unchanged uploaded originals are not relabelled.
        # This asserts AI-tool involvement, not that every pixel/word was model-generated.
        try:
            with tempfile.TemporaryDirectory(prefix='coreai-origin-') as work:
                source, dest = Path(work)/'input', Path(work)/'output'
                source.write_bytes(data)
                source.chmod(0o600)
                request = {'action':'sign','input':str(source),'output':str(dest),'suffix':suffix,
                           'kind':'tool_assisted','version':version,'identity_dir':str(directory)}
                python = os.environ.get('COREUI_ORIGIN_PYTHON', str(root/'var/origin-venv/bin/python'))
                result = subprocess.run([python,'-I',str(root/'tools/content-origin.py')],
                    input=json.dumps(request).encode(),capture_output=True,timeout=25,check=True)
                info = json.loads(result.stdout)
                if not info.get('ok') or dest.stat().st_size > 25*1024*1024:
                    raise ValueError('origin_marking_failed')
                final = dest.read_bytes()
                if hashlib.sha256(final).hexdigest() != info['sha256']:
                    raise ValueError('origin_marking_failed')
                return final
        except Exception as exc:
            raise ValueError('origin_marking_failed') from exc

    return finish
