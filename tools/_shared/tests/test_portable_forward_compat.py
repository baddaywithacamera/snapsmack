"""
An older build must not crash on a profile written by a newer one (PM 16313).

On 24 Sep the shared site settings gained named prompts. FLKR FCKR 0.7.26 and
UNZUCKER 0.7.40 were built before that, and their copy of validate_portable
refused any key it did not know, so both crashed at launch on Sean's profiles.

What has to hold now:
  * an unknown portable key is kept, untouched, instead of raising;
  * it survives a profile being loaded and saved back by this build, so an old
    tool never erases a newer tool's setting;
  * the keys this build DOES know are checked exactly as strictly as before;
  * a machine-local setting in the portable set is still refused, because
    portable values go to the hub and local paths never do.

Runs against a throwaway SNAPSMACK_HOME, set before the modules are imported.

# SNAPSMACK_EOF_HEADER
# Last non-empty line must be the Python SNAPSMACK EOF marker.
"""

import json
import os
import sys
import tempfile

_TMP = tempfile.mkdtemp(prefix="snap-portable-fwd-")
os.environ["SNAPSMACK_HOME"] = _TMP

sys.path.insert(0, os.path.dirname(os.path.dirname(os.path.abspath(__file__))))

import snap_profiles as P  # noqa: E402
import snap_site_settings as S  # noqa: E402

FUTURE = {"future_setting": {"mode": "x", "n": 3}, "another_new_one": "kept"}


def test_unknown_keys_are_kept_not_refused():
    value = S.validate_portable(dict(FUTURE, jpeg_quality=90))
    assert value["future_setting"] == {"mode": "x", "n": 3}
    assert value["another_new_one"] == "kept"
    assert value["jpeg_quality"] == 90
    # and normalising twice changes nothing
    assert S.validate_portable(value) == value


def test_known_keys_stay_strict_alongside_unknown_ones():
    for bad in ({"jpeg_quality": 101}, {"max_long_edge": 10}, {"export_sharpen": "max"},
                {"prompt_presets": "not an object"}):
        try:
            S.validate_portable(dict(FUTURE, **bad))
        except ValueError:
            continue
        raise AssertionError(f"accepted a bad known value: {bad}")


def test_machine_local_settings_are_still_refused():
    try:
        S.validate_portable(dict(FUTURE, handoff_dir="C:/must/not/travel"))
    except ValueError as exc:
        assert "handoff_dir" in str(exc)
    else:
        raise AssertionError("a machine-local path was accepted as portable")


def test_any_reserved_local_name_is_refused_even_if_unknown():
    # A FUTURE machine-local setting this build has never heard of must still
    # never be treated as portable, or it would be sent to the hub.
    for name in ("local_cache_dir", "local_future_thing"):
        try:
            S.validate_portable(dict(FUTURE, **{name: "C:/a/path"}))
        except ValueError as exc:
            assert name in str(exc)
        else:
            raise AssertionError(f"reserved local name {name} was accepted as portable")


def test_no_portable_setting_uses_the_reserved_local_prefix():
    assert not [k for k in S.PORTABLE_DEFAULTS if k.startswith(S.LOCAL_PREFIX)]


def test_profile_from_a_newer_tool_loads_and_saves_back_intact():
    site = "https://newer-tool.example"
    P.save({"name": "Newer", "site_url": site,
            "portable": dict(FUTURE, prompt_presets={"Default": "x"})})
    path = os.path.join(_TMP, "shared_library", "profiles", "newer-tool.example.json")
    if not os.path.isfile(path):  # locate it however snap_home lays the store out
        path = P._path_for_site(site)
    # Every read path must load it; the crash was in list_profiles().
    names = [p.get("name") for p in P.list_profiles()]
    assert "Newer" in names, names
    loaded = P.load_by_site(site)
    assert loaded["portable"]["future_setting"] == {"mode": "x", "n": 3}
    # This build saves it back; the newer tool's settings must still be on disk.
    P.save(loaded)
    with open(path, encoding="utf-8") as handle:
        on_disk = json.load(handle)["portable"]
    assert on_disk["future_setting"] == {"mode": "x", "n": 3}, on_disk
    assert on_disk["another_new_one"] == "kept", on_disk
    assert on_disk["prompt_presets"] == {"Default": "x"}, on_disk


if __name__ == "__main__":
    test_unknown_keys_are_kept_not_refused()
    test_known_keys_stay_strict_alongside_unknown_ones()
    test_machine_local_settings_are_still_refused()
    test_any_reserved_local_name_is_refused_even_if_unknown()
    test_no_portable_setting_uses_the_reserved_local_prefix()
    test_profile_from_a_newer_tool_loads_and_saves_back_intact()
    print("portable forward-compatibility: 6 checks PASS")

# ===== SNAPSMACK EOF =====
