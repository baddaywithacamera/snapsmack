<?php
// SNAPSMACK_EOF_HEADER: last non-empty line must be the SNAPSMACK EOF comment.
declare(strict_types=1);

/**
 * SCROLL archive masonry honours masonry_use_thumbs (SS-1132 / PM 17845).
 *
 * core/public-runtime.php sets archive_masonry_url and archive_masonry_original
 * on archive items from settings['masonry_use_thumbs']. skins/scroll/layout.php
 * previously hardcoded img_thumb_aspect ?? img_file and ignored both keys.
 */

define('SNAPSMACK_SKIN_RENDER', true);
$root = dirname(__DIR__);
if (!defined('BASE_URL')) {
    define('BASE_URL', '/');
}

require_once $root . '/core/trusted-html.php';
require_once $root . '/core/skin-render-helpers.php';
require_once $root . '/core/skin-view-contract.php';
require_once $root . '/core/skin-presentation.php';
require_once $root . '/core/public-controller.php';
require_once $root . '/core/public-runtime.php';

$failures = [];
$check = static function (string $what, bool $ok) use (&$failures): void {
    printf("  [%s] %s\n", $ok ? 'ok' : 'FAIL', $what);
    if (!$ok) {
        $failures[] = $what;
    }
};

$opts = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION];
$pdo = class_exists('Pdo\Sqlite') ? Pdo\Sqlite::connect('sqlite::memory:', null, null, $opts) : new PDO('sqlite::memory:', null, null, $opts);
$pdo->createFunction('NOW', static fn(): string => date('Y-m-d H:i:s'), 0);
$pdo->exec("CREATE TABLE snap_categories (id INTEGER PRIMARY KEY, cat_name TEXT, cat_description TEXT DEFAULT '', show_in_archive INTEGER DEFAULT 1)");
$pdo->exec("CREATE TABLE snap_images (id INTEGER PRIMARY KEY, img_title TEXT, img_slug TEXT, img_file TEXT, img_alt TEXT DEFAULT '', img_width INTEGER DEFAULT 0, img_height INTEGER DEFAULT 0, img_thumb_square TEXT DEFAULT '', img_thumb_aspect TEXT DEFAULT '', img_orientation INTEGER DEFAULT 0, allow_comments INTEGER DEFAULT 1, img_status TEXT DEFAULT 'published', img_date TEXT DEFAULT '2024-02-25 16:40:00', img_description TEXT DEFAULT '', sort_order INTEGER DEFAULT 0, exclude_from_archive INTEGER DEFAULT 0, img_date_posted TEXT DEFAULT NULL, post_id INTEGER DEFAULT NULL, user_id INTEGER DEFAULT NULL)");
$pdo->exec("CREATE TABLE snap_albums (id INTEGER PRIMARY KEY, album_name TEXT, album_description TEXT DEFAULT '', featured_post_id INTEGER NULL, view_count INTEGER DEFAULT 0)");
$pdo->exec("CREATE TABLE snap_image_album_map (image_id INTEGER, album_id INTEGER)");
$pdo->exec("CREATE TABLE snap_image_cat_map (image_id INTEGER, cat_id INTEGER)");
$pdo->exec("CREATE TABLE snap_collection_items (collection_id INTEGER, item_type TEXT, item_id INTEGER)");
$pdo->exec("CREATE TABLE snap_posts (id INTEGER PRIMARY KEY, signature_image_id INTEGER NULL, status TEXT DEFAULT 'published', created_at TEXT DEFAULT '2024-01-01 00:00:00')");
$pdo->exec("CREATE TABLE snap_post_images (post_id INTEGER, image_id INTEGER)");
$pdo->exec("CREATE TABLE snap_comments (id INTEGER PRIMARY KEY, img_id INTEGER, is_approved INTEGER DEFAULT 1, is_spam INTEGER DEFAULT 0)");
$pdo->exec("CREATE TABLE snap_settings (setting_key TEXT PRIMARY KEY, setting_val TEXT)");
$pdo->exec("CREATE TABLE snap_pages (id INTEGER PRIMARY KEY, slug TEXT, title TEXT, content TEXT, image_asset TEXT, image_size TEXT, image_align TEXT, image_shadow INTEGER, menu_order INTEGER DEFAULT 0, created_at TEXT, is_active INTEGER DEFAULT 1)");
$pdo->exec("INSERT INTO snap_images (id, img_title, img_slug, img_file, img_thumb_aspect, img_thumb_square, img_width, img_height) VALUES (12, 'Sample Photo', 'sample-photo', 'img_uploads/sample.jpg', 'img_uploads/thumbs/a_sample.jpg', 'img_uploads/thumbs/t_sample.jpg', 1600, 1067)");

$manifest = json_decode((string)file_get_contents($root . '/skins/scroll/manifest.json'), true);

$renderScrollArchive = static function (string $masonryUseThumbs) use ($pdo, $root, $manifest): string {
    $settings = [
        'site_name' => 'Scroll Test',
        'active_skin' => 'scroll',
        'masonry_use_thumbs' => $masonryUseThumbs,
    ];
    $input = [
        'view' => 'archive',
        'skin_manifest' => is_array($manifest) ? $manifest : [],
        'settings' => $settings,
    ];

    $prepared = snapsmack_public_runtime($pdo, $input, $settings);
    $view = [
        'site' => [
            'site_name' => 'Scroll Test',
            'tagline' => '',
            'language' => 'en',
            'direction' => 'ltr',
            'skin_style_url' => '/skins/scroll/style.css',
            'footer' => ['lowercase' => false],
            'registered_assets' => ['scripts' => [], 'styles' => []],
            'owner_custom_code' => '',
            'skin_presentation' => ['options' => ['scroll_wall_layout' => 'columns'], 'scroll' => []],
        ],
        'response' => $prepared,
    ];

    ob_start();
    include $root . '/skins/scroll/layout.php';
    return (string)ob_get_clean();
};

echo "SCROLL masonry_use_thumbs:\n";
$htmlThumbs = $renderScrollArchive('1');
$check('masonry_use_thumbs=1 renders aspect thumb src', str_contains($htmlThumbs, 'src="img_uploads/thumbs/a_sample.jpg"'));
$check('masonry_use_thumbs=1 does not force full original src', !str_contains($htmlThumbs, 'src="img_uploads/sample.jpg"'));

$htmlFull = $renderScrollArchive('0');
$check('masonry_use_thumbs=0 renders full-size original src', str_contains($htmlFull, 'src="img_uploads/sample.jpg"'));
$check('masonry_use_thumbs=0 omits srcset (original_only)', !str_contains($htmlFull, 'srcset='));

$layoutSrc = (string)file_get_contents($root . '/skins/scroll/layout.php');
$check('scroll/layout.php reads archive_masonry_url', str_contains($layoutSrc, 'archive_masonry_url'));
$check('scroll/layout.php passes archive_masonry_original', str_contains($layoutSrc, 'archive_masonry_original'));

if ($failures !== []) {
    fwrite(STDERR, "FAIL: " . count($failures) . " check(s) failed.\n");
    exit(1);
}
echo "PASS: scroll masonry_use_thumbs regression.\n";

// ===== SNAPSMACK EOF =====
