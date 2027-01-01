"""SS-2191: the worker heartbeats every 20 s and claims every 5 s, under the server's limits.

The desktop worker used to send a heartbeat AND a claim every 2 seconds, about
80,000 requests a day (PM, room 21936). The new intervals must stay under two
limits the server itself sets, read here from the server's own source so a
change there fails this test instead of silently breaking the room:
  - store.status() calls a worker offline once its last heartbeat is older
    than N seconds;
  - server._queued() waits range(K) x sleep(S) seconds for a room job.
"""

from __future__ import annotations

import re
from pathlib import Path

import troll_booth.worker as w

PKG = Path(w.__file__).resolve().parent


def _offline_after_seconds() -> int:
    m = re.search(r'worker\["online"\]\s*=\s*(?:now\s*-\s*worker\["last_seen"\]|age)\s*<=\s*(\d+)',
                  (PKG / "store.py").read_text(encoding="utf-8"))
    assert m, "store.status() no longer states the worker offline threshold"
    return int(m.group(1))


def _job_wait_seconds() -> float:
    src = (PKG / "server.py").read_text(encoding="utf-8")
    m = re.search(r"for _ in range\((\d+)\):\s*\n\s*await asyncio\.sleep\(([\d.]+)\)", src)
    assert m, "server._queued() no longer states how long it waits for the worker"
    return int(m.group(1)) * float(m.group(2))


def _simulate(monkeypatch, seconds: float) -> list[tuple[float, str]]:
    calls: list[tuple[float, str]] = []
    clock = [1000.0]

    class Stop(Exception):
        pass

    def fake_request(base, token, path, body):
        calls.append((clock[0] - 1000.0, path))
        return {"job": None}

    def fake_sleep(s):
        clock[0] += s
        if clock[0] - 1000.0 >= seconds:
            raise Stop

    class Registry:
        def __init__(self, *a):
            pass

        def summary(self):
            return []

    monkeypatch.setattr(w, "_request", fake_request)
    monkeypatch.setattr(w.time, "monotonic", lambda: clock[0])
    monkeypatch.setattr(w.time, "sleep", fake_sleep)
    monkeypatch.setattr(w, "CapabilityRegistry", Registry)
    try:
        w.run("b", "t", None, None, "x")
    except Stop:
        pass
    return calls


def test_intervals_stay_under_the_servers_own_limits():
    # Muse, room 22014: the heartbeat is only checked at the top of a loop that
    # also claims and sleeps, so a heartbeat can land up to one claim interval
    # (plus request time) late. Keep heartbeat + claim interval under the line.
    assert w.HEARTBEAT_EVERY_SECONDS + w.CLAIM_EVERY_SECONDS < _offline_after_seconds(), "a worker could show offline between heartbeats"
    assert w.CLAIM_EVERY_SECONDS < _job_wait_seconds(), "a room job could time out before the worker claims it"


def test_two_minutes_of_the_loop(monkeypatch):
    calls = _simulate(monkeypatch, 120)
    beats = [t for t, p in calls if p.endswith("/worker/heartbeat")]
    claims = [t for t, p in calls if p.endswith("/worker/claim")]
    assert beats == [0.0, 20.0, 40.0, 60.0, 80.0, 100.0]
    assert len(claims) == 24 and claims[1] - claims[0] == 5.0
    # The old loop sent 120 requests in two minutes; this one sends 30.
    assert len(calls) == 30


def test_once_still_sends_one_heartbeat_and_one_claim(monkeypatch):
    calls = []
    monkeypatch.setattr(w, "_request", lambda b, t, p, body: calls.append(p) or {"job": None})

    class Registry:
        def __init__(self, *a):
            pass

        def summary(self):
            return []

    monkeypatch.setattr(w, "CapabilityRegistry", Registry)
    w.run("b", "t", None, None, "x", once=True)
    assert calls == ["/worker/heartbeat", "/worker/claim"]

# ===== SNAPSMACK EOF =====
