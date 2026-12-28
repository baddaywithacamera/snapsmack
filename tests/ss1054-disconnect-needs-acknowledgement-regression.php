<?php
declare(strict_types=1);

// SNAPSMACK_EOF_HEADER
// Last non-empty line must be: // ===== SNAPSMACK EOF =====

/**
 * SS-1054 (Codex 22136, PM 22139). When the hub removes a spoke, it must only
 * CLAIM and LOG that the spoke revoked its key when the spoke says so: its
 * multisite/disconnect endpoint answers {"ok":true,...} after deleting its row.
 * An HTTP 200 with anything else is not that. What the hub does with its own
 * row on a 200 is unchanged here (whether to keep it is Sean's decision).
 *
 * Executed, not read: the REAL handler block is cut from smack-multisite.php
 * and run against a scratch SQLite hub database, POSTing to a local php -S
 * stand-in spoke that answers in each way below. The audit call is recorded.
 *
 * Control: SNAPSMACK_SS1054_CONTROL_FILE = smack-multisite.php from before
 * this change; the 200-without-acknowledgement cases fail there.
 */

$root = dirname(__DIR__);
$source = (string)(getenv('SNAPSMACK_SS1054_CONTROL_FILE') ?: $root . '/smack-multisite.php');
echo "SS-1054: the hub claims a revocation only on the spoke's acknowledgement\n";
if (getenv('SNAPSMACK_SS1054_CONTROL_FILE')) echo "  CONTROL RUN: {$source}\n";
echo "\n";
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

// The handler block, exactly as the page has it.
$src = (string)file_get_contents($source);
$at = strpos($src, "if (isset(\$_POST['disconnect']))");
$i = $at === false ? false : strpos($src, '{', $at);
$depth = 0; $end = 0;
for ($n = strlen($src); $i !== false && $i < $n; $i++) {
    if ($src[$i] === '{') $depth++;
    elseif ($src[$i] === '}' && --$depth === 0) { $end = $i; break; }
}
$handler = $at === false ? '' : substr($src, $at, $end - $at + 1);
$check('control: the hub disconnect handler was found', $handler !== '' && str_contains($handler, 'multisite/disconnect'));

$work = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ss1054-' . bin2hex(random_bytes(4));
mkdir("$work/hub/core", 0777, true);
mkdir("$work/spoke", 0777, true);
// The audit call, recorded instead of written.
file_put_contents("$work/hub/core/enrollment-grant.php",
    "<?php\nfunction snap_enrollment_audit(\$pdo, string \$event, array \$data): void { \$GLOBALS['ss1054_audit'][] = \$event; }\n");
// The stand-in spoke answers with whatever the test put in mode.txt.
file_put_contents("$work/spoke/api.php", '<?php $m = json_decode((string)file_get_contents(__DIR__ . "/mode.json"), true);'
    . ' http_response_code((int)$m["code"]); header("Content-Type: application/json"); echo $m["body"];');
$sock = stream_socket_server('tcp://127.0.0.1:0');
$name = (string)stream_socket_get_name($sock, false);
fclose($sock);
$port = (int)substr($name, strrpos($name, ':') + 1);
$nullIn = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
$spoke = proc_open([PHP_BINARY, '-S', "127.0.0.1:$port", '-t', "$work/spoke"],
    [0 => ['file', $nullIn, 'r'], 1 => ['file', "$work/spoke.log", 'w'], 2 => ['file', "$work/spoke.log", 'a']], $pp);
for ($t = 0; $t < 60; $t++) { $c = @fsockopen('127.0.0.1', $port, $e1, $e2, 0.3); if ($c) { fclose($c); break; } usleep(100000); }
// A port nothing listens on, for the unreachable case.
$sock = stream_socket_server('tcp://127.0.0.1:0');
$deadName = (string)stream_socket_get_name($sock, false);
fclose($sock);
$deadPort = (int)substr($deadName, strrpos($deadName, ':') + 1);

