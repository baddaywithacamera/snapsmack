<?php
/**
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 */

require_once __DIR__ . '/../core/photochallenge.php';

// Pixelfed's public AP outbox may contain only totalItems. Its public status
// API remains readable even when the standard account lookup requires login.
function sv_fetch_ap(string $url, array $settings): array { return ['totalItems' => 7]; }
function sv_masto_statuses(string $host, string $username, int $max): array { return []; }
function sv_fetch_json(string $url): array {
    return str_contains($url, '/accounts/503466088928548273/statuses?')
        ? [['url' => 'https://pixelfed.social/p/mccormickphoto/1006830163143187544']]
        : [];
}
function sv_masto_map_statuses(array $rows, int $max): array { return $rows; }

$failures = [];
function pc_test(bool $ok, string $message): void {
    global $failures;
    if (!$ok) $failures[] = $message;
}

$settings = [
    'photochallenge_enabled' => '1',
    'photochallenge_tag' => '#PhotoFri!',
    'photochallenge_tz' => 'UTC',
];
pc_test(pc_enabled($settings), 'enabled profile was reported disabled');
pc_test(pc_feed_enabled($settings), 'existing challenge feed disappeared before its new switch was saved');
$feed_off_settings = $settings;
$feed_off_settings['photochallenge_feed_enabled'] = '0';
pc_test(!pc_feed_enabled($feed_off_settings), 'explicitly disabled challenge feed remained available');
pc_test(pc_tag($settings) === 'photofri', 'challenge tag normalization failed');
pc_test(pc_hashtag_for_prompt('Reflection', 'PhotoFri', '#PhotoFriReflect')['tag'] === 'photofrireflect',
    'an explicitly advertised shortened hashtag was discarded');
pc_test(pc_advertised_prompt_hashtag('Next: #PhotoFriReflect. Current: #PhotoFriNumbers', 'PhotoFri') === 'PhotoFriReflect',
    'the first advertised prompt hashtag was not selected');
foreach (['https://pxscdn.com/cache/avatars/503466088928548273/avatar_lih2.png',
          'https://pxscdn.com/cache/avatars/503/466/088/928/548/273/avatar.png'] as $icon) {
    $recent = pc_participant_recent_posts([
        'id' => 'https://pixelfed.social/users/mccormickphoto',
        'preferredUsername' => 'mccormickphoto', 'icon' => ['url' => $icon],
    ], 'https://pixelfed.social/users/mccormickphoto/outbox', $settings);
    pc_test(($recent[0]['status']['url'] ?? '') ===
        'https://pixelfed.social/p/mccormickphoto/1006830163143187544',
        'Pixelfed avatar account ID did not reach the public status fallback');
}

$test_gate = ['photochallenge_test_mode'=>'1',
    'photochallenge_test_allow'=>'leo@goto.photoblogs.fyi twilight@pix.photoblogs.fyi'];
pc_test(pc_test_allowed($test_gate, 'https://goto.photoblogs.fyi/users/leo', 'leo@goto.photoblogs.fyi'),
    'exact full-handle whitelist entry was rejected');
pc_test(!pc_test_allowed($test_gate, 'https://goto.photoblogs.fyi/users/leonardo', 'leonardo@goto.photoblogs.fyi'),
    'leo whitelist entry widened to leonardo');
$loose_gate = ['photochallenge_test_mode'=>'1',
    'photochallenge_test_allow'=>'leo goto.photoblogs.fyi'];
pc_test(!pc_test_allowed($loose_gate, 'https://goto.photoblogs.fyi/users/leo', 'leo@goto.photoblogs.fyi'),
    'bare username or host widened the testing whitelist');

