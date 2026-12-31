// SNAPSMACK_EOF_HEADER
// Trusted, loopback-only UI for the private effect browser proof.

(() => {
    'use strict';

    const get = id => document.getElementById(id);
    const status = get('status');
    const siteOnly = location.pathname === '/site';
    const photo = get('photo');
    let proposal;
    let engine;
    let level = 0;
    let offset = 0;

    async function request(path, body) {
        const response = await fetch(path, body === undefined ? {} : {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify(body),
        });
        if (!response.ok) throw new Error('The fixture could not complete the action.');
        return response.json();
    }

    const invoke = action => async () => {
        try { await action(); } catch (error) { status.textContent = error.message; }
    };
    function display() {
        return { level, offset, intensity: get('intensity').valueAsNumber / 100 };
    }
    function stop() {
        engine?.stop();
        engine = undefined;
    }
    function start(source) {
        stop();
        engine = SnapLocalSkinEngine.start({
            region: get('effect-area'),
            targets: { photo: { element: photo } },
            source,
            runnerUrl: '/runner.html',
            initialEvent: display(),
            canvas: get('drawing'),
            onError: message => { status.textContent = message; },
        });
    }
    function sync(record) {
        status.textContent = !record ? 'No effect installed' : record.enabled ? 'Installed · on' : 'Installed · off';
        get('activate').disabled = !record || record.enabled;
        get('deactivate').disabled = !record?.enabled;
        if (record?.enabled) start(record.source);
        else stop();
    }

    // Test-only observation of the actual BEATBOX analyser. The private effect
    // receives numbers from the host and never sees the player or the web page.
    const readFrequency = AnalyserNode.prototype.getByteFrequencyData;
    AnalyserNode.prototype.getByteFrequencyData = function (bins) {
        readFrequency.call(this, bins);
        level = Math.max(...bins) / 255;
        engine?.display(display());
    };
    get('nudge').onclick = () => { offset += 16; engine?.display(display()); };
    get('intensity').oninput = () => engine?.display(display());
    if (siteOnly) {
        get('owner-controls').hidden = true;
        get('activate').hidden = true;
        get('deactivate').hidden = true;
    } else {
        get('suggest').onclick = invoke(async () => {
            proposal = await request('/fixture-suggest', { words: get('request').value });
            get('reply').textContent = proposal.reply;
            get('preview').disabled = false;
            get('install').disabled = false;
        });
        get('preview').onclick = invoke(() => start(proposal.source));
        get('install').onclick = invoke(async () => sync(await request('/fixture-install', { source: proposal.source })));
        get('activate').onclick = invoke(async () => sync(await request('/fixture-toggle', { enabled: true })));
        get('deactivate').onclick = invoke(async () => sync(await request('/fixture-toggle', { enabled: false })));
    }
    invoke(async () => sync(await request('/fixture-state')))();
})();

// ===== SNAPSMACK EOF =====
