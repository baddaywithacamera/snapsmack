<?php
/**
 * SNAPSMACK - Community Forum
 *
 * Forum client for the SnapSmack admin community. Connects to the hub API on
 * snapsmack.ca (or a self-hosted fork) via REST. Access is restricted to
 * install administrators. Auto-registers the install on first visit.
 */

/**
 * SNAPSMACK_EOF_HEADER
 *     <?php // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 * Missing or different = truncated/corrupted. Restore before saving.
 */


require_once 'core/auth-smack.php';
require_once 'core/forum-post-body.php';

// Load settings before any output — needed for API calls and registration.
if (!isset($settings)) {
    $settings = $pdo->query("SELECT setting_key, setting_val FROM snap_settings")->fetchAll(PDO::FETCH_KEY_PAIR);
}

// ── Constants ─────────────────────────────────────────────────────────────────
// Forum URL is hardcoded to the official SnapSmack hub. Not configurable.
// Forks can change this constant; end users cannot.
$forum_api_url = 'https://snapsmack.ca/api/forum';
$forum_api_key = $settings['forum_api_key'] ?? '';
// SS-1510: THIS PANEL NO LONGER HOLDS THE FORUM'S GOD KEY. It used to ask the
// owner to paste FORUM_MOD_KEY in, and stored it in plaintext in snap_settings
// -- the one secret that outranks every admin on the whole forum, sitting in
// the settings table of every site that wanted to manage a board.
//
// It does not need it. POST /categories already accepts an admin INSTALL
// (is_install_admin, role >= 3), and GET /me already reports whether this
// install is one. So the panel acts as itself, with the key it registered
// with, and every board it creates is attributable to this domain.
//
// $forum_can_admin replaces $forum_mod_key as the gate on the board controls.
// Any value left in snap_settings from before is ignored here and removed by
// tools/forum-cli/drop-forum-mod-key.php.
$forum_can_admin = false;
$forum_enabled = ($settings['forum_enabled'] ?? '1') === '1';

// ── API Helper ────────────────────────────────────────────────────────────────
/**
 * Call the forum REST API.
 * Returns the decoded JSON response plus:
 *   _code  — HTTP status code (0 on connection failure)
 *   _error — true when _code >= 400 or cURL failed
 */
function forum_api(string $method, string $endpoint, array $body = [], string $key = ''): array {
    global $forum_api_url;
    $url = $forum_api_url . '/' . ltrim($endpoint, '/');
    $ch  = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 10,
        CURLOPT_CUSTOMREQUEST  => strtoupper($method),
        CURLOPT_HTTPHEADER     => [
            'Content-Type: application/json',
            'Authorization: Bearer ' . $key,
        ],
        CURLOPT_SSL_VERIFYPEER => true,
    ]);
    if (!empty($body)) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));
    }
    $raw  = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err  = curl_error($ch);

    if ($err || $raw === false) {
        return ['_error' => true, '_code' => 0, '_message' => 'Could not reach the forum server. (' . $err . ')'];
    }
    $data           = json_decode($raw, true) ?? [];
    $data['_code']  = $code;
    $data['_error'] = $code >= 400;
    return $data;
}

/**
 * Upload one image to an attachment endpoint as multipart/form-data.
 * forum_api() is JSON-only, so image posts need their own multipart call.
 */
function forum_upload_image(string $endpoint, string $tmp_path, string $filename, string $mime, string $key): array {
    global $forum_api_url;
    $url   = $forum_api_url . '/' . ltrim($endpoint, '/');
    $cfile = new CURLFile($tmp_path, $mime ?: 'application/octet-stream', $filename ?: 'image');
    $ch    = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 30,
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => ['image' => $cfile],
        CURLOPT_HTTPHEADER     => ['Authorization: Bearer ' . $key],
        CURLOPT_SSL_VERIFYPEER => true,
    ]);
    $raw  = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err  = curl_error($ch);

    if ($err || $raw === false) {
        return ['_error' => true, '_code' => 0, 'message' => 'Upload connection failed. (' . $err . ')'];
    }
    $data           = json_decode($raw, true) ?? [];
    $data['_code']  = $code;
    $data['_error'] = $code >= 400;
    return $data;
}

/**
 * Upload any images picked on a compose form to a freshly-created thread/reply.
 * Best-effort: the post already exists, so a failed image is a warning, not a
 * lost post. Returns [uploaded_count, failed_count].
 */
function forum_upload_attachments(string $target_type, int $target_id, string $key): array {
    if (empty($_FILES['images']) || !is_array($_FILES['images']['tmp_name'] ?? null)) return [0, 0];
    $endpoint = ($target_type === 'thread' ? "threads/{$target_id}" : "replies/{$target_id}") . '/attachments';
    $ok = 0; $fail = 0;
    foreach ($_FILES['images']['tmp_name'] as $i => $tmp) {
        $err = $_FILES['images']['error'][$i] ?? UPLOAD_ERR_NO_FILE;
        if ($err === UPLOAD_ERR_NO_FILE) continue;                 // empty slot — user picked fewer
        if ($err !== UPLOAD_ERR_OK || !is_uploaded_file($tmp)) { $fail++; continue; }
        $res = forum_upload_image(
            $endpoint,
            $tmp,
            (string)($_FILES['images']['name'][$i] ?? 'image'),
            (string)($_FILES['images']['type'][$i] ?? ''),
            $key
        );
        $res['_error'] ? $fail++ : $ok++;
    }
    return [$ok, $fail];
}

/**
 * Generate a two-letter avatar initial from a display name.
 */
function forum_initials(string $name): string {
    $parts = preg_split('/[\s\-_.]+/', trim($name));
    if (count($parts) >= 2) {
        return strtoupper(mb_substr($parts[0], 0, 1) . mb_substr($parts[1], 0, 1));
    }
    return strtoupper(mb_substr($name, 0, 2));
}

/**
 * Deterministic avatar colour from a display name.  Returns an HSL hue so we
 * can keep saturation / lightness consistent across the dark theme.
 */
function forum_avatar_hue(string $name): int {
    return crc32($name) % 360;
}

/**
 * Render an avatar element: the blog's own avatar, or its initials.
 *
 * $avatar_url is the address the posting blog reported for itself, which the
 * forum server only accepts as https on that blog's own domain. When a blog
 * has not set one, the initials circle stands in.
 *
 * This used to ask Google for a favicon instead:
 *
 *     https://www.google.com/s2/favicons?domain=<blog>&sz=64
 *
 * which meant every person reading the forum told Google their IP address and
 * which blogs appeared in the thread they were reading, once per avatar on the
 * page. For a product sold on being self-hosted and free of third-party
 * tracking -- on sites whose own privacy notice promises "no cross-site
 * tracking, no third-party analytics" -- that was the wrong request to make on
 * a reader's behalf. Nothing here now leaves the reader's own network except
 * the image on the blog being shown.
 *
 * $size: 'sm' | '' | 'lg'
 */
