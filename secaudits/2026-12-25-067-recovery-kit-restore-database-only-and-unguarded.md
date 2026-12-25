<!--
  SNAPSMACK_EOF_HEADER
  Last non-empty line of this file MUST be the canonical EOF marker for this
  file type: an HTML comment containing five equals, a space, the literal
  string SNAPSMACK EOF, a space, and five equals.
-->

# SECAUDIT 067 - The CMS "one-click recovery" restored only the database, with no guard and no test

| Field | Value |
|---|---|
| Audit ID | 2026-12-25-067 |
| Audit date | Findings 2026-11-15 (Muse). This record written 2026-12-25 from the code on `dev` at `7c77ffa69`. |
| Severity | HIGH. Muse rated two of the twelve findings CRITICAL: a failed restore could leave a site with no way back, and the restore brought back the database only. |
| Component | Admin, Backup & Recovery, Recovery Kit import (`smack-backup.php`, `core/recovery-engine.php`, `core/export-engine.php`) |
| Read point | Muse's read-only audit at `1ed819f2`, 2026-11-15. Ticket SS-1368, which reserved this number. |
| Method | Muse read the code. For this record, each of Muse's twelve findings was checked again against today's code, the git history, the tickets and the regression tests named below, which were run on 2026-12-25. |
| Status | PARTLY FIXED. Six findings are fixed in shipped code. Six are open or only partly fixed. Two of those six were recorded as fixed when they were not (section 4). |
| Reporter | Muse, commissioned by Sean on 2026-11-15 |

## 1. What was wrong

SnapSmack's admin has a Backup & Recovery page. It can export a "Recovery Kit" and import one back. The page presented this as one-click recovery. Sean asked Muse to audit it on 15 November 2026 because he did not trust it. Muse's verdict was that there was no one-click recovery.

Muse found twelve faults. In plain terms:

1. The import overwrote the database one statement at a time, with no copy taken first. A wrong, damaged or interrupted kit could leave a half-old, half-new database and no way back.
2. A kit carries the database only. Photographs, media, branding and skins are listed in the kit, not included in it.
3. The page said "RECOVERY KIT IMPORTED SUCCESSFULLY" even when every photograph was missing or failed its checksum.
4. Nothing checked that the kit matched the site: not the version, the kind of site, or which site it came from. A function written to do this check had no caller.
5. Federation keys came back as a placeholder word instead of a key, which stopped the site making new ones, so federation broke without saying so.
6. Nothing brought the database structure up to the running build after an import.
7. The only thing standing between an owner and an overwrite of their whole site was a browser "are you sure" box. A backup key could also start an import.
8. There was no test that exports a kit and restores it.
9. A kit carries account credential material. (Detail stays out of this record until the fix ships; SS-1433.)
10. The admin import skipped the steps the installer's own recovery uses to restore photographs, media, thumbnails and branding.
11. A restored copy on a new host keeps the original site's identity.
12. The export had no check that the request came from the admin's own page (CSRF).

We built and shipped this page, and the admin called it recovery, without a test that a site could actually be recovered with it. Muse's audit is the first record of anyone checking.

## 2. Who was affected

Every SnapSmack site owner who might use Backup & Recovery to restore a kit. We did not find any record of an owner losing data through it, and we did not check each site's logs: NOT CHECKED.

## 3. What is fixed

Each line names the test that proves it. All of these tests passed on 2026-12-25 against `dev` at `7c77ffa69`. The build is the first release tag that contains the fix.

