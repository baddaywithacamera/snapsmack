<?php
/**
 * SNAPSMACK - GYSS metadata edit audit (SS-1070)
 *
 * A scoped GYSS key can rewrite a photograph's title, caption, alt text,
 * display options, colour mode, orientation, order, content warning, tags,
 * categories, albums and collections, in bulk (batch-update, up to 500 per
 * request) or one at a time (enrich-one). Deletes were already recorded in
 * snap_gyss_delete_audit; edits left no trace of which key or user made them
 * and no copy of what was there before (Gemini 13158, PM 13160).
 *
 * This records one row per photograph actually changed: the key, the key's
 * user, a batch id shared by everything one request changed, and the
 * before/after snapshot as JSON -- enough to attribute an edit and to put a
 * photograph back by hand. It matches snap_gyss_delete_audit's pattern: the
 * table is created on first use (and in the canonical schema), keyed by
 * image and by time. Nothing reads it to change behaviour.
 */

/** Create the table. Call OUTSIDE a transaction: DDL commits one on MySQL. */
function gy_metadata_audit_ensure(PDO $pdo): void
{
    if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
        $pdo->exec('CREATE TABLE IF NOT EXISTS snap_gyss_metadata_audit (id INTEGER PRIMARY KEY AUTOINCREMENT,'
            . ' batch_id TEXT NOT NULL, key_id INTEGER NOT NULL, user_id INTEGER NOT NULL, image_id INTEGER NOT NULL,'
            . ' before_json TEXT NOT NULL, after_json TEXT NOT NULL, changed_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)');
        return;
    }
    $pdo->exec("CREATE TABLE IF NOT EXISTS snap_gyss_metadata_audit (id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,"
        . "batch_id CHAR(32) NOT NULL,key_id INT UNSIGNED NOT NULL,user_id INT UNSIGNED NOT NULL,image_id INT UNSIGNED NOT NULL,"
        . "before_json MEDIUMTEXT NOT NULL,after_json MEDIUMTEXT NOT NULL,changed_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,"
        . "KEY idx_gyss_meta_image (image_id),KEY idx_gyss_meta_when (changed_at),KEY idx_gyss_meta_batch (batch_id)"
        . ") ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
}

/** One id for everything a single request changes. */
function gy_metadata_audit_batch_id(): string
{
    return bin2hex(random_bytes(16));
}

/**
 * Everything a GYSS edit can change on one photograph, or null if it is gone.
 * Tags, categories, albums and collections are sorted so that an unchanged
 * membership compares equal.
 *
 * @return array<string,mixed>|null
 */
function gy_metadata_snapshot(PDO $pdo, int $imageId): ?array
{
    try {
        $q = $pdo->prepare('SELECT img_title, img_description, img_alt, img_display_options, img_color_mode,'
            . ' img_orientation, sort_order, content_warning, is_sensitive FROM snap_images WHERE id = ? LIMIT 1');
        $q->execute([$imageId]);
    } catch (Throwable $e) {
        // An older install without the warning/colour columns still gets a trail.
        $q = $pdo->prepare('SELECT img_title, img_description, img_alt, img_display_options, sort_order'
            . ' FROM snap_images WHERE id = ? LIMIT 1');
        $q->execute([$imageId]);
    }
    $row = $q->fetch(PDO::FETCH_ASSOC);
    if (!is_array($row)) return null;
    $list = static function (string $sql) use ($pdo, $imageId): array {
        try {
            $s = $pdo->prepare($sql);
            $s->execute([$imageId]);
            $v = array_map('strval', $s->fetchAll(PDO::FETCH_COLUMN));
            sort($v, SORT_STRING);
            return $v;
        } catch (Throwable $e) {
            return [];   // an optional relationship table may not exist on an older install
        }
    };
    foreach ($row as $k => $v) $row[$k] = $v === null ? null : (string)$v;
    $row['tags'] = $list('SELECT t.tag FROM snap_tags t JOIN snap_image_tags it ON it.tag_id = t.id WHERE it.image_id = ?');
    $row['category_ids'] = $list('SELECT cat_id FROM snap_image_cat_map WHERE image_id = ?');
    $row['album_ids'] = $list('SELECT album_id FROM snap_image_album_map WHERE image_id = ?');
    $row['collection_ids'] = $list("SELECT collection_id FROM snap_collection_items WHERE item_type = 'image' AND item_id = ?");
    return $row;
}

/**
 * Record one photograph's edit if anything changed. Returns true when a row
 * was written. A photograph that did not exist before, or no longer exists,
 * is not an edit and is not recorded here.
 */
function gy_metadata_audit_record(PDO $pdo, string $batchId, int $keyId, int $userId, int $imageId,
                                  ?array $before, ?array $after): bool
{
    if ($before === null || $after === null || $before === $after) return false;
    $flags = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE;
    $pdo->prepare('INSERT INTO snap_gyss_metadata_audit (batch_id, key_id, user_id, image_id, before_json, after_json)'
        . ' VALUES (?, ?, ?, ?, ?, ?)')
        ->execute([$batchId, $keyId, max(0, $userId), $imageId, json_encode($before, $flags), json_encode($after, $flags)]);
    return true;
}
// ===== SNAPSMACK EOF =====
