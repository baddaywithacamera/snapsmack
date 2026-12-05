<?php
/**
 * SNAPSMACK - Media Library asset swap (SS-1807)
 *
 * Replaces an asset's file while keeping its id, so every [img:ID] embed keeps
 * working. The swap in smack-media.php deleted the OLD file first and only then
 * checked the new one (SECAUDIT 047 added the type check after the delete, in
 * 355bd425, and the delete had always come first). A refused file type, or a
 * failed move, therefore left the asset pointing at a file that no longer
 * existed: data loss (Codex 13174, PM 13183). No earlier version checked first,
 * so this is the order put right, not an old one restored:
 *
 *   1. the asset must exist;
 *   2. the new file must be an allowed image (the same check as before);
 *   3. the new file is moved into place under a new name;
 *   4. the asset row is pointed at it;
 *   5. only then is the old file removed.
 *
 * Any failure before step 5 leaves the old file and the row exactly as they
 * were (a moved-but-unrecorded new file is removed again).
 *
 * @param callable(string):?string     $safeExt maps an uploaded temp path to an allowed extension, or null
 * @param callable(string,string):bool $move    moves the upload (move_uploaded_file in production)
 * @return array{status:int, body:array<string,string>}
 */
function snapsmack_media_asset_swap(PDO $pdo, int $swapId, array $file, string $targetDir,
                                    callable $safeExt, callable $move): array
{
    $stmt = $pdo->prepare('SELECT asset_path FROM snap_assets WHERE id = ?');
    $stmt->execute([$swapId]);
    $oldPath = (string)($stmt->fetchColumn() ?: '');
    if ($oldPath === '') {
        return ['status' => 404, 'body' => ['status' => 'error', 'msg' => 'Asset not found']];
    }

    // SECAUDIT 047: the extension comes from the real MIME type, never the client
    // filename. Checked BEFORE anything is touched.
    $tmp = (string)($file['tmp_name'] ?? '');
    $ext = $safeExt($tmp);
    if ($ext === null) {
        return ['status' => 415, 'body' => ['status' => 'error',
            'msg' => 'Only JPEG, PNG, WebP or GIF images are allowed. The existing file has been kept.']];
    }

    $target = $targetDir . time() . '_' . uniqid() . '.' . $ext;
    if (!$move($tmp, $target)) {
        return ['status' => 500, 'body' => ['status' => 'error', 'msg' => 'Upload failed. The existing file has been kept.']];
    }

    try {
        $checksum = hash_file('sha256', $target);
        $pdo->prepare('UPDATE snap_assets SET asset_name = ?, asset_path = ?, asset_checksum = ? WHERE id = ?')
            ->execute([(string)($file['name'] ?? ''), $target, $checksum, $swapId]);
    } catch (Throwable $e) {
        @unlink($target);   // the row still points at the old file, which is untouched
        return ['status' => 500, 'body' => ['status' => 'error', 'msg' => 'Could not save the swap. The existing file has been kept.']];
    }

    if ($oldPath !== $target && is_file($oldPath)) {
        @unlink($oldPath);
    }
    return ['status' => 200, 'body' => ['status' => 'success']];
}
// ===== SNAPSMACK EOF =====
