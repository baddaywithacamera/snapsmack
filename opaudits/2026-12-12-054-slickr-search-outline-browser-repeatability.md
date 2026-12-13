# OPAUDIT 054 — SLICKR search paint changed between browser runs

**Ticket:** SS-1914. **Skin:** SLICKR 0.9.0 → 0.9.1.

The published 31 px search field has a 999 px border radius. With the same settings and markup, Chromium produced two archive masonry PNGs at 1440 and 1920 px. The two variants differed by two pixels by one channel level on the search outline. Giving the existing input its own compositing layer produced stable captures. The first candidate altered placeholder antialiasing on solo photos. Muse rejected the visible change in room 16881. The revised selector excludes the existing solo-page class, which is used by photo and post pages. Testing a smaller explicit radius did not hold up when the CSS loaded with the page.

## Verification

- PASS — 12 fresh Chromium pages at each of 1024, 1440 and 1920 px yielded one PNG hash per width with the candidate stylesheet. Input bounds matched the published stylesheet and the search field accepted text.
- PASS — archive, square archive, landing, photo, static page and feed retained their control bounds at all three widths. The published-to-candidate archive masonry difference is 96–99 pixels with a maximum change of 2/255. The revised candidate matches the full published photo page PNG byte-for-byte at all three widths.
- FAIL on first candidate — Muse's [native-size comparison](evidence/SS-1914/slickr-actual-size.png) shows the rejected photo-page text change.
- PENDING — Muse's review of the [revised photo-page comparison](evidence/SS-1914/slickr-solo-page-actual-size.png).
- PENDING — Muse visual review of the [revised static-page captures at native size](evidence/SS-1914/slickr-static-page-actual-size.png). The 1024, 1440 and 1920 px comparisons differ only on 113, 111 and 111 search-control pixels respectively, with maximum per-channel change 2/255.
- NOT CHECKED — installed package, live behavior and owner acceptance.

The published CSS was taken from the released 0.9.0 ZIP and matched the starting source after normalizing line endings. The candidate used the source stylesheet loaded with the page. The comparisons retained the inputs, border rules and fixture scripts. No screenshot baseline was regenerated.

<!-- ===== SNAPSMACK EOF ===== -->
