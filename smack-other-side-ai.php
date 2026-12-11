<?php
// SNAPSMACK_EOF_HEADER
// ===== SNAPSMACK EOF ===== follows the last response.

require_once __DIR__ . '/core/auth-smack.php';
require_once __DIR__ . '/core/alternates.php';
require_once __DIR__ . '/core/ai-provider.php';

smack_require_admin();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function other_side_ai_error(int $status, string $message): never
{
    http_response_code($status);
    echo json_encode(['error' => $message]);
    exit;
}

/** A failed dependency response that intermediaries can pass through as JSON. */
function other_side_ai_draft_failure(string $reason, array $diagnostics): never
{
    $status = (int)($diagnostics['http_status'] ?? 0);
    $provider = $diagnostics['provider_status'] ?? '';
    $finish = $diagnostics['finish_reason'] ?? '';
    $block = $diagnostics['block_reason'] ?? '';
    $message = match (true) {
        $block !== '' || in_array($finish, ['SAFETY', 'BLOCKLIST', 'PROHIBITED_CONTENT', 'SPII', 'IMAGE_SAFETY'], true)
            => 'Gemini blocked this draft under its content rules.',
        $finish === 'MAX_TOKENS' => 'Gemini reached its output limit before finishing the draft.',
        $status === 429 || $provider === 'RESOURCE_EXHAUSTED'
            => 'Gemini reached a rate or quota limit. Wait a minute and try again.',
        in_array($status, [401, 403], true) || $provider === 'API_KEY_INVALID'
            => 'Gemini rejected the site API key or its permissions. Check Settings → AI.',
        $reason === 'malformed' => 'Gemini returned a draft in an invalid format.',
        $reason === 'markers_changed' => 'Gemini changed a smackcode, link, or formatting marker.',
        $reason === 'draft_length' => 'Gemini returned an empty or oversized draft.',
        $status >= 400 => "Gemini request failed (HTTP {$status}).",
        $status === 200 => 'Gemini returned no draft text.',
        default => 'SNAPSMACK could not get a response from Gemini. Check Settings → AI.',
    };
    // Do not include the provider's free-form message, request URL, or input.
    error_log('Other Side draft failed: ' . json_encode([
        'reason' => $reason,
        'provider_http_status' => $status,
        'provider_status' => $provider,
        'finish_reason' => $finish,
        'block_reason' => $block,
        'message' => $message,
    ], JSON_UNESCAPED_UNICODE));
    other_side_ai_error(424, $message);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    other_side_ai_error(405, 'Use the Generate Draft button in the post editor.');
}
$settings = $pdo->query('SELECT setting_key, setting_val FROM snap_settings')->fetchAll(PDO::FETCH_KEY_PAIR);
if (!snapsmack_crossover_enabled(snapsmack_crossover_active_manifest($settings, __DIR__))) {
    other_side_ai_error(404, 'The active skin does not support Other Side.');
}
if (snap_ai_provider() !== 'gemini' || !snap_ai_active()) {
    other_side_ai_error(409, 'Enable Gemini in Settings to generate an Other Side draft.');
}

$title = $_POST['title'] ?? null;
$body = $_POST['body'] ?? null;
$prompt = $_POST['prompt'] ?? null;
if (!is_string($title) || !is_string($body) || !is_string($prompt)
    || mb_strlen($title) > 255 || strlen($body) > 24000 || mb_strlen($prompt) > 2000) {
    other_side_ai_error(422, 'The post or rewrite prompt exceeds the editor limits or has an invalid format.');
}
if (trim($title) === '' && trim($body) === '') {
    other_side_ai_error(422, 'This post has no title or text yet.');
}
$prompt = trim($prompt);
if ($prompt === '') {
    $prompt = snapsmack_crossover_rewrite_prompt($settings);
}

// Preserve the original URLs, editorial markup and shortcodes as opaque tokens.
$protected_pattern = <<<'PATTERN'
~\[[/a-z][^\]\r\n]*\]|https?://[^\s<>"']+|<[/!a-z][^<>\r\n]*>~iu
PATTERN;
$token_prefix = '__SS_' . bin2hex(random_bytes(5)) . '_';
$tokens = [];
$protect = static function (array $match) use (&$tokens, $token_prefix): string {
    $token = $token_prefix . count($tokens) . '__';
    $tokens[$token] = $match[0];
    return $token;
};
$original_title = preg_replace_callback($protected_pattern, $protect, $title);
$original_body = preg_replace_callback($protected_pattern, $protect, $body);
if ($original_title === null || $original_body === null) {
    other_side_ai_error(422, 'Post text must use valid UTF-8.');
}

$input = json_encode(['prompt' => $prompt, 'title' => $original_title, 'body' => $original_body],
    JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE);
$result = snap_ai_complete(
    'Rewrite the title and body as the editor requested in prompt. Return a JSON object with two string fields, title and body. '
    . 'Keep every __SS_ token exactly once, in the same field and order. Do not add URLs, markup or shortcodes. '
    . 'Return only the JSON object.',
    $input,
    4096,
    gemini_response_schema: [
        'type' => 'OBJECT',
        'properties' => [
            'title' => ['type' => 'STRING'],
            'body' => ['type' => 'STRING'],
        ],
        'required' => ['title', 'body'],
    ]
);
$diagnostics = $result['gemini'] ?? [];
if (!$result['ok'] || ($diagnostics['finish_reason'] ?? '') === 'MAX_TOKENS') {
    other_side_ai_draft_failure('provider', $diagnostics);
}

$draft = snapsmack_crossover_decode_draft($result['text']);
if ($draft === null) {
    other_side_ai_draft_failure('malformed', $diagnostics);
}
$draft_title = $draft['title'];
$draft_body = $draft['body'];
$token_pattern = '~' . preg_quote($token_prefix, '~') . '\d+__~';
foreach ([[$original_title, $draft_title], [$original_body, $draft_body]] as [$original, $rewritten]) {
    preg_match_all($token_pattern, $original, $expected);
    preg_match_all($token_pattern, $rewritten, $received);
    if ($expected[0] !== $received[0] || preg_match($protected_pattern, $rewritten) !== 0) {
        other_side_ai_draft_failure('markers_changed', $diagnostics);
    }
}
$draft_title = trim(strtr($draft_title, $tokens));
$draft_body = trim(strtr($draft_body, $tokens));
if (mb_strlen($draft_title) > 255 || strlen($draft_body) > 24000
    || (trim($title) !== '' && $draft_title === '') || (trim($body) !== '' && $draft_body === '')) {
    other_side_ai_draft_failure('draft_length', $diagnostics);
}
echo json_encode(['title' => $draft_title, 'body' => $draft_body], JSON_UNESCAPED_UNICODE);
// ===== SNAPSMACK EOF =====
