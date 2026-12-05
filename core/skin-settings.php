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
 * The exact scoped font values a short-lived Skin Admin regression copied from
 * one skin into the next (30fe8decb). Moved out of
 * snapsmack_apply_skin_settings() unchanged so the skin save path can see the
 * same list (SS-1012).
 *
 * @return array<string, array<string, string>> skin => [bare key => leaked value]
 */
function snapsmack_skin_known_font_leaks(): array
{
    return [
        'galleria' => [
            'htbs_title_font' => 'Libre Baskerville',
        ],
        'true-grit' => [
            'header_font_family' => 'Playfair Display',
        ],
    ];
}

/**
 * The settings row Smooth Your Skin writes when the owner saves a skin whose
 * fonts the leak repair would otherwise mask (SS-1012). Scoped to the skin; its
 * presence means the scoped font values are the owner's own choice.
 */
function snapsmack_skin_font_leak_reviewed_key(string $skin_slug): string
{
    return $skin_slug . '__snapsmack_font_leak_reviewed';
}

/**
 * SS-1012: does this skin save carry a font the leak repair masks? When it
 * does, smack-skin.php records snapsmack_skin_font_leak_reviewed_key().
 *
 * @param array<string, mixed> $posted the posted skin_opt array
 */
function snapsmack_skin_save_reviews_font_leak(string $skin_slug, array $posted): bool
{
    $leak = snapsmack_skin_known_font_leaks()[$skin_slug] ?? [];
    return $leak !== [] && array_intersect_key($leak, $posted) !== [];
}

/**
 * SS-1802: the settings rows the Solo Image Appearance form writes. The
 * active skin's solo controls (and a font control's size companion) are skin
 * options and are stored scoped, "<skin>__<key>", clamped like Smooth Your
 * Skin; every other field on the page is a site setting and stays bare.
 *
 * @param array<string, mixed>                $posted    $_POST['settings']
 * @param array<string, array<string, mixed>> $solo_opts manifest options with admin_page 'solo'
 * @return array<int, array{0: string, 1: mixed}> [setting_key, value]
 */
function snapsmack_solo_appearance_rows(array $posted, string $skin_slug, array $solo_opts): array
{
    $scoped = [];
    foreach ($solo_opts as $key => $meta) {
        $scoped[(string)$key] = true;
        if (is_array($meta) && empty($meta['no_size_slider'])) {
            $scoped[(string)($meta['sz_key_override'] ?? ($key . '_size'))] = true;
        }
    }
    if ($scoped !== [] && $skin_slug !== '' && !function_exists('snapsmack_clamp_skin_option')) {
        require_once __DIR__ . '/skin-presentation.php';
    }
    $rows = [];
    foreach ($posted as $key => $value) {
        $key = (string)$key;
        if ($skin_slug !== '' && isset($scoped[$key])) {
            $rows[] = [$skin_slug . '__' . $key, snapsmack_clamp_skin_option($skin_slug, $key, $value)];
        } else {
            $rows[] = [$key, $value];
        }
    }
    return $rows;
}

function snapsmack_apply_skin_settings(array &$settings, string $skin_slug): void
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
    //
    // SS-1012 (Codex 13102): those values are also real fonts an owner can
    // pick, and the mask could not tell a leftover from a choice, so choosing
    // Libre Baskerville on GALLERIA or Playfair Display on TRUE GRIT saved and
    // rendered the default. Smooth Your Skin now records, per skin, that the
    // owner has saved that skin's fonts since this fix
    // (snapsmack_skin_font_leak_reviewed_key()). Once recorded, the scoped value
    // is the owner's own and is never discarded. A site still carrying the
    // leak and never re-saved keeps the repair exactly as before.
    $leak_profile = snapsmack_skin_known_font_leaks()[$skin_slug] ?? [];
    if ($leak_profile && array_key_exists(snapsmack_skin_font_leak_reviewed_key($skin_slug), $settings)) {
        $leak_profile = [];
    }
    if ($leak_profile) {
        $matches_profile = true;
        foreach ($leak_profile as $bare_key => $leaked_value) {
            $scoped_key = $prefix . $bare_key;
            if (!array_key_exists($scoped_key, $settings)
                || (string)$settings[$scoped_key] !== $leaked_value) {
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
    unset($settings['_archive_appearance_cols'], $settings['_archive_grid_cols']);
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
}
// ===== SNAPSMACK EOF =====
