"""Regression tests for SS-1444: shared library path parity, real catalog counts, and off-UI browse_local."""

import json
import os
import sys
import time

os.environ.setdefault("QT_QPA_PLATFORM", "offscreen")

from PySide6.QtWidgets import QApplication

ROOT = os.path.abspath(os.path.join(os.path.dirname(__file__), "..", "..", ".."))
TOOL = os.path.join(ROOT, "tools", "gyss")
COLDSNAP = os.path.join(ROOT, "tools", "coldsnap")
SHARED = os.path.join(ROOT, "tools", "_shared")
for d in (SHARED, TOOL, COLDSNAP):
    if d not in sys.path:
        sys.path.insert(0, d)

import gyss_qt  # noqa: E402
import snap_home  # noqa: E402
import snap_library  # noqa: E402
import published_photo_cache  # noqa: E402


def test_coldsnap_and_gyss_resolve_identical_shared_library_path(tmp_path, monkeypatch):
    monkeypatch.setenv("SNAPSMACK_HOME", str(tmp_path / "home"))
    site = "https://example.org/"
    win = gyss_qt.Window()
    try:
        win.profile = {"name": "Site", "site_url": site, "api_key": "k"}
        idx_path, meta_path = win.paths()
        gyss_root = os.path.dirname(idx_path)
        assert os.path.dirname(meta_path) == gyss_root
        assert os.path.normcase(os.path.abspath(gyss_root)) == os.path.normcase(
            os.path.abspath(snap_home.site_dir("https://example.org"))
        )
        # COLD SNAP's published_photo_cache and snap_library resolve inside the same site_dir.
        cold_cache_dir = str(published_photo_cache._root(site))
        assert os.path.normcase(os.path.abspath(os.path.dirname(cold_cache_dir))) == \
            os.path.normcase(os.path.abspath(gyss_root))
        assert os.path.normcase(os.path.abspath(os.path.dirname(os.path.dirname(snap_library._db_path(site))))) == \
            os.path.normcase(os.path.abspath(gyss_root))
    finally:
        win.close()


def test_library_status_reads_shared_catalog_counts_when_index_absent(tmp_path, monkeypatch):
    monkeypatch.setenv("SNAPSMACK_HOME", str(tmp_path / "home"))
    site = "https://example.org"
    snap_library.sync_from_sybu_data(site, {
        "synced_at": "2026-12-31 04:00:00",
        "categories": [{"id": 1, "name": "Street"}],
        "albums": [{"id": 2, "name": "Night"}],
    })
    for idx in range(3):
        snap_library.upsert_asset(site, {
            "asset_id": f"a{idx}",
            "orig_name": f"img_{idx}.jpg",
            "title": f"Photo {idx}",
            "source_ref": f"img:{idx}",
        })

    app = QApplication.instance() or QApplication([])
    win = gyss_qt.Window()
    try:
        win.profile = {"name": "Site", "site_url": site, "api_key": "k"}
        win.library_status()
        app.processEvents()
        text = win.lib_status.text()
        assert "3 photographs saved locally" in text
        assert snap_library.synced_at(site) in text
        assert "never" not in text
        cat_labels = [win.cat.itemText(i) for i in range(win.cat.count())]
        alb_labels = [win.alb.itemText(i) for i in range(win.alb.count())]
        assert "Street" in cat_labels
        assert "Night" in alb_labels
        assert win.cat.isEnabled() is False
        assert win.alb.isEnabled() is False
        assert "sync GYSS" in win.cat.itemText(0)
    finally:
        win.close()


def test_browse_local_loads_off_ui_thread_with_progress(tmp_path, monkeypatch):
    monkeypatch.setenv("SNAPSMACK_HOME", str(tmp_path / "home"))
    site = "https://example.org"
    app = QApplication.instance() or QApplication([])
    win = gyss_qt.Window()
    try:
        win.profile = {"name": "Site", "site_url": site, "api_key": "k"}
        idx_path, _ = win.paths()
        site_root = os.path.dirname(idx_path)
        thumbs_dir = os.path.join(site_root, "thumbs")
        os.makedirs(thumbs_dir, exist_ok=True)
        from PIL import Image
        Image.new("RGB", (16, 16), (40, 120, 200)).save(os.path.join(thumbs_dir, "1.jpg"))
        images = {
            str(i): {
                "id": i, "title": f"Shot {i}", "sort_order": i, "orientation": 0,
                **({"thumb_file": "thumbs/1.jpg"} if i == 1 else {}),
            }
            for i in range(1, 26)
        }
        with open(idx_path, "w", encoding="utf-8") as handle:
            json.dump({"images": images}, handle)

        seen_progress = []
        win.worker.progress.connect(lambda t, n, tot: seen_progress.append((t, n, tot)))

        win.browse_local()
        assert win.busy is True

        deadline = time.monotonic() + 10.0
        while win.busy and time.monotonic() < deadline:
            app.processEvents()
            time.sleep(0.01)

        assert win.busy is False
        assert win.photo_list.count() == 25
        assert len(seen_progress) >= 2
        shot1 = next(
            win.photo_list.item(i) for i in range(win.photo_list.count())
            if win.photo_list.item(i).data(0x0100)["id"] == 1
        )
        assert not shot1.icon().isNull()
    finally:
        win.close()


