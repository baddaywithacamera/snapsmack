<?php
/**
 * SNAPSMACK - Skin pages (SS-1788)
 *
 * A skin may serve a standalone page at an address of its own, declared in its
 * manifest:
 *
 *     "pages":     { "tp-admin": "turdpress" },
 *     "templates": { "turdpress": "turdpress.php", ... }
 *
 * or, when the page needs core scripts of its own:
 *
 *     "pages": { "tp-admin": { "template": "turdpress",
 *                              "require_scripts": ["smack-next-item"] } }
 *
 * A page loads ONLY the scripts it names here, never the skin's own
 * require_scripts, so a standalone page does not drag the whole skin's
 * engines onto itself. Handles resolve through the same registry as every
 * other skin script (core/asset-registry.php): an unknown name loads nothing.
 *
 * WHY THIS EXISTS. Sean's ruling, 4 Dec 2026: a skin's features ship in the
 * skin, not core -- "any time the cms grows the risk of it failing on a crappy
 * shared host increases." A skin cannot ship JavaScript or a directly reachable
 * PHP file (core/skin-security-policy.php, core/htaccess-template), so the one
 * thing it cannot do alone is answer at an address. This is that one thing,
 * generic: nothing here names a skin or a page.
 *
 * THE RULES, all of which must hold:
 *   - only the ACTIVE skin's pages are served; with any other skin the address
 *     falls through to the normal router (a plain 404)
 *   - the slug is [a-z0-9-]{1,32} and the request is exactly /<slug> or /<slug>/
 *   - the slug is not a core route or reserved login address
 *     (snapsmack_login_reserved()), except the names in
 *     SNAPSMACK_SKIN_PAGE_RESERVED_EXCEPT, which are reserved only so no owner
 *     picks them as a login address
 *   - the slug does not start with a probe-guard prefix (read from
 *     core/htaccess-template, not a hand-copied list) or with smack- / snap-
 *   - the template key is one of the skin's own declared templates
 *
 * The page is rendered by snapsmack_render_strict_skin_template() with the
 * normal $view; the template owns the whole document. The response carries
 * kind "skin_page" and response.skin_page = {slug, asset_base, lines}, where
 * asset_base is the skin's own folder URL (for its CSS and images) and lines
 * holds, for every textarea option the skin declares, its trimmed non-empty
 * lines.
 *
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 */

/** Reserved login names a skin page may still use. See the rules above. */
const SNAPSMACK_SKIN_PAGE_RESERVED_EXCEPT = ['tp-admin'];

/** The probe-guard prefixes, read from the live rule in core/htaccess-template. */
function snapsmack_skin_page_probe_prefixes(?string $root = null): array
{
    static $cache = [];
    $root = $root ?? dirname(__DIR__);
    if (isset($cache[$root])) return $cache[$root];
    $tpl = (string)@file_get_contents($root . '/core/htaccess-template');
    $prefixes = [];
    if (preg_match('/^RewriteRule \^\(([^)]*)\)\(\.\*\)\$ probe-ban\.php/m', $tpl, $m)) {
        foreach (explode('|', $m[1]) as $alt) {
            $prefixes[] = strtolower(str_replace('\\', '', $alt));
        }
    }
    return $cache[$root] = $prefixes;
}

/**
 * The template file a request for $slug should render, or null when the active
 * skin does not serve that page or the slug is not allowed to be a skin page.
 */
function snapsmack_skin_page_template(array $manifest, string $slug, ?string $root = null): ?string
{
    if (!preg_match('/^[a-z0-9](?:[a-z0-9-]{0,30}[a-z0-9])?$/', $slug)) return null;
    $pages = is_array($manifest['pages'] ?? null) ? $manifest['pages'] : [];
    $key = snapsmack_skin_page_entry($pages[$slug] ?? null)['template'];
    if ($key === '') return null;
    $templates = is_array($manifest['templates'] ?? null) ? $manifest['templates'] : [];
    $file = $templates[$key] ?? null;
    if (!is_string($file) || !preg_match('/^[a-zA-Z0-9._-]+\.php$/', $file)) return null;

    if (!function_exists('snapsmack_login_reserved')) require_once __DIR__ . '/login-address.php';
    if (in_array($slug, snapsmack_login_reserved(), true)
        && !in_array($slug, SNAPSMACK_SKIN_PAGE_RESERVED_EXCEPT, true)) {
        return null;
    }
    if (str_starts_with($slug, 'smack-') || str_starts_with($slug, 'snap-')) return null;
    foreach (snapsmack_skin_page_probe_prefixes($root) as $prefix) {
        if ($prefix !== '' && str_starts_with($slug, $prefix)) return null;
    }
    return $file;
}

/** One "pages" entry, either form, as {template, require_scripts}. */
function snapsmack_skin_page_entry($entry): array
{
    if (is_string($entry)) return ['template' => $entry, 'require_scripts' => []];
    if (!is_array($entry)) return ['template' => '', 'require_scripts' => []];
    $scripts = [];
    foreach ((array)($entry['require_scripts'] ?? []) as $handle) {
        if (is_string($handle) && $handle !== '') $scripts[] = $handle;
    }
    return [
        'template' => is_string($entry['template'] ?? null) ? $entry['template'] : '',
        'require_scripts' => array_values(array_unique($scripts)),
    ];
}

/** The script and style URLs a skin page asked for, resolved by the registry. */
function snapsmack_skin_page_assets(array $manifest, string $slug): array
{
    $pages = is_array($manifest['pages'] ?? null) ? $manifest['pages'] : [];
    $handles = snapsmack_skin_page_entry($pages[$slug] ?? null)['require_scripts'];
    if ($handles === []) return ['scripts' => [], 'styles' => []];
    if (!function_exists('snapsmack_skin_declared_assets')) require_once __DIR__ . '/asset-registry.php';
    return snapsmack_skin_declared_assets(['require_scripts' => $handles]);
}

/** For every textarea option the skin declares: its trimmed, non-empty lines. */
function snapsmack_skin_page_lines(array $manifest, array $settings): array
{
    $lines = [];
    foreach ((array)($manifest['options'] ?? []) as $key => $definition) {
        if (!is_string($key) || !is_array($definition)) continue;
        if (strtolower((string)($definition['type'] ?? '')) !== 'textarea') continue;
        $out = [];
        foreach (preg_split('/\R/u', (string)($settings[$key] ?? '')) ?: [] as $line) {
            $line = trim($line);
            if ($line !== '') $out[] = $line;
        }
        $lines[$key] = $out;
    }
    return $lines;
}
// ===== SNAPSMACK EOF =====
