<!-- SNAPSMACK_EOF_HEADER: Last non-empty line must be the canonical SNAPSMACK EOF marker. -->

# OPAUDIT 045 · Different wording for the same post update

On November 30, Sean reported that the SMACKTALK editor called the update action “UPDATE TRANSMISSION,” while SMACKONEOUT called it “FIX UP YOUR @#$% UP.” His screenshot showed the SMACKONEOUT wording. He requested that the existing-post action use that wording across the three modes.

The earliest reachable addition of the SMACKTALK wording is `131c4aeb` on April 25, 2026, in the 0.7.22 security-hardening commit that added the editor. It sets one label for editing and another for composing. No approval or ticket for separate wording was found. The SMACKTALK history checked contains no earlier use of the requested update wording.

The SMACKTALK edit label now matches SMACKONEOUT and GRAMOFSMACK. The three render the same green `master-update-btn` in the Midnight Lime admin theme. The width follows the containing editor column. New-post labels are “SMACK THAT @#$% UP!” (SMACKONEOUT), “PUBLISH POST” (GRAMOFSMACK) and “TRANSMIT” (SMACKTALK). The separate static-page editor uses “COMMIT TO DATABASE.”

The candidate passed a Chromium check at 1920 px against all three actual editor routes on a local database fixture. This captures the rendered controls without submitting any post. Live deployment and acceptance are pending.

<!-- ===== SNAPSMACK EOF ===== -->
