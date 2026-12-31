<?php
/**
 * SS-1974. For months photographs were stored at 1900 and 2500 pixels on sites
 * whose owner had chosen 4K. Tests checked that the setting saved and that the
 * code read it. None of them ever sent a photograph and measured what was kept.
 *
 * This one does nothing else. It builds a throwaway site on a real MariaDB,
 * sends real photographs over HTTP through EVERY route that can resize one, and
 * measures the file on disk.
 *
 * A new way to put a photograph on a site belongs in $routes below.
 *
 * It FAILS without SNAPSMACK_MARIADB_BIN rather than skipping, for the reason
 * given in smackpress-keeps-albums-it-was-not-told-about-regression.php, whose
 * harness this borrows.
 *
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 */
declare(strict_types=1);

$root = dirname(__DIR__);
require_once $root . '/core/image-icc.php';
$needs = array_filter(['pdo_mysql', 'gd', 'curl', 'exif', 'fileinfo', 'mbstring'], static fn(string $x): bool => !extension_loaded($x));
$flags = [];
foreach ($needs as $extension) array_push($flags, '-d', "extension={$extension}");
if ($needs && getenv('SNAPSMACK_ROUTES_REEXEC') !== '1') {
    putenv('SNAPSMACK_ROUTES_REEXEC=1');
    putenv('SNAPSMACK_ROUTES_FLAGS=' . implode(' ', $flags));
    passthru(escapeshellarg(PHP_BINARY) . ' ' . implode(' ', $flags) . ' ' . escapeshellarg(__FILE__), $code);
    exit($code);
}
if ($needs) { fwrite(STDERR, 'FAIL: PHP lacks ' . implode(', ', $needs) . "\n"); exit(1); }
$flags = array_values(array_filter(explode(' ', (string)getenv('SNAPSMACK_ROUTES_FLAGS'))));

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

