"""SHOTS FIRED month calendar and colour-coded blog list (0.1.4).

Sean's layout, 11 Dec 2026: a thin list of blogs on the left, each with its
own colour; a month calendar on the right. Every day shows one small numbered
box per blog that has posts that day, in that blog's colour, plus the day's
total. Hovering a blog brightens its boxes across the month. Clicking a day
lists that day's posts. Scheduled posts only.

The count is always printed in the box and in its tooltip, so the colour is
never the only way to tell blogs apart.
"""

import calendar
import datetime
import zlib

from PySide6.QtCore import QRectF, QSize, Qt, Signal
from PySide6.QtGui import QColor, QFont, QPainter, QPen
from PySide6.QtWidgets import (
    QHBoxLayout, QLabel, QListWidget, QListWidgetItem, QPushButton,
    QSizePolicy, QVBoxLayout, QWidget,
)

BG = QColor("#131713")
CELL = QColor("#171c17")
CELL_OTHER_MONTH = QColor("#101410")
GRID = QColor("#374536")
TEXT = QColor("#e8efe6")
DIM = QColor("#657463")
ACCENT = QColor("#39e518")


# Distinct, readable colours on the dark background. Each blog takes one,
# starting from a slot derived from its address; a blog whose slot is taken
# moves to the next free one. Blogs are placed in address order, so a blog
# keeps its colour between runs while the fleet stays the same.
_PALETTE = [
    "#e6194b", "#3cb44b", "#ffe119", "#4c8dff", "#f58231", "#b26bff",
    "#42d4f4", "#f032e6", "#bfef45", "#fabed4", "#47c9a2", "#dcbeff",
    "#c88a4a", "#fffac8", "#ff6f61", "#aaffc3", "#d6c447", "#ffd8b1",
    "#8aa1ff", "#a9a9a9", "#ff9f1c", "#2ec4b6", "#e9c46a", "#f4a261",
    "#90be6d", "#ff70a6", "#70d6ff", "#c3a6ff", "#d0f4de", "#ffadad",
]
_ASSIGNED = {}


def _key(site_url: str) -> str:
    return site_url.strip().lower().rstrip("/")


def assign_colours(site_urls) -> None:
    """Give every blog in the fleet its own colour (see _PALETTE)."""
    _ASSIGNED.clear()
    taken = set()
    for url in sorted({_key(u) for u in site_urls}):
        slot = zlib.crc32(url.encode("utf-8")) % len(_PALETTE)
        for step in range(len(_PALETTE)):
            candidate = (slot + step) % len(_PALETTE)
            if candidate not in taken or len(taken) >= len(_PALETTE):
                break
        taken.add(candidate)
        _ASSIGNED[url] = candidate


def blog_colour(site_url: str) -> QColor:
    """The blog's colour from assign_colours(), or its address slot if unknown."""
    url = _key(site_url)
    slot = _ASSIGNED.get(url, zlib.crc32(url.encode("utf-8")) % len(_PALETTE))
    return QColor(_PALETTE[slot])


def text_on(colour: QColor) -> QColor:
    """Black or white text, whichever reads better on the box colour."""
    r, g, b = colour.red(), colour.green(), colour.blue()
    return QColor("#0b0d0b") if (0.299 * r + 0.587 * g + 0.114 * b) > 140 else QColor("#ffffff")


class BlogList(QListWidget):
    """The thin list of blogs. Emits the hovered blog's URL ('' when none)."""

    hovered = Signal(str)

    def __init__(self, parent=None):
        super().__init__(parent)
        self.setAccessibleName("Blogs")
        self.setMouseTracking(True)
        self.setFixedWidth(230)
        self.setSelectionMode(QListWidget.SelectionMode.NoSelection)
        self.setHorizontalScrollBarPolicy(Qt.ScrollBarPolicy.ScrollBarAlwaysOff)
        self.setTextElideMode(Qt.TextElideMode.ElideMiddle)
        self.itemEntered.connect(lambda item: self.hovered.emit(item.data(Qt.ItemDataRole.UserRole) or ""))

    def leaveEvent(self, event):
        self.hovered.emit("")
        super().leaveEvent(event)

    def set_blogs(self, blogs):
        """blogs: list of (url, name, count)."""
        self.clear()
        for url, name, count in blogs:
            item = QListWidgetItem(f"{name}   ({count})")
            item.setData(Qt.ItemDataRole.UserRole, url)
            item.setToolTip(f"{name}: {count} scheduled post{'s' if count != 1 else ''}")
            swatch = blog_colour(url)
            item.setData(Qt.ItemDataRole.DecorationRole, swatch)
            if count == 0:
                item.setForeground(DIM)
            self.addItem(item)


