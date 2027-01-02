<?php
declare(strict_types=1);
// SNAPSMACK_EOF_HEADER
// Last non-empty line must be: // ===== SNAPSMACK EOF =====
/**
 * Join the two checked sets into the one folder GitHub Pages serves:
 *
 *   php tools/_build/join-github-site.php SITE SET
 *
 * SITE  what render-snapsmack-ca-static.php built (the pages)
 * SET   what collect-release-files.php --packages-aside collected (update files)
 *
 * SET is copied into SITE. A GitHub repository has one Pages site, so both go
 * out together. The Cloudflare Pages files in SITE do nothing on GitHub and are
 * removed; both lists of redirects become router-redirects.txt, which
 * tools/_build/pages/github-router.js reads. It publishes nothing.
 *
 * Exit 1, changing nothing, when either folder is not a finished build or both
 * hold the same file.
 */

/** @return list<string> files under $dir, relative, with forward slashes */
function jgs_files(string $dir): array {
    $out = [];
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) $out[] = str_replace('\\', '/', substr($f->getPathname(), strlen($dir) + 1));
    sort($out);
    return $out;
}

$stop = static function (string $why): never { fwrite(STDERR, "REFUSED: {$why}\n"); exit(1); };
[$site, $set] = [rtrim($argv[1] ?? '', '/\\'), rtrim($argv[2] ?? '', '/\\')];
if (!is_file("$site/.snapsmack-pages-build") || !is_file("$site/_redirects") || !is_file("$site/index.php")) $stop("{$site} is not a finished site build");
if (!is_file("$set/releases/set.json") || !is_file("$set/_redirects")) $stop("{$set} is not a finished set of update files");

$add = array_values(array_diff(jgs_files($set), ['_redirects']));
$both = array_filter($add, static fn(string $f): bool => file_exists("$site/$f"));
if ($both) $stop('both folders hold ' . implode(', ', $both));

$lines = file_get_contents("$site/_redirects") . file_get_contents("$set/_redirects");
foreach ($add as $f) {
    if (!is_dir(dirname("$site/$f"))) mkdir(dirname("$site/$f"), 0777, true);
    if (!copy("$set/$f", "$site/$f")) $stop("cannot copy {$f}");
}
$moved = preg_grep('~ 30[12]$~', explode("\n", $lines));   // "/ /index.php 200" is the router's own rule
file_put_contents("$site/router-redirects.txt", implode("\n", $moved) . "\n");
foreach (['_redirects', '_headers', '_routes.json', '_worker.js'] as $f) @unlink("$site/$f");

$all = jgs_files($site);
printf("joined: %d files, %.1f MiB (GitHub Pages allows 1 GB), %d redirects\n", count($all),
    array_sum(array_map(static fn(string $f): int => filesize("$site/$f"), $all)) / 1048576, count($moved));
// ===== SNAPSMACK EOF =====
