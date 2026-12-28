<?php
/**
 * SS-1875: Fleet private login address from the hub — regression checks.
 */

$root = dirname(__DIR__);
require_once $root . '/core/login-address.php';

$passed = 0;
$failed = 0;
$check = function (string $label, bool $cond) use (&$passed, &$failed): void {
    if ($cond) {
        echo "  ok    {$label}\n";
        $passed++;
    } else {
        echo "  FAIL  {$label}\n";
        $failed++;
    }
};

$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->exec("CREATE TABLE snap_settings (setting_key TEXT PRIMARY KEY, setting_val TEXT)");

$good = 'a7k9m2p4x8q3w5z1n6b8c4v2';
$check('accepts 24-char random fleet slug', snapsmack_login_fleet_problem($good, $root, $pdo, []) === '');
$check('refuses common word administrator', snapsmack_login_fleet_problem('administrator', $root, $pdo, []) !== '');
$check('refuses short <12 non-hyphen slug', snapsmack_login_fleet_problem('ab-cd-ef-gh', $root, $pdo, []) !== '');

$now = 1796800000;
snapsmack_login_fleet_apply($pdo, $good, 2, 'https://hub.example', 'Main Hub', $now);
$s = snapsmack_login_settings($pdo);
$check('fleet_apply sets login_slug and chosen_at', snapsmack_login_slug_chosen($s) && snapsmack_login_slug($s) === $good);
$check('fleet_apply enables fleet mode and 2-month due_at', snapsmack_login_fleet_enabled($s) && snapsmack_login_fleet_due_at($s) > $now);
$check('overdue is false before due_at and true at due_at', !snapsmack_login_fleet_overdue($s, $now + 60) && snapsmack_login_fleet_overdue($s, snapsmack_login_fleet_due_at($s)));
$check('refuses reusing most recent fleet slug (SHA-256 history)', snapsmack_login_fleet_problem($good, $root, $pdo, $s) !== '');

// Push 12 more distinct slugs so the 1st falls out of last-12 window
for ($i = 1; $i <= 12; $i++) {
    $next = sprintf('k%02dxxxxxxxxxxxxxxxxxxxxx', $i);
    snapsmack_login_fleet_apply($pdo, $next, 1, 'https://hub.example', 'Main Hub', $now + $i);
}
$s13 = snapsmack_login_settings($pdo);
$check('history caps at 12 SHA-256 hashes', count(snapsmack_login_fleet_hashes($s13)) === 12);
$check('13th-oldest slug is no longer blocked once evicted from last 12', snapsmack_login_fleet_problem($good, $root, $pdo, $s13) === '');

// Spoke expiry + opt-out
snapsmack_login_upsert_setting($pdo, 'multisite_role', 'spoke');
$sSpoke = snapsmack_login_settings($pdo);
$due = snapsmack_login_fleet_due_at($sSpoke);
$check('spoke_expired true when spoke is overdue (if checked at due)',
    ($sSpoke['multisite_role'] ?? '') === 'spoke' && snapsmack_login_fleet_overdue($sSpoke, $due));
$check('fleet_warning_days returns null >7 days out, 7 at 7d, 1 at <1d, null when overdue',
    snapsmack_login_fleet_warning_days($sSpoke, $due - (8 * 86400)) === null
    && snapsmack_login_fleet_warning_days($sSpoke, $due - (7 * 86400)) === 7
    && snapsmack_login_fleet_warning_days($sSpoke, $due - 3600) === 1
    && snapsmack_login_fleet_warning_days($sSpoke, $due) === null);
snapsmack_login_fleet_opt_out($pdo);
$sOut = snapsmack_login_settings($pdo);
$check('opt_out clears fleet_login_enabled and due_at', !snapsmack_login_fleet_enabled($sOut) && snapsmack_login_fleet_due_at($sOut) === 0);

