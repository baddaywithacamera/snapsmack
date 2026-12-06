<?php
/**
 * SNAPSMACK - Community Comment Handler
 *
 * AJAX endpoint. Submits a new comment or deletes an existing comment.
 *
 * Comment identity modes (set in smack-community-settings.php):
 *   open       — guest name + optional email accepted; no account needed (default)
 *   hybrid     — accounts get full identity; guests still accepted
 *   registered — community account required (original behaviour)
 *
 * POST (submit):
 *   post_id      (int,    required)
 *   comment_text (string, required)
 *   guest_name   (string, required when guest in open/hybrid mode)
 *   guest_email  (string, optional when guest in open/hybrid mode)
 *
 * POST (delete):
 *   action       'delete'
 *   comment_id   (int, required) — only authenticated account authors can delete
 *
 * Returns JSON on submit:
 *   { comment_id, username, display_name, avatar_url, comment_text, created_at, date_label }
 *   Guest variant adds: { is_guest: true, guest_name }
 *
 * Returns JSON on delete:
 *   { deleted: true, comment_id: int }
 */

/**
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 * Missing or different = truncated/corrupted. Restore before saving.
 */


header('Content-Type: application/json');

require_once __DIR__ . '/core/db.php';
require_once __DIR__ . '/core/community-session.php';
require_once __DIR__ . '/core/ban-check.php';
require_once __DIR__ . '/core/semantic-analysis.php';
require_once __DIR__ . '/core/keyword-check.php';

// --- METHOD ---
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['error' => 'method_not_allowed']);
    exit;
}

// --- TOKEN (SS-1634) ---
// Both actions here are authorised by the member's ss_community_token cookie,
// so without a token a form POST from another page could run either one while
// a member was signed in: SUBMIT writes a comment in their name, DELETE
// soft-deletes one they wrote.
//
// csrf_ok_public() is NOT the guard here and must not come back: it compares
// against $_SESSION, which a community member does not have, so it waved every
// request through (that is how the first attempt read as protection while
// validating nothing). The token for this endpoint is derived from the
// member's own cookie -- community_csrf_ok() in core/community-session.php --
// and carried on the community block core already renders for that member
// (data-csrf on .ss-community, core/community-component.php), which
// ss-engine-community.js sends with both actions. Checked below, once the
// member is known, before either action runs.

// --- SETTINGS ---
$settings = $pdo->query("SELECT setting_key, setting_val FROM snap_settings")
                ->fetchAll(PDO::FETCH_KEY_PAIR);

$is_post = array_key_exists('target_type', $_POST);
$community_enabled = (string)($settings['community_enabled'] ?? '1');
$comments_enabled = (string)($settings['community_comments_enabled'] ?? '1');
$comments_disabled = $is_post
    ? ($community_enabled === '0' || $comments_enabled === '0')
    : ($community_enabled !== '1' || $comments_enabled !== '1');
if ($comments_disabled) {
    http_response_code(403);
    echo json_encode(['error' => 'comments_disabled']);
    exit;
}

$comment_identity = $settings['comment_identity'] ?? 'open';

// --- CURRENT USER (may be null for open/hybrid guest submissions) ---
$user = community_current_user();

// --- TOKEN CHECK: a signed-in member's request must carry their token ---
if (!community_csrf_ok($user)) {
    http_response_code(403);
    echo json_encode(['error' => 'bad_token']);
    exit;
}

$action_type = trim($_POST['action'] ?? 'submit');

$comment_table = $is_post ? 'snap_post_comments' : 'snap_community_comments';
if ($is_post && ($settings['global_comments_enabled'] ?? '1') === '0') {
    http_response_code(403);
    echo json_encode(['error' => 'comments_disabled']);
    exit;
}
$post_id = null;
if ($is_post) {
    if ($_POST['target_type'] !== 'post') {
        http_response_code(400);
        echo json_encode(['error' => 'invalid_target_type']);
        exit;
    }
    $post_id = filter_var($_POST['post_id'] ?? null, FILTER_VALIDATE_INT, [
        'options' => ['min_range' => 1, 'max_range' => 2147483647],
    ]);
    if ($post_id === false) {
        http_response_code(400);
        echo json_encode(['error' => 'invalid_post_id']);
        exit;
    }
}

