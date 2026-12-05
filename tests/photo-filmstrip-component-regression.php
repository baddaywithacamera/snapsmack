<?php
declare(strict_types=1);

// SNAPSMACK_EOF_HEADER
// Last non-empty line must be: // ===== SNAPSMACK EOF =====

/**
 * SS-1804: the shared photo-filmstrip component prints HIP TO BE SQUARE
 * 1.3.3's filmstrip (layout.php at the parent of f6c63fab7) from the rows the
 * runtime already prepares as response.filmstrip.
 *
 * Codex 13155: with the filmstrip switch on, HTBS marks has-filmstrip and
 * hides navigation but prints no strip at all. The skin's placement of this
 * component is separate skin work; this proves the shared piece.
 */

$root = dirname(__DIR__);
if (!defined('BASE_URL')) define('BASE_URL', '/');
require_once $root . '/core/trusted-html.php';
require_once $root . '/core/skin-render-helpers.php';

$fail = 0;
$check = static function (bool $ok, string $what) use (&$fail): void {
    echo ($ok ? 'PASS ' : 'FAIL ') . $what . "\n";
    if (!$ok) $fail++;
};

$rows = [
    ['id' => 3, 'img_slug' => 'harbour', 'img_file' => 'img_uploads/2026/12/harbour.jpg', 'img_thumb_square' => 'img_uploads/2026/12/thumbs/sq_harbour.jpg', 'img_title' => 'Harbour & "Fog"'],
    ['id' => 7, 'img_slug' => 'pier', 'img_file' => 'img_uploads/2026/12/pier.jpg', 'img_thumb_square' => '', 'img_title' => 'Pier'],
    ['id' => 9, 'img_slug' => 'blank', 'img_file' => '', 'img_thumb_square' => '', 'img_title' => 'No file'],
];
$html = (string)snap_render_component('photo-filmstrip', ['items' => $rows, 'active_id' => 7]);

$dom = new DOMDocument();
@$dom->loadHTML('<?xml encoding="utf-8"?><body>' . $html . '</body>');
$xp = new DOMXPath($dom);
$strip = $xp->query('//div[@class="htbs-filmstrip"]');
$links = $xp->query('//div[@class="htbs-filmstrip"]/a');
$check($strip->length === 1 && $links->length === 3, 'one .htbs-filmstrip with one link per photo, as 1.3.3 printed');

$a = [];
foreach ($links as $link) {
    $img = $link->getElementsByTagName('img')->item(0);
    $a[] = ['href' => $link->getAttribute('href'), 'class' => $link->getAttribute('class'), 'title' => $link->getAttribute('title'),
        'src' => $img ? $img->getAttribute('src') : null, 'alt' => $img ? $img->getAttribute('alt') : null,
        'loading' => $img ? $img->getAttribute('loading') : null];
}
$check($a[0]['class'] === 'htbs-filmstrip-item' && $a[1]['class'] === 'htbs-filmstrip-item active' && $a[2]['class'] === 'htbs-filmstrip-item',
    'each link is .htbs-filmstrip-item and the current photo also carries .active');
$check($a[0]['src'] === 'img_uploads/2026/12/thumbs/sq_harbour.jpg', '1.3.3 thumbnail rule: the square thumb when there is one');
$check($a[1]['src'] === 'img_uploads/2026/12/thumbs/t_pier.jpg', '1.3.3 thumbnail rule: otherwise thumbs/t_<file> beside the original');
$check($a[2]['src'] === '', '1.3.3 thumbnail rule: no file, no thumbnail');
$check($a[0]['title'] === 'Harbour & "Fog"' && $a[0]['alt'] === 'Harbour & "Fog"' && str_contains($html, 'Harbour &amp; &quot;Fog&quot;'),
    'the title is the link title and the image alt, escaped');
$check(count(array_filter($a, static fn($r) => $r['loading'] === 'lazy')) === 3, 'every thumbnail loads lazily, as before');
$check(str_ends_with($a[0]['href'], 'harbour') && str_ends_with($a[1]['href'], 'pier'), 'each links to its photo by slug');

$check((string)snap_render_component('photo-filmstrip', ['items' => [], 'active_id' => 7]) === '',
    'switched off (no rows from snapsmack_filmstrip_for) it prints nothing');
$check((string)snap_render_component('photo-filmstrip', []) === '', 'and with no data at all it prints nothing');
$check(!str_contains((string)snap_render_component('photo-filmstrip', ['items' => $rows]), ' active"'),
    'with no current photo, nothing is marked active');

// The runtime's rows are the 1.3.3 query, and the switch is the 1.3.3 switch.
$repo = (string)file_get_contents($root . '/core/public-repository.php');
$check((bool)preg_match("/function filmstripPhotographs\(int \\\$limit = 50\).*?img_status='published' AND i\.img_date <= NOW\(\).*?ORDER BY i\.sort_order ASC,i\.id DESC/s", $repo),
    'the prepared rows are 1.3.3\'s: published, dated, sort_order then id, 50');
$ctl = (string)file_get_contents($root . '/core/public-controller.php');
$check(str_contains($ctl, "(string)(\$settings['htbs_show_filmstrip'] ?? '1') !== '0'"),
    'and they honour htbs_show_filmstrip, default on, as 1.3.3 did');

echo "\n";
if ($fail) { echo "FAILED ({$fail})\n"; exit(1); }
echo "ALL PASS\n";

// ===== SNAPSMACK EOF =====
