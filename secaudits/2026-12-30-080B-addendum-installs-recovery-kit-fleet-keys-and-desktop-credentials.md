<!--
  SNAPSMACK_EOF_HEADER
  Last non-empty line of this file MUST be the canonical EOF marker for this
  file type: an HTML comment containing five equals, a space, the literal
  string SNAPSMACK EOF, a space, and five equals.
-->

# SECAUDIT 080B - Second addendum: seven older shipped fixes we never wrote up

| Field | Value |
|---|---|
| Audit ID | 2026-12-30-080B, a second addendum to SECAUDIT 080 |
| Audit date | 2026-12-30, from the code on `dev` at `7ba76095d` |
| Tickets | SS-1084, SS-1075, SS-1076, SS-1101, SS-1424, SS-1412, SS-1016 |
| Status | FIXED AND SHIPPED, between 0.7.963D (October) and 0.7.999D (November). All seven are in stable SnapSmack 0.7.1053. |
| Author | Claude Code, an AI agent, at the project manager's request |

## Summary: was I exposed, and what do I do?

If your site runs stable SnapSmack **0.7.1053 or later**, all of these are fixed on it. Sections 1 to 3 matter mostly to sites installed before November with the one-file installer. We found no record of any of these being used against a site, but we did not check sites' logs.

| # | Fix | Severity | Who could do it | What they could get or break | Affected versions | Fixed in |
|---|---|---|---|---|---|---|
| 1 | The one-file installer could only install an old stable build (SS-1075) | Medium | Nobody: a plain fault | A new site started on 0.7.670, which lacked many later security fixes | The one-file installer before 0.7.974D | 0.7.974D; stable feed moved to 0.7.975 on 2 November |
| 2 | A new site was never told which update line it came from (SS-1076) | Medium | Nobody: a plain fault | A site installed from a development build was offered only stable updates, so it could miss fixes | Earliest not known | 0.7.974D |
| 3 | The one-file installer skipped the signature check when a server lacked one library (SS-1101) | Medium | Someone able to tamper with the download on its way to the server | Install code that SnapSmack never signed; the checksum alone came from the same place | Earliest not known | 0.7.974D; stable 0.7.975 |
| 4 | A Recovery Kit file carried the keys that connect a site to its hub (SS-1412) | Medium | Anyone who got hold of a site's Recovery Kit file | The site's fleet keys, letting them act as the hub towards that site | Earliest not known | 0.7.999D |
| 5 | A placeholder left by a Recovery Kit restore could be used as a fleet key in different capitals (SS-1424) | Medium | Anyone who knew the placeholder text, on a restored site whose database ignores capitals | Reach the site's fleet functions as if they were its hub | Earliest not known | 0.7.999D |
| 6 | A COLD SNAP view switch could erase stored passwords and keys (SS-1084) | Medium (data loss) | Nobody: a plain fault, when the sealed store could not be reached | The owner's stored site password, API key and SMACKPRESS key in COLD SNAP | Earliest not known | 0.7.974D |
| 7 | Site settings for page features were written into the page as script, which the site's own security rules blocked (SS-1016) | Low | Nobody: a plain fault | Calendar, lightbox and similar settings silently ignored | Earliest not known | 0.7.963D |

Medium means real harm to one site's content, privacy or settings, but not a takeover by an outsider. Low means an inconvenience the owner could see. Sections 4 and 5 are the two where a key could reach the wrong hands; both needed something an outsider does not normally have (the site's Recovery Kit file, or a restored site with a particular database setting).

## Why this addendum exists

The owner asked on 29 December whether the gap in security write-ups went back before December. It did. Every ticket marked as a security issue and closed before 1 December was checked against every published SECAUDIT, by number and by subject. Seven of the nine had none. Six of those seven are here; the seventh concerns a published record, and how to record it without repeating its subject is awaiting a decision. The seventh section here is SS-1016, found on 29 December to have shipped in October without a write-up. These are published late, and this record says so.

## 1. The one-file installer could only install an old stable build (SS-1075)

**What an owner would have seen.** A new site installed with the one-file installer (setup.php) reporting version 0.7.670, months older than the development line.

**How it was found.** By Claude Code on 30 October.

**What changed.** The one-file installer can install the development line as well, says which line it is installing, and refuses a feed that is out of date. On 2 November the stable feed itself moved from 0.7.670 to 0.7.975. Commit `e53d5d5c2`, 30 October.

**How it was proved.** `bootstrap-can-install-the-dev-channel.php`, PASS on 30 December. The 0.7.975 stable package was downloaded and its signature checked on 2 November.

**Not proved.** A fresh install from the one-file installer on a live host.

**What to do.** Update. A site still on 0.7.670 should be updated to the current stable release.

## 2. A new site was never told which update line it came from (SS-1076)

