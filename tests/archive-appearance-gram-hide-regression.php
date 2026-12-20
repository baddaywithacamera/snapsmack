<?php
declare(strict_types=1);

// SNAPSMACK_EOF_HEADER
// Last non-empty line must be: // ===== SNAPSMACK EOF =====

/**
 * Archive Appearance GRAMOFSMACK hide pass regression.
 *
 * Verifies:
 *  1. smack-appearance-archive.php gates dead archive/masonry/calendar controls
 *     on $is_gram (manifest features.instagram_mode) in both form HTML and POST
 *     normalisation so saved values are never overwritten when hidden.
 *  2. GUTTER (archive_gutter, with off-state at 4) and COLUMNS (browse_cols)
 *     remain rendered for GRAMOFSMACK skins.
 *  3. SMACKONEOUT skins (instagram_mode false/absent) remain unaffected.
 */

$root = dirname(__DIR__);
require_once $root . '/core/skin-settings.php';

$pass = 0;
$fail = 0;

function ag_test(bool $ok, string $what): void {
    global $pass, $fail;
    if ($ok) {
        $pass++;
        echo "  [ok] $what\n";
    } else {
        $fail++;
        echo "  [FAIL] $what\n";
    }
}

$src = file_get_contents($root . '/smack-appearance-archive.php');
ag_test($src !== false, 'reads smack-appearance-archive.php');

ag_test(
    strpos($src, "\$is_gram = is_array(\$manifest) && !empty(\$manifest['features']['instagram_mode']);") !== false,
    'computes $is_gram from manifest features.instagram_mode'
);
ag_test(
    strpos($src, "if (!\$is_gram) {\n            // 0.7.79: archive_layouts_available") !== false
    || strpos($src, "if (!\$is_gram) {\r\n            // 0.7.79: archive_layouts_available") !== false,
    'POST archive_layouts_available pin and layout/checkbox/thumb_style normalisation guarded by if (!$is_gram)'
);

$gram_hidden_names = [
    'settings[archive_layout]',
    'settings[archive_thumb_style]',
    'settings[archive_view_thumbs_enabled]',
    'settings[archive_view_masonry_enabled]',
    'settings[archive_show_layout_toggle]',
    'settings[archive_calendar_enabled]',
    'settings[archive_calendar_default_open]',
    'settings[justified_row_height]',
    'settings[masonry_use_thumbs]',
    'settings[calendar_months]',
    'settings[calendar_post_count]',
    'settings[calendar_side]',
];

foreach ($gram_hidden_names as $name) {
    $pos = strpos($src, $name);
    ag_test($pos !== false, "control present in form: $name");
    if ($pos !== false) {
        $before = substr($src, 0, $pos);
        $last_if = strrpos($before, 'if (!$is_gram):');
        $last_end = strrpos($before, '<?php endif; ?>');
        ag_test($last_if !== false && ($last_end === false || $last_if > $last_end), "$name is inside if (!\$is_gram) block");
    }
}

foreach (['settings[browse_cols]', 'settings[archive_gutter]', 'settings[thumb_size]', 'settings[archive_thumb_frame]'] as $kept) {
    $pos = strpos($src, $kept);
    ag_test($pos !== false, "kept control present: $kept");
    if ($pos !== false) {
        $before = substr($src, 0, $pos);
        $last_if = strrpos($before, 'if (!$is_gram):');
        $last_end = strrpos($before, '<?php endif; ?>');
        ag_test($last_if === false || ($last_end !== false && $last_end > $last_if), "$kept is NOT hidden by !\$is_gram");
    }
}

$gram_manifest = json_decode((string)file_get_contents($root . '/skins/photogram/manifest.json'), true);
$oneout_manifest = json_decode((string)file_get_contents($root . '/skins/50-shades-of-noah-grey/manifest.json'), true);
ag_test(!empty($gram_manifest['features']['instagram_mode']), 'photogram resolves as GRAMOFSMACK ($is_gram=true)');
ag_test(empty($oneout_manifest['features']['instagram_mode']), '50-shades-of-noah-grey resolves as SMACKONEOUT ($is_gram=false)');

echo ($fail === 0 ? "PASS" : "FAIL") . ": Archive Appearance GRAMOFSMACK hide pass ($pass ok, $fail fail).\n";
exit($fail === 0 ? 0 : 1);
// ===== SNAPSMACK EOF =====
