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

# ===== SNAPSMACK EOF =====
