<?php
/**
 * SS-1645. A re-run of a SMACKPRESS import used to store a fresh copy of every
 * photograph the site already held: one site carries 438 copies of the same
 * signature image. smackpress-exact-media-reuse-regression.php tests the
 * lookup function on SQLite with hand-written rows. This one sends real
 * photographs over HTTP to the real upload route on a real MariaDB, the way
 * the desktop tool does, twice, and counts what the site stored.
 *
 * It FAILS without SNAPSMACK_MARIADB_BIN rather than skipping; the harness is
 * the one in every-upload-route-stores-the-owners-size-regression.php.
 *
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 */
declare(strict_types=1);

$root = dirname(__DIR__);
$needs = array_filter(['pdo_mysql', 'gd', 'curl', 'exif', 'fileinfo', 'mbstring'], static fn(string $x): bool => !extension_loaded($x));
$flags = [];
foreach ($needs as $extension) array_push($flags, '-d', "extension={$extension}");
if ($needs && getenv('SNAPSMACK_REIMPORT_REEXEC') !== '1') {
    putenv('SNAPSMACK_REIMPORT_REEXEC=1');
    putenv('SNAPSMACK_REIMPORT_FLAGS=' . implode(' ', $flags));
    passthru(escapeshellarg(PHP_BINARY) . ' ' . implode(' ', $flags) . ' ' . escapeshellarg(__FILE__), $code);
    exit($code);
}
if ($needs) { fwrite(STDERR, 'FAIL: PHP lacks ' . implode(', ', $needs) . "\n"); exit(1); }
$flags = array_values(array_filter(explode(' ', (string)getenv('SNAPSMACK_REIMPORT_FLAGS'))));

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