// Source / structural checks across API, login, 2FA, break-glass, and settings
$api = (string)file_get_contents($root . '/core/multisite-api.php');
$check('multisite/login-address GET, check, commit, rotate exist',
    str_contains($api, "\$resource === 'login-address' && \$sub_action === '' && \$method === 'GET'")
    && str_contains($api, "\$resource === 'login-address' && \$sub_action === 'check' && \$method === 'POST'")
    && str_contains($api, "\$resource === 'login-address' && \$sub_action === 'commit' && \$method === 'POST'")
    && str_contains($api, "\$resource === 'login-address' && \$sub_action === 'rotate' && \$method === 'POST'"));
$check('commit owner email explicitly omits old and new addresses',
    str_contains($api, 'neither the old nor the new address is included in this email'));
$rotateBlock = substr($api, (int)strpos($api, "\$resource === 'login-address' && \$sub_action === 'rotate'"));
$check('rotate selects and presents api_key_local (hub->spoke), never api_key_remote',
    str_contains($rotateBlock, 'SELECT id, site_url, site_name, api_key_local')
    && str_contains($rotateBlock, "\$sp['api_key_local']")
    && !str_contains($rotateBlock, 'api_key_remote'));

$snapIn = (string)file_get_contents($root . '/snap-in.php');
$twoFa  = (string)file_get_contents($root . '/smack-2fa-verify.php');
$bg     = (string)file_get_contents($root . '/break-glass.php');
$recPos = (int)strpos($twoFa, "\$verify_type === 'recovery'");
$recBlock = substr($twoFa, $recPos);
$expInRec = strpos($recBlock, 'snapsmack_login_fleet_spoke_expired($pdo)');
$burnInRec = strpos($recBlock, 'UPDATE snap_users SET totp_recovery_json');
$check('snap-in and 2fa-verify (TOTP + recovery) enforce spoke expiry before burning recovery code',
    str_contains($snapIn, 'snapsmack_login_fleet_spoke_expired($pdo)')
    && str_contains($twoFa, 'snapsmack_login_fleet_spoke_expired($pdo)')
    && $expInRec !== false && $burnInRec !== false && $expInRec < $burnInRec
    && str_contains($snapIn, "This site's login address has expired. Log in to your hub and rotate it under Fleet Settings, Fleet login address."));
$check('break-glass clears fleet opt-in on consume and shows path only when verified',
    str_contains($bg, 'snapsmack_login_fleet_opt_out($pdo)')
    && str_contains($bg, 'Current login path:'));

$header = (string)file_get_contents($root . '/core/admin-header.php');
$check('admin-header renders 7-day fleet login warning using existing admin-top-notice banner',
    str_contains($header, 'snapsmack_fleet_login_warning_days')
    && str_contains($header, '<div class="alert alert-warning admin-top-notice" role="status">')
    && str_contains($header, "This site's login address expires in"));

// Executed end-to-end tests (stub spoke for rotate key direction; expired spoke 2FA recovery)
$tmpDir = sys_get_temp_dir() . '/ss1875_exec_' . bin2hex(random_bytes(4));
@mkdir($tmpDir . '/core', 0755, true);
@mkdir($tmpDir . '/data/sessions', 0700, true);
$rmTree = static function (string $dir) use (&$rmTree): void {
    if (!is_dir($dir)) return;
    foreach (scandir($dir) ?: [] as $f) {
        if ($f === '.' || $f === '..') continue;
        $p = $dir . '/' . $f;
        is_dir($p) ? $rmTree($p) : @unlink($p);
    }
    @rmdir($dir);
};
$pickPort = static function (): int {
    $s = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
    if (!$s) return 0;
    $name = stream_socket_get_name($s, false);
    fclose($s);
    return (int)substr((string)$name, strrpos((string)$name, ':') + 1);
};
$startPhpServer = static function (string $docRoot, int $port, ?string $router = null) {
    $cmd = [PHP_BINARY, '-d', 'extension=pdo_sqlite', '-d', 'extension=curl', '-S', "127.0.0.1:{$port}", '-t', $docRoot];
    if ($router !== null) $cmd[] = $router;
    $proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($proc)) return null;
    fclose($pipes[0]);
    $deadline = microtime(true) + 5.0;
    while (microtime(true) < $deadline) {
        $c = @fsockopen('127.0.0.1', $port, $e1, $e2, 0.2);
        if ($c) { fclose($c); return [$proc, $pipes]; }
        usleep(50000);
    }
    proc_terminate($proc);
    return null;
};

