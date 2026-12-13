<!-- SNAPSMACK_EOF_HEADER: Last non-empty line must be the canonical SNAPSMACK EOF marker. -->

# OPAUDIT 050 · The FAQ's macOS line came back after it was corrected

**AI authorship:** Claude Code drafted this report. Codex prepared this edition.

**Verification status:** Correction documented in source. The intervening live publication dates are unchecked.

On December 11, Sean found this under Desktop Companion Apps in the snapsmack.ca FAQ: "The Linux builds have also been found to work on macOS, entirely by accident, but macOS remains unsupported." He said: "Linux builds working on mac crept in again."

## What the line was

The line was added on July 28, 2026 (`663348923`). It was stale after the web-wrapper Linux builds were dropped. It was not invented, but it no longer described anything that ships.

The repository does not record when the web-wrapper builds were dropped. Their source is still in `tools/linux`. The Qt desktop apps replaced the older windows tool by tool, between August 27 (SNAP HQ) and September 21 (FLKR FCKR).

## When it was corrected

On November 12, 2026, commit `1846185c6` changed the line to: "Windows 10 and up, plus native Linux builds for recent distributions. macOS is not supported."

## How it came back

That correction was made on a working branch, `codex/snapsmack-ca-closed-beta`. The branch was archived on November 18 without being merged into `dev`. So `dev`, and the copies of the site built from it, never had the correction.

Every later change to the FAQ started from a copy that still had the old line. That includes the one-page FAQ (November 15), the "free" wording and title edits (November 17), the em-dash pass (November 23), the reconcile with Sean's local copy (December 7) and the AI FAQ update (December 10). Each of those, when published, carried the old line.

Whether the November 12 correction was ever live, and which later publish replaced it, is not recorded in the repository. The server's publish history was not checked.

The same unmerged branch also held three other site changes, and a news-page correction to SNAP SLAPPER's layered export formats. The live news page still names "layered TIFF". Those are listed for a decision, not restored here.

## The fix

The FAQ answer is restored to the November 12 wording. The only change is the product name, which is now spelled SNAPSMACK across the site.

## What now prevents it

`tests/site-never-claims-macos-desktop-support-regression.php` reads every public page source of snapsmack.ca. It fails if any page says the desktop tools or their Linux builds work or run on macOS, calls macOS compatibility accidental, or claims macOS compatibility. It also fails if the Desktop Companion Apps answer stops saying "macOS is not supported". It fails on the old line, and on four reworded versions of it.

A test only protects the copy it runs against. A branch that is archived instead of merged takes its corrections with it. Site corrections have to land on `dev`, and Sean's local copy has to come from `dev`, or this happens again.

<!-- ===== SNAPSMACK EOF ===== -->
