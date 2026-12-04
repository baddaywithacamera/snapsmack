<?php
declare(strict_types=1);

/**
 * SS-1781 — the site owner's own TURDPRESS jokes.
 *
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 *
 * EXECUTED, not read: the real tp-admin/index.php runs as its own PHP process
 * in a scratch site whose core/db.php hands it an in-memory database holding
 * the settings, exactly the way a request would load it. Its output is parsed.
 * The 500-character render clamp is executed through the real
 * snapsmack_declared_skin_options() against a scratch manifest.
 */

$root   = dirname(__DIR__);
$checks = 0;
$fails  = [];
$check  = static function (string $what, bool $ok) use (&$checks, &$fails): void {
    $checks++;
    echo ($ok ? '  PASS  ' : '  FAIL  ') . $what . "\n";
    if (!$ok) { $fails[] = $what; }
};

if (!extension_loaded('pdo_sqlite')) {
    echo "SKIP: pdo_sqlite is not available\n";
    exit(0);
}

$tmp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ss1781-' . bin2hex(random_bytes(6));
@mkdir($tmp . '/tp-admin', 0700, true);
@mkdir($tmp . '/core', 0700, true);
copy($root . '/tp-admin/index.php', $tmp . '/tp-admin/index.php');

/** Write a scratch core/db.php whose database holds these settings, then run the page. */
$render = static function (?array $settings) use ($tmp): string {
    $db = $tmp . '/core/db.php';
    if ($settings === null) {
        @unlink($db);
    } else {
        $rows = var_export($settings, true);
        file_put_contents($db, "<?php\n\$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);\n"
            . "\$pdo->exec('CREATE TABLE snap_settings (setting_key TEXT PRIMARY KEY, setting_val TEXT)');\n"
            . "\$__s = \$pdo->prepare('INSERT INTO snap_settings VALUES (?, ?)');\n"
            . "foreach ($rows as \$__k => \$__v) { \$__s->execute([\$__k, \$__v]); }\n");
    }
    return (string)shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($tmp . '/tp-admin/index.php'));
};
/** The list the page hands to turdpress.js, decoded the way the browser would. */
$jokesIn = static function (string $html): ?array {
    if (!preg_match('~<p class="tp-error"[^>]*\bdata-jokes="([^"]*)"~', $html, $m)) return null;
    $list = json_decode(html_entity_decode($m[1], ENT_QUOTES, 'UTF-8'), true);
    return is_array($list) ? $list : null;
};

$long = str_repeat('LONG JOKE ', 70); // 700 characters, one line
$owner = "ERROR: first owner joke.\n\n   \nERROR: <b>bold?</b> & \"quotes\"\r\nERROR: third.\n" . $long . "\n";

echo "\n-- the owner's list reaches the page --\n";
$html = $render(['active_skin' => 'stanley', 'stanley__tp_jokes' => $owner]);
$list = $jokesIn($html);
$check('the page renders', str_contains($html, 'TURDPRESS') && str_contains($html, 'id="tp-error"'));
$check('the owner\'s lines are handed to the script', is_array($list));
$check('blank and whitespace-only lines are ignored, order kept',
    $list === ['ERROR: first owner joke.', 'ERROR: <b>bold?</b> & "quotes"', 'ERROR: third.', trim($long)]);
$check('a line longer than 500 characters arrives whole', is_array($list) && strlen((string)end($list)) === strlen(trim($long)));
$check('no HTML from the box reaches the markup as markup', !str_contains($html, '<b>bold?</b>'));

echo "\n-- otherwise the built-in jokes stand --\n";
$check('no owner setting: no list, so the built-ins show',
    $jokesIn($render(['active_skin' => 'stanley'])) === null);
$check('an empty box: no list', $jokesIn($render(['active_skin' => 'stanley', 'stanley__tp_jokes' => "\n  \n"])) === null);
$check("another skin's list is not used", $jokesIn($render(['active_skin' => 'tilez', 'stanley__tp_jokes' => $owner])) === null);
$check('no core/db.php at all (not installed): the page still renders, built-ins only',
    ($h = $render(null)) !== '' && str_contains($h, 'id="tp-error"') && $jokesIn($h) === null);

