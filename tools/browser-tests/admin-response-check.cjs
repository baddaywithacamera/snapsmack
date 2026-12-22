// SNAPSMACK_EOF_HEADER: keep the canonical final line.
'use strict';

const assert = require('node:assert/strict');

function assertAdminResponseBody(text, route) {
    assert.ok(text.trim(), `${route} returned an empty body`);
    const phpError = /(?:^|\n)\s*(?:PHP\s+)?(?:(?:Fatal error|Parse error)\s*:|Uncaught (?:[A-Za-z]*Error|[A-Za-z]*Exception)\b)/i;
    assert.ok(!phpError.test(text), `${route} rendered a PHP error`);
}

module.exports = { assertAdminResponseBody };

// ===== SNAPSMACK EOF =====
