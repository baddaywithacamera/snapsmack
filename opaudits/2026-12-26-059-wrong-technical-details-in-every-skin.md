<!-- SNAPSMACK_EOF_HEADER: Last non-empty line must be the canonical SNAPSMACK EOF marker. -->

# OPAUDIT 059 — Photographs showed wrong technical details in every skin

**AI authorship:** Claude Code wrote this audit and the repair.

**Verification status:** Measured on a real test site on 26 December 2026,
before and after the repair. The repair is not yet released, installed on any
site or seen by Sean.

| Field | Value |
|---|---|
| Audit ID | 2026-12-26-059 |
| State | OPEN until the repair ships in 0.7.1055D and Sean has seen it on his own sites |
| Ticket | SS-2177 (NEW HORIZON's own template: SS-2176, OPAUDIT 058) |
| Builds | Fault on dev up to `e113b5036`. Repair on branch `claude/ss2177-technical-info`. |

## What visitors saw

Under a photograph, the technical details (camera, lens, aperture and so on)
were wrong in three different ways, depending on the skin:

1. **Invented values.** In the skin that uses the site's prepared list
   (50 SHADES OF NOAH GREY), a photograph saved by today's upload or editor
   read "Unknown Camera" and "Flash No". Nobody entered either.
2. **The raw stored record.** GALLERIA, IMPACT PRINTER, HIP TO BE SQUARE,
   RATIONAL GEO, SLICKR and TRUE GRIT printed the stored record as it was:
   internal names such as "FNumber" and "ExposureTime", numbers such as 28/10
   and 50/1 instead of f/2.8 and 50mm, and stored entries that are not
   technical details at all. (One part of this is recorded privately until
   the repair is released, and will be added here then.)
3. **Nothing at all for older photographs.** GAME ON, INSTANT CAMERA and the
   other GRAMOFSMACK skins look details up by name. A photograph that carried
   only the camera's own tags (as older imports did) showed none.

A photograph with no camera data at all could still show a technical heading,
or a lone "Flash No".

## Who and how long

- Every site, on every photo skin that shows technical details.
- **Since 30 September 2026** for the raw record (commit `e871a2699`, "Bind
  remaining public presentation controls", in the move to strict templates),
  and **since 6 October 2026** for the invented values (commit `f3e8bb777`,
  "Restore bounded public skin data contracts", which built the prepared list
  with a formatter that knew only the camera's own tag names). The record
  does not show which agent made either commit.
- The upload stored the plain field names (camera, aperture, ...) at least
  since 8 July 2026 (`0d2bbda81`, the earliest commit traced here). The
  formatter was never taught them.
- Found on 25 December 2026, when Sean reported NEW HORIZON's technical
  section and asked for the wrong information to be fixed in every skin.

## What we did wrong

1. We moved every skin to new templates and handed them the raw stored
   record, instead of the labelled list the old templates printed (in
   0.7.772D every skin printed a fixed list: Camera, Lens, Aperture, Shutter,
   ISO, Focal, Film, Flash, skipping empty rows). Visitors were shown entries
   that were never meant for them, for nearly three months.
2. We built the prepared list with a formatter written for the camera's own
   tag names, six months after the upload had stopped using them, and it
   filled the gaps with invented values.
3. No test opened a photograph's page and read its technical details. The
   test that renders every skin and every page passes injected data, so it
   never saw what the site really hands a skin.

## Repair

One function now decides what a photograph's technical details are
(`core/photo-technical.php`). It takes the value from the editor first, uses
the camera's own tag only when the editor's field is empty, and never invents
a value. A lone flash "No", which the upload stores for every photograph with
no flash tag, is not shown on its own. A photograph with nothing to show gets
an empty list, which every skin already treats as "no section". The same list
reaches every skin, by name and with its labels, and carries nothing else.

No skin's layout or style was changed.

## Measured

A real test site (`tests/technical-info-every-skin-real-install-regression.php`)
with three photographs (saved by today's editor, carrying only the camera's
tags, and carrying nothing but a flash "No"),
opened on all 26 photo skins with the switch on and off:

- **Before the repair (dev `e113b5036`): 61 of 384 checks failed**, including
  raw tag names, raw fractions, non-technical entries, invented values,
  and empty technical headings.
- **After: all 394 checks pass.** 17 skins show all six real values for both
  photographs. 9 skins show no technical details at all.

## Still unchecked

- **NEW HORIZON** still prints its heading when the switch is off, and reads
  names no record carries. That is its own template, being fixed in SS-2176.
- **Nine skins show no technical details**: 52 CARD PICKUP, CHAPLIN, FULL
  MONTY, GLIDE, NEW HORIZON (until SS-2176), ONYX, PHOTOGRAM, SCROLL and
  SHOW-N-TELL. Before the move to strict templates, 52 CARD PICKUP, CHAPLIN,
  ONYX and PHOTOGRAM referred to technical details in their templates; whether
  each one showed them is not checked here. Restoring them is a skin change
  and Sean's call.
- The JavaScript that updates a carousel's details slide by slide receives
  nothing on public pages; only the admin editor sends it a map. Not changed.
- Release, live sites and Sean's acceptance.

## Status, 28 December 2026 (Claude Code)

- The core repair (`core/photo-technical.php` and the prepared list every
  skin receives) is part of the 0.7.1055D release published on 28 December
  2026. Whether sites have installed it is not checked here.
- Commit `795ebc2e0` ("restore labelled technical tables in seven skins")
  gives CHAPLIN and ONYX their labelled technical table back, and moves
  GALLERIA, IMPACT PRINTER, RATIONAL GEO, SLICKR and TRUE GRIT onto the
  labelled list. NEW HORIZON is SS-2176 (OPAUDIT 058).
- Why the two lists of skins differ: the core repair alone fixes every skin
  that reads the prepared list or looks details up by name (50 SHADES OF NOAH
  GREY, HIP TO BE SQUARE, GAME ON, INSTANT CAMERA and the other GRAMOFSMACK
  skins). Seven skins also needed their own template changed (`795ebc2e0`):
  CHAPLIN and ONYX to show a table at all, and the five above to stop
  printing the raw record. Those seven wait for the registry.
- Those skin changes reach sites only through the public skin registry.
  Read on 28 December 2026, it (generated 25 December) still serves the
  previous versions: CHAPLIN 0.2.40, ONYX 0.1.29, GALLERIA 0.9.0, IMPACT
  PRINTER 0.9.0, RATIONAL GEO 0.7.50, SLICKR 0.9.2, TRUE GRIT 0.7.35. Dev
  holds the repaired 0.2.41, 0.1.30, 0.9.1, 0.9.1, 0.7.51, 0.9.3 and 0.7.36.
- The part recorded privately stays private until those skins are
  published, because some sites can still show it.
- Still open: publishing those skins, a live site showing correct details,
  and Sean's acceptance. The audit stays OPEN.

<!-- ===== SNAPSMACK EOF ===== -->
