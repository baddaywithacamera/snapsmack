<?php
/**
 * SMACK CENTRAL publishes the FEDISTRUCTURE bootstrap as a ZIP download.
 *
 * The releases folder is for files people fetch. This runs the real publisher
 * against a scratch folder, and checks that both publishing paths use it.
 *
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 */
declare(strict_types=1);

$root = dirname(__DIR__);
require_once $root . '/smack-central/sc-release-signed.php';

$failed = 0; $ran = 0;
$check = static function (string $name, bool $ok) use (&$failed, &$ran): void {
    $ran++;
    if (!$ok) $failed++;
    echo ($ok ? 'PASS: ' : 'FAIL: ') . $name . "\n";
};
$names = static function (string $dir): array {
    $n = array_values(array_diff(scandir($dir) ?: [], ['.', '..']));
    sort($n);
    return $n;
};
$inside = static function (string $zip): array {
    $z = new ZipArchive();
    if ($z->open($zip) !== true) return [];
    $out = [];
    for ($i = 0; $i < $z->numFiles; $i++) $out[(string)$z->getNameIndex($i)] = (string)$z->getFromIndex($i);
    $z->close();
    return $out;
};

$dir = sys_get_temp_dir() . '/ss-bootstrap-' . bin2hex(random_bytes(6));
mkdir($dir);
$first = "<?php // first bootstrap\n";
$second = "<?php // second bootstrap\n";

$check('a first publish succeeds', sc_publish_bootstrap_download($dir, $first));
$check('it leaves exactly fedup.zip in the folder', $names($dir) === ['fedup.zip']);
$check('the download holds only fedup.php, byte for byte', $inside("$dir/fedup.zip") === ['fedup.php' => $first]);

file_put_contents("$dir/fedup.php", $first);
file_put_contents("$dir/latest.json", '{}');
$check('a later publish succeeds', sc_publish_bootstrap_download($dir . '/', $second));
$check('a fedup.php left by an earlier publish is removed and other files are kept', $names($dir) === ['fedup.zip', 'latest.json']);
$check('the download is replaced, not added to', $inside("$dir/fedup.zip") === ['fedup.php' => $second]);

$check('an empty bootstrap is refused', !sc_publish_bootstrap_download($dir, ''));
$check('a missing folder is refused', !sc_publish_bootstrap_download($dir . '/none', $second));
$check('a refusal leaves the published download alone', $names($dir) === ['fedup.zip', 'latest.json']
    && $inside("$dir/fedup.zip") === ['fedup.php' => $second]);

// A folder named fedup.zip stands in for a destination that cannot be written.
$blocked = $dir . '/blocked';
mkdir($blocked); mkdir("$blocked/fedup.zip"); file_put_contents("$blocked/fedup.zip/x", 'x');
$check('a publish that cannot finish reports failure and leaves no partial file',
    !@sc_publish_bootstrap_download($blocked, $second) && $names($blocked) === ['fedup.zip']);

// Both publishing paths: comments stripped, so only code counts.
foreach (['sc-release.php', 'sc-release-signed.php'] as $file) {
    $code = php_strip_whitespace($root . '/smack-central/' . $file);
    $calls = preg_match_all('/(?<!function )\bsc_publish_bootstrap_download\s*\(/', $code);
    $check("{$file} publishes the bootstrap through the download writer", $calls === 1);
    $check("{$file} writes no .php bootstrap of its own", preg_match('/(file_put_contents|rename|copy)\s*\([^;]*fedup\.php/', $code) === 0);
}

unlink("$blocked/fedup.zip/x"); rmdir("$blocked/fedup.zip"); rmdir($blocked);
foreach ($names($dir) as $n) unlink("$dir/$n");
rmdir($dir);
echo "\n" . ($failed === 0 ? 'PASS' : 'FAIL') . " ({$ran} checks, {$failed} failed)\n";
exit($failed === 0 ? 0 : 1);
// ===== SNAPSMACK EOF =====
