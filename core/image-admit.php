<?php
/**
 * SNAPSMACK - image admission check (SS-1151 server backstop, SS-1805, SS-1806)
 *
 * ONE check, run on a file BEFORE it is stored, restored or decoded. A file is
 * admitted only when all of these hold, reading headers only (nothing decoded):
 *
 *   (a) its CONTENT is image/jpeg, image/png, image/webp or image/gif, the
 *       four raster types SNAPSMACK has always accepted. Read from the file's
 *       own signature bytes, so it works on a host without the fileinfo
 *       extension; where fileinfo IS loaded, it must agree as well;
 *   (b) getimagesize() reads it, agrees on the type, and width and height are
 *       both above zero;
 *   (c) width x height is at most SNAPSMACK_MAX_DECODE_PIXELS (16 MP, from
 *       core/image-limits.php, the same number the browser scale-down reads).
 *
 * Before this, snap_ingest_image() stored a file on the strength of its client
 * file name alone and looked at the bytes afterwards (SS-1805); recovery copied
 * files back with no check at all (SS-1806); and nothing stopped a huge image
 * from being handed to GD (SS-1151). Pages offer a scale-down in the browser;
 * this is what stops anything that skips the page (API clients, scripts,
 * restored archives).
 *
 * Returns ['ok'=>true, 'mime', 'ext', 'w', 'h'] or ['ok'=>false, 'error'].
 *
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 */

require_once __DIR__ . '/image-limits.php';

/** Content type => stored extension. The extension always comes from here. */
function snapsmack_image_admit_types(): array
{
    return [
        'image/jpeg' => 'jpg',
        'image/png'  => 'png',
        'image/webp' => 'webp',
        'image/gif'  => 'gif',
    ];
}

/**
 * Content type from the file's leading bytes, or '' when it is none of the
 * types named. Covers the four raster types plus the two extra branding
 * types (ICO, SVG). Does not depend on the fileinfo extension.
 */
function snapsmack_image_sniff_mime(string $head): string
{
    if (strncmp($head, "\xFF\xD8\xFF", 3) === 0) return 'image/jpeg';
    if (strncmp($head, "\x89PNG\r\n\x1A\n", 8) === 0) return 'image/png';
    if (strncmp($head, 'GIF87a', 6) === 0 || strncmp($head, 'GIF89a', 6) === 0) return 'image/gif';
    if (strncmp($head, 'RIFF', 4) === 0 && substr($head, 8, 4) === 'WEBP') return 'image/webp';
    if (strncmp($head, "\x00\x00\x01\x00", 4) === 0) return 'image/vnd.microsoft.icon';
    if (preg_match('/^\s*(<\?xml[^>]*>\s*)?(<!--.*?-->\s*)*<svg[\s>]/is', $head)) return 'image/svg+xml';
    return '';
}

/**
 * The content type, by signature; where fileinfo is loaded it must name the
 * same type (the two ICO spellings count as one), or the answer is ''.
 */
function snapsmack_image_content_mime(string $head, ?string $finfo_mime): string
{
    $sniffed = snapsmack_image_sniff_mime($head);
    if ($sniffed === '' || $finfo_mime === null) return $sniffed;
    $f = strtolower($finfo_mime);
    if ($f === 'image/x-icon') $f = 'image/vnd.microsoft.icon';
    if ($sniffed === 'image/svg+xml' && in_array($f, ['image/svg', 'text/xml', 'application/xml', 'text/plain', 'text/html'], true)) {
        return $sniffed;   // fileinfo's SVG answer varies by libmagic version
    }
    return $f === $sniffed ? $sniffed : '';
}

/** Plain-words refusal for an image over the pixel ceiling. */
function snapsmack_image_too_big_message(int $w, int $h): string
{
    $mp = number_format(($w * $h) / 1000000, 1);
    return 'Image is ' . $w . "\u{00D7}" . $h . ' (' . $mp . ' MP). SNAPSMACK accepts display images up to '
        . (int)round(SNAPSMACK_MAX_DECODE_PIXELS / 1000000) . ' MP; scale it to '
        . (int)SNAPSMACK_DISPLAY_MAX_EDGE . ' px on the long side before uploading.';
}

/**
 * (c) alone: the pixel ceiling, from the header. For decoders handed a file
 * that was already admitted or put on disk by other means. A file whose size
 * cannot be read is refused; the caller must not decode it.
 */
function snapsmack_image_pixels_ok(string $path, ?string &$error = null): bool
{
    $info = @getimagesize($path);
    if (!is_array($info) || (int)($info[0] ?? 0) <= 0 || (int)($info[1] ?? 0) <= 0) {
        $error = 'The image size could not be read, so it was not opened.';
        return false;
    }
    $w = (int)$info[0];
    $h = (int)$info[1];
    if ($w * $h > SNAPSMACK_MAX_DECODE_PIXELS) {
        $error = snapsmack_image_too_big_message($w, $h);
        return false;
    }
    return true;
}

