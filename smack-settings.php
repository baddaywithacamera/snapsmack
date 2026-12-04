<?php
/**
 * SNAPSMACK - Global site configuration
 *
 * Manages site identity, branding, navigation, footer layout, and image processing parameters.
 * Handles logo and favicon uploads, timezone settings, and feature toggles.
 */

/**
 * SNAPSMACK_EOF_HEADER
 *     <?php // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 * Missing or different = truncated/corrupted. Restore before saving.
 */


require_once 'core/auth-smack.php';
require_once 'core/ste-client.php';
require_once 'core/client-ip.php';
require_once 'core/pocket-album-share-control.php';
require_once 'core/texture-catalogue.php';      // public texture catalogue switch
require_once 'core/signature-contract.php';   // this blog's default signature

// Separate POST action: test saved settings without saving the main form.
$brevo_test_flash = (string)($_SESSION['brevo_test_flash'] ?? '');
unset($_SESSION['brevo_test_flash']);
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && isset($_POST['brevo_test'])) {
    smack_require_admin(); // auth-smack already enforces CSRF.
    require_once __DIR__ . '/core/mailer.php';
    $recipient = trim((string)($_POST['brevo_test_recipient'] ?? ''));
    $mail_settings = snapsmack_mail_settings($pdo);
    if (!filter_var($recipient, FILTER_VALIDATE_EMAIL)) {
        $result = 'Enter a valid test recipient email address.';
    } elseif (time() - (int)($_SESSION['brevo_test_last'] ?? 0) < 60) {
        $result = 'Wait one minute before sending another test.';
    } elseif (secret_decrypt(trim($mail_settings['brevo_api_key'] ?? '')) === '') {
        $result = 'No saved Brevo API key. Save communications settings first.';
    } elseif (!function_exists('curl_init')) {
        $result = 'This server needs the PHP cURL extension to contact Brevo.';
    } else {
        $_SESSION['brevo_test_last'] = time();
        $site = (string)($mail_settings['site_url'] ?? BASE_URL);
        $ok = snapsmack_send_mail($recipient, '[SnapSmack mail test] ' . $site,
            "Requested test email from " . $site . "\nSent using this site's saved Brevo configuration.\n",
            ['pdo' => $pdo, 'settings' => $mail_settings, 'brevo_only' => true]);
        $result = $ok
            ? 'Brevo accepted the test for ' . $recipient . '. Check your inbox and Brevo delivery logs; acceptance does not confirm delivery.'
            : 'Brevo did not accept the test. Check the saved API key, verified sender and Brevo logs. No PHP mail fallback was used.';
    }
    $_SESSION['brevo_test_flash'] = $result;
    header('Location: smack-settings.php#brevo-test');
    exit;
}

// SNAPSMACK_AI_GRACE_DAYS is guard-defined in core/ai-provider.php, but this page
// checks the AI helpers via function_exists() and never loads that module — so on
// an updated install (whose protected constants.php predates the constant) the AI
// status block echoed an undefined constant, which is a fatal in PHP 8. That fatal
// halted the render before the SAVE CONFIGURATION button. Define it here too, the
// same guarded way, so the page can never crash on it.
if (!defined('SNAPSMACK_AI_GRACE_DAYS')) define('SNAPSMACK_AI_GRACE_DAYS', 30);

// --- AKISMET KEY TEST (AJAX) ---
if (
    isset($_SERVER['HTTP_X_REQUESTED_WITH']) &&
    $_SERVER['HTTP_X_REQUESTED_WITH'] === 'XMLHttpRequest' &&
    ($_POST['action'] ?? '') === 'akismet_test'
) {
    $key = trim($_POST['key'] ?? '');
    $ok  = false;
    $msg = 'No key provided.';
    if ($key) {
        $site_url = rtrim($settings['site_url'] ?? ('https://' . $_SERVER['HTTP_HOST']), '/');
        $payload  = http_build_query([
            'key'  => $key,
            'blog' => $site_url,
        ]);
        $ch = curl_init('https://rest.akismet.com/1.1/verify-key');
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $payload,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 8,
            CURLOPT_USERAGENT      => 'SnapSmack/' . (defined('SNAPSMACK_VERSION') ? SNAPSMACK_VERSION : '0'),
        ]);
        $body = curl_exec($ch);
        curl_close($ch);
        if (trim($body) === 'valid') {
            $ok  = true;
            $msg = '✓ Valid Akismet key.';
        } elseif (trim($body) === 'invalid') {
            $msg = '✗ Invalid key — check it at akismet.com.';
        } else {
            $msg = '✗ Akismet did not respond — try again.';
        }
    }
    header('Content-Type: application/json');
    echo json_encode(['ok' => $ok, 'message' => $msg]);
    exit;
}

// --- TOOL API KEY ACTIONS --- retired in 0.7.261. The shared tool_api_key is
// gone; per-tool scoped keys are managed on smack-api-keys.php (Admin → API Keys).

// --- SMACKATTACK: REGISTER ACTION ---
// Handled before the main settings save so the new key is in DB before we reload settings.
$ste_msg = '';
$ste_err = '';
if (isset($_POST['ste_action']) && $_POST['ste_action'] === 'register') {
    $site_url = rtrim($settings['site_url'] ?? '', '/');
    if (empty($site_url)) $site_url = 'https://' . rtrim($_SERVER['HTTP_HOST'], '/');
    if (!preg_match('#^https?://#i', $site_url)) $site_url = 'https://' . $site_url;
    $display_name = $settings['site_title'] ?? 'SnapSmack Site';
    $post_count   = (int)($pdo->query("SELECT COUNT(*) FROM snap_images WHERE img_status='published'")->fetchColumn() ?? 0);

    $res = ste_client_register($site_url, $display_name, $post_count);
    if ($res['ok']) {
        $pdo->prepare("INSERT INTO snap_settings (setting_key, setting_val) VALUES ('ste_api_key',?) ON DUPLICATE KEY UPDATE setting_val=VALUES(setting_val)")->execute([$res['api_key']]);
        $pdo->prepare("INSERT INTO snap_settings (setting_key, setting_val) VALUES ('ste_enabled','1') ON DUPLICATE KEY UPDATE setting_val=VALUES(setting_val)")->execute();
        $ste_msg = 'Registered with SMACKATTACK. Ready to roll.';
        // Reload settings to pick up the new key
        $settings = $pdo->query("SELECT setting_key, setting_val FROM snap_settings")->fetchAll(PDO::FETCH_KEY_PAIR);
    } else {
        $ste_err = 'Registration failed: ' . ($res['error'] ?? 'unknown error');
    }
}

// Sync scores now if key exists and a manual sync was requested
if (isset($_POST['ste_action']) && $_POST['ste_action'] === 'sync_now') {
    $key    = $settings['ste_api_key'] ?? '';
    $cursor = $settings['ste_scores_cursor'] ?? '';
    $count  = ste_client_fetch_delta($pdo, $key, $cursor);
    $ste_msg = $count !== false ? "Synced {$count} score update(s) from the network." : 'Sync failed — check your API key and network connection.';
    $settings = $pdo->query("SELECT setting_key, setting_val FROM snap_settings")->fetchAll(PDO::FETCH_KEY_PAIR);
}

// Opt out
if (isset($_POST['ste_action']) && $_POST['ste_action'] === 'optout') {
    $key = $settings['ste_api_key'] ?? '';
    if ($key) _ste_request('POST', 'optout', [], $key);
    $pdo->prepare("INSERT INTO snap_settings (setting_key, setting_val) VALUES ('ste_enabled','0') ON DUPLICATE KEY UPDATE setting_val=VALUES(setting_val)")->execute();
    $pdo->prepare("INSERT INTO snap_settings (setting_key, setting_val) VALUES ('ste_api_key','') ON DUPLICATE KEY UPDATE setting_val=VALUES(setting_val)")->execute();
    $ste_msg = 'Opted out. Your site has been removed from the network.';
    $settings = $pdo->query("SELECT setting_key, setting_val FROM snap_settings")->fetchAll(PDO::FETCH_KEY_PAIR);
}

// --- FORM SUBMISSION HANDLER ---
// Saves all settings via upsert. Logo/favicon uploads moved to Global Vibe.
// --- AI cost responsibility: accept gate (enables AI features site-wide) ---
// Covers existing installs / upgrades that never saw the installer step. AI stays
// hard-off (ai-provider.php refuses) until ai_cost_accepted = '1'.
if (($_POST['action'] ?? '') === 'ai_accept_cost') {
    // Accepting AI cost responsibility is a SIGNING EVENT, not a bare checkbox:
    // it requires step-up auth (password + TOTP) and is recorded auditably.
    // See [[project_ai_responsibility_requires_signing]].
    require_once __DIR__ . '/core/reauth.php';
    $auth = reauth_verify($pdo, (string)($_POST['reauth_password'] ?? ''), (string)($_POST['reauth_totp'] ?? ''));
    if (empty($auth['ok'])) {
        $_SESSION['ai_accept_error']     = $auth['error'] ?? 'Verification failed.';
        $_SESSION['ai_accept_needs_2fa'] = !empty($auth['needs_2fa_enrollment']);
        header('Location: smack-settings.php#ai-key');
        exit;
    }
    // Verified. Enable AI site-wide and write the signed acceptance to the audit log.
    $pdo->prepare("INSERT INTO snap_settings (setting_key, setting_val) VALUES ('ai_cost_accepted', '1') ON DUPLICATE KEY UPDATE setting_val = '1'")->execute();
    // Start the 30-day grace clock (AI lapses after this unless renewed).
    if (function_exists('snap_ai_renew')) snap_ai_renew();
    try {
        // Defensive create (belt-and-suspenders; canonical schema is the real delivery).
        $pdo->exec(
            "CREATE TABLE IF NOT EXISTS snap_ai_acceptance_audit (
                id INT AUTO_INCREMENT PRIMARY KEY,
                user_id INT NULL,
                username VARCHAR(190) NULL,
                action VARCHAR(20) NOT NULL DEFAULT 'accepted',
                ip_address VARCHAR(45) NULL,
                user_agent VARCHAR(512) NULL,
                accepted_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
        );
        $pdo->prepare(
            "INSERT INTO snap_ai_acceptance_audit (user_id, username, action, ip_address, user_agent)
             VALUES (?, ?, 'accepted', ?, ?)"
        )->execute([
            ($_SESSION['user_id'] ?? null) ?: null,
            (string)($_SESSION['username'] ?? ''),
            substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45),
            substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 512),
        ]);
    } catch (PDOException $e) {
        error_log('SnapSmack AI acceptance audit insert failed — ' . $e->getMessage());
    }
    header('Location: smack-settings.php');
    exit;
}

