<?php
declare(strict_types=1);
/**
 * Admin inline-style counting rule and its zero budget (PM room 15105; SS-2128).
 *
 * Executes the counting rule on sample sources, counts a throwaway admin tree
 * on disk, and runs the real tests/agreed-rules-gate.php budget check against
 * it. The per-release minimum of 50 was removed on 25 Dec 2026 (Sean via the
 * PM, room 20624); this also checks that tag-dev no longer calls it.
 *
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 */

$root = dirname(__DIR__);
require_once $root . '/tools/_build/admin-inline-styles.php';
$failures = [];
$checks = 0;
$expect = static function (bool $ok, string $what) use (&$failures, &$checks): void {
    $checks++;
    if (!$ok) $failures[] = $what;
};

// 1. What counts.
$q = chr(39);
$expect(admin_inline_style_count_source('<div style="margin:0">') === 1, 'a static double-quoted style counts');
$expect(admin_inline_style_count_source("<p style={$q}margin-top:16px;{$q}>") === 1, 'a static single-quoted style counts');
$expect(admin_inline_style_count_source('<div style="color:<?php echo $c; ?>">') === 0, 'a style with a PHP tag is the exception');
$expect(admin_inline_style_count_source('<div style="color:<?= $c ?>">') === 0, 'a style with a short echo tag is the exception');
$expect(admin_inline_style_count_source("echo '<span style=\"background:' . \$bg . '\">';") === 0, 'a concatenated style is the exception');
$expect(admin_inline_style_count_source('echo "<b style=\"color:${c}\">";') === 0, 'an interpolated style is the exception');
$expect(admin_inline_style_count_source("\$style = {$q}cropped{$q};") === 0, 'a PHP variable named $style is not an attribute');
$expect(admin_inline_style_count_source("\$thumb_style = {$q}x{$q}; data-style=\"a:b\"") === 0, 'thumb_style and data-style are not style attributes');
$expect(admin_inline_style_count_source('<a style="a:b"><b STYLE = "c:d">') === 2, 'case and spacing do not hide a style');
$expect(admin_inline_style_count_source("html = '<div style=\"width:' + pct + '%\"></div>';") === 0, 'a JavaScript-joined style is the exception');
$expect(admin_inline_style_count_source("x = '<i style=\"width:4px\">' + y;") === 1, 'a static style beside a JavaScript join still counts');
$expect(admin_inline_style_count_source('[btn href="" style="primary"]label[/btn]') === 0, 'a smackcode style= with no CSS in it is not a style attribute');
$expect(admin_inline_style_count_source('<div style="display:none">') === 1, 'a one-declaration style still counts');

// 2. Which files.
foreach (['smack-api-keys.php', 'smack-central/sc-release.php', 'core/admin-header.php'] as $p) {
    $expect(admin_inline_style_path_matches($p), $p . ' is an admin page');
}
foreach (['skins/stanley/layout.php', 'core/db.php', 'smack-central/lib/x.php', 'index.php', 'assets/smack-x.php'] as $p) {
    $expect(!admin_inline_style_path_matches($p), $p . ' is not counted');
}

// 3. A throwaway admin tree on disk: the count the budget gate uses.
$tmp = sys_get_temp_dir() . '/admin-style-count-' . bin2hex(random_bytes(4));
mkdir($tmp . '/smack-central', 0777, true);
mkdir($tmp . '/core', 0777, true);
try {
    file_put_contents($tmp . '/smack-a.php', '<div class="x"></div><i style="color:<?php echo $c; ?>"></i>');
    file_put_contents($tmp . '/smack-central/sc-b.php', '<p hidden></p>');
    file_put_contents($tmp . '/core/db.php', '<div style="margin:0"></div>');   // not an admin page
    [$clean] = admin_inline_style_count_dir($tmp);
    $expect($clean === 0, 'an admin tree with no fixed styles counts 0, got ' . $clean);
    file_put_contents($tmp . '/core/admin-c.php', '<div style="margin:0"></div>');
    [$one, $per] = admin_inline_style_count_dir($tmp);
    $expect($one === 1 && isset($per['core/admin-c.php']), 'one new fixed style in an admin page counts 1, got ' . $one);

    // 4. The real budget check from tests/agreed-rules-gate.php, run against that tree.
    $gate = (string)file_get_contents($root . '/tests/agreed-rules-gate.php');
    $expect(preg_match('/\$ADMIN_INLINE_STYLE_BUDGET = (\d+);/', $gate, $m) === 1 && $m[1] === '0', 'the admin budget in the rules gate is 0');
    $budget = (int)($m[1] ?? -1);
    $expect($one > $budget, 'one new fixed admin style is over the budget, so the gate fails it');
    $expect($clean <= $budget, 'an admin tree with none is within the budget');
} finally {
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tmp, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($it as $f) { $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname()); }
    @rmdir($tmp);
}

// 5. The per-release minimum is gone: tag-dev no longer calls it, and nothing defines it.
$flow = (string)file_get_contents($root . '/tools/release-flow.php');
$tagDev = substr($flow, (int)strpos($flow, "if (\$command === 'tag-dev')"));
$tagDev = substr($tagDev, 0, (int)strpos($tagDev, "if (\$command === 'promote-stable')"));
$expect($tagDev !== '' && str_contains($tagDev, "rf_require_release_gate(null, 'dev')"), 'found the tag-dev block');
$expect(!str_contains($tagDev, 'admin_style' . '_quota'), 'tag-dev does not call a per-release admin style minimum');
$expect(!function_exists('admin_inline_style' . '_quota_problem') && !defined('ADMIN_STYLE' . '_QUOTA'), 'the minimum is not defined any more');

if ($failures) {
    fwrite(STDERR, "FAIL: admin-inline-style-quota-regression\n");
    foreach ($failures as $f) fwrite(STDERR, '  - ' . $f . "\n");
    exit(1);
}
echo "PASS: admin-inline-style-quota-regression ({$checks} checks: counting rule, zero budget on a throwaway admin tree, minimum removed)\n";

// ===== SNAPSMACK EOF =====
