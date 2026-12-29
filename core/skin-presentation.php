<?php
/**
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 */
declare(strict_types=1);

require_once __DIR__ . '/font-stack.php';
require_once __DIR__ . '/trusted-html.php';
require_once __DIR__ . '/menu-presentation.php';
require_once __DIR__ . '/public-skin-presentation.php';

function snapsmack_skin_int(array $settings, string $key, int $default, int $min, int $max): int
{
    $value = filter_var($settings[$key] ?? $default, FILTER_VALIDATE_INT);
    return max($min, min($max, $value === false ? $default : $value));
}

function snapsmack_skin_hex(array $settings, string $key, string $default): string
{
    $value = trim((string)($settings[$key] ?? $default));
    return preg_match('/^#[0-9a-f]{6}$/i', $value) ? strtolower($value) : $default;
}

function snapsmack_skin_rgba(string $hex, int $opacity): string
{
    $hex = ltrim($hex, '#');
    return sprintf('rgba(%d,%d,%d,%.2F)', hexdec(substr($hex, 0, 2)), hexdec(substr($hex, 2, 2)), hexdec(substr($hex, 4, 2)), $opacity / 100);
}

function snapsmack_skin_glow(array $settings, string $prefix, int $defaultOpacity = 0): string
{
    $size = snapsmack_skin_int($settings, $prefix . '_size', 0, 0, 40);
    $opacity = snapsmack_skin_int($settings, $prefix . '_opacity', $defaultOpacity, 0, 100);
    if ($size === 0 || $opacity === 0) return 'none';
    $hex = ltrim(snapsmack_skin_hex($settings, $prefix . '_color', '#000000'), '#');
    [$r, $g, $b] = [hexdec(substr($hex, 0, 2)), hexdec(substr($hex, 2, 2)), hexdec(substr($hex, 4, 2))];
    return sprintf('0 0 %dpx rgba(%d,%d,%d,%.2F),0 0 %dpx rgba(%d,%d,%d,%.2F)',
        $size, $r, $g, $b, $opacity / 100, $size * 2, $r, $g, $b, $opacity / 200);
}

function snapsmack_declared_option_int(array $options, string $key, int $min, int $max): int
{
    $value = $options[$key] ?? null;
    return is_numeric($value) ? max($min, min($max, (int)$value)) : $min;
}

function snapsmack_declared_option_hex(array $options, string $key): string
{
    $value = (string)($options[$key] ?? '');
    return preg_match('/^#[0-9a-f]{6}$/i', $value) ? strtolower($value) : '#000000';
}

function snapsmack_declared_option_glow(array $options, string $prefix): string
{
    $size = snapsmack_declared_option_int($options, $prefix . '_size', 0, 40);
    $opacity = snapsmack_declared_option_int($options, $prefix . '_opacity', 0, 100);
    if ($size === 0 || $opacity === 0) return 'none';
    $hex = ltrim(snapsmack_declared_option_hex($options, $prefix . '_color'), '#');
    [$r, $g, $b] = [hexdec(substr($hex, 0, 2)), hexdec(substr($hex, 2, 2)), hexdec(substr($hex, 4, 2))];
    return sprintf('0 0 %dpx rgba(%d,%d,%d,%.2F),0 0 %dpx rgba(%d,%d,%d,%.2F)',
        $size, $r, $g, $b, $opacity / 100, $size * 2, $r, $g, $b, $opacity / 200);
}

function snapsmack_declared_option_shadow(array $options, string $prefix): string
{
    $size = snapsmack_declared_option_int($options, $prefix . '_size', 0, 3);
    $opacity = snapsmack_declared_option_int($options, $prefix . '_opacity', 0, 100);
    if ($size === 0 || $opacity === 0) return 'none';
    $hex = ltrim(snapsmack_declared_option_hex($options, $prefix . '_color'), '#');
    [$r,$g,$b] = [hexdec(substr($hex,0,2)),hexdec(substr($hex,2,2)),hexdec(substr($hex,4,2))];
    $alpha = number_format($opacity / 100, 2, '.', '');
    return "0 {$size}px {$size}px -{$size}px rgba({$r},{$g},{$b},{$alpha}),inset 0 {$size}px {$size}px -{$size}px rgba({$r},{$g},{$b},{$alpha})";
}

function snapsmack_declared_media_url(array $options, string $key): string
{
    $path = trim((string)($options[$key] ?? ''));
    if ($path === '' || str_contains($path, '..') || preg_match('#^(?:[a-z]+:|/)#i', $path) || !preg_match('#^[A-Za-z0-9._/\-]+$#', $path)) return '';
    $base = defined('BASE_URL') ? rtrim((string)BASE_URL, '/') . '/' : '/';
    return $base . ltrim($path, '/');
}

/**
 * Validate the inert option vocabulary declared by a schema-v2 skin.
 *
 * The resulting values are display data, not authority: unknown settings are
 * discarded, strings are bounded, colours are validated, numbers are clamped,
 * and selects cannot escape their manifest choices.
 */
/**
 * A skin's own colour packs, read from its manifest.
 *
 * These were PHP arrays inside this file: 59 hex colours for PARADE's twelve
 * flags, 27 for AURORA, 24 for JIVE TURKEY's four colourways. That put 114 of
 * a skin's colours in CMS core, against the rule that colour belongs to the
 * skin, and it meant adding a flag or a colourway was a CMS release rather
 * than a skin release.
 *
 * Returns [] for a skin that declares none, which is the same thing an
 * unknown pack name produced before: the caller's own fallback applies.
 */
/**
 * COMPATIBILITY SHIM -- DELETE WHEN THE FLEET'S SKINS ARE UPDATED.
 *
 * These three skins now carry their own colour packs in their manifests, and
 * the manifest always wins. This copy exists for one reason: a site running
 * the new CMS with an older installed skin would otherwise publish an empty
 * palette and render its flags, auroras and colourways with NO COLOUR AT ALL,
 * silently, until someone packaged the skin.
 *
 * That is precisely the fault OPAUDIT 023 is about -- the CMS and the skin
 * ship through different channels, a site can sit on CMS 0.7.898D with skin
 * 1.2.46 for days, and nothing warns anyone. Measured before this was added:
 * new CMS + old PARADE published "[]" to the flag engine.
 *
 * REMOVAL TEST: when every site running PARADE, AURORA or JIVE TURKEY serves a
 * skin version at or above PARADE 1.2.49 / AURORA 1.0.50 / JIVE TURKEY 0.1.38,
 * delete this function and the branch that calls it, and lower the colour
 * budget in tests/skin-owns-its-colour.php to what is left.
 */
function snapsmack_legacy_skin_palettes(string $skinSlug): array
{
    $legacy = [
        'parade' => [
            'rainbow'=>['#e40303','#ff8c00','#ffed00','#008026','#004dff','#750787'],
            'trans'=>['#5bcffb','#f5abb9','#ffffff','#f5abb9','#5bcffb'],
            'bi'=>['#d60270','#d60270','#9b4f96','#0038a8','#0038a8'],
            'nonbinary'=>['#fff430','#ffffff','#9c59d1','#000000'],
            'pan'=>['#ff218c','#ffd800','#21b1ff'],
            'lesbian'=>['#d52d00','#ef7627','#ff9a56','#ffffff','#d162a4','#b55690','#a30262'],
            'asexual'=>['#000000','#a3a3a3','#ffffff','#800080'],
            'aromantic'=>['#3da542','#a7d379','#ffffff','#a9a9a9','#000000'],
            'genderfluid'=>['#ff75a2','#ffffff','#be18d6','#000000','#333ebd'],
            'genderqueer'=>['#b57edc','#ffffff','#4a8123'],
            'progress'=>['#e40303','#ff8c00','#ffed00','#008026','#004dff','#750787'],
            'two-spirit'=>['#e40303','#ff8c00','#ffed00','#008026','#004dff','#750787'],
        ],
        'aurora' => [
            'aurora'=>['#56e86a','#7df06a','#56e86a','#2fe6a0','#56e86a','#39b6f0','#56e86a','#9bf25a','#56e86a','#2f7fe0','#56e86a','#f2d24a','#56e86a','#ff5566','#56e86a','#46c0c0'],
            'borealis-ice'=>['#7cffcb','#00cec9','#4899f0','#9bd7ff','#7cffcb'],
            'solar'=>['#61e96e','#d6f15a','#f0b429','#f0653e','#d6336c','#61e96e'],
        ],
        'jive-turkey' => [
            'BARF'=>['cream'=>'#efe7cf','colors'=>['#c9b23a','#6e7f39','#6b4a2a'],'centre'=>'#c9b23a','dark'=>'#40301c'],
            'BLECH'=>['cream'=>'#efe3cd','colors'=>['#6a3b86','#dd7328','#c39a3f'],'centre'=>'#c39a3f','dark'=>'#33223e'],
            'GROOVY'=>['cream'=>'#f2e7d6','colors'=>['#7b3f9e','#e368a4','#3f7cc4'],'centre'=>'#e368a4','dark'=>'#2b2340'],
            'HARVEST'=>['cream'=>'#f2e2c0','colors'=>['#d99a2b','#bd4e1f','#6b3f24'],'centre'=>'#d99a2b','dark'=>'#38220f'],
        ],
    ];
    return $legacy[$skinSlug] ?? [];
}

