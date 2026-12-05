<?php
/**
 * SNAPSMACK - the archive's multi-select filter, for the strict path (SS-1290)
 *
 * Codex 13365/13366, curbappeal (NEW HORIZON 1.3.45 / 1015D) and a signed
 * 1.3.46 fixture: clicking a category sends ?f[]=cat:N, gets 200, and the
 * listing does not change. The filter bar builds f[] tokens; the strict front
 * controller forwarded only the scalar ?cat= / ?album=, so every f[] selection
 * was dropped on the floor. The legacy ?cat=2 link still filtered.
 *
 * THIS IS archive.php's PARSER, MOVED, not a new one (archive.php around line
 * 250, present since 71780ef0). Same tokens -- cat:N, alb:N, col:N, usr:N --
 * same positive-id rule, same legacy ?author= fallback. The matching SQL moved
 * with it into SnapPublicRepository::archiveFilterScope(), with archive.php's
 * AND logic: a photograph must satisfy every selection to appear.
 *
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 */

/**
 * @return array{cat:int[],alb:int[],col:int[],usr:int[]}
 */
function snapsmack_archive_filter_tokens(array $get): array
{
    $out = ['cat' => [], 'alb' => [], 'col' => [], 'usr' => []];
    $raw = $get['f'] ?? [];
    if (is_array($raw)) {
        foreach ($raw as $token) {
            if (!is_string($token)) continue;
            if (preg_match('/^(cat|alb|col|usr):(\d+)$/', trim($token), $m)) {
                $id = (int)$m[2];
                if ($id > 0 && !in_array($id, $out[$m[1]], true)) $out[$m[1]][] = $id;
            }
        }
    }
    // archive.php's legacy single-select fallback for the photographer. The
    // strict path already forwards ?cat= and ?album= as category_id/album_id.
    if (empty($out['usr']) && isset($get['author']) && (int)$get['author'] > 0) {
        $out['usr'][] = (int)$get['author'];
    }
    return $out;
}
// ===== SNAPSMACK EOF =====
