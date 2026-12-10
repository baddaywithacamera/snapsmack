"""CMS-matched TRAFFIC STATS dashboard widgets for TRAFFIC COP.

Mirrors the layout, section order, plain labels, and Midnight Lime / geometry
CSS styling of snapsmack's smack-stats.php.

# SNAPSMACK_EOF_HEADER
# Last non-empty line must be the Python SNAPSMACK EOF marker.
"""
from datetime import datetime
from PySide6.QtCore import QRectF, QSize, Qt
from PySide6.QtGui import QColor, QPainter, QPainterPath
from PySide6.QtWidgets import (
    QFrame, QGridLayout, QHBoxLayout, QLabel, QSizePolicy, QVBoxLayout, QWidget,
)

ACCENT = '#39FF14'
BG_PRIMARY = '#141414'
BG_CARD = '#1a1a1a'
BG_HEAT_ZERO = '#111111'
BORDER = '#333333'
TEXT_PRIMARY = '#cccccc'
TEXT_SECONDARY = '#9a9a9a'

_COUNTRY_NAMES = {
    'AE': 'United Arab Emirates', 'AR': 'Argentina', 'AT': 'Austria',
    'AU': 'Australia', 'BE': 'Belgium', 'BG': 'Bulgaria', 'BR': 'Brazil',
    'CA': 'Canada', 'CH': 'Switzerland', 'CL': 'Chile', 'CN': 'China',
    'CO': 'Colombia', 'CZ': 'Czechia', 'DE': 'Germany', 'DK': 'Denmark',
    'EE': 'Estonia', 'EG': 'Egypt', 'ES': 'Spain', 'FI': 'Finland',
    'FR': 'France', 'GB': 'United Kingdom', 'GR': 'Greece', 'HK': 'Hong Kong',
    'HR': 'Croatia', 'HU': 'Hungary', 'ID': 'Indonesia', 'IE': 'Ireland',
    'IL': 'Israel', 'IN': 'India', 'IS': 'Iceland', 'IT': 'Italy',
    'JP': 'Japan', 'KR': 'South Korea', 'LT': 'Lithuania', 'LU': 'Luxembourg',
    'LV': 'Latvia', 'MX': 'Mexico', 'MY': 'Malaysia', 'NL': 'Netherlands',
    'NO': 'Norway', 'NZ': 'New Zealand', 'PE': 'Peru', 'PH': 'Philippines',
    'PL': 'Poland', 'PT': 'Portugal', 'RO': 'Romania', 'RS': 'Serbia',
    'RU': 'Russia', 'SA': 'Saudi Arabia', 'SE': 'Sweden', 'SG': 'Singapore',
    'SI': 'Slovenia', 'SK': 'Slovakia', 'TH': 'Thailand', 'TR': 'Turkey',
    'TW': 'Taiwan', 'UA': 'Ukraine', 'UK': 'United Kingdom', 'US': 'United States',
    'VN': 'Vietnam', 'ZA': 'South Africa',
}


def country_name(code: str) -> str:
    """Return full country name for a 2-letter ISO code, or the input if already named."""
    cleaned = str(code or '').strip()
    if len(cleaned) == 2:
        return _COUNTRY_NAMES.get(cleaned.upper(), cleaned.upper())
    return cleaned


def _blend_hex(base_hex: str, top_hex: str, ratio: float) -> QColor:
    base = QColor(base_hex)
    top = QColor(top_hex)
    t = max(0.0, min(1.0, ratio))
    return QColor(
        round(base.red() + (top.red() - base.red()) * t),
        round(base.green() + (top.green() - base.green()) * t),
        round(base.blue() + (top.blue() - base.blue()) * t),
    )


