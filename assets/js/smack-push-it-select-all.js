// Select all / none for the hub Push It page's CHOOSE BLOGS list.
// SNAPSMACK_EOF_HEADER
// Last non-empty line must be the JavaScript SNAPSMACK EOF marker.
// SS-1821 (Sean, PM 13730): one tick sends to every
// blog listed. Copied from the batch select on smack-manage.php: the header box
// sets every row, and shows part-ticked when only some rows are ticked.
(function () {
    var all = document.getElementById('push-spokes-all');
    if (!all) return;
    var count = document.getElementById('fleet-selected-count');
    var rows = function () { return document.querySelectorAll('input[name="spoke_ids[]"]'); };
    function sync() {
        var boxes = rows(), ticked = 0;
        boxes.forEach(function (cb) { if (cb.checked) ticked++; });
        all.checked = boxes.length > 0 && ticked === boxes.length;
        all.indeterminate = ticked > 0 && ticked < boxes.length;
        if (count) count.textContent = ticked + ' selected';
    }
    all.addEventListener('change', function () {
        rows().forEach(function (cb) { cb.checked = all.checked; });
        sync();
    });
    rows().forEach(function (cb) { cb.addEventListener('change', sync); });
    sync();
})();
// ===== SNAPSMACK EOF =====
