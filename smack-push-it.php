<?php
/**
 * SNAPSMACK - Push It (Push It Real Good)
 *
 * Hub-side control over which settings are pushed to spokes and whether
 * the hub owns that setting fleet-wide. When hub_controls is ON for a
 * group, the spoke's corresponding settings UI is locked/hidden.
 */

/**
 * SNAPSMACK_EOF_HEADER
 *     <?php // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 * Missing or different = truncated/corrupted. Restore before saving.
 */


require_once 'core/auth-smack.php';

if (!isset($settings)) {
    $settings = $pdo->query("SELECT setting_key, setting_val FROM snap_settings")
                    ->fetchAll(PDO::FETCH_KEY_PAIR);
}

// ─── HUB GUARD — spoke admins have nothing to push ───────────────────────────
if (($settings['multisite_role'] ?? '') !== 'hub') {
    header('Location: smack-multisite.php');
    exit;
}

$spokes = $pdo->query("
    SELECT id, site_url, site_name, api_key_local
    FROM snap_multisite_nodes
    WHERE role = 'spoke' AND status = 'active'
    ORDER BY site_name ASC
")->fetchAll(PDO::FETCH_ASSOC);

// ─── PUSH GROUPS ─────────────────────────────────────────────────────────────
// Each group pushes its settings + its hub_controls flag.
// hub_controls_[group] = '1' → spoke locks that section
// hub_controls_[group] = '0' → spoke unlocks that section

$push_group_keys = [
    'timezone'  => ['timezone', 'date_format',          'hub_controls_timezone'],
    'imagesize' => ['image_max_resolution', 'max_width_landscape', 'max_height_portrait', 'max_long_edge', 'image_resize_enabled', 'hub_controls_imagesize'],
    'akismet'   => ['akismet_key',                       'hub_controls_akismet'],
    // BILLABLE: provider + API keys + cost-acceptance (arms paid enrichment on the
    // spoke). Kept deliberately separate from the free crawler policy below so a
    // push meant to open the crawler door can NEVER silently start billing.
    'ai'        => ['ai_provider', 'ai_key_claude', 'ai_key_gemini', 'ai_key_openai', 'ai_key_deepseek', 'ai_key_kimi', 'ai_gemini_model', 'ai_openai_model', 'ai_deepseek_model', 'ai_kimi_model', 'ai_cost_accepted', 'hub_controls_ai'],
    // FREE: the AI-crawler directive only (meta tag + robots.txt). No keys, no cost.
    'aicrawl'   => ['ai_training_policy', 'hub_controls_aicrawl'],
    'smackback' => ['smackback_enabled', 'smackback_mode', 'hub_controls_smackback'],
    'comments'  => ['global_comments_enabled',           'hub_controls_comments'],
    'email'     => ['site_email', 'admin_email', 'email_from', 'email_from_name', 'brevo_api_key', 'hub_controls_email'],
    'footer'    => ['footer_slot_copyright', 'footer_slot_copyright_custom', 'footer_slot_theme', 'footer_slot_theme_custom', 'hub_controls_footer'],
    'netalert'  => ['network_alert_receive', 'network_alert_send', 'hub_controls_netalert'],
    // Social dock: enable + appearance + every profile URL. Your profiles are the
    // same across the fleet, so push once from here to all spokes.
    'socialdock' => [
        'social_dock_enabled',
        'social_dock_position', 'social_dock_color_light', 'social_dock_color_dark',
        'social_dock_color_mode', 'social_dock_icon_style', 'social_dock_shadow', 'social_dock_opacity',
        'social_dock_flickr', 'social_dock_smugmug', 'social_dock_instagram', 'social_dock_facebook',
        'social_dock_youtube', 'social_dock_500px', 'social_dock_vero', 'social_dock_threads',
        'social_dock_mastodon', 'social_dock_bluesky', 'social_dock_pinterest',
        'social_dock_tumblr', 'social_dock_deviantart', 'social_dock_behance', 'social_dock_linktree',
        'social_dock_pixelfed', 'social_dock_email', 'social_dock_website',
        'social_dock_own_fedi',
        'hub_controls_socialdock',
    ],
];

// ─── FLEET IMAGE-SIZE PRESET ─────────────────────────────────────────────────
/**
 * Map a fleet image-size preset to the exact settings values it writes on the hub
 * (and then pushes to the fleet). Pure + testable so a key-name drift can't silently
 * drop a field from the push. Empty/unknown preset -> [] (no change).
 *
 * 4K = 3840, Full HD = 1920, applied to the LONG EDGE in either orientation
 * (symmetric box, Sean 2026-09-01). Writes the ingest preset, the legacy pair, the
 * canonical long-edge the desktop tools read, and forces resize-on. Downscale-only.
 */
function pushit_size_preset_vals(string $preset): array {
    if (!in_array($preset, ['4k', 'fullhd'], true)) return [];
    $edge = $preset === '4k' ? 3840 : 1920;
    return [
        'image_max_resolution' => $preset,        // matches image-ingest.php's preset (4k/fullhd)
        'max_width_landscape'  => (string)$edge,
        'max_height_portrait'  => (string)$edge,  // symmetric long-edge box
        'max_long_edge'        => (string)$edge,  // canonical field the desktop tools read
        'image_resize_enabled' => '1',            // ensure downscaling is on
    ];
}

// ─── cURL PUSH HELPER ────────────────────────────────────────────────────────
function pushit_push(string $site_url, string $api_key, array $pairs): array {
    $url = rtrim($site_url, '/') . '/api.php?route=multisite/settings/push';
    $ch  = curl_init();
    curl_setopt_array($ch, [
        CURLOPT_URL            => $url,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_TIMEOUT        => 10,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_POSTFIELDS     => http_build_query(['settings' => json_encode($pairs)]),
        CURLOPT_HTTPHEADER     => [
            'Authorization: Bearer ' . $api_key,
            'Accept: application/json',
        ],
    ]);
    $raw  = curl_exec($ch);
    $err  = curl_error($ch);
    curl_close($ch);
    if ($err) return ['ok' => false, 'error' => $err];
    $json = json_decode($raw, true);
    return is_array($json) ? $json : ['ok' => false, 'error' => 'Bad response'];
}

$group_labels = [
    'timezone' => 'Timezone and date format',
    'imagesize' => 'Maximum image size',
    'akismet' => 'Akismet spam protection',
    'ai' => 'AI enrichment (billable)',
    'aicrawl' => 'AI crawler policy',
    'smackback' => 'SMACKBACK file integrity',
    'comments' => 'Global comments',
    'email' => 'Email and communications',
    'footer' => 'Footer copyright and theme',
    'netalert' => 'Network alerts',
    'socialdock' => 'Social dock',
];
$csrf = $_SESSION['csrf_token'] ?? '';
$is_post = $_SERVER['REQUEST_METHOD'] === 'POST';
$valid_post = $is_post && is_string($_POST['csrf'] ?? null) && $csrf !== '' && hash_equals($csrf, $_POST['csrf']);
$step = $valid_post && is_string($_POST['step'] ?? null) ? $_POST['step'] : '';
$choice = $valid_post && is_string($_POST['choice'] ?? null) ? $_POST['choice'] : 'selected';
$requested_groups = array_filter((array)($valid_post ? ($_POST['groups'] ?? []) : []), 'is_string');
$chosen_groups = array_intersect(array_keys($push_group_keys), $requested_groups);
$active_ids = array_map(static fn($spoke) => (string)$spoke['id'], $spokes);
$requested_ids = array_unique(array_filter((array)($valid_post ? ($_POST['spoke_ids'] ?? []) : []), 'is_string'));
$chosen_ids = array_intersect($active_ids, $requested_ids);
$submitted_locks = (array)($valid_post ? ($_POST['hub_controls'] ?? []) : []);
$lock_choice = [];
foreach ($push_group_keys as $group => $keys) {
    $lock_choice[$group] = $valid_post ? isset($submitted_locks[$group]) : ($settings['hub_controls_' . $group] ?? '0') === '1';
}
$preset = $valid_post && is_string($_POST['image_size_preset'] ?? null) ? $_POST['image_size_preset'] : '';
$size_values = pushit_size_preset_vals($preset);
$push_error = $is_post && !$valid_post ? 'This form expired. Reload and preview again.' : '';
$preview = false;
$push_results = [];
$nonce = '';
$targets = [];
$hub_changes = [];
$local_changes = [];
$payloads = [];

// Preview and confirm build the same plan from saved values and active spokes.
// A stale plan must be reviewed again before any local or remote write.
if (in_array($step, ['preview', 'confirm'], true)) {
    if (!in_array($choice, ['selected', 'all', 'register'], true)) {
        $push_error = 'Choose an action and preview again.';
    } else {
        $groups = $choice === 'all' ? array_keys(array_filter($lock_choice)) : $chosen_groups;
        $targets = $choice === 'selected'
            ? array_values(array_filter($spokes, static fn($spoke) => in_array((string)$spoke['id'], $chosen_ids, true)))
            : $spokes;

        if ($choice === 'register') {
            $payloads['register'] = ['network_alert_push_registered' => '0'];
        } else {
            if ($choice === 'all' || in_array('imagesize', $groups, true)) {
                $hub_changes = $size_values;
            }
            foreach ($choice === 'all' ? array_keys($push_group_keys) : $groups as $group) {
                $key = 'hub_controls_' . $group;
                $hub_changes[$key] = $lock_choice[$group] ? '1' : '0';
            }
            $effective_settings = array_replace($settings, $hub_changes);
            foreach ($groups as $group) {
                $payloads[$group] = array_intersect_key($effective_settings, array_flip($push_group_keys[$group]));
            }
        }

        if (!$targets || !$payloads || ($choice === 'selected' && count($requested_ids) !== count($chosen_ids))) {
            $push_error = 'Choose settings and active blogs before previewing.';
        }
    }

    if ($push_error === '') {
        $snapshot = array_map(static fn($spoke) => [(string)$spoke['id'], $spoke['site_url'], $spoke['site_name'], $spoke['api_key_local']], $targets);
        $local_changes = array_filter($hub_changes, static fn($value, $key) => $value !== ($settings[$key] ?? '0'), ARRAY_FILTER_USE_BOTH);
        // Sort fingerprint copies so key order cannot invalidate an unchanged plan.
        $fingerprint_payloads = $payloads;
        foreach ($fingerprint_payloads as $group => $pairs) {
            ksort($pairs, SORT_STRING);
            $fingerprint_payloads[$group] = $pairs;
        }
        $fingerprint_hub = $hub_changes;
        $fingerprint_local = $local_changes;
        ksort($fingerprint_payloads, SORT_STRING);
        ksort($fingerprint_hub, SORT_STRING);
        ksort($fingerprint_local, SORT_STRING);
        usort($snapshot, static fn(array $left, array $right): int => strcmp($left[0], $right[0]));
        try {
            $fingerprint = hash('sha256', json_encode(
                [$choice, $fingerprint_hub, $fingerprint_local, $fingerprint_payloads, $snapshot],
                JSON_THROW_ON_ERROR
            ));
        } catch (JsonException $error) {
            $fingerprint = '';
        }
        if ($fingerprint === '') {
            $push_error = 'The preview expired or the settings or blogs changed. Preview again.';
        } elseif ($step === 'preview') {
            $nonce = bin2hex(random_bytes(24));
            $_SESSION['fleet_settings_preview'] = ['nonce' => $nonce, 'fingerprint' => $fingerprint, 'expires' => time() + 600];
            $preview = true;
        } else {
            $saved = $_SESSION['fleet_settings_preview'] ?? [];
            $nonce = is_string($_POST['plan_nonce'] ?? null) ? $_POST['plan_nonce'] : '';
            if (($saved['expires'] ?? 0) < time()
                || !hash_equals($saved['nonce'] ?? '', $nonce)
                || !hash_equals($saved['fingerprint'] ?? '', $fingerprint)) {
                $push_error = 'The preview expired or the settings or blogs changed. Preview again.';
            } else {
                require_once 'core/reauth.php';
                $password = is_string($_POST['reauth_password'] ?? null) ? $_POST['reauth_password'] : '';
                $totp = is_string($_POST['reauth_totp'] ?? null) ? $_POST['reauth_totp'] : '';
                $ra = reauth_verify($pdo, $password, $totp);
                if (!$ra['ok']) {
                    $push_error = 'Push blocked — ' . $ra['error'];
                    $preview = true;
                } else {
                    // The PHP session lock serialises concurrent confirmation requests.
                    unset($_SESSION['fleet_settings_preview']);
                    if ($hub_changes) {
                        $pdo->beginTransaction();
                        try {
                            $upsert = $pdo->prepare(
                                "INSERT INTO snap_settings (setting_key, setting_val) VALUES (?, ?)
                                 ON DUPLICATE KEY UPDATE setting_val = VALUES(setting_val)"
                            );
                            foreach ($hub_changes as $key => $value) {
                                $upsert->execute([$key, $value]);
                            }
                            $pdo->commit();
                        } catch (Throwable $error) {
                            $pdo->rollBack();
                            $push_error = 'Could not save hub settings. No push was sent.';
                        }
                    }
                    if ($push_error === '') {
                        foreach ($targets as $spoke) {
                            $outcomes = [];
                            foreach ($payloads as $group => $pairs) {
                                $result = pushit_push($spoke['site_url'], $spoke['api_key_local'], $pairs);
                                $outcomes[$group] = !empty($result['ok']) ? 'Applied' : 'Failed';
                                if (!empty($result['pending_confirmation'])) {
                                    $outcomes[$group] = 'Spoke owner confirmation required';
                                } elseif (!empty($result['ok']) && isset($result['applied']) && is_array($result['applied'])
                                    && array_diff(array_keys($pairs), $result['applied'])) {
                                    $outcomes[$group] = 'Some fields were skipped';
                                }
                            }
                            $push_results[] = ['blog' => $spoke, 'outcomes' => $outcomes];
                        }
                    }
                }
            }
        }
    }
}
if ($step === 'back' && is_string($_POST['plan_nonce'] ?? null)
    && hash_equals($_SESSION['fleet_settings_preview']['nonce'] ?? '', $_POST['plan_nonce'])) {
    unset($_SESSION['fleet_settings_preview']);
}
$group_labels['register'] = 'Network alert re-registration';
$escape = static fn($value): string => htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$field_value = static function (string $key, string $value): string {
    if (str_starts_with($key, 'ai_key_') || in_array($key, ['akismet_key', 'brevo_api_key'], true)) {
        return $value !== '' ? 'Set' : 'Not set';
    }
    if (str_starts_with($key, 'hub_controls_')) {
        return $value === '1' ? 'Set lock' : 'Release lock';
    }
    return $value === '' ? '(blank)' : $value;
};
// ─── PAGE RENDER ─────────────────────────────────────────────────────────────

$page_title = 'Fleet Settings Push';
include 'core/admin-header.php';
include 'core/sidebar.php';
?>

<div class="main">
    <div class="header-row">
        <h2>FLEET SETTINGS PUSH</h2>
    </div>
    <p class="dim mb-4 text-upper ls-2 fleet-push-tagline">Push it real good.</p>
    <div class="signal-control-header mb-20">
        <div class="signal-nav-group">
            <a href="smack-multisite.php"           class="btn-clear">DASHBOARD</a>
            <a href="smack-multisite-comments.php"  class="btn-clear">COMMENTS</a>
            <a href="smack-multisite-posts.php"     class="btn-clear">POSTS</a>
            <a href="smack-multisite-backup.php"    class="btn-clear">BACKUP DOCK</a>
            <a href="smack-multisite-stats.php"     class="btn-clear">STATS</a>
            <a href="smack-multisite-crosspost.php" class="btn-clear">CROSS-POST</a>
            <a href="smack-multisite-blogroll.php"  class="btn-clear">BLOGROLL</a>
            <a href="smack-multisite-settings.php"  class="btn-clear">SETTINGS</a>
            <a href="smack-push-it.php"             class="btn-clear active">FLEET SETTINGS PUSH</a>
        </div>
    </div>

    <?php if (empty($spokes)): ?>
    <div class="box">
        <p class="dim">No active spokes connected. Connect spokes from the <a href="smack-multisite.php">Dashboard</a>.</p>
    </div>
    <?php else: ?>

    <?php if ($push_error !== ''): ?>
    <div class="box" role="alert">
        <p><?php echo $escape($push_error); ?></p>
    </div>
    <?php endif; ?>

    <?php if ($push_results): ?>
    <div class="box" role="status">
        <h3>Push results</h3>
        <ul>
            <?php foreach ($push_results as $row): ?>
            <li>
                <strong><?php echo $escape($row['blog']['site_name'] ?: $row['blog']['site_url']); ?></strong>
                <ul>
                    <?php foreach ($row['outcomes'] as $group => $outcome): ?>
                    <li><?php echo $escape($group_labels[$group]); ?> — <?php echo $escape($outcome); ?></li>
                    <?php endforeach; ?>
                </ul>
            </li>
            <?php endforeach; ?>
        </ul>
    </div>
    <?php endif; ?>

    <?php if ($preview): ?>
    <form method="post" class="box">
        <h3><?php echo match ($choice) {
            'all' => 'Preview Push It All',
            'register' => 'Preview alert re-registration',
            default => 'Preview push',
        }; ?></h3>

        <h4>Recipient blogs</h4>
        <ul>
            <?php foreach ($targets as $spoke): ?>
            <li><?php echo $escape($spoke['site_name'] ?: $spoke['site_url']); ?>
                <span class="dim"><?php echo $escape($spoke['site_url']); ?></span></li>
            <?php endforeach; ?>
        </ul>
        <h4>Fields sent to each recipient</h4>
        <?php foreach ($payloads as $group => $pairs): ?>
        <h5><?php echo $escape($group_labels[$group]); ?></h5>
        <dl>
            <?php foreach ($pairs as $key => $value): ?>
            <dt><?php echo $escape($key); ?></dt>
            <dd><?php echo $escape($field_value($key, (string)$value)); ?></dd>
            <?php endforeach; ?>
        </dl>
        <?php endforeach; ?>
        <?php if (isset($payloads['ai'])): ?>
        <p>AI enrichment sends provider settings and credentials and can enable paid usage.</p>
        <?php endif; ?>
        <?php if ($local_changes): ?>
        <h4>Hub changes</h4>
        <ul>
            <?php foreach ($local_changes as $key => $value): ?>
            <li><?php echo $escape($key); ?> — <?php echo $escape($field_value($key, (string)$value)); ?></li>
            <?php endforeach; ?>
        </ul>
        <?php endif; ?>

        <input type="hidden" name="csrf" value="<?php echo $escape($csrf); ?>">
        <input type="hidden" name="choice" value="<?php echo $escape($choice); ?>">
        <input type="hidden" name="plan_nonce" value="<?php echo $escape($nonce); ?>">
        <input type="hidden" name="image_size_preset" value="<?php echo $escape($preset); ?>">
        <?php foreach ($chosen_groups as $group): ?>
        <input type="hidden" name="groups[]" value="<?php echo $escape($group); ?>">
        <?php endforeach; ?>
        <?php foreach ($chosen_ids as $id): ?>
        <input type="hidden" name="spoke_ids[]" value="<?php echo $escape($id); ?>">
        <?php endforeach; ?>
        <?php foreach (array_keys(array_filter($lock_choice)) as $group): ?>
        <input type="hidden" name="hub_controls[<?php echo $escape($group); ?>]" value="1">
        <?php endforeach; ?>
        <div class="dash-grid mb-16">
            <div class="lens-input-wrapper">
                <label for="fleet-reauth-password">Password</label>
                <input id="fleet-reauth-password" type="password" name="reauth_password" autocomplete="off" required>
            </div>
            <div class="lens-input-wrapper">
                <label for="fleet-reauth-totp">Authenticator code (if enabled)</label>
                <input id="fleet-reauth-totp" type="text" name="reauth_totp" inputmode="numeric" autocomplete="one-time-code">
            </div>
        </div>
        <button type="submit" name="step" value="confirm" class="btn-smack btn-sm">Confirm push</button>
        <button type="submit" name="step" value="back" class="btn-smack btn-sm" formnovalidate>Back to edit</button>
    </form>

    <?php else: ?>
    <div class="box">
        <p class="dim fleet-push-help">
            Toggle <strong>HUB CONTROLS</strong> on a setting group to own it fleet-wide.
            When on, that section is locked on every spoke — spokes can't change it locally.
            When off, spokes manage their own value. Push anytime to sync current hub values.
            <br><br>
            Changes to toggles are saved when you confirm the push.
        </p>
    </div>

    <form method="post">
        <input type="hidden" name="csrf" value="<?php echo $escape($csrf); ?>">
        <input type="hidden" name="step" value="preview">
        <div class="dash-grid dash-grid-2 mb-16">
            <section class="box">
                <h3>Choose settings</h3>
                <p class="dim">Hub controls locks that group on recipient blogs. Clear it to release the lock when pushing that group.</p>
                <table class="data-table dir-table">
                    <thead>
                        <tr><th scope="col">Setting group</th><th scope="col">Send</th><th scope="col">Hub controls</th></tr>
                    </thead>
                    <tbody>
                        <?php foreach ($push_group_keys as $group => $keys): ?>
                        <tr>
                            <th scope="row"><?php echo $escape($group_labels[$group]); ?></th>
                            <td class="dir-flag"><input type="checkbox" name="groups[]" value="<?php echo $escape($group); ?>"
                                aria-label="Send <?php echo $escape($group_labels[$group]); ?>"
                                <?php echo in_array($group, $chosen_groups, true) ? 'checked' : ''; ?>></td>
                            <td class="dir-flag"><input type="checkbox" name="hub_controls[<?php echo $escape($group); ?>]" value="1"
                                aria-label="Hub controls <?php echo $escape($group_labels[$group]); ?>"
                                <?php echo $lock_choice[$group] ? 'checked' : ''; ?>></td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
                <div class="lens-input-wrapper mt-16">
                    <label for="fleet-size-preset">Image size for future uploads</label>
                    <select id="fleet-size-preset" name="image_size_preset">
                        <option value="">Keep current</option>
                        <option value="4k" <?php echo $preset === '4k' ? 'selected' : ''; ?>>4K — 3840 px long edge</option>
                        <option value="fullhd" <?php echo $preset === 'fullhd' ? 'selected' : ''; ?>>Full HD — 1920 px long edge</option>
                    </select>
                </div>
                <a href="smack-multisite-settings.php#copyright-holder-push" class="btn-clear">Push copyright holder only</a>
            </section>
            <section class="box">
                <h3>Choose blogs</h3>
                <table class="data-table dir-table">
                    <thead><tr><th scope="col">Blog</th><th scope="col"><label class="push-select-all">Send
                        <input type="checkbox" id="push-spokes-all" aria-label="Send to every blog in this list"></label></th></tr></thead>
                    <tbody>
                        <?php foreach ($spokes as $spoke): ?>
                        <tr>
                            <th scope="row"><?php echo $escape($spoke['site_name'] ?: $spoke['site_url']); ?></th>
                            <td class="dir-flag"><input type="checkbox" name="spoke_ids[]" value="<?php echo $escape($spoke['id']); ?>"
                                aria-label="Send to <?php echo $escape($spoke['site_name'] ?: $spoke['site_url']); ?>"
                                <?php echo in_array((string)$spoke['id'], $chosen_ids, true) ? 'checked' : ''; ?>></td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </section>
        </div>
        <div class="mb-16">
            <button type="submit" name="choice" value="selected" class="btn-smack btn-sm">Preview push</button>
        </div>
        <div class="box">
            <h3>Fleet shortcuts</h3>
            <p class="dim">Push It All sends every group marked Hub controls to all active blogs.</p>
            <button type="submit" name="choice" value="all" class="btn-smack btn-sm">Push It All</button>
            <p class="dim">Reset alert registration on all active blogs so they re-register on their next admin visit.</p>
            <button type="submit" name="choice" value="register" class="btn-smack btn-sm">Preview alert re-registration</button>
        </div>
    </form>
    <?php endif; ?>
    <?php endif; ?>
</div>

<script>
// Select all / none for CHOOSE BLOGS (Sean, PM 13730): one tick sends to every
// blog listed. Copied from the batch select on smack-manage.php: the header box
// sets every row, and shows part-ticked when only some rows are ticked.
(function () {
    var all = document.getElementById('push-spokes-all');
    if (!all) return;
    var rows = function () { return document.querySelectorAll('input[name="spoke_ids[]"]'); };
    function sync() {
        var boxes = rows(), ticked = 0;
        boxes.forEach(function (cb) { if (cb.checked) ticked++; });
        all.checked = boxes.length > 0 && ticked === boxes.length;
        all.indeterminate = ticked > 0 && ticked < boxes.length;
    }
    all.addEventListener('change', function () {
        rows().forEach(function (cb) { cb.checked = all.checked; });
        sync();
    });
    rows().forEach(function (cb) { cb.addEventListener('change', sync); });
    sync();
})();
</script>
<?php include 'core/admin-footer.php'; ?>
<?php // ===== SNAPSMACK EOF =====
