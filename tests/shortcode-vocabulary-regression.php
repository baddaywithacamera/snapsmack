<?php
declare(strict_types=1);

// SNAPSMACK_EOF_HEADER
// The final line must be // ===== SNAPSMACK EOF =====

require_once dirname(__DIR__) . '/core/parser.php';

$names = snap_shortcode_names();
$parserCodes = [];
$parserTokens = array_merge(
    token_get_all((string)file_get_contents(dirname(__DIR__) . '/core/parser.php')),
    token_get_all((string)file_get_contents(dirname(__DIR__) . '/core/longform-image-rotation.php'))
);
foreach ($parserTokens as $token) {
    if (!is_array($token) || $token[0] !== T_CONSTANT_ENCAPSED_STRING) continue;
    $literal = substr($token[1], 1, -1);
    // The parser recognizes both literal tokens and tokens in regex patterns.
    // Exclude the [key:...] separator used only inside saved embed definitions.
    if (preg_match('~^\[([a-z][a-z0-9_-]*)\]$~D', $literal, $plain)) {
        $parserCodes[$plain[1]] = true;
    }
    preg_match_all('~\\\\\[/?([a-z][a-z0-9_-]*)~', $literal, $patternNames);
    foreach ($patternNames[1] as $name) {
        if ($name !== 'key') $parserCodes[$name] = true;
    }
    // The spacer expression shares one optional prefix between two codes.
    preg_match_all('~\\\\\[\(([a-z]+)\?\)([a-z][a-z0-9_-]*)~', $literal, $optional, PREG_SET_ORDER);
    foreach ($optional as $match) {
        $parserCodes[$match[2]] = true;
        $parserCodes[$match[1] . $match[2]] = true;
    }
}
$missing = array_diff_key($parserCodes, $names);
$unknown = array_diff_key($names, $parserCodes);
if ($missing !== [] || $unknown !== [] || count(array_unique($names)) !== count($names)) {
    throw new RuntimeException('Shortcode vocabulary mismatch. Missing: ' . implode(', ', array_keys($missing))
        . '. Unknown: ' . implode(', ', array_keys($unknown)) . '. Aliases must be unique.');
}
foreach ($names as $canonical => $alias) {
    if (snap_normalize_greycodes('{{' . $alias . '}}') !== '[' . $canonical . ']') {
        throw new RuntimeException("Alias does not resolve to its canonical code: $alias");
    }
}

$dbc = new PDO('sqlite::memory:');
$dbc->exec('CREATE TABLE snap_settings (setting_key TEXT PRIMARY KEY, setting_val TEXT)');
$dbc->exec("INSERT INTO snap_settings VALUES ('site_name','Fixture Press'),('greymatter_mode','0')");
$setMode = $dbc->prepare("UPDATE snap_settings SET setting_val=? WHERE setting_key='greymatter_mode'");
$canonical = '[lede]Welcome to [site_name].[/lede]' . "\n\n" . '[pullquote]A short quote.[/pullquote]';
$grey = '{{lede}}Welcome to {{sitename}}.{{/lede}}' . "\n\n" . '{{pullquote}}A short quote.{{/pullquote}}';
$mixed = '[lede]Welcome to {{sitename}}.{{/lede}}' . "\n\n" . '{{pullquote}}A short quote.[/pullquote]';
$expected = (new SnapSmack($dbc))->parseContent($canonical);
if (!str_contains($expected, 'Fixture Press') || !str_contains($expected, 'blockquote')) {
    throw new RuntimeException('The fixture did not exercise the real shortcode parser.');
}
foreach (['0', '1'] as $mode) {
    $setMode->execute([$mode]);
    $parser = new SnapSmack($dbc);
    foreach ([$canonical, $grey, $mixed] as $sample) {
        if ($parser->parseContent($sample) !== $expected) {
            throw new RuntimeException("The switch changed the rendered content in mode $mode.");
        }
    }
}

$literal = '<pre>{{sitename}}</pre><code>{{lede}}</code><!-- {{image:42}} -->'
    . '<a title="Text > {{currentyear}}">Example</a>{{unmapped}}{{/lede extra}}';
if (snap_normalize_greycodes($literal) !== $literal) {
    throw new RuntimeException('Literal examples, HTML attributes and unknown tokens must be kept.');
}
if (snap_normalize_greycodes('{{image:g42|full|center|75|r90}} {{columns=2}}{{column}}one{{/column}}{{/columns}}')
    !== '[img:g42|full|center|75|r90] [columns=2][col]one[/col][/columns]') {
    throw new RuntimeException('Image arguments and nested block tokens must survive conversion.');
}
$links = [
    '{{link https://example.test/ Example & Details}}' => '<a href="https://example.test/">Example &amp; Details</a>',
    '{{linkblank https://example.test/}}' => '<a href="https://example.test/" target="_blank" rel="noopener">https://example.test/</a>',
    '{{email editor@example.test Contact}}' => '<a href="mailto:editor@example.test">Contact</a>',
];
foreach ($links as $sample => $html) {
    if ((new SnapSmack($dbc))->parseContent($sample) !== (new SnapSmack($dbc))->parseContent($html)) {
        throw new RuntimeException('Classic link code did not preserve the corresponding anchor behavior.');
    }
}
if (snap_greycode_link('same_window', ' invalid-url caption') !== null
    || snap_greycode_link('email', ' invalid-address caption') !== null) {
    throw new RuntimeException('Unusable link targets must not be emitted as anchors.');
}
echo "Shortcode vocabulary parity passed with both modes and mixed input.\n";

// ===== SNAPSMACK EOF =====
