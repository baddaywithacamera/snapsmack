<!--
  SNAPSMACK_EOF_HEADER
  Last non-empty line of this file MUST be the canonical EOF marker for this
  file type: an HTML comment containing five equals, a space, the literal
  string SNAPSMACK EOF, a space, and five equals.
-->

# SECAUDIT 080 - Seven earlier fixes we never wrote up: joining sites to a hub, fresh installs, federation, an admin page, member comments and post albums

| Field | Value |
|---|---|
| Audit ID | 2026-12-29-080 |
| Audit date | 2026-12-29, from the code on `dev` at `7ba76095d` |
| Tickets | SS-1053, SS-1149, SS-1250, SS-1252, SS-1618, SS-1634, SS-1641 |
| Status | FIXED. Six shipped in stable SnapSmack 0.7.1053. Section 4 has shipped only in the development release 0.7.1055D so far, and reaches stable sites with the next stable release. |
| Author | Claude Code, an AI agent, at the project manager's request |

## Summary: was I exposed, and what do I do?

If your site runs stable SnapSmack **0.7.1053 or later**, sections 1, 2, 3, 5, 6 and 7 are fixed on it. Section 4 is fixed on development-channel sites from 0.7.1055D. We found no record of any of these being used against a site, but we did not check sites' logs.

| # | Fix | Severity | Who could do it | What they could get or break | Affected versions | Fixed in |
|---|---|---|---|---|---|---|
| 1 | Joining a site to a hub without re-entering password and 2FA (SS-1053) | Medium | Someone already signed in as the owner on a hub, for example on a computer left signed in | Add a site to the owner's fleet without the password and 2FA check the owner would otherwise face; the site still had to agree to the join with its own one-time code | Before 0.7.971D; earliest not known | 0.7.971D |
| 2 | A brand-new install locked its owner out at the first login (SS-1149) | Low | Nobody: a plain fault | The owner's own admin access on a new site, until restored | Before 0.7.974D; earliest not known | 0.7.974D |
| 3 | A private fediverse reply could become a public comment (SS-1250) | Medium | Anyone with a fediverse account, by replying privately | A reply meant only for some people shown publicly on the photograph's page | Before 0.7.990D; earliest not known | 0.7.990D |
| 4 | Photo descriptions and content warnings dropped in fediverse apps (SS-1252) | Low | Nobody: a plain fault | A photograph marked sensitive could show in an app without its warning; screen-reader descriptions missing | Before 0.7.1055D; earliest not known | 0.7.1055D (development); next stable |
| 5 | A scheduled-task admin page open to editors (SS-1618) | Medium | A signed-in editor or other non-administrator account | Change or run the site's scheduled tasks | Before 0.7.1007D; earliest not known | 0.7.1007D |
| 6 | Another site could post or delete comments in a signed-in member's name (SS-1634) | Medium | Anyone who could get a signed-in member to visit their page | Post words under that member's name, or hide their comments (hidden, not destroyed) | Before 0.7.1015D; earliest not known | 0.7.1015D |
| 7 | Saving a post from SMACKPRESS could empty its albums and categories (SS-1641) | Medium (data loss) | Nobody: a plain fault, triggered by a normal save | A post's album and category memberships | Before 0.7.1010D; earliest not known | 0.7.1010D |

Medium means real harm to one site's content, privacy or settings, but not a takeover. Low means an inconvenience or a fault the owner could see and recover from. None of these let an outsider take over a site.

## Why this record exists, and why it is late

Like SECAUDIT 078 and 079, these are security fixes that shipped without a write-up. The owner asked on 29 December why many security tickets had been closed while few write-ups were published. Every ticket marked as a security issue and closed since 1 December was then checked against the published SECAUDITs, by ticket number and by subject, and these seven had none. These are the first seven found. SECAUDIT 080A adds more found by a second check, and fixes not yet released are written up and published when their release ships. They are published late, and this record says so. From now on a security ticket is not closed until its write-up is published (fix released) or drafted and held (fix not yet released).

## 1. Joining a site to a hub did not ask for the owner's password and 2FA code (SS-1053)

**What an owner would have seen.** Nothing unusual. The hub's Register Spoke form joined a site without asking for the password and two-factor code that the neighbouring hub actions on the same page already asked for.

**How it was found.** By Claude Code on 29 October, while checking an earlier hub audit (SECAUDIT 061) against the current code rather than trusting the report.

**What changed.** Adding a site now asks for the owner's password and a current two-factor code first. A wrong or missing answer stops before anything is sent to the site, and nothing is saved. Commit `742e5be42`, 29 October.

**How it was proved.** `hub-spoke-registration-stepup-regression.php`, 21 assertions, PASS on 29 December. Codex also confirmed in a test fixture that a failed check sends nothing and writes nothing. Not proved: a real join on a live hub.

**What to do.** Update. If you run a hub and are unsure about a site in your fleet list, remove it from the hub and join it again.

## 2. A brand-new install could lock its owner out at the first login (SS-1149)

**What an owner would have seen.** On the first sign-in to a newly installed site, a SMACKBACK notice that files had been tampered with, and restricted admin access, on a site nobody else had touched.

**How it was found.** By Codex on 31 October, from a fresh install test. Claude Code measured the cause on 1 November.