function snapsmack_skin_palettes(string $skinSlug): array
{
    $skinSlug = preg_replace('/[^a-z0-9-]/', '', strtolower($skinSlug));
    if ($skinSlug === '') return [];
    $path = dirname(__DIR__) . '/skins/' . $skinSlug . '/manifest.json';
    if (!is_file($path)) return [];
    try {
        $manifest = json_decode((string)file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
    } catch (Throwable $e) {
        return [];
    }
    $palettes = $manifest['palettes'] ?? null;
    if (!is_array($palettes)) $palettes = snapsmack_legacy_skin_palettes($skinSlug);
    if (!is_array($palettes) || $palettes === []) return [];
    // Bounded: a pack is a list of #rrggbb, or a named group of them. Anything
    // else is dropped rather than reaching a stylesheet or an engine.
    $clean = static function ($value) use (&$clean) {
        if (is_string($value)) return preg_match('/^#[0-9a-f]{6}$/i', $value) ? strtolower($value) : null;
        if (!is_array($value)) return null;
        $out = [];
        foreach ($value as $k => $v) {
            $c = $clean($v);
            if ($c !== null) $out[$k] = $c;
        }
        return $out === [] ? null : $out;
    };
    $out = [];
    foreach ($palettes as $name => $pack) {
        if (!is_string($name)) continue;
        $c = $clean($pack);
        if ($c !== null) $out[$name] = $c;
    }
    return $out;
}

function snapsmack_declared_skin_options(array $settings, string $skinSlug): array
{
    $skinSlug = preg_replace('/[^a-z0-9-]/', '', strtolower($skinSlug));
    if ($skinSlug === '') return [];
    $path = dirname(__DIR__) . '/skins/' . $skinSlug . '/manifest.json';
    if (!is_file($path)) return [];
    try {
        $manifest = json_decode((string)file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
    } catch (Throwable $e) {
        return [];
    }
    if (($manifest['schema_version'] ?? 0) !== 2 || !is_array($manifest['options'] ?? null)) return [];

    $out = [];
    foreach ($manifest['options'] as $key => $definition) {
        if (!is_string($key) || !preg_match('/^[a-zA-Z0-9_-]{1,100}$/', $key) || !is_array($definition)) continue;
        $value = $settings[$key] ?? ($definition['default'] ?? '');
        $type = strtolower((string)($definition['type'] ?? 'text'));
        if (in_array($type, ['checkbox', 'toggle', 'boolean'], true)) {
            $out[$key] = in_array((string)$value, ['1', 'true', 'on', 'yes'], true);
            continue;
        }
        if (in_array($type, ['range', 'range_numeric', 'number'], true)) {
            $min = is_numeric($definition['min'] ?? null) ? (float)$definition['min'] : -100000;
            $max = is_numeric($definition['max'] ?? null) ? (float)$definition['max'] : 100000;
            $number = is_numeric($value) ? (float)$value : (is_numeric($definition['default'] ?? null) ? (float)$definition['default'] : 0.0);
            $out[$key] = max($min, min($max, $number));
            continue;
        }
        if ($type === 'select' && is_array($definition['options'] ?? null)) {
            $allowed = array_map('strval', array_keys($definition['options']));
            $candidate = (string)$value;
            $fallback = (string)($definition['default'] ?? ($allowed[0] ?? ''));
            $out[$key] = in_array($candidate, $allowed, true) ? $candidate : $fallback;
            continue;
        }
        if (in_array($type, ['color', 'colour'], true)) {
            $candidate = trim((string)$value);
            $fallback = trim((string)($definition['default'] ?? '#000000'));
            $out[$key] = preg_match('/^#[0-9a-f]{6}$/i', $candidate) ? strtolower($candidate)
                : (preg_match('/^#[0-9a-f]{6}$/i', $fallback) ? strtolower($fallback) : '#000000');
            continue;
        }
        if ($type === 'textarea') {
            // SS-1781 (Muse 12439): a multi-line owner list must not be cut at
            // 500 characters on the render path. Kept whole; whoever prints it
            // escapes it as text.
            $out[$key] = trim((string)$value);
            continue;
        }
        $out[$key] = substr(trim((string)$value), 0, 500);
    }

    // Every font control in Skin Admin draws a size slider beneath it, named
    // <key>_size (or the manifest's sz_key_override). The slider saves like any
    // other control and snapsmack_declared_skin_style() already looks for it --
    // but it only looks inside this array, and this loop only carries keys the
    // manifest declares as options. Forty-five sliders across thirteen skins use
    // a key no manifest declares, so the value was written on every save and read
    // by nothing: the font changed and its size never did. Carry the saved number
    // here, clamped to the slider's own range, so the control does what it says.
    foreach ($manifest['options'] as $key => $definition) {
        if (!is_array($definition) || isset($out[$key . '_size'])) continue;
        $isFont = (($definition['property'] ?? '') === 'font-family') || !empty($definition['is_font']);
        if (!$isFont || !empty($definition['no_size_slider'])) continue;
        $sizeKey = (string)($definition['sz_key_override'] ?? ($key . '_size'));
        if (isset($manifest['options'][$sizeKey])) continue;   // declared; already carried
        if (!array_key_exists($sizeKey, $settings) || !is_numeric($settings[$sizeKey])) continue;
        $range = is_array($definition['size'] ?? null) ? $definition['size'] : [];
        $min = is_numeric($range['min'] ?? null) ? (float)$range['min'] : 0.5;
        $max = is_numeric($range['max'] ?? null) ? (float)$range['max'] : 4.0;
        $out[$sizeKey] = max($min, min($max, (float)$settings[$sizeKey]));
    }

    return $out;
}

/**
 * Clamp one posted skin-option value to the manifest before it is stored.
 *
 * Skin Admin's save path (smack-skin.php 4a) writes $_POST['skin_opt'] straight
 * into scoped settings. Nothing stopped a stale or tampered POST storing a
 * NUMBER under a control's floor -- e.g. a header font size below its minimum.
 * The render path, snapsmack_declared_skin_options() above, already clamps the
 * same bounds on the way out; this is the matching guard on the way in, so the
 * floor holds at save as well as at display (defence in depth).
 *
 * It clamps only numeric controls: a declared range/number option, and a font
 * control's <key>_size companion slider (sz_key_override), each to its own
 * manifest range, mirroring the two numeric blocks above. Every other key -- and
 * any non-numeric value -- is returned UNCHANGED, so no legitimate control
 * (select, colour, text, checkbox) is ever rejected or truncated here; those
 * stay validated on the render path. A key the manifest does not know is
 * returned as-is.
 */
function snapsmack_clamp_skin_option(string $skinSlug, string $key, $value)
{
    $skinSlug = preg_replace('/[^a-z0-9-]/', '', strtolower($skinSlug));
    if ($skinSlug === '' || !preg_match('/^[a-zA-Z0-9_-]{1,100}$/', $key)) return $value;
    if (!is_numeric($value)) return $value;                 // only numeric controls are clamped here
    $path = dirname(__DIR__) . '/skins/' . $skinSlug . '/manifest.json';
    if (!is_file($path)) return $value;
    try {
        $manifest = json_decode((string)file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
    } catch (Throwable $e) {
        return $value;
    }
    if (!is_array($manifest['options'] ?? null)) return $value;
    $options = $manifest['options'];

    // A declared numeric control: clamp to its own min/max.
    $definition = $options[$key] ?? null;
    if (is_array($definition)
        && in_array(strtolower((string)($definition['type'] ?? 'text')), ['range', 'range_numeric', 'number'], true)) {
        $min = is_numeric($definition['min'] ?? null) ? (float)$definition['min'] : -100000;
        $max = is_numeric($definition['max'] ?? null) ? (float)$definition['max'] : 100000;
        return snapsmack_skin_number_string(max($min, min($max, (float)$value)));
    }

    // A font control's companion size slider (<key>_size / sz_key_override),
    // clamped to the font's own size range -- mirrors the companion block above.
    foreach ($options as $optKey => $def) {
        if (!is_array($def)) continue;
        $isFont = (($def['property'] ?? '') === 'font-family') || !empty($def['is_font']);
        if (!$isFont || !empty($def['no_size_slider'])) continue;
        if ((string)($def['sz_key_override'] ?? ($optKey . '_size')) !== $key) continue;
        $range = is_array($def['size'] ?? null) ? $def['size'] : [];
        $min = is_numeric($range['min'] ?? null) ? (float)$range['min'] : 0.5;
        $max = is_numeric($range['max'] ?? null) ? (float)$range['max'] : 4.0;
        return snapsmack_skin_number_string(max($min, min($max, (float)$value)));
    }

    return $value;
}

/** A clamped number as a compact string, so it stores the way the POST did (no trailing .0). */
function snapsmack_skin_number_string(float $n): string
{
    return ($n == (int)$n) ? (string)(int)$n : rtrim(rtrim(sprintf('%.4f', $n), '0'), '.');
}

/** CMS-owned presentation model shared by every strict skin. */
function snapsmack_skin_presentation(array $settings, string $skinSlug): array
{
    $presentation = ['options' => snapsmack_declared_skin_options($settings, $skinSlug)];
    $presentation += snapsmack_public_skin_presentation($skinSlug, $presentation['options'], $settings);
    if ($skinSlug === 'instant-camera' || $skinSlug === 'sliders') {
        $presentation += snapsmack_instant_camera_presentation($presentation['options'], $settings);
    }
    if ($skinSlug === 'instant-camera') {
        $presentation['background'] = [
            'mode' => (string)($presentation['options']['ic_bg_mode'] ?? ''),
            'cycle' => snapsmack_declared_option_int($presentation['options'], 'ic_cycle_secs', 3, 120),
            'racetrack_speed' => snapsmack_declared_option_int($presentation['options'], 'ic_rt_speed', 1, 100),
            'racetrack_count' => snapsmack_declared_option_int($presentation['options'], 'ic_rt_count', 1, 200),
            'racetrack_size' => snapsmack_declared_option_int($presentation['options'], 'ic_rt_size', 40, 500),
            'racetrack_opacity' => snapsmack_declared_option_int($presentation['options'], 'ic_rt_opacity', 0, 100),
            'rainfall_density' => snapsmack_declared_option_int($presentation['options'], 'ic_rf_density', 1, 100),
            'rainfall_speed' => snapsmack_declared_option_int($presentation['options'], 'ic_rf_speed', 1, 100),
            'rainfall_angle' => snapsmack_declared_option_int($presentation['options'], 'ic_rf_angle', -90, 90),
            'rainfall_thickness' => snapsmack_declared_option_int($presentation['options'], 'ic_rf_thickness', 1, 20),
            'rainfall_color' => snapsmack_declared_option_hex($presentation['options'], 'ic_rf_color'),
            'rainfall_opacity' => snapsmack_declared_option_int($presentation['options'], 'ic_rf_opacity', 0, 100),
            'initial_count' => $presentation['mayhem_initial_count'],
            'max_width' => $presentation['mayhem_max_width'],
            'overlap_max' => $presentation['mayhem_overlap_max'],
            'drift' => $presentation['mayhem_drift'] ? '1' : '0',
            'warp' => $presentation['mayhem_warp'] ? '1' : '0',
        ];
    }
    if ($skinSlug === 'sliders') {
        $presentation += snapsmack_sliders_presentation($presentation['options']);
        $opacity = snapsmack_declared_option_int($presentation['options'], 'sl_opacity', 0, 95);
        $wallOpacity = snapsmack_declared_option_int($presentation['options'], 'sl_wall_opacity', 15, 100);
        $existing = isset($presentation['style']) ? (string)$presentation['style'] : '';
        $css = ':root{--ic-scrim:' . number_format($opacity / 100, 2, '.', '')
            . ';--sl-layer-color:' . snapsmack_declared_option_hex($presentation['options'], 'sl_layer_color')
            . ';--sl-wall-opacity:' . number_format($wallOpacity / 100, 2, '.', '') . ';}';
        $presentation['style'] = SnapTrustedHtml::__snapsmackCmsOnly($existing . '<style id="snapsmack-sliders-presentation">' . $css . '</style>');
    }
    if ($skinSlug === 'parade') {
        $presentation += snapsmack_parade_presentation($presentation['options']);
    }
    if ($skinSlug === 'aurora') {
        $presentation += snapsmack_aurora_presentation($presentation['options']);
    }
    // A skin that joins the GRAMOFSMACK grid through its own manifest
    // (features.grid_prefix) is reached through that prefix, so core does not
    // learn its name (tests/agreed-rules-gate.php, rule 5). Only BEATBOX
    // declares one; for every skin without it this is '' and changes nothing.
    if (!function_exists('load_skin_manifest')) require_once __DIR__ . '/skin-manifest.php';
    $declaredGridPrefix = preg_match('/^[a-z0-9][a-z0-9-]{0,63}$/', $skinSlug)
        ? (load_skin_manifest($skinSlug)['features']['grid_prefix'] ?? '') : '';
    $declaredGridPrefix = is_string($declaredGridPrefix) && preg_match('/^[a-z]{2,3}$/D', $declaredGridPrefix) ? $declaredGridPrefix : '';
    if ($declaredGridPrefix === 'bb') {
        $presentation += snapsmack_beatbox_presentation($presentation['options']);
    }
    if ($skinSlug === 'jive-turkey') {
        $presentation += snapsmack_jive_turkey_presentation($presentation['options']);
    }
    if ($skinSlug === 'heuristic') {
        $presentation += snapsmack_heuristic_presentation($presentation['options']);
    }
    if ($skinSlug === 'game-on') {
        $presentation += snapsmack_game_on_presentation($presentation['options']);
    }
    if ($skinSlug === 'chaplin') {
        $presentation += snapsmack_chaplin_presentation($presentation['options']);
        // CHAPLIN's masonry packer (core/intertitle-page-component.php) reads these
        // two from skin_presentation.chaplin. Neither was ever put there, so
        // JUSTIFIED ROW HEIGHT was dead on CHAPLIN since SS-1569 (Sean saved
        // 220, the wall drew 280) and 0.2.39's masonry gap never reached the
        // packer. The owner's row height wins; 188D's 280 only when none is
        // saved (PM 16608: "wire it up").
        if (!function_exists('snapsmack_archive_row_height_default')) require_once __DIR__ . '/skin-settings.php';
        if (!function_exists('load_skin_manifest')) require_once __DIR__ . '/skin-manifest.php';
        $chapRowDefault = snapsmack_archive_row_height_default(load_skin_manifest($skinSlug));
        $presentation['chaplin']['justified_row_height'] = array_key_exists('justified_row_height', $settings)
            ? snapsmack_skin_int($settings, 'justified_row_height', $chapRowDefault, 80, 600) : $chapRowDefault;
        $presentation['chaplin']['masonry_gap'] = is_numeric($presentation['options']['masonry_gap'] ?? null)
            ? snapsmack_declared_option_int($presentation['options'], 'masonry_gap', 2, 25) : 4;

        // THUMBNAIL FRAME, RESTORED ON CHAPLIN (0.2.40, PM 16609). Sean: "THERE IS
        // AN ENTIRE LIST OF CHOICES IN THERE THAT DO NOT WORK WHEN SELECTED."
        // Archive Appearance writes the chosen frame as a saved CSS rule aimed
        // at .thumb-link / .fsog-thumb; SS-1569 (CHAPLIN 0.2.34) gave CHAPLIN's
        // tiles 0.7.188D's markup, which has neither, so every preset stopped
        // reaching the thumbnails. Bringing the old classes back would also
        // bring page-archive.css's forced 3:2 crop and two engines that key on
        // them. Instead the same preset table the admin uses is drawn here on
        // CHAPLIN's own tiles, at render time, from the setting the owner saved:
        // no re-save needed. A chosen frame IS the frame (it replaces CHAPLIN's
        // own border and ring); "No Border" keeps CHAPLIN's own frame.
        if (!function_exists('snapsmack_archive_thumb_frame_shadows')) require_once __DIR__ . '/skin-settings.php';
        $framePresets = snapsmack_archive_thumb_frame_shadows();
        $frameKey = (string)($settings['archive_thumb_frame'] ?? 'none');
        $frameShadow = $framePresets[$frameKey] ?? 'none';
        if ($frameShadow !== 'none') {
            $overlay = "content:'';position:absolute;inset:0;pointer-events:none;box-sizing:border-box;box-shadow:" . $frameShadow . ';';
            snapsmack_presentation_style($presentation, 'snapsmack-chaplin-archive-frame', [],
                '#browse-grid .chap-archive-item .chap-thumb{border-width:0;box-shadow:none;}'
                . '#browse-grid .chap-archive-item .chap-thumb::after{' . $overlay . '}'
                . '#justified-grid .justified-row .justified-item::after{box-shadow:' . $frameShadow . ' !important;}');
        }
    }
    // The justified (masonry) row settings, bounded, for any page component
    // that draws the 'justified-grid' component. Defaults are v0.7.600D
    // GALLERIA's (archive-layout.php read these three from $settings with
    // exactly these fallbacks). Skin-neutral: core does not name a skin here.
    $presentation['justified'] = [
        'row_height' => snapsmack_skin_int($settings, 'justified_row_height', 180, 80, 600),
        'gap' => snapsmack_skin_int($settings, 'justified_gap', 4, 0, 40),
        'ref_width' => snapsmack_skin_int($settings, 'main_canvas_width', 1280, 320, 3000),
    ];
    if ($skinSlug === '52-card-pickup') {
        $presentation['mayhem'] = [
            'api_url' => '?ajax=mayhem',
            'initial_count' => snapsmack_skin_int($settings, 'mayhem_initial_count', 120, 40, 400),
            'max_width' => snapsmack_skin_int($settings, 'mayhem_max_width', 300, 120, 500),
            'overlap_max' => number_format(snapsmack_skin_int($settings, 'mayhem_overlap_max', 85, 40, 95) / 100, 2, '.', ''),
            'drift' => ((string)($settings['mayhem_drift'] ?? '1') !== '0') ? '1' : '0',
            'warp' => ((string)($settings['mayhem_warp'] ?? '1') !== '0') ? '1' : '0',
        ];
    }
    $framePrefixes = ['the-grid'=>'tg','sudden-impact'=>'tg','instant-camera'=>'ic','sliders'=>'ic',
        'aurora'=>'au','parade'=>'pa','jive-turkey'=>'jt','heuristic'=>'he','game-on'=>'go'];
    if ($declaredGridPrefix !== '' && !isset($framePrefixes[$skinSlug])) $framePrefixes[$skinSlug] = $declaredGridPrefix;
    if (isset($framePrefixes[$skinSlug])) {
        $frameStyle = snapsmack_grid_frame_presentation($presentation['options'], $framePrefixes[$skinSlug]);
        if ($frameStyle !== '') {
            $existing = isset($presentation['style']) ? (string)$presentation['style'] : '';
            $presentation['style'] = SnapTrustedHtml::__snapsmackCmsOnly($existing . $frameStyle);
        }
    }
    $gridPrefixes = ['the-grid'=>'tg','sudden-impact'=>'tg','instant-camera'=>'ic','sliders'=>'ic','aurora'=>'au','parade'=>'pa','jive-turkey'=>'jt','heuristic'=>'he','game-on'=>'go'];
    if ($declaredGridPrefix !== '' && !isset($gridPrefixes[$skinSlug])) $gridPrefixes[$skinSlug] = $declaredGridPrefix;
    if (isset($gridPrefixes[$skinSlug])) {
        $common = snapsmack_grid_common_presentation($presentation['options'], $gridPrefixes[$skinSlug]);
        $presentation['grid'] = $common['grid'];
        $existing = isset($presentation['style']) ? (string)$presentation['style'] : '';
        $presentation['style'] = SnapTrustedHtml::__snapsmackCmsOnly($existing . (string)$common['style']);
        if (isset($common['treatment'])) $presentation['treatment'] = $common['treatment'];
    }
    // A photo wall can show one image the owner chose among the photographs: any skin that
    // declares wall_image. No image chosen, or a skin without the option, means none.
    $wallImage = snapsmack_declared_media_url($presentation['options'], 'wall_image');
    $presentation['wall_image'] = [
        'url' => $wallImage,
        'every' => max(2, min(100, (int)($presentation['options']['wall_image_every'] ?? 20))),
    ];
    // The owner's songs, for a skin that declares features.music_player.
    require_once __DIR__ . '/sound-library.php';
    $tracks = snap_sound_tracks($settings, $skinSlug);
    $presentation['music'] = ['count' => count($tracks),
        'tracks' => (string)json_encode($tracks, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE)];
    $declaredStyle = snapsmack_declared_skin_style($skinSlug, $presentation['options']);
    if ($declaredStyle !== '') {
        $existing = isset($presentation['style']) ? (string)$presentation['style'] : '';
        $presentation['style'] = SnapTrustedHtml::__snapsmackCmsOnly($existing . $declaredStyle);
    }
    // PHOTOGRAM is the phone companion for every photoblog. When the desktop
    // presentation is INSTANT CAMERA, carry its measured print format into the
    // mobile grid. This restores uncropped Polaroid/Instax proportions without
    // giving the PHOTOGRAM skin access to settings or presentation logic.
    if ($skinSlug === 'photogram' && ($settings['active_skin'] ?? '') === 'instant-camera') {
        $format = (string)($settings['instant-camera__ic_format'] ?? '');
        $ratios = [
            'polaroid'=>'823 / 1000', 'sx70'=>'1 / 1', 'go'=>'47 / 60',
            'instax_mini'=>'62 / 46', 'instax_wide'=>'99 / 62', 'instax_square'=>'1 / 1',
        ];
        $aspect = $ratios[$format] ?? '';
        if ($format === 'custom') {
            $raw = trim((string)($settings['instant-camera__ic_custom_ratio'] ?? ''));
            if (preg_match('/^\s*(\d{1,4})\s*[:\/xX]\s*(\d{1,4})\s*$/', $raw, $match)
                && (int)$match[1] > 0 && (int)$match[2] > 0) {
                $aspect = (int)$match[1] . ' / ' . (int)$match[2];
            }
        }
        if ($aspect !== '') {
            $existing = isset($presentation['style']) ? (string)$presentation['style'] : '';
            $style = '<style id="snapsmack-photogram-print-format">:root{--pg-tile-aspect:' . $aspect . ';}</style>';
            $presentation['style'] = SnapTrustedHtml::__snapsmackCmsOnly($existing . $style);
        }
    }
    snapsmack_attach_local_font_faces($presentation);
    // THE OWNER'S GUTTER GOES LAST, so it beats a skin's own value. Appended
    // after every skin block above on purpose -- see the function below.
    //
    // It goes through snapsmack_presentation_style() rather than wrapping its
    // own markup. That helper already does exactly this, and every
    // __snapsmackCmsOnly() call site in the product is inventoried by
    // tests/privileged-wrapper-construction-regression.php: a new privileged
    // wrap here would have had to be approved into that list for no reason
    // other than my not having looked for the helper first.
    // Static Page Appearance width and gutter (SS-1121). Strict skins never
    // include core/meta.php, the only place these were printed, so they saved
    // and never reached the page. Same values as meta.php, from the same
    // function. Printed on `html`, not `:root`: this block comes AFTER the
    // skin stylesheet, and a skin that fixes its own value on :root (RATIONAL
    // GEO's 1040px) keeps it, because :root outranks html whatever the order.
    // Every skin that only reads the variable inherits the owner's value.
    require_once __DIR__ . '/static-layout-vars.php';
    $staticLayout = '';
    foreach (snapsmack_static_layout_vars($settings) as $name => $value) {
        $staticLayout .= $name . ':' . $value . ';';
    }
    if ($staticLayout !== '') {
        snapsmack_presentation_style($presentation, 'snapsmack-layout-vars', [], 'html{' . $staticLayout . '}');
    }
    // OH SNAP's pushed variables (SS-1461). After the skin's own blocks so the
    // owner's design wins, before the gutter so the gutter rule above still holds.
    $ohsnapVars = snapsmack_ohsnap_override_vars($settings, $skinSlug);
    if ($ohsnapVars !== []) {
        snapsmack_presentation_style($presentation, 'snapsmack-ohsnap-overrides', $ohsnapVars);
    }
    $gutter = snapsmack_owner_gutter_px($settings);
    if ($gutter !== null) {
        snapsmack_presentation_style($presentation, 'snapsmack-owner-gutter',
            ['--grid-gap' => $gutter . 'px']);
    }
    return $presentation;
}

/**
 * The owner's GUTTER setting as a pixel count, or null when it is not set.
 *
 * WHAT WAS WRONG. smack-appearance-archive.php has had a GUTTER slider since
 * it was written. Nothing read it. The only thing that ever mapped a setting
 * to --grid-gap is core/meta.php:35, which reads a DIFFERENT key (browse_gap)
 * and is the legacy render path -- index.php sends every strict skin to
 * snapsmack_public_runtime() and exits before meta.php, and all 30 renderable
 * skins are strict. So the slider moved and nothing happened, on every site.
 *
 * Sean set GUTTER to 4px and reported gaps of roughly 50px. That 50px is
 * literally the fallback in assets/css/page-archive.css -- `gap:
 * var(--grid-gap, 50px)` at lines 27 and 53. He was measuring the CSS
 * default, because no value was ever being emitted.
 *
 * WHY IT RETURNS NULL WHEN THE KEY IS ABSENT. A site that has never touched
 * the slider must not change appearance the day this ships, so the caller
 * emits nothing at all rather than a default. array_key_exists is the test,
 * not a `??` default: a default would emit on every site and move spacing
 * everywhere, which is the opposite of the intent. A key that is present but
 * not numeric is treated as not saved -- emitting 0 there would collapse
 * every gap on the page.
 *
 * ONE THING THIS GUARD DOES NOT COVER, said here because it is easy to miss:
 * the admin form always posts settings[archive_gutter], so the first save of
 * the archive appearance page makes the key present at whatever position the
 * slider is showing -- 4 by default -- even if the owner never dragged it.
 * The help text on that control says so. Making it genuinely opt-in needs a
 * sentinel value or a second control, which is a decision, not a repair.
 *
 * WHY IT GOES LAST. The owner wins over the skin. Nine skins set --grid-gap
 * in their own style.css (aurora, game-on, heuristic, instant-camera,
 * jive-turkey, parade, sliders, sudden-impact, the-grid) and eight of those
 * also emit it from a declared _gap option through
 * snapsmack_grid_common_presentation(). A skin's style.css is a <link> ahead
 * of this inline block in every strict head, and the option block is appended
 * before this one, so at equal specificity this declaration wins both. That
 * is the ruling: the owner's saved value beats a skin's default, and a skin's
 * default stands until the owner touches the control.
 *
 * The range matches the slider in the admin -- min 0, max 40 -- so a value
 * edited in the database cannot emit something the control could not produce.
 */
function snapsmack_owner_gutter_px(array $settings): ?int
{
    if (!array_key_exists('archive_gutter', $settings)) return null;
    $raw = $settings['archive_gutter'];
    if (is_bool($raw) || is_array($raw) || is_null($raw)) return null;
    if (!is_numeric((string)$raw)) return null;
    $val = (int)max(0, min(40, (int)(float)(string)$raw));
    // 988D: the slider's default position (4) is posted on every save even when
    // the owner never dragged it, so a value nobody chose used to override the
    // skin's own gap and the archive looked crammed (TRUE GRIT after 987D). The
    // default IS indistinguishable from an untouched save, so 4 means "use the
    // skin's spacing" -- emit nothing and let the skin's own fallback win. Any
    // other value is a real choice and is honoured, including on sites saved
    // before this fix (they recover on deploy with no re-save). The explicit
    // opt-in archive_gutter_mode=custom can still emit a literal 4.
    if ((string)($settings['archive_gutter_mode'] ?? '') === 'custom') return $val;
    if ($val === 4) return null;
    return $val;
}

/**
 * Wrap a manifest option's css in exactly one set of braces.
 *
 * 143 of the 145 css values across the 30 skins already carry their own
 * braces -- "{ border: 1px solid #555 !important; }" -- because that is what
 * the admin compiler in smack-skin.php expects, and it concatenates the
 * selector and the css with nothing in between. This compiler added a second
 * pair, producing "img.post-image {{ border: ... }}", which is invalid and
 * discards the whole rule. Every custom- control on every strict skin was
 * therefore dead: hero image frames, thumbnail borders, dropcaps. Visible on
 * photowalk.ing as an About page whose photograph had lost its border.
 */
function snapsmack_skin_css_block(string $selector, string $css): string
{
    $css = trim($css);
    if (str_starts_with($css, '{') && str_ends_with($css, '}')) {
        $css = trim(substr($css, 1, -1));
    }
    return $css === '' ? '' : $selector . '{' . $css . '}';
}

/**
 * Compile the inert selector/property declarations from a schema-v2 manifest.
 *
 * The old public CSS cache carried these values, but that cache is global and
 * can belong to whichever skin was saved most recently.  Strict skins instead
 * compile their own validated, skin-scoped options on every render.  This is
 * the presentation half of the schema-v2 contract: it restores every declared
 * font, colour and layout variable without giving the skin database access or
 * executable PHP.
 */
function snapsmack_declared_skin_style(string $skinSlug, array $options): string
{
    $skinSlug = preg_replace('/[^a-z0-9-]/', '', strtolower($skinSlug));
    $path = dirname(__DIR__) . '/skins/' . $skinSlug . '/manifest.json';
    if ($skinSlug === '' || !is_file($path)) return '';
    try {
        $manifest = json_decode((string)file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
    } catch (Throwable $e) {
        return '';
    }
    if (($manifest['schema_version'] ?? 0) !== 2 || !is_array($manifest['options'] ?? null)) return '';

    $rules = [];
    foreach ($manifest['options'] as $key => $definition) {
        if (!is_string($key) || !is_array($definition) || !array_key_exists($key, $options)) continue;
        $selector = trim((string)($definition['selector'] ?? ''));
        $property = trim((string)($definition['property'] ?? ''));
        if ($selector === '' || $property === '' || str_starts_with($property, 'data-')) continue;
        $value = $options[$key];
        $type = strtolower((string)($definition['type'] ?? 'text'));
        $numeric = in_array($type, ['range', 'range_numeric', 'number'], true);
        if (!empty($definition['omit_if_default']) && array_key_exists('default', $definition)) {
            if ($numeric && is_numeric($definition['default'])) {
                // Whole-step sliders can have fractional values from older saves.
                if ($type === 'range' && (float)($definition['step'] ?? 1) === 1.0) {
                    $value = (int)$value;
                }
                if ((float)$value === (float)$definition['default']) continue;
            } elseif (in_array($type, ['color', 'colour'], true)
                && strcasecmp((string)$value, (string)$definition['default']) === 0) {
                continue;
            }
        }

        if (str_starts_with($property, 'custom-')) {
            $choice = $definition['options'][(string)$value] ?? null;
            if (is_array($choice) && is_string($choice['css'] ?? null) && trim($choice['css']) !== '') {
                $block = snapsmack_skin_css_block($selector, (string)$choice['css']);
                if ($block !== '') $rules[] = $block;
            }
            continue;
        }
        if ($type === 'select') {
            $choice = $definition['options'][(string)$value] ?? null;
            if (is_array($choice) && is_string($choice['css'] ?? null) && trim($choice['css']) !== '') {
                $block = snapsmack_skin_css_block($selector, (string)$choice['css']);
                if ($block !== '') $rules[] = $block;
                continue;
            }
        }

        $properties = array_values(array_filter(array_map('trim', explode(',', $property))));
        if (!$properties) continue;
        if ($property === 'font-family') {
            $font = trim((string)$value);
            // An empty optional font means "inherit the skin's presentation".
            // Never turn it into `font-family:"", sans-serif`, which overrides
            // the configured masthead font with the browser default.
            if ($font === '') continue;
            if ($font === 'inherit' || str_contains($font, ',')) {
                $cssValue = $font;
            } else {
                $safe = str_replace(['\\', '"'], ['\\\\', '\\"'], $font);
                // SS-1519: the tail is the option's declared fallback where it
                // has one -- the skin's own stack -- then the known-families
                // table, then nothing at all rather than a guess.
                $tail = snapsmack_font_family_generic_fallback(
                    $font, (string)($definition['fallback'] ?? ''));
                $cssValue = '"' . $safe . '"' . ($tail === '' ? '' : ', ' . $tail);
            }
        } elseif ($numeric) {
            $cssValue = (string)$value . (string)($definition['unit'] ?? (str_starts_with($property, '--') ? '' : 'px'));
        } elseif (is_bool($value)) {
            $cssValue = $value ? '1' : '0';
        } else {
            $cssValue = (string)$value;
        }
        if ($cssValue === '') continue;
        // "important": true -- a skin whose stylesheet sets this property with
        // !important (TILEZ .post-inner width since 0.2.82) declares that its
        // owner's saved value must win over that default. Skin-neutral: the
        // decision lives in the manifest, core names no skin (SS-1761, PM
        // 11798). A core that predates this flag emits the plain declaration,
        // which loses to the stylesheet's !important -- the skin's default
        // shows, which is the safe direction on an older core.
        $important = ($definition['important'] ?? false) === true ? ' !important' : '';
        $declarations = [];
        foreach ($properties as $name) $declarations[] = $name . ':' . $cssValue . $important;
        $rules[] = $selector . '{' . implode(';', $declarations) . ';}';

        // The size slider under a font control. Two things were wrong here.
        // The key was assumed to be <key>_size, which ignores the manifest's
        // sz_key_override and dropped CHAPLIN's six sliders outright. And a
        // skin whose font is a CSS variable (--chap-title-font) reads the
        // number through its sibling variable, not through a font-size rule:
        // style.css asks for calc(var(--chap-title-size, 11) * 0.1rem) and
        // nothing has ever set that variable, so every CHAPLIN font size has
        // been the fallback in the calc.
        $isFontControl = $property === 'font-family' || !empty($definition['is_font']);
        if ($isFontControl && empty($definition['no_size_slider'])) {
            $sizeKey = (string)($definition['sz_key_override'] ?? ($key . '_size'));
            if (array_key_exists($sizeKey, $options)) {
                $sizeValue = (string)$options[$sizeKey];
                if (str_starts_with($property, '--') && str_ends_with($property, '-font')) {
                    $rules[] = $selector . '{' . substr($property, 0, -5) . '-size:' . $sizeValue . ';}';
                } else {
                    $rules[] = $selector . '{font-size:' . $sizeValue . 'rem;}';
                }
            }
        }
    }
    if (!$rules) return '';
    return '<style id="snapsmack-declared-skin-style">' . str_replace('<', '\\3C ', implode('', $rules)) . '</style>';
}

/**
 * Attach locally bundled faces selected by a skin's font controls.
 *
 * Schema-v2 layouts no longer execute skin headers, so the old font-loader
 * call disappeared during that migration. The compiled selector still named
 * the chosen family, but browsers had no face to load and silently fell back.
 */
function snapsmack_attach_local_font_faces(array &$presentation): void
{
    $inventory = include __DIR__ . '/manifest-inventory.php';
    $localFonts = is_array($inventory['local_fonts'] ?? null) ? $inventory['local_fonts'] : [];
    // The Google catalogue: 99 families the owner can pick. Only three of them
    // are also self-hosted, which is why removing the Google stylesheet took
    // the other ninety-six off every public page at once.
    $googleFonts = is_array($inventory['fonts'] ?? null) ? $inventory['fonts'] : [];
    $selected = [];
    $remote = [];
    foreach (($presentation['options'] ?? []) as $value) {
        $family = trim((string)$value);
        if ($family === '') continue;
        // GOOGLE FIRST. Three families sit in both lists, and before this they
        // stayed self-hosted because the local check came first. The owner's
        // rule is the other way round: "the asset repository was only intended
        // for the handful not available from Google." So a family Google
        // carries comes from Google, and font.php serves only what Google does
        // not have.
        if (isset($googleFonts[$family])) { $remote[$family] = true; continue; }
        if (isset($localFonts[$family])) $selected[$family] = $localFonts[$family];
    }
    if (!$selected && !$remote) return;

    $css = '';
    foreach ($selected as $family => $font) {
        // Use the CMS-owned, same-origin provider. It accepts only inventory
        // families and fetches the canonical shared asset server-side.
        $baseUrl = defined('BASE_URL') ? (string)BASE_URL : '/';
        $url = rtrim($baseUrl, '/') . '/font.php?family=' . rawurlencode((string)$family);
        $safeFamily = str_replace(['\\', "'"], ['\\\\', "\\'"], $family);
        $css .= "@font-face{font-family:'{$safeFamily}';src:url('{$url}') format('{$font['format']}');"
            . "font-weight:{$font['weight']};font-style:{$font['style']};font-display:swap;}";
    }
    // THE GOOGLE FAMILIES COME FROM GOOGLE.
    //
    // 576fc6aa, "Remove public telemetry and remote font loads" on 29
    // September, deleted the fonts.googleapis.com stylesheet and both
    // preconnects from core/font-loader.php inside a TELEMETRY cleanup, with a
    // one-line message and no stated reason. Font delivery was never the
    // subject of that commit. Only three of the ninety-nine Google families
    // are also self-hosted, so the other ninety-six stopped rendering
    // anywhere: the picker still offered them, the admin still previewed them
    // from Google, and only the public page went blank. Measured on
    // acolourlesslife, which serves --chap-title-font: Poiret One and ZERO
    // @font-face declarations.
    //
    // Sean, 29 October: "i wanted them to be pulled down from google and not
    // hosted by me. google is always available, the blog should just install
    // from there. the asset repository was only intended for the handful not
    // available from Google."
    //
    // So catalogue families load from Google and font.php keeps serving the
    // handful that are genuinely only ours. The weight list is the one the
    // original emitted, copied rather than re-chosen.
    $links = '';
    if ($remote) {
        $parts = [];
        foreach (array_keys($remote) as $family) {
            $parts[] = 'family=' . urlencode($family) . ':wght@300;400;500;600;700;900';
        }
        $href = 'https://fonts.googleapis.com/css2?' . implode('&', $parts) . '&display=swap';
        $links = '<link rel="preconnect" href="https://fonts.googleapis.com">'
               . '<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>'
               . '<link rel="stylesheet" href="' . htmlspecialchars($href, ENT_QUOTES, 'UTF-8') . '">';
    }
    $existing = isset($presentation['style']) ? (string)$presentation['style'] : '';
    $block = $css === '' ? '' : '<style id="snapsmack-local-fonts">' . str_replace('<', '\3C ', $css) . '</style>';
    $presentation['style'] = SnapTrustedHtml::__snapsmackCmsOnly($existing . $links . $block);
}

/** Bind the common grid-family controls without granting skins authority. */
function snapsmack_grid_common_presentation(array $options, string $prefix): array
{
    $indicator = (string)($options[$prefix . '_carousel_indicator'] ?? '');
    $hover = (string)($options[$prefix . '_hover_overlay'] ?? '');
    $vars = [];
    $gapKey=$prefix.'_gap'; $navGapKey=$prefix.'_nav_tile_gap';
    $textKey=$prefix.($prefix==='pa'?'_text_color':'_text_primary');
    $mutedKey=$prefix.($prefix==='pa'?'_muted_color':'_text_secondary');
    $accentKey=$prefix.($prefix==='pa'?'_accent_color':'_accent');
    if (array_key_exists($gapKey,$options)) $vars['--grid-gap']=snapsmack_declared_option_int($options,$gapKey,0,100).'px';
    if (array_key_exists($navGapKey,$options)) $vars['--nav-tile-gap']=snapsmack_declared_option_int($options,$navGapKey,0,100).'px';
    if (array_key_exists($textKey,$options)) $vars['--text-primary']=snapsmack_declared_option_hex($options,$textKey);
    if (array_key_exists($mutedKey,$options)) $vars['--text-secondary']=snapsmack_declared_option_hex($options,$mutedKey);
    if (array_key_exists($accentKey,$options)) $vars['--accent-color']=snapsmack_declared_option_hex($options,$accentKey);
    if ($prefix === 'ic') {
        $vars['--ic-nav-bg-inner'] = snapsmack_skin_rgba(snapsmack_declared_option_hex($options, 'ic_nav_color'), snapsmack_declared_option_int($options, 'ic_nav_opacity_inner', 0, 100));
    }
    if ($prefix === 'au' || $prefix === 'bb') {
        // BEATBOX (bb) is AURORA's layout with its own light show, so it reads
        // the same two controls under its own prefix.
        $corners = (string)($options[$prefix . '_tile_corners'] ?? '');
        $vars['--tile-radius'] = ['square'=>'0','rounded'=>'14px','auto'=>'calc(var(--tile-bw) * 1.5)'][$corners] ?? '0';
        $vars['--' . $prefix . '-nav-line'] = snapsmack_declared_option_hex($options, $prefix . '_nav_line_color');
    }
    if ($prefix === 'pa') {
        $corners = (string)($options['pa_tile_corners'] ?? '');
        $footerOpacity = snapsmack_declared_option_int($options, 'pa_footer_bg_opacity', 0, 100);
        $vars += [
            '--pa-bg'=>['white'=>'#ffffff','soft'=>'#fafafa','warm'=>'#fff7ed','wash'=>'color-mix(in srgb,var(--accent-color) 8%,#ffffff)'][(string)($options['pa_background'] ?? '')] ?? 'transparent',
            '--tile-border-w'=>snapsmack_declared_option_int($options, 'pa_border_width', 0, 40).'px',
            // Animated Tile Ring Thickness / Opacity drive the .pa-ring overlay,
            // the same pair AURORA feeds from its own controls.
            '--tile-bw'=>snapsmack_declared_option_int($options, 'pa_border_width', 1, 10).'px',
            '--ring-op'=>number_format(snapsmack_declared_option_int($options, 'pa_border_opacity', 10, 100)/100, 2, '.', ''),
            '--tile-radius'=>['square'=>'0','rounded'=>'14px','auto'=>'calc(var(--tile-bw) * 1.5)'][$corners] ?? '0',
            '--tile-shadow'=>'0 0 '.snapsmack_declared_option_int($options, 'pa_tile_glow', 0, 40).'px '.snapsmack_skin_rgba('#ffffff', snapsmack_declared_option_int($options, 'pa_tile_glow_strength', 0, 100)),
            '--profile-text-glow'=>snapsmack_declared_option_glow($options, 'pa_glow'), '--nav-text-glow'=>snapsmack_declared_option_glow($options, 'pa_nav_glow'),
            '--posts-glow'=>snapsmack_declared_option_glow($options, 'pa_posts_glow'), '--footer-text-glow'=>snapsmack_declared_option_glow($options, 'pa_footer_glow'),
            '--footer-gap'=>snapsmack_declared_option_int($options, 'pa_footer_gap', 0, 200).'px',
            '--pa-footer-bg'=>$footerOpacity ? snapsmack_skin_rgba(snapsmack_declared_option_hex($options, 'pa_footer_bg_color'), $footerOpacity) : 'transparent',
            '--pa-navbar-bg-inner'=>snapsmack_skin_rgba(snapsmack_declared_option_hex($options, 'pa_navbar_color'), snapsmack_declared_option_int($options, 'pa_navbar_opacity_inner', 0, 100)),
        ];
    }
    if ($prefix === 'jt') {
        $vars += [
            '--jt-nav-line'=>snapsmack_declared_option_hex($options, 'jt_nav_line_color'),
            '--jt-solo-card'=>snapsmack_declared_option_hex($options, 'jt_solo_card_color'),
            '--jt-solo-text'=>snapsmack_declared_option_hex($options, 'jt_solo_text_color'),
            '--jt-solo-text-secondary'=>snapsmack_declared_option_hex($options, 'jt_solo_text_secondary_color'),
        ];
        $soloSource=(string)($options['jt_solo_backdrop_source'] ?? '');
        $soloImage = $soloSource === 'image' ? snapsmack_declared_media_url($options, 'jt_solo_backdrop_image') : '';
        $vars['--jt-solo-backdrop-image'] = $soloImage !== '' ? 'url("'.$soloImage.'")' : 'none';
        $vars['--jt-solo-backdrop-position'] = ['top'=>'center top','bottom'=>'center bottom'][(string)($options['jt_solo_backdrop_image_pos'] ?? '')] ?? 'center center';
    }
    $css = ':root{'; foreach ($vars as $name=>$value) $css .= $name.':'.$value.';'; $css .= '}';
    if ($indicator === 'none') $css .= '.ss-slider-dots{display:none}';
    if ($indicator === 'count') $css .= '.ss-slider-dots{counter-reset:slides}.ss-slider-dot{counter-increment:slides;display:none}.ss-slider-dots:after{content:counter(slides)}';
    if ($hover === 'none') $css .= '[class$="-tile"]:hover img{opacity:1;filter:none}';
    if ($hover === 'title') $css .= '[class$="-tile-overlay"]{display:block}';
    $lineMode=(string)($options[$prefix.'_nav_line_mode'] ?? '');
    if ($lineMode === 'track' || $lineMode === 'aurora' || $lineMode === 'jive-turkey') $css .= '[class$="-sticky-nav"]{border-color:var(--accent-color)}';
    if ($lineMode === 'fixed' && $prefix === 'pa') $css .= '.pa-sticky-nav{border-color:var(--pa-nav-line)}';
    if ($lineMode === 'static' && $prefix === 'au') $css .= '.au-sticky-nav{border-color:var(--au-nav-line)}';
    if ($lineMode === 'static' && $prefix === 'bb') $css .= '.bb-sticky-nav{border-color:var(--bb-nav-line)}';
    if ($lineMode === 'static' && $prefix === 'jt') $css .= '.jt-sticky-nav{border-color:var(--jt-nav-line)}';
    if ($prefix === 'ic') $css .= 'body:has(.tg-post-ig) .tg-sticky-nav{background:var(--ic-nav-bg-inner)}.tg-treatment-bg{background-color:var(--ic-treatment-color);background-image:var(--ic-treatment-image);background-position:var(--ic-treatment-position);background-size:cover}.tg-treatment-overlay{background:var(--ic-treatment-overlay)}';
    if ($prefix === 'tg') $css .= '.tg-treatment-bg{position:fixed;inset:0;background-color:var(--tg-treatment-color);background-image:var(--tg-treatment-image);background-position:var(--tg-treatment-position);background-size:cover;z-index:-3}.tg-treatment-overlay{position:fixed;inset:0;background:var(--tg-treatment-overlay);z-index:-2}';
    if ($prefix === 'pa') $css .= '#system-footer{margin-top:var(--footer-gap);background:var(--pa-footer-bg);text-shadow:var(--footer-text-glow)}body:has(.pa-post-ig) .pa-sticky-nav{background:var(--pa-navbar-bg-inner)}';
    if ($prefix === 'jt') $css .= 'body.route-photo,body.route-post{background-color:var(--jt-solo-card);color:var(--jt-solo-text);background-image:var(--jt-solo-backdrop-image);background-position:var(--jt-solo-backdrop-position);background-size:cover}.jt-post-ig-info{color:var(--jt-solo-text-secondary)}';
    $result = ['grid'=>['carousel_indicator'=>$indicator,'hover_overlay'=>$hover,'nav_line_mode'=>(string)($options[$prefix.'_nav_line_mode'] ?? ''), 'slide_count'=>0],
        'style'=>SnapTrustedHtml::__snapsmackCmsOnly('<style id="snapsmack-grid-common-presentation">'.str_replace('<','\\3C ',$css).'</style>')];
    if ($prefix === 'jt') $result['grid']['solo_backdrop_source']=(string)($options['jt_solo_backdrop_source'] ?? '');
    if (array_key_exists($prefix.'_treatment_mode', $options)) {
        $mode=(string)($options[$prefix.'_treatment_mode'] ?? ''); $image=snapsmack_declared_media_url($options,$prefix.'_treatment_image');
        $result['treatment']=['enabled'=>$mode==='color'||($mode==='image'&&$image!==''),'mode'=>$mode,'image'=>$image,'position'=>(string)($options[$prefix.'_treatment_position'] ?? '')];
        snapsmack_presentation_style($result, 'snapsmack-'.$prefix.'-treatment', [
            '--'.$prefix.'-treatment-color'=>snapsmack_declared_option_hex($options,$prefix.'_treatment_color'),
            '--'.$prefix.'-treatment-image'=>$image!==''?'url("'.$image.'")':'none',
            '--'.$prefix.'-treatment-position'=>['top'=>'center top','bottom'=>'center bottom'][(string)($options[$prefix.'_treatment_position'] ?? '')] ?? 'center center',
            '--'.$prefix.'-treatment-overlay'=>($o=snapsmack_declared_option_int($options,$prefix.'_treatment_overlay',-100,100))<0?snapsmack_skin_rgba('#000000',abs($o)):snapsmack_skin_rgba('#ffffff',$o),
        ]);
    }
    return $result;
}

function snapsmack_sliders_presentation(array $options): array
{
    return ['sliders'=>[
        'flow_axis'=>(string)($options['sl_flow_axis'] ?? ''),
        'travel'=>number_format((float)($options['sl_travel'] ?? 0), 2, '.', ''),
    ]];
}

/** Append a bounded, CMS-created custom-property block to a strict presentation. */
/**
 * The CSS variables OH SNAP pushed for this skin, re-checked at render time.
 *
 * SS-1461. core/ohsnap-api.php (skin/vars) validates and stores the owner's
 * overrides as ohsnap_vars_{skin} in snap_settings, and its comment says the
 * page injects them as a :root block. Nothing did: no file read the key, so
 * every push was saved and never shown (Muse 11974). Strict skins print
 * $presentation['style'], not core/meta.php, so this is where it has to land.
 *
 * Stored data is not trusted twice-removed: the same three rules the write
 * path applies are applied again here, so a hand-edited or stale row can only
 * ever emit a declared --variable with a value that cannot leave the block.
 *   - the skin must still declare oh_snap_ready;
 *   - the name must be a --custom-property the skin's css_variables declares;
 *   - the value must contain none of ; < > { } and no line break.
 * Anything else is dropped silently, row by row.
 *
 * @return array<string,string>
 */
function snapsmack_ohsnap_override_vars(array $settings, string $skinSlug): array
{
    $skinSlug = preg_replace('/[^a-z0-9-]/', '', strtolower($skinSlug));
    $raw = (string)($settings['ohsnap_vars_' . $skinSlug] ?? '');
    if ($skinSlug === '' || $raw === '') return [];
    $stored = json_decode($raw, true);
    if (!is_array($stored) || $stored === []) return [];

    if (!function_exists('snapsmack_load_manifest')) require_once __DIR__ . '/skin-manifest.php';
    $path = dirname(__DIR__) . '/skins/' . $skinSlug . '/manifest.json';
    if (!is_file($path)) return [];
    try {
        $manifest = snapsmack_load_manifest($path);
    } catch (Throwable $e) {
        return [];
    }
    if (empty($manifest['oh_snap_ready'])) return [];

    $declared = [];
    $collect = static function (array $node) use (&$collect, &$declared): void {
        foreach ($node as $key => $value) {
            if (is_string($key) && preg_match('/^--[a-z][a-z0-9-]*$/i', $key)) $declared[$key] = true;
            if (is_array($value)) $collect($value);
        }
    };
    $collect(is_array($manifest['css_variables'] ?? null) ? $manifest['css_variables'] : []);

    $out = [];
    foreach ($stored as $name => $value) {
        $name = (string)$name;
        if (!is_scalar($value)) continue;
        $value = trim((string)$value);
        if (!preg_match('/^--[a-z][a-z0-9-]*$/i', $name) || empty($declared[$name])) continue;
        if ($value === '' || preg_match('/[;<>{}\r\n\\\\]/', $value)) continue;
        $out[$name] = $value;
    }
    return $out;
}

function snapsmack_presentation_style(array &$presentation, string $id, array $vars, string $scopedRules = ''): void
{
    $css = ':root{';
    foreach ($vars as $name => $value) $css .= $name . ':' . $value . ';';
    $css .= '}';
    // A variable on :root reaches EVERY element that reads it. Some of these
    // are frame geometry, and the same frame class is used at two completely
    // different sizes, so a value that is right for one is ruinous for the
    // other. $scopedRules is generated CSS from the CMS for exactly that case;
    // it is not a way to style a skin, and it never contains owner content.
    $css .= $scopedRules;
    $existing = isset($presentation['style']) ? (string)$presentation['style'] : '';
    $presentation['style'] = SnapTrustedHtml::__snapsmackCmsOnly(
        $existing . '<style id="' . $id . '">' . str_replace('<', '\\3C ', $css) . '</style>'
    );
}

function snapsmack_aurora_presentation(array $options): array
{
    // AURORA's colour packs live in skins/aurora/manifest.json.
    $palettes = snapsmack_skin_palettes('aurora');
    $key = (string)($options['au_palette'] ?? '');
    $panelOpacity = snapsmack_declared_option_int($options, 'au_panel_opacity', 0, 100);
    $navOpacity = snapsmack_declared_option_int($options, 'au_navbar_opacity', 0, 100);
    $borderStyle = (string)($options['au_border_style'] ?? '');
    $radius = ['square'=>'0px','rounded'=>'8px','circle'=>'50%','auto'=>'0px'][$borderStyle] ?? '0px';
    $treatmentMode = (string)($options['au_treatment_mode'] ?? '');
    $treatmentImage = snapsmack_declared_media_url($options, 'au_treatment_image');
    $result = ['aurora'=>[
        'palette'=>json_encode($palettes[$key] ?? [], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
        'cycle'=>snapsmack_declared_option_int($options, 'au_cycle_time', 15, 240),
        'opacity'=>number_format(snapsmack_declared_option_int($options, 'au_l1_opacity', 5, 100) / 100, 2, '.', ''),
        'sky'=>(string)($options['au_sky'] ?? ''),
        'border_style'=>$borderStyle,
        'border_dir'=>(string)($options['au_wave_direction'] ?? ''),
        'border_rhythm'=>(string)($options['au_wave_rhythm'] ?? ''),
        'border_cycle'=>snapsmack_declared_option_int($options, 'au_wave_speed', 20, 600),
    ], 'treatment'=>['enabled'=>$treatmentMode === 'color' || ($treatmentMode === 'image' && $treatmentImage !== ''), 'mode'=>$treatmentMode, 'image'=>$treatmentImage, 'position'=>(string)($options['au_treatment_position'] ?? '')]];
    snapsmack_presentation_style($result, 'snapsmack-aurora-presentation', [
        '--au-sky'=>snapsmack_declared_option_hex($options, 'au_sky'),
        '--tile-bw'=>snapsmack_declared_option_int($options, 'au_border_width', 0, 40).'px',
        '--tile-radius'=>$radius,
        '--ring-op'=>number_format(snapsmack_declared_option_int($options, 'au_border_opacity', 0, 100)/100, 2, '.', ''),
        '--profile-text-glow'=>snapsmack_declared_option_glow($options, 'au_glow'),
        '--nav-text-glow'=>snapsmack_declared_option_glow($options, 'au_nav_glow'),
        '--posts-glow'=>snapsmack_declared_option_glow($options, 'au_posts_glow'),
        '--post-count-color'=>snapsmack_declared_option_hex($options, 'au_posts_color'),
        '--panel-bg'=>$panelOpacity ? snapsmack_skin_rgba(snapsmack_declared_option_hex($options, 'au_panel_color'), $panelOpacity) : 'transparent',
        '--panel-extend'=>snapsmack_declared_option_int($options, 'au_panel_extend', 0, 100).'px',
        '--au-navbar-bg'=>$navOpacity ? snapsmack_skin_rgba(snapsmack_declared_option_hex($options, 'au_navbar_color'), $navOpacity) : 'transparent',
        '--au-navbar-bg-inner'=>snapsmack_skin_rgba(snapsmack_declared_option_hex($options, 'au_navbar_color'), snapsmack_declared_option_int($options, 'au_navbar_opacity_inner', 0, 100)),
        '--au-navline-shadow'=>snapsmack_declared_option_shadow($options, 'au_navline_shadow'),
        '--nav-line-opacity'=>number_format(snapsmack_declared_option_int($options, 'au_nav_line_opacity', 0, 100)/100, 2, '.', ''),
        '--nav-line-underline-display'=>(string)($options['au_nav_underline'] ?? '') === '1' ? 'block' : 'none',
        '--au-treatment-color'=>snapsmack_declared_option_hex($options, 'au_treatment_color'),
        '--au-treatment-image'=>$treatmentImage !== '' ? 'url("'.$treatmentImage.'")' : 'none',
        '--au-treatment-position'=>['top'=>'center top','bottom'=>'center bottom'][(string)($options['au_treatment_position'] ?? '')] ?? 'center center',
        '--au-treatment-overlay'=>snapsmack_declared_option_int($options, 'au_treatment_overlay', -100, 100) < 0 ? snapsmack_skin_rgba('#000000', abs(snapsmack_declared_option_int($options, 'au_treatment_overlay', -100, 100))) : snapsmack_skin_rgba('#ffffff', snapsmack_declared_option_int($options, 'au_treatment_overlay', -100, 100)),
    ]);
    return $result;
}

/**
 * BEATBOX's share of AURORA's presentation (SS-2087). BEATBOX 0.1.24 is AURORA's
 * layout with its own photo wall, meter ring and player, so it takes only the
 * variables AURORA's layout reads that are not AURORA's effects: the panel, the
 * menu bar, the menu lines, the glows and the posts colour. AURORA's canvas,
 * border wave and treatment are not BEATBOX's, so nothing for them is emitted.
 * BEATBOX keeps its own key for the Home menu opacity (bb_header_opacity, the
 * old Header Opacity) so an owner's saved value survives.
 */
function snapsmack_beatbox_presentation(array $options): array
{
    $result = [];
    $panelOpacity = snapsmack_declared_option_int($options, 'bb_panel_opacity', 0, 100);
    $navOpacity = snapsmack_declared_option_int($options, 'bb_header_opacity', 0, 100);
    snapsmack_presentation_style($result, 'snapsmack-beatbox-presentation', [
        '--profile-text-glow'=>snapsmack_declared_option_glow($options, 'bb_glow'),
        '--nav-text-glow'=>snapsmack_declared_option_glow($options, 'bb_nav_glow'),
        '--posts-glow'=>snapsmack_declared_option_glow($options, 'bb_posts_glow'),
        '--post-count-color'=>snapsmack_declared_option_hex($options, 'bb_posts_color'),
        '--panel-bg'=>$panelOpacity ? snapsmack_skin_rgba(snapsmack_declared_option_hex($options, 'bb_panel_color'), $panelOpacity) : 'transparent',
        '--panel-extend'=>snapsmack_declared_option_int($options, 'bb_panel_extend', 0, 100).'px',
        '--bb-navbar-bg'=>$navOpacity ? snapsmack_skin_rgba(snapsmack_declared_option_hex($options, 'bb_navbar_color'), $navOpacity) : 'transparent',
        '--bb-navbar-bg-inner'=>snapsmack_skin_rgba(snapsmack_declared_option_hex($options, 'bb_navbar_color'), snapsmack_declared_option_int($options, 'bb_navbar_opacity_inner', 0, 100)),
        '--bb-navline-shadow'=>snapsmack_declared_option_shadow($options, 'bb_navline_shadow'),
        '--nav-line-opacity'=>number_format(snapsmack_declared_option_int($options, 'bb_nav_line_opacity', 0, 100)/100, 2, '.', ''),
        '--nav-line-underline-display'=>(string)($options['bb_nav_underline'] ?? '') === '1' ? 'block' : 'none',
    ]);
    return $result;
}

function snapsmack_jive_turkey_presentation(array $options): array
{
    // September skin-profile used one width for both the photo inset and the
    // animated ring. Losing the CSS half leaves a 2px photo inset under an 8px ring.
    $borderWidth = snapsmack_declared_option_int($options, 'jt_border_width', 5, 15);
    // The colourways live in skins/jive-turkey/manifest.json.
    $colourways = snapsmack_skin_palettes('jive-turkey');
    $key = strtoupper((string)($options['jt_palette'] ?? ''));
    $active = $colourways[$key] ?? ['cream'=>'transparent','colors'=>[]];
    $panelOpacity = snapsmack_declared_option_int($options, 'jt_panel_opacity', 0, 100);
    $navOpacity = snapsmack_declared_option_int($options, 'jt_navbar_opacity', 0, 100);
    $footerOpacity = snapsmack_declared_option_int($options, 'jt_footer_opacity', 0, 100);
    $treatmentMode = (string)($options['jt_treatment_mode'] ?? '');
    $treatmentImage = snapsmack_declared_media_url($options, 'jt_treatment_image');
    $result = ['jive'=>[
        'mode'=>(string)($options['jt_mode'] ?? ''), 'scrolls_axis'=>(string)($options['jt_scrolls_axis'] ?? ''),
        'scrolls_fade'=>(string)($options['jt_scrolls_colour'] ?? ''), 'colourway'=>$key,
        'colourways'=>json_encode($colourways, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
        'palette'=>json_encode($active['colors'], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), 'field'=>$active['cream'],
        'speed'=>snapsmack_declared_option_int($options, 'jt_speed', 1, 100), 'cycle'=>snapsmack_declared_option_int($options, 'jt_cycle_time', 6, 120),
        'random'=>(string)($options['jt_random_colour'] ?? '') === '1' ? '1' : '0', 'border'=>(string)($options['jt_border_on'] ?? '') === '1' ? '1' : '0',
        'border_width'=>$borderWidth, 'border_speed'=>snapsmack_declared_option_int($options, 'jt_border_speed', 0, 100),
        'border_wave'=>snapsmack_declared_option_int($options, 'jt_border_wave', 0, 100), 'border_trans'=>snapsmack_declared_option_int($options, 'jt_border_trans', 0, 100),
        'border_dir'=>(string)($options['jt_border_dir'] ?? ''),
    ], 'treatment'=>['enabled'=>$treatmentMode === 'color' || ($treatmentMode === 'image' && $treatmentImage !== ''), 'mode'=>$treatmentMode, 'image'=>$treatmentImage, 'position'=>(string)($options['jt_treatment_position'] ?? '')]];
    snapsmack_presentation_style($result, 'snapsmack-jive-presentation', [
        '--tile-bw'=>$borderWidth.'px',
        '--tile-radius'=>(int)round($borderWidth * 1.4).'px',
        '--panel-bg'=>$panelOpacity ? snapsmack_skin_rgba(snapsmack_declared_option_hex($options, 'jt_panel_color'), $panelOpacity) : 'transparent',
        '--panel-extend'=>snapsmack_declared_option_int($options, 'jt_panel_extend', 0, 100).'px',
        '--jt-navbar-bg'=>$navOpacity ? snapsmack_skin_rgba(snapsmack_declared_option_hex($options, 'jt_navbar_color'), $navOpacity) : 'transparent',
        '--jt-navbar-bg-inner'=>snapsmack_skin_rgba(snapsmack_declared_option_hex($options, 'jt_navbar_color'), snapsmack_declared_option_int($options, 'jt_navbar_opacity_inner', 0, 100)),
        '--jt-navline-shadow'=>snapsmack_declared_option_shadow($options, 'jt_navline_shadow'),
        '--nav-line-opacity'=>number_format(snapsmack_declared_option_int($options, 'jt_nav_line_opacity', 0, 100)/100, 2, '.', ''),
        '--nav-line-underline-display'=>(string)($options['jt_nav_underline'] ?? '0') === '1' ? 'block' : 'none',
        '--footer-gap'=>snapsmack_declared_option_int($options, 'jt_footer_gap', 0, 200).'px',
        '--jt-footer-bg'=>$footerOpacity ? snapsmack_skin_rgba(snapsmack_declared_option_hex($options, 'jt_footer_color'), $footerOpacity) : 'transparent',
        '--profile-text-glow'=>snapsmack_declared_option_glow($options, 'jt_glow'), '--nav-text-glow'=>snapsmack_declared_option_glow($options, 'jt_nav_glow'),
        '--posts-glow'=>snapsmack_declared_option_glow($options, 'jt_posts_glow'), '--post-count-color'=>snapsmack_declared_option_hex($options, 'jt_posts_color'),
        '--jt-solo-scrim'=>snapsmack_skin_rgba(snapsmack_declared_option_hex($options, 'jt_solo_scrim_color'), snapsmack_declared_option_int($options, 'jt_solo_scrim_opacity', 0, 100)),
        '--jt-solo-pad'=>snapsmack_declared_option_int($options, 'jt_solo_pad', 0, 200).'px',
        '--jt-treatment-color'=>snapsmack_declared_option_hex($options, 'jt_treatment_color'),
        '--jt-treatment-image'=>$treatmentImage !== '' ? 'url("'.$treatmentImage.'")' : 'none',
        '--jt-treatment-position'=>['top'=>'center top','bottom'=>'center bottom'][(string)($options['jt_treatment_position'] ?? '')] ?? 'center center',
        '--jt-treatment-overlay'=>snapsmack_declared_option_int($options, 'jt_treatment_overlay', -100, 100) < 0 ? snapsmack_skin_rgba('#000000', abs(snapsmack_declared_option_int($options, 'jt_treatment_overlay', -100, 100))) : snapsmack_skin_rgba('#ffffff', snapsmack_declared_option_int($options, 'jt_treatment_overlay', -100, 100)),
    ]);
    return $result;
}

function snapsmack_heuristic_presentation(array $options): array
{
    $result = ['heuristic'=>[
        'mode'=>(string)($options['he_system_mode'] ?? ''), 'memory'=>($options['he_memory_activity'] ?? false) ? '1' : '0',
        'infomatics'=>($options['he_infomatics'] ?? false) ? '1' : '0', 'classic_fallback'=>($options['he_classic_fallback'] ?? false) ? '1' : '0',
        'first_delay'=>snapsmack_declared_option_int($options, 'he_first_delay', 0, 120), 'hold'=>snapsmack_declared_option_int($options, 'he_hold_seconds', 1, 120),
        'rest'=>snapsmack_declared_option_int($options, 'he_rest_seconds', 1, 120), 'pulses'=>snapsmack_declared_option_int($options, 'he_pulse_count', 0, 3),
    ]];
    snapsmack_presentation_style($result, 'snapsmack-heuristic-presentation', [
        '--he-memory-red'=>snapsmack_declared_option_hex($options, 'he_memory_red'), '--he-calm'=>snapsmack_declared_option_hex($options, 'he_calm_color'),
        '--he-fault'=>snapsmack_declared_option_hex($options, 'he_fault_color'),
    ]);
    return $result;
}

function snapsmack_game_on_presentation(array $options): array
{
    $overlay = snapsmack_declared_option_int($options, 'go_treatment_overlay', -100, 100);
    $tone = $overlay < 0 ? snapsmack_skin_rgba('#000000', abs($overlay)) : ($overlay > 0 ? snapsmack_skin_rgba('#ffffff', $overlay) : 'transparent');
    $result = [];
    snapsmack_presentation_style($result, 'snapsmack-game-on-presentation', [
        '--go-puzzle-tone'=>$tone, '--tile-radius'=>snapsmack_declared_option_int($options, 'go_border_radius', 0, 100).'px',
    ]);
    return $result;
}

function snapsmack_chaplin_presentation(array $options): array
{
    $count = snapsmack_declared_option_int($options, 'chap_line_count', 0, 3);
    $widths = [snapsmack_declared_option_int($options, 'chap_line_1_width', 1, 20), snapsmack_declared_option_int($options, 'chap_line_2_width', 1, 20), snapsmack_declared_option_int($options, 'chap_line_3_width', 1, 20)];
    $gap = snapsmack_declared_option_int($options, 'chap_line_gap', 0, 40);
    $total = $count > 0 ? array_sum(array_slice($widths, 0, $count)) + $gap * max(0, $count - 1) : 0;
    $stops = []; $at = 0;
    for ($i = 0; $i < $count; $i++) {
        if ($i > 0) { $stops[] = 'transparent '.$at.'px'; $at += $gap; $stops[] = 'transparent '.$at.'px'; }
        $stops[] = '#f0f0f0 '.$at.'px'; $at += $widths[$i]; $stops[] = '#f0f0f0 '.$at.'px';
    }
    $stripe = $stops ? implode(',', $stops) : 'transparent 0';
    $ornament = (string)($options['chap_ornament_style'] ?? '');
    $base = defined('BASE_URL') ? rtrim((string)BASE_URL, '/') . '/' : '/';
    $assetBase = $base . 'skins/chaplin/assets/svg/' . (in_array($ornament, ['A','B','C','D'], true) ? $ornament : 'A');

    // NATURAL ORNAMENT SIZES, and the line insets that depend on them.
    //
    // Copied unchanged from skins/chaplin/skin-header.php as it stood at
    // b61fa6aa^, the commit that converted CHAPLIN to a strict skin and
    // deleted that file along with frame-deco.php and frame-lines.php. The
    // rule for a strict skin is that the logic moves to core and the skin
    // prints the result. The files were deleted; the logic never moved. So
    // style.css has gone on positioning ornaments with var(--chap-orn-*)
    // and insetting lines with var(--chap-line-h-inset) ever since, against
    // variables nothing emitted.
    //
    // --chap-line-h-inset and --chap-line-v-inset falling back to 0px is why
    // the frame reads as ONE CONTINUOUS RECTANGLE on every live CHAPLIN site:
    // the four rules run corner to corner, straight under the corner
    // ornaments, instead of stopping at them. Codex, measuring the live page
    // at 1920 on 28 October: "continuous rectangle, tiny corner ornaments, no
    // centre ornaments". Sean's own reference capture
    // (projects/snapsmack-ca/img/chaplin-landing.png) shows separated rules
    // with a clear gap at each corner.
    //
    // The sizes are each SVG's designed dimensions, so the art renders 1:1
    // rather than scaled into a fixed box. Do not round them to a common
    // value: style C's corner really is 64 and style D's top really is 24
    // high.
    $ornDims = [
        'A' => ['corner' => 56, 'top_w' => 120, 'top_h' => 36, 'side_w' => 36, 'side_h' => 120],
        'B' => ['corner' => 48, 'top_w' => 120, 'top_h' => 28, 'side_w' => 28, 'side_h' => 120],
        'C' => ['corner' => 64, 'top_w' => 140, 'top_h' => 40, 'side_w' => 40, 'side_h' => 140],
        'D' => ['corner' => 48, 'top_w' => 120, 'top_h' => 24, 'side_w' => 24, 'side_h' => 120],
    ];
    $dim = $ornDims[$ornament] ?? $ornDims['A'];
    // Insets = corner ornament size when corners are visible, 0 otherwise.
    // Lines must never run under a corner ornament.
    $cornersOn = (string)($options['chap_corner_ornaments'] ?? '1') === '1' && $ornament !== 'none';
    $lineInset = $cornersOn ? $dim['corner'] : 0;
    $result = ['chaplin'=>[
        'line_count'=>$count,
        'ornament_style'=>$ornament,
        'corner_asset'=>$assetBase . '-corner.svg', 'top_asset'=>$assetBase . '-top.svg', 'side_asset'=>$assetBase . '-side.svg',
        // DEFAULT ON, as skins/chaplin/frame-deco.php had it at b61fa6aa^
        // ("$settings['chap_corner_ornaments'] ?? '1'") and as the manifest
        // still declares. Rebuilt here as ?? '' it defaulted OFF, so a site
        // whose options array does not carry the key loses all four corner
        // ornaments silently and the frame becomes a bare rectangle. The
        // other three switches really do default off, and keep doing so.
        'corners'=>(string)($options['chap_corner_ornaments'] ?? '1') === '1',
        'mid_tb'=>(string)($options['chap_mid_top_bot'] ?? '') === '1',
        'mid_lr'=>(string)($options['chap_mid_left_right'] ?? '') === '1',
        'title_position'=>(string)($options['chap_title_position'] ?? ''),
        'card_style'=>(string)($options['chap_card_style'] ?? ''),
        'show_description'=>(string)($options['single_show_description'] ?? '') === '1',
    ]];
    snapsmack_presentation_style($result, 'snapsmack-chaplin-presentation', [
        '--chap-grain-opacity'=>number_format(snapsmack_declared_option_int($options, 'chap_grain_intensity', 0, 20)/100, 2, '.', ''),
        '--chap-frame-gap'=>snapsmack_declared_option_int($options, 'chap_frame_gap', 0, 80).'px', '--chap-orn-gap'=>snapsmack_declared_option_int($options, 'chap_ornament_gap', 0, 80).'px',
        '--chap-photo-pad-v'=>snapsmack_declared_option_int($options, 'chap_photo_pad_v', 0, 200).'px',
        '--chap-frame-total'=>$total.'px', '--chap-frame-stripes'=>'linear-gradient(to bottom,'.$stripe.')',
        '--chap-line-1'=>snapsmack_declared_option_int($options, 'chap_line_1_width', 1, 20).'px',
        '--chap-line-2'=>snapsmack_declared_option_int($options, 'chap_line_2_width', 1, 20).'px',
        '--chap-line-3'=>snapsmack_declared_option_int($options, 'chap_line_3_width', 1, 20).'px',
        '--chap-orn-corner-size'=>$dim['corner'].'px',
        '--chap-orn-top-w'=>$dim['top_w'].'px', '--chap-orn-top-h'=>$dim['top_h'].'px',
        '--chap-orn-side-w'=>$dim['side_w'].'px', '--chap-orn-side-h'=>$dim['side_h'].'px',
        '--chap-line-h-inset'=>$lineInset.'px', '--chap-line-v-inset'=>$lineInset.'px',
    ],
        // THE INSET BELONGS TO THE ORNAMENTED FRAME ONLY.
        //
        // .chap-img-frame is used twice at wildly different sizes: once around
        // the solo photograph, where the corner ornaments are 56px and the
        // rules must stop at them, and once around every ARCHIVE THUMBNAIL,
        // which has frame lines and NO ornaments at all. Insetting a ~200px
        // thumbnail's rules by 56px at each end leaves a stub floating in the
        // middle of each edge instead of a border. Sean, on his live archive
        // the moment 967D deployed: "what the actual fuck happened to my
        // archive."
        //
        // That was mine. The inset was correct and I put it on :root, where it
        // reached a frame it was never measured against. The archive tiles get
        // it back to zero, which is the full-length border they had before and
        // the one in his 0.7.188D reference.
        '#browse-grid .chap-img-frame,#justified-grid .chap-img-frame'
        . '{--chap-line-h-inset:0px;--chap-line-v-inset:0px;}');
    return $result;
}

/** Map manifest-owned grid frame controls to the variables consumed by skin CSS. */
function snapsmack_grid_frame_presentation(array $options, string $prefix): string
{
    $sizeKey = $prefix . '_frame_size_pct';
    if (!array_key_exists($sizeKey, $options)) return '';
    $borderKey = $prefix . '_frame_border_px';
    $colorKey = $prefix . '_frame_border_color';
    $backgroundKey = $prefix . '_frame_bg_color';
    $shadowKey = $prefix . '_frame_shadow';
    $shadowMap = ['0'=>'none','1'=>'3px 3px 8px rgba(0,0,0,.20)','2'=>'6px 6px 18px rgba(0,0,0,.40)','3'=>'12px 12px 32px rgba(0,0,0,.60)'];
    $size = snapsmack_declared_option_int($options, $sizeKey, 1, 100) . '%';
    $border = snapsmack_declared_option_int($options, $borderKey, 0, 100) . 'px';
    $color = snapsmack_declared_option_hex($options, $colorKey);
    $background = snapsmack_declared_option_hex($options, $backgroundKey);
    $shadow = $shadowMap[(string)($options[$shadowKey] ?? '')] ?? 'none';
    $css = ':root{--tile-img-size:' . $size . ';--slide-img-size:' . $size
        . ';--tile-border-w:' . $border . ';--slide-border-w:' . $border
        . ';--tile-border-c:' . $color . ';--slide-border-c:' . $color
        . ';--tile-bg:' . $background . ';--slide-bg:' . $background
        . ';--tile-shadow:' . $shadow . ';--slide-shadow:' . $shadow . ';}';
    return '<style id="snapsmack-grid-frame-presentation">' . $css . '</style>';
}

/** CMS-owned interpretation of PARADE controls and inert flag geometry. */
function snapsmack_parade_presentation(array $options): array
{
    // The flags live in skins/parade/manifest.json. Adding one is a PARADE release.
    $palettes = snapsmack_skin_palettes('parade');
    $paletteKey = (string)($options['pa_palette'] ?? '');
    $colors = $palettes[$paletteKey] ?? [];
    $panelOpacity = snapsmack_declared_option_int($options, 'pa_panel_opacity', 0, 100);
    $navOpacity = snapsmack_declared_option_int($options, 'pa_navbar_opacity', 0, 100);
    $vars = [
        '--panel-bg' => $panelOpacity > 0 ? snapsmack_skin_rgba(snapsmack_declared_option_hex($options, 'pa_panel_color'), $panelOpacity) : 'transparent',
        '--panel-extend' => snapsmack_declared_option_int($options, 'pa_panel_extend', 0, 100) . 'px',
        '--pa-navbar-bg' => $navOpacity > 0 ? snapsmack_skin_rgba(snapsmack_declared_option_hex($options, 'pa_navbar_color'), $navOpacity) : 'transparent',
        '--post-count-color' => snapsmack_declared_option_hex($options, 'pa_posts_color'),
        '--pa-nav-line' => snapsmack_declared_option_hex($options, 'pa_nav_line_color'),
        '--nav-line-opacity' => number_format(snapsmack_declared_option_int($options, 'pa_nav_line_opacity', 0, 100) / 100, 2, '.', ''),
    ];
    $css = ':root{';
    foreach ($vars as $name => $value) $css .= $name . ':' . $value . ';';
    $css .= '}';
    return [
        'style' => SnapTrustedHtml::__snapsmackCmsOnly('<style id="snapsmack-parade-presentation">' . $css . '</style>'),
        'flag' => [
            'stripes' => json_encode($colors, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            'orientation' => 'horizontal',
            'speed' => snapsmack_declared_option_int($options, 'pa_flag_speed', 1, 100),
            'amplitude' => snapsmack_declared_option_int($options, 'pa_flag_amplitude', 1, 100),
            'opacity' => snapsmack_declared_option_int($options, 'pa_flag_opacity', 0, 100),
            'border_style' => (string)($options['pa_border_style'] ?? ''),
            'border_dir' => (string)($options['pa_border_dir'] ?? ''),
            'border_rhythm' => (string)($options['pa_border_rhythm'] ?? ''),
            'border_cycle' => snapsmack_declared_option_int($options, 'pa_wave_speed', 20, 600),
            // Lightness floor (0..1) that lifts the black/brown stops in the
            // Progress, Two-Spirit, Asexual and Genderfluid flags so the ring
            // never reads as a hard black band. Not a setting, and not the
            // ring's opacity -- feeding a 10..100 percentage in here flattened
            // every flag colour to white.
            'border_minl' => '0.45',
        ],
    ];
}

/** CMS-owned, presentation-only interpretation of INSTANT CAMERA settings. */
function snapsmack_instant_camera_presentation(array $options, array $settings = []): array
{
    $ratios = ['polaroid'=>'823 / 1000','sx70'=>'1 / 1','go'=>'47 / 60','instax_mini'=>'62 / 46','instax_wide'=>'99 / 62','instax_square'=>'1 / 1'];
    $format = (string)($options['ic_format'] ?? '');
    $aspect = $ratios[$format] ?? '1 / 1';
    if ($format === 'custom' && preg_match('/^\s*(\d{1,4})\s*[:\/xX]\s*(\d{1,4})\s*$/', (string)($options['ic_custom_ratio'] ?? ''), $m) && (int)$m[1] > 0 && (int)$m[2] > 0) {
        $aspect = (int)$m[1] . ' / ' . (int)$m[2];
    }
    $shadowMap = ['0'=>'none','1'=>'3px 3px 8px rgba(0,0,0,.20)','2'=>'6px 6px 18px rgba(0,0,0,.40)','3'=>'12px 12px 32px rgba(0,0,0,.60)'];
    $panelOpacity = snapsmack_declared_option_int($options, 'ic_panel_opacity', 0, 100);
    $navOpacity = snapsmack_declared_option_int($options, 'ic_nav_opacity', 0, 100);
    $soloOpacity = snapsmack_declared_option_int($options, 'ic_solo_bg_opacity', 0, 100);
    $lineShadowSize = snapsmack_declared_option_int($options, 'ic_navline_shadow_size', 0, 3);
    $lineShadowOpacity = snapsmack_declared_option_int($options, 'ic_navline_shadow_opacity', 0, 100);
    $lineShadow = 'none';
    if ($lineShadowSize > 0 && $lineShadowOpacity > 0) {
        $hex = ltrim(snapsmack_declared_option_hex($options, 'ic_navline_shadow_color'), '#');
        [$r,$g,$b] = [hexdec(substr($hex,0,2)),hexdec(substr($hex,2,2)),hexdec(substr($hex,4,2))];
        $n = $lineShadowSize;
        $alpha = number_format($lineShadowOpacity / 100, 2, '.', '');
        $lineShadow = "0 {$n}px {$n}px -{$n}px rgba({$r},{$g},{$b},{$alpha}),"
            . "inset 0 {$n}px {$n}px -{$n}px rgba({$r},{$g},{$b},{$alpha})";
    }
    $vars = [
        '--ic-tile-aspect'=>$aspect,
        '--ic-tile-shadow'=>$shadowMap[(string)($options['ic_frame_shadow'] ?? '')] ?? 'none',
        '--ic-scrim'=>number_format(snapsmack_declared_option_int($options, 'ic_scrim', 10, 90) / 100, 2, '.', ''),
        '--tile-radius'=>'0px',
        '--profile-text-glow'=>snapsmack_declared_option_glow($options, 'ic_glow'),
        '--bio-text-glow'=>snapsmack_declared_option_glow($options, 'ic_bio_glow'),
        '--nav-text-glow'=>snapsmack_declared_option_glow($options, 'ic_nav_glow'),
        '--panel-bg'=>$panelOpacity ? snapsmack_skin_rgba(snapsmack_declared_option_hex($options, 'ic_panel_color'), $panelOpacity) : 'transparent',
        '--panel-extend'=>snapsmack_declared_option_int($options, 'ic_panel_extend', 0, 100) . 'px',
        '--ic-nav-bg'=>$navOpacity ? snapsmack_skin_rgba(snapsmack_declared_option_hex($options, 'ic_nav_color'), $navOpacity) : 'transparent',
        '--posts-color'=>snapsmack_declared_option_hex($options, 'ic_posts_color'),
        '--posts-glow'=>snapsmack_declared_option_glow($options, 'ic_posts_glow'),
        '--ic-navline-color'=>snapsmack_declared_option_hex($options, 'ic_navline_color'),
        '--ic-navline-opacity'=>(string)snapsmack_declared_option_int($options, 'ic_navline_opacity', 0, 100),
        '--ic-navline-shadow'=>$lineShadow,
        '--post-bg'=>snapsmack_skin_rgba(snapsmack_declared_option_hex($options, 'ic_solo_bg_color'), $soloOpacity),
    ];
    $css = ':root{';
    foreach ($vars as $name => $value) $css .= $name . ':' . $value . ';';
    $menuAppearance = snapsmack_menu_appearance($settings);
    $css .= '--nav-dropdown-bg:' . snapsmack_skin_rgba($menuAppearance['nav_dropdown_bg'], (int)$menuAppearance['nav_dropdown_opacity']) . ';'
        . '--nav-dropdown-text:' . $menuAppearance['nav_dropdown_text'] . ';}'
        . '.nav-has-children{position:relative}.nav-submenu{display:none;position:absolute;z-index:1000;top:100%;left:0;min-width:180px;margin:0;padding:8px 0;list-style:none;background:var(--nav-dropdown-bg)}'
        . '.nav-has-children:hover>.nav-submenu,.nav-has-children.open>.nav-submenu{display:block}.nav-submenu li{display:block}.nav-submenu a,.nav-submenu span{display:block;padding:8px 14px;white-space:nowrap;color:var(--nav-dropdown-text)}'
        . '.nav-submenu .nav-submenu{top:0;left:100%}';
    return [
        'style' => SnapTrustedHtml::__snapsmackCmsOnly('<style id="snapsmack-skin-presentation">' . str_replace('<', '\\3C ', $css) . '</style>'),
        'mayhem_initial_count' => snapsmack_skin_int($settings, 'mayhem_initial_count', 120, 40, 400),
        'mayhem_max_width' => snapsmack_skin_int($settings, 'mayhem_max_width', 300, 120, 500),
        'mayhem_overlap_max' => number_format(snapsmack_skin_int($settings, 'mayhem_overlap_max', 85, 40, 95) / 100, 2, '.', ''),
        'mayhem_drift' => ((string)($settings['mayhem_drift'] ?? '1') !== '0'),
        'mayhem_warp' => ((string)($settings['mayhem_warp'] ?? '1') !== '0'),
    ];
}

/** CMS-owned, bounded presentation data for the shared floating search dock. */
function snapsmack_gram_search_dock_presentation(array $settings): array
{
    if (($settings['search_enabled'] ?? '0') !== '1') return ['enabled' => false];
    return [
        'enabled' => true,
        'placeholder' => substr(trim((string)($settings['search_placeholder'] ?? 'Search or #tag…')), 0, 120),
        'disc_color' => snapsmack_skin_hex($settings, 'gsd_disc_color', '#ffffff'),
        'disc_opacity' => snapsmack_skin_int($settings, 'gsd_disc_opacity', 100, 0, 100),
        'glass_color' => snapsmack_skin_hex($settings, 'gsd_glass_color', '#262626'),
    ];
}
/**
 * Refuse a skin image option whose PICKED file is under the minimum the
 * manifest declares. (SS-1528 item 1)
 *
 * WHY THIS IS A FUNCTION AND NOT TEN LINES IN smack-skin.php. A manifest can
 * declare min_width / min_height on an image control -- THE GRID's treatment
 * image needs 1920x1080, and AURORA, INSTANT CAMERA, JIVE TURKEY and SUDDEN
 * IMPACT declare minimums too. That minimum used to be enforced in exactly one
 * place, the upload handler, and a value arriving as a PICKED PATH from the
 * media library never went near it. Letting an image control be filled from the
 * library therefore opened a way round a constraint the skin says it needs.
 *
 * It lives here because smack-skin.php cannot be loaded by a test -- it is an
 * admin page that wants a session and a database -- so a check left inside it
 * can only ever be READ by a test, never run. Same reason the forum's
 * moderation logger and its restore sums live in their own files.
 *
 * DELIBERATELY CONSERVATIVE: it refuses only when it can PROVE the image is too
 * small. Unknown control, no declared minimum, empty value, a file that does not
 * resolve, or an image it cannot measure all pass through untouched, because
 * "I could not check" is not "it is too small", and blocking an unverifiable
 * path would break saves for images this cannot see. The one exception is a
 * path climbing out of the install, which is refused without being measured.
 *
 * @param array  $posted      The posted skin_opt map (key => value).
 * @param array  $option_meta The manifest's options map for this skin.
 * @param string $root        Install root that paths resolve against.
 * @return array{keep: array, rejects: array}
 */
function snapsmack_reject_undersized_skin_images(array $posted, array $option_meta, string $root,
                                                 array $current = []): array
{
    $keep    = $posted;
    $rejects = [];

    foreach ($posted as $key => $value) {
        $meta = $option_meta[$key] ?? null;
        if (!is_array($meta) || ($meta['type'] ?? '') !== 'image') { continue; }

        // ONLY A VALUE THE OWNER JUST CHANGED IS JUDGED. Muse raised this on
        // review and she was right: the hidden input re-posts the CURRENT image
        // path on EVERY settings save, so without this, an image already
        // stored that no longer meets a minimum would be measured, refused and
        // DROPPED the next time its owner saved any unrelated setting -- their
        // logo quietly wiped, and an "Image not saved" telling-off they did
        // nothing to earn.
        //
        // That is worse than the hole this function was written to close. A
        // minimum is a rule about what you may CHOOSE, not a licence to delete
        // what is already there, and an owner whose stored image predates the
        // minimum keeps it until they pick a different one.
        if (array_key_exists($key, $current)
            && (string) $current[$key] === (is_string($value) ? $value : '')) {
            continue;
        }

        $value = is_string($value) ? trim($value) : '';
        if ($value === '') { continue; }

        $label = $meta['label'] ?? $key;
        $rel   = ltrim(str_replace('\\', '/', $value), '/');

        // THE TRAVERSAL CHECK COMES FIRST, AND APPLIES TO EVERY IMAGE CONTROL.
        // It used to sit after the minimum gate below, which meant a control
        // that declared no minimum skipped it entirely and would have accepted
        // '../../something' without a word. A mutation surfaced that: deleting
        // the minimum gate changed behaviour only for traversal paths, which is
        // the shape of a check standing in the wrong place. A path climbing out
        // of the install is never a valid image setting, minimum or no minimum.
        if (strpos($rel, '../') !== false) {
            $rejects[] = $label . ' was not a path inside this site';
            unset($keep[$key]);
            continue;
        }

        $min_w = (int) ($meta['min_width'] ?? 0);
        $min_h = (int) ($meta['min_height'] ?? 0);
        if ($min_w <= 0 && $min_h <= 0) { continue; }

        $abs = rtrim($root, "/\\") . '/' . $rel;
        if (!is_file($abs)) { continue; }
        $dim = @getimagesize($abs);
        if (!$dim || !isset($dim[0], $dim[1])) { continue; }

        if ((int) $dim[0] < $min_w || (int) $dim[1] < $min_h) {
            $rejects[] = $label . ' needs at least ' . $min_w . '×' . $min_h . 'px'
                . ' (that one is ' . (int) $dim[0] . '×' . (int) $dim[1] . 'px)';
            unset($keep[$key]);
        }
    }

    return ['keep' => $keep, 'rejects' => $rejects];
}

// ===== SNAPSMACK EOF =====
