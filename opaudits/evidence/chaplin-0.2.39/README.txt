CHAPLIN 0.2.39 DESIGN EVIDENCE, 12 Dec 2026 (PM 16556, 16557, 16559, 16564).

How these were made: headless Chromium (Playwright), 1920x1080, the live page
https://acolourlesslife.ca/archive (CHAPLIN 0.2.38) with the proposed 0.2.39
rules injected into the test page only. Nothing on the site was changed. The
cookie banner is hidden in the test page.

before-live-0.2.38-T-1920.png  live T view: tiles x 424-1496, T/M/C end at 1640.
before-live-0.2.38-M-1920.png  live M view: wall x 160-1760, one 1px white frame
                               around the whole wall (THUMBNAIL FRAME's ::after
                               escaping to #justified-grid), T/M/C end at 1760.
design-T-view-1920.png         T view: columns 4 at gap 24 (default), 0 (min),
                               60 (max); columns 3 and 5 at gap 24.
design-M-view-1920.png         M view: masonry gap 4 (default), 0, 25.
design-*-full-1920.png         the two defaults at full size.

Measured in every render: tiles x 280-1640 and T/M/C right edge 1640, in both
views. Tile width follows columns and gap: 4 cols 322px (gap 24), 340 (gap 0),
295 (gap 60); 3 cols 437px; 5 cols 253px. Masonry per-image frame 3px #666
measured at the image edge (pixels 102,102,102).

BUILT (after the PM cleared the design, 16571/16573). The branch's own
skins/chaplin/style.css is swapped into the live page in the test browser, and
the owner settings are applied the way the CMS emits them (custom properties on
:root, #browse-grid and #justified-grid). The live site's saved THUMBNAIL FRAME
rule (1px white) is left in place, to prove CHAPLIN's rule replaces it.
built-T-view-1920.png    gap 24 default / 14 min / 48 max at 4 columns; 3 and
                         5 columns; min gap with the maximum border (6px).
built-M-view-1920.png    masonry gap 4 default / 2 min / 25 max; min gap with
                         the maximum border.
built-1440-1024.png      the same at 1440 and 1024, plus 8 columns at max gap.
built-zoom-min-gap-max-border.png  the closest two frames at min gap + 6px
                         border: T (left) rings 2px apart; M (right) 2px apart.
built-measurements.json  every number below, per render.
Measured: tile edges = T/M/C right edge in every render (1640 at 1920, 1400
at 1440, 1004 at 1024). Smallest space between neighbouring frames, ring
included: T 2px at the minimum gap, 12px at the default; M 2px at the minimum.
Masonry frame overlay width = its own image's width (per image, not the wall).
NOT CHECKED here: the masonry packer's new 1360 width and the setting-driven
packer gap are core PHP; the live page still carries 1039D's packer output.
