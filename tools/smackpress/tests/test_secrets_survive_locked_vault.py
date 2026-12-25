"""SS-1088: a SmackPress secret that cannot be opened is never lost or corrupted.

The settings pane fills the password field from config.get() and Save writes
the field back with config.set(). With no usable keychain the password is
sealed by the shared vault. When the vault was locked at load time, get()
returned the sealed text itself; after the vault unlocked, Save sealed that
text a second time and the stored password became the sealed text. Measured
on dev 4600315ca: "after Save, the password read back is: 'enc1:...'".

Everything here runs against a scratch database and a fixture vault; no real
keychain, vault or settings file is touched.

# SNAPSMACK_EOF_HEADER
# Last non-empty line must be the Python SNAPSMACK EOF marker.
"""

import importlib.util
import sys
from pathlib import Path

import pytest

CONFIG = Path(__file__).resolve().parents[1] / "smackpress" / "config.py"


class FixtureVault:
    """Stands in for snap_creds: seals by reversing, refuses while locked."""

    def __init__(self):
        self.locked = False

    def seal_local(self, value):
        if self.locked:
            raise RuntimeError("fixture vault locked")
        return "enc1:" + value[::-1]

    def open_local(self, blob):
        if self.locked:
            raise RuntimeError("fixture vault locked")
        return blob[len("enc1:"):][::-1]


class FixtureKeychain:
    """Stands in for keyring; can be made to fail on read."""

    def __init__(self):
        self.store = {}
        self.fail_reads = False
        self.writes = []

    def get_password(self, service, key):
        if self.fail_reads:
            raise RuntimeError("fixture keychain unavailable")
        return self.store.get(key)

    def set_password(self, service, key, value):
        self.writes.append((key, value))
        self.store[key] = value


@pytest.fixture
def cfg(tmp_path, monkeypatch):
    vault = FixtureVault()
    monkeypatch.setitem(sys.modules, "snap_creds", vault)
    monkeypatch.setitem(sys.modules, "keyring", None)      # no keychain at import
    spec = importlib.util.spec_from_file_location("smackpress_config_under_test", CONFIG)
    module = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(module)
    module.DB_DIR = tmp_path
    module.DB_PATH = tmp_path / "smackpress.db"
    module._vault = vault
    module.snap_connections = None                      # never the real shared profiles
    return module


def stored_row(cfg, key):
    with cfg._conn() as con:
        return con.execute("SELECT value FROM config WHERE key=?", (key,)).fetchone()["value"]


def test_the_original_save_no_longer_corrupts_the_password(cfg):
    cfg.set("wp_app_password", "real-app-pw")
    sealed = stored_row(cfg, "wp_app_password")
    assert sealed.startswith("enc1:") and cfg.get("wp_app_password") == "real-app-pw"

    cfg._vault.locked = True
    field = cfg.get("wp_app_password") or ""          # what the settings pane shows
    assert field == "", "a locked vault must not hand out the sealed text"
    assert "wp_app_password" in cfg.unreadable()

    cfg._vault.locked = False                          # unlocked later in the session
    cfg.set("wp_app_password", field.strip())          # the owner presses Save
    assert stored_row(cfg, "wp_app_password") == sealed
    assert cfg.get("wp_app_password") == "real-app-pw"


def test_sealed_text_is_never_sealed_again(cfg):
    cfg.set("snap_api_key", "real-key")
    sealed = stored_row(cfg, "snap_api_key")
    cfg.set("snap_api_key", sealed)
    assert stored_row(cfg, "snap_api_key") == sealed
    assert cfg.get("snap_api_key") == "real-key"


def test_a_readable_secret_can_still_be_cleared_on_purpose(cfg):
    cfg.set("ai_api_key", "real-ai-key")
    assert cfg.get("ai_api_key") == "real-ai-key"      # read, so it is known
    cfg.set("ai_api_key", "")
    assert stored_row(cfg, "ai_api_key") == ""
    assert cfg.get("ai_api_key") == ""


def test_a_new_value_replaces_an_unreadable_one(cfg):
    cfg.set("wp_app_password", "old-pw")
    cfg._vault.locked = True
    assert cfg.get("wp_app_password") == ""
    cfg._vault.locked = False
    cfg.set("wp_app_password", "new-pw")               # the owner typed a new one
    assert cfg.get("wp_app_password") == "new-pw"


def test_get_all_never_hands_out_sealed_text(cfg):
    cfg.set("wp_app_password", "real-app-pw")
    assert cfg.get_all()["wp_app_password"] == "real-app-pw"
    cfg._vault.locked = True
    assert cfg.get_all()["wp_app_password"] == ""


def test_an_unreadable_keychain_is_not_overwritten_with_nothing(cfg, monkeypatch):
    chain = FixtureKeychain()
    chain.store["wp_app_password"] = "kept-in-keychain"
    monkeypatch.setattr(cfg, "_keyring", chain)
    monkeypatch.setattr(cfg, "_keyring_ok", lambda: True)

    chain.fail_reads = True
    field = cfg.get("wp_app_password") or ""
    assert field == "" and "wp_app_password" in cfg.unreadable()
    cfg.set("wp_app_password", field)
    assert chain.writes == [], "an unknown value must not be written to the keychain"
    chain.fail_reads = False
    assert cfg.get("wp_app_password") == "kept-in-keychain"

def test_a_failed_keychain_read_still_uses_a_readable_database_copy(cfg, monkeypatch):
    """Codex 20647: the old get() fell back to the database when the keychain
    could not be asked. A legacy install may hold a usable sealed copy there.
    It is still read; the keychain's value stays unknown, so a blank save is
    refused and a real value still lands."""
    cfg.set("wp_app_password", "legacy-db-pw")          # no keychain yet: sealed in the DB
    sealed = stored_row(cfg, "wp_app_password")
    chain = FixtureKeychain()
    chain.store["wp_app_password"] = "newer-keychain-pw"
    monkeypatch.setattr(cfg, "_keyring", chain)
    monkeypatch.setattr(cfg, "_keyring_ok", lambda: True)

    chain.fail_reads = True
    assert cfg.get("wp_app_password") == "legacy-db-pw", "the readable fallback is used"
    assert "wp_app_password" in cfg.unreadable(), "the keychain value is still unknown"
    cfg.set("wp_app_password", "")
    assert chain.writes == [] and stored_row(cfg, "wp_app_password") == sealed, \
        "a blank save replaces neither the keychain nor the database copy"
    chain.fail_reads = False
    assert cfg.get("wp_app_password") == "newer-keychain-pw"


# ===== SNAPSMACK EOF =====
