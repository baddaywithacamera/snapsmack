<?php
declare(strict_types=1);

/**
 * STANLEY 0.7.17 regression: Other Side left-aligned full-width thumbs,
 * reference-parity bare dates, bigger themed crossover boxes, centered input,
 * "Enter password to activate portal" hint, and doubled transition values.
 *
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 */

$root = dirname(__DIR__);
$fail = 0;
$ok = static function (bool $cond, string $msg) use (&$fail): void {
    echo ($cond ? 'PASS ' : 'FAIL ') . $msg . "\n";
    if (!$cond) { $fail++; }
};

$manifest = json_decode((string)file_get_contents($root . '/skins/stanley/manifest.json'), true);
// 0.7.18 (93170f2d3, b0e795985) deliberately made the crossover stronger, so
// what this test protects is the 0.7.17 doubling as a FLOOR, not exact values.
$ok(version_compare((string)($manifest['version'] ?? '0'), '0.7.17', '>='), 'manifest version is 0.7.17 or later');

$layout = (string)file_get_contents($root . '/skins/stanley/layout.php');
$ok(str_contains($layout, 'data-crossover-hint="Enter password to activate portal"'),
    'layout.php sets Enter password to activate portal hint attribute');
$tearMs = preg_match('/data-crossover-tear-ms="(\d+)"/', $layout, $tm) ? (int)$tm[1] : 0;
$snapMs = preg_match('/data-crossover-snap-ms="(\d+)"/', $layout, $sm) ? (int)$sm[1] : 0;
$ok($tearMs >= 240 && $snapMs >= 600,
    "layout.php keeps tear >= 240ms and snap >= 600ms (the 0.7.17 doubling); now {$tearMs}/{$snapMs}");
$ok(!str_contains($layout, '>Posted <?php') && !str_contains($layout, '>Updated <?php')
    && str_contains($layout, "!== (\$post['published_date_label']"),
    'layout.php keeps bare reference dates and avoids duplicating equal dates');

$style = (string)file_get_contents($root . '/skins/stanley/style.css');
$ok(str_contains($style, 'body.stanley .ss-crossover-input') && str_contains($style, 'text-align: center;')
    && str_contains($style, 'body.stanley .ss-crossover-hint'),
    'style.css centers crossover input and styles hint on classic side');
preg_match_all('/contrast\(([0-9.]+)\)/', $style, $contrasts);
$strongest = $contrasts[1] ? max(array_map('floatval', $contrasts[1])) : 0.0;
$ok(str_contains($style, 'body.stanley') && $strongest >= 1.52,
    "style.css keeps the manual tear at least as strong as the 0.7.17 doubling (contrast >= 1.52); strongest now {$strongest}");

$other = (string)file_get_contents($root . '/skins/stanley/other-side.css');
$ok(str_contains($other, 'body.stanley.stanley-other-side-active .stanley-post-summary .summary-thumb img')
    && str_contains($other, 'width: 100%;')
    && str_contains($other, 'margin: 0;'),
    'other-side.css matches reference 2024 .post-thumbnail img width: 100% and left alignment');
$ok(str_contains($other, 'body.stanley.stanley-other-side-active .ss-crossover-hint')
    && str_contains($other, 'width: min(560px'),
    'other-side.css enlarges 2024 crossover box and styles centered hint');

$js = (string)file_get_contents($root . '/assets/js/ss-engine-crossover.js');
$ok(str_contains($js, 'page.dataset.crossoverHint') && str_contains($js, 'page.dataset.crossoverTearMs'),
    'ss-engine-crossover.js reads skin-scoped hint and doubled transition durations');

if ($fail > 0) { exit(1); }
echo "ALL PASS\n";
// ===== SNAPSMACK EOF =====
