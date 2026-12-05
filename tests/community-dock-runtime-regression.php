<?php
// SNAPSMACK_EOF_HEADER: preserve canonical EOF marker below.
$root=dirname(__DIR__);
define('BASE_URL','/'); define('SNAPSMACK_VERSION_SHORT','test');define('SNAPSMACK_SKIN_RENDER',true);
require_once $root.'/core/trusted-html.php';require_once $root.'/core/public-runtime.php';
$pdo=new PDO('sqlite::memory:');$GLOBALS['pdo']=$pdo;
$pdo->exec("CREATE TABLE snap_community_sessions(id INTEGER); CREATE TABLE snap_likes(id INTEGER,post_id INTEGER,user_id INTEGER,guest_hash TEXT); CREATE TABLE snap_settings(setting_key TEXT,setting_val TEXT); INSERT INTO snap_settings VALUES('download_salt','fixture-only-32-character-salt-value'); INSERT INTO snap_likes VALUES(1,1,2,'other');");
$settings=['community_dock_position'=>'bottom-left','community_enabled'=>'1','community_likes_enabled'=>'1'];
$block=snapsmack_public_community_dock($pdo,$settings,['id'=>1]);
if (!$block || !str_contains((string)$block,'ss-cdock-bottom-left') || !str_contains((string)$block,'ss-cdock-like-btn')) throw new Exception('Dock missing');
foreach (['community_enabled','community_likes_enabled'] as $key) {if (snapsmack_public_community_dock($pdo,array_replace($settings,[$key=>'0']),['id'=>1])!==null)throw new Exception('Off gate failed');}
if(snapsmack_public_community_dock($pdo,$settings,['id'=>1,'allow_comments'=>'0'])!==null)throw new Exception('Permission gate failed');
require_once $root.'/core/skin-render-helpers.php';require_once $root.'/core/skin-view-contract.php';
snapsmack_build_skin_view(['kind'=>'photo','community_dock'=>$block],['site_name'=>'Fixture','base_url'=>'/']);
if (!str_contains((string)snap_render_component('registered-assets',['assets'=>[]]),'ss-cdock-like-btn'))throw new Exception('Registered assets dropped dock');
snapsmack_build_skin_view(['kind'=>'page'],['site_name'=>'Fixture','base_url'=>'/']);
if (str_contains((string)snap_render_component('registered-assets',['assets'=>[]]),'ss-cdock-like-btn'))throw new Exception('Dock leaked to next page');
// ---------------------------------------------------------------------------
// WHO GETS A DOCK. This block is the point of the revision. The gate used to
// sit inline in snapsmack_public_runtime() and NO test reached it: emptying the
// entire skin list left every check in this file green. The decision is now a
// function, and this CALLS it.
// ---------------------------------------------------------------------------
$dockFails = 0;
function dock_check(bool $cond, string $what): void {
    global $dockFails;
    if ($cond) { echo "  ok    $what\n"; } else { $dockFails++; echo "  FAIL  $what\n"; }
}

$declares    = ['skin_manifest' => ['features' => ['has_community_dock' => true]]];
$declaresNot = ['skin_manifest' => ['features' => ['has_landing' => true]]];

dock_check(snapsmack_public_wants_community_dock($declares, 'photo') === true,
    'a skin that declares the dock gets it on a photograph');
dock_check(snapsmack_public_wants_community_dock($declaresNot, 'photo') === false,
    'a skin that declares none gets none -- PHOTOGRAM keeps its inline control');
dock_check(snapsmack_public_wants_community_dock([], 'photo') === false,
    'no manifest at all gets none rather than erroring');
dock_check(snapsmack_public_wants_community_dock(['skin_manifest' => 'not-an-array'], 'photo') === false,
    'a manifest of the wrong type gets none rather than erroring');

// The kind filter, equally unreachable before.
foreach (['photo', 'post', 'collection'] as $kind) {
    dock_check(snapsmack_public_wants_community_dock($declares, $kind) === true,
        "the single-subject kind '$kind' gets a dock");
}
foreach (['archive', 'hashtag', 'landing', 'page', 'search', 'albums', 'not_found'] as $kind) {
    dock_check(snapsmack_public_wants_community_dock($declares, $kind) === false,
        "the multi-subject kind '$kind' does not -- no single photograph to like");
}

// NOT A NAME TEST. The old gate derived a slug from the manifest DISPLAY NAME
// and compared it to directory slugs, so renaming a skin would have removed its
// dock in silence. Nothing here reads a name.
$runtimeSrc = (string)file_get_contents(dirname(__DIR__) . '/core/public-runtime.php');
dock_check(!str_contains($runtimeSrc, 'a-grey-reckoning'),
    'the controller no longer names a skin absent from this repository');
// Counted as declaration and invocation separately, not as a bare name count:
// a comment mentioning the function would otherwise satisfy the check.
dock_check(substr_count($runtimeSrc, 'function snapsmack_public_wants_community_dock(') === 1,
    'the decision is defined exactly once');
dock_check(substr_count($runtimeSrc, 'snapsmack_public_wants_community_dock($input') === 1,
    'and invoked from exactly one place');

// THE MANIFESTS. Codex measured a rendered dock on these eleven skins in
// November. PM ruling 12846 (option a): each skin gains the one-line flag in
// its OWN next version, Codex's lane, exactly +1 -- no mass republish, and no
// skin file edited from the core change. So the rule pinned here is: ONLY these
// eleven may declare it (a twelfth needs its own browser check first), and the
// ones that have not yet declared it are listed, not failed. When all eleven
// have shipped the flag, tighten this back to equality.
$expectedDock = ['50-shades-of-noah-grey', 'chaplin', 'galleria', 'hip-to-be-square',
    'impact-printer', 'new-horizon', 'onyx', 'rational-geo', 'scroll', 'slickr',
    'true-grit'];
$declaringDock = [];
foreach (glob(dirname(__DIR__) . '/skins/*/manifest.json') as $mf) {
    $data = json_decode((string)file_get_contents($mf), true);
    if (is_array($data) && !empty($data['features']['has_community_dock'])) {
        $declaringDock[] = basename(dirname($mf));
    }
}
sort($declaringDock);
// APPROVED ADDITIONS, each by name with its ruling. They MAY declare the dock
// in their own next version; nothing here requires it and core opts no skin in.
//   glide -- SS-1790, PM 12847: the solo-page heart moves to the shared corner
//            dock; Codex's lane, with its own browser proof.
$approvedAdditions = ['glide'];
$unverified = array_values(array_diff($declaringDock, $expectedDock, $approvedAdditions));
dock_check($unverified === [],
    'no skin outside the eleven verified ones and the approved additions declares the dock (got: ' . implode(', ', $unverified) . ')');
$owed = array_values(array_diff($expectedDock, $declaringDock));
echo '  note  still to declare it in their next version (PM 12846): '
    . ($owed === [] ? 'none' : implode(', ', $owed)) . "\n";
foreach ($expectedDock as $slug) {
    dock_check(is_file(dirname(__DIR__) . '/skins/' . $slug . '/manifest.json'),
        "$slug is a real installed skin");
}

if ($dockFails > 0) throw new Exception("$dockFails dock-gate checks failed");
echo "Actual dock render, disabled/permission gates and the SKIN GATE PASS\n";
// ===== SNAPSMACK EOF =====
