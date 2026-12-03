<?php
declare(strict_types=1);

// SNAPSMACK_EOF_HEADER
// Last non-empty line must be: // ===== SNAPSMACK EOF =====

/**
 * SS-1768. 52 CARD PICKUP's single-photo page drew a 3840px photograph at its
 * natural size, past its article, at 1920/1440/1024 (Codex fleet sweep, room
 * 12069). style.css still bounds it through .pickup-single .post-image and
 * .pickup-single .image-wrap, the classes the pre-strict layout (f6c63fab^)
 * printed; the strict layout stopped printing them. Codex restored the two
 * classes on the existing elements in a 1014D fixture and the image rendered
 * at 932px inside its article at all three widths (12071).
 *
 * This renders the real single-photo page and asserts the article carries
 * pickup-single, the photo wrapper carries image-wrap, the post image sits
 * inside it, and the stylesheet still has the rules those classes feed.
 * NOT CHECKED here: geometry (Codex).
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

$item = ['id' => 3, 'img_title' => 'Wide', 'img_slug' => 'wide', 'img_file' => '/img/wide.jpg',
    'img_thumb_aspect' => '/img/a_wide.jpg', 'img_width' => 3840, 'img_height' => 2880, 'img_date' => '2026-12-01 10:00:00'];
$view = snapsmack_build_skin_view(['kind' => 'photo', 'item' => $item, 'navigation' => []],
    ['site_name' => 'Fixture', 'language' => 'en', 'direction' => 'ltr', 'skin_style_url' => '/skin.css',
     'skin_presentation' => snapsmack_skin_presentation([], '52-card-pickup')]);
ob_start();
$ok = snapsmack_render_strict_skin_template($root . '/skins/52-card-pickup', 'layout.php', $view);
$html = (string)ob_get_clean();
$doc = new DOMDocument();
libxml_use_internal_errors(true);
$doc->loadHTML('<?xml encoding="utf-8"?>' . $html);
libxml_clear_errors();
$x = new DOMXPath($doc);
$c = static fn(string $k): string => "contains(concat(' ', normalize-space(@class), ' '), ' {$k} ')";

$check('the single-photo page renders its #photobox article', $ok && $x->query("//article[@id='photobox']")->length === 1);
$check('the article carries pickup-single, the class style.css bounds the page with',
    $x->query("//article[@id='photobox'][{$c('pickup-single')}]")->length === 1);
$check('the photo wrapper carries image-wrap inside it',
    $x->query("//article[@id='photobox']//*[{$c('pickup-photo-wrap')}][{$c('image-wrap')}]")->length === 1);
$check('the photograph is inside that wrapper',
    $x->query("//*[{$c('image-wrap')}]//img")->length >= 1);
$css = (string)file_get_contents($root . '/skins/52-card-pickup/style.css');
$check('style.css still bounds .pickup-single .post-image and .pickup-single .image-wrap',
    str_contains($css, '.pickup-single .post-image') && str_contains($css, '.pickup-single .image-wrap'));

echo "\n";
if ($fail) { echo "FAILED ({$fail})\n"; exit(1); }
echo "ALL PASS\n";

// ===== SNAPSMACK EOF =====
