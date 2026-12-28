<?php
declare(strict_types=1);
/**
 * INSTANT REPLAY really backs up and restores (PM rooms 21962-21964).
 *
 * Runs tools/instantreplay/replay_core/local_test_blog.php exactly as the
 * window's "Back up and restore a test blog" button does: a throwaway SnapSmack
 * blog on a private MariaDB is backed up with the CMS's export, damaged, and
 * brought back with the CMS's importRecoveryKit(). Requires PASS, and that the
 * report holds the checks that matter (posts, photographs, photo files by
 * sha256, photos served over HTTP).
 *
 * CONTROL: the same backup kit restored WITHOUT the owner's photo file backup
 * must FAIL on the photos, so the photo checks are shown to catch a missing
 * photograph rather than pass on anything.
 *
 * Needs SNAPSMACK_MARIADB_BIN. It does NOT skip: without it, it FAILS.
 *
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 */

$root = dirname(__DIR__);
$driver = $root . '/tools/instantreplay/replay_core/local_test_blog.php';
$fails = [];
$checks = 0;
$check = static function (string $what, bool $ok, string $saw = '') use (&$fails, &$checks): void {
    $checks++;
    echo ($ok ? '  PASS  ' : '  FAIL  ') . $what . ($ok || $saw === '' ? '' : "\n          saw: {$saw}") . "\n";
    if (!$ok) $fails[] = $what;
};
$bin = (string)getenv('SNAPSMACK_MARIADB_BIN');
if ($bin === '' || !is_dir($bin)) {
    fwrite(STDERR, "FAIL: SNAPSMACK_MARIADB_BIN is not set to a MariaDB bin directory. This test does not skip.\n");
    exit(1);
}

$tmp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ir-test-' . bin2hex(random_bytes(4));
@mkdir($tmp, 0777, true);
$run = static function (array $args) use ($driver, $root, $tmp): array {
    $out = $tmp . DIRECTORY_SEPARATOR . 'report-' . bin2hex(random_bytes(3)) . '.json';
    $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($driver) . ' ' . escapeshellarg('--root=' . $root)
         . ' ' . implode(' ', array_map('escapeshellarg', $args)) . ' ' . escapeshellarg('--out=' . $out) . ' 2>&1';
    exec($cmd, $lines, $code);
    $r = is_file($out) ? json_decode((string)file_get_contents($out), true) : null;
    return [is_array($r) ? $r : [], $code, implode(' | ', array_slice($lines, -3))];
};
$byName = static function (array $report, string $name): ?array {
    foreach ($report['checks'] ?? [] as $c) if (($c['name'] ?? '') === $name) return $c;
    return null;
};

echo "INSTANT REPLAY: a real backup and restore onto a throwaway test blog\n\n";
$kit = $tmp . DIRECTORY_SEPARATOR . 'kept-kit.tar.gz';
[$self, $code, $tail] = $run(['--mode=selftest', '--keep-kit=' . $kit]);
$check('the self-test ran and reported', $self !== [] && ($self['error'] ?? null) === null, ($self['error'] ?? '') . ' ' . $tail);
$check('the self-test verdict is PASS', ($self['verdict'] ?? '') === 'PASS' && $code === 0,
    json_encode(array_values(array_filter($self['checks'] ?? [], static fn($c) => !$c['passed']))));
foreach (['Rows in snap_posts' => '3', 'Rows in snap_images' => '4', 'Rows in snap_comments' => '2',
          'Backed-up photo files back on disk' => '4', 'Photo files identical to the backup (sha256)' => '4',
          'Photos the restored blog serves over HTTP' => '4'] as $name => $want) {
    $c = $byName($self, $name);
    $check("{$name}: {$want} before and after", $c !== null && $c['passed'] && $c['expected'] === $want, json_encode($c));
}
$check('the backup was made by the CMS export', str_contains(implode(' ', $self['notes'] ?? []), 'SnapSmackExport::exportRecoveryKit'), json_encode($self['notes'] ?? []));
$check('the restore was carried out, not refused', ($self['restore']['refused'] ?? true) === false, json_encode($self['restore'] ?? []));

echo "\nCONTROL: the same kit without the owner's photo backup must FAIL on the photos\n";
$check('the self-test kept its backup kit', is_file($kit), $kit);
[$ctl] = $run(['--mode=kit', '--kit=' . $kit]);
$c = $byName($ctl, 'Photos the restored blog serves over HTTP');
$check('without the photo backup the verdict is FAIL', ($ctl['verdict'] ?? '') === 'FAIL', (string)($ctl['verdict'] ?? '') . ' ' . (string)($ctl['error'] ?? ''));
$check('and the failing check is the photos', $c !== null && !$c['passed'], json_encode($c));
$check('while the database rows still came back', ($byName($ctl, 'Rows in snap_images (kit says total_images)')['passed'] ?? false) === true,
    json_encode($byName($ctl, 'Rows in snap_images (kit says total_images)')));

@unlink($kit);
foreach (glob($tmp . DIRECTORY_SEPARATOR . '*') ?: [] as $f) @unlink($f);
@rmdir($tmp);
echo "\n" . ($fails ? 'FAIL' : 'PASS') . ": INSTANT REPLAY real restore ({$checks} checks)\n";
exit($fails ? 1 : 0);
// ===== SNAPSMACK EOF =====
