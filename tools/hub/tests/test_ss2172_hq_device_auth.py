"""SNAP HQ keeps this computer authorized again (SS-2172).

When HQ moved to Qt (0.7.705D, 12 Sep 2026) the Tk Settings card DEVICE
AUTHORIZATION -- AUTHORIZE THIS COMPUTER, CHECK NOW and the status line -- was
not carried over, and nothing else in the Qt window called snap_device_auth.
The owner's signed authorization was last renewed on 7 Sep, ran out on 7 Dec,
left its grace window on 21 Dec, and SNAP SLAPPER opened restricted.

These tests drive the real Qt window and Settings dialog. Only the three
network calls in snap_device_auth (and the session username) are replaced, so
nothing here talks to a site.

SNAPSMACK_EOF_HEADER: last non-empty line must be # ===== SNAPSMACK EOF =====
"""

import os
import sys
import time

HUB = os.path.abspath(os.path.join(os.path.dirname(__file__), ".."))
for p in (HUB, os.path.join(HUB, "..", "_shared")):
    if p not in sys.path:
        sys.path.insert(0, p)
os.environ.setdefault("QT_QPA_PLATFORM", "offscreen")

import pytest


NOW = int(time.time())
SITE = "https://example.test"


def _full(expires=NOW + 60 * 86400):
    return {"status": "full", "authorized": True, "site_url": SITE,
            "payload": {"expires_at": expires, "grace_ends_at": expires + 14 * 86400}}


def _grace():
    return {"status": "grace", "authorized": True, "site_url": SITE,
            "payload": {"expires_at": NOW - 86400, "grace_ends_at": NOW + 13 * 86400}}


def _lapsed():
    # What the owner's PC held on 26 Dec: signed, valid, past grace.
    return {"status": "restricted", "authorized": False, "site_url": SITE,
            "payload": {"expires_at": NOW - 19 * 86400, "grace_ends_at": NOW - 5 * 86400}}


class Calls:
    def __init__(self):
        self.refresh, self.enroll = [], []


@pytest.fixture
def hq(monkeypatch, tmp_path):
    monkeypatch.setenv("APPDATA", str(tmp_path / "appdata"))
    from PySide6.QtWidgets import QApplication
    import qt_main
    app = QApplication.instance() or QApplication([])
    calls = Calls()
    state = {"decision": _lapsed(), "refresh": _full(), "enroll": _full()}

    def refresh(version=""):
        calls.refresh.append(version)
        if isinstance(state["refresh"], Exception):
            raise state["refresh"]
        state["decision"] = state["refresh"]
        return state["refresh"]

    def enroll(site, key, user, password, code, version=""):
        calls.enroll.append((site, key, user, password, code, version))
        state["decision"] = state["enroll"]
        return state["enroll"]

    monkeypatch.setattr(qt_main.snap_device_auth, "decision", lambda *a, **k: state["decision"])
    monkeypatch.setattr(qt_main.snap_device_auth, "refresh", refresh)
    monkeypatch.setattr(qt_main.snap_device_auth, "enroll", enroll)
    monkeypatch.setattr(qt_main.snap_session_gate, "load",
                        lambda: type("S", (), {"username": "owner"})())
    # The window saves its size and position on close. Keep that out of the
    # owner's real SNAP HQ settings.
    from PySide6.QtCore import QSettings
    scratch = QSettings("SnapSmack", "SNAP HQ SS-2172 Test"); scratch.clear()
    monkeypatch.setattr(qt_main, "QSettings", lambda *a, **k: QSettings("SnapSmack", "SNAP HQ SS-2172 Test"))
    yield app, qt_main, calls, state
    scratch.clear(); scratch.sync()


def _spin(app, until, seconds=5.0):
    deadline = time.monotonic() + seconds
    while time.monotonic() < deadline:
        app.processEvents()
        if until():
            return True
        time.sleep(0.01)
    return until()


def test_hq_checks_in_at_start_and_shows_the_renewed_term(hq):
    app, qt_main, calls, state = hq
    state["decision"] = _grace()
    window = qt_main.Window()
    try:
        assert _spin(app, lambda: "AUTHORIZED" in window.device_button.text())
        assert calls.refresh == [qt_main.core.BUILD_VERSION]
        assert window.device_button.property("auth") == "full"
    finally:
        window.close()


