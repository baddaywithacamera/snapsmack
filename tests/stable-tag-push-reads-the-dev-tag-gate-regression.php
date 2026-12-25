<?php
declare(strict_types=1);
/**
 * SS-2049: a stable tag pushes when it sits on a correct candidate above a dev
 * tag whose stable gate passes, with no note carried by hand.
 *
 * promote-stable checks the stable gate note on the DEV-TAG commit and then
 * tags the candidate, one commit above it. The pre-push hook asked about the
 * tag's OWN commit, which has no note, and refused the push for 0.7.1046 and
 * 0.7.1051; the note had to be carried onto the candidate by hand.
 *
 * This drives the REAL .githooks/pre-push against a throwaway repository, with
 * the ref list git would hand it, and checks both directions:
 *   - a correct candidate on a dev tag with a passing note pushes;
 *   - a candidate with any other edit, a candidate not sitting on the dev tag,
 *     a dev tag whose note does not pass, and a stable tag pointing elsewhere
 *     are all refused, for that reason;
 *   - a carried note on the candidate still works (the old route).
 *
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 */

$root = dirname(__DIR__);
$failures = [];
$checks = 0;
$check = static function (bool $ok, string $what) use (&$failures, &$checks): void {
    $checks++;
    echo ($ok ? 'PASS ' : 'FAIL ') . $what . "\n";
    if (!$ok) $failures[] = $what;
};

$tmp = sys_get_temp_dir() . '/snapsmack-ss2049-' . bin2hex(random_bytes(6));
mkdir($tmp, 0775, true);
$rmtree = static function (string $path) use (&$rmtree): void {
    if (!is_dir($path)) return;
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
             RecursiveIteratorIterator::CHILD_FIRST) as $item) {
        @chmod($item->getPathname(), 0777);
        $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
    }
    @rmdir($path);
};
register_shutdown_function(static function () use ($tmp, $rmtree): void { $rmtree($tmp); });

$run = static function (array $args, string $cwd, string $stdin = '', array $env = []): array {
    $cmd = implode(' ', array_map('escapeshellarg', $args));
    $p = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $cwd,
        $env === [] ? null : ($env + getenv()));
    if (!is_resource($p)) return [127, 'could not start: ' . $cmd];
    fwrite($pipes[0], $stdin);
    fclose($pipes[0]);
    $out = (string)stream_get_contents($pipes[1]) . "\n" . (string)stream_get_contents($pipes[2]);
    fclose($pipes[1]); fclose($pipes[2]);
    return [proc_close($p), trim($out)];
};
$git = static fn (array $args) => $run(array_merge(['git'], $args), $tmp);

$git(['init', '--quiet', '--initial-branch=dev']);
$git(['config', 'user.name', 'SS-2049 Test']);
$git(['config', 'user.email', 'ss2049@example.invalid']);
$git(['config', 'commit.gpgsign', 'false']);

// What release-flow.php needs to answer the gate, as the hook test copies it.
foreach (['tools/release-flow.php', 'tools/_build/stable-candidate-check.php', 'core/version-series.php',
          'tools/_build/release-demo-parity.php', 'tools/_build/release-admin-pixels.php',
          'tools/_build/admin-inline-styles.php'] as $rel) {
    if (!is_dir(dirname($tmp . '/' . $rel))) mkdir(dirname($tmp . '/' . $rel), 0775, true);
    copy($root . '/' . $rel, $tmp . '/' . $rel);
}
mkdir($tmp . '/tools/browser-tests/baselines/admin', 0775, true);
for ($i = 1; $i <= 15; $i++) file_put_contents($tmp . "/tools/browser-tests/baselines/admin/shot-{$i}.png", "fixture {$i}");
file_put_contents($tmp . '/tools/browser-tests/baselines/admin/environment.json', '{"chrome":"fixture"}');
require_once $root . '/tools/_build/release-admin-pixels.php';
$adminSha = rf_admin_pixel_baseline_sha256($tmp . '/tools/browser-tests/baselines/admin');
mkdir($tmp . '/skins/testskin', 0775, true);
file_put_contents($tmp . '/skins/testskin/manifest.json', json_encode(['name' => 'testskin']));

$V = '0.7.946';
$constants = static fn (string $v): string =>
    "<?php\ndefine('SNAPSMACK_VERSION', 'Alpha {$v}');\ndefine('SNAPSMACK_VERSION_SHORT', '{$v}');\n";