function forum_avatar(string $name, string $domain = '', string $size = '',
                      string $avatar_url = ''): string {
    $hue      = forum_avatar_hue($name);
    $initials = htmlspecialchars(forum_initials($name));
    $cls      = 'forum-avatar' . ($size ? " forum-avatar--{$size}" : '');
    $bg       = "background:hsl({$hue},55%,45%);";

    $avatar_url = trim($avatar_url);
    if ($avatar_url !== '' && stripos($avatar_url, 'https://') === 0) {
        // The initials sit underneath and show through if the image fails,
        // so a blog that moves or deletes its avatar degrades to a letter
        // rather than to a broken-image icon.
        return '<div class="' . $cls . '" style="' . $bg . '">'
             . '<img src="' . htmlspecialchars($avatar_url) . '" '
             . 'alt="" loading="lazy" referrerpolicy="no-referrer" '
             . 'class="forum-avatar-image" '
             . 'onerror="this.remove();">'
             . '<span class="forum-avatar__fallback">' . $initials . '</span>'
             . '</div>';
    }

    return '<div class="' . $cls . '" style="' . $bg . '">' . $initials . '</div>';
}

/**
 * The "MOD" marker that follows an author's name, or ''.
 *
 * The forum sends author_role (0 user, 1 power, 2 moderator, 3 admin) and
 * mirrors it in author_is_moderator. Read the role where it is present and
 * fall back to the flag, so a site talking to a forum server that has not
 * taken this change yet shows a plain name instead of failing.
 */
function forum_mod_badge(array $row): string {
    $role = $row['author_role'] ?? null;
    $is_mod = $role !== null ? (int)$role >= 2 : !empty($row['author_is_moderator']);
    if (!$is_mod) return '';
    return '<span class="forum-badge forum-badge--mod" title="Moderator">MOD</span>';
}

/**
 * Human-friendly relative timestamp ("3 h ago", "yesterday", "Mar 4").
 */
function forum_ago(string $datetime): string {
    $ts   = strtotime($datetime);
    $diff = time() - $ts;
    if ($diff < 60)    return 'just now';
    if ($diff < 3600)  return floor($diff / 60) . 'm ago';
    if ($diff < 86400) return floor($diff / 3600) . 'h ago';
    if ($diff < 172800) return 'yesterday';
    if ($diff < 604800) return floor($diff / 86400) . 'd ago';
    return date('M j', $ts);
}

/**
 * This blog's own avatar, as an absolute URL, or '' if it has none.
 *
 * The forum shows the blog's real avatar beside its posts, so it needs the
 * address of the same image the blog already uses everywhere else. That is a
 * solved problem: sv_avatar() applies the active skin's overlay (the setting
 * is stored per-skin as "<skin>__skin_avatar"), checks the file is actually on
 * disk, and returns an absolute URL. Reuse it rather than resolve it a second
 * way here, which is how the two would drift.
 */
function forum_our_avatar_url(array $settings): string {
    // Resolved once per request: the identity sync asks for it on every page
    // load to spot a change, and the reply composer asks again to draw the
    // avatar beside the box. Both want the same answer.
    static $resolved = null;
    if ($resolved !== null) return $resolved;
    if (!function_exists('sv_avatar')) {
        // The usual way an admin page reaches these helpers; smack-comments,
        // smack-directory and smack-dms all pull the same file in.
        @require_once __DIR__ . '/core/fediverse.php';
    }
    if (!function_exists('sv_avatar')) return $resolved = '';
    $icon = sv_avatar($settings);
    return $resolved = (is_array($icon) ? (string)($icon['url'] ?? '') : '');
}

// ── Auto-Registration ─────────────────────────────────────────────────────────
// On first visit (no stored API key), register this install and persist the key.
$reg_error = '';
if ($forum_enabled && $forum_api_key === '') {
    $domain       = preg_replace('/^https?:\/\//i', '', rtrim($settings['site_url'] ?? '', '/'));
    $domain       = rtrim($domain, '/');
    $display_name = $settings['site_name'] ?? $domain;
    $ss_version   = defined('SNAPSMACK_VERSION_SHORT') ? SNAPSMACK_VERSION_SHORT : '0.7';

    $reg = forum_api('POST', 'register', [
        'domain'       => $domain,
        'display_name' => $display_name,
        'ss_version'   => $ss_version,
        'avatar_url'   => forum_our_avatar_url($settings),
    ]);

    if (!$reg['_error'] && !empty($reg['api_key'])) {
        $new_key = $reg['api_key'];
        $pdo->prepare(
            "INSERT INTO snap_settings (setting_key, setting_val) VALUES ('forum_api_key', ?)
             ON DUPLICATE KEY UPDATE setting_val = ?"
        )->execute([$new_key, $new_key]);
        $forum_api_key = $new_key;
        $settings['forum_api_key'] = $new_key;
    } else {
        $reg_error = $reg['message'] ?? $reg['_message'] ?? 'Registration failed. Check that the forum server is reachable.';
    }
}

// ── What am I on the forum? (SS-1510) ────────────────────────────────────────
// The forum already answers this: GET /me reports the caller's role and, in
// can.administer, whether this install may create and manage boards. Asking is
// the whole replacement for storing the God key — the panel shows board
// controls because the server says this install is an admin, not because
// somebody pasted a secret into the settings table.
//
// A failed or offline call leaves $forum_can_admin false. Hiding a button we
// are not sure about is the safe way to be wrong: the API refuses the action
// regardless, so the worst case is a control that is missing rather than one
// that appears to work and does not.
if ($forum_enabled && $forum_api_key !== '') {
    $me = forum_api('GET', 'me', [], $forum_api_key);
    if (empty($me['_error'])) {
        $forum_can_admin = !empty($me['can']['administer']);
    }
}

// ── Identity Sync ─────────────────────────────────────────────────────────────
// If the site name or the blog avatar has changed since registration, push the
// update to the forum server via PATCH /installs/me. Both are compared against
// the last-synced value stored in snap_settings ('forum_display_name',
// 'forum_avatar_url') so an unchanged identity costs no API call on page load.
if ($forum_enabled && $forum_api_key !== '') {
    $current_name   = $settings['site_name']          ?? '';
    $synced_name    = $settings['forum_display_name'] ?? '';
    $current_avatar = forum_our_avatar_url($settings);
    $synced_avatar  = $settings['forum_avatar_url']   ?? '';

    $name_moved   = $current_name !== '' && $current_name !== $synced_name;
    $avatar_moved = $current_avatar !== $synced_avatar;

    if ($name_moved || $avatar_moved) {
        // Send both every time either moves. The forum stores one identity for
        // this blog, and a half-sent one is how the name and the face end up
        // describing different versions of the site.
        $payload = ['avatar_url' => $current_avatar];
        if ($current_name !== '') $payload['display_name'] = $current_name;
        $patch = forum_api('PATCH', 'installs/me', $payload, $forum_api_key);
        if (!$patch['_error']) {
            $remember = $pdo->prepare(
                "INSERT INTO snap_settings (setting_key, setting_val) VALUES (?, ?)
                 ON DUPLICATE KEY UPDATE setting_val = VALUES(setting_val)"
            );
            $remember->execute(['forum_display_name', $current_name]);
            $remember->execute(['forum_avatar_url', $current_avatar]);
            $settings['forum_display_name'] = $current_name;
            $settings['forum_avatar_url']   = $current_avatar;
        }
    }
}

