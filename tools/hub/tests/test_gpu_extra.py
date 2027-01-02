"""The separate NVIDIA parts (SS-2259): nothing unexpected is opened, nothing
half-finished is used, and removal takes our folder and nothing else.

No test here uses the network or needs a card.

# SNAPSMACK_EOF_HEADER
# Last non-empty line must be the Python SNAPSMACK EOF marker.
"""

import hashlib
import io
import os
import sys
import zipfile

import pytest

os.environ.setdefault("QT_QPA_PLATFORM", "offscreen")
HUB = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
sys.path.insert(0, HUB)
sys.path.insert(0, os.path.join(os.path.dirname(HUB), "_shared"))

import gpu_extra  # noqa: E402

BASE = "https://files.pythonhosted.org/packages/"


def _zip(files):
    data = io.BytesIO()
    with zipfile.ZipFile(data, "w") as archive:
        for name, body in files.items():
            archive.writestr(name, body)
    return data.getvalue()


@pytest.fixture
def server(monkeypatch):
    """Four small packages in place of the real ones, and no network."""
    served = {
        "a.whl": _zip({"cupy/__init__.py": "x = 1", "cupy/core.pyd": "binary"}),
        "b.whl": _zip({"nvidia/cuda_nvrtc/bin/n.dll": "binary"}),
    }

    def pin():
        monkeypatch.setattr(gpu_extra, "PACKAGES", tuple(
            (name, len(body), hashlib.sha256(body).hexdigest(), BASE)
            for name, body in served.items()))

    pin()
    asked = []

    def reply(address):
        gpu_extra._require_host(address)
        asked.append(address)
        return io.BytesIO(served[address.rsplit("/", 1)[1]])

    monkeypatch.setattr(gpu_extra, "_open", reply)
    monkeypatch.setattr(gpu_extra, "_check", lambda *_args: None)
    monkeypatch.setattr(gpu_extra, "bundled", lambda: False)
    monkeypatch.setattr(gpu_extra, "fits_this_program", lambda: True)
    monkeypatch.setattr(gpu_extra.time, "sleep", lambda _seconds: None)
    return type("Server", (), {"served": served, "pin": staticmethod(pin),
                               "asked": asked})


def _folders():
    try:
        return sorted(os.listdir(gpu_extra._parent()))
    except FileNotFoundError:
        return []


def test_the_real_list_is_exact_files_from_one_server():
    names = [package[0] for package in gpu_extra.PACKAGES]
    assert len(names) == len(set(names)) == 4
    for name, size, digest, base in gpu_extra.PACKAGES:
        gpu_extra._require_host(base + name)
        assert base.endswith("/") and size > 0 and len(digest) == 64
    assert gpu_extra.DOWNLOAD_BYTES == 169_817_693


def test_install_then_remove_leaves_nothing(server):
    stages = []
    gpu_extra.install(lambda stage, done, total: stages.append(stage))
    assert gpu_extra.installed()
    assert _folders() == ["gpu"]
    assert [s for n, s in enumerate(stages) if s not in stages[:n]] == ["download", "unpack"]
    assert not os.path.exists(os.path.join(gpu_extra.root(), "downloads"))
    beside = os.path.join(gpu_extra._parent(), "faces")
    os.makedirs(beside)
    assert gpu_extra.remove() is True
    assert not gpu_extra.installed() and _folders() == ["faces"]


@pytest.mark.parametrize("change", ["changed", "short", "long"])
def test_a_file_that_is_not_exact_is_never_opened(server, monkeypatch, change):
    good = server.served["b.whl"]
    server.served["b.whl"] = {"changed": good[:-1] + b"!", "short": good[:-1],
                              "long": good + b"!"}[change]
    monkeypatch.setattr(gpu_extra, "_unpack",
                        lambda *_a: pytest.fail("an unchecked file was opened"))
    with pytest.raises(gpu_extra.ExtraError, match="not the exact file"):
        gpu_extra.install()
    assert not gpu_extra.installed() and _folders() == []


@pytest.mark.parametrize("name", [
    "../out.txt", "cupy/../../out.txt", "/out.txt", "C:/out.txt", "cupy\\out.txt",
    "cupy//out.txt", "cupy/name.", "cupy/x:stream"])
