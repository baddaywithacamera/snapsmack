<?php
/**
 * SNAPSMACK - Skin Administration & Gallery
 *
 * Two-tab interface for managing skins:
 *
 *   CUSTOMIZE — Configures active theme-specific options and CSS generation.
 *               Manages color schemes, fonts, and other skin-level customizations.
 *
 *   GALLERY   — Browse the remote skin registry, install new skins, update
 *               existing ones, or remove skins you no longer need. Development
 *               skins and mobile-only skins are hidden from the gallery entirely.
 */

/**
 * SNAPSMACK_EOF_HEADER
 *     <?php // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 * Missing or different = truncated/corrupted. Restore before saving.
 */




require_once 'core/auth-smack.php';
require_once 'core/skin-registry.php';
require_once 'core/skin-settings.php';
require_once 'core/skin-view-model.php';
require_once 'core/skin-presentation.php'; // snapsmack_clamp_skin_option() for the save path
require_once 'core/mode-guard.php';

// --- SETTINGS BOOTSTRAP ---
// Must load BEFORE skin discovery so active_skin is available.
if (!isset($settings)) {
    $settings = $pdo->query("SELECT setting_key, setting_val FROM snap_settings")->fetchAll(PDO::FETCH_KEY_PAIR);
}

// --- TAB ROUTING ---
// Determine which tab is active: 'customize' (default) or 'gallery'
$active_tab = $_GET['tab'] ?? 'customize';
if (!in_array($active_tab, ['customize', 'gallery', 'mobile'])) $active_tab = 'customize';

// Initialise here so modal-building code at the bottom of the page
// always has a valid array regardless of which tab is active.
$local_skins = [];

// --- PROTECTED SKINS (cannot be removed) ---
// No skins are hard-protected — all can be reinstalled from the gallery.
$protected_skins = [];

// --- GALLERY ACTION HANDLERS ---
// Process install/remove requests before any output is sent.
$gallery_msg = '';
$gallery_err = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['gallery_action'])) {

    // CSRF check: reuse session token
    if (!isset($_POST['csrf_token']) || !isset($_SESSION['csrf_token'])
        || !hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'])) {
        $gallery_err = 'Invalid security token. Please reload the page.';
    } else {
        $action = $_POST['gallery_action'];
        $slug   = $_POST['skin_slug'] ?? '';
        $active = $settings['active_skin'] ?? '';

        // Direct skin-package UPLOAD removed 2026-08-09 (security). A gallery
        // control that received a ZIP and unpacked executable PHP into skins/ is
        // remote-code-execution by design — the act of receiving and unzipping an
        // untrusted archive is itself attack surface. Skins now enter one way
        // only: through git, examined locally by the owner. See CHANGELOG.
        if ($action === 'install' || $action === 'update') {
            $download_url  = $_POST['download_url'] ?? '';
            $signature     = $_POST['signature'] ?? '';
            $feed_settings = skin_registry_site_feed_settings($pdo);
            require_once __DIR__ . '/core/release-pubkey.php';
            $public_key   = defined('SNAPSMACK_RELEASE_PUBKEY') ? SNAPSMACK_RELEASE_PUBKEY : '';

            if ($feed_settings['update_track'] !== 'dev' && skin_registry_is_dev_package($download_url)) {
                $gallery_err = 'Stable-track sites cannot install development skin packages.';
            } elseif (empty($download_url)) {
                $gallery_err = 'No download URL provided for this skin.';
            } else {
                $result = skin_registry_install($slug, $download_url, $signature, $public_key);
                if ($result['success']) {
                    skin_registry_clear_cache();
                    $gallery_msg = $result['message'];
                } else {
                    $gallery_err = $result['message'];
                }
            }
        } elseif ($action === 'recover_provenance') {
            // SS-1038. A skin with no snap_file_manifest rows has every
            // setting, upload, mode and active-skin change refused, which the
            // owner experiences as a skin that cannot be configured at all --
            // on a skin that is visibly working on the public page. The gate
            // is right; it just had no door. This is the door, and it opens
            // only by reinstalling the signed package from the registry.
            //
            // The download URL is NOT taken from the POST. Every other action
            // on this page accepts the URL the card was rendered with, which
            // is fine for installing what the gallery offered; recovery is a
            // repair of a trust record, so the package has to be the one the
            // registry names for this slug, looked up here, server side.
            // '' = this site's own feed: a custom URL if one is set (as
            // before), else the stable feed, plus the dev feed on a dev-track site.
            $recovery_message = null;
            if (skin_registry_recover_provenance($pdo, $slug, '', $recovery_message)) {
                $gallery_msg = (string)$recovery_message;
            } else {
                $gallery_err = (string)$recovery_message;
            }
        } elseif ($action === 'refetch_assets') {
            // A font published to Smack Central could not reach a site for up
            // to an hour, and the owner had no way to ask for it.
            //
            // asset_sync_get_manifest() caches the remote manifest on disk for
            // ASSET_SYNC_CACHE_TTL, deliberately, so that every skin save does
            // not hit the network -- its own comment says so. But the only
            // calls to asset_sync_bust_cache() are in smack-update.php, after
            // a core update. So when an asset was added at the other end, this
            // site kept answering from an hour-old copy that did not list it,
            // reported "not in remote repo" on every save, and never tried.
            //
            // Sean, after pressing RESCAN DISK on Smack Central and watching
            // the same banner come back: "i pressed rescan disk. font still
            // not found." The manifest was already correct. His site was not
            // allowed to look.
            //
            // So this busts the cache and retries, and it is a control rather
            // than something done on every load, because the cache is there
            // for a good reason and clearing it automatically would undo it.
            require_once __DIR__ . '/core/asset-sync.php';
            asset_sync_bust_cache();
            $refetch_msg = asset_sync_run();
            if ($refetch_msg === null) {
                $gallery_msg = 'Checked the remote asset repository fresh: nothing is missing. Every file this skin needs is on the site.';
            } elseif (str_contains($refetch_msg, 'not in remote repo')) {
                $gallery_err = 'Checked the remote asset repository fresh and it still does not list everything: ' . $refetch_msg
                             . '. The file has to be registered on Smack Central (Assets, then RESCAN DISK) before this site can fetch it.';
            } else {
                $gallery_msg = 'Assets: ' . $refetch_msg;
            }
        } elseif ($action === 'remove') {
            if (in_array($slug, $protected_skins, true)) {
                $gallery_err = 'This skin is required by SNAPSMACK and cannot be removed.';
                $result = ['success' => false];
            } else {
                $result = skin_registry_remove($slug, $active);
            }
            if ($result['success']) {
                skin_registry_clear_cache();
                $gallery_msg = $result['message'];
            } else {
                $gallery_err = $result['message'];
            }
        } elseif ($action === 'activate') {
            // Activate an already-installed skin straight from the gallery.
            $slug     = preg_replace('/[^a-z0-9_\-]/', '', $slug);
            $skin_dir = __DIR__ . '/skins/' . $slug;
            if ($slug === '' || !is_dir($skin_dir) || !is_file($skin_dir . '/manifest.json')) {
                $gallery_err = 'That skin is not installed.';
            } elseif (!skin_registry_verify_installed_provenance($pdo, $slug, $_provenance_reason)) {
                $gallery_err = 'That skin cannot be activated: ' . $_provenance_reason . '.';
            } else {
                $_candidate = load_skin_manifest($slug);
                $_candidate_modes = is_array($_candidate['modes'] ?? null) ? array_values($_candidate['modes']) : [];
                $_current_mode = (string)($pdo->query("SELECT setting_val FROM snap_settings WHERE setting_key='site_mode' LIMIT 1")->fetchColumn() ?: 'photoblog');
                $_candidate_mode = count($_candidate_modes) === 1 && in_array($_candidate_modes[0], ['photoblog', 'carousel', 'smacktalk'], true)
                    ? $_candidate_modes[0] : null;
                if ($_current_mode === 'smackthemup' && $_candidate_mode === 'carousel') $_candidate_mode = null;
                $_activation_conflict = $_candidate_mode !== null && $_candidate_mode !== $_current_mode
                    ? snap_mode_conflict($pdo, $_candidate_mode) : null;
                $_min_refusal = $_activation_conflict === null ? snap_skin_min_images_conflict($pdo, is_array($_candidate) ? $_candidate : [], $slug) : null;
                if ($_activation_conflict !== null) {
                    $gallery_err = $_activation_conflict['message'] . ' Choose a ' . snap_mode_label($_current_mode) . '-compatible skin instead.';
                } elseif ($_min_refusal !== null) {
                    $gallery_err = $_min_refusal . ' No skin was changed.';
                } else {
                snapsmack_initialize_skin_media_slots($pdo, $settings, $slug);
                $pdo->prepare("INSERT INTO snap_settings (setting_key, setting_val) VALUES ('active_skin', ?) ON DUPLICATE KEY UPDATE setting_val = ?")
                    ->execute([$slug, $slug]);
                $gallery_msg = 'Skin "' . $slug . '" is now active.';
                $keep_skins = skin_registry_phone_skins(); // PHOTOGRAM and TELEGRAM (SS-2143)
                $evaporated = skin_registry_evaporate_inactive($slug, $keep_skins);
                if (empty($evaporated['success'])) {
                    $gallery_err = 'The new skin is active, but some inactive skins could not be removed: ' . implode(' ', $evaporated['failed']);
                } elseif (count($evaporated['removed']) > 0) {
                    $gallery_msg .= ' Inactive skins were removed; their saved settings were retained.';
                }

                // Keep site_mode in lockstep with the activated skin — same rule
                // as the Customize-tab activation: a single-mode skin whose mode
                // differs from the current site_mode switches the site to it.
                $_man   = load_skin_manifest($slug);
                $_modes = (is_array($_man) && isset($_man['modes']) && is_array($_man['modes']))
                          ? array_values($_man['modes']) : [];
                if (count($_modes) === 1 && in_array($_modes[0], ['photoblog', 'carousel', 'smacktalk'], true)) {
                    $_cur = (string)($pdo->query("SELECT setting_val FROM snap_settings WHERE setting_key='site_mode' LIMIT 1")->fetchColumn() ?: 'photoblog');
                    if ($_modes[0] !== $_cur && $_cur !== 'smackthemup') {
                        $pdo->prepare("INSERT INTO snap_settings (setting_key, setting_val) VALUES ('site_mode', ?) ON DUPLICATE KEY UPDATE setting_val = ?")
                            ->execute([$_modes[0], $_modes[0]]);
                        $_lbl = ['photoblog' => 'SmackOneOut', 'carousel' => 'GramOfSmack', 'smacktalk' => 'SmackTalk'];
                        $gallery_msg .= ' Site mode switched to ' . ($_lbl[$_modes[0]] ?? $_modes[0]) . ' to match it.';
                    }
                }

                // Flush the page cache so the new skin shows immediately.
                if (is_file(__DIR__ . '/core/page-cache.php')) {
                    require_once __DIR__ . '/core/page-cache.php';
                    if (function_exists('page_cache_purge_all')) page_cache_purge_all();
                }
                }
            }
        }
    }

    // Redirect to avoid form resubmission
    if (!empty($gallery_msg)) {
        $_SESSION['gallery_flash'] = $gallery_msg;
        header("Location: smack-skin.php?tab=gallery");
        exit;
    }
}

// Pick up flash messages from redirects
if (isset($_SESSION['gallery_flash'])) {
    $gallery_msg = $_SESSION['gallery_flash'];
    unset($_SESSION['gallery_flash']);
}

