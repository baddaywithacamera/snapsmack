<?php
/**
 * SNAPSMACK - Network Settings Push
 *
 * Hub-only page. Pushes selected settings from the hub to connected spokes.
 * Most groups push to all active spokes. Downloads and copyright holder can
 * target selected spokes.
 *
 * SNAPSMACK_EOF_HEADER
 *     <?php // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 * Missing or different = truncated/corrupted. Restore before saving.
 */

require_once 'core/auth-smack.php';
require_once __DIR__ . '/core/ai-provider.php';
$settings = $pdo->query("SELECT setting_key, setting_val FROM snap_settings")->fetchAll(PDO::FETCH_KEY_PAIR);

// --- HUB GUARD ---
$multisite_role = $settings['multisite_role'] ?? '';
if ($multisite_role !== 'hub') {
    header('Location: smack-multisite.php');
    exit;
}

// --- ACTIVE SPOKES ---
$spokes = $pdo->query("
    SELECT id, site_url, site_name, api_key_local
    FROM snap_multisite_nodes
    WHERE role = 'spoke' AND status = 'active'
    ORDER BY site_name ASC
")->fetchAll(PDO::FETCH_ASSOC);

// --- PERSISTED DOWNLOADS SPOKE SELECTION ---
$dl_spoke_ids_raw = $settings['network_push_downloads_spokes'] ?? '';
$dl_spoke_ids     = array_filter(array_map('intval', json_decode($dl_spoke_ids_raw, true) ?? []));

// ─────────────────────────────────────────────────────────────────────────────
// cURL helper — push key/value pairs to a spoke
// ─────────────────────────────────────────────────────────────────────────────
function ms_settings_push(string $site_url, string $api_key, array $pairs): array {
    $url = rtrim($site_url, '/') . '/api.php?route=multisite/settings/push';
    $ch  = curl_init();
    curl_setopt_array($ch, [
        CURLOPT_URL            => $url,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 12,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => http_build_query(['settings' => json_encode($pairs)]),
        CURLOPT_HTTPHEADER     => [
            'Authorization: Bearer ' . $api_key,
            'Accept: application/json',
        ],
    ]);
    $raw  = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err  = curl_error($ch);
    curl_close($ch);
    if ($err)        return ['ok' => false, 'error' => $err];
    if ($code !== 200) return ['ok' => false, 'error' => "HTTP {$code}"];
    $decoded = json_decode($raw, true);
    return is_array($decoded) ? $decoded : ['ok' => false, 'error' => 'Bad JSON'];
}

// ─────────────────────────────────────────────────────────────────────────────
// POST handlers — one per group
// ─────────────────────────────────────────────────────────────────────────────
$push_results = [];
$csrf = $_SESSION['csrf_token'] ?? '';
$csrf_valid = is_string($_POST['csrf'] ?? null) && $_POST['csrf'] !== '' && hash_equals($csrf, $_POST['csrf']);
$footer_action = isset($_POST['preview_footer']) || isset($_POST['footer_all_spokes']) || isset($_POST['push_footer']);
$footer_holder = trim((string)($settings['footer_copyright_holder'] ?? ''));
$footer_targets = [];
$footer_preview = '';
$footer_error = '';

// STEP-UP AUTH for any push to spokes (password and 2FA). Previewing or
// saving a spoke selection does not push or require step-up.
$push_actions = ['push_timezone','push_akismet','push_ai','push_smackback','push_comments','push_email','push_footer','push_downloads','push_fleet_login'];
$is_push = false;
foreach ($push_actions as $pa) { if (isset($_POST[$pa])) { $is_push = true; break; } }
$push_auth_ok = true;
$push_error   = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $csrf_valid && $is_push) {
    require_once 'core/reauth.php';
    $ra = reauth_verify($pdo, (string)($_POST['reauth_password'] ?? ''), (string)($_POST['reauth_totp'] ?? ''));
    if (!$ra['ok']) { $push_auth_ok = false; $push_error = 'Push blocked — ' . $ra['error']; }
}

