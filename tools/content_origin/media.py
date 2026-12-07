"""Standards-based C2PA media signing and offline verification, using the CAI SDK."""
from __future__ import annotations

import io
import json
import os
from urllib.parse import urlsplit
import c2pa
from cryptography.hazmat.primitives import serialization

FORMATS = {'.png':'image/png', '.jpg':'image/jpeg', '.jpeg':'image/jpeg', '.webp':'image/webp', '.gif':'image/gif',
           '.wav':'audio/wav', '.mp3':'audio/mpeg', '.mp4':'video/mp4', '.webm':None,
           '.pdf':'application/pdf', '.flac':'audio/flac', '.svg':'image/svg+xml'}
SOURCE_TYPES = {'generated':'trainedAlgorithmicMedia', 'modified':'compositeWithTrainedAlgorithmicMedia',
                'mixed':'compositeWithTrainedAlgorithmicMedia', 'tool_assisted':'algorithmicMedia'}


def timestamp_url():
    value = os.environ.get('COREUI_ORIGIN_TIMESTAMP_URL','')
    if not value:
        return None
    parsed = urlsplit(value)
    if parsed.scheme != 'https' or not parsed.hostname or parsed.username or parsed.password:
        raise ValueError('origin_timestamp_configuration')
    return value.encode('ascii')


def context(signing=False):
    tsa = timestamp_url() if signing else None
    return c2pa.Context.from_dict({
        'verify': {'remote_manifest_fetch':False, 'ocsp_fetch':False},
        'core': {'allowed_network_hosts':[urlsplit(tsa.decode()).hostname] if tsa else []},
        'builder': {'thumbnail':{'enabled':False}}})


def sign_media(data: bytes, mime: str, kind: str, version: str, credentials, ingredients=()) -> bytes:
    key, cert, cert_pem = credentials
    # This is a new exported asset even when its pixels derive from an edited reference.
    action = {'action':'c2pa.created'}
    if kind in SOURCE_TYPES:
        action['digitalSourceType'] = 'http://cv.iptc.org/newscodes/digitalsourcetype/' + SOURCE_TYPES[kind]
    actions = [action] + ([{'action':'c2pa.edited'}] if kind == 'modified' else [])
    manifest = {'claim_generator':'CoreAI/' + version, 'title':'CoreAI output',
                'assertions':[{'label':'c2pa.actions','data':{'actions':actions}},
                              {'label':'org.starlightunit.coreai.origin',
                               'data':{'schema':1,'product':'CoreAI: TCI Interface','kind':kind,'version':version}}]}
    info = c2pa.C2paSignerInfo(c2pa.C2paSigningAlg.ES256, cert_pem,
        key.private_bytes(serialization.Encoding.PEM, serialization.PrivateFormat.PKCS8,
                          serialization.NoEncryption()), timestamp_url())
    out = io.BytesIO()
    with context(signing=True) as ctx, c2pa.Signer.from_info(info) as signer, c2pa.Builder(json.dumps(manifest), ctx) as builder:
        # Preserve source credentials explicitly: Builder.sign alone replaces the active store.
        sources = list(ingredients)
        prior = verify_media(data, mime)
        if prior['marked']:
            if not prior['valid']:
                raise ValueError('origin_input_credentials_invalid')
            sources.append((data, mime))
        for index, (source, source_mime) in enumerate(sources):
            builder.add_ingredient({'title':'Source asset ' + str(index+1),
                'relationship':'parentOf' if index == 0 and kind != 'generated' else 'componentOf'},
                source_mime, io.BytesIO(source))
        builder.sign(signer, mime, io.BytesIO(data), out)
    result = out.getvalue()
    if not verify_media(result, mime)['valid']:
        raise ValueError('origin_signing_verification_failed')
    return result


def verify_media(data: bytes, mime: str) -> dict:
    try:
        with context() as ctx, c2pa.Reader(mime, io.BytesIO(data), context=ctx) as reader:
            report = json.loads(reader.json())
    except c2pa.C2paError:
        return {'marked':False, 'valid':False, 'method':'C2PA', 'status':'absent_or_unreadable'}
    active = report.get('manifests', {}).get(report.get('active_manifest'), {})
    origin = next((a.get('data', {}) for a in active.get('assertions', [])
                   if a.get('label') == 'org.starlightunit.coreai.origin'), {})
    statuses = [s.get('code','') for s in report.get('validation_status', [])]
    valid = report.get('validation_state') in ('Valid','Trusted')
    return {'marked':True, 'valid':valid, 'method':'C2PA',
            'status':'verified' if valid else 'invalid', 'kind':origin.get('kind','unknown'),
            'publisher_trust':'unverified' if 'signingCredential.untrusted' in statuses else 'sdk_trust_store',
            'codes':statuses[:20]}
