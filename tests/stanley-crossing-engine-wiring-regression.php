<?php
/**
 * STANLEY crossing-engine wiring regression.
 *
 * The Other Side engine (assets/js/ss-engine-crossover.js) arms only when it
 * finds #stanley-page[data-stanley-variant]; it reads page.dataset.stanleyVariant
 * and page.dataset.stanleyTest. core/public-skin-presentation.php already
 * computes 'variant' and 'test_marker' for stanley, but skins/stanley/layout.php
 * printed neither onto #stanley-page, so the selector never matched and the
 * engine early-returned on every live page -- the crossing was dead fleet-wide.
 *
 * This asserts layout.php emits data-stanley-variant and data-stanley-test on
 * #stanley-page carrying exactly those prepared values, and that the engine's
 * documented selector/datasets still match what the layout prints.
 */
// SNAPSMACK_EOF_HEADER
// Last non-empty line must be: // ===== SNAPSMACK EOF =====

declare(strict_types=1);

define('SNAPSMACK_SKIN_RENDER', true);
require __DIR__ . '/../core/skin-render-helpers.php';
require __DIR__ . '/../core/skin-view-model.php';

$pass = 0;
$fail = 0;
$check = function (bool $cond, string $label) use (&$pass, &$fail): void {
    if ($cond) {
        echo "  ok    {$label}\n";
        $pass++;
    } else {
        echo "  FAIL  {$label}\n";
        $fail++;
    }
};

$render = function (string $variant, string $testMarker): string {
    $view = [
        'site' => [
            'language'          => 'en',
            'direction'         => 'ltr',
            'site_name'         => 'Test Site',
            'tagline'           => 'Test Tagline',
            'base_style_url'    => '',
            'skin_style_url'    => '/skins/stanley/style.css',
            'skin_custom_style' => '',
            'skin_variant_url'  => '',
            'skin_presentation' => [
                'options'     => ['show_sidebar' => '1', 'show_header' => '1'],
                'header_media' => [],
                'stanley'     => [
                    'reality_test'            => false,
                    'variant'                 => $variant,
                    'test_marker'             => $testMarker,
                    'reality_class'           => str_starts_with($variant, 'other-') ? ' stanley-other-side-active' : '',
                    'other_side_stylesheet_url' => '/skins/stanley/other-side.css',
                ],
            ],
            'footer'            => snapsmack_prepare_public_footer(
                ['active_skin_variant' => $variant], load_skin_manifest('stanley')
            ),
            'registered_assets' => ['scripts' => [], 'styles' => []],
        ],
        'response' => [
            'kind'             => 'single',
            'page_title'       => 'Test Post',
            'navigation'       => [],
            'post'             => ['title' => 'Test Post', 'created_at' => '2026-12-01'],
            'rendered_content' => '<p>Body copy.</p>',
            'comments_enabled' => false,
            'comments'         => [],
        ],
    ];
    ob_start();
    require __DIR__ . '/../skins/stanley/layout.php';
    return (string)ob_get_clean();
};

/** Return the opening <div id="stanley-page" ...> tag from rendered markup. */
$pageTag = function (string $html): string {
    return preg_match('/<div id="stanley-page"[^>]*>/', $html, $m) ? $m[0] : '';
};

// retro-flicker, test off
$retro = $render('retro-flicker', '0');
$retroTag = $pageTag($retro);
$check($retroTag !== '', 'retro-flicker: #stanley-page tag is emitted');
$check(strpos($retroTag, 'data-stanley-variant="retro-flicker"') !== false,
    'retro-flicker: #stanley-page carries data-stanley-variant="retro-flicker"');
$check(strpos($retroTag, 'data-stanley-test="0"') !== false,
    'retro-flicker: #stanley-page carries data-stanley-test="0"');

// other-flicker, test on
$other = $render('other-flicker', '1');
$otherTag = $pageTag($other);
$check(str_contains($retro, 'THEME: <span data-stanley-theme-credit>STANLEY</span>'),
    'the classic start credits STANLEY');
$check(str_contains($other, 'THEME: <span data-stanley-theme-credit>STANLEY 2024</span>'),
    'the Other Side start credits STANLEY 2024 even before JavaScript runs');
$check(strpos($otherTag, 'data-stanley-variant="other-flicker"') !== false,
    'other-flicker: #stanley-page carries data-stanley-variant="other-flicker"');
$check(strpos($otherTag, 'data-stanley-test="1"') !== false,
    'other-flicker: #stanley-page carries data-stanley-test="1" when test_marker is 1');

// The attributes must sit on the SAME element the engine selects, so the
// engine's #stanley-page[data-stanley-variant] query matches.
$check(preg_match('/<div id="stanley-page"[^>]*\bdata-stanley-variant="[^"]+"/', $retro) === 1,
    'data-stanley-variant is on the #stanley-page element itself');

// Tie the markup to the engine's documented contract (execute the contract,
// don't just assert the markup's shape).
$engine = (string)file_get_contents(__DIR__ . '/../assets/js/ss-engine-crossover.js');
$check(strpos($engine, '#stanley-page[data-stanley-variant]') !== false,
    'engine still selects #stanley-page[data-stanley-variant]');
$check(strpos($engine, 'dataset.stanleyVariant') !== false
    && strpos($engine, 'dataset.stanleyTest') !== false,
    'engine still reads dataset.stanleyVariant and dataset.stanleyTest');

if ($fail > 0) {
    echo "STANLEY crossing-engine wiring regression: FAIL ({$fail}).\n";
    exit(1);
}
echo "STANLEY crossing-engine wiring regression: PASS ({$pass} checks).\n";

// ===== SNAPSMACK EOF =====
