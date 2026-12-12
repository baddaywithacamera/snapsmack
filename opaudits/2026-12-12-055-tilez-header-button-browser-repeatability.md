# OPAUDIT 055 — TILEZ header-button paint changed between browser runs

**Ticket:** SS-1914. **Skin:** TILEZ 0.2.93 → 0.2.94.

Chromium sometimes painted the rounded header buttons differently on a fresh archive masonry load. The links and the search toggle were both affected. Applying isolation and an identity transform to the existing controls stabilized their raster output. Isolation alone did not hold up when the CSS loaded with the page.

## Verification

- PASS — 12 fresh Chromium pages at each of 1024, 1440 and 1920 px yielded one PNG hash per width with the candidate stylesheet. The header control bounds matched the published stylesheet. The search toggle opened and its input accepted text.
- PASS — archive, square archive, landing, photo, static page and feed retained their control bounds at all three widths. Published-to-candidate chrome differs only in the header button region, with 98–228 changed pixels and a maximum change of 23/255 in the archive masonry captures.
- PENDING — Muse's visual review of the [native-size comparison](evidence/SS-1914/tilez-actual-size.png).
- NOT CHECKED — installed package, live behavior and owner acceptance.

The published CSS was taken from the released 0.2.93 ZIP and matched the starting source after normalizing line endings. The candidate used the source stylesheet loaded with the page. Both used the same geometry and fixture scripts. No screenshot baseline was regenerated.

<!-- ===== SNAPSMACK EOF ===== -->