foreach (glob($root . '/core/*.php') ?: [] as $cf) {
    if (basename($cf) === 'db.php') continue;
    copy($cf, $tmpDir . '/core/' . basename($cf));
}
copy($root . '/smack-2fa-verify.php', $tmpDir . '/smack-2fa-verify.php');
// SS-2061: the 2FA step answers only through the login address; snap-in.php
// defines this constant and includes the file for ?step=2fa. This fixture has
// no snap-in.php (it tests the 2FA logic on SQLite), so a one-line entry file
// enters exactly as snap-in.php does. The real route is proven on MariaDB by
// tests/login-2fa-step-at-login-address-http-regression.php.
file_put_contents($tmpDir . '/login-2fa-step.php',
    "<?php\ndefine('SNAPSMACK_2FA_AT_LOGIN_ADDRESS', true);\nrequire __DIR__ . '/smack-2fa-verify.php';\n");
copy($root . '/api.php', $tmpDir . '/api.php');
$dbPath = str_replace('\\', '/', $tmpDir . '/test.sqlite');
file_put_contents($tmpDir . '/core/db.php', "<?php\n\$pdo = new PDO('sqlite:{$dbPath}');\n\$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);\n@\$pdo->sqliteCreateFunction('NOW', static fn() => gmdate('Y-m-d H:i:s'));\n");

require_once $root . '/core/totp.php';
$testDb = new PDO("sqlite:{$dbPath}");
$testDb->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$testDb->exec("CREATE TABLE snap_settings (setting_key TEXT PRIMARY KEY, setting_val TEXT)");
$testDb->exec("CREATE TABLE snap_users (id INTEGER PRIMARY KEY, username TEXT, user_role TEXT, password_hash TEXT, preferred_skin TEXT, force_password_change INTEGER DEFAULT 0, totp_enabled INTEGER DEFAULT 0, totp_secret TEXT, totp_recovery_json TEXT, email TEXT)");
$testDb->exec("CREATE TABLE snap_multisite_nodes (id INTEGER PRIMARY KEY, role TEXT, site_url TEXT, site_name TEXT, api_key_local TEXT, api_key_remote TEXT, api_key_backup TEXT, status TEXT, connected_at TEXT, last_seen_at TEXT)");
$testDb->exec("CREATE TABLE snap_totp_trusted_devices (id INTEGER PRIMARY KEY, user_id INTEGER, token_hash TEXT, expires_at TEXT)");
$testDb->exec("CREATE TABLE snap_totp_attempts (id INTEGER PRIMARY KEY, user_id INTEGER, ip TEXT, attempted_at INTEGER)");

$totpSecret = 'JBSWY3DPEHPK3PXP';
$totpCode = totp_code($totpSecret);
$recHash = password_hash('REC12345', PASSWORD_DEFAULT);
$pwHash = password_hash('correct-horse-battery', PASSWORD_DEFAULT);
$testDb->prepare("INSERT INTO snap_users (id, username, user_role, password_hash, totp_enabled, totp_secret, totp_recovery_json, email) VALUES (1, 'admin', 'admin', ?, 1, ?, ?, 'owner@example.test')")
    ->execute([$pwHash, $totpSecret, json_encode([$recHash])]);

$spokePort = $pickPort();
$hubPort = $pickPort();
$hubCallKey = bin2hex(random_bytes(16));
$spokeLocalKey = bin2hex(random_bytes(16));   // hub->spoke (expected)
$spokeRemoteKey = bin2hex(random_bytes(16));  // spoke->hub (wrong if sent by rotate)
$spokeLog = str_replace('\\', '/', $tmpDir . '/spoke_calls.json');

