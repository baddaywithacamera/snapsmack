"""
Smack Up Your Backup — SS-1152 two-hub discovery deduplication tests.

Verifies that distinct sites sharing a name across hubs are both saved with
unique profile names, separate backup directories, and preserved hub
provenance, while duplicate normalized site URLs are skipped and reported.

# SNAPSMACK_EOF_HEADER
#     # ===== SNAPSMACK EOF =====
# Last non-empty line of this file MUST match the line above.
"""

from __future__ import annotations

import os
import sys
import tempfile
import unittest
from pathlib import Path

APP_DIR = Path(__file__).resolve().parents[1]
if str(APP_DIR) not in sys.path:
    sys.path.insert(0, str(APP_DIR))

import hub_discovery
import profile_manager


class SS1152DiscoveryDedupeTests(unittest.TestCase):
    def setUp(self):
        self._tmp = tempfile.TemporaryDirectory()
        self._orig_profiles_dir = profile_manager.PROFILES_DIR
        profile_manager.PROFILES_DIR = os.path.join(self._tmp.name, "profiles")
        os.makedirs(profile_manager.PROFILES_DIR, exist_ok=True)
        self._backup_root = os.path.join(self._tmp.name, "backups")

    def tearDown(self):
        profile_manager.PROFILES_DIR = self._orig_profiles_dir
        self._tmp.cleanup()

    def test_two_hubs_same_named_spokes_both_saved_with_unique_names_and_dirs(self):
        hub1 = {"site_url": "https://hub1.example", "site_name": "Hub One", "cloud_config": {}}
        spokes1 = [{"site_url": "https://alpha.example", "site_name": "Snapshots", "api_key_backup": "key_alpha"}]
        profiles1 = hub_discovery.build_profiles_from_spokes(
            hub1, spokes1, {}, default_backup_dir=self._backup_root, hub_api_key="hub1_key",
        )
        res1 = hub_discovery.save_discovered_profiles(profiles1, profile_manager, self._backup_root)
        self.assertEqual(res1["created"], 2)
        self.assertEqual(res1["skipped"], 0)

        hub2 = {"site_url": "https://hub2.example", "site_name": "Hub Two", "cloud_config": {}}
        spokes2 = [{"site_url": "https://beta.example", "site_name": "Snapshots", "api_key_backup": "key_beta"}]
        profiles2 = hub_discovery.build_profiles_from_spokes(
            hub2, spokes2, {}, default_backup_dir=self._backup_root, hub_api_key="hub2_key",
        )
        res2 = hub_discovery.save_discovered_profiles(profiles2, profile_manager, self._backup_root)
        self.assertEqual(res2["created"], 2)
        self.assertEqual(res2["skipped"], 0)

        saved = {n: profile_manager.load_profile(n) for n in profile_manager.list_profiles()}
        self.assertEqual(len(saved), 4)
        self.assertIn("Snapshots", saved)
        self.assertIn("Snapshots (beta.example)", saved)

        alpha = saved["Snapshots"]
        beta = saved["Snapshots (beta.example)"]
        self.assertEqual(alpha["site_url"], "https://alpha.example")
        self.assertEqual(beta["site_url"], "https://beta.example")
        self.assertEqual(alpha["api_key"], "key_alpha")
        self.assertEqual(beta["api_key"], "key_beta")
        self.assertEqual(alpha["discovered_from_hub"], "https://hub1.example")
        self.assertEqual(beta["discovered_from_hub"], "https://hub2.example")
        self.assertNotEqual(
            os.path.normcase(os.path.abspath(alpha["backup_dir"])),
            os.path.normcase(os.path.abspath(beta["backup_dir"])),
        )

    def test_repeat_discovery_skips_normalized_duplicate_url_and_reports_it(self):
        hub1 = {"site_url": "https://hub1.example", "site_name": "Hub One", "cloud_config": {}}
        spokes1 = [{"site_url": "https://alpha.example/", "site_name": "Snapshots", "api_key_backup": "key_alpha"}]
        profiles1 = hub_discovery.build_profiles_from_spokes(
            hub1, spokes1, {}, default_backup_dir=self._backup_root, hub_api_key="hub1_key",
        )
        hub_discovery.save_discovered_profiles(profiles1, profile_manager, self._backup_root)

        # Re-run with uppercase/no-trailing-slash URL
        hub1_again = {"site_url": "HTTPS://HUB1.EXAMPLE/", "site_name": "Hub One", "cloud_config": {}}
        spokes1_again = [{"site_url": "HTTPS://ALPHA.EXAMPLE", "site_name": "Snapshots", "api_key_backup": "new_key"}]
        profiles2 = hub_discovery.build_profiles_from_spokes(
            hub1_again, spokes1_again, {}, default_backup_dir=self._backup_root, hub_api_key="new_hub_key",
        )
        res2 = hub_discovery.save_discovered_profiles(profiles2, profile_manager, self._backup_root)
        self.assertEqual(res2["created"], 0)
        self.assertEqual(res2["skipped"], 2)
        self.assertEqual(len(res2["skipped_items"]), 2)
        # Existing profile key is preserved, not overwritten
        self.assertEqual(profile_manager.load_profile("Snapshots")["api_key"], "key_alpha")


if __name__ == "__main__":
    unittest.main()

# ===== SNAPSMACK EOF =====
