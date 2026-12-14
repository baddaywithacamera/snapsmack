# SNAPSMACK_EOF_HEADER
#     # ===== SNAPSMACK EOF =====
# Last non-empty line of this file MUST match the line above.
# Missing or different = truncated/corrupted. Restore before saving.
"""
PROTECT THE PACKAGE (PTP) — Algorithm-Agile Signing Interface (SS-1523 / SS-1842).

Supports Ed25519 now (matching core/updater.php & smack-central/sc-release.php)
and reserves a clean slot for the post-quantum half (ML-DSA-65 / SLH-DSA-SHA2-192s)
from the SS-1842 hybrid envelope design.

NO key generation for production use, NO real keys, NO upload path.
"""

from __future__ import annotations

import base64
import json
import math
from abc import ABC, abstractmethod
from dataclasses import dataclass, field
from typing import Any, Dict, List, Optional

from nacl.exceptions import BadSignatureError
from nacl.signing import SigningKey, VerifyKey

from ptp_slh_dsa import slh_sign, slh_verify


V2_DOMAIN_PREFIX = b"SNAPSMACK-RELEASE-V2\n"


def b64u_encode(data: bytes) -> str:
    return base64.urlsafe_b64encode(data).rstrip(b"=").decode("ascii")


def b64u_decode(text: str) -> bytes:
    pad = "=" * ((4 - len(text) % 4) % 4)
    return base64.urlsafe_b64decode(text + pad)


def _jcs_escape_string(s: str) -> str:
    out = ['"']
    for ch in s:
        code = ord(ch)
        if ch == '"':
            out.append('\\"')
        elif ch == "\\":
            out.append("\\\\")
        elif code == 0x08:
            out.append("\\b")
        elif code == 0x0C:
            out.append("\\f")
        elif code == 0x0A:
            out.append("\\n")
        elif code == 0x0D:
            out.append("\\r")
        elif code == 0x09:
            out.append("\\t")
        elif code < 0x20:
            out.append(f"\\u{code:04x}")
        else:
            out.append(ch)
    out.append('"')
    return "".join(out)


def _jcs_format_number(val: int | float) -> str:
    """ECMA-262 / RFC 8785 §3.2.2.3 number serialization."""
    if isinstance(val, bool):
        raise TypeError("bool is not a JSON number")
    if isinstance(val, int):
        return str(val)
    if not math.isfinite(val):
        raise ValueError("Non-finite float is not allowed in RFC 8785 JCS")
    if val == 0.0:
        return "0"
    neg = val < 0
    av = -val if neg else val
    # Use Python's shortest round-trip representation, then apply ES6 exponent thresholds
    s = repr(av)
    if "e" in s or "E" in s:
        mant, exp_s = s.lower().split("e")
        exp = int(exp_s)
        digits = mant.replace(".", "")
        if len(digits) > 1 and digits.endswith("0"):
            digits = digits.rstrip("0") or "0"
        dot_pos = mant.find(".")
        k = len(digits)
        n = (dot_pos if dot_pos != -1 else len(mant)) + exp
    else:
        if "." in s:
            int_p, frac_p = s.split(".")
            if int_p == "0":
                stripped = frac_p.lstrip("0")
                leading_zeros = len(frac_p) - len(stripped)
                digits = stripped.rstrip("0")
                k = len(digits)
                n = -leading_zeros
            else:
                digits = (int_p + frac_p).rstrip("0")
                k = len(digits)
                n = len(int_p)
        else:
            digits = s.rstrip("0")
            k = len(digits)
            n = len(s)

    if k <= n <= 21:
        body = digits + ("0" * (n - k))
    elif 0 < n <= 21:
        body = digits[:n] + "." + digits[n:]
    elif -6 < n <= 0:
        body = "0." + ("0" * (-n)) + digits
    elif k == 1:
        sign_e = "+" if (n - 1) >= 0 else "-"
        body = f"{digits}e{sign_e}{abs(n - 1)}"
    else:
        sign_e = "+" if (n - 1) >= 0 else "-"
        body = f"{digits[0]}.{digits[1:]}e{sign_e}{abs(n - 1)}"
    return ("-" + body) if neg else body


