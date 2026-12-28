# SNAPSMACK_EOF_HEADER
#     # ===== SNAPSMACK EOF =====
# Last non-empty line must be the canonical SNAPSMACK EOF marker.
"""Sign a release-key rotation notice with the ROOT key, on the offline laptop.

SS-1524. Installs trust a new release key only from key-rotation.json signed
by the root key compiled into core/updater.php (SNAPSMACK_ROOT_PUBKEY). This
writes key-rotation.json and key-rotation.sig onto the carry stick, in exactly
the bytes SMACK CENTRAL's Key Rotation panel and the installed updater check.
The root key is read from a read-only USB stick and written nowhere. No key is
generated here, and nothing is uploaded.
"""
from __future__ import annotations

import argparse
import json
import re
import sys
from datetime import datetime, timezone
from pathlib import Path

from nacl.signing import SigningKey, VerifyKey

from ptp_offline import read_hex, usb_mount

# The fleet's root trust anchor, as compiled into core/updater.php.
FLEET_ROOT_PUBKEY = "3287b9b29257da6a307fc85b949c9dc52bc99c08a66db21e6fcbaab0fb324652"
_HEX64 = re.compile(r"[0-9a-f]{64}")


def rotation_bytes(new_pubkey: str, old_pubkey: str, issued_at: str, reason: str) -> bytes:
    """The notice exactly as PHP's json_encode(..., JSON_UNESCAPED_SLASHES) writes it."""
    return json.dumps(
        {"new_pubkey": new_pubkey, "old_pubkey": old_pubkey, "issued_at": issued_at, "reason": reason},
        separators=(",", ":"), ensure_ascii=True,
    ).encode("ascii")


def sign_rotation(root_secret: bytes, root_pubkey: str, new_pubkey: str, old_pubkey: str,
                  reason: str, issued_at: str | None = None) -> tuple[bytes, str]:
    """Return (key-rotation.json bytes, signature hex). Refuses anything Central would refuse."""
    new_pubkey, old_pubkey, root_pubkey = new_pubkey.lower(), old_pubkey.lower(), root_pubkey.lower()
    if not (_HEX64.fullmatch(new_pubkey) and _HEX64.fullmatch(old_pubkey) and _HEX64.fullmatch(root_pubkey)):
        raise ValueError("Every public key must be 64 hex characters.")
    if new_pubkey == old_pubkey:
        raise ValueError("The new and old release keys must be different.")
    if len(reason) > 240 or any(not (" " <= ch <= "~") for ch in reason):
        raise ValueError("The reason must be plain typed characters, 240 or fewer.")
    signer = SigningKey(root_secret[:32])
    if bytes(signer.verify_key).hex() != root_pubkey:
        raise ValueError("The root key stick does not match the expected root public key.")
    issued_at = issued_at or datetime.now(timezone.utc).strftime("%Y-%m-%dT%H:%M:%SZ")
    if not re.fullmatch(r"\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z", issued_at):
        raise ValueError("issued_at must look like 2026-12-28T09:00:00Z.")
    blob = rotation_bytes(new_pubkey, old_pubkey, issued_at, reason)
    signature = signer.sign(blob).signature
    VerifyKey(bytes.fromhex(root_pubkey)).verify(blob, signature)
    return blob, signature.hex()


def main(argv: list[str] | None = None) -> int:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--key-dir", type=Path, required=True, help="Folder on the read-only ROOT key stick")
    parser.add_argument("--output", type=Path, required=True, help="Existing folder on the carry stick")
    parser.add_argument("--new-public-key", required=True, help="The new release public key, 64 hex")
    parser.add_argument("--old-public-key", required=True, help="The release public key installs trust now, 64 hex")
    parser.add_argument("--reason", default="", help="Optional, plain text, 240 characters or fewer")
    parser.add_argument("--root-public-key", default=FLEET_ROOT_PUBKEY,
                        help="Expected root public key (defaults to the fleet's)")
    args = parser.parse_args(argv)
    if sys.platform != "linux":
        parser.exit(2, "This launcher requires Linux.\n")
    try:
        key_dir = args.key_dir.resolve(strict=True)
        output = args.output.resolve(strict=True)
        carry, carry_flags = usb_mount(output)
        key_disk, key_flags = usb_mount(key_dir)
        if key_disk == carry or "rw" not in carry_flags or "ro" not in key_flags:
            raise ValueError("Use one writable carry stick and a separate read-only root key stick.")
        for name in ("key-rotation.json", "key-rotation.sig"):
            if (output / name).exists():
                raise ValueError(f"{name} already exists on the carry stick. Move it away first.")
        secret = read_hex(key_dir / "root-ed25519.hex", (32, 64))
        blob, signature = sign_rotation(secret, args.root_public_key, args.new_public_key,
                                        args.old_public_key, args.reason)
        (output / "key-rotation.json").write_bytes(blob)
        (output / "key-rotation.sig").write_text(signature, encoding="ascii")
    except (ValueError, OSError) as error:
        parser.exit(2, f"Rotation notice stopped: {error}\n")
    print(f"Signed rotation notice written to {output}: key-rotation.json and key-rotation.sig")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
# ===== SNAPSMACK EOF =====
