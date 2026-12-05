<?php
declare(strict_types=1);

// SNAPSMACK_EOF_HEADER
// Last non-empty line must be: // ===== SNAPSMACK EOF =====

/**
 * SS-1121: Static Page Appearance width and gutter reach strict skins.
 *
 * Codex 13011/13013: on CHAPLIN and eight signed skins the two values saved
 * and reloaded in admin but never reached the page, because only
 * core/meta.php printed them and strict skins never include it.
 *
 * Proved here:
 *   - core/meta.php's block is byte-for-byte what it printed before the move;
 *   - the rules moved unchanged (width only when non-empty, gutter whenever
 *     set, both whole pixels);
 *   - the real snapsmack_skin_presentation() for each of the nine skins that
 *     read the variables now prints them, and prints nothing when unset;
 *   - they are printed on `html`, so a skin's own :root value wins (RATIONAL
 *     GEO). The cascade itself is measured in a browser in
 *     tests/static-page-width-cascade-browser.cjs.
 */

$root = dirname(__DIR__);
if (!defined('BASE_URL')) define('BASE_URL', '/');
if (!defined('SNAPSMACK_VERSION_SHORT')) define('SNAPSMACK_VERSION_SHORT', '0.7');
require_once $root . '/core/static-layout-vars.php';
require_once $root . '/core/skin-presentation.php';

$fail = 0;
$check = static function (bool $ok, string $what) use (&$fail): void {
    echo ($ok ? 'PASS ' : 'FAIL ') . $what . "\n";
    if (!$ok) $fail++;
};

// --- the rules, moved unchanged -----------------------------------------------
$check(snapsmack_static_layout_vars([]) === [], 'nothing saved: nothing printed');
$check(snapsmack_static_layout_vars(['static_content_width' => '1050', 'static_content_gutter' => '64'])
    === ['--static-content-width' => '1050px', '--static-content-gutter' => '64px'], 'both saved: both printed, in pixels');
$check(snapsmack_static_layout_vars(['static_content_width' => '0', 'static_content_gutter' => '0'])
    === ['--static-content-gutter' => '0px'], 'width 0 is "not set" and omitted; gutter 0 is a real value and printed (meta.php rules)');
$check(snapsmack_static_layout_vars(['static_content_width' => '900px; color:red', 'static_content_gutter' => 'x'])
    === ['--static-content-width' => '900px', '--static-content-gutter' => '0px'], 'values are cast to whole pixels, nothing else gets through');

// --- core/meta.php prints exactly what it printed before -------------------------
// The pre-move block, verbatim from core/meta.php:507-518 at dev 99235557.
$old = static function (array $settings): string {
    ob_start(); ?>
<?php if (!empty($settings['static_content_width']) || isset($settings['static_content_gutter'])): ?>
<style id="snapsmack-layout-vars">
:root {
<?php if (!empty($settings['static_content_width'])): ?>
    --static-content-width: <?php echo (int)$settings['static_content_width']; ?>px;
<?php endif; ?>
<?php if (isset($settings['static_content_gutter'])): ?>
    --static-content-gutter: <?php echo (int)$settings['static_content_gutter']; ?>px;
<?php endif; ?>
}
</style>
<?php endif; ?>
<?php return (string)ob_get_clean();
};
$meta = (string)file_get_contents($root . '/core/meta.php');
$start = strpos($meta, '<?php' . "\n" . '// SS-1121: the rules moved');
$end = strpos($meta, '</style>' . "\n" . '<?php endif; ?>', (int)$start);
$check($start !== false && $end !== false, 'found the moved block in core/meta.php');
$block = substr($meta, (int)$start, (int)$end + strlen('</style>' . "\n" . '<?php endif; ?>') - (int)$start);
$tmp = tempnam(sys_get_temp_dir(), 'slv');
file_put_contents($tmp, str_replace("__DIR__ . '/static-layout-vars.php'", var_export($root . '/core/static-layout-vars.php', true), $block));
$new = static function (array $settings) use ($tmp): string { ob_start(); include $tmp; return (string)ob_get_clean(); };
$same = true;
foreach ([[], ['static_content_width' => '850'], ['static_content_gutter' => '40'],
          ['static_content_width' => '1050', 'static_content_gutter' => '64'], ['static_content_width' => '0', 'static_content_gutter' => '0']] as $s) {
    if (ltrim($new($s)) !== ltrim($old($s))) { $same = false; echo '  differs for ' . json_encode($s) . "\n"; }
}
@unlink($tmp);
$check($same, 'core/meta.php prints the same block as before the move, identical after leading whitespace (legacy skins unchanged)');