def _jcs_serialize(val: Any) -> str:
    if val is None:
        return "null"
    if isinstance(val, bool):
        return "true" if val else "false"
    if isinstance(val, (int, float)):
        return _jcs_format_number(val)
    if isinstance(val, str):
        return _jcs_escape_string(val)
    if isinstance(val, list):
        return "[" + ",".join(_jcs_serialize(item) for item in val) + "]"
    if isinstance(val, dict):
        items = sorted(val.items(), key=lambda kv: kv[0].encode("utf-16-be"))
        return "{" + ",".join(f"{_jcs_escape_string(k)}:{_jcs_serialize(v)}" for k, v in items) + "}"
    raise TypeError(f"Unsupported type for RFC 8785 JCS: {type(val).__name__}")


def parse_json_no_dups(raw: str | bytes) -> Any:
    """Parse JSON while rejecting duplicate object keys before JCS canonicalization."""
    def _no_dups(pairs: list[tuple[str, Any]]) -> dict[str, Any]:
        out: dict[str, Any] = {}
        for k, v in pairs:
            if k in out:
                raise ValueError(f"Duplicate JSON key: {k!r}")
            out[k] = v
        return out
    return json.loads(raw, object_pairs_hook=_no_dups)


def canonicalize_jcs(obj: Any) -> bytes:
    """Full RFC 8785 JSON Canonicalization Scheme (JCS) UTF-8 output."""
    return _jcs_serialize(obj).encode("utf-8")


def build_v2_signing_input(payload: dict) -> bytes:
    """Exact SS-1842 V2 signing input: SNAPSMACK-RELEASE-V2\\n + JCS(payload)."""
    return V2_DOMAIN_PREFIX + canonicalize_jcs(payload)


class SigningBackend(ABC):
    """Pluggable signing backend for PROTECT THE PACKAGE."""

    algorithm_id: str

    @abstractmethod
    def available(self) -> bool:
        """Return True if this backend can sign/verify in the current runtime."""

    @abstractmethod
    def sign(self, message: bytes, secret_key: bytes) -> bytes:
        """Produce a detached signature over message."""

    @abstractmethod
    def verify(self, message: bytes, signature: bytes, public_key: bytes) -> bool:
        """Verify a detached signature over message."""


class Ed25519Backend(SigningBackend):
    """Classical Ed25519 backend compatible with libsodium / core/updater.php."""

    algorithm_id = "ed25519"

    def available(self) -> bool:
        return True

    def sign(self, message: bytes, secret_key: bytes) -> bytes:
        # libsodium secret keys are 64 bytes (32B seed + 32B pubkey); seed alone is 32 bytes
        seed = secret_key[:32] if len(secret_key) == 64 else secret_key
        if len(seed) != 32:
            raise ValueError(f"Ed25519 secret key must be 32 or 64 bytes, got {len(secret_key)}.")
        return SigningKey(seed).sign(message).signature

    def verify(self, message: bytes, signature: bytes, public_key: bytes) -> bool:
        if len(public_key) != 32 or len(signature) != 64:
            return False
        try:
            VerifyKey(public_key).verify(message, signature)
            return True
        except BadSignatureError:
            return False

    def sign_legacy_checksum_hex(self, checksum_sha256: str, secret_key_hex: str) -> str:
        """
        Sign the lowercase ASCII SHA-256 hex digest exactly as
        smack-central/sc-release.php and core/updater.php expect.
        """
        msg = checksum_sha256.lower().encode("ascii")
        sig = self.sign(msg, bytes.fromhex(secret_key_hex))
        return sig.hex()

    def verify_legacy_checksum_hex(self, checksum_sha256: str, signature_hex: str, public_key_hex: str) -> bool:
        msg = checksum_sha256.lower().encode("ascii")
        try:
            return self.verify(msg, bytes.fromhex(signature_hex), bytes.fromhex(public_key_hex))
        except ValueError:
            return False


class SlhDsaSha2192sBackend(SigningBackend):
    """Pure-Python FIPS 205 SLH-DSA-SHA2-192s (Category 3 stateless hash-based)."""

    algorithm_id = "slh-dsa-sha2-192s"

    def available(self) -> bool:
        return True

    def sign(self, message: bytes, secret_key: bytes) -> bytes:
        return slh_sign(message, secret_key)

    def verify(self, message: bytes, signature: bytes, public_key: bytes) -> bool:
        return slh_verify(message, signature, public_key)


