"""The old SNAP HQ window names skipped sites in its status line, with no pop-up."""
import sys
from pathlib import Path
from unittest import mock

import pytest

pytest.importorskip("tkinter")
sys.path.insert(0, str(Path(__file__).resolve().parents[1]))
import main as old_window


class _Var:
    def __init__(self, value):
        self.value = value

    def get(self):
        return self.value


@pytest.mark.parametrize("failures", [[], [{"site_url": "https://a.example", "key_type": "gyss"}]])
@pytest.mark.parametrize("skipped", [[], ["Damaged", "Torn"]])
def test_skipped_sites_are_named_in_the_line(failures, skipped):
    shown = []
    window = mock.MagicMock()
    window._creds_vars = {"hub_url": _Var("https://hub.example"), "hub_key": _Var("k")}
    window._setup_status.configure = lambda **kw: shown.append(kw.get("text", ""))
    summary = {"count": 2, "skipped_profiles": skipped, "native_credential_failures": failures}
    owner = next(c for c in vars(old_window).values()
                 if isinstance(c, type) and "_on_discover" in vars(c))
    with mock.patch.object(old_window.snap_discovery, "discover_and_save", return_value=summary), \
         mock.patch.object(old_window, "messagebox") as boxes:
        owner._on_discover(window)
    boxes.showwarning.assert_not_called()
    assert boxes.showerror.call_count == (1 if failures else 0)
    assert "2 site(s)" in shown[-1]
    assert ("Damaged, Torn" in shown[-1]) is bool(skipped)
    assert ("Skipped" in shown[-1]) is bool(skipped)

# ===== SNAPSMACK EOF =====
