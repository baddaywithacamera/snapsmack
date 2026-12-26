<?php
declare(strict_types=1);
// SNAPSMACK_EOF_HEADER: preserve the canonical EOF marker below.

// Exercise the real update form and POST entry point on loopback. Session
// setup, release discovery and the update fetch are local fixtures. The fetch
// stops before any release file can be copied or any schema can be updated.
$scratch = sys_get_temp_dir() . '/sc-update-token-' . bin2hex(random_bytes(6));
$source = dirname(__DIR__) . '/smack-central/sc-update.php';
$server = null;

function check(bool $ok, string $message): void {
    if (!$ok) throw new RuntimeException($message);
    echo "PASS {$message}\n";
}

try {
    mkdir($scratch . '/sessions', 0700, true);
    copy($source, $scratch . '/sc-update.php');
    file_put_contents($scratch . '/sc-auth.php', <<<'PHP'
<?php
session_save_path(__DIR__ . '/sessions');
session_start();
$_SESSION['sc_admin_id'] = 1;
define('SNAPSMACK_GITHUB_REPO', 'fixture/central');
define('SMACK_RELEASE_PRIVKEY', 'unused fixture marker');
final class TokenFixtureSettings {
    public function query(string $query): self { return $this; }
    public function fetchAll(int $mode): array { return []; }
}
function sc_db(): TokenFixtureSettings { return new TokenFixtureSettings(); }
function sc_github_get(string $endpoint): array {
    file_put_contents(__DIR__ . '/calls.log', "tags\n", FILE_APPEND);
    return [['name' => 'v0.7.1052', 'commit' => ['sha' => str_repeat('a', 40)]]];
}
PHP);
    file_put_contents($scratch . '/sc-version.php', "<?php define('SC_VERSION', '0.7.1047'); define('SC_CODENAME', '');");
    file_put_contents($scratch . '/sc-update-fetch.php', <<<'PHP'
<?php
function sc_update_fetch_release(...$unused): never {
    file_put_contents(__DIR__ . '/calls.log', "pull\n", FILE_APPEND);
    throw new RuntimeException('Fixture stopped before copying any release files.');
}
PHP);
    foreach (['sc-copy-reason.php', 'sc-layout-top.php', 'sc-layout-bottom.php'] as $file) {
        file_put_contents($scratch . '/' . $file, '<?php');
    }

    $port = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
    if ($port === false) throw new RuntimeException($error, $errno);
    $address = stream_socket_get_name($port, false);
    fclose($port);
    $server = proc_open([PHP_BINARY, '-S', $address, '-t', $scratch], [
        0 => ['pipe', 'r'],
        1 => ['file', $scratch . '/server.log', 'a'],
        2 => ['file', $scratch . '/server.log', 'a'],
    ], $pipes, $scratch);
    if (!is_resource($server)) throw new RuntimeException('Could not start the local PHP server.');
    fclose($pipes[0]);
    $listening = false;
    for ($attempt = 0; $attempt < 50; $attempt++) {
        $socket = @stream_socket_client('tcp://' . $address, $errno, $error, 0.15);
        if ($socket !== false) {
            fclose($socket);
            $listening = true;
            break;
        }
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
            'timeout' => 5,
        ]]);
        $body = file_get_contents('http://' . $address . '/sc-update.php', false, $context);
        if ($body === false) throw new RuntimeException('The local request failed.');
        $response = implode("\n", $http_response_header ?? []);
        preg_match('/^HTTP\/\S+ (\d+)/', $response, $status);
        preg_match('/^Set-Cookie: ([^;\r\n]+)/mi', $response, $setCookie);
        preg_match('/name="csrf" value="([a-f0-9]{64})"/', $body, $token);
        return [(int) ($status[1] ?? 0), $setCookie[1] ?? '', $token[1] ?? '', $body];
    };

    [$status, $cookie, $token] = $request();
    check($status === 200 && $cookie !== '' && $token !== '', 'the rendered Update form issues a session token');
    [, $otherCookie, $otherToken] = $request();
    check($otherCookie !== $cookie && $otherToken !== '' && $otherToken !== $token, 'a different session has a different token');

    $before = file_get_contents($scratch . '/calls.log');
    foreach ([
        'missing' => [],
        'different' => ['csrf' => str_repeat('0', 64)],
        'non-string' => ['csrf' => ['fixture']],
        'other session' => ['csrf' => $otherToken],
    ] as $name => $input) {
        [$status, , , $body] = $request(['action' => 'pull'] + $input, $cookie);
        check($status === 403 && str_contains($body, 'Reload the Update page'),
            "{$name} token is refused with recovery guidance");
    }
    check(file_get_contents($scratch . '/calls.log') === $before, 'refused requests do not reach discovery or the update fetch');
    check(file_get_contents($scratch . '/sc-update.php') === file_get_contents($source), 'refused requests do not alter the installation');

    [$status, , , $body] = $request(['action' => 'pull', 'csrf' => $token], $cookie);
    check($status === 200 && str_contains($body, 'Fixture stopped before copying any release files.'),
        'the token rendered for this session reaches the existing update handler');
    check(file_get_contents($scratch . '/calls.log') === $before . "tags\npull\n",
        'a valid request reaches exactly one update fetch');
} finally {
    if (is_resource($server)) {
        proc_terminate($server);
        proc_close($server);
    }
    if (is_dir($scratch)) {
        $files = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($scratch, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($files as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($scratch);
    }
}

// ===== SNAPSMACK EOF =====
