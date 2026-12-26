<?php
declare(strict_types=1);
/**
 * SS-2018. The Albums and Collections pages show each entry's name, cover and a
 * link that opens it. Commit 0b86227ff (28 September 2026) handed skins the bare
 * database rows, so thirteen skins drew empty boxes with dead links.
 *
 * EXECUTED: the real queries and controller on SQLite, then every skin's layout.
 *
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 */
define('SNAPSMACK_SKIN_RENDER', true);
$root = dirname(__DIR__);
foreach (['trusted-html', 'skin-render-helpers', 'skin-view-contract', 'public-repository', 'public-controller'] as $file) {
    require_once "{$root}/core/{$file}.php";
}
$fails = 0;
$check = static function (string $what, bool $ok) use (&$fails): void {
    if (!$ok) $fails++;
    echo ($ok ? 'PASS ' : 'FAIL ') . $what . "\n";
};
$check('a collection link uses the address collection.php answers',
    snap_route_url_raw('collection', ['slug' => 'most-viewed']) === '/collection.php?slug=most-viewed');

$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
@$pdo->sqliteCreateFunction('NOW', static fn(): string => gmdate('Y-m-d H:i:s'));
foreach ([
    'CREATE TABLE snap_settings (setting_key TEXT, setting_val TEXT)',
    'CREATE TABLE snap_pages (id INTEGER, slug TEXT, title TEXT, content TEXT, image_asset TEXT, image_size TEXT, image_align TEXT, image_shadow INT, menu_order INT, created_at TEXT, is_active INT, show_in_nav INT)',
    'CREATE TABLE snap_images (id INTEGER, img_title TEXT, img_alt TEXT, img_slug TEXT, img_file TEXT, img_thumb_square TEXT, img_thumb_aspect TEXT, img_status TEXT, img_date TEXT, exclude_from_archive INT DEFAULT 0,
        img_width INT DEFAULT 900, img_height INT DEFAULT 600, img_orientation INT DEFAULT 0)',
    'CREATE TABLE snap_albums (id INTEGER, album_name TEXT, album_description TEXT, cover_image_id INT, featured_post_id INT)',
    'CREATE TABLE snap_image_album_map (image_id INT, album_id INT)',
    'CREATE TABLE snap_post_images (post_id INT, image_id INT, sort_position INT)',
    'CREATE TABLE snap_collections (id INTEGER, title TEXT, slug TEXT, description TEXT, default_display TEXT, cover_image_id INT, sort_order INT, created_at TEXT, published INT)',
    'CREATE TABLE snap_collection_items (id INTEGER, collection_id INT, item_type TEXT, item_id INT, sort_order INT)',
    "INSERT INTO snap_images VALUES (1,'Sink','','sink','up/sink.jpg','up/thumbs/t_sink.jpg','up/thumbs/a_sink.jpg','published','2026-01-01 00:00:00',0,900,600,0),
        (2,'Oven','','oven','up/oven.jpg','','','published','2026-01-02 00:00:00',0,900,600,0),
        (7,'Stove','','stove','up/stove.jpg','up/thumbs/t_stove.jpg','up/thumbs/a_stove.jpg','published','2026-01-02 00:00:00',0,900,600,0),
        (6,'Secret','','secret','up/secret.jpg','','','draft','2026-01-02 00:00:00',0,900,600,0)",
    'INSERT INTO snap_post_images VALUES (70,7,0)',
    "INSERT INTO snap_albums VALUES (3,'Kitchens & \"Baths\"','',NULL,1),(4,'Ovens','',NULL,NULL)",
    'INSERT INTO snap_image_album_map VALUES (1,3),(2,3),(2,4)',
    "INSERT INTO snap_collections VALUES (5,'Best sinks','best-sinks','','grid',1,1,'2026-01-01',1)",
    "INSERT INTO snap_collection_items VALUES (1,5,'image',1,0),(2,5,'post',70,1),(3,5,'image',6,2)",
] as $sql) $pdo->exec($sql);

