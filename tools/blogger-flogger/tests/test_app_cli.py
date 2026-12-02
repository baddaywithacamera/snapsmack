"""CLI tests for BLOGGER FLOGGER Protocol-1 automation."""

# SNAPSMACK_EOF_HEADER
# Last non-empty line must be the Python SNAPSMACK EOF marker.

import json
import sys
import tempfile
import unittest
from pathlib import Path
from types import SimpleNamespace
from unittest.mock import patch

TOOL_ROOT = Path(__file__).resolve().parents[1]
if str(TOOL_ROOT) not in sys.path:
    sys.path.insert(0, str(TOOL_ROOT))

import app_cli


SAMPLE_ATOM = """<?xml version="1.0" encoding="utf-8"?>
<feed xmlns="http://www.w3.org/2005/Atom">
  <id>tag:blogger.com,1999:blog-12345</id>
  <title>Test Blogger Site</title>
  <link rel="alternate" type="text/html" href="https://example.blogspot.com/"/>
  <entry>
    <id>tag:blogger.com,1999:blog-12345.post-1</id>
    <category scheme="http://schemas.google.com/g/2005#kind" term="http://schemas.google.com/blogger/2008/kind#post"/>
    <published>2025-01-01T12:00:00Z</published>
    <updated>2025-01-01T12:00:00Z</updated>
    <title>First Post</title>
    <content type="html">&lt;p&gt;Hello world&lt;/p&gt;</content>
    <link rel="alternate" type="text/html" href="https://example.blogspot.com/2025/01/first-post.html"/>
  </entry>
</feed>
"""


class FakeClient:
    def __init__(self, site_url, api_key):
        self.site_url = site_url
        self.api_key = api_key
        self.created_posts = []

    def preflight(self):
        return {"status": "ok", "compatible": True, "import_authorized": True, "site_mode": "smacktalk"}

    def lookup(self, source_site_id, source_type, source_id):
        return {"status": "ok", "found": False}

    def create_post(self, body):
        self.created_posts.append(body)
        return {"status": "ok", "post_id": 42}

    def verify(self, destination_type, destination_id):
        return {"status": "ok", "verified": True}


class AppCliTests(unittest.TestCase):
    def test_command_scopes_declare_write_for_import(self):
        self.assertEqual(app_cli.COMMAND_SCOPES["inspect-archive"], "inspect")
        self.assertEqual(app_cli.COMMAND_SCOPES["jobs"], "read")
        self.assertEqual(app_cli.COMMAND_SCOPES["preflight"], "read")
        self.assertEqual(app_cli.COMMAND_SCOPES["import"], "write")

    def test_jobs_empty_returns_zero(self):
        with tempfile.TemporaryDirectory() as tmp:
            with patch("snap_home.config_dir", return_value=tmp):
                res = app_cli.execute(SimpleNamespace(command="jobs"))
            self.assertEqual(res, {"jobs": [], "count": 0})

    def test_preflight_uses_saved_profile_without_exposing_key(self):
        with patch.object(app_cli.C, "profile", return_value={"site_url": "https://dest.example", "api_key": "secret_key"}), \
             patch("blogger_flogger.destination_client.DestinationClient", FakeClient):
            res = app_cli.execute(SimpleNamespace(command="preflight", site="https://dest.example"))
        self.assertEqual(res["site_url"], "https://dest.example")
        self.assertTrue(res["preflight"]["compatible"])
        self.assertNotIn("secret_key", json.dumps(res))

    def test_import_dry_run_and_apply(self):
        with tempfile.TemporaryDirectory() as tmp:
            feed = Path(tmp) / "feed.atom"
            feed.write_text(SAMPLE_ATOM, encoding="utf-8")
            fake_clients = []

            def make_client(site_url, api_key):
                c = FakeClient(site_url, api_key)
                fake_clients.append(c)
                return c

            with patch.object(app_cli.C, "profile", return_value={"site_url": "https://dest.example", "api_key": "secret_key"}), \
                 patch("snap_home.config_dir", return_value=tmp), \
                 patch("blogger_flogger.destination_client.DestinationClient", side_effect=make_client):
                plan = app_cli.execute(SimpleNamespace(
                    command="import", input=str(feed), site="https://dest.example",
                    blog_index=0, blog_id="", preserve_published=False, no_media=True,
                    no_comments=False, no_pages=False, apply=False,
                ))
                self.assertEqual(plan["status"], "planned")
                self.assertEqual(plan["selected_counts"]["posts"], 1)
                self.assertEqual(len(fake_clients[0].created_posts), 0)

                applied = app_cli.execute(SimpleNamespace(
                    command="import", input=str(feed), site="https://dest.example",
                    blog_index=0, blog_id="", preserve_published=False, no_media=True,
                    no_comments=False, no_pages=False, apply=True,
                ))
                self.assertEqual(applied["status"], "completed")
                self.assertEqual(applied["summary"].get("verified"), 1)
                self.assertTrue(Path(applied["manifest_path"]).is_file())
                self.assertTrue(Path(applied["report_path"]).is_file())
                self.assertEqual(len(fake_clients[1].created_posts), 1)
                self.assertEqual(fake_clients[1].created_posts[0]["status"], "draft")


if __name__ == "__main__":
    unittest.main()

# ===== SNAPSMACK EOF =====
