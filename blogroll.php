<?php
/**
 * SNAPSMACK - Public blogroll network
 *
 * Renders a categorized list of external peer links. Inherits static page styling
 * and respects the skin system for headers and footers.
 */

/**
 * SNAPSMACK_EOF_HEADER
 *     <?php // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 * Missing or different = truncated/corrupted. Restore before saving.
 */


ini_set('display_errors', 0);
ini_set('log_errors', 1);
error_reporting(E_ALL);

require_once __DIR__ . '/core/db.php';
require_once __DIR__ . '/core/site-list.php';
require_once __DIR__ . '/core/skin-settings.php';
require_once __DIR__ . '/core/skin-view-model.php';

// SMACKBACK: silent stat check on public page loads
try {
    $_smack_cfg = $pdo->query(
        "SELECT setting_key, setting_val FROM snap_settings
         WHERE setting_key IN ('smackback_enabled', 'smackback_pageload_check')"
    )->fetchAll(PDO::FETCH_KEY_PAIR);
    if (($_smack_cfg['smackback_enabled'] ?? '0') === '1'
        && ($_smack_cfg['smackback_pageload_check'] ?? '0') === '1') {
        require_once __DIR__ . '/core/smackback.php';
        smackback_verify_quick();
    }
    unset($_smack_cfg);
} catch (PDOException $e) { /* non-fatal */ }

// --- INITIALIZATION ---
// Initialize defaults to prevent crashes if settings are missing
$settings    = [];
$site_name   = 'SNAPSMACK';
$active_skin = 'smackdown';

try {
    // --- SETTINGS LOADING ---
    $settings = $pdo->query("SELECT setting_key, setting_val FROM snap_settings")->fetchAll(PDO::FETCH_KEY_PAIR);
    require_once __DIR__ . '/core/maintenance-gate.php';

    // Define BASE_URL with trailing slash for consistent asset loading
    if (!defined('BASE_URL')) {
        $db_url = $settings['site_url'] ?? '/';
        define('BASE_URL', rtrim($db_url, '/') . '/');
    }

    $active_skin = $settings['active_skin'] ?? 'smackdown';
    $site_name   = $settings['site_name'] ?? $site_name;

    // A phone gets the site's phone skin, chosen by content model (SS-1090).
    $active_skin = snapsmack_visitor_skin($settings, (string)$active_skin);

    // Overlay skin-scoped settings so each skin retains its own customizations
    snapsmack_apply_skin_settings($settings, $active_skin);
    $skin_view = snapsmack_prepare_skin_view($pdo, $settings, $active_skin);

    // Legacy links remain valid, but strict skins own their complete document
    // shell. Route the old PHP entry point through the bounded controller so
    // the selected skin, its assets, and its presentation settings are kept.
    $active_manifest = load_skin_manifest($active_skin);
    if (in_array((string)($active_manifest['cms_controller'] ?? ''), ['smacktalk', 'public'], true)) {
        header('Location: ' . snapsmack_public_route_url(
            BASE_URL,
            $skin_view['route_aliases'] ?? [],
            'blogroll',
            'blogroll'
        ), true, 301);
        exit;
    }

    // --- ACCESS CONTROL ---
    // Redirect to home if blogroll feature is disabled
    if (($settings['blogroll_enabled'] ?? '1') == '0') {
        header("Location: " . (defined('BASE_URL') ? BASE_URL : '/'));
        exit;
    }

    // --- PEER LOOKUP ---
    // Fetch all peer links with their category names for display grouping
    $peers = $pdo->query(
        "SELECT b.*, c.cat_name
         FROM snap_blogroll b
         LEFT JOIN snap_blogroll_cats c ON b.cat_id = c.id
         ORDER BY c.cat_name ASC, b.peer_name ASC"
    )->fetchAll(PDO::FETCH_ASSOC);

    // --- RENDER-TIME MAINTENANCE FILTER ---
    // A site in maintenance must never be LINKED from any blogroll. The pushed
    // snapshot in snap_blogroll can be stale (a peer went down after the last
    // push), so we also drop, at render, any peer whose URL matches a mesh node
    // currently in maintenance. This is authoritative on a HUB (it holds live
    // node status); on a standalone/spoke the lookup is simply empty (no-op),
    // and those sites self-heal via the hub's auto re-push. Best-effort: any
    // error leaves $peers untouched.
    try {
        $maint_rows = $pdo->query(
            "SELECT site_url FROM snap_multisite_nodes WHERE maintenance_mode = 1"
        )->fetchAll(PDO::FETCH_COLUMN);
        if ($maint_rows) {
            $maint = array_map(function ($u) { return snap_site_list_address(rtrim((string)$u, '/')); }, $maint_rows);
            $peers = array_values(array_filter($peers, function ($p) use ($maint) {
                return !in_array(snap_site_list_address(rtrim((string)($p['peer_url'] ?? ''), '/')), $maint, true);
            }));
        }
    } catch (Exception $e) { /* no mesh table / standalone — leave $peers as-is */ }

} catch (Exception $e) {
    // Fail-safe error display for database or connection issues
    error_log('BLOGROLL_TRANSMISSION_ERROR: ' . $e->getMessage());
    http_response_code(500);
    die('Sorry — something went wrong loading this page. Please try again shortly.');
}

$skin_path = 'skins/' . $active_skin;

// Include skin meta template if available
if (file_exists(__DIR__ . '/' . $skin_path . '/skin-meta.php')) {
    include __DIR__ . '/' . $skin_path . '/skin-meta.php';
}
?>

