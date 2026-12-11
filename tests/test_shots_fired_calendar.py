"""SHOTS FIRED 0.1.4 month calendar: counts, colours, overflow, and the
window's day listing, run against the real widgets offscreen. SNAPSMACK_EOF_HEADER."""
import datetime
import os
from pathlib import Path
import sys
import unittest

os.environ.setdefault("QT_QPA_PLATFORM", "offscreen")
ROOT = Path(__file__).resolve().parents[1]
sys.path[:0] = [str(ROOT / "tools/shots-fired"), str(ROOT / "tools/_shared")]

from PySide6.QtCore import QRectF  # noqa: E402
from PySide6.QtGui import QImage, QPainter  # noqa: E402
from PySide6.QtWidgets import QApplication  # noqa: E402

import calendar_view as cv  # noqa: E402
from fleet import Site  # noqa: E402
import qt_main  # noqa: E402
from schedule_client import ScheduledPost  # noqa: E402

APP = QApplication.instance() or QApplication([])


def post(i, url, name, when):
    return ScheduledPost(snap_id=i, title=f"post {i}", img_date=when, site_name=name, site_url=url)


class Calendar(unittest.TestCase):
    def test_counts_by_day_tallies_each_blog_per_day(self):
        d = datetime.datetime(2026, 12, 12, 9, 0)
        posts = [post(1, "https://a.test", "a", d), post(2, "https://a.test", "a", d.replace(hour=10)),
                 post(3, "https://b.test", "b", d), post(4, "https://b.test", "b", d + datetime.timedelta(days=1))]
        counts = cv.counts_by_day(posts, {"https://a.test": "a", "https://b.test": "b"})
        self.assertEqual(counts[d.date()], [("https://a.test", "a", 2), ("https://b.test", "b", 1)])
        self.assertEqual(counts[(d + datetime.timedelta(days=1)).date()], [("https://b.test", "b", 1)])

    def test_every_blog_gets_its_own_colour_and_keeps_it(self):
        urls = [f"https://site{i}.test" for i in range(28)]
        cv.assign_colours(urls)
        first = {u: cv.blog_colour(u).name() for u in urls}
        self.assertEqual(len(set(first.values())), 28, "28 blogs must get 28 different colours")
        cv.assign_colours(reversed(urls))
        self.assertEqual(first, {u: cv.blog_colour(u).name() for u in urls}, "order of loading must not matter")
        self.assertEqual(cv.blog_colour("https://SITE3.test/").name(), first["https://site3.test"])

    def test_overflow_keeps_the_hovered_blog_visible(self):
        grid = cv.MonthGrid()
        entries = [(f"https://s{i}.test", f"s{i}", 7 if i == 8 else 1) for i in range(9)]
        cv.assign_colours(u for u, _, _ in entries)
        drawn = []
        grid._paint_boxes = cv.MonthGrid._paint_boxes.__get__(grid)
        image = QImage(400, 200, QImage.Format.Format_ARGB32)
        painter = QPainter(image)
        original = painter.drawText

        def spy(*args):
            drawn.append(str(args[-1]))
            return original(*args)
        painter.drawText = spy
        grid.highlight = "https://s8.test"
        cell = QRectF(0, 0, 4 * (grid.BOX_W + grid.GAP) + 12, 70)  # room for one row of 4
        grid._paint_boxes(painter, cell, entries, painter.font())
        painter.end()
        self.assertIn("+6", drawn, "nine blogs in a four-box row show three boxes and +6")
        self.assertIn("7", drawn, "the hovered blog (count 7, last in the list) must be one of the boxes shown")
        self.assertEqual(len([t for t in drawn if t == "1"]), 2)
        self.assertEqual(entries[-1][0], "https://s8.test")  # input not reordered in place

    def test_window_lists_the_clicked_day_and_counts_sites(self):
        sites = [Site(name="found textures", url="https://ft.test", api_key="k"),
                 Site(name="curb appeal", url="https://ca.test", api_key="k"),
                 Site(name="unzucked", url="https://uz.test", api_key="k")]
        d = datetime.datetime(2027, 1, 5, 7, 30)
        posts = [post(1, "https://ft.test", "found textures", d),
                 post(2, "https://ca.test", "curb appeal", d.replace(hour=6)),
                 post(3, "https://ft.test", "found textures", d + datetime.timedelta(days=2))]
        w = qt_main.ShotsWindow("0.1.4", autoload=False)
        w.render((sites, posts, []))
        self.assertEqual((w.calendar.grid.year, w.calendar.grid.month), (2027, 1), "opens on the first scheduled month")
        self.assertIn("3 scheduled posts on 2 of 3 sites", w.status.text())
        self.assertEqual(w.blogs.count(), 3)
        self.assertTrue(w.blogs.item(2).text().startswith("unzucked"), "blogs with no posts go last")
        w.calendar.grid.day_clicked.emit(d.date())
        rows = [w.agenda.topLevelItem(i).text(0) for i in range(w.agenda.topLevelItemCount())]
        self.assertEqual(rows, ["06:30", "07:30"], "the day's posts, in site-time order")
        self.assertIn("2 scheduled posts", w.day_title.text())
        self.assertEqual(w.move_button.text(), "CHANGE PUBLISH DATE…")
        w.blogs.hovered.emit("https://ft.test")
        self.assertEqual(w.calendar.grid.highlight, "https://ft.test")


if __name__ == "__main__":
    unittest.main()

# ===== SNAPSMACK EOF =====