$open = pc_window($settings, strtotime('2026-09-04 12:00:00 UTC'));
$closed = pc_window($settings, strtotime('2026-09-06 02:00:00 UTC'));
pc_test($open['open'] === true, 'Friday challenge window was not open');
pc_test($open['start'] === '2026-09-03 10:00:00', 'global window start was incorrect');
pc_test($open['end'] === '2026-09-05 12:00:00', 'global window end was incorrect');
$closed = pc_window($settings, strtotime('2026-09-05 12:00:00 UTC'));
pc_test($closed['open'] === false, 'window remained open at its exclusive end');
$held = pc_window(['photochallenge_window_mode'=>'open','photochallenge_open_since'=>'2026-09-03 10:00:00','photochallenge_open_week_key'=>'2026-W36'], strtotime('2026-10-05 12:00:00 UTC'));
pc_test($held['open'] === true && $held['start'] === '2026-09-03 10:00:00' && $held['week_key'] === '2026-W36',
    'keep-open mode did not preserve the original round indefinitely');
$extended = pc_window(['photochallenge_window_mode'=>'extended','photochallenge_open_since'=>'2026-09-03 10:00:00',
    'photochallenge_open_week_key'=>'2026-W36','photochallenge_extended_until'=>'2026-09-06 12:00:00'], strtotime('2026-09-06 11:59:59 UTC'));
pc_test($extended['open'] === true && $extended['end'] === '2026-09-06 12:00:00', 'fixed extension did not remain open through its deadline');
$extended_closed = pc_window(['photochallenge_window_mode'=>'extended','photochallenge_open_since'=>'2026-09-03 10:00:00',
    'photochallenge_open_week_key'=>'2026-W36','photochallenge_extended_until'=>'2026-09-06 12:00:00'], strtotime('2026-09-06 12:00:00 UTC'));
pc_test($extended_closed['open'] === false && !str_contains($extended_closed['label'], 'Extended'),
    'expired extension did not return control to the normal weekly schedule');
$next_week_after_extension = pc_window(['photochallenge_window_mode'=>'extended','photochallenge_open_since'=>'2026-09-03 10:00:00',
    'photochallenge_open_week_key'=>'2026-W36','photochallenge_extended_until'=>'2026-09-06 12:00:00'], strtotime('2026-09-10 12:00:00 UTC'));
pc_test($next_week_after_extension['open'] === true && $next_week_after_extension['week_key'] === '2026-W37',
    'last week extension keeps the next PhotoFriday window closed');

// --- SCHEDULE A PROMPT: hashtag generation ---
$h = pc_hashtag_from_prompt('Belonging');
pc_test($h['display'] === 'PhotoFriBelonging', 'prompt hashtag display form is wrong');
pc_test($h['tag'] === 'photofribelonging', 'prompt hashtag qualifying tag is wrong');
pc_test(pc_hashtag_from_prompt('golden hour')['display'] === 'PhotoFriGoldenHour',
    'multi-word prompt is not CamelCased');
pc_test(pc_hashtag_from_prompt('self-portrait!')['display'] === 'PhotoFriSelfPortrait',
    'prompt punctuation is not stripped');
pc_test(pc_hashtag_from_prompt('Belonging', 'ArtFri')['display'] === 'ArtFriBelonging',
    'prompt hashtag ignores the brand prefix');
pc_test(pc_text_has_tag("I never lost you.\n\n#PhotoFriBelonging #graffiti", 'photofribelonging'),
    'Pixelfed REST captions do not match the challenge hashtag');
pc_test(!pc_text_has_tag('#PhotoFriBelongingExtra', 'photofribelonging'),
    'challenge hashtag matching accepts a longer lookalike tag');

// --- SCHEDULE A PROMPT: a specific Friday maps to the same 50-hour window pc_window() derives ---
$fw = pc_window_for_friday('2026-09-04');            // a Friday
$pw = pc_window($settings, strtotime('2026-09-04 12:00:00 UTC'));
pc_test($fw !== null, 'pc_window_for_friday rejected a valid Friday');
pc_test($fw['start'] === '2026-09-03 10:00:00', 'Friday window start is not Thursday 10:00 UTC');
pc_test($fw['end'] === '2026-09-05 12:00:00', 'Friday window end is not Saturday 12:00 UTC');
pc_test($fw['start'] === $pw['start'] && $fw['end'] === $pw['end'] && $fw['week_key'] === $pw['week_key'],
    'pc_window_for_friday disagrees with the live pc_window() weekly math');
