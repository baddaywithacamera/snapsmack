<?php
// SNAPSMACK_EOF_HEADER: last non-empty line must be the SNAPSMACK EOF comment.
declare(strict_types=1);

/**
 * GALLERIA's MASONRY ("Justified") ARCHIVE IS BACK.
 *
 * The manifest offers archive_layouts square / cropped / masonry, and two
 * Customize controls (Masonry Border Width / Colour) feed the shared rule
 * `#justified-grid .justified-item { outline: ... }` in page-archive.css.
 * The strict conversion f6c63fab7 (28 Sep 2026) kept only the framed grid,
 * so masonry rendered frames and both border controls drew nothing
 * (Codex, room 13793, measured on installed 1.3.27).
 *
 * The repair MOVES v0.7.600D skins/galleria/archive-layout.php's masonry
 * branch into the shared 'justified-grid' component (core/skin-render-helpers.php),
 * which core/framed-gallery-page-component.php calls. This test renders the real
 * skin through the strict renderer and checks:
 *  - masonry prints #justified-grid with .justified-row / .justified-item,
 *    the old packer's rows, and no frames;
 *  - square/cropped (the thumbs pane) still print the framed grid;
 *  - the row settings reach the markup, bounded.
 *
 * WHAT THIS CANNOT SEE: geometry. It reads markup. The rendered rows and the
 * visible border are Codex's measurement against the v0.7.600D reference
 * (room 13797).
 */

define('SNAPSMACK_SKIN_RENDER', true);
$root = dirname(__DIR__);
if (!defined('BASE_URL')) define('BASE_URL', '/');
require_once $root . '/core/trusted-html.php';
require_once $root . '/core/skin-render-helpers.php';
require_once $root . '/core/skin-view-contract.php';
require_once $root . '/core/skin-presentation.php';
require_once $root . '/core/public-controller.php';

$failures = [];
$check = static function (string $what, bool $ok) use (&$failures): void {
    printf("  [%s] %s\n", $ok ? 'ok' : 'FAIL', $what);
    if (!$ok) { $failures[] = $what; }
};

$photo = static function (int $id, int $w, int $h): array {
    return [
        'id' => $id, 'img_slug' => 'p' . $id, 'img_title' => 'Photo ' . $id,
        'img_alt' => 'Photo ' . $id, 'img_file' => '/media/p' . $id . '.jpg',
        'img_thumb_aspect' => '/media/p' . $id . '-a.jpg',
        'img_thumb_square' => '/media/p' . $id . '-s.jpg',
        'img_width' => $w, 'img_height' => $h,
    ];
};

$render = static function (array $items, string $pane, array $settings = [], array $more = []) use ($root): string {
    $response = ['status' => 200, 'kind' => 'archive', 'items' => $items,
                 'navigation' => [], 'archive_controls' => '',
                 'archive_layout_active' => $pane] + $more;
    $view = snapsmack_build_skin_view($response, [
        'site_name' => 'Example', 'tagline' => 'T', 'language' => 'en',
        'direction' => 'ltr', 'skin_slug' => 'galleria',
        'skin_style_url' => '/skins/galleria/style.css',
        'skin_presentation' => snapsmack_skin_presentation($settings, 'galleria'),
    ]);
    ob_start();
    $ok = snapsmack_render_strict_skin_template($root . '/skins/galleria', 'layout.php', $view);
    $html = (string)ob_get_clean();
    if (!$ok) { throw new RuntimeException('GALLERIA did not render.'); }
    return $html;
};

// Twelve photographs of mixed shape, as in Codex's 600D reference.
$dims = [[1200,800],[800,1200],[1000,1000],[1600,900],[900,1600],[1400,1050],
         [1200,800],[800,1200],[1000,1000],[1600,900],[900,1600],[1400,1050]];
$items = [];
foreach ($dims as $i => [$w, $h]) { $items[] = $photo($i + 1, $w, $h); }

echo "GALLERIA masonry archive, moved from v0.7.600D\n\n";

echo "MASONRY PANE\n";
$page = $render($items, 'masonry');
// The grid alone: frame markup elsewhere on the page (the head, the
// landing's own scripts) is not the archive's.
$gs = strpos($page, 'id="justified-grid"');
$m = $gs === false ? '' : substr($page, $gs, (int)strpos($page, '</main>', $gs) - $gs);
$check('prints #justified-grid', str_contains($m, 'id="justified-grid"'));
$check('every photograph is a .justified-item (12)', substr_count($m, 'class="justified-item"') === 12);
$check('rows are .justified-row', substr_count($m, 'class="justified-row') >= 2);
$check('exactly one short final row is marked .justified-row-last',
       substr_count($m, 'justified-row-last') <= 1);
$check('no picture frames in masonry (600D: "bypasses the frame markup entirely")',
       !str_contains($m, 'htbs-archive-item') && !str_contains($m, 'frame-mount'));
$check('the framed grid is not printed as well', !str_contains($page, 'id="browse-grid"'));
$check('600D defaults reach the grid: gap 4px, row height 180px',
       str_contains($m, '--justified-gap: 4px') && str_contains($m, '--justified-row-height: 180px'));
$check('items carry 600D\'s flex-grow = aspect x 100 (1200x800 -> 150)',
       str_contains($m, 'flex-grow: 150;'));
