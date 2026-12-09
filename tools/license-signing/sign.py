#!/usr/bin/env python3
"""sign.py — sign a license document exactly like CPMS canonicalizes it.
Usage: python3 sign.py doc.json [license.key]
Without a second argument the key is read from license.key next to this script
(where gen.py writes it), so the command also works from a different working directory.
Prints: the canonical message, a line with ---, then base64(detached Ed25519 signature).
"""
import base64
import json
import os
import sys

from nacl.signing import SigningKey

doc_file = sys.argv[1] if len(sys.argv) > 1 else "doc.json"
key_file = sys.argv[2] if len(sys.argv) > 2 else os.path.join(
    os.path.dirname(os.path.abspath(__file__)), "license.key"
)

if not os.path.isfile(doc_file):
    sys.exit("missing " + doc_file)
if not os.path.isfile(key_file):
    sys.exit("missing license.key")

with open(doc_file, encoding="utf-8") as fh:
    doc = json.load(fh)
if not isinstance(doc, dict):
    sys.exit("doc.json is not a JSON object")

with open(key_file, encoding="utf-8") as fh:
    raw = base64.b64decode(fh.read().strip())
if len(raw) < 32:
    sys.exit("license.key is too short")
sk = SigningKey(raw[:32])

# Same canonicalization as CPMS: recursively sorted keys, UTF-8 kept as-is.
message = json.dumps(doc, sort_keys=True, separators=(",", ":"), ensure_ascii=False)
if "/" in message:
    sys.stderr.write('REFUSED: the document contains "/" — CPMS would sign it as \\/ and no other tool can reproduce the message\n')
    sys.exit(3)  # same exit code as sign.php (README documents 3)
print(message)
print("---")
print(base64.b64encode(sk.sign(message.encode("utf-8")).signature).decode())
