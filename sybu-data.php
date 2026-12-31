<?php
/**
 * SNAPSMACK - SYBU Data Endpoint
 *
 * JSON endpoint consumed by Smack Your Batch Up at connect time.
 * Returns categories (with descriptions), albums (with descriptions),
 * and a combined tag list for Gemini prompt enrichment.
 *
 * Authentication: standard session cookie (same as all admin pages).
 * Method: GET
 * Response: application/json
 */

/**
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 * Missing or different = truncated/corrupted. Restore before saving.
 */


// SYBU holds a least-privilege 'sybu' scoped key and only operates on photoblog
// (SMACKONEOUT) sites. Declared before api-auth: the typed-Bearer branch accepts
// the key; the mode gate refuses non-photoblog TOOL access (browser sessions are
// exempt). Field-level write scope (chunk 3) is PENDING Sean's confirm. Legacy
// X-Snap-Key + admin session still work (additive).
$GLOBALS['SNAP_API_KEY_TYPES']    = ['sybu', 'smackpress'];
// Read-only metadata (cats/albums/tags/titles) — valid on photo modes alike.
// Allow gram (carousel) as well as photoblog so SMACK YOUR BATCH UP can connect to The
// Grid sites, not just solo photoblogs.
$GLOBALS['SNAP_API_REQUIRE_MODE'] = ['photoblog', 'carousel', 'smacktalk'];
require_once 'core/api-auth.php';

header('Content-Type: application/json; charset=utf-8');

// ── Categories ────────────────────────────────────────────────────────────────

$cats_raw = $pdo->query(
    "SELECT id, cat_name, cat_description
     FROM snap_categories
     ORDER BY cat_name ASC"
)->fetchAll();

$categories = [];
foreach ($cats_raw as $row) {
    $categories[] = [
        'id'          => (int) $row['id'],
        'name'        => $row['cat_name'],
        'description' => $row['cat_description'] ?? '',
    ];
}

// ── Albums ────────────────────────────────────────────────────────────────────

$albums_raw = $pdo->query(
    "SELECT id, album_name, album_description
     FROM snap_albums
     ORDER BY album_name ASC"
)->fetchAll();

$albums = [];
foreach ($albums_raw as $row) {
    $albums[] = [
        'id'          => (int) $row['id'],
        'name'        => $row['album_name'],
        'description' => $row['album_description'] ?? '',
    ];
}

// ── Tags ──────────────────────────────────────────────────────────────────────
// Union of top 50 by popularity and top 50 by recency, deduplicated.
// The slug is the normalised hashtag form (already lowercase, no spaces).

$tags_raw = $pdo->query(
    "(SELECT tag, use_count, created_at FROM snap_tags ORDER BY use_count DESC LIMIT 50)
     UNION
     (SELECT tag, use_count, created_at FROM snap_tags ORDER BY created_at DESC LIMIT 50)"
)->fetchAll();

// Deduplicate (UNION already does this for identical rows, but just in case)
$seen = [];
$tags = [];
foreach ($tags_raw as $row) {
    $key = strtolower($row['tag']);
    if (!isset($seen[$key])) {
        $seen[$key] = true;
        // Normalise: ensure leading # and lowercase
        $tag = $row['tag'];
        if ($tag[0] !== '#') $tag = '#' . $tag;
        $tags[] = strtolower($tag);
    }
}
sort($tags);

// ── Titles ────────────────────────────────────────────────────────────────────
// All existing post titles — used by SYBU to prevent Gemini generating duplicates.

$titles_raw = $pdo->query(
    "SELECT img_title FROM snap_images ORDER BY id ASC"
)->fetchAll(PDO::FETCH_COLUMN);

$titles = array_values(array_filter(array_map('trim', $titles_raw)));

// ── Site mode ───────────────────────────────────────────────────────────────
// Surface the site's posting mode so SYBU can warn BEFORE a wrong-mode post
// (e.g. grams to a photoblog — the mismatch that silently 409s a whole batch,
// and once flipped a 1,076-post GramOfSmack blog into a photoblog). The mode
// follows the active skin: photoblog = SMACKONEOUT/solo, carousel = GRAMOFSMACK.
$authoring_settings = $pdo->query(
    "SELECT setting_key, setting_val FROM snap_settings WHERE setting_key IN ('site_mode', 'greymatter_mode')"
)->fetchAll(PDO::FETCH_KEY_PAIR);
$site_mode = (string)($authoring_settings['site_mode'] ?? '') ?: 'photoblog';
require_once __DIR__ . '/core/shortcode-vocabulary.php';

// Publishing invariants belong to the destination site, not to a desktop
// tool's remembered preferences.  Clients read these on connect and fail
// closed before uploading when the site requires a Drive-backed download.
$publishing_rows = $pdo->query(
    "SELECT setting_key, setting_val FROM snap_settings
     WHERE setting_key IN ('download_link_required', 'download_default_mode')"
)->fetchAll(PDO::FETCH_KEY_PAIR);
$publishing_policy = [
    'download_link_required' => (($publishing_rows['download_link_required'] ?? '0') === '1'),
    'download_default_mode'  => (string)($publishing_rows['download_default_mode'] ?? 'per_post'),
];

