STANLEY 0.7.20 browser evidence, Claude Code, 2026-12-11, branch claude/stanley-0.7.20-search-focus.

What it shows: the yellow 3px focus ring with its 3px gap (body.stanley :focus-visible, style.css)
drawn round the search field and button, before and after 0.7.20.

How it was taken (read this before trusting it):
- Site: the LIVE https://someshitifound.photoblogs.fyi/ running STANLEY 0.7.19, in Chrome.
- "before-*": the live page as served.
- "after-*": the same live page, with 0.7.20's new rules added as a <style> element in my own
  browser tab only. Nothing on the site changed. The new rules only add to the existing CSS,
  so this matches what the 0.7.20 files do, but it is not a render of an installed 0.7.20.
- The Other Side was shown by adding the body class stanley-other-side-active in that tab and
  opening the #stanley-2024-search dialog, not by crossing over through the portal.
- Field focus by .focus() (text fields always match :focus-visible); button focus by
  .focus({focusVisible:true}), the keyboard case.
- Captured with the browser's zoom on the region; device pixel ratio 0.9.

Files:
- before/after-classic-sidebar.png   classic sidebar search field, focused
- before/after-other-side-dialog.png Other Side search dialog as it opens (field autofocused)
- before/after-other-side-button.png Other Side search button, keyboard focus

Not checked: an installed 0.7.20, the real crossed-over state, other browsers, 1440/1024 widths.
