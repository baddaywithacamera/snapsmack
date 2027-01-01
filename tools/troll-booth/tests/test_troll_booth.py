from __future__ import annotations

import asyncio
import json
import sys
import tempfile
import unittest
from pathlib import Path

from mcp.server.auth.provider import AuthorizationParams
from mcp.shared.auth import OAuthClientInformationFull
from pydantic import AnyUrl

from troll_booth.oauth import BoothOAuthProvider
from troll_booth.history import ConversationStore
from troll_booth.store import BoothStore
from troll_booth.worker import CapabilityRegistry


class StoreTests(unittest.TestCase):
    def setUp(self) -> None:
        self.temp = tempfile.TemporaryDirectory()
        self.store = BoothStore(Path(self.temp.name) / "booth.sqlite3")

    def tearDown(self) -> None:
        self.temp.cleanup()

    def test_pair_code_is_single_use(self) -> None:
        code = self.store.issue_pair_code("claude-pm", ["booth:read"], ttl=60)
        self.assertEqual(self.store.consume_pair_code(code)["actor"], "claude-pm")
        self.assertIsNone(self.store.consume_pair_code(code))

    def test_pair_code_rejects_unlisted_seat(self) -> None:
        with self.assertRaises(ValueError):
            self.store.issue_pair_code("claude", ["booth:read"], ttl=60)
        with self.assertRaises(ValueError):
            self.store.issue_pair_code("attacker", ["booth:read", "booth:write"], ttl=60)

    def test_job_claim_is_single_consumer(self) -> None:
        job_id = self.store.enqueue("claude-pm", "apps.list", {}, "test", None)
        claimed = self.store.claim()
        self.assertEqual(claimed["id"], job_id)
        self.assertIsNone(self.store.claim())
        self.assertTrue(self.store.finish(job_id, {"apps": []}))
        self.assertEqual(self.store.job(job_id)["status"], "complete")
        self.assertEqual(self.store.take_job(job_id)["result"], {"apps": []})
        self.assertIsNone(self.store.job(job_id))

    def test_server_time_and_online_follow_worker_clock_despite_booth_drift(self) -> None:
        from unittest.mock import patch

        booth_wall = [1_800_000_000 - 2880]  # 48 minutes behind worker clock
        booth_mono = [100.0]
        with patch("troll_booth.store.time.time", side_effect=lambda: booth_wall[0]), patch(
            "troll_booth.store.time.monotonic", side_effect=lambda: booth_mono[0]
        ):
            self.store.heartbeat("local", "1.0", [], worker_time=1_800_000_000)
            # Booth wall clock jumps +3.2 hours while only 5 monotonic seconds pass.
            booth_wall[0] += 11520
            booth_mono[0] += 5.0
            status = self.store.status()
            self.assertEqual(status["clock_source"], "worker")
            self.assertEqual(status["server_time"], 1_800_000_005)
            self.assertEqual(status["workers"][0]["last_seen"], 1_800_000_000)
            self.assertEqual(status["workers"][0]["age_seconds"], 5)
            self.assertTrue(status["workers"][0]["online"])

            # Exceeding 30 monotonic seconds marks worker offline without wall-clock jumps.
            booth_mono[0] += 30.0
            status_stale = self.store.status()
            self.assertEqual(status_stale["workers"][0]["age_seconds"], 35)
            self.assertFalse(status_stale["workers"][0]["online"])

    def test_worker_heartbeat_sends_worker_time(self) -> None:
        from unittest.mock import patch
        from troll_booth import worker as worker_mod

        sent: list[tuple[str, dict]] = []

        def fake_request(base: str, token: str, path: str, payload: dict) -> dict:
            sent.append((path, payload))
            return {}

        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            config = root / "apps.json"
            config.write_text('{"apps": []}', encoding="utf-8")
            history = root / "history.sqlite3"
            with patch.object(worker_mod, "_request", side_effect=fake_request), patch(
                "troll_booth.worker.time.time", return_value=1_800_000_123
            ):
                worker_mod.run("http://127.0.0.1:8765", "tok", config, history, "w1", once=True)
        hb = [p for path, p in sent if path == "/worker/heartbeat"]
        self.assertEqual(len(hb), 1)
        self.assertEqual(hb[0]["worker_time"], 1_800_000_123)


