<?php
// SS-1117: a photograph with no stored dimensions (the schema default is 0)
// must get its layout path's declared fallback shape, never 1x1. The old
// max(1, (int)(img_width ?? N)) made 0 into one pixel, so every such photo
// rendered square, and the written fallback was unreachable.

declare(strict_types=1);
require_once __DIR__ . '/../core/public-controller.php';

$failures = [];
$check = static function (bool $ok, string $what) use (&$failures): void {
    if (!$ok) $failures[] = $what;
};

foreach ([
    'zero'      => ['img_width' => 0, 'img_height' => 0],
    'missing'   => [],
    'negative'  => ['img_width' => -5, 'img_height' => -5],
    'half'      => ['img_width' => 1200, 'img_height' => 0],
    'string 0'  => ['img_width' => '0', 'img_height' => '0'],
] as $label => $item) {
    $check(snapsmack_presentation_dimensions($item, 3, 2) === [3, 2], "$label dimensions must fall back to 3x2");
}
$check(snapsmack_presentation_dimensions(['img_width' => 1200, 'img_height' => 800], 3, 2) === [1200, 800],
    'real dimensions must pass through unchanged');
$check(snapsmack_presentation_dimensions(['img_width' => '900', 'img_height' => '1350'], 400, 400) === [900, 1350],
    'numeric-string dimensions from PDO must pass through unchanged');

// Executed through the justified-row path the way production calls it.
$rows = snapsmack_justified_rows([
    ['img_width' => 0, 'img_height' => 0],
    ['img_width' => 1500, 'img_height' => 1000],
], [], 1);
$items = $rows['rows'][0]['items'] ?? [];
$check(count($items) === 2, 'justified rows must keep both photographs');
$check(abs(($items[0]['presentation_aspect'] ?? 0) - 1.0) < 1e-9, 'unknown photo takes the declared 400/400 fallback');
$check(abs(($items[1]['presentation_aspect'] ?? 0) - 1.5) < 1e-9, 'known photo keeps its 3:2 aspect');

// One rule in one place: no layout path may read raw dimensions with max(1, ...).
$src = (string)file_get_contents(__DIR__ . '/../core/public-controller.php');
$check(!preg_match('/max\(1,\s*\(int\)\(\$item\[\'img_(width|height)\'\]/', $src),
    'core/public-controller.php still reads img_width/img_height through max(1, ...)');
$check(substr_count($src, 'snapsmack_presentation_dimensions($item') === 3,
    'the grid, justified and glide paths must all use snapsmack_presentation_dimensions');

if ($failures) {
    fwrite(STDERR, implode(PHP_EOL, $failures) . PHP_EOL);
    exit(1);
}
echo "presentation-dimensions-unknown-regression: OK\n";
// ===== SNAPSMACK EOF =====
