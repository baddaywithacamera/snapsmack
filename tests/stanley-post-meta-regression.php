<?php
declare(strict_types=1);
// SNAPSMACK_EOF_HEADER
// Last non-empty line must be the PHP SNAPSMACK EOF marker.

/**
 * STANLEY: "Posted in <category> in <album> | N Comments" under each post.
 *
 * Sean's ruling (PM 13719), from the original Kubrick: the post metadata line,
 * centred under the excerpt or post. Category and album link to their
 * archives, the count links to the post's comments, and any part a post does
 * not have is left out.
 *
 * Runs the real snapsmack_smacktalk_post_meta() against real tables (sqlite),
 * the real post-meta component, and the real STANLEY layout for a feed page
 * and a single post through the strict-skin renderer and view contract.
 */

$root = dirname(__DIR__);
define('SNAPSMACK_SKIN_RENDER', true);
if (!defined('BASE_URL')) define('BASE_URL', '/');
require_once $root . '/core/trusted-html.php';
require_once $root . '/core/skin-render-helpers.php';
require_once $root . '/core/skin-view-contract.php';
require_once $root . '/core/skin-presentation.php';
require_once $root . '/core/skin-manifest.php';
require_once $root . '/core/public-repository.php';
require_once $root . '/core/smacktalk-public-controller.php';

$fails = [];
$checks = 0;
$check = static function (string $what, bool $ok, string $saw = '') use (&$fails, &$checks): void {
    $checks++;
    echo ($ok ? '  ok    ' : '  FAIL  ') . $what . ($ok || $saw === '' ? '' : "   [saw: {$saw}]") . "\n";
    if (!$ok) $fails[] = $what;
};

echo "STANLEY: the post metadata line\n\n";

