<?php
declare(strict_types=1);

/**
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 * Missing or different = truncated/corrupted. Restore before saving.
 */

require_once dirname(__DIR__) . '/core/public-controller.php';

$source = (string)file_get_contents(dirname(__DIR__) . '/core/public-controller.php');
foreach (['$_GET', '$_POST', '$_REQUEST', '$_SERVER', 'header(', 'http_response_code(', 'setcookie(', '$pdo'] as $forbidden) {
    if (str_contains($source, $forbidden)) throw new RuntimeException("Public controller owns ambient authority: {$forbidden}");
}
foreach (['landing', 'photo', 'post', 'archive', 'page', 'blogroll', 'search', 'hashtag', 'albums', 'collections', 'collection'] as $route) {
    if (!str_contains($source, "'{$route}'")) throw new RuntimeException("Public route is not centralized: {$route}");
}

$parsed = snapsmack_public_parse_request([
    'route' => ['not-a-string'], 'slug' => '../../etc/passwd', 'id' => -4,
    'page' => PHP_INT_MAX, 'query' => str_repeat('x', 500),
]);
if ($parsed['route'] !== 'landing' || $parsed['slug'] !== '' || $parsed['id'] !== 0 || $parsed['page'] !== 100000) {
    throw new RuntimeException('Request parser did not fail closed and bound numeric input.');
}
if (strlen($parsed['query']) > 200) throw new RuntimeException('Search input is unbounded.');
$missing = snapsmack_public_parse_request(['route' => 'made-up']);
if ($missing['route'] !== 'not_found') throw new RuntimeException('Unknown route did not become not_found.');
$valid = snapsmack_public_parse_request(['route' => 'post', 'slug' => 'hello-world', 'id' => '7', 'page' => '2']);
if ($valid !== ['route' => 'post', 'slug' => 'hello-world', 'id' => 7, 'page' => 2,
    'category_id' => 0, 'album_id' => 0,
    // SS-1290: the archive filter bar's selections, empty lists when none.
    'filters' => ['cat' => [], 'alb' => [], 'col' => [], 'usr' => []],
    'query' => '', 'sort' => '']) {
    throw new RuntimeException('Valid request normalization changed unexpectedly.');
}
// 'sort' joined the request in 0.7.904D for the collections route. It is
// validated against a fixed list at the boundary like everything else here,
// so anything unrecognised must come out empty rather than reach a query.
$sorted = snapsmack_public_parse_request(['route' => 'collections', 'sort' => 'newest']);
if (($sorted['sort'] ?? null) !== 'newest') {
    throw new RuntimeException('A known sort did not survive request parsing.');
}
$junk = snapsmack_public_parse_request(['route' => 'collections', 'sort' => "'; DROP TABLE"]);
if (($junk['sort'] ?? null) !== '') {
    throw new RuntimeException('An unknown sort was not discarded at the boundary.');
}
$entry = (string)file_get_contents(dirname(__DIR__) . '/index.php');
if (!str_contains($entry, "'/style.css?v=' . rawurlencode(\$_active_skin_version)")) {
    throw new RuntimeException('Strict skin stylesheet URL is not versioned by the installed skin manifest.');
}
if (!str_contains($entry, "\$_GET['slug'] ?? (\$_GET['s'] ?? '')")) {
    throw new RuntimeException('Legacy ?s=<slug> image links no longer enter the strict public controller.');
}
if (str_contains($entry, "_cms_full_landing") || str_contains($entry, "['posts_per_page'] = 5000")) {
    throw new RuntimeException('Public entry point still expands a progressive feed into one enormous response.');
}
foreach (['game-on', 'instant-camera'] as $skin) {
    $manifest = json_decode((string)file_get_contents(dirname(__DIR__) . '/skins/' . $skin . '/manifest.json'), true);
    if (!in_array('smack-progressive-reveal', $manifest['require_scripts'] ?? [], true)) {
        throw new RuntimeException("{$skin} no longer declares the shared progressive-reveal capability.");
    }
}
$repository = (string)file_get_contents(dirname(__DIR__) . '/core/public-repository.php');
if (!str_contains($repository, '[max(1, min(100, $limit)), max(0, $offset)]')) {
    throw new RuntimeException('Public repository no longer enforces the bounded landing-page ceiling.');
}
foreach (['snap_image_tags', 'snap_tags', 'snap_image_album_map', 'snap_albums', 'snap_image_cat_map', 'snap_categories'] as $searchTable) {
    if (!str_contains($repository, $searchTable)) {
        throw new RuntimeException("Public photograph search lost {$searchTable} matching.");
    }
}
echo "Public service/controller boundary regression passed.\n";
// ===== SNAPSMACK EOF =====