$run = static function (int $spokePort, ?array $mode) use ($handler, $work): array {
    if ($mode !== null) file_put_contents("$work/spoke/mode.json", json_encode($mode));
    $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $pdo->exec("CREATE TABLE snap_multisite_nodes (id INTEGER PRIMARY KEY, site_url TEXT, api_key_local TEXT, role TEXT)");
    $pdo->exec("INSERT INTO snap_multisite_nodes (id, site_url, api_key_local, role) VALUES (7, 'http://127.0.0.1:{$spokePort}', 'k', 'spoke')");
    $GLOBALS['ss1054_audit'] = [];
    $cwd = getcwd();
    chdir("$work/hub");
    $run = static function (PDO $pdo, string $handler): array {
        $_POST = ['disconnect' => '7'];
        $msg = ''; $err = '';
        eval('?>' . "<?php\n" . $handler);
        return [$msg, $err];
    };
    [$msg, $err] = $run($pdo, $handler);
    chdir($cwd);
    $row = (int)$pdo->query("SELECT COUNT(*) FROM snap_multisite_nodes WHERE id = 7")->fetchColumn();
    return ['msg' => $msg, 'err' => $err, 'row_kept' => $row === 1, 'audit' => $GLOBALS['ss1054_audit']];
};
$said = static fn (array $r): string => json_encode($r);

try {
    $ok = $run($port, ['code' => 200, 'body' => json_encode(['ok' => true, 'message' => 'Disconnected'])]);
    $check('the spoke\'s acknowledgement: row removed, revocation logged and claimed',
        !$ok['row_kept'] && $ok['audit'] === ['revoked'] && str_contains($ok['msg'], 'revoked its key') && $ok['err'] === '', $said($ok));

    foreach ([
        'an empty 200'                 => ['code' => 200, 'body' => ''],
        'a 200 saying ok:false'        => ['code' => 200, 'body' => json_encode(['ok' => false, 'error' => 'no'])],
        'a 200 that is not JSON'       => ['code' => 200, 'body' => '<html>hello</html>'],
        'a 200 with ok:"true" as text' => ['code' => 200, 'body' => json_encode(['ok' => 'true'])],
    ] as $label => $mode) {
        $r = $run($port, $mode);
        $check("{$label}: no revocation logged or claimed, and the owner is told the key may still be live",
            $r['audit'] === [] && !str_contains($r['msg'], 'revoked its key') && str_contains($r['err'], 'may still be live'), $said($r));
        $check("{$label}: the hub row is handled as before (removed on a 200)", !$r['row_kept'], $said($r));
    }

    $r = $run($port, ['code' => 500, 'body' => json_encode(['ok' => false])]);
    $check('a server error: row kept, nothing logged, the owner is told the key is still live',
        $r['row_kept'] && $r['audit'] === [] && str_contains($r['err'], 'still live'), $said($r));
    $r = $run($deadPort, null);
    $check('an unreachable spoke: row kept, nothing logged, the owner is told the key is still live',
        $r['row_kept'] && $r['audit'] === [] && str_contains($r['err'], 'still live'), $said($r));
} catch (Throwable $e) {
    $check('the handler ran', false, $e->getMessage());
} finally {
    if (is_resource($spoke)) { proc_terminate($spoke); proc_close($spoke); }
    usleep(200000);
    foreach (['hub/core/enrollment-grant.php', 'spoke/api.php', 'spoke/mode.json', 'spoke.log'] as $f) @unlink("$work/$f");
    @rmdir("$work/hub/core"); @rmdir("$work/hub"); @rmdir("$work/spoke"); @rmdir($work);
}

echo "\n" . ($fails ? 'FAIL' : 'PASS') . " ({$checks} checks" . ($fails ? ', ' . count($fails) . ' failed' : '') . ")\n";
exit($fails ? 1 : 0);
// ===== SNAPSMACK EOF =====
