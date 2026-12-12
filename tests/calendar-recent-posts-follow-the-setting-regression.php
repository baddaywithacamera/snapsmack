<?php
declare(strict_types=1);
/**
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 */
/**
 * SS-1912: RECENT POSTS LISTED shows that many recent posts in the calendar.
 *
 * Since 0.7.159 the calendar script asked api-calendar.php for 5 posts and
 * never drew the list, whatever the owner set (5-20). The count already
 * reached the page (public-config.php, SMACK_CONFIG.calendar.postCount) and
 * the endpoint already returned recent_posts. Measured in Chromium on the
 * live archive with the fixed script: counts 10 (his), 7 and 15 asked for and
 * drew 10, 7 and 15 (opaudits/evidence/1040d-archive-controls/).
 */
$root = dirname(__DIR__);
$fail = 0;
function crp(bool $ok, string $what): void { global $fail; echo ($ok ? '  ok    ' : '  FAIL  ') . $what . "\n"; if (!$ok) $fail++; }
$js  = (string)@file_get_contents($root . '/assets/js/ss-engine-calendar.js');
$cfg = (string)@file_get_contents($root . '/core/public-config.php');
$api = (string)@file_get_contents($root . '/api-calendar.php');
crp(str_contains($cfg, "'postCount' => (int)(\$settings['calendar_post_count'] ?? 10)"), 'the owner\'s count reaches the page config');
crp(str_contains($api, "'recent_posts' => \$recent_posts") && str_contains($api, "(int)(\$_GET['count']  ?? 10)"), 'the endpoint returns recent_posts for the asked count');
crp(!str_contains($js, "'&count=5'"), 'the script no longer asks for a fixed 5');
crp(str_contains($js, "'&count='   + encodeURIComponent(recentCount())"), 'it asks for the owner\'s count');
crp((bool)preg_match('/function recentCount\(\)\s*\{[^}]*cfg\.postCount[^}]*Math\.max\(5, Math\.min\(20, n\)\)/s', $js), 'the count is the setting, held to the control\'s 5-20');
// SS-1916: the block is built first and appended only when a post survives
// (no bare "Recent" heading); calendar-recent-posts-edges-browser.cjs drives it.
crp(str_contains($js, 'var recent = buildRecentBlock(data.recent_posts);')
    && str_contains($js, 'if (recent) calBody.appendChild(recent);'), 'the list is drawn under the months');
$recentFn = preg_match('/function buildRecentBlock\(posts\) \{([\s\S]*?)\n    function loadData/', $js, $rm) ? $rm[1] : '';
crp($recentFn !== '' && str_contains($recentFn, 'link.textContent = String(post.title') && !str_contains($recentFn, 'innerHTML'), 'titles go in as text, never as HTML');
echo $fail === 0 ? "Calendar recent posts follow the setting: PASS\n" : "Calendar recent posts follow the setting: FAIL ({$fail}).\n";
exit($fail === 0 ? 0 : 1);

// ===== SNAPSMACK EOF =====
