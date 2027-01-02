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

/**
 * [host, host with an unusual port, path]. core/api-site-scope.php uses this too, and
 * the desktop tools have the same rule in tools/_shared/snap_home.py.
 * tools/_shared/tests/fixtures/site-addresses.json holds the two together:
 * http and https decide which port is usual, %61 is "a" but %2F stays as it is, and
 * folders keep their capitals. A name without http:// or https:// keeps its port.
 */
function snap_site_list_parts(string $url): array {
    $url = (string)preg_replace('/[?#].*$/s', '', trim($url));
    $scheme = preg_match('#^([a-z][a-z0-9+.-]*)://#i', $url, $m) ? strtolower($m[1]) : '';
    $u = parse_url($scheme === '' ? "https://{$url}" : $url) ?: [];
    $host = strtolower(rtrim((string)($u['host'] ?? ''), '.'));
    $port = $u['port'] ?? null;
    if ($port === (['http' => 80, 'https' => 443][$scheme] ?? null)) $port = null;
    $path = (string)preg_replace_callback('/%([0-9a-f]{2})|[^a-z0-9\/:@!$&\'()*+,;=._~%-]/i', static function (array $m): string {
        if (!isset($m[1])) return sprintf('%%%02X', ord($m[0]));
        $char = chr((int)hexdec($m[1]));
        return preg_match('/^[a-z0-9._~-]$/iD', $char) ? $char : strtoupper($m[0]);
    }, (string)($u['path'] ?? ''));
    return [$host, $port === null ? $host : "{$host}:{$port}", $path];
}

/** An address as it is saved and compared: the domain in small letters, everything after it as given. */
function snap_site_list_address(string $url): string {
    return (string)preg_replace_callback('#^(https?://)([^/?\#@]*@)?([^/?\#]*)#i',
        static fn(array $m): string => strtolower($m[1]) . $m[2] . strtolower($m[3]), trim($url));
}

/**
 * A document or activity from another server, with every account address in it written
 * that way. Used where one arrives, so an account is saved and compared in one spelling.
 * Post addresses are left exactly as they came.
 */
function snap_site_list_accounts(array $doc): array {
    $account = static function ($value) {
        if (is_string($value)) return snap_site_list_address($value);
        if (is_string($value['id'] ?? null)) $value['id'] = snap_site_list_address($value['id']);
        return $value;
    };
    $actor = $doc['actor'] ?? null;
    $actor = is_array($actor) ? ($actor['id'] ?? null) : $actor;
    $object = $doc['object'] ?? null;
    if (is_array($object)) {
        // "This account has changed" or "is gone": the object is the account itself.
        if ($actor !== null && ($object['id'] ?? null) === $actor) $object = $account($object);
        $doc['object'] = snap_site_list_accounts($object);
    } elseif (is_string($object) && $object === $actor) {
        $doc['object'] = $account($object);
    }
    foreach (['actor', 'attributedTo'] as $field) {
        $value = $doc[$field] ?? null;
        if (is_array($value) && isset($value[0])) $doc[$field] = array_map($account, $value);
        elseif (is_string($value) || is_array($value)) $doc[$field] = $account($value);
    }
    // An account's own document, and the owner named beside its key.
    if (isset($doc['inbox'], $doc['id'])) $doc = $account($doc);
    if (isset($doc['publicKeyPem'], $doc['owner']) && is_string($doc['owner'])) $doc['owner'] = $account($doc['owner']);
    if (is_array($doc['publicKey'] ?? null) && is_string($doc['publicKey']['owner'] ?? null)) {
        $doc['publicKey']['owner'] = $account($doc['publicKey']['owner']);
    }
    return $doc;
}

/** The entry that names exactly the site at this address. '' when it has none. */
function snap_site_list_entry(string $site_url): string {
    [$host, $at, $path] = snap_site_list_parts($site_url);
    if ($host === '') return '';
    $path = rtrim($path, '/');
    if (preg_match('#^(.*)/[^/]*\.php$#i', $path, $m)) $path = $m[1];
    return $at . ($path === '' ? '/' : $path);
}

/** The folders a path really reaches: /bob/../alice and //alice are both alice. */
function snap_site_list_folders(string $path): array {
    $folders = [];
    foreach (explode('/', $path) as $part) {
        if ($part === '..') array_pop($folders);
        elseif ($part !== '' && $part !== '.') $folders[] = $part;
    }
    return $folders;
}

/**
 * The entry for the site an actor belongs to. Other software is taken to be at the
 * top of its domain.
 */
function snap_site_list_actor_site(string $actor_url): string {
    [$host, $at, $path] = snap_site_list_parts($actor_url);
    if ($host === '') return '';
    $folders = snap_site_list_folders($path);
    $last = count($folders) - 1;
    if ($last >= 0 && $folders[$last] === 'fediverse.php') $folders = array_slice($folders, 0, $last);
    elseif ($ap = array_keys($folders, 'ap', true)) $folders = array_slice($folders, 0, end($ap));
    else $folders = [];
    return $at . '/' . implode('/', $folders);
}

/** Every entry that covers this actor: its whole domain, or its own site. Never a site in a folder above it. */
function snap_site_list_keys(string $actor_url): array {
    [$host, $at] = snap_site_list_parts($actor_url);
    return $host === '' ? [] : array_values(array_unique([$host, $at, snap_site_list_actor_site($actor_url)]));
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
        if (in_array(snap_site_list_typed((string)$entry), $keys, true)) return true;
    }
    return false;
}

/** What an owner typed, as an entry. '' when it is not an address. */
function snap_site_list_typed(string $typed): string {
    if (!preg_match('#^(https?://)?[^\s/?\#@]+(/[^\s?\#]*)?$#iu', trim($typed), $m)) return '';
    $entry = snap_site_list_entry($typed);
    [$at, $path] = explode('/', $entry, 2) + ['', ''];
    // Read as an actor's address is, or the entry would quietly never match.
    $entry = $at === '' ? '' : (isset($m[2]) ? $at . '/' . implode('/', snap_site_list_folders($path)) : $at);   // no slash: everybody on the domain
    return strlen($entry) > 255 ? '' : $entry;
}
/**
 * An entry as the database keeps it. Its columns ignore capitals, but /Alice and /alice
 * can be two owners, so a folder's capitals are kept as %41 to %5A, which every reader
 * here already takes as the letter. '' when it is too long to save: the block lists
 * tell entries apart by their first 190 characters (uq_pc_block, uq_ap_block), so a new
 * one is always shorter than that. Entries already saved are read at any length.
 */
function snap_site_list_stored(string $entry): string {
    [$at, $path] = explode('/', $entry, 2) + ['', null];
    if ($path !== null) {
        $at .= '/' . preg_replace_callback('/%[0-9A-F]{2}|[A-Z]/', static fn(array $m): string => $m[0][0] === '%' ? $m[0] : sprintf('%%%02X', ord($m[0])), $path);
    }
    return strlen($at) > 189 ? '' : $at;
}

/** A stored entry as an owner reads it. */
function snap_site_list_shown(string $stored): string {
    return snap_site_list_typed($stored) ?: $stored;
}
// ===== SNAPSMACK EOF =====
