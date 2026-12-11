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
// What the manual tear and snap DO, read from the rules that apply them, not
// from anywhere in the file (Muse 16284): the declarations of
// body.stanley...stanley-reality-{tear,snap} #stanley-page, plus any
// @keyframes those declarations animate. 0.7.17 set them statically; 0.7.18
// animates them. The 0.7.17 doubling is held as a floor on all four qualities
// the old pin held: contrast, desaturation, tear shift and snap shift.
$stanleyEffect = static function (string $css, string $phase): string {
    $text = '';
    $sel = '/body\.stanley\.stanley-reality-manual\.stanley-reality-' . $phase . '\s+#stanley-page\s*\{([^}]*)\}/';
    preg_match_all($sel, $css, $rules);
    foreach ($rules[1] as $body) {
        $text .= $body . "\n";
        if (preg_match_all('/animation(?:-name)?\s*:\s*([A-Za-z0-9_-]+)/', $body, $anims)) {
            foreach ($anims[1] as $name) {
                if (preg_match('/@keyframes\s+' . preg_quote($name, '/') . '\s*\{((?:[^{}]*\{[^}]*\})*[^{}]*)\}/', $css, $kf)) {
                    $text .= $kf[1] . "\n";
                }
            }
        }
    }
    return $text;
};
$numbers = static function (string $pattern, string $text): array {
    preg_match_all($pattern, $text, $m);
    return array_map(static fn($v) => abs((float)$v), $m[1]);
};
$tear = $stanleyEffect($style, 'tear');
$snap = $stanleyEffect($style, 'snap');
$tearContrast = max([0.0, ...$numbers('/contrast\(([0-9.]+)\)/', $tear)]);
$tearSaturate = $numbers('/saturate\(([0-9.]+)\)/', $tear);
$tearSaturateMin = $tearSaturate ? min($tearSaturate) : 1.0;
$tearShift = max([0.0, ...$numbers('/translate(?:X)?\(\s*(-?[0-9.]+)px/', $tear)]);
$snapShift = max([0.0, ...$numbers('/translate(?:X)?\(\s*(-?[0-9.]+)px/', $snap)]);
$ok($tear !== '' && $tearContrast >= 1.52,
    "the manual tear raises contrast at least to the 0.7.17 doubling (>= 1.52); now {$tearContrast}");
$ok($tear !== '' && $tearSaturateMin <= 0.16,
    "the manual tear drains colour at least as far as 0.7.17 (saturate <= .16); now {$tearSaturateMin}");
$ok($tear !== '' && $tearShift >= 20,
    "the manual tear shifts the page at least 20px sideways, as 0.7.17 did; now {$tearShift}px");
$ok($snap !== '' && $snapShift >= 12,
    "the snap rebounds the page at least 12px, as 0.7.17 did; now {$snapShift}px");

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
