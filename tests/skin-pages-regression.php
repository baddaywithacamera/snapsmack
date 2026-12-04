<?php
declare(strict_types=1);

/**
 * SS-1788 — skin pages: a skin may serve a standalone page at its own address.
 *
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 *
 * EXECUTED: the real snapsmack_skin_page_template() and
 * snapsmack_skin_page_lines() against scratch manifests, the probe-guard list
 * read from the real core/htaccess-template, and the real manifest normaliser
 * keeping "pages". SOURCE: the front controller calls the hook before the page
 * cache, renders through the strict template path, and sends noindex.
 */

$root   = dirname(__DIR__);
$checks = 0;
$fails  = [];
$check  = static function (string $what, bool $ok) use (&$checks, &$fails): void {
    $checks++;
    echo ($ok ? '  PASS  ' : '  FAIL  ') . $what . "\n";
    if (!$ok) { $fails[] = $what; }
};

require_once $root . '/core/skin-pages.php';
require_once $root . '/core/login-address.php';

$manifest = static function (array $pages, array $templates = ['turdpress' => 'turdpress.php'], array $options = []): array {
    return ['pages' => $pages, 'templates' => $templates + ['default' => 'layout.php'], 'options' => $options];
};
$t = static fn(array $m, string $slug): ?string => snapsmack_skin_page_template($m, $slug, dirname(__DIR__));

echo "\n-- a declared page is served --\n";
$check('a skin that declares tp-admin gets its template', $t($manifest(['tp-admin' => 'turdpress']), 'tp-admin') === 'turdpress.php');
$check('a skin that does not declare it gets nothing (the router answers 404)', $t($manifest([]), 'tp-admin') === null);
$check('a declared slug pointing at an undeclared template gets nothing', $t($manifest(['tp-admin' => 'missing']), 'tp-admin') === null);
$check('a template that is not a plain .php file name gets nothing',
    $t($manifest(['x-page' => 'evil'], ['evil' => '../core/db.php']), 'x-page') === null
    && $t($manifest(['x-page' => 'evil'], ['evil' => 'page.html']), 'x-page') === null);

echo "\n-- addresses a skin may not take --\n";
$check('a slug outside [a-z0-9-], too long, or with an edge hyphen is refused',
    $t($manifest(['Bad' => 'turdpress']), 'Bad') === null
    && $t($manifest(['a/b' => 'turdpress']), 'a/b') === null
    && $t($manifest(['-x' => 'turdpress']), '-x') === null
    && $t($manifest([str_repeat('a', 33) => 'turdpress']), str_repeat('a', 33)) === null);
$reserved = array_values(array_diff(snapsmack_login_reserved(), SNAPSMACK_SKIN_PAGE_RESERVED_EXCEPT));
$taken = [];
foreach ($reserved as $slug) {
    if ($t($manifest([$slug => 'turdpress']), $slug) !== null) $taken[] = $slug;
}
$check('no reserved core route or login name can be a skin page (' . count($reserved) . ' tried)', $taken === []);
$check('tp-admin is the one reserved name a skin may use, and only because it is listed as the exception',
    SNAPSMACK_SKIN_PAGE_RESERVED_EXCEPT === ['tp-admin'] && in_array('tp-admin', snapsmack_login_reserved(), true));
$probe = snapsmack_skin_page_probe_prefixes(dirname(__DIR__));
$check('the probe-guard list is read from the real htaccess template (' . count($probe) . ' prefixes)',
    count($probe) >= 20 && in_array('wp-login.php', $probe, true) && in_array('phpmyadmin', $probe, true));
$check('a slug starting with a probe-guard prefix is refused',
    $t($manifest(['phpmyadmin-x' => 'turdpress']), 'phpmyadmin-x') === null
    && $t($manifest(['cgi-binx' => 'turdpress']), 'cgi-binx') === null);
$check('smack- and snap- prefixes are refused',
    $t($manifest(['smack-fun' => 'turdpress']), 'smack-fun') === null
    && $t($manifest(['snap-fun' => 'turdpress']), 'snap-fun') === null);

echo "\n-- a page that names core scripts of its own --\n";
if (!defined('BASE_URL')) define('BASE_URL', 'https://example.test/');
$objectPage = ['pages' => ['tp-admin' => ['template' => 'turdpress', 'require_scripts' => ['smack-next-item', 'no-such-handle']]],
    'templates' => ['turdpress' => 'turdpress.php'], 'require_scripts' => ['smack-community', 'smack-tile-like']];
