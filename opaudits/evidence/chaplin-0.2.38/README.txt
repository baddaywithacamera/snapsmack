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

PM 16544 follow-up:
- FRAME RING: searched the whole git history (all branches) for a CHAPLIN or
  shared rule giving 0 0 0 5px #0d0d0d / 0 0 0 6px #666: none exists except
  this commit. The June state (4e601d925) and 0.7.189 used fsog-* tiles with a
  soft drop shadow; 0.7.188D's file has 8px/9px. So the ring value is MEASURED
  from the capture, not restored from code.
- TILE SIZE: side-by-side-210-vs-250.png = reference | 0.2.38 at 210px (the
  capture's size; --thumb-width set in the test page only) | 0.2.38 at 250px
  (size M, what the site uses now).
- WHERE "M" COMES FROM: core/skin-view-model.php reads the thumb_size setting;
  if it is missing, the default is 'm' (250px on CHAPLIN's cropped grid). A
  legacy numeric value from 171 to 230 also maps to 'm', so a 210px value
  from the 0.7.188D era would show as 250px today. Whether Sean ever saved
  thumb_size, and when, is only in the site's database (Sean-only), so it is
  NOT known whether M is his choice.
