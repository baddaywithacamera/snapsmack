"""SMACKPRESS Qt — main window.

    [ COLD SNAP ConnectPanel  — the SnapSmack site you are migrating INTO       ]
    [ SourcePane (WordPress)  |  COLD SNAP TakeMode (COLD TAKE editor + rail)  ]

Nothing here posts. The editor on the right is COLD SNAP's, unchanged; its
SEND is what publishes. This window only (1) hands a pulled WordPress post to
that editor as a draft in a batch called "WordPress import", and (2) reads
back from that batch what SEND posted, so MARK MIGRATED knows the URL.
"""

# SNAPSMACK_EOF_HEADER
#     # ===== SNAPSMACK EOF =====
# Last non-empty line of this file MUST match the line above.
# Missing or different = truncated/corrupted. Restore before saving.

import os
import sys

from PySide6.QtGui import QIcon, QKeySequence, QShortcut
from PySide6.QtWidgets import (
    QFrame, QHBoxLayout, QLabel, QMainWindow, QMessageBox, QPushButton, QVBoxLayout, QWidget,
)

import sumna_offline as O
from coldsnap_qt.connect_panel import ConnectPanel
from coldsnap_qt.mode_take import TakeMode
from coldsnap_qt.widgets import hint
from sumna_post import SmacktalkPoster

from smackpress import __version__ as BUILD_VERSION
from . import SHELL_LABEL
from .source_pane import SourcePane

BATCH_NAME = "WordPress import"


from PySide6.QtCore import QEvent, QObject, QTimer, Qt


class EditorRowFitter(QObject):
    """Keep the buttons under COLD SNAP's editor readable.

    COLD SNAP shortens that row by the width of the whole window. Here the
    WordPress panel takes part of it, so the words were cut off. This measures
    the room there is, shortens the words, and then hides the least needed.

    COLD SNAP puts its long words back whenever the editor changes size. Those
    words must not change the editor's size in turn, or the two undo each other
    for ever, so SourceFold gives the editor a minimum width that leaves them out.
    """

    def __init__(self, take):
        super().__init__(take)
        self.take = take
        self.fits = 0             # counted so a test can see the row settle
        self._too_narrow = None   # the width at which even the last step was not enough
        self._timer = QTimer(self)
        self._timer.setSingleShot(True)
        self._timer.timeout.connect(self.fit)
        for widget in (take, take.body.format_strip):   # the strip is as wide as the row
            widget.installEventFilter(self)
        take.details_toggle_btn.toggled.connect(lambda _open: self._timer.start(0))

    def eventFilter(self, watched, event):
        if event.type() in (QEvent.Type.Resize, QEvent.Type.Show):
            self._timer.start(0)
        elif event.type() == QEvent.Type.LayoutRequest and watched is self.take:
            # Words changed without a change of size.
            room = self.take.body.format_strip.width()
            if room != self._too_narrow and self.take.act_layout.minimumSize().width() > room:
                self._timer.start(0)
        return False

    def fit(self):
        self.fits += 1
        take, row = self.take, self.take.act_layout
        room = take.body.format_strip.width()
        widgets = [row.itemAt(i).widget() for i in range(row.count()) if row.itemAt(i).widget()]
        zoom = widgets[widgets.index(take._page_hint_lbl) + 1:]
        preview = [take.preview_desktop_btn, take.preview_phone_btn]
        for widget in [take.page_state_lbl, take._page_hint_lbl, *preview, *zoom]:
            widget.show()
        take.details_toggle_btn.setText(take.details_toggle_btn.text()[:1] + " Post details")

        def words(save, queue, desktop, phone):
            for button, text in zip((take.save_btn, take.queue_btn, *preview), (save, queue, desktop, phone)):
                button.setText(text)

        def hide(*unwanted):
            for widget in unwanted:
                widget.hide()

        for step in (lambda: words("Save as draft", "QUEUE POST", "Desktop 760", "Phone 360"),
                     lambda: words("Save", "QUEUE", "760", "360"),
                     lambda: hide(take._preview_hint_lbl, take._page_hint_lbl),
                     lambda: hide(take.page_state_lbl),
                     lambda: hide(*zoom),
                     lambda: hide(*preview),
                     lambda: take.details_toggle_btn.setText(take.details_toggle_btn.text()[:1])):
            step()
            row.invalidate()
            if row.minimumSize().width() <= room:
                self._too_narrow = None
                break
        else:
            self._too_narrow = room
        take.layout().invalidate()
        take.layout().activate()


