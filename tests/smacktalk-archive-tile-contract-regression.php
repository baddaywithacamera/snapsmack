<?php
declare(strict_types=1);

// SNAPSMACK_EOF_HEADER
// Last non-empty line must be: // ===== SNAPSMACK EOF =====

/**
 * SS-1211. STANLEY, WRITING WITH IMPACT and TELEGRAM lost their archive tiles
 * in the 28 September strict-skin conversion (300fbff7, 47914cea). Their
 * stylesheets kept styling .stanley-archive-item, .wwi-archive-item and
 * .alfred-archive-tile, and their layouts stopped emitting them: Codex
 * rendered the archives on dev 3f2392c3 and the photographs came out at raw
 * fixture size (room 12008).
 *
 * The repair MOVES the old preload.php code into the CMS rather than writing
 * new markup:
 *   - STANLEY and WRITING WITH IMPACT: one tile per published long-form post
 *     with a featured photograph, linking to the post, square or clamped
 *     2:3..3:2 ratio by the owner's archive layout (300fbff7^ preload.php).
 *   - TELEGRAM: ALFRED-family photograph tiles with data-full/data-title and
 *     the full-screen lightbox its stylesheet still styles (47914cea^).
 *
 * This drives the real controller against a real (sqlite) database, then
 * renders each real layout through the strict-skin path and asks the page.
 * NOT CHECKED here: geometry. That is Codex's browser measurement.
 */

define('SNAPSMACK_SKIN_RENDER', true);
$root = dirname(__DIR__);
if (!defined('BASE_URL')) define('BASE_URL', '/');
require_once $root . '/core/trusted-html.php';
require_once $root . '/core/skin-render-helpers.php';
require_once $root . '/core/skin-view-contract.php';
require_once $root . '/core/skin-presentation.php';
require_once $root . '/core/skin-manifest.php';
require_once $root . '/core/public-repository.php';
require_once $root . '/core/smacktalk-public-controller.php';

$fail = 0;
$check = static function (string $what, bool $ok) use (&$fail): void {
    echo ($ok ? 'PASS ' : 'FAIL ') . $what . "\n";
    if (!$ok) $fail++;
};

$pdo = class_exists('Pdo\Sqlite') ? PDO::connect('sqlite::memory:') : new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$now = static fn(): string => gmdate('Y-m-d H:i:s');
method_exists($pdo, 'createFunction') ? $pdo->createFunction('NOW', $now, 0) : $pdo->sqliteCreateFunction('NOW', $now, 0);
$pdo->exec("CREATE TABLE snap_images (id INTEGER PRIMARY KEY, img_file TEXT, img_thumb_square TEXT,
    img_thumb_aspect TEXT, img_width INTEGER, img_height INTEGER, img_title TEXT,
    img_status TEXT, img_date TEXT)");
$pdo->exec("CREATE TABLE snap_posts (id INTEGER PRIMARY KEY, title TEXT, slug TEXT, created_at TEXT,
    featured_image_id INTEGER, post_type TEXT, status TEXT, description TEXT DEFAULT '', content TEXT DEFAULT '')");
$past = '2020-01-01 00:00:00';
$future = '2999-01-01 00:00:00';
$img = $pdo->prepare('INSERT INTO snap_images VALUES (?,?,?,?,?,?,?,?,?)');
$img->execute([1, 'img/wide.jpg', 'img/sq_wide.jpg', 'img/as_wide.jpg', 3000, 1000, 'Wide', 'published', $past]);
$img->execute([2, 'img/tall.jpg', 'img/sq_tall.jpg', 'img/as_tall.jpg', 1000, 3000, 'Tall', 'published', $past]);
$img->execute([3, 'img/hidden.jpg', '', '', 800, 600, 'Hidden', 'draft', $past]);
$img->execute([4, 'img/nosize.jpg', '', '', 0, 0, 'No size', 'published', $past]);
$post = $pdo->prepare('INSERT INTO snap_posts (id,title,slug,created_at,featured_image_id,post_type,status) VALUES (?,?,?,?,?,?,?)');
$post->execute([10, 'A wide one', 'a-wide-one', $past, 1, 'longform', 'published']);
$post->execute([11, 'A <tall> one', 'a-tall-one', $past, 2, 'longform', 'published']);
$post->execute([12, 'Photo hidden', 'photo-hidden', $past, 3, 'longform', 'published']);
$post->execute([13, 'No picture', 'no-picture', $past, null, 'longform', 'published']);
$post->execute([14, 'Draft', 'draft-post', $past, 1, 'longform', 'draft']);
$post->execute([15, 'Scheduled', 'scheduled', $future, 1, 'longform', 'published']);
$post->execute([16, 'Size unknown', 'size-unknown', $past, 4, 'longform', 'published']);

