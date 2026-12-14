"""A stored credential survives a configuration write it had nothing to do with.

SS-1088. Codex 13217, on the released 1015D checkout: in SYBU, a sealed
password and API key read back correctly while the vault was open; with the
vault locked they came back EMPTY with no flag raised, an unrelated UI
preference was saved, and both were EMPTY on disk afterwards.

This is the same fault COLD SNAP had (SS-1084), and the repair is COLD SNAP's,
copied (d4e1df79, with the SS-1087 reader from d8aeb314). These tests are
COLD SNAP's tests/test_config_credentials_survive.py adapted to SYBU's two
secrets (SYBU has no SMACKPRESS key and no BIGGIE editor face), plus the
locked-vault case exactly as Codex reproduced it: the shared store is present
and open_local() raises.

EVERY TEST HERE USES A SCRATCH SNAPSMACK_HOME. Nothing touches the real
configuration, which holds live credentials for a running fleet.

Run:  .python-build/python.exe -m pytest tools/sybu/tests -q

# SNAPSMACK_EOF_HEADER
# Last non-empty line must be the Python SNAPSMACK EOF marker.
"""

import configparser
import os
import sys

BASE = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
if BASE not in sys.path:
    sys.path.insert(0, BASE)
SHARED = os.path.join(os.path.dirname(BASE), "_shared")
if SHARED not in sys.path:
    sys.path.insert(0, SHARED)

import pytest  # noqa: E402

SECRETS = ("password", "api_key")
STORED = {
    "password": "a-real-password",
    "api_key": "KEY-abc123-sybu",
}


def _fresh_config_module():
    """Import THIS tool's config.py, never a sibling's that a previous test
    left in sys.modules under the same bare name."""
    for mod in ("snap_home", "config"):
        sys.modules.pop(mod, None)
    if sys.path[0] != BASE:
        sys.path.insert(0, BASE)
    import config as cfg_module
    assert os.path.dirname(os.path.abspath(cfg_module.__file__)) == BASE, cfg_module.__file__
    return cfg_module


@pytest.fixture(autouse=True)
def _never_the_real_install(tmp_path, monkeypatch):
    """Every test gets a scratch SNAPSMACK_HOME whether it asks or not
    (COLD SNAP learned this the hard way: one test that did not ask overwrote
    the owner's real connection)."""
    monkeypatch.setenv("SNAPSMACK_HOME", str(tmp_path / "scratch-home"))
    for mod in ("snap_home", "config"):
        sys.modules.pop(mod, None)
    yield
    for mod in ("snap_home", "config"):
        sys.modules.pop(mod, None)


@pytest.fixture()
def cfg(tmp_path, monkeypatch):
    """A scratch home with a configuration holding both credentials."""
    monkeypatch.setenv("SNAPSMACK_HOME", str(tmp_path))
    cfg_module = _fresh_config_module()
    assert str(tmp_path) in os.path.abspath(cfg_module._config_path()), (
        "config path is not inside the scratch home: " + cfg_module._config_path())
    cfg_module.save(dict(STORED, url="https://example.test", username="sean",
                         remember=True))
    return cfg_module


def raw_auth(cfg_module):
    """What is actually on disk, unopened."""
    parser = configparser.ConfigParser()
    parser.read(cfg_module._config_path())
    return {k: parser.get("auth", k, fallback="") for k in SECRETS}


def break_the_vault(cfg_module, monkeypatch):
    """The shared store cannot be imported at all."""
    monkeypatch.setattr(cfg_module, "_shared_creds", lambda: None)


def lock_the_vault(cfg_module, monkeypatch):
    """Codex 13217: the store is there, and opening a sealed value raises."""
    real = cfg_module._shared_creds()
    assert real is not None, "the shared store is not importable in this test run"

    class Locked:
        LegacyCredentialDecodeError = real.LegacyCredentialDecodeError

        def seal_local(self, _value):
            raise RuntimeError("vault locked")

        def open_local(self, _value):
            raise RuntimeError("vault locked")

        def apply_shared(self, data):
            pass

        def push_shared(self, data):
            pass

    locked = Locked()
    monkeypatch.setattr(cfg_module, "_shared_creds", lambda: locked)


# -- the fixture itself has to be worth something -------------------------

def test_the_credentials_start_out_sealed_on_disk(cfg):
    on_disk = raw_auth(cfg)
    for key in SECRETS:
        assert on_disk[key], "%s was not stored at all" % key
        assert on_disk[key] != STORED[key], "%s was stored in the clear" % key


def test_they_read_back_when_the_vault_works(cfg):
    data = cfg.load()
    for key in SECRETS:
        assert data[key] == STORED[key]


# -- a failed read is distinguishable from an absent secret ---------------

@pytest.mark.parametrize("how", ["broken", "locked"])
def test_load_says_which_secrets_it_could_not_open(cfg, monkeypatch, how):
    (break_the_vault if how == "broken" else lock_the_vault)(cfg, monkeypatch)
    data = cfg.load()
    unreadable = data.get("secrets_unreadable")
    assert unreadable, "load() reported nothing unreadable while returning empties"
    for key in SECRETS:
        assert data[key] == ""
        assert key in unreadable, "%s came back empty and was not reported" % key


