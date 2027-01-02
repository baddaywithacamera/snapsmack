<?php
/**
 * SNAPSMACK — FEDIVERSE public router (ActivityPub, v0.2 FOLLOW + DELIVER)
 *
 * Public federation endpoints. Canonical routes are PATH-STYLE (0.7.350+),
 * rewritten here by .htaccess as ?appath= — AP object ids must carry no
 * query string because Pixelfed HTML-encodes '&' when dereferencing:
 *   /ap/actor      — the blog's actor document (application/activity+json)
 *   /ap/outbox     — OrderedCollection shell (first+last); ?page=N = 20 Notes,
 *                    newest-first, chained next/prev so the whole catalogue is
 *                    crawlable by a remote puller
 *   /ap/followers  — OrderedCollection (totalItems only; list stays private)
 *   /ap/following  — OrderedCollection (totalItems only; accounts the blog
 *                    actor follows — outbound Follow, 0.7.356)
 *   /ap/inbox      — POST inbox (see below)
 *   /ap/note/i/N   — Note for a standalone image
 *   /ap/note/p/N   — Note for a grouped post (ONE multi-attachment Note,
 *                    the Pixelfed carousel shape)
 *   /ap/note/c/N   — Note for a federated local comment
 * Legacy query routes (?ap=actor, ?ap=note&post=N…) still resolve for
 * anything already federated. Routes (?ap=):
 *   webfinger — resolves acct:<handle>@<domain> (rewrite /.well-known/webfinger here)
 *   inbox     — POST; HTTP-signature verified (draft-cavage + Digest + Date).
 *               Follow → follower stored + Accept queued. Undo/Delete →
 *               follower deactivated. Everything else acknowledged (202).
 *               Unverifiable requests get 401 and change NOTHING.
 *
 * Every route 404s unless snap_settings fediverse_enabled = 1.
 * Spec: _spec/fediverse-activitypub-spec-v0_1.md
 *
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 * Missing or different = truncated/corrupted. Restore before saving.
 */

// --- ENVIRONMENT BOOTSTRAP (mirrors core/gyss-api.php) ---
if (!defined('BASE_URL')) {
    $protocol = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https') ? 'https' : 'http';
    define('BASE_URL', $protocol . '://' . $_SERVER['HTTP_HOST'] . '/');
}
require_once __DIR__ . '/core/db.php';
require_once __DIR__ . '/core/constants.php';
require_once __DIR__ . '/core/fediverse.php';

