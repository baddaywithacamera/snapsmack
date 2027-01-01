<?php
declare(strict_types=1);

// SNAPSMACK_EOF_HEADER
// Last non-empty line must be: // ===== SNAPSMACK EOF =====

/**
 * BLOG must be the image feed, not the homepage it was moved off.
 *
 * Sean, on foundtextures.ca: "blog link goes to landing page." Measured from
 * the live site the same minute, with the page cache bypassed:
 *
 *   /            -> <h1 class="static-page-title">UNLIMITED TEXTURES...
 *   /blog.php    -> the SAME h1, the SAME body classes
 *                   (homepage-static page-slug-home)
 *   /blog        -> 404
 *
 * WHY. When the owner moves the homepage to a static page, the feed needs an
 * address and the navigation adds a BLOG link saying so -- skin-view-model
 * adds it on exactly that setting. blog.php existed to serve it and sets
 * $_SERVER['SNAPSMACK_FORCE_BLOG'], which index.php reads in eight places.
 *
 * But a STRICT skin never reaches those eight places. It is dispatched to
 * snapsmack_public_runtime() hundreds of lines earlier and exits. The flag
 * was written for the legacy render path and nothing carried it across the
 * conversion, so on every strict skin BLOG and HOME were the same page. And
 * the clean /blog slug was not in the runtime's route allowlist at all, so it
 * fell through to 'resolve', found no page or photograph of that name, and
 * 404ed.
 *
 * The repair is a real route rather than a flag, and "the feed" here means
 * WHATEVER THAT SKIN'S HOME VIEW IS, not a grid. The first repair got this
 * wrong and sent the blog route down the feed path, which handed Sean a grid
 * of thumbnails on foundtextures.ca -- TRUE GRIT, features.has_landing false.
 * His words: "blog is supposed to bring up the landing page which is a solo
 * page." That is the SMACKONEOUT contract: one image, one post.
 *
 * So the blog route says latest_post and hands the decision back to the two
 * branches that already know how each skin opens. A skin with no landing
 * template gets the SOLO newest photograph; a skin that declares a landing,
 * like CHAPLIN, gets its landing. No skin list and no second contract.
 */

$root = dirname(__DIR__);
$pass = 0;
$fail = 0;

function br_test(bool $ok, string $what): void {
    global $pass, $fail;
    if ($ok) { $pass++; echo "  ok    {$what}\n"; }
    else     { $fail++; echo "  FAIL  {$what}\n"; }
}

require_once $root . '/core/public-runtime.php';

echo "The clean /blog address resolves to a route instead of 404ing\n";
$r = snapsmack_public_runtime_request(['slug' => 'blog']);
br_test(($r['route'] ?? '') === 'blog', "/blog resolves to the blog route, not 'resolve'");
$r2 = snapsmack_public_runtime_request(['view' => 'blog']);
br_test(($r2['route'] ?? '') === 'blog', '?view=blog resolves to the blog route');

echo "\nAn ordinary slug is still an ordinary slug\n";
$r3 = snapsmack_public_runtime_request(['slug' => 'a-photograph-called-blogger']);
br_test(($r3['route'] ?? '') === 'resolve', 'a slug that merely contains the word is untouched');
$r4 = snapsmack_public_runtime_request([]);
br_test(($r4['route'] ?? '') === 'landing', 'the bare homepage is still the landing route');

echo "\nThe controller accepts it and treats it as the feed\n";
$controller = (string) file_get_contents($root . '/core/public-controller.php');
br_test(str_contains($controller, "'blog', 'resolve'") || preg_match("/\\\$allowed\s*=\s*\[[^\]]*'blog'/", $controller) === 1,
    'blog is in the controller allowlist, so it is not rejected as an unknown route');
br_test(preg_match("/if \(\\\$route === 'landing' \|\| \\\$route === 'blog'\)/", $controller) === 1,
    'blog enters the landing handler, so it serves the same feed by the same contract');
br_test(str_contains($controller, 'if ($isBlogRoute) $homepageMode = ' . "'latest_post';"),
    'the blog route opens the way that skin opens, by saying latest_post');
