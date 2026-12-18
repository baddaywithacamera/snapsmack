<?php
// SNAPSMACK_EOF_HEADER
// ===== SNAPSMACK EOF ===== follows the last assertion.
//
// Smack Central's Build New Release box lists the newest three stable and the newest three dev
// tags. The stable list stopped at the first three stable tags it met, and the dev list read only
// ten pages of a repo that has more (19 pages on 18 Dec 2026). Run the real functions from
// smack-central/sc-release.php against a fake GitHub that puts the newest tags on the last page.

$root = dirname(__DIR__);
$fail = 0;
$check = static function (bool $ok, string $what, $got = null) use (&$fail): void {
    echo ($ok ? 'PASS ' : 'FAIL ') . $what . ($ok ? '' : '  got: ' . json_encode($got)) . "\n";
    if (!$ok) $fail++;
};

// Take the three functions exactly as written in the page, by matching their braces.
$source = (string)file_get_contents($root . '/smack-central/sc-release.php');
$take = static function (string $name) use ($source): string {
    $start = strpos($source, "function {$name}(");
    if ($start === false) return '';
    $open = strpos($source, '{', $start);
    for ($depth = 0, $i = $open; $i < strlen($source); $i++) {
        if ($source[$i] === '{') $depth++;
        if ($source[$i] === '}' && --$depth === 0) return substr($source, $start, $i - $start + 1);
    }
    return '';
};
$code = '';
foreach (['sc_all_tag_names', 'sc_list_tags', 'sc_list_dev_tags'] as $fn) {
    $body = $take($fn);
    $check($body !== "", "sc-release.php defines {$fn}()");
    $code .= $body . "\n";
}
require_once $root . '/smack-central/sc-release-sequence.php';   // sc_dev_release_number(), the real one
if (!defined('SNAPSMACK_GITHUB_REPO')) define('SNAPSMACK_GITHUB_REPO', 'fixture/repo');

// The fake GitHub: 2,000 tags, oldest first, so the newest stable and dev tags sit on page 20.
$GLOBALS['fixture_tags'] = [];
for ($n = 1; $n <= 1000; $n++) {
    $GLOBALS['fixture_tags'][] = "v0.7.{$n}D";
    $GLOBALS['fixture_tags'][] = "v0.7.{$n}";
}
$GLOBALS['fixture_calls'] = 0;
$GLOBALS['fixture_fail_first'] = false;
function sc_github_get(string $endpoint): array|false {
    $GLOBALS['fixture_calls']++;
    if ($GLOBALS['fixture_fail_first']) return false;
    parse_str((string)parse_url('https://x/' . $endpoint, PHP_URL_QUERY), $q);
    return array_map(static fn(string $t): array => ['name' => $t],
        array_slice($GLOBALS['fixture_tags'], ((int)$q['page'] - 1) * (int)$q['per_page'], (int)$q['per_page']));
}
eval($code);

$check(sc_list_tags() === ['v0.7.1000', 'v0.7.999', 'v0.7.998'], 'the stable list is the newest three, though they are on the last of 20 pages', sc_list_tags());
$check(sc_list_dev_tags() === ['v0.7.1000D', 'v0.7.999D', 'v0.7.998D'], 'the dev list is the newest three, past the old ten-page limit', sc_list_dev_tags());
$check($GLOBALS['fixture_calls'] === 21, 'every page is read once per request and shared by both lists (20 full pages and the empty 21st)', $GLOBALS['fixture_calls']);

// A failed first page is still told apart from an empty list. (A fresh process, so nothing is cached.)
$probe = <<<'PHP'
$GLOBALS['fixture_fail_first'] = true;
echo json_encode(['stable' => sc_list_tags(), 'dev' => sc_list_dev_tags()]);
PHP;
$runner = tempnam(sys_get_temp_dir(), 'sctags');
$script = "<?php\nrequire_once " . var_export($root . '/smack-central/sc-release-sequence.php', true) . ";\n"
    . "define('SNAPSMACK_GITHUB_REPO', 'fixture/repo');\n"
    . "function sc_github_get(string \$e): array|false { return \$GLOBALS['fixture_fail_first'] ? false : []; }\n"
    . $code . "\n" . $probe . "\n";
file_put_contents($runner, $script);
$out = json_decode((string)shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($runner)), true);
@unlink($runner);
$check(is_array($out) && $out['stable'] === false && $out['dev'] === [], 'a failed fetch is reported as a failure for stable and as nothing for dev, as before', $out);

echo $fail === 0 ? "PASS Smack Central lists the newest release tags.\n" : "{$fail} check(s) failed.\n";
exit($fail === 0 ? 0 : 1);

// ===== SNAPSMACK EOF =====
