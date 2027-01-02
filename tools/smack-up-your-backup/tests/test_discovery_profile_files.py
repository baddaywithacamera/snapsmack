"""
SS-1152 / SS-1948: discovery must never overwrite an unrelated saved profile.

A profile is stored as profiles/<name>.json, with "/" and "\\" turned into "_".
So distinct discovered names can land on the same file: "A/B" and "A_B", or
"Foo" and "foo" on Windows. A name with a drive letter ("Q:Photos") is not even
a file inside the profiles folder. Before this fix discovery compared display
names only and save_profile() silently replaced the other site's settings and
keys.

These tests run the REAL profile_manager against a scratch profiles folder.
SNAPSMACK_HOME is a per-test scratch folder (conftest.py); the shared hub
profile store is replaced by an in-memory fake, so nothing outside tmp_path is
read or written. All site addresses and secrets are synthetic.
"""

# SNAPSMACK_EOF_HEADER
#     # ===== SNAPSMACK EOF =====
# Last non-empty line of this file MUST match the line above.
# Missing or different = truncated/corrupted. Restore before saving.

from __future__ import annotations

import os
import sys
import types
from pathlib import Path

import pytest

APP_DIR = Path(__file__).resolve().parents[1]
if str(APP_DIR) not in sys.path:
    sys.path.insert(0, str(APP_DIR))

import hub_discovery
import profile_manager


@pytest.fixture
def store(tmp_path, monkeypatch):
    profiles = tmp_path / "profiles"
    monkeypatch.setattr(profile_manager, "PROFILES_DIR", str(profiles))
    shared = types.ModuleType("snap_profiles")
    shared.rows = []
    shared.list_profiles = lambda: list(shared.rows)
    monkeypatch.setitem(sys.modules, "snap_profiles", shared)
    return types.SimpleNamespace(dir=profiles, shared=shared, root=tmp_path)


def _save(name, url, **extra):
    profile = profile_manager.new_profile_template()
    profile.update(name=name, site_url=url, **extra)
    profile_manager.save_profile(profile)


def _sites():
    return {n: profile_manager.load_profile(n)["site_url"]
            for n in profile_manager.list_profiles()}


def _inside(folder: Path):
    root = os.path.normcase(os.path.realpath(folder))
    for entry in folder.rglob("*"):
        assert os.path.normcase(os.path.realpath(entry)).startswith(root)


def test_discovered_name_sharing_a_profile_file_keeps_the_saved_site(store):
    _save("A_B", "https://old.example", api_key="synthetic-old-key")
    _save("Foo", "https://foo-old.example")

    created, skipped = hub_discovery.save_discovered_profiles([
        {"name": "A/B", "site_url": "https://new.example"},
        {"name": "foo", "site_url": "https://foo-new.example"},
    ], profile_manager)

    sites = _sites()
    assert skipped == 0 and len(created) == 2
    assert sites["A_B"] == "https://old.example"
    assert sites["Foo"] == "https://foo-old.example"
    assert profile_manager.load_profile("A_B")["api_key"] == "synthetic-old-key"
    assert sorted(sites.values()) == sorted([
        "https://old.example", "https://foo-old.example",
        "https://new.example", "https://foo-new.example"])
    assert len(list(store.dir.glob("*.json"))) == 4


def test_names_sharing_a_file_within_one_batch_are_both_kept(store):
    created, _ = hub_discovery.save_discovered_profiles([
        {"name": "A/B", "site_url": "https://a.example"},
        {"name": "A_B", "site_url": "https://b.example"},
        {"name": "a\\b", "site_url": "https://c.example"},
    ], profile_manager)
    assert len(created) == 3
    assert sorted(_sites().values()) == [
        "https://a.example", "https://b.example", "https://c.example"]


def test_hub_supplied_names_stay_inside_the_profiles_folder(store):
    created, _ = hub_discovery.save_discovered_profiles([
        {"name": "Q:Photos", "site_url": "https://q.example",
         "backup_dir": str(store.root / "backups" / "Q_Photos")},
        {"name": 'Star*Gaze?<"|>', "site_url": "https://star.example",
         "backup_dir": str(store.root / "backups" / "Star")},
        {"name": "CON", "site_url": "https://con.example"},
    ], profile_manager)
    assert len(created) == 3
    assert sorted(_sites().values()) == [
        "https://con.example", "https://q.example", "https://star.example"]
    _inside(store.dir)
    for name in created:
        assert not set(name) & set('<>:"|?*'), name
        backup_dir = profile_manager.load_profile(name).get("backup_dir", "")
        assert not set(os.path.basename(backup_dir)) & set('<>:"|?*')
    # A second discovery recognises every site and adds nothing.
    assert hub_discovery.save_discovered_profiles([
        {"name": "Q:Photos", "site_url": "https://q.example"},
    ], profile_manager) == ([], 1)


