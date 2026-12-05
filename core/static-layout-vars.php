<?php
/**
 * SNAPSMACK - Static Page Appearance variables (SS-1121)
 *
 * Settings → Static Page Appearance saves static_content_width and
 * static_content_gutter. Until SS-1121 the only code that turned them into
 * CSS was core/meta.php, which strict skins never include, so on every strict
 * skin the values saved, reloaded in admin, and never reached the page
 * (Codex 13011/13013: CHAPLIN plus eight signed skins).
 *
 * MOVED here from core/meta.php:507-518 with its rules unchanged:
 *   - width is emitted only when it is non-empty, as whole pixels;
 *   - gutter is emitted whenever it is set at all, as whole pixels.
 * core/meta.php prints these exactly as before; the strict presentation style
 * (core/skin-presentation.php) prints the same values.
 *
 * @return array<string,string> CSS custom property => value, possibly empty
 */
function snapsmack_static_layout_vars(array $settings): array
{
    $vars = [];
    if (!empty($settings['static_content_width'])) {
        $vars['--static-content-width'] = (int)$settings['static_content_width'] . 'px';
    }
    if (isset($settings['static_content_gutter'])) {
        $vars['--static-content-gutter'] = (int)$settings['static_content_gutter'] . 'px';
    }
    return $vars;
}
// ===== SNAPSMACK EOF =====
