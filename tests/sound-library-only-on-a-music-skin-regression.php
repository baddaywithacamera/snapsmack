<?php
// SNAPSMACK_EOF_HEADER
// ===== SNAPSMACK EOF ===== follows the last assertion.
//
// The Sound Library is for a skin with a music player, and only then (Sean, 17 Dec 2026): the
// menu hides it on any other skin, and a direct address must refuse. Run the real page and the
// real skin manifests in a real web request; only the login and the admin frame are stand-ins.

$root = dirname(__DIR__);
$fixture = sys_get_temp_dir() . '/snap-sound-gate-' . bin2hex(random_bytes(8));
$fail = 0;
$check = static function (bool $ok, string $what, string $got = '') use (&$fail): void {
    echo ($ok ? 'PASS ' : 'FAIL ') . $what . ($ok ? '' : "\n    got: " . substr($got, 0, 400)) . "\n";
    if (!$ok) $fail++;
};
$copy = static function (string $from, string $to): void {
    if (is_dir($from)) {
        @mkdir($to, 0700, true);
        foreach (scandir($from) as $name) {
            if ($name !== '.' && $name !== '..') ($GLOBALS['copyDir'])($from . '/' . $name, $to . '/' . $name);
        }
        return;
    }
    @mkdir(dirname($to), 0700, true);
    copy($from, $to);
};
$GLOBALS['copyDir'] = $copy;

$server = null;
try {
    $copy($root . '/core', $fixture . '/core');
    $copy($root . '/assets/ASSET-INVENTORY.json', $fixture . '/assets/ASSET-INVENTORY.json');
    $copy($root . '/smack-sound-library.php', $fixture . '/smack-sound-library.php');
    foreach (['beatbox', 'chaplin'] as $skin) $copy($root . '/skins/' . $skin . '/manifest.json', $fixture . '/skins/' . $skin . '/manifest.json');
    // The stand-ins: a signed-in owner whose active skin is named in skin.txt, and an empty admin frame.
    file_put_contents($fixture . '/core/auth-smack.php', <<<'PHP'
<?php
function smack_require_admin(): void {}
$pdo = new PDO('sqlite::memory:');
$pdo->exec('CREATE TABLE snap_settings (setting_key TEXT PRIMARY KEY, setting_val TEXT)');
$pdo->prepare('INSERT INTO snap_settings VALUES (?, ?)')->execute(['active_skin', trim((string)file_get_contents(__DIR__ . '/../skin.txt'))]);
PHP);
    foreach (['admin-header.php', 'sidebar.php', 'admin-footer.php'] as $frame) file_put_contents($fixture . '/core/' . $frame, '');

    $port = 0;
    $probe = stream_socket_server('tcp://127.0.0.1:0');
    $port = (int)substr(strrchr(stream_socket_get_name($probe, false), ':'), 1);
    fclose($probe);
    $server = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, '-t', $fixture], [0 => ['pipe', 'r'], 1 => ['file', $fixture . '/server.log', 'a'], 2 => ['file', $fixture . '/server.log', 'a']], $pipes, $fixture);
    for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) usleep(100000);

    $request = static function (string $method) use ($port): array {
        $body = $method === 'POST' ? http_build_query(['action' => 'remove', 'id' => 'x']) : '';
        $context = stream_context_create(['http' => ['method' => $method, 'ignore_errors' => true, 'follow_location' => 0,
            'header' => "Content-Type: application/x-www-form-urlencoded\r\n", 'content' => $body]]);
        $text = (string)@file_get_contents('http://127.0.0.1:' . $port . '/smack-sound-library.php', false, $context);
        $head = implode("\n", $http_response_header ?? []);
        return [$head, $text];
    };

    // A skin with no music player: the page refuses, both to a visit and to an upload or removal.
    file_put_contents($fixture . '/skin.txt', 'chaplin');
    [$head, $text] = $request('GET');
    $check(str_contains($head, ' 302 ') && str_contains($head, 'Location: smack-skin.php?msg=') && str_contains(urldecode($head), 'has none'),
        'on a skin with no music player, a visit is sent to the skin page with a plain message', $head);
    $check(!str_contains($text, 'SOUND LIBRARY'), 'on a skin with no music player, the page is not shown', $text);
    [$head, $text] = $request('POST');
    $answer = json_decode($text, true);
    $check(str_contains($head, ' 403 ') && is_array($answer) && ($answer['ok'] ?? null) === false && str_contains((string)($answer['error'] ?? ''), 'music player'),
        'on a skin with no music player, an upload or removal is refused in the answer the page script reads', $head . "\n" . $text);

    // BEATBOX plays music: the page opens.
    file_put_contents($fixture . '/skin.txt', 'beatbox');
    [$head, $text] = $request('GET');
    $check(str_contains($head, ' 200 ') && str_contains($text, 'SOUND LIBRARY') && str_contains($text, 'UPLOAD SONGS'),
        'on BEATBOX, which has a music player, the page opens', $head . "\n" . $text);

    // The menu: the link is drawn only for a skin whose manifest asks for the player.
    $sidebar = (string)file_get_contents($root . '/core/sidebar.php');
    $open = strpos($sidebar, "<?php if (!empty(\$_sidebar_manifest['features']['music_player'])): ?>");
    $link = strpos($sidebar, 'href="smack-sound-library.php"');
    $close = $open === false ? false : strpos($sidebar, '<?php endif; ?>', $open);
    $check($open !== false && $link !== false && $close !== false && $open < $link && $link < $close
        && substr_count($sidebar, 'href="smack-sound-library.php"') === 1,
        'the menu draws the Sound Library link only under features.music_player');
} finally {
    if (is_resource($server)) { proc_terminate($server); proc_close($server); }
    if (is_dir($fixture)) {
        $walk = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($fixture, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($walk as $item) $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        @rmdir($fixture);
    }
}
echo $fail === 0 ? "PASS the Sound Library opens only on a skin with a music player.\n" : "{$fail} check(s) failed.\n";
exit($fail === 0 ? 0 : 1);

// ===== SNAPSMACK EOF =====
