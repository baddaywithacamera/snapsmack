<?php
/**
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 * Missing or different = truncated/corrupted. Restore before saving.
 */
// The step that keeps big packages on a GitHub Release, run against a made-up
// release that can fail the way the real one can. An address already live must
// keep its bytes through every one of them.
require dirname(__DIR__) . '/tools/_build/keep-oversize-files.php';

$fails = 0; $checks = 0;
$check = static function (string $name, bool $ok, mixed $seen = '') use (&$fails, &$checks): void {
    $checks++; if (!$ok) $fails++;
    echo ($ok ? '  PASS  ' : '  FAIL  ') . $name . ($ok ? '' : ' -- ' . json_encode($seen)) . "\n";
};
$dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'kof-' . bin2hex(random_bytes(4)); mkdir($dir);
$name = hash('sha256', 'new package') . '.zip'; file_put_contents("$dir/$name", 'new package');
$live = hash('sha256', 'old package') . '.zip';
// $w: assets on the release; the faults to play; every gh call made.
$play = static function (array $w) use ($dir, $live): array {
    $w += ['assets' => [$live => 'old package'], 'release' => true, 'upload' => 'ok', 'status' => null, 'calls' => []];
    $gh = static function (array $a) use (&$w): int {
        $w['calls'][] = $a[1];
        if ($a[1] === 'view') return $w['release'] ? 0 : 1;
        if ($a[1] === 'create') { $w['release'] = true; return 0; }
        if ($a[1] !== 'upload' || in_array('--clobber', $a, true)) { $w['removed'] = true; return 0; }
        if ($w['upload'] === 'fails' || isset($w['assets'][basename($a[3])])) return 1;
        $w['assets'][basename($a[3])] = $w['upload'] === 'damaged' ? 'cut off' : file_get_contents($a[3]);
        return 0;
    };
    $fetch = static function (string $url) use (&$w): array {
        $body = $w['assets'][basename($url)] ?? null;
        if (($w['stale'] ?? 0) > 0) { $w['stale']--; return [404, hash('sha256', '')]; }
        return [$w['status'] ?? ($body === null ? 404 : 200), hash('sha256', (string)$body)];
    };
    $w['problems'] = kof_keep($dir, 'https://example.test/', $gh, $fetch, 2, 0);
    $GLOBALS['removed'] = !empty($GLOBALS['removed']) || !empty($w['removed']);
    return $w;
};
$keptOld = static fn(array $w): bool => ($w['assets'][$live] ?? null) === 'old package';

$w = $play([]);
$check('a new package is uploaded, and the old one stays', $w['problems'] === [] && $w['assets'][$name] === 'new package' && $keptOld($w), $w);
$w = $play(['release' => false]);
$check('the release is made when there is none', $w['problems'] === [] && in_array('create', $w['calls'], true), $w);
$w = $play(['assets' => [$live => 'old package', $name => 'new package']]);
$check('one already in place is left alone', $w['problems'] === [] && $w['calls'] === [], $w);
$w = $play(['upload' => 'fails']);
$check('a failed upload stops the job, and the old one stays', $w['problems'] !== [] && $keptOld($w), $w);
$w = $play(['upload' => 'damaged']);
$check('an upload that does not download correctly stops the job', str_contains(implode($w['problems']), 'does not download correctly') && $keptOld($w), $w);
$w = $play(['assets' => [$live => 'old package', $name => 'cut off']]);
$check('wrong bytes under the right name stop the job and are left alone', $w['problems'] !== [] && $w['calls'] === [] && $w['assets'][$name] === 'cut off', $w);
// Codex, room 23611: the file is there, its address says "not found" for a while, and GitHub refuses a second copy.
$there = [$live => 'old package', $name => 'new package'];
$w = $play(['assets' => $there, 'stale' => 1]);
$check('a stale "not found" and a refused upload: the file stays and is then accepted', $w['problems'] === [] && $w['assets'] === $there, $w);
$w = $play(['assets' => $there, 'stale' => 9]);
$check('if the address never recovers the job stops, and the file still stays', $w['problems'] !== [] && $w['assets'] === $there, $w);
foreach ([0, 503] as $status) {
    $w = $play(['assets' => [$live => 'old package', $name => 'new package'], 'status' => $status]);
    $check('no clear answer (' . ($status ?: 'nothing') . ') stops the job and changes nothing', $w['problems'] !== [] && $w['calls'] === [], $w);
}
file_put_contents("$dir/skin-1.0.zip", 'x');
$w = $play([]);
$check('a file not named by its checksum is refused', str_contains(implode($w['problems']), 'skin-1.0.zip is not named') && !isset($w['assets']['skin-1.0.zip']), $w);
$check('nothing was deleted or overwritten in any of these', empty($GLOBALS['removed']));
foreach (glob("$dir/*") as $f) unlink($f); rmdir($dir);

$job = (string)file_get_contents(dirname(__DIR__) . '/.github/workflows/release-files.yml');
$keep = strpos($job, 'keep-oversize-files.php out.oversize'); $deploy = strpos($job, 'pages deploy out');
$check('the job runs this before it publishes, and never overwrites', $keep !== false && $deploy !== false && $keep < $deploy && !str_contains($job, '--clobber'));
echo "\n" . ($fails ? 'FAIL' : 'PASS') . ": keep oversize files ({$checks} checks, {$fails} failed)\n";
exit($fails ? 1 : 0);
// ===== SNAPSMACK EOF =====
