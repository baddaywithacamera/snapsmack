<?php
/**
 * SNAPSMACK - FEDIVERSE - Followers & Delivery
 *
 * One of the three pages split out of the old monolithic FEDIVERSE page
 * (0.7.405). Shares core/fediverse-admin-shared.php for settings, POST
 * handlers and render state; this page renders only its own sections.
 *
 * SNAPSMACK_EOF_HEADER
 *     <?php // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 */
require_once 'core/auth-smack.php';
require_once 'core/fediverse.php';
require_once 'core/fediverse-admin-shared.php';

$discovery_results = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'check_discovery_routes') {
    require_once 'core/fediverse-discovery-diagnostic.php';
    $discovery_results = sv_discovery_diagnostic($sv_settings);
}

$page_title = 'Fediverse - Followers & Delivery';
include 'core/admin-header.php';
include 'core/sidebar.php';
?>

<div class="main">

    <div class="header-row header-row--ruled">
        <h2>FEDIVERSE &mdash; FOLLOWERS &amp; DELIVERY</h2>
    </div>

    <?php if (isset($_GET['msg'])): ?>
        <div class="alert alert-success">&gt; <?php echo htmlspecialchars($_GET['msg']); ?></div>
    <?php endif; ?>
    <?php if ($msg): ?>
        <div class="alert alert-warn">&gt; <?php echo htmlspecialchars($msg); ?></div>
    <?php endif; ?>

    <!-- STATUS -->
    <div class="box mb-20">
        <h3>THIS BLOG IN THE FEDIVERSE</h3>
        <p class="dim mb-20">
            Fediverse makes this blog ONE citizen of the fediverse: people on Mastodon,
            Pixelfed, and friends can search the address below, follow it, and get new posts
            in their timeline. The blog stays home base — federation is syndication, not
            migration. Everyone who posts here posts as the blog: one site, one voice, one address.
        </p>
        <p class="quota-sv-followers-m01"><code><?php echo htmlspecialchars($sv_address); ?></code>
            <?php if ($sv_on): ?>
                <span class="alert-success quota-sv-followers-m02">LIVE</span>
            <?php else: ?>
                <span class="dim ml-10">NOT FEDERATING</span>
            <?php endif; ?>
        </p>
        <form method="post" action="">
            <input type="hidden" name="action" value="check_discovery_routes">
            <button type="submit" class="btn-smack">CHECK PUBLIC DISCOVERY ROUTES</button>
        </form>
        <table class="admin-table quota-sv-followers-m03">
            <tr>
                <td>WebFinger rewrite (.htaccess)</td>
                <td><?php echo $sv_rewrite_ok
                    ? '&#10003; found'
                    : '&#10007; missing — add: <code>RewriteRule ^\.well-known/webfinger$ fediverse.php?ap=webfinger [QSA,L]</code>'; ?>
                    <?php if ($discovery_results !== null): ?><div><?php echo htmlspecialchars($discovery_results[0], ENT_QUOTES, 'UTF-8'); ?></div><?php endif; ?>
                </td>
            </tr>
            <tr>
                <td>AP path routes (.htaccess)</td>
                <td><?php echo $sv_aproute_ok
                    ? '&#10003; found'
                    : '&#10007; missing — add: <code>RewriteRule ^ap/(.+)$ fediverse.php?appath=$1 [L,QSA]</code> (re-toggle Fediverse or run REPAIR .htaccess)'; ?>
                    <?php if ($discovery_results !== null): ?><div><?php echo htmlspecialchars($discovery_results[1], ENT_QUOTES, 'UTF-8'); ?></div><?php endif; ?>
                </td>
            </tr>
            <tr>
                <td>Signing key</td>
                <td><?php echo $sv_has_key
                    ? '&#10003; present (SHA-256 ' . htmlspecialchars($sv_key_fp) . '…)'
                    : 'generated automatically when you enable'; ?></td>
            </tr>
            <tr>
                <td>Delivery task</td>
                <td>
                    <?php if ($sv_cron_registered): ?>
                        &#10003; scheduled (every 10 min)<?php echo $sv_cron_last !== ''
                            ? ' — last run ' . htmlspecialchars($sv_cron_last) . ($sv_cron_ok ? '' : ' (stale)')
                            : ' — awaiting first run'; ?>
                    <?php elseif ($sv_cron_supported): ?>
                        &#9888; not scheduled yet
                        <form class="quota-sv-followers-m04" method="post" action="">
                            <input type="hidden" name="action" value="register_cron">
                            <button type="submit" class="btn-smack quota-sv-followers-m05">SCHEDULE IT</button>
                        </form>
                    <?php else: ?>
                        &#9888; no scheduled job on this host<?php echo $sv_cron_last !== ''
                            ? ' — last run ' . htmlspecialchars($sv_cron_last) . ($sv_cron_ok ? '' : ' (stale)')
                            : ''; ?>
                        <p class="dim">This host won&rsquo;t let SNAPSMACK schedule jobs itself. Deliveries
                            still run when the hub&rsquo;s CRONOMETER driver calls this site, or when you press
                            RUN FEDIVERSE JOBS NOW below. For fully automatic running, add this line in your
                            hosting panel&rsquo;s scheduler:
                            <code>*/10 * * * * php <?php echo htmlspecialchars(__DIR__); ?>/cron-fediverse.php</code></p>
                    <?php endif; ?>
                </td>
            </tr>
            <tr>
                <td>Followers</td>
                <td><?php echo (int)$sv_follower_count; ?></td>
            </tr>
            <tr>
                <td>Run jobs now</td>
                <td>
                    <form method="post" action="">
                        <input type="hidden" name="action" value="run_jobs_now">
                        <button type="submit" class="btn-smack">RUN FEDIVERSE JOBS NOW</button>
                    </form>
                    <p class="dim">Runs delivery, relay, and the site-picker roster refresh right now &mdash;
                        no cron or server access needed. Use it if the site-picker is empty or posts aren&rsquo;t going out.</p>
                </td>
            </tr>
        </table>
    </div>

    <!-- PROFILE ON THE FEDIVERSE -->
    <div class="box mb-20">
        <h3>YOUR PROFILE ON THE FEDIVERSE</h3>
        <p class="dim mb-20">
            Remote servers (Pixelfed, Mastodon) <strong>cache</strong> your profile — display
            name, bio and avatar — from the last time they saw it. Editing your bio or avatar
            on this site does not reach them on its own; the fediverse propagates a profile
            edit with a signed <em>Update</em>. The delivery cron auto-detects a change and
            pushes it to your followers within a few minutes — use this button to refresh
            every follower <strong>now</strong>.
        </p>
        <form method="post" action="">
            <input type="hidden" name="action" value="push_profile_update">
            <button type="submit" class="btn-smack">REFRESH PROFILE ON REMOTES</button>
        </form>
    </div>

    <!-- FOLLOWERS -->
    <div class="box mb-20">
        <h3>FOLLOWERS<?php echo $sv_follower_count ? ' (' . (int)$sv_follower_count . ')' : ''; ?></h3>
        <?php if (!$sv_followers): ?>
            <p class="dim">Nobody yet. Once you're enabled, search <code><?php echo htmlspecialchars($sv_address); ?></code> from any Mastodon or Pixelfed account and hit follow.</p>
        <?php else: ?>
            <p class="dim mb-20">Use <strong>Seed missing posts</strong> when one server has an incomplete profile.
                It sends only to that follower. Use Refresh only for posts already stored there.</p>
            <table class="admin-table">
                <tr><th>WHO</th><th>ACTOR</th><th>SINCE</th><th>PUSH ONLY TO THIS FOLLOWER</th></tr>
                <?php foreach ($sv_followers as $f): ?>
                <tr>
                    <td><?php echo htmlspecialchars($f['actor_handle'] ?? ''); ?></td>
                    <td><code><?php echo htmlspecialchars($f['actor_url']); ?></code></td>
                    <td><?php echo htmlspecialchars($f['followed_at']); ?></td>
                    <td>
                        <form method="post" action="" class="sv-push-form"
                              onsubmit="return confirm('Push posts ONLY to this follower?');">
                            <input type="hidden" name="action" value="push_follower">
                            <input type="hidden" name="follower_actor" value="<?php echo htmlspecialchars($f['actor_url']); ?>">
                            <input type="number" name="follower_count" min="1" max="500"
                                   value="<?php echo (int)($sv_settings['fediverse_backfill_count'] ?? 5); ?>"
                                   aria-label="Posts to push" class="sv-push-count">
                            <select name="follower_mode" aria-label="Push mode">
                                <option value="create">Seed missing posts</option>
                                <option value="update">Refresh existing posts</option>
                            </select>
                            <button type="submit" class="btn-smack">PUSH</button>
                        </form>
                    </td>
                </tr>
                <?php endforeach; ?>
            </table>
        <?php endif; ?>
    </div>

    <!-- DELIVERY QUEUE -->
    <div class="box mb-20">
        <h3>DELIVERY QUEUE</h3>
        <p class="dim mb-20">
            Outbound activity (Accepts + new-post deliveries), processed by the cron with
            retry backoff. Rows disappear on success; FAILED rows gave up after 8 tries and
            are kept for inspection.
        </p>
        <table class="admin-table quota-sv-followers-m06">
            <tr><td>Queued</td><td><?php echo (int)$sv_q_queued; ?></td></tr>
            <tr><td>Failed</td><td><?php echo (int)$sv_q_failed; ?></td></tr>
            <tr><td>Last cron run</td><td><?php echo $sv_cron_last !== '' ? htmlspecialchars($sv_cron_last) : 'never'; ?></td></tr>
        </table>
    </div>

</div>

<?php include 'core/admin-footer.php'; ?>
<?php // ===== SNAPSMACK EOF =====
