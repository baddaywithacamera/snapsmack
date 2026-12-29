<?php
declare(strict_types=1);

// SNAPSMACK_EOF_HEADER
// Last non-empty line must be: // ===== SNAPSMACK EOF =====

/**
 * SS-1054. Sean, 28 December 2026 (room 22288, PM 22522): "remove and block
 * it from communicating with hub unless rejoined with proper signing".
 *
 * The removal test (ss1054-disconnect-needs-acknowledgement-regression.php)
 * proves the hub deletes its row for the spoke whatever the spoke answers.
 * THIS test proves that deleting the row is the block, over real HTTP: the
 * REAL api.php and core/multisite-api.php run under php -S on a scratch SQLite
 * hub, and the REAL remove handler from smack-multisite.php runs against the
 * same database with the spoke unreachable, the unconfirmed case.
 *
 *   before removal: each of the spoke's three keys is accepted on a route it
 *     opens (api_key_remote on ping, api_key_local on updates/status,
 *     api_key_backup on backup/status);
 *   after removal:  every one of them is refused with 401, the removal is in
 *     the enrollment audit as hub_disconnect_unconfirmed, and a handshake with
 *     a made-up registration token is refused and adds no row.
 *
 * The before-removal acceptances are the control: without them, a 401 after
 * could mean the fixture never authenticated anything.
 */

$root = dirname(__DIR__);
echo "SS-1054: a spoke removed from the hub is refused by the hub (real HTTP)\n\n";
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

$work = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ss1054-http-' . bin2hex(random_bytes(4));
mkdir($work . '/core', 0777, true);
foreach (glob($root . '/core/*.php') ?: [] as $cf) {
    if (basename($cf) !== 'db.php') copy($cf, $work . '/core/' . basename($cf));
}
copy($root . '/api.php', $work . '/api.php');
$dbPath = str_replace('\\', '/', $work . '/hub.sqlite');
file_put_contents($work . '/core/db.php', "<?php\n\$pdo = new PDO('sqlite:{$dbPath}');\n"
    . "\$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);\n"
    . "@\$pdo->sqliteCreateFunction('NOW', static fn() => gmdate('Y-m-d H:i:s'));\n");

