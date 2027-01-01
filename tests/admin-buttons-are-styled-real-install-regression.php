<?php
/**
 * SS-2188. Every visible button on every admin page is styled by the admin
 * stylesheets, at 1920, 1440 and 1024, including buttons built by JavaScript.
 *
 * Owner report, 27 Dec 2026: admin buttons keep appearing unstyled. A plain
 * <button> with no class gets only the base rule in
 * admin-theme-geometry-master.css (font and shape), so it is drawn with the
 * browser's own grey face and padding. Source found two ("+ NEW MOSAIC",
 * "Use skin default"); this checks every page in a real browser instead of
 * trusting a source scan (tests/support/admin-unstyled-buttons-harness.cjs).
 *
 * The pages are FOUND, not listed: every top-level smack-*.php that includes
 * core/admin-header.php, so a new admin page is covered the day it is added.
 * The active skin is NEW HORIZON, whose colour options draw "Use skin default".
 *
 * CONTROL: SS2188_SOURCE_ROOT=<dir> builds the site from another tree (a
 * `git archive` of 547c29feb, before this fix): it must FAIL there.
 *
 * FAILS without SNAPSMACK_MARIADB_BIN or node rather than skipping.
 *
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 */
declare(strict_types=1);

$root = dirname(__DIR__);
$src = rtrim(str_replace('\\', '/', (string)(getenv('SS2188_SOURCE_ROOT') ?: $root)), '/');
if (!is_file("$src/smack-mosaics.php")) { fwrite(STDERR, "FAIL: {$src} holds no smack-mosaics.php\n"); exit(1); }
$needs = array_filter(['pdo_mysql', 'mbstring', 'dom'], static fn(string $x): bool => !extension_loaded($x));
$flags = [];
foreach ($needs as $extension) array_push($flags, '-d', "extension={$extension}");
if ($needs && getenv('SNAPSMACK_SS2188_REEXEC') !== '1') {
    putenv('SNAPSMACK_SS2188_REEXEC=1');
    putenv('SNAPSMACK_SS2188_FLAGS=' . implode(' ', $flags));
    passthru(escapeshellarg(PHP_BINARY) . ' ' . implode(' ', $flags) . ' ' . escapeshellarg(__FILE__), $code);
    exit($code);
}
if ($needs) { fwrite(STDERR, 'FAIL: PHP lacks ' . implode(', ', $needs) . "\n"); exit(1); }
$flags = array_values(array_filter(explode(' ', (string)getenv('SNAPSMACK_SS2188_FLAGS'))));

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

