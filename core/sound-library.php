<?php
/**
 * SNAPSMACK - Sound Library
 *
 * The owner's songs, for any skin that declares features.music_player. Songs are
 * assets like the Media Library's: files in media_assets/music/, listed in the settings
 * in playing order. The page is smack-sound-library.php.
 *
 * Whatever is uploaded is untrusted: a file is kept only if its contents are MP3 audio
 * from end to end, under a name this file makes up, and everything read from its tags
 * is plain text that each page escapes.
 *
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 */

// THE LIMITS. The page shows these numbers; change them here and nowhere else.
const SNAP_SOUND_SONG_MB    = 15;     // one song
const SNAP_SOUND_PER_UPLOAD = 20;     // songs chosen at one time
const SNAP_SOUND_MAX_SONGS  = 200;    // songs in the library
const SNAP_SOUND_TOTAL_MB   = 2048;   // all songs together
const SNAP_SOUND_TEXT       = 150;    // characters in a title or an artist

const SNAP_SOUND_DIR   = 'media_assets/music';
const SNAP_SOUND_KEY   = 'sound_library_';   // sound_library_0, _1 ... SNAP_SOUND_CHUNK songs each
const SNAP_SOUND_CHUNK = 40;                 // a settings value holds 64 KB: forty of the longest entries

/** Does this skin play music? It says so itself, in its manifest. */
function snap_sound_skin_plays(string $skin): bool {
    require_once __DIR__ . '/skin-manifest.php';
    return (load_skin_manifest($skin)['features']['music_player'] ?? false) === true;
}

/** "15M", "1G" and the like, in bytes. 0 or less means no limit. */
function snap_sound_ini_bytes(string $value): int {
    $value = trim($value);
    $n = (int)$value;
    return match (strtolower(substr($value, -1))) {
        'g' => $n * 1073741824, 'm' => $n * 1048576, 'k' => $n * 1024, default => $n,
    };
}

/** The largest song this site can take: our limit, or the web host's when that is lower. */
function snap_sound_song_bytes(): int {
    $limit = SNAP_SOUND_SONG_MB * 1048576;
    $file = snap_sound_ini_bytes((string)ini_get('upload_max_filesize'));
    $post = snap_sound_ini_bytes((string)ini_get('post_max_size'));
    if ($file > 0) $limit = min($limit, $file);
    if ($post > 0) $limit = min($limit, max(1, $post - 65536));   // the form around the file
    return $limit;
}

/** Text from a file or a form: valid, one line, no control or invisible characters, not too long. */
function snap_sound_text($text): string {
    $text = is_string($text) ? mb_scrub($text, 'UTF-8') : '';
    $text = (string)preg_replace('/[\p{C}\p{Z}]+/u', ' ', $text);
    return trim(mb_substr(trim($text), 0, SNAP_SOUND_TEXT));
}

// ── IS IT AN MP3? ─────────────────────────────────────────────────────────

/** The MP3 frame that starts here, as [bytes, seconds, kind], or null. */
function snap_sound_frame(string $data, int $at): ?array {
    if ($at + 4 > strlen($data) || $data[$at] !== "\xFF") return null;
    $b = ord($data[$at + 1]);
    $c = ord($data[$at + 2]);
    $version = ($b >> 3) & 3;                                     // 3 = MPEG 1, 2 = MPEG 2, 0 = MPEG 2.5
    if (($b & 0xE0) !== 0xE0 || $version === 1 || (($b >> 1) & 3) !== 1) return null;   // layer III only
    $rates = $version === 3
        ? [0, 32, 40, 48, 56, 64, 80, 96, 112, 128, 160, 192, 224, 256, 320]
        : [0, 8, 16, 24, 32, 40, 48, 56, 64, 80, 96, 112, 128, 144, 160];
    $kbps = $rates[$c >> 4] ?? 0;
    $hz = ([44100, 48000, 32000][($c >> 2) & 3] ?? 0) / [3 => 1, 2 => 2, 0 => 4][$version];
    if ($kbps === 0 || $hz == 0) return null;
    $samples = $version === 3 ? 1152 : 576;
    return [(int)floor($samples / 8 * $kbps * 1000 / $hz) + (($c >> 1) & 1), $samples / $hz, $version . ':' . $hz];
}

