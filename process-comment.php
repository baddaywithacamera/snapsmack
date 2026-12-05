<?php
/**
 * SNAPSMACK - Comment submission handler
 *
 * Processes incoming comment submissions, verifies global and per-image permissions,
 * applies optional spam filtering, checks the ban list, and stores comments for moderation.
 */

/**
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 * Missing or different = truncated/corrupted. Restore before saving.
 */


error_reporting(E_ALL);
ini_set('display_errors', 0);
ini_set('log_errors', 1);

// --- DEPENDENCY LOADING ---
// Establish absolute paths to ensure reliable inclusion regardless of calling context
$db_path = __DIR__ . '/core/db.php';
$spam_path = __DIR__ . '/core/spam-check.php';

if (!file_exists($db_path)) {
    die("FATAL ERROR: System cannot find DB connection at: " . $db_path);
}

require_once $db_path;
require_once __DIR__ . '/core/ban-check.php';
require_once __DIR__ . '/core/semantic-analysis.php';
require_once __DIR__ . '/core/keyword-check.php';

if (file_exists($spam_path)) {
    require_once $spam_path;
}

// --- WHERE IT CAME FROM (SS-1635) ---
// A comment is anonymous by design, so there is no identity to impersonate and
// that is NOT the finding. The finding is the ADDRESS: a cross-site submission
// is made by a READER'S browser, so the ban list was checked against that
// reader and the stored row carried their address. A banned submitter could
// route past the ban list through readers who are not banned, and an operator
// who later banned that address banned an innocent reader.
//
// A TOKEN CANNOT CLOSE THIS FOR GUESTS. csrf_ok_public() compares against the
// session, and most commenters have none; a token not tied to the reader can be
// fetched by the other site's server and replayed; tying one to every guest
// means a session on every public page, which breaks the shared page cache.
// So the guard is where the request came from, which a reader's browser states
// and another site cannot forge (snapsmack_request_is_same_origin(), the shared
// form of the logout check). Approved by the PM, room 12826.
//
// BEFORE THE RATE LIMIT, deliberately: a flood sent through readers' browsers
// must not use up those readers' own allowance before it is refused.
require_once __DIR__ . '/core/csrf.php';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !snapsmack_request_is_same_origin()) {
    http_response_code(403);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['success' => false, 'error' => 'Comments can only be sent from this site.']);
    exit;
}

// --- RATE LIMIT (SS-1635, second half) ---
// A SEPARATE DEFECT IN THE SAME FILE, and it needs no token to fix. This
// endpoint had NO rate limit of any kind, while process-community-comment.php
// beside it has had one all along. A submitter can flood the moderation queue
// directly, without involving anybody else's browser, so the token above does
// nothing about it.
//
// REUSING community_rate_limit() rather than writing a second limiter: same
// table, same hourly window, same trusted-client-ip resolution. A second
// implementation of a limit is how one of them ends up with a different idea
// of what an hour is.
//
// ITS OWN ACTION NAME, deliberately. Sharing the 'comments' bucket with the
// community endpoint would mean a flood of one throttled the other, and the
// two have different audiences. community_setting() falls back to 10 when the
// row is absent, so this needs no migration to start working.
require_once __DIR__ . '/core/community-session.php';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !community_rate_limit('image_comments')) {
    http_response_code(429);
    die('Too many comments from this address. Try again later.');
}

// --- REQUEST HANDLER ---
// Only process POST submissions. Block direct access.
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    // --- INPUT PARSING ---
    $img_id  = (int)($_POST['img_id'] ?? 0);
    $author  = trim($_POST['author'] ?? 'Anonymous');
    $email   = trim($_POST['email'] ?? '');
    $text    = trim($_POST['comment_text'] ?? '');
    $ip      = $_SERVER['REMOTE_ADDR'];
    $fp_hash = preg_match('/^[0-9a-f]{64}$/', $_POST['fp_hash'] ?? '')
               ? $_POST['fp_hash'] : '';

    // Validation: Image ID and comment text are required
    if ($img_id === 0 || empty($text)) {
        die("VALIDATION ERROR: Image ID or Message is missing.");
    }

    try {
        // --- PERMISSION CHECKS ---
        // Load global setting to check if comments are enabled sitewide
        $settings = $pdo->query("SELECT setting_key, setting_val FROM snap_settings")->fetchAll(PDO::FETCH_KEY_PAIR);
        $global_on = (($settings['global_comments_enabled'] ?? '1') == '1');

        // Check the specific image record to verify per-post comment permission
        $lockStmt = $pdo->prepare("SELECT allow_comments, img_slug FROM snap_images WHERE id = ?");
        $lockStmt->execute([$img_id]);
        $img_data = $lockStmt->fetch(PDO::FETCH_ASSOC);

        $post_on = (($img_data['allow_comments'] ?? '1') == '1');
        $slug = $img_data['img_slug'] ?? '';

        // Reject submission if either global or post-level comments are disabled
        if (!$global_on || !$post_on) {
            header("HTTP/1.1 403 Forbidden");
            die("SIGNAL REJECTED: Comments are disabled for this frequency.");
        }

        // --- KEYWORD CHECK ---
        // Check for banned keywords/phrases. If 'reject' severity, silent rejection.
        // If 'flag' severity, store comment but flag for review.
        $keyword_result = check_keywords($pdo, $text);
        $keyword_flagged = false;
        if ($keyword_result['matched'] && $keyword_result['severity'] === 'reject') {
            // Hard rejection: silently discard
            $target = "/index.php" . ($slug ? "/" . $slug : "");
            header("Location: " . $target . "?status=received");
            exit;
        } elseif ($keyword_result['matched']) {
            // Flag for review but continue with insertion
            $keyword_flagged = true;
        }

        // --- BAN CHECK ---
        // Silent rejection: banned submissions appear to succeed but are discarded.
        // The submitter sees the normal redirect; nothing is stored.
        if (is_banned($pdo, $fp_hash, $ip, $email)) {
            $target = "/index.php" . ($slug ? "/" . $slug : "");
            header("Location: " . $target . "?status=received");
            exit;
        }

        // --- SPAM FILTERING ---
        // Optional Akismet check. If flagged, currently allows storage for manual review.
        if (function_exists('is_spam')) {
            if (is_spam($author, $email, $text, $pdo)) {
                // Spam flagged but not hard-blocked. Stored for moderation.
            }
        }

        // --- DATABASE INSERTION ---
        // Store comment with is_approved = 0 for moderation queue
        $stmt = $pdo->prepare("INSERT INTO snap_comments (img_id, comment_author, comment_email, comment_text, comment_ip, fp_hash) VALUES (?, ?, ?, ?, ?, ?)");
        $stmt->execute([$img_id, $author, $email, $text, $ip, $fp_hash ?: null]);
        $comment_id = $pdo->lastInsertId();

        // --- SEMANTIC ANALYSIS STORAGE ---
        // Store comment text and TF-IDF vector for semantic duplicate detection
        if ($comment_id && $fp_hash) {
            store_comment_text($pdo, (int)$comment_id, $fp_hash, $text);
        }

        // --- REDIRECT ---
        // Send user back to the post with success status
        $target = "/index.php" . ($slug ? "/" . $slug : "");
        header("Location: " . $target . "?status=received");
        exit;

    } catch (PDOException $e) {
        error_log('process-comment DATABASE ERROR: ' . $e->getMessage());
        http_response_code(500);
        die('Sorry — your comment could not be saved right now. Please try again shortly.');
    }
} else {
    die("FORBIDDEN: Direct access to this frequency is not permitted.");
}
// ===== SNAPSMACK EOF =====
