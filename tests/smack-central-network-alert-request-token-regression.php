<?php
declare(strict_types=1);
// SNAPSMACK_EOF_HEADER: preserve the canonical EOF marker below.

// Run the actual Central page on loopback with a fixture session and data.
// The fan-out stub records the requested broadcast entirely on disk.
$scratch = sys_get_temp_dir() . '/sc-network-token-' . bin2hex(random_bytes(6));
$server = null;

function check(bool $ok, string $message): void {
    if (!$ok) throw new RuntimeException($message);
    echo "PASS {$message}\n";
}

try {
    mkdir($scratch . '/sessions', 0700, true);
    copy(dirname(__DIR__) . '/smack-central/sc-network-alert.php', $scratch . '/sc-network-alert.php');

    $db = new PDO('sqlite:' . $scratch . '/fixture.sqlite');
    $db->exec(<<<'SQL'
        CREATE TABLE sc_network_alert_state (
            id INTEGER PRIMARY KEY, level TEXT, message TEXT, set_by TEXT, set_at TEXT
        );
        CREATE TABLE sc_network_alert_reports (
            id INTEGER PRIMARY KEY, site_name TEXT, site_url TEXT, request_ip TEXT,
            file_count INTEGER, received_at TEXT, reviewed INTEGER, receipt_status TEXT
        );
        CREATE TABLE sc_push_subscribers (
            id INTEGER PRIMARY KEY, site_name TEXT, site_url TEXT, push_failures INTEGER,
            registered_at TEXT, last_push_at TEXT
        );
        CREATE TABLE sc_network_alert_report_votes (receipt_id INTEGER, arrived_at TEXT);
        CREATE TABLE sc_network_alert_settings_history (
            id INTEGER, actor_id INTEGER, changed_at TEXT, old_values TEXT, new_values TEXT
        );
        CREATE TABLE sc_network_alert_delivery_history (delivery_key TEXT, outcome TEXT);
        CREATE TABLE sc_network_alert_outbox (
            id INTEGER, delivery_key TEXT, level TEXT, delivery_mode TEXT, queued_at TEXT,
            finished_at TEXT, finish_reason TEXT, last_attempt_at TEXT, last_error TEXT
        );
        CREATE TABLE sc_network_alert_reporting_sites (
            id INTEGER, site_url TEXT, revoked_at TEXT, approved_at TEXT, key_epoch INTEGER
        );
        CREATE TABLE sc_network_alert_archive_state (id INTEGER, last_run_at TEXT, last_error TEXT);
        INSERT INTO sc_network_alert_state VALUES (1, 'yellow_slow', '', 'manual', '2026-12-25 11:00:00');
        INSERT INTO sc_network_alert_reports VALUES
            (1, 'Recent', '', '192.0.2.1', 1, '2026-12-25 10:30:00', 0, 'unverified'),
            (2, 'Old', '', '192.0.2.2', 1, '2026-10-01 09:00:00', 0, 'unverified');
        INSERT INTO sc_push_subscribers VALUES (1, 'Local fixture', '', 2, '2026-10-01 09:00:00', '');
        SQL);

    file_put_contents($scratch . '/sc-auth.php', <<<'PHP'
<?php
session_save_path(__DIR__ . '/sessions');
session_start();
$_SESSION['sc_admin_id'] = 1;

final class AlertFixtureDatabase extends PDO {
    private function localSql(string $sql): string {
        return strtr($sql, [
            'DATE_SUB(NOW(), INTERVAL 24 HOUR)' => "'2026-12-24 11:00:00'",
            'DATE_SUB(UTC_TIMESTAMP(6), INTERVAL 90 DAY)' => "'2026-09-26 11:00:00'",
            'DATE_SUB(CURRENT_TIMESTAMP, INTERVAL ? MINUTE)' => "datetime('2026-12-25 11:00:00', '-' || ? || ' minutes')",
        ]);
    }

    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false {
        return parent::query($this->localSql($query), $fetchMode, ...$fetchModeArgs);
    }

    public function prepare(string $query, array $options = []): PDOStatement|false {
        return parent::prepare($this->localSql($query), $options);
    }
}

function sc_db(): PDO {
    file_put_contents(__DIR__ . '/calls.log', "db\n", FILE_APPEND);
    return new AlertFixtureDatabase('sqlite:' . __DIR__ . '/fixture.sqlite');
}
PHP);
    file_put_contents($scratch . '/sc-network-fanout.php', <<<'PHP'
<?php
function na_fanout(PDO $db, string $level, string $message, string $setAt): void {
    file_put_contents(__DIR__ . '/calls.log', "broadcast {$level}:{$message}\n", FILE_APPEND);
}
PHP);
    // Network delivery stays local and deterministic. The larger Central
    // integration checks actual database history and owner step-up.
    file_put_contents($scratch . '/sc-network-signed-reports.php', <<<'PHP'
<?php
function na_preferred_settings(): array {
    return ['slow_threshold' => 2, 'fast_threshold' => 5, 'window_minutes' => 120,
            'repeat_minutes' => 30, 'owner_weighting' => 0, 'auto_clear_hours' => 24];
}
function na_alert_control(PDO $db): array { return na_preferred_settings(); }
function na_recent_verified_sites(PDO $db, array $control): array { return []; }
function na_registered_push_problem(string $siteUrl, string $pushUrl, string $token): string { return ''; }
function sc_totp_is_enrolled(PDO $db, int $id): bool { return false; }
PHP);
    file_put_contents($scratch . '/sc-network-delivery.php', <<<'PHP'
<?php
function na_manual_alert_message(string $level, string $reason): string { return $reason; }
function na_set_manual_alert(PDO $db, string $level, string $message, bool $broadcast): void {
    $db->prepare("UPDATE sc_network_alert_state SET level = ?, message = ? WHERE id = 1")
        ->execute([$level, $message]);
    file_put_contents(__DIR__ . '/calls.log', "queued {$level}:{$message}\n", FILE_APPEND);
}
function na_deliver_queued_alerts(PDO $db): void {}
PHP);
    foreach (['sc-layout-top.php', 'sc-layout-bottom.php'] as $file) {
        file_put_contents($scratch . '/' . $file, '<?php');
    }

    $port = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
    if ($port === false) throw new RuntimeException($error, $errno);
    $address = stream_socket_get_name($port, false);
    fclose($port);
    $server = proc_open([PHP_BINARY, '-S', $address, '-t', $scratch], [
        0 => ['pipe', 'r'],
        1 => ['file', $scratch . '/server.log', 'a'],
        2 => ['file', $scratch . '/server.log', 'a'],
    ], $pipes, $scratch);
    if (!is_resource($server)) throw new RuntimeException('Could not start the local PHP server.');
    fclose($pipes[0]);
    $listening = false;
    for ($attempt = 0; $attempt < 50; $attempt++) {
        $socket = @stream_socket_client('tcp://' . $address, $errno, $error, 0.15);
        if ($socket !== false) {
            fclose($socket);
            $listening = true;
            break;
        }
        usleep(100000);
    }
    if (!$listening) throw new RuntimeException('The local PHP server did not start.');

    $request = static function (?array $form = null, string $cookie = '') use ($address): array {
        $headers = $cookie === '' ? [] : ['Cookie: ' . $cookie];
        if ($form !== null) $headers[] = 'Content-Type: application/x-www-form-urlencoded';
        $context = stream_context_create(['http' => [
            'method' => $form === null ? 'GET' : 'POST',
            'header' => implode("\r\n", $headers),
            'content' => $form === null ? '' : http_build_query($form),
            'ignore_errors' => true,
            'timeout' => 5,
        ]]);
        $body = file_get_contents('http://' . $address . '/sc-network-alert.php', false, $context);
        if ($body === false) throw new RuntimeException('The local request failed.');
        $response = implode("\n", $http_response_header ?? []);
        preg_match('/^HTTP\/\S+ (\d+)/', $response, $status);
        preg_match('/^Set-Cookie: ([^;\r\n]+)/mi', $response, $setCookie);
        preg_match('/name="csrf" value="([a-f0-9]{64})"/', $body, $token);
        return [(int)($status[1] ?? 0), $setCookie[1] ?? '', $token[1] ?? '', $body];
    };

    [$status, $cookie, $token, $body] = $request();
    check($status === 200 && $cookie !== '' && $token !== '', 'the rendered page issues a session token');

    $actions = [
        'set_level' => [['level' => 'green', 'message' => 'Local test'], 'Alert level set to GREEN'],
        'manual_push' => [[], 'Manual push sent to 1 subscriber'],
        'mark_reviewed' => [['report_id' => 1], 'Report #1 marked reviewed'],
        'mark_all_reviewed' => [[], 'All reports marked reviewed'],
        'reset_sub_failures' => [['sub_id' => 1], 'Push failures reset for subscriber #1'],
        'delete_sub' => [['sub_id' => 1], 'Subscriber #1 removed'],
    ];

    preg_match_all('/<form\b[^>]*\bmethod="post"[^>]*>(.*?)<\/form>/si', $body, $forms);
    $rendered = [];
    foreach ($forms[1] as $form) {
        preg_match('/<button\b[^>]*\bname="([^"]+)"/', $form, $button);
        $action = $button[1] ?? '';
        check(substr_count($form, 'type="hidden" name="csrf" value="' . $token . '"') === 1,
            "the " . ($action !== '' ? $action : 'settings') . " form carries the current session token once");
        if (isset($actions[$action])) $rendered[$action] = true;
    }

    check(count($rendered) === count($actions), 'all six available reporting, push and clear actions have rendered forms');

    [, $otherCookie, $otherToken] = $request();
    check($otherCookie !== $cookie && $otherToken !== '' && $otherToken !== $token,
        'a different session has a different token');
    $calls = $scratch . '/calls.log';
    $before = file_get_contents($calls);
    foreach ($actions as $action => [$fields]) {
        [$status, , , $body] = $request([$action => 1] + $fields, $cookie);
        check($status === 403 && str_contains($body, 'Reload the Network Alert page'), "{$action} refuses a missing token");
    }
    foreach (['save_alert_settings', 'reset_alert_settings', 'revoke_reporting_key', 'restore_reporting_site'] as $action) {
        [$status, , , $body] = $request([$action => 1], $cookie);
        check($status === 403 && str_contains($body, 'Reload the Network Alert page'), "{$action} refuses a missing token");
    }
    foreach (['wrong' => str_repeat('0', 64), 'non-string' => ['value'], 'other session' => $otherToken] as $label => $invalid) {
        [$status, , , $body] = $request(['set_level' => 1, 'csrf' => $invalid], $cookie);
        check($status === 403 && str_contains($body, 'Reload the Network Alert page'), "refuses the {$label} token");
    }
    check(file_get_contents($calls) === $before, 'refused requests do not open the database or request a broadcast');

    foreach ($actions as $action => [$fields, $notice]) {
        [$status, , , $body] = $request([$action => 1, 'csrf' => $token] + $fields, $cookie);
        check($status === 200 && str_contains($body, $notice), "{$action} still accepts the rendered session token");
    }
    check($db->query('SELECT level FROM sc_network_alert_state')->fetchColumn() === 'green',
        'the valid Green clear persisted');
    check($db->query('SELECT id, reviewed FROM sc_network_alert_reports')->fetchAll(PDO::FETCH_NUM) === [[1, 1], [2, 1]],
        'both reports are reviewed and the archive retains their records');
    check((int)$db->query('SELECT COUNT(*) FROM sc_push_subscribers')->fetchColumn() === 0,
        'the valid remove action deleted the subscriber');
    check(substr_count(file_get_contents($calls), "queued green:Local test\n") === 1
        && substr_count(file_get_contents($calls), "broadcast green:Local test\n") === 1,
        'only the intended Green queue and manual broadcast ran');
} finally {
    $db = null;
    if (is_resource($server)) {
        proc_terminate($server);
        proc_close($server);
    }
    if (is_dir($scratch)) {
        $files = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($scratch, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($files as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($scratch);
    }
}

// ===== SNAPSMACK EOF =====
