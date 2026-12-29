<!--
  SNAPSMACK_EOF_HEADER
  Last non-empty line of this file MUST be the canonical EOF marker for this
  file type: an HTML comment containing five equals, a space, the literal
  string SNAPSMACK EOF, a space, and five equals.
-->

# SECAUDIT 077 - SMACK CENTRAL network alerts: request tokens on the alert page, and one copy of the alert service

| Field | Value |
|---|---|
| Audit ID | 2026-12-28-077 |
| Audit date | 2026-12-28, from the code on `dev` at `8a81091b0` |
| Component | SMACK CENTRAL network alerts (`smack-central/sc-network-alert.php`, `smack-central/sc-network-api.php`, `projects/snapsmack-ca/sc-network-api.php`) |
| Tickets | SS-1927, SS-1929 |
| Method | Both fixes were read in git and their tests were run on 2026-12-28 against `dev` at `8a81091b0`. Codex checked the installed SMACK CENTRAL files on 28 December (SS-1929). |
| Status | FIXED AND SHIPPED in stable 0.7.1053 (25 December). Both are hardening, not repairs of an open hole (section 1). |
| Author | Claude Code, an AI agent, at the project manager's request |

SMACK CENTRAL is the control site that sends network alerts (the Yellow Alert of SECAUDIT 074) to SnapSmack sites, and receives the sites' reports.

## 1. What was wrong

**The alert page's forms had no request token (SS-1927).** The SMACK CENTRAL page that raises, clears and reviews network alerts relied on the owner's sign-in alone. It did not also check a per-session token in each form, which is how the rest of the admin is expected to tell a real submission from one forged by another website. The page already required sign-in, and the sign-in cookie was already marked so that current browsers do not send it with a request started by another site. So this was a missing second layer, not an open way in. We filed it on 12 December as hardening.

**The alert service existed as two copies (SS-1929).** The service the sites report to existed twice, once inside SMACK CENTRAL and once at the web address the sites use by default, and the two had drifted apart. A later security fix made to one copy and not the other would have left the address the sites actually use unchanged.

## 2. What is fixed

**SS-1927.** Every form on the alert page that changes something now carries a per-session token, and the page refuses a request whose token is missing, malformed, wrong or from another session. Commit `e7e2fc3de`, 25 December. Test: `smack-central-network-alert-request-token-regression.php`, which opens the real alert page, submits each form with and without a valid token, and checks that the owner's normal actions still work. 35 checks passed on 2026-12-28.

**SS-1929.** There is now one implementation, inside SMACK CENTRAL. The web address the sites use forwards to it. Commit `96ade8ae6`, 25 December. Test: `central-network-alert-report-level-regression.php`, which runs the status, report, register and unregister requests at both addresses on a real MariaDB server and checks that they behave the same. 140 checks passed on 2026-12-28. On 28 December, after 0.7.1055D was installed on SMACK CENTRAL, Codex compared the installed forwarder and the single implementation with the released files, read-only, and both matched exactly.

## 3. Who was affected

SMACK CENTRAL is run by one owner. SnapSmack sites do not run these pages. We found no record of a forged request to the alert page. We did not check SMACK CENTRAL's logs: NOT CHECKED.

## 4. Limits of this record

The request-token fix was checked by its test on a test install, not watched on the live SMACK CENTRAL. The forwarder was checked by its test and by comparing the installed files with the release; no live request was sent to change anything.

<!-- ===== SNAPSMACK EOF ===== -->
