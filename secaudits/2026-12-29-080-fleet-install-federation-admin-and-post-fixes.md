<!--
  SNAPSMACK_EOF_HEADER
  Last non-empty line of this file MUST be the canonical EOF marker for this
  file type: an HTML comment containing five equals, a space, the literal
  string SNAPSMACK EOF, a space, and five equals.
-->

# SECAUDIT 080 - Seven more earlier fixes we never wrote up: joining sites to a hub, fresh installs, federation, an admin page, member comments and post albums

| Field | Value |
|---|---|
| Audit ID | 2026-12-29-080 |
| Audit date | 2026-12-29, from the code on `dev` at `7ba76095d` |
| Tickets | SS-1053, SS-1149, SS-1250, SS-1252, SS-1618, SS-1634, SS-1641 |
| Method | Every ticket flagged as a security issue and closed since 1 December was checked against every published SECAUDIT, by ticket number and by subject. These seven had no write-up. Each fix was read in git, its first release found from the tags, and its test run on 2026-12-29 against `dev` at `7ba76095d`. |
| Status | FIXED AND SHIPPED, between 0.7.971D (October) and 0.7.1055D (December). Six are in stable SnapSmack 0.7.1053; the seventh (section 4) is in the development release 0.7.1055D. |
| Author | Claude Code, an AI agent, at the project manager's request |

## Why this record exists, and why it is late

Like SECAUDIT 078 and 079, these are security fixes that shipped without a SECAUDIT. We found them on 29 December when the owner asked where security write-ups stood, and the project manager asked for a count of every security ticket closed since 1 December against the published SECAUDITs. Of 58 such tickets, these seven had shipped with no write-up. They are published late, and this record says so. From now on a security ticket is not closed until its write-up is published (fix released) or drafted and held (fix not yet released).

## 1. Joining a site to a hub did not ask for the owner's password and 2FA code (SS-1053)

**What was wrong.** On a hub, the page that adds a site to the fleet sent the join request and saved the new site's keys without asking the signed-in owner to re-enter a password and a current two-factor code. Joining a site gives the hub administrator-level reach into it, and the neighbouring actions on the same page (creating the join code, changing hub permissions) already asked for both.

**What is fixed.** Adding a site now asks for the owner's password and a current two-factor code first. A wrong or missing answer stops before the join request is sent, and nothing is saved. The form carries both fields, so the owner can still add sites. Fixed on 29 October (commit `742e5be42`), first released in 0.7.971D. Test: `hub-spoke-registration-stepup-regression.php`, 21 assertions, PASS. Codex also confirmed in a test fixture on 29 December that a failed check stops the join and writes nothing. A real join on a live hub was not checked.

## 2. A brand-new install could lock its owner out at the first login (SS-1149)

**What was wrong.** During installation, the installer keeps a temporary state file. SMACKBACK, the site's file-integrity watch, recorded that file in its list of known files, and the installer then deleted it. At the first login the file was missing from the list, SMACKBACK reported tampering, and admin access was restricted on a brand-new site.

**What is fixed.** The installer's temporary file is kept out of SMACKBACK's list, the way the installer's other files already were, and is removed when installation finishes. A real stray file is still detected. Fixed on 1 November (commit `44e9ac0f8`), first released in 0.7.974D. Test: `fresh-install-serves-and-unlocks-regression.php`, PASS. Codex also ran a fresh install, first login, Recovery Kit round trip and integrity check on a local install on 29 December: all clean, with a planted stray file still caught. Live sites were not checked.

## 3. A private fediverse reply could be shown as a public comment (SS-1250)

**What was wrong.** Muse's federation audit of 8 November found that a reply sent from another fediverse server was not checked for who it was addressed to before being stored as a comment. A reply meant only for some people could appear publicly on the photograph's page.

