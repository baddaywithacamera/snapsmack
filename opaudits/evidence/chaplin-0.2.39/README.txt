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
