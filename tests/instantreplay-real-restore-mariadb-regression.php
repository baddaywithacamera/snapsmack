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
 * HOSTILE KIT (Muse, room 22014): a kit with an entry named kit/../../<file>
 * must be refused before anything is unpacked, and nothing may be written
 * outside the temp folder. PharData drops such an entry silently, so the tar
 * is built byte by byte here.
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
$tarEntry = static function (string $name, string $data, string $type = '0', string $link = ''): string {
    $h = str_pad($name, 100, "\0") . str_pad('0000644', 8, "\0") . str_pad('0000000', 8, "\0") . str_pad('0000000', 8, "\0")
       . str_pad(sprintf('%011o', strlen($data)), 12, "\0") . str_pad(sprintf('%011o', time()), 12, "\0") . str_repeat(' ', 8)
       . $type . str_pad($link, 100, "\0") . "ustar\0" . '00' . str_repeat("\0", 247);
    $sum = 0; for ($i = 0; $i < 512; $i++) $sum += ord($h[$i]);
    $h = substr_replace($h, str_pad(sprintf('%06o', $sum), 7, "\0") . ' ', 148, 8);
    return $h . str_pad($data, (int)(ceil(strlen($data) / 512) * 512), "\0");
};
$byName = static function (array $report, string $name): ?array {
    foreach ($report['checks'] ?? [] as $c) if (($c['name'] ?? '') === $name) return $c;
    return null;
};

echo "INSTANT REPLAY: a real backup and restore onto a throwaway test blog\n\n";
$kit = $tmp . DIRECTORY_SEPARATOR . 'kept-kit.tar.gz';
[$self, $code, $tail] = $run(['--mode=selftest', '--keep-kit=' . $kit, '--keep-photos=' . $tmp . DIRECTORY_SEPARATOR . 'photos']);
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

echo "\nOWN KIT: a good restore passes; a lost or altered photograph does not\n";
$photos = $tmp . DIRECTORY_SEPARATOR . 'photos';
$listName = "Photo and media files in the kit's list, back on disk";
$sameName = 'Of those, files that differ from the kit (rebuilt thumbnails not counted)';
$check('the self-test kept its photo backup', count(glob($photos . '/*.jpg') ?: []) === 4, $photos);
[$good, $goodCode] = $run(['--mode=kit', '--kit=' . $kit, '--photos=' . $photos]);
$check('the kit with its photographs is PASS', ($good['verdict'] ?? '') === 'PASS' && $goodCode === 0,
    ($good['error'] ?? '') . json_encode(array_values(array_filter($good['checks'] ?? [], static fn($c) => !$c['passed']))));
$c = $byName($good, $listName);
$check('it counted the 4 files the kit lists', $c !== null && $c['expected'] === '4' && $c['actual'] === '4', json_encode($c));
$check('though the restore left more files than that, thumbnails among them',
    count(array_filter(array_keys($good['after']['files'] ?? []), static fn($k) => str_contains($k, '/thumbs/'))) > 0
    || !extension_loaded('gd'), json_encode(array_keys($good['after']['files'] ?? [])));

// The same good kit with its photographs left out of its file list, and with no list
// at all. The second is refused by the CMS restore itself, so its verdict is FAIL.
foreach (['a list that leaves out its photographs' => 'NOT FULLY CHECKED', 'no file list' => 'FAIL'] as $what => $verdict) {
    $tar = (string)gzdecode((string)file_get_contents($kit)); $done = '';
    for ($at = 0; $at + 512 <= strlen($tar) && ($name = rtrim(substr($tar, $at, 100), "\0")) !== '';) {
        $size = octdec(trim(substr($tar, $at + 124, 12), "\0 ")); $body = substr($tar, $at + 512, $size);
        $entry = substr($tar, $at, 512 + (int)(ceil($size / 512) * 512)); $at += strlen($entry);
        if (basename($name) === 'manifest.json') {
            $m = json_decode($body, true);
            if ($verdict === 'FAIL') unset($m['files']);
            else foreach (array_keys($m['files']) as $f) if (preg_match('~^(img_uploads|media_assets|uploads)/~', $f)) unset($m['files'][$f]);
            $entry = $tarEntry($name, json_encode($m));
        }
        $done .= $entry;
    }
    $old = $tmp . DIRECTORY_SEPARATOR . 'old-kit.tar.gz'; file_put_contents($old, gzencode($done . str_repeat("\0", 1024)));
    [$bare, $bareCode] = $run(['--mode=kit', '--kit=' . $old, '--photos=' . $photos]);
    $check("a kit with {$what} is {$verdict}, and says the files were not checked", ($bare['verdict'] ?? '') === $verdict && $bareCode !== 0
        && str_contains(implode(' ', $bare['not_checked'] ?? []), 'no list of them') && $byName($bare, $listName) === null && $byName($bare, $sameName) === null,
        json_encode([$bare['verdict'] ?? null, $bare['error'] ?? null, $bare['not_checked'] ?? null, array_values(array_filter($bare['checks'] ?? [], static fn($c) => !$c['passed']))]));
    @unlink($old);
}

