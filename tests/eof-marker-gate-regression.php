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

// SS-1181: the gate also refuses a source file that is not UTF-8, naming the
// byte and its offset. Run the real check on throwaway files, one carrying the
// Windows-1252 em dash (0x97) that sat in a core controller until 28ab5a49e.
if ($python === null) {
    // Said, not skipped: without python this whole check cannot run (Muse 16365).
    $failures[] = 'SS-1181 UTF-8 check NOT RUN: no python found to load tools/check-eof.py';
} else {
    $tmp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ss-eof-utf8-' . bin2hex(random_bytes(4));
    mkdir($tmp);
    $head = "<?php\n// SNAPSMACK_EOF_HEADER\n// x\n";
    $tail = "\n// ===== SNAPSMACK EOF =====\n";
    $goodBody = $head . "// an em dash \u{2014} and an e-acute \u{00E9} in UTF-8" . $tail;
    file_put_contents($tmp . '/good.php', $goodBody);
    file_put_contents($tmp . '/bad.php', $head . "// an em dash \x97 in Windows-1252" . $tail);
    // The valid case must really be multibyte UTF-8, not plain ASCII (Muse 16365).
    if (!preg_match('/[\x80-\xff]/', $goodBody) || !mb_check_encoding($goodBody, 'UTF-8')) {
        $failures[] = 'the valid test file is not multibyte UTF-8, so it proves nothing about UTF-8';
    }
    // Where the bad byte is: offset counted from 0, line counted from 1.
    $badOffset = strlen($head . "// an em dash ");
    $badLine = substr_count($head, "\n") + 1;
    $probe = $tmp . '/probe.py';
    file_put_contents($probe, implode("\n", [
        'import importlib.util, json, sys',
        'spec = importlib.util.spec_from_file_location("check_eof", sys.argv[1])',
        'm = importlib.util.module_from_spec(spec); spec.loader.exec_module(m)',
        'm.REPO_ROOT = sys.argv[2]',
        'print(json.dumps({f: m.gate_issues(f) for f in ("good.php", "bad.php")}))',
    ]) . "\n");
    $json = shell_exec($python . ' ' . escapeshellarg($probe) . ' ' . escapeshellarg($root . '/tools/check-eof.py')
        . ' ' . escapeshellarg($tmp) . ' 2>&1');
    $got = json_decode(trim((string)$json), true);
    foreach (['good.php', 'bad.php', 'probe.py'] as $f) { @unlink($tmp . '/' . $f); }
    @rmdir($tmp);
    if (!is_array($got)) {
        $failures[] = 'could not run the UTF-8 check on test files: ' . trim((string)$json);
    } else {
        if (($got['good.php'] ?? null) !== []) {
            $failures[] = 'a valid UTF-8 file with the marker was refused: ' . json_encode($got['good.php']);
        }
        $bad = implode(' ', $got['bad.php'] ?? []);
        if (!str_contains($bad, 'NOT UTF-8') || !str_contains($bad, '0x97')) {
            $failures[] = 'the gate let a non-UTF-8 file through, or did not name the byte (SS-1181): ' . $bad;
        }
        if (!str_contains($bad, "at offset {$badOffset} (line {$badLine})")) {
            $failures[] = "the gate did not give the bad byte's place (expected offset {$badOffset}, line {$badLine}): " . $bad;
        }
    }
}

if ($failures) {
    fwrite(STDERR, implode(PHP_EOL, $failures) . PHP_EOL);
    exit(1);
}
echo "eof-marker-gate-regression: OK\n";
// ===== SNAPSMACK EOF =====
