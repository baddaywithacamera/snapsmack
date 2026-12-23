<?php
/**
 * SNAPSMACK - Fleet Settings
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
smack_require_admin();
require_once __DIR__ . '/core/ai-provider.php';
require_once __DIR__ . '/core/login-address.php';
require_once __DIR__ . '/core/fleet-login-pending.php';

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
    'footer'    => ['footer_copyright_holder', 'footer_slot_copyright', 'footer_slot_copyright_custom', 'footer_slot_theme', 'footer_slot_theme_custom', 'hub_controls_footer'],
    'downloads' => ['download_link_required', 'download_default_mode'],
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

/**
 * A lock-only change sends just the flag, even when Send is unchecked.
 * This lets an unlock reach a blog without replacing its settings.
 */
function fleet_settings_plan(array $group_keys, array $settings, array $groups, array $locks, array $size_values): array {
    $hub_changes = in_array('imagesize', $groups, true) ? $size_values : [];
    $lock_changes = [];
    foreach ($locks as $group => $locked) {
        $key = 'hub_controls_' . $group;
        $value = $locked ? '1' : '0';
        if ($value !== (string)($settings[$key] ?? '0') || in_array($group, $groups, true)) {
            $lock_changes[$group] = [$key => $value];
            $hub_changes[$key] = $value;
        }
    }

    $effective_settings = array_replace(
        ['download_link_required' => '0', 'download_default_mode' => 'per_post'],
        $settings,
        $hub_changes
    );
    $payloads = $lock_changes;
    foreach ($groups as $group) {
        $payloads[$group] = array_intersect_key($effective_settings, array_flip($group_keys[$group]));
        if ($group === 'ai') {
            $payloads[$group]['ai_gemini_model'] = snap_ai_gemini_model($effective_settings['ai_gemini_model'] ?? '');
        }
    }
    return [$hub_changes, array_filter($payloads)];
}

function fleet_settings_targets(array $spokes, array $ids): array {
    return array_values(array_filter($spokes, static fn($spoke) => in_array((string)$spoke['id'], $ids, true)));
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
    if ($err) return ['ok' => false, 'error' => $err];
    $json = json_decode($raw, true);
    return is_array($json) ? $json : ['ok' => false, 'error' => 'Bad response'];
}

/**
 * Check-then-commit rotation for the blogs the owner selected (SS-2070).
 * A selected blog that is offline, does not have the feature, or refuses the
 * address is reported by name and reason; the other selected blogs still
 * rotate. If no selected blog passes the check, nothing changes, the hub
 * included. After a rotation that changed the hub, every active blog not
 * updated is listed as pending, selected or not; a run that changes nothing
 * leaves the stored list as it was. Returns [error, one outcome per selected
 * blog keyed by blog id ({name, url, text}), applied].
 */
function fleet_settings_rotate_login(PDO $pdo, array $settings, array $targets, array $spokes, string $slug, int $interval): array {
    $call = static function (array $spoke, string $action, array $payload): array {
        $url = rtrim((string)$spoke['site_url'], '/') . '/api.php?route=multisite/login-address/' . $action;
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 8,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HTTPHEADER => [
                'Authorization: Bearer ' . (string)$spoke['api_key_local'],
                'Content-Type: application/json',
            ],
            CURLOPT_POSTFIELDS => json_encode($payload),
        ]);
        $response = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $data = is_string($response) ? json_decode($response, true) : null;
        return [$status, is_array($data) ? $data : []];
    };
    $pending = [];
    $outcomes = [];
    $passed = [];
    $say = static function (array $spoke, string $text) use (&$outcomes): void {
        $outcomes[(int)$spoke['id']] = ['name' => (string)($spoke['site_name'] ?: $spoke['site_url']), 'url' => (string)$spoke['site_url'], 'text' => $text];
    };
    // Before every request, the blog must still be the same active connection
    // that was approved (same id, address and key), as for the resend. A blog
    // removed, moved or re-keyed during the run gets nothing more.
    $changed = 'Not sent — this blog was disconnected or its connection changed while this ran.';
    foreach ($targets as $spoke) {
        $url = $spoke['site_url'];
        $id = (int)$spoke['id'];
        if (!fleet_settings_spoke_unchanged($pdo, $spoke)) {
            $pending[$id] = ['id' => $id, 'site_url' => $url, 'site_name' => $spoke['site_name'], 'reason' => 'changed'];
            $say($spoke, $changed);
            continue;
        }
        [$status, $data] = $call($spoke, 'check', ['slug' => $slug]);
        if ($status === 0) {
            $pending[$id] = ['id' => $id, 'site_url' => $url, 'site_name' => $spoke['site_name'], 'reason' => 'offline'];
            $say($spoke, 'Offline — still using the old address');
        } elseif ($status === 404) {
            $pending[$id] = ['id' => $id, 'site_url' => $url, 'site_name' => $spoke['site_name'], 'reason' => 'unsupported'];
            $say($spoke, 'Not sent — unsupported endpoint: this blog does not offer the fleet login address. Update the blog before including it in a future rotation.');
        } elseif ($status >= 400 || empty($data['ok'])) {
            $pending[$id] = ['id' => $id, 'site_url' => $url, 'site_name' => $spoke['site_name'], 'reason' => 'refused'];
            $say($spoke, 'Not sent — refused: ' . (is_string($data['error'] ?? null) && $data['error'] !== '' ? $data['error'] : 'the blog did not accept the address (HTTP ' . $status . ')'));
        } else {
            $passed[] = $spoke;
        }
    }
    if (!$passed) {
        return ['No selected blog accepted the address. Nothing was changed, on the hub or on any blog.', $outcomes, false];
    }
    // This request's rotation: the time the hub saves it, and which address.
    $rotation_at = time();
    $rotation = [(string)$rotation_at, hash('sha256', $slug)];
    try {
        $pdo->beginTransaction();
        snapsmack_login_fleet_apply($pdo, $slug, $interval, (string)($settings['site_url'] ?? ''), (string)($settings['site_name'] ?? 'Hub'), $rotation_at);
        $pdo->commit();
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        foreach ($passed as $spoke) {
            $say($spoke, 'Not sent — the hub could not save its own new address, so no blog was told to change');
        }
        return ['Could not save the hub login address. No blog rotation was sent.', $outcomes, false];
    }
    foreach ($passed as $spoke) {
        $id = (int)$spoke['id'];
        $url = $spoke['site_url'];
        if (!fleet_settings_spoke_unchanged($pdo, $spoke)) {
            $pending[$id] = ['id' => $id, 'site_url' => $url, 'site_name' => $spoke['site_name'], 'reason' => 'changed'];
            $say($spoke, $changed);
            continue;
        }
        [$status, $data] = $call($spoke, 'commit', ['slug' => $slug, 'interval_months' => $interval]);
        if ($status === 0 || $status >= 400 || empty($data['ok'])) {
            $pending[$id] = ['id' => $id, 'site_url' => $url, 'site_name' => $spoke['site_name'], 'reason' => 'commit_failed'];
            $say($spoke, 'Could not confirm — the blog passed the check but did not confirm the change'
                . (is_string($data['error'] ?? null) && $data['error'] !== '' ? ': ' . $data['error'] : ''));
        } else {
            $say($spoke, 'Updated');
        }
    }
    // Active blogs that were not selected keep their older address too.
    $chosen = array_map(static fn($spoke) => (int)$spoke['id'], $targets);
    foreach ($spokes as $spoke) {
        $id = (int)$spoke['id'];
        if (!in_array($id, $chosen, true)) {
            $pending[$id] = ['id' => $id, 'site_url' => $spoke['site_url'], 'site_name' => $spoke['site_name'], 'reason' => 'not_selected'];
        }
    }
    // Each entry records the rotation THIS request saved (time and address
    // identity), so the current address can only ever be sent again for it.
    foreach ($pending as $id => $entry) {
        $pending[$id]['rotation'] = $rotation[0];
        $pending[$id]['address'] = $rotation[1];
    }
    // Written only while this request's rotation is still the hub's current one;
    // a newer rotation that finished meanwhile keeps its own list.
    $written = fleet_settings_update_pending($pdo, static fn(array $list, array $ls): ?array =>
        fleet_settings_rotation_id($ls) === $rotation ? array_values($pending) : null);
    if ($written === null) {
        return ['A newer rotation finished while this one ran, so its pending-blog list was kept. Use the results below.', $outcomes, true];
    }
    if ($written === false) {
        return ['The hub rotated, but the pending-blog list could not be saved. Use the results below.', $outcomes, true];
    }
    return ['', $outcomes, true];
}

