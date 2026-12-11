<?php
/**
 * SNAPSMACK - Static page editor and manager
 *
 * Provides creation, modification, and deletion of static pages.
 * Automatically converts plain text to HTML with paragraph wrapping.
 */

/**
 * SNAPSMACK_EOF_HEADER
 *     <?php // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 * Missing or different = truncated/corrupted. Restore before saving.
 */




require_once 'core/auth-smack.php';

// --- PLAIN TEXT TO HTML CONVERTER ---
// Converts plain text input into properly wrapped HTML paragraphs.
// Respects shortcodes and prevents double-wrapping of existing markup.
function smack_autop($text) {
    if (trim($text) === '') return '';

    // If the text is already HTML, return as-is to prevent double-wrapping.
    if (preg_match('/^\s*<p/i', $text)) {
        return $text;
    }

    // Remove line breaks after shortcodes to avoid extra spacing.
    $text = preg_replace('/(\[img:[^\]]+\])\s*\n+/', '$1', $text);
    $text = str_replace(["\r\n", "\r"], "\n", $text);

    // Protect block-level HTML (lists, tables, blockquotes, etc.) from
    // paragraph wrapping. Extract them, leave placeholders, restore after.
    $protected = [];
    $text = preg_replace_callback(
        '/<(ul|ol|table|blockquote|pre|div|figure|section|aside)[\s>].*?<\/\1>/si',
        function ($m) use (&$protected) {
            $key = '<!--BLOCK:' . count($protected) . '-->';
            $protected[$key] = $m[0];
            return "\n\n" . $key . "\n\n";
        },
        $text
    );

    // Split by blank lines to identify paragraph boundaries.
    $chunks = preg_split('/\n\n+/', $text, -1, PREG_SPLIT_NO_EMPTY);

    foreach ($chunks as &$chunk) {
        $trimmed = trim($chunk);
        // Don't wrap placeholders or standalone shortcodes in <p> tags
        if (str_starts_with($trimmed, '<!--BLOCK:')) {
            $chunk = $trimmed;
        } elseif (preg_match('/^\[img:\s*\d+(?:\s*\|[^\]]*)*\]$/', $trimmed)) {
            $chunk = $trimmed;
        } elseif (preg_match('/^\[(?:mosaic-images:[1-9]\d{0,9}(?:,[1-9]\d{0,9}){1,499}\s+layout=(?:masonry|one-column)|spacer:\s*\d+)\]$/i', $trimmed)) {
            $chunk = $trimmed;
        } else {
            $chunk = '<p>' . nl2br($trimmed) . '</p>';
        }
    }

    $result = implode("\n", $chunks);

    // Restore protected blocks
    foreach ($protected as $key => $block) {
        $result = str_replace($key, $block, $result);
    }

    return $result;
}

// --- HTML TO PLAIN TEXT REVERTER ---
// Converts stored HTML back to plain text for editing in the textarea.
// Removes wrapping tags and normalizes line breaks.
function smack_reverse_autop($text) {
    $text = str_replace('<p>', '', $text);
    $text = str_replace('</p>', "\n", $text);
    $text = preg_replace('/<br\s*\/?>/i', '', $text);
    return trim($text);
}

// --- FORM SUBMISSION HANDLER ---
// Saves new pages or updates existing ones.
require_once __DIR__ . '/core/alternates.php';
$xo_page_enabled = smack_is_admin()
    && snapsmack_crossover_enabled(snapsmack_crossover_active_manifest($settings ?? $pdo->query('SELECT setting_key, setting_val FROM snap_settings')->fetchAll(PDO::FETCH_KEY_PAIR), __DIR__));
