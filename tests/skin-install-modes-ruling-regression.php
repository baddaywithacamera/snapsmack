<?php
/**
 * SS-1081: the install modes Sean has ruled, as the manifests declare them.
 *
 * Sean (PM 779/781): the nine below "are all SMACKONEOUT skins. Mode 1.0" and
 * "should all declare as Install Mode 1.0, SMACKONEOUT." That ruling was never
 * applied; nine manifests had no modes at all (Codex 13297). Sean, 5 Dec 2026
 * (room 13294): "photogram is the default mobile skin for all gramofsmack and
 * smackoneout installs. telegram is the default mobile skin for smacktalk
 * installs."
 *
 * The manifest tokens are the ones the installer and activation code already
 * read (Codex 13302): SMACKONEOUT = "photoblog", GRAMOFSMACK = "carousel",
 * SMACKTALK = "smacktalk".
 *
 * NOT pinned here, on purpose: RATIONAL GEO and SLICKR (no ruling yet).
 *
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 */

$root = dirname(__DIR__);
$expect = [
    '52-card-pickup'   => ['photoblog'],
    'chaplin'          => ['photoblog'],
    'galleria'         => ['photoblog'],
    'glide'            => ['photoblog'],
    'hip-to-be-square' => ['photoblog'],
    'impact-printer'   => ['photoblog'],
    'scroll'           => ['photoblog'],
    'show-n-tell'      => ['photoblog'],
    'true-grit'        => ['photoblog'],   // 0.7.35, with the SS-1182 dock opt-in (PM 13331)
    'photogram'        => ['photoblog', 'carousel'],
    'telegram'         => ['smacktalk'],
];
$fail = 0;
foreach ($expect as $slug => $modes) {
    $m = json_decode((string)@file_get_contents("$root/skins/$slug/manifest.json"), true);
    $got = is_array($m) ? ($m['modes'] ?? null) : null;
    $ok = $got === $modes;
    echo ($ok ? '  PASS  ' : '  FAIL  ') . "$slug declares modes " . json_encode($modes)
        . ($ok ? '' : '   saw: ' . json_encode($got)) . "\n";
    if (!$ok) $fail++;
}
// The two mobile defaults stay phone-only, so activation never treats them
// as a desktop skin for either mode.
foreach (['photogram', 'telegram'] as $slug) {
    $m = json_decode((string)@file_get_contents("$root/skins/$slug/manifest.json"), true);
    $ok = !empty($m['features']['mobile_only']);
    echo ($ok ? '  PASS  ' : '  FAIL  ') . "$slug is still marked mobile_only\n";
    if (!$ok) $fail++;
}
echo $fail ? "FAIL ($fail)\n" : "PASS: install modes match Sean's rulings.\n";
exit($fail ? 1 : 0);
// ===== SNAPSMACK EOF =====
