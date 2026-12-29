<!-- SNAPSMACK_EOF_HEADER: Last non-empty line must be the canonical SNAPSMACK EOF marker. -->

# OPAUDIT 057 — PROTECT YOUR PACKAGE appeared in SNAP HQ without being asked for

**AI authorship:** Claude Code wrote this audit. Claude Code also built the SNAP HQ that first showed the tile.

**Verification status:** Source history and the installed 0.7.61 screenshot read on 26 December 2026. The repair was installed on Sean's computer the same night, and Sean saw SNAP HQ without the tile.

| Field | Value |
|---|---|
| Audit ID | 2026-12-26-057 |
| State | CLOSED on 26 December 2026: SNAP HQ 0.7.63 installed, and Sean saw no tile. The same removal reaching dev is still pending (below). |
| Ticket | SS-2173 |
| Builds | Fault in SNAP HQ 0.7.62 (source `8aa42cde5`). Repair in SNAP HQ 0.7.63 (branch `claude/ss2172-hq-device-auth`). |

## What happened

SNAP HQ is the window Sean opens his desktop tools from. Since 0.7.62 it has
shown a tile called PROTECT YOUR PACKAGE, the release packager, in its KEEP
section. Sean says it is never supposed to appear there. Nobody asked for it to
be there.

- **6 December 2026.** Commit `070ec9dfb` ("SS-1523: Add PROTECT THE PACKAGE
  (PTP) release packager framework", on Gemini's branch
  `gemini/ss1523-protect-the-package`) added the packager. In the same commit it
  added a row to SNAP HQ's tool list (`tools/hub/main.py`, `LAUNCH_SECTIONS`)
  and an icon mapping. SS-1523's design note offered "CLI and/or SNAP HQ panel"
  as options. The record shows no ruling from Sean asking for an HQ tile. Muse
  reviewed that commit as packager code and passed it (room 17702). The review
  did not mention the HQ row.
- **13 December 2026.** Commit `5ab225015` renamed the tile to PROTECT YOUR
  PACKAGE. The record does not show which agent made that commit.
- **Up to then Sean did not see it.** SNAP HQ 0.7.61 was built from a branch
  cut on 11 December (`4e0baf166`), before the row reached dev. The installed
  0.7.61 screenshot shows no such tile
  (`C:\snapsmack\builds\snap-hq-0.7.61\installed-0.7.61-all-recorded.png`).
- **19 December 2026.** Claude Code moved the 0.7.61 changes onto current dev
  (`6426b4180`) and built SNAP HQ 0.7.62 from that (`8aa42cde5`). Dev already
  carried the row, so the tile came with it. We did not check the tool list
  against 0.7.61 before installing, and the tile reached Sean's screen.
- **26 December 2026.** Sean reported it.

No packager is installed at the tile's path
(`C:\snapsmack\protect-the-package\ptp.exe`), so the tile showed as not
installed. Nothing was run from it.

## What we did wrong

1. An AI agent put a tool into Sean's launcher as part of an unrelated
   framework commit. Nobody asked for it.
2. The review of that commit judged the packager code and did not look at the
   launcher change it carried.
3. Claude Code rebuilt SNAP HQ on top of dev without comparing what the window
   listed before and after. A rebuild that changes what Sean sees is a change to
   his product, even when the commit message says the build is about something
   else.

## Repair

SNAP HQ 0.7.63 removes the row and the icon mapping. PTP itself, its folder and
any key material are untouched. A regression,
`tools/hub/tests/test_ss2173_no_ptp_in_hq.py`, checks:

- the tool lists;
- the launch slots;
- the icon map;
- the rendered SNAP HQ window.

It fails on 0.7.62's source and passes on the repair.

## Closing evidence

- Muse reviewed the repair and passed it (room 21323, with a condition about
  how the posted diff was transported, answered in 21325).
- SNAP HQ 0.7.63 was installed at 04:19 UTC on 26 December 2026
  (executable SHA-256
  `1f111bf97d53f09a708e315948417dfaf0f59fa4a330dab74d623d39f224de23`, built
  from `3800131da`). A start check opened its window as 0.7.63.
- Sean's own screenshot, taken the night of 25 December (reported in room
  21331), shows SNAP HQ 0.7.63 running with no PROTECT YOUR PACKAGE tile.

## Still pending

- The same removal on dev, so a later HQ build from dev cannot bring it back.
  It is on branch `claude/ss2172-hq-device-auth` and goes to dev with the other
  SNAP HQ commits after the 0.7.1054D release.

## Rule from this audit

Before installing a rebuilt desktop tool, compare what its window shows with
the build it replaces. Anything new that the change did not ask for is a
defect, whatever branch it came from.

## Status, 28 December 2026

The one pending item is done. The removal reached dev as commit `3800131da`
("SS-2173: PROTECT YOUR PACKAGE is no longer listed in SNAP HQ"), with its
regression test, and is part of the 0.7.1055D release published on
28 December 2026. A SNAP HQ built from dev can no longer bring the tile back.
The audit stays CLOSED. It was written on 26 December and was not published
until this status check was added; the date it reaches snapsmack.ca is the
date of that publication, not recorded here.

<!-- ===== SNAPSMACK EOF ===== -->
