"""SS-1115: COLD SNAP parity UI uses only scratch settings and credentials.

# SNAPSMACK_EOF_HEADER
# Last non-empty line must be the canonical Python EOF marker.
"""

from pathlib import Path

import pytest

from parity_capture import isolated_settings


def test_parity_routes_settings_and_skips_machine_vault(monkeypatch, tmp_path):
    import config
    import profile_manager
    import snap_creds
    import snap_vault
    from coldsnap_qt import block_tray, body_editor, cold_storage, main_window, mode_take

    modules = (block_tray, body_editor, cold_storage, main_window, mode_take)
    original_factories = tuple(module.QSettings for module in modules)
    original_profiles = profile_manager.PROFILES_DIR
    original_resolve = config._resolve
    scratch = tmp_path / "scratch"
    monkeypatch.setenv("SNAPSMACK_HOME", str(scratch))

    def calls_real_storage(*args, **kwargs):
        pytest.fail("Parity UI tried to use non-fixture storage")

    for name in ("init", "keychain_available", "unlock_with_machine_key"):
        monkeypatch.setattr(snap_vault, name, calls_real_storage)
    monkeypatch.setattr(config, "_base_dir", calls_real_storage)

    with isolated_settings(scratch):
        for module in modules:
            for app in ("COLD SNAP", "ColdSnap"):
                preferences = module.QSettings("SnapSmack", app)
                assert Path(preferences.fileName()).resolve().is_relative_to(scratch)
                preferences.setValue(module.__name__, 1)
                preferences.sync()
                assert preferences.value(module.__name__, type=int) == 1

        snap_creds.init()
        assert snap_vault.is_unlocked() is False
        for path in (
            config._config_path(),
            config._prompts_path(),
            profile_manager._profile_path("fixture"),
            profile_manager._site_modes_path(),
            snap_creds._store_path(),
            snap_vault._meta_path(),
            snap_vault._dpapi_path(),
        ):
            assert Path(path).resolve().is_relative_to(scratch)

    assert tuple(module.QSettings for module in modules) == original_factories
    assert profile_manager.PROFILES_DIR == original_profiles
    assert config._resolve is original_resolve


def test_parity_rejects_home_outside_scratch(monkeypatch, tmp_path):
    outside = tmp_path / "outside"
    monkeypatch.setenv("SNAPSMACK_HOME", str(outside))
    with pytest.raises(RuntimeError, match="scratch SNAPSMACK_HOME"):
        with isolated_settings(tmp_path / "scratch"):
            pytest.fail("Parity accepted a home outside the scratch directory")
    assert not outside.exists()


# ===== SNAPSMACK EOF =====
