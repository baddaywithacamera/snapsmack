<?php
/**
 * SNAPSMACK - Community Component
 *
 * Shared include for likes and account-required comments.
 * Drop into any skin's layout.php after core/layout-logic.php has run.
 *
 * Requires these variables to be in scope (all provided by layout-logic.php):
 *   $pdo       — PDO connection
 *   $settings  — snap_settings key-value array
 *   $img       — current image/post row from snap_images
 *
 * Usage in a skin's layout.php:
 *   <?php include dirname(__DIR__, 2) . '/core/community-component.php'; ?>
 *
 * Skin manifest flags that control what appears:
 *   'community_comments'  => '1'   — show comment thread and form
 *   'community_likes'     => '1'   — show like button and count
 *
 * If the manifest doesn't declare these keys, the global snap_settings values
 * are used as fallback. This lets the blog owner toggle community features
 * globally from the admin panel without needing to touch each skin.
 *
 * The component outputs a self-contained <div class="ss-community"> block
 * with no inline <script> or <style> tags — all behaviour is in
 * ss-engine-community.js and all styling is in assets/css/ss-community.css.
 * Both are enqueued via require_scripts[] in each skin's manifest.
 */

/**
 * SNAPSMACK_EOF_HEADER
 *     <?php // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 * Missing or different = truncated/corrupted. Restore before saving.
 */


// Respect the existing photograph contract and the default-on post switches.
$is_longform = !empty($longform_target);
$community_enabled = (string)($settings['community_enabled'] ?? '1');
if ($is_longform ? $community_enabled === '0' : $community_enabled !== '1') {
    return;
}

// --- GUARD: Require layout-logic.php to have run ---
if (empty($img['id'])) {
    return;
}

require_once __DIR__ . '/community-session.php';
require_once __DIR__ . '/secret-store.php'; // SECAUDIT 047
require_once __DIR__ . '/skin-render-helpers.php'; // snap_escape_url() for avatar URLs (SS-1106)

// --- GUARD: Bail silently if community migration hasn't been run yet ---
if (!snap_community_ready()) return;

// --- MANIFEST FLAGS ---
// The skin can place the control; the owner decides whether likes are on.
// $skin_manifest is loaded by the declarative core loader before layout.php runs.
$manifest_data = $skin_manifest ?? [];

$show_comments  = (string)($manifest_data['community_comments']  ?? $settings['community_comments_enabled']  ?? '1') === '1';
$show_likes     = (string)($settings['community_likes_enabled'] ?? '1') !== '0';

if ($is_longform) {
    $show_comments = (($settings['global_comments_enabled'] ?? '1') !== '0')
        && (($settings['community_comments_enabled'] ?? '1') !== '0');
    $show_likes = snap_tile_like_enabled($settings);
}

// If the calling skin handles likes inline (e.g. Photogram), suppress them here.
if (!empty($pg_suppress_likes)) {
    $show_likes     = false;
}

// Nothing to show — bail silently
if (!$show_comments && !$show_likes) {
    return;
}

// --- PER-POST PERMISSION ---
// Respect the existing allow_comments flag on the image record.
// If comments are disabled for this post, hide the community block entirely.
$post_comments_on = (($img['allow_comments'] ?? '1') == '1');
if (!$post_comments_on && !$is_longform) {
    return;
}

// --- COMMENT IDENTITY MODE ---
// open       — anyone can comment with just a name (default)
// hybrid     — account holders get full identity; guests still welcome
// registered — community account required (original behaviour)
$comment_identity = $settings['comment_identity'] ?? 'open';

// --- CURRENT USER ---
$community_user = community_current_user();

// Community engagement (comments/likes) is keyed by the post_id column. Historically that
// column has held the IMAGE id (pre-post-model behaviour), and this component read/wrote by image id.
// The per-site `comments_post_keyed` setting flips it to the real POST id once that site's engagement
// data has been migrated. ONE switch drives both what we READ (queries below) and what new
// comments/likes WRITE (via data-post-id in the markup), so they always agree — flip the flag off and
// everything reverts to image-keyed with no data change (the image-keyed rows are the reversible
// fallback). TRANSITIONAL: remove this flag once the whole fleet is post-keyed.
$comments_post_keyed = !$is_longform && (($settings['comments_post_keyed'] ?? '0') === '1') && !empty($img['post_id']);
$post_id             = $comments_post_keyed ? (int)$img['post_id'] : (int)$img['id'];
$image_id            = (int)$img['id'];   // always the image itself — for AP image-target like folding
$auth_url       = '/community-auth.php?action=login&redirect=' . urlencode($_SERVER['REQUEST_URI'] ?? '/');

