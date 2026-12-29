<?php
declare(strict_types=1);
function snapsmack_assert_strict_skin_feature(string $slug): void {
    $root=dirname(__DIR__);$dir=$root.'/skins/'.$slug;$manifest=json_decode((string)file_get_contents($dir.'/manifest.json'),true,512,JSON_THROW_ON_ERROR);
    if(($manifest['schema_version']??0)!==2||($manifest['security_policy']??0)!==2||!in_array($manifest['cms_controller']??'',['public','smacktalk'],true))throw new RuntimeException("{$slug} is outside the strict CMS controller boundary.");
    // SS-1788: a skin page (manifest "pages") is a second strict template, so
    // the rule is the security policy's own: every PHP file is a declared
    // template (scanned by core/skin-security-policy.php), and layout.php is
    // one of them. Anything undeclared is still feature PHP and still fails.
    $php=array_map('basename',glob($dir.'/*.php')?:[]);sort($php);$declared=array_values(array_filter((array)($manifest['templates']??[]),'is_string'));$declared=array_values(array_unique($declared));sort($declared);
    if(!in_array('layout.php',$php,true)||$php!==$declared)throw new RuntimeException("{$slug} retains feature PHP outside its declared templates.");
    $inventory=require $root.'/core/manifest-inventory.php';require_once $root.'/core/asset-registry.php';$publicAssets=snapsmack_asset_registry();foreach(($manifest['require_scripts']??[]) as $handle)if(empty($inventory['scripts'][$handle]['path'])&&empty($publicAssets[$handle]['path']))throw new RuntimeException("{$slug} requests unknown CMS engine {$handle}.");
    $cmsComponents=[
        '50-shades-of-noah-grey'=>'archive-attribute-page-component.php',
        'chaplin'=>'intertitle-page-component.php',
        'galleria'=>'framed-gallery-page-component.php',
        'impact-printer'=>'ascii-frame-page-component.php',
        'onyx'=>'dual-pane-page-component.php',
    ];
    $layout=(string)file_get_contents(isset($cmsComponents[$slug])
        ? $root.'/core/'.$cmsComponents[$slug]
        : $dir.'/layout.php');
    if(!str_contains($layout,"snap_render_component('registered-assets'")&&!str_contains($layout,"snap_render_component('public-page'")&&!str_contains($layout,"snap_render_component('smacktalk-page'"))throw new RuntimeException("{$slug} does not mount its CMS-registered behavior assets.");
    if(preg_match('/<script\b(?![^>]*\bsrc=)/i',$layout))throw new RuntimeException("{$slug} embeds behavior in its presentation template.");
}
