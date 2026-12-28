<?php
declare(strict_types=1);
/**
 * SS-1012. Owner's explicit Playfair Display (true-grit) and Libre Baskerville
 * (galleria) choices survive snapsmack_apply_skin_settings() when confirmed by
 * smack-skin.php, while unconfirmed historical leaked rows still recover the
 * skin's manifest default.
 *
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 */

$root = dirname(__DIR__);
require_once $root . '/core/skin-settings.php';

$fails = 0;
$check = static function (string $what, bool $ok) use (&$fails): void {
    if (!$ok) $fails++;
    echo ($ok ? 'PASS ' : 'FAIL ') . $what . "\n";
};

// 1. Unconfirmed historical leak rows still recover manifest defaults.
$histGrit = ['true-grit__header_font_family' => 'Playfair Display'];
snapsmack_apply_skin_settings($histGrit, 'true-grit');
$check('unconfirmed true-grit leak recovers Raleway', ($histGrit['header_font_family'] ?? null) === 'Raleway');

$histGal = ['galleria__htbs_title_font' => 'Libre Baskerville'];
snapsmack_apply_skin_settings($histGal, 'galleria');
$check('unconfirmed galleria leak recovers Georgia', ($histGal['htbs_title_font'] ?? null) === 'Georgia');

// 2. Confirmed owner choices are preserved across fresh loads.
$confGrit = [
    'true-grit__header_font_family' => 'Playfair Display',
    'true-grit__header_font_family__confirmed' => '1',
];
snapsmack_apply_skin_settings($confGrit, 'true-grit');
$check('confirmed true-grit Playfair Display is preserved', ($confGrit['header_font_family'] ?? null) === 'Playfair Display');

$confGal = [
    'galleria__htbs_title_font' => 'Libre Baskerville',
    'galleria__htbs_title_font__confirmed' => '1',
];
snapsmack_apply_skin_settings($confGal, 'galleria');
$check('confirmed galleria Libre Baskerville is preserved', ($confGal['htbs_title_font'] ?? null) === 'Libre Baskerville');

// 3. Bare cross-skin leak cannot bleed into another skin.
$bleed = ['header_font_family' => 'Playfair Display'];
snapsmack_apply_skin_settings($bleed, 'true-grit');
$check('bare header_font_family does not leak into true-grit', ($bleed['header_font_family'] ?? null) === 'Raleway');

// 4. smack-skin.php writes the __confirmed marker on Customize save.
$smackSkin = (string)file_get_contents($root . '/smack-skin.php');
$check('smack-skin.php writes __confirmed marker for true-grit and galleria',
    str_contains($smackSkin, "\$confirmed_key = \$scoped_key . '__confirmed';"));

exit($fails > 0 ? 1 : 0);
// ===== SNAPSMACK EOF =====