/** Where the audio starts: after any ID3v2 tags at the front. */
function snap_sound_audio_start(string $data): int {
    $at = 0;
    while (substr($data, $at, 3) === 'ID3' && strlen($data) >= $at + 10) {
        $size = 0;
        for ($i = 6; $i < 10; $i++) {
            $byte = ord($data[$at + $i]);
            if ($byte > 127) return $at;                          // not a tag after all
            $size = ($size << 7) | $byte;
        }
        $at += 10 + $size + ((ord($data[$at + 5]) & 0x10) ? 10 : 0);
    }
    return $at;
}

/**
 * Is this file MP3 audio? Its first bytes are not enough: frames must follow one another
 * from the start of the audio to the end of the file.
 *
 * @return array{ok:bool, error:string, seconds:int}
 */
function snap_sound_check_mp3(string $path): array {
    $no = static fn(string $why): array => ['ok' => false, 'error' => $why, 'seconds' => 0];
    if (is_link($path) || !is_file($path)) return $no('The file could not be read.');
    $size = (int)filesize($path);
    if ($size > SNAP_SOUND_SONG_MB * 1048576) return $no('It is larger than ' . SNAP_SOUND_SONG_MB . ' MB.');
    $data = $size > 0 ? (string)file_get_contents($path) : '';
    if ($data === '') return $no('The file is empty.');

    $at = snap_sound_audio_start($data);
    $padding = strspn($data, "\0", min($at, $size));              // some programs pad after the tag
    $at += $padding;
    $first = $at;
    $end = $size;
    if (substr($data, -128, 3) === 'TAG') $end -= 128;            // ID3v1, at the very end

    $frames = 0; $run = 0; $best = 0; $audio = 0; $seconds = 0.0; $kind = null;
    while ($at + 4 <= $end) {
        $frame = snap_sound_frame($data, $at);
        if ($frame === null || ($kind !== null && $frame[2] !== $kind)) {
            if ($frames === 0) return $no('It is not an MP3 file.');
            $run = 0;
            $next = strpos($data, "\xFF", $at + 1);               // look for the next frame
            if ($next === false) break;
            $at = $next;
            continue;
        }
        $kind = $frame[2];
        $frames++;
        $best = max($best, ++$run);
        $audio += min($frame[0], $end - $at);
        $seconds += $frame[1];
        $at += $frame[0];
    }
    if ($best < 20) return $no('It is not a complete MP3 file.');
    if ($audio < 0.9 * ($end - $first)) return $no('Part of the file is not MP3 audio. It may be damaged.');
    return ['ok' => true, 'error' => '', 'seconds' => (int)round($seconds)];
}

// ── TITLE AND ARTIST ──────────────────────────────────────────────────────

/** One ID3v2 text value as UTF-8. Only the first, when a tag holds several. */
function snap_sound_tag_text(string $raw): string {
    if ($raw === '') return '';
    $kind = ord($raw[0]);
    $raw = substr($raw, 1);
    if ($kind === 1 || $kind === 2) {
        $from = 'UTF-16BE';
        if ($kind === 1) {
            if (str_starts_with($raw, "\xFF\xFE")) $from = 'UTF-16LE';
            if (in_array(substr($raw, 0, 2), ["\xFF\xFE", "\xFE\xFF"], true)) $raw = substr($raw, 2);
        }
        $raw = (string)mb_convert_encoding(substr($raw, 0, 2000), 'UTF-8', $from);
    } elseif ($kind === 0) {
        $raw = (string)mb_convert_encoding(substr($raw, 0, 1000), 'UTF-8', 'Windows-1252');
    } else {
        $raw = substr($raw, 0, 2000);
    }
    return snap_sound_text(explode("\0", $raw)[0]);
}

/**
 * The title and artist a file says it has. Nothing else is looked at: pictures, lyrics
 * and comments stay in the file, unread.
 *
 * @return array{title:string, artist:string}
 */
