"""Portable signed receipts for formats without C2PA support; never invisible Unicode."""
from __future__ import annotations

import base64
import hashlib
import json
import re
from cryptography import x509
from cryptography.hazmat.primitives import hashes, serialization
from cryptography.hazmat.primitives.asymmetric import ec
from .identity import fingerprint

MARKER = re.compile(rb'\n<!-- CoreAI-Origin-v1:([A-Za-z0-9+/=]+) -->\n\Z')


def canonical(value) -> bytes:
    return json.dumps(value, sort_keys=True, separators=(',', ':'), ensure_ascii=True).encode('ascii')


def make_receipt(data: bytes, kind: str, version: str, credentials) -> dict:
    key, cert, cert_pem = credentials
    claim = {'schema':'coreai-content-origin/1', 'sha256':hashlib.sha256(data).hexdigest(),
             'kind':kind, 'product':'CoreAI: TCI Interface', 'version':version,
             'signer_sha256':fingerprint(cert)}
    return {'claim':claim, 'algorithm':'ES256-DER',
            'certificate':base64.b64encode(cert.public_bytes(serialization.Encoding.DER)).decode('ascii'),
            'signature':base64.b64encode(key.sign(canonical(claim), ec.ECDSA(hashes.SHA256()))).decode('ascii')}


def verify_receipt(data: bytes, receipt: dict) -> dict:
    try:
        claim = receipt['claim']
        if claim['schema'] != 'coreai-content-origin/1' or receipt['algorithm'] != 'ES256-DER':
            raise ValueError('schema')
        cert = x509.load_der_x509_certificate(base64.b64decode(receipt['certificate'], validate=True))
        if not isinstance(cert.public_key(), ec.EllipticCurvePublicKey) or cert.public_key().curve.name != 'secp256r1':
            raise ValueError('key')
        cert.public_key().verify(base64.b64decode(receipt['signature'], validate=True), canonical(claim), ec.ECDSA(hashes.SHA256()))
        valid = claim['sha256'] == hashlib.sha256(data).hexdigest() and claim['signer_sha256'] == fingerprint(cert)
        return {'marked':True,'valid':valid,'status':'verified' if valid else 'invalid',
                'method':'CoreAI signed receipt','kind':claim.get('kind','unknown'),
                'publisher_trust':'unverified','signer_sha256':fingerprint(cert)}
    except Exception:
        return {'marked':True,'valid':False,'status':'invalid','method':'CoreAI signed receipt'}


def mark_markdown(data: bytes, kind: str, version: str, credentials) -> bytes:
    # Export endpoints supply the exact final Markdown. Existing credentials are not silently erased.
    if MARKER.search(data):
        raise ValueError('origin_already_marked')
    data.decode('utf-8', 'strict')
    encoded = base64.b64encode(canonical(make_receipt(data, kind, version, credentials)))
    return data + b'\n<!-- CoreAI-Origin-v1:' + encoded + b' -->\n'


def verify_markdown(data: bytes) -> dict:
    match = MARKER.search(data)
    if not match:
        return {'marked':False,'valid':False,'status':'not_found','method':'CoreAI signed receipt'}
    try:
        receipt = json.loads(base64.b64decode(match[1], validate=True))
    except Exception:
        return {'marked':True,'valid':False,'status':'invalid','method':'CoreAI signed receipt'}
    return verify_receipt(data[:match.start()], receipt)
