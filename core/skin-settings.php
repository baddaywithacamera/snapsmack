<?php
/**
 * SNAPSMACK - Skin Settings Overlay
 *
 * Overlays skin-scoped DB values onto bare setting keys so each skin
 * retains its own customizations independently.
 *
 * When the admin saves skin settings, each key is stored with a skin
 * prefix: e.g. "galleria__htbs_wall_color". This function finds all
 * keys matching the active skin prefix and copies them onto the bare
 * key names so existing code continues to read $settings['htbs_wall_color']
 * transparently.
 */

/**
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 * Missing or different = truncated/corrupted. Restore before saving.
 */


/**
 * The value a RENAMED or RESHAPED control inherits from the control it replaced,
 * so a live site's saved choice carries forward and its page does not change on
 * upgrade (SS-1185 / the shared archive controls).
 *
 * Two shapes, both declared on the NEW option in manifest.json:
 *   'migrated_from' => 'old_key'                     direct carry (a rename).
 *   'migrated_map'  => ['old_value' => 'new_value']  a reshape (one old select
 *                                                    becomes several new controls,
 *                                                    e.g. a frame preset -> border
 *                                                    width / colour / style).
 * A direct carry of a range value is clamped into the new control's [min,max] so
 * a saved value outside the new range cannot land. This is a READ-time fallback:
 * nothing is written, so the old value keeps answering until the owner saves the
 * new control.
 */
function snapsmack_skin_migrated_value(string $old, array $meta): string
{
    if (isset($meta['migrated_map']) && is_array($meta['migrated_map'])) {
        if (array_key_exists($old, $meta['migrated_map'])) {
            return (string) $meta['migrated_map'][$old];
        }
        return (string) ($meta['default'] ?? '');
    }
    $value = $old;
    if (($meta['type'] ?? '') === 'range' && is_numeric($value)) {
        $n = (float) $value;
        if (isset($meta['min']) && is_numeric($meta['min']) && $n < (float) $meta['min']) $n = (float) $meta['min'];
        if (isset($meta['max']) && is_numeric($meta['max']) && $n > (float) $meta['max']) $n = (float) $meta['max'];
        $value = ($n == (int) $n) ? (string) (int) $n : (string) $n;
    }
    return (string) $value;
}

/**
 * THUMBNAIL FRAME presets: the setting value -> the frame's box-shadow.
 *
 * MOVED from smack-appearance-archive.php (CHAPLIN 0.2.40, PM 16609), which
 * kept this table inline to write the saved frame rule. The CHAPLIN archive
 * needs the same table at render time, so it lives here once; the admin
 * page reads it from here, unchanged. Values exactly as they were.
 */
/**
 * JUSTIFIED ROW HEIGHT when the owner has never saved one, as the active
 * skin's manifest declares it ("features": {"archive_row_height_default": n});
 * Archive Appearance's long-standing 220 when it declares none. Archive
 * Appearance shows this number and the skin's wall draws it, so the slider an
 * owner sees is the height the wall uses, and saving the form for some other
 * reason cannot quietly store a different height (Muse 16647).
 *
 * Read from the manifest, never decided by skin name here: 0.2.40's first
 * version named a skin in this file and took the agreed-rules count of skin
 * slugs in core from 54 to 55 (PM 16715). The skin owns its number.
 */
function snapsmack_archive_row_height_default(array $manifest): int
{
    $declared = $manifest['features']['archive_row_height_default'] ?? null;
    return is_numeric($declared) ? max(80, min(600, (int)$declared)) : 220;
}

function snapsmack_archive_thumb_frame_shadows(): array
{
    return [
        'none'          => 'none',
        'out_1px_grey'  => 'inset 0 0 0 1px #666666',
        'out_1px_white' => 'inset 0 0 0 1px #ffffff',
        'out_1px_dark'  => 'inset 0 0 0 1px #333333',
        'out_3px_grey'  => 'inset 0 0 0 3px #666666',
        'out_3px_white' => 'inset 0 0 0 3px #ffffff',
        'in_1px_grey'   => 'inset 0 0 0 1px #666666',
        'in_1px_white'  => 'inset 0 0 0 1px #ffffff',
        'in_3px_grey'   => 'inset 0 0 0 3px #666666',
        'in_3px_white'  => 'inset 0 0 0 3px #ffffff',
        'dbl_grey'      => 'inset 0 0 0 3px #666666, inset 0 0 0 8px #0d0d0d, inset 0 0 0 9px #666666',
        'dbl_white'     => 'inset 0 0 0 3px #d4d4d4, inset 0 0 0 8px #0d0d0d, inset 0 0 0 9px #d4d4d4',
        'dbl_dark'      => 'inset 0 0 0 3px #333333, inset 0 0 0 8px #0d0d0d, inset 0 0 0 9px #333333',
    ];
}

