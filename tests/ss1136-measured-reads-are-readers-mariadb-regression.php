<?php
declare(strict_types=1);

// SNAPSMACK_EOF_HEADER
// Last non-empty line must be: // ===== SNAPSMACK EOF =====

/**
 * SS-1136. A visitor who read a page for 10 seconds or more is a reader.
 *
 * Before: the daily bot rule (snapsmack_reclassify_single_direct) flipped every
 * one-page, no-referrer visitor to is_bot = 1, including rows carrying measured
 * reading time, and every Scroll Time reader excludes is_bot = 1, so that
 * reading time left the figure for good. Sean's decision (room 21577): stop
 * flipping measured reads, give back the rows already flipped, rebuild those
 * days' daily rows, leave the oldest (part-purged) day's daily row alone, run
 * by itself after the update, and be safe to run twice.
 *
 * On real MariaDB (the engine the fleet runs), built from canonical:
 *   1. the reclaim, in batches of one day, gives back flipped measured reads,
 *      leaves unmeasured ones and user-agent bots as bots, rebuilds the days it
 *      touched, leaves the oldest day's daily row as it was, and records done;
 *   2. run again it changes nothing;
 *   3. the daily rule no longer flips a measured read, and still flips an
 *      unmeasured one;
 *   4. snapsmack_maybe_rollup() starts the reclaim by itself.
 *
 * Needs SNAPSMACK_MARIADB_BIN (C:\snapsmack\fixtures\mariadb-11.4.14-winx64\bin).
 * It does NOT skip: without the fixture it FAILS.
 */

$root = dirname(__DIR__);

if (!in_array('mysql', PDO::getAvailableDrivers(), true)) {
    if (getenv('SNAPSMACK_PDO_MYSQL_REEXEC') === '1') {
        fwrite(STDERR, "FAIL: pdo_mysql is not available even with -d extension=pdo_mysql.\n");
        exit(1);
    }
    putenv('SNAPSMACK_PDO_MYSQL_REEXEC=1');
    $code = 0;
    passthru(escapeshellarg(PHP_BINARY) . ' -d extension=pdo_mysql ' . escapeshellarg(__FILE__), $code);
    exit($code);
}

$binDir = (string)getenv('SNAPSMACK_MARIADB_BIN');
$needed = PHP_OS_FAMILY === 'Windows' ? ['mariadb-install-db.exe', 'mariadbd.exe'] : ['mariadb-install-db', 'mariadbd'];
if ($binDir === '' || !is_dir($binDir)) {
    fwrite(STDERR, "FAIL: SNAPSMACK_MARIADB_BIN is not set to a MariaDB bin directory. This test does not skip.\n");
    exit(1);
}
foreach ($needed as $exe) {
    if (!is_file($binDir . DIRECTORY_SEPARATOR . $exe)) {
        fwrite(STDERR, "FAIL: {$exe} is not in SNAPSMACK_MARIADB_BIN ({$binDir}).\n");
        exit(1);
    }
}

$fails = [];
$checks = 0;
$check = static function (string $what, bool $ok, string $saw = '') use (&$fails, &$checks): void {
    $checks++;
    echo ($ok ? '  PASS  ' : '  FAIL  ') . $what . ($ok || $saw === '' ? '' : "\n          saw: {$saw}") . "\n";
    if (!$ok) $fails[] = $what;
};
$rmtree = static function (string $path) use (&$rmtree): void {
    if (!is_dir($path)) { @unlink($path); return; }
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $item) {
        $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
    }
    @rmdir($path);
};

echo "SS-1136: measured reads are readers, on real MariaDB\n\n";
$work = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ss1136-' . bin2hex(random_bytes(4));
$dataDir = $work . DIRECTORY_SEPARATOR . 'mariadb';
$dbLog = $work . DIRECTORY_SEPARATOR . 'mariadb.log';
@mkdir($work, 0777, true);
$sock = stream_socket_server('tcp://127.0.0.1:0');
$port = (int)substr((string)stream_socket_get_name($sock, false), strrpos((string)stream_socket_get_name($sock, false), ':') + 1);
fclose($sock);
$password = bin2hex(random_bytes(16));
$nullIn = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
$db = null;
$canonical = $root . '/database/schema/snapsmack_canonical.sql';