<link rel="stylesheet" href="<?php echo BASE_URL; ?>assets/css/public-facing.css?v=<?php echo SNAPSMACK_VERSION_SHORT; ?>">

<body class="static-transmission is-blogroll">
    <div id="page-wrapper">
        <div id="scroll-stage">

            <?php
            // Load header from active skin or fall back to core default
            $header_file = __DIR__ . '/' . $skin_path . '/skin-header.php';
            if (file_exists($header_file)) {
                include $header_file;
            } else {
                include __DIR__ . '/core/header.php';
            }
            ?>

            <div class="blogroll-canvas">
                <h1 class="static-page-title">BLOGROLL</h1>

                <?php if (empty($peers)): ?>
                    <p class="dim">The network is currently offline. No peers found.</p>

                <?php else:
                    // --- PEER GROUPING + DEDUP (0.7.79) ---
                    // Organize peers into an associative array keyed by category name.
                    // Dedup by lowercased URL across ALL sections — when a URL appears
                    // in both a local category AND a hub-synced category, the first
                    // occurrence wins and subsequent ones are silently dropped.
                    // Local entries (source_hub_url IS NULL) are returned first by
                    // category-name sort if "" sorts before any "Hub: ..." string,
                    // but we explicitly prefer local just in case.
                    // Anti-fingerprint: strip any 'Hub: ...' prefix from public
                    // category labels. We do not advertise to visitors that this
                    // site is part of a multisite mesh — that's an attack vector.
                    $cleanCat = function($name) {
                        $n = (string)($name ?? '');
                        // Strip "Hub: ..." prefix inserted by old sync code
                        if (stripos($n, 'Hub:') === 0) {
                            $n = trim(substr($n, 4));
                        }
                        // Replace domain-like category names (e.g. "FOUNDTEXTURES.CA") with a
                        // generic label — we do not expose hub provenance to visitors.
                        if (preg_match('/^[A-Z0-9][A-Z0-9\-]*(\.[A-Z0-9\-]+)+$/i', trim($n))) {
                            $n = 'THE NETWORK';
                        }
                        return $n ?: 'THE NETWORK';
                    };

                    $grouped     = [];
                    $seen_urls   = [];
                    // First pass: index local-only entries.
                    foreach ($peers as $p) {
                        $url_key = strtolower(trim((string)($p['peer_url'] ?? '')));
                        if ($url_key === '' || isset($seen_urls[$url_key])) continue;
                        if (!empty($p['source_hub_url'])) continue;
                        $seen_urls[$url_key] = true;
                        $cat = $cleanCat($p['cat_name']);
                        $grouped[$cat][] = $p;
                    }
                    // Second pass: hub-synced entries that aren't already shown.
                    foreach ($peers as $p) {
                        $url_key = strtolower(trim((string)($p['peer_url'] ?? '')));
                        if ($url_key === '' || isset($seen_urls[$url_key])) continue;
                        $seen_urls[$url_key] = true;
                        $cat = $cleanCat($p['cat_name']);
                        $grouped[$cat][] = $p;
                    }

                    // --- SECTION ORDER ---
                    // Categories arrive alphabetically from the query, which buried
                    // MY BLOGS in the middle of the page (F, I, M, W...). A blogroll
                    // is a list of OTHER people's sites; your own belong at the END,
                    // after the recommendations, so a visitor reads the generosity
                    // before the self-promotion. Pin the own-sites sections to the
                    // bottom; everything else keeps its A-Z order.
                    $pin_last = ['my blogs', 'my sites', 'the network'];
                    uksort($grouped, function ($a, $b) use ($pin_last) {
                        $a_pin = in_array(strtolower(trim((string)$a)), $pin_last, true) ? 1 : 0;
                        $b_pin = in_array(strtolower(trim((string)$b)), $pin_last, true) ? 1 : 0;
                        if ($a_pin !== $b_pin) return $a_pin - $b_pin;
                        return strcasecmp((string)$a, (string)$b);
                    });

                    // Render each category block
                    foreach ($grouped as $cat_name => $cat_peers):
                ?>
                    <div class="blogroll-category-block">
                        <?php if ($cat_name !== ''): ?>
                            <h2 class="blogroll-category-heading"><?php echo htmlspecialchars(strtoupper($cat_name)); ?></h2>
                        <?php endif; ?>
                        <div class="blogroll-grid">
                            <?php foreach ($cat_peers as $p): ?>
                                <div class="blogroll-peer">
                                    <div class="blogroll-peer-name">
                                        <a href="<?php echo htmlspecialchars($p['peer_url']); ?>" target="_blank" rel="noopener noreferrer">
                                            <?php echo htmlspecialchars($p['peer_name']); ?>
                                        </a>
                                    </div>
                                    <p class="blogroll-peer-desc"><?php echo htmlspecialchars($p['peer_desc']); ?></p>
                                    <a class="blogroll-peer-url dim" href="<?php echo htmlspecialchars($p['peer_url']); ?>" target="_blank" rel="noopener noreferrer"><?php echo htmlspecialchars($p['peer_url']); ?></a>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    </div>

                <?php endforeach;
                endif; ?>

            </div><?php
            // Load skin footer if present
            $footer_file = __DIR__ . '/' . $skin_path . '/skin-footer.php';
            if (file_exists($footer_file)) {
                include $footer_file;
            }
            ?>

        </div></div>
    <?php include __DIR__ . '/core/footer-scripts.php'; ?>
</body>
</html>
<?php // ===== SNAPSMACK EOF =====
