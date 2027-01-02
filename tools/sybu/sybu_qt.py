"""SMACK YOUR BATCH UP — responsive Qt desktop shell over the proven engine."""

from __future__ import annotations

import base64
import os
import sys
import threading

from PySide6.QtCore import QDateTime, QObject, QPoint, QRect, QSize, Qt, QTimeZone, QTimer, Signal
from PySide6.QtGui import QIcon, QPixmap
from PySide6.QtWidgets import (QAbstractItemView, QApplication, QCheckBox, QLayout, QSpacerItem,
    QComboBox, QDialog, QFileDialog, QFrame, QHBoxLayout, QHeaderView, QLabel,
    QLineEdit, QMainWindow, QMessageBox, QProgressBar, QPushButton, QScrollArea,
    QSizePolicy, QStackedWidget, QTableWidget, QTableWidgetItem, QTextEdit,
    QPlainTextEdit, QStyledItemDelegate, QVBoxLayout, QWidget, QDateTimeEdit, QSpinBox)

import datetime

import schedule_plan
import sybu_core
import snap_location  # sybu_core has put the shared folder on the path
import snap_profiles

# Kept explicit so the Qt shell never imports the legacy Tk entry point (which
# redirects stdout/stderr and initializes Tk-only services at import time).
# One version, one source: main.py carries BUILD_VERSION (build.bat + the
# desktop floor read it there). The Qt window must never carry its own copy —
# it drifted to 0.7.66 while main.py said 0.7.67.
import re as _re
with open(os.path.join(os.path.dirname(os.path.abspath(__file__)), "main.py"), encoding="utf-8") as _fh:
    BUILD_VERSION = (_re.search(r'^BUILD_VERSION\s*=\s*"([^"]+)"', _fh.read(), _re.M) or [None, "0.0.0"])[1]

GREEN = "#73f04b"; BASE = "#0d120f"; VOID = "#090c0a"; PANEL = "#121a15"
CARD = "#18231c"; BORDER = "#28372d"; INK = "#f4f7f2"; DIM = "#829087"
STYLE = f"""
QWidget {{ background:{BASE}; color:{INK}; font-family:'Segoe UI'; font-size:14px; }}
QMainWindow {{ background:{VOID}; }}
QFrame#Sidebar {{ background:{VOID}; border-right:1px solid {BORDER}; }}
QFrame#Header {{ background:{PANEL}; border-bottom:1px solid {BORDER}; }}
QFrame#Card {{ background:{CARD}; border:1px solid {BORDER}; border-radius:12px; }}
QLabel#Eyebrow {{ color:{GREEN}; font-size:11px; font-weight:800; letter-spacing:2px; }}
QLabel#Brand {{ font-size:20px; font-weight:850; }}
QLabel#PageTitle {{ font-size:24px; font-weight:750; }}
QLabel#CardTitle {{ font-size:16px; font-weight:700; }}
QLabel#Muted {{ color:{DIM}; }}
QLabel#Good {{ color:{GREEN}; background:#142611; border:1px solid #315d25; border-radius:10px; padding:6px 11px; font-weight:700; }}
QLabel#LinkOn {{ color:#091006; background:{GREEN}; border:1px solid {GREEN}; border-radius:10px; padding:6px 11px; font-weight:700; }}
QLabel#LinkOff {{ color:#969c98; background:#242a26; border:1px solid #343c36; border-radius:10px; padding:6px 11px; font-weight:700; }}
QLabel#Warn {{ color:#ffbf47; background:#271f0f; border:1px solid #5f4821; border-radius:10px; padding:6px 11px; font-weight:700; }}
QPushButton {{ background:#202c24; border:1px solid #34463a; border-radius:8px; padding:9px 14px; font-weight:650; min-height:18px; }}
QPushButton:hover {{ border-color:{GREEN}; background:#26372b; }}
QPushButton#Primary {{ color:#071006; background:{GREEN}; border-color:{GREEN}; font-weight:850; padding:11px 18px; }}
QPushButton#Nav {{ text-align:left; background:transparent; border:0; color:#bac3b8; padding:11px 14px; }}
QPushButton#Nav:checked {{ color:{GREEN}; background:#152219; border-left:3px solid {GREEN}; }}
QLineEdit,QComboBox,QTextEdit,QTableWidget {{ background:#0c110e; border:1px solid {BORDER}; border-radius:7px; padding:7px; selection-background-color:#3ba525; }}
QLineEdit,QComboBox {{ min-height:20px; }}
QLineEdit:focus,QComboBox:focus,QTextEdit:focus,QTableWidget:focus {{ border-color:{GREEN}; }}
QHeaderView::section {{ background:#121a15; color:#bac3b8; border:0; border-bottom:1px solid {BORDER}; padding:8px; font-weight:700; }}
QTableWidget {{ background:{BASE}; border:0; gridline-color:transparent; alternate-background-color:#111a14; outline:0; }}
QTableWidget::item {{ border-bottom:1px solid {BORDER}; padding:9px 7px; }}
QTableWidget::item:selected {{ background:#253a2b; color:{INK}; }}
QTableWidget QComboBox {{ margin:0; padding:4px 7px; min-height:24px; }}
QCheckBox#KeepLocation::indicator:unchecked {{ width:12px; height:12px; border:1px solid #829087; border-radius:2px; background:{BASE}; }}
QProgressBar {{ background:#0b100d; border:1px solid {BORDER}; border-radius:7px; height:13px; text-align:center; }}
QProgressBar::chunk {{ background:{GREEN}; border-radius:6px; }} QScrollArea {{ border:0; }}
"""


def label(text, name=""):
    w = QLabel(text); w.setObjectName(name); w.setWordWrap(True); return w


class StatusPill(QLabel):
    clicked = Signal()

    def __init__(self, text, name=""):
        super().__init__(text)
        self.setObjectName(name)
        self.setWordWrap(False)
        self.setCursor(Qt.PointingHandCursor if name == "LinkOff" else Qt.ArrowCursor)

    def mousePressEvent(self, event):
        if event.button() == Qt.LeftButton and self.objectName() == "LinkOff":
            self.clicked.emit()
        super().mousePressEvent(event)


def card(title, subtitle=""):
    box = QFrame(); box.setObjectName("Card")
    lay = QVBoxLayout(box); lay.setContentsMargins(18, 16, 18, 16); lay.setSpacing(9)
    lay.addWidget(label(title, "CardTitle"))
    if subtitle: lay.addWidget(label(subtitle, "Muted"))
    return box, lay


class Bridge(QObject):
    done = Signal(str, object, object)


class FitScrollArea(QScrollArea):
    """Fill the viewport until the page reaches its genuine minimum height."""
    def __init__(self, preferred=True):
        super().__init__(); self._preferred=preferred; self.setWidgetResizable(False); self.setHorizontalScrollBarPolicy(Qt.ScrollBarAlwaysOff)
    def setWidget(self, widget):
        super().setWidget(widget); self._fit_widget()
    def resizeEvent(self, event):
        super().resizeEvent(event); self._fit_widget()
    def _fit_widget(self):
        widget=self.widget()
        # Never hand the page less height than its controls need: a short window
        # scrolls instead of squashing buttons to half height (Sean, 2026-09-15).
        # The Queue page (preferred=False) keeps the pre-0.7.68 floor, the minimum
        # height only: its preferred height is the table asking for every row, which
        # made the whole window scroll around a table that already scrolls
        # (Sean, 2026-12-19). Post still needs its preferred height or its buttons
        # are squashed, so the other pages keep the 0.7.68 floor.
        if widget:
            need=widget.minimumSizeHint().height()
            if self._preferred: need=max(need,widget.sizeHint().height())
            widget.resize(self.viewport().width(),max(self.viewport().height(),need))


class FlowLayout(QLayout):
    """Buttons wrap to the next line instead of shrinking and clipping their text
    (queue toolbar at ~1400 px showed "ICH SELEC", "eview prompt")."""
    def __init__(self, parent=None, spacing=8):
        super().__init__(parent); self._items = []; self.setSpacing(spacing); self.setContentsMargins(0, 0, 0, 0)
    def addItem(self, item): self._items.append(item)
    def addStretch(self, n=1): self.addItem(QSpacerItem(0, 0, QSizePolicy.Expanding, QSizePolicy.Minimum))
    def count(self): return len(self._items)
    def itemAt(self, i): return self._items[i] if 0 <= i < len(self._items) else None
    def takeAt(self, i): return self._items.pop(i) if 0 <= i < len(self._items) else None
    def expandingDirections(self): return Qt.Orientation(0)
    def hasHeightForWidth(self): return True
    def heightForWidth(self, w): return self._arrange(QRect(0, 0, w, 0), True)
    def setGeometry(self, r): super().setGeometry(r); self._arrange(r, False)
    def sizeHint(self): return self.minimumSize()
    def minimumSize(self):
        s = QSize()
        for it in self._items:
            if not it.isEmpty(): s = s.expandedTo(it.minimumSize())
        return s
    def _arrange(self, r, test):
        sp = self.spacing()
        # hidden widgets (the POST SOLO/GRAM pair once the blog's mode is known) take no room
        items = [it for it in self._items if it.spacerItem() is not None or not it.isEmpty()]
        split = next((k for k, it in enumerate(items) if it.spacerItem() is not None), None)
        left = items if split is None else items[:split]
        right = [] if split is None else items[split + 1:]
        x, y, row_h = r.x(), r.y(), 0
        for it in left:
            w = it.sizeHint().width(); h = it.sizeHint().height()
            if x + w > r.right() + 1 and row_h > 0:
                x = r.x(); y += row_h + sp; row_h = 0
            if not test: it.setGeometry(QRect(QPoint(x, y), it.sizeHint()))
            x += w + sp; row_h = max(row_h, h)
        if right:
            need = sum(it.sizeHint().width() for it in right) + sp * (len(right) - 1)
            if x + need > r.right() + 1 and row_h > 0:
                y += row_h + sp; row_h = 0
            rx = r.right() + 1 - need
            for it in right:
                w = it.sizeHint().width(); h = it.sizeHint().height()
                if not test: it.setGeometry(QRect(QPoint(rx, y), it.sizeHint()))
                rx += w + sp; row_h = max(row_h, h)
        return y + row_h - r.y()


