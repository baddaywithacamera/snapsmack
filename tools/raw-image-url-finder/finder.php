<?php
declare(strict_types=1);

// SNAPSMACK_EOF_HEADER
// Last non-empty line must be: // ===== SNAPSMACK EOF =====

/**
 * READ-ONLY finder: posts and pages whose saved text holds a raw image URL,
 * or an image shortcode that silently resolves to a different photo.
 *
 * Rooms 11640 / 11636 / 11655. Two editor faults put bad text into saved posts:
 *
 *   1. RAW URL. Dragging a photo from the longform bucket let the browser drop
 *      the thumbnail's address into the text box. The parser prints a bare
 *      image URL as text, so readers see .../img_uploads/.../thumbs/a_*.jpg in
 *      the post and in its excerpt. Fixed for new posts on
 *      claude/editor-insert-source; existing posts keep the text.
 *
 *   2. AMBIGUOUS ID. A plain [img:N] resolves the Media Library (snap_assets)
 *      FIRST and the Gallery (snap_images) only when the Library has no N.
 *      Both tables number from 1. When both have an N, the post shows the
 *      Library item, which may not be the photo the author picked.
 *
 * This file only reads. It returns findings and a PROPOSED replacement for
 * each; it never changes a post. On MySQL the scan runs inside
 * START TRANSACTION READ ONLY and is rolled back, so the server itself
 * refuses any write. Applying a proposal is a separate, signed-off step.
 */

/** The Gallery-forcing shortcode the editor now inserts. */
function raw_image_finder_shortcode(int $galleryId): string
{
    return '[img:g' . $galleryId . '|full|center|100]';
}

/**
 * Index every Gallery file path (original and both thumbnails) to its image id.
 *
 * @return array<string, list<int>> normalised path => gallery ids using it
 */
function raw_image_finder_gallery_paths(PDO $pdo): array
{
    $paths = [];
    $rows = $pdo->query('SELECT id, img_file, img_thumb_aspect, img_thumb_square FROM snap_images')->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as $row) {
        foreach (['img_file', 'img_thumb_aspect', 'img_thumb_square'] as $col) {
            $p = raw_image_finder_normalise_path((string)($row[$col] ?? ''));
            if ($p === '') continue;
            $id = (int)$row['id'];
            if (!in_array($id, $paths[$p] ?? [], true)) $paths[$p][] = $id;
        }
    }
    return $paths;
}

