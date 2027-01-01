<?php
declare(strict_types=1);
// SNAPSMACK_EOF_HEADER: keep the canonical last line.
//
// Every signed-in admin page calls nalert_maybe_poll(). A site that asks for
// push notices but has no key Smack Central has verified yet -- which is every
// such site on the first page after updating from 0.7.1053 -- used to contact
// Central on EVERY page, and waited up to eight seconds each time while Central
// was down. It may try once per half hour. Nothing here leaves this computer:
// the function under test is the real one, with its network calls replaced.

$source = (string)file_get_contents(dirname(__DIR__) . '/core/network-alert.php');
if (!preg_match('/^function nalert_maybe_poll\(\): void \{.*?^\}/ms', $source, $found)) {
    fwrite(STDERR, "nalert_maybe_poll() not found\n");
    exit(1);
}

/** MariaDB's upsert, in SQLite's words. Every other statement passes unchanged. */
final class UpsertPdo extends PDO {
    public function exec(string $statement): int|false {
        $statement = str_replace('ON DUPLICATE KEY UPDATE setting_val = setting_val',
            'ON CONFLICT(setting_key) DO NOTHING', $statement);
        return parent::exec($statement);
    }
}

const NALERT_SC_URL = 'https://central.invalid';
$calls = 0;
$publicKey = 'key-one';
$afterSettingsRead = null;
function nalert_maybe_retry_unregister(string $url): void {
    $afterSettingsRead = $GLOBALS['afterSettingsRead'];
    $GLOBALS['afterSettingsRead'] = null;
    if ($afterSettingsRead !== null) $afterSettingsRead();
}
function nalert_ensure_reporting_key(PDO $db, string $url, string $wrapped): string { return $wrapped; }
function nalert_poll_sc(string $url): ?string { return null; }
function nalert_reporting_public_key(string $url, string $wrapped): ?string { return $GLOBALS['publicKey']; }
function nalert_register_push(string $url): void { $GLOBALS['calls']++; }
eval($found[0]);

$pdo = new UpsertPdo('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->exec('CREATE TABLE snap_settings (setting_key TEXT PRIMARY KEY, setting_val TEXT)');
$set = static function (string $key, string $value) use ($pdo): void {
    $pdo->prepare('INSERT OR REPLACE INTO snap_settings VALUES (?, ?)')->execute([$key, $value]);
};
$fails = 0;
$check = static function (string $label, bool $ok) use (&$fails): void {
    echo ($ok ? 'PASS ' : 'FAIL ') . $label . "\n";
    if (!$ok) $fails++;
};
$pages = static function (int $count) use (&$calls): int {
    $calls = 0;
    for ($i = 0; $i < $count; $i++) nalert_maybe_poll();
    return $calls;
};

$check('a site that never asked for push notices contacts nobody', $pages(5) === 0);

// Just updated: registered under the old build, no verified key recorded.
$set('network_alert_push_enabled', '1');
$set('network_alert_push_registered', '1');
$check('just updated: twenty admin pages make one attempt', $pages(20) === 1);
$check('the next twenty make none', $pages(20) === 0);

$set('network_alert_push_attempt', (string)(time() - 1801));
$check('half an hour later it tries once more', $pages(20) === 1);

$set('network_alert_push_registered', '0');
$set('network_alert_push_attempt', '0');
$check('never registered: one attempt, not one per page', $pages(20) === 1);

$set('network_alert_push_registered', '1');
$set('network_alert_push_verified_key', 'key-one');
$set('network_alert_push_attempt', '0');
$check('registered and verified: no attempt at all', $pages(20) === 0);

$publicKey = 'key-two';
$check('a changed key is registered again', $pages(20) === 1);

$set('network_alert_push_attempt', (string)(time() - 1801));
$afterSettingsRead = static fn() => nalert_maybe_poll();
$check('two overlapping pages claim only one attempt', $pages(1) === 1);

$pdo->exec("DELETE FROM snap_settings WHERE setting_key = 'network_alert_push_attempt'");
$afterSettingsRead = static fn() => nalert_maybe_poll();
$check('two overlapping first requests also claim only one attempt', $pages(1) === 1);

echo $fails ? "\nFAIL: {$fails}\n" : "\nPASS\n";
exit($fails ? 1 : 0);
// ===== SNAPSMACK EOF =====
