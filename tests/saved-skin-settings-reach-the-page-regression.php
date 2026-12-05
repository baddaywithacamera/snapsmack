<?php
declare(strict_types=1);

// SNAPSMACK_EOF_HEADER
// Last non-empty line must be: // ===== SNAPSMACK EOF =====

/**
 * SS-1802 and SS-1012: a skin setting the owner saves must be the one the page
 * reads.
 *
 * SS-1802 (Codex 13112): Solo Image Appearance stored the skin's solo controls
 * as BARE keys. snapsmack_apply_skin_settings() restores the manifest default
 * over any bare key without a scoped copy, so on GALLERIA, HIP TO BE SQUARE,
 * INSTANT CAMERA, SCROLL and SLICKR the save reloaded fine and changed nothing.
 *
 * SS-1012 (Codex 13102): the font-leak repair discarded a scoped
 * 'Libre Baskerville' on GALLERIA and 'Playfair Display' on TRUE GRIT even
 * when the owner had just chosen them.
 *
 * Executed: the real row builder the Solo page uses, then the real overlay the
 * public page and the CSS compiler use, against each skin's real manifest.
 */

$root = dirname(__DIR__);
if (!defined('BASE_URL')) define('BASE_URL', '/');
require_once $root . '/core/skin-settings.php';
require_once $root . '/core/skin-presentation.php';

$fail = 0;
$check = static function (bool $ok, string $what) use (&$fail): void {
    echo ($ok ? 'PASS ' : 'FAIL ') . $what . "\n";
    if (!$ok) $fail++;
};
$solo = static function (string $skin) use ($root): array {
    $m = json_decode((string)file_get_contents($root . '/skins/' . $skin . '/manifest.json'), true);
    $out = [];
    foreach (($m['options'] ?? []) as $k => $o) if (is_array($o) && ($o['admin_page'] ?? 'skin') === 'solo') $out[$k] = $o;
    return $out;
};
// Store rows the way the page's INSERT ... ON DUPLICATE KEY UPDATE does, then
// read the page's view of them.
$store = static function (array $rows, array $db = []): array {
    foreach ($rows as [$k, $v]) $db[(string)$k] = (string)$v;
    return $db;
};
$view = static function (array $db, string $skin): array {
    snapsmack_apply_skin_settings($db, $skin);
    return $db;
};

// --- SS-1802: one solo control per skin Codex measured -----------------------
$cases = [
    ['galleria', 'htbs_show_filmstrip', '0'],
    ['hip-to-be-square', 'htbs_show_filmstrip', '0'],
    ['instant-camera', 'ic_solo_bg_color', '#d8e8f5'],
    ['scroll', 'scroll_solo_text_width', '1100'],
    ['slickr', 'solo_bg_color', '#d8e8f5'],
];
foreach ($cases as [$skin, $key, $choice]) {
    $opts = $solo($skin);
    $check(isset($opts[$key]), "{$skin}: {$key} is a solo control in its manifest");
    $posted = [$key => $choice, 'exif_display_enabled' => '0'];
    $db = $store(snapsmack_solo_appearance_rows($posted, $skin, $opts));
    $check(array_key_exists($skin . '__' . $key, $db) && !array_key_exists($key, $db),
        "{$skin}: the solo control is stored scoped, {$skin}__{$key}");
    $check(($db['exif_display_enabled'] ?? null) === '0' && !array_key_exists($skin . '__exif_display_enabled', $db),
        "{$skin}: the site-wide EXIF setting on the same form stays bare");
    $check(($view($db, $skin)[$key] ?? null) === $choice,
        "THE FAULT, {$skin}: the page reads the saved {$key} = {$choice}");
    // The old bare store, for contrast: the page shows the default.
    $old = $view([$key => $choice], $skin);
    $check(($old[$key] ?? null) !== $choice, "{$skin}: stored bare (the old way) the page ignored it ("
        . var_export($old[$key] ?? null, true) . ')');
}

// Clamped like Smooth Your Skin, and a font size goes with its font.
$scrollOpts = $solo('scroll');
$db = $store(snapsmack_solo_appearance_rows(['scroll_image_pad' => '999', 'scroll_header_font' => 'Raleway',
    'scroll_header_font_size' => '1.4'], 'scroll', $scrollOpts));
