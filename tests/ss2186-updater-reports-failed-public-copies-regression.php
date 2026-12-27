<?php
declare(strict_types=1);
// SNAPSMACK_EOF_HEADER
// Last non-empty line must be the PHP SNAPSMACK EOF marker.

/**
 * SS-2186: SMACK CENTRAL's updater must not count a file it failed to copy
 * as installed, in the snapsmack.ca web-root step and the forum step.
 *
 * SS-1820 fixed this for the smack-central/ copy. The other two copy loops
 * kept `copy(...); $count++;`, so on CT101 (95 files the updater cannot
 * write, room 21650) a repeat Pull would have reported the public site as
 * updated when it was not.
 *
 * This runs the REAL code of both steps, cut from sc-update.php, against a
 * temporary release and destination where one file in each is read-only.
 * The only change made to the cut code is where it writes: dirname(__DIR__)
 * is pointed at the temporary destination.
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

echo "SS-2186: the updater reports failed web-root and forum copies\n\n";

$page = str_replace("\r\n", "\n", (string)file_get_contents($root . '/smack-central/sc-update.php'));

/** Cut the code between two exact marker lines; '' if either is missing. */
$cut = static function (string $from, string $to) use ($page): string {
    $a = strpos($page, $from);
    if ($a === false) return '';
    $b = strpos($page, $to, $a + strlen($from));
    return $b === false ? '' : substr($page, $a, $b - $a);
};
$webroot_step = $cut("        \$webroot_src = \$wrapper . 'projects/snapsmack-ca/';", '        // 3c. Copy projects/forum-server');
$forum_step   = $cut("        \$forum_src = \$wrapper . 'projects/forum-server/api/forum/';", '        // 5. Record installed tag');
$check($webroot_step !== '', 'the web-root copy step was found in sc-update.php');
$check($forum_step !== '', 'the forum copy step was found in sc-update.php');

$work = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ss2186-' . bin2hex(random_bytes(4));
$wrapper = $work . '/release/';
$live    = $work . '/live/';
mkdir($wrapper . 'projects/snapsmack-ca/inc', 0777, true);
mkdir($wrapper . 'projects/forum-server/api/forum', 0777, true);
mkdir($live . 'smack-central', 0777, true);
mkdir($live . 'inc', 0777, true);
mkdir($live . 'api/forum', 0777, true);

file_put_contents($wrapper . 'projects/snapsmack-ca/index.php', "<?php // new index\n");
file_put_contents($wrapper . 'projects/snapsmack-ca/inc/footer.php', "<?php // new footer\n");
file_put_contents($wrapper . 'projects/forum-server/api/forum/posts.php', "<?php // new posts\n");
file_put_contents($wrapper . 'projects/forum-server/api/forum/boards.php', "<?php // new boards\n");

// One live file in each place this process cannot write, as on CT101.
file_put_contents($live . 'inc/footer.php', "<?php // published footer\n");
chmod($live . 'inc/footer.php', 0444);
file_put_contents($live . 'api/forum/boards.php', "<?php // live boards\n");
chmod($live . 'api/forum/boards.php', 0444);

$run = static function (string $code, string $wrapper, string $live): array {
    $code = str_replace('dirname(__DIR__)', 'rtrim($__live, "/")', $code);
    $result_log = [];
    $__live = $live;
    (static function () use ($code, $wrapper, $__live, &$result_log): void {
        eval($code);
    })();
    return $result_log;
};

try {
    // ── web root ─────────────────────────────────────────────────────────
    $log = $webroot_step === '' ? [] : $run($webroot_step, $wrapper, $live);
    $text = implode("\n", array_map(static fn($l) => $l[0] . ': ' . $l[1], $log));
    $check(file_get_contents($live . 'index.php') === "<?php // new index\n", 'web root: a writable file is installed');
    $check(file_get_contents($live . 'inc/footer.php') === "<?php // published footer\n", 'web root: the read-only file is left as it was');
    $check(str_contains($text, 'snapsmack.ca web root: 1 files installed'),
        'web root: the count is 1, not 2 -- the failed file is not counted', $text);
    $check((bool)preg_match('/^err: web root inc.footer\.php NOT installed \(.*NOT writable/m', $text),
        'web root: the failed file is listed as an error with its reason', $text);
    $check((bool)preg_match('/^warn: snapsmack\.ca web root: .*1 NOT installed/m', $text),
        'web root: the summary line is a warning that says 1 was not installed', $text);

    // ── forum ────────────────────────────────────────────────────────────
    $log = $forum_step === '' ? [] : $run($forum_step, $wrapper, $live);
    $text = implode("\n", array_map(static fn($l) => $l[0] . ': ' . $l[1], $log));
    $check(file_get_contents($live . 'api/forum/posts.php') === "<?php // new posts\n", 'forum: a writable file is installed');
    $check(file_get_contents($live . 'api/forum/boards.php') === "<?php // live boards\n", 'forum: the read-only file is left as it was');
    $check(str_contains($text, 'api/forum/: 1 files installed'),
        'forum: the count is 1, not 2 -- the failed file is not counted', $text);
    $check((bool)preg_match('/^err: api\/forum\/boards\.php NOT installed \(.*NOT writable/m', $text),
        'forum: the failed file is listed as an error with its reason', $text);
    $check((bool)preg_match('/^warn: api\/forum\/: .*1 NOT installed/m', $text),
        'forum: the summary line is a warning that says 1 was not installed', $text);

    // ── nothing fails: the summary stays as it was ───────────────────────
    chmod($live . 'inc/footer.php', 0644);
    $log = $webroot_step === '' ? [] : $run($webroot_step, $wrapper, $live);
    $text = implode("\n", array_map(static fn($l) => $l[0] . ': ' . $l[1], $log));
    $check($text === 'ok: snapsmack.ca web root: 2 files installed',
        'web root: when every copy works, the one line reads exactly as before', $text);
} finally {
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($work, FilesystemIterator::SKIP_DOTS),
                 RecursiveIteratorIterator::CHILD_FIRST) as $f) {
        @chmod($f->getPathname(), 0777);
        $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
    }
    @rmdir($work);
}

echo "\n";
if ($fails) {
    fwrite(STDERR, 'SS-2186 FAILED -- ' . count($fails) . " check(s):\n  - " . implode("\n  - ", $fails) . "\n");
    exit(1);
}
echo "SS-2186: PASS ({$checks} checks).\n";
// ===== SNAPSMACK EOF =====