// SS-1974: the size this site stores photographs at, straight from the owner's
// settings and by the same rule the upload pages use. A desktop tool had no way
// to ask, so it relied on its own copy, and for months that copy was wrong.
require_once 'core/image-limits.php';
$image_rows = $pdo->query(
    "SELECT setting_key, setting_val FROM snap_settings
     WHERE setting_key IN ('image_max_resolution', 'max_width_landscape', 'max_height_portrait',
                           'image_resize_enabled', 'image_recompress_enabled', 'jpeg_quality')"
)->fetchAll(PDO::FETCH_KEY_PAIR);
[$image_max_width, $image_max_height] = snapsmack_upload_size_limits($image_rows);
$publishing_policy['image'] = [
    'resize'       => (($image_rows['image_resize_enabled'] ?? '1') !== '0'),
    'max_width'    => $image_max_width,
    'max_height'   => $image_max_height,
    'max_pixels'   => SNAPSMACK_MAX_DECODE_PIXELS,
    'recompress'   => (($image_rows['image_recompress_enabled'] ?? '1') !== '0'),
    'jpeg_quality' => (int)($image_rows['jpeg_quality'] ?? 85),
];

// ── The active skin, and the values it actually declares ────────────────────
//
// WHY, and WHY THIS SHAPE. COLD SNAP's BIGGIE preview had no way to learn what
// a site looks like, so it fell back to white and a serif that no site uses:
// "site colours unavailable". The ask (PM, 2026-11-21) was for site_bg,
// site_fg, active_skin and a body font.
//
// THREE OF THOSE FOUR DO NOT EXIST. There is no site_bg or site_fg key
// anywhere in core/, and no global body-font key. Colours and fonts are
// PER-SKIN DECLARED OPTIONS, named by each skin and stored scoped
// ("galleria__htbs_wall_color"). Counted from the manifests: ALFRED and TILEZ
// declare accent_color and nothing else; STANLEY declares six link and banner
// colours; WRITING WITH IMPACT declares ink_color plus header and body font
// families. ALFRED -- the skin this was asked for -- declares no background,
// no foreground and no body font at all; its caption colour and body face are
// hard-coded in its stylesheet, which is what SS-1495 is for.
//
// So inventing site_bg and site_fg would hand a client values no site holds:
// wrong on purpose rather than obviously missing, which is worse than the
// white fallback it replaces. The PM approved this shape instead.
//
// ABSENCE IS INFORMATION. A skin that declares no background simply has no
// such key here. A client can then fall back deliberately and SAY it is
// falling back, instead of drawing a guess. DO NOT add a default here to be
// helpful: a default invented in this file becomes a lie about the site on
// every preview that reads it. If a skin should expose a colour or a font,
// declare it in that skin's manifest and it appears here on its own.
//
// Nothing is computed locally: snapsmack_apply_skin_settings() resolves the
// scoped keys and snapsmack_declared_skin_options() is the same resolver the
// public CSS uses, so a value here is the value the site renders with, already
// type-checked (colours to #rrggbb, ranges clamped to the manifest's own min
// and max, selects validated against the declared list).
require_once 'core/skin-settings.php';
require_once 'core/skin-presentation.php';

$skin_settings = $pdo->query(
    "SELECT setting_key, setting_val FROM snap_settings"
)->fetchAll(PDO::FETCH_KEY_PAIR);
$active_skin = preg_replace('/[^a-z0-9-]/', '',
    strtolower((string)($skin_settings['active_skin'] ?? '')));

$skin = ['slug' => $active_skin, 'name' => '', 'version' => '', 'options' => []];
if ($active_skin !== '') {
    snapsmack_apply_skin_settings($skin_settings, $active_skin);
    $skin['options'] = snapsmack_declared_skin_options($skin_settings, $active_skin);
    $manifest_path = __DIR__ . '/skins/' . $active_skin . '/manifest.json';
    if (is_file($manifest_path)) {
        $manifest = json_decode((string)file_get_contents($manifest_path), true);
        if (is_array($manifest)) {
            $skin['name'] = substr((string)($manifest['name'] ?? ''), 0, 100);
            $skin['version'] = substr((string)($manifest['version'] ?? ''), 0, 32);
        }
    }
}

// ── Response ──────────────────────────────────────────────────────────────────

echo json_encode([
    'categories' => $categories,
    'albums'     => $albums,
    'tags'       => $tags,
    'titles'     => $titles,
    'site_mode'  => $site_mode,
    'shortcode_vocabulary' => [
        'greycodes' => snap_greycodes_enabled($authoring_settings),
        'names' => (object)snap_shortcode_names(),
        'links' => (object)(snap_shortcode_vocabulary()['links'] ?? []),
    ],
    'publishing_policy' => $publishing_policy,
    // post_content_width is NOT a separate field: it is one of the skin's
    // declared options where the skin declares it (ALFRED does, default 800),
    // and it arrives inside skin.options with everything else. One source, so
    // it cannot drift from the value the page uses.
    'skin'       => $skin,
], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
// ===== SNAPSMACK EOF =====
