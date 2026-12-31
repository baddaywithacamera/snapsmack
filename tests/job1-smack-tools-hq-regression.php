<?php
/**
 * Job 1 (23420) regression: Desktop Tools admin page lists SNAP HQ and removes
 * or disables the dead 404 zip links, marking unavailable tools plainly.
 *
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 */
declare(strict_types=1);

$src = file_get_contents(dirname(__DIR__) . '/smack-tools.php');
$checks = 0;
$assert = static function (bool $ok, string $msg) use (&$checks): void {
    $checks++;
    if (!$ok) {
        fwrite(STDERR, "FAIL: {$msg}\n");
        exit(1);
    }
};

$assert($src !== false, 'smack-tools.php is readable');
$assert(strpos($src, "'name'         => 'SNAP HQ'") !== false, 'SNAP HQ entry is listed on Desktop Tools');
$assert(strpos($src, '0.7.64') === false, 'SNAP HQ has no hard-coded version badge');
$assert(strpos($src, 'Installing and updating apps from inside SNAP HQ is on the way.') !== false,
    'SNAP HQ description uses future wording without claiming present install');
$assert(strpos($src, 'smackyourbatchup.zip') === false, 'dead 404 link smackyourbatchup.zip removed');
$assert(strpos($src, 'smackupyourbackup.zip') === false, 'dead 404 link smackupyourbackup.zip removed');
$assert(strpos($src, 'tyswy.zip') === false, 'dead 404 link tyswy.zip removed');
$assert(strpos($src, 'NOT AVAILABLE YET') !== false, 'unavailable tools display NOT AVAILABLE YET');

echo "PASS: job1 smack-tools HQ regression ({$checks} checks)\n";
// ===== SNAPSMACK EOF =====
