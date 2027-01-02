<?php
/**
 * SS-2265. An essay and a photograph can have the same number. Essay tags were
 * stored against the photograph, so saving or deleting essay 42 replaced or
 * erased the tags of photo 42.
 *
 * This runs the real editor page, the real delete link and the real SMACKPRESS
 * API over HTTP on a real MariaDB, with an essay and a photograph that share a
 * number, and reads the photograph's tags after every step.
 *
 * ESSAYTAGS_SOURCE_ROOT=<dir> builds the site from another tree, for example a
 * `git archive` of an older commit, where the photo checks must FAIL.
 * It FAILS without SNAPSMACK_MARIADB_BIN rather than skipping.
 *
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 */
declare(strict_types=1);

$root = rtrim(str_replace('\\', '/', (string)(getenv('ESSAYTAGS_SOURCE_ROOT') ?: dirname(__DIR__))), '/');
$needs = array_filter(['pdo_mysql', 'gd', 'curl', 'exif', 'fileinfo', 'mbstring'], static fn(string $x): bool => !extension_loaded($x));
$flags = [];
foreach ($needs as $extension) array_push($flags, '-d', "extension={$extension}");
if ($needs && getenv('SNAPSMACK_ESSAYTAGS_REEXEC') !== '1') {
    putenv('SNAPSMACK_ESSAYTAGS_REEXEC=1');
    putenv('SNAPSMACK_ESSAYTAGS_FLAGS=' . implode(' ', $flags));
    passthru(escapeshellarg(PHP_BINARY) . ' ' . implode(' ', $flags) . ' ' . escapeshellarg(__FILE__), $code);
    exit($code);
}
if ($needs) { fwrite(STDERR, 'FAIL: PHP lacks ' . implode(', ', $needs) . "\n"); exit(1); }
$flags = array_values(array_filter(explode(' ', (string)getenv('SNAPSMACK_ESSAYTAGS_FLAGS'))));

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

