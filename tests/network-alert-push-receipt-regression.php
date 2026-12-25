<?php
declare(strict_types=1);
// SNAPSMACK_EOF_HEADER: keep the canonical last line.

// SS-1743: real receiver requests and receipt storage in disposable MariaDB.
if (!in_array('mysql', PDO::getAvailableDrivers(), true)) {
    if (getenv('SNAPSMACK_RECEIPT_MYSQL_REEXEC')) {
        fwrite(STDERR, "pdo_mysql is required.\n");
        exit(1);
    }
    putenv('SNAPSMACK_RECEIPT_MYSQL_REEXEC=1');
    passthru(escapeshellarg(PHP_BINARY) . ' -d extension=pdo_mysql ' . escapeshellarg(__FILE__), $status);
    exit($status);
}

$bin = (string)getenv('SNAPSMACK_MARIADB_BIN');
$windows = PHP_OS_FAMILY === 'Windows';
$suffix = $windows ? '.exe' : '';
$tmp = sys_get_temp_dir() . '/ss1743-' . bin2hex(random_bytes(8));
$source = dirname(__DIR__);
$pool = [];
$tokens = [];
$fails = [];
$assert = static function (string $label, bool $result) use (&$fails): void {
    echo ($result ? 'PASS ' : 'FAIL ') . $label . "\n";
    if (!$result) {
        $fails[] = $label;
    }
};

function receipt_test_port(): int {
    $socket = stream_socket_server('tcp://127.0.0.1:0');
    if (!$socket) {
        throw new RuntimeException('Could not reserve a loopback port');
    }
    $address = stream_socket_get_name($socket, false);
    fclose($socket);
    return (int)substr(strrchr($address, ':'), 1);
}

function receipt_test_table(string $schema, string $table): string {
    if (!preg_match('/CREATE TABLE IF NOT EXISTS `' . preg_quote($table, '/') . '`\s*\(.*?\) ENGINE=[^;]+;/s', $schema, $matches)) {
        throw new RuntimeException("Missing table in canonical schema: {$table}");
    }
    return $matches[0];
}

function receipt_test_request(string $url, string $token, array $body): int {
    if (!str_starts_with($url, 'http://127.0.0.1:')) {
        throw new RuntimeException('Fixture URL must be loopback');
    }
    $context = stream_context_create(['http' => [
        'method' => 'POST', 'ignore_errors' => true, 'timeout' => 5,
        'header' => "Content-Type: application/json\r\nAuthorization: Bearer {$token}\r\n",
        'content' => json_encode($body, JSON_THROW_ON_ERROR),
    ]]);
    file_get_contents($url, false, $context);
    return (int)substr($http_response_header[0] ?? '', 9, 3);
}

