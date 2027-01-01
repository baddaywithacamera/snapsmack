<?php
declare(strict_types=1);
// SNAPSMACK_EOF_HEADER: preserve the canonical EOF marker below.

// The Skin Packager's delete, prune, fetch and package actions carry the
// page's request token, and a post without it changes nothing. Runs the real
// smack-central/sc-skins.php on loopback in the install layout with a fixture
// session and a fixture registry. Outbound HTTP is pointed at a closed local
// port, and the fetch checks use a malformed commit so no download is tried.
$root = dirname(__DIR__);
$scratch = sys_get_temp_dir() . '/sc-skins-token-' . bin2hex(random_bytes(6));
$server = null;
$checks = 0;

function st_file(string $path): bool {
    clearstatcache(true, $path);   // the server is another process
    return is_file($path);
}

function st_check(bool $ok, string $message): void {
    global $checks;
    $checks++;
    if (!$ok) throw new RuntimeException($message);
    echo "PASS {$message}\n";
}

function st_copy_tree(string $from, string $to): void {
    mkdir($to, 0755, true);
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($from, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::SELF_FIRST);
    foreach ($it as $entry) {
        $dest = $to . '/' . substr($entry->getPathname(), strlen($from) + 1);
        $entry->isDir() ? @mkdir($dest, 0755, true) : copy($entry->getPathname(), $dest);
    }
}

