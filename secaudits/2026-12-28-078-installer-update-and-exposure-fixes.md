<!--
  SNAPSMACK_EOF_HEADER
  Last non-empty line of this file MUST be the canonical EOF marker for this
  file type: an HTML comment containing five equals, a space, the literal
  string SNAPSMACK EOF, a space, and five equals.
-->

# SECAUDIT 078 - Six earlier fixes we never wrote up: the installer, the update check, and what pages gave away

| Field | Value |
|---|---|
| Audit ID | 2026-12-28-078 |
| Audit date | 2026-12-28, from the code on `dev` at `8a81091b0` |
| Tickets | SS-1078, SS-1154, SS-1627, SS-1158, SS-1083, SS-1170 |
| Method | Each fix was read in git, its first release found from the tags, and its test run on 2026-12-28 against `dev` at `8a81091b0`. |
| Status | FIXED AND SHIPPED, between 0.7.974D (October) and 0.7.1015D (December). All six are in stable 0.7.1053. |
| Author | Claude Code, an AI agent, at the project manager's request |

## Why this record exists, and why it is late

These six security fixes shipped between 30 October and 4 December 2026, and none was written up in a SECAUDIT. On 28 December the project manager asked for every shipped security fix without one to be published. We found these by checking every security ticket against every published SECAUDIT, by subject as well as by ticket number. They are published late, and this record says so.

## 1. The installer could invent a version (SS-1078)

**What was wrong.** If the file that declares a site's version (`core/constants.php`) was missing or unreadable, the installer did not stop. It wrote a new one declaring the site to be version 0.7.191, a number from February 2026, on top of whatever code was really there. The site then reported a version it was not running, and the updater acted on that false number, which could offer an older release as an upgrade.

**What is fixed.** The installer now refuses instead of inventing a version. Fixed on 30 October (commit `7c84c3ca0`), first released in 0.7.974D. Test: `installer-refuses-to-invent-its-version.php`, PASS.

## 2. A fresh install answered every address with an error on some servers (SS-1154)

**What was wrong.** On a web server that runs PHP other than as an Apache module (for example over FastCGI), a newly installed site answered every address with a server error, including the admin sign-in. The site's own settings files used Apache directives that such servers do not accept. A later part of the same fault: the photo folder's protection file used an old directive form that fails where a compatibility module is not loaded, so photographs failed to load until the next upload rewrote it.

**What is fixed.** The settings files now apply those directives only where the server supports them, and the photo folder's protection file is written the same way everywhere, in a form every supported server accepts. Measured on a real Apache install on 1 November. Fixed on 1 November (commit `44e9ac0f8`, first released in 0.7.974D) and 4 December (commit `6d100e5cf`, first released in 0.7.1015D). Test: `fresh-install-serves-and-unlocks-regression.php`, PASS.

## 3. Anyone on the web could trigger the scheduled update check (SS-1627)

**What was wrong.** Five scheduled task scripts sit at the site's top level. Four refused a request from the web; the update check did not. Visiting its address made the site contact the update registry and write two site settings, with no password, key or session. Anyone who knew the address could make a site, or a whole fleet of sites at once, contact the registry as often as they liked. Repeated contact had already caused a self-inflicted block of the fleet's address once before.

**What is fixed.** The update check now refuses a web request like the other four, and runs only from the server's scheduler. Nothing in the product called it over the web, so nothing was lost. Found on 27 November while checking every script that uses the same gate, as our rules ask after any fault in a shared control. Fixed on 27 November (commit `84991cfa6`), first released in 0.7.1007D. Test: `cron-scripts-refuse-web-requests-regression.php`, 13 checks, PASS.

## 4. The Help page turned on error display (SS-1158)

**What was wrong.** The admin Help page began by switching PHP's error display on, the opposite of every public page. Any error raised while it rendered would have been printed in the browser, with file paths from the server in it. Measured: a visitor who is not signed in is redirected away from it, so the exposure was to signed-in users of a site's admin.

**What is fixed.** The page no longer turns error display on. Fixed on 10 November (commit `a2c99ffcd`), first released in 0.7.993D. Test: `public-error-disclosure-regression.php`, PASS.

## 5. Scroll Time could be set by any visitor, and the source described how (SS-1083)

**What was wrong.** Scroll Time, the reading-time figure in a site's own statistics, is sent by the visitor's browser as the page closes, so it cannot require a sign-in. Each page view's record number was printed on the page, so a visitor could read it and set that view, or a neighbouring one, to the 30-minute maximum. Only the owner's own statistics could be skewed; no data was exposed and nothing else could be written. Separately, a comment in a source file shipped to every site described the method.

**What is fixed.** Each page view now carries a token tied to its record number and to a secret unique to the site, and a reading with the wrong token is refused. A reading can no longer be longer than the time since the page was served. The source comment now describes the guard instead. Fixed on 30 October (commit `09ca0ed6e`), first released in 0.7.974D. Test: `dwell-beacon-is-bound-to-its-hit.php`, PASS. Not guarded, as the code itself says: there is no rate limit, and a visitor can still report the real time they spent on their own page, which is what the feature is for.

## 6. The probe guard banned people asking for a file we ship (SS-1170)

**What was wrong.** The guard that bans visitors who request addresses attackers commonly probe had 26 names on its list. One, `setup.php`, is a file SnapSmack ships. Requesting it got the visitor banned for 30 days. Measured on 1 November against the shipped files; it was the only one of the 26 that names something we ship.

**What is fixed.** `setup.php` was removed from the list. Fixed on 10 November (commit `773a8963e`), first released in 0.7.993D; Muse verified it. Test: `probe-guard-regression.php`, PASS.

## 7. What owners should do

Update to stable SnapSmack 0.7.1053 or later, which carries all six.

## 8. Limits of this record

Each fix was checked by its test on a test install and by reading the code. None was re-watched on a live site for this record. We found no record of any of the six being used against a site, and we did not check sites' logs: NOT CHECKED.

<!-- ===== SNAPSMACK EOF ===== -->
