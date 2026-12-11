<!--
SNAPSMACK_EOF_HEADER
    <!-- ===== SNAPSMACK EOF ===== -->
Last non-empty line of this file MUST match the marker named above.
Missing or different = truncated/corrupted. Restore before saving.
-->

# SHOTS FIRED — Changelog

## 0.1.4 — 2026-12-11

### Fixed
- Posts already live no longer show as scheduled; the list uses each site's
  own clock (SS-1893, first shipped in 0.1.3).

### Changed
- A month calendar replaces the long list. Your blogs are listed on the left,
  each with its own colour. Each day shows one numbered box per blog that has
  posts that day, in that blog's colour, plus the day's total.
- Hover over a blog to brighten its boxes across the month; the others dim.
- Click a day to list its posts with their site time, title and blog.
- MOVE is now CHANGE PUBLISH DATE, using the same calendar date box, with
  CANCEL on the left and CHANGE DATE on the right.
- The footer counts sites with scheduled posts out of all sites checked, and
  sites that could not be checked are listed under SITES NOT CHECKED.

## 0.1.1 — 2026-12-07

### Changed
- Port the Windows agenda and reschedule controls to Qt.
- Show and reschedule future-dated SMACKTALK essays on updated sites.
- Explain when a site does not support scheduling.

## 0.1.0 — 2026-08-14

### Added
- First cut of SHOTS FIRED: the fleet-wide scheduled-post calendar.
- Loads the fleet from the shared cross-tool profile store (`snap_profiles`),
  read-only — a blog set up in SYBU / COLD SNAP appears here automatically.
- Pulls each site's upcoming FUTURE-dated posts and renders them as a
  day-grouped agenda, colour-coded per site.
- MOVE control reschedules a post by writing a new `img_date` back to its spoke.
- Calls two intended server routes and degrades gracefully when they 404
  ("no scheduling API yet"): `smack-schedule.php?action=list` and
  `?action=set_date`. Both are MUST-ADD server endpoints — see
  `docs/shots-fired-spec.md`.

---

<!-- ===== SNAPSMACK EOF ===== -->
