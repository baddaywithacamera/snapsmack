<?php
declare(strict_types=1);
define('SNAPSMACK_SKIN_RENDER', true);
require_once dirname(__DIR__) . '/core/trusted-html.php';
require_once dirname(__DIR__) . '/core/skin-render-helpers.php';
require_once dirname(__DIR__) . '/core/skin-view-contract.php';
require_once dirname(__DIR__) . '/core/skin-presentation.php';
require_once dirname(__DIR__) . '/core/public-controller.php';

function special_check(bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); }
function special_render(string $skin, array $settings, string $kind = 'landing'): string {
    $response = str_starts_with($kind, 'photo')
        ? ['kind'=>'photo','fragment'=>$kind === 'photo_fragment','autoopen'=>$kind !== 'photo_fragment','photo_count'=>1,'navigation'=>[],'items'=>[['img_title'=>'Photo','img_slug'=>'photo','img_thumb_square'=>'/thumb.jpg','img_file'=>'/photo.jpg']],'puzzle_items'=>[['img_title'=>'Photo','img_slug'=>'photo','img_thumb_square'=>'/thumb.jpg','img_file'=>'/photo.jpg']],'item'=>['img_title'=>'Photo','img_slug'=>'photo','img_file'=>'/photo.jpg','img_focus_x'=>17,'img_focus_y'=>83,'img_zoom'=>240,'img_description'=>snapsmack_trusted_html('<p>Description</p>')]]
        : ['kind'=>'landing','photo_count'=>1,'navigation'=>[],'items'=>[['img_title'=>'Photo','img_slug'=>'photo','img_thumb_square'=>'/thumb.jpg','img_file'=>'/photo.jpg']]];
    $view = snapsmack_build_skin_view($response, ['site_name'=>'Example','language'=>'en','direction'=>'ltr','skin_style_url'=>'/skin.css','skin_presentation'=>snapsmack_skin_presentation($settings, $skin)]);
    ob_start(); special_check(snapsmack_render_strict_skin_template(dirname(__DIR__).'/skins/'.$skin, 'layout.php', $view), "{$skin} did not render"); return (string)ob_get_clean();
}

$aurora = special_render('aurora', ['au_l1_opacity'=>'83','au_cycle_time'=>'37','au_panel_opacity'=>'64','au_navbar_opacity'=>'27','au_border_width'=>'9']);
foreach (['data-au-opacity="0.83"','data-au-cycle="37"','--panel-bg:rgba(10,14,26,0.64)','--au-navbar-bg:rgba(10,14,26,0.27)','--tile-bw:9px','class="au-panel"'] as $value) special_check(str_contains($aurora, $value), "AURORA control missing: {$value}");
$auroraTreatment = special_render('aurora', ['au_treatment_mode'=>'image','au_treatment_image'=>'img_uploads/backdrop.jpg','au_treatment_position'=>'top','au_treatment_overlay'=>'-55','au_navbar_opacity_inner'=>'83'], 'photo');
foreach (['class="au-treatment-bg"','data-image="/img_uploads/backdrop.jpg"','--au-treatment-image:url("/img_uploads/backdrop.jpg")','--au-treatment-position:center top','--au-treatment-overlay:rgba(0,0,0,0.55)','--au-navbar-bg-inner:rgba(10,14,26,0.83)'] as $value) special_check(str_contains($auroraTreatment, $value), "AURORA treatment/nav control missing: {$value}");

