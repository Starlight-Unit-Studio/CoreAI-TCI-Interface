#!/usr/bin/env python3
"""CoreAI 0.9.62: a TLS front for the team bridge's acceptance test only (scripts/team-bridge-acceptance-selftest.php).

    python3 -I scripts/lib/team-bridge-tls-front.py --cert server.pem --key server.key --upstream 8123

It stands where the HTTPS proxy stands in front of nginx on a real installation: it takes TLS connections on
127.0.0.1 (a free port, printed as the first line "port N") and passes the bytes both ways, unchanged, to
PHP's own web server on 127.0.0.1:<upstream>. It listens on this machine only, connects to nothing but this
machine, reads no request and runs until it is stopped. Standard library only; never for a real
installation.
"""
from __future__ import annotations

import argparse
import select
import socket
import ssl
import sys
import threading


def serve(conn: socket.socket, context: ssl.SSLContext, upstream: int) -> None:
    """One connection: TLS in front, plain bytes to PHP's web server behind. One loop reads and writes both
    sides, so the TLS connection is never used from two threads at once."""
    conn.settimeout(60)
    try:
        tls = context.wrap_socket(conn, server_side=True)
    except (ssl.SSLError, OSError):
        conn.close()
        return
    try:
        back = socket.create_connection(('127.0.0.1', upstream), timeout=60)
    except OSError:
        tls.close()
        return
    try:
        while True:
            # Bytes TLS has already decrypted are read first; select would not see them.
            ready = [tls] if tls.pending() else select.select([tls, back], [], [], 60)[0]
            if not ready:
                break
            for source in ready:
                target = back if source is tls else tls
                try:
                    data = source.recv(65536)
                except ssl.SSLWantReadError:
                    continue
                if not data:
                    return
                target.sendall(data)
    except (OSError, ssl.SSLError):
        pass
    finally:
        for sock in (back, tls):
            try:
                sock.close()
            except OSError:
                pass


def main() -> int:
    p = argparse.ArgumentParser(description='TLS front for the team bridge acceptance test (this machine only).')
    p.add_argument('--cert', required=True)
    p.add_argument('--key', required=True)
    p.add_argument('--upstream', type=int, required=True)
    args = p.parse_args()
    if not 1 <= args.upstream <= 65535:
        print('ERROR --upstream: a port', file=sys.stderr)
        return 2
    context = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
    context.minimum_version = ssl.TLSVersion.TLSv1_2
    context.load_cert_chain(args.cert, args.key)
    listener = socket.socket(socket.AF_INET, socket.SOCK_STREAM)
    listener.setsockopt(socket.SOL_SOCKET, socket.SO_REUSEADDR, 1)
    listener.bind(('127.0.0.1', 0))
    listener.listen(32)
    print('port %d' % listener.getsockname()[1], flush=True)
    while True:
        conn, _ = listener.accept()
        threading.Thread(target=serve, args=(conn, context, args.upstream), daemon=True).start()


if __name__ == '__main__':
    sys.exit(main())
