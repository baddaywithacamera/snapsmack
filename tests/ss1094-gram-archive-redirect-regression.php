<?php
declare(strict_types=1);

// SNAPSMACK_EOF_HEADER
// Last non-empty line must be: // ===== SNAPSMACK EOF =====

/**
 * SS-1094: GRAMOFSMACK skins (instagram_mode: true) must redirect /archive home
 * rather than serving an archive page.
 */

$root = dirname(__DIR__);
require_once $root . '/core/skin-settings.php';
require_once $root . '/core/skin-manifest.php';
require_once $root . '/core/skin-render-helpers.php';
require_once $root . '/core/skin-view-contract.php';
require_once $root . '/core/public-controller.php';

if (!defined('BASE_URL')) define('BASE_URL', 'https://example.test/');

$pass = 0;
$fail = 0;

function ar_test(bool $ok, string $what): void {
    global $pass, $fail;
    if ($ok) {
        $pass++;
        echo "  [ok] $what\n";
    } else {
        $fail++;
        echo "  [FAIL] $what\n";
    }
}

$pdo = new PDO('sqlite::memory:');
@$pdo->sqliteCreateFunction('NOW', static fn(): string => '2026-01-01 00:00:00');
$pdo->exec('CREATE TABLE snap_pages (id INTEGER PRIMARY KEY, slug TEXT, title TEXT, content TEXT, image_asset TEXT, image_size TEXT, image_align TEXT, image_shadow TEXT, is_active INTEGER, menu_order INTEGER, created_at TEXT)');
$pdo->exec('CREATE TABLE snap_posts (id INTEGER PRIMARY KEY, status TEXT, post_type TEXT, signature_image_id INTEGER, created_at TEXT)');
$pdo->exec('CREATE TABLE snap_images (id INTEGER PRIMARY KEY, img_slug TEXT, img_title TEXT, img_alt TEXT, img_description TEXT, img_status TEXT, img_date TEXT, img_file TEXT, img_thumb_square TEXT, img_thumb_aspect TEXT, img_width INTEGER, img_height INTEGER, img_orientation INTEGER, allow_comments INTEGER, sort_order INTEGER, img_display_options TEXT, post_id INTEGER)');
$pdo->exec('CREATE TABLE snap_image_categories (image_id INTEGER, cat_id INTEGER)');
$pdo->exec('CREATE TABLE snap_image_albums (image_id INTEGER, album_id INTEGER)');
$pdo->exec("INSERT INTO snap_images VALUES (1, 'one', 'One', '', '', 'published', '2026-01-01 00:00:00', 'a.jpg', 'a.jpg', 'a.jpg', 800, 800, 2, 1, 0, '', NULL)");
$repo = new SnapPublicRepository($pdo);

$gramRes = snapsmack_public_controller($repo, ['route' => 'archive'], [
    'active_skin' => 'photogram',
    'archive_layout' => 'thumbs',
]);
ar_test(($gramRes['status'] ?? 0) === 302 && ($gramRes['kind'] ?? '') === 'redirect', 'GRAMOFSMACK (photogram) /archive redirects 302 home');

$beatRes = snapsmack_public_controller($repo, ['route' => 'archive'], [
    'active_skin' => 'beatbox',
    'archive_layout' => 'thumbs',
]);
ar_test(($beatRes['status'] ?? 0) === 302 && ($beatRes['kind'] ?? '') === 'redirect', 'GRAMOFSMACK (beatbox) /archive redirects 302 home');

$stdRes = snapsmack_public_controller($repo, ['route' => 'archive'], [
    'active_skin' => '50-shades-of-noah-grey',
    'archive_layout' => 'thumbs',
]);
ar_test(($stdRes['status'] ?? 0) === 200 && ($stdRes['kind'] ?? '') === 'archive', 'SMACKONEOUT (50-shades-of-noah-grey) /archive still returns 200 archive');

$missingRes = snapsmack_public_controller($repo, ['route' => 'archive'], [
    'active_skin' => 'nonexistent-skin-ss1094',
    'archive_layout' => 'thumbs',
]);
ar_test(($missingRes['status'] ?? 0) === 200 && ($missingRes['kind'] ?? '') === 'archive', 'missing manifest falls back safely to 200 archive');

$tmpSkinDir = $root . '/skins/ss1094-no-archive-test';
@mkdir($tmpSkinDir, 0777, true);
file_put_contents($tmpSkinDir . '/manifest.json', json_encode([
    'schema_version' => 2,
    'name' => 'SS1094 Test',
    'version' => '0.1.0',
    'features' => ['instagram_mode' => false, 'supports_archive' => false],
]));
try {
    $noArchRes = snapsmack_public_controller($repo, ['route' => 'archive'], [
        'active_skin' => 'ss1094-no-archive-test',
        'archive_layout' => 'thumbs',
    ]);
    ar_test(($noArchRes['status'] ?? 0) === 302 && ($noArchRes['kind'] ?? '') === 'redirect', 'non-gram skin with supports_archive === false redirects 302 home');
} finally {
    @unlink($tmpSkinDir . '/manifest.json');
    @rmdir($tmpSkinDir);
}

echo ($fail === 0 ? "PASS" : "FAIL") . ": SS-1094 GRAMOFSMACK archive redirect ($pass ok, $fail fail).\n";
exit($fail === 0 ? 0 : 1);
// ===== SNAPSMACK EOF =====
