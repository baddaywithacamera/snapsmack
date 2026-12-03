<?php
declare(strict_types=1);
// SNAPSMACK_EOF_HEADER
// Last non-empty line must be the PHP SNAPSMACK EOF marker.

/**
 * SS-1762: the rows behind the longform MOSAIC picker carry each mosaic's own
 * photos, in saved order, with the editor's thumbnail rule.
 *
 * Runs the real snap_mosaic_picker_rows() against an in-memory database, and
 * checks smack-post-long.php?ajax=mosaics answers with it.
 */

if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
    echo "SKIP mosaic picker rows: PDO SQLite is unavailable.\n";
    exit(0);
}

require_once __DIR__ . '/../core/mosaic-contract.php';

$fail = 0;
$check = static function (string $what, bool $ok) use (&$fail): void {
    echo ($ok ? 'PASS ' : 'FAIL ') . $what . "\n";
    if (!$ok) $fail++;
};

if (!function_exists('snap_mosaic_picker_rows')) {
    echo "FAIL snap_mosaic_picker_rows() is not defined; the picker has no photos to show (SS-1762)\n";
    exit(1);
}

$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec("CREATE TABLE snap_mosaics (id INTEGER PRIMARY KEY, title TEXT, asset_ids TEXT, updated_at TEXT)");
$pdo->exec("CREATE TABLE snap_images (id INTEGER PRIMARY KEY, img_file TEXT, img_thumb_aspect TEXT)");
$pdo->exec("INSERT INTO snap_images VALUES
    (1, 'img_uploads/p.jpg', 'img_uploads/thumbs/a_p.jpg'),
    (3, 'img_uploads/s.jpg', 'img_uploads/thumbs/a_s.jpg'),
    (4, 'img_uploads/l.jpg', ''),
    (5, 'img_uploads/b.jpg', NULL)");
$pdo->exec("INSERT INTO snap_mosaics VALUES
    (1, 'Happy Halloween 2026', '[1,3,4,5]', '2026-12-02 10:00:00'),
    (2, 'Has a deleted photo', '[3,99,1]', '2026-12-01 10:00:00'),
    (3, 'Broken ids', 'not json', '2026-11-01 10:00:00'),
    (4, 'Long', '[1,3,4,5,1,3,4,5,1,3]', '2026-10-01 10:00:00')");

$rows = snap_mosaic_picker_rows($pdo);
$byId = [];
foreach ($rows as $r) $byId[$r['id']] = $r;

$check('rows come newest-updated first, as before', array_column($rows, 'id') === [1, 2, 3, 4]);
$check('THE FAULT: mosaic #1 carries its own photo ids, in saved order',
    array_column($byId[1]['photos'], 'id') === [1, 3, 4, 5]);
$check('the light aspect thumb is used where there is one',
    $byId[1]['photos'][1]['path'] === 'img_uploads/thumbs/a_s.jpg');
$check('the original is used where the thumb is empty or NULL',
    $byId[1]['photos'][2]['path'] === 'img_uploads/l.jpg' && $byId[1]['photos'][3]['path'] === 'img_uploads/b.jpg');
$check('photo_count is the full saved count', $byId[1]['photo_count'] === 4 && $byId[4]['photo_count'] === 10);
$check('a photo deleted since is left out, the rest keep their order',
    array_column($byId[2]['photos'], 'id') === [3, 1] && $byId[2]['photo_count'] === 3);
$check('unreadable asset_ids give an empty strip, not an error',
    $byId[3]['photos'] === [] && $byId[3]['photo_count'] === 0);
$check('the strip is capped at 8', count($byId[4]['photos']) === 8);
$check('title and id are unchanged', $byId[1]['title'] === 'Happy Halloween 2026' && $byId[1]['id'] === 1);
$check('the raw asset_ids column is not sent to the browser', !array_key_exists('asset_ids', $byId[1]));

$page = (string)file_get_contents(dirname(__DIR__) . '/smack-post-long.php');
$check('smack-post-long.php?ajax=mosaics answers with snap_mosaic_picker_rows()',
    str_contains($page, 'echo json_encode(snap_mosaic_picker_rows($pdo));'));

echo "\n";
if ($fail) { echo "FAILED ({$fail})\n"; exit(1); }
echo "ALL PASS\n";

// NOT CHECKED here: the picker in a real browser.

// ===== SNAPSMACK EOF =====
