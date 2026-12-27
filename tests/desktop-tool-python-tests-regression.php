<?php
declare(strict_types=1);

// SNAPSMACK_EOF_HEADER
// Last non-empty line must be: // ===== SNAPSMACK EOF =====

/**
 * SS-2135: every desktop tool's own Python tests, run with the rest.
 *
 * INSTANT REPLAY and KEYS PLEASE could not open their windows from source from
 * commit c55bcec94 (24 November 2026) onward. Their own pytest folders said so
 * the whole time, but nothing ran them: the PHP suite ran PROX VOX's Python
 * tests and no other tool's. This file runs the rest.
 *
 * The folders are FOUND, not listed: every tools/<tool>/tests with a test_*.py
 * in it. A list typed out here would go stale the day somebody adds a tool,
 * and that tool's tests would sit outside the suite exactly as these two did.
 * The only list here is the one below, of folders deliberately left out, each
 * with its reason.
 *
 * Each tool runs in its own folder with its own conftest.py (which keeps
 * pytest's scratch inside tools/<tool>/build, see
 * tests/tool-test-dirs-keep-pytest-scratch-regression.php), its own folder on
 * PYTHONPATH, and Qt told to draw offscreen so no window opens.
 *
 * Nothing is skipped to make this go green. A tool whose tests cannot even be
 * collected is a FAIL, named, with its output. Where no Python with pytest is
 * found at all, this says NOT CHECKED and FAILS (Muse, room 21808): unlike the
 * PROX VOX runner it stands for 23 tools, and must not pass having run none.
 *
 * Python: SNAPSMACK_TOOL_PYTHON, then SNAPSMACK_PROXVOX_PYTHON, then the usual
 * places. Run one tool only with --tool=<folder name>.
 *
 * It is slow: about 25 minutes on 25 December 2026, most of it COLD SNAP
 * (about 13 minutes) and PROTECT THE PACKAGE (about 4). Nothing is cut to make
 * it quicker.
 */
$root = dirname(__DIR__);

// Left out on purpose. Anything not here and holding a test_*.py runs.
$excluded = [
    // Has its own runner, tests/proxvox-python-tests-regression.php, which also
    // puts Git's bash and ssh-keygen on the path for its server-script tests.
    // Running it twice would only double the time.
    'proxvox' => 'run by tests/proxvox-python-tests-regression.php',
];

// KNOWN FAILURES, by test, each with the ticket that owns it (PM room 21770).
// These are never skipped: the tests still run, and every run prints each one
// as KNOWN FAIL with its ticket. A tool whose ONLY failures are listed here
// does not fail the suite. Any other failure in that tool, a run that does not
// finish normally, or a crash still fails it. A listed test that now passes is
// a FAIL (Muse, room 21808), so its entry comes out in the change that fixes
// it and can never excuse a later regression of the same test. Parameters are
// ignored: an entry covers every parameter of that test function.
$knownFailures = [
    'hub' => [
        'tests/test_driveby_inert_tile.py::test_driveby_tile_looks_normal_and_click_is_noop'
            => 'SS-2135: whether DRIVE BY is a live tile is held for Sean (PM 20770)',
    ],
];

$only = null;
foreach ($argv as $arg) {
    if (str_starts_with($arg, '--tool=')) $only = substr($arg, 7);
}

$candidates = array_filter(array_unique(array_merge(
    [(string)getenv('SNAPSMACK_TOOL_PYTHON'), (string)getenv('SNAPSMACK_PROXVOX_PYTHON')],
    PHP_OS_FAMILY === 'Windows'
        ? [getenv('LOCALAPPDATA') . '\\Programs\\Python\\Python310\\python.exe', 'py', 'python']
        : ['python3', 'python']
)));
$python = null;
foreach ($candidates as $candidate) {
    $probe = [];
    exec(escapeshellarg($candidate) . ' -c "import pytest" 2>&1', $probe, $code);
    if ($code === 0) { $python = $candidate; break; }
}
if ($python === null) {
    // Muse, room 21808: with 23 tools behind it, a green result that ran none of
    // them is a silent pass. So this is a FAIL, still saying NOT CHECKED.
    echo "FAIL (NOT CHECKED): no Python with pytest was found, so no desktop tool's tests ran.\n"
       . "Set SNAPSMACK_TOOL_PYTHON to a Python that has pytest and the tools' requirements.\n";
    exit(1);
}

