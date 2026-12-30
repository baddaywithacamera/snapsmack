<?php
declare(strict_types=1);
// SNAPSMACK_EOF_HEADER
// Last non-empty line must be the PHP SNAPSMACK EOF marker.

/**
 * SS-1820 (PM 13703, option 1): the SMACK CENTRAL updater fetches only what
 * it installs, not the whole repository archive (446,682 KB on 5 December).
 *
 * Runs the real sc_update_fetch_release() over this checkout's REAL file list
 * (git ls-tree, the same shape GitHub's tree API returns), with a downloader
 * that records each request instead of using the network. Checks:
 *  - exactly the installed paths are fetched, nothing else, into the layout
 *    sc-update.php reads;
 *  - every release path sc-update.php reads is on the fetch list, so a new
 *    step cannot silently go missing;
 *  - a truncated list, an unsafe path, a release without the updater, a
 *    non-commit ref and a failed download all refuse rather than install half;
 *  - sc-update.php falls back to the whole archive, and says so, when the
 *    fetch cannot run.
 */

$root = dirname(__DIR__);
require_once $root . '/smack-central/sc-update-fetch.php';

$fails = [];
$checks = 0;
$check = static function (bool $ok, string $what, string $saw = '') use (&$fails, &$checks): void {
    $checks++;
    echo ($ok ? '  ok    ' : '  FAIL  ') . $what . ($ok || $saw === '' ? '' : "   [saw: {$saw}]") . "\n";
    if (!$ok) $fails[] = $what;
};

echo "SS-1820: the updater fetches only what it installs\n\n";

// This checkout's real file list, as GitHub's recursive tree API shapes it.
$tree = [];
$total = 0;
foreach (explode("\n", trim((string)shell_exec('git -C ' . escapeshellarg($root) . ' ls-tree -r -l HEAD'))) as $line) {
    if (!preg_match('/^\d+ blob [0-9a-f]+\s+(\d+)\t(.+)$/', $line, $m)) continue;
    $tree[] = ['path' => $m[2], 'type' => 'blob', 'size' => (int)$m[1]];
    $total += (int)$m[1];
}
$check(count($tree) > 1000, 'the real file list was read (' . count($tree) . ' files)');

