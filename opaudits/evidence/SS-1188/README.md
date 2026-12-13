# PARADE full-size archive frames

SS-1188 reproduced on the archive layout with exact dev CSS, shared frame tokens and images matching the reported near-square aspect ratios. A 100% frame used contain inside the grid square, so the white matte remained visible at the edge. A frame configured at 75% is meant to retain its matte.

The new rule fills only 100% framed grid tiles. Chromium at 1024, 1440 and 1920 px confirmed all nine full-size cases fill the square, all six 75% cases retain their original image bounds and contain fit, and the tile positions and dimensions are unchanged. The [measurements](frames.json) and [before](before-1024.png) and [after](after-1024.png) captures use solid-colour fixture images to expose blank areas.

Admin save, signed package, installed fleet and owner acceptance are unchecked.

<!-- ===== SNAPSMACK EOF ===== -->