$manifest = static fn(string $skin): array =>
    snapsmack_load_manifest($root . '/skins/' . $skin . '/manifest.json');
$archive = static fn(array $settings, string $skin): array =>
    snapsmack_smacktalk_request($pdo, $settings, ['view' => 'archive'], $manifest($skin));

foreach (['stanley', 'writing-with-impact'] as $skin) {
    $check("fixture premise: {$skin} declares archive_source featured-posts",
        ($manifest($skin)['archive_source'] ?? '') === 'featured-posts');
}
$check('fixture premise: ALFRED keeps the photograph archive',
    ($manifest('alfred')['archive_source'] ?? '') === '');

// --- the moved data contract --------------------------------------------------
$r = $archive(['archive_layout' => 'cropped'], 'stanley');
$tiles = $r['tiles'] ?? [];
$byUrl = [];
foreach ($tiles as $t) $byUrl[$t['url'] ?? ''] = $t;
$check('archive answers with kind archive', ($r['kind'] ?? '') === 'archive');
$check('one tile per published post with a published featured photograph (3: wide, tall, size unknown)',
    count($tiles) === 3);
$check('newest post first, as the old query ordered it',
    array_column($tiles, 'title') === ['Size unknown', 'A <tall> one', 'A wide one']);
$check('each tile links to its POST, not to the photograph',
    isset($byUrl['/a-wide-one'], $byUrl['/a-tall-one']));
$check('a landscape clamps to 3:2 (1.5000)', ($byUrl['/a-wide-one']['ratio'] ?? '') === '1.5000');
$check('a portrait clamps to 2:3 (0.6667)', ($byUrl['/a-tall-one']['ratio'] ?? '') === '0.6667');
$check('an unknown size falls back to 1', ($byUrl['/size-unknown']['ratio'] ?? '') === '1.0000');
$check('cropped takes the aspect thumbnail first', ($byUrl['/a-wide-one']['thumb'] ?? '') === '/img/as_wide.jpg');
$check('with no thumbnails the photograph itself is used', ($byUrl['/size-unknown']['thumb'] ?? '') === '/img/nosize.jpg');
$check('the featured photograph id travels for shared hearts', ($byUrl['/a-wide-one']['image_id'] ?? 0) === 1);
$check('cropped layout is reported to the layout', ($r['tile_layout'] ?? '') === 'cropped');

$sq = $archive(['archive_layout' => 'square'], 'stanley');
$sqTiles = [];
foreach ($sq['tiles'] ?? [] as $t) $sqTiles[$t['url'] ?? ''] = $t;
$check('square: every ratio is 1', array_unique(array_column($sq['tiles'] ?? [], 'ratio')) === ['1.0000']);
$check('square: the square thumbnail is preferred', ($sqTiles['/a-wide-one']['thumb'] ?? '') === '/img/sq_wide.jpg');
$check('square layout is reported to the layout', ($sq['tile_layout'] ?? '') === 'square');
$check('an unset archive layout is cropped, as the old skins read it',
    ($archive([], 'stanley')['tile_layout'] ?? '') === 'cropped');

$alfred = $archive([], 'alfred');
$check('a skin without archive_source keeps photograph tiles (no post links)',
    array_filter($alfred['tiles'] ?? [], static fn($t) => isset($t['url'])) === []);
$searched = snapsmack_smacktalk_request($pdo, [], ['view' => 'archive', 'search' => 'wide'], $manifest('stanley'));
$check('a search still answers with photograph matches, not the post wall',
    array_filter($searched['tiles'] ?? [], static fn($t) => isset($t['url'])) === []);

// --- the rendered pages -------------------------------------------------------
$render = static function (string $skin, array $response) use ($root): DOMXPath {
    $view = snapsmack_build_skin_view($response + ['navigation' => []],
        ['site_name' => 'Fixture', 'language' => 'en', 'direction' => 'ltr', 'skin_style_url' => '/skin.css',
         'skin_presentation' => snapsmack_skin_presentation([], $skin)]);
    ob_start();
    $ok = snapsmack_render_strict_skin_template($root . '/skins/' . $skin, 'layout.php', $view);
    $html = (string)ob_get_clean();
    if (!$ok) throw new RuntimeException("{$skin} did not render");
    $doc = new DOMDocument();
    libxml_use_internal_errors(true);
    $doc->loadHTML('<?xml encoding="utf-8"?>' . $html);
    libxml_clear_errors();
    return new DOMXPath($doc);
};
$cls = static fn(string $c): string => "contains(concat(' ', normalize-space(@class), ' '), ' {$c} ')";