$commit = str_repeat('a', 40);
$work = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ss1820f-' . bin2hex(random_bytes(4));
$urls = [];
$run = static function (array $treeResponse, ?callable $download = null, string $ref = '') use ($commit, $work, &$urls): array {
    $urls = [];
    $dest = $work . DIRECTORY_SEPARATOR . bin2hex(random_bytes(3));
    @mkdir($dest, 0777, true);
    $r = sc_update_fetch_release('baddaywithacamera/snapsmack', $ref !== '' ? $ref : $commit, $dest,
        static fn(string $endpoint) => $treeResponse,
        $download ?? static function (string $url, string $file) use (&$urls): bool {
            $urls[] = $url;
            return file_put_contents($file, 'x') !== false;
        });
    return $r + ['dest' => $dest];
};
try {
    $r = $run(['tree' => $tree, 'truncated' => false]);
    $prefix = 'https://raw.githubusercontent.com/baddaywithacamera/snapsmack/' . $commit . '/';
    $fetched = array_map(static fn($u) => rawurldecode(substr($u, strlen($prefix))), $urls);
    $expected = array_values(array_filter(array_column($tree, 'path'), static function (string $p): bool {
        foreach (SC_UPDATE_RELEASE_PATHS as $want) {
            if (str_ends_with($want, '/') ? str_starts_with($p, $want) : $p === $want) return true;
        }
        return false;
    }));
    sort($fetched); sort($expected);
    $check($r['ok'] && $fetched === $expected, 'exactly the installed paths are fetched, nothing else (' . count($fetched) . ' files)', $r['msg']);
    $check(!array_filter($fetched, static fn($p) => str_starts_with($p, 'skins/') || str_starts_with($p, 'tools/coldsnap/')),
        'no skin and no desktop tool is downloaded');
    $webroot = array_values(array_filter($fetched, static fn($p) => str_starts_with($p, 'projects/snapsmack-ca/')));
    $check($webroot === [
        'projects/snapsmack-ca/install-manifest.php',
        'projects/snapsmack-ca/sc-network-api.php',
        'projects/snapsmack-ca/sc-subscribe-redirect.php',
    ], 'the site subtree supplies only the three service files, with no public pages or assets', implode(', ', $webroot));
    $wantBytes = array_sum(array_map(static fn($e) => in_array($e['path'], $expected, true) ? $e['size'] : 0, $tree));
    $check($wantBytes < $total / 2, sprintf('it fetches %.0f MB of a %.0f MB repository', $wantBytes / 1048576, $total / 1048576));
    $check(is_file($r['dest'] . '/smack-central/sc-update.php') && is_file($r['dest'] . '/core/manifest-inventory.php')
           && is_file($r['dest'] . '/projects/forum-server/forum-schema.sql'),
        'files land in the layout sc-update.php reads ($wrapper . path)');
    $check(str_starts_with($urls[0] ?? '', $prefix), 'every download is pinned to the release commit');
    $r = $run(['tree' => $tree], static function (string $url, string $file) use ($root): bool {
        if (str_ends_with($url, '/core/version-series.php')) {
            return copy($root . '/core/version-series.php', $file);
        }
        return file_put_contents($file, 'x') !== false;
    });
    $versionSeries = $r['dest'] . '/core/version-series.php';
    if (is_file($versionSeries)) {
        require_once $versionSeries;
    }
    $check($r['ok'] && function_exists('snap_skin_publish_step_problem')
        && snap_skin_publish_step_problem(['version' => '0.7.13'], ['version' => '0.7.12']) === ''
        && snap_skin_publish_step_problem(['version' => '0.7.14'], ['version' => '0.7.12']) !== '',
        'the release download supplies the Skin Packager version gate and preserves one-step publishing');

    $check(!$run(['tree' => $tree, 'truncated' => true])['ok'], 'a truncated file list is refused, not half-installed');
    $check(!$run(['tree' => array_merge($tree, [['path' => 'smack-central/../../etc/x', 'type' => 'blob']])])['ok'],
        'an unsafe path in the list is refused');
    $check(!$run(['tree' => array_values(array_filter($tree, static fn($e) => $e['path'] !== 'smack-central/sc-update.php'))])['ok'],
        'a release without smack-central/sc-update.php is refused');
    $check(!$run(['tree' => $tree], null, 'v0.7.1018D')['ok'], 'a tag name instead of a commit ID is refused');
    $check(!$run(['message' => 'Not Found'])['ok'], 'no file list from GitHub is refused');
    $r = $run(['tree' => $tree], static fn(string $u, string $f): bool => !str_contains($u, 'manifest-inventory') && file_put_contents($f, 'x') !== false);
    $check(!$r['ok'] && str_contains($r['msg'], 'core/manifest-inventory.php'), 'a failed download is refused and named', $r['msg']);
} finally {
    if (is_dir($work)) {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($work, FilesystemIterator::SKIP_DOTS),
                     RecursiveIteratorIterator::CHILD_FIRST) as $f) {
            $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
        }
        @rmdir($work);
    }
}

// Every release path sc-update.php reads must be on the list.
$page = (string)file_get_contents($root . '/smack-central/sc-update.php');
preg_match_all('/\$wrapper \. \'([^\']+)\'/', $page, $m);
preg_match('/\$authority_files = \[(.*?)\];/s', $page, $authority);
preg_match_all("/'([^']+)'/", $authority[1] ?? '', $authorityPaths);
$used = array_merge($m[1], ['core/forum-post-body.php'], $authorityPaths[1], SC_UPDATE_WEBROOT_FILES);
$missing = array_values(array_filter(array_unique($used), static function (string $p): bool {
    foreach (SC_UPDATE_RELEASE_PATHS as $want) {
        if (str_ends_with($want, '/') ? str_starts_with($p, $want) : $p === $want) return false;
    }
    return true;
}));
$check(count($m[1]) >= 5 && $missing === [], 'every path sc-update.php reads from the release is fetched', implode(', ', $missing));
$check(str_contains($page, "\$forum_renderer = 'core/forum-post-body.php';")
       && in_array('core/manifest-inventory.php', $authorityPaths[1], true)
       && in_array('core/version-series.php', $authorityPaths[1], true),
    'the updater deploys the fetched version gate alongside the other authority files');

$check(str_contains($page, "require_once __DIR__ . '/sc-update-fetch.php';")
       && str_contains($page, 'sc_update_fetch_release($repo, (string)$latest_tag_sha, $tmp_dir')
       && str_contains($page, 'downloading the whole release archive instead')
       && str_contains($page, 'sc_download_to_file($zip_url, $tmp_zip, $headers)'),
    'sc-update.php fetches selectively, and falls back to the whole archive with a warning');

echo "\n";
if ($fails) {
    fwrite(STDERR, 'SS-1820 FAILED -- ' . count($fails) . " check(s):\n  - " . implode("\n  - ", $fails) . "\n");
    exit(1);
}
echo "SS-1820 fetch: PASS ({$checks} checks).\n";
// ===== SNAPSMACK EOF =====