// --- LIKE COUNT AND STATE ---
$like_count   = 0;
$user_liked   = false;
if ($show_likes && $is_longform) {
    require_once __DIR__ . '/like-identity.php';
    [$user_id, $guest_hash] = snap_like_identity($pdo);
    $likes = $pdo->prepare("SELECT COUNT(*) AS total,
                                   MAX(user_id = ? OR guest_hash = ?) AS liked
                              FROM snap_post_likes WHERE post_id = ?");
    $likes->execute([$user_id, $guest_hash, $post_id]);
    $like_state = $likes->fetch(PDO::FETCH_ASSOC);
    $like_count = (int)$like_state['total'];
    if (($settings['fediverse_enabled'] ?? '0') === '1') {
        require_once __DIR__ . '/fediverse.php';
        $like_count = sv_combined_like_count($pdo, 'post', $post_id, $like_count);
    }
    $user_liked = (bool)$like_state['liked'];
} elseif ($show_likes) {
    $lc_stmt = $pdo->prepare("SELECT COUNT(*) FROM snap_likes WHERE post_id = ?");
    $lc_stmt->execute([$post_id]);
    $like_count = (int)$lc_stmt->fetchColumn();

    // FEDIVERSE: fold federated likes into the tally (same semantics as the
    // dock — image-target likes on this image, post-target likes if grouped).
    if (($settings['fediverse_enabled'] ?? '0') === '1' && is_file(__DIR__ . '/fediverse.php')) {
        require_once __DIR__ . '/fediverse.php';
        $like_count = sv_combined_like_count($pdo, 'image', $image_id, $like_count);
        if (!empty($img['post_id'])) {
            $like_count = sv_combined_like_count($pdo, 'post', (int)$img['post_id'], $like_count);
        }
    }

    if ($community_user) {
        $ul_stmt = $pdo->prepare("SELECT id FROM snap_likes WHERE post_id = ? AND user_id = ? LIMIT 1");
        $ul_stmt->execute([$post_id, $community_user['id']]);
        $user_liked = (bool)$ul_stmt->fetchColumn();
    } else {
        // Anonymous like check via hashed IP
        try {
            $_like_salt  = snap_ensure_download_salt($pdo ?? null); // SECAUDIT 047
            $_guest_hash = hash('sha256', ($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0') . $_like_salt);
            $ul_stmt = $pdo->prepare("SELECT id FROM snap_likes WHERE post_id = ? AND guest_hash = ? LIMIT 1");
            $ul_stmt->execute([$post_id, $_guest_hash]);
            $user_liked = (bool)$ul_stmt->fetchColumn();
        } catch (PDOException $e) {
            // guest_hash column doesn't exist yet — pre-migration
        }
    }
}

// --- COMMUNITY COMMENTS ---
// LEFT JOIN so guest comments (user_id IS NULL) are included alongside account comments.
$community_comments = [];
$comment_table = $is_longform ? 'snap_post_comments' : 'snap_community_comments';
if ($show_comments) {
    // Check whether the edited_at column exists yet (added in 0.7.4b).
    // If it doesn't, omit it so sites that haven't run the migration don't
    // blow up with a fatal PDOException.
    $_cc_cols = $is_longform || $pdo->query("SHOW COLUMNS FROM snap_community_comments LIKE 'edited_at'")->fetchColumn();
    $_edited_col = $_cc_cols ? 'cc.edited_at' : 'NULL AS edited_at';

    // Same defensive check for guest_url (added in 0.7.189 — sites that haven't
    // run migrate-comment-url.sql would blow up with a fatal PDOException otherwise).
    $_url_col = ($is_longform || $pdo->query("SHOW COLUMNS FROM snap_community_comments LIKE 'guest_url'")->fetchColumn())
                ? 'cc.guest_url' : 'NULL AS guest_url';

    $cc_stmt = $pdo->prepare("
        SELECT cc.id, cc.comment_text, cc.created_at, {$_edited_col},
               cu.username, cu.display_name, cu.avatar_url,
               cc.guest_name, cc.guest_email, {$_url_col},
               CASE WHEN cc.user_id IS NULL THEN 1 ELSE 0 END AS is_guest
        FROM {$comment_table} cc
        LEFT JOIN snap_community_users cu ON cu.id = cc.user_id
        WHERE cc.post_id = ? AND cc.status = 'visible'
        ORDER BY cc.created_at ASC
    ");
    $cc_stmt->execute([$post_id]);
    $community_comments = $cc_stmt->fetchAll();

    // FEDIVERSE REPLIES (0.7.707D). Inbound replies from Pixelfed/Mastodon/other
    // SnapSmack sites land in the classic snap_comments table (see
    // core/fediverse.php, "reply routed to image N"), keyed by img_id. Every
    // skin renders THIS component, and this component only read
    // snap_community_comments — so a federated reply was stored, approved,
    // and never shown on any skin. Merge them in as read-only guest rows.
    // Post-keyed mode: replies may target any image of the post, so gather
    // every image id in the post; image-keyed: just this image.
    try {
        $fc_ids = [$image_id];
        if ($comments_post_keyed) {
            $fi = $pdo->prepare("SELECT id FROM snap_images WHERE post_id = ?");
            $fi->execute([(int)$img['post_id']]);
            $fc_ids = array_map('intval', $fi->fetchAll(PDO::FETCH_COLUMN)) ?: [$image_id];
        }
        $fc_in   = implode(',', array_map('intval', $fc_ids));
        $fc_target = $is_longform ? 'post_id = ? AND img_id IS NULL' : "img_id IN ($fc_in)";
        $fc_stmt = $pdo->prepare(
            "SELECT id, comment_author, comment_url, ap_actor_url, comment_text, comment_date
               FROM snap_comments
              WHERE {$fc_target} AND is_approved = 1 AND is_spam = 0
                AND ap_source = 'fediverse'
              ORDER BY comment_date ASC"
        );
        $fc_stmt->execute($is_longform ? [$post_id] : []);
        $fc_rows = $fc_stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($fc_rows as $fr) {
            $community_comments[] = [
                'id'           => 0,   // not a community row: no edit/delete affordances
                'comment_text' => (string)$fr['comment_text'],
                'created_at'   => (string)$fr['comment_date'],
                'edited_at'    => null,
                'username'     => null,
                'display_name' => null,
                'avatar_url'   => null,
                'guest_name'   => (string)$fr['comment_author'],
                'guest_email'  => null,
                'guest_url'    => (string)($fr['ap_actor_url'] ?: $fr['comment_url'] ?: ''),
                'is_guest'     => 1,
                'is_fedi'      => 1,
            ];
        }
        if ($fc_rows) {
            usort($community_comments, function ($a, $b) {
                return strcmp((string)$a['created_at'], (string)$b['created_at']);
            });
        }
    } catch (Throwable $e) { /* snap_comments absent or pre-AP schema: community thread still renders */ }
}

// Same self-heal as community-dock.php: a pre-manifest skin build has no
// manifest for the head to read, so make sure ss-community.css is on the page.
if (empty($GLOBALS['snapsmack_engine_css_emitted']['assets/css/ss-community.css'])) {
    echo '<link rel="stylesheet" href="' . BASE_URL . 'assets/css/ss-community.css?v=' . SNAPSMACK_VERSION_SHORT . '">' . "\n";
    $GLOBALS['snapsmack_engine_css_emitted']['assets/css/ss-community.css'] = true;
}
?>

<div class="ss-community"
     data-post-id="<?php echo $post_id; ?>"
     <?php if ($is_longform): ?>
     data-target-type="post"
     data-like-csrf="<?php echo htmlspecialchars($show_likes ? snap_tile_like_token() : '', ENT_QUOTES); ?>"
     <?php endif; ?>
     data-auth-url="<?php echo htmlspecialchars($auth_url); ?>"
     data-logged-in="<?php echo $community_user ? '1' : '0'; ?>"
     data-csrf="<?php echo $community_user ? htmlspecialchars(community_csrf_token()) : ''; ?>"
     data-comment-mode="<?php echo htmlspecialchars($comment_identity); ?>">

    <?php // ================================================================
          // LIKES BAR
          // ============================================================ ?>
    <?php if ($show_likes): ?>
    <div class="ss-community-bar">

        <?php if ($show_likes): ?>
        <button class="ss-like-btn <?php echo $user_liked ? 'is-liked' : ''; ?>"
                data-liked="<?php echo $user_liked ? '1' : '0'; ?>"
                aria-label="<?php echo $user_liked ? 'Unlike' : 'Like'; ?> this post"
                aria-pressed="<?php echo $user_liked ? 'true' : 'false'; ?>">
            <span class="ss-like-icon" aria-hidden="true"><svg viewBox="0 0 24 24" width="18" height="18"><path d="M12 21.35l-1.45-1.32C5.4 15.36 2 12.28 2 8.5 2 5.42 4.42 3 7.5 3c1.74 0 3.41.81 4.5 2.09C13.09 3.81 14.76 3 16.5 3 19.58 3 22 5.42 22 8.5c0 3.78-3.4 6.86-8.55 11.54L12 21.35z"/></svg></span>
            <span class="ss-like-count"><?php echo $like_count; ?></span>
        </button>
        <?php endif; ?>

    </div>
    <?php endif; // show_likes ?>


    <?php // ================================================================
          // COMMENT THREAD
          // ============================================================ ?>
    <?php if ($show_comments): ?>
    <?php if ($is_longform): ?>
    <details id="comments" class="ss-post-comments">
        <summary><span class="ss-comment-count"><?php echo count($community_comments); ?></span> Comments</summary>
    <?php endif; ?>
    <div class="ss-comments">

        <?php if (!empty($community_comments)): ?>
        <div class="ss-comment-thread" aria-label="Comments">
            <?php foreach ($community_comments as $c):
                $is_guest = (bool)$c['is_guest'];
                $display  = $is_guest
                    ? htmlspecialchars($c['guest_name'] ?: 'Anonymous')
                    : htmlspecialchars($c['display_name'] ?: $c['username']);
                $initial  = strtoupper(substr($is_guest ? ($c['guest_name'] ?: 'A') : ($c['username'] ?: '?'), 0, 1));
                $date     = date('Y-m-d', strtotime($c['created_at']));
                $is_own   = !$is_guest && $community_user && $community_user['username'] === $c['username'];
            ?>
            <div class="ss-comment" data-comment-id="<?php echo (int)$c['id']; ?>">
                <div class="ss-comment-meta">
                    <?php
                    // SS-1106: an avatar URL can come from a remote (fediverse) account.
                    // Only http(s) or a same-site path is printed; anything else shows
                    // the initial instead.
                    $avatar_src = (!$is_guest && !empty($c['avatar_url'])) ? snap_escape_url($c['avatar_url']) : '';
                    ?>
                    <?php if ($avatar_src !== ''): ?>
                    <img src="<?php echo $avatar_src; ?>"
                         alt="" class="ss-avatar" width="28" height="28" loading="lazy">
                    <?php else: ?>
                    <span class="ss-avatar-placeholder" aria-hidden="true"><?php echo $initial; ?></span>
                    <?php endif; ?>
                    <?php if ($is_guest && !empty($c['guest_url'])): ?>
                    <a class="ss-commenter ss-commenter-link"
                       href="<?php echo htmlspecialchars($c['guest_url']); ?>"
                       target="_blank" rel="noopener noreferrer"><?php echo $display; ?></a>
                    <?php else: ?>
                    <span class="ss-commenter"><?php echo $display; ?></span>
                    <?php endif; ?>
                    <span class="ss-comment-date"><?php echo $date; ?></span>
                    <?php if (!empty($c['is_fedi'])): ?>
                    <span class="ss-comment-source" title="Reply received from the fediverse">fediverse</span>
                    <?php endif; ?>
                    <?php if ($is_own): ?>
                    <button class="ss-comment-delete" data-comment-id="<?php echo (int)$c['id']; ?>"
                            aria-label="Delete comment">✕</button>
                    <?php endif; ?>
                </div>
                <div class="ss-comment-body"><?php echo nl2br(htmlspecialchars($c['comment_text'])); ?></div>
            </div>
            <?php endforeach; ?>
        </div>
        <?php else: ?>
        <?php // EMPTY STATE (PM 19:00): a photo with zero comments must read as an
              // invitation, not a blank area. Text only; the skin styles
              // .ss-comments-empty. Shown whenever comments are on and the thread
              // is empty, so it reaches every skin through the shared component. ?>
        <p class="ss-comments-empty">No comments yet. Be the first.</p>
        <?php endif; ?>

        <?php if (!$post_comments_on): ?>
        <p class="ss-comments-empty">Comments are closed.</p>
        <?php elseif ($community_user): ?>
        <!-- Logged-in account form — shown in all modes when user is authenticated -->
        <form class="ss-comment-form" data-post-id="<?php echo $post_id; ?>">
            <div class="ss-comment-input-row">
                <?php $own_avatar_src = !empty($community_user['avatar_url']) ? snap_escape_url($community_user['avatar_url']) : ''; // SS-1106 ?>
                <?php if ($own_avatar_src !== ''): ?>
                <img src="<?php echo $own_avatar_src; ?>"
                     alt="" class="ss-avatar" width="28" height="28">
                <?php else: ?>
                <span class="ss-avatar-placeholder" aria-hidden="true">
                    <?php echo strtoupper(substr($community_user['username'], 0, 1)); ?>
                </span>
                <?php endif; ?>
                <textarea name="comment_text" class="ss-comment-textarea"
                          placeholder="Add a comment..."
                          rows="1" maxlength="2000"
                          aria-label="Comment"></textarea>
            </div>
            <div class="ss-comment-actions" hidden>
                <span class="ss-comment-author">
                    <?php echo htmlspecialchars($community_user['display_name'] ?: $community_user['username']); ?>
                </span>
                <div class="ss-comment-btns">
                    <button type="button" class="ss-comment-cancel">Cancel</button>
                    <button type="submit" class="ss-comment-submit">Post</button>
                </div>
            </div>
            <div class="ss-comment-status" role="status" aria-live="polite"></div>
        </form>

        <?php elseif ($comment_identity !== 'registered'): ?>
        <!-- Guest comment form — open and hybrid modes, unauthenticated visitor -->
        <form class="ss-comment-form ss-comment-form--guest" data-post-id="<?php echo $post_id; ?>">
            <div class="ss-comment-guest-fields">
                <input type="text"  name="guest_name"  class="ss-guest-name"
                       placeholder="Your name (required)" maxlength="100">
                <input type="email" name="guest_email" class="ss-guest-email"
                       placeholder="Email (optional, never shown)" maxlength="200">
            </div>
            <div class="ss-comment-input-row">
                <span class="ss-avatar-placeholder" aria-hidden="true">?</span>
                <textarea name="comment_text" class="ss-comment-textarea"
                          placeholder="Add a comment..."
                          rows="1" maxlength="2000"
                          aria-label="Comment"></textarea>
            </div>
            <div class="ss-comment-actions" hidden>
                <span class="ss-comment-author">Commenting as guest</span>
                <div class="ss-comment-btns">
                    <button type="button" class="ss-comment-cancel">Cancel</button>
                    <button type="submit" class="ss-comment-submit">Post</button>
                </div>
            </div>
            <div class="ss-comment-status" role="status" aria-live="polite"></div>
        </form>

        <?php else: ?>
        <!-- Registered mode — sign-in prompt -->
        <div class="ss-comment-login-prompt">
            <a href="<?php echo htmlspecialchars($auth_url); ?>">Sign in</a> to leave a comment.
        </div>
        <?php endif; ?>

    </div>
    <?php if ($is_longform): ?></details><?php endif; ?>
    <?php endif; // show_comments ?>

</div><!-- /.ss-community -->
<?php // ===== SNAPSMACK EOF =====
