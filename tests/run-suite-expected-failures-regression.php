<?php
// SNAPSMACK_EOF_HEADER: last non-empty line must be the SNAPSMACK EOF comment.
declare(strict_types=1);

/**
 * tools/run-suite.php reads tests/expected-failures.json (PM 16271). This
 * holds the rules that make that list safe: nothing skipped, every entry
 * expires, a passing listed test turns the run red, and the release gate
 * never reads the list.
 *
 * It CALLS the runner's functions and runs the runner on a real temporary
 * checkout; it does not grep for their shape.
 */

$root = dirname(__DIR__);
require_once $root . '/tools/run-suite.php';   // defines functions; runs nothing on include

$pass = 0; $fail = 0;
function rsx(bool $ok, string $what): void {
    global $pass, $fail;
    if ($ok) { $pass++; echo "  ok    {$what}\n"; }
    else     { $fail++; echo "  FAIL  {$what}\n"; }
}

echo "Classification\n";
$e = ['review_by' => '2027-01-08', 'excuses' => ['the known reason']];
$known = "GATE FAILED:\n  - the known reason, in full\n";
rsx(rs_classify(true, null, false, '2026-12-11') === 'PASS', 'an unlisted pass is PASS');
rsx(rs_classify(false, null, false, '2026-12-11') === 'FAIL', 'an unlisted failure is FAIL');
rsx(rs_classify(false, $e, true, '2026-12-11', $known) === 'EXPECTED', 'a listed failure with a live condition, failing for its listed reason, is EXPECTED');
rsx(rs_classify(true, $e, true, '2026-12-11') === 'STALE', 'a listed test that PASSES is STALE, not quietly fine');
rsx(rs_classify(false, $e, false, '2026-12-11') === 'FAIL_EXPIRED', 'once the condition stops holding, the failure is red again');
rsx(rs_classify(false, $e, true, '2027-01-09') === 'FAIL_EXPIRED', 'after review_by, the failure is red again even if the condition holds');
rsx(rs_classify(false, $e, true, '2027-01-08', $known) === 'EXPECTED', 'review_by itself is still inside the window');
// SS-1917: the reason, not only the exit code. 12 Dec: agreed-rules-gate sat
// EXPECTED for its version line while it ALSO failed on 55 skin slugs.
rsx(rs_classify(false, $e, true, '2026-12-11', $known . "  - CMS core now names 55 skin slugs, budget 54\n") === 'FAIL_UNEXCUSED',
    'a listed test that ALSO fails for another reason is red');
rsx(rs_classify(false, $e, true, '2026-12-11', "  - something else entirely\n") === 'FAIL_UNEXCUSED',
    'a listed test failing only for another reason is red');
rsx(rs_classify(false, $e, true, '2026-12-11', "Fatal error: nothing useful\n") === 'FAIL_UNEXCUSED',
    'a failure with no readable failure line cannot be excused');
rsx(rs_classify(false, $e, true, '2026-12-11') === 'FAIL_UNEXCUSED', 'with no output to read, a listed failure is not excused');
$two = ['review_by' => '2027-01-08', 'excuses' => ['the known reason', 'a second known reason']];
rsx(rs_classify(false, $two, true, '2026-12-11', $known) === 'STALE',
    'an excused line that no longer appears makes the entry STALE');
// PM 16985: a line the test prints only in some states may be marked absent-ok.
$opt = $two + ['may_be_absent' => ['a second known reason']];
rsx(rs_classify(false, $opt, true, '2026-12-11', $known) === 'EXPECTED',
    'an excuse marked may_be_absent does not make the entry STALE when its line is missing');
rsx(rs_classify(false, $opt, true, '2026-12-11', $known . "  - a second known reason, now printed\n") === 'EXPECTED',
    'an excuse marked may_be_absent still excuses its line when it does appear');
rsx(rs_classify(false, $opt, true, '2026-12-11', "  - a second known reason only\n") === 'STALE',
    'a REQUIRED excuse that no longer appears still makes the entry STALE');
rsx(rs_classify(false, $opt, true, '2026-12-11', $known . "  - something new\n") === 'FAIL_UNEXCUSED',
    'may_be_absent never excuses a line that no excuse names');
