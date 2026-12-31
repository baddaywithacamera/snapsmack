<?php
declare(strict_types=1);

// SNAPSMACK_EOF_HEADER
// The final line must be // ===== SNAPSMACK EOF =====

/** Map canonical SMACKCODE names to the Greycodes shown by authoring clients. */
function snap_shortcode_names(): array
{
    static $names = null;
    if ($names === null) {
        $path = dirname(__DIR__) . '/assets/shortcode-vocabulary.json';
        $data = json_decode(is_readable($path) ? (string)file_get_contents($path) : '', true);
        $names = ($data['version'] ?? null) === 1 && is_array($data['names'] ?? null) ? $data['names'] : [];
    }
    return $names;
}

function snap_greycodes_enabled(array $settings): bool
{
    return ($settings['greymatter_mode'] ?? '0') === '1';
}

/** Convert a known example or insertion template, never the saved body. */
function snap_greycode_example(string $example): string
{
    $names = snap_shortcode_names();
    return preg_replace_callback('~\[(/?)([a-z][a-z0-9_-]*)([^\[\]\r\n]*)\]~i', static function (array $match) use ($names): string {
        $name = $names[strtolower($match[2])] ?? null;
        return $name === null ? $match[0] : '{{' . $match[1] . $name . $match[3] . '}}';
    }, $example) ?? $example;
}

/** Convert tokens in body text before it reaches the existing shortcode parser. */
function snap_normalize_greycodes(string $body): string
{
    if (!str_contains($body, '{{')) return $body;
    $canonical = array_flip(snap_shortcode_names());
    $pattern = <<<'REGEX'
    ~(?:<!--[\s\S]*?-->|<(pre|code|script|style)\b[^>]*>[\s\S]*?</\1\s*>|<[a-z/!](?:[^>"']|"[^"]*"|'[^']*')*>)(*SKIP)(*F)|\{\{(/?)([a-z][a-z0-9_-]*)([^{}\r\n]*)\}\}~i
    REGEX;
    return preg_replace_callback($pattern, static function (array $match) use ($canonical): string {
        $name = $canonical[strtolower($match[3])] ?? null;
        $arguments = $match[4];
        // Do not reinterpret prose, malformed tokens, or an argument that
        // could close the canonical shortcode earlier than its braces did.
        if ($name === null || str_contains($arguments, ']')
            || ($arguments !== '' && ($match[2] === '/' || !preg_match('/^[\s:=]/', $arguments)))) {
            return $match[0];
        }
        return '[' . $match[2] . $name . $arguments . ']';
    }, $body) ?? $body;
}

// ===== SNAPSMACK EOF =====
