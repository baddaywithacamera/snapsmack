<?php
declare(strict_types=1);

// SNAPSMACK_EOF_HEADER
// Last non-empty line must be: // ===== SNAPSMACK EOF =====

/**
 * TILEZ single posts must not print a standalone cover above the essay grid.
 *
 * Owner commit d3e94099 (0.7.746D) took the standalone figure out of TILEZ,
 * and TILEZ ran without one through 1013D. 761e83f2 (SS-1760) put the shared
 * 'post-cover' back as the first child of the article, a sibling of the
 * .post-inner grid, so TILEZ's legacy .featured-media rule centred it at up to
 * 900px across the page: on baddaywithacamera.ca/spiraling-out-of-control it
 * rendered x510-1410 at 1920 against an essay column of x370-1116, duplicating
 * a photograph already authored in the essay (Codex, room 12066-12068).
 *
 * This renders the real TILEZ layout for a post with a featured photograph and
 * "show at top" ticked, and asserts no figure sits outside .post-inner, while
 * the authored essay still renders. NOT CHECKED here: geometry (Codex).
 */

define('SNAPSMACK_SKIN_RENDER', true);
$root = dirname(__DIR__);
if (!defined('BASE_URL')) define('BASE_URL', '/');
require_once $root . '/core/trusted-html.php';
require_once $root . '/core/skin-render-helpers.php';
require_once $root . '/core/skin-view-contract.php';
require_once $root . '/core/skin-presentation.php';

$fail = 0;
$check = static function (string $what, bool $ok) use (&$fail): void {
    echo ($ok ? 'PASS ' : 'FAIL ') . $what . "\n";
    if (!$ok) $fail++;
};

$post = ['title' => 'Spiraling', 'slug' => 'spiraling', 'created_at' => '2026-10-01 10:00:00',
    'featured_image_id' => 7, 'featured_image_path' => 'img/lead.jpg', 'cover_url' => '/img/lead.jpg',
    'show_featured_image' => 1, 'cover_aspect' => '3/2', 'cover_pos_x' => 50, 'cover_pos_y' => 50, 'cover_zoom' => 100];
$view = snapsmack_build_skin_view(
    ['kind' => 'single', 'post' => $post, 'navigation' => [],
     'rendered_content' => SnapTrustedHtml::__snapsmackCmsOnly('<p>Essay text.</p><img class="authored" src="/img/lead.jpg" alt="">')],
    ['site_name' => 'Fixture', 'language' => 'en', 'direction' => 'ltr', 'skin_style_url' => '/skin.css',
     'skin_presentation' => snapsmack_skin_presentation([], 'tilez')]);
ob_start();
$ok = snapsmack_render_strict_skin_template($root . '/skins/tilez', 'layout.php', $view);
$html = (string)ob_get_clean();
$doc = new DOMDocument();
libxml_use_internal_errors(true);
$doc->loadHTML('<?xml encoding="utf-8"?>' . $html);
libxml_clear_errors();
$x = new DOMXPath($doc);

$article = "//article[contains(concat(' ', normalize-space(@class), ' '), ' smacktalk-post ')]";
$check('the TILEZ single post renders', $ok && $x->query($article)->length === 1);
$check('no figure is a direct child of the article (no standalone cover beside the grid)',
    $x->query($article . '/figure')->length === 0);
$check('no .featured-media appears anywhere outside .post-inner',
    $x->query("//*[contains(concat(' ', normalize-space(@class), ' '), ' featured-media ')][not(ancestor::*[contains(concat(' ', normalize-space(@class), ' '), ' post-inner ')])]")->length === 0);
$check('the article opens straight into .post-inner, as before 761e83f2',
    ($x->query($article . '/*[1]')->item(0)?->getAttribute('class') ?? '') === 'post-inner');
$check('the authored essay image still renders inside the essay',
    $x->query("//*[contains(concat(' ', normalize-space(@class), ' '), ' post-content ')]//img[@class='authored']")->length === 1);

echo "\n";
if ($fail) { echo "FAILED ({$fail})\n"; exit(1); }
echo "ALL PASS\n";

// ===== SNAPSMACK EOF =====