/** The (b)+(c) half, shared by the path and bytes forms. */
function snapsmack_image_admit_from(string $content_mime, $info): array
{
    $types = snapsmack_image_admit_types();
    $not_image = 'This file is not a JPEG, PNG, WebP or GIF image.';
    if (!isset($types[$content_mime])) {
        return ['ok' => false, 'error' => $not_image];
    }
    if (!is_array($info) || (int)($info[0] ?? 0) <= 0 || (int)($info[1] ?? 0) <= 0
        || strtolower((string)($info['mime'] ?? '')) !== $content_mime) {
        return ['ok' => false, 'error' => $not_image];
    }
    $w = (int)$info[0];
    $h = (int)$info[1];
    if ($w * $h > SNAPSMACK_MAX_DECODE_PIXELS) {
        return ['ok' => false, 'error' => snapsmack_image_too_big_message($w, $h)];
    }
    return ['ok' => true, 'mime' => $content_mime, 'ext' => $types[$content_mime], 'w' => $w, 'h' => $h];
}

function snapsmack_image_admit(string $path): array
{
    if (!is_file($path) || !is_readable($path)) {
        return ['ok' => false, 'error' => 'The file could not be read.'];
    }
    $fm = null;
    if (class_exists('finfo')) {
        $fi = new finfo(FILEINFO_MIME_TYPE);
        $fm = (string)$fi->file($path);
    }
    $head = (string)@file_get_contents($path, false, null, 0, 512);
    return snapsmack_image_admit_from(snapsmack_image_content_mime($head, $fm), @getimagesize($path));
}

function snapsmack_image_admit_bytes(string $bytes): array
{
    if ($bytes === '') {
        return ['ok' => false, 'error' => 'The file is empty.'];
    }
    $fm = null;
    if (class_exists('finfo')) {
        $fi = new finfo(FILEINFO_MIME_TYPE);
        $fm = (string)$fi->buffer($bytes);
    }
    return snapsmack_image_admit_from(snapsmack_image_content_mime(substr($bytes, 0, 512), $fm), @getimagesizefromstring($bytes));
}
/**
 * Branding files (SS-1806): exactly the lists Global Vibe accepts on upload
 * (smack-globalvibe.php), chosen by the setting the file belongs to.
 *   favicon_url                ico, png, svg
 *   header_logo_url, site_logo jpg, jpeg, png, gif, svg, webp
 * Both the extension and the content type must be on the list. An SVG
 * goes through snapsmack_sanitize_branding_svg() and its sanitised text is
 * returned in 'svg' for the caller to write; a raster file must pass the
 * 16 MP ceiling. Returns ['ok'=>true,'svg'=>?string] or ['ok'=>false,'error'].
 */
function snapsmack_branding_admit(string $path, string $setting_key): array
{
    if ($setting_key === 'favicon_url') {
        $exts  = ['ico', 'png', 'svg'];
        $mimes = ['image/x-icon', 'image/vnd.microsoft.icon', 'image/png', 'image/svg+xml'];
    } else {
        $exts  = ['jpg', 'jpeg', 'png', 'gif', 'svg', 'webp'];
        $mimes = ['image/jpeg', 'image/png', 'image/gif', 'image/svg+xml', 'image/webp'];
    }
    if (!is_file($path) || !is_readable($path)) {
        return ['ok' => false, 'error' => 'The file could not be read.'];
    }
    $ext  = strtolower(pathinfo($path, PATHINFO_EXTENSION));
    $fm = null;
    if (class_exists('finfo')) {
        $fi = new finfo(FILEINFO_MIME_TYPE);
        $fm = (string)$fi->file($path);
    }
    $mime = snapsmack_image_content_mime((string)@file_get_contents($path, false, null, 0, 512), $fm);
    if (!in_array($ext, $exts, true) || !in_array($mime, $mimes, true)) {
        return ['ok' => false, 'error' => 'This file is not a type accepted for this branding setting (' . implode(', ', $exts) . ').'];
    }
    if ($ext === 'svg' || $mime === 'image/svg+xml') {
        require_once __DIR__ . '/svg-sanitizer.php';
        $err = null;
        $clean = snapsmack_sanitize_branding_svg($path, $err);
        if ($clean === null) {
            return ['ok' => false, 'error' => 'SVG refused: ' . (string)$err];
        }
        return ['ok' => true, 'svg' => $clean];
    }
    if ($ext !== 'ico') {
        $err = null;
        if (!snapsmack_image_pixels_ok($path, $err)) {
            return ['ok' => false, 'error' => (string)$err];
        }
    }
    return ['ok' => true, 'svg' => null];
}
// ===== SNAPSMACK EOF =====