// --- AI grace renewal: re-stamp the 30-day window ---
// Lower-stakes than first-accept (cost was already consented), so a plain
// authenticated POST from the owner in admin is enough. Extends AI for another
// 30 days from now; logs a 'renewed' audit row for parity with acceptance.
if (($_POST['action'] ?? '') === 'ai_renew') {
    if (function_exists('snap_ai_cost_accepted') && snap_ai_cost_accepted() && function_exists('snap_ai_renew')) {
        snap_ai_renew();
        try {
            $pdo->prepare(
                "INSERT INTO snap_ai_acceptance_audit (user_id, username, action, ip_address, user_agent)
                 VALUES (?, ?, 'renewed', ?, ?)"
            )->execute([
                ($_SESSION['user_id'] ?? null) ?: null,
                (string)($_SESSION['username'] ?? ''),
                substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45),
                substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 512),
            ]);
        } catch (PDOException $e) {
            error_log('SnapSmack AI renewal audit insert failed — ' . $e->getMessage());
        }
        $_SESSION['ai_flash'] = 'AI renewed for ' . SNAPSMACK_AI_GRACE_DAYS . ' more days.';
    }
    header('Location: smack-settings.php#ai-key');
    exit;
}

// --- AI spending-cap acknowledgement (from the first-key modal) ---
// Liability: when a per-use AI key is first entered, a modal asks the owner to
// confirm they've set a spend cap. CONFIRM records an ack (never asks again for
// that provider); DEFER snoozes the prompt for 7 days. Per provider.
if (($_POST['action'] ?? '') === 'ai_spendcap') {
    header('Content-Type: application/json');
    $sc_prov   = preg_replace('/[^a-z0-9_]/', '', strtolower((string)($_POST['provider'] ?? '')));
    $sc_choice = (string)($_POST['choice'] ?? '');
    if ($sc_prov === '' || !in_array($sc_prov, ['claude', 'gemini', 'openai', 'deepseek', 'kimi'], true)) {
        echo json_encode(['ok' => false, 'error' => 'bad provider']);
        exit;
    }
    if ($sc_choice === 'confirm') {
        $pdo->prepare("INSERT INTO snap_settings (setting_key, setting_val) VALUES (?, '1') ON DUPLICATE KEY UPDATE setting_val = '1'")
            ->execute(['ai_spendcap_ack_' . $sc_prov]);
    } elseif ($sc_choice === 'defer') {
        $until = (string)(time() + 7 * 86400);
        $pdo->prepare("INSERT INTO snap_settings (setting_key, setting_val) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_val = VALUES(setting_val)")
            ->execute(['ai_spendcap_defer_' . $sc_prov, $until]);
    } else {
        echo json_encode(['ok' => false, 'error' => 'bad choice']);
        exit;
    }
    echo json_encode(['ok' => true]);
    exit;
}

