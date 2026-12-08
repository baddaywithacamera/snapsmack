<?php
/**
 * SNAPSMACK - AI Provider
 *
 * Thin abstraction over Claude, Gemini, OpenAI, DeepSeek, and Kimi chat APIs.
 * (DeepSeek and Kimi speak the OpenAI chat-completions shape.)
 * Routes a prompt to whichever provider is configured in snap_settings
 * and returns a plain text response.
 *
 * Usage:
 * $result = snap_ai_complete($system_prompt, $user_prompt);
 * if ($result['ok']) echo $result['text'];
 * else echo $result['error'];
 */

require_once __DIR__ . '/secret-store.php';

/**
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 * Missing or different = truncated/corrupted. Restore before saving.
 */


// ── Configuration helpers ────────────────────────────────────────────────────

function snap_ai_provider(): string {
    global $pdo;
    static $cache = null;
    if ($cache === null) {
        $row   = $pdo->query("SELECT setting_val FROM snap_settings WHERE setting_key = 'ai_provider' LIMIT 1")->fetch();
        $cache = $row ? $row['setting_val'] : 'none';
    }
    return $cache;
}

/**
 * Has the site owner accepted responsibility for third-party AI provider costs?
 * AI is hard-gated OFF until this is true (set at install or via the admin gate
 * in Settings → AI). Protects users from surprise per-use bills — see
 * _continuity / memory: AI is "capped, consented, detachable".
 */
function snap_ai_cost_accepted(): bool {
    global $pdo;
    static $cache = null;
    if ($cache === null) {
        $row   = $pdo->query("SELECT setting_val FROM snap_settings WHERE setting_key = 'ai_cost_accepted' LIMIT 1")->fetch();
        $cache = ($row && $row['setting_val'] === '1');
    }
    return $cache;
}

function snap_ai_api_key(): string {
    global $pdo;
    $provider = snap_ai_provider();
    $key_map  = [
        'claude'   => 'ai_key_claude',
        'gemini'   => 'ai_key_gemini',
        'openai'   => 'ai_key_openai',
        'deepseek' => 'ai_key_deepseek',
        'kimi'     => 'ai_key_kimi',
    ];
    $setting = $key_map[$provider] ?? null;
    if (!$setting) return '';
    $row = $pdo->query("SELECT setting_val FROM snap_settings WHERE setting_key = " . $pdo->quote($setting) . " LIMIT 1")->fetch();
    return $row ? secret_decrypt(trim($row['setting_val'])) : '';
}

const SNAPSMACK_GEMINI_DEFAULT_MODEL = 'gemini-3.8-flash';

function snap_ai_gemini_models(): array {
    return [
        SNAPSMACK_GEMINI_DEFAULT_MODEL => 'Gemini 3.8 Flash (default)',
        'gemini-3.6-flash'             => 'Gemini 3.6 Flash',
        'gemini-3.5-flash-lite'        => 'Gemini 3.5 Flash-Lite',
        'gemini-4-hydrogen'            => 'Gemini 4 Hydrogen',
        'gemini-3.1-pro-preview'       => 'Gemini 3.1 Pro (preview)',
        'gemini-3.1-flash-lite'        => 'Gemini 3.1 Flash-Lite',
    ];
}

function snap_ai_gemini_model(?string $model = null): string {
    if ($model === null) {
        global $pdo;
        try {
            $row = $pdo->query("SELECT setting_val FROM snap_settings WHERE setting_key = 'ai_gemini_model' LIMIT 1")->fetch();
            $model = (string)($row['setting_val'] ?? '');
        } catch (Throwable $e) {
            $model = '';
        }
    }
    $model = trim($model);
    return isset(snap_ai_gemini_models()[$model]) ? $model : SNAPSMACK_GEMINI_DEFAULT_MODEL;
}

