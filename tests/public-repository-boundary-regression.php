<?php
// SNAPSMACK_EOF_HEADER: last non-empty line must be the canonical PHP EOF marker.
declare(strict_types=1);

$source = (string)file_get_contents(dirname(__DIR__) . '/core/public-repository.php');
$required = [
    'photographBySlug', 'photographById', 'postBySlug', 'postById',
    'photographsForPost', 'photographLanding', 'longformLanding', 'activePages',
    'activePageBySlug', 'archivePhotographs', 'search', 'hashtagPhotographs',
    'adjacentPosts', 'approvedComments', 'publicAlbums', 'publicCollections',
    'collectionPhotographs', 'publishedPostCount',
];
foreach ($required as $method) {
    if (!str_contains($source, 'function ' . $method . '(')) {
        throw new RuntimeException("Missing public repository surface: {$method}");
    }
}
// Scan CODE, not prose. Comments in this file legitimately discuss the
// update/migration chain (UPDATE, ALTER, the update path) to explain WHY
// there is no DDL here; those words are not SQL. Strip comment tokens so the
// no-SELECT-* and no-mutation-statement checks examine executable code and
// SQL string literals only. Real mutation SQL is still caught.
$code = '';
foreach (token_get_all($source) as $t) {
    if (is_array($t)) {
        if ($t[0] === T_COMMENT || $t[0] === T_DOC_COMMENT) continue;
        $code .= $t[1];
    } else {
        $code .= $t;
    }
}
if (preg_match('/SELECT\s+(?:[a-zA-Z_][a-zA-Z0-9_]*\.)?\*/i', $code)) {
    throw new RuntimeException('Public repository contains SELECT *.');
}
if (preg_match('/\b(?:INSERT|UPDATE|DELETE|REPLACE|ALTER|CREATE|DROP|TRUNCATE)\b[\s\S]*\b(?:INTO|TABLE|SET|FROM)\b/i', $code)) {
    throw new RuntimeException('Public repository contains a mutation statement.');
}

foreach (token_get_all($source) as $token) {
    if (!is_array($token) || $token[0] !== T_CONSTANT_ENCAPSED_STRING || !preg_match('/\bSELECT\b/i', $token[1])) continue;
    $sql = $token[1];
    if (preg_match('/\b(?:FROM|JOIN)\s+snap_posts\b/i', $sql)
        && (!preg_match('/\bstatus\s*=\s*["\']published["\']/i', $sql) || !preg_match('/\bcreated_at\s*<=/i', $sql))) {
        throw new RuntimeException("Post query lacks publication boundary at line {$token[2]}.");
    }
    if (preg_match('/\b(?:FROM|JOIN)\s+snap_images\b/i', $sql)
        && (!preg_match('/\bimg_status\s*=\s*["\']published["\']/i', $sql) || !preg_match('/\bimg_date\s*<=/i', $sql))) {
        throw new RuntimeException("Image query lacks publication boundary at line {$token[2]}.");
    }
    if (preg_match('/\b(?:FROM|JOIN)\s+snap_pages\b/i', $sql) && !preg_match('/\bis_active\s*=\s*1\b/i', $sql)) {
        throw new RuntimeException("Page query lacks active boundary at line {$token[2]}.");
    }
    if (preg_match('/\b(?:FROM|JOIN)\s+snap_comments\b/i', $sql)
        && (!preg_match('/\bis_approved\s*=\s*1\b/i', $sql) || !preg_match('/\bis_spam\s*=\s*0\b/i', $sql))) {
        throw new RuntimeException("Comment query lacks moderation boundary at line {$token[2]}.");
    }
    if (preg_match('/\b(?:FROM|JOIN)\s+snap_collections\b/i', $sql) && !preg_match('/\bpublished\s*=\s*1\b/i', $sql)) {
        throw new RuntimeException("Collection query lacks publication boundary at line {$token[2]}.");
    }
}

require_once __DIR__ . '/../core/public-repository.php';
$pdo = class_exists('Pdo\Sqlite') ? \Pdo\Sqlite::connect('sqlite::memory:') : new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$now = static fn(): string => '2026-12-31 12:00:00';
if ($pdo instanceof \Pdo\Sqlite) { $pdo->createFunction('NOW', $now, 0); }
else { $pdo->sqliteCreateFunction('NOW', $now, 0); }
$pdo->exec("CREATE TABLE snap_users (id INTEGER PRIMARY KEY, username TEXT, display_name TEXT)");
$pdo->exec("CREATE TABLE snap_posts (id INTEGER PRIMARY KEY, user_id INTEGER, status TEXT, created_at TEXT)");
$pdo->exec("CREATE TABLE snap_images (id INTEGER PRIMARY KEY, user_id INTEGER, img_status TEXT, img_date TEXT)");
$pdo->exec("INSERT INTO snap_users VALUES (1,'private-first-login',' Photo Writer '), (2,'private-second-login','  ')");
$pdo->exec("INSERT INTO snap_posts VALUES
    (1,1,'published','2026-12-30'), (2,2,'published','2026-12-30'),
    (3,1,'draft','2026-12-30'), (4,1,'published','2027-01-01'),
    (5,9,'published','2026-12-30'), (6,NULL,'published','2026-12-30')");
$pdo->exec("INSERT INTO snap_images SELECT id,user_id,status,created_at FROM snap_posts");
$repository = new SnapPublicRepository($pdo);
$expectedAuthors = [1 => 'Photo Writer', 2 => '', 3 => '', 4 => '', 5 => '', 6 => '', 404 => ''];
foreach ($expectedAuthors as $postId => $expectedAuthor) {
    if ($repository->postAuthorDisplayName($postId) !== $expectedAuthor) {
        throw new RuntimeException("Public author lookup did not honor display-name and publication rules for post {$postId}.");
    }
    if ($repository->photographAuthorDisplayName($postId) !== $expectedAuthor) {
        throw new RuntimeException("Public photographer lookup did not honor display-name and publication rules for image {$postId}.");
    }
}
$pdo->exec("INSERT INTO snap_users VALUES
    (3,'private-third-login','Zoe & Camera'), (4,'private-fourth-login','Draft only'),
    (5,'private-fifth-login','Future only'), (6,'private-sixth-login',X'090A')");
$pdo->exec("INSERT INTO snap_images VALUES
    (8,3,'published','2026-12-30'), (9,4,'draft','2026-12-30'),
    (10,5,'published','2027-01-01'), (11,6,'published','2026-12-30'),
    (12,3,'published','2026-12-30')");
if ($repository->publicPhotographers() !== [
    ['id' => 1, 'label' => 'Photo Writer'],
    ['id' => 3, 'label' => 'Zoe & Camera'],
]) {
    throw new RuntimeException('The Photographer filter must only list nonempty public labels for published photographs.');
}
$pdo->exec('ALTER TABLE snap_images DROP COLUMN user_id');
if ($repository->photographAuthorDisplayName(1) !== '' || $repository->publicPhotographers() !== []) {
    throw new RuntimeException('An image without an author column returned a photographer.');
}
$pdo->exec('ALTER TABLE snap_users DROP COLUMN display_name');
if ($repository->postAuthorDisplayName(1) !== '') {
    throw new RuntimeException('A legacy schema exposed something other than the public display name.');
}
echo "Public repository boundary regression passed.\n";

// ===== SNAPSMACK EOF =====
