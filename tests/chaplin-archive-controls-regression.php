<?php
/**
 * Regression — CHAPLIN honours the owner's ARCHIVE APPEARANCE controls.
 *
 * Sean, 2026-11-10: "I don't have good control over how thumbs are laid out."
 * He was right, and it was not a missing feature. Core already computed his
 * COLUMNS and THUMBNAIL SIZE and printed them onto the grid as classes
 * (archive-cols-N, archive-thumbs-STEP, from snapsmack_archive_grid_metrics in
 * core/skin-view-model.php). CHAPLIN's stylesheet then drew the grid from
 * --grid-cols and --thumb-width, which were fixed at the top of the file. The
 * classes arrived on every page and nothing read them, so moving either slider
 * changed the markup and not one pixel of the page.
 *
 * PM ruling (2026-11-10, option B narrowed): the global ARCHIVE APPEARANCE
 * page is the owner's rail and skins honour it rather than growing private
 * copies of the same controls. NEW HORIZON is the cautionary case — it
 * declares its own archive_layout, which core/skin-settings.php skips as
 * global-only, so that dropdown has never done anything.
 *
 * THE RESPONSIVE TRAP, which is why these rules are classes and not an inline
 * style on the element: a custom property written onto the grid element beats
 * the :root value inside a media query at EVERY width. An owner who picked
 * eight columns would get eight on a tablet and the grid would never collapse.
 * The breakpoints therefore cap --grid-cols with matching-specificity rules.
 * Counts above the safe width collapse, while an owner's smaller one- or
 * two-column choice remains smaller instead of being enlarged by the cap.
 *
 * Static assertions over the stylesheet and the component — no DB, no site.
 *
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 */

$root  = dirname(__DIR__);
$fails = 0;

function cac(string $label, bool $ok): void {
    global $fails;
    echo ($ok ? 'PASS ' : 'FAIL ') . $label . "\n";
    if (!$ok) $fails++;
}

$css       = (string) @file_get_contents($root . '/skins/chaplin/style.css');
$component = (string) @file_get_contents($root . '/core/intertitle-page-component.php');
$metrics   = (string) @file_get_contents($root . '/core/skin-view-model.php');

cac('chaplin style.css is readable',            $css       !== '');
cac('chaplin page component is readable',       $component !== '');
cac('core skin-view-model.php is readable',     $metrics   !== '');

if ($css === '' || $component === '' || $metrics === '') {
    fwrite(STDERR, "\nCHAPLIN archive controls: source files missing — cannot check.\n");
    exit(1);
}

// ── Core still sends what the skin now reads ────────────────────────────────
// If core ever stops printing these classes, these rules go quiet and the
// controls die again without anything failing. Assert the producer too.
cac(
    'the component still prints the COLUMNS class',
    (bool) preg_match('/archive-cols-/', $component)
);
cac(
    'the component still prints the THUMBNAIL SIZE class',
    (bool) preg_match('/archive-thumbs-/', $component)
);

// ── COLUMNS reaches the grid ────────────────────────────────────────────────
$cols_missing = [];
for ($n = 1; $n <= 12; $n++) {
    if (!preg_match('/\.chap-archive-grid\.archive-cols-' . $n . '\s*\{[^}]*--grid-cols:\s*' . $n . '\s*;/', $css)) {
        $cols_missing[] = $n;
    }
}
cac(
    'every column count 1-12 sets --grid-cols' . ($cols_missing ? ' (missing: ' . implode(',', $cols_missing) . ')' : ''),
    $cols_missing === []
);

// ── CHAPLIN 0.2.39: the grid fills its box; size is hidden, not dead ────────
// Sean (PM 16564): the tiles span the box the T/M/C controls dock to, COLUMNS
// decides the count, and THUMBNAIL SIZE -- which can no longer change anything
// -- is hidden rather than left as a dead control.
$manifestJson = json_decode((string) @file_get_contents($root . '/skins/chaplin/manifest.json'), true);
// EXECUTED, not read: 0.2.39 checked the raw JSON and passed while the
// manifest loader dropped the key, so nothing was ever hidden. Load it the
// way Archive Appearance does and ask the same helper it asks.
if (!defined('SNAPSMACK_SKIN_RENDER')) define('SNAPSMACK_SKIN_RENDER', true);
require_once $root . '/core/skin-manifest.php';
$loaded = snapsmack_load_manifest($root . '/skins/chaplin/manifest.json');
cac('the loaded manifest hides THUMBNAIL SIZE on CHAPLIN', manifest_hides($loaded, 'thumb_size'));
// THUMBNAIL FRAME is RESTORED on CHAPLIN (PM 16609), so it must stay visible.
cac('the loaded manifest does NOT hide THUMBNAIL FRAME on CHAPLIN', !manifest_hides($loaded, 'archive_thumb_frame'));
$admin = (string) @file_get_contents($root . '/smack-appearance-archive.php');
cac('Archive Appearance asks manifest_hides() for both', str_contains($admin, "manifest_hides(\$manifest, \$hide)") && str_contains($admin, "['thumb_size', 'archive_thumb_frame']"));
cac('the loaded spacing sliders keep "readout": "none"',
    ($loaded['options']['archive_gap']['readout'] ?? '') === 'none' && ($loaded['options']['masonry_gap']['readout'] ?? '') === 'none');
