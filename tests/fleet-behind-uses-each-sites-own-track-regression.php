<?php
declare(strict_types=1);
/**
 * SS-2031. The hub's fleet page called a stable site "behind" because the HUB was on
 * a newer development build. A site is measured against the newest release on its own
 * track, and when that is not known the page says so.
 *
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 */
$root = dirname(__DIR__);
require_once $root . '/core/constants.php';
require_once $root . '/core/fleet-releases.php';
// Loading the updater writes these two server files when they are missing. Take away
// again whatever this run adds.
$added = array_filter(["{$root}/.htaccess", "{$root}/.user.ini"], static fn(string $f): bool => !is_file($f));
register_shutdown_function(static function () use ($added): void { foreach ($added as $f) if (is_file($f)) unlink($f); });
$fails = 0;
$check = static function (string $what, bool $ok) use (&$fails): void {
    if (!$ok) $fails++;
    echo ($ok ? 'PASS ' : 'FAIL ') . $what . "\n";
};
$site = static fn(string $version, string $track): array => ['role' => 'spoke', 'status' => 'active', 'software_version' => $version, 'update_track' => $track];
$newest = ['stable' => '0.7.1043', 'dev' => '0.7.1045D'];
$check('a stable site on the newest stable release is not behind, whatever the dev track has', !snap_fleet_is_behind($site('0.7.1043', 'stable'), $newest));
$check('a stable site on an older stable release is behind', snap_fleet_is_behind($site('0.7.1014', 'stable'), $newest));
$check('a dev site on an older dev build is behind', snap_fleet_is_behind($site('0.7.1044D', 'dev'), $newest));
$check('a dev site on the newest dev build is not', !snap_fleet_is_behind($site('0.7.1045D', 'dev'), $newest));
$check('a dev site on the same number in stable form is behind a later dev build', snap_fleet_is_behind($site('0.7.1043', 'dev'), $newest));
$check('a site that never said its version is not called behind', !snap_fleet_is_behind($site('', 'stable'), $newest));
$check('an unknown release is never "behind"', !snap_fleet_is_behind($site('0.7.1', 'stable'), ['stable' => '', 'dev' => '0.7.1045D']));
$check('and the page knows it is unknown', snap_fleet_release_unknown([$site('0.7.1', 'stable')], ['stable' => '', 'dev' => '0.7.1045D'])
    && !snap_fleet_release_unknown([$site('0.7.1', 'dev')], ['stable' => '', 'dev' => '0.7.1045D']));

$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec('CREATE TABLE snap_settings (setting_key TEXT PRIMARY KEY, setting_val TEXT)');
$asked = 0;
$answer = static function (string $url) use (&$asked): string {
    $asked++;
    return (string)json_encode(['version' => str_contains($url, 'dev') ? '0.7.1045D' : '0.7.1043']);
};
$check('both tracks are read from their own release list', snap_fleet_newest_releases($pdo, [], $answer, 1000) === $newest && $asked === 2);
$kept = ['fleet_newest_releases' => json_encode($newest + ['at' => 1000])];
$check('and not asked for again within five minutes', snap_fleet_newest_releases($pdo, $kept, $answer, 1299) === $newest && $asked === 2);
$check('after that a newer release shows', snap_fleet_newest_releases($pdo, $kept, static fn(): string => '{"version":"0.7.1050D"}', 1300)['dev'] === '0.7.1050D');
$check('a development build offered on the stable list is refused', snap_fleet_newest_releases($pdo, $kept, static fn(): string => '{"version":"0.7.1050D"}', 1300)['stable'] === '0.7.1043');
$check('a server that does not answer leaves the last good answer', snap_fleet_newest_releases($pdo, $kept, static fn() => false, 9999) === $newest);

$page = (string)file_get_contents($root . '/smack-multisite.php');
$check("the page never compares a site with the hub's own version", !preg_match('/snap_version_compare\(\s*SNAPSMACK_VERSION_SHORT/', $page));
$check('the count, triangle, button and bulk update share one test', substr_count($page, 'snap_fleet_is_behind(') === 4);
if ($fails) { echo "FAILED ({$fails})\n"; exit(1); }
echo "SS-2031: each site is measured on its own track\n";
// ===== SNAPSMACK EOF =====
