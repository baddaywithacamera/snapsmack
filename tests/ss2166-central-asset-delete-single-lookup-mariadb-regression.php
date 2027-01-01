<?php
declare(strict_types=1);

// SNAPSMACK_EOF_HEADER
// Last non-empty line must be: // ===== SNAPSMACK EOF =====

/**
 * SS-2166 (SECAUDIT 065 A3). SMACK CENTRAL's Asset Repository deletes an
 * asset with one prepared lookup. The handler used to run a second, redundant
 * lookup whose result was thrown away; it is removed. What the delete does is
 * unchanged.
 *
 * Executed for real: smack-central/ copied to a scratch web root and served
 * by `php -S`, its database on real MariaDB (the engine SMACK CENTRAL runs
 * on), a signed-in session, and the page's own form action posted over HTTP.
 * The page creates its own sc_assets table on first load, as on a live
 * install. Checked:
 *   - deleting one asset removes its row and its file, rewrites
 *     asset-manifest.json without it, and leaves the other asset alone;
 *   - an id with no row changes nothing;
 *   - MariaDB's own general query log shows the delete request looking the
 *     asset up exactly once (the pre-fix file, run as the control below,
 *     logs three).
 *
 * Before/after: set SNAPSMACK_SS2166_CONTROL_FILE to a copy of the pre-fix
 * sc-assets.php (git show 4e6d1eb1b:smack-central/sc-assets.php). Every
 * behaviour check passes the same; only the lookup count and the secondary
 * source check fail there.
 *
 * Needs SNAPSMACK_MARIADB_BIN (the durable fixture is
 * C:\snapsmack\fixtures\mariadb-11.4.14-winx64\bin). It does NOT skip: on a
 * machine without that fixture it FAILS.
 */

$root = dirname(__DIR__);

if (!in_array('mysql', PDO::getAvailableDrivers(), true)) {
    if (getenv('SNAPSMACK_PDO_MYSQL_REEXEC') === '1') {
        fwrite(STDERR, "FAIL: pdo_mysql is not available even with -d extension=pdo_mysql.\n");
        exit(1);
    }
    putenv('SNAPSMACK_PDO_MYSQL_REEXEC=1');
    $code = 0;
    passthru(escapeshellarg(PHP_BINARY) . ' -d extension=pdo_mysql ' . escapeshellarg(__FILE__), $code);
    exit($code);
}

$binDir = (string)getenv('SNAPSMACK_MARIADB_BIN');
$needed = PHP_OS_FAMILY === 'Windows' ? ['mariadb-install-db.exe', 'mariadbd.exe'] : ['mariadb-install-db', 'mariadbd'];
if ($binDir === '' || !is_dir($binDir)) {
    fwrite(STDERR, "FAIL: SNAPSMACK_MARIADB_BIN is not set to a MariaDB bin directory. This test does not skip.\n");
    exit(1);
}
foreach ($needed as $exe) {
    if (!is_file($binDir . DIRECTORY_SEPARATOR . $exe)) {
        fwrite(STDERR, "FAIL: {$exe} is not in SNAPSMACK_MARIADB_BIN ({$binDir}).\n");
        exit(1);
    }
}

$controlFile = (string)getenv('SNAPSMACK_SS2166_CONTROL_FILE');
if ($controlFile !== '' && !is_file($controlFile)) {
    fwrite(STDERR, "FAIL: SNAPSMACK_SS2166_CONTROL_FILE does not name a file.\n");
    exit(1);
}

echo "SS-2166: SMACK CENTRAL asset delete, one lookup (real MariaDB, real php -S)\n";
if ($controlFile !== '') echo "  CONTROL RUN: sc-assets.php from {$controlFile}\n";
echo "\n";

