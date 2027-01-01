// SNAPSMACK_EOF_HEADER
// Private-effect preview and local storage, independent of the skin project.

(() => {
    'use strict';
    const byId = suffix => document.getElementById('private-effect-' + suffix);
    const dialog = document.getElementById('private-effect');
    const status = byId('status');
    const audio = byId('audio');
    const storeKey = 'ohsnap_private_effect';
    const noVisibleChange = 'The effect is running but has not changed the preview yet.';
    let source = '';
    let description = '';
    let engine;
    let tick;
    let moved = 0;
    let audioUrl;
    let context;
    let analyser;
    let samples;

    function stop() {
        cancelAnimationFrame(tick);
        engine?.stop();
        engine = undefined;
        byId('stop').disabled = true;
    }

    function preview() {
        stop();
        moved = 0;
        status.textContent = 'Previewing on this computer.';
        engine = SnapLocalSkinEngine.start({
            region: byId('stage'),
            targets: { photo: { element: byId('photo') } },
            canvas: byId('drawing'),
            source,
            onPaint: () => {
                byId('save').disabled = false;
                if (status.textContent === noVisibleChange) status.textContent = 'Previewing on this computer.';
            },
            onFrame: () => {
                if (byId('save').disabled && status.textContent === 'Previewing on this computer.') {
                    status.textContent = noVisibleChange;
                }
            },
            onError: message => {
                stop();
                byId('save').disabled = true;
                status.textContent = message;
            },
        });
        byId('stop').disabled = false;
        const started = performance.now();
        function frame(now) {
            const time = (now - started) / 1000;
            let level = 0.5 + 0.5 * Math.sin(time * 3);
            if (audioUrl) {
                level = 0;
                if (analyser && !audio.paused) {
                    analyser.getFloatTimeDomainData(samples);
                    const power = samples.reduce((sum, value) => sum + value * value, 0);
                    level = Math.sqrt(power / samples.length);
                }
            }
            engine?.display({ level, time, moved, intensity: byId('intensity').valueAsNumber / 100 });
            if (engine) tick = requestAnimationFrame(frame);
        }
        tick = requestAnimationFrame(frame);
    }

    function showSaved() {
        const records = JSON.parse(localStorage.getItem(storeKey) || '[]');
        const saved = Array.isArray(records) ? records : [];
        byId('saved').replaceChildren(new Option('Choose an effect', ''));
        saved.forEach((effect, index) => byId('saved').add(new Option(effect.description, String(index))));
        return saved;
    }

    function loadSaved(effect) {
        if (typeof effect?.source !== 'string' || typeof effect.description !== 'string') return;
        stop();
        source = effect.source;
        description = effect.description;
        byId('words').value = description;
        byId('preview').disabled = false;
        byId('save').disabled = true;
        status.textContent = 'This saved private effect is ready to preview.';
    }

    document.querySelectorAll('[data-open-private-effect]').forEach(button => {
        button.addEventListener('click', () => {
            try {
                const saved = showSaved();
                if (!source && saved.length) {
                    byId('saved').value = String(saved.length - 1);
                    loadSaved(saved.at(-1));
                }
            } catch { status.textContent = 'The saved effects could not be loaded.'; }
            dialog.showModal();
        });
    });

    byId('saved').addEventListener('change', () => {
        const selected = byId('saved').value;
        if (selected === '') return;
        try {
            loadSaved(showSaved()[Number(selected)]);
            byId('saved').value = selected;
        } catch { status.textContent = 'The saved effect could not be loaded.'; }
    });

    byId('form').addEventListener('submit', async event => {
        event.preventDefault();
        const words = byId('words').value.trim();
        if (!words || byId('make').disabled) return;
        byId('make').disabled = true;
        status.textContent = 'Making your private effect…';
        try {
            const next = await OhSnapAI.privateEffect(words);
            stop();
            source = next;
            description = words;
            byId('saved').value = '';
            byId('save').disabled = true;
            byId('preview').disabled = false;
            status.textContent = 'Your effect is ready to preview.';
        } catch (error) {
            const settings = OhSnapAI.describe();
            if (error?.name === 'PrivateEffectReplyError' || error?.name === 'AiProviderRejectionError') {
                status.textContent = error.message;
            } else if (error?.name === 'AiRequestTimeoutError') {
                status.textContent = 'The AI took too long to answer. Try again when the provider is ready.';
            } else {
                status.textContent = settings.ready
                    ? 'The AI did not send back an effect. Check the provider connection or try again.'
                    : settings.text;
            }
        } finally { byId('make').disabled = false; }
    });

    byId('preview').addEventListener('click', preview);
    byId('stop').addEventListener('click', () => {
        stop();
        audio.pause();
        status.textContent = 'Preview stopped.';
    });
    byId('move').addEventListener('click', () => { moved++; });
    byId('save').addEventListener('click', () => {
        try {
            const saved = showSaved();
            const existing = saved.findIndex(effect => effect.source === source && effect.description === description);
            if (existing === -1) saved.push({ source, description });
            localStorage.setItem(storeKey, JSON.stringify(saved));
            showSaved();
            byId('saved').value = String(existing === -1 ? saved.length - 1 : existing);
            status.textContent = 'Kept on this computer. Your skin and site are unchanged.';
        } catch { status.textContent = 'The effect could not be saved on this computer.'; }
    });

    byId('file').addEventListener('change', event => {
        const file = event.target.files[0];
        if (!file) return;
        audio.pause();
        if (audioUrl) URL.revokeObjectURL(audioUrl);
        audioUrl = URL.createObjectURL(file);
        audio.src = audioUrl;
        audio.hidden = false;
    });
    audio.addEventListener('play', async () => {
        try {
            if (!context) {
                context = new AudioContext();
                analyser = context.createAnalyser();
                samples = new Float32Array(analyser.fftSize);
                const input = context.createMediaElementSource(audio);
                input.connect(analyser);
                input.connect(context.destination);
            }
            await context.resume();
        } catch { status.textContent = 'Audio analysis is unavailable. The effect can still be previewed without a file.'; }
    });

    dialog.addEventListener('close', () => {
        stop();
        audio.pause();
        if (audioUrl) {
            audio.removeAttribute('src');
            audio.load();
            URL.revokeObjectURL(audioUrl);
            audioUrl = undefined;
            audio.hidden = true;
            byId('file').value = '';
        }
    });
})();

// ===== SNAPSMACK EOF =====