if (isset($_POST['save_settings'])) {
    // Checkboxes that are unchecked send no POST value; default them to '0' before saving.
    $checkbox_keys = ['landing_only', 'ste_enabled'];
    foreach ($checkbox_keys as $ck) {
        if (!isset($_POST['settings'][$ck])) $_POST['settings'][$ck] = '0';
    }

    // Sanitise enum fields before they hit the DB.
    // api_site_scope: off | enforce | require (mutual-auth A1, SECAUDIT 054). Anything else → off.
    if (isset($_POST['settings']['api_site_scope']) && !in_array($_POST['settings']['api_site_scope'], ['off', 'enforce', 'require'], true)) {
        $_POST['settings']['api_site_scope'] = 'off';
    }
    // pocket_album_share: 'on' or 'off', nothing else. This widens what the site
    // hands to OTHER sites, and the loop below stores posted values as they
    // stand, so the clamp is not optional. The gate that reads it lives in the
    // same file as this clamp (core/pocket-album-share-control.php).
    if (isset($_POST['settings'][snap_pocket_album_share_key()])) {
        smack_require_admin();
        $_POST['settings'][snap_pocket_album_share_key()] =
            snap_pocket_album_share_sanitise($_POST['settings'][snap_pocket_album_share_key()]);
    }
    // The blog's default signature, one id per surface. The loop below stores
    // posted values as they stand, so an unclamped value would reach the
    // settings table and then the render path. Blank is a real choice (no blog
    // signature); anything that is not a positive integer becomes blank rather
    // than a number this code invented. Admin only: it changes what appears on
    // every post that inherits.
    foreach (SNAP_SIGNATURE_DEFAULT_KEYS as $sig_default_key) {
        if (!isset($_POST['settings'][$sig_default_key])) { continue; }
        smack_require_admin();
        $_POST['settings'][$sig_default_key] =
            snap_signature_default_ref_sanitise($_POST['settings'][$sig_default_key]);   // SS-1778: keeps "asset:N"
    }
    // Public texture catalogue: only '1' opens it (core/texture-catalogue.php).
    // Admin only: it decides whether this site's catalogue answers without a key.
    if (isset($_POST['settings'][SNAP_TEXTURE_CATALOGUE_PUBLIC_KEY])) {
        smack_require_admin();
        $_POST['settings'][SNAP_TEXTURE_CATALOGUE_PUBLIC_KEY] =
            snap_texture_catalogue_sanitise($_POST['settings'][SNAP_TEXTURE_CATALOGUE_PUBLIC_KEY]);
    }
    // update_track: only 'stable' or 'dev' are valid; anything else silently collapses to 'stable'.
    if (isset($_POST['settings']['update_track']) && !in_array($_POST['settings']['update_track'], ['stable', 'dev'], true)) {
        $_POST['settings']['update_track'] = 'stable';
    }
    // archive_layout: only 'thumbs', 'masonry' or 'none' are valid (same
    // vocabulary as Archive Appearance + archive.php). Legacy square/cropped/
    // croppedwithcalendar collapse to 'thumbs'.
    if (isset($_POST['settings']['archive_layout'])) {
        $_al = $_POST['settings']['archive_layout'];
        if (in_array($_al, ['square', 'cropped', 'croppedwithcalendar'], true)) $_al = 'thumbs';
        if (!in_array($_al, ['thumbs', 'masonry', 'none'], true)) $_al = 'thumbs';
        $_POST['settings']['archive_layout'] = $_al;
        unset($_al);
    }
    // archive_thumb_style: only 'square' or 'cropped' are valid — MUST match the
    // form's option values. The old guard accepted 'natural' (a value nothing
    // sends) and so silently forced every 'cropped' save back to 'square'.
    if (isset($_POST['settings']['archive_thumb_style']) && !in_array($_POST['settings']['archive_thumb_style'], ['square', 'cropped'], true)) {
        $_POST['settings']['archive_thumb_style'] = 'cropped';
    }
    if (isset($_POST['settings']['trusted_proxies'])) {
        $proxy_raw = trim((string)$_POST['settings']['trusted_proxies']);
        $proxy_valid = snap_parse_trusted_proxies($proxy_raw);
        $proxy_parts = array_values(array_filter(array_map('trim', explode(',', $proxy_raw)), fn($v) => $v !== ''));
        if (count($proxy_valid) !== count(array_unique($proxy_parts))) {
            $msg = "Trusted proxies were not saved: use comma-separated IP addresses or CIDR ranges.";
            unset($_POST['settings']['trusted_proxies']);
        } else {
            $_POST['settings']['trusted_proxies'] = implode(',', $proxy_valid);
        }
    }

    // SS-1677: the login address is set ONLY on its own screen, which checks
    // it for collisions and asks for the password and 2FA code first. A
    // crafted POST to this generic form must not change it.
    unset($_POST['settings']['login_slug'], $_POST['settings']['login_slug_chosen_at'],
          $_POST['settings']['login_slug_deadline']);

    // Persist all settings, inserting or updating as needed.
    foreach ($_POST['settings'] as $key => $val) {
        $stmt = $pdo->prepare("INSERT INTO snap_settings (setting_key, setting_val) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_val = ?");
        $stmt->execute([$key, $val, $val]);
    }
    // --- REGENERATE CRAWLER-FACING SITE FILES (robots.txt + llms.txt) ---
    // Single source of truth lives in core/site-files.php, so this save, the
    // Maintenance → Rebuild buttons, and a pushed multisite AI-training policy
    // all emit byte-identical output (incl. the affirmative ai-train signal and
    // the correct trailing-slash Sitemap URL).
    require_once __DIR__ . '/core/site-files.php';
    // Re-read the full settings straight from the DB (we just wrote every posted
    // key above). $settings isn't loaded yet in this save handler — relying on it
    // here fatal-errored the whole Configuration page (array_merge(null,...)).
    // Re-reading also guarantees site_url / ai_training_policy reflect what was
    // just saved, even if the posted form didn't include every key.
    $eff_settings = $pdo->query("SELECT setting_key, setting_val FROM snap_settings")->fetchAll(PDO::FETCH_KEY_PAIR);
    snapsmack_write_site_files($eff_settings);

    // Drop the cached sitemap so a changed image cap / site URL rebuilds on the
    // next crawler hit (sitemap.php regenerates lazily).
    snapsmack_rebuild_sitemap();

    // --- CACHE DEV MODE (pause) ---
    // Compute an absolute expiry from the chosen window. When "pause" is ticked,
    // caching is bypassed until now + duration, then auto-resumes. Allowed
    // windows: 5min / 15min / 1hr / 6hr / 1day / 1week.
    $_dev_dur     = (int)($_POST['cache_dev_duration'] ?? 0);
    $_dev_allowed = [300, 900, 3600, 21600, 86400, 604800];
    $_dev_until   = (!empty($_POST['cache_dev_enable']) && in_array($_dev_dur, $_dev_allowed, true))
                  ? (time() + $_dev_dur) : 0;
    $pdo->prepare("INSERT INTO snap_settings (setting_key, setting_val) VALUES ('cache_dev_until', ?)
                   ON DUPLICATE KEY UPDATE setting_val = VALUES(setting_val)")
        ->execute([(string)$_dev_until]);

    // Settings changed — flush the opt-in page cache so the change is visible
    // immediately (and so toggling cache_enabled off / pausing clears stale pages).
    require_once __DIR__ . '/core/page-cache.php';
    page_cache_purge_all();

    $msg = "Engine parameters updated successfully.";
}

// Load all settings from database.
$settings = $pdo->query("SELECT setting_key, setting_val FROM snap_settings")->fetchAll(PDO::FETCH_KEY_PAIR);

// Load available pages for navigation slot assignment.
try {
    $pages_list = $pdo->query("SELECT id, title FROM snap_pages WHERE is_active = 1 ORDER BY title ASC")->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) {
    $pages_list = [];
}

// Resolve active theme name from slug or manifest.
$active_slug = $settings['active_skin'] ?? 'new-horizon';
$active_skin_friendly = str_replace('_', ' ', ucfirst($active_slug));
if (skin_manifest_exists($active_slug)) {
    $manifest = load_skin_manifest($active_slug);
    if (isset($manifest['name'])) {
        $active_skin_friendly = $manifest['name'];
    }
}

// Date format options for display in the UI.
$date_options = [
    'F j, Y'          => 'February 1, 2026',
    'Y-m-d'           => '2026-02-01',
    'd/m/Y'           => '01/02/2026',
    'm.d.y'           => '02.01.26',
    'jS F Y'          => '1st February 2026',
    'D, M j, Y'       => 'Sun, Feb 1, 2026'
];

$page_title = "Configuration";
try {
    $og_picker_assets = $pdo->query(
        "SELECT id, asset_name, asset_path FROM snap_assets
         WHERE LOWER(asset_path) REGEXP '[.](jpe?g|png|gif|webp|svg|avif)$'
         ORDER BY created_at DESC, id DESC"
    )->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    $og_picker_assets = [];
}
include 'core/admin-header.php';
include 'core/sidebar.php';
?>

<div class="main">
    <h2>CONFIGURATION</h2>
    
    <?php if(isset($msg)): ?>
        <div class="alert">> <?php echo $msg; ?></div>
    <?php endif; ?>

    <form method="POST" id="config-form">
        
        <!-- ============================================================
             SITE IDENTITY & BRANDING — post-layout-grid (2-col)
             Left: 3 text fields. Right: 2 selectors + read-only.
             ============================================================ -->
        <div class="box">
            <h3>SITE IDENTITY & BRANDING</h3>
            <div class="post-layout-grid">
                <div class="post-col-left">
                    <label>BLOG NAME</label>
                    <input type="text" name="settings[site_name]" value="<?php echo htmlspecialchars($settings['site_name'] ?? ''); ?>">
                    
                    <label>TAGLINE</label>
                    <input type="text" name="settings[site_tagline]" value="<?php echo htmlspecialchars($settings['site_tagline'] ?? ''); ?>">

                    <label>SEARCH FIELD LABEL <span class="field-tip" data-tip="Placeholder shown in the archive search box. Useful for multi-blog domains where each blog wants its own wording (e.g. 'Search articles', 'Search photos'). Defaults to 'Search or #tag…' if empty.">ⓘ</span></label>
                    <input type="text" name="settings[search_placeholder]" value="<?php echo htmlspecialchars($settings['search_placeholder'] ?? 'Search or #tag…'); ?>" placeholder="Search or #tag…" maxlength="60">

                    <label>SITE DESCRIPTION <span class="field-tip" data-tip="Used for Open Graph link previews and feed skin profile bios.">ⓘ</span></label>
                    <textarea name="settings[site_description]" rows="3" placeholder="One or two sentences about this blog. Used for Open Graph link previews and photo-feed skin profiles."><?php echo htmlspecialchars($settings['site_description'] ?? ''); ?></textarea>

                    <label>META DESCRIPTION <span class="field-tip" data-tip="Dedicated &lt;meta name=description&gt; for search engines. Falls back to Site Description, then tagline. Individual post pages use their own description.">ⓘ</span></label>
                    <textarea name="settings[meta_description]" rows="2" placeholder="Optional. Search-engine description for the homepage. ~150–160 characters." maxlength="320"><?php echo htmlspecialchars($settings['meta_description'] ?? ''); ?></textarea>

                    <label>SEO TITLE TEMPLATE <span class="field-tip" data-tip="Format for per-page browser titles. Tokens: {page} = page title, {site} = site name. Leave blank for the default 'Page | Site'.">ⓘ</span></label>
                    <input type="text" name="settings[seo_title_template]" value="<?php echo htmlspecialchars($settings['seo_title_template'] ?? ''); ?>" placeholder="{page} — {site}">

                    <label>SITEMAP IMAGE CAP <span class="field-tip" data-tip="Max posts/images to list in the XML sitemap. 0 or blank = your whole archive (paginated, no truncation). Lower it if you only want your most recent work indexed by search engines.">ⓘ</span></label>
                    <input type="number" min="0" name="settings[sitemap_image_cap]" value="<?php echo htmlspecialchars($settings['sitemap_image_cap'] ?? '0'); ?>" placeholder="0 = whole archive">

                    <label for="og-image-override">OG IMAGE OVERRIDE <span class="field-tip" data-tip="Default social-share image (path or URL) used when a page has no image of its own. Individual post images still take priority.">ⓘ</span></label>
                    <input id="og-image-override" type="text" name="settings[og_image_override]" value="<?php echo htmlspecialchars($settings['og_image_override'] ?? ''); ?>" placeholder="e.g. uploads/social-card.jpg">
                    <?php if ($og_picker_assets !== []): ?>
                        <button type="button" class="btn-secondary" data-asset-picker-field="og-image-override">Choose from Media Library</button>
                    <?php else: ?>
                        <p class="dim">Add an image in <a href="smack-media.php">Media Library</a> to choose it here.</p>
                    <?php endif; ?>

                    <label>BASE SITE URL</label>
                    <input type="text" name="settings[site_url]" value="<?php echo htmlspecialchars($settings['site_url'] ?? 'https://example.com/'); ?>">

                    <label>SITE EMAIL</label>
                    <?php if (($settings['hub_controls_email'] ?? '0') === '1' && ($settings['multisite_role'] ?? '') !== 'hub'): ?>
                        <div class="read-only-display"><?php echo htmlspecialchars($settings['site_email'] ?? '(not set)'); ?></div>
                        <span class="dim text-0-75 mt-4 d-block">⊘ MANAGED BY NETWORK HUB</span>
                    <?php else: ?>
                        <input type="email" name="settings[site_email]" value="<?php echo htmlspecialchars($settings['site_email'] ?? ''); ?>" placeholder="e.g. contact@example.com">
                    <?php endif; ?>
                </div>

                <div class="post-col-right">
                    <label>HEADER MODE</label>
                    <?php if (($settings['site_mode'] ?? 'photoblog') === 'carousel'): ?>
                    <div class="read-only-display">TEXT MODE — GramOfSmack is text-only</div>
                    <input type="hidden" name="settings[header_type]" value="text">
                    <?php else: ?>
                    <select name="settings[header_type]">
                        <option value="text" <?php echo (($settings['header_type'] ?? 'text') == 'text') ? 'selected' : ''; ?>>TEXT MODE</option>
                        <option value="image" <?php echo (($settings['header_type'] ?? 'text') == 'image') ? 'selected' : ''; ?>>IMAGE MODE (LOGO)</option>
                    </select>
                    <?php endif; ?>

                    <label>ACTIVE SKIN</label>
                    <div class="read-only-display client-ip-diagnostic">
                        <?php echo strtoupper(htmlspecialchars($active_skin_friendly)); ?>
                    </div>

                    <?php
                    // THIS BLOG'S CLOSING SIGNATURE. What a post means when it
                    // says "use this blog's signature" -- until these are set,
                    // that choice resolves to nothing, which is why the control
                    // exists. Both start EMPTY on every site: a signature is
                    // the author's own mark and nothing seeds it for them.
                    // Rendering picks light or dark by surface; a site with
                    // only one set uses it for both.
                    snap_signature_default_control($pdo, $settings);
                    ?>
                </div>
            </div>
        </div>

        <!-- ============================================================
             ARCHITECTURE & INTERACTION — post-layout-grid (2-col)
             4 toggles: 2 per column. Clean 2x2.
             ============================================================ -->
        <div class="box">
            <h3>ARCHITECTURE & INTERACTION</h3>
            <div class="config-grid">
                <div class="lens-input-wrapper">
                    <label>GLOBAL COMMENTS <span class="field-tip" data-tip="Master override for all posts. Disabling this kills comments site-wide regardless of per-post settings.">ⓘ</span></label>
                    <?php if (($settings['hub_controls_comments'] ?? '0') === '1' && ($settings['multisite_role'] ?? '') !== 'hub'): ?>
                        <div class="read-only-display"><?php echo ($settings['global_comments_enabled'] ?? '1') === '1' ? 'ENABLED' : 'DISABLED (KILL-SWITCH)'; ?></div>
                        <span class="dim text-0-75 mt-4 d-block">⊘ MANAGED BY NETWORK HUB</span>
                    <?php else: ?>
                        <select name="settings[global_comments_enabled]">
                            <option value="1" <?php echo (($settings['global_comments_enabled'] ?? '1') == '1') ? 'selected' : ''; ?>>ENABLED</option>
                            <option value="0" <?php echo (($settings['global_comments_enabled'] ?? '1') == '0') ? 'selected' : ''; ?>>DISABLED (KILL-SWITCH)</option>
                        </select>
                    <?php endif; ?>
                </div>

                <div class="lens-input-wrapper">
                    <label>AKISMET API KEY <span class="field-tip" data-tip="Spam filter for comments. Leave blank to disable. Get a free key at akismet.com/signup">ⓘ</span></label>
                    <?php if (($settings['hub_controls_akismet'] ?? '0') === '1' && ($settings['multisite_role'] ?? '') !== 'hub'): ?>
                        <div class="read-only-display mono">
                            <?php $ak = $settings['akismet_key'] ?? ''; echo $ak ? '••••••••' . htmlspecialchars(substr($ak, -4)) : '(not set)'; ?>
                        </div>
                        <span class="dim text-0-75 mt-4 d-block">⊘ MANAGED BY NETWORK HUB</span>
                    <?php else: ?>
                        <div style="display:flex;gap:8px;align-items:center;">
                            <input type="text" name="settings[akismet_key]"
                                   value="<?php echo htmlspecialchars($settings['akismet_key'] ?? ''); ?>"
                                   placeholder="e.g. a1b2c3d4e5f6"
                                   style="flex:1;font-family:monospace;">
                            <button type="button" id="akismet-test-btn" class="master-update-btn btn-mt-0" style="white-space:nowrap;padding:0 16px;flex-shrink:0;width:auto;height:40px;">TEST KEY</button>
                        </div>
                        <span id="akismet-test-result" style="display:none;margin-top:4px;font-size:11px;"></span>
                    <?php endif; ?>
                </div>

                <div class="lens-input-wrapper">
                    <label>SITE-WIDE SEARCH <span class="field-tip" data-tip="Enables full-text search on skins that support it (e.g. Photogram).">ⓘ</span></label>
                    <select name="settings[search_enabled]">
                        <option value="0" <?php echo (($settings['search_enabled'] ?? '0') == '0') ? 'selected' : ''; ?>>DISABLED (DEFAULT)</option>
                        <option value="1" <?php echo (($settings['search_enabled'] ?? '0') == '1') ? 'selected' : ''; ?>>ENABLED</option>
                    </select>
                </div>

                <div class="lens-input-wrapper">
                <div class="lens-input-wrapper">
                    <label>PUBLIC BLOGROLL <span class="field-tip" data-tip="Shows the public blogroll page at /blogroll.php. Disable to hide it entirely.">ⓘ</span></label>
                    <select name="settings[blogroll_enabled]">
                        <option value="1" <?php echo (($settings['blogroll_enabled'] ?? '1') == '1') ? 'selected' : ''; ?>>ENABLED</option>
                        <option value="0" <?php echo (($settings['blogroll_enabled'] ?? '1') == '0') ? 'selected' : ''; ?>>DISABLED</option>
                    </select>
                </div>

                <div class="lens-input-wrapper">
                    <label>CAPTION IMAGES FROM FILENAME <span class="field-tip" data-tip="When ON, a newly uploaded image with no caption takes its caption (and title) from the file name: hyphens/underscores become spaces, and camera-default names like IMG_1234 or DSC0012 are skipped. Applies to every uploader on this site.">ⓘ</span></label>
                    <select name="settings[caption_from_filename]">
                        <option value="0" <?php echo (($settings['caption_from_filename'] ?? '0') == '0') ? 'selected' : ''; ?>>OFF (DEFAULT)</option>
                        <option value="1" <?php echo (($settings['caption_from_filename'] ?? '0') == '1') ? 'selected' : ''; ?>>ON — caption = file name</option>
                    </select>
                </div>

                    <label>AI TRAINING CRAWLERS <span class="field-tip" data-tip="Controls robots.txt directives for GPTBot, ClaudeBot, CCBot, Google-Extended, and ByteSpider. Regenerated on save.">ⓘ</span></label>
                    <select name="settings[ai_training_policy]">
                        <option value="no_opinion" <?php echo (($settings['ai_training_policy'] ?? 'no_opinion') == 'no_opinion') ? 'selected' : ''; ?>>NO OPINION (DEFAULT)</option>
                        <option value="allow" <?php echo (($settings['ai_training_policy'] ?? 'no_opinion') == 'allow') ? 'selected' : ''; ?>>ALLOW</option>
                        <option value="disallow" <?php echo (($settings['ai_training_policy'] ?? 'no_opinion') == 'disallow') ? 'selected' : ''; ?>>DISALLOW</option>
                    </select>

                    <label>PAGE CACHE <span class="field-tip" data-tip="Opt-in. Caches public pages for anonymous visitors only (logged-in admins and query-param pages are never cached). Like/comment counts may lag up to the TTL. Cleared automatically when you save settings or publish.">ⓘ</span></label>
                    <select name="settings[cache_enabled]">
                        <option value="0" <?php echo (($settings['cache_enabled'] ?? '0') == '0') ? 'selected' : ''; ?>>OFF (DEFAULT)</option>
                        <option value="1" <?php echo (($settings['cache_enabled'] ?? '0') == '1') ? 'selected' : ''; ?>>ON — anonymous full-page cache</option>
                    </select>

                    <label>CACHE TTL (SECONDS) <span class="field-tip" data-tip="How long a cached page stays fresh before it is rebuilt. Default 300 (5 minutes).">ⓘ</span></label>
                    <input type="number" name="settings[cache_ttl]" min="30" max="86400" value="<?php echo (int)($settings['cache_ttl'] ?? 300); ?>">

                    <?php
                        $_dev_until  = (int)($settings['cache_dev_until'] ?? 0);
                        $_dev_active = $_dev_until > time();
                    ?>
                    <label>DEV MODE — PAUSE CACHE <span class="field-tip" data-tip="Temporarily bypass the cache while you work on the site. Caching resumes automatically when the window ends — no need to switch it back.">ⓘ</span></label>
                    <label class="checkbox-inline" style="display:flex;align-items:center;gap:8px;margin:4px 0;">
                        <input type="checkbox" name="cache_dev_enable" value="1" <?php echo $_dev_active ? 'checked' : ''; ?>>
                        Pause caching for:
                    </label>
                    <select name="cache_dev_duration">
                        <option value="300">5 minutes</option>
                        <option value="900">15 minutes</option>
                        <option value="3600">1 hour</option>
                        <option value="21600">6 hours</option>
                        <option value="86400">1 day</option>
                        <option value="604800">1 week</option>
                    </select>
                    <?php if ($_dev_active): ?>
                        <span class="dim" style="font-size:0.78rem;display:block;margin-top:4px;">
                            ⏸ Caching paused until <?php echo htmlspecialchars(date('M j, Y g:i a', $_dev_until)); ?>.
                            Untick and save to resume now.
                        </span>
                    <?php endif; ?>
                </div>


                <div class="lens-input-wrapper">
                    <label>COMMUNITY FORUM <span class="field-tip" data-tip="Shows the forum client in your admin panel. Connects to the SnapSmack community hub.">ⓘ</span></label>
                    <select name="settings[forum_enabled]">
                        <option value="1" <?php echo (($settings['forum_enabled'] ?? '1') == '1') ? 'selected' : ''; ?>>ENABLED (DEFAULT)</option>
                        <option value="0" <?php echo (($settings['forum_enabled'] ?? '1') == '0') ? 'selected' : ''; ?>>DISABLED</option>
                    </select>
                </div>

                <!-- Forum URL is hardcoded to snapsmack.ca. Not user-configurable. -->

                <div class="lens-input-wrapper">
                    <label>HOMEPAGE MODE <span class="field-tip" data-tip="Latest Post shows the newest image. Skin Landing uses the skin's built-in slider/grid. Static Page uses a custom page you select.">ⓘ</span></label>
                    <select name="settings[homepage_mode]" id="homepage-mode-select">
                        <option value="latest_post" <?php echo (($settings['homepage_mode'] ?? 'latest_post') == 'latest_post') ? 'selected' : ''; ?>>LATEST POST (DEFAULT)</option>
                        <option value="archive"     <?php echo (($settings['homepage_mode'] ?? 'latest_post') == 'archive')     ? 'selected' : ''; ?>>ARCHIVE PAGE</option>
                        <option value="skin_landing" <?php echo (($settings['homepage_mode'] ?? 'latest_post') == 'skin_landing') ? 'selected' : ''; ?>>SKIN LANDING PAGE</option>
                        <option value="static_page" <?php echo (($settings['homepage_mode'] ?? 'latest_post') == 'static_page') ? 'selected' : ''; ?>>STATIC PAGE</option>
                    </select>

                    <div class="lens-input-wrapper homepage-page-picker<?php echo (($settings['homepage_mode'] ?? 'latest_post') == 'static_page') ? '' : ' d-none'; ?>" id="homepage-page-picker">
                        <label>HOMEPAGE PAGE</label>
                        <select name="settings[homepage_page_id]">
                            <option value="0">SELECT A PAGE</option>
                            <?php foreach($pages_list as $p): ?>
                                <option value="<?php echo $p['id']; ?>" <?php echo (($settings['homepage_page_id'] ?? 0) == $p['id']) ? 'selected' : ''; ?>><?php echo strtoupper(htmlspecialchars($p['title'])); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <!-- Archive sub-options — visible when homepage_mode = archive -->
                    <?php $show_archive_opts = ($settings['homepage_mode'] ?? 'latest_post') === 'archive'; ?>
                    <div class="lens-input-wrapper<?php echo $show_archive_opts ? '' : ' d-none'; ?>" id="homepage-archive-options">
                        <label>OPENING VIEW <span class="field-tip" data-tip="Layout visitors see when they first land on the archive. They can toggle between modes; this sets the starting state.">ⓘ</span></label>
                        <select name="settings[archive_layout]" id="archive-layout-select">
                            <option value="masonry" <?php echo (($settings['archive_layout'] ?? 'masonry') === 'masonry') ? 'selected' : ''; ?>>MASONRY (JUSTIFIED GRID)</option>
                            <option value="thumbs"  <?php echo (($settings['archive_layout'] ?? 'masonry') === 'thumbs')  ? 'selected' : ''; ?>>THUMBS (GRID)</option>
                        </select>

                        <?php $show_thumb_style = ($settings['archive_layout'] ?? 'masonry') === 'thumbs'; ?>
                        <div class="lens-input-wrapper<?php echo $show_thumb_style ? '' : ' d-none'; ?> mt-10" id="archive-thumb-style-wrap">
                            <label>THUMB STYLE <span class="field-tip" data-tip="In the Thumbs layout: NATURAL ASPECT keeps each photograph&#039;s own proportions, so tiles differ in height. SQUARE CROP crops every photograph to a 1:1 tile, so the grid is even.&#10;&#10;IT DOES NOT APPLY TO EVERY SKIN. It only changes anything on a skin whose archive reads this setting. Measured 23 Nov 2026 by rendering every skin both ways, that is 6 skins: 50 SHADES, CHAPLIN, GLIDE, IMPACT PRINTER, NEW HORIZON and ONYX. GLIDE and NEW HORIZON began honouring it in this build. TRUE GRIT preserves its mixed-aspect archive independently. HIP-TO-BE-SQUARE is square by design and ignores it deliberately. The other 24 skins do not read it, so changing it will look like nothing happened -- because nothing did.">ⓘ</span></label>
                            <select name="settings[archive_thumb_style]">
                                <option value="cropped" <?php echo (($settings['archive_thumb_style'] ?? 'cropped') === 'cropped') ? 'selected' : ''; ?>>NATURAL ASPECT (DEFAULT)</option>
                                <option value="square"  <?php echo (($settings['archive_thumb_style'] ?? 'cropped') === 'square')  ? 'selected' : ''; ?>>SQUARE CROP (1:1)</option>
                            </select>
                        </div>
                    </div>

                    <div class="lens-input-wrapper homepage-blog-slug<?php echo (($settings['homepage_mode'] ?? 'latest_post') == 'latest_post' || ($settings['homepage_mode'] ?? 'latest_post') == 'archive') ? ' d-none' : ''; ?>" id="homepage-blog-slug">
                        <label>BLOG URL SLUG <span class="field-tip" data-tip="The URL where visitors find your image feed (e.g. /blog, /feed, /photos). Appears in navigation.">ⓘ</span></label>
                        <input type="text" name="settings[blog_slug]" value="<?php echo htmlspecialchars($settings['blog_slug'] ?? 'blog'); ?>" placeholder="blog">
                    </div>

                    <?php $show_landing_only = in_array(($settings['homepage_mode'] ?? 'latest_post'), ['skin_landing', 'static_page']); ?>
                    <div class="lens-input-wrapper<?php echo $show_landing_only ? '' : ' d-none'; ?>" id="homepage-landing-only">
                        <label>LANDING PAGE ONLY <span class="field-tip" data-tip="No navigation, no skin, no chrome — just page content. Use for splash screens or single-page sites.">ⓘ</span></label>
                        <label class="toggle-switch">
                            <input type="checkbox" name="settings[landing_only]" value="1" <?php echo (($settings['landing_only'] ?? '0') === '1') ? 'checked' : ''; ?>>
                            <span class="toggle-slider"></span>
                        </label>
                    </div>
                </div>
            </div>
        </div>

        <!-- ============================================================
             UPDATE TRACK
             ============================================================ -->
        <div class="box">
            <h3>UPDATE TRACK</h3>
            <p class="dim mb-16">
                Controls which update stream this site receives.
                <strong>Boring</strong> is the default — stable tagged releases only, recommended for production.
                <strong>Bitchin'</strong> is opt-in — receives dev builds (D-suffixed versions) in addition to stable releases.
                Changing this does not modify any installed files; it only affects what the updater offers next time it checks.
            </p>
            <div class="post-layout-grid">
                <div class="lens-input-wrapper">
                    <label>TRACK <span class="field-tip" data-tip="Boring = stable releases only. Bitchin' = dev + stable releases. New installs default to Boring. If you're not sure, leave this on Boring.">ⓘ</span></label>
                    <select name="settings[update_track]">
                        <option value="stable" <?php echo (($settings['update_track'] ?? 'stable') === 'stable') ? 'selected' : ''; ?>>BORING — Stable releases only (default)</option>
                        <option value="dev"    <?php echo (($settings['update_track'] ?? 'stable') === 'dev')    ? 'selected' : ''; ?>>BITCHIN' — Dev + stable releases (opt-in)</option>
                    </select>
                    <?php if (($settings['update_track'] ?? 'stable') === 'dev'): ?>
                        <p style="margin-top:8px;color:var(--warning,#f90);font-size:0.85rem;">
                            ⚠ This site is on the dev track. It may receive builds with known issues. Flip back to Boring any time.
                        </p>
                    <?php endif; ?>
                </div>
                <div class="lens-input-wrapper">
                    <label>TOOL WRITES MUST NAME THIS SITE <span class="field-tip" data-tip="The desktop tools share one key across your sites, so a write meant for one site would be accepted by another. With this on, a tool must say which site it is talking to and this site refuses writes meant for a different one. OFF = no check. ENFORCE = refuse a write that names another site; tools that don't say are still allowed. REQUIRE = tools that don't say are refused too — only after every tool you use has been updated. Turn it on for ONE site first.">ⓘ</span></label>
                    <?php $_scope = $settings['api_site_scope'] ?? 'off'; if (!in_array($_scope, ['off', 'enforce', 'require'], true)) $_scope = 'off'; ?>
                    <select name="settings[api_site_scope]">
                        <option value="off"     <?php echo $_scope === 'off'     ? 'selected' : ''; ?>>OFF — no check (default)</option>
                        <option value="enforce" <?php echo $_scope === 'enforce' ? 'selected' : ''; ?>>ENFORCE — refuse writes that name a different site</option>
                        <option value="require" <?php echo $_scope === 'require' ? 'selected' : ''; ?>>REQUIRE — also refuse writes that don't name a site</option>
                    </select>
                </div>
            </div>
        </div>

        <!-- ============================================================
             MAINTENANCE MODE
             ============================================================ -->
        <div class="box">
            <h3>MAINTENANCE MODE</h3>
            <p class="dim">When on, visitors who are not logged in see a holding page instead of your site. You see the site normally.</p>
            <div class="post-layout-grid">
                <div class="lens-input-wrapper">
                    <label>MAINTENANCE MODE</label>
                    <select name="settings[maintenance_mode]">
                        <option value="0" <?php echo (($settings['maintenance_mode'] ?? '0') == '0') ? 'selected' : ''; ?>>OFF — Site is live</option>
                        <option value="1" <?php echo (($settings['maintenance_mode'] ?? '0') == '1') ? 'selected' : ''; ?>>ON — Show maintenance page</option>
                    </select>
                </div>
                <div class="lens-input-wrapper">
                    <label>PAGE TITLE <span class="field-tip" data-tip="Heading shown on the maintenance page.">ⓘ</span></label>
                    <input type="text" name="settings[maintenance_title]" value="<?php echo htmlspecialchars($settings['maintenance_title'] ?? 'Under Maintenance'); ?>" placeholder="Under Maintenance">
                </div>
            </div>
            <div class="lens-input-wrapper mt-12">
                <label>MESSAGE</label>
                <textarea name="settings[maintenance_body]" rows="3" style="width:100%;resize:vertical;"><?php echo htmlspecialchars($settings['maintenance_body'] ?? "We're working on a few things. Check back soon."); ?></textarea>
            </div>
        </div>

        <!-- ============================================================
             SECURITY
             ============================================================ -->
        <div class="box">
            <h3>SECURITY</h3>
            <p class="dim">Harden your login endpoint against bots and brute-force attacks.</p>
            <?php $ip_diag = snap_client_ip_diagnostic($pdo); ?>
            <div class="post-layout-grid">
                <div class="lens-input-wrapper">
                    <?php require_once __DIR__ . '/core/login-address.php'; ?>
                    <label>LOGIN ADDRESS <span class="field-tip" data-tip="The private address of this site's login page. Set it on its own screen, which checks it and asks for your password and 2FA code.">ⓘ</span></label>
                    <p class="dim"><?php echo htmlspecialchars(snapsmack_login_url($settings, BASE_URL)); ?></p>
                    <a href="smack-login-address.php" class="master-update-btn">CHANGE LOGIN ADDRESS</a>
                </div>
                <div class="lens-input-wrapper">
                    <label>RECOVERY TOKEN <span class="field-tip" data-tip="If you forget your login slug, visit snap-in.php?key=TOKEN to be redirected to it. Leave blank to disable. Use a long random string.">ⓘ</span></label>
                    <input type="text" name="settings[login_recovery_key]" value="<?php echo htmlspecialchars($settings['login_recovery_key'] ?? ''); ?>" placeholder="leave blank to disable" autocomplete="off">
                </div>
                <div class="lens-input-wrapper">
                    <label>TRUSTED PROXIES <span class="field-tip" data-tip="Only these peers may assert a forwarded client address. Use comma-separated IPs or CIDR ranges. Never add the whole internet.">i</span></label>
                    <input type="text" name="settings[trusted_proxies]" value="<?php echo htmlspecialchars($settings['trusted_proxies'] ?? '127.0.0.1,::1'); ?>" placeholder="127.0.0.1,::1">
                    <span class="dim text-0-75 mt-4 d-block">The loopback default suits a same-host Cloudflare Tunnel or reverse proxy.</span>
                </div>
                <?php snap_pocket_album_share_render($settings); ?>
                <div class="lens-input-wrapper">
                    <label>CLIENT-IP DIAGNOSTIC</label>
                    <div class="read-only-display client-ip-diagnostic">
                        Peer: <?php echo htmlspecialchars($ip_diag['observed_peer']); ?><br>
                        Selected client: <?php echo htmlspecialchars($ip_diag['selected_client']); ?><br>
                        Source: <?php echo htmlspecialchars($ip_diag['source']); ?><br>
                        Peer trusted: <?php echo $ip_diag['peer_trusted'] ? 'YES' : 'NO'; ?>
                    </div>
                </div>
            </div>
        </div>

        <!-- ============================================================
             SMACKBACK — FILE INTEGRITY MONITORING
             ============================================================ -->
        <div class="box">
            <h3>SMACKBACK — FILE INTEGRITY</h3>
            <?php
            $smack_enabled_s = ($settings['smackback_enabled'] ?? '0') === '1';
            $smack_status_s  = $settings['smackback_status'] ?? 'clean';
            $smack_mode_s    = $settings['smackback_mode']   ?? 'lockout';
            ?>
            <p class="dim">Automated sentinel: hashes all PHP, CSS, and JS files at install/update time and re-verifies on admin login and cron. Catches FTP credential compromise before it becomes a bigger problem.</p>
            <div class="post-layout-grid mt-12">
                <div class="lens-input-wrapper">
                    <label>STATUS</label>
                    <p class="m-0">
                        <?php if (!$smack_enabled_s): ?>
                            <span class="dim">Disabled</span>
                        <?php elseif ($smack_status_s === 'breach'): ?>
                            <strong style="color:var(--danger, #cc2200)">⚠ BREACH DETECTED</strong>
                        <?php else: ?>
                            <span style="color:var(--success, #5a9a5a)">✓ Clean</span>
                        <?php endif; ?>
                        &nbsp; Mode: <strong><?php echo strtoupper(htmlspecialchars($smack_mode_s)); ?></strong>
                    </p>
                </div>
            </div>
            <a href="smack-back.php" class="btn-smack mt-12">OPEN SMACKBACK →</a>
        </div>

        <!-- Footer Config + Image Engine moved to Global Vibe (smack-globalvibe.php) -->

        <!-- ============================================================
             DOWNLOADS
             ============================================================ -->
        <div class="box">
            <h3>DOWNLOADS</h3>
            <div class="dash-grid">

                <div class="lens-input-wrapper">
                    <label>REQUIRE DOWNLOAD LINK? <span class="field-tip" data-tip="When enabled, posts cannot be published without a download URL. Intended for sites where every image is backed by a Google Drive original.">ⓘ</span></label>
                    <select name="settings[download_link_required]">
                        <option value="0" <?php echo (($settings['download_link_required'] ?? '0') == '0') ? 'selected' : ''; ?>>NO — OPTIONAL</option>
                        <option value="1" <?php echo (($settings['download_link_required'] ?? '0') == '1') ? 'selected' : ''; ?>>YES — BLOCK PUBLISH IF MISSING</option>
                    </select>
                </div>

                <div class="lens-input-wrapper">
                    <label>DEFAULT DOWNLOAD MODE <span class="field-tip" data-tip="All Posts saves a step if every image is downloadable. You can still disable downloads per-post.">ⓘ</span></label>
                    <select name="settings[download_default_mode]">
                        <option value="per_post" <?php echo (($settings['download_default_mode'] ?? 'per_post') == 'per_post') ? 'selected' : ''; ?>>PER-POST (ENABLE MANUALLY)</option>
                        <option value="all_posts" <?php echo (($settings['download_default_mode'] ?? 'per_post') == 'all_posts') ? 'selected' : ''; ?>>ALL POSTS (DOWNLOADS ON BY DEFAULT)</option>
                    </select>
                </div>

                <div class="lens-input-wrapper">
                    <?php /* LAST in the box, with short option text. At 768px this grid has two
                       columns, each as wide as its widest option. Placed between the two existing
                       controls with a 37-character option, it overflowed Configuration by 50px
                       (Codex, admin screenshot gate). After them, the first row is unchanged. */ ?>
                    <label>SHARE PHOTOS AS A PUBLIC TEXTURE CATALOGUE? <span class="field-tip" data-tip="When YES, anyone using SNAP SLAPPER can browse this site's published photographs and add them as texture layers, without an API key. Your image files are already public; this opens the list. Off on every site unless you turn it on.">ⓘ</span></label>
                    <select name="settings[texture_catalogue_public]">
                        <option value="0" <?php echo (($settings['texture_catalogue_public'] ?? '0') !== '1') ? 'selected' : ''; ?>>NO — KEY REQUIRED</option>
                        <option value="1" <?php echo (($settings['texture_catalogue_public'] ?? '0') === '1') ? 'selected' : ''; ?>>YES — OPEN TO EVERYONE</option>
                    </select>
                </div>

            </div>
        </div>

        <!-- ============================================================
             TIME & LOCALIZATION — dash-grid (3-col)
             Exactly 3 items. Perfect fit.
             ============================================================ -->
        <div class="box box-flush-bottom">
            <h3>TIME & LOCALIZATION</h3>
            <?php if (($settings['hub_controls_timezone'] ?? '0') === '1' && ($settings['multisite_role'] ?? '') !== 'hub'): ?>
            <div class="dash-grid">
                <div class="lens-input-wrapper">
                    <label>TIMEZONE</label>
                    <div class="read-only-display"><?php echo htmlspecialchars($settings['timezone'] ?? 'America/Edmonton'); ?></div>
                    <span class="dim text-0-75 mt-4 d-block">⊘ MANAGED BY NETWORK HUB</span>
                </div>
                <div class="lens-input-wrapper">
                    <label>DATE DISPLAY FORMAT</label>
                    <div class="read-only-display"><?php echo htmlspecialchars($settings['date_format'] ?? 'F j, Y'); ?></div>
                </div>
                <div class="lens-input-wrapper">
                    <label>LIVE PREVIEW</label>
                    <div id="local-clock" class="read-only-display clock-display">SYNCING...</div>
                </div>
            </div>
            <?php else: ?>
            <div class="dash-grid">
                <div class="lens-input-wrapper">
                    <label>TIMEZONE</label>
                    <select name="settings[timezone]" id="timezone-select">
                        <?php
                        $timezones = DateTimeZone::listIdentifiers();
                        $current_tz = $settings['timezone'] ?? 'America/Edmonton';
                        foreach ($timezones as $tz) {
                            $selected = ($current_tz == $tz) ? 'selected' : '';
                            echo "<option value='" . htmlspecialchars($tz) . "' $selected>" . strtoupper(htmlspecialchars($tz)) . "</option>";
                        }
                        ?>
                    </select>
                </div>
                <div class="lens-input-wrapper">
                    <label>DATE DISPLAY FORMAT</label>
                    <select name="settings[date_format]" id="format-select">
                        <?php
                        $current_format = $settings['date_format'] ?? 'F j, Y';
                        foreach ($date_options as $code => $example) {
                            $selected = ($current_format == $code) ? 'selected' : '';
                            echo "<option value='$code' $selected>" . strtoupper($example) . "</option>";
                        }
                        ?>
                    </select>
                </div>
                <div class="lens-input-wrapper">
                    <label>LIVE PREVIEW</label>
                    <div id="local-clock" class="read-only-display clock-display">SYNCING...</div>
                </div>
            </div>
            <?php endif; // hub_controls_timezone ?>
        </div>

        <!-- ============================================================
             AI ASSISTANT
             ============================================================ -->
        <div class="box box-flush-bottom">
            <h3>AI ASSISTANT</h3>
            <?php if (($settings['hub_controls_ai'] ?? '0') === '1' && ($settings['multisite_role'] ?? '') !== 'hub'): ?>
            <div class="dash-grid">
                <div class="lens-input-wrapper">
                    <label>PROVIDER</label>
                    <div class="read-only-display"><?php
                        $ai_prov_labels = ['claude' => 'Claude (Anthropic)', 'gemini' => 'Gemini (Google)', 'openai' => 'ChatGPT (OpenAI)', 'deepseek' => 'DeepSeek', 'kimi' => 'Kimi (Moonshot)', 'none' => 'None (disabled)'];
                        echo htmlspecialchars($ai_prov_labels[$settings['ai_provider'] ?? 'none'] ?? 'None');
                    ?></div>
                </div>
                <div class="lens-input-wrapper">
                    <label>API KEY</label>
                    <div class="read-only-display"><span class="dim">⊘ MANAGED BY NETWORK HUB</span></div>
                </div>
            </div>
            <?php else: ?>
            <?php $ai_cost_accepted = ($settings['ai_cost_accepted'] ?? '') === '1'; ?>
            <?php if (!$ai_cost_accepted): ?>
            <?php
            $ai_accept_err = $_SESSION['ai_accept_error']     ?? '';
            $ai_needs_2fa  = !empty($_SESSION['ai_accept_needs_2fa']);
            unset($_SESSION['ai_accept_error'], $_SESSION['ai_accept_needs_2fa']);
            ?>
            <div id="ai-key" class="ai-consent-gate">
                <strong class="ai-consent-title">AI is off until you accept cost responsibility</strong>
                <p class="ai-consent-copy">
                    AI helpers use <strong>your own</strong> third-party API key (Claude, Gemini, or OpenAI),
                    which bills <strong>per use</strong>. An uncapped key can run up a real bill. Accepting
                    responsibility is a <strong>signed action</strong>: confirm with your password and
                    authenticator code to enable AI — then set a spending cap on your provider account.
                </p>
                <?php if ($ai_accept_err): ?>
                <p class="ai-consent-error">
                    <?php echo htmlspecialchars($ai_accept_err); ?>
                    <?php if ($ai_needs_2fa): ?><br><span class="dim">Enrol 2FA in Security settings, then return here.</span><?php endif; ?>
                </p>
                <?php endif; ?>
                <!-- No nested <form>: these inputs + button submit the outer settings form
                     with action=ai_accept_cost; the handler verifies password + TOTP first. -->
                <div class="ai-consent-credentials">
                    <label class="ai-consent-label">ACCOUNT PASSWORD
                        <input class="ai-consent-input" type="password" name="reauth_password" autocomplete="current-password">
                    </label>
                    <label class="ai-consent-label">AUTHENTICATOR CODE
                        <input class="ai-consent-input ai-consent-input--totp" type="text" name="reauth_totp" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9 ]*" maxlength="9">
                    </label>
                </div>
                <button type="submit" name="action" value="ai_accept_cost" class="btn-smack btn-smack--sm">I ACCEPT — ENABLE AI</button>
            </div>
            <?php endif; ?>
            <?php if ($ai_cost_accepted): ?>
            <?php
            // 30-day grace status + renewal. AI lapses after the window unless
            // renewed here (or by a hub push). The RENEW button submits the outer
            // settings form with action=ai_renew (handled before the generic save).
            $ai_grace_flash = $_SESSION['ai_flash'] ?? ''; unset($_SESSION['ai_flash']);
            $ai_days_left   = function_exists('snap_ai_days_left') ? snap_ai_days_left() : 0;
            $ai_lapsed      = function_exists('snap_ai_grace_active') ? !snap_ai_grace_active() : false;
            ?>
            <div class="ai-grace-status" style="margin:0 0 16px;padding:12px 14px;border-radius:6px;border:1px solid <?php echo $ai_lapsed ? '#c55400' : 'rgba(76,175,80,.4)'; ?>;background:<?php echo $ai_lapsed ? 'rgba(197,84,0,.10)' : 'rgba(76,175,80,.08)'; ?>;">
                <?php if ($ai_grace_flash): ?>
                <p style="margin:0 0 8px;color:var(--success, #4caf50);font-size:.85rem;">✓ <?php echo htmlspecialchars($ai_grace_flash); ?></p>
                <?php endif; ?>
                <?php if ($ai_lapsed): ?>
                <p style="margin:0 0 10px;font-size:.9rem;color:var(--warning, #e0a06a);"><strong>AI has lapsed.</strong> <?php echo htmlspecialchars(snap_ai_expired_message()); ?></p>
                <?php else: ?>
                <p style="margin:0 0 10px;font-size:.9rem;"><strong>AI active — renews in <?php echo (int)$ai_days_left; ?> day<?php echo $ai_days_left === 1 ? '' : 's'; ?>.</strong>
                    <span class="dim">Every <?php echo SNAPSMACK_AI_GRACE_DAYS; ?> days AI switches itself off unless renewed, so API costs can't quietly run on across your sites.</span></p>
                <?php endif; ?>
                <button type="submit" name="action" value="ai_renew" class="btn-smack btn-smack--sm">RENEW (<?php echo SNAPSMACK_AI_GRACE_DAYS; ?> DAYS)</button>
            </div>
            <?php endif; ?>
            <fieldset <?php echo $ai_cost_accepted ? '' : 'disabled'; ?> class="ai-settings-fields<?php echo $ai_cost_accepted ? '' : ' is-disabled'; ?>">
            <p class="dim ai-settings-description">
                Powers the Spell/Grammar check and AI Assist panel in the post editor.
                Your API key is stored in the database and never exposed publicly.
            </p>

            <div class="dash-grid ai-settings-grid">
                <div class="lens-input-wrapper">
                    <label>PROVIDER</label>
                    <select name="settings[ai_provider]" id="ai-provider-select">
                        <?php
                        $ai_provider = $settings['ai_provider'] ?? 'none';
                        $ai_providers = [
                            'none'     => 'None (disabled)',
                            'claude'   => 'Claude (Anthropic)',
                            'gemini'   => 'Gemini (Google)',
                            'openai'   => 'ChatGPT (OpenAI)',
                            'deepseek' => 'DeepSeek',
                            'kimi'     => 'Kimi (Moonshot)',
                        ];
                        foreach ($ai_providers as $val => $label):
                            $sel = $ai_provider === $val ? 'selected' : '';
                        ?>
                        <option value="<?php echo $val; ?>" <?php echo $sel; ?>><?php echo htmlspecialchars($label); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>

            <div id="ai-key-fields">
                <div class="lens-input-wrapper ai-key-field" data-provider="claude" <?php echo ($ai_provider !== 'claude') ? 'style="display:none;"' : ''; ?>>
                    <label>CLAUDE API KEY</label>
                    <input type="password" id="ai_key_claude_input" name="settings[ai_key_claude]"
                           value="<?php echo htmlspecialchars($settings['ai_key_claude'] ?? ''); ?>"
                           placeholder="sk-ant-…" autocomplete="off">
                    <span class="field-hint">Get yours at <a href="https://console.anthropic.com/" target="_blank">console.anthropic.com</a></span>
                </div>
                <div class="lens-input-wrapper ai-key-field" data-provider="gemini" <?php echo ($ai_provider !== 'gemini') ? 'style="display:none;"' : ''; ?>>
                    <label>GEMINI API KEY</label>
                    <input type="password" id="ai_key_gemini_input" name="settings[ai_key_gemini]"
                           value="<?php echo htmlspecialchars($settings['ai_key_gemini'] ?? ''); ?>"
                           placeholder="AIza…" autocomplete="off">
                    <span class="field-hint">Get yours at <a href="https://aistudio.google.com/apikey" target="_blank">aistudio.google.com</a></span>
                    <label class="mt-10">GEMINI MODEL</label>
                    <select name="settings[ai_gemini_model]">
                        <?php
                        $gem_model  = $settings['ai_gemini_model'] ?? 'gemini-3.5-flash';
                        $gem_models = [
                            'gemini-3.5-flash'       => 'Gemini 3.5 Flash — recommended (fast, cost-effective)',
                            'gemini-3.1-pro-preview' => 'Gemini 3.1 Pro (preview) — maximum analytical depth',
                            'gemini-3.1-flash-lite'  => 'Gemini 3.1 Flash-Lite — ultra-low latency, big batches',
                        ];
                        foreach ($gem_models as $mv => $ml):
                            $msel = $gem_model === $mv ? 'selected' : '';
                        ?>
                        <option value="<?php echo $mv; ?>" <?php echo $msel; ?>><?php echo htmlspecialchars($ml); ?></option>
                        <?php endforeach; ?>
                    </select>
                    <span class="field-hint">3.5 Flash is recommended. Pro = deepest analysis; Flash-Lite = fastest for big batches.</span>
                </div>
                <div class="lens-input-wrapper ai-key-field" data-provider="openai" <?php echo ($ai_provider !== 'openai') ? 'style="display:none;"' : ''; ?>>
                    <label>OPENAI API KEY</label>
                    <input type="password" id="ai_key_openai_input" name="settings[ai_key_openai]"
                           value="<?php echo htmlspecialchars($settings['ai_key_openai'] ?? ''); ?>"
                           placeholder="sk-…" autocomplete="off">
                    <span class="field-hint">Get yours at <a href="https://platform.openai.com/api-keys" target="_blank">platform.openai.com</a></span>
                    <label class="mt-10">CHATGPT MODEL</label>
                    <select name="settings[ai_openai_model]">
                        <?php
                        $oai_model  = $settings['ai_openai_model'] ?? 'gpt-5.4-mini';
                        $oai_models = [
                            'gpt-5.4-mini' => 'GPT-5.4 Mini — recommended (fast, cost-effective)',
                            'gpt-5.5'      => 'GPT-5.5 — most capable',
                        ];
                        foreach ($oai_models as $mv => $ml):
                            $msel = $oai_model === $mv ? 'selected' : '';
                        ?>
                        <option value="<?php echo $mv; ?>" <?php echo $msel; ?>><?php echo htmlspecialchars($ml); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="lens-input-wrapper ai-key-field" data-provider="deepseek" <?php echo ($ai_provider !== 'deepseek') ? 'style="display:none;"' : ''; ?>>
                    <label>DEEPSEEK API KEY</label>
                    <input type="password" id="ai_key_deepseek_input" name="settings[ai_key_deepseek]"
                           value="<?php echo htmlspecialchars($settings['ai_key_deepseek'] ?? ''); ?>"
                           placeholder="sk-…" autocomplete="off">
                    <span class="field-hint">Get yours at <a href="https://platform.deepseek.com/api_keys" target="_blank">platform.deepseek.com</a></span>
                    <label class="mt-10">DEEPSEEK MODEL</label>
                    <select name="settings[ai_deepseek_model]">
                        <?php
                        $ds_model  = $settings['ai_deepseek_model'] ?? 'deepseek-chat';
                        $ds_models = [
                            'deepseek-chat'     => 'DeepSeek Chat — recommended (fast, cost-effective)',
                            'deepseek-reasoner' => 'DeepSeek Reasoner — deeper reasoning',
                        ];
                        foreach ($ds_models as $mv => $ml):
                            $msel = $ds_model === $mv ? 'selected' : '';
                        ?>
                        <option value="<?php echo $mv; ?>" <?php echo $msel; ?>><?php echo htmlspecialchars($ml); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="lens-input-wrapper ai-key-field" data-provider="kimi" <?php echo ($ai_provider !== 'kimi') ? 'style="display:none;"' : ''; ?>>
                    <label>KIMI API KEY</label>
                    <input type="password" id="ai_key_kimi_input" name="settings[ai_key_kimi]"
                           value="<?php echo htmlspecialchars($settings['ai_key_kimi'] ?? ''); ?>"
                           placeholder="sk-…" autocomplete="off">
                    <span class="field-hint">Get yours at <a href="https://platform.moonshot.ai/console/api-keys" target="_blank">platform.moonshot.ai</a></span>
                    <label class="mt-10">KIMI MODEL</label>
                    <select name="settings[ai_kimi_model]">
                        <?php
                        $kimi_model  = $settings['ai_kimi_model'] ?? 'kimi-latest';
                        $kimi_models = [
                            'kimi-latest'     => 'Kimi Latest — recommended',
                            'moonshot-v1-8k'   => 'Moonshot v1 8K — short context',
                            'moonshot-v1-32k'  => 'Moonshot v1 32K — medium context',
                            'moonshot-v1-128k' => 'Moonshot v1 128K — long context',
                        ];
                        foreach ($kimi_models as $mv => $ml):
                            $msel = $kimi_model === $mv ? 'selected' : '';
                        ?>
                        <option value="<?php echo $mv; ?>" <?php echo $msel; ?>><?php echo htmlspecialchars($ml); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>

            <div class="mt-12">
                <button type="button" class="btn-smack btn-smack--sm" id="ai-test-btn"
                        style="display:<?php echo $ai_provider !== 'none' ? 'inline-block' : 'none'; ?>;">
                    TEST CONNECTION
                </button>
                <span id="ai-test-result" style="margin-left:12px; font-size:0.85em;"></span>
            </div>
            </fieldset>
            <?php endif; // hub_controls_ai ?>
        </div>

        <?php $_ui_pimpmobile = ($settings['ui_mode'] ?? 'bigwheel') === 'pimpmobile'; ?>
        <?php if (($settings['site_mode'] ?? 'photoblog') === 'smacktalk'): ?>
        <div class="box">
            <h3>POST MODES</h3>
            <div class="lens-input-wrapper">
                <label>SMACKTALK (LONGFORM POSTS) <span class="field-tip" data-tip='Enables the longform post editor and "New Longform Post" in the sidebar.'>ⓘ</span></label>
                <label class="toggle-switch">
                    <input type="checkbox" name="settings[enable_longform]" value="1"
                           <?php echo ($settings['enable_longform'] ?? '0') === '1' ? 'checked' : ''; ?>>
                    <span class="toggle-slider"></span>
                </label>
            </div>
        </div>
        <?php endif; ?>

        <?php if ($_ui_pimpmobile): ?>
        <div class="box">
            <h3>SMACKATTACK</h3>
            <?php if ($ste_msg): ?>
                <div class="alert alert-success"><?php echo htmlspecialchars($ste_msg); ?></div>
            <?php endif; ?>
            <?php if ($ste_err): ?>
                <div class="alert alert-error"><?php echo htmlspecialchars($ste_err); ?></div>
            <?php endif; ?>

            <?php
            $ste_key     = $settings['ste_api_key']           ?? '';
            $ste_enabled = ($settings['ste_enabled']          ?? '0') === '1';
            $ste_thresh  = $settings['ste_auto_ban_threshold'] ?? 'red';
            $ste_cursor  = $settings['ste_scores_cursor']      ?? '';
            ?>

            <?php if ($ste_key === ''): ?>
                <p class="dim" style="font-size:0.85rem; margin-bottom:16px;">
                    SMACKATTACK is a voluntary network reputation system for SnapSmack blogs.
                    Register to start receiving threat level scores on incoming comments.
                    You can opt out at any time.
                </p>
                <button type="submit" form="ste-register-form" class="btn-smack" style="width:100%;margin-top:15px;">JOIN THE NETWORK</button>
            <?php else: ?>
                <label>NETWORK STATUS</label>
                <div class="read-only-display highlight-green">REGISTERED</div>
                <label class="mt-20">API KEY</label>
                <div class="read-only-display" style="font-family:monospace; font-size:0.75rem; letter-spacing:0.05em;">
                    <?php echo substr($ste_key, 0, 8); ?>…<?php echo substr($ste_key, -8); ?>
                </div>

                <label class="mt-20">PARTICIPATION</label>
                <div class="lens-input-wrapper">
                    <label>ACTIVE — report bans and receive threat scores</label>
                    <label class="toggle-switch">
                        <input type="checkbox" id="ste_enabled" name="settings[ste_enabled]" value="1"
                               <?php echo $ste_enabled ? 'checked' : ''; ?>>
                        <span class="toggle-slider"></span>
                    </label>
                </div>

                <label class="mt-20">AUTO-BAN THRESHOLD</label>
                <select name="settings[ste_auto_ban_threshold]" class="styled-select">
                    <?php
                    $thresholds = [
                        'yellow' => 'YELLOW — ban anything flagged (1+ strike)',
                        'orange' => 'ORANGE — ban confirmed threats (2+ strikes)',
                        'red'    => 'RED — ban serious threats (3+ strikes)',
                        'black'  => 'BLACK — ban only the worst offenders (4+ strikes)',
                        'never'  => 'NEVER — receive scores but never auto-ban',
                    ];
                    foreach ($thresholds as $val => $label):
                    ?>
                    <option value="<?php echo $val; ?>" <?php echo $ste_thresh === $val ? 'selected' : ''; ?>>
                        <?php echo $label; ?>
                    </option>
                    <?php endforeach; ?>
                </select>
                <span class="dim" style="font-size:0.8rem; display:block; margin-top:6px;">
                    Comments at or above this level are silently rejected. You still see them in Troll Control.
                </span>

                <label class="mt-20">SCORE CACHE</label>
                <div class="read-only-display"><?php echo $ste_cursor ? 'Last synced: ' . htmlspecialchars($ste_cursor) : 'Never synced — save settings then sync'; ?></div>
                <div class="action-grid-dual mt-15">
                    <button type="submit" form="ste-sync-form" class="btn-smack">SYNC SCORES NOW</button>
                    <button type="submit" form="ste-optout-form" class="btn-smack btn-danger"
                            onclick="return confirm('This will remove your site from the network and clear your API key. Continue?')">OPT OUT</button>
                </div>
            <?php endif; ?>
        </div>
        <?php endif; // pimpmobile ?>

        <!-- ============================================================
             COMMUNICATIONS
             ============================================================ -->
        <div class="box">
            <h3>COMMUNICATIONS</h3>
            <p class="dim">Outbound email goes through Brevo's HTTPS API when a key is set — no mail server, no exposed IP, and breach alerts send straight from this box even if the hub is down. Without a key, SnapSmack falls back to PHP mail().</p>
            <div class="dash-grid">

                <div class="lens-input-wrapper">
                    <label>BREVO API KEY <span class="field-tip" data-tip="Brevo (brevo.com) transactional email v3 API key. Leave blank to fall back to PHP mail().">ⓘ</span></label>
                    <input type="password" name="settings[brevo_api_key]" autocomplete="off" value="<?php echo htmlspecialchars($settings['brevo_api_key'] ?? ''); ?>" placeholder="xkeysib-…">
                </div>

                <div class="lens-input-wrapper">
                    <label>SENDER EMAIL <span class="field-tip" data-tip="The verified From address for outbound mail. Must be a sender Brevo has verified for your domain.">ⓘ</span></label>
                    <input type="email" name="settings[email_from]" value="<?php echo htmlspecialchars($settings['email_from'] ?? ''); ?>" placeholder="noreply@yourdomain.tld">
                </div>

                <div class="lens-input-wrapper">
                    <label>SENDER NAME <span class="field-tip" data-tip="Display name shown on outbound mail.">ⓘ</span></label>
                    <input type="text" name="settings[email_from_name]" value="<?php echo htmlspecialchars($settings['email_from_name'] ?? ($settings['site_name'] ?? '')); ?>" placeholder="<?php echo htmlspecialchars($settings['site_name'] ?? 'SnapSmack'); ?>">
                </div>

                <div class="lens-input-wrapper">
                    <label>BREACH ALERT EMAIL <span class="field-tip" data-tip="Where SMACKBACK file-integrity breach alerts are sent. Falls back to the admin email if blank.">ⓘ</span></label>
                    <input type="email" name="settings[smackback_alert_email]" value="<?php echo htmlspecialchars($settings['smackback_alert_email'] ?? ''); ?>" placeholder="you@yourdomain.tld">
                </div>

            </div>
        </div>

        <div id="brevo-test">
            <h3>TEST BREVO EMAIL</h3>
            <p>Uses saved communications settings. Save changes first. Sends one labelled test without changing your configuration.</p>
            <label for="brevo-test-recipient">TEST RECIPIENT</label>
            <input type="email" id="brevo-test-recipient" name="brevo_test_recipient" form="brevo-test-form" required>
            <button type="submit" form="brevo-test-form" class="master-update-btn">SEND TEST EMAIL</button>
            <?php if ($brevo_test_flash !== ''): ?>
                <p role="status"><?php echo htmlspecialchars($brevo_test_flash, ENT_QUOTES, 'UTF-8'); ?></p>
            <?php endif; ?>
        </div>
        <button type="submit" name="save_settings" class="master-update-btn">SAVE CONFIGURATION</button>

    </form>

    <!-- Action forms outside #config-form to avoid illegal nesting.
         Buttons above reference these by form="id". -->
    <form method="POST" id="brevo-test-form"><input type="hidden" name="brevo_test" value="1"><?php csrf_field(); ?></form>
    <form method="POST" id="ste-register-form"><input type="hidden" name="ste_action" value="register"></form>
    <form method="POST" id="ste-sync-form"><input type="hidden" name="ste_action" value="sync_now"></form>
    <form method="POST" id="ste-optout-form"><input type="hidden" name="ste_action" value="optout"></form>
