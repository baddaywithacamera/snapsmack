"""Keep pytest's scratch inside the tool's own build area, and remove it after.

pytest's default temp root under %LOCALAPPDATA%\\Temp is refused in the
sandboxed environment the agents run in, which makes every tmp_path test error
out with PermissionError. forum-cli, log-flogger and ticket-wicket already had
this file; tools/hub never did, so 112 of its tests errored at setup with
"[WinError 5] Access is denied: ...\\Temp\\pytest-of-neutr" the moment that
directory was not already lying around.

This lives in conftest.py rather than pytest.ini because tools/*/*.ini is
gitignored, so an ini would work on one machine and silently fail for
everybody else — including Codex.

Cleaning up is the other half. pytest keeps its last three basetemp
directories on purpose so you can open what a test wrote, but with a basetemp
of our own choosing that rotation never runs, and the scratch grows with every
session. A full hub run left 112 directories behind. So a clean session
deletes its own scratch on the way out, and a session with failures keeps it,
because that is exactly when somebody wants to look inside.

NO TEST MAY REACH THE LIVE BOARD. tw.py's --forum-url and --forum-key, and
the desktop app (ticketwicket/ui.py), default to SNAPSMACK_FORUM_URL and
SNAPSMACK_FORUM_KEY, and the owner's machine exports both pointing at the live
forum. On 25 December 2026 a test that meant "no forum URL" built its
arguments through the real parser, got the live URL and key, and rewrote the
public scoreboard thread 987 with fixture counts. test_tw_send.py records an
earlier incident of the same kind. A guard in one test file protects that
file only, so this one is here, for every file:

  1. Before every test the exported forum URL and key are removed, and
     SNAPSMACK_HOME points into the test's own scratch, so a store opened
     without --db is never the owner's C:/snapsmack/ticket-wicket. A test that
     wants a value sets its own with monkeypatch.setenv, which runs after this.
  2. For the whole session, a DNS lookup or socket connect to anything but
     this machine is refused AND recorded, and a test that made one fails at
     teardown. The recording matters as much as the refusal: urllib turns an
     OSError into a URLError, the forum client turns that into a ForumError,
     and sync-forum catches that and reports one failed line, so a refusal
     alone could pass quietly. Loopback stays open for any local fake server.

# SNAPSMACK_EOF_HEADER
# Last non-empty line must be the Python SNAPSMACK EOF marker.
"""

import ipaddress
import os
import shutil
import socket

import pytest

_OURS = []


def pytest_configure(config):
    if not config.option.basetemp:
        here = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
        scratch = os.path.join(here, "build", "_pytest_tmp")
        os.makedirs(scratch, exist_ok=True)
        config.option.basetemp = scratch
        # Only a path we chose is ours to delete. A --basetemp the caller
        # passed is theirs, and they may be pointing it somewhere they keep.
        _OURS.append(scratch)


def pytest_sessionfinish(session, exitstatus):
    _restore_network()
    if int(exitstatus) != 0:
        return
    for scratch in _OURS:
        shutil.rmtree(scratch, ignore_errors=True)


# ── 1. the exported live forum never reaches a test ─────────────────────────

# Every variable the tool reads for a live endpoint or its key: tw.py's
# --forum-url/--forum-key defaults and ui.py's settings. tw-send.py reads
# none on purpose (test_tw_send.py holds it to that). forum-cli's fc.py reads
# the same two and is not imported here.
LIVE_ENV = ("SNAPSMACK_FORUM_URL", "SNAPSMACK_FORUM_KEY")


@pytest.fixture(autouse=True)
def _no_live_forum_env(monkeypatch, tmp_path):
    for name in LIVE_ENV:
        monkeypatch.delenv(name, raising=False)
    monkeypatch.setenv("SNAPSMACK_HOME", str(tmp_path / "_snapsmack_home"))


# ── 2. no test leaves this machine ──────────────────────────────────────────

class LiveNetworkAttempt(AssertionError):
    """A test tried to reach a host that is not this machine."""


NETWORK_ATTEMPTS = []
_REAL = {}


def _local(host) -> bool:
    if host is None:
        return True
    if isinstance(host, bytes):
        host = host.decode("ascii", "replace")
    host = str(host).strip().strip("[]").lower()
    if host in ("", "localhost") or host.endswith(".localhost"):
        return True
    try:
        return ipaddress.ip_address(host.split("%")[0]).is_loopback
    except ValueError:
        return False


def _refuse(what, host):
    NETWORK_ATTEMPTS.append(f"{what} {host!r}")
    raise LiveNetworkAttempt(
        f"a test tried to reach {host!r} ({what}); tests may only use this "
        "machine. Install a fake forum client instead.")


def _guarded_getaddrinfo(host, *a, **k):
    if not _local(host):
        _refuse("DNS lookup", host)
    return _REAL["getaddrinfo"](host, *a, **k)


def _guarded(name):
    real = _REAL[name]

    def connect(self, address):
        if self.family in (socket.AF_INET, getattr(socket, "AF_INET6", None)):
            host = address[0] if isinstance(address, tuple) else address
            if not _local(host):
                _refuse("socket " + name, host)
        return real(self, address)
    return connect


def _install_network_guard():
    if _REAL:
        return
    _REAL["getaddrinfo"] = socket.getaddrinfo
    _REAL["connect"] = socket.socket.connect
    _REAL["connect_ex"] = socket.socket.connect_ex
    socket.getaddrinfo = _guarded_getaddrinfo
    socket.socket.connect = _guarded("connect")
    socket.socket.connect_ex = _guarded("connect_ex")


def _restore_network():
    if not _REAL:
        return
    socket.getaddrinfo = _REAL.pop("getaddrinfo")
    socket.socket.connect = _REAL.pop("connect")
    socket.socket.connect_ex = _REAL.pop("connect_ex")


def pytest_sessionstart(session):
    _install_network_guard()


@pytest.fixture
def network_attempts():
    """The attempts recorded during this test. A test that provokes one on
    purpose (the guard's own test) clears this list once it has checked it."""
    return NETWORK_ATTEMPTS


@pytest.fixture(autouse=True)
def _no_live_network():
    del NETWORK_ATTEMPTS[:]
    yield
    if NETWORK_ATTEMPTS:
        seen = list(NETWORK_ATTEMPTS)
        del NETWORK_ATTEMPTS[:]
        pytest.fail("this test tried to leave the machine: " + "; ".join(seen),
                    pytrace=False)

# ===== SNAPSMACK EOF =====
