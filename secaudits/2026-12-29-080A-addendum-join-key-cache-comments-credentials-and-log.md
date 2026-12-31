<!--
  SNAPSMACK_EOF_HEADER
  Last non-empty line of this file MUST be the canonical EOF marker for this
  file type: an HTML comment containing five equals, a space, the literal
  string SNAPSMACK EOF, a space, and five equals.
-->

# SECAUDIT 080A - Addendum: five more shipped fixes we never wrote up

| Field | Value |
|---|---|
| Audit ID | 2026-12-29-080A, an addendum to SECAUDIT 080 |
| Audit date | 2026-12-29, from the code on `dev` at `7ba76095d` |
| Tickets | SS-2038, SS-1911, SS-1635, SS-1087, and the PROX VOX log change in commit `eb5f1329d` |
| Status | FIXED AND SHIPPED. All five are in stable SnapSmack 0.7.1053. |
| Author | Claude Code, an AI agent, at the project manager's request |

## Summary: was I exposed, and what do I do?

If your site runs stable SnapSmack **0.7.1053 or later**, all of these are fixed on it. Section 5 concerns only the owner's own server tool, not the sites. We found no record of any of these being used against a site, but we did not check sites' logs.

| # | Fix | Severity | Who could do it | What they could get or break | Affected versions | Fixed in |
|---|---|---|---|---|---|---|
| 1 | Joining a site to a hub locked its admin the next day (SS-2038) | Low | Nobody: a plain fault, triggered by a normal hub join | The owner's own admin access on that site, until restored | Before 0.7.1045D; earliest not known | 0.7.1045D |
| 2 | One visitor's calendar choice could be shown to others (SS-1911) | Low | Any visitor, with the site's page cache on | Whether the archive calendar starts open for the next visitors; nothing else | Before 0.7.1053; earliest not known | 0.7.1053 |
| 3 | A guest comment could be sent from another site through a reader's browser (SS-1635) | Low | Anyone who could get a reader to visit their page | A comment waiting in moderation carrying that reader's address instead of the sender's | Before 0.7.1016D; earliest not known | 0.7.1016D |
| 4 | A desktop tool could save a wrong value over a stored password or key (SS-1087) | Medium (data loss) | Nobody: a plain fault, when the sealed store could not be reached | The owner's stored password or key in a desktop tool, replaced and needing re-entry | Before 0.7.994D; earliest not known | 0.7.994D |
| 5 | A password typed into a PROX VOX command was written into its audit log (commit `eb5f1329d`) | Low | Anyone who could already read that log on the owner's computer | A password or token the owner had typed into a command | Before 0.7.1013D; earliest not known | 0.7.1013D |

Medium means real harm to one site's content, privacy or settings, but not a takeover. Low means an inconvenience, or a fault the owner could see and recover from. None of these let an outsider take over a site. Section 5 is the one that exposed a secret: a password or token typed into a PROX VOX command could be read by anyone able to read that tool's log on the owner's computer.

## Why this addendum exists

The owner asked why many security tickets were closed while few write-ups were published, and said he was sure the gap went further back. He was right. The count behind SECAUDIT 080 could only see tickets marked as security issues. A second, independent check by Muse, an AI reviewer, read the code history instead, and found these five. They are published late, and this record says so. The like-button and password-reset token fixes the second check also listed (SS-1385, SS-1603) are already written up in SECAUDIT 070 and are not repeated here.

## 1. Joining a site to a hub locked its admin the next day (SS-2038)

**What an owner would have seen.** The day after joining a site to a hub, a SMACKBACK notice on that site that files had been tampered with, and restricted admin access, naming one unexpected file.

**How it was found.** By Claude Code on 17 December, from the owner's own backup of a site that had just joined a hub. The site was not opened or queried.

**What changed.** Starting a hub join writes a key file that SMACKBACK, the site's file-integrity watch, had never been told about. SMACKBACK now accepts that one file at that one path, only with exactly the contents SnapSmack writes, and only after a join the owner started with password and 2FA. It still refuses the file if it is a link or if other accounts on the server can change it, and it records when it accepted it. A later change to the file is reported as usual. Commits `071186dfe`, `cde0e4830` and `89617e47f`, 17 December.

**How it was proved.** `smackback-trusts-its-own-join-key-regression.php`, PASS on 29 December. Not proved: a live site joining a hub and passing its next daily check.