$pages = [];
foreach (['albums', 'collections'] as $kind) {
    $pages[$kind] = snapsmack_public_controller(new SnapPublicRepository($pdo), snapsmack_public_parse_request(['route' => $kind]), []);
}
$album = $pages['albums']['items'][0] ?? [];
$check('an album carries its name', ($album['title'] ?? '') === 'Kitchens & "Baths"');
$check('an album links to its own archive', ($album['url'] ?? '') === '/archive?album=3');
$check("an album shows its chosen cover's thumbnail", ($album['img_thumb_square'] ?? '') === 'up/thumbs/t_sink.jpg');
$plain = $pages['albums']['items'][1] ?? [];
$check('a cover with no thumbnail falls back to the photograph', ($plain['img_file'] ?? '') === 'up/oven.jpg' && ($plain['img_thumb_square'] ?? null) === null);
$set = $pages['collections']['items'][0] ?? [];
$check('a collection carries its name and its own link', ($set['title'] ?? '') === 'Best sinks' && ($set['url'] ?? '') === '/collection.php?slug=best-sinks');
$check("a collection shows its cover's thumbnail", ($set['img_thumb_square'] ?? '') === 'up/thumbs/t_sink.jpg');

// One collection: the skin's archive grid, the curator's order, nothing unpublished.
$one = static fn(string $skin): array => snapsmack_public_controller(new SnapPublicRepository($pdo),
    snapsmack_public_parse_request(['route' => 'collection', 'slug' => 'best-sinks']), ['active_skin' => $skin]);
$check("a collection holds its published photographs in the curator's order", array_column($one('onyx')['items'] ?? [], 'img_slug') === ['sink', 'stove']);
$check('an unknown collection is not found', snapsmack_public_controller(new SnapPublicRepository($pdo),
    snapsmack_public_parse_request(['route' => 'collection', 'slug' => 'nope']), [])['status'] === 404);
$check('collection.php hands the page to the skin before it draws its own',
    ($at = strpos($entry = (string)file_get_contents($root . '/collection.php'), 'if (snapsmack_render_standalone_route(')) !== false
    && $at < strpos($entry, '<body class="static-transmission is-collection">'));

// Skins that draw neither page. Sean decides whether they should; the list keeps
// a skin that does draw them from dropping out unnoticed.
$neither = ['alfred', 'aurora', 'comrade', 'game-on', 'heuristic', 'instant-camera', 'jive-turkey', 'parade', 'scroll',
    'show-n-tell', 'sliders', 'stanley', 'sudden-impact', 'telegram', 'the-grid', 'tilez', 'writing-with-impact'];
$drawn = 0;
foreach (glob("{$root}/skins/*/layout.php") ?: [] as $layout) {
    $skin = basename(dirname($layout));
    if (in_array($skin, $neither, true)) continue;
    foreach (['albums' => ['sink.jpg', '#/archive\?album=3"#', 'Kitchens &amp; &quot;Baths&quot;'],
              'collections' => ['sink.jpg', '#/collection\.php\?slug=best-sinks"#', 'Best sinks']] as $kind => [$cover, $link, $name]) {
        $response = snapsmack_public_controller(new SnapPublicRepository($pdo), snapsmack_public_parse_request(['route' => $kind]), ['active_skin' => $skin]);
        $view = snapsmack_build_skin_view($response, ['site_name' => 'Example', 'language' => 'en', 'direction' => 'ltr',
            'skin_slug' => $skin, 'skin_style_url' => "/skins/{$skin}/style.css", 'archive_layout' => 'cropped']);
        ob_start();
        include $layout;
        $html = (string)ob_get_clean();
        $check("{$skin} {$kind}: name, cover and a working link, and no dead one",
            str_contains($html, $name) && str_contains($html, $cover) && preg_match($link, $html) === 1
            && preg_match('#href="[^"]*(?:[?&]slug="|/photo")#', $html) === 0);
        $drawn++;
    }
    $view = snapsmack_build_skin_view($one($skin), ['site_name' => 'Example', 'language' => 'en', 'direction' => 'ltr',
        'skin_slug' => $skin, 'skin_style_url' => "/skins/{$skin}/style.css", 'archive_layout' => 'cropped']);
    ob_start();
    include $layout;
    $html = (string)ob_get_clean();
    $check("{$skin}, one collection: both photographs, and the unpublished one nowhere",
        str_contains($html, 'sink.jpg') && str_contains($html, 'stove.jpg') && !str_contains($html, 'secret'));
    if (in_array($skin, ['chaplin', 'impact-printer', 'new-horizon', 'onyx', 'rational-geo', 'slickr', 'true-grit'], true)) {
        $check("{$skin}, one collection: its name is on the page", str_contains($html, 'Best sinks'));
    }
}
$check('fifteen skins were drawn, twice each', $drawn === 30);

