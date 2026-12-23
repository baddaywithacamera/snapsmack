<?php
declare(strict_types=1);

// SNAPSMACK_EOF_HEADER
// Last non-empty line must be: // ===== SNAPSMACK EOF =====

/**
 * SS-2094. A login address needs 6 characters, for one site and for the
 * fleet (it was 8 for one site and 12 non-hyphen characters for the fleet),
 * counted the same way: the whole address, hyphens included. The generated
 * suggestion is two short everyday words and two digits, e.g. otter-lamp-42,
 * and every one it makes must pass the checks a typed address gets.
 *
 * The rules are CALLED here (core/login-address.php against SQLite). The two
 * admin forms are read from source with comments stripped; their HTML
 * pattern is then run as a regular expression the way a browser anchors it.
 * NOT CHECKED here: the forms rendered in a browser, MySQL.
 */

$root = dirname(__DIR__);
require_once $root . '/core/login-address.php';
require_once $root . '/core/skin-pages.php';

$fail = 0;
$check = static function (string $what, bool $ok) use (&$fail): void {
    echo ($ok ? 'PASS ' : 'FAIL ') . $what . "\n";
    if (!$ok) $fail++;
};
$src = static function (string $file) use ($root): string {
    return (string)preg_replace('~/\*.*?\*/|^\s*//[^\n]*|<!--.*?-->~ms', '', (string)file_get_contents($root . '/' . $file));
};

$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->exec('CREATE TABLE snap_settings (setting_key TEXT PRIMARY KEY, setting_val TEXT)');
foreach ([['snap_pages', 'slug'], ['snap_posts', 'slug'], ['snap_images', 'img_slug'], ['snap_collections', 'slug']] as [$table, $col]) {
    $pdo->exec("CREATE TABLE {$table} (id INTEGER PRIMARY KEY, {$col} TEXT)");
}

// --- 6 characters, one rule for both -------------------------------------------------
$check('one minimum, 6, for a site and for the fleet',
    SNAPSMACK_LOGIN_MIN_LENGTH === 6 && SNAPSMACK_FLEET_LOGIN_MIN_LENGTH === SNAPSMACK_LOGIN_MIN_LENGTH);
foreach (['abcdef', 'a1b2c3', 'ab-cde', 'otter-lamp-42'] as $ok) {
    $check("one site accepts '{$ok}'", snapsmack_login_slug_problem($ok, $root, $pdo) === '');
    $check("the fleet accepts '{$ok}'", snapsmack_login_fleet_problem($ok, $root, $pdo, []) === '');
}
foreach (['abcde', 'ab-cd', 'a-b-c', 'a1b2c'] as $short) {
    $site  = snapsmack_login_slug_problem($short, $root, $pdo);
    $fleet = snapsmack_login_fleet_problem($short, $root, $pdo, []);
    $check("one site refuses 5-character '{$short}', saying 6", str_contains($site, 'Use 6 to 64 characters'));
    $check("the fleet refuses 5-character '{$short}', saying 6", str_contains($fleet, 'Use 6 to 64 characters'));
}
$check('no rule message still says 8 or 12',
    !preg_match('/\b(?:8|12)\b[^\n]{0,40}(?:characters|non-hyphen)/', $src('core/login-address.php')));

// --- the other rules are still there ---------------------------------------------------
$check('reserved names are still refused (archive, logout, search, albums)',
    snapsmack_login_slug_problem('archive', $root) !== '' && snapsmack_login_slug_problem('logout', $root) !== ''
    && snapsmack_login_slug_problem('search', $root) !== '' && snapsmack_login_slug_problem('albums', $root) !== '');
$check('the photograph archive address "images" is reserved now that 6 characters fit',
    snapsmack_login_slug_problem('images', $root) !== '' && snapsmack_login_fleet_problem('images', $root, $pdo, []) !== '');
$check('smack- and snap- prefixes are still refused at 6 characters',
    snapsmack_login_slug_problem('snap-x', $root) !== '' && snapsmack_login_slug_problem('smack-x1', $root) !== '');
$check('fixture premise: feed-rss.php exists at the root', is_file($root . '/feed-rss.php'));
$check('a file name is still refused', snapsmack_login_slug_problem('feed-rss', $root) !== '');
$check('common words are still refused for the fleet, whole and without hyphens',
    snapsmack_login_fleet_problem('password', $root, $pdo, []) !== ''
    && snapsmack_login_fleet_problem('front-door', $root, $pdo, []) !== ''
    && snapsmack_login_fleet_problem('pass-word', $root, $pdo, []) !== '');
$pdo->exec("INSERT INTO snap_pages (slug) VALUES ('gallery')");
$check('a page slug of 7 characters still collides', snapsmack_login_slug_problem('gallery', $root, $pdo) !== '');
$recent = ['fleet_login_hashes' => json_encode([hash('sha256', 'abcdef')])];
$check('a recently used fleet address is still refused at 6 characters',
    snapsmack_login_fleet_problem('abcdef', $root, $pdo, $recent) !== '');

// --- the forms say 6 -------------------------------------------------------------------
$screen = $src('smack-login-address.php');
$check('the login address form asks for minlength 6', str_contains($screen, 'minlength="6" maxlength="64"')
    && !str_contains($screen, 'minlength="8"'));
