<?php
/**
 * SS-1606. Albums imported from Flickr showed web page codes and link tags in
 * their descriptions, on the admin album list and on the public album index.
 *
 * Builds a real site on a real MariaDB and reads both pages.
 * FAILS without SNAPSMACK_MARIADB_BIN rather than skipping.
 *
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 */
declare(strict_types=1);

$root = dirname(__DIR__);
$needs = array_filter(['pdo_mysql', 'gd', 'curl', 'mbstring', 'dom', 'fileinfo', 'exif'], static fn(string $x): bool => !extension_loaded($x));
$flags = [];
foreach ($needs as $extension) array_push($flags, '-d', "extension={$extension}");
if ($needs && getenv('SNAPSMACK_ALBUMTEXT_REEXEC') !== '1') {
    putenv('SNAPSMACK_ALBUMTEXT_REEXEC=1');
    putenv('SNAPSMACK_ALBUMTEXT_FLAGS=' . implode(' ', $flags));
    passthru(escapeshellarg(PHP_BINARY) . ' ' . implode(' ', $flags) . ' ' . escapeshellarg(__FILE__), $code);
    exit($code);
}
if ($needs) { fwrite(STDERR, 'FAIL: PHP lacks ' . implode(', ', $needs) . "\n"); exit(1); }
$flags = array_values(array_filter(explode(' ', (string)getenv('SNAPSMACK_ALBUMTEXT_FLAGS'))));

$bin = (string)getenv('SNAPSMACK_MARIADB_BIN');
$exe = PHP_OS_FAMILY === 'Windows' ? '.exe' : '';
$tool = static fn(string $name): string => $bin . DIRECTORY_SEPARATOR . $name . $exe;
foreach (['mariadb-install-db', 'mariadbd', 'mariadb'] as $name) {
    if ($bin === '' || !is_file($tool($name))) {
        fwrite(STDERR, "FAIL: SNAPSMACK_MARIADB_BIN does not hold {$name}. This test does not skip.\n");
        exit(1);
    }
}