rsx(rs_classify(false, $e, true, '2026-12-11', "FAIL the known reason, as a FAIL line\n") === 'EXPECTED',
    'FAIL lines are read as well as bullets');
rsx(rs_classify(true, $e, false, '2026-12-11') === 'PASS', 'an expired entry whose test passes is PASS');

echo "\nThe list is validated, never silently ignored\n";
$tmpRoot = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ss-runsuite-' . bin2hex(random_bytes(5));
mkdir($tmpRoot . '/tests', 0777, true);
mkdir($tmpRoot . '/tools', 0777, true);
mkdir($tmpRoot . '/core', 0777, true);
file_put_contents($tmpRoot . '/tests/a.php', "<?php exit(0);\n");
$good = ['test' => 'tests/a.php', 'reason' => 'r', 'ticket' => 't', 'condition' => 'declared-version-is-tagged', 'review_by' => '2027-01-08', 'excuses' => ['r']];
rsx(rs_validate_entries(['entries' => [$good]], $tmpRoot) === [], 'a complete entry is accepted');
foreach (['reason', 'ticket', 'condition', 'review_by'] as $field) {
    $bad = $good; unset($bad[$field]);
    rsx(rs_validate_entries(['entries' => [$bad]], $tmpRoot) !== [], "an entry without {$field} is refused");
}
rsx(rs_validate_entries(['entries' => [array_merge($good, ['condition' => 'always'])]], $tmpRoot) !== [],
    'an unknown condition (such as "always") is refused');
rsx(rs_validate_entries(['entries' => [array_merge($good, ['test' => 'tests/missing.php'])]], $tmpRoot) !== [],
    'an entry naming a test that does not exist is refused');
rsx(rs_validate_entries(['entries' => [$good, $good]], $tmpRoot) !== [], 'a test listed twice is refused');
foreach ([[], ['not one of its excuses'], [3], 'a string'] as $badOpt) {
    rsx(rs_validate_entries(['entries' => [array_merge($good, ['may_be_absent' => $badOpt])]], $tmpRoot) !== [],
        'may_be_absent ' . json_encode($badOpt) . ' is refused');
}
rsx(rs_validate_entries(['entries' => [array_merge($good, ['may_be_absent' => $good['excuses']])]], $tmpRoot) !== [],
    'may_be_absent covering every excuse is refused: one must stay required');
rsx(rs_validate_entries(['entries' => [array_merge($good, ['excuses' => array_merge($good['excuses'], ['only sometimes']),
        'may_be_absent' => ['only sometimes']])]], $tmpRoot) === [],
    'may_be_absent naming one of several excuses is accepted');
foreach ([null, [], [''], [3]] as $badEx) {
    rsx(rs_validate_entries(['entries' => [array_merge($good, ['excuses' => $badEx])]], $tmpRoot) !== [],
        'an entry whose excuses are ' . json_encode($badEx) . ' is refused');
}
rsx(rs_validate_entries(['entries' => [array_merge($good, ['review_by' => 'soon'])]], $tmpRoot) !== [],
    'review_by must be a date');
foreach (['2027-13-01', '2027-02-30', '2027-00-10', '2027-01-32'] as $notADate) {
    rsx(rs_validate_entries(['entries' => [array_merge($good, ['review_by' => $notADate])]], $tmpRoot) !== [],
        "review_by {$notADate} is refused: it has the shape of a date but is not one");
}
rsx(rs_validate_entries(['entries' => [array_merge($good, ['review_by' => '2028-02-29'])]], $tmpRoot) === [],
    'a real leap day (2028-02-29) is accepted');
rsx(rs_validate_entries([], $tmpRoot) !== [], 'a file with no entries list is refused');

echo "\nThe shipped list is valid and every entry is live work\n";
$shipped = json_decode((string)file_get_contents($root . '/tests/expected-failures.json'), true);
rsx(is_array($shipped) && rs_validate_entries($shipped, $root) === [], 'tests/expected-failures.json validates');
rsx(count($shipped['entries'] ?? []) <= 3, 'it lists at most the three approved by PM 16271 (count may only shrink)');

