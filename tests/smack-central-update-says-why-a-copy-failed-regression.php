<?php
declare(strict_types=1);
// SNAPSMACK_EOF_HEADER
// Last non-empty line must be the PHP SNAPSMACK EOF marker.

/**
 * SS-1820: when the SMACK CENTRAL updater cannot copy a file, it says why.
 *
 * On snapsmack.ca it stopped with "Could not deploy trusted skin authority
 * file: core/manifest-inventory.php" and nothing more. Runs the real
 * sc_copy_or_reason() against real files: a read-only target, a missing
 * source, a missing folder and a normal copy. Then checks sc-update.php uses
 * it for the authority files, the forum renderer and every smack-central/
 * file, and no longer counts a failed file as installed.
 */

$root = dirname(__DIR__);
require_once $root . '/smack-central/sc-copy-reason.php';

$fails = [];
$checks = 0;
$check = static function (bool $ok, string $what, string $saw = '') use (&$fails, &$checks): void {
    $checks++;
    echo ($ok ? '  ok    ' : '  FAIL  ') . $what . ($ok || $saw === '' ? '' : "   [saw: {$saw}]") . "\n";
    if (!$ok) $fails[] = $what;
};

echo "SS-1820: the updater says why a copy failed\n\n";

$work = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ss1820-' . bin2hex(random_bytes(4));
mkdir($work . '/core', 0777, true);
$src = $work . '/release-manifest-inventory.php';
file_put_contents($src, "<?php // new release\n");
try {
    // A normal copy: no reason, and the bytes arrive.
    $ok = $work . '/core/skin-security-policy.php';
    $check(sc_copy_or_reason($src, $ok) === '' && file_get_contents($ok) === "<?php // new release\n",
        'a copy that works returns no reason and writes the file');

    // THE FAULT: the target exists and this process cannot write it.
    $locked = $work . '/core/manifest-inventory.php';
    file_put_contents($locked, "<?php // old\n");
    chmod($locked, 0444);
    $why = sc_copy_or_reason($src, $locked);
    $check($why !== '', 'a read-only target is reported as a failure', $why);
    $check(str_contains($why, 'NOT writable by this process'), 'and the reason says the target is not writable', $why);
    $check(str_contains($why, 'folder writable'), 'and that the folder itself IS writable, which is what pointed at the file', $why);
    $check(preg_match('/\d+(\.\d+)? MB free/', $why) === 1, 'and how much disk space is free', $why);
    $check(stripos($why, 'denied') !== false || stripos($why, 'failed to open') !== false,
        "and PHP's own message is kept", $why);
    $check(file_get_contents($locked) === "<?php // old\n", 'the read-only file is left exactly as it was');
    chmod($locked, 0644);

    // A missing source and a missing folder say so.
    $why = sc_copy_or_reason($work . '/nope.php', $work . '/core/x.php');
    $check(str_contains($why, 'source file is missing'), 'a missing source is named', $why);
    $why = sc_copy_or_reason($src, $work . '/absent/x.php');
    $check(str_contains($why, 'folder missing'), 'a missing folder is named', $why);
} finally {
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($work, FilesystemIterator::SKIP_DOTS),
                 RecursiveIteratorIterator::CHILD_FIRST) as $f) {
        @chmod($f->getPathname(), 0777);
        $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
    }
    @rmdir($work);
}

// The updater uses it everywhere this fault can happen.
$page = (string)file_get_contents($root . '/smack-central/sc-update.php');
$check(str_contains($page, "require_once __DIR__ . '/sc-copy-reason.php';"), 'sc-update.php loads the helper');
$check(str_contains($page, 'sc_copy_or_reason($authority_src, $authority_dst)')
       && str_contains($page, 'Could not deploy trusted skin authority file: {$authority_rel} ({$authority_why})'),
    'the trusted authority copy reports its reason on screen');
$check(str_contains($page, 'sc_copy_or_reason($forum_renderer_src, $forum_renderer_dest)'),
    'the forum renderer copy reports its reason');
$check(str_contains($page, '$copy_why = sc_copy_or_reason($item->getPathname(), $dest);')
       && !str_contains($page, "copy(\$item->getPathname(), \$dest);\n            \$copied++;"),
    'each smack-central/ file is checked, and a failed one is reported and not counted as installed');

echo "\n";
if ($fails) {
    fwrite(STDERR, 'SS-1820 FAILED -- ' . count($fails) . " check(s):\n  - " . implode("\n  - ", $fails) . "\n");
    exit(1);
}
echo "SS-1820: PASS ({$checks} checks).\n";
// ===== SNAPSMACK EOF =====
