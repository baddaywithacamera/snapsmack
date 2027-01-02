<?php
declare(strict_types=1);

// SNAPSMACK_EOF_HEADER
// Last non-empty line must be: // ===== SNAPSMACK EOF =====

/**
 * SS-2244. /Alice and /alice on one domain can be two owners. The list columns
 * ignore capitals, so the two must still be added, shown and removed apart.
 *
 * On real MariaDB, with each program's own schema:
 *   - the relay's own admin page, over HTTP: add, show, block and remove;
 *   - the challenge's pc_block(), and the lists the CMS relay reads;
 *   - entries saved before this change, which name a whole domain.
 * NOT COVERED: the sign-in around the two fleet-join inserts in
 * core/multisite-api.php and core/fediverse-admin-shared.php.
 *
 * Needs SNAPSMACK_MARIADB_BIN. It does NOT skip: without the fixture it FAILS.
 */

$root = dirname(__DIR__);
if (!in_array('mysql', PDO::getAvailableDrivers(), true)) {
    if (getenv('SNAPSMACK_PDO_MYSQL_REEXEC') === '1') { fwrite(STDERR, "FAIL: pdo_mysql is not available.\n"); exit(1); }
    putenv('SNAPSMACK_PDO_MYSQL_REEXEC=1');
    $code = 0;
    passthru(escapeshellarg(PHP_BINARY) . ' -d extension=pdo_mysql ' . escapeshellarg(__FILE__), $code);
    exit($code);
}
$windows = PHP_OS_FAMILY === 'Windows';
$binDir = (string)getenv('SNAPSMACK_MARIADB_BIN');
$exe = static fn(string $name): string => $binDir . DIRECTORY_SEPARATOR . $name . ($windows ? '.exe' : '');
foreach (['mariadb-install-db', 'mariadbd', 'mariadb'] as $name) {
    if (!is_file($exe($name))) { fwrite(STDERR, "FAIL: {$name} is not in SNAPSMACK_MARIADB_BIN ({$binDir}). This test does not skip.\n"); exit(1); }
}

$fails = 0;
$check = static function (string $what, bool $ok, string $saw = '') use (&$fails): void {
    echo ($ok ? '  PASS  ' : '  FAIL  ') . $what . ($ok || $saw === '' ? '' : "\n          saw: {$saw}") . "\n";
    if (!$ok) $fails++;
};
$rmtree = static function (string $path): void {
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $item) {
        $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
    }
    @rmdir($path);
};
$freePort = static function (): int {
    $sock = stream_socket_server('tcp://127.0.0.1:0');
    $name = (string)stream_socket_get_name($sock, false);
    fclose($sock);
    return (int)substr($name, strrpos($name, ':') + 1);
};
function pc_set_participant_state(PDO $pdo, array $settings, string $actor, string $state): void { $GLOBALS['withdrawn'][] = $actor; }
/** One function out of a file that cannot be loaded whole here. */
$lift = static function (string $file, string ...$names) use ($root): void {
    $src = str_replace("\r\n", "\n", (string)file_get_contents("{$root}/{$file}"));
    foreach ($names as $name) {
        if (!preg_match("/^function {$name}\\(.*?^\\}/ms", $src, $m)) { echo "FAIL: {$name} is not in {$file}\n"; exit(1); }
        eval($m[0]);
    }
};

$work = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ss2244-' . bin2hex(random_bytes(4));
mkdir($work, 0700, true);
$dataDir = $work . DIRECTORY_SEPARATOR . 'mariadb';
$port = $freePort();
$password = bin2hex(random_bytes(16));
$null = $windows ? 'NUL' : '/dev/null';
$db = $web = null;
$Alice = 'https://shared.example/Alice/ap/actor';
$alice = 'https://shared.example/alice/ap/actor';
$bob = 'https://shared.example/bob/ap/actor';

