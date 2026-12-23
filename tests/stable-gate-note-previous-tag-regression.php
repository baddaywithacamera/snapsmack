<?php
declare(strict_types=1);

/**
 * A STABLE gate note compares skins against the dev tag BEFORE the one it
 * is written on, never against itself (SS-2108).
 *
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 * Missing or different = truncated/corrupted. Restore before saving.
 *
 * WHY THIS EXISTS. The stable gate note is written on the dev tag's own
 * commit. It picked "the newest v*D tag merged into HEAD" as its comparison
 * point, and on that commit the newest tag IS HEAD, so the skin diff was HEAD
 * against HEAD and always empty. Measured on v0.7.1050D, 23 December 2026:
 * 15 of 32 skins had changed since stable 0.7.1047 and the note would have
 * asked the signer to declare none of them.
 *
 * This runs the real pick, rf_stable_previous_dev_tag(), inside a THROWAWAY
 * git repository with its own commits and tags. Nothing here reads this
 * repository's refs.
 *
 * Run: php tests/stable-gate-note-previous-tag-regression.php
 */

require_once dirname(__DIR__) . '/tools/release-flow.php';

$checks = 0;
$failures = [];
function sg_ok(bool $cond, string $why): void
{
    global $checks, $failures;
    $checks++;
    if (!$cond) {
        $failures[] = $why;
    }
}

function sg_git(string $dir, array $args): string
{
    $cmd = 'cd ' . escapeshellarg($dir) . ' && '
        . implode(' ', array_map('escapeshellarg', array_merge(['git'], $args))) . ' 2>&1';
    exec($cmd, $lines, $code);
    return trim(implode("\n", $lines));
}

function sg_commit(string $dir, string $file, string $body, string $message): string
{
    if (!is_dir(dirname($dir . '/' . $file))) {
        mkdir(dirname($dir . '/' . $file), 0775, true);
    }
    file_put_contents($dir . '/' . $file, $body);
    sg_git($dir, ['add', '-A']);
    sg_git($dir, ['commit', '-q', '-m', $message]);
    return sg_git($dir, ['rev-parse', 'HEAD']);
}

$dir = sys_get_temp_dir() . '/ss-stable-prev-' . bin2hex(random_bytes(6));
mkdir($dir, 0775, true);
$back = getcwd();

try {
    sg_git($dir, ['init', '-q', '-b', 'dev']);
    sg_git($dir, ['config', 'user.email', 'test@example.invalid']);
    sg_git($dir, ['config', 'user.name', 'Fixture']);

    // Case 0: one tag only, on HEAD. There is no earlier tag to compare with.
    sg_commit($dir, 'skins/alpha/style.css', "a{}\n", 'first development build');
    sg_git($dir, ['tag', 'v1.0.1D']);
    chdir($dir);
    sg_ok(rf_stable_previous_dev_tag('HEAD') === '',
        'with only the HEAD tag, the pick must return no tag, not HEAD itself');

    // The previous build changes a skin, and is tagged on its own commit:
    // the exact shape a stable note sees.
    sg_commit($dir, 'skins/beta/style.css', "b{}\n", 'second development build');
    sg_git($dir, ['tag', 'v1.0.2D']);

    // Fixture sanity: the newest merged tag really is HEAD's own tag, which is
    // what the old pick returned.
    $newest = strtok(sg_git($dir, ['tag', '--merged', 'HEAD', '--list', 'v*D', '--sort=-v:refname']), "\n");
    sg_ok($newest === 'v1.0.2D',
        'fixture is not usable: the newest merged tag must be the one on HEAD');

    // Case 1: written on the tag's own commit, it compares with the tag before.
    sg_ok(rf_stable_previous_dev_tag('HEAD') === 'v1.0.1D',
        'on a tagged HEAD the pick must skip HEAD\'s own tag and return the one before it');

    // And that comparison finds the skin that changed, which HEAD..HEAD never did.
    $diff = sg_git($dir, ['diff', '--name-only', rf_stable_previous_dev_tag('HEAD'), 'HEAD', '--', 'skins/']);
    sg_ok(str_contains($diff, 'skins/beta/'),
        'the diff from the picked tag must show the skin that changed in this build');

    // Case 2: a second tag name on the same commit is skipped too.
    sg_git($dir, ['tag', 'v1.0.3D']);
    sg_ok(rf_stable_previous_dev_tag('HEAD') === 'v1.0.1D',
        'every tag that resolves to HEAD must be skipped, not just the newest');

    // Case 3: HEAD is not tagged (a dev tip above the tag), so the newest
    // merged tag is already an earlier commit and is returned as it is.
    sg_commit($dir, 'notes.txt', "x\n", 'untagged work above the tag');
    sg_ok(rf_stable_previous_dev_tag('HEAD') === 'v1.0.3D',
        'on an untagged HEAD the newest merged tag must be returned');

    // Case 4: names that are not plain v*D development tags are ignored.
    sg_git($dir, ['tag', 'v1.0.4D.rc1', 'HEAD~2']);
    sg_ok(rf_stable_previous_dev_tag('HEAD') === 'v1.0.3D',
        'a non-standard tag name must never be picked');
} finally {
    chdir($back);
    exec((PHP_OS_FAMILY === 'Windows' ? 'rmdir /s /q ' : 'rm -rf ') . escapeshellarg($dir));
}

// The stable path must CALL the pick, and the old inline pick must be gone.
// The needles are assembled so this file does not contain them literally.
$source = file_get_contents(dirname(__DIR__) . '/tools/release-flow.php') ?: '';
sg_ok(str_contains($source, '$previousTag = rf_stable_previous' . '_dev_tag($head);'),
    'the stable gate note must take its previous tag from rf_stable_previous_dev_tag($head)');
sg_ok(!str_contains($source, "shell_exec('git tag --merged " . 'HEAD'),
    'the old inline pick, which returned HEAD\'s own tag, must not come back');

if ($failures) {
    fwrite(STDERR, "FAIL: stable gate-note previous tag (" . count($failures) . " of {$checks})\n");
    foreach ($failures as $f) {
        fwrite(STDERR, "  - {$f}\n");
    }
    exit(1);
}
echo "PASS: stable gate-note previous tag ({$checks} checks)\n";

// ===== SNAPSMACK EOF =====