$jive = special_render('jive-turkey', ['jt_mode'=>'flow','jt_speed'=>'72','jt_cycle_time'=>'29','jt_panel_opacity'=>'61','jt_navbar_opacity'=>'24','jt_solo_scrim_opacity'=>'73']);
foreach (['data-jt-mode="flow"','data-jt-speed="72"','data-jt-cycle="29"','--panel-bg:rgba(255,255,255,0.61)','--jt-navbar-bg:rgba(255,255,255,0.24)','--jt-solo-scrim:rgba(0,0,0,0.73)','class="jt-panel"'] as $value) special_check(str_contains($jive, $value), "JIVE TURKEY control missing: {$value}");
$jiveTreatment = special_render('jive-turkey', ['jt_treatment_mode'=>'color','jt_treatment_color'=>'#123456','jt_treatment_overlay'=>'35','jt_navbar_opacity_inner'=>'79','jt_navline_shadow_size'=>'2','jt_navline_shadow_opacity'=>'75'], 'photo');
foreach (['class="jt-treatment-bg"','--jt-treatment-color:#123456','--jt-treatment-overlay:rgba(255,255,255,0.35)','--jt-navbar-bg-inner:rgba(255,255,255,0.79)','--jt-navline-shadow:0 2px 2px -2px'] as $value) special_check(str_contains($jiveTreatment, $value), "JIVE TURKEY treatment/nav control missing: {$value}");
special_check(snapsmack_declared_media_url(['x'=>'../config.php'], 'x') === '', 'Treatment media path traversal was accepted.');
$heuristicItems = snapsmack_heuristic_items([['post_id'=>7,'img_slug'=>'sample']], 'post:7=HAL|MEMORY BANK|fault|ordinal');
special_check(($heuristicItems[0]['heuristic'] ?? []) === ['code'=>'HAL','label'=>'MEMORY BANK','colour'=>'fault','value'=>'1','post'=>7], 'HEURISTIC CMS infomatic enrichment failed.');

$heuristic = special_render('heuristic', ['he_system_mode'=>'quiet','he_first_delay'=>'31','he_hold_seconds'=>'11','he_rest_seconds'=>'22','he_pulse_count'=>'2','he_memory_red'=>'#123456']);
foreach (['data-mode="quiet"','data-first-delay="31"','data-hold="11"','data-rest="22"','data-pulses="2"','--he-memory-red:#123456','data-heuristic-memory'] as $value) special_check(str_contains($heuristic, $value), "HEURISTIC control missing: {$value}");

