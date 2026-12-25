<?php
/**
 * SS-1094. A GRAMOFSMACK (carousel) site registers no archive route.
 *
 * The route-alias builder (core/public-route-aliases.php) skips archive menu
 * items on a carousel site, because a carousel landing page already IS its
 * archive. It decided "carousel" by reading $manifest['site_mode'], a key no
 * skin manifest has ever declared -- they declare a `modes` ARRAY of what the
 * skin supports. So the skip never ran: on a carousel site whose saved menu
 * holds an archive item, the alias table mapped the label-derived
 * /archive-view and the conventional /images to the archive view.
 *
 * MEASURED ON 4e6d1eb1b BEFORE THE REPAIR: Part 1 failed 20 checks (two per
 * carousel skin). Part 2 passed: a visitor already reached no archive,
 * because the public controller sends any archive request on an
 * instagram_mode skin home (72808f8dc, the first half of SS-1094). Part 2 is
 * here so that stays true; Part 1 is what catches the dead guard.
 *
 * The site's mode is the snap_settings value site_mode, and that is what the
 * menu builder in core/skin-view-model.php already reads. The fix reads the
 * same value.
 *
 * PART 1 drives the real builders with every REAL skin manifest in skins/:
 * every skin whose manifest lists "carousel" in modes, on a carousel site,
 * gets no archive alias, no /images, and no Archive menu item; a photoblog
 * site keeps all three. Because the manifests are the real ones, the check
 * fails if the guard goes back to reading a key no manifest declares.
 *
 * PART 2 builds a real site (real MariaDB, real index.php under php -S with a
 * router that does what core/htaccess-template does) and requests the
 * archive addresses on a carousel site under each carousel skin and on a
 * photoblog site:
 *   /archive-view and /images  must NOT serve an archive on a carousel site,
 *                              and must on a photoblog site;
 *   /archive.php, /?view=archive  must still send a carousel visitor home;
 *   the landing page's navigation must carry no archive link on a carousel
 *                              site and one on a photoblog site.
 * /archive itself is MEASURED AND PRINTED, NOT ASSERTED: whether the bare
 * /archive route should refuse a carousel site is an open owner decision on
 * the ticket (PM 11040), and this repair does not make it.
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
if ($needs && getenv('SNAPSMACK_CARARCH_REEXEC') !== '1') {
    putenv('SNAPSMACK_CARARCH_REEXEC=1');
    putenv('SNAPSMACK_CARARCH_FLAGS=' . implode(' ', $flags));
    passthru(escapeshellarg(PHP_BINARY) . ' ' . implode(' ', $flags) . ' ' . escapeshellarg(__FILE__), $code);
    exit($code);
}
if ($needs) { fwrite(STDERR, 'FAIL: PHP lacks ' . implode(', ', $needs) . "\n"); exit(1); }
$flags = array_values(array_filter(explode(' ', (string)getenv('SNAPSMACK_CARARCH_FLAGS'))));

$fails = [];
$checks = 0;
$check = static function (string $what, bool $ok, string $saw = '') use (&$fails, &$checks): void {
    $checks++;
    if (!$ok) $fails[] = $what;
    echo ($ok ? 'PASS ' : 'FAIL ') . $what . ($ok ? '' : "   [{$saw}]") . "\n";
};

// The menu an owner saves from Menu Manager: the CMS defaults, plus an old
// custom archive.php record of the kind the legacy endpoint scheme left.
$savedMenu = json_encode([
    ['type' => 'home', 'label' => 'Home', 'active' => true],
    ['type' => 'image_archive', 'label' => 'Archive View', 'active' => true],
    ['type' => 'custom', 'label' => 'Old Archive', 'url' => '/archive.php', 'active' => true],
    ['type' => 'blogroll', 'label' => 'Blogroll', 'active' => true],
], JSON_THROW_ON_ERROR);

// ── PART 1: the real builders, every real manifest ──────────────────────────
require_once $root . '/core/public-route-aliases.php';
require_once $root . '/core/skin-view-model.php';

$carouselSkins = [];
$photoblogSkins = [];
foreach (glob($root . '/skins/*/manifest.json') as $file) {
    $manifest = json_decode((string)file_get_contents($file), true);
    if (!is_array($manifest)) continue;
    $slug = basename(dirname($file));
    $modes = is_array($manifest['modes'] ?? null) ? $manifest['modes'] : [];
    if (in_array('carousel', $modes, true)) $carouselSkins[$slug] = $manifest;
    if (in_array('photoblog', $modes, true)) $photoblogSkins[$slug] = $manifest;
}
$check('the tree has carousel skins to check', count($carouselSkins) > 0, (string)count($carouselSkins));
$check('the tree has photoblog skins to check', count($photoblogSkins) > 0, (string)count($photoblogSkins));

