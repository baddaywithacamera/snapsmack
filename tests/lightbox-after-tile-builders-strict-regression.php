<?php
declare(strict_types=1);

// SNAPSMACK_EOF_HEADER
// Last non-empty line must be: // ===== SNAPSMACK EOF =====

/**
 * SS-1803 on the STRICT asset path (Codex 13165/13167): TELEGRAM's manifest
 * declares smack-lightbox, so index.php collected the lightbox first; the
 * mosaic engine the post content needs was appended later and array_unique
 * kept the earlier lightbox. Installed TELEGRAM still emitted lightbox before
 * mosaic and a tapped mosaic photo opened nothing. (tests/lightbox-loads-after-
 * mosaic-browser.cjs proves in Chromium that this order is the fault.)
 *
 * Executed: the real snapsmack_skin_declared_assets() on each skin's real
 * manifest, then the real snapsmack_merge_registered_assets() with the real
 * content requirements for a post carrying a mosaic -- index.php's sequence.
 */

$root = dirname(__DIR__);
if (!defined('BASE_URL')) define('BASE_URL', '/');
if (!defined('SNAPSMACK_VERSION_SHORT')) define('SNAPSMACK_VERSION_SHORT', '0.7');
require_once $root . '/core/asset-registry.php';
require_once $root . '/core/public-runtime.php';

$fail = 0;
$check = static function (bool $ok, string $what) use (&$fail): void {
    echo ($ok ? 'PASS ' : 'FAIL ') . $what . "\n";
    if (!$ok) $fail++;
};
$pos = static function (array $scripts, string $name): int {
    foreach ($scripts as $i => $u) if (preg_match('~assets/js/' . preg_quote($name, '~') . '\.js(\?|$)~', (string)$u)) return $i;
    return -1;
};
$manifest = static fn(string $s): array => json_decode((string)file_get_contents($root . '/skins/' . $s . '/manifest.json'), true) ?: [];

// The content requirement index.php merges for a post body holding a mosaic.
$content = snapsmack_assets_required_by_content(['rendered_content' => '<div class="snap-mosaic" data-mosaic="[]"></div>']);
$check(in_array('asset:public:ss-engine-mosaic', $content['scripts'], true), 'a post with a mosaic requires the mosaic engine');

// TELEGRAM: the manifest declares smack-lightbox (the case that failed).
$tm = $manifest('telegram');
$check(in_array('smack-lightbox', (array)($tm['require_scripts'] ?? []), true), 'TELEGRAM\'s manifest declares smack-lightbox, which is the precondition');
$declared = snapsmack_skin_declared_assets($tm);
$check($pos($declared['scripts'], 'ss-engine-lightbox') > -1, 'and that resolves to the shared lightbox engine');
$merged = snapsmack_merge_registered_assets($declared, $content);
$lb = $pos($merged['scripts'], 'ss-engine-lightbox');
$mo = $pos($merged['scripts'], 'ss-engine-mosaic');
$check($mo > -1 && $lb > $mo, "THE FAULT, TELEGRAM: the lightbox now loads after the mosaic (mosaic #{$mo}, lightbox #{$lb})");
$check(count(array_filter($merged['scripts'], static fn($u) => str_contains((string)$u, 'ss-engine-lightbox.js'))) === 1,
    'it is still loaded once');
$check(count($merged['scripts']) === count(array_unique(array_merge($declared['scripts'], snapsmack_skin_declared_assets(['require_scripts' => $content['scripts']])['scripts']))),
    'nothing is added or removed, only the order changes');

// Every skin whose manifest declares the lightbox, with a mosaic post.
$bad = [];
foreach (glob($root . '/skins/*/manifest.json') as $mf) {
    $slug = basename(dirname($mf));
    $m = json_decode((string)file_get_contents($mf), true);
    if (!is_array($m) || !in_array('smack-lightbox', (array)($m['require_scripts'] ?? []), true)) continue;
    $s = snapsmack_merge_registered_assets(snapsmack_skin_declared_assets($m), $content)['scripts'];
    if ($pos($s, 'ss-engine-lightbox') < $pos($s, 'ss-engine-mosaic')) $bad[] = $slug;
}
$check($bad === [], 'every skin that declares the lightbox loads it after the mosaic' . ($bad ? ' (not: ' . implode(', ', $bad) . ')' : ''));

// The ordering function on its own.
$v = static fn(string $n): string => '/assets/js/' . $n . '.js?v=1';
$check(snapsmack_lightbox_after_tile_builders([$v('ss-engine-lightbox'), $v('ss-engine-comms'), $v('ss-engine-mosaic'), $v('ss-engine-rows')])
    === [$v('ss-engine-comms'), $v('ss-engine-mosaic'), $v('ss-engine-rows'), $v('ss-engine-lightbox')],
    'a lightbox ahead of the builders moves to just after the last of them; others keep their order');
$noBuilder = [$v('ss-engine-lightbox'), $v('ss-engine-comms')];
$check(snapsmack_lightbox_after_tile_builders($noBuilder) === $noBuilder, 'with no tile builder the list is unchanged');
$already = [$v('ss-engine-mosaic'), $v('ss-engine-lightbox')];
$check(snapsmack_lightbox_after_tile_builders($already) === $already, 'an already-correct order is unchanged');
$check(snapsmack_lightbox_after_tile_builders([$v('ss-engine-lightbox-extra'), $v('ss-engine-mosaic')])
    === [$v('ss-engine-lightbox-extra'), $v('ss-engine-mosaic')], 'only the lightbox engine itself is moved, not a similarly named file');

// The legacy path keeps its own fix.
$meta = (string)file_get_contents($root . '/core/meta.php');
$check(strpos($meta, 'assets/js/ss-engine-lightbox.js') > strpos($meta, 'assets/js/ss-engine-mosaic.js'),
    'core/meta.php (legacy skins) still loads the lightbox after the mosaic');

echo "\n";
if ($fail) { echo "FAILED ({$fail})\n"; exit(1); }
echo "ALL PASS\n";

// ===== SNAPSMACK EOF =====