// SS-2021: the two pages with files of their own take the same steps as every
// other page. They showed a menu of their own and an unstyled cookie notice.
// SS-2152: the renderer now builds the share card (core/share-card.php), which
// asks snap_is_https(). Every real entry file has it, from core/db.php loading
// core/constants.php; this test loads the core files by hand, so it loads that too.
require_once $root . '/core/constants.php';
require_once $root . '/core/skin-settings.php';
require_once $root . '/core/skin-view-model.php';
require_once $root . '/core/public-runtime.php';
$pdo->exec('CREATE TABLE snap_comments (id INTEGER, img_id INT, post_id INT, comment_author TEXT, comment_text TEXT, comment_date TEXT, is_approved INT, is_spam INT)');
$menu = [['label' => 'Archive View', 'url' => '/archive', 'children' => []], ['label' => 'My Links', 'url' => '/blogroll', 'children' => []]];
foreach (['collections' => ['view' => 'collections'], 'one collection' => ['view' => 'collection', 'slug' => 'best-sinks']] as $name => $request) {
    ob_start();
    $answered = snapsmack_render_standalone_route($pdo, ['site_name' => 'Example', 'site_tagline' => ''], 'glide', ['navigation' => $menu], $request);
    $html = (string)ob_get_clean();
    $check("{$name}: the skin answers", $answered);
    $check("{$name}: the owner's own menu", str_contains($html, 'Archive View') && str_contains($html, 'My Links'));
    $check("{$name}: the cookie notice has its stylesheet", str_contains($html, 'ss-engine-consent.css'));
    $check("{$name}: the F1 help is there", str_contains($html, 'ss-engine-public-help.js'));
}

// The skins left out of the two list pages still draw ONE collection: a link in
// the owner's menu or a post reaches it. The six blog-mode skins read different
// tiles, and for a day they showed the name with no photographs under it.
$shots = ['skins/game-on/screenshot-primary.png', 'skins/game-on/screenshot-secondary.png'];
$check('two real picture files to stand in for photographs', is_file($root . '/' . $shots[0]) && is_file($root . '/' . $shots[1]));
$pdo->exec("UPDATE snap_images SET img_file='{$shots[0]}',img_thumb_square=NULL,img_thumb_aspect=NULL WHERE id=1");
$pdo->exec("UPDATE snap_images SET img_file='{$shots[1]}',img_thumb_square=NULL,img_thumb_aspect=NULL WHERE id=7");
foreach ($neither as $skin) {
    ob_start();
    $answered = snapsmack_render_standalone_route($pdo, ['site_name' => 'Example', 'site_tagline' => ''], $skin, ['navigation' => $menu], ['view' => 'collection', 'slug' => 'best-sinks']);
    $html = (string)ob_get_clean();
    $check("{$skin}, one collection: both photographs, and the unpublished one nowhere",
        $answered && str_contains($html, basename($shots[0])) && str_contains($html, basename($shots[1])) && !str_contains($html, 'secret'));
}
// SS-2029: these two pages have files of their own and never counted a visit.
$runtime = (string)file_get_contents($root . '/core/public-runtime.php');
$drawn_at = strpos($runtime, 'function snapsmack_render_standalone_route(');
// SS-2152: counted once the view has passed the check the renderer makes, and
// BEFORE the page is drawn, as index.php does: the scroll-time beacon the page
// prints needs this visit's hit id. A page the skin cannot draw is still not counted.
$validated = strpos($runtime, 'if (!snapsmack_validate_skin_view($view)) return false;', $drawn_at);
$hit = strpos($runtime, 'snapsmack_log_hit(', $drawn_at);
$draws = strpos($runtime, 'snapsmack_render_strict_skin_template($skinDir', $drawn_at);
$check('a visit is counted once the skin can draw the page, before it is drawn',
    $validated !== false && $hit !== false && $draws !== false && $validated < $hit && $hit < $draws);
$entry = (string)file_get_contents($root . '/collection.php');
$check('/collection/<name> is sent to the address the links use, before anything is drawn',
    ($to = strpos($entry, '/collection.php?slug=\' . rawurlencode($slug), true, 301)')) !== false && $to < strpos($entry, 'page_cache_serve_or_start'));

if ($fails) { echo "FAILED ({$fails})\n"; exit(1); }
echo "SS-2018: albums and collections show their name, cover and link\n";
// ===== SNAPSMACK EOF =====