class WordsDelegate(QStyledItemDelegate):
    """Title / caption / alt / tags edit in a wrapping box the size of the cell, not a
    one-line strip. Enter commits; Shift+Enter makes a new line; Esc cancels."""
    def createEditor(self, parent, option, index):
        box = QPlainTextEdit(parent); box.setFrameShape(QFrame.NoFrame); box.setTabChangesFocus(True)
        box.setVerticalScrollBarPolicy(Qt.ScrollBarAsNeeded)
        box.installEventFilter(self); return box
    def setEditorData(self, editor, index):
        editor.setPlainText(str(index.data(Qt.EditRole) or "")); editor.selectAll()
    def setModelData(self, editor, model, index):
        model.setData(index, editor.toPlainText().strip(), Qt.EditRole)
    def updateEditorGeometry(self, editor, option, index):
        r = option.rect; editor.setGeometry(r.x(), r.y(), r.width(), max(r.height(), 90))
    def eventFilter(self, obj, ev):
        if isinstance(obj, QPlainTextEdit) and ev.type() == ev.Type.KeyPress and ev.key() in (Qt.Key_Return, Qt.Key_Enter) and not (ev.modifiers() & Qt.ShiftModifier):
            self.commitData.emit(obj); self.closeEditor.emit(obj, QStyledItemDelegate.EndEditHint.NoHint); return True
        return super().eventFilter(obj, ev)


class QueueTable(QTableWidget):
    """Drag a row onto another to change posting order. Qt's own InternalMove would
    scramble the cell widgets (previews, dropdowns), so the drop is reported as
    (from, to) and the engine does the move; the table is redrawn from the engine."""
    moved = Signal(int, int)
    REVIEW_MIN_WIDTHS = {2: 135, 3: 130, 4: 180, 5: 160, 6: 120}

    def __init__(self, *a):
        super().__init__(*a)
        self.setDragEnabled(True); self.setAcceptDrops(True); self.viewport().setAcceptDrops(True)
        self.setDragDropMode(QAbstractItemView.InternalMove); self.setDropIndicatorShown(True)
        self.setDragDropOverwriteMode(False)
        self._review_fit = QTimer(self)
        self._review_fit.setSingleShot(True)
        self._review_fit.timeout.connect(self.fit_review_columns)
        self.horizontalHeader().sectionResized.connect(self._schedule_review_fit)

    def resizeEvent(self, event):
        super().resizeEvent(event)
        self._review_fit.start(0)

    def _schedule_review_fit(self, column, _previous, _width):
        if column not in self.REVIEW_MIN_WIDTHS:
            self._review_fit.start(0)

    def fit_review_columns(self):
        header = self.horizontalHeader()
        review = self.REVIEW_MIN_WIDTHS
        other_width = sum(header.sectionSize(column) for column in range(header.count()) if column not in review)
        spare = max(0, self.viewport().width() - other_width - sum(review.values()))
        extra, remainder = divmod(spare, len(review))
        for index, (column, minimum) in enumerate(review.items()):
            header.resizeSection(column, minimum + extra + (index < remainder))

    def dropEvent(self, event):
        src = self.currentRow()
        pos = event.position().toPoint() if hasattr(event, "position") else event.pos()
        dst = self.rowAt(pos.y())
        if dst < 0: dst = self.rowCount() - 1
        event.setDropAction(Qt.IgnoreAction); event.accept()
        if src >= 0 and dst >= 0 and src != dst:
            self.moved.emit(src, dst)


def _utc_picker():
    """COLD SNAP's date picker: a QDateTimeEdit with the calendar popup, here in UTC."""
    pick = QDateTimeEdit(); pick.setCalendarPopup(True)
    pick.setTimeZone(QTimeZone.utc()) if hasattr(pick, "setTimeZone") else pick.setTimeSpec(Qt.UTC)
    pick.setDisplayFormat("ddd d MMM yyyy  HH:mm"); pick.setMinimumWidth(190)
    return pick


def _next_hour_utc():
    now = QDateTime.currentDateTimeUtc()
    t = now.time()
    return now.addSecs(3600 - t.minute() * 60 - t.second())


def _qt_utc(slot):
    d = datetime.datetime.strptime(slot, schedule_plan.SLOT_FORMAT)
    return QDateTime.fromSecsSinceEpoch(int(d.replace(tzinfo=datetime.timezone.utc).timestamp()), QTimeZone.utc())


def _slot(qdt):
    q = qdt.toUTC(); d, t = q.date(), q.time()
    return datetime.datetime(d.year(), d.month(), d.day(), t.hour(), t.minute()).strftime(schedule_plan.SLOT_FORMAT)


def _alberta(qdt_utc):
    tz = QTimeZone(b"America/Edmonton")
    local = qdt_utc.toTimeZone(tz) if tz.isValid() else qdt_utc.toLocalTime()
    return local.toString("ddd d MMM HH:mm")