$testDb->prepare("INSERT INTO snap_multisite_nodes (id, role, site_url, site_name, api_key_local, api_key_remote, api_key_backup, status) VALUES (1, 'hub', 'http://127.0.0.1:{$hubPort}', 'HubCaller', ?, '', '', 'active')")
    ->execute([$hubCallKey]);
$testDb->prepare("INSERT INTO snap_multisite_nodes (id, role, site_url, site_name, api_key_local, api_key_remote, api_key_backup, status) VALUES (2, 'spoke', 'http://127.0.0.1:{$spokePort}', 'StubSpoke', ?, ?, '', 'active')")
    ->execute([$spokeLocalKey, $spokeRemoteKey]);
$testDb->exec("INSERT INTO snap_settings (setting_key, setting_val) VALUES ('multisite_role', 'hub'), ('site_name', 'Hub')");

file_put_contents($tmpDir . '/spoke_router.php', "<?php\n"
    . "\$auth = \$_SERVER['HTTP_AUTHORIZATION'] ?? '';\n"
    . "\$route = \$_GET['route'] ?? '';\n"
    . "\$logFile = '{$spokeLog}';\n"
    . "\$log = file_exists(\$logFile) ? json_decode(file_get_contents(\$logFile), true) : [];\n"
    . "\$log[] = ['route' => \$route, 'auth' => \$auth];\n"
    . "file_put_contents(\$logFile, json_encode(\$log));\n"
    . "header('Content-Type: application/json');\n"
    . "if (\$auth !== 'Bearer {$spokeLocalKey}') { http_response_code(401); echo json_encode(['error' => 'Unauthorized']); exit; }\n"
    . "echo json_encode(['ok' => true]);\n");

