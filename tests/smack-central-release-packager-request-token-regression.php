<?php
declare(strict_types=1);
// SNAPSMACK_EOF_HEADER: preserve the canonical EOF marker below.

// The Release Packager's build and delete actions carry the page's request
// token, and a post without it changes nothing. Runs the real
// smack-central/sc-release.php on loopback with a fixture session and a SQLite
// stand-in for its two release tables. Outbound HTTP from the page (its GitHub
// tag list) is pointed at a closed local port, so nothing leaves the machine.
$root = dirname(__DIR__);
$scratch = sys_get_temp_dir() . '/sc-release-token-' . bin2hex(random_bytes(6));
$server = null;
$checks = 0;

// The server is another process, so file checks here must not be answered
// from this process's stat cache.
function rt_file(string $path): bool {
    clearstatcache(true, $path);
    return is_file($path);
}

function rt_check(bool $ok, string $message): void {
    global $checks;
    $checks++;
    if (!$ok) throw new RuntimeException($message);
    echo "PASS {$message}\n";
}

function rt_copy_tree(string $from, string $to): void {
    mkdir($to, 0755, true);
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($from, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::SELF_FIRST);
    foreach ($it as $entry) {
        $dest = $to . '/' . substr($entry->getPathname(), strlen($from) + 1);
        $entry->isDir() ? @mkdir($dest, 0755, true) : copy($entry->getPathname(), $dest);
    }
}

