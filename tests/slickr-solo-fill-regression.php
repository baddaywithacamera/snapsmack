<?php
require_once __DIR__ . '/strict-skin-feature-helper.inc';
snapsmack_assert_strict_skin_feature('slickr');
define('SNAPSMACK_SKIN_RENDER', true);
require_once dirname(__DIR__) . '/core/trusted-html.php';
require_once dirname(__DIR__) . '/core/skin-render-helpers.php';
require_once dirname(__DIR__) . '/core/skin-view-contract.php';
require_once dirname(__DIR__) . '/core/skin-presentation.php';
$root=dirname(__DIR__);$dir=$root.'/skins/slickr';
$landing=snapsmack_build_skin_view(['status'=>200,'kind'=>'landing','photo_count'=>1,'items'=>[['img_title'=>'Photo','img_slug'=>'photo','img_thumb_aspect'=>'/media/thumb.jpg','width'=>1500,'height'=>1000]],'next_page'=>2,'navigation'=>[]],['site_name'=>'Example','tagline'=>'Tagline','avatar_url'=>'/media/avatar.jpg','language'=>'en','direction'=>'ltr','skin_style_url'=>'/skins/slickr/style.css','slickr_profile'=>['cover_url'=>'/media/cover.jpg','stats'=>[['value'=>'1','label'=>'Photos']],'tabs'=>[]]]);
ob_start();$ok=snapsmack_render_strict_skin_template($dir,'layout.php',$landing);$html=(string)ob_get_clean();
foreach(['sl-masthead','sl-cover','sl-profile-tabs','sl-search-input','sl-cal-toggle','data-calendar-toggle','sl-landing-stream','ss-scroll-wall','ss-masonry-item','scroll-wall-sentinel'] as $hook)if(!$ok||!str_contains($html,$hook))throw new RuntimeException("SLICKR landing lost its {$hook} presentation structure.");
if(!str_contains($html,'name="q"')||!str_contains($html,'action="/"'))throw new RuntimeException('SLICKR search presentation is no longer connected to the CMS-owned search route.');
$css=(string)file_get_contents($dir.'/style.css');
if(!preg_match('/#justified-grid\\.ss-scroll-wall\\s*\\{[^}]*--ss-gap:\\s*var\\(--justified-gap\\);[^}]*display:\\s*block/s',$css))throw new RuntimeException('SLICKR no longer presents the CMS row wall in normal block flow.');
$photo=snapsmack_build_skin_view(['status'=>200,'kind'=>'photo','item'=>['img_title'=>'Photo','img_file'=>'/media/photo.jpg','img_description'=>snapsmack_trusted_html('<p>Description</p>'),'technical'=>['Camera'=>'Fixture Camera']],'comments'=>[],'navigation'=>[]],['site_name'=>'Example','language'=>'en','direction'=>'ltr','skin_style_url'=>'/skins/slickr/style.css','skin_presentation'=>snapsmack_skin_presentation([], 'slickr')]);
ob_start();$ok=snapsmack_render_strict_skin_template($dir,'layout.php',$photo);$html=(string)ob_get_clean();
foreach(['sl-single-flow','sl-main-column','sl-photo-wrap','sl-description-block','sl-sidebar','sl-metadata-table','>Camera<','>Fixture Camera<'] as $hook)if(!$ok||!str_contains($html,$hook))throw new RuntimeException("SLICKR photo route lost its {$hook} presentation structure.");
echo "PASS: slickr behavior is CMS-owned and its presentation contract is strict.
";

// ===== SNAPSMACK EOF =====
