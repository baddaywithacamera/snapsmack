<?php
declare(strict_types=1);
require_once __DIR__ . '/trusted-html.php';

final class SnapOwnerCode
{
    private function __construct(private string $value) {}
    private function __clone(): void {}
    public function __serialize(): array { throw new LogicException('Owner code cannot be serialized.'); }
    public function __unserialize(array $data): void { throw new LogicException('Owner code cannot be reconstructed.'); }
    public function __wakeup(): void { throw new LogicException('Owner code cannot be reconstructed.'); }
    public static function __set_state(array $properties): self { throw new LogicException('Owner code cannot be exported.'); }
    public static function __snapsmackCmsOnly(string $value): self { return new self($value); }
    public function __toString(): string { return $this->value; }
}

function snapsmack_owner_custom_code_enabled(array $settings): bool
{
    return ($settings['owner_custom_code_enabled']??'0')==='1';
}

function snapsmack_owner_custom_head(array $settings): string
{
    if(!snapsmack_owner_custom_code_enabled($settings))return '';
    $path=dirname(__DIR__).'/data/custom-head.html';
    if(is_file($path)){ $value=file_get_contents($path); return is_string($value)?$value:''; }
    return (string)($settings['custom_head_scripts']??'');
}

function snapsmack_owner_custom_code(array $settings): SnapOwnerCode
{
    return SnapOwnerCode::__snapsmackCmsOnly(snapsmack_owner_custom_head($settings));
}

/**
 * Return the CMS-compiled public skin CSS as an opaque render token.
 *
 * Strict skins never receive the settings array and cannot manufacture this
 * value. Escaping every literal "<" prevents a saved CSS value from closing
 * the style element and becoming executable markup.
 */
function snapsmack_skin_custom_style(array $settings): SnapTrustedHtml
{
    $css = str_replace("\0", '', (string)($settings['custom_css_public'] ?? ''));
    // The SKIN block is a generated cache from the legacy renderer.  It is
    // global, so after a skin switch it can contain another skin's selectors
    // and variables (for example PHOTOGRAM CSS on THE GRID).  Schema-v2 skins
    // receive their current, skin-scoped settings through the bounded
    // presentation model; never replay this stale cache into them.  Preserve
    // any owner-authored CSS outside the generated block.
    $css = (string)preg_replace('/\/\* SKIN_START \*\/.*?\/\* SKIN_END \*\//s', '', $css);
    if (trim($css) === '') return SnapTrustedHtml::__snapsmackCmsOnly('');
    $css = str_replace('<', '\\3C ', $css);
    return SnapTrustedHtml::__snapsmackCmsOnly('<style id="snapsmack-dynamic-css">' . $css . '</style>');
}

/**
 * The two Google font hosts, and only those two.
 *
 * The owner's font pickers offer 99 families from Google's catalogue, and the
 * owner's decision is that those load FROM Google: "i wanted them to be pulled
 * down from google and not hosted by me... the asset repository was only
 * intended for the handful not available from Google" (29 October).
 *
 * 79233b91 restored the stylesheet link and the page still showed nothing,
 * because this policy said style-src 'self' and font-src 'self' data:. The
 * browser refused the request and loaded zero faces. Codex caught it with a
 * real browser against the real header, which is the only thing that can catch
 * it -- the markup was correct and every source-reading test passed.
 *
 * Named hosts, not a wildcard: the stylesheet comes from fonts.googleapis.com
 * and the face files from fonts.gstatic.com. Nothing else is added, and
 * script-src, connect-src and the rest are untouched.
 */
const SNAPSMACK_FONT_STYLE_HOST = 'https://fonts.googleapis.com';
const SNAPSMACK_FONT_FILE_HOST  = 'https://fonts.gstatic.com';

function snapsmack_public_csp(bool $ownerCustomCode=false): string
{
    $script=$ownerCustomCode?"'self' 'unsafe-inline' https:":"'self'";
    $connect=$ownerCustomCode?"'self' https:":"'self'";
    $style="'self' 'unsafe-inline' " . SNAPSMACK_FONT_STYLE_HOST;
    $font="'self' data: " . SNAPSMACK_FONT_FILE_HOST;
    return "default-src 'self'; script-src {$script}; style-src {$style}; img-src 'self' data: https:; font-src {$font}; connect-src {$connect}; media-src 'self' https:; frame-src https://www.youtube-nocookie.com; object-src 'none'; base-uri 'self'; frame-ancestors 'self'; form-action 'self'";
}

function snapsmack_emit_public_csp(bool $ownerCustomCode=false): void
{
    if(PHP_SAPI!=='cli'&&!headers_sent())header('Content-Security-Policy: '.snapsmack_public_csp($ownerCustomCode),true);
}

// ===== SNAPSMACK EOF =====
