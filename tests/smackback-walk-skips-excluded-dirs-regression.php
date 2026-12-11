<?php
// SS-1377: SMACKBACK's file walk must not descend into directories it never
// monitors (uploads/, skins/, tools/, backups/ ...). It used to read the whole
// tree, uploads included, and filter afterwards. The pruned walk must return
// exactly the files the full walk + smackback_should_monitor() returned.

$failures = [];
$root = dirname(__DIR__);

// A disposable site: monitored files, excluded trees, a prefix-only exclusion
// and a deep excluded subtree. Run in a child PHP so SNAPSMACK_ROOT is ours.
$site = sys_get_temp_dir() . '/ss1377-' . bin2hex(random_bytes(5));
$make = static function (string $rel, string $body = "<?php\n") use ($site): void {
    $path = $site . '/' . $rel;
    if (!is_dir(dirname($path))) mkdir(dirname($path), 0777, true);
    file_put_contents($path, $body);
};
foreach (['index.php', 'core/a.php', 'core/deep/b.js', 'assets/css/c.css', 'wip/shell.php',
          'uploads/2026/x.php', 'uploads/2026/y.js', 'skins/s/layout.php', 'tools/t.php',
          'backups/b.php', '_crash-recovery-2026-12-11/c.php', 'logs/l.php',
          'core/notes.txt', 'assets/js/lib.min.js'] as $rel) {
    $make($rel);
}
$probe = $site . '/probe.php';
file_put_contents($probe, '<?php
define("SNAPSMACK_ROOT", ' . var_export($site, true) . ');
require ' . var_export($root . '/core/smackback.php', true) . ';
$full = [];
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(SNAPSMACK_ROOT, FilesystemIterator::SKIP_DOTS)) as $f) {
    if ($f->isFile() && smackback_should_monitor($f->getPathname())) $full[] = $f->getPathname();
}
$pruned = smackback_get_monitored_files();
$rel = static fn(array $l): array => array_values(array_map(static fn($p) => str_replace("\\\\", "/", substr($p, strlen(SNAPSMACK_ROOT) + 1)), $l));
$a = $rel($full); $b = $rel($pruned); sort($a); sort($b);
echo json_encode(["full" => $a, "pruned" => $b]);
');
$out = shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($probe) . ' 2>&1');
$data = json_decode((string)$out, true);
if (!is_array($data)) {
    $failures[] = 'probe did not run: ' . trim((string)$out);
} else {
    if ($data['pruned'] !== $data['full']) {
        $failures[] = 'pruned walk differs from full walk: ' . json_encode($data);
    }
    $expected = ['assets/css/c.css', 'core/a.php', 'core/deep/b.js', 'index.php', 'probe.php', 'wip/shell.php'];
    if ($data['pruned'] !== $expected) {
        $failures[] = 'monitored set changed: ' . json_encode($data['pruned']);
    }
}
// Clean up the disposable site.
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($site, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
foreach ($it as $f) { $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname()); }
rmdir($site);

// The walker must prune with the same list the per-file check uses.
$src = (string)file_get_contents($root . '/core/smackback.php');
if (!preg_match('/function smackback_get_monitored_files\(\).*?RecursiveCallbackFilterIterator.*?smackback_excluded_dirs\(\)|function smackback_get_monitored_files\(\).*?smackback_excluded_dirs\(\).*?RecursiveCallbackFilterIterator/s', $src)) {
    $failures[] = 'smackback_get_monitored_files() must prune with smackback_excluded_dirs()';
}
if (!preg_match('/function smackback_should_monitor\(.*?\$excluded_dirs = smackback_excluded_dirs\(\);/s', $src)) {
    $failures[] = 'smackback_should_monitor() must use smackback_excluded_dirs()';
}

if ($failures) {
    fwrite(STDERR, implode(PHP_EOL, $failures) . PHP_EOL);
    exit(1);
}
echo "smackback-walk-skips-excluded-dirs-regression: OK\n";
// ===== SNAPSMACK EOF =====