$game = special_render('game-on', ['go_treatment_overlay'=>'-42','go_border_radius'=>'17']);
foreach (['--go-puzzle-tone:rgba(0,0,0,0.42)','--tile-radius:17px','data-game-on'] as $value) special_check(str_contains($game, $value), "GAME ON control missing: {$value}");
$gameSolo = special_render('game-on', [], 'photo');
foreach (['id="browse-grid"','data-autoopen="1"','data-game-on'] as $value) special_check(str_contains($gameSolo, $value), "GAME ON direct photo backdrop handoff missing: {$value}");
$gameSoloFragment = special_render('game-on', [], 'photo_fragment');
foreach (['class="go-post-ig"','data-play-as-puzzle','data-focus-x="17"','data-focus-y="83"','data-zoom="240"'] as $value) special_check(str_contains($gameSoloFragment, $value), "GAME ON photo modal fragment missing: {$value}");
special_check(!str_contains($gameSoloFragment, '<!doctype html>'), 'GAME ON modal fragment incorrectly contains a full page shell.');
$gameCss = (string)file_get_contents(dirname(__DIR__).'/skins/game-on/style.css');
special_check(str_contains($gameCss, 'max-height: min(78dvh, 820px)') && !str_contains($gameCss, 'aspect-ratio:    1 / 1'), 'GAME ON solo photograph stage regressed to a square letterbox.');
$boundedFocus = snapsmack_game_on_focus_item(['img_focus_x'=>-5,'img_focus_y'=>150,'img_zoom'=>999]);
special_check($boundedFocus['img_focus_x'] === 0 && $boundedFocus['img_focus_y'] === 100 && $boundedFocus['img_zoom'] === 500, 'GAME ON focus/zoom bounds failed.');
$defaultFocus = snapsmack_game_on_focus_item([]);
special_check($defaultFocus['img_focus_x'] === 50 && $defaultFocus['img_focus_y'] === 50 && $defaultFocus['img_zoom'] === 100, 'GAME ON CMS focus/zoom defaults failed.');
special_check(!str_contains((string)file_get_contents(dirname(__DIR__).'/skins/game-on/layout.php'), "['img_focus_x'] ?? 50"), 'GAME ON skin duplicated the CMS focus control default.');
$perImageFrame = snapsmack_grid_frame_items([['img_size_pct'=>82,'img_border_px'=>6,'img_border_color'=>'#123456','img_bg_color'=>'#abcdef','img_shadow'=>'2']], ['go_customize_level'=>'per_image'], 'game-on');
// The owner's inset, border and shadow now travel as their bare choice and
// assets/css/ss-frame-tokens.css turns each into CSS; only the two free-form
// colours are still carried as custom properties. The choices must still
// arrive intact -- that is what these assert. Behaviour was verified
// separately by comparing computed style before and after across all nine
// skins: 1253 properties identical, the only change SUDDEN IMPACT refusing
// drop shadows, which Sean asked for.
special_check((string)$perImageFrame[0]['frame_size'] === '82', 'Per-image inset choice lost.');
special_check((string)$perImageFrame[0]['frame_border'] === '6', 'Per-image border choice lost.');
special_check((string)$perImageFrame[0]['frame_shadow'] === '2', 'Per-image shadow choice lost.');
foreach (['--tile-border-c:#123456','--tile-bg:#abcdef'] as $value) special_check(str_contains($perImageFrame[0]['frame_colours'], $value), "Per-image frame colour missing: {$value}");
foreach (['--tile-img-size','--tile-border-w','--tile-shadow'] as $banned) special_check(!str_contains($perImageFrame[0]['frame_colours'], $banned), "Token-aware skins are being handed frame CSS again: {$banned}");
// frame_style is kept unchanged for skins a site has not updated yet.
special_check(str_contains($perImageFrame[0]['frame_style'], '--tile-img-size:82%'), 'frame_style lost the legacy declaration older skins read.');
special_check($perImageFrame[0]['is_framed'] === true, 'Per-image framed state missing.');
$perCarouselFrame = snapsmack_grid_frame_items([['post_img_size_pct'=>91,'post_border_px'=>3,'post_border_color'=>'#654321','post_bg_color'=>'#fedcba','post_shadow'=>'1']], ['ic_customize_level'=>'per_carousel'], 'instant-camera');
special_check((string)$perCarouselFrame[0]['frame_size'] === '91', 'Per-carousel inset choice lost.');
special_check((string)$perCarouselFrame[0]['frame_border'] === '3', 'Per-carousel border choice lost.');
special_check((string)$perCarouselFrame[0]['frame_shadow'] === '1', 'Per-carousel shadow choice lost.');
foreach (['--tile-border-c:#654321','--tile-bg:#fedcba'] as $value) special_check(str_contains($perCarouselFrame[0]['frame_colours'], $value), "Per-carousel frame colour missing: {$value}");

$parade = special_render('parade', ['pa_border_style'=>'sweep','pa_border_dir'=>'rtl','pa_border_rhythm'=>'constant','pa_wave_speed'=>'91','pa_border_opacity'=>'44']);
foreach (['data-pa-border-style="sweep"','data-pa-border-dir="rtl"','data-pa-border-rhythm="constant"','data-pa-border-cycle="91"','data-pa-border-minl="0.45"'] as $value) special_check(str_contains($parade, $value), "PARADE control missing: {$value}");
// Ring Opacity is a percentage for --ring-op. It is NOT the engine's lightness
// floor: when it was fed to data-pa-border-minl (a 0..1 value) every flag
// colour was lifted to white and the ring stopped shifting colour.
special_check(!str_contains($parade, 'data-pa-border-minl="44"'), 'PARADE ring opacity leaked into the engine lightness floor.');
special_check(str_contains((string)snapsmack_skin_presentation(['pa_border_opacity'=>'44'],'parade')['style'], '--ring-op:0.44'), 'PARADE ring opacity never reaches --ring-op.');
// The engine finds no rings and bails out unless the tile markup carries both.
$paradeLayout = (string)file_get_contents(dirname(__DIR__).'/skins/parade/layout.php');
foreach (['class="pa-ring"','data-row=','data-col='] as $value) special_check(str_contains($paradeLayout, $value), "PARADE border-wave markup missing: {$value}");
$paradeWave = snapsmack_grid_frame_items([[ 'img_file'=>'a.jpg' ],[ 'img_file'=>'b.jpg' ],[ 'img_file'=>'c.jpg' ],[ 'img_file'=>'d.jpg' ]], [], 'parade');
special_check(($paradeWave[0]['parade_wave_row']??null)===0 && ($paradeWave[0]['parade_wave_column']??null)===0, 'PARADE wave position missing on the first tile.');
special_check(($paradeWave[3]['parade_wave_row']??null)===1 && ($paradeWave[3]['parade_wave_column']??null)===0, 'PARADE wave position does not wrap every 3 tiles.');

