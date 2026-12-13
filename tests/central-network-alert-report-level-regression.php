<?php
declare(strict_types=1);
// SNAPSMACK_EOF_HEADER: keep the canonical last line.

// Central network alert, stage 1 (PM room 16965): a breach report is still
// accepted and stored, but no report changes the alert level by itself. Only
// the hub owner's manual control does. Runs the real ?route=report over HTTP,
// in BOTH handlers that carry it: smack-central/sc-network-api.php and the
// separate web-root copy projects/snapsmack-ca/sc-network-api.php (the address
// sites report to by default). Canonical Central schema, disposable MariaDB,
// reports arriving from distinct addresses, the way the old automatic
// escalation was triggered.
if (!in_array('mysql', PDO::getAvailableDrivers(), true)) {
    if (getenv('SNAPSMACK_CENTRAL_REPORT_REEXEC')) {
        fwrite(STDERR, "pdo_mysql is required.\n");
        exit(1);
    }
    putenv('SNAPSMACK_CENTRAL_REPORT_REEXEC=1');
    passthru(escapeshellarg(PHP_BINARY) . ' -d extension=pdo_mysql ' . escapeshellarg(__FILE__), $status);
    exit($status);
}

$bin = (string)getenv('SNAPSMACK_MARIADB_BIN');
$windows = PHP_OS_FAMILY === 'Windows';
$suffix = $windows ? '.exe' : '';
$tmp = sys_get_temp_dir() . '/central-report-' . bin2hex(random_bytes(8));
$source = dirname(__DIR__);
$pool = [];
$fails = [];
$assert = static function (string $label, bool $result) use (&$fails): void {
    echo ($result ? 'PASS ' : 'FAIL ') . $label . "\n";
    if (!$result) {
        $fails[] = $label;
    }
};

function central_report_port(): int {
    $socket = stream_socket_server('tcp://127.0.0.1:0');
    if (!$socket) {
        throw new RuntimeException('Could not reserve a loopback port');
    }
    $address = stream_socket_get_name($socket, false);
    fclose($socket);
    return (int)substr(strrchr($address, ':'), 1);
}

/** POST a report as if it came from $ip; returns [HTTP status, decoded body]. */
function central_report_post(int $port, string $router, string $ip, array $body, string $signature = ''): array {
    $header = "Content-Type: application/json\r\nX-Fixture-Remote-Addr: {$ip}\r\n";
    if ($signature !== '') {
        $header .= "X-SnapSmack-Report-Signature: {$signature}\r\n";
    }
    $context = stream_context_create(['http' => [
        'method' => 'POST', 'ignore_errors' => true, 'timeout' => 10,
        'header' => $header,
        'content' => json_encode($body, JSON_THROW_ON_ERROR),
    ]]);
    $raw = (string)file_get_contents("http://127.0.0.1:{$port}/{$router}?route=report", false, $context);
    return [(int)substr($http_response_header[0] ?? '', 9, 3), json_decode($raw, true)];
}

