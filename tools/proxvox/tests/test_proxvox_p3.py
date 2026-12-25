"""Real-HTTP execution tests for PROX VOX P3 (WriteClient) and P5 (manual revoke).

# SNAPSMACK_EOF_HEADER
# Last non-empty line must be the Python SNAPSMACK EOF marker.
"""

import http.server
import json
import os
import sys
import threading
import unittest
import urllib.error
import urllib.parse
import urllib.request

sys.path.insert(0, os.path.abspath(os.path.join(os.path.dirname(__file__), "..")))

from proxvox.audit import AuditBuffer
from proxvox.broker import ReadOnlyBroker, Refused
from proxvox.host_guard import WrongHost
from proxvox.write_client import WriteClient


class _FakeClock:
    def __init__(self, start: float = 1000.0):
        self.now = float(start)

    def __call__(self) -> float:
        return self.now

    def advance(self, seconds: float):
        self.now += float(seconds)


class _ProxmoxMockServer:
    """In-process HTTP server standing in for Proxmox /api2/json."""

    def __init__(self, audit_path: str):
        self.requests = []
        self.audit_snapshots = []
        self.ticket_value = "PVE:proxvox@pve:1234ABCD::sig"
        self.csrf_value = "6789EF01:csrf-secret-value"
        self.challenge_value = "PVE:!tfa!challenge-value"
        self.stage_one_full_ticket_mode = False
        self.stage_two_challenge_mode = False
        self.stage_two_401_mode = False
        # SS-1657: real Proxmox accepts a VALID TICKET in place of the password
        # on /access/ticket and hands back a fresh one. The fake server models
        # that, with a DIFFERENT ticket value so a test can prove the ticket
        # actually rotated rather than just that the call returned 200.
        #: The ticket a mocked HOST WRITER hands back from its own TOTP
        #: exchange. Not issued by this fixture, but still a Proxmox ticket,
        #: so renewal of it has to work.
        self.host_ticket_value = "PVE:proxvox@pve:fixture-host-session"
        self.renewed_ticket_value = "PVE:proxvox@pve:5678BEEF::sig"
        self.renewed_csrf_value = "ABCD2345:csrf-renewed-value"
        self.renew_401_mode = False
        self.renew_empty_mode = False
        self.renew_requests = 0
        self.empty_csrf_mode = False
        self.force_401 = False
        server_ref = self

        class Handler(http.server.BaseHTTPRequestHandler):
            def log_message(self, fmt, *args):
                pass

            def _handle(self):
                length = int(self.headers.get("Content-Length") or 0)
                raw_body = self.rfile.read(length).decode("utf-8", "replace") if length else ""
                parsed_form = urllib.parse.parse_qs(raw_body) if raw_body else {}
                rec = {
                    "method": self.command,
                    "path": self.path,
                    "cookie": self.headers.get("Cookie", ""),
                    "csrf": self.headers.get("CSRFPreventionToken", ""),
                    "form": parsed_form,
                }
                server_ref.requests.append(rec)
                if os.path.exists(audit_path):
                    with open(audit_path, "r", encoding="utf-8") as fh:
                        server_ref.audit_snapshots.append(fh.read())

                if self.command == "POST" and self.path == "/api2/json/access/ticket":
                    # SS-1657 renewal: the password IS a live ticket.
                    #
                    # host_ticket_value is here because of a real integration
                    # finding, not for the fixture's convenience. When a HOST
                    # WRITER is present the ticket Sean's session runs on is
                    # minted by the host's own TOTP exchange, so the client
                    # renews a ticket this fixture never issued. Proxmox would
                    # accept it -- it is Proxmox's own ticket -- and the
                    # fixture refusing it made the renewal fail, which cleared
                    # the session and looked exactly like the bug this branch
                    # fixes. Worth saying because the first reading was that my
                    # merge had broken renewal.
                    if (parsed_form.get("username") == ["proxvox@pve"]
                            and parsed_form.get("password") in (
                                [server_ref.ticket_value],
                                [server_ref.host_ticket_value],
                                [server_ref.renewed_ticket_value])):
                        server_ref.renew_requests += 1
                        if server_ref.renew_401_mode:
                            self.send_response(401)
                            self.end_headers()
                            return
                        if server_ref.renew_empty_mode:
                            # 200, well-formed JSON, NO ticket. A different
                            # failure path from the 401 and it has its own
                            # clear_session() call, which a mutant proved was
                            # unexercised.
                            payload = {"data": {"ticket": "", "CSRFPreventionToken": ""}}
                        else:
                            payload = {"data": {
                                "ticket": server_ref.renewed_ticket_value,
                                "CSRFPreventionToken": server_ref.renewed_csrf_value,
                            }}
                        body = json.dumps(payload).encode("utf-8")
                        self.send_response(200)
                        self.send_header("Content-Type", "application/json")
                        self.send_header("Content-Length", str(len(body)))
                        self.end_headers()
                        self.wfile.write(body)
                        return

                    if (parsed_form.get("username") == ["proxvox@pve"]
                            and parsed_form.get("password") == ["good-pass"]
                            and "tfa-challenge" not in parsed_form
                            and "otp" not in parsed_form):
                        if server_ref.stage_one_full_ticket_mode:
                            payload = {"data": {
                                "ticket": server_ref.ticket_value,
                                "CSRFPreventionToken": server_ref.csrf_value,
                            }}
                        else:
                            payload = {"data": {"ticket": server_ref.challenge_value}}
                        body = json.dumps(payload).encode("utf-8")
                        self.send_response(200)
                        self.send_header("Content-Type", "application/json")
                        self.send_header("Content-Length", str(len(body)))
                        self.end_headers()
                        self.wfile.write(body)
                        return

                    if (parsed_form.get("username") == ["proxvox@pve"]
                            and parsed_form.get("tfa-challenge") == [server_ref.challenge_value]
                            and parsed_form.get("password") == ["totp:123456"]):
                        if server_ref.stage_two_401_mode:
                            self.send_response(401)
                            self.end_headers()
                            return
                        if server_ref.stage_two_challenge_mode:
                            payload = {"data": {
                                "ticket": server_ref.challenge_value,
                                "CSRFPreventionToken": server_ref.csrf_value,
                            }}
                        elif server_ref.empty_csrf_mode:
                            payload = {"data": {"ticket": server_ref.ticket_value, "CSRFPreventionToken": ""}}
                        else:
                            payload = {
                                "data": {
                                    "ticket": server_ref.ticket_value,
                                    "CSRFPreventionToken": server_ref.csrf_value,
                                    "username": parsed_form.get("username", [""])[0],
                                }
                            }
                        body = json.dumps(payload).encode("utf-8")
                        self.send_response(200)
                        self.send_header("Content-Type", "application/json")
                        self.send_header("Content-Length", str(len(body)))
                        self.end_headers()
                        self.wfile.write(body)
                        return
                    self.send_response(401)
                    self.end_headers()
                    return

                if server_ref.force_401:
                    self.send_response(401)
                    self.end_headers()
                    return

                expected_cookie = "PVEAuthCookie=" + server_ref.ticket_value
                if (rec["cookie"] != expected_cookie
                        or rec["csrf"] != server_ref.csrf_value):
                    self.send_response(401)
                    self.end_headers()
                    return

                if self.path.endswith("/termproxy"):
                    payload = {"data": {"port": 5901, "ticket": "PVEVNC:console-ticket"}}
                else:
                    payload = {"data": {"ok": True, "path": self.path}}
                body = json.dumps(payload).encode("utf-8")
                self.send_response(200)
                self.send_header("Content-Type", "application/json")
                self.send_header("Content-Length", str(len(body)))
                self.end_headers()
                self.wfile.write(body)

            do_GET = _handle
            do_POST = _handle
            do_PUT = _handle
            do_DELETE = _handle
            do_PATCH = _handle

        self._httpd = http.server.ThreadingHTTPServer(("127.0.0.1", 0), Handler)
        self._thread = threading.Thread(target=self._httpd.serve_forever, daemon=True)
        self._thread.start()
        host, port = self._httpd.server_address
        self.base_url = f"http://{host}:{port}"

    def close(self):
        self._httpd.shutdown()
        self._httpd.server_close()


