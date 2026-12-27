<?php
/**
 * SS-1733. On the single-photo composer (smack-post-solo.php) with AI set
 * up, pressing AI ASSIST must open the AI Writing Assistant dialog, and its
 * close button must shut it.
 *
 * Before (signed 1015D check, 1 Dec 2026): the engine looked for
 * #ai-assist-panel, the page named the element #ai-assist-overlay, and the
 * overlay's stylesheet had been dropped, so the dialog stayed display:none.
 * eebbaaa99 renamed the element and moved the rules into shared admin
 * geometry; this test checks that in a real browser.
 *
 * Throwaway site on a real MariaDB, owner signed in, AI set up with a
 * stand-in key (no provider is called: nothing is sent). Chromium at 1920,
 * 1440 and 1024: the dialog is hidden on load, shown on top and inside the
 * window after the click, hidden again after close. Then what it is for,
 * with the AI endpoint answered by the browser with a fixed reply: SP/GR
 * shows the corrected text and REPLACE puts it in the editor; a chat
 * message shows the reply and INSERT puts it in the editor; each request
 * carries the session token. No request leaves the site; no page error.
 * Consent: with the cost not accepted, there is no button, no dialog and no
 * request (tests/support/ai-assist-dialog-harness.cjs).
 *
 * CONTROL: SS1733_SOURCE_ROOT=<dir> builds the site from another tree (a
 * `git archive` of eebbaaa99^, before the fix): it must FAIL there.
 *
 * FAILS without SNAPSMACK_MARIADB_BIN or node rather than skipping.
 *
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 */
declare(strict_types=1);

$root = dirname(__DIR__);
$src = rtrim(str_replace('\\', '/', (string)(getenv('SS1733_SOURCE_ROOT') ?: $root)), '/');
if (!is_file("$src/smack-post-solo.php")) { fwrite(STDERR, "FAIL: {$src} holds no smack-post-solo.php\n"); exit(1); }
$needs = array_filter(['pdo_mysql', 'mbstring', 'dom'], static fn(string $x): bool => !extension_loaded($x));
$flags = [];
foreach ($needs as $extension) array_push($flags, '-d', "extension={$extension}");
if ($needs && getenv('SNAPSMACK_SS1733_REEXEC') !== '1') {
    putenv('SNAPSMACK_SS1733_REEXEC=1');
    putenv('SNAPSMACK_SS1733_FLAGS=' . implode(' ', $flags));
    passthru(escapeshellarg(PHP_BINARY) . ' ' . implode(' ', $flags) . ' ' . escapeshellarg(__FILE__), $code);
    exit($code);
}
if ($needs) { fwrite(STDERR, 'FAIL: PHP lacks ' . implode(', ', $needs) . "\n"); exit(1); }
$flags = array_values(array_filter(explode(' ', (string)getenv('SNAPSMACK_SS1733_FLAGS'))));

$bin = (string)getenv('SNAPSMACK_MARIADB_BIN');
$exe = PHP_OS_FAMILY === 'Windows' ? '.exe' : '';
$tool = static fn(string $name): string => $bin . DIRECTORY_SEPARATOR . $name . $exe;
foreach (['mariadb-install-db', 'mariadbd', 'mariadb'] as $name) {
    if ($bin === '' || !is_file($tool($name))) {
        fwrite(STDERR, "FAIL: SNAPSMACK_MARIADB_BIN does not hold {$name}. This test does not skip.\n");
        exit(1);
    }
}
@exec('node --version 2>&1', $nodeOut, $nodeRc);
if ($nodeRc !== 0) { fwrite(STDERR, "FAIL: node is not on PATH; the browser half cannot run. This test does not skip.\n"); exit(1); }

$fails = [];
$check = static function (string $what, bool $ok, string $saw = '') use (&$fails): void {
    if (!$ok) $fails[] = $what;
    echo ($ok ? 'PASS ' : 'FAIL ') . $what . ($ok ? '' : "   [{$saw}]") . "\n";
};
$port = static function (): int {
    $s = stream_socket_server('tcp://127.0.0.1:0');
    $name = (string)stream_socket_get_name($s, false);
    fclose($s);
    return (int)substr($name, strrpos($name, ':') + 1);
};
$erase = static function (string $dir) use (&$erase): void {
    foreach (is_dir($dir) ? scandir($dir) : [] as $f) {
        if ($f === '.' || $f === '..') continue;
        is_dir("$dir/$f") ? $erase("$dir/$f") : @unlink("$dir/$f");
    }
    @rmdir($dir);
};

$work = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ss1733-' . bin2hex(random_bytes(4));
$site = "$work/site";
mkdir($work, 0777, true);
$null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
$db = $web = null;

