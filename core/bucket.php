<?php
/**
 * SNAPSMACK - Buckets
 *
 * A bucket is a post's working set of Gallery photos: "these are the photos I
 * am writing this essay from". Private and editorial. Nothing here publishes on
 * its own — that is what separates a bucket from a Collection.
 *
 * It exists so the MOSAIC picker has something to narrow by. Both the longform
 * editor (where you fill the bucket) and the mosaic builder (where you spend it)
 * come through here, so there is exactly one definition of what is in a bucket.
 *
 * Bucket members are snap_images ids — the Gallery — because that is the pile
 * smack-mosaics.php's picker reads. Do not point this at snap_assets (the
 * reusable Library); the two are different tables and the mosaic engine resolves
 * saved ids against snap_images.
 */

/**
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 * Missing or different = truncated/corrupted. Restore before saving.
 */

require_once __DIR__ . '/shortcode-vocabulary.php';

/**
 * Create snap_bucket_items if this install has not had its schema sync pass yet.
 *
 * core/schema-sync.php against the canonical schema remains authoritative; this
 * only stops the first site to load the screen from fataling on a missing table,
 * the same defensive pattern smack-mosaics.php uses for its own columns.
 */
function snap_bucket_ensure(PDO $pdo): bool {
    try {
        $pdo->query("SELECT 1 FROM snap_bucket_items LIMIT 0");
        return true;
    } catch (PDOException $e) {
        try {
            $pdo->exec(
                "CREATE TABLE IF NOT EXISTS snap_bucket_items (
                    id       INT       NOT NULL AUTO_INCREMENT,
                    post_id  INT       NOT NULL,
                    image_id INT       NOT NULL,
                    position INT       NOT NULL DEFAULT 0,
                    added_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    PRIMARY KEY (id),
                    UNIQUE KEY uq_bucket_post_image (post_id, image_id),
                    KEY idx_bucket_post_position (post_id, position)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
            );
            return true;
        } catch (PDOException $e2) {
            return false;
        }
    }
}

/**
 * The post's bucket, as Gallery image ids in the order they were arranged.
 */
function snap_bucket_ids(PDO $pdo, int $post_id): array {
    if ($post_id <= 0) return [];
    try {
        $stmt = $pdo->prepare(
            "SELECT image_id FROM snap_bucket_items WHERE post_id = ? ORDER BY position ASC, id ASC"
        );
        $stmt->execute([$post_id]);
        return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    } catch (PDOException $e) {
        return [];
    }
}

/**
 * Replace the post's bucket with exactly $image_ids, in the given order.
 *
 * Wholesale replace rather than diff: the editor always posts the complete list,
 * and a half-applied bucket after a failed diff is worse than a slower write.
 * Returns the number of photos stored.
 */
function snap_bucket_save(PDO $pdo, int $post_id, array $image_ids): int {
    if ($post_id <= 0) return 0;
    $own_transaction = !$pdo->inTransaction();
    // A schema repair can implicitly commit an importer's transaction.
    if ($own_transaction) snap_bucket_ensure($pdo);

    // Ints only, no duplicates, order preserved — the UNIQUE KEY would reject a
    // repeat anyway and take the whole transaction down with it.
    $clean = [];
    foreach ($image_ids as $id) {
        $id = (int)$id;
        if ($id > 0 && !in_array($id, $clean, true)) $clean[] = $id;
    }

    if ($own_transaction) $pdo->beginTransaction();
    try {
        $pdo->prepare("DELETE FROM snap_bucket_items WHERE post_id = ?")->execute([$post_id]);
        if ($clean) {
            $ins = $pdo->prepare(
                "INSERT INTO snap_bucket_items (post_id, image_id, position) VALUES (?, ?, ?)"
            );
            foreach ($clean as $pos => $id) {
                $ins->execute([$post_id, $id, $pos]);
            }
        }
        if ($own_transaction) $pdo->commit();
    } catch (PDOException $e) {
        if ($own_transaction) $pdo->rollBack();
        throw $e;
    }
    return count($clean);
}

/**
 * Which Gallery photos are already spoken for by a mosaic.
 *
 * Returns image_id => "Mosaic title (#12)" so the picker can say WHY a photo is
 * greyed out. A photo used by more than one mosaic reports the first; the point
 * is "this is already placed somewhere", not a full audit.
 *
 * Read from snap_mosaics.asset_ids, which despite the column name holds Gallery
 * image ids (see smack-mosaics.php list_assets).
 */
