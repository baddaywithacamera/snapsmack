<?php
declare(strict_types=1);

/**
 * The Other Side swaps EVERY category, album and site-name label it prints.
 *
 * Sean, 9 Dec 2026 (PM 15584): "The Other Side is not using the clean
 * alternate category and album labels. word shit is all over." The crossover
 * engine swaps only elements carrying data-ref, and these printed none (or an
 * empty one): the STANLEY 2024 feed-card categories (core never supplied the
 * ref the layout prints), the single-post category badge, the post-meta
 * "Posted in" links, the previous/next titles and the footer's site name.
 * The sidebar lists already carried refs (1015D); this gives the same refs,
 * from the same snapsmack_alternate_ref(), to the rest.
 *
 * Entered the way production enters: snapsmack_smacktalk_post_meta() builds
 * the meta, snapsmack_crossover_annotate_response() annotates it (index.php
 * calls exactly this), snapsmack_prepare_public_footer() builds the footer,
 * and the real STANLEY layout renders through the strict renderer. Then the
 * same with a manifest that does not declare crossover: no refs anywhere.
 *
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 */

$root = dirname(__DIR__);
define('SNAPSMACK_SKIN_RENDER', true);
if (!defined('BASE_URL')) define('BASE_URL', '/');
require_once $root . '/core/trusted-html.php';
require_once $root . '/core/skin-render-helpers.php';
require_once $root . '/core/skin-view-contract.php';
require_once $root . '/core/skin-presentation.php';
require_once $root . '/core/skin-manifest.php';
require_once $root . '/core/skin-view-model.php';
require_once $root . '/core/public-repository.php';
require_once $root . '/core/smacktalk-public-controller.php';
require_once $root . '/core/alternates.php';

$fails = [];
$checks = 0;
$check = static function (string $what, bool $ok, string $saw = '') use (&$fails, &$checks): void {
    $checks++;
    echo ($ok ? '  ok    ' : '  FAIL  ') . $what . ($ok || $saw === '' ? '' : "   [saw: {$saw}]") . "\n";
    if (!$ok) $fails[] = $what;
};

echo "Crossover: clean category, album and site-name labels\n\n";

$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec('CREATE TABLE snap_posts (id INTEGER PRIMARY KEY, allow_comments INTEGER)');
$pdo->exec('CREATE TABLE snap_categories (id INTEGER PRIMARY KEY, cat_name TEXT)');
$pdo->exec('CREATE TABLE snap_albums (id INTEGER PRIMARY KEY, album_name TEXT)');
$pdo->exec('CREATE TABLE snap_post_cat_map (post_id INTEGER, cat_id INTEGER)');
$pdo->exec('CREATE TABLE snap_post_album_map (post_id INTEGER, album_id INTEGER)');
$pdo->exec('CREATE TABLE snap_comments (id INTEGER PRIMARY KEY, post_id INTEGER, img_id INTEGER, is_approved INTEGER, is_spam INTEGER)');
$pdo->exec("INSERT INTO snap_posts VALUES (5,1),(6,1),(7,1)");
$pdo->exec("INSERT INTO snap_categories VALUES (3,'holy rough'),(4,'what the heck')");
$pdo->exec("INSERT INTO snap_albums VALUES (2,'around town rough')");
$pdo->exec("INSERT INTO snap_post_cat_map VALUES (6,3),(6,4)");
$pdo->exec("INSERT INTO snap_post_album_map VALUES (6,2)");
$meta = snapsmack_smacktalk_post_meta($pdo, [['id' => 6, 'url' => '/p/six']]);

$stanley = json_decode((string)file_get_contents($root . '/skins/stanley/manifest.json'), true);
$check('premise: STANLEY declares crossover', snapsmack_crossover_enabled($stanley));
$plain = $stanley;
$plain['crossover'] = false;