/**
 * Blogs that missed the hub's CURRENT rotation and are still active (SS-2070 F3).
 * Only entries stamped with the hub's current rotation (its save time and
 * address identity) AND the blog's recorded address qualify; an entry from an
 * older rotation, or one written before entries were stamped, never does.
 * Returns the matching active spoke rows.
 */
function fleet_settings_resend_eligible(array $ls, array $spokes): array {
    $rotation = fleet_settings_rotation_id($ls);
    if (!snapsmack_login_fleet_enabled($ls) || $rotation[0] === '' || $rotation[0] === '0' || snapsmack_login_slug($ls) === '') {
        return [];
    }
    $pending = json_decode((string)($ls['fleet_login_pending_spokes'] ?? '[]'), true);
    $pending = is_array($pending) ? array_filter($pending, 'is_array') : [];
    return array_values(array_filter($spokes, static function ($spoke) use ($pending, $rotation): bool {
        foreach ($pending as $entry) {
            if (fleet_settings_entry_waits($entry, $spoke, $rotation)) {
                return true;
            }
        }
        return false;
    }));
}

/**
 * Send the hub's existing fleet login address again to blogs that missed the
 * current rotation (SS-2070 F3). Nothing changes on the hub. For each blog:
 * a fresh read of the blog's own address decides "Already has it" (exact
 * match only); a failed read is a refusal. Otherwise the blog checks and then
 * commits, exactly as in a rotation. A blog that took the address, or already
 * had it, leaves the pending list; every other blog stays on it.
 * Returns [error, one outcome per blog keyed by blog id ({name, url, text})].
 */
