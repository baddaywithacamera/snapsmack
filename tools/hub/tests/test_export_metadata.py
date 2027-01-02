# SNAPSMACK_EOF_HEADER
"""Test real SLAPPER batch output against both forms of embedded GPS."""

import sys
from pathlib import Path
from types import SimpleNamespace

from PIL import Image, ImageCms
import piexif
import pytest

HUB = Path(__file__).resolve().parents[1]
sys.path[:0] = [str(HUB), str(HUB.parent / "_shared")]

from slapper_qt import library_window, prefs, publishing_contract


@pytest.fixture(autouse=True)
def _local_settings(tmp_path, monkeypatch):
    monkeypatch.setenv("SNAPSMACK_HOME", str(tmp_path / "snap-home"))


def _fixture(path):
    profile = ImageCms.ImageCmsProfile(ImageCms.createProfile("sRGB")).tobytes()
    exif = piexif.dump({"0th": {piexif.ImageIFD.Make: b"Test camera"},
                        "GPS": {piexif.GPSIFD.GPSLatitudeRef: b"N",
                                piexif.GPSIFD.GPSLatitude: ((51, 1), (0, 1), (0, 1))}})
    xmp = (b'<x:xmpmeta xmlns:x="adobe:ns:meta/">'
           b'<rdf:RDF xmlns:rdf="http://www.w3.org/1999/02/22-rdf-syntax-ns#">'
           b'<rdf:Description xmlns:exif="http://ns.adobe.com/exif/1.0/" '
           b'xmlns:dc="http://purl.org/dc/elements/1.1/" exif:GPSLatitude="51N">'
           b'<exif:GPSLongitude>113W</exif:GPSLongitude><dc:description>Retain me</dc:description>'
           b'</rdf:Description></rdf:RDF></x:xmpmeta>')
    Image.new("RGB", (1800, 1200), "#507a85").save(
        path, icc_profile=profile, exif=exif, xmp=xmp)
    return profile


@pytest.mark.parametrize("remove_gps", [False, True])
def test_batch_export_honours_preferences(tmp_path, monkeypatch, remove_gps):
    source = tmp_path / "original.jpg"
    profile = _fixture(source)
    digest = source.read_bytes()
    destination = tmp_path / "export"
    settings = dict(prefs.DEFAULTS, strip_gps=remove_gps, export_quality=87,
                    copyright_text="The photographer")
    monkeypatch.setattr(prefs, "load", lambda: settings)

    def number(_dialog, _title, label, default, *_limits):
        if label.startswith("JPEG"):
            assert default == 87
            return default, True
        return 1200, True

    monkeypatch.setattr(library_window.QInputDialog, "getInt", number)
    dialog = SimpleNamespace(_selected_photo_paths=lambda: [str(source)],
                             _choose_destination=lambda _title: str(destination),
                             status=SimpleNamespace(showMessage=lambda *_: None))
    library_window.LibraryWindow._export_selected(dialog)
    assert source.read_bytes() == digest
    with Image.open(destination / "original.jpg") as stored:
        assert stored.size == (1200, 800)
        assert stored.info["icc_profile"] == profile
        assert stored.getexif().get(piexif.ImageIFD.Copyright) == "The photographer"
        assert bool(piexif.load(stored.info["exif"])["GPS"]) == (not remove_gps)
        xmp = stored.info["xmp"]
        assert (b"GPSLatitude" in xmp) == (not remove_gps)
        assert (b"GPSLongitude" in xmp) == (not remove_gps)
        assert b"Retain me" in xmp


@pytest.mark.parametrize("report,want", [
    ({}, (1800, 1200)),
    ({"image": {"resize": False, "max_width": 900, "max_height": 800}}, (1800, 1200)),
    ({"image": {"resize": True, "max_width": 1200, "max_height": 1100,
                "jpeg_quality": 86}}, (1200, 800)),
])
def test_blog_copy_reports_actual_size_and_ignores_stale_fallbacks(tmp_path, monkeypatch, report, want):
    source = tmp_path / "source.jpg"
    profile = _fixture(source)

    def render():
        with Image.open(source) as image:
            return image.copy()

    document = SimpleNamespace(source_path=str(source), layers=[], render=render)
    site = {"site_url": "https://fixture.example", "extras": {"max_image_width": 500},
            "portable": {"max_long_edge": 500, "jpeg_quality": 40}}
    monkeypatch.setattr(prefs, "load", lambda: dict(prefs.DEFAULTS, export_quality=93))
    target, _, manifest = publishing_contract.prepare(
        document, site, destination_override=str(tmp_path), filename_stem="send", report=report)
    with Image.open(target) as saved:
        assert saved.size == want
        assert saved.info["icc_profile"] == profile
    assert tuple(manifest["source_dimensions"]) == (1800, 1200)
    assert tuple(manifest["dimensions"]) == want
    assert manifest["quality"] == report.get("image", {}).get("jpeg_quality", 93)


def test_only_the_selected_sites_report_is_used_when_offline(monkeypatch):
    site = {"site_url": "https://fixture.example"}
    other = {"site_url": "https://other.example"}
    image = {"resize": True, "max_width": 3840, "max_height": 3840, "jpeg_quality": 86}
    monkeypatch.setattr(publishing_contract.snap_connections, "resolve",
                        lambda url, scope: {"api_key": "fixture"})

    def connected(url, **options):
        assert url == site["site_url"] + "/sybu-data.php"
        assert options["allow_redirects"] is False
        assert options["headers"]["X-Snap-Site"] == "fixture.example/"
        return SimpleNamespace(status_code=200, json=lambda: {"publishing_policy": {"image": image}})

    monkeypatch.setattr(publishing_contract.requests, "get", connected)
    report, origin = publishing_contract.fetch_site_policy(site, "local")
    assert report["image"] == image and origin == "Read from the site"

    def offline(*_args, **_kwargs):
        raise publishing_contract.requests.ConnectionError("fixture is offline")

    monkeypatch.setattr(publishing_contract.requests, "get", offline)
    cached, origin = publishing_contract.fetch_site_policy(site, "local")
    assert cached == report and report["saved_on"] in origin
    no_report, origin = publishing_contract.fetch_site_policy(other, "local")
    assert not no_report and "Full size" in origin


# ===== SNAPSMACK EOF =====
