<?php
declare(strict_types=1);
// SNAPSMACK_EOF_HEADER: the final line is the canonical EOF marker.

/** Check the public routes an unauthenticated Fediverse peer would use. */
function sv_discovery_diagnostic(array $settings): array
{
    $base = trim((string)($settings['site_url'] ?? ''));
    $parts = parse_url($base);
    if (!sv_enabled($settings)) {
        return array_fill(0, 2, 'Could not check while federation is disabled.');
    }
    if (!$parts || empty($parts['host']) || !in_array($parts['scheme'] ?? '', ['http', 'https'], true)
        || array_intersect(['user', 'pass', 'query', 'fragment'], array_keys($parts))) {
        return array_fill(0, 2, 'Could not check. Review the configured site address.');
    }

    $actor = sv_actor_url($settings);
    $account = 'acct:' . sv_handle($settings) . '@' . $parts['host'];
    $base = sv_base($settings);
    $routes = [$base . '.well-known/webfinger?resource=' . rawurlencode($account), $base . 'ap/actor'];
    $results = [];
    foreach ($routes as $index => $url) {
        // Explicit empty settings keep this request unsigned and avoid sending owner credentials.
        $document = sv_fetch_ap($url, []);
        if ($document === null) {
            $status = sv_last_fetch_status();
            if ($status === 404 || $status === 410) {
                $results[] = 'HTTP ' . $status . '. The public route was not found. Review the rewrite rules.';
            } elseif ($status !== 0) {
                $results[] = 'Could not check. The server returned HTTP ' . $status . '.';
            } elseif (str_starts_with(sv_last_fetch_error(), 'non-JSON/')) {
                $results[] = 'The route responded without a JSON document. Review the rewrite rules.';
            } else {
                $results[] = 'Could not check. The server could not read this public route.';
            }
            continue;
        }

        if ($index === 0) {
            $found = false;
            foreach ((array)($document['links'] ?? []) as $link) {
                if (is_array($link) && ($link['rel'] ?? null) === 'self' && ($link['href'] ?? null) === $actor) {
                    $found = true;
                    break;
                }
            }
            $results[] = $found && is_string($document['subject'] ?? null) && $document['subject'] !== ''
                ? 'WebFinger returned this site’s actor link.'
                : 'WebFinger responded but did not return this site’s actor link.';
        } else {
            $results[] = ($document['id'] ?? null) === $actor && !empty($document['type'])
                ? 'The public route returned this site’s ActivityPub actor.'
                : 'The public route responded but did not return this site’s ActivityPub actor.';
        }
    }
    return $results;
}
// ===== SNAPSMACK EOF =====