// ── POST Action Handlers ──────────────────────────────────────────────────────
// All mutations are processed before HTML output so we can redirect cleanly.
$action = $_POST['action'] ?? '';
$msg    = '';

// ── BREACH FORUM RE-AUTH (spec #2) ──────────────────────────────────────────
// SS installs ship with default forum write access. While a SMACKBACK breach is
// active, that default is revoked: posting requires a step-up re-auth (password
// + TOTP when enrolled) which grants a rolling 15-minute posting window. This
// stops an attacker who has breached an install from weaponising the forum.
require_once 'core/reauth.php';
$forum_breach_lock = ($settings['smackback_enabled'] ?? '0') === '1'
                  && ($settings['smackback_status'] ?? 'clean') === 'breach';

if ($forum_breach_lock && $action === 'forum-reauth') {
    $re = reauth_verify($pdo, $_POST['reauth_password'] ?? '', $_POST['reauth_totp'] ?? '');
    if ($re['ok']) {
        reauth_grant_window('forum', 15);
        $msg = 'Identity confirmed — you can post for the next 15 minutes.';
    } else {
        $msg = 'Re-auth failed: ' . $re['error'];
    }
    $action = ''; // never fall through to a write on the reauth submit
}

$forum_can_post = !$forum_breach_lock || reauth_window_active('forum');

// Block forum writes during a breach when no re-auth window is open.
if ($forum_breach_lock && !$forum_can_post && in_array($action, ['post-thread', 'post-reply'], true)) {
    $msg    = 'SMACKBACK breach active — confirm your identity below to post (15-minute window).';
    $action = '';
}

if ($action === 'post-thread' && $forum_enabled && $forum_api_key) {
    $cat_id = (int)($_POST['category_id'] ?? 0);
    $title  = trim($_POST['title']        ?? '');
    $body   = trim($_POST['body']         ?? '');

    if ($cat_id && $title !== '' && $body !== '') {
        $res = forum_api('POST', 'threads', [
            'category_id' => $cat_id,
            'title'       => $title,
            'body'        => $body,
        ], $forum_api_key);
        if (!$res['_error']) {
            $tid = (int)$res['thread_id'];
            [$img_ok, $img_fail] = forum_upload_attachments('thread', $tid, $forum_api_key);
            header('Location: smack-forum.php?view=thread&id=' . $tid . '&posted=1'
                   . ($img_fail ? '&imgfail=' . $img_fail : ''));
            exit;
        }
        $msg = 'Error: ' . ($res['message'] ?? 'Could not post thread.');
    } else {
        $msg = 'Board, title, and body are all required.';
    }
}

if ($action === 'post-reply' && $forum_enabled && $forum_api_key) {
    $thread_id = (int)($_POST['thread_id'] ?? 0);
    $body      = trim($_POST['body']       ?? '');

    if ($thread_id && $body !== '') {
        $res = forum_api('POST', "threads/{$thread_id}/replies", ['body' => $body], $forum_api_key);
        if (!$res['_error']) {
            $rid = (int)($res['reply_id'] ?? 0);
            [$img_ok, $img_fail] = $rid ? forum_upload_attachments('reply', $rid, $forum_api_key) : [0, 0];
            header("Location: smack-forum.php?view=thread&id={$thread_id}&replied=1"
                   . ($img_fail ? '&imgfail=' . $img_fail : ''));
            exit;
        }
        $msg = 'Error: ' . ($res['message'] ?? 'Could not post reply.');
    } else {
        $msg = 'Reply body is required.';
    }
}

if ($action === 'pin-thread' && $forum_enabled && $forum_api_key) {
    $thread_id = (int)($_POST['thread_id'] ?? 0);
    $pin_val   = (int)($_POST['pin_value'] ?? 0);
    if ($thread_id) {
        forum_api('PATCH', "threads/{$thread_id}", ['is_pinned' => (bool)$pin_val], $forum_api_key);
    }
    header("Location: smack-forum.php?view=thread&id={$thread_id}");
    exit;
}

if ($action === 'lock-thread' && $forum_enabled && $forum_api_key) {
    $thread_id = (int)($_POST['thread_id'] ?? 0);
    $lock_val  = (int)($_POST['lock_value'] ?? 0);
    if ($thread_id) {
        forum_api('PATCH', "threads/{$thread_id}", ['is_locked' => (bool)$lock_val], $forum_api_key);
    }
    header("Location: smack-forum.php?view=thread&id={$thread_id}");
    exit;
}

if ($action === 'delete-thread' && $forum_enabled && $forum_api_key) {
    $thread_id  = (int)($_POST['thread_id']  ?? 0);
    $return_cat = (int)($_POST['return_cat'] ?? 0);
    if ($thread_id) {
        forum_api('DELETE', "threads/{$thread_id}", [], $forum_api_key);
    }
    $dest = $return_cat ? "smack-forum.php?view=threads&cat={$return_cat}" : 'smack-forum.php';
    header("Location: {$dest}");
    exit;
}

if ($action === 'delete-reply' && $forum_enabled && $forum_api_key) {
    $reply_id  = (int)($_POST['reply_id']  ?? 0);
    $thread_id = (int)($_POST['thread_id'] ?? 0);
    if ($reply_id) {
        forum_api('DELETE', "replies/{$reply_id}", [], $forum_api_key);
    }
    header("Location: smack-forum.php?view=thread&id={$thread_id}");
    exit;
}

if ($action === 'add-category' && $forum_api_key !== '') {
    $cat_name = trim($_POST['cat_name']        ?? '');
    $cat_slug = trim($_POST['cat_slug']        ?? '');
    $cat_desc = trim($_POST['cat_description'] ?? '');
    $cat_sort = (int)($_POST['cat_sort']       ?? 0);

    if ($cat_name !== '') {
        $res = forum_api('POST', 'categories', [
            'name'        => $cat_name,
            'slug'        => $cat_slug,
            'description' => $cat_desc,
            'sort_order'  => $cat_sort,
        ], $forum_api_key);
        if (!$res['_error']) {
            header('Location: smack-forum.php?board_added=1');
            exit;
        }
        $msg = 'Error: ' . ($res['message'] ?? 'Could not create board.');
    } else {
        $msg = 'Board name is required.';
    }
}

// ── View Routing ──────────────────────────────────────────────────────────────
$view           = $_GET['view']           ?? 'categories';
$cat_id         = (int)($_GET['cat']      ?? 0);
$thread_id      = (int)($_GET['id']       ?? 0);
$page           = max(1, (int)($_GET['page'] ?? 1));
$search_query   = trim((string)($_GET['q'] ?? ''));
$new_thread_cat = (int)($_GET['new_thread_cat'] ?? $cat_id);

$api_data   = [];
$api_error  = '';
$is_mod     = false;

