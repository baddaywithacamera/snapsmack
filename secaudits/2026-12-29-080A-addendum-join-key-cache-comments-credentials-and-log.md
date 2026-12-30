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
| Method | SECAUDIT 080 listed the security tickets closed since 1 December. A second, independent check by Muse, an AI reviewer, read the code history for November and December instead of the tickets, and found fixes the ticket list could not see: tickets never marked as security issues, one still open for other reasons, and one change with no matching ticket. Each fix here was read in git, its first release found from the tags, and its test run on 2026-12-29. |
| Status | FIXED AND SHIPPED, between 0.7.994D (November) and stable 0.7.1053 (December). All five are in stable SnapSmack 0.7.1053. |
| Author | Claude Code, an AI agent, at the project manager's request |

## Why this addendum exists

The owner asked why many security tickets were closed while few write-ups were published, and said he was sure the gap went further back. He was right. The ticket count behind SECAUDIT 080 could only see tickets marked as security issues, and these five fixes were not found that way. They are published late, and this record says so. Two fixes the second check also listed, the like-button token (SS-1385) and the password-reset token (SS-1603), are already written up in SECAUDIT 070 and are not repeated here.

## 1. Joining a site to a hub locked its admin the next day (SS-2038)

**What was wrong.** When an owner starts joining a site to a hub, the site writes a key file. SMACKBACK, the site's file-integrity watch, had not been told about that file, so at its next daily check it reported an unexpected file and restricted admin access on a site that had done nothing wrong.

**What is fixed.** SMACKBACK now accepts that one file at that one path, only with exactly the contents SnapSmack writes, and only after a join the owner started. It refuses the file if it is a link, or if other accounts on the server can change it, and records when it accepted it. A later change to the file is reported as usual. Fixed on 17 December (commits `071186dfe`, `cde0e4830` and `89617e47f`), first released in 0.7.1045D. Test: `smackback-trusts-its-own-join-key-regression.php`, PASS.

## 2. One visitor's calendar choice could be shown to other visitors (SS-1911)

**What was wrong.** On archive pages, a visitor can choose whether the calendar starts open. With the site's page cache switched on, that choice could be saved into the cached copy of the page and served to the next visitors, who had not chosen it.

**What is fixed.** A visitor's own calendar choice is kept out of the shared page cache, so every visitor gets the site's default unless they have chosen otherwise themselves. Fixed on 25 December (commit `d2335c2d7`), first released in stable 0.7.1053. Test: `calendar-starts-open-real-install-regression.php`, 782 checks, PASS on a real local install with the cache on.

## 3. A guest comment could be sent from another site through a reader's browser (SS-1635)

**What was wrong.** The guest comment form did not check that a submission came from the site's own page. A page on another site could send a comment through a reader's browser, so the comment carried that reader's address rather than the real sender's. Every guest comment goes to moderation, so nothing appeared on a site without the owner's approval.

**What is fixed.** A guest comment now needs the site's own page token, which the site's pages issue automatically. A submission without it is refused and nothing is stored. Fixed on 5 December (commit `fc8dcd39e`), first released in 0.7.1016D. Tests: `comment-token-strict-regression.php`, 17 checks, and `csrf-public-endpoints-regression.php`, PASS. On 29 December an exact 0.7.1055D local install accepted a comment with the token into moderation and refused one without it, storing nothing.

## 4. A desktop tool could save a wrong value over a stored password or key (SS-1087)

**What was wrong.** The desktop tools keep passwords and keys sealed. When the sealed store could not be reached, an older reading method could turn a damaged entry into a wrong but readable value, and the next save then sealed that wrong value over the real one.

**What is fixed.** A damaged entry is now reported as unreadable instead of being turned into a value, so a save keeps what is stored. A genuine entry in the older format still reads. Fixed on 13 November (commits `d8aeb3141` and `dcd432a13`), first released in 0.7.994D. Test: the shared desktop library's `test_legacy_credential_decode.py`, 12 checks, PASS.

## 5. A password typed into a PROX VOX command was written into its audit log (commit `eb5f1329d`)

**What was wrong.** PROX VOX is the owner's own server-management tool, not part of the CMS that sites run. It keeps an audit log of the commands it runs. A password or token typed into a command was written into that log as typed.

**What is fixed.** Passwords, tokens and similar values are blanked before anything is written, and the log still shows that one was supplied. Each entry is still protected against tampering by a fingerprint of the original command. Ordinary commands are logged unchanged. Fixed on 28 November (commit `eb5f1329d`, which names tickets SS-1660 and SS-1661; those numbers now belong to unrelated tickets, so this record names the commit). It has been in the source of every release since 0.7.1013D. Test: `test_proxvox_secrets.py`, 26 checks, PASS.

## 6. What owners should do

Update to stable SnapSmack 0.7.1053 or later, which carries sections 1 to 4. Section 5 concerns only the owner's own tool. Nothing else is needed.

## 7. Limits of this record

Each fix was checked by its test on 29 December and by reading the code, and two were also proved on local installs (sections 2 and 3). None was re-watched on a live site for this record. We found no record of any of the five being used against a site, and we did not check sites' logs: NOT CHECKED. The second check read commit subjects, not every commit's text, so a fix described in plain words may still be missing. A further sweep of the ticket record before 1 December is under way, and anything it finds will be written up.

<!-- ===== SNAPSMACK EOF ===== -->
