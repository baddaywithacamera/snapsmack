<?php
declare(strict_types=1);

// SNAPSMACK_EOF_HEADER
// Last non-empty line must be: // ===== SNAPSMACK EOF =====

/**
 * 1015D THE OTHER SIDE, ticket B: the page hooks. Each flippable piece of a
 * crossover skin's page carries data-ref="<reference>" -- a key, never the
 * alternate text -- which the crossover engine (ticket C) sends to
 * crossover.php. Core computes every reference; STANLEY's strict layout only
 * prints them. A skin that does not declare crossover gets nothing added.
 *
 * Sean's list (room 12152): post title and content, category names, album
 * names, page content, menu labels, blog title, tagline, about paragraph.
 * (Collection names and image captions have storage and an endpoint already;
 * STANLEY prints neither, so there is nothing to hook on it yet.)
 *
 * This renders the real STANLEY layout through the real view contract.
 * index.php's wiring is read from source. NOT CHECKED: a browser, the engine.
 */

define('SNAPSMACK_SKIN_RENDER', true);
$root = dirname(__DIR__);
if (!defined('BASE_URL')) define('BASE_URL', '/');
require_once $root . '/core/trusted-html.php';
require_once $root . '/core/skin-render-helpers.php';
require_once $root . '/core/skin-view-contract.php';
require_once $root . '/core/skin-presentation.php';
require_once $root . '/core/skin-manifest.php';
require_once $root . '/core/alternates.php';

$fail = 0;
$check = static function (string $what, bool $ok) use (&$fail): void {
    echo ($ok ? 'PASS ' : 'FAIL ') . $what . "\n";
    if (!$ok) $fail++;
};

$stanley = snapsmack_load_manifest($root . '/skins/stanley/manifest.json');
$plain = $stanley;
unset($plain['crossover']);
$check('fixture premise: STANLEY declares crossover', snapsmack_crossover_enabled($stanley));
$check('fixture premise: ALFRED does not', !snapsmack_crossover_enabled(snapsmack_load_manifest($root . '/skins/alfred/manifest.json')));

// --- core computes the references --------------------------------------------------
$check('site title, tagline and description references', snapsmack_crossover_site_refs($stanley) === ['title' => 's0.t', 'tagline' => 's0.g', 'description' => 's0.d']);
$check('none for a skin that does not cross over', snapsmack_crossover_site_refs($plain) === []);

$nav = [['id' => 'home', 'label' => 'HOME', 'url' => '/'],
        ['id' => 'more', 'label' => 'MORE', 'children' => [['id' => 'page_about', 'label' => 'ABOUT', 'url' => '/about']]],
        ['id' => 'Bad Id!', 'label' => 'X', 'url' => '/x'], ['label' => 'NO ID', 'url' => '/y']];
$feed = ['kind' => 'feed', 'posts' => [['id' => 12, 'title' => 'One'], ['id' => 13, 'title' => 'Two'], ['title' => 'no id']], 'navigation' => $nav];
$a = snapsmack_crossover_annotate_response($stanley, $feed);
$check('each listed post gets its title and body references', ($a['posts'][0]['xref'] ?? []) === ['title' => 'p12.t', 'body' => 'p12.b']
    && ($a['posts'][1]['xref']['title'] ?? '') === 'p13.t' && !isset($a['posts'][2]['xref']));
$check('menu labels get references, nested ones too', ($a['navigation'][0]['ref'] ?? '') === 'mhome.l'
    && ($a['navigation'][1]['children'][0]['ref'] ?? '') === 'mpage_about.l');
$check('an id that is not a valid key gets no reference (never a broken one)', !isset($a['navigation'][2]['ref']) && !isset($a['navigation'][3]['ref']));
$single = snapsmack_crossover_annotate_response($stanley, ['kind' => 'single', 'post' => ['id' => 7, 'title' => 'S']]);
$check('a single post gets its title and body references', ($single['post']['xref'] ?? []) === ['title' => 'p7.t', 'body' => 'p7.b']);
$page = snapsmack_crossover_annotate_response($stanley, ['kind' => 'page', 'item' => ['id' => 4, 'title' => 'About']]);
$check('a static page gets PAGE references, not post ones', ($page['item']['xref'] ?? []) === ['title' => 'g4.t', 'body' => 'g4.b']);
$check('a skin that does not cross over gets the response back untouched', snapsmack_crossover_annotate_response($plain, $feed) === $feed);

// --- the shared menu component prints a label's reference, safely ------------------
$navHtml = snap_render_navigation_tree([['label' => 'HOME', 'url' => '/', 'ref' => 'mhome.l'],
    ['label' => 'EVIL', 'url' => '/e', 'ref' => 'x" onclick="alert(1)'], ['label' => 'PLAIN', 'url' => '/p']]);