$work = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'essaytags-' . bin2hex(random_bytes(4));
$site = "$work/site";
mkdir("$work/photos", 0777, true);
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
    $pdo->exec('CREATE DATABASE essaytags CHARACTER SET utf8mb4');
    $load = proc_open([$tool('mariadb'), '-h127.0.0.1', "-P{$dbPort}", '-uroot', '--batch', 'essaytags'],
        [['file', "$root/database/schema/snapsmack_canonical.sql", 'r'], ['file', "$work/db.log", 'a'], ['file', "$work/db.log", 'a']],
        $p, null, ['MYSQL_PWD' => $secret] + getenv());
    if (proc_close($load) !== 0) throw new RuntimeException('the schema did not load');
    $pdo->exec('USE essaytags');
    $pdo->exec("INSERT INTO snap_users (id,username,password_hash,user_role) VALUES (9,'fixture','fixture','admin')");
    $key = bin2hex(random_bytes(32));
    $pdo->prepare("INSERT INTO snap_ohsnap_keys (label,key_type,key_hash,key_prefix,user_id,is_active) VALUES ('fixture','smackpress',?,?,9,1)")
        ->execute([hash('sha256', $key), substr($key, 0, 8)]);
    $q = $pdo->prepare('INSERT INTO snap_settings (setting_key,setting_val) VALUES (?,?) ON DUPLICATE KEY UPDATE setting_val=VALUES(setting_val)');
    foreach (['site_mode' => 'smacktalk', 'active_skin' => 'new-horizon', 'image_resize_enabled' => '1',
              'image_max_resolution' => 'fullhd', 'max_width_landscape' => '2500', 'max_height_portrait' => '1850'] as $k => $v) {
        $q->execute([$k, $v]);
    }

    // ── the site itself, a copy ──────────────────────────────────────────────
    $copy = static function (string $from, string $to) use (&$copy): void {
        @mkdir($to, 0777, true);
        foreach (scandir($from) as $f) {
            if ($f === '.' || $f === '..') continue;
            is_dir("$from/$f") ? $copy("$from/$f", "$to/$f") : copy("$from/$f", "$to/$f");
        }
    };
    $copy("$root/core", "$site/core");
    $copy("$root/skins/new-horizon", "$site/skins/new-horizon");
    mkdir("$site/assets", 0777, true);
    copy("$root/assets/ASSET-INVENTORY.json", "$site/assets/ASSET-INVENTORY.json");
    copy("$root/assets/shortcode-vocabulary.json", "$site/assets/shortcode-vocabulary.json");
    foreach (glob("$root/*.php") as $f) copy($f, "$site/" . basename($f));
    file_put_contents("$site/core/db.php", "<?php\nrequire_once __DIR__ . '/constants.php';\n\$pdo = new PDO('mysql:host=127.0.0.1;port={$dbPort};dbname=essaytags;charset=utf8mb4','root','{$secret}',"
        . "[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]);\n");
    mkdir("$work/sessions", 0777, true);
    file_put_contents("$site/fixture-sign-in.php", "<?php\nrequire __DIR__ . '/core/session-store.php'; snap_use_private_session_store(); session_start();\n"
        . "\$_SESSION = ['user_login'=>'fixture','user_id'=>9,'user_role'=>'admin','csrf_token'=>str_repeat('a',64)]; echo 'in';\n");
    $webPort = $port();
    $web = proc_open(array_merge([PHP_BINARY], $flags, ['-d', 'display_errors=0', '-d', "session.save_path=$work/sessions", '-d', 'upload_max_filesize=64M', '-d', 'post_max_size=80M', '-d', 'memory_limit=1024M',
        '-S', "127.0.0.1:{$webPort}", '-t', $site]), [['file', $null, 'r'], ['file', "$work/web.log", 'w'], ['file', "$work/web.log", 'a']], $p);
    for ($i = 0; $i < 80; $i++) { if ($s = @fsockopen('127.0.0.1', $webPort, $n, $e, 0.3)) { fclose($s); break; } usleep(150000); }

    $call = static function (string $route, array $fields = [], array $query = [], bool $sendJson = false) use ($webPort, $key): array {
        $c = curl_init("http://127.0.0.1:{$webPort}/core/smackpress-api.php?" . http_build_query(['route' => $route] + $query));
        $headers = ["Authorization: Bearer {$key}", 'X-Requested-With: XMLHttpRequest'];
        if ($sendJson) $headers[] = 'Content-Type: application/json';
        curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 120, CURLOPT_PROXY => '',
            CURLOPT_HTTPHEADER => $headers]
            + ($fields ? [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $sendJson ? json_encode($fields, JSON_THROW_ON_ERROR) : $fields] : []));
        $body = (string)curl_exec($c);
        $status = (int)curl_getinfo($c, CURLINFO_RESPONSE_CODE);
        unset($c);
        $json = json_decode($body, true);
        return [$status, is_array($json) ? $json : [], substr(trim(strip_tags($body)), 0, 220)];
    };
    $page = static function (string $url, array $fields = []) use ($webPort, $work): array {
        $c = curl_init("http://127.0.0.1:{$webPort}/{$url}");
        curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 120, CURLOPT_PROXY => '', CURLOPT_HEADER => true,
            CURLOPT_COOKIEJAR => "$work/cookies", CURLOPT_COOKIEFILE => "$work/cookies"]
            + ($fields ? [CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query($fields + ['csrf_token' => str_repeat('a', 64)])] : []));
        $body = (string)curl_exec($c);
        $status = (int)curl_getinfo($c, CURLINFO_RESPONSE_CODE);
        curl_setopt($c, CURLOPT_COOKIELIST, 'FLUSH');
        unset($c);
        return [$status, $body];
    };
    $photoTags = static fn(int $id): string => implode(' ', $pdo->query("SELECT t.tag FROM snap_image_tags it JOIN snap_tags t ON t.id=it.tag_id WHERE it.image_id={$id} ORDER BY t.tag")->fetchAll(PDO::FETCH_COLUMN));
    $apiTags = static function (int $id) use ($call): string {
        [$status, $json, $raw] = $call("smackpress/posts/{$id}");
        $tags = $json['post']['tags'] ?? $json['tags'] ?? null;
        return $status === 200 && is_array($tags) ? implode(' ', $tags) : "{$status} {$raw}";
    };
    $shown = static fn(string $html): string => preg_match('/name="tags" id="long-tags"\s+value="([^"]*)"/', $html, $m) ? $m[1] : 'no tags box';

    // ── photographs 1 to 30, each with two tags of its own ───────────────────
    $pdo->exec("INSERT INTO snap_tags (id,tag,slug) VALUES (1,'harbour','harbour'),(2,'dusk','dusk')");
    for ($id = 1; $id <= 30; $id++) {
        $pdo->exec("INSERT INTO snap_images (id,img_title,img_slug,img_file,img_date,img_status) VALUES ({$id},'Photo {$id}','photo-{$id}','img_uploads/{$id}.jpg',NOW(),'published')");
        $pdo->exec("INSERT INTO snap_image_tags (image_id,tag_id) VALUES ({$id},1),({$id},2)");
    }
    $own = 'dusk harbour';
    $allPhotos = static function () use ($photoTags, $own): string {
        $bad = [];
        for ($id = 1; $id <= 30; $id++) if ($photoTags($id) !== $own) $bad[] = "photo {$id}: '" . $photoTags($id) . "'";
        return implode(', ', $bad);
    };

    // ── the SMACKPRESS API ───────────────────────────────────────────────────
    [$status, $json, $raw] = $call('smackpress/posts', ['title' => 'First essay #walks', 'content' => 'Text', 'tags' => 'street #film, night', 'featured_image_id' => 9], sendJson: true);
    $essay = (int)($json['post_id'] ?? 0);
    $check('the API creates an essay numbered like a photo', $status === 200 && $essay > 0 && $essay <= 30, $raw);
    $check('creating it left every photo its tags', $allPhotos() === '', $allPhotos());
    $check('its tags read back, with or without the #, and not the cover photo\'s', $apiTags($essay) === 'film night street walks', $apiTags($essay));

    [$status, , $raw] = $call('smackpress/posts', ['post_id' => $essay, 'title' => 'First essay', 'content' => 'Text again'], sendJson: true);
    $check('an update that does not mention tags keeps them', $status === 200 && $apiTags($essay) === 'film night street walks', $apiTags($essay) . ' ' . $raw);
    [$status, , $raw] = $call('smackpress/posts', ['post_id' => $essay, 'title' => 'First essay', 'content' => 'Text again', 'tags' => ''], sendJson: true);
    $check('an update with empty tags clears them', $status === 200 && $apiTags($essay) === '', $apiTags($essay) . ' ' . $raw);
    $check('updating it left every photo its tags', $allPhotos() === '', $allPhotos());

    // ── the editor page ──────────────────────────────────────────────────────
    $page('fixture-sign-in.php');
    [$status, $html] = $page('smack-post-long.php', ['save_long' => '1', 'title' => 'Second essay', 'content' => 'Words', 'status' => 'published', 'tags' => 'plain #hashed']);
    $second = preg_match('/[&?]edit=(\d+)/', $html, $m) ? (int)$m[1] : 0;
    $check('the editor creates an essay numbered like a photo', $status === 302 && $second > $essay && $second <= 30, substr($html, 0, 300));
    [, $html] = $page("smack-post-long.php?edit={$second}");
    $check('the editor shows the essay\'s own tags', $shown($html) === '#hashed #plain', $shown($html));
    [$status, $html] = $page('smack-post-long.php', ['save_long' => '1', 'post_id' => $second, 'title' => 'Second essay', 'content' => 'Words', 'status' => 'published', 'tags' => '#hashed']);
    [, $html] = $page("smack-post-long.php?edit={$second}");
    $check('saving again replaces them', $shown($html) === '#hashed', $shown($html));
    $check('the editor left every photo its tags', $allPhotos() === '', $allPhotos());

    [$status] = $page("smack-post-long.php?delete={$second}&t=" . str_repeat('a', 64));
    $left = (int)$pdo->query("SELECT COUNT(*) FROM snap_posts WHERE id={$second}")->fetchColumn();
    $check('the delete link deletes the essay', $status === 302 && $left === 0, "{$status}, {$left} left");
    $check('deleting it left every photo its tags', $allPhotos() === '', $allPhotos());
    $hasTable = (bool)$pdo->query("SHOW TABLES LIKE 'snap_post_tags'")->fetchColumn();
    $check('and took its own tags with it', $hasTable && (int)$pdo->query("SELECT COUNT(*) FROM snap_post_tags WHERE post_id={$second}")->fetchColumn() === 0);

    // ── new files, before the update has added the table ─────────────────────
    $pdo->exec('DROP TABLE IF EXISTS snap_post_tags');
    [$status, $html] = $page('smack-post-long.php', ['save_long' => '1', 'post_id' => $essay, 'title' => 'First essay', 'content' => 'Words', 'status' => 'published', 'tags' => 'early']);
    [$open] = $page("smack-post-long.php?edit={$essay}");
    $check('without the table an essay still saves and opens', $status === 302 && $open === 200, "{$status}, {$open}");
    $check('and no photo loses a tag', $allPhotos() === '', $allPhotos());

    // ── the update adds the table, as the site's schema sync does ────────────
    require_once "$root/core/schema-sync.php";
    snap_schema_sync($pdo);
    $made = (array)$pdo->query("SHOW CREATE TABLE snap_post_tags")->fetch(PDO::FETCH_NUM);
    $check('the schema sync adds the table with its key', str_contains((string)($made[1] ?? ''), 'PRIMARY KEY (`post_id`,`tag_id`)'), (string)($made[1] ?? ''));
    $page('smack-post-long.php', ['save_long' => '1', 'post_id' => $essay, 'title' => 'First essay', 'content' => 'Words', 'status' => 'published', 'tags' => 'after']);
    $check('and the essay\'s tags are kept from then on', $apiTags($essay) === 'after', $apiTags($essay));
} catch (Throwable $e) {
    $fails[] = 'the test site could not be built: ' . $e->getMessage();
    echo 'FAIL ' . end($fails) . ' line ' . $e->getLine() . "\n";
} finally {
    foreach ([$web, $db] as $process) if (is_resource($process)) { proc_terminate($process); proc_close($process); }
    unset($pdo);
    if (getenv('SNAPSMACK_KEEP_ESSAYTAGS')) echo "kept {$work}\n"; else $erase($work);
}

if ($fails) { fwrite(STDERR, count($fails) . " of {$checks} failed\n"); exit(1); }
echo "essay-tags-never-touch-a-photo-mariadb-regression: OK ({$checks} checks)\n";
// ===== SNAPSMACK EOF =====
