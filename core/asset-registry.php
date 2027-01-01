<?php
declare(strict_types=1);

/** Canonical registry for every shared executable/style asset. */
function snapsmack_asset_registry(): array
{
    static $registry=null;
    if($registry!==null)return $registry;
    $catalog=json_decode((string)file_get_contents(dirname(__DIR__).'/assets/ASSET-INVENTORY.json'),true);
    $registry=[];
    foreach(['javascript','css'] as $group)foreach(($catalog[$group]??[]) as $entry){
        if(!is_array($entry)||!is_string($entry['file']??null)||!is_string($entry['scope']??null))continue;
        $handle=is_string($entry['registry_handle']??null)&&$entry['registry_handle']!==''
            ?$entry['registry_handle']
            :'asset:'.$entry['scope'].':'.pathinfo($entry['file'],PATHINFO_FILENAME);
        // A component may deliberately ship matching JS and CSS files under
        // one public handle. Keep both records: the manifest resolver indexes
        // them by path and must not let the stylesheet replace the script.
        if(isset($registry[$handle]))$handle.=$group==='javascript'?':script':':css';
        $registry[$handle]=['path'=>$entry['file'],'scope'=>$entry['scope'],'type'=>$group==='javascript'?'script':'style'];
    }
    return $registry;
}

function snapsmack_asset_by_handle(string $handle): ?array
{
    return snapsmack_asset_registry()[$handle]??null;
}

/**
 * Resolve a skin's declarative legacy handles to bounded same-origin asset URLs.
 * Public routes and admin-content-preview pass $settings so owner-gated handles
 * (e.g. smack-tile-like) reflect the site's saved option; component-only,
 * skin-page, audit, fixture, and export callers intentionally omit $settings.
 */
function snapsmack_skin_declared_assets(array $manifest, array $settings = []): array
{
    $inventory=require __DIR__.'/manifest-inventory.php';$base=defined('BASE_URL')?rtrim((string)BASE_URL,'/').'/':'/';$scripts=[];$styles=[];$registry=snapsmack_asset_registry();$byPath=[];foreach($registry as $asset)$byPath[$asset['path']]=$asset;
    $version=defined('SNAPSMACK_VERSION_SHORT')?preg_replace('/[^A-Za-z0-9._-]/','',(string)SNAPSMACK_VERSION_SHORT):'';
    $versioned=static function(string $path)use($base,$version):string{$url=$base.ltrim($path,'/');return $version!==''?$url.'?v='.rawurlencode($version):$url;};
    $requiredScripts = is_array($manifest['require_scripts'] ?? null) ? $manifest['require_scripts'] : [];
    $tileLikeOpts = is_array($manifest['options']['show_tile_likes'] ?? null)
        ? $manifest['options']['show_tile_likes'] : null;
    $tileLikeAllowed = true;
    if ($tileLikeOpts !== null) {
        $tileLikeDefault = (string)($tileLikeOpts['default'] ?? '0');
        $tileLikeAllowed = (string)($settings['show_tile_likes'] ?? $tileLikeDefault) === '1';
    }
    $calendarAllowed = true;
    if ($settings !== []) {
        $calendarSupported = ($manifest['features']['archive_calendar_supported'] ?? true) !== false;
        $calendarAllowed = $calendarSupported && !empty($settings['archive_calendar_enabled']);
    }
    // The reviewed template hook opts in by declaring the crossover capability.
    if (($manifest['crossover'] ?? false) === true) $requiredScripts[] = 'smack-crossover';
    foreach($requiredScripts as $handle){if($handle==='smack-tile-like'&&!$tileLikeAllowed){continue;}if($handle==='smack-calendar'&&!$calendarAllowed){continue;}$entry=$inventory['scripts'][$handle]??null;if(!is_array($entry)&&is_string($handle)&&str_starts_with($handle,'asset:public:')){$a=snapsmack_asset_by_handle($handle);if(($a['type']??'')==='script'&&($a['scope']??'')==='public')$entry=['path'=>$a['path']];}if(!is_array($entry))continue;if(is_string($entry['path']??null)&&(($byPath[$entry['path']]['scope']??'')==='public')&&(($byPath[$entry['path']]['type']??'')==='script'))$scripts[]=$versioned($entry['path']);if(is_string($entry['css']??null)&&(($byPath[$entry['css']]['scope']??'')==='public')&&(($byPath[$entry['css']]['type']??'')==='style'))$styles[]=$versioned($entry['css']);foreach(($entry['companions']??[]) as $companion){if(!is_string($companion))continue;$scope=$byPath[$companion]['scope']??'';$type=$byPath[$companion]['type']??'';if($scope!=='public')continue;if($type==='script')$scripts[]=$versioned($companion);elseif($type==='style')$styles[]=$versioned($companion);}}
    foreach(($manifest['require_styles']??[]) as $handle){$entry=snapsmack_asset_by_handle((string)$handle);if(($entry['type']??'')!=='style')$entry=snapsmack_asset_by_handle((string)$handle.':css');if(($entry['scope']??'')==='public'&&($entry['type']??'')==='style')$styles[]=$versioned($entry['path']);}
    // Social Dock is a reusable CMS presentation component. A skin may choose
    // its declarative placement and appearance, but it must not be responsible
    // for remembering the component's implementation assets. This also keeps
    // Crop Circles whole when the nav and dock are welded into one control.
    if(is_array($manifest['social_dock']??null)){
        $entry=snapsmack_asset_by_handle('asset:public:ss-engine-social-dock:css');
        if(($entry['scope']??'')==='public'&&($entry['type']??'')==='style')$styles[]=$versioned($entry['path']);
    }
    return ['scripts'=>array_values(array_unique($scripts)),'styles'=>array_values(array_unique($styles))];
}

