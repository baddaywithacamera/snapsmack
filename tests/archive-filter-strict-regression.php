<?php
/**
 * SS-1290: the archive filter bar filters on the strict path.
 *
 * Codex 13365/13366: on curbappeal (NEW HORIZON 1.3.45 / 1015D) and a signed
 * 1.3.46 fixture, clicking a category sent ?f[]=cat:N, got 200, and left the
 * listing unchanged; the legacy ?cat=2 link still filtered. The strict front
 * controller forwarded only the scalar category/album ids, so f[] never
 * reached the query.
 *
 * This drives the REAL chain -- the moved parser (core/archive-filter.php),
 * snapsmack_public_runtime_request(), snapsmack_public_parse_request(),
 * snapsmack_public_controller() and SnapPublicRepository -- against a real
 * SQLite database, and asserts what the archive actually returns.
 *
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 */

$root = dirname(__DIR__);
if (!defined('BASE_URL')) define('BASE_URL', 'https://example.test/');
foreach (['trusted-html', 'skin-render-helpers', 'public-repository', 'public-controller', 'public-runtime', 'archive-filter'] as $f) {
    require_once $root . '/core/' . $f . '.php';
}
$checks = 0; $fails = [];
$check = static function (string $what, bool $ok, string $saw = '') use (&$checks, &$fails): void {
    $checks++;
    echo ($ok ? '  PASS  ' : '  FAIL  ') . $what . ($ok || $saw === '' ? '' : "   saw: $saw") . "\n";
    if (!$ok) $fails[] = $what;
};

$opts = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION];
$pdo = class_exists('Pdo\Sqlite') ? Pdo\Sqlite::connect('sqlite::memory:', null, null, $opts) : new PDO('sqlite::memory:', null, null, $opts);
$pdo->createFunction('NOW', static fn(): string => date('Y-m-d H:i:s'), 0);
$pdo->exec("CREATE TABLE snap_images (
    id INTEGER PRIMARY KEY, img_title TEXT, img_slug TEXT, img_alt TEXT, img_file TEXT,
    img_width INTEGER DEFAULT 0, img_height INTEGER DEFAULT 0,
    img_thumb_square TEXT DEFAULT '', img_thumb_aspect TEXT DEFAULT '',
    img_orientation INTEGER DEFAULT 0, allow_comments INTEGER DEFAULT 1,
    img_status TEXT DEFAULT 'published', img_date TEXT DEFAULT '2024-02-25 16:40:00',
    img_description TEXT DEFAULT '', sort_order INTEGER DEFAULT 0,
    exclude_from_archive INTEGER DEFAULT 0, img_date_posted TEXT DEFAULT NULL,
    post_id INTEGER DEFAULT NULL, user_id INTEGER DEFAULT NULL)");
$pdo->exec("CREATE TABLE snap_albums (id INTEGER PRIMARY KEY, album_name TEXT, album_description TEXT DEFAULT '', featured_post_id INTEGER NULL, view_count INTEGER DEFAULT 0)");
$pdo->exec("CREATE TABLE snap_image_album_map (image_id INTEGER, album_id INTEGER)");
$pdo->exec("CREATE TABLE snap_image_cat_map (image_id INTEGER, cat_id INTEGER)");
$pdo->exec("CREATE TABLE snap_collection_items (collection_id INTEGER, item_type TEXT, item_id INTEGER)");
$pdo->exec("CREATE TABLE snap_posts (id INTEGER PRIMARY KEY, signature_image_id INTEGER NULL, status TEXT DEFAULT 'published', created_at TEXT DEFAULT '2024-01-01 00:00:00')");
$pdo->exec("CREATE TABLE snap_settings (setting_key TEXT PRIMARY KEY, setting_val TEXT)");
// The controller builds the site menu before the archive; it needs these.
$pdo->exec("CREATE TABLE snap_pages (id INTEGER PRIMARY KEY, slug TEXT, title TEXT, content TEXT, image_asset TEXT, image_size TEXT, image_align TEXT, image_shadow INTEGER, menu_order INTEGER DEFAULT 0, created_at TEXT, is_active INTEGER DEFAULT 1)");
// Eleven photographs, as in Codex's fixture. Two are in category 6.
for ($i = 1; $i <= 11; $i++) {
    $pdo->exec("INSERT INTO snap_images (id, img_title, img_slug, img_file, user_id) VALUES ($i, 'P$i', 'p$i', 'img_uploads/p$i.jpg', " . ($i <= 3 ? 7 : 8) . ")");
}
$pdo->exec("INSERT INTO snap_image_cat_map VALUES (2,6),(5,6),(5,9),(8,9)");
$pdo->exec("INSERT INTO snap_albums (id, album_name) VALUES (3, 'Doors')");
$pdo->exec("INSERT INTO snap_image_album_map VALUES (5,3),(8,3)");
$pdo->exec("INSERT INTO snap_collection_items VALUES (40,'album',3)");

