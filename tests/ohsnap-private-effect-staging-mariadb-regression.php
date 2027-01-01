<?php
declare(strict_types=1);

// SNAPSMACK_EOF_HEADER
// Last non-empty line must be the PHP SNAPSMACK EOF marker.

/** Exercise private-effect storage and its migration on disposable MariaDB. */
if (!in_array('mysql', PDO::getAvailableDrivers(), true)) {
    if (getenv('SNAPSMACK_PDO_MYSQL_REEXEC') === '1') {
        fwrite(STDERR, "FAIL: pdo_mysql is unavailable.\n");
        exit(1);
    }
    putenv('SNAPSMACK_PDO_MYSQL_REEXEC=1');
    passthru(escapeshellarg(PHP_BINARY) . ' -d extension=pdo_mysql ' . escapeshellarg(__FILE__), $status);
    exit($status);
}

$root = dirname(__DIR__);
$bin = rtrim((string)getenv('SNAPSMACK_MARIADB_BIN'), '/\\');
$windows = PHP_OS_FAMILY === 'Windows';
$ext = $windows ? '.exe' : '';
$init = $bin . '/mariadb-install-db' . $ext;
$daemon = $bin . '/mariadbd' . $ext;
if ($bin === '' || !is_file($init) || !is_file($daemon)) {
    fwrite(STDERR, "FAIL: set SNAPSMACK_MARIADB_BIN to the MariaDB fixture bin directory.\n");
    exit(1);
}

require_once $root . '/core/ohsnap-private-effect.php';

$work = sys_get_temp_dir() . '/ohsnap-private-effect-' . bin2hex(random_bytes(8));
if (!mkdir($work, 0700)) {
    throw new RuntimeException('Could not create the private-effect test directory.');
}
$log = $work . '/fixture.log';
$data = $work . '/data';
$null = $windows ? 'NUL' : '/dev/null';
$db = null;
$pdo = null;
try {
    $socket = stream_socket_server('tcp://127.0.0.1:0');
    if ($socket === false) {
        throw new RuntimeException('Could not reserve a port for MariaDB.');
    }
    $address = (string)stream_socket_get_name($socket, false);
    $port = (int)substr($address, strrpos($address, ':') + 1);
    fclose($socket);

    $password = $windows ? bin2hex(random_bytes(16)) : '';
    $initArgs = $windows
        ? [$init, '--datadir=' . $data, '--password=' . $password, '--silent']
        : [$init, '--datadir=' . $data, '--auth-root-authentication-method=normal', '--skip-test-db'];
    $descriptors = [0 => ['file', $null, 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']];
    $setup = proc_open($initArgs, $descriptors, $pipes);
    if (!is_resource($setup) || proc_close($setup) !== 0) {
        throw new RuntimeException('Could not initialise the disposable database.');
    }
    $db = proc_open([$daemon, '--no-defaults', '--datadir=' . $data,
        '--bind-address=127.0.0.1', '--port=' . $port, '--console'], $descriptors, $pipes);
    if (!is_resource($db)) {
        throw new RuntimeException('Could not start the disposable database.');
    }
    for ($attempt = 0; $attempt < 80 && $pdo === null; $attempt++) {
        try {
            $pdo = new PDO("mysql:host=127.0.0.1;port={$port};charset=utf8mb4", 'root', $password,
                [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        } catch (PDOException) {
            usleep(150000);
        }
    }
    if ($pdo === null) {
        throw new RuntimeException('Disposable MariaDB did not answer.');
    }
    $pdo->exec('CREATE DATABASE oh_private CHARACTER SET utf8mb4');
    $pdo->exec('USE oh_private');
    $pdo->exec('CREATE TABLE snap_users (id INT UNSIGNED PRIMARY KEY, user_role VARCHAR(20) NOT NULL)');
    $pdo->exec('CREATE TABLE snap_ohsnap_keys (key_hash VARCHAR(64) PRIMARY KEY, user_id INT UNSIGNED NULL,
        is_active TINYINT NOT NULL, key_type VARCHAR(20) NOT NULL, expires_at DATETIME NULL)');
    $pdo->exec(file_get_contents($root . '/migrations/migrate-ohsnap-private-effects.sql'));
    $pdo->exec("INSERT INTO snap_users VALUES (1,'admin'), (2,'editor'), (3,'admin')");
    $insert = $pdo->prepare('INSERT INTO snap_ohsnap_keys VALUES (?, ?, ?, ?, ?)');
    $future = '2099-01-01 00:00:00';
    foreach ([
        ['authorised', 1, 1, 'ohsnap', $future],
        ['second', 3, 1, 'ohsnap', $future],
        ['expired', 1, 1, 'ohsnap', '2000-01-01 00:00:00'],
        ['revoked', 1, 0, 'ohsnap', $future],
        ['wrong-scope', 1, 1, 'sybu', $future],
        ['unbound', null, 1, 'ohsnap', $future],
        ['legacy', 1, 1, 'ohsnap', null],
        ['editor', 2, 1, 'ohsnap', $future],
    ] as [$key, $owner, $active, $scope, $expires]) {
        $insert->execute([hash('sha256', $key), $owner, $active, $scope, $expires]);
    }

    $source = 'function onDisplay() { return "fixture"; }';
    foreach (['unknown', 'expired', 'revoked', 'wrong-scope', 'unbound', 'legacy', 'editor'] as $key) {
        if (snap_ohsnap_stage_private_effect($pdo, hash('sha256', $key), $source) !== null) {
            throw new RuntimeException("Unexpected acceptance of the {$key} test key.");
        }
    }
    $expected = ['id' => hash('sha256', $source), 'enabled' => false];
    foreach (['authorised', 'authorised', 'second'] as $key) {
        if (snap_ohsnap_stage_private_effect($pdo, hash('sha256', $key), $source) !== $expected) {
            throw new RuntimeException("Wrong staging response for the {$key} test key.");
        }
    }
    $rows = $pdo->query('SELECT owner_id, effect_source FROM snap_ohsnap_private_effects ORDER BY owner_id')->fetchAll(PDO::FETCH_ASSOC);
    if (array_map('intval', array_column($rows, 'owner_id')) !== [1, 3]
        || array_column($rows, 'effect_source') !== [$source, $source]) {
        throw new RuntimeException('The data is not isolated by owner or retrying created a duplicate.');
    }
    echo "PASS: private-effect storage rejects seven invalid bindings, stores separately for two owners, and is idempotent.\n";
} finally {
    if ($pdo !== null) {
        try { $pdo->exec('SHUTDOWN'); } catch (PDOException) {}
        $pdo = null;
    }
    if (is_resource($db)) {
        proc_terminate($db);
        proc_close($db);
    }
    $entries = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($work, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($entries as $entry) {
        if ($entry->isDir()) {
            rmdir($entry->getPathname());
        } else {
            unlink($entry->getPathname());
        }
    }
    rmdir($work);
}

// ===== SNAPSMACK EOF =====