def test_a_path_that_leaves_the_folder_stops_everything(server, name):
    info = zipfile.ZipInfo("placeholder")
    info.filename = name
    with pytest.raises(gpu_extra.ExtraError, match="unsafe path"):
        gpu_extra._member_target(info, gpu_extra.root())
    if "\\" not in name:                     # zipfile itself rewrites these
        server.served["b.whl"] = _zip({"cupy/first.txt": "x", name: "x"})
        server.pin()
        with pytest.raises(gpu_extra.ExtraError, match="unsafe path"):
            gpu_extra.install()
        assert _folders() == []


def test_a_link_inside_a_package_is_refused():
    info = zipfile.ZipInfo("cupy/link")
    info.external_attr = 0o120777 << 16
    with pytest.raises(gpu_extra.ExtraError, match="unsafe path"):
        gpu_extra._member_target(info, gpu_extra.root())


@pytest.mark.parametrize("address", [
    "http://files.pythonhosted.org/x", "https://example.test/x",
    "https://files.pythonhosted.org.example.test/x"])
def test_another_server_is_refused_even_after_a_redirect(address):
    with pytest.raises(gpu_extra.ExtraError, match="different server"):
        gpu_extra._require_host(address)
    with pytest.raises(gpu_extra.ExtraError, match="different server"):
        gpu_extra._SameHostRedirects().redirect_request(
            None, None, 302, "", {}, address)


def test_a_failed_test_on_the_card_leaves_nothing(server, monkeypatch):
    def fail(*_args):
        assert not gpu_extra.installed()     # not in use while it is tested
        raise gpu_extra.ExtraError("the card said no")
    monkeypatch.setattr(gpu_extra, "_check", fail)
    with pytest.raises(gpu_extra.ExtraError, match="the card said no"):
        gpu_extra.install()
    assert not gpu_extra.installed() and _folders() == []


@pytest.mark.parametrize("at", ["download", "unpack", "check"])
def test_cancel_leaves_nothing(server, monkeypatch, at):
    reached = []
    monkeypatch.setattr(gpu_extra, "_check",
                        lambda _f, progress, _c: progress("check", 0, 0))
    with pytest.raises(gpu_extra.Cancelled):
        gpu_extra.install(lambda stage, *_n: reached.append(stage),
                          lambda: at in reached)
    assert at in reached and not gpu_extra.installed() and _folders() == []


def test_a_folder_without_the_record_is_never_used(server):
    os.makedirs(os.path.join(gpu_extra.root(), "parts", "cupy"))
    before = list(sys.path)
    assert gpu_extra.activate() is False
    assert sys.path == before
    gpu_extra.install()                      # and it does not block an install
    assert gpu_extra.installed()


def test_an_installed_extra_is_used_after_the_programs_own_folders(server, monkeypatch):
    monkeypatch.setattr(sys, "path", list(sys.path))
    monkeypatch.delenv("CUPY_CACHE_DIR", raising=False)
    gpu_extra.install()
    assert gpu_extra.activate() is True and gpu_extra.activate() is True
    parts = os.path.join(gpu_extra.root(), "parts")
    assert sys.path[-1] == parts and sys.path.count(parts) == 1
    assert gpu_extra._inside(os.environ["CUPY_CACHE_DIR"], gpu_extra.root())
    monkeypatch.delenv("CUPY_CACHE_DIR")


def test_a_full_build_keeps_its_own_parts(server, monkeypatch):
    gpu_extra.install()
    monkeypatch.setattr(gpu_extra, "bundled", lambda: True)
    assert gpu_extra.activate() is False
    with pytest.raises(gpu_extra.ExtraError, match="cannot use"):
        gpu_extra.install()


@pytest.mark.skipif(os.name != "nt", reason="Windows holds loaded files")
def test_parts_in_use_stay_whole_and_go_at_the_next_start(server):
    gpu_extra.install()
    held = os.path.join(gpu_extra.root(), "parts", "cupy", "core.pyd")
    import ctypes
    from ctypes import wintypes
    create = ctypes.WinDLL("kernel32", use_last_error=True).CreateFileW
    create.restype = wintypes.HANDLE
    handle = create(held, 0x80000000, 1, None, 3, 0, None)   # others may read only
    try:
        assert gpu_extra.remove() is False
        assert gpu_extra.waiting_to_be_removed() and os.path.isfile(held)
        assert gpu_extra.activate() is False and os.path.isfile(held)
    finally:
        ctypes.WinDLL("kernel32").CloseHandle(wintypes.HANDLE(handle))
    assert gpu_extra.activate() is False
    assert _folders() == []


