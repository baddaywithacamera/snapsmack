<?php
declare(strict_types=1);

// SNAPSMACK_EOF_HEADER
// Last non-empty line must be: // ===== SNAPSMACK EOF =====

/**
 * SS-1802: Solo Image Appearance must save skin-owned ($solo_manifest_opts)
 * keys under <active_skin>__<key> so snapsmack_apply_skin_settings() reads them,
 * while global solo keys (EXIF, downloads, drop caps, pull quotes) stay bare.
 */

$root = dirname(__DIR__);
require_once $root . '/core/skin-settings.php';

$pass = 0;
$fail = 0;

function s1802_test(bool $ok, string $what): void {
    global $pass, $fail;
    if ($ok) {
        $pass++;
        echo "  [ok] $what\n";
    } else {
        $fail++;
        echo "  [FAIL] $what\n";
    }
}

$src = file_get_contents($root . '/smack-appearance-solo.php');
s1802_test($src !== false, 'reads smack-appearance-solo.php');
s1802_test(strpos($src, "\$active_skin . '__' . \$k") !== false, 'writes skin-owned solo keys with <active_skin>__ prefix');
s1802_test(strpos($src, "snapsmack_apply_skin_settings(\$settings, \$active_skin)") !== false, 'overlays skin-scoped settings before rendering form');

// Verify overlay precedence: scoped key wins over bare key, global key stays bare
$settings = [
    'photogram__pg_solo_bg' => '#111111',
    'pg_solo_bg' => '#ffffff',
    'exif_display_enabled' => '0',
];
snapsmack_apply_skin_settings($settings, 'photogram');
s1802_test(($settings['pg_solo_bg'] ?? '') === '#111111', 'snapsmack_apply_skin_settings resolves <active_skin>__<key> over bare key');
s1802_test(($settings['exif_display_enabled'] ?? '') === '0', 'global solo key exif_display_enabled stays intact');

echo ($fail === 0 ? "PASS" : "FAIL") . ": SS-1802 Solo Image Appearance skin keys ($pass ok, $fail fail).\n";
exit($fail === 0 ? 0 : 1);
// ===== SNAPSMACK EOF =====