function fleet_settings_resend_login(PDO $pdo, array $ls, array $targets): array {
    $slug = snapsmack_login_slug($ls);
    $interval = (int)($ls['fleet_login_interval_months'] ?? 1);
    $request = static function (array $spoke, string $route, ?array $payload): array {
        $ch = curl_init(rtrim((string)$spoke['site_url'], '/') . '/api.php?route=' . $route);
        $options = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 8,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . (string)$spoke['api_key_local'], 'Content-Type: application/json'],
        ];
        if ($payload === null) {
            $options[CURLOPT_HTTPGET] = true;
        } else {
            $options[CURLOPT_POST] = true;
            $options[CURLOPT_POSTFIELDS] = json_encode($payload);
        }
        curl_setopt_array($ch, $options);
        $response = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $data = is_string($response) ? json_decode($response, true) : null;
        return [$status, is_array($data) ? $data : []];
    };
    $rotation = fleet_settings_rotation_id($ls);
    // Before every request: the blog must still be the same active connection
    // that was approved (same id, address and key), fleet login must still be
    // on (the owner can turn it off mid-run), the hub's rotation must
    // still be the one being sent, and this blog must still be waiting for it
    // (another resend may have resolved it). Reads the hub's saved state, not
    // this request's snapshot.
    $still = static function (array $spoke) use ($pdo, $rotation): string {
        if (!fleet_settings_spoke_unchanged($pdo, $spoke)) {
            return 'Not sent — this blog was disconnected or its connection changed while this ran. Preview again.';
        }
        $now = snapsmack_login_settings($pdo);
        if (!snapsmack_login_fleet_enabled($now)) {
            return 'Not sent — fleet login was turned off on this hub while this ran.';
        }
        if (fleet_settings_rotation_id($now) !== $rotation) {
            return 'Not sent — the hub\'s login address changed while this ran. Preview again.';
        }
        $pending = json_decode((string)($now['fleet_login_pending_spokes'] ?? '[]'), true);
        foreach (is_array($pending) ? array_filter($pending, 'is_array') : [] as $entry) {
            if (fleet_settings_entry_waits($entry, $spoke, $rotation)) {
                return '';
            }
        }
        return 'Not sent — this blog is no longer waiting for the current address.';
    };
    $outcomes = [];
    $resolved = [];
    foreach ($targets as $spoke) {
        $id = (int)$spoke['id'];
        $line = static fn(string $text): array => ['name' => (string)($spoke['site_name'] ?: $spoke['site_url']), 'url' => (string)$spoke['site_url'], 'text' => $text];
        if (($stop = $still($spoke)) !== '') {
            $outcomes[$id] = $line($stop);
            continue;
        }
        [$status, $data] = $request($spoke, 'multisite/login-address', null);
        if ($status !== 200 || empty($data['ok']) || !is_string($data['login_slug'] ?? null)) {
            $outcomes[$id] = $line('Refused — could not read the blog\'s current address' . ($status === 0 ? ' (offline)' : ' (HTTP ' . $status . ')'));
            continue;
        }
        if (hash_equals($slug, $data['login_slug'])) {
            $outcomes[$id] = $line('Already has it');
            $resolved[] = $spoke;
            continue;
        }
        if (($stop = $still($spoke)) !== '') {
            $outcomes[$id] = $line($stop);
            continue;
        }
        [$status, $data] = $request($spoke, 'multisite/login-address/check', ['slug' => $slug]);
        if ($status === 0 || $status >= 400 || empty($data['ok'])) {
            $outcomes[$id] = $line('Refused: ' . (is_string($data['error'] ?? null) && $data['error'] !== '' ? $data['error'] : 'the blog did not accept the address' . ($status === 0 ? ' (offline)' : ' (HTTP ' . $status . ')')));
            continue;
        }
        if (($stop = $still($spoke)) !== '') {
            $outcomes[$id] = $line($stop);
            continue;
        }
        [$status, $data] = $request($spoke, 'multisite/login-address/commit', ['slug' => $slug, 'interval_months' => $interval]);
        if ($status === 0 || $status >= 400 || empty($data['ok'])) {
            $outcomes[$id] = $line('Could not confirm — the blog passed the check but did not confirm the change'
                . (is_string($data['error'] ?? null) && $data['error'] !== '' ? ': ' . $data['error'] : ''));
            continue;
        }
        $outcomes[$id] = $line('Updated');
        $resolved[] = $spoke;
    }
    if ($resolved) {
        // Remove only the resolved blogs' entries for this rotation, from the
        // list as it is stored now, and only if this rotation is still current.
        $written = fleet_settings_update_pending($pdo, static function (array $list, array $now) use ($resolved, $rotation): ?array {
            if (fleet_settings_rotation_id($now) !== $rotation) {
                return null;
            }
            return array_values(array_filter($list, static function ($entry) use ($resolved, $rotation): bool {
                foreach ($resolved as $spoke) {
                    if (is_array($entry) && fleet_settings_entry_waits($entry, $spoke, $rotation)) {
                        return false;
                    }
                }
                return true;
            }));
        });
        if ($written === null) {
            return ['The hub\'s login address changed while this ran, so the newer pending-blog list was kept. Use the results below.', $outcomes];
        }
        if ($written === false) {
            return ['The pending-blog list could not be updated. Use the results below.', $outcomes];
        }
    }
    return ['', $outcomes];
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
    'downloads' => 'Downloads',
    'netalert' => 'Network alerts',
    'socialdock' => 'Social dock',
];
$group_edit_pages = [
    'timezone' => 'smack-settings.php',
    'imagesize' => 'smack-globalvibe.php',
    'akismet' => 'smack-settings.php',
    'ai' => 'smack-settings.php',
    'aicrawl' => 'smack-settings.php',
    'smackback' => 'smack-back.php',
    'comments' => 'smack-settings.php',
    'email' => 'smack-settings.php',
    'footer' => 'smack-globalvibe.php#footer-copyright-holder',
    'downloads' => 'smack-appearance-solo.php',
    'netalert' => 'smack-back.php',
    'socialdock' => 'smack-social-dock.php',
];
$csrf = $_SESSION['csrf_token'] ?? '';
$is_post = $_SERVER['REQUEST_METHOD'] === 'POST';
$valid_post = $is_post && is_string($_POST['csrf'] ?? null) && $csrf !== '' && hash_equals($csrf, $_POST['csrf']);
$step = $valid_post && is_string($_POST['step'] ?? null) ? $_POST['step'] : '';
$choice = $valid_post && is_string($_POST['choice'] ?? null) ? $_POST['choice'] : 'selected';
$has_settings_selection = $valid_post && $choice !== 'register' && in_array($step, ['preview', 'confirm', 'back'], true);
$requested_groups = array_filter((array)($has_settings_selection ? ($_POST['groups'] ?? []) : []), 'is_string');
$chosen_groups = array_intersect(array_keys($push_group_keys), $requested_groups);
$active_ids = array_map(static fn($spoke) => (string)$spoke['id'], $spokes);
$requested_ids = array_unique(array_filter((array)($has_settings_selection ? ($_POST['spoke_ids'] ?? []) : []), 'is_string'));
$chosen_ids = array_intersect($active_ids, $requested_ids);
$submitted_locks = (array)($has_settings_selection ? ($_POST['hub_controls'] ?? []) : []);
$lock_choice = [];
foreach ($push_group_keys as $group => $keys) {
    $lock_key = 'hub_controls_' . $group;
    if (in_array($lock_key, $keys, true)) {
        $lock_choice[$group] = $has_settings_selection ? isset($submitted_locks[$group]) : ($settings[$lock_key] ?? '0') === '1';
    }
}
$preset = $has_settings_selection && is_string($_POST['image_size_preset'] ?? null) ? $_POST['image_size_preset'] : '';
$size_values = pushit_size_preset_vals($preset);
$push_error = $is_post && !$valid_post ? 'This form expired. Reload and preview again.' : '';
$preview = false;
$push_results = [];
$nonce = '';
$targets = [];
$hub_changes = [];
$local_changes = [];
$payloads = [];
$fleet_ls = snapsmack_login_settings($pdo);
$fleet_months = (int)($fleet_ls['fleet_login_interval_months'] ?? 1);
$fleet_error = '';
$fleet_preview = false;
$fleet_results = [];
$fleet_applied = false;
$fleet_slug = is_string($_POST['fleet_login_slug'] ?? null)
    ? strtolower(trim($_POST['fleet_login_slug'], " /\t\n\r")) : '';
