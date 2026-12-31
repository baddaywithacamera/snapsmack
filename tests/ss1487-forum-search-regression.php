<?php
/**
 * SS-1487 regression: Community Forum has a read-only GET search form wired to
 * GET search?q=...&page=..., displays board/title/date/link, and normalizes
 * SnapSmack -> SNAPSMACK in board descriptions.
 */
declare(strict_types=1);

$root = dirname(__DIR__);
$src = file_get_contents($root . '/smack-forum.php');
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

echo "PASS: ss1487 forum search regression ({$checks} checks)\n";