$check(($db['scroll__scroll_image_pad'] ?? null) === '160', 'a numeric solo control is clamped to its manifest max on save');
$check(($db['scroll__scroll_header_font_size'] ?? null) === '1.4' && !array_key_exists('scroll_header_font_size', $db),
    'a font control\'s size companion is stored scoped with it');
$check(($view($db, 'scroll')['scroll_header_font_size'] ?? null) === '1.4', 'and the page reads the size');

// JIVE TURKEY passed before (jt_ legacy prefix) and still does.
$jtOpts = $solo('jive-turkey');
$db = $store(snapsmack_solo_appearance_rows(['jt_solo_scrim_opacity' => '40'], 'jive-turkey', $jtOpts));
$check(($view($db, 'jive-turkey')['jt_solo_scrim_opacity'] ?? null) === '40', 'JIVE TURKEY still reads its saved solo control');
// A legacy bare jt_ value is still honoured when nothing scoped exists.
$check(($view(['jt_solo_scrim_opacity' => '33'], 'jive-turkey')['jt_solo_scrim_opacity'] ?? null) === '33',
    'JIVE TURKEY\'s pre-scope bare jt_ value is still honoured');

// No active skin: everything stays bare, as before.
$check(snapsmack_solo_appearance_rows(['exif_display_enabled' => '1'], '', []) === [['exif_display_enabled', '1']],
    'with no active skin the form writes bare keys, unchanged');

// --- SS-1012: an owner's real choice of a once-leaked font -------------------
foreach ([['galleria', 'htbs_title_font', 'Libre Baskerville'], ['true-grit', 'header_font_family', 'Playfair Display']] as [$skin, $key, $font]) {
    $leftover = [$skin . '__' . $key => $font];
    $check(($view($leftover, $skin)[$key] ?? null) !== $font,
        "{$skin}: a leftover from the old leak, never re-saved, is still repaired");
    $check(snapsmack_skin_save_reviews_font_leak($skin, [$key => $font]),
        "{$skin}: saving the skin form with {$key} records that the fonts are the owner's");
    $chosen = $leftover + [snapsmack_skin_font_leak_reviewed_key($skin) => '1'];
    $check(($view($chosen, $skin)[$key] ?? null) === $font,
        "THE FAULT, {$skin}: after the owner saves {$font}, the page reads {$font}");
}
$check(!snapsmack_skin_save_reviews_font_leak('galleria', ['htbs_wall_color' => '#000000'])
    && !snapsmack_skin_save_reviews_font_leak('chaplin', ['htbs_title_font' => 'Libre Baskerville']),
    'a save without the masked font key, or for another skin, records nothing');
$check(snapsmack_skin_known_font_leaks() === ['galleria' => ['htbs_title_font' => 'Libre Baskerville'],
    'true-grit' => ['header_font_family' => 'Playfair Display']], 'the leak list is unchanged from 30fe8decb');

// --- the pages call these ----------------------------------------------------
$strip = static fn(string $f): string => (string)preg_replace('~/\*.*?\*/|//[^\n]*~s', '', (string)file_get_contents($root . '/' . $f));
$soloSrc = $strip('smack-appearance-solo.php');
$check(str_contains($soloSrc, 'snapsmack_solo_appearance_rows($_POST[\'settings\'], $active_skin, $solo_manifest_opts)')
    && str_contains($soloSrc, 'snapsmack_apply_skin_settings($settings, $active_skin)'),
    'the Solo page saves through the row builder and shows the scoped values');
// smack-skin.php carries "/*" inside strings, so a comment-stripping regex eats
// real code there; match the call as an executable line instead.
$check((bool)preg_match('/^\s*if \(snapsmack_skin_save_reviews_font_leak\(\(string\)\$save_skin, \(array\)\$_POST\[\'skin_opt\'\]\)\) \{\s*$/m',
    (string)file_get_contents($root . '/smack-skin.php')),
    'Smooth Your Skin records the font review on save');

echo "\n";
if ($fail) { echo "FAILED ({$fail})\n"; exit(1); }
echo "ALL PASS\n";

// ===== SNAPSMACK EOF =====