// Blogs ticked for the login address (SS-2070). Every active blog is ticked
// until the owner submits the form; after that only what they ticked counts,
// and nothing ever falls back to every blog.
$fleet_login_step = in_array($step, ['generate_login', 'back_login', 'preview_login', 'confirm_login'], true);
$fleet_chosen_ids = $fleet_login_step
    ? array_values(array_intersect($active_ids, array_unique(array_filter((array)($_POST['fleet_spoke_ids'] ?? []), 'is_string'))))
    : $active_ids;
$fleet_targets = fleet_settings_targets($spokes, $fleet_chosen_ids);
if ($step === 'generate_login') {
    $fleet_slug = snapsmack_login_fleet_suggestion();
} elseif ($step === 'back_login' && is_string($_POST['fleet_nonce'] ?? null)
    && hash_equals($_SESSION['fleet_login_preview']['nonce'] ?? '', $_POST['fleet_nonce'])) {
    unset($_SESSION['fleet_login_preview']);
}
if (in_array($step, ['generate_login', 'back_login'], true)) {
    $selected_interval = filter_var($_POST['fleet_login_interval'] ?? null, FILTER_VALIDATE_INT);
    if (in_array($selected_interval, [1, 2, 3], true)) {
        $fleet_months = $selected_interval;
    }
}

if (in_array($step, ['preview_login', 'confirm_login'], true)) {
    $fleet_months = filter_var($_POST['fleet_login_interval'] ?? null, FILTER_VALIDATE_INT);
    $fleet_error = snapsmack_login_fleet_problem($fleet_slug, __DIR__, $pdo, $fleet_ls);
    if (!in_array($fleet_months, [1, 2, 3], true)) {
        $fleet_months = 1;
        $fleet_error = 'Choose a rotation interval from one to three months.';
    }
    if (!$spokes) {
        $fleet_error = 'No active blogs are connected.';
    } elseif ($fleet_error === '' && !$fleet_targets) {
        $fleet_error = 'No blogs are ticked, so nothing was changed. Tick the blogs that should get the new address.';
    }
    if ($fleet_error === '') {
        $fleet_recipients = array_map(static fn($spoke) => [
            (string)$spoke['id'], $spoke['site_url'], $spoke['site_name'], $spoke['api_key_local'],
        ], $spokes);
        usort($fleet_recipients, static fn($left, $right) => strcmp($left[0], $right[0]));
        $fleet_selected = $fleet_chosen_ids;
        sort($fleet_selected, SORT_STRING);
        // The preview binds the address, the interval, every active blog, the
        // ticked blogs and the hub's current address. Any change needs a fresh preview.
        $fleet_plan = json_encode([
            $fleet_slug, $fleet_months, $fleet_recipients, $fleet_ls['login_slug'] ?? '',
            $settings['site_url'] ?? '', $fleet_selected,
        ]);
        $fleet_fingerprint = is_string($fleet_plan) ? hash('sha256', $fleet_plan) : '';
        if ($fleet_fingerprint === '') {
            $fleet_error = 'Could not prepare the rotation preview. Check the hub and blog settings.';
        } elseif ($step === 'preview_login') {
            $fleet_nonce = bin2hex(random_bytes(24));
            $_SESSION['fleet_login_preview'] = [
                'nonce' => $fleet_nonce, 'fingerprint' => $fleet_fingerprint, 'expires' => time() + 600,
            ];
            $fleet_preview = true;
        } else {
            $saved = $_SESSION['fleet_login_preview'] ?? [];
            $fleet_nonce = is_string($_POST['fleet_nonce'] ?? null) ? $_POST['fleet_nonce'] : '';
            if (($saved['expires'] ?? 0) < time()
                || !hash_equals($saved['nonce'] ?? '', $fleet_nonce)
                || !hash_equals($saved['fingerprint'] ?? '', $fleet_fingerprint)) {
                $fleet_error = 'The preview expired or the blogs changed. Preview the rotation again.';
            } else {
                require_once __DIR__ . '/core/reauth.php';
                $password = is_string($_POST['reauth_password'] ?? null) ? $_POST['reauth_password'] : '';
                $totp = is_string($_POST['reauth_totp'] ?? null) ? $_POST['reauth_totp'] : '';
                $authorization = reauth_verify($pdo, $password, $totp);
                if (!$authorization['ok']) {
                    $fleet_error = 'Rotation blocked — ' . $authorization['error'];
                    $fleet_preview = true;
                } else {
                    unset($_SESSION['fleet_login_preview']);
                    [$fleet_error, $fleet_results, $fleet_applied] = fleet_settings_rotate_login(
                        $pdo, $settings, $fleet_targets, $spokes, $fleet_slug, $fleet_months
                    );
                    $fleet_ls = snapsmack_login_settings($pdo);
                }
            }
        }
    }
}

// ─── RESEND THE CURRENT ADDRESS (SS-2070 F3) ────────────────────────────────
// Only blogs that missed the hub's current rotation, only the hub's own current
// address (never a value from the form), password and 2FA, and a preview bound
// to exactly what is sent.
$fleet_resend_eligible = fleet_settings_resend_eligible($fleet_ls, $spokes);
$fleet_resend_eligible_ids = array_map(static fn($spoke) => (string)$spoke['id'], $fleet_resend_eligible);
$fleet_resend_step = in_array($step, ['preview_resend', 'confirm_resend', 'back_resend'], true);
$fleet_resend_ids = $fleet_resend_step
    ? array_values(array_intersect($fleet_resend_eligible_ids, array_unique(array_filter((array)($_POST['fleet_resend_ids'] ?? []), 'is_string'))))
    : $fleet_resend_eligible_ids;
