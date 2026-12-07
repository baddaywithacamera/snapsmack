<?php
/**
 * SNAPSMACK - THE OTHER SIDE (1015D, ticket D)
 *
 * Owner configuration for site text, taxonomy names and menu labels on a
 * manifest-enabled crossover skin. Post and page text stay in their editors.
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
    $xo_input = array_filter($xo_input, static function ($ref): bool {
        $target = snapsmack_alternate_ref_parse((string)$ref);
        return $target !== null && in_array($target[0], ['site', 'category', 'album', 'collection', 'menu'], true);
    }, ARRAY_FILTER_USE_KEY);
    $xo_saved = snapsmack_alternates_save_form($pdo, $xo_input);
    $xo_settings['crossover_disabled'] = isset($_POST['crossover_enabled']) ? '0' : '1';
    $save_setting = $pdo->prepare("INSERT INTO snap_settings (setting_key, setting_val) VALUES (?, ?)
                                  ON DUPLICATE KEY UPDATE setting_val = VALUES(setting_val)");
    $save_setting->execute(['crossover_disabled', $xo_settings['crossover_disabled']]);
    $rewrite_prompt = $_POST['crossover_rewrite_prompt'] ?? null;
    if (is_string($rewrite_prompt)) {
        $xo_settings['crossover_rewrite_prompt'] = mb_substr(trim($rewrite_prompt), 0, 2000);
        $save_setting->execute(['crossover_rewrite_prompt', $xo_settings['crossover_rewrite_prompt']]);
    }
    require_once __DIR__ . '/core/page-cache.php';
    page_cache_purge_all();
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
$page_title = "Other Side Config";
include 'core/admin-header.php';
include 'core/sidebar.php';
?>

<div class="main">
    <div class="header-row">
        <h2>OTHER SIDE CONFIG</h2>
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
                <h3>SITE</h3>
                <label>
                    <input type="checkbox" name="crossover_enabled" value="1"<?php echo ($xo_settings['crossover_disabled'] ?? '0') !== '1' ? ' checked' : ''; ?>>
                    Enable visitor crossover
                </label>
                <?php foreach (['s0.t' => ['BLOG TITLE', 'site_name'], 's0.g' => ['TAGLINE', 'site_tagline'], 's0.d' => ['ABOUT', 'site_description']] as $ref => [$label, $key]): ?>
                    <label for="alt-<?php echo htmlspecialchars($ref); ?>"><?php echo htmlspecialchars($label); ?></label>
                    <p class="dim"><?php echo htmlspecialchars((string)($xo_settings[$key] ?? '')); ?></p>
                    <?php if ($key === 'site_description'): ?>
                        <textarea name="alt[<?php echo htmlspecialchars($ref); ?>]" id="alt-<?php echo htmlspecialchars($ref); ?>" rows="3"><?php echo htmlspecialchars($xo_val($ref)); ?></textarea>
                    <?php else: ?>
                        <input type="text" name="alt[<?php echo htmlspecialchars($ref); ?>]" id="alt-<?php echo htmlspecialchars($ref); ?>" value="<?php echo htmlspecialchars($xo_val($ref)); ?>">
                    <?php endif; ?>
                <?php endforeach; ?>
                <label for="crossover-rewrite-prompt">AI REWRITE PROMPT</label>
                <textarea id="crossover-rewrite-prompt" name="crossover_rewrite_prompt" rows="3" maxlength="2000"><?php echo htmlspecialchars(snapsmack_crossover_rewrite_prompt($xo_settings)); ?></textarea>
            </div>

            <?php foreach ($xo_lists as $heading => [$type, $rows]): ?>
            <div class="box">
                <h3><?php echo htmlspecialchars($heading); ?></h3>
                <?php foreach ($rows as $r): $ref = snapsmack_alternate_ref($type, (string)(int)$r['id'], 'name'); if ($ref === '') continue; ?>
                    <label for="alt-<?php echo htmlspecialchars($ref); ?>"><?php echo htmlspecialchars((string)$r['label']); ?></label>
                    <input type="text" name="alt[<?php echo htmlspecialchars($ref); ?>]" id="alt-<?php echo htmlspecialchars($ref); ?>" value="<?php echo htmlspecialchars($xo_val($ref)); ?>">
                <?php endforeach; ?>
            </div>
            <?php endforeach; ?>

            <div class="box">
                <h3>MENU LABELS</h3>
                <?php foreach ($xo_menu as $m): ?>
                    <label for="alt-<?php echo htmlspecialchars($m['ref']); ?>"><?php echo str_repeat('&ndash; ', $m['depth']) . htmlspecialchars($m['label']); ?></label>
                    <input type="text" name="alt[<?php echo htmlspecialchars($m['ref']); ?>]" id="alt-<?php echo htmlspecialchars($m['ref']); ?>" value="<?php echo htmlspecialchars($xo_val($m['ref'])); ?>">
                <?php endforeach; ?>
            </div>

            <button type="submit" class="master-update-btn">SAVE OTHER SIDE CONFIG</button>
        </form>
    <?php endif; ?>
</div>

<?php include 'core/admin-footer.php'; ?>
<?php // ===== SNAPSMACK EOF =====
