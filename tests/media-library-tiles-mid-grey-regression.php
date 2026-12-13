<?php
declare(strict_types=1);
// SNAPSMACK_EOF_HEADER
// Last non-empty line must be the PHP SNAPSMACK EOF marker.

/**
 * SS-1825: the Media Library tile's image area is mid-grey on every
 * owner-selectable admin theme (Sean via PM 13749), so a black transparent PNG
 * (his black signature, img:5) and a white one (img:6) both read. It was the
 * theme's own background, from pure black to pure white.
 *
 * Reads each theme's colour file -- where admin colour lives, never inline and
 * never in the geometry file -- and requires #808080 there. The signature
 * pickers keep their deliberate public-surface previews (SS-1778), which
 * outrank a theme rule.
 */

$root = dirname(__DIR__);
$fails = [];
$checks = 0;
$check = static function (string $what, bool $ok) use (&$fails, &$checks): void {
    $checks++;
    echo ($ok ? '  ok    ' : '  FAIL  ') . $what . "\n";
    if (!$ok) $fails[] = $what;
};

echo "SS-1825: Media Library tiles are mid-grey\n\n";

$owner = [];
foreach (glob($root . '/assets/adminthemes/*/admin-theme-colours-*.css') ?: [] as $file) {
    $theme = basename(dirname($file));
    if (str_starts_with($theme, 'alert-')) continue;   // shown only during a security alert
    $owner[$theme] = (string)file_get_contents($file);
}
$check('the owner-selectable admin themes were found (' . count($owner) . ')', count($owner) >= 18);

$wrong = [];
foreach ($owner as $theme => $css) {
    preg_match_all('/(?:^|\})\s*\.asset-thumb-wrapper\s*\{([^}]*)\}/', $css, $m);
    $bgs = [];
    foreach ($m[1] as $body) {
        if (preg_match('/background(?:-color)?\s*:\s*([^;]+);/', $body, $b)) $bgs[] = strtolower(trim($b[1]));
    }
    if ($bgs !== ['#808080']) $wrong[] = $theme . '=' . implode('/', $bgs ?: ['none']);
}
$check('every owner theme sets the tile image area to #808080, once' . ($wrong ? ' (' . implode(', ', $wrong) . ')' : ''), $wrong === []);

$geometry = (string)file_get_contents($root . '/assets/css/admin-theme-geometry-master.css');
preg_match('/\n\.asset-thumb-wrapper \{([^}]*)\}/', $geometry, $g);
$check('the geometry file sets no colour on the tile (colour lives in the theme files)',
    isset($g[1]) && !preg_match('/background/', $g[1]));
$signature_colours = (string)file_get_contents($root . '/assets/adminthemes/admin-theme-colours-shared.css');
$check('the signature previews have their own colours without changing Media Library tiles',
    preg_match('/\.signature-picker \.asset-thumb-wrapper \{\s*background-color: #111111;/', $signature_colours) === 1
    && preg_match('/\.signature-picker--light \.asset-thumb-wrapper:has\(> img\) \{\s*background-color: #e4e4e4;/', $signature_colours) === 1);

echo "\n";
if ($fails) {
    fwrite(STDERR, 'SS-1825 FAILED -- ' . count($fails) . " check(s):\n  - " . implode("\n  - ", $fails) . "\n");
    exit(1);
}
echo "SS-1825: PASS ({$checks} checks).\n";
// ===== SNAPSMACK EOF =====