$check('the object form names its template the same way the string form does', $t($objectPage, 'tp-admin') === 'turdpress.php');
$check('an object with no template gets nothing', $t(['pages' => ['tp-admin' => ['require_scripts' => ['smack-next-item']]], 'templates' => ['turdpress' => 'turdpress.php']], 'tp-admin') === null);
$pageAssets = snapsmack_skin_page_assets($objectPage, 'tp-admin');
$scriptPaths = array_map(static fn(string $u): string => (string)parse_url($u, PHP_URL_PATH), $pageAssets['scripts']);
$check('the page gets exactly the script it named, resolved by the registry, and an unknown name loads nothing',
    $scriptPaths === ['/assets/js/ss-engine-next-item.js']);
$check('the skin\'s own require_scripts do NOT load on its standalone page', !preg_grep('~community|tile-like~', $pageAssets['scripts']) && $pageAssets['styles'] === []);
$check('a string-form page loads no scripts at all', snapsmack_skin_page_assets($manifest(['tp-admin' => 'turdpress']), 'tp-admin') === ['scripts' => [], 'styles' => []]);
$inventory = require $root . '/core/manifest-inventory.php';
$check('smack-next-item is a registered public handle with its engine file',
    ($inventory['scripts']['smack-next-item']['path'] ?? '') === 'assets/js/ss-engine-next-item.js'
    && is_file($root . '/assets/js/ss-engine-next-item.js'));

echo "\n-- the lines a template is handed --\n";
$lines = snapsmack_skin_page_lines(
    ['options' => ['tp_jokes' => ['type' => 'textarea'], 'title' => ['type' => 'text']]],
    ['tp_jokes' => "ERROR: one.\n\n   \r\nERROR: <b>two</b>\nERROR: three.  ", 'title' => "a\nb"]
);
$check('a textarea option arrives as its trimmed non-empty lines, in order',
    ($lines['tp_jokes'] ?? null) === ['ERROR: one.', 'ERROR: <b>two</b>', 'ERROR: three.']);
$check('only textarea options are split', !array_key_exists('title', $lines));
$check('an unset textarea arrives as an empty list, so the template shows its built-ins',
    snapsmack_skin_page_lines(['options' => ['tp_jokes' => ['type' => 'textarea']]], []) === ['tp_jokes' => []]);

echo "\n-- the manifest keeps the declaration --\n";
$normal = (string)file_get_contents($root . '/core/skin-manifest.php');
$check('"pages" is a kept manifest key, so the normaliser does not drop it', (bool)preg_match("~\\\$array_keys = \\[.*?'pages',.*?\\];~s", $normal));

echo "\n-- the front controller --\n";
$index = (string)file_get_contents($root . '/index.php');
$hookAt  = strpos($index, "snapsmack_skin_page_template(");
$cacheAt = strpos($index, 'page_cache_serve_or_start($settings);');
$check('index.php asks the hook for the ACTIVE skin\'s manifest', str_contains($index, '$_sp_manifest = load_skin_manifest($active_skin);'));
$check('before the page cache, so a skin page is never stored', $hookAt !== false && $cacheAt !== false && $hookAt < $cacheAt);
$check('it renders through the strict template path', str_contains($index, 'snapsmack_render_strict_skin_template(__DIR__ . \'/skins/\' . $active_skin, $_sp_template, $_sp_view)'));
$check('the view carries the page\'s own scripts as registered_assets', str_contains($index, "'registered_assets' => snapsmack_skin_page_assets(\$_sp_manifest, \$_sp_slug),"));
$check('and sends noindex and no-cache', str_contains($index, "header('X-Robots-Tag: noindex, nofollow');") && str_contains($index, "header('Cache-Control: no-cache');"));
$contract = (string)file_get_contents($root . '/core/skin-view-contract.php');
$check('the view keeps response.skin_page', (bool)preg_match("~\\\$allowedResponse = \\[.*?'skin_page',~s", $contract));

echo "\n";
if ($fails) {
    echo 'FAILED (' . count($fails) . " of {$checks}):\n";
    foreach ($fails as $f) { echo "  - $f\n"; }
    exit(1);
}
echo "SS-1788: skin pages hold ({$checks} checks)\n";

// ===== SNAPSMACK EOF =====
