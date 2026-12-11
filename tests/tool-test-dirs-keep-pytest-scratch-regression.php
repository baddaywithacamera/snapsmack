<?php
// SS-1116: pytest's default scratch folder under %LOCALAPPDATA%\Temp is
// refused in the agents' sandbox, so every tmp_path test in a tools/*/tests
// folder without the conftest errors at setup and silently drops out of the
// count. Every such folder must carry a conftest.py that moves basetemp into
// the tool's own (gitignored) build area. A nineteenth tool is held to it too.

$root = dirname(__DIR__);
$failures = [];
// Codex's lane; its runner is not pytest-on-Windows and is not ours to edit.
$exempt = ['tools/browser-tests/tests'];
$dirs = glob($root . '/tools/*/tests', GLOB_ONLYDIR) ?: [];
foreach ($dirs as $dir) {
    $rel = substr(str_replace('\\', '/', $dir), strlen(str_replace('\\', '/', $root)) + 1);
    if (in_array($rel, $exempt, true)) continue;
    $conf = $dir . '/conftest.py';
    if (!is_file($conf)) {
        $failures[] = "$rel has no conftest.py";
        continue;
    }
    $src = (string)file_get_contents($conf);
    if (!str_contains($src, 'config.option.basetemp = scratch') || !str_contains($src, '"build", "_pytest_tmp"')) {
        $failures[] = "$rel/conftest.py does not move pytest's basetemp into build/_pytest_tmp";
    }
}
if (count($dirs) < 20) {
    $failures[] = 'expected at least 20 tools/*/tests folders, found ' . count($dirs);
}
$ignore = (string)file_get_contents($root . '/.gitignore');
if (!str_contains($ignore, 'tools/*/build/')) {
    $failures[] = '.gitignore must ignore tools/*/build/ so the scratch is never committed';
}

if ($failures) {
    fwrite(STDERR, implode(PHP_EOL, $failures) . PHP_EOL);
    exit(1);
}
echo "tool-test-dirs-keep-pytest-scratch-regression: OK (" . count($dirs) . " folders)\n";
// ===== SNAPSMACK EOF =====
