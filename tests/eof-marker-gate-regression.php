<?php
// SS-1176: the EOF marker only detects truncation if something checks it.
// The commit hook must run tools/check-eof.py --markers --staged, and every
// tracked source file outside the gate's stated exclusions must carry it.

$root = dirname(__DIR__);
$failures = [];

$hook = (string)file_get_contents($root . '/.githooks/pre-commit');
if (!str_contains($hook, "'check-eof.py'), '--markers', '--staged'") || !str_contains($hook, 'blocked = blocked or bool(eof_dirty)')) {
    $failures[] = '.githooks/pre-commit must run tools/check-eof.py --markers --staged and block on it';
}

$python = null;
foreach (['python', 'python3', 'py'] as $candidate) {
    $probe = shell_exec($candidate . ' -c "print(1)" 2>&1');
    if (trim((string)$probe) === '1') { $python = $candidate; break; }
}
if ($python === null) {
    $failures[] = 'no python found to run tools/check-eof.py; the commit hook needs it too';
} else {
    $cwd = getcwd();
    chdir($root);
    exec($python . ' ' . escapeshellarg('tools/check-eof.py') . ' --markers 2>&1', $out, $rc);
    chdir($cwd);
    if ($rc !== 0) {
        $failures[] = "tracked files without the EOF marker:\n" . implode("\n", array_slice($out, 0, 40));
    }
}

if ($failures) {
    fwrite(STDERR, implode(PHP_EOL, $failures) . PHP_EOL);
    exit(1);
}
echo "eof-marker-gate-regression: OK\n";
// ===== SNAPSMACK EOF =====
