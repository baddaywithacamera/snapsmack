<?php
/**
 * SNAPSMACK - The newest release on each track, for the hub's fleet page (SS-2031)
 *
 * The page used to compare every site with the HUB's own version. A hub on the
 * development track therefore called a stable site "behind" while it already had
 * the newest stable release, and offered an UPDATE that could only answer "already
 * current". A site is compared with the newest release on the track IT follows, the
 * same one it would fetch for itself.
 *
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 * Missing or different = truncated/corrupted. Restore before saving.
 */

// Not core/constants.php's wrapper: some old sites keep a frozen copy of that file (SS-1337).
require_once __DIR__ . '/version-series.php';

/** Ask again after this long. Short, so a release just published shows almost at once. */
const SNAP_FLEET_RELEASES_TTL = 300;

/**
 * ['stable' => version or '', 'dev' => version or '']. '' means it is not known, and
 * the page must say that instead of guessing. The last good answer is kept when the
 * release server does not reply.
 *
 * @param callable|null $fetch (string $url): string|false, for tests.
 */
function snap_fleet_newest_releases(PDO $pdo, array $settings, ?callable $fetch = null, ?int $now = null): array
{
    $now = $now ?? time();
    $saved = json_decode((string)($settings['fleet_newest_releases'] ?? ''), true);
    $saved = is_array($saved) ? $saved : [];
    $newest = ['stable' => (string)($saved['stable'] ?? ''), 'dev' => (string)($saved['dev'] ?? '')];
    $age = $now - (int)($saved['at'] ?? 0);
    if ($age >= 0 && $age < SNAP_FLEET_RELEASES_TTL) return $newest;

    require_once __DIR__ . '/updater.php';
    $fetch = $fetch ?? static fn(string $url): string|false => _updater_http_get($url, 4, 1);
    $fedi = defined('SNAPSMACK_DISTRIBUTION') && SNAPSMACK_DISTRIBUTION === 'fedistructure';
    $urls = $fedi
        ? ['stable' => UPDATER_API_URL_FEDISTRUCTURE, 'dev' => UPDATER_API_URL_FEDISTRUCTURE_DEV]
        : ['stable' => UPDATER_API_URL, 'dev' => UPDATER_API_URL_DEV];
    foreach ($urls as $track => $url) {
        $json = $fetch($url);
        if (!is_string($json)) continue;
        $release = updater_validate_release_response($json, $track, $fedi);
        if (!isset($release['error'])) $newest[$track] = snap_release_version_with_epoch($release);
    }
    try {
        $value = (string)json_encode($newest + ['at' => $now]);
        $pdo->prepare("INSERT INTO snap_settings (setting_key, setting_val) VALUES ('fleet_newest_releases', ?)
                       ON DUPLICATE KEY UPDATE setting_val = VALUES(setting_val)")->execute([$value]);
    } catch (PDOException $e) { /* asked again on the next visit */ }
    return $newest;
}

/** The release a site should be on: the newest on its own track. '' when not known. */
function snap_fleet_target_version(array $node, array $newest): string
{
    return (string)($newest[($node['update_track'] ?? 'stable') === 'dev' ? 'dev' : 'stable'] ?? '');
}

/** Is this site older than the newest release on its own track? Unknown is not behind. */
function snap_fleet_is_behind(array $node, array $newest): bool
{
    $has = (string)($node['software_version'] ?? '');
    $target = snap_fleet_target_version($node, $newest);
    return $has !== '' && $target !== '' && snap_compare_release_versions($target, $has, '>');
}

/**
 * Did this site really run its jobs? It answers even when its list of sites could not be
 * refreshed, and says so in "ran". A good answer alone is not a finished job.
 */
function snap_fleet_jobs_ran(int $http_code, mixed $answer): bool
{
    return $http_code === 200 && is_array($answer) && !empty($answer['ok']) && ($answer['ran'] ?? false) === true;
}

/** An active site whose track has no known newest release, so nobody can say. */
function snap_fleet_release_unknown(array $nodes, array $newest): bool
{
    foreach ($nodes as $node) {
        if (($node['role'] ?? '') === 'spoke' && ($node['status'] ?? '') === 'active'
            && snap_fleet_target_version($node, $newest) === '') return true;
    }
    return false;
}
// ===== SNAPSMACK EOF =====