// No pages table: these checks are about the built-in items.
$noPages = new class extends PDO {
    public function __construct() {}
    public function query(string $q, ?int $m = null, mixed ...$a): PDOStatement|false {
        throw new PDOException('no pages in this check');
    }
};
$menuUrls = static function (array $nav) use (&$menuUrls): array {
    $out = [];
    foreach ($nav as $item) {
        $out[] = (string)($item['url'] ?? '');
        if (is_array($item['children'] ?? null)) $out = array_merge($out, $menuUrls($item['children']));
    }
    return $out;
};
$archiveHref = static fn(string $url): bool => (bool)preg_match('#/(archive|archive-view|images|old-archive)(?:[/?\#]|$)|archive\.php|view=archive#i', $url);

foreach (['carousel' => $carouselSkins, 'photoblog' => $photoblogSkins] as $mode => $skins) {
    foreach ($skins as $slug => $manifest) {
        $settings = ['site_mode' => $mode, 'nav_menu_json' => $savedMenu, 'archive_layout' => 'square'];
        $aliases = snapsmack_public_route_aliases($settings, $manifest);
        $hasArchive = in_array('archive', $aliases, true);
        $nav = snapsmack_prepare_skin_navigation($noPages, $settings, $manifest);
        $urls = array_values(array_filter($menuUrls($nav), $archiveHref));
        if ($mode === 'carousel') {
            $check("{$slug} on a carousel site: no archive route alias", !$hasArchive, json_encode($aliases));
            $check("{$slug} on a carousel site: no /images path", !isset($aliases['images']), json_encode($aliases));
            $check("{$slug} on a carousel site: no archive item in the menu", $urls === [], json_encode($urls));
        } else {
            $check("{$slug} on a photoblog site: the archive route alias is kept",
                ($aliases['archive-view'] ?? '') === 'archive' && ($aliases['images'] ?? '') === 'archive', json_encode($aliases));
            $check("{$slug} on a photoblog site: the menu keeps its archive item", $urls !== [], json_encode($menuUrls($nav)));
        }
    }
}

// ── PART 2: a real site ─────────────────────────────────────────────────────
$bin = (string)getenv('SNAPSMACK_MARIADB_BIN');
$exe = PHP_OS_FAMILY === 'Windows' ? '.exe' : '';
$tool = static fn(string $name): string => $bin . DIRECTORY_SEPARATOR . $name . $exe;
foreach (['mariadb-install-db', 'mariadbd', 'mariadb'] as $name) {
    if ($bin === '' || !is_file($tool($name))) {
        fwrite(STDERR, "FAIL: SNAPSMACK_MARIADB_BIN does not hold {$name}. This test does not skip.\n");
        exit(1);
    }
}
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

