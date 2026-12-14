# SNAPSMACK_EOF_HEADER
#     # ===== SNAPSMACK EOF =====
# Last non-empty line of this file MUST match the line above.
# Missing or different = truncated/corrupted. Restore before saving.
"""
PROTECT THE PACKAGE (PTP) — Dual-Output Release Manifest Builder (SS-1523 / SS-1842).

Produces BOTH:
  1. Legacy release.json (Ed25519 hex signature over lowercase ASCII SHA-256)
     so all existing installs (0.7.1023D / 0.7.1025D and older updater.php)
     keep verifying without breakage.
  2. Hybrid V2 release-v2.json (SNAPSMACK-RELEASE-V2\\n + RFC 8785 JCS payload)
     carrying Ed25519 + SLH-DSA-SHA2-192s signatures over the same canonical bytes.
"""

from __future__ import annotations

import json
import os
from dataclasses import dataclass
from datetime import datetime, timedelta, timezone
from typing import List, Optional

from ptp_signing import (
    Ed25519Backend,
    MultiAlgorithmSigner,
    SignerSlot,
)


@dataclass
class DualReleaseMetadata:
    version: str
    version_full: str
    commit: str
    checksum_sha256: str
    download_size: int
    distribution: str = "blog"
    track: str = "stable"
    codename: str = ""
    download_url: str = ""
    sequence: int = 1
    min_policy: str = "hybrid"
    expires_days: int = 90
    requires_php: str = "8.1"
    requires_mysql: str = "5.7"


def build_dual_manifests(
    meta: DualReleaseMetadata,
    *,
    ed25519_key_id: str,
    ed25519_secret_key: bytes,
    pq_key_id: Optional[str] = None,
    pq_algorithm: str = "slh-dsa-sha2-192s",
    pq_secret_key: Optional[bytes] = None,
    signer: Optional[MultiAlgorithmSigner] = None,
    now_utc: Optional[datetime] = None,
) -> tuple[dict, dict]:
    """
    Build (legacy_manifest, v2_envelope) for dual-output release publishing.

    Legacy manifest keeps exact compatibility with core/updater.php.
    V2 envelope binds artifact_type, track, version, commit, size_bytes,
    checksum_sha256, sequence, issued_at, expires_at, and min_policy under
    Ed25519 + SLH-DSA-SHA2-192s (when pq_secret_key is supplied).
    """
    s = signer or MultiAlgorithmSigner()
    ed = s.get_backend("ed25519")
    if not isinstance(ed, Ed25519Backend):
        ed = Ed25519Backend()

    now = now_utc or datetime.now(timezone.utc)
    issued_at = now.strftime("%Y-%m-%dT%H:%M:%SZ")
    expires_at = (now + timedelta(days=meta.expires_days)).strftime("%Y-%m-%dT%H:%M:%SZ")

    # Derive 32-byte Ed25519 public key from 32B seed or 64B libsodium secret key
    from nacl.signing import SigningKey
    seed = ed25519_secret_key[:32] if len(ed25519_secret_key) == 64 else ed25519_secret_key
    ed_pubkey_hex = bytes(SigningKey(seed).verify_key).hex()

    legacy_sig_hex = ed.sign(meta.checksum_sha256.lower().encode("ascii"), ed25519_secret_key).hex()

    legacy_manifest = {
        "status": "TEST DRAFT — NOT FOR PRODUCTION RELEASE",
        "test_draft": True,
        "distribution": meta.distribution,
        "track": meta.track,
        "version": meta.version,
        "version_full": meta.version_full,
        "codename": meta.codename,
        "released": now.strftime("%Y-%m-%d"),
        "download_url": meta.download_url,
        "checksum_sha256": meta.checksum_sha256.lower(),
        "signature": legacy_sig_hex,
        "signing_pubkey": ed_pubkey_hex,
        "requires_php": meta.requires_php,
        "requires_mysql": meta.requires_mysql,
        "download_size": meta.download_size,
        "source_commit": meta.commit,
    }

    slots: List[SignerSlot] = [
        SignerSlot(key_id=ed25519_key_id, backend=ed, secret_key=ed25519_secret_key),
    ]
    if pq_secret_key is not None:
        if not pq_key_id:
            raise ValueError("pq_key_id is required when pq_secret_key is supplied.")
        pq_backend = s.get_backend(pq_algorithm)
        slots.append(SignerSlot(key_id=pq_key_id, backend=pq_backend, secret_key=pq_secret_key))

    v2_payload = {
        "artifact_type": "core",
        "distribution": meta.distribution,
        "track": meta.track,
        "version": meta.version,
        "version_full": meta.version_full,
        "commit": meta.commit,
        "download_url": meta.download_url,
        "size_bytes": meta.download_size,
        "checksum_sha256": meta.checksum_sha256.lower(),
        "sequence": meta.sequence,
        "issued_at": issued_at,
        "expires_at": expires_at,
        "min_policy": meta.min_policy if pq_secret_key is not None else "classical",
    }

    v2_envelope = s.sign_v2_manifest(v2_payload, slots)
    v2_envelope["status"] = "TEST DRAFT — NOT FOR PRODUCTION RELEASE"
    v2_envelope["test_draft"] = True
    return legacy_manifest, v2_envelope


def write_dual_manifests(zip_path: str, legacy_manifest: dict, v2_envelope: dict) -> tuple[str, str]:
    """Write <zip>.release.json and <zip>.release-v2.json beside the built ZIP."""
    legacy_path = zip_path + ".release.json"
    v2_path = zip_path + ".release-v2.json"
    with open(legacy_path, "w", encoding="utf-8") as fh:
        json.dump(legacy_manifest, fh, indent=4)
    with open(v2_path, "w", encoding="utf-8") as fh:
        json.dump(v2_envelope, fh, indent=2)
    return legacy_path, v2_path
# ===== SNAPSMACK EOF =====
