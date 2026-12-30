<!--
  SNAPSMACK_EOF_HEADER
  Last non-empty line of this file MUST be the canonical EOF marker for this
  file type: an HTML comment containing five equals, a space, the literal
  string SNAPSMACK EOF, a space, and five equals.
-->

# SECAUDIT 080C - Third addendum: the release key replacement and the SMACKBACK baseline fix

| Field | Value |
|---|---|
| Audit ID | 2026-12-30-080C, a third addendum to SECAUDIT 080 |
| Audit date | 2026-12-30, from the code on `dev` at `7ba76095d` |
| Tickets | SS-1281 (the part that shipped), SS-1282 (the part that shipped) |
| Status | FIXED AND SHIPPED in 0.7.992D and 0.7.993D (November). Both are in stable SnapSmack 0.7.1053. |
| Author | Claude Code, an AI agent, at the project manager's request |

## Summary: was I exposed, and what do I do?

Both of these follow from the exposure described in SECAUDIT 028, where a copy of a SMACK CENTRAL settings file was left where it could be downloaded. 028 describes that exposure and how it was contained. This record covers two fixes that shipped afterwards and were never written up. If your site runs stable SnapSmack **0.7.1053 or later**, both are on it.

| # | Fix | Severity | Who could do it | What they could get or break | Affected versions | Fixed in |
|---|---|---|---|---|---|---|
| 1 | The key that sites check releases against was replaced, and the way it is replaced was repaired (SS-1281) | High | Anyone holding a copy of the exposed file from SECAUDIT 028 | Sign a package that a site's updater would accept as a genuine SnapSmack release | Every version before 0.7.992D trusted the old key | 0.7.992D |
| 2 | SMACKBACK trusted any file that was present when it took its baseline, including a leaked secrets file (SS-1282) | Medium | Nobody: a plain fault | A leaked file stayed protected: deleting it set off a breach alert and locked the site | Earliest not known | 0.7.993D |

High means someone could make a site run code it did not choose. Medium means real harm to one site's privacy or availability, but not a takeover by an outsider. We found no record of a forged release, but we did not check sites' logs.

## 1. The key that sites check releases against was replaced, and the way it is replaced was repaired (SS-1281)

**What an owner would have seen.** Nothing. The release public key in `core/release-pubkey.php` changed in 0.7.992D.

**How it was found.** It followed from SECAUDIT 028, on 10 November: the private key that signs releases had been in the exposed file, so it had to be treated as known to others. When the owner went to replace it, the replacement form in SMACK CENTRAL did not work.

**What changed.** The form now reaches the code that handles it. It checks the exact text the owner signed offline, checks that the new public key matches the private key that will sign releases, uses the fleet's permanent root key as its anchor, and refuses an expired form. A mismatched or half-published replacement fails, and nothing is changed. The new public key ships in `core/release-pubkey.php`, `setup.php` and the updater. Commit `ade6bab4d`, 10 November.

**How it was proved.** `release-key-rotation-form-regression.php`, PASS on 30 December on dev `7ba76095d`.

**Not proved.** That every site in the field now trusts only the new key; that no package was signed with the old key by anyone else.

**What to do.** Update to stable 0.7.1053 or later. Install SnapSmack only from snapsmack.ca, and do not install a package that someone sends you.

## 2. SMACKBACK trusted any file that was present when it took its baseline (SS-1282)

**What an owner would have seen.** After deleting a stray file from the site's folder, a SMACKBACK breach alert for a missing file, and the site locked.

**How it was found.** In November, when removing a stray copy of the exposed file from SECAUDIT 028 took a site offline until the file was put back.

**What changed.** SMACKBACK has a list of file types that must never be on a public site: a stray `sc-config.php` at the top level, `.env`, `.pem`, `.key`, `.p12`, `.pfx`, `.bak` and backup folders. It never takes these into its baseline, and it removes them from any baseline that already holds them. If one is found, SMACKBACK reports it under its own heading without locking the site, and the admin REMOVE button can delete it. Commit `22e3364f`, 10 November.

**How it was proved.** `secaudit-028-smackback-forbidden-files-regression.php`, PASS on 30 December on dev `7ba76095d`.

**Not proved.** A live site with such a file present.

**What to do.** Update. Then open SMACKBACK: if it lists a file under the forbidden heading, remove it, and change any password or key that file held.

## Limits of this record

Each fix was checked by its test on 30 December and by reading the code. Neither was re-watched on a live site for this record. "Earliest not known" means neither git nor the ticket shows when the fault first appeared; we have not guessed. Logs: NOT CHECKED.

<!-- ===== SNAPSMACK EOF ===== -->
