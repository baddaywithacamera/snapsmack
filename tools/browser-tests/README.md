<!-- SNAPSMACK_EOF_HEADER: preserve the final EOF marker. -->

# Browser tests

Playwright is installed here as a development-only dependency. Run commands
from `C:\dev\snapsmack\tools\browser-tests`.

- `npm test`: run tests in Chromium, Firefox and WebKit.
- `npm run regressions`: required Chromium checks for CHAPLIN archive geometry,
  archive paging and generated mosaic preview, plus the Node scroll-time check.
- `npm run pixel-parity -- BASELINE_DIR CANDIDATE_DIR`: render both generated
  fixture sets in Chromium and compare the actual pixels at each skin's
  supported widths. Use `--output REPORT.json` and `--evidence-dir DIR` to
  retain the machine-readable result and before/after captures for differences.
- `npm run pixel-parity -- --self-test`: prove that identical renders pass and
  a visible CSS colour mutation fails at 1920, 1440 and 1024.
- `npm run rational-geo-tray -- --evidence-dir DIR`: render the real strict-skin
  RATIONAL GEO photo route at its supported tablet and desktop viewports, open
  INFO, and prove that the photograph stays visible while the in-flow page
  grows and scrolls. This uses the repository's local visual-fixture router;
  it does not rebuild the failed SS-1322 synthetic markup.
- `npm run test:ui`: open the interactive test runner.
- `npm run report`: open the last HTML report.
- `npm ci` then `npm run browsers`: reproduce the installation on another machine.

The initial `installation.spec.js` verifies browser launch, page navigation,
and operation of a checkbox. **It does not verify any SnapSmack skin.**
Skin checks must exercise real rendering and settings workflows and identify
their historical visual reference. A passing installation check is not a release gate.

Tests run in separate browser profiles. They do not inherit the user's logged-in
Chrome session. Any future saved test login state belongs in ignored `.auth/`;
never commit cookies, passwords, API keys, traces containing secrets, or reports.

Browser downloads live in the Windows user's Playwright cache. Dependencies,
reports and test results are ignored. No hosted testing subscription is needed.

## Installation verification — 27 October 2026

Playwright 1.64.1: Chromium and WebKit pass the installation check.
Firefox 1555 downloads but Windows refuses to launch it: SideBySide event log
reports missing assembly `mozglue`, version `1.0.0.0`. Re-downloading did not
resolve it. Firefox remains configured so a full run reports the failure rather
than silently omitting that browser. Run the working browsers explicitly with
`npm test -- --project=chromium --project=webkit`.

The CMS release workflow runs the required regressions during `gate-note`,
`tag-dev` and `promote-stable`. Missing dependencies, fixture-generation errors,
timeouts and nonzero test exits block the workflow. The pre-push gate requires
`browser_regressions: pass` in the commit's release note. Existing notes without
that evidence must be regenerated; no release tag is moved by this change.
The browser runner creates a fresh temporary fixture directory per run and
retains it on failure. It never relies on an earlier agent's temporary files.

These checks cover named regressions, not all skin controls, all browsers or
live deployment. The all-skin geometry matrix is separate work. Pixel parity
is deliberately a change detector, not a design judge: an intended difference
still needs rendered review before the release signer can accept it.

## Admin screenshot baseline gate

The admin gate compares rendered PNGs of Dashboard, New
Post, Manage Archive, Configuration, and Media Library at 1920×1080,
1366×900 and 768×1050. It uses the local real CMS with a disposable
Apache/MariaDB fixture. Use the same Windows build, Apache/PHP/MariaDB
versions, installed fonts, and lockfile Chromium as the approved baseline.
Install the browser-test dependencies with `npm ci` and
`npx playwright install chromium` from this directory. The fixture launcher
also needs Windows Apache with its PHP module and OpenSSL, Windows MariaDB
binaries, and Python with PyMySQL and Pillow.

From the repository root, with loopback port 18443 free:

```powershell
py -3.10 tools/browser-tests/admin-pixel-fixture.py --apache C:/path/to/Apache24 --php C:/path/to/php --mariadb C:/path/to/mariadb/bin --output C:/path/to/fresh-evidence
```

The launcher creates two photographs and a Media graphic, then removes the
fixture when finished. Browser requests stay on loopback. The capture fixes
browser time and uses fixed fixture values for the timestamp input and the
dashboard disk meter. It verifies the admin footer shows the source build
number, then substitutes the baseline build number for that token only.
All other footer text, styling, and layout remain part of the comparison.
The tablet composer is captured by scrolling its real viewport, because
Chromium's full-page screenshot clips the form at that width.
Differences fail the gate and leave the actual PNGs, expected PNGs, pixel
difference maps when dimensions match, and a JSON report in the output
folder. A missing baseline or mismatched environment also fails.

To propose baselines, add `--candidate` and use a fresh output directory
outside the repo. That mode compares captures from two independent browser
contexts against one another. Repeat with a fresh fixture to confirm that
the captures agree across starts. Review the PNGs and any differences
against the prior approved set. Only then copy the 15 reviewed candidate
PNGs and `environment.json` from the output's `actual` directory to
`baselines/admin/`, with approval from Sean or the PM and the named reason
recorded in the commit. The gate never refreshes the baselines.

<!-- ===== SNAPSMACK EOF ===== -->