/** "https://site/x/img_uploads/a/b.jpg?v=1" and "/img_uploads/a/b.jpg" both become "img_uploads/a/b.jpg". */
function raw_image_finder_normalise_path(string $url): string
{
    $url = trim(html_entity_decode($url, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    $pos = stripos($url, 'img_uploads/');
    if ($pos === false) return '';
    $path = substr($url, $pos);
    $path = preg_replace('~[?#].*$~', '', $path) ?? $path;
    return rawurldecode($path);
}

/** True when $offset sits inside an HTML tag (between a '<' and its '>'), e.g. a src="" value. */
function raw_image_finder_inside_tag(string $text, int $offset): bool
{
    $lt = strrpos(substr($text, 0, $offset), '<');
    if ($lt === false) return false;
    $gt = strrpos(substr($text, 0, $offset), '>');
    return $gt === false || $gt < $lt;
}

/**
 * Find raw image URLs printed as text, and plain [img:N] ids that both tables share.
 *
 * @return array{findings: list<array<string,mixed>>, scanned: array<string,int>}
 */
function raw_image_finder_scan(PDO $pdo): array
{
    $galleryPaths = raw_image_finder_gallery_paths($pdo);
    $galleryIds = array_flip(array_map('intval', $pdo->query('SELECT id FROM snap_images')->fetchAll(PDO::FETCH_COLUMN)));
    $assetNames = [];
    foreach ($pdo->query('SELECT id, asset_name FROM snap_assets')->fetchAll(PDO::FETCH_ASSOC) as $a) {
        $assetNames[(int)$a['id']] = (string)$a['asset_name'];
    }
    $galleryTitles = [];
    foreach ($pdo->query('SELECT id, img_title FROM snap_images')->fetchAll(PDO::FETCH_ASSOC) as $g) {
        $galleryTitles[(int)$g['id']] = (string)$g['img_title'];
    }

    $sources = [
        ['table' => 'snap_posts', 'sql' => 'SELECT id, title, content, description FROM snap_posts', 'fields' => ['content', 'description']],
        ['table' => 'snap_pages', 'sql' => 'SELECT id, title, content FROM snap_pages', 'fields' => ['content']],
    ];

    $urlRx = '~(?:https?://[^\s"\'<>\[\]()]+/|/)?img_uploads/[^\s"\'<>\[\]()]+?\.(?:jpe?g|png|gif|webp|avif)(?:\?[^\s"\'<>\[\]()]*)?~i';
    $imgRx = '/\[img:\s*(g)?\s*(\d+)(?:\s*\|[^\]]*)?\]/i';

    $findings = [];
    $scanned = [];
    foreach ($sources as $src) {
        $scanned[$src['table']] = 0;
        foreach ($pdo->query($src['sql'])->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $scanned[$src['table']]++;
            foreach ($src['fields'] as $field) {
                $text = (string)($row[$field] ?? '');
                if ($text === '') continue;

                if (preg_match_all($urlRx, $text, $m, PREG_OFFSET_CAPTURE)) {
                    foreach ($m[0] as [$url, $offset]) {
                        if (raw_image_finder_inside_tag($text, (int)$offset)) continue;   // an <img src=...> is markup, not printed text
                        $path = raw_image_finder_normalise_path($url);
                        $ids = $galleryPaths[$path] ?? [];
                        $findings[] = [
                            'kind' => 'raw_url',
                            'table' => $src['table'],
                            'id' => (int)$row['id'],
                            'title' => (string)$row['title'],
                            'field' => $field,
                            'found' => $url,
                            'matched_gallery_ids' => $ids,
                            'proposed' => count($ids) === 1 ? raw_image_finder_shortcode($ids[0]) : null,
                            'note' => count($ids) === 1
                                ? 'Gallery #' . $ids[0] . ' (' . ($galleryTitles[$ids[0]] ?? '') . ')'
                                : (count($ids) === 0 ? 'NO Gallery photo has this file; needs a person to decide' : 'MORE THAN ONE Gallery photo uses this file; needs a person to decide'),
                        ];
                    }
                }

                if (preg_match_all($imgRx, $text, $s)) {
                    foreach ($s[0] as $i => $code) {
                        if ($s[1][$i] !== '') continue;                 // [img:gN] is unambiguous
                        $n = (int)$s[2][$i];
                        if (!isset($assetNames[$n]) || !isset($galleryIds[$n])) continue;
                        $findings[] = [
                            'kind' => 'ambiguous_id',
                            'table' => $src['table'],
                            'id' => (int)$row['id'],
                            'title' => (string)$row['title'],
                            'field' => $field,
                            'found' => $code,
                            'matched_gallery_ids' => [$n],
                            'proposed' => preg_replace('/^\[img:\s*/i', '[img:g', $code),
                            'note' => 'Shows Media Library #' . $n . ' (' . $assetNames[$n] . '). Gallery #' . $n
                                . ' is (' . ($galleryTitles[$n] ?? '') . '). Only the author knows which was meant.',
                        ];
                    }
                }
            }
        }
    }
    return ['findings' => $findings, 'scanned' => $scanned];
}

/** Run the scan so the database itself refuses writes where it can, and always roll back. */
function raw_image_finder_scan_read_only(PDO $pdo): array
{
    $driver = (string)$pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    if ($driver === 'mysql') {
        $pdo->exec('START TRANSACTION READ ONLY');
    } else {
        $pdo->beginTransaction();
    }
    try {
        return raw_image_finder_scan($pdo);
    } finally {
        if ($driver === 'mysql') {
            $pdo->exec('ROLLBACK');
        } elseif ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
    }
}

// ===== SNAPSMACK EOF =====