echo "\nThe version condition reads the real constant and the real tags\n";
file_put_contents($tmpRoot . '/core/constants.php', "<?php\ndefine('SNAPSMACK_VERSION_SHORT', '9.9.9X');\n");
$q = static fn(string $c): string => (string)shell_exec('git -C ' . escapeshellarg($tmpRoot) . ' ' . $c . ' 2>&1');
$q('init -q');
$q('-c user.name=t -c user.email=t@t add -A');
$q('-c user.name=t -c user.email=t@t commit -q -m init');
[$holds] = rs_condition_holds('declared-version-is-tagged', $tmpRoot);
rsx($holds === false, 'an untagged declared version does not hold the entry open');
$q('tag v9.9.9X');
[$holds] = rs_condition_holds('declared-version-is-tagged', $tmpRoot);
rsx($holds === true, 'a tagged declared version holds it open');
[$holds] = rs_condition_holds('worktree-outside-main-checkout', $tmpRoot);
rsx($holds === false, 'a plain repository is not a worktree outside the main checkout');
[$holds, $why] = rs_condition_holds('no-such-kind', $tmpRoot);
rsx($holds === false, 'an unknown condition fails closed');

echo "\nEnd to end: the runner on a temporary checkout\n";
copy($root . '/tools/run-suite.php', $tmpRoot . '/tools/run-suite.php');
file_put_contents($tmpRoot . '/tests/b.php', "<?php echo \"  - known failure\\n\"; exit(1);\n");
file_put_contents($tmpRoot . '/tests/c.php', "<?php echo \"  - known failure\\n  - a new failure\\n\"; exit(1);\n");
$runSuite = static function (array $entries) use ($tmpRoot): array {
    file_put_contents($tmpRoot . '/tests/expected-failures.json', json_encode(['entries' => $entries]));
    $out = [];
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($tmpRoot . '/tools/run-suite.php') . ' 2>&1', $out, $code);
    return [$code, implode("\n", $out)];
};
$bEntry = ['test' => 'tests/b.php', 'reason' => 'known', 'ticket' => 'SS-0', 'condition' => 'declared-version-is-tagged', 'review_by' => '2099-01-01', 'excuses' => ['known failure']];
[$code, $out] = $runSuite([]);
rsx($code === 1 && str_contains($out, 'FAIL      tests/b.php'), 'an unlisted failure makes the run red');
[$code, $out] = $runSuite([$bEntry, array_merge($bEntry, ['test' => 'tests/c.php'])]);
rsx($code === 1 && str_contains($out, 'FAIL      tests/c.php -- listed as expected, but ALSO fails') && str_contains($out, '- a new failure'),
    'a listed test with a NEW failure line makes the run red and names that line (SS-1917)');
unlink($tmpRoot . '/tests/c.php');
[$code, $out] = $runSuite([$bEntry]);
rsx($code === 0 && str_contains($out, 'EXPECTED  tests/b.php -- known') && str_contains($out, 'CLEAN'),
    'listed with a live condition, the run is CLEAN and the line says EXPECTED with its reason');
rsx(str_contains($out, '2 run:'), 'the listed test still RAN: nothing is skipped');
$q('tag -d v9.9.9X');
[$code, $out] = $runSuite([$bEntry]);
rsx($code === 1 && str_contains($out, 'EXPIRED'), 'once the version is untagged, the same failure is red and says EXPIRED');
$q('tag v9.9.9X');
[$code, $out] = $runSuite([array_merge($bEntry, ['test' => 'tests/a.php'])]);
rsx($code === 1 && str_contains($out, 'STALE     tests/a.php'), 'a listed test that passes makes the run red until its entry is deleted');
[$code, $out] = $runSuite([array_merge($bEntry, ['condition' => 'always'])]);
rsx($code === 1 && str_contains($out, 'not usable'), 'a malformed list makes the run red');

echo "\nThe release gate never reads the list\n";
$flow = (string)file_get_contents($root . '/tools/release-flow.php');
rsx(!str_contains($flow, 'expected' . '-failures'), 'tools/release-flow.php does not mention the expected-failures list');

// tidy the temporary checkout
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tmpRoot, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
foreach ($it as $f) { @chmod($f->getPathname(), 0777); $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname()); }
@rmdir($tmpRoot);

echo "\n{$pass} passed, {$fail} failed\n";
exit($fail === 0 ? 0 : 1);

// ===== SNAPSMACK EOF =====
