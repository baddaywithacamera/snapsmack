<?php
/**
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 *
 * SHOTS FIRED's scheduling endpoint, smack-schedule.php, EXECUTED rather than
 * read. Every case runs the real file in a child PHP process against a
 * throwaway SQLite database, with only core/api-auth.php replaced by a stub that
 * hands over the database (authentication itself is covered elsewhere).
 *
 * Why it exists: SHOTS FIRED 0.1.1 taught the endpoint to schedule SMACKTALK
 * long-form posts. On a SMACKTALK site the publication gate is
 * snap_posts.created_at (every public path filters created_at <= NOW()); image
 * modes keep snap_images.img_date. An old client sends no "kind", so on a
 * SMACKTALK site it must be refused rather than allowed to restamp an essay by
 * an image id. Before this the endpoint answered SMACKTALK sites with a bare
 * 409 that the client showed as "HTTP 409". (Code review, room 14938, F4.)
 */

$failures = [];
$checks   = 0;
function sched_check(bool $ok, string $msg): void {
    global $failures, $checks;
    $checks++;
    if (!$ok) $failures[] = $msg;
}

if (!extension_loaded('pdo_sqlite')) {
    echo "SKIP: pdo_sqlite is not loaded\n";
    exit(0);
}

$root = dirname(__DIR__);
$work = sys_get_temp_dir() . '/ss-schedule-' . bin2hex(random_bytes(6));
mkdir($work . '/core', 0777, true);
copy($root . '/smack-schedule.php', $work . '/smack-schedule.php');
file_put_contents($work . '/core/api-auth.php',
    "<?php\n// Test stub: authentication has already passed.\n\$pdo = \$GLOBALS['SCHED_TEST_PDO'];\n");