function sv_respond(array $data, int $status = 200, string $ctype = 'application/activity+json'): void {
    http_response_code($status);
    header('Content-Type: ' . $ctype . '; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}
function sv_404(): void {
    sv_respond(['error' => 'not found'], 404, 'application/json');
}

try {
    $settings = $pdo->query("SELECT setting_key, setting_val FROM snap_settings")
                    ->fetchAll(PDO::FETCH_KEY_PAIR);
} catch (Exception $e) {
    sv_respond(['error' => 'unavailable'], 503, 'application/json');
}

// Hard gate: pretend none of this exists until the flag is on.
if (!sv_enabled($settings)) {
    sv_404();
}

// SMACKTHEMUP is non-federated by design (spec §5.3). Federation-off is a
// mode-level server rule, not a flippable setting: even if fediverse_enabled
// were somehow on, this mode must never serve an actor, webfinger, outbox, or
// inbox, and must refuse inbound delivery. Belt-and-suspenders over the flag.
if (($settings['site_mode'] ?? '') === 'smackthemup') {
    sv_404();
}

// Path-style routes (/ap/actor, /ap/note/p/N…) arrive via the .htaccess
// rewrite as ?appath=. AP object ids must be query-string-free — Pixelfed
// HTML-encodes '&' when it fetches object URLs (?a=1&b=2 becomes &amp; and
// 404s) — so paths are canonical as of 0.7.350. Legacy ?ap= URLs still work
// below for anything already federated.
if (isset($_GET['appath'])) {
    $seg = explode('/', trim((string)$_GET['appath'], '/'));
    if (($seg[0] ?? '') === 'curator') {
        $_GET['ap'] = $seg[1] ?? 'actor';
        $settings = sc_curator_settings($pdo, $settings, true);
    } else {
        $_GET['ap'] = $seg[0] ?? '';
    }
    if (($seg[0] ?? '') === 'note') {
        $key = ['p' => 'post', 'i' => 'id', 'c' => 'comment', 'r' => 'reply', 'l' => 'longform'][$seg[1] ?? ''] ?? null;
        if ($key === null || !isset($seg[2])) sv_404();
        $_GET[$key] = $seg[2];
        // /ap/note/{i|p|l}/N/replies — the thread under one of our posts.
        if (($seg[3] ?? '') === 'replies') $_GET['replies'] = '1';
    }
}

$ap     = $_GET['ap'] ?? '';
$method = $_SERVER['REQUEST_METHOD'];

// Curator follows outward but does not author or republish photographs. Keep
// its public collections truthful and empty; accepted directory follows are
// reported by its dedicated following collection below.
if (($settings['_ap_actor_role'] ?? '') === 'curator' && in_array($ap, ['outbox','followers'], true)) {
    sv_respond(['@context'=>'https://www.w3.org/ns/activitystreams',
        'id'=>$ap === 'outbox' ? sv_outbox_url($settings) : sv_followers_url($settings),
        'type'=>'OrderedCollection','totalItems'=>0]);
}

switch ($ap) {

    case 'webfinger':
        if ($method !== 'GET') sv_404();
        $jrd = sv_webfinger($_GET['resource'] ?? '', $settings, $pdo);
        if ($jrd === null) sv_404();
        sv_respond($jrd, 200, 'application/jrd+json');
        break;

    case 'nodeinfo':
        // NodeInfo discovery (/.well-known/nodeinfo) — points crawlers/peers at
        // the 2.0 document. Standard two-step fediverse software discovery.
        if ($method !== 'GET') sv_404();
        sv_respond([
            'links' => [[
                'rel'  => 'http://nodeinfo.diaspora.software/ns/schema/2.0',
                'href' => sv_base($settings) . 'nodeinfo/2.0',
            ]],
        ], 200, 'application/json');
        break;

    case 'nodeinfo2':
        // The NodeInfo 2.0 document itself (/nodeinfo/2.0).
        if ($method !== 'GET') sv_404();
        sv_respond(sv_nodeinfo_doc($pdo, $settings), 200, 'application/json');
        break;

    case 'actor':
        if ($method !== 'GET') sv_404();
        // Content negotiation: a human browser hitting the actor id (e.g. by
        // clicking the handle link on Mastodon/Pixelfed) is bounced to the
        // Pixelfed-faithful profile page; a fediverse server still gets the
        // actor JSON. Same rule the note case uses below.
        $ac_acc = $_SERVER['HTTP_ACCEPT'] ?? '';
        if (stripos($ac_acc, 'activity+json') === false
            && stripos($ac_acc, 'ld+json') === false
            && stripos($ac_acc, 'text/html') !== false) {
            header('Location: ' . sv_profile_url($settings), true, 302);
            exit;
        }
        sv_respond(sv_actor_doc($pdo, $settings));
        break;

    case 'outbox':
        if ($method !== 'GET') sv_404();
        $ob_page = isset($_GET['page']) ? max(1, (int)$_GET['page']) : 0;
        sv_respond(sv_outbox_doc($pdo, $settings, $ob_page));
        break;

    case 'followers':
        if ($method !== 'GET') sv_404();
        sv_respond(sv_followers_doc($pdo, $settings));
        break;

    case 'following':
        if ($method !== 'GET') sv_404();
        sv_respond(sv_following_doc($settings, $pdo));
        break;

    case 'featured':
        if ($method !== 'GET') sv_404();
        sv_respond(sv_featured_doc($pdo, $settings));
        break;

    case 'featured-tags':
        if ($method !== 'GET') sv_404();
        sv_respond(sv_featured_tags_doc($pdo, $settings));
        break;

    case 'remote-follow':
        // Public profile Follow button: a visitor from another instance gives
        // their handle; we bounce them to THEIR server to confirm following us.
        if ($method !== 'GET') sv_404();
        $vh  = (string)($_GET['handle'] ?? '');
        $dst = sv_remote_follow_url($vh, $settings);
        if ($dst === null) {
            header('Location: ' . sv_profile_url($settings) . '?follow=badhandle');
            exit;
        }
        header('Location: ' . $dst, true, 302);
        exit;

    case 'remote-interact':
        // Like / Reply / Boost from a visitor's OWN instance: bounce them to
        // their server's authorize_interaction for one of OUR objects — the
        // standard Mastodon/Pixelfed remote-interaction flow.
        if ($method !== 'GET') sv_404();
        $ri_h   = ltrim(trim((string)($_GET['handle'] ?? '')), '@');
        $ri_uri = (string)($_GET['uri'] ?? '');
        // Only ever bounce interactions for OUR OWN objects (no open redirect).
        if (!preg_match('/^[^@\s\/]+@([^@\s\/]+\.[^@\s\/]+)$/', $ri_h, $rm)
            || strpos($ri_uri, sv_base($settings)) !== 0) {
            header('Location: ' . sv_profile_url($settings));
            exit;
        }
        header('Location: https://' . $rm[1] . '/authorize_interaction?uri=' . rawurlencode($ri_uri), true, 302);
        exit;

    case 'note':
        if ($method !== 'GET') sv_404();
        // Content negotiation: a browser gets the Pixelfed-faithful HTML post
        // view; a fediverse server gets the Note JSON below. Only post/image
        // notes have a human view (reply/comment stay JSON-only).
        $pp_acc  = $_SERVER['HTTP_ACCEPT'] ?? '';
        $pp_html = stripos($pp_acc, 'activity+json') === false
                && stripos($pp_acc, 'ld+json') === false
                && stripos($pp_acc, 'text/html') !== false;
        if ($pp_html && (isset($_GET['post']) || isset($_GET['id']))) {
            $GLOBALS['pp_post_kind'] = isset($_GET['post']) ? 'post' : 'image';
            $GLOBALS['pp_post_id']   = (int)($_GET['post'] ?? ($_GET['id'] ?? 0));
            require __DIR__ . '/core/public-post.php';
            exit;
        }
        if (isset($_GET['reply'])) {
            // Dereferenceable Note for a durable outbound reply to a remote post.
            $note = sv_outbound_reply_doc($pdo, (string)$_GET['reply'], $settings);
        } elseif (isset($_GET['comment'])) {
            // Dereferenceable Note for a federated local comment (approved only).
            $cst = $pdo->prepare("SELECT * FROM snap_comments WHERE id = ? AND is_approved = 1 AND ap_source <> 'fediverse' LIMIT 1");
            $cst->execute([(int)$_GET['comment']]);
            $crow = $cst->fetch(PDO::FETCH_ASSOC);
            $note = $crow ? sv_note_for_comment($pdo, $crow, $settings) : null;
        } elseif (isset($_GET['longform'])) {
            // Dereferenceable Note for a LONGFORM post (/ap/note/l/N). Mirrors
            // the p/ route; JSON-only for now (no HTML post view wired yet).
            $post = sv_federated_post_row($pdo, (int)$_GET['longform'], $settings);
            $note = ($post && ($post['post_type'] ?? '') === 'longform')
                ? sv_note_for_longform($pdo, $post, $settings) : null;
        } elseif (isset($_GET['post'])) {
            $post = sv_federated_post_row($pdo, (int)$_GET['post'], $settings);
            $note = $post ? sv_note_for_post($pdo, $post, $settings) : null;
        } else {
            $img  = sv_image_row($pdo, (int)($_GET['id'] ?? 0));
            $note = $img ? sv_note_for_image($pdo, $img, $settings) : null;
        }
        if ($note === null) sv_404();
        if (!empty($_GET['replies'])) {
            $coll = sv_replies_collection($pdo, (string)($note['id'] ?? ''), $settings);
            if ($coll === null) sv_404();
            sv_respond($coll);
        }
        sv_respond($note);
        break;

    case 'inbox':
        if ($method !== 'POST') sv_404();
        if (($settings['distribution_profile'] ?? '') === 'smackcast'
            && ($settings['smackback_enabled'] ?? '0') === '1'
            && ($settings['smackback_status'] ?? 'clean') === 'breach') {
            header('Retry-After: 900');
            http_response_code(503);
            exit;
        }
        // Flood guard BEFORE the expensive signature check. Only UNVERIFIED
        // traffic accrues here (see sv_inbox_rate_ok), so a whole fleet behind
        // one shared IP is never throttled by its own legitimate deliveries. A
        // Retry-After lets the sender back off precisely instead of guessing.
        if (!sv_inbox_rate_ok($pdo, $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0', $settings)) {
            header('Retry-After: 600');
            http_response_code(429); exit;
        }
        $raw = file_get_contents('php://input') ?: '';
        if ($raw === '' || strlen($raw) > 524288) {
            http_response_code(400); exit;
        }
        $activity = json_decode($raw, true);
        if (!is_array($activity)) {
            http_response_code(400); exit;
        }
        $activity = snap_site_list_accounts($activity);
        // Diagnostic refs (best-effort, from the still-unverified body).
        $log_verb  = is_string($activity['type'] ?? null) ? (string)$activity['type'] : '?';
        $log_actor = is_array($activity['actor']  ?? null) ? (string)($activity['actor']['id']  ?? '') : (string)($activity['actor']  ?? '');
        $log_obj   = is_array($activity['object'] ?? null) ? (string)($activity['object']['id'] ?? '') : (string)($activity['object'] ?? '');
        // Signature first — unverified requests change NOTHING.
        $actor_doc = sv_verify_signature($raw);
        if ($actor_doc === null) {
            // Only a FAILED verification accrues against the flood guard — this
            // is the sole thing the shared-IP-safe limiter counts. A verified
            // POST (the legitimate fleet case) never reaches here.
            sv_inbox_note_unverified($pdo);
            // A Delete we can't verify is almost always routine fediverse garbage
            // collection: a remote instance purging a (usually spam) account
            // broadcasts a Delete, but the actor — and its signing key — is
            // ALREADY gone, so verification can NEVER succeed (the key fetch
            // 404s). Mastodon itself just drops these. We do the same: still take
            // NO action (unverified = changes nothing), ACK with 202, and DON'T
            // write a scary REJECTED line — otherwise the activity log is buried
            // under thousands of them. Verification is untouched for everything
            // else (Follow/Like/reply still fail-closed and logged).
            if ($log_verb === 'Delete') {
                // SS-1481 finding 7. Dropping these silently had a cost nobody
                // had written down: the retract path never ran for exactly the
                // accounts whose posts SHOULD disappear. A deleted account's
                // posts stayed in every reader, and in a hub's relay, for good
                // -- no second Delete is ever coming, because the account is
                // gone.
                //
                // So before dropping it, ask the one question that can tell a
                // routine purge from a forgery: does the actor still exist? If
                // the actor document answers 404 or 410, the account really is
                // gone and the Delete is almost certainly genuine. If it still
                // resolves, an unverifiable Delete naming it is a forgery, and
                // is dropped exactly as before.
                //
                // THE TRADE-OFF, stated plainly. This acts on an UNVERIFIED
                // activity, which the rest of this endpoint never does. What an
                // attacker gains is the ability to retract the posts of an
                // account that no longer exists, by forging a Delete for an
                // actor they can also see is 404 -- which is the same outcome
                // the real Delete would have had. They cannot touch a live
                // account: that fetch succeeds and the Delete is refused. The
                // alternative is what we had, which is leaving dead accounts'
                // posts in the fleet permanently.
                //
                // Only a SELF-delete acts (object === actor). A Delete naming
                // some other object stays dropped, because an actor being gone
                // says nothing about who may delete a particular note.
                // The decision itself lives in core/ so it can be tested. An
                // endpoint script cannot be, and logic that cannot be tested is
                // how the silent drop survived this long.
                if (function_exists('sv_unverifiable_delete_cleanup')) {
                    sv_unverifiable_delete_cleanup($pdo, $settings, $activity);
                }
                http_response_code(202); exit;
            }
            // Everything else: log the rejection so a Like/reply that fails
            // signature verification is visible instead of vanishing silently —
            // prime suspect when a federated like never lands. Best-effort; no-ops
            // if table absent.
            $sig_why = function_exists('sv_last_sig_reject') ? sv_last_sig_reject() : '';
            if (function_exists('sv_inbox_log')) sv_inbox_log($pdo, $log_verb, $log_actor, $log_obj,
                'REJECTED: ' . ($sig_why !== '' ? $sig_why : 'signature verify failed'));
            http_response_code(401); exit;
        }
        // Per-SENDER limit on VERIFIED traffic (shared-IP safe). Keyed on the
        // signer's instance, not the client IP, so 28 fleet sites on one shared
        // IP each get their own budget while a single flooding instance stays
        // bounded. 429 + Retry-After, never a ban.
        $sv_actor_host = (string)parse_url((string)($actor_doc['id'] ?? ''), PHP_URL_HOST);
        if (!sv_inbox_actor_rate_ok($pdo, $sv_actor_host, $settings)) {
            header('Retry-After: 600');
            http_response_code(429); exit;
        }
        if (!sv_inbox_replay_first_seen($pdo, $raw)) {
            // A valid delivery retry/replay is idempotently acknowledged — and
            // RECEIPTED for Create/Update (0.7.611D): an invisible replay-202
            // reads exactly like "never arrived" when tracing a lost post.
            if (($log_verb === 'Create' || $log_verb === 'Update') && function_exists('sv_inbox_log')) {
                sv_inbox_log($pdo, $log_verb, $log_actor, $log_obj, 'replay — already received once, suppressed');
            }
            http_response_code(202); exit;
        }
        try {
            sv_ensure_tables($pdo);
            $activity['_signed_by'] = (string)($actor_doc['id'] ?? '');   // for forwarded-activity receipts
            $code = sv_handle_inbox($pdo, $settings, $activity, $actor_doc);
        } catch (Exception $e) {
            $code = 500;
        }
        http_response_code($code);
        // Accept was sent inline. The catalogue normally belongs to the detached
        // CLI worker kicked by the Follow handler. If exec is unavailable, use a
        // post-response FPM fallback ONLY for an actor with a pending backfill
        // job. Likes, replies, Deletes and duplicate Follows never drain a queue.
        $sv_backfill_actor = (string)($settings['_sv_follow_backfill_actor'] ?? '');
        $sv_backfill_inbox = (string)($settings['_sv_follow_backfill_inbox'] ?? '');
        $sv_cli_kicked     = (($settings['_sv_delivery_kicked'] ?? '0') === '1');
        if ($sv_backfill_actor !== '' && $sv_backfill_inbox !== '' && !$sv_cli_kicked
            && function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();
            @ignore_user_abort(true);
            @set_time_limit(0);

            // Same advisory lock as cron: no duplicate drains across Unix users.
            $sv_lock = 'snapsmack_sv_' . substr(hash('sha256', realpath(__DIR__) ?: __DIR__), 0, 40);
            $sv_have_lock = 0;
            try {
                $sv_ls = $pdo->prepare("SELECT GET_LOCK(?, 0)");
                $sv_ls->execute([$sv_lock]);
                $sv_have_lock = (int)$sv_ls->fetchColumn();
            } catch (\Throwable $e) { $sv_have_lock = 0; }
            if ($sv_have_lock === 1) {
                try {
                    // Build only THIS follower's job and drain only the queue ids
                    // it created. Existing global backlog cannot consume the cap.
                    [$sv_jobs, $sv_queued, $sv_first_id, $sv_last_id]
                        = sv_process_backfill_jobs($pdo, $settings, 1, $sv_backfill_actor);
                    if ($sv_queued > 0 && $sv_first_id !== null && $sv_last_id !== null) {
                        // Pixelfed profile order is ingestion order. Preserve the
                        // measured cadence that prevents burst-order shuffling.
                        sv_process_deliveries(
                            $pdo,
                            $settings,
                            $sv_queued,
                            sv_delivery_cadence($settings),
                            $sv_first_id,
                            $sv_last_id,
                            $sv_backfill_inbox
                        );
                    }
                    sv_set_setting($pdo, $settings, 'fediverse_cron_last_run', date('Y-m-d H:i:s'));
                } catch (\Throwable $e) { /* queued remainder stays retryable */ }
                try { $pdo->prepare("SELECT RELEASE_LOCK(?)")->execute([$sv_lock]); } catch (\Throwable $e) {}
            }
        }
        exit;

    default:
        sv_404();
}
// ===== SNAPSMACK EOF =====
