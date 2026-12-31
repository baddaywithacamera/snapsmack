<?php
declare(strict_types=1);
// SNAPSMACK_EOF_HEADER
// Last non-empty line must be: // ===== SNAPSMACK EOF =====
/**
 * The snapsmack.ca static build (tools/_build/render-snapsmack-ca-static.php)
 * may only publish pages a person has put in a group. Every top-level .php in
 * projects/snapsmack-ca is in exactly one group; the server pages are never in
 * a published group; the workflow cannot deploy. Reads the build script's own
 * lists, so a page added to the site without a decision fails here first.
 */
$root = dirname(__DIR__);
$fails = [];
$checks = 0;
$check = static function (string $what, bool $ok) use (&$fails, &$checks): void {
    $checks++;
    echo ($ok ? '  PASS  ' : '  FAIL  ') . $what . "\n";
    if (!$ok) $fails[] = $what;
};

$script = (string)file_get_contents($root . '/tools/_build/render-snapsmack-ca-static.php');
$list = static function (string $const) use ($script): array {
    if (!preg_match('/const ' . $const . ' = \[(.*?)\];/s', $script, $m)) return [];
    preg_match_all("/'([^']+)'/", $m[1], $n);
    return $n[1];
};
$static = $list('STATIC_PAGES');
$live = $list('LIVE_DATA_PAGES');
$server = $list('SERVER_PAGES');
$check('the build script declares all three page groups', $static !== [] && $live !== [] && $server !== []);

$all = array_merge($static, $live, $server);
$check('no page is in two groups', count($all) === count(array_unique($all)));
foreach (['install-manifest.php', 'sc-network-api.php', 'sc-subscribe-redirect.php'] as $page) {
    $check("{$page} stays on the server", in_array($page, $server, true) && !in_array($page, array_merge($static, $live), true));
}

$loose = [];
foreach (glob($root . '/projects/snapsmack-ca/*.php') ?: [] as $f) {
    $name = basename($f);
    if (preg_match('/^faq-[a-z]+\.php$/', $name)) {
        if (in_array($name, $all, true)) $loose[] = "{$name} (a fragment, not a page)";
        continue;
    }
    if (!in_array($name, $all, true)) $loose[] = $name;
}
$check('every top-level page of the site is in a group' . ($loose ? ': ' . implode(', ', $loose) : ''), $loose === []);

foreach ($all as $name) $check("{$name} exists in the site source", is_file($root . '/projects/snapsmack-ca/' . $name));

$check('.php addresses are served as web pages', str_contains($script, '"/*.php\n  Content-Type: text/html; charset=utf-8\n'));
$check('the home address serves index.php', str_contains($script, "'/ /index.php 200'"));
$check('favicon.png, live today, is published', in_array('favicon.png', $list('PLAIN_FILES'), true));
// Every top-level name in the source is placed somewhere, not only .php files.
$placed = array_merge($all, $list('PLAIN_FILES'), $list('PLAIN_DIRS'), $list('NOT_PUBLISHED'));
$unplaced = [];
foreach (scandir($root . '/projects/snapsmack-ca') ?: [] as $name) {
    if ($name === '.' || $name === '..' || preg_match('/^faq-[a-z]+\.php$/', $name)) continue;
    if (!in_array($name, $placed, true)) $unplaced[] = $name;
}
$check('every top-level file and folder is placed' . ($unplaced ? ': ' . implode(', ', $unplaced) : ''), $unplaced === []);
// The old FAQ addresses keep their 301s: the build copies each fragment's own target.
$check('the build writes the FAQ fragments\' 301s into _redirects', str_contains($script, 'rs_fragment_redirects($src)')
    && str_contains($script, '"/{$name} /{$m[1]} 301"'));
foreach (glob($root . '/projects/snapsmack-ca/faq-*.php') ?: [] as $f) {
    $check(basename($f) . ' has a 301 the build can copy',
        (bool)preg_match("/header\\('Location: brass-tacks\\.php#faq-[a-z]+', true, 301\\)/", (string)file_get_contents($f)));
}
$check('the build refuses to empty a folder that is not a previous build', str_contains($script, 'is not empty and is not a previous build'));
$check('the source folder is never written to', str_contains($script, "rs_copy_tree(\$src, \$work)") && !str_contains($script, 'file_put_contents("$src'));

// THE ROUTER. Every installed site calls snapsmack.ca/releases/... by exact
// address; only the origin addresses may run code, and nothing else.
$routes = $list('ORIGIN_ROUTES');
$check('the router covers exactly the addresses that stay on the server',
    $routes === ['/releases/*', '/smack-central/*', '/api/*', '/install-manifest.php', '/sc-network-api.php', '/sc-subscribe-redirect.php']);
$check('the build writes _routes.json from that list and copies the router',
    str_contains($script, "'include' => ORIGIN_ROUTES") && str_contains($script, "copy(\$worker, \"\$out/_worker.js\")"));
$worker = (string)@file_get_contents($root . '/tools/_build/pages/_worker.js');
$check('the router refuses when ORIGIN_BASE is not set', str_contains($worker, 'ORIGIN_BASE is not set') && str_contains($worker, 'status: 502'));
$check('the router never follows a redirect itself', str_contains($worker, "redirect: 'manual'"));
$check('the router always hands back plain bytes (the CMS updater reads latest.json without asking for gzip)',
    str_contains($worker, "out.delete('content-encoding')") && !preg_match('/if \(enc && /', $worker));
$check('a redirect naming the origin is pointed back at the visitor\'s address', str_contains($worker, "out.set('location', url.origin"));
$check('the request body is passed on for writes', str_contains($worker, 'init.body = request.body'));

$wf = (string)file_get_contents($root . '/.github/workflows/snapsmack-ca-pages.yml');
$check('the workflow builds with the render script', str_contains($wf, 'php tools/_build/render-snapsmack-ca-static.php dist'));
$check('the workflow cannot deploy (deploy job is if: false)', (bool)preg_match('/\n  deploy:\n(?:.*\n){0,2}    if: false/', $wf));
$check('every build is compared with the live site, report only',
    str_contains($wf, 'php tools/_build/compare-snapsmack-ca-live.php dist') && str_contains($wf, 'continue-on-error: true'));
$cmp = (string)@file_get_contents($root . '/tools/_build/compare-snapsmack-ca-live.php');
$check('the comparison never writes to either copy and always exits 0', $cmp !== '' && str_contains($cmp, "exit(0);") && !str_contains($cmp, 'file_put_contents($file') && !str_contains($cmp, 'unlink'));
$check('the workflow only reads the repository', str_contains($wf, "permissions:\n  contents: read"));

echo "\n" . ($fails === [] ? "ALL PASS ({$checks} checks)\n" : count($fails) . " FAILED of {$checks}\n");
exit($fails === [] ? 0 : 1);
// ===== SNAPSMACK EOF =====
