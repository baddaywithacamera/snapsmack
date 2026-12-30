<?php
declare(strict_types=1);
// SNAPSMACK_EOF_HEADER
// Last non-empty line must be the PHP SNAPSMACK EOF marker.

/**
 * Fetch only the files the SMACK CENTRAL updater installs.
 *
 * SS-1820 (PM 13703, option 1). The updater downloaded the whole repository
 * archive for the tag -- 446,682 KB on 5 December -- to install SMACK CENTRAL,
 * the trusted skin authority files, the web-root service files and the forum
 * API. This lists the tree once through the GitHub API and downloads only
 * the paths below, in their original archive layout.
 *
 * THE LIST IS EVERY PATH sc-update.php READS FROM THE RELEASE. If a step is
 * added that reads another path, add it here; the regression test reads
 * sc-update.php and fails if a release path it uses is missing from this list.
 */
// Exact release paths shared by the selective fetch and the web-root copy.
const SC_UPDATE_WEBROOT_FILES = [
    'projects/snapsmack-ca/sc-network-api.php',
    'projects/snapsmack-ca/sc-subscribe-redirect.php',
    'projects/snapsmack-ca/install-manifest.php',
];

const SC_UPDATE_RELEASE_PATHS = [
    'smack-central/',
    'core/forum-post-body.php',
    'tools/skin-scan.php',
    'core/skin-security-policy.php',
    'core/manifest-inventory.php',
    'core/version-series.php',
    'assets/ASSET-INVENTORY.json',
    ...SC_UPDATE_WEBROOT_FILES,
    'projects/forum-server/api/forum/',
    'projects/forum-server/forum-schema.sql',
];

/**
 * @param callable(string):(array|false) $get_json  GitHub API GET, e.g. sc_github_get
 * @param callable(string,string):bool   $download  stream one URL to one file
 * @return array{ok:bool,msg:string,files:int,bytes:int}
 */
function sc_update_fetch_release(string $repo, string $commit, string $dest_root,
                                 callable $get_json, callable $download): array
{
    $fail = static fn(string $msg): array => ['ok' => false, 'msg' => $msg, 'files' => 0, 'bytes' => 0];
    if (!preg_match('/^[a-f0-9]{40}$/', $commit)) {
        return $fail('the release commit is not a full commit ID');
    }
    $tree = $get_json('repos/' . $repo . '/git/trees/' . $commit . '?recursive=1');
    if (!is_array($tree) || !is_array($tree['tree'] ?? null)) {
        return $fail('GitHub did not return the file list for ' . $commit);
    }
    if (!empty($tree['truncated'])) {
        // A truncated list would silently miss files. Refuse rather than
        // install half a release.
        return $fail('GitHub returned a truncated file list');
    }
    $wanted = [];
    foreach ($tree['tree'] as $entry) {
        if (!is_array($entry) || ($entry['type'] ?? '') !== 'blob') continue;
        $path = (string)($entry['path'] ?? '');
        if ($path === '' || str_starts_with($path, '/') || str_contains($path, '\\')
            || in_array('..', explode('/', $path), true)) {
            return $fail('the file list holds an unsafe path: ' . $path);
        }
        foreach (SC_UPDATE_RELEASE_PATHS as $prefix) {
            if (str_ends_with($prefix, '/') ? str_starts_with($path, $prefix) : $path === $prefix) {
                $wanted[$path] = (int)($entry['size'] ?? 0);
                break;
            }
        }
    }
    if (!isset($wanted['smack-central/sc-update.php'])) {
        return $fail('the release has no smack-central/sc-update.php');
    }
    $root = rtrim($dest_root, '/\\') . '/';
    $bytes = 0;
    foreach ($wanted as $path => $size) {
        $target = $root . $path;
        if (!is_dir(dirname($target)) && !@mkdir(dirname($target), 0755, true)) {
            return $fail('could not create a folder for ' . $path);
        }
        $url = 'https://raw.githubusercontent.com/' . $repo . '/' . $commit . '/'
             . implode('/', array_map('rawurlencode', explode('/', $path)));
        if (!$download($url, $target) || !is_file($target)) {
            return $fail('could not download ' . $path);
        }
        $bytes += (int)filesize($target);
    }
    return ['ok' => true, 'msg' => '', 'files' => count($wanted), 'bytes' => $bytes];
}
// ===== SNAPSMACK EOF =====