class SourceFold(QFrame):
    """The WordPress panel, folded to a strip while the photos need its room.

    Both panels and the editor do not fit in a small window: the photos ran off
    the right edge and the Text/Visual switch was cut. Closing the photos, here
    or on the right, brings the WordPress panel back. It never folds during a
    pull, because only that panel says when a pull has failed.
    """

    WIDTH = 30   # the same as COLD SNAP's folded photo strip, and styled by it

    def __init__(self, source, take):
        super().__init__()
        self.source, self.take = source, take
        self.setObjectName("RightTrayCollapsed")
        self.setFixedWidth(self.WIDTH)
        col = QVBoxLayout(self)
        col.setContentsMargins(2, 8, 2, 8)
        col.setSpacing(6)
        self.arrow, self.label = QPushButton("▶"), QPushButton("\n".join("WORDPRESS"))
        self.arrow.setObjectName("TrayToggle")
        self.arrow.setFixedSize(26, 26)
        self.label.setObjectName("RightTrayStripBtn")
        for button, stretch in ((self.arrow, 0), (self.label, 1)):
            button.setToolTip("Close the photos and show WordPress")
            button.setAccessibleName("Show WordPress")
            button.clicked.connect(lambda: take.set_photos_open(False))
            col.addWidget(button, stretch, Qt.AlignTop | Qt.AlignHCenter)
        col.addStretch(1)
        self.hide()

    def fit(self, width: int):
        take = self.take
        need = (take.photos_tray.width() + take.blocks_tray.width()
                + take.body.format_strip.minimumSizeHint().width())
        room = width - self.source.minimumWidth()
        fold = take.photos_open() and not self.source._busy and room < need
        # Never the words in the bottom row: see EditorRowFitter.
        take.setMinimumWidth(need if fold else max(1, min(need, room)))
        self.source.setVisible(not fold)
        self.setVisible(fold)


