<?php
declare(strict_types=1);

// SNAPSMACK_EOF_HEADER
// Last non-empty line must be: // ===== SNAPSMACK EOF =====

/**
 * "ALSO SHOW THIS IMAGE AT THE TOP OF THE POST" reaches the post view.
 *
 * Room 11735: on a live ALFRED post the box was ticked and the image did not
 * appear. Two faults, and this test holds the core one:
 *
 *   - Until 300fbff7 (28 Sep) ALFRED, STANLEY and WRITING WITH IMPACT each read
 *     show_featured_image in their own layout. The strict-skin conversion
 *     dropped the check and 0cc521d0 took the column out of the public post
 *     lookup (deliberately: an un-synced site must not fatal), so the saved
 *     value never reached any skin again. Core now reads it with its own
 *     tolerant query and hands it to the view as post.show_featured_image.
 *   - 91b96c3a ("Replace ALFRED copyrighted background", 13 Nov) also deleted
 *     ALFRED's cover block outright. That is a skin layout and is not held
 *     here.
 *
 * Driven through the real snapsmack_smacktalk_single() on SQLite, the way the
 * public route enters it, with NOW() supplied so the repository's own
 * visibility clause runs unchanged.
 */

$root = dirname(__DIR__);
if (!defined('BASE_URL')) define('BASE_URL', '/');
if (!defined('SNAPSMACK_VERSION_SHORT')) define('SNAPSMACK_VERSION_SHORT', '0.7');
require_once $root . '/core/smacktalk-public-controller.php';
require_once $root . '/core/skin-render-helpers.php';

$fail = 0;
function sfi_test(bool $ok, string $message): void {
    global $fail;
    echo ($ok ? 'PASS ' : 'FAIL ') . $message . "\n";
    if (!$ok) $fail++;
}

$make = static function (bool $withColumn): PDO {
    $pdo = class_exists('Pdo\Sqlite') ? \Pdo\Sqlite::connect('sqlite::memory:') : new PDO('sqlite::memory:');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $now = static fn() => date('Y-m-d H:i:s');
    if ($pdo instanceof \Pdo\Sqlite) { $pdo->createFunction('NOW', $now, 0); }
    else { $pdo->sqliteCreateFunction('NOW', $now, 0); }
    $cols = 'id INTEGER PRIMARY KEY, title TEXT, slug TEXT, post_type TEXT, status TEXT, created_at TEXT,
             allow_comments INTEGER, content TEXT, colophon TEXT, user_id INTEGER,
             signature_image_id INTEGER, featured_image_id INTEGER';
    if ($withColumn) $cols .= ', show_featured_image INTEGER NOT NULL DEFAULT 1';
    $pdo->exec("CREATE TABLE snap_posts ($cols)");
    $pdo->exec("CREATE TABLE snap_images (id INTEGER PRIMARY KEY, img_file TEXT, img_status TEXT, img_date TEXT)");
    // Read unguarded on the single path, so the fixture must have it.
    $pdo->exec("CREATE TABLE snap_comments (id INTEGER PRIMARY KEY, img_id INTEGER, post_id INTEGER,
                comment_author TEXT, comment_url TEXT, comment_text TEXT, comment_date TEXT,
                ap_source TEXT, ap_actor_url TEXT, is_approved INTEGER, is_spam INTEGER)");
    $pdo->exec("INSERT INTO snap_images (id, img_file, img_status, img_date) VALUES (5, 'img_uploads/snow.jpg', 'published', '2024-03-20 09:00:00')");
    return $pdo;
};
$add = static function (PDO $pdo, int $id, string $slug, ?int $show): void {
    $cols = 'id, title, slug, post_type, status, created_at, allow_comments, content, featured_image_id';
    $vals = "?, 'T', ?, 'longform', 'published', '2024-03-20 10:00:00', 0, '<p>Body.</p>', 5";
    $args = [$id, $slug];
    if ($show !== null) { $cols .= ', show_featured_image'; $vals .= ', ?'; $args[] = $show; }
    $pdo->prepare("INSERT INTO snap_posts ($cols) VALUES ($vals)")->execute($args);
};

