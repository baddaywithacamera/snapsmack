<?php
/**
 * SS-1314. Old posts store image tokens with the alignment "none". The image
 * pattern accepted only left, center and right, so the whole token failed to
 * match and was printed to readers as text.
 *
 * EXECUTED: the real parser renders the tokens, against one fixture image.
 *
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 */
declare(strict_types=1);
require_once __DIR__ . '/../core/parser.php';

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

if ($fails) { echo 'FAILED (' . count($fails) . "):\n  - " . implode("\n  - ", $fails) . "\n"; exit(1); }
echo "SS-1314: legacy image alignment none renders as a centred image\n";
// ===== SNAPSMACK EOF =====
