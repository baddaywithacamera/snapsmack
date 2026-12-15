# SNAPSMACK_EOF_HEADER: this file must end with the canonical Python EOF marker.
"""A refresh that brings nothing back must not reset prompts or sizes (SS-1974)."""

import os
import sys
from types import SimpleNamespace

import pytest

sys.path.insert(0, os.path.abspath(os.path.join(os.path.dirname(__file__), "..")))
import snap_settings_sync as sync
import snap_site_settings

SAVED = snap_site_settings.validate_portable({
    "prompt": "my own words", "prompt_presets": {"Cars": "badges and rust"},
    "max_long_edge": 3000, "jpeg_quality": 91})


def refresh(monkeypatch, answer):
    profiles = [{"site_url": "https://a.test", "portable": dict(SAVED)},
                {"site_url": "https://b.test", "portable": dict(SAVED)}]
    stored = []
    monkeypatch.setattr(sync, "_connection", lambda: ("https://hub.test", "fixture"))
    monkeypatch.setattr(sync.requests, "get", lambda *a, **k: SimpleNamespace(
        raise_for_status=lambda: None, json=lambda: answer))
    monkeypatch.setattr(sync.snap_profiles, "list_profiles", lambda: profiles)
    monkeypatch.setattr(sync.snap_profiles, "save", lambda p: stored.append(p))
    return profiles, stored


@pytest.mark.parametrize("answer", [
    {}, {"portable_sites": []}, {"portable_sites": {}}, {"portable_sites": None},
    {"portable_sites": {"https://a.test": {}}},
    {"portable_sites": {"https://a.test": {"settings": {}}}},
    {"portable_sites": {"https://other.test": {"settings": {"jpeg_quality": 50}}}},
])
def test_an_empty_answer_changes_nothing_and_says_so(monkeypatch, answer):
    profiles, stored = refresh(monkeypatch, answer)
    with pytest.raises(sync.SyncError, match="nothing was changed"):
        sync.refresh_all()
    assert stored == []
    assert [p["portable"] for p in profiles] == [SAVED, SAVED]


def test_only_the_site_and_settings_the_hub_sent_are_changed(monkeypatch):
    profiles, stored = refresh(monkeypatch, {"portable_sites": {
        "https://a.test": {"settings": {"jpeg_quality": 80}, "updated_at": "now"}}})
    assert sync.refresh_all()["sites"] == ["https://a.test"]
    assert [p["site_url"] for p in stored] == ["https://a.test"]
    assert profiles[0]["portable"] == {**SAVED, "jpeg_quality": 80}
    assert profiles[1]["portable"] == SAVED
# ===== SNAPSMACK EOF =====
