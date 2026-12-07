<?php
declare(strict_types=1);

// SNAPSMACK_EOF_HEADER
// Last non-empty line must be: // ===== SNAPSMACK EOF =====

/**
 * 1015D THE OTHER SIDE, ticket D: where the owner writes alternates.
 * The save rules in core/alternates.php are CALLED against SQLite; the two
 * admin pages (smack-other-side.php, the long-form post editor) need a live
 * session and database, so their wiring is read from source.
 *
 * Pinned: only CHANGED fields are written (re-saving AI text leaves it AI);
 * an edit becomes the owner's; blank removes; a post save from a skin with no
 * box never touches alternates; the post body is stored in the post's own
 * format; the screen and the sidebar link exist only on a crossover skin;
 * no pagination. NOT CHECKED: a browser, a logged-in save, MySQL.
 */

$root = dirname(__DIR__);
require_once $root . '/core/alternates.php';

$fail = 0;
$check = static function (string $what, bool $ok) use (&$fail): void {
    echo ($ok ? 'PASS ' : 'FAIL ') . $what . "\n";
    if (!$ok) $fail++;
};

$pdo = class_exists('Pdo\Sqlite') ? PDO::connect('sqlite::memory:') : new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->exec('CREATE TABLE snap_alternates (id INTEGER PRIMARY KEY, entity_type TEXT, entity_key TEXT, field TEXT, alt_text TEXT,
    source TEXT, updated_at TEXT, UNIQUE (entity_type, entity_key, field))');
snapsmack_alternate_set($pdo, 'category', '3', 'name', 'AI name', 'ai');
snapsmack_alternate_set($pdo, 'site', '0', 'tagline', 'Owner tagline', 'owner');
$src = static fn(): array => array_map(static fn($r) => $r['source'], snapsmack_alternates_all($pdo));

$check('the admin reads every stored alternate with its source', snapsmack_alternates_all($pdo) === [
    'c3.n' => ['text' => 'AI name', 'source' => 'ai'], 's0.g' => ['text' => 'Owner tagline', 'source' => 'owner']]);
$n = snapsmack_alternates_save_form($pdo, ['c3.n' => 'AI name', 's0.g' => 'Owner tagline']);
$check('re-saving the form unchanged writes nothing: AI text stays AI', $n === 0 && $src()['c3.n'] === 'ai');
$n = snapsmack_alternates_save_form($pdo, ['c3.n' => "Edited\r\nname"]);
$check('an edited field becomes the owner\'s (AI never overwrites it again)', $n === 1 && $src()['c3.n'] === 'owner'
    && snapsmack_alternates_all($pdo)['c3.n']['text'] === "Edited\nname");
$check('line endings are normalised, so a browser\'s CRLF is not a change', snapsmack_alternates_save_form($pdo, ['c3.n' => "Edited\r\nname"]) === 0);
$n = snapsmack_alternates_save_form($pdo, ['s0.g' => '   ', 'p9.t' => 'New title', 'junk' => 'x', 'p1.x' => 'y', 5 => 'z', 'a2.n' => ['not text']]);
$check('blank removes, new is added, malformed and non-text entries are ignored', $n === 2
    && !isset(snapsmack_alternates_all($pdo)['s0.g']) && (snapsmack_alternates_all($pdo)['p9.t']['text'] ?? '') === 'New title');

$autop = static fn(string $t): string => '<p>' . str_replace("\n\n", '</p><p>', trim($t)) . '</p>';
$check('a post save from a skin with no box (fields absent) never touches alternates',
    snapsmack_post_alternates_save($pdo, 9, ['title' => 'x', 'content' => 'y'], $autop) === 0
    && (snapsmack_alternates_all($pdo)['p9.t']['text'] ?? '') === 'New title');
$n = snapsmack_post_alternates_save($pdo, 9, ['alt_post_title' => 'Other', 'alt_post_body' => "One\n\nTwo"], $autop);
$check('the post box saves the title, and the body in the post\'s own HTML format', $n === 2
    && snapsmack_alternates_all($pdo)['p9.t']['text'] === 'Other' && snapsmack_alternates_all($pdo)['p9.b']['text'] === '<p>One</p><p>Two</p>');
$check('a blank body removes it rather than storing empty paragraphs',
    snapsmack_post_alternates_save($pdo, 9, ['alt_post_body' => '  '], $autop) === 1 && !isset(snapsmack_alternates_all($pdo)['p9.b']));
$check('a new post (no id yet) saves nothing', snapsmack_post_alternates_save($pdo, 0, ['alt_post_title' => 'x'], $autop) === 0);

