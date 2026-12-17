<?php
declare(strict_types=1);
/**
 * SS-2023. SLICKR's album heading reuses the cover card's classes, whose text
 * is white because it sits on a photograph. On the page it was white on white.
 *
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 */
$root = dirname(__DIR__);
$css = preg_replace('~/\*.*?\*/~s', '', (string)file_get_contents($root . '/skins/slickr/style.css'));
$layout = (string)file_get_contents($root . '/skins/slickr/layout.php');
$fails = 0;
$check = static function (string $what, bool $ok) use (&$fails): void {
    if (!$ok) $fails++;
    echo ($ok ? 'PASS ' : 'FAIL ') . $what . "\n";
};

foreach (['sl-album-title', 'sl-album-count'] as $class) {
    $check("the heading still uses the shared class {$class}",
        preg_match('/<header class="sl-album-head">.*?class="' . $class . '".*?<\/header>/s', $layout) === 1);
    $check("the card's {$class} stays white over a photograph",
        preg_match('/(?:^|\})\s*\.' . $class . '\s*\{[^}]*color:\s*(?:#fff|rgba\(255)/', $css) === 1);
    $check("in the heading, {$class} takes the page's colour and no shadow",
        preg_match('/\.sl-album-head \.' . $class . '\b[^{}]*\{[^}]*color:\s*inherit;[^}]*text-shadow:\s*none/', $css) === 1);
}

if ($fails) { echo "FAILED ({$fails})\n"; exit(1); }
echo "SS-2023: SLICKR's album heading is readable\n";
// ===== SNAPSMACK EOF =====
