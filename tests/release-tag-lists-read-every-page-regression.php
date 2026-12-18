<?php
// SNAPSMACK_EOF_HEADER
// ===== SNAPSMACK EOF ===== follows the last assertion.
//
// Smack Central's Build New Release box lists the newest three stable and the newest three dev
// tags. The stable list stopped at the first three stable tags it met, the dev list read only ten
// pages of a repo that has more, and a later page that failed gave a partial list with no error.
// Both now come from one matching-refs answer. Run the real functions from
// smack-central/sc-release.php against a fake GitHub that lists 2,000 tags oldest first, and
// against a refusal and a garbage answer, each in its own process so nothing is remembered.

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
    $check($body !== '', "sc-release.php defines {$fn}()");
    $code .= $body . "\n";
}

// One run of the real functions in a fresh PHP process. $answer is what GitHub sends back:
// 'tags' for 2,000 release tags oldest first (with hotfixes), or a canned refusal or garbage.
$run = static function (string $answer) use ($root, $code): ?array {
    $script = "<?php\n"
        . 'require_once ' . var_export($root . '/smack-central/sc-release-sequence.php', true) . ";   // the real sc_dev_release_number()\n"
        . "define('SNAPSMACK_GITHUB_REPO', 'fixture/repo');\n"
        . '$GLOBALS["calls"] = [];' . "\n"
        . 'function sc_github_get(string $endpoint): array|false {' . "\n"
        . '    $GLOBALS["calls"][] = $endpoint;' . "\n"
        . '    $answer = ' . var_export($answer, true) . ";\n"
        . '    if ($answer === "tags") {' . "\n"
        . '        $refs = [];' . "\n"
        . '        for ($n = 1; $n <= 1000; $n++) { $refs[] = "v0.7.{$n}D"; $refs[] = "v0.7.{$n}"; }' . "\n"
        . '        array_splice($refs, 1997, 0, ["v0.7.999D.1"]);' . "\n"
        . '        $refs[] = "v0.7.1000D.1"; $refs[] = "v0.7.1000D.2";' . "\n"
        . '        return array_map(static fn(string $t): array => ["ref" => "refs/tags/{$t}", "object" => ["type" => "commit"]], $refs);' . "\n"
        . '    }' . "\n"
        . '    if ($answer === "refused") return false;' . "\n"
        . '    if ($answer === "rate-limited") return ["message" => "API rate limit exceeded", "documentation_url" => "https://docs.github.com"];' . "\n"
        . '    if ($answer === "garbage") return [["name" => "v9.9.9"], "x"];' . "\n"
        . '    return [];' . "\n"
        . "}\n"
        . $code . "\n"
        . 'echo json_encode(["stable" => sc_list_tags(), "dev" => sc_list_dev_tags(), "calls" => $GLOBALS["calls"]]);' . "\n";
    $file = tempnam(sys_get_temp_dir(), 'sctags');
    file_put_contents($file, $script);
    $out = (string)shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($file) . ' 2>&1');
    @unlink($file);
    $data = json_decode($out, true);
    return is_array($data) ? $data : ['raw' => $out];
};

$got = $run('tags');
$check(($got['stable'] ?? null) === ['v0.7.1000', 'v0.7.999', 'v0.7.998'], 'the stable list is the newest three, though GitHub lists them last', $got['stable'] ?? $got);
$check(($got['dev'] ?? null) === ['v0.7.1000D.2', 'v0.7.1000D.1', 'v0.7.1000D'], 'the dev list is the newest three, hotfixes after their build, by the real release order', $got['dev'] ?? $got);
$check(($got['calls'] ?? null) === ['repos/fixture/repo/git/matching-refs/tags/v'], 'when GitHub answers, both lists come from ONE request for every tag starting with v', $got['calls'] ?? $got);

foreach (['refused' => 'GitHub cannot be reached', 'rate-limited' => 'GitHub refuses with its own message (a rate limit)', 'garbage' => 'the answer is not a list of tag refs'] as $answer => $when) {
    $got = $run($answer);
    $check(array_key_exists('stable', $got) && $got['stable'] === false && $got['dev'] === false,
        "when {$when}, both lists report a failure, never an empty or partial list", $got);
    $check(count($got['calls'] ?? []) === 2, "when {$when}, the page asks GitHub twice, once per list (one request holds only when it works)", $got['calls'] ?? $got);
}
$got = $run('none');
$check(($got['stable'] ?? null) === [] && ($got['dev'] ?? null) === [], 'a repo with no release tags at all gives two empty lists, which the page explains', $got);

// The page shows the dev list's failure as the same plain error the stable list uses.
$check((bool)preg_match('/elseif \(\$dev_tags === false\): \?>\s*<div class="sc-alert sc-alert--error">\s*Could not reach GitHub/', $source),
    'the Build New Release box shows a failed dev list as an error, not as "No D-suffix tags found"');

echo $fail === 0 ? "PASS Smack Central lists the newest release tags from one request.\n" : "{$fail} check(s) failed.\n";
exit($fail === 0 ? 0 : 1);

// ===== SNAPSMACK EOF =====
