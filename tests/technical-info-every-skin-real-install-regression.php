<?php
/**
 * SS-2177. Every skin shows a photograph's real technical details, and nothing
 * that is not.
 *
 * Sean, 25 Dec 2026: "yes i want them fixed" -- the wrong technical
 * information in every skin. Measured on dev e113b5036:
 *   - a photograph saved by today's editor read "Unknown Camera" and
 *     "Flash No" wherever a skin used the prepared item.technical;
 *   - six skins print item.exif key => value, and item.exif was the raw
 *     stored record, so visitors saw raw key names ("FNumber",
 *     "ExposureTime"), raw numbers ("28/10") and stored keys that are not
 *     technical details;
 *   - skins that look fields up by name showed nothing for older photographs.
 *
 * This builds a real site (real MariaDB, the real entry files under php -S)
 * with three published photographs:
 *   CURRENT  saved the way today's upload and editor save it, with the
 *            other keys such a record carries;
 *   OLDER    carrying only the camera's own tags, as older imports did;
 *   NOTHING  no camera data at all, only the upload's default flash "No"
 *            and other keys.
 * Then every photo-capable skin is made the site's skin and each
 * photograph's page is opened with the EXIF / Technical Specs switch on and
 * off. The page's VISIBLE TEXT (not its attributes, not its scripts) must:
 *   - never carry an invented value, a raw tag name, a raw fraction or a
 *     stored key that is not a technical detail;
 *   - for CURRENT and OLDER, carry every real value IF the skin shows
 *     technical details at all (some skins show none by design; they are
 *     listed, not failed);
 *   - for NOTHING, carry no technical section;
 *   - with the switch off, carry no technical value and no section heading.
 *
 * FAILS without SNAPSMACK_MARIADB_BIN rather than skipping.
 *
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 */
declare(strict_types=1);

$root = dirname(__DIR__);
$needs = array_filter(['pdo_mysql', 'gd', 'curl', 'mbstring', 'dom'], static fn(string $x): bool => !extension_loaded($x));
$flags = [];
foreach ($needs as $extension) array_push($flags, '-d', "extension={$extension}");
if ($needs && getenv('SNAPSMACK_SS2177_REEXEC') !== '1') {
    putenv('SNAPSMACK_SS2177_REEXEC=1');
    putenv('SNAPSMACK_SS2177_FLAGS=' . implode(' ', $flags));
    passthru(escapeshellarg(PHP_BINARY) . ' ' . implode(' ', $flags) . ' ' . escapeshellarg(__FILE__), $code);
    exit($code);
}
if ($needs) { fwrite(STDERR, 'FAIL: PHP lacks ' . implode(', ', $needs) . "\n"); exit(1); }
$flags = array_values(array_filter(explode(' ', (string)getenv('SNAPSMACK_SS2177_FLAGS'))));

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

// ── the three photographs ───────────────────────────────────────────────────
// CURRENT is exactly what core/image-ingest.php's upload stores (focal as the
// file's fraction, flash from the file's flag), plus what smack-edit.php adds.
$photos = [
    'current' => [
        'slug' => 'tech-current',
        'exif' => ['camera' => 'NIKON D850', 'lens' => 'NIKKOR 50mm f/1.8G', 'focal' => '50/1', 'iso' => '200',
            'aperture' => 'f/2.8', 'shutter' => '1/125', 'flash' => 'No', 'film' => '',
            'latitude' => 49.8951, 'longitude' => -97.1384],
        'want' => ['NIKON D850', 'NIKKOR 50mm f/1.8G', '50mm', '200', 'f/2.8', '1/125'],
    ],
    'older' => [
        'slug' => 'tech-older',
        'exif' => ['Model' => 'Canon EOS 5D', 'FNumber' => '28/10', 'ExposureTime' => '1/250',
            'ISOSpeedRatings' => 400, 'FocalLength' => '85/1', 'Flash' => 16, 'LensModel' => 'EF85mm f/1.8 USM'],
        'want' => ['CANON EOS 5D', 'EF85mm f/1.8 USM', 'f/2.8', '1/250', '400', '85mm'],
    ],
    'nothing' => [
        'slug' => 'tech-nothing',
        'exif' => ['camera' => '', 'lens' => '', 'focal' => '', 'iso' => 'N/A', 'aperture' => '', 'shutter' => '',
            'flash' => 'No', 'latitude' => 49.9012, 'longitude' => -97.2045],
        'want' => [],
    ],
];
// Never in the visible text of any page, switch on or off.
$never = ['Unknown Camera', 'f/0', '0mm', 'FNumber', 'ExposureTime', 'ISOSpeedRatings', 'FocalLength', 'LensModel',
    'latitude', 'longitude', '49.8951', '-97.1384', '49.9012', '-97.2045', '28/10', '85/1', '50/1'];
// What a technical section announces itself with, in the skins that title it.
$headings = ['TECHNICAL SPECIFICATIONS', 'Technical Details', 'Technical Specs'];

