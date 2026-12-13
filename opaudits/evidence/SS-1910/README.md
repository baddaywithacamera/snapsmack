# CHAPLIN blogroll title alignment

The live-markup browser check reproduced the About title measuring 640 px at x 640 and the blogroll title measuring 772 px at x 574 at 1920 px with unmodified dev CSS. The hard-coded blogroll width dates to 28c90ade7. Static pages later gained owner width and gutter variables.

The title now follows the same width and gutters as About. The existing CSS-substitution browser check on a colourless life passed at 1920, 1440 and 1024 px, with equal title widths, origins, font, letter spacing and border. It also passed the sticky header and 48 touch-context separator checks. The [measurements](titles.json) cover the title geometry. The installed package, admin save and owner acceptance were not checked.

<!-- ===== SNAPSMACK EOF ===== -->
