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
$check('the home address serves index.php', str_contains($script, '"/ /index.php 200\n"'));
$check('the source folder is never written to', str_contains($script, "rs_copy_tree(\$src, \$work)") && !str_contains($script, 'file_put_contents("$src'));

$wf = (string)file_get_contents($root . '/.github/workflows/snapsmack-ca-pages.yml');
$check('the workflow builds with the render script', str_contains($wf, 'php tools/_build/render-snapsmack-ca-static.php dist'));
$check('the workflow cannot deploy (deploy job is if: false)', (bool)preg_match('/\n  deploy:\n(?:.*\n){0,2}    if: false/', $wf));
$check('the workflow only reads the repository', str_contains($wf, "permissions:\n  contents: read"));

echo "\n" . ($fails === [] ? "ALL PASS ({$checks} checks)\n" : count($fails) . " FAILED of {$checks}\n");
exit($fails === [] ? 0 : 1);
// ===== SNAPSMACK EOF =====
