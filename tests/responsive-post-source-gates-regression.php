<?php
declare(strict_types=1);

// SNAPSMACK_EOF_HEADER
// Last non-empty line must be: // ===== SNAPSMACK EOF =====

$root = dirname(__DIR__);
define('BASE_URL', '/');
require_once $root . '/core/skin-render-helpers.php';
require_once $root . '/core/public-controller.php';
require_once $root . '/core/smacktalk-public-controller.php';
require_once $root . '/core/image-srcset.php';

function checkPostSourceGate(bool $condition, string $description): void {
    if (!$condition) throw new RuntimeException($description);
    echo "PASS $description\n";
}

$media = sys_get_temp_dir() . '/snap-post-source-' . bin2hex(random_bytes(8));
mkdir($media . '/img_uploads', 0700, true);
$onePixel = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aD1sAAAAASUVORK5CYII=', true);
$derivative = $media . '/img_uploads/a_photo.png';
try {
    file_put_contents($derivative, $onePixel);
    $photo = ['id' => 1, 'img_file' => 'img_uploads/photo.png',
        'img_thumb_aspect' => 'img_uploads/a_photo.png', 'img_width' => 2, 'img_height' => 2];
    $defaultSizes = '(max-width: 768px) 100vw, min(92vh, 900px)';
    foreach ([['malformed'], '', ' '] as $invalidSizes) {
        $display = snap_grid_modal_display_sources($photo, ['features' => ['modal_photo_sizes' => $invalidSizes]], $media);
        checkPostSourceGate(($display['sizes'] ?? null) === $defaultSizes, 'invalid modal sizes use the common default');
    }
    $display = snap_grid_modal_display_sources($photo, ['features' => ['modal_photo_sizes' => '60vw']], $media);
    checkPostSourceGate(($display['sizes'] ?? null) === '60vw', 'a valid modal sizes declaration is retained');
} finally {
    unlink($derivative);
    rmdir($media . '/img_uploads');
    rmdir($media);
}

$pdo = class_exists('Pdo\\Sqlite') ? \Pdo\Sqlite::connect('sqlite::memory:') : new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$now = static fn() => '2026-12-20 00:00:00';
if ($pdo instanceof \Pdo\Sqlite) $pdo->createFunction('NOW', $now, 0);
else $pdo->sqliteCreateFunction('NOW', $now, 0);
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
$pdo->exec("INSERT INTO snap_images (id,img_slug,img_title,img_file,img_status,img_date,img_thumb_aspect,img_width,img_height,sort_order)
    VALUES (1,'photo','Photo','img_uploads/photo.png','published','2024-03-20','img_uploads/a_photo.png',2,2,0)");
$pdo->exec("INSERT INTO snap_posts (id,slug,title,post_type,status,created_at,allow_comments,content,
    featured_image_id,show_featured_image,cover_zoom) VALUES (1,'post','Post','longform','published','2024-03-20',0,'',1,1,100)");
$repository = new SnapPublicRepository($pdo);

$fragment = snapsmack_grid_modal_photo_response($repository, $photo, [], [], 1, true, 'slickr');
$landing = snapsmack_grid_modal_photo_response($repository, $photo, [], [], 1, false, 'slickr');
checkPostSourceGate(array_key_exists('post_display', $fragment['item']), 'the single-photo fragment enters display source preparation');
checkPostSourceGate(!array_key_exists('post_display', $landing['item']), 'the full page leaves display sources alone');

$manifest = ['features' => ['post_cover_sizes' => '60vw'], 'cover_aspect' => '1/1'];
$cover = static fn (?array $preview = null) => snapsmack_smacktalk_single($pdo, [], '/', 'post', 1, $preview, $manifest)['post'] ?? [];
$normal = $cover();
checkPostSourceGate(array_key_exists('cover_display', $normal), 'an unzoomed cover that fits the frame enters display source preparation');
$preview = $pdo->query('SELECT * FROM snap_posts WHERE id=1')->fetch(PDO::FETCH_ASSOC);
checkPostSourceGate(!array_key_exists('cover_display', $cover($preview)), 'an editor preview leaves display sources alone');

$pdo->exec("UPDATE snap_posts SET cover_zoom=150 WHERE id=1");
$zoomed = $cover();
checkPostSourceGate(!array_key_exists('cover_display', $zoomed) && $zoomed['cover_zoom'] === 150,
    'a zoomed cover retains the original');

$pdo->exec("UPDATE snap_posts SET cover_zoom=100 WHERE id=1");
$pdo->exec("UPDATE snap_images SET img_width=4 WHERE id=1");
$wide = $cover();
checkPostSourceGate(!array_key_exists('cover_display', $wide) && $wide['cover_url'] === $normal['cover_url'],
    'a source wider than the frame retains the original');

// ===== SNAPSMACK EOF =====