def test_an_absent_secret_is_not_reported_as_unreadable(tmp_path, monkeypatch):
    monkeypatch.setenv("SNAPSMACK_HOME", str(tmp_path / "fresh"))
    cfg_module = _fresh_config_module()
    data = cfg_module.load()
    assert data.get("secrets_unreadable") in (None, [], ())


# -- a write must not erase what a read could not see ---------------------

@pytest.mark.parametrize("how", ["broken", "locked"])
def test_an_unrelated_preference_save_does_not_destroy_the_credentials(cfg, monkeypatch, how):
    """THE REPORTED FAULT (Codex 13217): load, change one UI preference, save."""
    before = raw_auth(cfg)
    (break_the_vault if how == "broken" else lock_the_vault)(cfg, monkeypatch)
    data = cfg.load()
    data["post_as_grams"] = True
    cfg.save(data)
    after = raw_auth(cfg)
    for key in SECRETS:
        assert after[key] == before[key], (
            "%s was overwritten by a write that never meant to touch it" % key)


def test_an_empty_value_never_replaces_a_stored_one(cfg):
    before = raw_auth(cfg)
    data = cfg.load()
    data["api_key"] = ""
    cfg.save(data)
    assert raw_auth(cfg)["api_key"] == before["api_key"]


def test_a_deliberate_change_still_lands(cfg):
    data = cfg.load()
    data["api_key"] = "KEY-replaced-on-purpose"
    cfg.save(data)
    assert cfg.load()["api_key"] == "KEY-replaced-on-purpose"


def test_forgetting_the_password_still_works(cfg):
    """Unchecking "remember" is the explicit instruction to stop storing it."""
    data = cfg.load()
    data["remember"] = False
    cfg.save(data)
    assert raw_auth(cfg)["password"] == ""


def test_a_sealing_failure_does_not_erase_either(cfg, monkeypatch):
    before = raw_auth(cfg)
    data = cfg.load()

    def boom(_value):
        raise RuntimeError("vault locked")
    monkeypatch.setattr(cfg, "_seal_secret", boom)
    data["last_image_folder"] = "D:/photos"
    cfg.save(data)
    after = raw_auth(cfg)
    for key in SECRETS:
        assert after[key] == before[key], "%s was erased when sealing failed" % key


def test_the_unsealable_write_is_reported_not_swallowed(cfg, monkeypatch):
    data = cfg.load()

    def boom(_value):
        raise RuntimeError("vault locked")
    monkeypatch.setattr(cfg, "_seal_secret", boom)
    data["api_key"] = "KEY-new-value"
    cfg.save(data)
    assert data.get("vault_warning"), "a failed credential write reported nothing"


def test_the_rest_of_the_configuration_still_saves(cfg, monkeypatch):
    lock_the_vault(cfg, monkeypatch)
    data = cfg.load()
    data["last_image_folder"] = "D:/photos"
    data["default_category"] = "textures"
    data["post_as_grams"] = True
    cfg.save(data)
    again = cfg.load()
    assert again["last_image_folder"] == "D:/photos"
    assert again["default_category"] == "textures"
    assert again["post_as_grams"] is True


def test_a_caller_that_omits_remember_does_not_lose_the_password(cfg):
    before = raw_auth(cfg)
    cfg.save({"url": "https://example.test", "api_key": "KEY-abc123-sybu"})
    assert raw_auth(cfg)["password"] == before["password"]
    parser = configparser.ConfigParser()
    parser.read(cfg._config_path())
    assert parser.getboolean("auth", "remember") is True, "remember was reset beside the kept password"


def test_an_explicit_remember_false_still_forgets_it(cfg):
    data = cfg.load()
    data["remember"] = False
    cfg.save(data)
    assert raw_auth(cfg)["password"] == ""


# -- SS-1091: partial saves and explicit password forgetting ---------------

def raw_username(cfg_module):
    parser = configparser.ConfigParser()
    parser.read(cfg_module._config_path())
    return parser.get("auth", "username", fallback="")


def test_an_unrelated_partial_save_keeps_the_username(cfg):
    """Codex 13235: save({'win_maximized': True}) erased the username."""
    assert raw_username(cfg) == "sean"
    cfg.save({"win_maximized": True})
    assert raw_username(cfg) == "sean"


def test_a_full_unrelated_save_keeps_the_username(cfg, monkeypatch):
    lock_the_vault(cfg, monkeypatch)
    data = cfg.load()
    data["post_as_grams"] = True
    cfg.save(data)
    assert raw_username(cfg) == "sean"


def test_unticking_remember_clears_only_the_password(cfg):
    before = cfg.load()
    cfg.save({"remember": False})
    after = cfg.load()
    assert after == {**before, "remember": False, "password": ""}


@pytest.mark.parametrize("field", [
    "username", "default_category", "default_album", "last_image_folder",
    "last_manifest_file", "copyright_text",
])
def test_partial_save_preserves_field_and_explicit_clear_still_works(cfg, field):
    cfg.save({field: "remembered"})
    cfg.save({"win_maximized": True})
    assert cfg.load()[field] == "remembered"
    cfg.save({field: ""})
    assert cfg.load()[field] == ""


def test_a_new_username_still_lands(cfg):
    data = cfg.load()
    data["username"] = "someone-else"
    cfg.save(data)
    assert raw_username(cfg) == "someone-else"

# ===== SNAPSMACK EOF =====
