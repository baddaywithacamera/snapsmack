"""SNAP HQ's title bar shows authorization only when something needs doing (SS-2175).

Sean, 25 Dec 2026: "can we get rid of the authorized message? doesn't have to
show all the time." PM ruling: hidden when authorized; shown in the grace
period and when restricted; Settings keeps its status line in every state.

Reuses the SS-2172 fixture: real Qt window, network calls replaced, the
owner's saved HQ settings kept out of it.

SNAPSMACK_EOF_HEADER: last non-empty line must be # ===== SNAPSMACK EOF =====
"""

import os
import sys

HERE = os.path.dirname(__file__)
if HERE not in sys.path:
    sys.path.insert(0, HERE)

from test_ss2172_hq_device_auth import (  # noqa: E402,F401  (hq is a fixture)
    _full, _grace, _lapsed, _settings, _spin, hq)


def _window(app, qt_main, calls):
    window = qt_main.Window()
    window.show()
    _spin(app, lambda: bool(calls.refresh), 2.0)
    _spin(app, lambda: False, 0.2)
    return window


def test_authorized_shows_nothing_in_the_title_bar(hq):
    app, qt_main, calls, state = hq
    state["decision"] = _grace()          # renewed by the start-up check-in
    window = _window(app, qt_main, calls)
    try:
        assert window.device_button.property("auth") == "full"
        assert not window.device_button.isVisible()
    finally:
        window.close()


def test_grace_period_is_shown(hq):
    app, qt_main, calls, state = hq
    state["decision"] = _grace()
    state["refresh"] = RuntimeError("timed out")      # stays in grace
    window = _window(app, qt_main, calls)
    try:
        assert window.device_button.isVisible()
        assert window.device_button.text().startswith("! GRACE PERIOD")
    finally:
        window.close()


def test_restricted_is_shown_with_the_way_to_fix_it(hq):
    app, qt_main, calls, state = hq
    state["refresh"] = _lapsed()          # site says: authorize again
    window = _window(app, qt_main, calls)
    try:
        assert window.device_button.isVisible()
        assert "open SETTINGS to authorize this computer" in window.device_button.text()
    finally:
        window.close()


def test_a_blocked_computer_is_shown(hq):
    # A 403 makes snap_device_auth drop the cached authorization, so the
    # signed copy then reads restricted.
    app, qt_main, calls, state = hq
    state["decision"] = _full()

    def blocked(version=""):
        calls.refresh.append(version)
        state["decision"] = {"status": "restricted", "authorized": False}
        raise RuntimeError("This device is blocked.")

    qt_main.snap_device_auth.refresh = blocked
    window = _window(app, qt_main, calls)
    try:
        assert window.device_button.isVisible()
        assert "This device is blocked." in window.device_button.text()
    finally:
        window.close()


def test_offline_while_authorized_stays_quiet(hq):
    app, qt_main, calls, state = hq
    state["decision"] = _full()
    state["refresh"] = RuntimeError("timed out")
    window = _window(app, qt_main, calls)
    try:
        assert not window.device_button.isVisible()
    finally:
        window.close()


def test_settings_still_shows_authorized(hq, monkeypatch):
    app, qt_main, calls, state = hq
    state["decision"] = _full()
    dialog = _settings(qt_main, monkeypatch, {})
    try:
        dialog.show()
        _spin(app, lambda: False, 0.1)
        assert dialog.device_status.isVisible()
        assert "AUTHORIZED" in dialog.device_status.text()
    finally:
        dialog.close()

# ===== SNAPSMACK EOF =====