function snap_ai_openai_model(): string {
    // Selectable in Settings → AI. Validated; defaults to the cost-effective mini.
    global $pdo;
    $allowed = ['gpt-5.4-mini', 'gpt-5.5'];
    try {
        $row = $pdo->query("SELECT setting_val FROM snap_settings WHERE setting_key = 'ai_openai_model' LIMIT 1")->fetch();
        $m   = $row ? trim($row['setting_val']) : '';
    } catch (Throwable $e) {
        $m = '';
    }
    return in_array($m, $allowed, true) ? $m : 'gpt-5.4-mini';
}

function snap_ai_deepseek_model(): string {
    // Selectable in Settings → AI. DeepSeek's chat API is OpenAI-shaped.
    global $pdo;
    $allowed = ['deepseek-chat', 'deepseek-reasoner'];
    try {
        $row = $pdo->query("SELECT setting_val FROM snap_settings WHERE setting_key = 'ai_deepseek_model' LIMIT 1")->fetch();
        $m   = $row ? trim($row['setting_val']) : '';
    } catch (Throwable $e) {
        $m = '';
    }
    return in_array($m, $allowed, true) ? $m : 'deepseek-chat';
}

function snap_ai_kimi_model(): string {
    // Selectable in Settings → AI. Kimi (Moonshot) is OpenAI-shaped; kimi-latest
    // is the auto-updating alias.
    global $pdo;
    $allowed = ['kimi-latest', 'moonshot-v1-8k', 'moonshot-v1-32k', 'moonshot-v1-128k'];
    try {
        $row = $pdo->query("SELECT setting_val FROM snap_settings WHERE setting_key = 'ai_kimi_model' LIMIT 1")->fetch();
        $m   = $row ? trim($row['setting_val']) : '';
    } catch (Throwable $e) {
        $m = '';
    }
    return in_array($m, $allowed, true) ? $m : 'kimi-latest';
}

function snap_ai_configured(): bool {
    // Cost responsibility must be accepted first — AI is off until then.
    return snap_ai_cost_accepted() && snap_ai_provider() !== 'none' && snap_ai_api_key() !== '';
}

// ── 30-DAY GRACE ─────────────────────────────────────────────────────────────
// AI (on ANY site, however it was turned on) runs for 30 days and then switches
// itself off until renewed — from the spoke's Settings → AI, or by a hub push.
// This is a blast-radius cap: an API bill can't quietly run forever, especially
// across a fleet. Renewing (or first-accepting cost, or a hub push) re-stamps
// ai_enabled_until = now + 30 days.
if (!defined('SNAPSMACK_AI_GRACE_DAYS')) define('SNAPSMACK_AI_GRACE_DAYS', 30);

function snap_ai_enabled_until(): int {
    global $pdo;
    try {
        $row = $pdo->query("SELECT setting_val FROM snap_settings WHERE setting_key = 'ai_enabled_until' LIMIT 1")->fetch();
    } catch (Throwable $e) { return 0; }
    return $row ? (int)$row['setting_val'] : 0;
}