$repo = new SnapPublicRepository($pdo);
$archive = static function (array $get) use ($repo): array {
    $input = ['view' => 'archive', 'page' => 1,
        'category_id' => $get['category'] ?? ($get['cat'] ?? 0), 'album_id' => $get['album'] ?? 0,
        'filters' => snapsmack_archive_filter_tokens($get)];
    $request = snapsmack_public_parse_request(snapsmack_public_runtime_request($input));
    $response = snapsmack_public_controller($repo, $request, []);
    $ids = array_map(static fn($r) => (int)$r['id'], $response['items'] ?? []);
    sort($ids);
    return [$ids, $response];
};

echo "\nTHE PARSER (archive.php's, moved)\n";
$t = snapsmack_archive_filter_tokens(['f' => ['cat:6', 'alb:3', 'col:40', 'usr:7', 'cat:6', 'bad:1', 'cat:0', 'cat:x']]);
$check('tokens are read, duplicates and bad ones dropped', $t === ['cat' => [6], 'alb' => [3], 'col' => [40], 'usr' => [7]], json_encode($t));
$check('legacy ?author= still names a photographer', snapsmack_archive_filter_tokens(['author' => '8'])['usr'] === [8]);

echo "\nTHE ARCHIVE, THROUGH THE REAL REQUEST CHAIN\n";
[$ids, $r] = $archive([]);
$check('no filter: all eleven photographs', count($ids) === 11 && (int)($r['total_count'] ?? 0) === 11, json_encode($ids));
[$ids, $r] = $archive(['f' => ['cat:6']]);
$check("CODEX'S CASE: f[]=cat:6 returns only the two photographs in category 6", $ids === [2, 5], json_encode($ids));
$check('and the count agrees (pages and endless scroll read it)', (int)($r['total_count'] ?? 0) === 2, (string)($r['total_count'] ?? ''));
[$ids] = $archive(['f' => ['cat:6', 'cat:9']]);
$check('two categories AND together, as archive.php did', $ids === [5], json_encode($ids));
[$ids] = $archive(['f' => ['alb:3']]);
$check('an album selection filters', $ids === [5, 8], json_encode($ids));
[$ids] = $archive(['f' => ['col:40']]);
$check('a collection selection reaches photographs through its album', $ids === [5, 8], json_encode($ids));
[$ids] = $archive(['f' => ['usr:7']]);
$check('a photographer selection filters', $ids === [1, 2, 3], json_encode($ids));
[$ids] = $archive(['f' => ['cat:9', 'alb:3']]);
$check('a category AND an album together', $ids === [5, 8], json_encode($ids));
[$ids] = $archive(['cat' => '6']);
$check('the legacy ?cat=6 link still filters (unchanged)', $ids === [2, 5], json_encode($ids));

echo "\nINDEX.PHP HANDS THE PARSED FILTERS TO THE RUNTIME\n";
$index = (string)file_get_contents($root . '/index.php');
$check("index.php passes 'filters' => snapsmack_archive_filter_tokens(\$_GET)", str_contains($index, "snapsmack_archive_filter_tokens(\$_GET)"));

echo "\n{$checks} checks, " . count($fails) . " failed\n";
exit($fails ? 1 : 0);
// ===== SNAPSMACK EOF =====
