/**
 * SNAPSMACK - the hub's UPDATE ALL BEHIND run
 *
 * Reads the sites to update from data-behind-ids on #update-all-form, updates them one at
 * a time and shows the progress in #update-progress-live. Every site ends in exactly one
 * count: updated, nothing to update, with warnings, or failed.
 *
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 */
/* UPDATE ALL BEHIND - client-driven sequential run (0.7.452).
   Was: one POST looped every behind-spoke server-side at up to 120s of
   cURL each. At ~18 spokes that can exceed max_execution_time and die
   mid-loop - the spokes already done stay done, but the operator sees
   no result at all and cannot tell what completed.
   Now: the browser drives ONE spoke per request against the same
   single-spoke AJAX endpoint that already existed, so nothing times
   out, one dead spoke cannot take the batch down, and progress shows. */
(function () {
    var form = document.getElementById("update-all-form");
    if (!form || !window.fetch) return;   // no JS/fetch -> plain POST still works
    var live = document.getElementById("update-progress-live");
    var btn  = form.querySelector("button[type='submit']");
    var ids;
    try { ids = JSON.parse(form.getAttribute("data-behind-ids") || "[]"); }
    catch (e) { ids = []; }
    if (!ids.length) return;

    // SS-1284: warnCount is its own tally. A spoke that updated but could
    // not refresh its SMACKBACK baseline is NOT an "ok" — counting it as
    // one produced "Finished — N updated, 0 failed" in green over a fleet
    // that was about to false-breach.
    var total = ids.length, done = 0, okCount = 0, currentCount = 0, warnCount = 0, failCount = 0;
    var warnLines = [];
    var queue = ids.slice();

    function esc(v) {
        var d = document.createElement("div");
        d.textContent = (v == null) ? "" : String(v);
        return d.innerHTML;
    }
    function rowMark(id, colour) {
        var row = document.getElementById("spoke-row-" + id);
        if (row) row.style.outline = colour ? ("2px solid " + colour) : "";
    }
    function paint(current) {
        if (!live) return;
        var pct = Math.round((done / total) * 100);
        live.innerHTML =
            '<div style="margin-bottom:6px;font-size:0.85rem;letter-spacing:1px;">' +
              'UPDATING ' + Math.min(done + 1, total) + ' OF ' + total +
              (current ? ' &mdash; ' + esc(current) : '') +
              '  <span class="text-muted">(' + okCount +
              ' updated, ' + currentCount + ' with nothing to update, ' + warnCount + ' with warnings, ' + failCount + ' failed)</span></div>' +
            '<div style="height:6px;background:rgba(255,255,255,0.12);border-radius:3px;overflow:hidden;">' +
              '<div style="height:100%;width:' + pct + '%;background:var(--accent,#00d4d4);transition:width .2s;"></div>' +
            '</div>';
    }
    function finish() {
        if (btn) btn.textContent = "DONE";   // stays disabled; reload via the link
        if (live) {
            // SS-1284: a run with warnings is never alert-success, and the
            // warned spokes are listed by name with their reason. An amber
            // row outline and a hidden tooltip under a green "0 failed"
            // banner is exactly the kind of reassuring summary that let a
            // live site go into LOCKOUT without anyone noticing.
            var cls = failCount ? "alert-error" : (warnCount ? "alert-warning" : "alert-success");
            // Wording is deliberately neutral (PM ruling, SS-1284). The
            // earlier shouted wording overstated it: the update itself
            // succeeded and the files are correct. What is wrong is the
            // integrity BOOKKEEPING, and the per-spoke warn_detail is the
            // place that says which — baseline not refreshed, or package
            // missing. A summary that shouts does not help the operator
            // decide anything; the detail line does.
            var body = 'Finished &mdash; ' + okCount + ' updated, '
                     + currentCount + ' with nothing to update, '
                     + warnCount + ' with warnings, ' + failCount + ' failed.';
            if (warnCount) {
                body += '<div style="margin-top:8px;"><strong>These spokes updated with SMACKBACK '
                      + 'warnings:</strong><ul style="margin:6px 0 0 18px;">';
                for (var i = 0; i < warnLines.length; i++) {
                    body += '<li>' + warnLines[i] + '</li>';
                }
                body += '</ul></div>';
            }
            body += ' <a href="#" onclick="location.reload();return false;">Reload</a> to refresh the board.';
            live.innerHTML = '<div class="alert ' + cls + '">' + body + '</div>';
        }
    }
    function next() {
        if (!queue.length) { finish(); return; }
        var id  = queue.shift();
        var row = document.getElementById("spoke-row-" + id);
        var nm  = (row && row.cells[0]) ? row.cells[0].textContent.trim() : ("#" + id);
        rowMark(id, "var(--accent,#00d4d4)");
        paint(nm);

        var fd = new FormData();
        fd.append("push_update", "1");
        fd.append("spoke_id", id);

        fetch(window.location.href, {
            method: "POST",
            body: fd,
            credentials: "same-origin",
            headers: { "X-Requested-With": "XMLHttpRequest" }
        })
        .then(function (r) { return r.json(); })
        .then(function (d) {
            var res = (d && d.results && d.results[0]) || {};
            if (res.ok && res.warn) {
                // SS-1284: the update landed, but the spoke told us its
                // SMACKBACK baseline was not refreshed (or the package
                // vanished at finalize). It WILL false-breach on its next
                // verify. It is counted separately from ok, named in the
                // final summary, and the summary is not alert-success —
                // an outline and a tooltip are not a report.
                warnCount++;
                warnLines.push('<strong>' + esc(nm) + '</strong> &mdash; '
                    + esc(res.warn_detail || "Updated, but the SMACKBACK baseline was not refreshed. See SS-1284."));
                rowMark(id, "var(--warning,#e08c00)");
                var vw = document.getElementById("spoke-ver-" + id);
                if (vw && res.to) vw.textContent = String(res.to).replace(/^[^0-9]+/, "");
                var rw = document.getElementById("spoke-row-" + id);
                if (rw) rw.title = res.warn_detail || "Updated, but the SMACKBACK baseline was not refreshed. See SS-1284.";
            } else if (res.ok && res.status === "already_current") {
                // It answered, and has nothing newer on its track: not an update.
                currentCount++;
                rowMark(id, "");
            } else if (res.ok) {
                okCount++;
                rowMark(id, "var(--success,#2e9e4f)");
                var vc = document.getElementById("spoke-ver-" + id);
                if (vc && res.to) vc.textContent = String(res.to).replace(/^[^0-9]+/, "");
            } else {
                failCount++;
                rowMark(id, "var(--danger,#c0392b)");
            }
        })
        .catch(function () {
            failCount++;
            rowMark(id, "var(--danger,#c0392b)");
        })
        .then(function () { done++; paint(null); next(); });
    }

    form.addEventListener("submit", function (e) {
        e.preventDefault();
        if (btn) { btn.disabled = true; btn.textContent = "UPDATING\u2026"; }
        paint(null);
        next();
    });
})();
// ===== SNAPSMACK EOF =====