/** Add CMS-component assets to a skin's already bounded public asset list. */
function snapsmack_merge_registered_assets(array $assets, array $required): array
{
    $component=snapsmack_skin_declared_assets([
        'require_scripts'=>is_array($required['scripts']??null)?$required['scripts']:[],
        'require_styles'=>is_array($required['styles']??null)?$required['styles']:[],
    ]);
    return [
        'scripts'=>snapsmack_lightbox_after_tile_builders(
            array_values(array_unique(array_merge((array)($assets['scripts']??[]),$component['scripts'])))),
        'styles'=>array_values(array_unique(array_merge((array)($assets['styles']??[]),$component['styles']))),
    ] + array_intersect_key($assets, ['sticky_header' => true]);
}

/**
 * SS-1803: the shared lightbox runs AFTER every engine that builds the photos
 * it wires. All are defer, so they run in list order, and the lightbox scans
 * for data-lightbox-src once. A skin that declares smack-lightbox in its own
 * manifest (TELEGRAM) had it collected first; the mosaic engine its post
 * content needs was appended after, and array_unique kept the earlier
 * lightbox -- so it scanned before the mosaic tiles existed and a tapped
 * mosaic photo opened nothing (Codex 13165/13167). Order only: nothing is
 * added or removed, and a list with no tile builder is returned unchanged.
 *
 * @param list<string> $scripts script URLs (possibly versioned with ?v=)
 * @return list<string>
 */
function snapsmack_lightbox_after_tile_builders(array $scripts): array
{
    $isLightbox = static fn(string $u): bool => (bool)preg_match('~(^|/)assets/js/ss-engine-lightbox\.js(\?|$)~', $u);
    $isBuilder = static fn(string $u): bool => (bool)preg_match('~(^|/)assets/js/ss-engine-(mosaic|columns|rows)\.js(\?|$)~', $u);
    $lastBuilder = -1;
    foreach ($scripts as $i => $u) if ($isBuilder((string)$u)) $lastBuilder = $i;
    if ($lastBuilder < 0) return $scripts;
    $moved = [];
    $kept = [];
    foreach ($scripts as $i => $u) {
        if ($i < $lastBuilder && $isLightbox((string)$u)) { $moved[] = $u; continue; }
        $kept[] = $u;
        if ($i === $lastBuilder) foreach ($moved as $m) $kept[] = $m;
    }
    // A lightbox found before the last builder is re-inserted right after it.
    if ($moved !== [] && !in_array($moved[0], $kept, true)) $kept = array_merge($kept, $moved);
    return array_values($kept);
}

// ===== SNAPSMACK EOF =====
