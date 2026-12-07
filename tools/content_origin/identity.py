"""Installation signing identity, kept outside every model sandbox and export."""
from __future__ import annotations

import datetime as dt
import fcntl
import os
import stat
from pathlib import Path
from cryptography import x509
from cryptography.hazmat.primitives import hashes, serialization
from cryptography.hazmat.primitives.asymmetric import ec
from cryptography.x509.oid import NameOID, ExtendedKeyUsageOID


def read_private(path: Path) -> bytes:
    flags = os.O_RDONLY | os.O_NOFOLLOW | os.O_CLOEXEC
    fd = os.open(path, flags)
    try:
        info = os.fstat(fd)
        if not stat.S_ISREG(info.st_mode) or info.st_nlink != 1 or info.st_mode & 0o077:
            raise ValueError('origin_identity_permissions')
        with os.fdopen(fd, 'rb', closefd=False) as stream:
            data = stream.read(32769)
        if len(data) > 32768:
            raise ValueError('origin_identity_size')
        return data
    finally:
        os.close(fd)


def identity(directory: Path):
    """Use one persistent per-installation key; never replace an existing identity."""
    configured_key = os.environ.get('COREUI_ORIGIN_KEY_FILE')
    configured_cert = os.environ.get('COREUI_ORIGIN_CERT_FILE')
    if configured_key or configured_cert:
        if not configured_key or not configured_cert:
            raise ValueError('origin_identity_configuration')
        key = serialization.load_pem_private_key(read_private(Path(configured_key)), password=None)
        cert_pem = read_private(Path(configured_cert))
        cert = x509.load_pem_x509_certificate(cert_pem)
        if not isinstance(key, ec.EllipticCurvePrivateKey) or key.curve.name != 'secp256r1' or key.public_key().public_numbers() != cert.public_key().public_numbers():
            raise ValueError('origin_identity_mismatch')
        return key, cert, cert_pem
    directory.mkdir(mode=0o700, parents=True, exist_ok=True)
    info = directory.lstat()
    if not stat.S_ISDIR(info.st_mode) or directory.is_symlink() or info.st_mode & 0o007:
        raise ValueError('origin_identity_directory')
    lock_fd = os.open(directory / '.lock', os.O_RDWR | os.O_CREAT | os.O_NOFOLLOW, 0o600)
    try:
        if os.geteuid() == 0 and info.st_uid == 33:
            os.fchown(lock_fd, 33, info.st_gid)
        fcntl.flock(lock_fd, fcntl.LOCK_EX)
        path = directory / 'identity.pem'
        if not path.exists():
            key = ec.generate_private_key(ec.SECP256R1())
            name = x509.Name([x509.NameAttribute(NameOID.COMMON_NAME, 'CoreAI installation signing key')])
            now = dt.datetime.now(dt.timezone.utc)
            cert = (x509.CertificateBuilder().subject_name(name).issuer_name(name).public_key(key.public_key())
                    .serial_number(x509.random_serial_number()).not_valid_before(now - dt.timedelta(minutes=5))
                    .not_valid_after(now + dt.timedelta(days=3650))
                    .add_extension(x509.BasicConstraints(ca=False, path_length=None), critical=True)
                    .add_extension(x509.KeyUsage(True, True, False, False, False, False, False, False, False), critical=True)
                    .add_extension(x509.ExtendedKeyUsage([ExtendedKeyUsageOID.EMAIL_PROTECTION]), critical=True)
                    .add_extension(x509.SubjectKeyIdentifier.from_public_key(key.public_key()), critical=False)
                    .add_extension(x509.AuthorityKeyIdentifier.from_issuer_public_key(key.public_key()), critical=False)
                    .sign(key, hashes.SHA256()))
            data = key.private_bytes(serialization.Encoding.PEM, serialization.PrivateFormat.PKCS8,
                                     serialization.NoEncryption()) + cert.public_bytes(serialization.Encoding.PEM)
            fd = os.open(path, os.O_WRONLY | os.O_CREAT | os.O_EXCL | os.O_NOFOLLOW, 0o600)
            try:
                with os.fdopen(fd, 'wb', closefd=False) as stream:
                    stream.write(data)
                    stream.flush()
                    os.fsync(stream.fileno())
                # The trusted worker is root; PHP is UID 33. Sandboxes never mount this directory.
                if os.geteuid() == 0 and info.st_uid == 33:
                    os.fchown(fd, 33, info.st_gid)
            finally:
                os.close(fd)
        data = read_private(path)
        key = serialization.load_pem_private_key(data, password=None)
        cert_start = data.index(b'-----BEGIN CERTIFICATE-----')
        cert_pem = data[cert_start:]
        cert = x509.load_pem_x509_certificate(cert_pem)
        if not isinstance(key, ec.EllipticCurvePrivateKey) or key.public_key().public_numbers() != cert.public_key().public_numbers():
            raise ValueError('origin_identity_mismatch')
        return key, cert, cert_pem
    finally:
        os.close(lock_fd)


def fingerprint(cert) -> str:
    return cert.fingerprint(hashes.SHA256()).hex()