if ($forum_enabled && $forum_api_key) {
    if ($view === 'categories') {
        $api_data  = forum_api('GET', 'categories', [], $forum_api_key);
        if ($api_data['_error']) $api_error = $api_data['message'] ?? $api_data['_message'] ?? 'Could not load categories.';
    } elseif ($view === 'threads') {
        $api_data  = forum_api('GET', "threads?cat={$cat_id}&page={$page}", [], $forum_api_key);
        if ($api_data['_error']) $api_error = $api_data['message'] ?? $api_data['_message'] ?? 'Could not load threads.';
        $is_mod = !empty($api_data['caller_is_mod']);
    } elseif ($view === 'thread') {
        $api_data  = forum_api('GET', "threads/{$thread_id}", [], $forum_api_key);
        if ($api_data['_error']) $api_error = $api_data['message'] ?? $api_data['_message'] ?? 'Thread not found.';
        $is_mod = !empty($api_data['caller_is_mod']);
    } elseif ($view === 'search' && $search_query !== '') {
        $search_endpoint = 'search?q=' . rawurlencode($search_query) . '&page=' . $page;
        if ($cat_id > 0) {
            $search_endpoint .= '&cat=' . $cat_id;
        }
        $api_data  = forum_api('GET', $search_endpoint, [], $forum_api_key);
        if ($api_data['_error']) $api_error = $api_data['message'] ?? $api_data['_message'] ?? 'Could not search threads.';
        $is_mod = !empty($api_data['caller_is_mod']);
    }
    // new-thread fetches categories inline below
}

// Board accent colours.
//
// Keyed on the board's slug, not its position. Position was the whole rule
// before, so hiding a board or giving one a new sort_order silently recoloured
// every board below it — people learn "the green one" and it stops being the
// green one. A slug is stable for the life of the board.
//
// $cat_accents stays as the fallback for a board Sean adds later: it still
// gets a colour, just not a chosen one.
$cat_accents = ['#888888','#e2b714','#39FF14','#00bcd4','#ab47bc','#ff7043','#26a69a','#5c6bc0'];
$cat_accent_by_slug = [
    'getting-started'  => '#888888',  // grey  — the quiet one you start at
    'skins'            => '#e2b714',  // amber
    'bug-reports'      => '#39FF14',  // Midnight Lime
    'feature-requests' => '#00bcd4',  // cyan
    'show-and-tell'    => '#ab47bc',  // purple
    'the-lounge'       => '#ff7043',  // warm orange — the one room that is off duty
];

$current_page = 'smack-forum.php';
require 'core/admin-header.php';
require 'core/sidebar.php';
?>

