<?php
/**
 * SS-1981: a photograph in the statistics lists opens a page that exists.
 *
 * On a SMACKTALK site a photograph has no page of its own, so its slug is a 404.
 * The link goes to the published post or page that shows it, or there is none.
 */
require dirname(__DIR__) . '/core/bucket.php';

$db = new PDO('sqlite::memory:');
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
@$db->sqliteCreateFunction('NOW', static fn() => '2026-12-15 12:00:00', 0);
$db->exec("CREATE TABLE snap_posts (id INTEGER, slug TEXT, content TEXT, featured_image_id INTEGER, status TEXT, created_at TEXT, signature_image_id INTEGER);
CREATE TABLE snap_pages (id INTEGER, slug TEXT, content TEXT, image_asset TEXT, is_active INTEGER, menu_order INTEGER);
CREATE TABLE snap_mosaics (id INTEGER, asset_ids TEXT, title TEXT DEFAULT 'Fixture');
CREATE TABLE snap_assets (id INTEGER);
INSERT INTO snap_assets VALUES (3);
INSERT INTO snap_mosaics (id,asset_ids) VALUES (1, '[17,40]'), (2, '[41]'), (12, '[42]'), (25, '[75]');
INSERT INTO snap_posts (id,slug,content,featured_image_id,status,created_at) VALUES
 (1, 'shoot',   '<p>[img:g17|full|center]</p>', NULL, 'published', '2026-11-01 00:00:00'),
 (2, 'draft',   '[img:g50]', NULL, 'draft', '2026-11-01 00:00:00'),
 (3, 'future',  '[img:g51]', NULL, 'published', '2027-01-01 00:00:00'),
 (4, 'covered', 'words', 60, 'published', '2026-11-02 00:00:00'),
 (5, 'library', '[img:3] and [img:61]', NULL, 'published', '2026-11-03 00:00:00'),
 (6, 'inline',  '[mosaic:70,71] then [mosaic-images: 72]', NULL, 'published', '2026-11-04 00:00:00'),
 (7, 'grey', '{{image:g73}} and {{mosaicimages:74}} <code>{{image:g76}}</code>', NULL, 'published', '2026-11-05 00:00:00');
INSERT INTO snap_pages VALUES
 (1, 'portfolio', '[mosaic:1 width=260]', '', 1, 0),
 (2, 'hidden',    '[mosaic:2]', '', 0, 0),
 (3, 'twelve',    '[mosaic:12]', '', 1, 0),
 (4, 'grey-page', '{{mosaic:25 width=640}}', '', 1, 0);");

$fail = 0;
$check = static function (string $name, $got, $want) use (&$fail): void {
    echo ($got === $want ? 'PASS ' : 'FAIL ') . $name . ($got === $want ? '' : ': got ' . var_export($got, true)) . "\n";
    if ($got !== $want) $fail++;
};
$ids  = [17, 40, 41, 42, 50, 51, 60, 61, 3, 70, 71, 72, 73, 74, 75, 76, 99];
$slug = array_combine($ids, array_map(static fn($i) => "photo-{$i}", $ids));
$blog = snap_image_public_urls($db, 'smacktalk', 'https://x.test/', $slug);
$at   = static fn(string $s): string => "https://x.test/{$s}";

$check('a photo in a post opens that post', $blog[17], $at('shoot'));
$check('a photo only in a saved mosaic opens the page with the mosaic', $blog[40], $at('portfolio'));
$check('mosaic 12 is not mistaken for mosaic 1 or 2', $blog[42], $at('twelve'));
$check('a photo on a hidden page has no link', $blog[41], '');
$check('a photo in a draft has no link', $blog[50], '');
$check('a photo in a scheduled post has no link yet', $blog[51], '');
$check('a cover photo opens its post', $blog[60], $at('covered'));
$check('an old-style number opens the post when the media library has no such item', $blog[61], $at('library'));
$check('a media library item is not taken for a photo with the same number', $blog[3], '');
$check('an unsaved mosaic counts', [$blog[70], $blog[71], $blog[72]], array_fill(0, 3, $at('inline')));
$check('Greycode images and mosaics resolve to their post or page', [$blog[73], $blog[74], $blog[75]], [$at('grey'), $at('grey'), $at('grey-page')]);
$used = snap_used_image_ids($db);
$check('Greycode images are marked used even without a bucket', isset($used[73], $used[74], $used[75]), true);
$check('a literal Greycode does not count as a placement', [$blog[76], isset($used[76])], ['', false]);
$check('a photo used nowhere has no link', $blog[99], '');
foreach (['photoblog', 'carousel', ''] as $mode) {
    $check("'{$mode}' keeps each photo's own address", snap_image_public_urls($db, $mode, 'https://x.test', [17 => 'photo-17'])[17], $at('photo-17'));
}
$check('no photos, no query needed', snap_image_public_urls($db, 'smacktalk', 'https://x.test', []), []);

// The three lists use it, and none builds a link from the slug any more.
foreach (['core/multisite-api.php', 'smack-multisite-stats.php', 'smack-stats.php'] as $file) {
    $code = file_get_contents(dirname(__DIR__) . '/' . $file);
    $check("{$file} asks where the photo can be seen", substr_count($code, 'snap_image_public_urls($pdo'), 1);
    $check("{$file} links to no bare photo slug", preg_match('/(page_url|href)[^\n]*\[\'img_slug\'\]/', $code), 0);
}
if ($fail) { fwrite(STDERR, "{$fail} check(s) failed.\n"); exit(1); }
echo "stats-photo-links-open-a-page-regression: OK\n";
// ===== SNAPSMACK EOF =====
