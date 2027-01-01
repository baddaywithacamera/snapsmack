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
        self.image, self.kept, self.headers, self.shrunk = image, [], {}, None
        self.upright = []   # a site turns a sideways photograph before it stores it

    def _reply(self, data):
        return SimpleNamespace(status_code=200, text=str(data), raise_for_status=lambda: None, json=lambda: data)

    def get(self, url, **_):
        if "/img_uploads/" in url:
            number = int(url.rsplit("/", 1)[1].split(".")[0])
            out = io.BytesIO()
            Image.new("RGB", self.shrunk or self.upright[number]).save(out, "PNG")
            return SimpleNamespace(status_code=200, content=out.getvalue(), raise_for_status=lambda: None)
        return self._reply({"publishing_policy": {"image": self.image} if self.image else {}})

    def post(self, url, files=None, **_):
        for name, part in (files or {}).items():
            if name in ("file", "image", "img_file"):
                with Image.open(io.BytesIO(part[1].read())) as im:
                    self.kept.append(im.size)
                    self.upright.append(im.size[::-1] if im.getexif().get(274, 1) == 6 else im.size)
        number = len(self.kept) - 1
        return self._reply({"status": "ok", "image_id": number + 1, "path": f"img_uploads/{number}.png",
                            "thumb": f"img_uploads/thumbs/t_{number}.png"})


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
    assert (poster.sizes.checked, poster.sizes.notes) == (5, [])
    assert ("the site's own settings" in P.size_source(poster)) is (image is not None)


@pytest.mark.parametrize("kind", ["long post", "gram"])
def test_a_site_that_stores_it_smaller_is_named(photos, kind):
    site = Site(report(3840, 3840))
    site.shrunk = (1900, 1267)
    if kind == "gram":
        poster = P.GramPoster(P.SumnaConnection("https://fixture.test", "k"))
        poster.conn.session, send = site, poster._upload_image
    else:
        poster = P.SmacktalkPoster("https://fixture.test", "k", session=site)
        send = poster._upload_one
    poster.publishing_policy()
    send(photos["land.jpg"])
    assert poster.sizes.notes == ["land.jpg: THE SITE STORED IT AT 1900x1267, NOT THE 3840x2560 THAT WAS SENT."]
    site.get = lambda *a, **k: (_ for _ in ()).throw(OSError("offline"))
    send(photos["small.jpg"])
    assert "could not be checked" in poster.sizes.notes[-1] and poster.sizes.checked == 0


@pytest.mark.parametrize("scenario", ["native", "fallback", "body limit"])
def test_solo_upload_uses_native_thumbnails_from_the_sent_image(photos, monkeypatch, scenario):
    import snap_thumbs

    image = photos["land.png"]
    with Image.new("RGBA", (1200, 800), (64, 64, 64, 71)) as original:
        original.save(image.local_path)
    with open(image.local_path, "rb") as stream:
        source = stream.read()
    if scenario == "fallback":
        def unavailable(*_args, **_kwargs):
            raise OSError("fixture scratch unavailable")
        monkeypatch.setattr(snap_thumbs, "generate_thumbs", unavailable)

    seen = []

    class SoloSite(Site):
        def post(self, _url, files=None, **_options):
            posted = {}
            for field, (_, stream, mime) in files.items():
                with Image.open(io.BytesIO(stream.read())) as photo:
                    posted[field] = (photo.size, photo.getpixel((0, 0))[3], mime, stream.name)
            seen.append(posted)
            if scenario == "body limit" and len(seen) == 1:
                return SimpleNamespace(status_code=413, text="")
            return self._reply("success")

    site = SoloSite(report(750, 750))
    conn = P.SumnaConnection("https://fixture.test", "k")
    conn.session = site
    monkeypatch.setattr(conn, "gallery_file", lambda _id: "")
    poster = P.SoloPoster(conn)
    poster.publishing_policy()
    draft = P.Draft(draft_id="fixture", kind="solo", mode="solo", title="Photo", images=[image])
    assert poster.sync_solo(draft).ok
    with open(image.local_path, "rb") as stream:
        assert stream.read() == source
    assert seen[-1]["img_file"][:3] == ((750, 500), 71, "image/png")
    if scenario != "fallback":
        expected = {"square": (400, 400), "aspect": (750, 500), "medium": (600, 400)}
        for kind, size in expected.items():
            thumb = seen[0]["solo_thumb_" + kind]
            assert thumb[:3] == (size, 71, "image/png")
            assert not os.path.exists(thumb[3])
    if scenario != "native":
        assert set(seen[-1]) == {"img_file"}
    assert len(seen) == (2 if scenario == "body limit" else 1)


@pytest.mark.parametrize("desktop_can_prepare", [True, False])
def test_gram_upload_builds_thumbnails_from_sent_image(photos, tmp_path, monkeypatch, desktop_can_prepare):
    import snap_thumbs

    image = photos["small.jpg"]
    # Put the chosen focal point entirely inside the red half of the photo.
    with Image.new("RGB", (1200, 800), "blue") as original:
        original.paste("red", (600, 0, 1200, 800))
        original.save(image.local_path, "JPEG")
    image.focus_x = 100
    image.zoom = 200
    existing = tmp_path / "preview.jpg"
    with Image.new("RGB", (400, 400), "green") as preview:
        preview.save(existing)
    image.thumb_square = str(existing)
    before = existing.read_bytes()
    if not desktop_can_prepare:
        def fail(*_args, **_kwargs):
            raise OSError("fixture scratch unavailable")
        monkeypatch.setattr(snap_thumbs, "generate_thumbs", fail)

    seen = {}
    class UploadSite(Site):
        def post(self, url, files=None, **options):
            for field, (_, stream, mime) in files.items():
                if field == "image":
                    continue
                payload = stream.read()
                with Image.open(io.BytesIO(payload)) as thumb:
                    seen[field] = (thumb.size, thumb.getpixel((0, 0)), stream.name, payload)
                assert mime == "image/jpeg"
            return super().post(url, files=files, **options)

    site = UploadSite(report(750, 750))
    poster = P.GramPoster(P.SumnaConnection("https://fixture.test", "k"))
    poster.conn.session = site
    poster.publishing_policy()
    poster._upload_image(image)
    assert site.kept == [(750, 500)]
    assert existing.read_bytes() == before
    assert image.thumb_square == str(existing)
    if desktop_can_prepare:
        assert {field: value[0] for field, value in seen.items()} == {
            "thumb_square": (400, 400), "thumb_aspect": (750, 500), "thumb_medium": (600, 400),
        }
        red, green, blue = seen["thumb_square"][1]
        assert red > 230 and green < 30 and blue < 30
        assert all(not os.path.exists(value[2]) for value in seen.values())
    else:
        assert set(seen) == {"thumb_square"}
        assert seen["thumb_square"][3] == before


def test_the_list_before_sending_says_what_is_sent(photos):
    site = Site(report(3840, 3840))
    poster = P.SmacktalkPoster("https://fixture.test", "k", session=site)
    poster.publishing_policy()
    draft = SimpleNamespace(images=[*photos.values(), O.DraftImage(local_path="gone.jpg", filename="gone.jpg")])
    assert P.photo_size_lines(poster, [draft]) == [
        "land.jpg: 5184x3456, sent at 3840x2560, quality 77", "port.jpg: 3000x4000, sent at 2880x3840, quality 77",
        "turned.jpg: 3000x4000, sent at 2880x3840, quality 77", "land.png: 3900x2600, sent at 3840x2560, quality 77",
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