$tools = [];
foreach (glob($root . '/tools/*/tests', GLOB_ONLYDIR) ?: [] as $dir) {
    if (!glob($dir . '/test_*.py')) continue;
    $tools[] = basename(dirname($dir));
}
sort($tools);

// A discovery that finds almost nothing is broken discovery, not a clean run.
// 23 tools had Python tests when this was written (SS-2135, 25 December 2026);
// 22 of them run here, PROX VOX being left out below.
if ($only === null && count($tools) < 20) {
    echo "FAIL: found only " . count($tools) . " tools/*/tests folders with test_*.py; expected at least 20.\n";
    exit(1);
}
if ($only !== null && !in_array($only, $tools, true)) {
    echo "FAIL: --tool={$only} is not a tools/*/tests folder with test_*.py in it.\n";
    exit(1);
}

// A TEST THAT HANGS MUST NOT HANG THE SUITE. On 25 December 2026 SMACK UP YOUR
// BACKUP's tests waited forever on a dialog no test answers (a leftover
// interrupted batch job in this machine's own folder), and an exec() here would
// have waited with them. So pytest is told to print where a test is stuck once
// it has run for STUCK seconds, this file stops that tool's run the moment it
// does, and a whole tool is stopped after LIMIT seconds whatever happens. Both
// are a FAIL with the tool named, never a skip. The slowest single test measured
// then took well under STUCK; the slowest tool, COLD SNAP, about 13 minutes.
$stuck = (int)(getenv('SNAPSMACK_TOOL_TEST_STUCK') ?: 300);
$limit = (int)(getenv('SNAPSMACK_TOOL_TEST_LIMIT') ?: 1800);

