<?php
declare(strict_types=1);

/** CMS-owned bounded models for the quieter public skins.
 * SNAPSMACK_EOF_HEADER: last non-empty line must be the SNAPSMACK EOF comment.
 */
/**
 * SS-1879. The ?v= for STANLEY's other-side.css: the skin's own manifest
 * version, the same value its style.css carries, so a skin update changes the
 * address. Falls back to the core version when the manifest cannot be read.
 */
function snapsmack_stanley_other_side_version_query(): string
{
    $version = '';
    if (function_exists('load_skin_manifest')) {
        $version = preg_replace('/[^A-Za-z0-9._-]/', '', (string)(load_skin_manifest('stanley')['version'] ?? ''));
    }
    if ($version === '' && defined('SNAPSMACK_VERSION_SHORT')) $version = SNAPSMACK_VERSION_SHORT;
    return $version === '' ? '' : '?v=' . rawurlencode($version);
}

function snapsmack_public_skin_presentation(string $skin, array $options, array $settings = []): array
{
    $on = static fn(string $key): bool => array_key_exists($key, $options)
        && in_array((string)$options[$key], ['1','true','on','yes'], true);
    $media = static fn(string $key): string => snapsmack_declared_media_url($options, $key);
    $out = [];
    if (array_key_exists('header_logo', $options) || in_array($skin, ['alfred','telegram','tilez','stanley','writing-with-impact'], true)) {
        $out['header_media'] = [
            'image'=>$media('header_image'), 'logo'=>$media('header_logo'),
            'retina'=>$on('retina_logo'), 'show_tagline'=>$on('show_tagline'),
        ];
    }
    // LANDING LAYOUT -- A CMS FACT, NOT SKIN LOGIC. SS-1446.
    //
    // Keyed by FUNCTION ('landing'), not by skin name, and gated on the option
    // existing rather than on a list of skins. Any skin that declares
    // landing_layout gets this; none of them has to be named here. The six
    // files that key page components by skin name are what broke CHAPLIN, and
    // this is the place that would have become the seventh.
    //
    // WHAT THE SKIN RECEIVES is a bare class name and a bounded number. The
    // skin prints the class on its grid and does not decide anything: no
    // branch on the layout word, no CSS assembled here, no inline style. The
    // column count reaches the stylesheet as --ss-square-cols through the
    // manifest's own selector/property declaration, which is the mechanism
    // every other numeric control in this product already uses.
    //
    // 'square' is the only layout wired so far, because it is the one Sean
    // asked for and the only one whose rules exist to point at. The other
    // three words are accepted and map to no class on purpose: an owner who
    // picks one gets the skin's own grid rather than a half-wired engine, and
    // whoever wires the next layout adds one line here.
    if (array_key_exists('landing_layout', $options)) {
        $layout = (string)($options['landing_layout'] ?? '');
        if (!in_array($layout, ['default', 'square', 'columns', 'rows', 'mosaic'], true)) {
            $layout = 'default';
        }
        $classes = ['square' => 'snap-mosaic-wall ss-square-wall'];
        $out['landing'] = [
            'layout' => $layout,
            'grid_class' => $classes[$layout] ?? '',
            'square_cols' => snapsmack_declared_option_int($options, 'landing_square_cols', 3, 5),
        ];
    }
    if ($skin === 'rational-geo') {
        // No colours and no CSS are decided here. The owner's choice travels
        // as the bare word they picked; the stylesheet turns it into a colour,
        // because colour is the skin's business. This used to assemble a CSS
        // declaration string that the template printed as an inline style.
        // The manifest owns the default. Restating it here is how a control's
        // default drifts out of step with its declaration, so an unrecognised
        // value emits nothing and the stylesheet's own fallback applies.
        $allowed=['yellow','white','black','grey','none'];
        $choice=(string)($options['image_border_color'] ?? '');
        if (!in_array($choice, $allowed, true)) $choice='';
        $out['rational']=[
            'infobox_height'=>snapsmack_declared_option_int($options,'infobox_height',30,100),
            'frame'=>$choice,
            'border_width'=>snapsmack_declared_option_int($options,'hero_border_width',0,80),
            // No CSS is assembled here any more. This used to build a
            // declaration string that the skin printed as an inline style on
            // .rg-photo-wrap, which drew the hero frame a second time around
            // the wrapper -- the double yellow outline. The colour now travels
            // as a bounded value and reaches the stylesheet as a custom
            // property, like every other control in this skin.

            'show_map'=>$on('show_map_background'), 'show_description'=>$on('single_show_description'),
            'show_signals'=>$on('single_show_signals'),
        ];
    }
    if ($skin === 'scroll') $out['scroll']=[
        'logo'=>$media('masthead_logo'),
        // The Landing Masthead control documents '|' as a line break. The
        // strict template cannot split a string, so the split happens here
        // and the skin only iterates. Empty segments are dropped so a
        // trailing or doubled bar cannot emit a blank line.
        'masthead_lines'=>array_values(array_filter(array_map('trim',
            explode('|', (string)($options['scroll_masthead_lines'] ?? ''))),
            static fn($line) => $line !== '')),
        'mosaic_emphasis'=>in_array((string)($options['scroll_mosaic_emphasis'] ?? ''),['natural','balanced','landscape','portrait'],true)
            ? (string)$options['scroll_mosaic_emphasis'] : '',
    ];
    if ($skin === 'slickr') $out['slickr']=[
        'show_description'=>$on('single_show_description'), 'show_exif'=>$on('show_exif_panel'),
        'show_geo'=>$on('show_geo_link'), 'show_provenance'=>$on('show_provenance_footer'),
    ];
    if ($skin === 'stanley') {
        $variant = $settings['active_skin_variant'] ?? 'retro-flicker';
        // retro-classic (PM room 12195): the plain Kubrick STANLEY -- the retro
        // look, never crosses, so no glimpse and no favicon swap (the engine
        // only runs for the two *-flicker variants). It is a variant rather
        // than a separate switch because the variant already IS the owner's
        // crossover choice.
        if (!in_array($variant, ['retro-flicker', 'retro-stable', 'other-flicker', 'other-stable', 'retro-classic'], true)) {
            $variant = 'retro-flicker';
        }

        $aboutPhoto = $media('stanley_2024_about_photo');
        if ($aboutPhoto === '') {
            $aboutPhoto = $media('stanley_2024_hero');
        }
        $out['stanley'] = [
            'reality_test' => $on('other_side_test_mode'),
            'variant' => $variant,
            'test_marker' => ($settings['other_side_test_mode'] ?? '0') === '1' ? '1' : '0',
            'reality_class' => str_starts_with($variant, 'other-') ? ' stanley-other-side-active' : '',
            'about_photo' => $aboutPhoto,
            // SS-1879: versioned by the SKIN, like its style.css. It used the core
            // version, so a skin update left the address unchanged and a cached
            // copy outlived it: on 9 Dec someshitifound was served STANLEY
            // 0.3.2's file under 0.7.14's layout (ghost menu, doubled footer).
            'other_side_stylesheet_url' => (defined('BASE_URL') ? BASE_URL : '/') . 'skins/stanley/other-side.css'
                . snapsmack_stanley_other_side_version_query(),
        ];
        // The original masthead CSS picks its photo when the reality class changes.
        $mastheadPhotos = '';
        foreach (['--stanley-header-photo' => 'header_image', '--stanley-2024-photo' => 'stanley_2024_hero'] as $property => $option) {
            $url = $media($option);
            if ($url !== '') {
                $mastheadPhotos .= $property . ':url("' . $url . '");';
            }
        }
        if ($mastheadPhotos !== '') {
            snapsmack_presentation_style($out, 'snapsmack-stanley-masthead', [], '#stanley-header{' . $mastheadPhotos . '}');
        }
    }
    if ($skin === 'writing-with-impact') $out['writing']=[
        'paper'=>in_array((string)($options['paper_style'] ?? ''),['plain','greenbar'],true)
            ? (string)$options['paper_style'] : '',
    ];
    return $out;
}

// ===== SNAPSMACK EOF =====
