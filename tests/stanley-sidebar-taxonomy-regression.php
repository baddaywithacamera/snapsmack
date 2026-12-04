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
 * THE FIRST BUILD OF THIS FILE PASSED AND THE PAGE WAS STILL WRONG. It fed the
 * sidebar into the view by hand, and the code only supplied it from
 * snapsmack_public_presentation() -- which neither strict path in index.php
 * calls. Codex rendered the real page on MariaDB and the lists were missing
 * (room 12194). So the ENTRY POINT is checked below: index.php cannot be
 * included without running a whole request (see brand-logo-reaches-a-strict-
 * skin-regression.php), so its two view arrays are read from source with the
 * comments stripped, and the helper they call is then CALLED here.
 *
 * Also covered (PM 12195): month Archives, five-at-random Blogroll with
 * "see the rest", Meta from the skin's options, the search box, and the
 * retro-classic variant.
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
$pdo->exec("CREATE TABLE snap_blogroll (id INTEGER PRIMARY KEY, peer_name TEXT, peer_url TEXT, peer_desc TEXT, cat_id INTEGER, sort_order INTEGER DEFAULT 0)");
$pdo->exec("CREATE TABLE snap_blogroll_cats (id INTEGER PRIMARY KEY, cat_name TEXT)");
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
$post->execute([11, 'Beta post', 'beta-post', '2021-12-15 09:00:00', 2, 'longform', 'published']);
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
$side = snapsmack_prepare_public_sidebar($pdo, [], $manifest('stanley'), 'stanley');
$check('Categories: only those with posts the filtered archive shows, ALPHABETICAL',
    array_column($side['categories'], 'label') === ['Apple', 'Zebra']);
$check('each category links to the archive filtered to it',
    array_column($side['categories'], 'url') === ['/archive?category=2', '/archive?category=1']);
$check('each carries its POST count', array_column($side['categories'], 'count') === [1, 1]);
$check('Albums: only the one with a post', array_column($side['albums'], 'label') === ['Road trip']
    && ($side['albums'][0]['url'] ?? '') === '/archive?album=1');
$alfred = snapsmack_prepare_public_sidebar($pdo, [], $manifest('alfred'), 'alfred');
$check('a skin that does not ask (no sidebar_widgets) gets the empty shape (no query cost, no change)',
    $alfred === ['categories' => [], 'albums' => [], 'archives' => [], 'blogroll' => [], 'meta' => [], 'search_url' => '', 'entries_rss_url' => '']);
$check('fixture premise: STANLEY asks for the sidebar', ($manifest('stanley')['sidebar_widgets'] ?? '') === '1');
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
    'sidebar' => $side]);
$check('fixture premise: the sidebar renders', $x->query("//aside[@id='stanley-sidebar']")->length === 1);
$check('About prints the site description, not the tagline', $text($x, $about) === 'Pictures of things I found.');
$check('Categories section follows About and Archives, in order, with counts',
    $x->query("//aside[@id='stanley-sidebar']/section[h2='About']/following-sibling::nav[1][h2='Archives']/following-sibling::nav[1][h2='Categories']")->length === 1
    && $text($x, "//nav[h2='Categories']/ul/li[1]") === 'Apple (1)' && $text($x, "//nav[h2='Categories']/ul/li[2]") === 'Zebra (1)');
$check('category links point at the filtered archive',
    $x->query("//nav[h2='Categories']//a[@href='/archive?category=2']")->length === 1);
$check('Albums section sits directly below Categories',
    $x->query("//nav[h2='Categories']/following-sibling::*[1][self::nav][h2='Albums']")->length === 1
    && $x->query("//nav[h2='Albums']//a[@href='/archive?album=1']")->length === 1);
$check('the lists use the sidebar markup STANLEY already styles (.widget > ul > li > a)',
    $x->query("//aside[@id='stanley-sidebar']/nav[contains(concat(' ', @class, ' '), ' widget ')][h2='Categories']/ul/li/a")->length === 2);

