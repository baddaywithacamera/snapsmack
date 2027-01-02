"""The Linux page said a key was saved when it was only kept for the session.

# SNAPSMACK_EOF_HEADER
# Last non-empty line must be the Python SNAPSMACK EOF marker.
"""

import importlib.util
from pathlib import Path

import pytest


@pytest.fixture
def page():
    path = Path(__file__).resolve().parents[2] / "linux" / "coldsnap" / "app.py"
    spec = importlib.util.spec_from_file_location("coldsnap_linux_app", path)
    module = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(module)
    return module


@pytest.mark.parametrize("warning, said", [
    ("no credential vault", "Key not remembered: no credential vault"),
    ("", "Saved. Connection ready."),
])
def test_the_message_says_what_happened(page, monkeypatch, warning, said):
    def save(data):
        if warning:
            data["vault_warning"] = warning

    monkeypatch.setattr(page, "_reload_config", dict)
    monkeypatch.setattr(page.cfg_module, "save", save)
    answer = page.save_connection("https://one.test", "key")
    assert answer == {"ok": True, "message": said}
    assert page._host._config["api_key"] == "key"       # it still works now


# ===== SNAPSMACK EOF =====
