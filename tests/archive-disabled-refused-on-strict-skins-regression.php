<?php
declare(strict_types=1);
/**
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 */
/**
 * DEFAULT LAYOUT -> DISABLED turns the archive off on strict photoblog skins.
 *
 * PM 16620 item 4. archive.php sends a disabled archive home (302) and so
 * does the SMACKTALK controller; the photoblog strict controller served the
 * archive anyway, so CHAPLIN kept /archive with the setting on Disabled.
 * Executed: the real controller and runtime request parsing, on the same
 * in-memory fixture as archive-filter-strict-regression.php (borrowed).
 */
$root = dirname(__DIR__);
if (!defined('BASE_URL')) define('BASE_URL', 'https://example.test/');
foreach (['trusted-html', 'skin-render-helpers', 'public-repository', 'public-controller', 'public-runtime', 'archive-filter'] as $f) {
    require_once $root . '/core/' . $f . '.php';
}

$opts = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION];
$pdo = class_exists('Pdo\Sqlite') ? Pdo\Sqlite::connect('sqlite::memory:', null, null, $opts) : new PDO('sqlite::memory:', null, null, $opts);
$pdo->createFunction('NOW', static fn(): string => date('Y-m-d H:i:s'), 0);
$pdo->exec("CREATE TABLE snap_images (
    id INTEGER PRIMARY KEY, img_title TEXT, img_slug TEXT, img_alt TEXT, img_file TEXT,
    img_width INTEGER DEFAULT 0, img_height INTEGER DEFAULT 0,
    img_thumb_square TEXT DEFAULT '', img_thumb_aspect TEXT DEFAULT '',
    img_orientation INTEGER DEFAULT 0, allow_comments INTEGER DEFAULT 1,
    img_status TEXT DEFAULT 'published', img_date TEXT DEFAULT '2024-02-25 16:40:00',
    img_description TEXT DEFAULT '', sort_order INTEGER DEFAULT 0,
    exclude_from_archive INTEGER DEFAULT 0, img_date_posted TEXT DEFAULT NULL,
    post_id INTEGER DEFAULT NULL, user_id INTEGER DEFAULT NULL)");
$pdo->exec("CREATE TABLE snap_albums (id INTEGER PRIMARY KEY, album_name TEXT, album_description TEXT DEFAULT '', featured_post_id INTEGER NULL, view_count INTEGER DEFAULT 0)");
$pdo->exec("CREATE TABLE snap_image_album_map (image_id INTEGER, album_id INTEGER)");
$pdo->exec("CREATE TABLE snap_image_cat_map (image_id INTEGER, cat_id INTEGER)");
$pdo->exec("CREATE TABLE snap_collection_items (collection_id INTEGER, item_type TEXT, item_id INTEGER)");
$pdo->exec("CREATE TABLE snap_posts (id INTEGER PRIMARY KEY, signature_image_id INTEGER NULL, status TEXT DEFAULT 'published', created_at TEXT DEFAULT '2024-01-01 00:00:00')");
$pdo->exec("CREATE TABLE snap_settings (setting_key TEXT PRIMARY KEY, setting_val TEXT)");
// The controller builds the site menu before the archive; it needs these.
$pdo->exec("CREATE TABLE snap_pages (id INTEGER PRIMARY KEY, slug TEXT, title TEXT, content TEXT, image_asset TEXT, image_size TEXT, image_align TEXT, image_shadow INTEGER, menu_order INTEGER DEFAULT 0, created_at TEXT, is_active INTEGER DEFAULT 1)");
// Eleven photographs, as in Codex's fixture. Two are in category 6.
for ($i = 1; $i <= 11; $i++) {
    $pdo->exec("INSERT INTO snap_images (id, img_title, img_slug, img_file, user_id) VALUES ($i, 'P$i', 'p$i', 'img_uploads/p$i.jpg', " . ($i <= 3 ? 7 : 8) . ")");
}
$pdo->exec("INSERT INTO snap_image_cat_map VALUES (2,6),(5,6),(5,9),(8,9)");
$pdo->exec("INSERT INTO snap_albums (id, album_name) VALUES (3, 'Doors')");
$pdo->exec("INSERT INTO snap_image_album_map VALUES (5,3),(8,3)");
$pdo->exec("INSERT INTO snap_collection_items VALUES (40,'album',3)");

$repo = new SnapPublicRepository($pdo);
$fails = 0;
function adt(bool $ok, string $what): void { global $fails; echo ($ok ? '  PASS  ' : '  FAIL  ') . $what . "\n"; if (!$ok) $fails++; }
$ask = static function (array $settings) use ($repo): array {
    $request = snapsmack_public_parse_request(snapsmack_public_runtime_request(['view' => 'archive', 'page' => 1]));
    return snapsmack_public_controller($repo, $request, $settings);
};
$off = $ask(['archive_layout' => 'none']);
adt(($off['redirect'] ?? '') === BASE_URL && ($off['status'] ?? 0) === 302, 'Disabled: the archive answers 302 to the home page');
adt(!isset($off['items']), 'Disabled: no photographs are served');
foreach (['thumbs', 'masonry', 'square', 'cropped'] as $layout) {
    $on = $ask(['archive_layout' => $layout]);
    adt(($on['kind'] ?? '') === 'archive' && empty($on['redirect']), "{$layout}: the archive is served as before");
}
$unset = $ask([]);
adt(($unset['kind'] ?? '') === 'archive', 'never set: the archive is served as before');
$runtime = (string)@file_get_contents($root . '/core/public-runtime.php');
$index = (string)@file_get_contents($root . '/index.php');
adt(str_contains($runtime, "if (!empty(\$response['redirect'])) return \$response;"), 'the runtime hands a redirect straight back');
adt(str_contains($index, "header('Location: ' . \$_public['redirect'], true, (int)(\$_public['status'] ?? 302));"), 'index.php sends it');
echo $fails === 0 ? "Disabled archive is refused on strict skins: PASS\n" : "Disabled archive is refused on strict skins: FAIL ({$fails}).\n";
exit($fails === 0 ? 0 : 1);

// ===== SNAPSMACK EOF =====
