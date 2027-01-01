<?php
declare(strict_types=1);
/**
 * SS-2230. SMACK CENTRAL keeps an alert broadcast open until every receiver has
 * accepted it, and wrote a new history row for every try. One receiver that
 * never answers made that table grow for ever.
 *
 * The real queue, sender and history code run sixty times against a real
 * MariaDB whose history table starts in the shape 0.7.1053 shipped. Only the
 * network is replaced. Needs SNAPSMACK_MARIADB_BIN; it does not skip.
 *
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 */
if (!extension_loaded('pdo_mysql')) {
    if (getenv('SS2230_REEXEC') === '1') { fwrite(STDERR, "FAIL: no pdo_mysql.\n"); exit(1); }
    putenv('SS2230_REEXEC=1');
    passthru(escapeshellarg(PHP_BINARY) . ' -d extension=pdo_mysql ' . escapeshellarg(__FILE__), $code);
    exit($code);
}
$root = dirname(__DIR__);
$bin = (string)getenv('SNAPSMACK_MARIADB_BIN');
$exe = PHP_OS_FAMILY === 'Windows' ? '.exe' : '';
$null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
if ($bin === '' || !is_file("{$bin}/mariadbd{$exe}")) { fwrite(STDERR, "FAIL: SNAPSMACK_MARIADB_BIN is not set to a MariaDB bin directory.\n"); exit(1); }