if (isset($_POST['save_page'])) {
    $id = $_POST['page_id'] ?: null;
    $title = $_POST['title'];
    $slug = $_POST['slug'];

    // Convert plain text to HTML before storing.
    $content = smack_autop($_POST['content']);
    $asset        = $_POST['image_asset'];
    $raw_size     = $_POST['image_size']  ?? 'full';
    $raw_align    = $_POST['image_align'] ?? 'center';
    $image_size   = in_array($raw_size,  ['full','medium','small'])  ? $raw_size  : 'full';
    $image_align  = in_array($raw_align, ['center','left','right'])  ? $raw_align : 'center';
    $image_shadow = ($_POST['image_shadow'] ?? '0') === '1' ? 1 : 0;

    // `slug` carries a UNIQUE key. A collision (e.g. saving a second "about")
    // makes execute() throw an uncaught PDOException that 500s the whole Page
    // Manager — the visitor sees a blank error page, not "that slug is taken".
    // Check first (excluding the row being edited), and wrap the write as well
    // so nothing in this handler can ever hard-fail the page again.
    $dupe = $pdo->prepare("SELECT id FROM snap_pages WHERE slug = ?" . ($id ? " AND id <> ?" : ""));
    $dupe->execute($id ? [$slug, $id] : [$slug]);

    if ($dupe->fetchColumn()) {
        $msg = 'A page with the slug "' . htmlspecialchars($slug) . '" already exists. Edit that page, or choose a different slug.';
    } else {
        try {
            if ($id) {
                $stmt = $pdo->prepare("UPDATE snap_pages SET title = ?, slug = ?, content = ?, image_asset = ?, image_size = ?, image_align = ?, image_shadow = ? WHERE id = ?");
                $stmt->execute([$title, $slug, $content, $asset, $image_size, $image_align, $image_shadow, $id]);
            } else {
                // is_active is written EXPLICITLY. It used to be left out so a
                // new page took the column default, and the canonical schema
                // defaults it to 1 — but an install whose snap_pages predates
                // that default, or was built by some other hand, gets whatever
                // ITS column says. A page created there is invisible: no nav
                // link, nothing in the sitemap, 404 on its own URL, while the
                // Page Manager lists it looking perfectly normal. A page the
                // owner just created is a page they want visible, so say so
                // rather than inheriting an answer from the table.
                $stmt = $pdo->prepare("INSERT INTO snap_pages (title, slug, content, image_asset, image_size, image_align, image_shadow, is_active) VALUES (?, ?, ?, ?, ?, ?, ?, 1)");
                $stmt->execute([$title, $slug, $content, $asset, $image_size, $image_align, $image_shadow]);
            }
            if ($xo_page_enabled && is_string($_POST['alt_page_title'] ?? null)) {
                $ref = snapsmack_alternate_ref('page', (string)($id ?: $pdo->lastInsertId()), 'title');
                if ($ref !== '') snapsmack_alternates_save_form($pdo, [$ref => $_POST['alt_page_title']]);
            }
            $msg = "Static transmission synchronized. HTML hidden in interface.";
        } catch (PDOException $e) {
            $msg = "That page could not be saved — the slug may already be in use. Nothing was changed.";
        }
    }
}

// --- VISIBILITY HANDLER ---
// Every public reader of snap_pages is gated on is_active = 1: the nav in
// core/header.php and core/skin-view-model.php, the strict controller through
// core/public-repository.php, sitemap.php, the consent banner's privacy-page
// lookup. Nothing in this admin could SEE that column, let alone change it, so
// a page sitting at 0 was listed here as if it were fine and 404'd on the site
// with no control anywhere to bring it back. The only ways out were SMACKPRESS
// or a hand-written UPDATE.
if (isset($_GET['toggle'])) {
    csrf_verify();
    $pdo->prepare("UPDATE snap_pages SET is_active = 1 - COALESCE(is_active, 0) WHERE id = ?")
        ->execute([(int)$_GET['toggle']]);
    header("Location: smack-pages.php");
    exit;
}

// --- DELETION HANDLER ---
// Removes a page record from the database.
if (isset($_GET['delete'])) {
    csrf_verify(); // SECAUDIT 047 — GET deletion must carry the CSRF token
    $stmt = $pdo->prepare("DELETE FROM snap_pages WHERE id = ?");
    $stmt->execute([$_GET['delete']]);
    require_once __DIR__ . '/core/alternates.php'; snapsmack_alternates_forget($pdo, 'page', (int)$_GET['delete']); // 1015D: no orphaned alternate text
    header("Location: smack-pages.php");
    exit;
}

// --- DATA RETRIEVAL ---
// Load the page for editing if an edit parameter is present.
$edit_page = null;
if (isset($_GET['edit'])) {
    $stmt = $pdo->prepare("SELECT * FROM snap_pages WHERE id = ?");
    $stmt->execute([$_GET['edit']]);
    $edit_page = $stmt->fetch();

    // Convert HTML back to plain text for the textarea.
    if ($edit_page) {
        $edit_page['content'] = smack_reverse_autop($edit_page['content']);
    }
}

$xo_page_title = '';
if ($xo_page_enabled && $edit_page) {
    $xo_ref = snapsmack_alternate_ref('page', (string)$edit_page['id'], 'title');
    $xo_page_title = (string)(snapsmack_alternates_all($pdo)[$xo_ref]['text'] ?? '');
}
if ($xo_page_enabled && is_string($_POST['alt_page_title'] ?? null)) {
    $xo_page_title = $_POST['alt_page_title'];
}

