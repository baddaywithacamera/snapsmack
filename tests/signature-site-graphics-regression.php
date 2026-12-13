<?php
declare(strict_types=1);

// SNAPSMACK_EOF_HEADER
// Last non-empty line must be: // ===== SNAPSMACK EOF =====

/**
 * SS-1778: the blog signature is chosen from the site graphics library.
 *
 * The blog-default picker listed up to 500 unattached gallery images, and
 * called a saved choice older than those 500 "IMAGE NOT FOUND". It now lists
 * snap_assets with thumbnails and stores a site-graphics pick as "asset:N",
 * so it cannot be confused with snap_images row N. A bare number keeps its old
 * meaning, so every saved choice reads as before.
 *
 * Proved here, on SQLite:
 *   - SAVE: the posted value goes through the same sanitiser smack-settings.php
 *     calls and is stored with the same INSERT shape; RELOAD: settings are read
 *     back and the control shows the stored choice selected; RENDER: the post
 *     page is built by the real snapsmack_smacktalk_single(), with NOW()
 *     supplied, and its signature URL is checked.
 *   - snap_images #2 and snap_assets #2 both exist: "asset:2" renders the
 *     graphic and "2" renders the photograph.
 *   - A saved choice older than the 500 newest gallery images is shown by name,
 *     selected, in both pickers, and still renders.
 * NOT CHECKED here: a browser, a logged-in save through smack-settings.php,
 * MySQL, a live site.
 */

$root = dirname(__DIR__);
if (!defined('BASE_URL')) define('BASE_URL', '/');
if (!defined('SNAPSMACK_VERSION_SHORT')) define('SNAPSMACK_VERSION_SHORT', '0.7');
require_once $root . '/core/smacktalk-public-controller.php';
require_once $root . '/core/signature-contract.php';

$fail = 0;
$check = static function (bool $ok, string $what) use (&$fail): void {
    echo ($ok ? 'PASS ' : 'FAIL ') . $what . "\n";
    if (!$ok) $fail++;
};
$capture = static function (callable $fn): string { ob_start(); $fn(); return (string)ob_get_clean(); };

// --- references ------------------------------------------------------------
$check(snap_signature_ref_parse('asset:12') === ['kind' => 'asset', 'id' => 12], '"asset:12" is site graphic 12');
$check(snap_signature_ref_parse('12') === ['kind' => 'image', 'id' => 12]
    && snap_signature_ref_parse(12) === ['kind' => 'image', 'id' => 12], 'a bare 12 is still gallery image 12');
$none = ['kind' => 'none', 'id' => 0];
$bad = ['', '0', 'asset:', 'asset:0', 'asset:-3', 'asset:3x', 'ASSET:3', 'image:3', '-3', 'latest', ' asset: 3', null, [], 0, -4];
$all_none = true;
foreach ($bad as $b) { if (snap_signature_ref_parse($b) !== $none) { $all_none = false; echo '  not none: ' . json_encode($b) . "\n"; } }
$check($all_none, 'anything else is no reference (blank, zero, negative, misspelt, wrong case, arrays)');
$check(snap_signature_default_ref_sanitise('asset:7') === 'asset:7' && snap_signature_default_ref_sanitise(' 413 ') === '413'
    && snap_signature_default_ref_sanitise('asset:x') === '' && snap_signature_default_ref_sanitise('') === '',
    'the blog-default save keeps "asset:N" and a gallery id, and blanks the rest');
$check(snap_signature_default_sanitise('asset:7') === '',
    'the per-user (INT column) sanitiser still refuses "asset:N", so it can never become 0 there');

// --- the fixture -----------------------------------------------------------
$pdo = class_exists('Pdo\Sqlite') ? \Pdo\Sqlite::connect('sqlite::memory:') : new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$now = static fn() => date('Y-m-d H:i:s');
if ($pdo instanceof \Pdo\Sqlite) { $pdo->createFunction('NOW', $now, 0); } else { $pdo->sqliteCreateFunction('NOW', $now, 0); }
$pdo->exec("CREATE TABLE snap_posts (id INTEGER PRIMARY KEY, title TEXT, slug TEXT, post_type TEXT, status TEXT,
    created_at TEXT, allow_comments INTEGER, content TEXT, colophon TEXT, user_id INTEGER,
    signature_image_id INTEGER, signature_light_image_id INTEGER, signature_dark_image_id INTEGER, featured_image_id INTEGER)");
