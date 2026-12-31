<?php
declare(strict_types=1);

// SNAPSMACK_EOF_HEADER
// The final line must be // ===== SNAPSMACK EOF =====

/** Load the vocabulary shared by the parser and both authoring clients. */
function snap_shortcode_vocabulary(): array
{
    static $vocabulary = null;
    if ($vocabulary === null) {
        $path = dirname(__DIR__) . '/assets/shortcode-vocabulary.json';
        $data = json_decode(is_readable($path) ? (string)file_get_contents($path) : '', true);
        $vocabulary = ($data['version'] ?? null) === 1 ? $data : [];
    }
    return $vocabulary;
}

function snap_shortcode_names(): array
{
    return snap_shortcode_vocabulary()['names'] ?? [];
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

/** Greymatter's link names use the existing HTML link behavior, with safe URLs. */
function snap_greycode_link(string $mode, string $arguments): ?string
{
    if (!preg_match('/^\s+(\S+)(?:\s+(.+))?$/', $arguments, $parts)) return null;

    $address = html_entity_decode($parts[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
    if ($mode === 'email') {
        $address = preg_replace('/^mailto:/i', '', $address);
        $href = is_string($address) && filter_var($address, FILTER_VALIDATE_EMAIL) ? 'mailto:' . $address : null;
    } else {
        require_once __DIR__ . '/api-input-safety.php';
        $href = snap_api_safe_link($address);
    }
    if ($href === null) return null;

    $label = trim($parts[2] ?? '');
    if ($label === '') $label = $address;
    $target = $mode === 'new_window' ? ' target="_blank" rel="noopener"' : '';
    return '<a href="' . htmlspecialchars($href, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8', false) . '"' . $target . '>'
        . htmlspecialchars($label, ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8', false) . '</a>';
}

/** Convert tokens in body text before it reaches the existing shortcode parser. */
function snap_normalize_greycodes(string $body): string
{
    if (!str_contains($body, '{{')) return $body;
    $canonical = array_flip(snap_shortcode_names());
    $links = array_flip(snap_shortcode_vocabulary()['links'] ?? []);
    $pattern = <<<'REGEX'
    ~(?:<!--[\s\S]*?-->|<(pre|code|script|style)\b[^>]*>[\s\S]*?</\1\s*>|<[a-z/!](?:[^>"']|"[^"]*"|'[^']*')*>)(*SKIP)(*F)|\{\{(/?)([a-z][a-z0-9_-]*)([^{}\r\n]*)\}\}~i
    REGEX;
    return preg_replace_callback($pattern, static function (array $match) use ($canonical, $links): string {
        $token = strtolower($match[3]);
        $name = $canonical[$token] ?? null;
        $arguments = $match[4];
        if ($match[2] === '' && isset($links[$token])) {
            return snap_greycode_link($links[$token], $arguments) ?? $match[0];
        }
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
