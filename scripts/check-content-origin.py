#!/usr/bin/env python3
"""Inspect an explicitly selected local file; never uploads it or reads a signing key."""
import json
from pathlib import Path
import subprocess
import sys

if len(sys.argv) != 2:
    raise SystemExit('Usage: python scripts/check-content-origin.py FILE')
source=Path(sys.argv[1]).resolve()
request={'action':'verify','input':str(source),'suffix':source.suffix.lower()}
result=subprocess.run([sys.executable,'-I',str(Path(__file__).resolve().parents[1]/'tools/content-origin.py')],
                      input=json.dumps(request).encode(),capture_output=True,timeout=25)
sys.stdout.buffer.write(result.stdout)
raise SystemExit(result.returncode)
