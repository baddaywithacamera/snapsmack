<?php
/**
 * SNAPSMACK - Photo Editor Save Endpoint
 *
 * Receives a canvas blob from ss-engine-photo-editor.js, overwrites the
 * web-size image, and regenerates square + aspect thumbnails. The original
 * full-resolution upload is not touched — only the web copy and thumbs.
 */

/**
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 * Missing or different = truncated/corrupted. Restore before saving.
 */


require_once __DIR__ . '/auth-smack.php';

header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo json_encode(['ok' => false, 'error' => 'POST required']);
    exit;
}

$post_id = (int)($_POST['post_id'] ?? 0);
if (!$post_id) {
    echo json_encode(['ok' => false, 'error' => 'Missing post_id']);
    exit;
}

if (empty($_FILES['image']) || $_FILES['image']['error'] !== UPLOAD_ERR_OK) {
    echo json_encode(['ok' => false, 'error' => 'No image uploaded']);
    exit;
}

// Look up the image record
$stmt = $pdo->prepare("SELECT id, img_file, img_width, img_height FROM snap_images WHERE post_id = ? LIMIT 1");
$stmt->execute([$post_id]);
$img = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$img) {
    echo json_encode(['ok' => false, 'error' => 'Image not found']);
    exit;
}

$dest_path = $img['img_file'];
$dir       = dirname($dest_path);
$base      = basename($dest_path);
$thumb_dir = $dir . '/thumbs';

// ── SAVE WEB COPY ────────────────────────────────────────────────────────
$tmp = $_FILES['image']['tmp_name'];
$bytes = (string)file_get_contents($tmp);
// SS-1151 / SS-1805: content type, header size and the 16 MP ceiling are
// checked BEFORE GD decodes anything.
require_once __DIR__ . '/image-admit.php';
$admit = snapsmack_image_admit_bytes($bytes);
if (empty($admit['ok'])) {
    echo json_encode(['ok' => false, 'error' => $admit['error']]);
    exit;
}
$src = imagecreatefromstring($bytes);

if (!$src) {
    echo json_encode(['ok' => false, 'error' => 'Invalid image data']);
    exit;
}

$new_w = imagesx($src);
$new_h = imagesy($src);

// The owner's own size limit, the same rule every upload follows (SS-1974).
// This read a setting nothing ever saved and fell back to 1900, so every edit
// shrank the stored photograph.
require_once __DIR__ . '/image-limits.php';
$limit_settings = $pdo->query("SELECT setting_key, setting_val FROM snap_settings")->fetchAll(PDO::FETCH_KEY_PAIR);
[$limit_w, $limit_h] = snapsmack_upload_size_limits($limit_settings);
$max_size = $new_w >= $new_h ? $limit_w : $limit_h;

// Scale down only if larger than that limit and the owner has resizing on.
if (($limit_settings['image_resize_enabled'] ?? '1') !== '0' && max($new_w, $new_h) > $max_size) {
    if ($new_w >= $new_h) {
        $scale = $max_size / $new_w;
    } else {
        $scale = $max_size / $new_h;
    }
    $scaled_w = (int)round($new_w * $scale);
    $scaled_h = (int)round($new_h * $scale);
    $scaled = imagecreatetruecolor($scaled_w, $scaled_h);
    imagecopyresampled($scaled, $src, 0, 0, 0, 0, $scaled_w, $scaled_h, $new_w, $new_h);
    $src = $scaled;
    $new_w = $scaled_w;
    $new_h = $scaled_h;
}

// The editor submits newly rendered pixels. Use the submitted colour profile,
// never the previous photograph's profile.
require_once __DIR__ . '/image-icc.php';
// SS-1422: the thumbnail sizes, with the fallback core/constants.php cannot
// give a site that updates (it is a protected path).
require_once __DIR__ . '/thumb-generator.php';
$icc = snap_icc_read($tmp, $admit['mime']);
if (!snap_icc_encode($src, $dest_path, 'image/jpeg', 92, $icc)) {
    echo json_encode(['ok' => false, 'error' => 'Could not save the processed photograph.']);
    exit;
}

// ── REGENERATE THUMBNAILS ────────────────────────────────────────────────
if (!is_dir($thumb_dir)) {
    mkdir($thumb_dir, 0755, true);
}

// Square thumbnail (t_)
$sq_size = SNAPSMACK_THUMB_SQUARE;   // SS-1422: was 300, the library-wide square is 400
$sq_thumb = imagecreatetruecolor($sq_size, $sq_size);
$crop_dim = min($new_w, $new_h);
$crop_x   = (int)(($new_w - $crop_dim) / 2);
$crop_y   = (int)(($new_h - $crop_dim) / 2);
imagecopyresampled($sq_thumb, $src, 0, 0, $crop_x, $crop_y, $sq_size, $sq_size, $crop_dim, $crop_dim);
snap_icc_encode($sq_thumb, $thumb_dir . '/t_' . $base, 'image/jpeg', 85, $icc);

// Aspect thumbnail (a_). SS-1422: the library-wide long side, and a photo
// already within it keeps its own size, as core/thumb-generator.php does.
$asp_max = SNAPSMACK_THUMB_ASPECT_LONG;
if ($new_w <= $asp_max && $new_h <= $asp_max) {
    $asp_w = $new_w;
    $asp_h = $new_h;
} elseif ($new_w >= $new_h) {
    $asp_w = $asp_max;
    $asp_h = (int)round($new_h * ($asp_max / $new_w));
} else {
    $asp_h = $asp_max;
    $asp_w = (int)round($new_w * ($asp_max / $new_h));
}
$asp_thumb = imagecreatetruecolor($asp_w, $asp_h);
imagecopyresampled($asp_thumb, $src, 0, 0, 0, 0, $asp_w, $asp_h, $new_w, $new_h);
snap_icc_encode($asp_thumb, $thumb_dir . '/a_' . $base, 'image/jpeg', 85, $icc);


// ── UPDATE DB ────────────────────────────────────────────────────────────
$pdo->prepare("UPDATE snap_images SET img_width = ?, img_height = ?, img_thumb_square = ?, img_thumb_aspect = ? WHERE id = ?")
    ->execute([$new_w, $new_h, $thumb_dir . '/t_' . $base, $thumb_dir . '/a_' . $base, $img['id']]);

echo json_encode([
    'ok'     => true,
    'path'   => $dest_path,
    'width'  => $new_w,
    'height' => $new_h,
]);
// ===== SNAPSMACK EOF =====
