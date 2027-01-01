<!--
  SNAPSMACK_EOF_HEADER
  Last non-empty line of this file MUST be the canonical EOF marker for this
  file type: an HTML comment containing five equals, a space, the literal
  string SNAPSMACK EOF, a space, and five equals.
-->

# SECAUDIT Number Register

Authoritative index across **both** `secaudits/` (source markdown/PDFs) and `projects/snapsmack-ca/secaudits/` (published PDFs).

Numbers are **not strictly chronological** (for example, `064` is dated `2026-11-11` while `065` is dated `2026-11-08`). Below `070`, **`068` is the only genuinely free number** (`067` is used by the `SS-1368` audit).

## Numbered audits (`001`–`070`)

| Number | Status | Files / Notes |
|---|---|---|
| `001`–`003` | Used | Early codebase, contact-form, and installer audits |
| `004` | Used (reused) | `2026-04-26-004-suyb-security-audit.pdf` and `2026-08-07-004-closure-suyb-first-review.md` (same subject: audit and closure) |
| `005`–`020` | Used | Login, post-release, installer, SMACKBACK, hub, and push-it audits |
| `021`, `021A` | Used | Hub/spoke attack surface + addendum |
| `022`–`023` | Used | Canonical schema fetch hardening; Unzucker |
| `024`, `024A` | Used | SYBU/Unzucker + caption XSS addendum |
| `025`–`027` | Used | Skin JS boundary, installer constants, SMACKBACK cron verify gap |
| `028` | Used (**reused collision**) | `2026-06-20-028-package-dev-file-leak-and-smackback-blindspot.pdf` and `2026-11-10-028-sc-config-exposure-remediation-runbook.md` (different subjects, ~5 months apart) |
| `029`–`048` | Used | Auto-deletion, skin RCE, SMACKVERSE, SUYB, GYSS, FLKR, Pixelix, and release audits |
| `049` | Used (4-part), closed | Four `2026-08-17` files: `049-cms-compliance-and-image-handling.md`, `049-cms-compliance-standard.md`, `049-post-model-consumer-inventory.md`, `049-steps-forward.md` (the closing record, written 2026-12-25; it was `049-steps-forward-DRAFT.md` until then) |
| `050` | Used | `projects/snapsmack-ca/secaudits/2026-08-21-050-cms-architecture-assessment.pdf` |
| `051` | Used | `projects/snapsmack-ca/secaudits/2026-08-25-051-multisite-federation-and-snap-slapper.pdf` |
| `052`–`060` | Used | `llms.txt`, desktop duty-of-care, release dev-dir leak (`055`), Snap Slapper, codebase sweep, skin boundary (`059`, `060`) |
| `061` | Used | `projects/snapsmack-ca/secaudits/2026-10-19-061-fleet-enrollment-step-up-provenance.pdf` (branch `gemini/secaudit-061-hub-audit` tracks follow-up verification on `061` B+C, not a new number) |
| `062` | Used | `2026-10-21-062-upstream-php-emergency-infrastructure-assurance.md` |
| `063` | Used | `projects/snapsmack-ca/secaudits/2026-11-03-063-code-placement-boundary-review.pdf` |
| `064` | Used | `projects/snapsmack-ca/secaudits/2026-11-11-064-breach-response-api-write-gate.pdf` |
| `065` | Used | `projects/snapsmack-ca/secaudits/2026-11-08-065-injection-prepared-statement-sweep.pdf` |
| `066` | Used | `2026-11-17-066-api-key-generation-requires-step-up.md` |
| `067` | Used | `2026-12-25-067-recovery-kit-restore-database-only-and-unguarded.md` (SS-1368, Muse's 2026-11-15 recovery audit; partly fixed, open items named) |
| `068` | **Open** | **Only free number below `070`** |
| `069` | Used | `2026-11-17-069-step-up-attempt-budget-and-hq-device-expiry.md` |
| `070` | Used | `2026-11-28-070-1009d-to-1011d-updater-and-public-write-fixes.md` |
| `071` | Used | `2026-12-09-071-private-login-address-shown-to-signed-out-visitors.md` (SS-1876, fixed in 0.7.1034D) |
| `072` | **Unknown** | Reserved on 11 December 2026 for "the audit waiting on 0.7.1039D". We did not record which audit that was, and nothing in the repository, the tickets or the changelog says. Unconfirmed candidate: SS-1889 (two-factor sign-in under the fleet login expiry, fixed in 0.7.1039D). Recorded as unknown on 25 December 2026; the number is not reused. SS-1889 was written up as `076` on 28 December 2026; 072 stays unknown. |
| `073` | Used | `2026-12-11-073-iswa-database-password-in-public-history.md` (password rotated 2026-12-11; history left in place) |
| `074` | Used | `2026-12-27-074-yellow-alert-live-drill.md` (SS-1743, reviewed public cut) |
| `075` | Used | `2026-12-28-075-recovery-kit-and-backup-follow-ups.md` (SS-2056, SS-1426/1427/1431, SS-1306, SS-1948; follows 067) |
| `076` | Used | `2026-12-28-076-two-factor-step-and-fleet-login-expiry.md` (SS-1889, fixed in 0.7.1039D) |
| `077` | Used | `2026-12-28-077-central-network-alert-hardening.md` (SS-1927, SS-1929) |
| `078` | Used | `2026-12-28-078-installer-update-and-exposure-fixes.md` (SS-1078, SS-1154, SS-1627, SS-1158, SS-1083, SS-1170; shipped Oct-Dec, written up late) |
| `079` | Used | `2026-12-28-079-alerts-federation-backup-ai-and-key-fixes.md` (SS-1173, SS-1243, SS-1254, SS-1413, SS-1844, SS-1070; shipped Nov-Dec, written up late) |
| `080` | Used | `2026-12-29-080-fleet-install-federation-admin-and-post-fixes.md` (SS-1053, SS-1149, SS-1250, SS-1252, SS-1618, SS-1634, SS-1641; shipped Oct-Dec, written up late) |
| `080A` | Used | `2026-12-29-080A-addendum-join-key-cache-comments-credentials-and-log.md` (addendum to 080: SS-2038, SS-1911, SS-1635, SS-1087, PROX VOX log `eb5f1329d`; shipped Nov-Dec, written up late) |
| `080B` | Used | `2026-12-30-080B-addendum-installs-recovery-kit-fleet-keys-and-desktop-credentials.md` (second addendum to 080: SS-1084, SS-1075, SS-1076, SS-1101, SS-1424, SS-1412, SS-1016; shipped Oct-Nov, written up late) |
| `080C` | Used | `2026-12-30-080C-addendum-release-key-rotation-and-smackback-baseline.md` (third addendum to 080: shipped parts of SS-1281 and SS-1282, follow-ups to 028) |
| `081` | Used | `projects/snapsmack-ca/secaudits/2026-12-30-081-forum-moderation-log-and-master-key.pdf` (SS-1510; published PDF, mirrored from the live site at e774ccc69) |
| `082` | Used | `projects/snapsmack-ca/secaudits/2026-12-30-082-central-update-request-token.pdf` (SS-1741; published PDF, mirrored from the live site at e774ccc69) |
| `083` | Reserved | Held draft in the room, published when its fixes ship (SS-2198, SS-2195, SS-2196, SS-2168, SS-2162, SS-1055) |
| `084` | Reserved | Held draft in the room, published when its fixes ship (13 unreleased fixes) |
| `085` | Reserved | Held draft in the room, published when its change ships in a stable release |
| `086` | Reserved | Held draft, published when the last part of its fix is live |
| `087` | Reserved | Held draft, published when its fix ships |
| `088`+ | Open | Next available sequential SECAUDIT number |

## Unnumbered audits (outside the numbered sequence)

Four historical audits in `secaudits/` carry no sequence number; why is not recorded:
- `2026-06-05-0.7.209-review.pdf`
- `2026-06-15-mesh-roster-key-broadcast.pdf`
- `2026-06-25-son-of-a-batch.pdf`
- `2026-06-27-csrf-closure-sweep.pdf`

<!-- ===== SNAPSMACK EOF ===== -->
