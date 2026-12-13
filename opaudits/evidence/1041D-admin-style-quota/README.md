# 1041D admin inline styles

PM 16874 calls for the parked 36 moves to be carried forward after SCROLL, plus 14 more moves. The release counter reports 789 attributes in 1040D and in the SCROLL plus SS-1203 baseline (08f5b28fd), and 739 in this candidate.

| Admin page | Static attributes moved |
| --- | ---: |
| Configuration | 10 |
| Manual Update | 2 |
| Masthead Cover | 15 |
| Multisite Settings | 10 |
| Two-Factor Authentication | 5 |
| Multisite Blogroll | 6 |
| Traffic Stats | 2 |
| Total | 50 |

## Browser checks

PASS on Chromium at 1024, 1440 and 1920 px. The 48 before-and-after PNG pairs were byte-identical. The full computed-style maps for all captured elements matched. Every one of the 50 moved classes was rendered visibly in at least one capture.

The repository's loopback admin browser fixture ran on fresh Apache, PHP and MariaDB instances with plain and populated settings. It covered Multisite Settings, Blogroll and Stats, 2FA, Configuration, Traffic Stats and Manual Update. The populated fixture also covered the SLICKR masthead, paused cache, registered SMACKATTACK display and visible AI budget modal using dummy settings and blocked external requests. The plain fixture additionally covered the 2FA setup screen with the same fixture QR on each run.

The [capture hashes and visible classes](comparison.json) record the comparison. The screenshots show the [budget modal](settings-modal-1920.png), [Traffic Stats](traffic-1440.png) and [Manual Update](manual-update-1024.png) from the candidate. The captures show these administration screens and cover no live updates, service calls, package or owner acceptance.

<!-- ===== SNAPSMACK EOF ===== -->
