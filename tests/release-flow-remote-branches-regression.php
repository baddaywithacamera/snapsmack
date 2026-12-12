<?php
// SNAPSMACK_EOF_HEADER
// ===== SNAPSMACK EOF ===== follows the last assertion.

$source = dirname(__DIR__);
$temp = realpath(sys_get_temp_dir());
$fixture = $temp . DIRECTORY_SEPARATOR . 'snap-release-branches-' . bin2hex(random_bytes(8));
$work = $fixture . '/work';
$remote = $fixture . '/remote.git';
mkdir($work . '/tools/_build', 0700, true);
mkdir($work . '/core', 0700, true);

$run = static function (string $dir, array $args, int $expected = 0): string {
    $process = proc_open($args, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $dir);
    if (!is_resource($process)) throw new RuntimeException('Could not start the local Git fixture command.');
    fclose($pipes[0]);
    $output = stream_get_contents($pipes[1]);
    $errors = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $code = proc_close($process);
    if ($code !== $expected) throw new RuntimeException("Expected exit $expected, got $code: $output $errors");
    return trim($output . "\n" . $errors);
};
$git = static fn(string ...$args): string => $run($work, ['git', ...$args]);
$upstream = static fn(string ...$args): string => $run($remote, ['git', ...$args]);
$tag = static fn(): string => $run($work, [PHP_BINARY, 'tools/release-flow.php', 'tag-dev', '--no-push', '0.0.2'], 1);
$check = static function (bool $ok, string $label): void {
    if (!$ok) throw new RuntimeException($label);
    echo "PASS $label\n";
};

try {
    foreach (['tools/release-flow.php', 'tools/_build/release-demo-parity.php', 'tools/_build/release-admin-pixels.php', 'tools/_build/admin-inline-styles.php', 'core/version-series.php'] as $path) {
        copy($source . '/' . $path, $work . '/' . $path);
    }
    file_put_contents($work . '/core/constants.php', "<?php define('SNAPSMACK_VERSION_SHORT', '0.0.1D');\n");
    $run($fixture, ['git', 'init', '--bare', '--template=', $remote]);
    $git('init', '--template=', '-b', 'dev');
    $git('config', 'user.name', 'Release Test');
    $git('config', 'user.email', 'release-test@example.test');
    $git('config', 'commit.gpgsign', 'false');
    $git('add', '.');
    $git('commit', '-m', 'Fixture release base');
    $git('branch', 'master');
    $git('remote', 'add', 'Github', $remote);
    $git('push', 'Github', 'dev', 'master');
    $base = $git('rev-parse', 'HEAD');

    $git('checkout', '-b', 'topic/cherry-picked');
    file_put_contents($work . '/folded.php', "<?php\necho 'folded';\n");
    $git('add', 'folded.php');
    $git('commit', '-m', 'A topic patch');
    $topic = $git('rev-parse', 'HEAD');
    $git('push', 'Github', 'topic/cherry-picked');
    $git('checkout', 'dev');
    $git('commit', '--allow-empty', '-m', 'Different parent for the cherry-pick');
    $git('cherry-pick', $topic);
    $git('push', 'Github', 'dev');
    $check($git('rev-parse', 'HEAD') !== $topic && $git('cherry', 'dev', $topic) === "- $topic",
        'fixture commits are patch-equivalent without sharing the topic tip');
    $folded = $tag();
    $check(str_contains($folded, 'already integrated') && str_contains($folded, 'Github/topic/cherry-picked'),
        'tag-dev refuses a branch already cherry-picked to dev');

    $upstream('update-ref', '-d', 'refs/heads/topic/cherry-picked');
    foreach (['history', 'codex/proxvox-transaction-console', 'codex/other-side-config'] as $keep) {
        $upstream('update-ref', 'refs/heads/' . $keep, $base);
    }
    for ($i = 1; $i <= 13; $i++) {
        $upstream('update-ref', 'refs/heads/topic/backlog-' . $i, $base);
    }
    $over = $tag();
    $check(str_contains($over, '13 remote topic branches exceed the tag-dev limit of 12')
        && str_contains($over, 'topic/backlog-13') && !str_contains($over, 'codex/other-side-config'),
        'tag-dev refuses excess remote topics, lists them and excludes the approved keep refs');
    $upstream('update-ref', '-d', 'refs/heads/topic/backlog-13');
    $atLimit = $tag();
    $check(!str_contains($atLimit, 'exceed the tag-dev limit') && str_contains($atLimit, 'already integrated'),
        'the quota allows exactly twelve topics and still checks integration');
    $check($git('tag', '--list') === '', 'refused runs do not create a release tag');
} finally {
    $resolved = realpath($fixture);
    if ($resolved !== false && dirname($resolved) === $temp && str_starts_with(basename($resolved), 'snap-release-branches-')) {
        $paths = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($resolved, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($paths as $path) {
            if ($path->isDir() && !$path->isLink()) rmdir($path->getPathname());
            else {
                if (PHP_OS_FAMILY === 'Windows' && !$path->isLink()) chmod($path->getPathname(), 0600);
                unlink($path->getPathname());
            }
        }
        rmdir($resolved);
    }
}
// ===== SNAPSMACK EOF =====