</div>

<?php
// ── AI spending-cap modal (liability: confirm a cap on per-use AI billing) ──
// Prompt once per provider when a billable key is present and the cap hasn't been
// confirmed (or a 1-week defer has lapsed). State lives in snap_settings:
// ai_spendcap_ack_<prov> = '1' | ai_spendcap_defer_<prov> = <unix expiry>.
$_sc_provider = $settings['ai_provider'] ?? 'none';
$_sc_keymap   = ['claude' => 'ai_key_claude', 'gemini' => 'ai_key_gemini', 'openai' => 'ai_key_openai', 'deepseek' => 'ai_key_deepseek', 'kimi' => 'ai_key_kimi'];
$_sc_keyname  = $_sc_keymap[$_sc_provider] ?? '';
$_sc_haskey   = $_sc_keyname !== '' && trim((string)($settings[$_sc_keyname] ?? '')) !== '';
$_sc_acked    = (string)($settings['ai_spendcap_ack_' . $_sc_provider] ?? '') === '1';
$_sc_deferred = (int)($settings['ai_spendcap_defer_' . $_sc_provider] ?? 0) > time();
$_sc_accepted = ($settings['ai_cost_accepted'] ?? '') === '1';
$ai_spendcap_prompt = $_sc_accepted && ($_sc_provider !== 'none') && $_sc_haskey && !$_sc_acked && !$_sc_deferred;
$_sc_labels   = ['claude' => 'Anthropic (Claude)', 'gemini' => 'Google (Gemini)', 'openai' => 'OpenAI', 'deepseek' => 'DeepSeek', 'kimi' => 'Kimi (Moonshot)'];
$_sc_caps     = [
    'claude' => 'https://console.anthropic.com/settings/limits',
    'gemini' => 'https://console.cloud.google.com/billing/budgets',
    'openai' => 'https://platform.openai.com/settings/organization/limits',
    'deepseek' => 'https://platform.deepseek.com/usage',
    'kimi' => 'https://platform.moonshot.ai/console/account',
];
$_sc_label    = $_sc_labels[$_sc_provider] ?? 'your AI provider';
$_sc_capurl   = $_sc_caps[$_sc_provider] ?? '';
?>
<div id="ai-spendcap-modal" data-prompt="<?php echo $ai_spendcap_prompt ? '1' : '0'; ?>"
     data-provider="<?php echo htmlspecialchars($_sc_provider); ?>"
     style="display:none; position:fixed; inset:0; z-index:9999; background:rgba(0,0,0,.65);
            align-items:center; justify-content:center;">
  <div style="background:var(--color-panel,#2a2a2a); color:var(--color-text,#eee); max-width:440px;
              width:90%; padding:24px 26px; border-radius:10px; box-shadow:0 12px 40px rgba(0,0,0,.6);">
    <h3 style="margin:0 0 12px;">Set a spending cap first</h3>
    <p style="margin:0 0 10px; line-height:1.5;">
      You've added a <strong><?php echo htmlspecialchars($_sc_label); ?></strong> API key. That service
      bills <strong>per use</strong> — an uncapped key can run up a surprise bill if something loops or the key leaks.
    </p>
    <p style="margin:0 0 18px; line-height:1.5;">
      Please confirm you've set a spending / budget cap on your account.
      <?php if ($_sc_capurl): ?>
        <a href="<?php echo htmlspecialchars($_sc_capurl); ?>" target="_blank" rel="noopener">Where to set it →</a>
      <?php endif; ?>
    </p>
    <div style="display:flex; gap:10px; justify-content:flex-end;">
      <button type="button" id="ai-spendcap-defer" class="btn-smack btn-smack--sm">DEFER 1 WEEK</button>
      <button type="button" id="ai-spendcap-confirm" class="btn-smack btn-smack--sm">CONFIRM</button>
    </div>
  </div>