// Load all pages ordered by menu position.
$pages = $pdo->query("SELECT * FROM snap_pages ORDER BY menu_order ASC, title ASC")->fetchAll();

// Load media library assets for the picker modal.
$all_assets = $pdo->query("SELECT id, asset_name, asset_path FROM snap_assets ORDER BY created_at DESC")->fetchAll();

$page_title = "Page Manager";
include 'core/admin-header.php';
include 'core/sidebar.php';
?>

<div class="main">
    <h2>PAGE MANAGER</h2>

    <?php if(isset($msg)) echo "<div class='msg'>> $msg</div>"; ?>

    <form method="POST">
        <div class="box">
            <h3><?php echo $edit_page ? 'MODIFY EXISTING TRANSMISSION' : 'CREATE STATIC TRANSMISSION'; ?></h3>
            <input type="hidden" name="page_id" value="<?php echo $edit_page['id'] ?? ''; ?>">

            <label>Title</label>
            <input type="text" name="title" value="<?php echo htmlspecialchars($edit_page['title'] ?? ''); ?>" required>

            <?php if ($xo_page_enabled): ?>
                <label for="other-side-page-title">Other Side Title</label>
                <input type="text" name="alt_page_title" id="other-side-page-title" maxlength="255"
                       value="<?php echo htmlspecialchars($xo_page_title, ENT_QUOTES); ?>">
            <?php endif; ?>

            <label>Slug (URL Hook)</label>
            <input type="text" name="slug" value="<?php echo htmlspecialchars($edit_page['slug'] ?? ''); ?>" required>

            <label>Main Header Image (Optional)</label>
            <div class="hero-picker-wrap">
                <input type="hidden" name="image_asset" id="image_asset_val" value="<?php echo htmlspecialchars($edit_page['image_asset'] ?? ''); ?>">
                <div id="hero-preview" class="hero-preview">
                    <?php if (!empty($edit_page['image_asset'])): ?>
                        <img src="<?php echo htmlspecialchars(BASE_URL . ltrim($edit_page['image_asset'], '/')); ?>" alt="">
                    <?php else: ?>
                        <span class="dim">No image selected</span>
                    <?php endif; ?>
                </div>
                <div class="hero-picker-actions">
                    <button type="button" id="hero-pick-btn" class="btn-secondary">SELECT FROM LIBRARY</button>
                    <button type="button" id="hero-clear-btn" class="btn-secondary">CLEAR</button>
                </div>
            </div>

            <?php if (!empty($edit_page['image_asset'])): ?>
            <div class="dash-grid mt-12">
                <div class="lens-input-wrapper">
                    <label>IMAGE SIZE</label>
                    <select name="image_size">
                        <option value="full"   <?php echo ($edit_page['image_size'] ?? 'full')   === 'full'   ? 'selected' : ''; ?>>FULL WIDTH</option>
                        <option value="medium" <?php echo ($edit_page['image_size'] ?? 'full')   === 'medium' ? 'selected' : ''; ?>>MEDIUM (60%)</option>
                        <option value="small"  <?php echo ($edit_page['image_size'] ?? 'full')   === 'small'  ? 'selected' : ''; ?>>SMALL (35%)</option>
                    </select>
                </div>
                <div class="lens-input-wrapper">
                    <label>IMAGE ALIGNMENT</label>
                    <select name="image_align">
                        <option value="center" <?php echo ($edit_page['image_align'] ?? 'center') === 'center' ? 'selected' : ''; ?>>CENTRE</option>
                        <option value="left"   <?php echo ($edit_page['image_align'] ?? 'center') === 'left'   ? 'selected' : ''; ?>>LEFT</option>
                        <option value="right"  <?php echo ($edit_page['image_align'] ?? 'center') === 'right'  ? 'selected' : ''; ?>>RIGHT</option>
                    </select>
                </div>
                <div class="lens-input-wrapper">
                    <label>IMAGE SHADOW</label>
                    <select name="image_shadow">
                        <option value="0" <?php echo !($edit_page['image_shadow'] ?? 0) ? 'selected' : ''; ?>>NONE</option>
                        <option value="1" <?php echo  ($edit_page['image_shadow'] ?? 0) ? 'selected' : ''; ?>>SUBTLE DROP SHADOW</option>
                    </select>
                </div>
            </div>
            <?php endif; ?>

            <label>Content (Smackcodes and plain text only)</label>
            <div class="sc-toolbar" data-target="page-content">
                <div class="sc-row">
                    <button type="button" class="sc-btn" data-action="bold" title="Bold (Ctrl+B)">B</button>
                    <button type="button" class="sc-btn" data-action="italic" title="Italic (Ctrl+I)">I</button>
                    <button type="button" class="sc-btn" data-action="underline" title="Underline (Ctrl+U)">U</button>
                    <button type="button" class="sc-btn" data-action="link" title="Insert Link (Ctrl+K)">LINK</button>
                    <span class="sc-sep"></span>
                    <button type="button" class="sc-btn" data-action="h2" title="Heading 2">H2</button>
                    <button type="button" class="sc-btn" data-action="h3" title="Heading 3">H3</button>
                    <button type="button" class="sc-btn" data-action="blockquote" title="Blockquote">BQ</button>
                    <button type="button" class="sc-btn" data-action="hr" title="Horizontal Rule">HR</button>
                    <span class="sc-sep"></span>
                    <button type="button" class="sc-btn" data-action="ul" title="Bullet List">UL</button>
                    <button type="button" class="sc-btn" data-action="ol" title="Numbered List">OL</button>
                    <span class="sc-sep"></span>
                    <select class="sc-shortcode-select" title="Insert data smackcode">
                        <option value="">— INSERT SMACKCODE —</option>
                        <option value="[post_count]">Post Count</option>
                        <option value="[site_name]">Site Name</option>
                        <option value="[site_url]">Site URL</option>
                        <option value="[current_year]">Current Year</option>
                        <option value='[years_since year="" month="" day=""]'>Years Since&hellip;</option>
                        <option value="[newest_post]">Newest Post Date</option>
                        <option value="[oldest_post]">Oldest Post Date</option>
                        <option value="[archive_link]">Archive Link</option>
                        <option value="[gallery_link]">Gallery Link</option>
                        <option value="[random_image]">Random Image</option>
                        <option value="[latest_image]">Latest Image</option>
                        <option value="[embed:]">Embed&hellip;</option>
                        <option value='[pc_prompt which="next" field="prompt"]'>Challenge: Next Prompt&hellip;</option>
                    </select>
                </div>
                <div class="sc-row">
                    <button type="button" class="sc-btn" data-action="img" title="Insert Image Smackcode">IMG</button>
                    <button type="button" class="sc-btn" data-action="col2" title="2-Column Layout">COL 2</button>
                    <button type="button" class="sc-btn" data-action="col3" title="3-Column Layout">COL 3</button>
                    <button type="button" class="sc-btn" data-action="dropcap" title="Dropcap">DROP</button>
                    <button type="button" class="sc-btn" data-action="pullquote" title="Pullquote">PULL</button>
                    <button type="button" class="sc-btn" data-action="spacer" title="Vertical Spacer (1-100px)">SPACER</button>
                    <button type="button" class="sc-btn sc-btn-preview" data-action="preview" title="Preview in New Tab">PREVIEW</button>
                    <span class="sc-sep"></span>
                    <button type="button" class="sc-btn" data-action="import-html" title="Load a .html file straight into the editor (nothing is uploaded)">IMPORT HTML</button>
                </div>
            </div>
            <input type="file" id="page-html-import-file" accept=".html,.htm,text/html" style="display:none">
            <?php
            // Plain [img:ID] looks in the Library first. Exclude those IDs from
            // regrouping, which deliberately reads the Gallery for its mosaics.
            $page_gallery_ids = [];
            $page_plain_gallery_ids = [];
            if ($edit_page && preg_match_all('/\[img:\s*g?([1-9]\d{0,9})\s*\]/i', (string)$edit_page['content'], $figure_ids)) {
                $ids = array_unique(array_map('intval', $figure_ids[1]));
                foreach (array_chunk($ids, 250) as $chunk) {
                    $placeholders = implode(',', array_fill(0, count($chunk), '?'));
                    $gallery_lookup = $pdo->prepare("SELECT i.id, a.id AS library_id FROM snap_images i LEFT JOIN snap_assets a ON a.id = i.id WHERE i.id IN ($placeholders)");
                    $gallery_lookup->execute($chunk);
                    foreach ($gallery_lookup->fetchAll(PDO::FETCH_ASSOC) as $image) {
                        $page_gallery_ids[] = (int)$image['id'];
                        if ($image['library_id'] === null) $page_plain_gallery_ids[] = (int)$image['id'];
                    }
                }
            }
            ?>
            <?php if (count($page_gallery_ids) >= 2): ?>
                <div class="sc-row" id="page-gallery-repair"
                     data-gallery-ids="<?php echo implode(',', $page_gallery_ids); ?>"
                     data-plain-gallery-ids="<?php echo implode(',', $page_plain_gallery_ids); ?>">
                    <label for="page-gallery-layout">Imported gallery layout</label>
                    <select id="page-gallery-layout">
                        <option value="masonry">Masonry</option>
                        <option value="one-column">One column</option>
                    </select>
                    <button type="button" class="sc-btn" id="page-gallery-group">GROUP IMPORTED PHOTOS</button>
                    <span id="page-gallery-feedback" role="status"></span>
                </div>
            <?php endif; ?>
            <textarea id="page-content" name="content" rows="20"><?php echo htmlspecialchars($edit_page['content'] ?? ''); ?></textarea>
            <section id="long-image-blocks" data-target="page-content" data-base="<?php echo htmlspecialchars(BASE_URL, ENT_QUOTES); ?>" style="margin-top:18px;display:none;">
                <div style="display:flex;align-items:baseline;justify-content:space-between;gap:12px;margin-bottom:10px;">
                    <strong style="font-size:12px;letter-spacing:.06em;text-transform:uppercase;">Image blocks</strong>
                    <span class="dim" style="font-size:11px;">Drag a block edge or use its width slider. Text stays in the smackcode editor.</span>
                </div>
                <div id="long-image-block-list" style="display:grid;gap:12px;"></div>
            </section>

            <div class="form-action-row">
                <button type="submit" name="save_page" class="master-update-btn">COMMIT TO DATABASE</button>
                <?php if($edit_page): ?>
                    <a href="smack-pages.php" class="btn-reset btn-abort">ABORT</a>
                <?php endif; ?>
            </div>
        </div>
    </form>

    <div class="box">
        <h3>STORED PAGES</h3>
        <?php foreach ($pages as $p): $p_live = (int)($p['is_active'] ?? 0) === 1; ?>
            <div class="recent-item">
                <div class="item-text">
                    <div class="signal-sender">
                        <?php echo htmlspecialchars($p['title']); ?>
                        <span class="dim text-sm ml-10">/<?php echo htmlspecialchars($p['slug']); ?></span>
                        <?php if (!$p_live): ?>
                            <span class="dim text-sm ml-10">HIDDEN — NOT ON THE SITE</span>
                        <?php endif; ?>
                    </div>
                </div>
                <div class="item-actions">
                    <a href="<?php echo BASE_URL . 'page.php?slug=' . urlencode($p['slug']); ?>" class="action-view" target="_blank" rel="noopener">VIEW</a>
                    <a href="?edit=<?php echo $p['id']; ?>" class="action-edit">EDIT</a>
                    <a href="?toggle=<?php echo $p['id']; ?>&t=<?php echo urlencode(csrf_token()); ?>" class="action-edit"><?php echo $p_live ? 'HIDE' : 'SHOW'; ?></a>
                    <a href="?delete=<?php echo $p['id']; ?>&t=<?php echo urlencode(csrf_token()); ?>" class="action-delete" onclick="return confirm('Purge this transmission?')">DELETE</a>
                </div>
            </div>
        <?php endforeach; ?>
    </div>