$work = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'reimport-' . bin2hex(random_bytes(4));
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
    $pdo->exec('CREATE DATABASE reimport CHARACTER SET utf8mb4');
    $load = proc_open([$tool('mariadb'), '-h127.0.0.1', "-P{$dbPort}", '-uroot', '--batch', 'reimport'],
        [['file', "$root/database/schema/snapsmack_canonical.sql", 'r'], ['file', "$work/db.log", 'a'], ['file', "$work/db.log", 'a']],
        $p, null, ['MYSQL_PWD' => $secret] + getenv());
    if (proc_close($load) !== 0) throw new RuntimeException('the schema did not load');
    $pdo->exec('USE reimport');
    $pdo->exec("INSERT INTO snap_users (id,username,password_hash,user_role) VALUES (9,'fixture','fixture','admin')");
    $key = bin2hex(random_bytes(32));
    $pdo->prepare("INSERT INTO snap_ohsnap_keys (label,key_type,key_hash,key_prefix,user_id,is_active) VALUES ('fixture','smackpress',?,?,9,1)")
        ->execute([hash('sha256', $key), substr($key, 0, 8)]);
    $q = $pdo->prepare('INSERT INTO snap_settings (setting_key,setting_val) VALUES (?,?) ON DUPLICATE KEY UPDATE setting_val=VALUES(setting_val)');
    // The shipped defaults: resizing and re-compression on, so every upload is
    // re-encoded and the stored bytes are not the bytes that were sent.
    foreach (['site_mode' => 'photoblog', 'active_skin' => 'new-horizon', 'image_resize_enabled' => '1',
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
    file_put_contents("$site/core/db.php", "<?php\nrequire_once __DIR__ . '/constants.php';\n\$pdo = new PDO('mysql:host=127.0.0.1;port={$dbPort};dbname=reimport;charset=utf8mb4','root','{$secret}',"
        . "[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]);\n");
    $webPort = $port();
    $web = proc_open(array_merge([PHP_BINARY], $flags, ['-d', 'display_errors=0', '-d', 'upload_max_filesize=64M', '-d', 'post_max_size=80M', '-d', 'memory_limit=1024M',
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
    // The desktop tool's upload: one multipart 'file' field under the photograph's name.
    $upload = static function (string $path, string $name) use ($call): array {
        [$status, $json, $raw] = $call('smackpress/media/upload', ['file' => new CURLFile($path, 'image/jpeg', $name)]);
        $data = $json['data'] ?? $json;
        return [(int)($data['image_id'] ?? 0), !empty($data['reused']), "{$status} {$raw}"];
    };
    $rows = static fn(): int => (int)$pdo->query('SELECT COUNT(*) FROM snap_images')->fetchColumn();
    $files = static function () use ($site): int {
        $n = 0;
        $dir = "$site/img_uploads";
        if (!is_dir($dir)) return 0;
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) if ($f->isFile() && preg_match('/\.(jpe?g|png|webp|gif)$/i', $f->getFilename())) $n++;
        return $n;
    };

    // ── the photographs: a large one the site will shrink, and a small signature
    $photo = static function (string $name, int $w, int $h, int $seed) use ($work): string {
        $i = imagecreatetruecolor($w, $h);
        for ($n = 0; $n < 24; $n++) {
            imagefilledellipse($i, (int)($w * $n / 24), (int)($h * ((($n + $seed) * 7) % 24) / 24), (int)($w / 6), (int)($w / 6),
                imagecolorallocate($i, ($n * 10 + $seed) % 255, 255 - $n * 9, ($n * 53 + $seed) % 255));
        }
        imagejpeg($i, "$work/photos/$name", 90);
        return "$work/photos/$name";
    };
    $landscape = $photo('landscape.jpg', 4000, 3000, 1);
    $other = $photo('other.jpg', 4000, 3000, 2);
    $signature = $photo('signature.jpg', 600, 200, 3);

    // ── the first import ─────────────────────────────────────────────────────
    [$first, $reused, $said] = $upload($landscape, 'landscape.jpg');
    $check('the first import stores the photograph', $first > 0 && !$reused, $said);
    [$sig, $reused, $said] = $upload($signature, 'signature.jpg');
    $check('the first import stores the signature', $sig > 0 && $sig !== $first && !$reused, $said);
    $rowsAfterFirst = $rows();
    $filesAfterFirst = $files();

    // ── the same import, run again ───────────────────────────────────────────
    [$again, $reused, $said] = $upload($landscape, 'landscape.jpg');
    $check('a re-run answers with the photograph already held', $again === $first && $reused, "first {$first}, re-run {$again}; {$said}");
    [$renamed, $reused, $said] = $upload($landscape, 'landscape-1.jpg');
    $check('the same bytes under another name are the same photograph', $renamed === $first && $reused, "first {$first}, renamed {$renamed}; {$said}");
    for ($n = 0; $n < 5; $n++) {
        [$sigAgain, $reused, $said] = $upload($signature, 'signature.jpg');
        $check("the signature on post " . ($n + 2) . " is the one already held", $sigAgain === $sig && $reused, "first {$sig}, now {$sigAgain}; {$said}");
    }
    $check('the re-run keeps exactly the original two image records', $rowsAfterFirst === 2 && $rows() === $rowsAfterFirst, "{$rowsAfterFirst} before, " . $rows() . ' after');
    $check('the re-run left no extra files', $files() === $filesAfterFirst, "{$filesAfterFirst} before, " . $files() . ' after');

    // ── the signature lookup ─────────────────────────────────────────────────
    // media/signature-reference matches the STORED bytes (img_checksum), which
    // the site re-encodes on the way in. Measured 25 Dec 2026: asked with the
    // hash of the bytes the desktop sends, it answers 404, and the desktop then
    // uploads, where the reuse above catches it. That is why the re-run above
    // holds one signature; this lookup is not what holds it.
    $storedSig = (string)$pdo->query("SELECT img_checksum FROM snap_images WHERE id={$sig}")->fetchColumn();
    [$status, $json, $raw] = $call('smackpress/media/signature-reference', [], ['sha256' => $storedSig]);
    $check('the signature lookup finds the signature by its stored bytes', $status === 200 && (int)($json['image_id'] ?? 0) === $sig, $raw);

    // ── never merge two different photographs ────────────────────────────────
    [$second, $reused, $said] = $upload($other, 'landscape.jpg');
    $check('a different photograph under the old name is stored separately', $second > 0 && $second !== $first && !$reused, $said);
    [$status, , $raw] = $call('smackpress/media/signature-reference', [], ['sha256' => hash('sha256', 'not a photograph on this site')]);
    $check('the lookup finds nothing for bytes the site never received', $status === 404, $raw);
    // A photograph whose stored file was changed afterwards is not reused,
    // even though its record still names the bytes it was sent.
    $stored = (string)$pdo->query("SELECT img_file FROM snap_images WHERE id={$first}")->fetchColumn();
    $keep = file_get_contents("$site/$stored");
    file_put_contents("$site/$stored", $keep . 'edited');
    [$afterEdit, , $said] = $upload($landscape, 'landscape.jpg');
    $check('a photograph whose stored file changed is not reused', $afterEdit > 0 && $afterEdit !== $first, "{$first} reused; {$said}");
    file_put_contents("$site/$stored", $keep);
    // A photograph that belongs to a post (post_id set) is never handed out again.
    $pdo->exec("INSERT INTO snap_posts (title,slug,post_type,status,user_id) VALUES ('Owned','owned','single','published',9)");
    $owner = (int)$pdo->lastInsertId();
    $pdo->exec("UPDATE snap_images SET post_id={$owner} WHERE id={$sig}");
    [$sigOwned, , $said] = $upload($signature, 'signature.jpg');
    $check('a photograph owned by a post is not handed out again', $sigOwned > 0 && $sigOwned !== $sig, $said);
    $check('nothing was deleted', is_file("$site/$stored")
        && (int)$pdo->query("SELECT COUNT(*) FROM snap_images WHERE id IN ({$first},{$sig},{$second})")->fetchColumn() === 3);

    $grey = "{{image:g{$second}}}";
    [$status, $json, $raw] = $call('smackpress/posts', ['title' => 'Greycode post', 'content' => $grey], sendJson: true);
    $postId = (int)($json['post_id'] ?? 0);
    $bucket = $pdo->prepare('SELECT image_id FROM snap_bucket_items WHERE post_id=?');
    $bucket->execute([$postId]);
    $check('a Greycode alone places a photo in the post bucket', $status === 200 && $postId > 0
        && array_map('intval', $bucket->fetchAll(PDO::FETCH_COLUMN)) === [$second], $raw);

    [$status, $json, $raw] = $call('smackpress/pages', ['title' => 'Greycode page', 'content' => $grey], sendJson: true);
    $pageId = (int)($json['page_id'] ?? 0);
    $check('the static page creates successfully', $status === 200 && $pageId > 0, $raw);
    [$status, $json, $raw] = $call("smackpress/pages/{$pageId}");
    $page = $json['page'] ?? [];
    $check('reading static page media finds the photo and preserves the Greycode', $status === 200
        && array_column($page['bucket'] ?? [], 'id') === [$second]
        && str_contains((string)($page['content'] ?? ''), $grey), $raw);
} catch (Throwable $e) {
    $fails[] = 'the test site could not be built: ' . $e->getMessage();
    echo 'FAIL ' . end($fails) . ' line ' . $e->getLine() . "\n";
} finally {
    foreach ([$web, $db] as $process) if (is_resource($process)) { proc_terminate($process); proc_close($process); }
    unset($pdo);
    if (getenv('SNAPSMACK_KEEP_REIMPORT')) echo "kept {$work}\n"; else $erase($work);
}

if ($fails) { fwrite(STDERR, count($fails) . " of {$checks} failed\n"); exit(1); }
echo "smackpress-reimport-reuses-images-mariadb-regression: OK ({$checks} checks)\n";
// ===== SNAPSMACK EOF =====
