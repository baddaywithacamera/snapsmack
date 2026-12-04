<?php
/**
 * SNAPSMACK - THE OTHER SIDE (1015D, ticket D)
 *
 * Where an owner writes the alternate words a crossover skin shows once a
 * visitor crosses over: the site's title, tagline and description, menu
 * labels, category / album / collection names, page titles and post titles.
 * Post bodies are edited in the long-form post editor, where the writing is,
 * so they are stored in the same format as the post itself. Page bodies wait
 * for the same box in the page editor (its text converter lives there).
 *
 * Shown ONLY when the active skin declares "crossover" (Sean, room 12199):
 * on any other skin this screen says so and offers no fields, and the
 * sidebar has no link to it. Stored alternates stay if the owner switches
 * skins; they are simply not used.
 *
 * A blank field means no alternate: the original shows when crossed over.
 */

/**
 * SNAPSMACK_EOF_HEADER
 *     <?php // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 * Missing or different = truncated/corrupted. Restore before saving.
 */

require_once 'core/auth-smack.php';
require_once 'core/alternates.php';
smack_require_admin();

$xo_settings = $pdo->query('SELECT setting_key, setting_val FROM snap_settings')->fetchAll(PDO::FETCH_KEY_PAIR);
$xo_enabled  = snapsmack_crossover_enabled(snapsmack_crossover_active_manifest($xo_settings, __DIR__));
$xo_saved    = null;

if ($xo_enabled && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $xo_input = is_array($_POST['alt'] ?? null) ? $_POST['alt'] : [];
    $xo_saved = snapsmack_alternates_save_form($pdo, $xo_input);
}

$xo_alt = $xo_enabled ? snapsmack_alternates_all($pdo) : [];
$xo_val = static fn(string $ref): string => (string)($xo_alt[$ref]['text'] ?? '');
$xo_rows = static function (PDO $pdo, string $sql): array {
    try { return $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC); } catch (Throwable $e) { return []; }
};

$xo_menu = [];
if ($xo_enabled) {
    $walk = static function ($items, int $depth) use (&$walk, &$xo_menu): void {
        if (!is_array($items)) return;
        foreach ($items as $item) {
            if (!is_array($item) || !is_scalar($item['id'] ?? null)) continue;
            $ref = snapsmack_alternate_ref('menu', strtolower((string)$item['id']), 'label');
            if ($ref !== '') $xo_menu[] = ['ref' => $ref, 'label' => (string)($item['label'] ?? ''), 'depth' => $depth];
            $walk($item['children'] ?? [], $depth + 1);
        }
    };
    $walk(json_decode((string)($xo_settings['nav_menu_json'] ?? ''), true), 0);
}
$xo_lists = $xo_enabled ? [
    'CATEGORIES'  => ['category',   $xo_rows($pdo, 'SELECT id, cat_name AS label FROM snap_categories ORDER BY cat_name')],
    'ALBUMS'      => ['album',      $xo_rows($pdo, 'SELECT id, album_name AS label FROM snap_albums ORDER BY album_name')],
    'COLLECTIONS' => ['collection', $xo_rows($pdo, 'SELECT id, title AS label FROM snap_collections ORDER BY title')],
] : [];
$xo_pages = $xo_enabled ? $xo_rows($pdo, 'SELECT id, title FROM snap_pages ORDER BY title') : [];
// Every post, newest first, on one page: SNAPSMACK never paginates.
$xo_posts = $xo_enabled ? $xo_rows($pdo, "SELECT id, title FROM snap_posts WHERE post_type = 'longform' ORDER BY id DESC") : [];

$page_title = "The Other Side";
include 'core/admin-header.php';
include 'core/sidebar.php';
?>

