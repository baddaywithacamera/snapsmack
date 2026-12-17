<?php
declare(strict_types=1);
/**
 * Two admin boxes drew as the browser's own grey box: one named no type, one
 * was a search box, and the shared rule listed neither (PM room 18256).
 *
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 */
$root = dirname(__DIR__);
$fails = 0;
$check = static function (string $what, bool $ok) use (&$fails): void {
    if (!$ok) $fails++;
    echo ($ok ? 'PASS ' : 'FAIL ') . $what . "\n";
};
// The selectors of the rule that styles an ordinary text box.
$rule = static function (string $css): string {
    $css = (string)preg_replace('~/\*.*?\*/~s', '', $css);
    return preg_match('~(?:^|\})\s*(input\[type="text"\],\s*input\[type="number"\][^{}]*)\{~', $css, $m) ? $m[1] : '';
};

$themes = [];
foreach (glob($root . '/assets/adminthemes/*/*.css') ?: [] as $file) {
    $selectors = $rule((string)file_get_contents($file));
    if ($selectors !== '') $themes[basename($file)] = $selectors;
}
$check(count($themes) . ' colour themes colour a text box themselves', count($themes) >= 18);
$sheets = $themes + ['the shared layout' => $rule((string)file_get_contents($root . '/assets/css/admin-theme-geometry-master.css'))];
foreach ($sheets as $name => $selectors) {
    $check("{$name} styles a search box and a box with no type",
        str_contains($selectors, 'input[type="search"]') && str_contains($selectors, 'input:not([type])'));
}

// Every kind of entry box an admin page uses is in the shared rule.
$kinds = [];
foreach (glob($root . '/smack-*.php') ?: [] as $file) {
    preg_match_all('~<input\b[^>]*?\btype="([a-z-]+)"~', (string)file_get_contents($file), $found);
    foreach ($found[1] as $kind) $kinds[$kind] = true;
}
$drawn = array_diff(array_keys($kinds), ['hidden', 'checkbox', 'radio', 'submit', 'button', 'file', 'range', 'color', 'image', 'reset']);
$missing = array_filter($drawn, static fn($k) => !str_contains($sheets['the shared layout'], "input[type=\"{$k}\"]"));
$check('no other kind is left out: ' . implode(', ', $missing), count($drawn) > 5 && $missing === []);

if ($fails) { echo "FAILED ({$fails})\n"; exit(1); }
echo "Every kind of admin entry box has the admin's own look\n";
// ===== SNAPSMACK EOF =====
