<?php
/**
 * Joining a hub writes core/enrollment-key.php after the baseline was taken. The next
 * daily check called it an intruder and locked the admin. SMACKBACK must trust that one
 * file, only when a real join explains it, and still report every other case.
 *
 * Runs the real check over a small disposable site.
 *
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 */
$root = dirname(__DIR__);
$site = sys_get_temp_dir() . '/joinkey-' . bin2hex(random_bytes(5));
mkdir($site . '/core', 0777, true);
define('SNAPSMACK_ROOT', $site);
define('SNAPSMACK_DIAGLOG_OFF', true);
require_once $root . '/core/smackback.php';
require_once $root . '/core/enrollment-grant.php';

/** The fleet runs MySQL. These are the only two statements here that SQLite spells differently. */
final class JoinKeyPdo extends PDO {
    private static function sql(string $q): string {
        if (stripos($q, 'ON DUPLICATE KEY UPDATE') !== false) {
            $q = preg_replace(['/^\s*INSERT INTO/i', '/ON DUPLICATE KEY UPDATE.*$/is'], ['INSERT OR REPLACE INTO', ''], $q);
        }
        return $q;
    }
    public function prepare(string $q, array $o = []): PDOStatement|false { return parent::prepare(self::sql($q), $o); }
    public function exec(string $q): int|false { return preg_match('/^\s*(ALTER|SHOW)/i', $q) ? 0 : parent::exec(self::sql($q)); }
}

$failures = 0;
function jk(bool $ok, string $what): void {
    global $failures;
    echo ($ok ? 'PASS ' : 'FAIL ') . $what . "\n";
    if (!$ok) $failures++;
}

$file = $site . '/core/enrollment-key.php';
$good = snap_enrollment_key_body(str_repeat('a1', 32));
$shipped = "<?php\n// ===== SNAPSMACK EOF =====\n";

/** One check of a site: what is in the key file, how long after the join it was written, and who started the join. */
$check = static function (?string $body, int $late = 0, int $admin = 7, string $event = 'issued') use ($site, $file, $shipped): array {
    global $pdo;
    $pdo = new JoinKeyPdo('sqlite::memory:');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->exec('CREATE TABLE snap_file_manifest (id INTEGER PRIMARY KEY, file_path TEXT UNIQUE, expected_hash TEXT, file_size INT,
        expected_mtime INT, eof_signature TEXT, skin_id TEXT, baseline_set TEXT, last_verified TEXT, last_status TEXT, baseline_origin TEXT)');
    $pdo->exec('CREATE TABLE snap_settings (setting_key TEXT PRIMARY KEY, setting_val TEXT)');
    $pdo->exec('CREATE TABLE snap_enrollment_audit (id INTEGER PRIMARY KEY, event TEXT, admin_id INT, stepup_at TEXT)');
    file_put_contents($site . '/index.php', $shipped);
    $pdo->prepare("INSERT INTO snap_file_manifest (file_path, expected_hash, file_size, last_status) VALUES ('index.php', ?, ?, 'ok')")
        ->execute([hash('sha256', $shipped), strlen($shipped)]);
    $join = time() - 36000;
    if ($admin >= 0) {
        $pdo->prepare('INSERT INTO snap_enrollment_audit (event, admin_id, stepup_at) VALUES (?, ?, ?)')
            ->execute([$event, $admin, date('Y-m-d H:i:s', $join)]);
    }
    @unlink($file);
    if ($body !== null) { file_put_contents($file, $body); chmod($file, 0600); touch($file, $join + $late); clearstatcache(); }
    return smackback_verify_all('test');
};
$alarm = static fn(array $r): bool => $r['status'] === 'breach' && $r['unexpected'] === ['core/enrollment-key.php'];

$r = $check(null);
jk($r['status'] === 'clean' && $r['checked'] === 1, 'control: the small site is clean without a key file');

$r = $check($good, 1);
jk($r['status'] === 'clean' && $r['unexpected'] === [], 'a key written by a join an administrator started is trusted');
$row = $pdo->query("SELECT COUNT(*) FROM snap_file_manifest WHERE file_path = 'core/enrollment-key.php'")->fetchColumn();
jk((int)$row === 1, 'and it joins the baseline, so it is watched from now on');
file_put_contents($file, snap_enrollment_key_body(str_repeat('b2', 32)));
$r = smackback_verify_all('test');
jk($r['status'] === 'breach' && in_array('core/enrollment-key.php', array_merge($r['tampered'], $r['truncated'], $r['corrupted']), true),
    'a different key put in its place afterwards is reported');