def test_browse_local_falls_back_to_shared_catalog_when_index_missing(tmp_path, monkeypatch):
    monkeypatch.setenv("SNAPSMACK_HOME", str(tmp_path / "home"))
    site = "https://example.org"
    media_dir = snap_home.site_media_dir(site)
    os.makedirs(media_dir, exist_ok=True)
    from PIL import Image
    Image.new("RGB", (16, 12), (200, 80, 40)).save(os.path.join(media_dir, "shot1.jpg"))

    for entry in (
        {
            "asset_id": "a1",
            "media_path": "shot1.jpg",
            "orig_name": "shot1.jpg",
            "title": "Shared Shot",
            "source_ref": "img:42",
            "width": 16,
            "height": 12,
        },
        {
            "asset_id": "a2",
            "orig_name": "shot2.jpg",
            "title": "Shared Two",
            "width": 12,
            "height": 16,
        },
    ):
        snap_library.upsert_asset(site, entry)

    app = QApplication.instance() or QApplication([])
    win = gyss_qt.Window()
    try:
        win.profile = {"name": "Site", "site_url": site, "api_key": "k"}
        idx_path, _ = win.paths()
        assert not os.path.exists(idx_path)

        win.browse_local()
        deadline = time.monotonic() + 10.0
        while win.busy and time.monotonic() < deadline:
            app.processEvents()
            time.sleep(0.01)

        assert win.busy is False
        assert win.photo_list.count() == 2
        items = [win.photo_list.item(i) for i in range(win.photo_list.count())]
        by_id = {it.data(0x0100)["id"]: it for it in items}
        assert 42 in by_id
        assert by_id[42].text() == "Shared Shot"
        assert not by_id[42].icon().isNull()
        assert any(it.text() == "Shared Two" for it in items)

        # Even if a category/album filter is active, fallback rows are not emptied.
        win.cat.addItem("Street", 1)
        win.cat.setCurrentIndex(win.cat.count() - 1)
        win.browse_local()
        deadline = time.monotonic() + 10.0
        while win.busy and time.monotonic() < deadline:
            app.processEvents()
            time.sleep(0.01)
        assert win.photo_list.count() == 2
    finally:
        win.close()


def test_push_and_enrich_exclude_negative_id_fallback_rows(tmp_path, monkeypatch):
    monkeypatch.setenv("SNAPSMACK_HOME", str(tmp_path / "home"))
    site = "https://example.org"
    for entry in (
        {"asset_id": "a1", "orig_name": "shot1.jpg", "title": "Remote Shot", "source_ref": "img:42"},
        {"asset_id": "a2", "orig_name": "shot2.jpg", "title": ""},
    ):
        snap_library.upsert_asset(site, entry)

    class FakeApi:
        def __init__(self):
            self.batches = []
            self.enriched = []

        def ping(self):
            return {"site_mode": "photoblog", "sort_detail_fields": ["alt", "hashtags", "colors", "orientation"]}

        def batch(self, updates):
            self.batches.append(updates)
            return {"applied": len(updates), "conflicts": [], "failed": []}

        def enrich(self, image_id, prompt, fields, a, b):
            self.enriched.append(image_id)
            return {}

    from PySide6.QtWidgets import QMessageBox
    monkeypatch.setattr(QMessageBox, "question", lambda *a, **kw: QMessageBox.Yes)
    monkeypatch.setattr(QMessageBox, "information", lambda *a, **kw: QMessageBox.Ok)
    monkeypatch.setattr(QMessageBox, "warning", lambda *a, **kw: QMessageBox.Ok)
    monkeypatch.setattr(QMessageBox, "critical", lambda *a, **kw: QMessageBox.Ok)

    app = QApplication.instance() or QApplication([])
    win = gyss_qt.Window()
    try:
        win.profile = {"name": "Site", "site_url": site, "api_key": "k"}
        win.api = FakeApi()
        monkeypatch.setattr(win, "sync_library", lambda: None)
        win.browse_local()
        deadline = time.monotonic() + 10.0
        while win.busy and time.monotonic() < deadline:
            app.processEvents()
            time.sleep(0.01)

        # Mark only the local-only (negative id) row dirty -> push() must not call batch().
        for i in range(win.photo_list.count()):
            it = win.photo_list.item(i)
            p = dict(it.data(0x0100))
            if p["id"] < 0:
                p["dirty"] = True
                it.setData(0x0100, p)
        win.push()
        assert win.api.batches == []

        # Mark the remote (id=42) row dirty too -> push() only sends id=42.
        for i in range(win.photo_list.count()):
            it = win.photo_list.item(i)
            p = dict(it.data(0x0100))
            if p["id"] == 42:
                p["dirty"] = True
                it.setData(0x0100, p)
        win.push()
        deadline = time.monotonic() + 10.0
        while win.busy and time.monotonic() < deadline:
            app.processEvents()
            time.sleep(0.01)
        assert len(win.api.batches) == 1
        assert [row["id"] for row in win.api.batches[0]] == [42]

        # Clear dirty flags and select the local-only row -> enrich_sort_photo() must not call enrich().
        for i in range(win.photo_list.count()):
            it = win.photo_list.item(i)
            p = dict(it.data(0x0100))
            p["dirty"] = False
            it.setData(0x0100, p)
            it.setSelected(p["id"] < 0)
        win.photo_list.setCurrentRow(0)
        win.enrich_sort_photo()
        assert win.api.enriched == []
    finally:
        win.close()

# ===== SNAPSMACK EOF =====
