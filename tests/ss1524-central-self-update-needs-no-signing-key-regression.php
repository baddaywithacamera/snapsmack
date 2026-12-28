<?php
declare(strict_types=1);

// SNAPSMACK_EOF_HEADER
// Last non-empty line must be: // ===== SNAPSMACK EOF =====

/**
 * SS-1524. SMACK CENTRAL's self-update (smack-central/sc-update.php) reads
 * GitHub and installs files; it signs nothing. It still refused to run without
 * SMACK_RELEASE_PRIVKEY, so moving the release key off the server would have
 * stopped Central updating itself.
 *
 * The REAL sc-update.php is served by php -S with the same local fixtures as
 * tests/smack-central-update-request-token-regression.php (session, settings,
 * GitHub tags and the update fetch are stand-ins; nothing reaches the
 * internet), once per configuration:
 *   - repository named, NO signing key  -> the page runs: it asks GitHub for
 *     tags and shows the Update form, with no preflight error;
 *   - repository named, signing key set -> the same;
 *   - no repository name                -> the page refuses and says which.
 * Control: with sc-update.php from before this change (SNAPSMACK_SS1524_CONTROL_FILE),
 * the no-key case shows the preflight error and never asks GitHub.
 */

$root = dirname(__DIR__);
$source = (string)(getenv('SNAPSMACK_SS1524_CONTROL_FILE') ?: $root . '/smack-central/sc-update.php');
echo "SS-1524: Central self-update runs without a signing key on the server\n";
if (getenv('SNAPSMACK_SS1524_CONTROL_FILE')) echo "  CONTROL RUN: {$source}\n";
echo "\n";
$fails = [];
$checks = 0;
$check = static function (string $what, bool $ok, string $saw = '') use (&$fails, &$checks): void {
    $checks++;
    echo ($ok ? '  PASS  ' : '  FAIL  ') . $what . ($ok || $saw === '' ? '' : "\n          saw: {$saw}") . "\n";
    if (!$ok) $fails[] = $what;
};

$render = static function (array $defines) use ($source): array {
    $scratch = sys_get_temp_dir() . '/ss1524-scupdate-' . bin2hex(random_bytes(5));
    mkdir($scratch . '/sessions', 0700, true);
    copy($source, $scratch . '/sc-update.php');
    $defs = '';
    foreach ($defines as $name => $value) $defs .= 'define(' . var_export($name, true) . ', ' . var_export($value, true) . ");\n";
    file_put_contents($scratch . '/sc-auth.php', "<?php\nsession_save_path(__DIR__ . '/sessions');\nsession_start();\n"
        . "\$_SESSION['sc_admin_id'] = 1;\n" . $defs . <<<'PHP'
final class SelfUpdateFixtureSettings {
    public function query(string $query): self { return $this; }
    public function fetchAll(int $mode): array { return []; }
}
function sc_db(): SelfUpdateFixtureSettings { return new SelfUpdateFixtureSettings(); }
function sc_github_get(string $endpoint): array {
    file_put_contents(__DIR__ . '/calls.log', "tags\n", FILE_APPEND);
    return [['name' => 'v0.7.1052', 'commit' => ['sha' => str_repeat('a', 40)]]];
}
PHP);
    file_put_contents($scratch . '/sc-version.php', "<?php define('SC_VERSION', '0.7.1047'); define('SC_CODENAME', '');");
    file_put_contents($scratch . '/sc-update-fetch.php', "<?php\nfunction sc_update_fetch_release(...\$unused): never { throw new RuntimeException('fixture'); }\n");
    foreach (['sc-copy-reason.php', 'sc-layout-top.php', 'sc-layout-bottom.php'] as $file) {
        file_put_contents($scratch . '/' . $file, '<?php');
    }
    $sock = stream_socket_server('tcp://127.0.0.1:0');
    $address = (string)stream_socket_get_name($sock, false);
    fclose($sock);
    $nullIn = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
    $server = proc_open([PHP_BINARY, '-S', $address, '-t', $scratch],
        [0 => ['file', $nullIn, 'r'], 1 => ['file', $scratch . '/server.log', 'a'], 2 => ['file', $scratch . '/server.log', 'a']], $pipes, $scratch);
    for ($i = 0; $i < 50; $i++) { $c = @stream_socket_client('tcp://' . $address, $e1, $e2, 0.15); if ($c) { fclose($c); break; } usleep(100000); }
    $body = (string)@file_get_contents('http://' . $address . '/sc-update.php', false,
        stream_context_create(['http' => ['ignore_errors' => true, 'timeout' => 10]]));
    $status = (int)(preg_match('/^HTTP\/\S+ (\d+)/', implode("\n", $http_response_header ?? []), $m) ? $m[1] : 0);
    $calls = (string)@file_get_contents($scratch . '/calls.log');
    if (is_resource($server)) { proc_terminate($server); proc_close($server); }
    usleep(200000);
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($scratch, FilesystemIterator::SKIP_DOTS),
                                           RecursiveIteratorIterator::CHILD_FIRST) as $f) {
        $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
    }
    @rmdir($scratch);
    return [$status, $body, $calls];
};
$refused = static fn (string $body): bool => str_contains($body, 'is not defined in sc-config.php');

[$status, $body, $calls] = $render(['SNAPSMACK_GITHUB_REPO' => 'fixture/central']);
$check('no signing key on the server: the page loads (200), raises no preflight error and asks GitHub for tags',
    $status === 200 && !$refused($body) && $calls === "tags\n" && preg_match('/name="csrf" value="[a-f0-9]{64}"/', $body) === 1,
    "status {$status}; calls " . json_encode($calls) . '; ' . substr(strip_tags($body), 0, 160));
[$status, $body, $calls] = $render(['SNAPSMACK_GITHUB_REPO' => 'fixture/central', 'SMACK_RELEASE_PRIVKEY' => str_repeat('a', 128)]);
$check('a signing key still present changes nothing',
    $status === 200 && !$refused($body) && $calls === "tags\n", "status {$status}; calls " . json_encode($calls));
[$status, $body, $calls] = $render([]);
$check('no repository name: the page refuses, names the setting, and never asks GitHub',
    $refused($body) && str_contains($body, 'SNAPSMACK_GITHUB_REPO') && $calls === '', "status {$status}; calls " . json_encode($calls));

echo "\n" . ($fails ? 'FAIL' : 'PASS') . " ({$checks} checks" . ($fails ? ', ' . count($fails) . ' failed' : '') . ")\n";
exit($fails ? 1 : 0);
// ===== SNAPSMACK EOF =====