// snap_images carries every column photographById() reads, because the post
// page renders a gallery signature through it.
$pdo->exec("CREATE TABLE snap_images (id INTEGER PRIMARY KEY, img_title TEXT DEFAULT '', img_file TEXT, img_alt TEXT DEFAULT '',
    img_status TEXT DEFAULT 'published', img_date TEXT, post_id INTEGER DEFAULT NULL, img_slug TEXT, img_description TEXT,
    img_film TEXT, img_license TEXT, img_download_url TEXT, img_width INTEGER, img_height INTEGER, img_orientation INTEGER,
    allow_comments INTEGER, allow_download INTEGER, download_url TEXT, img_thumb_square TEXT, img_thumb_aspect TEXT,
    img_display_options TEXT, img_color_mode TEXT, img_exif TEXT, img_source_file TEXT, img_source_url TEXT,
    sort_order INTEGER, is_sensitive INTEGER, content_warning TEXT)");
$pdo->exec("CREATE TABLE snap_post_images (image_id INTEGER, img_focus_x INTEGER, img_focus_y INTEGER, img_zoom INTEGER,
    is_cover INTEGER, sort_position INTEGER)");
$pdo->exec("CREATE TABLE snap_categories (id INTEGER PRIMARY KEY, cat_name TEXT)");
$pdo->exec("CREATE TABLE snap_post_cat_map (post_id INTEGER, cat_id INTEGER)");
$pdo->exec("CREATE TABLE snap_albums (id INTEGER PRIMARY KEY, album_name TEXT)");
$pdo->exec("CREATE TABLE snap_post_album_map (post_id INTEGER, album_id INTEGER)");
$pdo->exec("CREATE TABLE snap_assets (id INTEGER PRIMARY KEY, asset_name TEXT, asset_path TEXT, asset_alt TEXT)");
$pdo->exec("CREATE TABLE snap_settings (setting_key TEXT PRIMARY KEY, setting_val TEXT)");
$pdo->exec("CREATE TABLE snap_users (id INTEGER PRIMARY KEY, username TEXT, display_name TEXT, default_signature_light_image_id INTEGER, default_signature_dark_image_id INTEGER)");
$pdo->exec("CREATE TABLE snap_comments (id INTEGER PRIMARY KEY, img_id INTEGER, post_id INTEGER, comment_author TEXT, comment_url TEXT,
    comment_text TEXT, comment_date TEXT, ap_source TEXT, ap_actor_url TEXT, is_approved INTEGER, is_spam INTEGER)");