function snap_bucket_mosaic_usage(PDO $pdo): array {
    $used = [];
    try {
        $rows = $pdo->query("SELECT id, title, asset_ids FROM snap_mosaics")->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        return $used;
    }
    foreach ($rows as $m) {
        $ids = json_decode((string)$m['asset_ids'], true);
        if (!is_array($ids)) continue;
        $label = trim((string)$m['title']) ?: 'Untitled';
        foreach ($ids as $id) {
            $id = (int)$id;
            if ($id > 0 && !isset($used[$id])) {
                $used[$id] = $label . ' (#' . (int)$m['id'] . ')';
            }
        }
    }
    return $used;
}

/**
 * Longform posts that could own a bucket, newest first — for the mosaic
 * builder's scope dropdown when it was opened cold rather than from a post.
 */
function snap_bucket_posts(PDO $pdo, int $limit = 100): array {
    try {
        $stmt = $pdo->prepare(
            "SELECT p.id, p.title, p.status, COUNT(b.id) AS bucket_count
               FROM snap_posts p
               JOIN snap_bucket_items b ON b.post_id = p.id
              WHERE p.post_type = 'longform'
           GROUP BY p.id, p.title, p.status
           ORDER BY p.updated_at DESC
              LIMIT " . (int)$limit
        );
        $stmt->execute();
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        return [];
    }
}

/**
 * Extract [img:ID] / [img:gID] and inline [mosaic:1,2,3] gallery image ids
 * from a post or page body.
 *
 * @return int[]
 */
function snap_extract_body_image_ids(string $content): array {
    $ids = [];
    if ($content === '') return $ids;
    $content = snap_normalize_greycodes($content);
    if (preg_match_all('/\[img:\s*g?\s*(\d+)/i', $content, $m)) {
        foreach ($m[1] as $raw) {
            $id = (int)$raw;
            if ($id > 0) $ids[$id] = true;
        }
    }
    // A single [mosaic:ID] references a saved mosaic, not a Gallery image.
    // snap_bucket_mosaic_usage() already counts the saved mosaic's members.
    if (preg_match_all('/\[mosaic:\s*(\d+(?:\s*,\s*\d+)+)/i', $content, $m)) {
        foreach ($m[1] as $list) {
            foreach (explode(',', $list) as $raw) {
                $id = (int)trim($raw);
                if ($id > 0) $ids[$id] = true;
            }
        }
    }
    if (preg_match_all('/\[mosaic-images:\s*(\d+(?:\s*,\s*\d+)*)[^\]]*\]/i', $content, $m)) {
        foreach ($m[1] as $list) {
            foreach (explode(',', $list) as $raw) {
                $id = (int)trim($raw);
                if ($id > 0) $ids[$id] = true;
            }
        }
    }
    return array_keys($ids);
}

/**
 * Every Gallery image id (snap_images.id) referenced anywhere in the site.
 *
 * Returns [image_id => true] across:
 *   - snap_images.post_id
 *   - snap_post_images.image_id
 *   - snap_bucket_items.image_id (longform buckets & SMACKPRESS imports)
 *   - snap_mosaics.asset_ids (via snap_bucket_mosaic_usage)
 *   - snap_posts (featured_image_id, signature_*_image_id, [img:...] / [mosaic:...] in content)
 *   - snap_pages (numeric image_asset, [img:...] / [mosaic:...] in content)
 *   - snap_users (default_signature_*_image_id)
 *   - snap_settings (signature_default_*_image_id, og_image_override)
 *
 * @return array<int, true>
 */