**What changed.** The installer keeps a temporary file during setup. SMACKBACK, the site's file-integrity watch, had recorded it and then reported it missing when the installer removed it. That file is now kept out of SMACKBACK's records, as the installer's other files already were. A real unexpected file is still caught. Commit `44e9ac0f8`, 1 November.

**How it was proved.** `fresh-install-serves-and-unlocks-regression.php`, PASS on 29 December. Codex also ran a fresh install, first sign-in, Recovery Kit round trip and integrity check on a local install: all clean, and a planted stray file was still caught.

**Not proved.** A fresh install on a live host.

**What to do.** Update before installing a new site. If a new site is already restricted this way, updating alone may not release it; how to release it was not checked for this record.

## 3. A private fediverse reply could become a public comment (SS-1250)

**What an owner would have seen.** Possibly a comment on a photograph that its writer had meant only for some people.

**How it was found.** By Muse, an AI reviewer, in a fediverse compatibility audit on 8 November, by reading the code.

**What changed.** A reply arriving from another fediverse server is now checked for who it was addressed to before it is stored. Only a public reply becomes a public comment; private and direct replies do not. Commit `137b1acaf`, 8 November.

**How it was proved.** `federation-reply-audience-regression.php`, 30 checks, PASS on 29 December, covering public, private and direct replies. Not proved: a complete delivery from a real fediverse server to a stored comment.

**What to do.** Update. If a comment on your site looks like it was meant to be private, you can remove it in Comments.

## 4. Photo descriptions and content warnings could be dropped in fediverse apps (SS-1252)

**What an owner would have seen.** In a fediverse app reading the site, a photograph marked sensitive could appear without its warning, and the description written for screen-reader users could be missing.

**How it was found.** By Muse in the same audit on 8 November. A remaining gap in one public timeline was fixed on 26 December.

**What changed.** The timelines SnapSmack serves to fediverse apps now carry the description, the sensitive flag and the warning text, including on that public timeline's fallback path. Commit `f5887b0c1`, 26 December.

**How it was proved.** The timeline checks and `public-timeline-fallback-is-cached-regression.php`, PASS on 29 December. Codex also checked it on an exact 0.7.1055D local install.

**Not proved.** A real fediverse app reading a live site.

**What to do.** Development-channel sites: update to 0.7.1055D or later. Stable sites: this arrives with the next stable release. Whether the first thumbnails in a profile or hashtag grid should be covered until revealed is a separate decision for the owner.

## 5. A scheduled-task admin page was open to every signed-in account (SS-1618)

**What an owner would have seen.** Nothing, unless another account used it. The CRON & JOBS page opened for editors as well as administrators.

**How it was found.** By Claude Code on 26 November, while working on the page.

**What changed.** The page is on the central list of administrator-only pages and also checks for an administrator itself, so either guard alone still holds. Commit `2382b8fdb`, 26 November.

**How it was proved.** `pocket-album-share-control-regression.php`, PASS on 29 December. The guard was added in the same change that moved album sharing onto this page, so that change's test checks both guards ("CRON & JOBS has an administrator check of its own" and "CRON & JOBS is administrator-only in the central denylist too"). On 4 December an editor account on a real local install got "Administrator access required" on the page and on a direct form post to it, while an administrator used it normally.

**Not proved.** The same refusal on a live site.

**What to do.** Update. If you have editor accounts, check on CRON & JOBS that the scheduled tasks are set the way you expect.

## 6. Another site could post or delete comments in a signed-in member's name (SS-1634)

**What an owner would have seen.** Possibly a community comment its member says they did not write, or a member's comment missing.

**How it was found.** By Claude Code on 27 November, in a sweep of the site's public forms.

**What changed.** Posting and deleting a community comment now require the site's own form token, as every admin form already did. A request from another site is refused. Commit `98bd91625`, 4 December.

**How it was proved.** `community-comment-token-regression.php`, 27 checks, PASS on 29 December. Not proved: an attempt from another site against a live site.

**What to do.** Update. A deleted community comment is marked deleted, not erased, so its text is still in the site's database if a member says they did not delete it.

## 7. Saving a post from SMACKPRESS could empty its albums and categories (SS-1641)

**What an owner would have seen.** A post that had been in albums or categories suddenly in none, after it was saved from SMACKPRESS. This is a data-loss fault rather than an attack; it is recorded here because it was filed as a security issue.

**How it was found.** Reported by the owner on 27 November.

**What changed.** A save that does not mention albums or categories now leaves them as they were. They are cleared only when a save asks for that outright. Commit `29298f12`, 28 November.

**How it was proved.** `smackpress-keeps-albums-it-was-not-told-about-regression.php`, 30 checks, PASS on 29 December, against the real endpoint over HTTP.

**Not proved.** SMACKPRESS itself saving to a live site; the test calls the site's endpoint directly.

**What to do.** Update. If a post lost its albums or categories after a SMACKPRESS save before 0.7.1010D, put them back by hand or from a backup. Whether lost memberships on affected sites can be restored from backups was not checked here.

## Limits of this record

Each fix was checked by its test on 29 December and by reading the code, and three were also proved on local installs (sections 2, 4 and 5). None was re-watched on a live site for this record. "Earliest not known" means neither git nor the ticket shows when the fault first appeared; we have not guessed. We found no record of any of these being used against a site, and we did not check sites' logs: NOT CHECKED.

<!-- ===== SNAPSMACK EOF ===== -->