$check('the login address form says 6 to 64 characters', str_contains($screen, '6 to 64 characters: lowercase letters, numbers and hyphens.')
    && !str_contains($screen, '8 to 64'));
$pattern = preg_match('/id="login-slug".*?\spattern="([^"]+)"/s', $screen, $m) === 1 ? $m[1] : '';
// A browser anchors the pattern attribute as ^(?:pattern)$.
$browser = static fn(string $v): bool => $pattern !== '' && preg_match('/^(?:' . str_replace('/', '\/', $pattern) . ')$/', $v) === 1;
$check('the form pattern lets 6 characters in and keeps 5 out, as the server does',
    $browser('abcdef') && $browser('ab-cde') && !$browser('abcde') && !$browser('ab-cd') && !$browser('ab--cd'));
$fleetForm = $src('smack-fleet-settings.php');
$check('the fleet form takes its minimum and wording from the one constant',
    str_contains($fleetForm, 'minlength="<?php echo SNAPSMACK_FLEET_LOGIN_MIN_LENGTH; ?>" maxlength="64"')
    && str_contains($fleetForm, 'private address of <?php echo SNAPSMACK_FLEET_LOGIN_MIN_LENGTH; ?> to 64 characters')
    && !str_contains($fleetForm, 'letters or digits.</p>'));
$check('the help page says 6 to 64 characters for both', str_contains($src('smack-help.php'),
    'It is 6 to 64 characters: lowercase letters, numbers and single hyphens. A hub&rsquo;s fleet login address follows the same rule.'));

// --- the word list -----------------------------------------------------------------------
$words = snapsmack_login_suggestion_words();
$check('at least 200 words (' . count($words) . ')', count($words) >= 200);
$check('no word appears twice', count(array_unique($words)) === count($words));
$check('every word is 3 to 6 lowercase letters',
    count(array_filter($words, static fn($w) => preg_match('/^[a-z]{3,6}$/', $w) !== 1)) === 0);
$probe = snapsmack_skin_page_probe_prefixes($root);
$check('fixture premise: the probe-ban prefixes were read from core/htaccess-template', count($probe) > 10);
$clash = array_filter($words, static function ($w) use ($probe): bool {
    if (in_array($w, snapsmack_login_reserved(), true) || in_array($w, snapsmack_login_common_words(), true)) return true;
    if (in_array($w, ['smack', 'snap'], true)) return true;
    foreach ($probe as $p) if ($p !== '' && str_starts_with($w, $p)) return true;
    return false;
});
$check('no word is reserved, a common word, smack/snap, or a probe-ban prefix', $clash === []);

// --- 2000 suggestions through both checks -----------------------------------------------
$seen = [];
$bad = [];
for ($i = 0; $i < 2000; $i++) {
    $s = snapsmack_login_fleet_suggestion();
    $seen[$s] = true;
    $parts = explode('-', $s);
    $shapeOk = preg_match('/^[a-z]{3,6}-[a-z]{3,6}-[0-9]{2}$/', $s) === 1
        && in_array($parts[0], $words, true) && in_array($parts[1], $words, true) && $parts[0] !== $parts[1];
    $site  = snapsmack_login_slug_problem($s, $root, $pdo);
    $fleet = snapsmack_login_fleet_problem($s, $root, $pdo, []);
    $probed = false;
    foreach ($probe as $p) if ($p !== '' && str_starts_with($s, $p)) $probed = true;
    if (!$shapeOk || $site !== '' || $fleet !== '' || $probed) $bad[] = "{$s} [{$site}|{$fleet}]";
}
$check('2000 suggestions: every one is word-word-NN and passes the one-site and fleet checks ('
    . count($bad) . ' failed' . ($bad ? ': ' . implode(', ', array_slice($bad, 0, 5)) : '') . ')', $bad === []);
$check('the suggestions vary (' . count($seen) . ' different of 2000)', count($seen) >= 1900);
$check('the one-site and fleet suggestions are the same generator',
    preg_match('/^[a-z]{3,6}-[a-z]{3,6}-[0-9]{2}$/', snapsmack_login_suggestion()) === 1);
$core = $src('core/login-address.php');
$check('picked with random_int, and the 24-random-character loop is gone',
    preg_match('~function snapsmack_login_suggestion\(\): string\s*\{[^}]*random_int\(~s', $core) === 1
    && !str_contains($core, "'abcdefghijklmnopqrstuvwxyz0123456789'"));

// --- KEYS PLEASE makes the same format from the same words -------------------------------
$py = (string)file_get_contents($root . '/tools/keysplease/keysplease_core/fleet_login.py');
$pyWords = preg_match('/SUGGESTION_WORDS = \((.*?)\n\)/s', $py, $pm) === 1
    ? (preg_match_all('/"([a-z]+)"/', $pm[1], $wm) ? $wm[1] : []) : [];
$check('KEYS PLEASE has the same word list, in the same order (' . count($pyWords) . ' words)', $pyWords === $words);
$check('KEYS PLEASE builds word-word-NN, not 24 random characters',
    str_contains($py, 'return f"{first}-{second}-{secrets.randbelow(100):02d}"') && !str_contains($py, '_ALPHABET'));

echo $fail === 0 ? "\nss2094-login-address-six-and-words-regression: all passed\n" : "\nss2094-login-address-six-and-words-regression: {$fail} failed\n";
exit($fail === 0 ? 0 : 1);
// ===== SNAPSMACK EOF =====
