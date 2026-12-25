<?php
declare(strict_types=1);
/**
 * Admin inline-style budget and per-release quota (PM room 15105).
 *
 * Executes the counting rule on sample sources, the quota decision for 1032D
 * and 1033D, the count read from git at a commit, and the real
 * rf_require_admin_style_quota() from tools/release-flow.php against a
 * throwaway repository with a previous development tag. A check that only
 * read the source for the function's name would pass after its body was
 * gutted; these run it.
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

// 3. The quota decision.
$expect(admin_inline_style_quota_problem('0.7.1032D', 1300, 1276, 'v0.7.1031D') === '', '1032D carries no quota, even rising');
$expect(admin_inline_style_quota_problem('0.7.1033D', 1227, 1276, 'v0.7.1032D') !== '', '1033D with 49 removed is refused');
$expect(admin_inline_style_quota_problem('0.7.1033D', 1226, 1276, 'v0.7.1032D') === '', '1033D with 50 removed passes');
$expect(admin_inline_style_quota_problem('0.7.1040D', 1000, 1276, 'v0.7.1039D') === '', 'more than 50 removed passes');
$rise = admin_inline_style_quota_problem('0.7.1034D', 1280, 1276, 'v0.7.1033D');
$expect(str_contains($rise, '4 ADDED') && str_contains($rise, 'v0.7.1033D'), 'a rise is named as added, with the previous tag: ' . $rise);
$expect(admin_inline_style_quota_problem('0.7.1100D', 1276, 1276, 'v0.7.1099D') !== '', 'a later four-digit release is still held to it');

// 3b. The one-release waiver (Sean via PM room 20004): exactly 0.7.1050D, minimum only.
$expect(admin_inline_style_quota_problem('0.7.1050D', 73, 73, 'v0.7.1049D') === '', '1050D with 0 removed is waived');
$expect(admin_inline_style_quota_problem('0.7.1050D', 60, 73, 'v0.7.1049D') === '', '1050D with some removed is waived');
$expect(admin_inline_style_quota_problem('0.7.1050D', 74, 73, 'v0.7.1049D') !== '', '1050D that ADDS a style is still refused');
$expect(admin_inline_style_quota_problem('0.7.1051D', 73, 73, 'v0.7.1050D') !== '', '1051D is held to the quota again');
$expect(admin_inline_style_quota_problem('0.7.1051D', 23, 73, 'v0.7.1050D') === '', '1051D with 50 removed passes');
$expect(admin_inline_style_quota_problem('0.7.1050', 73, 73, 'v0.7.1049D') !== '', 'the waiver needs the exact dev version string');
$expect(admin_inline_style_quota_problem('0.7.10500D', 73, 73, 'v0.7.10499D') !== '', 'a longer version that contains 1050 is not waived');
// 3c. The second one-release waiver (PM room 20540, under Sean's grant): exactly 0.7.1052D.
$expect(admin_inline_style_quota_problem('0.7.1052D', 22, 22, 'v0.7.1051D') === '', '1052D with 0 removed is waived');
$expect(admin_inline_style_quota_problem('0.7.1052D', 23, 22, 'v0.7.1051D') !== '', '1052D that ADDS a style is still refused');
$expect(admin_inline_style_quota_problem('0.7.1053D', 22, 22, 'v0.7.1052D') !== '', '1053D is held to the quota again');
$expect(admin_inline_style_quota_problem('0.7.1052', 22, 22, 'v0.7.1051D') !== '', 'the 1052D waiver needs the exact dev version string');
$expect(ADMIN_STYLE_QUOTA_WAIVED === ['0.7.1050D', '0.7.1052D'], 'the waiver list holds only 0.7.1050D and 0.7.1052D');

// 4 and 5 need a throwaway repository.
$tmp = sys_get_temp_dir() . '/admin-style-quota-' . bin2hex(random_bytes(4));
mkdir($tmp . '/smack-central', 0777, true);
mkdir($tmp . '/core', 0777, true);
$run = static function (string $cmd) use ($tmp): string {
    exec('cd ' . escapeshellarg($tmp) . ' && ' . $cmd . ' 2>&1', $out, $code);
    if ($code !== 0) throw new RuntimeException($cmd . ': ' . implode("\n", $out));
    return implode("\n", $out);
};
$write = static function (string $rel, string $src) use ($tmp): void { file_put_contents($tmp . '/' . $rel, $src); };
$styles = static fn(int $n): string => str_repeat('<div style="margin:0"></div>' . "\n", $n);
try {
    $run('git init -q && git config user.email t@example.invalid && git config user.name t && git config core.autocrlf false');
    $write('smack-a.php', $styles(60) . '<i style="color:<?php echo $c; ?>"></i>');
    $write('smack-central/sc-b.php', $styles(10));
    $write('core/admin-c.php', $styles(5));
    $write('core/db.php', $styles(40));                  // not an admin page
    $run('git add -A && git commit -q -m one && git tag v0.7.1032D');

    $git = static function (array $args) use ($run): string {
        return $run(implode(' ', array_map('escapeshellarg', array_merge(['git'], $args))));
    };
    [$atTag, $per] = admin_inline_style_count_commit($git, 'v0.7.1032D');
    $expect($atTag === 75, 'count at the tag read from git is 75, got ' . $atTag);
    $expect(!isset($per['core/db.php']), 'a non-admin file is not counted at a commit');
    [$onDisk] = admin_inline_style_count_dir($tmp);
    $expect($onDisk === 75, 'count on disk agrees with git, got ' . $onDisk);

    // 5. The real release-flow function, extracted by name and run in a child.
    $flow = (string)file_get_contents($root . '/tools/release-flow.php');
    $wanted = ['rf_fail', 'rf_run', 'rf_git', 'rf_dev_skin_scope', 'rf_require_admin_style_quota'];
    $tokens = token_get_all($flow);
    $found = [];
    for ($i = 0, $n = count($tokens); $i < $n; $i++) {
        if (!is_array($tokens[$i]) || $tokens[$i][0] !== T_FUNCTION) continue;
        $j = $i + 1;
        while (is_array($tokens[$j]) && $tokens[$j][0] === T_WHITESPACE) $j++;
        if (!is_array($tokens[$j]) || !in_array($tokens[$j][1], $wanted, true)) continue;
        $name = $tokens[$j][1];
        $code = '';
        $depth = 0;
        $opened = false;
        for ($k = $i; $k < $n; $k++) {
            $t = $tokens[$k];
            $text = is_array($t) ? $t[1] : $t;
            $code .= $text;
            if ($text === '{' || (is_array($t) && in_array($t[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))) { $depth++; $opened = true; }
            if ($text === '}') { $depth--; if ($opened && $depth === 0) break; }
        }
        $found[$name] = $code;
    }
    $expect(count($found) === count($wanted), 'release-flow defines ' . implode(', ', $wanted) . '; found ' . implode(', ', array_keys($found)));

    $child = $tmp . '/../' . basename($tmp) . '-child.php';
    file_put_contents($child, "<?php\nrequire " . var_export($root . '/tools/_build/admin-inline-styles.php', true) . ";\n"
        . implode("\n", $found) . "\nrf_require_admin_style_quota(\$argv[1], rf_git(['rev-parse', 'HEAD']));\necho \"QUOTA-OK\\n\";\n");
    $child_run = static function (string $version) use ($tmp, $child): array {
        exec('cd ' . escapeshellarg($tmp) . ' && ' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($child) . ' ' . escapeshellarg($version) . ' 2>&1', $out, $code);
        return [$code, implode("\n", $out)];
    };

    $write('smack-a.php', $styles(11));                // 75 -> 26: 49 removed
    $run('git commit -q -am two');
    [$code, $out] = $child_run('0.7.1033D');
    $expect($code !== 0 && str_contains($out, '49 removed') && str_contains($out, 'v0.7.1032D'), 'tag-dev refuses 1033D with 49 removed: ' . $out);
    [$code, $out] = $child_run('0.7.1032D');
    $expect($code === 0 && str_contains($out, 'QUOTA-OK'), 'tag-dev lets 1032D through with no quota: ' . $out);

    $write('smack-a.php', $styles(10));                // 75 -> 25: 50 removed
    $run('git commit -q -am three');
    [$code, $out] = $child_run('0.7.1033D');
    $expect($code === 0 && str_contains($out, 'QUOTA-OK') && str_contains($out, 'admin inline styles: 25 (previous development tag 75)'), 'tag-dev passes 1033D with 50 removed: ' . $out);
    @unlink($child);
} finally {
    // Leave nothing behind: the throwaway repository is ours alone.
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tmp, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($it as $f) { @chmod($f->getPathname(), 0777); $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname()); }
    @rmdir($tmp);
}

// 6. The wiring: tag-dev runs the quota before the release gate and tests.
$tagDev = substr($flow, (int)strpos($flow, "if (\$command === 'tag-dev')"));
$tagDev = substr($tagDev, 0, (int)strpos($tagDev, "if (\$command === 'promote-stable')"));
$quotaAt = strpos($tagDev, 'rf_require_admin_style_quota(');
$gateAt = strpos($tagDev, "rf_require_release_gate(null, 'dev')");
$expect($quotaAt !== false && $gateAt !== false && $quotaAt < $gateAt, 'tag-dev calls the admin style quota before the release gate');

if ($failures) {
    fwrite(STDERR, "FAIL: admin-inline-style-quota-regression\n");
    foreach ($failures as $f) fwrite(STDERR, '  - ' . $f . "\n");
    exit(1);
}
echo "PASS: admin-inline-style-quota-regression ({$checks} checks, release-flow quota executed against a throwaway repository)\n";

// ===== SNAPSMACK EOF =====
