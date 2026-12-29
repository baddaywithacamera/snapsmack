<?php
// SNAPSMACK_EOF_HEADER: last non-empty line must be the SNAPSMACK EOF comment.
declare(strict_types=1);

require_once dirname(__DIR__) . '/core/skin-render-helpers.php';
require_once dirname(__DIR__) . '/core/public-runtime.php';

function public_search_fixture(): PDO
{
    $now = static fn(): string => '2026-12-07 12:00:00';
    if (class_exists(Pdo\Sqlite::class)) {
        $pdo = new Pdo\Sqlite('sqlite::memory:');
        $pdo->createFunction('NOW', $now, 0);
    } else {
        $pdo = new PDO('sqlite::memory:');
        $pdo->sqliteCreateFunction('NOW', $now, 0);
    }
    $pdo->exec("
        CREATE TABLE snap_pages (id, slug, title, content, image_asset, image_size, image_align,
            image_shadow, menu_order, created_at, is_active);
        CREATE TABLE snap_posts (id, title, slug, description, post_type, created_at,
            featured_image_id, content, status, exclude_from_search INTEGER);
        CREATE TABLE snap_post_images (post_id INTEGER, image_id INTEGER);
        CREATE TABLE snap_images (id INTEGER PRIMARY KEY, img_title, img_slug, img_description,
            img_alt, img_date, img_file, img_thumb_square, img_thumb_aspect, img_width,
            img_height, img_status, exclude_from_search INTEGER, img_license, download_url);
        CREATE TABLE snap_tags (id INTEGER PRIMARY KEY, slug);
        CREATE TABLE snap_image_tags (image_id INTEGER, tag_id INTEGER);
        CREATE TABLE snap_image_album_map (image_id INTEGER, album_id INTEGER);
        CREATE TABLE snap_albums (id INTEGER PRIMARY KEY, album_name);
        CREATE TABLE snap_image_cat_map (image_id INTEGER, cat_id INTEGER);
        CREATE TABLE snap_categories (id INTEGER PRIMARY KEY, cat_name);
        INSERT INTO snap_tags VALUES (1, 'certifiedrights'), (2, 'unclearrights');
        INSERT INTO snap_image_tags VALUES (1,1), (2,1), (2,2);
        INSERT INTO snap_images VALUES
            (1,'Rust','rust','Rusty','Metal','2026-01-01','img_uploads/rust.jpg','','img_uploads/thumbs/rust.jpg',30,20,'published',0,'CC0','https://example.test/rust'),
            (2,'Rust flakes','flakes','Rusty','Metal','2026-01-01','img_uploads/flakes.jpg','','',30,20,'published',0,'','javascript:void(0)'),
            (3,'Rust draft','draft','','','2026-01-01','draft.jpg','','',30,20,'draft',0,'',''),
            (4,'Future rust','future','','','2027-01-01','future.jpg','','',30,20,'published',0,'',''),
            (5,'Hidden rust','hidden','','','2026-01-01','hidden.jpg','','',30,20,'published',1,'',''),
            (6,'Paper','paper','','','2026-01-01','paper.jpg','','',30,20,'published',0,'','');
        ALTER TABLE snap_images ADD COLUMN post_id INTEGER;
        INSERT INTO snap_posts VALUES (11,'Hidden owner','hidden-post','','text','2026-01-01',5,'','published',1);
        INSERT INTO snap_post_images VALUES (11,5);
    ");
    return $pdo;
}

if (PHP_SAPI === 'cli-server') {
    // This loopback fixture fails if the editor uses its old Hub/API workflow.
    if (parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) !== '/' ||
        isset($_SERVER['HTTP_AUTHORIZATION']) || ($_GET['format'] ?? '') !== 'json') {
        http_response_code(400);
        return;
    }
    $response = snapsmack_public_runtime(public_search_fixture(), [
        'query' => $_GET['q'] ?? '', 'page' => $_GET['page'] ?? 1, 'search_json' => true,
    ], ['posts_per_page' => 1, 'global_downloads_enabled' => '1']);
    header('Content-Type: application/json');
    echo json_encode($response['search_json'], JSON_THROW_ON_ERROR);
    return;
}

$pdo = public_search_fixture();
$input = ['query' => 'rust', 'search_json' => true];
$settings = ['posts_per_page' => 1, 'global_downloads_enabled' => '1'];
$first = snapsmack_public_runtime($pdo, $input, $settings)['search_json'];
$second = snapsmack_public_runtime($pdo, $input + ['page' => 2], $settings)['search_json'];
$third = snapsmack_public_runtime($pdo, $input + ['page' => 3], $settings)['search_json'];
if ($first['next_page'] !== 2 || array_column($first['photos'], 'id') !== [2]
    || array_column($second['photos'], 'id') !== [1] || $third['photos'] !== []
    || $third['next_page'] !== null) {
    throw new RuntimeException('Public search pagination or visibility changed.');
}
if ($first['photos'][0]['rights_status'] !== 'unclear'
    || $first['photos'][0]['highres_download_url'] !== ''
    || $second['photos'][0]['rights_status'] !== 'clear'
    || $second['photos'][0]['licence'] !== 'CC0'
    || $second['photos'][0]['highres_download_url'] !== 'https://example.test/rust') {
    throw new RuntimeException('Public texture rights or download metadata changed.');
}
$downloadsOff = snapsmack_public_runtime($pdo, $input + ['page' => 2],
    ['posts_per_page' => 1, 'global_downloads_enabled' => '0'])['search_json'];
if ($downloadsOff['photos'][0]['highres_download_url'] !== '') {
    throw new RuntimeException('Disabled external download exposed by public search.');
}
$htmlPath = snapsmack_public_controller(new SnapPublicRepository($pdo), ['route' => 'search', 'query' => 'rust']);
if (isset($htmlPath['search_json']) || array_column($htmlPath['results']['photographs'], 'id') !== [2, 1]) {
    throw new RuntimeException('The normal search representation changed.');
}
$literal = $pdo->prepare("INSERT INTO snap_images
    (id,img_title,img_slug,img_date,img_file,img_width,img_height,img_status,exclude_from_search)
    VALUES (?, ?, ?, '2026-01-01', 'fixture.jpg', 30, 20, 'published', 0)");
foreach ([
    [21, 'Battery 80% marker', 'battery-percent'],
    [22, 'Battery 80X marker', 'battery-control'],
    [23, 'File A_B marker', 'file-underscore'],
    [24, 'File ACB marker', 'file-control'],
    [25, 'File A!B marker', 'file-exclamation'],
    [26, 'File A!_B marker', 'file-combined'],
] as $row) {
    $literal->execute($row);
}
foreach (['80%' => [21], 'A_B' => [23], 'A!B' => [25], 'A!_B' => [26]] as $term => $expected) {
    $result = snapsmack_public_runtime($pdo, ['query' => $term, 'search_json' => true],
        ['posts_per_page' => 10])['search_json'];
    if (array_column($result['photos'], 'id') !== $expected) {
        throw new RuntimeException('Public search did not match the literal term: ' . $term);
    }
}

echo "Public search JSON, pagination, rights, and visibility passed.\n";
// ===== SNAPSMACK EOF =====