pc_test(pc_window_for_friday('2026-09-02')['friday'] === '2026-09-04',
    'a mid-week date does not snap to that week\'s Friday');
pc_test(pc_window_for_friday('not-a-date') === null, 'an unparseable date was not rejected');

$photo = file_get_contents(__DIR__ . '/../core/photochallenge.php');
$cron = file_get_contents(__DIR__ . '/../cron-fediverse.php');
$sv = file_get_contents(__DIR__ . '/../core/fediverse.php');
$schema = file_get_contents(__DIR__ . '/../database/schema/snapsmack_canonical.sql');
$htaccess = file_get_contents(__DIR__ . '/../core/htaccess-template');
$admin = file_get_contents(__DIR__ . '/../smack-photochallenge.php');
$sidebar = file_get_contents(__DIR__ . '/../core/sidebar-photochallenge.php');
$admin_header = file_get_contents(__DIR__ . '/../core/admin-header.php');
$admin_geometry = file_get_contents(__DIR__ . '/../assets/css/admin-theme-geometry-master.css');
$prompt_js = file_get_contents(__DIR__ . '/../assets/js/smack-prompt-schedule.js');
$menu = file_get_contents(__DIR__ . '/../smack-menu.php');
$header = file_get_contents(__DIR__ . '/../core/header.php');
$board = file_get_contents(__DIR__ . '/../photochallenge-board.php');
$board_layout_css = file_get_contents(__DIR__ . '/../assets/css/photochallenge-board-layouts.css');
$installer = file_get_contents(__DIR__ . '/../install.php');
$fedup = file_get_contents(__DIR__ . '/../fedup.php');
$packager = file_get_contents(__DIR__ . '/../smack-central/sc-release.php');

foreach (['pc_participants', 'pc_hall_of_fame', 'pc_engagement', 'pc_outbound_boosts', 'pc_window_notices'] as $table) {
    pc_test(str_contains($schema, "CREATE TABLE IF NOT EXISTS `{$table}`"), "{$table} is absent from canonical schema");
}
pc_test(str_contains($schema, 'CREATE TABLE IF NOT EXISTS `pc_entry_failures`')
    && str_contains($photo, 'function pc_recover_tagged_entries')
    && str_contains($photo, 'function pc_failed_entry_dm_drafts')
    && str_contains($photo, 'function pc_latest_recovery_results')
    && !str_contains($admin, 'value="notify_failed_entries"'),
    'missed-entry recovery, durable failure logging, or resubmit notification is absent');
// SS-1337: the per-actor depth was a hardcoded 12 and hid entries more than
// twelve posts down. It is now PC_RECOVERY_POSTS_PER_ACTOR; the depth itself
// is proven behaviourally in tests/photochallenge-recovery-scan-depth.php.
pc_test(str_contains($photo, 'pc_rescan_participants($pdo,$settings,PC_RECOVERY_POSTS_PER_ACTOR,true,$tag,$actor_offset,$actor_limit)')
    && str_contains($photo, 'array_merge($rows, $participant_scan[\'rows\'])')
    && str_contains($photo, 'pc_participant_recent_posts($actor, $outbox, $settings, $per_actor)')
    && str_contains($photo, 'sv_masto_statuses($host, $username, $max)')
    && str_contains($photo, '/api/pixelfed/v1/accounts/')
    && str_contains($photo, 'SELECT actor_url,handle FROM pc_participants')
    && str_contains($photo, "UPDATE snap_ap_timeline SET actor_handle=? WHERE object_id=? AND actor_handle=''" )
    && str_contains($photo, "'participant_unreadable'")
    && str_contains($admin, 'every active participant&rsquo;s own outbox'),
    'recovery does not merge hashtag, participant outbox, and Pixelfed public-status discovery');
pc_test(str_contains($admin, "data.set('pc_recover_batch', '1')")
    && str_contains($admin, "data.set('actor_offset', String(offset))")
    && str_contains($admin, 'session_write_close()')
    && str_contains($photo, 'array_slice($rows, max(0, $actor_offset), $actor_limit)')
    && str_contains($photo, "state='active' ORDER BY actor_url")
    && !str_contains($photo, "state='active' ORDER BY id")
    && str_contains($photo, 'Could not list challenge participants for recovery.'),
    'admin recovery must scan participants in bounded requests without holding the session lock');