$render = static function (array $manifest, string $kind) use ($root, $meta): array {
    $response = $kind === 'feed'
        ? ['kind' => 'feed', 'posts' => [['id' => 6, 'title' => 'Six', 'url' => '/p/six', 'excerpt' => 'x', 'meta' => $meta[6]]]]
        : ['kind' => 'single', 'post' => ['id' => 6, 'title' => 'Six'], 'rendered_content' => '<p>Body.</p>',
           'post_meta' => $meta[6],
           'previous' => ['id' => 5, 'title' => 'Five', 'url' => '/p/five'],
           'next' => ['id' => 7, 'title' => 'Seven', 'url' => '/p/seven']];
    $response = snapsmack_crossover_annotate_response($manifest, $response + ['navigation' => []]);
    $footer = snapsmack_prepare_public_footer(['site_name' => 'Rough Site', 'footer_slot_copyright' => 'on'], $manifest);
    $view = snapsmack_build_skin_view($response,
        ['site_name' => 'Rough Site', 'language' => 'en', 'direction' => 'ltr', 'skin_style_url' => '/skin.css',
         'skin_presentation' => snapsmack_skin_presentation([], 'stanley'), 'footer' => $footer]);
    ob_start();
    $ok = snapsmack_render_strict_skin_template($root . '/skins/stanley', 'layout.php', $view);
    $html = (string)ob_get_clean();
    if (!$ok) throw new RuntimeException('stanley did not render');
    $doc = new DOMDocument();
    libxml_use_internal_errors(true);
    $doc->loadHTML('<?xml encoding="utf-8"?>' . $html);
    libxml_clear_errors();
    return [new DOMXPath($doc), $html];
};
$refsOf = static function (DOMXPath $x, string $query): string {
    $out = [];
    foreach ($x->query($query) as $el) $out[] = trim($el->textContent) . '=' . $el->getAttribute('data-ref');
    return implode(', ', $out);
};

[$feed] = $render($stanley, 'feed');
$got = $refsOf($feed, "//div[contains(@class,'stanley-2024-feed-categories')]/a");
$check('feed card categories carry their name refs', $got === 'holy rough=c3.n, what the heck=c4.n', $got);
$got = $refsOf($feed, "//article//p[contains(@class,'post-meta')]/a[@data-ref]");
$check('feed post-meta links carry category and album refs', $got === 'holy rough=c3.n, what the heck=c4.n, around town rough=a2.n', $got);

[$single, $singleHtml] = $render($stanley, 'single');
$got = $refsOf($single, "//span[contains(@class,'stanley-2024-category-badge')]");
$check('single-post category badge carries its ref', $got === 'holy rough=c3.n', $got);
$got = $refsOf($single, "//p[contains(@class,'post-meta')]/a[@data-ref]");
$check('single post-meta links carry refs', $got === 'holy rough=c3.n, what the heck=c4.n, around town rough=a2.n', $got);
$got = $refsOf($single, "//span[contains(@class,'stanley-2024-nav-title')]");
$check('previous / next titles carry their post-title refs', $got === 'Five=p5.t, Seven=p7.t', $got);
$got = $refsOf($single, "//footer//*[@data-ref='s0.t']");
$check('footer site name carries the site-title ref, in the copyright link and the credit line',
    $got === 'Rough Site=s0.t, Rough Site=s0.t', $got);

[$feedPlain] = $render($plain, 'feed');
[$singlePlain, $plainHtml] = $render($plain, 'single');
$check('without crossover: no category, album, title or site ref is printed anywhere',
    !preg_match('/data-ref="(c|a|p|s)[0-9]+\.[a-z]"/', $plainHtml)
    && $feedPlain->query("//*[@data-ref and string-length(@data-ref) > 0]")->length === 0, '');
$check('and the labels themselves are unchanged with crossover on',
    $refsOf($single, "//span[contains(@class,'stanley-2024-category-badge')]") === 'holy rough=c3.n'
    && trim((string)$singlePlain->query("//span[contains(@class,'stanley-2024-category-badge')]")->item(0)?->textContent) === 'holy rough');

echo "\n";
if ($fails) {
    fwrite(STDERR, 'Crossover clean labels FAILED -- ' . count($fails) . " check(s):\n  - " . implode("\n  - ", $fails) . "\n");
    exit(1);
}
echo "Crossover clean labels: PASS ({$checks} checks).\n";
// ===== SNAPSMACK EOF =====
