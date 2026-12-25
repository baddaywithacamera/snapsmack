<?php
declare(strict_types=1);
/**
 * SS-2131. tag-dev refuses a development tag that does not contain master.
 *
 * v0.7.1052D was cut at 4600315ca without Github/master (10af1dce2, the
 * 0.7.1051 stable candidate) inside it. promote-stable then could not run:
 * it fast-forwards master to a candidate one commit above the dev tag, and it
 * also refuses once dev moves past the tag, so master could not be merged in
 * afterwards either. Stable 0.7.1052 was blocked behind a correct, gated tag.
 * For 0.7.1051 the merge had been made by hand (42670c147); nothing enforced it.
 *
 * Drives the real rfc_dev_tag_master_problem() against a throwaway repository
 * shaped like the real one, in both directions, and checks that tag-dev calls
 * it before the tag is created.
 *
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 */

$root = dirname(__DIR__);
require_once $root . '/tools/_build/stable-candidate-check.php';

$failures = [];
$checks = 0;
$check = static function (bool $ok, string $what) use (&$failures, &$checks): void {
    $checks++;
    echo ($ok ? 'PASS ' : 'FAIL ') . $what . "\n";
    if (!$ok) $failures[] = $what;
};

$tmp = sys_get_temp_dir() . '/snapsmack-ss2131-' . bin2hex(random_bytes(6));
mkdir($tmp, 0775, true);
$rmtree = static function (string $path) use (&$rmtree): void {
    if (!is_dir($path)) return;
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
             RecursiveIteratorIterator::CHILD_FIRST) as $item) {
        @chmod($item->getPathname(), 0777);
        $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
    }
    @rmdir($path);
};
$cwd = getcwd();
register_shutdown_function(static function () use ($tmp, $rmtree, $cwd): void { chdir($cwd); $rmtree($tmp); });
chdir($tmp);
$git = static function (array $args): string {
    [$code, $out] = rfc_git($args);
    if ($code !== 0) throw new RuntimeException('git ' . implode(' ', $args) . ': ' . $out);
    return $out;
};
$commit = static function (string $file, string $body, string $msg) use ($git, $tmp): string {
    file_put_contents($tmp . '/' . $file, $body);
    $git(['add', '-A']);
    $git(['-c', 'core.hooksPath=' . $tmp . '/no-hooks', 'commit', '-q', '-m', $msg]);
    return $git(['rev-parse', 'HEAD']);
};

// A bare repository stands in for origin ("Github"), so the refresh is real.
$remote = $tmp . '/origin.git';
$git(['init', '-q', '--bare', '--initial-branch=dev', $remote]);
$git(['init', '-q', '--initial-branch=dev']);
$git(['config', 'user.name', 'SS-2131 Test']);
$git(['config', 'user.email', 'ss2131@example.invalid']);
$git(['config', 'commit.gpgsign', 'false']);
$git(['remote', 'add', 'Github', $remote]);
$check_ = static fn (string $h = 'HEAD'): string => rfc_dev_tag_master_problem($h, 'Github');

// The 0.7.1051 shape: a dev tag, and the stable candidate one commit above it on master.
$d1051 = $commit('constants.php', "0.7.1051D\n", 'Cut 0.7.1051D');
$git(['tag', 'v0.7.1051D']);
$git(['checkout', '-q', '-b', 'master']);
$candidate = $commit('constants.php', "0.7.1051\n", 'Stable 0.7.1051 candidate');
$git(['push', '-q', 'Github', 'master']);
$git(['checkout', '-q', 'dev']);

// 1. Dev moves on WITHOUT merging master: what happened for 1052D.
$commit('constants.php', "0.7.1052D\n", 'Open 0.7.1052D');
$problem = $check_();
$check($problem !== '' && str_contains($problem, 'Merge master into dev first'),
    'a dev commit without master inside it is refused, saying to merge master first: ' . $problem);
$check(str_contains($problem, substr($candidate, 0, 9)), 'the refusal names master\'s commit');

// 2. A STALE cached master that would pass (Codex 20590): the local
//    refs/remotes/Github/master points inside dev, origin's master does not.
$git(['update-ref', 'refs/remotes/Github/master', $d1051]);
$stale = $check_();
$check($stale !== '' && str_contains($stale, substr($candidate, 0, 9)),
    'a stale cached master that is inside dev does not pass: origin\'s master is refreshed and refused: ' . $stale);
$check($git(['rev-parse', 'refs/remotes/Github/master']) === $candidate,
    'and the cached ref now holds origin\'s master');

// 3. The same dev line after merging master in: allowed.
$git(['-c', 'core.hooksPath=' . $tmp . '/no-hooks', 'merge', '-q', '--no-edit', '-s', 'ours', 'refs/remotes/Github/master']);
$check($check_() === '', 'after master is merged into dev, the tag may be cut');

// 4. Master that is an older dev commit on origin (ordinary history): allowed.
$git(['push', '-q', '--force', 'Github', $d1051 . ':refs/heads/master']);
$check($check_() === '', 'origin\'s master as an ordinary ancestor is accepted');

// 5. The refresh fails: refused, even though the cached ref would pass.
$git(['remote', 'set-url', 'Github', $tmp . '/no-such-remote.git']);
$failed = $check_();
$check($failed !== '' && str_contains($failed, 'could not refresh master'),
    'a failed refresh is refused, never read as fine: ' . $failed);
$git(['remote', 'set-url', 'Github', $remote]);

// 6. Origin has no master at all: refused.
$git(['push', '-q', 'Github', ':refs/heads/master']);
$missing = $check_();
$check($missing !== '' && str_contains($missing, 'could not refresh master'),
    'origin without a master branch is refused: ' . $missing);

// 7. tag-dev calls it before creating the tag, and fails on its answer.
$src = (string)file_get_contents($root . '/tools/release-flow.php');
$at = strpos($src, "if (\$command === 'tag-dev') {");
$end = $at === false ? false : strpos($src, "if (\$command === 'promote-stable') {", $at);
$tagDev = ($at === false || $end === false) ? '' : substr($src, $at, $end - $at);
$callAt = strpos($tagDev, "rfc_dev_tag_master_problem('HEAD', 'Github')");
$tagAt = strpos($tagDev, "rf_git(['tag', \$tag]);");
$check($callAt !== false && $tagAt !== false && $callAt < $tagAt,
    'tag-dev asks rfc_dev_tag_master_problem before it creates the tag');
$check((bool)preg_match('/\$masterProblem = rfc_dev_tag_master_problem\([^)]*\);\s*if \(\$masterProblem !== \'\'\) rf_fail\(\$masterProblem\);/', $tagDev),
    'tag-dev fails with the refusal when there is one');

if ($failures) {
    echo 'FAILED: ' . count($failures) . " of {$checks}\n";
    exit(1);
}
echo "PASS: tag-dev-refuses-without-master-regression ({$checks} checks)\n";

// ===== SNAPSMACK EOF =====