/** Commit the working tree with these files changed, on $parent; no hooks run (commit-tree). */
$commit = static function (array $files, ?string $parent, string $msg) use ($tmp, $git): string {
    foreach ($files as $rel => $body) {
        if (!is_dir(dirname($tmp . '/' . $rel))) mkdir(dirname($tmp . '/' . $rel), 0775, true);
        file_put_contents($tmp . '/' . $rel, $body);
    }
    $git(['add', '-A']);
    [, $tree] = $git(['write-tree']);
    [, $sha] = $git(array_merge(['commit-tree', trim($tree), '-m', $msg], $parent ? ['-p', $parent] : []));
    return trim($sha);
};
$note = static function (string $sha, array $data) use ($tmp, $git): void {
    file_put_contents($tmp . '/.git/NOTE', json_encode($data));
    $git(['notes', '--ref=refs/notes/release-gates', 'add', '-f', '-F', $tmp . '/.git/NOTE', $sha]);
};
$passing = static fn (string $sha): array => [
    'commit' => $sha, 'security' => 'pass', 'parity' => 'pass', 'skin_render_parity' => 'pass',
    'authority_review' => 'approved', 'browser_regressions' => 'pass', 'fleet_before' => 'pass',
    'fleet_before_site_count' => 17, 'fleet_before_surface_count' => 102,
    'fleet_before_manifest_sha256' => str_repeat('a', 64),
    'demo_parity' => 'pass', 'demo_parity_record_sha256' => str_repeat('b', 64),
    'demo_parity_features' => [['ticket' => 'SS-1508', 'site' => 'https://example.invalid',
                                'room_message_id' => 'fixture-message', 'capture_count' => 1]],
    'skin_count' => 1, 'skin_inventory_sha256' => hash('sha256', 'testskin'), 'skin_render_changes' => [],
    'admin_pixels' => 'pass', 'admin_pixels_count' => 15, 'admin_pixels_baseline_sha256' => $adminSha,
];

$python = null;
foreach (['python3', 'python'] as $c) { if ($run([$c, '--version'], $tmp)[0] === 0) { $python = $c; break; } }
if ($python === null) {
    echo "FAIL: no python on PATH, so the pre-push hook cannot run\n";
    exit(1);
}
$zero = str_repeat('0', 40);
$push = static function (string $tag, string $sha) use ($run, $python, $root, $tmp, $zero): array {
    return $run([$python, $root . '/.githooks/pre-push', 'Github', 'https://example.invalid/x.git'], $tmp,
        "refs/tags/{$tag} {$sha} refs/tags/{$tag} {$zero}\n",
        ['SNAPSMACK_HOOK_SKIP_LFS' => '1', 'GIT_CONFIG_COUNT' => '0']);
};

// The dev tag: 0.7.946D, with a passing stable gate note, as gate-note --tier=stable writes it.
$base = $commit(['core/constants.php' => $constants($V . 'D'), 'CHANGELOG.md' => "# Changelog\n\n## {$V}D - opened\n\n- a change\n"],
    null, 'Cut 0.7.946D');
$git(['tag', "v{$V}D", $base]);
$note($base, $passing($base));

// 1. The correct candidate: only the two version lines and an added changelog section.
$good = $commit(['core/constants.php' => $constants($V),
                 'CHANGELOG.md' => "# Changelog\n\n## {$V} - 2026-12-25\n\n- stable\n\n## {$V}D - opened\n\n- a change\n"],
    $base, 'Stable 0.7.946');
$git(['tag', "v{$V}", $good]);
[$code, $out] = $push("v{$V}", $good);
$check($code === 0, 'a correct candidate on a dev tag with a passing gate pushes, with NO note on the candidate: ' . $out);
[, $notesOnGood] = $git(['notes', '--ref=refs/notes/release-gates', 'list', $good]);
$check(trim($notesOnGood) === '' || str_contains($notesOnGood, 'error'), 'and nothing was written onto the candidate to make it pass');