try {
    mkdir($scratch . '/smack-central/sessions', 0700, true);
    mkdir($scratch . '/releases/skins/tracks/dev', 0755, true);
    st_copy_tree($root . '/core', $scratch . '/core');
    foreach (['sc-skins.php', 'sc-skins-signed.php'] as $file) {
        copy($root . '/smack-central/' . $file, $scratch . '/smack-central/' . $file);
    }
    file_put_contents($scratch . '/smack-central/sc-auth.php', <<<'PHP'
<?php
session_save_path(__DIR__ . '/sessions');
session_start();
$_SESSION['sc_admin_id'] = 1;
define('RELEASES_DIR', dirname(__DIR__) . '/releases/');
define('RELEASES_URL', 'http://127.0.0.1/releases/');
PHP);
    foreach (['sc-layout-top.php', 'sc-layout-bottom.php'] as $file) {
        file_put_contents($scratch . '/smack-central/' . $file, '<?php');
    }

    $legacy = $scratch . '/releases/skins/';
    $skins = $legacy . 'tracks/';
    $registry = $skins . 'registry.json';
    file_put_contents($registry, json_encode(['registry_version' => 1, 'generated' => '2026-12-01T00:00:00Z', 'skins' => [
        'fixture-skin' => ['name' => 'Fixture Skin', 'version' => '1.1', 'download_url' => 'http://127.0.0.1/releases/skins/tracks/fixture-skin-1.1.zip'],
    ]], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    $current = $skins . 'fixture-skin-1.1.zip';
    $older = $skins . 'fixture-skin-1.0.zip';
    file_put_contents($current, 'current');
    file_put_contents($older, 'older');
    $listed = static fn (): bool => isset(json_decode((string)file_get_contents($registry), true)['skins']['fixture-skin']);
    $legacyFiles = [
        $legacy . 'registry.json' => (string)file_get_contents($registry),
        $legacy . 'fixture-skin-1.1.zip' => 'legacy current',
        $legacy . 'fixture-skin-1.0.zip' => 'legacy older',
    ];
    foreach ($legacyFiles as $file => $bytes) {
        file_put_contents($file, $bytes);
    }
    $devZip = $skins . 'dev/fixture-skin-1.1D.zip';
    $devRegistry = $skins . 'registry-dev.json';
    file_put_contents($devZip, 'dev current');
    $devJson = json_encode(['registry_version' => 1, 'generated' => '2026-12-01T00:00:00Z', 'skins' => [
        'fixture-skin' => ['version' => '1.1D', 'download_url' => 'http://127.0.0.1/releases/skins/tracks/dev/fixture-skin-1.1D.zip'],
    ]], JSON_THROW_ON_ERROR);
    file_put_contents($devRegistry, $devJson);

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
        $body = file_get_contents('http://' . $address . '/smack-central/sc-skins.php', false, $context);
        if ($body === false) throw new RuntimeException('The local request failed.');
        $response = implode("\n", $http_response_header ?? []);
        preg_match('/^HTTP\/\S+ (\d+)/', $response, $status);
        preg_match('/Set-Cookie: ([^;]+)/i', $response, $set);
        return ['status' => (int)($status[1] ?? 0), 'body' => $body, 'cookie' => $set[1] ?? $cookie];
    };
    $reload = 'Reload the Skin Packager page and try again.';

    $page = $request();
    st_check($page['status'] === 200 && $page['cookie'] !== '', 'the signed-in page loads and sets a session');
    $cookie = $page['cookie'];
    preg_match_all('/name="csrf" value="([0-9a-f]{64})"/', $page['body'], $tokens);
    $token = $tokens[1][0] ?? '';
    st_check($token !== '' && count(array_unique($tokens[1])) === 1, 'every token on the page is the same session token');
    st_check(preg_match('/name="delete_skin" value="1">\s*<input type="hidden" name="csrf" value="' . $token . '">/', $page['body']) === 1,
        'the registry delete form carries the page token');
    st_check(preg_match('/skin zip\?\'\);">\s*<input type="hidden" name="csrf" value="' . $token . '">/', $page['body']) === 1,
        'the prune form carries the page token');
    st_check(preg_match('/<input type="hidden" name="csrf" value="' . $token . '">\s*<div class="sc-field">\s*<label for="all-skins-ref">/', $page['body']) === 1,
        'the fetch-all form carries the page token');
    st_check(preg_match('/class="scq-skins-n37">\s*<input type="hidden" name="csrf" value="' . $token . '">/', $page['body']) === 1,
        'the fetch-one form carries the page token');
    $template = (string)file_get_contents($root . '/smack-central/sc-skins.php');
    st_check(preg_match('/<form method="POST" action="sc-skins\.php">\s*<input type="hidden" name="csrf" value="<\?php echo htmlspecialchars\(\$sc_skins_csrf, ENT_QUOTES\); \?>">\s*<input type="hidden" name="ref"/', $template) === 1,
        'the package form template carries the page token (drawn only after a fetch)');

    // Without a token, or with a wrong one, nothing is removed or attempted.
    foreach (['no token' => null, 'a wrong token' => str_repeat('d', 64)] as $label => $sent) {
        $with = static fn (array $form): array => $sent === null ? $form : $form + ['csrf' => $sent];
        $res = $request($with(['delete_skin' => '1', 'slug' => 'fixture-skin']), $cookie);
        st_check($listed() && st_file($current), "registry delete with {$label} removes nothing");
        st_check(str_contains($res['body'], $reload), "registry delete with {$label} says to reload");
        $res = $request($with(['prune_old_packages' => '1']), $cookie);
        st_check(st_file($older) && st_file($current), "prune with {$label} removes nothing");
        st_check(str_contains($res['body'], $reload), "prune with {$label} says to reload");
    }
    foreach (['fetch_skins', 'fetch_one_skin'] as $action) {
        $res = $request([$action => '1', 'ref' => 'not-a-commit', 'skin_slug' => 'fixture-skin'], $cookie);
        st_check(str_contains($res['body'], $reload) && !str_contains($res['body'], 'Enter the full reviewed commit SHA'),
            "{$action} with no token is refused before it looks at the commit");
        $res = $request([$action => '1', 'ref' => 'not-a-commit', 'skin_slug' => 'fixture-skin', 'csrf' => $token], $cookie);
        st_check(!str_contains($res['body'], $reload) && str_contains($res['body'], 'Enter the full reviewed commit SHA'),
            "{$action} with the page token reaches the fetch, which then refuses the malformed commit");
    }
    $res = $request(['package' => '1'], $cookie);
    st_check(str_contains($res['body'], $reload) && !str_contains($res['body'], 'This server has no signing key'),
        'package with no token is refused before its handler');
    $res = $request(['package' => '1', 'csrf' => $token], $cookie);
    st_check(str_contains($res['body'], 'This server has no signing key') && !str_contains($res['body'], $reload),
        'package with the page token reaches its handler');

    // With the page's token, prune and delete work as before.
    $request(['prune_old_packages' => '1', 'csrf' => $token], $cookie);
    st_check(!st_file($older) && st_file($current), 'prune with the page token removes only the older zip');
    $res = $request(['delete_skin' => '1', 'slug' => 'fixture-skin', 'csrf' => $token], $cookie);
    st_check($res['status'] === 302 && !$listed() && !st_file($current), 'registry delete with the page token removes the entry and its zip');
    st_check(st_file($devZip) && file_get_contents($devRegistry) === $devJson,
        'stable housekeeping preserves the dev package and registry');
    $devPage = $request(['feed' => 'development'], $cookie);
    st_check(str_contains($devPage['body'], '/skins/tracks/registry-dev.json')
        && str_contains($devPage['body'], '/skins/tracks/dev/fixture-skin-1.1D.zip'),
        'dev packager links to the new dev registry and package directory');
    $res = $request(['delete_skin' => '1', 'slug' => 'fixture-skin', 'feed' => 'development', 'csrf' => $token], $cookie);
    st_check($res['status'] === 302 && !st_file($devZip), 'dev delete removes the package from the new dev directory');
    foreach ($legacyFiles as $file => $bytes) {
        st_check(file_get_contents($file) === $bytes, 'all writer actions preserve legacy ' . basename($file));
    }

    echo "Skin Packager request tokens: {$checks} checks passed.\n";
    $exit = 0;
} catch (Throwable $e) {
    fwrite(STDERR, 'FAIL ' . $e->getMessage() . "\n");
    if (is_file($scratch . '/server.log')) fwrite(STDERR, substr((string)file_get_contents($scratch . '/server.log'), -3000));
    $exit = 1;
} finally {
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
