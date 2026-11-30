/**
 * Skin gallery details and screenshot lightbox on the authenticated admin page.
 * SNAPSMACK_EOF_HEADER: preserve the final SNAPSMACK EOF marker.
 */
var skinModalData = JSON.parse(document.getElementById('skin-modal-data').textContent);

function openSkinModal(slug) {
    var skin = skinModalData[slug];
    if (!skin) return;

    document.getElementById('sm-name').textContent = skin.name;
    document.getElementById('sm-version').textContent = 'v' + skin.version;

    // Screenshots side by side
    var ssHtml = '';
    if (skin.screenshots.length > 0) {
        skin.screenshots.forEach(function(s) {
            ssHtml += '<div style="flex:1;position:relative;aspect-ratio:16/9;overflow:hidden;cursor:pointer;" onclick="openScreenshotLightbox(\'' + s.src.replace(/'/g, "\\'") + '\',\'' + s.label.replace(/'/g, "\\'") + '\')">' +
                '<img src="' + s.src + '" alt="' + s.label + '" style="width:100%;height:100%;object-fit:contain;display:block;" loading="lazy">' +
                '<div style="position:absolute;bottom:0;left:0;right:0;background:rgba(0,0,0,0.6);color:var(--text, #fff);font-size:0.65rem;text-transform:uppercase;letter-spacing:1px;padding:4px 8px;text-align:center;">' + s.label + '</div>' +
                '</div>';
        });
    } else {
        ssHtml = '<div style="flex:1;aspect-ratio:16/9;display:flex;align-items:center;justify-content:center;color:var(--text-muted, #555);font-size:0.8rem;text-transform:uppercase;letter-spacing:2px;">No Preview Available</div>';
    }
    document.getElementById('sm-screenshots').innerHTML = ssHtml;

    // Badges
    var badges = '';
    var statusClass = skin.status === 'stable' ? 'color:#4caf50;border-color:#4caf50;' :
                      skin.status === 'beta' ? 'color:#ff9800;border-color:#ff9800;' :
                      'color:#999;border-color:#666;';
    badges += '<span style="font-size:0.7rem;text-transform:uppercase;letter-spacing:1px;padding:2px 8px;border:1px solid;border-radius:3px;' + statusClass + '">' + skin.status.toUpperCase() + '</span>';
    if (skin.is_active) badges += '<span style="font-size:0.7rem;text-transform:uppercase;letter-spacing:1px;padding:2px 8px;border:1px solid;border-radius:3px;color:var(--link, #4a9eff);border-color:var(--link, #4a9eff);">ACTIVE</span>';
    else if (skin.installed) badges += '<span style="font-size:0.7rem;text-transform:uppercase;letter-spacing:1px;padding:2px 8px;border:1px solid;border-radius:3px;color:var(--text-muted, #888);border-color:var(--border, #555);">INSTALLED</span>';
    document.getElementById('sm-badges').innerHTML = badges;

    // Description
    document.getElementById('sm-desc').textContent = skin.description;

    // Meta
    var meta = 'BY ' + skin.author.toUpperCase();
    if (skin.demo_url) meta += ' | <a href="' + skin.demo_url + '" target="_blank" rel="noopener" style="color:var(--accent, #4a9eff);">LIVE DEMO</a>';
    document.getElementById('sm-meta').innerHTML = meta;

    // Capabilities
    var f = skin.features || {};
    var caps = '';
    function cap(label, val, good) {
        var style = good ? 'background:rgba(76,175,80,0.15);color:#4caf50;border:1px solid rgba(76,175,80,0.3);' :
                           'background:rgba(128,128,128,0.1);color:#888;border:1px solid rgba(128,128,128,0.2);';
        return '<span style="font-size:0.7rem;padding:3px 10px;border-radius:3px;' + style + '">' + label + '</span>';
    }

    caps += cap('LANDING PAGE', f.has_landing, f.has_landing);
    if (f.instagram_mode) caps += cap('INSTAGRAM MODE', true, true);
    if (f.carousel) caps += cap('CAROUSEL', true, true);
    if (f.supports_wall) caps += cap('PHOTO WALL', true, true);

    // Post modes
    var modes = f.post_modes || ['image'];
    modes.forEach(function(m) { caps += cap(m.toUpperCase() + ' POSTS', true, true); });

    // Archive layouts
    (f.archive_layouts || []).forEach(function(l) { caps += cap(l.toUpperCase(), true, true); });

    // Community
    (f.community || []).forEach(function(c) { caps += cap(c.toUpperCase(), true, true); });

    document.getElementById('sm-caps').innerHTML = caps;

    // Actions placeholder (view-only for now)
    document.getElementById('sm-actions').innerHTML = '<button onclick="closeSkinModal()" style="padding:8px 20px;background:var(--bg-secondary, #333);border:1px solid var(--border, #444);border-radius:4px;color:var(--text-primary, #ccc);cursor:pointer;">CLOSE</button>';

    document.getElementById('skin-modal-overlay').style.display = 'block';
    document.addEventListener('keydown', skinModalEsc);
}

function closeSkinModal() {
    document.getElementById('skin-modal-overlay').style.display = 'none';
    document.removeEventListener('keydown', skinModalEsc);
}
function skinModalEsc(e) { if (e.key === 'Escape') closeSkinModal(); }

function openScreenshotLightbox(src, label) {
    var lb = document.getElementById('ss-lightbox');
    if (!lb) {
        lb = document.createElement('div');
        lb.id = 'ss-lightbox';
        lb.style.cssText = 'position:fixed;inset:0;z-index:99999;background:rgba(0,0,0,0.92);display:flex;align-items:center;justify-content:center;cursor:zoom-out;';
        lb.innerHTML = '<img id="ss-lightbox-img" style="max-width:95vw;max-height:95vh;object-fit:contain;display:block;box-shadow:0 0 60px rgba(0,0,0,0.8);" src="" alt="">' +
                       '<div id="ss-lightbox-label" style="position:fixed;bottom:24px;left:50%;transform:translateX(-50%);color:var(--text, #fff);font-size:0.7rem;text-transform:uppercase;letter-spacing:2px;background:rgba(0,0,0,0.5);padding:4px 14px;border-radius:3px;pointer-events:none;"></div>';
        lb.addEventListener('click', closeScreenshotLightbox);
        document.body.appendChild(lb);
    }
    document.getElementById('ss-lightbox-img').src = src;
    document.getElementById('ss-lightbox-img').alt = label || '';
    document.getElementById('ss-lightbox-label').textContent = label || '';
    lb.style.display = 'flex';
    document.addEventListener('keydown', ssLightboxEsc);
}
function closeScreenshotLightbox() {
    var lb = document.getElementById('ss-lightbox');
    if (lb) lb.style.display = 'none';
    document.removeEventListener('keydown', ssLightboxEsc);
}
function ssLightboxEsc(e) { if (e.key === 'Escape') closeScreenshotLightbox(); }

// Prevent button/form clicks inside skin cards from opening the modal
document.querySelectorAll('.skin-card-actions, .skin-card-actions button, .skin-card-actions form, .ss-nav, .ss-dot').forEach(function(el) {
    el.addEventListener('click', function(e) { e.stopPropagation(); });
});
// ===== SNAPSMACK EOF =====
