<?php
/**
 * SNAPSMACK - display image limits (SS-1151)
 *
 * Sean, 5 December 2026: "uploads to snapsmack are for display purposes. if it
 * is not a high res download then 4000 pixels on the long side." The hard
 * ceiling is 4000×4000 = 16 megapixels, "the maximum MP we'll take for now".
 * Full-resolution originals for download go to Drive or B2, never here.
 *
 * ONE place, so they can be changed later and so the browser (which offers to
 * scale a larger photo down before it is uploaded) and the server (which
 * refuses anything over the ceiling before decoding it) can never disagree.
 */

if (!defined('SNAPSMACK_DISPLAY_MAX_EDGE')) define('SNAPSMACK_DISPLAY_MAX_EDGE', 4000);
if (!defined('SNAPSMACK_MAX_DECODE_PIXELS')) define('SNAPSMACK_MAX_DECODE_PIXELS', 16000000);

/** The limits as the admin page hands them to the browser. */
function snapsmack_image_limits_json(): string
{
    return (string)json_encode(['maxEdge' => (int)SNAPSMACK_DISPLAY_MAX_EDGE, 'maxPixels' => (int)SNAPSMACK_MAX_DECODE_PIXELS]);
}
// ===== SNAPSMACK EOF =====