br_test(preg_match('/\$isBlogRoute\s*\?\s*null\s*:/', $controller) !== 1,
    'and it does NOT special-case the homepage lookup, which was the wrong first repair');
br_test(str_contains($controller, "if (\$homepageMode === 'static_page') {"),
    "the string photofri-presentation-recovery asserts is left exactly as it was");

// The static-page branch must be the only difference. If the blog route
// skipped the latest_post branch too it would quietly change what a
// latest_post site serves, which is not the fault being repaired.
$landingAt = strpos($controller, "if (\$route === 'landing' || \$route === 'blog')");
$block = $landingAt === false ? '' : substr($controller, $landingAt, 3200);
// Strip comments before counting, so prose about the flag is not mistaken
// for code that acts on it.
$blockCode = preg_replace('#//.*#', '', $block);
br_test($blockCode !== ''
        && substr_count($blockCode, '$isBlogRoute = ') === 1
        && substr_count($blockCode, '$isBlogRoute') === 2,
    'the flag is set once and read once: nothing else about landing changes');

br_test(str_contains($controller, '$homepageMode === ' . "'static_page'")
        && str_contains($controller, '$homepageMode === ' . "'latest_post' && !" . '$skinHasLanding'),
    'both original branches are intact, so a skin without a landing still gets its solo page');

echo "\nblog.php hands the intent to BOTH render paths\n";
$blog = (string) file_get_contents($root . '/blog.php');
br_test(str_contains($blog, "SNAPSMACK_FORCE_BLOG"),
    'the legacy flag is kept, because the legacy path still reads it');
br_test(str_contains($blog, "\$_GET['view'] = 'blog'"),
    'and the view input is set, because that is what the strict controller reads');
$flagAt = strpos($blog, "SNAPSMACK_FORCE_BLOG'] = true");
$viewAt = strpos($blog, "\$_GET['view'] = 'blog'");
$incAt  = strpos($blog, "include __DIR__ . '/index.php'");
br_test($flagAt !== false && $viewAt !== false && $incAt !== false && $flagAt < $incAt && $viewAt < $incAt,
    'both are set BEFORE index.php is included, or neither reaches the request');

echo "\nThe link the navigation offers still points somewhere real\n";
$nav = (string) file_get_contents($root . '/core/gram-nav-links.php');
br_test(str_contains($nav, "case 'blog':"),
    'the nav still resolves a blog item to a URL');
$model = (string) file_get_contents($root . '/core/skin-view-model.php');
br_test(str_contains($model, "'type' => 'blog'"),
    'and the menu still offers BLOG when the homepage is a static page');

