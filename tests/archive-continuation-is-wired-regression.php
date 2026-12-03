<?php
declare(strict_types=1);

// SNAPSMACK_EOF_HEADER
// Last non-empty line must be: // ===== SNAPSMACK EOF =====

/**
 * SS-1228. Every archive is endless scroll; five skins stopped at page one.
 *
 * Before the strict-skin conversion archive.php (563989fd^) loaded every
 * photograph in one query, so these skins never needed a continuation engine
 * and never declared one. The strict runtime serves one page and prepares
 * next_url, and 52 CARD PICKUP, FULL MONTY, GALLERIA, HIP TO BE SQUARE and
 * SHOW N TELL printed no sentinel and loaded no engine: Codex measured 12
 * tiles before and after scrolling on archive and hashtag (room 12012).
 *
 * The repair wires what NEW HORIZON's passing archive already uses: the
 * shared 'feed-pager' sentinel and ss-engine-tag-infinite.js, which fetches
 * next_url and moves the tiles matching item_selector into grid_selector, in
 * the skin's own markup. This renders each real archive and hashtag page and
 * checks the engine would find what it needs. NOT CHECKED here: scrolling in
 * a browser (Codex's pass).
 */

define('SNAPSMACK_SKIN_RENDER', true);
$root = dirname(__DIR__);
if (!defined('BASE_URL')) define('BASE_URL', '/');
require_once $root . '/core/trusted-html.php';
require_once $root . '/core/skin-render-helpers.php';
require_once $root . '/core/skin-view-contract.php';
require_once $root . '/core/skin-presentation.php';
require_once $root . '/core/skin-manifest.php';

$fail = 0;
$check = static function (string $what, bool $ok) use (&$fail): void {
    echo ($ok ? 'PASS ' : 'FAIL ') . $what . "\n";
    if (!$ok) $fail++;
};

$items = [];
for ($i = 0; $i < 12; $i++) {
    $items[] = ['img_title' => "Photo {$i}", 'img_slug' => "photo-{$i}", 'url' => "/photo-{$i}",
        'img_thumb_square' => '/t.jpg', 'img_thumb_aspect' => '/a.jpg', 'img_file' => '/p.jpg',
        'img_width' => 1200, 'img_height' => 800];
}

$render = static function (string $skin, string $kind, string $nextUrl, array $settings = []) use ($root, $items): DOMXPath {
    $response = ['kind' => $kind, 'items' => $items, 'navigation' => [], 'page' => 1, 'total_pages' => $nextUrl === '' ? 1 : 3,
        'next_page' => $nextUrl === '' ? 0 : 2, 'next_url' => $nextUrl, 'slug' => 'fixturetag', 'photo_count' => 36];
    $view = snapsmack_build_skin_view($response,
        ['site_name' => 'Fixture', 'language' => 'en', 'direction' => 'ltr', 'skin_style_url' => '/skin.css',
         'skin_presentation' => snapsmack_skin_presentation($settings, $skin)]);
    ob_start();
    $ok = snapsmack_render_strict_skin_template($root . '/skins/' . $skin, 'layout.php', $view);
    $html = (string)ob_get_clean();
    if (!$ok) throw new RuntimeException("{$skin} {$kind} did not render");
    $doc = new DOMDocument();
    libxml_use_internal_errors(true);
    $doc->loadHTML('<?xml encoding="utf-8"?>' . $html);
    libxml_clear_errors();
    return new DOMXPath($doc);
};

/** Enough of CSS selectors for the ones this test passes: ".a", ".a > .b", ".a > a". */
$css = static function (string $sel): string {
    $parts = array_map('trim', explode('>', $sel));
    $xp = '';
    foreach ($parts as $n => $p) {
        $step = str_starts_with($p, '.')
            ? "*[contains(concat(' ', normalize-space(@class), ' '), ' " . substr($p, 1) . " ')]"
            : $p;
        $xp .= ($n === 0 ? '//' : '/') . $step;
    }
    return $xp;
};

$skins = ['52-card-pickup' => 'pickup', 'full-monty' => 'fm', 'galleria' => 'htbs',
          'hip-to-be-square' => 'htbs', 'show-n-tell' => 'snt'];

