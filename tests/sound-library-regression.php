<?php
declare(strict_types=1);

// SNAPSMACK_EOF_HEADER
// Last non-empty line must be: // ===== SNAPSMACK EOF =====

/**
 * The Sound Library (core/sound-library.php): what it takes in, what it refuses, and that
 * the list cannot be pointed at anything but its own files. Real files in a real folder,
 * the site's settings table in sqlite. The page itself is checked on a running site by
 * hand; this file holds the rules still.
 */
$root = dirname(__DIR__);
define('BASE_URL', '/');
require_once $root . '/core/sound-library.php';
$fail = 0;
$check = static function (bool $ok, string $what) use (&$fail): void {
    echo ($ok ? 'PASS ' : 'FAIL ') . $what . "\n";
    if (!$ok) $fail++;
};

// MP3 audio, made here: frames of MPEG 1 layer III, 128 kb/s, 44.1 kHz, 417 bytes each.
$frame = "\xFF\xFB\x90\x64" . str_repeat("\x55", 413);
$audio = static fn(int $frames): string => str_repeat($frame, $frames);
$syncsafe = static fn(int $n): string => chr(($n >> 21) & 127) . chr(($n >> 14) & 127) . chr(($n >> 7) & 127) . chr($n & 127);
$tag = static function (array $frames) use ($syncsafe): string {
    $body = '';
    foreach ($frames as $name => $value) $body .= $name . $syncsafe(strlen($value)) . "\0\0" . $value;
    return "ID3\4\0\0" . $syncsafe(strlen($body)) . $body;
};

$site = sys_get_temp_dir() . '/sound-' . bin2hex(random_bytes(5));
mkdir($site . '/in', 0777, true);
$file = static function (string $name, string $bytes) use ($site): string {
    file_put_contents("{$site}/in/{$name}", $bytes);
    return "{$site}/in/{$name}";
};

// ── what counts as MP3 ──
$good = $file('good.mp3', $tag(['TIT2' => "\3<b>Night</b> \u{1F3B5}\u{202E}", 'TPE1' => "\1\xFF\xFE" . mb_convert_encoding('Señor & Sons', 'UTF-16LE', 'UTF-8'),
    'APIC' => "\0image/png\0\3\0" . str_repeat('PICTURE', 50), 'USLT' => "\3engLYRICS"]) . $audio(1000));
$result = snap_sound_check_mp3($good);
$check($result['ok'] && $result['seconds'] === 26, 'MP3 audio from end to end is taken, and timed (' . $result['seconds'] . ' s)');
$tags = snap_sound_read_tags($good);
$check($tags['title'] === "<b>Night</b> \u{1F3B5}" && $tags['artist'] === 'Señor & Sons', 'title and artist are read, invisible direction marks dropped, the text left plain');
$check(!str_contains(json_encode($tags), 'PICTURE') && !str_contains(json_encode($tags), 'LYRICS'), 'pictures and lyrics are not read');
$check(mb_strlen(snap_sound_read_tags($file('long.mp3', $tag(['TIT2' => "\3" . str_repeat('x', 400)]) . $audio(50)))['title']) === SNAP_SOUND_TEXT, 'a title is cut at ' . SNAP_SOUND_TEXT . ' characters');
$check(snap_sound_read_tags($file('v1.mp3', $audio(50) . 'TAG' . str_pad('Old', 30, "\0") . str_pad('Artist', 30, "\0") . str_repeat("\0", 65)))['title'] === 'Old', 'an old-style tag at the end is read too');
foreach ([
    'a program with an .mp3 name' => '<?php echo 1; ?>' . str_repeat('x', 5000),
    'a picture' => "\x89PNG\r\n\x1a\n" . random_bytes(5000),
    'a tag and nothing' => $tag(['TIT2' => "\3hi"]) . random_bytes(20000),
    'one frame, then a program' => $frame . str_repeat('<?php echo 1; ?>', 2000),
    'half audio, half not' => $audio(200) . random_bytes(90000),
    'nothing' => '',
] as $what => $bytes) {
    $check(!snap_sound_check_mp3($file('bad.mp3', $bytes))['ok'], "refused: {$what}");
}
$check(!snap_sound_check_mp3($file('big.mp3', $audio((int)(SNAP_SOUND_SONG_MB * 1048576 / 417) + 1)))['ok'], 'refused: more than ' . SNAP_SOUND_SONG_MB . ' MB');