$fails  = [];
$checks = 0;
$check  = static function (string $what, bool $ok, string $saw = '') use (&$fails, &$checks): void {
    $checks++;
    echo ($ok ? '  PASS  ' : '  FAIL  ') . $what . ($ok || $saw === '' ? '' : "\n          saw: {$saw}") . "\n";
    if (!$ok) $fails[] = $what;
};
$freePort = static function (): int {
    $sock = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
    if ($sock === false) { fwrite(STDERR, "FAIL: no local port ({$errstr})\n"); exit(1); }
    $name = (string)stream_socket_get_name($sock, false);
    fclose($sock);
    return (int)substr($name, strrpos($name, ':') + 1);
};
$rmtree = static function (string $path) use (&$rmtree): void {
    if (!is_dir($path)) { @unlink($path); return; }
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
                                           RecursiveIteratorIterator::CHILD_FIRST) as $item) {
        $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
    }
    @rmdir($path);
};
$copyTree = static function (string $from, string $to) use (&$copyTree): int {
    $n = 0;
    @mkdir($to, 0777, true);
    foreach (new FilesystemIterator($from, FilesystemIterator::SKIP_DOTS) as $item) {
        $dest = $to . DIRECTORY_SEPARATOR . $item->getFilename();
        if ($item->isDir()) { $n += $copyTree($item->getPathname(), $dest); }
        elseif (copy($item->getPathname(), $dest)) { $n++; }
    }
    return $n;
};

$work      = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ss2166-' . bin2hex(random_bytes(4));
$dataDir   = $work . DIRECTORY_SEPARATOR . 'mariadb';
$scDir     = $work . DIRECTORY_SEPARATOR . 'sc';
$assetsDir = str_replace('\\', '/', $work) . '/sc-assets/';
$relDir    = str_replace('\\', '/', $work) . '/releases/';
$dbLog     = $work . DIRECTORY_SEPARATOR . 'mariadb.log';
$webLog    = $work . DIRECTORY_SEPARATOR . 'php-server.log';
@mkdir($work, 0777, true);
@mkdir($assetsDir . 'js', 0777, true);
@mkdir($relDir, 0777, true);
$dbPort   = $freePort();
$webPort  = $freePort();
$password = bin2hex(random_bytes(16));
$nullIn   = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
$db = null; $web = null;
$sessionName = 'ss2166_fixture';
$sessionId   = bin2hex(random_bytes(16));