$pdo = $make(true);
$add($pdo, 1, 'shown', 1);
$add($pdo, 2, 'hidden', 0);
$add($pdo, 3, 'default', null);

$r = snapsmack_smacktalk_single($pdo, [], '/', 'shown', 0);
sfi_test(is_array($r) && ($r['post']['show_featured_image'] ?? null) === 1,
    'a post with the box TICKED reaches the view with show_featured_image = 1');
sfi_test(($r['post']['featured_image_path'] ?? '') !== '',
    'and its cover path is still provided');

$pdo->exec("CREATE TABLE snap_users (id INTEGER PRIMARY KEY, username TEXT, display_name TEXT)");
$pdo->exec("INSERT INTO snap_users VALUES (1,'private-login','Photo Writer'), (2,'another-login','')");
$pdo->exec("UPDATE snap_posts SET user_id=1 WHERE id=1");
$pdo->exec("UPDATE snap_posts SET user_id=2 WHERE id=2");
$siteIdentity = ['site_author' => 'Site Owner'];
$named = snapsmack_smacktalk_single($pdo, $siteIdentity, '/', 'shown', 0);
$unnamed = snapsmack_smacktalk_single($pdo, $siteIdentity, '/', 'hidden', 0);
sfi_test(($named['author'] ?? null) === 'Photo Writer', 'the assigned writer display name reaches the public story');
sfi_test(($unnamed['author'] ?? null) === 'Site Owner', 'an empty display name falls back to the public site author');
$anonymous = snapsmack_smacktalk_single($pdo, [], '/', 'hidden', 0);
sfi_test(($anonymous['author'] ?? null) === '', 'an empty display name without a site author never exposes the login');

$r = snapsmack_smacktalk_single($pdo, [], '/', 'hidden', 0);
sfi_test(is_array($r) && ($r['post']['show_featured_image'] ?? null) === 0,
    'THE FAULT: a post with the box UNTICKED reaches the view with show_featured_image = 0');
sfi_test(($r['post']['featured_image_path'] ?? '') !== '',
    'the cover path is kept for listings, cards and social previews even when it is not shown at the top');

$r = snapsmack_smacktalk_single($pdo, [], '/', 'default', 0);
sfi_test(is_array($r) && ($r['post']['show_featured_image'] ?? null) === 1,
    'a post saved before the box existed takes the column default, 1');

$legacy = $make(false);
$add($legacy, 1, 'old-site', null);
$r = snapsmack_smacktalk_single($legacy, [], '/', 'old-site', 0);
sfi_test(is_array($r), 'a site whose schema has no show_featured_image column still renders the post');
sfi_test(($r['post']['show_featured_image'] ?? null) === 1, 'and the image shows, as it did before the column existed');

$preview = ['id' => 2, 'title' => 'P', 'slug' => 'hidden', 'post_type' => 'longform', 'content' => '<p>x</p>',
            'created_at' => '2024-03-20 10:00:00', 'allow_comments' => 0, 'featured_image_id' => 5,
            'show_featured_image' => 0];
$r = snapsmack_smacktalk_single($pdo, [], '/', '', 2, $preview);
sfi_test(is_array($r) && ($r['post']['show_featured_image'] ?? null) === 0,
    'an editor preview carrying an unticked box shows it unticked');

// ---------------------------------------------------------------------------
// The framing and the 'post-cover' component: the v0.7.772D figure, moved.
// ---------------------------------------------------------------------------
$framed = $make(true);
$framed->exec("ALTER TABLE snap_posts ADD COLUMN cover_pos_x INTEGER NOT NULL DEFAULT 50");
$framed->exec("ALTER TABLE snap_posts ADD COLUMN cover_pos_y INTEGER NOT NULL DEFAULT 50");
$framed->exec("ALTER TABLE snap_posts ADD COLUMN cover_zoom INTEGER NOT NULL DEFAULT 100");
$add($framed, 1, 'framed', 1);
$framed->exec("UPDATE snap_posts SET cover_pos_x=30, cover_pos_y=70, cover_zoom=150 WHERE id=1");
$add($framed, 2, 'framed-off', 0);
$r = snapsmack_smacktalk_single($framed, [], '/', 'framed', 0, null, ['cover_aspect' => '4/3']);
$p = $r['post'] ?? [];
sfi_test(($p['cover_pos_x'] ?? null) === 30 && ($p['cover_pos_y'] ?? null) === 70 && ($p['cover_zoom'] ?? null) === 150,
    'the post\'s saved pan/zoom reaches the view (30, 70, 150)');
