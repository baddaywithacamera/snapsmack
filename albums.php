<?php
/**
 * SNAPSMACK - Public Album Listing Page
 *
 * Displays all albums that contain at least one published image.
 * Each album shows a representative thumbnail (most recent image),
 * album name, image count, and date of the latest entry. Skins
 * can provide an album-list.php template to control presentation;
 * otherwise a minimal default listing is rendered.
 *
 * Variables passed to skin template (album-list.php):
 *   $albums     — Array of album rows, each containing:
 *                  id, album_name, album_description, img_count,
 *                  latest_date, cover_file, cover_title, cover_slug
 *   $settings   — Full settings array
 *   $site_name  — Site display name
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
$settings = [];
$site_name = 'ISWA.CA';
$active_skin = 'smackdown';

try {
    $snapsmack = new SnapSmack($pdo);

    // --- SETTINGS LOADING ---
    $settings = $pdo->query("SELECT setting_key, setting_val FROM snap_settings")->fetchAll(PDO::FETCH_KEY_PAIR);
    require_once __DIR__ . '/core/maintenance-gate.php';

    if (!defined('BASE_URL')) {
        $db_url = $settings['site_url'] ?? 'https://example.com/';
        define('BASE_URL', rtrim($db_url, '/') . '/');
    }

    $active_skin = $settings['active_skin'] ?? 'smackdown';
    $site_name = $settings['site_name'] ?? $site_name;

    // Force mobile skin on phones
    if (snapsmack_is_mobile() && is_dir(__DIR__ . '/skins/' . SNAPSMACK_MOBILE_SKIN)) {
        $active_skin = SNAPSMACK_MOBILE_SKIN;
    }

    // Overlay skin-scoped settings
    snapsmack_apply_skin_settings($settings, $active_skin);
    $skin_view = snapsmack_prepare_skin_view($pdo, $settings, $active_skin);

    // --- ALBUM QUERY ---
    // Fetch all albums that contain at least one published image.
    // Derives cover image (most recent), image count, and latest date
    // from the image table via the album mapping.
    $now_local = date('Y-m-d H:i:s');

    // Aggregate per album (count + latest date) in ONE grouped scan. The old
    // query carried a per-album correlated cover subquery — O(albums×images),
    // which 524'd (Cloudflare origin timeout) on large imports (~10k photos).
    // Covers are now resolved in bulk below, with no correlated subqueries and
    // no window functions (runs on any MariaDB/MySQL).
    // Defensive: album view-tally column (canonical owns it; this catches
    // installs updating from before it existed). Harmless if already present.
    try { $pdo->exec("ALTER TABLE snap_albums ADD COLUMN IF NOT EXISTS `view_count` int NOT NULL DEFAULT 0"); } catch (Exception $e) {}

    $agg = $pdo->prepare("
        SELECT a.id, a.album_name, a.album_description, a.featured_post_id, a.view_count,
               COUNT(i.id) AS img_count, MAX(i.img_date) AS latest_date
        FROM snap_albums a
        INNER JOIN snap_image_album_map m ON a.id = m.album_id
        INNER JOIN snap_images i ON m.image_id = i.id
            AND i.img_status = 'published'
            AND i.img_date <= ?
        GROUP BY a.id, a.album_name, a.album_description, a.featured_post_id, a.view_count
        ORDER BY latest_date DESC
    ");
    $agg->execute([$now_local]);
    $albums = $agg->fetchAll(PDO::FETCH_ASSOC);

    if ($albums) {
        // 1) Most-recent published image per album (groupwise-max resolved in
        //    PHP — single date-desc scan, first row seen per album wins).
        $latest = $pdo->prepare("
            SELECT m.album_id,
                   i.img_file, i.img_thumb_square, i.img_title, i.img_slug
            FROM snap_image_album_map m
            INNER JOIN snap_images i ON m.image_id = i.id
                AND i.img_status = 'published'
                AND i.img_date <= ?
            ORDER BY m.album_id ASC, i.id DESC
        ");
        $latest->execute([$now_local]);
        $cover_by_album = [];
        foreach ($latest as $r) {
            if (!isset($cover_by_album[$r['album_id']])) {
                $cover_by_album[$r['album_id']] = $r;
            }
        }

        // 2) Explicit cover overrides (snap_albums.featured_post_id — the column
        //    the admin album editor AND the FLKR FCKR importer both write; the old
        //    cover_image_id column was never populated, so every album fell through
        //    to newest-image and shared cross-album photos collapsed to dup covers).
        $cover_ids = array_filter(array_map(
            static fn($a) => (int)($a['featured_post_id'] ?? 0), $albums
        ));
        $override = [];
        if ($cover_ids) {
            $ph = implode(',', array_fill(0, count($cover_ids), '?'));
            $os = $pdo->prepare(
                "SELECT id, img_file, img_thumb_square, img_title, img_slug
                 FROM snap_images
                 WHERE id IN ($ph) AND img_status = 'published'"
            );
            $os->execute(array_values($cover_ids));
            foreach ($os->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $override[(int)$r['id']] = $r;
            }
        }

        // Merge cover fields onto each album (explicit override wins, else newest).
        foreach ($albums as &$a) {
            $cid = (int)($a['featured_post_id'] ?? 0);
            $cov = ($cid && isset($override[$cid]))
                 ? $override[$cid]
                 : ($cover_by_album[$a['id']] ?? null);
            $a['cover_file']  = $cov['img_file']         ?? null;
            $a['cover_thumb'] = $cov['img_thumb_square'] ?? null;
            $a['cover_title'] = $cov['img_title']        ?? null;
            $a['cover_slug']  = $cov['img_slug']         ?? null;
        }
        unset($a);
    }

} catch (Exception $e) {
    error_log('ALBUM_LISTING_ERROR: ' . $e->getMessage());
    http_response_code(500);
    die('Sorry — something went wrong loading this page. Please try again shortly.');
}

// SS-2144: the document below is built from skins/<slug>/skin-meta.php,
// skin-header.php and skin-footer.php. The strict conversion of 28 September
// (0.7.773D) deleted those from every skin, so from then on this page loaded
// no stylesheet at all; 0.7.772D is the last release that drew it styled.
//
// A photoblog skin has had a strict albums page of its own since then -- the
// one /albums opens, with each album's name, cover and link (SS-2018) -- and
// the photoblog menu's Albums item still links HERE. So draw that page here,
// the way collections.php draws /collections: not a redirect, because Apache
// MultiViews can resolve /albums to this very file. Any failure falls through
// to the page below rather than showing the visitor an error.
//
// A SMACKTALK skin is deliberately not handed over: its front controller
// answers /albums with a 404 and its layouts draw no albums page, so there is
// no styled albums page to hand this request to. That is held for a ruling.
require_once __DIR__ . '/core/skin-manifest.php';
if ((string)(load_skin_manifest((string)$active_skin)['cms_controller'] ?? '') === 'public') {
    require_once __DIR__ . '/core/public-runtime.php';
    if (snapsmack_render_standalone_route($pdo, $settings, (string)$active_skin, $skin_view, [
        'view' => 'albums',
    ])) exit;
}

$page_title = "Albums";
$skin_path  = 'skins/' . $active_skin;

if (file_exists(__DIR__ . '/' . $skin_path . '/skin-meta.php')) {
    include __DIR__ . '/' . $skin_path . '/skin-meta.php';
}
?>

<body class="album-listing-page">
    <div id="page-wrapper">

        <?php
        $header_file = __DIR__ . '/' . $skin_path . '/skin-header.php';
        include (file_exists($header_file)) ? $header_file : __DIR__ . '/core/header.php';
        ?>

        <div id="scroll-stage">

            <?php
            // Skin-specific album listing template
            $skin_album_list = __DIR__ . '/' . $skin_path . '/album-list.php';
            if (file_exists($skin_album_list)):
                include $skin_album_list;
            else:
            ?>
            <!-- Default album listing (no skin template) -->
            <div style="max-width: 960px; margin: 40px auto; padding: 0 24px;">
                <h2 style="text-transform: uppercase; letter-spacing: 3px; font-size: 14px; margin-bottom: 32px;">Albums</h2>
                <?php if ($albums): ?>
                    <?php foreach ($albums as $album):
                        $album_url = BASE_URL . 'archive.php?album=' . $album['id'];
                        $thumb_url = '';
                        if (!empty($album['cover_thumb'])) {
                            $thumb_url = BASE_URL . ltrim($album['cover_thumb'], '/');
                        } elseif (!empty($album['cover_file'])) {
                            $full = ltrim($album['cover_file'], '/');
                            $fn = basename($full);
                            $dir = str_replace($fn, '', $full);
                            $thumb_url = BASE_URL . $dir . 'thumbs/t_' . $fn;
                        }
                    ?>
                        <div style="display: flex; gap: 24px; margin-bottom: 24px; border: 1px solid #333; padding: 0;">
                            <?php if ($thumb_url): ?>
                                <a href="<?php echo $album_url; ?>" style="flex: 0 0 140px;">
                                    <img src="<?php echo $thumb_url; ?>" alt="" style="width: 140px; height: 140px; object-fit: cover; display: block;">
                                </a>
                            <?php endif; ?>
                            <div style="padding: 20px 20px 20px 0; display: flex; flex-direction: column; justify-content: center;">
                                <a href="<?php echo $album_url; ?>" style="text-transform: uppercase; letter-spacing: 2px; font-size: 14px;">
                                    <?php echo htmlspecialchars($album['album_name']); ?>
                                </a>
                                <div style="font-size: 11px; text-transform: uppercase; letter-spacing: 1px; margin-top: 6px; opacity: 0.6;">
                                    <?php echo $album['img_count']; ?> IMAGE<?php echo $album['img_count'] != 1 ? 'S' : ''; ?>
                                    <?php if (!empty($album['latest_date'])): ?>
                                        &middot; POSTED <?php echo strtoupper(date('j F Y', strtotime($album['latest_date']))); ?>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </div>
                    <?php endforeach; ?>
                <?php else: ?>
                    <p style="opacity: 0.5; text-align: center; padding: 60px 0;">No albums found.</p>
                <?php endif; ?>
            </div>
            <?php endif; ?>

            <?php
            $footer_file = __DIR__ . '/' . $skin_path . '/skin-footer.php';
            if (file_exists($footer_file)) include $footer_file;
            ?>
        </div>
    </div>

    <?php include __DIR__ . '/core/footer-scripts.php'; ?>

</body>
</html>
<?php // ===== SNAPSMACK EOF =====