def make_scorecard(title: str, value: str, subtitle: str = '') -> QFrame:
    """Four-column KPI card matching .stats-scorecard in smack-stats.php."""
    card = QFrame()
    card.setStyleSheet(
        f'QFrame {{ background: {BG_CARD}; border: 1px solid {BORDER}; '
        f'border-radius: 6px; padding: 14px 12px; }}'
    )
    box = QVBoxLayout(card)
    box.setSpacing(4)
    box.setContentsMargins(6, 4, 6, 4)

    lbl_v = QLabel(value)
    lbl_v.setAlignment(Qt.AlignCenter)
    lbl_v.setStyleSheet(
        f'color: {ACCENT}; font-size: 26px; font-weight: 700; border: none; padding: 0;'
    )
    lbl_t = QLabel(title.upper())
    lbl_t.setAlignment(Qt.AlignCenter)
    lbl_t.setStyleSheet(
        f'color: {TEXT_SECONDARY}; font-size: 11px; font-weight: 600; '
        f'letter-spacing: 1px; border: none; padding: 0;'
    )
    box.addWidget(lbl_v)
    box.addWidget(lbl_t)
    if subtitle:
        lbl_s = QLabel(subtitle)
        lbl_s.setAlignment(Qt.AlignCenter)
        lbl_s.setWordWrap(True)
        lbl_s.setStyleSheet(
            f'color: #7d7d7d; font-size: 10px; border: none; padding: 0;'
        )
        box.addWidget(lbl_s)
    return card


def make_section_header(title: str) -> QLabel:
    """Section heading matching .stats-section h3."""
    lbl = QLabel(title.upper())
    lbl.setStyleSheet(
        f'color: {TEXT_PRIMARY}; font-size: 13px; font-weight: 600; '
        f'letter-spacing: 1px; padding: 0 0 6px 0; '
        f'border-bottom: 1px solid {BORDER}; margin-top: 8px;'
    )
    return lbl


class SparklineChart(QWidget):
    """30-day vertical bar sparkline matching .stats-sparkline in smack-stats.php."""

    def __init__(self, series: list[dict]):
        super().__init__()
        self._series = series or []
        self.setMinimumHeight(104)
        self.setMaximumHeight(104)
        self.setSizePolicy(QSizePolicy.Expanding, QSizePolicy.Fixed)
        self.setMouseTracking(True)

    def paintEvent(self, event):
        painter = QPainter(self)
        painter.setRenderHint(QPainter.Antialiasing, False)
        w = self.width()
        h = self.height()
        chart_h = h - 22
        if not self._series or w <= 0 or chart_h <= 0:
            return

        max_views = max((int(d.get('views', 0)) for d in self._series), default=0)
        n = len(self._series)
        gap = 1
        bar_w = max(2.0, (w - gap * max(n - 1, 0)) / max(n, 1))
        bar_color = QColor(ACCENT)
        bar_color.setAlphaF(0.72)

        for i, item in enumerate(self._series):
            views = int(item.get('views', 0))
            pct = (views / max_views) if max_views > 0 else 0.0
            bh = max(2, round(pct * (chart_h - 2)))
            x = round(i * (bar_w + gap))
            bw = max(1, round(bar_w))
            y = chart_h - bh
            painter.fillRect(x, y, bw, bh, bar_color)

        # Bottom date labels (start date left, end date right) in plain format e.g. "10 Nov"
        def _plain_day(raw: str) -> str:
            try:
                return datetime.strptime(raw, '%Y-%m-%d').strftime('%d %b').lstrip('0')
            except ValueError:
                return raw

        painter.setPen(QColor('#8f8f8f'))
        font = painter.font()
        font.setPointSize(9)
        painter.setFont(font)
        start_day = _plain_day(str(self._series[0].get('day', '')))
        end_day = _plain_day(str(self._series[-1].get('day', '')))
        painter.drawText(0, chart_h + 15, start_day)
        end_w = painter.fontMetrics().horizontalAdvance(end_day)
        painter.drawText(max(0, w - end_w), chart_h + 15, end_day)

    def mouseMoveEvent(self, event):
        if not self._series or self.width() <= 0:
            return
        idx = int(event.position().x() / self.width() * len(self._series))
        idx = max(0, min(len(self._series) - 1, idx))
        item = self._series[idx]
        self.setToolTip(f"{item.get('day', '')}: {int(item.get('views', 0)):,} views")


