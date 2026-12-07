"""Cloud Sync mirrors SNAPSMACK backups only (Sean, room 11751; 7 Dec 2026).

The engine used to copy every file in any source folder to any destination.
It now copies only files SUYB writes (site backup ZIPs, SLAP HAPPY packages,
the cloud state index), leaves everything else alone, and stops with a plain
message when the source holds no SNAPSMACK backups at all.

Fake cloud clients only: nothing here talks to a real provider.
"""

# SNAPSMACK_EOF_HEADER

import os
import sys

import pytest

HERE = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
if HERE not in sys.path:
    sys.path.insert(0, HERE)

import cloud_sync_engine
from cloud_sync_engine import CloudSyncEngine, NOT_BACKUPS_MESSAGE, is_snapsmack_backup_file


def test_only_files_suyb_writes_count_as_backups():
    yes = ["photowalk-ing_backup_2026-12-07_08-00-00.zip",
           "SLAP-HAPPY-full-20261207T080000Z.zip",
           "SLAP-HAPPY-incremental-20261207T080000Z.zip",
           "Photo-Walk-cloud-state.json",
           # Case doesn't matter (Muse 14564): hand-renamed backups still count.
           "PHOTOWALK-ING_BACKUP_2026-12-07_08-00-00.ZIP",
           "slap-happy-full-20261207T080000Z.zip",
           "Photo-Walk-CLOUD-STATE.JSON"]
    no = ["IMG_0001.jpg", "frame.CR3", "high-res-texture.tif", "notes.txt",
          "holiday.zip", "backup.zip", "edit.slapper", "something_backup_.txt",
          "cloud-state.json.bak", ""]
    for name in yes:
        assert is_snapsmack_backup_file(name), name
    for name in no:
        assert not is_snapsmack_backup_file(name), name


class FakeSource:
    def __init__(self, names):
        self.names = names

    def list_files(self, *a, **k):
        return [{"id": f"id-{i}", "name": n, "size": 10, "md5Checksum": f"m{i}",
                 "modifiedTime": "2026-12-07T00:00:00Z"} for i, n in enumerate(self.names)]


class FakeDest:
    def __init__(self):
        self.listed = False

    def list_files(self, *a, **k):
        self.listed = True
        return []


def run_engine(monkeypatch, tmp_path, names):
    src, dst = FakeSource(names), FakeDest()
    monkeypatch.setattr(CloudSyncEngine, "_build_client",
                        staticmethod(lambda provider, config, prefix, source=False:
                                     src if source else dst))
    monkeypatch.setattr(CloudSyncEngine, "_manifest_dir", staticmethod(lambda: str(tmp_path)))
    logs, done = [], []
    engine = CloudSyncEngine({"name": "job", "source_provider": "google_drive",
                              "dest_provider": "box"},
                             on_log=logs.append, on_progress=lambda *_: None,
                             on_stats=lambda *_, **__: None, on_done=done.append)
    engine.run()
    return done[0], logs, dst


def test_a_source_with_no_backups_stops_and_says_why(monkeypatch, tmp_path):
    result, logs, dst = run_engine(monkeypatch, tmp_path,
                                   ["IMG_0001.jpg", "frame.CR3", "texture-4k.tif"])
    assert result["ok"] is False
    assert result["error"] == NOT_BACKUPS_MESSAGE
    assert "SNAPSMACK backups only" in result["error"]
    assert result["files_synced"] == 0
    assert result["files_not_backups"] == 3
    assert not dst.listed, "it stopped before touching the destination"
    assert any(NOT_BACKUPS_MESSAGE in line for line in logs)


def test_a_mixed_source_leaves_the_non_backups_alone(monkeypatch, tmp_path):
    copied = []
    monkeypatch.setattr(CloudSyncEngine, "_transfer_one",
                        lambda self, *a, **k: copied.append(a), raising=False)
    result, logs, dst = run_engine(monkeypatch, tmp_path,
                                   ["site_backup_2026-12-07_08-00-00.zip", "IMG_0001.jpg"])
    assert result["files_not_backups"] == 1
    assert any("not SNAPSMACK backups" in line for line in logs)
    assert dst.listed, "the backup file went on to the normal sync path"
    assert result["error"] != NOT_BACKUPS_MESSAGE


def test_the_old_general_example_is_gone_from_the_spec():
    spec = open(os.path.join(HERE, "SPEC_cloud_to_cloud.md"), encoding="utf-8").read()
    assert "foundtextures" not in spec.lower()
    assert "SNAPSMACK backups only" in spec

# ===== SNAPSMACK EOF =====