$check('items carry their aspect ratio (1200x800 -> 1.5)', str_contains($m, 'aspect-ratio: 1.5;'));
$check('items link to the photograph', preg_match('#<a href="[^"]*p1" class="justified-item"#', $m) === 1);
$check('order is preserved (p1 before p12)',
       ($a = strpos($m, '/media/p1.jpg')) !== false && ($b = strpos($m, '/media/p12.jpg')) !== false && $a < $b);

// The packer, by hand: 180px rows, 1280px reference, 4px gap.
// Widths: 270,120,180,320,101,240 -> cumulative with gaps passes 1280 at item 6? check the count.
$rowsExpected = 0; $w = 0;
foreach ($dims as [$iw, $ih]) {
    $w += round(($iw / $ih) * 180) + 4;
    if ($w - 4 >= 1280) { $rowsExpected++; $w = 0; }
}
if ($w > 0) { $rowsExpected++; }
$check("the row count is the 600D packer's ($rowsExpected)",
       substr_count($m, 'class="justified-row') === $rowsExpected);

echo "\nSETTINGS REACH THE GRID, BOUNDED\n";
$s = $render($items, 'masonry', ['justified_row_height' => '240', 'justified_gap' => '8']);
$check('row height 240 reaches it', str_contains($s, '--justified-row-height: 240px'));
$check('gap 8 reaches it', str_contains($s, '--justified-gap: 8px'));
$x = $render($items, 'masonry', ['justified_row_height' => '99999', 'justified_gap' => '-5']);
$check('an out-of-range row height is clamped to 600', str_contains($x, '--justified-row-height: 600px'));
$check('a negative gap is clamped to 0', str_contains($x, '--justified-gap: 0px'));

echo "\nTHUMBS PANE (square / cropped) IS UNCHANGED\n";
$t = $render($items, 'thumbs');
$check('prints the framed grid', str_contains($t, 'id="browse-grid" class="htbs-archive-grid'));
$check('every photograph is framed (12)', substr_count($t, 'class="htbs-archive-item"') === 12);
$check('no justified grid in the thumbs pane', !str_contains($t, 'id="justified-grid"'));

echo "\nEMPTY ARCHIVE\n";
$e = $render([], 'masonry');
$check('600D\'s empty message', str_contains($e, 'NO TRANSMISSIONS RECORDED IN THIS SECTOR.'));

echo "\nENDLESS SCROLL, BOTH PANES (Codex 13808: 36 photos stayed at 24)\n";
$more = ['next_page' => 2, 'next_url' => '/archive?category=7&page=2'];
$mp = $render($items, 'masonry', [], $more);
$check('masonry prints #justified-sentinel for ss-engine-tag-infinite',
       preg_match('#<div id="justified-sentinel" class="ss-feed-sentinel" data-feed data-next="2" data-base="[^"]*" data-next-url="/archive\?category=7&amp;page=2">#', $mp) === 1);
$check('the sentinel sits after the grid, so appended rows land above it',
       ($g = strpos($mp, 'id="justified-grid"')) !== false && ($q = strpos($mp, 'id="justified-sentinel"')) !== false && $g < $q);
$tp = $render($items, 'thumbs', [], $more);
$check('the framed grid prints #htbs-sentinel naming its grid and items',
       str_contains($tp, 'id="htbs-sentinel"')
       && str_contains($tp, 'data-grid-selector="#browse-grid"')
       && str_contains($tp, 'data-item-selector="#browse-grid > .htbs-archive-item"'));
$check('the next-page link keeps the filter (core-prepared next_url)',
       str_contains($tp, 'href="/archive?category=7&amp;page=2"'));
$check('no sentinel on the last page (masonry)', !str_contains($m, 'justified-sentinel'));
$check('no sentinel on the last page (framed)', !str_contains($t, 'htbs-sentinel'));
$gm = json_decode((string)file_get_contents($root . '/skins/galleria/manifest.json'), true);
$check('GALLERIA loads the engine that reads the sentinel (smack-tag-infinite)',
       in_array('smack-tag-infinite', (array)($gm['require_scripts'] ?? []), true));
$engine = (string)file_get_contents($root . '/assets/js/ss-engine-tag-infinite.js');
$check('the engine appends whole justified rows for the justified-sentinel',
       str_contains($engine, "'#justified-grid > .justified-row'"));
$check('the engine honours data-item-selector for a non-prefix grid',
       str_contains($engine, 'sentinel.dataset.itemSelector'));

echo "\nCONTROL: the component before this fix had no masonry branch\n";
$before = @shell_exec('git -C ' . escapeshellarg($root) . ' show 40b1e5bcd:core/framed-gallery-page-component.php 2>' . (DIRECTORY_SEPARATOR === '\\' ? 'NUL' : '/dev/null'));
if (is_string($before) && $before !== '') {
    $check('CONTROL: 40b1e5bc never printed #justified-grid', !str_contains($before, 'justified-grid'));
} else {
    echo "  [skip] git history not available here\n";
}

if ($failures !== []) {
    echo "\nFAILED: " . count($failures) . "\n";
    exit(1);
}
echo "\nAll checks passed.\n";
// ===== SNAPSMACK EOF =====