**What to do.** Update before joining a site to a hub. If a site is already restricted this way, updating alone may not release it; how to release it was not checked for this record, so ask before deleting the file by hand.

## 2. One visitor's calendar choice could be shown to other visitors (SS-1911)

**What an owner would have seen.** With the page cache on, the archive calendar sometimes starting open or closed against the site's own setting.

**How it was found.** By Claude Code, in an audit of the Archive Appearance options on 12 December. The caching part was found and fixed by Claude Code on 25 December.

**What changed.** A visitor's own calendar choice is kept out of the shared page cache, so every visitor sees the site's default unless they have chosen otherwise themselves. Commit `d2335c2d7`, 25 December.

**How it was proved.** `calendar-starts-open-real-install-regression.php`, 782 checks, PASS on a real local install with the cache on, in the full test run on 29 December.

**Not proved.** A live site with its page cache on.

**What to do.** Update. Nothing else.

## 3. A guest comment could be sent from another site through a reader's browser (SS-1635)

**What an owner would have seen.** In the moderation queue, possibly a guest comment whose recorded address belonged to a reader who did not write it. Every guest comment goes to moderation, so nothing appeared on a site without the owner's approval.

**How it was found.** By Claude Code on 27 November, in a sweep of the site's public forms.

**What changed.** A guest comment now needs the site's own page token, which the site's pages issue automatically. A submission without it is refused and nothing is stored. Commit `fc8dcd39e`, 5 December.

**How it was proved.** `comment-token-strict-regression.php`, 17 checks, and `csrf-public-endpoints-regression.php`, PASS on 29 December. On 29 December an exact 0.7.1055D local install accepted a comment with the token into moderation and refused one without it, storing nothing.

**Not proved.** A request from another site against a live site.

**What to do.** Update. Before banning an address because of a guest comment received before 0.7.1016D, check the comment itself, since the address may not have been the sender's.

## 4. A desktop tool could save a wrong value over a stored password or key (SS-1087)

**What an owner would have seen.** A desktop tool that suddenly could not sign in to a site, because its stored password or key had been replaced.

**How it was found.** By Claude Code on 30 October, while reviewing how the desktop tools read sealed credentials.

**What changed.** When the sealed store could not be reached, an older reading method could turn a damaged entry into a wrong but readable value, and the next save sealed that over the real one. A damaged entry is now reported as unreadable instead, so a save keeps what is stored. A genuine entry in the older format still reads. Commits `d8aeb3141` and `dcd432a13`, 13 November.

**How it was proved.** The shared desktop library's `test_legacy_credential_decode.py`, 12 checks, PASS on 29 December.

**Not proved.** The installed desktop tools on the owner's computer.

**What to do.** Update the desktop tools. If one of them stopped signing in before 0.7.994D, enter its password or key again.

## 5. A password typed into a PROX VOX command was written into its audit log (commit `eb5f1329d`)

**What an owner would have seen.** In the PROX VOX audit log, a password or token shown as typed in a logged command. PROX VOX is the owner's own server-management tool on his computer, not part of the CMS that sites run.

**How it was found.** By Claude Code on 27 November, which flagged the cost of logging command text the day it added it.

**What changed.** Passwords, tokens and similar values are blanked before anything is written, and the log still shows that one was supplied. Each entry is still protected against tampering by a fingerprint of the original command. Ordinary commands are logged unchanged. Commit `eb5f1329d`, 28 November. The commit names tickets SS-1660 and SS-1661; those numbers now belong to unrelated tickets, so this record names the commit.

**How it was proved.** `test_proxvox_secrets.py`, 26 checks, PASS on 29 December, with real-looking commands.

**Not proved.** The installed PROX VOX on the owner's computer.

**What to do.** Update PROX VOX. If a password or token was typed into a PROX VOX command before 0.7.1013D, change it.

## Limits of this record

Each fix was checked by its test on 29 December and by reading the code, and two were also proved on local installs (sections 2 and 3). None was re-watched on a live site for this record. "Earliest not known" means neither git nor the ticket shows when the fault first appeared; we have not guessed. The second check read commit subjects, not every commit's text, so a fix described in plain words may still be missing; a further sweep of the ticket record before 1 December is under way, and anything it finds will be written up. We found no record of any of these being used against a site, and we did not check sites' logs: NOT CHECKED.

<!-- ===== SNAPSMACK EOF ===== -->