$m = snapsmack_crossover_active_manifest(['active_skin' => 'stanley'], $root);
$check('the admin gate reads the ACTIVE skin\'s manifest', snapsmack_crossover_enabled($m)
    && !snapsmack_crossover_enabled(snapsmack_crossover_active_manifest(['active_skin' => 'alfred'], $root))
    && snapsmack_crossover_active_manifest(['active_skin' => '../etc'], $root) === []);

$old_default = "Rewrite this post's title and text as the polished Other Side version: proper capitalization, punctuation, apostrophes and grammar, same meaning and tone otherwise. Keep every link, photo and smackcode exactly as is.";
$clean_default = "Rewrite this post's title and text as the clean Other Side version. Remove all profanity and crude language, replacing it with clean wording that keeps the same meaning, humour and tone. Fix capitalization, punctuation, apostrophes and grammar. Keep every link, photo, smackcode, name and URL exactly as is.";
$check('new, cleared, and saved former-default prompts use the new clean rewrite prompt',
    snapsmack_crossover_rewrite_prompt([]) === $clean_default
    && snapsmack_crossover_rewrite_prompt(['crossover_rewrite_prompt' => '  ']) === $clean_default
    && snapsmack_crossover_rewrite_prompt(['crossover_rewrite_prompt' => $old_default]) === $clean_default);
$owner_prompt = $old_default . ' Keep the regional slang.';
$check('an edited prompt preserves the custom wording',
    snapsmack_crossover_rewrite_prompt(['crossover_rewrite_prompt' => $owner_prompt]) === $owner_prompt);

// --- the pages, from source -------------------------------------------------------
$strip = static fn(string $f): string => (string)preg_replace('~/\*.*?\*/~s', '', (string)file_get_contents($root . '/' . $f));
$screen = $strip('smack-other-side.php');
$check('the screen is admin-only and carries the CSRF token', str_contains($screen, 'smack_require_admin();') && str_contains($screen, 'csrf_field();'));
$check('it saves only on a crossover skin, through the changed-only save',
    preg_match('~if \(\$xo_enabled && \$_SERVER\[\'REQUEST_METHOD\'\] === \'POST\'\) \{.*?snapsmack_alternates_save_form\(\$pdo, \$xo_input\);~s', $screen) === 1);
$check('off-crossover it shows no fields at all', (int)strpos($screen, '<?php if (!$xo_enabled): ?>') < (int)strpos($screen, '<form method="POST"')
    && preg_match('~<\?php if \(!\$xo_enabled\): \?>(?:(?!<form).)*?<\?php else: \?>~s', $screen) === 1);
$check('no pagination and no static style attributes', !str_contains($screen, '?p=') && !preg_match('~\sstyle="~', $screen));
$editor = $strip('smack-post-long.php');
$check('the post editor shows the Other Side tab only to an owner on a crossover skin',
    preg_match('~\$xo_editor_enabled = smack_is_admin\(\)\s*&& snapsmack_crossover_enabled\(snapsmack_crossover_active_manifest\(~', $editor) === 1
    && preg_match('~<\?php if \(\$xo_editor_enabled\): \?>\s*<div[^>]+id="other-side-editor-tabs"~', $editor) === 1
    && str_contains($editor, 'id="other-side-post-tab" aria-selected="false" aria-controls="other-side-post-panel"'));
$check('both save paths (update and new post) store the box through the post\'s own converter',
    substr_count($editor, "snapsmack_post_alternates_save(\$pdo, (int)\$post_id, \$_POST, 'smack_autop_long');") === 1
    && substr_count($editor, "snapsmack_post_alternates_save(\$pdo, (int)\$new_id, \$_POST, 'smack_autop_long');") === 1);
$check('and show it back through the matching reverse converter', str_contains($editor, 'smack_reverse_autop_long((string)($xo_post_alt[$xo_post_key . \'.b\']'));
$sidebar = $strip('core/sidebar.php');
$check('the Boring Ass Stuff section lists the config only to an owner on a crossover skin',
    preg_match('~data-section="boring"(?:(?!data-section=).)*?<\?php if \(\$_sidebar_crossover && smack_is_admin\(\)\): \?>\s*<li[^\n]*\n\s*<a href="smack-other-side\.php">Other Side Config</a>~s', $sidebar) === 1
    && substr_count($sidebar, '<a href="smack-other-side.php">') === 1
    && str_contains($sidebar, "\$_sidebar_crossover = (\$_sidebar_manifest['crossover'] ?? false) === true;"));

echo "\n";
if ($fail) { echo "FAILED ({$fail})\n"; exit(1); }
echo "ALL PASS\n";

// ===== SNAPSMACK EOF =====