$instant = special_render('instant-camera', ['ic_bg_mode'=>'rainfall','ic_rf_density'=>'66','ic_rf_speed'=>'77','ic_rf_angle'=>'-23','ic_rf_thickness'=>'4','ic_rf_color'=>'#123456','ic_rf_opacity'=>'81']);
foreach (['data-rainfall','data-density="66"','data-speed="77"','data-angle="-23"','data-thickness="4"','data-color="#123456"','data-opacity="81"'] as $value) special_check(str_contains($instant, $value), "INSTANT CAMERA control missing: {$value}");
$instantControls=special_render('instant-camera',['ic_nav_opacity_inner'=>'37','ic_carousel_indicator'=>'none','ic_hover_overlay'=>'none','ic_treatment_mode'=>'image','ic_treatment_image'=>'img_uploads/ic.jpg','ic_treatment_position'=>'bottom','ic_treatment_overlay'=>'-31'],'photo');
foreach(['--ic-nav-bg-inner:rgba(255,255,255,0.37)','class="tg-treatment-bg"','--ic-treatment-image:url("/img_uploads/ic.jpg")','--ic-treatment-position:center bottom','--ic-treatment-overlay:rgba(0,0,0,0.31)','.ss-slider-dots{display:none}','[class$="-tile"]:hover img{opacity:1;filter:none}'] as $value)special_check(str_contains($instantControls,$value),"INSTANT CAMERA remaining control missing: {$value}");

foreach(['white'=>'#ffffff','soft'=>'#fafafa','warm'=>'#fff7ed','wash'=>'color-mix(in srgb,var(--accent-color) 8%,#ffffff)'] as $mode=>$colour){$p=snapsmack_skin_presentation(['pa_background'=>$mode],'parade');special_check(str_contains((string)$p['style'],'--pa-bg:'.$colour),"PARADE background {$mode} failed.");}
$paradeControls=snapsmack_skin_presentation(['pa_border_width'=>'10','pa_tile_glow'=>'17','pa_tile_glow_strength'=>'62','pa_tile_corners'=>'rounded','pa_nav_line_mode'=>'track','pa_navbar_opacity_inner'=>'41','pa_footer_gap'=>'73','pa_footer_bg_color'=>'#123456','pa_footer_bg_opacity'=>'58','pa_text_color'=>'#111111','pa_muted_color'=>'#222222','pa_accent_color'=>'#333333','pa_glow_size'=>'2','pa_glow_opacity'=>'50','pa_nav_glow_size'=>'3','pa_nav_glow_opacity'=>'60','pa_posts_glow_size'=>'4','pa_posts_glow_opacity'=>'70','pa_footer_glow_size'=>'5','pa_footer_glow_opacity'=>'80'],'parade');
foreach(['--tile-border-w:10px','--tile-bw:10px','--tile-radius:14px','--text-primary:#111111','--text-secondary:#222222','--accent-color:#333333','--footer-gap:73px','--pa-footer-bg:rgba(18,52,86,0.58)','--pa-navbar-bg-inner:rgba(255,255,255,0.41)','[class$="-sticky-nav"]{border-color:var(--accent-color)}'] as $value)special_check(str_contains((string)$paradeControls['style'],$value),"PARADE remaining control missing: {$value}");

