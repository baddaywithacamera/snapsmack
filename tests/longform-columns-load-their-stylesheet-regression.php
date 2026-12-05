<?php
declare(strict_types=1);

/**
 * SS-1793 — a long-form post with a [columns] block loads columns.css.
 *
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 *
 * Sean's "It started with a rant" (mccormickphotography, ALFRED, 1015D) has a
 * [columns=3] block of three [img:…|full|center|100] images. Strict output never
 * linked assets/css/columns.css, the only thing that makes .snapsmack-columns a
 * grid, so the columns stacked and each image filled the whole post width
 * (Codex 12955-12957: 800px each instead of 248).
 *
 * EXECUTED: the real snapsmack_assets_required_by_content(), which both strict
 * controllers call (index.php for SMACKTALK skins such as ALFRED,
 * snapsmack_public_runtime() for the rest).
 */

$root = dirname(__DIR__);
$checks = 0; $fails = [];
$check = static function (string $what, bool $ok) use (&$checks, &$fails): void {
    $checks++;
    echo ($ok ? '  PASS  ' : '  FAIL  ') . $what . "\n";
    if (!$ok) { $fails[] = $what; }
};

require_once $root . '/core/public-runtime.php';
require_once $root . '/core/asset-registry.php';
$need = static fn (array $r): array => snapsmack_assets_required_by_content($r);

$RENDERED = '<div class="snapsmack-columns cols-3">' . "\n"
    . '<div class="snapsmack-col"><img src="/a.jpg"></div><div class="snapsmack-col"><img src="/b.jpg"></div>'
    . '<div class="snapsmack-col"><img src="/c.jpg"></div></div>';
$RAW = "Intro.\n\n[columns=3]\n[img:1|full|center|100]\n[col]\n[img:2|full|center|100]\n[/columns]";

echo "\n-- the reported fault --\n";
$check('a long-form POST whose rendered content has a columns block loads the columns stylesheet',
    in_array('asset:public:columns', $need(['kind' => 'post', 'rendered_content' => $RENDERED])['styles'], true));
$check('so does one where only the raw [columns] shortcode is in the item',
    in_array('asset:public:columns', $need(['kind' => 'post', 'item' => ['content' => $RAW]])['styles'], true));
$check('the handle resolves to the real stylesheet, assets/css/columns.css',
    (snapsmack_asset_by_handle('asset:public:columns')['path'] ?? '') === 'assets/css/columns.css');

echo "\n-- and only when it is needed --\n";
$check('a post with no columns does not load it',
    !in_array('asset:public:columns', $need(['kind' => 'post', 'item' => ['content' => '<p>Words and [img:3|full|center|100].</p>']])['styles'], true));
$check('a page that merely names a class like it does not load it',
    !in_array('asset:public:columns', $need(['kind' => 'post', 'item' => ['content' => '<p>snapsmack-columns is a class name.</p>']])['styles'], true));

echo "\n-- both strict controllers ask this function --\n";
$index = (string)file_get_contents($root . '/index.php');
$runtime = (string)file_get_contents($root . '/core/public-runtime.php');
$check('the SMACKTALK path (ALFRED, STANLEY, TELEGRAM, TILEZ, WRITING WITH IMPACT) merges its result',
    str_contains($index, 'snapsmack_assets_required_by_content($_smacktalk)'));
$check('and so does the public runtime', str_contains($runtime, 'snapsmack_assets_required_by_content($response)'));

echo "\n";
if ($fails) {
    echo 'FAILED (' . count($fails) . " of {$checks}):\n";
    foreach ($fails as $f) { echo "  - $f\n"; }
    exit(1);
}
echo "SS-1793: long-form columns load their stylesheet ({$checks} checks)\n";

// ===== SNAPSMACK EOF =====