jk($alarm($check($good, 1, -1)), 'a key with no join on record is reported');
jk($alarm($check($good, 3600)), 'a key written an hour after the join is reported');
jk($alarm($check($good, 1, 0)), 'a join with no administrator does not count');
jk($alarm($check($good, 1, 7, 'rejected')), 'a join that was refused does not count');
jk($alarm($check($good . "echo 1;\n", 1)), 'the right key with code added after it is reported');
jk($alarm($check("<?php\necho 1;\n" . substr($good, 6), 1)), 'the right key with code added before it is reported');
jk($alarm($check("<?php\nreturn '" . str_repeat('a1', 32) . "';\n", 1)), 'a key file this site did not write is reported');

// Another file dropped beside the real key: the key is trusted, the other file is not.
file_put_contents($site . '/core/enrollment-key-2.php', $good);
$r = $check($good, 1);
jk($r['status'] === 'breach' && $r['unexpected'] === ['core/enrollment-key-2.php'], 'a second file beside the real key is reported, and only that one');
unlink($site . '/core/enrollment-key-2.php');

// A link at the right path to a perfect copy somewhere else.
$elsewhere = $site . '-elsewhere.php';
$check($good, 1);
$pdo->exec("DELETE FROM snap_file_manifest WHERE file_path = 'core/enrollment-key.php'");
rename($file, $elsewhere);
if (@symlink($elsewhere, $file)) {
    clearstatcache();
    jk(smackback_adopt_enrollment_key('core/enrollment-key.php') === false, 'a link to a perfect copy is not trusted');
    unlink($file);
} else {
    echo "NOT CHECKED here: this computer does not allow links.\n";
}
rename($elsewhere, $file);
clearstatcache();
if (DIRECTORY_SEPARATOR === '/') {
    chmod($file, 0620);
    clearstatcache();
    jk(smackback_adopt_enrollment_key('core/enrollment-key.php') === false, 'a key another account can write to is not trusted');
    chmod($file, 0644);
    clearstatcache();
    jk(smackback_adopt_enrollment_key('core/enrollment-key.php') === true, 'a key another account can only read is trusted');
    $pdo->exec("DELETE FROM snap_file_manifest WHERE file_path = 'core/enrollment-key.php'");
    chmod($file, 0600);
    clearstatcache();
} else {
    echo "NOT CHECKED on a real file here: Windows has no such permissions.\n";
}
foreach ([0100600 => 'private', 0100644 => 'readable', 0100640 => 'readable', 0100620 => 'writable',
          0100602 => 'writable', 0100666 => 'writable', 0100664 => 'writable'] as $perms => $want) {
    jk(smackback_join_key_access($perms, true) === $want, sprintf('permissions %o count as %s', $perms & 0777, $want));
}
$source = (string)file_get_contents($root . '/core/smackback.php');
jk(str_contains($source, "if (\$allowed === 'writable') return false;"), 'a writable key is refused before its contents are read');
jk(smackback_adopt_enrollment_key('core/enrollment-key.php') === true, 'control: the same file, in place and private, is trusted');

// A site that has started hundreds of joins is judged by the newest ones.
$check($good, 1);
$pdo->exec("DELETE FROM snap_file_manifest WHERE file_path = 'core/enrollment-key.php'");
$pdo->exec('DELETE FROM snap_enrollment_audit');
$add = $pdo->prepare("INSERT INTO snap_enrollment_audit (event, admin_id, stepup_at) VALUES ('issued', 7, ?)");
for ($i = 0; $i < 600; $i++) $add->execute([date('Y-m-d H:i:s', time() - 9000000 + $i * 1000)]);
$add->execute([date('Y-m-d H:i:s', filemtime($file))]);
jk(smackback_adopt_enrollment_key('core/enrollment-key.php') === true, 'the newest of 601 joins is still found');

$check(null);
$pdo->exec('DELETE FROM snap_file_manifest');
file_put_contents($file, $good);
touch($file, time() - 36000);
jk(smackback_adopt_enrollment_key('core/enrollment-key.php') === false
    && (int)$pdo->query('SELECT COUNT(*) FROM snap_file_manifest')->fetchColumn() === 0,
    'a site with no baseline yet is left alone');
jk(smackback_adopt_enrollment_key('core/other.php') === false, 'no other path is ever trusted this way');

$page = (string)file_get_contents($root . '/smack-multisite.php');
$told = strpos($page, "smackback_adopt_enrollment_key('core/enrollment-key.php');");
$noted = strpos($page, "snap_enrollment_audit(\$pdo, 'issued'");
jk($told !== false && $noted !== false && $noted < $told, 'the join page tells SMACKBACK as soon as the join is on record');

foreach ([$file, $site . '/index.php'] as $f) @unlink($f);
@rmdir($site . '/core');
@rmdir($site);
echo $failures === 0 ? "PASS SMACKBACK knows its own hub key.\n" : "{$failures} check(s) failed.\n";
exit($failures === 0 ? 0 : 1);

// ===== SNAPSMACK EOF =====
