<?php
// SNAPSMACK_EOF_HEADER
// ===== SNAPSMACK EOF ===== follows the last assertion.

$root = dirname(__DIR__);
$fixture = sys_get_temp_dir() . '/snap-ai-window-' . bin2hex(random_bytes(8));
mkdir($fixture . '/core', 0700, true);

try {
    copy($root . '/smack-ai-test.php', $fixture . '/smack-ai-test.php');
    copy($root . '/core/secret-store.php', $fixture . '/core/secret-store.php');
    // Supply a local authenticated fixture with no stored configuration in the form cases.
    file_put_contents($fixture . '/core/auth-smack.php', <<<'PHP'
<?php
$pdo = new PDO('sqlite::memory:');
$pdo->exec('CREATE TABLE snap_settings (setting_key TEXT PRIMARY KEY, setting_val TEXT)');
$settings = ['ai_cost_accepted' => $argv[1], 'ai_enabled_until' => (string)(time() + (int)$argv[2])];
if ($argv[3] === 'saved') {
    $settings['ai_provider'] = 'gemini';
    $settings['ai_key_gemini'] = 'fixture-key';
} elseif ($argv[3] === 'form') {
    $_POST = ['provider' => 'gemini', 'api_key' => 'fixture-key'];
}
$insert = $pdo->prepare('INSERT INTO snap_settings VALUES (?, ?)');
foreach ($settings as $name => $value) {
    $insert->execute([$name, $value]);
}
if (($argv[4] ?? '') !== '') {
    $insert->execute(['ai_gemini_model', $argv[4]]);
}
$_SERVER['HTTP_X_REQUESTED_WITH'] = 'XMLHttpRequest';
$_SERVER['REQUEST_METHOD'] = 'POST';
PHP
    );

    // Run the real endpoint and gate in its own request process. Stub only the paid transport.
    $provider = file_get_contents($root . '/core/ai-provider.php');
    $transport = 'function _snap_ai_post(string $url, string $payload, array $headers): array {';
    if (substr_count($provider, $transport) !== 1) {
        throw new RuntimeException('Could not isolate the connection-test transport.');
    }
    $stub = <<<'PHP'
        fwrite(STDERR, json_encode([
            'path' => parse_url($url, PHP_URL_PATH),
            'payload' => json_decode($payload, true),
        ]) . "\n");
        return ['ok' => true, 'body' => '{"candidates":[{"content":{"parts":[{"text":"OK"}]}}]}'];
PHP;
    file_put_contents($fixture . '/core/ai-provider.php', str_replace($transport, $transport . "\n" . $stub, $provider));

    $cases = [
        ['first-use form inside window', 'form', '1', 3600, true, 'responding correctly'],
        ['saved connection inside window', 'saved', '1', 3600, true, 'responding correctly'],
        // A stale ai_enabled_until from the removed 30-day auto-off must not
        // switch AI off: AI is a one-time setting (Sean, 10 Dec 2026).
        ['form with a stale 30-day stamp stays on', 'form', '1', -3600, true, 'responding correctly'],
        ['saved connection with a stale 30-day stamp stays on', 'saved', '1', -3600, true, 'responding correctly'],
        ['form without consent', 'form', '0', 3600, false, 'accept responsibility'],
        ['saved connection without consent', 'saved', '0', 3600, false, 'accept responsibility'],
        ['no saved or supplied key', 'missing', '1', 3600, false, 'No provider or API key configured'],
    ];

    $cases[] = ['saved deprecated model uses new default', 'saved', '1', 3600, true, 'responding correctly', 'gemini-3.5-flash'];
    $cases[] = ['explicit Hydrogen selection', 'saved', '1', 3600, true, 'responding correctly', 'gemini-4-hydrogen'];
    $cases[] = ['explicit 3.6 Flash selection', 'saved', '1', 3600, true, 'responding correctly', 'gemini-3.6-flash'];

    foreach ($cases as $case) {
        [$label, $mode, $consented, $seconds, $expected, $message] = $case;
        $savedModel = $case[6] ?? '';
        $command = [PHP_BINARY, '-d', 'disable_functions=curl_init', 'smack-ai-test.php',
            $consented, (string)$seconds, $mode, $savedModel];
        $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $fixture);
        if (!is_resource($process)) {
            throw new RuntimeException("Could not run fixture: $label");
        }
        fclose($pipes[0]);
        $output = stream_get_contents($pipes[1]);
        $errors = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $status = proc_close($process);
        $result = json_decode($output, true);
        $text = $result[$expected ? 'message' : 'error'] ?? '';
        if ($status !== 0 || ($result['ok'] ?? null) !== $expected || !str_contains($text, $message)) {
            throw new RuntimeException("$label failed: $output $errors");
        }
        if ($expected) {
            $request = json_decode($errors, true, flags: JSON_THROW_ON_ERROR);
            $model = in_array($savedModel, ['gemini-4-hydrogen', 'gemini-3.6-flash'], true)
                ? $savedModel : 'gemini-3.8-flash';
            $generation = [
                'maxOutputTokens' => 256,
                'thinkingConfig' => ['thinkingLevel' => $model === 'gemini-3.6-flash' ? 'minimal' : 'low'],
            ];
            if ($request['path'] !== "/v1beta/models/$model:generateContent"
                || $request['payload']['generationConfig'] !== $generation
                || count($request['payload']['contents']) !== 1) {
                throw new RuntimeException("$label sent an unexpected Gemini request: $errors");
            }
        } elseif ($errors !== '') {
            throw new RuntimeException("$label attempted provider access: $errors");
        }
        echo "PASS $label\n";
    }
} finally {
    foreach (['smack-ai-test.php', 'core/auth-smack.php', 'core/ai-provider.php', 'core/secret-store.php'] as $file) {
        if (is_file($fixture . '/' . $file)) {
            unlink($fixture . '/' . $file);
        }
    }
    rmdir($fixture . '/core');
    rmdir($fixture);
}

// ===== SNAPSMACK EOF =====
