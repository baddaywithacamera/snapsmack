<?php
/**
 * SS-2261: every tests/test_*.py runs.
 *
 * tests/desktop-tool-python-tests-regression.php runs the Python tests inside
 * each tool's own folder. Nothing ran the ones that live here, and on
 * 1 January 2027 six of the 23 files were failing with nobody told.
 *
 * Each file runs by itself, in a private SNAPSMACK_HOME, drawing offscreen. Its
 * temporary files go in the same private folder, which is then removed. A file that hangs is stopped and is a FAIL. Nothing is skipped. Run one file
 * with --only=<part of its name>.
 *
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 * Missing or different = truncated/corrupted. Restore before saving.
 */
$root = dirname(__DIR__);
$only = '';
foreach ($argv as $arg) if (str_starts_with($arg, '--only=')) $only = substr($arg, 7);

$candidates = array_filter([(string)getenv('SNAPSMACK_TOOL_PYTHON'),
    PHP_OS_FAMILY === 'Windows' ? getenv('LOCALAPPDATA') . '\\Programs\\Python\\Python310\\python.exe' : 'python3',
    'python']);
$python = null;
foreach ($candidates as $candidate) {
    $probe = [];
    exec(escapeshellarg($candidate) . ' -c "import pytest" 2>&1', $probe, $code);
    if ($code === 0) { $python = $candidate; break; }
}
if ($python === null) {
    echo "FAIL (NOT CHECKED): no Python with pytest was found. Set SNAPSMACK_TOOL_PYTHON.\n";
    exit(1);
}

$folder = $root . '/tests';
foreach ($argv as $arg) if (str_starts_with($arg, '--folder=')) $folder = substr($arg, 9);   // for this runner's own test
$files = glob($folder . '/test_*.py') ?: [];
if ($folder === $root . '/tests' && count($files) < 20) {
    echo 'FAIL: found only ' . count($files) . " tests/test_*.py files; expected at least 20.\n";
    exit(1);
}

function rp_remove(string $dir): void
{
    foreach (array_diff(scandir($dir) ?: [], ['.', '..']) as $name) {
        $path = $dir . DIRECTORY_SEPARATOR . $name;
        is_dir($path) && !is_link($path) ? rp_remove($path) : @unlink($path);
    }
    @rmdir($dir);
}

// The slowest file, test_slapper_qt.py, took 110 s alone on 1 January 2027.
$limit = (int)(getenv('SNAPSMACK_ROOT_PYTHON_LIMIT') ?: 300);
$failed = [];
$ran = 0;
foreach ($files as $file) {
    $name = basename($file);
    if ($only !== '' && !str_contains($name, $only)) continue;
    $work = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'snap-root-python-' . bin2hex(random_bytes(5));
    mkdir($work . DIRECTORY_SEPARATOR . 'home', 0700, true);
    mkdir($work . DIRECTORY_SEPARATOR . 'tmp', 0700);
    $log = $work . DIRECTORY_SEPARATOR . 'log.txt';
    // A file with no test functions or classes checks itself as it runs.
    $command = preg_match('/^\s*def test_/m', (string)file_get_contents($file))
        ? [$python, '-m', 'pytest', '-q', '--tb=short', '-rfE', '-p', 'no:cacheprovider',
           '--basetemp=' . $work . DIRECTORY_SEPARATOR . 'pytest', $file]
        : [$python, $file];
    $start = microtime(true);
    $proc = proc_open($command, [0 => ['pipe', 'r'], 1 => ['file', $log, 'w'], 2 => ['redirect', 1]], $pipes, $root,
        array_merge(getenv(), ['PYTHONUTF8' => '1', 'QT_QPA_PLATFORM' => 'offscreen', 'PYTHONDONTWRITEBYTECODE' => '1',
            'PYTHONPATH' => $root . '/tools/_shared', 'SNAPSMACK_HOME' => $work . DIRECTORY_SEPARATOR . 'home'],
            array_fill_keys(['TMP', 'TEMP', 'TMPDIR'], $work . DIRECTORY_SEPARATOR . 'tmp')));
    $code = -1;
    $stopped = false;
    if (is_resource($proc)) {
        fclose($pipes[0]);
        while (($status = proc_get_status($proc))['running']) {
            if (microtime(true) - $start > $limit) {
                PHP_OS_FAMILY === 'Windows'
                    ? exec('taskkill /T /F /PID ' . (int)$status['pid'] . ' 2>NUL')
                    : proc_terminate($proc, 9);
                $stopped = true;
                break;
            }
            usleep(100000);
        }
        $code = $stopped ? -1 : (int)$status['exitcode'];
        proc_close($proc);
    }
    $ran++;
    $lines = preg_split('/\r?\n/', rtrim((string)@file_get_contents($log)));
    if ($code === 0) {
        printf("PASS: %s: %s (%.0f s)\n", $name, trim((string)end($lines), ' ='), microtime(true) - $start);
    } else {
        echo "---- {$name} ----\n", implode("\n", array_slice($lines, -25)), "\n";
        printf("FAIL: %s: %s\n", $name, $stopped ? "stopped after {$limit} s" : "exit code {$code}");
        $failed[] = $name;
    }
    // A program stopped a moment ago can hold a file a little longer.
    for ($try = 0; $try < 20 && is_dir($work); $try++) { if ($try) usleep(250000); rp_remove($work); clearstatcache(); }
    if (is_dir($work)) { echo "FAIL: {$name}: its temporary folder could not be removed: {$work}\n"; $failed[] = $name; }
}
if ($ran === 0) { echo "FAIL: no file matches --only={$only}.\n"; exit(1); }
if ($failed) { printf("FAIL: %d of %d files failed: %s\n", count($failed), $ran, implode(', ', $failed)); exit(1); }
echo "PASS: all {$ran} files passed.\n";

// ===== SNAPSMACK EOF =====