// Save downloads spoke selection
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $csrf_valid && !$footer_action && isset($_POST['save_dl_spokes'])) {
    $selected = array_map('intval', (array)($_POST['dl_spoke_ids'] ?? []));
    $encoded  = json_encode(array_values($selected));
    $pdo->prepare("INSERT INTO snap_settings (setting_key, setting_val) VALUES ('network_push_downloads_spokes', ?)
                   ON DUPLICATE KEY UPDATE setting_val = VALUES(setting_val)")->execute([$encoded]);
    $dl_spoke_ids = $selected;
    $push_results['dl_spokes'] = ['saved' => true];
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $csrf_valid && isset($_POST['push_fleet_login']) && $push_auth_ok) {
    require_once __DIR__ . '/core/login-address.php';
    $ls       = snapsmack_login_settings($pdo);
    $slug     = strtolower(trim((string)($_POST['fleet_login_slug'] ?? ''), " /\t\n\r"));
    $interval = (int)($_POST['fleet_login_interval'] ?? 1);
    $problem  = snapsmack_login_fleet_problem($slug, __DIR__, $pdo, $ls);
    if ($problem !== '') {
        $push_error = $problem;
    } else {
        $call_spoke_la = function (array $sp, string $ep, array $payload): array {
            $ch = curl_init(rtrim((string)$sp['site_url'], '/') . '/api.php?route=' . $ep);
            curl_setopt_array($ch, [
                CURLOPT_POST           => true,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT        => 8,
                CURLOPT_HTTPHEADER     => [
                    'Authorization: Bearer ' . (string)$sp['api_key_local'],
                    'Content-Type: application/json',
                ],
                CURLOPT_POSTFIELDS     => json_encode($payload),
            ]);
            $resp = curl_exec($ch);
            $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $err  = curl_error($ch);
            curl_close($ch);
            $data = is_string($resp) ? json_decode($resp, true) : null;
            return ['code' => $code, 'err' => $err, 'data' => is_array($data) ? $data : []];
        };
        $offline = [];
        $aborted = false;
        foreach ($spokes as $sp) {
            $res = $call_spoke_la($sp, 'multisite/login-address/check', ['slug' => $slug]);
            if ($res['code'] === 0 || $res['err'] !== '') {
                $offline[] = ['id' => (int)$sp['id'], 'site_url' => $sp['site_url'], 'site_name' => $sp['site_name'], 'reason' => 'offline'];
                continue;
            }
            if ($res['code'] >= 400 || empty($res['data']['ok'])) {
                $push_error = 'Spoke ' . ($sp['site_name'] ?: $sp['site_url']) . ': ' . (string)($res['data']['error'] ?? 'rejected');
                $aborted = true;
                break;
            }
        }
        if (!$aborted) {
            snapsmack_login_fleet_apply($pdo, $slug, $interval, (string)($settings['site_url'] ?? ''), (string)($settings['site_name'] ?? 'Hub'));
            $pending = $offline;
            $la_results = [];
            foreach ($spokes as $sp) {
                $isOff = false;
                foreach ($offline as $o) { if ($o['id'] === (int)$sp['id']) { $isOff = true; break; } }
                if ($isOff) { $la_results[$sp['site_url']] = 'Offline — still on old address'; continue; }
                $res = $call_spoke_la($sp, 'multisite/login-address/commit', ['slug' => $slug, 'interval_months' => $interval]);
                if ($res['code'] === 0 || $res['code'] >= 400 || empty($res['data']['ok'])) {
                    $pending[] = ['id' => (int)$sp['id'], 'site_url' => $sp['site_url'], 'site_name' => $sp['site_name'], 'reason' => 'commit_failed'];
                    $la_results[$sp['site_url']] = $res['data']['error'] ?? 'Commit failed';
                } else {
                    $la_results[$sp['site_url']] = 'OK';
                }
            }
            snapsmack_login_upsert_setting($pdo, 'fleet_login_pending_spokes', json_encode($pending));
            $push_results['push_fleet_login'] = $la_results;
            $settings = $pdo->query("SELECT setting_key, setting_val FROM snap_settings")->fetchAll(PDO::FETCH_KEY_PAIR);
        }
    }
}

// Generic all-spokes push
$push_groups = [
    'push_timezone'  => ['timezone', 'date_format'],
    'push_akismet'   => ['akismet_key'],
    // SECURITY (2026-08-02): ai_training_policy (FREE crawler directive) removed from
    // this billable bundle so pushing AI config can't ride the free crawler policy —
    // and vice-versa. Crawler policy pushes via smack-push-it.php's 'aicrawl' group.
    'push_ai'        => ['ai_provider', 'ai_key_claude', 'ai_key_gemini', 'ai_key_openai', 'ai_key_deepseek', 'ai_key_kimi', 'ai_gemini_model', 'ai_openai_model', 'ai_deepseek_model', 'ai_kimi_model', 'ai_cost_accepted', 'hub_controls_ai'],
    'push_smackback' => ['smackback_enabled', 'smackback_mode'],
    'push_comments'  => ['global_comments_enabled'],
    'push_email'     => ['site_email'],
];

// The footer action reuses the authenticated settings push with a single key.
// Confirmed targets must match the preview, including the saved value and URLs.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $csrf_valid && $footer_action) {
    $confirm = isset($_POST['push_footer']);
    $selected = $_POST['footer_spoke_ids'] ?? [];
    $ids = is_array($selected) ? array_unique(array_filter($selected, static fn($id) => is_string($id) && ctype_digit($id))) : [];
    $all = !$confirm && isset($_POST['footer_all_spokes']);
    $footer_targets = array_values(array_filter($spokes, static fn($spoke) => $all || in_array((string)$spoke['id'], $ids, true)));
    if (!$footer_targets || (!$all && count($footer_targets) !== count($ids))) {
        $footer_error = 'Select active spokes and preview again.';
    } else {
        $snapshot = array_map(static fn($spoke) => [(string)$spoke['id'], $spoke['site_url']], $footer_targets);
        usort($snapshot, static fn(array $left, array $right): int => strcmp($left[0], $right[0]));
        try {
            $footer_preview = hash('sha256', json_encode([$footer_holder, $snapshot], JSON_THROW_ON_ERROR));
        } catch (JsonException $error) {
            $footer_error = 'The holder or target sites changed. Preview again before pushing.';
        }
        if ($confirm && $footer_preview !== '') {
            $submitted_preview = $_POST['footer_preview'] ?? '';
            if (!is_string($submitted_preview) || !hash_equals($footer_preview, $submitted_preview)) {
                $footer_error = 'The holder or target sites changed. Preview again before pushing.';
                $footer_preview = '';
            } elseif ($push_auth_ok) {
                $results = [];
                foreach ($footer_targets as $spoke) {
                    $result = ms_settings_push($spoke['site_url'], $spoke['api_key_local'], ['footer_copyright_holder' => $footer_holder]);
                    $applied = !empty($result['ok']) && in_array('footer_copyright_holder', (array)($result['applied'] ?? []), true);
                    $results[$spoke['site_url']] = $applied ? 'OK' : ($result['error'] ?? 'Copyright holder was not applied');
                }
                $push_results['push_footer'] = $results;
                $footer_preview = '';
            } else {
                $footer_error = $push_error;
            }
        }
    }
}