- **1, no copy first.** The import now writes a full copy of the database before any statement runs, and refuses to start if the copy cannot be written. There is still no automatic rollback; the code explains why (the kit's own statements end any database transaction), and the owner restores the copy by hand if needed. SS-1425, commit `833ee3f93`, 0.7.1000D. Test: `pre-restore-snapshot-fails-closed-regression`.
- **4, no compatibility check.** The kit is checked against the site before anything is overwritten. A kit from a newer build or a different kind of site is refused with the reason. A kit from a different installation is allowed, with a warning, because that is what rebuilding after a failure looks like. SS-1428 and SS-1429, commit `967f8ccf2` and follow-ups, 0.7.1000D. Test: `kit-preflight-guards-regression`.
- **5, federation keys restored as a placeholder.** After the database is imported, the import now replaces the placeholder with an empty value, in the site settings and in the fleet key columns, so the site sees a missing key rather than a fake one. The export writes an empty value for fleet keys; site settings still carry the placeholder in the kit and are cleared on import. SS-1417, commit `da6a77fef`, 0.7.999D. Tests: `recovery-kit-placeholder-credential-regression`, `recovery-kit-redacts-every-node-key-regression`. I did not run a restore and then watch the site make new federation keys: NOT CHECKED.
- **6, no structure update.** The import now runs the same schema update the updater runs. SS-1429, 0.7.1000D. Test: `kit-preflight-guards-regression`.
- **7, only a browser box.** The import now needs the owner's password, their two-factor code and the site's own address typed out, all checked on the server before anything is overwritten. A refusal says "NOTHING WAS RESTORED — THIS SITE IS UNCHANGED". SS-1430, commits `1bbb95bb8` and `b0bcbe021`, 0.7.1000D. A backup key can no longer export a kit or import one: SS-1414 (merged with SS-1366), commit `4662e9e8f`, first tagged in 0.7.999D (the ticket's own status line says 0.7.1040D; the git tag says 0.7.999D). Tests: `restore-requires-step-up-and-typed-target-regression`, `backup-key-cannot-export-or-restore-regression`.
- **12, export without a CSRF check.** Covered by `backup-key-cannot-export-or-restore-regression`. That test says in its own header that it reads the source; nobody has sent a forged request to a running site.

Separately from Muse's list, a kit can no longer write files outside the site (SECAUDIT 047 follow-up, commits `726714daa` and `5136a81c0`), and photographs in a kit pass the same content check as an upload before they are copied (SS-1806, commit `779709ead`, 0.7.1016D).

## 4. What is still open, including one we said was fixed

- **3, false success. Open, and recorded as fixed.** Today the page shows "RECOVERY KIT IMPORTED SUCCESSFULLY" whenever the import produced no errors. Missing photographs, photographs that are not in the kit, and checksum failures are counted but are not errors, so the success message still appears with them. The fix was written on 19 November on branch `claude/ss1426-ss1431-restore-media` (commits `40ee2896f` and `97c382494`). It was never merged to `dev`; those commits survive only under the git tag `archive/claude/ss1433-kit-account-credentials`. On the same day Claude Code, an AI agent of ours, wrote the CHANGELOG entry under 0.7.1002D that says a restore that left files behind "no longer claims success". Its commit message says those tickets were "merged today". They were not. On 27 November it added a note to SS-1368 saying finding 3 was "closed under SS-1427", and on 4 December it marked SS-1427 resolved. The record does not show why the branch was not merged. So for 36 days, from 19 November to today, the CHANGELOG has told owners this was fixed, and for 21 days the ticket has said so too. It is not fixed. SS-1427.
- **10, the admin import skips the installer's photograph, media, thumbnail and branding steps. Open.** The same CHANGELOG entry says the admin restore "now runs the same five steps the installer's recovery has always run". It does not. Today only the installer calls those steps; the admin import does not. That code is on the same unmerged branch (commit `166a1877a`). SS-1431 (still open in the ticket store, which is correct).
- **2, a kit carries the database only. Open.** The export code says so itself: media files are listed, not included. Getting photographs back still needs the owner's own copy of them. No separate ticket; SS-1368 stays open for it.
- **9, account sign-in material in kits. Open.** A Recovery Kit still contains account credential material. Until this is fixed, treat a kit file as you would a password. A fix was started on 19 November (commit `eb1203cd9`) and was not merged. SS-1433.
- **11, a restored copy keeps the original's identity. Open.** SS-1363.
- **8, no export-and-restore test. Partly fixed.** Each guard now has its own test (section 6). None of them exports a kit from one test site and restores it onto another, so the whole journey still is not tested. No separate ticket; SS-1368 stays open for it.

SS-1368 itself is still open, in state "triaged".

## 5. What owners should do

- Keep every Recovery Kit file private.
- A Recovery Kit does not bring your photographs back. Keep your own copy of them.
- If you import a kit, read the counts under the result: "Missing files", "Not bundled" and "Checksum failures". A success message above them does not mean every file came back (SS-1427).
- If an import goes wrong, the copy of your database taken just before it is your way back. The import tells you where it is.

## 6. Evidence

- Ticket SS-1368: Muse's twelve findings, and the 27 November note that marks seven of them closed.
- `core/recovery-engine.php` `importRecoveryKit()`: the compatibility check, the copy taken first, the schema update, and no call to the installer's photograph, media or branding steps.
- `smack-backup.php`: success is decided by `empty($import_result['errors'])` alone.
- `core/export-engine.php`: only `database.sql` is bundled.
- `git branch -a --contains 166a1877a` returns nothing; `git for-each-ref --contains 166a1877a` returns only `refs/tags/archive/claude/ss1433-kit-account-credentials`. The same holds for `40ee2896f`, `97c382494` and `eb1203cd9`.
- `git log -S'$this->restoreImages' HEAD -- core/recovery-engine.php` returns nothing on `dev`.
- CHANGELOG.md, 0.7.1002D and 0.7.1000D entries; commit `f73834065`.
- Tests run on 2026-12-25, all passed: `pre-restore-snapshot-fails-closed-regression`, `kit-preflight-guards-regression`, `restore-requires-step-up-and-typed-target-regression`, `backup-key-cannot-export-or-restore-regression`, `recovery-kit-placeholder-credential-regression`, `recovery-kit-redacts-every-node-key-regression`, `kit-manifest-cannot-escape-the-site-regression`, `recovery-restore-paths-cannot-escape-regression`, `image-admit-before-store-regression`.

## 7. Authorship and review

Muse found the twelve faults. Claude Code built the fixes for 1, 4, 5, 6 and 7 and the backup-key fix (the commits carry its co-author line). Codex opened the backup-key ticket SS-1414 and marked SS-1368 a security ticket on 17 November. The ticket said this number would be used "once Codex second-reviews"; I found no record of that second review in git or the ticket store. Claude Code wrote this record on 25 December 2026 and checked each finding against the code itself rather than against the tickets.

## 8. Limits (NOT CHECKED)

- No restore was run on a live site or a test site for this record. Every result above comes from reading the code and running the tests.
- I did not search the Brain Trust room.
- I did not check whether any owner has imported a kit since 15 November, or what happened when they did.
- I did not check that a restored site makes new federation keys.
- The CSRF fix for the export (12) has been checked only by reading the source.
- The 0.7.1002D CHANGELOG entry that says SS-1427 and SS-1431 are fixed stays visible as it was published. A correction dated 25 December 2026, under 0.7.1053D, retracts it: "We published that claim in the 0.7.1002D changelog. It was not true."

<!-- ===== SNAPSMACK EOF ===== -->