// --- every strict skin that reads the variables now receives them --------------
$skins = ['50-shades-of-noah-grey', 'chaplin', 'game-on', 'glide', 'impact-printer', 'new-horizon', 'rational-geo', 'scroll', 'true-grit'];
$saved = ['static_content_width' => '1050', 'static_content_gutter' => '64'];
$want = '<style id="snapsmack-layout-vars">:root{}html{--static-content-width:1050px;--static-content-gutter:64px;}</style>';
$missing = [];
$silent = [];
foreach ($skins as $slug) {
    $style = (string)(snapsmack_skin_presentation($saved, $slug)['style'] ?? '');
    if (substr_count($style, $want) !== 1) $missing[] = $slug;
    $unset = (string)(snapsmack_skin_presentation([], $slug)['style'] ?? '');
    if (str_contains($unset, 'snapsmack-layout-vars')) $silent[] = $slug;
}
$check($missing === [], 'THE FAULT: all nine strict skins print the saved width and gutter' . ($missing ? ' (missing: ' . implode(', ', $missing) . ')' : ''));
$check($silent === [], 'and print nothing when the owner has saved nothing' . ($silent ? ' (printed: ' . implode(', ', $silent) . ')' : ''));
$check(!str_contains((string)(snapsmack_skin_presentation($saved, 'game-on')['style'] ?? ''), ':root{--static-content-width'),
    'never on :root, where it would override a skin that fixes its own width');

// --- SS-1739: the five skins whose head is printed by a CMS page component -----
// Codex measured these on 1024D (ticket SS-1739): saves and reloads fine, but the
// variables were absent from the public page. Render each one's real static page
// through the strict renderer and look in the delivered <head>, not just in
// snapsmack_skin_presentation()'s return value.
if (!defined('SNAPSMACK_SKIN_RENDER')) define('SNAPSMACK_SKIN_RENDER', true);
require_once $root . '/core/trusted-html.php';
require_once $root . '/core/skin-render-helpers.php';
require_once $root . '/core/skin-view-contract.php';
$headMissing = [];
foreach (['50-shades-of-noah-grey', 'chaplin', 'galleria', 'impact-printer', 'onyx'] as $slug) {
    $view = snapsmack_build_skin_view(
        ['status' => 200, 'kind' => 'page', 'page_title' => 'About',
         'item' => ['title' => 'About', 'content' => '<p>Words.</p>'], 'rendered_content' => '<p>Words.</p>',
         'navigation' => []],
        ['site_name' => 'Example', 'tagline' => 'T', 'language' => 'en', 'direction' => 'ltr',
         'skin_slug' => $slug, 'skin_style_url' => '/skins/' . $slug . '/style.css',
         'skin_presentation' => snapsmack_skin_presentation($saved, $slug)]
    );
    ob_start();
    $ok = snapsmack_render_strict_skin_template($root . '/skins/' . $slug, 'layout.php', $view);
    $html = (string)ob_get_clean();
    $head = (string)strstr($html, '</head>', true);
    if (!$ok || substr_count($head, $want) !== 1) $headMissing[] = $slug;
}
$check($headMissing === [], 'SS-1739: the saved width and gutter are in the delivered <head> of all five page-component skins'
    . ($headMissing ? ' (missing: ' . implode(', ', $headMissing) . ')' : ''));

echo "\n";
if ($fail) { echo "FAILED ({$fail})\n"; exit(1); }
echo "ALL PASS\n";

// ===== SNAPSMACK EOF =====
