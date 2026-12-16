# OPAUDIT — SS-1974 oversized image handling and media recovery

2026-12-15. Combined incident record for Muse and PM review.

## Incident

New Post stored a 3840 × 2560 input at 2500 × 1667 although MAX RESOLUTION was set to 3840. Changing the older width and height fields addressed that route. Curb Appeal uploads were still 1900 pixels wide with both fields set to 3840. The batch client's Qt workflow resized them before upload. Muse independently measured the five newest Curb Appeal images at 1900 before the restore and ten public images at 3648–3840 after it. The combined record covers the sizing fault, the restore, and related colour and camera metadata faults.

## Timeline and cause

| Date | What the evidence establishes |
| --- | --- |
| 2026-03-19 | `8d795e5cd` introduced 1900 × 1425 in `tools/ft-batch-poster/poster.py`. Pillow resized to those bounds before upload. |
| 2026-08-18 | `242642f38` / `6b589c172` introduced MAX RESOLUTION. The ingest route read it. The older controls remained active elsewhere. |
| 2026-08-21 | `45221c2c6` added `sybu_core.py`. |
| 2026-09-06 | `041f294f4` gave the poster an explicit size and the older Tk window passed its saved site image settings. Defaults still applied if the caller omitted the size. |
| 2026-09-12 | `ec74b635e` introduced the Qt workflow. Its call via `sybu_core.py` omitted the saved size. The saved profile was read and the older Tk caller remained in the tree. |
| 2026-12-15 | SYBU 0.7.82 made the size required (`3bc095d22` / `ef862cc3d`). 0.7.83 surfaced posted and stored sizes (`ead14260d`). 1042D unified route sizing and exposed site sizing to tools. |

In 1041D, New Post, Gram composer and carousel editor used the older width and height controls, whose defaults were 2500 × 1850. Gallery, long-post and desktop uploads used MAX RESOLUTION but could resize with the switch off and re-encode twice. Edit Image looked up the unsaved `max_image_size` key with a 1900 fallback, and the investigated editor pointed at a refused save route. SYBU called New Post after doing its own resize.

Muse's emergency source audit found that the portable-site desktop sync returned an empty list, replaced local settings with defaults and marked itself synced. Saving back failed. At that point there was no endpoint for CMS image bounds. Those defects concern cross-tool synchronization. The old Tk window successfully passing its locally saved settings and the later Qt omission are separate, verified facts. The review found no end-to-end test of the stored image before the incident. The test added in `182116264` had 25 failed assertions on 1041D and passed all 50 on the fix.

## Impact and restore

The initial survey covered 25,453 photos. Of those, 4,186 were at one of the old limits: 3,135 at 1900, 358 at 1425, 374 at 2500 and 319 at 1850. Those sizes yielded estimated upper bounds of 3,493 batch and 693 New Post candidates. Some originals had already been pre-sized. Muse's source records 33 EXIF-certain cases in the latter group. No figure establishes impact across all uploads or other owners.

The replacement total rose from 959 local matches to 3,582 after old site copies and Portal recovery material were added. The final 3,711 on 16 sites comprised 3,645 directly matched and 66 from the same edit whose profile had been lost. The main restore completed at 08:34 MT. The restore operator downloaded back and measured 3,710 for size and colour, plus one checked for size by hand. The remainder comprised 45 different edits, 56 missing originals and 374 with no larger original. Those counts reconcile to 4,186. Contact sheets were prepared for the missing-original group.

1042D went out on the normal update route before restore, and the restore refused earlier versions. Original source files were read. Replaced media, derivative files, stored dimensions and the media URL changed. Pages, page URLs, titles, captions, comments, likes and the site's camera records were preserved. The previous small files remained on the server and undo was rehearsed. The restore converted wide-colour inputs to sRGB to preserve appearance through 1042D and applied the owner's 3840 limit. A separate pass repaired camera EXIF for 423 TIFF-sourced photos, all completed. The location check found 224 original/live pairs after the owner's ruling on his own photos.

## Fix and acceptance evidence

- 1042D corrected route sizing and enabled the restore. 1043D carries the site ICC change `e2d2dfc7e`. Its published ZIP was checked against the tag. A test-site HTTPS New Post accepted a 4200 × 2800 P3 input and stored 3840 × 2560 with its profile. The subsequent 16-site visitor check reports successful page and restored image loads. The cached Photowalk home page and the separate photoblogs.fyi hub require their own version checks.
- Desktop ICC `c94c7b2d3`, solo-camera EXIF `b1908059f`, location persistence `b40a46464`, Gram sizing `ed2bdfd58` (SS-2003), and COLD SNAP site sizing `8c07ea0a2` were repaired separately. Driving the built SYBU exposed a location checkbox persistence defect and a misleading draft-verification result. Source and installed checks apply to exact builds.
- SYBU 0.7.87 and COLD SNAP 0.7.80 were reported installed from the reviewed sources on `claude/broken-batch-2`. The merge to `dev` is held because that branch includes non-tool files. An installed build does not establish that the current `dev` source reproduces it.

## Prevention and open items

Measure the downloaded file through each actual route and the built desktop tool. Exercise both resize switch states, portrait and landscape inputs, colour profile delivery and metadata policy. Verify the size and quality displayed for the file sent, the file stored and the origin of those settings. Trace each visible control through save, stored value, reload and the reader that governs upload. The shared site-settings contract and control-key gate work in SS-1986–1995 remains ticketed. New limits require Sean's decision.

Follow-up includes 45 alternative edits and 56 missing originals, the SS-1978 download links, SS-1977 New Post tool errors and SS-2004–SS-2007. FED-UP and SMACKPRESS had no confirmed repair schedule in the handoff. Reference the ticket records for SS-1976, SS-1979, SS-1998, SS-2000 and SS-2002–SS-2003. Some have repair evidence, which is separate from a closed ticket.

## Reconciling the independent drafts

The source history answers the March default and September workflow questions in Muse's draft. The wording that site settings were never passed applies to the affected Qt workflow, with the September 6 Tk caller an established earlier exception. The in-admin editor fallback and rejected endpoint are verified for the incident. Its first affected release and an independently verified overwrite on that exact path were not established here. Muse's 25,453 is the initial inventory, while both drafts' 4,186 is the bounded candidate set. The restore log checks and Muse's Curb Appeal sample are complementary evidence, with each credited above.

Sources: Brain Trust 17880–18062, especially 17908, 18003, 18052 and 18056, git objects cited above, and the [Codex](2026-12-15-ss-1974-codex.md) and [Muse](2026-12-15-ss-1974-muse.md) originals. The Muse text is retained as posted, with the repository's EOF marker appended.

<!-- ===== SNAPSMACK EOF ===== -->
