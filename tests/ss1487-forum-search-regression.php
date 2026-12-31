<?php
/**
 * SS-1487 regression: Community Forum has a read-only GET search form wired to
 * GET search?q=...&page=..., displays board/title/date/link, and normalizes
 * SnapSmack -> SNAPSMACK in board descriptions.
 *
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 */
declare(strict_types=1);

$root = dirname(__DIR__);
require_once $root . '/core/forum-post-body.php';

$src = file_get_contents($root . '/smack-forum.php');
$css = file_get_contents($root . '/assets/css/admin-theme-geometry-master.css');
$checks = 0;

$assertTrue = static function (bool $cond, string $msg) use (&$checks): void {
    $checks++;
    if (!$cond) {
        fwrite(STDERR, "FAIL: {$msg}\n");
        exit(1);
    }
};

$assertTrue($src !== false, 'smack-forum.php is readable');
$assertTrue(strpos($src, "elseif (\$view === 'search' && \$search_query !== '')") !== false,
    'view routing handles read-only search view');
$assertTrue(strpos($src, "\$search_endpoint = 'search?q=' . rawurlencode(\$search_query) . '&page=' . \$page;") !== false,
    'search view calls GET search?q=...&page=...');
$assertTrue(strpos($src, '<form method="get" action="smack-forum.php" class="forum-search-form') !== false,
    'forum search form uses GET (no new write surface)');
$assertTrue(strpos($src, '<input type="hidden" name="view" value="search">') !== false,
    'forum search form submits view=search');
$assertTrue(strpos($src, 'smack-forum.php?view=thread&id=<?php echo $tid; ?>') !== false,
    'search results link to matching threads');
$assertTrue(strpos($src, "str_replace('SnapSmack', 'SNAPSMACK', (string)\$cat['description'])") !== false,
    'board descriptions normalize SnapSmack to SNAPSMACK');
$assertTrue(strpos($src, 'class="forum-search-form mb-20" style=') === false,
    'search form has no inline style attribute');
$assertTrue($css !== false && strpos($css, '.forum-search-form {') !== false,
    'admin stylesheet defines .forum-search-form');

// Behavioural fixture matching GET /api/forum/search response shape (threads + replies, no has_more).
$fixture = [
    'query'   => 'colour',
    'page'    => 1,
    'per_page'=> 20,
    'threads' => [[
        'result_type'   => 'thread',
        'id'            => 42,
        'title'         => 'Thread Hit',
        'excerpt'       => 'Opening post',
        'display_name'  => 'Bob',
        'created_at'    => '2026-12-29 10:00:00',
        'category_name' => 'Showcase',
        'thread_id'     => null,
        'thread_title'  => null,
    ]],
    'replies' => [[
        'result_type'   => 'reply',
        'id'            => 99,
        'title'         => null,
        'excerpt'       => 'Reply body match',
        'display_name'  => 'Alice',
        'created_at'    => '2026-12-30 12:00:00',
        'category_name' => 'General',
        'thread_id'     => 77,
        'thread_title'  => 'Parent Thread Title',
    ]],
];

$norm = snapsmack_forum_normalize_search_response($fixture);
$assertTrue(count($norm['results']) === 2, 'normalizes both threads and replies');
$assertTrue($norm['results'][0]['thread_id'] === 42 && $norm['results'][0]['title'] === 'Thread Hit' && $norm['results'][0]['is_reply'] === false,
    'thread hit preserves id and title');
$assertTrue($norm['results'][1]['thread_id'] === 77 && $norm['results'][1]['title'] === 'Parent Thread Title' && $norm['results'][1]['is_reply'] === true,
    'reply hit resolves thread_id and thread_title when title is null');
$assertTrue($norm['has_more'] === false, 'has_more is false when both arrays are under per_page');

$fullPage = [
    'query'    => 'test',
    'page'     => 1,
    'per_page' => 20,
    'threads'  => [],
    'replies'  => array_fill(0, 20, [
        'result_type'  => 'reply',
        'id'           => 10,
        'title'        => null,
        'thread_id'    => 5,
        'thread_title' => 'Busy Thread',
    ]),
];
$normFull = snapsmack_forum_normalize_search_response($fullPage);
$assertTrue($normFull['has_more'] === true, 'has_more is derived as true when replies count reaches per_page');

echo "PASS: ss1487 forum search regression ({$checks} checks)\n";
// ===== SNAPSMACK EOF =====
