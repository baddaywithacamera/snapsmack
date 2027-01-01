<?php
declare(strict_types=1);
/**
 * The forum's register call, over real HTTP and a real MariaDB: a new address
 * gets a key, and a registered one is answered only to the site holding its key.
 * Needs SNAPSMACK_MARIADB_BIN; it does not skip.
 *
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 */
if (!extension_loaded('pdo_mysql')) {
    if (getenv('FORUMREG_REEXEC') === '1') { fwrite(STDERR, "FAIL: no pdo_mysql.\n"); exit(1); }
    putenv('FORUMREG_REEXEC=1');
    passthru(escapeshellarg(PHP_BINARY) . ' -d extension=pdo_mysql ' . escapeshellarg(__FILE__), $code);
    exit($code);
}
$root = dirname(__DIR__);
$bin = (string)getenv('SNAPSMACK_MARIADB_BIN');
$exe = PHP_OS_FAMILY === 'Windows' ? '.exe' : '';
$null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
if ($bin === '' || !is_file("{$bin}/mariadbd{$exe}")) { fwrite(STDERR, "FAIL: SNAPSMACK_MARIADB_BIN is not set to a MariaDB bin directory.\n"); exit(1); }

$work = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'forumreg-' . bin2hex(random_bytes(4));
mkdir($work);
$s = stream_socket_server('tcp://127.0.0.1:0');
$port = (int)substr(strrchr((string)stream_socket_get_name($s, false), ':'), 1);
fclose($s);
$pass = bin2hex(random_bytes(12));
$server = $web = null;
$bad = 0;
$check = static function (string $what, bool $ok) use (&$bad): void { if (!$ok) $bad++; echo ($ok ? 'PASS ' : 'FAIL ') . $what . "\n"; };
try {
    exec(escapeshellarg("{$bin}/mariadb-install-db{$exe}") . ' --datadir=' . escapeshellarg("{$work}/db") . " --port={$port} --password={$pass} --silent 2>&1", $out, $code);
    if ($code !== 0) throw new RuntimeException('database setup failed: ' . implode(' ', array_slice($out, -2)));
    $server = proc_open(["{$bin}/mariadbd{$exe}", "--defaults-file={$work}/db/my.ini", '--bind-address=127.0.0.1', "--port={$port}"],
        [['file', $null, 'r'], ['file', "{$work}/log", 'w'], ['file', "{$work}/log", 'a']], $pipes);
    $db = null;
    for ($i = 0; $i < 100 && !$db; $i++) {
        try { $db = new PDO("mysql:host=127.0.0.1;port={$port}", 'root', $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]); }
        catch (Throwable $e) { usleep(150000); }
    }
    if (!$db) throw new RuntimeException('the database never answered');
    $db->exec('CREATE DATABASE forum');
    $db->exec('USE forum');
    $schema = (string)file_get_contents($root . '/projects/forum-server/forum-schema.sql');
    if (!preg_match('/CREATE TABLE IF NOT EXISTS ss_forum_installs\s*\(.*?\) ENGINE=[^;]+;/s', $schema, $m)) throw new RuntimeException('no installs table');
    $db->exec($m[0]);

    // The real router, unchanged, with a throwaway config beside it.
    mkdir("{$work}/www");
    foreach (['index.php', 'mod-log.php'] as $f) copy("{$root}/projects/forum-server/api/forum/{$f}", "{$work}/www/{$f}");
    file_put_contents("{$work}/www/config.php", '<?php' . "\n" . "define('DB_HOST', '127.0.0.1;port={$port}'); define('DB_NAME', 'forum');"
        . " define('DB_USER', 'root'); define('DB_PASS', '{$pass}'); define('FORUM_MOD_KEY', 'mod_" . bin2hex(random_bytes(8)) . "');\n");
    $s = stream_socket_server('tcp://127.0.0.1:0');
    $http = (int)substr(strrchr((string)stream_socket_get_name($s, false), ':'), 1);
    fclose($s);
    $web = proc_open([PHP_BINARY, '-d', 'extension=pdo_mysql', '-S', "127.0.0.1:{$http}", '-t', "{$work}/www"],
        [['file', $null, 'r'], ['file', "{$work}/web.log", 'w'], ['file', "{$work}/web.log", 'a']], $pipes2);
    for ($i = 0; $i < 60; $i++) { if ($c = @fsockopen('127.0.0.1', $http, $n, $e, 1)) { fclose($c); break; } usleep(100000); }
    $call = static function (string $method, string $path, array $body = [], string $key = '') use ($http): array {
        $stream = fopen("http://127.0.0.1:{$http}/index.php?path={$path}", 'r', false, stream_context_create(['http' => [
            'method' => $method, 'ignore_errors' => true, 'timeout' => 15, 'content' => json_encode($body),
            'header' => "Content-Type: application/json\r\nAuthorization: Bearer {$key}"]]));
        $raw = (string)stream_get_contents($stream);
        preg_match('/ (\d{3}) /', (string)stream_get_meta_data($stream)['wrapper_data'][0], $m);
        fclose($stream);
        return [(int)$m[1], json_decode($raw, true) ?? [], $raw];
    };
    $row = static fn(string $d): array => $db->query('SELECT api_key, display_name, ss_version, avatar_url, last_seen_at FROM ss_forum_installs WHERE domain = ' . $db->quote($d))->fetch(PDO::FETCH_ASSOC) ?: [];

    // The body a site on 0.7.1053 sends, with the empty key it sends the first time.
    $alice = ['domain' => 'alice.example', 'display_name' => 'Alice', 'ss_version' => '0.7.1053', 'avatar_url' => ''];
    [$code, $new] = $call('POST', 'register', $alice);
    $key = (string)($new['api_key'] ?? '');
    $check('a new address is registered and gets a key', $code === 201 && strlen($key) === 64 && $call('GET', 'me', [], $key)[0] === 200);
    [$code, $bob] = $call('POST', 'register', ['domain' => 'alice.example/bob', 'display_name' => 'Bob'] + $alice);
    $bobKey = (string)($bob['api_key'] ?? '');
    $check('a neighbour in a folder of the same domain registers as a site of its own', $code === 201 && strlen($bobKey) === 64 && $bobKey !== $key);

    $db->exec("UPDATE ss_forum_installs SET is_moderator = 1, role = 2, last_seen_at = '2026-12-01' WHERE domain = 'alice.example'");
    $before = $row('alice.example');
    $bodies = ['the same address' => $alice, 'capitals, https and a slash' => ['domain' => 'HTTPS://Alice.Example/'] + $alice,
        'a new name and picture' => ['display_name' => 'Someone else', 'avatar_url' => 'https://alice.example/x.png'] + $alice];
    foreach ($bodies as $what => $body) {
        foreach (['no key' => '', 'a wrong key' => str_repeat('0', 64), "a neighbour's key" => $bobKey] as $who => $sent) {
            [$code, $answer, $raw] = $call('POST', 'register', $body, $sent);
            $check("{$what}, {$who}: refused, no key given, nothing changed", $code === 409 && ($answer['error'] ?? '') === 'ALREADY_REGISTERED'
                && !str_contains($raw, $key) && !isset($answer['is_moderator']) && $row('alice.example') === $before);
        }
    }
    $check('the refusal has a sentence for the owner', str_contains((string)($answer['message'] ?? ''), 'administrator'));
    [$code, $same] = $call('POST', 'register', ['display_name' => 'Alice B'] + $alice, $key);
    $check('the site itself, with its key, still checks in and can change its name', $code === 200 && ($same['api_key'] ?? '') === $key
        && ($same['is_moderator'] ?? null) === true && $row('alice.example')['display_name'] === 'Alice B');
    $check('its key keeps working', $call('GET', 'me', [], $key)[0] === 200);
} catch (Throwable $e) {
    $bad++;
    echo 'FAIL ' . $e->getMessage() . "\n";
} finally {
    $db = null;
    if (is_resource($web)) { proc_terminate($web); proc_close($web); }
    if (is_resource($server)) { proc_terminate($server); for ($i = 0; $i < 60 && proc_get_status($server)['running']; $i++) usleep(100000); proc_close($server); }
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($work, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $f) {
        $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
    }
    @rmdir($work);
}
echo $bad ? "FAILED: {$bad}\n" : "PASSED: the forum answers a registered address only to the site that holds its key.\n";
exit($bad ? 1 : 0);
// ===== SNAPSMACK EOF =====
