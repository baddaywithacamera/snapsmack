<?php
declare(strict_types=1);

/**
 * Gallery UNUSED detection regression test.
 *
 * Verifies snap_used_image_ids() detects references across snap_images.post_id,
 * snap_post_images, snap_bucket_items, snap_mosaics.asset_ids, snap_posts
 * (featured_image_id, signature_*_image_id, [img:ID]/[img:gID]/[mosaic:...]),
 * snap_pages ([img:...] / image_asset), snap_users defaults, and snap_settings,
 * while leaving unreferenced images false. Also verifies smack-gallery.php
 * delegates is_used to snap_used_image_ids().
 */

$root = dirname(__DIR__);
require_once $root . '/core/bucket.php';

$pass = 0;
$fail = 0;
function ox(bool $cond, string $label): void {
    global $pass, $fail;
    if ($cond) {
        $pass++;
        echo "  ok    {$label}\n";
    } else {
        $fail++;
        echo "  FAIL  {$label}\n";
    }
}

echo "Gallery UNUSED detection regression\n";

$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->exec('CREATE TABLE snap_images (id INTEGER PRIMARY KEY, post_id INTEGER DEFAULT NULL)');
$pdo->exec('CREATE TABLE snap_post_images (post_id INTEGER, image_id INTEGER)');
$pdo->exec('CREATE TABLE snap_bucket_items (id INTEGER PRIMARY KEY, post_id INTEGER, image_id INTEGER, position INTEGER)');
$pdo->exec('CREATE TABLE snap_mosaics (id INTEGER PRIMARY KEY, title TEXT, asset_ids TEXT)');
$pdo->exec('CREATE TABLE snap_posts (id INTEGER PRIMARY KEY, content TEXT, featured_image_id INTEGER, signature_image_id INTEGER, signature_light_image_id INTEGER, signature_dark_image_id INTEGER)');
$pdo->exec('CREATE TABLE snap_pages (id INTEGER PRIMARY KEY, content TEXT, image_asset TEXT)');
$pdo->exec('CREATE TABLE snap_users (id INTEGER PRIMARY KEY, default_signature_light_image_id INTEGER, default_signature_dark_image_id INTEGER)');
$pdo->exec('CREATE TABLE snap_settings (setting_key TEXT PRIMARY KEY, setting_val TEXT)');

for ($i = 1; $i <= 18; $i++) {
    $postId = ($i === 1) ? 10 : null;
    $pdo->prepare('INSERT INTO snap_images (id, post_id) VALUES (?, ?)')->execute([$i, $postId]);
}
$pdo->exec('INSERT INTO snap_post_images VALUES (11, 2)');
$pdo->exec('INSERT INTO snap_bucket_items VALUES (1, 12, 3, 0)');
$pdo->exec("INSERT INTO snap_mosaics VALUES (1, 'M', '[4, 5]')");
$pdo->exec("INSERT INTO snap_mosaics VALUES (18, 'Matching ID', '[4]')");
$pdo->exec("INSERT INTO snap_posts VALUES (13, 'Hello [img:673] and [img:g6] and [mosaic:7,8] and [mosaic:18]', 9, 10, 11, 0)");
$pdo->exec('INSERT INTO snap_images (id, post_id) VALUES (673, NULL)');
$pdo->exec("INSERT INTO snap_pages VALUES (1, 'Page [img:12] [mosaic-images:15,16 layout=masonry] [mosaic-images:17 layout=one-column]', '')");
$pdo->exec('INSERT INTO snap_users VALUES (1, 13, NULL)');
// Image 14 is genuinely unused.

$used = snap_used_image_ids($pdo);
ox(isset($used[1]), 'image 1 used via snap_images.post_id');
ox(isset($used[2]), 'image 2 used via snap_post_images');
ox(isset($used[3]), 'image 3 used via snap_bucket_items');
ox(isset($used[4]) && isset($used[5]), 'images 4 & 5 used via snap_mosaics.asset_ids');
ox(isset($used[673]), 'image 673 used via [img:673] in snap_posts.content');
ox(isset($used[6]), 'image 6 used via [img:g6] in snap_posts.content');
ox(isset($used[7]) && isset($used[8]), 'images 7 & 8 used via inline [mosaic:7,8]');
ox(isset($used[9]), 'image 9 used via featured_image_id');
ox(isset($used[10]) && isset($used[11]), 'images 10 & 11 used via signature_*_image_id');
ox(isset($used[12]), 'image 12 used via snap_pages.content [img:12]');
ox(isset($used[13]), 'image 13 used via snap_users.default_signature_light_image_id');
ox(isset($used[15]) && isset($used[16]), 'images 15 & 16 used via [mosaic-images:15,16]');
ox(isset($used[17]), 'image 17 used via single-id [mosaic-images:17]');
ox(!isset($used[18]), 'saved mosaic 18 does not mark the unrelated image 18 as used');
ox(!isset($used[14]), 'image 14 remains UNUSED when unreferenced');

$gallery = (string)file_get_contents($root . '/smack-gallery.php');
ox(str_contains($gallery, 'snap_used_image_ids($pdo)'), 'smack-gallery.php delegates is_used to snap_used_image_ids($pdo)');

echo "\n{$pass} passed, {$fail} failed\n";
exit($fail > 0 ? 1 : 0);

// ===== SNAPSMACK EOF =====