// The owner's saved masonry frame must be able to win (PM 16604): CHAPLIN's
// default overlay shadow is not !important.
cac('the masonry overlay default does not override a saved frame (no !important on its shadow)',
    (bool) preg_match('/\.justified-item::after\s*\{[^}]*box-shadow:\s*inset 0 0 0 var\(--masonry-border-width, 3px\) var\(--masonry-border-color, #666666\);/s', $css));
cac(
    'the thumbnail grid fills the row from --grid-cols',
    (bool) preg_match('/\.chap-archive-grid\[class\*="archive-thumbs-"\]\s*\{[^}]*grid-template-columns:\s*repeat\(\s*var\(--grid-cols,\s*4\),\s*minmax\(0,\s*1fr\)\)/s', $css)
);
cac('no CHAPLIN rule still reads the hidden size (--thumb-width)', strpos($css, 'var(--thumb-width') === false);

// ── NEVER TOUCHING (Sean, PM 16573: "No overlapping.") ───────────────────────
// The ring is drawn outside each tile; the border sits inside it, so the ring
// distance does not grow with the border width. Two rings meet at twice the
// ring distance; the smallest gap the owner can pick must be larger.
$ring = preg_match('/\.chap-thumb\s*\{[^}]*box-shadow:[^;]*0 0 0 (\d+)px var\(--masonry-border-color/s', $css, $rm) ? (int) $rm[1] : 0;
$opts = is_array($manifestJson['options'] ?? null) ? $manifestJson['options'] : [];
$gapMin = (int) ($opts['archive_gap']['min'] ?? 0);
cac('the frame ring distance was found (' . $ring . 'px)', $ring > 0);
cac("the thumbnail gap minimum ({$gapMin}) keeps two rings apart (> 2 x {$ring})", $ring > 0 && $gapMin > 2 * $ring);
cac(
    'the stylesheet repeats that minimum for a stored value below it',
    (bool) preg_match('/gap:\s*max\(' . $gapMin . 'px,\s*var\(--ss-gap,\s*24px\)\)/', $css)
);
$mGapMin = (int) ($opts['masonry_gap']['min'] ?? 0);
cac("the masonry gap minimum ({$mGapMin}) is above 0: its frames are inside each image", $mGapMin >= 1);
cac(
    'the masonry rows repeat that minimum',
    (bool) preg_match('/gap:\s*max\(' . $mGapMin . 'px,\s*var\(--ss-gap/', $css)
);
cac(
    'masonry draws its frame per image (the item is the overlay\'s positioned parent)',
    (bool) preg_match('/#justified-grid \.justified-row \.justified-item\s*\{[^}]*position:\s*relative/s', $css)
);

// ── Responsive rules cap dense grids without enlarging sparse ones ──────────
// This is the part most likely to be broken by a later "tidy-up". Without the
// doubled class a high owner count would hold at every width; without the
// smaller-count exceptions, one and two columns would be enlarged at 1024px.
foreach ([1024 => [3, [1, 2]], 768 => [2, [1]]] as $width => [$cap, $preserved]) {
    $block = '';
    if (preg_match('/@media \(max-width:\s*' . $width . 'px\)\s*\{(.*?)\n\}/s', $css, $m)) {
        $block = $m[1];
    }
    cac(
        "the {$width}px breakpoint caps dense grids at {$cap} columns",
        (bool) preg_match('/\.chap-archive-grid\.chap-archive-grid\s*\{\s*--grid-cols:\s*' . $cap . '\s*;/', $block)
    );
    foreach ($preserved as $cols) {
        cac(
            "the {$width}px breakpoint preserves an owner's {$cols}-column choice",
            (bool) preg_match('/\.chap-archive-grid\.archive-cols-' . $cols . '\s*\{\s*--grid-cols:\s*' . $cols . '\s*;/', $block)
        );
    }
}

// The override must come AFTER the per-column rules, or specificity ties the
// wrong way round and the collapse loses.
$first_cols_rule = strpos($css, '.chap-archive-grid.archive-cols-1');
$first_override  = strpos($css, '.chap-archive-grid.chap-archive-grid');
cac(
    'the responsive override is declared after the column rules',
    $first_cols_rule !== false && $first_override !== false && $first_override > $first_cols_rule
);

// ── The grid still consumes the variables ───────────────────────────────────
// (0.2.39: the bounded --thumb-width track is gone; the row-filling rule is
// asserted above.)

// ── No private copy of a control core already owns ──────────────────────────
// NEW HORIZON's dead archive_layout dropdown is what this prevents.
$manifest = (string) @file_get_contents($root . '/skins/chaplin/manifest.json');
foreach (['archive_layout', 'archive_thumb_style', 'thumb_size', 'justified_row_height'] as $owned) {
    cac(
        "chaplin does not declare its own {$owned} (core owns it)",
        !preg_match('/"' . $owned . '"\s*:/', $manifest)
    );
}

if ($fails) {
    fwrite(STDERR, "\n{$fails} FAILURE(S): the owner's archive controls do not reach the CHAPLIN grid, "
        . "or the responsive collapse has been broken by them.\n");
    exit(1);
}
echo "CHAPLIN archive controls reach the grid: PASS\n";
exit(0);

// ===== SNAPSMACK EOF =====