**What an owner would have seen.** A site installed from a development build that stopped being offered development updates, unless the owner changed the update line by hand.

**How it was found.** By Claude Code on 30 October.

**What changed.** A fresh install now records the update line it was installed from. Commit `44ad528b0`, 30 October.

**How it was proved.** `install-records-its-update-track.php`, PASS on 30 December.

**Not proved.** A live install.

**What to do.** Check Settings for your site's update line, and set it to the line you want.

## 3. The one-file installer skipped the signature check when a server lacked one library (SS-1101)

**What an owner would have seen.** Nothing. The installer checked the download's checksum, then quietly skipped checking its signature when the server's PHP had no sodium library, and installed anyway.

**How it was found.** By Claude Code on 30 October.

**What changed.** The installer now refuses before downloading anything if it cannot check the signature, names the reason, and stops offering the Install button. Installing by hand from a downloaded package is still possible. In the development line from 0.7.974D; in stable 0.7.975, released on 2 November.

**How it was proved.** `bootstrap-signature-refusal-regression.php`, PASS on 30 December. The published 0.7.975 package's installer was checked byte for byte against the tested file on 2 November.

**Not proved.** A host without sodium, live.

**What to do.** Update. This affected only new installs made with the one-file installer, not existing sites or the in-admin updater.

## 4. A Recovery Kit file carried the keys that connect a site to its hub (SS-1412)

**What an owner would have seen.** Nothing. A Recovery Kit, the site's own backup file, held the secret keys the site and its hub use to talk to each other.

**How it was found.** In a security review recorded by Codex on 17 November.

**What changed.** Every one of those keys is now blanked when a Recovery Kit is made. Commit `3d7e0f3c2`, 18 November.

**How it was proved.** `recovery-kit-redacts-every-node-key-regression.php`, PASS on 30 December: all three secret key columns are blanked.

**Not proved.** Recovery Kits made on live sites before the fix.

**What to do.** Update. Treat any Recovery Kit made before 0.7.999D as holding fleet keys: keep it safe, and if one may have been seen by anyone else, remove that site from the hub and join it again so new keys are made.

## 5. A placeholder left by a Recovery Kit restore could be used as a fleet key in different capitals (SS-1424)

**What an owner would have seen.** Nothing.

**How it was found.** By Claude Code on 18 November.

**What changed.** After a restore, fleet keys are replaced by a fixed placeholder. The guard that refuses the placeholder as a key compared it exactly, while some databases ignore capitals when comparing. The guard now refuses the placeholder in any capitals and with surrounding spaces, and real keys still work. Commit `86bda70f`, 18 November.

**How it was proved.** `fleet-marker-guard-rejects-case-variants-regression.php`, PASS on 30 December.

**Not proved.** A live database that ignores capitals.

**What to do.** Update. If a site was restored from a Recovery Kit before 0.7.999D and is in a fleet, remove it from the hub and join it again.

## 6. A COLD SNAP view switch could erase stored passwords and keys (SS-1084)

**What an owner would have seen.** COLD SNAP suddenly unable to reach a site after a view option was changed, because its stored password and keys had been blanked.

**How it was found.** By Claude Code on 30 October, by running the case against a scratch configuration.

**What changed.** When the sealed store cannot be read, an empty value no longer replaces a stored one. A stored password or key changes only when the owner changes it. Commit `d4e1df794`, 30 October.

**How it was proved.** COLD SNAP's `test_config_credentials_survive.py`, 16 checks, PASS on 30 December, with the store made unreachable.

**Not proved.** The installed COLD SNAP on the owner's computer.

**What to do.** Update COLD SNAP. If it stopped reaching a site before 0.7.974D, enter that site's password and keys again.

## 7. Site settings for page features were written into the page as script, which the site's own security rules blocked (SS-1016)

**What an owner would have seen.** Calendar, lightbox and similar settings that had no effect on the public pages.

**How it was found.** By Claude Code on 27 October.

**What changed.** The settings are written into the page as inert data and read by a separate script from the site itself, which the site's security rules allow. Text in the settings can no longer run as script. Commit `8de556231`, 27 October.

**How it was proved.** `engine-config-csp-browser.cjs` in a real browser under the site's own security rules, and `strict-pages-get-owner-settings-regression.php`, 17 checks, both PASS in the full test run on 30 December.

**Not proved.** A live site with a signed-in settings change.

**What to do.** Update.

## Limits of this record

Each fix was checked by its test on 30 December and by reading the code. None was re-watched on a live site for this record. "Earliest not known" means neither git nor the ticket shows when the fault first appeared; we have not guessed. The ticket record begins in late October 2026; fixes from before that were written up in the numbered audits 001 to 065, and whether any of those fixes lacks a write-up was not checked here. We found no record of any of these being used against a site, and we did not check sites' logs: NOT CHECKED.

<!-- ===== SNAPSMACK EOF ===== -->