$jiveSolo=snapsmack_skin_presentation(['jt_gap'=>'19','jt_nav_tile_gap'=>'34','jt_nav_line_color'=>'#123456','jt_nav_line_mode'=>'track','jt_solo_backdrop_source'=>'image','jt_solo_backdrop_image'=>'img_uploads/jive.jpg','jt_solo_backdrop_image_pos'=>'top','jt_solo_card_color'=>'#234567','jt_solo_text_color'=>'#345678','jt_solo_text_secondary_color'=>'#456789'],'jive-turkey');
foreach(['--grid-gap:19px','--nav-tile-gap:34px','--jt-nav-line:#123456','--jt-solo-backdrop-image:url("/img_uploads/jive.jpg")','--jt-solo-backdrop-position:center top','--jt-solo-card:#234567','--jt-solo-text:#345678','--jt-solo-text-secondary:#456789'] as $value)special_check(str_contains((string)$jiveSolo['style'],$value),"JIVE remaining control missing: {$value}");
special_check(($jiveSolo['grid']['solo_backdrop_source']??'')==='image','JIVE backdrop source model missing.');
$jiveSkin=snapsmack_skin_presentation(['jt_solo_backdrop_source'=>'skin','jt_solo_backdrop_image'=>'img_uploads/ignored.jpg'],'jive-turkey');
special_check(str_contains((string)$jiveSkin['style'],'--jt-solo-backdrop-image:none'),'JIVE skin backdrop source did not suppress image.');

$auroraControls=snapsmack_skin_presentation(['au_tile_corners'=>'rounded','au_nav_line_color'=>'#abcdef','au_nav_line_mode'=>'aurora','au_carousel_indicator'=>'count','au_hover_overlay'=>'title'],'aurora');
foreach(['--tile-radius:14px','--au-nav-line:#abcdef','.ss-slider-dots{counter-reset:slides}','[class$="-sticky-nav"]{border-color:var(--accent-color)}','[class$="-tile-overlay"]{display:block}'] as $value)special_check(str_contains((string)$auroraControls['style'],$value),"AURORA remaining control missing: {$value}");

foreach(['the-grid','sudden-impact'] as $skin){$tg=special_render($skin,['tg_treatment_mode'=>'color','tg_treatment_color'=>'#123456','tg_treatment_position'=>'top','tg_treatment_overlay'=>'25','tg_carousel_indicator'=>'none','tg_hover_overlay'=>'none']);foreach(['class="tg-treatment-bg"','--tg-treatment-color:#123456','--tg-treatment-position:center top','--tg-treatment-overlay:rgba(255,255,255,0.25)','.ss-slider-dots{display:none}'] as $value)special_check(str_contains($tg,$value),"{$skin} shared treatment/control missing: {$value}");}
$gridModeCases=[
    'the-grid'=>['tg_carousel_indicator'=>'count','tg_hover_overlay'=>'title'], 'sudden-impact'=>['tg_carousel_indicator'=>'count','tg_hover_overlay'=>'title'],
    'instant-camera'=>['ic_carousel_indicator'=>'count','ic_hover_overlay'=>'title'], 'sliders'=>['ic_carousel_indicator'=>'count','ic_hover_overlay'=>'title'],
    'aurora'=>['au_carousel_indicator'=>'count','au_hover_overlay'=>'title'], 'parade'=>['pa_carousel_indicator'=>'count','pa_hover_overlay'=>'title'],
    'jive-turkey'=>['jt_carousel_indicator'=>'count','jt_hover_overlay'=>'title'], 'heuristic'=>['he_carousel_indicator'=>'count','he_hover_overlay'=>'title'],
    'game-on'=>['go_carousel_indicator'=>'count','go_hover_overlay'=>'title'],
];
foreach($gridModeCases as $skin=>$settings){$html=special_render($skin,$settings);foreach(['data-carousel-indicator="count"','data-hover-overlay="title"'] as $value)special_check(str_contains($html,$value),"{$skin} did not consume shared grid mode: {$value}");}