foreach ($skins as $skin => $prefix) {
    $manifest = snapsmack_load_manifest($root . '/skins/' . $skin . '/manifest.json');
    $check("{$skin}: the manifest loads the continuation engine (smack-tag-infinite)",
        in_array('smack-tag-infinite', $manifest['require_scripts'] ?? [], true));

    foreach (['archive' => '/archive?page=2', 'hashtag' => '/?page=2&tag=fixturetag'] as $kind => $next) {
        $x = $render($skin, $kind, $next);
        $s = $x->query("//*[@id='{$prefix}-sentinel']")->item(0);
        $check("{$skin} {$kind}: a #{$prefix}-sentinel is printed", $s instanceof DOMElement);
        if (!$s instanceof DOMElement) continue;
        $check("{$skin} {$kind}: it carries what the engine selects on (data-base and data-feed)",
            $s->hasAttribute('data-base') && $s->hasAttribute('data-feed'));
        $check("{$skin} {$kind}: it points at the prepared next page",
            $s->getAttribute('data-next-url') === $next);
        $grid = $s->getAttribute('data-grid-selector');
        $item = $s->getAttribute('data-item-selector');
        $check("{$skin} {$kind}: its grid selector finds exactly one grid ({$grid})",
            $grid !== '' && $x->query($css($grid))->length === 1);
        $check("{$skin} {$kind}: its item selector finds the 12 tiles on the page ({$item})",
            $item !== '' && $x->query($css($item))->length === 12);
        $check("{$skin} {$kind}: the sentinel is the only element the engine could bind to",
            $x->query("//*[substring(@id, string-length(@id) - 8) = '-sentinel'][@data-base]")->length === 1);
    }
    $last = $render($skin, 'archive', '');
    $check("{$skin}: the last page prints no sentinel, so scrolling stops",
        $last->query("//*[@id='{$prefix}-sentinel']")->length === 0);
}

// --- SLICKR: the owner's "Cropped Grid" choice (PM 12047) ---------------------
// SLICKR's manifest offers Default Archive Layout: Justified Masonry or
// Cropped Grid, and the layout drew the wall whatever was picked. 563989fd^
// archive-layout.php drew #browse-grid.sl-archive-grid of a.sl-archive-item >
// .sl-thumb[aspect-ratio] > img + .sl-archive-title; the 'archive-thumb'
// component with prefix sl prints that markup, and the shared pager continues it.
$slManifest = snapsmack_load_manifest($root . '/skins/slickr/manifest.json');
$check('slickr: the manifest loads the continuation engine (smack-tag-infinite)',
    in_array('smack-tag-infinite', $slManifest['require_scripts'] ?? [], true));
foreach (['archive' => '/archive?page=2', 'hashtag' => '/?page=2&tag=fixturetag'] as $kind => $next) {
    $x = $render('slickr', $kind, $next, ['archive_layout' => 'cropped']);
    $tiles = $x->query("//*[@id='browse-grid'][contains(concat(' ', normalize-space(@class), ' '), ' sl-archive-grid ')]/a[contains(concat(' ', normalize-space(@class), ' '), ' sl-archive-item ')]");
    $check("slickr cropped {$kind}: 12 a.sl-archive-item inside #browse-grid.sl-archive-grid", $tiles->length === 12);
    $first = $tiles->item(0);
    $thumb = $first ? $x->query(".//div[contains(concat(' ', normalize-space(@class), ' '), ' sl-thumb ')]", $first)->item(0) : null;
    $check("slickr cropped {$kind}: each tile has its .sl-thumb with the clamped ratio (3:2 -> 1.5)",
        $thumb instanceof DOMElement && str_contains($thumb->getAttribute('style'), 'aspect-ratio:1.5'));
    $check("slickr cropped {$kind}: each tile has its .sl-archive-title",
        $first !== null && $x->query(".//div[contains(concat(' ', normalize-space(@class), ' '), ' sl-archive-title ')]", $first)->length === 1);
    $check("slickr cropped {$kind}: no justified wall is drawn as well",
        $x->query("//*[@id='justified-grid']")->length === 0);
    $s = $x->query("//*[@id='sl-sentinel']")->item(0);
    $check("slickr cropped {$kind}: #sl-sentinel continues it from next_url",
        $s instanceof DOMElement && $s->hasAttribute('data-base') && $s->getAttribute('data-next-url') === $next
        && $s->getAttribute('data-grid-selector') === '#browse-grid'
        && $s->getAttribute('data-item-selector') === '#browse-grid > .sl-archive-item');
}
$wall = $render('slickr', 'archive', '/archive?page=2');
$check('slickr default (justified): the wall is drawn exactly as before',
    $wall->query("//*[@id='justified-grid'][contains(@class, 'ss-scroll-wall')]")->length === 1
    && $wall->query("//*[contains(concat(' ', normalize-space(@class), ' '), ' scroll-wall-sentinel ')]")->length === 1);
$check('slickr default (justified): no cropped grid and no second sentinel',
    $wall->query("//*[@id='browse-grid']")->length === 0 && $wall->query("//*[@id='sl-sentinel']")->length === 0);

echo "\n";
if ($fail) { echo "FAILED ({$fail})\n"; exit(1); }
echo "ALL PASS\n";

// ===== SNAPSMACK EOF =====