class ReservedPostQuantumBackend(SigningBackend):
    """
    Reserved slot for the SS-1842 post-quantum half (ML-DSA-65 or SLH-DSA-SHA2-192s).
    Remains inactive until the SS-1842 algorithm decision and verifier support floor pass.
    """

    def __init__(self, algorithm_id: str = "pq-reserved") -> None:
        self.algorithm_id = algorithm_id

    def available(self) -> bool:
        return False

    def sign(self, message: bytes, secret_key: bytes) -> bytes:
        raise NotImplementedError(
            f"Post-quantum backend '{self.algorithm_id}' is a reserved SS-1842 slot and is not active yet."
        )

    def verify(self, message: bytes, signature: bytes, public_key: bytes) -> bool:
        raise NotImplementedError(
            f"Post-quantum backend '{self.algorithm_id}' is a reserved SS-1842 slot and is not active yet."
        )


@dataclass
class SignerSlot:
    key_id: str
    backend: SigningBackend
    secret_key: bytes


class MultiAlgorithmSigner:
    """Holds one or more SigningBackend slots (Ed25519 + optional PQ half)."""

    def __init__(self) -> None:
        self._backends: Dict[str, SigningBackend] = {
            "ed25519": Ed25519Backend(),
            "slh-dsa-sha2-192s": SlhDsaSha2192sBackend(),
            "ml-dsa-65": ReservedPostQuantumBackend("ml-dsa-65"),
        }

    def register_backend(self, backend: SigningBackend) -> None:
        self._backends[backend.algorithm_id] = backend

    def get_backend(self, algorithm_id: str) -> SigningBackend:
        if algorithm_id not in self._backends:
            raise KeyError(f"Unknown signing algorithm: {algorithm_id}")
        return self._backends[algorithm_id]

    def registered_algorithms(self) -> List[str]:
        return list(self._backends.keys())

    def sign_v2_manifest(self, payload: dict, slots: List[SignerSlot]) -> dict:
        if not slots:
            raise ValueError("At least one signing slot is required.")
        signing_input = build_v2_signing_input(payload)
        sigs = []
        for slot in slots:
            sig_bytes = slot.backend.sign(signing_input, slot.secret_key)
            sigs.append({
                "alg": slot.backend.algorithm_id,
                "key_id": slot.key_id,
                "sig": b64u_encode(sig_bytes),
            })
        return {
            "manifest_version": 2,
            "payload": payload,
            "signatures": sigs,
        }

    def verify_v2_manifest(self, envelope: dict, pubkeys_by_key_id: Dict[str, tuple[str, bytes]]) -> tuple[bool, str]:
        if envelope.get("manifest_version") != 2 or not isinstance(envelope.get("payload"), dict):
            return False, "Invalid V2 manifest structure."
        sigs = envelope.get("signatures")
        if not isinstance(sigs, list) or not sigs:
            return False, "Missing signatures array."
        signing_input = build_v2_signing_input(envelope["payload"])
        verified_algorithms = set()
        for entry in sigs:
            alg = entry.get("alg", "")
            key_id = entry.get("key_id", "")
            sig_b64 = entry.get("sig", "")
            if key_id not in pubkeys_by_key_id:
                return False, f"Unknown key_id '{key_id}'."
            expected_alg, pubkey = pubkeys_by_key_id[key_id]
            if alg != expected_alg:
                return False, f"Algorithm mismatch for key_id '{key_id}'."
            backend = self.get_backend(alg)
            if not backend.available():
                return False, f"Backend '{alg}' not available."
            if not backend.verify(signing_input, b64u_decode(sig_b64), pubkey):
                return False, f"Invalid signature for key_id '{key_id}' ({alg})."
            verified_algorithms.add(alg)
        if not {Ed25519Backend.algorithm_id, SlhDsaSha2192sBackend.algorithm_id} <= verified_algorithms:
            return False, "V2 requires both Ed25519 and SLH-DSA signatures."
        return True, "Both V2 signatures verified."
# ===== SNAPSMACK EOF =====
