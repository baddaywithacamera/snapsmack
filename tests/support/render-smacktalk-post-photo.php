<?php
declare(strict_types=1);

// SNAPSMACK_EOF_HEADER
// Last non-empty line must be: // ===== SNAPSMACK EOF =====

/**
 * SS-1817. Render one SMACKTALK post through the REAL single-post controller
 * for every SMACKTALK skin, so a browser can say which photograph file the
 * page asks for.
 *
 *   php tests/support/render-smacktalk-post-photo.php <out-dir> <media-rel-dir>
 *
 * <media-rel-dir> is a folder under the repository root (img_uploads/...) that
 * the caller has already filled with photo-land.png, photo-port.png and their
 * thumbs/a_ derivatives. It must be under the root because core/parser.php
 * checks each candidate ON DISK relative to the root before it serves it.
 *
 * The post is read from an in-memory sqlite database by
 * snapsmack_smacktalk_single(), with each skin's own manifest.json, so the
 * decision under test is the controller's, not a copy of it. The page is then
 * printed by the skin's own layout.php through the strict renderer, with the
 * stylesheets a live post page receives inlined where its links were (the
 * same method as tools/_build/render-geometry-fixtures.php), and the shared
 * lightbox engine attached the way core/meta.php attaches it.
 *
 * Prints a JSON index: [{skin, file, version}].
 */

$root  = dirname(__DIR__, 2);
$out   = $argv[1] ?? '';
$media = trim(str_replace('\\', '/', $argv[2] ?? ''), '/');
if ($out === '' || $media === '' || !is_dir($root . '/' . $media)) {
    fwrite(STDERR, "usage: render-smacktalk-post-photo.php <out-dir> <media-rel-dir>\n");
    exit(2);
}
if (!is_dir($out)) mkdir($out, 0777, true);

define('BASE_URL', '/');
if (!defined('SNAPSMACK_SKIN_RENDER')) define('SNAPSMACK_SKIN_RENDER', true);
require_once $root . '/core/trusted-html.php';
require_once $root . '/core/skin-render-helpers.php';
require_once $root . '/core/skin-view-contract.php';
require_once $root . '/core/skin-presentation.php';
require_once $root . '/core/asset-registry.php';
require_once $root . '/core/public-controller.php';
require_once $root . '/core/smacktalk-public-controller.php';
require_once $root . '/tools/_build/fixture-head.php';

$pdo = class_exists('Pdo\\Sqlite') ? \Pdo\Sqlite::connect('sqlite::memory:') : new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
$now = static fn() => '2026-12-20 00:00:00';
if ($pdo instanceof \Pdo\Sqlite) $pdo->createFunction('NOW', $now, 0);
else $pdo->sqliteCreateFunction('NOW', $now, 0);
// Schema as tests/responsive-post-source-gates-regression.php builds it.
$pdo->exec("CREATE TABLE snap_images (id INTEGER PRIMARY KEY, img_slug TEXT, img_title TEXT, img_file TEXT,
    img_status TEXT, img_date TEXT, img_thumb_aspect TEXT, img_width INT, img_height INT, sort_order INT,
    img_description TEXT, img_alt TEXT, img_thumb_square TEXT, img_color_mode TEXT, post_id INT)");
$pdo->exec("CREATE TABLE snap_posts (id INTEGER PRIMARY KEY, slug TEXT, title TEXT, post_type TEXT, status TEXT,
    created_at TEXT, allow_comments INT, content TEXT, colophon TEXT, user_id INT, signature_image_id INT,
    featured_image_id INT, show_featured_image INT, cover_pos_x INT, cover_pos_y INT, cover_zoom INT,
    post_img_size_pct INT, post_border_px INT, post_border_color TEXT, post_bg_color TEXT, post_shadow INT)");
$pdo->exec("CREATE TABLE snap_post_images (post_id INT, image_id INT, is_cover INT, sort_position INT,
    img_size_pct INT, img_border_px INT, img_border_color TEXT, img_bg_color TEXT, img_shadow INT)");
$pdo->exec("CREATE TABLE snap_comments (id INTEGER PRIMARY KEY, img_id INT, post_id INT, comment_author TEXT,
    comment_url TEXT, comment_text TEXT, comment_date TEXT, ap_source TEXT, ap_actor_url TEXT,
    is_approved INT, is_spam INT)");
$ins = $pdo->prepare("INSERT INTO snap_images (id,img_slug,img_title,img_alt,img_file,img_status,img_date,
    img_thumb_aspect,img_width,img_height,sort_order) VALUES (?,?,?,?,?,'published','2026-12-01',?,?,?,0)");
$ins->execute([1, 'landscape', 'Landscape', 'A landscape photograph', $media . '/photo-land.png',
    $media . '/thumbs/a_photo-land.png', 1900, 1267]);
