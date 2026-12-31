<?php
/**
 * Forced password change on first sign-in (PM 23472):
 *  1. Admin marks "Must choose a new password at next sign-in" when creating a user
 *     in smack-users.php and on an existing user in smack-edit-user.php.
 *  2. Unmarked accounts sign in normally without lockout.
 *  3. Marked accounts signing in with a temporary password can reach only
 *     smack-change-password.php until they set a new password != temporary.
 *  4. Other admin endpoints (smack-admin.php, smack-posts.php, smack-update.php)
 *     redirect back to smack-change-password.php until the change completes.
 *  5. Completing the change clears force_password_change in snap_users and session.
 *
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 */
declare(strict_types=1);

$root = dirname(__DIR__);
$needs = array_filter(['pdo_mysql', 'curl', 'mbstring'], static fn(string $x): bool => !extension_loaded($x));
$flags = [];
foreach ($needs as $extension) array_push($flags, '-d', "extension={$extension}");
if ($needs && getenv('SNAPSMACK_FPC_REEXEC') !== '1') {
    putenv('SNAPSMACK_FPC_REEXEC=1');
    putenv('SNAPSMACK_FPC_FLAGS=' . implode(' ', $flags));
    passthru(escapeshellarg(PHP_BINARY) . ' ' . implode(' ', $flags) . ' ' . escapeshellarg(__FILE__), $code);
    exit($code);
}
if ($needs) { fwrite(STDERR, 'FAIL: PHP lacks ' . implode(', ', $needs) . "\n"); exit(1); }
$flags = array_values(array_filter(explode(' ', (string)getenv('SNAPSMACK_FPC_FLAGS'))));

$bin = (string)getenv('SNAPSMACK_MARIADB_BIN');
$exe = PHP_OS_FAMILY === 'Windows' ? '.exe' : '';
$tool = static fn(string $name): string => $bin . DIRECTORY_SEPARATOR . $name . $exe;
foreach (['mariadb-install-db', 'mariadbd', 'mariadb'] as $name) {
    if ($bin === '' || !is_file($tool($name))) {
        fwrite(STDERR, "FAIL: SNAPSMACK_MARIADB_BIN does not hold {$name}.\n");
        exit(1);
    }
}

$fails = [];
$checks = 0;
$check = static function (string $what, bool $ok, string $saw = '') use (&$fails, &$checks): void {
    $checks++;
    if (!$ok) $fails[] = $what . ($saw !== '' ? " [{$saw}]" : '');
    echo ($ok ? 'PASS ' : 'FAIL ') . $what . ($ok ? '' : " [{$saw}]") . "\n";
};
$port = static function (): int {
    $s = stream_socket_server('tcp://127.0.0.1:0');
    $name = (string)stream_socket_get_name($s, false);
    fclose($s);
    return (int)substr($name, strrpos($name, ':') + 1);
};
$erase = static function (string $dir) use (&$erase): void {
    foreach (is_dir($dir) ? scandir($dir) : [] as $f) {
        if ($f === '.' || $f === '..') continue;
        is_dir("$dir/$f") ? $erase("$dir/$f") : @unlink("$dir/$f");
    }
    @rmdir($dir);
};

$work = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'fpc-' . bin2hex(random_bytes(4));
$site = "$work/site";
mkdir("$work/sessions", 0777, true);
$null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
$db = $web = null;