$y = $render(['tagline' => 'tasteless? terrible? terrific!', 'site_description' => '',
    'sidebar' => ['categories' => [], 'albums' => []]]);
$check('no site description: About falls back to the tagline, as before', $text($y, $about) === 'tasteless? terrible? terrific!');
$check('no categories or albums: neither heading is printed',
    $y->query("//aside[@id='stanley-sidebar']//h2[.='Categories' or .='Albums']")->length === 0);
$z = $render(['tagline' => '', 'site_description' => '']);
$check('neither set: no empty About section', $z->query("//aside[@id='stanley-sidebar']//h2[.='About']")->length === 0);

// --- month Archives (Kubrick order: after About, before Categories) ---------------
$check('?month= filters the featured-posts archive to that month', $titles(['month' => '2021-12']) === ['Beta post']
    && $titles(['month' => '2020-01']) === ['Alpha post']);
$check('a malformed month is ignored, never an error or an empty page', $titles(['month' => "2021-13' OR 1=1"]) === ['Beta post', 'Alpha post']);
$check('December rolls over to January for the range end',
    SnapPublicRepository::monthRange('2021-12') === ['2021-12-01 00:00:00', '2022-01-01 00:00:00']);
$check('Archives: one link per month, NEWEST first, labelled as Kubrick did',
    array_column($side['archives'], 'label') === ['December 2021', 'January 2020']
    && array_column($side['archives'], 'url') === ['/archive?month=2021-12', '/archive?month=2020-01']
    && array_column($side['archives'], 'count') === [1, 1]);
foreach ($side['archives'] as $entry) {
    parse_str((string)parse_url($entry['url'], PHP_URL_QUERY), $q);
    $check("following the {$entry['label']} link lands on a non-empty archive", $titles($q) !== []);
}
$redirect = snapsmack_smacktalk_request($pdo, [], ['view' => 'archive', 'requested_slug' => 'archive.php', 'month' => '2021-12',
    'route_aliases' => ['archive' => 'archive']], $manifest('stanley'));
$check('a canonical archive redirect keeps the month, as it keeps category and album',
    !isset($redirect['redirect']) || str_contains((string)$redirect['redirect'], 'month=2021-12'));

// --- Blogroll: five at random, all when five or fewer, always "see the rest" -------
$pdo->exec("INSERT INTO snap_blogroll_cats VALUES (1,'Friends')");
$ins = $pdo->prepare('INSERT INTO snap_blogroll (peer_name, peer_url, peer_desc, cat_id) VALUES (?,?,?,1)');
foreach (['One', 'Two', 'Three'] as $i => $n) $ins->execute([$n, 'https://' . strtolower($n) . '.example/', 'desc']);
$few = snapsmack_prepare_public_sidebar($pdo, [], $manifest('stanley'), 'stanley')['blogroll'];
$check('three entries: all three show', count($few['items'] ?? []) === 3);
$check('"see the rest" links to the blogroll page even when all show', ($few['all_url'] ?? '') === '/blogroll');
$check('entries are linked titles only: no description travels to the sidebar',
    array_keys($few['items'][0] ?? []) === ['label', 'url']);
foreach (['Four', 'Five', 'Six', 'Seven', 'Eight', 'Nine'] as $n) $ins->execute([$n, 'https://' . strtolower($n) . '.example/', '']);
$ins->execute(['Not a link', 'javascript:alert(1)', '']);
$draws = [];
for ($k = 0; $k < 40; $k++) {
    $b = snapsmack_prepare_public_sidebar($pdo, [], $manifest('stanley'), 'stanley')['blogroll'];
    $draws[implode(',', array_column($b['items'], 'label'))] = count($b['items']);
}
$check('nine valid entries: exactly five each time', array_unique(array_values($draws)) === [5]);
$check('and the five CHANGE between loads (server-side shuffle)', count($draws) > 1);
$check('an invalid address never reaches the sidebar', !str_contains(implode(',', array_keys($draws)), 'Not a link'));
$check('blogroll switched off in Settings: no Blogroll section',
    snapsmack_prepare_public_sidebar($pdo, ['blogroll_enabled' => '0'], $manifest('stanley'), 'stanley')['blogroll'] === []);

