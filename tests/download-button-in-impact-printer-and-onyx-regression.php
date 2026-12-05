<?php
declare(strict_types=1);

// SNAPSMACK_EOF_HEADER
// Last non-empty line must be: // ===== SNAPSMACK EOF =====

/**
 * SS-1059: IMPACT PRINTER and ONYX print the photo download button again.
 *
 * Both skins hand their whole page to a CMS component (impact-printer-page,
 * onyx-page), so the button's slot lives in core, not in the skin layout
 * (Codex 13187, PM 13189). The pre-strict layouts (skins/impact-printer and
 * skins/onyx layout.php at the parent of 592f1ae4) printed it inside the photo
 * wrapper, after the photograph: .ip-photo-wrap after the ASCII frame, and
 * .pfd-photo-wrap after the image. Rendered here through the real components.
 */

$root = dirname(__DIR__);
if (!defined('BASE_URL')) define('BASE_URL', '/');
if (!defined('SNAPSMACK_VERSION_SHORT')) define('SNAPSMACK_VERSION_SHORT', '0.7');
if (!defined('SNAPSMACK_SKIN_RENDER')) define('SNAPSMACK_SKIN_RENDER', true);
require_once $root . '/core/trusted-html.php';
require_once $root . '/core/skin-manifest.php';
require_once $root . '/core/skin-render-helpers.php';
require_once $root . '/core/skin-view-contract.php';

$fail = 0;
$check = static function (bool $ok, string $what) use (&$fail): void {
    echo ($ok ? 'PASS ' : 'FAIL ') . $what . "\n";
    if (!$ok) $fail++;
};
$view = static function (bool $withLink): array {
    $item = ['id' => 4, 'img_file' => 'img_uploads/harbour.jpg', 'img_title' => 'Harbour', 'img_alt' => 'Harbour'];
    if ($withLink) $item['download_link'] = ['url' => '/download.php?id=4&t=abc', 'external' => false];
    return ['site' => ['base_url' => '/', 'site_name' => 'S', 'language' => 'en', 'direction' => 'ltr',
            'skin_style_url' => '/skins/x/style.css', 'skin_presentation' => ['options' => []]],
        'response' => ['kind' => 'photo', 'item' => $item, 'previous' => [], 'next' => [], 'first' => [], 'last' => [], 'comments' => []]];
};
$inWrap = static function (string $html, string $wrapClass): array {
    $dom = new DOMDocument();
    @$dom->loadHTML('<?xml encoding="utf-8"?><body>' . $html . '</body>');
    $xp = new DOMXPath($dom);
    $btn = $xp->query('//div[contains(concat(" ", normalize-space(@class), " "), " ' . $wrapClass . ' ")]//a[contains(@class,"snap-download-btn")]');
    $all = $xp->query('//a[contains(@class,"snap-download-btn")]');
    $img = $xp->query('//div[contains(concat(" ", normalize-space(@class), " "), " ' . $wrapClass . ' ")]//img');
    $after = false;
    if ($btn->length === 1 && $img->length >= 1) {
        $pos = strpos($html, 'snap-download-btn');
        $imgPos = strpos($html, '<img');
        $after = $pos !== false && $imgPos !== false && $pos > $imgPos;
    }
    return ['inside' => $btn->length, 'total' => $all->length, 'after_photo' => $after,
        'href' => $btn->length ? $btn->item(0)->getAttribute('href') : null];
};

foreach ([['impact-printer-page', 'ip-photo-wrap', 'IMPACT PRINTER'], ['onyx-page', 'pfd-photo-wrap', 'ONYX']] as [$component, $wrap, $label]) {
    $with = $inWrap((string)snap_render_component($component, $view(true)), $wrap);
    $check($with['inside'] === 1 && $with['total'] === 1, "THE FAULT, {$label}: one download button, inside .{$wrap}");
    $check($with['after_photo'] === true, "{$label}: after the photograph, as the pre-strict layout placed it");
    $check($with['href'] === '/download.php?id=4&t=abc', "{$label}: linking to the link the runtime prepared");
    $without = $inWrap((string)snap_render_component($component, $view(false)), $wrap);
    $check($without['total'] === 0, "{$label}: no prepared link (downloads off), no button");
}

echo "\n";
if ($fail) { echo "FAILED ({$fail})\n"; exit(1); }
echo "ALL PASS\n";

// ===== SNAPSMACK EOF =====
