<?php
/**
 * SMACK CENTRAL — which paths may never reach a core release ZIP.
 *
 * Split out of sc-release.php (SS-1784) so the rules can be EXECUTED by a
 * test: sc-release.php itself cannot be loaded outside SMACK CENTRAL (it
 * needs the signing key, the session and the auth layer at load time).
 * Function and constant definitions only; nothing runs on include.
 *
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 */

/**
 * PNGs that are RUNTIME files outside the assets/ and skins/ rails, named one
 * by one. Every other PNG outside those rails is treated as review evidence
 * and refuses the build (b987bd2d). Add a path here only for a file a shipped
 * page actually serves, and name it exactly: no folders, no patterns.
 *
 * (SS-1784 added tp-admin/tp-logo.png; SS-1788 removed it with tp-admin/.)
 */
const SC_RELEASE_RUNTIME_PNGS = [
    // Empty. tp-admin/tp-logo.png was here (SS-1784) until SS-1788 moved
    // TURDPRESS out of core into STANLEY; the logo now ships inside the skin,
    // on the skins/ rail, and needs no exception.
];

/** Review captures are never runtime files, even when nested. */
function sc_is_release_evidence_path(string $path): bool {
    return preg_match('~(?:^|/)(?:_review|_continuity|tests|evidence|captures|[^/]+-captures)/~i', $path) === 1;
}

/**
 * The ZIP-boundary rule: true when this path must refuse the build.
 * An evidence directory anywhere, or a PNG outside assets/ and skins/ that is
 * not one of the named runtime PNGs above.
 */
function sc_release_zip_path_is_evidence(string $zrel): bool {
    if (sc_is_release_evidence_path($zrel)) return true;
    if (strtolower(pathinfo($zrel, PATHINFO_EXTENSION)) !== 'png') return false;
    if (str_starts_with($zrel, 'assets/') || str_starts_with($zrel, 'skins/')) return false;
    return !in_array($zrel, SC_RELEASE_RUNTIME_PNGS, true);
}
// ===== SNAPSMACK EOF =====
