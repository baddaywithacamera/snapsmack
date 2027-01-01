<?php
/**
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 * Missing or different = truncated/corrupted. Restore before saving.
 */
// Test pages go outside the checkout, and two checkouts never share a folder,
// even when both are called "snapsmack" (Codex, room 23618).
$root = dirname(__DIR__);
$php = require $root . '/tools/_build/scratch-dir.php';
$js = static function (string ...$args) use ($root): string {
    $p = proc_open(['node', '-e', 'console.log(require(process.argv[1])(...process.argv.slice(2)))', $root . '/tools/_build/scratch-dir.cjs', ...$args], [1 => ['pipe', 'w']], $pipes);
    $out = trim(stream_get_contents($pipes[1])); proc_close($p);
    return str_replace('\\', '/', $out);
};
$fails = 0; $checks = 0;
$check = static function (string $name, bool $ok, mixed $seen = '') use (&$fails, &$checks): void {
    $checks++; if (!$ok) $fails++;
    echo ($ok ? '  PASS  ' : '  FAIL  ') . $name . ($ok ? '' : ' -- ' . json_encode($seen)) . "\n";
};
$tmp = sys_get_temp_dir() . '/scratch-test-' . bin2hex(random_bytes(4));
foreach (['a', 'b'] as $d) mkdir("$tmp/$d/Snapsmack", 0777, true);
[$a, $b] = [$php('pages', "$tmp/a/Snapsmack"), $php('pages', "$tmp/b/Snapsmack")];
$check('two checkouts with the same name get different folders', $a !== $b, [$a, $b]);
$check('the same checkout always gets the same one', $a === $php('pages', "$tmp/a/../a/Snapsmack/"), $a);
$check('PHP and JavaScript agree on both', $js('pages', "$tmp/a/Snapsmack") === $a && $js('pages', "$tmp/b/Snapsmack") === $b, [$a, $js('pages', "$tmp/a/Snapsmack")]);
$check('and agree on this checkout when no root is given', $js('pages') === $php('pages'), [$js('pages'), $php('pages')]);
if (PHP_OS_FAMILY === 'Windows') {
    $check('a path typed in other letter case is the same checkout', $php('pages', strtoupper("$tmp/a/Snapsmack")) === $a || realpath(strtoupper("$tmp/a/Snapsmack")) !== realpath("$tmp/a/Snapsmack"), $a);
}
$check('it is outside this checkout', !str_starts_with(strtolower($php('pages')), strtolower(str_replace('\\', '/', (string)realpath($root))) . '/'), $php('pages'));
foreach (['a', 'b'] as $d) { rmdir("$tmp/$d/Snapsmack"); rmdir("$tmp/$d"); }
rmdir($tmp);
echo "\n" . ($fails ? 'FAIL' : 'PASS') . ": scratch folder per checkout ({$checks} checks, {$fails} failed)\n";
exit($fails ? 1 : 0);
// ===== SNAPSMACK EOF =====