function snap_sound_read_tags(string $path): array {
    $found = ['title' => '', 'artist' => ''];
    $data = is_file($path) ? (string)file_get_contents($path, false, null, 0, SNAP_SOUND_SONG_MB * 1048576) : '';
    $end = min(snap_sound_audio_start($data), strlen($data));
    if ($end > 10) {
        $major = ord($data[3]);
        $short = $major === 2;
        $want = $short ? ['TT2' => 'title', 'TP1' => 'artist'] : ['TIT2' => 'title', 'TPE1' => 'artist'];
        $head = $short ? 6 : 10;
        $at = 10;
        if (!$short && (ord($data[5]) & 0x40)) {                  // an extended header to step over
            $n = unpack('N', substr($data, 10, 4) . "\0\0\0\0")[1];
            $at += $major === 4 ? snap_sound_syncsafe($n) : $n + 4;
        }
        while ($at + $head <= $end && $at >= 10) {
            $name = substr($data, $at, $short ? 3 : 4);
            if (!preg_match('/^[A-Z0-9]{3,4}$/D', $name)) break;
            $n = $short ? unpack('N', "\0" . substr($data, $at + 3, 3))[1] : unpack('N', substr($data, $at + 4, 4))[1];
            if ($major === 4) $n = snap_sound_syncsafe($n);
            if ($n < 0 || $at + $head + $n > $end) break;
            $coded = !$short && (ord($data[$at + 9]) & ($major === 4 ? 0x0D : 0xC0));   // compressed or encrypted
            if (isset($want[$name]) && !$coded && $found[$want[$name]] === '') {
                $found[$want[$name]] = snap_sound_tag_text(substr($data, $at + $head, min($n, 4000)));
            }
            $at += $head + $n;
        }
    }
    $old = substr($data, -128);
    if (str_starts_with($old, 'TAG')) {
        foreach (['title' => 3, 'artist' => 33] as $what => $from) {
            if ($found[$what] === '') $found[$what] = snap_sound_tag_text("\0" . rtrim(substr($old, $from, 30), "\0 "));
        }
    }
    return $found;
}

/** A tag's "seven bits to a byte" number. */
function snap_sound_syncsafe(int $n): int {
    return (($n >> 24) & 127) << 21 | (($n >> 16) & 127) << 14 | (($n >> 8) & 127) << 7 | ($n & 127);
}

// ── THE FOLDER ────────────────────────────────────────────────────────────

/** The songs folder, made and guarded if need be. Null when it is not safe to write to. */
function snap_sound_folder(string $root): ?string {
    require_once __DIR__ . '/upload-execution-guard.php';
    $dir = $root . '/' . SNAP_SOUND_DIR;
    if (!is_dir($dir) && !@mkdir($dir, 0755, true)) return null;
    // Not through a link: the folder must be exactly where it says it is. PHP remembers
    // where folders were, so it is told to look again.
    clearstatcache(true);
    if (is_link($dir) || is_link(dirname($dir))) return null;
    $real = realpath($dir);
    $home = realpath($root);
    if ($real === false || $home === false
        || $real !== $home . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, SNAP_SOUND_DIR)) return null;
    if (!snapsmack_upload_execution_guard_is_current($dir) && !snapsmack_write_upload_execution_guard($dir)) return null;
    return $dir;
}

/** The path of a song this library stored, or null. Only a name this file made up is ever used. */
function snap_sound_path(string $root, array $song): ?string {
    $file = (string)($song['file'] ?? '');
    return preg_match('/^[a-f0-9]{32}\.mp3$/D', $file) ? $root . '/' . SNAP_SOUND_DIR . '/' . $file : null;
}

// ── THE LIST ──────────────────────────────────────────────────────────────

/** One entry as it may be stored, or null. */
function snap_sound_entry($song): ?array {
    if (!is_array($song) || !preg_match('/^[a-f0-9]{12}$/D', (string)($song['id'] ?? ''))) return null;
    $clean = ['id' => (string)$song['id'], 'title' => snap_sound_text($song['title'] ?? ''),
        'artist' => snap_sound_text($song['artist'] ?? ''), 'seconds' => max(0, (int)($song['seconds'] ?? 0))];
    if (preg_match('/^[a-f0-9]{32}\.mp3$/D', (string)($song['file'] ?? ''))) return $clean + ['file' => (string)$song['file']];
    // Typed in by the owner before there was a library: an address, not a file of ours.
    foreach (['src', 'art'] as $what) {
        $url = trim((string)($song[$what] ?? ''));
        if ($url !== '' && strlen($url) <= 500 && preg_match('~^(?:https?://|/(?![/\\\\])|[a-z0-9_.-]+/)[^\s<>"\']*$~Di', $url)
            && !str_contains($url, '..')) $clean[$what] = $url;
    }
    return isset($clean['src']) ? $clean : null;
}

