<!-- SNAPSMACK_EOF_HEADER: Last non-empty line must be the canonical SNAPSMACK EOF marker. -->

# OPAUDIT 048 · Skins shipped at 1.0 and above while SnapSmack is in alpha

SnapSmack is in alpha, so no version number is meant to reach 1.0. Sean said so more than once, and skins kept going over anyway. On 26 November he asked for every skin, desktop tool and core version to stay in the 0.7 series. On 1 December he replaced that with a scoring rule (SS-1512): the middle number is a maturity score up to 0.9, and nothing reaches 1.0 until SnapSmack leaves alpha.

**How far it had gone.** Skins had been at 1.x since at least July 2026: THE GRID and AURORA carry 1.x numbers in the 0.7.440 release of 23 July. By late November 19 of the 30 skins were at 0.8 or above. IMPACT PRINTER had reached 2.1.30 and RATIONAL GEO 2.1.46. Nothing stopped this. Each publish only checked that the number was newer than the last one.

**What was done before 8 December.** A version gate (`core/version-series.php`) was written on 27 November, and the command-line skin packager began refusing anything off the series. PHOTOGRAM, RATIONAL GEO, WRITING WITH IMPACT and others were moved back down between 30 November and 7 December. Each carries `version_epoch` 1 and `rebaselined_from`, so a site holding the old high number still treats the lower one as an update.

**What went wrong on 8 December.** The web Skin Packager in SMACK CENTRAL published AURORA 1.0.62, INSTANT CAMERA 1.0.64, PARADE 1.2.59, SUDDEN IMPACT 1.0.29 and THE GRID 1.3.65. That was a week after the 1 December ruling. Only the command-line packager called the gate; the web packager did not. The test named "the Skin Packager must refuse" ran only the command-line tool, so it passed while the web page published freely. A rule enforced in one of two doors is not enforced.

**The repair, the same day** (`92c73a2fc`, released in 1033D). The web packager now runs the same gate before its other checks. The series limit became "under 1.0", to match the 1 December ruling. Twelve skins were moved down at Sean's scores, each with epoch 1: 0.9.0 for AURORA, INSTANT CAMERA, PARADE, THE GRID, 50 SHADES OF NOAH GREY, IMPACT PRINTER, NEW HORIZON, SLICKR and GALLERIA; 0.3.0 for SUDDEN IMPACT, 52 CARD PICKUP and SHOW N TELL. A new test runs the web page's own build-decision code. Against the old page, 1.0.62 is packaged and the test fails.

**What is still at 1.x.** HIP TO BE SQUARE is published at 1.3.23. This is deliberate and not a missed skin. Sean ruled on 5 December (SS-1826) that it becomes a GALLERIA remix once GALLERIA's settings fault is fixed, so it is not being re-numbered or packaged again. The gate would refuse to package it at 1.x, which is correct. It stays live at 1.3.23 until it retires into GALLERIA.

**Measured.** At 18:33 UTC on 9 December the live skin registry (`snapsmack.ca/releases/skins/registry.json`) listed one skin at 1.0 or above: HIP TO BE SQUARE 1.3.23, with epoch 0. Every other published skin is under 1.0. Eighteen published skins carry epoch 1, meaning they were moved down: the twelve above plus ALFRED, PHOTOGRAM, RATIONAL GEO, STANLEY, TRUE GRIT and WRITING WITH IMPACT.

**Not checked.** Whether each fleet site has taken the lower numbers. That needs each site's installed skin version, which this audit did not read. Also not checked: whether any desktop tool has a version at 1.0 or above.

**Lesson.** When a rule is meant to stop something, every path that can do that thing must call the same check. A test has to go through the door people actually use. Here it tested only the command-line packager, while the publishing happened through the web page.

<!-- ===== SNAPSMACK EOF ===== -->