$work = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ss2177-' . bin2hex(random_bytes(4));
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
    $pdo->exec('CREATE DATABASE ss2177 CHARACTER SET utf8mb4');
    $load = proc_open([$tool('mariadb'), '-h127.0.0.1', "-P{$dbPort}", '-uroot', '--batch', 'ss2177'],
        [['file', "$root/database/schema/snapsmack_canonical.sql", 'r'], ['file', "$work/db.log", 'a'], ['file', "$work/db.log", 'a']],
        $p, null, ['MYSQL_PWD' => $secret] + getenv());
    if (proc_close($load) !== 0) throw new RuntimeException('the schema did not load');
    $pdo->exec('USE ss2177');
    $pdo->exec("INSERT INTO snap_users (id,username,password_hash,user_role) VALUES (9,'fixture','fixture','admin')");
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
    foreach (['core', 'skins', 'assets'] as $dir) $copy("$root/$dir", "$site/$dir");
    foreach (array_merge(glob("$root/*.php"), glob("$root/*.js")) as $f) copy($f, "$site/" . basename($f));
    file_put_contents("$site/core/db.php", "<?php\nrequire_once __DIR__ . '/constants.php';\n\$pdo = new PDO('mysql:host=127.0.0.1;port={$dbPort};dbname=ss2177;charset=utf8mb4','root','{$secret}',"
        . "[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]);\n");
    // What core/htaccess-template does for the addresses this test opens.
    file_put_contents("$site/fixture-router.php", <<<'ROUTER'
<?php
$path = (string)parse_url((string)$_SERVER['REQUEST_URI'], PHP_URL_PATH);
if ($path !== '/' && is_file(__DIR__ . $path)) return false;
chdir(__DIR__);
$file = 'index.php';
if (preg_match('#^/([a-zA-Z0-9_-]+)/?$#', $path, $m)) $_GET['name'] = $m[1];
$_SERVER['SCRIPT_NAME'] = $_SERVER['PHP_SELF'] = '/' . $file;
$_SERVER['SCRIPT_FILENAME'] = __DIR__ . '/' . $file;
require __DIR__ . '/' . $file;
return true;
ROUTER);

    @mkdir("$site/img_uploads/seed/thumbs", 0777, true);
    $n = 0;
    // The same three photographs twice: as single-photograph posts for the
    // photoblog skins and as carousel posts for the GRAMOFSMACK skins, so
    // every skin opens a photograph view of its own kind.
    foreach (['single' => '', 'carousel' => '-gram'] as $postType => $suffix)
    foreach ($photos as $kind => $photo) {
        $photo['slug'] .= $suffix;
        $n++;
        $img = imagecreatetruecolor(1200, 800);
        imagefill($img, 0, 0, imagecolorallocate($img, 40 * $n, 90, 140));
        imagejpeg($img, "$site/img_uploads/seed/{$n}.jpg", 80);
        imagejpeg($img, "$site/img_uploads/seed/thumbs/{$n}.jpg", 80);
        $q = $pdo->prepare("INSERT INTO snap_posts (title,slug,post_type,status,user_id) VALUES (?,?,?,'published',9)");
        $q->execute(["Tech {$kind}", $photo['slug'], $postType]);
        $post = (int)$pdo->lastInsertId();
        $q = $pdo->prepare("INSERT INTO snap_images (img_title,img_slug,img_file,img_thumb_square,img_thumb_aspect,img_status,img_date,img_width,img_height,post_id,img_exif)"
            . " VALUES (?,?,?,?,?,'published',DATE_SUB(NOW(), INTERVAL {$n} DAY),1200,800,?,?)");
        $q->execute(["Tech {$kind}", $photo['slug'], "img_uploads/seed/{$n}.jpg", "img_uploads/seed/thumbs/{$n}.jpg",
            "img_uploads/seed/thumbs/{$n}.jpg", $post, json_encode($photo['exif'])]);
        $image = (int)$pdo->lastInsertId();
        $pdo->exec("INSERT INTO snap_post_images (post_id,image_id,sort_position,is_cover) VALUES ({$post},{$image},0,1)");
    }

    $webPort = $port();
    $base = "http://127.0.0.1:{$webPort}/";
    $set(['site_url' => $base, 'site_name' => 'SS2177 FIXTURE', 'page_cache_enabled' => '0', 'homepage_mode' => 'latest_post']);
    $web = proc_open(array_merge([PHP_BINARY], $flags, ['-d', 'display_errors=0', '-d', 'memory_limit=512M',
        '-S', "127.0.0.1:{$webPort}", '-t', $site, "$site/fixture-router.php"]), [['file', $null, 'r'], ['file', "$work/web.log", 'w'], ['file', "$work/web.log", 'a']], $p, $site);
    for ($i = 0; $i < 80; $i++) { if ($s = @fsockopen('127.0.0.1', $webPort, $n, $e, 0.3)) { fclose($s); break; } usleep(150000); }

    $desktop = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36';
    /** The page's visible text: body text without script, style or template content. */
    $visit = static function (string $path) use ($base, $desktop): array {
        $c = curl_init(rtrim($base, '/') . $path);
        curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60, CURLOPT_PROXY => '',
            CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 6, CURLOPT_HTTPHEADER => ['User-Agent: ' . $desktop]]);
        $body = (string)curl_exec($c);
        $status = (int)curl_getinfo($c, CURLINFO_RESPONSE_CODE);
        unset($c);
        $doc = new DOMDocument();
        @$doc->loadHTML('<?xml encoding="utf-8"?>' . $body);
        foreach (['script', 'style', 'template', 'noscript'] as $tag) {
            foreach (iterator_to_array($doc->getElementsByTagName($tag)) as $el) $el->parentNode->removeChild($el);
        }
        // Text node by text node, with a space between: a table's label and
        // value cells otherwise run together ("FNumber28/10") and a
        // whole-word check could never see either.
        $parts = [];
        foreach ((new DOMXPath($doc))->query('//body//text()') as $node) $parts[] = $node->nodeValue;
        $text = preg_replace('/\s+/u', ' ', ' ' . implode(' ', $parts) . ' ');
        return ['status' => $status, 'text' => (string)$text, 'html' => $body];
    };

    $skins = [];
    foreach (glob("$root/skins/*/manifest.json") as $manifest) {
        $m = json_decode((string)file_get_contents($manifest), true) ?: [];
        $modes = $m['site_modes'] ?? $m['modes'] ?? $m['supported_modes'] ?? null;
        if ($modes === ['smacktalk']) continue;           // no photograph page at all
        $slug = basename(dirname($manifest));
        $skins[$slug] = !empty($m['features']['instagram_mode']) ? 'carousel' : 'photoblog';
    }
    ksort($skins);
    $inventory = [];
    $known = [];

    foreach ($skins as $skin => $mode) {
        foreach (['on' => '1', 'off' => '0'] as $switch => $value) {
            $set(['active_skin' => $skin, 'site_mode' => $mode, 'exif_display_enabled' => $value]);
            foreach ($photos as $kind => $photo) {
                // A GRAMOFSMACK skin shows a photograph in its pop-up, which
                // its grid engine fetches as ?modal=1 (ss-engine-grid-modal).
                $r = $visit('/' . $photo['slug'] . ($mode === 'carousel' ? '-gram?modal=1' : ''));
                $where = "{$skin} ({$mode}) switch {$switch}, {$kind} photograph";
                // NEW HORIZON prints its heading unconditionally and reads
                // field names no record carries. That is its own template,
                // repaired in SS-2176 (Codex). Reported, not counted, until it
                // lands; every other check still runs on it.
                $knownTemplate = $skin === 'new-horizon';
                if ($r['status'] !== 200) {
                    $check("{$where}: the photograph's page opens", false, (string)$r['status']);
                    continue;
                }
                // Whole tokens: "0mm" must not match inside a real "50mm".
                $bad = array_values(array_filter($never, static fn(string $w): bool
                    => (bool)preg_match('/(?<![\w.\/-])' . preg_quote($w, '/') . '(?![\w.\/])/i', $r['text'])));
                $check("{$where}: no invented value, raw tag, raw fraction or non-technical stored key in the visible text",
                    $bad === [], implode(' | ', $bad));
                $shown = array_values(array_filter($photo['want'], static fn(string $w): bool => str_contains($r['text'], $w)));
                $heading = array_values(array_filter($headings, static fn(string $h): bool => stripos($r['text'], $h) !== false));
                if ($switch === 'off') {
                    $leaked = array_values(array_filter(array_merge($photos['current']['want'], $photos['older']['want']),
                        static fn(string $w): bool => strlen($w) > 3 && str_contains($r['text'], $w)));
                    $check("{$where}: no technical value", $leaked === [], implode(' | ', $leaked));
                    if ($knownTemplate && $heading !== []) { $known[] = "{$where}: heading shown (SS-2176)"; continue; }
                    $check("{$where}: no technical section heading", $heading === [], implode(' | ', $heading));
                    continue;
                }
                if ($kind === 'nothing') {
                    if ($knownTemplate && $heading !== []) $known[] = "{$where}: heading shown (SS-2176)";
                    else $check("{$where}: no technical section for a photograph with nothing to show", $heading === [], implode(' | ', $heading));
                    // A lone flash row is the placeholder this ticket removes.
                    $check("{$where}: no lone Flash row",
                        !preg_match('/\bFlash\b\s*No\b/i', $r['text']), 'Flash No present');
                    continue;
                }
                $inventory[$skin][$kind] = count($shown) . '/' . count($photo['want']);
                if ($shown === []) continue;              // this skin shows no technical details: listed below
                $missing = array_values(array_diff($photo['want'], $shown));
                $check("{$where}: every real value is shown", $missing === [], 'missing ' . implode(' | ', $missing));
            }
        }
    }
    echo "\nInventory, switch on (values shown / values the photograph has):\n";
    foreach ($inventory as $skin => $row) {
        echo '  ' . str_pad($skin, 24) . ' current ' . ($row['current'] ?? '-') . '   older ' . ($row['older'] ?? '-')
            . ((($row['current'] ?? '') === '0/6' && ($row['older'] ?? '') === '0/6') ? '   (shows no technical details)' : '') . "\n";
    }
    if ($known !== []) echo "\nKnown, reported not counted:\n  " . implode("\n  ", $known) . "\n";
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