$work = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'routes-' . bin2hex(random_bytes(4));
$site = "$work/site";
mkdir("$work/sessions", 0777, true);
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
    $pdo->exec('CREATE DATABASE routes CHARACTER SET utf8mb4');
    $load = proc_open([$tool('mariadb'), '-h127.0.0.1', "-P{$dbPort}", '-uroot', '--batch', 'routes'],
        [['file', "$root/database/schema/snapsmack_canonical.sql", 'r'], ['file', "$work/db.log", 'a'], ['file', "$work/db.log", 'a']],
        $p, null, ['MYSQL_PWD' => $secret] + getenv());
    if (proc_close($load) !== 0) throw new RuntimeException('the schema did not load');
    $pdo->exec('USE routes');
    $pdo->exec("INSERT INTO snap_users (id,username,password_hash,user_role) VALUES (9,'fixture','fixture','admin')");
    $keys = [];
    foreach (['sybu', 'smackpress'] as $type) {
        $keys[$type] = bin2hex(random_bytes(32));
        $pdo->prepare('INSERT INTO snap_ohsnap_keys (label,key_type,key_hash,key_prefix,user_id,is_active) VALUES (?,?,?,?,9,1)')
            ->execute(["fixture {$type}", $type, hash('sha256', $keys[$type]), substr($keys[$type], 0, 8)]);
    }
    $set = static function (array $values) use ($pdo): void {
        $q = $pdo->prepare('INSERT INTO snap_settings (setting_key,setting_val) VALUES (?,?) ON DUPLICATE KEY UPDATE setting_val=VALUES(setting_val)');
        foreach ($values as $k => $v) $q->execute([$k, $v]);
    };

    // ── the site itself, a copy ──────────────────────────────────────────────
    $copy = static function (string $from, string $to) use (&$copy): void {
        @mkdir($to, 0777, true);
        foreach (scandir($from) as $f) {
            if ($f === '.' || $f === '..') continue;
            is_dir("$from/$f") ? $copy("$from/$f", "$to/$f") : copy("$from/$f", "$to/$f");
        }
    };
    $copy("$root/core", "$site/core");
    foreach (['the-grid', 'new-horizon'] as $skin) $copy("$root/skins/$skin", "$site/skins/$skin");
    mkdir("$site/assets", 0777, true);
    copy("$root/assets/ASSET-INVENTORY.json", "$site/assets/ASSET-INVENTORY.json");
    foreach (glob("$root/*.php") as $f) copy($f, "$site/" . basename($f));
    file_put_contents("$site/core/db.php", "<?php\nrequire_once __DIR__ . '/constants.php';\n\$pdo = new PDO('mysql:host=127.0.0.1;port={$dbPort};dbname=routes;charset=utf8mb4','root','{$secret}',"
        . "[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]);\n");
    // The owner, already signed in. Exists only in this throwaway copy.
    file_put_contents("$site/fixture-sign-in.php", "<?php\nrequire __DIR__ . '/core/session-store.php'; snap_use_private_session_store(); session_start();\n"
        . "\$_SESSION = ['user_login'=>'fixture','user_id'=>9,'user_role'=>'admin','csrf_token'=>str_repeat('a',64)]; echo 'in';\n");
    $webPort = $port();
    $web = proc_open(array_merge([PHP_BINARY], $flags, ['-d', 'display_errors=0', '-d', 'upload_max_filesize=64M', '-d', 'post_max_size=80M', '-d', 'memory_limit=1024M',
        '-S', "127.0.0.1:{$webPort}", '-t', $site]), [['file', $null, 'r'], ['file', "$work/web.log", 'w'], ['file', "$work/web.log", 'a']], $p);
    for ($i = 0; $i < 80; $i++) { if ($s = @fsockopen('127.0.0.1', $webPort, $n, $e, 0.3)) { fclose($s); break; } usleep(150000); }

    $send = static function (string $path, array $fields = [], string $key = '') use ($webPort, $work): string {
        $c = curl_init("http://127.0.0.1:{$webPort}/{$path}");
        curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 120, CURLOPT_PROXY => '',
            CURLOPT_HTTPHEADER => $key !== '' ? ["Authorization: Bearer {$key}", 'X-Requested-With: XMLHttpRequest'] : ['X-Requested-With: XMLHttpRequest']]
            + ($key === '' ? [CURLOPT_COOKIEJAR => "$work/cookies", CURLOPT_COOKIEFILE => "$work/cookies"] : [])
            + ($fields ? [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $fields] : []));
        $body = (string)curl_exec($c);
        $status = (int)curl_getinfo($c, CURLINFO_RESPONSE_CODE);
        unset($c); // writes the cookie jar
        return $status . ' ' . substr(trim(strip_tags($body)), 0, 220);
    };
    if (!str_contains($send('fixture-sign-in.php'), 'in')) throw new RuntimeException('could not sign in');

    // ── the photographs ──────────────────────────────────────────────────────
    $photo = static function (string $name, int $w, int $h) use ($work): string {
        $i = imagecreatetruecolor($w, $h);
        for ($n = 0; $n < 24; $n++) {
            imagefilledellipse($i, (int)($w * $n / 24), (int)($h * (($n * 7) % 24) / 24), 500, 500, imagecolorallocate($i, $n * 10, 255 - $n * 9, ($n * 53) % 255));
        }
        str_ends_with($name, '.png') ? imagepng($i, "$work/$name", 1) : imagejpeg($i, "$work/$name", 90);
        return "$work/$name";
    };
    $wide = $photo('wide.jpg', 4000, 3000);
    $tall = $photo('tall.jpg', 3000, 4000);
    $flat = $photo('flat.png', 3900, 2600);
    $small = $photo('small.jpg', 1900, 1425);
    // A real RGB ICC fixture, generated with Little CMS. Build the input
    // segments here independently of the production encoder. Splitting the
    // JPEG profile checks assembly of a multi-segment upload.
    $icc = base64_decode('AAACTGxjbXMEQAAAbW50clJHQiBYWVogB+oADAAPAA0AFwAPYWNzcE1TRlQAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAPbWAAEAAAAA0y1sY21zAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAALZGVzYwAAAQgAAAA2Y3BydAAAAUAAAABMd3RwdAAAAYwAAAAUY2hhZAAAAaAAAAAsclhZWgAAAcwAAAAUYlhZWgAAAeAAAAAUZ1hZWgAAAfQAAAAUclRSQwAAAggAAAAgZ1RSQwAAAggAAAAgYlRSQwAAAggAAAAgY2hybQAAAigAAAAkbWx1YwAAAAAAAAABAAAADGVuVVMAAAAaAAAAHABzAFIARwBCACAAYgB1AGkAbAB0AC0AaQBuAABtbHVjAAAAAAAAAAEAAAAMZW5VUwAAADAAAAAcAE4AbwAgAGMAbwBwAHkAcgBpAGcAaAB0ACwAIAB1AHMAZQAgAGYAcgBlAGUAbAB5WFlaIAAAAAAAAPbWAAEAAAAA0y1zZjMyAAAAAAABDEIAAAXe///zJQAAB5MAAP2Q///7of///aIAAAPcAADAblhZWiAAAAAAAABvoAAAOPUAAAOQWFlaIAAAAAAAACSfAAAPhAAAtsNYWVogAAAAAAAAYpcAALeHAAAY2XBhcmEAAAAAAAMAAAACZmYAAPKnAAANWQAAE9AAAApbY2hybQAAAAAAAwAAAACj1wAAVHsAAEzNAACZmgAAJmYAAA9c', true);
    foreach ([$wide, $tall] as $jpeg) {
        $segments = '';
        foreach (str_split($icc, (int)ceil(strlen($icc) / 2)) as $index => $part) {
            $segments .= "\xff\xe2" . pack('n', strlen($part) + 16) . "ICC_PROFILE\0"
                . chr($index + 1) . "\x02" . $part;
        }
        $bytes = file_get_contents($jpeg);
        file_put_contents($jpeg, substr_replace($bytes, $segments, 2, 0));
    }
    $pngProfile = "Test RGB\0\0" . gzcompress($icc);
    $chunk = 'iCCP' . $pngProfile;
    $bytes = file_get_contents($flat);
    file_put_contents($flat, substr_replace($bytes, pack('N', strlen($pngProfile))
        . $chunk . hash('crc32b', $chunk, true), 33, 0));
    $profileOf = static function (int $id, string $mime) use ($pdo, $site): string {
        $relative = $pdo->query("SELECT img_file FROM snap_images WHERE id={$id}")->fetchColumn();
        return $relative ? snap_icc_read("$site/{$relative}", $mime) : '';
    };

    $file = static fn(string $path): CURLFile => new CURLFile($path, str_ends_with($path, '.png') ? 'image/png' : 'image/jpeg', basename($path));
    $csrf = ['csrf_token' => str_repeat('a', 64)];

    $last = static fn(): int => (int)$pdo->query('SELECT COALESCE(MAX(id),0) FROM snap_images')->fetchColumn();
    $sizeOf = static function (int $id) use ($pdo, $site): string {
        $row = $pdo->query("SELECT img_file,img_width,img_height FROM snap_images WHERE id={$id}")->fetch(PDO::FETCH_ASSOC);
        $real = $row ? @getimagesize("$site/{$row['img_file']}") : false;
        if (!$real) return 'no stored file';
        return "{$real[0]}x{$real[1]}" . ([(int)$row['img_width'], (int)$row['img_height']] === [$real[0], $real[1]] ? '' : " but the record says {$row['img_width']}x{$row['img_height']}");
    };
    /** Seed a stored photograph directly, for the routes that change one. */
    $seed = static function (string $path, int $w, int $h) use ($pdo, $site): int {
        static $n = 0; $n++;
        @mkdir("$site/img_uploads/seed/thumbs", 0777, true);
        copy($path, "$site/img_uploads/seed/{$n}.jpg");
        $pdo->exec("INSERT INTO snap_posts (title,slug,post_type,status,user_id) VALUES ('Seed {$n}','seed-{$n}','carousel','published',9)");
        $post = (int)$pdo->lastInsertId();
        $pdo->exec("INSERT INTO snap_images (img_title,img_slug,img_file,img_status,img_date,img_width,img_height,post_id) VALUES ('Seed {$n}','seed-{$n}','img_uploads/seed/{$n}.jpg','published',NOW(),{$w},{$h},{$post})");
        $image = (int)$pdo->lastInsertId();
        $pdo->exec("INSERT INTO snap_post_images (post_id,image_id,sort_position,is_cover) VALUES ({$post},{$image},0,1)");
        return $image;
    };

    // Each route answers: given a photograph, which record holds it now, and what did the site say.
    $adds = static function (string $mode, callable $go) use ($set, $last): callable {
        return static function (string $path) use ($mode, $go, $set, $last): array {
            $set(['site_mode' => $mode, 'active_skin' => $mode === 'carousel' ? 'the-grid' : 'new-horizon']);
            $before = $last();
            $said = $go($path);
            return [$last() > $before ? $last() : 0, $said];
        };
    };
    $routes = [
        'New Post' => $adds('photoblog', static fn($f) => $send('smack-post-solo.php', $csrf + ['title' => 'By hand', 'img_status' => 'published', 'img_file' => $file($f)])),
        'New Post with the batch tool key' => $adds('photoblog', static fn($f) => $send('smack-post-solo.php', ['title' => 'Batch', 'img_status' => 'published', 'img_file' => $file($f)], $keys['sybu'])),
        'Gram composer' => $adds('carousel', static fn($f) => $send('smack-post-gram.php', $csrf + ['title' => 'Gram', 'img_status' => 'published', 'img_files[0]' => $file($f)])),
        'Carousel editor, photo added' => $adds('carousel', static function ($f) use ($send, $csrf, $file, $seed, $small) {
            $image = $seed($small, 1900, 1425);
            return $send("smack-edit.php?id={$image}", $csrf + ['title' => 'Edited', 'img_status' => 'published', 'new_img_files[0]' => $file($f)]);
        }),
        'Gallery upload' => $adds('photoblog', static fn($f) => $send('smack-gallery.php', $csrf + ['action' => 'upload', 'img_file' => $file($f)])),
        // This route reuses a photograph the site already holds byte for byte,
        // so the ones the other routes stored are cleared out of its way.
        'Long-post and desktop uploads' => $adds('photoblog', static function ($f) use ($send, $file, $keys, $pdo) {
            $pdo->exec('DELETE FROM snap_images WHERE id < (SELECT m FROM (SELECT MAX(id) m FROM snap_images) x)');
            $pdo->exec("UPDATE snap_images SET img_checksum = ''");
            return $send('core/smackpress-api.php?route=smackpress/media/upload', ['file' => $file($f)], $keys['smackpress']);
        }),
        'Gallery, Replace Photo' => static function ($f) use ($set, $seed, $small, $send, $csrf, $file): array {
            $set(['site_mode' => 'photoblog', 'active_skin' => 'new-horizon']);
            $image = $seed($small, 1900, 1425);
            return [$image, $send('smack-gallery.php', $csrf + ['action' => 'replace', 'id' => $image, 'img_file' => $file($f)])];
        },
        'Edit Image' => static function ($f) use ($set, $seed, $send, $csrf, $file, $pdo): array {
            $set(['site_mode' => 'photoblog', 'active_skin' => 'new-horizon']);
            [$w, $h] = getimagesize($f);
            $image = $seed($f, $w, $h);
            $post = (int)$pdo->query("SELECT post_id FROM snap_images WHERE id={$image}")->fetchColumn();
            return [$image, $send('smack-photo-editor-save.php', $csrf + ['post_id' => $post, 'image' => $file($f)])];
        },
    ];
    $route = static function (string $name, string $path) use ($routes): array { return $routes[$name]($path); };

    $off = ['image_resize_enabled' => '0', 'image_max_resolution' => 'custom', 'max_width_landscape' => '1900', 'max_height_portrait' => '1425'];
    $old = ['image_resize_enabled' => '1', 'max_width_landscape' => '2500', 'max_height_portrait' => '1850'];
    $cases = [
        ['4K chosen, landscape', $old + ['image_max_resolution' => '4k'], $wide, '3840x2880'],
        ['4K chosen, portrait', $old + ['image_max_resolution' => '4k'], $tall, '2880x3840'],
        ['Full HD chosen', $old + ['image_max_resolution' => 'fullhd'], $wide, '1920x1440'],
        ['CUSTOM at 3000 wide', ['max_width_landscape' => '3000'] + $old + ['image_max_resolution' => 'custom'], $wide, '3000x2250'],
        ['resizing switched off', $off, $tall, '3000x4000'],
    ];
    foreach ($routes as $name => $_) {
        foreach ($cases as [$case, $settings, $path, $want]) {
            $set($settings);
            [$id, $said] = $route($name, $path);
            $got = $id ? $sizeOf($id) : 'nothing was stored';
            $check("{$name}: {$case} stores {$want}", $got === $want, "stored {$got}; the site said {$said}");
            $check("{$name}: {$case} retains the JPEG colour profile", $id && $profileOf($id, 'image/jpeg') === $icc);
            // SS-1422: one thumbnail size library-wide. Every route that makes an
            // aspect thumbnail makes it SNAPSMACK_THUMB_ASPECT_LONG on its long side.
            // The gram composer (400), the carousel editor (400) and Edit Image
            // (600) were left behind after 30 July 2026; all three are fixed.
            $aspect = $id ? (string)$pdo->query("SELECT img_thumb_aspect FROM snap_images WHERE id={$id}")->fetchColumn() : '';
            // A route that stores no thumbnail fails here rather than being skipped:
            // every route measured on 21 December 2026 stored both.
            $a = $aspect !== '' ? @getimagesize("$site/{$aspect}") : false;
            $check("{$name}: {$case} makes the library-wide aspect thumbnail",
                $a && max($a[0], $a[1]) === 900, $a ? "{$a[0]}x{$a[1]}" : ($aspect === '' ? 'no thumbnail path stored' : 'no thumbnail file'));
            $square = $id ? (string)$pdo->query("SELECT img_thumb_square FROM snap_images WHERE id={$id}")->fetchColumn() : '';
            $q = $square !== '' ? @getimagesize("$site/{$square}") : false;
            $check("{$name}: {$case} makes the library-wide square thumbnail",
                $q && $q[0] === 400 && $q[1] === 400, $q ? "{$q[0]}x{$q[1]}" : ($square === '' ? 'no thumbnail path stored' : 'no thumbnail file'));
        }
    }
    // SS-1422: a photograph smaller than the long side is never enlarged.
    foreach (['Edit Image', 'Carousel editor, photo added', 'Gram composer'] as $name) {
        $set($old + ['image_max_resolution' => '4k']);
        [$id, $said] = $route($name, $photo('mini-' . md5($name) . '.jpg', 640, 480));
        $aspect = $id ? (string)$pdo->query("SELECT img_thumb_aspect FROM snap_images WHERE id={$id}")->fetchColumn() : '';
        $a = $aspect !== '' ? @getimagesize("$site/{$aspect}") : false;
        $check("{$name}: a 640x480 photograph keeps a 640x480 aspect thumbnail", $a && [$a[0], $a[1]] === [640, 480],
            $a ? "{$a[0]}x{$a[1]}" : "no thumbnail; the site said {$said}");
    }
    // ── the site tells a desktop tool the same size it stores ────────────────
    foreach ([['4K', $cases[0][1], [true, 3840, 3840]], ['Full HD', $cases[2][1], [true, 1920, 1920]],
              ['CUSTOM', $cases[3][1], [true, 3000, 1850]], ['resizing off', $off, [false, 1900, 1425]]] as [$case, $settings, $want]) {
        $set($settings);
        $c = curl_init("http://127.0.0.1:{$webPort}/sybu-data.php");
        curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_PROXY => '', CURLOPT_TIMEOUT => 30, CURLOPT_HTTPHEADER => ["Authorization: Bearer {$keys['sybu']}"]]);
        $image = json_decode((string)curl_exec($c), true)['publishing_policy']['image'] ?? [];
        $check("the site reports its size to a desktop tool: {$case}", [$image['resize'] ?? null, $image['max_width'] ?? null, $image['max_height'] ?? null] === $want && ($image['max_pixels'] ?? 0) === 16000000, (string)json_encode($image));
    }

    $set($old + ['image_max_resolution' => '4k']);
    [$id, $said] = $route('New Post with the batch tool key', $flat);
    $check('a PNG keeps its size too', $id && $sizeOf($id) === '3840x2560', $said);
    $check('PNG resizing retains its colour profile', $id && $profileOf($id, 'image/png') === $icc);

    // Exercise the same multipart fields SYBU sends, through the real Solo route.
    $native = $photo('solo-native.png', 1200, 800);
    $alphaThumb = static function (string $path, int $w, int $h): void {
        $img = imagecreatetruecolor($w, $h);
        imagealphablending($img, false);
        imagesavealpha($img, true);
        imagefill($img, 0, 0, imagecolorallocatealpha($img, 30, 50, 70, 96));
        imagepng($img, $path, 3);
    };
    $thumbs = ['square' => [400, 400], 'aspect' => [900, 600], 'medium' => [600, 400]];
    $parts = [];
    $provided = [];
    foreach ($thumbs as $kind => [$w, $h]) {
        $path = "$work/solo-$kind.png";
        $alphaThumb($path, $w, $h);
        $parts["solo_thumb_$kind"] = $file($path);
        $provided[$kind] = file_get_contents($path);
    }
    foreach ([
        ['complete bundle', $parts, $keys['sybu'], array_keys($thumbs), $thumbs, $off],
        ['invalid aspect and missing medium', ['solo_thumb_square' => $parts['solo_thumb_square'],
            'solo_thumb_aspect' => $parts['solo_thumb_medium']], $keys['sybu'], ['square'], $thumbs, $off],
        ['browser form', $parts + $csrf, '', [], $thumbs, $off],
        ['server resizes original', $parts, $keys['sybu'], [],
            ['square' => [400, 400], 'aspect' => [750, 500], 'medium' => [600, 400]],
            ['max_width_landscape' => '750'] + $old + ['image_max_resolution' => 'custom']],
    ] as [$label, $attachments, $key, $accepted, $boxes, $settings]) {
        $set($settings + ['site_mode' => 'photoblog', 'active_skin' => 'new-horizon']);
        $before = $last();
        $said = $send('smack-post-solo.php', ['title' => "Solo $label", 'img_status' => 'published',
            'img_file' => $file($native)] + $attachments, $key);
        $id = $last();
        $row = $id > $before ? $pdo->query("SELECT * FROM snap_images WHERE id={$id}")->fetch() : [];
        foreach ($boxes as $kind => $box) {
            $path = "$site/" . ($row["img_thumb_$kind"] ?? '');
            $info = is_file($path) ? getimagesize($path) : false;
            $check("Solo $label: $kind uses the expected PNG geometry",
                $info && [$info[0], $info[1], $info['mime']] === [...$box, 'image/png'], $said);
            $check("Solo $label: $kind is accepted or generated as expected",
                $info && (file_get_contents($path) === $provided[$kind]) === in_array($kind, $accepted, true), $said);
        }
    }

    // Force writes to the thumbnail directory to fail while the original can still be saved.
    $thumbDir = "$site/img_uploads/" . date('Y/m') . '/thumbs';
    $savedThumbDir = $thumbDir . '-fixture-backup';
    if (!rename($thumbDir, $savedThumbDir)) {
        throw new RuntimeException('Could not move the fixture thumbnail directory');
    }
    try {
        if (file_put_contents($thumbDir, 'Blocks thumbnail writes') === false) {
            throw new RuntimeException('Could not block fixture thumbnail writes');
        }
        $set($off + ['site_mode' => 'photoblog', 'active_skin' => 'new-horizon']);
        $before = $last();
        $said = $send('smack-post-solo.php', $csrf + ['title' => 'Thumbnail write failure',
            'img_status' => 'published', 'img_file' => $file($native)]);
        $id = $last();
        $row = $id > $before
            ? $pdo->query("SELECT img_thumb_medium FROM snap_images WHERE id={$id}")->fetch(PDO::FETCH_ASSOC)
            : false;
        $check('Solo still stores the source when thumbnails cannot be written',
            $id > $before && $sizeOf($id) === '1200x800', $said);
        $check('Solo stores NULL for the unwritten medium thumbnail',
            $row !== false && $row['img_thumb_medium'] === null, $said);
    } finally {
        if (is_file($thumbDir)) unlink($thumbDir);
        rename($savedThumbDir, $thumbDir);
    }

    // ── the repair route: only ever larger, and reversible ───────────────────
    $set($old + ['image_max_resolution' => '4k', 'site_mode' => 'photoblog', 'active_skin' => 'new-horizon']);
    $image = $seed($small, 1900, 1425);
    $read = static fn(): array => $pdo->query("SELECT * FROM snap_images WHERE id={$image}")->fetch(PDO::FETCH_ASSOC);
    $was = $read();
    $count = (int)$pdo->query('SELECT COUNT(*) FROM snap_images')->fetchColumn();
    $replace = static fn(?string $f, string $act = 'replace_with_larger', string $key = '') => $send('sybu-images.php', ['id' => $image, 'action' => $act] + ($f ? ['img_file' => $file($f)] : []), $key ?: $keys['sybu']);
    foreach (['a smaller photograph' => $photo('tiny.jpg', 1200, 900), 'a different shape' => $photo('square.jpg', 3000, 3000), 'the same photograph turned' => $tall] as $what => $bad) {
        $said = $replace($bad);
        $check("the repair refuses {$what}", str_starts_with($said, '422') && $read() === $was, $said);
    }
    $said = $replace($wide, 'replace_with_larger', bin2hex(random_bytes(32)));
    $check('the repair refuses an unknown key', str_starts_with($said, '401') && $read() === $was, $said);
    $said = $replace($wide);
    $check('the repair stores the larger original at 3840x2880', $sizeOf($image) === '3840x2880', $said);
    $now = $read();
    $changed = array_keys(array_filter($now, static fn($v, $k) => $v !== $was[$k], ARRAY_FILTER_USE_BOTH));
    $check('and changes nothing but the file', array_diff($changed, ['img_file', 'img_width', 'img_height', 'img_thumb_square', 'img_thumb_aspect', 'img_thumb_medium', 'img_checksum', 'modified_at']) === [], implode(', ', $changed));
    $check('and leaves no extra photograph behind', (int)$pdo->query('SELECT COUNT(*) FROM snap_images')->fetchColumn() === $count);
    $check('and keeps the earlier file', is_file("$site/{$was['img_file']}"));
    $said = $replace(null, 'undo_replacement');
    $back = $read();
    unset($back['modified_at'], $was['modified_at']);
    $check('undo puts the photograph back exactly', $back === $was, $said);
} catch (Throwable $e) {
    $fails[] = 'the test site could not be built: ' . $e->getMessage();
    echo 'FAIL ' . end($fails) . ' line ' . $e->getLine() . "\n";
} finally {
    foreach ([$web, $db] as $process) if (is_resource($process)) { proc_terminate($process); proc_close($process); }
    unset($pdo);
    if (getenv('SNAPSMACK_KEEP_ROUTES')) echo "kept {$work}\n"; else $erase($work);
}

if ($fails) { fwrite(STDERR, count($fails) . " of {$checks} failed\n"); exit(1); }
echo "every-upload-route-stores-the-owners-size-regression: OK ({$checks} checks)\n";
// ===== SNAPSMACK EOF =====
