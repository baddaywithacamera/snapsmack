<?php
/**
 * Release Packager dev-tag listing (0.7.648D) — GitHub's /tags order is not
 * newest-first; a single-page fetch silently dropped the newest dev tags from
 * the packager dropdown once the repo passed ~650 tags (v0.7.644D–647D went
 * missing, 2026-09-05). The lister must sweep every page.
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 */

$src = file_get_contents(dirname(__DIR__) . '/smack-central/sc-release.php');
$fn  = substr($src, strpos($src, 'function sc_list_dev_tags'), 1600);
// Since 0.7.1047D both lists read every release tag in one request (sc_all_tag_names);
// tests/release-tag-lists-read-every-page-regression.php runs that with the newest tags last.
$all = substr($src, strpos($src, 'function sc_all_tag_names'), 1600);

$fail = 0;
function dt_test(bool $ok, string $message): void {
    global $fail;
    echo ($ok ? "PASS " : "FAIL ") . $message . "\n";
    if (!$ok) $fail++;
}

dt_test(str_contains($fn, 'sc_all_tag_names()'), 'the dev-tag lister reads every release tag, not one page of them');
dt_test(str_contains($all, '/git/matching-refs/tags/v') && !str_contains($all, '$page'), 'every release tag comes in one request, with no page count that could stop short');
dt_test(!str_contains($fn, "per_page=50") && !str_contains($fn, '?: []'), 'the old 50-tag page is gone, and a failed read is not shown as an empty list');

echo $fail === 0 ? "ALL PASS\n" : ("{$fail} FAILURE(S)\n");
exit($fail === 0 ? 0 : 1);

// ===== SNAPSMACK EOF =====
