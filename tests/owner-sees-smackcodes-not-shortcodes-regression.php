<?php
declare(strict_types=1);
// SNAPSMACK_EOF_HEADER
// Last non-empty line must be the PHP SNAPSMACK EOF marker.

/**
 * SS-1824: the owner's name for the bracket codes is SMACKCODES (Sean, PM 13754:
 * "smackcodes was the name. shortcodes crept in.").
 *
 * Every owner-visible place that said shortcode now says smackcode, in the same
 * case. Internal names stay: file names (smack-shortcodes.php,
 * shortcode-toolbar.js, shortcodes.css), CSS classes, function names, the help
 * topic key, the parser and the stored [img:..] / [mosaic:..] syntax.
 *
 * The labels are checked where an owner reads them: element text, button text,
 * titles, placeholders, dialog text and help prose. A label going back to
 * "shortcode" fails here; an internal name being renamed (and breaking a link
 * or a selector) also fails here.
 */

$root = dirname(__DIR__);
$fails = [];
$checks = 0;
$read = static fn(string $f): string => (string)file_get_contents($root . '/' . $f);
$check = static function (string $what, bool $ok) use (&$fails, &$checks): void {
    $checks++;
    echo ($ok ? '  ok    ' : '  FAIL  ') . $what . "\n";
    if (!$ok) $fails[] = $what;
};

echo "SS-1824: owners see SMACKCODES\n\n";

// Owner-visible labels, each where it is read.
$labels = [
    'smack-post-long.php' => ['— INSERT SMACKCODE —', '>INSERT SMACKCODE</button>', 'title="Insert Image Smackcode"',
                              'title="Insert data smackcode"', 'Text stays in the smackcode editor.',
                              'Embed image smackcodes and MOSAIC panels inline.'],
    'smack-pages.php'     => ['— INSERT SMACKCODE —', '>INSERT SMACKCODE</button>', 'title="Insert Image Smackcode"',
                              'title="Insert data smackcode"', '<label>Content (Smackcodes and plain text only)</label>'],
    'smack-edit.php'      => ['title="Insert Image Smackcode"', 'Text stays in the smackcode editor.'],
    'smack-post-solo.php' => ['title="Insert Image Smackcode"', 'Text stays in the smackcode editor.'],
    'smack-edit-carousel.php' => ['Text stays in the smackcode editor.'],
    'smack-mosaics.php'   => ['<label>SMACKCODE</label>', 'FIND A MOSAIC — ID, SMACKCODE OR TITLE', 'Try an ID, a smackcode such as'],
    'smack-media.php'     => ['] smackcodes will break'],
    'smack-shortcodes.php' => ['$page_title = "Smackcodes";', 'Smackcodes are not available on GRAMOFSMACK installs.'],
    'smack-appearance-solo.php' => ['MANUAL (USE [pullquote] SMACKCODE)'],
    'smack-scripts.php'   => ['</code> smackcode.'],
    'core/pocket-album-share-control.php' => [' smackcode. Your own albums show'],
    'core/manifest-inventory.php' => ['via [mosaic:ID] smackcode)'],
    'smack-help.php'      => ["'title'    => 'Smackcodes',", "'title'    => 'Smackcode Toolbar',", '<h3>Smackcode Reference</h3>',
                              '(— INSERT SMACKCODE —)', '<h4>Data Smackcodes</h4>'],
    'assets/js/smack-mosaics-list.js' => ["'] smackcodes will stop rendering."],
    'assets/js/smack-shortcodes-copy.js' => ["prompt('Copy this smackcode:', text);"],
    'skins/show-n-tell/help.json' => ['[snapsmack_contact] smackcode'],
    'skins/show-n-tell/manifest.json' => ['Optional contact form smackcode.'],
];
foreach ($labels as $file => $needles) {
    $src = $read($file);
    $missing = array_values(array_filter($needles, static fn($n) => !str_contains($src, $n)));
    $check("{$file}: " . count($needles) . ' label(s) read smackcode', $missing === []);
}

// No owner-visible "shortcode" left in those places: labels, titles,
// placeholders, dialogs and help prose (matched as visible text, not names).
$visible = '/(?:>[^<]*\bshortcodes?\b[^<]*<|title="[^"]*\bshortcodes?\b|placeholder="[^"]*\bshortcodes?\b|(?:confirm|prompt|alert)\(\'[^\']*\bshortcodes?\b)/i';
$leftover = [];
foreach (array_keys($labels) as $file) {
    foreach (explode("\n", $read($file)) as $i => $line) {
        $t = trim($line);
        if ($t === '' || str_starts_with($t, '//') || str_starts_with($t, '*') || str_starts_with($t, '/*')) continue;
        if (preg_match($visible, $line)) $leftover[] = $file . ':' . ($i + 1);
    }
}
$check('no owner-visible "shortcode" remains in those files' . ($leftover ? ' (' . implode(', ', $leftover) . ')' : ''), $leftover === []);

// Internal names unchanged, so links, selectors and stored content keep working.
// Supply the signed-in admin state without starting the CMS boot sequence.
function smack_is_admin(): bool { return true; }

$_SESSION['user_ui_mode'] = 'pimpmobile';
$renderSidebar = static function (bool $greycodes_enabled) use ($root): string {
    $settings = [];
    ob_start();
    require $root . '/core/sidebar.php';
    return (string)ob_get_clean();
};
$check('both sidebar labels link to the existing Smackcodes page in their respective modes',
    is_file($root . '/smack-shortcodes.php')
    && str_contains($renderSidebar(false), 'href="smack-shortcodes.php">Smackcodes</a>')
    && str_contains($renderSidebar(true), 'href="smack-shortcodes.php">Greycodes</a>'));
$check('the toolbar script, its select class and the shared stylesheet keep their names',
    str_contains($read('smack-post-long.php'), 'assets/js/shortcode-toolbar.js')
    && str_contains($read('smack-post-long.php'), 'class="sc-shortcode-select"')
    && is_file($root . '/assets/css/shortcodes.css'));
$check("the help topic key stays 'shortcodes', so existing help links still open it",
    str_contains($read('smack-help.php'), "\$help_topics['shortcodes'] = ["));
$check('the moved scripts are loaded by their pages, and no inline copy is left behind',
    str_contains($read('smack-mosaics.php'), 'assets/js/smack-mosaics-list.js')
    && !str_contains($read('smack-mosaics.php'), 'function deleteMosaic(')
    && str_contains($read('smack-shortcodes.php'), 'assets/js/smack-shortcodes-copy.js')
    && !str_contains($read('smack-shortcodes.php'), "querySelectorAll('.shortcode-copy')"));

echo "\n";
if ($fails) {
    fwrite(STDERR, 'SS-1824 FAILED -- ' . count($fails) . " check(s):\n  - " . implode("\n  - ", $fails) . "\n");
    exit(1);
}
echo "SS-1824: PASS ({$checks} checks).\n";
// ===== SNAPSMACK EOF =====
