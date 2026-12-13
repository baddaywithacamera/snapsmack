<!-- SNAPSMACK_EOF_HEADER: Last non-empty line must be the canonical SNAPSMACK EOF marker. -->

# OPAUDIT 052 · CHAPLIN's archive went dim and its frames ran together

**AI authorship:** Claude Code drafted this report. Codex prepared this edition.

**Verification status:** Archive rendering was measured at 1920, 1440 and 1024 pixels. See OPAUDIT 053 for the later saved-frame and row-height fault.

On December 11, Sean reported that CHAPLIN's archive on acolourlesslife.ca was dimmed and its frames ran together, and later that night: "chaplin still busted."

## What happened

Two changes on November 24 and 25 altered how the CHAPLIN archive looks. Neither was asked for.

- **The June fix was lost.** In 0.7.210 (commit `4e601d925`, June 6) the darkening filter on archive thumbnails was removed at Sean's request. On November 24, SS-1569 (`c956436d9`) copied CHAPLIN's 0.7.188D archive CSS back to repair a different fault, and that copy still carried the old filter. The thumbnails went back to 85% brightness.
- **The spacing changed.** The same SS-1569 work put CHAPLIN's archive on the shared archive grid. That pulled in two things CHAPLIN never had: the shared stylesheet's zero padding, and the shared GUTTER setting for the gap between thumbnails. Commits on November 24 and 25 (`73f9cf9fd`, `f9ab2de68`) also centred the rows vertically and narrowed portraits to 70%. On acolourlesslife.ca, whose saved GUTTER is 8px, the frames sat 8px apart with no margin, where 0.7.188D had 20px.

Both were side effects of repair work, and neither was checked against how the archive looked before.

## The fix

CHAPLIN 0.2.37 restores the 0.7.188D archive: no brightness filter (the June fix), 20px between thumbnails and around the grid, rows aligned to the top, and portraits at full column width.

On Sean's ruling of December 11 that spacing and width belong to the theme, CHAPLIN's gap is always its own 20px, and the shared GUTTER setting no longer reaches CHAPLIN's archive. The thumbnail-size control stays.

Measured on the live site with 0.2.37's stylesheet swapped in, the saved 8px GUTTER left in place: 20px gap, 20px padding, no filter, at 1920, 1440 and 1024. The evidence is in `opaudits/evidence/chaplin-0.2.37/`.

## Correction: 0.2.37 aimed at the wrong target

0.2.37 was built from the 0.7.188D CHAPLIN stylesheet as written, not from what Sean's 0.7.188D site actually showed. It removed the 70% portraits and the row centring (calling them additions 0.7.188D never had) and set a 20px gap with full-width, top-aligned tiles. That was an unchecked assumption. Sean, after it shipped: "Why fix one problem without bringing back another? your visual gate is fucked."

His own capture of the CHAPLIN archive on 0.7.188D (`projects/snapsmack-ca/img/chaplin-archive.png`, 3 June) shows 70% portraits centred in their column, rows centred, 24px between tiles, and a frame ring 6px out. CHAPLIN 0.2.38 restores that: the 24-25 November portrait and centring rules (`f9ab2de68`, `73f9cf9fd`) verbatim, 0.7.188D's own `.rg-archive-grid` gap of 24px, and the ring as the capture shows it. Measured side by side with the capture in `opaudits/evidence/chaplin-0.2.38/`.

Nothing compared a rendered CHAPLIN archive with that capture before either release. That check is the per-skin visual baseline in SS-1907.

## Lesson

A repair that copies old code back must be checked against every later fix to the same code, not only against the fault being repaired. The June fix was the newer of the two, and the copy undid it.

See [OPAUDIT 053](2026-12-12-053-chaplin-thumbnail-frame-dead-since-0.2.34.md) for the later saved-frame and masonry row-height issue.

<!-- ===== SNAPSMACK EOF ===== -->
