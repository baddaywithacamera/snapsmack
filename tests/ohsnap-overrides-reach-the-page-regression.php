<?php
declare(strict_types=1);
// SNAPSMACK_EOF_HEADER
// Last non-empty line must be the PHP SNAPSMACK EOF marker.

/**
 * SS-1461: variables OH SNAP pushes are written into the page.
 *
 * core/ohsnap-api.php stores them as ohsnap_vars_{skin} and nothing read the
 * key, so every push was saved and never shown (Muse 11974). This drives the
 * real snapsmack_skin_presentation() -- the model every strict skin prints --
 * for NEW HORIZON, an oh_snap_ready skin, with stored overrides including
 * hostile ones.
 */

$root = dirname(__DIR__);
require_once $root . '/core/skin-manifest.php';
require_once $root . '/core/skin-presentation.php';

$fail = 0;
$check = static function (string $what, bool $ok) use (&$fail): void {
    echo ($ok ? 'PASS ' : 'FAIL ') . $what . "\n";
    if (!$ok) $fail++;
};

if (!function_exists('snapsmack_ohsnap_override_vars')) {
    echo "FAIL snapsmack_ohsnap_override_vars() is not defined; pushed OH SNAP variables never reach the page (SS-1461)\n";
    exit(1);
}

$manifest = snapsmack_load_manifest($root . '/skins/new-horizon/manifest.json');
$check('fixture premise: NEW HORIZON declares oh_snap_ready and --bg-page', !empty($manifest['oh_snap_ready'])
    && str_contains(json_encode($manifest['css_variables'] ?? []), '"--bg-page"'));

$style = static function (array $settings, string $skin = 'new-horizon'): string {
    $p = snapsmack_skin_presentation($settings, $skin);
    return (string)($p['style'] ?? '');
};

$pushed = json_encode([
    '--bg-page' => '#112233',
    '--bg-secondary' => 'rgb(1, 2, 3)',
    '--not-declared-by-the-skin' => '#ffffff',
    '--bg-tertiary' => 'red;}body{display:none',
    '--bg-chrome' => '</style><script>x</script>',
    'color' => 'red',
]);
$css = $style(['ohsnap_vars_new-horizon' => $pushed]);

$check('THE FAULT: a pushed, declared variable is written into the page',
    str_contains($css, 'id="snapsmack-ohsnap-overrides"') && str_contains($css, '--bg-page:#112233;'));
$check('a second declared variable with an ordinary rgb() value is written too',
    str_contains($css, '--bg-secondary:rgb(1, 2, 3);'));
$check('a variable the skin does not declare is dropped', !str_contains($css, '--not-declared-by-the-skin'));
$check('a value that would close the block is dropped', !str_contains($css, 'display:none'));
$check('a value carrying markup is dropped', !str_contains($css, '<script') && !str_contains($css, '--bg-chrome'));
$check('a name that is not a custom property is dropped', !preg_match('/snapsmack-ohsnap-overrides">[^<]*[;{]color:/', $css));

$ohsnapAt = strpos($css, 'snapsmack-ohsnap-overrides');
$skinAt = strpos($css, '<style');
$check('the overrides come after the skin\'s own style, so the owner\'s value wins',
    $ohsnapAt !== false && $skinAt !== false && $ohsnapAt > $skinAt);

$withGutter = $style(['ohsnap_vars_new-horizon' => $pushed, 'archive_grid_gap' => '7', 'grid_gap' => '7']);
$g = strpos($withGutter, 'snapsmack-owner-gutter');
if ($g !== false) {
    $check('the owner gutter still comes last', $g > strpos($withGutter, 'snapsmack-ohsnap-overrides'));
}

$check('no stored push: no override block at all', !str_contains($style([]), 'snapsmack-ohsnap-overrides'));
$check('a broken stored value: no override block, no error',
    !str_contains($style(['ohsnap_vars_new-horizon' => '{not json']), 'snapsmack-ohsnap-overrides'));
$check('another skin\'s push does not leak onto this skin',
    !str_contains($style(['ohsnap_vars_50-shades-of-noah-grey' => json_encode(['--bg-page' => '#abcdef'])]), '#abcdef'));

// A skin that has NOT declared oh_snap_ready ignores even a stored row.
$notReady = 'stanley';
$nm = snapsmack_load_manifest($root . '/skins/' . $notReady . '/manifest.json');
if (empty($nm['oh_snap_ready'])) {
    $check('a skin without oh_snap_ready ignores a stored row',
        snapsmack_ohsnap_override_vars(['ohsnap_vars_' . $notReady => json_encode(['--anything' => '#fff'])], $notReady) === []);
}

// The write path's comment and the read path now agree.
$api = (string)file_get_contents($root . '/core/ohsnap-api.php');
$check('the endpoint comment names where the blob is read', str_contains($api, 'snapsmack_ohsnap_override_vars'));

echo "\n";
if ($fail) { echo "FAILED ({$fail})\n"; exit(1); }
echo "ALL PASS\n";

// NOT CHECKED here: a real OH SNAP push and the rendered page in a browser.

// ===== SNAPSMACK EOF =====