pc_test(str_contains($admin, 'EXTEND UNTIL &mdash; close automatically')
    && str_contains($admin, "value=\"extend_window_24\"")
    && str_contains($admin, "modify('+24 hours')")
    && str_contains($admin, 'EXTEND 24 HOURS')
    && str_contains($admin, 'LATEST RECOVERY RECEIPT')
    && str_contains($schema, '`run_token` varchar(32)'),
    'one-click extension, automatic extension deadline, or per-post recovery receipt is absent');
foreach (['pc_on_follow', 'pc_on_leave', 'pc_record_like', 'pc_record_boost', 'pc_remove_engagement'] as $hook) {
    pc_test(str_contains($sv, $hook), "FEDIVERSE is missing {$hook} integration");
}
pc_test(str_contains($sv, 'rtrim(sv_actor_url($settings)')
    && str_contains($sv, 'rtrim(sv_profile_url($settings)')
    && str_contains($sv, 'in_array($follow_object, $our_actor_ids, true)'),
    'GoToSocial profile-URL Follow objects are silently discarded');
pc_test(str_contains($sv, 'IGNORED: Follow object is not this actor')
    && str_contains($sv, 'IGNORED: signing actor has no inbox')
    && str_contains($sv, 'REJECTED: activity actor does not match signing actor'),
    'Follow compatibility failures are still invisible in the inbox diagnostic');
pc_test(str_contains($photo, 'SELECT id, week_key'), 'Hall of Fame rows omit the admin toggle id');
pc_test(str_contains($photo, 'tags_json'), 'board does not require structured ActivityPub hashtags');
pc_test(str_contains($photo, "if (\$handle === '')")
    && str_contains($photo, "rawurldecode((string)end(\$parts))")
    && str_contains($photo, "\$handle = \$username . '@' . \$host"),
    'board does not recover a truthful handle from canonical actor URLs when legacy labels are blank');
pc_test(str_contains($photo, "photochallenge_entry_limit'] ?? 5"),
    'per-author entry cap no longer defaults to five');
pc_test(str_contains($photo, "SUM(status='active' AND horsconcours=0)")
    && str_contains($photo, 'MAX(admission_number)')
    && str_contains($photo, 'if (!$hc && $entry_limit > 0 && (int)$counts[1] >= $entry_limit)')
    && str_contains($photo, 'uq_pc_admission_slot'),
    'entry cap must retain its configured competitive slots without counting withdrawn or hors-concours entries');
pc_test(str_contains($installer, "'photo-challenge', 'daily-photo', 'mirror-project', 'smackcast'")
    && str_contains($installer, '\'photochallenge_entry_limit\'=> $install_profile === \'mirror-project\' ? \'0\' : \'5\''),
    'Mirror Project is absent from FEDISTRUCTURE install profiles or is not configured for unlimited contributions');
pc_test(str_contains($photo, "if (!\$win['open'] && !\$hc)")
    && str_contains($photo, "if (!\$hc && (\$published < \$win['start'] || \$published >= \$win['end']))"),
    'hors-concours posts must remain admissible after the competitive window closes');
pc_test(str_contains($photo, "\$outside_window && !pc_note_has_tag(\$object, 'horsconcours')")
    && strpos($photo, "pc_note_has_tag(\$object, 'horsconcours')") > strpos($photo, "if (!is_array(\$object) || empty(\$object['id']))"),
    'recovery rejects late hors-concours posts before reading their authoritative tags');
pc_test(str_contains($photo, "JOIN pc_participants p ON p.actor_url=t.actor_url")
    && str_contains($photo, "p.state='active'"),
    'board admission is not restricted to active participants');
pc_test(str_contains($photo, "(int)\$row['is_boost'] !== 0"), 'admission permits boosted posts as entries');
pc_test(str_contains($photo, 'pc_admissions') && str_contains($photo, "a.status='active'"),
    'board is not driven by the durable admission ledger');