<div class="main">
  <div class="header-row">
    <h2>COMMUNITY FORUM</h2>
  </div>

  <?php if ($forum_breach_lock): ?>
  <div class="box forum-lockdown-banner">
    <div class="forum-lockdown-inner">
      <strong class="forum-lockdown-title">&#9888; BREACH LOCKDOWN</strong>
      <p class="dim forum-lockdown-copy">
        File tampering detected on this install. Forum posting is locked.
        <?php if (reauth_window_active('forum')): ?>
          Your posting window is open for a few more minutes.
        <?php else: ?>
          Confirm your identity to post for the next 15 minutes.
        <?php endif; ?>
      </p>
      <?php if (!reauth_window_active('forum')): ?>
      <form method="post" class="forum-reauth-form">
        <?php if (function_exists('csrf_field')) csrf_field(); ?>
        <input type="hidden" name="action" value="forum-reauth">
        <div class="lens-input-wrapper m-0">
          <label>PASSWORD</label>
          <input type="password" name="reauth_password" autocomplete="current-password" required>
        </div>
        <div class="lens-input-wrapper m-0">
          <label>2FA CODE <span class="dim forum-reauth-hint">(if enrolled)</span></label>
          <input type="text" name="reauth_totp" inputmode="numeric" autocomplete="one-time-code" maxlength="10" placeholder="000000">
        </div>
        <button type="submit" class="btn-smack">CONFIRM IDENTITY</button>
      </form>
      <?php endif; ?>
    </div>
  </div>
  <?php endif; ?>

  <div class="dash-grid">

    <?php if (!$forum_enabled): ?>
    <!-- ── DISABLED ──────────────────────────────────────────────────── -->
    <div class="box grid-span-full">
      <div class="box-header"><span class="box-title">COMMUNITY FORUM</span></div>
      <div class="box-body forum-empty">
        <strong>Forum Disabled</strong>
        <p>Enable it under <a href="smack-settings.php">Configuration &rarr; Architecture &amp; Interaction</a>.</p>
      </div>
    </div>

    <?php elseif ($reg_error): ?>
    <!-- ── REGISTRATION FAILED ───────────────────────────────────────── -->
    <div class="box grid-span-full">
      <div class="box-header"><span class="box-title">COMMUNITY FORUM</span></div>
      <div class="box-body">
        <div class="alert"><?php echo htmlspecialchars($reg_error); ?></div>
        <p class="dim">Make sure your Site URL is set correctly in <a href="smack-settings.php">Configuration</a>, then reload this page to retry.</p>
      </div>
    </div>

    <?php elseif ($api_error): ?>
    <!-- ── API ERROR ─────────────────────────────────────────────────── -->
    <div class="box grid-span-full">
      <div class="box-header"><span class="box-title">COMMUNITY FORUM</span></div>
      <div class="box-body">
        <div class="alert"><?php echo htmlspecialchars($api_error); ?></div>
      </div>
    </div>

    <?php elseif ($view === 'categories'): ?>
    <!-- ══════════════════════════════════════════════════════════════════ -->
    <!-- CATEGORIES                                                        -->
    <!-- ══════════════════════════════════════════════════════════════════ -->
    <?php $cats = $api_data['categories'] ?? []; ?>
    <div class="box grid-span-full">
      <div class="box-header">
        <span class="box-title">BOARDS</span>
        <?php if ($forum_can_admin): ?>
        <a href="smack-forum.php?view=new-board" class="action-edit ml-auto">+ NEW BOARD</a>
        <?php else: ?>
        <span class="box-title forum-board-count"><?php echo count($cats); ?> BOARDS</span>
        <?php endif; ?>
      </div>
      <div class="box-body">

        <?php if (isset($_GET['board_added'])): ?>
          <div class="alert alert-success mb-20">Board created successfully.</div>
        <?php endif; ?>
        <?php if (isset($_GET['posted'])): ?>
          <div class="alert alert-success mb-20">Thread posted successfully.</div>
        <?php endif; ?>

        <form method="get" action="smack-forum.php" class="forum-search-form mb-20" style="display:flex;gap:10px;align-items:center;">
          <input type="hidden" name="view" value="search">
          <input type="search" name="q" value="<?php echo htmlspecialchars($search_query); ?>" placeholder="Search forum threads..." aria-label="Search forum threads" style="flex:1;" required>
          <button type="submit" class="btn-smack">SEARCH</button>
        </form>

        <?php if (empty($cats)): ?>
          <div class="forum-empty">
            <strong>No boards found</strong>
            <p>Check that the forum schema has been imported on snapsmack.ca.</p>
          </div>
        <?php else: ?>

        <!-- Column labels -->
        <div class="dim forum-board-columns">
          <span></span>
          <span class="forum-board-column-label">Board</span>
          <span class="text-center">Threads</span>
          <span class="text-center">Replies</span>
        </div>

        <div class="forum-cat-list">
          <?php foreach ($cats as $ci => $cat):
              $accent = $cat_accent_by_slug[$cat['slug'] ?? '']
                        ?? $cat_accents[$ci % count($cat_accents)];
          ?>
          <a href="smack-forum.php?view=threads&cat=<?php echo (int)$cat['id']; ?>" class="forum-cat-row">
            <div class="forum-cat-row__accent" style="background:<?php echo $accent; ?>;"></div>
            <div class="forum-cat-row__info">
              <div class="forum-cat-row__name"><?php echo htmlspecialchars($cat['name']); ?></div>
              <?php if (!empty($cat['description'])): ?>
              <div class="forum-cat-row__desc"><?php echo htmlspecialchars(str_replace('SnapSmack', 'SNAPSMACK', (string)$cat['description'])); ?></div>
              <?php endif; ?>
            </div>
            <div class="forum-cat-row__stat">
              <span class="forum-cat-row__stat-num"><?php echo (int)$cat['thread_count']; ?></span>
              <span class="forum-cat-row__stat-label">Threads</span>
            </div>
            <div class="forum-cat-row__stat">
              <span class="forum-cat-row__stat-num"><?php echo (int)$cat['reply_count']; ?></span>
              <span class="forum-cat-row__stat-label">Replies</span>
            </div>
          </a>
          <?php endforeach; ?>
        </div>
        <?php endif; ?>

      </div>
    </div>

    <?php /* THE "FORUM ADMIN" PANEL USED TO LIVE HERE AND EXPLAIN ITS OWN
             ABSENCE, which is why it is gone. (Sean, 2026-11-22)

             Every site that is not a forum administrator -- which is nearly all
             of them -- was shown a box headed FORUM ADMIN saying board
             management is not shown, there is no key to enter, and an
             administrator asks the forum to grant it. It was accurate and it
             was unprompted, and an owner who reads an explanation of a thing
             they cannot have will reasonably ask how to get it. We would then
             be answering a question the page invented.

             A capability you do not have should be absent, not described. The
             board controls above are already gated on $forum_can_admin, so a
             non-administrator now simply sees a forum without them.

             NOT REMOVED, deliberately: the refusal on the NEW BOARD view
             further down. That page is only reached by asking for it, and a
             blank page in answer to a deliberate request is worse than a plain
             "this site cannot create boards". A refusal you asked for is not
             the same thing as an explanation you did not. */ ?>

    <?php elseif ($view === 'search'): ?>
    <!-- ══════════════════════════════════════════════════════════════════ -->
    <!-- SEARCH                                                            -->
    <!-- ══════════════════════════════════════════════════════════════════ -->
    <?php
    $results  = $api_data['results'] ?? ($api_data['threads'] ?? []);
    $has_more = !empty($api_data['has_more']);
    ?>
    <div class="box grid-span-full">
      <div class="box-header">
        <span class="box-title forum-section-label">
          <a href="smack-forum.php" class="o-45 no-underline">FORUM</a>
          &nbsp;/&nbsp;SEARCH
        </span>
      </div>
      <div class="box-body">
        <form method="get" action="smack-forum.php" class="forum-search-form mb-20" style="display:flex;gap:10px;align-items:center;">
          <input type="hidden" name="view" value="search">
          <?php if ($cat_id > 0): ?><input type="hidden" name="cat" value="<?php echo $cat_id; ?>"><?php endif; ?>
          <input type="search" name="q" value="<?php echo htmlspecialchars($search_query); ?>" placeholder="Search forum threads..." aria-label="Search forum threads" style="flex:1;" required>
          <button type="submit" class="btn-smack">SEARCH</button>
        </form>

        <?php if ($search_query === ''): ?>
          <div class="forum-empty">
            <strong>Enter a search term</strong>
            <p>Search thread titles and posts across the forum.</p>
          </div>
        <?php elseif (empty($results)): ?>
          <div class="forum-empty">
            <strong>No matching threads</strong>
            <p>No results found for &ldquo;<?php echo htmlspecialchars($search_query); ?>&rdquo;.</p>
          </div>
        <?php else: ?>
          <div class="dim forum-thread-columns">
            <span></span>
            <span class="forum-thread-column-label">Topic</span>
            <span class="text-center">Board</span>
            <span class="text-right">Date</span>
          </div>
          <div class="forum-thread-list">
            <?php foreach ($results as $r):
                $tid       = (int)($r['thread_id'] ?? $r['id'] ?? 0);
                $title     = (string)($r['title'] ?? 'Untitled');
                $board     = (string)($r['category_name'] ?? $r['board_name'] ?? $r['category'] ?? '');
                $date_raw  = (string)($r['last_reply_at'] ?? $r['updated_at'] ?? $r['created_at'] ?? '');
                $ts        = $date_raw !== '' ? strtotime($date_raw) : false;
                $date_str  = $ts !== false ? date('M j, Y', $ts) : '';
            ?>
            <div class="forum-thread-row">
              <span></span>
              <div class="forum-thread-row__info">
                <div class="forum-thread-row__title">
                  <a href="smack-forum.php?view=thread&id=<?php echo $tid; ?>"><?php echo htmlspecialchars($title); ?></a>
                </div>
                <?php if (!empty($r['display_name'])): ?>
                <div class="forum-thread-row__byline"><?php echo htmlspecialchars((string)$r['display_name']); ?></div>
                <?php endif; ?>
              </div>
              <div class="forum-thread-row__replies"><?php echo htmlspecialchars($board !== '' ? $board : '—'); ?></div>
              <div class="forum-thread-row__activity"><?php echo htmlspecialchars($date_str); ?></div>
            </div>
            <?php endforeach; ?>
          </div>
          <?php if ($page > 1 || $has_more): ?>
          <div class="forum-pagination mt-20">
            <?php if ($page > 1): ?>
            <a href="smack-forum.php?view=search&q=<?php echo rawurlencode($search_query); ?><?php echo $cat_id > 0 ? '&cat=' . $cat_id : ''; ?>&page=<?php echo $page - 1; ?>" class="btn-smack">&larr; PREV</a>
            <?php endif; ?>
            <?php if ($has_more): ?>
            <a href="smack-forum.php?view=search&q=<?php echo rawurlencode($search_query); ?><?php echo $cat_id > 0 ? '&cat=' . $cat_id : ''; ?>&page=<?php echo $page + 1; ?>" class="btn-smack">NEXT &rarr;</a>
            <?php endif; ?>
          </div>
          <?php endif; ?>
        <?php endif; ?>
      </div>
    </div>

    <?php elseif ($view === 'threads'): ?>
    <!-- ══════════════════════════════════════════════════════════════════ -->
    <!-- THREADS                                                           -->
    <!-- ══════════════════════════════════════════════════════════════════ -->
    <?php
    $threads  = $api_data['threads']     ?? [];
    $has_more = $api_data['has_more']    ?? false;
    $cat_name = !empty($threads) ? ($threads[0]['category_name'] ?? 'Board') : 'Board';
    ?>
    <div class="box grid-span-full">
      <div class="box-header">
        <span class="box-title forum-section-label">
          <a href="smack-forum.php" class="o-45 no-underline">FORUM</a>
          &nbsp;/&nbsp;<?php echo htmlspecialchars(strtoupper($cat_name)); ?>
        </span>
        <a href="smack-forum.php?view=new-thread&new_thread_cat=<?php echo $cat_id; ?>" class="action-edit ml-auto">+ NEW THREAD</a>
      </div>
      <div class="box-body">

        <?php if (isset($_GET['replied'])): ?>
          <div class="alert alert-success mb-20">Reply posted successfully.</div>
        <?php endif; ?>

        <form method="get" action="smack-forum.php" class="forum-search-form mb-20" style="display:flex;gap:10px;align-items:center;">
          <input type="hidden" name="view" value="search">
          <input type="hidden" name="cat" value="<?php echo $cat_id; ?>">
          <input type="search" name="q" value="<?php echo htmlspecialchars($search_query); ?>" placeholder="Search this board..." aria-label="Search this board" style="flex:1;" required>
          <button type="submit" class="btn-smack">SEARCH</button>
        </form>

        <?php if (empty($threads)): ?>
          <div class="forum-empty">
            <strong>No threads yet</strong>
            <p>Be the first to start a conversation.</p>
          </div>
        <?php else: ?>

        <!-- Column labels -->
        <div class="dim forum-thread-columns">
          <span></span>
          <span class="forum-thread-column-label">Topic</span>
          <span class="text-center">Replies</span>
          <span class="text-right">Activity</span>
        </div>

        <div class="forum-thread-list">
          <?php foreach ($threads as $t):
              $pinned   = !empty($t['is_pinned']);
              $locked   = !empty($t['is_locked']);
              $last_act = $t['last_reply_at'] ?? $t['created_at'];
          ?>
          <div class="forum-thread-row<?php echo $pinned ? ' forum-thread-row--pinned' : ''; ?>">
            <?php echo forum_avatar($t['display_name'], $t['author_domain'] ?? '', '', $t['author_avatar'] ?? ''); ?>
            <div class="forum-thread-row__info">
              <div class="forum-thread-row__title">
                <?php if ($pinned || $locked): ?>
                <span class="forum-badges">
                  <?php if ($pinned): ?><span class="forum-badge forum-badge--pinned">Pinned</span><?php endif; ?>
                  <?php if ($locked): ?><span class="forum-badge forum-badge--locked">Locked</span><?php endif; ?>
                </span>
                <?php endif; ?>
                <a href="smack-forum.php?view=thread&id=<?php echo (int)$t['id']; ?>"><?php echo htmlspecialchars($t['title']); ?></a>
              </div>
              <div class="forum-thread-row__byline">
                <?php echo htmlspecialchars($t['display_name']); ?><?php echo forum_mod_badge($t); ?>
                &middot;
                <?php echo date('M j, Y', strtotime($t['created_at'])); ?>
              </div>
            </div>
            <div class="forum-thread-row__replies">
              <?php echo (int)$t['reply_count']; ?>
              <small>replies</small>
            </div>
            <div class="forum-thread-row__activity"><?php echo forum_ago($last_act); ?></div>
          </div>
          <?php endforeach; ?>
        </div>

        <?php if ($page > 1 || $has_more): ?>
        <div class="forum-pagination">
          <?php if ($page > 1): ?>
            <a href="smack-forum.php?view=threads&cat=<?php echo $cat_id; ?>&page=<?php echo $page - 1; ?>" class="action-edit">&larr; Prev</a>
          <?php endif; ?>
          <span class="dim forum-page-count">Page <?php echo $page; ?></span>
          <?php if ($has_more): ?>
            <a href="smack-forum.php?view=threads&cat=<?php echo $cat_id; ?>&page=<?php echo $page + 1; ?>" class="action-edit">Next &rarr;</a>
          <?php endif; ?>
        </div>
        <?php endif; ?>
        <?php endif; ?>

      </div>
    </div>

    <?php elseif ($view === 'thread'): ?>
    <!-- ══════════════════════════════════════════════════════════════════ -->
    <!-- THREAD DETAIL                                                     -->
    <!-- ══════════════════════════════════════════════════════════════════ -->
    <?php
    $thread      = $api_data['thread']  ?? [];
    $replies     = $api_data['replies'] ?? [];
    $my_display  = $settings['site_name'] ?? '';
    ?>
    <div class="box grid-span-full">
      <div class="box-header">
        <span class="box-title forum-section-label">
          <a href="smack-forum.php" class="o-45 no-underline">FORUM</a>
          &nbsp;/&nbsp;
          <a href="smack-forum.php?view=threads&cat=<?php echo (int)($thread['category_id'] ?? 0); ?>" class="o-45 no-underline">
            <?php echo htmlspecialchars(strtoupper($thread['category_name'] ?? 'BOARD')); ?>
          </a>
        </span>
        <a href="smack-forum.php?view=new-thread&new_thread_cat=<?php echo (int)($thread['category_id'] ?? 0); ?>" class="action-edit ml-auto">+ NEW THREAD</a>
      </div>
      <div class="box-body">

        <?php if (isset($_GET['replied'])): ?>
          <div class="alert alert-success mb-20">Reply posted successfully.</div>
        <?php endif; ?>
        <?php if (!empty($_GET['imgfail'])): ?>
          <div class="alert mb-20"><?php echo (int)$_GET['imgfail']; ?> image(s) could not be attached — too large, wrong type, or a server limit. The post itself was saved.</div>
        <?php endif; ?>
        <?php if ($msg): ?>
          <div class="alert mb-20"><?php echo htmlspecialchars($msg); ?></div>
        <?php endif; ?>

        <?php if (empty($thread)): ?>
          <div class="forum-empty">
            <strong>Thread not found</strong>
            <p>It may have been removed.</p>
          </div>
        <?php else: ?>

        <!-- Thread title -->
        <div class="forum-thread-title">
          <?php if (!empty($thread['is_pinned'])): ?><span class="forum-badge forum-badge--pinned forum-status-badge">Pinned</span><?php endif; ?>
          <?php if (!empty($thread['is_locked'])): ?><span class="forum-badge forum-badge--locked forum-status-badge">Locked</span><?php endif; ?>
          <?php echo htmlspecialchars($thread['title']); ?>
        </div>
        <div class="forum-thread-meta">
          <?php echo htmlspecialchars($thread['category_name'] ?? ''); ?>
          &middot;
          <?php echo count($replies); ?> <?php echo count($replies) === 1 ? 'reply' : 'replies'; ?>
          &middot;
          started <?php echo date('M j, Y', strtotime($thread['created_at'])); ?>
        </div>

        <!-- Post stream -->
        <div class="forum-stream">

          <!-- Opening Post -->
          <div class="forum-post forum-post--op">
            <div class="forum-post__gutter">
              <?php echo forum_avatar($thread['display_name'], $thread['author_domain'] ?? '', 'lg', $thread['author_avatar'] ?? ''); ?>
            </div>
            <div class="forum-post__content">
              <div class="forum-post__header">
                <span class="forum-post__author"><?php echo htmlspecialchars($thread['display_name']); ?></span><?php echo forum_mod_badge($thread); ?>
                <span class="forum-post__time"><?php echo date('M j, Y \a\t g:ia', strtotime($thread['created_at'])); ?></span>
                <?php if ($thread['display_name'] === $my_display || $is_mod): ?>
                <div class="forum-post__actions">
                  <?php if ($is_mod): ?>
                  <form method="post" action="smack-forum.php" class="forum-inline-action">
                    <input type="hidden" name="action"     value="pin-thread">
                    <input type="hidden" name="thread_id"  value="<?php echo (int)$thread['id']; ?>">
                    <input type="hidden" name="pin_value"  value="<?php echo $thread['is_pinned'] ? 0 : 1; ?>">
                    <button type="submit" class="action-edit"><?php echo $thread['is_pinned'] ? 'Unpin' : 'Pin'; ?></button>
                  </form>
                  <form method="post" action="smack-forum.php" class="forum-inline-action">
                    <input type="hidden" name="action"     value="lock-thread">
                    <input type="hidden" name="thread_id"  value="<?php echo (int)$thread['id']; ?>">
                    <input type="hidden" name="lock_value" value="<?php echo $thread['is_locked'] ? 0 : 1; ?>">
                    <button type="submit" class="action-edit"><?php echo $thread['is_locked'] ? 'Unlock' : 'Lock'; ?></button>
                  </form>
                  <?php endif; ?>
                  <form method="post" action="smack-forum.php" class="forum-inline-action"
                        onsubmit="return confirm('Delete this thread and all its replies?');">
                    <input type="hidden" name="action"     value="delete-thread">
                    <input type="hidden" name="thread_id"  value="<?php echo (int)$thread['id']; ?>">
                    <input type="hidden" name="return_cat" value="<?php echo (int)$thread['category_id']; ?>">
                    <button type="submit" class="action-delete">Delete</button>
                  </form>
                </div>
                <?php endif; ?>
              </div>
              <div class="forum-post__body"><?php echo snapsmack_forum_post_body((string)$thread['body'], $thread['attachments'] ?? []); ?></div>
              <?php $att_rest = snapsmack_forum_trailing_attachments((string)$thread['body'], $thread['attachments'] ?? []); ?>
              <?php if (!empty($att_rest)): ?>
              <div class="forum-post__images">
                <?php foreach ($att_rest as $att): ?>
                <a href="<?php echo htmlspecialchars($att['url']); ?>" target="_blank" rel="noopener" class="forum-post__image">
                  <img src="<?php echo htmlspecialchars($att['url']); ?>" alt="<?php echo htmlspecialchars($att['alt'] ?? ''); ?>" loading="lazy">
                </a>
                <?php endforeach; ?>
              </div>
              <?php endif; ?>
            </div>
          </div>

          <!-- Replies -->
          <?php foreach ($replies as $r): ?>
          <div class="forum-post">
            <div class="forum-post__gutter">
              <?php echo forum_avatar($r['display_name'], $r['author_domain'] ?? '', 'lg', $r['author_avatar'] ?? ''); ?>
            </div>
            <div class="forum-post__content">
              <div class="forum-post__header">
                <span class="forum-post__author"><?php echo htmlspecialchars($r['display_name']); ?></span><?php echo forum_mod_badge($r); ?>
                <span class="forum-post__time"><?php echo date('M j, Y \a\t g:ia', strtotime($r['created_at'])); ?></span>
                <?php if ($r['display_name'] === $my_display || $is_mod): ?>
                <div class="forum-post__actions">
                  <form method="post" action="smack-forum.php" class="forum-inline-action"
                        onsubmit="return confirm('Delete this reply?');">
                    <input type="hidden" name="action"    value="delete-reply">
                    <input type="hidden" name="reply_id"  value="<?php echo (int)$r['id']; ?>">
                    <input type="hidden" name="thread_id" value="<?php echo (int)$thread['id']; ?>">
                    <button type="submit" class="action-delete">Delete</button>
                  </form>
                </div>
                <?php endif; ?>
              </div>
              <div class="forum-post__body"><?php echo snapsmack_forum_post_body((string)$r['body'], $r['attachments'] ?? []); ?></div>
              <?php $att_rest = snapsmack_forum_trailing_attachments((string)$r['body'], $r['attachments'] ?? []); ?>
              <?php if (!empty($att_rest)): ?>
              <div class="forum-post__images">
                <?php foreach ($att_rest as $att): ?>
                <a href="<?php echo htmlspecialchars($att['url']); ?>" target="_blank" rel="noopener" class="forum-post__image">
                  <img src="<?php echo htmlspecialchars($att['url']); ?>" alt="<?php echo htmlspecialchars($att['alt'] ?? ''); ?>" loading="lazy">
                </a>
                <?php endforeach; ?>
              </div>
              <?php endif; ?>
            </div>
          </div>
          <?php endforeach; ?>

        </div><!-- /.forum-stream -->

        <!-- Reply composer -->
        <?php if (!$thread['is_locked']): ?>
        <div class="forum-composer">
          <div class="forum-composer__label">
            <?php
            // The composer avatar uses the current install's own domain
            $my_domain = preg_replace('/^https?:\/\//i', '', rtrim($settings['site_url'] ?? '', '/'));
            $my_domain = rtrim($my_domain, '/');
            echo forum_avatar($my_display, $my_domain, 'sm', forum_our_avatar_url($settings));
            ?>
            Reply as <?php echo htmlspecialchars($my_display); ?>
          </div>
          <?php if ($msg && $action === 'post-reply'): ?>
            <div class="alert mb-12"><?php echo htmlspecialchars($msg); ?></div>
          <?php endif; ?>
          <form method="post" action="smack-forum.php" enctype="multipart/form-data">
            <input type="hidden" name="action"    value="post-reply">
            <input type="hidden" name="thread_id" value="<?php echo (int)$thread['id']; ?>">
            <div class="forum-emoji-bar">
              <?php foreach (['😊','😂','🤔','👍','👎','🔥','❤️','🎉','💡','⚠️','🐛','✅','❌','🚀','💎','📌','🔒','👀','🙏','💬'] as $em): ?>
              <button type="button" class="forum-emoji-btn" onclick="forumInsertEmoji(this,'<?php echo $em; ?>')"><?php echo $em; ?></button>
              <?php endforeach; ?>
            </div>
            <textarea name="body" placeholder="Write your reply&#8230;" required><?php echo htmlspecialchars($_POST['body'] ?? ''); ?></textarea>
            <div class="forum-attach">
              <label class="forum-attach__label">IMAGES <span class="dim">(optional)</span></label>
              <input type="file" name="images[]" accept="image/jpeg,image/png,image/gif,image/webp" multiple class="forum-attach__input">
              <div class="forum-attach__hint">Up to 8 images, 10&nbsp;MB each. To put one in the middle of your text, type <code>[img:1]</code> on its own line for the first image, <code>[img:2]</code> for the second, and so on. Anything you do not place appears underneath.</div>
            </div>
            <div class="forum-composer__footer">
              <button type="submit" class="forum-new-btn">Post Reply</button>
            </div>
          </form>
        </div>
        <?php else: ?>
          <div class="forum-empty forum-reply-unavailable">
            This thread is locked.
          </div>
        <?php endif; ?>

        <?php endif; // thread exists ?>
      </div>
    </div>

    <?php elseif ($view === 'new-thread'): ?>
    <!-- ══════════════════════════════════════════════════════════════════ -->
    <!-- NEW THREAD FORM                                                   -->
    <!-- ══════════════════════════════════════════════════════════════════ -->
    <?php
    $cats_res      = forum_api('GET', 'categories', [], $forum_api_key);
    $cats_list     = $cats_res['categories'] ?? [];
    $form_cat_name = '';
    foreach ($cats_list as $fc) {
        if ((int)$fc['id'] === $new_thread_cat) { $form_cat_name = $fc['name']; break; }
    }
    ?>
    <div class="box grid-span-full">
      <div class="box-header">
        <span class="box-title">
          <a href="smack-forum.php" class="o-45 no-underline fw-400">FORUM</a>
          <?php if ($new_thread_cat): ?>
          &nbsp;/&nbsp;
          <a href="smack-forum.php?view=threads&cat=<?php echo $new_thread_cat; ?>" class="o-45 no-underline fw-400">
            <?php echo htmlspecialchars(strtoupper($form_cat_name ?: 'BOARD')); ?>
          </a>
          <?php endif; ?>
          &nbsp;/&nbsp;NEW THREAD
        </span>
      </div>
      <div class="box-body">

        <?php if ($msg && $action === 'post-thread'): ?>
          <div class="alert mb-16"><?php echo htmlspecialchars($msg); ?></div>
        <?php endif; ?>

        <form method="post" action="smack-forum.php" enctype="multipart/form-data">
          <input type="hidden" name="action" value="post-thread">

          <div class="lens-input-wrapper">
            <label>BOARD</label>
            <select name="category_id" required>
              <option value="">— Select a board —</option>
              <?php foreach ($cats_list as $fc): ?>
              <option value="<?php echo (int)$fc['id']; ?>"
                <?php echo ($new_thread_cat === (int)$fc['id']) ? 'selected' : ''; ?>>
                <?php echo htmlspecialchars($fc['name']); ?>
              </option>
              <?php endforeach; ?>
            </select>
          </div>

          <div class="lens-input-wrapper">
            <label>TITLE</label>
            <input type="text" name="title" maxlength="200" placeholder="Thread title" required
                   value="<?php echo htmlspecialchars($_POST['title'] ?? ''); ?>">
          </div>

          <div class="lens-input-wrapper">
            <label>BODY <span class="field-tip" data-tip="20,000 character limit.">ⓘ</span></label>
            <div class="forum-emoji-bar">
              <?php foreach (['😊','😂','🤔','👍','👎','🔥','❤️','🎉','💡','⚠️','🐛','✅','❌','🚀','💎','📌','🔒','👀','🙏','💬'] as $em): ?>
              <button type="button" class="forum-emoji-btn" onclick="forumInsertEmoji(this,'<?php echo $em; ?>')"><?php echo $em; ?></button>
              <?php endforeach; ?>
            </div>
            <textarea name="body" rows="10" placeholder="Describe your issue, question, or topic&#8230;"
                      class="forum-compose-body" required><?php echo htmlspecialchars($_POST['body'] ?? ''); ?></textarea>
          </div>

          <div class="forum-attach">
            <label class="forum-attach__label">IMAGES <span class="dim">(optional — jpg, png, gif, webp)</span></label>
            <input type="file" name="images[]" accept="image/jpeg,image/png,image/gif,image/webp" multiple class="forum-attach__input">
            <div class="forum-attach__hint">Up to 8 images, 10&nbsp;MB each. Screenshots welcome. To put one in the middle of your text, type <code>[img:1]</code> on its own line for the first image, <code>[img:2]</code> for the second, and so on. Anything you do not place appears underneath.</div>
          </div>

          <div class="forum-form-actions">
            <?php $back_url = $new_thread_cat ? "smack-forum.php?view=threads&cat={$new_thread_cat}" : 'smack-forum.php'; ?>
            <a href="<?php echo $back_url; ?>" class="action-edit forum-cancel-action">CANCEL</a>
            <button type="submit" class="forum-new-btn">Post Thread</button>
          </div>
        </form>

      </div>
    </div>

    <?php elseif ($view === 'new-board'): ?>
    <!-- ══════════════════════════════════════════════════════════════════ -->
    <!-- NEW BOARD FORM                                                     -->
    <!-- ══════════════════════════════════════════════════════════════════ -->
    <div class="box grid-span-full">
      <div class="box-header">
        <span class="box-title">
          <a href="smack-forum.php" class="o-45 no-underline fw-400">FORUM</a>
          &nbsp;/&nbsp;NEW BOARD
        </span>
      </div>
      <div class="box-body">
        <?php if (!$forum_can_admin): ?>
          <div class="alert">This site is not a forum administrator, so it cannot create boards. <a href="smack-forum.php">Return to the forum</a>.</div>
        <?php else: ?>
        <?php if ($msg): ?>
          <div class="alert mb-16"><?php echo htmlspecialchars($msg); ?></div>
        <?php endif; ?>
        <form method="post" action="smack-forum.php">
          <input type="hidden" name="action" value="add-category">
          <div class="lens-input-wrapper">
            <label>BOARD NAME</label>
            <input type="text" name="cat_name" maxlength="100" placeholder="General Chat" required
                   value="<?php echo htmlspecialchars($_POST['cat_name'] ?? ''); ?>">
          </div>
          <div class="lens-input-wrapper">
            <label>SLUG <span class="field-tip" data-tip="Leave blank to auto-generate from the name.">ⓘ</span></label>
            <input type="text" name="cat_slug" maxlength="50" placeholder="general-chat"
                   value="<?php echo htmlspecialchars($_POST['cat_slug'] ?? ''); ?>">
          </div>
          <div class="lens-input-wrapper">
            <label>DESCRIPTION <span class="field-tip" data-tip="Optional.">ⓘ</span></label>
            <input type="text" name="cat_description" maxlength="255" placeholder="Optional — leave blank if not needed"
                   value="<?php echo htmlspecialchars($_POST['cat_description'] ?? ''); ?>">
          </div>
          <div class="lens-input-wrapper">
            <label>SORT ORDER <span class="field-tip" data-tip="Lower numbers appear first. Default 0.">ⓘ</span></label>
            <input type="number" name="cat_sort" min="0" value="<?php echo (int)($_POST['cat_sort'] ?? 0); ?>" class="forum-board-sort">
          </div>
          <div class="forum-form-actions">
            <a href="smack-forum.php" class="action-edit forum-cancel-action">CANCEL</a>
            <button type="submit" class="forum-new-btn">Create Board</button>
          </div>
        </form>
        <?php endif; ?>
      </div>
    </div>

    <?php endif; // end view routing ?>

  </div><!-- /.dash-grid -->
</div><!-- /.main -->

<script>
function forumInsertEmoji(btn, emoji) {
    var form = btn.closest('form') || btn.closest('.lens-input-wrapper')?.closest('form');
    var ta = form ? form.querySelector('textarea') : btn.closest('.lens-input-wrapper')?.querySelector('textarea');
    if (!ta) return;
    var start = ta.selectionStart;
    var end   = ta.selectionEnd;
    var val   = ta.value;
    ta.value  = val.substring(0, start) + emoji + val.substring(end);
    ta.selectionStart = ta.selectionEnd = start + emoji.length;
    ta.focus();
}
</script>
<?php require 'core/admin-footer.php'; ?>
<?php // ===== SNAPSMACK EOF =====
