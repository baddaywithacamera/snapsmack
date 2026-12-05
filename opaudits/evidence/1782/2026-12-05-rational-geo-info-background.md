<!-- SNAPSMACK_EOF_HEADER -->
# RATIONAL GEO photo information lost its map background

Recorded 5 December 2026 for SS-1782.

The public RATIONAL GEO 0.7.47 photo page puts the title, description, date and tags in the Info tray. The tray had a solid background of RGB 21, 21, 21. The surrounding page showed the topographic map. The owner asked to restore the map behind the Info text and preserve the photograph and tray behavior.

The Info wrapper inherited its solid background from the general footer rule introduced by f6a0a02fa. SS-1518 commit 27b917337 moved the map from above the content to behind it so it would stop painting across photographs and footers. That corrected the photograph but exposed the solid Info background. The later tray commits f1bc8570c and 3cc4ca0ac kept the panel in document flow and the photograph reachable. They did not introduce the solid fill. The appearance regression came from keeping the old opaque wrapper when the map changed stacking order.

The proposed restoration clears the fill on the solo Info wrapper and applies the existing footer surface to the Comments pane. The photograph, navigation and tray retain their positions. The map stays behind the content. The change addresses the unrequested surface without reopening the map or tray changes.

An isolated browser loaded the public page with the exact published stylesheet and again with the scoped candidate. The signed 0.7.47 stylesheet matched the public stylesheet by SHA-256. All three desktop widths passed. Info opens below the navigation without moving or resizing the photograph. Comments keep the same effective background and measured dimensions. At 1440 pixels, 4,542 pixels changed in a blank part of the repaired Info pane when the existing map toggle was switched off. The published pane in that region was a single color. No production files or settings were changed.

The source patch still needs the next published skin version, the regenerated version/content receipt, Muse review and installed package verification. This record leaves the public-site acceptance open.

<!-- ===== SNAPSMACK EOF ===== -->