echo "\n-- the script prefers the owner's list --\n";
$js = (string)file_get_contents($root . '/tp-admin/turdpress.js');
$check('it reads data-jokes off the box', str_contains($js, "box.getAttribute('data-jokes')"));
$check('it replaces the built-ins only when the owner list has a non-blank line',
    (bool)preg_match('/if\s*\(own\.length\)\s*jokes\s*=\s*own;/', $js));
$check('jokes are still shown as text, never HTML',
    str_contains($js, 'box.textContent = jokes[') && !str_contains($js, 'innerHTML'));

echo "\n-- the 500-character render clamp spares a textarea --\n";
@mkdir($tmp . '/skins/fixture', 0700, true);
foreach (['skin-presentation.php', 'public-skin-presentation.php', 'font-stack.php', 'trusted-html.php', 'menu-presentation.php'] as $f) {
    if (is_file($root . '/core/' . $f)) copy($root . '/core/' . $f, $tmp . '/core/' . $f);
}
file_put_contents($tmp . '/skins/fixture/manifest.json', json_encode(['schema_version' => 2, 'options' => [
    'tp_jokes' => ['type' => 'textarea', 'default' => ''],
    'short'    => ['type' => 'text', 'default' => ''],
]]));
$probe = $tmp . '/probe.php';
file_put_contents($probe, "<?php\nrequire " . var_export($tmp . '/core/skin-presentation.php', true) . ";\n"
    . "\$o = snapsmack_declared_skin_options(['tp_jokes' => str_repeat('a', 900), 'short' => str_repeat('b', 900)], 'fixture');\n"
    . "echo strlen(\$o['tp_jokes'] ?? ''), ' ', strlen(\$o['short'] ?? '');\n");
$out = trim((string)shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($probe) . ' 2>&1'));
$check("a textarea keeps all 900 characters; a text control is still cut to 500 (got: {$out})", $out === '900 500');

echo "\n-- the manifest loader keeps a textarea option --\n";
// It silently drops any option type not on its list, which is how the box
// first failed to appear in a real Skin Admin. Executed through the real loader.
$probe2 = $tmp . '/probe2.php';
file_put_contents($probe2, "<?php\nrequire " . var_export($root . '/core/skin-manifest.php', true) . ";\n"
    . "\$o = snapsmack_normalize_manifest_options(['tp_jokes' => ['type' => 'textarea', 'rows' => 8, 'label' => 'x'], 'bogus' => ['type' => 'nonsense']], 'fixture');\n"
    . "echo json_encode([isset(\$o['tp_jokes']), \$o['tp_jokes']['type'] ?? null, \$o['tp_jokes']['rows'] ?? null, isset(\$o['bogus'])]);\n");
// The loader logs the dropped type to stderr; only stdout is the answer.
$out2 = trim((string)shell_exec(escapeshellarg(PHP_BINARY) . ' -d log_errors=0 ' . escapeshellarg($probe2)));
$check("a textarea option survives the loader with its rows; an unknown type is still dropped (got: {$out2})",
    $out2 === '[true,"textarea",8,false]');

echo "\n-- the admin draws the box --\n";
$admin = (string)file_get_contents($root . '/smack-skin.php');
$check('Skin Admin renders a textarea for a textarea option, named like every other option',
    (bool)preg_match('~elseif \(\$o\[\'type\'\] === \'textarea\'\).*?<textarea name="skin_opt\[<\?php echo htmlspecialchars\(\$k\); \?>\]"~s', $admin));
$check('and escapes what is already saved', str_contains($admin, 'htmlspecialchars((string)$val); ?></textarea>'));

// tidy
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tmp, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
foreach ($it as $f) { $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname()); }
@rmdir($tmp);

echo "\n";
if ($fails) {
    echo 'FAILED (' . count($fails) . " of {$checks}):\n";
    foreach ($fails as $f) { echo "  - $f\n"; }
    exit(1);
}
echo "SS-1781: the owner's TURDPRESS jokes hold ({$checks} checks)\n";

// ===== SNAPSMACK EOF =====
