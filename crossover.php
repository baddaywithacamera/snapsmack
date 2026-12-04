<?php
/**
 * SNAPSMACK - THE OTHER SIDE: alternate text for a crossed-over page
 * (1015D, ticket A; design room 12206, Muse PASS 12216).
 *
 * GET /crossover.php?r=p12.t,c3.n,...  ->  {"p12.t": {"text": "..."}, ...}
 *
 * ss-engine-crossover.js asks for this when a visitor types FAUXLIVIA, about
 * ten seconds before the page crosses (room 11981), never at page load. It
 * answers only:
 *   - when the active skin's manifest declares "crossover": true -- on any
 *     other skin this address is an ordinary missing page, like any other;
 *   - for references whose entity is publicly visible right now
 *     (snapsmack_alternate_visible): a draft's or a scheduled post's
 *     alternate never leaves the server;
 *   - with alternates only. A reference with none is absent and the page
 *     keeps its original text there.
 *
 * Public by design (the words are public once crossed), so it carries no
 * cookie, no session and no owner data, and is kept out of search.
 */

/**
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 */

require_once __DIR__ . '/core/db.php';
require_once __DIR__ . '/core/skin-manifest.php';
require_once __DIR__ . '/core/alternates.php';

$_xo_settings = $pdo->query('SELECT setting_key, setting_val FROM snap_settings')->fetchAll(PDO::FETCH_KEY_PAIR);
$_xo_skin = preg_replace('/[^a-z0-9_-]/', '', strtolower((string)($_xo_settings['active_skin'] ?? '')));
$_xo_manifest = $_xo_skin !== '' ? snapsmack_load_manifest(__DIR__ . '/skins/' . $_xo_skin . '/manifest.json') : [];
$_xo_method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));

if (!snapsmack_crossover_enabled(is_array($_xo_manifest) ? $_xo_manifest : []) || !in_array($_xo_method, ['GET', 'HEAD'], true)) {
    // Not a crossover site: answer exactly as any missing page does.
    $_GET = ['name' => 'crossover'];
    $_POST = [];
    require __DIR__ . '/index.php';
    exit;
}

require_once __DIR__ . '/core/parser.php';
require_once __DIR__ . '/core/trusted-html.php';
$_xo_parser = new SnapSmack($pdo);
$_xo_refs = array_filter(array_map('trim', explode(',', substr((string)($_GET['r'] ?? ''), 0, 16000))));
$_xo_out = snapsmack_alternates_resolve($pdo, $_xo_refs, $_xo_settings,
    static fn(string $body): string => snap_wrap_bare_paragraphs($_xo_parser->parseContent($body)));

header('Content-Type: application/json; charset=utf-8');
header('X-Robots-Tag: noindex, nofollow');
header('Cache-Control: public, max-age=60');
header('X-Content-Type-Options: nosniff');
echo json_encode((object)$_xo_out, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
// ===== SNAPSMACK EOF =====