class MainWindow(QMainWindow):
    def __init__(self):
        super().__init__()
        self.setWindowTitle(f"SMACKPRESS — build {BUILD_VERSION} · {SHELL_LABEL}")
        self.resize(1480, 900)
        self.setMinimumSize(1180, 700)
        icon = os.path.join(
            getattr(sys, "_MEIPASS", os.path.dirname(os.path.dirname(os.path.abspath(__file__)))),
            "assets", "smackpress.ico")
        if os.path.isfile(icon):
            self.setWindowIcon(QIcon(icon))

        central = QWidget()
        col = QVBoxLayout(central)
        col.setContentsMargins(0, 0, 0, 0)
        col.setSpacing(0)

        # The destination: COLD SNAP's own connection panel (site, keys, vault).
        self.connect_panel = ConnectPanel()
        col.addWidget(self.connect_panel)
        cfg = lambda: self.connect_panel.config

        row = QHBoxLayout()
        row.setContentsMargins(0, 0, 0, 0)
        row.setSpacing(0)
        self.source = SourcePane()
        self.take = TakeMode(cfg)                       # COLD SNAP's COLD TAKE, as-is
        self.source_fold = SourceFold(self.source, self.take)
        row.addWidget(self.source, 0)
        row.addWidget(self.source_fold, 0)
        row.addWidget(self.take, 1)
        host = QWidget()
        host.setLayout(row)
        col.addWidget(host, 1)

        self._row_fitter = EditorRowFitter(self.take)
        self.take.photosStateChanged.connect(lambda _open: self._fit_source())
        self.take.blocksStateChanged.connect(lambda *_state: self._fit_source())

        foot = hint("Left: the WordPress you are leaving. Right: COLD SNAP's editor — the same one COLD TAKE uses. "
                    "PULL ACROSS downloads every picture and opens the post; QUEUE POST + SEND publishes it; "
                    "MARK MIGRATED records where it went.")
        foot.setContentsMargins(14, 4, 14, 6)
        col.addWidget(foot)
        self.setCentralWidget(central)

        self.source.draft_ready.connect(self._hand_to_editor)
        self.source.last_synced_lookup = self._posted_lookup
        self.source.workdir_provider = self._workdir
        self.source.destination_url_provider = lambda: (
            self.connect_panel.config.get("url") or self.connect_panel.url_edit.text() or ""
        ).strip().rstrip("/")
        self.source.existing_destination_lookup = self._existing_destination
        QShortcut(QKeySequence("F1"), self).activated.connect(self._show_help)

    def _fit_source(self):
        self.source_fold.fit(self.centralWidget().width())

    def resizeEvent(self, event):
        super().resizeEvent(event)
        QTimer.singleShot(0, self._fit_source)   # after COLD SNAP has set its own panels

    def _show_help(self):
        from coldsnap_qt.help_dialog import HelpDialog
        from .help_topics import TOPICS
        HelpDialog(self, topics=TOPICS, title="SMACKPRESS — Help").exec()

    # ── the batch every pulled post lands in ───────────────────────────────
    def _batch(self) -> "O.Session":
        rail = self.take.rail
        for s in rail._batches():
            if s.name == BATCH_NAME:
                rail.session = s
                rail.refresh_batches()
                return s
        s = rail.store.create(BATCH_NAME, rail.suite_mode)
        rail.session = s
        rail.refresh_batches()
        return s

    def _workdir(self) -> str:
        return os.path.join(os.path.dirname(self._batch().path.rstrip("/\\")), "wp-import")

    def _hand_to_editor(self, draft, wp_id: int, title: str):
        """A pulled post becomes a draft in the import batch and opens in the editor."""
        session = self._batch()
        session.save_draft(draft)
        self.take.rail.refresh_drafts()
        self.take._edit(draft)
        self.take.setFocus()
        self._fit_source()

    def _posted_lookup(self, draft_id: str):
        """What COLD SNAP's SEND did with this draft: (post_id, url) or None."""
        try:
            d = self._batch().load_draft(draft_id)
        except Exception:  # noqa: BLE001
            return None
        if not d or not getattr(d, "remote_post_id", 0):
            return None
        base = (getattr(d, "destination_url", "") or self.connect_panel.config.get("url")
                or self.connect_panel.url_edit.text() or "").rstrip("/")
        slug = getattr(d, "slug", "") or ""
        if getattr(d, "destination_type", "post") == "page":
            url = f"{base}/page.php?slug={slug}" if slug else f"{base}/page.php?id={d.remote_post_id}"
        else:
            url = f"{base}/post/{slug}" if slug else f"{base}/?p={d.remote_post_id}"
        return int(d.remote_post_id), url

    def _existing_destination(self, slug: str, destination_type: str) -> int:
        """Find an already-imported record by its stable authored slug.

        Called inside SourcePane's worker thread. It makes a repair idempotent
        even when an older SMACKPRESS build never wrote its local tracking row.
        """
        cfg = self.connect_panel.config or {}
        url = (cfg.get("url") or "").strip()
        key = (cfg.get("smackpress_key") or "").strip()
        if not url or not key or not slug:
            return 0
        poster = SmacktalkPoster(url, key, site_data=None)
        records = poster.list_pages() if destination_type == "page" else poster.list_posts(500)
        wanted = str(slug).strip().casefold()
        for record in records:
            if str(record.get("slug") or "").strip().casefold() == wanted:
                return int(record.get("id") or 0)
        return 0

# ===== SNAPSMACK EOF =====
