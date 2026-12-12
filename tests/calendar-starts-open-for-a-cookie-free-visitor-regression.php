<?php
declare(strict_types=1);
/**
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 */
/**
 * CALENDAR STARTS OPEN reaches a visitor who has never touched the calendar.
 *
 * Codex 16720 (PM 16721): on a real install the owner's STARTS OPEN was saved
 * and reloaded checked, yet a fresh visitor got the calendar shut. index.php
 * passes '' for an absent smack_archive_calendar cookie, the runtime passed it
 * on, and archive-controls.php took isset('') as the visitor having chosen
 * "closed". SS-1911's own test pressed the C button in advance, so it never
 * went down this path.
 *
 * Executed: the REAL snapsmack_public_runtime(), given exactly what index.php
 * gives it, on the in-memory fixture of archive-filter-strict-regression.php
 * (borrowed via archive-disabled-refused-on-strict-skins-regression.php).
 */
$root = dirname(__DIR__);
if (!defined('BASE_URL')) define('BASE_URL', 'https://example.test/');
foreach (['trusted-html', 'skin-render-helpers', 'public-repository', 'public-controller', 'public-runtime', 'archive-filter', 'archive-controls', 'skin-manifest'] as $f) {
    require_once $root . '/core/' . $f . '.php';
}

$opts = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION];
$pdo = class_exists('Pdo\Sqlite') ? Pdo\Sqlite::connect('sqlite::memory:', null, null, $opts) : new PDO('sqlite::memory:', null, null, $opts);
$pdo->createFunction('NOW', static fn(): string => date('Y-m-d H:i:s'), 0);
$pdo->exec("CREATE TABLE snap_images (
    id INTEGER PRIMARY KEY, img_title TEXT, img_slug TEXT, img_alt TEXT, img_file TEXT,
    img_width INTEGER DEFAULT 0, img_height INTEGER DEFAULT 0,
    img_thumb_square TEXT DEFAULT '', img_thumb_aspect TEXT DEFAULT '',
    img_orientation INTEGER DEFAULT 0, allow_comments INTEGER DEFAULT 1,
    img_status TEXT DEFAULT 'published', img_date TEXT DEFAULT '2024-02-25 16:40:00',
    img_description TEXT DEFAULT '', sort_order INTEGER DEFAULT 0,
    exclude_from_archive INTEGER DEFAULT 0, img_date_posted TEXT DEFAULT NULL,
    post_id INTEGER DEFAULT NULL, user_id INTEGER DEFAULT NULL)");
$pdo->exec("CREATE TABLE snap_albums (id INTEGER PRIMARY KEY, album_name TEXT, album_description TEXT DEFAULT '', featured_post_id INTEGER NULL, view_count INTEGER DEFAULT 0)");
$pdo->exec("CREATE TABLE snap_image_album_map (image_id INTEGER, album_id INTEGER)");
$pdo->exec("CREATE TABLE snap_image_cat_map (image_id INTEGER, cat_id INTEGER)");
$pdo->exec("CREATE TABLE snap_collection_items (collection_id INTEGER, item_type TEXT, item_id INTEGER)");
$pdo->exec("CREATE TABLE snap_posts (id INTEGER PRIMARY KEY, signature_image_id INTEGER NULL, status TEXT DEFAULT 'published', created_at TEXT DEFAULT '2024-01-01 00:00:00')");
$pdo->exec("CREATE TABLE snap_settings (setting_key TEXT PRIMARY KEY, setting_val TEXT)");
// The controller builds the site menu before the archive; it needs these.
$pdo->exec("CREATE TABLE snap_pages (id INTEGER PRIMARY KEY, slug TEXT, title TEXT, content TEXT, image_asset TEXT, image_size TEXT, image_align TEXT, image_shadow INTEGER, menu_order INTEGER DEFAULT 0, created_at TEXT, is_active INTEGER DEFAULT 1)");
// Eleven photographs, as in Codex's fixture. Two are in category 6.
for ($i = 1; $i <= 11; $i++) {
    $pdo->exec("INSERT INTO snap_images (id, img_title, img_slug, img_file, user_id) VALUES ($i, 'P$i', 'p$i', 'img_uploads/p$i.jpg', " . ($i <= 3 ? 7 : 8) . ")");
}
$pdo->exec("INSERT INTO snap_image_cat_map VALUES (2,6),(5,6),(5,9),(8,9)");
$pdo->exec("INSERT INTO snap_albums (id, album_name) VALUES (3, 'Doors')");
$pdo->exec("INSERT INTO snap_image_album_map VALUES (5,3),(8,3)");
$pdo->exec("INSERT INTO snap_collection_items VALUES (40,'album',3)");

$repo = new SnapPublicRepository($pdo);
$fails = 0;
// The runtime (not just the controller) also counts comments for the tiles.
$pdo->exec("CREATE TABLE snap_comments (id INTEGER PRIMARY KEY, img_id INTEGER, is_approved INTEGER DEFAULT 1, is_spam INTEGER DEFAULT 0, comment_date TEXT)");
function cso(bool $ok, string $what): void { global $fails; echo ($ok ? '  PASS  ' : '  FAIL  ') . $what . "\n"; if (!$ok) $fails++; }
$manifest = load_skin_manifest('rational-geo');
$visit = static function (array $owner, ?string $cookie) use ($pdo, $manifest): array {
    // Exactly what index.php hands the runtime: an absent cookie arrives as ''.
    $input = ['view' => 'archive', 'page' => 1, 'skin_manifest' => $manifest,
        'archive_layout_choice' => '', 'archive_layout_cookie' => '',
        'archive_calendar_cookie' => $cookie ?? ''];
    $settings = $owner + ['archive_calendar_enabled' => '1', 'archive_layout' => 'thumbs'];
    $r = snapsmack_public_runtime($pdo, $input, $settings);
    return is_array($r['archive_calendar'] ?? null) ? $r['archive_calendar'] : ['missing' => true];
};
$c = $visit(['archive_calendar_default_open' => '1'], null);
cso(!empty($c['open']), 'no cookie, owner STARTS OPEN on: the calendar opens (' . json_encode($c) . ')');
$c = $visit(['archive_calendar_default_open' => '0'], null);
cso(empty($c['open']) && empty($c['missing']), 'no cookie, owner STARTS OPEN off: the calendar starts shut');
$c = $visit(['archive_calendar_default_open' => '1'], 'closed');
cso(empty($c['open']) && empty($c['missing']), 'visitor closed it before, owner STARTS OPEN on: it stays shut (the visitor wins)');
$c = $visit(['archive_calendar_default_open' => '0'], 'open');
cso(!empty($c['open']), 'visitor opened it before, owner STARTS OPEN off: it opens (the visitor wins)');
$c = $visit(['archive_calendar_default_open' => '1'], 'garbage');
cso(!empty($c['open']), 'a cookie that is neither open nor closed is no preference: the owner default applies');
echo $fails === 0 ? "Calendar STARTS OPEN reaches a cookie-free visitor: PASS\n" : "Calendar STARTS OPEN reaches a cookie-free visitor: FAIL ({$fails}).\n";
exit($fails === 0 ? 0 : 1);

// ===== SNAPSMACK EOF =====
