#!/usr/bin/env python3
"""gen.py — throwaway Ed25519 LICENSE keypair (Python 3.11 + PyNaCl).
Usage: python3 gen.py [license.key]
Writes base64(32-byte seed || 32-byte public key) to the file with O_EXCL and mode 0600.
Prints ONLY the public key (base64, 44 chars): put that in LicenseKeys.php.
"""
import base64
import os
import sys

from nacl.signing import SigningKey

# The key lands next to this script (tools/license-signing/), not in the
# directory the shell happens to be in, so the folder .gitignore covers it.
script_dir = os.path.dirname(os.path.abspath(__file__))
target = sys.argv[1] if len(sys.argv) > 1 else os.path.join(script_dir, "license.key")
sk = SigningKey.generate()
blob = base64.b64encode(bytes(sk) + bytes(sk.verify_key)).decode()
try:
    fd = os.open(target, os.O_WRONLY | os.O_CREAT | os.O_EXCL, 0o600)  # refuses an existing file
except FileExistsError:
    sys.exit(f"REFUSED: {target} already exists — delete it yourself if you mean to replace the key")
try:
    os.write(fd, (blob + "\n").encode())
finally:
    os.close(fd)
print(base64.b64encode(bytes(sk.verify_key)).decode())