sfi_test(($p['cover_aspect'] ?? '') === '4/3', 'the active skin\'s manifest cover_aspect reaches the view');
sfi_test(($p['cover_url'] ?? '') === '/img_uploads/snow.jpg', 'an absolute cover URL reaches the view');
$fig = (string)snap_render_component('post-cover', ['post' => $p]);
sfi_test(str_contains($fig, '<figure class="featured-media" style="aspect-ratio:4/3;overflow:hidden;">'),
    'post-cover prints the v0.7.772D figure at the skin\'s aspect');
sfi_test(str_contains($fig, 'object-position:30% 70%;transform-origin:30% 70%;transform:scale(1.500);'),
    'with the saved framing, generated exactly as the old layouts generated it');
sfi_test(str_contains($fig, 'class="u-photo" src="/img_uploads/snow.jpg"'), 'and the cover photograph');
$wwi = (string)snap_render_component('post-cover', ['post' => $p, 'class' => 'wwi-image-frame']);
sfi_test(str_contains($wwi, 'class="featured-media wwi-image-frame"'), 'a skin\'s own frame class is kept (WRITING WITH IMPACT)');
$r = snapsmack_smacktalk_single($framed, [], '/', 'framed-off', 0, null, ['cover_aspect' => '4/3']);
sfi_test((string)snap_render_component('post-cover', ['post' => $r['post'] ?? []]) === '',
    'THE BOX UNTICKED: post-cover prints nothing');
$r = snapsmack_smacktalk_single($pdo, [], '/', 'shown', 0);
sfi_test(($r['post']['cover_pos_x'] ?? null) === 50 && ($r['post']['cover_zoom'] ?? null) === 100
      && ($r['post']['cover_aspect'] ?? '') === '1/1',
    'a site without the framing columns gets centred, unzoomed, 1:1 defaults');
sfi_test(str_contains((string)snap_render_component('post-cover', ['post' => ['show_featured_image' => 1,
        'cover_url' => '/a.jpg', 'cover_aspect' => 'native', 'cover_zoom' => 100]]), 'height:auto;'),
    'a native-shape skin gets the photograph\'s own shape, uncropped');
sfi_test(!str_contains((string)snap_render_component('post-cover', ['post' => ['show_featured_image' => 1,
        'cover_url' => '/a.jpg', 'cover_aspect' => '1/1;background:red', 'cover_zoom' => 999]]), 'background')
      && str_contains((string)snap_render_component('post-cover', ['post' => ['show_featured_image' => 1,
        'cover_url' => '/a.jpg', 'cover_aspect' => '1/1', 'cover_zoom' => 999]]), 'scale(3.000)'),
    'an aspect that is not a ratio is refused, and zoom is bounded');

