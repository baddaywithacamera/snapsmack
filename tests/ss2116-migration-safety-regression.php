<?php
declare(strict_types=1);

// SNAPSMACK_EOF_HEADER
// Last non-empty line must be: // ===== SNAPSMACK EOF =====

/**
 * SS-2116. Two guards around the retired migrations, read from source.
 *
 * 1. The retired list in core/updater.php names exactly the 38 migrations that
 *    were known when they were retired, and every one of them is known (so none
 *    is ever treated as a ghost file and purged). MARK ALL MIGRATIONS APPLIED in
 *    smack-update.php skips retired names. The behaviour itself, on real
 *    MariaDB, is in tests/ss2116-retired-migrations-mariadb-regression.php.
 *
 * 2. A TRIPWIRE for new migrations, not a proof. A migration that is not
 *    retired may not contain a statement that destroys or overwrites data if it
 *    runs late or twice: DELETE or UPDATE without a WHERE (or with WHERE 1=1 /
 *    WHERE TRUE), TRUNCATE, DROP TABLE / DATABASE / COLUMN, REPLACE INTO, or an
 *    INSERT that is neither INSERT IGNORE nor ON DUPLICATE KEY UPDATE. It reads
 *    text, so a determined statement can get past it; it catches the forms that
 *    did the damage in room 20382. Today no migration is outside the retired
 *    list, so the self-test below proves the tripwire fires on each form.
 *    What it does NOT see (Muse 20454): a WHERE that is always true but is not
 *    1=1 / TRUE / 1 (WHERE id > 0), an ALTER ... MODIFY that shortens or
 *    retypes a column, a procedure or trigger body, and a ';' inside a quoted
 *    string, which splits a statement in the wrong place. A passing run means
 *    none of the listed forms was found, not that a migration is safe.
 */

$root = dirname(__DIR__);
$fails = [];
$check = static function (string $what, bool $ok, string $saw = '') use (&$fails): void {
    echo ($ok ? 'PASS ' : 'FAIL ') . $what . ($ok || $saw === '' ? '' : "\n     saw: {$saw}") . "\n";
    if (!$ok) $fails[] = $what;
};

$updater = (string)file_get_contents($root . '/core/updater.php');
$list = static function (string $const) use ($updater): array {
    if (!preg_match('/const ' . $const . ' = \[(.*?)\n\];/s', $updater, $m)) return [];
    preg_match_all("/^\\s*'(migrate[^']*\\.sql)',/m", $m[1], $names);
    return $names[1];
};
$known = $list('UPDATER_KNOWN_MIGRATIONS');
$retired = $list('UPDATER_RETIRED_MIGRATIONS');
$check('the retired list names 38 migrations', count($retired) === 38, (string)count($retired));
$check('every retired migration is also known, so it is never a ghost file', array_diff($retired, $known) === [],
    implode(', ', array_diff($retired, $known)));
$check('the retired list holds no name twice', count(array_unique($retired)) === count($retired));

$update = (string)file_get_contents($root . '/smack-update.php');
$check('MARK ALL MIGRATIONS APPLIED skips retired names',
    (bool)preg_match('/foreach \(UPDATER_KNOWN_MIGRATIONS as \$name\) \{\s*if \(updater_migration_is_retired\(\$name\)\) continue;/', $update));

/** Statements in one migration that the tripwire refuses, with a reason each. */
$unsafe = static function (string $sql): array {
    $sql = (string)preg_replace('/^\s*--.*$/m', '', $sql);
    $sql = (string)preg_replace('~/\*.*?\*/~s', '', $sql);
    $found = [];
    foreach (array_filter(array_map('trim', explode(';', $sql))) as $statement) {
        $s = (string)preg_replace('/\s+/', ' ', strtoupper($statement));
        $whereless = static fn(string $s): bool => !preg_match('/\bWHERE\b/', $s)
            || (bool)preg_match('/\bWHERE (1 ?= ?1|TRUE|1)\b\s*$/', $s);
        if (preg_match('/^DELETE\b/', $s) && $whereless($s)) $found[] = 'DELETE without a real WHERE';
        if (preg_match('/^UPDATE\b/', $s) && $whereless($s)) $found[] = 'UPDATE without a real WHERE';
        if (preg_match('/^TRUNCATE\b/', $s)) $found[] = 'TRUNCATE';
        if (preg_match('/\bDROP (TABLE|DATABASE|SCHEMA|COLUMN)\b/', $s)) $found[] = 'DROP';
        if (preg_match('/^REPLACE\b/', $s)) $found[] = 'REPLACE INTO';
        if (preg_match('/^INSERT\b/', $s) && !preg_match('/^INSERT IGNORE\b/', $s) && !str_contains($s, 'ON DUPLICATE KEY UPDATE')) {
            $found[] = 'INSERT that is not INSERT IGNORE or ON DUPLICATE KEY UPDATE';
        }
    }
    return $found;
};

$samples = [
    'DELETE FROM snap_community_tokens'                                  => true,
    'UPDATE snap_images SET modified_at = img_date'                      => true,
    'UPDATE snap_images SET modified_at = img_date WHERE 1=1'            => true,
    'TRUNCATE TABLE snap_likes'                                          => true,
    'DROP TABLE IF EXISTS snap_old'                                      => true,
    'ALTER TABLE snap_posts DROP COLUMN legacy'                          => true,
    "REPLACE INTO snap_settings VALUES ('a','b')"                        => true,
    "INSERT INTO snap_settings VALUES ('a','b')"                         => true,
    "INSERT IGNORE INTO snap_settings VALUES ('a','b')"                  => false,
    "INSERT INTO snap_settings VALUES ('a','b') ON DUPLICATE KEY UPDATE setting_key = setting_key" => false,
    "UPDATE snap_settings SET setting_val = '1' WHERE setting_key = 'x'" => false,
    'ALTER TABLE snap_posts ADD COLUMN IF NOT EXISTS x INT NULL'          => false,
    'CREATE TABLE IF NOT EXISTS snap_new (id INT PRIMARY KEY)'           => false,
];
foreach ($samples as $sql => $refuse) {
    $check('tripwire self-test ' . ($refuse ? 'refuses' : 'allows') . ': ' . $sql, ($unsafe($sql) !== []) === $refuse,
        implode(', ', $unsafe($sql)));
}

$live = 0;
foreach (glob($root . '/migrations/migrate*.sql') ?: [] as $file) {
    $name = basename($file);
    if (in_array($name, $retired, true)) continue;
    $live++;
    $found = $unsafe((string)file_get_contents($file));
    $check("{$name} is safe to run late", $found === [], implode(', ', $found));
}
echo "{$live} migration(s) outside the retired list checked by the tripwire.\n";

echo $fails ? 'FAILED: ' . count($fails) . "\n" : "PASS: SS-2116 retired-list and tripwire checks\n";
exit($fails ? 1 : 0);
// ===== SNAPSMACK EOF =====