// 1b. A note ON the candidate that fails is a refusal; the dev tag's passing gate
//     never overrides it (PM, room 20530). Only a candidate with NO note takes that route.
$ownBad = $passing($good); $ownBad['security'] = 'fail';
$note($good, $ownBad);
[$code, $out] = $push("v{$V}", $good);
$check($code !== 0 && str_contains($out, 'security'), 'a candidate carrying a FAILING note is refused, even though its dev tag passes: ' . $out);
file_put_contents($tmp . '/.git/NOTE', 'not json');
$git(['notes', '--ref=refs/notes/release-gates', 'add', '-f', '-F', $tmp . '/.git/NOTE', $good]);
[$code, $out] = $push("v{$V}", $good);
$check($code !== 0 && str_contains($out, 'not valid JSON'), 'a candidate carrying an unreadable note is refused: ' . $out);
$git(['notes', '--ref=refs/notes/release-gates', 'remove', $good]);

// 1c. No stable tag at all: refused, so the push form means what it says.
$git(['tag', '-d', "v{$V}"]);
[$code, $out] = $push("v{$V}", $good);
$check($code !== 0 && str_contains($out, "v{$V} does not exist; a stable tag push must name this commit"), 'with no stable tag, the tag-push gate refuses: ' . $out);
$git(['tag', "v{$V}", $good]);
[$code, $out] = $push("v{$V}", $good);
$check($code === 0, 'and with the tag back and no note on the candidate, it pushes again: ' . $out);

// 2. The dev tag's gate does not pass: refused, saying so.
$bad = $passing($base); $bad['security'] = 'fail';
$note($base, $bad);
[$code, $out] = $push("v{$V}", $good);
$check($code !== 0 && str_contains($out, "v{$V}D") && str_contains($out, 'security'),
    'a candidate whose dev tag gate does not pass is refused, naming the dev tag and the field: ' . $out);
$git(['notes', '--ref=refs/notes/release-gates', 'remove', $base]);
[$code, $out] = $push("v{$V}", $good);
$check($code !== 0 && str_contains($out, 'no release-gate note'), 'a dev tag with no note at all is refused: ' . $out);
$note($base, $passing($base));

// 3. A candidate with another edit: refused for that edit.
$git(['tag', '-d', "v{$V}"]);
$extra = $commit(['core/constants.php' => $constants($V),
                  'CHANGELOG.md' => "# Changelog\n\n## {$V} - 2026-12-25\n\n- stable\n\n## {$V}D - opened\n\n- a change\n",
                  'smack-sneaky.php' => "<?php // not a version change\n"], $base, 'Stable 0.7.946 plus a change');
$git(['tag', "v{$V}", $extra]);
[$code, $out] = $push("v{$V}", $extra);
$check($code !== 0 && str_contains($out, 'smack-sneaky.php'), 'a candidate with any other edit is refused, naming the file: ' . $out);

// 4. A candidate not sitting directly on the dev tag: refused.
$git(['tag', '-d', "v{$V}"]);
$between = $commit(['notes.txt' => "x\n"], $base, 'Something after the cut');
$far = $commit(['core/constants.php' => $constants($V),
                'CHANGELOG.md' => "# Changelog\n\n## {$V} - 2026-12-25\n\n- stable\n\n## {$V}D - opened\n\n- a change\n"],
    $between, 'Stable 0.7.946, two commits up');
$git(['tag', "v{$V}", $far]);
[$code, $out] = $push("v{$V}", $far);
$check($code !== 0 && str_contains($out, 'parent'), 'a candidate that is not one commit above the dev tag is refused: ' . $out);

// 5. The tag being pushed must be the commit it names.
$git(['tag', '-d', "v{$V}"]);
$git(['tag', "v{$V}", $far]);
[$code, $out] = $push("v{$V}", $good);
$check($code !== 0 && str_contains($out, 'points at'), 'a stable tag that points at a different commit is refused: ' . $out);

// 6. The old route still works: a passing note carried onto the candidate.
$git(['tag', '-d', "v{$V}"]);
$git(['tag', "v{$V}", $extra]);
$note($extra, $passing($extra));
[$code, $out] = $push("v{$V}", $extra);
$check($code === 0, 'a stable tag whose own commit carries a passing note still pushes, as before: ' . $out);

// 7. Development tags are untouched: they still need their own D note.
[$code, $out] = $push("v{$V}D", $base);
$check($code !== 0, 'a dev tag still needs its own dev gate; the stable route does not open it: ' . $out);

if ($failures) {
    echo "FAILED: " . count($failures) . " of {$checks}\n";
    exit(1);
}
echo "PASS: stable-tag-push-reads-the-dev-tag-gate-regression ({$checks} checks)\n";

// ===== SNAPSMACK EOF =====