**What is fixed.** A reply's audience is now checked first. Only a public reply becomes a public comment; private and direct replies do not. Fixed on 8 November (commit `137b1acaf`), first released in 0.7.990D. Test: `federation-reply-audience-regression.php`, 30 checks, PASS, covering public, private and direct replies. A complete signed delivery from another server through to a stored comment, and live federation, were not checked.

## 4. Photos read through the app interface lost their descriptions and content warnings (SS-1252)

**What was wrong.** The same audit found that the timelines SnapSmack serves to fediverse apps did not always carry a photograph's description for people who use screen readers, its sensitive flag, or its content warning. A photograph the owner had marked with a warning could appear in an app without it. One public timeline fell back to a path that dropped these fields.

**What is fixed.** The timelines now carry the description, the sensitive flag and the warning text, including on the fallback path. Fixed on 26 December (commit `f5887b0c1`), first released in the development release 0.7.1055D; it is not yet in a stable release. Tests: the timeline metadata checks and `public-timeline-fallback-is-cached-regression.php`, PASS. Codex also checked it on an exact 0.7.1055D local install. Whether the first thumbnails in a profile or hashtag grid should be covered until revealed is a separate product question left to the owner. Live federation was not checked.

## 5. A scheduled-task admin page was open to every signed-in account (SS-1618)

**What was wrong.** The CRON & JOBS page, which sets up the site's scheduled tasks and can run them, had no administrator check of its own and was missing from the central list of administrator-only pages. Any signed-in account with content permissions, such as an editor, could open it and change or run the scheduled tasks. It could not be reached without signing in.

**What is fixed.** The page is on the central administrator-only list and also checks for an administrator itself. Fixed on 26 November (commit `2382b8fdb`), first released in 0.7.1007D. Test: `pocket-album-share-control-regression.php`, PASS, which checks both. On 4 December an editor account on a real local install got "Administrator access required" on the page and on a direct form post to it, while an administrator could use it normally. Live sites were not checked.

## 6. Another site could post or delete comments in a signed-in member's name (SS-1634)

**What was wrong.** The address that posts and deletes community comments checked only that a member was signed in. It did not check that the request came from the site's own page. A page on any other site could post a comment in that member's name, or delete one of their comments, while they were signed in. Deleted comments were kept and could be restored, and the endpoint never reached an administrator account or a photograph.

**What is fixed.** Posting and deleting a community comment now require the site's own form token, as every admin form already did. Fixed on 4 December (commit `98bd91625`), first released in 0.7.1015D. Test: `community-comment-token-regression.php`, 27 checks, PASS. A cross-site attempt against a live site was not checked.

## 7. Saving a post from SMACKPRESS could empty its albums and categories (SS-1641)

**What was wrong.** This is a data-loss fault rather than an attack, and it is recorded here because it was filed as a security issue. When SMACKPRESS saved changes to a post and the save did not resend the post's albums and categories, the site removed the post from all of them. Re-saving a post to fix its text was enough.

**What is fixed.** A save that does not mention albums or categories now leaves them as they were. They are cleared only when a save asks for that outright. Fixed on 28 November (commit `29298f12`), first released in 0.7.1010D. Test: `smackpress-keeps-albums-it-was-not-told-about-regression.php`, 30 checks, PASS, against the real endpoint over HTTP. Whether memberships already lost on affected sites can be restored from backups was not checked here.

## 8. What owners should do

Update to stable SnapSmack 0.7.1053 or later, which carries sections 1, 2, 3, 5, 6 and 7. Section 4 reaches stable sites with the next stable release; development-channel sites have it from 0.7.1055D. If a post's albums or categories went missing after a SMACKPRESS save before 0.7.1010D, they can be put back by hand or from a backup.

## 9. Limits of this record

Each fix was checked by its test on 29 December and by reading the code, and three were also proved on isolated local installs (sections 2, 4 and 5). None was re-watched on a live site for this record; live federation and live cross-site requests were not tested. We found no record of any of the seven being used against a site, and we did not check sites' logs: NOT CHECKED.

<!-- ===== SNAPSMACK EOF ===== -->
