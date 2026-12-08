<?php
/**
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 *
 * STANLEY "Home page image" (Sean, room 14979/14981): the home feed shows the
 * stored 400 px square thumbnail by default, or the full image capped at 75vh.
 *
 * EXECUTED, not read: snapsmack_smacktalk_feed() runs against an in-memory
 * database with the real STANLEY manifest, and the layout's CSS hook and the
 * 75vh rule are checked on the files that ship. Cases: square chosen with a
 * square thumbnail; square chosen without one (falls back to today's image,
 * uncapped); full chosen; no owner choice (the manifest default, square); a
 * skin that declares no option, and the diary (today's image, mode 'original',
 * uncapped); a rotated cover (its rendition's rotated square, or the rotated
 * image when there is none).
 *
 * Run: php -d extension=pdo_sqlite tests/stanley-home-page-image-regression.php
 */

if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
    fwrite(STDERR, "SKIP: no pdo_sqlite. Re-run with -d extension=pdo_sqlite\n");
    exit(0);
}

$root = dirname(__DIR__);
require_once $root . '/core/smacktalk-public-controller.php';
if (!function_exists('snap_route_url_raw')) {
    function snap_route_url_raw(string $route, array $params = []): string { return '/' . $route; }
}

$failures = [];
$checks = 0;
function homeimg_check(bool $ok, string $msg): void {
    global $failures, $checks;
    $checks++;
    if (!$ok) $failures[] = $msg;
}

