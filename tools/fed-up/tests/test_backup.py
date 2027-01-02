"""FED UP function 1 + 2 against a fake fediverse: outbox crawl, REST route,
archive layout, incremental run, verify, mirror, restore parser."""
# SNAPSMACK_EOF_HEADER
# Last non-empty line must be the Python SNAPSMACK EOF marker.
import json
import os
import shutil
import sys
import tempfile
import unittest

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
for p in (ROOT, os.path.join(ROOT, "..", "_shared"), os.path.join(ROOT, "..", "unzucker"), os.path.dirname(os.path.abspath(__file__))):
    if p not in sys.path:
        sys.path.insert(0, p)

from _fakes import FakeSession, mastodon_like, pixelfed_like  # noqa: E402
from fed_up import archive as archive_mod  # noqa: E402
from fed_up import cloud  # noqa: E402
from fed_up import restore  # noqa: E402
from fed_up.fetch import Fetcher, FetchError  # noqa: E402


def fetcher(routes):
    return Fetcher(pause=0, session=FakeSession(routes))


class FetchTest(unittest.TestCase):
    def test_webfinger_and_profile(self):
        routes, actor = mastodon_like()
        f = fetcher(routes)
        self.assertEqual(f.webfinger("@leo@masto.test"), actor)
        p = f.profile("leo@masto.test")
        self.assertEqual(p.display_name, "Leo & co")
        self.assertEqual(p.software, "mastodon")
        self.assertEqual(p.fields[0]["name"], "Site")

    def test_bad_handle(self):
        with self.assertRaises(FetchError):
            fetcher({}).webfinger("nonsense")

    def test_outbox_crawl_pages_and_maps(self):
        routes, _ = mastodon_like(n_posts=25)
        f = fetcher(routes)
        posts = f.posts(f.profile("leo@masto.test"), fetch_replies=False)
        self.assertEqual(len(posts), 25)
        self.assertEqual(posts[0].likes, 25)
        self.assertEqual(posts[0].tags, ["film"])
        self.assertEqual(posts[0].attachments[0].width, 100)
        self.assertEqual(posts[0].visibility, "public")

    def test_incremental_stops_at_known(self):
        routes, _ = mastodon_like(n_posts=25)
        f = fetcher(routes)
        known = {f"https://masto.test/users/leo/statuses/{1000 + i}" for i in range(1, 21)}  # 20 oldest known
        posts = f.posts(f.profile("leo@masto.test"), known_ids=known, fetch_replies=False)
        self.assertEqual(len(posts), 5)
        # stopped early: page 3 (posts 5..1) never requested
        self.assertNotIn("https://masto.test/users/leo/outbox?page=3", f.s.calls)

    def test_graph_and_hidden_graph(self):
        routes, _ = mastodon_like()
        f = fetcher(routes); p = f.profile("leo@masto.test")
        g = f.graph(p.followers)
        self.assertEqual([x["acct"] for x in g.items], ["ann@a.test", "bob@b.test"])
        routes, _ = mastodon_like(hidden_graph=True)
        f = fetcher(routes); p = f.profile("leo@masto.test")
        self.assertIn("publishes no list", f.graph(p.followers).unavailable)
        self.assertIn("403", f.graph(p.following).unavailable)

    def test_pixelfed_rest_route_first(self):
        routes, _ = pixelfed_like()
        f = fetcher(routes)
        posts = f.posts(f.profile("sean@pix.test"))
        self.assertEqual([p.id.rsplit("/", 1)[-1] for p in posts], ["503", "502", "501"])   # boost skipped
        self.assertEqual(posts[0].likes, 4)
        self.assertEqual(posts[0].replies[0]["author"], "ann@a.test")
        self.assertEqual(posts[0].attachments[0].height, 20)