try {
    // The page reaches ../core, so it runs from the same layout as an install.
    mkdir($scratch . '/smack-central/sessions', 0700, true);
    mkdir($scratch . '/releases', 0755, true);
    rt_copy_tree($root . '/core', $scratch . '/core');
    foreach (['sc-release.php', 'sc-release-sequence.php', 'sc-release-paths.php', 'sc-release-signed.php'] as $file) {
        copy($root . '/smack-central/' . $file, $scratch . '/smack-central/' . $file);
    }
    file_put_contents($scratch . '/smack-central/sc-auth.php', <<<'PHP'
<?php
session_save_path(__DIR__ . '/sessions');
session_start();
$_SESSION['sc_admin_id'] = 1;
define('RELEASES_DIR', dirname(__DIR__) . '/releases/');
define('RELEASES_URL', 'http://127.0.0.1/releases/');
function sc_db(): PDO {
    static $db = null;
    if ($db === null) {
        $db = new PDO('sqlite:' . __DIR__ . '/fixture.sqlite');
        $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    }
    return $db;
}
PHP);
    foreach (['sc-layout-top.php', 'sc-layout-bottom.php'] as $file) {
        file_put_contents($scratch . '/smack-central/' . $file, '<?php');
    }

    $db = new PDO('sqlite:' . $scratch . '/smack-central/fixture.sqlite');
    $db->exec(<<<'SQL'
        CREATE TABLE sc_releases (
            id INTEGER PRIMARY KEY, version TEXT, version_full TEXT, git_tag TEXT, released_at TEXT,
            download_url TEXT, download_size INTEGER, schema_changes INTEGER, is_latest INTEGER, created_at TEXT
        );
        CREATE TABLE sc_dev_builds (
            id INTEGER PRIMARY KEY, version TEXT, version_full TEXT, git_tag TEXT, download_url TEXT,
            download_size INTEGER, checksum_sha256 TEXT, built_at TEXT
        );
        INSERT INTO sc_releases VALUES (1, '0.7.10', 'Alpha 0.7.10', 'v0.7.10', '2026-12-01', 'http://127.0.0.1/releases/snapsmack-0.7.10.zip', 10, 0, 0, '2026-12-01');
        INSERT INTO sc_dev_builds VALUES (7, '0.7.11D', 'Alpha 0.7.11D', 'v0.7.11D', 'http://127.0.0.1/releases/snapsmack-0.7.11D.zip', 10, '', '2026-12-02 10:00:00');
        SQL);
    $releaseZip = $scratch . '/releases/snapsmack-0.7.10.zip';
    $devZip = $scratch . '/releases/snapsmack-0.7.11D.zip';
    file_put_contents($releaseZip, 'fixture release');
    file_put_contents($devZip, 'fixture dev build');
    $count = static fn (string $table): int => (int)$db->query("SELECT COUNT(*) FROM {$table}")->fetchColumn();

    $port = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
    if ($port === false) throw new RuntimeException($error, $errno);
    $address = stream_socket_get_name($port, false);
    fclose($port);
    $env = getenv();
    foreach (['https_proxy', 'HTTPS_PROXY', 'http_proxy', 'HTTP_PROXY', 'all_proxy', 'ALL_PROXY'] as $k) {
        $env[$k] = 'http://127.0.0.1:9';
    }
    $env['no_proxy'] = $env['NO_PROXY'] = '';
    $server = proc_open([PHP_BINARY, '-S', $address, '-t', $scratch], [
        0 => ['pipe', 'r'],
        1 => ['file', $scratch . '/server.log', 'a'],
        2 => ['file', $scratch . '/server.log', 'a'],
    ], $pipes, $scratch, $env);
    if (!is_resource($server)) throw new RuntimeException('Could not start the local PHP server.');
    fclose($pipes[0]);
    $listening = false;
    for ($attempt = 0; $attempt < 50; $attempt++) {
        $socket = @stream_socket_client('tcp://' . $address, $errno, $error, 0.15);
        if ($socket !== false) { fclose($socket); $listening = true; break; }
        usleep(100000);
    }
    if (!$listening) throw new RuntimeException('The local PHP server did not start.');

    $request = static function (?array $form = null, string $cookie = '') use ($address): array {
        $headers = $cookie === '' ? [] : ['Cookie: ' . $cookie];
        if ($form !== null) $headers[] = 'Content-Type: application/x-www-form-urlencoded';
        $context = stream_context_create(['http' => [
            'method' => $form === null ? 'GET' : 'POST',
            'header' => implode("\r\n", $headers),
            'content' => $form === null ? '' : http_build_query($form),
            'ignore_errors' => true,
            'follow_location' => 0,
            'timeout' => 30,
        ]]);
        $body = file_get_contents('http://' . $address . '/smack-central/sc-release.php', false, $context);
        if ($body === false) throw new RuntimeException('The local request failed.');
        $response = implode("\n", $http_response_header ?? []);
        preg_match('/^HTTP\/\S+ (\d+)/', $response, $status);
        preg_match('/Set-Cookie: ([^;]+)/i', $response, $set);
        return ['status' => (int)($status[1] ?? 0), 'body' => $body, 'cookie' => $set[1] ?? $cookie];
    };

    $page = $request();
    rt_check($page['status'] === 200 && $page['cookie'] !== '', 'the signed-in page loads and sets a session');
    $cookie = $page['cookie'];
    preg_match('/name="csrf" value="([0-9a-f]{64})"/', $page['body'], $m);
    $token = $m[1] ?? '';
    rt_check($token !== '', 'the page renders its request token');
    // The delete forms are drawn for the fixture rows. The build forms are drawn
    // only after the GitHub tag list loads, which this test blocks, so their
    // token field is read from the template; the POST checks below exercise
    // the server side of every action regardless.
    foreach (['delete_release', 'delete_dev_build'] as $action) {
        rt_check(preg_match('/value="' . $action . '">\s*<input type="hidden" name="csrf" value="' . $token . '">/', $page['body']) === 1,
            "the rendered {$action} form carries the page token");
    }
    $template = (string)file_get_contents($root . '/smack-central/sc-release.php');
    foreach (['build', 'build_dev'] as $action) {
        rt_check(preg_match('/name="action" value="' . $action . '">\s*<input type="hidden" name="csrf" value="<\?php echo htmlspecialchars\(\$sc_release_csrf\); \?>">/', $template) === 1,
            "the {$action} form template carries the page token");
    }

    // Deletes without a token, or with a wrong one, remove nothing.
    foreach (['no token' => null, 'a wrong token' => str_repeat('c', 64)] as $label => $sent) {
        $form = ['action' => 'delete_release', 'del_tag' => 'v0.7.10'];
        if ($sent !== null) $form['csrf'] = $sent;
        $res = $request($form, $cookie);
        rt_check($count('sc_releases') === 1 && rt_file($releaseZip), "delete_release with {$label} removes nothing");
        rt_check(str_contains($res['body'], 'Delete refused: the form expired.'), "delete_release with {$label} says the form expired");
        $form = ['action' => 'delete_dev_build', 'del_id' => '7'];
        if ($sent !== null) $form['csrf'] = $sent;
        $res = $request($form, $cookie);
        rt_check($count('sc_dev_builds') === 1 && rt_file($devZip), "delete_dev_build with {$label} removes nothing");
        rt_check(str_contains($res['body'], 'Delete refused: the form expired.'), "delete_dev_build with {$label} says the form expired");
    }

    // Builds without a token are refused before the build handler runs. This
    // fixture has no signing key, so a build that reaches its handler says so:
    // that message is how the test tells "refused at the token" from "ran".
    foreach (['build', 'build_dev'] as $action) {
        $res = $request(['action' => $action], $cookie);
        rt_check(str_contains($res['body'], 'Reload the Release Packager page and try again.')
            && !str_contains($res['body'], 'This server has no signing key'),
            "{$action} with no token is refused before its handler");
        $res = $request(['action' => $action, 'csrf' => $token], $cookie);
        rt_check(str_contains($res['body'], 'This server has no signing key')
            && !str_contains($res['body'], 'Reload the Release Packager page and try again.'),
            "{$action} with the page token reaches its handler");
    }

    // With the page's token, both deletes work as before.
    $request(['action' => 'delete_release', 'del_tag' => 'v0.7.10', 'csrf' => $token], $cookie);
    rt_check($count('sc_releases') === 0 && !rt_file($releaseZip), 'delete_release with the page token removes the record and the zip');
    $request(['action' => 'delete_dev_build', 'del_id' => '7', 'csrf' => $token], $cookie);
    rt_check($count('sc_dev_builds') === 0 && !rt_file($devZip), 'delete_dev_build with the page token removes the record and the zip');

    echo "Release Packager request tokens: {$checks} checks passed.\n";
    $exit = 0;
} catch (Throwable $e) {
    fwrite(STDERR, 'FAIL ' . $e->getMessage() . "\n");
    if (is_file($scratch . '/server.log')) fwrite(STDERR, substr((string)file_get_contents($scratch . '/server.log'), -3000));
    $exit = 1;
} finally {
    $count = null; $db = null;   // Windows will not remove a SQLite file this process still holds open
    if (is_resource($server)) { proc_terminate($server); proc_close($server); }
    if (is_dir($scratch)) {
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($scratch, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $entry) { $entry->isDir() ? @rmdir($entry->getPathname()) : @unlink($entry->getPathname()); }
        @rmdir($scratch);
    }
}
exit($exit);

// ===== SNAPSMACK EOF =====
