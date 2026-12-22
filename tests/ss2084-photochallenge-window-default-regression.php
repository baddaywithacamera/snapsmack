<?php
declare(strict_types=1);
// SNAPSMACK_EOF_HEADER
// Last non-empty line must be the PHP SNAPSMACK EOF marker.
//
// SS-2084: the Photo Challenge admin page chose its QUALIFYING WINDOW with a
// check that fell back to 'weekly' but kept the RAW setting as the value. On a
// site that had never saved the form, the setting is missing, so the page
// raised "Undefined array key photochallenge_window_mode" and selected nothing.
// The last working form (0.7.510D) read the value through the same fallback.
//
// This runs the page's own line, taken from smack-photochallenge.php, with any
// PHP warning turned into a failure.

$root = dirname(__DIR__);
$src = (string)file_get_contents($root . '/smack-photochallenge.php');
$passed = 0; $failed = 0;
$check = function (string $label, bool $ok, string $got = '') use (&$passed, &$failed): void {
    echo ($ok ? '  ok    ' : '  FAIL  ') . $label . ($ok || $got === '' ? '' : "  (got: {$got})") . "\n";
    $ok ? $passed++ : $failed++;
};

$found = preg_match('/\$pc_wm\s*=\s*in_array\(.*?;/s', $src, $m) === 1;
$check('the page still chooses its window with one $pc_wm line', $found);
$line = $found ? $m[0] : '$pc_wm = null;';

$run = static function (array $settings) use ($line): array {
    $warning = '';
    set_error_handler(static function (int $no, string $msg) use (&$warning): bool { $warning = $msg; return true; });
    try {
        $pc_wm = null;
        eval($line);
    } finally {
        restore_error_handler();
    }
    return [$pc_wm, $warning];
};

[$value, $warning] = $run([]);
$check('a site that never saved the form: no PHP warning', $warning === '', $warning);
$check('a site that never saved the form: Weekly is selected', $value === 'weekly', var_export($value, true));

foreach (['weekly', 'daily', 'open', 'extended'] as $mode) {
    [$value, $warning] = $run(['photochallenge_window_mode' => $mode]);
    $check("a saved '{$mode}' window is still shown as {$mode}", $value === $mode && $warning === '', var_export($value, true) . ' ' . $warning);
}

[$value, $warning] = $run(['photochallenge_window_mode' => 'bogus']);
$check('an unknown saved value falls back to Weekly', $value === 'weekly' && $warning === '', var_export($value, true));

echo "\nss2084-photochallenge-window-default-regression: {$passed} passed, {$failed} failed\n";
exit($failed ? 1 : 0);
// ===== SNAPSMACK EOF =====