// --- Meta: defaults the owner can hide, plus links of their own -------------------
$meta = static fn(array $settings): array => snapsmack_prepare_public_sidebar($pdo, $settings, $manifest('stanley'), 'stanley')['meta'];
$check('default Meta, in Kubrick order: "Log in" to TURDPRESS, then Entries RSS',
    $meta([]) === [['label' => 'Log in', 'url' => '/tp-admin/'], ['label' => 'Entries RSS', 'url' => '/rss']]);
$check('"Log in" never points at the real admin or its login slug',
    !preg_grep('~smack-admin|snap-in|login_slug~', array_column($meta(['login_slug' => 'snap-in']), 'url')));
$check('the owner can hide each default', $meta(['meta_show_login' => '0']) === [['label' => 'Entries RSS', 'url' => '/rss']]
    && $meta(['meta_show_login' => '0', 'meta_show_rss' => '0']) === []);
// Classic through the REAL settings path: index.php:134 runs
// snapsmack_apply_skin_settings() first, which fills every bare option key
// with its manifest default. The first build mistook that for an owner's
// choice and showed Log in on a fresh Classic site (Codex, room 12213).
require_once $root . '/core/skin-settings.php';
$entry = static function (array $saved) use ($meta): array {
    snapsmack_apply_skin_settings($saved, 'stanley');
    return $meta($saved);
};
$labels = static fn(array $items): array => array_column($items, 'label');
$check('fixture premise: the real settings path fills the bare key with the default',
    (static function (): bool { $s = []; snapsmack_apply_skin_settings($s, 'stanley'); return ($s['meta_show_login'] ?? null) === '1'; })());
$check('Classic, fresh install (owner never chose): "Log in" is hidden',
    $labels($entry(['active_skin_variant' => 'retro-classic'])) === ['Entries RSS']);
$check('Classic, owner switched it on: "Log in" shows',
    $labels($entry(['active_skin_variant' => 'retro-classic', 'stanley__meta_show_login' => '1'])) === ['Log in', 'Entries RSS']);
$check('Classic, owner switched it off: hidden',
    $labels($entry(['active_skin_variant' => 'retro-classic', 'stanley__meta_show_login' => '0'])) === ['Entries RSS']);
$check('not Classic, fresh: "Log in" shows by default; owner Hide hides it',
    $labels($entry(['active_skin_variant' => 'retro-flicker'])) === ['Log in', 'Entries RSS']
    && $labels($entry(['active_skin_variant' => 'retro-flicker', 'stanley__meta_show_login' => '0'])) === ['Entries RSS']);
$check('the owner\'s own links appear after the defaults',
    $meta(['meta_show_login' => '0', 'meta_link_1_label' => 'Flickr', 'meta_link_1_url' => 'https://flickr.com/x', 'meta_link_3_label' => 'Colophon', 'meta_link_3_url' => '/colophon'])
    === [['label' => 'Entries RSS', 'url' => '/rss'], ['label' => 'Flickr', 'url' => 'https://flickr.com/x'], ['label' => 'Colophon', 'url' => '/colophon']]);
$check('a javascript: or protocol-relative address is refused, and a link needs both fields',
    $meta(['meta_show_login' => '0', 'meta_show_rss' => '0', 'meta_link_1_label' => 'x', 'meta_link_1_url' => 'javascript:alert(1)',
           'meta_link_2_label' => 'y', 'meta_link_2_url' => '//evil.example', 'meta_link_3_label' => '', 'meta_link_3_url' => '/a']) === []);

// --- search box and the rendered new sections --------------------------------------
$full = snapsmack_prepare_public_sidebar($pdo, ['meta_show_login' => '0', 'meta_link_1_label' => 'Flickr', 'meta_link_1_url' => 'https://flickr.com/x'], $manifest('stanley'), 'stanley');
$w = $render(['tagline' => 't', 'site_description' => '', 'sidebar' => $full,
    'footer' => ['slots' => [['kind' => 'copyright', 'year' => '2026', 'site_name' => 'Fixture']]]]);
