"""Read a local SNAP HQ app catalogue and preview its card labels.

# SNAPSMACK_EOF_HEADER
# Last non-empty line must be the Python SNAPSMACK EOF marker.
"""

from dataclasses import dataclass
import hashlib
import json
from pathlib import Path
import re

from packaging.version import InvalidVersion, Version


@dataclass(frozen=True)
class AppRelease:
    app_id: str
    version: str
    platform: str
    size: int
    sha256: str
    download_url: str


def read_catalogue(path: Path) -> list[AppRelease]:
    document = json.loads(path.read_text(encoding="utf-8"))
    releases = []
    for raw in document["apps"]:
        release = AppRelease(**raw)
        if not all(isinstance(field, str) and field.strip() for field in (
            release.app_id, release.version, release.platform, release.download_url
        )):
            raise ValueError("An app record is missing an identifying field.")
        if type(release.size) is not int or release.size < 0:
            raise ValueError("An app record has an invalid byte count.")
        if not isinstance(release.sha256, str) or not re.fullmatch(r"[0-9a-fA-F]{64}", release.sha256):
            raise ValueError("An app record has an invalid SHA-256 value.")
        releases.append(release)
    return releases


def card_status(release: AppRelease, installed_version: str | None) -> str:
    if installed_version is None:
        return "Available"
    if installed_version == release.version:
        return "Installed"
    try:
        return "Update ready" if Version(release.version) > Version(installed_version) else "Installed"
    except InvalidVersion:
        return "Installed · version comparison unavailable"


def check_local_candidate(release: AppRelease, path: Path) -> tuple[str, ...]:
    """Report size and SHA-256 results without downloading or installing."""
    digest = hashlib.sha256()
    total = 0
    try:
        with path.open("rb") as stream:
            for block in iter(lambda: stream.read(1024 * 1024), b""):
                digest.update(block)
                total += len(block)
    except OSError:
        return ("The local candidate could not be read.",)
    findings = []
    if total != release.size:
        findings.append("The byte count differs from the catalogue.")
    if digest.hexdigest() != release.sha256.lower():
        findings.append("The SHA-256 value differs from the catalogue.")
    return tuple(findings)


# ===== SNAPSMACK EOF =====
