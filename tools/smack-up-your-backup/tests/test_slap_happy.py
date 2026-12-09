"""SLAP HAPPY discovery, selection, and incremental-package regressions."""

# SNAPSMACK_EOF_HEADER

import json
import os
import sys
import tempfile
import unittest
import zipfile

HERE = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
if HERE not in sys.path:
    sys.path.insert(0, HERE)

import slap_happy


class SlapHappyTests(unittest.TestCase):
    def setUp(self):
        self.tmp = tempfile.TemporaryDirectory()
        self.home = self.tmp.name
        self.config = os.path.join(self.home, "config_files", "snap-slapper")
        self.catalog = os.path.join(self.home, "shared_library")
        self.photos = os.path.join(self.home, "my photos")
        self.output = os.path.join(self.home, "backup-output")
        self.saved = os.path.join(self.home, "finished work")
        for path in (self.config, self.catalog, self.photos, self.saved):
            os.makedirs(path)
        with open(os.path.join(self.config, "settings.json"), "w", encoding="utf-8") as f:
            f.write('{"theme":"mean"}')
        with open(os.path.join(self.catalog, "index.json"), "w", encoding="utf-8") as f:
            f.write('{"photos":1}')
        with open(os.path.join(self.photos, "one.jpg"), "wb") as f:
            f.write(b"photo-one")
        with open(os.path.join(self.photos, "edit.slapper"), "w", encoding="utf-8") as f:
            f.write('{"format":1}')
        with open(os.path.join(self.saved, "finished.jpg"), "wb") as f:
            f.write(b"finished")
        with open(os.path.join(self.photos, "look.slaprecipe"), "w", encoding="utf-8") as f:
            f.write('{"recipe":1}')
        with open(os.path.join(self.saved, "finished.slaprecipe"), "w", encoding="utf-8") as f:
            f.write('{"recipe":2}')
        with open(os.path.join(self.saved, "finished.slapper"), "wb") as f:
            f.write(b"PK-pretend-project-with-embedded-original")
        with open(os.path.join(self.config, "backup_contract.json"), "w", encoding="utf-8") as f:
            json.dump({"format": 1, "settings_dir": self.config,
                       "catalog_dir": self.catalog, "image_roots": [self.photos],
                       "saved_roots": [self.saved]}, f)

    def tearDown(self):
        self.tmp.cleanup()

    def test_contract_declares_settings_catalog_and_images(self):
        contract = slap_happy.discover_contract(self.home)
        self.assertEqual(contract["config_dir"], self.config)
        self.assertEqual(contract["catalog_dir"], self.catalog)
        self.assertEqual(contract["image_roots"], [self.photos])
        self.assertEqual(contract["saved_roots"], [self.saved])

    def test_legacy_bare_folder_list_is_discovered(self):
        os.remove(os.path.join(self.config, "backup_contract.json"))
        with open(os.path.join(self.config, "library_folders.json"), "w", encoding="utf-8") as f:
            json.dump([self.photos], f)
        self.assertEqual(slap_happy.discover_contract(self.home)["image_roots"], [self.photos])

    def test_recipes_only_never_photos_or_slapper_projects(self):
        """Sean, 7 Dec 2026 (room 14521/14522/14538): never originals. A .slapper
        embeds the original photo (room 14537), so it is out like any photo."""
        contract = slap_happy.discover_contract(self.home)
        recipes = slap_happy.selected_files(contract, ["recipes"])
        self.assertEqual(sorted(os.path.basename(x["source"]) for x in recipes),
                         ["finished.slaprecipe", "look.slaprecipe"])
        everything = slap_happy.selected_files(contract, slap_happy.COMPONENTS)
        names = [os.path.basename(x["source"]) for x in everything]
        for never in ("one.jpg", "finished.jpg", "edit.slapper", "finished.slapper"):
            self.assertNotIn(never, names)

    def test_photos_component_no_longer_exists(self):
        self.assertNotIn("photos", slap_happy.COMPONENTS)
        self.assertNotIn("projects", slap_happy.COMPONENTS)
        self.assertEqual(slap_happy.RECIPE_EXTENSIONS, {".slaprecipe"})

    def test_saved_old_component_names_are_mapped_not_obeyed(self):
        # A choice saved before the change still says photos/projects.
        self.assertEqual(slap_happy.normalise_components(["photos", "projects", "catalog"]),
                         ("catalog", "recipes"))
        contract = slap_happy.discover_contract(self.home)
        self.assertEqual(slap_happy.selected_files(contract, ["photos"]), [])
        with self.assertRaises(ValueError):
            slap_happy.create_backup(self.home, self.output, "full", ["photos"])

    def test_full_package_has_no_photo_payload(self):
        result = slap_happy.create_backup(self.home, self.output, "full", slap_happy.COMPONENTS)
        with zipfile.ZipFile(result["path"]) as package:
            names = package.namelist()
        self.assertIn("settings/settings.json", names)
        self.assertIn("catalog/index.json", names)
        self.assertTrue(any(n.endswith("look.slaprecipe") for n in names))
        for name in names:
            self.assertFalse(name.lower().endswith((".jpg", ".slapper")), name)

    def test_catalogue_keeps_databases_and_app_data_never_photos(self):
        """PM 14553 on room 14551: SNAP SLAPPER's catalogue folder is all of
        shared_library, which on Sean's machine holds ~26,000 photos beside the
        catalogue. Keep the database and app data, like a Lightroom catalogue;
        never the pixels, anywhere in the tree."""
        keep = {
            "site.example/db/catalog.sqlite": b"SQLite format 3",
            "site.example/index.json": b"{}",
            "profiles/site.example.json": b"{}",
            "prompts/gemini_prompts.json": b"{}",
            "auth/vault.meta": b"meta",
            "notes.txt": b"notes",
        }
        never = {
            "site.example/photos/one.jpg": b"jpg", "site.example/two.JPEG": b"jpg",
            "image workflow/site/three.png": b"png", "assets/logo.webp": b"webp",
            "snap_slapper/edits/edit.tif": b"tif", "snap_slapper/generative/fill.png": b"png",
            "raw/frame.CR3": b"raw", "raw/frame.nef": b"raw", "raw/frame.dng": b"raw",
            "raw/frame.arw": b"raw", "raw/frame.raf": b"raw", "layers/comp.psd": b"psd",
            "clips/walk.mp4": b"mp4", "clips/walk.MOV": b"mov",
            "snap_slapper/recovery/auto.slapper-recovery": b"PK",
            "projects/look.slapper": b"PK",
        }
        for relative, payload in {**keep, **never}.items():
            path = os.path.join(self.catalog, *relative.split("/"))
            os.makedirs(os.path.dirname(path), exist_ok=True)
            with open(path, "wb") as f:
                f.write(payload)
        contract = slap_happy.discover_contract(self.home)
        got = {x["archive"] for x in slap_happy.selected_files(contract, ["catalog"])}
        for relative in keep:
            self.assertIn("catalog/" + relative, got)
        for relative in never:
            self.assertNotIn("catalog/" + relative, got)
            self.assertTrue(slap_happy.is_never_backed_up(relative), relative)
        result = slap_happy.create_backup(self.home, self.output, "full", ["catalog"])
        with zipfile.ZipFile(result["path"]) as package:
            names = package.namelist()
        for name in names:
            self.assertFalse(slap_happy.is_never_backed_up(name), name)

    def test_estimate_counts_what_a_run_would_hold(self):
        contract = slap_happy.discover_contract(self.home)
        found = slap_happy.estimate(contract, ["settings", "catalog", "recipes"])
        expected = slap_happy.selected_files(contract, ["settings", "catalog", "recipes"])
        self.assertEqual(found["files"], len(expected))
        self.assertEqual(found["bytes"], sum(os.path.getsize(x["source"]) for x in expected))
        self.assertEqual(slap_happy.human_size(512), "512 bytes")
        self.assertEqual(slap_happy.human_size(23 * 1024 ** 3), "23.0 GB")

    def test_incremental_contains_only_changes_and_records_deletions(self):
        state = os.path.join(self.home, "suyb-state.json")
        first = slap_happy.create_backup(self.home, self.output, "incremental", ["recipes"],
                                         state_path=state, destination_key="drive-a")
        self.assertEqual(first["changed"], 2)
        second = slap_happy.create_backup(self.home, self.output, "incremental", ["recipes"],
                                          state_path=state, destination_key="drive-a")
        self.assertEqual(second["changed"], 0)
        with zipfile.ZipFile(second["path"]) as package:
            self.assertEqual(package.namelist(), ["SLAP-HAPPY-MANIFEST.json"])
        os.remove(os.path.join(self.photos, "look.slaprecipe"))
        third = slap_happy.create_backup(self.home, self.output, "incremental", ["recipes"],
                                         state_path=state, destination_key="drive-a")
        self.assertEqual(third["deleted"], 1)

    def test_destinations_keep_independent_incremental_baselines(self):
        state = os.path.join(self.home, "suyb-state.json")
        slap_happy.create_backup(self.home, self.output, "incremental", ["recipes"],
                                 state_path=state, destination_key="drive-a")
        other = slap_happy.create_backup(self.home, self.output, "incremental", ["recipes"],
                                         state_path=state, destination_key="drive-b")
        self.assertEqual(other["changed"], 2)

    def test_unverified_cloud_run_does_not_advance_state(self):
        state = os.path.join(self.home, "suyb-state.json")
        pending = slap_happy.create_backup(self.home, self.output, "incremental", ["recipes"],
                                           state_path=state, destination_key="cloud", commit=False)
        retry = slap_happy.create_backup(self.home, self.output, "incremental", ["recipes"],
                                         state_path=state, destination_key="cloud", commit=False)
        self.assertEqual(retry["changed"], 2)
        slap_happy.commit_backup_state(pending)
        done = slap_happy.create_backup(self.home, self.output, "incremental", ["recipes"],
                                        state_path=state, destination_key="cloud", commit=False)
        self.assertEqual(done["changed"], 0)

    def test_suyb_settings_are_included_without_credentials(self):
        suyb = os.path.join(self.home, "config_files", "suyb")
        profiles = os.path.join(suyb, "profiles")
        os.makedirs(profiles)
        with open(os.path.join(suyb, "config.ini"), "w", encoding="utf-8") as f:
            f.write("[window]\nwidth=1100\n")
        with open(os.path.join(profiles, "site.json"), "w", encoding="utf-8") as f:
            json.dump({"name": "My Site", "site_url": "https://example.test",
                       "password": "never-package-me", "api_key": "also-secret"}, f)
        result = slap_happy.create_backup(self.home, self.output, "full", ["suyb_settings"])
        with zipfile.ZipFile(result["path"]) as package:
            payload = package.read("suyb-settings/SUYB-SETTINGS.json").decode("utf-8")
        self.assertIn("My Site", payload)
        self.assertIn("width=1100", payload)
        self.assertNotIn("never-package-me", payload)
        self.assertNotIn("also-secret", payload)
        self.assertIn("[REDACTED]", payload)

# ===== SNAPSMACK EOF =====