$check('the search box comes first and submits ?q= to the archive',
    $w->query("//aside[@id='stanley-sidebar']/*[1]//form[@action='/archive'][@method='get']//input[@name='q']")->length === 1);
$check('Kubrick order: Search, Pages, About, Archives, Categories, Albums, Blogroll, Meta',
    implode('|', array_map(static fn($n) => trim((string)$n->textContent),
        iterator_to_array($w->query("//aside[@id='stanley-sidebar']/*/h2")))) === 'Pages|About|Archives|Categories|Albums|Blogroll|Meta');
$check('Blogroll prints five linked titles and "see the rest"',
    $w->query("//nav[h2='Blogroll']/ul/li/a")->length === 5
    && $w->query("//nav[h2='Blogroll']//a[@href='/blogroll'][.='see the rest']")->length === 1);
$check('Meta prints its links, without counts',
    $text($w, "//nav[h2='Meta']/ul/li[1]") === 'Entries RSS' && $w->query("//nav[h2='Meta']//a[@href='https://flickr.com/x']")->length === 1);

// --- the Kubrick footer lines, above the existing footer items --------------------
$footerText = trim(preg_replace('/\s+/', ' ', (string)$w->query("//footer[@id='stanley-footer']")->item(0)?->textContent));
$check('footer line 1: "{site name} is proudly powered by SNAPSMACK", linked to snapsmack.ca',
    $text($w, "//footer[@id='stanley-footer']//p[contains(@class,'stanley-powered')]") === 'Fixture is proudly powered by SNAPSMACK'
    && $w->query("//p[contains(@class,'stanley-powered')]/a[@href='https://snapsmack.ca'][.='SNAPSMACK']")->length === 1);
$check('footer line 2: "Entries (RSS)." only -- SNAPSMACK has no comments feed, so none is faked',
    $w->query("//p[contains(@class,'stanley-feeds')]/a[@href='/rss'][.='Entries (RSS)']")->length === 1
    && !str_contains($footerText, 'Comments (RSS)'));
$check('the two lines come first, then the existing footer, which is kept (reordered, not deleted)',
    $w->query("//div[@id='footer']/*[1][contains(@class,'stanley-powered')]")->length === 1
    && $w->query("//div[@id='footer']/*[2][contains(@class,'stanley-feeds')]")->length === 1
    && str_contains($footerText, '© 2026 Fixture'));

// --- TURDPRESS: a parody page that cannot take a password ---------------------------
$tpSource = (string)file_get_contents($root . '/tp-admin/index.php');
// Run it as its own PHP process, the way a web request would, so its header()
// calls do not collide with this test's output.
$tpHtml = (string)shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/tp-admin/index.php'));
$tpPhp = (string)preg_replace('~/\*.*?\*/|//[^\n]*|<!--.*?-->~s', '', substr($tpSource, 0, (int)strpos($tpSource, '?>')));
// SS-1781: it may now READ the owner's jokes -- one read-only lookup of the
// active skin and one of <skin>__tp_jokes, through the site's own db.php and
// nothing else. Everything else this check always held still holds.
$check('its PHP reads no request data, starts no session and writes nothing',
    preg_match('~\$_(GET|POST|REQUEST|COOKIE|SERVER|SESSION|FILES|ENV)|session_|file_put|fopen|fwrite|error_log|mail\s*\(|mysqli~i', $tpPhp) === 0);
$tpIncludes = preg_match_all('~\b(require|include)(_once)?\b[^;]*;~i', $tpPhp, $tpInc) ?: 0;
$check('the only file it loads is the site database settings file, core/db.php',
    $tpIncludes === 1 && str_contains($tpInc[0][0], '$tp_db') && str_contains($tpPhp, "dirname(__DIR__) . '/core/db.php'"));
