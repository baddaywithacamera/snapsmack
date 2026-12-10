<?php
/**
 * SNAPSMACK - Thumbnail regeneration utility
 *
 * Generates two thumbnail variants per image:
 *   t_ — square centre-crop        (SNAPSMACK_THUMB_SQUARE, default 400)
 *   a_ — aspect-preserved long side (SNAPSMACK_THUMB_ASPECT_LONG, default 900)
 *
 * Requires authentication. Generates thumbnails in subdirectories per image folder.
 */

/**
 * SNAPSMACK_EOF_HEADER
 *     <?php // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 * Missing or different = truncated/corrupted. Restore before saving.
 */


require_once 'core/auth-smack.php';

// --- ACCESS CONTROL ---
// Ensure user is authenticated before running intensive file operations
if (!isset($_SESSION['user_id'])) {
    die("Access Denied.");
}

// --- CONFIGURATION ---
// Thumbnail dimension parameters. Read from the library-wide constants so this
// tool can never drift from the live uploaders again (the old 400/600 split).
// Regenerating writes t_/a_ to the SAME paths, so it OVERWRITES the previous
// (400px) thumbnails in place — no orphaned files, no deletion step needed.
$square_size   = defined('SNAPSMACK_THUMB_SQUARE')      ? SNAPSMACK_THUMB_SQUARE      : 400;
$aspect_long   = defined('SNAPSMACK_THUMB_ASPECT_LONG') ? SNAPSMACK_THUMB_ASPECT_LONG : 900;

// Big libraries can outrun PHP's default time limit; this is an admin-gated,
// run-once utility, so lift it. Optional ?offset=&limit= chunks a huge library
// across several gentler passes instead of one long grind.
set_time_limit(0);
$_bf_offset = max(0, (int)($_GET['offset'] ?? 0));
$_bf_limit  = max(0, (int)($_GET['limit']  ?? 0));   // 0 = all remaining

// --- IMAGE LOOKUP ---
// Retrieve all image file paths from the database
$_bf_sql = "SELECT img_file FROM snap_images ORDER BY id ASC";
if ($_bf_limit > 0)  $_bf_sql .= " LIMIT {$_bf_limit} OFFSET {$_bf_offset}";
elseif ($_bf_offset) $_bf_sql .= " LIMIT 18446744073709551615 OFFSET {$_bf_offset}";
$stmt = $pdo->query($_bf_sql);
$images = $stmt->fetchAll();

// SS-1880: also backfill t_ + a_ for rotated long-form derivatives on disk.
if ($_bf_offset === 0 && $_bf_limit === 0 && is_dir(__DIR__ . '/img_uploads/longform-rotations')) {
    $rot_it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator(__DIR__ . '/img_uploads/longform-rotations', FilesystemIterator::SKIP_DOTS)
    );
    $root_len = strlen(__DIR__ . DIRECTORY_SEPARATOR);
    foreach ($rot_it as $rot_file) {
        if (!$rot_file->isFile()) continue;
        $rel = str_replace('\\', '/', substr($rot_file->getPathname(), $root_len));
        if (str_contains($rel, '/thumbs/')) continue;
        if (preg_match('/\.(jpe?g|png|webp)$/i', $rel)) {
            $images[] = ['img_file' => $rel];
        }
    }
}

// --- PROGRESS UI ---
// Basic HTML output for progress logging
echo "<html><head><title>SnapSmack Backfill</title>";
echo "<style>body{background:#1a1a1a;color:#ccc;font-family:monospace;padding:20px;} .success{color:#39FF14;} .info{color:#00bfff;} .warn{color:#ffaa00;}</style></head><body>";
echo "<h2>MULTI-LAYOUT THUMBNAIL BACKFILL</h2>";
echo "<p class='info'>GENERATING: t_ ({$square_size}x{$square_size} square) + a_ ({$aspect_long}px long side, aspect preserved) — overwrites old thumbnails in place</p><hr>";

$processed = 0;
$skipped = 0;

