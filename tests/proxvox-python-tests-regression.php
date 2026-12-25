<?php
declare(strict_types=1);

// SNAPSMACK_EOF_HEADER
// Last non-empty line must be: // ===== SNAPSMACK EOF =====

/**
 * PROX VOX's own tests, run with the rest. It is the tool with the most reach, runs
 * commands as root on the server, and until now no automatic run included its tests.
 *
 * They need a Python with pytest and the modules in tools/proxvox/requirements.txt
 * (websocket-client). Where none is found this says NOT CHECKED, loudly, and does not
 * pretend to have passed.
 */
$root = dirname(__DIR__);
$tools = $root . '/tools/proxvox';

$candidates = array_filter(array_unique(array_merge(
    [(string)getenv('SNAPSMACK_PROXVOX_PYTHON')],
    PHP_OS_FAMILY === 'Windows'
        ? [getenv('LOCALAPPDATA') . '\\Programs\\Python\\Python310\\python.exe', 'py', 'python']
        : ['python3', 'python']
)));
$python = null;
foreach ($candidates as $candidate) {
    $probe = [];
    exec(escapeshellarg($candidate) . ' -c "import pytest, websocket" 2>&1', $probe, $code);
    if ($code === 0) { $python = $candidate; break; }
}
if ($python === null) {
    echo "NOT CHECKED: no Python with pytest and websocket-client was found, so PROX VOX's tests did not run.\n"
       . "Set SNAPSMACK_PROXVOX_PYTHON, or install them from tools/proxvox/requirements.txt.\n";
    exit(0);
}

// Some of PROX VOX's tests run its server scripts with bash and ssh-keygen. On Windows they come
// with Git; a plain command prompt does not have them on its path, so Git's tools are added.
if (PHP_OS_FAMILY === 'Windows') {
    exec('where bash 2>NUL', $found, $where);
    foreach (['ProgramFiles', 'ProgramW6432', 'ProgramFiles(x86)'] as $var) {
        $git = getenv($var) . '\\Git\\usr\\bin';
        if ($where !== 0 && getenv($var) && is_file($git . '\\bash.exe')) {
            putenv('PATH=' . $git . ';' . getenv('PATH'));
            break;
        }
    }
}

$started = microtime(true);
$out = [];
// SS-2127: a background thread that outlives its test and fails is an error,
// not a warning. One such thread (a WriteClient renewal timer left running by
// the p3 tests) raised in every run and, had it got further, could have sent
// a request to a later test's server.
$cmd = 'cd ' . escapeshellarg($tools) . ' && ' . escapeshellarg($python)
    . ' -m pytest -q -p no:cacheprovider -W error::pytest.PytestUnhandledThreadExceptionWarning tests 2>&1';
putenv('PYTHONPATH=' . $tools);
putenv('PYTHONUTF8=1');
exec($cmd, $out, $code);
$summary = '';
foreach ($out as $line) if (preg_match('/\d+ (passed|failed)/', $line)) $summary = trim($line, " =");
if ($code !== 0) {
    echo implode("\n", array_slice($out, -40)), "\n";
    echo "FAIL: PROX VOX's tests: {$summary}\n";
    exit(1);
}
printf("PASS: PROX VOX's tests: %s (%.0f s)\n", $summary, microtime(true) - $started);

// ===== SNAPSMACK EOF =====