class ConversationTests(unittest.TestCase):
    def test_history_is_searchable_and_hash_chained(self) -> None:
        with tempfile.TemporaryDirectory() as directory:
            store = ConversationStore(Path(directory) / "history.sqlite3")
            first = store.append("ops", "sean", "Check the Pixelfed queue", ticket_id="TW-12")
            second = store.append("ops", "claude-pm", "Pixelfed queue is clear", ticket_id="TW-12")
            messages = store.messages("ops")
            self.assertEqual([message["id"] for message in messages], [first, second])
            self.assertEqual(messages[1]["previous_hash"], messages[0]["message_hash"])
            self.assertEqual(store.search("Pixelfed")[0]["room_id"], "ops")

    def test_worker_reads_local_history_only_through_declared_capabilities(self) -> None:
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            config = root / "apps.json"
            config.write_text('{"apps": []}', encoding="utf-8")
            history = root / "history.sqlite3"
            messages = ConversationStore(history)
            messages.append("build", "codex", "TROLL BOOTH is healthy")
            registry = CapabilityRegistry(config, history)
            result = registry.execute("conversation.search", {"query": "healthy"})
            self.assertEqual(result["messages"][0]["sender"], "codex")

    def test_authenticated_actor_posts_and_scope_conflicts_are_rejected(self) -> None:
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            config = root / "apps.json"
            config.write_text('{"apps": []}', encoding="utf-8")
            history = root / "history.sqlite3"
            registry = CapabilityRegistry(config, history)

            posted = registry.execute(
                "conversation.post",
                {"room_id": "build", "body": "I am changing the bridge"},
                actor="claude-pm",
            )
            self.assertTrue(posted["posted"])
            self.assertEqual(ConversationStore(history).messages("build")[0]["sender"], "claude-pm")

            claimed = registry.execute(
                "scope.claim", {"scope": "tools/troll-booth", "task_id": "TB-2"}, actor="claude-pm"
            )
            self.assertTrue(claimed["claimed"])
            conflict = registry.execute(
                "scope.claim", {"scope": "tools/troll-booth", "task_id": "TB-3"}, actor="codex"
            )
            self.assertFalse(conflict["claimed"])
            self.assertEqual(conflict["conflict"]["actor"], "claude-pm")
            self.assertFalse(
                registry.execute("scope.release", {"scope": "tools/troll-booth"}, actor="codex")["released"]
            )
            self.assertTrue(
                registry.execute("scope.release", {"scope": "tools/troll-booth"}, actor="claude-pm")["released"]
            )


