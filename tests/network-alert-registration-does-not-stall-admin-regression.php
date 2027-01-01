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
$body = '';
foreach (['nalert_claim_try', 'nalert_maybe_poll', 'nalert_maybe_retry_unregister'] as $name) {
    if (!preg_match('/^function ' . $name . '\(.*?^\}/ms', $source, $found)) {
        fwrite(STDERR, "{$name}() not found\n");
        exit(1);
    }
    $body .= $found[0] . "\n";
}

/** MariaDB's INSERT IGNORE, in SQLite's words. Every other statement passes unchanged. */
final class SettingsPdo extends PDO {
    public function prepare(string $query, array $options = []): PDOStatement|false {
        return parent::prepare(str_replace('INSERT IGNORE', 'INSERT OR IGNORE', $query), $options);
    }
}

const NALERT_SC_URL = 'https://central.invalid';
$calls = 0;
$publicKey = 'key-one';
$polls = 0;
$unregisters = 0;
$duringContact = null;
// A second page that loads while the first is still waiting for Central.
function overlap(): void {
    $page = $GLOBALS['duringContact'];
    $GLOBALS['duringContact'] = null;
    if ($page !== null) $page();
}
function nalert_unregister_push(string $url): void { $GLOBALS['unregisters']++; overlap(); }
function nalert_ensure_reporting_key(PDO $db, string $url, string $wrapped): string { return $wrapped; }
function nalert_poll_sc(string $url): ?string { $GLOBALS['polls']++; overlap(); return null; }
function nalert_reporting_public_key(string $url, string $wrapped): ?string { return $GLOBALS['publicKey']; }
function nalert_register_push(string $url): void { $GLOBALS['calls']++; overlap(); }
eval($body);

$pdo = new SettingsPdo('sqlite::memory:');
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
$duringContact = static fn() => nalert_maybe_poll();
$check('two overlapping pages claim only one attempt', $pages(1) === 1);

$pdo->exec("DELETE FROM snap_settings WHERE setting_key = 'network_alert_push_attempt'");
$duringContact = static fn() => nalert_maybe_poll();
$check('two overlapping first requests also claim only one attempt', $pages(1) === 1);

// The status check, with a Central that never answers.
$set('network_alert_push_enabled', '0');
$set('network_alert_receive', '1');
$polls = 0;
$pages(20);
$check('a silent Central is asked for its status once, not by every page', $polls === 1);
$set('network_alert_poll_attempt', (string)(time() - 1801));
$duringContact = static fn() => nalert_maybe_poll();
$pages(20);
$check('half an hour later it is asked once more, also by overlapping pages', $polls === 2);
$set('network_alert_poll_attempt', (string)(time() - 1801));
$set('network_alert_last_checked', date('Y-m-d H:i:s', time() - 60));
$pages(20);
$check('a fresh answer is not asked for again', $polls === 2);

// Push notices switched off while Central was down.
$set('network_alert_receive', '0');
$set('network_alert_push_unregister_pending', '1');
$pages(20);
$check('a pending sign-off is tried once, not by every page', $unregisters === 1);
$set('network_alert_push_unregister_attempt', (string)(time() - 1801));
$pages(20);
$check('half an hour later the sign-off is tried again', $unregisters === 2);

echo $fails ? "\nFAIL: {$fails}\n" : "\nPASS\n";
exit($fails ? 1 : 0);
// ===== SNAPSMACK EOF =====