$ins->execute([2, 'portrait', 'Portrait', 'A portrait photograph', $media . '/photo-port.png',
    $media . '/thumbs/a_photo-port.png', 1267, 1900]);
// No cover: the ticket is about the photographs IN the post. The cover is a
// separate image with its own opt-in (post_cover_sizes) and is left out so
// that a request for an original can only come from the post body.
$pdo->prepare("INSERT INTO snap_posts (id,slug,title,post_type,status,created_at,allow_comments,content,
    featured_image_id,show_featured_image,cover_zoom) VALUES (1,'post','A post','longform','published',
    '2026-12-01',0,?,0,0,100)")->execute([
    "<p>First paragraph of the post, long enough to show the reading column it sits in.</p>\n"
  . "[img:g1|full|center]\n"
  . "<p>Second paragraph between the photographs.</p>\n"
  . "[img:g2|full|center]\n"
  . "<p>Last paragraph.</p>",
]);

$nav = [['label' => 'Home', 'url' => '/'], ['label' => 'Blogroll', 'url' => '/blogroll']];
$index = [];
foreach (glob($root . '/skins/*/manifest.json') ?: [] as $manifestFile) {
    $skin = basename(dirname($manifestFile));
    $manifest = json_decode((string)file_get_contents($manifestFile), true) ?: [];
    if (($manifest['cms_controller'] ?? '') !== 'smacktalk') continue;

    $single = snapsmack_smacktalk_single($pdo, [], '/', 'post', 0, null, $manifest);
    if ($single === null) { fwrite(STDERR, "{$skin}: the controller returned no post\n"); exit(1); }
    $response = ['handled' => true, 'kind' => 'single'] + $single;
    // As index.php does before it hands a SMACKTALK response to the skin.
    $response['rendered_content'] = snapsmack_trusted_html((string)$response['rendered_content']);
    $response['navigation'] = $nav;
    $view = snapsmack_build_skin_view($response, [
        'site_name' => 'found textures', 'language' => 'en', 'direction' => 'ltr',
        'skin_style_url' => '', 'base_style_url' => '', 'skin_variant_url' => '',
        'registered_assets' => [], 'owner_custom_code' => '', 'search_dock' => [],
        'skin_slug' => $skin,
        'skin_canvas_width_option' => (string)($manifest['features']['canvas_width_option'] ?? ''),
        'skin_presentation' => snapsmack_skin_presentation([], $skin),
        'footer' => ['site_name' => 'found textures', 'site_url' => 'https://site.test/',
            'slots' => [['kind' => 'copyright', 'year' => '2026', 'site_name' => 'found textures']]],
    ]);
    ob_start();
    @snapsmack_render_strict_skin_template($root . '/skins/' . $skin, 'layout.php', $view);
    $html = (string)ob_get_clean();
    if (trim($html) === '') { fwrite(STDERR, "{$skin}: the layout printed nothing\n"); exit(1); }

    // The stylesheets core/meta.php gives a post page, then the skin's own
    // and the ones it declares, in that order.
    $sheets = ['assets/css/public-base.css', 'assets/css/shortcodes.css', 'assets/css/columns.css',
        'assets/css/ss-frame-tokens.css', 'skins/' . $skin . '/style.css'];
    foreach ((snapsmack_skin_declared_assets($manifest)['styles'] ?? []) as $url) {
        $path = parse_url((string)$url, PHP_URL_PATH) ?: (string)$url;
        $path = ltrim(preg_replace('#^.*?(assets/|skins/)#', '$1', $path) ?? '', '/');
        if ($path !== '') $sheets[] = $path;
    }
    $css = '';
    foreach (array_unique($sheets) as $p) {
        if (is_file($root . '/' . $p)) $css .= "\n/* ===== {$p} ===== */\n" . file_get_contents($root . '/' . $p);
    }
    $html = snapsmack_fixture_inline_styles($html, $css);
    // Eager, so an image below the fold is fetched and can be measured; the
    // live page keeps its lazy loading.
    $html = str_replace('loading="lazy"', 'loading="eager"', $html);
    $engine = '<script src="/assets/js/ss-engine-lightbox.js" defer></script>';
    $html = stripos($html, '</body>') !== false
        ? substr_replace($html, $engine . '</body>', (int)strripos($html, '</body>'), 7)
        : $html . $engine;

    $file = $skin . '--single.html';
    file_put_contents($out . '/' . $file, $html);
    $index[] = ['skin' => $skin, 'file' => $file, 'version' => (string)($manifest['version'] ?? '')];
}

echo json_encode($index, JSON_UNESCAPED_SLASHES), "\n";
// ===== SNAPSMACK EOF =====
