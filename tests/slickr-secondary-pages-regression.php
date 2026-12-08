<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/core/version-series.php';  // Epoch-aware since the 1033D re-baseline (PM room 15217): 1:0.9.0 is newer than 2.1.33.

/**
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 */

$root = dirname(__DIR__);
require_once $root . '/core/public-route-aliases.php';

$manifest = json_decode((string)file_get_contents($root . '/skins/slickr/manifest.json'), true, 512, JSON_THROW_ON_ERROR);
$layout = (string)file_get_contents($root . '/skins/slickr/layout.php');
$css = (string)file_get_contents($root . '/skins/slickr/style.css');
$controller = (string)file_get_contents($root . '/core/public-controller.php');
$repository = (string)file_get_contents($root . '/core/public-repository.php');
$runtime = (string)file_get_contents($root . '/core/public-runtime.php');
$rows = (string)file_get_contents($root . '/assets/js/ss-engine-rows.js');
$entry = (string)file_get_contents($root . '/index.php');

// A FLOOR, not a pin. Pinning the exact version made every legitimate
// skin release fail this test, so the cheap way out was to change the
// files and leave the version alone — which is exactly how sites ended
// up frozen on an old package under a current-looking version number.
if (snap_compare_release_versions(snap_release_version_with_epoch($manifest), '1.0.32', '<')) throw new RuntimeException('SLICKR version must stay at or above 1.0.32.');
foreach (['asset:public:page-static', 'asset:public:page-collection', 'asset:public:page-blogroll', 'asset:public:shortcodes'] as $style) {
    if (!in_array($style, $manifest['require_styles'] ?? [], true)) throw new RuntimeException("SLICKR missing shared style: {$style}");
}
$aliases = snapsmack_public_route_aliases([], $manifest);
foreach (['albums' => 'albums', 'collections' => 'collections'] as $slug => $route) {
    if (($aliases[$slug] ?? '') !== $route) throw new RuntimeException("SLICKR route missing: {$slug}");
}
// The hook for the About page photograph used to be the literal
// "page-hero page-hero--", because SLICKR built that markup itself -- and
// built it with the stored relative path, so the URL was the one shape out
// of seventeen that was not absolute. The markup is now the shared
// 'page-hero' component, so the hook is the call. Same guarantee: the
// layout still draws the photograph. The classes it comes out with are
// checked where they can actually be seen, in the rendered page, by
// tests/skin-render-snapshot-regression.php.
foreach (["=== 'albums'", "=== 'collections'", "=== 'collection'", "=== 'blogroll'", "snap_render_component('page-hero'", 'ss-scroll-wall', "snap_render_component('wall-tile'", 'scroll-wall-sentinel'] as $hook) {
    if (!str_contains($layout, $hook)) throw new RuntimeException("SLICKR strict layout missing: {$hook}");
}
if (!str_contains($css, 'border-radius: 999px;')) throw new RuntimeException('SLICKR search is no longer a pill.');
if (!in_array('smack-rows', $manifest['require_scripts'] ?? [], true)) throw new RuntimeException('SLICKR is not using the CMS row wall engine.');
foreach (['smack-justified-lib', 'smack-justified', 'smack-tag-infinite'] as $obsolete) {
    if (in_array($obsolete, $manifest['require_scripts'] ?? [], true)) throw new RuntimeException("SLICKR still loads obsolete engine: {$obsolete}");
}
if (str_contains($controller, "\$skin === 'slickr'\n            ? snapsmack_justified_rows")) throw new RuntimeException('SLICKR search still depends on server-composed FJGallery rows.');
foreach (['presentation_id', 'presentation_count', 'presentation_posted'] as $field) {
    if (!str_contains($controller, $field)) throw new RuntimeException("SLICKR provider missing: {$field}");
}
foreach (['photograph_count', 'latest_date', 'cover_path'] as $field) {
    if (!str_contains($repository, $field)) throw new RuntimeException("Collection provider missing: {$field}");
}
if (!str_contains($runtime, "'route' => 'search'")
        || !str_contains($runtime, "'page' => \$input['page'] ?? 1")) {
    throw new RuntimeException('Search pagination is discarded at the public runtime boundary.');
}
foreach (["window.location.search", "has('q')", "data-next', '2'", "params.set('c'", "window.location.pathname"] as $hook) {
    if (!str_contains($rows, $hook)) throw new RuntimeException("STACKER drops search/album filters: {$hook}");
}
foreach (["=== 'search'", "['results']['photographs']", 'foreach ($_wall_items as $_wall_item)'] as $hook) {
    if (!str_contains($entry, $hook)) throw new RuntimeException("Search continuation does not render search photographs: {$hook}");
}

echo "SLICKR secondary-page restoration regression passed\n";
// ===== SNAPSMACK EOF =====
