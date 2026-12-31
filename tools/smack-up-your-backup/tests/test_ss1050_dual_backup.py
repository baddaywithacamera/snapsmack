"""Exercise both cloud destinations through the same backup and media restore.

# SNAPSMACK_EOF_HEADER
# Last non-empty line must be the Python SNAPSMACK EOF marker.
"""

import json
from pathlib import Path
import sys

import pytest

sys.path.insert(0, str(Path(__file__).resolve().parents[1]))

import backup_engine
import cloud_client
from checkpoint import BackupCheckpoint
from restore_engine import RestoreEngine


def test_credentials_do_not_cross_provider_boundaries():
    defaults = {"cloud_provider": "google_drive", "cloud_credentials_file": "drive.json",
                "cloud_folder_id": "drive-folder"}
    assert cloud_client.backup_destinations(
        {"secondary_cloud_provider": "box"}, defaults
    ) == [("google_drive", "drive.json", "drive-folder"), ("box", "", "")]
    assert cloud_client.backup_destination({"cloud_provider": "box"}, defaults) == ("box", "", "")


@pytest.mark.parametrize("failure", [None, "google_drive", "box"])
def test_backup_and_independent_restore(tmp_path, monkeypatch, failure):
    media_path = "img_uploads/photo.jpg"
    media_bytes = b"fixture photo bytes"
    restored = {}
    reported = []
    messages = []
    profile = {
        "name": "Fixture",
        "site_url": "https://example.invalid",
        "backup_dir": str(tmp_path / "backup"),
        "cloud_provider": "google_drive",
        "cloud_credentials_file": "drive.json",
        "cloud_folder_id": "drive-folder",
        "secondary_cloud_provider": "box",
        "secondary_cloud_credentials_file": "box.json",
        "secondary_cloud_folder_id": "box-folder",
    }

    class Site:
        def __init__(self, *args):
            pass

        def login(self, *_):
            return True

        def download_sql_dump(self, path, **_):
            Path(path).write_bytes(b"CREATE TABLE fixture (id INT);")

        def fetch_inventory(self):
            return {"snapsmack_version": "0.7.1055D",
                    "stats": {"total_media_bytes": len(media_bytes)},
                    "files": {media_path: {"restores_to": media_path,
                                           "size": len(media_bytes), "bundled": False}}}

        def report_backup_complete(self, status, size, destination):
            reported.append((status, destination))

    class Transfer:
        def connect(self):
            pass

        def disconnect(self):
            pass

        def download_file(self, name, local, **_):
            assert name == media_path
            Path(local).parent.mkdir(parents=True, exist_ok=True)
            Path(local).write_bytes(media_bytes)
            return True, ""

        def ensure_directory_tree(self, _):
            pass

        def build_remote_index(self):
            return {}

        def upload_file(self, local, name, **_):
            restored[name] = Path(local).read_bytes()
            return True

        def get_remote_size(self, name):
            return len(restored[name])

    class Destination:
        def __init__(self, provider, credentials, folder):
            assert (credentials, folder) == (
                ("drive.json", "drive-folder") if provider == "google_drive"
                else ("box.json", "box-folder"))
            self.provider = provider
            self.files = {}
            self.attempts = 0

        def upload_file(self, path, name, **_):
            self.attempts += 1
            if self.provider == failure:
                raise RuntimeError("credential-sentinel")
            self.files["same-id"] = (name, Path(path).read_bytes())
            return "same-id"

        def verify_upload(self, file_id, path):
            return self.files[file_id][1] == Path(path).read_bytes()

        def list_files(self, name_filter=""):
            return [{"id": key, "name": name, "size": len(data)}
                    for key, (name, data) in self.files.items() if name_filter in name]

        def upload_json(self, data, name):
            self.files["index"] = (name, json.dumps(data).encode())

        def download_file(self, file_id, path, **_):
            Path(path).write_bytes(self.files[file_id][1])

    destinations = {}

    def client(provider):
        def connect(credentials, folder):
            if provider not in destinations:
                destinations[provider] = Destination(provider, credentials, folder)
            return destinations[provider]
        return connect

    monkeypatch.setattr(cloud_client, "DriveClient", client("google_drive"))
    monkeypatch.setattr(cloud_client, "BoxClient", client("box"))
    monkeypatch.setattr(backup_engine, "SnapSmackSession", Site)
    monkeypatch.setattr(backup_engine.transport, "make_client", lambda *_, **__: Transfer())
    monkeypatch.setattr(backup_engine.config_module, "effective_backup_key", lambda _: "fixture")
    monkeypatch.setattr(backup_engine, "load_backup_state", lambda _: {})
    monkeypatch.setattr(backup_engine, "save_backup_state", lambda *_: True)

    result = backup_engine.BackupEngine(profile, include_settings=False, on_log=messages.append).run()
    assert result["success"] is (failure is None)
    assert result["zip_verified"]
    assert result["cloud_verified"] is (failure is None)
    assert bool(BackupCheckpoint.load(profile["backup_dir"], "Fixture")) is bool(failure)
    assert reported[0][0] == ("clean" if failure is None else "partial")
    assert "credential-sentinel" not in str(result) + str(messages)
    if failure:
        assert any(cloud_client.backup_provider_label(failure) in error for error in result["errors"])

    archive = Path(result["zip_path"]).read_bytes()
    restored_from = []
    for provider, destination in destinations.items():
        assert destination.attempts == 1
        assert result["cloud_copies"][provider]["verified"] is (provider != failure)
        if provider == failure:
            continue
        assert destination.files["same-id"][1] == archive
        assert "index" in destination.files
        downloads = tmp_path / provider
        downloads.mkdir()
        restored.clear()
        restored_result = RestoreEngine(profile, on_log=messages.append).restore_from_cloud(
            "same-id", str(downloads), provider=provider)
        assert restored_result["media_restored"]
        assert restored == {media_path: media_bytes}
        restored_from.append(provider)
    assert set(restored_from) == ({"google_drive", "box"} - {failure})


# ===== SNAPSMACK EOF =====