function snap_used_image_ids(PDO $pdo): array {
    $used = [];
    $mark = static function ($raw) use (&$used): void {
        if (is_int($raw) || (is_string($raw) && ctype_digit(trim($raw)))) {
            $id = (int)$raw;
            if ($id > 0) $used[$id] = true;
        }
    };
    $queryCol = static function (string $sql) use ($pdo, $mark): void {
        try {
            $rows = $pdo->query($sql)->fetchAll(PDO::FETCH_COLUMN);
            foreach ($rows as $val) $mark($val);
        } catch (Throwable $e) { /* optional table/column on older installs */ }
    };

    $queryCol("SELECT id FROM snap_images WHERE post_id IS NOT NULL");
    $queryCol("SELECT DISTINCT image_id FROM snap_post_images");
    $queryCol("SELECT DISTINCT image_id FROM snap_bucket_items");

    foreach (array_keys(snap_bucket_mosaic_usage($pdo)) as $id) {
        $mark($id);
    }

    try {
        $posts = $pdo->query("SELECT content, featured_image_id, signature_image_id FROM snap_posts")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($posts as $p) {
            $mark($p['featured_image_id'] ?? null);
            $mark($p['signature_image_id'] ?? null);
            foreach (snap_extract_body_image_ids((string)($p['content'] ?? '')) as $id) {
                $mark($id);
            }
        }
    } catch (Throwable $e) {}

    $queryCol("SELECT signature_light_image_id FROM snap_posts WHERE signature_light_image_id IS NOT NULL AND signature_light_image_id > 0");
    $queryCol("SELECT signature_dark_image_id FROM snap_posts WHERE signature_dark_image_id IS NOT NULL AND signature_dark_image_id > 0");

    try {
        $pages = $pdo->query("SELECT content, image_asset FROM snap_pages")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($pages as $pg) {
            $mark($pg['image_asset'] ?? null);
            foreach (snap_extract_body_image_ids((string)($pg['content'] ?? '')) as $id) {
                $mark($id);
            }
        }
    } catch (Throwable $e) {}

    $queryCol("SELECT default_signature_light_image_id FROM snap_users WHERE default_signature_light_image_id IS NOT NULL AND default_signature_light_image_id > 0");
    $queryCol("SELECT default_signature_dark_image_id FROM snap_users WHERE default_signature_dark_image_id IS NOT NULL AND default_signature_dark_image_id > 0");
    $queryCol("SELECT setting_val FROM snap_settings WHERE setting_key IN ('signature_default_light_image_id', 'signature_default_dark_image_id', 'og_image_override')");

    return $used;
}

/**
 * Where a Gallery photo can be seen on this site (SS-1981).
 *
 * On a photoblog or a gram site every photo has a page at its own slug. On a
 * SMACKTALK site it has none, so the link goes to the published post or page
 * that shows it. A photo placed on its own beats the same photo in a mosaic,
 * and a post beats a page. '' means nothing published shows it: print no link.
 *
 * @param array<int, string> $slugs image id => image slug
 * @return array<int, string> image id => address
 */
function snap_image_public_urls(PDO $pdo, string $site_mode, string $base, array $slugs): array {
    $base = rtrim($base, '/') . '/';
    if ($site_mode !== 'smacktalk') {
        return array_map(static fn($slug) => $base . ltrim((string)$slug, '/'), $slugs);
    }
    $urls = array_fill_keys(array_keys($slugs), '');
    if (!$slugs) return $urls;

    $bodies = [];
    foreach ([
        "SELECT slug, content, featured_image_id AS lead FROM snap_posts
          WHERE status = 'published' AND created_at <= NOW() ORDER BY created_at DESC, id DESC",
        "SELECT slug, content, image_asset AS lead FROM snap_pages WHERE is_active = 1 ORDER BY menu_order, id",
    ] as $sql) {
        try {
            foreach ($pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $row['content'] = snap_normalize_greycodes((string)$row['content']);
                $bodies[] = $row;
            }
        } catch (Throwable $e) { /* a table this install does not have shows nothing */ }
    }
    $mosaics = $assets = [];
    try {
        foreach ($pdo->query('SELECT id, asset_ids FROM snap_mosaics')->fetchAll(PDO::FETCH_KEY_PAIR) as $id => $list) {
            $mosaics[(int)$id] = array_map('intval', (array)json_decode((string)$list, true));
        }
    } catch (Throwable $e) {}
    try {
        // [img:5] means media-library item 5 when there is one; [img:g5] is always the Gallery.
        $assets = array_flip(array_map('intval', $pdo->query('SELECT id FROM snap_assets')->fetchAll(PDO::FETCH_COLUMN)));
    } catch (Throwable $e) {}

    $claim = static function (array $ids, string $slug) use (&$urls, $base): void {
        foreach ($ids as $id) {
            if (($urls[(int)$id] ?? null) === '') $urls[(int)$id] = $base . ltrim($slug, '/');
        }
    };
    foreach ($bodies as $row) {
        $content = $row['content'];
        preg_match_all('/\[img:\s*g\s*(\d+)/i', $content, $gallery);
        preg_match_all('/\[img:\s*(\d+)/i', $content, $plain);
        $placed = array_diff(snap_extract_body_image_ids($content), array_diff($plain[1], $gallery[1]));
        foreach ($plain[1] as $id) if (!isset($assets[(int)$id])) $placed[] = (int)$id;
        if (ctype_digit((string)$row['lead'])) $placed[] = (int)$row['lead'];
        $claim($placed, (string)$row['slug']);
    }
    foreach ($bodies as $row) {
        preg_match_all('/\[mosaic:\s*(\d+)\s*(?=[^\d\s,])/i', (string)$row['content'], $found);
        foreach ($found[1] as $id) $claim($mosaics[(int)$id] ?? [], (string)$row['slug']);
    }
    return $urls;
}

// ===== SNAPSMACK EOF =====
