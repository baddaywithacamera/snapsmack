<?php
/**
 * SNAPSMACK_EOF_HEADER: last non-empty line must be the SNAPSMACK EOF comment.
 *
 * SS-1151 server backstop, SS-1805, SS-1806 (PM 13211 approved Code 13205/13206).
 *
 * One admission check, core/image-admit.php, run BEFORE a file is stored,
 * restored or decoded: content type is JPEG/PNG/WebP/GIF, getimagesize agrees,
 * and width x height is at most 16 MP. Real files throughout; the oversized
 * ones are real JPEG headers that declare 20 MP over a tiny body, which is how
 * an attacker would send one (and the reason a header check is the right
 * place: decoding is what would cost the memory).
 *
 * This PHP has no GD. That is used deliberately below: if a decoder were
 * reached it would be a fatal "undefined function", so a clean refusal proves
 * the check ran first.
 */

$root   = dirname(__DIR__);
$checks = 0;
$fails  = [];
$check  = static function (string $what, bool $ok) use (&$checks, &$fails): void {
    $checks++;
    echo ($ok ? '  PASS  ' : '  FAIL  ') . $what . "\n";
    if (!$ok) { $fails[] = $what; }
};

require_once $root . '/core/constants.php';
require_once $root . '/core/image-admit.php';
require_once $root . '/core/recovery-engine.php';

// Tiny real images, made with Pillow (8 x 8).
$JPEG = base64_decode('/9j/4AAQSkZJRgABAQAAAQABAAD/2wBDAAgGBgcGBQgHBwcJCQgKDBQNDAsLDBkSEw8UHRofHh0aHBwgJC4nICIsIxwcKDcpLDAxNDQ0Hyc5PTgyPC4zNDL/2wBDAQkJCQwLDBgNDRgyIRwhMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjL/wAARCAAIAAgDASIAAhEBAxEB/8QAHwAAAQUBAQEBAQEAAAAAAAAAAAECAwQFBgcICQoL/8QAtRAAAgEDAwIEAwUFBAQAAAF9AQIDAAQRBRIhMUEGE1FhByJxFDKBkaEII0KxwRVS0fAkM2JyggkKFhcYGRolJicoKSo0NTY3ODk6Q0RFRkdISUpTVFVWV1hZWmNkZWZnaGlqc3R1dnd4eXqDhIWGh4iJipKTlJWWl5iZmqKjpKWmp6ipqrKztLW2t7i5usLDxMXGx8jJytLT1NXW19jZ2uHi4+Tl5ufo6erx8vP09fb3+Pn6/8QAHwEAAwEBAQEBAQEBAQAAAAAAAAECAwQFBgcICQoL/8QAtREAAgECBAQDBAcFBAQAAQJ3AAECAxEEBSExBhJBUQdhcRMiMoEIFEKRobHBCSMzUvAVYnLRChYkNOEl8RcYGRomJygpKjU2Nzg5OkNERUZHSElKU1RVVldYWVpjZGVmZ2hpanN0dXZ3eHl6goOEhYaHiImKkpOUlZaXmJmaoqOkpaanqKmqsrO0tba3uLm6wsPExcbHyMnK0tPU1dbX2Nna4uPk5ebn6Onq8vP09fb3+Pn6/9oADAMBAAIRAxEAPwDnKKKK948Q/9k=');
$PNG  = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAgAAAAICAIAAABLbSncAAAAFElEQVR4nGM0TpvJgA0wYRUdtBIA804BQrUl5/kAAAAASUVORK5CYII=');
$WEBP = base64_decode('UklGRjgAAABXRUJQVlA4ICwAAADwAQCdASoIAAgAAUAmJaACdLoB+AAETAAA/u+9V/43bjDfgu/33oDeBgAAAA==');
$GIF  = base64_decode('R0lGODdhCAAIAIEAADNmmQAAAAAAAAAAACwAAAAACAAIAAAIDwABCBxIsKDBgwgTKkwYEAA7');

