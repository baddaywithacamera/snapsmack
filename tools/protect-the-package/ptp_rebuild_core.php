<?php
// SNAPSMACK_EOF_HEADER
//     // ===== SNAPSMACK EOF =====
// Last non-empty line of this file MUST match the line above.
//
// PROTECT YOUR PACKAGE release inspector, provenance rebuild (PM room 15045).
//
// Rebuilds a core release ZIP from ONE commit exactly as SMACK CENTRAL would,
// offline. The REAL sc_build_release_zip() and sc_stamp_package_version() are
// extracted at run time from that commit's own smack-central/sc-release.php,
// so there is no hand copy of the builder that could drift from the one that
// made the release. The only substitution is the download: GitHub's tag
// archive is replaced by `git archive` of the same commit, with the same
// "<repo>-<tag>/" wrapper and the same export-ignore rules.
//
// usage: php ptp_rebuild_core.php <repo> <commit> <tag> <version> <version_full> <out.zip>
// prints the builder's own messages; exit 0 on success.
declare(strict_types=1);

if (PHP_SAPI !== 'cli' || $argc !== 7) {
    fwrite(STDERR, "usage: php ptp_rebuild_core.php <repo> <commit> <tag> <version> <version_full> <out.zip>\n");
    exit(2);
}
[, $repo, $commit, $tag, $version, $versionFull, $out] = $argv;
if (!preg_match('/^[0-9a-f]{40}$/', $commit)) { fwrite(STDERR, "commit must be a full 40-character SHA\n"); exit(2); }
if (!preg_match('/^v[0-9]+\.[0-9]+\.[0-9]+D?$/', $tag)) { fwrite(STDERR, "tag must look like v0.7.1031D\n"); exit(2); }
if (is_file($out)) { fwrite(STDERR, "refusing to overwrite {$out}\n"); exit(2); }

$work = sys_get_temp_dir() . '/ptp-rebuild-' . bin2hex(random_bytes(6));
mkdir($work . '/smack-central', 0777, true);
$git = static function (array $args) use ($repo): string {
    $cmd = 'git -C ' . escapeshellarg($repo);
    foreach ($args as $a) $cmd .= ' ' . escapeshellarg($a);
    exec($cmd . ' 2>&1', $lines, $code);
    if ($code !== 0) { fwrite(STDERR, "git failed: " . implode("\n", $lines) . "\n"); exit(1); }
    return implode("\n", $lines);
};
$srcZip = $work . '/source.zip';
$git(['archive', '--format=zip', '--prefix=snapsmack-' . $tag . '/', '-o', $srcZip, $commit]);
foreach (['smack-central/sc-release.php', 'smack-central/sc-release-paths.php'] as $f) {
    $cmd = 'git -C ' . escapeshellarg($repo) . ' show ' . escapeshellarg($commit . ':' . $f);
    $body = shell_exec($cmd);
    if (!is_string($body) || $body === '') { fwrite(STDERR, "could not read {$f} at {$commit}\n"); exit(1); }
    file_put_contents($work . '/' . $f, $body);
}

// The builder's only network step. Everything else is the commit's own code.
function sc_download_to_file(string $url, string $dest, array $extra_headers = [], int $timeout = 600): bool {
    return copy($GLOBALS['PTP_SOURCE_ZIP'], $dest);
}
$GLOBALS['PTP_SOURCE_ZIP'] = $srcZip;
if (!defined('SNAPSMACK_GITHUB_REPO')) define('SNAPSMACK_GITHUB_REPO', 'baddaywithacamera/snapsmack');
require $work . '/smack-central/sc-release-paths.php';

$tokens = token_get_all((string)file_get_contents($work . '/smack-central/sc-release.php'));
$want = ['sc_build_release_zip', 'sc_stamp_package_version'];
$found = [];
for ($i = 0, $n = count($tokens); $i < $n; $i++) {
    if (!is_array($tokens[$i]) || $tokens[$i][0] !== T_FUNCTION) continue;
    $j = $i + 1;
    while ($j < $n && !(is_array($tokens[$j]) && $tokens[$j][0] === T_STRING)) $j++;
    $name = $tokens[$j][1] ?? '';
    if (!in_array($name, $want, true)) continue;
    $depth = 0; $text = ''; $started = false;
    for ($k = $i; $k < $n; $k++) {
        $piece = is_array($tokens[$k]) ? $tokens[$k][1] : $tokens[$k];
        $text .= $piece;
        $opens = $piece === '{' || (is_array($tokens[$k])
            && in_array($tokens[$k][0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true));
        if ($opens) { $depth++; $started = true; }
        elseif ($piece === '}') { $depth--; if ($started && $depth === 0) break; }
    }
    $found[$name] = $text;
}
foreach ($want as $w) {
    if (!isset($found[$w])) { fwrite(STDERR, "could not extract {$w} from the commit's builder\n"); exit(1); }
}
eval($found['sc_build_release_zip']);
eval($found['sc_stamp_package_version']);

$built = sc_build_release_zip($tag, $out);
if (empty($built['ok'])) { fwrite(STDERR, 'build: ' . ($built['msg'] ?? 'failed') . "\n"); exit(1); }
echo $built['msg'], "\n";
$stamped = sc_stamp_package_version($out, $version, $versionFull);
if (empty($stamped['ok'])) { fwrite(STDERR, 'stamp: ' . ($stamped['msg'] ?? 'failed') . "\n"); exit(1); }
echo $stamped['msg'], "\n";
@unlink($srcZip);
foreach (['smack-central/sc-release.php', 'smack-central/sc-release-paths.php'] as $f) @unlink($work . '/' . $f);
@rmdir($work . '/smack-central');
@rmdir($work);
exit(0);

// ===== SNAPSMACK EOF =====
