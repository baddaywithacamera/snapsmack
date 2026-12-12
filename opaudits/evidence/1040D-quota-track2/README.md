# 1040D admin inline-style quota, track 2 (PM 16765)

36 static style attributes moved into assets/css/admin-quota.css as `.main .<page>-sNN`
rules with !important, declarations unchanged (the 22addfff6 pattern):
smack-multisite-settings.php 10, smack-multisite-blogroll.php 6, smack-masthead.php 15,
smack-2fa.php 5. Static admin styles: 843 -> 807. Measured 12 Dec 2026.

Method: quota2-fixture.py (borrowed from Codex's 1040d-admin-style-quota/quota-fixture.py)
runs the repository's own tools/browser-tests/admin-pixel-fixture.py, a fresh local
Apache + PHP 8.5 + MariaDB install, with quota2-demo.cjs as the page script.
Two states, each at 1024/1440/1920, before (dev 9820ad8bc) and after (this branch):
- plain: multisite hub, no spokes, 2FA off; then 2FA setup (pending-secret view).
- populated: SLICKR active with a masthead cover, two spokes.
For each capture: full-page PNG, the computed style of every element in <body>
keyed by DOM path, and which moved class names are on the page.
The fixture copy of core/totp.php returns a fixed secret so the setup QR is the
same twice; nothing in the product changes.

Result (compare.py):
30/30 captures byte-identical; computed-style differences: 0
moved classes: 36; drawn in some capture: 36; never drawn: 0
  never drawn: 

Left inline:
- anything a script restyles: #mh-cover-img (masthead-crop.js), #copy-confirm
  (smack-admin-2fa.js), the multisite-stats tile with onmouseover;
- anything no capture draws, so its move cannot be proven: all 14 on
  smack-multisite-stats.php (its data rows need live spokes; the page refuses
  loopback addresses), 4 on 2FA (the 2FA-on view: turning 2FA on makes the
  fixture login ask for a code), 2 on multisite settings and 4 on blogroll
  (save and status messages).
smack-mosaics.php was not touched: its editor scripts set styles in 19 places.
