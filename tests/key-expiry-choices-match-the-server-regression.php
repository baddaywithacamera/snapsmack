<?php
declare(strict_types=1);
/**
 * SS-2024. The expiry list showed the same five choices, and notes about
 * import and backup keys, whatever kind of key was being made.
 *
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 */
$page = (string)file_get_contents(dirname(__DIR__) . '/smack-api-keys.php');
$fails = 0;
$check = static function (string $what, bool $ok) use (&$fails): void {
    if (!$ok) $fails++;
    echo ($ok ? 'PASS ' : 'FAIL ') . $what . "\n";
};

preg_match('/\$backup_key = in_array\(\$key_type, \[([^\]]+)\]/', $page, $server);
preg_match_all("/'([a-z]+)'/", $server[1] ?? '', $standing);
preg_match("/\\\$key_type = in_array\\(\\\$_POST\\['key_type'\\] \\?\\? '', \\[([^\\]]+)\\]/", $page, $known);
preg_match_all("/'([a-z_]+)'/", $known[1] ?? '', $types);
$form = substr($page, (int)strpos($page, 'id="key-type"'), (int)strpos($page, 'id="key-expiry"') - (int)strpos($page, 'id="key-type"'));
preg_match_all('/<option value="([a-z_]+)"( data-standing)? data-expiry-note="([^"]+)"/', $form, $options, PREG_SET_ORDER);
$offered = array_column($options, 3, 1);
$marked = array_column(array_filter($options, static fn($o) => $o[2] !== ''), 1);

$check('the page offers every kind of key the server knows, and no other',
    count($types[1]) > 8 && array_diff($types[1], array_keys($offered)) === [] && array_diff(array_keys($offered), $types[1]) === []);
sort($marked); $server_standing = $standing[1]; sort($server_standing);
$check('3 months is offered for exactly the kinds the server gives it to', $marked !== [] && $marked === $server_standing);
foreach ($offered as $type => $note) {
    $check("{$type}: its line names its own longest",
        str_contains($note, in_array($type, $marked, true) ? 'The longest is 3 months.' : 'The longest is 4 weeks.'));
}
$list = substr($page, (int)strpos($page, 'id="key-expiry"'), 900);
preg_match_all('/<option value="(\w+)"( selected)?>([^<]+)</', $list, $lengths, PREG_SET_ORDER);
$check('the list names lengths and nothing else', array_column($lengths, 3) === ['1 day', '1 week', '2 weeks', '4 weeks', '3 months']);
// Sean, 16 December: 3 months for the four standing kinds, 4 weeks for the rest.
// The page starts on 3 months; the server turns that into 4 weeks for the rest.
$check('the list starts on 3 months', array_column(array_filter($lengths, static fn($l) => $l[2] !== ''), 1) === ['3m']);
$check('the server gives the same defaults', str_contains($page, "\$expiry_sel = \$backup_key ? '3m' : '4w'"));
$script = (string)file_get_contents(dirname(__DIR__) . '/assets/js/smack-key-expiry.js');
$check('the page picks the same defaults when the key type changes', str_contains($script, "expiry.value = standing ? '3m' : '4w'"));

if ($fails) { echo "FAILED ({$fails})\n"; exit(1); }
echo "SS-2024: the expiry choices match what the server gives\n";
// ===== SNAPSMACK EOF =====