try {
    // ── a real MariaDB with the canonical schema ─────────────────────────────
    $dbPort = $port();
    $secret = bin2hex(random_bytes(16));
    exec(escapeshellarg($tool('mariadb-install-db')) . ' --datadir=' . escapeshellarg("$work/db")
        . " --port={$dbPort} --password={$secret} --silent 2>&1", $out, $code);
    if ($code !== 0) throw new RuntimeException('database: ' . implode(' ', array_slice($out, -2)));
    $db = proc_open([$tool('mariadbd'), "--defaults-file=$work/db/my.ini", '--bind-address=127.0.0.1', "--port={$dbPort}"],
        [['file', $null, 'r'], ['file', "$work/db.log", 'w'], ['file', "$work/db.log", 'a']], $p);
    $pdo = null;
    for ($i = 0; $i < 100 && !$pdo; $i++) {
        try { $pdo = new PDO("mysql:host=127.0.0.1;port={$dbPort};charset=utf8mb4", 'root', $secret, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]); }
        catch (Throwable $e) { usleep(150000); }
    }
    if (!$pdo) throw new RuntimeException('the database never answered');
    $pdo->exec('CREATE DATABASE ss1733 CHARACTER SET utf8mb4');
    $load = proc_open([$tool('mariadb'), '-h127.0.0.1', "-P{$dbPort}", '-uroot', '--batch', 'ss1733'],
        [['file', "$src/database/schema/snapsmack_canonical.sql", 'r'], ['file', "$work/db.log", 'a'], ['file', "$work/db.log", 'a']],
        $p, null, ['MYSQL_PWD' => $secret] + getenv());
    if (proc_close($load) !== 0) throw new RuntimeException('the schema did not load');
    $pdo->exec('USE ss1733');
    $pdo->exec("INSERT INTO snap_users (id,username,password_hash,user_role) VALUES (9,'fixture','fixture','admin')");
    $q = $pdo->prepare('INSERT INTO snap_settings (setting_key,setting_val) VALUES (?,?) ON DUPLICATE KEY UPDATE setting_val=VALUES(setting_val)');

    // ── the site itself, a copy ──────────────────────────────────────────────
    $copy = static function (string $from, string $to) use (&$copy): void {
        @mkdir($to, 0777, true);
        foreach (scandir($from) as $f) {
            if ($f === '.' || $f === '..') continue;
            is_dir("$from/$f") ? $copy("$from/$f", "$to/$f") : copy("$from/$f", "$to/$f");
        }
    };
    foreach (['core', 'assets'] as $dir) $copy("$src/$dir", "$site/$dir");
    foreach (glob("$src/*.php") as $f) copy($f, "$site/" . basename($f));
    // The composer registers smack-sw.js (a root-level script) as its service worker.
    foreach (glob("$src/*.js") as $f) copy($f, "$site/" . basename($f));
    file_put_contents("$site/core/db.php", "<?php\nrequire_once __DIR__ . '/constants.php';\n\$pdo = new PDO('mysql:host=127.0.0.1;port={$dbPort};dbname=ss1733;charset=utf8mb4','root','{$secret}',"
        . "[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]);\n");
    // The owner, already signed in. Exists only in this throwaway copy.
    file_put_contents("$site/fixture-sign-in.php", "<?php\nrequire __DIR__ . '/core/session-store.php'; snap_use_private_session_store(); session_start();\n"
        . "\$_SESSION = ['user_login'=>'fixture','user_id'=>9,'user_role'=>'admin','csrf_token'=>str_repeat('a',64)]; echo 'in';\n");

    $webPort = $port();
    $base = "http://127.0.0.1:{$webPort}/";
    foreach (['site_url' => $base, 'site_name' => 'SS1733 FIXTURE', 'last_update_check' => '2099-01-01 00:00:00',
              // AI set up with a stand-in key. Opening the dialog sends nothing.
              'ai_cost_accepted' => '1', 'ai_provider' => 'gemini', 'ai_key_gemini' => 'fixture-not-a-real-key'] as $k => $v) $q->execute([$k, $v]);
    $web = proc_open(array_merge([PHP_BINARY], $flags, ['-d', 'display_errors=0', '-d', 'memory_limit=512M',
        '-S', "127.0.0.1:{$webPort}", '-t', $site]), [['file', $null, 'r'], ['file', "$work/web.log", 'w'], ['file', "$work/web.log", 'a']], $p, $site);
    for ($i = 0; $i < 80; $i++) { if ($s = @fsockopen('127.0.0.1', $webPort, $n, $e, 0.3)) { fclose($s); break; } usleep(150000); }

    // ── the composer at each supported width ─────────────────────────────────
    foreach ([1920, 1440, 1024] as $width) {
        $raw = (string)shell_exec('node ' . escapeshellarg("$root/tests/support/ai-assist-dialog-harness.cjs") . ' '
            . escapeshellarg($base) . ' ' . $width . ' 2>&1');
        $r = json_decode($raw, true);
        if (!is_array($r) || isset($r['error'])) throw new RuntimeException("the browser harness failed at {$width}: " . substr($raw, -400));
        $b = $r['before']; $o = $r['opened'] ?? []; $c = $r['closed'] ?? [];
        $check("{$width}: the composer shows the AI ASSIST button", $r['hasButton'] === true);
        $check("{$width}: on load the dialog is hidden", ($b['present'] ?? false) && $b['hidden'] === true && $b['display'] === 'none', json_encode($b));
        $check("{$width}: AI ASSIST opens it", ($o['hidden'] ?? true) === false && ($o['display'] ?? 'none') !== 'none', json_encode($o));
        $box = $o['box'] ?? ['left' => -1, 'top' => -1, 'width' => 0, 'height' => 0];
        $vw = $o['viewport']['width'] ?? 0; $vh = $o['viewport']['height'] ?? 0;
        $check("{$width}: the open dialog has a real size and sits inside the window",
            $box['width'] >= 200 && $box['height'] >= 100 && $box['left'] >= 0 && $box['top'] >= 0
            && $box['left'] + $box['width'] <= $vw && $box['top'] + $box['height'] <= $vh, json_encode($o));
        $check("{$width}: nothing covers it", ($o['onTop'] ?? false) === true, json_encode($o));
        $check("{$width}: the typing box has the cursor", ($o['focusInInput'] ?? false) === true, json_encode($o));
        $check("{$width}: its close button shuts it", ($c['hidden'] ?? false) === true && ($c['display'] ?? '') === 'none', json_encode($c));
        $sp = $r['spell'] ?? []; $ch = $r['chat'] ?? [];
        $check("{$width}: SP/GR shows the corrected text", ($sp['shown'] ?? null) === 'The corrected fixture sentence.', json_encode($sp));
        $check("{$width}: and its box is drawn at its own size, not unstyled", ($sp['minHeight'] ?? '') === '140px', json_encode($sp));
        $check("{$width}: REPLACE puts it in the editor and closes the box",
            ($sp['editor'] ?? '') === 'The corrected fixture sentence.' && ($sp['overlayGone'] ?? false) === true, json_encode($sp));
        $said = $ch['said'] ?? [];
        $check("{$width}: a chat message is shown, then the reply",
            count($said) === 2 && str_contains($said[0][0], 'ai-msg-user') && $said[0][1] === 'Make it shorter.'
            && str_contains($said[1][0], 'ai-msg-ai') && $said[1][1] === 'Fixture reply from the assistant.', json_encode($said));
        $check("{$width}: INSERT appears with the reply and puts it in the editor",
            ($ch['dumpShown'] ?? false) === true
            && ($ch['editor'] ?? '') === "The corrected fixture sentence.\n\nFixture reply from the assistant.", json_encode($ch));
        $modes = array_map(static fn($c) => $c['mode'], $r['aiCalls']);
        $check("{$width}: exactly one spellcheck and one chat request were made", $modes === ['spellcheck', 'chat'], json_encode($r['aiCalls']));
        $check("{$width}: both carried the session token", $r['aiCalls'] !== [] && !in_array(false, array_column($r['aiCalls'], 'token'), true), json_encode($r['aiCalls']));
        $check("{$width}: no request left the site", $r['foreign'] === [], json_encode($r['foreign']));
        $check("{$width}: no page error", $r['errors'] === [], json_encode($r['errors']));
    }

    // ── consent: AI stays off until the owner accepts the cost ───────────────
    $q->execute(['ai_cost_accepted', '0']);
    $raw = (string)shell_exec('node ' . escapeshellarg("$root/tests/support/ai-assist-dialog-harness.cjs") . ' '
        . escapeshellarg($base) . ' 1440 2>&1');
    $r = json_decode($raw, true);
    if (!is_array($r) || isset($r['error'])) throw new RuntimeException('the browser harness failed (cost not accepted): ' . substr($raw, -400));
    $check('cost not accepted: no AI ASSIST button and no dialog on the page',
        $r['hasButton'] === false && ($r['before']['present'] ?? true) === false, json_encode([$r['hasButton'], $r['before']]));
    $check('cost not accepted: no AI request is made', $r['aiCalls'] === [], json_encode($r['aiCalls']));
} catch (Throwable $e) {
    $check('the fixture ran to the end', false, $e->getMessage());
} finally {
    foreach ([$web, $db] as $process) if (is_resource($process)) { proc_terminate($process); proc_close($process); }
    usleep(300000);
    if (getenv('SNAPSMACK_KEEP_SS1733')) echo "kept {$work}\n"; else $erase($work);
}

echo ($fails ? 'FAIL' : 'PASS') . ': AI Assist opens, spellchecks, chats and inserts on the single-photo composer (SS-1733)'
    . ($fails ? ' -- ' . count($fails) . ' failed' : '') . "\n";
exit($fails ? 1 : 0);
// ===== SNAPSMACK EOF =====
