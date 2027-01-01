# SNAPSMACK_EOF_HEADER: last non-empty line is the canonical Python EOF marker.
"""Cross-platform site-address fixtures for the shared profile and vault namespace."""

import json
from pathlib import Path
import sys

import pytest

SHARED = Path(__file__).resolve().parents[1]
sys.path.insert(0, str(SHARED))
import snap_creds
import snap_home
import snap_native_creds
import snap_profiles


VECTORS = json.loads((Path(__file__).with_name("fixtures") / "site-addresses.json").read_text(encoding="utf-8"))
ROOT = "https://member.example.test"
ALICE = ROOT + "/alice"
BOB = ROOT + "/bob"


@pytest.mark.parametrize("vector", VECTORS, ids=[record["case"] for record in VECTORS])
def test_identity_matches_both_python_stores(vector):
    address = vector["address"]
    key = vector["site_key"]
    assert snap_home.site_address(address) == vector["site_address"]
    assert snap_home.site_key(address) == key
    assert snap_creds.site_secret_name(address, "api_key") == f"site:{key}:api_key"
    assert snap_native_creds.account(address, "ohsnap") == f"SnapSmack.Shared:{key}:ohsnap"


@pytest.fixture
def scratch_profiles(monkeypatch, tmp_path):
    """Use real profile files and credential names with an in-memory vault."""
    monkeypatch.setenv("SNAPSMACK_HOME", str(tmp_path))
    secrets = {}
    monkeypatch.setattr(snap_creds, "set_site", lambda address, field, value:
                        secrets.__setitem__(snap_creds.site_secret_name(address, field), value))
    monkeypatch.setattr(snap_creds, "get_site", lambda address, field, default="":
                        secrets.get(snap_creds.site_secret_name(address, field), default))
    return secrets


def test_folder_profiles_do_not_replace_each_other_or_the_root(scratch_profiles):
    paths = []
    for name, url in (("Root", ROOT), ("Alice", ALICE), ("Bob", BOB)):
        paths.append(snap_profiles.save({"name": name, "site_url": url, "api_key": f"fixture-{name}"}))
    assert len(set(paths)) == 3
    for name, url in (("Root", ROOT), ("Alice", ALICE), ("Bob", BOB)):
        assert snap_profiles.load_by_site(url)["api_key"] == f"fixture-{name}"
    assert not snap_profiles.delete_by_site(ROOT + "/missing")
    assert len(snap_profiles.list_profiles()) == 3


def test_legacy_folder_metadata_survives_without_adopting_the_host_key(scratch_profiles):
    previous = Path(snap_home.profiles_dir()) / "member.example.test.json"
    old_bytes = json.dumps({"schema": 2, "name": "Alice", "site_url": ALICE, "extras": {"notes": "Keep this"}}).encode()
    previous.write_bytes(old_bytes)
    root_account = "site:member.example.test:api_key"
    scratch_profiles[root_account] = "fixture-legacy-owner-unknown"

    before = snap_profiles.load_by_site(ALICE)
    assert before["extras"]["notes"] == "Keep this"
    assert not before["api_key"]
    assert snap_profiles.load_by_site(BOB) is None
    assert snap_profiles.load_by_site(ROOT) is None
    assert previous.read_bytes() == old_bytes

    snap_profiles.save({**before, "api_key": "fixture-reconnected-alice"})
    assert snap_profiles.load_by_site(ALICE)["api_key"] == "fixture-reconnected-alice"
    assert len(snap_profiles.list_profiles()) == 1
    assert previous.read_bytes() == old_bytes
    assert scratch_profiles[root_account] == "fixture-legacy-owner-unknown"


# ===== SNAPSMACK EOF =====
