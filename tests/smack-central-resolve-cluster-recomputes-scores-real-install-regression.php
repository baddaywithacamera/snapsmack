<?php
declare(strict_types=1);

// SNAPSMACK_EOF_HEADER
// Last non-empty line must be: // ===== SNAPSMACK EOF =====

/**
 * SS-2181. SMACK CENTRAL Enemy Admin's Resolve cluster recomputes the scores
 * of the fingerprints in the cluster and shows its message. Since 0.7.159 the
 * page loaded sc-enemy-scoring.php only after its POST actions, so the
 * ste_recompute_score() call ended the request in a fatal error: the cluster
 * was marked resolved and its reports released, but no score was recomputed
 * and the operator got an error page.
 *
 * Executed for real, on a fixture copied from SS-2168's action test
 * (held off dev until released; it is not on this branch)
 * (real MariaDB, php -S, a signed-in session). It sends the page's form token
 * when the page has one (SS-2168) and an empty one when it does not, so it
 * runs the same either way.
 *
 * Before/after: on dev 266f77a1e this fails (fatal error, no score row).
 *
 * Needs SNAPSMACK_MARIADB_BIN (the durable fixture is
 * C:\snapsmack\fixtures\mariadb-11.4.14-winx64\bin). It does NOT skip.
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
if (!function_exists('sodium_crypto_sign_seed_keypair') || !class_exists('ZipArchive')) {
    fwrite(STDERR, "FAIL: this test needs the sodium and zip extensions, as SMACK CENTRAL does.\n");
    exit(1);
}

echo "SS-2181: Enemy Admin Resolve cluster recomputes scores (real MariaDB, real php -S)\n\n";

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

$work      = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ss2181-' . bin2hex(random_bytes(4));
$dataDir   = $work . DIRECTORY_SEPARATOR . 'mariadb';
$scDir     = $work . DIRECTORY_SEPARATOR . 'sc';
$assetsDir = str_replace('\\', '/', $work) . '/sc-assets/';
$relDir    = str_replace('\\', '/', $work) . '/releases/';
$dbLog     = $work . DIRECTORY_SEPARATOR . 'mariadb.log';
$webLog    = $work . DIRECTORY_SEPARATOR . 'php-server.log';
@mkdir($work, 0777, true);
@mkdir($assetsDir . 'js', 0777, true);
@mkdir($relDir . 'skins', 0777, true);
$dbPort   = $freePort();
$webPort  = $freePort();
$password = bin2hex(random_bytes(16));
$nullIn   = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
$db = null; $web = null;
$sessionName = 'ss2181_fixture';
$sid         = bin2hex(random_bytes(16));
// A throwaway signing key for VAX, made here and never stored anywhere else.
$testKeyHex  = sodium_bin2hex(sodium_crypto_sign_secretkey(sodium_crypto_sign_seed_keypair(random_bytes(SODIUM_CRYPTO_SIGN_SEEDBYTES))));

try {
    // --- databases ----------------------------------------------------------------
    exec(escapeshellarg($binDir . DIRECTORY_SEPARATOR . $needed[0]) . ' --datadir=' . escapeshellarg($dataDir)
        . ' --port=' . $dbPort . ' --password=' . escapeshellarg($password) . ' --silent 2>&1', $out, $code);
    if ($code !== 0) throw new RuntimeException('install-db failed: ' . implode(' | ', array_slice($out, -3)));
    $pipes = [];
    $db = proc_open([$binDir . DIRECTORY_SEPARATOR . $needed[1], '--defaults-file=' . $dataDir . DIRECTORY_SEPARATOR . 'my.ini',
                     '--bind-address=127.0.0.1', '--port=' . $dbPort],
                    [0 => ['file', $nullIn, 'r'], 1 => ['file', $dbLog, 'w'], 2 => ['file', $dbLog, 'a']], $pipes);
    if (!is_resource($db)) throw new RuntimeException('mariadbd did not start');
    $dsn = "mysql:host=127.0.0.1;port={$dbPort};charset=utf8mb4";
    $root0 = null;
    for ($i = 0; $i < 100 && $root0 === null; $i++) {
        try { $root0 = new PDO($dsn, 'root', $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]); }
        catch (Throwable $e) { usleep(150000); }
    }
    if ($root0 === null) throw new RuntimeException('mariadbd never answered; see ' . $dbLog);
    $open = static function (string $name) use ($dsn, $password): PDO {
        return new PDO($dsn . ';dbname=' . $name, 'root', $password,
                       [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    };
    // The forum database gets the forum server's own schema, which is what the
    // live forum database is built from: SMACK CENTRAL's canonical forum file
    // has no ss_forum_attachments table, which sc-forum.php reads (SS-2182).
    foreach (['central' => '/smack-central/schemas/sc-smackcent-canonical.sql',
              'enemy'   => '/smack-central/schemas/sc-enemy-canonical.sql',
              'forum'   => '/projects/forum-server/forum-schema.sql'] as $name => $schema) {
        $root0->exec("CREATE DATABASE {$name} CHARACTER SET utf8mb4");
        $open($name)->exec((string)file_get_contents($root . $schema));
    }
    $central = $open('central');
    $central->exec((string)file_get_contents($root . '/smack-central/sc-schema.sql'));
    $enemy = $open('enemy');
    $forum = $open('forum');
    $one = static fn (PDO $pdo, string $sql, array $args = []) => (function () use ($pdo, $sql, $args) {
        $st = $pdo->prepare($sql);
        $st->execute($args);
        return $st->fetchColumn();
    })();

    // --- seed data each action acts on --------------------------------------------
    $central->exec("INSERT INTO sc_phone_home (uid, version) VALUES ('" . str_repeat('ab', 16) . "', '0.7.1'),
                                                                   ('" . str_repeat('cd', 16) . "', '0.7.1')");
    $enemy->exec("INSERT INTO ste_sites (id, site_url, api_key, weight_suspended, status) VALUES
                    (1, 'https://a.invalid', 'k1', 1, 'opted_out'), (2, 'https://b.invalid', 'k2', 0, 'active')");
    $enemy->exec("INSERT INTO ste_fingerprints (id, ban_type, ban_value, score, colour_level) VALUES
                    (1, 'ip', '192.0.2.1', 50, 'red'), (2, 'ip', '192.0.2.2', 10, 'green'), (3, 'ip', '192.0.2.3', 10, 'green')");
    $enemy->exec("INSERT INTO ste_score_cache (fingerprint_id, score, colour_level) VALUES (1, 50, 'red')");
    $enemy->exec("INSERT INTO ste_coordination_clusters (id, fingerprint_id, resolved) VALUES (1, 2, 0)");
    $enemy->exec("INSERT INTO ste_reports (site_id, fingerprint_id, is_quarantined, coordination_cluster_id) VALUES (2, 2, 1, 1)");
    // The forum schema ships starter boards; this test seeds its own.
    foreach (['ss_forum_replies', 'ss_forum_threads', 'ss_forum_categories', 'ss_forum_installs'] as $t) $forum->exec("DELETE FROM {$t}");
    $forum->exec("INSERT INTO ss_forum_installs (id, api_key, domain, display_name, is_banned, role) VALUES
                    (1, 'hubkey', 'snapsmack.ca', 'Hub', 0, 3), (2, 'k2', 'member.invalid', 'Member', 0, 0)");
    $forum->exec("INSERT INTO ss_forum_categories (id, slug, name, sort_order, is_active) VALUES
                    (1, 'general', 'General', 1, 1), (2, 'help', 'Help', 2, 1)");
    $forum->exec("INSERT INTO ss_forum_threads (id, category_id, install_id, title, body) VALUES (1, 1, 2, 'A thread', 'Body')");
    $forum->exec("INSERT INTO ss_forum_replies (id, thread_id, install_id, body) VALUES (1, 1, 2, 'A reply')");
    // Assets: one registered script with its file, one file on disk not yet registered.
    file_put_contents($assetsDir . 'js/kept.js', "/* kept */\n");
    file_put_contents($assetsDir . 'js/gone.js', "/* gone */\n");
    file_put_contents($assetsDir . 'js/found-on-disk.js', "/* found */\n");
    $ins = $central->prepare("INSERT INTO sc_assets (id, asset_type, family, filename, rel_path, file_path, download_url, file_size, sha256)
                              VALUES (?, 'script', '', ?, ?, ?, ?, ?, ?)");
    foreach ([1 => 'kept.js', 2 => 'gone.js'] as $id => $fn) {
        $p = $assetsDir . 'js/' . $fn;
        $ins->execute([$id, $fn, 'assets/js/' . $fn, $p, 'https://assets.invalid/sc-assets/js/' . $fn, filesize($p), hash_file('sha256', $p)]);
    }
    // Skins: a registry with two entries and three versioned zips of one of them.
    foreach (['keepme-1.0.0.zip', 'keepme-1.0.1.zip', 'dropme-2.0.0.zip', 'oldone-1.0.0.zip', 'oldone-1.2.0.zip'] as $z) {
        file_put_contents($relDir . 'skins/' . $z, 'zip');
    }
    file_put_contents($relDir . 'skins/registry.json', json_encode(['registry_version' => 1, 'generated' => '', 'skins' => [
        'keepme' => ['name' => 'Keep Me', 'download_url' => 'https://example.invalid/releases/skins/keepme-1.0.1.zip'],
        'dropme' => ['name' => 'Drop Me', 'download_url' => 'https://example.invalid/releases/skins/dropme-2.0.0.zip'],
    ]], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

    // --- SMACK CENTRAL ------------------------------------------------------------
    $copyTree($root . '/smack-central', $scDir);
    $copyTree($root . '/core', $work . DIRECTORY_SEPARATOR . 'core');
    $values = [
        'SC_DB_HOST' => "127.0.0.1;port={$dbPort}", 'SC_DB_NAME' => 'central', 'SC_DB_USER' => 'root', 'SC_DB_PASS' => $password,
        'STE_DB_HOST' => "127.0.0.1;port={$dbPort}", 'STE_DB_NAME' => 'enemy', 'STE_DB_USER' => 'root', 'STE_DB_PASS' => $password,
        'SC_SESSION_NAME' => $sessionName, 'SC_BASE_URL' => "http://127.0.0.1:{$webPort}/",
        'SC_ASSETS_DIR' => $assetsDir, 'SC_ASSETS_URL' => 'https://assets.invalid/sc-assets/',
        'RELEASES_DIR' => $relDir, 'RELEASES_URL' => 'https://example.invalid/releases/',
        'SMACK_RELEASE_PRIVKEY' => $testKeyHex,
    ];
    $config = preg_replace_callback("/define\\('([A-Z_]+)',\\s*'[^']*'\\);/", static function (array $m) use ($values): string {
        return array_key_exists($m[1], $values) ? "define('{$m[1]}', " . var_export($values[$m[1]], true) . ');' : $m[0];
    }, (string)file_get_contents($scDir . '/sc-config.sample.php'));
    $config = rtrim($config) . "\n" . implode("\n", [
        "if (!defined('SC_FORUM_DB_HOST')) define('SC_FORUM_DB_HOST', " . var_export("127.0.0.1;port={$dbPort}", true) . ');',
        "if (!defined('SC_FORUM_DB_NAME')) define('SC_FORUM_DB_NAME', 'forum');",
        "if (!defined('SC_FORUM_DB_USER')) define('SC_FORUM_DB_USER', 'root');",
        "if (!defined('SC_FORUM_DB_PASS')) define('SC_FORUM_DB_PASS', " . var_export($password, true) . ');',
    ]) . "\n";
    file_put_contents($scDir . '/sc-config.php', $config);
    @mkdir($scDir . '/.sc-sessions', 0700, true);
    file_put_contents($scDir . '/.sc-sessions/sess_' . $sid, 'sc_admin_id|i:1;sc_expires_at|i:' . (time() + 3600) . ';');

    $web = proc_open([PHP_BINARY, '-d', 'extension=pdo_mysql', '-d', 'display_errors=1',
                      '-d', 'disable_functions=curl_init,curl_exec,curl_multi_exec', '-d', 'allow_url_fopen=0',
                      '-S', '127.0.0.1:' . $webPort, '-t', $scDir],
                     [0 => ['file', $nullIn, 'r'], 1 => ['file', $webLog, 'w'], 2 => ['file', $webLog, 'a']], $pipes);
    if (!is_resource($web)) throw new RuntimeException('php -S did not start');
    $up = false;
    for ($i = 0; $i < 80 && !$up; $i++) {
        $p = @fsockopen('127.0.0.1', $webPort, $e1, $e2, 0.3);
        if ($p) { fclose($p); $up = true; } else { usleep(150000); }
    }
    if (!$up) throw new RuntimeException('php -S never answered; see ' . $webLog);

    // One HTTP request. $files, if given, makes it multipart: field => [filename, bytes].
    $http = static function (string $page, ?array $fields, array $files = []) use ($webPort, $sessionName, $sid): array {
        $headers = "Cookie: {$sessionName}={$sid}\r\n";
        $content = '';
        if ($fields !== null && $files === []) {
            $headers .= "Content-Type: application/x-www-form-urlencoded\r\n";
            $content = http_build_query($fields);
        } elseif ($fields !== null) {
            $b = 'ss2168' . bin2hex(random_bytes(8));
            $headers .= "Content-Type: multipart/form-data; boundary={$b}\r\n";
            foreach ($fields as $k => $v) {
                $content .= "--{$b}\r\nContent-Disposition: form-data; name=\"{$k}\"\r\n\r\n{$v}\r\n";
            }
            foreach ($files as $k => [$fn, $bytes]) {
                $content .= "--{$b}\r\nContent-Disposition: form-data; name=\"{$k}\"; filename=\"{$fn}\"\r\n"
                          . "Content-Type: application/octet-stream\r\n\r\n{$bytes}\r\n";
            }
            $content .= "--{$b}--\r\n";
        }
        $ctx = stream_context_create(['http' => [
            'method' => $fields === null ? 'GET' : 'POST', 'follow_location' => 0, 'timeout' => 60,
            'ignore_errors' => true, 'header' => $headers, 'content' => $content,
        ]]);
        $html = (string)@file_get_contents("http://127.0.0.1:{$webPort}/{$page}", false, $ctx);
        $head = $http_response_header ?? [];
        $status = (isset($head[0]) && preg_match('#\s(\d{3})\s#', $head[0] . ' ', $m)) ? (int)$m[1] : 0;
        return [$status, $html];
    };
    // The token PHP holds for this session and page, after the page has been opened.
    $token = static function (string $page) use ($http, $scDir, $sid): string {
        $http($page, null);
        $key = 'sc_' . str_replace('-', '_', substr($page, 3, -4)) . '_csrf';
        $raw = (string)@file_get_contents($scDir . '/.sc-sessions/sess_' . $sid);
        return preg_match('/' . preg_quote($key, '/') . '\|s:64:"([a-f0-9]{64})"/', $raw, $m) === 1 ? $m[1] : '';
    };
    // Post an action with the page's own token.
    $post = static function (string $page, array $fields, array $files = []) use ($http, $token): array {
        return $http($page, $fields + ['csrf' => $token($page)], $files);
    };
    $accepted = static fn (array $r): bool => $r[0] !== 403 && $r[0] !== 0 && !str_contains($r[1], 'page and try again.');

    // --- Resolve cluster ------------------------------------------------------------
    echo "  -- Enemy Admin / Resolve cluster\n";
    $check('control: before resolving, the cluster is open, its report quarantined, no score cached for its fingerprint',
        (int)$one($enemy, 'SELECT resolved FROM ste_coordination_clusters WHERE id = 1') === 0
        && (int)$one($enemy, 'SELECT is_quarantined FROM ste_reports WHERE coordination_cluster_id = 1') === 1
        && (int)$one($enemy, 'SELECT COUNT(*) FROM ste_score_cache WHERE fingerprint_id = 2') === 0);
    $r = $post('sc-enemy-admin.php', ['action' => 'resolve_cluster', 'cluster_id' => '1']);
    $check('the request is accepted and the page shows the resolve message', $accepted($r)
        && str_contains($r[1], 'Cluster resolved'), "status {$r[0]}; " . substr(strip_tags($r[1]), 0, 200));
    $check('the cluster is resolved and its report released', (int)$one($enemy, 'SELECT resolved FROM ste_coordination_clusters WHERE id = 1') === 1
        && (int)$one($enemy, 'SELECT is_quarantined FROM ste_reports WHERE coordination_cluster_id = 1') === 0);
    $check("the cluster's fingerprint has its score recomputed (a score-cache row is written)",
        (int)$one($enemy, 'SELECT COUNT(*) FROM ste_score_cache WHERE fingerprint_id = 2') === 1);

    $errors = is_file($webLog) ? (string)file_get_contents($webLog) : '';
    $check('the server log has no PHP fatal or parse error', !preg_match('/PHP (Fatal|Parse)/', $errors),
        substr((string)(preg_match('/PHP (Fatal|Parse)[^\n]*/', $errors, $fm) ? $fm[0] : ''), 0, 300));
} catch (Throwable $e) {
    $check('the fixture ran', false, $e->getMessage());
} finally {
    foreach ([$web, $db] as $proc) {
        if (is_resource($proc)) { @proc_terminate($proc); @proc_close($proc); }
    }
    usleep(300000);
    if (!$fails) $rmtree($work); else echo "\n  Kept for inspection: {$work}\n";
}

echo "\n" . ($fails ? 'FAIL' : 'PASS') . " ({$checks} checks" . ($fails ? ', ' . count($fails) . ' failed' : '') . ")\n";
exit($fails ? 1 : 0);
// ===== SNAPSMACK EOF =====
