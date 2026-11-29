<?php
declare(strict_types=1);

/**
 * Legacy Fediverse Gateway URL.
 *
 * SNAPSMACK_EOF_HEADER
 * Last non-empty line must be the canonical SNAPSMACK EOF marker.
 */

$query = (string)($_SERVER['QUERY_STRING'] ?? '');
header('Location: gateway.php' . ($query !== '' ? '?' . $query : ''), true, 301);
exit;

// ===== SNAPSMACK EOF =====