try {
    exec(escapeshellarg($binDir . DIRECTORY_SEPARATOR . $needed[0]) . ' --datadir=' . escapeshellarg($dataDir) . ' --port=' . $port
        . ' --password=' . escapeshellarg($password) . ' --silent 2>&1', $out, $code);
    if ($code !== 0) throw new RuntimeException('install-db failed: ' . implode(' | ', array_slice($out, -3)));
    $db = proc_open([$binDir . DIRECTORY_SEPARATOR . $needed[1], '--defaults-file=' . $dataDir . DIRECTORY_SEPARATOR . 'my.ini',
                     '--bind-address=127.0.0.1', '--port=' . $port],
                    [0 => ['file', $nullIn, 'r'], 1 => ['file', $dbLog, 'w'], 2 => ['file', $dbLog, 'a']], $pipes);
    $dsn = "mysql:host=127.0.0.1;port={$port};charset=utf8mb4";
    $admin = null;
    for ($i = 0; $i < 100 && $admin === null; $i++) {
        try { $admin = new PDO($dsn, 'root', $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]); } catch (Throwable $e) { usleep(150000); }
    }
    if ($admin === null) throw new RuntimeException('mariadbd never answered; see ' . $dbLog);
    $client = $binDir . DIRECTORY_SEPARATOR . (PHP_OS_FAMILY === 'Windows' ? 'mariadb.exe' : 'mariadb');
    $load = static function (string $dbName) use ($admin, $client, $port, $password, $canonical): PDO {
        $admin->exec("CREATE DATABASE {$dbName} CHARACTER SET utf8mb4");
        $p = proc_open([$client, '-h', '127.0.0.1', '-P', (string)$port, '-u', 'root', $dbName],
            [0 => ['file', $canonical, 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $lp, null, array_merge(getenv(), ['MYSQL_PWD' => $password]));
        $msg = stream_get_contents($lp[1]) . stream_get_contents($lp[2]);
        if (proc_close($p) !== 0) throw new RuntimeException('canonical schema did not load: ' . trim($msg));
        return new PDO("mysql:host=127.0.0.1;port={$port};charset=utf8mb4;dbname={$dbName}", 'root', $password,
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    };

    require_once $root . '/core/stats-logger.php';

    $day = static fn(int $ago): string => date('Y-m-d', strtotime("-{$ago} days"));
    $D0 = $day(10);   // oldest day held: part-purged in real life
    $D1 = $day(5);
    $D2 = $day(3);
    $D3 = $day(2);    // a day the new rule rolls up for the first time

    $hit = static function (PDO $pdo, string $date, string $ip, array $f = []): void {
        $pdo->prepare("INSERT INTO snap_stats (hit_at, page_type, image_id, referrer_host, ip_hash, is_bot, dwell_ms, bot_reason)
                       VALUES (?, ?, ?, ?, ?, ?, ?, ?)")
            ->execute([$date . ' ' . ($f['time'] ?? '12:00:00'), $f['type'] ?? 'landing', $f['image'] ?? null,
                       $f['ref'] ?? null, $ip, $f['bot'] ?? 0, $f['dwell'] ?? null, $f['reason'] ?? null]);
    };
    $botOf = static function (PDO $pdo, string $ip): array {
        $q = $pdo->prepare("SELECT is_bot, bot_reason FROM snap_stats WHERE ip_hash = ?");
        $q->execute([$ip]);
        return $q->fetch(PDO::FETCH_ASSOC) ?: [];
    };
    $daily = static function (PDO $pdo, string $date): array {
        $q = $pdo->prepare("SELECT total_views, unique_visitors, bot_views, top_image_id FROM snap_stats_daily WHERE stat_date = ?");
        $q->execute([$date]);
        return array_map('intval', $q->fetch(PDO::FETCH_ASSOC) ?: []);
    };
    $setting = static function (PDO $pdo, string $key) {
        $q = $pdo->prepare("SELECT setting_val FROM snap_settings WHERE setting_key = ?");
        $q->execute([$key]);
        return $q->fetchColumn();
    };
    $scrollSeconds = static function (PDO $pdo): int {
        // The Scroll Time readers' own filter (smack-multisite-stats.php, core/multisite-api.php).
        return (int)$pdo->query("SELECT COALESCE(SUM(dwell_ms), 0) / 1000 FROM snap_stats
                                 WHERE is_bot = 0 AND dwell_ms >= 10000 AND page_type IN ('landing','archive')")->fetchColumn();
    };

    // ── A site as the old rule left it ─────────────────────────────────
    $pdo = $load('site');
    $hit($pdo, $D0, 'd0-reader',   ['bot' => 1, 'reason' => 'single-direct', 'dwell' => 30000]);
    $hit($pdo, $D1, 'd1-reader',   ['bot' => 1, 'reason' => 'single-direct', 'dwell' => 25000]);
    $hit($pdo, $D1, 'd1-fetcher',  ['bot' => 1, 'reason' => 'single-direct']);
    $hit($pdo, $D1, 'd1-uabot',    ['bot' => 1, 'dwell' => 50000]);
    $hit($pdo, $D1, 'd1-browser',  ['time' => '09:00:00', 'dwell' => 40000, 'ref' => 'example.org']);
    $hit($pdo, $D1, 'd1-browser',  ['time' => '09:05:00', 'type' => 'image', 'image' => 4]);
    $hit($pdo, $D2, 'd2-reader',   ['bot' => 1, 'reason' => 'single-direct', 'dwell' => 12000, 'type' => 'image', 'image' => 7]);
    $hit($pdo, $D2, 'd2-short',    ['bot' => 1, 'reason' => 'single-direct', 'dwell' => 9999]);
    foreach ([$D0 => [999, 999, 999], $D1 => [2, 1, 3], $D2 => [0, 0, 2]] as $d => [$v, $u, $b]) {
        $pdo->prepare("INSERT INTO snap_stats_daily (stat_date, total_views, unique_visitors, bot_views) VALUES (?, ?, ?, ?)")
            ->execute([$d, $v, $u, $b]);
    }
    $scrollBefore = $scrollSeconds($pdo);

    // ── 1. The reclaim, one day per call ───────────────────────────────
    $first = snapsmack_reclaim_measured_reads($pdo, 1);
    $check('the first call rebuilds one day and stops', $first === 1, (string)$first);
    $check('after one call the work is not marked done', $setting($pdo, 'stats_measured_reads_reclaimed') === false);
    $pendingAfterFirst = json_decode((string)$setting($pdo, 'stats_measured_reads_pending'), true);
    $check('the days still to rebuild are recorded, so an interrupted run carries on', $pendingAfterFirst === [$D2],
        json_encode($pendingAfterFirst));
    $second = snapsmack_reclaim_measured_reads($pdo, 1);
    $check('the second call rebuilds the remaining day', $second === 1, (string)$second);
    $check('then it is marked done with today\'s date', $setting($pdo, 'stats_measured_reads_reclaimed') === date('Y-m-d'),
        (string)$setting($pdo, 'stats_measured_reads_reclaimed'));
    $check('and the to-do list is removed', $setting($pdo, 'stats_measured_reads_pending') === false);

    $check('a flipped reader with 25 s of reading is a reader again',
        $botOf($pdo, 'd1-reader') === ['is_bot' => 0, 'bot_reason' => null], json_encode($botOf($pdo, 'd1-reader')));
    $check('a flipped reader with exactly 12 s is a reader again',
        $botOf($pdo, 'd2-reader') === ['is_bot' => 0, 'bot_reason' => null], json_encode($botOf($pdo, 'd2-reader')));
    $check('a flipped visitor with 9.999 s stays a bot',
        $botOf($pdo, 'd2-short') === ['is_bot' => 1, 'bot_reason' => 'single-direct'], json_encode($botOf($pdo, 'd2-short')));
    $check('a flipped visitor with no reading at all stays a bot',
        $botOf($pdo, 'd1-fetcher') === ['is_bot' => 1, 'bot_reason' => 'single-direct'], json_encode($botOf($pdo, 'd1-fetcher')));
    $check('a user-agent bot stays a bot whatever its reading time',
        $botOf($pdo, 'd1-uabot') === ['is_bot' => 1, 'bot_reason' => null], json_encode($botOf($pdo, 'd1-uabot')));
    $check('the oldest day\'s row is given back too',
        $botOf($pdo, 'd0-reader') === ['is_bot' => 0, 'bot_reason' => null], json_encode($botOf($pdo, 'd0-reader')));

    $check('day 1 is rebuilt: 3 views, 2 visitors, 2 bot views',
        $daily($pdo, $D1) === ['total_views' => 3, 'unique_visitors' => 2, 'bot_views' => 2, 'top_image_id' => 4],
        json_encode($daily($pdo, $D1)));
    $check('day 2 is rebuilt: 1 view, 1 visitor, 1 bot view, top photo 7',
        $daily($pdo, $D2) === ['total_views' => 1, 'unique_visitors' => 1, 'bot_views' => 1, 'top_image_id' => 7],
        json_encode($daily($pdo, $D2)));
    $check('the oldest, part-purged day\'s daily row is left exactly as it was',
        $daily($pdo, $D0) === ['total_views' => 999, 'unique_visitors' => 999, 'bot_views' => 999, 'top_image_id' => 0],
        json_encode($daily($pdo, $D0)));
    $scrollAfter = $scrollSeconds($pdo);
    $check('Scroll Time gains the reclaimed reading (25 s + 30 s on landing pages)', $scrollAfter - $scrollBefore === 55,
        "before {$scrollBefore}, after {$scrollAfter}");

    // ── 2. Run twice ───────────────────────────────────────────────────
    $snap = static function (PDO $pdo): string {
        return json_encode([
            $pdo->query("SELECT ip_hash, is_bot, bot_reason FROM snap_stats ORDER BY id")->fetchAll(PDO::FETCH_ASSOC),
            $pdo->query("SELECT stat_date, total_views, unique_visitors, bot_views, top_image_id FROM snap_stats_daily ORDER BY stat_date")->fetchAll(PDO::FETCH_ASSOC),
        ]);
    };
    $before = $snap($pdo);
    $again = snapsmack_reclaim_measured_reads($pdo, 31);
    $check('run again, it rebuilds nothing', $again === 0, (string)$again);
    $check('run again, no row and no daily total changes', $snap($pdo) === $before);
    $pdo->exec("DELETE FROM snap_settings WHERE setting_key = 'stats_measured_reads_reclaimed'");
    $before = $snap($pdo);
    snapsmack_reclaim_measured_reads($pdo, 31);
    $check('even with its done marker removed, a second run changes nothing', $snap($pdo) === $before);

    // ── 3. The daily rule from now on ──────────────────────────────────
    $hit($pdo, $D3, 'd3-reader',  ['dwell' => 15000]);
    $hit($pdo, $D3, 'd3-glance',  ['dwell' => 3000]);
    $hit($pdo, $D3, 'd3-nothing', []);
    snapsmack_rollup_daily($pdo, $D3);
    $check('the daily rule no longer flips a one-page visitor with 15 s of reading',
        $botOf($pdo, 'd3-reader') === ['is_bot' => 0, 'bot_reason' => null], json_encode($botOf($pdo, 'd3-reader')));
    $check('it still flips a one-page visitor with 3 s',
        $botOf($pdo, 'd3-glance') === ['is_bot' => 1, 'bot_reason' => 'single-direct'], json_encode($botOf($pdo, 'd3-glance')));
    $check('it still flips a one-page visitor with no reading time',
        $botOf($pdo, 'd3-nothing') === ['is_bot' => 1, 'bot_reason' => 'single-direct'], json_encode($botOf($pdo, 'd3-nothing')));
    $check('day 3 counts the reader: 1 view, 1 visitor, 2 bot views',
        $daily($pdo, $D3) === ['total_views' => 1, 'unique_visitors' => 1, 'bot_views' => 2, 'top_image_id' => 0],
        json_encode($daily($pdo, $D3)));

    // ── A site with nothing to give back ───────────────────────────────
    $quiet = $load('quiet');
    $hit($quiet, $D1, 'q-fetcher', ['bot' => 1, 'reason' => 'single-direct']);
    $check('a site with nothing to give back rebuilds nothing', snapsmack_reclaim_measured_reads($quiet, 31) === 0);
    $check('and is marked "none", not a date, so its stats page announces no rise',
        $setting($quiet, 'stats_measured_reads_reclaimed') === 'none', (string)$setting($quiet, 'stats_measured_reads_reclaimed'));

    // ── A recount that fails is retried, not marked done ───────────────
    $fail = $load('fail');
    $hit($fail, $D0, 'f0', ['dwell' => 1000]);
    $hit($fail, $D2, 'f2-reader', ['bot' => 1, 'reason' => 'single-direct', 'dwell' => 20000]);
    $fail->exec('RENAME TABLE snap_stats_daily TO snap_stats_daily_away');
    $check('a day whose recount fails is not counted as rebuilt', snapsmack_reclaim_measured_reads($fail, 7) === 0);
    $check('and the site is not marked done', $setting($fail, 'stats_measured_reads_reclaimed') === false,
        (string)$setting($fail, 'stats_measured_reads_reclaimed'));
    $check('and the day stays on the list to retry', json_decode((string)$setting($fail, 'stats_measured_reads_pending'), true) === [$D2],
        (string)$setting($fail, 'stats_measured_reads_pending'));
    $fail->exec('RENAME TABLE snap_stats_daily_away TO snap_stats_daily');
    $check('the next page view rebuilds it and finishes',
        snapsmack_reclaim_measured_reads($fail, 7) === 1 && $setting($fail, 'stats_measured_reads_reclaimed') === date('Y-m-d')
        && $daily($fail, $D2) === ['total_views' => 1, 'unique_visitors' => 1, 'bot_views' => 0, 'top_image_id' => 0],
        json_encode([$setting($fail, 'stats_measured_reads_reclaimed'), $daily($fail, $D2)]));

    // ── 4. It starts by itself ─────────────────────────────────────────
    $auto = $load('auto');
    $hit($auto, $D0, 'a0', ['dwell' => 1000]);
    $hit($auto, $D2, 'a2-reader', ['bot' => 1, 'reason' => 'single-direct', 'dwell' => 20000]);
    $auto->prepare("INSERT INTO snap_settings (setting_key, setting_val) VALUES ('stats_last_rollup', ?), ('stats_last_purge', ?)")
         ->execute([$day(1), date('Y-m-d')]);
    snapsmack_maybe_rollup($auto);
    $check('a page view after the update starts and finishes the reclaim on a small site',
        $setting($auto, 'stats_measured_reads_reclaimed') === date('Y-m-d')
        && $botOf($auto, 'a2-reader') === ['is_bot' => 0, 'bot_reason' => null]
        && $daily($auto, $D2) === ['total_views' => 1, 'unique_visitors' => 1, 'bot_views' => 0, 'top_image_id' => 0],
        json_encode([$setting($auto, 'stats_measured_reads_reclaimed'), $botOf($auto, 'a2-reader'), $daily($auto, $D2)]));
} catch (Throwable $e) {
    $check('fixture ran: ' . $e->getMessage(), false);
} finally {
    if (isset($admin) && $admin instanceof PDO) { try { $admin->exec('SHUTDOWN'); } catch (Throwable $e) {} }
    if (is_resource($db)) { for ($i = 0; $i < 50; $i++) { $s = proc_get_status($db); if (!$s['running']) break; usleep(100000); } proc_terminate($db); proc_close($db); }
    $rmtree($work);
}

echo $fails ? "FAILED: " . count($fails) . " of {$checks}\n" : "PASS: SS-1136 measured reads are readers ({$checks} checks)\n";
exit($fails ? 1 : 0);
// ===== SNAPSMACK EOF =====