preg_match_all('~(SELECT|INSERT|UPDATE|DELETE|REPLACE|CREATE|DROP|ALTER|TRUNCATE)\b~', $tpPhp, $tpSql);
$check('its database use is two read-only SELECTs and nothing that writes',
    count($tpSql[1]) === 2 && array_unique($tpSql[1]) === ['SELECT'] && !preg_match('~->exec\s*\(~', $tpPhp));
$check('it sends the noindex header itself, so no folder .htaccess is needed',
    str_contains($tpPhp, "header('X-Robots-Tag: noindex, nofollow')"));
// THE CHECK THAT WOULD HAVE CAUGHT IT: sc-release.php ships only allowlisted
// extensions, so an index.html or .htaccess never reaches an install.
$release = (string)file_get_contents($root . '/smack-central/sc-release.php');
preg_match('~\$allow_ext\s*=\s*\[([^\]]*)\]~', $release, $am);
$allowExt = array_map(static fn($e) => trim($e, " '\""), explode(',', $am[1] ?? ''));
$tpFiles = array_values(array_diff(scandir($root . '/tp-admin') ?: [], ['.', '..']));
$unshipped = array_values(array_filter($tpFiles, static fn($f) => !in_array(strtolower(pathinfo($f, PATHINFO_EXTENSION)), $allowExt, true)));
$check('fixture premise: the release allowlist was found (' . count($allowExt) . ' types)', in_array('php', $allowExt, true) && !in_array('html', $allowExt, true));
$check('every TURDPRESS file is a type the release actually ships (unshipped: ' . implode(',', $unshipped) . ')',
    $tpFiles !== [] && $unshipped === [] && in_array('index.php', $tpFiles, true));
$tpJs = (string)file_get_contents($root . '/tp-admin/turdpress.js');
$tpCode = (string)preg_replace('~/\*.*?\*/|//[^\n]*~s', '', $tpJs);
$tp = new DOMDocument();
libxml_use_internal_errors(true);
$tp->loadHTML($tpHtml);
libxml_clear_errors();
$tx = new DOMXPath($tp);
$check('the route is /tp-admin/', snap_route_url_raw('tp-admin') === '/tp-admin/');
$check('TURDPRESS has no form and nothing with an action, so nothing can be submitted',
    $tx->query('//form')->length === 0 && $tx->query('//*[@action or @formaction]')->length === 0);
$check('its inputs carry no name, so even a form could not post them',
    $tx->query('//input')->length >= 3 && $tx->query('//input[@name]')->length === 0);
$check('a password field exists for the look, and the button is type="button"',
    $tx->query("//input[@type='password']")->length === 1 && $tx->query("//button[@type='button']")->length === 1
    && $tx->query("//button[not(@type='button')]")->length === 0);
$check('its script makes no network request and never reads what was typed',
    preg_match('~fetch\s*\(|XMLHttpRequest|sendBeacon|WebSocket|\.value\b|navigator\.|localStorage|document\.cookie|new\s+Image~', $tpCode) === 0);
$check('it stays out of search', $tx->query("//meta[@name='robots'][contains(@content,'noindex')]")->length === 1);
$check('"Lost your innocence?" links to snapsmack.ca (Sean, room 12188)',
    $tx->query("//a[@href='https://snapsmack.ca'][normalize-space(.)='Lost your innocence?']")->length === 1);
$check('the approved TURDPRESS logo is available as a PNG and renders in the 84-pixel slot',
    $tx->query('//h1//img[@src="tp-logo.png" and @width="84" and @height="84"]')->length === 1
    && (getimagesize($root . '/tp-admin/tp-logo.png')[2] ?? null) === IMAGETYPE_PNG);