// The same real JPEG with its frame header (SOF0) rewritten to declare W x H.
$jpegDeclaring = static function (int $w, int $h) use ($JPEG): string {
    $at = strpos($JPEG, "\xFF\xC0");
    if ($at === false) { throw new RuntimeException('fixture JPEG has no SOF0'); }
    return substr_replace($JPEG, pack('nn', $h, $w), $at + 5, 4);
};
$JPEG_20MP = $jpegDeclaring(5000, 4000);
$JPEG_16MP = $jpegDeclaring(4000, 4000);

$tmp = sys_get_temp_dir() . '/ss-admit-' . bin2hex(random_bytes(6));
mkdir($tmp, 0777, true);
$put = static function (string $name, string $bytes) use ($tmp): string {
    $p = $tmp . '/' . $name;
    if (!is_dir(dirname($p))) { mkdir(dirname($p), 0777, true); }
    file_put_contents($p, $bytes);
    return $p;
};
$cleanup = static function (string $dir) use (&$cleanup): void {
    if (!is_dir($dir)) { return; }
    foreach (scandir($dir) ?: [] as $e) {
        if ($e === '.' || $e === '..') { continue; }
        $p = $dir . '/' . $e;
        if (is_dir($p) && !is_link($p)) { $cleanup($p); } else { @unlink($p); }
    }
    @rmdir($dir);
};

