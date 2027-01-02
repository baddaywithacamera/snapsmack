# SNAPSMACK_EOF_HEADER: last non-empty line is the canonical Python EOF marker.
"""Cross-platform site-address fixtures for the shared profile and vault namespace."""

import json
from pathlib import Path
import sys

import pytest

SHARED = Path(__file__).resolve().parents[1]
sys.path.insert(0, str(SHARED))
import snap_creds
import snap_connections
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


@pytest.mark.parametrize("operation", ["save", "delete address", "delete name", "import"])
def test_damaged_legacy_key_does_not_prevent_profile_maintenance(scratch_profiles, operation):
    path = Path(snap_home.profiles_dir()) / "member.example.test.json"
    original = {"schema": 1, "name": "Damaged", "site_url": ROOT, "api_key_enc": "YWJj$"}
    path.write_text(json.dumps(original), encoding="utf-8")
    with pytest.raises(snap_creds.LegacyCredentialDecodeError):
        snap_profiles.load_by_site(ROOT)
    assert scratch_profiles == {}

    if operation == "save":
        assert Path(snap_profiles.save({"name": "Repaired", "site_url": ROOT, "api_key": "new-key"})) == path
        assert snap_profiles.load_by_site(ROOT)["api_key"] == "new-key"
    elif operation == "delete address":
        assert snap_profiles.delete_by_site(ROOT)
        assert not path.exists()
    elif operation == "delete name":
        assert snap_profiles.delete_by_name("Damaged")
        assert not path.exists()
    else:
        assert snap_profiles.migrate_in([{"name": "Existing", "site_url": ROOT},
                                         {"name": "Other", "site_url": BOB, "api_key": "other-key"}]) == 1
        assert json.loads(path.read_text(encoding="utf-8")) == original
        assert snap_profiles.load_by_site(BOB)["api_key"] == "other-key"
        assert snap_profiles.load_by_name("Other")["api_key"] == "other-key"


def test_profile_save_waits_for_replacement_key_readback(scratch_profiles, monkeypatch):
    path = Path(snap_home.profiles_dir()) / "member.example.test.json"
    old = {"schema": 1, "site_url": ROOT, "api_key_enc": "b2xkLWtleQ=="}
    original = json.dumps(old).encode()
    path.write_bytes(original)
    profile = {"name": "Root", "site_url": ROOT, "api_key": "replacement"}

    with monkeypatch.context() as fail:
        fail.setattr(snap_creds, "set_site", lambda *_: None)
        with pytest.raises(RuntimeError, match="could not verify"):
            snap_profiles.save(profile)
        assert path.read_bytes() == original

    snap_profiles.save({"name": "Metadata only", "site_url": ROOT})
    assert json.loads(path.read_bytes())["api_key_enc"] == old["api_key_enc"]
    snap_profiles.save(profile)
    assert "api_key_enc" not in json.loads(path.read_bytes())
    assert snap_profiles.load_by_site(ROOT)["api_key"] == "replacement"


def test_a_saved_connection_is_found_by_its_exact_folder(scratch_profiles):
    upper, lower = ROOT.rstrip("/") + "/Alice", ROOT.rstrip("/") + "/alice"
    for name, site in (("Upper", upper), ("Lower", lower), ("Top", ROOT)):
        snap_profiles.save({"name": name, "site_url": site, "api_key": name})
    for name, site in (("Upper", upper), ("Lower", lower + "/"), ("Top", ROOT)):
        found = snap_connections.resolve(site)
        assert (found["name"], found["api_key"]) == (name, name)
    # Capitals in the domain never matter. A folder nobody saved is not guessed.
    assert snap_connections.resolve(upper.replace("example", "EXAMPLE"))["name"] == "Upper"
    assert snap_connections.resolve(ROOT.rstrip("/") + "/ALICE") is None
    assert snap_connections.resolve(lower.replace("https://", "http://")) is None
    assert snap_connections.resolve("https://") is None
    assert snap_connections.resolve("") is None       # three sites: never a guess


def test_inventory_reports_one_damaged_profile_and_lists_the_others(scratch_profiles, caplog):
    path = Path(snap_home.profiles_dir()) / "member.example.test.json"
    original = json.dumps({"schema": 1, "name": "Damaged Site", "site_url": ROOT,
                           "api_key_enc": "YWJj$"}).encode()
    path.write_bytes(original)
    snap_profiles.save({"name": "Healthy Site", "site_url": BOB, "api_key": "working-key"})

    assert [profile["name"] for profile in snap_profiles.list_profiles()] == ["Healthy Site"]
    assert [profile["name"] for profile in snap_connections.list_connections()] == ["Healthy Site"]
    assert "Damaged Site" in caplog.text
    assert "YWJj$" not in caplog.text
    assert path.read_bytes() == original
    with pytest.raises(snap_creds.LegacyCredentialDecodeError):
        snap_profiles.load_by_site(ROOT)


@pytest.mark.parametrize(
    ("broken", "label"),
    [
        ({"name": "Numeric address", "site_url": 42}, "Numeric address"),
        ({"name": "Bad settings", "site_url": ROOT, "extras": []}, "Bad settings"),
        ({"name": "Locked Vault", "site_url": ROOT, "api_key_enc": "b2xkLWtleQ=="}, "Locked Vault"),
        ("{corrupt", "member.example.test.json"),
    ],
)
def test_inventory_reports_other_unreadable_records(scratch_profiles, monkeypatch, broken, label):
    path = Path(snap_home.profiles_dir()) / "member.example.test.json"
    original = (broken if isinstance(broken, str) else json.dumps(broken)).encode()
    path.write_bytes(original)
    snap_profiles.save({"name": "Healthy Site", "site_url": BOB, "api_key": "working-key"})

    def refuse(*_):
        raise OSError("fixture vault refuses this write")

    monkeypatch.setattr(snap_creds, "set_site", refuse)
    skipped = []
    assert [profile["name"] for profile in snap_profiles.list_profiles(skipped=skipped)] == ["Healthy Site"]
    assert skipped == [label]
    assert path.read_bytes() == original


# ===== SNAPSMACK EOF =====
