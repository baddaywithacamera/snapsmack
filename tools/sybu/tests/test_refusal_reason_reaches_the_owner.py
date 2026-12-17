"""SS-1977: when New Post refuses a photograph, the row says why, not "422 Client Error"."""

import os
import sys

from PIL import Image

sys.path[:0] = [os.path.join(os.path.dirname(__file__), ".."),
                os.path.join(os.path.dirname(__file__), "..", "..", "_shared")]

import poster


class Reply:
    def __init__(self, status, text):
        self.status_code, self.text, self.url = status, text, "https://site.example/smack-post-solo.php"

    def raise_for_status(self):
        if self.status_code >= 400:
            raise RuntimeError(f"{self.status_code} Client Error")


def send(tmp_path, monkeypatch, reply):
    Image.new("RGB", (60, 40), "red").save(tmp_path / "a.jpg")
    client = poster.SnapSmackClient("https://site.example", "k" * 64)
    monkeypatch.setattr(client.session, "post", lambda *a, **k: reply)
    entry = poster.ManifestEntry(file="a.jpg", title="A", tags="", colors="")
    return client.post_image(entry, str(tmp_path), poster.SiteData(), max_width_landscape=3840, max_height_portrait=3840)


def test_the_sites_reason_is_shown(tmp_path, monkeypatch):
    why = "Image is 5184\u00d73456 (17.9 MP). SNAPSMACK accepts display images up to 16 MP."
    result = send(tmp_path, monkeypatch, Reply(422, why))
    assert result.success is False
    assert why in result.message
    assert "422" not in result.message


def test_a_posted_photograph_still_counts(tmp_path, monkeypatch):
    assert send(tmp_path, monkeypatch, Reply(200, "success:12:34")).success is True
# ===== SNAPSMACK EOF =====