<div class="main">
    <div class="header-row">
        <h2>THE OTHER SIDE</h2>
    </div>

    <?php if (!$xo_enabled): ?>
        <div class="box">
            <p class="dim">Your active skin does not use THE OTHER SIDE, so there is nothing to set here. Any alternates you wrote before are kept.</p>
        </div>
    <?php else: ?>
        <?php if ($xo_saved !== null): ?>
            <div class="alert alert-success">Saved. <?php echo (int)$xo_saved; ?> field(s) changed.</div>
        <?php endif; ?>
        <p class="dim">The words a visitor sees after crossing over. Leave a field blank to keep the original. Addresses never change.</p>

        <form method="POST" id="other-side-form">
            <?php csrf_field(); ?>

            <div class="box">
                <h3>THIS SITE</h3>
                <?php foreach (['s0.t' => ['BLOG TITLE', 'site_name'], 's0.g' => ['TAGLINE', 'site_tagline'], 's0.d' => ['ABOUT / SITE DESCRIPTION', 'site_description']] as $ref => [$label, $key]): ?>
                    <label for="alt-<?php echo htmlspecialchars($ref); ?>"><?php echo htmlspecialchars($label); ?></label>
                    <p class="dim"><?php echo htmlspecialchars((string)($xo_settings[$key] ?? '')); ?></p>
                    <textarea name="alt[<?php echo htmlspecialchars($ref); ?>]" id="alt-<?php echo htmlspecialchars($ref); ?>" rows="2"><?php echo htmlspecialchars($xo_val($ref)); ?></textarea>
                <?php endforeach; ?>
            </div>

            <?php if ($xo_menu): ?>
            <div class="box">
                <h3>MENU LABELS</h3>
                <?php foreach ($xo_menu as $m): ?>
                    <label for="alt-<?php echo htmlspecialchars($m['ref']); ?>"><?php echo str_repeat('&ndash; ', $m['depth']) . htmlspecialchars($m['label']); ?></label>
                    <input type="text" name="alt[<?php echo htmlspecialchars($m['ref']); ?>]" id="alt-<?php echo htmlspecialchars($m['ref']); ?>" value="<?php echo htmlspecialchars($xo_val($m['ref'])); ?>">
                <?php endforeach; ?>
            </div>
            <?php endif; ?>

            <?php foreach ($xo_lists as $heading => [$type, $rows]): if (!$rows) continue; ?>
            <div class="box">
                <h3><?php echo htmlspecialchars($heading); ?></h3>
                <?php foreach ($rows as $r): $ref = snapsmack_alternate_ref($type, (string)(int)$r['id'], 'name'); if ($ref === '') continue; ?>
                    <label for="alt-<?php echo htmlspecialchars($ref); ?>"><?php echo htmlspecialchars((string)$r['label']); ?></label>
                    <input type="text" name="alt[<?php echo htmlspecialchars($ref); ?>]" id="alt-<?php echo htmlspecialchars($ref); ?>" value="<?php echo htmlspecialchars($xo_val($ref)); ?>">
                <?php endforeach; ?>
            </div>
            <?php endforeach; ?>

            <?php if ($xo_pages): ?>
            <div class="box">
                <h3>PAGE TITLES</h3>
                <p class="dim">Page text: a box for it in the page editor is still to come.</p>
                <?php foreach ($xo_pages as $pg): $tref = snapsmack_alternate_ref('page', (string)(int)$pg['id'], 'title'); ?>
                    <label for="alt-<?php echo htmlspecialchars($tref); ?>"><?php echo htmlspecialchars((string)$pg['title']); ?></label>
                    <input type="text" name="alt[<?php echo htmlspecialchars($tref); ?>]" id="alt-<?php echo htmlspecialchars($tref); ?>" value="<?php echo htmlspecialchars($xo_val($tref)); ?>" placeholder="Other title">
                <?php endforeach; ?>
            </div>
            <?php endif; ?>

            <?php if ($xo_posts): ?>
            <div class="box">
                <h3>POST TITLES</h3>
                <p class="dim">Post bodies: open the post in the editor; THE OTHER SIDE box is under the text.</p>
                <?php foreach ($xo_posts as $po): $ref = snapsmack_alternate_ref('post', (string)(int)$po['id'], 'title'); ?>
                    <label for="alt-<?php echo htmlspecialchars($ref); ?>"><?php echo htmlspecialchars((string)$po['title']); ?> <a href="smack-post-long.php?edit=<?php echo (int)$po['id']; ?>">edit post</a></label>
                    <input type="text" name="alt[<?php echo htmlspecialchars($ref); ?>]" id="alt-<?php echo htmlspecialchars($ref); ?>" value="<?php echo htmlspecialchars($xo_val($ref)); ?>">
                <?php endforeach; ?>
            </div>
            <?php endif; ?>

            <button type="submit" class="master-update-btn">SAVE THE OTHER SIDE</button>
        </form>
    <?php endif; ?>
</div>

<?php include 'core/admin-footer.php'; ?>
<?php // ===== SNAPSMACK EOF =====
