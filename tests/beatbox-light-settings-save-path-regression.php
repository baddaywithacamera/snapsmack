<?php
declare(strict_types=1);
/**
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 *
 * SS-2059 (Sean, 18 Dec 2026: the light show tuning he saved in Chrome was not there in
 * Brave). BEATBOX 0.1.19 gains one Customize field, Light Show Settings, whose line the
 * layout prints as data-bb-settings on the body; the music lights engine already reads it.
 * The whole path, as the site runs it:
 *   Skin Admin save (snapsmack_clamp_skin_option, then the scoped row it writes)
 *   -> a fresh read of snap_settings -> snapsmack_apply_skin_settings
 *   -> snapsmack_skin_presentation -> the real BEATBOX layout -> the body attribute.
 * The store here is sqlite; the fleet runs MySQL (ON DUPLICATE KEY UPDATE). The value is
 * stored as text either way.
 *
 * Run: php tests/beatbox-light-settings-save-path-regression.php
 */

$root = dirname(__DIR__);
chdir($root);
require_once $root . '/core/trusted-html.php';
require_once $root . '/core/skin-render-helpers.php';
require_once $root . '/core/skin-view-contract.php';
require_once $root . '/core/asset-registry.php';
require_once $root . '/core/skin-presentation.php';
require_once $root . '/core/skin-settings.php';
if (!defined('SNAPSMACK_SKIN_RENDER')) define('SNAPSMACK_SKIN_RENDER', true);
if (!defined('BASE_URL')) define('BASE_URL', 'https://example.test/');

$failures = [];
function bls_check(bool $ok, string $message, $got = null): void
{
    global $failures;
    echo ($ok ? 'PASS ' : 'FAIL ') . $message . ($ok ? '' : ' ' . json_encode($got)) . PHP_EOL;
    if (!$ok) $failures[] = $message;
}

$manifest = json_decode((string)file_get_contents($root . '/skins/beatbox/manifest.json'), true);
$option = $manifest['options']['bb_light_settings'] ?? [];
bls_check(($option['type'] ?? '') === 'textarea' && ($option['section'] ?? '') === 'LIGHT SHOW'
    && ($option['default'] ?? null) === '' && !isset($option['selector']) && !isset($option['property']),
    'Light Show Settings is a LIGHT SHOW text box, blank by default, that writes no CSS', $option);
bls_check(stripos((string)($option['hint'] ?? ''), 'blank') !== false
    && stripos((string)($option['hint'] ?? ''), 'cannot be read') !== false,
    'its hint says what blank means and what happens to a line that cannot be read', $option['hint'] ?? '');

/** Save the way smack-skin.php does, read back fresh, and render the real BEATBOX layout. */
function bls_round_trip(string $saved): array
{
    global $root;
    $pdo = new PDO('sqlite::memory:');
    $pdo->exec('CREATE TABLE snap_settings (setting_key TEXT PRIMARY KEY, setting_val TEXT)');
    $value = snapsmack_clamp_skin_option('beatbox', 'bb_light_settings', $saved);
    $pdo->prepare('INSERT OR REPLACE INTO snap_settings (setting_key, setting_val) VALUES (?, ?)')
        ->execute(['beatbox__bb_light_settings', $value]);
    $settings = $pdo->query('SELECT setting_key, setting_val FROM snap_settings')->fetchAll(PDO::FETCH_KEY_PAIR);
    snapsmack_apply_skin_settings($settings, 'beatbox');
    $presentation = snapsmack_skin_presentation($settings, 'beatbox');
    $view = snapsmack_build_skin_view([
        'kind' => 'blogroll', 'status' => 200, 'page_title' => 'Blogroll',
        'blogroll_groups' => [], 'navigation' => [], 'items' => [],
    ], [
        'site_name' => 'all in the wrist', 'language' => 'en', 'direction' => 'ltr',
        'skin_style_url' => '/skins/beatbox/style.css', 'base_style_url' => '/assets/css/public-base.css',
        'skin_variant_url' => '', 'registered_assets' => [], 'owner_custom_code' => '', 'search_dock' => [],
        'skin_slug' => 'beatbox', 'skin_canvas_width_option' => '',
        'skin_presentation' => $presentation,
        'footer' => ['site_name' => 'all in the wrist', 'site_url' => 'https://example.test/',
            'slots' => [['kind' => 'copyright', 'year' => '2026', 'site_name' => 'all in the wrist']]],
    ]);
    ob_start();
    @snapsmack_render_strict_skin_template($root . '/skins/beatbox', 'layout.php', $view);
    $html = (string)ob_get_clean();
    preg_match('/<body\b[^>]*>/', $html, $body);
    $tag = $body[0] ?? '';
    preg_match('/\sdata-bb-settings="([^"]*)"/', $tag, $attr);
    return ['stored' => $settings['bb_light_settings'] ?? null, 'prepared' => $presentation['options']['bb_light_settings'] ?? null,
        'body' => $tag, 'attr' => isset($attr[1]) ? html_entity_decode($attr[1], ENT_QUOTES | ENT_HTML5, 'UTF-8') : null];
}

$line = '{"mode":"disco","imgcount":10,"gap":100,"boost":160,"safe":"off"}';
$got = bls_round_trip($line);
bls_check($got['stored'] === $line, 'the saved line comes back unchanged from a fresh read', $got['stored']);
bls_check($got['prepared'] === $line, 'the prepared view carries the line unchanged', $got['prepared']);
bls_check($got['attr'] === $line, 'the rendered body carries it as data-bb-settings, exactly', $got['body']);
bls_check(str_contains($got['body'], ' data-music') && !str_contains($got['body'], '"mode"'),
    'the attribute is on the music body and its quotes are escaped', $got['body']);

$blank = bls_round_trip('');
bls_check($blank['attr'] === '', 'blank prints an empty attribute, so the built-in settings are used', $blank['body']);

$hostile = '"><script>alert(1)</script>{"rest":40}';
$bad = bls_round_trip($hostile);
bls_check($bad['attr'] === $hostile && !str_contains($bad['body'], '<script'),
    'markup in the box stays text inside the attribute and never becomes a tag', $bad['body']);

if ($failures !== []) {
    fwrite(STDERR, count($failures) . " BEATBOX light settings save-path checks failed.\n");
    exit(1);
}
echo "BEATBOX light settings save path: PASS\n";
// ===== SNAPSMACK EOF =====
