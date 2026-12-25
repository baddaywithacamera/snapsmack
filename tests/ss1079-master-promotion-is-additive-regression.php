<?php
declare(strict_types=1);

/**
 * SS-1079: promoting a stable release only ever ADDS to master.
 *
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 *
 * Sean, 25 Dec 2026 (PM room 20644): "why would we not make changes to the
 * /master branch additive rather than destructive? that makes no sense." No
 * force push of master, now or later.
 *
 * The stable tag stays on the single-parent candidate (one commit above the
 * dev tag; tests/promote-stable-accepts-only-the-version-commit.php). master's
 * own commit is never on dev, so after a release master is not an ancestor of
 * the next candidate and pushing the candidate over it needs force. Instead
 * rfc_additive_master_commit() gives master a new commit whose parents are
 * its current commit and the candidate, with the candidate's tree, and that
 * push fast-forwards.
 *
 * Everything runs in throwaway repositories, with a bare repository standing
 * in for Github, and every push here is a plain push with no force: the
 * remote's own refusal of a non-fast-forward is what proves "additive".
 */

require_once dirname(__DIR__) . '/tools/_build/stable-candidate-check.php';

$checks = 0;
$failures = [];
function am_ok(bool $cond, string $why): void {
    global $checks, $failures;
    $checks++;
    if (!$cond) $failures[] = $why;
}
function am_run(string $dir, array $args): array {
    $cmd = 'cd ' . escapeshellarg($dir) . ' && ' . implode(' ', array_map('escapeshellarg', $args)) . ' 2>&1';
    exec($cmd, $lines, $code);
    return [$code, trim(implode("\n", $lines))];
}
function am_git(string $dir, array $args): string {
    [$code, $out] = am_run($dir, array_merge(['git'], $args));
    if ($code !== 0) {
        fwrite(STDERR, "fixture git failed in {$dir}: " . implode(' ', $args) . "\n{$out}\n");
        exit(2);
    }
    return $out;
}
function am_write(string $dir, string $rel, string $body): void {
    $path = $dir . '/' . $rel;
    @mkdir(dirname($path), 0777, true);
    file_put_contents($path, $body);
}
function am_constants(string $version): string {
    return "<?php\n// SNAPSMACK - System Constants\ndefine('SNAPSMACK_MIN_PHP', '8.3.0');\n\n"
        . "define('SNAPSMACK_VERSION', 'Alpha {$version}');\n"
        . "define('SNAPSMACK_VERSION_SHORT', '{$version}');\n"
        . "define(\"SNAPSMACK_VERSION_CODENAME\", \"FIXTURE\");\n\n// ===== SNAPSMACK EOF =====\n";
}
/** The dev cut for <version>: the version lines read <version>D, a changelog section added. */
function am_cut(string $dir, string $version): void {
    $log = is_file($dir . '/CHANGELOG.md') ? (string)file_get_contents($dir . '/CHANGELOG.md') : "# Changelog\n\n";
    am_write($dir, 'core/constants.php', am_constants($version . 'D'));
    am_write($dir, 'CHANGELOG.md', str_replace("# Changelog\n\n", "# Changelog\n\n## {$version}D - FIXTURE\n\nwork\n\n", $log));
    am_write($dir, 'work-' . $version . '.txt', "dev work for {$version}\n");
    am_git($dir, ['add', '-A']);
    am_git($dir, ['commit', '--quiet', '-m', "cut {$version}D"]);
    am_git($dir, ['tag', 'v' . $version . 'D']);
}
/** The candidate: one commit above the dev tag, version lines + an added section only. */
function am_candidate(string $dir, string $version): string {
    am_git($dir, ['switch', '--quiet', '-c', 'candidate-' . $version, 'v' . $version . 'D']);
    $log = (string)file_get_contents($dir . '/CHANGELOG.md');
    am_write($dir, 'core/constants.php', am_constants($version));
    am_write($dir, 'CHANGELOG.md', str_replace("# Changelog\n\n", "# Changelog\n\n## {$version} - FIXTURE STABLE\n\nstable\n\n", $log));
    am_git($dir, ['add', '-A']);
    am_git($dir, ['commit', '--quiet', '-m', "stable candidate {$version}"]);
    return am_git($dir, ['rev-parse', 'HEAD']);
}
/** What promote-stable does, in order, with this fixture's remote standing in for Github. */
function am_promote(string $dir, string $version): array {
    am_git($dir, ['fetch', '--quiet', '--no-tags', 'Github', '+refs/heads/master:refs/remotes/Github/master']);
    $cwd = getcwd();
    chdir($dir);
    try {
        $refusals = rfc_stable_candidate_refusals($version, 'HEAD', 'refs/heads/dev', true);
        [$target, $problem] = rfc_additive_master_commit('refs/remotes/Github/master', 'HEAD', $version);
    } finally {
        chdir($cwd);
    }
    $push = $problem === '' ? am_run($dir, ['git', 'push', '--quiet', 'Github', $target . ':refs/heads/master']) : [1, $problem];
    if ($push[0] === 0) {
        am_git($dir, ['tag', 'v' . $version]);
    }
    return ['refusals' => $refusals, 'target' => $target, 'problem' => $problem, 'push' => $push];
}
function am_cleanup(string $dir): void {
    if (DIRECTORY_SEPARATOR === '\\') {
        @exec('rmdir /s /q ' . escapeshellarg(str_replace('/', '\\', $dir)) . ' 2>nul');
    } else {
        @exec('rm -rf ' . escapeshellarg($dir));
    }
}