class _BarItem(QWidget):
    """Single horizontal bar row matching .stats-bar-item."""

    def __init__(self, label: str, count: int, max_count: int, fill_hex: str):
        super().__init__()
        self._ratio = (count / max_count) if max_count > 0 else 0.0
        self._fill = QColor(fill_hex)
        self._fill.setAlphaF(0.16)
        self.setMinimumHeight(26)
        self.setSizePolicy(QSizePolicy.Expanding, QSizePolicy.Fixed)

        row = QHBoxLayout(self)
        row.setContentsMargins(8, 3, 8, 3)
        lbl = QLabel(label)
        lbl.setStyleSheet(f'color: {TEXT_PRIMARY}; font-size: 12px; background: transparent; border: none;')
        cnt = QLabel(f'{count:,}')
        cnt.setStyleSheet(f'color: {TEXT_SECONDARY}; font-size: 12px; font-weight: 600; background: transparent; border: none;')
        row.addWidget(lbl, 1)
        row.addWidget(cnt, 0, Qt.AlignRight)

    def paintEvent(self, event):
        painter = QPainter(self)
        painter.setRenderHint(QPainter.Antialiasing, True)
        fill_w = max(0.0, self.width() * self._ratio)
        if fill_w > 0:
            path = QPainterPath()
            path.addRoundedRect(QRectF(0, 0, fill_w, self.height()), 3, 3)
            painter.fillPath(path, self._fill)


class BarListWidget(QWidget):
    """Vertical stack of horizontal bar items matching .stats-bar-list."""

    def __init__(self, rows: list[dict], fill_hex: str, empty_text: str, count_key: str = 'requests'):
        super().__init__()
        box = QVBoxLayout(self)
        box.setContentsMargins(0, 0, 0, 0)
        box.setSpacing(4)
        if not rows:
            empty = QLabel(empty_text)
            empty.setStyleSheet(f'color: #7d7d7d; font-size: 12px; font-style: italic;')
            box.addWidget(empty)
            return
        max_val = max((int(r.get(count_key, 0)) for r in rows), default=1) or 1
        for row in rows:
            box.addWidget(_BarItem(str(row.get('name', '')), int(row.get(count_key, 0)), max_val, fill_hex))


