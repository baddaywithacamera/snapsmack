<?php
/**
 * SS-1290 (PM 13382): per-site Thumbs and Masonry switches.
 *
 * Sean, 5 Dec 2026: "they should both have Thumbs, Masonry, and Calendar. They
 * can all be turned on or off." And for curbappeal, where every photograph is
 * deliberately 3:2: masonry must be switched off there, not removed from the
 * skin. This runs the REAL resolver (snapsmack_archive_controls) with the two
 * new owner switches and checks: default-on, a switched-off view unreachable by
 * default, link or cookie, the toggle hiding with one view left, Thumbs staying
 * if both are off, and the admin form carrying and saving both switches.
 * The installed admin save -> reload -> rendered page is Codex's check.
 *
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 */

$root = dirname(__DIR__);
require_once $root . '/core/archive-controls.php';
require_once $root . '/core/skin-settings.php';
$checks = 0; $fails = [];
$check = static function (string $what, bool $ok, string $saw = '') use (&$checks, &$fails): void {
    $checks++;
    echo ($ok ? '  PASS  ' : '  FAIL  ') . $what . ($ok || $saw === '' ? '' : "   saw: $saw") . "\n";
    if (!$ok) $fails[] = $what;
};

// A skin offering both views, as 50 SHADES does.
$both = ['features' => ['archive_layouts' => ['square', 'cropped', 'masonry']], 'require_scripts' => []];
$offered = static fn(array $r): array => array_map(static fn($l) => is_array($l) ? (string)($l['mode'] ?? $l['value'] ?? '') : (string)$l, $r['layouts'] ?? []);

echo "\nDEFAULT: NOTHING STORED, BOTH VIEWS ON (no existing site changes)\n";
$r = snapsmack_archive_controls([], $both);
$check('both views are offered when the owner never touched the switches', count($r['layouts'] ?? []) === 2, json_encode($r['layouts'] ?? null));

echo "\nMASONRY OFF (curbappeal)\n";
$s = ['archive_view_masonry_enabled' => '0'];
$r = snapsmack_archive_controls($s, $both);
$check('only one view left: no visitor toggle is drawn', count($r['layouts'] ?? []) === 0, json_encode($r['layouts'] ?? null));
$check('the archive shows thumbs', ($r['active'] ?? '') === 'thumbs', (string)($r['active'] ?? ''));
$r = snapsmack_archive_controls($s + ['archive_layout' => 'masonry'], $both);
$check('even when the stored DEFAULT is masonry, it falls back to thumbs', ($r['active'] ?? '') === 'thumbs', (string)($r['active'] ?? ''));
$r = snapsmack_archive_controls($s, $both, ['layout' => 'masonry']);
$check('a ?layout=masonry link cannot reach it', ($r['active'] ?? '') === 'thumbs', (string)($r['active'] ?? ''));
$r = snapsmack_archive_controls($s, $both, [], ['smack_archive_layout' => 'masonry']);
$check('nor can a visitor cookie left from before', ($r['active'] ?? '') === 'thumbs', (string)($r['active'] ?? ''));

echo "\nTHUMBS OFF\n";
$r = snapsmack_archive_controls(['archive_view_thumbs_enabled' => '0'], $both);
$check('only masonry: shown, and no toggle', ($r['active'] ?? '') === 'masonry' && count($r['layouts'] ?? []) === 0, (string)($r['active'] ?? ''));

echo "\nBOTH OFF\n";
$r = snapsmack_archive_controls(['archive_view_thumbs_enabled' => '0', 'archive_view_masonry_enabled' => '0'], $both);
$check('something must draw: the grid (thumbs) stays', ($r['active'] ?? '') === 'thumbs', (string)($r['active'] ?? ''));

echo "\nA MASONRY-ONLY SKIN (thumbs_supported false) WITH MASONRY SWITCHED OFF\n";
$mOnly = ['features' => ['thumbs_supported' => false], 'require_scripts' => []];
$r = snapsmack_archive_controls(['archive_view_masonry_enabled' => '0'], $mOnly);
$check("the skin's only view still draws (masonry), rather than nothing", ($r['active'] ?? '') === 'masonry', (string)($r['active'] ?? ''));

echo "\nEMPTY STORED VALUE READS AS ON (house default-on rule)\n";
$r = snapsmack_archive_controls(['archive_view_masonry_enabled' => ''], $both);
$check("an empty stored value leaves masonry on", count($r['layouts'] ?? []) === 2);

echo "\nTHE ADMIN FORM CARRIES AND SAVES BOTH SWITCHES\n";
$page = (string)file_get_contents($root . '/smack-appearance-archive.php');
foreach (['archive_view_thumbs_enabled', 'archive_view_masonry_enabled'] as $k) {
    $check("$k: a hidden 0 then a checkbox 1, so unticking saves '0'",
        str_contains($page, 'name="settings[' . $k . ']" value="0"') && str_contains($page, 'type="checkbox" name="settings[' . $k . ']" value="1"'));
    $check("$k: coerced to '0'/'1' on save", (bool)preg_match("/foreach \(\[[^\]]*'" . $k . "'[^\]]*\] as \\\$_k\)/s", $page));
}

echo "\nA SAVED SKIN LAYOUT TAKES PRECEDENCE ON PUBLIC PAGES\n";
$site = ['archive_layout' => 'masonry', 'archive_thumb_style' => 'cropped'];
$stored = $site + ['new-horizon__archive_layout' => 'square'];
$public = $stored;
snapsmack_apply_skin_settings($public, 'new-horizon', public_archive: true);
$check('NEW HORIZON square selects thumbs and the square derivative',
    $public['archive_layout'] === 'thumbs' && $public['archive_thumb_style'] === 'square');
$check('a visitor who selected masonry still gets masonry',
    snapsmack_archive_controls($public, $both, ['layout' => 'masonry'])['active'] === 'masonry');
$admin = $stored;
snapsmack_apply_skin_settings($admin, 'new-horizon');
$check('the global editor still sees site defaults',
    $admin['archive_layout'] === 'masonry' && $admin['archive_thumb_style'] === 'cropped');
$clear = $site + ['new-horizon__archive_layout' => ''];
snapsmack_apply_skin_settings($clear, 'new-horizon', public_archive: true);
$check('clearing the scoped choice restores the site defaults',
    $clear['archive_layout'] === 'masonry' && $clear['archive_thumb_style'] === 'cropped');
$disabled = ['archive_layout' => 'none'] + $stored;
snapsmack_apply_skin_settings($disabled, 'new-horizon', public_archive: true);
$check('a site-wide archive disable remains effective', $disabled['archive_layout'] === 'none');
$grit = ['archive_layout' => 'thumbs', 'archive_thumb_style' => 'square', 'true-grit__archive_layout' => 'masonry'];
snapsmack_apply_skin_settings($grit, 'true-grit', public_archive: true);
$check('TRUE GRIT does not start offering the unsupported masonry mode', $grit['archive_layout'] === 'thumbs');
$slickr = ['archive_layout' => 'masonry', 'archive_thumb_style' => 'square', 'slickr__archive_layout' => 'cropped'];
snapsmack_apply_skin_settings($slickr, 'slickr', public_archive: true);
$check('SLICKR does not start offering the unsupported cropped mode',
    $slickr['archive_layout'] === 'masonry' && $slickr['archive_thumb_style'] === 'square');

echo "\n{$checks} checks, " . count($fails) . " failed\n";
exit($fails ? 1 : 0);
// ===== SNAPSMACK EOF =====