pc_test(str_contains($photo, 'pc_cron_maintain') && str_contains($photo, 'finalized_at IS NULL'),
    'ended rounds are not finalized automatically');
pc_test(str_contains($photo, 'check_failures') && str_contains($photo, '$failures >= 3'),
    'link gardening does not distinguish a transient origin failure from deletion');
pc_test(str_contains($photo, "(int)(\$row['sensitive'] ?? 0) !== 0"),
    'sensitive/CW entries are not rejected');
pc_test(str_contains($photo, 'pc_withdraw_actor_admissions') && str_contains($photo, 'sv_unboost_remote'),
    'leave/block does not withdraw entries and undo challenge boosts');
pc_test(str_contains($schema, '`follow_owned` tinyint(1)')
    && str_contains($photo, 'SET follow_owned=1 WHERE actor_url=?')
    && str_contains($photo, 'p.follow_owned=1')
    && !str_contains($photo, 'SELECT id FROM snap_ap_following WHERE actor_url=? LIMIT 1'),
    'PhotoFriday can erase an ordinary pre-existing follow when a participant leaves');
pc_test(str_contains($photo, 'boost_activity_id') && str_contains($photo, 'pc_entry_object_id'),
    'engagement on the challenge Announce is not normalized to the admitted object');
pc_test(str_contains($photo, 'pc_blocklist') && str_contains($photo, 'pc_is_blocked'),
    'actor/domain moderation blocklist is not enforced at admission');
pc_test(str_contains($photo, 'count($media) !== 1'), 'board does not enforce exactly one image');
pc_test(str_contains($photo, 'sv_boost_remote(')
    && str_contains($sv, 'pc_maybe_boost_entry'),
    'qualified original entries are not automatically boosted');
pc_test(str_contains($sv, "'to'        => ['https://www.w3.org/ns/activitystreams#Public']")
    && str_contains($sv, "'cc'        => \$wl['actors']"),
    'contained test boosts are not publicly addressed for Mastodon/GoToSocial interoperability');
pc_test(str_contains($photo, 'pc_notice_closed_window')
    && str_contains($photo, "'outside_window','Held for review; no DM was sent.'")
    && !str_contains($photo, 'sv_send_dm('),
    'closed-window entries are not held for review without automatically sending a DM');
pc_test(str_contains($admin, 'Thursday 10:00 UTC through Saturday 12:00 UTC'),
    'admin describes a non-canonical challenge window');
foreach (['THE GOOD SHIT', 'Set up by the Feds', 'CHALLENGE ME', 'BORING ASS STUFF'] as $heading) {
    pc_test(str_contains($sidebar, $heading), "photo challenge sidebar is missing {$heading}");
}
foreach (['Categories', 'Albums', 'Collections', 'Blogroll', 'User Manual',
          'Community Forum', 'Big Wheel', 'Pimpmobile'] as $excluded) {
    pc_test(!str_contains($sidebar, $excluded), "photo challenge sidebar exposes {$excluded}");
}
pc_test(str_contains($sidebar, 'Static Pages'), 'photo challenge sidebar is missing static pages');
// The Midnight Lime lock is deliberately gone: a challenge node keeps per-user
// theme selection like every other install. Assert the preference is read
// unconditionally, so the lock cannot be reintroduced unnoticed.
pc_test(str_contains($admin_header, "\$active_theme = \$_SESSION['user_preferred_skin']"),
    'photo challenge admin forces a fixed theme instead of the user preference');
foreach (['smack-stats.php', 'smack-multisite.php'] as $required) {
    pc_test(str_contains($sidebar, $required),
        "photo challenge sidebar is missing {$required}");
}
pc_test(str_contains($installer, "'photo-challenge', 'daily-photo', 'mirror-project', 'smackcast'"),
    'FEDISTRUCTURE installer profiles are missing');
pc_test(str_contains($fedup, 'latest-fedistructure.json')
    && str_contains($fedup, "FEDUP_RELEASE_PUBKEY"),
    'fedup.php is not bound to the signed FEDISTRUCTURE manifest');