/** Re-stamp the 30-day window (renew / first-accept / hub push). Returns the new expiry ts. */
function snap_ai_renew(): int {
    global $pdo;
    $until = time() + (SNAPSMACK_AI_GRACE_DAYS * 86400);
    $pdo->prepare("INSERT INTO snap_settings (setting_key, setting_val) VALUES ('ai_enabled_until', ?)
                   ON DUPLICATE KEY UPDATE setting_val = VALUES(setting_val)")->execute([(string)$until]);
    return $until;
}

/** Grandfather existing installs: if cost is accepted but the clock was never
 *  stamped (pre-grace installs), start it now — once — so AI doesn't die abruptly
 *  on update, but everyone is put on the clock from here. */
function snap_ai_ensure_grace(): int {
    if (!snap_ai_cost_accepted()) return 0;
    $until = snap_ai_enabled_until();
    if ($until <= 0) $until = snap_ai_renew();
    return $until;
}

function snap_ai_grace_active(): bool {
    return snap_ai_ensure_grace() > time();
}

/** Whole days left in the window (>=0); 0 once lapsed. */
function snap_ai_days_left(): int {
    $left = snap_ai_enabled_until() - time();
    return $left > 0 ? (int)ceil($left / 86400) : 0;
}

/** Full usability gate — replaces snap_ai_configured() at every AI CALL site so
 *  the grace applies everywhere at once. */
function snap_ai_active(bool $has_unsaved_connection = false): bool {
    // A connection test can validate a provider and key before saving them.
    $configured = $has_unsaved_connection ? snap_ai_cost_accepted() : snap_ai_configured();
    return $configured && snap_ai_grace_active();
}

/** 'unconfigured' | 'expired' | 'active' — lets callers give the RIGHT message. */
function snap_ai_status(): string {
    if (!snap_ai_configured()) return 'unconfigured';
    return snap_ai_grace_active() ? 'active' : 'expired';
}

/** The plain-language lapsed message, shared by every AI entry point. */
function snap_ai_expired_message(): string {
    $when = snap_ai_enabled_until();
    $on   = $when > 0 ? date('M j, Y', $when) : 'its start date';
    return 'AI has switched itself off. It ran for ' . SNAPSMACK_AI_GRACE_DAYS
         . ' days (through ' . $on . ') before needing renewal — a safety cap so AI '
         . 'charges can\'t quietly pile up across your sites. Renew it in Settings → AI '
         . '(or push AI again from the hub) to turn it back on for another '
         . SNAPSMACK_AI_GRACE_DAYS . ' days.';
}

// ── Main completion function ─────────────────────────────────────────────────

/**
 * Send a prompt to the configured AI provider and return the response.
 *
 * @param string $system  System prompt (role/instructions)
 * @param string $user    User message
 * @param int    $max_tokens  Max tokens in the response (default 1024)
 * @return array{ok: bool, text: string, error: string}
 */
function snap_ai_complete(
    string $system,
    string $user,
    int $max_tokens = 1024,
    ?array $gemini_response_schema = null
): array {
    $provider = snap_ai_provider();
    $api_key  = snap_ai_api_key();

    if (!snap_ai_cost_accepted()) {
        return ['ok' => false, 'text' => '', 'error' => 'AI is disabled until you accept responsibility for AI provider costs in Settings → AI.'];
    }
    if ($provider === 'none' || $api_key === '') {
        return ['ok' => false, 'text' => '', 'error' => 'No AI provider configured. Visit Settings → AI to set one up.'];
    }

    return match ($provider) {
        'claude'   => _snap_ai_claude($api_key, $system, $user, $max_tokens),
        'gemini'   => _snap_ai_gemini($api_key, $system, $user, $max_tokens, $gemini_response_schema),
        'openai'   => _snap_ai_openai($api_key, $system, $user, $max_tokens),
        'deepseek' => _snap_ai_deepseek($api_key, $system, $user, $max_tokens),
        'kimi'     => _snap_ai_kimi($api_key, $system, $user, $max_tokens),
        default    => ['ok' => false, 'text' => '', 'error' => "Unknown provider: {$provider}"],
    };
}

// ── Provider implementations ─────────────────────────────────────────────────

function _snap_ai_claude(string $key, string $system, string $user, int $max_tokens): array {
    $payload = json_encode([
        'model'      => 'claude-haiku-4-5-20251001',
        'max_tokens' => $max_tokens,
        'system'     => $system,
        'messages'   => [['role' => 'user', 'content' => $user]],
    ]);
    $response = _snap_ai_post(
        'https://api.anthropic.com/v1/messages',
        $payload,
        [
            'x-api-key: '       . $key,
            'anthropic-version: 2023-06-01',
            'content-type: application/json',
        ]
    );
    if (!$response['ok']) return $response;
    $data = json_decode($response['body'], true);
    $text = $data['content'][0]['text'] ?? '';
    if ($text === '') return ['ok' => false, 'text' => '', 'error' => 'Empty response from Claude.'];
    return ['ok' => true, 'text' => $text, 'error' => ''];
}

function _snap_ai_gemini(
    string $key,
    string $system,
    string $user,
    int $max_tokens,
    ?array $response_schema = null
): array {
    $model   = snap_ai_gemini_model();
    $url     = 'https://generativelanguage.googleapis.com/v1beta/models/' . $model . ':generateContent?key=' . urlencode($key);
    $payload = json_encode([
        'system_instruction' => ['parts' => [['text' => $system]]],
        'contents'           => [['parts' => [['text' => $user]]]],
        'generationConfig'   => _snap_ai_gemini_gencfg($model, $max_tokens, $response_schema),
    ]);
    $response = _snap_ai_post($url, $payload, ['content-type: application/json']);
    $data = json_decode($response['body'], true);
    if (!is_array($data)) $data = null;
    $diagnostics = ['gemini' => _snap_ai_gemini_diagnostics($data, (int)($response['http_status'] ?? 0))];
    if (!$response['ok']) return $response + $diagnostics;
    $text = $data['candidates'][0]['content']['parts'][0]['text'] ?? '';
    if (!is_string($text) || $text === '') return ['ok' => false, 'text' => '', 'error' => _snap_ai_gemini_empty_reason($data)] + $diagnostics;
    return ['ok' => true, 'text' => $text, 'error' => ''] + $diagnostics;
}

/** Only bounded provider fields may be recorded by the editor endpoint. */
function _snap_ai_gemini_diagnostics(mixed $data, int $httpStatus): array {
    $known = static fn(mixed $value, array $allowed): string =>
        in_array($value, $allowed, true) ? $value : '';
    $safety = ['SAFETY', 'BLOCKLIST', 'PROHIBITED_CONTENT', 'SPII', 'IMAGE_SAFETY'];
    $status = $known($data['error']['status'] ?? null, [
        'INVALID_ARGUMENT', 'UNAUTHENTICATED', 'PERMISSION_DENIED', 'RESOURCE_EXHAUSTED',
        'NOT_FOUND', 'INTERNAL', 'UNAVAILABLE', 'DEADLINE_EXCEEDED',
    ]);
    $details = $data['error']['details'] ?? [];
    foreach (is_array($details) ? $details : [] as $detail) {
        if (($detail['reason'] ?? null) === 'API_KEY_INVALID') {
            $status = 'API_KEY_INVALID';
            break;
        }
    }
    return [
        'http_status' => $httpStatus >= 100 && $httpStatus <= 599 ? $httpStatus : 0,
        'provider_status' => $status,
        'finish_reason' => $known($data['candidates'][0]['finishReason'] ?? null,
            array_merge($safety, ['STOP', 'MAX_TOKENS', 'RECITATION', 'OTHER'])),
        'block_reason' => $known($data['promptFeedback']['blockReason'] ?? null,
            array_merge($safety, ['OTHER'])),
    ];
}

/**
 * Keep the Flash and Hydrogen utility calls on the lowest supported thinking
 * level so reasoning leaves room for the requested text. Preserve Pro's
 * provider default for users who explicitly selected that model.
 */
function _snap_ai_gemini_gencfg(string $model, int $max_tokens, ?array $response_schema = null): array {
    $cfg = ['maxOutputTokens' => $max_tokens];
    $level = match ($model) {
        'gemini-3.6-flash', 'gemini-3.5-flash-lite', 'gemini-3.1-flash-lite' => 'minimal',
        'gemini-3.1-pro-preview' => null,
        default => 'low',
    };
    if ($level !== null) {
        $cfg['thinkingConfig'] = ['thinkingLevel' => $level];
    }
    if ($response_schema !== null) {
        $cfg['responseMimeType'] = 'application/json';
        $cfg['responseSchema'] = $response_schema;
    }
    return $cfg;
}

/** Turn an empty-candidate Gemini response into a diagnosable error string. */
function _snap_ai_gemini_empty_reason(?array $data): string {
    $fr = $data['candidates'][0]['finishReason'] ?? '';
    if ($fr === 'MAX_TOKENS') {
        return 'Gemini hit the output-token limit before returning text (thinking budget exhausted it). Raise the output token limit.';
    }
    if ($fr === 'SAFETY' || $fr === 'PROHIBITED_CONTENT') {
        return 'Gemini blocked the response (' . $fr . ').';
    }
    return 'Empty response from Gemini' . ($fr !== '' ? " (finishReason: {$fr})." : '.');
}

function _snap_ai_openai(string $key, string $system, string $user, int $max_tokens): array {
    // Model selectable in Settings → AI (default gpt-5.4-mini). GPT-5-series chat
    // completions require 'max_completion_tokens'; 'max_tokens' is rejected on
    // these models and was returning an error/empty reply.
    $payload = json_encode([
        'model'                 => snap_ai_openai_model(),
        'max_completion_tokens' => $max_tokens,
        'messages'   => [
            ['role' => 'system',  'content' => $system],
            ['role' => 'user',    'content' => $user],
        ],
    ]);
    $response = _snap_ai_post(
        'https://api.openai.com/v1/chat/completions',
        $payload,
        [
            'Authorization: Bearer ' . $key,
            'content-type: application/json',
        ]
    );
    if (!$response['ok']) return $response;
    $data = json_decode($response['body'], true);
    $text = $data['choices'][0]['message']['content'] ?? '';
    if ($text === '') return ['ok' => false, 'text' => '', 'error' => 'Empty response from OpenAI.'];
    return ['ok' => true, 'text' => $text, 'error' => ''];
}

/**
 * Shared OpenAI-compatible chat call. DeepSeek and Kimi both speak the exact
 * OpenAI /chat/completions shape, but with the STANDARD `max_tokens` field (only
 * the GPT-5 series needs `max_completion_tokens`, which is why OpenAI has its own
 * function above). Any other service that speaks the same shape can reuse this.
 */
function _snap_ai_openai_compatible(string $url, string $model, string $key, string $system, string $user, int $max_tokens, string $label): array {
    $payload = json_encode([
        'model'      => $model,
        'max_tokens' => $max_tokens,
        'messages'   => [
            ['role' => 'system', 'content' => $system],
            ['role' => 'user',   'content' => $user],
        ],
    ]);
    $response = _snap_ai_post($url, $payload, [
        'Authorization: Bearer ' . $key,
        'content-type: application/json',
    ]);
    if (!$response['ok']) return $response;
    $text = json_decode($response['body'], true)['choices'][0]['message']['content'] ?? '';
    if ($text === '') return ['ok' => false, 'text' => '', 'error' => "Empty response from {$label}."];
    return ['ok' => true, 'text' => $text, 'error' => ''];
}

function _snap_ai_deepseek(string $key, string $system, string $user, int $max_tokens): array {
    return _snap_ai_openai_compatible('https://api.deepseek.com/v1/chat/completions',
        snap_ai_deepseek_model(), $key, $system, $user, $max_tokens, 'DeepSeek');
}

function _snap_ai_kimi(string $key, string $system, string $user, int $max_tokens): array {
    return _snap_ai_openai_compatible('https://api.moonshot.ai/v1/chat/completions',
        snap_ai_kimi_model(), $key, $system, $user, $max_tokens, 'Kimi');
}

// ── Vision completion (prompt + images) ─────────────────────────────────────

/**
 * Like snap_ai_complete() but with images attached (vision). Routes to the
 * configured provider. Reusable for any image-understanding task.
 *
 * @param string $system  System prompt
 * @param string $user    User message
 * @param array  $images  list of ['mime' => 'image/jpeg', 'data' => <base64>]
 * @param int    $max_tokens
 * @return array{ok: bool, text: string, error: string}
 */
function snap_ai_vision(string $system, string $user, array $images, int $max_tokens = 512, string $providerOverride = '', string $keyOverride = ''): array {
    // Optional override (e.g. a per-skin key); otherwise the site's AI config.
    $provider = $providerOverride !== '' ? $providerOverride : snap_ai_provider();
    $api_key  = $providerOverride !== '' ? $keyOverride       : snap_ai_api_key();
    // Cost-acceptance gate applies even to a per-skin override — it still spends money.
    if (!snap_ai_cost_accepted()) {
        return ['ok' => false, 'text' => '', 'error' => 'AI is disabled until you accept responsibility for AI provider costs in Settings → AI.'];
    }
    if ($provider === 'none' || $provider === '' || $api_key === '') {
        return ['ok' => false, 'text' => '', 'error' => 'No AI provider configured. Visit Settings → AI to set one up (or add a skin override).'];
    }
    if (empty($images)) {
        return ['ok' => false, 'text' => '', 'error' => 'No images supplied for vision request.'];
    }
    return match ($provider) {
        'claude'   => _snap_ai_claude_vision($api_key, $system, $user, $images, $max_tokens),
        'gemini'   => _snap_ai_gemini_vision($api_key, $system, $user, $images, $max_tokens),
        'openai'   => _snap_ai_openai_vision($api_key, $system, $user, $images, $max_tokens),
        'kimi'     => _snap_ai_kimi_vision($api_key, $system, $user, $images, $max_tokens),
        // DeepSeek's chat API is text-only — there is no image model on the same
        // endpoint. Say so plainly instead of firing a call that will 400.
        'deepseek' => ['ok' => false, 'text' => '', 'error' => 'DeepSeek does not support image analysis. Use DeepSeek for text, or choose Kimi, Gemini, or Claude for vision (ALT text, VISION FILL).'],
        default    => ['ok' => false, 'text' => '', 'error' => "Unknown provider: {$provider}"],
    };
}

function _snap_ai_claude_vision(string $key, string $system, string $user, array $images, int $max_tokens): array {
    $content = [['type' => 'text', 'text' => $user]];
    foreach ($images as $im) {
        $content[] = ['type' => 'image', 'source' => ['type' => 'base64', 'media_type' => $im['mime'], 'data' => $im['data']]];
    }
    $payload_arr = [
        'model'      => 'claude-haiku-4-5-20251001',
        'max_tokens' => $max_tokens,
        'messages'   => [['role' => 'user', 'content' => $content]],
    ];
    if ($system !== '') $payload_arr['system'] = $system;   // omit empty (SYBU sends none)
    $payload = json_encode($payload_arr);
    $response = _snap_ai_post('https://api.anthropic.com/v1/messages', $payload, [
        'x-api-key: ' . $key, 'anthropic-version: 2023-06-01', 'content-type: application/json',
    ]);
    if (!$response['ok']) return $response;
    $text = json_decode($response['body'], true)['content'][0]['text'] ?? '';
    return $text === '' ? ['ok' => false, 'text' => '', 'error' => 'Empty response from Claude.']
                        : ['ok' => true, 'text' => $text, 'error' => ''];
}

function _snap_ai_gemini_vision(string $key, string $system, string $user, array $images, int $max_tokens): array {
    $parts = [['text' => $user]];
    foreach ($images as $im) {
        $parts[] = ['inline_data' => ['mime_type' => $im['mime'], 'data' => $im['data']]];
    }
    $model   = snap_ai_gemini_model();
    $url     = 'https://generativelanguage.googleapis.com/v1beta/models/' . $model . ':generateContent?key=' . urlencode($key);
    $payload_arr = [
        'contents'         => [['parts' => $parts]],
        'generationConfig' => _snap_ai_gemini_gencfg($model, $max_tokens),
    ];
    // Omit system_instruction when empty — Gemini rejects an empty one, and SYBU
    // sends the whole prompt as the sole user text with no system.
    if ($system !== '') $payload_arr['system_instruction'] = ['parts' => [['text' => $system]]];
    $payload = json_encode($payload_arr);
    $response = _snap_ai_post($url, $payload, ['content-type: application/json']);
    if (!$response['ok']) return $response;
    $data = json_decode($response['body'], true);
    $text = $data['candidates'][0]['content']['parts'][0]['text'] ?? '';
    return $text === '' ? ['ok' => false, 'text' => '', 'error' => _snap_ai_gemini_empty_reason($data)]
                        : ['ok' => true, 'text' => $text, 'error' => ''];
}

function _snap_ai_openai_vision(string $key, string $system, string $user, array $images, int $max_tokens): array {
    $content = [['type' => 'text', 'text' => $user]];
    foreach ($images as $im) {
        $content[] = ['type' => 'image_url', 'image_url' => ['url' => 'data:' . $im['mime'] . ';base64,' . $im['data']]];
    }
    $messages = [];
    if ($system !== '') $messages[] = ['role' => 'system', 'content' => $system];  // omit empty
    $messages[] = ['role' => 'user', 'content' => $content];
    $payload = json_encode([
        'model'                 => snap_ai_openai_model(),
        'max_completion_tokens' => $max_tokens,
        'messages'              => $messages,
    ]);
    $response = _snap_ai_post('https://api.openai.com/v1/chat/completions', $payload, [
        'Authorization: Bearer ' . $key, 'content-type: application/json',
    ]);
    if (!$response['ok']) return $response;
    $text = json_decode($response['body'], true)['choices'][0]['message']['content'] ?? '';
    return $text === '' ? ['ok' => false, 'text' => '', 'error' => 'Empty response from OpenAI.']
                        : ['ok' => true, 'text' => $text, 'error' => ''];
}

/** Kimi (Moonshot) vision — OpenAI-compatible image_url payload, standard max_tokens. */
function _snap_ai_kimi_vision(string $key, string $system, string $user, array $images, int $max_tokens): array {
    $content = [['type' => 'text', 'text' => $user]];
    foreach ($images as $im) {
        $content[] = ['type' => 'image_url', 'image_url' => ['url' => 'data:' . $im['mime'] . ';base64,' . $im['data']]];
    }
    $messages = [];
    if ($system !== '') $messages[] = ['role' => 'system', 'content' => $system];  // omit empty
    $messages[] = ['role' => 'user', 'content' => $content];
    $payload = json_encode([
        'model'      => snap_ai_kimi_model(),
        'max_tokens' => $max_tokens,
        'messages'   => $messages,
    ]);
    $response = _snap_ai_post('https://api.moonshot.ai/v1/chat/completions', $payload, [
        'Authorization: Bearer ' . $key, 'content-type: application/json',
    ]);
    if (!$response['ok']) return $response;
    $text = json_decode($response['body'], true)['choices'][0]['message']['content'] ?? '';
    return $text === '' ? ['ok' => false, 'text' => '', 'error' => 'Empty response from Kimi.']
                        : ['ok' => true, 'text' => $text, 'error' => ''];
}

// ── HTTP helper ──────────────────────────────────────────────────────────────

function _snap_ai_post(string $url, string $payload, array $headers): array {
    if (!function_exists('curl_init')) {
        return ['ok' => false, 'text' => '', 'body' => '', 'error' => 'cURL is not available on this server.'];
    }
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => $payload,
        CURLOPT_HTTPHEADER     => $headers,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 30,
        CURLOPT_SSL_VERIFYPEER => true,
    ]);
    $body = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err  = curl_error($ch);
    curl_close($ch);

    if ($body === false || $err) {
        return ['ok' => false, 'text' => '', 'body' => '', 'error' => "cURL error: {$err}"];
    }
    if ($code >= 400) {
        $msg = json_decode($body, true)['error']['message']
            ?? json_decode($body, true)['error']['errors'][0]['message']
            ?? "HTTP {$code}";
        return ['ok' => false, 'text' => '', 'body' => $body, 'error' => $msg, 'http_status' => $code];
    }
    return ['ok' => true, 'text' => '', 'body' => $body, 'error' => '', 'http_status' => $code];
}
// ===== SNAPSMACK EOF =====
