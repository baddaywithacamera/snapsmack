<?php
/**
 * SNAPSMACK - PHOTOGRAM's photo-page like and comment values (SS-1635, PM 13369)
 *
 * Codex 13367/13368: since the strict conversion (6673a1e3) PHOTOGRAM -- the
 * default phone skin for every photoblog site -- has drawn a heart with no id
 * and a comment button with no sheet, so neither does anything. The last
 * working markup is PHOTOGRAM 2.0.18 (v0.7.772D). Codex restores that markup
 * in the skin; a strict layout may not compute, so the values that layout
 * computed inline are prepared HERE, from the same sources:
 *
 *   like target   the photo's post id when it belongs to a post, else the
 *                 image id (2.0.18: "Likes and comments key on post_id when
 *                 available, image_id otherwise")
 *   like_count    COUNT(*) FROM snap_likes WHERE post_id = target
 *   liked         whether this visitor has liked the target. Read through
 *                 snap_tile_like_state(), the helper process-like.php's
 *                 identity rule already uses, so a guest's like shows too.
 *   comment_count the photo's approved comments (2.0.18: count($comments))
 *   labels        "N like(s)", "View all N comment(s)" / "Add a comment...",
 *                 pre-formatted because a template may not format numbers.
 *
 * The comment sheet's body is response.community, which the runtime already
 * builds for every photo page with comments on.
 *
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 */

function snapsmack_photo_page_social(PDO $pdo, array $settings, array $response): array
{
    require_once __DIR__ . '/tile-like-control.php';
    $item = is_array($response['item'] ?? null) ? $response['item'] : [];
    $imageId = (int)($item['id'] ?? 0);
    $postId = (int)($item['post_id'] ?? 0);
    $target = $postId > 0 ? $postId : $imageId;

    $likeCount = 0;
    $liked = false;
    if ($target > 0) {
        try {
            $q = $pdo->prepare('SELECT COUNT(*) FROM snap_likes WHERE post_id = ?');
            $q->execute([$target]);
            $likeCount = (int)$q->fetchColumn();
        } catch (Throwable $e) {
            $likeCount = 0;   // community tables absent: 0, the heart still renders
        }
        if (is_file(__DIR__ . '/like-identity.php')) {
            require_once __DIR__ . '/like-identity.php';
            [$user, $guest] = snap_like_identity($pdo);
            $liked = in_array($target, snap_tile_like_state($pdo, [$target], $user, $guest), true);
        }
    }
    $commentCount = is_array($response['comments'] ?? null) ? count($response['comments']) : 0;

    return [
        'like_target_id'      => $target,
        'likes_enabled'       => snap_tile_like_enabled($settings),
        'liked'               => $liked,
        'like_label'          => $liked ? 'Unlike' : 'Like',
        'like_count'          => $likeCount,
        'like_count_display'  => number_format($likeCount) . ' ' . ($likeCount === 1 ? 'like' : 'likes'),
        'comments_enabled'    => !empty($response['comments_enabled']),
        'comment_count'       => $commentCount,
        'comments_label'      => $commentCount > 0
            ? 'View all ' . $commentCount . ' comment' . ($commentCount === 1 ? '' : 's')
            : 'Add a comment…',
        'comments_aria_label' => $commentCount > 0 ? 'Open comments' : 'Add a comment',
    ];
}
// ===== SNAPSMACK EOF =====
