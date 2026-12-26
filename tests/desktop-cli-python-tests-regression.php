<?php
declare(strict_types=1);

// SNAPSMACK_EOF_HEADER
// Last non-empty line must be: // ===== SNAPSMACK EOF =====

/**
 * SS-2139. The desktop command lines' own Python test, run with the rest.
 *
 * tests/test_desktop_cli.py drives the command lines of GYSS, SNAP SLAPPER,
 * SYBU, COLD SNAP, SHOTS FIRED, SUYB and SMACKPRESS through the shared runner
 * (tools/_shared/snap_cli.py). No automatic run included it, so when the
 * runner began refusing any command without a declared scope, every SHOTS
 * FIRED command (and five other tools') failed and nothing said so: 14 of its
 * 19 tests were red on dev.
 *
 * Same shape as tests/proxvox-python-tests-regression.php, except that a
 * missing interpreter is a FAIL here, not a pass: these tests guard the
 * step-up rules, and an unrun guard is not a guard.
 *
 * It needs a Python with pytest and Pillow. Set SNAPSMACK_DESKTOP_CLI_PYTHON
 * to choose one. Each test points SNAPSMACK_HOME at its own temp folder; this
 * wrapper also points it at one, so nothing reads or writes a real profile,
 * vault or session file.
 *
 * NOT CHECKED here: an installed (frozen) build of any tool, a live site, the
 * real SNAP HQ step-up endpoint, an interactive terminal prompt.
 */
$root = dirname(__DIR__);
$test = $root . '/tests/test_desktop_cli.py';

$candidates = array_filter(array_unique(array_merge(
    [(string)getenv('SNAPSMACK_DESKTOP_CLI_PYTHON')],
    PHP_OS_FAMILY === 'Windows'
        ? [getenv('LOCALAPPDATA') . '\\Programs\\Python\\Python310\\python.exe', 'py', 'python']
        : ['python3', 'python']
)));
$python = null;
foreach ($candidates as $candidate) {
    $probe = [];
    exec(escapeshellarg($candidate) . ' -c "import pytest, PIL" 2>&1', $probe, $code);
    if ($code === 0) { $python = $candidate; break; }
}
if ($python === null) {
    fwrite(STDERR, "FAIL: no Python with pytest and Pillow was found, so tests/test_desktop_cli.py did not run.\n"
        . "      Set SNAPSMACK_DESKTOP_CLI_PYTHON. This test does not skip.\n");
    exit(1);
}

$scratch = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ss-desktop-cli-' . bin2hex(random_bytes(6));
if (!mkdir($scratch . DIRECTORY_SEPARATOR . 'home', 0700, true)) {
    fwrite(STDERR, "FAIL: could not make a scratch folder under " . sys_get_temp_dir() . "\n");
    exit(1);
}
putenv('SNAPSMACK_HOME=' . $scratch . DIRECTORY_SEPARATOR . 'home');
putenv('PYTHONUTF8=1');

$started = microtime(true);
$out = [];
$cmd = 'cd ' . escapeshellarg($root) . ' && ' . escapeshellarg($python)
    . ' -m pytest -q -p no:cacheprovider --basetemp ' . escapeshellarg($scratch . DIRECTORY_SEPARATOR . 'pytest')
    . ' ' . escapeshellarg($test) . ' 2>&1';
exec($cmd, $out, $code);

$rm = static function (string $dir) use (&$rm): void {
    foreach (scandir($dir) ?: [] as $name) {
        if ($name === '.' || $name === '..') continue;
        $path = $dir . DIRECTORY_SEPARATOR . $name;
        is_dir($path) && !is_link($path) ? $rm($path) : @unlink($path);
    }
    @rmdir($dir);
};
$rm($scratch);

$summary = '';
foreach ($out as $line) if (preg_match('/\d+ (passed|failed)/', $line)) $summary = trim($line, " =");
// At least the 19 tests the file held on SS-2139, so a test that stops being
// collected (an import error, a renamed class) cannot leave this green.
$passed = preg_match('/\b(\d+) passed\b/', $summary, $m) ? (int)$m[1] : 0;
if ($code !== 0 || $passed < 19 || str_contains($summary, 'failed') || str_contains($summary, 'error')) {
    echo implode("\n", array_slice($out, -40)), "\n";
    echo "FAIL: tests/test_desktop_cli.py: " . ($summary !== '' ? $summary : 'no pytest summary line') . "\n";
    exit(1);
}
printf("PASS: tests/test_desktop_cli.py: %s (%.0f s)\n", $summary, microtime(true) - $started);

// ===== SNAPSMACK EOF =====
