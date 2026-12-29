<!--
  SNAPSMACK_EOF_HEADER
  Last non-empty line of this file MUST be the canonical EOF marker for this
  file type: an HTML comment containing five equals, a space, the literal
  string SNAPSMACK EOF, a space, and five equals.
-->

# SECAUDIT 076 - The two-factor step could sign someone in after a fleet login address had expired

| Field | Value |
|---|---|
| Audit ID | 2026-12-28-076 |
| Audit date | 2026-12-28, from the code on `dev` at `8a81091b0` |
| Component | Sign-in, the two-factor step (`smack-2fa-verify.php`) |
| Ticket | SS-1889 |
| Method | The fix was read in git and its test was run on 2026-12-28 against `dev` at `8a81091b0`. |
| Status | FIXED AND SHIPPED in 0.7.1039D (development, 11 December) and stable 0.7.1053 (25 December). |
| Author | Claude Code, an AI agent, at the project manager's request |

## 1. What was wrong

A site that belongs to a fleet has a private login address that its hub rotates. When that address expires, the site refuses to sign anyone in until the owner rotates it from the hub. That is the fleet login expiry.

Signing in with two-factor authentication happens in two steps: the password, then the code. Between the two, the site remembers who is part-way through. If that account's two-factor setting was removed in between, the code step had a shortcut, commented "Shouldn't happen", that simply signed the account in. The shortcut did not check the fleet login expiry. So on a fleet site whose login address had expired, an account in that position was signed in when every other way in was refused.

To reach the shortcut, an account's two-factor setting had to be removed after its password had been accepted and before its code was entered. We found no record of that happening. We did not check sites' logs: NOT CHECKED.

## 2. What is fixed

The shortcut now checks the fleet login expiry first. If the address has expired, it clears the part-way sign-in, shows the expiry notice without the private login address, and does not sign anyone in. If the account no longer exists at all, it sends the visitor back to the public sign-in address instead of failing. Gemini, an AI agent, wrote the fix (commit `375f3ecd1`, 10 December), and it was merged into dev on 10 December (`fd03e8b7a`).

Test: `tests/ss-1875-fleet-login-address-regression.php` runs a real web request through the two-factor step on a site whose fleet login address has expired, with the account's two-factor setting removed. It checks that the expiry notice is shown and that no session and no part-way sign-in remain. It passed, 21 of 21, on 2026-12-28. Muse reviewed the closure (Brain Trust 22252).

## 3. Why this record is late

On 11 December we reserved SECAUDIT 072 for "the audit waiting on 0.7.1039D" and did not record which audit that was. This fix is the likely one, but the record does not confirm it, so 072 stays recorded as unknown and is not reused. This audit was written on 28 December, after the project manager asked for every shipped security fix since 9 December to be written up.

## 4. What owners should do

Update to SnapSmack 0.7.1053 or later.

## 5. Limits of this record

The fix was checked by its test on a test install and by reading the code. It was not watched on a live fleet site, and how many sites have installed 0.7.1053 was not checked.

<!-- ===== SNAPSMACK EOF ===== -->
