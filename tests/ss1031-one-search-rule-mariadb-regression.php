<?php
declare(strict_types=1);
// SNAPSMACK_EOF_HEADER
// Last non-empty line must be the PHP SNAPSMACK EOF marker.
//
// SS-1031. ONE SEARCH RULE, on real MariaDB (the fleet's engine; sqlite is
// not evidence about LIKE ... ESCAPE on MySQL).
//
// On foundtextures.ca (0.7.993D) a post with STEEL in its title and PATINA in
// its description was found by "steel" and by "patina" but not by
// "steel patina": the ?q= search took the whole query as one phrase. The
// archive's search split it into words. They also read different fields, and
// neither matched % or _ literally. core/search-terms.php is now the one rule
// for PublicRepository::search(), ::archivePhotographs() and archive.php.
//
// Seeds the canonical schema and runs both repository searches on the same
// data. Boot and helpers are copied from
// tests/fleet-login-pending-lock-mariadb-regression.php.

$root = dirname(__DIR__);

if (!in_array('mysql', PDO::getAvailableDrivers(), true)) {
    if (getenv('SNAPSMACK_PDO_MYSQL_REEXEC') === '1') {
        fwrite(STDERR, "FAIL: pdo_mysql is not available even with -d extension=pdo_mysql.\n"
            . "      This test runs against real MariaDB and will not fall back to sqlite.\n");
        exit(1);
    }
    putenv('SNAPSMACK_PDO_MYSQL_REEXEC=1');
    $code = 0;
    passthru(escapeshellarg(PHP_BINARY) . ' -d extension=pdo_mysql ' . escapeshellarg(__FILE__), $code);
    exit($code);
}


$binDir = (string)getenv('SNAPSMACK_MARIADB_BIN');
$needed = PHP_OS_FAMILY === 'Windows'
    ? ['mariadb-install-db.exe', 'mariadbd.exe', 'mariadb.exe']
    : ['mariadb-install-db', 'mariadbd', 'mariadb'];
if ($binDir === '' || !is_dir($binDir)) {
    fwrite(STDERR, "FAIL: SNAPSMACK_MARIADB_BIN is not set to a MariaDB bin directory.\n"
        . "      This test does not skip (room 9248). The durable fixture is\n"
        . "      C:\\snapsmack\\fixtures\\mariadb-11.4.14-winx64\\bin.\n");
    exit(1);
}
foreach ($needed as $exe) {
    if (!is_file($binDir . DIRECTORY_SEPARATOR . $exe)) {
        fwrite(STDERR, "FAIL: {$exe} is not in SNAPSMACK_MARIADB_BIN ({$binDir}).\n");
        exit(1);
    }
}
$binDir = (string)getenv('SNAPSMACK_MARIADB_BIN');
$needed = PHP_OS_FAMILY === 'Windows' ? ['mariadb-install-db.exe', 'mariadbd.exe'] : ['mariadb-install-db', 'mariadbd'];
if ($binDir === '' || !is_dir($binDir)) {
    fwrite(STDERR, "FAIL: SNAPSMACK_MARIADB_BIN is not set to a MariaDB bin directory. This test does not skip.\n");
    exit(1);
}
require_once $root . '/core/public-repository.php';
require_once $root . '/core/search-terms.php';

$fails = [];
$checks = 0;
$check = static function (string $what, bool $ok, string $saw = '') use (&$fails, &$checks): void {
    $checks++;
    echo ($ok ? '  PASS  ' : '  FAIL  ') . $what . ($ok || $saw === '' ? '' : "\n          saw: {$saw}") . "\n";
    if (!$ok) $fails[] = $what;
};
$freePort = static function (): int {
    $sock = stream_socket_server('tcp://127.0.0.1:0');
    $name = (string)stream_socket_get_name($sock, false);
    fclose($sock);
    return (int)substr($name, strrpos($name, ':') + 1);
};
$rmtree = static function (string $path) use (&$rmtree): void {
    if (!is_dir($path)) { @unlink($path); return; }
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $item) {
        $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
    }
    @rmdir($path);
};