$fleet_resend_targets = fleet_settings_targets($fleet_resend_eligible, $fleet_resend_ids);
$fleet_resend_preview = false;
$fleet_resend_nonce = '';
if ($step === 'back_resend' && is_string($_POST['fleet_resend_nonce'] ?? null)
    && hash_equals($_SESSION['fleet_resend_preview']['nonce'] ?? '', $_POST['fleet_resend_nonce'])) {
    unset($_SESSION['fleet_resend_preview']);
}
if (in_array($step, ['preview_resend', 'confirm_resend'], true)) {
    if (!$fleet_resend_eligible) {
        $fleet_error = 'No blog is waiting for the current address. Nothing was sent.';
    } elseif (!$fleet_resend_targets) {
        $fleet_error = 'No blogs are ticked, so nothing was sent. Tick the blogs that should get the current address.';
    } else {
        $resend_recipients = array_map(static fn($spoke) => [
            (string)$spoke['id'], $spoke['site_url'], $spoke['site_name'], $spoke['api_key_local'],
        ], $fleet_resend_targets);
        usort($resend_recipients, static fn($left, $right) => strcmp($left[0], $right[0]));
        // Bound to the blogs, the rotation they missed, the address and interval
        // being sent, and the hub. Any change needs a fresh preview.
        $resend_plan = json_encode([
            'resend', $resend_recipients, (string)($fleet_ls['fleet_login_set_at'] ?? ''),
            hash('sha256', snapsmack_login_slug($fleet_ls)), (string)($fleet_ls['fleet_login_interval_months'] ?? ''),
            $settings['site_url'] ?? '',
        ]);
        $resend_fingerprint = is_string($resend_plan) ? hash('sha256', $resend_plan) : '';
        if ($resend_fingerprint === '') {
            $fleet_error = 'Could not prepare the preview. Check the hub and blog settings.';
        } elseif ($step === 'preview_resend') {
            $fleet_resend_nonce = bin2hex(random_bytes(24));
            $_SESSION['fleet_resend_preview'] = [
                'nonce' => $fleet_resend_nonce, 'fingerprint' => $resend_fingerprint, 'expires' => time() + 600,
            ];
            $fleet_resend_preview = true;
        } else {
            $saved = $_SESSION['fleet_resend_preview'] ?? [];
            $fleet_resend_nonce = is_string($_POST['fleet_resend_nonce'] ?? null) ? $_POST['fleet_resend_nonce'] : '';
            if (($saved['expires'] ?? 0) < time()
                || !hash_equals($saved['nonce'] ?? '', $fleet_resend_nonce)
                || !hash_equals($saved['fingerprint'] ?? '', $resend_fingerprint)) {
                $fleet_error = 'The preview expired or the blogs changed. Preview the resend again.';
            } else {
                require_once __DIR__ . '/core/reauth.php';
                $password = is_string($_POST['reauth_password'] ?? null) ? $_POST['reauth_password'] : '';
                $totp = is_string($_POST['reauth_totp'] ?? null) ? $_POST['reauth_totp'] : '';
                $authorization = reauth_verify($pdo, $password, $totp);
                if (!$authorization['ok']) {
                    $fleet_error = 'Resend blocked — ' . $authorization['error'];
                    $fleet_resend_preview = true;
                } else {
                    unset($_SESSION['fleet_resend_preview']);
                    [$fleet_error, $fleet_results] = fleet_settings_resend_login($pdo, $fleet_ls, $fleet_resend_targets);
                    $fleet_ls = snapsmack_login_settings($pdo);
                    $fleet_resend_eligible = fleet_settings_resend_eligible($fleet_ls, $spokes);
                    $fleet_resend_eligible_ids = array_map(static fn($spoke) => (string)$spoke['id'], $fleet_resend_eligible);
                    $fleet_resend_ids = $fleet_resend_eligible_ids;
                }
            }
        }
    }
}

