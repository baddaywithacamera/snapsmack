"""Exercise the local catalogue proof without a download or install.

# SNAPSMACK_EOF_HEADER
# Last non-empty line must be the Python SNAPSMACK EOF marker.
"""

from dataclasses import replace
import hashlib
import json
from pathlib import Path
import sys

import pytest

sys.path.insert(0, str(Path(__file__).resolve().parents[1]))
from catalogue_preview import card_status, check_local_candidate, read_catalogue


@pytest.fixture
def release_and_payload(tmp_path):
    candidate = tmp_path / "candidate.bin"
    candidate.write_bytes(b"fixture build")
    catalogue = tmp_path / "catalogue.json"
    catalogue.write_text(json.dumps({"apps": [{
        "app_id": "coldsnap",
        "version": "0.7.80",
        "platform": "windows-x64",
        "size": candidate.stat().st_size,
        "sha256": hashlib.sha256(candidate.read_bytes()).hexdigest(),
        "download_url": "https://example.invalid/coldsnap/0.7.80",
    }]}), encoding="utf-8")
    release, = read_catalogue(catalogue)
    return release, candidate


def test_catalogue_previews_all_card_states(release_and_payload):
    release, _ = release_and_payload
    assert card_status(release, None) == "Available"
    assert card_status(release, "0.7.80") == "Installed"
    assert card_status(release, "0.7.79") == "Update ready"
    assert card_status(release, "0.7.81") == "Installed"
    assert card_status(release, "0.7.80-test") == "Installed · version comparison unavailable"


def test_candidate_check_reports_each_disagreement(release_and_payload):
    release, candidate = release_and_payload
    assert check_local_candidate(release, candidate) == ()
    assert check_local_candidate(replace(release, size=1), candidate) == (
        "The byte count differs from the catalogue.",
    )
    assert check_local_candidate(replace(release, sha256="0" * 64), candidate) == (
        "The SHA-256 value differs from the catalogue.",
    )
    assert check_local_candidate(release, candidate.with_name("missing.bin")) == (
        "The local candidate could not be read.",
    )


# ===== SNAPSMACK EOF =====
