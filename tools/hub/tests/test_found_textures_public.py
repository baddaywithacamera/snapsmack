"""Every SNAP SLAPPER user gets the found textures, no key (Sean, 2026-12-04).

catalogue_source() falls back to the public foundtextures.ca catalogue with no
key when The Hub has no Found Textures site; a keyless search sends no
Authorization header; a site that has not opened its catalogue yet gets a
plain message, not a raw HTTP error.
"""

# SNAPSMACK_EOF_HEADER
#     # ===== SNAPSMACK EOF =====
# Last non-empty line of this file MUST match the line above.
# Missing or different = truncated/corrupted. Restore before saving.

import unittest
from unittest.mock import patch

import found_textures


class _Resp:
    def __init__(self, status, payload=None):
        self.status_code = status
        self._payload = payload or {}

    def json(self):
        return self._payload

    def raise_for_status(self):
        if self.status_code >= 400:
            raise RuntimeError(f"HTTP {self.status_code}")


class PublicCatalogueTests(unittest.TestCase):
    def test_no_hub_site_means_public_site_with_no_key(self):
        with patch.object(found_textures, "resolve_profile", lambda: None):
            self.assertEqual(found_textures.catalogue_source(), ("https://foundtextures.ca", ""))

    def test_hub_site_without_a_key_also_falls_back_to_public(self):
        with patch.object(found_textures, "resolve_profile", lambda: ("https://foundtextures.ca", "")):
            self.assertEqual(found_textures.catalogue_source(), ("https://foundtextures.ca", ""))

    def test_owner_connection_with_a_key_is_unchanged(self):
        with patch.object(found_textures, "resolve_profile", lambda: ("https://foundtextures.ca", "gyss-key")):
            self.assertEqual(found_textures.catalogue_source(), ("https://foundtextures.ca", "gyss-key"))

    def test_keyless_search_sends_no_authorization_header(self):
        seen = {}

        def fake_get(url, headers=None, timeout=None, allow_redirects=None):
            seen["headers"] = headers
            return _Resp(200, {"ok": True, "total": 1, "photos": [
                {"id": 1, "title": "Stone", "thumb_url": "https://foundtextures.ca/img_uploads/a/thumbs/a_s.png",
                 "highres_download_url": "https://drive.google.com/file/d/X/view"}]})
        fake = type("R", (), {"get": staticmethod(fake_get)})
        with patch.object(found_textures, "requests", fake):
            textures, total = found_textures.search("https://foundtextures.ca", "")
        self.assertEqual(seen["headers"], {})
        self.assertEqual(total, 1)
        self.assertEqual(textures[0]["full_url"], "https://foundtextures.ca/img_uploads/a/s.png")

    def test_keyless_401_says_the_site_has_not_opened_yet(self):
        fake = type("R", (), {"get": staticmethod(lambda *a, **k: _Resp(401))})
        with patch.object(found_textures, "requests", fake):
            with self.assertRaises(ValueError) as caught:
                found_textures.search("https://foundtextures.ca", "")
        self.assertIn("has not opened its catalogue", str(caught.exception))

    def test_the_editor_no_longer_demands_a_hub_site(self):
        import os
        src = open(os.path.join(os.path.dirname(__file__), "..", "slapper_qt", "editor_window.py"),
                   encoding="utf-8").read()
        body = src[src.index("    def open_textures(self):"):src.index("    def add_texture_layer(")]
        self.assertIn("found_textures.catalogue_source()", body)
        self.assertNotIn("No Found Textures site", body)
        self.assertNotIn("needs discovery", body)


if __name__ == "__main__":
    unittest.main()

# ===== SNAPSMACK EOF =====