class ArchiveTest(unittest.TestCase):
    def setUp(self):
        self.tmp = tempfile.mkdtemp(prefix="fedup-test-")

    def tearDown(self):
        shutil.rmtree(self.tmp, ignore_errors=True)

    def test_full_then_incremental(self):
        routes, _ = mastodon_like(n_posts=12)
        arc = archive_mod.Archive(self.tmp, "leo@masto.test")
        s = arc.run(fetcher(routes), log=lambda m: None)
        self.assertFalse(s["incremental"]); self.assertEqual(s["new_posts"], 12)
        d = arc.dir
        self.assertTrue(os.path.isfile(os.path.join(d, "manifest.json")))
        self.assertTrue(os.path.isfile(os.path.join(d, "profile.json")))
        self.assertTrue(os.path.isfile(os.path.join(d, "graph", "followers.json")))
        self.assertTrue(os.path.isfile(os.path.join(d, "media", "profile-avatar.png")))
        m = arc.manifest()
        self.assertEqual(m["counts"]["posts"], 12); self.assertEqual(m["counts"]["followers"], 2)
        self.assertEqual(len(m["media"]), 13)   # 12 photos + avatar
        self.assertIn("Followers-only", s["could_not_fetch"][0])
        one = next(iter(m["posts"].values()))
        with open(os.path.join(d, one), encoding="utf-8") as fh:
            doc = json.load(fh)
        self.assertTrue(doc["media_files"][0].startswith("media/"))
        self.assertTrue(os.path.isfile(os.path.join(d, doc["media_files"][0])))
        # second run: nothing new, one more snapshot, media not re-fetched
        f2 = fetcher(routes)
        s2 = arc.run(f2, log=lambda m: None)
        self.assertTrue(s2["incremental"]); self.assertEqual(s2["new_posts"], 0)
        self.assertEqual(arc.manifest()["snapshot_count"], 2)
        self.assertFalse(any(u.endswith(".jpg") for u in f2.s.calls))
        self.assertEqual(len(arc.snapshots()), 2)
        # verify + tamper
        self.assertTrue(arc.verify()["ok"])
        with open(os.path.join(d, doc["media_files"][0]), "ab") as fh:
            fh.write(b"x")
        self.assertIn(doc["media_files"][0], arc.verify()["changed"])

    def test_media_failure_is_recorded_not_fatal(self):
        routes, _ = mastodon_like(n_posts=3)
        del routes["https://masto.test/media/2.jpg"]
        arc = archive_mod.Archive(self.tmp, "leo@masto.test")
        s = arc.run(fetcher(routes), log=lambda m: None)
        self.assertEqual(s["media_failures"], 1); self.assertEqual(s["new_posts"], 3)

    def test_mirror(self):
        routes, _ = mastodon_like(n_posts=2)
        arc = archive_mod.Archive(self.tmp, "leo@masto.test")
        arc.run(fetcher(routes), log=lambda m: None)
        dest = os.path.join(self.tmp, "mirror")
        n = arc.mirror_to_folder(dest)
        self.assertGreater(n, 4)
        self.assertEqual(arc.mirror_to_folder(dest), 0)
        self.assertTrue(os.path.isfile(os.path.join(dest, "leo@masto.test", "manifest.json")))

    def test_restore_parser(self):
        routes, _ = pixelfed_like()
        arc = archive_mod.Archive(self.tmp, "sean@pix.test")
        arc.run(fetcher(routes), log=lambda m: None)
        # make the fake JPEGs real enough? parse() only checks extension + existence.
        r = restore.parse(arc.dir)
        self.assertEqual(r.stats["posts"], 3)
        self.assertEqual(r.posts[0].hashtags, ["street"])
        self.assertIn("#street", r.posts[0].caption)
        self.assertLess(r.posts[0].ig_timestamp, r.posts[1].ig_timestamp)  # oldest first
        self.assertTrue(r.posts[0].images[0].endswith(".jpg"))
        self.assertEqual(restore.followers_to_tell(arc.dir), [])
        # followers list feeds the "tell them" list
        routes, _ = mastodon_like(n_posts=1)
        arc2 = archive_mod.Archive(self.tmp, "leo@masto.test")
        arc2.run(fetcher(routes), log=lambda m: None)
        self.assertEqual(restore.followers_to_tell(arc2.dir), ["@ann@a.test", "@bob@b.test"])

    def test_restore_skips_replies_and_no_image(self):
        routes, _ = mastodon_like(n_posts=2)
        page = routes["https://masto.test/users/leo/outbox?page=1"]
        page["orderedItems"][0]["object"]["inReplyTo"] = "https://x.test/note/1"
        page["orderedItems"][1]["object"]["attachment"] = []
        arc = archive_mod.Archive(self.tmp, "leo@masto.test")
        arc.run(fetcher(routes), log=lambda m: None)
        r = restore.parse(arc.dir)
        self.assertEqual(r.stats, {"posts": 0, "skipped_no_image": 1, "skipped_replies": 1, "skipped_private": 0})

    def test_post_key_stable_and_distinct(self):
        a = archive_mod.post_key("https://h/users/x/statuses/1")
        b = archive_mod.post_key("https://other/users/y/statuses/1")
        self.assertNotEqual(a, b)
        self.assertEqual(a, archive_mod.post_key("https://h/users/x/statuses/1"))
        self.assertTrue(a.startswith("1-"))


