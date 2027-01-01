<?php
declare(strict_types=1);
// SNAPSMACK_EOF_HEADER: keep the canonical last line.

// Verified receipt and reaction integration through both real handlers in a
// disposable local MariaDB. No external subscribers or production signing keys.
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
function central_report_post(int $port, string $router, string $ip, array $body, string $signature = '', string $route = 'report'): array {
    $header = "Content-Type: application/json\r\nX-Fixture-Remote-Addr: {$ip}\r\n";
    if ($signature !== '') {
        $header .= "X-SnapSmack-Report-Signature: {$signature}\r\n";
    }
    $context = stream_context_create(['http' => [
        'method' => 'POST', 'ignore_errors' => true, 'timeout' => 10,
        'header' => $header,
        'content' => json_encode($body, JSON_THROW_ON_ERROR),
    ]]);
    $raw = (string)file_get_contents("http://127.0.0.1:{$port}/{$router}?route={$route}", false, $context);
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
              'sc_network_alert_reporting_sites', 'sc_network_alert_approved_keys', 'sc_network_alert_report_votes',
              'sc_network_alert_control', 'sc_network_alert_outbox', 'sc_network_alert_settings_history',
              'sc_network_alert_receipt_archive', 'sc_network_alert_archive_state',
              'sc_network_alert_delivery_history',
              'sc_admin_totp', 'sc_admin_users', 'sc_settings'] as $table) {
        if (!preg_match('/CREATE TABLE IF NOT EXISTS `' . $table . '`\s*\(.*?\) ENGINE=[^;]+;/s', $schema, $m)) {
            throw new RuntimeException("Missing table in Central canonical schema: {$table}");
        }
        $db->exec($m[0]);
    }
    if (preg_match('/INSERT IGNORE INTO `sc_network_alert_state`[^;]+;/s', $schema, $m)) {
        $db->exec($m[0]);
    }

    // Start the receipt table at its previous shape with one existing report.
    $db->exec('ALTER TABLE sc_network_alert_reports
        DROP COLUMN reported_at, DROP COLUMN arrival_utc, DROP COLUMN receipt_status,
        DROP COLUMN report_id, DROP COLUMN reporting_site_id');
    $db->exec("INSERT INTO sc_network_alert_reports (site_name) VALUES ('Before migration')");
    if (!preg_match('/ALTER TABLE `sc_network_alert_reports`[^;]+;/s', $schema, $migration)) {
        throw new RuntimeException('Missing additive Central receipt migration');
    }
    $db->exec($migration[0]);
    $db->exec($migration[0]);
    $db->exec("INSERT INTO sc_network_alert_reports (site_name) VALUES ('Old handler after migration')");
    $assert('Central upgrade: additive migration is repeatable and preserves legacy rows and writes',
        $db->query('SELECT site_name, receipt_status FROM sc_network_alert_reports ORDER BY id')->fetchAll(PDO::FETCH_ASSOC)
        === [
            ['site_name' => 'Before migration', 'receipt_status' => 'unsigned'],
            ['site_name' => 'Old handler after migration', 'receipt_status' => 'unsigned'],
        ]);
    $db->exec('TRUNCATE TABLE sc_network_alert_reports');

    // Central's own files laid out as on the host; only the configuration and
    // the two routers are the fixture's.
    foreach (['sc-network-api.php', 'sc-db.php', 'sc-network-fanout.php', 'sc-network-signed-reports.php',
              'sc-network-delivery.php', 'sc-network-push-registration.php', 'sc-network-alert.php', 'sc-auth.php',
              'sc-layout-top.php', 'sc-layout-bottom.php', 'sc-totp.php', 'sc-login.php', 'sc-login-guard.php',
              'sc-account-security.php', 'totp.php'] as $file) {
        copy($source . '/smack-central/' . $file, $tmp . '/www/smack-central/' . $file);
    }
    copy($source . '/projects/snapsmack-ca/sc-network-api.php', $tmp . '/www/sc-network-api.php');
    file_put_contents($tmp . '/www/smack-central/sc-config.php', '<?php'
        . "\ndefine('SC_DB_HOST', '127.0.0.1;port={$dbPort}');"
        . "\ndefine('SC_DB_NAME', 'central');"
        . "\ndefine('SC_DB_USER', 'root');"
        . "\ndefine('SC_SESSION_NAME', 'sc_network_fixture');"
        . "\ndefine('SC_DB_PASS', " . var_export($password, true) . ");\n");
    // The built-in server always reports 127.0.0.1; the router lets each
    // fixture request arrive from its own address, as distinct sites would.
    $handlers = ['smack-central handler' => 'smack-central/sc-network-api.php',
                 'web-root handler' => 'sc-network-api.php'];
    foreach (array_values($handlers) as $i => $file) {
        file_put_contents($tmp . "/www/fixture-router-{$i}.php", '<?php'
            . "\n\$_SERVER['REMOTE_ADDR'] = \$_SERVER['HTTP_X_FIXTURE_REMOTE_ADDR'] ?? '127.0.0.1';"
            . "\nregister_shutdown_function(static function (): void {"
            . "\n    \$implementation = realpath(__DIR__ . '/smack-central/sc-network-api.php');"
            . "\n    \$shared = in_array(\$implementation, get_included_files(), true);"
            . "\n    file_put_contents(__DIR__ . '/dispatch-{$i}.log', \$shared ? 'shared' : 'separate', FILE_APPEND);"
            . "\n});"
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
        'affected_files' => ['index.php'],
        'file_hashes' => ['index.php' => str_repeat('a', 64), '17' => str_repeat('b', 64)],
    ];

    require_once $source . '/core/network-alert.php';
    require_once $source . '/smack-central/sc-network-signed-reports.php';
    require_once $tmp . '/www/smack-central/sc-config.php';
    require_once $source . '/smack-central/sc-network-fanout.php';
    require_once $source . '/smack-central/sc-network-delivery.php';
    require_once $source . '/smack-central/sc-network-push-registration.php';
    $i = 0;
    foreach ($handlers as $name => $file) {
        $router = "fixture-router-{$i}.php";
        $net = 50 + 10 * $i++;
        $db->exec('TRUNCATE TABLE sc_network_alert_reports');
        $db->exec('TRUNCATE TABLE sc_network_alert_report_votes');
        $db->exec('TRUNCATE TABLE sc_network_alert_control');
        $db->exec('TRUNCATE TABLE sc_network_alert_outbox');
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
        $hashes = $db->query('SELECT file_hashes FROM sc_network_alert_reports ORDER BY id LIMIT 1')->fetchColumn();
        $assert("{$name}: report keys are preserved", json_decode((string)$hashes, true) === $report(1)['file_hashes']);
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

        $statusContext = stream_context_create(['http' => [
            'ignore_errors' => true, 'follow_location' => 0, 'timeout' => 10,
        ]]);
        $rawStatus = file_get_contents("http://127.0.0.1:{$webPort}/{$router}?route=status", false, $statusContext);
        $status = json_decode((string)$rawStatus, true);
        $assert("{$name}: status reads the same manually set Yellow",
            (int)substr($http_response_header[0] ?? '', 9, 3) === 200
            && ($status['status'] ?? '') === 'ok' && ($status['level'] ?? '') === 'yellow_slow');

        $subscriber = [
            'uid' => str_repeat('a', 32),
            'site_url' => "https://fixture-{$net}.example",
            'site_name' => 'Local fixture',
            'push_token' => str_repeat('b', 64),
            'push_url' => "https://fixture-{$net}.example/network-alert-push.php",
        ];
        $ip = "203.0.113.{$net}";
        [$code, $body] = central_report_post($webPort, $router, $ip, $subscriber, '', 'register');
        $assert("{$name}: register accepts the fixture", $code === 200 && ($body['registered'] ?? false) === true);
        $readSubscriber = $db->prepare('SELECT site_name FROM sc_push_subscribers WHERE site_url = ?');
        $readSubscriber->execute([$subscriber['site_url']]);
        $assert("{$name}: registration is present in the shared database", $readSubscriber->fetchColumn() === 'Local fixture');
        [$code, $body] = central_report_post($webPort, $router, $ip, $subscriber, '', 'unregister');
        $readSubscriber->execute([$subscriber['site_url']]);
        $assert("{$name}: unregister removes the fixture", $code === 200
            && ($body['unregistered'] ?? false) === true && $readSubscriber->fetchColumn() === false);

        $codes = [];
        $refusalMessages = [];
        $beforeUnsigned = $stored();
        for ($n = 0; $n < 6; $n++) {
            [$code, $body] = central_report_post($webPort, $router, '127.0.0.1', $report(99));
            $codes[] = $code;
            if ($code === 429) {
                $refusalMessages[] = $body['message'] ?? '';
            }
        }
        $assert("{$name}: the existing unsigned allowance stores the first three and refuses the rest",
            $codes === [200, 200, 200, 429, 429, 429] && $stored() === $beforeUnsigned + 3);
        $assert("{$name}: the unsigned allowance preserves the existing rate-limit message",
            $refusalMessages === array_fill(0, 3, 'Rate limit exceeded. Maximum 3 reports per hour per IP.'));
        na_set_manual_alert($db, 'green', '');

        $signed = $report(200 + $i);
        $signed['report_id'] = bin2hex(random_bytes(16));
        $signed['detected_at'] = '2020-01-01T00:00:00+00:00';
        $seed = random_bytes(SODIUM_CRYPTO_SIGN_SEEDBYTES);
        $key = sodium_crypto_sign_publickey(sodium_crypto_sign_seed_keypair($seed));
        na_store_reporting_key($db, 1, $signed['site_url'], bin2hex($key));
        $signature = nalert_report_signature(
            json_encode($signed, JSON_THROW_ON_ERROR),
            $seed
        );
        $first = central_report_post($webPort, $router, '127.0.0.1', $signed, $signature);
        $second = central_report_post($webPort, $router, '127.0.0.1', $signed, $signature);
        $unverified = $signed;
        $unverified['site_name'] = 'Different fixture metadata';
        $beforeUnverified = $stored();
        $refusal = central_report_post($webPort, $router, '127.0.0.1', $unverified, $signature);
        $assert("{$name}: an unverified signature is subject to the unsigned allowance",
            $refusal[0] === 429 && $stored() === $beforeUnverified);
        $third = central_report_post($webPort, $router, "203.0.113.{$net}", $unverified, $signature);
        $assert("{$name}: authenticated receipts and replays still arrive after the unsigned allowance is full",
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

        $db->exec("UPDATE sc_network_alert_reports SET received_at = DATE_SUB(NOW(), INTERVAL 61 MINUTE)
            WHERE request_ip = '127.0.0.1' AND receipt_status = 'unsigned'");
        $codes = [];
        for ($n = 0; $n < 4; $n++) {
            [$codes[]] = central_report_post($webPort, $router, '127.0.0.1', $report(99));
        }
        $assert("{$name}: the unsigned hour resets and authenticated rows do not spend its allowance",
            $codes === [200, 200, 200, 429]);

        $sendVerified = static function (int $site) use ($db, $report, $webPort, $router): int {
            $payload = $report($site);
            $payload['report_id'] = bin2hex(random_bytes(16));
            $seed = random_bytes(SODIUM_CRYPTO_SIGN_SEEDBYTES);
            $publicKey = sodium_crypto_sign_publickey(sodium_crypto_sign_seed_keypair($seed));
            na_store_reporting_key($db, 1, $payload['site_url'], bin2hex($publicKey));
            $signature = nalert_report_signature(json_encode($payload, JSON_THROW_ON_ERROR), $seed);
            return central_report_post($webPort, $router, '127.0.0.1', $payload, $signature)[0];
        };
        $base = 1000 * $i;
        $assert("{$name}: one verified site stays Green", $level()['level'] === 'green');
        $assert("{$name}: second verified site on the same address queues slow Yellow",
            $sendVerified($base + 2) === 200 && $level()['level'] === 'yellow_slow');
        $sendVerified($base + 3);
        $sendVerified($base + 4);
        $assert("{$name}: four verified sites leave slow Yellow in place", $level()['level'] === 'yellow_slow');
        $deliveries = [];
        $quote = static function (array $entry) use (&$deliveries): array {
            $deliveries[] = $entry;
            return ['targets' => 2, 'delivered' => 2];
        };
        $waiting = na_dispatch_alert_outbox($db, static fn(array $entry): array => ['targets' => 0, 'delivered' => 0]);
        $assert("{$name}: zero registered targets leaves the first broadcast pending with a visible warning",
            $waiting === 0 && str_contains(
                (string)$db->query('SELECT last_error FROM sc_network_alert_outbox ORDER BY id LIMIT 1')->fetchColumn(),
                'No registered destination'
            ));
        $failedPush = na_dispatch_alert_outbox($db, static fn(array $entry): array => ['targets' => 2, 'delivered' => 0]);
        $assert("{$name}: no accepted delivery leaves the first broadcast queued for retry",
            $failedPush === 0 && str_contains(
                (string)$db->query('SELECT last_error FROM sc_network_alert_outbox ORDER BY id LIMIT 1')->fetchColumn(),
                'remains queued for retry'
            ));
        $interrupted = false;
        try {
            na_dispatch_alert_outbox($db, static function (array $entry) use ($quote, $sendVerified, $base): array {
                $quote($entry);
                if ($entry['level'] === 'yellow_slow') {
                    if ($sendVerified($base + 5) !== 200) {
                        throw new LogicException('Could not post the fifth verified fixture report.');
                    }
                    return ['targets' => 2, 'delivered' => 0];
                }
                throw new RuntimeException('Simulated worker restart');
            });
        } catch (RuntimeException $error) {
            $interrupted = true;
        }
        $assert("{$name}: a fifth verified site supersedes failed slow Yellow while the worker is running",
            $level()['level'] === 'yellow_fast'
            && $db->query("SELECT finish_reason FROM sc_network_alert_outbox WHERE level = 'yellow_slow'")->fetchColumn()
                === 'superseded_by_newer_level'
            && array_column($deliveries, 'level') === ['yellow_slow', 'yellow_fast']);
        $assert("{$name}: fast Yellow resumes after restart with the same delivery identifier",
            $interrupted && na_dispatch_alert_outbox($db, $quote) === 1
            && array_column($deliveries, 'level') === ['yellow_slow', 'yellow_fast', 'yellow_fast']
            && $deliveries[1]['delivery_key'] === $deliveries[2]['delivery_key']);
        $assert("{$name}: processed delivery entries do not run again", na_dispatch_alert_outbox($db, $quote) === 0);

        $previousReceipts = $stored();
        na_set_manual_alert($db, 'green', '');
        $assert("{$name}: owner clear keeps receipt evidence and zeroes the voting window",
            $stored() === $previousReceipts && na_recent_verified_sites($db, na_alert_control($db)) === []);
        na_save_alert_settings($db, 1, ['slow_threshold' => 1, 'fast_threshold' => 2, 'window_minutes' => 15,
            'repeat_minutes' => 0, 'owner_weighting' => 0]);
        $assert("{$name}: configured slow threshold applies to a fresh site",
            $sendVerified($base + 6) === 200 && $level()['level'] === 'yellow_slow');
        $assert("{$name}: configured fast threshold applies to another site",
            $sendVerified($base + 7) === 200 && $level()['level'] === 'yellow_fast');
        na_save_alert_settings($db, 1, ['slow_threshold' => 1, 'fast_threshold' => 2, 'window_minutes' => 15,
            'repeat_minutes' => 5, 'owner_weighting' => 0]);
        $partial = $db->query("SELECT delivery_key, central_since FROM sc_network_alert_outbox
            WHERE finished_at IS NULL AND level = 'yellow_fast'")->fetch(PDO::FETCH_ASSOC);
        $db->exec('UPDATE sc_network_alert_control SET last_reaction_at = UTC_TIMESTAMP(6) - INTERVAL 6 MINUTE WHERE id = 1');
        $db->beginTransaction();
        $blockedRepeat = na_queue_verified_alert($db);
        $db->commit();
        na_log_delivery($db, $partial['delivery_key'], 'yellow_fast', $partial['central_since'], 1, 'failed', 503);
        na_log_delivery($db, $partial['delivery_key'], 'yellow_fast', $partial['central_since'], 2, 'delivered', 200);
        $db->exec('UPDATE sc_network_alert_control SET last_reaction_at = UTC_TIMESTAMP(6) WHERE id = 1');
        $db->beginTransaction();
        $earlyRepeat = na_queue_verified_alert($db);
        $db->commit();
        $db->exec('UPDATE sc_network_alert_control SET last_reaction_at = UTC_TIMESTAMP(6) - INTERVAL 6 MINUTE WHERE id = 1');
        $db->beginTransaction();
        $dueRepeat = na_queue_verified_alert($db);
        $db->commit();
        $pendingRepeats = $db->query("SELECT delivery_key FROM sc_network_alert_outbox
            WHERE finished_at IS NULL AND level = 'yellow_fast' ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
        $assert("{$name}: a partial delivery allows a repeat when due and retains the original for retry",
            $blockedRepeat === null && $earlyRepeat === null && $dueRepeat === 'yellow_fast'
            && count($pendingRepeats) === 2 && $pendingRepeats[0] === $partial['delivery_key']
            && $pendingRepeats[1] !== $partial['delivery_key']);
        na_save_alert_settings($db, 1, na_preferred_settings());
        $configured = array_intersect_key(na_alert_control($db), na_preferred_settings());
        $assert("{$name}: reset restores preferred values",
            array_map('intval', $configured) === na_preferred_settings());
        $seenKey = $db->prepare('SELECT public_key FROM sc_network_alert_reporting_sites WHERE site_url = ?');
        $seenKey->execute([$signed['site_url']]);
        $previousKey = (string)$seenKey->fetchColumn();
        $rotatedKey = bin2hex(sodium_crypto_sign_publickey(sodium_crypto_sign_keypair()));
        na_store_reporting_key($db, 1, rtrim($signed['site_url'], '/'), $rotatedKey);
        $reuseDenied = false;
        try {
            na_store_reporting_key($db, 1, $signed['site_url'], $previousKey);
        } catch (InvalidArgumentException $error) {
            $reuseDenied = true;
        }
        $assert("{$name}: a rotated key cannot be re-enrolled under an equivalent address", $reuseDenied);
        na_dispatch_alert_outbox($db, static fn(array $entry): array => ['targets' => 1, 'delivered' => 0]);
        $clearModes = [];
        $clearSent = na_dispatch_alert_outbox($db, static function (array $entry) use ($db, &$clearModes): array {
            $clearModes[] = [$entry['level'], $entry['delivery_mode']];
            if ($entry['level'] !== 'green') {
                na_set_manual_alert($db, 'green', '', true);
                return ['targets' => 1, 'delivered' => 0];
            }
            return ['targets' => 1, 'delivered' => 1];
        });
        $assert("{$name}: a stuck Yellow cannot block a manual Green from being delivered",
            $clearSent === 1 && $level()['level'] === 'green'
            && $clearModes === [['yellow_fast', 'automatic'], ['green', 'manual_clear']]);
        $finished = $db->query('SELECT finish_reason, finished_at, last_error FROM sc_network_alert_outbox ORDER BY id DESC LIMIT 2')
            ->fetchAll(PDO::FETCH_ASSOC);
        $assert("{$name}: a superseded broadcast retains its reason, time and previous delivery error",
            $finished[0]['finish_reason'] === 'delivered' && $finished[1]['finish_reason'] === 'superseded_by_manual_clear'
            && $finished[1]['finished_at'] !== null && str_contains($finished[1]['last_error'], 'remains queued for retry'));
        na_set_manual_alert($db, 'green', '', true);
        $attempted = na_dispatch_alert_outbox($db, static fn(array $entry): array => ['targets' => 1, 'delivered' => 0]);
        $assert("{$name}: a manual clear with no accepted delivery stays queued and succeeds on retry",
            $attempted === 0 && na_dispatch_alert_outbox($db, $quote) === 1
            && $db->query('SELECT finish_reason FROM sc_network_alert_outbox ORDER BY id DESC LIMIT 1')->fetchColumn()
                === 'delivered');
    }
    foreach (array_keys(array_values($handlers)) as $index) {
        $dispatch = @file_get_contents($tmp . "/www/dispatch-{$index}.log");
        $assert("Public endpoint {$index} executes the single Central implementation",
            is_string($dispatch) && $dispatch !== '' && !str_contains($dispatch, 'separate'));
    }

    // A disposable reporting install answers Central's domain-separated proof.
    $siteRoot = $tmp . '/www/proof-site';
    mkdir($siteRoot . '/core', 0700, true);
    foreach (['network-alert-reporting-key.php', 'enrollment-grant.php', 'diaglog.php'] as $file) {
        copy($source . '/core/' . $file, $siteRoot . '/core/' . $file);
    }
    copy($source . '/network-alert-identity.php', $siteRoot . '/network-alert-identity.php');
    file_put_contents($siteRoot . '/core/db.php', "<?php
require __DIR__ . '/../../smack-central/sc-config.php';"
        . "
require __DIR__ . '/../../smack-central/sc-db.php';
\$pdo = sc_db();
");
    file_put_contents($siteRoot . '/make-key.php', "<?php
require __DIR__ . '/core/network-alert-reporting-key.php';"
        . "
\$key = nalert_new_reporting_key(\$argv[1]);"
        . "
echo json_encode([\$key, nalert_reporting_public_key(\$argv[1], \$key)]);
");
    $db->exec('CREATE TABLE snap_settings (setting_key VARCHAR(100) PRIMARY KEY, setting_val TEXT NOT NULL)');
    $saveSite = static function (string $url, string $wrapped, bool $enabled = true) use ($db): void {
        $db->prepare(
            "INSERT INTO snap_settings (setting_key, setting_val)
             VALUES ('site_url', ?), ('network_alert_reporting_key', ?), ('network_alert_send', ?)
             ON DUPLICATE KEY UPDATE setting_val = VALUES(setting_val)"
        )->execute([$url, $wrapped, $enabled ? '1' : '0']);
    };
    $makeKey = static function (string $address) use ($siteRoot): array {
        $output = shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($siteRoot . '/make-key.php')
            . ' ' . escapeshellarg($address));
        return json_decode((string)$output, true, flags: JSON_THROW_ON_ERROR);
    };
    $address = 'https://enrollment-fixture.example/';
    [$wrapped, $public] = $makeKey($address);
    $saveSite($address, $wrapped);
    $lookup = static fn (string $url): ?array => na_reporting_site($db, na_reporting_identity($url));
    $calls = 0;
    $challenge = static function (string $url, string $key, string $nonce, ?string $registrationHash = null) use ($webPort, &$calls): ?string {
        ++$calls;
        $proofRequest = ['nonce' => $nonce, 'key' => $key];
        if ($registrationHash !== null) {
            $proofRequest['push_registration_hash'] = $registrationHash;
        }
        $options = stream_context_create(['http' => [
            'method' => 'POST', 'header' => "Content-Type: application/json\r\n",
            'content' => json_encode($proofRequest), 'timeout' => 4,
        ]]);
        $response = @file_get_contents("http://127.0.0.1:{$webPort}/proof-site/network-alert-identity.php", false, $options);
        return json_decode((string)$response, true)['proof'] ?? null;
    };
    $assert('Enrollment: the site publishes proof automatically and Central records no human approver',
        na_enroll_reporting_key($db, $address, $public, $challenge)
        && (int)$lookup($address)['approved_by'] === 0);
    $original = $lookup($address);
    $assert('Enrollment: the same current key and address require no repeat proof',
        na_enroll_reporting_key($db, $address, $public, $challenge)
        && $calls === 1 && $lookup($address)['key_epoch'] === $original['key_epoch']);
    [$fresh, $freshPublic] = $makeKey($address);
    $saveSite($address, $fresh, false);
    $assert('Enrollment: opting out prevents proof for a new key and preserves the established identity',
        !na_enroll_reporting_key($db, $address, $freshPublic, $challenge)
        && $lookup($address)['public_key'] === $public);
    $saveSite($address, $fresh);
    $assert('Enrollment: a managed restore rotates the key on the same identity',
        na_enroll_reporting_key($db, $address, $freshPublic, $challenge)
        && $lookup($address)['id'] === $original['id']
        && (int)$lookup($address)['key_epoch'] === 2);
    $assert('Enrollment: proof for a retired key cannot reserve a second vote',
        !na_enroll_reporting_key($db, $address, $public, $challenge)
        && $lookup($address)['public_key'] === $freshPublic);
    $clone = 'https://clone-enrollment-fixture.example/';
    [$cloneWrapped, $clonePublic] = $makeKey($clone);
    $saveSite($clone, $cloneWrapped);
    $assert('Enrollment: a new site address has a distinct identity and its own key',
        na_enroll_reporting_key($db, $clone, $clonePublic, $challenge)
        && $lookup($clone)['id'] !== $original['id']);
    // Two independent sites in folders of one domain, proving their keys at the same moment.
    $alice = 'https://shared-domain-fixture.example/alice';
    $bob = 'https://shared-domain-fixture.example/bob';
    [$aliceWrapped, $alicePublic] = $makeKey($alice);
    [$bobWrapped, $bobPublic] = $makeKey($bob);
    $second = new PDO("mysql:host=127.0.0.1;port={$dbPort};charset=utf8mb4;dbname=" . $db->query('SELECT DATABASE()')->fetchColumn(),
        'root', $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $neighbour = $twice = null;
    $during = static function (string $url, string $key, string $nonce) use (
        $challenge, $second, $saveSite, $alice, $alicePublic, $aliceWrapped, $bob, $bobPublic, $bobWrapped, &$neighbour, &$twice
    ): ?string {
        $saveSite($bob, $bobWrapped);
        $neighbour = na_enroll_reporting_key($second, $bob, $bobPublic, $challenge);
        $saveSite($alice, $aliceWrapped);
        $twice = na_enroll_reporting_key($second, $alice, $alicePublic, $challenge);
        return $challenge($url, $key, $nonce);
    };
    $enrolled = na_enroll_reporting_key($db, $alice, $alicePublic, $during);
    $assert('Enrollment: neighbours on one domain prove their keys at the same time',
        $enrolled && $neighbour === true && $lookup($alice)['id'] !== $lookup($bob)['id']);
    $assert('Enrollment: a second proof for the same site still waits its turn', $twice === false);
    [$addressProof, $addressKey] = $makeKey($clone);
    $saveSite($clone, $addressProof);
    $assert('Enrollment: a proof for a different site address is rejected',
        !na_enroll_reporting_key($db, 'https://address-mismatch-fixture.example/', $addressKey, $challenge)
        && $lookup('https://address-mismatch-fixture.example/') === null);

    $revocation = $db->prepare(
        'UPDATE sc_network_alert_reporting_sites SET revoked_at = UTC_TIMESTAMP(6) WHERE id = ?'
    );
    $revocation->execute([$original['id']]);
    $revoked = $lookup($address);
    $revokedRegistration = [
        'site_url' => $address, 'key' => $freshPublic, 'push_token' => bin2hex(random_bytes(32)),
    ];
    foreach (array_values($handlers) as $index => $handler) {
        [$code, $response] = central_report_post(
            $webPort, "fixture-router-{$index}.php", '192.0.2.1', $revokedRegistration, '', 'register'
        );
        $assert("Push status: {$handler} explains refusal for the unchanged revoked identity",
            $code === 403 && ($response['reason'] ?? null) === 'identity_revoked'
            && nalert_registration_problem($code, $response) === 'Smack Central revoked this site identity.');
    }
    [$replacement, $replacementPublic] = $makeKey($address);
    $saveSite($address, $replacement);
    $assert('Revocation: a newly proven key cannot restore voting automatically',
        na_enroll_reporting_key($db, $address, $replacementPublic, $challenge)
        && $lookup($address)['public_key'] === $replacementPublic
        && $lookup($address)['revoked_at'] === $revoked['revoked_at']
        && $lookup($address)['approved_at'] > $revoked['revoked_at']);
    $pending = $lookup($address);
    [$code, $response] = central_report_post($webPort, 'fixture-router-0.php', '192.0.2.1',
        ['site_url' => $address, 'key' => $replacementPublic], '', 'enroll-reporting-key');
    $assert('Revocation: Central records the proven replacement but reports the site still revoked',
        $code === 403 && ($response['reason'] ?? null) === 'identity_revoked');
    $assert('Push status: revoked enrollment has a specific notice',
        nalert_registration_problem($code, $response, true) === 'Smack Central revoked this site identity.');
    $assert('Revocation: an old console view cannot restore a different key epoch',
        !na_restore_reporting_site($db, (int)$revoked['id'], (int)$revoked['key_epoch'], $revoked['revoked_at'], 1)
        && $lookup($address)['revoked_at'] === $revoked['revoked_at']);
    $assert('Revocation: an explicit administrator restore clears revocation and starts a fresh voting epoch',
        na_restore_reporting_site($db, (int)$pending['id'], (int)$pending['key_epoch'], $pending['revoked_at'], 1)
        && $lookup($address)['revoked_at'] === null
        && (int)$lookup($address)['key_epoch'] === (int)$pending['key_epoch'] + 1);

    $saveSite($clone, $cloneWrapped, false);
    $pushToken = bin2hex(random_bytes(32));
    $db->prepare(
        "INSERT INTO snap_settings (setting_key, setting_val)
         VALUES ('network_alert_push_enabled', '1'), ('network_alert_push_token', ?)"
    )->execute([$pushToken]);
    $registration = ['site_url' => $clone, 'push_token' => $pushToken, 'key' => $clonePublic];
    $baseClone = rtrim($clone, '/');
    $existingSubscription = static function () use ($db, $baseClone): ?array {
        $query = $db->prepare('SELECT * FROM sc_push_subscribers WHERE site_url = ?');
        $query->execute([$baseClone]);
        return $query->fetch(PDO::FETCH_ASSOC) ?: null;
    };
    $wrong = $registration;
    $wrong['push_token'] = bin2hex(random_bytes(32));
    foreach (array_values($handlers) as $index => $handler) {
        $unsigned = $registration;
        unset($unsigned['key']);
        [$code] = central_report_post($webPort, "fixture-router-{$index}.php", '192.0.2.1', $unsigned, '', 'register');
        $assert("Push binding: {$handler} accepts an unsigned first registration during transition", $code === 200);
        [$code] = central_report_post($webPort, "fixture-router-{$index}.php", '192.0.2.1',
            $registration + ['site_name' => []], '', 'register');
        $assert("Push binding: {$handler} rejects an invalid verified request before transport", $code === 422);
    }
    $db->prepare('DELETE FROM sc_push_subscribers WHERE site_url = ?')->execute([$baseClone]);
    $assert('Push binding: no new registration accepts a token the enrolled site does not hold',
        !na_register_verified_push($db, $wrong, $challenge) && $existingSubscription() === null);
    $assert('Push binding: a push-only installation proves its registration without enabling breach reporting',
        na_register_verified_push($db, $registration, $challenge)
        && $existingSubscription()['push_url'] === $baseClone . '/network-alert-push.php');
    $subscription = $existingSubscription();
    $assert('Push binding: a failed refresh cannot displace a live subscription',
        !na_register_verified_push($db, $wrong, $challenge) && $existingSubscription() === $subscription);
    $db->prepare("UPDATE snap_settings SET setting_val = ? WHERE setting_key = 'network_alert_push_token'")
        ->execute([$wrong['push_token']]);
    $assert('Push binding: a proven new token updates the existing subscription',
        na_register_verified_push($db, $wrong, $challenge)
        && $existingSubscription()['id'] === $subscription['id']
        && $existingSubscription()['push_token'] === $wrong['push_token']);
    $assert('Push binding: retired tokens cannot overwrite a newer subscription',
        !na_register_legacy_push($db, ['site_url' => $baseClone, 'push_token' => $pushToken])
        && !na_register_verified_push($db, $registration, $challenge)
        && $existingSubscription()['push_token'] === $wrong['push_token']);
    $assert('Push binding: a current legacy token can refresh its own existing subscription',
        na_register_legacy_push($db, ['site_url' => $baseClone, 'push_token' => $wrong['push_token']]));
    $db->prepare('DELETE FROM sc_push_subscribers WHERE id = ?')->execute([$subscription['id']]);
    $assert('Push binding: an unsigned request cannot recreate a verified subscription after opt-out',
        !na_register_legacy_push($db, ['site_url' => $baseClone, 'push_token' => $wrong['push_token']])
        && $existingSubscription() === null);
    $legacy = ['site_url' => 'https://legacy-transition.example', 'push_token' => $pushToken];
    $replacementLegacy = ['site_url' => $legacy['site_url'], 'push_token' => $wrong['push_token']];
    $assert('Push binding: legacy sites can rotate an unsigned token until their first verified registration',
        na_register_legacy_push($db, $legacy) && na_register_legacy_push($db, $replacementLegacy));
    $db->prepare('DELETE FROM sc_push_subscribers WHERE site_url = ?')->execute([$legacy['site_url']]);

    $assert('Push status: refused registration uses local explanatory copy',
        str_contains(nalert_registration_problem(422, ['status' => 'error', 'message' => 'Remote text']), 'refused registration')
        && !str_contains(nalert_registration_problem(422, ['status' => 'error', 'message' => 'Remote text']), 'Remote text'));
    $assert('Push status: transport failures remain retryable and are not called a refusal',
        str_contains(nalert_registration_problem(0, null), 'retry automatically')
        && str_contains(nalert_registration_problem(429, ['status' => 'error']), 'retry automatically'));

    $assert('Alert wording: automatic Yellow reports the actual count and configured window',
        na_automatic_yellow_message(4, 120) === 'YELLOW ALERT. SMACK CENTRAL raised this alert automatically. 4 SNAPSMACK sites reported changed files in the last 2 hours. Nobody has reviewed these reports. We do not know if your site is affected. Please check your site now.'
        && str_contains(na_automatic_yellow_message(2, 31), '31/60 hours'));
    $assert('Alert wording: manual Yellow and clear retain the operator reason and use the approved default',
        na_manual_alert_message('yellow_slow', 'Operator text') === 'YELLOW ALERT. Raised by the SMACK CENTRAL administrator. Operator text'
        && na_manual_alert_message('green', '') === 'Yellow Alert cleared by the SMACK CENTRAL administrator.'
        && na_manual_alert_message('green', 'Operator reason') === 'Yellow Alert cleared by the SMACK CENTRAL administrator. Operator reason');

    na_set_manual_alert($db, 'green', '');
    na_set_manual_alert($db, 'yellow_slow', 'Fixture');
    $db->exec("UPDATE sc_network_alert_control SET yellow_started_at = CURRENT_TIMESTAMP - INTERVAL 23 HOUR WHERE id = 1");
    $started = na_alert_control($db)['yellow_started_at'];
    $sendVerified(9051);
    $sendVerified(9052);
    $clear = static function () use ($db): bool {
        $db->beginTransaction();
        $result = na_queue_automatic_clear($db);
        $db->commit();
        return $result;
    };
    $assert('Automatic clear: the configured default is 24 hours',
        (int)na_alert_control($db)['auto_clear_hours'] === 24);
    $assert('Automatic clear: manual Yellow remains active before 24 hours', !$clear() && $level()['level'] === 'yellow_slow');
    $assert('Automatic clear: accepted verified reports do not extend an existing Yellow',
        na_alert_control($db)['yellow_started_at'] === $started);
    $db->exec("UPDATE sc_network_alert_control SET yellow_started_at = CURRENT_TIMESTAMP - INTERVAL 24 HOUR WHERE id = 1");
    $assert('Automatic clear: exact age boundary queues Green with an explanation even while reports arrive',
        $clear() && !$clear() && $level()['level'] === 'green'
        && $db->query("SELECT message FROM sc_network_alert_outbox WHERE level = 'green' ORDER BY id DESC LIMIT 1")->fetchColumn()
        === 'Yellow Alert cleared automatically. 24 hours since the alert was raised. Nobody reviewed the original reports. If you found a problem on your own site, it still needs fixing.');
    $db->beginTransaction();
    $retry = na_queue_verified_alert($db);
    $db->commit();
    $assert('Automatic clear: worker ticks alone stay Green, next verified report raises a new Yellow',
        $retry === null && $sendVerified(9053) === 200 && $level()['level'] === 'yellow_slow'
        && na_alert_control($db)['yellow_started_at'] > $started);

    $db->exec("UPDATE sc_network_alert_control SET yellow_started_at = CURRENT_TIMESTAMP - INTERVAL 24 HOUR WHERE id = 1");
    $lastItem = (int)$db->query('SELECT MAX(id) FROM sc_network_alert_outbox')->fetchColumn();
    $assert('Automatic clear: a verified report at expiry queues Green before a new qualifying Yellow',
        $sendVerified(9054) === 200 && $level()['level'] === 'yellow_slow'
        && $db->query('SELECT level FROM sc_network_alert_outbox WHERE id > ' . $lastItem . ' ORDER BY id')
            ->fetchAll(PDO::FETCH_COLUMN) === ['green', 'yellow_slow']);
    $started = na_alert_control($db)['yellow_started_at'];
    $assert('Automatic clear: escalating to fast Yellow preserves the original timer',
        $sendVerified(9055) === 200 && $level()['level'] === 'yellow_fast'
        && na_alert_control($db)['yellow_started_at'] === $started);
    na_set_manual_alert($db, 'green', '');

    $pushUrl = 'https://example.com/network-alert-push.php';
    $db->prepare(
        'INSERT INTO sc_push_subscribers (site_url, push_url, push_token) VALUES (?, ?, ?)'
    )->execute(['https://example.com', $pushUrl, bin2hex(random_bytes(32))]);
    $subscriber = (int)$db->lastInsertId();
    // Stub DNS only. The fixture makes no outbound notification request.
    $resolve = static fn(string $host): string => $host . ':443:93.184.216.34';
    $registeredTargets = na_registered_push_targets($db, $resolve);
    $assert('Recipient: a registered receiver is immediately eligible without owner approval',
        array_column($registeredTargets['targets'], 'id') === [$subscriber]);
    $db->prepare('UPDATE sc_push_subscribers SET push_token = ?, push_failures = 5 WHERE id = ?')
        ->execute([bin2hex(random_bytes(32)), $subscriber]);
    $changedTargets = na_registered_push_targets($db, $resolve);
    $assert('Recipient: changing tokens and previous push failures do not affect automatic eligibility',
        array_column($changedTargets['targets'], 'id') === [$subscriber]
        && $changedTargets['targets'][0]['registration_hash'] !== $registeredTargets['targets'][0]['registration_hash']);
    $db->prepare('UPDATE sc_push_subscribers SET push_url = ? WHERE id = ?')
        ->execute(['https://example.com/outdated-notification-path', $subscriber]);
    $invalidTargets = na_registered_push_targets($db, $resolve);
    $assert('Recipient: the transport reports an invalid destination as failed instead of treating it as unregistered',
        $invalidTargets['targets'] === [] && $invalidTargets['invalid'] === [$subscriber]);


    $db->prepare('UPDATE sc_push_subscribers SET push_url = ? WHERE id = ?')->execute([$pushUrl, $subscriber]);
    $db->prepare('INSERT INTO sc_push_subscribers (site_url, push_url, push_token) VALUES (?, ?, ?)')
        ->execute(['https://example.net', 'https://example.net/network-alert-push.php', bin2hex(random_bytes(32))]);
    $otherSubscriber = (int)$db->lastInsertId();
    na_supersede_pending_alerts($db, 'fixture_reset');
    foreach ([['yellow_fast', false], ['green', false], ['green', true]] as [$notice, $manualClear]) {
        na_enqueue_alert($db, $notice, 'Test retry', gmdate('Y-m-d H:i:s'), $manualClear);
        $attempts = [];
        $record = static function (
            PDO $connection, string $level, string $message, string $since, array $targets, string $key
        ) use (&$attempts, $otherSubscriber): int {
            $retry = $attempts !== [];
            $attempts[] = [$key, array_column($targets, 'id')];
            foreach ($targets as $target) {
                $id = (int)$target['id'];
                $accepted = $retry || $id !== $otherSubscriber;
                na_log_delivery($connection, $key, $level, $since, $id, $accepted ? 'delivered' : 'failed', $accepted ? 200 : 503);
            }
            // Even an optimistic transport count cannot finish without durable acknowledgements.
            return count($targets);
        };
        $dispatch = static fn(array $entry): array => na_deliver_alert_entry($db, $entry, $resolve, $record);
        $first = na_dispatch_alert_outbox($db, $dispatch);
        $pending = $db->query('SELECT finished_at IS NULL FROM sc_network_alert_outbox ORDER BY id DESC LIMIT 1')->fetchColumn();
        $second = na_dispatch_alert_outbox($db, $dispatch);
        $mode = $manualClear ? 'manual' : 'automatic';
        $assert("Delivery: {$mode} {$notice} retries only the missing receiver with the original key",
            $first === 0 && (int)$pending === 1 && $second === 1
            && count($attempts) === 2 && $attempts[0][0] === $attempts[1][0]
            && $attempts[0][1] === [$subscriber, $otherSubscriber] && $attempts[1][1] === [$otherSubscriber]);
    }
    na_set_manual_alert($db, 'green', '');
    na_supersede_pending_alerts($db, 'fixture_reset');
    na_save_alert_settings($db, 1, ['slow_threshold' => 1, 'fast_threshold' => 5, 'window_minutes' => 120,
        'repeat_minutes' => 5, 'owner_weighting' => 0]);
    if ($sendVerified(9056) !== 200 || $level()['level'] !== 'yellow_slow') {
        throw new RuntimeException('Could not seed the repeat fixture.');
    }

    $offers = [];
    $recovered = false;
    $fanout = static function (
        PDO $connection, string $level, string $message, string $since, array $targets, string $key
    ) use ($otherSubscriber, &$recovered): int {
        foreach ($targets as $target) {
            $id = (int)$target['id'];
            $accepted = $id !== $otherSubscriber || $recovered;
            na_log_delivery($connection, $key, $level, $since, $id, $accepted ? 'delivered' : 'failed',
                $accepted ? 200 : 503);
        }
        return count($targets);
    };
    $deliver = static function (array $entry) use ($db, $resolve, $fanout, &$offers): array {
        $offers[] = $entry['delivery_key'];
        return na_deliver_alert_entry($db, $entry, $resolve, $fanout);
    };
    $keys = [];
    $dueCount = 0;
    $offerBudgetHeld = true;
    $recentOffers = [];
    for ($tick = 0; $tick <= 25; ++$tick) {
        if ($tick > 0) {
            $db->exec('UPDATE sc_network_alert_control SET last_reaction_at = UTC_TIMESTAMP(6) - INTERVAL 6 MINUTE WHERE id = 1');
            $db->beginTransaction();
            $dueCount += (int)(na_queue_verified_alert($db) === 'yellow_slow');
            $db->commit();
        }
        $keys[] = $db->query('SELECT delivery_key FROM sc_network_alert_outbox ORDER BY id DESC LIMIT 1')->fetchColumn();
        $offers = [];
        na_dispatch_alert_outbox($db, $deliver);
        $recentOffers[$tick % 2] = $offers;
        $offerBudgetHeld = $offerBudgetHeld && count($offers) <= 20
            && count($offers) === count(array_unique($offers)) && in_array(end($keys), $offers, true);
    }
    $waiting = (int)$db->query('SELECT COUNT(*) FROM sc_network_alert_outbox WHERE finished_at IS NULL')->fetchColumn();
    $firstPassCount = count(array_unique($keys));
    $distinctAcknowledged = (int)$db->query("SELECT COUNT(o.delivery_key)
        FROM sc_network_alert_outbox o
        JOIN sc_network_alert_delivery_history d ON d.delivery_key = o.delivery_key
        WHERE o.finished_at IS NULL AND d.outcome = 'delivered' AND d.subscriber_id = " . $subscriber)->fetchColumn();
    $assert('Outbox: the initial alert and all 25 repeats reach the healthy receiver within the worker budget',
        $dueCount === 25 && $firstPassCount === 26 && $waiting === 26 && $distinctAcknowledged === 26 && $offerBudgetHeld);
    $assert('Outbox: all pending broadcasts still get retry turns while the receiver remains unreachable',
        count(array_unique(array_merge(...$recentOffers))) === 26);
    $recovered = true;
    $offeredAgain = [];
    for ($tick = 0; $tick < 2; ++$tick) {
        $offers = [];
        na_dispatch_alert_outbox($db, $deliver);
        $offeredAgain = array_merge($offeredAgain, $offers);
    }
    $assert('Outbox: the returning receiver drains every pending key within the worker budget',
        count(array_intersect(array_unique($keys), array_unique($offeredAgain))) === 26
        && (int)$db->query('SELECT COUNT(*) FROM sc_network_alert_outbox WHERE finished_at IS NULL')->fetchColumn() === 0);
    na_set_manual_alert($db, 'green', '');
    na_save_alert_settings($db, 1, na_preferred_settings());

    $db->prepare('UPDATE sc_push_subscribers SET push_url = ? WHERE id = ?')
        ->execute(['https://example.com/outdated-notification-path', $subscriber]);

    $original = $stored();
    $db->exec("UPDATE sc_network_alert_reports SET received_at = DATE_SUB(NOW(), INTERVAL 91 DAY) LIMIT 1");
    $assert('Archive: old receipt moves intact to searchable archive',
        na_archive_old_receipts($db) === 1 && $stored() === $original - 1
        && (int)$db->query('SELECT COUNT(*) FROM sc_network_alert_receipt_archive')->fetchColumn() === 1);
    $db->exec("UPDATE sc_network_alert_reports SET received_at = DATE_SUB(NOW(), INTERVAL 91 DAY) LIMIT 1");
    $db->exec('RENAME TABLE sc_network_alert_receipt_archive TO unavailable_fixture_archive');
    $failed = false;
    try {
        na_archive_old_receipts($db);
    } catch (PDOException $error) {
        $failed = true;
    }
    $assert('Archive: write failure preserves source receipt and records a warning',
        $failed && $stored() === $original - 1
        && $db->query('SELECT last_error FROM sc_network_alert_archive_state WHERE id = 1')->fetchColumn() !== '');
    $db->exec('RENAME TABLE unavailable_fixture_archive TO sc_network_alert_receipt_archive');

    // Ordinary authenticated owner session in this disposable fixture only.
    $session = bin2hex(random_bytes(16));
    $sessionDir = $tmp . '/www/smack-central/.sc-sessions';
    mkdir($sessionDir, 0700, true);
    $sessionPath = $sessionDir . '/sess_' . $session;
    $expiration = time() + 600;
    file_put_contents($sessionPath, "sc_admin_id|i:1;sc_expires_at|i:{$expiration};");
    $owner = stream_context_create(['http' => [
        'header' => "Cookie: sc_network_fixture={$session}\r\n",
        'ignore_errors' => true,
    ]]);
    $localOwnerPage = "http://127.0.0.1:{$webPort}/smack-central/sc-network-alert.php";
    $liveStatus = json_decode((string)file_get_contents($localOwnerPage . '?live=1', false, $owner), true);
    $assert('Owner: live report window exposes receipt count and verified sites without extending the session',
        isset($liveStatus['received'], $liveStatus['sites'])
        && str_contains((string)file_get_contents($sessionPath), "sc_expires_at|i:{$expiration};"));
    $html = (string)file_get_contents($localOwnerPage, false, $owner);
    $assert('Owner: console renders live counts, preferred defaults and the archive warning',
        str_contains($html, 'network-alert-verified-count') && str_contains($html, 'Preferred default')
        && str_contains($html, 'Archiving failed. Source receipts were retained.'));
    $assert('Owner: the console only offers the Green clear',
        str_contains($html, 'Clear Yellow Alert') && !str_contains($html, 'Set YELLOW')
        && !str_contains($html, 'Run Auto-Escalation Check'));
    $assert('Owner: a registered destination with a mismatched endpoint stays visible with its reason',
        str_contains($html, 'example.com')
        && str_contains($html, 'The registered push address must match this site’s Network Alert endpoint.')
        && !str_contains($html, 'name="approve_push[' . $subscriber . ']"'));
    $assert('Owner: the broadcast record shows superseded attempts and completion times',
        str_contains($html, 'Superseded by an owner clear') && str_contains($html, 'Finished (UTC)')
        && str_contains($html, 'Superseded by a newer alert level')
        && str_contains($html, 'Accepted by all registered recipients')
        && str_contains($html, 'No accepted push recorded.'));


    require_once $source . '/smack-central/sc-totp.php';
    $assert('Central TOTP uses the existing CMS library',
        hash_file('sha256', $source . '/core/totp.php') === hash_file('sha256', $source . '/smack-central/totp.php'));
    $secret = totp_generate_secret();
    $assert('Central TOTP enrollment remains inactive until a correct code is confirmed',
        !sc_totp_is_enrolled($db, 1) && sc_totp_enroll($db, 1, $secret, 'wrong') === null
        && !sc_totp_is_enrolled($db, 1));
    $setupCode = totp_code($secret);
    $recovery = sc_totp_enroll($db, 1, $secret, $setupCode);
    $assert('Central TOTP returns eight recovery codes and rejects the already-used setup step',
        is_array($recovery) && count($recovery) === 8 && sc_totp_is_enrolled($db, 1)
        && !sc_totp_consume($db, 1, $setupCode));
    $assert('Central TOTP permits each recovery code once for sign-in only',
        !sc_totp_consume($db, 1, $recovery[0]) && sc_totp_consume($db, 1, $recovery[0], true)
        && !sc_totp_consume($db, 1, $recovery[0], true));

    $fixturePassword = bin2hex(random_bytes(16));
    $db->prepare('INSERT INTO sc_admin_users (id, username, password_hash) VALUES (1, ?, ?)')
        ->execute(['fixture-owner', password_hash($fixturePassword, PASSWORD_DEFAULT)]);
    $loginUrl = "http://127.0.0.1:{$webPort}/smack-central/sc-login.php?next=sc-network-alert.php";
    $loginCall = static function (string $url, string $cookie, ?array $fields = null): array {
        $options = [
            'header' => "Cookie: {$cookie}\r\nContent-Type: application/x-www-form-urlencoded\r\n",
            'method' => $fields === null ? 'GET' : 'POST',
            'ignore_errors' => true,
            'follow_location' => false,
        ];
        if ($fields !== null) {
            $options['content'] = http_build_query($fields);
        }
        $body = (string)file_get_contents($url, false, stream_context_create(['http' => $options]));
        foreach ($http_response_header ?? [] as $header) {
            if (preg_match('/^Set-Cookie:\s*(sc_network_fixture=[a-zA-Z0-9,-]+)/i', $header, $match)) {
                $cookie = $match[1];
            }
        }
        preg_match('/name="csrf" value="([0-9a-f]{64})"/', $body, $token);
        return [(int)substr($http_response_header[0] ?? '', 9, 3), $cookie, $token[1] ?? '', $body];
    };
    [$code, $cookie, $token] = $loginCall($loginUrl, '');
    $assert('Central sign-in serves a fresh password form', $code === 200 && $cookie !== '' && $token !== '');
    $passwordForm = ['csrf' => $token, 'username' => 'fixture-owner', 'password' => $fixturePassword];
    [$code, $cookie, $token, $page] = $loginCall($loginUrl, $cookie, $passwordForm);
    $assert('Central sign-in gates an enrolled account after its password',
        $code === 200 && str_contains($page, 'Authenticator or recovery code')
        && $loginCall($localOwnerPage, $cookie)[0] === 302);
    [$code, $cookie] = $loginCall($loginUrl, $cookie, ['csrf' => $token, 'factor_code' => $recovery[1]]);
    $assert('Central sign-in accepts a fresh recovery code and completes the session',
        $code === 302 && $loginCall($localOwnerPage, $cookie)[0] === 200);
    [, $otherCookie, $otherToken] = $loginCall($loginUrl, '');
    [, $otherCookie, $otherToken] = $loginCall($loginUrl, $otherCookie, [
        'csrf' => $otherToken, 'username' => 'fixture-owner', 'password' => $fixturePassword,
    ]);
    [, $otherCookie] = $loginCall($loginUrl, $otherCookie, ['csrf' => $otherToken, 'factor_code' => $recovery[2]]);
    $assert('Central: an independent session with the original authenticator is signed in',
        $loginCall($localOwnerPage, $otherCookie)[0] === 200);

    $accountUrl = "http://127.0.0.1:{$webPort}/smack-central/sc-account-security.php";
    [$code, $cookie, $token] = $loginCall($accountUrl, $cookie);
    $oldVersion = sc_totp_version($db, 1);
    [$code, $cookie, $token, $setupPage] = $loginCall($accountUrl, $cookie, [
        'csrf' => $token, 'password' => $fixturePassword, 'start_setup' => '1',
    ]);
    preg_match('/<code>([A-Z2-7]{20})<\/code>/', $setupPage, $newSeed);
    $assert('Central recovery: replacement setup leaves the enrolled factor active until confirmation',
        $code === 200 && isset($newSeed[1]) && sc_totp_version($db, 1) === $oldVersion);
    if (isset($newSeed[1])) {
        [$code, $cookie, , $confirmed] = $loginCall($accountUrl, $cookie, [
            'csrf' => $token, 'password' => $fixturePassword,
            'confirm_setup' => '1', 'totp_code' => totp_code($newSeed[1]),
        ]);
        $assert('Central recovery: confirming the new factor replaces recovery codes and keeps this session',
            $code === 200 && sc_totp_version($db, 1) !== $oldVersion
            && str_contains($confirmed, 'Save these one-time recovery codes now.')
            && !sc_totp_consume($db, 1, $recovery[3], true)
            && $loginCall($localOwnerPage, $cookie)[0] === 200);
        $assert('Central recovery: sessions verified against the old factor are invalidated',
            $loginCall($localOwnerPage, $otherCookie)[0] === 302);

        [, $cookie, $ownerToken] = $loginCall($localOwnerPage, $cookie);
        $proposed = [
            'csrf' => $ownerToken,
            'save_alert_settings' => '1',
            'slow_threshold' => '3',
            'fast_threshold' => '6',
            'window_minutes' => '30',
            'repeat_minutes' => '0',
        ];
        $loginCall($localOwnerPage, $cookie, $proposed);
        $assert('Owner writes reject a session without a fresh password and authenticator code',
            (int)na_alert_control($db)['slow_threshold'] === 2);
        $step = (int)$db->query('SELECT last_step FROM sc_admin_totp WHERE admin_id = 1')->fetchColumn();
        $ownerCode = totp_code($newSeed[1], 0, ($step + 1) * 30);
        $loginCall($localOwnerPage, $cookie, $proposed + [
            'stepup_password' => $fixturePassword, 'stepup_totp' => $ownerCode,
        ]);
        $history = $db->query('SELECT actor_id, old_values, new_values FROM sc_network_alert_settings_history ORDER BY id DESC LIMIT 1')
            ->fetch(PDO::FETCH_ASSOC);
        $assert('Owner writes require fresh step-up and record the actor plus both settings values',
            (int)na_alert_control($db)['slow_threshold'] === 3 && (int)$history['actor_id'] === 1
            && json_decode($history['old_values'], true)['slow_threshold'] === 2
            && json_decode($history['new_values'], true)['slow_threshold'] === 3);
        $loginCall($localOwnerPage, $cookie, [
            'csrf' => $ownerToken, 'reset_alert_settings' => '1',
            'stepup_password' => $fixturePassword, 'stepup_totp' => $ownerCode,
        ]);
        $assert('Owner writes refuse reuse of the previous step-up code', (int)na_alert_control($db)['slow_threshold'] === 3);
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