$check('a menu item with a reference prints data-ref', str_contains($navHtml, '<a href="/" data-ref="mhome.l">HOME</a>'));
$check('anything that is not the reference format is never printed', !str_contains($navHtml, 'onclick') && substr_count($navHtml, 'data-ref') === 1);

// --- STANLEY prints them --------------------------------------------------------------
$render = static function (array $response, array $site) use ($root): DOMXPath {
    $view = snapsmack_build_skin_view($response + ['navigation' => []],
        $site + ['site_name' => 'Fixture', 'tagline' => 'A tagline', 'language' => 'en', 'direction' => 'ltr', 'skin_style_url' => '/skin.css',
                 'skin_presentation' => snapsmack_skin_presentation(['show_tagline' => '1'], 'stanley')]);
    ob_start();
    $ok = snapsmack_render_strict_skin_template($root . '/skins/stanley', 'layout.php', $view);
    $html = (string)ob_get_clean();
    if (!$ok) throw new RuntimeException('stanley did not render');
    $doc = new DOMDocument();
    libxml_use_internal_errors(true);
    $doc->loadHTML('<?xml encoding="utf-8"?>' . $html);
    libxml_clear_errors();
    return new DOMXPath($doc);
};
$site = ['xref' => snapsmack_crossover_site_refs($stanley), 'site_description' => 'About text.',
    'sidebar' => ['categories' => [['label' => 'Apple', 'url' => '/archive?category=2', 'count' => 1, 'ref' => 'c2.n']],
                  'albums' => [['label' => 'Road', 'url' => '/archive?album=1', 'count' => 1, 'ref' => 'a1.n']]]];
$x = $render(snapsmack_crossover_annotate_response($stanley, ['kind' => 'feed', 'posts' => [['id' => 12, 'title' => 'One', 'url' => '/one']],
    'navigation' => [['id' => 'home', 'label' => 'HOME', 'url' => '/']]]), $site);
$ref = static fn(DOMXPath $d, string $r): int => $d->query("//*[@data-ref='{$r}']")->length;
$check('the blog title carries s0.t', $x->query("//*[contains(@class,'site-title-text')][@data-ref='s0.t']")->length === 1);
$check('the about paragraph carries s0.d', $x->query("//section[h2='About']/p[@data-ref='s0.d']")->length === 1);
$check('a listed post title carries p12.t', $x->query("//h2[contains(@class,'summary-title')]/a[@data-ref='p12.t']")->length === 1);
$check('a sidebar category name carries c2.n, an album name a1.n', $ref($x, 'c2.n') === 1 && $ref($x, 'a1.n') === 1);
$check('a menu label carries mhome.l', $x->query("//nav[contains(@class,'stanley-pages')]//a[@data-ref='mhome.l']")->length === 1);

$s = $render(snapsmack_crossover_annotate_response($stanley, ['kind' => 'single', 'post' => ['id' => 7, 'title' => 'Seven', 'created_at' => '2026-01-01 10:00:00'],
    'rendered_content' => SnapTrustedHtml::__snapsmackCmsOnly('<p>Body.</p>')]), $site);
$check('a single post title carries p7.t and its body p7.b', $s->query("//h1[contains(@class,'post-title')][@data-ref='p7.t']")->length === 1
    && $s->query("//div[contains(@class,'post-content')][@data-ref='p7.b']")->length === 1);
$g = $render(snapsmack_crossover_annotate_response($stanley, ['kind' => 'page', 'item' => ['id' => 4, 'title' => 'About me'],
    'rendered_content' => SnapTrustedHtml::__snapsmackCmsOnly('<p>Page.</p>')]), $site);
$check('a static page title carries g4.t and its body g4.b', $ref($g, 'g4.t') === 1 && $ref($g, 'g4.b') === 1);
$t = $render(['kind' => 'feed', 'posts' => []], ['xref' => snapsmack_crossover_site_refs($stanley), 'site_description' => '']);
$check('when About falls back to the tagline it carries the TAGLINE reference', $t->query("//section[h2='About']/p[@data-ref='s0.g']")->length === 1);

$html = (string)$x->document->saveHTML();
$check('only references are in the page: no alternate text, no endpoint address', !str_contains($html, 'crossover.php') && !str_contains($html, 'alt_text'));
$check('every data-ref value on the page is a well-formed reference', (static function (DOMXPath $d): bool {
    foreach ($d->query('//*[@data-ref]') as $n) {
        $v = $n->getAttribute('data-ref');
        if ($v !== '' && snapsmack_alternate_ref_parse($v) === null) return false;
    }
    return true;
})($x));

// --- the wiring -------------------------------------------------------------------------
$index = (string)preg_replace('~/\*.*?\*/|^\s*//[^\n]*~ms', '', (string)file_get_contents($root . '/index.php'));
$annot = strpos($index, '$_smacktalk = snapsmack_crossover_annotate_response(');
$check('index.php annotates the SMACKTALK response before the view is built', $annot !== false
    && $annot < (int)strpos($index, '$_strict_view = snapsmack_build_skin_view($_smacktalk, ['));