def test_a_lapsed_computer_is_told_to_authorize_in_settings(hq):
    app, qt_main, calls, state = hq
    lapsed = _lapsed()
    state["refresh"] = dict(lapsed)      # the site answers renew_required: still past grace
    window = qt_main.Window()
    try:
        assert _spin(app, lambda: bool(calls.refresh))
        _spin(app, lambda: False, 0.2)
        text = window.device_button.text()
        assert text.startswith("RESTRICTED")
        assert "open SETTINGS to authorize this computer" in text
        assert window.device_button.property("auth") == "restricted"
    finally:
        window.close()


def test_a_never_authorized_computer_does_not_call_any_site(hq):
    app, qt_main, calls, state = hq
    state["decision"] = {"status": "restricted", "authorized": False, "error": "no entitlement"}
    window = qt_main.Window()
    try:
        _spin(app, lambda: False, 0.3)
        assert calls.refresh == []
        assert "open SETTINGS to authorize this computer" in window.device_button.text()
    finally:
        window.close()


def test_offline_keeps_the_signed_verdict_and_says_why(hq):
    app, qt_main, calls, state = hq
    state["decision"] = _grace()
    state["refresh"] = RuntimeError("timed out")
    window = qt_main.Window()
    try:
        assert _spin(app, lambda: "check failed" in window.device_button.text())
        text = window.device_button.text()
        assert text.startswith("! GRACE PERIOD")
        assert "check failed: timed out" in text
    finally:
        window.close()


def test_the_header_status_opens_settings(hq, monkeypatch):
    app, qt_main, calls, state = hq
    opened = []

    class FakeSettings:
        def __init__(self, settings, parent=None):
            opened.append(parent)

        def exec(self):
            return 0

    window = qt_main.Window()
    try:
        monkeypatch.setattr(qt_main, "SettingsDialog", FakeSettings)
        window.device_button.click()
        assert opened == [window]
    finally:
        window.close()


def _settings(qt_main, monkeypatch, creds):
    monkeypatch.setattr(qt_main.snap_creds, "get", lambda key, default="": creds.get(key, default))
    return qt_main.SettingsDialog(qt_main.QSettings())


def test_settings_has_the_authorization_card(hq, monkeypatch):
    app, qt_main, calls, state = hq
    dialog = _settings(qt_main, monkeypatch, {"hub_url": "https://hub.test"})
    try:
        assert dialog.authorize_button.text() == "AUTHORIZE THIS COMPUTER"
        assert dialog.check_button.text() == "CHECK NOW"
        # The site the signed authorization came from wins over the hub URL.
        assert dialog.device_site.text() == SITE
        assert dialog.device_status.text().startswith("RESTRICTED")
    finally:
        dialog.close()


def test_authorize_this_computer_enrolls_with_a_fresh_password_and_code(hq, monkeypatch):
    app, qt_main, calls, state = hq
    from PySide6.QtWidgets import QDialog
    prompts = []

    class FakePrompt:
        def __init__(self, site, username, parent=None):
            prompts.append((site, username))

        def exec(self):
            return QDialog.Accepted

        def values(self):
            return "owner", "pw", "123456"

    monkeypatch.setattr(qt_main, "StepUpDialog", FakePrompt)
    dialog = _settings(qt_main, monkeypatch, {"hub_url": "https://hub.test", "hub_key": "HK"})
    try:
        dialog.authorize_button.click()
        assert _spin(app, lambda: "AUTHORIZED" in dialog.device_status.text())
        assert prompts == [(SITE, "owner")]
        assert calls.enroll == [(SITE, "HK", "owner", "pw", "123456", qt_main.core.BUILD_VERSION)]
        assert dialog.authorize_button.isEnabled() and dialog.check_button.isEnabled()
    finally:
        dialog.close()


