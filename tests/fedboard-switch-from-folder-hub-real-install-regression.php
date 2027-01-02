<?php
/**
 * FEDBOARD can switch sites when the hub is in a folder.
 *
 * Runs the real page on a private MariaDB and PHP server. The spoke's address
 * does not answer, so "could not be reached" means the switch was accepted and
 * tried. A refusal says it did not begin on this fleet.
 *
 * FAILS without SNAPSMACK_MARIADB_BIN rather than skipping.
 *
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 */
declare(strict_types=1);

$root = dirname(__DIR__);
$needs = array_filter(['pdo_mysql', 'mbstring', 'dom', 'curl', 'openssl'], static fn(string $x): bool => !extension_loaded($x));
$flags = [];
foreach ($needs as $extension) array_push($flags, '-d', "extension={$extension}");
if ($needs && getenv('SNAPSMACK_FBFOLDER_REEXEC') !== '1') {
    putenv('SNAPSMACK_FBFOLDER_REEXEC=1');
    putenv('SNAPSMACK_FBFOLDER_FLAGS=' . implode(' ', $flags));
    passthru(escapeshellarg(PHP_BINARY) . ' ' . implode(' ', $flags) . ' ' . escapeshellarg(__FILE__), $code);
    exit($code);
}
if ($needs) { fwrite(STDERR, 'FAIL: PHP lacks ' . implode(', ', $needs) . "\n"); exit(1); }
$flags = array_values(array_filter(explode(' ', (string)getenv('SNAPSMACK_FBFOLDER_FLAGS'))));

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
$check = static function (string $what, bool $ok, string $saw = '') use (&$fails): void {
    if (!$ok) $fails[] = $what;
    echo ($ok ? 'PASS ' : 'FAIL ') . $what . ($ok ? '' : "   [{$saw}]") . "\n";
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

$work = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'fbfolder-' . bin2hex(random_bytes(4));
$site = "$work/site/Hub";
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
    if (!$pdo) throw new RuntimeException('the database never answered');
    $pdo->exec('CREATE DATABASE fbfolder CHARACTER SET utf8mb4');
    $load = proc_open([$tool('mariadb'), '-h127.0.0.1', "-P{$dbPort}", '-uroot', '--batch', 'fbfolder'],
        [['file', "$root/database/schema/snapsmack_canonical.sql", 'r'], ['file', "$work/db.log", 'a'], ['file', "$work/db.log", 'a']],
        $p, null, ['MYSQL_PWD' => $secret] + getenv());
    if (proc_close($load) !== 0) throw new RuntimeException('the schema did not load');
    $pdo->exec('USE fbfolder');
    $pdo->exec("INSERT INTO snap_users (id,username,password_hash,user_role) VALUES (9,'fixture','fixture','admin')");

    $set = static function (array $values) use ($pdo): void {
        $q = $pdo->prepare('INSERT INTO snap_settings (setting_key,setting_val) VALUES (?,?) ON DUPLICATE KEY UPDATE setting_val=VALUES(setting_val)');
        foreach ($values as $k => $v) $q->execute([$k, $v]);
    };

    $copy = static function (string $from, string $to) use (&$copy): void {
        @mkdir($to, 0777, true);
        foreach (scandir($from) as $f) {
            if ($f === '.' || $f === '..') continue;
            is_dir("$from/$f") ? $copy("$from/$f", "$to/$f") : copy("$from/$f", "$to/$f");
        }
    };
    foreach (['core', 'assets'] as $dir) $copy("$root/$dir", "$site/$dir");
    foreach (glob("$root/*.php") as $f) copy($f, "$site/" . basename($f));
    file_put_contents("$site/core/db.php", "<?php\nrequire_once __DIR__ . '/constants.php';\n\$pdo = new PDO('mysql:host=127.0.0.1;port={$dbPort};dbname=fbfolder;charset=utf8mb4','root','{$secret}',"
        . "[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]);\n");
    file_put_contents("$site/fixture-sign-in.php", "<?php\nrequire __DIR__ . '/core/session-store.php'; snap_use_private_session_store(); session_start();\n"
        . "\$_SESSION = ['user_login'=>'fixture','user_id'=>9,'user_role'=>'admin','csrf_token'=>str_repeat('a',64)]; echo 'in';\n");

    $webPort = $port();
    $base = "http://127.0.0.1:{$webPort}/Hub/";
    $hub = 'https://example.test/Hub';
    $spoke = 'https://127.0.0.1:1';
    $set(['site_url' => $hub . '/', 'site_name' => 'HUB', 'site_mode' => 'photoblog', 'multisite_role' => 'hub', 'fediverse_enabled' => '1']);
    $add = $pdo->prepare("INSERT INTO snap_multisite_nodes (site_url,site_name,role,status,api_key_local,api_key_remote) VALUES (?,?,'spoke','active','k','k')");
    $add->execute([$spoke, 'SPOKE']);
    $pdo->exec("UPDATE snap_multisite_nodes SET software_version='0.7.1055', fediverse_enabled=1, fedboard_sso_enabled=1, maintenance_mode=0");
    $web = proc_open(array_merge([PHP_BINARY], $flags, ['-d', 'display_errors=0', '-d', 'memory_limit=512M',
        '-S', "127.0.0.1:{$webPort}", '-t', "$work/site"]), [['file', $null, 'r'], ['file', "$work/web.log", 'w'], ['file', "$work/web.log", 'a']], $p, "$work/site");
    for ($i = 0; $i < 80; $i++) { if ($s = @fsockopen('127.0.0.1', $webPort, $n, $e, 0.3)) { fclose($s); break; } usleep(150000); }

    $cookie = '';
    $get = static function (string $page, string $from = '') use ($base, &$cookie): string {
        $c = curl_init($base . $page);
        curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_TIMEOUT => 40,
            CURLOPT_COOKIE => $cookie, CURLOPT_REFERER => $from]);
        $raw = (string)curl_exec($c);
        if (preg_match_all('/^Set-Cookie:\s*([^;\r\n]+)/mi', $raw, $m)) $cookie = implode('; ', $m[1]);
        return $raw;
    };
    $get('fixture-sign-in.php');
    $signed_in = $cookie;
    $open = static function (string $query, string $from = '') use ($get, &$cookie, $signed_in): string {
        $cookie = $signed_in;
        $raw = $get('smack-multisite-sso.php?' . $query, $from);
        if (str_contains($raw, 'could not be reached')) return 'tried';
        if (str_contains($raw, 'did not begin on this fleet')) return 'refused';
        if (str_contains($raw, 'not an active member')) return 'not a member';
        return substr(trim(strip_tags($raw)), 0, 160);
    };
    $to = 'fedboard_site=' . rawurlencode($spoke);
    $token = str_repeat('a', 64);
    $expect = static function (string $what, string $want, string $saw) use ($check): void { $check($what, $saw === $want, $saw); };

    $page = $get('gateway.php');
    preg_match('/href="([^"]*smack-multisite-sso\.php[^"]*)"/', $page, $link);
    $href = html_entity_decode($link[1] ?? '');
    $check('the hub page offers the switch on its own address', str_starts_with($href, $hub . '/smack-multisite-sso.php?'), $href ?: substr(strip_tags($page), 0, 200));
    $expect('the link on the hub page works for a hub in a folder', 'tried', $open((string)parse_url($href, PHP_URL_QUERY), $hub . '/gateway.php'));

    $expect('no token and no referrer is refused', 'refused', $open($to));
    $expect('a wrong token is refused', 'refused', $open("$to&t=" . str_repeat('b', 64)));
    $expect('an empty token is refused', 'refused', $open("$to&t="));
    $expect('a token sent as a list is refused', 'refused', $open("$to&t[]=$token"));
    $expect('another site on the same domain is refused', 'refused', $open($to, 'https://example.test/other/page.php'));
    $expect('a site outside the fleet is refused', 'refused', $open($to, 'https://elsewhere.test/'));
    $expect('the token does not add a site to the fleet', 'not a member', $open('fedboard_site=' . rawurlencode('https://elsewhere.test') . "&t=$token"));

    $pdo->exec("INSERT INTO snap_multisite_nodes (site_url,site_name,role,status,api_key_local,api_key_remote) VALUES ('https://member.test','MEMBER','spoke','active','k2','k2')");
    $expect('a registered site at the top of its domain still works', 'tried', $open($to, 'https://member.test/'));
    $set(['site_url' => 'https://example.test/']);
    $expect('a hub at the top of its domain still works', 'tried', $open($to, 'https://example.test/gateway.php'));

    $pdo->exec("INSERT INTO snap_multisite_nodes (site_url,site_name,role,status,api_key_local,api_key_remote) VALUES ('https://other-hub.test','AAA','hub','active','k3','k3')");
    $cookie = $signed_in;
    $page = $get('gateway.php');
    $check("the token is never put in a link to another hub", !preg_match('/other-hub\\.test[^"]*[?&;]t=/', $page) && str_contains($page, 'https://other-hub.test/smack-multisite-sso.php'), 'token in a link to the other hub');
    $pdo->exec("DELETE FROM snap_multisite_nodes WHERE site_name='AAA'");

    $set(['multisite_role' => 'spoke']);
    $cookie = $signed_in;
    $pdo->exec("UPDATE snap_multisite_nodes SET role='hub' WHERE site_name='MEMBER'");
    $page = $get('gateway.php');
    preg_match('/href="([^"]*smack-multisite-sso\.php[^"]*)"/', $page, $link);
    $href = html_entity_decode($link[1] ?? '');
    $check("a spoke's link to the hub carries no token", str_starts_with($href, 'https://member.test/') && !preg_match('/[?&]t=/', $href), $href ?: 'no link');
} finally {
    foreach ([$web, $db] as $process) if (is_resource($process)) { proc_terminate($process); proc_close($process); }
    usleep(300000);
    $erase($work);
}

echo ($fails ? 'FAIL' : 'PASS') . ': FEDBOARD switching from a hub in a folder' . ($fails ? ' -- ' . count($fails) . ' failed' : '') . "\n";
exit($fails ? 1 : 0);

// ===== SNAPSMACK EOF =====
