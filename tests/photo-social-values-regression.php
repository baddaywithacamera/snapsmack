<?php
/**
 * PM 13369 (with SS-1635): PHOTOGRAM's photo-page like and comment values.
 *
 * Codex 13367/13368: PHOTOGRAM's strict page has had a dead heart and no
 * comment sheet since 6673a1e3; the last working markup is 2.0.18 (v0.7.772D),
 * which computed these values inline. A strict layout may not compute, so the
 * CMS prepares them (core/photo-social.php) and Codex restores the markup
 * onto them. This runs the real function on SQLite and checks every value the
 * 2.0.18 markup printed, then that the key survives the view contract.
 *
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 */

$root = dirname(__DIR__);
foreach (['trusted-html', 'skin-render-helpers', 'skin-view-contract', 'photo-social', 'like-identity'] as $f) {
    require_once $root . '/core/' . $f . '.php';
}
$checks = 0; $fails = [];
$check = static function (string $what, bool $ok, string $saw = '') use (&$checks, &$fails): void {
    $checks++;
    echo ($ok ? '  PASS  ' : '  FAIL  ') . $what . ($ok || $saw === '' ? '' : "   saw: $saw") . "\n";
    if (!$ok) $fails[] = $what;
};

$opts = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION];
$pdo = class_exists('Pdo\Sqlite') ? Pdo\Sqlite::connect('sqlite::memory:', null, null, $opts) : new PDO('sqlite::memory:', null, null, $opts);
$pdo->exec('CREATE TABLE snap_likes (id INTEGER PRIMARY KEY, post_id INTEGER, user_id INTEGER NULL, guest_hash TEXT NULL)');
$pdo->exec('CREATE TABLE snap_settings (setting_key TEXT PRIMARY KEY, setting_val TEXT)');
$_SERVER['REMOTE_ADDR'] = '203.0.113.9';
[, $myGuest] = snap_like_identity($pdo);
// Photo 12 stands alone; photo 30 belongs to post 7.
$pdo->exec("INSERT INTO snap_likes (post_id, guest_hash) VALUES (12, 'someone-else'), (12, 'another'), (12, " . $pdo->quote($myGuest) . ")");
$pdo->exec("INSERT INTO snap_likes (post_id, guest_hash) VALUES (7, 'someone-else')");
$settings = [];

echo "\nA STANDALONE PHOTO THIS VISITOR HAS LIKED\n";
$v = snapsmack_photo_page_social($pdo, $settings, ['kind' => 'photo', 'item' => ['id' => 12, 'post_id' => null],
    'comments' => [['id' => 1], ['id' => 2]], 'comments_enabled' => true]);
$check('the like target is the image id', $v['like_target_id'] === 12);
$check('like_count counts the likes on it', $v['like_count'] === 3, (string)$v['like_count']);
$check('liked is true for this visitor (their guest like)', $v['liked'] === true);
$check("the heart's label is Unlike", $v['like_label'] === 'Unlike');
$check('like_count_display is pre-formatted', $v['like_count_display'] === '3 likes', $v['like_count_display']);
$check('comment_count from the approved comments', $v['comment_count'] === 2);
$check('comments_label offers to view them', $v['comments_label'] === 'View all 2 comments', $v['comments_label']);
$check('comments_aria_label', $v['comments_aria_label'] === 'Open comments');
$check('comments_enabled carries through', $v['comments_enabled'] === true);
$check('likes_enabled by default', $v['likes_enabled'] === true);

echo "\nA PHOTO IN A POST, NOT LIKED BY THIS VISITOR, NO COMMENTS\n";
$v = snapsmack_photo_page_social($pdo, $settings, ['kind' => 'photo', 'item' => ['id' => 30, 'post_id' => 7],
    'comments' => [], 'comments_enabled' => true]);
$check('the like target is the POST id, as 2.0.18 keyed it', $v['like_target_id'] === 7);
$check('one like, singular label', $v['like_count'] === 1 && $v['like_count_display'] === '1 like', $v['like_count_display']);
$check('not liked by this visitor', $v['liked'] === false && $v['like_label'] === 'Like');
$check('no comments: "Add a comment..."', $v['comments_label'] === 'Add a comment…' && $v['comments_aria_label'] === 'Add a comment');

echo "\nLIKES SWITCHED OFF\n";
$v = snapsmack_photo_page_social($pdo, ['community_likes_enabled' => '0'], ['kind' => 'photo', 'item' => ['id' => 12]]);
$check('likes_enabled is false when the site switched likes off', $v['likes_enabled'] === false);

echo "\nNO LIKES TABLE (an install before the community migration)\n";
$bare = class_exists('Pdo\Sqlite') ? Pdo\Sqlite::connect('sqlite::memory:', null, null, $opts) : new PDO('sqlite::memory:', null, null, $opts);
$bare->exec('CREATE TABLE snap_settings (setting_key TEXT PRIMARY KEY, setting_val TEXT)');
$v = snapsmack_photo_page_social($bare, [], ['kind' => 'photo', 'item' => ['id' => 12]]);
$check('it still answers: 0 likes, not liked, nothing thrown', $v['like_count'] === 0 && $v['liked'] === false);

echo "\nTHE VALUES REACH THE SKIN\n";
$view = snapsmack_build_skin_view(['kind' => 'photo', 'item' => ['id' => 12], 'photo_social' => ['like_target_id' => 12]], []);
$check('the view contract lets response.photo_social through', ($view['response']['photo_social']['like_target_id'] ?? null) === 12);
$rt = (string)file_get_contents($root . '/core/public-runtime.php');
$check('the runtime prepares them on a photo page inside the smack-photogram opt-in',
    (bool)preg_match("/in_array\('smack-photogram', \\\$_tileRequires, true\).{0,1200}\\\$response\['photo_social'\] = snapsmack_photo_page_social\(/s", $rt));

echo "\n{$checks} checks, " . count($fails) . " failed\n";
exit($fails ? 1 : 0);
// ===== SNAPSMACK EOF =====
