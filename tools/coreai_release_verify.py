#!/usr/bin/env python3
"""Operator-invoked offline diagnostics. Never called by chats, login, preload or startup."""
import argparse
import json
from pathlib import Path
import sys
from release_verification.crypto import VerificationError
from release_verification.manifest import load_json
from release_verification.verify import inspect, exit_code


def main(argv=None):
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--root', type=Path, required=True)
    parser.add_argument('--manifest', type=Path, required=True)
    parser.add_argument('--trusted-key', type=Path, action='append', default=[], help='Independently authenticated public PEM key; repeat for rotation')
    parser.add_argument('--exception', type=Path, action='append', default=[], help='Signed, exact-release exception receipt; no legal text is printed')
    args = parser.parse_args(argv)
    try:
        receipts = []
        for path in args.exception:
            try:
                receipts.append(load_json(path))
            except (VerificationError, OSError):
                receipts.append(None)
        report = inspect(args.root, load_json(args.manifest), args.trusted_key, receipts)
    except (VerificationError, OSError, ValueError, TypeError):
        report = {'signature': 'unverified', 'snapshot': 'not_checked', 'legal_status': 'not_determined',
                  'review_required': False, 'findings': [{'code':'manifest_unavailable'}]}
    print(json.dumps(report, ensure_ascii=False, sort_keys=True))
    return exit_code(report)


if __name__ == '__main__':
    sys.exit(main())