$db = new PDO("sqlite:{$dbPath}", null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
@$db->sqliteCreateFunction('NOW', static fn() => gmdate('Y-m-d H:i:s'));
$db->exec("CREATE TABLE snap_settings (setting_key TEXT PRIMARY KEY, setting_val TEXT)");
$db->exec("CREATE TABLE snap_multisite_nodes (id INTEGER PRIMARY KEY, role TEXT, site_url TEXT UNIQUE, site_name TEXT,
    api_key_local TEXT, api_key_remote TEXT, api_key_backup TEXT DEFAULT '', status TEXT, connected_at TEXT, last_seen_at TEXT)");
// The audit table in SQLite form, so the REAL snap_enrollment_audit() writes to it.
$db->exec("CREATE TABLE snap_enrollment_audit (id INTEGER PRIMARY KEY, event TEXT, reason TEXT, grant_digest TEXT,
    nonce TEXT, spoke_origin TEXT, hub_origin TEXT, admin_id INTEGER, stepup_at TEXT, remote_addr TEXT, created_at TEXT)");
$db->exec("INSERT INTO snap_settings (setting_key, setting_val) VALUES ('multisite_role', 'hub'), ('site_name', 'Hub')");

$deadPort = $pickPort();                    // nothing listens: the spoke is unreachable
$local  = bin2hex(random_bytes(20));
$remote = bin2hex(random_bytes(20));
$backup = bin2hex(random_bytes(20));
$db->prepare("INSERT INTO snap_multisite_nodes (id, role, site_url, site_name, api_key_local, api_key_remote, api_key_backup, status)
              VALUES (7, 'spoke', ?, 'Gone spoke', ?, ?, ?, 'active')")
   ->execute(["http://127.0.0.1:{$deadPort}", $local, $remote, $backup]);

$port = $pickPort();
$nullIn = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
$srv = proc_open([PHP_BINARY, '-d', 'extension=pdo_sqlite', '-d', 'extension=curl', '-S', "127.0.0.1:{$port}", '-t', $work],
    [0 => ['file', $nullIn, 'r'], 1 => ['file', "{$work}/hub.log", 'w'], 2 => ['file', "{$work}/hub.log", 'a']], $pp);
for ($t = 0; $t < 60; $t++) { $c = @fsockopen('127.0.0.1', $port, $e1, $e2, 0.3); if ($c) { fclose($c); break; } usleep(100000); }

$call = static function (string $route, string $key, string $method = 'GET', array $post = [], array $headers = []) use ($port): array {
    $ch = curl_init("http://127.0.0.1:{$port}/api.php?route=" . $route);
    $opts = [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10,
             CURLOPT_HTTPHEADER => array_merge($key !== '' ? ["Authorization: Bearer {$key}"] : [], $headers)];
    if ($method === 'POST') { $opts[CURLOPT_POST] = true; $opts[CURLOPT_POSTFIELDS] = http_build_query($post); }
    curl_setopt_array($ch, $opts);
    $body = (string)curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    return [$code, $body];
};
$routes = [
    'api_key_remote on ping'          => ['multisite/ping', $remote],
    'api_key_local on updates/status' => ['multisite/updates/status', $local],
    'api_key_backup on backup/status' => ['multisite/backup/status', $backup],
];

try {
    // 1. Control: before removal, every key opens its route.
    foreach ($routes as $label => [$route, $key]) {
        [$code, $body] = $call($route, $key);
        $check("before removal, the spoke's {$label} is accepted", $code === 200, "HTTP {$code} " . substr($body, 0, 160));
    }

    // 2. The REAL remove handler, the spoke unreachable (the unconfirmed case).
    $src = (string)file_get_contents($root . '/smack-multisite.php');
    $at = strpos($src, "if (isset(\$_POST['disconnect']))");
    $i = $at === false ? false : strpos($src, '{', $at);
    $depth = 0; $end = 0;
    for ($n = strlen($src); $i !== false && $i < $n; $i++) {
        if ($src[$i] === '{') $depth++;
        elseif ($src[$i] === '}' && --$depth === 0) { $end = $i; break; }
    }
    $handler = $at === false ? '' : substr($src, $at, $end - $at + 1);
    $check('control: the hub remove handler was found', str_contains($handler, 'multisite/disconnect'));
    $cwd = getcwd();
    chdir($work);
    $remove = static function (PDO $pdo, string $handler): array {
        $_POST = ['disconnect' => '7'];
        $msg = ''; $err = '';
        eval('?>' . "<?php\n" . $handler);
        return [$msg, $err];
    };
    [$msg, $err] = $remove($db, $handler);
    chdir($cwd);
    $rows = (int)$db->query("SELECT COUNT(*) FROM snap_multisite_nodes WHERE id = 7")->fetchColumn();
    $check('the unreachable spoke is removed from the hub', $rows === 0, "rows={$rows} err={$err}");
    $audit = $db->query("SELECT event, reason FROM snap_enrollment_audit")->fetchAll(PDO::FETCH_ASSOC);
    $check('the removal is in the enrollment audit as unconfirmed',
        $audit === [['event' => 'revoked', 'reason' => 'hub_disconnect_unconfirmed']], json_encode($audit));

    // 3. After removal, every key is refused.
    foreach ($routes as $label => [$route, $key]) {
        [$code, $body] = $call($route, $key);
        $check("after removal, the spoke's {$label} is refused with 401", $code === 401, "HTTP {$code} " . substr($body, 0, 160));
    }

    // 4. Rejoining needs a fresh grant: a made-up token is refused, and no row appears.
    $before = (int)$db->query("SELECT COUNT(*) FROM snap_multisite_nodes")->fetchColumn();
    [$code, $body] = $call('multisite/handshake', '', 'POST',
        ['site_url' => "http://127.0.0.1:{$deadPort}", 'site_name' => 'Gone spoke', 'token' => 'made-up-token-' . bin2hex(random_bytes(8))],
        ['X-Forwarded-Proto: https']);
    $after = (int)$db->query("SELECT COUNT(*) FROM snap_multisite_nodes")->fetchColumn();
    $check('a handshake with a made-up registration token is refused with 401, and adds no row',
        $code === 401 && str_contains($body, 'Invalid or expired registration token') && $after === $before,
        "HTTP {$code} rows {$before}->{$after} " . substr($body, 0, 160));

    // 5. The REAL audit function says whether its row landed (Muse 22537): the
    //    handler warns the owner off this answer. A table that exists and reads
    //    fine but refuses the INSERT must answer false, not just log it.
    $check('control: the real snap_enrollment_audit() was loaded by the handler', function_exists('snap_enrollment_audit'));
    $good = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $good->exec("CREATE TABLE snap_enrollment_audit (id INTEGER PRIMARY KEY, event TEXT, reason TEXT, grant_digest TEXT,
        nonce TEXT, spoke_origin TEXT, hub_origin TEXT, admin_id INTEGER, stepup_at TEXT, remote_addr TEXT, created_at TEXT)");
    $check('the real audit call answers true when its row is written',
        snap_enrollment_audit($good, 'revoked', ['reason' => 'hub_disconnect']) === true
        && (int)$good->query("SELECT COUNT(*) FROM snap_enrollment_audit")->fetchColumn() === 1);
    $bad = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $bad->exec("CREATE TABLE snap_enrollment_audit (id INTEGER PRIMARY KEY, event TEXT)");
    $readable = $bad->query("SELECT 1 FROM snap_enrollment_audit LIMIT 1") !== false;
    $check('the real audit call answers false when the table reads fine but the write is refused',
        $readable && snap_enrollment_audit($bad, 'revoked', ['reason' => 'hub_disconnect']) === false);
} catch (Throwable $e) {
    $check('the fixture ran', false, $e->getMessage());
} finally {
    if (is_resource($srv)) { proc_terminate($srv); proc_close($srv); }
    usleep(300000);
    $db = null;
    if (!$fails) {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($work, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $f) {
            $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
        }
        @rmdir($work);
    } else {
        echo "\n  Kept for inspection: {$work}\n";
    }
}

echo "\n" . ($fails ? 'FAIL' : 'PASS') . " ({$checks} checks" . ($fails ? ', ' . count($fails) . ' failed' : '') . ")\n";
exit($fails ? 1 : 0);
// ===== SNAPSMACK EOF =====
