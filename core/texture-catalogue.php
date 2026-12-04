<?php
declare(strict_types=1);

/**
 * SNAPSMACK - the public texture catalogue switch.
 *
 * Sean, 2026-12-04, on foundtextures.ca: "IT WORKS FOR ANYONE WITH SNAP
 * SLAPPER. THE TEXTURES ARE SHARED FOR EVERYONE. I DON'T CARE WHO USES THEM OR
 * HOW OFTEN. IT'S A GIFT TO MY TRIBE."
 *
 * SNAP SLAPPER's texture browser lists a site's photographs through
 * api.php?route=gyss/photos, which needs an API key. The image files themselves
 * were always public; only the LIST was keyed, so no one but the site's owner
 * could browse it.
 *
 * WHY A SWITCH AND NOT AN OPEN ROUTE. gyss/photos is the same code on every
 * SnapSmack site. Opening it outright would publish every site's catalogue as
 * an API, which nobody asked for. A site that wants to give its photographs
 * away turns this on; every other site keeps the key exactly as before.
 *
 * WHAT IT OPENS. A GET of gyss/photos with NO Authorization header, on a site
 * with the switch on. Nothing else: no other route, no write, and a request
 * that does carry a key is still checked as a key (a bad key is still refused).
 * The listing is published photographs only, the same query a keyed read runs.
 * No rate limit or cap, by Sean's ruling ("how often").
 */

/**
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 * Missing or different = truncated/corrupted. Restore before saving.
 */

/** The snap_settings key. '1' = on; anything else, or absent, = off. */
const SNAP_TEXTURE_CATALOGUE_PUBLIC_KEY = 'texture_catalogue_public';

/** Is this site's photo catalogue open to keyless reads? Off unless exactly '1'. */
function snap_texture_catalogue_is_public(array $settings): bool {
    return (string)($settings[SNAP_TEXTURE_CATALOGUE_PUBLIC_KEY] ?? '0') === '1';
}

/** Clamp a posted value to '1' or '0'. */
function snap_texture_catalogue_sanitise($posted): string {
    return (is_scalar($posted) && (string)$posted === '1') ? '1' : '0';
}

/**
 * May this GYSS request skip the key check?
 *
 * Only a GET of the photos resource, carrying no key at all, on a site that
 * has switched the catalogue public. A request that sends any key, good or
 * bad, goes through the normal check.
 */
function snap_gyss_keyless_catalogue_read(string $method, string $resource, string $raw_key, array $settings): bool {
    return $method === 'GET'
        && $resource === 'photos'
        && $raw_key === ''
        && snap_texture_catalogue_is_public($settings);
}

// ===== SNAPSMACK EOF =====
