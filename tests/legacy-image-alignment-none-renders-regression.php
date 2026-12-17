<?php
/**
 * SS-1314. Old posts store image tokens with the alignment "none". The image
 * pattern accepted only left, center and right, so the whole token failed to
 * match and was printed to readers as text.
 *
 * EXECUTED: the real parser renders the tokens, against one fixture image, and
 * the real cover lookup reads them, against a photograph turned on disk.
 *
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 */
declare(strict_types=1);

// The cover checks turn a real photograph, and GD is not loaded by default on
// every machine. Load it and run again. It fails below if that did not work; it
// never skips.
if (!extension_loaded('gd') && getenv('SS1314_WITH_GD') === false) {
    putenv('SS1314_WITH_GD=1');
    passthru(escapeshellarg(PHP_BINARY) . ' -d extension=gd ' . escapeshellarg(__FILE__), $code);
    exit($code);
}
require_once __DIR__ . '/../core/parser.php';
require_once __DIR__ . '/../core/longform-image-rotation.php';

$fails = [];
$check = static function (string $what, bool $ok) use (&$fails): void {
    if (!$ok) $fails[] = $what;
    echo ($ok ? 'PASS ' : 'FAIL ') . $what . "\n";
};

$row = ['path' => 'img_uploads/2026/photo.jpg', 'name' => 'Photo', 'title' => 'Photo',
        'alt' => 'A photograph', 'width' => 1600, 'height' => 1067];
$pdo = new class($row) extends PDO {
    private array $row;
    public function __construct(array $row) { $this->row = $row; }
    public function query(string $q, ?int $m = null, mixed ...$a): PDOStatement|false {
        throw new PDOException('no settings table in this regression');
    }
    public function prepare(string $q, array $o = []): PDOStatement|false {
        return new class($this->row) extends PDOStatement {
            private array $row;
            public function __construct(array $row) { $this->row = $row; }
            public function execute(?array $p = null): bool { return true; }
            public function fetch(int $m = PDO::FETCH_DEFAULT, int $c = PDO::FETCH_ORI_NEXT, int $o = 0): mixed {
                return $this->row;
            }
        };
    }
};
$p = new SnapSmack($pdo);

// Each legacy token must render exactly as the same token with center does.
foreach ([
    '[img:g5|full|none]'               => '[img:g5|full|center]',
    '[img:5|small|none]'               => '[img:5|small|center]',
    '[img:g5|full|none|50]'            => '[img:g5|full|center|50]',
    '[img:g5|full|NONE]'               => '[img:g5|full|center]',
    '[img:5|small|none|30|decorative]' => '[img:5|small|center|30|decorative]',
] as $legacy => $modern) {
    $html = $p->parseContent($legacy);
    $check("{$legacy} renders an image", str_contains($html, '<img '));
    $check("{$legacy} leaves no token in the page", !str_contains($html, '[img:'));
    $check("{$legacy} renders the same as {$modern}", $html === $p->parseContent($modern));
}

// The report was a token inside running prose.
$prose = $p->parseContent("<p>Before</p>\n[img:g5|full|none]\n<p>After</p>");
$check('inside prose the image renders and the words around it stay',
    str_contains($prose, '<img ') && str_contains($prose, 'Before') && str_contains($prose, 'After') && !str_contains($prose, '[img:'));

// What worked before still does, and nonsense is still not an image.
$check('left is still left', str_contains($p->parseContent('[img:g5|full|left]'), 'align-left'));
$check('right is still right', str_contains($p->parseContent('[img:g5|full|right]'), 'align-right'));
$check('an unknown alignment is still not accepted', !str_contains($p->parseContent('[img:g5|full|sideways]'), '<img '));

// THE COVER. snapsmack_longform_cover_rendition() reads the same pattern to find
// how the owner turned the cover photo inside the post. Missing a "none" token
// there shows the cover unturned. Real files, turned by the real writer.
$check('GD is loaded, so a photograph can really be turned', function_exists('imagecreatetruecolor'));
$site = sys_get_temp_dir() . '/ss1314_cover_' . bin2hex(random_bytes(4));
$source = 'img_uploads/cover.jpg';
mkdir($site . '/img_uploads', 0755, true);
try {
    imagejpeg(imagecreatetruecolor(800, 600), $site . '/' . $source, 85);
    $db = new PDO('sqlite::memory:');
    $db->exec('CREATE TABLE snap_images (id INTEGER PRIMARY KEY, img_file TEXT)');
    $db->exec("INSERT INTO snap_images VALUES (7, 'img_uploads/cover.jpg')");
    foreach ([90, 180] as $angle) snapsmack_write_longform_rotation($db, $site, 7, true, $angle);
    $cover = static fn(string $content): ?array => snapsmack_longform_cover_rendition($content, 7, $source, $site);

    $turned = $cover('[img:g7|full|none|100|r90]');
    $check('a cover written with none and turned 90 shows the turned file',
        ($turned['img_file'] ?? '') === 'img_uploads/longform-rotations/r90/img_uploads/cover.jpg');
    $check('and it is the turned shape, 600x800',
        [$turned['img_width'] ?? 0, $turned['img_height'] ?? 0] === [600, 800]);
    $check('and it is the same answer as center gives', $turned !== null && $turned === $cover('[img:g7|full|center|100|r90]'));
    $check('a cover written with none and not turned stays the original', $cover('[img:g7|full|none]') === null);
    $check('none turned 90 and center turned 180 disagree, so the original is kept',
        $cover('[img:g7|full|none|r90] [img:g7|full|center|r180]') === null);
    $check('a turned none token for another photograph does not turn this cover', $cover('[img:g8|full|none|r90]') === null);
} finally {
    $walk = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($site, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($walk as $item) $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
    rmdir($site);
}

if ($fails) { echo 'FAILED (' . count($fails) . "):\n  - " . implode("\n  - ", $fails) . "\n"; exit(1); }
echo "SS-1314: legacy image alignment none renders as a centred image\n";
// ===== SNAPSMACK EOF =====