$fails = [];
$checks = 0;
$check = static function (string $what, bool $ok, string $saw = '') use (&$fails, &$checks): void {
    $checks++;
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

$work = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'albumtext-' . bin2hex(random_bytes(4));
$site = "$work/site";
mkdir("$work/sessions", 0777, true);
$null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
$db = $web = null;

try {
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
    $pdo->exec('CREATE DATABASE albumtext CHARACTER SET utf8mb4');
    $load = proc_open([$tool('mariadb'), '-h127.0.0.1', "-P{$dbPort}", '-uroot', '--batch', 'albumtext'],
        [['file', "$root/database/schema/snapsmack_canonical.sql", 'r'], ['file', "$work/db.log", 'a'], ['file', "$work/db.log", 'a']],
        $p, null, ['MYSQL_PWD' => $secret] + getenv());
    if (proc_close($load) !== 0) throw new RuntimeException('the schema did not load');
    $pdo->exec('USE albumtext');
    $pdo->exec("INSERT INTO snap_users (id,username,password_hash,user_role) VALUES (9,'fixture','fixture','admin')");
    $set = static function (array $values) use ($pdo): void {
        $q = $pdo->prepare('INSERT INTO snap_settings (setting_key,setting_val) VALUES (?,?) ON DUPLICATE KEY UPDATE setting_val=VALUES(setting_val)');
        foreach ($values as $k => $v) $q->execute([$k, $v]);
    };
    $copy = static function (string $from, string $to) use (&$copy): void {
        @mkdir($to, 0777, true);
        foreach (scandir($from) as $f) {
            if ($f === '.' || $f === '..') continue;
            is_dir("$from/$f") ? $copy("$from/$f", "$to/$f") : copy("$from/$f", "$to/$f");
        }
    };
    foreach (['core', 'skins', 'assets'] as $dir) $copy("$root/$dir", "$site/$dir");
    foreach (array_merge(glob("$root/*.php"), glob("$root/*.js")) as $f) copy($f, "$site/" . basename($f));
    file_put_contents("$site/core/db.php", "<?php\nrequire_once __DIR__ . '/constants.php';\n\$pdo = new PDO('mysql:host=127.0.0.1;port={$dbPort};dbname=albumtext;charset=utf8mb4','root','{$secret}',"
        . "[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]);\n");
    file_put_contents("$site/fixture-sign-in.php", "<?php\nrequire __DIR__ . '/core/session-store.php'; snap_use_private_session_store(); session_start();\n"
        . "\$_SESSION = ['user_login'=>'fixture','user_id'=>9,'user_role'=>'admin','csrf_token'=>str_repeat('a',64),'user_ui_mode'=>'pimpmobile']; echo 'in';\n");
    file_put_contents("$site/fixture-router.php", <<<'ROUTER'
<?php
$path = (string)parse_url((string)$_SERVER['REQUEST_URI'], PHP_URL_PATH);
if ($path !== '/' && is_file(__DIR__ . $path)) return false;
chdir(__DIR__);
if (preg_match('#^/([a-zA-Z0-9_-]+)/?$#', $path, $m)) $_GET['name'] = $m[1];
$_SERVER['SCRIPT_NAME'] = $_SERVER['PHP_SELF'] = '/index.php';
$_SERVER['SCRIPT_FILENAME'] = __DIR__ . '/index.php';
require __DIR__ . '/index.php';
return true;
ROUTER);

    $webPort = $port();
    $base = "http://127.0.0.1:{$webPort}/";
    $set(['site_url' => $base, 'site_name' => 'ALBUM FIXTURE', 'page_cache_enabled' => '0', 'active_skin' => 'tilez', 'site_mode' => 'smacktalk']);
    $web = proc_open(array_merge([PHP_BINARY], $flags, ['-d', 'display_errors=0', '-d', 'memory_limit=512M', '-d', 'upload_max_filesize=64M', '-d', 'post_max_size=64M',
        '-S', "127.0.0.1:{$webPort}", '-t', $site, "$site/fixture-router.php"]), [['file', $null, 'r'], ['file', "$work/web.log", 'w'], ['file', "$work/web.log", 'a']], $p, $site);
    for ($i = 0; $i < 80; $i++) { if ($s = @fsockopen('127.0.0.1', $webPort, $n, $e, 0.3)) { fclose($s); break; } usleep(150000); }

    $send = static function (string $path, $body = null) use ($base, $work): array {
        $c = curl_init($base . $path);
        curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 90, CURLOPT_FOLLOWLOCATION => true, CURLOPT_PROXY => '',
            CURLOPT_COOKIEJAR => "$work/cookies", CURLOPT_COOKIEFILE => "$work/cookies"]
            + ($body !== null ? [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body] : []));
        $out = (string)curl_exec($c);
        $status = (int)curl_getinfo($c, CURLINFO_RESPONSE_CODE);
        unset($c);
        return [$status, $out];
    };
    if (!str_contains($send('fixture-sign-in.php')[1], 'in')) throw new RuntimeException('could not sign in');

    // stored description => the words a visitor should read
    $said = [
        'Encoded'  => ['Bob &quot;Red&quot; Smith &amp; sons, it&#039;s here', 'Bob "Red" Smith & sons, it\'s here'],
        'Linked'   => ['More at <a href="https://example.test/x?a=1&amp;b=2" rel="nofollow">my page</a>.', 'More at my page.'],
        'Twice'    => ['See &lt;a href=&quot;https://example.test/&quot;&gt;this one&lt;/a&gt;', 'See this one'],
        'Script'   => ['&lt;script&gt;alert(1)&lt;/script&gt; <img src=x onerror=alert(2)>end', 'alert(1) end'],
        'Plain'    => ['Shot at f < 8 & 1/60 > 1/30; I <3 rust, "really"', 'Shot at f < 8 & 1/60 > 1/30; I <3 rust, "really"'],
    ];
    $pdo->exec("INSERT INTO snap_images (id,img_title,img_slug,img_file,img_status,img_date) VALUES (1,'one','one','img_uploads/one.jpg','published',NOW())");
    foreach (array_keys($said) as $n => $name) {
        $pdo->prepare('INSERT INTO snap_albums (id,album_name,album_slug,album_description) VALUES (?,?,?,?)')->execute([$n + 1, $name, strtolower($name), $said[$name][0]]);
        $pdo->exec('INSERT INTO snap_image_album_map (image_id,album_id) VALUES (1,' . ($n + 1) . ')');
    }
    /** What a reader sees inside each element of one kind. */
    $seen = static function (string $html, string $path): array {
        $d = new DOMDocument(); @$d->loadHTML('<?xml encoding="utf-8" ?>' . $html);
        $out = [];
        foreach ((new DOMXPath($d))->query($path) as $node) $out[] = trim((string)$node->textContent);
        return $out;
    };
    [$status, $admin] = $send('smack-albums.php');
    $listed = $seen($admin, "//div[@class='item-meta']");
    [$open, $public] = $send('?view=albums');
    $shown = $seen($public, "//main//aside//li//span");
    foreach ([['album list', $status, $listed], ['public album index', $open, $shown]] as [$where, $code, $texts]) {
        $check("{$where}: opens", $code === 200 && $texts !== [], "{$code}, " . json_encode($texts));
        foreach ($said as $name => [, $want]) $check("{$where}: {$name}", in_array($want, $texts, true), json_encode($texts));
    }
    $check('nothing from a description becomes page code', $seen($admin . $public, "//*[@onerror] | //script[contains(.,'alert(1)')]") === []);
    $check('the stored text is not rewritten', $pdo->query('SELECT album_description FROM snap_albums WHERE id=1')->fetchColumn() === $said['Encoded'][0]);
} catch (Throwable $e) {
    $check('the fixture site ran', false, $e->getMessage());
} finally {
    if (is_resource($web)) { proc_terminate($web); proc_close($web); }
    if (is_resource($db)) { proc_terminate($db); proc_close($db); }
    usleep(300000);
    $erase($work);
}

echo $fails ? "\nFAIL: " . count($fails) . " of {$checks} checks failed\n" : "\nPASS: all {$checks} checks\n";
exit($fails ? 1 : 0);
// ===== SNAPSMACK EOF =====