try {
    $dbPort = $port();
    $secret = bin2hex(random_bytes(16));
    exec(escapeshellarg($tool('mariadb-install-db')) . ' --datadir=' . escapeshellarg("$work/db")
        . " --port={$dbPort} --password={$secret} --silent 2>&1", $out, $code);
    if ($code !== 0) throw new RuntimeException('database: ' . implode(' ', array_slice($out, -2)));
    $db = proc_open([$tool('mariadbd'), "--defaults-file=$work/db/my.ini", '--bind-address=127.0.0.1', "--port={$dbPort}"],
        [['file', $null, 'r'], ['file', "$work/db.log", 'w'], ['file', "$work/db.log", 'a']], $p);
    $pdo = null;
    for ($i = 0; $i < 100 && !$pdo; $i++) {
        try { $pdo = new PDO("mysql:host=127.0.0.1;port={$dbPort};charset=utf8mb4", 'root', $secret, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]); }
        catch (Throwable $e) { usleep(150000); }
    }
    if (!$pdo) throw new RuntimeException('database never answered');
    $pdo->exec('CREATE DATABASE fpc CHARACTER SET utf8mb4');
    $load = proc_open([$tool('mariadb'), '-h127.0.0.1', "-P{$dbPort}", '-uroot', '--batch', 'fpc'],
        [['file', "$root/database/schema/snapsmack_canonical.sql", 'r'], ['file', "$work/db.log", 'a'], ['file', "$work/db.log", 'a']],
        $p, null, ['MYSQL_PWD' => $secret] + getenv());
    if (proc_close($load) !== 0) throw new RuntimeException('schema load failed');
    $pdo->exec('USE fpc');

    $adminPass = 'AdminPass1234!';
    $pdo->prepare("INSERT INTO snap_users (id,username,email,password_hash,user_role,force_password_change) VALUES (1,'admin','admin@example.com',?,'admin',0)")
        ->execute([password_hash($adminPass, PASSWORD_BCRYPT, ['cost' => 12])]);

    $copy = static function (string $from, string $to) use (&$copy): void {
        @mkdir($to, 0777, true);
        foreach (scandir($from) as $f) {
            if ($f === '.' || $f === '..') continue;
            is_dir("$from/$f") ? $copy("$from/$f", "$to/$f") : copy("$from/$f", "$to/$f");
        }
    };
    foreach (['core', 'assets'] as $dir) $copy("$root/$dir", "$site/$dir");
    foreach (glob("$root/*.php") as $f) copy($f, "$site/" . basename($f));
    file_put_contents("$site/core/db.php", "<?php\nrequire_once __DIR__ . '/constants.php';\n\$pdo = new PDO('mysql:host=127.0.0.1;port={$dbPort};dbname=fpc;charset=utf8mb4','root','{$secret}',"
        . "[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]);\n");

    $webPort = $port();
    $base = "http://127.0.0.1:{$webPort}/";
    $q = $pdo->prepare('INSERT INTO snap_settings (setting_key,setting_val) VALUES (?,?) ON DUPLICATE KEY UPDATE setting_val=VALUES(setting_val)');
    foreach (['site_url' => $base, 'site_name' => 'FPC FIXTURE', 'site_mode' => 'photoblog', 'installed_at' => date('Y-m-d H:i:s')] as $k => $v) {
        $q->execute([$k, $v]);
    }
    file_put_contents("$work/router.php", "<?php\n\$p = parse_url(\$_SERVER['REQUEST_URI'], PHP_URL_PATH);\n"
        . "if (\$p === '/snap-in') { require '$site/snap-in.php'; return true; }\n"
        . "return false;\n");
    $web = proc_open(array_merge([PHP_BINARY], $flags, ['-d', 'display_errors=0', '-d', 'memory_limit=512M',
        '-S', "127.0.0.1:{$webPort}", '-t', $site, "$work/router.php"]), [['file', $null, 'r'], ['file', "$work/web.log", 'w'], ['file', "$work/web.log", 'a']], $p, $site);
    for ($i = 0; $i < 80; $i++) { if ($s = @fsockopen('127.0.0.1', $webPort, $n, $e, 0.3)) { fclose($s); break; } usleep(150000); }

    $http = static function (string $cookieFile, string $path, ?array $post = null): array {
        global $base;
        $ch = curl_init($base . ltrim($path, '/'));
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HEADER         => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_COOKIEJAR      => $cookieFile,
            CURLOPT_COOKIEFILE     => $cookieFile,
        ]);
        if ($post !== null) {
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($post));
        }
        $raw = (string)curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $hLen = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        unset($ch);
        $hdrs = substr($raw, 0, $hLen);
        $body = substr($raw, $hLen);
        $loc = '';
        if (preg_match('/^Location:\s*(.+)$/mi', $hdrs, $m)) $loc = trim($m[1]);
        $csrf = '';
        if (preg_match('/name=["\']csrf_token["\']\s+value=["\']([^"\']+)["\']/i', $body, $cm)) $csrf = $cm[1];
        return ['code' => $code, 'location' => $loc, 'body' => $body, 'csrf' => $csrf];
    };

    $adminCookies = "$work/admin.cookies";
    $r = $http($adminCookies, 'snap-in');
    $r = $http($adminCookies, 'snap-in', ['csrf_token' => $r['csrf'], 'login_tab' => 'password', 'username' => 'admin', 'password' => $adminPass]);
    $check('unmarked admin signs in without forced password change',
        $r['code'] === 302 && strpos($r['location'], 'smack-change-password.php') === false,
        "{$r['code']} -> {$r['location']}");
    $r = $http($adminCookies, 'smack-admin.php');
    $check('unmarked admin reaches smack-admin.php', $r['code'] === 200, (string)$r['code']);

    // Create a marked user and an unmarked user via smack-users.php
    $tempPass = 'TempPass1234!';
    $uGet = $http($adminCookies, 'smack-users.php');
    $r = $http($adminCookies, 'smack-users.php', [
        'csrf_token' => $uGet['csrf'],
        'username' => 'garrett',
        'display_name' => 'Garrett',
        'email' => 'garrett@example.com',
        'user_role' => 'admin',
        'password' => $tempPass,
        'force_password_change' => '1',
        'add_user' => '1',
    ]);
    $check('smack-users.php creates marked user', $r['code'] === 200 && strpos($r['body'], 'Access granted for user: garrett') !== false);
    $garrettRow = $pdo->query("SELECT id, force_password_change FROM snap_users WHERE username='garrett'")->fetch();
    $check('snap_users stores force_password_change = 1 for marked user', (int)($garrettRow['force_password_change'] ?? 0) === 1);

    $r = $http($adminCookies, 'smack-users.php', [
        'csrf_token' => $uGet['csrf'],
        'username' => 'normaluser',
        'display_name' => 'Normal',
        'email' => 'normal@example.com',
        'user_role' => 'editor',
        'password' => $tempPass,
        'add_user' => '1',
    ]);
    $normalRow = $pdo->query("SELECT id, force_password_change FROM snap_users WHERE username='normaluser'")->fetch();
    $check('snap_users stores force_password_change = 0 when checkbox unchecked', (int)($normalRow['force_password_change'] ?? -1) === 0);

    // Marked user signs in with temporary password
    $gCookies = "$work/garrett.cookies";
    $gLogin = $http($gCookies, 'snap-in');
    $r = $http($gCookies, 'snap-in', ['csrf_token' => $gLogin['csrf'], 'login_tab' => 'password', 'username' => 'garrett', 'password' => $tempPass]);
    $check('marked user login redirects to smack-change-password.php',
        $r['code'] === 302 && strpos($r['location'], 'smack-change-password.php') !== false,
        "{$r['code']} -> {$r['location']}");

    foreach (['smack-admin.php', 'smack-manage.php', 'smack-update.php', 'sybu-data.php', 'smack-post-solo.php'] as $blocked) {
        $r = $http($gCookies, $blocked);
        $check("marked user cannot skip to {$blocked}",
            $r['code'] === 302 && strpos($r['location'], 'smack-change-password.php') !== false,
            "{$r['code']} -> {$r['location']}");
    }

    // Desktop-app sign-in (api.php?route=desktop-auth/enroll) must refuse marked user
    $hubRawKey = bin2hex(random_bytes(32));
    $pdo->prepare("INSERT INTO snap_ohsnap_keys (key_prefix, key_hash, key_type, is_active, user_id, label) VALUES (?, ?, 'hub', 1, ?, 'fpc-test')")
        ->execute([substr($hubRawKey, 0, 8), hash('sha256', $hubRawKey), (int)$garrettRow['id']]);
    $daCh = curl_init($base . 'api.php?route=desktop-auth/enroll');
    curl_setopt_array($daCh, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_HTTPHEADER     => ['Content-Type: application/json', 'Authorization: Bearer ' . $hubRawKey],
        CURLOPT_POSTFIELDS     => json_encode([
            'username'    => 'garrett',
            'password'    => $tempPass,
        ]),
    ]);
    $daBody = (string)curl_exec($daCh);
    $daCode = (int)curl_getinfo($daCh, CURLINFO_HTTP_CODE);
    unset($daCh);
    $check('desktop-auth/enroll refuses marked user with 403',
        $daCode === 403 && strpos($daBody, 'Password change required') !== false,
        "{$daCode}: {$daBody}");

    // TOTP-pending session cannot reach smack-change-password.php before second factor
    $totpPass = 'TotpTempPass1!';
    $totpHash = password_hash($totpPass, PASSWORD_BCRYPT, ['cost' => 12]);
    $pdo->prepare("INSERT INTO snap_users (username,email,password_hash,user_role,force_password_change,totp_enabled,totp_secret) VALUES ('totpmarked','totp@example.com',?,'admin',1,1,'JBSWY3DPEHPK3PXP')")
        ->execute([$totpHash]);
    $tCookies = "$work/totp.cookies";
    $tLogin = $http($tCookies, 'snap-in');
    $r = $http($tCookies, 'snap-in', ['csrf_token' => $tLogin['csrf'], 'login_tab' => 'password', 'username' => 'totpmarked', 'password' => $totpPass]);
    $check('TOTP-enabled marked user is sent to ?step=2fa first',
        $r['code'] === 302 && strpos($r['location'], 'step=2fa') !== false,
        "{$r['code']} -> {$r['location']}");
    $r = $http($tCookies, 'smack-change-password.php');
    $check('TOTP-pending session cannot GET smack-change-password.php before 2FA',
        $r['code'] === 302 && strpos($r['location'], 'snap-in') !== false,
        "{$r['code']} -> {$r['location']}");
    $r2fa = $http($tCookies, 'snap-in?step=2fa');
    $r = $http($tCookies, 'smack-change-password.php', ['csrf_token' => $r2fa['csrf'], 'password' => 'BypassedPass99!', 'confirm' => 'BypassedPass99!']);
    $storedTotpHash = (string)$pdo->query("SELECT password_hash FROM snap_users WHERE username='totpmarked'")->fetchColumn();
    $check('TOTP-pending session cannot POST smack-change-password.php before 2FA',
        ($r['code'] === 302 || $r['code'] === 403) && $storedTotpHash === $totpHash,
        "{$r['code']}");

    $r = $http($gCookies, 'smack-change-password.php');
    $check('marked user can load smack-change-password.php', $r['code'] === 200 && strpos($r['body'], 'SET A NEW PASSWORD') !== false);

    // Same password as temporary must be refused
    $rFail = $http($gCookies, 'smack-change-password.php', ['csrf_token' => $r['csrf'], 'password' => $tempPass, 'confirm' => $tempPass]);
    $check('reusing temporary password is refused',
        $rFail['code'] === 200 && strpos($rFail['body'], 'cannot be the same') !== false);
    $still = (int)$pdo->query("SELECT force_password_change FROM snap_users WHERE username='garrett'")->fetchColumn();
    $check('force_password_change stays 1 after same-password refusal', $still === 1);

    // Choosing a new password succeeds and clears the mark
    $newPass = 'GarrettNewPass99!';
    $rOk = $http($gCookies, 'smack-change-password.php', ['csrf_token' => $rFail['csrf'] ?: $r['csrf'], 'password' => $newPass, 'confirm' => $newPass]);
    $check('valid new password redirects into admin',
        $rOk['code'] === 302 && strpos($rOk['location'], 'smack-admin.php') !== false,
        "{$rOk['code']} -> {$rOk['location']}");
    $cleared = (int)$pdo->query("SELECT force_password_change FROM snap_users WHERE username='garrett'")->fetchColumn();
    $check('force_password_change cleared to 0 in snap_users', $cleared === 0);
    $r = $http($gCookies, 'smack-admin.php');
    $check('user reaches smack-admin.php after setting new password', $r['code'] === 200, (string)$r['code']);

    // Existing user with an already-open session: marking locks, unmarking releases
    $nOpenCookies = "$work/normal_open.cookies";
    $nOpenLogin = $http($nOpenCookies, 'snap-in');
    $http($nOpenCookies, 'snap-in', ['csrf_token' => $nOpenLogin['csrf'], 'login_tab' => 'password', 'username' => 'normaluser', 'password' => $tempPass]);
    $r = $http($nOpenCookies, 'smack-manage.php');
    $check('open session reaches smack-manage.php before marking', $r['code'] === 200, (string)$r['code']);

    // Existing user marked via smack-edit-user.php
    $eGet = $http($adminCookies, 'smack-edit-user.php?id=' . (int)$normalRow['id']);
    $r = $http($adminCookies, 'smack-edit-user.php?id=' . (int)$normalRow['id'], [
        'csrf_token' => $eGet['csrf'],
        'display_name' => 'Normal',
        'email' => 'normal@example.com',
        'user_role' => 'editor',
        'password' => '',
        'password_confirm' => '',
        'force_password_change' => '1',
        'update_user' => '1',
    ]);
    $check('smack-edit-user.php marks existing user', $r['code'] === 200 && strpos($r['body'], 'User updated successfully') !== false);
    $r = $http($nOpenCookies, 'smack-manage.php');
    $check('open session is immediately forced to smack-change-password.php after marking',
        $r['code'] === 302 && strpos($r['location'], 'smack-change-password.php') !== false,
        "{$r['code']} -> {$r['location']}");

    // Admin unmarks existing user -> open session is released
    $eGet2 = $http($adminCookies, 'smack-edit-user.php?id=' . (int)$normalRow['id']);
    $http($adminCookies, 'smack-edit-user.php?id=' . (int)$normalRow['id'], [
        'csrf_token' => $eGet2['csrf'],
        'display_name' => 'Normal',
        'email' => 'normal@example.com',
        'user_role' => 'editor',
        'password' => '',
        'password_confirm' => '',
        'update_user' => '1',
    ]);
    $r = $http($nOpenCookies, 'smack-manage.php');
    $check('unmarking releases already-open session', $r['code'] === 200, (string)$r['code']);

    // Re-mark and verify fresh sign-in is forced
    $eGet3 = $http($adminCookies, 'smack-edit-user.php?id=' . (int)$normalRow['id']);
    $http($adminCookies, 'smack-edit-user.php?id=' . (int)$normalRow['id'], [
        'csrf_token' => $eGet3['csrf'],
        'display_name' => 'Normal',
        'email' => 'normal@example.com',
        'user_role' => 'editor',
        'password' => '',
        'password_confirm' => '',
        'force_password_change' => '1',
        'update_user' => '1',
    ]);
    $nCookies = "$work/normal.cookies";
    $nLogin = $http($nCookies, 'snap-in');
    $r = $http($nCookies, 'snap-in', ['csrf_token' => $nLogin['csrf'], 'login_tab' => 'password', 'username' => 'normaluser', 'password' => $tempPass]);
    $check('existing marked user forced to smack-change-password.php on next sign-in',
        $r['code'] === 302 && strpos($r['location'], 'smack-change-password.php') !== false,
        "{$r['code']} -> {$r['location']}");
} finally {
    foreach ([$web, $db] as $process) if (is_resource($process)) { proc_terminate($process); proc_close($process); }
    usleep(300000);
    $erase($work);
}

echo ($fails ? 'FAIL' : 'PASS') . ": force-password-change first sign-in ({$checks} checks" . ($fails ? ', ' . count($fails) . ' failed' : '') . ")\n";
exit($fails ? 1 : 0);

// ===== SNAPSMACK EOF =====