class Window(QMainWindow):
    def __init__(self):
        super().__init__(); self.engine = sybu_core.Engine(); self.bridge = Bridge(); self._gemini_manually_edited = False
        self.bridge.done.connect(self._task_done); self.pending = {}; self.poll_seen = {}; self._connecting = 0
        self.setWindowTitle(f"SMACK YOUR BATCH UP — {BUILD_VERSION}")
        icon = os.path.join(getattr(sys, "_MEIPASS", os.path.dirname(__file__)), "assets", "sybu-taskbar.ico")
        if os.path.isfile(icon): self.setWindowIcon(QIcon(icon))
        self.resize(1420, 880); self.setMinimumSize(1040, 700); self._build(); self._apply_site_mode(''); self._load(); self._restore_drive()
        self.timer = QTimer(self); self.timer.timeout.connect(self._poll); self.timer.start(250)

    def _build(self):
        root = QWidget(); shell = QHBoxLayout(root); shell.setContentsMargins(0,0,0,0); shell.setSpacing(0)
        side = QFrame(); side.setObjectName("Sidebar"); side.setFixedWidth(232)
        sl = QVBoxLayout(side); sl.setContentsMargins(18,24,18,18); sl.setSpacing(4)
        sl.addWidget(label("SNAPSMACK", "Eyebrow")); sl.addWidget(label("SMACK YOUR\nBATCH UP", "Brand")); sl.addSpacing(24)
        self.pages = QStackedWidget(); self.nav=[]
        for i,(name,tip,page) in enumerate((("Post","Build and publish",self._post_page()),("Queue","Review every image",self._queue_page()),("Connection","Site and services",self._settings_page()))):
            b=QPushButton(f"{name}\n{tip}"); b.setObjectName("Nav"); b.setCheckable(True); b.clicked.connect(lambda _=False,n=i:self._show(n)); sl.addWidget(b); self.nav.append(b); self.pages.addWidget(page)
        self.nav[0].setChecked(True); sl.addStretch(1)
        help_btn = QPushButton("Help (F1)")
        help_btn.clicked.connect(self._open_help)
        sl.addWidget(help_btn)
        sl.addWidget(label(f"BUILD {BUILD_VERSION}\nBatch posting without bullshit", "Muted")); shell.addWidget(side)
        import snap_help
        self._help_shortcut, self._help_opener = snap_help.bind_f1_qt(
            self, snap_help.TOOL_HELP_TOPICS["sybu"], title="SYBU — Help", stylesheet=STYLE
        )
        main=QWidget(); ml=QVBoxLayout(main); ml.setContentsMargins(0,0,0,0); ml.setSpacing(0)
        head=QFrame(); head.setObjectName("Header"); hl=QHBoxLayout(head); hl.setContentsMargins(24,13,24,13)
        hl.addWidget(label("SITE","Eyebrow")); self.profile=QComboBox(); self.profile.setMinimumWidth(260); self.profile.currentTextChanged.connect(self._profile); hl.addWidget(self.profile)
        hl.addSpacing(12); hl.addWidget(label("PROMPT","Eyebrow")); self.prompt_preset=QComboBox(); self.prompt_preset.setMinimumWidth(210); self.prompt_preset.currentTextChanged.connect(self._prompt_preset_changed); hl.addWidget(self.prompt_preset); hl.addStretch(1)
        self.status=StatusPill("● CMS Disconnected","LinkOff"); self.status.setToolTip("Click to connect CMS"); self.status.clicked.connect(self._on_cms_pill_clicked); hl.addWidget(self.status)
        self.drive_indicator=StatusPill("● Drive Disconnected","LinkOff"); self.drive_indicator.setToolTip("Click to reconnect Google Drive"); self.drive_indicator.clicked.connect(self._on_drive_pill_clicked); hl.addWidget(self.drive_indicator)
        self.connect_btn=QPushButton("Connect"); self.connect_btn.clicked.connect(self._connect); hl.addWidget(self.connect_btn)
        # Progress strip: under every page, so a post started from the queue is
        # seen from the queue. Bar + words + STOP. (Was inside the Post page only —
        # POST GRAM from the queue "did nothing" while 8 images went up.)
        strip=QFrame(); strip.setObjectName("Header"); stl=QHBoxLayout(strip); stl.setContentsMargins(24,10,24,10); stl.setSpacing(14)
        self.progress=QProgressBar(); self.progress.setRange(0,100); self.progress.setFixedWidth(260); self.progress.setTextVisible(False); stl.addWidget(self.progress)
        self.progress_text=label("Ready when you are.","Muted"); self.progress_text.setWordWrap(False); stl.addWidget(self.progress_text,1)
        self.stop_btn=QPushButton("STOP"); self.stop_btn.setToolTip("Stop the running post or enrichment after the current image."); self.stop_btn.clicked.connect(self._stop); self.stop_btn.setEnabled(False); stl.addWidget(self.stop_btn)
        ml.addWidget(head)
        self.profile_warning = QLabel()
        self.profile_warning.setTextFormat(Qt.TextFormat.PlainText)
        self.profile_warning.setWordWrap(True)
        ml.addWidget(self.profile_warning)
        ml.addWidget(self.pages,1); ml.addWidget(strip); shell.addWidget(main,1); self.setCentralWidget(root)

    def _open_help(self):
        self._help_opener()

    def _page(self,title,sub,preferred=True):
        s=FitScrollArea(preferred); host=QWidget(); host.setSizePolicy(QSizePolicy.Expanding,QSizePolicy.Ignored); l=QVBoxLayout(host); l.setContentsMargins(28,25,28,28); l.setSpacing(16)
        l.addWidget(label(title,"PageTitle")); l.addWidget(label(sub,"Muted")); s.setWidget(host); return s,l

    def _post_page(self):
        page,l=self._page("Batch posting cockpit","Choose the source, enrich what needs words, then send the selected images to the connected site.")
        source,cl=card("1 · Choose your images","Scan a folder directly or pair it with an existing manifest.")
        r=QHBoxLayout(); self.folder=QLineEdit(); self.folder.setPlaceholderText("Image folder…"); r.addWidget(self.folder,1); b=QPushButton("Choose folder"); b.clicked.connect(self._choose_folder); r.addWidget(b); self.manifest=QLineEdit(); self.manifest.setPlaceholderText("Optional manifest .txt…"); r.addWidget(self.manifest,1); m=QPushButton("Choose manifest"); m.clicked.connect(self._choose_manifest); r.addWidget(m); cl.addLayout(r)
        r=QHBoxLayout(); self.cat=QComboBox(); self.cat.setEditable(True); self.cat.setPlaceholderText("Default category"); self.album=QComboBox(); self.album.setEditable(True); self.album.setPlaceholderText("Default album"); self.orient=QComboBox(); self.orient.addItems(["Auto","Landscape","Portrait","Square"]); r.addWidget(self.cat); r.addWidget(self.album); r.addWidget(self.orient); r.addStretch(1); scan=QPushButton("LOAD QUEUE"); scan.setObjectName("Primary"); scan.clicked.connect(self._scan); r.addWidget(scan); cl.addLayout(r); l.addWidget(source)
        ai,al=card("2 · Enrich","Generate titles, tags, captions and alt text for selected images. Existing work is preserved.")
        r=QHBoxLayout(); self.prompt=QLineEdit(); self.prompt.setReadOnly(True); self.prompt.setPlaceholderText("Built-in enrichment prompt"); r.addWidget(self.prompt,1); review=QPushButton("REVIEW PROMPT…"); review.clicked.connect(self._review_prompt); r.addWidget(review); enrich=QPushButton("ENRICH SELECTED"); enrich.clicked.connect(self._enrich); r.addWidget(enrich); al.addLayout(r); l.addWidget(ai)
        send,pl=card("3 · Publish","SOLO posts individual photographs. GRAM creates carousel posts. The site mode is checked before anything is sent.")
        r=QHBoxLayout(); self.drive=QCheckBox("Attach Google Drive originals"); r.addWidget(self.drive); self.drive_check_btn=QPushButton("Check Drive"); self.drive_check_btn.setToolTip("Ask Google Drive whether this token and folder work. Needs no queue, no images and no blog connection."); self.drive_check_btn.clicked.connect(self._drive_check); r.addWidget(self.drive_check_btn); r.addStretch(1); validate=QPushButton("Validate queue"); validate.setToolTip("Check the queue titles, categories and albums. Does not check Google Drive."); validate.clicked.connect(self._validate); r.addWidget(validate); self.post_btn=QPushButton("POST"); self.post_btn.setObjectName("Primary"); self.post_btn.clicked.connect(lambda:self._post(None)); r.addWidget(self.post_btn); self.post_solo=QPushButton("POST SOLO"); self.post_solo.clicked.connect(lambda:self._post(False)); r.addWidget(self.post_solo); self.post_gram=QPushButton("POST GRAM"); self.post_gram.clicked.connect(lambda:self._post(True)); r.addWidget(self.post_gram); pl.addLayout(r)
        self.drive_status_line=label("Drive: Not connected", "Muted"); self.drive_status_line.setWordWrap(True); pl.addWidget(self.drive_status_line)
        self.drive.toggled.connect(self._drive_status_changed)
        # When to publish (SYBU scheduling, PM 16191). Default Now: nothing changes
        # for anyone who leaves it alone. Times are SITE time, UTC on every site.
        when_row=QHBoxLayout(); when_row.addWidget(label("WHEN TO PUBLISH","Eyebrow"))
        self.when=QComboBox(); self.when.addItems(["Now","Schedule"]); self.when.setToolTip("Now posts at once. Schedule dates each post so the site shows it at that time."); when_row.addWidget(self.when)
        when_row.addWidget(label("Start at","Muted")); self.sched_start=_utc_picker(); self.sched_start.setDateTime(_next_hour_utc()); when_row.addWidget(self.sched_start)
        when_row.addWidget(label("then one every","Muted")); self.sched_gap=QSpinBox(); self.sched_gap.setRange(1,999); self.sched_gap.setValue(3); when_row.addWidget(self.sched_gap)
        self.sched_unit=QComboBox(); self.sched_unit.addItems(list(schedule_plan.UNITS)); self.sched_unit.setCurrentText("hours"); when_row.addWidget(self.sched_unit)
        self.sched_clock=label("","Muted"); self.sched_clock.setWordWrap(False); when_row.addWidget(self.sched_clock); when_row.addStretch(1); pl.addLayout(when_row)
        self.sched_summary=label("Nothing scheduled: selected posts go up now.","Muted"); self.sched_summary.setWordWrap(True); pl.addWidget(self.sched_summary)
        self.when.currentTextChanged.connect(lambda *_: self._reschedule()); self.sched_unit.currentTextChanged.connect(lambda *_: self._reschedule())
        self.sched_start.dateTimeChanged.connect(lambda *_: self._reschedule()); self.sched_gap.valueChanged.connect(lambda *_: self._reschedule())
        copyright_row=QHBoxLayout(); copyright_row.addWidget(label("COPYRIGHT FOR SOLO IMAGE EXIF", "Eyebrow")); self.copyright_text=QLineEdit(); self.copyright_text.setPlaceholderText("Optional. Empty adds no copyright text."); self.copyright_text.setToolTip("Written to SOLO JPEG metadata and the Drive copy only. Never appended to captions. GRAM uploads retain the source file metadata."); copyright_row.addWidget(self.copyright_text,1); pl.addLayout(copyright_row)
        # One choice per site, saved as soon as it is clicked (SS-1998).
        self.keep_location=QCheckBox(snap_location.LABEL); self.keep_location.setToolTip(snap_location.EXPLAIN); self.keep_location.setEnabled(False)
        self.keep_location.setObjectName("KeepLocation")
        self.keep_location.toggled.connect(self._keep_location_changed); pl.addWidget(self.keep_location)
        l.addWidget(send)
        act,aa=card("Activity"); self.activity_card=act; self.log=QTextEdit(); self.log.setReadOnly(True); self.log.setMinimumHeight(72); aa.addWidget(self.log); l.addWidget(act,1); return page

    def _queue_page(self):
        page,l=self._page("Your posting queue","Edit the fields that matter. Selection, enrichment and posting all operate on this table.",preferred=False)
        tools=FlowLayout(); allb=QPushButton("Select all"); allb.clicked.connect(lambda:self._select_all(True)); tools.addWidget(allb); none=QPushButton("Select none"); none.clicked.connect(lambda:self._select_all(False)); tools.addWidget(none); clear=QPushButton("Clear queue"); clear.clicked.connect(self._clear_queue); tools.addWidget(clear); up=QPushButton("▲ Move up"); up.setToolTip("Move the highlighted row up one. You can also drag a row."); up.clicked.connect(lambda:self._move_row(-1)); tools.addWidget(up); down=QPushButton("▼ Move down"); down.setToolTip("Move the highlighted row down one. You can also drag a row."); down.clicked.connect(lambda:self._move_row(1)); tools.addWidget(down); rnd=QPushButton("Randomize"); rnd.setToolTip("Shuffle the posting order."); rnd.clicked.connect(self._randomize); tools.addWidget(rnd); reset_times=QPushButton("Reset times"); reset_times.setToolTip("Put every hand-set publish time back on the batch schedule."); reset_times.clicked.connect(self._reset_row_times); tools.addWidget(reset_times); tools.addStretch(1); review=QPushButton("Review prompt…"); review.clicked.connect(self._review_prompt); tools.addWidget(review); enrich=QPushButton("ENRICH SELECTED"); enrich.setObjectName("Primary"); enrich.clicked.connect(self._enrich); tools.addWidget(enrich); self.qpost_btn=QPushButton("POST"); self.qpost_btn.clicked.connect(lambda:self._post(None)); tools.addWidget(self.qpost_btn); self.qpost_solo=QPushButton("POST SOLO"); self.qpost_solo.clicked.connect(lambda:self._post(False)); tools.addWidget(self.qpost_solo); self.qpost_gram=QPushButton("POST GRAM"); self.qpost_gram.clicked.connect(lambda:self._post(True)); tools.addWidget(self.qpost_gram); self.queue_count=label("0 images","Muted"); self.queue_count.setWordWrap(False); tools.addWidget(self.queue_count); l.addLayout(tools)
        batch_tags=QHBoxLayout(); batch_tags.addWidget(label("ADDITIONAL HASHTAGS FOR THIS IMPORT", "Eyebrow")); self.additional_tags=QLineEdit(); self.additional_tags.setPlaceholderText("e.g. #photofrifall #horsconcours"); self.additional_tags.setToolTip("Appended to every selected image when this queue is published. Not saved to the site profile or enrichment prompt."); batch_tags.addWidget(self.additional_tags,1); l.addLayout(batch_tags)
        self.table=QueueTable(0,14); self.table.moved.connect(self._reorder); self.table.setHorizontalHeaderLabels(["USE","PREVIEW","FILE","TITLE","CAPTION","ALT TEXT","TAGS","COLOUR / B&W","ORIENTATION","CATEGORY","ALBUM","STATUS","PUBLISH AT (UTC)","SIZE"]); self.table.verticalHeader().setVisible(False); self.table.setAlternatingRowColors(True); self.table.setShowGrid(False); self.table.setSelectionBehavior(QAbstractItemView.SelectRows); self.table.setSelectionMode(QAbstractItemView.SingleSelection); self.table.setWordWrap(True); self.table.horizontalHeader().setHighlightSections(False); self.table.horizontalHeader().setSectionResizeMode(QHeaderView.ResizeToContents)
        # Preserve a readable minimum at narrow widths, with the table's own
        # horizontal scrollbar. Share the extra space at wider sizes.
        for column in self.table.REVIEW_MIN_WIDTHS:
            self.table.horizontalHeader().setSectionResizeMode(column, QHeaderView.Fixed)
        self.table.fit_review_columns()
        self.table.horizontalHeader().setSectionResizeMode(12,QHeaderView.Fixed); self.table.setColumnWidth(12,150)
        # SIZE sits right after the file it describes, though it is column 13.
        self.table.horizontalHeader().setSectionResizeMode(13,QHeaderView.Fixed); self.table.setColumnWidth(13,170)
        # STATUS wraps too: one long message used to squeeze every other column shut.
        self.table.horizontalHeader().setSectionResizeMode(11,QHeaderView.Fixed); self.table.setColumnWidth(11,170)
        self.table.horizontalHeader().moveSection(self.table.horizontalHeader().visualIndex(13),3)
        self.posting_size=label("","Muted"); self.posting_size.setWordWrap(True); l.addWidget(self.posting_size)
        # One click on a text cell opens it for editing (the fields were "only for
        # show" - editing needed a double-click nobody found). Enter commits. The
        # edited value is what ENRICH/POST read; a row's drag still starts from the
        # preview or file cell.
        self.table.setEditTriggers(QAbstractItemView.SelectedClicked|QAbstractItemView.DoubleClicked|QAbstractItemView.EditKeyPressed|QAbstractItemView.AnyKeyPressed)
        self.table.clicked.connect(lambda ix: self.table.edit(ix) if ix.column() in (3,4,5,6,9,10) else (self._edit_row_time(ix.row()) if ix.column()==12 else None))
        self._words=WordsDelegate(self.table)
        for c in (3,4,5,6): self.table.setItemDelegateForColumn(c,self._words)
        self.table.setTextElideMode(Qt.ElideMiddle); self.table.setMinimumHeight(400); l.addWidget(self.table,1)
        self._row_fit=QTimer(self); self._row_fit.setSingleShot(True); self._row_fit.setInterval(60); self._row_fit.timeout.connect(self._fit_rows)
        self.table.horizontalHeader().sectionResized.connect(lambda *_: self._row_fit.start())
        return page

    def _fit_rows(self):
        """Row height = wrapped text at the current column widths, never under the 118 px preview."""
        self.table.resizeRowsToContents()
        for r in range(self.table.rowCount()): self.table.setRowHeight(r,max(118,self.table.rowHeight(r)))

    def _settings_page(self):
        page,l=self._page("Connection and services","Profiles come from SNAP HQ's shared library. Secrets stay in the protected shared store.")
        site,sl=card("Selected site")
        self.url=QLineEdit(); self.url.setPlaceholderText("https://your-site.example"); self.key=QLineEdit(); self.key.setEchoMode(QLineEdit.Password); self.key.setPlaceholderText("Scoped API key"); self.url.textEdited.connect(self._address_typed); sl.addWidget(self.url); sl.addWidget(self.key); l.addWidget(site)
        svc,vl=card("AI and Google Drive")
        self.gemini=QLineEdit(); self.gemini.setEchoMode(QLineEdit.Password); self.gemini.setPlaceholderText("Gemini API key"); self.gemini.textEdited.connect(lambda _text:setattr(self,'_gemini_manually_edited',True)); self.gcreds=QLineEdit(); self.gcreds.setPlaceholderText("Google credentials JSON"); self.drive_folder=QLineEdit(); self.drive_folder.setPlaceholderText("Google Drive folder ID"); self.drive_folder.textChanged.connect(self._drive_status_changed); vl.addWidget(self.gemini); vl.addWidget(self.gcreds); vl.addWidget(self.drive_folder)
        self.gemini_source=label("Gemini key source: SNAP HQ shared store", "Muted"); vl.addWidget(self.gemini_source)
        row=QHBoxLayout(); choose=QPushButton("Choose credentials"); choose.clicked.connect(self._choose_creds); row.addWidget(choose)
        self.drive_auth_btn=QPushButton("Reconnect Drive"); self.drive_auth_btn.clicked.connect(self._auth_drive); row.addWidget(self.drive_auth_btn)
        gem_test=QPushButton("Test Gemini"); gem_test.clicked.connect(self._test_gemini); row.addWidget(gem_test)
        row.addStretch(1); save=QPushButton("SAVE SETTINGS"); save.setObjectName("Primary"); save.clicked.connect(self._save); row.addWidget(save); vl.addLayout(row); l.addWidget(svc); l.addStretch(1); return page

    def _show(self,n):
        self.pages.setCurrentIndex(n)
        for i,b in enumerate(self.nav): b.setChecked(i==n)
        # The queue is filled while its page is hidden (scan finishes on the Post
        # page), so the table had no real width and wrapped every caption one word
        # per line - 640 px rows. Re-fit once the page is actually on screen.
        if n==1 and hasattr(self,'_row_fit'): self._row_fit.start()

    def _load(self):
        names, skipped = snap_profiles.inventory_from(self.engine.profiles_list)
        self.profile_warning.setText(snap_profiles.skipped_profile_message(skipped))
        self.profile_warning.setVisible(bool(skipped))
        self.profile.blockSignals(True); self.profile.clear(); self.profile.addItems(names); self.profile.blockSignals(False)
        c=self.engine.config_fields(); self.url.setText(c['url']); self.key.setText(c['api_key']); self.folder.setText(c['last_image_folder']); self.manifest.setText(c['last_manifest_file']); self.gemini.setText(c['gemini_api_key']); self._gemini_manually_edited=False; self.gcreds.setText(c['google_credentials']); self.drive_folder.setText(c['drive_folder_id']); self.drive.setChecked(c['drive_enabled']); self.prompt.setText(c['gemini_last_prompt']); self.copyright_text.setText(c.get('copyright_text',''))
        if names: self._profile(names[0])

    def _profile(self,name):
        if not name:return
        # ADDITIONAL HASHTAGS ARE FOR ONE IMPORT, SO THEY DO NOT FOLLOW THE SITE.
        #
        # PREVENTATIVE ISOLATION, NOT AN INCIDENT FIX. Read the history before
        # changing this, because the first version of this comment got it wrong
        # and Codex caught it: the #fauxlaroid #fakepolaroid tags on the five
        # School of Hard Nocks posts came from that site's STORED PROMPT, which
        # instructed Gemini to add "the two required tags" (the shared pool at
        # shared_library/prompts/gemini_prompts.json). The field was never shown
        # to have carried them.
        #
        # The hole is real on its own merits, though. The field is cleared when
        # a folder is scanned and when the queue is cleared, but it was NOT
        # cleared when the site changed -- so a value typed for one blog stayed
        # in the box for the next, and post_start(additional_tags=...) appends
        # it to every image. One site's vocabulary must not be able to reach
        # another by sitting in a text box, whether or not it has yet.
        #
        # Cleared on a site change now, and SAID OUT LOUD rather than silently,
        # because a field emptying itself is its own small surprise.
        if self.additional_tags.text().strip():
            self.additional_tags.clear()
            self._say("Additional hashtags cleared: they belong to one import, not to the new site.")
        p=self.engine.profile_apply_to_post(name); self.url.setText(p['url']); self.key.setText(p['api_key']); self.gemini.setText(p['gemini_api_key']); self._gemini_manually_edited=False; self.gcreds.setText(p['google_credentials']); self.drive_folder.setText(p['drive_folder_id']); self.folder.setText(p['image_folder']); self._set_prompt_state(p); self.drive.setChecked(p['drive_enabled']); self.copyright_text.setText(p.get('copyright_text','')); self._show_keep_location(name); self._connect()

    def _show_keep_location(self,name):
        try: keep=self.engine.profile_keep_location(name)
        except Exception: keep=False
        self.keep_location.setEnabled(bool(name)); self._set_keep_location(keep)

    def _set_keep_location(self,keep):
        # Showing the stored choice is not choosing it.
        self.keep_location.blockSignals(True); self.keep_location.setChecked(keep); self.keep_location.blockSignals(False)

    # `toggled`, not `clicked`: voice control and screen readers tick a box
    # without a click, and it then showed a choice that was never saved.
    def _keep_location_changed(self,keep):
        name=self.profile.currentText()
        try: saved=self.engine.profile_keep_location(name,keep)
        except Exception as exc:
            self._show_keep_location(name); self._say(f"That choice was not saved: {exc}"); return
        self._set_keep_location(saved)
        self._say(f"{name}: the location saved in your photos will {'go out with them' if saved else 'be left out'}.")

    def _set_prompt_state(self,state):
        # Reloading the stored prompt discards any this-run-only edit, so the
        # warning flag goes with it rather than outliving what it described.
        self._prompt_unsaved = False
        presets=state.get('prompt_presets') or {'Default':state.get('prompt','')}
        selected=state.get('selected_prompt_preset') or state.get('default_prompt_preset') or next(iter(presets))
        self._prompt_default=state.get('default_prompt_preset') or next(iter(presets))
        self.prompt_preset.blockSignals(True); self.prompt_preset.clear(); self.prompt_preset.addItems(list(presets.keys())); self.prompt_preset.setCurrentText(selected); self.prompt_preset.blockSignals(False)
        self.prompt.setText(str(presets.get(selected,state.get('prompt','')) or ''))

    def _prompt_preset_changed(self,name):
        if not name or not self.profile.currentText():return
        try:self._set_prompt_state(self.engine.profile_select_prompt(self.profile.currentText(),name))
        except Exception as error:self._error(str(error))

    def _async(self,name,fn):
        self.pending[name]=True
        def go():
            try:self.bridge.done.emit(name,fn(),None)
            except Exception as e:self.bridge.done.emit(name,None,e)
        threading.Thread(target=go,daemon=True).start()

    def _leave_site(self,url):
        """Nothing can be posted until the site now shown answers."""
        self._connecting=self.engine.leave_site(url); self.pending.pop("connect",None)
        self._apply_site_mode(''); self._show_sizes()

    def _address_typed(self,url):
        self._leave_site(url); self._set_link_indicator(self.status,"CMS",False)

    def _connect(self,ack=False):
        # Read here, not in the thread: the site can be changed before it runs.
        url,key=self.url.text(),self.key.text(); self._leave_site(url); ticket=self._connecting
        def work():
            try:return ticket,self.engine.connect(url,key,True,ack,ticket=ticket),None
            except Exception as exc:return ticket,None,exc
        self.status.setText("● CMS Connecting…"); self.status.setObjectName("LinkOff"); self.status.style().unpolish(self.status); self.status.style().polish(self.status)
        self._async("connect",work)

    def _task_done(self,name,result,error):
        if name == "connect" and result:
            ticket,result,error=result
            if ticket!=self._connecting:return  # about a site no longer shown
        self.pending.pop(name,None)
        if name == 'drive_check':
            self.drive_check_btn.setEnabled(True)
            if error:
                self._set_link_indicator(self.drive_indicator, 'Drive', False)
                self.drive_status_line.setText('Drive: Check failed · ' + str(error))
                self._error(str(error))
            else: self._drive_check_done(result)
            return
        if error:
            if name == "connect": self._set_link_indicator(self.status, "CMS", False)
            self._error(str(error)); return
        if name=="connect":
            if result.get('needs_insecure_ack'):
                if QMessageBox.warning(self,"Insecure connection",result['reason'],QMessageBox.Ok|QMessageBox.Cancel)==QMessageBox.Ok: self._connect(ack=True)
                else: self._set_link_indicator(self.status,"CMS",False)
                return
            self._show_sizes(); self._apply_site_mode(result.get('site_mode','')); self._set_link_indicator(self.status, "CMS", True); self.cat.clear(); self.cat.addItems(result['categories']); self.cat.setEditable(True); self.album.clear(); self.album.addItems(result['albums']); self.album.setEditable(True); self._say(f"Connected to {result['base_url']} · {result['site_mode'] or 'site mode unknown'}")
        elif name in ("scan","manifest"):
            # Saved enrichment for this folder comes back on its own (the Tk window asked
            # first; the Qt window never called apply_resume at all, so a re-scan looked
            # like the work was gone). Nothing is re-sent to Gemini for restored rows.
            restored = 0
            try:
                if self.engine.recovery and self.engine.recovery.exists():
                    restored = self.engine.recovery.enriched_count_for(self.engine.entries)
                    if restored: result = self.engine.apply_resume()
            except Exception as e: self._say(f"Saved enrichment not restored: {e}")
            self.additional_tags.clear(); self._fill_queue(result); self._show(1)
            self._say(f"Loaded {result['count']} images." + (f" Restored saved enrichment for {restored} of them from the last run - no Gemini cost." if restored else ""))
            if restored: self.progress_text.setText(f"{restored} of {result['count']} images already enriched (restored from the last run).")

    def _choose_folder(self):
        p=QFileDialog.getExistingDirectory(self,"Choose image folder",self.folder.text());
        if p:self.folder.setText(p)
    def _choose_manifest(self):
        p,_=QFileDialog.getOpenFileName(self,"Choose manifest",self.folder.text(),"Text manifest (*.txt);;All files (*)");
        if p:self.manifest.setText(p)
    def _choose_creds(self):
        p,_=QFileDialog.getOpenFileName(self,"Choose Google credentials","","JSON (*.json)");
        if p:self.gcreds.setText(p)

    def _scan(self):
        manifest,folder=self.manifest.text(),self.folder.text()
        cat,album,orient=self.cat.currentText(),self.album.currentText(),self.orient.currentText()
        fn=(lambda:self.engine.load_manifest(manifest,folder)) if manifest.strip() else (lambda:self.engine.scan_folder(folder,cat,album,orient))
        self._async("manifest" if manifest.strip() else "scan",fn)

    def _fill_queue(self,data=None):
        data=data or self.engine.serialize_queue(); rows=data['rows']; self.table.setRowCount(len(rows))
        for r,row in enumerate(rows):
            use=QTableWidgetItem(); use.setFlags(Qt.ItemIsEnabled|Qt.ItemIsUserCheckable); use.setCheckState(Qt.Checked if row['selected'] else Qt.Unchecked); self.table.setItem(r,0,use)
            preview=QLabel(); preview.setAlignment(Qt.AlignCenter)
            preview.setText("Loading…")
            self.table.setCellWidget(r,1,preview); self.table.setRowHeight(r,118)
            for c,k in ((2,'file'),(3,'title'),(4,'caption'),(5,'alt'),(6,'tags'),(9,'category'),(10,'album'),(11,'status'),(13,'size')):
                text=str(row.get(k,""))
                if k=='status': text={'pending':'pending','enriched':'enriched','posting':'','ok':'POSTED','warning':'POSTED — CHECK','error':'ERROR'}.get(row.get('status',''),row.get('status',''))
                if k=='status' and row.get('status')=='error' and row.get('message'): text=f"ERROR: {row['message']}"
                if k=='status' and row.get('status')=='warning' and row.get('message'): text=f"POSTED — CHECK: {row['message']}"
                item=QTableWidgetItem(text)
                if k in ('file','status','size'): item.setFlags(item.flags() & ~Qt.ItemIsEditable)
                self.table.setItem(r,c,item)
            colour=QComboBox(); colour.addItem("—",""); colour.addItem("Colour","color"); colour.addItem("B&W","bw"); colour.setFixedHeight(36)
            colour.setCurrentIndex(max(0,colour.findData(row.get('color_mode','')))); self.table.setCellWidget(r,7,self._centred_control(colour))
            orient=QComboBox()
            for text,value in (("Auto","auto"),("Landscape","0"),("Portrait","1"),("Square","2")): orient.addItem(text,value)
            orient.setFixedHeight(36); orient.setCurrentIndex(max(0,orient.findData(row.get('orientation','auto')))); self.table.setCellWidget(r,8,self._centred_control(orient))
        self._thumb_generation = getattr(self, '_thumb_generation', 0) + 1
        self._load_thumbnails(self._thumb_generation, len(rows))
        self._fit_rows(); self._row_fit.start()
        self.queue_count.setText(f"{data['selected']} selected · {data['count']} images")
        self._show_sizes()
        self._reschedule(sync=False)

    def _show_sizes(self):
        """Say what size photographs will be posted at, and who decided it. Called again
        whenever the site changes, without refilling the rows, so edits are kept."""
        self.posting_size.setText(str(self.engine.posting_limits()['text']) if self.engine.client is not None
                                  else "Connect to a site to see the size photographs will be posted at.")
        for r,row in enumerate(self.engine.serialize_queue()['rows']):
            item=self.table.item(r,13)
            if item is not None: item.setText(row.get('size',''))

    def _load_thumbnails(self, generation, count, row=0):
        if generation != getattr(self, '_thumb_generation', None) or row >= count:
            return
        preview = self.table.cellWidget(row, 1)
        if preview is not None:
            try:
                encoded = self.engine.thumb(row, 108).partition(',')[2]
                pix = QPixmap(); pix.loadFromData(base64.b64decode(encoded))
                preview.setPixmap(pix)
            except Exception:
                preview.setText("No preview")
        QTimer.singleShot(0, lambda: self._load_thumbnails(generation, count, row + 1))

    def _centred_control(self, control):
        host=QWidget(); host._control=control; host.setAttribute(Qt.WA_TranslucentBackground); host.setStyleSheet("background:transparent")
        layout=QVBoxLayout(host); layout.setContentsMargins(3,3,3,3); layout.addStretch(1); layout.addWidget(control); layout.addStretch(1)
        return host

    def _sync_queue(self):
        for r in range(self.table.rowCount()):
            self.engine.set_selected(r,self.table.item(r,0).checkState()==Qt.Checked)
            patch={k:self.table.item(r,c).text() for c,k in ((3,'title'),(4,'caption'),(5,'alt'),(6,'tags'),(9,'category'),(10,'album'))}
            patch['color_mode']=self.table.cellWidget(r,7)._control.currentData() or ''
            patch['orientation']=self.table.cellWidget(r,8)._control.currentData() or 'auto'
            self.engine.update_entry(r,patch)

    def _review_prompt(self):
        dialog=QDialog(self); dialog.setWindowTitle("Review enrichment prompt"); dialog.resize(820,620)
        layout=QVBoxLayout(dialog)
        layout.addWidget(label("REVIEW THE PROMPT", "Eyebrow"))
        layout.addWidget(label("Choose a name for this site's prompt. Save preset remembers it in SNAP HQ; Make default uses it when no previous choice has been made.","Muted"))
        preset_row=QHBoxLayout(); preset_row.addWidget(label("PRESET NAME","Eyebrow")); preset_name=QLineEdit(self.prompt_preset.currentText() or "Default"); preset_row.addWidget(preset_name,1); make_default=QCheckBox("Make default"); make_default.setChecked(self.prompt_preset.currentText()==getattr(self,'_prompt_default','')); preset_row.addWidget(make_default); layout.addLayout(preset_row)
        editor=QTextEdit(); editor.setPlainText(self.prompt.text()); editor.setPlaceholderText("Leave blank to use SYBU's complete built-in enrichment prompt."); layout.addWidget(editor,1)
        buttons=QHBoxLayout(); cancel=QPushButton("CANCEL"); cancel.clicked.connect(dialog.reject); buttons.addWidget(cancel); buttons.addStretch(1)
        delete=QPushButton("DELETE PRESET"); buttons.addWidget(delete); use=QPushButton("USE FOR THIS RUN"); buttons.addWidget(use)
        save=QPushButton("SAVE PRESET"); save.setObjectName("Primary"); buttons.addWidget(save); layout.addLayout(buttons)
        def use_text():
            # "USE FOR THIS RUN" DOES NOT SAVE, and it used to look exactly like
            # saving: the prompt box showed the edited text and nothing said it
            # was temporary. Switch sites, or restart, and _set_prompt_state()
            # reloads the STORED preset and the edit is gone without a word.
            #
            # That is what "I thought I had already removed them" looks like
            # from the inside. Sean edited a prompt to take #fauxlaroid
            # #fakepolaroid out, used it for a run, and the stored prompt --
            # which really did require those two tags, in the shared pool at
            # shared_library/prompts/gemini_prompts.json -- was still the one
            # every later enrichment read.
            #
            # The edit still applies to this run, because that is the button's
            # job. It just says so now.
            self.prompt.setText(editor.toPlainText().strip())
            self._prompt_unsaved = True
            self._say("Prompt changed for THIS RUN ONLY — not saved. Use SAVE PRESET to keep it.")
            dialog.accept()
        def save_text():
            try:
                result=self.engine.profile_save_prompt(self.profile.currentText(),editor.toPlainText(),preset_name.text(),make_default.isChecked()); self._set_prompt_state(result); self._say(f"Prompt preset saved to SNAP HQ for {result['name']}."); dialog.accept()
            except Exception as error: self._error(str(error))
        def delete_text():
            try:
                result=self.engine.profile_delete_prompt(self.profile.currentText(),self.prompt_preset.currentText()); self._set_prompt_state(result); self._say("Prompt preset deleted."); dialog.accept()
            except Exception as error:self._error(str(error))
        use.clicked.connect(use_text); save.clicked.connect(save_text); delete.clicked.connect(delete_text); dialog.exec()

    def _select_all(self,on):
        for r in range(self.table.rowCount()):self.table.item(r,0).setCheckState(Qt.Checked if on else Qt.Unchecked)
        self.engine.set_all_selected(on)
        count = self.table.rowCount()
        self.queue_count.setText(f"{count if on else 0} selected · {count} images")

    def _reorder(self,src,dst):
        try:
            self._sync_queue(); self._fill_queue(self.engine.reorder(src,dst)); self.table.selectRow(dst); self._say(f"Moved image {src+1} to position {dst+1}.")
        except Exception as e:self._error(str(e))

    def _move_row(self,step):
        r=self.table.currentRow()
        if r<0: self._say("Highlight a row first."); return
        dst=r+step
        if 0<=dst<self.table.rowCount(): self._reorder(r,dst)

    def _randomize(self):
        if self.table.rowCount()<2: return
        try:
            self._sync_queue(); self._fill_queue(self.engine.shuffle()); self._say("Posting order randomized.")
        except Exception as e:self._error(str(e))

    def _clear_queue(self):
        if not self.table.rowCount(): return
        if QMessageBox.question(self,"Clear posting queue","Remove the images from this posting queue?\n\nThe image files themselves will not be deleted. Failed rows are retained so an upload problem cannot be lost.",QMessageBox.Yes|QMessageBox.Cancel,QMessageBox.Cancel)!=QMessageBox.Yes:return
        self._fill_queue(self.engine.clear_queue()); self.additional_tags.clear(); self._say("Posting queue cleared.")
        # RESTORED (SYBU 0.7.77). The Tk app ended _on_clear with
        # "if not self._cfg_visible: self._toggle_cfg()" -- clearing the queue
        # reopened the build-and-publish panel, because an empty queue is
        # nothing to look at and the next thing you do is load another batch.
        # The Qt rebuild dropped it and left you staring at an empty table.
        # Page 0 is "Post / Build and publish".
        #
        # AFTER the clear, never before: the confirm above returns early on
        # Cancel, so a cancelled clear leaves you where you were.
        self._show(0)

    def _enrich(self):
        try:
            self._sync_queue()
            # Already-enriched rows are skipped unless Sean says redo; the default
            # (and Esc / closing the box) is SKIP, so a misclick never pays twice.
            done=self.engine.selected_already_enriched(); redo=False
            ticked=sum(1 for r in range(self.table.rowCount()) if self.table.item(r,0).checkState()==Qt.Checked)
            if done:
                box=QMessageBox(self); box.setWindowTitle("Some are already enriched"); box.setIcon(QMessageBox.Question)
                box.setText(f"{done} of the {ticked} ticked images already have a caption, title or tags.")
                box.setInformativeText("Skip them and enrich only the rest? Enriching them again costs another AI request each and replaces what they have now.")
                skip=box.addButton(f"SKIP THOSE {done}",QMessageBox.AcceptRole); again=box.addButton("ENRICH THEM AGAIN",QMessageBox.DestructiveRole); box.addButton(QMessageBox.Cancel)
                box.setDefaultButton(skip); box.exec()
                if box.clickedButton() is again: redo=True
                elif box.clickedButton() is not skip: return
            self.engine.enrich_start(self.gemini.text(),self.prompt.text(),redo=redo); self.poll_seen['enrich']=0; self.progress.setValue(0); self.stop_btn.setEnabled(True)
            # Stay on the queue: the rows themselves show progress (STATUS
            # column + counter) instead of a bar on another page.
            skipped=set() if redo else {r for r in range(self.table.rowCount()) if self.engine._already_enriched(r)}
            self._enrich_total=sum(1 for r in range(self.table.rowCount()) if self.table.item(r,0).checkState()==Qt.Checked and r not in skipped); self._enrich_done=0
            for r in range(self.table.rowCount()):
                if self.table.item(r,0).checkState()==Qt.Checked and r not in skipped and self.table.item(r,11): self.table.item(r,11).setText("enriching…")
            # One place for progress: the bar + its label at the bottom (Sean 2026-09-18).
            self.progress_text.setText(f"Enriching 0/{self._enrich_total}…")
        except Exception as e:self._error(str(e))

    def _validate(self):
        try:
            self._sync_queue(); out=self.engine.validate(self.cat.currentText(),self.album.currentText()); QMessageBox.information(self,"Queue validation","Ready to post." if out['ok'] else "\n".join(out['issues'][:20]))
        except Exception as e:self._error(str(e))

    def _set_link_indicator(self, indicator, service, connected):
        indicator.setText("● %s %s" % (service, "Connected" if connected else "Disconnected"))
        indicator.setObjectName("LinkOn" if connected else "LinkOff")
        indicator.setCursor(Qt.ArrowCursor if connected else Qt.PointingHandCursor)
        indicator.setToolTip("" if connected else f"Click to reconnect {service}")
        indicator.style().unpolish(indicator); indicator.style().polish(indicator)

    def _on_cms_pill_clicked(self):
        if self.status.objectName() != "LinkOff" or "connect" in self.pending:
            return
        self._connect()

    def _on_drive_pill_clicked(self):
        if self.drive_indicator.objectName() != "LinkOff" or "drive_auth" in self.poll_seen:
            return
        if not self.drive.isChecked():
            self.drive.setChecked(True)
        self._auth_drive()

    def _drive_status_changed(self, *_):
        enabled = self.drive.isChecked()
        connected = self.engine.drive_service is not None
        self._set_link_indicator(self.drive_indicator, "Drive", enabled and connected)
        state = "Connected; folder not verified" if connected else "Not connected"
        self.drive_status_line.setText("Drive: %s · %s" % ("Enabled" if enabled else "Disabled", state))

    def _drive_check(self):
        """SS-1171. Answer "does Drive work" with no queue, no scan and no blog.

        The owner pressed Validate beside the Drive checkbox and was told to
        load images first, because that button validates the MANIFEST and never
        asked Drive anything. This asks Drive, and names which half failed.
        """
        if 'drive_check' in self.pending:
            return
        if 'post' in self.poll_seen:
            self._error('Wait for the current publishing batch before checking Drive.')
            return
        folder_id = self.drive_folder.text()
        self.engine.config['drive_enabled'] = self.drive.isChecked()
        self.drive_check_btn.setEnabled(False)
        self.drive_status_line.setText('Drive: Checking account and folder…')
        self._say('Checking Google Drive account and folder…')
        self._async('drive_check', lambda: self.engine.drive_check(folder_id))

    def _drive_check_done(self, out):
        try:
            if out.get('ok'):
                self._set_link_indicator(self.drive_indicator, 'Drive', self.drive.isChecked())
                from datetime import datetime
                self.drive_status_line.setText('Drive: %s · Connected as %s · Folder %s · Last verified %s' % ('Enabled' if self.drive.isChecked() else 'Disabled', out.get('account') or '(not reported)', out.get('name') or '(unnamed)', datetime.now().strftime('%H:%M:%S')))
                QMessageBox.information(
                    self, "Google Drive",
                    "Drive is reachable and this account can upload into the folder.\n\n"
                    "Folder: %s\nAccount: %s\nFree storage: %s"
                    % (out.get('name') or '(unnamed)', out.get('account') or '(not reported)',
                       ('%.2f GB' % (out['free_bytes'] / 1024**3)) if out.get('free_bytes') is not None else '(not reported)'))
                return
            self._set_link_indicator(self.drive_indicator, "Drive", False)
            head = {
                'disabled': "Drive attachment is switched off.",
                'no_service': "Drive is not connected in this session.",
                'no_folder': "No Drive folder id is set.",
                'auth': "Google refused the saved token.",
                'folder': "That folder cannot be reached.",
                'not_a_folder': "That id is a file, not a folder.",
                'not_writable': "This account cannot upload into the folder.",
                'account': "The Drive account and storage could not be verified.",
                'quota': "The Drive account has no free storage.",
            }.get(out.get('reason', ''), "Drive check failed.")
            detail = out.get('detail', '')
            visible_detail = detail
            if (out.get('reason') == 'no_service' or
                    detail.strip().rstrip('.') == head.strip().rstrip('.')):
                visible_detail = ''
            self.drive_status_line.setText("Drive: %s%s" % (
                head, (" · " + visible_detail) if visible_detail else ""))
            if out.get('reason') in ('no_service', 'auth'):
                box = QMessageBox(self)
                box.setIcon(QMessageBox.Warning)
                box.setWindowTitle("Google Drive")
                box.setText(head)
                if visible_detail:
                    box.setInformativeText(visible_detail)
                reconnect = box.addButton("Reconnect Drive", QMessageBox.AcceptRole)
                box.addButton(QMessageBox.Close)
                box.exec()
                if box.clickedButton() is reconnect:
                    self._show(2)
                    self._auth_drive()
            else:
                QMessageBox.warning(self, "Google Drive",
                                    head + (("\n\n" + detail) if detail else ""))
        except Exception as e:
            self._error(str(e))

    def _apply_site_mode(self,mode):
        """The blog decides solo vs gram (photoblog → SOLO, carousel → GRAM). One POST
        button that does the right thing; the explicit pair only when the blog's mode
        is unknown (old build, or a mode SYBU has no posting shape for)."""
        self._site_grams={'photoblog':False,'carousel':True}.get((mode or '').strip().lower())
        known=self._site_grams is not None
        text="POST GRAM" if self._site_grams else "POST SOLO"
        for b in (self.post_btn,self.qpost_btn): b.setVisible(known); b.setText(text); b.setToolTip(f"This blog is {'GRAMOFSMACK' if self._site_grams else 'SMACKONEOUT'} — posting as {'gram' if self._site_grams else 'solo'}.")
        for b in (self.post_solo,self.post_gram,self.qpost_solo,self.qpost_gram): b.setVisible(not known)

    def _post(self,grams):
        if 'drive_check' in self.pending:
            self._error('Wait for the Drive check to finish before publishing.')
            return
        if grams is None:
            grams=getattr(self,'_site_grams',None)
            if grams is None: self._error("Connect to the blog first — it decides solo or gram."); return
        try:
            self._sync_queue(); times=self.engine.apply_schedule(self._schedule_start(),self._gap_seconds()); self._paint_publish_column(times); pf=self.engine.post_preflight(grams,self.drive.isChecked())
            extra=self.additional_tags.text().strip()
            tag_note=f"\n\nAdditional hashtags: {extra}" if extra else ""
            when_note=f"\n\nSCHEDULED: {schedule_plan.summary(times)}." if any(times) else "\n\nAll of them go up now."
            drop_note=self.engine.schedule_drop_notice(getattr(self.engine,'last_schedule_dropped',[]))
            if drop_note: self._say(drop_note); when_note+=f"\n\n{drop_note}"
            if QMessageBox.question(self,"Confirm publish",f"Post {pf['count']} selected image(s) to {pf['dest']} as {'GRAM' if grams else 'SOLO'}?{when_note}{tag_note}",QMessageBox.Yes|QMessageBox.No)!=QMessageBox.Yes:return
            out=self.engine.post_start(grams,self.cat.currentText(),self.album.currentText(),self.orient.currentText(),"",self.copyright_text.text(),self.drive_folder.text(),ack_no_drive=True,ack_unknown_mode=True,drive_enabled=self.drive.isChecked(),additional_tags=extra)
            if out.get('needs_ack'): self._error("Google Drive is not connected."); return
            self.poll_seen['post']=0; self.progress.setValue(0); self.progress_text.setText(f"Publishing {pf['count']} image(s) to {pf['dest']}…"); self.stop_btn.setEnabled(True); self._fill_queue()
        except Exception as e:self._error(str(e))

    # ── scheduling ─────────────────────────────────────────────────────────
    def _schedule_start(self):
        """The batch start as a naive UTC datetime, or None when posting now."""
        if self.when.currentText() != "Schedule":
            return None
        q = self.sched_start.dateTime().toUTC()
        d, t = q.date(), q.time()
        return datetime.datetime(d.year(), d.month(), d.day(), t.hour(), t.minute())

    def _gap_seconds(self):
        return self.sched_gap.value() * schedule_plan.UNITS[self.sched_unit.currentText()]

    def _reschedule(self, sync=True):
        on = self.when.currentText() == "Schedule"
        for w in (self.sched_start, self.sched_gap, self.sched_unit):
            w.setEnabled(on)
        first = self.sched_start.dateTime().toUTC()
        self.sched_clock.setText(f"Site time (UTC). First post = {_alberta(first)} Alberta" if on else "")
        if not hasattr(self, "table"):
            return
        if sync and self.table.rowCount():
            self._sync_queue()
        times = self.engine.apply_schedule(self._schedule_start(), self._gap_seconds())
        self._paint_publish_column(times)
        self.sched_summary.setText(schedule_plan.summary(times))
        notice = self.engine.schedule_drop_notice(getattr(self.engine, 'last_schedule_dropped', []))
        if notice:
            self._say(notice)

    def _paint_publish_column(self, times):
        manual = [bool(getattr(e, "publish_manual", False)) for e in self.engine.entries]
        for r in range(self.table.rowCount()):
            t = times[r] if r < len(times) else ""
            if t:
                when = datetime.datetime.strptime(t, schedule_plan.SLOT_FORMAT).strftime("%a %d %b %H:%M")
                text = when
            else:
                text = "now" if self.table.item(r, 0) and self.table.item(r, 0).checkState() == Qt.Checked else ""
            item = self.table.item(r, 12)
            if item is None:
                item = QTableWidgetItem(); item.setFlags(item.flags() & ~Qt.ItemIsEditable); self.table.setItem(r, 12, item)
            hand = bool(t) and r < len(manual) and manual[r]
            font = item.font(); font.setItalic(hand); item.setFont(font)
            item.setText(text)
            item.setToolTip(("Set by hand. " if hand else "") + "Click to set this post's own time. Times are site time (UTC); Reset times puts it back on the batch schedule.")

    def _edit_row_time(self, row):
        if self.when.currentText() != "Schedule":
            self._say("Choose Schedule under WHEN TO PUBLISH first. With Now, every post goes up at once.")
            return
        self._sync_queue()
        e = self.engine.entries[row]
        dlg = QDialog(self); dlg.setWindowTitle("Publish time"); lay = QVBoxLayout(dlg)
        lay.addWidget(label(f"When should {e.file} go live? Site time (UTC).", "Muted"))
        pick = _utc_picker()
        current = getattr(e, "publish_at", "") or ""
        if current:
            pick.setDateTime(_qt_utc(current))
        else:
            pick.setDateTime(self.sched_start.dateTime())
        lay.addWidget(pick)
        clock = label("", "Muted"); lay.addWidget(clock)
        pick.dateTimeChanged.connect(lambda *_: clock.setText(f"= {_alberta(pick.dateTime().toUTC())} Alberta"))
        clock.setText(f"= {_alberta(pick.dateTime().toUTC())} Alberta")
        buttons = QHBoxLayout(); cancel = QPushButton("CANCEL"); batch = QPushButton("USE BATCH TIME"); ok = QPushButton("SET TIME"); ok.setObjectName("Primary")
        cancel.setDefault(True); cancel.setAutoDefault(True)
        for b in (cancel, batch): buttons.addWidget(b)
        buttons.addStretch(1); buttons.addWidget(ok); lay.addLayout(buttons)
        choice = {"value": None}
        cancel.clicked.connect(dlg.reject)
        batch.clicked.connect(lambda: (choice.update(value=""), dlg.accept()))
        ok.clicked.connect(lambda: (choice.update(value=_slot(pick.dateTime())), dlg.accept()))
        if dlg.exec() != QDialog.Accepted or choice["value"] is None:
            return
        self.engine.update_entry(row, {"publish_at": choice["value"], "publish_manual": choice["value"] != ""})
        self._reschedule()

    def _reset_row_times(self):
        self.engine.clear_manual_times()
        self._reschedule()
        self._say("Every post is back on the batch schedule.")

    def _auth_drive(self):
        try:
            self.engine.drive_toggle(True); self.engine.auth_drive(self.gcreds.text()); self.poll_seen['drive_auth']=0; self._say("Connecting Google Drive…")
        except Exception as e:self._error(str(e))

    def _restore_drive(self):
        """Silently reuse the protected Drive grant; never launch a browser."""
        try:
            out = self.engine.restore_drive(self.gcreds.text())
            if out.get('started'):
                self.poll_seen['drive_auth'] = 0
                self._say("Restoring Google Drive connection…")
            elif out.get('state') not in ('disabled', 'never') and out.get('detail'):
                self.drive_status_line.setText("Drive: " + out['detail'])
        except Exception as e:
            self.drive_status_line.setText("Drive: " + str(e))

    def _test_gemini(self):
        try:
            services=self.engine.shared_service_fields()
            if self._gemini_manually_edited:
                key=self.gemini.text().strip(); source="typed key (not yet saved)"
            else:
                key=services['gemini_api_key']; source="current key from SNAP HQ"; self.gemini.setText(key)
            self.gcreds.setText(services['google_credentials']); self.drive_folder.setText(services['drive_folder_id'])
            self.gemini_source.setText(f"Testing the {source}…")
            self.engine.gemini_test(key); self.poll_seen['gemini_test']=0; self._say(f"Testing Gemini using the {source}…")
        except Exception as e:self._error(str(e))

    def _poll(self):
        for key in ('enrich','post','drive_auth','gemini_test'):
            if key not in self.poll_seen:continue
            try:out=self.engine.op_poll(key,self.poll_seen[key])
            except Exception:continue
            self.poll_seen[key]=out.get('total_seen',self.poll_seen[key])
            for ev in out.get('events',[]):
                cur,total=ev.get('current',0),ev.get('total',1); self.progress.setValue(int(cur*100/max(1,total))); self._say(ev.get('message') or ev.get('file') or f"{key.title()} {cur}/{total}")
                if key=='enrich' and ev.get('type')=='progress' and ev.get('index') is not None: self._enrich_row_event(ev)
                if key=='post' and ev.get('type')=='progress':
                    self.progress_text.setText(f"Posting {cur}/{total} — {ev.get('file','')}: {'sent' if ev.get('success') else 'FAILED'}"); self._post_row_event(ev)
            if not out.get('running',False):
                self.poll_seen.pop(key,None); self.progress.setValue(100); self.stop_btn.setEnabled(bool(self.poll_seen)); self._fill_queue()
                if key=='post':
                    # From the batch itself: the queue and the site can both have changed.
                    done=out.get('result') or {}; failed=done.get('failed',0); posted=done.get('processed',0)-failed
                    # Result reads once, at the bottom; the top-right label stays "N selected · N images" (Sean 2026-09-18).
                    self.progress_text.setText(f"Batch done — {posted} posted, {failed} FAILED (red rows; see the log)." if failed else f"Batch complete — {posted} posted to {done.get('dest') or 'the blog'}.")
                else:
                    self.progress_text.setText(f"{key.replace('_',' ').title()} complete." if not out.get('error') else f"{key.replace('_',' ').title()} failed.")
                result=out.get('result') or {}
                if result.get('message'):self._say(result['message'])
                if key=='gemini_test':
                    ok=bool(result.get('ok')) and not out.get('error'); message=result.get('message') or out.get('error') or "No response."
                    self.gemini_source.setText(("Gemini key accepted by Google: " if ok else "Gemini key rejected by Google: ")+message)
                if key=='drive_auth' and not out.get('error'):
                    self._drive_status_changed()
                    self._say("Google Drive connected.")
                if out.get('error'):self._error(out['error'])

    def _save(self):
        _vw=self.engine.save_config({'url':self.url.text(),'api_key':self.key.text(),'last_image_folder':self.folder.text(),'last_manifest_file':self.manifest.text(),'google_credentials':self.gcreds.text(),'drive_folder_id':self.drive_folder.text(),'gemini_api_key':self.gemini.text(),'gemini_last_prompt':self.prompt.text(),'copyright_text':self.copyright_text.text()}); self._gemini_manually_edited=False; self.engine.drive_toggle(self.drive.isChecked()); self.gemini_source.setText("Gemini key source: SNAP HQ shared store"); self._say("Settings saved to the shared store.")
        if _vw: self._say("⚠ KEY NOT REMEMBERED — "+_vw); self.progress_text.setText("⚠ Key not remembered: "+_vw)
    def _post_row_event(self,ev):
        r=ev.get('index')
        if r is None or r>=self.table.rowCount(): return
        item=self.table.item(r,11)
        if item is None: return
        good=ev.get('success') and ev.get('size_ok',True)
        item.setText("POSTED" if good else f"POSTED — CHECK: {ev.get('message','')}" if ev.get('success') else f"ERROR: {ev.get('message','')}")
        item.setForeground(Qt.GlobalColor.green if good else Qt.GlobalColor.red)
        if ev.get('size') and self.table.item(r,13): self.table.item(r,13).setText(ev['size'])

    def _stop(self):
        stopped=[]
        for key in list(self.poll_seen):
            try:
                out=self.engine.cancel_post() if key=='post' else self.engine.cancel_op(key)
                if out.get('cancelling'): stopped.append(key)
            except Exception as e:self._error(str(e))
        self.progress_text.setText("Stopping after the current image…" if stopped else "Nothing is running."); self.stop_btn.setEnabled(False)

    def _enrich_row_event(self,ev):
        r=int(ev['index'])
        if r<0 or r>=self.table.rowCount(): return
        row=ev.get('row') or {}
        if ev.get('ok'):
            for c,k in ((3,'title'),(4,'caption'),(5,'alt'),(6,'tags'),(9,'category'),(10,'album')):
                if self.table.item(r,c) is not None and row.get(k) is not None: self.table.item(r,c).setText(str(row.get(k,"")))
            if self.table.item(r,11): self.table.item(r,11).setText("enriched")
            self.table.resizeRowToContents(r); self.table.setRowHeight(r,max(118,self.table.rowHeight(r)))
        else:
            if self.table.item(r,11): self.table.item(r,11).setText(f"ERROR: {ev.get('message') or 'enrichment failed'}")
        self._enrich_done=getattr(self,'_enrich_done',0)+1
        total=max(1,getattr(self,'_enrich_total',ev.get('total',1)))
        self.progress.setValue(int(self._enrich_done*100/total))
        self.progress_text.setText(f"Enriching {self._enrich_done}/{total}…" if self._enrich_done<total else f"Enriched {total}/{total}.")

    def _say(self,text): self.log.append(str(text))
    def _error(self,text): QMessageBox.critical(self,"SYBU needs attention",text); self._say("ERROR · "+text)


def run():
    app=QApplication.instance() or QApplication(sys.argv); app.setStyle("Fusion"); app.setStyleSheet(STYLE); app.setApplicationName("SMACK YOUR BATCH UP"); w=Window(); w.show(); return app.exec()

# ===== SNAPSMACK EOF =====
