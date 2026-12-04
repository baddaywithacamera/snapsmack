<?php
declare(strict_types=1);

/**
 * SS-1785 — Post Photo Gallery: the side panel's FULL EDIT opens the editor
 * for that exact photo.
 *
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 *
 * smack-edit.php loads `SELECT * FROM snap_images WHERE id = ?`: it takes the
 * PHOTO's id. The gallery built the link from img.post_id, which is empty for
 * a standalone photo (the link stayed "#" and did nothing) and, for a photo in
 * a post, names a different row (it opened the wrong photo). Measured in a
 * real browser before and after: C:/snapsmack/builds/ss1785-gallery-full-edit/.
 * This test pins the contract on both sides so the two cannot drift again.
 */

$root   = dirname(__DIR__);
$checks = 0;
$fails  = [];
$check  = static function (string $what, bool $ok) use (&$checks, &$fails): void {
    $checks++;
    echo ($ok ? '  PASS  ' : '  FAIL  ') . $what . "\n";
    if (!$ok) { $fails[] = $what; }
};
$code = static function (string $src): string {
    $src = (string)preg_replace('#/\*.*?\*/#s', '', $src);
    return (string)preg_replace('#^\s*//.*$#m', '', $src);
};

$js     = $code((string)file_get_contents($root . '/assets/js/ss-engine-gallery.js'));
$editor = $code((string)file_get_contents($root . '/smack-edit.php'));
$page   = (string)file_get_contents($root . '/smack-gallery.php');

echo "\n-- the editor takes a photo's own id --\n";
$check('smack-edit.php loads the photo by snap_images.id = the id it is given',
    str_contains($editor, '$id = isset($_GET[\'id\']) ? (int)$_GET[\'id\'] : 0;')
    && str_contains($editor, 'SELECT * FROM snap_images WHERE id = ?'));

echo "\n-- so the gallery links it with the photo's own id --\n";
$check('FULL EDIT is built from img.id', (bool)preg_match(
    "~qeEditLink\.href\s*=\s*'smack-edit\.php\?id='\s*\+\s*encodeURIComponent\(img\.id\)~", $js));
$check('and is set for every photo, not only ones with a post', (bool)preg_match('~if\s*\(qeEditLink\s*&&\s*img\.id\)~', $js));
$check('img.post_id no longer feeds the editor link', !preg_match('~smack-edit\.php\?id=\'\s*\+\s*img\.post_id~', $js));
$check('the list the panel reads still carries each photo\'s id', str_contains($page, 'SELECT i.id, i.img_title'));

echo "\n-- and browsers fetch the fixed script --\n";
$check('the gallery script is versioned by the release, not a frozen string',
    str_contains($page, 'ss-engine-gallery.js?v=<?php echo htmlspecialchars(SNAPSMACK_VERSION_SHORT); ?>')
    && !str_contains($page, 'ss-engine-gallery.js?v=083L'));

echo "\n";
if ($fails) {
    echo 'FAILED (' . count($fails) . " of {$checks}):\n";
    foreach ($fails as $f) { echo "  - $f\n"; }
    exit(1);
}
echo "SS-1785: FULL EDIT opens the photo it belongs to ({$checks} checks)\n";

// ===== SNAPSMACK EOF =====
