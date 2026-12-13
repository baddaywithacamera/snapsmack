# SCROLL 0.1.85: outline social icons (PM 16855, Sean 12 Dec 16:52 MT)

Sean: "I'm still waiting for the outline icons for SCROLL." The header's round
buttons mixed outline nav icons with SOLID social icons.

The work already existed: 02d6e7b3e (28 Nov, "scroll,tilez: outline dock glyphs
and top-right welded header row") added assets/icons/crop-circles-outline.svg,
an `outline` option on the crop-circles / social-dock components, and turned it
on in SCROLL's layout. It never reached dev (TILEZ later got its own outline
icons, f369e5c02). This brings back the SCROLL part only, unchanged except one
conflict on the photo-page line, resolved as dev's line (with the SS-1059
download link) plus the outline flag.

Measured 12 Dec, SCROLL fixture pages with four social links (Bluesky, Vero,
Mastodon, website), served over http, at 1920/1440/1024, landing/archive/page:
- markup: the four social icons now point at crop-circles-outline.svg; nav icons
  unchanged (crop-circles.svg);
- pixels: on all 9 page/width pairs the only difference is one 163x20 strip, the
  four social icons; page sizes identical; the filter icon is byte-identical.
Crops: before/after-*.png here.