$db = $work . '/schedule.sqlite';
$seed = new PDO('sqlite:' . $db);
$seed->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$seed->exec("CREATE TABLE snap_settings(setting_key TEXT, setting_val TEXT)");
$seed->exec("CREATE TABLE snap_posts(id INTEGER PRIMARY KEY, title TEXT, status TEXT, post_type TEXT, created_at TEXT)");
$seed->exec("CREATE TABLE snap_images(id INTEGER PRIMARY KEY, img_title TEXT, img_status TEXT, img_date TEXT, img_file TEXT, img_thumb_square TEXT, post_id INTEGER)");
$seed->exec("INSERT INTO snap_posts VALUES
    (1,'future essay','published','longform','2026-12-20 09:00:00'),
    (2,'past essay','published','longform','2026-11-01 09:00:00'),
    (3,'draft essay','draft','longform','2026-12-21 09:00:00'),
    (4,'future photo post','published','single','2026-12-22 09:00:00')");
$seed->exec("INSERT INTO snap_images VALUES (10,'future photo','published','2026-12-23 09:00:00','a.jpg','t.jpg',4)");
$seed = null;

// The child sets the request, fixes NOW() to a known instant, includes the real
// endpoint, and prints "<status>\n<body>". Output is buffered so the endpoint's
// own http_response_code() calls take effect under the CLI.
$runner = $work . '/run.php';
file_put_contents($runner, <<<'PHP'
<?php
ob_start();
[, $db, $mode, $method, $query, $post] = $argv;
$pdo = new PDO('sqlite:' . $db);
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$now = static fn () => '2026-12-08 12:00:00';
if (method_exists($pdo, 'createFunction')) { $pdo->createFunction('NOW', $now, 0); }
else { @$pdo->sqliteCreateFunction('NOW', $now, 0); }
$pdo->exec("DELETE FROM snap_settings");
$pdo->prepare("INSERT INTO snap_settings VALUES ('site_mode', ?)")->execute([$mode]);
$GLOBALS['SCHED_TEST_PDO'] = $pdo;
parse_str($query, $_GET);
$_POST = json_decode((string)base64_decode($post), true) ?: [];
$_SERVER['REQUEST_METHOD'] = $method;
chdir(__DIR__);
// The endpoint ends some requests with exit, so the result is printed from a
// shutdown handler, which runs on both the exit and the fall-through paths.
register_shutdown_function(static function (): void {
    $body = (string)ob_get_clean();
    echo (http_response_code() ?: 200), "\n", $body;
});
include __DIR__ . '/smack-schedule.php';
PHP);

function sched_call(string $runner, string $db, string $mode, string $method, string $query, array $post = []): array {
    $cmd = escapeshellarg(PHP_BINARY) . ' -d display_errors=stderr ' . escapeshellarg($runner) . ' '
         . escapeshellarg($db) . ' ' . escapeshellarg($mode) . ' ' . escapeshellarg($method) . ' '
         . escapeshellarg($query) . ' ' . escapeshellarg(base64_encode(json_encode($post)));
    // base64: on Windows escapeshellarg() turns double quotes into spaces,
    // which would silently empty every POST body.
    $out = (string)shell_exec($cmd . ' 2>' . (PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null'));
    $parts = explode("\n", $out, 2);
    return [(int)$parts[0], json_decode($parts[1] ?? '', true)];
}
function sched_db(string $db, string $sql): string {
    $pdo = new PDO('sqlite:' . $db);
    return (string)$pdo->query($sql)->fetchColumn();
}

// 1. SMACKTALK list: only the future, published, long-form post, marked longform.
[$code, $json] = sched_call($runner, $db, 'smacktalk', 'GET', 'action=list');
sched_check($code === 200 && ($json['ok'] ?? false) === true, 'SMACKTALK list did not answer 200 ok');
$ids = array_column($json['posts'] ?? [], 'snap_id');
sched_check($ids === [1], 'SMACKTALK list must hold only the future published essay, got ' . json_encode($ids));
sched_check(($json['posts'][0]['kind'] ?? '') === 'longform', 'SMACKTALK rows must carry kind=longform');

// 2. Reschedule an essay with the explicit kind: it moves.
[$code, $json] = sched_call($runner, $db, 'smacktalk', 'POST', '',
    ['action' => 'set_date', 'snap_id' => '1', 'img_date' => '2026-12-25 10:00', 'kind' => 'longform']);
sched_check($code === 200 && ($json['kind'] ?? '') === 'longform', 'long-form reschedule did not succeed');
sched_check(sched_db($db, 'SELECT created_at FROM snap_posts WHERE id=1') === '2026-12-25 10:00:00',
    'long-form reschedule did not restamp snap_posts.created_at');

// 3. An old client (no kind) on a SMACKTALK site is refused and changes nothing.
[$code, $json] = sched_call($runner, $db, 'smacktalk', 'POST', '',
    ['action' => 'set_date', 'snap_id' => '1', 'img_date' => '2026-12-30 10:00']);
sched_check($code === 409 && ($json['ok'] ?? true) === false, 'a kindless reschedule on SMACKTALK was not refused 409');
sched_check(sched_db($db, 'SELECT created_at FROM snap_posts WHERE id=1') === '2026-12-25 10:00:00',
    'a refused kindless reschedule still changed the essay');

// 4. A reschedule over GET is refused.
[$code, $json] = sched_call($runner, $db, 'smacktalk', 'GET', 'action=set_date&snap_id=1&img_date=2026-12-31');
sched_check($code === 405, 'set_date over GET was not refused 405');
sched_check(sched_db($db, 'SELECT created_at FROM snap_posts WHERE id=1') === '2026-12-25 10:00:00',
    'set_date over GET changed the essay');

// 5. A draft essay, and 6. a non-long-form post id on a SMACKTALK site: not found.
[$code] = sched_call($runner, $db, 'smacktalk', 'POST', '',
    ['action' => 'set_date', 'snap_id' => '3', 'img_date' => '2026-12-26 10:00', 'kind' => 'longform']);
sched_check($code === 404, 'a draft essay was reschedulable');
[$code] = sched_call($runner, $db, 'smacktalk', 'POST', '',
    ['action' => 'set_date', 'snap_id' => '4', 'img_date' => '2026-12-26 10:00', 'kind' => 'longform']);
sched_check($code === 404, 'a photo post id was reschedulable as an essay');
sched_check(sched_db($db, 'SELECT created_at FROM snap_posts WHERE id=3') === '2026-12-21 09:00:00'
    && sched_db($db, 'SELECT created_at FROM snap_posts WHERE id=4') === '2026-12-22 09:00:00',
    'a refused reschedule changed a draft or photo post');

// 7. Photoblog list and 8. an old client's reschedule keep working, as images.
[$code, $json] = sched_call($runner, $db, 'photoblog', 'GET', 'action=list');
sched_check($code === 200 && array_column($json['posts'] ?? [], 'snap_id') === [10],
    'photoblog list no longer returns the future image');
sched_check(($json['posts'][0]['kind'] ?? '') === 'image', 'photoblog rows must carry kind=image');
[$code, $json] = sched_call($runner, $db, 'photoblog', 'POST', '',
    ['action' => 'set_date', 'snap_id' => '10', 'img_date' => '2026-12-27 10:00']);
sched_check($code === 200 && ($json['kind'] ?? '') === 'image', 'an old client could no longer reschedule an image');
sched_check(sched_db($db, 'SELECT img_date FROM snap_images WHERE id=10') === '2026-12-27 10:00:00',
    'the image reschedule did not restamp snap_images.img_date');

// 9. An unsupported site type gets a plain message, not a bare status.
[$code, $json] = sched_call($runner, $db, 'gramofsmack', 'GET', 'action=list');
sched_check($code === 409 && ($json['site_mode'] ?? '') === 'gramofsmack'
    && str_contains((string)($json['error'] ?? ''), 'does not support scheduling'),
    'an unsupported site type did not get the plain refusal');

// Clean up the throwaway install.
foreach (['run.php', 'smack-schedule.php', 'core/api-auth.php', 'schedule.sqlite'] as $f) @unlink($work . '/' . $f);
@rmdir($work . '/core');
@rmdir($work);

if ($failures) {
    echo "FAIL: " . count($failures) . " of {$checks}\n - " . implode("\n - ", $failures) . "\n";
    exit(1);
}
echo "PASS: {$checks} checks\n";

// ===== SNAPSMACK EOF =====
