# SNAPSMACK_EOF_HEADER: this file must end with the canonical Python EOF marker.
"""COLD SNAP sends photographs at the size the site itself reports (SS-1974)."""

import io
import os
import sys
from types import SimpleNamespace

import pytest
from PIL import Image

sys.path.insert(0, os.path.dirname(os.path.dirname(os.path.abspath(__file__))))
import sumna_offline as O
import sumna_post as P
import sumna_resize


def report(wide, tall, resize=True, quality=77, pixels=16000000):
    return {"resize": resize, "max_width": wide, "max_height": tall,
            "jpeg_quality": quality, "max_pixels": pixels}


class Site:
    """A site that keeps exactly what it is sent, and says what it is told to say."""

    def __init__(self, image):
        self.image, self.kept, self.headers = image, [], {}

    def _reply(self, data):
        return SimpleNamespace(status_code=200, text=str(data), raise_for_status=lambda: None, json=lambda: data)

    def get(self, url, **_):
        return self._reply({"publishing_policy": {"image": self.image} if self.image else {}})

    def post(self, url, files=None, **_):
        for name, part in (files or {}).items():
            if name in ("file", "image", "img_file"):
                with Image.open(io.BytesIO(part[1].read())) as im:
                    self.kept.append(im.size)
        return self._reply({"status": "ok", "image_id": 7, "id": 7, "path": "x.jpg"})


@pytest.fixture
def photos(tmp_path, monkeypatch):
    monkeypatch.setattr(sumna_resize, "_cache_root", lambda: str(tmp_path / "cache"))
    made = {}
    for name, size, turn in (("land.jpg", (5184, 3456), 1), ("port.jpg", (3000, 4000), 1),
                             ("turned.jpg", (4000, 3000), 6), ("land.png", (3900, 2600), 1),
                             ("small.jpg", (1200, 800), 1)):
        exif = Image.Exif()
        exif[274] = turn
        Image.new("RGB", size, (90, 80, 70)).save(tmp_path / name, **({"exif": exif} if name.endswith("jpg") else {}))
        made[name] = O.DraftImage(local_path=str(tmp_path / name), filename=name)
    return made


CASES = [
    ("4K", report(3840, 3840), [(3840, 2560), (2880, 3840), (3840, 2880), (3840, 2560), (1200, 800)]),
    ("Full HD", report(1920, 1920), [(1920, 1280), (1440, 1920), (1920, 1440), (1920, 1280), (1200, 800)]),
    # The turned photograph is a portrait, so it follows the height limit.
    ("own sizes", report(3000, 2000), [(3000, 2000), (1500, 2000), (2000, 1500), (3000, 2000), (1200, 800)]),
    ("resizing off", report(1900, 1425, resize=False), [(5184, 3456), (3000, 4000), (4000, 3000), (3900, 2600), (1200, 800)]),
    ("too old to say", None, [(3840, 2560), (2880, 3840), (3840, 2880), (3840, 2560), (1200, 800)]),
]


@pytest.mark.parametrize("name,image,want", CASES, ids=[c[0] for c in CASES])
@pytest.mark.parametrize("kind", ["long post", "gram"])
def test_every_photograph_leaves_at_the_size_the_site_reported(photos, kind, name, image, want):
    site = Site(image)
    if kind == "gram":
        poster = P.GramPoster(P.SumnaConnection("https://fixture.test", "k"))
        poster.conn.session = site
        send = poster._upload_image
    else:
        poster = P.SmacktalkPoster("https://fixture.test", "k", session=site)
        send = poster._upload_one
    poster.publishing_policy()
    for im in photos.values():
        send(im)
    assert site.kept == want
    assert ("the site's own settings" in P.size_source(poster)) is (image is not None)


def test_the_list_before_sending_says_what_is_sent(photos):
    site = Site(report(3840, 3840))
    poster = P.SmacktalkPoster("https://fixture.test", "k", session=site)
    poster.publishing_policy()
    draft = SimpleNamespace(images=[*photos.values(), O.DraftImage(local_path="gone.jpg", filename="gone.jpg")])
    assert P.photo_size_lines(poster, [draft]) == [
        "land.jpg: 5184x3456, sent at 3840x2560", "port.jpg: 3000x4000, sent at 2880x3840",
        "turned.jpg: 3000x4000, sent at 2880x3840", "land.png: 3900x2600, sent at 3840x2560",
        "small.jpg: 1200x800, sent whole", "gone.jpg: size unknown"]


def test_a_photograph_the_site_will_refuse_is_named_first(photos):
    poster = P.SmacktalkPoster("https://fixture.test", "k", session=Site(report(0, 0, resize=False)))
    poster.publishing_policy()
    assert P.photo_size_lines(poster, [SimpleNamespace(images=[photos["land.jpg"]])]) == [
        "land.jpg: 5184x3456, TOO BIG, over the site's 16 megapixels"]


def test_the_site_quality_is_used(photos):
    poster = P.SmacktalkPoster("https://fixture.test", "k", session=Site(report(1920, 1920)))
    assert poster.policy["jpeg_quality"] == 85
    poster.publishing_policy()
    assert poster.policy["jpeg_quality"] == 77


@pytest.mark.parametrize("bad", [{}, {"resize": True}, report(0, 1920), report("wide", 1920), "nonsense", []])
def test_half_a_report_is_no_report(bad):
    poster = P.SmacktalkPoster("https://fixture.test", "k", session=Site(bad))
    before = dict(poster.policy)
    poster.publishing_policy()
    assert poster.policy == before
# ===== SNAPSMACK EOF =====
