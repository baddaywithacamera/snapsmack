<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/core/version-series.php';  // Epoch-aware since the 1033D re-baseline (PM room 15217): 1:0.9.0 is newer than 2.1.33.

$manifestPath = __DIR__ . '/../skins/impact-printer/manifest.json';
$manifest = json_decode((string)file_get_contents($manifestPath), true, 512, JSON_THROW_ON_ERROR);
$handles = $manifest['require_scripts'] ?? [];

// 2.1.10 is the release the columns repair landed in, so it is the FLOOR,
// not the answer. Pinned to equality this failed on 2.1.11 and every version
// after it, which cost the real check below its voice for four releases.
if (snap_compare_release_versions(snap_release_version_with_epoch($manifest), '2.1.10', '<')) {
    fwrite(STDERR, "FAIL: IMPACT PRINTER must carry the columns repair, released in 2.1.10.\n");
    exit(1);
}

if (!is_array($handles) || !in_array('smack-columns', $handles, true)) {
    fwrite(STDERR, "FAIL: IMPACT PRINTER does not declare the shared columns component.\n");
    exit(1);
}

echo "PASS: IMPACT PRINTER " . $manifest['version'] . " loads the shared columns component.\n";
// ===== SNAPSMACK EOF =====
