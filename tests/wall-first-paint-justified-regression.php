<?php
declare(strict_types=1);

/**
 * SS-1046 second pass — the wall barely moves when the rows engine takes over,
 * and the photographs fade in already placed.
 *
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 *
 * Codex 12947 measured the remaining jump on photowalk.ing (50 SHADES): the
 * first 24 tiles reserved 1804px at 1024 and ended at 756. Cause: the parse-time
 * fallback wraps rows at a fixed height, while ss-engine-rows.js adds a tile
 * until the row overflows and then shrinks it. And SLICKR's own #justified-grid
 * rule kept the fallback from applying at all (5760px reserved for 1331).
 *
 * EXECUTED: the real wall-tile component. READ: the fallback rules the browser
 * measurement (SS-1046 evidence, measure.cjs) depends on.
 */

$root = dirname(__DIR__);
$checks = 0; $fails = [];
$check = static function (string $what, bool $ok) use (&$checks, &$fails): void {
    $checks++;
    echo ($ok ? '  PASS  ' : '  FAIL  ') . $what . "\n";
    if (!$ok) { $fails[] = $what; }
};

define('SNAPSMACK_SKIN_RENDER', true);
define('BASE_URL', 'https://example.test/');
require_once $root . '/core/trusted-html.php';
require_once $root . '/core/skin-render-helpers.php';

echo "\n-- the tile carries its shape as a number --\n";
$tile = (string)snap_render_component('wall-tile', ['item' => [
    'img_slug' => 'p', 'img_title' => 'P', 'img_width' => 2880, 'img_height' => 3840, 'img_thumb_aspect' => '/t.jpg']]);
$check('a tile with dimensions carries aspect-ratio and --asp from the photograph (2880x3840 -> 0.75)',
    str_contains($tile, 'style="aspect-ratio:2880/3840;--asp:0.75"'));
$none = (string)snap_render_component('wall-tile', ['item' => ['img_slug' => 'q', 'img_thumb_aspect' => '/t.jpg']]);
$check('a tile without dimensions says nothing, rather than a typed default', !str_contains($none, '--asp') && !str_contains($none, 'aspect-ratio'));

echo "\n-- the pre-engine layout --\n";
$css = (string)file_get_contents($root . '/assets/css/ss-engine-scroll-wall.css');
$code = (string)preg_replace('~/\*.*?\*/~s', '', $css);
$check('the CMS wall id is claimed before the engine, so a skin id rule (SLICKR) cannot stack tiles full-width',
    (bool)preg_match('~#justified-grid\.ss-scroll-wall:not\(\[data-wall-ready\]\)\s*\{\s*display:\s*flex;\s*\}~', $code));
$check('before the engine, a tile grows in proportion to its shape from a basis under its target width',
    (bool)preg_match('~\.ss-scroll-wall:not\(\[data-wall-ready\]\) \.ss-masonry-item\[style\*="--asp"\]\s*\{[^}]*height:\s*auto;[^}]*flex:\s*var\(--asp\) 1 calc\(var\(--asp\) \* var\(--ss-row-height, 220px\) \* 0\.8\);~s', $code));
$check('the last row is not stretched: a trailing pseudo-element takes the slack',
    (bool)preg_match('~\.ss-scroll-wall:not\(\[data-wall-ready\]\)::after\s*\{[^}]*content:\s*"";[^}]*flex:\s*999999 1 0px;~s', $code));

echo "\n-- the fade, and its safety nets --\n";
$check('tiles are transparent before the engine only when scripting is on (a no-JavaScript reader still sees boxes)',
    (bool)preg_match('~@media \(scripting: enabled\)\s*\{\s*\.ss-scroll-wall:not\(\[data-wall-ready\]\) \.ss-masonry-item\s*\{\s*opacity:\s*0;~', $code));
$check('a 3 s failsafe reveals them if the engine never runs',
    str_contains($code, 'animation: ss-wall-failsafe-reveal 0s linear 3s forwards;') && (bool)preg_match('~@keyframes ss-wall-failsafe-reveal\s*\{\s*to\s*\{\s*opacity:\s*1;~', $code));
$check('they fade in once the engine has placed them, and simply appear under reduced motion',
    str_contains($code, 'animation: ss-wall-fade-in 260ms ease-out;')
    && (bool)preg_match('~@media \(scripting: enabled\) and \(prefers-reduced-motion: reduce\)\s*\{\s*\.ss-scroll-wall\[data-wall-ready\] \.ss-masonry-item\s*\{\s*animation:\s*none;~', $code));
$check('a tile with keyboard focus is visible at once, waiting or fading in, with no animation (Codex 12964)',
    (bool)preg_match('~\.ss-scroll-wall \.ss-masonry-item:focus,\s*\.ss-scroll-wall \.ss-masonry-item:focus-within\s*\{\s*opacity:\s*1;\s*animation:\s*none;\s*\}~', $code));
// The focus rule must come AFTER the fade rules inside the same block, or the
// fade's own declarations would win the tie on order.
$fadeAt = strpos($code, 'animation: ss-wall-fade-in 260ms ease-out;');
$focusAt = strpos($code, '.ss-masonry-item:focus-within');
$check('and it is declared after the waiting and fade-in rules, so it wins',
    $fadeAt !== false && $focusAt !== false && $focusAt > $fadeAt);
$js = (string)file_get_contents($root . '/assets/js/ss-engine-rows.js');
$check('the engine still announces itself with data-wall-ready, which every rule above keys on',
    str_contains($js, "grid.setAttribute('data-wall-ready', '1');"));

echo "\n";
if ($fails) {
    echo 'FAILED (' . count($fails) . " of {$checks}):\n";
    foreach ($fails as $f) { echo "  - $f\n"; }
    exit(1);
}
echo "SS-1046: the wall's first paint matches the engine closely ({$checks} checks)\n";

// ===== SNAPSMACK EOF =====
