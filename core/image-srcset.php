<?php
/**
 * SNAPSMACK - GRID IMAGE SRCSET (SS-1386)
 *
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 * Missing or different = truncated/corrupted. Restore before saving.
 *
 * Archive and landing grids serve the ~600px m_ derivative to normal tiles and
 * the 900px a_ derivative where tiles really paint large, by handing the
 * browser both and letting it choose. SS-1373 measured 1,536,000 bytes of
 * thumbnails against a 160,000 budget on 50 SHADES; this is the half of the
 * answer that is not "make a smaller file".
 *
 * WHY THE SKINS ARE NOT TOUCHED. Every skin already calls
 * snap_render_component('image', ['url' => ..., 'alt' => ...]). Adding a
 * srcset argument would mean editing around thirty layouts, bumping thirty
 * manifests, repackaging and reinstalling thirty skins per site -- and
 * OPAUDIT 025 is the record of what that delivers in practice, which is
 * almost nothing. So the preparation is READ by the component rather than
 * passed to it, exactly as snap_community_block() is. A CMS deploy is the
 * whole delivery.
 *
 * The map is keyed by the URL the skin will pass, which is the a_ path. A
 * photograph with no m_ derivative is simply absent from it, and the component
 * emits a plain src: the documented fallback, never a 404 and never a blank
 * tile. Most photographs on Sean's fleet are in that state until the desktop
 * backfill runs.
 */

// The sizes attribute. Declared here as well as in core/constants.php because
// constants.php is a protected path that an update does not overwrite, so a
// constant defined only there never reaches a site that updates.
//
// 'auto, 100vw' IS MEASURED, and it replaced a guess of mine. I had
// '(max-width: 700px) 100vw, (max-width: 1200px) 50vw, 33vw', which described
// a common grid and described none of these skins accurately: Codex's browser
// gate rendered all 30 at 1920, 1440 and 1024 and found 396 visible tiles
// where the hinted slot was more than 20% off the measured tile, and 12 cases
// in RATIONAL GEO and SCROLL where the browser chose an UNDERSIZED m_ and
// would have blurred it. The same gate with 'auto, 100vw' failed nothing, in
// 30 skins across 90 viewport cases, and cut the fixture's transfer total
// from 17,328,000 to 15,312,000 bytes.
//
// WHY ONE VALUE BEATS THIRTY. The obvious answer was a string per skin, and
// the evidence says no: tile widths vary WITHIN a single skin -- a masonry row
// and a thumbs grid on the same site are different slots -- so any fixed
// string is wrong somewhere. 'auto' asks the browser for the width it is
// actually laying the image out at, which is the only number that is right
// everywhere.
//
// IT DEPENDS ON loading="lazy", which these tags carry; sizes=auto is defined
// only for lazily-loaded images. A browser that does not support it falls to
// 100vw, picks the largest candidate, and behaves exactly as it does today --
// no saving, no regression.
// ── 24 NOVEMBER 2026: THE 'auto' KEYWORD CAME BACK OUT. ──────────────────
//
// Everything above remains true about bytes and it is why the srcset itself
// stays. What it did not know is what 'auto' costs in LAYOUT.
//
// Chromium applies SIZE CONTAINMENT -- contain:size, with a default
// contain-intrinsic-size of 300px by 150px -- to any <img loading="lazy">
// carrying sizes="auto". contain:size means the element is sized AS IF IT HAD
// NO CONTENTS, so the decoded photograph is ignored and that 300x150
// placeholder becomes the box. Any grid that takes its row height from the
// image then locks at 2:1 and never recovers.
//
// MEASURED ON THE LIVE foundtextures.ca ARCHIVE, 1920, TRUE GRIT: every tile
// 300x150 while the images were 300x225 and 300x200, all 48 loaded. On each
// img, contain:size and contain-intrinsic-size:300px 150px, set by NO CSS
// RULE -- the browser, not us.
//
// AND IT CANNOT BE FIXED ANYWHERE ELSE. Each of these was driven on that live
// page and changed nothing: width and height attributes on the img;
// img{height:auto}; height:auto !important on the image, every wrapper and
// the grid item; contain:none !important; and a CSS aspect-ratio per image
// built from the dimensions this file already knows. A stylesheet cannot
// override the browser's containment, so no skin could ever have fixed this.
// Removing sizes="auto" fixed it immediately: 300x150 became 371x278 and
// 371x248, the real 4:3 and 3:2.
//
// WHY PLAIN 100vw AND NOT A CLEVERER STRING. A srcset here has exactly two
// candidates, m_ and a_. A sizes value that resolves BELOW the real tile
// makes the browser take m_ for a slot it cannot fill and upscale it, and the
// note above says what this product thinks of a blurry photograph. With two
// candidates there is no string that is small enough to save bytes on a
// narrow-tile skin without being too small on a wide-tile one -- which is
// exactly why 'auto' was chosen, and 'auto' is what breaks the page. So the
// safe value is the one that always takes the larger candidate.
//
// THE COST IS REAL AND IS NOT HIDDEN: this gives back the transfer saving on
// grids that were getting it, returning those pages to their pre-SS-1386
// bytes. Correct geometry beats a 12% transfer saving on a live photoblog.
// Winning it back needs a mechanism that does not depend on 'auto' -- a
// per-skin tile hint, or tile ratios fixed in the grid so the image never
// sizes the row. Neither is a live-break change.
if (!defined('SNAPSMACK_GRID_IMAGE_SIZES')) {
    define('SNAPSMACK_GRID_IMAGE_SIZES', '100vw');
}