@pytest.mark.skipif(os.name != "nt", reason="Windows folder links")
def test_a_linked_folder_is_left_alone(server, tmp_path):
    import _winapi
    elsewhere = tmp_path / "photos"
    elsewhere.mkdir()
    (elsewhere / "mine.jpg").write_text("x")
    os.makedirs(gpu_extra._parent())
    _winapi.CreateJunction(str(elsewhere), gpu_extra.root())
    with pytest.raises(gpu_extra.ExtraError, match="link to another place"):
        gpu_extra.remove()
    assert (elsewhere / "mine.jpg").is_file()
    os.rmdir(gpu_extra.root())


def test_the_licence_shown_is_nvidias_own_text():
    text = gpu_extra.licence_text()
    path = os.path.join(os.path.dirname(os.path.dirname(HUB)), "licenses",
                        gpu_extra.LICENCE_FILE)
    with open(path, "rb") as handle:
        body = handle.read().replace(b"\r\n", b"\n")
    assert hashlib.sha256(body).hexdigest() == (
        "ad6f5853fba0ca0d159d0f58d49ae49830c2f8c93f7a92648b9ce90adb4c6ccd")
    assert text.startswith("End User License Agreement")


# ---- the two windows -------------------------------------------------------

@pytest.fixture
def qt():
    widgets = pytest.importorskip("PySide6.QtWidgets")
    return widgets.QApplication.instance() or widgets.QApplication([])


CARD = {"name": "TEST CARD", "cuda": 12090}


def test_nothing_downloads_before_the_licence_is_accepted(qt, server):
    from slapper_qt.gpu_extra_dialog import GpuExtraDialog
    dialog = GpuExtraDialog(CARD)
    assert "End User License Agreement" in dialog.licence.toPlainText()
    assert not dialog.download.isEnabled()
    dialog._start()
    assert dialog._worker is None and server.asked == []
    dialog.accept_licence.setChecked(True)
    assert dialog.download.isEnabled() and server.asked == []


def test_an_old_driver_is_a_warning_and_not_a_refusal(qt, server):
    from slapper_qt.gpu_extra_dialog import GpuExtraDialog
    dialog = GpuExtraDialog({"name": "TEST CARD", "cuda": 11040})
    assert "driver is older" in dialog.intro.text()
    dialog.accept_licence.setChecked(True)
    assert dialog.download.isEnabled()
    assert "driver is older" not in GpuExtraDialog(CARD).intro.text()


def _wait(qt, dialog):
    import time
    end = time.monotonic() + 20
    while dialog._worker is not None and time.monotonic() < end:
        qt.processEvents()
    assert dialog._worker is None


def test_the_window_installs_and_closes(qt, server):
    from slapper_qt.gpu_extra_dialog import GpuExtraDialog
    dialog = GpuExtraDialog(CARD)
    dialog.accept_licence.setChecked(True)
    dialog._start()
    _wait(qt, dialog)
    assert dialog.result() == 1 and gpu_extra.installed()


def test_the_window_shows_a_failure_and_lets_you_try_again(qt, server):
    from slapper_qt.gpu_extra_dialog import GpuExtraDialog
    server.served["b.whl"] += b"!"
    dialog = GpuExtraDialog(CARD)
    dialog.accept_licence.setChecked(True)
    dialog._start()
    _wait(qt, dialog)
    assert "not the exact file" in dialog.status.text()
    assert dialog.download.isEnabled() and not gpu_extra.installed()


@pytest.mark.parametrize("card, built_in, present, waiting, wanted", [
    (CARD, False, False, False, "Add NVIDIA parts (170 MB download)…"),
    (None, False, False, False, ""),
    (CARD, True, False, False, ""),
    (None, False, True, False, "Remove the NVIDIA parts"),
    (CARD, False, True, True, ""),
])
def test_preferences_offers_only_what_can_be_done(
        qt, monkeypatch, card, built_in, present, waiting, wanted):
    from slapper_qt.prefs_dialog import PreferencesDialog
    monkeypatch.setattr(gpu_extra, "fits_this_program", lambda: True)
    monkeypatch.setattr(gpu_extra, "card", lambda: card)
    monkeypatch.setattr(gpu_extra, "bundled", lambda: built_in)
    monkeypatch.setattr(gpu_extra, "installed", lambda: present)
    monkeypatch.setattr(gpu_extra, "waiting_to_be_removed", lambda: waiting)
    dialog = PreferencesDialog()
    assert dialog.gpu_extra_button.text() == wanted
    assert dialog.gpu_extra_button.isVisibleTo(dialog) is bool(wanted)
    assert ("next time" in dialog.gpu_status.text()) is waiting

# ===== SNAPSMACK EOF =====