file_put_contents($photos . '/replay-2.jpg', "\0", FILE_APPEND);   // still a photograph, not the same file
[$alt] = $run(['--mode=kit', '--kit=' . $kit, '--photos=' . $photos]);
$c = $byName($alt, $sameName);
$check('an altered photograph is FAIL and is named', ($alt['verdict'] ?? '') === 'FAIL' && $c !== null && $c['actual'] === '1'
    && str_contains(implode(' ', $alt['notes'] ?? []), 'Different: img_uploads/2026/12/replay-2.jpg'), json_encode([$c, $alt['notes'] ?? []]));

unlink($photos . '/replay-3.jpg');
[$lost] = $run(['--mode=kit', '--kit=' . $kit, '--photos=' . $photos]);
$c = $byName($lost, $listName);
$check('a lost photograph is FAIL and is named', ($lost['verdict'] ?? '') === 'FAIL' && $c !== null && $c['actual'] === '3'
    && str_contains(implode(' ', $lost['notes'] ?? []), 'Missing: img_uploads/2026/12/replay-3.jpg'), json_encode([$c, $lost['notes'] ?? []]));
foreach (glob($photos . '/*') ?: [] as $f) @unlink($f);
@rmdir($photos);

echo "\nHOSTILE KIT: an entry named outside the kit is refused before unpacking\n";
$escapeName = 'ir-escape-' . bin2hex(random_bytes(3)) . '.txt';
$hostile = $tmp . DIRECTORY_SEPARATOR . 'hostile.tar.gz';
file_put_contents($hostile, gzencode($tarEntry('kit/manifest.json', '{"export_type":"recovery-kit"}')
    . $tarEntry('kit/../../' . $escapeName, 'escaped') . str_repeat("\0", 1024)));
[$bad] = $run(['--mode=kit', '--kit=' . $hostile]);
$check('the hostile kit is refused with a reason naming the bad entry',
    str_contains((string)($bad['error'] ?? ''), 'points outside the kit') && str_contains((string)($bad['error'] ?? ''), $escapeName),
    (string)($bad['error'] ?? 'no error'));
$check('and its verdict is not PASS', ($bad['verdict'] ?? 'PASS') !== 'PASS', (string)($bad['verdict'] ?? ''));
$found = [];
foreach ([sys_get_temp_dir(), dirname(sys_get_temp_dir()), $tmp] as $d) if (is_file($d . DIRECTORY_SEPARATOR . $escapeName)) $found[] = $d;
$check('nothing was written outside the temp folder', $found === [], implode(', ', $found));
@unlink($hostile);

echo "\nLINK KIT: an entry that is a link, not a plain file, is refused (Muse, room 22031)\n";
$linkKit = $tmp . DIRECTORY_SEPARATOR . 'link.tar.gz';
file_put_contents($linkKit, gzencode($tarEntry('kit/manifest.json', '{"export_type":"recovery-kit"}')
    . $tarEntry('kit/media', '', '2', sys_get_temp_dir()) . $tarEntry('kit/media/' . $escapeName, 'escaped')
    . str_repeat("\0", 1024)));
[$lk] = $run(['--mode=kit', '--kit=' . $linkKit]);
$check('a kit with a symbolic link entry is refused as not a plain file',
    str_contains((string)($lk['error'] ?? ''), 'not a plain file or folder') && str_contains((string)($lk['error'] ?? ''), 'tar type 2'),
    (string)($lk['error'] ?? 'no error'));
$found = [];
foreach ([sys_get_temp_dir(), $tmp] as $d) if (is_file($d . DIRECTORY_SEPARATOR . $escapeName)) $found[] = $d;
$check('and nothing was written through the link', $found === [], implode(', ', $found));
@unlink($linkKit);

@unlink($kit);
foreach (glob($tmp . DIRECTORY_SEPARATOR . '*') ?: [] as $f) @unlink($f);
@rmdir($tmp);
echo "\n" . ($fails ? 'FAIL' : 'PASS') . ": INSTANT REPLAY real restore ({$checks} checks)\n";
exit($fails ? 1 : 0);
// ===== SNAPSMACK EOF =====
