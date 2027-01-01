<?php
declare(strict_types=1);

// SNAPSMACK_EOF_HEADER
// Last non-empty line must be: // ===== SNAPSMACK EOF =====

/**
 * SS-1055. Running a site's scheduled tasks (multisite/run-crons) needs the
 * hub's full management key for that site. Sean's yes, PM 22754.
 *
 * The REAL api.php and core/multisite-api.php run under php -S on a scratch
 * SQLite site that has two node rows, as a real install can:
 *   - role 'hub':   the key the hub (and CRONOMETER, from its profile's
 *                   extras.api_key_local) presents to this site;
 *   - role 'spoke': a key this site holds for a site it manages, which also
 *                   matches this site's api_key_local lookup.
 * Only the first may run the tasks. The hub's least-privilege backup key and
 * an unknown key are refused too. The hub key is accepted on a second route
 * as a control, so a refusal cannot mean the fixture authenticates nothing.
 */

$root = dirname(__DIR__);
echo "SS-1055: running scheduled tasks needs the hub's full key (real HTTP)\n\n";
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

$work = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ss1055-http-' . bin2hex(random_bytes(4));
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

    // The hub's full key runs the tasks.
    [$code, $body] = $call('multisite/run-crons', $hubKey);
    $check("the hub's full key may run the scheduled tasks", $code === 200 && str_contains($body, '"ok":true'),
        "HTTP {$code} " . substr($body, 0, 200));

    // Every other key is refused before anything runs.
    foreach (["a key held for another site (role spoke)" => [$spokeKey, 403],
              "the hub's backup-only key" => [$hubBackup, 403],
              "an unknown key" => [bin2hex(random_bytes(32)), 401],
              "no key" => ['', 401]] as $label => [$key, $want]) {
        foreach (['POST', 'GET'] as $method) {
            [$code, $body] = $call('multisite/run-crons', $key, $method);
            $check("{$label} may not run them ({$method}: {$want})", $code === $want && !str_contains($body, '"ok":true'),
                "HTTP {$code} " . substr($body, 0, 200));
        }
    }
    [$code, $body] = $call('multisite/run-crons', $spokeKey);
    $check("the refusal says what is needed", str_contains($body, "hub's full management key"), substr($body, 0, 200));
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
