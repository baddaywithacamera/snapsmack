CHAPLIN 0.2.38 evidence, 12 Dec 2026 (PM 16537).

REFERENCE: Sean's own capture, projects/snapsmack-ca/img/chaplin-archive.png
(git 1e771bca3, 3 June 2026; footer "POWERED BY SNAPSMACK ALPHA 0.7.188D").
Measured from its pixels at 1920x1080:
  tiles 206px wide, 4 columns, 24px between tiles across and down, grid
  centred; portraits 146px wide (70%) and centred in the column; rows centred
  vertically; frame = 3px #666 border, 5px dark band, 1px #666 ring 6px out.

The 0.7.188D CHAPLIN stylesheet's .chap-archive-grid does NOT produce this
(1fr columns, 20px gap, no portrait rule, ring 9px out). Its .rg-archive-grid
block does: gap 24px, centred. The 70% portrait and row centring are the
24-25 Nov commits f9ab2de68 and 73f9cf9fd, restored verbatim.

Measured with the live acolourlesslife.ca/archive and CHAPLIN's stylesheet
swapped for the branch file (headless Edge, 1905 wide, saved GUTTER 8px left
in place):
  before-live-0.2.37: 250px tiles, 20px gap (rings ~2px apart), full-width
    portraits, rows top-aligned.
  after 0.2.38, saved size M: 250px tiles, 24px gap, rows and tiles centred,
    portrait 175px (70%), ring 6px out.
  after 0.2.38, size S (class swapped in the page): 190px tiles, same layout.
side-by-side.png: reference | 0.2.38 at S | 0.2.38 at M.
The capture's 206px tiles sit between sizes S (190) and M (250); the
thumbnail-size control is kept, so tile size is the owner's choice.
