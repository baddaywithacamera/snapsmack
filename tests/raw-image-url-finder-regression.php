<?php
declare(strict_types=1);

// SNAPSMACK_EOF_HEADER
// Last non-empty line must be: // ===== SNAPSMACK EOF =====

/**
 * The raw-image-URL finder reports what it should, ignores what it should,
 * proposes the right Gallery shortcode, and never writes.
 *
 * Rooms 11640 / 11636 / 11655. Runs tools/raw-image-url-finder/finder.php
 * against an in-memory SQLite copy of the three tables it reads. The MySQL
 * READ ONLY transaction path cannot run on SQLite; it is checked separately
 * against MariaDB and reported as such.
 */

require __DIR__ . '/../tools/raw-image-url-finder/finder.php';

$pass = 0;
$fail = 0;
$check = function (bool $ok, string $label) use (&$pass, &$fail): void {
    echo ($ok ? '  ok    ' : '  FAIL  ') . $label . "\n";
    $ok ? $pass++ : $fail++;
};

$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec('CREATE TABLE snap_images (id INTEGER PRIMARY KEY, img_title TEXT, img_file TEXT, img_thumb_aspect TEXT, img_thumb_square TEXT)');
$pdo->exec('CREATE TABLE snap_assets (id INTEGER PRIMARY KEY, asset_name TEXT, asset_path TEXT)');
$pdo->exec('CREATE TABLE snap_posts (id INTEGER PRIMARY KEY, title TEXT, content TEXT, description TEXT)');
$pdo->exec('CREATE TABLE snap_pages (id INTEGER PRIMARY KEY, title TEXT, content TEXT)');

