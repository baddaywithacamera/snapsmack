"""The guard in conftest.py, driven: no test in this folder reaches the live board.

On 25 December 2026 a test built its arguments through tw.py's real parser,
took the exported SNAPSMACK_FORUM_URL and SNAPSMACK_FORUM_KEY as defaults, and
edited the live scoreboard thread. These tests hold the folder-wide guard to
what it promises, so removing it, or a file that reaches round it, fails here.
They are meant to be run with the live pair exported as well as without.

Run:  python -m pytest tools/ticket-wicket/tests/test_live_guard.py -q

# SNAPSMACK_EOF_HEADER
# Last non-empty line must be the Python SNAPSMACK EOF marker.
"""

import os
import socket
import sys
import urllib.request

import pytest

BASE = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
if BASE not in sys.path:
    sys.path.insert(0, BASE)

import tw                                            # noqa: E402
from ticketwicket import forum as forummod, store as storemod  # noqa: E402


def test_the_exported_forum_pair_is_gone():
    for name in ("SNAPSMACK_FORUM_URL", "SNAPSMACK_FORUM_KEY"):
        assert name not in os.environ, name


def test_the_real_parser_gets_no_live_default():
    """The exact path the 25 December edit took."""
    a = tw.build_parser().parse_args(["scoreboard"])
    assert a.forum_url == "" and a.forum_key == ""


def test_a_store_without_db_is_not_the_owners(tmp_path):
    path = storemod.default_path()
    assert os.path.normcase(os.path.abspath(path)).startswith(
        os.path.normcase(os.path.abspath(str(tmp_path)))), path


def test_a_lookup_of_a_remote_host_is_refused_and_recorded(network_attempts):
    with pytest.raises(AssertionError, match="tried to reach 'forum.invalid'"):
        socket.getaddrinfo("forum.invalid", 443)
    assert network_attempts == ["DNS lookup 'forum.invalid'"]
    del network_attempts[:]          # provoked on purpose; teardown would fail it


def test_a_connect_to_a_remote_address_is_refused_and_recorded(network_attempts):
    s = socket.socket(socket.AF_INET, socket.SOCK_STREAM)
    try:
        with pytest.raises(AssertionError, match="192.0.2.1"):
            s.connect(("192.0.2.1", 443))          # TEST-NET-1, never routed
    finally:
        s.close()
    assert network_attempts == ["socket connect '192.0.2.1'"]
    del network_attempts[:]


def test_the_forum_client_cannot_swallow_it(network_attempts):
    """urllib wraps an OSError into URLError and the client turns that into a
    ForumError that callers catch. The guard raises an AssertionError, which
    neither wraps, and records it whatever a caller does with it."""
    f = forummod.Forum("https://forum.invalid/api/forum/", "dummy-key")
    with pytest.raises(AssertionError):
        f.thread(987)
    assert network_attempts and network_attempts[0].endswith("'forum.invalid'")
    del network_attempts[:]


def test_loopback_stays_open():
    for host in ("127.0.0.1", "localhost", "::1"):
        try:
            socket.getaddrinfo(host, 80)
        except socket.gaierror:
            pass                                  # no ::1 on this machine is fine
    srv = socket.socket(socket.AF_INET, socket.SOCK_STREAM)
    srv.bind(("127.0.0.1", 0))
    srv.listen(1)
    try:
        c = socket.create_connection(srv.getsockname(), timeout=5)
        c.close()
    finally:
        srv.close()


def test_urllib_to_loopback_is_not_recorded(network_attempts):
    with pytest.raises(OSError):
        urllib.request.urlopen("http://127.0.0.1:9/", timeout=2)   # discard port, closed
    assert network_attempts == []

# ===== SNAPSMACK EOF =====