class ProxVoxP3Tests(unittest.TestCase):
    PIN = "11111111-2222-3333-4444-555555555555"

    def setUp(self):
        self.tmp_dir = os.path.join(
            os.path.dirname(__file__), "_tmp_p3_" + self._testMethodName
        )
        os.makedirs(self.tmp_dir, exist_ok=True)
        self.audit_path = os.path.join(self.tmp_dir, "audit.jsonl")
        if os.path.exists(self.audit_path):
            os.remove(self.audit_path)
        self.audit = AuditBuffer(self.audit_path)
        self.server = _ProxmoxMockServer(self.audit_path)
        self.clock = _FakeClock(1000.0)
        self._clients = []

    def tearDown(self):
        # SS-2127: end every client's session before anything else goes. A
        # client on the real threading.Timer keeps a renewal timer running
        # after the test (ticket_ttl=60 wakes it 1 s later). It outlived the
        # test and wrote to an audit file whose folder had been removed: an
        # unhandled thread exception in every full run (20 of 20 measured). Had
        # it got as far as its request, it would have posted to a server that
        # was gone, or to a later test's server on a reused port, and kept
        # retrying. _clear_session cancels the timer
        # (and any renewal retry) locally, without contacting the server.
        for client in self._clients:
            client._clear_session()
        self.server.close()
        if os.path.exists(self.audit_path):
            os.remove(self.audit_path)
        if os.path.isdir(self.tmp_dir):
            os.rmdir(self.tmp_dir)

    def _client(self, ticket_ttl=7200, expiry_timer_factory=None,
                host_writer=None,
                window_seconds=None, renew_margin=None) -> WriteClient:
        # SS-1657 added the 24-hour window. The defaults here stay as they
        # were so every test written before it still describes the same client.
        extra = {}
        if window_seconds is not None:
            extra["window_seconds"] = window_seconds
        if renew_margin is not None:
            extra["renew_margin"] = renew_margin
        client = WriteClient(
            base_url=self.server.base_url,
            audit=self.audit,
            pinned_guid=self.PIN,
            actual_guid=self.PIN,
            opener=urllib.request.urlopen,
            clock=self.clock,
            ticket_ttl=ticket_ttl,
            expiry_timer_factory=expiry_timer_factory,
            host_writer=host_writer,
            **extra,
        )
        self._clients.append(client)
        return client

    def test_a_host_that_returns_no_session_id_authorises_nothing(self):
        """A mutant survived here, and it was the dangerous kind.

        Removing the client's check that the host returned a session id left
        every test green. The client would then have held a 24-hour deadline
        with no id to attest with, so every later call would have gone out
        carrying an empty session and been refused one at a time -- after Sean
        had already spent his TOTP and been told he was authorised.

        FAIL CLOSED AT AUTHORISATION. A client with no boundary it can name is
        a client that is not authorised, and it has to say so then, not an
        hour later.
        """
        from unittest.mock import Mock

        for broken in ({}, {"session": None}, {"session": ""},
                       {"session": "short"}, {"session": "D" * 64},
                       {"session": "g" * 64}, {"session": " " + "d" * 63},
                       {"session": "d" * 63}, {"session": "d" * 65},
                       {"session": 12345}):
            host = Mock()
            host.authorize_session.return_value = dict({
                "ticket": "PVE:proxvox@pve:fixture-host-ticket",
                "csrf": "fixture-host-csrf",
                "expires_at": 4600.0,
            }, **broken)
            wc = self._client(host_writer=host)
            with self.assertRaises(Refused, msg=repr(broken)) as caught:
                wc.authorize("proxvox@pve", "good-pass", "123456")
            self.assertIn("session id", str(caught.exception), repr(broken))
            # AND NOTHING IS LEFT BEHIND. A refusal that still set the clock
            # would leave a client reporting time it could not use.
            self.assertFalse(wc.is_authorized(), repr(broken))
            self.assertEqual(wc.seconds_remaining(), 0, repr(broken))

    def test_host_writer_receives_the_real_second_stage_and_explicit_revoke(self):
        from unittest.mock import Mock

        host = Mock()
        host.authorize_session.return_value = {
            "ticket": "PVE:proxvox@pve:fixture-host-ticket",
            "csrf": "fixture-host-csrf",
            "expires_at": 4600.0,
            "session": "d" * 64,
        }
        wc = self._client(host_writer=host)
        auth = wc.authorize("proxvox@pve", "good-pass", "123456")
        self.assertEqual(len(self.server.requests), 1)
        self.assertEqual(auth["expires_at"], 4600.0)
        host.authorize_session.assert_called_once_with(
            "proxvox@pve", self.server.challenge_value, "123456",
        )
        self.assertTrue(wc.is_authorized())
        wc.revoke()
        self.assertFalse(wc.is_authorized())
        # REVOKE NAMES THE SESSION, NOT THE TICKET. A revoke carrying the
        # ticket could only ever reach the host while the FIRST ticket was
        # still current; after a renewal it asked the host to close a session
        # that, by the host's own key, did not exist -- and the window stayed
        # open while this client reported it shut.
        host.revoke_session.assert_called_once_with("proxvox@pve", "d" * 64)

    def test_host_guard_and_separation_from_p1(self):
        with self.assertRaises(WrongHost):
            WriteClient(self.server.base_url, self.audit, self.PIN, actual_guid="other-guid")
        with self.assertRaises(WrongHost):
            WriteClient(self.server.base_url, self.audit, "", actual_guid=self.PIN)

        p1 = ReadOnlyBroker(
            self.server.base_url, "proxvox@pve!ro", "ro-secret",
            self.audit, self.PIN, actual_guid=self.PIN,
            opener=urllib.request.urlopen,
        )
        with self.assertRaises(Refused):
            p1.call("POST", "/nodes/pve/lxc/101/status/start")
        self.assertEqual(len(self.server.requests), 0)

    def test_one_host_authorization_covers_distinct_actions_for_twenty_four_hours(self):
        from unittest.mock import Mock

        host = Mock()
        host.authorize_session.return_value = {
            "ticket": "PVE:proxvox@pve:fixture-host-session",
            "csrf": "fixture-host-csrf",
            "expires_at": self.clock() + 86_400,
            "session": "e" * 64,
        }
        timers = []
        client = self._client(host_writer=host, ticket_ttl=None,
                              expiry_timer_factory=self._timer_factory(timers))
        client.authorize("proxvox@pve", "good-pass", "123456")
        self.assertEqual(client.seconds_remaining(), 86_400)
        first = json.loads(client.mint_file_grant(target="101", path="/first", sha256="a" * 64))

        # THE TICKET IS ACTUALLY ROTATED HERE, eleven times, rather than
        # claimed in a comment. The previous version of this test advanced the
        # clock 23 hours with no renewal and asserted the ticket was
        # unchanged -- which was true only because nothing had renewed it. It
        # was describing a client that had sat idle, not one that had held a
        # window open.
        for _ in range(11):
            self.clock.advance(7200 - 300)
            live = [t for t in timers if not t.cancelled]
            self.assertTrue(live, "nothing was scheduled to renew the ticket")
            live[-1].fire()
        self.clock.advance(23 * 60 * 60 - 11 * (7200 - 300))

        self.assertEqual(self.server.renew_requests, 11)
        second = json.loads(client.mint_file_grant(target="101", path="/second", sha256="b" * 64))
        self.assertEqual(client.seconds_remaining(), 3600)

        # THE TICKET CHANGED AND THE SESSION DID NOT. That sentence is the
        # whole fix. Asserting the tickets were EQUAL, as this test used to,
        # could only pass while no renewal had happened.
        self.assertNotEqual(first["ticket"], second["ticket"])
        self.assertEqual(second["ticket"], self.server.renewed_ticket_value)
        self.assertEqual(first["session"], second["session"])
        plan = {"target": "102"}
        client.preview_db_update(plan)
        client.run_db_update(plan, "expected-db")
        client.preview_maintenance("101", "systemd", "apache2")
        client.run_maintenance("101", "systemd", "apache2", "expected-service")
        # THE SECOND ELEMENT IS THE SESSION ID AND THAT IS THE POINT OF THIS
        # TEST. 23 hours in, the ticket has rotated eleven times -- measured
        # above, not assumed -- and what the host is asked to attest against is
        # the id it minted once, which has not changed. Sending the current
        # ticket here, which is what this used to do, is precisely the call the
        # host would have refused.
        owner = ("proxvox@pve", "e" * 64)
        self.assertEqual(first["session"], "e" * 64)
        host.preview_db_update.assert_called_once_with(*owner, plan)
        host.run_db_update.assert_called_once_with(*owner, plan, "expected-db")
        host.preview_maintenance.assert_called_once_with(*owner, "101", "systemd", "apache2", None)
        host.run_maintenance.assert_called_once_with(*owner, "101", "systemd", "apache2", "expected-service", None)
        self.assertEqual(host.authorize_session.call_count, 1)
        client.revoke()
        self.assertEqual(client.seconds_remaining(), 0)
        host.revoke_session.assert_called_once()
        with self.assertRaises(Refused):
            client.preview_db_update(plan)
        with self.assertRaises(Refused):
            client.run_maintenance("101", "systemd", "apache2", "expected-service")
        self.assertEqual(host.preview_db_update.call_count, 1)
        self.assertEqual(host.run_maintenance.call_count, 1)

    def test_unauthenticated_write_is_refused_and_logged(self):
        wc = self._client()
        self.assertFalse(wc.is_authorized())
        with self.assertRaises(Refused):
            wc.post("/nodes/pve/lxc/101/status/start")
        self.assertEqual(len(self.server.requests), 0)
        actions = [r["action"] for r in self.audit.records()]
        self.assertEqual(actions, ["transport", "write_refused"])

    def test_authorize_requires_credentials_and_rejects_incomplete_tfa(self):
        wc = self._client()
        for bad in [("", "good-pass", "123456"), ("proxvox@pve", "", "123456"), ("proxvox@pve", "good-pass", "")]:
            with self.assertRaises(Refused):
                wc.authorize(*bad)
        self.assertEqual(len(self.server.requests), 0)

        # Isolate the stage-1 prefix guard: a full ticket plus valid CSRF is
        # still wrong here because this client requires a TFA challenge.
        self.server.stage_one_full_ticket_mode = True
        with self.assertRaises(Refused):
            wc.authorize("proxvox@pve", "good-pass", "123456")
        self.assertFalse(wc.is_authorized())
        self.server.stage_one_full_ticket_mode = False

        # Isolate the stage-2 prefix guard: include valid CSRF so only the
        # repeated PVE:!tfa! challenge makes this response incomplete.
        self.server.stage_two_challenge_mode = True
        with self.assertRaises(Refused):
            wc.authorize("proxvox@pve", "good-pass", "123456")
        self.assertFalse(wc.is_authorized())
        # Each stage is logged before its /access/ticket request reaches the server.
        self.assertIn('"action":"write_auth_attempt"', self.server.audit_snapshots[1])
        self.assertIn('"stage":1', self.server.audit_snapshots[1])
        self.assertIn('"stage":2', self.server.audit_snapshots[2])

        self.server.stage_two_challenge_mode = False
        self.server.empty_csrf_mode = True
        with self.assertRaises(Refused):
            wc.authorize("proxvox@pve", "good-pass", "123456")
        self.assertFalse(wc.is_authorized())

        # Failed HTTP 401 auth must still leave write_auth_attempt on disk
        self.server.empty_csrf_mode = False
        with self.assertRaises(urllib.error.HTTPError):
            wc.authorize("proxvox@pve", "wrong-pass", "123456")
        actions = [r["action"] for r in self.audit.records()]
        self.assertEqual(actions.count("write_auth_attempt"), 6)

    def test_stage_two_401_is_refused_logged_and_clears_session(self):
        wc = self._client()
        self.server.stage_two_401_mode = True
        with self.assertRaises(urllib.error.HTTPError) as caught:
            wc.authorize("proxvox@pve", "good-pass", "123456")
        self.assertEqual(caught.exception.code, 401)
        self.assertFalse(wc.is_authorized())
        self.assertEqual(len(self.server.requests), 2)
        self.assertIn('"stage":2', self.server.audit_snapshots[1])
        records = self.audit.records()
        self.assertEqual(records[-1]["action"], "write_auth_result")
        self.assertEqual(records[-1]["detail"]["stage"], 2)
        self.assertEqual(records[-1]["detail"]["status"], 401)

    def test_authorized_session_allows_full_writes_until_expiry_and_hides_secrets(self):
        wc = self._client(ticket_ttl=7200)
        wc.authorize("proxvox@pve", "good-pass", "123456")
        self.assertTrue(wc.is_authorized())

        res1 = wc.post("/nodes/pve/lxc/101/status/start")
        res2 = wc.put("/cluster/firewall/options", data={"enable": "1"})
        res3 = wc.delete("/nodes/pve/lxc/101/firewall/rules/0")
        self.assertTrue(res1["data"]["ok"])
        self.assertTrue(res2["data"]["ok"])
        self.assertTrue(res3["data"]["ok"])

        # Two-stage /access/ticket + 3 writes = 5 calls, no per-action prompts.
        self.assertEqual(len(self.server.requests), 5)
        self.assertEqual(self.server.requests[2]["method"], "POST")
        self.assertEqual(self.server.requests[3]["method"], "PUT")
        self.assertEqual(self.server.requests[4]["method"], "DELETE")

        # Audit record was written BEFORE each write request reached the server
        self.assertIn('"action":"write_call"', self.server.audit_snapshots[2])

        # Secrets must never appear in repr/str or audit log
        text_repr = repr(wc) + str(wc)
        with open(self.audit_path, "r", encoding="utf-8") as fh:
            audit_raw = fh.read()
        for secret in ("good-pass", "123456", self.server.challenge_value,
                       self.server.ticket_value, self.server.csrf_value):
            self.assertNotIn(secret, text_repr)
            self.assertNotIn(secret, audit_raw)

    def test_unsafe_paths_and_methods_refused_before_network(self):
        wc = self._client()
        wc.authorize("proxvox@pve", "good-pass", "123456")
        before_count = len(self.server.requests)

        for bad_path in ("", "../etc/passwd", "//evil.example/x", "https://evil.example/x"):
            with self.assertRaises(Refused):
                wc.post(bad_path)
        with self.assertRaises(Refused):
            wc.call("PATCH", "/nodes/pve/lxc/101/config")

        self.assertEqual(len(self.server.requests), before_count)
        refusals = [r for r in self.audit.records() if r["action"] == "write_refused"]
        self.assertEqual(len(refusals), 5)

    def test_ticket_expiry_and_manual_revoke_p5(self):
        wc = self._client(ticket_ttl=60)
        wc.authorize("proxvox@pve", "good-pass", "123456")
        self.assertTrue(wc.is_authorized())

        # Advance past TTL -> refused locally without hitting server
        self.clock.advance(61)
        self.assertFalse(wc.is_authorized())
        before_count = len(self.server.requests)
        with self.assertRaises(Refused):
            wc.post("/nodes/pve/lxc/101/status/stop")
        self.assertEqual(len(self.server.requests), before_count)

        # Re-authorise, then P5 manual revoke -> immediately blocked
        wc.authorize("proxvox@pve", "good-pass", "123456")
        self.assertTrue(wc.is_authorized())
        wc.revoke(reason="incident-complete")
        self.assertFalse(wc.is_authorized())
        before_count = len(self.server.requests)
        with self.assertRaises(Refused):
            wc.delete("/nodes/pve/lxc/101")
        self.assertEqual(len(self.server.requests), before_count)

        actions = [r["action"] for r in self.audit.records()]
        self.assertIn("write_revoked", actions)

    def test_server_401_clears_session(self):
        wc = self._client()
        wc.authorize("proxvox@pve", "good-pass", "123456")
        self.server.force_401 = True
        with self.assertRaises(urllib.error.HTTPError):
            wc.post("/nodes/pve/lxc/101/status/stop")
        self.assertFalse(wc.is_authorized())

    def test_container_console_exists_only_while_totp_ticket_is_live(self):
        wc = self._client(ticket_ttl=60)
        connected = []

        class Console:
            def __init__(self):
                self.closed = False

            def run(self, command):
                self.command = command
                self.audit_before_run = self_outer.audit.records()[-1]["action"]
                return "done"

            def close(self):
                self.closed = True

        self_outer = self

        def connector(**kwargs):
            self.assertNotIn("good-pass", str(kwargs))
            self.assertEqual(kwargs["pve_ticket"], self.server.ticket_value)
            console = Console()
            connected.append(console)
            return console

        with self.assertRaises(Refused):
            wc.open_container_console("proxmox", 102, connector=connector)
        self.assertEqual(connected, [])

        wc.authorize("proxvox@pve", "good-pass", "123456")
        console = wc.open_container_console("proxmox", 102, connector=connector)
        self.assertEqual(wc.run_container_command(console, "touch /tmp/proof"), "done")
        self.assertEqual(console.audit_before_run, "container_write_call")
        self.assertEqual(console.command, "touch /tmp/proof")

        wc.revoke("proof-complete")
        self.assertTrue(console.closed)
        with self.assertRaises(Refused):
            wc.run_container_command(console, "touch /tmp/after-revoke")

    # ── SS-1658: the host shell, and a log somebody can actually read ───────
    def test_the_command_text_is_audited_not_only_its_hash(self):
        """Under a 24-hour unattended window the log is the only record.

        This used to store a sha256 and nothing else. A hash cannot be read --
        it can only CONFIRM a command somebody already guessed -- so a day of
        unattended work was unreviewable. The digest stays beside the text as
        the proof the text was not edited afterwards.
        """
        class Console:
            def __init__(self):
                self.ran = []
            def run(self, text):
                self.ran.append(text)
                return "ok"
            def close(self):
                pass

        console = Console()
        wc = self._client()
        wc.authorize("proxvox@pve", "good-pass", "123456")
        opened = wc.open_container_console("proxmox", 106, connector=lambda **_: console)
        wc.run_container_command(opened, "mysql -e 'UPDATE snap_posts SET x=1'")

        rows = [r for r in self.audit.records() if r["action"] == "container_write_call"]
        self.assertEqual(len(rows), 1)
        self.assertEqual(rows[0]["detail"]["command"],
                         "mysql -e 'UPDATE snap_posts SET x=1'")
        # The digest is still there and still matches the text.
        import hashlib as _h
        self.assertEqual(
            rows[0]["detail"]["command_sha256"],
            _h.sha256("mysql -e 'UPDATE snap_posts SET x=1'".encode()).hexdigest())

        # AND THE CREDENTIALS ARE STILL ABSENT. Logging the command must not
        # have widened what else ends up in the log.
        raw = str(self.audit.records())
        for secret in ("good-pass", "123456", self.server.ticket_value,
                       self.server.csrf_value):
            self.assertNotIn(secret, raw)

    def test_the_shell_cannot_read_what_the_read_path_refuses(self):
        """SS-1663. The hole was one `cat` wide.

        container_read and root_read enforced Sean's four-entry blocklist.
        The GENERAL SHELL his 12:56 ruling opens on the host and in every
        container did not, so `cat /etc/pve/priv/tfa.cfg` ran while the
        dedicated read of that exact file was refused. The list read as
        covered and was walkable by the most obvious route there is.

        RUN, not asserted about. The client is driven for real and the fake
        console is asked afterwards whether anything reached it.
        """
        class Console:
            def __init__(self):
                self.ran = []
            def run(self, text):
                self.ran.append(text)
                return "ok"
            def close(self):
                pass

        console = Console()
        wc = self._client()
        wc.authorize("proxvox@pve", "good-pass", "123456")
        opened = wc.open_container_console("proxmox", 106, connector=lambda **_: console)

        with self.assertRaises(Refused) as caught:
            wc.run_container_command(opened, "cat /etc/pve/priv/tfa.cfg")
        self.assertIn("tfa.cfg", str(caught.exception))

        # NOTHING REACHED THE CONSOLE. The refusal happens before the command
        # leaves the machine, which is the difference between a guard and a
        # disapproving log entry.
        self.assertEqual(console.ran, [])

        # AND IT IS LOGGED, which is Sean's 15:02 ruling: a blocked read is
        # logged, not silently dropped.
        blocked = [r for r in self.audit.records()
                   if r["action"] == "container_command_blocked"]
        self.assertEqual(len(blocked), 1)
        self.assertIn("tfa.cfg", blocked[0]["detail"]["command"])
        self.assertIn("2026-11-28", blocked[0]["detail"]["why"])
        # It did NOT also record a write call, or the log would say the
        # command ran.
        self.assertEqual([r for r in self.audit.records()
                          if r["action"] == "container_write_call"], [])

        # THE SESSION IS STILL LIVE. A refusal is not a revoke: Sean mistyping
        # a blocked path must not cost him the window and a second TOTP.
        self.assertTrue(wc.is_authorized())
        self.assertEqual(wc.run_container_command(opened, "pvesh get /version"), "ok")
        self.assertEqual(console.ran, ["pvesh get /version"])

        # AND WHAT HE LEFT READABLE IS STILL READABLE. Closing the shell hole
        # must not quietly add a fifth entry to a list he called COMPLETE.
        self.assertEqual(wc.run_container_command(opened, "cat /etc/shadow"), "ok")

        # THE HOST SHELL TOO, ASSERTED RATHER THAN REASONED ABOUT. Both
        # open_container_console and open_host_console append to the same list
        # and run_container_command is the only run path, so the guard should
        # cover the host. "Should" is what this line replaces -- and the host
        # is where /etc/pve/priv actually lives, so it is the case that
        # matters most.
        host_console = Console()
        host = wc.open_host_console("proxmox", connector=lambda **_: host_console)
        with self.assertRaises(Refused):
            wc.run_container_command(host, "cat /etc/pve/priv/authkey.key")
        self.assertEqual(host_console.ran, [])
        self.assertEqual(wc.run_container_command(host, "pveversion"), "ok")
        self.assertEqual(host_console.ran, ["pveversion"])

    def test_a_logged_command_is_redacted_but_its_digest_is_of_the_original(self):
        """Sean 14:56 "blank", measured on what write_client ACTUALLY records.

        A mutant that hashed the REDACTED text instead of the original
        SURVIVED my first attempt, because the test asserting that property
        computed both hashes itself and never looked at the audit record. It
        proved the property in a vacuum and not the code implementing it.
        """
        import hashlib as _h

        class Console:
            def run(self, text):
                return "ok"
            def close(self):
                pass

        console = Console()
        wc = self._client()
        wc.authorize("proxvox@pve", "good-pass", "123456")
        opened = wc.open_container_console("proxmox", 106, connector=lambda **_: console)

        original = "mysql -u root -psup3rs3cret -e 'UPDATE snap_posts SET x=1'"
        wc.run_container_command(opened, original)

        row = [r for r in self.audit.records()
               if r["action"] == "container_write_call"][-1]["detail"]

        # The secret is GONE from the text that was written.
        self.assertNotIn("sup3rs3cret", row["command"])
        self.assertIn("[REDACTED]", row["command"])
        # The rest of the command survives, or the log is useless.
        self.assertIn("UPDATE snap_posts", row["command"])

        # AND THE DIGEST IS OF THE ORIGINAL. This is the assertion the mutant
        # walked through: hashing the redaction would destroy the only thing
        # that makes an edited log provable.
        self.assertEqual(row["command_sha256"],
                         _h.sha256(original.encode()).hexdigest())
        self.assertNotEqual(row["command_sha256"],
                            _h.sha256(row["command"].encode()).hexdigest())

        # And the secret is nowhere else in the log either.
        self.assertNotIn("sup3rs3cret", str(self.audit.records()))

    def test_host_shell_uses_the_node_path_not_a_container_path(self):
        """'and on the host' needed a path that did not exist."""
        class Console:
            def run(self, text):
                return "ok"
            def close(self):
                self.closed = True

        console = Console()
        wc = self._client()
        wc.authorize("proxvox@pve", "good-pass", "123456")
        seen = {}
        opened = wc.open_host_console(
            "proxmox",
            connector=lambda **kw: (seen.update(kw) or console),
        )
        self.assertIs(opened, console)

        # The POST went to the NODE's termproxy, with no lxc segment anywhere.
        paths = [r["path"] for r in self.server.requests if r.get("path")]
        self.assertIn("/api2/json/nodes/proxmox/termproxy", paths)
        self.assertFalse([p for p in paths if "/lxc/" in p])

        # vmid 0 marks it as the host rather than a guest.
        self.assertEqual(seen["vmid"], 0)
        actions = [r["action"] for r in self.audit.records()]
        self.assertIn("host_console_open", actions)

        # A command runs on it through the same audited path as a container.
        wc.run_container_command(opened, "pvesh get /version")
        rows = [r for r in self.audit.records() if r["action"] == "container_write_call"]
        self.assertEqual(rows[-1]["detail"]["command"], "pvesh get /version")

    def test_the_host_console_url_is_the_node_not_container_zero(self):
        """THE BUG MUSE FOUND (room 9390), and it would have failed live.

        open_host_console passes vmid=0, and the shared connector hard-coded
        /nodes/{node}/lxc/{vmid}/vncwebsocket -- so in production the "host
        shell" would have opened a console on LXC CONTAINER 0. My other tests
        injected a fake connector and asserted vmid==0, so they never built a
        URL and never saw it; the real line sat behind pragma: no cover.

        The URL construction is a pure function now, so this asserts the thing
        that was wrong instead of the thing next to it.
        """
        from proxvox.container_console import console_websocket_url

        host_url = console_websocket_url("pve.example:8006", "proxmox", 0,
                                         "port=5901&vncticket=t", host=True)
        self.assertEqual(
            host_url,
            "wss://pve.example:8006/api2/json/nodes/proxmox/vncwebsocket"
            "?port=5901&vncticket=t")
        # The container segment must be ABSENT, not merely different.
        self.assertNotIn("/lxc/", host_url)

        guest_url = console_websocket_url("pve.example:8006", "proxmox", 106,
                                          "port=5901&vncticket=t")
        self.assertEqual(
            guest_url,
            "wss://pve.example:8006/api2/json/nodes/proxmox/lxc/106/vncwebsocket"
            "?port=5901&vncticket=t")

        # And the flag decides it, NOT the id. vmid=0 without the flag is a
        # container console, which is what made the sentinel dangerous.
        self.assertIn("/lxc/0/", console_websocket_url(
            "pve.example:8006", "proxmox", 0, "q=1"))

        # A node name with a slash cannot escape the path. Checked on the NODE
        # SEGMENT alone -- my first version of this assertion split on /nodes/
        # and then forbade any slash in the remainder, which includes
        # /vncwebsocket, so it failed on correct output. The code was right and
        # the check was wrong.
        escaped = console_websocket_url("h", "a/b", 0, "q=1", host=True)
        node_segment = escaped.split("/nodes/")[1].split("/")[0]
        self.assertEqual(node_segment, "a%2Fb")

    def test_open_host_console_asks_the_connector_for_the_host(self):
        """The write client must set the flag, not rely on vmid."""
        class Console:
            def close(self):
                pass

        seen = {}
        wc = self._client()
        wc.authorize("proxvox@pve", "good-pass", "123456")
        wc.open_host_console("proxmox",
                             connector=lambda **kw: (seen.update(kw) or Console()))
        self.assertIs(seen.get("host"), True)

        # And the container path must NOT set it.
        seen.clear()
        wc.open_container_console("proxmox", 106,
                                  connector=lambda **kw: (seen.update(kw) or Console()))
        self.assertNotEqual(seen.get("host"), True)

    def test_revoke_closes_a_host_shell_too(self):
        """A host shell must die with the session, like a container one."""
        class Console:
            closed = False
            def close(self):
                self.closed = True

        console = Console()
        wc = self._client()
        wc.authorize("proxvox@pve", "good-pass", "123456")
        wc.open_host_console("proxmox", connector=lambda **_: console)
        wc.revoke(reason="sean clicked stop")
        self.assertTrue(console.closed)
        self.assertFalse(wc.is_authorized())

    def test_a_host_shell_is_refused_without_a_ticket_and_on_a_bad_node(self):
        wc = self._client()
        before = len(self.server.requests)
        with self.assertRaises(Refused):
            wc.open_host_console("proxmox")          # never authorised
        self.assertEqual(len(self.server.requests), before)

        # ASSERTED ON THE AUDIT ACTION, NOT JUST THE REFUSAL. A mutant that
        # removed the host method's own is_authorized() check SURVIVED,
        # because call() has its own guard and refuses anyway -- so the
        # request is still turned down, one layer later, logged as
        # "write_refused" instead. That is defence in depth working, not a
        # hole, but the thing this method ADDS is the early, specifically
        # labelled refusal: you can tell from the log that somebody tried to
        # open a HOST shell with no ticket, which "write_refused" on a POST
        # does not tell you.
        self.assertIn("host_write_refused",
                      [r["action"] for r in self.audit.records()])

        wc.authorize("proxvox@pve", "good-pass", "123456")
        before = len(self.server.requests)
        for bad in ("prox mox", "../etc", "prox;mox", ""):
            with self.assertRaises(Refused):
                wc.open_host_console(bad)
        # Refused BEFORE the network, every time.
        self.assertEqual(len(self.server.requests), before)

    # ── SS-1657: one TOTP, a 24-hour window, renewal that never extends it ──
    def _timer_factory(self, timers):
        class Timer:
            def __init__(self, seconds, callback):
                self.seconds = seconds
                self.callback = callback
                self.cancelled = False
                timers.append(self)
            def start(self):
                pass
            def cancel(self):
                self.cancelled = True
            def fire(self):
                self.callback()
        return Timer

    def test_renewal_keeps_the_session_and_rotates_the_ticket(self):
        """One TOTP, then the ticket renews itself with no second prompt."""
        timers = []
        wc = self._client(ticket_ttl=7200, expiry_timer_factory=self._timer_factory(timers),
                          window_seconds=86400, renew_margin=300)
        opened = wc.authorize("proxvox@pve", "good-pass", "123456")
        window_at_authorise = opened["window_ends_at"]
        self.assertTrue(wc.is_authorized())
        self.assertEqual(len(timers), 1)

        # THE CLOCK MUST MOVE OR THIS TEST PROVES NOTHING. A mutant that set
        # _window_ends_at = now + window_seconds on every renewal SURVIVED,
        # because with a frozen clock that expression equals the window
        # authorise already computed. Advancing makes extension visible.
        self.clock.advance(6900)

        # It wakes BEFORE the ticket dies, not when it dies.
        self.assertEqual(timers[0].seconds, 7200 - 300)

        timers[0].fire()

        # Still authorised, no second TOTP asked for, and the server really
        # was asked to renew.
        self.assertTrue(wc.is_authorized())
        self.assertEqual(self.server.renew_requests, 1)
        actions = [row["action"] for row in self.audit.records()]
        self.assertIn("write_renewed", actions)
        self.assertNotIn("write_expired", actions)

        # THE TICKET ROTATED. A renewal that kept the old ticket would look
        # like a success and be useless.
        self.assertEqual(wc._ticket, self.server.renewed_ticket_value)
        self.assertEqual(wc._csrf_token, self.server.renewed_csrf_value)

        # AND THE WINDOW DID NOT MOVE. This is the safety property: renewing
        # extends the TICKET, never the authorisation. If this ever fails, one
        # TOTP lasts for ever.
        self.assertEqual(wc._window_ends_at, window_at_authorise)

    def test_renewal_never_extends_the_window_however_many_times_it_runs(self):
        """Ten renewals, and the window is still the one the TOTP opened."""
        timers = []
        wc = self._client(ticket_ttl=7200, expiry_timer_factory=self._timer_factory(timers),
                          window_seconds=86400, renew_margin=300)
        opened = wc.authorize("proxvox@pve", "good-pass", "123456")
        window_at_authorise = opened["window_ends_at"]
        for _ in range(10):
            # Same reason as above: time has to pass between renewals or an
            # extended window is indistinguishable from an unchanged one.
            self.clock.advance(6900)
            timers[-1].fire()
            self.assertTrue(wc.is_authorized())
            self.assertEqual(wc._window_ends_at, window_at_authorise)
        self.assertEqual(self.server.renew_requests, 10)
        self.assertEqual(wc._renewals, 10)

    def test_a_failed_renewal_fails_closed(self):
        """A renewal that cannot happen ends the session, it does not limp on."""
        timers = []
        wc = self._client(ticket_ttl=7200, expiry_timer_factory=self._timer_factory(timers),
                          window_seconds=86400, renew_margin=300)
        wc.authorize("proxvox@pve", "good-pass", "123456")
        self.server.renew_401_mode = True

        timers[0].fire()

        self.assertFalse(wc.is_authorized())
        self.assertEqual(wc._ticket, "")
        actions = [row["action"] for row in self.audit.records()]
        self.assertIn("write_renew_failed", actions)
        self.assertNotIn("write_renewed", actions)

    def _drop_renewals(self, wc, times):
        """Make the next `times` renewal requests get no answer at all."""
        import urllib.error
        real = wc._opener
        state = {"left": times}

        def opener(request, *args, **kwargs):
            if request.full_url.endswith("/access/ticket") and state["left"] > 0:
                state["left"] -= 1
                raise urllib.error.URLError("connection reset")
            return real(request, *args, **kwargs)

        wc._opener = opener
        return state

    def test_a_dropped_renewal_is_retried_while_the_ticket_lives(self):
        """One network blip at renewal time no longer ends the 24-hour window."""
        timers = []
        wc = self._client(ticket_ttl=7200, expiry_timer_factory=self._timer_factory(timers),
                          window_seconds=86400, renew_margin=300)
        wc.authorize("proxvox@pve", "good-pass", "123456")
        window_at_authorise = wc._window_ends_at
        self._drop_renewals(wc, 1)
        self.clock.advance(6900)

        timers[0].fire()                 # the renewal: no answer
        self.assertTrue(wc.is_authorized())
        self.assertEqual(timers[-1].seconds, 30)
        self.clock.advance(30)
        timers[-1].fire()                 # the retry: answered

        self.assertTrue(wc.is_authorized())
        self.assertEqual(wc._ticket, self.server.renewed_ticket_value)
        self.assertEqual(wc._window_ends_at, window_at_authorise)
        actions = [row["action"] for row in self.audit.records()]
        self.assertIn("write_renew_retry", actions)
        self.assertIn("write_renewed", actions)
        self.assertNotIn("write_renew_failed", actions)

    def test_a_renewal_that_never_answers_still_fails_closed(self):
        """Retries stop before the ticket dies; the session then ends."""
        timers = []
        wc = self._client(ticket_ttl=7200, expiry_timer_factory=self._timer_factory(timers),
                          window_seconds=86400, renew_margin=300)
        wc.authorize("proxvox@pve", "good-pass", "123456")
        self._drop_renewals(wc, 1000)
        self.clock.advance(6900)

        timers[0].fire()
        retries = 0
        while wc.is_authorized():
            retries += 1
            self.assertLess(retries, 20, "retries must stop before the ticket expires")
            self.clock.advance(30)
            timers[-1].fire()

        self.assertEqual(wc._ticket, "")
        actions = [row["action"] for row in self.audit.records()]
        self.assertIn("write_renew_retry", actions)
        self.assertIn("write_renew_failed", actions)
        self.assertNotIn("write_renewed", actions)

    def test_a_refused_renewal_is_not_retried(self):
        """Proxmox answering 401 ends the session at once, with no retry timer."""
        timers = []
        wc = self._client(ticket_ttl=7200, expiry_timer_factory=self._timer_factory(timers),
                          window_seconds=86400, renew_margin=300)
        wc.authorize("proxvox@pve", "good-pass", "123456")
        self.server.renew_401_mode = True
        before = len(timers)
        timers[0].fire()
        self.assertFalse(wc.is_authorized())
        self.assertEqual(len(timers), before)
        actions = [row["action"] for row in self.audit.records()]
        self.assertNotIn("write_renew_retry", actions)

    def test_revoke_beats_a_later_renewal(self):
        """After a manual revoke, a timer that fires must not revive anything."""
        timers = []
        wc = self._client(ticket_ttl=7200, expiry_timer_factory=self._timer_factory(timers),
                          window_seconds=86400, renew_margin=300)
        wc.authorize("proxvox@pve", "good-pass", "123456")
        wc.revoke(reason="sean clicked stop")
        self.assertFalse(wc.is_authorized())

        before = self.server.renew_requests
        timers[0].fire()

        # The revoked session must not come back, and the server must not even
        # be asked: a revoke that only stops the NEXT write is not a revoke.
        self.assertFalse(wc.is_authorized())
        self.assertEqual(self.server.renew_requests, before)

    def test_a_renewal_that_returns_no_ticket_also_fails_closed(self):
        """The second failure path. A mutant proved this one was unexercised.

        The 401 test below covers the transport failure. This covers a 200
        with well-formed JSON and NO ticket in it, which is a different branch
        with its own clear_session() -- and removing that call left every test
        passing until this existed.
        """
        timers = []
        wc = self._client(ticket_ttl=7200, expiry_timer_factory=self._timer_factory(timers),
                          window_seconds=86400, renew_margin=300)
        wc.authorize("proxvox@pve", "good-pass", "123456")
        self.server.renew_empty_mode = True
        self.clock.advance(6900)

        timers[0].fire()

        self.assertFalse(wc.is_authorized())
        self.assertEqual(wc._ticket, "")
        actions = [row["action"] for row in self.audit.records()]
        self.assertIn("write_renew_failed", actions)
        self.assertNotIn("write_renewed", actions)

    def test_the_window_bound_alone_ends_the_session(self):
        """Past the window, the session is dead even with a live ticket.

        is_authorized() checks BOTH bounds. A mutant that dropped the window
        check survived every other test here, because with a frozen clock the
        ticket bound was always the one that mattered. This advances past the
        window while the TICKET is still well inside its own lifetime, so only
        the window check can end it.
        """
        wc = self._client(ticket_ttl=7200, window_seconds=600)
        wc.authorize("proxvox@pve", "good-pass", "123456")
        self.assertTrue(wc.is_authorized())

        # 601s: past the 600s window, far inside the 7200s ticket.
        self.clock.advance(601)
        self.assertFalse(wc.is_authorized())

    def test_the_window_closes_even_though_the_ticket_renews(self):
        """The outer bound still ends the session. 24 hours is a box, not a lease."""
        timers = []
        # A window shorter than one wake, so the FIRST wake is the window end.
        wc = self._client(ticket_ttl=7200, expiry_timer_factory=self._timer_factory(timers),
                          window_seconds=60, renew_margin=300)
        wc.authorize("proxvox@pve", "good-pass", "123456")
        self.assertTrue(wc.is_authorized())

        timers[0].fire()

        self.assertFalse(wc.is_authorized())
        actions = [row["action"] for row in self.audit.records()]
        self.assertIn("write_expired", actions)
        self.assertNotIn("write_renewed", actions)
        self.assertEqual(self.server.renew_requests, 0)

    def test_ticket_expiry_closes_every_container_console(self):
        timers = []

        class Timer:
            def __init__(self, seconds, callback):
                self.seconds = seconds
                self.callback = callback
                self.cancelled = False
                timers.append(self)
            def start(self):
                pass
            def cancel(self):
                self.cancelled = True
            def fire(self):
                self.callback()

        # window_seconds=1 so the WINDOW is closed when the timer fires. Before
        # SS-1657 the ticket dying was the same event as the window closing;
        # now they are different, and this test is named for the window one.
        wc = self._client(ticket_ttl=1, expiry_timer_factory=Timer,
                          window_seconds=1, renew_margin=1)

        class Console:
            closed = False
            def close(self):
                self.closed = True

        console = Console()
        wc.authorize("proxvox@pve", "good-pass", "123456")
        opened = wc.open_container_console(
            "proxmox", 106, connector=lambda **_: console
        )
        self.assertEqual(len(timers), 1)
        timers[0].fire()
        self.assertTrue(opened.closed)
        self.assertFalse(wc.is_authorized())
        self.assertIn("write_expired", [row["action"] for row in self.audit.records()])

    def test_failed_console_connect_is_not_logged_as_open_and_hides_ticket(self):
        wc = self._client()
        wc.authorize("proxvox@pve", "good-pass", "123456")

        def connector(**_):
            raise RuntimeError("transport failed")

        with self.assertRaises(RuntimeError):
            wc.open_container_console("proxmox", 102, connector=connector)
        self.assertNotIn(
            "container_console_open", [row["action"] for row in self.audit.records()]
        )


    # ── SS-1507: the grant for the scoped FILE writer ────────────────────
    #
    # The Proxmox API cannot put a file on the host, so the scoped writer is a
    # forced SSH command, and it refuses to act on the SSH account alone. The
    # grant is what proves a live owner login. These check the thing that
    # matters most about it: that the ticket inside it never reaches anywhere
    # else, and that it authorises exactly ONE operation.

    def test_a_grant_needs_a_live_session(self):
        wc = self._client()
        with self.assertRaises(Refused):
            wc.mint_file_grant(target="host", path="/var/www/x.php",
                               sha256="a" * 64)
        self.assertIn("file_grant_refused",
                      [r["action"] for r in self.audit.records()])

    def test_a_grant_is_bound_to_target_path_and_content(self):
        wc = self._client()
        wc.authorize("proxvox@pve", "good-pass", "123456")
        grant = json.loads(wc.mint_file_grant(
            target="host", path="/var/www/x.php", sha256="B" * 64))
        self.assertEqual(grant["target"], "host")
        self.assertEqual(grant["path"], "/var/www/x.php")
        self.assertEqual(grant["sha256"], "b" * 64)   # normalised to lower case
        self.assertEqual(grant["user"], "proxvox@pve")
        self.assertTrue(grant["ticket"])

    def test_the_grant_cannot_outlive_the_session_it_rests_on(self):
        # A session with 60 seconds left must not mint a 300-second grant: the
        # host would still accept it after the owner's authorisation lapsed.
        wc = self._client(ticket_ttl=60)
        wc.authorize("proxvox@pve", "good-pass", "123456")
        grant = json.loads(wc.mint_file_grant(
            target="host", path="/var/www/x.php", sha256="c" * 64, seconds=300))
        self.assertLessEqual(grant["expires"], float(self.clock()) + 60)

    def test_an_over_long_grant_is_refused_not_quietly_shortened(self):
        wc = self._client()
        wc.authorize("proxvox@pve", "good-pass", "123456")
        with self.assertRaises(Refused):
            wc.mint_file_grant(target="host", path="/var/www/x.php",
                               sha256="d" * 64, seconds=3600)

    def test_a_content_hash_that_is_not_a_sha256_is_refused(self):
        wc = self._client()
        wc.authorize("proxvox@pve", "good-pass", "123456")
        for bad in ("", "nope", "e" * 63, "g" * 64):
            with self.subTest(sha256=bad):
                with self.assertRaises(Refused):
                    wc.mint_file_grant(target="host", path="/var/www/x.php",
                                       sha256=bad)

    def test_minting_a_grant_never_writes_the_ticket_to_the_audit(self):
        wc = self._client()
        wc.authorize("proxvox@pve", "good-pass", "123456")
        grant = json.loads(wc.mint_file_grant(
            target="host", path="/var/www/x.php", sha256="f" * 64))
        blob = json.dumps(self.audit.records(), default=str)
        self.assertNotIn(grant["ticket"], blob)
        self.assertIn("file_grant_minted", [r["action"] for r in self.audit.records()])

    def test_a_revoked_session_cannot_mint_a_grant(self):
        wc = self._client()
        wc.authorize("proxvox@pve", "good-pass", "123456")
        wc.revoke("test")
        with self.assertRaises(Refused):
            wc.mint_file_grant(target="host", path="/var/www/x.php",
                               sha256="a" * 64)

    def test_the_client_exposes_no_other_route_to_the_ticket(self):
        # THE POINT OF mint_file_grant IS ENCAPSULATION. If some public
        # accessor also handed out the ticket, any helper could assemble its
        # own grant and the binding above would be advisory.
        wc = self._client()
        wc.authorize("proxvox@pve", "good-pass", "123456")
        public = [name for name in dir(wc)
                  if not name.startswith("_") and "ticket" in name.lower()]
        self.assertEqual(public, [], public)


if __name__ == "__main__":
    unittest.main()

# ===== SNAPSMACK EOF =====
