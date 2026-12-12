CHAPLIN 0.2.37 archive evidence, Claude Code, 2026-12-11, branch claude/chaplin-0.2.37-archive.
Page: https://acolourlesslife.ca/archive, live CHAPLIN 0.2.36 on core 0.7.1038D, Chrome, window 1920 CSS px wide.

before-live-0.2.36.jpg
  The page as served. Every thumbnail has filter: grayscale(100%) brightness(0.85).
  Grid: 4 x 250px columns, 8px gap (the owner's GUTTER setting, --grid-gap), 0 padding.

after-0.2.37-owner-gutter-8px.jpg
  The same live page with 0.2.37's changes applied in my own tab only, as an override
  <style> appended to the page: filter none; rows aligned to the top; portraits full
  column width; grid padding 20px. Gap still the owner's 8px, so frames still touch.
  This reproduces what 0.2.37's CSS does; it is not a render of an installed 0.2.37.

after-0.2.37-gutter-20px-preview.jpg
  As above, plus --grid-gap: 20px in the tab, to show what GUTTER = 20 gives (the
  0.7.188D gap). That is an owner setting, not part of the skin change.

Nothing on the site was changed. Not checked: an installed 0.2.37, 1440/1024 widths.