// ── the list ──
$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->exec('CREATE TABLE snap_settings (setting_key TEXT PRIMARY KEY, setting_val TEXT)');
$copy = static fn(string $from, string $to): bool => copy($from, $to);
$add = static fn(string $path, string $name) => snap_sound_add($pdo, $site, 'beatbox', $path, $name, $copy);
$a = $add($good, 'ignored.mp3');
$b = $add($file('second.mp3', $audio(100)), '../../core/Second Song.mp3');
$check($a['ok'] && $b['ok'], 'two songs added');
$songs = snap_sound_songs(snap_sound_settings($pdo));
$check(count($songs) === 2 && $songs[1]['title'] === 'Second Song', 'a song without a title takes its file name, and never its folder');
$check(preg_match('/^[a-f0-9]{32}\.mp3$/D', $songs[0]['file']) === 1 && is_file("{$site}/media_assets/music/{$songs[0]['file']}"), 'stored under a made-up name, in the songs folder');
require_once $root . '/core/upload-execution-guard.php';
$check(snapsmack_upload_execution_guard_is_current($site . '/media_assets/music'), 'the folder has the guard that stops files running as programs');
$check(!$add($file('bad2.mp3', '<?php echo 1;' . str_repeat(' ', 9000)), 'x.mp3')['ok'] && count(glob("{$site}/media_assets/music/*.mp3")) === 2, 'a refused file is not stored');

snap_sound_save($pdo, $site, 'beatbox', [
    ['id' => $songs[1]['id'], 'title' => "<i>Renamed</i>\n\0", 'artist' => 'Me', 'file' => '../../core/db.php', 'src' => 'javascript:x'],
    ['id' => 'ffffffffffff', 'title' => 'made up'],
    ['id' => $songs[1]['id'], 'title' => 'twice'],
]);
$after = snap_sound_songs(snap_sound_settings($pdo));
$check(count($after) === 2 && $after[0]['id'] === $songs[1]['id'] && $after[0]['title'] === '<i>Renamed</i>' && $after[0]['file'] === $songs[1]['file'],
    'a save reorders and renames, and cannot add, lose or repoint a song');

$tracks = snap_sound_tracks(snap_sound_settings($pdo), 'beatbox');
$check(count($tracks) === 2 && $tracks[0]['src'] === '/media_assets/music/' . $songs[1]['file'], 'the player gets the songs in order');
$check(snap_sound_tracks(snap_sound_settings($pdo), 'the-grid') === [], 'a skin without a music player gets none');

$check(!snap_sound_remove($pdo, $site, 'beatbox', '../../core/db.php') && !snap_sound_remove($pdo, $site, 'beatbox', $songs[0]['file']), 'remove takes only an entry in the list');
$check(snap_sound_remove($pdo, $site, 'beatbox', $songs[0]['id']) && !is_file("{$site}/media_assets/music/{$songs[0]['file']}")
    && count(snap_sound_songs(snap_sound_settings($pdo))) === 1, 'remove takes the song and its file');

// ── songs typed in the old box ──
$typed = ['beatbox__bb_playlist_json' => json_encode([['title' => 'Typed', 'src' => '/uploads/a.mp3'], ['title' => 'Bad', 'src' => 'javascript:alert(1)'],
    ['title' => 'Far', 'src' => 'https://example.test/b.mp3', 'art' => '/x.png'], ['title' => 'Up', 'src' => '../../../etc/passwd']])];
$check(array_column(snap_sound_tracks($typed, 'beatbox'), 'title') === ['Typed', 'Far'], 'songs typed in the old box still play, and a bad address is dropped');

// ── the limits are what the page says ──
$check(SNAP_SOUND_SONG_MB === 15 && SNAP_SOUND_PER_UPLOAD === 20 && SNAP_SOUND_MAX_SONGS === 200 && SNAP_SOUND_TOTAL_MB === 2048, 'limits: 15 MB a song, 20 at a time, 200 songs, 2 GB');
$page = (string)file_get_contents($root . '/smack-sound-library.php');
foreach (['SNAP_SOUND_PER_UPLOAD', 'SNAP_SOUND_MAX_SONGS', 'SNAP_SOUND_TOTAL_MB', 'Only upload music you made or have permission to use.',
    'Anyone who can play a song here can also download it'] as $needle) {
    $check(str_contains($page, $needle), "the page shows: {$needle}");
}

// ── restore checks songs as songs ──
$engine = (string)file_get_contents($root . '/core/recovery-engine.php');
$check(substr_count($engine, '$this->admitFile(') === 2 && str_contains($engine, 'snap_sound_check_mp3($path)'), 'a restore checks a song as MP3, the way an upload is checked');

$walk = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($site, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
foreach ($walk as $item) $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
@rmdir($site);
echo $fail === 0 ? "PASS the Sound Library keeps its rules.\n" : "{$fail} check(s) failed.\n";
exit($fail === 0 ? 0 : 1);

// ===== SNAPSMACK EOF =====