echo "SS-1031: one search rule for every visitor search (real MariaDB)\n\n";
$work = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ss1031-search-' . bin2hex(random_bytes(4));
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
    $pdo = new PDO($dsn . ';dbname=site', 'root', $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false]);
    // The canonical schema, every table, exactly as an install gets it.
    $schema = (string)file_get_contents($root . '/database/schema/snapsmack_canonical.sql');
    preg_match_all('/CREATE TABLE IF NOT EXISTS `[a-z_]+` \(.*?\) ENGINE=InnoDB[^;]*;/s', $schema, $tables);
    foreach ($tables[0] as $ddl) $pdo->exec($ddl);

    $img = $pdo->prepare("INSERT INTO snap_images (id,img_title,img_slug,img_description,img_alt,img_date,img_file,img_status)
                          VALUES (?,?,?,?,?,NOW() - INTERVAL 1 DAY,?,'published')");
    $photos = [
        1 => ['Steel bridge', 'steel-bridge', 'Weathered with a green patina.', ''],
        2 => ['Steel door', 'steel-door', 'Fresh paint.', ''],
        3 => ['Untitled', 'alt-only', 'Nothing here.', 'A brass lantern'],
        4 => ['Sale 100% off', 'percent', 'Sign.', ''],
        5 => ['Sale 1000 off', 'thousand', 'Sign.', ''],
        6 => ['File a_b', 'underscore', 'Name.', ''],
        7 => ['File axb', 'letter', 'Name.', ''],
        8 => ['Tagged only', 'tagged', 'Plain.', ''],
    ];
    foreach ($photos as $id => [$t, $s, $d, $a]) $img->execute([$id, $t, $s, $d, $a, "img_uploads/{$s}.jpg"]);
    $pdo->exec("INSERT INTO snap_tags (id,tag,slug) VALUES (1,'rust','rust')");
    $pdo->exec("INSERT INTO snap_image_tags (image_id,tag_id) VALUES (8,1)");
    $pdo->exec("INSERT INTO snap_posts (id,title,slug,description,content,post_type,status,created_at)
                VALUES (1,'STEEL study','steel-study','Notes on PATINA.','', 'single','published',NOW() - INTERVAL 1 DAY),
                       (2,'STEEL alone','steel-alone','Nothing else.','', 'single','published',NOW() - INTERVAL 1 DAY)");

    $repo = new SnapPublicRepository($pdo);
    $ids = static fn(array $rows): array => array_map(static fn($r) => (int)$r['id'], $rows);
    $search = static function (string $q) use ($repo, $ids): array {
        $r = $repo->search($q, 50, 0);
        $p = $ids($r['photographs']); sort($p);
        $q2 = $ids($r['posts']); sort($q2);
        return [$p, $q2];
    };
    $archive = static function (string $q) use ($repo, $ids): array {
        $p = $ids($repo->archivePhotographs(50, 0, 0, 0, $q)); sort($p); return $p;
    };

    // The reported case: two words in two different fields.
    [$p, $posts] = $search('steel patina');
    $check('search: "steel patina" finds the post with STEEL in its title and PATINA in its description, not the other',
        $posts === [1], json_encode($posts));
    $check('search: "steel patina" finds the photograph with steel in its title and patina in its description, not the plain one',
        $p === [1], json_encode($p));
    $check('archive: the same query gives the same photograph', $archive('steel patina') === [1], json_encode($archive('steel patina')));
    $check('order does not matter: "patina steel" gives the same', $search('patina steel') === [[1], [1]], json_encode($search('patina steel')));

    // Fields now agree: alt text is read by both.
    $check('alt text: "lantern" is found by search', $search('lantern')[0] === [3], json_encode($search('lantern')));
    $check('alt text: "lantern" is found by the archive too (it was not)', $archive('lantern') === [3], json_encode($archive('lantern')));

    // A hashtag is its tag.
    $check('hashtag: "#rust" reaches the rust tag on both paths', $search('#rust')[0] === [8] && $archive('#rust') === [8],
        json_encode([$search('#rust'), $archive('#rust')]));

    // % and _ are literal.
    $check('literal %: "100%" finds the 100% sign and not the 1000 one', $search('100%')[0] === [4] && $archive('100%') === [4],
        json_encode([$search('100%'), $archive('100%')]));
    $check('literal _: "a_b" finds a_b and not axb', $search('a_b')[0] === [6] && $archive('a_b') === [6],
        json_encode([$search('a_b'), $archive('a_b')]));

    // Nothing to search for is nothing found, not everything.
    $check('a query of only "#" finds nothing on the search page', $search('#') === [[], []], json_encode($search('#')));

    // Muse 20252: a query that was typed but holds no words (only "#") must
    // FIND NOTHING on the archive paths too. Adding no clause returned every
    // published photograph. An empty query still filters nothing.
    $check('archive: a search of only "#" finds nothing (it returned every photograph)', $archive('#') === [], json_encode($archive('#')));
    $check('archive: a search of "# ##" finds nothing', $archive('# ##') === [], json_encode($archive('# ##')));
    $check('archive: an empty search still lists every published photograph', count($archive('')) === 8, json_encode($archive('')));
    $none = [];
    $check('the shared clause list is "1 = 0" for no words, [] for no query, one per word otherwise',
        snapsmack_search_photo_clauses('i', '#', $none) === ['1 = 0'] && $none === []
        && snapsmack_search_photo_clauses('i', '   ', $none) === []
        && count(snapsmack_search_photo_clauses('i', 'steel patina', $none)) === 2);

    // The word rule itself.
    $check('at most eight words are used', count(snapsmack_search_terms('a b c d e f g h i j')) === 8);
    $check('a leading # is dropped and an empty word skipped', snapsmack_search_terms('  #steel  # patina ') === ['steel', 'patina']);

    // archive.php uses the same rule (an entry point, so read, not run).
    $archivePage = (string)file_get_contents($root . '/archive.php');
    $check('archive.php builds its search from the shared rule',
        str_contains($archivePage, "require_once __DIR__ . '/core/search-terms.php';")
        && str_contains($archivePage, "snapsmack_search_photo_clauses('i', \$search_query, \$params)"));
} catch (Throwable $e) {
    $check('the test ran to completion', false, $e->getMessage());
} finally {
    if (is_resource($db)) { proc_terminate($db); proc_close($db); }
    $rmtree($work);
}

echo "\nss1031-one-search-rule-mariadb-regression: {$checks} checks, " . count($fails) . " failed\n";
exit($fails ? 1 : 0);
// ===== SNAPSMACK EOF =====
