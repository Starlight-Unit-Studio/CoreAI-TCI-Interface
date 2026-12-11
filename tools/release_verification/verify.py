"""Separate publisher authenticity, exact snapshot integrity and human-review findings."""
import hashlib
import time
from .crypto import VerificationError, verify
from .manifest import canonical, validate_release, inspect_file, source_path, RELEASE_DOMAIN, EXCEPTION_DOMAIN


def authenticated(envelope, trusted_keys, domain):
    if not isinstance(envelope, dict) or set(envelope) != {'payload', 'signature'}:
        raise VerificationError('signature_unverified')
    verify(canonical(envelope['payload']), domain, envelope['signature'], trusted_keys)
    return envelope['payload']


def validate_exception(data, release_id, now):
    if not isinstance(data, dict) or set(data) != {'schema', 'release_id', 'expires_at', 'reference', 'grants'}:
        raise VerificationError('invalid_exception')
    actual = data['release_id']
    if data['schema'] != 'coreai.release-exception.v1' or not isinstance(actual, str) or len(actual) != 64 or any(c not in '0123456789abcdef' for c in actual) or actual != release_id:
        raise VerificationError('invalid_exception')
    if type(data['expires_at']) is not int or data['expires_at'] <= now:
        raise VerificationError('invalid_exception')
    if not isinstance(data['reference'], str) or not data['reference'] or len(data['reference'])>128 or any(ord(c)<32 for c in data['reference']) or not isinstance(data['grants'], list) or not data['grants']:
        raise VerificationError('invalid_exception')
    grants = set()
    for grant in data['grants']:
        if not isinstance(grant, dict) or set(grant) != {'path', 'finding', 'digest'}:
            raise VerificationError('invalid_exception')
        source_path(grant['path'])
        if grant['finding'] not in ('protected_content_changed', 'protected_marker_missing', 'protected_file_missing'):
            raise VerificationError('invalid_exception')
        digest = grant['digest']
        if digest != 'absent' and (not isinstance(digest, str) or len(digest) != 64 or any(c not in '0123456789abcdef' for c in digest)):
            raise VerificationError('invalid_exception')
        if (grant['finding']=='protected_file_missing') != (digest=='absent'):
            raise VerificationError('invalid_exception')
        grants.add((grant['path'], grant['finding'], digest))
    return grants


def approved_exceptions(receipts, anchors, release_id, now):
    approved = set()
    rejected = 0
    for receipt in receipts:
        try:
            data = authenticated(receipt, anchors, EXCEPTION_DOMAIN)
            approved.update(validate_exception(data, release_id, now))
        except (VerificationError, OSError, TypeError, ValueError):
            rejected += 1
    return approved, rejected


def inspect(root, envelope, anchors, receipts=(), now=None):
    report = {'scope':'signed_declared_source_files','unlisted_files':'not_assessed','signature': 'unverified', 'snapshot': 'not_checked', 'legal_status': 'not_determined',
              'review_required': False, 'findings': [], 'exception_receipts_rejected': 0}
    try:
        payload = authenticated(envelope, anchors, RELEASE_DOMAIN)
        report['signature'] = 'verified'
        data = validate_release(payload)
    except (VerificationError, OSError, ValueError, TypeError) as error:
        report['findings'].append({'code': str(error) if isinstance(error, VerificationError) else 'signature_unverified'})
        return report
    release_id = hashlib.sha256(canonical(data)).hexdigest()
    report.update(release_id=release_id, profile=data['profile'], version=data['version'], commit=data['commit'], snapshot='unchanged')
    approved, rejected = approved_exceptions(receipts, anchors, release_id, int(time.time()) if now is None else now)
    report['exception_receipts_rejected'] = rejected
    for path, expected in sorted(data['files'].items()):
        rule = data['protected'].get(path)
        codes = []
        digest = 'absent'
        try:
            digest, missing = inspect_file(root, path, rule['markers'] if rule else ())
            if digest != expected:
                report['snapshot'] = 'modified'
                codes.append('official_artifact_changed')
                if rule and rule['mode'] == 'exact':
                    codes.append('protected_content_changed')
            if missing:
                codes.append('protected_marker_missing')
        except FileNotFoundError:
            report['snapshot'] = 'modified'
            codes.append('protected_file_missing' if rule else 'source_file_missing')
        except (OSError, VerificationError):
            report['snapshot'] = 'modified'
            codes.append('unsafe_or_unreadable_source')
        for code in codes:
            exception = (path, code, digest) in approved
            report['findings'].append({'code': 'exception_approved' if exception else code, 'path': path, **({'finding': code} if exception else {})})
            if not exception and code in ('protected_content_changed', 'protected_marker_missing', 'protected_file_missing', 'unsafe_or_unreadable_source'):
                report['review_required'] = True
    return report


def exit_code(report):
    if report['signature'] != 'verified' or report['snapshot'] == 'not_checked':
        return 3
    if report['review_required']:
        return 4
    return 2 if report['snapshot'] == 'modified' else 0