pc_test(str_contains($packager, 'snapsmack-fedistructure-')
    && str_contains($packager, 'latest-fedistructure.json'),
    'Release Packager does not publish the FEDISTRUCTURE sibling artifact');
pc_test(str_contains($htaccess, '^board/?$'), 'pretty board route is missing');
pc_test(str_contains($htaccess, '^hall-of-fame/?$'), 'pretty Hall of Fame route is missing');

// --- SCHEDULE A PROMPT: structure ---
pc_test(str_contains($schema, 'CREATE TABLE IF NOT EXISTS `pc_prompts`'),
    'pc_prompts is absent from the canonical schema');
pc_test(str_contains($photo, 'CREATE TABLE IF NOT EXISTS pc_prompts'),
    'pc_ensure_tables does not create pc_prompts on upgraded installs');
pc_test(str_contains($photo, 'function pc_queue_prompt')
    && str_contains($photo, 'function pc_activate_due_prompts')
    && str_contains($photo, 'function pc_cancel_prompt'),
    'prompt scheduler engine functions are missing');
pc_test(str_contains($photo, 'pc_activate_due_prompts($pdo, $settings);   // drop any scheduled prompt'),
    'the cron (pc_cron_maintain) must activate due prompts');
pc_test(strpos($cron, "pc_activate_due_prompts(\$pdo, \$settings)") <
        strpos($cron, 'sv_sweep_new_posts(')
    && strpos($cron, 'sv_sweep_new_posts(') < strpos($cron, 'sv_process_deliveries('),
    'CLI cron must activate and sweep overdue prompt drafts before its first delivery drain');
pc_test(str_contains($photo, 'function pc_sync_active_prompt_tag')
    && str_contains($photo, "submit_start<=UTC_TIMESTAMP()")
    && str_contains($photo, "ORDER BY (submit_end>UTC_TIMESTAMP()) DESC, submit_start DESC")
    && str_contains($photo, "sv_set_setting(\$pdo, \$settings, 'photochallenge_tag', \$hash['tag'])"),
    'the active tag must track the prompt whose submission window is current');
pc_test(str_contains($photo, "if (!\$due) {\n        pc_sync_active_prompt_tag(\$pdo, \$settings);"),
    'active-tag reconciliation must run even when no queued prompt remains to drop');
pc_test(str_contains($photo, "'status'      => 'draft'") && str_contains($photo, 'snap_ingest_image('),
    'the queued card must be ingested as a hidden draft, not published immediately');
pc_test(str_contains($photo, 'INSERT INTO snap_posts') && str_contains($photo, 'INSERT INTO snap_post_images'),
    'the queued card must be post-backed so it federates on drop');
// The drop MUST compare and re-stamp in explicit UTC. The AUTO fediverse sweep
// federates grouped posts by created_at > last-federated marker; a card carrying
// its old queue-time date slips past the marker and never reaches followers
// ("staged, never pushed"). MySQL NOW() may be local time even though prompt
// fields are UTC, so using it can delay the drop by the server's UTC offset.
pc_test(str_contains($photo, "drop_at<=UTC_TIMESTAMP()")
    && str_contains($photo, "SET status='published', created_at=UTC_TIMESTAMP(), updated_at=UTC_TIMESTAMP() WHERE id=?")
    && !str_contains($photo, "drop_at<=NOW()"),
    'prompt activation must compare and stamp in UTC so local MySQL time cannot delay the drop');
pc_test(str_contains($admin, "'queue_prompt'") && str_contains($admin, 'SCHEDULE A PROMPT'),
    'the admin is missing the SCHEDULE A PROMPT panel');
pc_test(str_contains($admin, 'name="pc_caption"')
    && str_contains($admin, 'name="pc_alt"')
    && str_contains($admin, "'caption' => (string)(\$_POST['pc_caption'] ?? '')"),
    'the prompt form must include ordinary post caption and ALT fields');
