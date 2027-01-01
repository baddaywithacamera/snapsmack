<?php
declare(strict_types=1);
/**
 * SS-2261: tests/root-python-tests-regression.php leaves nothing behind.
 *
 * Runs it on four small files: one that passes, one that fails, one that hangs
 * and one that checks itself. Each makes temporary folders the way the real ones
 * do, and two of them replace SNAPSMACK_HOME. The runner must report each one
 * rightly, and its temporary folder must be empty afterwards.
 *
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 * Missing or different = truncated/corrupted. Restore before saving.
 */
$work = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'snap-runner-check-' . bin2hex(random_bytes(5));
$tests = $work . DIRECTORY_SEPARATOR . 'files';
$temp = $work . DIRECTORY_SEPARATOR . 'temp';
mkdir($tests, 0700, true);
mkdir($temp, 0700);
file_put_contents($tests . '/pytest.ini', "[pytest]\n");   // or pytest looks through the whole temporary folder first
$made = "import os, pathlib, sys, tempfile, time\n"
    . "made = tempfile.mkdtemp()\npathlib.Path(made, 'left').write_text('x')\nos.environ['SNAPSMACK_HOME'] = made\n"
    . "pathlib.Path(r'" . $work . "', 'made.txt').open('a').write(made + '\\n')\n";
file_put_contents($tests . '/test_passes.py', $made . "def test_it(tmp_path):\n    assert tempfile.NamedTemporaryFile(delete=False)\n");
file_put_contents($tests . '/test_fails.py', $made . "def test_it():\n    assert False\n");
file_put_contents($tests . '/test_hangs.py', $made . "held = open(pathlib.Path(made, 'held'), 'w')\ndef test_it():\n    time.sleep(120)\n");
file_put_contents($tests . '/test_checks_itself.py', $made . "print('all checks passed')\n");

$proc = proc_open([PHP_BINARY, __DIR__ . '/root-python-tests-regression.php', '--folder=' . $tests],
    [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes, dirname(__DIR__),
    array_merge(getenv(), ['TMP' => $temp, 'TEMP' => $temp, 'TMPDIR' => $temp, 'SNAPSMACK_ROOT_PYTHON_LIMIT' => '8']));
fclose($pipes[0]);
$said = (string)stream_get_contents($pipes[1]);
$code = proc_close($proc);

$fails = 0;
$check = static function (string $what, bool $ok, string $saw = '') use (&$fails): void {
    echo ($ok ? 'PASS: ' : 'FAIL: ') . $what . ($ok ? '' : "\n  saw: {$saw}") . "\n";
    if (!$ok) $fails++;
};
$check('the passing file passes', str_contains($said, 'PASS: test_passes.py'), $said);
$check('the file that checks itself passes', str_contains($said, 'PASS: test_checks_itself.py'), $said);
$check('the failing file fails', str_contains($said, 'FAIL: test_fails.py: exit code 1'), $said);
$check('the hanging file is stopped', str_contains($said, 'FAIL: test_hangs.py: stopped after 8 s'), $said);
$check('the run as a whole fails', $code === 1 && str_contains($said, 'FAIL: 2 of 4 files failed'), $said);
$made = file($work . '/made.txt', FILE_IGNORE_NEW_LINES) ?: [];
$check('all four files made a temporary folder', count($made) === 4, implode(' ', $made));
$check('none of the four is left', array_filter($made, 'is_dir') === [], implode(' ', $made));
$left = array_diff(scandir($temp) ?: [], ['.', '..']);
$check('the temporary folder is empty', $left === [], implode(' ', $left));

foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($work, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $item) {
    $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
}
@rmdir($work);
exit($fails ? 1 : 0);

// ===== SNAPSMACK EOF =====
