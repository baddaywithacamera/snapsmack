<?php
/**
 * SNAPSMACK - Privacy Policy Public Page
 *
 * Renders the site's privacy policy using the active skin.
 * Content is managed in the admin at smack-privacy.php.
 * Redirects to homepage if the privacy policy is not enabled or has no content.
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
require_once __DIR__ . '/core/parser.php';
require_once __DIR__ . '/core/skin-settings.php';
require_once __DIR__ . '/core/skin-view-model.php';
require_once __DIR__ . '/core/stats-logger.php';

$settings  = [];
$site_name = '';

try {
    $snapsmack = new SnapSmack($pdo);

    $settings = $pdo->query("SELECT setting_key, setting_val FROM snap_settings")->fetchAll(PDO::FETCH_KEY_PAIR);

    if (!defined('BASE_URL')) {
        $db_url = $settings['site_url'] ?? 'https://example.com/';
        define('BASE_URL', rtrim($db_url, '/') . '/');
    }

    // Redirect if privacy policy is not enabled or has no content
    if (empty($settings['privacy_policy_enabled']) || $settings['privacy_policy_enabled'] !== '1'
        || empty(trim($settings['privacy_policy_content'] ?? ''))) {
        header("Location: " . BASE_URL);
        exit;
    }

    $active_skin = $settings['active_skin'] ?? '50-shades-of-noah-grey';
    $site_name   = $settings['site_name'] ?? '';

    // A phone gets the site's phone skin, chosen by content model (SS-1090).
    $active_skin = snapsmack_visitor_skin($settings, (string)$active_skin);

    snapsmack_apply_skin_settings($settings, $active_skin);
    $skin_view = snapsmack_prepare_skin_view($pdo, $settings, $active_skin);

} catch (Exception $e) {
    error_log('PRIVACY_PAGE_ERROR: ' . $e->getMessage());
    http_response_code(500);
    die('Sorry — something went wrong loading this page. Please try again shortly.');
}

$pp_title   = htmlspecialchars($settings['privacy_policy_title'] ?? 'Privacy Policy');
$pp_content = $settings['privacy_policy_content'] ?? '';
$skin_path  = 'skins/' . $active_skin;

// SS-2144: the document below is built from skins/<slug>/skin-meta.php,
// skin-header.php and skin-footer.php. The strict conversion of 28 September
// (0.7.773D) deleted those from every skin, so from then on this page loaded
// no stylesheet at all; 0.7.772D is the last release that drew it styled. A
// strict skin draws it now as the static page it always was: the same title
// and the same policy text, inside the skin's own page template. Any failure
// falls through to the page below rather than showing the visitor an error.
require_once __DIR__ . '/core/public-runtime.php';
if (snapsmack_render_standalone_route($pdo, $settings, (string)$active_skin, $skin_view, [
    // 'page' with no slug is the controller's cheapest answer; page_item
    // replaces it (core/public-runtime.php).
    'view' => 'page',
    'hit_page_type' => 'privacy-policy',
    'page_item' => [
        'slug'    => 'privacy-policy',
        'title'   => (string)($settings['privacy_policy_title'] ?? 'Privacy Policy'),
        'content' => (string)$pp_content,
    ],
])) exit;

// SS-2152: the renderer counts the visit before it draws. If the skin then
// failed and this page is the fallback, that count stands (the beacon needs
// its id); counting again here made two rows for one visit.
if (empty($GLOBALS['snapsmack_hit'])) {
    snapsmack_log_hit($pdo, $settings, ['page_type' => 'privacy-policy']);
}

if (file_exists(__DIR__ . '/' . $skin_path . '/skin-meta.php')) {
    include __DIR__ . '/' . $skin_path . '/skin-meta.php';
}
?>

<body class="static-transmission">
    <div id="page-wrapper">
        <div id="scroll-stage">

            <?php
            $header_file = __DIR__ . '/' . $skin_path . '/skin-header.php';
            if (file_exists($header_file)) {
                include $header_file;
            } else {
                include __DIR__ . '/core/header.php';
            }
            ?>

            <div class="static-content">
                <h1 class="static-page-title"><?php echo $pp_title; ?></h1>
                <div class="static-page-body">
                    <?php echo $pp_content; ?>
                </div>
            </div>

            <?php
            $footer_file = __DIR__ . '/' . $skin_path . '/skin-footer.php';
            if (file_exists($footer_file)) {
                include $footer_file;
            } else {
                include __DIR__ . '/core/footer.php';
            }
            ?>

        </div>
    </div>
</body>
</html>
<?php // ===== SNAPSMACK EOF =====
