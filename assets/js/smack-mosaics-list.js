// Delete a mosaic from the Mosaics list (smack-mosaics.php).
// SNAPSMACK_EOF_HEADER
// Last non-empty line must be the JavaScript SNAPSMACK EOF marker.
// Moved unchanged from an inline <script> in smack-mosaics.php (SS-1824), so the
// owner-visible word could read smackcodes without adding an inline block.
window.deleteMosaic = function (id) {
    if (!confirm('Delete mosaic #' + id + '? Any [mosaic:' + id + '] smackcodes will stop rendering.')) return;
    var xhr = new XMLHttpRequest();
    xhr.open('POST', 'smack-mosaics.php', true);
    xhr.setRequestHeader('Content-Type',     'application/x-www-form-urlencoded');
    xhr.setRequestHeader('X-Requested-With', 'XMLHttpRequest');
    xhr.onload = function () { location.reload(); };
    xhr.send('action=delete_mosaic&mosaic_id=' + id);
};
// ===== SNAPSMACK EOF =====
