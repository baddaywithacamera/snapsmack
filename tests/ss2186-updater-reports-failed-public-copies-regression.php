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
require_once $root . '/smack-central/sc-update-fetch.php';

$fails = [];
$checks = 0;
$check = static function (bool $ok, string $what, string $saw = '') use (&$fails, &$checks): void {
    $checks++;
    echo ($ok ? '  ok    ' : '  FAIL  ') . $what . ($ok || $saw === '' ? '' : "   [saw: {$saw}]") . "\n";
    if (!$ok) $fails[] = $what;
};

echo "SS-2186 / SS-2213: report copy failures and preserve public pages\n\n";

$page = str_replace("\r\n", "\n", (string)file_get_contents($root . '/smack-central/sc-update.php'));

/** Cut the code between two exact marker lines; '' if either is missing. */
$cut = static function (string $from, string $to) use ($page): string {
    $a = strpos($page, $from);
    if ($a === false) return '';
    $b = strpos($page, $to, $a + strlen($from));
    return $b === false ? '' : substr($page, $a, $b - $a);
};
$webroot_step = $cut('        // 3b. Install the web-root service files', '        // 3c. Copy projects/forum-server');
$forum_step   = $cut("        \$forum_src = \$wrapper . 'projects/forum-server/api/forum/';", '        // 5. Record installed tag');
$check($webroot_step !== '', 'the web-root copy step was found in sc-update.php');
$check($forum_step !== '', 'the forum copy step was found in sc-update.php');

$work = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ss2186-' . bin2hex(random_bytes(4));
$wrapper = $work . '/release/';
$live    = $work . '/live/';
mkdir($wrapper . 'projects/snapsmack-ca/includes', 0777, true);
mkdir($wrapper . 'projects/snapsmack-ca/assets', 0777, true);
mkdir($wrapper . 'projects/forum-server/api/forum', 0777, true);
mkdir($live . 'smack-central', 0777, true);
mkdir($live . 'includes', 0777, true);
mkdir($live . 'api/forum', 0777, true);

$public_files = [
    'index.php' => "<?php // published home\n",
    'brass-tacks.php' => "<?php // published FAQ\n",
    'includes/footer.php' => "<?php // published footer\n",
];
foreach ($public_files as $path => $content) {
    file_put_contents($live . $path, $content);
    file_put_contents($wrapper . 'projects/snapsmack-ca/' . $path, "<?php // older release copy\n");
}
file_put_contents($wrapper . 'projects/snapsmack-ca/assets/site.css', "body {}\n");
file_put_contents($wrapper . 'projects/snapsmack-ca/sc-network-api.php', "<?php // new network endpoint\n");
file_put_contents($wrapper . 'projects/snapsmack-ca/sc-subscribe-redirect.php', "<?php // compatibility endpoint\n");
file_put_contents($wrapper . 'projects/forum-server/api/forum/posts.php', "<?php // new posts\n");
file_put_contents($wrapper . 'projects/forum-server/api/forum/boards.php', "<?php // new boards\n");

// One changed service destination in each step cannot be written.
file_put_contents($live . 'sc-subscribe-redirect.php', "<?php // live compatibility endpoint\n");
chmod($live . 'sc-subscribe-redirect.php', 0444);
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
    foreach ($public_files as $path => $content) {
        $check(file_get_contents($live . $path) === $content,
            "web root: the newer published {$path} survives a Pull with an older bundled copy");
    }
    $check(!file_exists($live . 'assets'), 'web root: bundled public asset directories are not created');
    $check(file_get_contents($live . 'sc-network-api.php') === "<?php // new network endpoint\n",
        'web root: the network endpoint is installed');
    $check(str_contains($text, 'ok: web root sc-network-api.php installed'),
        'web root: the log names the file that was installed', $text);
    $check(file_get_contents($live . 'sc-subscribe-redirect.php') === "<?php // live compatibility endpoint\n",
        'web root: the read-only compatibility endpoint keeps its live bytes');
    $check((bool)preg_match('/^err: web root sc-subscribe-redirect\.php NOT installed \(.*NOT writable/m', $text),
        'web root: the failed file is listed with its reason', $text);
    $check((bool)preg_match('/^err: web root install-manifest\.php NOT installed \(.*source file is missing/m', $text)
        && !file_exists($live . 'install-manifest.php'), 'web root: an absent source is named and nothing is written', $text);
    $check(str_contains($text, 'warn: snapsmack.ca web root: 1 files installed, 2 NOT installed'),
        'web root: the warning summary counts success and failure separately', $text);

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

    // ── all three services can be installed on a repeat Pull ───────────────
    chmod($live . 'sc-subscribe-redirect.php', 0644);
    file_put_contents($wrapper . 'projects/snapsmack-ca/install-manifest.php', "<?php // installer manifest\n");
    $log = $webroot_step === '' ? [] : $run($webroot_step, $wrapper, $live);
    $text = implode("\n", array_map(static fn($l) => $l[0] . ': ' . $l[1], $log));
    foreach (['sc-network-api.php', 'sc-subscribe-redirect.php', 'install-manifest.php'] as $file) {
        $check(file_get_contents($live . $file) === file_get_contents($wrapper . 'projects/snapsmack-ca/' . $file)
            && str_contains($text, "ok: web root {$file} installed"), "web root: {$file} is written and logged");
    }
    $check(str_ends_with($text, 'ok: snapsmack.ca web root: 3 files installed'),
        'web root: success summary counts all three service files', $text);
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
