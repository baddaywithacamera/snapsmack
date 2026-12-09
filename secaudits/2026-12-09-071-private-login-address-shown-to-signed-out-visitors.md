<!--
  SNAPSMACK_EOF_HEADER
  Last non-empty line of this file MUST be the canonical EOF marker for this
  file type: an HTML comment containing five equals, a space, the literal
  string SNAPSMACK EOF, a space, and five equals.
-->

# SECAUDIT 071 - The private login address was shown to visitors who were not signed in

| Field | Value |
|---|---|
| Audit ID | 2026-12-09-071 |
| Audit date | 2026-12-09 |
| Severity | HIGH |
| Component | The admin login gate, logout, the two-factor page, the password-reset page and the single-sign-on failure page |
| Read point | Introduced in SnapSmack 0.7.1015D (SS-1677, the private login address). Fixed in SnapSmack 0.7.1034D at `e92b64f9e`, released and pushed to the fleet on 2026-12-09. Ticket SS-1876. |
| Method | Source reading, then a measured test: a real database, a copy of the site and a real web server, with a private address chosen, every signed-out page requested with no cookie and the whole response searched for the address. The same test was run against the code before the fix as a control. After release, a read-only check of four live sites as a signed-out visitor. |
| Status | FIXED - shipped in SnapSmack 0.7.1034D. |
| Reporter | Claude Code, while designing a related feature (SS-1875) |

## 1. What was wrong

Since 0.7.1015D, every SnapSmack site can move its login page away from the shared address that every SnapSmack site has, to a private address only the owner knows. The point is simple: if an attacker cannot find the login page, they cannot start guessing at it.

That protection did not hold. Once an owner chose a private address, several pages that anyone can open without signing in handed that address back. A single request from a stranger was enough to read it. The pages were the admin login gate, logout, the two-factor page, the password-reset page and the single-sign-on failure page.

Passwords and two-factor codes were never exposed. Nobody could sign in because of this. What leaked was the address of the login page, which defeated the reason for choosing one.

We wrote this fault ourselves, in the same change that introduced the private address. It was not caught in review because the checks read the code and did not ask what a stranger actually receives.

## 2. Who was affected

Only sites whose owner had chosen a private login address. A site still using the shared address had nothing private to leak, and its behaviour has not changed.

No site in the owner's own fleet had chosen a private address: the owner confirmed on 2026-12-09 that he is waiting to set them from the hub. So no site in that fleet needs to change anything. On the same day, after the release, four of those sites were checked as a signed-out visitor; all four run 0.7.1034D and showed nothing but the shared login address.

## 3. What was fixed

Once a private address is chosen, no page tells it to a visitor who is not signed in:

- An admin page requested without a session now answers like any missing page, instead of sending the visitor to the login.
- Logout, the password-reset page and the single-sign-on failure page now send a signed-out visitor to the site's home page.
- The two-factor page, opened without a pending sign-in, answers like any missing page.
- The app sign-in and the app consent page keep working: they tell the visitor to sign in first, without naming the address.

Before an owner chooses a private address, nothing changes: the shared login address is public anyway.

The one place that still names the address is the recovery-code email, which goes only to the owner's own inbox.

## 4. What owners should do

If you chose a private login address before updating to 0.7.1034D, assume it may have been read, and choose a new one: Configuration, then CHANGE LOGIN ADDRESS under Login Address. It takes the same password and two-factor check as before. Bookmark the new address.

If you never chose one, there is nothing to change. We still recommend choosing one now that it stays private.

## 5. Evidence

- `tests/login-address-never-told-to-anonymous-http-regression.php` runs a real database and web server, chooses a random private address, requests 15 signed-out pages and an admin background request with no cookie, and searches each whole response, headers included. It passes 37 of 37 on the fixed code. Against the code before the fix it fails 11, finding the address on 8 pages.
- Both runs are recorded in `opaudits/evidence/1034D/`.
- The full test suite passed on the release commit before the release was tagged: the release tool runs every test file and refuses to tag if any fails, and it tagged 0.7.1034D.

## 6. Authorship and review

Claude Code found the fault, built the fix and the test, and tagged the release. Muse found the two-factor page independently while reviewing the related design, before the fix existed; Claude Code had already found it while writing the fix. Muse then reviewed the fix and confirmed all five pages closed before release. The project manager directed the release. Sean published it and pushed it to the fleet.

We also made a mistake while fixing it. The source code is public, and the description attached to the first copy of the fix described the affected pages before the release was out. Since then, the description of a security fix stays general until the fix has shipped.

## 7. Limits

- The live check covered four sites, none of which had a private address chosen, so the chosen-address case was proven on a test site, not on a live one.
- Apache's own address rules were not part of the test. The test site used a small router that copies the rules involved.
- An owner's full sign-in through the changed pages, with password and two-factor code, was not repeated on a live site.

<!-- ===== SNAPSMACK EOF ===== -->