</div>

<script>
// Akismet key test button
(function () {
    var btn = document.getElementById('akismet-test-btn');
    if (!btn) return;
    btn.addEventListener('click', function () {
        var key = document.querySelector('input[name="settings[akismet_key]"]').value.trim();
        var result = document.getElementById('akismet-test-result');
        if (!key) {
            result.style.display = '';
            result.style.color = '#aaa';
            result.textContent = 'Enter a key first.';
            return;
        }
        btn.disabled = true;
        btn.textContent = 'TESTING…';
        result.style.display = 'none';
        var fd = new FormData();
        fd.append('action', 'akismet_test');
        fd.append('key', key);
        fetch('smack-settings.php', { method: 'POST', body: fd,
            headers: { 'X-Requested-With': 'XMLHttpRequest' } })
        .then(function (r) { return r.json(); })
        .then(function (d) {
            result.style.display = '';
            result.style.color = d.ok ? '#4caf50' : '#e74c3c';
            result.textContent = d.message;
        })
        .catch(function () {
            result.style.display = '';
            result.style.color = '#e74c3c';
            result.textContent = 'Request failed — check console.';
        })
        .finally(function () {
            btn.disabled = false;
            btn.textContent = 'TEST KEY';
        });
    });
})();
</script>

<script>
// Toggle homepage sub-controls based on homepage mode.
var homepageMode = document.getElementById('homepage-mode-select');
if (homepageMode) {
    homepageMode.addEventListener('change', function() {
        var v           = this.value;
        var picker      = document.getElementById('homepage-page-picker');
        var blogSlug    = document.getElementById('homepage-blog-slug');
        var landingOnly = document.getElementById('homepage-landing-only');
        var archiveOpts = document.getElementById('homepage-archive-options');
        if (picker)      picker.classList.toggle('d-none', v !== 'static_page');
        // Blog slug applies when homepage isn't latest_post AND isn't archive
        // (archive lives at the fixed /archive route, no slug needed).
        if (blogSlug)    blogSlug.classList.toggle('d-none', v === 'latest_post' || v === 'archive');
        if (landingOnly) landingOnly.classList.toggle('d-none', v !== 'skin_landing' && v !== 'static_page');
        if (archiveOpts) archiveOpts.classList.toggle('d-none', v !== 'archive');
    });
}