def _windows_reserved(component: str) -> bool:
    """Windows reserves a name by the part before the FIRST dot, any case,
    trailing spaces ignored. Written out here, not imported, so the check
    does not share the code it checks."""
    stem = component.split(".", 1)[0].rstrip(" ").upper()
    return stem in {"CON", "PRN", "AUX", "NUL"} or (
        len(stem) == 4 and stem[:3] in ("COM", "LPT") and stem[3] in "123456789")


@pytest.mark.parametrize("given, stored", [
    ("CON", "CON_"),
    ("Com1", "Com1_"),
    ("CON.txt", "CON_.txt"),
    ("nul.tar.gz", "nul_.tar.gz"),
    ("lPt9.Photos", "lPt9_.Photos"),
    ("Aux .blog", "Aux_ .blog"),
    ("CONSOLE.txt", "CONSOLE.txt"),
    ("my.con", "my.con"),
])
def test_reserved_windows_stem_gets_the_underscore_on_the_stem(given, stored):
    assert hub_discovery._storable_name(given) == stored
    assert not _windows_reserved(stored)
    assert not _windows_reserved(stored + ".json")


def test_reserved_dotted_names_get_usable_profile_files_and_backup_folders(store):
    backups = store.root / "backups"
    created, _ = hub_discovery.save_discovered_profiles([
        {"name": "CON.txt", "site_url": "https://con.example",
         "backup_dir": str(backups / "CON.txt")},
        {"name": "nul.tar.gz", "site_url": "https://nul.example",
         "backup_dir": str(backups / "nul.tar.gz")},
        {"name": "Com1", "site_url": "https://com.example",
         "backup_dir": str(backups / "Com1")},
    ], profile_manager)
    assert sorted(created) == ["CON_.txt", "Com1_", "nul_.tar.gz"]
    for fname in os.listdir(store.dir):
        assert not _windows_reserved(fname), fname
    for name in created:
        folder = profile_manager.load_profile(name)["backup_dir"]
        assert os.path.basename(folder) == name
        assert not _windows_reserved(os.path.basename(folder)), folder
    _inside(store.dir)


def test_a_discovered_backup_folder_never_has_a_reserved_stem():
    for given, folder in [("CON.txt", "CON_.txt"), ("prn", "prn_"),
                          ("LPT3.backup", "LPT3_.backup"), ("Photos", "Photos")]:
        assert hub_discovery._safe_dirname(given) == folder
        assert not _windows_reserved(folder)


def test_discovery_never_overwrites_a_non_profile_json(store):
    store.dir.mkdir(parents=True)
    stray = store.dir / "google-drive-auth.json"
    stray.write_text('{"synthetic": "drive-auth"}', encoding="utf-8")
    created, _ = hub_discovery.save_discovered_profiles([
        {"name": "google-drive-auth", "site_url": "https://gda.example"},
    ], profile_manager)
    assert stray.read_text(encoding="utf-8") == '{"synthetic": "drive-auth"}'
    assert created and _sites()[created[0]] == "https://gda.example"


def test_password_with_a_url_delimiter_never_becomes_a_profile_name_or_path():
    for raw in ("https://fixture-user:fix/ture-pass@hub.example",
                "https://fixture-user:fix?ture-pass@hub.example",
                "https://fixture-user:fix#ture-pass@hub.example"):
        with pytest.raises(hub_discovery.DiscoveryError) as error:
            hub_discovery.HubDiscovery(raw)
        assert "ture-pass" not in str(error.value)
    # An ordinary address is unchanged.
    assert hub_discovery.HubDiscovery("https://hub.example/blog/").site_url == \
        "https://hub.example/blog"


def test_an_unusable_address_stops_the_batch_before_anything_is_saved(store):
    with pytest.raises(hub_discovery.DiscoveryError) as error:
        hub_discovery.save_discovered_profiles([
            {"name": "Good", "site_url": "https://good.example"},
            {"name": "Bad", "site_url": "https:///fixture-user:fixture-pass@bad.example"},
        ], profile_manager)
    assert not isinstance(error.value, hub_discovery.DiscoverySaveError)
    assert "fixture-pass" not in str(error.value)
    assert _sites() == {}