$spokeSrv = $startPhpServer($tmpDir, $spokePort, $tmpDir . '/spoke_router.php');
$hubSrv = $startPhpServer($tmpDir, $hubPort);
if ($spokeSrv && $hubSrv) {
    $ch = curl_init("http://127.0.0.1:{$hubPort}/api.php?route=multisite/login-address/rotate");
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => ["Authorization: Bearer {$hubCallKey}", 'Content-Type: application/json'],
        CURLOPT_POSTFIELDS => json_encode([
            'slug' => 'm9x4p2q7w8k3z6b1n5v2',
            'interval_months' => 2,
            'reauth_password' => 'correct-horse-battery',
            'reauth_totp' => $totpCode,
        ]),
    ]);
    $rotResp = curl_exec($ch);
    $rotCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $calls = file_exists($spokeLog) ? json_decode((string)file_get_contents($spokeLog), true) : [];
    $checkCalls = array_values(array_filter($calls, static fn($c) => ($c['route'] ?? '') === 'multisite/login-address/check'));
    $chBad = curl_init("http://127.0.0.1:{$spokePort}/api.php?route=multisite/login-address/check");
    curl_setopt_array($chBad, [
        CURLOPT_POST => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => ["Authorization: Bearer {$spokeRemoteKey}", 'Content-Type: application/json'],
        CURLOPT_POSTFIELDS => '{}',
    ]);
    curl_exec($chBad);
    $badCode = (int)curl_getinfo($chBad, CURLINFO_HTTP_CODE);
    $rotOk = $rotCode === 200 && $badCode === 401 && count($checkCalls) === 1 && ($checkCalls[0]['auth'] ?? '') === "Bearer {$spokeLocalKey}";
    if (!$rotOk) echo "    [debug rotate] code={$rotCode} badCode={$badCode} resp={$rotResp} calls=" . json_encode($calls) . "\n";
    $check('executed rotate: stub spoke returns 401 for api_key_remote and 200 for api_key_local', $rotOk);

    // (b) Expired spoke 2FA recovery-code login: error shown, no session, code unused
    $testDb->exec("INSERT OR REPLACE INTO snap_settings (setting_key, setting_val) VALUES ('multisite_role', 'spoke'), ('fleet_login_enabled', '1'), ('fleet_login_due_at', '" . (time() - 120) . "')");
    file_put_contents($tmpDir . '/seed_2fa.php', "<?php\n"
        . "session_save_path(__DIR__ . '/data/sessions');\n"
        . "session_start();\n"
        . "\$_SESSION['totp_pending_user_id'] = 1;\n"
        . "\$_SESSION['totp_fail_count'] = 0;\n"
        . "echo 'SEEDED';\n");
    $cookieFile = $tmpDir . '/cookies.txt';
    $ch = curl_init("http://127.0.0.1:{$hubPort}/seed_2fa.php");
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEJAR => $cookieFile]);
    curl_exec($ch);

    $ch = curl_init("http://127.0.0.1:{$hubPort}/login-2fa-step.php");
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_COOKIEFILE => $cookieFile,
        CURLOPT_COOKIEJAR => $cookieFile,
        CURLOPT_POSTFIELDS => http_build_query(['verify_type' => 'recovery', 'recovery_code' => 'REC12345']),
    ]);
    $recHtml = (string)curl_exec($ch);
    $recCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $remainingCodes = json_decode((string)$testDb->query("SELECT totp_recovery_json FROM snap_users WHERE id = 1")->fetchColumn(), true);
    file_put_contents($tmpDir . '/check_sess.php', "<?php\n"
        . "session_save_path(__DIR__ . '/data/sessions');\n"
        . "session_start();\n"
        . "echo json_encode(['user_login' => \$_SESSION['user_login'] ?? null, 'pending' => \$_SESSION['totp_pending_user_id'] ?? null]);\n");
    $ch = curl_init("http://127.0.0.1:{$hubPort}/check_sess.php");
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEFILE => $cookieFile]);
    $sessState = json_decode((string)curl_exec($ch), true);

    $recDecoded = html_entity_decode($recHtml, ENT_QUOTES | ENT_HTML5);
    $recOk = $recCode === 200
        && str_contains($recDecoded, "This site's login address has expired. Log in to your hub and rotate it under Fleet Settings, Fleet login address.")
        && empty($sessState['user_login'])
        && empty($sessState['pending'])
        && is_array($remainingCodes) && count($remainingCodes) === 1;
    if (!$recOk) echo "    [debug 2fa] code={$recCode} sess=" . json_encode($sessState) . " rem=" . json_encode($remainingCodes) . " body=" . preg_replace('/\s+/', ' ', strip_tags($recDecoded)) . "\n";
    $check('executed expired-spoke 2FA recovery: error shown, no redirect/session, code still unused', $recOk);

    // (c) Expired spoke no-totp_secret fallback: error shown, no redirect/session
    $testDb->exec("UPDATE snap_users SET totp_secret = '' WHERE id = 1");
    $ch = curl_init("http://127.0.0.1:{$hubPort}/seed_2fa.php");
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEJAR => $cookieFile]);
    curl_exec($ch);
    $ch = curl_init("http://127.0.0.1:{$hubPort}/login-2fa-step.php");
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_COOKIEFILE => $cookieFile,
        CURLOPT_COOKIEJAR => $cookieFile,
    ]);
    $noSecretHtml = html_entity_decode((string)curl_exec($ch), ENT_QUOTES | ENT_HTML5);
    $noSecretCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $ch = curl_init("http://127.0.0.1:{$hubPort}/check_sess.php");
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEFILE => $cookieFile]);
    $noSecretSess = json_decode((string)curl_exec($ch), true);
    $check('executed expired-spoke no-totp_secret fallback: error shown, no redirect/session',
        $noSecretCode === 200
        && str_contains($noSecretHtml, "This site's login address has expired. Log in to your hub and rotate it under Fleet Settings, Fleet login address.")
        && empty($noSecretSess['user_login'])
        && empty($noSecretSess['pending']));
} else {
    $check('executed test servers started', false);
}
if ($spokeSrv) { proc_terminate($spokeSrv[0]); }
if ($hubSrv) { proc_terminate($hubSrv[0]); }
$rmTree($tmpDir);

echo "\nss-1875-fleet-login-address-regression: {$passed} passed, {$failed} failed\n";
exit($failed > 0 ? 1 : 0);
// ===== SNAPSMACK EOF =====