try {
    $installer = $bin . '/mariadb-install-db' . $suffix;
    $daemon = $bin . '/mariadbd' . $suffix;
    if ($bin === '' || !is_file($installer) || !is_file($daemon)) {
        throw new RuntimeException('Set SNAPSMACK_MARIADB_BIN to the disposable MariaDB fixture binaries');
    }
    mkdir($tmp . '/db', 0700, true);
    mkdir($tmp . '/www/smack-central', 0700, true);
    $dbPort = central_report_port();
    $webPort = central_report_port();
    $password = $windows ? bin2hex(random_bytes(20)) : '';
    $log = $tmp . '/fixture.log';
    $descriptors = [0 => ['pipe', 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']];

    $install = [$installer, '--datadir=' . $tmp . '/db'];
    $install = $windows
        ? array_merge($install, ['--port=' . $dbPort, '--password=' . $password, '--silent'])
        : array_merge($install, ['--auth-root-authentication-method=normal', '--skip-test-db']);
    $setup = proc_open($install, $descriptors, $pipes);
    if (!is_resource($setup)) {
        throw new RuntimeException('MariaDB fixture installer could not start');
    }
    fclose($pipes[0]);
    if (proc_close($setup) !== 0) {
        throw new RuntimeException('MariaDB fixture installer failed');
    }
    $command = $windows
        ? [$daemon, '--defaults-file=' . $tmp . '/db/my.ini']
        : [$daemon, '--no-defaults', '--datadir=' . $tmp . '/db', '--port=' . $dbPort, '--socket=' . $tmp . '/db.sock'];
    $process = proc_open(array_merge($command, ['--bind-address=127.0.0.1']), $descriptors, $pipes);
    if (!is_resource($process)) {
        throw new RuntimeException('MariaDB fixture daemon could not start');
    }
    fclose($pipes[0]);
    $pool[] = $process;
    $db = null;
    for ($i = 0; $i < 100; $i++) {
        try {
            $db = new PDO("mysql:host=127.0.0.1;port={$dbPort};charset=utf8mb4", 'root', $password,
                [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            break;
        } catch (PDOException $e) {
            usleep(100000);
        }
    }
    if ($db === null) {
        throw new RuntimeException('MariaDB fixture did not answer');
    }

    // The canonical Central schema, not a hand-written copy of it.
    $db->exec('CREATE DATABASE `central` CHARACTER SET utf8mb4');
    $db->exec('USE `central`');
    $schema = (string)file_get_contents($source . '/smack-central/schemas/sc-smackcent-canonical.sql');
    foreach (['sc_network_alert_state', 'sc_network_alert_reports', 'sc_push_subscribers',
              'sc_network_alert_reporting_sites', 'sc_network_alert_report_votes'] as $table) {
        if (!preg_match('/CREATE TABLE IF NOT EXISTS `' . $table . '`\s*\(.*?\) ENGINE=[^;]+;/s', $schema, $m)) {
            throw new RuntimeException("Missing table in Central canonical schema: {$table}");
        }
        $db->exec($m[0]);
    }
    if (preg_match('/INSERT IGNORE INTO `sc_network_alert_state`[^;]+;/s', $schema, $m)) {
        $db->exec($m[0]);
    }

    // Central's own files laid out as on the host; only the configuration and
    // the two routers are the fixture's.
    foreach (['sc-network-api.php', 'sc-db.php', 'sc-network-fanout.php', 'sc-network-signed-reports.php'] as $file) {
        copy($source . '/smack-central/' . $file, $tmp . '/www/smack-central/' . $file);
    }
    copy($source . '/projects/snapsmack-ca/sc-network-api.php', $tmp . '/www/sc-network-api.php');
    file_put_contents($tmp . '/www/smack-central/sc-config.php', '<?php'
        . "\ndefine('SC_DB_HOST', '127.0.0.1;port={$dbPort}');"
        . "\ndefine('SC_DB_NAME', 'central');"
        . "\ndefine('SC_DB_USER', 'root');"
        . "\ndefine('SC_DB_PASS', " . var_export($password, true) . ");\n");
    // The built-in server always reports 127.0.0.1; the router lets each
    // fixture request arrive from its own address, as distinct sites would.
    $handlers = ['smack-central handler' => 'smack-central/sc-network-api.php',
                 'web-root handler' => 'sc-network-api.php'];
    foreach (array_values($handlers) as $i => $file) {
        file_put_contents($tmp . "/www/fixture-router-{$i}.php", '<?php'
            . "\n\$_SERVER['REMOTE_ADDR'] = \$_SERVER['HTTP_X_FIXTURE_REMOTE_ADDR'] ?? '127.0.0.1';"
            . "\nrequire __DIR__ . '/{$file}';\n");
    }

    $process = proc_open([PHP_BINARY, '-d', 'extension=pdo_mysql', '-S', "127.0.0.1:{$webPort}",
        '-t', $tmp . '/www'], $descriptors, $pipes);
    if (!is_resource($process)) {
        throw new RuntimeException('PHP Central fixture could not start');
    }
    fclose($pipes[0]);
    $pool[] = $process;
    for ($i = 0; $i < 50; $i++) {
        $connection = @fsockopen('127.0.0.1', $webPort);
        if ($connection) {
            fclose($connection);
            break;
        }
        usleep(100000);
    }

    $level = static fn (): array => $db->query('SELECT level, set_by FROM sc_network_alert_state WHERE id = 1')
        ->fetch(PDO::FETCH_ASSOC) ?: ['level' => '(none)', 'set_by' => '(none)'];
    $stored = static fn (): int => (int)$db->query('SELECT COUNT(*) FROM sc_network_alert_reports')->fetchColumn();
    $report = static fn (int $n): array => [
        'site_name' => "Fixture site {$n}", 'site_url' => "https://fixture-{$n}.example/",
        'affected_files' => ['index.php'], 'file_hashes' => ['index.php' => str_repeat('a', 64)],
    ];

    require_once $source . '/core/network-alert-reporting-key.php';
    $i = 0;
    foreach ($handlers as $name => $file) {
        $router = "fixture-router-{$i}.php";
        $net = 50 + 10 * $i++;
        $db->exec('TRUNCATE TABLE sc_network_alert_reports');
        $db->exec("UPDATE sc_network_alert_state SET level = 'green', set_by = 'manual' WHERE id = 1");
        $assert("{$name}: the fixture starts at Green", $level()['level'] === 'green');

        // Six reports from six distinct addresses inside the window: the old
        // code went to Slow at 2 and Fast at 5.
        $accepted = true;
        for ($n = 1; $n <= 6; $n++) {
            [$code, $body] = central_report_post($webPort, $router, "198.51.{$net}.{$n}", $report($n));
            $accepted = $accepted && $code === 200 && ($body['received'] ?? false) === true;
        }
        $assert("{$name}: every report is accepted (HTTP 200, received)", $accepted);
        $assert("{$name}: every report is stored", $stored() === 6);
        $after = $level();
        $assert("{$name}: six distinct sources leave the level at Green", $after['level'] === 'green');
        $assert("{$name}: nothing set the level automatically", $after['set_by'] !== 'auto');

        // From a level the hub owner set by hand, reports do not raise it.
        $db->exec("UPDATE sc_network_alert_state SET level = 'yellow_slow', set_by = 'manual' WHERE id = 1");
        for ($n = 7; $n <= 12; $n++) {
            central_report_post($webPort, $router, "198.51.{$net}.{$n}", $report($n));
        }
        $held = $level();
        $assert("{$name}: a manual Yellow Slow stays Yellow Slow under reports",
            $held['level'] === 'yellow_slow' && $held['set_by'] === 'manual');

        // The per-address limit is unchanged: a fourth report in the hour is refused.
        $codes = [];
        for ($n = 0; $n < 4; $n++) {
            [$codes[]] = central_report_post($webPort, $router, "203.0.113.{$net}", $report(99));
        }
        $assert("{$name}: the per-address limit still refuses the fourth report in an hour",
            $codes === [200, 200, 200, 429]);

        $signed = $report(200 + $i);
        $signed['report_id'] = bin2hex(random_bytes(16));
        $signed['detected_at'] = '2020-01-01T00:00:00+00:00';
        $seed = random_bytes(SODIUM_CRYPTO_SIGN_SEEDBYTES);
        $key = sodium_crypto_sign_publickey(sodium_crypto_sign_seed_keypair($seed));
        $db->prepare(
            'INSERT INTO sc_network_alert_reporting_sites (site_url, public_key, approved_by, approved_at)
             VALUES (?, ?, 1, UTC_TIMESTAMP(6))'
        )->execute([$signed['site_url'], bin2hex($key)]);
        $signature = nalert_report_signature(
            json_encode($signed, JSON_THROW_ON_ERROR),
            $seed
        );
        $first = central_report_post($webPort, $router, '127.0.0.1', $signed, $signature);
        $second = central_report_post($webPort, $router, '127.0.0.1', $signed, $signature);
        $unverified = $signed;
        $unverified['site_name'] = 'Different fixture metadata';
        $third = central_report_post($webPort, $router, '127.0.0.1', $unverified, $signature);
        $assert("{$name}: verified, repeated and unverified receipts are recorded successfully",
            [$first[0], $second[0], $third[0]] === [200, 200, 200]);
        $verify = $db->prepare('SELECT receipt_status, reported_at FROM sc_network_alert_reports WHERE report_id = ? ORDER BY id');
        $verify->execute([$signed['report_id']]);
        $receipts = $verify->fetchAll(PDO::FETCH_ASSOC);
        $assert("{$name}: receipt statuses and original detection times are preserved",
            array_column($receipts, 'receipt_status') === ['verified', 'replay', 'unverified']
            && array_unique(array_column($receipts, 'reported_at')) === [$signed['detected_at']]);
        $vote = $db->prepare(
            'SELECT COUNT(*) FROM sc_network_alert_report_votes
             WHERE report_id = ? AND arrived_at >= UTC_TIMESTAMP(6) - INTERVAL 1 MINUTE'
        );
        $vote->execute([$signed['report_id']]);
        $assert("{$name}: a legitimate late report contributes exactly one vote by arrival time",
            (int)$vote->fetchColumn() === 1);
    }
} catch (Throwable $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    $fails[] = $e->getMessage();
} finally {
    foreach (array_reverse($pool) as $process) {
        proc_terminate($process);
        proc_close($process);
    }
    if (is_dir($tmp)) {
        $contents = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($tmp, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($contents as $file) {
            $file->isDir() && !$file->isLink() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($tmp);
    }
}
exit($fails === [] ? 0 : 1);
// ===== SNAPSMACK EOF =====