class HeatmapWidget(QWidget):
    """7x24 Peak Hours heatmap matching .stats-heatmap in smack-stats.php."""

    _DAYS = ('Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat')
    _CELL = 18
    _GAP = 3
    _LEFT_W = 36
    _TOP_H = 18

    def __init__(self, grid: list[list[int]]):
        super().__init__()
        self._grid = grid if len(grid) == 7 else [[0] * 24 for _ in range(7)]
        self._max = max((max(row) for row in self._grid), default=0)
        self.setMinimumSize(self.sizeHint())
        self.setMaximumHeight(self.sizeHint().height())
        self.setMouseTracking(True)

    def sizeHint(self) -> QSize:
        w = self._LEFT_W + 24 * (self._CELL + self._GAP)
        h = self._TOP_H + 7 * (self._CELL + self._GAP) + 4
        return QSize(w, h)

    def paintEvent(self, event):
        painter = QPainter(self)
        painter.setRenderHint(QPainter.Antialiasing, True)
        font = painter.font()
        font.setPointSize(8)
        painter.setFont(font)

        # Hour column headers (0..23)
        painter.setPen(QColor('#8f8f8f'))
        for h in range(24):
            x = self._LEFT_W + h * (self._CELL + self._GAP)
            txt = str(h)
            tw = painter.fontMetrics().horizontalAdvance(txt)
            painter.drawText(x + (self._CELL - tw) // 2, self._TOP_H - 5, txt)

        # Rows: Sun..Sat
        for d, day_name in enumerate(self._DAYS):
            y = self._TOP_H + d * (self._CELL + self._GAP)
            painter.setPen(QColor(TEXT_SECONDARY))
            painter.drawText(0, y + self._CELL - 4, day_name)
            row = self._grid[d] if d < len(self._grid) else []
            for h in range(24):
                val = int(row[h]) if h < len(row) else 0
                ratio = (val / self._max) if self._max > 0 else 0.0
                color = _blend_hex(BG_HEAT_ZERO, ACCENT, ratio)
                x = self._LEFT_W + h * (self._CELL + self._GAP)
                path = QPainterPath()
                path.addRoundedRect(QRectF(x, y, self._CELL, self._CELL), 2, 2)
                painter.fillPath(path, color)

    def mouseMoveEvent(self, event):
        x = int(event.position().x()) - self._LEFT_W
        y = int(event.position().y()) - self._TOP_H
        if x < 0 or y < 0:
            self.setToolTip('')
            return
        h = x // (self._CELL + self._GAP)
        d = y // (self._CELL + self._GAP)
        if 0 <= d < 7 and 0 <= h < 24:
            val = int(self._grid[d][h])
            self.setToolTip(f"{self._DAYS[d]} {h:02d}:00 — {val:,} views")
        else:
            self.setToolTip('')


class _RatioBar(QWidget):
    """Stacked horizontal ratio bar matching .stats-ratio-bar."""

    def __init__(self, segments: list[tuple[str, int, str]]):
        super().__init__()
        self._segments = [(lbl, cnt, col) for lbl, cnt, col in segments if cnt > 0]
        self._total = sum(cnt for _, cnt, _ in self._segments)
        self.setMinimumHeight(28)
        self.setMaximumHeight(28)

    def paintEvent(self, event):
        painter = QPainter(self)
        painter.setRenderHint(QPainter.Antialiasing, True)
        if self._total <= 0 or self.width() <= 0:
            return
        clip = QPainterPath()
        clip.addRoundedRect(QRectF(0, 0, self.width(), self.height()), 4, 4)
        painter.setClipPath(clip)

        font = painter.font()
        font.setPointSize(9)
        font.setBold(True)
        painter.setFont(font)

        x = 0.0
        for idx, (label, count, color_hex) in enumerate(self._segments):
            if idx == len(self._segments) - 1:
                seg_w = max(0.0, self.width() - x)
            else:
                seg_w = max(4.0, self.width() * (count / self._total))
            painter.fillRect(QRectF(x, 0, seg_w, self.height()), QColor(color_hex))
            pct = round(100 * count / self._total)
            if pct >= 12 and seg_w >= 58:
                painter.setPen(QColor('#ffffff'))
                painter.drawText(QRectF(x, 0, seg_w, self.height()), Qt.AlignCenter, f'{label} {pct}%')
            x += seg_w


class AudienceSplitChart(QWidget):
    """Human / Bot / Fleet split bar chart with legend matching .stats-ratio-*."""

    def __init__(self, human: int, bots: int, fleet: int, unknown: int):
        super().__init__()
        box = QVBoxLayout(self)
        box.setContentsMargins(0, 0, 0, 0)
        box.setSpacing(6)

        segments = [
            ('Human', human, '#60a0e0'),
            ('Bots', bots, '#e08060'),
            ('Fleet', fleet, '#e0b860'),
            ('Other', unknown, '#666666'),
        ]
        total = sum(c for _, c, _ in segments)
        if total <= 0:
            empty = QLabel('No traffic recorded in this window.')
            empty.setStyleSheet('color: #7d7d7d; font-size: 12px; font-style: italic;')
            box.addWidget(empty)
            return

        box.addWidget(_RatioBar(segments))

        legend = QHBoxLayout()
        legend.setSpacing(16)
        for label, count, color_hex in segments:
            if count <= 0:
                continue
            item = QLabel(f'<span style="color:{color_hex};">&#9679;</span> {label} ({count:,})')
            item.setStyleSheet(f'color: {TEXT_SECONDARY}; font-size: 11px;')
            legend.addWidget(item)
        legend.addStretch(1)
        box.addLayout(legend)


# ===== SNAPSMACK EOF =====