try {
    exec(escapeshellarg($exe('mariadb-install-db')) . ' --datadir=' . escapeshellarg($dataDir) . ' --port=' . $port
        . ' --password=' . escapeshellarg($password) . ' --silent 2>&1', $out, $code);
    if ($code !== 0) throw new RuntimeException('install-db failed: ' . implode(' | ', array_slice($out, -3)));
    $log = $work . DIRECTORY_SEPARATOR . 'mariadb.log';
    $db = proc_open([$exe('mariadbd'), '--defaults-file=' . $dataDir . DIRECTORY_SEPARATOR . 'my.ini', '--bind-address=127.0.0.1', '--port=' . $port],
        [0 => ['file', $null, 'r'], 1 => ['file', $log, 'w'], 2 => ['file', $log, 'a']], $pipes);
    $admin = null;
    $options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC];
    for ($i = 0; $i < 100 && $admin === null; $i++) {
        try { $admin = new PDO("mysql:host=127.0.0.1;port={$port};charset=utf8mb4", 'root', $password, $options); } catch (Throwable $e) { usleep(150000); }
    }
    if ($admin === null) throw new RuntimeException('mariadbd never answered');
    $open = static function (string $name, string $schema) use ($admin, $exe, $port, $password, $options): PDO {
        $admin->exec("CREATE DATABASE {$name} CHARACTER SET utf8mb4");
        $p = proc_open([$exe('mariadb'), '-h', '127.0.0.1', '-P', (string)$port, '-u', 'root', $name],
            [0 => ['file', $schema, 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $lp, null, array_merge(getenv(), ['MYSQL_PWD' => $password]));
        $msg = stream_get_contents($lp[1]) . stream_get_contents($lp[2]);
        if (proc_close($p) !== 0) throw new RuntimeException("{$schema} did not load: " . trim($msg));
        return new PDO("mysql:host=127.0.0.1;port={$port};charset=utf8mb4;dbname={$name}", 'root', $password, $options);
    };

    // ── The relay's own admin page ──────────────────────────────────────────
    $relay = $open('relay', $root . '/projects/photoblogs-relay/schema.sql');
    $site = $work . DIRECTORY_SEPARATOR . 'relay';
    foreach (['', '/lib', '/public'] as $dir) {
        mkdir($site . $dir, 0700);
        foreach (glob($root . '/projects/photoblogs-relay' . $dir . '/*.{php,sql}', GLOB_BRACE) as $file) copy($file, $site . $dir . '/' . basename($file));
    }
    $token = bin2hex(random_bytes(16));
    file_put_contents($site . '/config.php', '<?php return ' . var_export(['db_host' => "127.0.0.1;port={$port}", 'db_name' => 'relay',
        'db_user' => 'root', 'db_pass' => $password, 'domain' => 'relay.example', 'admin_token' => $token], true) . ';');
    foreach ([$Alice, $alice, $bob] as $i => $actor) {
        $relay->prepare("INSERT INTO relay_subscribers (actor_url, inbox_url, domain, state) VALUES (?, ?, 'shared.example', 'active')")
            ->execute([$i === 0 ? $actor . '?1' : $actor, "https://shared.example/inbox{$i}"]);
    }
    $webPort = $freePort();
    $web = proc_open([PHP_BINARY, '-d', 'extension=pdo_mysql', '-S', "127.0.0.1:{$webPort}", '-t', $site . '/public'],
        [0 => ['file', $null, 'r'], 1 => ['file', $work . '/web.log', 'w'], 2 => ['file', $work . '/web.log', 'a']], $wp);
    $page = static function (array $post = []) use ($webPort, $token): string {
        for ($i = 0; $i < 60; $i++) {
            $html = @file_get_contents("http://127.0.0.1:{$webPort}/admin.php", false, stream_context_create(['http' => ['method' => 'POST', 'ignore_errors' => true,
                'header' => "Content-Type: application/x-www-form-urlencoded\r\n", 'content' => http_build_query($post + ['token' => $token])]]));
            if ($html !== false) return $html;
            usleep(100000);
        }
        throw new RuntimeException('the relay page never answered');
    };
    $page();
    /** The value the page's own remove button for this entry would send. */
    $button = static function (string $html, string $do, string $shown): string {
        foreach (preg_split('/<tr>/', $html) as $row) {
            if (str_contains($row, "<td>{$shown}</td>") && preg_match('/name="do" value="' . $do . '"><input type="hidden" name="domain" value="([^"]*)"/', $row, $m)) return html_entity_decode($m[1]);
        }
        return '';
    };
    foreach (['relay_blocklist' => ['block', 'unblock'], 'relay_allowlist' => ['allow_add', 'allow_remove']] as $table => [$add, $remove]) {
        $rows = static fn(): array => $relay->query("SELECT domain FROM {$table} ORDER BY domain")->fetchAll(PDO::FETCH_COLUMN);
        $relay->exec("INSERT INTO {$table} (domain) VALUES ('Older.Example')");
        $page(['do' => $add, 'domain' => 'shared.example/Alice']);
        $html = $page(['do' => $add, 'domain' => 'shared.example/alice']);
        $check("{$table}: both owners are stored", count($rows()) === 3, implode(' ', $rows()));
        $check("{$table}: both are shown as typed", $button($html, $remove, 'shared.example/Alice') !== '' && $button($html, $remove, 'shared.example/alice') !== '');
        $page(['do' => $add, 'domain' => 'shared.example/Alice']);
        $check("{$table}: adding one again adds nothing", count($rows()) === 3, implode(' ', $rows()));
        $html = $page(['do' => $remove, 'domain' => $button($html, $remove, 'shared.example/alice')]);
        $check("{$table}: removing alice leaves Alice", $button($html, $remove, 'shared.example/Alice') !== '' && $button($html, $remove, 'shared.example/alice') === '', implode(' ', $rows()));
        $html = $page(['do' => $remove, 'domain' => $button($html, $remove, 'shared.example/Alice')]);
        $check("{$table}: and then Alice can go", $rows() === ['Older.Example'], implode(' ', $rows()));
        $page(['do' => $remove, 'domain' => $button($html, $remove, 'older.example')]);
        $check("{$table}: an older domain entry is shown and can be removed", $rows() === [], implode(' ', $rows()));
    }
    $relay->exec("UPDATE relay_subscribers SET state = 'active'");
    $relay->exec("UPDATE relay_subscribers SET actor_url = 'https://shared.example/Carol/ap/actor' WHERE id = 1");
    $page(['do' => 'block', 'domain' => 'shared.example/Carol']);
    $states = $relay->query('SELECT state FROM relay_subscribers ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);
    $check('blocking a folder with a capital blocks that member only', $states === ['blocked', 'active', 'active'], implode(' ', $states));

    // ── The CMS: the challenge, and the lists its relay reads ───────────────
    $cms = $open('cms', $root . '/database/schema/snapsmack_canonical.sql');
    require_once $root . '/core/site-list.php';
    $lift('core/photochallenge.php', 'pc_is_blocked', 'pc_block');
    $lift('core/smackcast-relay.php', 'sc_relay_list_covers');
    $check('pc_block answers with the address as typed', pc_block($cms, [], 'domain', 'shared.example/Alice', 'one') === 'shared.example/Alice');
    $check('the challenge blocks Alice, not alice', pc_is_blocked($cms, $Alice) && !pc_is_blocked($cms, $alice));
    pc_block($cms, [], 'domain', 'shared.example/alice', 'two');
    $check('both are stored, each with its own reason', $cms->query('SELECT reason FROM pc_blocklist ORDER BY reason')->fetchAll(PDO::FETCH_COLUMN) === ['one', 'two']);
    $check('both are blocked, bob is not', pc_is_blocked($cms, $Alice) && pc_is_blocked($cms, $alice) && !pc_is_blocked($cms, $bob));
    foreach (['snap_relay_allowlist', 'snap_relay_blocklist'] as $table) {
        $put = $cms->prepare("INSERT IGNORE INTO {$table} (domain) VALUES (?)");
        $put->execute([snap_site_list_stored(snap_site_list_entry('https://shared.example/Alice/'))]);
        $check("{$table}: Alice only", sc_relay_list_covers($cms, $table, $Alice) && !sc_relay_list_covers($cms, $table, $alice));
        $put->execute([snap_site_list_stored(snap_site_list_entry('https://shared.example/alice/'))]);
        $check("{$table}: then both", sc_relay_list_covers($cms, $table, $Alice) && sc_relay_list_covers($cms, $table, $alice) && !sc_relay_list_covers($cms, $table, $bob));
        $cms->exec("DELETE FROM {$table}");
        $put->execute(['Shared.Example']);
        $check("{$table}: an older domain entry still means everybody there", sc_relay_list_covers($cms, $table, $Alice) && sc_relay_list_covers($cms, $table, $bob));
    }
    // The challenge's list tells entries apart by their first 190 characters.
    $cms->exec('DELETE FROM pc_blocklist');
    $long = static fn(string $end): string => str_pad('shared.example/', 189 - strlen($end), 'a') . $end;
    $check('two addresses that differ at character 189 are both saved', pc_block($cms, [], 'domain', $long('b')) !== '' && pc_block($cms, [], 'domain', $long('c')) !== ''
        && (int)$cms->query('SELECT COUNT(*) FROM pc_blocklist')->fetchColumn() === 2);
    $check('one character more is refused, and nothing is saved', pc_block($cms, [], 'domain', $long('b') . 'x') === '' && pc_block($cms, [], 'domain', 'shared.example/' . str_repeat('A', 60)) === ''
        && (int)$cms->query('SELECT COUNT(*) FROM pc_blocklist')->fetchColumn() === 2);
    $cms->prepare("INSERT INTO pc_blocklist (kind, value) VALUES ('domain', ?)")->execute(['shared.example/' . str_repeat('z', 200)]);
    $check('a longer entry saved before this still works', pc_is_blocked($cms, 'https://shared.example/' . str_repeat('z', 200) . '/ap/actor') && !pc_is_blocked($cms, $bob));
    // An older, longer entry, and then a new one that is the start of it.
    $cms->exec('DELETE FROM pc_blocklist');
    $older = $long('b') . 'bbbbbbbb';
    $cms->prepare("INSERT INTO pc_blocklist (kind, value, reason) VALUES ('domain', ?, 'older')")->execute([$older]);
    $check('the first 190 characters of an older entry are refused', pc_block($cms, [], 'domain', substr($older, 0, 190), 'new') === '');
    $check('the first 189 are saved and block their own site', pc_block($cms, [], 'domain', substr($older, 0, 189), 'new') !== ''
        && pc_is_blocked($cms, 'https://' . substr($older, 0, 189) . '/ap/actor'));
    $check('the older entry keeps its note and still blocks', $cms->query('SELECT reason FROM pc_blocklist ORDER BY LENGTH(value) DESC')->fetchAll(PDO::FETCH_COLUMN) === ['older', 'new']
        && pc_is_blocked($cms, "https://{$older}/ap/actor"));
    foreach (['block' => 'relay_blocklist', 'allow_add' => 'relay_allowlist'] as $do => $table) {
        $count = static fn(): int => (int)$relay->query("SELECT COUNT(*) FROM {$table}")->fetchColumn();
        $before = $count();
        $check("{$table}: the relay page refuses one too long and says so", str_contains($page(['do' => $do, 'domain' => $long('b') . 'x']), 'too long to save') && $count() === $before);
    }
} catch (Throwable $e) {
    $check('the test ran to the end', false, $e->getMessage() . ' line ' . $e->getLine());
} finally {
    if (is_resource($web)) { proc_terminate($web); proc_close($web); }
    if (isset($admin) && $admin) { try { $admin->exec('SHUTDOWN'); } catch (Throwable $e) {} }
    $admin = $relay = $cms = null;
    if (is_resource($db)) proc_close($db);
    if (is_dir($work)) $rmtree($work);
}
echo ($fails ? "FAIL: {$fails} check(s)" : 'PASS: two owners whose folders differ only in capitals are kept apart') . "\n";
exit($fails ? 1 : 0);
// ===== SNAPSMACK EOF =====