class OAuthTests(unittest.TestCase):
    def test_owner_code_approves_one_request(self) -> None:
        with tempfile.TemporaryDirectory() as directory:
            store = BoothStore(Path(directory) / "booth.sqlite3")
            provider = BoothOAuthProvider(store, "https://booth.example")
            client = OAuthClientInformationFull(
                client_id="claude-test",
                redirect_uris=[AnyUrl("https://claude.ai/api/mcp/auth_callback")],
                token_endpoint_auth_method="none",
                grant_types=["authorization_code", "refresh_token"],
                response_types=["code"],
                scope="booth:read",
            )
            params = AuthorizationParams(
                state="state",
                scopes=["booth:read"],
                code_challenge="challenge",
                redirect_uri=AnyUrl("https://claude.ai/api/mcp/auth_callback"),
                redirect_uri_provided_explicitly=True,
                resource="https://booth.example/mcp",
            )
            approval_url = asyncio.run(provider.authorize(client, params))
            request_id = approval_url.rsplit("=", 1)[1]
            code = store.issue_pair_code("claude-pm", ["booth:read"], ttl=60)
            redirect = provider.approve(request_id, code)
            self.assertIn("https://claude.ai/api/mcp/auth_callback", redirect)
            self.assertIsNone(provider.approve(request_id, code))

    def test_pairing_can_retry_after_an_incomplete_request(self) -> None:
        for client_id, scopes in [("", ["booth:read"]), ("retry-client", ["booth:write"])]:
            with self.subTest(client_id=client_id, scopes=scopes), tempfile.TemporaryDirectory() as directory:
                store = BoothStore(Path(directory) / "booth.sqlite3")
                provider = BoothOAuthProvider(store, "https://booth.example")
                callback = AnyUrl("https://claude.ai/api/mcp/auth_callback")
                client = OAuthClientInformationFull(client_id="retry-client", redirect_uris=[callback])
                client.client_id = client_id
                params = AuthorizationParams(
                    state="state",
                    scopes=scopes,
                    code_challenge="challenge",
                    redirect_uri=callback,
                    redirect_uri_provided_explicitly=True,
                )
                request_id = asyncio.run(provider.authorize(client, params)).rsplit("=", 1)[1]
                code = store.issue_pair_code("claude-pm", ["booth:read"], ttl=60)

                self.assertIsNone(provider.approve(request_id, code))
                self.assertIn(request_id, provider.pending)
                self.assertFalse(provider.codes)

                client.client_id = "retry-client"
                params.scopes = ["booth:read"]
                self.assertIsNotNone(provider.approve(request_id, code))
                self.assertEqual(next(iter(provider.codes.values())).scopes, ["booth:read"])
                self.assertIsNone(store.consume_pair_code(code))

    def test_write_scope_is_granted_only_when_requested_and_owner_approved(self) -> None:
        with tempfile.TemporaryDirectory() as directory:
            store = BoothStore(Path(directory) / "booth.sqlite3")
            provider = BoothOAuthProvider(store, "https://booth.example")
            client = OAuthClientInformationFull(
                client_id="claude-write-test",
                redirect_uris=[AnyUrl("https://claude.ai/api/mcp/auth_callback")],
                token_endpoint_auth_method="none",
                grant_types=["authorization_code", "refresh_token"],
                response_types=["code"],
                scope="booth:read booth:write",
            )
            params = AuthorizationParams(
                state="state",
                scopes=["booth:read", "booth:write"],
                code_challenge="challenge",
                redirect_uri=AnyUrl("https://claude.ai/api/mcp/auth_callback"),
                redirect_uri_provided_explicitly=True,
                resource="https://booth.example/mcp",
            )
            approval_url = asyncio.run(provider.authorize(client, params))
            request_id = approval_url.rsplit("=", 1)[1]
            code = store.issue_pair_code("claude-pm", ["booth:read", "booth:write"], ttl=60)
            provider.approve(request_id, code)
            issued = next(iter(provider.codes.values()))
            self.assertEqual(issued.scopes, ["booth:read", "booth:write"])

    def test_owner_write_code_steps_up_a_client_that_only_requests_read(self) -> None:
        with tempfile.TemporaryDirectory() as directory:
            store = BoothStore(Path(directory) / "booth.sqlite3")
            provider = BoothOAuthProvider(store, "https://booth.example")
            client = OAuthClientInformationFull(
                client_id="claude-read-registration",
                redirect_uris=[AnyUrl("https://claude.ai/api/mcp/auth_callback")],
                token_endpoint_auth_method="none",
                grant_types=["authorization_code", "refresh_token"],
                response_types=["code"],
                scope="booth:read",
            )
            params = AuthorizationParams(
                state="state",
                scopes=["booth:read"],
                code_challenge="challenge",
                redirect_uri=AnyUrl("https://claude.ai/api/mcp/auth_callback"),
                redirect_uri_provided_explicitly=True,
                resource="https://booth.example/mcp",
            )
            approval_url = asyncio.run(provider.authorize(client, params))
            request_id = approval_url.rsplit("=", 1)[1]
            code = store.issue_pair_code("claude-pm", ["booth:read", "booth:write"], ttl=60)
            provider.approve(request_id, code)
            issued = next(iter(provider.codes.values()))
            self.assertEqual(issued.scopes, ["booth:read", "booth:write"])


