<?php
/**
 * SNAPSMACK - Sound Library
 *
 * The owner's songs for a skin with a music player: upload, title, artist, order, remove.
 * The rules are all in core/sound-library.php.
 */

/**
 * SNAPSMACK_EOF_HEADER
 *     <?php // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 * Missing or different = truncated/corrupted. Restore before saving.
 */

require_once 'core/auth-smack.php';
smack_require_admin();
require_once 'core/sound-library.php';

$sound_settings = snap_sound_settings($pdo);
$sound_skin = (string)($sound_settings['active_skin'] ?? '');

// The Sound Library is for a skin with a music player, and only then (Sean, 17 Dec 2026):
// the menu hides it on any other skin, and a direct address is refused here.
if (!snap_sound_skin_plays($sound_skin)) {
    $sound_refusal = 'The Sound Library is for a skin with a music player. The skin you are using has none.';
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        http_response_code(403);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => false, 'error' => $sound_refusal]);
        exit;
    }
    // The skin page shows this once, as it shows its own results (smack-appearance-archive.php does the same).
    $_SESSION['gallery_flash'] = $sound_refusal;
    header('Location: smack-skin.php');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // The form token was checked by core/auth-smack.php before this line.
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    $action = (string)($_POST['action'] ?? '');
    $answer = ['ok' => false, 'error' => 'Nothing was done. Reload the page and try again.'];
    try {
        if ($action === 'upload') {
            $file = $_FILES['song'] ?? null;
            $code = is_array($file) && is_int($file['error'] ?? null) ? $file['error'] : UPLOAD_ERR_NO_FILE;
            if ($code === UPLOAD_ERR_OK && is_uploaded_file((string)$file['tmp_name'])) {
                $answer = snap_sound_add($pdo, __DIR__, $sound_skin, (string)$file['tmp_name'], (string)$file['name']);
                if ($answer['ok']) {
                    $song = $answer['song'];
                    $answer['song'] = ['id' => $song['id'], 'title' => $song['title'], 'artist' => $song['artist'],
                        'length' => snap_sound_time($song['seconds']), 'src' => SNAP_SOUND_DIR . '/' . $song['file']];
                }
            } elseif ($code === UPLOAD_ERR_INI_SIZE || $code === UPLOAD_ERR_FORM_SIZE) {
                $answer['error'] = 'It is larger than ' . snap_sound_size(snap_sound_song_bytes()) . '.';
            } else {
                $answer['error'] = 'The file did not arrive whole. Try it again.';
            }
        } elseif ($action === 'save') {
            $rows = json_decode((string)($_POST['songs'] ?? ''), true);
            if (is_array($rows)) {
                snap_sound_save($pdo, __DIR__, $sound_skin, array_slice($rows, 0, SNAP_SOUND_MAX_SONGS));
                $answer = ['ok' => true, 'error' => ''];
            }
        } elseif ($action === 'remove') {
            $answer = snap_sound_remove($pdo, __DIR__, $sound_skin, (string)($_POST['id'] ?? ''))
                ? ['ok' => true, 'error' => ''] : ['ok' => false, 'error' => 'That song is no longer in the library.'];
        }
    } catch (Throwable $e) {
        error_log('Sound Library: ' . $e->getMessage());
        $answer = ['ok' => false, 'error' => $e instanceof RuntimeException && !$e instanceof PDOException
            ? $e->getMessage() : 'The song list could not be saved.'];
    }
    $now = snap_sound_songs(snap_sound_settings($pdo)) ?? [];
    $answer['used'] = snap_sound_size(snap_sound_used(__DIR__, $now));
    $answer['count'] = count($now);
    echo json_encode($answer, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

// Songs typed into the skin's old playlist box are taken in once, and kept.
$sound_songs = snap_sound_songs($sound_settings);
if ($sound_songs === null) {
    $sound_songs = snap_sound_typed($sound_settings, $sound_skin);
    if ($sound_songs !== []) {
        try {
            $sound_songs = snap_sound_change($pdo, __DIR__, $sound_skin, static fn(array $songs): array => $songs);
        } catch (Throwable $e) { error_log('Sound Library: ' . $e->getMessage()); }
    }
}

/** One song in the list. The script copies the empty one for each new song. */
function snap_sound_row(array $song): void {
    $e = static fn($v): string => htmlspecialchars((string)$v, ENT_QUOTES);
    $src = isset($song['file']) ? SNAP_SOUND_DIR . '/' . $song['file'] : (string)($song['src'] ?? '');
    ?>
                <tr class="sound-song" data-id="<?php echo $e($song['id'] ?? ''); ?>" data-src="<?php echo $e($src); ?>">
                    <td><button type="button" class="action-view sound-play" aria-label="Play">&#x25B6;</button></td>
                    <td><input type="text" class="sound-title" maxlength="<?php echo SNAP_SOUND_TEXT; ?>" aria-label="Title" value="<?php echo $e($song['title'] ?? ''); ?>"></td>
                    <td><input type="text" class="sound-artist" maxlength="<?php echo SNAP_SOUND_TEXT; ?>" aria-label="Artist" value="<?php echo $e($song['artist'] ?? ''); ?>"></td>
                    <td class="sound-length"><?php echo $e(snap_sound_time((int)($song['seconds'] ?? 0))); ?></td>
                    <td class="sound-actions">
                        <button type="button" class="action-edit sound-up" aria-label="Move up">&#x25B2;</button>
                        <button type="button" class="action-edit sound-down" aria-label="Move down">&#x25BC;</button>
                        <button type="button" class="action-delete sound-remove">REMOVE</button>
                    </td>
                </tr>
<?php
}

$sound_limit = snap_sound_song_bytes();
$page_title = 'Sound Library';
include 'core/admin-header.php';
include 'core/sidebar.php';
?>

<div class="main" id="sound-library" data-song-bytes="<?php echo $sound_limit; ?>" data-song-size="<?php echo htmlspecialchars(snap_sound_size($sound_limit), ENT_QUOTES); ?>" data-per-upload="<?php echo SNAP_SOUND_PER_UPLOAD; ?>">
    <div class="header-row header-row--ruled">
        <h2>SOUND LIBRARY</h2>
    </div>

    <div class="box">
        <h3>UPLOAD SONGS</h3>
        <label class="file-upload-wrapper" id="sound-drop">
            <span class="file-custom-btn">CHOOSE MP3 FILES</span>
            <span class="file-name-display">or drag them here</span>
            <input type="file" id="sound-files" accept=".mp3,audio/mpeg" multiple class="file-input-hidden">
        </label>
        <p class="dim">
            MP3 files, up to <?php echo snap_sound_size($sound_limit); ?> a song<?php if ($sound_limit < SNAP_SOUND_SONG_MB * 1048576): ?> (your web host's limit; SnapSmack allows <?php echo SNAP_SOUND_SONG_MB; ?> MB)<?php endif; ?>
            and <?php echo SNAP_SOUND_PER_UPLOAD; ?> at a time.
            The library holds <?php echo SNAP_SOUND_MAX_SONGS; ?> songs and <?php echo snap_sound_size(SNAP_SOUND_TOTAL_MB * 1048576); ?> in all.
            In use: <span id="sound-count"><?php echo count($sound_songs); ?></span> songs, <span id="sound-used"><?php echo snap_sound_size(snap_sound_used(__DIR__, $sound_songs)); ?></span>.
        </p>
        <p>Only upload music you made or have permission to use.</p>
        <p>Anyone who can play a song here can also download it, with any artwork or lyrics stored inside the file.</p>
        <ul id="sound-progress" aria-live="polite"></ul>
    </div>

    <div class="box">
        <h3>YOUR SONGS</h3>
        <p id="sound-empty"<?php if ($sound_songs !== []) echo ' hidden'; ?>>No songs yet. The music player stays hidden on your site until you add one.</p>
        <div id="sound-list"<?php if ($sound_songs === []) echo ' hidden'; ?>>
            <table class="data-table sound-table">
                <thead><tr><th class="data-th">PLAY</th><th class="data-th">TITLE</th><th class="data-th">ARTIST</th><th class="data-th">LENGTH</th><th class="data-th">ORDER</th></tr></thead>
                <tbody id="sound-songs">
<?php foreach ($sound_songs as $song) snap_sound_row($song); ?>
                </tbody>
            </table>
            <button type="button" class="btn-smack" id="sound-save">SAVE TITLES AND ORDER</button>
        </div>
        <p id="sound-status" role="status"></p>
        <template id="sound-row"><?php snap_sound_row([]); ?></template>
    </div>
</div>

<script src="assets/js/ss-engine-sound-library.js?v=<?php echo SNAPSMACK_VERSION_SHORT; ?>"></script>

<?php include 'core/admin-footer.php'; ?>
<?php // ===== SNAPSMACK EOF =====
