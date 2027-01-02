"""Parked and muted sites, a list reloaded mid-check, and the command line."""

# SNAPSMACK_EOF_HEADER
# Last non-empty line must be the Python SNAPSMACK EOF marker.

import importlib.util
import os
import sys
from argparse import Namespace

import pytest

import config
import heartbeat_client as hb

TOOL = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
ONE = {"name": "One", "url": "https://one.invalid", "api_key": "k1"}
TWO = {"name": "Two", "url": "https://two.invalid", "api_key": "k2"}


class Reply:
    status_code = 200

    def __init__(self, data):
        self.data = data

    def json(self):
        return self.data


def health(site, *, parked=False):
    jobs = [hb.JobHealth(s.key, s.label, hb.SEV_FAILED, None, "", True) for s in hb.JOB_SPECS]
    return hb.SiteHealth(site["name"], site["url"], True, jobs=jobs, maintenance=parked)


@pytest.mark.parametrize("mode, verdict", [(1, hb.SEV_PARKED), ("1", hb.SEV_PARKED), (0, hb.SEV_UNKNOWN)])
def test_a_site_in_maintenance_mode_is_parked_not_an_alarm(monkeypatch, mode, verdict):
    monkeypatch.setattr(hb.requests, "get", lambda *_a, **_k: Reply(
        {"ok": True, "version": "0.7.1", "maintenance_mode": mode, "site_mode": "smacktalk"}))
    found = hb.probe(ONE)
    assert found.overall() == verdict
    assert found.site_mode == "smacktalk"


@pytest.fixture
def board(monkeypatch):
    tkinter = pytest.importorskip("tkinter")
    out, err = sys.stdout, sys.stderr
    try:
        import cronometer
    finally:
        sys.stdout, sys.stderr = out, err
    sites = [ONE, TWO]
    monkeypatch.setattr(config, "load_fleet", lambda **_k: list(sites))
    try:
        app = cronometer.App()
    except tkinter.TclError as exc:
        pytest.skip(f"no display: {exc}")
    app.withdraw()
    app.sites = sites
    yield app
    app._pool.shutdown(wait=False)
    app.destroy()


def shown(app, site):
    return bool(app._site_cards[site["url"]]["wrap"].winfo_manager())


def test_a_muted_site_can_be_unmuted(board):
    board._render_site(ONE, health(ONE), False)
    board._site_cards[ONE["url"]]["mute"].invoke()
    assert board._site_cards[ONE["url"]]["severity"] == "muted"
    assert config.load()["muted_sites"] == [ONE["url"]]
    assert board._fleet_summary[hb.SEV_FAILED].cget("text") == "0"
    assert board._fleet_summary[hb.SEV_PARKED].cget("text") == "1"
    board._site_cards[ONE["url"]]["mute"].invoke()
    assert board._site_cards[ONE["url"]]["severity"] == hb.SEV_FAILED
    assert config.load()["muted_sites"] == []


def test_parked_sites_can_be_hidden_and_shown(board):
    board._render_site(ONE, health(ONE, parked=True), False)
    board._render_site(TWO, health(TWO), False)
    assert shown(board, ONE)
    board._hide_btn.invoke()
    assert not shown(board, ONE) and shown(board, TWO)
    assert board._hide_btn.cget("text") == "SHOW PARKED (1)"
    board._hide_btn.invoke()
    assert shown(board, ONE)


def test_a_list_reloaded_during_a_check_is_checked_afterwards(board, monkeypatch):
    sent = []
    monkeypatch.setattr(board._pool, "submit", lambda _f, site, _t: sent.append(site) or Later())
    board.refresh_all()
    board.sites.append({"name": "Three", "url": "https://three.invalid", "api_key": "k3"})
    board._reload_fleet()
    sent.clear()
    board._sweep_finished(2)
    assert [s["name"] for s in sent] == ["One", "Two", "Three"]


class Later:
    def add_done_callback(self, _fn):
        pass


def test_the_command_line_checks_with_the_fleet_key(monkeypatch):
    monkeypatch.setattr(config, "load_fleet", lambda *, skipped: skipped.append("Broken") or [ONE, TWO])
    asked = []
    monkeypatch.setattr(hb, "probe", lambda site, timeout: asked.append(site) or health(site))
    spec = importlib.util.spec_from_file_location("cronometer_cli", os.path.join(TOOL, "app_cli.py"))
    cli = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(cli)
    result = cli.execute(Namespace(command="check", site="two", timeout=3))
    assert asked == [TWO] and result["count"] == 1 and result["not_loaded"] == ["Broken"]
    assert cli.execute(Namespace(command="sites"))["sites"][0]["site_url"] == ONE["url"]


def test_the_linux_page_says_parked(monkeypatch):
    linux = os.path.join(os.path.dirname(TOOL), "linux")
    monkeypatch.syspath_prepend(os.path.join(linux, "_shared"))
    spec = importlib.util.spec_from_file_location("cronometer_linux", os.path.join(linux, "cronometer", "app.py"))
    page = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(page)
    shown_as = page._health_dict(ONE, health(ONE, parked=True))
    assert shown_as["overall_word"] == "PARKED" and "parked" in shown_as["summary"]
    assert shown_as["jobs"] == []
    assert page._health_dict(ONE, health(ONE))["summary"] == "3 failed"

# ===== SNAPSMACK EOF =====
