<!--
  SNAPSMACK_EOF_HEADER
  Last non-empty line of this file MUST be the canonical EOF marker for this
  file type: an HTML comment containing five equals, a space, the literal
  string SNAPSMACK EOF, a space, and five equals.
-->

# SECAUDIT 079 - Six more earlier fixes we never wrote up: alerts, federation, backups, AI and desktop keys

| Field | Value |
|---|---|
| Audit ID | 2026-12-28-079 |
| Audit date | 2026-12-28, from the code on `dev` at `8a81091b0` |
| Tickets | SS-1173, SS-1243, SS-1254, SS-1413, SS-1844, SS-1070 |
| Method | Each fix was read in git, its first release found from the tags, and its test run on 2026-12-28 against `dev` at `8a81091b0`. Codex also proved four of them on isolated local installs on 28 December (sections 1 to 3 and 6). |
| Status | FIXED AND SHIPPED, between 0.7.990D (November) and stable 0.7.1053 (December). Five are in stable SnapSmack 0.7.1053; the sixth (section 4) is in the desktop tool SMACK UP YOUR BACKUP 0.7.53. |
| Author | Claude Code, an AI agent, at the project manager's request |

## Why this record exists, and why it is late

Like SECAUDIT 078, these are security fixes that shipped without a SECAUDIT. We found them on 28 December by checking every security ticket against every published SECAUDIT, by subject as well as by number, after the project manager asked for all of them to be written up. They are published late, and this record says so.

## 1. A SMACKBACK breach alert went to one address, and a failed send looked like success (SS-1173)

**What was wrong.** When SMACKBACK, the site's file-integrity watch, found a breach, it emailed one address only and ignored whether the email was sent. A breach alert that failed looked exactly like one that succeeded, and no other administrator was told.

**What is fixed.** The alert now goes to the configured alert address and to every administrator with an email address, each address once. Every send is checked, and a failure is recorded and shown as a warning on the dashboard and the SMACKBACK page. Fixed on 10 November (commit `87f7fb856`, first released in 0.7.993D), with the dashboard warning on 25 December (commit `afde35657`, in stable 0.7.1053). Test: `smackback-alert-all-admins-regression.php`, PASS. Codex also ran a real integrity scan on a local install with a local mail receiver on 28 December: one delivery accepted and one refused, the refusal recorded and shown on both pages, and a later clean scan cleared both warnings. Live mail delivery was not checked.

## 2. With federation switched off, the site's fediverse profile could still be found (SS-1243)

**What was wrong.** A site owner can switch the fediverse off. Muse's federation audit of 8 November found that while posts then stopped being published to the fediverse, the site's fediverse profile could still be looked up.

**What is fixed.** The profile lookup now follows the same switch as publishing. Fixed on 8 November (commit `f050f1b4f`), first released in 0.7.990D. Test: `federation-profile-mode-regression.php`, 32 checks, PASS. Codex also checked it on an isolated local Apache and MariaDB install on 28 December: the four ways of finding the profile answered only when federation was on, in the photoblog, carousel and SMACKTALK kinds of site, and SMACKTHEMUP sites refused all four either way.

## 3. Direct fediverse addresses could return posts kept out of the fediverse (SS-1254)

**What was wrong.** The same audit found that two direct fediverse addresses for a post, including the version shown in a browser, could return posts the owner had excluded from federation, drafts and scheduled posts. The site's published post count for the fediverse also counted posts that were not shared.

**What is fixed.** Both direct addresses now refuse excluded, draft, scheduled and unsupported posts, and the published count matches what is actually shared. Fixed on 8 November (commit `dac2b6b15`), first released in 0.7.990D. Test: `federation-outbox-exclusions-regression.php`, 78 checks, PASS. Codex also checked it on the same isolated install on 28 December.

## 4. The backup tool could delete cloud backups (SS-1413)

**What was wrong.** A security review found that SMACK UP YOUR BACKUP, the desktop backup tool, held permission to delete backups from cloud storage. Anything that could drive the tool, by mistake or otherwise, could remove the off-site copies that exist to survive a disaster.

**What is fixed.** The tool is now write-only in the cloud. It cannot delete there, and its integrity check only reports. Fixed on 17 and 18 November (commits `09bccdf74` and `5acef293d`) in SMACK UP YOUR BACKUP 0.7.53, released on 18 November. The installed build on the owner's computer is 0.7.61. Test: the tool's own `test_ss1413_no_cloud_delete.py`, PASS.

## 5. The AI connection test ignored the owner's AI consent (SS-1844)

**What was wrong.** AI features in SnapSmack run only after the owner accepts their costs, and only during the period the owner has switched on. The button that tests an AI connection in Settings did not check either, so it could make a paid call when the owner had not agreed to one.

**What is fixed.** The connection test now follows the same consent and active period as every other AI feature, for saved and unsaved connection details alike. After accepting the costs, an owner can still test a new key before saving it. Fixed on 6 December (commit `5f93c4b4c`), first released in 0.7.1025D. Test: `ai-connection-window-regression.php`, PASS.

## 6. Photo details changed through a desktop key left no record (SS-1070)

**What was wrong.** A desktop tool holding a key limited to photo details could change those details, and nothing recorded the change. A mistaken or bulk edit could not be traced to the key that made it, and the previous values were gone, so it could not be undone.

**What is fixed.** Every such change is now recorded with the previous value and the key that made it, without storing the key itself. Repeating the same edit adds no new record. Fixed on 5 December (commit `e0861aab7`), first released in 0.7.1016D. Test: `gyss-metadata-edits-are-audited-regression.php`, PASS. Codex also checked it against a real local install on 28 December.

## 7. What owners should do

Update to stable SnapSmack 0.7.1053 or later, which carries the other five, and keep SMACK UP YOUR BACKUP at 0.7.53 or later.

## 8. Limits of this record

Each fix was checked by its test on a test install and by reading the code, and four were also proved by Codex on isolated local installs. None was re-watched on a live site for this record, and live mail delivery and live federation were not tested. We found no record of any of the six being used against a site, and we did not check sites' logs: NOT CHECKED.

<!-- ===== SNAPSMACK EOF ===== -->
