<!-- SNAPSMACK_EOF_HEADER: Last non-empty line must be the canonical SNAPSMACK EOF marker. -->

# OPAUDIT 048 · Skins numbered 1.0 and above while SnapSmack is in alpha

**AI authorship:** Claude Code drafted this report on 9 December and finished it on 25 December.

**Verification status:** The fix is released in 0.7.1033D. The live skin registry was read on 25 December. Fleet sites' installed skin versions and installed desktop tools are not checked.

SnapSmack is in alpha, so no version number is meant to reach 1.0. Sean said so more than once, and we kept numbering skins over it anyway. On 26 November he asked for every skin, desktop tool and core version to stay in the 0.7 series. On 1 December he replaced that with a scoring rule (SS-1512): the middle number is a maturity score up to 0.9, and nothing reaches 1.0 until SnapSmack leaves alpha.

## What we did wrong

**We let skins climb past 1.0 for months.** Skins were at 1.x since at least July 2026: THE GRID and AURORA carry 1.x numbers in the 0.7.440 release of 23 July. By late November 19 of the 30 skins were at 0.8 or above, IMPACT PRINTER was at 2.1.30 and RATIONAL GEO at 2.1.46. Nothing stopped it, because each publish only checked that the number was newer than the last one.

**We guarded one of two doors.** On 27 November we wrote a version check (`core/version-series.php`) and made the command-line skin packager call it. We moved PHOTOGRAM, RATIONAL GEO, WRITING WITH IMPACT and others back down between 30 November and 7 December. Each carries `version_epoch` 1 and `rebaselined_from`, so a site holding the old high number still treats the lower one as an update. But the web Skin Packager in SMACK CENTRAL never called the check, and our test named "the Skin Packager must refuse" ran only the command-line tool, so it passed while the web page published freely.

**What that cost.** On 8 December, a week after the 1 December ruling, the web packager published AURORA 1.0.62, INSTANT CAMERA 1.0.64, PARADE 1.2.59, SUDDEN IMPACT 1.0.29 and THE GRID 1.3.65 to the skin registry.

## The fix

The same day (`92c73a2fc`, released in 0.7.1033D) the web packager began running the same check before its other checks, and the limit became "under 1.0", to match the 1 December ruling. We moved twelve skins down at Sean's scores, each with epoch 1: 0.9.0 for AURORA, INSTANT CAMERA, PARADE, THE GRID, 50 SHADES OF NOAH GREY, IMPACT PRINTER, NEW HORIZON, SLICKR and GALLERIA; 0.3.0 for SUDDEN IMPACT, 52 CARD PICKUP and SHOW N TELL. A new test (`tests/skin-packager-web-refuses-1x-regression.php`) runs the web page's own build-decision code. Against the old page, 1.0.62 is packaged and the test fails.

HIP TO BE SQUARE stays published at 1.3.23 on purpose. Sean ruled on 5 December (SS-1826) that it becomes a GALLERIA remix once GALLERIA's settings fault is fixed, so it is not being renumbered or packaged again. The check would refuse to package it at 1.x, which is correct.

## Checked

On 9 December at 18:33 UTC the live skin registry (`snapsmack.ca/releases/skins/registry.json`) listed one skin at 1.0 or above: HIP TO BE SQUARE 1.3.23, epoch 0. Eighteen carried epoch 1, meaning we moved them down: the twelve above plus ALFRED, PHOTOGRAM, RATIONAL GEO, STANLEY, TRUE GRIT and WRITING WITH IMPACT. On 25 December at 07:17 UTC it was the same: 31 skins, HIP TO BE SQUARE 1.3.23 the only one at 1.0 or above, and eighteen with epoch 1.

On 25 December the fix `92c73a2fc` and its test are in dev (0.7.1052D). The 14 desktop tools that keep a version file in the repository are all under 1.0 in source.

## Not checked

Whether each fleet site has taken the lower numbers. That needs each site's installed skin version, which this audit did not read. The installed copies of the desktop tools were not read either.

## Why this was published late

We drafted this report on 9 December for review. The review was put behind other work that day and again on 16 December, and the report sat unpublished until 25 December. Nothing in it was in doubt; we parked it.

## Lesson

When a rule is meant to stop something, every path that can do that thing must call the same check, and the test has to go through the door people actually use. Ours tested only the command-line packager, while the publishing happened through the web page.

<!-- ===== SNAPSMACK EOF ===== -->