function snapsmack_apply_skin_settings(array &$settings, string $skin_slug, bool $public_archive = false): void
{
    // Keys owned exclusively by Global Vibe -- skin-scoped copies must never
    // override these, even if a stale prefixed DB row exists from a previous
    // manifest version.
    $global_only = [
        'show_wall_link',
        'wall_rows',
        'wall_gap',
        'wall_reflect',
        'wall_friction',
        'wall_dragweight',
        'wall_theme',
        'active_skin',
        'site_url',
        'site_name',
        'archive_layout',
        'thumb_size',
        'exif_display_enabled',
        // Archive/calendar settings are global (managed via Archive Appearance,
        // not per-skin). Skin-scoped stale copies must never override these.
        'archive_calendar_enabled',
        'archive_calendar_default_open',
        'archive_show_layout_toggle',
        'archive_thumb_style',
        'calendar_side',
        'calendar_months',
        'calendar_post_count',
        // Masonry settings -- global, managed via Archive Appearance.
        'masonry_use_thumbs',
        'justified_row_height',
    ];

    $prefix     = $skin_slug . '__';
    $prefix_len = strlen($prefix);

    // JIVE TURKEY predates per-skin scoping and deliberately names its
    // presentation controls with a private jt_ prefix. Those bare values
    // cannot belong to another skin. Keep them as the migration source when
    // no scoped copy exists instead of replacing legitimate saved colours,
    // scrims and layout choices with the manifest defaults.
    $legacy_owned_prefix = $skin_slug === 'jive-turkey' ? 'jt_' : '';

    // A short-lived Skin Admin regression copied the currently selected font
    // from one skin into the scoped row of the next skin that was saved.  Once
    // scoped, those values looked intentional and survived the general legacy
    // key repair.  These are the exact combinations observed on the affected
    // installs; discard only those combinations so every other customization
    // remains authoritative.
    $known_font_leaks = [
        'galleria' => [
            'htbs_title_font' => 'Libre Baskerville',
        ],
        'true-grit' => [
            'header_font_family' => 'Playfair Display',
        ],
    ];
    $leak_profile = $known_font_leaks[$skin_slug] ?? [];
    if ($leak_profile) {
        $matches_profile = true;
        foreach ($leak_profile as $bare_key => $leaked_value) {
            $scoped_key = $prefix . $bare_key;
            $confirmed_key = $scoped_key . '__confirmed';
            if (!array_key_exists($scoped_key, $settings)
                || (string)$settings[$scoped_key] !== $leaked_value
                || (string)($settings[$confirmed_key] ?? '') === '1') {
                $matches_profile = false;
                break;
            }
        }
        if ($matches_profile) {
            foreach ($leak_profile as $bare_key => $_leaked_value) {
                unset($settings[$prefix . $bare_key], $settings[$bare_key]);
            }
        }
    }

    // A bare legacy value may belong to whichever skin was saved before
    // per-skin scoping existed.  Do not let it bleed into another skin.  For
    // every option declared by this skin, use its scoped value when one exists
    // and otherwise restore the manifest default.  Without this pass, merely
    // opening and saving a skin can permanently stamp another skin's font,
    // colour, or layout choice into it.
    // Recompute these internal keys each time so incoming settings cannot supply them.
    unset($settings['_archive_appearance_cols'], $settings['_archive_grid_cols'], $settings['_saved_archive_thumb_style']);
    $manifest_path = dirname(__DIR__) . '/skins/' . $skin_slug . '/manifest.json';
    if (is_file($manifest_path)) {
        $manifest = json_decode((string) file_get_contents($manifest_path), true);
        // Capture the site value before the loop can overlay IMPACT PRINTER's browse_cols.
        $archive_appearance_cols = $settings['browse_cols'] ?? '4';
        foreach (($manifest['options'] ?? []) as $bare_key => $meta) {
            if (in_array($bare_key, $global_only, true)) {
                continue;
            }
            $scoped_key = $prefix . $bare_key;
            $migrated_key = is_array($meta) && !empty($meta['migrated_from'])
                ? $prefix . (string)$meta['migrated_from'] : '';
            if (!empty($meta['archive_appearance_fallback'])) {
                // The prepared grid class uses the original site setting
                // unless the owner saved an override for this skin.
                $settings['_archive_appearance_cols'] = $archive_appearance_cols;
                $override = $settings[$scoped_key] ?? $settings[$migrated_key] ?? null;
                $settings['_archive_grid_cols'] = $override === null
                    ? $archive_appearance_cols
                    : snapsmack_skin_migrated_value((string)$override, $meta);
            }
            if (array_key_exists($scoped_key, $settings)) {
                $settings[$bare_key] = $settings[$scoped_key];
            } elseif ($migrated_key !== '' && array_key_exists($migrated_key, $settings)) {
                // A renamed/reshaped control with no value of its own yet inherits
                // the value of the control it replaced, so no live grid changes.
                $settings[$bare_key] = snapsmack_skin_migrated_value(
                    (string) $settings[$migrated_key], $meta
                );
            } elseif ($legacy_owned_prefix !== ''
                && str_starts_with((string)$bare_key, $legacy_owned_prefix)
                && array_key_exists($bare_key, $settings)) {
                // Preserve the skin's unambiguously owned pre-scope value.
            } elseif (is_array($meta) && array_key_exists('default', $meta)) {
                $settings[$bare_key] = $meta['default'];
            } else {
                unset($settings[$bare_key]);
            }
        }
    }

    foreach ($settings as $key => $val) {
        if (strpos($key, $prefix) === 0) {
            $bare_key = substr($key, $prefix_len);
            if (!in_array($bare_key, $global_only, true)) {
                $settings[$bare_key] = $val;
            }
        }
    }

    // A saved layout choice on a skin is a public default. Keep the global
    // value in admin and respect an explicit site-wide archive disable.
    if ($public_archive && ($settings['archive_layout'] ?? null) !== 'none') {
        $mode = (string)($settings[$prefix . 'archive_layout'] ?? '');
        $options = $manifest['options']['archive_layout']['options'] ?? [];
        $features = $manifest['features'] ?? [];
        if (isset($options[$mode]) && in_array($mode, (array)($features['archive_layouts'] ?? []), true)) {
            if (in_array($mode, ['square', 'cropped'], true) && ($features['thumbs_supported'] ?? true) !== false) {
                $settings['archive_layout'] = 'thumbs';
                $settings['archive_thumb_style'] = $mode;
                $settings['_saved_archive_thumb_style'] = $mode;
            } elseif ($mode === 'masonry' && ($features['masonry_supported'] ?? true) !== false) {
                $settings['archive_layout'] = 'masonry';
            }
        }
    }
}
/**
 * What a settings slider writes after its number: [for any number, for 1].
 *
 * SS-2019: the page wrote PX whenever a control named no unit, so a months
 * slider read "2PX". This is the label on the settings page only. The unit in
 * the generated CSS is worked out where the CSS is written.
 */
function snapsmack_slider_unit(array $control): array {
    if (isset($control['unit'])) {
        $unit = strtoupper((string)$control['unit']);
        return [$unit, $unit];
    }
    $label = (string)($control['label'] ?? '');
    if (preg_match('/\(\s*(px|ms|%|months)\s*\)/i', $label, $named)) {
        $unit = strtoupper($named[1]);
        return $unit === 'MONTHS' ? [' MONTHS', ' MONTH'] : [$unit, $unit];
    }
    // No unit anywhere. An ordinary CSS property is written in pixels; a
    // custom property or a plain setting is a bare number, such as a count.
    $property = trim((string)($control['property'] ?? ''));
    return $property !== '' && !str_starts_with($property, '--') ? ['PX', 'PX'] : ['', ''];
}

// ===== SNAPSMACK EOF =====