$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec('CREATE TABLE snap_posts (id INTEGER PRIMARY KEY, allow_comments INTEGER)');
$pdo->exec('CREATE TABLE snap_categories (id INTEGER PRIMARY KEY, cat_name TEXT)');
$pdo->exec('CREATE TABLE snap_albums (id INTEGER PRIMARY KEY, album_name TEXT)');
$pdo->exec('CREATE TABLE snap_post_cat_map (post_id INTEGER, cat_id INTEGER)');
$pdo->exec('CREATE TABLE snap_post_album_map (post_id INTEGER, album_id INTEGER)');
$pdo->exec('CREATE TABLE snap_comments (id INTEGER PRIMARY KEY, post_id INTEGER, img_id INTEGER, is_approved INTEGER, is_spam INTEGER)');
$pdo->exec("INSERT INTO snap_posts VALUES (1,1),(2,1),(3,0),(4,1)");
$pdo->exec("INSERT INTO snap_categories VALUES (10,'Rants'),(11,'Found')");
$pdo->exec("INSERT INTO snap_albums VALUES (20,'Halifax')");
$pdo->exec("INSERT INTO snap_post_cat_map VALUES (1,10),(1,11),(3,10)");
$pdo->exec("INSERT INTO snap_post_album_map VALUES (1,20),(2,20)");
// Post 1: three approved, one spam, one waiting. Post 2: one. Post 4: none.
$pdo->exec("INSERT INTO snap_comments (post_id,img_id,is_approved,is_spam) VALUES
    (1,NULL,1,0),(1,NULL,1,0),(1,NULL,1,0),(1,NULL,1,1),(1,NULL,0,0),(2,NULL,1,0),(3,NULL,1,0)");

$posts = [['id' => 1, 'url' => '/p/one'], ['id' => 2, 'url' => '/p/two'], ['id' => 3, 'url' => '/p/three'], ['id' => 4, 'url' => '/p/four']];
$meta = snapsmack_smacktalk_post_meta($pdo, $posts);
$line = static fn(int $id): string => trim(html_entity_decode(strip_tags(
    (string)snap_render_component('post-meta', ['meta' => $meta[$id] ?? []])), ENT_QUOTES | ENT_HTML5, 'UTF-8'));

$check('two categories and an album, three approved comments (spam and waiting not counted)',
    $line(1) === 'Posted in Found, Rants in Halifax | 3 Comments', $line(1));
$check('no category: the album alone, and "1 Comment" in the singular', $line(2) === 'Posted in Halifax | 1 Comment', $line(2));
$check('comments switched off on the post: no comment part', $line(3) === 'Posted in Rants', $line(3));
$check('nothing filed and no comments yet: "No Comments" only', $line(4) === 'No Comments', $line(4));

$html1 = (string)snap_render_component('post-meta', ['meta' => $meta[1]]);
$check('categories and albums link to their archives, the count to the post\'s comments',
    str_contains($html1, 'href="' . snap_route_url_raw('archive', ['category' => 10]) . '"')
    && str_contains($html1, 'href="' . snap_route_url_raw('archive', ['album' => 20]) . '"')
    && str_contains($html1, 'href="/p/one#comments"'));
$check('with nothing to say, nothing is printed',
    (string)snap_render_component('post-meta', ['meta' => ['comments_enabled' => false]]) === ''
    && snapsmack_smacktalk_post_meta($pdo, []) === []);

// The real STANLEY layout, through the strict renderer and view contract.
$render = static function (array $response) use ($root): DOMXPath {
    $view = snapsmack_build_skin_view($response + ['navigation' => []],
        ['site_name' => 'Fixture', 'language' => 'en', 'direction' => 'ltr', 'skin_style_url' => '/skin.css',
         'skin_presentation' => snapsmack_skin_presentation([], 'stanley'), 'footer' => ['slots' => []]]);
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
$feed = $render(['kind' => 'feed', 'posts' => [
    ['id' => 1, 'title' => 'One', 'url' => '/p/one', 'excerpt' => 'First.', 'meta' => $meta[1]],
    ['id' => 4, 'title' => 'Four', 'url' => '/p/four', 'excerpt' => 'Fourth.', 'meta' => $meta[4]],
]]);
$items = $feed->query("//article[contains(@class,'stanley-post-summary')]");
$check('the feed prints the line under each post',
    $items->length === 2
    && trim((string)$feed->query("p[contains(@class,'post-meta')]", $items->item(0))->item(0)?->textContent) === 'Posted in Found, Rants in Halifax | 3 Comments'
    && trim((string)$feed->query("p[contains(@class,'post-meta')]", $items->item(1))->item(0)?->textContent) === 'No Comments');
$check('and the line comes after the excerpt',
    $feed->query("//article[1]//div[contains(@class,'summary-excerpt')]/following::p[contains(@class,'post-meta')]")->length >= 1);

$single = $render(['kind' => 'single', 'post' => ['id' => 1, 'title' => 'One'], 'rendered_content' => '<p>Body.</p>',
    'post_meta' => $meta[1], 'community' => SnapTrustedHtml::__snapsmackCmsOnly(
        '<div class="ss-community" data-target-type="post" data-post-id="1">'
        . '<details id="comments" class="ss-post-comments"><summary><span class="ss-comment-count">'
        . $meta[1]['comment_count'] . '</span> Comments</summary></details></div>'
    )]);
$check('a single post prints the line after its text, through the view contract',
    trim((string)$single->query("//article//p[contains(@class,'post-meta')]")->item(0)?->textContent) === 'Posted in Found, Rants in Halifax | 3 Comments'
    && $single->query("//div[contains(@class,'post-content')]/following::p[contains(@class,'post-meta')]")->length === 1);
$check('and the comments sit under id="comments", so "3 Comments" lands on them',
    $single->query("//details[@id='comments' and @class='ss-post-comments']")->length === 1
    && $single->query("//p[contains(@class,'post-meta')]/a[@href='/p/one#comments']")->length === 1);

echo "\n";
if ($fails) {
    fwrite(STDERR, 'STANLEY post meta FAILED -- ' . count($fails) . " check(s):\n  - " . implode("\n  - ", $fails) . "\n");
    exit(1);
}
echo "STANLEY post meta: PASS ({$checks} checks).\n";
// ===== SNAPSMACK EOF =====
