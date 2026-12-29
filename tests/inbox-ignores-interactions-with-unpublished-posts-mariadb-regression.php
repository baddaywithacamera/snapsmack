<?php
declare(strict_types=1);

// SNAPSMACK_EOF_HEADER
// Last non-empty line must be: // ===== SNAPSMACK EOF =====

/**
 * SS-2205 (Sean, 29 Dec 2026, room 22487). A remote actor who is not a
 * follower can like, boost or reply to a post by its id, and ids run in
 * order, so a post that is not public can be named without being seen. The
 * inbox must not record, notify or forward an interaction with a post we
 * would not serve: a draft, a scheduled post, one kept out of the fediverse,
 * a draft longform post or a draft photograph.
 *
 * Real MariaDB with the canonical tables, and the REAL inbox handler and its
 * helpers lifted out of core/fediverse.php. Stand-ins only for the network,
 * notifications, the inbox log, the follower list and "is this URL ours".
 * Every non-public case asserts no row, no notification and no forward -- not
 * just the 202 -- and the published controls assert all three DO happen, so a
 * handler that refused everything fails.
 *
 * Needs SNAPSMACK_MARIADB_BIN. It does NOT skip.
 */

$root = dirname(__DIR__);

if (!in_array('mysql', PDO::getAvailableDrivers(), true)) {
    if (getenv('SNAPSMACK_PDO_MYSQL_REEXEC') === '1') {
        fwrite(STDERR, "FAIL: pdo_mysql is not available even with -d extension=pdo_mysql.\n");
        exit(1);
    }
    putenv('SNAPSMACK_PDO_MYSQL_REEXEC=1');
    $code = 0;
    passthru(escapeshellarg(PHP_BINARY) . ' -d extension=pdo_mysql ' . escapeshellarg(__FILE__), $code);
    exit($code);
}
$binDir = (string)getenv('SNAPSMACK_MARIADB_BIN');
$needed = PHP_OS_FAMILY === 'Windows' ? ['mariadb-install-db.exe', 'mariadbd.exe'] : ['mariadb-install-db', 'mariadbd'];
if ($binDir === '' || !is_dir($binDir)) {
    fwrite(STDERR, "FAIL: SNAPSMACK_MARIADB_BIN is not set to a MariaDB bin directory. This test does not skip.\n");
    exit(1);
}

// ── stand-ins ───────────────────────────────────────────────────────────────
$GLOBALS['ia_notes'] = []; $GLOBALS['ia_fwd'] = []; $GLOBALS['ia_log'] = [];
function sv_actor_url(array $s): string { return 'https://site.example/ap/actor'; }
function sv_url_is_public(string $u): bool { return true; }
function sv_url_is_ours(string $u, array $s): bool { return str_starts_with($u, 'https://site.example/'); }
function sv_queue_delivery(PDO $p, string $inbox, string $json, ?string $dedupe = null): int { $GLOBALS['ia_fwd'][] = $inbox; return 1; }
function sv_follower_inboxes(PDO $p): array { return ['https://follower.example/inbox']; }
function sv_cache_actor(PDO $p, array $a): void {}
function sv_notify(...$a): void { $GLOBALS['ia_notes'][] = $a[1] . ' ' . ($a[4] ?? ''); }
function sv_is_following(PDO $p, string $a): bool { return false; }
function sv_inbox_log(PDO $p, string $t, string $a, ?string $o, string $m): void { $GLOBALS['ia_log'][] = "{$t}: {$m}"; }
function sv_fetch_ap(string $u, $s = null): ?array { return null; }
function sv_ingest_timeline(...$a) { return null; }
function sv_capture_dm(...$a): void {}