echo "\nA single photograph on BLOG gets the same download link as its own page\n";
if (!defined('BASE_URL')) define('BASE_URL', 'https://example.test/');
require_once $root . '/core/skin-render-helpers.php';
$options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION];
$clock = static fn(): string => '2026-12-30 00:00:00';
if (class_exists('Pdo\Sqlite')) {
    $pdo = Pdo\Sqlite::connect('sqlite::memory:', null, null, $options);
    $pdo->createFunction('NOW', $clock, 0);
} else {
    $pdo = new PDO('sqlite::memory:', null, null, $options);
    $pdo->sqliteCreateFunction('NOW', $clock, 0);
}
$pdo->exec(<<<'SQL'
    CREATE TABLE snap_images (
        id INTEGER PRIMARY KEY, img_title TEXT, img_slug TEXT, img_description TEXT, img_alt TEXT,
        img_film TEXT, img_license TEXT, img_date TEXT, img_file TEXT, img_download_url TEXT,
        img_width INTEGER, img_height INTEGER, img_orientation TEXT, allow_comments INTEGER,
        allow_download INTEGER, download_url TEXT, img_thumb_square TEXT, img_thumb_aspect TEXT,
        img_display_options TEXT, img_color_mode TEXT, img_exif TEXT, img_source_file TEXT,
        img_source_url TEXT, post_id INTEGER, sort_order INTEGER DEFAULT 0, img_status TEXT,
        is_sensitive INTEGER, content_warning TEXT
    );
    CREATE TABLE snap_post_images (
        image_id INTEGER, post_id INTEGER, is_cover INTEGER, sort_position INTEGER, img_focus_x INTEGER,
        img_focus_y INTEGER, img_zoom INTEGER, img_size_pct INTEGER, img_border_px INTEGER,
        img_border_color TEXT, img_bg_color TEXT, img_shadow INTEGER
    );
    CREATE TABLE snap_posts (
        id INTEGER PRIMARY KEY, status TEXT, created_at TEXT, post_img_size_pct INTEGER,
        post_border_px INTEGER, post_border_color TEXT, post_bg_color TEXT, post_shadow INTEGER
    );
    CREATE TABLE snap_pages (
        id INTEGER PRIMARY KEY, slug TEXT, title TEXT, content TEXT, image_asset TEXT, image_size TEXT,
        image_align TEXT, image_shadow INTEGER, menu_order INTEGER, created_at TEXT, is_active INTEGER
    );
    CREATE TABLE snap_comments (
        id INTEGER PRIMARY KEY, img_id INTEGER, is_approved INTEGER, is_spam INTEGER, comment_author TEXT,
        comment_url TEXT, comment_text TEXT, comment_date TEXT, ap_source TEXT, ap_actor_url TEXT
    );
    CREATE TABLE snap_albums (id INTEGER PRIMARY KEY, album_name TEXT, album_description TEXT);
    CREATE TABLE snap_image_album_map (image_id INTEGER, album_id INTEGER);
    CREATE TABLE snap_tags (id INTEGER PRIMARY KEY, tag TEXT, slug TEXT);
    CREATE TABLE snap_image_tags (image_id INTEGER, tag_id INTEGER);
    CREATE TABLE snap_settings (setting_key TEXT PRIMARY KEY, setting_val TEXT);
    INSERT INTO snap_pages (id, slug, title, content, is_active) VALUES (2, 'welcome', 'Welcome', '<p>Home</p>', 1);
    INSERT INTO snap_images (id, img_title, img_slug, img_date, img_file, img_status, allow_download, download_url)
        VALUES (1, 'Texture', 'fixture-photo', '2026-01-01', 'img_uploads/texture.jpg', 'published', 1,
            'https://drive.google.com/file/d/fixture-download/view');
    SQL);
$owner = ['active_skin' => 'true-grit', 'site_mode' => 'photoblog', 'homepage_mode' => 'static_page', 'homepage_page_id' => 2];
$manifest = json_decode((string)file_get_contents($root . '/skins/true-grit/manifest.json'), true, 512, JSON_THROW_ON_ERROR);
$home = snapsmack_public_runtime($pdo, ['skin_manifest' => $manifest], $owner + ['global_downloads_enabled' => '1']);
br_test(($home['kind'] ?? '') === 'page' && (int)($home['item']['id'] ?? 0) === 2,
    'the static homepage still resolves to the configured page');
$download = ['url' => 'https://drive.google.com/uc?export=download&id=fixture-download', 'external' => true];
foreach (['blog.php' => ['view' => 'blog'], '/blog' => ['slug' => 'blog'], '/fixture-photo' => ['slug' => 'fixture-photo']] as $label => $input) {
    $input['skin_manifest'] = $manifest;
    $on = snapsmack_public_runtime($pdo, $input, $owner + ['global_downloads_enabled' => '1']);
    br_test(($on['kind'] ?? '') === 'photo' && (int)($on['item']['id'] ?? 0) === 1
        && ($on['item']['download_link'] ?? null) === $download, "$label prepares the external download for the photograph");
    $off = snapsmack_public_runtime($pdo, $input, $owner + ['global_downloads_enabled' => '0']);
    br_test(($off['kind'] ?? '') === 'photo' && !isset($off['item']['download_link']),
        "$label omits the download when the site setting is off");
}

echo "\n";
echo "  {$pass} passed, {$fail} failed\n";
if ($fail > 0) {
    echo "Blog route reaches the feed: FAIL ({$fail}).\n";
    exit(1);
}
echo "Blog route reaches the feed: PASS ({$pass} assertions).\n";

// ===== SNAPSMACK EOF =====