/**
 * The songs in playing order, from a site's settings. Null when the library has never
 * been used, which is not the same as empty.
 */
function snap_sound_songs(array $settings): ?array {
    if (!isset($settings[SNAP_SOUND_KEY . '0'])) return null;
    $songs = [];
    for ($i = 0; isset($settings[SNAP_SOUND_KEY . $i]); $i++) {
        foreach ((array)json_decode((string)$settings[SNAP_SOUND_KEY . $i], true) as $song) {
            $entry = snap_sound_entry($song);
            if ($entry !== null) $songs[] = $entry;
        }
    }
    return $songs;
}

/** Songs typed into a skin's own playlist box, from before the library. */
function snap_sound_typed(array $settings, string $skin): array {
    require_once __DIR__ . '/skin-manifest.php';
    $key = (string)(load_skin_manifest($skin)['features']['music_typed_list'] ?? '');
    if ($key === '') return [];
    $songs = [];
    foreach ((array)json_decode((string)($settings[$skin . '__' . $key] ?? $settings[$key] ?? '[]'), true) as $n => $song) {
        if (!is_array($song)) continue;
        $song['src'] = $song['src'] ?? $song['url'] ?? '';
        unset($song['file']);
        $entry = snap_sound_entry(['id' => substr(hash('sha256', $n . "\n" . (is_string($song['src']) ? $song['src'] : '')), 0, 12)] + $song);
        if ($entry !== null) $songs[] = $entry;
    }
    return array_slice($songs, 0, SNAP_SOUND_MAX_SONGS);
}

/** What a skin's player is given. */
function snap_sound_tracks(array $settings, string $skin): array {
    if (!snap_sound_skin_plays($skin)) return [];
    $base = defined('BASE_URL') ? (string)BASE_URL : '/';
    $tracks = [];
    foreach (snap_sound_songs($settings) ?? snap_sound_typed($settings, $skin) as $song) {
        $track = ['title' => $song['title'] !== '' ? $song['title'] : 'Untitled', 'artist' => $song['artist'],
            'src' => isset($song['file']) ? $base . SNAP_SOUND_DIR . '/' . $song['file'] : $song['src']];
        if (isset($song['art'])) $track['art'] = $song['art'];
        $tracks[] = $track;
    }
    return $tracks;
}

function snap_sound_settings(PDO $pdo): array {
    return $pdo->query('SELECT setting_key, setting_val FROM snap_settings')->fetchAll(PDO::FETCH_KEY_PAIR);
}

/**
 * Change the list: one change at a time, always from what is stored now. $change is
 * given the songs and returns the new list.
 */