// ── the REAL functions, lifted with PHP's tokenizer ─────────────────────────
$tokens = token_get_all((string)file_get_contents($root . '/core/fediverse.php'));
$lift = static function (string $name) use ($tokens): void {
    $out = null; $depth = 0; $opened = false; $n = count($tokens);
    for ($i = 0; $i < $n; $i++) {
        $t = $tokens[$i];
        if ($out === null) {
            if (is_array($t) && $t[0] === T_FUNCTION) {
                $j = $i + 1;
                while ($j < $n && is_array($tokens[$j]) && $tokens[$j][0] === T_WHITESPACE) $j++;
                if ($j < $n && is_array($tokens[$j]) && $tokens[$j][0] === T_STRING && $tokens[$j][1] === $name) { $out = 'function ' . $name; $i = $j; }
            }
            continue;
        }
        $out .= is_array($t) ? $t[1] : $t;
        if ($t === '{' || (is_array($t) && ($t[0] === T_CURLY_OPEN || $t[0] === T_DOLLAR_OPEN_CURLY_BRACES))) { $depth++; $opened = true; }
        elseif ($t === '}') { $depth--; if ($opened && $depth === 0) break; }
    }
    if ($out === null || $depth !== 0) { fwrite(STDERR, "FAIL: could not lift {$name}\n"); exit(1); }
    eval($out);
};
foreach (['sv_is_direct', 'sv_reply_is_public', 'sv_activity_object_uri', 'sv_verify_forwarded_create',
          'sv_handle_inbox', 'sv_resolve_target', 'sv_target_image_id', 'sv_forward_to_followers',
          'sv_post_row', 'sv_federated_post_row', 'sv_image_row'] as $fn) {
    $lift($fn);
}
// The check this change adds. Absent before it, so the red run uses the
// handler as it was; present after, and the handler calls it.
$hasCheck = false;
foreach ($tokens as $i => $t) {
    if (is_array($t) && $t[0] === T_STRING && $t[1] === 'sv_target_is_public'
        && is_array($tokens[$i - 2] ?? null) && $tokens[$i - 2][0] === T_FUNCTION) { $hasCheck = true; break; }
}
if ($hasCheck) $lift('sv_target_is_public');

$fails = []; $checks = 0;
$check = static function (string $what, bool $ok, string $saw = '') use (&$fails, &$checks): void {
    $checks++;
    echo ($ok ? '  PASS  ' : '  FAIL  ') . $what . ($ok || $saw === '' ? '' : "\n          saw: {$saw}") . "\n";
    if (!$ok) $fails[] = $what;
};
$freePort = static function (): int {
    $sock = stream_socket_server('tcp://127.0.0.1:0');
    $name = (string)stream_socket_get_name($sock, false); fclose($sock);
    return (int)substr($name, strrpos($name, ':') + 1);
};
$rmtree = static function (string $path) use (&$rmtree): void {
    if (!is_dir($path)) { @unlink($path); return; }
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $item) {
        $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
    }
    @rmdir($path);
};

echo "SS-2205: the inbox ignores interactions with posts that are not public (real MariaDB)\n\n";
$work = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ss2205-vis-' . bin2hex(random_bytes(4));
$dataDir = $work . DIRECTORY_SEPARATOR . 'mariadb';
$dbLog = $work . DIRECTORY_SEPARATOR . 'mariadb.log';
@mkdir($work, 0777, true);
$port = $freePort();
$password = bin2hex(random_bytes(16));
$nullIn = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
$db = null;

