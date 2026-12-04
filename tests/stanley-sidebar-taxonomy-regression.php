<?php
declare(strict_types=1);

// SNAPSMACK_EOF_HEADER
// Last non-empty line must be: // ===== SNAPSMACK EOF =====

/**
 * SS-1774 / SS-1775 and the STANLEY About text (PM rooms 12168, 12169, 12180).
 *
 * Sean asked for Kubrick's sidebar "Categories" and "Albums" lists on STANLEY,
 * alphabetical, each linking to its archive. STANLEY's archive is a wall of
 * its POSTS ("archive_source": "featured-posts", SS-1211), and that archive
 * ignored ?category= and ?album= entirely -- every link would have opened the
 * same unfiltered page (room 12172). The PM ruled Option A: the featured-posts
 * archive honours the filter.
 *
 * A long-form post is in a category when the POST carries it (the editor saves
 * snap_post_cat_map / snap_post_album_map and the post page lists those) or
 * when its featured photograph does. The sidebar lists only entries the
 * filtered archive has posts for, with the post count Kubrick printed.
 *
 * STANLEY's About printed the tagline, so it repeated the masthead. It now
 * prints Settings -> site description and falls back to the tagline only when
 * that is empty.
 *
 * This drives the real controller and repository against sqlite and renders
 * the real STANLEY layout. NOT CHECKED here: geometry and styling (Codex), and
 * MySQL (the suite runs sqlite; the queries use only EXISTS, JOIN, GROUP BY).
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
require_once $root . '/core/skin-view-model.php';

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
    img_thumb_aspect TEXT, img_width INTEGER, img_height INTEGER, img_title TEXT, img_status TEXT, img_date TEXT)");
$pdo->exec("CREATE TABLE snap_posts (id INTEGER PRIMARY KEY, title TEXT, slug TEXT, created_at TEXT,
    featured_image_id INTEGER, post_type TEXT, status TEXT, description TEXT DEFAULT '', content TEXT DEFAULT '')");
$pdo->exec("CREATE TABLE snap_categories (id INTEGER PRIMARY KEY, cat_name TEXT, show_in_archive INTEGER DEFAULT 1)");
$pdo->exec("CREATE TABLE snap_albums (id INTEGER PRIMARY KEY, album_name TEXT)");
foreach (['snap_post_cat_map (post_id INTEGER, cat_id INTEGER)', 'snap_image_cat_map (image_id INTEGER, cat_id INTEGER)',
          'snap_post_album_map (post_id INTEGER, album_id INTEGER)', 'snap_image_album_map (image_id INTEGER, album_id INTEGER)'] as $t) {
    $pdo->exec("CREATE TABLE {$t}");
}
$past = '2020-01-01 00:00:00';
$img = $pdo->prepare('INSERT INTO snap_images VALUES (?,?,?,?,?,?,?,?,?)');
$img->execute([1, 'img/a.jpg', 'img/sq_a.jpg', 'img/as_a.jpg', 1200, 800, 'A', 'published', $past]);
$img->execute([2, 'img/b.jpg', 'img/sq_b.jpg', 'img/as_b.jpg', 1200, 800, 'B', 'published', $past]);
$img->execute([3, 'img/c.jpg', 'img/sq_c.jpg', 'img/as_c.jpg', 1200, 800, 'C', 'draft', $past]);
$post = $pdo->prepare('INSERT INTO snap_posts (id,title,slug,created_at,featured_image_id,post_type,status) VALUES (?,?,?,?,?,?,?)');
$post->execute([10, 'Alpha post', 'alpha-post', $past, 1, 'longform', 'published']);
$post->execute([11, 'Beta post', 'beta-post', $past, 2, 'longform', 'published']);
$post->execute([12, 'Photo is a draft', 'gamma', $past, 3, 'longform', 'published']);
$post->execute([13, 'Draft post', 'delta', $past, 1, 'longform', 'draft']);
$pdo->exec("INSERT INTO snap_categories VALUES (1,'Zebra',1),(2,'Apple',1),(3,'Only a hidden photo',1),(4,'Only a draft',1),(5,'Not in archive',0)");
$pdo->exec("INSERT INTO snap_albums VALUES (1,'Road trip'),(2,'Nothing in it')");
$pdo->exec("INSERT INTO snap_post_cat_map VALUES (10,1),(12,3),(13,4),(10,5)");   // the POST carries Zebra
$pdo->exec("INSERT INTO snap_image_cat_map VALUES (2,2)");                         // Beta's PHOTO carries Apple
$pdo->exec("INSERT INTO snap_post_album_map VALUES (11,1)");

$manifest = static fn(string $skin): array => snapsmack_load_manifest($root . '/skins/' . $skin . '/manifest.json');
$titles = static function (array $query) use ($pdo, $manifest): array {
    $r = snapsmack_smacktalk_request($pdo, [], ['view' => 'archive'] + $query, $manifest('stanley'));
    return array_map(static fn(array $t): string => (string)($t['title'] ?? ''), $r['tiles'] ?? []);
};

// --- Option A: the featured-posts archive filters -----------------------------
$check('fixture premise: STANLEY is a featured-posts skin', ($manifest('stanley')['archive_source'] ?? '') === 'featured-posts');
$check('unfiltered archive is unchanged: both visible posts, newest first', $titles([]) === ['Beta post', 'Alpha post']);
$check('?category= a category the POST carries: only that post', $titles(['category' => 1]) === ['Alpha post']);
$check('?category= a category the featured PHOTO carries: only that post', $titles(['category' => 2]) === ['Beta post']);
$check('?album= filters too', $titles(['album' => 1]) === ['Beta post']);
$check('a category whose only post has a draft photograph: empty, nothing leaks', $titles(['category' => 3]) === []);
$check('a category whose only post is a draft: empty', $titles(['category' => 4]) === []);

// --- the sidebar lists -----------------------------------------------------------
$side = snapsmack_featured_post_sidebar_taxonomy($pdo, $manifest('stanley'));
$check('Categories: only those with posts the filtered archive shows, ALPHABETICAL',
    array_column($side['categories'], 'label') === ['Apple', 'Zebra']);
$check('each category links to the archive filtered to it',
    array_column($side['categories'], 'url') === ['/archive?category=2', '/archive?category=1']);
$check('each carries its POST count', array_column($side['categories'], 'count') === [1, 1]);
$check('Albums: only the one with a post', array_column($side['albums'], 'label') === ['Road trip']
    && ($side['albums'][0]['url'] ?? '') === '/archive?album=1');
$alfred = snapsmack_featured_post_sidebar_taxonomy($pdo, $manifest('alfred'));
$check('a skin without a featured-posts archive gets empty lists (no query cost, no change)',
    $alfred === ['categories' => [], 'albums' => []]);
foreach ($side['categories'] as $entry) {
    parse_str((string)parse_url($entry['url'], PHP_URL_QUERY), $q);
    $check("following the {$entry['label']} link lands on a non-empty archive", $titles($q) !== []);
}

// --- the rendered sidebar -----------------------------------------------------------
$render = static function (array $site) use ($root): DOMXPath {
    $view = snapsmack_build_skin_view(['kind' => 'archive', 'tiles' => [], 'navigation' => []],
        $site + ['site_name' => 'Fixture', 'language' => 'en', 'direction' => 'ltr', 'skin_style_url' => '/skin.css',
                 'skin_presentation' => snapsmack_skin_presentation([], 'stanley')]);
    ob_start();
    $ok = snapsmack_render_strict_skin_template($root . '/skins/stanley', 'layout.php', $view);
    $html = (string)ob_get_clean();
    if (!$ok) throw new RuntimeException('stanley did not render');
    $doc = new DOMDocument();
    libxml_use_internal_errors(true);
    $doc->loadHTML('<?xml encoding="utf-8"?>' . $html);
    libxml_clear_errors();
    return new DOMXPath($doc);
};
$text = static fn(DOMXPath $x, string $q): string => trim((string)($x->query($q)->item(0)?->textContent ?? ''));
$about = "//aside[@id='stanley-sidebar']/section[h2='About']/p";

$x = $render(['tagline' => 'tasteless? terrible? terrific!', 'site_description' => 'Pictures of things I found.',
    'sidebar_taxonomy' => $side]);
$check('fixture premise: the sidebar renders', $x->query("//aside[@id='stanley-sidebar']")->length === 1);
$check('About prints the site description, not the tagline', $text($x, $about) === 'Pictures of things I found.');
$check('Categories section follows About, in order, with counts',
    $x->query("//aside[@id='stanley-sidebar']/section[h2='About']/following-sibling::nav[h2='Categories']")->length === 1
    && $text($x, "//nav[h2='Categories']/ul/li[1]") === 'Apple (1)' && $text($x, "//nav[h2='Categories']/ul/li[2]") === 'Zebra (1)');
$check('category links point at the filtered archive',
    $x->query("//nav[h2='Categories']//a[@href='/archive?category=2']")->length === 1);
$check('Albums section sits directly below Categories',
    $x->query("//nav[h2='Categories']/following-sibling::*[1][self::nav][h2='Albums']")->length === 1
    && $x->query("//nav[h2='Albums']//a[@href='/archive?album=1']")->length === 1);
$check('the lists use the sidebar markup STANLEY already styles (.widget > ul > li > a)',
    $x->query("//aside[@id='stanley-sidebar']/nav[contains(concat(' ', @class, ' '), ' widget ')][h2='Categories']/ul/li/a")->length === 2);

$y = $render(['tagline' => 'tasteless? terrible? terrific!', 'site_description' => '',
    'sidebar_taxonomy' => ['categories' => [], 'albums' => []]]);
$check('no site description: About falls back to the tagline, as before', $text($y, $about) === 'tasteless? terrible? terrific!');
$check('no categories or albums: neither heading is printed',
    $y->query("//aside[@id='stanley-sidebar']//h2[.='Categories' or .='Albums']")->length === 0);
$z = $render(['tagline' => '', 'site_description' => '']);
$check('neither set: no empty About section', $z->query("//aside[@id='stanley-sidebar']//h2[.='About']")->length === 0);

// --- the two CSS items folded into this version (Codex's, measured by Codex) -------
$css = (string)file_get_contents($root . '/skins/stanley/style.css');
$check('SS-1776: the masthead carries one 21px radius on all four corners',
    str_contains($css, 'border-radius: 21px;') && !str_contains($css, 'border-radius: 21px 21px 16px 16px;'));

echo "\n";
if ($fail) { echo "FAILED ({$fail})\n"; exit(1); }
echo "ALL PASS\n";

// ===== SNAPSMACK EOF =====