foreach (['stanley' => 'stanley', 'writing-with-impact' => 'wwi'] as $skin => $p) {
    $x = $render($skin, $r);
    $items = $x->query("//*[{$cls($p . '-archive-grid')}]/a[{$cls($p . '-archive-item')}]");
    $check("{$skin}: every tile is a .{$p}-archive-item inside .{$p}-archive-grid (3)", $items->length === 3);
    $wide = $x->query("//a[{$cls($p . '-archive-item')}][@href='/a-wide-one']")->item(0);
    $check("{$skin}: the tile links to the post", $wide !== null);
    $check("{$skin}: the tile carries its generated ratio",
        $wide !== null && str_contains($wide->getAttribute('style'), 'aspect-ratio:1.5000'));
    $check("{$skin}: the tile names the post for screen readers",
        $wide !== null && $wide->getAttribute('aria-label') === 'A wide one');
    $img = $wide?->getElementsByTagName('img')->item(0);
    $check("{$skin}: the thumbnail is the image, lazily loaded",
        $img !== null && $img->getAttribute('src') === '/img/as_wide.jpg' && $img->getAttribute('loading') === 'lazy');
    $check("{$skin}: a title with markup is escaped, not executed",
        $x->query('//tall')->length === 0
        && $x->query("//a[@aria-label='A <tall> one']")->length === 1);
    $xs = $render($skin, $sq);
    $check("{$skin}: square mode marks the grid archive-layout-square",
        $xs->query("//*[{$cls($p . '-archive-grid')}][{$cls('archive-layout-square')}]")->length === 1);
    $css = (string)file_get_contents($root . '/skins/' . $skin . '/style.css');
    $check("{$skin}: style.css still styles .{$p}-archive-item", str_contains($css, ".{$p}-archive-item"));
}
$wx = $render('writing-with-impact', $r);
$check('writing-with-impact: tiles keep the wwi-image-frame border hook',
    $wx->query("//a[{$cls('wwi-archive-item')}][{$cls('wwi-image-frame')}]")->length === 3);

$photoTiles = ['kind' => 'archive', 'page_title' => 'ARCHIVE', 'tiles' => [
    ['image_id' => 1, 'full' => '/img/wide.jpg', 'thumb' => '/img/as_wide.jpg', 'title' => 'Wide', 'width' => 3000, 'height' => 1000],
    ['image_id' => 2, 'full' => '/img/tall.jpg', 'thumb' => '/img/as_tall.jpg', 'title' => 'Tall', 'width' => 1000, 'height' => 3000],
]];
$tx = $render('telegram', $photoTiles);
$tt = $tx->query("//*[{$cls('alfred-archive-grid')}]/a[{$cls('alfred-archive-tile')}][@data-full][@data-title]");
$check('telegram: every tile is an .alfred-archive-tile with data-full and data-title in the grid (2)', $tt->length === 2);
$first = $tt->item(0);
$check('telegram: a tile opens the full photograph',
    $first !== null && $first->getAttribute('href') === '/img/wide.jpg' && $first->getAttribute('data-full') === '/img/wide.jpg');
$check('telegram: the lightbox the archive engine drives is on the page',
    $tx->query("//*[@id='alfred-archive-lightbox'][{$cls('alfred-lightbox')}]")->length === 1
    && $tx->query("//*[{$cls('alfred-lb-img')}]")->length === 1);
$check('telegram: the viewer is not hidden from screen readers once opened (no fixed aria-hidden)',
    $tx->query("//*[@id='alfred-archive-lightbox'][@aria-hidden]")->length === 0);
$check('telegram: the manifest loads the archive lightbox engine',
    in_array('smack-alfred-archive', $manifest('telegram')['require_scripts'] ?? [], true));
$check('telegram: an empty archive says so instead of drawing an empty grid',
    $render('telegram', ['kind' => 'archive', 'tiles' => []])->query("//*[{$cls('alfred-archive-grid')}]")->length === 0);
$check('telegram: style.css still styles .alfred-archive-tile and the lightbox',
    str_contains((string)file_get_contents($root . '/skins/telegram/style.css'), '.alfred-archive-tile')
    && str_contains((string)file_get_contents($root . '/skins/telegram/style.css'), '.alfred-lightbox'));

echo "\n";
if ($fail) { echo "FAILED ({$fail})\n"; exit(1); }
echo "ALL PASS\n";

// ===== SNAPSMACK EOF =====
