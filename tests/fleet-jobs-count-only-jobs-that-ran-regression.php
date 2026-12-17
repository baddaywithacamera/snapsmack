<?php
declare(strict_types=1);

// SNAPSMACK_EOF_HEADER
// Last non-empty line must be: // ===== SNAPSMACK EOF =====

// SS-2044. RUN JOBS counted a site as done whenever it answered. The answer also says whether
// the job ran, and nothing read that.
$root = dirname(__DIR__);
require_once $root . '/core/fleet-releases.php';
$fail = 0;
$check = static function (bool $ok, string $what) use (&$fail): void {
    echo ($ok ? 'PASS ' : 'FAIL ') . $what . "\n";
    if (!$ok) $fail++;
};
$done = ['ok' => true, 'ran' => true, 'roster' => ['ok' => true, 'added' => 2]];
$check(snap_fleet_jobs_ran(200, $done), 'a site whose jobs ran is counted as run');
$check(!snap_fleet_jobs_ran(200, ['ran' => false] + $done), 'one that answered but could not refresh its list is not');
$check(!snap_fleet_jobs_ran(200, ['ok' => true]), 'nor one that does not say');
$check(!snap_fleet_jobs_ran(200, ['ok' => false, 'ran' => true]), 'nor one that reports an error');
$check(!snap_fleet_jobs_ran(500, $done), 'nor one that answered with a server error');
$check(!snap_fleet_jobs_ran(200, null), 'nor one whose answer cannot be read');

$hub = (string)file_get_contents($root . '/smack-multisite.php');
$api = (string)file_get_contents($root . '/core/multisite-api.php');
$check(substr_count($hub, 'snap_fleet_jobs_ran($code, $data)') === 1, 'the hub page asks that question');
$check(str_contains($api, "ms_ok(['ran' => !empty(\$roster['ok'])"), 'and the site still answers it');
echo $fail === 0 ? "PASS run-jobs counts are true.\n" : "{$fail} check(s) failed.\n";
exit($fail === 0 ? 0 : 1);

// ===== SNAPSMACK EOF =====