def test_interrupted_batch_on_real_storage_reports_and_retries_cleanly(store, monkeypatch):
    base = store.root / "backups"
    custom = base / "Shared"
    _save("Owner", "https://owner.example", backup_dir=str(custom))
    batch = [
        {"name": "First", "site_url": "https://first.example", "backup_dir": str(base / "First")},
        {"name": "Second", "site_url": "https://second.example",
         "backup_dir": str(base / ("shared" if os.name == "nt" else "Shared"))},
        {"name": "Second", "site_url": "https://third.example", "backup_dir": str(base / "Second")},
    ]
    real_write = profile_manager._atomic_write_bytes
    calls = []

    def flaky(path, content):
        calls.append(path)
        if len(calls) == 2:
            raise OSError("synthetic disk failure")
        real_write(path, content)

    monkeypatch.setattr(profile_manager, "_atomic_write_bytes", flaky)
    with pytest.raises(hub_discovery.DiscoverySaveError) as error:
        hub_discovery.save_discovered_profiles(batch, profile_manager)
    assert error.value.created == ["First"]
    assert error.value.skipped == 0
    assert error.value.remaining == ["Second", "Second (https___third.example)"]
    assert set(_sites()) == {"Owner", "First"}

    monkeypatch.setattr(profile_manager, "_atomic_write_bytes", real_write)
    created, skipped = hub_discovery.save_discovered_profiles(batch, profile_manager)
    assert (created, skipped) == (["Second", "Second (https___third.example)"], 1)
    dirs = [profile_manager.load_profile(n)["backup_dir"] for n in profile_manager.list_profiles()]
    assert len({hub_discovery._backup_dir_identity(d) for d in dirs}) == len(dirs) == 4
    assert profile_manager.load_profile("Owner")["backup_dir"] == str(custom)
    assert hub_discovery.save_discovered_profiles(batch, profile_manager) == ([], 3)


# ── The Hub's shared profiles: the fourth discovery path ──────────────────

def test_shared_hub_site_never_overwrites_a_saved_profile(store):
    _save("x.example", "https://x.example", api_key="synthetic-x-key")
    _save("Photos", "https://photos.example")
    # Same display name as a saved site, on a host whose name is ALSO taken.
    store.shared.rows = [{"name": "Photos", "site_url": "https://x.example/other"}]
    assert profile_manager.sync_shared_profiles() == 1
    sites = _sites()
    assert sites["x.example"] == "https://x.example"
    assert profile_manager.load_profile("x.example")["api_key"] == "synthetic-x-key"
    assert sites["Photos"] == "https://photos.example"
    assert "https://x.example/other" in sites.values()
    assert len(sites) == 3


def test_shared_hub_site_with_inline_credentials_is_stored_without_them(store):
    store.shared.rows = [
        {"name": "", "site_url": "https://fixture-user:fixture-pass@cred.example/x"},
        {"name": "Odd", "site_url": "https://fixture-user:fix/ture-pass@bad.example"},
    ]
    profile_manager.sync_shared_profiles()
    assert _sites() == {"cred.example": "https://cred.example/x"}
    for entry in store.root.rglob("*"):
        assert "fixture-pass" not in entry.name and "ture-pass" not in entry.name
        if entry.is_file():
            body = entry.read_text(encoding="utf-8", errors="replace")
            assert "fixture-pass" not in body and "ture-pass" not in body
    # Running again does not add the same site twice.
    assert profile_manager.sync_shared_profiles() == 0
    assert len(_sites()) == 1


def test_shared_sites_differing_only_in_folder_capitals_are_both_backed_up(store):
    _save("Upper", "https://member.example/Alice")
    store.shared.rows = [{"name": "Upper again", "site_url": "https://MEMBER.example/Alice/"},
                         {"name": "Lower", "site_url": "https://member.example/alice"}]
    assert profile_manager.sync_shared_profiles() == 1
    assert sorted(_sites().values()) == ["https://member.example/Alice",
                                         "https://member.example/alice"]
    assert profile_manager.sync_shared_profiles() == 0


@pytest.mark.parametrize("site, is_hub", [
    ("https://MEMBER.example/Hub/", True), ("https://member.example/hub", False)])
def test_only_the_exact_hub_address_gets_the_hub_key_step(monkeypatch, site, is_hub):
    import config
    asked = []
    creds = types.ModuleType("snap_creds")
    creds.get_site = lambda *_a: "synthetic-full-key"
    discovery = types.ModuleType("snap_discovery")
    discovery._provision_hub_backup_key = lambda *_a: asked.append("hub") or "k"
    discovery._provision_spoke_key = lambda *_a: asked.append("site") or "k"
    monkeypatch.setitem(sys.modules, "snap_creds", creds)
    monkeypatch.setitem(sys.modules, "snap_discovery", discovery)
    monkeypatch.setattr(config, "shared_cred", lambda name: {
        "hub_url": "https://member.example/Hub", "backup_hub_key": "b"}.get(name, ""))
    assert config.effective_backup_key({"site_url": site}) == "k"
    assert asked == ["hub" if is_hub else "site"]

# ===== SNAPSMACK EOF =====