class NothingIsLostTest(unittest.TestCase):
    def setUp(self):
        self.tmp = tempfile.mkdtemp(prefix="fedup-test-")
        self.addCleanup(shutil.rmtree, self.tmp, True)

    def run_it(self, arc, routes, **kw):
        return arc.run(fetcher(routes), log=lambda m: None, **kw)

    def test_posts_past_a_failed_page_come_with_the_next_backup(self):
        routes, _ = pixelfed_like()
        base = "https://pix.test/api/pixelfed/v1/accounts/77/statuses?limit=20"
        rows = routes[base]
        older = [dict(rows[2], id=str(n), uri=f"https://pix.test/p/sean/{n}", media_attachments=[])
                 for n in range(330, 300, -1)]
        routes[base + "&max_id=400"] = 403
        arc = archive_mod.Archive(self.tmp, "sean@pix.test")
        first = self.run_it(arc, routes)
        self.assertEqual(first["total_posts"], 3)
        self.assertTrue(any("older posts" in x for x in first["could_not_fetch"]))
        newer = [dict(rows[0], id=str(n), uri=f"https://pix.test/p/sean/{n}", media_attachments=[], replies_count=0)
                 for n in range(620, 600, -1)]
        routes[base] = newer + rows
        self.run_it(arc, routes)                # twenty more are known now, and the page still fails
        routes[base + "&max_id=400"] = older
        routes[base + "&max_id=301"] = []
        last = self.run_it(arc, routes)
        self.assertEqual(last["total_posts"], 3 + 20 + 30)
        self.assertTrue(arc.manifest()["reached_end"])

    def test_a_run_that_stopped_at_its_limit_is_read_on_later(self):
        mastodon, _ = mastodon_like(n_posts=25)
        pixelfed, _ = pixelfed_like()
        base = "https://pix.test/api/pixelfed/v1/accounts/77/statuses?limit=20"
        row = pixelfed[base][1]
        rows = [dict(row, id=str(n), uri=f"https://pix.test/p/sean/{n}", media_attachments=[]) for n in range(525, 500, -1)]
        pixelfed.update({base: rows[:20], base + "&max_id=506": rows[20:], base + "&max_id=501": []})
        for handle, routes in (("leo@masto.test", mastodon), ("sean@pix.test", pixelfed)):
            with self.subTest(handle):
                arc = archive_mod.Archive(self.tmp, handle)
                first = self.run_it(arc, routes, max_posts=12)
                self.assertEqual(first["total_posts"], 12)
                self.assertFalse(arc.manifest()["reached_end"])
                self.assertTrue(any("its limit" in x for x in first["could_not_fetch"]))
                self.assertEqual(self.run_it(arc, routes)["total_posts"], 25)
                self.assertTrue(arc.manifest()["reached_end"])
                self.run_it(arc, routes)
                self.assertTrue(arc.manifest()["reached_end"])

    def test_a_limit_met_exactly_at_the_last_post_is_the_end(self):
        arc = archive_mod.Archive(self.tmp, "leo@masto.test")
        self.run_it(arc, mastodon_like(n_posts=12)[0], max_posts=12)
        self.assertTrue(arc.manifest()["reached_end"])

    def test_an_outbox_page_or_post_that_fails_is_read_on_later(self):
        routes, actor = mastodon_like(n_posts=25)
        page = routes.pop(actor + "/outbox?page=2")
        routes[actor + "/outbox?page=2"] = 503
        arc = archive_mod.Archive(self.tmp, "leo@masto.test")
        self.assertEqual(self.run_it(arc, routes)["total_posts"], 10)
        self.assertFalse(arc.manifest()["reached_end"])
        routes[actor + "/outbox?page=2"] = page
        # One post given only as an address, which the server will not hand over yet.
        note = page["orderedItems"][4]["object"]
        page["orderedItems"][4]["object"] = note["id"]
        routes[note["id"]] = 503
        self.assertEqual(self.run_it(arc, routes)["total_posts"], 24)
        self.assertFalse(arc.manifest()["reached_end"])
        routes[note["id"]] = note
        self.assertEqual(self.run_it(arc, routes)["total_posts"], 25)
        self.assertTrue(arc.manifest()["reached_end"])

    def test_a_photo_that_failed_is_fetched_next_time(self):
        routes, _ = mastodon_like(n_posts=3)
        photo = routes.pop("https://masto.test/media/2.jpg")
        arc = archive_mod.Archive(self.tmp, "leo@masto.test")
        self.assertEqual(self.run_it(arc, routes)["media_failures"], 1)
        self.assertEqual(self.run_it(arc, routes)["media_failures"], 1)
        routes["https://masto.test/media/2.jpg"] = photo
        self.assertEqual(self.run_it(arc, routes)["media_failures"], 0)
        self.assertEqual(len(arc.manifest()["media"]), 4)
        self.assertTrue(arc.verify()["ok"])

    def test_photos_left_out_at_first_can_be_added(self):
        routes, _ = mastodon_like(n_posts=3)
        arc = archive_mod.Archive(self.tmp, "leo@masto.test")
        self.run_it(arc, routes, want_media=False)
        self.run_it(arc, routes)
        self.assertEqual(len(arc.manifest()["media"]), 4)

    def test_a_list_the_server_now_hides_is_kept(self):
        arc = archive_mod.Archive(self.tmp, "leo@masto.test")
        self.run_it(arc, mastodon_like(n_posts=1)[0])
        said = self.run_it(arc, mastodon_like(n_posts=1, hidden_graph=True)[0])
        self.assertEqual(len(restore.followers_to_tell(arc.dir)), 2)
        self.assertTrue(any("saved list of 2 is kept" in x for x in said["could_not_fetch"]))
        self.assertTrue(arc.verify()["ok"])

    def test_a_new_profile_picture_replaces_the_old_one(self):
        routes, actor = mastodon_like(n_posts=1)
        arc = archive_mod.Archive(self.tmp, "leo@masto.test")
        self.run_it(arc, routes)
        routes[actor]["icon"]["url"] = "https://masto.test/media/new.png"
        picture = os.path.join(arc.dir, "media", "profile-avatar.png")
        self.run_it(arc, routes)                # not there yet: the old one stays
        self.assertTrue(arc.verify()["ok"])
        with open(os.path.join(arc.dir, "profile.json"), encoding="utf-8") as fh:
            self.assertEqual(json.load(fh)["avatar"], "media/profile-avatar.png")
        routes["https://masto.test/media/new.png"] = b"NEWAVATAR"
        self.run_it(arc, routes)
        with open(picture, "rb") as fh:
            self.assertEqual(fh.read(), b"NEWAVATAR")

    def test_the_mirror_gets_a_changed_file_of_the_same_size(self):
        arc = archive_mod.Archive(self.tmp, "leo@masto.test")
        self.run_it(arc, mastodon_like(n_posts=1)[0])
        dest = os.path.join(self.tmp, "mirror")
        arc.mirror_to_folder(dest)
        path = os.path.join(arc.dir, "profile.json")
        with open(path, "rb") as fh:
            body = fh.read()
        with open(path, "wb") as fh:
            fh.write(body.replace(b"photos", b"PHOTOS"))
        later = os.path.getmtime(path) + 60
        os.utime(path, (later, later))
        self.assertEqual(arc.mirror_to_folder(dest), 1)


