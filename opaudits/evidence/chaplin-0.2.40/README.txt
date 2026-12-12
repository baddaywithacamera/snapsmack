CHAPLIN 0.2.40 frame options, 12 Dec 2026 (PM 16604). Headless Chromium at
1920 on the live acolourlesslife.ca/archive (CHAPLIN 0.2.39 on 1039D core);
the site's saved THUMBNAIL FRAME rule (1px white) is on every page.
T-1px-white-with-ring   thumbnail border 1px #ffffff, ring kept: 5px #0d0d0d
                        band + 1px #ffffff line 6px out (settings applied as
                        the CMS emits them).
T-1px-white-no-ring     border 1px #ffffff, no ring.
M-saved-1px-white-wins  candidate 0.2.40 skin: CHAPLIN's masonry overlay no
                        longer !important, so the site's saved 1px white rule
                        wins, drawn on each image (overlay 281px on a 281px
                        image).
M-live-0.2.39           what is live now: 3px #666 per image.
frame-options-sheet.png the four side by side, cropped.

FRAME STYLE RESTORED (PM 16609, supersedes the ring choice above).
frame-styles-T-1920.png / frame-styles-M-1920.png: every FRAME STYLE preset,
T and M, on the live page with the 0.2.40 style.css and the frame block core
generates for that preset (snapsmack_skin_presentation, executed).
frames-measured.json: per preset, the measured ::after shadow and its width
against the tile (318/318 in T, 281/281 in M = on each image). "none" in M
shows 1px white only because the live page still carries the saved rule;
a real "No Border" save removes it. Outside/inside presets draw alike: since
987D every preset is an inset line at the image edge, by design.