class NamedSeatTests(unittest.TestCase):
    def test_oauth_preserves_paired_seat_across_exchange_and_refresh(self) -> None:
        with tempfile.TemporaryDirectory() as directory:
            store = BoothStore(Path(directory) / "booth.sqlite3")
            provider = BoothOAuthProvider(store, "https://trollbooth.example")
            client = OAuthClientInformationFull(
                client_id="client-1",
                redirect_uris=[AnyUrl("https://claude.ai/api/mcp/auth_callback")],
            )
            asyncio.run(provider.register_client(client))
            params = AuthorizationParams(
                state="s1",
                scopes=["booth:read", "booth:write"],
                code_challenge="challenge",
                redirect_uri=AnyUrl("https://claude.ai/api/mcp/auth_callback"),
                redirect_uri_provided_explicitly=True,
                resource=None,
            )
            approve_url = asyncio.run(provider.authorize(client, params))
            req_id = approve_url.split("request=")[1]
            pair_code = store.issue_pair_code("claude-pm-2", ["booth:read", "booth:write"], ttl=60)
            redirect_url = provider.approve(req_id, pair_code)
            self.assertIsNotNone(redirect_url)
            auth_code_str = redirect_url.split("code=")[1].split("&")[0]
            auth_code = asyncio.run(provider.load_authorization_code(client, auth_code_str))
            self.assertIsNotNone(auth_code)
            tok = asyncio.run(provider.exchange_authorization_code(client, auth_code))
            access = asyncio.run(provider.load_access_token(tok.access_token))
            self.assertIsNotNone(access)
            self.assertEqual(access.subject, "claude-pm-2")

            refresh = asyncio.run(provider.load_refresh_token(client, tok.refresh_token))
            self.assertIsNotNone(refresh)
            refreshed = asyncio.run(provider.exchange_refresh_token(client, refresh, ["booth:read"]))
            refreshed_access = asyncio.run(provider.load_access_token(refreshed.access_token))
            self.assertEqual(refreshed_access.subject, "claude-pm-2")

    def test_search_filters_by_sender_seat_leaving_old_history_intact(self) -> None:
        with tempfile.TemporaryDirectory() as directory:
            hist = ConversationStore(Path(directory) / "history.sqlite3")
            hist.ensure_room("archive-recovery", "Archive Recovery")
            hist.append("archive-recovery", "claude", "legacy deploy note")
            hist.append("archive-recovery", "claude-code", "new deploy note")
            all_hits = hist.search("deploy", "archive-recovery")
            self.assertEqual(len(all_hits), 2)
            code_hits = hist.search("deploy", "archive-recovery", sender="claude-code")
            self.assertEqual([h["sender"] for h in code_hits], ["claude-code"])
            legacy_hits = hist.search("deploy", "archive-recovery", sender="claude")
            self.assertEqual([h["sender"] for h in legacy_hits], ["claude"])


class WorkerTests(unittest.TestCase):
    def test_only_declared_capability_command_runs(self) -> None:
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            helper = root / "caps.py"
            helper.write_text('import json; print(json.dumps({"schema_version": 1, "capabilities": []}))', encoding="utf-8")
            config = root / "apps.json"
            config.write_text(
                json.dumps(
                    {
                        "apps": [
                            {
                                "slug": "test-app",
                                "name": "Test App",
                                "capabilities_command": [sys.executable, str(helper)],
                            }
                        ]
                    }
                ),
                encoding="utf-8",
            )
            registry = CapabilityRegistry(config)
            self.assertEqual(registry.execute("apps.list", {})["apps"][0]["slug"], "test-app")
            self.assertEqual(registry.execute("apps.capabilities", {"app": "test-app"})["schema_version"], 1)
            with self.assertRaises(ValueError):
                registry.execute("shell", {"command": "whoami"})


if __name__ == "__main__":
    unittest.main()

# ===== SNAPSMACK EOF =====
