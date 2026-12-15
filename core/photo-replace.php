<?php
/**
 * SNAPSMACK - put a larger copy of a photograph behind an existing one (SS-1974)
 *
 * For months photographs were stored smaller than their owners asked. This
 * swaps the full-size original in behind the same record, so every post, album,
 * comment, like, title and address stays exactly as it is.
 *
 * Borrowed from the Gallery's REPLACE PHOTO: the new file goes through the real
 * upload pipeline, then its file columns are moved onto the existing record.
 * What differs, because this runs on hundreds of photographs at a time:
 *   - it refuses anything that is not the same shape and larger than what is
 *     stored, so it can repair a photograph but never change or shrink one;
 *   - the old files stay where they are and the old values are written down, so
 *     a wrong match can be undone;
 *   - the upload is never public, even for a moment;
 *   - camera details, palette and orientation stay as the owner left them.
 *
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 * Missing or different = truncated/corrupted. Restore before saving.
 */

/** The columns that say WHICH FILE a photograph is. Nothing else is touched. */
const SNAPSMACK_PHOTO_FILE_COLUMNS = [
    'img_file', 'img_width', 'img_height',
    'img_thumb_square', 'img_thumb_aspect', 'img_thumb_medium', 'img_checksum',
];

function snapsmack_photo_replacements_ready(PDO $pdo): void
{
    $pdo->exec("ALTER TABLE snap_images ADD COLUMN IF NOT EXISTS img_thumb_medium VARCHAR(255) NULL");
    $pdo->exec("CREATE TABLE IF NOT EXISTS `snap_photo_replacements` (
        `id`         int unsigned NOT NULL AUTO_INCREMENT,
        `image_id`   int unsigned NOT NULL,
        `old_values` text NOT NULL,
        `created_at` datetime NOT NULL DEFAULT current_timestamp(),
        `undone_at`  datetime DEFAULT NULL,
        PRIMARY KEY (`id`),
        KEY `idx_image` (`image_id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
}

/** @return array{ok:bool,error?:string,code?:int,id?:int,width?:int,height?:int,was_width?:int,was_height?:int,file?:string} */
function snapsmack_replace_with_larger(PDO $pdo, array $settings, int $id, array $file): array
{
    require_once __DIR__ . '/image-ingest.php';
    require_once __DIR__ . '/image-admit.php';
    snapsmack_photo_replacements_ready($pdo);
    $columns = implode(', ', SNAPSMACK_PHOTO_FILE_COLUMNS);
    $read = $pdo->prepare("SELECT id, img_title, {$columns} FROM snap_images WHERE id = ?");

    $read->execute([$id]);
    $old = $read->fetch(PDO::FETCH_ASSOC);
    if (!$old) return ['ok' => false, 'code' => 404, 'error' => 'That photograph no longer exists.'];
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        return ['ok' => false, 'code' => 400, 'error' => 'No photograph was received.'];
    }

    // The stored file is measured, not trusted from the record.
    $stored = @getimagesize(dirname(__DIR__) . '/' . ltrim((string)$old['img_file'], '/'));
    $was_w = (int)($stored[0] ?? $old['img_width']);
    $was_h = (int)($stored[1] ?? $old['img_height']);
    if ($was_w < 1 || $was_h < 1) {
        return ['ok' => false, 'code' => 409, 'error' => 'The stored photograph cannot be measured, so it was left alone.'];
    }

    // Shape and size are settled before anything is stored. 1.5% covers the
    // rounding of a downscale, not a different crop.
    $same_shape = static fn(int $w, int $h): bool =>
        $w > 0 && $h > 0 && abs(($w / $h) / ($was_w / $was_h) - 1) <= 0.015;
    $larger = static fn(int $w): bool => $w > $was_w;
    $sent = snapsmack_replacement_upright_size((string)$file['tmp_name']);
    if (!$same_shape($sent[0], $sent[1])) {
        return ['ok' => false, 'code' => 422, 'error' => "Not the same shape: stored {$was_w}x{$was_h}, sent {$sent[0]}x{$sent[1]}."];
    }
    if (!$larger($sent[0])) {
        return ['ok' => false, 'code' => 422, 'error' => "Not larger: stored {$was_w}x{$was_h}, sent {$sent[0]}x{$sent[1]}."];
    }

    $made = snap_ingest_image($pdo, $settings, $file, [
        'title' => (string)$old['img_title'], 'status' => 'draft', 'caption_from_filename' => false,
    ]);
    if (empty($made['ok'])) {
        return ['ok' => false, 'code' => !empty($made['refused']) ? 422 : 500, 'error' => (string)($made['error'] ?? 'The photograph could not be processed.')];
    }
    $temp_id = (int)$made['id'];
    $read->execute([$temp_id]);
    $new = $read->fetch(PDO::FETCH_ASSOC) ?: [];

    $fits = $same_shape((int)($new['img_width'] ?? 0), (int)($new['img_height'] ?? 0)) && $larger((int)($new['img_width'] ?? 0));
    $error = $fits ? '' : "After this site's own size limit the photograph would be {$new['img_width']}x{$new['img_height']}, no larger than the {$was_w}x{$was_h} already stored.";
    if ($fits) {
        $pdo->beginTransaction();
        try {
            $pdo->prepare('INSERT INTO snap_photo_replacements (image_id, old_values) VALUES (?, ?)')
                ->execute([$id, json_encode(array_intersect_key($old, array_flip(SNAPSMACK_PHOTO_FILE_COLUMNS)))]);
            snapsmack_write_photo_file_columns($pdo, $id, $new);
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            $fits = false;
            $error = 'The photograph could not be recorded, so nothing was changed.';
        }
    }

    // The temporary record goes either way. Its files go only if they were not used.
    foreach (['snap_image_tags', 'snap_image_cat_map', 'snap_image_album_map'] as $map) {
        $pdo->prepare("DELETE FROM {$map} WHERE image_id = ?")->execute([$temp_id]);
    }
    $pdo->prepare('DELETE FROM snap_images WHERE id = ?')->execute([$temp_id]);
    if (!$fits) {
        foreach (['img_file', 'img_thumb_square', 'img_thumb_aspect', 'img_thumb_medium'] as $column) {
            $path = dirname(__DIR__) . '/' . ltrim((string)($new[$column] ?? ''), '/');
            if (!empty($new[$column]) && is_file($path)) @unlink($path);
        }
        return ['ok' => false, 'code' => 422, 'error' => $error];
    }

    require_once __DIR__ . '/page-cache.php';
    page_cache_purge_all();
    return ['ok' => true, 'id' => $id, 'file' => (string)$new['img_file'],
        'width' => (int)$new['img_width'], 'height' => (int)$new['img_height'],
        'was_width' => $was_w, 'was_height' => $was_h];
}

/** Put back the photograph that was there before the latest replacement. */
function snapsmack_undo_photo_replacement(PDO $pdo, int $id): array
{
    snapsmack_photo_replacements_ready($pdo);
    $find = $pdo->prepare('SELECT id, old_values FROM snap_photo_replacements WHERE image_id = ? AND undone_at IS NULL ORDER BY id DESC LIMIT 1');
    $find->execute([$id]);
    $row = $find->fetch(PDO::FETCH_ASSOC);
    $old = $row ? json_decode((string)$row['old_values'], true) : null;
    if (!is_array($old)) return ['ok' => false, 'code' => 404, 'error' => 'That photograph has no replacement to undo.'];
    if (!is_file(dirname(__DIR__) . '/' . ltrim((string)$old['img_file'], '/'))) {
        return ['ok' => false, 'code' => 409, 'error' => 'The earlier file is no longer on the site, so nothing was changed.'];
    }
    $pdo->beginTransaction();
    try {
        snapsmack_write_photo_file_columns($pdo, $id, $old);
        $pdo->prepare('UPDATE snap_photo_replacements SET undone_at = NOW() WHERE id = ?')->execute([(int)$row['id']]);
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        return ['ok' => false, 'code' => 500, 'error' => 'The earlier photograph could not be put back, so nothing was changed.'];
    }
    require_once __DIR__ . '/page-cache.php';
    page_cache_purge_all();
    return ['ok' => true, 'id' => $id, 'file' => (string)$old['img_file'],
        'width' => (int)$old['img_width'], 'height' => (int)$old['img_height']];
}

function snapsmack_write_photo_file_columns(PDO $pdo, int $id, array $values): void
{
    $set = implode(', ', array_map(static fn(string $c): string => "{$c} = ?", SNAPSMACK_PHOTO_FILE_COLUMNS));
    $args = array_map(static fn(string $c) => $values[$c] ?? null, SNAPSMACK_PHOTO_FILE_COLUMNS);
    $args[] = $id;
    $pdo->prepare("UPDATE snap_images SET {$set} WHERE id = ?")->execute($args);
}

/** Width and height as a person sees the photograph, after its rotation tag. */
function snapsmack_replacement_upright_size(string $path): array
{
    $size = @getimagesize($path);
    if (!$size) return [0, 0];
    $turn = 1;
    if (($size['mime'] ?? '') === 'image/jpeg' && function_exists('exif_read_data')) {
        $exif = @exif_read_data($path, 'IFD0');
        $turn = (int)($exif['Orientation'] ?? 1);
    }
    return in_array($turn, [5, 6, 7, 8], true) ? [(int)$size[1], (int)$size[0]] : [(int)$size[0], (int)$size[1]];
}
// ===== SNAPSMACK EOF =====
