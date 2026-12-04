<?php
declare(strict_types=1);
// SNAPSMACK_EOF_HEADER
// Last non-empty line must be the PHP SNAPSMACK EOF marker.

/**
 * SS-1315, second half. An ASYMMETRIC mosaic must load the mosaic engine.
 *
 * On someshitifound (1013D, STANLEY) the post "way too early for this shit"
 * carried [mosaic:1], layout asymmetric. The parser rendered it as
 *   <div class="snap-mosaic" data-mosaic="[...]">
 * but snapsmack_assets_required_by_content() looked only for
 * "snap-mosaic-wall" -- the WALL layouts' class. So the page shipped neither
 * ss-engine-mosaic.js nor its stylesheet, the container stayed at zero height,
 * and the photographs showed as bare stacked images (Codex 11898/11900).
 *
 * The original SS-1315 test fed the helper a hand-written wall fragment, so it
 * never saw the asymmetric shape. This one renders the mosaic with the REAL
 * parser, for every layout the parser accepts, and hands that output to the
 * real helper -- the way index.php and public-runtime.php call it.
 */

if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
    echo "SKIP asymmetric mosaic engine: PDO SQLite is unavailable.\n";
    exit(0);
}

require_once __DIR__ . '/../core/trusted-html.php';
require_once __DIR__ . '/../core/parser.php';
require_once __DIR__ . '/../core/public-runtime.php';

$fails = 0;
$check = static function (string $what, bool $ok) use (&$fails): void {
    echo ($ok ? 'PASS ' : 'FAIL ') . $what . "\n";
    if (!$ok) $fails++;
};

$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec("CREATE TABLE snap_mosaics (
    id INTEGER PRIMARY KEY, asset_ids TEXT, focus_positions TEXT, gap INTEGER,
    emphasis TEXT, layout TEXT, gallery_shuffle INTEGER DEFAULT 0
)");
$pdo->exec("CREATE TABLE snap_images (
    id INTEGER PRIMARY KEY, img_file TEXT, img_thumb_aspect TEXT,
    img_title TEXT, img_alt TEXT, img_width INTEGER, img_height INTEGER
)");
$pdo->exec("INSERT INTO snap_images VALUES
    (1, 'media/a.jpg', '', 'A', '', 1200, 800),
    (3, 'media/b.jpg', '', 'B', '', 800, 1200),
    (4, 'media/c.jpg', '', 'C', '', 1200, 800),
    (5, 'media/d.jpg', '', 'D', '', 1200, 900)");

$layouts = ['asymmetric', 'one-left', 'one-right', 'three-across', 'one-top',
            'columns', 'rows', 'square', 'masonry', 'one-column'];
$insert = $pdo->prepare("INSERT INTO snap_mosaics (id, asset_ids, gap, emphasis, layout) VALUES (?, '[1,3,4,5]', 4, 'landscape', ?)");
foreach ($layouts as $i => $layout) $insert->execute([$i + 1, $layout]);

$parser = new SnapSmack($pdo);
$need = static fn(string $html): array => snapsmack_assets_required_by_content(
    ['kind' => 'post', 'item' => ['content' => $html]]);

// --- THE INCIDENT: the exact someshitifound shape --------------------------
$html = (string)$parser->parseContent('<p>[mosaic:1]</p>');
$check('the parser renders the asymmetric mosaic as .snap-mosaic[data-mosaic] (the shape under test)',
    str_contains($html, 'class="snap-mosaic"') && str_contains($html, 'data-mosaic="')
    && !str_contains($html, 'snap-mosaic-wall'));
$got = $need($html);
$check('AN ASYMMETRIC MOSAIC LOADS THE MOSAIC ENGINE',
    in_array('asset:public:ss-engine-mosaic', $got['scripts'], true));
$check('and its stylesheet, without which the container has zero height',
    in_array('asset:public:ss-engine-mosaic:css', $got['styles'], true));
$check('and the lightbox, so its photographs open',
    in_array('asset:public:ss-engine-lightbox', $got['scripts'], true));

// --- every layout the parser accepts ---------------------------------------
foreach ($layouts as $i => $layout) {
    $got = $need((string)$parser->parseContent('[mosaic:' . ($i + 1) . ']'));
    $check("layout {$layout}: mosaic engine and stylesheet are both requested",
        in_array('asset:public:ss-engine-mosaic', $got['scripts'], true)
        && in_array('asset:public:ss-engine-mosaic:css', $got['styles'], true));
}
$rows = $need((string)snapsmack_trusted_html($parser->parseContent('[mosaic:7]')));
$check('rows load their wall engine and stylesheet after sanitization',
    in_array('asset:public:ss-engine-rows', $rows['scripts'], true)
    && in_array('asset:public:ss-engine-scroll-wall', $rows['styles'], true));
$columns = $need((string)snapsmack_trusted_html($parser->parseContent('[mosaic:6]')));
$check('columns load their wall engine and stylesheet after sanitization',
    in_array('asset:public:ss-engine-columns', $columns['scripts'], true)
    && in_array('asset:public:ss-engine-scroll-wall', $columns['styles'], true));

// --- the same, after the public sanitizer, as the page actually serves it ---
$got = $need((string)snapsmack_trusted_html((string)$parser->parseContent('[mosaic:1]')));
$check('after snapsmack_trusted_html the asymmetric mosaic still loads its engine',
    in_array('asset:public:ss-engine-mosaic', $got['scripts'], true));

// --- the SMACKTALK shape STANLEY uses: index.php passes rendered_content ----
$got = snapsmack_assets_required_by_content(['kind' => 'post',
    'rendered_content' => snapsmack_trusted_html((string)$parser->parseContent('<p>[mosaic:1]</p>'))]);
$check('the smacktalk response (rendered_content, sanitized) loads the engine and stylesheet',
    in_array('asset:public:ss-engine-mosaic', $got['scripts'], true)
    && in_array('asset:public:ss-engine-mosaic:css', $got['styles'], true));

// --- and still nothing for content that has no mosaic ----------------------
$got = $need('<p>Words about a mosaic, and the attribute name data-mosaic in prose.</p>');
$check('prose that merely MENTIONS data-mosaic loads no engine',
    $got['scripts'] === [] && $got['styles'] === []);
$got = $need('<pre><code>&lt;div class="snap-mosaic" data-mosaic="[]"&gt;</code></pre>');
$check('an ESCAPED snippet of mosaic markup in a code sample loads no engine',
    $got['scripts'] === [] && $got['styles'] === []);

echo "\n";
if ($fails) { echo "FAILED ({$fails})\n"; exit(1); }
echo "ALL PASS\n";

// NOT CHECKED here: the rendered page in a browser. That is the fixture run.

// ===== SNAPSMACK EOF =====
