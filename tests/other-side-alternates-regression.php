<?php
declare(strict_types=1);

// SNAPSMACK_EOF_HEADER
// Last non-empty line must be: // ===== SNAPSMACK EOF =====

/**
 * 1015D THE OTHER SIDE, ticket A: alternate text storage, the visibility
 * rule, delete cleanup, and the endpoint (design 12206, Muse PASS 12216).
 *
 * The rules in core/alternates.php are CALLED against SQLite. crossover.php
 * cannot run without a live core/db.php, so its wiring is read from source.
 * The exclusion -- alternates never reaching a feed, Open Graph, federation,
 * a sitemap, search or an export -- is checked BY CONSTRUCTION: only an
 * allowlisted handful of files may read the table at all, and every other
 * file that mentions it may only forget rows on delete.
 * NOT CHECKED here: a real HTTP request to crossover.php, MySQL.
 */

$root = dirname(__DIR__);
require_once $root . '/core/alternates.php';

$fail = 0;
$check = static function (string $what, bool $ok) use (&$fail): void {
    echo ($ok ? 'PASS ' : 'FAIL ') . $what . "\n";
    if (!$ok) $fail++;
};

// --- the reference format ------------------------------------------------------------
$check('post title', snapsmack_alternate_ref_parse('p12.t') === ['post', '12', 'title']);
$check('post body', snapsmack_alternate_ref_parse('p12.b') === ['post', '12', 'content']);
$check('site tagline', snapsmack_alternate_ref_parse('s0.g') === ['site', '0', 'tagline']);
$check('menu label keyed by its string id', snapsmack_alternate_ref_parse('mpage_about.l') === ['menu', 'page_about', 'label']);
foreach (['p12', 'p12.x', 'x12.t', 's1.t', 'p0.t', 'p-3.t', 'pabc.t', 'c3.t', 'P12.T', "p12.t'", str_repeat('m', 90) . '.l', ''] as $bad) {
    $check("refused reference: '{$bad}'", snapsmack_alternate_ref_parse($bad) === null);
}
$check('core builds the same references the endpoint reads', snapsmack_alternate_ref('post', '12', 'title') === 'p12.t'
    && snapsmack_alternate_ref('category', '3', 'name') === 'c3.n' && snapsmack_alternate_ref('post', '12', 'name') === '');

// --- storage ---------------------------------------------------------------------------
$pdo = class_exists('Pdo\Sqlite') ? PDO::connect('sqlite::memory:') : new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$now = static fn(): string => gmdate('Y-m-d H:i:s');
method_exists($pdo, 'createFunction') ? $pdo->createFunction('NOW', $now, 0) : $pdo->sqliteCreateFunction('NOW', $now, 0);
$pdo->exec('CREATE TABLE snap_alternates (id INTEGER PRIMARY KEY, entity_type TEXT, entity_key TEXT, field TEXT, alt_text TEXT,
    source TEXT, updated_at TEXT, UNIQUE (entity_type, entity_key, field))');