$started = microtime(true);
$failed = [];
$knownCount = 0;
$ran = 0;
foreach ($tools as $tool) {
    if ($only !== null && $tool !== $only) continue;
    if (isset($excluded[$tool])) {
        echo "LEFT OUT: {$tool}: {$excluded[$tool]}\n";
        continue;
    }
    $dir = $root . '/tools/' . $tool;
    // The output goes to a file inside the tool's own gitignored build folder:
    // reading a pipe cannot be given a time limit on Windows, polling a file can.
    if (!is_dir($dir . '/build')) mkdir($dir . '/build', 0775, true);
    $log = $dir . '/build/_suite_pytest.log';
    $env = array_merge(getenv(), [
        'PYTHONPATH' => $dir,
        'PYTHONUTF8' => '1',
        'QT_QPA_PLATFORM' => 'offscreen',
    ]);
    $t0 = microtime(true);
    $proc = proc_open(
        [$python, '-m', 'pytest', '-q', '-rfE', '-p', 'no:cacheprovider', '-o', "faulthandler_timeout={$stuck}", 'tests'],
        [0 => ['pipe', 'r'], 1 => ['file', $log, 'w'], 2 => ['redirect', 1]],
        $pipes, $dir, $env
    );
    if (!is_resource($proc)) {
        echo "FAIL: {$tool}: pytest could not be started\n";
        $failed[] = $tool;
        continue;
    }
    fclose($pipes[0]);
    $stopped = '';
    while (true) {
        $status = proc_get_status($proc);
        if (!$status['running']) { $code = (int)$status['exitcode']; break; }
        usleep(250000);
        $elapsed = microtime(true) - $t0;
        $hung = str_contains((string)@file_get_contents($log), 'Timeout (0:');
        if ($hung || $elapsed > $limit) {
            $stopped = $hung ? "a test ran past {$stuck} s and was stopped; the stack above says where"
                             : sprintf('the whole run passed %d s and was stopped', $limit);
            if (PHP_OS_FAMILY === 'Windows') {
                exec('taskkill /T /F /PID ' . (int)$status['pid'] . ' 2>NUL');
            } else {
                proc_terminate($proc, 9);
            }
            $code = -1;
            break;
        }
    }
    proc_close($proc);
    $ran++;
    $seconds = microtime(true) - $t0;
    $out = preg_split('/\r?\n/', rtrim((string)@file_get_contents($log)));
    if ($stopped !== '') {
        // The stack faulthandler printed is what says where the test is stuck.
        $at = 0;
        foreach ($out as $i => $line) if (str_contains($line, 'Timeout (0:')) { $at = $i; break; }
        $stack = array_values(array_filter(array_slice($out, $at, 60),
            fn($l) => !str_contains($l, 'site-packages') && !str_contains($l, '\\lib\\')));
        echo "---- {$tool}: where it stopped ----\n", implode("\n", $stack), "\n";
        printf("FAIL: %s: %s (%.0f s)\n", $tool, $stopped, $seconds);
        $failed[] = $tool;
        continue;
    }
    $summary = '';
    foreach ($out as $line) {
        if (preg_match('/\d+ (passed|failed|errors?)\b|no tests ran/', $line)) $summary = trim($line, " =");
    }
    $known = $knownFailures[$tool] ?? [];
    if ($code === 0 && $known === []) {
        printf("PASS: %s: %s (%.0f s)\n", $tool, $summary, $seconds);
        continue;
    }
    if ($code === 0) {
        printf("FAIL: %s: every test passed, but it has KNOWN FAIL entries that are now stale; %s (%.0f s)\n", $tool, $summary, $seconds);
        foreach ($known as $id => $why) echo "      KNOWN FAIL NOW PASSES, remove its entry: {$id} ({$why})\n";
        $failed[] = $tool;
        continue;
    }
    // pytest's exit codes: 1 tests failed, 2 interrupted (usually a test file
    // that will not import), 3 internal error, 4 usage, 5 nothing collected.
    $why = [1 => 'tests failed', 2 => 'run interrupted, usually a test file that will not import',
            3 => 'pytest internal error, usually a test file that exits or crashes while being collected',
            4 => 'pytest usage error', 5 => 'no tests were collected'][$code] ?? "exit code {$code}";
    $names = [];
    foreach ($out as $line) {
        if (preg_match('/^(FAILED|ERROR) (\S+)/', $line, $m)) $names[] = "{$m[1]} {$m[2]}";
    }
    // Only tests that FAILED, all of them listed above, and a normal "tests
    // failed" ending make a tool's run a known failure. An ERROR line, an
    // unlisted test, or any other ending is a real FAIL.
    $failedIds = [];
    $onlyKnown = $code === 1 && $names !== [];
    foreach ($names as $name) {
        [$kind, $id] = explode(' ', $name, 2);
        $id = preg_replace('/\[.*$/', '', $id);
        $failedIds[$id] = true;
        if ($kind !== 'FAILED' || !isset($known[$id])) $onlyKnown = false;
    }
    $stale = array_diff_key($known, $failedIds);
    if ($onlyKnown && $stale === []) {
        printf("PASS: %s: only known failures; %s (%.0f s)\n", $tool, $summary !== '' ? $summary : 'no summary line', $seconds);
        foreach ($known as $id => $why) echo "      KNOWN FAIL {$id} -- {$why}\n";
        $knownCount += count($failedIds);
        continue;
    }
    if ($onlyKnown) {
        printf("FAIL: %s: only known failures, but some KNOWN FAIL entries are now stale; %s (%.0f s)\n", $tool, $summary !== '' ? $summary : 'no summary line', $seconds);
        foreach ($known as $id => $why) {
            echo isset($failedIds[$id])
                ? "      KNOWN FAIL {$id} -- {$why}\n"
                : "      KNOWN FAIL NOW PASSES, remove its entry: {$id} ({$why})\n";
        }
        $failed[] = $tool;
        continue;
    }
    echo "---- {$tool}: last lines of its pytest output ----\n";
    echo implode("\n", array_slice($out, -25)), "\n";
    printf("FAIL: %s: %s; %s (%.0f s)\n", $tool, $why, $summary !== '' ? $summary : 'no summary line', $seconds);
    foreach ($names as $name) {
        [, $id] = explode(' ', $name, 2);
        $id = preg_replace('/\[.*$/', '', $id);
        echo isset($known[$id]) && str_starts_with($name, 'FAILED ')
            ? "      {$name} -- KNOWN FAIL, {$known[$id]}\n"
            : "      {$name}\n";
    }
    $failed[] = $tool;
}

$total = microtime(true) - $started;
if ($failed) {
    printf("FAIL: %d of %d desktop tools' tests failed: %s (%.0f s in all)\n",
        count($failed), $ran, implode(', ', $failed), $total);
    exit(1);
}
printf("PASS: all %d desktop tools' tests passed%s (%.0f s in all)\n", $ran,
    $knownCount ? ", apart from {$knownCount} KNOWN FAIL test(s) listed above with their tickets" : '', $total);

// ===== SNAPSMACK EOF =====
