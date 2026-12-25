<?php
declare(strict_types=1);

// SNAPSMACK_EOF_HEADER
// Last non-empty line must be: // ===== SNAPSMACK EOF =====

/**
 * One skin page, rendered the way a strict public page is, for the SS-1290
 * Fade-In Speed browser test (tests/fade-in-speed-reaches-the-photograph-browser.cjs).
 *
 *   php tools/_build/render-fade-speed-page.php <skin> <kind> <fade-ms|unset>
 *
 * Prints JSON: {"html": ..., "scripts": [...], "requires": [...]}.
 *
 * WHAT IS REAL HERE, in the order a request runs it:
 *   - the saved value is the row Skin Admin writes, "<skin>__lazy_fade_duration"
 *     (smack-skin.php stores every skin_opt[] under the skin's prefix);
 *   - snapsmack_apply_skin_settings() turns it into the bare key, as index.php
 *     does for the active skin;
 *   - the registered assets are the skin's declared set merged with what core
 *     requires, plus 'config' => true, as index.php hands a strict view;
 *   - the registered-assets component prints the SMACK_CONFIG tag through
 *     core/public-config.php and the engine <script defer> tags after it;
 *   - the strict layout renders through snapsmack_render_strict_skin_template.
 *
 * Unlike render-engine-fixtures.php the scripts are NOT inlined: the browser
 * test serves them over a routed origin so they keep their defer order, which
 * is exactly what decides whether an engine finds SMACK_CONFIG at start-up.
 *
 * WHAT IT IS NOT: a deployed site. No CSP, no cache, no installed package.
 */

$root = dirname(__DIR__, 2);
$skin = (string)($argv[1] ?? '');
$kind = (string)($argv[2] ?? 'landing');
$fade = (string)($argv[3] ?? 'unset');
if ($skin === '' || !is_file($root . '/skins/' . $skin . '/layout.php')
    || !preg_match('/^[a-z0-9-]+$/', $skin)) {
    fwrite(STDERR, "usage: render-fade-speed-page.php <skin> <landing|feed|photo|single|archive> <ms|unset>\n");
    exit(2);
}

if (!defined('SNAPSMACK_SKIN_RENDER')) define('SNAPSMACK_SKIN_RENDER', true);
if (!defined('BASE_URL')) define('BASE_URL', 'http://fade.test/');
if (!defined('SNAPSMACK_VERSION_SHORT')) define('SNAPSMACK_VERSION_SHORT', 'fixture');

require_once $root . '/core/trusted-html.php';
require_once $root . '/core/skin-render-helpers.php';
require_once $root . '/core/skin-view-contract.php';
require_once $root . '/core/skin-presentation.php';
require_once $root . '/core/skin-view-model.php';
require_once $root . '/core/skin-settings.php';
require_once $root . '/core/asset-registry.php';
require_once $root . '/core/archive-controls.php';
require_once $root . '/core/public-config.php';
require_once __DIR__ . '/fixture-head.php';

$manifest = json_decode((string)file_get_contents($root . '/skins/' . $skin . '/manifest.json'), true);
if (!is_array($manifest)) $manifest = [];

// The stored rows, then the loader. Nothing is injected past the loader.
$settings = ['site_mode' => 'photoblog', 'site_name' => 'found textures', 'active_skin' => $skin];
if ($fade !== 'unset') $settings[$skin . '__lazy_fade_duration'] = $fade;
snapsmack_apply_skin_settings($settings, $skin);
$GLOBALS['settings'] = $settings;

// The handles core requires at its common exit, read out of core exactly as
// render-engine-fixtures.php reads them (see ef_declared there).
$runtime = (string)file_get_contents($root . '/core/public-runtime.php');
$declared = ['scripts' => [], 'styles' => []];
foreach (['scripts', 'styles'] as $group) {
    $marker = "['required_assets']['" . $group . "'] = array_values(array_unique(array_merge(";
    $at = strrpos($runtime, $marker);
    if ($at === false) continue;
    $stmt = substr($runtime, $at, 20000);
    $tail = strpos($stmt, ')))');
    if ($tail === false) continue;
    $stmt = substr($stmt, 0, $tail);
    $close = strrpos($stmt, ']');
    $head = $close === false ? false : strrpos(substr($stmt, 0, $close), '[');
    if ($head === false) continue;
    preg_match_all("/'([A-Za-z0-9:_-]+)'/", substr($stmt, $head + 1, $close - $head - 1), $hits);
    $declared[$group] = $hits[1];
}
$assets = snapsmack_merge_registered_assets(snapsmack_skin_declared_assets($manifest, $settings), $declared);
$assets['config'] = true;

$items = [];
foreach (range(1, 8) as $n) {
    $src = 'photo-' . $n . ($n % 3 === 0 ? '-800x1200' : '-1200x800') . '.svg';
    $items[] = [
        'id' => $n, 'img_slug' => 'photograph-' . $n,
        'img_title' => 'Photograph ' . $n, 'title' => 'Photograph ' . $n,
        'presentation_title' => 'Photograph ' . $n,
        'img_alt' => 'Photograph ' . $n, 'excerpt' => 'Some words.',
        'img_file' => $src, 'img_thumb_aspect' => $src, 'img_thumb_square' => $src,
        'featured_image_path' => $src, 'presentation_image' => $src,
        'img_width' => $n % 3 === 0 ? 800 : 1200, 'img_height' => $n % 3 === 0 ? 1200 : 800,
        'url' => '/photograph-' . $n,
    ];
}
$tiles = array_map(static fn($i) => ['full' => $i['img_file'], 'thumb' => $i['img_thumb_aspect'],
    'title' => $i['img_title'], 'width' => $i['img_width'], 'height' => $i['img_height']], $items);
