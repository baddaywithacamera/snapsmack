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
echo "Actual dock render and disabled/permission gates PASS\n";
// ===== SNAPSMACK EOF =====
