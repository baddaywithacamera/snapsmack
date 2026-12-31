<?php
declare(strict_types=1);

// SNAPSMACK_EOF_HEADER
// Last non-empty line must be: // ===== SNAPSMACK EOF =====

/**
 * SS-1055, the four hub->spoke routes gated on 31 December 2026:
 * posts/recent, stats/daily, blogroll/list (reads) and fediverse/relay-admit
 * (a write). Each one's only caller is the hub, with the key it holds for the
 * site, so on the site that key matches the role 'hub' row.
 *
 * The REAL api.php and core/multisite-api.php run under php -S on a scratch
 * SQLite site with a 'hub' row and a 'spoke' row (a key this site holds for a
 * site it manages, which also passes the generic api_key_local lookup -- the
 * fault the ticket names). The spoke-role key must be refused with 403 and the
 * route's own message; the hub's key must get past the role check. Whatever
 * the route then says for lack of real tables, it must not be the refusal.
 * Controls show both keys authenticate on an ungated route, so a refusal
 * cannot mean the fixture authenticates nothing.
 */

$root = dirname(__DIR__);
echo "SS-1055: four hub->spoke routes refuse a spoke-role key (real HTTP)\n\n";
$fails = [];
$checks = 0;
$check = static function (string $what, bool $ok, string $saw = '') use (&$fails, &$checks): void {
    $checks++;
    echo ($ok ? '  PASS  ' : '  FAIL  ') . $what . ($ok || $saw === '' ? '' : "\n          saw: {$saw}") . "\n";
    if (!$ok) $fails[] = $what;
};
if (!function_exists('curl_init') || !in_array('sqlite', PDO::getAvailableDrivers(), true)) {
    fwrite(STDERR, "FAIL: needs PHP's curl and pdo_sqlite. This test does not skip.\n");
    exit(1);
}

$pickPort = static function (): int {
    $s = stream_socket_server('tcp://127.0.0.1:0');
    $name = (string)stream_socket_get_name($s, false);
    fclose($s);
    return (int)substr($name, strrpos($name, ':') + 1);
};

$work = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ss1055-four-' . bin2hex(random_bytes(4));
mkdir($work . '/core', 0777, true);
foreach (glob($root . '/core/*.php') ?: [] as $cf) {
    if (basename($cf) !== 'db.php') copy($cf, $work . '/core/' . basename($cf));
}
copy($root . '/api.php', $work . '/api.php');
$dbPath = str_replace('\\', '/', $work . '/site.sqlite');
file_put_contents($work . '/core/db.php', "<?php\n\$pdo = new PDO('sqlite:{$dbPath}');\n"
    . "\$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);\n"
    . "@\$pdo->sqliteCreateFunction('NOW', static fn() => gmdate('Y-m-d H:i:s'));\n");

$db = new PDO("sqlite:{$dbPath}", null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$db->exec("CREATE TABLE snap_settings (setting_key TEXT PRIMARY KEY, setting_val TEXT)");
$db->exec("CREATE TABLE snap_multisite_nodes (id INTEGER PRIMARY KEY, role TEXT, site_url TEXT UNIQUE, site_name TEXT,
    api_key_local TEXT, api_key_remote TEXT, api_key_backup TEXT DEFAULT '', status TEXT, connected_at TEXT, last_seen_at TEXT)");
$db->exec("INSERT INTO snap_settings (setting_key, setting_val) VALUES ('multisite_role', 'spoke'), ('site_name', 'Spoke')");

$hubKey    = bin2hex(random_bytes(32));
$hubBackup = bin2hex(random_bytes(32));
$spokeKey  = bin2hex(random_bytes(32));
$ins = $db->prepare("INSERT INTO snap_multisite_nodes (id, role, site_url, site_name, api_key_local, api_key_remote, api_key_backup, status)
                     VALUES (?, ?, ?, ?, ?, ?, ?, 'active')");
$ins->execute([1, 'hub', 'https://hub.invalid', 'Hub', $hubKey, bin2hex(random_bytes(32)), $hubBackup]);
$ins->execute([2, 'spoke', 'https://other.invalid', 'Other', $spokeKey, bin2hex(random_bytes(32)), '']);
$db = null;

$port = $pickPort();
$nullIn = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
$srv = proc_open([PHP_BINARY, '-d', 'extension=pdo_sqlite', '-d', 'extension=curl', '-S', "127.0.0.1:{$port}", '-t', $work],
    [0 => ['file', $nullIn, 'r'], 1 => ['file', "{$work}/site.log", 'w'], 2 => ['file', "{$work}/site.log", 'a']], $pp);
for ($t = 0; $t < 60; $t++) { $c = @fsockopen('127.0.0.1', $port, $e1, $e2, 0.3); if ($c) { fclose($c); break; } usleep(100000); }

$call = static function (string $route, string $key, string $method = 'POST') use ($port): array {
    $ch = curl_init("http://127.0.0.1:{$port}/api.php?route=" . $route);
    $opts = [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20,
             CURLOPT_HTTPHEADER => $key !== '' ? ["Authorization: Bearer {$key}"] : []];
    if ($method === 'POST') { $opts[CURLOPT_POST] = true; $opts[CURLOPT_POSTFIELDS] = ''; }
    curl_setopt_array($ch, $opts);
    $body = (string)curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    return [$code, $body];
};

try {
    // Control: the hub's key authenticates on another route.
    [$code, $body] = $call('multisite/updates/status', $hubKey, 'GET');
    $check("control: the hub's key is accepted on updates/status", $code === 200, "HTTP {$code} " . substr($body, 0, 160));
    [$code, $body] = $call('multisite/updates/status', $spokeKey, 'GET');
    $check("control: the other site's key authenticates too (it matches this site's lookup)", $code === 200, "HTTP {$code} " . substr($body, 0, 160));

    $routes = [
        'multisite/posts/recent'          => ['GET',  'Only a hub may read recent posts on this node'],
        'multisite/stats/daily'           => ['GET',  'Only a hub may read statistics on this node'],
        'multisite/blogroll/list'         => ['GET',  'Only a hub may read the blogroll on this node'],
        'multisite/fediverse/relay-admit' => ['POST', 'Only a hub may admit a site to this relay'],
    ];
    foreach ($routes as $route => [$method, $refusal]) {
        [$code, $body] = $call($route, $spokeKey, $method);
        $check("{$route}: a key held for another site (role spoke) is refused with 403",
            $code === 403 && str_contains($body, $refusal), "HTTP {$code} " . substr($body, 0, 200));
        [$code, $body] = $call($route, $hubKey, $method);
        $check("{$route}: the hub's key gets past the role check",
            $code !== 401 && $code !== 403 && !str_contains($body, $refusal), "HTTP {$code} " . substr($body, 0, 200));
        [$code, $body] = $call($route, bin2hex(random_bytes(32)), $method);
        $check("{$route}: an unknown key is still refused at the gate (401)", $code === 401, "HTTP {$code} " . substr($body, 0, 200));
    }
} finally {
    if (is_resource($srv)) { proc_terminate($srv); proc_close($srv); }
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($work, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($it as $f) { $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname()); }
    @rmdir($work);
}

echo "\n" . ($fails === [] ? "ALL PASS ({$checks} checks)\n" : count($fails) . " FAILED of {$checks}\n");
exit($fails === [] ? 0 : 1);

// ===== SNAPSMACK EOF =====
