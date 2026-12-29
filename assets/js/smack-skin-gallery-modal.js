/**
 * Skin Gallery details and screenshot previews on the authenticated admin page.
 * SNAPSMACK_EOF_HEADER: preserve the final SNAPSMACK EOF marker.
 */
(function () {
    'use strict';

    const data = document.getElementById('skin-modal-data');
    const modal = document.getElementById('skin-modal-overlay');
    if (!data || !modal) return;

    const skins = JSON.parse(data.textContent);
    const close = modal.querySelector('[data-close-skin-details]');
    const dismiss = document.getElementById('sm-dismiss');
    const lightbox = document.getElementById('skin-gallery-lightbox');
    const lightboxImage = lightbox.querySelector('img');
    const lightboxLabel = document.getElementById('skin-gallery-lightbox-label');
    const closePreview = lightbox.querySelector('button');
    let selectedCard = null;
    let selectedShot = null;

    function safeLink(value) {
        if (typeof value !== 'string' || value.trim() === '') return null;
        try {
            const url = new URL(value, document.baseURI);
            return (url.protocol === 'https:' || url.protocol === 'http:') && !url.username && !url.password
                ? url.href
                : null;
        } catch {
            return null;
        }
    }

    function label(text, className) {
        const span = document.createElement('span');
        span.className = className;
        span.textContent = text;
        return span;
    }

    function renderScreenshots(screenshots) {
        const strip = document.getElementById('sm-screenshots');
        strip.replaceChildren();
        for (const screenshot of screenshots) {
            const src = safeLink(screenshot.src);
            if (!src) continue;

            const button = document.createElement('button');
            button.type = 'button';
            button.className = 'skin-gallery-shot';
            const img = document.createElement('img');
            img.src = src;
            img.alt = screenshot.label;
            img.loading = 'lazy';
            button.append(img, label(screenshot.label, 'skin-gallery-shot-label'));
            button.addEventListener('click', () => {
                selectedShot = button;
                lightboxImage.src = src;
                lightboxImage.alt = screenshot.label;
                lightboxLabel.textContent = screenshot.label;
                lightbox.hidden = false;
                closePreview.focus();
            });
            strip.append(button);
        }
        if (!strip.childElementCount) {
            strip.append(label('No Preview Available', 'skin-gallery-no-preview'));
        }
    }

    function renderBadges(skin) {
        const badges = document.getElementById('sm-badges');
        const status = skin.status === 'stable' || skin.status === 'beta' ? skin.status : 'other';
        badges.replaceChildren(label(skin.status.toUpperCase(), 'skin-gallery-badge skin-gallery-badge-' + status));
        if (skin.is_active) badges.append(label('ACTIVE', 'skin-gallery-badge skin-gallery-badge-active'));
        else if (skin.installed) badges.append(label('INSTALLED', 'skin-gallery-badge skin-gallery-badge-installed'));
    }

    function renderMeta(skin) {
        const meta = document.getElementById('sm-meta');
        meta.textContent = 'BY ' + skin.author.toUpperCase();
        const demo = safeLink(skin.demo_url);
        if (!demo) return;

        const link = document.createElement('a');
        link.className = 'skin-gallery-demo';
        link.href = demo;
        link.target = '_blank';
        link.rel = 'noopener';
        link.textContent = 'LIVE DEMO';
        meta.append(' | ', link);
    }

    function renderCapabilities(features) {
        const caps = document.getElementById('sm-caps');
        caps.replaceChildren();
        function add(name, enabled = true) {
            caps.append(label(name, enabled ? 'skin-gallery-cap skin-gallery-cap-enabled' : 'skin-gallery-cap'));
        }
        add('LANDING PAGE', Boolean(features.has_landing));
        if (features.instagram_mode) add('INSTAGRAM MODE');
        if (features.carousel) add('CAROUSEL');
        if (features.supports_wall) add('PHOTO WALL');
        for (const mode of features.post_modes || ['image']) add(mode.toUpperCase() + ' POSTS');
        for (const layout of features.archive_layouts || []) add(layout.toUpperCase());
        for (const item of features.community || []) add(item.toUpperCase());
    }

    function showDetails(card) {
        if (!Object.hasOwn(skins, card.dataset.skinDetails)) return;
        const skin = skins[card.dataset.skinDetails];
        selectedCard = card;
        document.getElementById('sm-name').textContent = skin.name;
        document.getElementById('sm-version').textContent = 'v' + skin.version;
        document.getElementById('sm-desc').textContent = skin.description;
        renderScreenshots(skin.screenshots);
        renderBadges(skin);
        renderMeta(skin);
        renderCapabilities(skin.features || {});
        modal.classList.remove('d-none');
        close.focus();
    }

    function hideDetails() {
        modal.classList.add('d-none');
        if (selectedCard) selectedCard.focus();
    }

    function hidePreview() {
        lightbox.hidden = true;
        lightboxImage.removeAttribute('src');
        if (selectedShot) selectedShot.focus();
    }

    for (const card of document.querySelectorAll('[data-skin-details]')) {
        card.addEventListener('click', event => {
            if (!event.target.closest('.skin-card-actions, .ss-nav, .ss-dot')) showDetails(card);
        });
        card.addEventListener('keydown', event => {
            if (event.target === card && (event.key === 'Enter' || event.key === ' ')) {
                event.preventDefault();
                showDetails(card);
            }
        });
    }
    close.addEventListener('click', hideDetails);
    dismiss.addEventListener('click', hideDetails);
    modal.addEventListener('click', event => {
        if (event.target === modal) hideDetails();
    });
    lightbox.addEventListener('click', hidePreview);
    document.addEventListener('keydown', event => {
        if (event.key !== 'Escape') return;
        if (!lightbox.hidden) hidePreview();
        else if (!modal.classList.contains('d-none')) hideDetails();
    });
})();
// ===== SNAPSMACK EOF =====
