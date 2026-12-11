"""Ed25519 through local OpenSSL only; externally selected public keys define trust."""
import base64
import hashlib
import os
from pathlib import Path
import shutil
import stat
import subprocess
import tempfile

# RFC 8410 SubjectPublicKeyInfo: Ed25519 OID, absent parameters, 32 public-key bytes.
ED25519_SPKI = bytes.fromhex('302a300506032b6570032100')


class VerificationError(Exception):
    pass


def openssl(args, descriptors=()):
    executable = shutil.which('openssl')
    if executable is None:
        raise VerificationError('openssl_unavailable')
    environment = dict(os.environ, OPENSSL_CONF='/dev/null')
    try:
        result = subprocess.run([executable, *args], stdin=subprocess.DEVNULL, stdout=subprocess.PIPE,
            stderr=subprocess.PIPE, timeout=15, check=False, pass_fds=descriptors, env=environment)
    except (OSError, subprocess.TimeoutExpired):
        raise VerificationError('crypto_unavailable') from None
    if result.returncode:
        raise VerificationError('signature_unverified')
    return result.stdout


def key_descriptor(path, private=False):
    # Never accept provider URIs, sockets, links or group/world-readable private keys.
    try:
        fd = os.open(path, os.O_RDONLY | os.O_NOFOLLOW | os.O_NONBLOCK)
        info = os.fstat(fd)
        if not stat.S_ISREG(info.st_mode) or info.st_nlink != 1 or info.st_size > 65536:
            raise VerificationError('invalid_key')
        if private and (info.st_mode & 0o077 or info.st_uid != os.getuid()):
            raise VerificationError('private_key_permissions')
        head = os.read(fd, 64)
        os.lseek(fd, 0, os.SEEK_SET)
        marker = b'-----BEGIN PRIVATE KEY-----' if private else b'-----BEGIN PUBLIC KEY-----'
        if not head.startswith(marker):
            raise VerificationError('invalid_key')
        return fd
    except BaseException:
        if 'fd' in locals():
            os.close(fd)
        raise


def public_der(fd, private=False):
    flags = [] if private else ['-pubin']
    der = openssl(['pkey', *flags, '-in', f'/proc/self/fd/{fd}', '-pubout', '-outform', 'DER'], (fd,))
    if len(der) != len(ED25519_SPKI)+32 or not der.startswith(ED25519_SPKI):
        raise VerificationError('invalid_key_algorithm')
    return der


def sign(payload, domain, key_path):
    fd = key_descriptor(key_path, private=True)
    try:
        key_id = hashlib.sha256(public_der(fd, private=True)).hexdigest()
        with tempfile.TemporaryDirectory(prefix='coreai-release-sign-') as tmp:
            message = Path(tmp) / 'payload'
            message.write_bytes(domain + payload)
            os.lseek(fd, 0, os.SEEK_SET)
            signature = openssl(['pkeyutl', '-sign', '-rawin', '-inkey', f'/proc/self/fd/{fd}', '-in', str(message)], (fd,))
        if len(signature) != 64:
            raise VerificationError('invalid_signature')
        return {'algorithm': 'Ed25519', 'key_id': key_id, 'value': base64.b64encode(signature).decode('ascii')}
    finally:
        os.close(fd)


def verify(payload, domain, signature, trusted_keys):
    if not isinstance(signature, dict) or set(signature) != {'algorithm', 'key_id', 'value'} or signature['algorithm'] != 'Ed25519':
        raise VerificationError('signature_unverified')
    try:
        binary = base64.b64decode(signature['value'], validate=True)
    except (ValueError, TypeError):
        raise VerificationError('signature_unverified') from None
    if len(binary) != 64:
        raise VerificationError('signature_unverified')
    # Keys must be supplied outside the signed artifact. There is deliberately no embedded default key.
    for key in trusted_keys:
        fd = key_descriptor(key)
        try:
            der = public_der(fd)
        finally:
            os.close(fd)
        if hashlib.sha256(der).hexdigest() != signature['key_id']:
            continue
        with tempfile.TemporaryDirectory(prefix='coreai-release-verify-') as tmp:
            message, sig, public = (Path(tmp) / name for name in ('payload', 'signature', 'public.der'))
            message.write_bytes(domain + payload)
            sig.write_bytes(binary)
            public.write_bytes(der)
            openssl(['pkeyutl', '-verify', '-rawin', '-pubin', '-keyform', 'DER', '-inkey', str(public),
                     '-in', str(message), '-sigfile', str(sig)])
        return signature['key_id']
    raise VerificationError('signature_unverified')