try {
    echo "\nSTAGE 1 — the check itself, on real files\n";
    foreach (['jpg' => $JPEG, 'png' => $PNG, 'webp' => $WEBP, 'gif' => $GIF] as $ext => $bytes) {
        $r = snapsmack_image_admit($put("ok.$ext", $bytes));
        $check("a real $ext is admitted, as $ext, 8x8", !empty($r['ok']) && $r['ext'] === $ext && $r['w'] === 8 && $r['h'] === 8);
        $rb = snapsmack_image_admit_bytes($bytes);
        $check("the bytes form agrees for $ext", !empty($rb['ok']) && $rb['ext'] === $ext);
    }
    $r = snapsmack_image_admit($put('big.jpg', $JPEG_20MP));
    $check('a JPEG declaring 5000x4000 (20 MP) is refused', empty($r['ok']));
    $check('with the plain-words size message', str_contains((string)($r['error'] ?? ''), '5000') && str_contains((string)$r['error'], '20.0 MP')
        && str_contains((string)$r['error'], 'up to 16 MP') && str_contains((string)$r['error'], '4000 px on the long side'));
    $check('the bytes form refuses it too', empty(snapsmack_image_admit_bytes($JPEG_20MP)['ok']));
    $r = snapsmack_image_admit($put('edge.jpg', $JPEG_16MP));
    $check('exactly 4000x4000 (16 MP) is admitted: the ceiling is inclusive', !empty($r['ok']) && $r['w'] === 4000);
    $r = snapsmack_image_admit($put('notes.jpg', "These are my notes, not a photograph.\n"));
    $check('a text file named .jpg is refused as not an image', empty($r['ok']) && $r['error'] === 'This file is not a JPEG, PNG, WebP or GIF image.');
    $r = snapsmack_image_admit($put('really-png.jpg', $PNG));
    $check('a PNG named .jpg is admitted AS png: the extension comes from the content', !empty($r['ok']) && $r['ext'] === 'png');
    $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="9000" height="6000"><rect width="10" height="10"/></svg>';
    $check('an SVG is not a display photo and is refused by the photo check', empty(snapsmack_image_admit($put('logo.svg', $svg))['ok']));
    $check('an empty upload is refused', empty(snapsmack_image_admit_bytes('')['ok']));

    echo "\nSTAGE 2 — internal decoders stop before GD on an oversized file\n";
    require_once $root . '/core/thumb-generator.php';
    $put('site/img_uploads/big.jpg', $JPEG_20MP);
    $thumbs = snapsmack_generate_thumbs('img_uploads/big.jpg', $tmp . '/site');
    $check('the thumbnail generator returns false for a 20 MP file, without reaching a decoder (no GD here: reaching one is fatal)', $thumbs === false);
    $err = null;
    $check('snapsmack_image_pixels_ok refuses it with the size message', !snapsmack_image_pixels_ok($tmp . '/site/img_uploads/big.jpg', $err) && str_contains((string)$err, '20.0 MP'));

    echo "\nSTAGE 3 — recovery restores only admissible files (SS-1806)\n";
    $site = $tmp . '/restore-site';
    $flat = $tmp . '/flat';
    mkdir($site, 0777, true);
    $put('flat/good.jpg', $JPEG);
    $put('flat/notes.jpg', "not a photograph\n");
    $put('flat/huge.jpg', $JPEG_20MP);
    $put('flat/asset-good.png', $PNG);
    $put('flat/asset-text.png', "<?php echo 'x'; ?>\n");
    $put('flat/logo.svg', '<svg xmlns="http://www.w3.org/2000/svg" width="10" height="10"><rect width="10" height="10"/></svg>');
    $put('flat/favicon.png', $PNG);
    $put('flat/masthead.png', "plain text pretending\n");

    $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $pdo->exec('CREATE TABLE snap_images (id INTEGER PRIMARY KEY, img_file TEXT, img_thumb_square TEXT, img_thumb_aspect TEXT, img_checksum TEXT)');
    $pdo->exec('CREATE TABLE snap_assets (id INTEGER PRIMARY KEY, asset_path TEXT, asset_checksum TEXT)');
    $pdo->exec('CREATE TABLE snap_settings (setting_key TEXT PRIMARY KEY, setting_val TEXT)');
    $pdo->exec("INSERT INTO snap_images (id, img_file) VALUES (1, 'img_uploads/2026/12/good.jpg'), (2, 'img_uploads/2026/12/notes.jpg'), (3, 'img_uploads/2026/12/huge.jpg')");
    $pdo->exec("INSERT INTO snap_assets (id, asset_path) VALUES (1, 'media_assets/asset-good.png'), (2, 'media_assets/asset-text.png')");
    $pdo->exec("INSERT INTO snap_settings VALUES ('site_logo', 'assets/img/logo.svg'), ('favicon_url', '/assets/img/favicon.png'), ('header_logo_url', '/assets/img/masthead.png')");

    ob_start();
    $rec = new SnapSmackRecovery($pdo, $site);
    $ri = $rec->restoreImages($flat);
    $ra = $rec->restoreMediaAssets($flat);
    $rb = $rec->restoreBranding($flat);
    ob_end_clean();

    $check('photos: the good one is restored', ($ri['restored'] ?? 0) === 1 && is_file($site . '/img_uploads/2026/12/good.jpg'));
    $check('photos: the text file and the 20 MP file are refused, counted, and NOT copied', ($ri['refused'] ?? 0) === 2
        && !is_file($site . '/img_uploads/2026/12/notes.jpg') && !is_file($site . '/img_uploads/2026/12/huge.jpg'));
    $joined = implode("\n", $ri['errors'] ?? []);
    $check('photos: each refusal is listed with its reason', str_contains($joined, 'notes.jpg: This file is not a JPEG') && str_contains($joined, 'huge.jpg: Image is 5000'));
    $check('photos: refusals are not mixed into the unsafe-path count', ($ri['blocked'] ?? -1) === 0);
    $check('media: the good asset is restored, the PHP-in-a-.png is refused and not copied', ($ra['restored'] ?? 0) === 1 && ($ra['refused'] ?? 0) === 1
        && is_file($site . '/media_assets/asset-good.png') && !is_file($site . '/media_assets/asset-text.png'));
    $check('branding: the SVG logo is restored', is_file($site . '/assets/img/logo.svg'));
    $restoredSvg = (string)@file_get_contents($site . '/assets/img/logo.svg');
    require_once $root . '/core/svg-sanitizer.php';
    $check('branding: written as the sanitiser output, never a raw copy', $restoredSvg !== '' && $restoredSvg === snapsmack_sanitize_branding_svg($flat . '/logo.svg'));
    $check('branding: the PNG favicon is restored', is_file($site . '/assets/img/favicon.png'));
    $check('branding: text posing as the masthead PNG is refused, listed and not copied', ($rb['refused'] ?? 0) === 1
        && !is_file($site . '/assets/img/masthead.png') && str_contains(implode("\n", $rb['errors'] ?? []), 'header_logo_url'));

    echo "\nSTAGE 4 — the branding lists are Global Vibe's, no wider\n";
    $check('a PNG is accepted for the favicon', !empty(snapsmack_branding_admit($put('b/fav.png', $PNG), 'favicon_url')['ok']));
    $check('a JPEG is NOT accepted for the favicon (Global Vibe takes ico, png, svg only)', empty(snapsmack_branding_admit($put('b/fav.jpg', $JPEG), 'favicon_url')['ok']));
    $check('a WebP is accepted for the masthead logo', !empty(snapsmack_branding_admit($put('b/logo.webp', $WEBP), 'site_logo')['ok']));
    $evil = $put('b/evil.svg', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>');
    $check('an SVG carrying a script is refused outright, as Global Vibe refuses it', empty(snapsmack_branding_admit($evil, 'site_logo')['ok']));
    $onclick = $put('b/onclick.svg', '<svg xmlns="http://www.w3.org/2000/svg"><rect width="1" height="1" onclick="alert(1)"/></svg>');
    $check('and so is one carrying an event handler', empty(snapsmack_branding_admit($onclick, 'site_logo')['ok']));
    $check('a 20 MP JPEG is refused for the masthead logo', empty(snapsmack_branding_admit($put('b/big.jpg', $JPEG_20MP), 'site_logo')['ok']));

    echo "\nSTAGE 5 — every intake path calls the check BEFORE it stores or decodes\n";
    // Ordering in source, for the paths a CLI test cannot drive end to end
    // (is_uploaded_file() is false for anything not posted through PHP's own
    // upload handling). Codex verifies these through the real forms and API.
    $order = static function (string $file, string $first, string $then) use ($root): bool {
        $src = (string)file_get_contents($root . '/' . $file);
        $a = strpos($src, $first);
        $b = $a === false ? false : strpos($src, $then, $a);
        return $a !== false && $b !== false;
    };
    $check('snap_ingest_image: admit, then the extension from the content, then move_uploaded_file',
        $order('core/image-ingest.php', '$admit = snapsmack_image_admit($file[\'tmp_name\']);', '$file_ext = $admit[\'ext\'];')
        && $order('core/image-ingest.php', '$file_ext = $admit[\'ext\'];', 'move_uploaded_file($file[\'tmp_name\'], $target_path)'));
    $check('snap_ingest_image marks an admission refusal as refused, not a failure',
        str_contains((string)file_get_contents($root . '/core/image-ingest.php'), 'return [\'ok\' => false, \'error\' => $admit[\'error\'], \'refused\' => true];'));
    $check('the SMACKPRESS media API answers a refused image with 422, not 500 (Codex 13228)',
        str_contains((string)file_get_contents($root . '/core/smackpress-api.php'), 'smackpress_error(!empty($ingest[\'refused\']) ? 422 : 500,'));
    $check('photo editor save: admit the bytes, then imagecreatefromstring',
        $order('core/photo-editor-save.php', 'snapsmack_image_admit_bytes($bytes)', 'imagecreatefromstring($bytes)'));
    $check('multisite transfer: admit the fetched bytes and take their extension, then write',
        $order('core/multisite-api.php', 'snapsmack_image_admit_bytes((string)$img_binary)', '$img_ext = $img_admit[\'ext\'];')
        && $order('core/multisite-api.php', '$img_ext = $img_admit[\'ext\'];', 'file_put_contents($filepath, $img_binary)'));
    $check('Pixelfed media API: admit, then move_uploaded_file',
        $order('pixelfed-api.php', 'snapsmack_image_admit($_FILES[\'file\'][\'tmp_name\'])', "move_uploaded_file(\$_FILES['file']['tmp_name'],\$path)"));

    echo "\nSTAGE 6 — pages that store uploads themselves (PM 13292)\n";
    // Each pair: the admit call, then THAT page's own store call, in order.
    // A page that stored first and checked after would fail here.
    $pages = [
        ['smack-post-solo.php', '$_solo_admit = snapsmack_image_admit($_FILES[\'img_file\'][\'tmp_name\']);', 'move_uploaded_file($_FILES[\'img_file\'][\'tmp_name\'], $target_path)'],
        ['smack-edit-carousel.php', 'if (empty(snapsmack_image_admit($tmp_name)[\'ok\'])) continue;', 'if (!move_uploaded_file($tmp_name, $target_path)) continue;'],
        ['smack-post-gram.php', '$gram_admit = snapsmack_image_admit($tmp_name);', 'if (!move_uploaded_file($tmp_name, $target_path)) {'],
        ['smack-swap.php', '$swap_admit = snapsmack_image_admit($tmp);', 'getimagesize($tmp)'],
        ['smack-swap.php', '$swap_admit = snapsmack_image_admit($tmp);', 'move_uploaded_file($tmp, $new_path)'],
        ['smack-slicer.php', '$slice_admit = snapsmack_image_admit($tmp_name);', 'move_uploaded_file($tmp_name, $src_path)'],
        ['smack-media.php', '$media_admit = snapsmack_image_admit($_FILES[\'file\'][\'tmp_name\'] ?? \'\');', 'move_uploaded_file($_FILES[\'file\'][\'tmp_name\'], $target_file)'],
        ['smack-media.php', '$media_admit = snapsmack_image_admit($_FILES[\'file\'][\'tmp_name\'] ?? \'\');', 'move_uploaded_file($_FILES["file"]["tmp_name"], $target_file)'],
        ['core/flkrfckr-api.php', '$flkr_admit = snapsmack_image_admit($file[\'tmp_name\']);', 'move_uploaded_file($file[\'tmp_name\'], $dest_path)'],
        ['core/threeacross-api.php', '$uz_admit = snapsmack_image_admit($file[\'tmp_name\']);', 'move_uploaded_file($file[\'tmp_name\'], $dest_path)'],
        ['core/threeacross-api.php', '$thumb_admit = snapsmack_image_admit($file[\'tmp_name\']);', 'move_uploaded_file($file[\'tmp_name\'], $dest)'],
        ['core/threeacross-api.php', '$orig_admit = snapsmack_image_admit($_FILES[\'image\'][\'tmp_name\']);', 'move_uploaded_file($_FILES[\'image\'][\'tmp_name\'], $dest_dir'],
        ['core/smackthemup-api.php', '$stu_admit=snapsmack_image_admit($f[\'tmp_name\']);', 'move_uploaded_file($f[\'tmp_name\'],$dest)'],
    ];
    foreach ($pages as [$file, $admit, $store]) {
        $check("$file: the admit check comes before " . substr($store, 0, 48), $order($file, $admit, $store));
    }
    // Every move_uploaded_file in those files is now preceded by an admit
    // call somewhere above it (counted, so a new unguarded store is caught).
    foreach (array_unique(array_column($pages, 0)) as $file) {
        $src = (string)file_get_contents($root . '/' . $file);
        $stores = substr_count($src, 'move_uploaded_file(');
        $admits = substr_count($src, 'snapsmack_image_admit(');
        $check("$file: at least as many admit calls ($admits) as store calls ($stores)", $admits >= $stores && $stores > 0);
    }
} finally {
    $cleanup($tmp);
}

echo "\n{$checks} checks, " . count($fails) . " failed\n";
exit($fails ? 1 : 0);
// ===== SNAPSMACK EOF =====
