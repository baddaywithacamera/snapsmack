<?php
declare(strict_types=1);

// SNAPSMACK_EOF_HEADER
// Last non-empty line must be: // ===== SNAPSMACK EOF =====

/**
 * SS-1054 (Codex 22136, PM 22139). When the hub removes a spoke, it must only
 * CLAIM that the spoke revoked its key when the spoke says so: its
 * multisite/disconnect endpoint answers {"ok":true,...} after deleting its row.
 * An HTTP 200 with anything else is not that.
 *
 * SEAN, 28 December 2026 (room 22288, PM 22522): "remove and block it from
 * communicating with hub unless rejoined with proper signing". So the hub
 * removes its row for the spoke WHATEVER the spoke answers -- every hub route
 * authenticates against that row, so removing it blocks the spoke -- and it
 * always records the removal, as hub_disconnect when the spoke confirmed and
 * hub_disconnect_unconfirmed when it did not. Rejoining needs a fresh
 * step-up registration grant. This replaces the earlier rule that kept the
 * row when the spoke did not answer.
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
echo "SS-1054: the hub removes and blocks a spoke, and claims a revocation only on its acknowledgement\n";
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
// The audit call, recorded instead of written: the event and its reason. It
// answers as the real one does: true only when the row was written. 'table'
// says what happens: true writes; false is a table that cannot be made or read;
// 'insert' is a table that reads fine but refuses the INSERT (Muse 22537).
file_put_contents("$work/hub/core/enrollment-grant.php",
    "<?php\nfunction snap_enrollment_audit(\$pdo, string \$event, array \$data): bool { if ((\$GLOBALS['ss1054_table'] ?? true) !== true) return false; \$GLOBALS['ss1054_audit'][] = \$event . ':' . (\$data['reason'] ?? ''); return true; }\n"
    . "function snap_enrollment_audit_table(\$pdo): bool { return (\$GLOBALS['ss1054_table'] ?? true) !== false; }\n");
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

$run = static function (int $spokePort, ?array $mode, bool|string $table = true) use ($handler, $work): array {
    if ($mode !== null) file_put_contents("$work/spoke/mode.json", json_encode($mode));
    $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $pdo->exec("CREATE TABLE snap_multisite_nodes (id INTEGER PRIMARY KEY, site_url TEXT, api_key_local TEXT, role TEXT)");
    $pdo->exec("INSERT INTO snap_multisite_nodes (id, site_url, api_key_local, role) VALUES (7, 'http://127.0.0.1:{$spokePort}', 'k', 'spoke')");
    $GLOBALS['ss1054_audit'] = [];
    $GLOBALS['ss1054_table'] = $table;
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
    $check('the spoke\'s acknowledgement: row removed, recorded as confirmed, and revocation claimed',
        !$ok['row_kept'] && $ok['audit'] === ['revoked:hub_disconnect'] && str_contains($ok['msg'], 'revoked its key') && $ok['err'] === '', $said($ok));
    $check('the spoke\'s acknowledgement: the owner is not told the spoke may still list this hub',
        !str_contains($ok['msg'] . $ok['err'], 'may still list this hub') && !str_contains($ok['msg'] . $ok['err'], 'did not confirm'), $said($ok));

    // Every answer that is not the acknowledgement: the hub still removes and
    // blocks (Sean, 28 Dec), records it as unconfirmed, claims no revocation,
    // and tells the owner the spoke may still list this hub.
    foreach ([
        'an empty 200'                 => [$port, ['code' => 200, 'body' => '']],
        'a 200 saying ok:false'        => [$port, ['code' => 200, 'body' => json_encode(['ok' => false, 'error' => 'no'])]],
        'a 200 that is not JSON'       => [$port, ['code' => 200, 'body' => '<html>hello</html>']],
        'a 200 with ok:"true" as text' => [$port, ['code' => 200, 'body' => json_encode(['ok' => 'true'])]],
        'a server error'               => [$port, ['code' => 500, 'body' => json_encode(['ok' => false])]],
        'an unreachable spoke'         => [$deadPort, null],
    ] as $label => [$p, $mode]) {
        $r = $run($p, $mode);
        $check("{$label}: the hub row is removed, so the spoke's keys no longer authenticate at the hub", !$r['row_kept'], $said($r));
        $check("{$label}: recorded as an unconfirmed removal, and no revocation is claimed",
            $r['audit'] === ['revoked:hub_disconnect_unconfirmed'] && !str_contains($r['msg'] . $r['err'], 'revoked its key'), $said($r));
        $check("{$label}: the owner is told it is blocked, that the spoke may still list this hub, and how it can rejoin",
            str_contains($r['err'], 'blocked') && str_contains($r['err'], 'may still list this hub') && str_contains($r['err'], 'password and 2FA'), $said($r));
    }

    // The audit table cannot be written (Muse 22528). The removal still stands,
    // and the owner is told the record is missing, with the site's address.
    $r = $run($port, ['code' => 200, 'body' => json_encode(['ok' => true])], false);
    $check('audit unavailable, spoke confirmed: still removed, and the owner is told the removal was not recorded, with the address',
        !$r['row_kept'] && $r['audit'] === [] && str_contains($r['err'], 'could not be written') && str_contains($r['err'], "127.0.0.1:{$port}"), $said($r));
    $r = $run($deadPort, null, false);
    $check('audit unavailable, spoke unreachable: still removed and blocked, and both facts are said',
        !$r['row_kept'] && str_contains($r['err'], 'could not be written') && str_contains($r['err'], 'blocked'), $said($r));
    // The table reads fine but the INSERT is refused (Muse 22537): asking the
    // table was not enough, only the write itself says whether it landed.
    $r = $run($port, ['code' => 200, 'body' => json_encode(['ok' => true])], 'insert');
    $check('audit table readable but the write refused, spoke confirmed: still removed, and the owner is told it was not recorded',
        !$r['row_kept'] && $r['audit'] === [] && str_contains($r['err'], 'could not be written') && str_contains($r['err'], "127.0.0.1:{$port}"), $said($r));
    $r = $run($deadPort, null, 'insert');
    $check('audit table readable but the write refused, spoke unreachable: still removed and blocked, and both facts are said',
        !$r['row_kept'] && str_contains($r['err'], 'could not be written') && str_contains($r['err'], 'blocked'), $said($r));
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