function homeimg_db(): PDO {
    $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    @$pdo->sqliteCreateFunction('NOW', static fn(): string => '2026-12-08 12:00:00', 0);
    $pdo->exec("CREATE TABLE snap_posts (
        id INTEGER PRIMARY KEY, title TEXT, slug TEXT, description TEXT, content TEXT,
        post_type TEXT NOT NULL DEFAULT 'longform', status TEXT NOT NULL DEFAULT 'published',
        created_at TEXT NOT NULL, updated_at TEXT NOT NULL DEFAULT '2026-01-01 00:00:00',
        featured_image_id INTEGER NULL, allow_comments INTEGER NOT NULL DEFAULT 1,
        exclude_from_archive INTEGER NOT NULL DEFAULT 0)");
    $pdo->exec("CREATE TABLE snap_images (
        id INTEGER PRIMARY KEY, img_file TEXT, img_date TEXT NOT NULL DEFAULT '2026-01-01 00:00:00',
        img_status TEXT NOT NULL DEFAULT 'published', img_width INTEGER DEFAULT 0,
        img_height INTEGER DEFAULT 0, img_thumb_square TEXT, img_thumb_aspect TEXT)");
    $pdo->exec("INSERT INTO snap_images VALUES
        (1,'img_uploads/2026/12/tall.jpg','2026-01-01 00:00:00','published',800,2400,
         'img_uploads/2026/12/thumbs/t_tall.jpg','img_uploads/2026/12/thumbs/a_tall.jpg'),
        (2,'img_uploads/2026/12/nosquare.jpg','2026-01-01 00:00:00','published',1200,800,
         NULL,'img_uploads/2026/12/thumbs/a_nosquare.jpg')");
    $pdo->exec("INSERT INTO snap_posts (id,title,slug,description,content,created_at,featured_image_id) VALUES
        (10,'Tall','tall','d','Body.','2026-12-02 09:00:00',1),
        (11,'No square','no-square','d','Body.','2026-12-01 09:00:00',2)");
    return $pdo;
}

$manifest = json_decode((string)file_get_contents($root . '/skins/stanley/manifest.json'), true);
homeimg_check(($manifest['features']['feed_image_option'] ?? '') === 'home_page_image',
    'STANLEY no longer names its home image option in features.feed_image_option');
homeimg_check(($manifest['options']['home_page_image']['default'] ?? '') === 'square',
    'the Home page image default is not square (Sean set square as the default)');
homeimg_check(array_keys($manifest['options']['home_page_image']['options'] ?? []) === ['square', 'full'],
    'the Home page image choices are not exactly square and full');

$base = 'https://example.test/';
$byId = static function (array $feed): array {
    $out = [];
    foreach ($feed['posts'] ?? [] as $p) $out[(int)$p['id']] = $p;
    return $out;
};

// 1. Square chosen (explicitly).
$posts = $byId(snapsmack_smacktalk_feed(homeimg_db(), ['home_page_image' => 'square'], $base, 1, $manifest));
homeimg_check(($posts[10]['feed_image_url'] ?? '') === $base . 'img_uploads/2026/12/thumbs/t_tall.jpg',
    'square: the feed did not hand over the 400 px square derivative');
homeimg_check(($posts[10]['feed_image_mode'] ?? '') === 'square', 'square: mode is not square');
homeimg_check(($posts[10]['image_url'] ?? '') === $base . 'img_uploads/2026/12/tall.jpg',
    'square: image_url (used by other skins) changed');
// 2. Square chosen, post has no square derivative: today's image, uncapped.
homeimg_check(($posts[11]['feed_image_url'] ?? '') === $base . 'img_uploads/2026/12/nosquare.jpg',
    'square fallback: a post without a square derivative did not fall back to its image');
homeimg_check(($posts[11]['feed_image_mode'] ?? '') === 'original',
    'square fallback: the fallback must not take the full-mode 75vh cap');

// 3. Full chosen.
$posts = $byId(snapsmack_smacktalk_feed(homeimg_db(), ['home_page_image' => 'full'], $base, 1, $manifest));
homeimg_check(($posts[10]['feed_image_url'] ?? '') === $base . 'img_uploads/2026/12/tall.jpg'
    && ($posts[10]['feed_image_mode'] ?? '') === 'full', 'full: the full image is not handed over in full mode');

// 4. No owner choice: the manifest default, square.
$posts = $byId(snapsmack_smacktalk_feed(homeimg_db(), [], $base, 1, $manifest));
homeimg_check(($posts[10]['feed_image_mode'] ?? '') === 'square', 'default: an unset site does not get square');

// 5. A skin that declares no option keeps its image exactly as before, uncapped.
$posts = $byId(snapsmack_smacktalk_feed(homeimg_db(), ['home_page_image' => 'square'], $base, 1, ['features' => []]));
homeimg_check(($posts[10]['feed_image_url'] ?? '') === ($posts[10]['image_url'] ?? '-')
    && ($posts[10]['feed_image_mode'] ?? '') === 'original', 'a skin without the option had its feed image changed');

// 6. The diary view passes no manifest: unchanged, and no 75vh cap (the cap is
//    the owner's full choice on the home feed only; Muse 14992).
$posts = $byId(snapsmack_smacktalk_feed(homeimg_db(), ['home_page_image' => 'full'], $base, 1));
homeimg_check(($posts[10]['feed_image_url'] ?? '') === ($posts[10]['image_url'] ?? '-')
    && ($posts[10]['feed_image_mode'] ?? '') === 'original', 'the diary feed was changed or capped');

// 7. A rotated cover uses its rendition's own rotated square thumbnail, never
//    the unrotated stored one. Real files under the git-ignored img_uploads/.
$tag = 'hi-test-' . bin2hex(random_bytes(4));
$source = "img_uploads/{$tag}/rot.png";
$rotated = "img_uploads/longform-rotations/r90/{$source}";
$rotSquare = dirname($rotated) . '/thumbs/t_rot.png';
$png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAACCAIAAAAW4yFwAAAAEElEQVR4nGP4z8DAxMDAAAANDQEDZ6vmZgAAAABJRU5ErkJggg==');
foreach ([$rotated, $rotSquare] as $file) {
    @mkdir(dirname($root . '/' . $file), 0777, true);
    file_put_contents($root . '/' . $file, $png);
}
$pdo = homeimg_db();
$pdo->exec("INSERT INTO snap_images VALUES (3,'{$source}','2026-01-01 00:00:00','published',1,2,
    'img_uploads/{$tag}/thumbs/t_rot.png','img_uploads/{$tag}/thumbs/a_rot.png')");
$pdo->exec("INSERT INTO snap_posts (id,title,slug,description,content,created_at,featured_image_id) VALUES
    (12,'Rotated','rotated','d','[img:g3|r90]','2026-12-03 09:00:00',3)");
$posts = $byId(snapsmack_smacktalk_feed($pdo, ['home_page_image' => 'square'], $base, 1, $manifest));
homeimg_check(($posts[12]['feed_image_url'] ?? '') === $base . $rotSquare
    && ($posts[12]['feed_image_mode'] ?? '') === 'square',
    'a rotated cover did not use its rendition\'s rotated square thumbnail: ' . ($posts[12]['feed_image_url'] ?? 'none'));
@unlink($root . '/' . $rotSquare);
$pdo2 = homeimg_db();
$pdo2->exec("INSERT INTO snap_images VALUES (3,'{$source}','2026-01-01 00:00:00','published',1,2,
    'img_uploads/{$tag}/thumbs/t_rot.png','img_uploads/{$tag}/thumbs/a_rot.png')");
$pdo2->exec("INSERT INTO snap_posts (id,title,slug,description,content,created_at,featured_image_id) VALUES
    (12,'Rotated','rotated','d','[img:g3|r90]','2026-12-03 09:00:00',3)");
$posts = $byId(snapsmack_smacktalk_feed($pdo2, ['home_page_image' => 'square'], $base, 1, $manifest));
homeimg_check(($posts[12]['feed_image_url'] ?? '') === $base . $rotated
    && ($posts[12]['feed_image_mode'] ?? '') === 'original',
    'a rotated cover with no rotated square must fall back to the rotated image, not the unrotated square');
@unlink($root . '/' . $rotated);
foreach ([dirname($rotSquare), dirname($rotated), "img_uploads/longform-rotations/r90/img_uploads/{$tag}",
          'img_uploads/longform-rotations/r90/img_uploads', 'img_uploads/longform-rotations/r90',
          'img_uploads/longform-rotations', 'img_uploads'] as $dir) {
    @rmdir($root . '/' . $dir);   // only removes what is now empty
}

// The shipped layout prints the mode as a class and the CSS caps only full.
$layout = (string)file_get_contents($root . '/skins/stanley/layout.php');
homeimg_check(str_contains($layout, "summary-thumb-<?php echo snap_escape_attr(\$post['feed_image_mode'] ?? 'full'); ?>"),
    'the STANLEY feed link no longer carries the image-mode class');
homeimg_check(str_contains($layout, "'url' => \$post['feed_image_url'] ?? \$post['image_url']"),
    'the STANLEY feed image no longer uses feed_image_url');
$css = (string)file_get_contents($root . '/skins/stanley/style.css');
homeimg_check(preg_match('/\.summary-thumb-full img\s*\{\s*max-height:\s*75vh;\s*\}/', $css) === 1,
    'full mode lost its 75vh cap');
homeimg_check(!preg_match('/\.summary-thumb-(?:square|original)[^{]*\{[^}]*max-height/', $css),
    'square or fallback images were given a height cap');

if ($failures) {
    echo "FAIL: " . count($failures) . " of {$checks}\n - " . implode("\n - ", $failures) . "\n";
    exit(1);
}
echo "PASS: {$checks} checks\n";

// ===== SNAPSMACK EOF =====