try {
    $installer = $bin . '/mariadb-install-db' . $suffix;
    $daemon = $bin . '/mariadbd' . $suffix;
    if ($bin === '' || !is_file($installer) || !is_file($daemon)) {
        throw new RuntimeException('Set SNAPSMACK_MARIADB_BIN to the disposable MariaDB fixture binaries');
    }
    mkdir($tmp . '/db', 0700, true);
    mkdir($tmp . '/site', 0700, true);
    $dbPort = receipt_test_port();
    $webPort = receipt_test_port();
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
            $db = new PDO("mysql:host=127.0.0.1;port={$dbPort};charset=utf8mb4", 'root', $password);
            break;
        } catch (PDOException $e) {
            usleep(100000);
        }
    }
    if ($db === null) {
        throw new RuntimeException('MariaDB fixture did not answer');
    }

    $schema = file_get_contents($source . '/database/schema/snapsmack_canonical.sql');
    $migration = file_get_contents($source . '/migrations/migrate-network-alert-receipts.sql');
    $ddl = receipt_test_table($schema, 'snap_network_alert_receipts');
    $oldDdl = receipt_test_table($migration, 'snap_network_alert_receipts');
    $receiptMessageMigration = file_get_contents($source . '/migrations/migrate-network-receipt-message.sql');
    $assert('history migration adds the only new column to the existing receipt table',
        preg_replace('/^.*`message`.*\R/m', '', $ddl) === $oldDdl
        && str_contains($receiptMessageMigration, "ADD COLUMN IF NOT EXISTS `message` VARCHAR(500) NOT NULL DEFAULT '' AFTER `central_since`"));
    foreach (['standard_fresh' => $ddl, 'fedistructure_upgrade' => $migration] as $name => $receipts) {
        $db->exec("CREATE DATABASE `{$name}`");
        $db->exec("USE `{$name}`");
        $db->exec(receipt_test_table($schema, 'snap_settings'));
        $db->exec(receipt_test_table($schema, 'snap_smackback_log'));
        $db->exec($receipts);
        $db->exec($receipts);
        $db->exec($receiptMessageMigration);
        $db->exec($receiptMessageMigration);
        $token = bin2hex(random_bytes(32));
        $db->prepare("INSERT INTO snap_settings (setting_key,setting_val) VALUES
            ('network_alert_push_enabled','1'),('network_alert_push_registered','1'),
            ('network_alert_push_token',?)")->execute([$token]);
        mkdir($tmp . "/site/{$name}/core", 0700, true);
        file_put_contents($tmp . "/site/{$name}/core/db.php",
            '<?php $pdo = new PDO(' . var_export("mysql:host=127.0.0.1;port={$dbPort};dbname={$name};charset=utf8mb4", true)
            . ',"root",' . var_export($password, true) . ');');
        copy($source . '/network-alert-push.php', $tmp . "/site/{$name}/network-alert-push.php");
        $tokens[$name] = $token;
    }

    $process = proc_open([PHP_BINARY, '-d', 'extension=pdo_mysql', '-S', "127.0.0.1:{$webPort}",
        '-t', $tmp . '/site'], $descriptors, $pipes);
    if (!is_resource($process)) {
        throw new RuntimeException('PHP receiver fixture could not start');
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

    foreach ($tokens as $name => $token) {
        $url = "http://127.0.0.1:{$webPort}/{$name}/network-alert-push.php";
        $db->exec("USE `{$name}`");
        $slow = ['level'=>'yellow_slow', 'since'=>'2026-12-13 00:00:00', 'message'=>'Fixture'];
        $fast = ['level'=>'yellow_fast', 'since'=>'2026-12-13 00:00:01', 'message'=>'Fixture',
            'delivery_key'=>str_repeat('a', 64)];
        $count = static fn () => (int)$db->query('SELECT COUNT(*) FROM snap_network_alert_receipts')->fetchColumn();
        $assert("{$name}: unauthenticated callback records no receipt",
            receipt_test_request($url, str_repeat('0', 64), $slow) === 401 && $count() === 0);
        $assert("{$name}: Yellow Slow records a receipt",
            receipt_test_request($url, $token, $slow) === 200 && $count() === 1);
        $assert("{$name}: Yellow Fast also records a receipt",
            receipt_test_request($url, $token, $fast) === 200 && $count() === 2);
        $assert("{$name}: receipt and application times are ordered",
            (int)$db->query('SELECT COUNT(*) FROM snap_network_alert_receipts WHERE applied_at_utc >= received_at_utc')->fetchColumn() === 2);
        $assert("{$name}: replay does not append or roll back current state",
            receipt_test_request($url, $token, $slow) === 200 && $count() === 2
            && $db->query("SELECT setting_val FROM snap_settings WHERE setting_key='network_alert_status'")->fetchColumn() === 'yellow_fast');
        $assert("{$name}: Central delivery key is retained verbatim",
            $db->query("SELECT delivery_key FROM snap_network_alert_receipts WHERE level='yellow_fast'")->fetchColumn()
                === $fast['delivery_key']);
        $green = ['level'=>'green', 'since'=>'2026-12-13 00:00:02', 'message'=>'Fixture cleared'];
        $db->exec("CREATE TRIGGER fixture_reject_apply BEFORE UPDATE ON snap_network_alert_receipts
            FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'fixture: reject receipt update'");
        $assert("{$name}: rejected receipt rolls back the status change",
            receipt_test_request($url, $token, $green) === 500 && $count() === 2
            && $db->query("SELECT setting_val FROM snap_settings WHERE setting_key='network_alert_status'")->fetchColumn() === 'yellow_fast');
        $db->exec('DROP TRIGGER fixture_reject_apply');
        $assert("{$name}: clearing keeps earlier receipts",
            receipt_test_request($url, $token, $green) === 200 && $count() === 3
            && $db->query("SELECT setting_val FROM snap_settings WHERE setting_key='network_alert_status'")->fetchColumn() === 'green');
        $assert("{$name}: the clear reason and earlier Yellow text remain in receipt history",
            $db->query("SELECT message FROM snap_network_alert_receipts WHERE level='green'")->fetchColumn() === 'Fixture cleared'
            && (int)$db->query("SELECT COUNT(*) FROM snap_network_alert_receipts WHERE message='Fixture'")->fetchColumn() === 2);
        $accepted = [];
        for ($delivery = 4; $delivery <= 12; ++$delivery) {
            $notice = $green;
            $notice['delivery_key'] = hash('sha256', "fixture-receipt-{$delivery}");
            $accepted[] = receipt_test_request($url, $token, $notice);
        }
        $assert("{$name}: all twelve authenticated deliveries from one address record receipts",
            $accepted === array_fill(0, 9, 200) && $count() === 12);
        $assert("{$name}: local SMACKBACK incident table stays independent",
            (int)$db->query('SELECT COUNT(*) FROM snap_smackback_log')->fetchColumn() === 0);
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