try {
    // --- database ---------------------------------------------------------------
    exec(escapeshellarg($binDir . DIRECTORY_SEPARATOR . $needed[0]) . ' --datadir=' . escapeshellarg($dataDir)
        . ' --port=' . $dbPort . ' --password=' . escapeshellarg($password) . ' --silent 2>&1', $out, $code);
    if ($code !== 0) throw new RuntimeException('install-db failed: ' . implode(' | ', array_slice($out, -3)));
    $pipes = [];
    $db = proc_open([$binDir . DIRECTORY_SEPARATOR . $needed[1], '--defaults-file=' . $dataDir . DIRECTORY_SEPARATOR . 'my.ini',
                     '--bind-address=127.0.0.1', '--port=' . $dbPort],
                    [0 => ['file', $nullIn, 'r'], 1 => ['file', $dbLog, 'w'], 2 => ['file', $dbLog, 'a']], $pipes);
    if (!is_resource($db)) throw new RuntimeException('mariadbd did not start');
    $dsn = "mysql:host=127.0.0.1;port={$dbPort};charset=utf8mb4";
    $pdo = null;
    for ($i = 0; $i < 100 && $pdo === null; $i++) {
        try { $pdo = new PDO($dsn, 'root', $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]); }
        catch (Throwable $e) { usleep(150000); }
    }
    if ($pdo === null) throw new RuntimeException('mariadbd never answered; see ' . $dbLog);
    $pdo->exec('CREATE DATABASE central CHARACTER SET utf8mb4');
    $pdo = new PDO($dsn . ';dbname=central', 'root', $password,
                   [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    // SMACK CENTRAL's own schema, as a real install has it. sc-auth.php reads
    // sc_admin_totp on every signed-in page since SS-1743, so a Central built
    // without its schema cannot serve a page at all.
    $pdo->exec((string)file_get_contents($root . '/smack-central/sc-schema.sql'));

    // --- SMACK CENTRAL ------------------------------------------------------------
    $copied = $copyTree($root . '/smack-central', $scDir);
    if ($controlFile !== '') copy($controlFile, $scDir . '/sc-assets.php');
    // sc-config.php is the sample with this fixture's values in place.
    $values = [
        'SC_DB_HOST' => "127.0.0.1;port={$dbPort}", 'SC_DB_NAME' => 'central', 'SC_DB_USER' => 'root',
        'SC_DB_PASS' => $password, 'SC_SESSION_NAME' => $sessionName,
        'SC_BASE_URL' => "http://127.0.0.1:{$webPort}/", 'SC_ASSETS_DIR' => $assetsDir,
        'SC_ASSETS_URL' => 'https://assets.invalid/sc-assets/', 'RELEASES_DIR' => $relDir,
    ];
    $config = preg_replace_callback("/define\\('([A-Z_]+)',\\s*'[^']*'\\);/", static function (array $m) use ($values): string {
        return array_key_exists($m[1], $values) ? "define('{$m[1]}', " . var_export($values[$m[1]], true) . ');' : $m[0];
    }, (string)file_get_contents($scDir . '/sc-config.sample.php'));
    file_put_contents($scDir . '/sc-config.php', $config);
    // A signed-in session, in the directory and format sc-auth.php reads.
    @mkdir($scDir . '/.sc-sessions', 0700, true);
    file_put_contents($scDir . '/.sc-sessions/sess_' . $sessionId, 'sc_admin_id|i:1;sc_expires_at|i:' . (time() + 3600) . ';');
    $check('control: SMACK CENTRAL was copied to a scratch web root with its config', $copied > 20
        && str_contains($config, var_export($assetsDir, true)), (string)$copied . ' files');

    $web = proc_open([PHP_BINARY, '-d', 'extension=pdo_mysql', '-d', 'display_errors=1',
                      '-S', '127.0.0.1:' . $webPort, '-t', $scDir],
                     [0 => ['file', $nullIn, 'r'], 1 => ['file', $webLog, 'w'], 2 => ['file', $webLog, 'a']], $pipes);
    if (!is_resource($web)) throw new RuntimeException('php -S did not start');
    $up = false;
    for ($i = 0; $i < 80 && !$up; $i++) {
        $p = @fsockopen('127.0.0.1', $webPort, $e1, $e2, 0.3);
        if ($p) { fclose($p); $up = true; } else { usleep(150000); }
    }
    if (!$up) throw new RuntimeException('php -S never answered; see ' . $webLog);

    $request = static function (?array $post) use ($webPort, $sessionName, $sessionId): array {
        $ctx = stream_context_create(['http' => [
            'method' => $post === null ? 'GET' : 'POST', 'follow_location' => 0, 'timeout' => 30, 'ignore_errors' => true,
            'header' => "Cookie: {$sessionName}={$sessionId}\r\n"
                      . ($post === null ? '' : "Content-Type: application/x-www-form-urlencoded\r\n"),
            'content' => $post === null ? '' : http_build_query($post),
        ]]);
        $body = (string)@file_get_contents("http://127.0.0.1:{$webPort}/sc-assets.php", false, $ctx);
        $head = $http_response_header ?? [];
        $status = (isset($head[0]) && preg_match('#\s(\d{3})\s#', $head[0] . ' ', $m)) ? (int)$m[1] : 0;
        return [$status, $body];
    };

    // First load: the page signs in from the session and creates sc_assets itself.
    [$status, $body] = $request(null);
    $hasTable = (int)$pdo->query("SELECT COUNT(*) FROM information_schema.TABLES
                                   WHERE TABLE_SCHEMA = 'central' AND TABLE_NAME = 'sc_assets'")->fetchColumn();
    $check('control: the signed-in page loads (200) and creates its sc_assets table', $status === 200 && $hasTable === 1,
        "status {$status}; " . substr(strip_tags($body), 0, 200));
    // The page's forms carry its request token; the posts below send it, as a browser would.
    $token = preg_match('/name="csrf" value="([0-9a-f]{64})"/', $body, $tm) === 1 ? $tm[1] : '';
    $check('control: the page renders its request token in its forms', $token !== '' && substr_count($body, 'name="csrf" value="' . $token . '"') >= 4,
        (string)substr_count($body, 'name="csrf"') . ' token fields');

    // Two assets, stored as the upload handler stores them, each with its file.
    $ins = $pdo->prepare("INSERT INTO sc_assets (id, asset_type, family, filename, rel_path, file_path, download_url, file_size, sha256)
                          VALUES (?, 'font', 'Type', ?, ?, ?, ?, ?, ?)");
    mkdir($assetsDir . 'fonts/Type', 0777, true);
    foreach ([1 => 'keep-me.ttf', 2 => 'delete-me.ttf'] as $id => $fn) {
        $path = $assetsDir . 'fonts/Type/' . $fn;
        file_put_contents($path, "/* {$fn} */\n");
        $ins->execute([$id, $fn, 'assets/fonts/Type/' . $fn, $path, 'https://assets.invalid/sc-assets/fonts/Type/' . $fn,
                       filesize($path), hash_file('sha256', $path)]);
    }
    $rows = static fn (): array => $pdo->query('SELECT id, filename FROM sc_assets ORDER BY id')->fetchAll(PDO::FETCH_KEY_PAIR);

    // Regenerate and rescan without the token are refused too: an unregistered
    // file on disk stays unregistered, and the manifest is not reported rewritten.
    file_put_contents($assetsDir . 'js/stray.js', "/* stray */\n");
    [$status, $body] = $request(['action' => 'rescan_disk']);
    $check('token: a rescan with no token is refused and registers nothing',
        str_contains($body, 'Reload the Asset Repository page and try again.') && !isset($rows()[3]) && count($rows()) === 2,
        json_encode($rows()));
    [$status, $body] = $request(['action' => 'regen_manifest']);
    $check('token: a manifest regenerate with no token is refused',
        str_contains($body, 'Reload the Asset Repository page and try again.') && !str_contains($body, 'regenerated'));
    @unlink($assetsDir . 'js/stray.js');

    // A delete that does not carry the page's token, or carries a wrong one, changes nothing.
    foreach (['no token' => null, 'a wrong token' => str_repeat('e', 64)] as $label => $sent) {
        $form = ['action' => 'delete_asset', 'asset_id' => '2'] + ($sent === null ? [] : ['csrf' => $sent]);
        [$status, $body] = $request($form);
        clearstatcache();
        $check("token: a delete with {$label} is refused and removes nothing",
            $status === 200 && str_contains($body, 'Reload the Asset Repository page and try again.')
            && !str_contains($body, 'Deleted:') && $rows() === [1 => 'keep-me.ttf', 2 => 'delete-me.ttf']
            && is_file($assetsDir . 'fonts/Type/delete-me.ttf'),
            "status {$status}; " . json_encode($rows()));
    }

    // Count the delete request's lookups in MariaDB's own query log.
    $pdo->exec("SET GLOBAL log_output = 'TABLE'");
    $pdo->exec('TRUNCATE TABLE mysql.general_log');
    $pdo->exec('SET GLOBAL general_log = ON');
    [$status, $body] = $request(['action' => 'delete_asset', 'asset_id' => '2', 'csrf' => $token]);
    $pdo->exec('SET GLOBAL general_log = OFF');
    $lookups = $pdo->query("SELECT command_type, CONVERT(argument USING utf8mb4) AS sql_text FROM mysql.general_log
                            WHERE command_type IN ('Query', 'Execute')
                              AND CONVERT(argument USING utf8mb4) LIKE 'SELECT * FROM sc_assets WHERE id%'")
                   ->fetchAll(PDO::FETCH_ASSOC);

    $check('delete: the page answers 200 and reports the deleted file', $status === 200 && str_contains($body, 'Deleted: delete-me.ttf'),
        "status {$status}; " . substr(strip_tags($body), 0, 200));
    $check('delete: the row is gone and the other asset row is still there', $rows() === [1 => 'keep-me.ttf'], json_encode($rows()));
    clearstatcache();   // the server is another process; the token checks above looked at these files
    $check('delete: the file is gone from disk and the other file is still there',
        !is_file($assetsDir . 'fonts/Type/delete-me.ttf') && is_file($assetsDir . 'fonts/Type/keep-me.ttf'));
    $manifest = json_decode((string)@file_get_contents($relDir . 'asset-manifest.json'), true);
    $check('delete: asset-manifest.json is rewritten with only the remaining asset',
        is_array($manifest) && array_keys($manifest['assets'] ?? []) === ['assets/fonts/Type/keep-me.ttf'], json_encode($manifest));
    $check('delete: the request looked the asset up once',
        count($lookups) === 1, json_encode($lookups));

    // An id with no row: nothing changes, nothing is reported deleted.
    $before = (string)@file_get_contents($relDir . 'asset-manifest.json');
    [$status, $body] = $request(['action' => 'delete_asset', 'asset_id' => '999', 'csrf' => $token]);
    $check('missing id: 200, nothing reported deleted, rows, file and manifest unchanged',
        $status === 200 && !str_contains($body, 'Deleted:') && $rows() === [1 => 'keep-me.ttf']
        && is_file($assetsDir . 'fonts/Type/keep-me.ttf') && (string)@file_get_contents($relDir . 'asset-manifest.json') === $before,
        "status {$status}; " . json_encode($rows()));

    // SS-2223: what sites are told they can fetch is the fonts that are really here.
    file_put_contents($assetsDir . 'js/old-engine.js', "/* old */\n");
    $pdo->exec("INSERT INTO sc_assets (asset_type, family, filename, rel_path, file_path, download_url, file_size, sha256) VALUES
        ('script', '', 'old-engine.js', 'assets/js/old-engine.js', " . $pdo->quote($assetsDir . 'js/old-engine.js') . ", 'https://assets.invalid/x', 10, 'x'),
        ('font', 'Type', 'lost.ttf', 'assets/fonts/Type/lost.ttf', " . $pdo->quote($assetsDir . 'fonts/Type/lost.ttf') . ", 'https://assets.invalid/y', 10, 'y')");
    [$status, $body] = $request(['action' => 'regen_manifest', 'csrf' => $token]);
    $listed = json_decode((string)@file_get_contents($relDir . 'asset-manifest.json'), true)['assets'] ?? null;
    $check('SS-2223: the list names the font that is here, not a script and not a font whose file is gone',
        str_contains($body, 'regenerated') && is_array($listed) && array_keys($listed) === ['assets/fonts/Type/keep-me.ttf'], json_encode($listed));

    $errors = is_file($webLog) ? (string)file_get_contents($webLog) : '';
    $check('the server log has no PHP fatal error or warning', !preg_match('/PHP (Fatal|Warning|Parse)/', $errors),
        substr($errors, 0, 400));
} catch (Throwable $e) {
    $check('the fixture ran', false, $e->getMessage());
} finally {
    foreach ([$web, $db] as $proc) {
        if (is_resource($proc)) { @proc_terminate($proc); @proc_close($proc); }
    }
    usleep(300000);
    if (!$fails) $rmtree($work); else echo "\n  Kept for inspection: {$work}\n";
}

// Secondary, source only: the delete handler holds one lookup. The executed
// checks above are the evidence; this only catches the line coming back. It
// reads the file that was served, so a control run checks the pre-fix file.
$src = (string)file_get_contents($controlFile !== '' ? $controlFile : $root . '/smack-central/sc-assets.php');
$handler = preg_match("/if \\(\\\$action === 'delete_asset'.*?\\n}\\n/s", $src, $m) === 1 ? $m[0] : '';
$check('secondary (source): the delete handler has one SELECT and no plain query() call',
    $handler !== '' && substr_count($handler, 'SELECT * FROM sc_assets WHERE id') === 1 && !str_contains($handler, '->query('));

echo "\n" . ($fails ? 'FAIL' : 'PASS') . " ({$checks} checks" . ($fails ? ', ' . count($fails) . ' failed' : '') . ")\n";
exit($fails ? 1 : 0);
// ===== SNAPSMACK EOF =====
