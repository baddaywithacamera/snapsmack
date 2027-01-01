<?php
/**
 * SS-1511 gap 2. The dashboard's once-a-day update check must not wipe the
 * skin updates the scheduled check found.
 *
 * smack-admin.php refreshes the update cache when it is more than a day old.
 * It does that in "fast" mode, and updater_check_skin_registry($pdo, true)
 * does not read the skin registry at all in fast mode: it returns an empty
 * list. The dashboard then saved that empty list over the cached one, so the
 * "N SKIN UPDATES AVAILABLE" banner went to nothing on the first dashboard
 * visit of the day, and the Update page (which hydrates from the same cache
 * for six hours) showed no skin updates either, until cron ran again.
 *
 * This test builds a real site (real MariaDB, the real dashboard under
 * php -S, an owner signed in through a fixture session) and a local skin
 * registry that lists a newer FULL MONTY than the one installed. Then:
 *
 *   1. the real cron-version-check.php runs and fills the cache: one skin
 *      update;
 *   2. last_update_check is set two days back, so the dashboard's daily
 *      refresh fires on the next visit;
 *   3. the real dashboard is loaded.
 *
 * Afterwards the banner must still say "1 SKIN UPDATE AVAILABLE", the cache
 * must still list FULL MONTY, the refresh must have run (last_update_check is
 * today), and the dashboard must not have contacted the registry: the fast
 * check exists so the dashboard never waits on the network.
 *
 * The core release server is unreachable here (dead proxy, allow_url_fopen
 * off), so every core check reports an error. That is the same on both sides
 * of the repair and is not what this test is about.
 *
 * Measured on 4e6d1eb1b (25 Dec 2026) before the repair: the banner was gone,
 * the cache held no skin updates.
 *
 * FAILS without SNAPSMACK_MARIADB_BIN rather than skipping.
 *
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 */
declare(strict_types=1);

$root = dirname(__DIR__);
$needs = array_filter(['pdo_mysql', 'gd', 'curl', 'mbstring', 'dom', 'sodium', 'zip'], static fn(string $x): bool => !extension_loaded($x));
$flags = [];
foreach ($needs as $extension) array_push($flags, '-d', "extension={$extension}");
if ($needs && getenv('SNAPSMACK_DASHSKIN_REEXEC') !== '1') {
    putenv('SNAPSMACK_DASHSKIN_REEXEC=1');
    putenv('SNAPSMACK_DASHSKIN_FLAGS=' . implode(' ', $flags));
    passthru(escapeshellarg(PHP_BINARY) . ' ' . implode(' ', $flags) . ' ' . escapeshellarg(__FILE__), $code);
    exit($code);
}
if ($needs) { fwrite(STDERR, 'FAIL: PHP lacks ' . implode(', ', $needs) . "\n"); exit(1); }
$flags = array_values(array_filter(explode(' ', (string)getenv('SNAPSMACK_DASHSKIN_FLAGS'))));

$bin = (string)getenv('SNAPSMACK_MARIADB_BIN');
$exe = PHP_OS_FAMILY === 'Windows' ? '.exe' : '';
$tool = static fn(string $name): string => $bin . DIRECTORY_SEPARATOR . $name . $exe;
foreach (['mariadb-install-db', 'mariadbd', 'mariadb'] as $name) {
    if ($bin === '' || !is_file($tool($name))) {
        fwrite(STDERR, "FAIL: SNAPSMACK_MARIADB_BIN does not hold {$name}. This test does not skip.\n");
        exit(1);
    }
}

