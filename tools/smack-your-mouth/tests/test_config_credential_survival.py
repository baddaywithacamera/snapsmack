"""Keep SMACK YOUR MOUTH credentials through a settings save.

# SNAPSMACK_EOF_HEADER
# Last non-empty line is the canonical Python SNAPSMACK EOF marker.
"""

import configparser
import importlib.util
from pathlib import Path

import pytest


@pytest.fixture
def settings(tmp_path, monkeypatch):
    monkeypatch.setenv("SNAPSMACK_HOME", str(tmp_path / "home"))
    config_path = tmp_path / "config.ini"
    source = Path(__file__).resolve().parents[1] / "config.py"
    spec = importlib.util.spec_from_file_location("mouth_credential_config", source)
    module = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(module)
    monkeypatch.setattr(module, "_config_path", lambda: str(config_path))
    monkeypatch.setattr(module, "_shared_creds", lambda: None)
    return module, config_path


def test_unrelated_save_keeps_key_and_explicit_clear_still_works(settings):
    module, _ = settings
    module.save({"api_key": "fixture", "url": "https://example.test"})
    module.save({"reply_author": "Editor"})
    assert module.load()["api_key"] == "fixture"
    assert module.load()["url"] == "https://example.test"
    module.save({"api_key": ""})
    assert module.load()["api_key"] == ""
    assert module.load()["secrets_unreadable"] == []


def test_unreadable_legacy_key_survives_load_change_save(settings):
    module, config_path = settings
    config_path.write_text("[auth]\napi_key = !!!\n", encoding="utf-8")
    loaded = module.load()
    assert loaded["api_key"] == ""
    assert loaded["secrets_unreadable"] == ["api_key"]
    loaded["reply_author"] = "Editor"
    module.save(loaded)
    stored = configparser.ConfigParser()
    stored.read(config_path)
    assert stored["auth"]["api_key"] == "!!!"
    assert module.load()["reply_author"] == "Editor"


# ===== SNAPSMACK EOF =====
