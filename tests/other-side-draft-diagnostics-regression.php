<?php
declare(strict_types=1);

// SNAPSMACK_EOF_HEADER
// Last non-empty line must be: // ===== SNAPSMACK EOF =====

require_once dirname(__DIR__) . '/core/ai-provider.php';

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

// ===== SNAPSMACK EOF =====
