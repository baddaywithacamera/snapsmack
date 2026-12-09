"""Found Textures uses public search with no Hub profile or credential."""

# SNAPSMACK_EOF_HEADER
#     # ===== SNAPSMACK EOF =====
# Last non-empty line of this file MUST match the line above.
# Missing or different = truncated/corrupted. Restore before saving.

from pathlib import Path
import shutil
import socket
import subprocess
import sys
import time
import unittest
import urllib.error
import urllib.request
from unittest.mock import patch

import found_textures


@unittest.skipUnless(shutil.which("php"), "PHP is required for the public search fixture")
class FoundTexturesPublicSearchTests(unittest.TestCase):
    def test_real_public_search_needs_no_profile_or_key(self):
        root = Path(__file__).resolve().parents[3]
        with socket.socket() as sock:
            sock.bind(("127.0.0.1", 0))
            port = sock.getsockname()[1]
        site = f"http://127.0.0.1:{port}"
        fixture = root / "tests" / "public-search-json-regression.php"
        process = subprocess.Popen(
            ["php", "-S", f"127.0.0.1:{port}", str(fixture)],
            cwd=root, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL,
        )
        try:
            for _ in range(50):
                try:
                    with socket.create_connection(("127.0.0.1", port), timeout=0.2):
                        break
                except OSError:
                    time.sleep(0.1)
            else:
                self.fail("Public search fixture did not start")
            with patch.dict(sys.modules, snap_profiles=None, snap_connections=None,
                            snap_discovery=None), patch.object(found_textures, "PUBLIC_SITE", site):
                self.assertEqual(found_textures.catalogue_source(), (site, ""))
                textures, more = found_textures.search_catalog(site, "rust", rights="clear")
                self.assertEqual([item["id"] for item in textures], [1])
                self.assertFalse(more)
                self.assertEqual(textures[0]["full_url"], site + "/img_uploads/rust.jpg")
                self.assertEqual(textures[0]["licence"], "CC0")
                first, more = found_textures.search_catalog(site, "rust", per_page=1)
                self.assertEqual([item["id"] for item in first], [2])
                self.assertTrue(more)
                second, more = found_textures.search_catalog(site, "rust", page=2, per_page=1)
                self.assertEqual([item["id"] for item in second], [1])
                self.assertFalse(more)
            authorized = urllib.request.Request(
                found_textures.search_url(site, "rust", 1),
                headers={"Authorization": "Bearer forbidden-test-value"},
            )
            with self.assertRaises(urllib.error.HTTPError) as error:
                urllib.request.urlopen(authorized, timeout=2)
            self.assertEqual(error.exception.code, 400)
        finally:
            process.terminate()
            process.wait(timeout=5)


class FoundTexturesResponseTests(unittest.TestCase):
    def test_bad_rows_do_not_discard_valid_photos_or_pagination(self):
        site = "https://foundtextures.ca"
        textures, next_page = found_textures.parse_response({
            "photos": [
                None, {"id": 1}, {"id": 2, "full_url": ["bad"]},
                {"full_url": "/missing-id.jpg"},
                {"id": 5, "full_url": "https://[invalid-host.jpg"},
                {"id": 3, "full_url": "/image.jpg", "title": []},
                {"id": 4, "full_url": "/other.jpg", "thumb_url": "/other-thumb.jpg"},
            ],
            "next_page": 2,
        }, site)
        self.assertEqual(next_page, 2)
        self.assertEqual([texture["id"] for texture in textures], [3, 4])
        self.assertEqual(textures[0]["title"], "Texture")
        self.assertEqual(textures[0]["thumb_url"], site + "/image.jpg")
        self.assertEqual(textures[0]["source_page_url"], "")
        self.assertEqual(textures[1]["thumb_url"], site + "/other-thumb.jpg")


class FoundTexturesMediaFetchTests(unittest.TestCase):
    """SECAUDIT 058 A — legacy media callers cannot send a site key."""

    def _capture_requests(self):
        calls = []

        class _Resp:
            status_code = 200
            content = b"bytes"
            def raise_for_status(self):
                pass
            def json(self):
                return {"ok": True, "photos": []}

        fake = type("Requests", (), {"get": staticmethod(
            lambda url, **kw: calls.append((url, kw)) or _Resp())})
        return fake, calls

    def test_fetch_bytes_never_sends_authorization(self):
        fake, calls = self._capture_requests()
        with patch.object(found_textures, "requests", fake):
            found_textures.fetch_bytes(
                "https://drive.google.com/uc?export=download&id=abc", "full-hub-key")
        self.assertEqual(len(calls), 1)
        headers = calls[0][1].get("headers") or {}
        self.assertNotIn("Authorization", headers)
        self.assertNotIn("full-hub-key", repr(calls))

    def test_fetch_bytes_urllib_path_never_sends_authorization(self):
        seen = {}

        class _Resp:
            def __enter__(self):
                return self
            def __exit__(self, *a):
                return False
            def read(self):
                return b"bytes"

        def fake_open(request, timeout=None):
            seen["headers"] = dict(request.header_items())
            return _Resp()

        with patch.object(found_textures, "requests", None), \
                patch.object(found_textures.urllib.request, "urlopen", fake_open):
            found_textures.fetch_bytes("https://example.org/x.jpg", "full-hub-key")
        self.assertNotIn("authorization", {k.lower() for k in seen["headers"]})

    def test_fetch_bytes_refuses_non_web_schemes(self):
        with self.assertRaises(ValueError):
            found_textures.fetch_bytes("file:///etc/passwd", None)


if __name__ == "__main__":
    unittest.main()

# ===== SNAPSMACK EOF =====