$post_comment_count = static function (int $adjustment = 0) use ($pdo, $is_post, $post_id): array {
    if (!$is_post) {
        return [];
    }
    $count = $pdo->prepare(
        "SELECT (SELECT COUNT(*) FROM snap_post_comments WHERE post_id = ? AND status = 'visible')
              + (SELECT COUNT(*) FROM snap_comments WHERE post_id = ? AND img_id IS NULL
                  AND is_approved = 1 AND is_spam = 0 AND ap_source = 'fediverse')"
    );
    $count->execute([$post_id, $post_id]);
    return ['count' => (int)$count->fetchColumn() + $adjustment];
};

// ============================================================================
// DELETE — always requires an authenticated account user
// ============================================================================
if ($action_type === 'delete') {
    if (!$user) {
        http_response_code(401);
        echo json_encode(['error' => 'not_authenticated']);
        exit;
    }

    $comment_id = (int)($_POST['comment_id'] ?? 0);
    if ($comment_id < 1) {
        http_response_code(400);
        echo json_encode(['error' => 'invalid_comment_id']);
        exit;
    }

    // Verify ownership — only the account author can delete; guest comments are not deletable via UI
    $owner = $is_post
        ? $pdo->prepare("SELECT c.user_id FROM snap_post_comments c JOIN snap_posts p ON p.id = c.post_id
                         WHERE c.id = ? AND c.post_id = ? AND p.post_type = 'longform'
                         AND p.status = 'published' AND p.created_at <= NOW() LIMIT 1")
        : $pdo->prepare("SELECT user_id FROM snap_community_comments WHERE id = ? LIMIT 1");
    $owner->execute($is_post ? [$comment_id, $post_id] : [$comment_id]);
    $owner_id = $owner->fetchColumn();

    if ($owner_id === false) {
        http_response_code(404);
        echo json_encode(['error' => 'comment_not_found']);
        exit;
    }

    // NULL user_id means a guest comment — not deletable through this endpoint
    if ($owner_id === null || (int)$owner_id !== (int)$user['id']) {
        http_response_code(403);
        echo json_encode(['error' => 'not_your_comment']);
        exit;
    }

    // Soft-delete: preserve comment IDs and prevent thread gaps in the UI
    $pdo->prepare("UPDATE {$comment_table} SET status = 'deleted' WHERE id = ?")
        ->execute([$comment_id]);

    echo json_encode(['deleted' => true, 'comment_id' => $comment_id] + $post_comment_count());
    exit;
}

// ============================================================================
// SUBMIT
// ============================================================================

// --- AUTH GATE (registered mode only) ---
if ($comment_identity === 'registered' && !$user) {
    http_response_code(401);
    echo json_encode(['error' => 'not_authenticated']);
    exit;
}

// --- INPUT ---
$post_id      ??= (int)($_POST['post_id'] ?? 0);
$comment_text = trim($_POST['comment_text'] ?? '');

if ($post_id < 1) {
    http_response_code(400);
    echo json_encode(['error' => 'invalid_post_id']);
    exit;
}

if (empty($comment_text)) {
    http_response_code(400);
    echo json_encode(['error' => 'empty_comment']);
    exit;
}

if (mb_strlen($comment_text) > 2000) {
    http_response_code(400);
    echo json_encode(['error' => 'comment_too_long', 'max' => 2000]);
    exit;
}

// --- GUEST FIELDS (open / hybrid, not logged in) ---
$is_guest   = ($comment_identity !== 'registered') && !$user;
$guest_name  = null;
$guest_email = null;

if ($is_guest) {
    $guest_name = trim($_POST['guest_name'] ?? '');
    if (empty($guest_name)) {
        http_response_code(400);
        echo json_encode(['error' => 'guest_name_required']);
        exit;
    }
    if (mb_strlen($guest_name) > 100) {
        http_response_code(400);
        echo json_encode(['error' => 'guest_name_too_long']);
        exit;
    }
    $guest_email_raw = trim($_POST['guest_email'] ?? '');
    $guest_email = ($guest_email_raw !== '' && filter_var($guest_email_raw, FILTER_VALIDATE_EMAIL))
        ? $guest_email_raw
        : null;
}

// --- EMAIL VERIFIED CHECK (account users only) ---
if (!$is_guest && $user && !$user['email_verified']) {
    http_response_code(403);
    echo json_encode(['error' => 'email_not_verified']);
    exit;
}

// --- VERIFY TARGET EXISTS AND ALLOWS COMMENTS ---
// The comment key follows the site's `comments_post_keyed` setting (see community-component.php):
// it is either a snap_images.id (image-keyed, legacy) OR a snap_posts.id (post-keyed). Accept
// whichever it matches, check allow_comments there, and store it as-is so it lines up with how the
// display reads. (The form always sends the same key the display used, so this just validates it.)
$key_is_image = false;
if ($is_post) {
    $post_stmt = $pdo->prepare("SELECT id, allow_comments FROM snap_posts WHERE id = ?
                              AND post_type = 'longform' AND status = 'published'
                              AND created_at <= NOW() LIMIT 1");
    $post_stmt->execute([$post_id]);
    $post_row = $post_stmt->fetch();
} else {
    $post_stmt = $pdo->prepare("SELECT id, allow_comments FROM snap_images WHERE id = ? LIMIT 1");
    $post_stmt->execute([$post_id]);
    $post_row = $post_stmt->fetch();
    $key_is_image = (bool)$post_row;

    if (!$post_row) {
        $post_stmt = $pdo->prepare("SELECT id, allow_comments FROM snap_posts WHERE id = ? LIMIT 1");
        $post_stmt->execute([$post_id]);
        $post_row = $post_stmt->fetch();
    }
}

if (!$post_row) {
    http_response_code(404);
    echo json_encode(['error' => 'post_not_found']);
    exit;
}

if ((int)$post_row['allow_comments'] !== 1) {
    http_response_code(403);
    echo json_encode(['error' => 'comments_off_for_post']);
    exit;
}

// --- RATE LIMIT (IP-based for both guests and accounts) ---
if (!community_rate_limit('comments')) {
    http_response_code(429);
    echo json_encode(['error' => 'rate_limited', 'message' => 'Too many comments. Slow down.']);
    exit;
}

// --- KEYWORD CHECK ---
// Check for banned keywords/phrases. If 'reject' severity, silent rejection.
// If 'flag' severity, store comment but flag for review.
$keyword_result = check_keywords($pdo, $comment_text);
if ($keyword_result['matched'] && $keyword_result['severity'] === 'reject') {
    // Hard rejection: return fake success so submitter doesn't know they're blocked
    echo json_encode([
        'comment_id'   => rand(10000, 99999),
        'is_guest'     => $is_guest,
        'guest_name'   => $guest_name,
        'username'     => $user['username'] ?? null,
        'display_name' => $guest_name ?? ($user['display_name'] ?? ($user['username'] ?? null)),
        'avatar_url'   => $user['avatar_url'] ?? null,
        'comment_text' => $comment_text,
        'created_at'   => date('Y-m-d H:i:s'),
        'date_label'   => date('Y-m-d'),
    ] + $post_comment_count(1));
    exit;
}

// --- BAN CHECK ---
// Collect fingerprint hash from payload (injected by ss-engine-fingerprint.js).
$fp_hash = preg_match('/^[0-9a-f]{64}$/', $_POST['fp_hash'] ?? '')
           ? $_POST['fp_hash'] : '';

$check_email = $guest_email ?? ($user['email'] ?? '');

// Silent rejection: banned submissions get a valid-looking success response
// so the submitter doesn't know they've been blocked and won't probe further.
if (is_banned($pdo, $fp_hash, $_SERVER['REMOTE_ADDR'] ?? '', $check_email)) {
    // Return a plausible-looking fake comment ID so the JS renders normally
    echo json_encode([
        'comment_id'   => rand(10000, 99999),
        'is_guest'     => $is_guest,
        'guest_name'   => $guest_name,
        'username'     => $user['username'] ?? null,
        'display_name' => $guest_name ?? ($user['display_name'] ?? ($user['username'] ?? null)),
        'avatar_url'   => $user['avatar_url'] ?? null,
        'comment_text' => $comment_text,
        'created_at'   => date('Y-m-d H:i:s'),
        'date_label'   => date('Y-m-d'),
    ] + $post_comment_count(1));
    exit;
}

// --- INSERT ---
$ip = $_SERVER['REMOTE_ADDR'] ?? null;

if ($is_guest) {
    $pdo->prepare("
        INSERT INTO {$comment_table} (post_id, user_id, comment_text, guest_name, guest_email, ip, fp_hash)
        VALUES (?, NULL, ?, ?, ?, ?, ?)
    ")->execute([$post_id, $comment_text, $guest_name, $guest_email, $ip, $fp_hash ?: null]);
} else {
    $pdo->prepare("
        INSERT INTO {$comment_table} (post_id, user_id, comment_text, ip, fp_hash)
        VALUES (?, ?, ?, ?, ?)
    ")->execute([$post_id, (int)$user['id'], $comment_text, $ip, $fp_hash ?: null]);
}

$comment_id = (int)$pdo->lastInsertId();
$created_at = date('Y-m-d H:i:s');

// --- FEDERATE OUT (0.7.708D) ---
// The public form writes to snap_community_comments; the fediverse only ever
// spoke snap_comments (sv_federate_comment). So a comment typed on the blog
// never left the blog. Mirror it into snap_comments as an approved LOCAL row
// (the same shape SMACK YOUR MOUTH's owner-reply uses) and fan it out through
// the existing pipe. The mirror is ap_source='local', so the thread renderer
// (which merges only ap_source='fediverse') never shows it twice.
if ($comment_id > 0 && ($settings['fediverse_enabled'] ?? '0') === '1'
    && is_file(__DIR__ . '/core/fediverse.php')) {
    try {
        // Resolve the image the comment sits on: image-keyed = the key itself;
        // post-keyed = the post's first image (longform without images: post_id only).
        $fed_img  = null;
        $fed_post = null;
        if ($is_post) {
            $fed_post = $post_id;
        } elseif ($key_is_image) {
            $fed_img = (int)$post_id;
        } else {
            $fed_post = (int)$post_id;
            $fi = $pdo->prepare("SELECT id FROM snap_images WHERE post_id = ? ORDER BY id ASC LIMIT 1");
            $fi->execute([$fed_post]);
            $fed_img = (int)$fi->fetchColumn() ?: null;
        }
        $fed_author = $is_guest
            ? (string)$guest_name
            : (string)(($user['display_name'] ?? '') ?: ($user['username'] ?? 'Someone'));
        $mir = $pdo->prepare(
            "INSERT INTO snap_comments
                (img_id, post_id, comment_author, comment_text, comment_date, is_approved, ap_source)
             VALUES (?, ?, ?, ?, NOW(), 1, 'local')");
        $mir->execute([$fed_img, $fed_post, $fed_author, $comment_text]);
        $mirror_id = (int)$pdo->lastInsertId();
        if ($mirror_id > 0) {
            require_once __DIR__ . '/core/fediverse.php';
            try { sv_federate_comment($pdo, $mirror_id, $settings); }
            catch (\Throwable $e) { /* federation non-fatal */ }
        }
    } catch (\Throwable $e) { /* mirror non-fatal: the community comment already saved */ }
}

// --- SEMANTIC ANALYSIS STORAGE ---
// Store comment text and TF-IDF vector for semantic duplicate detection
if ($comment_id && $fp_hash) {
    store_comment_text($pdo, $comment_id, $fp_hash, $comment_text, $is_post);
}

if ($is_guest) {
    echo json_encode([
        'comment_id'   => $comment_id,
        'is_guest'     => true,
        'guest_name'   => $guest_name,
        'username'     => null,
        'display_name' => $guest_name,
        'avatar_url'   => null,
        'comment_text' => $comment_text,
        'created_at'   => $created_at,
        'date_label'   => date('Y-m-d', strtotime($created_at)),
    ] + $post_comment_count());
} else {
    echo json_encode([
        'comment_id'   => $comment_id,
        'is_guest'     => false,
        'guest_name'   => null,
        'username'     => $user['username'],
        'display_name' => $user['display_name'] ?: $user['username'],
        'avatar_url'   => $user['avatar_url'],
        'comment_text' => $comment_text,
        'created_at'   => $created_at,
        'date_label'   => date('Y-m-d', strtotime($created_at)),
    ] + $post_comment_count());
}
// ===== SNAPSMACK EOF =====