$root = sys_get_temp_dir() . '/ss1079-' . getmypid() . '-' . bin2hex(random_bytes(4));
$origin = $root . '/origin.git';
$dir = $root . '/work';
@mkdir($dir, 0777, true);
try {
    am_git($root, ['init', '--quiet', '--bare', 'origin.git']);
    am_git($dir, ['init', '--quiet', '--initial-branch=dev']);
    foreach ([['user.email', 'fixture@example.test'], ['user.name', 'Fixture'], ['commit.gpgsign', 'false'], ['core.autocrlf', 'false']] as [$k, $v]) {
        am_git($dir, ['config', $k, $v]);
    }
    am_git($dir, ['remote', 'add', 'Github', $origin]);
    am_write($dir, 'README.md', "fixture\n");
    am_git($dir, ['add', '-A']);
    am_git($dir, ['commit', '--quiet', '-m', 'base']);

    // Today's state: master is a stable candidate (0.7.50) that dev does not contain.
    am_cut($dir, '0.7.50');
    $old = am_candidate($dir, '0.7.50');
    am_git($dir, ['push', '--quiet', 'Github', $old . ':refs/heads/master']);
    am_git($dir, ['switch', '--quiet', 'dev']);

    // Release 1: dev moves on from v0.7.50D, never containing master's commit.
    am_cut($dir, '0.7.51');
    $c1 = am_candidate($dir, '0.7.51');
    [$ancCode] = am_run($dir, ['git', 'merge-base', '--is-ancestor', $old, $c1]);
    am_ok($ancCode !== 0, 'the fixture reproduces the problem: master is not an ancestor of the new candidate');
    [$forceless] = am_run($dir, ['git', 'push', '--quiet', '--dry-run', 'Github', $c1 . ':refs/heads/master']);
    am_ok($forceless !== 0, 'CONTROL: pushing the candidate itself to master is refused without force (the old way needed force)');

    $r1 = am_promote($dir, '0.7.51');
    am_ok($r1['refusals'] === [], 'release 1: the candidate rule is unchanged and passes: ' . implode('; ', $r1['refusals']));
    am_ok($r1['problem'] === '', 'release 1: the master commit is built: ' . $r1['problem']);
    am_ok($r1['push'][0] === 0, 'release 1: a plain push of the master commit is accepted (fast-forward): ' . $r1['push'][1]);
    $m1 = am_git($origin, ['rev-parse', 'refs/heads/master']);
    am_ok($m1 === $r1['target'], 'release 1: origin master is the new commit');
    am_ok(am_git($dir, ['rev-parse', $m1 . '^{tree}']) === am_git($dir, ['rev-parse', $c1 . '^{tree}']),
        'release 1: master\'s files are exactly the candidate\'s');
    am_ok(am_git($dir, ['rev-list', '--parents', '-n', '1', $m1]) === "{$m1} {$old} {$c1}",
        'release 1: its parents are the old master, then the candidate');
    [$keeps] = am_run($dir, ['git', 'merge-base', '--is-ancestor', $old, $m1]);
    am_ok($keeps === 0, 'release 1: nothing on master was replaced (the old master is inside the new one)');
    am_ok(am_git($dir, ['rev-parse', 'v0.7.51^{commit}']) === $c1, 'release 1: the stable tag is on the candidate, not the master commit');
    am_ok(am_git($dir, ['rev-list', '--parents', '-n', '1', 'v0.7.51']) === $c1 . ' ' . am_git($dir, ['rev-parse', 'v0.7.51D^{commit}']),
        'release 1: the tagged candidate still has exactly one parent, the dev tag');

    // Release 2: dev moves on again; the same steps must fast-forward again.
    am_git($dir, ['switch', '--quiet', 'dev']);
    am_git($dir, ['reset', '--quiet', '--hard', 'v0.7.51D']);
    am_cut($dir, '0.7.52');
    $c2 = am_candidate($dir, '0.7.52');
    $r2 = am_promote($dir, '0.7.52');
    am_ok($r2['refusals'] === [] && $r2['problem'] === '', 'release 2: candidate rule and master commit pass: '
        . implode('; ', $r2['refusals']) . $r2['problem']);
    am_ok($r2['push'][0] === 0, 'release 2: the second release in a row fast-forwards too: ' . $r2['push'][1]);
    $m2 = am_git($origin, ['rev-parse', 'refs/heads/master']);
    [$keeps2] = am_run($dir, ['git', 'merge-base', '--is-ancestor', $m1, $m2]);
    am_ok($keeps2 === 0 && am_git($dir, ['rev-parse', $m2 . '^{tree}']) === am_git($dir, ['rev-parse', $c2 . '^{tree}']),
        'release 2: release 1\'s master commit is kept, and master holds release 2\'s files');
    am_ok(am_git($dir, ['rev-list', '--parents', '-n', '1', 'v0.7.52']) === $c2 . ' ' . am_git($dir, ['rev-parse', 'v0.7.52D^{commit}']),
        'release 2: its tag is on a single-parent candidate');

    // When master is already inside the candidate, master simply moves to it.
    $cwd = getcwd();
    chdir($dir);
    [$same, $p] = rfc_additive_master_commit('v0.7.52D', 'HEAD', '0.7.52');
    [$none, $why] = rfc_additive_master_commit('refs/remotes/Github/no-such-branch', 'HEAD', '0.7.52');
    chdir($cwd);
    am_ok($p === '' && $same === $c2, 'master already inside the candidate: it moves to the candidate itself, no extra commit');
    am_ok($none === '' && str_contains($why, 'does not resolve'), 'an unreadable master refuses instead of guessing');
} finally {
    am_cleanup($root);
}

