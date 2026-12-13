<!--
  SNAPSMACK_EOF_HEADER
  Last non-empty line of this file MUST be the canonical EOF marker for this
  file type: an HTML comment containing five equals, a space, the literal
  string SNAPSMACK EOF, a space, and five equals.
-->

# SECAUDIT 070 - 1009D to 1011D updater, alert deduplication, and public write protections

| Field | Value |
|---|---|
| Audit ID | 2026-11-28-070 |
| Audit date | 2026-11-28. Release status revised 2026-12-13. |
| Severity | HIGH |
| Components | `core/updater.php`, `smack-update.php`, `smackback`, `process-like.php`, `password-reset.php`, `smack-central/sc-release.php` |
| Read point | Fixes merged into `Github/dev` (`153b44b5`, `3c32563b`, `dec45a06`, `d9e3560b`, `a1b9f2b7`, `9d41eb4c`) across SNAPSMACK `0.7.1009D`–`0.7.1011D`. |
| Method | The public SNAPSMACK security-audit method: read-only source inspection, independent review, executed regressions where available, in-place loopback upgrade verification against prior shipped archives, and explicit separation of source, build, and live evidence. No live exploit was used. |
| Status | **Shipped in 0.7.1009D and retained in 0.7.1010D:** updater signature and compatibility repairs, plus alert deduplication. **Shipped in signed 0.7.1011D:** public form protections and cleanup of the original review-file inventory. The actual 0.7.1011D ZIP still included review files. The retained published 0.7.1012D archive contains none. |
| Reporters | Sean McCormick and Codex |
| AI authorship | Codex revised this report using the release records. Muse independently reviewed the original fixes. |

## 1. Findings

Across `0.7.1009D` through `0.7.1011D`, independent audits and fleet incidents identified five security and integrity gaps:

1. **Deferred updater signature fail-open (SECAUDIT-047):** When signature verification was deferred or missing a key, the updater path could accept an unverified payload instead of failing closed.
2. **Legacy `constants.php` trap (`0.7.1007D` -> `0.7.1008D`):** Protected `core/constants.php` on existing installs lacked newly added symbols, breaking in-place updater execution on 24 of 27 spokes.
3. **SMACKBACK breach-alert amplification:** Active breach conditions could trigger repeated alert emails instead of one alert per active breach.
4. **Public write CSRF / token-issuance defects (SS-1385, SS-1603):** `process-like.php` (`aaa9c970` / `ad272e83`) and `password-reset.php` (`d9e3560b`, SS-1603) had token-issuer or token-validation mismatches that either bypassed protection or refused legitimate requests.
5. **Release artifact boundary (`_review/`):** Release tags (`v0.7.1009D` / `v0.7.1010D`) held **79** files under `_review/` and **76 shipped** in the release zips (~6.7 MB of image captures); the 3 JSON files (`_review/alfred-launch-readiness/old-hitchcock/results.json` [6,406 B], `_review/onyx-1024-overflow/after-measurements.json` [1,929 B], `_review/ss1563-navigation-current/results.json` [212,699 B]) were in the git tags only and absent from the shipped zips.

## 2. Fixes verified

- **Updater signature fail-closed & legacy compatibility (`3c32563b`, `e78dc49b`, `05e269d5`, `153b44b5`, `0.7.1009D`):** Deferred updater verification now fails closed on missing or invalid signatures, and updater checks no longer depend on newly added helpers inside protected `core/constants.php`.
- **SMACKBACK breach-alert deduplication (`35d5df95` / `3672e364`, `0.7.1009D`):** Alert dispatch records active breach state and sends one alert per active breach episode.
- **Public write CSRF & reset token issuance (`aaa9c970`, `ad272e83`, `dec45a06`, `d9e3560b`, `0.7.1011D`):** Rebuilt like/write CSRF token issuance and validation on `process-like.php` so tokens are bound to an issuer and verified consistently; `password-reset.php` now issues the CSRF token it requires on submission.
- **Release boundary & finalizer cleanup (`b987bd2d`, `363b5f62`, `a1b9f2b7`, `bd89c13b`, `9d41eb4c`, `0.7.1011D`):** `smack-central/sc-release.php` excludes `_review`, `tests/evidence`, `*-captures`, and `_continuity` and enforces pre-build size comparison; `core/shipped-review-cleanup.php` (`363b5f62` + `bd89c13b`) removes all 79 `_review/` entries (the 76 shipped captures plus the 3 tag-only JSONs) when on-disk SHA-256 hashes match the `1009D`/`1010D` blobs.

## 3. Regression and review evidence

- Focused regressions for SECAUDIT-047, SS-1385, SS-1603, SMACKBACK alert deduplication, and `updater-installer-cleanup-regression.php` passed independent Muse review prior to merge into `Github/dev`.
- Loopback signed-updater receipts from both `0.7.1009D` and `0.7.1010D` archives into provisional `0.7.1011D` passed HTTP 200 finalization, SMACKBACK clean state, pre-update backup creation, and complete `_review/` removal while preserving local files.

## 4. Published archive readback

- The retained 0.7.1011D manifest names release commit `b75f2bfce86ad0a3a5e29cf4060cae8a4282db56`. The archived ZIP matches SHA-256 `11bc538e8c3aa7ec555b60824abb77311e0fa586214dd822e51873cc56ccf3cf`, and its Ed25519 signature verifies with the pinned release key. The two public form files and the cleanup file match the tagged source.
- The signed 0.7.1011D ZIP contains 82 review files: the original 76 shipped captures and six additional scroll-dock captures. Its cleanup covers the original 79-file source inventory. The archive contents show that the packager boundary had not taken effect at publication.
- The retained published 0.7.1012D ZIP contains no `_review/` paths. The 0.7.1012D cleanup inventory includes those six additional captures. This revision inspected the retained archive and source. A separate 0.7.1012D signature recheck and a fleet-wide installed cleanup check were not performed.

## 5. Remaining boundary

- Any spoke still stranded on `0.7.1007D` cannot self-update until its missing helper is restored once during the owner's live maintenance window.
- Site-by-site rollout and recovery on installs still pinned to releases before these fixes remain unchecked in this revision.

<!-- ===== SNAPSMACK EOF ===== -->
