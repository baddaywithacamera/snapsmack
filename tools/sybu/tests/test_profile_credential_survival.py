"""SYBU must report if a shared profile key is temporarily unreadable.

# SNAPSMACK_EOF_HEADER
# Last non-empty line is the canonical Python SNAPSMACK EOF marker.
"""

import importlib.util
from pathlib import Path


def test_shared_profile_identifies_unreadable_key_without_overwriting_it(tmp_path, monkeypatch):
    monkeypatch.setenv("SNAPSMACK_HOME", str(tmp_path / "home"))
    source = Path(__file__).resolve().parents[1] / "profile_manager.py"
    spec = importlib.util.spec_from_file_location("sybu_credential_profile", source)
    profiles = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(profiles)
    legacy = tmp_path / "legacy"
    monkeypatch.setattr(profiles, "LEGACY_PROFILES_DIR", str(legacy))
    monkeypatch.setattr(profiles, "_MIGRATION_MARKER", str(legacy / "migrated"))

    shared = profiles._shared()
    creds = shared.snap_creds
    stored = {}
    locked = False

    def get_site(site, field):
        return "" if locked else stored.get(creds.site_secret_name(site, field), "")

    def set_site(site, field, value):
        stored[creds.site_secret_name(site, field)] = value

    monkeypatch.setattr(creds, "get_site", get_site)
    monkeypatch.setattr(creds, "set_site", set_site)
    monkeypatch.setattr(creds, "has", stored.__contains__)
    site = "https://example.test"
    profiles.save_profile({"name": "Fixture", "url": site})
    assert "secrets_unreadable" not in profiles.load_profile("Fixture")

    profiles.save_profile({"name": "Fixture", "url": site, "api_key": "fixture-key"})
    assert profiles.load_profile("Fixture")["api_key"] == "fixture-key"
    locked = True
    opened = profiles.load_profile("Fixture")
    assert opened["api_key"] == ""
    assert opened["secrets_unreadable"] == ["api_key"]
    opened["default_album"] = "New album"
    profiles.save_profile(opened)

    locked = False
    after = profiles.load_profile("Fixture")
    assert after["api_key"] == "fixture-key"
    assert after["default_album"] == "New album"
    assert "secrets_unreadable" not in after


# ===== SNAPSMACK EOF =====
