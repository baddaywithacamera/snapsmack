<!-- SNAPSMACK_EOF_HEADER: Last non-empty line must be the canonical SNAPSMACK EOF marker. -->

# OPAUDIT 053 · CHAPLIN's THUMBNAIL FRAME setting stopped working, and drew one frame round the whole masonry wall

On December 12, Sean reported on acolourlesslife.ca: "the thumb border does not change when something different is selected. is it hardcoded?" In masonry view, one big frame was drawn around the whole block of images, and no image had a frame of its own.

## What happened

Archive Appearance → THUMBNAIL FRAME saves a CSS rule into the site's custom CSS (`smack-appearance-archive.php`). The rule draws the chosen frame on named thumbnail classes, and on `#justified-grid .justified-item` for masonry.

On November 24, SS-1569 (`1c90067c2`, shipped as CHAPLIN 0.2.34) moved CHAPLIN's 0.7.188D archive back into the core page component. That was the right repair for a different fault, but it changed CHAPLIN's markup in two ways the frame rule depended on:

- **Thumbnails.** The tiles were `.thumb-container.fsog-archive-item > a.thumb-link > .fsog-thumb`. They became `a.chap-archive-item > div.chap-thumb`. The frame rule's selector list was not updated, so it matched no CHAPLIN thumbnail. The control has done nothing on CHAPLIN's thumbnail grid since 0.2.34. The frame Sean saw was CHAPLIN's own CSS: the 0.7.188D 3px #666 border, plus the ring 0.2.38 measured from his capture. 0.2.37 and 0.2.38 did not override the setting; it never reached the tiles.
- **Masonry.** The wall used the wall engine, which positions each image absolutely. The frame rule's comment relied on that: "do NOT set position here". 188D's flex-row packer replaced it, and each image became an unpositioned flex child. Every image's frame overlay therefore attached to the nearest positioned ancestor, `#justified-grid`, so all of them were drawn on top of each other around the whole wall. Measured live on December 12 by switching stylesheets off one at a time: the line disappeared with the block holding the saved frame rule.

The admin tooltip still listed CHAPLIN as a skin the control reaches. The one test for this control (`archive-frame-rule-survives-recompile-regression.php`) checks that the saved CSS text survives a recompile, not that it matches any skin's markup. So the class rename passed every gate.

## The fix

CHAPLIN 0.2.39, on Sean's ruling "Borrow FSOG's controls":

- CHAPLIN takes 50 SHADES' border width and colour settings. They drive the thumbnail border and the ring's colour; the defaults, 3px #666666, are the 0.2.38 frame. Masonry gets a per-image frame from the same settings, with each image positioned so its frame stays on that image.
- THUMBNAIL FRAME is hidden on CHAPLIN (manifest `archive_hides`, read by Archive Appearance), rather than shown doing nothing. A hidden control is not posted, and the saved frame rule is left exactly as it was. CHAPLIN's more specific per-image rule replaces what it drew, so the whole-wall frame goes without Sean re-saving anything.
- The tooltip no longer names CHAPLIN among the skins the control reaches, and the tooltip test now counts a skin that hides the control as one it does not reach.

## Lesson

Changing a skin's markup can kill any setting that targets the old markup, without a single test failing. Every control the admin shows for a skin needs a check that it changes the rendered page. That check is part of the SS-1907 visual-baseline design: render each shown control in two states and require the pixels to differ, or hide the control.

<!-- ===== SNAPSMACK EOF ===== -->
