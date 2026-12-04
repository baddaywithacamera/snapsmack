<?php
declare(strict_types=1);

// SNAPSMACK_EOF_HEADER
// Last non-empty line must be: // ===== SNAPSMACK EOF =====

require_once dirname(__DIR__) . '/core/smacktalk-public-controller.php';
define('BASE_URL', '/');

$db = class_exists('Pdo\Sqlite') ? PDO::connect('sqlite::memory:') : new PDO('sqlite::memory:');
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$now = static fn (): string => '2026-12-04 12:00:00';
method_exists($db, 'createFunction') ? $db->createFunction('NOW', $now, 0) : $db->sqliteCreateFunction('NOW', $now, 0);
$db->exec("CREATE TABLE snap_images (id INTEGER PRIMARY KEY,img_file TEXT,img_thumb_square TEXT,
    img_thumb_aspect TEXT,img_width INTEGER,img_height INTEGER,img_status TEXT,img_date TEXT)");
$db->exec("CREATE TABLE snap_posts (id INTEGER PRIMARY KEY,title TEXT,slug TEXT,description TEXT DEFAULT '',
    content TEXT DEFAULT '',created_at TEXT,updated_at TEXT,featured_image_id INTEGER,post_type TEXT,status TEXT)");
$db->exec("CREATE TABLE snap_post_cat_map (post_id INTEGER,cat_id INTEGER);
    CREATE TABLE snap_image_cat_map (image_id INTEGER,cat_id INTEGER)");
$db->exec("INSERT INTO snap_images VALUES (1,'img/published.jpg','','',1200,800,'published','2020-01-01 00:00:00')");
$post = $db->prepare("INSERT INTO snap_posts (id,title,slug,created_at,featured_image_id,post_type,status)
    VALUES (?, ?, ?, ?, 1, 'longform', ?)");
$post->execute([1, 'Late evening', 'late-evening', '2026-12-01 23:59:59', 'published']);
$post->execute([2, 'Next morning', 'next-morning', '2026-12-02 00:00:00', 'published']);
$post->execute([3, 'Draft', 'draft', '2026-12-01 10:00:00', 'draft']);
$post->execute([4, 'Future', 'future', '2026-12-10 10:00:00', 'published']);
$db->exec("INSERT INTO snap_post_cat_map VALUES (1, 3), (2, 4)");
$first = 'The first sentence is complete.';
$second = str_repeat('Evening light ', 13) . 'settles.';
$third = str_repeat('Bright reflections ', 18) . 'fade.';
$db->prepare('UPDATE snap_posts SET content = ? WHERE id = 2')
    ->execute(["<p>{$first}</p><p>{$second}</p><p>{$third}</p>"]);

$manifest = json_decode((string)file_get_contents(dirname(__DIR__) . '/skins/stanley/manifest.json'), true);
$settings = ['archive_calendar_enabled' => '1', 'archive_calendar_default_open' => '1'];
$archive = static fn (array $query, string $skin = 'stanley'): array => snapsmack_smacktalk_request(
    $db, $settings, $query + ['view' => 'archive', 'skin_slug' => $skin], $manifest
);
$failure = 0;
$check = static function (string $description, bool $passed) use (&$failure): void {
    echo ($passed ? 'PASS ' : 'FAIL ') . $description . PHP_EOL;
    if (!$passed) $failure++;
};

$singleDay = $archive(['archive_day' => '2026-12-01', 'category' => 3]);
$check('Archive date includes its last second, excludes the next day and unpublished posts',
    array_column($singleDay['tiles'], 'title') === ['Late evening']);
$check('A category still applies when filtering by day',
    $archive(['archive_day' => '2026-12-01', 'category' => 4])['tiles'] === []);
$check('Invalid days are ignored and can still use the month filter',
    array_column($archive(['archive_day' => '2026-02-30', 'month' => '2026-12'])['tiles'], 'title')
        === ['Next morning', 'Late evening']);
$check('A leap day has a half-open date range',
    SnapPublicRepository::dayRange('2024-02-29') === ['2024-02-29 00:00:00', '2024-03-01 00:00:00']);
$check('Only the STANLEY archive receives the new day filter and hosted calendar',
    count($archive(['archive_day' => '2026-12-01'], 'other-skin')['tiles']) === 2
        && !isset($archive([], 'other-skin')['archive_calendar']));
$check('The existing calendar default and engine flags reach the archive',
    !empty($singleDay['archive_calendar']['enabled']) && !empty($singleDay['archive_calendar']['open'])
        && !empty($singleDay['archive_calendar']['engine']));
$check('The documented calendar cookie overrides the owner default',
    empty($archive(['archive_calendar_cookie' => 'closed'])['archive_calendar']['open']));

$home = static fn (string $skin, array $options = []): string => snapsmack_smacktalk_request(
    $db, $options, ['skin_slug' => $skin], $manifest
)['posts'][0]['excerpt'];
$check('STANLEY targets 320 characters and ends at a complete sentence',
    $home('stanley') === $first . ' ' . $second);
$check('The saved STANLEY excerpt length is applied', $home('stanley', ['stanley_excerpt_length' => '40']) === $first);
$check('Invalid excerpt length falls back to the declared default',
    $home('stanley', ['stanley_excerpt_length' => 'not a number']) === $home('stanley'));
$check('Other skins still receive the existing plain-text feed excerpt',
    $home('other-skin') === snapsmack_smacktalk_excerpt('', "<p>{$first}</p><p>{$second}</p><p>{$third}</p>"));
$check('A first sentence longer than the target remains whole',
    snapsmack_smacktalk_excerpt('', '<p>Une phrase entière.</p><p>Suivante.</p>', 10, true) === 'Une phrase entière.');
exit($failure ? 1 : 0);

// ===== SNAPSMACK EOF =====