$pdo->exec("INSERT INTO snap_images VALUES
  (1, 'Orange pumpkin', 'img_uploads/2026/12/p.jpg', 'img_uploads/2026/12/thumbs/a_p.jpg', 'img_uploads/2026/12/thumbs/sq_p.jpg'),
  (2, 'Three rows of skulls', 'img_uploads/2026/12/s.jpg', 'img_uploads/2026/12/thumbs/a_s.jpg', NULL),
  (5, 'Shared file A', 'img_uploads/2026/12/dup.jpg', NULL, NULL),
  (6, 'Shared file B', 'img_uploads/2026/12/dup.jpg', NULL, NULL)");
$pdo->exec("INSERT INTO snap_assets VALUES (1, 'Library asset one', 'img_uploads/assets/l1.jpg'), (7, 'Library only seven', 'img_uploads/assets/l7.jpg')");

$posts = [
    // 1: the 11640 case, thumbnail URL printed as text after prose
    [1, 'Raw URL post', "blah blah\n\nhttps://someshitifound.example/img_uploads/2026/12/thumbs/a_p.jpg\n\nmore", ''],
    // 2: the same file inside real markup is NOT printed text
    [2, 'Markup post', '<p><img src="https://site.example/img_uploads/2026/12/thumbs/a_p.jpg" alt=""></p>', ''],
    // 3: a URL that matches no Gallery photo
    [3, 'Unknown file', 'see /img_uploads/2026/12/nowhere.jpg here', ''],
    // 4: the 11636 case, plain id both tables have
    [4, 'Ambiguous id', "Pumpkin:\n\n[img:1|full|center|100]", ''],
    // 5: unambiguous cases that must be left alone
    [5, 'Clean post', "[img:g1|full|center|100]\n\n[img:7|full|center]\n\n[img:2]", ''],
    // 6: raw URL that is in the EXCERPT/description field
    [6, 'Excerpt leak', 'body is fine', 'teaser img_uploads/2026/12/s.jpg?v=3'],
    // 7: a file two Gallery photos share
    [7, 'Shared file', 'img_uploads/2026/12/dup.jpg', ''],
];
$ins = $pdo->prepare('INSERT INTO snap_posts (id, title, content, description) VALUES (?,?,?,?)');
foreach ($posts as $p) $ins->execute($p);
$pdo->exec("INSERT INTO snap_pages VALUES (1, 'About', 'Portrait: http://site.example/img_uploads/2026/12/thumbs/sq_p.jpg')");

$snapshot = function () use ($pdo): string {
    $out = '';
    foreach (['snap_posts', 'snap_pages', 'snap_images', 'snap_assets'] as $t) {
        $out .= json_encode($pdo->query("SELECT * FROM $t ORDER BY id")->fetchAll(PDO::FETCH_ASSOC));
    }
    return $out;
};
$before = $snapshot();

$result = raw_image_finder_scan_read_only($pdo);
$f = $result['findings'];
$by = function (string $table, int $id, string $kind) use ($f): array {
    return array_values(array_filter($f, static fn($x) => $x['table'] === $table && $x['id'] === $id && $x['kind'] === $kind));
};

$check($result['scanned'] === ['snap_posts' => 7, 'snap_pages' => 1], 'every post and page was scanned');

$r1 = $by('snap_posts', 1, 'raw_url');
$check(count($r1) === 1, 'raw thumbnail URL printed as text is reported');
$check(($r1[0]['proposed'] ?? '') === '[img:g1|full|center|100]', 'proposal is the Gallery shortcode for the photo that owns that thumbnail');
$check(($r1[0]['field'] ?? '') === 'content', 'the field holding it is named');

$check($by('snap_posts', 2, 'raw_url') === [], 'the same file inside an <img src> tag is NOT reported (markup, not printed text)');

$r3 = $by('snap_posts', 3, 'raw_url');
$check(count($r3) === 1 && $r3[0]['proposed'] === null, 'a URL no Gallery photo owns is reported with NO proposal');

$r4 = $by('snap_posts', 4, 'ambiguous_id');
$check(count($r4) === 1, 'plain [img:1] is reported when both the Library and the Gallery have #1');
$check(($r4[0]['proposed'] ?? '') === '[img:g1|full|center|100]', 'its proposal keeps the options and adds the g');
$check(str_contains($r4[0]['note'] ?? '', 'Library asset one') && str_contains($r4[0]['note'] ?? '', 'Orange pumpkin'),
    'the note names both photos so a person can choose');

$check(array_values(array_filter($f, static fn($x) => $x['id'] === 5 && $x['table'] === 'snap_posts')) === [],
    '[img:gN], a Library-only [img:N] and a Gallery-only [img:N] are left alone');

$r6 = $by('snap_posts', 6, 'raw_url');
$check(count($r6) === 1 && $r6[0]['field'] === 'description' && $r6[0]['proposed'] === '[img:g2|full|center|100]',
    'a raw URL in the description (excerpt) is found, query string ignored for matching');

$r7 = $by('snap_posts', 7, 'raw_url');
$check(count($r7) === 1 && $r7[0]['proposed'] === null && $r7[0]['matched_gallery_ids'] === [5, 6],
    'a file two Gallery photos share gets NO proposal and lists both');

$rp = $by('snap_pages', 1, 'raw_url');
$check(count($rp) === 1 && $rp[0]['proposed'] === '[img:g1|full|center|100]', 'static pages are scanned too (square thumbnail matched)');

$check($snapshot() === $before, 'NOTHING WRITTEN: every row in all four tables is byte-identical after the scan');
$check(!$pdo->inTransaction(), 'the scan transaction was rolled back and closed');

$src = (string)file_get_contents(__DIR__ . '/../tools/raw-image-url-finder/finder.php');
$code = preg_replace('~/\*.*?\*/|//[^\n]*~s', '', $src) ?? $src;
$writes = preg_match_all('/\b(INSERT|UPDATE|DELETE|REPLACE|ALTER|DROP|TRUNCATE|CREATE)\b/i', $code);
$check($writes === 0, 'finder code (comments stripped) contains no write statement');

if ($fail > 0) {
    echo "Raw image URL finder regression: FAIL ({$fail}).\n";
    exit(1);
}
echo "Raw image URL finder regression: PASS ({$pass} checks).\n";

// ===== SNAPSMACK EOF =====
