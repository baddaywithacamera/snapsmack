<?php
declare(strict_types=1);

// SNAPSMACK_EOF_HEADER
// Last non-empty line must be: // ===== SNAPSMACK EOF =====

/**
 * SS-2224: every recovery kit import unpacks into a folder of its own, and the
 * folder is gone however the import ends.
 *
 * The folder used to be named by the current second and reused if it was
 * there, so two imports in one second mixed their files. Runs the real
 * importRecoveryKit() in a child process whose temp folder is a scratch one.
 * The second import is started from inside the first, while the first kit is
 * still unpacked.
 */

$root = dirname(__DIR__);

if (($argv[1] ?? '') === 'child') {
    require_once $root . '/core/constants.php';
    require_once $root . '/core/recovery-engine.php';
    [, , $case, $site, $kit] = $argv;
    $folders = static fn (): array => glob(sys_get_temp_dir() . '/snapsmack_recovery_*') ?: [];

    final class KitFolderPdo extends PDO
    {
        public ?Closure $onQuery = null;
        public function query(string $query, ?int $fetchMode = null, mixed ...$args): PDOStatement|false
        {
            if ($this->onQuery) { $f = $this->onQuery; $this->onQuery = null; $f(); }
            throw new PDOException('fixture: no database here');
        }
    }
    $pdo = new KitFolderPdo('sqlite::memory:');
    $out = ['during' => [], 'threw' => false];
    if ($case === 'two') {
        $pdo->onQuery = static function () use (&$out, $folders, $site, $kit): void {
            $inner = new KitFolderPdo('sqlite::memory:');
            $inner->onQuery = static function () use (&$out, $folders): void {
                foreach ($folders() as $f) {
                    $out['during'][basename($f)] = count(glob($f . '/*/manifest.json') ?: glob($f . '/manifest.json') ?: []);
                }
            };
            (new SnapSmackRecovery($inner, $site))->importRecoveryKit($kit);
            $out['first_still_there'] = count($folders());
        };
    } elseif ($case === 'throws') {
        $pdo->onQuery = static function (): void { throw new LogicException('fixture'); };
    }
    ob_start();
    try {
        $r = (new SnapSmackRecovery($pdo, $site))->importRecoveryKit($kit);
    } catch (LogicException $e) {
        $r = [];
        $out['threw'] = true;
    }
    ob_end_clean();
    echo json_encode($out + ['refused' => $r['refused'] ?? null, 'errors' => $r['errors'] ?? [], 'left' => count($folders())]);
    exit(0);
}

$failures = 0;
$check = static function (string $name, bool $ok, string $saw = '') use (&$failures): void {
    echo ($ok ? '  PASS  ' : '  FAIL  ') . $name . "\n";
    if (!$ok) { $failures++; if ($saw !== '') echo "          saw: {$saw}\n"; }
};
$work = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ss2224-' . bin2hex(random_bytes(4));
mkdir($work . '/temp', 0777, true);
mkdir($work . '/site', 0777, true);
$kit = static function (string $name, string $manifest) use ($work): string {
    $p = new PharData($work . '/' . $name . '.tar');
    $p->addFromString('kit/' . ($manifest === '' ? 'notes.txt' : 'manifest.json'), $manifest === '' ? 'no manifest' : $manifest);
    return $work . '/' . $name . '.tar';
};
$good = $kit('good', (string)json_encode(['export_type' => 'recovery_kit', 'site_name' => 'Fixture',
    'export_date' => '2027-01-01', 'snapsmack_version' => '0.7.1056D']));
$run = static function (string $case, string $kitPath, ?string $temp = null) use ($work): array {
    $temp ??= $work . DIRECTORY_SEPARATOR . 'temp';
    $env = ['TMP' => $temp, 'TEMP' => $temp, 'TMPDIR' => $temp] + getenv();
    $p = proc_open([PHP_BINARY, __FILE__, 'child', $case, $work . '/site', $kitPath],
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env);
    $stdout = (string)stream_get_contents($pipes[1]);
    $stderr = (string)stream_get_contents($pipes[2]);
    proc_close($p);
    return json_decode($stdout, true) ?? ['broken' => substr($stdout . $stderr, 0, 400)];
};

$r = $run('two', $good);
$check('two imports at once unpack into two folders, each holding its own kit', array_values($r['during'] ?? []) === [1, 1], json_encode($r));
$check('the second import ending leaves the first kit in place', ($r['first_still_there'] ?? null) === 1, json_encode($r));
$check('both folders are gone afterwards', ($r['left'] ?? null) === 0, json_encode($r));

foreach ([
    'no manifest'       => ['plain', $kit('none', '')],
    'a broken manifest' => ['plain', $kit('bad', '{not json')],
    'a refused kit'     => ['plain', $good],
] as $what => [$case, $path]) {
    $r = $run($case, $path);
    $check("{$what}: refused, and nothing is left behind",
        ($r['refused'] ?? null) === true && ($r['errors'] ?? []) !== [] && ($r['left'] ?? null) === 0, json_encode($r));
}
$notAKit = $work . '/junk.tar';
file_put_contents($notAKit, 'not an archive');
$r = $run('plain', $notAKit);
$check('a file that is not an archive: refused, and nothing is left behind',
    ($r['refused'] ?? null) === true && ($r['left'] ?? null) === 0, json_encode($r));
$r = $run('throws', $good);
$check('an import that throws: nothing is left behind', ($r['threw'] ?? null) === true && ($r['left'] ?? null) === 0, json_encode($r));

$remove = static function (string $dir) use (&$remove): void {
    foreach (array_diff(scandir($dir) ?: [], ['.', '..']) as $f) {
        is_dir($dir . '/' . $f) ? $remove($dir . '/' . $f) : @unlink($dir . '/' . $f);
    }
    @rmdir($dir);
};
$remove($work);
echo $failures ? "FAILED: {$failures}\n" : "Every kit import has a folder of its own and leaves none behind.\n";
exit($failures ? 1 : 0);

// ===== SNAPSMACK EOF =====
