#!/usr/bin/env python3
"""Offline signing/inspection bridge. Request on stdin; bounded result on stdout."""
from __future__ import annotations

import hashlib
import json
import os
from pathlib import Path
import re
import stat
import sys

# -I deliberately ignores PYTHONPATH and the working directory.
sys.path.insert(0, str(Path(__file__).resolve().parent))
from content_origin.identity import identity
from content_origin.media import FORMATS, sign_media, verify_media
from content_origin.receipts import mark_markdown, verify_markdown
from content_origin.documents import mark_docx, verify_docx

MAX_BYTES = 25 * 1024 * 1024
KINDS = ('generated','modified','mixed','tool_assisted')


def read_input(path: Path) -> bytes:
    fd = os.open(path, os.O_RDONLY | os.O_NOFOLLOW | os.O_CLOEXEC)
    try:
        info = os.fstat(fd)
        if not stat.S_ISREG(info.st_mode) or info.st_nlink != 1 or not 0 < info.st_size <= MAX_BYTES:
            raise ValueError('origin_input_invalid')
        with os.fdopen(fd, 'rb', closefd=False) as stream:
            data = stream.read(MAX_BYTES + 1)
        if len(data) != info.st_size:
            raise ValueError('origin_input_changed')
        return data
    finally:
        os.close(fd)


def main(request):
    path = Path(request['input'])
    data = read_input(path)
    suffix = request.get('suffix', path.suffix).lower()
    action = request.get('action')
    if action == 'verify':
        if suffix in ('.md','.txt'):
            result = verify_markdown(data)
        elif suffix == '.docx':
            result = verify_docx(data)
        else:
            result = verify_media(data, FORMATS.get(suffix) or 'application/octet-stream')
        return dict(result, sha256=hashlib.sha256(data).hexdigest())
    kind, version = request.get('kind'), request.get('version')
    if action != 'sign' or kind not in KINDS or not isinstance(version,str) or not re.fullmatch(r'\d{1,3}\.\d\.\d{1,2}',version):
        raise ValueError('origin_request_invalid')
    credentials = identity(Path(request['identity_dir']))
    ingredients = request.get('ingredients', [])
    if not isinstance(ingredients, list) or len(ingredients) > 10:
        raise ValueError('origin_ingredient_limits')
    sources = []
    total = 0
    for item in ingredients:
        source = read_input(Path(item['input']))
        source_mime = FORMATS.get(item['suffix'])
        total += len(source)
        if not source_mime or total > 80*1024*1024:
            raise ValueError('origin_ingredient_limits')
        sources.append((source, source_mime))
    if suffix == '.md':
        output = mark_markdown(data, kind, version, credentials)
    elif suffix == '.docx':
        output = mark_docx(data, kind, version, credentials)
    elif FORMATS.get(suffix):
        output = sign_media(data, FORMATS[suffix], kind, version, credentials, sources)
    else:
        raise ValueError('origin_format_unsupported')
    if len(output) > MAX_BYTES:
        raise ValueError('origin_output_size')
    fd = os.open(request['output'], os.O_WRONLY | os.O_CREAT | os.O_EXCL | os.O_NOFOLLOW, 0o600)
    with os.fdopen(fd,'wb') as stream:
        stream.write(output)
    return {'ok':True,'bytes':len(output),'sha256':hashlib.sha256(output).hexdigest()}


if __name__ == '__main__':
    try:
        import resource
        resource.setrlimit(resource.RLIMIT_CPU, (15, 15))
        resource.setrlimit(resource.RLIMIT_AS, (1024*1024*1024, 1024*1024*1024))
        raw = sys.stdin.buffer.read(16385)
        if len(raw) > 16384:
            raise ValueError('origin_request_size')
        print(json.dumps(main(json.loads(raw))))
    except Exception:
        # Never echo asset names, certificate contents, model data or parser exceptions.
        print(json.dumps({'ok':False,'error':'content_origin_failed'}))
        sys.exit(1)
