// SNAPSMACK_EOF_HEADER: the final line is the canonical EOF marker.

(() => {
    const received = document.getElementById('network-alert-receipts');
    const sites = document.getElementById('network-alert-verified-sites');
    const count = document.getElementById('network-alert-verified-count');
    const status = document.getElementById('network-alert-live-status');
    if (!received || !sites || !count || !status) {
        return;
    }

    async function refresh() {
        if (!document.hidden) {
            try {
                const response = await fetch('sc-network-alert.php?live=1', {
                    cache: 'no-store',
                    headers: { Accept: 'application/json' }
                });
                if (!response.ok || response.redirected) {
                    throw new Error('Central did not return the active report window.');
                }
                const snapshot = await response.json();
                const rows = snapshot.sites.map(site => {
                    const row = document.createElement('li');
                    row.textContent = `${site.site_url} · ${site.reports} verified reports`;
                    return row;
                });
                received.textContent = `${snapshot.received} receipts in the last ${snapshot.window_minutes} minutes.`;
                count.textContent = rows.length;
                sites.replaceChildren(...rows);
                status.textContent = '';
            } catch {
                status.textContent = 'Recent reports could not refresh. Showing the last available data.';
            }
        }
        setTimeout(refresh, 10000);
    }
    setTimeout(refresh, 10000);
})();

// ===== SNAPSMACK EOF =====
