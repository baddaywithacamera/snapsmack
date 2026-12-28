<!-- SNAPSMACK_EOF_HEADER: Last non-empty line must be the canonical SNAPSMACK EOF marker. -->

# OPAUDIT 058 — NEW HORIZON photo details ignored the technical info setting

- **State:** Open pending independent review, publication and owner acceptance
- **Ticket:** SS-2176
- **Author:** Codex
- **Scope:** NEW HORIZON solo photographs

## What the owner saw

The photo information drawer showed the Technical Specifications heading over an empty table after Technical Info was disabled. The published 0.9.1 layout printed the heading and table on every solo photograph. With Technical Info enabled, the table still came out empty in the fixture because the layout looked for camera fields at the top of the photo item. The public controller supplies them inside the item's technical data.

## What changed

The last pre-strict layout visible at v0.7.772D had a display gate around this section. The 0.9.2 candidate restores the gate using the public technical details, which the runtime clears when Technical Info is off. The existing table and its rows are unchanged. The shared technical data repair is tracked separately as SS-2177.

## Verification

On a disposable MariaDB install, the real owner form saved both settings and showed each saved value when reopened. Chromium opened the real photo information drawer at 1920, 1440 and 1024 pixels. The published 0.9.1 layout reproduced the unwanted heading and empty table when the setting was off. The 0.9.2 candidate removes both in that state, including for photos with current editor data, legacy tags, and no technical data. The focused fixture passed 50 checks.

When switched on, photos with technical data still show the existing empty table. That defect is intentionally tracked in SS-2177. Photos whose prepared technical data is empty do not show the section.

The same OFF setting was checked through the public photograph route in all 26 photo-capable skins. None rendered the heading, a technical table, or the camera value. Six story-only skins do not have a public photograph template and are outside that route check.

The existing every-skin/every-page check passed on both code paths because its EXIF assertion only covers static pages and blogroll. Its photo fixtures do not save the setting or inspect the technical data in the visible drawer.

No live site was modified. Package publication, the live result and owner acceptance remain pending.

## Status, 28 December 2026 (Claude Code)

- The fix is NEW HORIZON 0.9.2: commits `e70654f8f` (hide the section when
  Technical Info is off) and `165363ce9` (26 December), and `5124b85bd`
  (28 December), which makes the table print the prepared technical details
  instead of names no record carries, so the empty table described above is
  fixed too. All three are on dev and in the 0.7.1055D source.
- Skins reach sites through the public skin registry, not the core release.
  Read on 28 December 2026, the registry (generated 25 December) still
  serves NEW HORIZON 0.9.1. So no site has the fix yet.
- Still open: publishing NEW HORIZON 0.9.2 to the registry, a live site
  showing it, and Sean's acceptance.

<!-- ===== SNAPSMACK EOF ===== -->
