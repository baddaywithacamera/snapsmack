<?php
// SS-1162: the updater's ROLLBACK button and its three automatic "roll back on
// failure" paths unpacked the pre-update backup as a .tar.gz of the site, but
// that backup is a SQL dump of the DATABASE, so every rollback failed and the
// page still said "SYSTEM ROLLED BACK". There is no one-click rollback; every
// path must now say so and give the real steps, naming the database copy.
//
// core/updater.php self-heals files when it loads, so it must never be
// required here. The two functions are lifted out of its source and run alone.

$root = dirname(__DIR__);
$failures = [];
$check = static function (bool $ok, string $what) use (&$failures): void { if (!$ok) $failures[] = $what; };

$updater = (string)file_get_contents("$root/core/updater.php");
$code = '';
foreach (['updater_recovery_steps', 'updater_rollback'] as $fn) {
    if (!preg_match('/function ' . $fn . '\(.*?\n\}/s', $updater, $m)) {
        $failures[] = "core/updater.php no longer defines $fn()";
        continue;
    }
    $code .= $m[0] . "\n";
}
if (!$failures) {
    $tmp = sys_get_temp_dir() . '/ss1162-' . bin2hex(random_bytes(5));
    mkdir($tmp);
    file_put_contents("$tmp/fns.php", "<?php\n" . $code);
    require "$tmp/fns.php";

    // A real-shaped pre-update dump: the file it is actually handed.
    $dump = "$tmp/pre-update_0.7.1038D_2026-12-11_00-00-00.sql";
    file_put_contents($dump, "-- SnapSmack pre-update DB backup\nCREATE TABLE t (id int);\n");
    $error = '';
    $check(updater_rollback($dump, $error) === false, 'updater_rollback() must refuse: it cannot restore site files from a database dump');
    $check(str_contains($error, 'backups/pre-update_0.7.1038D_2026-12-11_00-00-00.sql'), 'the refusal must name the database copy it can offer');
    $check(str_contains($error, 'signed release package'), 'the refusal must say how to put the previous version back');
    $check(is_file($dump) && filesize($dump) > 0, 'the database copy must be left untouched');

    // Missing or empty path: still a refusal with steps, never a fake success.
    $error = '';
    $check(updater_rollback('', $error) === false && str_contains($error, 'pre-update database copy in backups/'), 'an empty path must still get the steps');
    $error = '';
    $check(updater_rollback("$tmp/missing.tar.gz", $error) === false, 'a missing archive must be refused');

    unlink($dump); unlink("$tmp/fns.php"); rmdir($tmp);
}

// No path may claim a rollback happened, and nothing may unpack the dump.
$check(!preg_match('/new PharData\(\$backup_file\)/', $updater), 'core/updater.php still unpacks the backup file as an archive');
$check(!str_contains($updater, 'pre-update_*.tar.gz") ?: []'), 'the dead pre-update_*.tar.gz clean-up pattern is back');
$page = (string)file_get_contents("$root/smack-update.php");
$check(!preg_match('/SYSTEM ROLLED BACK|— ROLLED BACK|ROLLBACK COMPLETE|PREVIOUS VERSION RESTORED|Restored from backup/', $page), 'smack-update.php still claims a rollback happened');
$check(!str_contains($page, "'rolled_back' => true"), 'a JSON reply still says rolled_back: true');
$check(!str_contains($page, 'value="rollback"'), 'the ROLLBACK button is back');
$check(substr_count($page, 'updater_recovery_steps(') >= 5, 'every failure path must show the recovery steps');

if ($failures) {
    fwrite(STDERR, implode(PHP_EOL, $failures) . PHP_EOL);
    exit(1);
}
echo "updater-rollback-is-honest-regression: OK\n";
// ===== SNAPSMACK EOF =====
