<?php
declare(strict_types=1);
/**
 * SS-2231. The updater replaces a file by renaming a finished copy over it. A
 * host can refuse that while the file is in use. The fallback used to delete
 * the old file first and try again; when that failed too the page was gone. In
 * the 0.7.1053 upgrade rehearsal smack-update.php vanished half way through
 * its own update.
 *
 * The real function is run here with rename() made to refuse. Whatever fails,
 * the destination must hold either the old bytes or the new ones, and no
 * temporary copy may be left behind. If the host refuses even to put the old
 * file back, the caller is told where it is.
 *
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 */
namespace UpdaterReplaceTest;

$source = (string)file_get_contents($argv[1] ?? dirname(__DIR__) . '/core/updater.php');
if (!preg_match('/^function updater_replace_file\(.*?^\}/ms', str_replace("\r\n", "\n", $source), $m)) {
    fwrite(STDERR, "FAIL: updater_replace_file() not found.\n");
    exit(1);
}
$GLOBALS['refuse'] = static fn(string $from, string $to): bool => false;
$GLOBALS['copies'] = true;
function copy(string $from, string $to): bool {
    return $GLOBALS['copies'] && \copy($from, $to);
}
/** Stands in for PHP's rename() inside the function under test. */
function rename(string $from, string $to): bool {
    return ($GLOBALS['refuse'])($from, $to) ? false : \rename($from, $to);
}
eval('namespace ' . __NAMESPACE__ . ';' . $m[0]);

$dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ss2231-' . bin2hex(random_bytes(4));
mkdir($dir);
$page = $dir . DIRECTORY_SEPARATOR . 'page.php';
$onto = static fn(string $to): bool => basename($to) === 'page.php';
$bad = 0;
$try = static function (string $what, callable $refuse, bool $returns, string $holds, bool $exists = true) use ($dir, $page, &$bad): void {
    foreach (glob($dir . '/{,.}[!.]*', GLOB_BRACE) ?: [] as $f) @unlink($f);
    if ($exists) file_put_contents($page, 'old');
    $GLOBALS['refuse'] = $refuse;
    $got  = updater_replace_file($page, 'new');
    clearstatcache();
    $has  = is_file($page) ? (string)file_get_contents($page) : '(missing)';
    $left = array_values(array_diff(scandir($dir), ['.', '..', 'page.php']));
    $ok   = $got === $returns && $has === $holds && $left === [];
    if (!$ok) $bad++;
    echo ($ok ? 'PASS ' : 'FAIL ') . $what . ($ok ? '' : '  [returned ' . var_export($got, true) . ", page {$has}, left " . implode(',', $left) . ']') . "\n";
};

$try('an ordinary replacement writes the new file', static fn() => false, true, 'new');
$try('a file that did not exist is written', static fn() => false, true, 'new', false);
$try('a host that will not rename over a file still gets the new one',
    static fn(string $from, string $to): bool => $onto($to) && is_file($to), true, 'new');
$try('when the new file can never take the place, the old one stays',
    static fn(string $from, string $to): bool => $onto($to) && !str_ends_with($from, '.old'), false, 'old');
$try('when nothing can be renamed, the old one stays', static fn() => true, false, 'old');
$try('when it may be moved aside but not renamed back, it is copied back',
    static fn(string $from, string $to): bool => $onto($to), false, 'old');

foreach (glob($dir . '/{,.}[!.]*', GLOB_BRACE) ?: [] as $f) @unlink($f);
file_put_contents($page, 'old');
$GLOBALS['copies'] = false;
unset($kept); // the real callers pass a name that was never set
$got  = updater_replace_file($page, 'new', $kept);
$told = $got === false && $kept !== '' && @file_get_contents($kept) === 'old'
    && count(array_diff(scandir($dir), ['.', '..'])) === 1;
if (!$told) $bad++;
echo ($told ? 'PASS ' : 'FAIL ') . "when nothing can put it back, the caller gets the one saved copy\n";
$callers = substr_count($source, 'updater_replace_file($dest, $content, $kept)');
if ($callers !== 2) $bad++;
echo ($callers === 2 ? 'PASS ' : 'FAIL ') . "both update paths pass that name on to the owner\n";

foreach (glob($dir . '/{,.}[!.]*', GLOB_BRACE) ?: [] as $f) @unlink($f);
@rmdir($dir);
echo $bad ? "FAILED: {$bad}\n" : "PASSED: a failed replacement never loses the old file.\n";
exit($bad ? 1 : 0);
// ===== SNAPSMACK EOF =====