// Preview and confirm build the same plan from saved values and active spokes.
// A stale plan must be reviewed again before any local or remote write.
if (in_array($step, ['preview', 'confirm'], true)) {
    if (!in_array($choice, ['selected', 'all', 'register'], true)) {
        $push_error = 'Choose an action and preview again.';
    } else {
        $groups = $choice === 'all' ? array_keys(array_filter($lock_choice)) : $chosen_groups;
        $targets = $choice === 'selected'
            ? fleet_settings_targets($spokes, $chosen_ids)
            : $spokes;

        if ($choice === 'register') {
            $payloads['register'] = ['network_alert_push_registered' => '0'];
        } else {
            [$hub_changes, $payloads] = fleet_settings_plan(
                $push_group_keys, $settings, $groups, $lock_choice, $size_values
            );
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
                        try {
                            $pdo->beginTransaction();
                            $upsert = $pdo->prepare(
                                "INSERT INTO snap_settings (setting_key, setting_val) VALUES (?, ?)
                                 ON DUPLICATE KEY UPDATE setting_val = VALUES(setting_val)"
                            );
                            foreach ($hub_changes as $key => $value) {
                                $upsert->execute([$key, $value]);
                            }
                            $pdo->commit();
                            $settings = array_replace($settings, $hub_changes);
                        } catch (Throwable $error) {
                            if ($pdo->inTransaction()) {
                                $pdo->rollBack();
                            }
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
$field_label = static function (string $key): string {
    if (str_starts_with($key, 'hub_controls_')) {
        return 'Lock on blogs';
    }
    return match ($key) {
        'timezone' => 'Time zone',
        'download_link_required' => 'Require a download link',
        'download_default_mode' => 'Downloads enabled by default',
        'footer_slot_copyright' => 'Copyright display',
        'footer_slot_copyright_custom' => 'Custom copyright text',
        'footer_slot_theme' => 'Theme credit',
        'footer_slot_theme_custom' => 'Custom theme credit',
        'network_alert_push_registered' => 'Alert registration',
        'image_max_resolution' => 'Resize preset',
        'max_long_edge' => 'Maximum long edge',
        'akismet_key' => 'Akismet API key',
        'brevo_api_key' => 'Brevo API key',
        default => strtr(ucwords(str_replace('_', ' ', $key)), ['Api' => 'API', 'Ai ' => 'AI ', 'Url' => 'URL', 'Id' => 'ID']),
    };
};
$field_value = static function (string $key, string $value): string {
    if (str_starts_with($key, 'ai_key_') || in_array($key, ['akismet_key', 'brevo_api_key'], true)) {
        return $value !== '' ? 'Set' : 'Not set';
    }
    if (str_starts_with($key, 'hub_controls_')) {
        return $value === '1' ? 'Set lock' : 'Release lock';
    }
    if ($key === 'download_default_mode') {
        return $value === 'all_posts' ? 'All posts' : 'Set per post';
    }
    if ($key === 'network_alert_push_registered') {
        return 'Re-register on the next admin visit';
    }
    if (str_ends_with($key, '_enabled') || in_array($key, ['download_link_required', 'network_alert_send', 'network_alert_receive', 'ai_cost_accepted'], true)) {
        return $value === '1' ? 'Yes' : 'No';
    }
    return $value === '' ? '(blank)' : $value;
};
// ─── PAGE RENDER ─────────────────────────────────────────────────────────────

$page_title = 'Fleet Settings';
require_once __DIR__ . '/core/reauth.php';
$reauth_site = htmlspecialchars(reauth_site_name(), ENT_QUOTES, 'UTF-8');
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
            <a href="smack-multisite-backup.php"    class="btn-clear">FLEET BACKUPS</a>
            <a href="smack-multisite-stats.php"     class="btn-clear">STATS</a>
            <a href="smack-multisite-crosspost.php" class="btn-clear">CROSS-POST</a>
            <a href="smack-multisite-blogroll.php"  class="btn-clear">BLOGROLL</a>
            <a href="smack-fleet-settings.php"      class="btn-clear active" aria-current="page">FLEET SETTINGS</a>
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
            <dt><?php echo $escape($field_label($key)); ?></dt>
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
            <li><?php echo $escape($field_label($key)); ?> — <?php echo $escape($field_value($key, (string)$value)); ?></li>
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
                <label for="fleet-reauth-password">Hub password (<?php echo $reauth_site; ?>)</label>
                <input id="fleet-reauth-password" type="password" name="reauth_password" autocomplete="new-password" required>
            </div>
            <div class="lens-input-wrapper">
                <label for="fleet-reauth-totp">Hub authenticator code (<?php echo $reauth_site; ?>)</label>
                <input id="fleet-reauth-totp" type="text" name="reauth_totp" inputmode="numeric" autocomplete="one-time-code" required>
            </div>
        </div>
        <button type="submit" name="step" value="confirm" class="btn-smack btn-sm">Confirm push</button>
        <button type="submit" name="step" value="back" class="btn-smack btn-sm" formnovalidate>Back to edit</button>
    </form>

    <?php else: ?>
    <form method="post">
        <input type="hidden" name="csrf" value="<?php echo $escape($csrf); ?>">
        <input type="hidden" name="step" value="preview">
        <div class="fleet-settings-layout mb-16">
            <section class="box">
                <h3>Settings to send</h3>
                <p class="dim">Lock changes apply to the blogs you select. Clear a lock to let those blogs manage the setting again.</p>
                <p class="dim">The login address is not in this table. To set it on the hub and your blogs, use <a href="#fleet-login-address">Fleet login address</a> further down this page.</p>
                <table class="data-table dir-table">
                    <thead>
                        <tr><th scope="col">Setting group</th><th scope="col">Current hub values</th><th scope="col">Send</th><th scope="col">Lock on blogs</th></tr>
                    </thead>
                    <tbody>
                        <?php foreach ($push_group_keys as $group => $keys): ?>
                        <tr>
                            <th scope="row"<?php echo $group === 'footer' ? ' id="copyright-holder-push"' : ''; ?>>
                                <?php echo $escape($group_labels[$group]); ?>
                                <div><a href="<?php echo $escape($group_edit_pages[$group]); ?>" aria-label="Edit <?php echo $escape($group_labels[$group]); ?> on the hub">Edit on hub</a></div>
                                <?php if ($group === 'ai'): ?>
                                <p class="dim">Sending this group can enable paid AI usage on the selected blogs.</p>
                                <?php endif; ?>
                            </th>
                            <td>
                                <details>
                                    <summary>View values</summary>
                                    <dl>
                                    <?php foreach ($keys as $key): ?>
                                        <?php if (str_starts_with($key, 'hub_controls_')) continue; ?>
                                        <dt><?php echo $escape($field_label($key)); ?></dt>
                                        <dd><?php echo $escape($field_value($key, (string)($settings[$key] ?? ''))); ?></dd>
                                    <?php endforeach; ?>
                                    </dl>
                                </details>
                                <?php if ($group === 'imagesize'): ?>
                                <label for="fleet-size-preset">Future uploads</label>
                                <select id="fleet-size-preset" name="image_size_preset">
                                    <option value="">Keep current</option>
                                    <option value="4k" <?php echo $preset === '4k' ? 'selected' : ''; ?>>4K — 3840 px</option>
                                    <option value="fullhd" <?php echo $preset === 'fullhd' ? 'selected' : ''; ?>>Full HD — 1920 px</option>
                                </select>
                                <?php endif; ?>
                            </td>
                            <td class="dir-flag"><input type="checkbox" name="groups[]" value="<?php echo $escape($group); ?>"
                                aria-label="Send <?php echo $escape($group_labels[$group]); ?>"
                                <?php echo in_array($group, $chosen_groups, true) ? 'checked' : ''; ?>></td>
                            <td class="dir-flag">
                                <?php if (array_key_exists($group, $lock_choice)): ?>
                                <input type="checkbox" name="hub_controls[<?php echo $escape($group); ?>]" value="1"
                                    aria-label="Lock <?php echo $escape($group_labels[$group]); ?> on blogs"
                                    <?php echo $lock_choice[$group] ? 'checked' : ''; ?>>
                                <?php endif; ?>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </section>
            <section class="box fleet-settings-recipients">
                <h3>Blogs to send to</h3>
                <p id="fleet-selected-count" aria-live="polite"><?php echo count($chosen_ids); ?> selected</p>
                <table class="data-table dir-table">
                    <thead><tr><th scope="col">Blog</th><th scope="col" class="fleet-recipient-flag"><label class="fleet-select-all">Send
                        <input type="checkbox" id="push-spokes-all" aria-label="Send to every blog in this list"></label></th></tr></thead>
                    <tbody>
                        <?php foreach ($spokes as $spoke): ?>
                        <tr>
                            <th scope="row">
                                <?php echo $escape($spoke['site_name'] ?: $spoke['site_url']); ?>
                                <div class="dim"><?php echo $escape($spoke['site_url']); ?></div>
                            </th>
                            <td class="dir-flag fleet-recipient-flag"><input type="checkbox" name="spoke_ids[]" value="<?php echo $escape($spoke['id']); ?>"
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
            <button type="submit" name="choice" value="all" class="btn-smack btn-sm">Preview push to all blogs</button>
        </div>
        <p class="dim">Preview push to all blogs selects locked settings and any lock changes.</p>
    </form>
    <form method="post" class="box">
        <h3>Alert registration</h3>
        <p class="dim">Reset alert registration on all active blogs so they re-register on their next admin visit.</p>
        <input type="hidden" name="csrf" value="<?php echo $escape($csrf); ?>">
        <input type="hidden" name="step" value="preview">
        <button type="submit" name="choice" value="register" class="btn-smack btn-sm">Preview alert re-registration</button>
    </form>
    <?php endif; ?>
    <?php endif; ?>

    <?php if (!$spokes && snapsmack_login_fleet_overdue($fleet_ls)): ?>
    <section class="box" id="fleet-login-address">
        <h3>Fleet login address</h3>
        <p class="alert alert-warning" role="alert">The fleet login address expired on <?php echo $escape(gmdate('Y-m-d', snapsmack_login_fleet_due_at($fleet_ls))); ?>. No active blogs are connected, so there is nothing to rotate. <a href="smack-login-address.php">Choose this site&rsquo;s own login address</a>.</p>
    </section>
    <?php endif; ?>
    <?php if ($spokes): ?>
    <section class="box" id="fleet-login-address">
        <h3>Fleet login address</h3>
        <?php if (snapsmack_login_fleet_overdue($fleet_ls)): ?>
        <p class="alert alert-warning" role="alert">The fleet login address expired on <?php echo $escape(gmdate('Y-m-d', snapsmack_login_fleet_due_at($fleet_ls))); ?>. Rotate it below. Until you do, your blogs refuse sign-in, and this hub sends you back here from every page except your password, 2FA, Login Address and Update.</p>
        <?php elseif (snapsmack_login_fleet_enabled($fleet_ls)): ?>
        <p>Next rotation due <?php echo $escape(gmdate('Y-m-d', snapsmack_login_fleet_due_at($fleet_ls))); ?>.</p>
        <?php endif; ?>
        <?php $pending = json_decode((string)($fleet_ls['fleet_login_pending_spokes'] ?? '[]'), true); ?>
        <?php if (is_array($pending) && $pending): ?>
        <p>Pending blogs may still use their previous address.</p>
        <ul>
            <?php foreach ($pending as $blog): ?>
            <li><?php echo $escape(($blog['site_name'] ?? '') ?: ($blog['site_url'] ?? '')); ?></li>
            <?php endforeach; ?>
        </ul>
        <?php endif; ?>
        <?php if ($fleet_error !== ''): ?>
        <p role="alert"><?php echo $escape($fleet_error); ?></p>
        <?php endif; ?>
        <?php if ($fleet_applied): ?>
        <p role="status">Bookmark the new login address <code><?php echo $escape(snapsmack_login_url($fleet_ls, BASE_URL)); ?></code>.</p>
        <?php endif; ?>
        <?php if ($fleet_results): ?>
        <p>What happened on each ticked blog:</p>
        <ul>
            <?php foreach ($fleet_results as $result): ?>
            <li><?php echo $escape($result['name']); ?> <span class="dim"><?php echo $escape($result['url']); ?></span> — <?php echo $escape($result['text']); ?></li>
            <?php endforeach; ?>
        </ul>
        <?php endif; ?>
        <form method="post" action="smack-fleet-settings.php#fleet-login-address" autocomplete="off">
            <input type="hidden" name="csrf" value="<?php echo $escape($csrf); ?>">
            <?php if ($fleet_preview): ?>
            <h4>Preview login address rotation</h4>
            <p>This hub changes too. The hub and the <?php echo count($fleet_targets); ?> ticked blog(s) below switch to the new address. The old address stops working on each blog once it updates. A blog that is offline or refuses keeps its old address, and the others still change.</p>
            <p>New address path <code>/<?php echo $escape($fleet_slug); ?></code>. Rotation every <?php echo $escape($fleet_months); ?> month(s).</p>
            <ul>
                <?php foreach ($fleet_targets as $spoke): ?>
                <li><?php echo $escape($spoke['site_name'] ?: $spoke['site_url']); ?> <span class="dim"><?php echo $escape($spoke['site_url']); ?></span></li>
                <?php endforeach; ?>
            </ul>
            <?php $fleet_unticked = array_values(array_filter($spokes, static fn($spoke) => !in_array((string)$spoke['id'], $fleet_chosen_ids, true))); ?>
            <?php if ($fleet_unticked): ?>
            <p>Not ticked, so not sent (they keep their current address):</p>
            <ul>
                <?php foreach ($fleet_unticked as $spoke): ?>
                <li><?php echo $escape($spoke['site_name'] ?: $spoke['site_url']); ?> <span class="dim"><?php echo $escape($spoke['site_url']); ?></span></li>
                <?php endforeach; ?>
            </ul>
            <?php endif; ?>
            <?php foreach ($fleet_chosen_ids as $id): ?>
            <input type="hidden" name="fleet_spoke_ids[]" value="<?php echo $escape($id); ?>">
            <?php endforeach; ?>
            <input type="hidden" name="fleet_login_slug" value="<?php echo $escape($fleet_slug); ?>">
            <input type="hidden" name="fleet_login_interval" value="<?php echo $escape($fleet_months); ?>">
            <input type="hidden" name="fleet_nonce" value="<?php echo $escape($fleet_nonce); ?>">
            <div class="dash-grid mb-16">
                <div class="lens-input-wrapper">
                    <label for="rotation-password">Hub password (<?php echo $reauth_site; ?>)</label>
                    <input id="rotation-password" type="password" name="reauth_password" autocomplete="new-password" required>
                </div>
                <div class="lens-input-wrapper">
                    <label for="rotation-totp">Hub authenticator code (<?php echo $reauth_site; ?>)</label>
                    <input id="rotation-totp" type="text" name="reauth_totp" inputmode="numeric" autocomplete="one-time-code" required>
                </div>
            </div>
            <button type="submit" name="step" value="confirm_login" class="btn-smack">Confirm rotation</button>
            <button type="submit" name="step" value="back_login" class="btn-smack" formnovalidate>Back to edit</button>
            <?php else: ?>
            <div class="dash-grid mb-16">
                <div class="lens-input-wrapper">
                    <label for="fleet-login-slug">New fleet login address</label>
                    <p class="dim">Generate a suggestion or paste a private address of <?php echo SNAPSMACK_FLEET_LOGIN_MIN_LENGTH; ?> to 64 characters: lowercase letters, numbers and hyphens.</p>
                    <p class="dim">Blogs on older SNAPSMACK versions refuse an address with fewer than 12 letters or digits. Update those blogs before you rotate to a shorter address. If you rotate first and at least one selected blog accepts, this page changes the hub and the selected blogs that accepted, and leaves each older blog on its old address, listed as refused. KEYS PLEASE refuses the whole rotation instead and changes nothing.</p>
                    <input id="fleet-login-slug" name="fleet_login_slug" value="<?php echo $fleet_applied ? '' : $escape($fleet_slug); ?>"
                           minlength="<?php echo SNAPSMACK_FLEET_LOGIN_MIN_LENGTH; ?>" maxlength="64"
                           autocomplete="off" spellcheck="false" autocapitalize="off" required>
                </div>
                <div class="lens-input-wrapper">
                    <label for="fleet-login-interval">Rotation interval</label>
                    <select id="fleet-login-interval" name="fleet_login_interval">
                        <?php foreach ([1, 2, 3] as $interval): ?>
                        <option value="<?php echo $interval; ?>" <?php echo $interval === $fleet_months ? 'selected' : ''; ?>><?php echo $interval . ($interval === 1 ? ' month' : ' months'); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>
            <table class="data-table dir-table mb-16">
                <thead><tr><th scope="col">Blogs to send the address to</th><th scope="col" class="fleet-recipient-flag">Send</th></tr></thead>
                <tbody>
                    <?php foreach ($spokes as $spoke): ?>
                    <tr>
                        <th scope="row">
                            <?php echo $escape($spoke['site_name'] ?: $spoke['site_url']); ?>
                            <div class="dim"><?php echo $escape($spoke['site_url']); ?></div>
                        </th>
                        <td class="dir-flag fleet-recipient-flag"><input type="checkbox" name="fleet_spoke_ids[]" value="<?php echo $escape($spoke['id']); ?>"
                            aria-label="Send the login address to <?php echo $escape($spoke['site_name'] ?: $spoke['site_url']); ?>"
                            <?php echo in_array((string)$spoke['id'], $fleet_chosen_ids, true) ? 'checked' : ''; ?>></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
            <button type="submit" name="step" value="generate_login" class="btn-smack" formnovalidate>Generate suggestion</button>
            <button type="submit" name="step" value="preview_login" class="btn-smack">Preview rotation</button>
            <?php endif; ?>
        </form>
        <?php if ($fleet_resend_eligible && !$fleet_preview): ?>
        <form method="post" action="smack-fleet-settings.php#fleet-login-address" autocomplete="off" id="fleet-login-resend">
            <input type="hidden" name="csrf" value="<?php echo $escape($csrf); ?>">
            <h4>Send the current address to blogs that missed it</h4>
            <?php if ($fleet_resend_preview): ?>
            <p>This sends the hub's existing private login address again to the <?php echo count($fleet_resend_targets); ?> blog(s) below. Nothing changes on the hub. A blog that already has the address is left as it is.</p>
            <p>Each blog that takes the address counts its next due date from the moment it takes it, so it falls due after the hub.</p>
            <ul>
                <?php foreach ($fleet_resend_targets as $spoke): ?>
                <li><?php echo $escape($spoke['site_name'] ?: $spoke['site_url']); ?> <span class="dim"><?php echo $escape($spoke['site_url']); ?></span></li>
                <?php endforeach; ?>
            </ul>
            <?php foreach ($fleet_resend_ids as $id): ?>
            <input type="hidden" name="fleet_resend_ids[]" value="<?php echo $escape($id); ?>">
            <?php endforeach; ?>
            <input type="hidden" name="fleet_resend_nonce" value="<?php echo $escape($fleet_resend_nonce); ?>">
            <div class="dash-grid mb-16">
                <div class="lens-input-wrapper">
                    <label for="resend-password">Hub password (<?php echo $reauth_site; ?>)</label>
                    <input id="resend-password" type="password" name="reauth_password" autocomplete="new-password" required>
                </div>
                <div class="lens-input-wrapper">
                    <label for="resend-totp">Hub authenticator code (<?php echo $reauth_site; ?>)</label>
                    <input id="resend-totp" type="text" name="reauth_totp" inputmode="numeric" autocomplete="one-time-code" required>
                </div>
            </div>
            <button type="submit" name="step" value="confirm_resend" class="btn-smack">Confirm resend</button>
            <button type="submit" name="step" value="back_resend" class="btn-smack" formnovalidate>Back</button>
            <?php else: ?>
            <p class="dim">These blogs did not take the current address. Tick the ones that should get it now.</p>
            <table class="data-table dir-table mb-16">
                <thead><tr><th scope="col">Blogs that missed the current address</th><th scope="col" class="fleet-recipient-flag">Send</th></tr></thead>
                <tbody>
                    <?php foreach ($fleet_resend_eligible as $spoke): ?>
                    <tr>
                        <th scope="row">
                            <?php echo $escape($spoke['site_name'] ?: $spoke['site_url']); ?>
                            <div class="dim"><?php echo $escape($spoke['site_url']); ?></div>
                        </th>
                        <td class="dir-flag fleet-recipient-flag"><input type="checkbox" name="fleet_resend_ids[]" value="<?php echo $escape($spoke['id']); ?>"
                            aria-label="Send the current login address to <?php echo $escape($spoke['site_name'] ?: $spoke['site_url']); ?>"
                            <?php echo in_array((string)$spoke['id'], $fleet_resend_ids, true) ? 'checked' : ''; ?>></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
            <button type="submit" name="step" value="preview_resend" class="btn-smack">Preview resend</button>
            <?php endif; ?>
        </form>
        <?php endif; ?>
    </section>
    <?php endif; ?>
</div>

<script src="assets/js/smack-push-it-select-all.js?v=<?php echo SNAPSMACK_VERSION_SHORT; ?>" defer></script>
<?php include 'core/admin-footer.php'; ?>
<?php // ===== SNAPSMACK EOF =====