$check('both strict view arrays carry the site references', substr_count($index, "'xref' => snapsmack_crossover_site_refs(") === 2);
$built = snapsmack_build_skin_view(['kind' => 'feed'], ['site_name' => 'F', 'xref' => ['title' => 's0.t']]);
$check('the view contract carries the site references through', ($built['site']['xref']['title'] ?? '') === 's0.t');

// --- the REAL menu route (Codex room 12255): a SAVED menu, through the navigation
// preparation that drops ids, into STANLEY's own menu component ------------------
$navPdo = class_exists('Pdo\Sqlite') ? PDO::connect('sqlite::memory:') : new PDO('sqlite::memory:');
$navPdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$navPdo->exec('CREATE TABLE snap_pages (id INTEGER PRIMARY KEY, slug TEXT, title TEXT, is_active INTEGER, menu_order INTEGER DEFAULT 0)');
$navPdo->exec("INSERT INTO snap_pages VALUES (4,'about','About',1,0)");
require_once $root . '/core/skin-view-model.php';
$saved = ['nav_menu_json' => json_encode([
    ['id' => 'home', 'type' => 'home', 'label' => 'HOME'],
    ['id' => 'note', 'type' => 'custom', 'label' => 'NOTE', 'url' => '/note'],
    ['id' => 'more', 'type' => 'custom', 'label' => 'MORE', 'url' => '/more', 'children' => [['id' => 'deep_one', 'type' => 'custom', 'label' => 'DEEP', 'url' => '/deep']]],
])];
$prepared = snapsmack_prepare_skin_navigation($navPdo, $saved, $stanley);
$check('a saved menu keeps each label\'s reference through navigation preparation',
    ($prepared[0]['ref'] ?? '') === 'mhome.l' && ($prepared[1]['ref'] ?? '') === 'mnote.l');
$check('a nested saved item keeps its reference too', ($prepared[2]['children'][0]['ref'] ?? '') === 'mdeep_one.l');
$navHtml2 = (string)snap_render_component('navigation', ['items' => $prepared]);
$check('STANLEY\'s own menu component prints them (the route Codex rendered)',
    str_contains($navHtml2, 'data-ref="mhome.l"') && str_contains($navHtml2, 'data-ref="mnote.l"'));
$fallback = snapsmack_prepare_skin_navigation($navPdo, [], $stanley);
$fbRefs = array_column($fallback, 'ref');
$check('the built-in fallback menu is keyed like the Menu Manager defaults (home, blogroll, page_<slug>)',
    in_array('mhome.l', $fbRefs, true) && in_array('mblogroll.l', $fbRefs, true) && in_array('mpage_about.l', $fbRefs, true));
$plainNav = snapsmack_prepare_skin_navigation($navPdo, $saved, $plain);
$check('a skin that does not cross over gets menu items of exactly the old shape (no ref key)',
    !array_key_exists('ref', $plainNav[0]) && !array_key_exists('ref', $plainNav[2]['children'][0] ?? []));

// --- ticket C: the engines are registered, and the old name still works ----------
$inv = (string)file_get_contents($root . '/core/manifest-inventory.php');
$entry = static function (string $handle) use ($inv): string {
    return preg_match("~'" . preg_quote($handle, '~') . "' => \[(.*?)\],~s", $inv, $m) === 1 ? $m[1] : '';
};
$check('smack-crossover loads ss-engine-crossover.js and its box stylesheet',
    str_contains($entry('smack-crossover'), "'assets/js/ss-engine-crossover.js'") && str_contains($entry('smack-crossover'), "'assets/css/ss-engine-crossover.css'"));
$check('smack-favicon loads ss-engine-favicon.js', str_contains($entry('smack-favicon'), "'assets/js/ss-engine-favicon.js'"));
$check('the old handle smack-other-side still loads the SAME engine, so an older STANLEY manifest keeps working',
    str_contains($entry('smack-other-side'), "'assets/js/ss-engine-crossover.js'"));
$check('the engine was renamed, not duplicated', !is_file($root . '/assets/js/ss-engine-other-side.js')
    && is_file($root . '/assets/js/ss-engine-crossover.js') && is_file($root . '/assets/js/ss-engine-favicon.js'));
$check('STANLEY asks for the favicon helper and the crossover engine',
    in_array('smack-favicon', $stanley['require_scripts'] ?? [], true) && in_array('smack-crossover', $stanley['require_scripts'] ?? [], true)
    && !in_array('smack-other-side', $stanley['require_scripts'] ?? [], true));

echo "\n";
if ($fail) { echo "FAILED ({$fail})\n"; exit(1); }
echo "ALL PASS\n";

// ===== SNAPSMACK EOF =====