// --- PROCESSING LOOP ---
// Iterates through each image and generates both thumbnail variants
foreach ($images as $img) {
    $file = $img['img_file'];

    // Verify source file exists before processing
    if (!file_exists($file)) {
        echo "<span class='warn'>SKIPPING:</span> $file (Original missing)<br>";
        $skipped++;
        continue;
    }

    // --- PATH & DIRECTORY SETUP ---
    // Ensures thumbs subdirectory exists for each image folder
    $path_info = pathinfo($file);
    $thumb_dir = $path_info['dirname'] . '/thumbs';

    if (!is_dir($thumb_dir)) {
        mkdir($thumb_dir, 0755, true);
    }

    // Define output paths for both variants
    $square_path = $thumb_dir . '/t_' . $path_info['basename'];
    $aspect_path = $thumb_dir . '/a_' . $path_info['basename'];

    // --- SOURCE IMAGE SETUP ---
    // Load image metadata and create resource based on file type
    list($w, $h) = getimagesize($file);
    $mime = mime_content_type($file);

    switch ($mime) {
        case 'image/jpeg': $src = imagecreatefromjpeg($file); break;
        case 'image/png':  $src = imagecreatefrompng($file);  break;
        case 'image/webp': $src = imagecreatefromwebp($file); break;
        default:
            echo "<span class='warn'>ERROR:</span> Unsupported type for $file<br>";
            continue 2;
    }

    // --- SQUARE THUMBNAIL ---
    // 400x400 center-cropped variant for square grid layout
    if ($w > $h) {
        $src_x = ($w - $h) / 2;
        $src_y = 0;
        $src_w = $src_h = $h;
    } else {
        $src_x = 0;
        $src_y = ($h - $w) / 2;
        $src_w = $src_h = $w;
    }

    $t_dst = imagecreatetruecolor($square_size, $square_size);

    if ($mime == 'image/png' || $mime == 'image/webp') {
        imagealphablending($t_dst, false);
        imagesavealpha($t_dst, true);
    }

    imagecopyresampled(
        $t_dst, $src,
        0, 0, $src_x, $src_y,
        $square_size, $square_size,
        $src_w, $src_h
    );

    if ($mime === 'image/jpeg') {
        imagejpeg($t_dst, $square_path, 82);
    } elseif ($mime === 'image/png') {
        imagepng($t_dst, $square_path, 8);
    } else {
        imagewebp($t_dst, $square_path, 78);
    }
    imagedestroy($t_dst);

    // --- ASPECT-PRESERVED THUMBNAIL ---
    // 400px on the long side, preserves aspect ratio for cropped and masonry layouts
    if ($w >= $h) {
        // Landscape or square: width is the long side
        $a_w = $aspect_long;
        $a_h = round($h * ($aspect_long / $w));
    } else {
        // Portrait: height is the long side
        $a_h = $aspect_long;
        $a_w = round($w * ($aspect_long / $h));
    }

    // Don't upscale images smaller than the long-side target
    if ($w < $aspect_long && $h < $aspect_long) {
        $a_w = $w;
        $a_h = $h;
    }

    $a_dst = imagecreatetruecolor($a_w, $a_h);

    if ($mime == 'image/png' || $mime == 'image/webp') {
        imagealphablending($a_dst, false);
        imagesavealpha($a_dst, true);
    }

    imagecopyresampled(
        $a_dst, $src,
        0, 0, 0, 0,
        $a_w, $a_h,
        $w, $h
    );

    if ($mime === 'image/jpeg') {
        imagejpeg($a_dst, $aspect_path, 82);
    } elseif ($mime === 'image/png') {
        imagepng($a_dst, $aspect_path, 8);
    } else {
        imagewebp($a_dst, $aspect_path, 78);
    }
    imagedestroy($a_dst);

    // Free source image resource
    imagedestroy($src);

    $processed++;
    echo "<span class='success'>PROCESSED:</span> t_ + a_ → " . $path_info['basename'] . "<br>";

    // Flush buffer for real-time progress monitoring
    flush();
}

// --- COMPLETION REPORT ---
echo "<hr>";
echo "<h3>BACKFILL COMPLETE.</h3>";
echo "<p class='info'>Processed: {$processed} | Skipped: {$skipped}</p>";
echo "<p class='warn'>NOTE: Old wall_ prefix thumbnails are no longer generated.<br>";
echo "The floating gallery loads full-resolution images directly.<br>";
echo "You can safely delete any existing wall_* files from your thumbs directories.</p>";
echo "<p>You can now delete this file from your server.</p>";
echo "</body></html>";
?>
<?php // ===== SNAPSMACK EOF =====
