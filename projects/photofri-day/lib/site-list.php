<?php
/**
 * Block and allow lists: which entries cover a site?
 *
 * Many owners can share one domain, one per folder, so an entry can name one site:
 *
 *   example.com         everything on that domain, as every older entry means
 *   example.com/        only the site at the top of it
 *   example.com/alice   only the site in that folder
 *
 * THREE COPIES, byte for byte, because three programs are installed apart:
 * core/, projects/photoblogs-relay/lib/ and projects/photofri-day/lib/.
 * tests/site-lists-name-one-site-regression.php fails when they differ.
 *
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 */

/** [host, host with an unusual port, folders]. Dots, doubled slashes and %41 are resolved, so one address has one spelling. */
function snap_site_list_parts(string $url): array {
    $u = parse_url($url) ?: [];
    $host = strtolower(rtrim((string)($u['host'] ?? ''), '.'));
    $port = (int)($u['port'] ?? 0);
    $folders = [];
    foreach (explode('/', (string)($u['path'] ?? '')) as $part) {
        $part = rawurldecode($part);
        if ($part === '..') array_pop($folders);
        elseif ($part !== '' && $part !== '.') $folders[] = $part;
    }
    return [$host, in_array($port, [0, 80, 443], true) ? $host : "{$host}:{$port}", $folders];
}

/** The entry that names exactly the site at this address. '' when it has none. */
function snap_site_list_entry(string $site_url): string {
    [$host, $at, $folders] = snap_site_list_parts($site_url);
    return $host === '' ? '' : $at . '/' . implode('/', $folders);
}

/** The entry for the site an actor belongs to. Other software is taken to be at the top of its domain. */
function snap_site_list_actor_site(string $actor_url): string {
    [$host, $at, $folders] = snap_site_list_parts($actor_url);
    if ($host === '') return '';
    $last = count($folders) - 1;
    if ($last >= 0 && $folders[$last] === 'fediverse.php') $folders = array_slice($folders, 0, $last);
    elseif ($ap = array_keys($folders, 'ap', true)) $folders = array_slice($folders, 0, end($ap));
    else $folders = [];
    return $at . '/' . implode('/', $folders);
}

/** Every entry that covers this actor: the domain, its own site, and each folder above it. */
function snap_site_list_keys(string $actor_url): array {
    [$host, $at, $folders] = snap_site_list_parts($actor_url);
    if ($host === '') return [];
    $keys = [$host, $at, snap_site_list_actor_site($actor_url)];
    for ($i = 1; $i <= min(count($folders), 20); $i++) {
        $folder = $at . '/' . implode('/', array_slice($folders, 0, $i));
        array_push($keys, $folder, $folder . '/');   // an entry put in by hand may end in a slash
    }
    return array_values(array_unique($keys));
}

/**
 * For "column IN (?, ?) OR column LIKE ?": every entry that mentions this actor's
 * domain. It can find neighbours too; snap_site_list_covers() decides.
 */
function snap_site_list_lookup(string $actor_url): array {
    [$host, $at] = snap_site_list_parts($actor_url);
    return [$host, $at, $at . '/%'];
}

/** Is one of these stored entries a key? The database ignores capitals; folders do not. */
function snap_site_list_covers(array $entries, array $keys): bool {
    foreach ($entries as $entry) {
        [$host, $rest] = explode('/', trim((string)$entry), 2) + ['', null];
        if (in_array(strtolower($host) . ($rest === null ? '' : '/' . $rest), $keys, true)) return true;
    }
    return false;
}

/** What an owner typed, as an entry. '' when it is not an address. */
function snap_site_list_typed(string $typed): string {
    $typed = (string)preg_replace('#^https?://#i', '', trim($typed));
    if (!preg_match('#^[^\s/?\#@]+(/[^\s?\#]*)?$#u', $typed)) return '';
    if (!str_contains($typed, '/')) return strtolower(rtrim($typed, '.'));
    $entry = snap_site_list_entry('https://' . $typed);
    return strlen($entry) > 255 ? '' : $entry;
}
// ===== SNAPSMACK EOF =====