$posts = array_map(static fn($i) => ['url' => $i['url'], 'image_url' => $i['img_thumb_square'],
    'title' => $i['img_title'], 'excerpt' => $i['excerpt'], 'width' => $i['img_width'],
    'height' => $i['img_height']], $items);

// Response shapes copied from tools/_build/render-geometry-fixtures.php.
$responses = [
    'feed' => ['kind' => 'feed', 'page_title' => '', 'posts' => $posts, 'items' => $items, 'item' => [], 'tiles' => $tiles],
    'landing' => [
        'kind' => 'landing', 'page_title' => '', 'mode' => 'photoblog',
        'items' => $items, 'item' => [], 'tiles' => $tiles,
        'first' => $items[0], 'previous' => '', 'next' => '', 'last' => '',
        'comments' => [], 'comments_enabled' => false, 'puzzle_items' => [],
        'rows' => [], 'total_pages' => 1, 'next_page' => 0,
        'slider_items' => $items, 'page' => 1, 'photo_count' => count($items),
    ],
    // The single-photograph page: the page the fade engine exists for. Shape
    // from snapsmack_photo_response() (core/public-controller.php), filled the
    // way tools/_build/skin-harness.php fills it.
    'photo' => [
        'kind' => 'photo', 'page_title' => 'Photograph 2', 'comments' => [], 'comments_enabled' => false,
        'item' => $items[1] + ['img_date' => '2026-10-19', 'exif' => []],
        'previous' => ['url' => 'older', 'img_title' => 'Older', 'img_slug' => 'older'],
        'next' => ['url' => 'newer', 'img_title' => 'Newer', 'img_slug' => 'newer'],
        'first' => ['url' => 'first', 'img_title' => 'First', 'img_slug' => 'first'],
        'last' => ['url' => 'last', 'img_title' => 'Last', 'img_slug' => 'last'],
        'items' => $items, 'filmstrip' => $items,
    ],
    // A SMACKTALK post. Its photographs arrive inside rendered_content as the
    // parser writes an [img:] (core/parser.php, the snap-inline-frame format),
    // less the parser's inline cursor style, which is presentation only.
    'single' => [
        'kind' => 'single', 'page_title' => 'A post',
        'post' => ['title' => 'A post', 'created_at' => '2026-10-19', 'slug' => 'a-post'],
        'rendered_content' => snapsmack_trusted_html(
            '<p>Some words before the photograph.</p>'
          . '<div class="snap-inline-frame align-center"><div class="ip-ascii-frame-inner"><img src="photo-2-1200x800.svg" alt="Photograph 2" loading="lazy" data-lightbox-src="photo-2-1200x800.svg"></div></div>'
          . '<p>Some words after it.</p>'),
        'published_post_count' => 1, 'photo_count' => 1, 'word_count' => 9,
        'items' => [], 'tiles' => $tiles,
    ],
    'archive' => [
        'kind' => 'archive', 'page_title' => 'Archive', 'items' => $items, 'item' => [], 'tiles' => $tiles,
        'next_page' => 0, 'has_more' => false, 'total_count' => 8, 'total_pages' => 1,
        'rendered_content' => snapsmack_trusted_html('<p>Some words.</p>'),
    ],
];
if (!isset($responses[$kind])) { fwrite(STDERR, "unknown kind {$kind}\n"); exit(2); }
$response = $responses[$kind];
$response['navigation'] = [['label' => 'Home', 'url' => '/'], ['label' => 'Archive', 'url' => '/archive']];
if ($kind === 'archive') {
    $controls = snapsmack_archive_controls(['archive_layout' => 'thumbs'], $manifest);
    $response['archive_layouts'] = snapsmack_archive_layout_links($controls['layouts'], BASE_URL, ['archive' => 'archive'], '');
    $response['archive_calendar'] = $controls['calendar'];
    $response['archive_layout_active'] = $controls['active'];
}

$view = snapsmack_build_skin_view($response, [
    'site_name' => 'found textures', 'language' => 'en', 'direction' => 'ltr', 'base_url' => BASE_URL,
    'skin_style_url' => '', 'base_style_url' => '', 'skin_variant_url' => '',
    'registered_assets' => $assets, 'owner_custom_code' => '', 'search_dock' => [],
    'skin_slug' => $skin,
    'skin_canvas_width_option' => (string)($manifest['features']['canvas_width_option'] ?? ''),
    'skin_presentation' => snapsmack_skin_presentation([], $skin),
    'footer' => ['site_name' => 'found textures', 'site_url' => BASE_URL,
        'slots' => [['kind' => 'copyright', 'year' => '2026', 'site_name' => 'found textures']]],
]);

ob_start();
@snapsmack_render_strict_skin_template($root . '/skins/' . $skin, 'layout.php', $view);
$html = (string)ob_get_clean();

$css = '';
foreach (array_merge(['assets/css/public-base.css', 'skins/' . $skin . '/style.css'],
        array_map(static fn($u) => ltrim((string)parse_url((string)$u, PHP_URL_PATH), '/'), $assets['styles'] ?? [])) as $p) {
    if (is_file($root . '/' . $p)) $css .= "\n/* ==== {$p} ==== */\n" . (string)file_get_contents($root . '/' . $p);
}
$html = snapsmack_fixture_inline_styles($html, $css);

echo json_encode([
    'html' => $html,
    'scripts' => array_values($assets['scripts'] ?? []),
    'requires' => array_values((array)($manifest['require_scripts'] ?? [])),
    'modes' => array_values((array)($manifest['modes'] ?? [])),
], JSON_UNESCAPED_SLASHES);

// ===== SNAPSMACK EOF =====