$work = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ss2188-' . bin2hex(random_bytes(4));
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
    $pdo->exec('CREATE DATABASE ss2188 CHARACTER SET utf8mb4');
    $load = proc_open([$tool('mariadb'), '-h127.0.0.1', "-P{$dbPort}", '-uroot', '--batch', 'ss2188'],
        [['file', "$src/database/schema/snapsmack_canonical.sql", 'r'], ['file', "$work/db.log", 'a'], ['file', "$work/db.log", 'a']],
        $p, null, ['MYSQL_PWD' => $secret] + getenv());
    if (proc_close($load) !== 0) throw new RuntimeException('the schema did not load');
    $pdo->exec('USE ss2188');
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
    foreach (['core', 'assets', 'skins'] as $dir) $copy("$src/$dir", "$site/$dir");
    foreach (glob("$src/*.php") as $f) copy($f, "$site/" . basename($f));
    foreach (glob("$src/*.js") as $f) copy($f, "$site/" . basename($f));
    // Opening the forum page registers a site that has no key. Without this, every
    // run added a throwaway site to the real forum.
    $live = "'https://snapsmack.ca/api/forum'";
    $forum = (string)file_get_contents("$site/smack-forum.php");
    if (substr_count($forum, $live) !== 1) throw new RuntimeException('the forum address moved; this test must not reach the live forum');
    file_put_contents("$site/smack-forum.php", str_replace($live, "'http://127.0.0.1:9/api/forum'", $forum));
    file_put_contents("$site/core/db.php", "<?php\nrequire_once __DIR__ . '/constants.php';\n\$pdo = new PDO('mysql:host=127.0.0.1;port={$dbPort};dbname=ss2188;charset=utf8mb4','root','{$secret}',"
        . "[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]);\n");
    // The owner, already signed in. Exists only in this throwaway copy.
    file_put_contents("$site/fixture-sign-in.php", "<?php\nrequire __DIR__ . '/core/session-store.php'; snap_use_private_session_store(); session_start();\n"
        . "\$_SESSION = ['user_login'=>'fixture','user_id'=>9,'user_role'=>'admin','csrf_token'=>str_repeat('a',64)]; echo 'in';\n");

    $webPort = $port();
    $base = "http://127.0.0.1:{$webPort}/";
    foreach (['site_url' => $base, 'site_name' => 'SS2188 FIXTURE', 'last_update_check' => '2099-01-01 00:00:00', 'active_skin' => 'new-horizon'] as $k => $v) $q->execute([$k, $v]);
    $web = proc_open(array_merge([PHP_BINARY], $flags, ['-d', 'display_errors=0', '-d', 'memory_limit=512M',
        '-S', "127.0.0.1:{$webPort}", '-t', $site]), [['file', $null, 'r'], ['file', "$work/web.log", 'w'], ['file', "$work/web.log", 'a']], $p, $site);
    for ($i = 0; $i < 80; $i++) { if ($s = @fsockopen('127.0.0.1', $webPort, $n, $e, 0.3)) { fclose($s); break; } usleep(150000); }

    // ── every admin page, every width ────────────────────────────────────────
    $pages = [];
    foreach (glob("$src/smack-*.php") as $f) {
        if (str_contains((string)file_get_contents($f), "admin-header.php")) $pages[] = basename($f);
    }
    sort($pages);
    if (getenv('SS2188_PAGES')) $pages = explode(',', (string)getenv('SS2188_PAGES'));   // debugging one page
    $check('at least 60 admin pages were found to sweep', count($pages) >= 60, (string)count($pages));
    $raw = (string)shell_exec('node ' . escapeshellarg("$root/tests/support/admin-unstyled-buttons-harness.cjs") . ' '
        . escapeshellarg($base) . ' 1920,1440,1024 ' . escapeshellarg(implode(',', $pages)) . ' 2>&1');
    $r = json_decode($raw, true);
    if (!is_array($r) || $r['errors'] !== []) throw new RuntimeException('the browser harness failed: ' . substr($raw, -600));
    $ref = $r['reference'];
    $check('the browser reference button has its default padding', ($ref['padL'] ?? '') !== '' && ($ref['padL'] ?? '') !== '0px', json_encode($ref));

    $loaded = 0; $buttons = 0; $bad = []; $broken = [];
    foreach ($r['results'] as $e) {
        if (isset($e['error']) || $e['status'] >= 500) { $broken[] = "{$e['page']}@{$e['width']}: " . ($e['error'] ?? "HTTP {$e['status']}"); continue; }
        $loaded++;
        $buttons += $e['buttons'];
        foreach ($e['unstyled'] as $u) {
            $bad["{$e['page']} | {$u['text']} | class=\"{$u['cls']}\""][] = $e['width'];
        }
    }
    echo "      swept " . count($pages) . " pages x 3 widths: {$loaded} loads, {$buttons} visible buttons\n";
    foreach ($bad as $what => $widths) echo "      UNSTYLED {$what} at " . implode('/', $widths) . "\n";
    foreach ($broken as $b) echo "      DID NOT LOAD {$b}\n";
    if (getenv('SS2188_DEBUG')) echo json_encode(array_map(static fn($e) => [$e['page'], $e['width'], $e['classless'] ?? []], $r['results']), JSON_PRETTY_PRINT), "\n";
    $check('every admin page loaded at every width', $broken === [], implode('; ', array_slice($broken, 0, 5)));
    $check('the sweep saw buttons to judge', $buttons >= 200, (string)$buttons);
    $check('no visible admin button is left with the browser\'s own default padding', $bad === [], count($bad) . ' unstyled');
    $mosaic = array_filter(array_keys($bad), static fn($k) => str_contains($k, '+ NEW MOSAIC'));
    $check('"+ NEW MOSAIC" on the mosaics page is styled', $mosaic === [], implode('; ', $mosaic));
} catch (Throwable $e) {
    $check('the fixture ran to the end', false, $e->getMessage());
} finally {
    foreach ([$web, $db] as $process) if (is_resource($process)) { proc_terminate($process); proc_close($process); }
    usleep(300000);
    if (getenv('SNAPSMACK_KEEP_SS2188')) echo "kept {$work}\n"; else $erase($work);
}

echo ($fails ? 'FAIL' : 'PASS') . ': every visible admin button is styled (SS-2188)'
    . ($fails ? ' -- ' . count($fails) . ' failed' : '') . "\n";
exit($fails ? 1 : 0);
// ===== SNAPSMACK EOF =====