try {
    exec(escapeshellarg($binDir . DIRECTORY_SEPARATOR . $needed[0]) . ' --datadir=' . escapeshellarg($dataDir) . ' --port=' . $port
        . ' --password=' . escapeshellarg($password) . ' --silent 2>&1', $out, $code);
    if ($code !== 0) throw new RuntimeException('install-db failed: ' . implode(' | ', array_slice($out, -3)));
    $db = proc_open([$binDir . DIRECTORY_SEPARATOR . $needed[1], '--defaults-file=' . $dataDir . DIRECTORY_SEPARATOR . 'my.ini',
                     '--bind-address=127.0.0.1', '--port=' . $port],
                    [0 => ['file', $nullIn, 'r'], 1 => ['file', $dbLog, 'w'], 2 => ['file', $dbLog, 'a']], $pipes);
    $dsn = "mysql:host=127.0.0.1;port={$port};charset=utf8mb4";
    $admin = null;
    for ($i = 0; $i < 100 && $admin === null; $i++) {
        try { $admin = new PDO($dsn, 'root', $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]); } catch (Throwable $e) { usleep(150000); }
    }
    if ($admin === null) throw new RuntimeException('mariadbd never answered; see ' . $dbLog);
    $admin->exec('CREATE DATABASE site CHARACTER SET utf8mb4');
    $pdo = new PDO($dsn . ';dbname=site', 'root', $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);

    // The canonical tables, exactly (database/schema/snapsmack_canonical.sql).
    $schema = (string)file_get_contents($root . '/database/schema/snapsmack_canonical.sql');
    foreach (['snap_posts', 'snap_images', 'snap_post_images', 'snap_comments', 'snap_ap_likes', 'snap_ap_boosts'] as $table) {
        if (!preg_match('/CREATE TABLE IF NOT EXISTS `' . $table . '` \(.*?\) ENGINE=InnoDB[^;]*;/s', $schema, $m)) {
            throw new RuntimeException("{$table} is not in the canonical schema");
        }
        $pdo->exec($m[0]);
    }

    // Posts: 1 published (control), 2 draft, 3 scheduled, 4 kept out of the
    // fediverse, 5 draft longform. Each post's cover photograph is 1N.
    $post = $pdo->prepare("INSERT INTO snap_posts (id, title, slug, status, post_type, fedi_enabled, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)");
    $img  = $pdo->prepare("INSERT INTO snap_images (id, img_title, img_slug, img_date, img_file, img_status, post_id) VALUES (?, ?, ?, ?, ?, ?, ?)");
    $link = $pdo->prepare("INSERT INTO snap_post_images (post_id, image_id, is_cover, sort_position) VALUES (?, ?, 1, 0)");
    foreach ([[1, 'published', 'single', 1, '-1 day'], [2, 'draft', 'single', 1, '-1 day'], [3, 'published', 'single', 1, '+3 day'],
              [4, 'published', 'single', 0, '-1 day'], [5, 'draft', 'longform', 1, '-1 day']] as [$id, $status, $type, $fedi, $when]) {
        $at = date('Y-m-d H:i:s', strtotime($when));
        $post->execute([$id, "Post {$id}", "post-{$id}", $status, $type, $fedi, $at]);
        if ($type !== 'longform') {
            $img->execute([10 + $id, "Photo {$id}", "ig-post-{$id}", $at, "p{$id}.jpg", 'published', $id]);
            $link->execute([$id, 10 + $id]);
        }
    }
    // Standalone photographs: 21 published (control), 22 draft.
    $img->execute([21, 'Standalone', 'ig-standalone-21', date('Y-m-d H:i:s', strtotime('-1 day')), 's21.jpg', 'published', null]);
    $img->execute([22, 'Draft photo', 'ig-standalone-22', date('Y-m-d H:i:s', strtotime('-1 day')), 's22.jpg', 'draft', null]);

    // Local comments, the target of a reply to a comment (/ap/note/c/N):
    // 31 approved on the published post's photograph (control), 32 approved on
    // the draft post's photograph, 33 not approved on the published post's.
    $cmt = $pdo->prepare("INSERT INTO snap_comments (id, img_id, comment_author, comment_text, is_approved, ap_source) VALUES (?, ?, 'owner', 'a comment', ?, 'local')");
    $cmt->execute([31, 11, 1]);
    $cmt->execute([32, 12, 1]);
    $cmt->execute([33, 11, 0]);

    $settings = [];
    $stranger = 'https://other.example/users/stranger';
    $actor = ['id' => $stranger, 'preferredUsername' => 'stranger'];
    $n = 0;
    $send = static function (array $activity) use ($pdo, &$settings, $actor, $stranger): int {
        $activity['actor'] = $stranger;
        $activity['_signed_by'] = $stranger;
        return sv_handle_inbox($pdo, $settings, $activity, $actor);
    };
    $count = static fn(string $sql, array $args): int => (int)(function () use ($pdo, $sql, $args) {
        $s = $pdo->prepare($sql); $s->execute($args); return $s->fetchColumn();
    })();

    $targets = [
        'published post (control)'       => ['p/1', true,  'post', 1, 11],
        'draft post'                     => ['p/2', false, 'post', 2, 12],
        'scheduled post'                 => ['p/3', false, 'post', 3, 13],
        'post kept out of the fediverse' => ['p/4', false, 'post', 4, 14],
        'draft longform post'            => ['l/5', false, 'longform', 5, 0],
        'published photograph (control)' => ['i/21', true, 'image', 21, 21],
        'draft photograph'               => ['i/22', false, 'image', 22, 22],
    ];
    foreach ($targets as $label => [$path, $public, $ttype, $tid, $imgId]) {
        $url = 'https://site.example/ap/note/' . $path;
        $GLOBALS['ia_notes'] = []; $GLOBALS['ia_fwd'] = [];

        $send(['type' => 'Like', 'object' => $url]);
        $likes = $count("SELECT COUNT(*) FROM snap_ap_likes WHERE target_type = ? AND target_id = ?", [$ttype, $tid]);
        $send(['type' => 'Announce', 'object' => $url, 'to' => ['https://www.w3.org/ns/activitystreams#Public']]);
        $boosts = $count("SELECT COUNT(*) FROM snap_ap_boosts WHERE target_type = ? AND target_id = ?", [$ttype, $tid]);
        $n++;
        $send(['type' => 'Create', 'to' => ['https://www.w3.org/ns/activitystreams#Public'],
               'object' => ['id' => "https://other.example/notes/{$n}", 'type' => 'Note', 'attributedTo' => $stranger,
                            'to' => ['https://www.w3.org/ns/activitystreams#Public'], 'inReplyTo' => $url,
                            'content' => '<p>a reply</p>']]);
        $comments = $count("SELECT COUNT(*) FROM snap_comments WHERE ap_object_id = ?", ["https://other.example/notes/{$n}"]);
        $notes = count($GLOBALS['ia_notes']);
        $fwd = count($GLOBALS['ia_fwd']);

        if ($public) {
            $check("{$label}: the like, boost and reply are recorded, notified and the reply forwarded",
                $likes === 1 && $boosts === 1 && $comments === 1 && $notes === 3 && $fwd === 1,
                "likes={$likes} boosts={$boosts} comments={$comments} notifications={$notes} forwards={$fwd}");
        } else {
            $check("{$label}: no like, boost or comment is recorded",
                $likes === 0 && $boosts === 0 && $comments === 0, "likes={$likes} boosts={$boosts} comments={$comments}");
            $check("{$label}: nothing is notified or forwarded",
                $notes === 0 && $fwd === 0, "notifications={$notes} forwards={$fwd}");
        }
    }

    // A reply to one of our comments. A like or boost of a comment is not
    // recorded in any case, so only the reply is exercised here.
    $comment_targets = [
        'reply to an approved comment on a published post (control)' => [31, true],
        'reply to an approved comment on a draft post'                => [32, false],
        'reply to a comment that is not approved'                     => [33, false],
    ];
    foreach ($comment_targets as $label => [$cid, $public]) {
        $GLOBALS['ia_notes'] = []; $GLOBALS['ia_fwd'] = [];
        $n++;
        $send(['type' => 'Create', 'to' => ['https://www.w3.org/ns/activitystreams#Public'],
               'object' => ['id' => "https://other.example/notes/{$n}", 'type' => 'Note', 'attributedTo' => $stranger,
                            'to' => ['https://www.w3.org/ns/activitystreams#Public'],
                            'inReplyTo' => 'https://site.example/ap/note/c/' . $cid, 'content' => '<p>a reply to a comment</p>']]);
        $comments = $count("SELECT COUNT(*) FROM snap_comments WHERE ap_object_id = ?", ["https://other.example/notes/{$n}"]);
        $notes = count($GLOBALS['ia_notes']);
        $fwd = count($GLOBALS['ia_fwd']);
        if ($public) {
            $check("{$label}: stored, notified and forwarded",
                $comments === 1 && $notes === 1 && $fwd === 1, "comments={$comments} notifications={$notes} forwards={$fwd}");
        } else {
            $check("{$label}: not stored, notified or forwarded",
                $comments === 0 && $notes === 0 && $fwd === 0, "comments={$comments} notifications={$notes} forwards={$fwd}");
        }
    }
} catch (Throwable $e) {
    $check('the fixture ran', false, $e->getMessage());
} finally {
    $pdo = null; $admin = null;
    if (is_resource($db)) { @proc_terminate($db); @proc_close($db); }
    usleep(300000);
    if (!$fails) $rmtree($work); else echo "\n  Kept for inspection: {$work}\n";
}

echo "\n" . ($fails ? 'FAIL' : 'PASS') . " ({$checks} checks" . ($fails ? ', ' . count($fails) . ' failed' : '') . ")\n";
exit($fails ? 1 : 0);
// ===== SNAPSMACK EOF =====