def test_cancelling_the_prompt_sends_nothing(hq, monkeypatch):
    app, qt_main, calls, state = hq

    class FakePrompt:
        def __init__(self, *a, **k):
            pass

        def exec(self):
            return 0

    monkeypatch.setattr(qt_main, "StepUpDialog", FakePrompt)
    dialog = _settings(qt_main, monkeypatch, {"hub_key": "HK"})
    try:
        dialog.authorize_button.click()
        _spin(app, lambda: False, 0.2)
        assert calls.enroll == []
    finally:
        dialog.close()


def test_authorize_needs_the_site_and_hub_key_first(hq, monkeypatch):
    app, qt_main, calls, state = hq
    warned = []
    monkeypatch.setattr(qt_main.QMessageBox, "warning",
                        staticmethod(lambda parent, title, text: warned.append(text)))
    dialog = _settings(qt_main, monkeypatch, {})
    try:
        dialog.authorize_button.click()
        _spin(app, lambda: False, 0.2)
        assert warned == ["Enter the CMS site and save its Hub API key first."]
        assert calls.enroll == []
    finally:
        dialog.close()


def test_check_now_checks_in_and_reports_a_failure(hq, monkeypatch):
    app, qt_main, calls, state = hq
    dialog = _settings(qt_main, monkeypatch, {})
    try:
        dialog.check_button.click()
        assert _spin(app, lambda: "AUTHORIZED" in dialog.device_status.text())
        state["refresh"] = RuntimeError("This device is blocked.")
        dialog.check_button.click()
        assert _spin(app, lambda: "check failed" in dialog.device_status.text())
        assert "check failed: This device is blocked." in dialog.device_status.text()
        assert len(calls.refresh) == 2
    finally:
        dialog.close()


def test_the_prompt_requires_all_three_fields(hq):
    app, qt_main, calls, state = hq
    prompt = qt_main.StepUpDialog(SITE, "owner")
    try:
        assert prompt.password.echoMode() == prompt.password.EchoMode.Password
        prompt.password.setText("pw")
        prompt._submit()
        assert prompt.result() != 1
        assert prompt.error.text() == "Username, password and code are all required."
        prompt.code.setText("123456")
        prompt._submit()
        assert prompt.result() == 1
        assert prompt.values() == ("owner", "pw", "123456")
    finally:
        prompt.close()


def test_status_wording_matches_the_tk_hq_it_replaces(hq):
    app, qt_main, calls, state = hq
    expires = 1796666067
    assert qt_main.device_auth_text(_full(expires))[0].endswith(
        "AUTHORIZED \u00b7 renew by " + __import__("datetime").datetime.fromtimestamp(expires).strftime("%Y-%m-%d"))
    assert qt_main.device_auth_text(_lapsed()) == (
        "RESTRICTED \u00b7 SNAP SLAPPER opens and exports only", "restricted")
    assert qt_main.device_auth_text(None)[1] == "restricted"


def test_non_numeric_or_missing_expiry_shows_restricted_and_opens_hq(hq):
    """SS-2174: malformed or missing expiry must not raise or block HQ opening."""
    app, qt_main, calls, state = hq
    restricted = ("RESTRICTED \u00b7 SNAP SLAPPER opens and exports only", "restricted")
    assert qt_main.device_auth_text({"status": "full", "payload": {"expires_at": "bad"}}) == restricted
    assert qt_main.device_auth_text({"status": "full", "payload": {}}) == restricted
    assert qt_main.device_auth_text({"status": "grace", "payload": {"grace_ends_at": None}}) == restricted

    state["current"] = {"status": "full", "payload": {"expires_at": "not-a-number"}}
    win = qt_main.Window()
    try:
        app.processEvents()
        assert win.device_button.text().startswith(restricted[0])
        assert win.device_button.property("auth") == "restricted"
    finally:
        win.close()


def test_hq_version_moves_forward():
    import re
    source = open(os.path.join(HUB, "main.py"), encoding="utf-8").read()
    match = re.search(r'^BUILD_VERSION = "(\d+)\.(\d+)\.(\d+)"$', source, re.M)
    assert match and tuple(map(int, match.groups())) >= (0, 7, 64)

# ===== SNAPSMACK EOF =====