// Toggle thumb style sub-option inside archive options.
var archiveLayout = document.getElementById('archive-layout-select');
if (archiveLayout) {
    archiveLayout.addEventListener('change', function() {
        var wrap = document.getElementById('archive-thumb-style-wrap');
        if (wrap) wrap.classList.toggle('d-none', this.value !== 'thumbs');
    });
}
</script>

<script>
// Show/hide API key field based on provider selection.
(function () {
    var sel    = document.getElementById('ai-provider-select');
    var testBtn = document.getElementById('ai-test-btn');
    var testRes = document.getElementById('ai-test-result');
    if (!sel) return;

    sel.addEventListener('change', function () {
        document.querySelectorAll('.ai-key-field').forEach(function (el) {
            el.style.display = (el.dataset.provider === sel.value) ? '' : 'none';
        });
        if (testBtn) testBtn.style.display = sel.value !== 'none' ? 'inline-block' : 'none';
        if (testRes) testRes.textContent = '';
    });

    if (testBtn) {
        testBtn.addEventListener('click', function () {
            testRes.textContent = 'Testing…';
            testRes.style.color = '';

            // Gather current form values so the test works before saving
            var provider   = sel.value;
            var keyFieldId = { claude: 'ai_key_claude_input', gemini: 'ai_key_gemini_input', openai: 'ai_key_openai_input', deepseek: 'ai_key_deepseek_input', kimi: 'ai_key_kimi_input' }[provider] || '';
            var keyField   = keyFieldId ? document.getElementById(keyFieldId) : null;
            var apiKey     = keyField ? keyField.value.trim() : '';

            var fd = new FormData();
            fd.append('provider', provider);
            fd.append('api_key',  apiKey);

            fetch('smack-ai-test.php', { method: 'POST', headers: { 'X-Requested-With': 'XMLHttpRequest' }, body: fd })
                .then(function (r) { return r.json(); })
                .then(function (d) {
                    testRes.textContent = d.ok ? '✓ ' + d.message : '✗ ' + d.error;
                    testRes.style.color = d.ok ? 'var(--color-ok, #4caf50)' : 'var(--color-danger, #e05252)';
                })
                .catch(function () {
                    testRes.textContent = '✗ Request failed';
                    testRes.style.color = 'var(--color-danger, #e05252)';
                });
        });
    }
}());
</script>
<script src="assets/js/ss-ai-spendcap.js?v=<?php echo time(); ?>"></script>
<script src="assets/js/ss-engine-admin-ui.js?v=<?php echo time(); ?>"></script>
<?php if ($og_picker_assets !== []): ?>
<div id="ss-asset-picker-overlay" class="asset-picker-overlay d-none">
    <div class="asset-picker-modal">
        <div class="asset-picker-header">
            <span>SELECT IMAGE FROM LIBRARY</span>
            <button type="button" id="asset-picker-close" aria-label="Close image picker">&times;</button>
        </div>
        <div class="asset-picker-grid" id="asset-picker-grid"
             data-assets="<?php echo htmlspecialchars(json_encode($og_picker_assets, JSON_INVALID_UTF8_SUBSTITUTE), ENT_QUOTES, 'UTF-8'); ?>"
             data-base-url="<?php echo htmlspecialchars(BASE_URL, ENT_QUOTES, 'UTF-8'); ?>"></div>
    </div>
</div>
<script src="assets/js/smack-asset-picker.js?v=<?php echo SNAPSMACK_VERSION_SHORT; ?>"></script>
<?php endif; ?>
<?php include 'core/admin-footer.php'; ?>
<?php // ===== SNAPSMACK EOF =====