pc_test(str_contains($photo, "\$caption = trim((string)(\$data['caption'] ?? ''))")
    && str_contains($photo, "if (\$caption !== '') \$parts[] = \$caption;"),
    'the additional caption must be included in the published card body');
// The card body must NOT lead with the bare prompt word or stuff the hashtag
// inline (the card image shows both; the fediverse layer appends the tag once).
pc_test(!str_contains($photo, "return \$prompt\n"), 'card body must not lead with the bare prompt word');
pc_test(str_contains($photo, "'tags'        => \$hash['display']"),
    'the card must be tagged via ingest opts so discovery works without an inline hashtag');
preg_match('/data-section="fediverse"[^>]*>(.*?)<\/ul>/s', $sidebar, $fediverseNav);
preg_match('/data-section="turbo-boost"[^>]*>(.*?)<\/ul>/s', $sidebar, $challengeNav);
pc_test(!str_contains($fediverseNav[1] ?? '', 'href="smack-photochallenge.php"')
    && str_contains($challengeNav[1] ?? '', 'smack-photochallenge.php">Contest &amp; Feed</a>')
    && str_contains($challengeNav[1] ?? '', 'smack-photochallenge-queue.php">Queue Contest Post</a>')
    && str_contains($challengeNav[1] ?? '', 'smack-photochallenge-queued.php">Queued Posts</a>')
    && str_contains($admin, 'id="queue-contest-post"'),
    'Contest & Feed and the two queue task pages must remain under Challenge Me');
pc_test(is_file(__DIR__ . '/../smack-photochallenge-queue.php')
    && is_file(__DIR__ . '/../smack-photochallenge-queued.php'),
    'queue composer and queued-post management must be separate pages');
pc_test(str_contains($admin, 'id="queued-contest-posts"')
    && str_contains($admin, 'No contest posts are queued yet.'),
    'queued-post area must remain visible before the first prompt is queued');
pc_test(str_contains($admin, 'smack-photochallenge-queue.php?edit=')
    && str_contains($admin, "'update_prompt'")
    && str_contains($photo, 'function pc_update_prompt')
    && str_contains($photo, "WHERE id=? AND status='queued'")
    && str_contains($schema, '`caption` text')
    && str_contains($schema, '`alt` varchar(500)'),
    'queued posts must be editable while keeping challenge and post records synchronized');
pc_test(str_contains($admin, 'enctype="multipart/form-data"'),
    'the prompt form cannot upload a card image');
pc_test(str_contains($admin, 'id="pc_drop_at" value="<?php echo $esc($def_drop_value); ?>"')
    && str_contains($prompt_js, 'boost = new Date(promptAt + 7 * 24 * 3600 * 1000)')
    && str_contains($prompt_js, 'windowEl.value = fmtLocal(boost)'),
    'PROMPT POST is primary: setting its date fills the boosting window exactly one week later');
pc_test(str_contains($admin, '1. PROMPT POST')
    && str_contains($admin, '2. BOOSTING WINDOW STARTS AT')
    && str_contains($admin, 'id="pc_window_start"')
    && str_contains($admin, 'name="pc_friday" id="pc_friday"')
    && str_contains($admin, 'CHOOSE WHEN THE CARD PUBLISHES')
    && str_contains($admin, 'exactly one week later')
    && str_contains($photo, 'The target challenge date must be a Friday.')
    && str_contains($prompt_js, 'toFri')
    && str_contains($admin, 'contest Friday is stored automatically'),
    'PROMPT is first, BOOSTING WINDOW second; the contest Friday is derived and Friday-only');
pc_test(str_contains($admin, 'class="pc-file-picker__button"')
    && str_contains($admin, 'class="pc-file-picker__name"')
    && str_contains($admin, 'class="file-input-hidden"')
    && str_contains($admin_geometry, '.pc-file-picker__button')
    && str_contains($prompt_js, "imageNameEl.textContent"),
    'card chooser must use an external-CSS button beside a live filename field');
pc_test(str_contains($admin, 'name="pc_feed_enabled"')
    && str_contains($photo, 'pc_sync_feed_menu')
    && !str_contains($menu, "['id' => 'challenge_feed'")
    && str_contains($header, "=== 'challenge_feed') continue")
    && str_contains($board, '!pc_feed_enabled($settings)'),
    'challenge switch must control /board while the retired Feed item stays out of navigation');
