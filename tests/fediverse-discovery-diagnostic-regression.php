<?php
declare(strict_types=1);
// SNAPSMACK_EOF_HEADER: the final line is the canonical EOF marker.

// Stub only the already established federation helpers. No external requests.
function sv_enabled(array $settings): bool { return $settings['fediverse_enabled'] === '1'; }
function sv_base(array $settings): string { return rtrim($settings['site_url'], '/') . '/'; }
function sv_handle(array $settings): string { return $settings['fediverse_handle']; }
function sv_actor_url(array $settings): string { return sv_base($settings) . 'ap/actor'; }
function sv_fetch_ap(string $url, ?array $settings = null): ?array
{
    if ($settings !== []) throw new RuntimeException('Public diagnostic must run unsigned.');
    $GLOBALS['requests'][] = $url;
    $GLOBALS['last_response'] = array_shift($GLOBALS['responses']);
    return $GLOBALS['last_response'][0];
}
function sv_last_fetch_status(): int { return $GLOBALS['last_response'][1]; }
function sv_last_fetch_error(): string { return $GLOBALS['last_response'][2]; }

require __DIR__ . '/../core/fediverse-discovery-diagnostic.php';

function discovery_check(bool $ok, string $message): void
{
    if (!$ok) throw new RuntimeException($message);
    echo "PASS $message\n";
}

$settings = ['site_url' => 'https://fixture.invalid/photos', 'fediverse_handle' => 'photo', 'fediverse_enabled' => '1'];
$actor = 'https://fixture.invalid/photos/ap/actor';
$validWebfinger = ['subject' => 'acct:photo@alias.invalid', 'links' => [['rel' => 'self', 'href' => $actor]]];
$validActor = ['id' => $actor, 'type' => 'Person'];
$cases = [
    'both public routes report this site' => [[$validWebfinger, 0, ''], [$validActor, 0, ''], 'returned this site', 'returned this site'],
    'missing WebFinger does not mask a working actor route' => [[null, 404, ''], [$validActor, 0, ''], 'HTTP 404', 'returned this site'],
    'unexpected documents are reported' => [[['links' => null], 0, ''], [['id' => 'https://other.invalid/ap/actor'], 0, ''], 'did not return', 'did not return'],
    'HTML response is reported as non-JSON' => [[null, 0, 'non-JSON/non-object body (Syntax error)'], [$validActor, 0, ''], 'without a JSON document', 'returned this site'],
    'failed connection and rejected HTTP are inconclusive' => [[null, 0, 'transport error'], [null, 403, ''], 'Could not check', 'Could not check'],
];
foreach ($cases as $name => [$webfinger, $actorResponse, $webfingerText, $actorText]) {
    $GLOBALS['requests'] = [];
    $GLOBALS['responses'] = [$webfinger, $actorResponse];
    [$discovery, $profile] = sv_discovery_diagnostic($settings);
    discovery_check(str_contains($discovery, $webfingerText) && str_contains($profile, $actorText), $name);
    discovery_check($GLOBALS['requests'] === [
        'https://fixture.invalid/photos/.well-known/webfinger?resource=acct%3Aphoto%40fixture.invalid', $actor,
    ], 'requests the two public routes below the configured base URL');
}

$GLOBALS['requests'] = [];
$disabled = array_replace($settings, ['fediverse_enabled' => '0']);
discovery_check(str_contains(sv_discovery_diagnostic($disabled)[0], 'disabled'), 'disabled federation is not reported as broken');
foreach (['', 'not a URL', 'https://user:pass@fixture.invalid/', 'https://fixture.invalid/?a=1'] as $invalid) {
    discovery_check(str_contains(sv_discovery_diagnostic(array_replace($settings, ['site_url' => $invalid]))[0], 'Could not check'),
        'invalid configured URL is not requested');
}
discovery_check($GLOBALS['requests'] === [], 'disabled or invalid setup makes no requests');

$page = file_get_contents(__DIR__ . '/../smack-sv-followers.php');
discovery_check(str_contains($page, "\$_SERVER['REQUEST_METHOD'] === 'POST' && (\$_POST['action'] ?? '') === 'check_discovery_routes'")
    && str_contains($page, 'name="action" value="check_discovery_routes"'), 'the existing diagnostic runs only on explicit submission');
discovery_check(strpos($page, "require_once 'core/auth-smack.php'") < strpos($page, 'sv_discovery_diagnostic('),
    'the discovery diagnostic runs after admin authentication');
// ===== SNAPSMACK EOF =====