</div>

<!-- Asset picker modal (hero field + IMG shortcode button) -->
<div id="ss-asset-picker-overlay" class="asset-picker-overlay d-none">
    <div class="asset-picker-modal">
        <div class="asset-picker-header">
            <span>SELECT IMAGE</span>
            <button type="button" id="asset-picker-close">&times;</button>
        </div>
        <div class="asset-picker-grid" id="asset-picker-grid"
             data-assets="<?php echo htmlspecialchars(json_encode(array_values($all_assets)), ENT_QUOTES, 'UTF-8'); ?>"
             data-base-url="<?php echo htmlspecialchars(BASE_URL, ENT_QUOTES, 'UTF-8'); ?>"></div>
        <div id="asset-picker-sc-opts" class="asset-picker-sc-opts d-none">
            <select id="asset-sc-size">
                <option value="full">Full</option>
                <option value="wall">Wall</option>
                <option value="small">Small</option>
            </select>
            <select id="asset-sc-align">
                <option value="center">Center</option>
                <option value="left">Left</option>
                <option value="right">Right</option>
            </select>
            <button type="button" id="asset-sc-insert" class="btn-secondary">INSERT SMACKCODE</button>
        </div>
    </div>
</div>

<script src="assets/js/smack-asset-picker.js?v=<?php echo SNAPSMACK_VERSION_SHORT; ?>"></script>
<script src="assets/js/shortcode-toolbar.js"></script>
<script src="assets/js/smack-longform-image-blocks.js?v=<?php echo SNAPSMACK_VERSION_SHORT; ?>"></script>
<script src="assets/js/ss-engine-page-import.js"></script>
<?php include 'core/admin-footer.php'; ?>
<?php // ===== SNAPSMACK EOF =====