class MonthGrid(QWidget):
    """Seven columns by six weeks. Paints each day's per-blog count boxes."""

    day_clicked = Signal(object)

    # Sized so the count inside each box reads at the default window size
    # (PM 16187): bold, one point larger than the window's normal text.
    BOX_W, BOX_H, GAP = 34, 24, 4

    def __init__(self, parent=None):
        super().__init__(parent)
        self.setAccessibleName("Scheduled posts by day")
        self.setMouseTracking(True)
        self.setMinimumSize(QSize(560, 420))
        self.setSizePolicy(QSizePolicy.Policy.Expanding, QSizePolicy.Policy.Expanding)
        today = datetime.date.today()
        self.year, self.month = today.year, today.month
        self.counts = {}        # date -> list of (url, name, count)
        self.highlight = ""     # hovered blog url
        self.selected = None    # selected date
        self._hit = {}          # (col, row) -> date
        self._cal = calendar.Calendar(firstweekday=6)  # weeks start on Sunday

    def set_counts(self, counts):
        self.counts = counts
        self.update()

    def set_month(self, year, month):
        self.year, self.month = year, month
        self.update()

    def set_highlight(self, url):
        if url != self.highlight:
            self.highlight = url
            self.update()

    def weeks(self):
        days = list(self._cal.itermonthdates(self.year, self.month))
        while len(days) < 42:
            days.append(days[-1] + datetime.timedelta(days=1))
        return [days[i:i + 7] for i in range(0, 42, 7)]

    def _geometry(self):
        head = 24
        w = self.width() / 7.0
        h = (self.height() - head) / 6.0
        return head, w, h

    def paintEvent(self, event):
        p = QPainter(self)
        p.setRenderHint(QPainter.RenderHint.Antialiasing)
        p.fillRect(self.rect(), BG)
        head, w, h = self._geometry()
        small = QFont(self.font())
        small.setPointSizeF(max(7.5, small.pointSizeF() - 1))
        bold = QFont(self.font())
        bold.setBold(True)
        p.setPen(DIM)
        p.setFont(small)
        for c, name in enumerate(("SUN", "MON", "TUE", "WED", "THU", "FRI", "SAT")):
            p.drawText(QRectF(c * w, 0, w, head), Qt.AlignmentFlag.AlignCenter, name)
        today = datetime.date.today()
        self._hit = {}
        for r, week in enumerate(self.weeks()):
            for c, day in enumerate(week):
                self._hit[(c, r)] = day
                cell = QRectF(c * w + 1, head + r * h + 1, w - 2, h - 2)
                in_month = day.month == self.month
                p.fillRect(cell, CELL if in_month else CELL_OTHER_MONTH)
                border = ACCENT if day == self.selected else GRID
                p.setPen(QPen(border, 2 if day == self.selected else 1))
                p.setBrush(Qt.BrushStyle.NoBrush)
                p.drawRect(cell)
                p.setFont(bold if day == today else small)
                p.setPen(ACCENT if day == today else (TEXT if in_month else DIM))
                p.drawText(cell.adjusted(6, 4, -6, -4), Qt.AlignmentFlag.AlignLeft | Qt.AlignmentFlag.AlignTop,
                           str(day.day))
                entries = self.counts.get(day, [])
                if not entries:
                    continue
                total = sum(n for _, _, n in entries)
                p.setFont(small)
                p.setPen(TEXT)
                p.drawText(cell.adjusted(6, 4, -6, -4), Qt.AlignmentFlag.AlignRight | Qt.AlignmentFlag.AlignTop,
                           f"{total} total")
                box_font = QFont(self.font())
                box_font.setBold(True)
                box_font.setPointSizeF(box_font.pointSizeF() + 1)
                self._paint_boxes(p, cell, entries, box_font)
        p.end()

    def _paint_boxes(self, p, cell, entries, font):
        x0, y0 = cell.left() + 6, cell.top() + 26
        per_row = max(1, int((cell.width() - 12 + self.GAP) // (self.BOX_W + self.GAP)))
        rows = max(1, int((cell.bottom() - 4 - y0 + self.GAP) // (self.BOX_H + self.GAP)))
        capacity = per_row * rows
        if self.highlight:
            # Bring the hovered blog's box to the front so it is never hidden in "+N".
            entries = sorted(entries, key=lambda e: e[0] != self.highlight)
        shown = entries if len(entries) <= capacity else entries[:capacity - 1]
        slots = [("box", e) for e in shown]
        if len(shown) < len(entries):
            slots.append(("more", len(entries) - len(shown)))
        for i, (kind, value) in enumerate(slots):
            x = x0 + (i % per_row) * (self.BOX_W + self.GAP)
            y = y0 + (i // per_row) * (self.BOX_H + self.GAP)
            box = QRectF(x, y, self.BOX_W, self.BOX_H)
            p.setFont(font)
            if kind == "more":
                p.setPen(QPen(GRID, 1))
                p.setBrush(Qt.BrushStyle.NoBrush)
                p.drawRoundedRect(box, 3, 3)
                p.setPen(TEXT)
                p.drawText(box, Qt.AlignmentFlag.AlignCenter, f"+{value}")
                continue
            url, name, n = value
            base = blog_colour(url)
            colour = QColor(base)
            dimmed = bool(self.highlight) and url != self.highlight
            lit = bool(self.highlight) and url == self.highlight
            if dimmed:
                colour.setAlpha(55)
            p.setPen(QPen(ACCENT if lit else base.darker(160), 3 if lit else 1))
            p.setBrush(colour)
            p.drawRoundedRect(box, 3, 3)
            text = text_on(base)
            if dimmed:
                text.setAlpha(90)
            p.setPen(text)
            p.drawText(box, Qt.AlignmentFlag.AlignCenter, str(n))
        p.setBrush(Qt.BrushStyle.NoBrush)

    def _day_at(self, pos):
        head, w, h = self._geometry()
        if pos.y() < head:
            return None
        return self._hit.get((int(pos.x() // w), int((pos.y() - head) // h)))

    def mousePressEvent(self, event):
        day = self._day_at(event.position())
        if day is not None:
            self.selected = day
            self.update()
            self.day_clicked.emit(day)

    def mouseMoveEvent(self, event):
        day = self._day_at(event.position())
        entries = self.counts.get(day, []) if day else []
        if entries:
            self.setToolTip("\n".join(f"{name}: {n}" for _, name, n in entries))
        else:
            self.setToolTip("")


class CalendarPanel(QWidget):
    """Month header with previous/next buttons above the month grid."""

    def __init__(self, parent=None):
        super().__init__(parent)
        layout = QVBoxLayout(self)
        layout.setContentsMargins(0, 0, 0, 0)
        bar = QHBoxLayout()
        self.prev = QPushButton("◀  PREVIOUS MONTH")
        self.next = QPushButton("NEXT MONTH  ▶")
        self.title = QLabel()
        self.title.setAlignment(Qt.AlignmentFlag.AlignCenter)
        font = QFont(self.title.font())
        font.setBold(True)
        font.setPointSizeF(font.pointSizeF() + 3)
        self.title.setFont(font)
        bar.addWidget(self.prev)
        bar.addWidget(self.title, 1)
        bar.addWidget(self.next)
        layout.addLayout(bar)
        self.grid = MonthGrid()
        layout.addWidget(self.grid, 1)
        self.prev.clicked.connect(lambda: self.step(-1))
        self.next.clicked.connect(lambda: self.step(1))
        self._update_title()

    def step(self, delta):
        month = self.grid.month - 1 + delta
        self.grid.set_month(self.grid.year + month // 12, month % 12 + 1)
        self._update_title()

    def show_month(self, year, month):
        self.grid.set_month(year, month)
        self._update_title()

    def _update_title(self):
        self.title.setText(datetime.date(self.grid.year, self.grid.month, 1).strftime("%B %Y").upper())


def counts_by_day(posts, names):
    """date -> [(url, name, count)] in a stable blog order (by name)."""
    tally = {}
    for post in posts:
        day = post.img_date.date()
        tally.setdefault(day, {}).setdefault(post.site_url, 0)
        tally[day][post.site_url] += 1
    result = {}
    for day, per in tally.items():
        rows = [(url, names.get(url, url), n) for url, n in per.items()]
        rows.sort(key=lambda row: row[1].lower())
        result[day] = rows
    return result

# ===== SNAPSMACK EOF =====
