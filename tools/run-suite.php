<?php
// SNAPSMACK_EOF_HEADER: last non-empty line must be the SNAPSMACK EOF comment.
declare(strict_types=1);

/**
 * EVERYDAY SUITE RUNNER -- runs every tests/*.php file and reads
 * tests/expected-failures.json, so a clean run reads clean (PM 16269/16271).
 *
 *   php tools/run-suite.php            run the whole PHP suite
 *   php tools/run-suite.php FILTER     only files whose name contains FILTER
 *
 * WHAT IT IS NOT. It is not the release gate. tools/release-flow.php runs
 * every test and must keep failing on any red; nothing here touches it. A
 * release is never cut on the strength of an EXPECTED line.
 *
 * NOTHING IS SKIPPED. Every listed test still RUNS. A listed test is only
 * reported as EXPECTED while its own expiry condition still holds, which the
 * runner checks itself each time:
 *
 *   EXPECTED       listed, condition holds, failed           -> run stays clean
 *   STALE ENTRY    listed, condition holds, PASSED           -> run is red: delete the entry
 *   FAIL (expired) listed, condition no longer holds, failed -> run is red
 *   PASS           passed, not listed (or listed and expired)
 *   FAIL           failed, not listed
 *
 * Every entry also carries review_by, a date. After it the entry has expired
 * whatever its condition says, so no entry can sit in the file for ever.
 *
 * SNAPSMACK_MARIADB_BIN: if it is unset and the durable fixture exists (room
 * 9481), it is set for the child tests. A plain `php tests/x.php` without it
 * still fails loudly, as room 9248 ruled.
 */

require_once __DIR__ . '/_build/live-guard.php';

const RS_TIMEOUT_SECONDS = 240;
// Tests that need longer. Each was timed on its own before it was listed.
const RS_LONGER_SECONDS = [
    'calendar-starts-open-real-install-regression.php' => 1500,   // 649s, 782 checks, 1 January 2027
    'root-python-tests-regression.php' => 900,                    // 23 Python files, 309s, 1 January 2027
];
const RS_MARIADB_FIXTURE = 'C:\\snapsmack\\fixtures\\mariadb-11.4.14-winx64\\bin';

/** The kinds of expiry condition the runner knows how to check. */
function rs_condition_kinds(): array
{
    return [
        // The version in core/constants.php already has a git tag, so the
        // agreed-rules gate refuses it until the next number is opened.
        'declared-version-is-tagged',
        // `python3` is not a working interpreter (on Windows, the Store stub).
        'python3-is-not-a-real-interpreter',
        // This checkout is a git worktree that lives outside the main
        // repository's folder (SS-1897).
        'worktree-outside-main-checkout',
    ];
}

/**
 * Validate the list. Returns problems; an empty array means it is usable.
 * A malformed list is a red run, never a silently ignored one.
 */
function rs_validate_entries(array $doc, string $root): array
{
    $problems = [];
    $entries = $doc['entries'] ?? null;
    if (!is_array($entries)) {
        return ['expected-failures.json has no "entries" list'];
    }
    $seen = [];
    foreach ($entries as $i => $e) {
        $label = 'entry ' . $i;
        if (!is_array($e)) { $problems[] = "{$label} is not an object"; continue; }
        $test = (string)($e['test'] ?? '');
        $label = $test !== '' ? $test : $label;
        foreach (['test', 'reason', 'ticket', 'condition', 'review_by'] as $field) {
            if (trim((string)($e[$field] ?? '')) === '') {
                $problems[] = "{$label}: \"{$field}\" is required";
            }
        }
        if ($test !== '' && !is_file($root . '/' . $test)) {
            $problems[] = "{$label}: no such test file";
        }
        if (isset($seen[$test])) { $problems[] = "{$label}: listed twice"; }
        $seen[$test] = true;
        // SS-1917: an entry names the exact failure line(s) it excuses. On
        // 12 Dec two tests sat EXPECTED under an old reason while failing for
        // a new one (55 skin slugs in core; a hook test whose repository had
        // lost a file), because only the exit code was ever looked at.
        $excuses = $e['excuses'] ?? null;
        if (!is_array($excuses) || $excuses === []
            || array_filter($excuses, static fn($x): bool => !is_string($x) || trim($x) === '') !== []) {
            $problems[] = "{$label}: \"excuses\" must list the failure line(s) it excuses, as text found in the test's output";
        }
        $cond = (string)($e['condition'] ?? '');
        if ($cond !== '' && !in_array($cond, rs_condition_kinds(), true)) {
            $problems[] = "{$label}: unknown condition \"{$cond}\"";
        }
        $by = (string)($e['review_by'] ?? '');
        // A real calendar date, not just its shape (Muse 16284): 2027-13-99
        // matched the pattern and would have sat in the list unnoticed.
        if ($by !== '' && (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $by, $d)
                || !checkdate((int)$d[2], (int)$d[3], (int)$d[1]))) {
            $problems[] = "{$label}: review_by must be a real date, YYYY-MM-DD";
        }
    }
    return $problems;
}