$work = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ss2230-' . bin2hex(random_bytes(4));
mkdir($work);
$s = stream_socket_server('tcp://127.0.0.1:0');
$port = (int)substr(strrchr((string)stream_socket_get_name($s, false), ':'), 1);
fclose($s);
$pass = bin2hex(random_bytes(12));
$server = null;
$bad = 0;
$check = static function (string $what, bool $ok) use (&$bad): void { if (!$ok) $bad++; echo ($ok ? 'PASS ' : 'FAIL ') . $what . "\n"; };
try {
    exec(escapeshellarg("{$bin}/mariadb-install-db{$exe}") . ' --datadir=' . escapeshellarg("{$work}/db") . " --port={$port} --password={$pass} --silent 2>&1", $out, $code);
    if ($code !== 0) throw new RuntimeException('database setup failed: ' . implode(' ', array_slice($out, -2)));
    $server = proc_open(["{$bin}/mariadbd{$exe}", "--defaults-file={$work}/db/my.ini", '--bind-address=127.0.0.1', "--port={$port}"],
        [['file', $null, 'r'], ['file', "{$work}/log", 'w'], ['file', "{$work}/log", 'a']], $pipes);
    $db = null;
    for ($i = 0; $i < 100 && !$db; $i++) {
        try { $db = new PDO("mysql:host=127.0.0.1;port={$port}", 'root', $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]); }
        catch (Throwable $e) { usleep(150000); }
    }
    if (!$db) throw new RuntimeException('the database never answered');
    $db->exec('CREATE DATABASE central');
    $db->exec('USE central');
    $schema = (string)file_get_contents($root . '/smack-central/schemas/sc-smackcent-canonical.sql');
    foreach (['sc_network_alert_outbox', 'sc_push_subscribers'] as $table) {
        preg_match('/CREATE TABLE IF NOT EXISTS `' . $table . '`\s*\(.*?\) ENGINE=[^;]+;/s', $schema, $m);
        $db->exec($m[0]);
    }
    $db->exec("CREATE TABLE sc_network_alert_delivery_history (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, delivery_key CHAR(64) NOT NULL,
        level VARCHAR(16) NOT NULL, central_since VARCHAR(50) NOT NULL DEFAULT '', subscriber_id INT UNSIGNED DEFAULT NULL,
        outcome ENUM('issued','delivered','failed') NOT NULL, http_code SMALLINT UNSIGNED DEFAULT NULL,
        recorded_at_utc DATETIME(6) NOT NULL, KEY idx_network_alert_delivery_key (delivery_key)) ENGINE=InnoDB");
    $db->exec("INSERT INTO sc_network_alert_delivery_history (delivery_key, level, subscriber_id, outcome, http_code, recorded_at_utc)
        VALUES (REPEAT('a', 64), 'green', 2, 'failed', 503, '2026-12-01'), (REPEAT('a', 64), 'green', 2, 'failed', 503, '2026-12-02')");
    if (!preg_match('/ALTER TABLE `sc_network_alert_delivery_history`[^;]+;/', $schema, $m)) throw new RuntimeException('no upgrade for the history table');
    $db->exec($m[0]);
    $db->exec($m[0]);
    $old = $db->query("SELECT recorded_at_utc, attempts, last_recorded_at_utc FROM sc_network_alert_delivery_history ORDER BY id")->fetchAll(PDO::FETCH_NUM);
    $check('the upgrade runs twice and leaves old rows with their own times',
        $old === [['2026-12-01 00:00:00.000000', 1, null], ['2026-12-02 00:00:00.000000', 1, null]]);

    define('SC_DB_HOST', 'test'); // the sender refuses to load outside SMACK CENTRAL
    require $root . '/smack-central/sc-network-delivery.php';
    require $root . '/smack-central/sc-network-fanout.php';
    $add = $db->prepare('INSERT INTO sc_push_subscribers (id, site_url, push_url, push_token) VALUES (?, ?, ?, ?)');
    // Three sites on one domain, and one whose stored address is not usable.
    foreach ([1 => 'alice', 2 => 'bob', 3 => 'carol'] as $id => $who) {
        $add->execute([$id, "https://club.example/{$who}", "https://club.example/{$who}/network-alert-push.php", str_repeat((string)$id, 64)]);
    }
    $add->execute([4, 'http://old.example', 'http://old.example/network-alert-push.php', str_repeat('4', 64)]);
    $key = str_repeat('b', 64);
    $db->exec("INSERT INTO sc_network_alert_outbox (delivery_key, level, message, central_since, queued_at)
        VALUES ('{$key}', 'yellow_slow', 'test', '2027-01-01 00:00:00', UTC_TIMESTAMP(6))");

    $bobAnswers = false;
    $sent = [];
    // na_fanout() as the worker calls it, without the network: same log calls, same order.
    $fanout = static function (PDO $db, string $level, string $message, string $since, array $targets, string $key) use (&$bobAnswers, &$sent): void {
        na_log_delivery($db, $key, $level, $since, null, 'issued', null);
        foreach ($targets as $target) {
            $ok = (int)$target['id'] !== 2 || $bobAnswers;
            $sent[(int)$target['id']] = ($sent[(int)$target['id']] ?? 0) + 1;
            na_log_delivery($db, $key, $level, $since, (int)$target['id'], $ok ? 'delivered' : 'failed', $ok ? 200 : 0);
        }
    };
    $run = static fn(): int => na_dispatch_alert_outbox($db,
        static fn(array $entry): array => na_deliver_alert_entry($db, $entry, static fn(string $host): string => "{$host}:443:192.0.2.1", $fanout));
    $row = static function (?int $site, string $outcome) use ($db, $key): array {
        $q = $db->prepare('SELECT attempts, recorded_at_utc < last_recorded_at_utc AS moved, http_code FROM sc_network_alert_delivery_history
            WHERE delivery_key = ? AND subscriber_id <=> ? AND outcome = ?');
        $q->execute([$key, $site, $outcome]);
        return $q->fetchAll(PDO::FETCH_NUM);
    };
    $rows = static fn(): int => (int)$db->query("SELECT COUNT(*) FROM sc_network_alert_delivery_history WHERE delivery_key = '{$key}'")->fetchColumn();

    $run();
    $first = $rows();
    for ($i = 1; $i < 60; $i++) $run();
    $check("sixty runs leave as many rows as one ({$first})", $first === 5 && $rows() === 5);
    $check('the silent site has one row with sixty tries, a first time and a last time', $row(2, 'failed') === [[60, 1, 0]]);
    $check('a site with an unusable address keeps a row of its own', $row(4, 'failed') === [[60, 1, null]]);
    $check('sites on one domain keep separate results, and an accepted alert is sent once',
        $row(1, 'delivered') === [[1, 0, 200]] && $row(3, 'delivered') === [[1, 0, 200]] && $sent === [1 => 1, 2 => 60, 3 => 1]);
    $check('the broadcast is still open for the silent site',
        $db->query("SELECT finished_at FROM sc_network_alert_outbox WHERE delivery_key = '{$key}'")->fetchColumn() === null);
    $bobAnswers = true;
    $run();
    $check('when it answers, that is recorded and the failed tries are kept', $row(2, 'delivered') === [[1, 0, 200]] && $row(2, 'failed') === [[60, 1, 0]]);
    $other = str_repeat('c', 64);
    na_log_delivery($db, $other, 'green', '', 2, 'failed', 503);
    $check('another broadcast gets a row of its own', $row(2, 'failed') === [[60, 1, 0]]
        && (int)$db->query("SELECT attempts FROM sc_network_alert_delivery_history WHERE delivery_key = '{$other}'")->fetchColumn() === 1);
} catch (Throwable $e) {
    $bad++;
    echo 'FAIL ' . $e->getMessage() . "\n";
} finally {
    $db = null;
    if (is_resource($server)) { proc_terminate($server); for ($i = 0; $i < 60 && proc_get_status($server)['running']; $i++) usleep(100000); proc_close($server); }
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($work, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $f) {
        $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
    }
    @rmdir($work);
}
echo $bad ? "FAILED: {$bad}\n" : "PASSED: the alert history holds one row per broadcast, receiver and outcome.\n";
exit($bad ? 1 : 0);
// ===== SNAPSMACK EOF =====