// The wiring: promote-stable pushes the built commit, never HEAD over master, never with force.
$flow = (string)file_get_contents(dirname(__DIR__) . '/tools/release-flow.php');
$promote = substr($flow, (int)strpos($flow, "if (\$command === 'promote-stable')"));
$promote = substr($promote, 0, (int)strpos($promote, "if (\$command === 'gate-note')"));
am_ok(str_contains($promote, "rfc_additive_master_commit('refs/remotes/Github/master', 'HEAD', \$version)"),
    'promote-stable builds the master commit with rfc_additive_master_commit');
am_ok(str_contains($promote, "\$master_target . ':refs/heads/master'"), 'promote-stable pushes that commit to master');
// Only the push calls matter here: the fetch's '+' refspec updates the local copy of master, not Github.
preg_match_all("/rf_git\(\['push'[^;]*;/", $promote, $pushes);
am_ok(count($pushes[0]) === 2 && !str_contains($promote, "'HEAD:master'")
    && !preg_match('/--force|-f\b|\'\+/', implode("\n", $pushes[0])),
    'promote-stable makes two plain pushes (master, then the tag), never HEAD over master, never forced: ' . implode(' | ', $pushes[0]));
am_ok(strpos($promote, 'rfc_additive_master_commit(') < strpos($promote, "rf_git(['tag', \$stable_tag])"),
    'the master commit is built and pushed before the stable tag is made');

if ($failures) {
    fwrite(STDERR, "FAIL: ss1079-master-promotion-is-additive\n");
    foreach ($failures as $f) fwrite(STDERR, '  - ' . $f . "\n");
    exit(1);
}
echo "PASS: ss1079-master-promotion-is-additive ({$checks} checks, two releases in a row against a bare remote, no force)\n";

// ===== SNAPSMACK EOF =====