// The board grid now renders via the shared pc_board_embed_html() (in
// core/photochallenge.php) so both /board and the [board] shortcode honor the
// layout choice; the layout class + external layout CSS are emitted there.
pc_test(str_contains($admin, 'name="pc_feed_layout"')
    && str_contains($photo, "grid grid--")
    && str_contains($photo, "photochallenge_feed_layout")
    && str_contains($photo, 'photochallenge-board-layouts.css')
    && str_contains($board_layout_css, '.grid--masonry')
    && !preg_match('/\.grid--masonry\s+\.thumb\s*\{[^}]*aspect-ratio\s*:\s*auto/is', $board_layout_css),
    'challenge feed must offer three-across and external-CSS masonry layouts while every photo remains square');

// Admission owns the window gate. The outbound boost function must obtain an
// active admission before its only sv_boost_remote() call can run.
$admit_pos = strpos($photo, 'function pc_admit_object');
$hc_closed_pos = strpos($photo, "if (!\$win['open'] && !\$hc)", $admit_pos);
$notice_pos = strpos($photo, 'pc_notice_closed_window($pdo,$settings,$row,$win);', $hc_closed_pos);
$closed_return_pos = strpos($photo, 'return null;', $notice_pos);
$boost_fn_pos = strpos($photo, 'function pc_maybe_boost_entry');
$admit_call_pos = strpos($photo, 'pc_admit_object($pdo, $settings, $object_id)', $boost_fn_pos);
$boost_call_pos = strpos($photo, 'sv_boost_remote($pdo, $settings, $object_id)', $admit_call_pos);
pc_test($admit_pos !== false && $hc_closed_pos !== false && $notice_pos !== false
    && $closed_return_pos !== false && $closed_return_pos < $boost_fn_pos
    && $admit_call_pos !== false && $boost_call_pos !== false && $admit_call_pos < $boost_call_pos,
    'a competitive outside-window hashtag post is declined before boosting while hors-concours can pass');
pc_test(str_contains($photo, 'function pc_failed_entry_dm_drafts')
    && str_contains($admin, 'DM DRAFTS &mdash; REVIEW ONLY')
    && str_contains($admin, 'No messages are sent from this page.'),
    'failed-entry messages are not review-only drafts');
pc_test(str_contains($admin, "action === 'reopen_round'")
    && str_contains($admin, 'name="action" value="reopen_round"')
    && !str_contains($admin, 'reopen_week_key')
    && !str_contains($admin, 'reopen_start')
    && str_contains($admin, 'name="reopen_until"')
    && str_contains($admin, 'value="open"')
    && str_contains($admin, '>REOPEN</button>'),
    'closed photo challenge is missing explicit server-derived REOPEN control with closing-time / keep-open choices');
$reopen_extended = pc_window([
    'photochallenge_window_mode'    => 'extended',
    'photochallenge_open_since'     => '2026-09-03 10:00:00',
    'photochallenge_open_week_key'  => '2026-W36',
    'photochallenge_extended_until' => '2026-09-06 12:00:00',
], strtotime('2026-09-05 18:00:00 UTC'));
$reopen_open = pc_window([
    'photochallenge_window_mode'   => 'open',
    'photochallenge_open_since'    => '2026-09-03 10:00:00',
    'photochallenge_open_week_key' => '2026-W36',
], strtotime('2026-09-10 18:00:00 UTC'));
pc_test($reopen_extended['open'] === true && $reopen_extended['week_key'] === '2026-W36'
    && $reopen_open['open'] === true && $reopen_open['week_key'] === '2026-W36',
    'reopening a closed round via extended or open mode must show OPEN and preserve week_key');

if ($failures) {
    fwrite(STDERR, "FAIL\n- " . implode("\n- ", $failures) . "\n");
    exit(1);
}
echo "PASS: Photo Challenge build regression suite\n";
// ===== SNAPSMACK EOF =====