// SMACKBACK fleet enable/mode — save to hub first, then push
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $csrf_valid && !$footer_action && $push_auth_ok && isset($_POST['push_smackback'])) {
    $fleet_enabled = ($_POST['smackback_enabled'] ?? '0') === '1' ? '1' : '0';
    $fleet_mode    = in_array($_POST['smackback_mode'] ?? '', ['alert','lockout','paranoid'], true)
                     ? $_POST['smackback_mode'] : 'lockout';
    $upsert_sb = $pdo->prepare("INSERT INTO snap_settings (setting_key, setting_val) VALUES (?, ?)
                                ON DUPLICATE KEY UPDATE setting_val = VALUES(setting_val)");
    $upsert_sb->execute(['smackback_enabled', $fleet_enabled]);
    $upsert_sb->execute(['smackback_mode',    $fleet_mode]);
    $settings['smackback_enabled'] = $fleet_enabled;
    $settings['smackback_mode']    = $fleet_mode;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $csrf_valid && !$footer_action && $push_auth_ok) {
    foreach ($push_groups as $action => $keys) {
        if (!isset($_POST[$action])) continue;
        $pairs = [];
        foreach ($keys as $k) {
            if (isset($settings[$k])) $pairs[$k] = $settings[$k];
        }
        if ($action === 'push_ai') {
            $pairs['ai_gemini_model'] = snap_ai_gemini_model($settings['ai_gemini_model'] ?? '');
        }
        if (empty($pairs)) continue;
        $results = [];
        foreach ($spokes as $spoke) {
            $r = ms_settings_push($spoke['site_url'], $spoke['api_key_local'], $pairs);
            $results[$spoke['site_name'] ?: $spoke['site_url']] = ($r['ok'] ?? false) ? 'OK' : ($r['error'] ?? 'Failed');
        }
        $push_results[$action] = $results;
    }

    // Downloads push — custom spoke subset
    if (isset($_POST['push_downloads'])) {
        $pairs = [];
        foreach (['download_link_required', 'download_default_mode'] as $k) {
            if (isset($settings[$k])) $pairs[$k] = $settings[$k];
        }
        $results = [];
        foreach ($spokes as $spoke) {
            if (!in_array((int)$spoke['id'], $dl_spoke_ids, true)) continue;
            $r = ms_settings_push($spoke['site_url'], $spoke['api_key_local'], $pairs);
            $results[$spoke['site_name'] ?: $spoke['site_url']] = ($r['ok'] ?? false) ? 'OK' : ($r['error'] ?? 'Failed');
        }
        $push_results['push_downloads'] = $results ?: ['(no spokes selected)' => '—'];
    }
}

// ─────────────────────────────────────────────────────────────────────────────
// PAGE
// ─────────────────────────────────────────────────────────────────────────────
$page_title = 'Network Settings';
require_once 'core/admin-header.php';
?>

<div class="main">
    <div class="header-row">
        <h2>NETWORK SETTINGS</h2>
        <div class="header-actions">
            <div class="status-pill status-online">
                <?php echo count($spokes); ?> SPOKE<?php echo count($spokes) !== 1 ? 'S' : ''; ?> CONNECTED
            </div>
        </div>
    </div>

    <div class="signal-control-header mb-20">
        <div class="signal-nav-group">
            <a href="smack-multisite.php"           class="btn-clear">DASHBOARD</a>
            <a href="smack-multisite-comments.php"  class="btn-clear">COMMENTS</a>
            <a href="smack-multisite-posts.php"     class="btn-clear">POSTS</a>
            <a href="smack-multisite-backup.php"    class="btn-clear">BACKUP DOCK</a>
            <a href="smack-multisite-stats.php"     class="btn-clear">STATS</a>
            <a href="smack-multisite-crosspost.php" class="btn-clear">CROSS-POST</a>
            <a href="smack-multisite-blogroll.php"  class="btn-clear">BLOGROLL</a>
            <a href="smack-multisite-settings.php"  class="btn-clear active">SETTINGS</a>
            <a href="smack-push-it.php"             class="btn-clear">FLEET SETTINGS PUSH</a>
        </div>
    </div>

    <?php if (empty($spokes)): ?>
    <div class="box">
        <p class="dim">No active spokes connected. Connect spokes from the <a href="smack-multisite.php">Dashboard</a>.</p>
    </div>
    <?php else: ?>

    <p class="dim" style="margin-bottom:24px; font-size:0.85rem;">
        Downloads and copyright holder can be sent to selected spokes. For other groups, use <a href="smack-push-it.php">Fleet Settings Push</a>.
    </p>

    <div class="box" id="copyright-holder-push">
        <h3>PUSH COPYRIGHT HOLDER ONLY</h3>
        <p class="dim">Set the name in <a href="smack-globalvibe.php">Global Vibe</a>. It appears in footers whose Copyright slot is On.</p>
        <?php if ($footer_error !== ''): ?>
        <p role="alert"><?php echo htmlspecialchars($footer_error); ?></p>
        <?php endif; ?>
        <?php if (!empty($push_results['push_footer'])): ?>
        <ul class="push-result-block" aria-label="Copyright holder push results">
            <?php foreach ($push_results['push_footer'] as $site_url => $result): ?>
            <li class="<?php echo $result === 'OK' ? 'push-ok' : 'push-fail'; ?>">
                <?php echo htmlspecialchars($site_url . ' — ' . $result); ?>
            </li>
            <?php endforeach; ?>
        </ul>
        <?php endif; ?>

        <div class="read-only-display mb-16">Copyright holder: <?php echo $footer_holder === '' ? 'Blank (use each blog name)' : htmlspecialchars($footer_holder); ?></div>
        <?php if ($footer_preview !== ''): ?>
        <?php if ($footer_holder === ''): ?>
        <p>This clears the holder on the selected spokes. In On mode, each footer uses its own blog name.</p>
        <?php else: ?>
        <p>Footer when Copyright is On: &copy; <?php echo date('Y'); ?> <?php echo htmlspecialchars($footer_holder); ?></p>
        <?php endif; ?>
        <p>Sending the holder name only. Each site keeps its footer mode, theme and hub control settings.</p>
        <ul>
            <?php foreach ($footer_targets as $spoke): ?>
            <li><?php echo htmlspecialchars($spoke['site_name'] ?: $spoke['site_url']); ?> &mdash; <?php echo htmlspecialchars($spoke['site_url']); ?></li>
            <?php endforeach; ?>
        </ul>
        <form method="post" action="smack-multisite-settings.php#copyright-holder-push">
            <input type="hidden" name="csrf" value="<?php echo htmlspecialchars($csrf); ?>">
            <input type="hidden" name="footer_preview" value="<?php echo htmlspecialchars($footer_preview); ?>">
            <?php foreach ($footer_targets as $spoke): ?>
            <input type="hidden" name="footer_spoke_ids[]" value="<?php echo (int)$spoke['id']; ?>">
            <?php endforeach; ?>
            <div class="dash-grid mb-16">
                <div class="lens-input-wrapper">
                    <label for="footer-reauth-password">PASSWORD</label>
                    <input id="footer-reauth-password" type="password" name="reauth_password" autocomplete="off" required>
                </div>
                <div class="lens-input-wrapper">
                    <label for="footer-reauth-totp">AUTHENTICATOR CODE</label>
                    <input id="footer-reauth-totp" type="text" name="reauth_totp" inputmode="numeric" autocomplete="one-time-code" required>
                </div>
            </div>
            <button type="submit" name="push_footer" class="btn-smack">PUSH HOLDER TO <?php echo count($footer_targets); ?> SPOKE<?php echo count($footer_targets) === 1 ? '' : 'S'; ?></button>
            <a href="smack-multisite-settings.php?select=copyright#copyright-holder-push" class="btn-clear">CHANGE SELECTION</a>
        </form>
        <?php else: ?>
        <form method="post" action="smack-multisite-settings.php#copyright-holder-push">
            <input type="hidden" name="csrf" value="<?php echo htmlspecialchars($csrf); ?>">
            <fieldset class="mb-16">
                <legend>TARGET SPOKES</legend>
                <?php foreach ($spokes as $spoke): ?>
                <div>
                    <label>
                        <input type="checkbox" name="footer_spoke_ids[]" value="<?php echo (int)$spoke['id']; ?>"
                               <?php echo in_array($spoke, $footer_targets, true) ? 'checked' : ''; ?>>
                        <?php echo htmlspecialchars($spoke['site_name'] ?: $spoke['site_url']); ?>
                        <span class="dim text-0-75"><?php echo htmlspecialchars($spoke['site_url']); ?></span>
                    </label>
                </div>
                <?php endforeach; ?>
            </fieldset>
            <button type="submit" name="preview_footer" class="btn-smack">PREVIEW SELECTED SPOKES</button>
            <button type="submit" name="footer_all_spokes" class="btn-clear">PREVIEW ALL ACTIVE SPOKES</button>
        </form>
        <?php endif; ?>
    </div>

    <!-- DOWNLOADS — custom spoke selector -->
    <div class="box">
        <h3>DOWNLOADS</h3>
        <p class="dim" style="font-size:0.85rem;margin-bottom:16px;">
            Push to selected spokes only. Selection is saved automatically.
        </p>
        <div class="dash-grid mb-16">
            <div class="lens-input-wrapper">
                <label>REQUIRE DOWNLOAD LINK?</label>
                <div class="read-only-display"><?php echo ($settings['download_link_required'] ?? '0') === '1' ? 'YES — BLOCK PUBLISH IF MISSING' : 'NO — OPTIONAL'; ?></div>
            </div>
            <div class="lens-input-wrapper">
                <label>DEFAULT DOWNLOAD MODE</label>
                <div class="read-only-display"><?php echo ($settings['download_default_mode'] ?? 'per_post') === 'all_posts' ? 'ALL POSTS (ON BY DEFAULT)' : 'PER-POST (ENABLE MANUALLY)'; ?></div>
            </div>
        </div>

        <!-- Spoke selector (saves independently) -->
        <form method="POST" class="mb-16">
            <input type="hidden" name="csrf" value="<?php echo $csrf; ?>">
            <label style="display:block;font-size:0.7rem;letter-spacing:1.5px;text-transform:uppercase;opacity:0.5;margin-bottom:10px;">TARGET SPOKES</label>
            <div style="display:flex;flex-direction:column;gap:8px;margin-bottom:14px;">
                <?php foreach ($spokes as $spoke): ?>
                <label style="display:flex;align-items:center;gap:10px;cursor:pointer;font-size:0.9rem;">
                    <input type="checkbox" name="dl_spoke_ids[]"
                           value="<?php echo $spoke['id']; ?>"
                           <?php echo in_array((int)$spoke['id'], $dl_spoke_ids, true) ? 'checked' : ''; ?>>
                    <?php echo htmlspecialchars($spoke['site_name'] ?: $spoke['site_url']); ?>
                    <span class="dim text-0-75"><?php echo htmlspecialchars($spoke['site_url']); ?></span>
                </label>
                <?php endforeach; ?>
            </div>
            <button type="submit" name="save_dl_spokes" class="btn-smack"
                    style="width:auto;height:auto;padding:6px 16px;margin-top:0;opacity:0.7;font-size:0.8rem;">
                SAVE SELECTION
            </button>
            <?php if (isset($push_results['dl_spokes']['saved'])): ?>
                <span style="font-size:0.8rem;color:var(--success,#4caf50);margin-left:10px;">Saved ✓</span>
            <?php endif; ?>
        </form>

        <?php if (!empty($push_results['push_downloads'])): ?>
            <?php render_push_result($push_results['push_downloads']); ?>
        <?php endif; ?>
        <?php if (!empty($push_error)): ?>
        <p style="color:var(--warning, #c55400); font-size:0.85rem; margin-bottom:10px;"><?php echo htmlspecialchars($push_error); ?></p>
        <?php endif; ?>
        <form method="POST">
            <input type="hidden" name="csrf" value="<?php echo $csrf; ?>">
            <div style="display:flex; gap:12px; flex-wrap:wrap; align-items:flex-end; margin-bottom:12px;">
                <div>
                    <label style="display:block; font-size:0.7rem; letter-spacing:1px; text-transform:uppercase; opacity:0.5; margin-bottom:4px;">PASSWORD (to push)</label>
                    <input type="password" name="reauth_password" autocomplete="off"
                           class="field-input">
                </div>
                <div>
                    <label style="display:block; font-size:0.7rem; letter-spacing:1px; text-transform:uppercase; opacity:0.5; margin-bottom:4px;">2FA CODE (if enabled)</label>
                    <input type="text" name="reauth_totp" inputmode="numeric" autocomplete="off"
                           class="field-input-120">
                </div>
            </div>
            <button type="submit" name="push_downloads" class="btn-smack"
                    style="width:auto;height:auto;padding:8px 20px;margin-top:0;"
                    <?php echo empty($dl_spoke_ids) ? 'disabled title="No spokes selected above"' : ''; ?>>
                PUSH TO SELECTED SPOKES
            </button>
        </form>
    </div>

    <?php endif; // spokes ?>

    <!-- FLEET LOGIN ADDRESS (SS-1875) -->
    <?php
    require_once __DIR__ . '/core/login-address.php';
    $fleet_ls      = snapsmack_login_settings($pdo);
    $fleet_on      = snapsmack_login_fleet_enabled($fleet_ls);
    $fleet_due     = snapsmack_login_fleet_due_at($fleet_ls);
    $fleet_months  = (int)($fleet_ls['fleet_login_interval_months'] ?? 1);
    $fleet_pending = json_decode((string)($fleet_ls['fleet_login_pending_spokes'] ?? '[]'), true);
    if (!is_array($fleet_pending)) $fleet_pending = [];
    ?>
    <div class="box" id="fleet-login-address">
        <h3>FLEET LOGIN ADDRESS</h3>
        <p class="dim">
            Use one private login address for all sites on this hub, rotated every 1&ndash;3 months.
            Generate and save the address in KEYS PLEASE (KeePassXC), or paste a 24+ character random slug here.
        </p>
        <?php if ($fleet_on): ?>
            <p class="dim">
                Status: <strong>Active</strong> &mdash;
                Interval: <?php echo $fleet_months; ?> month(s) &mdash;
                Next rotation due: <?php echo htmlspecialchars(gmdate('Y-m-d', $fleet_due)); ?>.
            </p>
        <?php else: ?>
            <p class="dim">Status: <strong>Off</strong> (each site uses its own login address).</p>
        <?php endif; ?>
        <?php if (!empty($fleet_pending)): ?>
            <div class="alert alert-error">
                Pending spokes (still on the old address):
                <?php echo htmlspecialchars(implode(', ', array_map(fn($p) => (string)($p['site_name'] ?: $p['site_url']), $fleet_pending))); ?>
            </div>
        <?php endif; ?>
        <?php if (!empty($push_results['push_fleet_login'])): ?>
            <ul>
                <?php foreach ($push_results['push_fleet_login'] as $surl => $res): ?>
                    <li class="<?php echo $res === 'OK' ? 'push-ok' : 'push-fail'; ?>">
                        <?php echo htmlspecialchars($surl . ' — ' . $res); ?>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
        <form method="POST" action="smack-multisite-settings.php#fleet-login-address" autocomplete="off">
            <input type="hidden" name="csrf" value="<?php echo htmlspecialchars($csrf); ?>">
            <div class="dash-grid mb-16">
                <div class="lens-input-wrapper">
                    <label for="fleet-login-slug">NEW FLEET LOGIN ADDRESS</label>
                    <input id="fleet-login-slug" type="text" name="fleet_login_slug"
                           minlength="12" maxlength="64" pattern="[a-z0-9](?:[a-z0-9]|-(?!-)){10,62}[a-z0-9]"
                           required spellcheck="false" autocapitalize="off">
                </div>
                <div class="lens-input-wrapper">
                    <label for="fleet-login-interval">ROTATION INTERVAL</label>
                    <select id="fleet-login-interval" name="fleet_login_interval">
                        <option value="1" <?php echo $fleet_months === 1 ? 'selected' : ''; ?>>1 month</option>
                        <option value="2" <?php echo $fleet_months === 2 ? 'selected' : ''; ?>>2 months</option>
                        <option value="3" <?php echo $fleet_months === 3 ? 'selected' : ''; ?>>3 months</option>
                    </select>
                </div>
                <div class="lens-input-wrapper">
                    <label for="fleet-reauth-password">PASSWORD</label>
                    <input id="fleet-reauth-password" type="password" name="reauth_password" autocomplete="off" required>
                </div>
                <div class="lens-input-wrapper">
                    <label for="fleet-reauth-totp">2FA CODE</label>
                    <input id="fleet-reauth-totp" type="text" name="reauth_totp" inputmode="numeric" autocomplete="one-time-code">
                </div>
            </div>
            <button type="submit" name="push_fleet_login" class="btn-smack">
                <?php echo $fleet_on ? 'ROTATE FLEET LOGIN ADDRESS' : 'ENABLE &amp; PUSH FLEET LOGIN ADDRESS'; ?>
            </button>
        </form>
    </div>
</div>

<style>
.push-result-block { display:flex; flex-wrap:wrap; gap:8px; margin-bottom:14px; }
.push-ok   { font-size:0.8rem; padding:3px 10px; border-radius:3px; background:rgba(76,175,80,0.15); color:#4caf50; border:1px solid rgba(76,175,80,0.3); }
.push-fail { font-size:0.8rem; padding:3px 10px; border-radius:3px; background:rgba(197,84,0,0.15);  color:#c55400; border:1px solid rgba(197,84,0,0.3); }
</style>
<?php include 'core/admin-footer.php'; ?>
<?php // ===== SNAPSMACK EOF =====
