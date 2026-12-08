<?php
declare(strict_types=1);

// SNAPSMACK_EOF_HEADER
// Last non-empty line must be: // ===== SNAPSMACK EOF =====

require_once dirname(__DIR__) . '/core/ai-provider.php';
require_once dirname(__DIR__) . '/core/alternates.php';

$cases = [
    [200, ['promptFeedback' => ['blockReason' => 'SAFETY']], ['', '', 'SAFETY']],
    [200, ['candidates' => [['finishReason' => 'MAX_TOKENS']]], ['', 'MAX_TOKENS', '']],
    [429, ['error' => ['status' => 'RESOURCE_EXHAUSTED']], ['RESOURCE_EXHAUSTED', '', '']],
    [400, ['error' => ['status' => 'INVALID_ARGUMENT', 'details' => [['reason' => 'API_KEY_INVALID']]]],
        ['API_KEY_INVALID', '', '']],
    [200, ['promptFeedback' => ['blockReason' => 'example request text'],
        'error' => ['status' => 'example key', 'message' => 'example request text and key']], ['', '', '']],
];
foreach ($cases as [$status, $payload, [$provider, $finish, $block]]) {
    $expected = ['http_status' => $status, 'provider_status' => $provider,
        'finish_reason' => $finish, 'block_reason' => $block];
    if (_snap_ai_gemini_diagnostics($payload, $status) !== $expected) {
        throw new RuntimeException("Gemini diagnostic classification failed for HTTP {$status}.");
    }
}

echo "PASS: Gemini diagnostics preserve known status codes without including provider free text.\n";

$draft = ['title' => 'A "quoted" title', 'body' => 'Keep __SS_a11ce00000_0__ and the {literal braces}.'];
$json = json_encode($draft, JSON_THROW_ON_ERROR);
$fenced = str_repeat(chr(96), 3) . "json\n" . $json . "\n" . str_repeat(chr(96), 3);
$draftCases = [
    'plain JSON' => [$json, $draft],
    'fenced JSON' => [$fenced, $draft],
    'preamble and trailing prose' => ["Here is my draft {with a note}:\n$json\nEnd {of reply}.", $draft],
    'fence surrounded by prose' => ["Here is my draft:\n$fenced\nEnd of reply.", $draft],
    'truncated JSON' => [substr($json, 0, -1), null],
    'missing body' => ['{"title":"Untitled"}', null],
    'invalid body type' => ['{"title":"Untitled","body":[]}', null],
    'array of drafts' => ["[$json]", null],
    'array wrapped in prose' => ["Here is the list:\n[$json]", null],
    'ambiguous reply' => ["First:\n$json\nSecond:\n$json", null],
];
foreach ($draftCases as $name => [$text, $expected]) {
    if (snapsmack_crossover_decode_draft($text) !== $expected) {
        throw new RuntimeException("Other Side draft response: $name");
    }
}

$schema = [
    'type' => 'OBJECT',
    'properties' => ['title' => ['type' => 'STRING'], 'body' => ['type' => 'STRING']],
    'required' => ['title', 'body'],
];
$plain = _snap_ai_gemini_gencfg(SNAPSMACK_GEMINI_DEFAULT_MODEL, 4096);
$structured = _snap_ai_gemini_gencfg(SNAPSMACK_GEMINI_DEFAULT_MODEL, 4096, $schema);
if (isset($plain['responseMimeType']) || isset($plain['responseSchema'])
    || $structured !== $plain + ['responseMimeType' => 'application/json', 'responseSchema' => $schema]) {
    throw new RuntimeException('Only a caller supplying a Gemini schema may request structured output.');
}

echo "PASS: Other Side draft decoding and opt-in Gemini JSON configuration.\n";

// ===== SNAPSMACK EOF =====
