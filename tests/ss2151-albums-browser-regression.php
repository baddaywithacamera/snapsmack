<?php
declare(strict_types=1);
/**
 * SS-2151. /albums shows albums with visible names on all 12 affected skins
 * (aurora, game-on, heuristic, instant-camera, jive-turkey, parade,
 * rational-geo, scroll, show-n-tell, sliders, sudden-impact, the-grid) at
 * 1920, 1440 and 1024 viewports, measured in Chromium.
 *
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 */

$root = (string)(getenv('SS2151_SOURCE_ROOT') ?: dirname(__DIR__));
$skins = [
    'aurora', 'game-on', 'heuristic', 'instant-camera', 'jive-turkey', 'parade',
    'rational-geo', 'scroll', 'show-n-tell', 'sliders', 'sudden-impact', 'the-grid',
];

$work = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ss2151-' . bin2hex(random_bytes(4));
mkdir($work, 0777, true);

// Create a minimal valid 1x1 PNG cover image.
$png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAoAAAAKCAIAAAACUFjqAAAADklEQVR4nGP4z8CAB+UAf4gCEQAAAABJRU5ErkJggg==');
$coverFile = $work . DIRECTORY_SEPARATOR . 'cover.png';
file_put_contents($coverFile, $png);

$routerPath = $work . DIRECTORY_SEPARATOR . 'router.php';
$routerCode = <<<'PHP'
<?php
declare(strict_types=1);
define('SNAPSMACK_SKIN_RENDER', true);
$root = getenv('SS2151_ROOT');
$coverFile = getenv('SS2151_COVER');
$uri = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';

if ($uri === '/up/cover.png') {
    header('Content-Type: image/png');
    readfile($coverFile);
    return true;
}
if (str_starts_with($uri, '/assets/') || str_starts_with($uri, '/skins/')) {
    $file = realpath($root . $uri);
    if ($file && str_starts_with($file, realpath($root)) && is_file($file)) {
        $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
        $types = ['css' => 'text/css', 'js' => 'application/javascript', 'png' => 'image/png', 'jpg' => 'image/jpeg', 'svg' => 'image/svg+xml', 'woff2' => 'font/woff2'];
        if (isset($types[$ext])) header('Content-Type: ' . $types[$ext]);
        readfile($file);
        return true;
    }
}
if ($uri === '/albums') {
    foreach (['trusted-html', 'skin-render-helpers', 'skin-view-contract', 'public-repository', 'public-controller'] as $f) {
        require_once "{$root}/core/{$f}.php";
    }
    $skin = (string)($_GET['skin'] ?? 'aurora');
    $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    @$pdo->sqliteCreateFunction('NOW', static fn(): string => gmdate('Y-m-d H:i:s'));
    foreach ([
        'CREATE TABLE snap_settings (setting_key TEXT, setting_val TEXT)',
        'CREATE TABLE snap_pages (id INTEGER, slug TEXT, title TEXT, content TEXT, image_asset TEXT, image_size TEXT, image_align TEXT, image_shadow INT, menu_order INT, created_at TEXT, is_active INT, show_in_nav INT)',
        'CREATE TABLE snap_images (id INTEGER, img_title TEXT, img_alt TEXT, img_slug TEXT, img_file TEXT, img_thumb_square TEXT, img_thumb_aspect TEXT, img_status TEXT, img_date TEXT, exclude_from_archive INT DEFAULT 0, img_width INT DEFAULT 900, img_height INT DEFAULT 600, img_orientation INT DEFAULT 0)',
        'CREATE TABLE snap_albums (id INTEGER, album_name TEXT, album_description TEXT, cover_image_id INT, featured_post_id INT)',
        'CREATE TABLE snap_image_album_map (image_id INT, album_id INT)',
        'CREATE TABLE snap_post_images (post_id INT, image_id INT, sort_position INT)',
        'CREATE TABLE snap_collections (id INTEGER, title TEXT, slug TEXT, description TEXT, default_display TEXT, cover_image_id INT, sort_order INT, created_at TEXT, published INT)',
        'CREATE TABLE snap_collection_items (id INTEGER, collection_id INT, item_type TEXT, item_id INT, sort_order INT)',
        "INSERT INTO snap_images VALUES (1,'Sink','','sink','/up/cover.png','/up/cover.png','/up/cover.png','published','2026-01-01 00:00:00',0,900,600,0)",
        "INSERT INTO snap_albums VALUES (3,'Kitchens & \"Baths\"','',1,NULL),(4,'Ovens','',1,NULL)",
        'INSERT INTO snap_image_album_map VALUES (1,3),(1,4)',
    ] as $sql) $pdo->exec($sql);

    $response = snapsmack_public_controller(new SnapPublicRepository($pdo), snapsmack_public_parse_request(['route' => 'albums']), ['active_skin' => $skin]);
    $view = snapsmack_build_skin_view($response, [
        'site_name' => 'SS2151 Test',
        'language' => 'en',
        'direction' => 'ltr',
        'skin_slug' => $skin,
        'base_style_url' => '/assets/css/public-base.css',
        'skin_style_url' => "/skins/{$skin}/style.css",
        'archive_layout' => 'cropped',
    ]);
    include "{$root}/skins/{$skin}/layout.php";
    return true;
}
http_response_code(404);
echo 'Not found';
return true;
PHP;
file_put_contents($routerPath, $routerCode);