// ---------------------------------------------------------------------------
// The Preview button's UNSAVED box and framing (Codex 11747). The toolbar now
// sends show_featured_image as an explicit 1 or 0; the preview builder lays it
// over the saved row. Its overlay lines are lifted out and run, because the
// preview returns finished HTML and no skin prints post-cover yet.
// ---------------------------------------------------------------------------
$acp = (string)file_get_contents($root . '/core/admin-content-preview.php');
$os = strpos($acp, "        if (isset(\$input['show_featured_image'])");
$oe = $os === false ? false : strpos($acp, "\n        }\n", $os);
sfi_test($os !== false && $oe !== false, 'the preview builder overlays the editor\'s cover box and framing');
if ($os !== false && $oe !== false) {
    $overlay = substr($acp, $os, $oe - $os + 10);
    $run = static function (array $input, array $post) use ($overlay): array { eval($overlay); return $post; };
    $saved = ['show_featured_image' => 1, 'cover_pos_x' => 50, 'cover_pos_y' => 50, 'cover_zoom' => 100];
    $o = $run(['show_featured_image' => '0'], $saved);
    sfi_test($o['show_featured_image'] === 0, 'THE PREVIEW CASE: an explicit 0 from the editor wins over the saved 1');
    $o = $run([], ['show_featured_image' => 0] + $saved);
    sfi_test($o['show_featured_image'] === 0, 'nothing sent leaves the saved value alone');
    $o = $run(['show_featured_image' => '1', 'cover_pos_x' => '30', 'cover_pos_y' => '70', 'cover_zoom' => '999'], ['show_featured_image' => 0] + $saved);
    sfi_test($o['show_featured_image'] === 1 && $o['cover_pos_x'] === 30 && $o['cover_pos_y'] === 70 && $o['cover_zoom'] === 300,
        'a tick and new framing are laid over the saved row, zoom bounded as the editor bounds it');
    $r = snapsmack_smacktalk_single($framed, [], '/', '', 1, $run(['show_featured_image' => '0'], ['id' => 1, 'title' => 'P',
        'content' => '<p>x</p>', 'created_at' => '2024-03-20 10:00:00', 'allow_comments' => 0, 'featured_image_id' => 5] + $saved));
    sfi_test((string)snap_render_component('post-cover', ['post' => $r['post'] ?? []]) === '',
        'and through the controller, an unticked preview prints no cover');
}

// ---------------------------------------------------------------------------
// post_cover_aspect: the POST page's cover shape, apart from the wall's
// (Codex 11748). TILEZ: native wall (d4e6b351), 3:2 post cover (67907ae4).
// ---------------------------------------------------------------------------
$r = snapsmack_smacktalk_single($framed, [], '/', 'framed', 0, null,
    ['cover_aspect' => 'native', 'post_cover_aspect' => '3/2']);
sfi_test(($r['post']['cover_aspect'] ?? '') === '3/2',
    'a skin declaring post_cover_aspect 3/2 with a native wall gets a 3:2 post cover');
sfi_test(str_contains((string)snap_render_component('post-cover', ['post' => $r['post'] ?? []]),
        'aspect-ratio:3/2;') && str_contains((string)snap_render_component('post-cover', ['post' => $r['post'] ?? []]),
        'object-position:30% 70%;'),
    'and the saved pan applies to it (the TILEZ pan failure Codex measured)');
$r = snapsmack_smacktalk_single($framed, [], '/', 'framed', 0, null, ['cover_aspect' => '4/3', 'post_cover_aspect' => '']);
sfi_test(($r['post']['cover_aspect'] ?? '') === '4/3', 'an empty post_cover_aspect falls back to cover_aspect');
require_once $root . '/core/skin-manifest.php';
$norm = snapsmack_normalize_skin_manifest(['schema_version' => 2, 'name' => 'X', 'version' => '1.0.0', 'cover_aspect' => 'native',
    'post_cover_aspect' => '3/2'], 'x');
sfi_test(($norm['post_cover_aspect'] ?? null) === '3/2', 'the manifest loader keeps post_cover_aspect');
$editor = (string)file_get_contents($root . '/smack-post-long.php');
sfi_test(str_contains($editor, "if (!empty(\$_m['post_cover_aspect'])) \$cover_aspect = (string)\$_m['post_cover_aspect'];"),
    'the editor\'s pan stage frames the post cover\'s shape, so the pan is set against what the post shows');

// The column stays OUT of the public lookup -- tests/public-repository-legacy-
// post-schema-regression.php forbids it there, for the un-synced-site reason.
$repo = (string)file_get_contents($root . '/core/public-repository.php');
sfi_test(!preg_match('/function postBySlug[\s\S]{0,400}show_featured_image/', $repo),
    'the public post lookup still does not name show_featured_image');

echo "\n";
if ($fail) { echo "FAILED ($fail)\n"; exit(1); }
echo "ALL PASS\n";

// NOT CHECKED here: the skin layouts. ALFRED's cover block (deleted in
// 91b96c3a) and the !empty(post.show_featured_image) condition in ALFRED,
// STANLEY, WRITING WITH IMPACT and TELEGRAM are skin layout work.

// ===== SNAPSMACK EOF =====
