<?php
/** SNAPSMACK_EOF_HEADER: actual CMS policy and renderer verification of exported skins. */
require_once dirname(__DIR__, 3) . '/core/skin-security-policy.php';
require_once dirname(__DIR__, 3) . '/core/skin-render-helpers.php';
require_once dirname(__DIR__, 3) . '/core/skin-view-contract.php';
require_once dirname(__DIR__, 3) . '/core/skin-view-model.php';
require_once dirname(__DIR__, 3) . '/core/asset-registry.php';
require_once dirname(__DIR__, 3) . '/core/alternates.php';
define('BASE_URL','/');
$count=0;
foreach (['SMACKONEOUT','GRAMOFSMACK','SMACKTALK'] as $mode) {
    $dir=$argv[1].'/'.$mode;
    $findings=snapsmack_skin_security_gate($dir);
    if ($findings) throw new RuntimeException($mode.': '.json_encode($findings));
    $manifest = snapsmack_normalize_skin_manifest(json_decode(file_get_contents($dir.'/manifest.json'), true));
    $crossover = $mode === 'SMACKTALK';
    if (snapsmack_crossover_enabled($manifest) !== $crossover) throw new RuntimeException($mode.' crossover manifest opt-in mismatch.');
    foreach (['photo','post','archive','landing','page','search','hashtag','albums','collections','collection','blogroll','not_found'] as $kind) {
        $item=['id'=>1,'title'=>'Unicode 夜 <script>alert(1)</script>','img_file'=>'/photo.jpg','img_thumb_aspect'=>'/thumb.jpg','url'=>'/sample','content'=>SnapTrustedHtml::__snapsmackCmsOnly('<p>Trusted production content.</p>')];
        $settings=['site_name'=>'Test <script>'];
        $response=snapsmack_crossover_annotate_response($manifest,['kind'=>$kind,'item'=>$item,'items'=>[$item],'navigation'=>[['label'=>'Home','url'=>'/']]]);
        $view=snapsmack_build_skin_view($response,[
            'site_name'=>$settings['site_name'],'skin_style_url'=>'style.css',
            'xref'=>snapsmack_crossover_site_refs($manifest),
            'registered_assets'=>snapsmack_skin_declared_assets($manifest),
            'footer'=>snapsmack_prepare_public_footer($settings,$manifest),
        ]);
        ob_start();$ok=snapsmack_render_strict_skin_template($dir,'layout.php',$view);$html=ob_get_clean();
        if (!$ok || !str_contains($html,'<html') || !str_contains($html,'id="system-footer"') || str_contains($html,'<script>alert(1)</script>')) throw new RuntimeException($mode.' '.$kind.' did not render safely.');
        if (in_array($kind,['photo','post','page','collection'],true) && !str_contains($html,'<p>Trusted production content.</p>')) throw new RuntimeException('Trusted content was not rendered through the actual route.');
        if (str_contains($html,'data-ss-crossover-config=') !== $crossover
            || str_contains($html,'data-ss-crossover-other="Alternate Draft"') !== $crossover
            || str_contains($html,'ss-engine-crossover.js') !== $crossover) {
            throw new RuntimeException($mode.' '.$kind.' did not honour the crossover export option.');
        }
        foreach (['ss-engine-mosaic.js', 'ss-engine-mosaic.css', 'ss-engine-columns.js', 'ss-engine-rows.js',
            'ss-engine-scroll-wall.css', 'ss-engine-lightbox.js'] as $asset) {
            if (str_contains($html, $asset) !== ($mode === 'SMACKTALK')) {
                throw new RuntimeException($mode.' '.$kind.' did not honour the engine selection for '.$asset.'.');
            }
        }
        if ($crossover && $kind === 'page' && !str_contains($html, 'data-ref="g1.b"')) {
            throw new RuntimeException('The enabled export did not attach the page body reference.');
        }
        $count++;
    }
}
echo "CMS skin gate: 3/3 packages accepted; strict template rendering: {$count}/36 route/mode combinations passed.\n";
// ===== SNAPSMACK EOF =====