// Generate CSRF token for gallery forms
if (!isset($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

// --- 1. LOAD GLOBAL INVENTORY ---
// Pulls the master list of available scripts and engines.
$global_inventory = (function() { return include 'core/manifest-inventory.php'; })();

// --- 2. PUBLIC SKIN DISCOVERY ---
// Scans the skins directory for valid manifests to populate the selector.
// Skins are filtered by site_mode so only compatible skins appear:
//   SMACKONEOUT (photoblog)  → skins that are neither carousel nor smacktalk
//   GRAMOFSMACK (carousel)   → skins with features.carousel = true  (e.g. The Grid)
//   SMACKTALK                → skins with 'smacktalk' in manifest modes[]  (e.g. Alfred)
//   Mobile (Photogram)       → excluded entirely; forced automatically on phones
$site_mode        = $settings['site_mode'] ?? 'photoblog';
$is_carousel      = in_array($site_mode, ['carousel', 'smackthemup'], true);
$is_smacktalk     = ($site_mode === 'smacktalk');

$skin_dirs       = array_filter(glob('skins/*'), 'is_dir');
$available_skins = [];
foreach ($skin_dirs as $dir) {
    $slug = basename($dir);
    // Mobile skin is forced automatically on phones; never in the admin selector.
    if (defined('SNAPSMACK_MOBILE_SKIN') && $slug === SNAPSMACK_MOBILE_SKIN) continue;
    if (file_exists($dir . '/manifest.json')) {
        $temp = snapsmack_load_manifest($dir . '/manifest.json');
        // Development skins are not selectable in the admin skin picker
        if (($temp['status'] ?? 'stable') === 'development') continue;
        // Service skins belong to a FEDISTRUCTURE product. Filtered here as well
        // as in the gallery, so one arriving by hand (a copied folder, an old
        // backup) still cannot be activated on an ordinary blog.
        if (!snapsmack_skin_allowed_distribution($temp)) continue;
        // Mode filter
        $skin_is_carousel   = !empty($temp['features']['carousel']);
        $skin_is_smacktalk  = in_array('smacktalk', $temp['modes'] ?? []);
        if ($is_carousel  && !$skin_is_carousel)                    continue; // GramOfSmack: carousel only
        if ($is_smacktalk && !$skin_is_smacktalk)                   continue; // SmackTalk: smacktalk only
        if (!$is_carousel && !$is_smacktalk
            && ($skin_is_carousel || $skin_is_smacktalk))           continue; // SmackOneOut: exclude both
        $available_skins[$slug] = $temp['name'] ?? ucfirst($slug);
    }
}

// If the mode filter wiped out all skins (e.g. carousel site with no carousel skin
// installed yet), fall back to unfiltered so the admin page stays accessible.
if (empty($available_skins)) {
    foreach ($skin_dirs as $dir) {
        $slug = basename($dir);
        if (defined('SNAPSMACK_MOBILE_SKIN') && $slug === SNAPSMACK_MOBILE_SKIN) continue;
        if (file_exists($dir . '/manifest.json')) {
            $temp = snapsmack_load_manifest($dir . '/manifest.json');
            if (($temp['status'] ?? 'stable') === 'development') continue;
            // Even the mode-filter-empty fallback honours the distribution split,
            // so a FEDISTRUCTURE install never falls back to listing blog skins.
            if (!snapsmack_skin_allowed_distribution($temp)) continue;
            $available_skins[$slug] = $temp['name'] ?? ucfirst($slug);
        }
    }
}

$current_db_active = $settings['active_skin'] ?? array_key_first($available_skins);
$target_skin       = $_GET['s'] ?? $current_db_active;
if (!isset($available_skins[$target_skin])) $target_skin = array_key_first($available_skins);
if ($target_skin) snapsmack_apply_skin_settings($settings, $target_skin);
// $target_skin is null when no skin dirs exist at all — render with no manifest
// rather than fataling the whole page (the foundtextures 500).
$manifest = $target_skin !== null ? load_skin_manifest($target_skin) : [];
$archive_columns_default = null;
foreach ($manifest['options'] ?? [] as $option) {
    if (!empty($option['archive_appearance_fallback'])) {
        $archive_columns_default = $pdo->query("SELECT setting_val FROM snap_settings WHERE setting_key = 'browse_cols'")->fetchColumn();
        break;
    }
}
$skin_asset_picker_needed = false;
$skin_picker_assets = [];
// 'image' is in here as well as 'asset' because of SS-1528 item 1: an image
// control now offers CHOOSE FROM MEDIA LIBRARY, and the picker is useless
// without the library behind it.
//
// THIS WAS THE REAL DEFECT IN THAT CHANGE, and it would have shipped as a
// button that opened an empty box. The asset list is only fetched when this
// flag is set, and it was set by the 'asset' type alone -- so I counted the
// skins instead of assuming, and 14 OF THE 15 skins with image controls
// declare no 'asset' control at all: ALFRED, AURORA, GAME ON, GLIDE, INSTANT
// CAMERA, JIVE TURKEY, ONYX, PARADE, SCROLL, SUDDEN IMPACT, TELEGRAM, THE
// GRID, TILEZ and WRITING WITH IMPACT. Only STANLEY has one. ALFRED is the
// skin the ticket is about.
foreach (($manifest['options'] ?? []) as $_skin_option_meta) {
    $_t = $_skin_option_meta['type'] ?? '';
    if ($_t === 'asset' || $_t === 'image') {
        $skin_asset_picker_needed = true;
        break;
    }
}
if ($skin_asset_picker_needed) {
    try {
        $skin_picker_assets = $pdo->query(
            "SELECT id, asset_name, asset_path FROM snap_assets
             WHERE LOWER(asset_path) REGEXP '\\.(jpe?g|png|gif|webp|svg|avif)$'
             ORDER BY created_at DESC, id DESC"
        )->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        $skin_picker_assets = [];
    }
}

// --- 3. ENGINE RESOLUTION ---
// Identify which engines the selected skin requires based on its manifest.
$required_engines = $manifest['require_scripts'] ?? [];

$resolved_engines = [];
foreach ($required_engines as $engine_key) {
    if (isset($global_inventory['scripts'][$engine_key])) {
        $resolved_engines[$engine_key] = $global_inventory['scripts'][$engine_key];
    }
}

// --- MOBILE-SKIN AVATAR SAVE (Mobile tab; dedicated — never changes the active desktop skin) ---
if (isset($_POST['save_mobile_avatar'])) {
    $_mob_slug = preg_replace('/[^a-z0-9_\-]/', '', $_POST['mobile_skin_slug'] ?? '');
    $_is_mobile = false;
    if ($_mob_slug && skin_manifest_exists($_mob_slug)) {
        $_mm = load_skin_manifest($_mob_slug);
        $_is_mobile = is_array($_mm) && !empty($_mm['features']['mobile_only']);
    }
    if ($_is_mobile && !empty($_FILES['mobile_avatar']['name']) && ($_FILES['mobile_avatar']['error'] ?? 1) === UPLOAD_ERR_OK) {
        $upload_dir = __DIR__ . '/uploads/skin-avatars/';
        if (!is_dir($upload_dir)) mkdir($upload_dir, 0755, true);
        $ext = strtolower(pathinfo($_FILES['mobile_avatar']['name'], PATHINFO_EXTENSION));
        if (in_array($ext, ['jpg', 'jpeg', 'png', 'webp', 'gif'], true)) {
            $filename = $_mob_slug . '--skin_avatar.' . $ext;
            if (move_uploaded_file($_FILES['mobile_avatar']['tmp_name'], $upload_dir . $filename)) {
                $rel = 'uploads/skin-avatars/' . $filename;
                $pdo->prepare("INSERT INTO snap_settings (setting_key, setting_val) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_val = ?")
                    ->execute([$_mob_slug . '__skin_avatar', $rel, $rel]);
            }
        }
    }
    header('Location: smack-skin.php?tab=mobile');
    exit;
}

// --- 4. SAVE HANDLER (Customize tab) ---
// INSTANT CAMERA — AI-assisted aspect-ratio detection (spec §2.3).
// Server-side: 3 scans → configured vision AI → averaged width:height → writes
// the skin's Custom format. The API key never reaches the browser.
if (isset($_POST['ic_aspect_detect'])) {
    if (!isset($_POST['csrf_token']) || !hash_equals($_SESSION['csrf_token'] ?? '', $_POST['csrf_token'] ?? '')) {
        $_SESSION['gallery_flash'] = 'Security check failed — please try again.';
        header('Location: smack-skin.php?s=instant-camera'); exit;
    }
    // Measure the aspect ratio straight from the uploaded sample's pixel
    // dimensions — exact, free, instant. A digital/faux frame's pixels ARE its
    // ratio (e.g. VNTG runs a touch off the standard Polaroid spec), so reading
    // getimagesize() beats both a hardcoded standard and AI estimation. AI vision
    // was only ever needed to measure physical print scans — dropped.
    $tmp = '';
    if (!empty($_FILES['ic_scan']['tmp_name'])) {
        $tn = $_FILES['ic_scan']['tmp_name'];
        $en = $_FILES['ic_scan']['error'];
        if (is_array($tn)) {
            foreach ($tn as $i => $t) { if (($en[$i] ?? 1) === UPLOAD_ERR_OK) { $tmp = $t; break; } }
        } elseif (($en ?? 1) === UPLOAD_ERR_OK) {
            $tmp = $tn;
        }
    }
    if ($tmp === '' || !is_uploaded_file($tmp)) {
        $_SESSION['gallery_flash'] = 'Upload one sample image to measure the aspect ratio.';
    } else {
        $dim = @getimagesize($tmp);
        if (!$dim || (int)$dim[0] < 1 || (int)$dim[1] < 1) {
            $_SESSION['gallery_flash'] = 'Could not read that image — use a JPEG, PNG or WebP.';
        } else {
            $w = (int)$dim[0]; $h = (int)$dim[1];
            $gcd = function ($a, $b) { while ($b) { [$a, $b] = [$b, $a % $b]; } return $a ?: 1; };
            $d = $gcd($w, $h); $rw = (int)($w / $d); $rh = (int)($h / $d);
            foreach (['ic_format' => 'custom', 'ic_custom_ratio' => "$rw:$rh"] as $k => $v) {
                $pdo->prepare("INSERT INTO snap_settings (setting_key, setting_val) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_val = ?")
                    ->execute(["instant-camera__$k", $v, $v]);
            }
            require_once __DIR__ . '/core/page-cache.php';
            page_cache_purge_all();
            $_SESSION['gallery_flash'] = "Aspect ratio measured: {$rw}:{$rh} (from {$w}×{$h}px). Print format set to Custom.";
        }
    }
    header('Location: smack-skin.php?s=instant-camera&msg=updated'); exit;
}

// --- RESET PARADE BACKGROUND TUNING (waving flag) to manifest defaults ---
// Deletes ONLY the animated-background tuning keys so the manifest defaults take
// over (snapsmack_apply_skin_settings falls back to them at render). Leaves the
// chosen background MODE, flag palette, colours, glow and nav settings intact.
// Exists because there was no reset control and a slider rescale could leave old
// saved values misread. (Fireworks was removed; only the waving flag remains.)
if (isset($_POST['reset_pa_bg'])) {
    if (!isset($_POST['csrf_token']) || !hash_equals($_SESSION['csrf_token'] ?? '', $_POST['csrf_token'] ?? '')) {
        http_response_code(403);
        exit('Invalid CSRF token.');
    }
    $reset_skin = preg_replace('/[^a-z0-9_\-]/', '', $_POST['active_skin_target'] ?? 'parade');
    $reset_opts = [
        // Waving-flag tuning
        'pa_flag_speed', 'pa_flag_amplitude', 'pa_flag_opacity',
    ];
    $reset_keys = array_map(fn($k) => $reset_skin . '__' . $k, $reset_opts);
    $ph = implode(',', array_fill(0, count($reset_keys), '?'));
    $pdo->prepare("DELETE FROM snap_settings WHERE setting_key IN ($ph)")->execute($reset_keys);

    require_once __DIR__ . '/core/page-cache.php';
    page_cache_purge_all();

    $_SESSION['gallery_flash'] = 'Flag settings reset to defaults.';
    header('Location: smack-skin.php?s=' . urlencode($reset_skin) . '&msg=reset');
    exit;
}

if (isset($_POST['save_skin_settings'])) {

    if (!isset($_POST['csrf_token'])
        || !hash_equals($_SESSION['csrf_token'] ?? '', (string)$_POST['csrf_token'])) {
        http_response_code(403);
        exit('Invalid CSRF token.');
    }

    // An established site's install mode is content architecture, not a skin
    // preference. Refuse an incompatible target before persisting any options.
    $_requested_skin = preg_replace('/[^a-z0-9_\-]/', '', $_POST['active_skin_target'] ?? $target_skin);
    $_requested_manifest = __DIR__ . '/skins/' . $_requested_skin . '/manifest.json';

    // SECAUDIT 047: the active skin becomes a filesystem path (skins/<slug>/...)
    // included by every public page, and is persisted to the public active_skin
    // setting. Refuse anything that isn't a real installed skin so a crafted
    // active_skin_target can't traverse (e.g. ../../x) or point the whole site
    // at a non-existent skin. From here on use only the sanitized slug.
    if (!is_file($_requested_manifest)) {
        $_SESSION['gallery_flash'] = 'That skin is not installed. No skin or setting was changed.';
        header('Location: smack-skin.php?s=' . urlencode((string)($settings['active_skin'] ?? '')));
        exit;
    }

    // A directory on disk is not an installed skin. Require the exact package
    // accepted through the signed registry before any setting, upload, mode, or
    // active-skin mutation is allowed.
    //
    // SAY WHAT IS ACTUALLY BLOCKED. This gate refuses EVERY setting, upload and
    // mode change for the skin, not only activation -- but it used to answer
    // "that skin cannot be activated", so an owner changing a font was told
    // about an activation they were not attempting and went looking in the
    // wrong place. The owner's words, on a live site: "can't change the font on
    // true grit." The refusal is right and is unchanged; only what it says is.
    // The gallery's own activate action keeps the activation wording, because
    // there the owner IS activating. SS-1038.
    //
    // $_requested_skin is already reduced to [a-z0-9_-] above, so naming it
    // here cannot carry anything into the flash message.
    if (!skin_registry_verify_installed_provenance($pdo, $_requested_skin, $_provenance_reason)) {
        $_SESSION['gallery_flash'] = 'No setting, upload or mode change can be saved for the '
            . $_requested_skin . ' skin: ' . $_provenance_reason
            . '. Nothing was changed. Use RECOVER THE INTEGRITY RECORD on that skin to reinstall its '
            . 'signed package and restore the record.';
        header('Location: smack-skin.php?s=' . urlencode((string)($settings['active_skin'] ?? '')));
        exit;
    }

    if (is_file($_requested_manifest)) {
        $_requested_data = snapsmack_load_manifest($_requested_manifest);
        // 721D: a skin with a photograph minimum refuses to become active below it.
        if ($_requested_skin !== (string)($settings['active_skin'] ?? '')) {
            $_min_refusal = snap_skin_min_images_conflict($pdo, is_array($_requested_data) ? $_requested_data : [], $_requested_skin);
            if ($_min_refusal !== null) {
                $_SESSION['gallery_flash'] = $_min_refusal . ' No skin or setting was changed.';
                header('Location: smack-skin.php?s=' . urlencode((string)($settings['active_skin'] ?? '')));
                exit;
            }
        }
        $_requested_modes = is_array($_requested_data['modes'] ?? null) ? array_values($_requested_data['modes']) : [];
        $_current_mode = (string)($pdo->query("SELECT setting_val FROM snap_settings WHERE setting_key='site_mode' LIMIT 1")->fetchColumn() ?: 'photoblog');
        if (count($_requested_modes) === 1 && in_array($_requested_modes[0], ['photoblog', 'carousel', 'smacktalk'], true)
            && $_requested_modes[0] !== $_current_mode
            && !($_current_mode === 'smackthemup' && $_requested_modes[0] === 'carousel')) {
            $_save_conflict = snap_mode_conflict($pdo, $_requested_modes[0]);
            if ($_save_conflict !== null) {
                $_SESSION['gallery_flash'] = $_save_conflict['message'] . ' No skin or mode setting was changed.';
                header('Location: smack-skin.php?s=' . urlencode((string)($settings['active_skin'] ?? '')));
                exit;
            }
        }
    }

    // 4a. Persistence: Save individual skin and engine control values.
    //     Skin option keys are stored with a skin prefix (e.g. "galleria__htbs_wall_color")
    //     so each skin retains its own customizations independently.
    //     Engine control keys (non-htbs_) are saved bare — they're global.
    $save_skin = $_requested_skin; // SECAUDIT 047 — sanitized, validated slug only
    // SS-1528 item 1, the second consequence of letting an image control be
    // filled from the media library instead of an upload.
    //
    // A manifest can declare min_width / min_height on an image control -- THE
    // GRID's treatment image needs 1920x1080, and AURORA, INSTANT CAMERA, JIVE
    // TURKEY and SUDDEN IMPACT declare minimums too. That minimum was enforced
    // in ONE place: the upload handler further down. A value arriving as a
    // PICKED PATH never went through it, so the picker I just added would have
    // been a way round a constraint the skin says it needs.
    //
    // DELIBERATELY CONSERVATIVE. It refuses only when it can actually PROVE the
    // image is too small: the control is type image, the manifest declares a
    // minimum, the value is a non-empty path, and the file resolves on disk and
    // measures under it. If the path cannot be resolved or measured the value is
    // left alone, because "I could not check" is not "it is too small", and
    // blocking an unverifiable path would break saves for images stored
    // somewhere this cannot see.
    // SS-1528 item 1, the second consequence of letting an image control be
    // filled from the media library instead of an upload: min_width/min_height
    // was enforced ONLY in the upload handler below, so a picked path was a way
    // round a minimum the skin says it needs. The check itself is in
    // core/skin-presentation.php so a test can RUN it -- this page cannot be
    // loaded by one.
    $_img_rejects = [];
    if (isset($_POST['skin_opt']) && is_array($_POST['skin_opt'])) {
        $_pick_mf_path = __DIR__ . '/skins/' . $save_skin . '/manifest.json';
        $_pick_opts    = [];
        if (is_file($_pick_mf_path)) {
            $_pick_mf   = snapsmack_load_manifest($_pick_mf_path);
            $_pick_opts = (is_array($_pick_mf) && isset($_pick_mf['options'])) ? $_pick_mf['options'] : [];
        }
        // The values already stored, so a minimum only judges what the owner
        // just changed. Without this, re-saving any unrelated setting would
        // re-measure the stored image path and could drop it.
        $_pick_current = [];
        foreach (array_keys($_POST['skin_opt']) as $_ck) {
            $_scoped = $save_skin . '__' . $_ck;
            if (isset($settings[$_scoped])) { $_pick_current[$_ck] = (string) $settings[$_scoped]; }
        }
        $_picked = snapsmack_reject_undersized_skin_images(
            $_POST['skin_opt'], $_pick_opts, __DIR__, $_pick_current);
        $_POST['skin_opt'] = $_picked['keep'];
        $_img_rejects      = $_picked['rejects'];
    }

    if (isset($_POST['skin_opt'])) {
        foreach ($_POST['skin_opt'] as $s_key => $s_val) {
            // Clamp numeric controls to their manifest bounds on the way in, so a
            // stale or tampered POST cannot store a value under a control's floor
            // (the render path clamps the same bounds). Non-numeric and unknown
            // keys pass through unchanged. SECAUDIT 061 / Codex save-path repair.
            $s_val = snapsmack_clamp_skin_option((string)$save_skin, (string)$s_key, $s_val);
            $scoped_key = $save_skin . '__' . $s_key;
            // An untouched inherited slider does not create a skin override.
            $inherited_columns = $_POST['inherited_archive_columns'][$s_key] ?? null;
            if (!empty($_pick_opts[$s_key]['archive_appearance_fallback'])
                && is_string($inherited_columns)
                && (string)$s_val === $inherited_columns) {
                continue;
            }
            $pdo->prepare("INSERT INTO snap_settings (setting_key, setting_val) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_val = ?")
                ->execute([$scoped_key, $s_val, $s_val]);
            // SS-1012: distinguish an owner's explicit font choice from a historical
            // leaked row so snapsmack_apply_skin_settings() preserves it.
            if (($save_skin === 'true-grit' && $s_key === 'header_font_family')
                || ($save_skin === 'galleria' && $s_key === 'htbs_title_font')) {
                $confirmed_key = $scoped_key . '__confirmed';
                $pdo->prepare("INSERT INTO snap_settings (setting_key, setting_val) VALUES (?, '1') ON DUPLICATE KEY UPDATE setting_val = '1'")
                    ->execute([$confirmed_key]);
            }
        }
    }

    // MOBILE SKIN: the compiler further down (4c) only compiles the ACTIVE
    // skin's options into custom_css_public — the mobile-only skin is never
    // active, so its options compile into custom_css_mobile instead. Doing it
    // here makes a settings save take effect on phones immediately.
    if (defined('SNAPSMACK_MOBILE_SKIN') && $save_skin === SNAPSMACK_MOBILE_SKIN) {
        require_once __DIR__ . '/core/skin-compile-mobile.php';
        try { snapsmack_compile_mobile_css($pdo); } catch (Throwable $e) { /* non-fatal */ }
    }

    // Handle type:'image' skin options — uploaded files override the hidden input value.
    if (!empty($_FILES['skin_img_opt']['name'])) {
        $upload_dir = __DIR__ . '/uploads/skin-avatars/';
        if (!is_dir($upload_dir)) {
            mkdir($upload_dir, 0755, true);
        }
        $allowed_exts = ['jpg', 'jpeg', 'png', 'webp', 'gif'];

        // Pull this skin's option meta so we can honour per-field minimum
        // dimensions (e.g. The Grid treatment image requires >= 1920x1080).
        $_img_opts = [];
        $_mf_path  = __DIR__ . '/skins/' . $save_skin . '/manifest.json';
        if (is_file($_mf_path)) {
            $_mf = snapsmack_load_manifest($_mf_path);
            $_img_opts = (is_array($_mf) && isset($_mf['options'])) ? $_mf['options'] : [];
        }
        // NOT reset here: the picked-path check above shares this list, and
        // re-initialising it would silently discard its refusals whenever a file
        // happened to be uploaded in the same save.

        foreach ($_FILES['skin_img_opt']['name'] as $img_key => $orig_name) {
            if (empty($orig_name) || $_FILES['skin_img_opt']['error'][$img_key] !== UPLOAD_ERR_OK) continue;
            $img_key_clean = preg_replace('/[^a-z0-9_\-]/', '', $img_key);
            if (!$img_key_clean) continue;
            $ext = strtolower(pathinfo($orig_name, PATHINFO_EXTENSION));
            if (!in_array($ext, $allowed_exts)) continue;

            // Enforce minimum dimensions when the manifest declares them.
            $min_w = (int)($_img_opts[$img_key]['min_width']  ?? 0);
            $min_h = (int)($_img_opts[$img_key]['min_height'] ?? 0);
            if ($min_w > 0 || $min_h > 0) {
                $dim = @getimagesize($_FILES['skin_img_opt']['tmp_name'][$img_key]);
                if (!$dim || $dim[0] < $min_w || $dim[1] < $min_h) {
                    $_img_rejects[] = ($_img_opts[$img_key]['label'] ?? $img_key)
                        . ' needs at least ' . $min_w . '×' . $min_h . 'px'
                        . ($dim ? ' (got ' . (int)$dim[0] . '×' . (int)$dim[1] . 'px)' : '');
                    continue;
                }
            }

            $filename = $save_skin . '--' . $img_key_clean . '.' . $ext;
            $target   = $upload_dir . $filename;
            if (move_uploaded_file($_FILES['skin_img_opt']['tmp_name'][$img_key], $target)) {
                $rel_path   = 'uploads/skin-avatars/' . $filename;
                $scoped_key = $save_skin . '__' . $img_key_clean;
                $pdo->prepare("INSERT INTO snap_settings (setting_key, setting_val) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_val = ?")
                    ->execute([$scoped_key, $rel_path, $rel_path]);
            }
        }

    }

    // Outside the upload block on purpose: a refusal from the picked-path check
    // has no upload behind it, and reporting it only when a file happened to be
    // attached would leave an owner staring at an unchanged setting with nothing
    // said. Covers both passes.
    if (!empty($_img_rejects)) {
        $_SESSION['gallery_flash'] = 'Image not saved — ' . implode('; ', $_img_rejects) . '.';
    }

    // 4a-ii. Variant persistence (skin palette, if manifest declares variants).
    if (isset($_POST['active_skin_variant'])) {
        $pdo->prepare("INSERT INTO snap_settings (setting_key, setting_val) VALUES ('active_skin_variant', ?) ON DUPLICATE KEY UPDATE setting_val = ?")
            ->execute([$_POST['active_skin_variant'], $_POST['active_skin_variant']]);
    }

    $_parked_skin = (string)($settings['active_skin'] ?? '');
    $active_skin = $_requested_skin; // SECAUDIT 047 — sanitized, validated slug only
    $pdo->prepare("INSERT INTO snap_settings (setting_key, setting_val) VALUES ('active_skin', ?) ON DUPLICATE KEY UPDATE setting_val = ?")
        ->execute([$active_skin, $active_skin]);
    $keep_skins = skin_registry_phone_skins(); // PHOTOGRAM and TELEGRAM (SS-2143)
    $evaporated = skin_registry_evaporate_inactive($active_skin, $keep_skins);
    if (empty($evaporated['success'])) {
        $_SESSION['gallery_flash'] = 'The new skin is active, but some inactive skins could not be removed: ' . implode(' ', $evaporated['failed']);
    } elseif (count($evaporated['removed']) > 0) {
        $_SESSION['gallery_flash'] = 'Skin activated. Inactive skins were removed; their saved settings were retained.';
    }

    // Keep site_mode in lockstep with the activated skin. Each skin declares the
    // mode(s) it's built for in its manifest ('modes'). When a skin supports
    // exactly ONE mode and that differs from the current site_mode, switch the
    // site to it — otherwise a gram skin (The Grid) can sit on a photoblog-mode
    // install and the poster routing / calendar / masthead all behave wrong
    // (the unzucked.ca "solo poster on a Grid site" bug). Multi-mode or
    // mode-agnostic skins are left untouched. Change is surfaced via the flash.
    $_sk_slug  = preg_replace('/[^a-z0-9_\-]/', '', $active_skin);
    $_sk_mpath = __DIR__ . '/skins/' . $_sk_slug . '/manifest.json';
    if (is_file($_sk_mpath)) {
        $_sk_man   = snapsmack_load_manifest($_sk_mpath);
        $_sk_modes = (is_array($_sk_man) && isset($_sk_man['modes']) && is_array($_sk_man['modes']))
                     ? array_values($_sk_man['modes']) : [];
        if (count($_sk_modes) === 1 && in_array($_sk_modes[0], ['photoblog', 'carousel', 'smacktalk'], true)) {
            $_cur_mode = (string)($pdo->query("SELECT setting_val FROM snap_settings WHERE setting_key='site_mode' LIMIT 1")->fetchColumn() ?: 'photoblog');
            if ($_sk_modes[0] !== $_cur_mode && $_cur_mode !== 'smackthemup') {
                $pdo->prepare("INSERT INTO snap_settings (setting_key, setting_val) VALUES ('site_mode', ?) ON DUPLICATE KEY UPDATE setting_val = ?")
                    ->execute([$_sk_modes[0], $_sk_modes[0]]);
                $_mode_labels = ['photoblog' => 'SmackOneOut', 'carousel' => 'GramOfSmack', 'smacktalk' => 'SmackTalk'];
                $_SESSION['gallery_flash'] = 'Site mode switched to ' . ($_mode_labels[$_sk_modes[0]] ?? $_sk_modes[0]) . ' to match this skin.';
            }
        }
    }

    // 4b. Refresh local settings cache for CSS compilation AND form display.
    // Both $all_settings (used by compiler) and $settings (used by form rendering)
    // must reflect the just-saved values. Without this, the form shows stale values
    // after save, and a second save would silently revert changes.
    $all_settings = $pdo->query("SELECT setting_key, setting_val FROM snap_settings")->fetchAll(PDO::FETCH_KEY_PAIR);
    snapsmack_apply_skin_settings($all_settings, $active_skin);
    $settings = $all_settings;

    // 4b-i. Flush the page cache — skin appearance changes must be visible
    // immediately on the front end, not after the next cache TTL expires.
    require_once __DIR__ . '/core/page-cache.php';
    page_cache_purge_all();

    // 4c. Public CSS Compilation.
    require_once __DIR__ . '/core/skin-css-recompile.php';
    $public_css_stamp = snapsmack_public_css_target_stamp($active_skin, $manifest);
    $generated_public = "/* SKIN_START */\n/* SKIN_ID {$public_css_stamp} */\n";

    // Map manifest options to CSS properties or custom payloads.
    foreach ($manifest['options'] as $key => $meta) {
        $val = ($all_settings[$key] ?? '') !== '' ? $all_settings[$key] : ($meta['default'] ?? '');
        $prop = $meta['property'] ?? '';
        if (!empty($meta['omit_if_default']) && in_array($meta['type'] ?? '', ['color', 'colour'], true)
            && strcasecmp((string)$val, (string)($meta['default'] ?? '')) === 0) continue;

        // Skip options with no CSS property — handled by PHP (e.g. bevel style, wood grain)
        if ($prop === '') {
            continue;
        }

        // Skip options with no resolved value (empty default, nothing in DB).
        // This lets manifest options that target CSS variables use an empty
        // default so the skin's style.css fallback (e.g. var(--page-bg, var(--bg-primary)))
        // remains in control until the admin explicitly sets a value.
        if ($val === '') {
            continue;
        }

        // Skip data-attributes — read by JS engines, not CSS
        if (strpos($prop, 'data-') === 0) {
            continue;
        }

        // Custom properties (custom-framing, custom-cols) — only emit the css block
        if (strpos($prop, 'custom-') === 0) {
            if ($meta['type'] === 'select' && isset($meta['options'][$val]['css'])) {
                $generated_public .= "{$meta['selector']} {$meta['options'][$val]['css']}\n";
            }
            continue;
        }

        if ($meta['type'] === 'select' && isset($meta['options'][$val]['css'])) {
            $generated_public .= "{$meta['selector']} {$meta['options'][$val]['css']}\n";
        } elseif ($prop === 'font-family') {
            // Smart fallback: monospace stack for DotMatrix/mono fonts, sans-serif for others
            $fallback = 'sans-serif';
            if (stripos($val, 'DotMatrix') !== false || stripos($val, 'Mono') !== false
                || stripos($val, 'Courier') !== false || stripos($val, 'Tiny5') !== false
                || stripos($val, 'Anonymous') !== false) {
                $fallback = "'Courier New', monospace";
            }
            $generated_public .= "{$meta['selector']} { font-family: \"{$val}\", {$fallback}; }\n";
            // Companion font-size is optional. Skins with their own responsive
            // typography control can opt out so this generic rem value does not
            // silently override their sizing system.
            if (!empty($meta['selector']) && empty($meta['no_size_slider'])) {
                $sz_key = $key . '_size';
                $sz_val = ($all_settings[$sz_key] ?? '') !== '' ? $all_settings[$sz_key] : ($meta['size']['default'] ?? '1.0');
                $generated_public .= "{$meta['selector']} { font-size: {$sz_val}rem; }\n";
            }
        } elseif ($meta['type'] === 'range' || $meta['type'] === 'number' || $meta['type'] === 'range_numeric') {
            // Use manifest unit if declared; default to px for standard CSS properties,
            // empty for CSS custom properties (unless manifest explicitly sets a unit).
            if (isset($meta['unit'])) {
                $unit = $meta['unit'];
            } else {
                $unit = (substr($prop, 0, 2) === '--') ? '' : 'px';
            }
            // Handle comma-separated properties (e.g. 'padding-left, padding-right')
            $props = array_map('trim', explode(',', $prop));
            $declarations = [];
            foreach ($props as $p) {
                $declarations[] = "{$p}: {$val}{$unit}";
            }
            $generated_public .= "{$meta['selector']} { " . implode('; ', $declarations) . "; }\n";
        } else {
            // Same split for generic properties
            $props = array_map('trim', explode(',', $prop));
            $declarations = [];
            foreach ($props as $p) {
                $declarations[] = "{$p}: {$val}";
            }
            $generated_public .= "{$meta['selector']} { " . implode('; ', $declarations) . "; }\n";
        }
    }

    // Process Engine-specific CSS variables (e.g. Glitch Engine).
    foreach ($resolved_engines as $engine_key => $engine) {
        if (!empty($engine['controls'])) {
            $generated_public .= "/* ENGINE: {$engine_key} */\n";
            foreach ($engine['controls'] as $ctrl_key => $ctrl) {
                $val  = ($all_settings[$ctrl_key] ?? '') !== '' ? $all_settings[$ctrl_key] : ($ctrl['default'] ?? '');

                if ($engine_key === 'smack-glitch') {
                    if ($ctrl_key === 'glitch_enabled') {
                        $generated_public .= ".post-image { --glitch-enabled: {$val}; }\n";
                    } elseif ($ctrl_key === 'glitch_intensity') {
                        $generated_public .= ".post-image { --glitch-intensity: {$val}px; }\n";
                    } elseif ($ctrl_key === 'glitch_speed') {
                        $generated_public .= ".post-image { --glitch-ms: {$val}ms; }\n";
                    }
                }
            }
        }
    }

    $generated_public .= "/* SKIN_END */";

    // Surgical Update: Replace only the SKIN block within the public CSS blob.
    $existing_blob  = $all_settings['custom_css_public'] ?? '';
    $skin_pattern   = '/\/\* SKIN_START \*\/.*?\/\* SKIN_END \*\//s';
    $final_public   = preg_match($skin_pattern, $existing_blob)
        ? preg_replace($skin_pattern, $generated_public, $existing_blob)
        : $generated_public . "\n\n" . trim($existing_blob);

    $pdo->prepare("REPLACE INTO snap_settings (setting_key, setting_val) VALUES ('custom_css_public', ?)")
        ->execute([$final_public]);

    // 4d. ENGINE HANDSHAKE: Build the script injection block.
    $v         = time();
    $injection = '';

    // 4d-i. Google Font CDN links for any active font-family selections
    $google_catalog = $global_inventory['fonts'] ?? [];
    if (!empty($google_catalog)) {
        $google_needed = [];
        foreach ($manifest['options'] as $opt_key => $opt_meta) {
            if (($opt_meta['property'] ?? '') === 'font-family' || !empty($opt_meta['is_font'])) {
                $active_val = ($all_settings[$opt_key] ?? '') !== '' ? $all_settings[$opt_key] : ($opt_meta['default'] ?? '');
                if ($active_val !== '' && isset($google_catalog[$active_val])) {
                    $google_needed[$active_val] = true;
                }
            }
        }
        if (!empty($google_needed)) {
            $families = [];
            foreach (array_keys($google_needed) as $fam) {
                $families[] = str_replace(' ', '+', $fam) . ':wght@400;700';
            }
            $gf_url = 'https://fonts.googleapis.com/css2?' . implode('&', array_map(fn($f) => "family={$f}", $families)) . '&display=swap';
            $injection .= '<link rel="stylesheet" href="' . htmlspecialchars($gf_url) . '">' . "\n";
        }
    }

    // 4d-ii. Engine scripts are loaded by skin-footer.php at runtime via
    //        the manifest require_scripts[] list. They must NOT be duplicated
    //        here — only the Google Font CDN link belongs in the injection blob.

    $pdo->prepare("REPLACE INTO snap_settings (setting_key, setting_val) VALUES ('footer_injection_scripts', ?)")
        ->execute([$injection]);

    // 4e. Admin Styling: Injected from manifest if defined.
    if (isset($manifest['admin_styling'])) {
        $generated_admin = "/* SKIN_START */\n" . trim($manifest['admin_styling']) . "\n/* SKIN_END */";
        $pdo->prepare("INSERT INTO snap_settings (setting_key, setting_val) VALUES ('custom_css_admin', ?) ON DUPLICATE KEY UPDATE setting_val = ?")
            ->execute([$generated_admin, $generated_admin]);
    }

    // 4f. Asset sync — fetch any fonts or JS engines missing from disk.
    // Runs silently; result appended to flash if anything was fetched or failed.
    require_once 'core/asset-sync.php';
    $sync_msg = asset_sync_run();
    if ($sync_msg !== null) {
        $_SESSION['gallery_flash'] = 'Assets: ' . $sync_msg;
    }

    header("Location: smack-skin.php?s={$active_skin}&msg=updated");
    exit;
}

$page_title = "SKIN ADMIN";
include 'core/admin-header.php';
?>
<link rel="stylesheet" href="assets/css/smack-skin-gallery.css?v=<?php echo SNAPSMACK_VERSION_SHORT; ?>">
<?php
include 'core/sidebar.php';

// --- LOCAL FONT @FONT-FACE DECLARATIONS ---
// Needed so font previews and dropdown option styles render local TTF fonts.
$global_inventory = include 'core/manifest-inventory.php';
$local_fonts = $global_inventory['local_fonts'] ?? [];
if (!empty($local_fonts)) {
    echo '<style id="snapsmack-admin-local-fonts">' . "\n";
    foreach ($local_fonts as $family => $font) {
        $file_url = BASE_URL . ltrim($font['file'], '/');
        $format   = $font['format'] ?? 'truetype';
        $weight   = $font['weight'] ?? 'normal';
        $style    = $font['style'] ?? 'normal';
        echo "@font-face { font-family: '{$family}'; src: url('{$file_url}') format('{$format}'); font-weight: {$weight}; font-style: {$style}; font-display: swap; }\n";
    }
    echo '</style>' . "\n";
}

// --- GOOGLE FONT PREVIEWS ---
// Load all Google Fonts from the inventory so they render in the font picker
// dropdown options. Single CDN request, admin-only page — no performance concern.
$google_families = $global_inventory['fonts'] ?? [];
if (!empty($google_families)) {
    $gf_parts = [];
    foreach (array_keys($google_families) as $fam) {
        $gf_parts[] = 'family=' . str_replace(' ', '+', $fam) . ':wght@400;700';
    }
    $gf_url = 'https://fonts.googleapis.com/css2?' . implode('&', $gf_parts) . '&display=swap';
    echo '<link rel="stylesheet" href="' . htmlspecialchars($gf_url) . '">' . "\n";
}
?>

<style>
.lens-input-wrapper.is-dormant {
    opacity: 0.3;
    filter: grayscale(1);
    transition: opacity 0.18s ease, filter 0.18s ease;
}
.lens-input-wrapper.is-dormant select,
.lens-input-wrapper.is-dormant input,
.lens-input-wrapper.is-dormant button { cursor: not-allowed; }
/* --- SKIN PAGE: TAB NAVIGATION --- */
.skin-tabs {
    display: flex;
    gap: 0;
    margin-bottom: 24px;
    border-bottom: 1px solid rgba(128,128,128,0.3);
}
.skin-tab {
    padding: 10px 24px;
    font-size: 0.8rem;
    font-weight: 700;
    letter-spacing: 2px;
    text-transform: uppercase;
    color: inherit;
    opacity: 0.5;
    text-decoration: none;
    border-bottom: 2px solid transparent;
    transition: color 0.2s, border-color 0.2s, opacity 0.2s;
}
.skin-tab:hover { opacity: 0.75; }
.skin-tab.active {
    opacity: 1;
    font-weight: 900;
    border-bottom-color: currentColor;
}

/* --- GALLERY: Skin cards grid --- */
.gallery-grid {
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(320px, 1fr));
    gap: 20px;
    margin-top: 20px;
}
.skin-card {
    background: rgba(128,128,128,0.06);
    border: 1px solid rgba(128,128,128,0.25);
    border-radius: 4px;
    overflow: hidden;
    display: flex;
    flex-direction: column;
    transition: border-color 0.2s;
}
.skin-card:hover {
    border-color: rgba(128,128,128,0.5);
}
.skin-card-screenshot {
    width: 100%;
    aspect-ratio: 16 / 9;
    background: rgba(128,128,128,0.08);
    display: flex;
    align-items: center;
    justify-content: center;
    overflow: hidden;
    position: relative;
}
.skin-card-screenshot img {
    width: 100%;
    height: 100%;
    object-fit: contain;
    display: none;
}
.skin-card-screenshot img.ss-active { display: block; }
.skin-card-screenshot .no-preview {
    opacity: 0.35;
    font-size: 0.75rem;
    text-transform: uppercase;
    letter-spacing: 2px;
}
.ss-dots {
    position: absolute;
    bottom: 6px;
    left: 50%;
    transform: translateX(-50%);
    display: flex;
    gap: 5px;
    z-index: 2;
}
.ss-dot {
    width: 7px; height: 7px;
    border-radius: 50%;
    background: rgba(255,255,255,0.4);
    border: 1px solid rgba(0,0,0,0.3);
    cursor: pointer;
    transition: background .15s;
}
.ss-dot.active { background: rgba(255,255,255,0.9); }
.ss-nav {
    position: absolute;
    top: 0; bottom: 0;
    width: 30px;
    display: flex;
    align-items: center;
    justify-content: center;
    cursor: pointer;
    opacity: 0;
    transition: opacity .15s;
    z-index: 2;
    font-size: 18px;
    color: #fff;
    text-shadow: 0 1px 3px rgba(0,0,0,0.6);
    user-select: none;
}
.skin-card-screenshot:hover .ss-nav { opacity: 1; }
.ss-nav-prev { left: 0; }
.ss-nav-next { right: 0; }
.ss-label {
    position: absolute;
    top: 6px; left: 8px;
    font-size: 0.55rem;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: 1px;
    background: rgba(0,0,0,0.55);
    color: #fff;
    padding: 2px 6px;
    border-radius: 3px;
    z-index: 2;
    display: none;
}
.skin-card-screenshot:hover .ss-label { display: block; }
.skin-card-body {
    padding: 16px;
    flex: 1;
    display: flex;
    flex-direction: column;
}
.skin-card-header {
    display: flex;
    justify-content: space-between;
    align-items: flex-start;
    margin-bottom: 8px;
}
.skin-card-name {
    font-size: 0.95rem;
    font-weight: 700;
    color: inherit;
    text-transform: uppercase;
    letter-spacing: 1px;
}
.skin-card-version {
    font-size: 0.7rem;
    opacity: 0.5;
    font-family: monospace;
}
.skin-card-desc {
    font-size: 0.8rem;
    opacity: 0.6;
    line-height: 1.5;
    margin-bottom: 12px;
    flex: 1;
}
.skin-card-meta {
    font-size: 0.7rem;
    opacity: 0.4;
    margin-bottom: 12px;
}
.skin-card-features {
    display: flex;
    gap: 6px;
    flex-wrap: wrap;
    margin-bottom: 12px;
}
.feature-tag {
    font-size: 0.65rem;
    padding: 2px 8px;
    border-radius: 3px;
    text-transform: uppercase;
    letter-spacing: 1px;
    font-weight: 600;
}
.feature-tag.wall    { background: rgba(128,128,128,0.1); color: inherit; opacity: 0.7; border: 1px solid rgba(128,128,128,0.3); }
.feature-tag.no-wall { background: rgba(128,128,128,0.06); color: inherit; opacity: 0.5; border: 1px solid rgba(128,128,128,0.2); }
.feature-tag.layout  { background: rgba(128,128,128,0.1); color: inherit; opacity: 0.7; border: 1px solid rgba(128,128,128,0.3); }

/* --- STATUS BADGES --- */
.status-badge {
    display: inline-block;
    font-size: 0.6rem;
    font-weight: 700;
    letter-spacing: 1px;
    text-transform: uppercase;
    padding: 2px 8px;
    border-radius: 3px;
}
.status-badge.stable     { background: rgba(128,128,128,0.1); color: inherit; opacity: 0.8; border: 1px solid rgba(128,128,128,0.3); }
.status-badge.beta       { background: rgba(128,128,128,0.08); color: inherit; opacity: 0.65; border: 1px solid rgba(128,128,128,0.25); }
.status-badge.development { background: rgba(128,128,128,0.06); color: inherit; opacity: 0.5; border: 1px solid rgba(128,128,128,0.2); }

/* Installed badge */
.installed-badge {
    display: inline-block;
    font-size: 0.6rem;
    font-weight: 700;
    letter-spacing: 1px;
    text-transform: uppercase;
    padding: 2px 8px;
    border-radius: 3px;
    background: rgba(128,128,128,0.1);
    color: inherit;
    opacity: 0.7;
    border: 1px solid rgba(128,128,128,0.3);
}
.active-badge {
    background: rgba(128,128,128,0.15);
    opacity: 0.9;
    font-weight: 900;
    border: 1px solid rgba(128,128,128,0.4);
}

/* --- GALLERY BUTTONS --- */
.skin-card-actions {
    display: flex;
    gap: 8px;
    margin-top: auto;
}
.skin-card-actions form { margin: 0; }
.gallery-btn {
    display: inline-block;
    padding: 6px 14px;
    font-size: 0.7rem;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: 1px;
    border: none;
    border-radius: 3px;
    cursor: pointer;
    transition: opacity 0.2s;
}
.gallery-btn:hover { opacity: 0.8; }
.gallery-btn.install  { background: rgba(128,128,128,0.25); color: inherit; font-weight: 900; }
.gallery-btn.update   { background: rgba(128,128,128,0.2); color: inherit; }
.gallery-btn.remove   { background: rgba(128,128,128,0.08); color: inherit; opacity: 0.5; border: 1px solid rgba(128,128,128,0.2); }
.gallery-btn.reinstall { background: rgba(128,128,128,0.18); color: inherit; border: 1px solid rgba(128,128,128,0.45); }
.gallery-btn.disabled {
    background: rgba(128,128,128,0.05);
    color: inherit;
    opacity: 0.3;
    cursor: not-allowed;
    border: 1px solid rgba(128,128,128,0.15);
}

/* --- GALLERY ERROR/SUCCESS --- */
.gallery-alert {
    padding: 10px 16px;
    margin-bottom: 16px;
    border-radius: 3px;
    font-size: 0.8rem;
}
.gallery-alert.success { background: rgba(128,128,128,0.1); color: inherit; border: 1px solid rgba(128,128,128,0.3); }
.gallery-alert.error   { background: rgba(128,128,128,0.06); color: inherit; opacity: 0.8; border: 1px solid rgba(128,128,128,0.2); }

/* --- REGISTRY INFO --- */
.registry-info {
    font-size: 0.75rem;
    color: #555;
    margin-bottom: 16px;
}
.registry-info a { text-decoration: underline; color: #e8a020; opacity: 1; font-weight: 600; }
.skin-upload-form { margin-top: 16px; }
.skin-upload-fields {
    display: grid;
    grid-template-columns: minmax(0, 1fr) minmax(180px, 0.45fr) minmax(150px, 0.3fr);
    gap: 14px;
    align-items: end;
}
.skin-upload-confirm { display: block; margin: 12px 0; }
@media (max-width: 760px) {
    .skin-upload-fields { grid-template-columns: 1fr; }
}
</style>

<div class="main">
    <div class="header-row">
        <h2>SKIN ADMIN</h2>
    </div>

    <!-- ============================================================
         TAB NAVIGATION
         ============================================================ -->
    <div class="skin-tabs">
        <a href="smack-skin.php?tab=customize&s=<?php echo urlencode($target_skin); ?>"
           class="skin-tab <?php echo ($active_tab === 'customize') ? 'active' : ''; ?>">
            CUSTOMIZE
        </a>
        <a href="smack-skin.php?tab=mobile"
           class="skin-tab <?php echo ($active_tab === 'mobile') ? 'active' : ''; ?>">
            MOBILE
        </a>
        <a href="smack-skin.php?tab=gallery"
           class="skin-tab <?php echo ($active_tab === 'gallery') ? 'active' : ''; ?>">
            GALLERY
        </a>
    </div>

<?php if ($active_tab === 'customize'): ?>
    <!-- ============================================================
         TAB 1: CUSTOMIZE (existing skin customization UI)
         ============================================================ -->

    <div class="box appearance-controller">
        <div class="skin-meta-wrap">
            <div class="theme-title-display">
                <?php echo strtoupper(htmlspecialchars($manifest['name'])); ?>
                <span class="theme-version-tag">v<?php echo htmlspecialchars($manifest['version']); ?></span>
                <?php if (!empty($manifest['status'])): ?>
                    <span class="status-badge <?php echo htmlspecialchars($manifest['status']); ?>">
                        <?php echo strtoupper(htmlspecialchars($manifest['status'])); ?>
                    </span>
                <?php endif; ?>
            </div>
            <p class="skin-desc-text"><?php echo htmlspecialchars($manifest['description']); ?></p>
            <div class="dim">
                BY <?php echo strtoupper(htmlspecialchars($manifest['author'])); ?>
                <?php if (!empty($manifest['support'])): ?>
                    | <a href="mailto:<?php echo htmlspecialchars($manifest['support']); ?>" class="support-link">SUPPORT</a>
                <?php endif; ?>
            </div>
        </div>
        <div class="skin-selector-wrap">
            <form method="GET">
                <input type="hidden" name="tab" value="customize">
                <label>SKIN SELECTOR</label>
                <select name="s" onchange="this.form.submit()">
                    <?php foreach ($available_skins as $slug => $name): ?>
                        <option value="<?php echo $slug; ?>" <?php echo ($target_skin == $slug) ? 'selected' : ''; ?>>
                            <?php echo strtoupper($name); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </form>
        </div>
    </div>

    <?php if (!empty($gallery_msg)): ?>
        <div class="alert" role="alert"><?php echo htmlspecialchars($gallery_msg, ENT_QUOTES, 'UTF-8'); ?></div>
    <?php elseif (isset($_GET['msg'])): ?>
        <div class="alert alert-success">> SKIN ARCHITECTURE CALIBRATED</div>
    <?php endif; ?>

    <?php if (!empty($gallery_err)): ?>
        <div class="gallery-alert error" role="alert">> <?php echo htmlspecialchars($gallery_err, ENT_QUOTES, 'UTF-8'); ?></div>
    <?php endif; ?>

    <?php
    // SS-1038. Tell the owner BEFORE they touch a control, not after they
    // press Save. Without this the refusal arrived as "that skin cannot be
    // activated" on a skin that is plainly working on the public page, with
    // no statement of what was wrong and nothing to press. Sean, on TRUE
    // GRIT: "can't change the font on true grit."
    //
    // This is a read, every page load, of the same function the save path
    // gates on -- not a cached flag -- so the notice cannot disagree with the
    // refusal it is explaining.
    $_skin_provenance_reason = null;
    $_skin_provenance_ok = skin_registry_verify_installed_provenance($pdo, (string)$target_skin, $_skin_provenance_reason);
    ?>
    <?php
    // A missing asset is read on every load, not only after a save. The
    // banner that told Sean a font was "not in remote repo" appeared once,
    // in a flash message, after pressing Save -- so the state that explains
    // a wrong-looking page was only visible at the moment he happened to
    // save, and said nothing about what to do next.
    require_once __DIR__ . '/core/asset-sync.php';
    $_missing_assets = function_exists('asset_sync_check_all') ? asset_sync_check_all() : [];
    ?>
    <?php if (!empty($_missing_assets)): ?>
        <div class="gallery-alert error" role="alert">
            <p><strong>THIS SITE IS MISSING <?php echo count($_missing_assets); ?> FILE<?php echo count($_missing_assets) === 1 ? '' : 'S'; ?> A SKIN NEEDS.</strong>
               A font that is not on the site cannot be served, so the page falls back to a default face
               whatever the font setting says.</p>
            <ul>
            <?php foreach (array_slice($_missing_assets, 0, 12) as $_m): ?>
                <li><?php echo htmlspecialchars(basename((string)($_m['rel_path'] ?? '')), ENT_QUOTES, 'UTF-8'); ?></li>
            <?php endforeach; ?>
            </ul>
            <p>The site keeps a copy of the remote asset list for an hour, so a file registered on
               Smack Central in the last hour will not be found yet. This checks again now.</p>
            <form method="POST">
                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token'] ?? '', ENT_QUOTES, 'UTF-8'); ?>">
                <input type="hidden" name="gallery_action" value="refetch_assets">
                <button type="submit" class="gallery-btn update">FETCH MISSING ASSETS NOW</button>
            </form>
        </div>
    <?php endif; ?>

    <?php if (!$_skin_provenance_ok): ?>
        <div class="gallery-alert error" role="alert">
            <p><strong>NO SETTING ON THIS SKIN WILL SAVE.</strong>
               <?php echo htmlspecialchars(strtoupper((string)$target_skin), ENT_QUOTES, 'UTF-8'); ?>
               has no signed-package integrity record on this site, so every setting, upload, mode
               and active-skin change for it is refused before it is written.</p>
            <p>What is wrong: <?php echo htmlspecialchars((string)$_skin_provenance_reason, ENT_QUOTES, 'UTF-8'); ?>.</p>
            <p>The skin itself is fine on the public page. What is missing is this site's record of
               which exact signed package it came from, which is what lets a changed file be noticed.
               Recovery reinstalls that package from the registry and writes the record. Your saved
               choices for this skin are not stored in the skin's files and are not touched.</p>
            <form method="POST">
                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token'] ?? '', ENT_QUOTES, 'UTF-8'); ?>">
                <input type="hidden" name="gallery_action" value="recover_provenance">
                <input type="hidden" name="skin_slug" value="<?php echo htmlspecialchars((string)$target_skin, ENT_QUOTES, 'UTF-8'); ?>">
                <button type="submit" class="gallery-btn update">RECOVER THE INTEGRITY RECORD</button>
            </form>
        </div>
    <?php endif; ?>

    <form method="POST" enctype="multipart/form-data">
        <!-- The save intent belongs to the form, not the submit button. Browser,
             keyboard and assisted-control submissions do not all serialize the
             submitter; gating persistence on the button name made valid option
             changes silently reload their previous values. -->
        <input type="hidden" name="save_skin_settings" value="1">
        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token'] ?? ''); ?>">
        <input type="hidden" name="active_skin_target" value="<?php echo $target_skin; ?>">

        <div id="smack-skin-config-wrap">

            <?php
            // --- UNIVERSAL PROFILE AVATAR (every skin, any install mode) ---
            // Stored scoped as "<skin>__skin_avatar"; the generic image-upload
            // handler saves it without needing a manifest entry. Photogram (mobile)
            // inherits the active desktop skin's avatar from this key. Rendered for
            // every skin EXCEPT ones that already declare their own skin_avatar
            // option (e.g. The Grid), to avoid a duplicate control.
            if (!isset($manifest['options']['skin_avatar'])):
                $_av_val = $settings[$target_skin . '__skin_avatar'] ?? '';
                $_av_url = $_av_val ? BASE_URL . ltrim($_av_val, '/') : '';
            ?>
            <div class="box">
                <h3>PROFILE AVATAR</h3>
                <div class="dash-grid">
                    <div class="lens-input-wrapper">
                        <input type="hidden" name="skin_opt[skin_avatar]" value="<?php echo htmlspecialchars($_av_val); ?>">
                        <?php if ($_av_url): ?>
                        <div class="mb-8">
                            <img src="<?php echo htmlspecialchars($_av_url); ?>" class="avatar-72">
                        </div>
                        <?php endif; ?>
                        <div class="file-upload-wrapper" onclick="document.getElementById('skinimg-skin_avatar').click()">
                            <div class="file-custom-btn">UPLOAD</div>
                            <div class="file-name-display" id="skinimg-name-skin_avatar"><?php echo $_av_val ? 'CURRENT' : 'SELECT FILE'; ?></div>
                        </div>
                        <input type="file" id="skinimg-skin_avatar" name="skin_img_opt[skin_avatar]"
                               accept="image/jpeg,image/png,image/webp,image/gif" class="quota-skin-n01"
                               onchange="document.getElementById('skinimg-name-skin_avatar').innerText = (this.files[0] ? this.files[0].name : 'SELECT FILE')">
                        <p class="dim field-hint mt-4">SQUARE IMAGE. PROFILE AVATAR &mdash; ALSO USED BY THE PHOTOGRAM MOBILE VIEW.</p>
                    </div>
                </div>
            </div>
            <?php endif; ?>

            <?php
            // --- COLOUR VARIANT: Only if manifest declares variants ---
            if (!empty($manifest['variants'])):
                $current_variant = $settings['active_skin_variant'] ?? ($manifest['default_variant'] ?? array_key_first($manifest['variants']));
            ?>
            <div class="box">
                <h3>COLOUR VARIANT</h3>
                <div class="dash-grid">
                    <div class="lens-input-wrapper">
                        <label>SKIN PALETTE</label>
                        <select name="active_skin_variant">
                            <?php foreach ($manifest['variants'] as $v_key => $v_label): ?>
                                <option value="<?php echo htmlspecialchars($v_key); ?>" <?php echo ($current_variant === $v_key) ? 'selected' : ''; ?>>
                                    <?php echo strtoupper(htmlspecialchars($v_label)); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                        <p class="dim field-hint">COLOUR PALETTE FOR THE ACTIVE SKIN. GEOMETRY AND LAYOUT ARE UNCHANGED.</p>
                    </div>
                </div>
            </div>
            <?php endif; ?>

            <?php
            // --- SKIN OPTIONS: Grouped by manifest sections ---
            $sec = [];
            foreach ($manifest['options'] as $k => $o) {
                if (($o['admin_page'] ?? 'skin') !== 'skin') continue; // handled by another admin page
                $sec[$o['section'] ?? 'GENERAL'][] = ['key' => $k, 'meta' => $o];
            }
            foreach ($sec as $title => $opts):
            ?>
                <div class="box">
                    <h3><?php echo $title; ?></h3>
                    <div class="dash-grid">
                    <?php foreach ($opts as $item):
                        $k   = $item['key'];
                        $o   = $item['meta'];
                        if ($o['type'] === 'spacer') { echo '<div class="lens-input-wrapper"></div>'; continue; }
                        $val = ($settings[$k] ?? '') !== '' ? $settings[$k] : ($o['default'] ?? '');
                        if ($k === 'archive_layout') {
                            $val = $settings[$target_skin . '__archive_layout'] ?? '';
                        }
                        $inherits_archive_columns = false;
                        if (!empty($o['archive_appearance_fallback'])) {
                            $scoped_key = $target_skin . '__' . $k;
                            $legacy_key = $target_skin . '__' . ($o['migrated_from'] ?? $k);
                            $inherits_archive_columns = !isset($settings[$scoped_key]) && !isset($settings[$legacy_key]);
                            if ($inherits_archive_columns) {
                                $val = (string)snapsmack_clamp_skin_option($target_skin, $k, $archive_columns_default !== false ? $archive_columns_default : $o['default']);
                            }
                        }
                        // Context-sensitive controls: a manifest 'show_when' =>
                        // ['<other_key>' => '<value>'] hides this wrapper unless that
                        // control currently equals the value (toggled live by the
                        // script below). Reusable across all skins.
                        $show_attr = '';
                        if (!empty($o['show_when']) && is_array($o['show_when'])) {
                            $sw_key = (string) array_key_first($o['show_when']);
                            $sw_val = (string) $o['show_when'][$sw_key];
                            $show_attr = ' data-show-when="' . htmlspecialchars($sw_key)
                                       . '" data-show-eq="' . htmlspecialchars($sw_val) . '"';
                        }
                        $enable_attr = '';
                        if (!empty($o['enable_when']) && is_array($o['enable_when'])) {
                            $ew_key = (string) array_key_first($o['enable_when']);
                            $ew_raw = $o['enable_when'][$ew_key];
                            $ew_vals = is_array($ew_raw) ? array_map('strval', $ew_raw) : [(string) $ew_raw];
                            $enable_attr = ' data-enable-when="' . htmlspecialchars($ew_key)
                                         . '" data-enable-values="' . htmlspecialchars(json_encode(array_values($ew_vals))) . '"';
                        }
                        ?>
                        <div class="lens-input-wrapper"<?php echo $show_attr . $enable_attr; ?>>
                            <label><?php echo strtoupper($o['label']); ?></label>
                            <?php if ($o['type'] === 'color' && !empty($o['is_greyscale'])): ?>
                                <?php
                                $grey_swatches = ['#000000','#2a2a2a','#555555','#808080','#aaaaaa','#d4d4d4','#ffffff'];
                                $grey_safe     = htmlspecialchars($val ?: '#808080');
                                ?>
                                <div class="grey-picker-container">
                                    <input type="hidden" name="skin_opt[<?php echo $k; ?>]"
                                           id="gp-<?php echo $k; ?>"
                                           value="<?php echo $grey_safe; ?>">
                                    <div class="grey-swatches">
                                        <?php foreach ($grey_swatches as $sw): ?>
                                        <button type="button"
                                                class="grey-swatch <?php echo strtolower($val) === strtolower($sw) ? 'selected' : ''; ?>"
                                                style="background:<?php echo $sw; ?>;"
                                                data-val="<?php echo $sw; ?>"
                                                data-target="gp-<?php echo $k; ?>"
                                                title="<?php echo strtoupper($sw); ?>"
                                                onclick="(function(b){
                                                    var inp=document.getElementById(b.dataset.target);
                                                    inp.value=b.dataset.val;
                                                    b.closest('.grey-swatches').querySelectorAll('.grey-swatch').forEach(function(s){s.classList.remove('selected');});
                                                    b.classList.add('selected');
                                                })(this)">
                                        </button>
                                        <?php endforeach; ?>
                                    </div>
                                    <span class="hex-display skin-s01"><?php echo strtoupper($grey_safe); ?></span>
                                </div>
                            <?php elseif ($o['type'] === 'color'): ?>
                                <div class="color-picker-container">
                                    <input type="color" name="skin_opt[<?php echo $k; ?>]" value="<?php echo htmlspecialchars($val); ?>">
                                    <span class="hex-display"><?php echo strtoupper(htmlspecialchars($val)); ?></span>
                                    <?php if (!empty($o['omit_if_default']) || !empty($o['reset_to_default'])): ?>
                                    <button type="button" class="btn-secondary" data-default="<?php echo htmlspecialchars($o['default'] ?? '#000000', ENT_QUOTES); ?>" onclick="var c=this.parentElement;c.querySelector('input').value=this.dataset.default;c.querySelector('.hex-display').textContent=this.dataset.default.toUpperCase();">Use skin default</button>
                                    <?php endif; ?>
                                </div>
                            <?php elseif ($o['type'] === 'range'):
                                $display_unit = snapsmack_slider_unit($o);
                            ?>
                                <?php if ($inherits_archive_columns): ?>
                                    <input type="hidden" name="inherited_archive_columns[<?php echo htmlspecialchars($k); ?>]" value="<?php echo htmlspecialchars($val); ?>">
                                <?php endif; ?>
                                <div class="range-wrapper">
                                    <input type="range" name="skin_opt[<?php echo $k; ?>]"
                                        min="<?php echo $o['min']; ?>" max="<?php echo $o['max']; ?>"
                                        step="<?php echo $o['step'] ?? '1'; ?>"
                                        value="<?php echo htmlspecialchars($val); ?>"
                                        data-unit="<?php echo htmlspecialchars($display_unit[0]); ?>" data-unit-one="<?php echo htmlspecialchars($display_unit[1]); ?>"
                                        oninput="this.nextElementSibling.innerText = this.value + (this.value === '1' ? this.dataset.unitOne : this.dataset.unit)">
                                    <span class="active-val"><?php echo strtoupper(htmlspecialchars($val)); ?><?php echo htmlspecialchars($display_unit[(string)$val === '1' ? 1 : 0]); ?></span>
                                </div>
                            <?php elseif ($o['type'] === 'range_numeric'):
                                $rn_unit      = $o['unit'] ?? strtolower(trim(snapsmack_slider_unit($o)[0]));
                                $rn_slider_id = 'rns-' . $k;
                                $rn_num_id    = 'rnn-' . $k;
                                $rn_val       = (int)$val;
                            ?>
                                <div class="range-numeric-wrapper quota-skin-s01">
                                    <input type="range" id="<?php echo $rn_slider_id; ?>"
                                        min="<?php echo (int)$o['min']; ?>"
                                        max="<?php echo (int)$o['max']; ?>"
                                        step="<?php echo $o['step'] ?? '1'; ?>"
                                        value="<?php echo $rn_val; ?>"
                                        class="quota-skin-n02"
                                        oninput="document.getElementById('<?php echo $rn_num_id; ?>').value=this.value">
                                    <input type="number" id="<?php echo $rn_num_id; ?>" name="skin_opt[<?php echo $k; ?>]"
                                        min="<?php echo (int)$o['min']; ?>"
                                        max="<?php echo (int)$o['max']; ?>"
                                        step="<?php echo $o['step'] ?? '1'; ?>"
                                        value="<?php echo $rn_val; ?>"
                                        class="quota-skin-n03"
                                        oninput="document.getElementById('<?php echo $rn_slider_id; ?>').value=this.value">
                                    <span class="skin-s02"><?php echo htmlspecialchars($rn_unit); ?></span>
                                </div>
                            <?php elseif ($o['type'] === 'select'): ?>
                                <?php $is_font = (($o['property'] ?? '') === 'font-family') || !empty($o['is_font']); ?>
                                <select name="skin_opt[<?php echo $k; ?>]"
                                    <?php if ($is_font): ?>data-font-preview="1"<?php endif; ?>>
                                    <?php if ($k === 'archive_layout'): ?>
                                        <option value="" <?php echo $val === '' ? 'selected' : ''; ?>>Use site default</option>
                                    <?php endif; ?>
                                    <?php if (($k !== 'archive_layout' || $val !== '') && !array_key_exists((string)$val, $o['options'])): ?>
                                        <option value="<?php echo htmlspecialchars((string)$val); ?>" selected>
                                            <?php echo htmlspecialchars((string)$val); ?> (skin default)
                                        </option>
                                    <?php endif; ?>
                                    <?php foreach ($o['options'] as $sv => $sl): ?>
                                        <option value="<?php echo $sv; ?>"
                                            <?php echo ($val == $sv) ? 'selected' : ''; ?>
                                            <?php if ($is_font): ?>style="font-family: '<?php echo $sv; ?>', sans-serif;"<?php endif; ?>>
                                            <?php echo is_array($sl) ? $sl['label'] : $sl; ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                                <?php if ($is_font): ?>
                                    <div class="font-preview skin-s03">
                                        <span class="font-preview-text" style="font-family: '<?php echo htmlspecialchars($val); ?>', sans-serif; font-size:18px; letter-spacing:0.5px;">
                                            <?php echo htmlspecialchars($val); ?>
                                        </span>
                                        <span style="display:block; font-family: '<?php echo htmlspecialchars($val); ?>', sans-serif; font-size:13px; opacity:0.5; margin-top:4px;" class="font-preview-text">
                                            The quick brown fox jumps over the lazy dog
                                        </span>
                                    </div>
                                    <?php if (empty($o['no_size_slider'])): ?>
                                    <?php
                                        $sz_key  = $o['sz_key_override'] ?? ($k . '_size');
                                        $sz      = $o['size'] ?? [];
                                        $sz_unit = strtoupper($sz['unit'] ?? 'REM');
                                        $sz_val  = ($settings[$sz_key] ?? '') !== '' ? $settings[$sz_key] : ($sz['default'] ?? '1.0');
                                    ?>
                                    <div class="mt-12">
                                        <label class="quota-skin-n04">Font Size (<?php echo strtolower($sz_unit); ?>)</label>
                                        <div class="range-wrapper">
                                            <input type="range" name="skin_opt[<?php echo $sz_key; ?>]"
                                                min="<?php echo $sz['min'] ?? '0.7'; ?>"
                                                max="<?php echo $sz['max'] ?? '2.0'; ?>"
                                                step="<?php echo $sz['step'] ?? '0.05'; ?>"
                                                value="<?php echo htmlspecialchars($sz_val); ?>"
                                                oninput="this.nextElementSibling.innerText = this.value + '<?php echo $sz_unit; ?>'">
                                            <span class="active-val"><?php echo htmlspecialchars($sz_val); ?><?php echo $sz_unit; ?></span>
                                        </div>
                                    </div>
                                    <?php endif; ?>
                                <?php endif; ?>
                            <?php elseif ($o['type'] === 'image'): ?>
                                <?php
                                /* Existing path preserved via hidden input.
                                   If a file is uploaded the POST handler above overwrites it in DB. */
                                $img_preview_url = $val ? BASE_URL . ltrim($val, '/') : '';
                                $img_accept      = $o['accept'] ?? 'image/jpeg,image/png,image/webp,image/gif';
                                ?>
                                <?php
                                /* SS-1528 item 1. An owner who had already
                                   uploaded their logo to the media library had
                                   no way to use it here: this control could
                                   only UPLOAD, so the same file had to be
                                   uploaded a second time. The picker it needs
                                   already exists and smack-asset-picker.js is
                                   already loaded on this page -- the type:
                                   'asset' control below has used it all along.
                                   So this is a wiring job, not a new control:
                                   the hidden input gains an id and a preview
                                   target, which is all ssOpenAssetPicker's
                                   'field' mode needs.

                                   UPLOAD is untouched and still wins, because
                                   the POST handler overwrites this value when a
                                   file actually arrives. */
                                $img_input_id   = 'skinimgval-' . preg_replace('/[^a-z0-9_-]/i', '', $k);
                                $img_preview_id = $img_input_id . '-preview';
                                ?>
                                <input type="hidden"
                                       id="<?php echo htmlspecialchars($img_input_id); ?>"
                                       name="skin_opt[<?php echo $k; ?>]"
                                       value="<?php echo htmlspecialchars($val); ?>"
                                       data-preview-target="<?php echo htmlspecialchars($img_preview_id); ?>">
                                <?php /* The preview is sized by .skin-image-preview img rather than a
                                         class on the tag, because the picker replaces this div's
                                         innerHTML with a BARE <img> -- so a class here would be lost
                                         and the chosen image would render unstyled at full size. One
                                         rule covers the image that was already there and the one just
                                         picked, which is the point: they must look the same. */ ?>
                                <div id="<?php echo htmlspecialchars($img_preview_id); ?>" class="skin-image-preview mb-8">
                                    <?php if ($img_preview_url): ?>
                                    <img src="<?php echo htmlspecialchars($img_preview_url); ?>" alt="">
                                    <?php endif; ?>
                                </div>
                                <button type="button" class="btn-secondary mb-8"
                                        onclick="window.ssOpenAssetPicker('field',document.getElementById('<?php echo htmlspecialchars($img_input_id); ?>'))">
                                    CHOOSE FROM MEDIA LIBRARY
                                </button>
                                <div class="file-upload-wrapper" onclick="document.getElementById('skinimg-<?php echo $k; ?>').click()">
                                    <div class="file-custom-btn">UPLOAD</div>
                                    <div class="file-name-display" id="skinimg-name-<?php echo $k; ?>"><?php echo $val ? 'CURRENT' : 'SELECT FILE'; ?></div>
                                </div>
                                <input type="file" id="skinimg-<?php echo $k; ?>" name="skin_img_opt[<?php echo $k; ?>]"
                                       accept="<?php echo htmlspecialchars($img_accept); ?>"
                                       class="d-none"
                                       onchange="document.getElementById('skinimg-name-<?php echo $k; ?>').innerText = (this.files[0] ? this.files[0].name : 'SELECT FILE')">
                            <?php elseif ($o['type'] === 'asset'): ?>
                                <?php
                                $asset_input_id = 'skinasset-' . preg_replace('/[^a-z0-9_-]/i', '', $k);
                                $asset_preview_id = $asset_input_id . '-preview';
                                $asset_preview_url = $val ? BASE_URL . ltrim($val, '/') : '';
                                ?>
                                <input type="hidden"
                                       id="<?php echo htmlspecialchars($asset_input_id); ?>"
                                       name="skin_opt[<?php echo htmlspecialchars($k); ?>]"
                                       value="<?php echo htmlspecialchars($val); ?>"
                                       data-preview-target="<?php echo htmlspecialchars($asset_preview_id); ?>">
                                <div id="<?php echo htmlspecialchars($asset_preview_id); ?>" class="skin-asset-preview mb-8">
                                    <?php if ($asset_preview_url): ?>
                                    <img src="<?php echo htmlspecialchars($asset_preview_url); ?>" alt="">
                                    <?php else: ?>
                                    <span class="dim">AN IMAGE WILL BE CHOSEN FROM YOUR LIBRARY ON FIRST USE.</span>
                                    <?php endif; ?>
                                </div>
                                <button type="button" class="btn-smack"
                                        onclick="window.ssOpenAssetPicker('field',document.getElementById('<?php echo htmlspecialchars($asset_input_id); ?>'))">
                                    SELECT FROM LIBRARY
                                </button>
                                <button type="button" class="btn-smack"
                                        onclick="(function(i,p){i.value='';p.innerHTML='<span class=&quot;dim&quot;>AN IMAGE WILL BE CHOSEN FROM YOUR LIBRARY ON FIRST USE.</span>';})(document.getElementById('<?php echo htmlspecialchars($asset_input_id); ?>'),document.getElementById('<?php echo htmlspecialchars($asset_preview_id); ?>'))">
                                    USE AUTOMATIC
                                </button>
                            <?php elseif ($o['type'] === 'textarea'): ?>
                                <?php // SS-1781: multi-line owner text (e.g. TURDPRESS jokes, one per line). ?>
                                <textarea name="skin_opt[<?php echo htmlspecialchars($k); ?>]" rows="<?php echo max(3, min(20, (int)($o['rows'] ?? 8))); ?>"><?php echo htmlspecialchars((string)$val); ?></textarea>
                            <?php else: ?>
                                <input type="text" name="skin_opt[<?php echo $k; ?>]" value="<?php echo htmlspecialchars($val); ?>">
                            <?php endif; ?>
                            <?php if (!empty($o['hint'])): // SS-2019: every kind of control, not only images and text boxes ?>
                                <p class="dim field-hint mt-4"><?php echo htmlspecialchars(strtoupper($o['hint'])); ?></p>
                            <?php endif; ?>
                        </div>
                    <?php endforeach; ?>
                    </div>
                </div>
            <?php endforeach; ?>

            <script>
            /* Context-sensitive skin controls: show a [data-show-when] wrapper only
               while the named control equals data-show-eq, and hide a whole section
               box when all of its conditional controls are hidden. Reusable across
               skins (e.g. a skin's conditional per-mode controls). */
            (function () {
                function applyShowWhen() {
                    document.querySelectorAll('[data-show-when]').forEach(function (el) {
                        var key  = el.getAttribute('data-show-when');
                        var eq   = el.getAttribute('data-show-eq');
                        var ctrl = document.querySelector('[name="skin_opt[' + key + ']"]');
                        if (!ctrl) return;
                        el.style.display = (String(ctrl.value) === eq) ? '' : 'none';
                    });
                    document.querySelectorAll('.box').forEach(function (box) {
                        if (!box.querySelector('[data-show-when]')) return; // only auto-manage conditional boxes
                        var wraps = box.querySelectorAll('.lens-input-wrapper');
                        var anyVisible = Array.prototype.some.call(wraps, function (w) {
                            return w.style.display !== 'none';
                        });
                        box.style.display = anyVisible ? '' : 'none';
                    });
                    document.querySelectorAll('[data-enable-when]').forEach(function (el) {
                        var key  = el.getAttribute('data-enable-when');
                        var values;
                        try { values = JSON.parse(el.getAttribute('data-enable-values') || '[]'); }
                        catch (ignore) { values = []; }
                        var ctrl = document.querySelector('[name="skin_opt[' + key + ']"]');
                        if (!ctrl) return;
                        var enabled = values.indexOf(String(ctrl.value)) !== -1;
                        el.classList.toggle('is-dormant', !enabled);
                        el.setAttribute('aria-disabled', enabled ? 'false' : 'true');
                        el.querySelectorAll('input, select, textarea, button').forEach(function (field) {
                            field.disabled = !enabled;
                        });
                    });
                }
                document.addEventListener('change', function (e) {
                    if (e.target && e.target.name && e.target.name.indexOf('skin_opt[') === 0) applyShowWhen();
                });
                if (document.readyState !== 'loading') applyShowWhen();
                else document.addEventListener('DOMContentLoaded', applyShowWhen);
            })();
            </script>

            <?php
            // --- ENGINE CONTROLS: One box per engine that exposes settings ---
            // Engines with admin_page=>'archive' are rendered on smack-appearance-archive.php instead.
            foreach ($resolved_engines as $engine_key => $engine):
                if (empty($engine['has_settings']) || empty($engine['controls'])) continue;
                if (($engine['admin_page'] ?? 'skin') !== 'skin') continue;
                // A skin may need the carousel runtime without exposing landing-
                // gallery cosmetics that do not apply to its one-image post modal.
                if ($engine_key === 'smack-slider' && manifest_hides($manifest, 'carousel_cosmetics')) continue;
                $engine_label = strtoupper($engine['label'] ?? $engine_key);
            ?>
            <div class="box">
                <h3><?php echo htmlspecialchars($engine_label); ?> SETTINGS</h3>
                <div class="dash-grid">
                <?php foreach ($engine['controls'] as $k => $o):
                    $val = ($settings[$k] ?? '') !== '' ? $settings[$k] : ($o['default'] ?? '');
                ?>
                    <div class="lens-input-wrapper">
                        <label><?php echo strtoupper(htmlspecialchars($o['label'] ?? $k)); ?></label>
                        <?php if (($o['type'] ?? '') === 'range'):
                            $step = $o['step'] ?? '1';
                            $display_unit = snapsmack_slider_unit($o);
                        ?>
                            <div class="range-wrapper">
                                <input type="range" name="skin_opt[<?php echo htmlspecialchars($k); ?>]"
                                    min="<?php echo htmlspecialchars($o['min'] ?? 0); ?>"
                                    max="<?php echo htmlspecialchars($o['max'] ?? 100); ?>"
                                    step="<?php echo htmlspecialchars($step); ?>"
                                    value="<?php echo htmlspecialchars($val); ?>"
                                    data-unit="<?php echo htmlspecialchars($display_unit[0]); ?>" data-unit-one="<?php echo htmlspecialchars($display_unit[1]); ?>"
                                    oninput="this.nextElementSibling.innerText = this.value + (this.value === '1' ? this.dataset.unitOne : this.dataset.unit)">
                                <span class="active-val"><?php echo htmlspecialchars($val); ?><?php echo htmlspecialchars($display_unit[(string)$val === '1' ? 1 : 0]); ?></span>
                            </div>
                        <?php elseif (($o['type'] ?? '') === 'select'): ?>
                            <select name="skin_opt[<?php echo htmlspecialchars($k); ?>]">
                                <?php foreach (($o['options'] ?? []) as $opt_val => $opt_label): ?>
                                    <option value="<?php echo htmlspecialchars($opt_val); ?>" <?php echo ($val == $opt_val) ? 'selected' : ''; ?>>
                                        <?php echo strtoupper(htmlspecialchars($opt_label)); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        <?php else: ?>
                            <input type="text" name="skin_opt[<?php echo htmlspecialchars($k); ?>]" value="<?php echo htmlspecialchars($val); ?>">
                        <?php endif; ?>
                    </div>
                <?php endforeach; ?>
                </div>
            </div>
            <?php endforeach; ?>

        </div>

        <div class="form-action-row">
            <button type="submit" class="master-update-btn">SAVE SKIN SPECIFIC CALIBRATION</button>
        </div>
    </form>

    <?php if (($target_skin ?? '') === 'parade'): ?>
    <!-- PARADE — reset the animated-background tuning (waving flag) to the
         manifest defaults. Keeps the chosen mode, palette, colours, glow, nav. -->
    <form method="post" action="smack-skin.php?s=parade" class="mt-12"
          onsubmit="return confirm('Reset PARADE Flag settings to their defaults?\n\nYour background mode, flag palette, colours, glow and nav settings are kept.');">
        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token'] ?? ''); ?>">
        <input type="hidden" name="active_skin_target" value="parade">
        <button type="submit" name="reset_pa_bg" class="master-update-btn">RESET FLAG TO DEFAULTS</button>
    </form>
    <?php endif; ?>

    <?php if (($target_skin ?? '') === 'instant-camera'): ?>
    <!-- INSTANT CAMERA — measure a custom aspect ratio from one sample image
         (getimagesize → exact W:H). Own multipart form (forms can't nest);
         posts to the ic_aspect_detect handler above. -->
    <div class="box">
        <h3>MEASURE ASPECT RATIO</h3>
        <p class="dim field-hint">Using a faux or digital instant-film format that's a touch off-spec (e.g. VNTG)? Upload <strong>one</strong> sample image — the exact width:height ratio is read straight from its pixels and saved as your Custom format. Instant, no AI, no cost. For the standard formats above, just pick one.</p>
        <form method="POST" enctype="multipart/form-data" id="ic-aspect-form">
            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token'] ?? ''); ?>">
            <div class="dash-grid">
                <div class="lens-input-wrapper">
                    <label>SAMPLE IMAGE</label>
                    <input type="file" id="ic-scan-input" name="ic_scan" accept="image/jpeg,image/png,image/webp">
                    <div id="ic-scan-preview" class="quota-skin-n05"></div>
                    <div id="ic-scan-progress" class="quota-skin-q01 d-none">
                        <div id="ic-scan-bar" class="skin-s04"></div>
                    </div>
                </div>
            </div>
            <div class="form-action-row">
                <button type="submit" name="ic_aspect_detect" class="master-update-btn">MEASURE ASPECT RATIO</button>
            </div>
        </form>
        <script src="<?php echo BASE_URL; ?>assets/js/ss-engine-scan-upload.js?v=<?php echo SNAPSMACK_VERSION_SHORT; ?>"></script>
    </div>
    <?php endif; ?>

<?php elseif ($active_tab === 'mobile'): ?>
    <!-- ============================================================
         TAB 3: MOBILE (mobile-only skins — auto-served to phones,
         hidden from the gallery, configured here)
         ============================================================ -->
    <?php
    // Enumerate every mobile-only skin (manifest features.mobile_only === true).
    // Photogram today; Telegram + others appear automatically when installed.
    $mobile_skins = [];
    foreach (glob('skins/*', GLOB_ONLYDIR) as $_md) {
        $_ms = basename($_md);
        if (!is_file($_md . '/manifest.json')) continue;
        $_mm = snapsmack_load_manifest($_md . '/manifest.json');
        if (is_array($_mm) && !empty($_mm['features']['mobile_only'])) {
            $mobile_skins[$_ms] = $_mm['name'] ?? ucfirst($_ms);
        }
    }
    ?>
    <div class="box">
        <h3>MOBILE SKINS</h3>
        <?php /* The old sentence promised that these skins are served
        automatically on phones. Hidden from the gallery is true; the serving
        is not. NOTHING IN THE SERVING PATH READS features.mobile_only -- the
        phone skin is a constant, with one hard-coded exception for text-mode
        sites -- so a skin that declares itself a phone skin is accepted,
        listed here, and never served. Two skins declare it today and they
        happen to be the two the constant names, so the promise and the
        reality agreed by coincidence and nobody noticed. SS-1090 carries the
        repair; until it lands this box says what actually happens. */ ?>
        <p class="dim field-hint">MOBILE-ONLY SKINS ARE HIDDEN FROM THE GALLERY AND CONFIGURED HERE. A PHONE VISITOR IS SERVED THE PHONE SKIN THIS INSTALL WAS BUILT WITH -- INSTALLING ANOTHER ONE DOES NOT MAKE IT THE PHONE SKIN, AND THAT CHOICE IS NOT YET YOURS TO CHANGE. SET EACH ONE'S PROFILE AVATAR HERE.</p>
    </div>
    <?php if (empty($mobile_skins)): ?>
        <div class="box"><p class="dim">No mobile-only skins are installed.</p></div>
    <?php else: foreach ($mobile_skins as $_ms => $_mname):
        $_mav     = $settings[$_ms . '__skin_avatar'] ?? '';
        $_mav_url = $_mav ? BASE_URL . ltrim($_mav, '/') : '';
    ?>
        <div class="box">
            <h3><?php echo strtoupper(htmlspecialchars($_mname)); ?></h3>
            <form method="POST" enctype="multipart/form-data">
                <input type="hidden" name="mobile_skin_slug" value="<?php echo htmlspecialchars($_ms); ?>">
                <div class="dash-grid">
                    <div class="lens-input-wrapper">
                        <label>PROFILE AVATAR</label>
                        <?php if ($_mav_url): ?>
                        <div class="mb-8">
                            <img src="<?php echo htmlspecialchars($_mav_url); ?>" class="avatar-72">
                        </div>
                        <?php endif; ?>
                        <div class="file-upload-wrapper" onclick="document.getElementById('mob-av-<?php echo $_ms; ?>').click()">
                            <div class="file-custom-btn">UPLOAD</div>
                            <div class="file-name-display" id="mob-av-name-<?php echo $_ms; ?>"><?php echo $_mav ? 'CURRENT' : 'SELECT FILE'; ?></div>
                        </div>
                        <input type="file" id="mob-av-<?php echo $_ms; ?>" name="mobile_avatar"
                               accept="image/jpeg,image/png,image/webp,image/gif" class="quota-skin-n18"
                               onchange="document.getElementById('mob-av-name-<?php echo $_ms; ?>').innerText = (this.files[0] ? this.files[0].name : 'SELECT FILE')">
                        <p class="dim field-hint mt-4">SQUARE IMAGE. SHOWN AT THE TOP OF THE FEED AND PROFILE.</p>
                    </div>
                </div>
                <button type="submit" name="save_mobile_avatar" class="master-update-btn">SAVE <?php echo strtoupper(htmlspecialchars($_mname)); ?> AVATAR</button>
            </form>
        </div>
    <?php endforeach; endif; ?>

<?php elseif ($active_tab === 'gallery'): ?>
    <!-- ============================================================
         TAB 2: GALLERY (browse, install, update, remove skins)
         ============================================================ -->

    <?php if (!empty($gallery_msg)): ?>
        <div class="gallery-alert success">> <?php echo htmlspecialchars($gallery_msg); ?></div>
    <?php endif; ?>
    <?php if (!empty($gallery_err)): ?>
        <div class="gallery-alert error">> <?php echo htmlspecialchars($gallery_err); ?></div>
    <?php endif; ?>

    <?php
    // ── Screenshot discovery helper ────────────────────────────────────
    // Returns array of ['file'=>absolute_url, 'label'=>'Archive'|etc.]
    // for all screenshot-*.png files in a skin directory.
    // Uses SKINS_DIR (absolute filesystem path) for reliable file_exists checks
    // regardless of PHP's working directory. Returns BASE_URL-prefixed URLs so
    // links work in subdirectory installs.
    // Falls back to screenshot.png for legacy skins with a single shot.
    function skin_screenshots(string $slug): array {
        $abs_dir = SKINS_DIR . '/' . $slug;   // absolute path for file_exists
        $url_dir = BASE_URL . "skins/{$slug}"; // absolute URL for img src
        require_once __DIR__ . '/core/skin-screenshots.php';
        $shots = [];
        foreach (snapsmack_skin_screenshot_shots($abs_dir) as $s) {
            $shots[] = ['file' => "{$url_dir}/{$s['name']}", 'label' => $s['label']];
        }
        return $shots;
    }

    // Renders the screenshot carousel HTML for a skin card.
    // $remote_screenshots: array of ['src'=>url, 'label'=>label] from the registry,
    //   used as fallback when the skin is not locally installed.
    // $remote_screenshot:  single URL string, legacy fallback (used when $remote_screenshots absent).
    function render_skin_screenshots(string $slug, string $skin_name, ?string $remote_screenshot = null, array $remote_screenshots = []): void {
        $shots = skin_screenshots($slug);
        if (!empty($shots)): ?>
            <?php foreach ($shots as $i => $s): ?>
                <img src="<?php echo htmlspecialchars($s['file']); ?>"
                     alt="<?php echo htmlspecialchars($skin_name . ' — ' . $s['label']); ?>"
                     class="<?php echo $i === 0 ? 'ss-active' : ''; ?>"
                     data-label="<?php echo htmlspecialchars($s['label']); ?>"
                     loading="lazy"
                     onerror="this.style.display='none';">
            <?php endforeach; ?>
            <?php if (count($shots) > 1): ?>
                <span class="ss-label"><?php echo htmlspecialchars($shots[0]['label']); ?></span>
                <span class="ss-nav ss-nav-prev" onclick="ssNav(this,-1)">&lsaquo;</span>
                <span class="ss-nav ss-nav-next" onclick="ssNav(this,1)">&rsaquo;</span>
                <span class="ss-dots">
                    <?php foreach ($shots as $i => $s): ?>
                        <span class="ss-dot<?php echo $i === 0 ? ' active' : ''; ?>" onclick="ssGo(this,<?php echo $i; ?>)"></span>
                    <?php endforeach; ?>
                </span>
            <?php endif; ?>
        <?php elseif (!empty($remote_screenshots)): ?>
            <?php foreach ($remote_screenshots as $i => $s): ?>
                <img src="<?php echo htmlspecialchars($s['src']); ?>"
                     alt="<?php echo htmlspecialchars($skin_name . ' — ' . $s['label']); ?>"
                     class="<?php echo $i === 0 ? 'ss-active' : ''; ?>"
                     data-label="<?php echo htmlspecialchars($s['label']); ?>"
                     loading="lazy"
                     onerror="this.style.display='none'; this.parentElement.querySelector('.no-preview') && (this.parentElement.querySelector('.no-preview').style.display='block');">
            <?php endforeach; ?>
            <?php if (count($remote_screenshots) > 1): ?>
                <span class="ss-label"><?php echo htmlspecialchars($remote_screenshots[0]['label']); ?></span>
                <span class="ss-nav ss-nav-prev" onclick="ssNav(this,-1)">&lsaquo;</span>
                <span class="ss-nav ss-nav-next" onclick="ssNav(this,1)">&rsaquo;</span>
                <span class="ss-dots">
                    <?php foreach ($remote_screenshots as $i => $s): ?>
                        <span class="ss-dot<?php echo $i === 0 ? ' active' : ''; ?>" onclick="ssGo(this,<?php echo $i; ?>)"></span>
                    <?php endforeach; ?>
                </span>
            <?php endif; ?>
        <?php elseif ($remote_screenshot): ?>
            <img src="<?php echo htmlspecialchars($remote_screenshot); ?>"
                 alt="<?php echo htmlspecialchars($skin_name); ?>"
                 class="ss-active"
                 loading="lazy"
                 onerror="this.style.display='none'; this.nextElementSibling.style.display='block';">
            <span class="no-preview d-none">PREVIEW UNAVAILABLE</span>
        <?php else: ?>
            <span class="no-preview">NO PREVIEW</span>
        <?php endif;
    }

    ?>
    <?php // Direct skin-package UPLOAD UI removed 2026-08-09 (security). Skins
          // are installed only from the signed registry below, or enter via git.
          // See CHANGELOG.

    // Fetch registry and local skin data
    // This site's own feed: stable, plus the dev feed on a dev-track site.
    // Shown as every URL that was read. The gallery used the built-in address
    // before, and still ignores a custom skin_registry_url (PM 20473).
    $feed_settings = skin_registry_site_feed_settings($pdo);
    $is_dev_track  = ($feed_settings['update_track'] === 'dev');
    $registry_url  = implode(' + ', skin_registry_feed_urls(
        $feed_settings['update_track'], $feed_settings['skin_registry_url'], false));
    // FRESH. The cards rendered below carry the download URL and signature
    // that the install buttons post back, so this is not a display read --
    // whatever is rendered here is what gets installed. The ten-minute
    // session cache is for public page loads, and this is an admin screen
    // the owner opens immediately after publishing a package. Serving him a
    // cached registry here installs the previous package and says it worked,
    // which is the single-site half of SS-1023.
    $registry     = skin_registry_fetch_for_site($pdo, true);
    $local_skins  = skin_registry_local();

    // Service skins (features.fedistructure_only) belong to a FEDISTRUCTURE
    // product and carry its identity — they are filtered out here, ONCE, rather
    // than at each of the four places below that render a card. One filter
    // cannot be half-applied; four can.
    if (isset($registry['skins']) && is_array($registry['skins'])) {
        $registry['skins'] = snapsmack_skins_for_distribution($registry['skins']);
    }
    $local_skins = snapsmack_skins_for_distribution($local_skins);

    if (isset($registry['error'])):
    ?>
        <div class="box">
            <h3>SKIN REGISTRY</h3>
            <div class="gallery-alert error">> <?php echo htmlspecialchars($registry['error']); ?></div>
            <p class="dim mt-10">
                REGISTRY URL: <span class="dim"><?php echo htmlspecialchars($registry_url); ?></span>
            </p>

            <!-- Fallback: show locally installed skins only -->
            <h3 class="mt-24">INSTALLED SKINS</h3>
            <div class="gallery-grid">
                <?php foreach ($local_skins as $slug => $skin):
                    // Mobile skin is auto-assigned — never user-selectable or visible
                    if (defined('SNAPSMACK_MOBILE_SKIN') && SNAPSMACK_MOBILE_SKIN !== '' && $slug === SNAPSMACK_MOBILE_SKIN) continue;
                    // Mobile-only skins (e.g. photogram) are never shown in the gallery
                    if (!empty($skin['features']['mobile_only'])) continue;
                    // Development skins are not shown in the gallery on dev-track sites;
                    // on stable-track sites, already-installed non-stable skins remain visible.
                    if ($is_dev_track && ($skin['status'] ?? 'stable') === 'development') continue;
                    // Mode filter: only show skins matching the site's install mode
                    // (same three-mode rule as the main gallery path above).
                    $skin_carousel  = !empty($skin['features']['carousel']);
                    $skin_smacktalk = in_array('smacktalk', $skin['modes'] ?? []);
                    if ($is_carousel  && !$skin_carousel)  continue;
                    if ($is_smacktalk && !$skin_smacktalk) continue;
                    if (!$is_carousel && !$is_smacktalk && ($skin_carousel || $skin_smacktalk)) continue;
                ?>
                    <div class="skin-card cursor-pointer" tabindex="0" data-skin-details="<?php echo htmlspecialchars($slug, ENT_QUOTES); ?>">
                        <div class="skin-card-screenshot">
                            <?php render_skin_screenshots($slug, $skin['name']); ?>
                        </div>
                        <div class="skin-card-body">
                            <div class="skin-card-header">
                                <span class="skin-card-name"><?php echo htmlspecialchars($skin['name']); ?></span>
                                <span class="skin-card-version">v<?php echo htmlspecialchars($skin['version']); ?></span>
                            </div>
                            <div class="mb-8">
                                <span class="installed-badge <?php echo ($current_db_active === $slug) ? 'active-badge' : ''; ?>">
                                    <?php echo ($current_db_active === $slug) ? 'ACTIVE' : 'INSTALLED'; ?>
                                </span>
                                <span class="status-badge <?php echo htmlspecialchars($skin['status']); ?>">
                                    <?php echo strtoupper($skin['status']); ?>
                                </span>
                            </div>
                            <div class="skin-card-desc"><?php echo htmlspecialchars($skin['description']); ?></div>
                            <div class="skin-card-meta">BY <?php echo strtoupper(htmlspecialchars($skin['author'])); ?></div>
                            <?php if (!$is_dev_track && !skin_registry_is_stable_entry($skin)): ?>
                                <div class="skin-card-meta">No updates until a stable version is published.</div>
                            <?php endif; ?>
                            <?php if ($current_db_active !== $slug && !in_array($slug, $protected_skins, true)): ?>
                                <div class="skin-card-actions">
                                    <form method="POST">
                                        <input type="hidden" name="csrf_token" value="<?php echo $_SESSION['csrf_token']; ?>">
                                        <input type="hidden" name="gallery_action" value="remove">
                                        <input type="hidden" name="skin_slug" value="<?php echo htmlspecialchars($slug); ?>">
                                        <button type="submit" class="gallery-btn remove"
                                                onclick="return confirm('Remove skin \'<?php echo htmlspecialchars($skin['name']); ?>\'? This deletes the skin directory.');">
                                            REMOVE
                                        </button>
                                    </form>
                                </div>
                            <?php endif; ?>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>

    <?php else: ?>
        <?php
        // Registry loaded successfully — compare with local
        $gallery_skins = skin_registry_compare($registry, $local_skins, $feed_settings['update_track']);
        ?>
        <?php if (!empty($registry['notice'])): ?>
        <div class="gallery-alert error">> <?php echo htmlspecialchars((string)$registry['notice']); ?></div>
        <?php endif; ?>
        <div class="registry-info">
            REGISTRY: <?php echo htmlspecialchars($registry_url); ?>
            &nbsp;|&nbsp;
            <?php echo count($gallery_skins); ?> SKIN<?php echo count($gallery_skins) !== 1 ? 'S' : ''; ?> AVAILABLE
            &nbsp;|&nbsp;
            <a href="smack-skin.php?tab=gallery&refresh=1">REFRESH</a>
        </div>

        <?php
        // Handle manual cache refresh
        if (isset($_GET['refresh'])) {
            skin_registry_clear_cache();
            header("Location: smack-skin.php?tab=gallery");
            exit;
        }
        ?>

        <div class="gallery-grid">
            <?php foreach ($gallery_skins as $slug => $skin):
                // Mobile skin is auto-assigned — never user-selectable or visible
                if (defined('SNAPSMACK_MOBILE_SKIN') && SNAPSMACK_MOBILE_SKIN !== '' && $slug === SNAPSMACK_MOBILE_SKIN) continue;
                // Mobile-only skins (e.g. photogram) are never shown in the gallery
                if (!empty($skin['features']['mobile_only'])) continue;
                // Development skins are hidden on dev-track sites; on stable-track sites
                // already-installed non-stable skins remain visible without update nags.
                if ($is_dev_track && ($skin['status'] ?? 'stable') === 'development') continue;
                // Mode filter: only show skins matching the site's install mode.
                // Mirrors the Customize selector — carousel sites see carousel skins;
                // SMACKTALK sites see only skins declaring 'smacktalk' in modes[]
                // (Alfred, the sole SMACKTALK skin); photoblog sees neither.
                // (Registry entries carry modes[] from the Skin Packager.)
                $skin_carousel  = !empty($skin['features']['carousel']);
                $skin_smacktalk = in_array('smacktalk', $skin['modes'] ?? []);
                if ($is_carousel  && !$skin_carousel)  continue;
                if ($is_smacktalk && !$skin_smacktalk) continue;
                if (!$is_carousel && !$is_smacktalk && ($skin_carousel || $skin_smacktalk)) continue;
            ?>
                <div class="skin-card cursor-pointer" tabindex="0" data-skin-details="<?php echo htmlspecialchars($slug, ENT_QUOTES); ?>">
                    <!-- Screenshot(s) -->
                    <div class="skin-card-screenshot">
                        <?php render_skin_screenshots($slug, $skin['name'] ?? $slug, $skin['screenshot'] ?? null, $skin['screenshots'] ?? []); ?>
                    </div>

                    <!-- Body -->
                    <div class="skin-card-body">
                        <div class="skin-card-header">
                            <span class="skin-card-name"><?php echo htmlspecialchars($skin['name'] ?? $slug); ?></span>
                            <span class="skin-card-version">v<?php echo htmlspecialchars($skin['version'] ?? '?'); ?></span>
                        </div>

                        <!-- Status + Installed badges -->
                        <div class="skin-badge-row">
                            <span class="status-badge <?php echo htmlspecialchars($skin['status'] ?? 'stable'); ?>">
                                <?php echo strtoupper($skin['status'] ?? 'STABLE'); ?>
                            </span>
                            <?php if ($skin['installed']): ?>
                                <span class="installed-badge <?php echo ($current_db_active === $slug) ? 'active-badge' : ''; ?>">
                                    <?php echo ($current_db_active === $slug) ? 'ACTIVE' : 'INSTALLED'; ?>
                                </span>
                            <?php endif; ?>
                            <?php if ($skin['update_available']): ?>
                                <span class="status-badge beta">UPDATE: v<?php echo htmlspecialchars($skin['version']); ?></span>
                            <?php endif; ?>
                        </div>

                        <div class="skin-card-desc"><?php echo htmlspecialchars($skin['description'] ?? ''); ?></div>

                        <div class="skin-card-meta">
                            BY <?php echo strtoupper(htmlspecialchars($skin['author'] ?? 'Unknown')); ?>
                            <?php if (!empty($skin['download_size'])): ?>
                                &nbsp;|&nbsp; <?php echo round($skin['download_size'] / 1024); ?>KB
                            <?php endif; ?>
                        </div>

                        <!-- Feature tags -->
                        <?php if (!empty($skin['features'])): ?>
                            <div class="skin-card-features">
                                <?php if (!empty($skin['features']['supports_wall'])): ?>
                                    <span class="feature-tag wall">FLOAT</span>
                                <?php else: ?>
                                    <span class="feature-tag no-wall">NO FLOAT</span>
                                <?php endif; ?>
                                <?php foreach (($skin['features']['archive_layouts'] ?? []) as $layout): ?>
                                    <span class="feature-tag layout"><?php echo strtoupper(htmlspecialchars($layout)); ?></span>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>

                        <!-- Action buttons -->
                        <div class="skin-card-actions">
                            <?php if ($is_dev_track && !empty($skin['stable_offer']) && !empty($skin['dev_offer'])):
                                $stable_offer = $skin['stable_offer'];
                                $dev_offer    = $skin['dev_offer'];
                                $offer_action = $skin['installed'] ? 'update' : 'install';
                            ?>
                                <?php if (!empty($stable_offer['download_url'])): ?>
                                    <form method="POST" class="quota-skin-s02">
                                        <input type="hidden" name="csrf_token" value="<?php echo $_SESSION['csrf_token']; ?>">
                                        <input type="hidden" name="gallery_action" value="<?php echo $offer_action; ?>">
                                        <input type="hidden" name="skin_slug" value="<?php echo htmlspecialchars($slug); ?>">
                                        <input type="hidden" name="download_url" value="<?php echo htmlspecialchars($stable_offer['download_url']); ?>">
                                        <input type="hidden" name="signature" value="<?php echo htmlspecialchars($stable_offer['signature'] ?? ''); ?>">
                                        <button type="submit" class="gallery-btn install">
                                            STABLE v<?php echo strtoupper(htmlspecialchars((string)($stable_offer['version'] ?? '?'))); ?>
                                        </button>
                                    </form>
                                <?php endif; ?>
                                <?php if (!empty($dev_offer['download_url'])): ?>
                                    <form method="POST" class="quota-skin-s02">
                                        <input type="hidden" name="csrf_token" value="<?php echo $_SESSION['csrf_token']; ?>">
                                        <input type="hidden" name="gallery_action" value="<?php echo $offer_action; ?>">
                                        <input type="hidden" name="skin_slug" value="<?php echo htmlspecialchars($slug); ?>">
                                        <input type="hidden" name="download_url" value="<?php echo htmlspecialchars($dev_offer['download_url']); ?>">
                                        <input type="hidden" name="signature" value="<?php echo htmlspecialchars($dev_offer['signature'] ?? ''); ?>">
                                        <button type="submit" class="gallery-btn update">
                                            DEV v<?php echo strtoupper(htmlspecialchars((string)($dev_offer['version'] ?? '?'))); ?>
                                        </button>
                                    </form>
                                <?php endif; ?>
                            <?php elseif ($skin['status'] === 'development'): ?>
                                <!-- Development skins: visible but not installable -->
                                <button class="gallery-btn disabled" disabled title="This skin is under development and cannot be installed yet.">
                                    UNDER DEVELOPMENT
                                </button>

                            <?php elseif ($skin['update_available']): ?>
                                <!-- Update available -->
                                <form method="POST">
                                    <input type="hidden" name="csrf_token" value="<?php echo $_SESSION['csrf_token']; ?>">
                                    <input type="hidden" name="gallery_action" value="update">
                                    <input type="hidden" name="skin_slug" value="<?php echo htmlspecialchars($slug); ?>">
                                    <input type="hidden" name="download_url" value="<?php echo htmlspecialchars($skin['download_url'] ?? ''); ?>">
                                    <input type="hidden" name="signature" value="<?php echo htmlspecialchars($skin['signature'] ?? ''); ?>">
                                    <button type="submit" class="gallery-btn update"
                                            onclick="return confirm('Update \'<?php echo htmlspecialchars($skin['name']); ?>\' from v<?php echo htmlspecialchars($skin['local_version']); ?> to v<?php echo htmlspecialchars($skin['version']); ?>?');">
                                        UPDATE TO v<?php echo strtoupper(htmlspecialchars($skin['version'])); ?>
                                    </button>
                                </form>

                            <?php elseif (!$skin['installed']): ?>
                                <!-- Not installed: offer install -->
                                <?php if (!empty($skin['download_url'])): ?>
                                    <form method="POST">
                                        <input type="hidden" name="csrf_token" value="<?php echo $_SESSION['csrf_token']; ?>">
                                        <input type="hidden" name="gallery_action" value="install">
                                        <input type="hidden" name="skin_slug" value="<?php echo htmlspecialchars($slug); ?>">
                                        <input type="hidden" name="download_url" value="<?php echo htmlspecialchars($skin['download_url']); ?>">
                                        <input type="hidden" name="signature" value="<?php echo htmlspecialchars($skin['signature'] ?? ''); ?>">
                                        <button type="submit" class="gallery-btn install">INSTALL</button>
                                    </form>
                                <?php else: ?>
                                    <button class="gallery-btn disabled" disabled>NO DOWNLOAD</button>
                                <?php endif; ?>

                            <?php else: ?>
                                <!-- Installed and up to date -->
                                <span class="skin-status-current">
                                    UP TO DATE
                                </span>
                                <?php if (!empty($skin['download_url'])): ?>
                                <form method="POST" class="quota-skin-s02">
                                    <input type="hidden" name="csrf_token" value="<?php echo $_SESSION['csrf_token']; ?>">
                                    <input type="hidden" name="gallery_action" value="install">
                                    <input type="hidden" name="skin_slug" value="<?php echo htmlspecialchars($slug); ?>">
                                    <input type="hidden" name="download_url" value="<?php echo htmlspecialchars($skin['download_url']); ?>">
                                    <input type="hidden" name="signature" value="<?php echo htmlspecialchars($skin['signature'] ?? ''); ?>">
                                    <button type="submit" class="gallery-btn reinstall">REINSTALL</button>
                                </form>
                                <?php else: ?>
                                <button class="gallery-btn reinstall" disabled title="No download URL available">REINSTALL</button>
                                <?php endif; ?>
                            <?php endif; ?>

                            <?php if ($skin['installed'] && $current_db_active !== $slug): ?>
                                <form method="POST" class="quota-skin-s02">
                                    <input type="hidden" name="csrf_token" value="<?php echo $_SESSION['csrf_token']; ?>">
                                    <input type="hidden" name="gallery_action" value="activate">
                                    <input type="hidden" name="skin_slug" value="<?php echo htmlspecialchars($slug); ?>">
                                    <button type="submit" class="gallery-btn activate">ACTIVATE</button>
                                </form>
                            <?php endif; ?>

                            <?php if ($skin['installed'] && $current_db_active !== $slug && !in_array($slug, $protected_skins, true)): ?>
                                <form method="POST">
                                    <input type="hidden" name="csrf_token" value="<?php echo $_SESSION['csrf_token']; ?>">
                                    <input type="hidden" name="gallery_action" value="remove">
                                    <input type="hidden" name="skin_slug" value="<?php echo htmlspecialchars($slug); ?>">
                                    <button type="submit" class="gallery-btn remove"
                                            onclick="return confirm('Remove skin \'<?php echo htmlspecialchars($skin['name']); ?>\'? This deletes the entire skin directory.');">
                                        REMOVE
                                    </button>
                                </form>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            <?php endforeach; ?>

            <?php
            // Show locally installed skins that are NOT in the registry
            // (custom/local-only skins), filtered by site mode
            foreach ($local_skins as $slug => $skin):
                if (isset($gallery_skins[$slug])) continue;
                // Mobile skin is auto-assigned — never user-selectable or visible
                if (defined('SNAPSMACK_MOBILE_SKIN') && SNAPSMACK_MOBILE_SKIN !== '' && $slug === SNAPSMACK_MOBILE_SKIN) continue;
                // Mobile-only skins (e.g. photogram) are never shown in the gallery
                if (!empty($skin['features']['mobile_only'])) continue;
                // Development skins are hidden on dev-track sites; on stable-track sites
                // already-installed non-stable skins remain visible without update nags.
                if ($is_dev_track && ($skin['status'] ?? 'stable') === 'development') continue;
                $skin_carousel = !empty($skin['features']['carousel']);
                if ($skin_carousel !== $is_carousel) continue;
            ?>
                <div class="skin-card cursor-pointer" tabindex="0" data-skin-details="<?php echo htmlspecialchars($slug, ENT_QUOTES); ?>">
                    <div class="skin-card-screenshot">
                        <?php render_skin_screenshots($slug, $skin['name']); ?>
                    </div>
                    <div class="skin-card-body">
                        <div class="skin-card-header">
                            <span class="skin-card-name"><?php echo htmlspecialchars($skin['name']); ?></span>
                            <span class="skin-card-version">v<?php echo htmlspecialchars($skin['version']); ?></span>
                        </div>
                        <div class="skin-badge-row">
                            <span class="status-badge <?php echo htmlspecialchars($skin['status']); ?>">
                                <?php echo strtoupper($skin['status']); ?>
                            </span>
                            <span class="installed-badge <?php echo ($current_db_active === $slug) ? 'active-badge' : ''; ?>">
                                <?php echo ($current_db_active === $slug) ? 'ACTIVE' : 'INSTALLED'; ?>
                            </span>
                            <span class="badge-local-only">LOCAL ONLY</span>
                        </div>
                        <div class="skin-card-desc"><?php echo htmlspecialchars($skin['description']); ?></div>
                        <div class="skin-card-meta">BY <?php echo strtoupper(htmlspecialchars($skin['author'])); ?></div>
                        <?php if (!$is_dev_track && !skin_registry_is_stable_entry($skin)): ?>
                            <div class="skin-card-meta">No updates until a stable version is published.</div>
                        <?php endif; ?>
                        <?php if ($current_db_active !== $slug && !in_array($slug, $protected_skins, true)): ?>
                            <div class="skin-card-actions">
                                <form method="POST">
                                    <input type="hidden" name="csrf_token" value="<?php echo $_SESSION['csrf_token']; ?>">
                                    <input type="hidden" name="gallery_action" value="remove">
                                    <input type="hidden" name="skin_slug" value="<?php echo htmlspecialchars($slug); ?>">
                                    <button type="submit" class="gallery-btn remove"
                                            onclick="return confirm('Remove skin \'<?php echo htmlspecialchars($skin['name']); ?>\'?');">
                                        REMOVE
                                    </button>
                                </form>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>

        <?php
        // ── Cleanup: remove installed skins the mode filter hides ───────────────
        // The gallery above hides skins that don't fit this site's mode (carousel
        // vs photoblog), plus mobile-only and development skins — which ALSO hid
        // their REMOVE button, so an installed skin you can't use here was stuck on
        // disk with no way to delete it through the CMS. List every such on-disk
        // skin so it can be removed. Active skin + the auto-assigned mobile skin +
        // protected skins are never listed.
        $cleanup_skins = [];
        foreach ($local_skins as $slug => $skin) {
            if ($slug === $current_db_active) continue;
            if (defined('SNAPSMACK_MOBILE_SKIN') && SNAPSMACK_MOBILE_SKIN !== '' && $slug === SNAPSMACK_MOBILE_SKIN) continue;
            if (in_array($slug, $protected_skins, true)) continue;
            $carousel = !empty($skin['features']['carousel']);
            $hidden = !empty($skin['features']['mobile_only'])
                   || ($is_dev_track && ($skin['status'] ?? 'stable') === 'development')
                   || ($carousel !== $is_carousel);
            if ($hidden) $cleanup_skins[$slug] = $skin;
        }
        ?>
        <?php if (!empty($cleanup_skins)): ?>
        <div class="skin-s05">
            <h3 class="skin-s06">INSTALLED, BUT NOT USABLE IN THIS MODE</h3>
            <p class="skin-s07">
                These skins are on disk but don't fit this site's current mode (or are mobile-only / development),
                so they're hidden from the gallery above. Remove any you don't need — an idle skin is a live
                <code>manifest.json</code> sitting on disk.
            </p>
            <div class="quota-skin-s03">
            <?php foreach ($cleanup_skins as $slug => $skin): ?>
                <div class="quota-skin-s04">
                    <span class="skin-s08"><?php echo htmlspecialchars($skin['name'] ?? $slug); ?></span>
                    <span class="skin-s09"><?php echo htmlspecialchars($slug); ?> &middot; v<?php echo htmlspecialchars($skin['version'] ?? '?'); ?></span>
                    <form method="POST" class="m-0">
                        <input type="hidden" name="csrf_token" value="<?php echo $_SESSION['csrf_token']; ?>">
                        <input type="hidden" name="gallery_action" value="remove">
                        <input type="hidden" name="skin_slug" value="<?php echo htmlspecialchars($slug); ?>">
                        <button type="submit" class="gallery-btn remove"
                                onclick="return confirm('Remove skin \'<?php echo htmlspecialchars($skin['name'] ?? $slug); ?>\'? This deletes the skin directory.');">
                            REMOVE
                        </button>
                    </form>
                </div>
            <?php endforeach; ?>
            </div>
        </div>
        <?php endif; ?>
    <?php endif; ?>

<?php endif; ?>
</div>

<!-- ============================================================
     SKIN DETAIL MODAL
     ============================================================ -->
<div id="skin-modal-overlay" class="quota-skin-q02 d-none" role="dialog" aria-modal="true" aria-labelledby="sm-name">
    <div id="skin-modal" class="quota-skin-n06">
        <!-- Header -->
        <div id="sm-header" class="quota-skin-n07">
            <div>
                <span id="sm-name" class="quota-skin-n08"></span>
                <span id="sm-version" class="quota-skin-n09"></span>
            </div>
            <button type="button" data-close-skin-details class="quota-skin-n10" aria-label="Close skin details">&times;</button>
        </div>

        <!-- Screenshots side by side -->
        <div id="sm-screenshots" class="quota-skin-n11"></div>

        <!-- Body -->
        <div class="quota-skin-s05">
            <!-- Status badges -->
            <div id="sm-badges" class="quota-skin-n12"></div>

            <!-- Description -->
            <div id="sm-desc" class="quota-skin-n13"></div>

            <!-- Author + Demo -->
            <div id="sm-meta" class="quota-skin-n14"></div>

            <!-- Capabilities grid -->
            <div class="mb-20">
                <div class="quota-skin-n15">CAPABILITIES</div>
                <div id="sm-caps" class="quota-skin-n16"></div>
            </div>

            <!-- Actions -->
            <div id="sm-actions" class="quota-skin-n17">
                <button type="button" id="sm-dismiss" class="skin-gallery-dismiss">CLOSE</button>
            </div>
        </div>
    </div>
</div>

<div id="skin-gallery-lightbox" role="dialog" aria-modal="true" aria-label="Skin screenshot" hidden>
    <button type="button" class="skin-gallery-lightbox-close" aria-label="Close screenshot">
        <img alt="">
    </button>
    <span id="skin-gallery-lightbox-label"></span>
</div>

<?php
// Build a JSON map of all skin data for the modal JS
$modal_skins = [];

// From registry + local comparison
if (isset($gallery_skins)) {
    foreach ($gallery_skins as $slug => $skin) {
        $shots = skin_screenshots($slug);
        $screenshots = [];
        foreach ($shots as $s) {
            $screenshots[] = ['src' => $s['file'], 'label' => $s['label']];
        }
        // Fallback: use registry's screenshots array (multiple) if skin not installed locally
        if (empty($screenshots) && !empty($skin['screenshots'])) {
            $screenshots = $skin['screenshots'];
        }
        // Final fallback: single legacy screenshot URL from registry
        if (empty($screenshots) && !empty($skin['screenshot'])) {
            $screenshots[] = ['src' => $skin['screenshot'], 'label' => 'Preview'];
        }

        // Load features from local manifest if installed
        $features = $skin['features'] ?? [];
        if ($skin['installed'] && skin_manifest_exists($slug)) {
            $m = load_skin_manifest($slug);
            $features = $m['features'] ?? $features;
        }

        $modal_skins[$slug] = [
            'name'        => $skin['name'] ?? $slug,
            'version'     => $skin['version'] ?? '?',
            'author'      => $skin['author'] ?? 'Unknown',
            'description' => $skin['description'] ?? '',
            'status'      => $skin['status'] ?? 'stable',
            'demo_url'    => $skin['demo_url'] ?? '',
            'installed'   => $skin['installed'] ?? false,
            'is_active'   => ($current_db_active === $slug),
            'screenshots' => $screenshots,
            'features'    => $features,
        ];
    }
}

// Add local-only skins not in registry
foreach ($local_skins as $slug => $skin) {
    if (isset($modal_skins[$slug])) continue;
    $shots = skin_screenshots($slug);
    $screenshots = [];
    foreach ($shots as $s) {
        $screenshots[] = ['src' => $s['file'], 'label' => $s['label']];
    }

    $modal_skins[$slug] = [
        'name'        => $skin['name'],
        'version'     => $skin['version'],
        'author'      => $skin['author'],
        'description' => $skin['description'],
        'status'      => $skin['status'],
        'demo_url'    => $skin['demo_url'] ?? '',
        'installed'   => true,
        'is_active'   => ($current_db_active === $slug),
        'screenshots' => $screenshots,
        'features'    => $skin['features'] ?? [],
    ];
}
?>
<script type="application/json" id="skin-modal-data"><?php
echo json_encode($modal_skins, JSON_HEX_TAG | JSON_INVALID_UTF8_SUBSTITUTE);
?></script>
<script src="<?php echo BASE_URL; ?>assets/js/smack-skin-gallery-modal.js?v=<?php echo SNAPSMACK_VERSION_SHORT; ?>"></script>

<?php if ($skin_asset_picker_needed): ?>
<div id="ss-asset-picker-overlay" class="asset-picker-overlay d-none">
    <div class="asset-picker-modal">
        <div class="asset-picker-header">
            <span>SELECT IMAGE FROM LIBRARY</span>
            <button type="button" id="asset-picker-close">&times;</button>
        </div>
        <div class="asset-picker-grid" id="asset-picker-grid"
             data-assets="<?php echo htmlspecialchars(json_encode(array_values($skin_picker_assets)), ENT_QUOTES, 'UTF-8'); ?>"
             data-base-url="<?php echo htmlspecialchars(BASE_URL, ENT_QUOTES, 'UTF-8'); ?>"></div>
        <div id="asset-picker-sc-opts" class="asset-picker-sc-opts d-none">
            <select id="asset-sc-size"><option value="full">Full</option></select>
            <select id="asset-sc-align"><option value="center">Center</option></select>
            <button type="button" id="asset-sc-insert" class="btn-secondary">INSERT</button>
        </div>
    </div>
</div>
<script src="<?php echo BASE_URL; ?>assets/js/smack-asset-picker.js?v=<?php echo SNAPSMACK_VERSION_SHORT; ?>"></script>
<?php endif; ?>

<script src="<?php echo BASE_URL; ?>assets/js/ss-engine-font-preview.js?v=<?php echo SNAPSMACK_VERSION_SHORT; ?>"></script>
<script>
/* ── Skin screenshot carousel ───────────────────────────────────── */
function ssNav(el, dir) {
    var card  = el.closest('.skin-card-screenshot');
    var imgs  = card.querySelectorAll('img');
    var dots  = card.querySelectorAll('.ss-dot');
    var label = card.querySelector('.ss-label');
    if (imgs.length < 2) return;
    var cur = 0;
    imgs.forEach(function(img, i){ if (img.classList.contains('ss-active')) cur = i; });
    var next = (cur + dir + imgs.length) % imgs.length;
    imgs[cur].classList.remove('ss-active');
    imgs[next].classList.add('ss-active');
    dots.forEach(function(d, i){ d.classList.toggle('active', i === next); });
    if (label) label.textContent = imgs[next].dataset.label || '';
}
function ssGo(el, idx) {
    var card  = el.closest('.skin-card-screenshot');
    var imgs  = card.querySelectorAll('img');
    var dots  = card.querySelectorAll('.ss-dot');
    var label = card.querySelector('.ss-label');
    imgs.forEach(function(img, i){ img.classList.toggle('ss-active', i === idx); });
    dots.forEach(function(d, i){ d.classList.toggle('active', i === idx); });
    if (label) label.textContent = imgs[idx].dataset.label || '';
}
</script>
<?php include 'core/admin-footer.php'; ?>
<?php // ===== SNAPSMACK EOF =====
