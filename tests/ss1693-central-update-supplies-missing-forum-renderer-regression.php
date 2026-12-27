<?php
declare(strict_types=1);
// SNAPSMACK_EOF_HEADER
// Last non-empty line must be the PHP SNAPSMACK EOF marker.

/**
 * SS-1692 / SS-1693: SMACK CENTRAL's forum console loads the CMS renderer
 * core/forum-post-body.php before it opens its database. The self-updater
 * once copied Central and a fixed list of shared files that left the renderer
 * out, so a Central installed by update had a forum console that failed
 * before it opened. d968267ed made the updater supply the renderer when it is
 * missing and leave an installed one alone.
 *
 * Until now that step was checked only by reading the source
 * (tests/smack-central-update-fetches-only-what-it-installs-regression.php).
 * This runs the REAL step, cut from smack-central/sc-update.php, against a
 * temporary release and install:
 *   1. renderer missing: it is copied, byte for byte, and the log says so;
 *   2. renderer present with other bytes: it is left exactly as it was;
 *   3. renderer missing from the install AND from the release: the update
 *      stops with a message naming the file, and nothing is written.
 * The only change made to the cut code is where it writes: dirname(__DIR__)
 * is pointed at the temporary install.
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

echo "SS-1693: the Central updater supplies a missing forum renderer\n\n";

$page = str_replace("\r\n", "\n", (string)file_get_contents($root . '/smack-central/sc-update.php'));
$from = "        \$forum_renderer = 'core/forum-post-body.php';";
$to   = '        // 3. Copy smack-central/ files into place';
$a = strpos($page, $from);
$b = $a === false ? false : strpos($page, $to, $a);
$step = ($a === false || $b === false) ? '' : substr($page, $a, $b - $a);
$check($step !== '', 'the forum renderer step was found in sc-update.php');

$work = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ss1693-' . bin2hex(random_bytes(4));

/** Run the cut step against a release folder and an install folder. */
$run = static function (string $wrapper, string $install) use ($step): array {
    $code = str_replace('dirname(__DIR__)', 'rtrim($__install, "/")', $step);
    $result_log = [];
    $error = '';
    $__install = $install;
    try {
        (static function () use ($code, $wrapper, $__install, &$result_log): void {
            eval($code);
        })();
    } catch (RuntimeException $e) {
        $error = $e->getMessage();
    }
    return [$result_log, $error];
};

$release = "<?php // renderer from the release\n";
try {
    // ── 1. missing: supplied ─────────────────────────────────────────────
    $wrapper = $work . '/r1/release/';
    $install = $work . '/r1/install/';
    mkdir($wrapper . 'core', 0777, true);
    mkdir($install . 'smack-central', 0777, true);
    file_put_contents($wrapper . 'core/forum-post-body.php', $release);
    [$log, $err] = $step === '' ? [[], 'no step'] : $run($wrapper, $install);
    $check($err === '', 'missing renderer: the step does not stop', $err);
    $check(is_file($install . 'core/forum-post-body.php')
           && file_get_contents($install . 'core/forum-post-body.php') === $release,
        'missing renderer: it is installed, byte for byte, creating core/');
    $check($log === [['ok', 'Missing shared forum renderer deployed']],
        'missing renderer: the log says it was deployed', json_encode($log));

    // ── 2. present: kept ─────────────────────────────────────────────────
    $installed = "<?php // the renderer already on this Central\n";
    $wrapper = $work . '/r2/release/';
    $install = $work . '/r2/install/';
    mkdir($wrapper . 'core', 0777, true);
    mkdir($install . 'core', 0777, true);
    file_put_contents($wrapper . 'core/forum-post-body.php', $release);
    file_put_contents($install . 'core/forum-post-body.php', $installed);
    [$log, $err] = $step === '' ? [[], 'no step'] : $run($wrapper, $install);
    $check($err === '' && $log === [], 'present renderer: nothing is logged and nothing stops', json_encode([$log, $err]));
    $check(file_get_contents($install . 'core/forum-post-body.php') === $installed,
        'present renderer: the installed file is left exactly as it was');

    // ── 3. missing from both: stops, writes nothing ──────────────────────
    $wrapper = $work . '/r3/release/';
    $install = $work . '/r3/install/';
    mkdir($wrapper, 0777, true);
    mkdir($install, 0777, true);
    [$log, $err] = $step === '' ? [[], ''] : $run($wrapper, $install);
    $check($err === 'Forum renderer missing from release: core/forum-post-body.php',
        'missing from the release: the update stops and names the file', $err);
    $check(!file_exists($install . 'core'), 'and nothing was written to the install');
} finally {
    if (is_dir($work)) {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($work, FilesystemIterator::SKIP_DOTS),
                     RecursiveIteratorIterator::CHILD_FIRST) as $f) {
            $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
        }
        @rmdir($work);
    }
}

echo "\n";
if ($fails) {
    fwrite(STDERR, 'SS-1693 FAILED -- ' . count($fails) . " check(s):\n  - " . implode("\n  - ", $fails) . "\n");
    exit(1);
}
echo "SS-1693: PASS ({$checks} checks).\n";
// ===== SNAPSMACK EOF =====