$fails = [];
$checks = 0;
$check = static function (string $what, bool $ok, string $saw = '') use (&$fails, &$checks): void {
    $checks++;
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
$copy = static function (string $from, string $to) use (&$copy): void {
    @mkdir($to, 0777, true);
    foreach (scandir($from) as $f) {
        if ($f === '.' || $f === '..') continue;
        is_dir("$from/$f") ? $copy("$from/$f", "$to/$f") : copy("$from/$f", "$to/$f");
    }
};
$waitFor = static function (int $port): bool {
    for ($i = 0; $i < 80; $i++) {
        if ($s = @fsockopen('127.0.0.1', $port, $n, $e, 0.3)) { fclose($s); return true; }
        usleep(150000);
    }
    return false;
};

$work = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'dashskin-' . bin2hex(random_bytes(4));
$site = "$work/site";
$feed = "$work/registry";
mkdir($feed, 0777, true);
$null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
$db = $web = $registry = null;
$slug = 'full-monty';

try {
    // ── the local registry: a FULL MONTY newer than the installed one ────────
    $installed = (string)(json_decode((string)file_get_contents("$root/skins/{$slug}/manifest.json"), true)['version'] ?? '');
    $parts = array_map('intval', explode('.', $installed));
    $parts[count($parts) - 1]++;
    $newer = implode('.', $parts);
    $registryPort = $port();
    file_put_contents("$feed/registry.json", json_encode(['skins' => [$slug => [
        'name' => 'FULL MONTY', 'version' => $newer, 'status' => 'stable',
        'download_url' => "http://127.0.0.1:{$registryPort}/{$slug}-{$newer}.zip",
        'signature' => str_repeat('0', 128), 'size' => 1000,
    ]]], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    $registry = proc_open([PHP_BINARY, '-S', "127.0.0.1:{$registryPort}", '-t', $feed],
        [['file', $null, 'r'], ['file', "$work/registry.log", 'w'], ['file', "$work/registry.log", 'a']], $p);
    if (!$waitFor($registryPort)) throw new RuntimeException('the local registry never answered');
    $registryHits = static fn(): int => substr_count((string)@file_get_contents("$work/registry.log"), '/registry.json');

    // ── a real MariaDB with the canonical schema ─────────────────────────────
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
    $pdo->exec('CREATE DATABASE dashskin CHARACTER SET utf8mb4');
    $load = proc_open([$tool('mariadb'), '-h127.0.0.1', "-P{$dbPort}", '-uroot', '--batch', 'dashskin'],
        [['file', "$root/database/schema/snapsmack_canonical.sql", 'r'], ['file', "$work/db.log", 'a'], ['file', "$work/db.log", 'a']],
        $p, null, ['MYSQL_PWD' => $secret] + getenv());
    if (proc_close($load) !== 0) throw new RuntimeException('the schema did not load');
    $pdo->exec('USE dashskin');
    $pdo->exec("INSERT INTO snap_users (id,username,password_hash,user_role) VALUES (9,'fixture','fixture','admin')");
    $set = static function (array $values) use ($pdo): void {
        $q = $pdo->prepare('INSERT INTO snap_settings (setting_key,setting_val) VALUES (?,?) ON DUPLICATE KEY UPDATE setting_val=VALUES(setting_val)');
        foreach ($values as $k => $v) $q->execute([$k, $v]);
    };
    $get = static fn(string $key): string => (string)$pdo->query('SELECT setting_val FROM snap_settings WHERE setting_key=' . $pdo->quote($key))->fetchColumn();

    // ── the site itself, a copy ──────────────────────────────────────────────
    foreach (['core', 'assets'] as $dir) $copy("$root/$dir", "$site/$dir");
    foreach (glob("$root/*.php") as $f) copy($f, "$site/" . basename($f));
    $copy("$root/skins/{$slug}", "$site/skins/{$slug}");
    $registryUrl = "http://127.0.0.1:{$registryPort}/registry.json";
    file_put_contents("$site/core/db.php", "<?php\nrequire_once __DIR__ . '/constants.php';\n"
        . "if (!defined('SKIN_REGISTRY_DEFAULT_URL')) define('SKIN_REGISTRY_DEFAULT_URL', '{$registryUrl}');\n"
        . "if (!defined('SKIN_REGISTRY_DEV_URL')) define('SKIN_REGISTRY_DEV_URL', '{$registryUrl}');\n"
        . "\$pdo = new PDO('mysql:host=127.0.0.1;port={$dbPort};dbname=dashskin;charset=utf8mb4','root','{$secret}',"
        . "[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]);\n");
    file_put_contents("$site/fixture-sign-in.php", "<?php\nrequire __DIR__ . '/core/session-store.php'; snap_use_private_session_store(); session_start();\n"
        . "\$_SESSION = ['user_login'=>'fixture','user_id'=>9,'user_role'=>'admin','csrf_token'=>str_repeat('a',64)]; echo 'in';\n");

    $webPort = $port();
    $base = "http://127.0.0.1:{$webPort}/";
    $set(['site_url' => $base, 'site_name' => 'DASHBOARD SKIN UPDATE FIXTURE', 'site_mode' => 'photoblog',
        'active_skin' => $slug, 'page_cache_enabled' => '0', 'update_track' => 'stable']);
    // Nothing leaves 127.0.0.1: a slip that reached for a real server fails.
    $deadProxy = 'http://127.0.0.1:9';
    $offline = ['http_proxy' => $deadProxy, 'https_proxy' => $deadProxy, 'HTTPS_PROXY' => $deadProxy,
        'no_proxy' => '127.0.0.1', 'NO_PROXY' => '127.0.0.1'] + getenv();
    $web = proc_open(array_merge([PHP_BINARY], $flags, ['-d', 'display_errors=0', '-d', 'memory_limit=512M', '-d', 'allow_url_fopen=0',
        '-S', "127.0.0.1:{$webPort}", '-t', $site]), [['file', $null, 'r'], ['file', "$work/web.log", 'w'], ['file', "$work/web.log", 'a']], $p, $site, $offline);
    if (!$waitFor($webPort)) throw new RuntimeException('the site never answered');

    $send = static function (string $path) use ($base, $work): string {
        $c = curl_init($base . $path);
        curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 120, CURLOPT_PROXY => '',
            CURLOPT_COOKIEJAR => "$work/cookies", CURLOPT_COOKIEFILE => "$work/cookies"]);
        $body = (string)curl_exec($c);
        $status = (int)curl_getinfo($c, CURLINFO_RESPONSE_CODE);
        unset($c); // writes the cookie jar
        return $status . ' ' . trim(preg_replace('/\s+/', ' ', strip_tags($body)));
    };
    if (!str_contains($send('fixture-sign-in.php'), 'in')) throw new RuntimeException('could not sign in');

    // ── 1. the scheduled check, the real cron script ─────────────────────────
    $cron = proc_open(array_merge([PHP_BINARY], $flags, ['-d', 'allow_url_fopen=0', "$site/cron-version-check.php"]),
        [['file', $null, 'r'], ['file', "$work/cron.log", 'w'], ['file', "$work/cron.log", 'a']], $p, $site, $offline);
    $cronCode = proc_close($cron);
    $cached = json_decode($get('update_check_result'), true);
    $cachedSlugs = array_column(is_array($cached) ? ($cached['updated_skins'] ?? []) : [], 'slug');
    $check("cron-version-check.php found the {$slug} update ({$installed} -> {$newer}) and cached it",
        $cachedSlugs === [$slug], "exit {$cronCode}; " . substr($get('update_check_result'), 0, 300) . ' ' . (string)@file_get_contents("$work/cron.log"));
    if ($cachedSlugs !== [$slug]) throw new RuntimeException('the scheduled check did not prepare the scenario');

    // ── 2. the cache is a day old: the dashboard's daily refresh is due ──────
    $set(['last_update_check' => date('Y-m-d H:i:s', time() - 2 * 86400)]);
    $hitsBefore = $registryHits();

    // ── 3. the owner opens the dashboard ─────────────────────────────────────
    $page = $send('smack-admin.php');
    $check('the dashboard answered 200', str_starts_with($page, '200 '), substr($page, 0, 200));
    $check('the daily refresh ran (last_update_check is now today)',
        strtotime($get('last_update_check')) > time() - 3600, $get('last_update_check'));
    $check('the dashboard did not contact the skin registry', $registryHits() === $hitsBefore,
        ($registryHits() - $hitsBefore) . ' registry requests during the dashboard visit');

    $after = json_decode($get('update_check_result'), true);
    $afterSlugs = array_column(is_array($after) ? ($after['updated_skins'] ?? []) : [], 'slug');
    $check("after the refresh the cache still lists the {$slug} update", $afterSlugs === [$slug],
        substr($get('update_check_result'), 0, 300));
    $check('after the refresh the cached skin count is still 1', (int)($after['skin_notifications'] ?? -1) === 1,
        (string)($after['skin_notifications'] ?? 'missing'));
    $check('the dashboard banner says 1 SKIN UPDATE AVAILABLE', str_contains($page, '1 SKIN UPDATE AVAILABLE'),
        preg_match('#.{0,80}VIEW UPDATES.{0,40}#', $page, $m) ? $m[0] : 'no update banner on the page');

    // A second visit within the day reads the cache and must agree.
    $again = $send('smack-admin.php');
    $check('a second visit still shows the banner', str_contains($again, '1 SKIN UPDATE AVAILABLE'),
        preg_match('#.{0,80}VIEW UPDATES.{0,40}#', $again, $m) ? $m[0] : 'no update banner on the page');
} catch (Throwable $e) {
    $fails[] = 'the test site could not be built: ' . $e->getMessage();
    echo 'FAIL ' . end($fails) . ' line ' . $e->getLine() . "\n";
} finally {
    foreach ([$web, $registry, $db] as $process) if (is_resource($process)) { proc_terminate($process); proc_close($process); }
    unset($pdo);
    if (getenv('SNAPSMACK_KEEP_DASHSKIN')) echo "kept {$work}\n"; else $erase($work);
}

if ($fails) { fwrite(STDERR, count($fails) . " of {$checks} failed\n"); exit(1); }
echo "dashboard-daily-check-keeps-skin-updates-regression: OK ({$checks} checks)\n";
// ===== SNAPSMACK EOF =====