$chaplin = snapsmack_skin_presentation(['chap_line_count'=>'3','chap_line_1_width'=>'2','chap_line_2_width'=>'3','chap_line_3_width'=>'4','chap_line_gap'=>'5','chap_grain_intensity'=>'7'], 'chaplin');
foreach (['--chap-frame-total:19px','--chap-grain-opacity:0.07','--chap-frame-stripes:linear-gradient'] as $value) special_check(str_contains((string)$chaplin['style'], $value), "CHAPLIN control missing: {$value}");
$chaplinHtml = special_render('chaplin', ['chap_line_count'=>'3','chap_ornament_style'=>'D','chap_corner_ornaments'=>'1','chap_title_position'=>'below_photo','chap_card_style'=>'minimal','single_show_description'=>'0'], 'photo');
// The single-photo title is the intertitle card -- rule, title, date, rule --
// which is what skins/chaplin/style.css:775-805 draws. photo-title-footer was
// asserted here and has NEVER had a rule in CHAPLIN's stylesheet, so this
// assertion held the strict conversion's unstyled h1 in place. The centring
// wrapper is asserted with it: #rg-photobox and .rg-photo-wrap carry the
// max-width, the centring and the viewport height calc, and the single page
// emitted neither, which is why its photograph sat flush against the left edge.
foreach (['data-chap-card="minimal"','class="chap-intertitle-title p-name"','id="rg-photobox"','class="rg-photo-wrap"','class="chap-frame-deco"','/skins/chaplin/assets/svg/D-corner.svg','class="chap-frame-lines"'] as $value) special_check(str_contains($chaplinHtml, $value), "CHAPLIN presentation missing: {$value}");
// The control gates the DESCRIPTION, not the navigation bar. This asserted the
// absence of id="infobox", which is the nav bar's wrapper in every skin that
// has one -- `<!-- INFOBOX (core navigation bar) -->` in CHAPLIN's own layout
// at v0.7.603D. Reading it as the description's id cost CHAPLIN and SLICKR
// their styled nav bar, because `#infobox .nav-links` then matched nothing.
// Assert the description itself, in both directions.
special_check(!str_contains($chaplinHtml, 'chap-description'), 'CHAPLIN description visibility control was ignored.');
$chaplinShown = special_render('chaplin', ['single_show_description'=>'1'], 'photo');
special_check(str_contains($chaplinShown, 'chap-description'), 'CHAPLIN description does not appear when the control is on.');
special_check(str_contains($chaplinShown, 'id="infobox"'), 'CHAPLIN lost the navigation bar wrapper its stylesheet draws.');

$slidersMin = snapsmack_skin_presentation(['sl_opacity'=>'0','sl_layer_color'=>'#123456','sl_wall_opacity'=>'15','sl_flow_axis'=>'horizontal','sl_travel'=>'0.2'], 'sliders');
$slidersMax = snapsmack_skin_presentation(['sl_opacity'=>'95','sl_layer_color'=>'#abcdef','sl_wall_opacity'=>'100','sl_flow_axis'=>'vertical','sl_travel'=>'1.5'], 'sliders');
foreach (['--ic-scrim:0.00','--sl-layer-color:#123456','--sl-wall-opacity:0.15'] as $value) special_check(str_contains((string)$slidersMin['style'], $value), "SLIDERS minimum control missing: {$value}");
foreach (['--ic-scrim:0.95','--sl-layer-color:#abcdef','--sl-wall-opacity:1.00'] as $value) special_check(str_contains((string)$slidersMax['style'], $value), "SLIDERS maximum control missing: {$value}");
special_check(($slidersMin['sliders']['flow_axis'] ?? '') === 'horizontal' && ($slidersMin['sliders']['travel'] ?? '') === '0.20', 'SLIDERS minimum movement model failed.');
special_check(($slidersMax['sliders']['flow_axis'] ?? '') === 'vertical' && ($slidersMax['sliders']['travel'] ?? '') === '1.50', 'SLIDERS maximum movement model failed.');

$presentationSource = (string)file_get_contents(dirname(__DIR__).'/core/skin-presentation.php');
foreach (["['au_palette'] ?? 'aurora'","['jt_palette'] ?? 'HARVEST'","['jt_mode'] ?? 'surprise'","['he_system_mode'] ?? 'live'","['chap_card_style'] ?? 'card'","['pa_border_style'] ?? 'circle'","['sl_flow_axis'] ?? 'diagonal_up'"] as $duplicateDefault) {
    special_check(!str_contains($presentationSource, $duplicateDefault), "Renderer duplicated manifest control default: {$duplicateDefault}");
}

echo "Specialized control authority regression passed.\n";

// ===== SNAPSMACK EOF =====