function snap_sound_change(PDO $pdo, string $root, string $skin, callable $change): array {
    $dir = snap_sound_folder($root);
    if ($dir === null) throw new RuntimeException('The songs folder could not be used. Check that media_assets/ can be written to.');
    $lock = fopen($dir . '/.lock', 'c');
    if ($lock === false || !flock($lock, LOCK_EX)) throw new RuntimeException('The song list is busy. Try again.');
    try {
        $settings = snap_sound_settings($pdo);
        $songs = array_values($change(snap_sound_songs($settings) ?? snap_sound_typed($settings, $skin)));
        $chunks = array_chunk($songs, SNAP_SOUND_CHUNK) ?: [[]];
        $pdo->beginTransaction();
        $pdo->exec("DELETE FROM snap_settings WHERE setting_key LIKE 'sound\\_library\\_%' " . ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite' ? "ESCAPE '\\'" : ''));
        $put = $pdo->prepare('INSERT INTO snap_settings (setting_key, setting_val) VALUES (?, ?)');
        foreach ($chunks as $i => $chunk) {
            $put->execute([SNAP_SOUND_KEY . $i, json_encode($chunk, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)]);
        }
        $pdo->commit();
        return $songs;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

/** Bytes used by the songs stored here. */
function snap_sound_used(string $root, array $songs): int {
    $used = 0;
    foreach ($songs as $song) {
        $path = snap_sound_path($root, $song);
        if ($path !== null && is_file($path)) $used += (int)filesize($path);
    }
    return $used;
}

// ── WHAT THE PAGE CAN DO ──────────────────────────────────────────────────

/**
 * Take in one uploaded song. $given is its name on the owner's computer: a title when
 * the file has none, never part of a path.
 *
 * @return array{ok:bool, error:string, song?:array}
 */
function snap_sound_add(PDO $pdo, string $root, string $skin, string $tmp, string $given, ?callable $move = null): array {
    $move ??= 'move_uploaded_file';
    $no = static fn(string $why): array => ['ok' => false, 'error' => $why];
    if (filesize($tmp) > snap_sound_song_bytes()) return $no('It is larger than ' . snap_sound_size(snap_sound_song_bytes()) . '.');
    $check = snap_sound_check_mp3($tmp);
    if (!$check['ok']) return $no($check['error']);
    $tags = snap_sound_read_tags($tmp);
    if ($tags['title'] === '') $tags['title'] = snap_sound_text((string)preg_replace('/\.mp3$/i', '', basename(str_replace('\\', '/', $given))));
    $song = ['id' => bin2hex(random_bytes(6)), 'title' => $tags['title'], 'artist' => $tags['artist'],
        'seconds' => $check['seconds'], 'file' => bin2hex(random_bytes(16)) . '.mp3'];
    $refused = '';
    $path = (string)snap_sound_path($root, $song);
    try {
        snap_sound_change($pdo, $root, $skin, static function (array $songs) use ($root, $tmp, $song, $path, $move, &$refused): array {
            if (count($songs) >= SNAP_SOUND_MAX_SONGS) $refused = 'The library is full: ' . SNAP_SOUND_MAX_SONGS . ' songs.';
            elseif (snap_sound_used($root, $songs) + filesize($tmp) > SNAP_SOUND_TOTAL_MB * 1048576) {
                $refused = 'There is no room left: all songs together can use ' . snap_sound_size(SNAP_SOUND_TOTAL_MB * 1048576) . '.';
            } elseif (!$move($tmp, $path)) $refused = 'The server could not store the file.';
            else { @chmod($path, 0644); $songs[] = $song; }
            return $songs;
        });
    } catch (Throwable $e) {
        if (is_file($path)) @unlink($path);                       // never a file the list does not know
        throw $e;
    }
    return $refused !== '' ? $no($refused) : ['ok' => true, 'error' => '', 'song' => $song];
}

/** Save titles, artists and the order. Only songs already in the library count; none can be lost here. */
function snap_sound_save(PDO $pdo, string $root, string $skin, array $rows): array {
    return snap_sound_change($pdo, $root, $skin, static function (array $songs) use ($rows): array {
        $left = array_column($songs, null, 'id');
        $new = [];
        foreach ($rows as $row) {
            $id = is_array($row) && is_string($row['id'] ?? null) ? $row['id'] : '';
            if (!isset($left[$id])) continue;
            $new[] = ['title' => snap_sound_text($row['title'] ?? ''), 'artist' => snap_sound_text($row['artist'] ?? '')] + $left[$id];
            unset($left[$id]);
        }
        return array_merge($new, array_values($left));            // added meanwhile in another window
    });
}

/** Remove one song and its file. */
function snap_sound_remove(PDO $pdo, string $root, string $skin, string $id): bool {
    $gone = null;
    snap_sound_change($pdo, $root, $skin, static function (array $songs) use ($id, &$gone): array {
        foreach ($songs as $i => $song) {
            if ($song['id'] === $id) { $gone = $song; unset($songs[$i]); }
        }
        return $songs;
    });
    if ($gone === null) return false;
    $path = snap_sound_path($root, $gone);
    if ($path !== null && !is_link($path) && is_file($path)) @unlink($path);
    return true;
}

/** "15 MB", "2 GB". */
function snap_sound_size(int $bytes): string {
    if ($bytes >= 1073741824) return rtrim(rtrim(number_format($bytes / 1073741824, 1), '0'), '.') . ' GB';
    return $bytes > 0 && $bytes < 1048576 ? max(1, (int)round($bytes / 1024)) . ' KB' : (string)(int)floor($bytes / 1048576) . ' MB';
}

/** "3:07" */
function snap_sound_time(int $seconds): string {
    return $seconds > 0 ? intdiv($seconds, 60) . ':' . str_pad((string)($seconds % 60), 2, '0', STR_PAD_LEFT) : '';
}
// ===== SNAPSMACK EOF =====