if (!function_exists('snap_image_srcset_prepare')) {

/** url => srcset string, for the current request only. */
$GLOBALS['_snap_image_srcset'] = [];

/**
 * Record the candidates for one request's worth of photographs.
 *
 * @param array $map url => srcset string. Replaces anything already held, so
 *                   a second page in one process cannot inherit the first's.
 */
function snap_image_srcset_prepare(array $map): void {
    $GLOBALS['_snap_image_srcset'] = $map;
}

/**
 * The srcset for a URL, or '' when there is none.
 *
 * '' is the normal answer, not an error: it means this photograph has no m_
 * derivative yet, or the page is not a grid.
 */
function snap_image_srcset(string $url): string {
    $map = $GLOBALS['_snap_image_srcset'] ?? [];
    return is_array($map) ? (string)($map[$url] ?? '') : '';
}

/**
 * Build the map from a prepared response's photograph lists.
 *
 * Takes the lists rather than the response so it does not have to know which
 * keys a controller used; snap_tile_like_lists() does the same job for hearts
 * and the two were written to be read together.
 *
 * An item contributes a candidate only when it has BOTH paths. The a_ path is
 * the key because that is what the skin passes as the component's url; if a
 * skin ever passes the full img_file instead, that photograph is absent from
 * the map and serves one file, which is today's behaviour.
 */
function snap_image_srcset_map(array $lists): array {
    require_once __DIR__ . '/thumb-generator.php';   // snap_medium_thumb_box()
    $map = [];
    foreach ($lists as $list) {
        foreach ((array)$list as $item) {
            if (!is_array($item)) continue;
            $aspect = trim((string)($item['img_thumb_aspect'] ?? ''));
            $medium = trim((string)($item['img_thumb_medium'] ?? ''));
            if ($aspect === '' || $medium === '') continue;

            // THE w DESCRIPTOR IS THE CANDIDATE'S INTRINSIC PIXEL WIDTH, NOT
            // THE SIZE LIMIT IT WAS GENERATED UNDER. The first version of
            // this advertised every m_ as 600w and every a_ as 900w, which is
            // only true for landscape: the constants are LONG-EDGE limits, so
            // a 2:3 portrait m_ is about 400px wide and its a_ about 600px.
            // Telling the browser a 400px file is 600px wide invites it to
            // pick that file for a 600px slot and upscale it, which is a
            // BLURRY PHOTOGRAPH -- the one defect this product cannot ship.
            // Codex found it in the rendered gate before anyone saw it.
            //
            // Derived from the source dimensions the row already carries,
            // through the same box function the generator uses, so the number
            // advertised is the number written. No file is opened.
            $srcW = (int)($item['img_width'] ?? 0);
            $srcH = (int)($item['img_height'] ?? 0);
            if ($srcW < 1 || $srcH < 1) {
                // WITHOUT DIMENSIONS THERE IS NO HONEST DESCRIPTOR, so this
                // offers none and the grid serves a_ alone. Guessing here is
                // what the bug was.
                //
                // HONEST ABOUT THIS GUARD: it is defensive, not load-bearing,
                // and NO TEST CAN TELL IT APART from the equal-width check
                // below. A zero dimension makes snap_medium_thumb_box() floor
                // both candidates to the same width, which that check already
                // refuses. I am keeping it because it says what it means at
                // the point the reader needs to know it, not because a
                // mutation proves it -- removing it changes no outcome, and I
                // found that out by trying.
                continue;
            }
            [$mw] = snap_medium_thumb_box($srcW, $srcH, SNAPSMACK_THUMB_MEDIUM_LONG);
            [$aw] = snap_medium_thumb_box($srcW, $srcH, SNAPSMACK_THUMB_ASPECT_LONG);
            if ($mw < 1 || $aw < 1 || $mw === $aw) {
                // Equal widths describe one file twice: a photograph smaller
                // than both limits is copied at native size, so m_ and a_ are
                // the same image and a srcset would be noise.
                continue;
            }
            $map[$aspect] = $medium . ' ' . $mw . 'w, ' . $aspect . ' ' . $aw . 'w';
        }
    }
    return $map;
}

/**
 * Prepare a responsive post picture only for a readable, same-aspect derivative.
 * The original is kept as the largest candidate and as the markup fallback.
 */
function snap_post_display_sources(array $item, string $sizes, ?string $root = null): array {
    $original = (string)($item['img_file'] ?? '');
    $aspect = (string)($item['img_thumb_aspect'] ?? '');
    $width = (int)($item['img_width'] ?? 0);
    $height = (int)($item['img_height'] ?? 0);
    if ($width < 1 || $height < 1 || $aspect === $original
        || !preg_match('~^/?img_uploads/(?:[a-zA-Z0-9_-]+/)*a_[a-zA-Z0-9_.-]+$~D', $aspect)
        || !preg_match('~^/?img_uploads/(?:[a-zA-Z0-9_-]+/)*[a-zA-Z0-9_.-]+$~D', $original)) {
        return [];
    }
    $root = $root ?? dirname(__DIR__);
    $uploadRoot = realpath($root . '/img_uploads');
    $path = realpath($root . '/' . ltrim($aspect, '/'));
    if ($uploadRoot === false || $path === false || !str_starts_with($path, $uploadRoot . DIRECTORY_SEPARATOR)) {
        return [];
    }
    $size = @getimagesize($path);
    if ($size === false || $size[0] >= $width
        || abs($size[0] * $height - $size[1] * $width) > max($width, $height)) {
        return [];
    }
    $base = defined('BASE_URL') ? rtrim((string)BASE_URL, '/') . '/' : '/';
    return [
        'srcset' => $base . ltrim($aspect, '/') . ' ' . $size[0] . 'w, '
            . $base . ltrim($original, '/') . ' ' . $width . 'w',
        'sizes' => $sizes,
    ];
}

function snap_grid_modal_display_sources(array $item, array $manifest, ?string $root = null): array {
    // The common square pane follows the modal height. A skin can declare
    // a different width when its stylesheet stacks or insets that pane.
    $sizes = $manifest['features']['modal_photo_sizes'] ?? '';
    if (!is_string($sizes) || trim($sizes) === '') {
        $sizes = '(max-width: 768px) 100vw, min(92vh, 900px)';
    }
    return snap_post_display_sources($item, $sizes, $root);
}

}
// ===== SNAPSMACK EOF =====