// Sean's pick (room, 2026-12-04): twenty jokes, every one an ERROR line, and
// no placeholder wording anywhere a visitor could see it.
$tpJokes = preg_match('~var jokes = (\[.*?\]);~s', $tpJs, $tpM) ? json_decode($tpM[1], true) : null;
$check('TURDPRESS carries the twenty picked jokes, each an ERROR line',
    is_array($tpJokes) && count($tpJokes) === 20
    && count(array_filter($tpJokes, static fn($j): bool => is_string($j) && str_starts_with($j, 'ERROR: '))) === 20);
$check('and no PLACEHOLDER or "awaiting Sean" text ships in the page or its script',
    !preg_match('~PLACEHOLDER|awaiting Sean~i', $tpJs . (string)file_get_contents($root . '/tp-admin/index.php')));
$check('the draft Sean dropped (a fake successful login) is not among them',
    is_array($tpJokes) && !in_array(true, array_map(static fn($j): bool => str_contains((string)$j, 'Logged in successfully'), $tpJokes), true));
$guard = (string)file_get_contents($root . '/core/htaccess-template');
preg_match('~RewriteRule \^\(([^)]*wp-login[^)]*)\)~', $guard, $g);
$check('tp-admin is NOT in the probe guard that bans an IP for 30 days',
    ($g[1] ?? '') !== '' && preg_match('~^(' . $g[1] . ')~', 'tp-admin/') === 0 && preg_match('~^(' . $g[1] . ')~', 'wp-login.php') === 1);

// --- retro-classic: the plain Kubrick STANLEY ---------------------------------------
require_once $root . '/core/public-skin-presentation.php';
$classic = snapsmack_skin_presentation(['active_skin_variant' => 'retro-classic'], 'stanley');
$check('retro-classic is a declared variant with its own label', isset($manifest('stanley')['variants']['retro-classic']));
$check('it is honoured, not reset to the crossover default', ($classic['stanley']['variant'] ?? '') === 'retro-classic'
    && ($classic['stanley']['reality_class'] ?? 'x') === '');
$engine = (string)file_get_contents($root . '/assets/js/ss-engine-crossover.js');
$check('and the crossover engine (glimpse and favicon swap) runs only for the two *-flicker variants',
    str_contains($engine, "const productionEnabled = variant === 'retro-flicker' || variant === 'other-flicker';"));

// --- THE ENTRY POINT: index.php supplies it on BOTH strict paths -------------------
$index = (string)preg_replace('~/\*.*?\*/|^\s*//[^\n]*~ms', '', (string)file_get_contents($root . '/index.php'));
$needle = "'sidebar' => snapsmack_prepare_public_sidebar(\$pdo, \$settings, ";
$check('index.php supplies the sidebar on BOTH strict view arrays (SMACKTALK and public), found '
    . substr_count($index, $needle), substr_count($index, $needle) === 2);
$smacktalkArray = substr($index, (int)strpos($index, '$_strict_view = snapsmack_build_skin_view($_smacktalk, ['));
$smacktalkArray = substr($smacktalkArray, 0, (int)strpos($smacktalkArray, ']);'));
$check('one of them is the SMACKTALK array STANLEY renders through (the one the first build missed)',
    str_contains($smacktalkArray, $needle));
$check('and the SMACKTALK request passes ?month= to the controller',
    preg_match("~'month' => is_string\(\\\$_GET\['month'\] \?\? null\)~", $index) === 1);
$built = snapsmack_build_skin_view(['kind' => 'archive', 'tiles' => [], 'navigation' => []],
    ['site_name' => 'F', 'sidebar' => $full]);
$check('the view contract carries the key through to the layout', ($built['site']['sidebar']['archives'] ?? []) !== []);

// --- the two CSS items folded into this version (Codex's, measured by Codex) -------
$css = (string)file_get_contents($root . '/skins/stanley/style.css');
$check('SS-1776: the masthead carries one 21px radius on all four corners',
    str_contains($css, 'border-radius: 21px;') && !str_contains($css, 'border-radius: 21px 21px 16px 16px;'));

echo "\n";
if ($fail) { echo "FAILED ({$fail})\n"; exit(1); }
echo "ALL PASS\n";

// ===== SNAPSMACK EOF =====
