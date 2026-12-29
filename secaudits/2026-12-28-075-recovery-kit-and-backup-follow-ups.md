<!--
  SNAPSMACK_EOF_HEADER
  Last non-empty line of this file MUST be the canonical EOF marker for this
  file type: an HTML comment containing five equals, a space, the literal
  string SNAPSMACK EOF, a space, and five equals.
-->

# SECAUDIT 075 - Recovery Kit and backup: four fixes since SECAUDIT 067

| Field | Value |
|---|---|
| Audit ID | 2026-12-28-075 |
| Audit date | 2026-12-28, from the code on `dev` at `8a81091b0` |
| Follows | SECAUDIT 067 (25 December 2026), which named open items in the Recovery Kit |
| Component | Admin Backup & Recovery (`core/recovery-engine.php`, `smack-help.php`) and the SMACK UP YOUR BACKUP desktop tool |
| Tickets | SS-2056, SS-1426 with SS-1427 and SS-1431, SS-1306, SS-1948 |
| Method | Each fix was checked against the code on `dev`, the release it shipped in, and the tests named below, which were run on 2026-12-28 against `dev` at `8a81091b0`. |
| Status | FIXED AND SHIPPED for the four items below. Two of SECAUDIT 067's items stay open (section 4). |
| Author | Claude Code, an AI agent, at the project manager's request |

## 1. What was wrong, and what is fixed

**The import log could carry markup from a kit (SS-2056).** While a Recovery Kit or a backup was being restored, the progress messages on the admin page and the installer page were printed as raw HTML. Those messages include names read from the kit, such as file and table names. So a crafted kit could put its own markup into the owner's page during an import. Muse found it on reviewing related work. The messages are now printed as plain text. Fixed on 25 December (commit `11d6d8e3a`) and shipped in SnapSmack 0.7.1053, the stable release of 25 December. Test: `pre-restore-snapshot-fails-closed-regression`, which checks that a kit's name stays text in both the refusal and the completed message.

**A restore said it succeeded with photographs missing, and did not bring photographs back (SS-1426, SS-1427, SS-1431).** These are two of the open items SECAUDIT 067 named (its items 3 and 10), including the one we had wrongly recorded as fixed. The import on Backup & Recovery now runs the same photograph, thumbnail, media and branding steps as the installer. It checks every file the kit lists against the disk, and it says it succeeded only when nothing is missing. Fixed on 25 December (commits `bb7f7b1e5` and `07aa86930`) and shipped in SnapSmack 0.7.1055D, the development release of 28 December. Tests: `kit-import-photographs-round-trip-mariadb-regression` (38 checks, a kit exported by a real site and imported into a fresh one on a real MariaDB server), `partial-restore-is-not-success-regression`, `kit-import-restores-media-regression`.

**The Help page called the kit encrypted (SS-1306).** The Help page said the Recovery Kit was "a single encrypted ZIP file". It is a plain `.tar.gz` archive and is not encrypted. The Help text was corrected on 14 December (commit `2c45c49d9`) and shipped in 0.7.1053. It now describes a `.tar.gz` archive and makes no encryption claim.

**The backup tool's site discovery could overwrite another site's settings and kept sign-in details in addresses (SS-1948).** When SMACK UP YOUR BACKUP discovered the sites in a fleet, two sites whose backup folders resolved to the same place could overwrite each other's saved settings. Site and hub addresses were stored with any sign-in details they carried. An interrupted discovery could not tell which sites it had already saved. Discovery now never overwrites another site's settings, strips sign-in details from stored addresses, and records which sites were saved so a retry saves only the rest. Fixed on 25 December (commit `3c0563212`) in SMACK UP YOUR BACKUP 0.7.61, the build installed on the owner's computer on 26 December. Tests: the tool's own `test_discovery_profile_files` and `test_hub_discovery`, 45 passed on 2026-12-28.

## 2. Who was affected

- SS-2056: owners who imported a Recovery Kit or used the installer's recovery, if the kit had been tampered with. We found no record of a tampered kit being used. We did not check sites' logs: NOT CHECKED.
- SS-1426, SS-1427, SS-1431: every owner who imported a Recovery Kit. SECAUDIT 067 already told owners to read the counts under the result.
- SS-1306: owners who read the Help page and relied on the kit being encrypted.
- SS-1948: users of SMACK UP YOUR BACKUP who discovered more than one site.

## 3. What owners should do

- Update to SnapSmack 0.7.1053 or later for the import log fix and the corrected Help text, and to 0.7.1055D or later for the photograph restore.
- A Recovery Kit is not encrypted. Keep every kit file private.

## 4. Still open from SECAUDIT 067

- **A kit still contains account sign-in material (067 item 9, SS-1433).** Detail stays out of this record until the fix ships. Treat a kit file as you would a password.
- **A restored copy on a new host keeps the original site's identity (067 item 11, SS-1363).**

## 5. Limits of this record

The four fixes were checked by tests on test installs and by reading the code. None was watched on a live site after installing the release, and how many sites have installed 0.7.1053 or 0.7.1055D was not checked.

<!-- ===== SNAPSMACK EOF ===== -->
