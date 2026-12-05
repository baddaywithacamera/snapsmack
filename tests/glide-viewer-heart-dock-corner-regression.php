<?php
declare(strict_types=1);

/**
 * SS-1790 — GLIDE's wall-viewer heart sits in the Community Dock corner.
 *
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 *
 * The viewer cloned the tile heart into its <figure>, where GLIDE pinned it
 * inside the photograph's corner (Codex 12854: overlapping the image at
 * 1920/1440/1024). Sean wants it where TRUE GRIT's floating like sits.
 *
 * EXECUTED: the real SMACK_CONFIG builder. READ AND COMPARED: the engine's
 * append target, and the viewer-dock offsets against ss-community.css's dock
 * corners, value for value, so the two cannot drift apart.
 * The rendered proof (heart outside the photo, at x30 / 84px from the bottom,
 * a real like stored and pressed after reload) is the browser run recorded in
 * the SS-1790 room post; this file pins what that run depends on.
 */

$root = dirname(__DIR__);
$checks = 0; $fails = [];
$check = static function (string $what, bool $ok) use (&$checks, &$fails): void {
    $checks++;
    echo ($ok ? '  PASS  ' : '  FAIL  ') . $what . "\n";
    if (!$ok) { $fails[] = $what; }
};

require_once $root . '/core/public-config.php';

echo "\n-- SMACK_CONFIG carries the owner's dock corner --\n";
$cfg = static fn (array $s): array => snapsmack_public_engine_config($s, 'https://example.test/');
$check('a saved corner is passed on as communityDock.position',
    ($cfg(['community_dock_position' => 'bottom-left'])['communityDock'] ?? null) === ['position' => 'bottom-left']);
$check('no saved corner falls back to bottom-right, as core/community-dock.php does',
    ($cfg([])['communityDock']['position'] ?? null) === 'bottom-right');
$check('a value outside the eight corners is not passed on',
    ($cfg(['community_dock_position' => '"><script>'])['communityDock']['position'] ?? null) === 'bottom-right');
$dockSrc = (string)file_get_contents($root . '/core/community-dock.php');
preg_match("~\\\$valid_positions\s*=\s*\[([^\]]*)\]~", $dockSrc, $m);
preg_match_all("~'([a-z-]+)'~", $m[1] ?? '', $dockList);
$ok = true;
foreach ($dockList[1] as $corner) {
    $ok = $ok && ($cfg(['community_dock_position' => $corner])['communityDock']['position'] ?? null) === $corner;
}
$check('every corner core/community-dock.php accepts is accepted here too (' . count($dockList[1]) . ')',
    count($dockList[1]) === 8 && $ok);

echo "\n-- the engine puts the heart in the viewer, not on the photograph --\n";
$js = (string)file_get_contents($root . '/assets/js/ss-engine-glide.js');
$code = (string)preg_replace(['~/\*.*?\*/~s', '~^\s*//.*$~m'], '', $js);
$check('the cloned heart is appended to the viewer dialog with the dock classes',
    (bool)preg_match("~viewerLike\.classList\.add\('ss-viewer-dock-like', 'ss-viewer-dock-' \+ dockCorner\);\s*viewer\.append\(viewerLike\);~", $code));
$check('and no longer appended into the figure', !str_contains($code, "querySelector('figure').append(viewerLike)"));
$check('the corner comes from SMACK_CONFIG.communityDock with the same default',
    str_contains($code, 'window.SMACK_CONFIG.communityDock') && str_contains($code, "dockCorner = 'bottom-right'"));

echo "\n-- the viewer corner is the floating like's corner --\n";
$offsets = static function (string $css, string $prefix): array {
    $out = [];
    // Comments first: ss-community.css says "(bottom:80px)" inside one, which
    // a value scan would otherwise read as a real offset.
    $css = (string)preg_replace('~/\*.*?\*/~s', '', $css);
    if (preg_match_all('~\.' . preg_quote($prefix, '~') . '([a-z-]+)\s*\{([^}]*)\}~', $css, $mm, PREG_SET_ORDER)) {
        foreach ($mm as $r) {
            preg_match_all('~(top|bottom|left|right)\s*:\s*([0-9]+px)~', $r[2], $d, PREG_SET_ORDER);
            $vals = [];
            foreach ($d as $v) $vals[$v[1]] = $v[2];
            ksort($vals);
            if ($vals) $out[$r[1]] = $vals;
        }
    }
    ksort($out);
    return $out;
};
$community = $offsets((string)file_get_contents($root . '/assets/css/ss-community.css'), 'ss-cdock-');
unset($community['bottom-right.ss-cdock-conflict']);
$community = array_filter($community, static fn ($k) => in_array($k, $dockList[1], true), ARRAY_FILTER_USE_KEY);
$viewer = $offsets((string)file_get_contents($root . '/assets/css/ss-tile-like.css'), 'ss-tile-like.ss-viewer-dock-');
$check('all eight viewer corners exist and match ss-community.css value for value',
    count($viewer) === 8 && $viewer === $community);
$tl = (string)file_get_contents($root . '/assets/css/ss-tile-like.css');
$check('the viewer heart is fixed, 44x44, always visible, and not moved by a skin transform',
    (bool)preg_match('~\.ss-tile-like\.ss-viewer-dock-like\s*\{[^}]*position:\s*fixed;[^}]*width:\s*44px;[^}]*height:\s*44px;[^}]*transform:\s*none;[^}]*opacity:\s*1;~s', $tl));

echo "\n";
if ($fails) {
    echo 'FAILED (' . count($fails) . " of {$checks}):\n";
    foreach ($fails as $f) { echo "  - $f\n"; }
    exit(1);
}
echo "SS-1790: the viewer heart sits in the dock corner ({$checks} checks)\n";

// ===== SNAPSMACK EOF =====
