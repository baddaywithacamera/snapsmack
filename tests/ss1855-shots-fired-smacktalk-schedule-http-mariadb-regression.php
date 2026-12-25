<?php
declare(strict_types=1);

// SNAPSMACK_EOF_HEADER
// Last non-empty line must be: // ===== SNAPSMACK EOF =====

/**
 * SS-1855: SHOTS FIRED answered every SMACKTALK site with "HTTP 409". The
 * endpoint (smack-schedule.php) declared photo and carousel modes only, so
 * core/api-auth.php refused a SMACKTALK site before the endpoint ran, and the
 * client showed the bare status.
 *
 * tests/shots-fired-schedule-endpoint-regression.php runs the endpoint on
 * sqlite with authentication stubbed out. This test runs the whole path the
 * owner uses instead:
 *   - real MariaDB with the canonical schema, the engine the fleet runs;
 *   - a copy of the site served by a real `php -S`;
 *   - a real SYBU key checked by the real core/api-auth.php;
 *   - SHOTS FIRED's OWN client code (tools/shots-fired/schedule_client.py),
 *     run by Python against that server, moving a post the way the Qt window
 *     does: list, then reschedule(site, id, date, kind=post.kind);
 *   - the public SMACKTALK pages (STANLEY), to show a future-dated essay is
 *     not visible early and appears when its date passes.
 * It also runs the photoblog mode (images still reschedule) and a GRAMOFSMACK
 * site (still refused, now with a plain message instead of a bare status).
 *
 * CONTROL: set SNAPSMACK_SS1855_CONTROL_DIR to a folder holding the
 * pre-fix smack-schedule.php and schedule_client.py (git show
 * 7181e5d01^:<path>). They replace the current files in the scratch copy, and
 * the SMACKTALK checks must then FAIL.
 *
 * Needs SNAPSMACK_MARIADB_BIN (the durable fixture is
 * C:\snapsmack\fixtures\mariadb-11.4.14-winx64\bin) and a Python with
 * `requests` (SNAPSMACK_SHOTS_PYTHON, or the usual install). It does NOT skip.
 *
 * NOT CHECKED here: the admin editor saving a future date (the essay is seeded
 * as the editor stores it), Apache's rewrite rules, and the built SHOTS FIRED
 * executable.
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
$needed = PHP_OS_FAMILY === 'Windows'
    ? ['mariadb-install-db.exe', 'mariadbd.exe', 'mariadb.exe']
    : ['mariadb-install-db', 'mariadbd', 'mariadb'];
if ($binDir === '' || !is_dir($binDir)) {
    fwrite(STDERR, "FAIL: SNAPSMACK_MARIADB_BIN is not set to a MariaDB bin directory.\n"
        . "      This test does not skip. The durable fixture is\n"
        . "      C:\\snapsmack\\fixtures\\mariadb-11.4.14-winx64\\bin.\n");
    exit(1);
}
foreach ($needed as $exe) {
    if (!is_file($binDir . DIRECTORY_SEPARATOR . $exe)) {
        fwrite(STDERR, "FAIL: {$exe} is not in SNAPSMACK_MARIADB_BIN ({$binDir}).\n");
        exit(1);
    }
}
$binRaw = static fn (string $exe): string => $binDir . DIRECTORY_SEPARATOR . $exe;

// A Python that can import requests, which SHOTS FIRED's client needs.
$python = null;
$candidates = array_filter(array_merge(
    [(string)getenv('SNAPSMACK_SHOTS_PYTHON')],
    PHP_OS_FAMILY === 'Windows'
        ? [getenv('LOCALAPPDATA') . '\\Programs\\Python\\Python310\\python.exe', 'python', 'py']
        : ['python3', 'python']
));
foreach ($candidates as $candidate) {
    $out = []; $code = 1;
    exec(escapeshellarg($candidate) . ' -c "import requests" 2>&1', $out, $code);
    if ($code === 0) { $python = $candidate; break; }
}
if ($python === null) {
    fwrite(STDERR, "FAIL: no Python with `requests` was found to run SHOTS FIRED's client.\n"
        . "      Set SNAPSMACK_SHOTS_PYTHON. This test does not skip.\n");
    exit(1);
}

$controlDir = (string)getenv('SNAPSMACK_SS1855_CONTROL_DIR');
echo "SS-1855: SHOTS FIRED schedules SMACKTALK essays (real MariaDB, real php -S, real client)\n";
if ($controlDir !== '') echo "  CONTROL RUN: pre-fix files from {$controlDir}\n";
echo "\n";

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

$work    = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ss1855-' . bin2hex(random_bytes(4));
$dataDir = $work . DIRECTORY_SEPARATOR . 'mariadb';
$siteDir = $work . DIRECTORY_SEPARATOR . 'site';
$toolDir = $work . DIRECTORY_SEPARATOR . 'tools';
$dbLog   = $work . DIRECTORY_SEPARATOR . 'mariadb.log';
$webLog  = $work . DIRECTORY_SEPARATOR . 'php-server.log';
@mkdir($work, 0777, true);
$dbPort   = $freePort();
$webPort  = $freePort();
$password = bin2hex(random_bytes(16));
$nullIn   = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
$db = null; $web = null;

// Titles no file in the repository contains, so a page search cannot match by accident.
$tag         = bin2hex(random_bytes(4));
$futureTitle = "Essay due later {$tag}";
$pastTitle   = "Essay already out {$tag}";
$futureSlug  = "essay-due-later-{$tag}";
$future      = date('Y-m-d H:i:s', time() + 30 * 86400);
$later       = date('Y-m-d H:i:00', time() + 45 * 86400);

try {
    // --- database ---------------------------------------------------------------
    exec(escapeshellarg($binRaw($needed[0])) . ' --datadir=' . escapeshellarg($dataDir) . ' --port=' . $dbPort
        . ' --password=' . escapeshellarg($password) . ' --silent 2>&1', $out, $code);
    if ($code !== 0) throw new RuntimeException('install-db failed: ' . implode(' | ', array_slice($out, -3)));
    $pipes = [];
    $db = proc_open([$binRaw($needed[1]), '--defaults-file=' . $dataDir . DIRECTORY_SEPARATOR . 'my.ini',
                     '--bind-address=127.0.0.1', '--port=' . $dbPort],
                    [0 => ['file', $nullIn, 'r'], 1 => ['file', $dbLog, 'w'], 2 => ['file', $dbLog, 'a']], $pipes);
    if (!is_resource($db)) throw new RuntimeException('mariadbd did not start');
    $dsn = "mysql:host=127.0.0.1;port={$dbPort};charset=utf8mb4";
    $pdo = null;
    for ($i = 0; $i < 100 && $pdo === null; $i++) {
        try { $pdo = new PDO($dsn, 'root', $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]); }
        catch (Throwable $e) { usleep(150000); }
    }
    if ($pdo === null) throw new RuntimeException('mariadbd never answered; see ' . $dbLog);
    $pdo->exec('CREATE DATABASE site CHARACTER SET utf8mb4');
    $load = proc_open([$binRaw($needed[2]), '-h127.0.0.1', '-P' . $dbPort, '-uroot', '--batch', 'site'],
                      [0 => ['file', $root . '/database/schema/snapsmack_canonical.sql', 'r'],
                       1 => ['file', $dbLog, 'a'], 2 => ['file', $dbLog, 'a']],
                      $pipes, null, ['MYSQL_PWD' => $password] + getenv());
    $loadCode = 1;
    for ($i = 0; is_resource($load) && $i < 600; $i++) {
        $st = proc_get_status($load);
        if (!$st['running']) { $loadCode = (int)$st['exitcode']; break; }
        usleep(100000);
    }
    if (is_resource($load)) @proc_close($load);
    if ($loadCode !== 0) throw new RuntimeException('schema load failed; see ' . $dbLog);
    $pdo = new PDO($dsn . ';dbname=site', 'root', $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);

    $base = "http://127.0.0.1:{$webPort}/";
    $set = $pdo->prepare("INSERT INTO snap_settings (setting_key, setting_val) VALUES (?, ?)
                          ON DUPLICATE KEY UPDATE setting_val = VALUES(setting_val)");
    foreach ([
        'site_url' => $base, 'site_name' => 'SS-1855 fixture', 'active_skin' => 'stanley',
        'site_mode' => 'smacktalk', 'installed_at' => (string)time(),
    ] as $k => $v) { $set->execute([$k, $v]); }
    $pdo->exec("INSERT INTO snap_users (id, username, password_hash, user_role) VALUES (1, 'owner', 'x', 'admin')");

    // The SYBU key SHOTS FIRED inherits, stored the way Admin -> API Keys stores it.
    $apiKey = bin2hex(random_bytes(32));
    $pdo->prepare("INSERT INTO snap_ohsnap_keys (label, key_type, key_hash, key_prefix, is_active, user_id, expires_at)
                   VALUES ('SS-1855 fixture', 'sybu', ?, ?, 1, 1, ?)")
        ->execute([hash('sha256', $apiKey), substr($apiKey, 0, 8), date('Y-m-d H:i:s', time() + 7 * 86400)]);

    // Two essays as the SMACKTALK editor stores them: one already out, one future-dated.
    $essay = $pdo->prepare("INSERT INTO snap_posts (title, slug, post_type, status, created_at, content)
                            VALUES (?, ?, 'longform', 'published', ?, ?)");
    $essay->execute([$pastTitle, "essay-already-out-{$tag}", '2020-03-01 09:00:00', '<p>Out already.</p>']);
    $essay->execute([$futureTitle, $futureSlug, $future, '<p>Not yet.</p>']);
    $futureId = (int)$pdo->lastInsertId();
    // A future photo post (not an essay) in snap_posts, which must not be
    // reschedulable as an essay on a SMACKTALK site.
    $pdo->prepare("INSERT INTO snap_posts (id, title, slug, post_type, status, created_at)
                   VALUES (700, ?, ?, 'single', 'published', ?)")
        ->execute(["Photo post due later {$tag}", "photo-post-due-later-{$tag}", $future]);
    $photoPostId = 700;
    // A future photo for the photoblog run. Its id is kept clear of every
    // snap_posts id so a check on one table cannot pass by touching the other.
    $pdo->prepare("INSERT INTO snap_images (id, img_title, img_slug, img_date, img_file, img_status)
                   VALUES (900, ?, ?, ?, 'fixture.jpg', 'published')")
        ->execute(["Photo due later {$tag}", "photo-due-later-{$tag}", $future]);
    $imageId = 900;
    $read = static function (string $sql, array $args = []) use ($pdo): string {
        $s = $pdo->prepare($sql);
        $s->execute($args);
        return (string)$s->fetchColumn();
    };

    // --- site ---------------------------------------------------------------------
    @mkdir($siteDir, 0777, true);
    $copied = 0;
    foreach (glob($root . '/*.php') ?: [] as $f) { if (copy($f, $siteDir . '/' . basename($f))) $copied++; }
    foreach (['core', 'assets', 'skins/stanley'] as $d) {
        if (is_dir($root . '/' . $d)) $copied += $copyTree($root . '/' . $d, $siteDir . '/' . $d);
    }
    // The options core/sample.db.php gives every real site. Without
    // EMULATE_PREPARES=false, LIMIT ? binds as a quoted string, MariaDB
    // refuses it, and the SMACKTALK feed reads "No writing has been
    // published yet" for a reason no real site has.
    file_put_contents($siteDir . '/core/db.php',
        "<?php\nrequire_once __DIR__ . '/constants.php';\n\$pdo = new PDO('mysql:host=127.0.0.1;port={$dbPort};dbname=site;charset=utf8mb4','root','{$password}',"
        . "[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]);\n");
    file_put_contents($siteDir . '/router.php', <<<'PHP'
<?php
$path = (string)parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
if ($path !== '/' && is_file(__DIR__ . $path)) return false;
$_SERVER['THE_REQUEST'] = ($_SERVER['REQUEST_METHOD'] ?? 'GET') . ' ' . ($_SERVER['REQUEST_URI'] ?? '/') . ' HTTP/1.1';
$_GET['name'] = ltrim($path, '/');
$_SERVER['SCRIPT_FILENAME'] = __DIR__ . '/index.php';
require __DIR__ . '/index.php';
PHP);
    $check('control: the site was copied to a scratch web root', $copied > 200, (string)$copied . ' files');

    // SHOTS FIRED's client, copied with the shared module it imports.
    $copyTree($root . '/tools/shots-fired', $toolDir . '/shots-fired');
    $copyTree($root . '/tools/_shared', $toolDir . '/_shared');
    if ($controlDir !== '') {
        foreach (['smack-schedule.php' => $siteDir, 'schedule_client.py' => $toolDir . '/shots-fired'] as $f => $dest) {
            if (!is_file($controlDir . '/' . $f)) throw new RuntimeException("control file {$f} is missing from {$controlDir}");
            copy($controlDir . '/' . $f, $dest . '/' . $f);
        }
    }
    // The driver moves a post the way qt_main.py does: list, then
    // reschedule(site, post.snap_id, new_date, kind=post.kind). It passes kind
    // only when the client has it, so the pre-fix client runs unchanged. An
    // optional 7th argument names the kind outright, for a post not in the list.
    $driver = $work . '/drive_shots_fired.py';
    file_put_contents($driver, <<<'PY'
import datetime, inspect, json, sys
tool_dir, url, key, action = sys.argv[1:5]
sys.path.insert(0, tool_dir)
import schedule_client as c
from fleet import Site
site = Site("fixture", url, key)
listed = c.list_scheduled(site, 3650)
out = {"list_status": listed.status.value, "list_message": listed.message,
       "posts": [{"snap_id": p.snap_id, "title": p.title, "kind": getattr(p, "kind", None),
                  "img_date": p.img_date.strftime("%Y-%m-%d %H:%M:%S")} for p in listed.posts]}
if action == "move":
    snap_id, when = int(sys.argv[5]), datetime.datetime.strptime(sys.argv[6], "%Y-%m-%d %H:%M:%S")
    post = next((p for p in listed.posts if p.snap_id == snap_id), None)
    out["found_in_list"] = post is not None
    kwargs = {}
    if "kind" in inspect.signature(c.reschedule).parameters:
        if len(sys.argv) > 7:
            kwargs["kind"] = sys.argv[7]
        elif post is not None:
            kwargs["kind"] = post.kind
    moved = c.reschedule(site, snap_id, when, **kwargs)
    out["move_status"], out["move_message"] = moved.status.value, moved.message
print(json.dumps(out))
PY);
    $shots = static function (string $action, array $extra = []) use ($python, $toolDir, $driver, $base, $apiKey): array {
        $cmd = escapeshellarg($python) . ' ' . escapeshellarg($driver) . ' ' . escapeshellarg($toolDir . '/shots-fired')
             . ' ' . escapeshellarg($base) . ' ' . escapeshellarg($apiKey) . ' ' . escapeshellarg($action);
        foreach ($extra as $e) $cmd .= ' ' . escapeshellarg((string)$e);
        $raw = (string)shell_exec($cmd . ' 2>&1');
        $lines = array_values(array_filter(explode("\n", trim($raw)), 'strlen'));
        $json = json_decode((string)end($lines), true);
        return is_array($json) ? $json : ['raw' => $raw];
    };

    $web = proc_open([PHP_BINARY, '-d', 'extension=pdo_mysql', '-d', 'display_errors=1',
                      '-S', '127.0.0.1:' . $webPort, '-t', $siteDir, $siteDir . '/router.php'],
                     [0 => ['file', $nullIn, 'r'], 1 => ['file', $webLog, 'w'], 2 => ['file', $webLog, 'a']], $pipes);
    if (!is_resource($web)) throw new RuntimeException('php -S did not start');
    $up = false;
    for ($i = 0; $i < 80 && !$up; $i++) {
        $p = @fsockopen('127.0.0.1', $webPort, $e1, $e2, 0.3);
        if ($p) { fclose($p); $up = true; } else { usleep(150000); }
    }
    if (!$up) throw new RuntimeException('php -S never answered; see ' . $webLog);

    $get = static function (string $path) use ($base): array {
        $ctx = stream_context_create(['http' => ['method' => 'GET', 'follow_location' => 0,
            'timeout' => 30, 'ignore_errors' => true]]);
        $body = (string)@file_get_contents($base . ltrim($path, '/'), false, $ctx);
        $head = $http_response_header ?? [];
        $status = (isset($head[0]) && preg_match('#\s(\d{3})\s#', $head[0] . ' ', $m)) ? (int)$m[1] : 0;
        return [$status, $body];
    };
    $visible = static function () use ($get, $futureSlug, $futureTitle): array {
        [$single, $singleBody] = $get($futureSlug);
        [, $home] = $get('');
        return [$single, str_contains($singleBody, $futureTitle), str_contains($home, $futureTitle)];
    };

    // --- public pages before any scheduling call -------------------------------------
    [, $home] = $get('');
    $check('control: the SMACKTALK front page shows the essay that is already out',
           str_contains($home, $pastTitle), substr(strip_tags($home), 0, 200));
    [$single, $inSingle, $inHome] = $visible();
    $check('the future-dated essay is not public early (its address is 404, the front page does not list it)',
           $single === 404 && !$inSingle && !$inHome, "status {$single}, on page: " . var_export($inSingle, true) . ', on front: ' . var_export($inHome, true));

    // --- SMACKTALK through SHOTS FIRED's own client ----------------------------------
    $r = $shots('list');
    $check('SMACKTALK: SHOTS FIRED lists the site without an error (was "HTTP 409")',
           ($r['list_status'] ?? '') === 'ok', json_encode($r));
    $ids = array_column($r['posts'] ?? [], 'snap_id');
    $check('SMACKTALK: the list holds exactly the future essay, marked long-form',
           $ids === [$futureId] && ($r['posts'][0]['kind'] ?? '') === 'longform'
           && ($r['posts'][0]['title'] ?? '') === $futureTitle, json_encode($r['posts'] ?? null));

    $r = $shots('move', [$futureId, $later]);
    $check('SMACKTALK: moving the essay to a later date succeeds',
           ($r['move_status'] ?? '') === 'ok', json_encode($r));
    $stored = $read('SELECT created_at FROM snap_posts WHERE id = ?', [$futureId]);
    $check('SMACKTALK: the essay\'s publication date (snap_posts.created_at) holds the new date', $stored === $later, $stored);
    [$single, $inSingle, $inHome] = $visible();
    $check('SMACKTALK: after the move the essay is still not public early',
           $single === 404 && !$inSingle && !$inHome, "status {$single}");

    $r = $shots('move', [$futureId, '2021-01-01 09:00:00']);
    [$single, $inSingle, $inHome] = $visible();
    $check('SMACKTALK: moved to a date that has passed, the essay appears on its address and the front page',
           ($r['move_status'] ?? '') === 'ok' && $single === 200 && $inSingle && $inHome,
           'move ' . ($r['move_status'] ?? json_encode($r)) . ", status {$single}");
    $r = $shots('list');
    $check('SMACKTALK: a published essay is no longer in the schedule',
           ($r['list_status'] ?? '') === 'ok' && ($r['posts'] ?? null) === [], json_encode($r));
    // Put it back in the future for the next section.
    $pdo->prepare('UPDATE snap_posts SET created_at = ? WHERE id = ?')->execute([$future, $futureId]);

    // A post id that is not a published essay cannot be restamped.
    $r = $shots('move', [$photoPostId, $later, 'longform']);
    $check('SMACKTALK: a photo post is not reschedulable as an essay, and nothing changes',
           ($r['move_status'] ?? '') === 'not_deployed'
           && $read('SELECT created_at FROM snap_posts WHERE id = ?', [$photoPostId]) === $future
           && $read('SELECT created_at FROM snap_posts WHERE id = 1') === '2020-03-01 09:00:00',
           json_encode($r));
    $r = $shots('move', [$imageId, $later, 'longform']);
    $check('SMACKTALK: a photograph id is not reschedulable as an essay, and nothing changes',
           ($r['move_status'] ?? '') === 'not_deployed'
           && $read('SELECT img_date FROM snap_images WHERE id = ?', [$imageId]) === $future,
           json_encode($r));

    // --- photoblog: images still reschedule ------------------------------------------
    $set->execute(['site_mode', 'photoblog']);
    $r = $shots('list');
    $check('photoblog: the future photo is listed as an image',
           ($r['list_status'] ?? '') === 'ok' && array_column($r['posts'] ?? [], 'snap_id') === [$imageId]
           && in_array($r['posts'][0]['kind'] ?? 'image', ['image', null], true), json_encode($r));
    $r = $shots('move', [$imageId, $later]);
    $check('photoblog: moving the photo succeeds and restamps snap_images.img_date',
           ($r['move_status'] ?? '') === 'ok' && $read('SELECT img_date FROM snap_images WHERE id = ?', [$imageId]) === $later,
           json_encode($r));
    $check('photoblog: the essay was not touched by the photoblog run',
           $read('SELECT created_at FROM snap_posts WHERE id = ?', [$futureId]) === $future);

    // --- GRAMOFSMACK: still refused, with a plain message ----------------------------
    $set->execute(['site_mode', 'gramofsmack']);
    $r = $shots('list');
    $check('GRAMOFSMACK: scheduling is refused with a message naming the site type, not a bare status',
           ($r['list_status'] ?? '') === 'unsupported' && str_contains((string)($r['list_message'] ?? ''), 'gramofsmack'),
           json_encode($r));
    $check('GRAMOFSMACK: the refusal did not change the site type',
           $read("SELECT setting_val FROM snap_settings WHERE setting_key = 'site_mode'") === 'gramofsmack');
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
