<?php
declare(strict_types=1);
/**
 * Styles moved out of admin pages into admin-quota.css are written ".main .name". Three
 * of them belonged to pop-ups that sit after .main has closed, so they matched nothing
 * and the pop-ups would have lost their layout (Muse, room 18436). Every class whose rule
 * needs .main must only be used inside it.
 *
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 */
$root = dirname(__DIR__);
$css = (string)preg_replace('~/\*.*?\*/~s', '', (string)file_get_contents($root . '/assets/css/admin-quota.css'));
preg_match_all('~\.main\s+\.([a-z0-9_-]+)\s*\{~i', $css, $scoped);
// A class that also has a rule of its own does not depend on .main.
preg_match_all('~(?:^|[},])\s*\.([a-z0-9_-]+)\s*[{,]~i', $css, $free);
$needs = array_diff(array_unique($scoped[1]), $free[1]);
$blank = static fn(array $m): string => str_repeat(' ', strlen($m[0]));
$lost = [];
$used = 0;
foreach (glob($root . '/smack-*.php') ?: [] as $file) {
    $source = (string)file_get_contents($file);
    $start = strpos($source, '<div class="main">');
    if ($start === false) continue;
    $markup = (string)preg_replace_callback(['~<\?.*?(?:\?>|$)~s', '~<script\b.*?</script>~s', '~<!--.*?-->~s'], $blank, $source);
    $depth = 0;
    $end = strlen($markup);
    preg_match_all('~<div\b|</div>~', $markup, $tags, PREG_OFFSET_CAPTURE, $start);
    foreach ($tags[0] as [$tag, $at]) {
        $depth += $tag === '</div>' ? -1 : 1;
        if ($depth === 0) { $end = $at; break; }
    }
    // Markup only: a class inside a PHP string is printed wherever that function is called.
    preg_match_all('~\bclass="([^"]*)"~', $markup, $classes, PREG_OFFSET_CAPTURE);
    foreach ($classes[1] as [$names, $at]) {
        foreach (array_intersect(preg_split('/\s+/', $names) ?: [], $needs) as $name) {
            $used++;
            if ($at < $start || $at > $end) $lost[] = basename($file) . ':' . (substr_count($source, "\n", 0, $at) + 1) . " .{$name}";
        }
    }
}
if ($used < 100) { echo "FAIL only {$used} uses were read; the check has stopped seeing them\n"; exit(1); }
if ($lost) { echo "FAIL these need .main and are outside it, so their rule never applies:\n  " . implode("\n  ", $lost) . "\n"; exit(1); }
echo "PASS {$used} uses of moved admin styles are all where their rule applies\n";
// ===== SNAPSMACK EOF =====