$work = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'cararch-' . bin2hex(random_bytes(4));
$site = "$work/site";
mkdir("$work/sessions", 0777, true);
$null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
$db = $web = null;
$measured = [];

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
    $pdo->exec('CREATE DATABASE cararch CHARACTER SET utf8mb4');
    $load = proc_open([$tool('mariadb'), '-h127.0.0.1', "-P{$dbPort}", '-uroot', '--batch', 'cararch'],
        [['file', "$root/database/schema/snapsmack_canonical.sql", 'r'], ['file', "$work/db.log", 'a'], ['file', "$work/db.log", 'a']],
        $p, null, ['MYSQL_PWD' => $secret] + getenv());
    if (proc_close($load) !== 0) throw new RuntimeException('the schema did not load');
    $pdo->exec('USE cararch');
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
    foreach (glob("$root/*.php") as $f) copy($f, "$site/" . basename($f));
    file_put_contents("$site/core/db.php", "<?php\nrequire_once __DIR__ . '/constants.php';\n\$pdo = new PDO('mysql:host=127.0.0.1;port={$dbPort};dbname=cararch;charset=utf8mb4','root','{$secret}',"
        . "[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]);\n");
    // What core/htaccess-template does for the addresses this test opens: a
    // real file is served as itself, any other single segment goes to
    // index.php?name=<segment>. Exists only in this throwaway copy.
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

    // Three published photographs, each its own post.
    @mkdir("$site/img_uploads/seed/thumbs", 0777, true);
    for ($n = 1; $n <= 3; $n++) {
        $img = imagecreatetruecolor(1200, 800);
        imagefill($img, 0, 0, imagecolorallocate($img, 40 * $n, 90, 140));
        imagejpeg($img, "$site/img_uploads/seed/{$n}.jpg", 80);
        imagejpeg($img, "$site/img_uploads/seed/thumbs/{$n}.jpg", 80);
        $pdo->exec("INSERT INTO snap_posts (title,slug,post_type,status,user_id) VALUES ('Seed {$n}','seed-{$n}','carousel','published',9)");
        $post = (int)$pdo->lastInsertId();
        $pdo->exec("INSERT INTO snap_images (img_title,img_slug,img_file,img_thumb_square,img_thumb_aspect,img_status,img_date,img_width,img_height,post_id)"
            . " VALUES ('Seed {$n}','seed-{$n}','img_uploads/seed/{$n}.jpg','img_uploads/seed/thumbs/{$n}.jpg','img_uploads/seed/thumbs/{$n}.jpg','published',DATE_SUB(NOW(), INTERVAL {$n} DAY),1200,800,{$post})");
        $image = (int)$pdo->lastInsertId();
        $pdo->exec("INSERT INTO snap_post_images (post_id,image_id,sort_position,is_cover) VALUES ({$post},{$image},0,1)");
    }

    $webPort = $port();
    $base = "http://127.0.0.1:{$webPort}/";
    $set(['site_url' => $base, 'site_name' => 'CAROUSEL ARCHIVE FIXTURE', 'archive_layout' => 'square',
        'blogroll_enabled' => '1', 'homepage_mode' => 'latest_post', 'page_cache_enabled' => '0',
        'nav_menu_json' => $savedMenu]);
    $web = proc_open(array_merge([PHP_BINARY], $flags, ['-d', 'display_errors=0', '-d', 'log_errors=1', '-d', "error_log={$work}/php-errors.log", '-d', 'memory_limit=512M',
        '-S', "127.0.0.1:{$webPort}", '-t', $site, "$site/fixture-router.php"]), [['file', $null, 'r'], ['file', "$work/web.log", 'w'], ['file', "$work/web.log", 'a']], $p, $site);
    for ($i = 0; $i < 80; $i++) { if ($s = @fsockopen('127.0.0.1', $webPort, $n, $e, 0.3)) { fclose($s); break; } usleep(150000); }

    /** Open an address, follow redirects; report where it landed and what drew it. */
    $visit = static function (string $path, string $tag = '') use ($base): array {
        $c = curl_init(rtrim($base, '/') . $path);
        curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60, CURLOPT_PROXY => '',
            CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 6,
            CURLOPT_HTTPHEADER => ['User-Agent: Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36']]);
        $body = (string)curl_exec($c);
        $status = (int)curl_getinfo($c, CURLINFO_RESPONSE_CODE);
        $final = (string)curl_getinfo($c, CURLINFO_EFFECTIVE_URL);
        unset($c);
        if (($dump = (string)getenv('SNAPSMACK_CARARCH_DUMP')) !== '') {
            @mkdir($dump, 0777, true);
            file_put_contents($dump . '/' . preg_replace('/[^a-z0-9]+/i', '_', $tag . $path) . '.html', $body);
        }
        return ['status' => $status, 'final' => '/' . ltrim(substr($final, strlen(rtrim($base, '/'))), '/'), 'body' => $body];
    };
    // Every link on the page, as a visitor would find them.
    $pageHrefs = static function (string $body): array {
        $doc = new DOMDocument();
        @$doc->loadHTML($body);
        $hrefs = [];
        foreach ((new DOMXPath($doc))->query('//a[@href]') as $a) $hrefs[] = (string)$a->getAttribute('href');
        return $hrefs;
    };
    // The saved menu's Blogroll item, to prove the landing printed the menu
    // at all -- otherwise "no archive link" would pass on a page with no menu.
    $menuPrinted = static fn(array $hrefs): bool => (bool)preg_grep('#/blogroll$#', $hrefs);
    $describe = static fn(array $r): string => "{$r['status']} at {$r['final']}";

    // Photoblog sites first: the archive addresses are real there.
    foreach (array_keys($photoblogSkins) as $slug) {
        $set(['site_mode' => 'photoblog', 'active_skin' => $slug]);
        foreach (['/archive-view', '/images'] as $path) {
            $r = $visit($path, $slug);
            $check("photoblog ({$slug}): {$path} serves the archive",
                $r['status'] === 200 && in_array($r['final'], [$path, '/archive'], true), $describe($r));
        }
        $hrefs = $pageHrefs($visit('/', $slug)['body']);
        if ($menuPrinted($hrefs)) {
            $check("photoblog ({$slug}): the landing page menu links the archive",
                array_filter($hrefs, $archiveHref) !== [], json_encode($hrefs));
        } else {
            echo "NOTE photoblog ({$slug}): the latest_post landing prints no menu; its menu is not checked here\n";
        }
    }

    foreach (array_keys($carouselSkins) as $slug) {
        $set(['site_mode' => 'carousel', 'active_skin' => $slug]);
        $home = $visit('/', $slug);
        $check("carousel ({$slug}): the landing page answers", $home['status'] === 200, $describe($home));
        $hrefs = $pageHrefs($home['body']);
        $check("carousel ({$slug}): the landing page prints the saved menu", $menuPrinted($hrefs), json_encode($hrefs));
        $links = array_values(array_filter($hrefs, $archiveHref));
        $check("carousel ({$slug}): the landing page has no archive link", $links === [], json_encode($links));
        foreach (['/archive-view', '/images'] as $path) {
            $r = $visit($path, $slug);
            // Refused (404) or sent to the landing page; never an archive.
            $check("carousel ({$slug}): {$path} does not serve an archive",
                $r['status'] === 404 || ($r['status'] === 200 && $r['final'] === '/'), $describe($r));
        }
        foreach (['/archive.php', '/?view=archive'] as $path) {
            $r = $visit($path);
            $check("carousel ({$slug}): {$path} still sends the visitor to the landing page",
                $r['status'] === 200 && $r['final'] === '/', $describe($r));
        }
        $r = $visit('/archive');
        $measured[] = "carousel ({$slug}): /archive answered " . $describe($r);
    }
} catch (Throwable $e) {
    $check('the real site ran', false, $e->getMessage());
} finally {
    if (is_resource($web)) { proc_terminate($web); proc_close($web); }
    if (is_resource($db)) { proc_terminate($db); proc_close($db); }
    usleep(300000);
    if ($fails && is_file("$work/php-errors.log")) {
        fwrite(STDERR, "PHP error log tail:\n" . implode("\n", array_slice(file("$work/php-errors.log", FILE_IGNORE_NEW_LINES) ?: [], -10)) . "\n");
    }
    $erase($work);
}

echo "\nMEASURED, NOT ASSERTED (bare /archive on a carousel site is an open owner decision, PM 11040)\n";
foreach ($measured as $line) echo "  {$line}\n";

if ($fails) { fwrite(STDERR, count($fails) . " of {$checks} failed\n"); exit(1); }
echo "carousel-archive-route-guard-real-install-regression: OK ({$checks} checks)\n";
// ===== SNAPSMACK EOF =====