// 601 unattached published gallery images. #1 is the OLDEST, so it is outside
// the picker's 500-newest window; #2 shares its number with site graphic #2.
$ins = $pdo->prepare('INSERT INTO snap_images (id, img_title, img_file, img_date) VALUES (?, ?, ?, ?)');
$ins->execute([1, 'Old signature', 'img_uploads/old-sig.png', '2019-01-01 00:00:00']);
for ($i = 2; $i <= 601; $i++) {
    $ins->execute([$i, 'Photo ' . $i, 'img_uploads/photo-' . $i . '.jpg', date('Y-m-d H:i:s', 1700000000 + $i * 60)]);
}
$pdo->exec("INSERT INTO snap_assets (id, asset_name, asset_path, asset_alt) VALUES
    (2, 'Sean-McCormick-black.png', 'media_assets/sig-black.png', 'Signature'),
    (5, 'logo.webp', 'media_assets/logo.webp', NULL)");
$pdo->exec("INSERT INTO snap_users (id) VALUES (1)");
$post = $pdo->prepare("INSERT INTO snap_posts (id, title, slug, post_type, status, created_at, allow_comments, content, user_id,
    signature_light_image_id, signature_dark_image_id) VALUES (?, 'T', ?, 'longform', 'published', '2024-03-20 10:00:00', 0, '<p>x</p>', 1, ?, NULL)");
$post->execute([1, 'inherits', null]);   // inherit the blog default
$post->execute([2, 'opts-out', 0]);      // explicit: no signature
$post->execute([3, 'own-photo', 300]);   // its own gallery image

// The save exactly as smack-settings.php does it: sanitise, then store.
$save = static function (PDO $pdo, string $posted): void {
    $val = snap_signature_default_ref_sanitise($posted);
    $pdo->prepare('INSERT INTO snap_settings (setting_key, setting_val) VALUES (?, ?)
                   ON CONFLICT(setting_key) DO UPDATE SET setting_val = excluded.setting_val')
        ->execute(['signature_default_light_image_id', $val]);
};
$reload = static fn(PDO $pdo): array => $pdo->query('SELECT setting_key, setting_val FROM snap_settings')->fetchAll(PDO::FETCH_KEY_PAIR);
$sig = static fn(PDO $pdo, string $slug): array => (array)(snapsmack_smacktalk_single($pdo, $reload($pdo), '/', $slug, 0)['signature'] ?? []);

// --- the control, before anything is saved ---------------------------------
// SS-1797 (Sean, room 13029): the tile grid became the Media Library chooser
// the skin image/avatar control uses. One hidden input per surface, a preview,
// CHOOSE FROM MEDIA LIBRARY and NONE.
$html = $capture(static fn() => snap_signature_default_control($pdo, $reload($pdo)));
$check(str_contains($html, '<input type="hidden" id="signature-default-light" name="settings[signature_default_light_image_id]" value=""')
    && str_contains($html, '<input type="hidden" id="signature-default-dark" name="settings[signature_default_dark_image_id]" value=""'),
    'SS-1797: one hidden input per surface, keeping the saved setting keys, empty when nothing is saved');
$check(substr_count($html, 'data-picker-value="asset-ref"') === 2,
    'SS-1797: each asks the shared picker for an "asset:N" reference, the value the grid stored');
$check(str_contains($html, 'data-asset-picker-field="signature-default-light"') && str_contains($html, 'data-asset-picker-field="signature-default-dark"')
    && substr_count($html, '>CHOOSE FROM MEDIA LIBRARY</button>') === 2,
    'SS-1797: CHOOSE FROM MEDIA LIBRARY on each surface opens the shared picker');
$check(str_contains($html, 'data-asset-picker-clear="signature-default-light"') && str_contains($html, 'data-asset-picker-clear="signature-default-dark"'),
    'SS-1797: and a NONE button on each clears it');
$check(!str_contains($html, 'type="radio"') && !str_contains($html, 'asset-grid'),
    'SS-1797 THE FAULT: the tile grid and its scroller are gone');
$check(!str_contains($html, 'value="600"') && !str_contains($html, 'Photo 600') && !str_contains($html, '<select'),
    'the gallery photographs are still not listed');
$check(str_contains($html, 'href="smack-media.php"'), 'and it says where to upload a new one');
$check(!preg_match('/\sstyle="/', $html) && !preg_match('/\son[a-z]+="/', $html), 'no static style attributes and no inline script');
$check(substr_count($html, 'class="signature-picker signature-picker--light mb-8"><div id="signature-default-light-preview" class="asset-thumb-wrapper">') === 1
    && substr_count($html, 'class="signature-picker signature-picker--dark mb-8"><div id="signature-default-dark-preview" class="asset-thumb-wrapper">') === 1,
    'each preview sits on the surface it previews, so a white logo shows on DARK (Codex 12312, Sean 13028)');
$empty_lib = class_exists('Pdo\Sqlite') ? \Pdo\Sqlite::connect('sqlite::memory:') : new PDO('sqlite::memory:');
$empty_lib->exec("CREATE TABLE snap_assets (id INTEGER PRIMARY KEY, asset_name TEXT, asset_path TEXT, asset_alt TEXT)");
$empty_lib->exec("CREATE TABLE snap_images (id INTEGER PRIMARY KEY, img_title TEXT, img_file TEXT, img_alt TEXT)");
$bare = $capture(static fn() => snap_signature_default_control($empty_lib, []));
$check(!str_contains($bare, 'CHOOSE FROM MEDIA LIBRARY') && str_contains($bare, 'There are no site graphics yet')
    && !str_contains($bare, 'data-asset-picker-clear'),
    'with no graphics and nothing saved there is no button to open an empty picker and nothing to clear, just where to upload');
// Codex 13038: empty library, legacy gallery signature #1 saved.
$empty_lib->exec("INSERT INTO snap_images (id, img_title, img_file, img_alt) VALUES (1, 'Old signature', 'img_uploads/old-sig.png', '')");
$legacy = $capture(static fn() => snap_signature_default_control($empty_lib, ['signature_default_light_image_id' => '1']));
$check(str_contains($legacy, 'name="settings[signature_default_light_image_id]" value="1"')
    && str_contains($legacy, 'data-asset-picker-clear="signature-default-light"')
    && !str_contains($legacy, 'data-asset-picker-clear="signature-default-dark"')
    && !str_contains($legacy, 'CHOOSE FROM MEDIA LIBRARY'),
    'THE EMPTY-LIBRARY FAULT: a saved signature keeps NONE with an empty library; the chooser stays hidden');
$settings_page = (string)file_get_contents($root . '/smack-settings.php');
$overlay_end = strrpos($settings_page, "<?php endif; ?>\n<?php /* SS-1797: loaded even with an empty library");
$script_at = strrpos($settings_page, '<script src="assets/js/smack-asset-picker.js');
$check($overlay_end !== false && $script_at !== false && $script_at > $overlay_end,
    'smack-settings.php loads the picker script outside the library-only overlay block, so NONE is wired with an empty library');
$shared_colours_path = 'assets/adminthemes/admin-theme-colours-shared.css';
$shared_colours = (string)file_get_contents($root . '/' . $shared_colours_path);
$admin_header = (string)file_get_contents($root . '/core/admin-header.php');
$check(str_contains($admin_header, $shared_colours_path)
    && preg_match('/\.signature-picker \.asset-thumb-wrapper\s*\{\s*background-color:\s*#111111;/i', $shared_colours)
    && preg_match('/\.signature-picker--light \.asset-thumb-wrapper:has\(> img\)\s*\{\s*background-color:\s*#e4e4e4;/i', $shared_colours),
    'SS-1933: empty previews share the dark background and only an occupied light preview uses muted grey');

// --- save, reload, render: a site graphic -----------------------------------
$save($pdo, 'asset:2');
$check(($reload($pdo)['signature_default_light_image_id'] ?? null) === 'asset:2', 'SAVE: "asset:2" is stored as sent');
$html = $capture(static fn() => snap_signature_default_control($pdo, $reload($pdo)));
$check(str_contains($html, 'name="settings[signature_default_light_image_id]" value="asset:2"')
    && str_contains($html, 'name="settings[signature_default_dark_image_id]" value=""')
    && str_contains($html, '<div id="signature-default-light-preview" class="asset-thumb-wrapper"><img src="media_assets/sig-black.png" alt="Signature">')
    && str_contains($html, '<div id="signature-default-dark-preview" class="asset-thumb-wrapper"><span class="dim">NONE</span>'),
    'RELOAD: the light surface comes back holding "asset:2" with its picture (dark stays NONE)');
$s = $sig($pdo, 'inherits');
$check(($s['url'] ?? '') === '/media_assets/sig-black.png' && ($s['alt'] ?? '') === 'Signature',
    'RENDER: a post inheriting the blog signature shows the site graphic, not gallery photo #2');
$check(snap_signature_inherit_is_resolvable($reload($pdo)), 'the API is told inherit resolves');
$check(snap_signature_resolve(['signature_light_image_id' => null], $reload($pdo), 'light') === 0,
    'snap_signature_resolve() still returns only gallery ids: 0 for a site graphic, never 2');
$check(($sig($pdo, 'opts-out')['url'] ?? '') === '', 'a post that opted out (0) still shows none');
$check(($sig($pdo, 'own-photo')['url'] ?? '') === '/img_uploads/photo-300.jpg', 'a post with its own image still shows its own');

// --- the same number in the other table --------------------------------------
$save($pdo, '2');
$check(($sig($pdo, 'inherits')['url'] ?? '') === '/img_uploads/photo-2.jpg',
    'a bare "2" saved earlier still means gallery image #2');

// --- a saved choice older than the 500-image window ---------------------------
$save($pdo, '1');
$html = $capture(static fn() => snap_signature_default_control($pdo, $reload($pdo)));
$check(str_contains($html, 'name="settings[signature_default_light_image_id]" value="1"') && str_contains($html, 'Old signature (YOUR EARLIER CHOICE)')
    && str_contains($html, 'src="img_uploads/old-sig.png"') && !str_contains($html, 'NOT FOUND'),
    'OLDER THAN 500: the blog picker shows the earlier choice by name and picture, selected, not "not found"');
$check(($sig($pdo, 'inherits')['url'] ?? '') === '/img_uploads/old-sig.png', 'and it renders');
$user = $capture(static fn() => snap_user_signature_default_control($pdo, ['default_signature_light_image_id' => 1]));
$check(str_contains($user, 'name="default_signature_light_image_id" value="1"') && str_contains($user, 'Old signature (YOUR EARLIER CHOICE)')
    && str_contains($user, 'signature-picker--light') && str_contains($user, 'signature-picker--dark')
    && str_contains($user, 'CHOOSE FROM MEDIA LIBRARY') && !str_contains($user, 'NOT FOUND'),
    'OLDER THAN 500: the per-user picker keeps the earlier gallery id, renders light/dark swatches, and uses the media library control');
$user = $capture(static fn() => snap_user_signature_default_control($pdo, ['default_signature_light_image_id' => 9999]));
$check(str_contains($user, 'GALLERY IMAGE #9999') && str_contains($user, 'NO LONGER IN THE GALLERY'),
    'a really deleted image is still reported as missing');
$user_asset = $capture(static fn() => snap_user_signature_default_control($pdo, ['default_signature_light_image_id' => 'asset:2']));
$check(str_contains($user_asset, 'name="default_signature_light_image_id" value="asset:2"') && str_contains($user_asset, 'src="media_assets/sig-black.png"'),
    'PER-USER ASSET: the per-user picker renders a saved asset:N signature preview');
$resolved_user_asset = snap_signature_resolve_ref(['signature_light_image_id' => null], [], 'light', ['default_signature_light_image_id' => 'asset:2']);
$check($resolved_user_asset === ['kind' => 'asset', 'id' => 2],
    'PER-USER ASSET: snap_signature_resolve_ref resolves an author default asset:N');

// --- a site graphic that has gone ------------------------------------------
$save($pdo, 'asset:77');
$html = $capture(static fn() => snap_signature_default_control($pdo, $reload($pdo)));
$check(str_contains($html, 'name="settings[signature_default_light_image_id]" value="asset:77"') && str_contains($html, 'NO LONGER IN THE MEDIA LIBRARY'),
    'a deleted site graphic stays selected with a warning, so a re-save does not silently clear it');
$check(($sig($pdo, 'inherits')['url'] ?? '') === '', 'and renders nothing rather than a broken image');

// --- wiring, from source ------------------------------------------------------
$strip = static fn(string $f): string => (string)preg_replace('~/\*.*?\*/|//[^\n]*~s', '', (string)file_get_contents($root . '/' . $f));
$settings_src = $strip('smack-settings.php');
$check(substr_count($settings_src, 'snap_signature_default_ref_sanitise($_POST[\'settings\'][$sig_default_key])') === 1
    && !str_contains($settings_src, 'snap_signature_default_sanitise('),
    'SOURCE: the Configuration save uses the reference sanitiser');
$profile_src = $strip('smack-profile.php');
$check(str_contains($profile_src, 'snap_signature_default_ref_sanitise($_POST[\'default_signature_light_image_id\']')
    && str_contains($profile_src, 'snap_signature_render_asset_picker_modal(')
    && str_contains($profile_src, 'assets/js/smack-asset-picker.js'),
    'SOURCE: the profile page uses the reference sanitiser, modal, and asset-picker script');
$api = $strip('core/smackpress-api.php');
$check(str_contains($api, "\$post['signature_default_light_ref'] = snap_signature_ref_string(snap_signature_default_ref_for(\$sig_settings, 'light'));"),
    'SOURCE: the SMACKPRESS post response carries the stored reference');

echo "\n";
if ($fail) { echo "FAILED ({$fail})\n"; exit(1); }
echo "ALL PASS\n";

// ===== SNAPSMACK EOF =====