/** The version core/constants.php declares, or '' if it cannot be read. */
function rs_declared_version(string $root): string
{
    $src = (string)@file_get_contents($root . '/core/constants.php');
    return preg_match("/define\\(\\s*'SNAPSMACK_VERSION_SHORT'\\s*,\\s*'([^']+)'/", $src, $m) === 1 ? $m[1] : '';
}

/**
 * Does the condition still hold? Returns [bool $holds, string $why].
 * Every probe fails CLOSED: if it cannot tell, the condition does not hold,
 * so the test is judged as an ordinary test.
 */
function rs_condition_holds(string $kind, string $root): array
{
    $git = 'git -C ' . escapeshellarg($root) . ' ';
    switch ($kind) {
        case 'declared-version-is-tagged':
            $ver = rs_declared_version($root);
            if ($ver === '') return [false, 'could not read SNAPSMACK_VERSION_SHORT'];
            $tag = trim((string)@shell_exec($git . 'tag -l ' . escapeshellarg('v' . $ver) . ' 2>' . (PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null')));
            return $tag !== ''
                ? [true, "v{$ver} is tagged; open the next number"]
                : [false, "v{$ver} is not tagged"];

        case 'python3-is-not-a-real-interpreter':
            $out = [];
            $code = 1;
            @exec('python3 -c "import sys; print(sys.version_info[0])" 2>&1', $out, $code);
            $works = $code === 0 && trim((string)end($out)) === '3';
            return $works
                ? [false, 'python3 runs a real interpreter']
                : [true, 'python3 is not a working interpreter here'];

        case 'worktree-outside-main-checkout':
            $null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
            $top = trim((string)@shell_exec($git . 'rev-parse --show-toplevel 2>' . $null));
            $common = trim((string)@shell_exec($git . 'rev-parse --path-format=absolute --git-common-dir 2>' . $null));
            if ($top === '' || $common === '') return [false, 'not a git checkout'];
            $fold = static fn(string $p): string => rtrim(strtolower(str_replace('\\', '/', $p)), '/');
            $main = $fold(dirname($common));
            $top = $fold($top);
            $inside = $top === $main || str_starts_with($top, $main . '/');
            return $inside
                ? [false, 'checkout is the main repository or inside it']
                : [true, 'worktree lives outside the main checkout'];
    }
    return [false, "unknown condition {$kind}"];
}

/**
 * Classify one result. $entry is the list entry or null; $holds says whether
 * its condition holds; $today is YYYY-MM-DD. Returns one of PASS, FAIL,
 * EXPECTED, STALE, FAIL_EXPIRED.
 */
function rs_classify(bool $passed, ?array $entry, bool $holds, string $today, ?string $output = null): string
{
    if ($entry === null) return $passed ? 'PASS' : 'FAIL';
    $live = $holds && $today <= (string)($entry['review_by'] ?? '0000-00-00');
    if (!$live) return $passed ? 'PASS' : 'FAIL_EXPIRED';
    if ($passed) return 'STALE';
    // A listed failure is EXPECTED only if it fails for the listed reason and
    // for nothing else (SS-1917). Without the output there is nothing to
    // compare, so it cannot be excused.
    if ($output === null) return 'FAIL_UNEXCUSED';
    [$unexcused, $missing] = rs_excuse_check($output, (array)($entry['excuses'] ?? []));
    if ($unexcused !== []) return 'FAIL_UNEXCUSED';
    if ($missing !== []) return 'STALE';
    return 'EXPECTED';
}

/**
 * The lines of a test's output that state a failure: a bullet ("  - ...")
 * or a FAIL line ("FAIL ...", "  FAIL  ..."). Headers that only announce
 * failures ("... FAILED:", "FAILED (2):") are not reasons and are skipped.
 */
function rs_failure_lines(string $output): array
{
    $out = [];
    foreach (preg_split('/\R/', $output) ?: [] as $line) {
        if (preg_match('/^\s*-\s+\S/', $line) || preg_match('/^\s*FAIL\s+\S/', $line)) $out[] = trim($line);
    }
    return $out;
}

/**
 * [unexcused failure lines, excuses that matched nothing]. A failing test
 * that prints no recognisable failure line has one unexcused line, its
 * missing explanation, so an unreadable failure is never excused.
 */
function rs_excuse_check(string $output, array $excuses): array
{
    $lines = rs_failure_lines($output);
    if ($lines === []) return [['(the test failed without a readable failure line)'], []];
    $unexcused = array_values(array_filter($lines, static function (string $l) use ($excuses): bool {
        foreach ($excuses as $x) if (is_string($x) && $x !== '' && str_contains($l, $x)) return false;
        return true;
    }));
    $missing = array_values(array_filter($excuses, static function ($x) use ($lines): bool {
        foreach ($lines as $l) if (is_string($x) && str_contains($l, $x)) return false;
        return true;
    }));
    return [$unexcused, $missing];
}

/** Run one test file with a hard time limit. Returns [exitCode, timedOut, output]. */
function rs_run_test(string $root, string $file): array
{
    $null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
    // The output is kept (stdout and stderr together, in a temp file so a
    // chatty test cannot fill a pipe) because an expected failure is now
    // judged by what the test SAYS failed, not only by its exit code.
    $log = tempnam(sys_get_temp_dir(), 'ss-suite-');
    // Let children inherit even empty values. On Windows, PHP drops them
    // when it builds a new environment block from an explicit array.
    $proc = proc_open(
        [PHP_BINARY, $file],
        [0 => ['file', $null, 'r'], 1 => ['file', $log, 'w'], 2 => ['file', $log, 'a']],
        $pipes, $root, null
    );
    $read = static function () use ($log): string { $o = (string)@file_get_contents($log); @unlink($log); return $o; };
    if (!is_resource($proc)) return [127, false, $read()];
    $deadline = microtime(true) + (RS_LONGER_SECONDS[basename($file)] ?? RS_TIMEOUT_SECONDS);
    while (true) {
        $st = proc_get_status($proc);
        if (!$st['running']) { proc_close($proc); return [(int)$st['exitcode'], false, $read()]; }
        if (microtime(true) > $deadline) {
            proc_terminate($proc);
            proc_close($proc);
            return [124, true, $read()];
        }
        usleep(50000);
    }
}

function rs_main(array $argv): int
{
    $root = dirname(__DIR__);
    $filter = (string)($argv[1] ?? '');

    $listPath = $root . '/tests/expected-failures.json';
    $doc = json_decode((string)@file_get_contents($listPath), true);
    if (!is_array($doc)) {
        fwrite(STDERR, "FAIL: tests/expected-failures.json is missing or not JSON.\n");
        return 1;
    }
    $problems = rs_validate_entries($doc, $root);
    if ($problems !== []) {
        fwrite(STDERR, "FAIL: tests/expected-failures.json is not usable:\n  - " . implode("\n  - ", $problems) . "\n");
        return 1;
    }
    $byTest = [];
    foreach ($doc['entries'] as $e) { $byTest[$e['test']] = $e; }

    if (trim((string)getenv('SNAPSMACK_MARIADB_BIN')) === '' && is_dir(RS_MARIADB_FIXTURE)) {
        if (!putenv('SNAPSMACK_MARIADB_BIN=' . RS_MARIADB_FIXTURE)) {
            fwrite(STDERR, "FAIL: could not set SNAPSMACK_MARIADB_BIN for the test subprocesses.\n");
            return 1;
        }
        echo "SNAPSMACK_MARIADB_BIN set to the durable fixture for this run.\n";
    }

    $guard = lg_start();
    $reached = [];
    $files = glob($root . '/tests/*.php') ?: [];
    sort($files);
    $today = date('Y-m-d');
    $conditionCache = [];
    $tally = ['PASS' => 0, 'FAIL' => 0, 'EXPECTED' => 0, 'STALE' => 0, 'FAIL_EXPIRED' => 0, 'FAIL_UNEXCUSED' => 0];
    $lines = [];
    foreach ($files as $path) {
        $rel = 'tests/' . basename($path);
        if ($filter !== '' && !str_contains($rel, $filter)) continue;
        [$code, $timedOut, $output] = rs_run_test($root, $path);
        if ($hosts = lg_hits($guard)) $reached[$rel] = $hosts;
        $entry = $byTest[$rel] ?? null;
        $holds = false; $why = '';
        if ($entry !== null) {
            $kind = $entry['condition'];
            $conditionCache[$kind] ??= rs_condition_holds($kind, $root);
            [$holds, $why] = $conditionCache[$kind];
        }
        $class = rs_classify($code === 0, $entry, $holds, $today, $output);
        $tally[$class]++;
        $note = $timedOut ? ' (timed out after ' . (RS_LONGER_SECONDS[basename($rel)] ?? RS_TIMEOUT_SECONDS) . 's)' : '';
        switch ($class) {
            case 'FAIL':
                $lines[] = "FAIL      {$rel}{$note}"; break;
            case 'EXPECTED':
                $lines[] = "EXPECTED  {$rel} -- {$entry['reason']} [{$entry['ticket']}; {$why}; review by {$entry['review_by']}]"; break;
            case 'STALE':
                $lines[] = $code === 0
                    ? "STALE     {$rel} passes while listed as expected -- delete its entry from tests/expected-failures.json"
                    : "STALE     {$rel} no longer prints the failure its entry excuses -- update or delete the entry";
                break;
            case 'FAIL_UNEXCUSED':
                [$unexcused] = rs_excuse_check($output, (array)($entry['excuses'] ?? []));
                $lines[] = "FAIL      {$rel}{$note} -- listed as expected, but ALSO fails for a reason its entry does not excuse:";
                foreach (array_slice($unexcused, 0, 5) as $u) $lines[] = "            {$u}";
                break;
            case 'FAIL_EXPIRED':
                $expiredWhy = $holds ? "review_by {$entry['review_by']} has passed" : $why;
                $lines[] = "FAIL      {$rel}{$note} -- its expected-failure entry has EXPIRED ({$expiredWhy})"; break;
        }
    }

    lg_stop($guard);
    foreach ($lines as $line) echo $line . "\n";
    foreach ($reached as $rel => $hosts) echo "REFUSED   {$rel} asked for " . implode(', ', $hosts) . "\n";
    $ran = array_sum($tally);
    $red = $tally['FAIL'] + $tally['STALE'] + $tally['FAIL_EXPIRED'] + $tally['FAIL_UNEXCUSED'];
    echo "\n{$ran} run: {$tally['PASS']} PASS, {$tally['EXPECTED']} EXPECTED, "
        . ($tally['FAIL'] + $tally['FAIL_EXPIRED'] + $tally['FAIL_UNEXCUSED']) . " FAIL, {$tally['STALE']} STALE ENTRY.\n";
    echo $red === 0 ? "CLEAN: nothing failed that is not listed with a live reason.\n"
                    : "RED: {$red} to look at.\n";
    return $red === 0 ? 0 : 1;
}

if (PHP_SAPI === 'cli' && isset($argv[0]) && realpath($argv[0]) === __FILE__) {
    exit(rs_main($argv));
}

// ===== SNAPSMACK EOF =====