class BucketTest(unittest.TestCase):
    """Each bucket gets every file, whatever another bucket already holds."""

    def setUp(self):
        self.dir = tempfile.mkdtemp()
        self.addCleanup(shutil.rmtree, self.dir)
        with open(os.path.join(self.dir, "post.json"), "w", encoding="utf-8") as fh:
            fh.write("{}")
        with open(os.path.join(self.dir, "manifest.json"), "w", encoding="utf-8") as fh:
            json.dump({"files": {"post.json": "abc"}}, fh)
        self.sent = sent = []
        self.held = held = {}

        class Client:
            def __init__(self, _key, _app, bucket, folder=""):
                self.bucket, self.folder = bucket, folder

            def list_files(self):
                if isinstance(held.get(self.bucket), Exception):
                    raise held[self.bucket]
                at = self.folder + "/"
                return [{"name": n[len(at):], "sha1": s} for n, s in held.get(self.bucket, {}).items()
                        if n.startswith(at) and "/" not in n[len(at):]]

            def upload_file(self, _path, rel):
                sent.append((self.bucket, rel))

        from types import SimpleNamespace
        from unittest import mock
        patch = mock.patch.object(cloud, "_b2_module", lambda: SimpleNamespace(B2Client=Client))
        patch.start()
        self.addCleanup(patch.stop)

    def push(self, bucket):
        self.sent.clear()
        cloud.push_b2(self.dir, "me", "key", "app", bucket)
        return sorted(rel for where, rel in self.sent if where == bucket)

    def test_a_new_bucket_gets_everything_and_the_old_one_is_remembered(self):
        both = ["manifest.json", "post.json"]
        self.assertEqual(self.push("first"), both)
        self.assertEqual(self.push("second"), both)
        self.assertEqual(self.push("first"), [])
        self.assertEqual(self.push("second"), [])

    def test_what_the_bucket_already_holds_is_not_sent_again(self):
        import hashlib
        os.makedirs(os.path.join(self.dir, "media"))
        for name, body in (("same.jpg", b"same"), ("other.jpg", b"new")):
            with open(os.path.join(self.dir, "media", name), "wb") as fh:
                fh.write(body)
        with open(os.path.join(self.dir, "manifest.json"), "w", encoding="utf-8") as fh:
            json.dump({"files": {"post.json": "abc"},
                       "media": {"media/same.jpg": {"sha256": "1"}, "media/other.jpg": {"sha256": "2"}}}, fh)
        sha1 = lambda b: hashlib.sha1(b).hexdigest()
        self.held["first"] = {"fed-up/me/post.json": sha1(b"{}"), "fed-up/me/media/same.jpg": sha1(b"same"),
                              "fed-up/me/media/other.jpg": sha1(b"old")}
        self.assertEqual(self.push("first"), ["manifest.json", "media/other.jpg"])
        self.assertEqual(self.push("first"), [])
        self.held["second"] = PermissionError("this key may not list files")
        self.assertEqual(len(self.push("second")), 4)

    def test_an_old_list_with_no_bucket_is_not_trusted(self):
        with open(os.path.join(self.dir, ".b2-ledger.json"), "w", encoding="utf-8") as fh:
            json.dump({"post.json": "abc"}, fh)
        self.assertEqual(self.push("first"), ["manifest.json", "post.json"])


if __name__ == "__main__":
    unittest.main()
# ===== SNAPSMACK EOF =====