$regexp = static fn(string $pattern, ?string $value): int => (int)preg_match('~' . $pattern . '~i', $value ?? '');
method_exists($pdo, 'createFunction') ? $pdo->createFunction('regexp', $regexp, 2) : $pdo->sqliteCreateFunction('regexp', $regexp, 2);
$pdo->exec('CREATE TABLE snap_posts (id INTEGER PRIMARY KEY, status TEXT, created_at TEXT, content TEXT)');
$pdo->exec('CREATE TABLE snap_assets (id INTEGER PRIMARY KEY)');
$pdo->exec('CREATE TABLE snap_images (id INTEGER PRIMARY KEY, img_status TEXT, img_date TEXT)');
$pdo->exec('CREATE TABLE snap_pages (id INTEGER PRIMARY KEY, is_active INTEGER, content TEXT)');
foreach (['snap_categories', 'snap_albums', 'snap_collections'] as $t) $pdo->exec("CREATE TABLE {$t} (id INTEGER PRIMARY KEY)");
$pdo->exec("INSERT INTO snap_posts VALUES (1,'published','2020-01-01 00:00:00','[img:5|full]'),
    (2,'draft','2020-01-01 00:00:00','[img:6]'),(3,'published','2999-01-01 00:00:00','[img:8]')");
$pdo->exec('INSERT INTO snap_assets VALUES (5),(6),(7),(8),(9),(10)');
$pdo->exec("INSERT INTO snap_images VALUES (5,'published','2020-01-01 00:00:00'),(6,'draft','2020-01-01 00:00:00')");
$pdo->exec("INSERT INTO snap_pages VALUES (7,1,'[img:07]'),(8,0,'[img:9]')");
$pdo->exec('INSERT INTO snap_categories VALUES (3)');
$settings = ['nav_menu_json' => json_encode([['id' => 'home', 'label' => 'HOME'], ['id' => 'more', 'children' => [['id' => 'page_about', 'label' => 'ABOUT']]]])];

$check('an owner alternate is stored', snapsmack_alternate_set($pdo, 'post', '1', 'title', 'The Other Title'));
$check('AI never overwrites an owner\'s text', !snapsmack_alternate_set($pdo, 'post', '1', 'title', 'AI text', 'ai')
    && $pdo->query("SELECT alt_text FROM snap_alternates WHERE entity_key='1' AND field='title'")->fetchColumn() === 'The Other Title');
$check('AI may fill an empty field, and the owner may replace AI text',
    snapsmack_alternate_set($pdo, 'post', '1', 'content', 'AI body', 'ai') && snapsmack_alternate_set($pdo, 'post', '1', 'content', '<p>Owner <b>body</b></p>'));
$check('an unknown field is refused', !snapsmack_alternate_set($pdo, 'post', '1', 'colour', 'x'));
foreach ([['post', '2', 'title', 'draft'], ['post', '3', 'title', 'scheduled'], ['image', '5', 'caption', 'pub'], ['image', '6', 'caption', 'draft'],
          ['page', '7', 'title', 'active'], ['page', '8', 'title', 'inactive'], ['category', '3', 'name', 'cat'], ['category', '99', 'name', 'gone'],
          ['menu', 'page_about', 'label', 'menu'], ['menu', 'removed_item', 'label', 'gone'], ['site', '0', 'tagline', 'site']] as [$t, $k, $f, $v]) {
    snapsmack_alternate_set($pdo, $t, $k, $f, "Alt {$v} <i>x</i>");
}

foreach ([5, 6, 7, 8, 9, 10] as $id) {
    snapsmack_alternate_set($pdo, 'asset', (string)$id, 'caption', 'Library ' . $id);
}
snapsmack_alternate_set($pdo, 'page', '7', 'content', '[img:10]');
$captions = snapsmack_alternates_resolve($pdo, ['x5.c', 'x6.c', 'x7.c', 'x8.c', 'x9.c', 'x10.c', 'i5.c'], $settings, static fn($text) => $text);
$check('Library captions are separate from Gallery and require a public post or page reference',
    array_keys($captions) === ['x5.c', 'x7.c', 'x10.c', 'i5.c']
    && $captions['x5.c']['text'] === 'Library 5' && $captions['i5.c']['text'] === 'Alt pub x');
$pdo->exec("INSERT INTO snap_pages VALUES (11,1,'{{image:09|full}} {{image:g8}}')");
$check('a public Greycode exposes the matching Library alternate without confusing the Gallery',
    array_keys(snapsmack_alternates_resolve($pdo, ['x8.c', 'x9.c'], $settings, static fn($text) => $text)) === ['x9.c']);

// --- what the endpoint hands out --------------------------------------------------------
$rendered = [];
$render = static function (string $body) use (&$rendered): string { $rendered[] = $body; return '[rendered]' . $body; };
$all = ['p1.t', 'p1.b', 'p2.t', 'p3.t', 'i5.c', 'i6.c', 'g7.t', 'g8.t', 'c3.n', 'c99.n', 'mpage_about.l', 'mremoved_item.l', 's0.g', 's0.t', 'junk', 'p1.x'];
$got = snapsmack_alternates_resolve($pdo, $all, $settings, $render);
$check('a published post\'s alternates come back', ($got['p1.t']['text'] ?? '') === 'The Other Title');
$check('a body comes back rendered by the content pipeline, as HTML', ($got['p1.b']['html'] ?? '') === '[rendered]<p>Owner <b>body</b></p>'
    && $rendered === ['<p>Owner <b>body</b></p>']);
$withExcerpt = snapsmack_alternates_resolve($pdo, ['p1.b', 'p1.t', 'p2.b'], $settings, $render,
    renderExcerpt: static fn(string $body): string => strip_tags($body));
$check('a public post can provide a plain excerpt alongside its rendered full body',
    ($withExcerpt['p1.b']['excerpt'] ?? '') === 'Owner body'
    && !isset($withExcerpt['p1.t']['excerpt'], $withExcerpt['p2.b']));

$check('names, labels and captions come back as plain text (tags stripped)', ($got['c3.n']['text'] ?? '') === 'Alt cat x');
$check('a DRAFT post\'s alternate never leaves the server', !isset($got['p2.t']));
$check('a SCHEDULED post\'s alternate never leaves the server', !isset($got['p3.t']));
$check('a draft photograph\'s caption never leaves', isset($got['i5.c']) && !isset($got['i6.c']));
$check('an inactive page\'s alternate never leaves', isset($got['g7.t']) && !isset($got['g8.t']));
$check('a deleted category\'s leftover row never leaves', !isset($got['c99.n']));
$check('a menu label only for an item still in the menu (nested too)', isset($got['mpage_about.l']) && !isset($got['mremoved_item.l']));
$check('site fields are always public', ($got['s0.g']['text'] ?? '') === 'Alt site x');
$check('no alternate entered: absent, so the original shows', !isset($got['s0.t']));
$check('malformed references are ignored, not errors', !isset($got['junk']) && !isset($got['p1.x']));
$check('the request size is capped', count(snapsmack_alternates_resolve($pdo, array_fill(0, 500, 'p1.t'), $settings, $render)) === 1
    && count(snapsmack_alternates_resolve($pdo, ['p1.t', 'c3.n'], $settings, $render, 1)) === 1);
$check('empty text removes the alternate, so the original shows again',
    snapsmack_alternate_set($pdo, 'site', '0', 'tagline', '  ') && !isset(snapsmack_alternates_resolve($pdo, ['s0.g'], $settings, $render)['s0.g']));

// --- deleting an entity forgets its alternates (Muse 12216 note 1) --------------------
snapsmack_alternates_forget($pdo, 'post', 1);
$check('forget removes every field of that entity only',
    (int)$pdo->query("SELECT COUNT(*) FROM snap_alternates WHERE entity_type='post' AND entity_key='1'")->fetchColumn() === 0
    && (int)$pdo->query("SELECT COUNT(*) FROM snap_alternates WHERE entity_type='post' AND entity_key='2'")->fetchColumn() === 1);
$bare = class_exists('Pdo\Sqlite') ? PDO::connect('sqlite::memory:') : new PDO('sqlite::memory:');
$bare->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
snapsmack_alternates_forget($bare, 'post', 1);
$check('forget never throws on an install without the table, so a delete cannot fail', true);

$src = static fn(string $f): string => (string)preg_replace('~/\*.*?\*/|^\s*//[^\n]*~ms', '', (string)file_get_contents($root . '/' . $f));
$deletes = [
    'smack-manage.php' => ["'image', \$id", "'post', \$pid"], 'smack-post-long.php' => ["'post', \$del_id"],
    'smack-pages.php' => ["'page', (int)\$_GET['delete']"], 'smack-cats.php' => ["'category', \$id"], 'smack-albums.php' => ["'album', \$id"],
    'smack-collections.php' => ["'collection', \$id"], 'smack-gallery.php' => ["'image', \$new_id", "'image', \$img_id"],
    'pixelfed-api.php' => ["'image', \$id", "'post', \$postId"], 'core/fediverse.php' => ["'post', \$pid"],
    'core/gyss-api.php' => ["'image', \$id"], 'core/pixelix-lifecycle.php' => ["'image', (int)\$row['id']"],
];
foreach ($deletes as $file => $calls) {
    $code = $src($file);
    foreach ($calls as $c) {
        $check("{$file} forgets alternates where it deletes ({$c})", str_contains($code, "snapsmack_alternates_forget(\$pdo, {$c})"));
    }
}

// --- THE EXCLUSION, BY CONSTRUCTION ------------------------------------------------------
// The public endpoint, the schema and the authenticated owner editors.
// Other surfaces must not read or write alternate text.
$readers = ['core/alternates.php', 'crossover.php', 'database/schema/snapsmack_canonical.sql',
            'smack-other-side.php', 'smack-post-long.php', 'smack-media.php', 'smack-pages.php'];
$offenders = [];
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
foreach ($it as $file) {
    $rel = str_replace('\\', '/', substr((string)$file, strlen($root) + 1));
    if (!preg_match('~\.(php|sql|js)$~', $rel) || preg_match('~^(tests|tools|projects|smack-central|node_modules|vendor|opaudits|_spec)/~', $rel)) continue;
    if (in_array($rel, $readers, true)) continue;
    $code = (string)file_get_contents((string)$file);
    if (!str_contains($code, 'alternate')) continue;
    $stripped = preg_replace('~snapsmack_alternates_forget\(~', '', $code);
    // Readers and writers of alternate TEXT. Reference helpers (snapsmack_alternate_ref,
    // snapsmack_crossover_*) build data-ref keys and read nothing, so they are allowed.
    if (preg_match('~snap_alternates|snapsmack_alternates_resolve\(|snapsmack_alternate_set\(|snapsmack_alternates_all\(|snapsmack_alternates_save_form\(|snapsmack_post_alternates_save\(~', (string)$stripped) === 1) $offenders[] = $rel;
}
$check('only the crossover files read alternate text; everything else may only forget it (offenders: ' . implode(', ', $offenders) . ')',
    $offenders === []);
foreach (['rss.php', 'feed-rss.php', 'core/meta.php', 'core/fediverse.php', 'core/photoblogs-feed.php', 'core/tyswy-api.php',
          'core/public-repository.php', 'sitemap.php', 'index.php'] as $surface) {
    if (!is_file($root . '/' . $surface)) continue;
    // A delete site's one line -- load the helper, forget the rows -- is allowed.
    $code = preg_replace("~require_once [^;]*alternates\.php'; snapsmack_alternates_forget\([^;]*;~", '', $src($surface));
    $check("{$surface} never reads alternate text", !str_contains((string)$code, 'snapsmack_alternates_resolve(')
        && !str_contains((string)$code, 'snapsmack_alternate_set(') && !str_contains((string)$code, 'snap_alternates'));
}

// --- the endpoint ---------------------------------------------------------------------------
$xo = $src('crossover.php');
$check('crossover.php answers only on a crossover skin, and only GET/HEAD',
    str_contains($xo, 'if (!snapsmack_crossover_enabled(') && str_contains($xo, "['GET', 'HEAD']"));
$check('otherwise it is an ordinary missing page through index.php',
    preg_match("~\\\$_GET = \['name' => 'crossover'\];\s*\\\$_POST = \[\];\s*require __DIR__ \. '/index\.php';\s*exit;~", $xo) === 1);
$check('it is kept out of search and sniffing (Muse 12216 note 5)',
    str_contains($xo, "header('X-Robots-Tag: noindex, nofollow');") && str_contains($xo, "header('X-Content-Type-Options: nosniff');"));
$check('it starts no session, reads no cookie, takes no POST',
    preg_match('~session_start|\$_COOKIE|\$_POST\[~', $xo) === 0);
$check('it hands out only what snapsmack_alternates_resolve allows', str_contains($xo, 'snapsmack_alternates_resolve($pdo, $_xo_refs, $_xo_settings,'));
$check('bodies go through the same content pipeline as the normal body',
    str_contains($xo, 'snap_wrap_bare_paragraphs($_xo_parser->parseContent($body))'));

// --- the manifest key -------------------------------------------------------------------
require_once $root . '/core/skin-manifest.php';
$m = snapsmack_normalize_skin_manifest(['schema_version' => 2, 'name' => 'X', 'version' => '1.0.0', 'crossover' => true], 'x');
$check('the manifest keeps "crossover": true (Muse 12216 note 2: allowlisted, not dropped)', snapsmack_crossover_enabled($m));
$check('anything but a real true is not crossover', !snapsmack_crossover_enabled(['crossover' => '1']) && !snapsmack_crossover_enabled([]));
$check('the table is in the canonical schema', str_contains((string)file_get_contents($root . '/database/schema/snapsmack_canonical.sql'),
    "CREATE TABLE IF NOT EXISTS `snap_alternates`"));

echo "\n";
if ($fail) { echo "FAILED ({$fail})\n"; exit(1); }
echo "ALL PASS\n";

// ===== SNAPSMACK EOF =====
