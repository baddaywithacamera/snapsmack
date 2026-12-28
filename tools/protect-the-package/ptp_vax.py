# SNAPSMACK_EOF_HEADER
#     # ===== SNAPSMACK EOF =====
# Last non-empty line must be the canonical SNAPSMACK EOF marker.
"""Sign a VAX payload with the release key, on the offline laptop.

SS-1524. A VAX payload is signed SQL a site under SMACKBACK lockdown applies
through core/smack-vax.php, which checks the signature against the release
key. SMACK CENTRAL's VAX Generator signed it with the key on the server; this
signs it offline instead and writes {pkg}.vax and {pkg}.vax.sig to the carry
stick, byte for byte the shape sc-vax.php's vax_build_payload() writes, for
SMACK CENTRAL's "Upload a signed payload". The release key is read from a
read-only USB stick and written nowhere. Nothing is uploaded.
"""
from __future__ import annotations

import argparse
import re
import secrets
import sys
from datetime import datetime, timezone
from pathlib import Path

from nacl.signing import SigningKey, VerifyKey

from ptp_offline import read_hex, usb_mount

_PKG = re.compile(r"[a-zA-Z0-9_-]{1,64}")


def build_payload(pkg: str, token: str, expires: int, sql: str) -> bytes:
    """Exactly smack-central/sc-vax.php vax_build_payload()."""
    expires_str = str(expires) if expires > 0 else "0"
    return (f"VAX-PKG: {pkg}\nVAX-TOKEN: {token}\nVAX-EXPIRES: {expires_str}\n----\n"
            + sql.rstrip() + "\n").encode("utf-8")


def sign_payload(secret: bytes, public_key: str, pkg: str, sql: str, expires: int = 0,
                 token: str | None = None, now: int | None = None) -> tuple[bytes, str, str]:
    """Return (payload bytes, signature hex, token). Refuses what SMACK CENTRAL refuses."""
    if not _PKG.fullmatch(pkg):
        raise ValueError("Invalid pkg code. Use letters, numbers, hyphens, underscores, max 64 chars.")
    if sql.strip() == "":
        raise ValueError("SQL cannot be empty.")
    if expires and expires <= (now if now is not None else int(datetime.now(timezone.utc).timestamp())):
        raise ValueError("Expiry date is invalid or in the past.")
    signer = SigningKey(secret[:32])
    if not re.fullmatch(r"[0-9a-f]{64}", public_key.lower()) or bytes(signer.verify_key).hex() != public_key.lower():
        raise ValueError("The key stick does not match the expected release public key.")
    token = token or secrets.token_hex(32)
    payload = build_payload(pkg, token, expires, sql.strip())
    signature = signer.sign(payload).signature
    VerifyKey(bytes.fromhex(public_key.lower())).verify(payload, signature)
    return payload, signature.hex(), token


def main(argv: list[str] | None = None) -> int:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--key-dir", type=Path, required=True, help="Folder on the read-only release key stick")
    parser.add_argument("--output", type=Path, required=True, help="Existing folder on the carry stick")
    parser.add_argument("--sql", type=Path, required=True, help="The SQL file, on the carry stick")
    parser.add_argument("--pkg", required=True, help="Package code: letters, numbers, - and _, up to 64")
    parser.add_argument("--public-key", required=True, help="Expected release public key, 64 hex")
    parser.add_argument("--expires", default="", help="Optional expiry, e.g. 2026-12-31T23:59:00Z")
    args = parser.parse_args(argv)
    if sys.platform != "linux":
        parser.exit(2, "This launcher requires Linux.\n")
    try:
        key_dir = args.key_dir.resolve(strict=True)
        output = args.output.resolve(strict=True)
        sql_path = args.sql.resolve(strict=True)
        carry, carry_flags = usb_mount(output)
        key_disk, key_flags = usb_mount(key_dir)
        if key_disk == carry or "rw" not in carry_flags or "ro" not in key_flags or usb_mount(sql_path)[0] != carry:
            raise ValueError("Use one writable carry stick (with the SQL on it) and a separate read-only key stick.")
        expires = 0
        if args.expires:
            expires = int(datetime.strptime(args.expires, "%Y-%m-%dT%H:%M:%SZ").replace(tzinfo=timezone.utc).timestamp())
        for name in (f"{args.pkg}.vax", f"{args.pkg}.vax.sig"):
            if (output / name).exists():
                raise ValueError(f"{name} already exists on the carry stick. Move it away first.")
        secret = read_hex(key_dir / "release-ed25519.hex", (32, 64))
        payload, signature, token = sign_payload(secret, args.public_key, args.pkg,
                                                 sql_path.read_text(encoding="utf-8"), expires)
        (output / f"{args.pkg}.vax").write_bytes(payload)
        (output / f"{args.pkg}.vax.sig").write_text(signature, encoding="ascii")
    except (ValueError, OSError) as error:
        parser.exit(2, f"VAX payload stopped: {error}\n")
    print(f"Signed VAX payload written to {output}: {args.pkg}.vax and {args.pkg}.vax.sig")
    print(f"One-time token (give it only to the site owner): {token}")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
# ===== SNAPSMACK EOF =====
