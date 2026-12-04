<?php
declare(strict_types=1);

/** SNAPSMACK_EOF_HEADER: last non-empty line must be the SNAPSMACK EOF marker. */

require_once __DIR__ . '/../core/skin-pages.php';
require_once __DIR__ . '/../core/skin-view-contract.php';
require_once __DIR__ . '/../core/skin-render-helpers.php';
require_once __DIR__ . '/../core/skin-security-policy.php';

define('BASE_URL', 'https://example.test/');
$skin = dirname(__DIR__) . '/skins/stanley';
$manifest = json_decode(file_get_contents($skin . '/manifest.json'), true, flags: JSON_THROW_ON_ERROR);
$template = snapsmack_skin_page_template($manifest, 'tp-admin');
$assets = snapsmack_skin_page_assets($manifest, 'tp-admin');
$check = static function (bool $ok, string $label): void {
    if (!$ok) throw new RuntimeException($label);
    echo "PASS $label\n";
};

$check($template === 'turdpress.php', 'STANLEY owns the TURDPRESS page');
$check(snapsmack_skin_policy_scan_template_v2($skin . '/' . $template, $template) === [], 'The template meets the strict skin policy');

$render = static function (array $settings) use ($manifest, $skin, $template, $assets): DOMXPath {
    $view = snapsmack_build_skin_view([
        'status' => 200,
        'kind' => 'skin_page',
        'slug' => 'tp-admin',
        'skin_page' => [
            'slug' => 'tp-admin',
            'asset_base' => BASE_URL . 'skins/stanley/',
            'lines' => snapsmack_skin_page_lines($manifest, $settings),
        ],
    ], [
        'site_name' => 'Fixture',
        'base_url' => BASE_URL,
        'skin_slug' => 'stanley',
        'registered_assets' => $assets,
    ]);
    ob_start();
    $ok = snapsmack_render_strict_skin_template($skin, $template, $view);
    $html = ob_get_clean();
    if (!$ok) throw new RuntimeException('Strict skin render failed.');
    $doc = new DOMDocument();
    $doc->loadHTML($html, LIBXML_NOERROR | LIBXML_NOWARNING);
    return new DOMXPath($doc);
};

$default = $render([]);
$check($default->query('//form | //input[@name]')->length === 0, 'The parody fields cannot submit any data');
$check($default->query('//button[@type="button" and @data-ss-next-item="turdpress-jokes"]')->length === 1,
    'One native button controls the joke rotation');
$check($default->query('//p[@role="alert" and @hidden and @data-ss-next-item-out="turdpress-jokes"]')->length === 1,
    'The output is initially hidden and announces each joke');
$check($default->query('//script')->length === 1
    && parse_url($default->evaluate('string(//script/@src)'), PHP_URL_PATH) === '/assets/js/ss-engine-next-item.js',
    'The page loads only the shared next-item engine');
$check($default->evaluate('string(//link[@rel="stylesheet"]/@href)') === BASE_URL . 'skins/stanley/turdpress.css'
    && $default->evaluate('string(//img/@src)') === BASE_URL . 'skins/stanley/tp-logo.png',
    'The stylesheet and logo are served from STANLEY');

$jokes = static fn(DOMXPath $page): array => array_map(
    static fn(DOMNode $item): string => $item->textContent,
    iterator_to_array($page->query('//ol[@hidden and @data-ss-next-item-list="turdpress-jokes"]/li'))
);
$builtIn = $jokes($default);
// Captured from the previous live implementation's first complete rotation.
$check(count($builtIn) === 20
    && hash('sha256', implode("\n", $builtIn)) === 'ed2022beff9e23389dbf7ce057e0912f251b56ee6ec4aa2b88aaa3ae7972d3ea',
    'All twenty original jokes retain their original wording and order');
$owner = $render(['tp_jokes' => "One\n\n <b>Two</b> & friends\nThree"]);
$check($jokes($owner) === ['One', '<b>Two</b> & friends', 'Three']
    && $owner->query('//ol/li/b')->length === 0,
    'Only owner lines are used when set, escaped as text and kept in order');
$check($jokes($render(['tp_jokes' => " \r\n "])) === $builtIn, 'Clearing the setting restores the built-ins');

// ===== SNAPSMACK EOF =====
