<?php
/**
 * SNAPSMACK - PHOTO CHALLENGE public board (/board)
 *
 * 0.7.621D: served THROUGH the CMS. The site's own skin header (top nav) and
 * skin footer (bottom nav) now wrap the board, so /board matches every other
 * page on the site instead of being a standalone page with its own chrome.
 * The entry grid is the shared [board] renderer (pc_board_embed_html) — same
 * ranked data, same look, no participant image stored: every card hotlinks the
 * origin thumbnail and links, rel=canonical, back to the origin post.
 *
 * 404s (redirects to archive) unless the challenge feed is enabled.
 *
 * SNAPSMACK_EOF_HEADER
 *     <?php // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 */

ini_set('display_errors', 0);
ini_set('log_errors', 1);
error_reporting(E_ALL);

require_once __DIR__ . '/core/db.php';
require_once __DIR__ . '/core/parser.php';
require_once __DIR__ . '/core/skin-settings.php';
require_once __DIR__ . '/core/skin-view-model.php';
require_once __DIR__ . '/core/stats-logger.php';   // snapsmack_log_hit()
require_once __DIR__ . '/core/fediverse.php';      // pulls core/photochallenge.php (pc_*)

$settings    = [];
$active_skin = 'smackdown';

try {
    $snapsmack = new SnapSmack($pdo);
    $settings  = $pdo->query("SELECT setting_key, setting_val FROM snap_settings")->fetchAll(PDO::FETCH_KEY_PAIR);

    require_once __DIR__ . '/core/maintenance-gate.php';

    if (!defined('BASE_URL')) {
        define('BASE_URL', rtrim($settings['site_url'] ?? 'https://example.com/', '/') . '/');
    }

    $active_skin = $settings['active_skin'] ?? 'smackdown';
    if (function_exists('snapsmack_is_mobile') && defined('SNAPSMACK_MOBILE_SKIN')
        && snapsmack_is_mobile() && is_dir(__DIR__ . '/skins/' . SNAPSMACK_MOBILE_SKIN)) {
        $active_skin = SNAPSMACK_MOBILE_SKIN;
    }
    if (function_exists('snapsmack_apply_skin_settings')) {
        snapsmack_apply_skin_settings($settings, $active_skin);
        $skin_view = snapsmack_prepare_skin_view($pdo, $settings, $active_skin);
    }
} catch (Throwable $e) {
    error_log('BOARD_TRANSMISSION_ERROR: ' . $e->getMessage());
    http_response_code(500);
    die('Sorry — something went wrong loading the board. Please try again shortly.');
}

// The board only exists when the challenge feed is on — same guard as before.
if (!function_exists('pc_enabled') || !pc_enabled($settings) || !pc_feed_enabled($settings)) {
    header('Location: ' . BASE_URL . 'archive.php');
    exit;
}

$esc        = static fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
$page_title = 'The Board';
$skin_path  = 'skins/' . $active_skin;

// SS-2144: the document below wraps the board in skins/<slug>/skin-meta.php,
// skin-header.php and skin-footer.php (0.7.622D, "serve /board through the
// CMS"). The strict conversion of 28 September (0.7.773D) deleted those from
// every skin, so /board loaded no stylesheet at all; 0.7.772D is the last
// release that drew it styled. A strict skin now draws /board as the static
// page it was: "The Board" over the same [board] renderer the body below
// calls, inside the skin's own page template. Any failure falls through to
// the page below rather than showing the visitor an error.
if (isset($skin_view)) {
    require_once __DIR__ . '/core/public-runtime.php';
    if (snapsmack_render_standalone_route($pdo, $settings, (string)$active_skin, $skin_view, [
        'view' => 'page',
        'slug' => 'board',
        'page_item' => ['slug' => 'board', 'title' => $page_title, 'content' => '[board]'],
    ])) exit;
}

// SS-2152: not again if the renderer above already counted this visit
// before the skin failed and fell back to this page.
if (function_exists('snapsmack_log_hit') && empty($GLOBALS['snapsmack_hit'])) {
    snapsmack_log_hit($pdo, $settings, ['page_type' => 'page', 'page_slug' => 'board']);
}

if (file_exists(__DIR__ . '/' . $skin_path . '/skin-meta.php')) {
    include __DIR__ . '/' . $skin_path . '/skin-meta.php';
}
?>

<body class="static-transmission page-slug-board">
    <div id="page-wrapper">
        <div id="scroll-stage">

            <?php
            // Top nav — the site's own header (skin's, else the core fallback).
            $header_file = __DIR__ . '/' . $skin_path . '/skin-header.php';
            if (file_exists($header_file)) {
                include $header_file;
            } else {
                include __DIR__ . '/core/header.php';
            }
            ?>

            <div class="static-content">
                <h1 class="static-page-title"><?php echo $esc($page_title); ?></h1>
                <div class="description">
                    <?php echo pc_board_rounds_embed_html($pdo, $settings); ?>
                </div>
            </div>

            <?php
            // Bottom nav — the site's own footer.
            $footer_file = __DIR__ . '/' . $skin_path . '/skin-footer.php';
            if (file_exists($footer_file)) {
                include $footer_file;
            }
            ?>
        </div>
    </div>

    <?php include __DIR__ . '/core/footer-scripts.php'; ?>
</body>
</html>
<?php // ===== SNAPSMACK EOF =====