$s = stream_socket_server('tcp://127.0.0.1:0');
$name = (string)stream_socket_get_name($s, false);
fclose($s);
$port = (int)substr($name, strrpos($name, ':') + 1);

putenv("SS2151_ROOT={$root}");
putenv("SS2151_COVER={$coverFile}");
$cmd = [PHP_BINARY, '-S', "127.0.0.1:{$port}", $routerPath];
$null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
$proc = proc_open($cmd, [0 => ['file', $null, 'r'], 1 => ['file', $null, 'w'], 2 => ['file', $null, 'w']], $pipes);
if (!is_resource($proc)) {
    fwrite(STDERR, "FAIL: could not start PHP server\n");
    exit(1);
}

$ready = false;
for ($i = 0; $i < 30; $i++) {
    $fp = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.2);
    if ($fp) { fclose($fp); $ready = true; break; }
    usleep(100000);
}
if (!$ready) {
    proc_terminate($proc);
    fwrite(STDERR, "FAIL: PHP server did not become ready\n");
    exit(1);
}

$nodeScript = $work . DIRECTORY_SEPARATOR . 'check.cjs';
$skinsJson = json_encode($skins);
$js = <<<JS
const { chromium } = require('playwright');
const skins = {$skinsJson};
const widths = [1920, 1440, 1024];
const baseUrl = 'http://127.0.0.1:{$port}';

(async () => {
    const browser = await chromium.launch({ headless: true });
    let failures = 0;
    try {
        for (const skin of skins) {
            for (const width of widths) {
                const page = await browser.newPage({ viewport: { width, height: 900 } });
                const resp = await page.goto(`\${baseUrl}/albums?skin=\${encodeURIComponent(skin)}`, { waitUntil: 'load', timeout: 15000 });
                await page.evaluate(() => Promise.all(Array.from(document.images).map(img => img.complete ? Promise.resolve() : new Promise(r => { img.addEventListener('load', r, { once: true }); img.addEventListener('error', r, { once: true }); setTimeout(r, 3000); }))));
                const status = resp ? resp.status() : 0;
                const result = await page.evaluate(() => {
                    const h1 = document.querySelector('h1');
                    const notFound = h1 && h1.textContent.trim() === 'Not found';
                    const cards = Array.from(document.querySelectorAll('a.ss-album-card'));
                    const details = cards.map(card => {
                        const rect = card.getBoundingClientRect();
                        const img = card.querySelector('img');
                        const titleEl = card.querySelector('.ss-album-card-title');
                        const tRect = titleEl ? titleEl.getBoundingClientRect() : null;
                        const tStyle = titleEl ? getComputedStyle(titleEl) : null;
                        return {
                            href: card.getAttribute('href') || '',
                            cardW: rect.width,
                            cardH: rect.height,
                            imgOk: !!(img && img.complete && img.naturalWidth > 0),
                            titleText: titleEl ? titleEl.textContent.trim() : '',
                            titleW: tRect ? tRect.width : 0,
                            titleH: tRect ? tRect.height : 0,
                            opacity: tStyle ? parseFloat(tStyle.opacity) : 0,
                            visibility: tStyle ? tStyle.visibility : 'none',
                        };
                    });
                    return { notFound, details };
                });
                await page.close();
                const ok = status === 200
                    && !result.notFound
                    && result.details.length === 2
                    && result.details.every(d => d.cardW > 0 && d.cardH > 0 && d.imgOk && d.titleW > 0 && d.titleH > 0 && d.opacity > 0 && d.visibility !== 'hidden')
                    && result.details.some(d => d.titleText === 'Kitchens & "Baths"' && d.href.includes('album=3'))
                    && result.details.some(d => d.titleText === 'Ovens' && d.href.includes('album=4'));
                if (!ok) {
                    failures++;
                    console.log(`FAIL \${skin} @ \${width}px (status=\${status}): ` + JSON.stringify(result));
                } else {
                    console.log(`PASS \${skin} @ \${width}px`);
                }
            }
        }
    } finally {
        await browser.close();
    }
    process.exit(failures > 0 ? 1 : 0);
})();
JS;
file_put_contents($nodeScript, $js);

$nodePath = $root . DIRECTORY_SEPARATOR . 'tools' . DIRECTORY_SEPARATOR . 'browser-tests' . DIRECTORY_SEPARATOR . 'node_modules';
if (!is_dir($nodePath)) {
    $alt = dirname($root) . DIRECTORY_SEPARATOR . 'snapsmack' . DIRECTORY_SEPARATOR . 'tools' . DIRECTORY_SEPARATOR . 'browser-tests' . DIRECTORY_SEPARATOR . 'node_modules';
    if (is_dir($alt)) $nodePath = $alt;
}
if (is_dir($nodePath)) putenv("NODE_PATH={$nodePath}");
passthru('node ' . escapeshellarg($nodeScript), $rc);

proc_terminate($proc);
proc_close($proc);
foreach ([$nodeScript, $routerPath, $coverFile] as $f) @unlink($f);
@rmdir($work);
exit($rc);
// ===== SNAPSMACK EOF =====
