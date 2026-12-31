/*
 * Host bridge for a private skin engine. Only the host supplies target elements.
 * SNAPSMACK_EOF_HEADER
 * Last non-empty line must be the canonical SNAPSMACK EOF marker.
 */

(function () {
    'use strict';

    function start({ region, targets, source, runnerUrl, initialEvent, onError = () => {} }) {
        const frame = document.createElement('iframe');
        frame.title = 'Local skin engine';
        frame.hidden = true;
        frame.setAttribute('sandbox', 'allow-scripts');
        const channel = new MessageChannel();
        const allowed = new Map();
        for (const [name, target] of Object.entries(targets)) {
            if (region.contains(target.element) && target.element !== region) {
                allowed.set(name, { element: target.element, classes: new Set(target.classes || []) });
            }
        }
        const route = window.location.href;
        let active = true;
        let ready = false;
        const startup = setTimeout(() => fail('The local engine did not start.'), 3000);

        function stop() {
            if (!active) return;
            active = false;
            clearTimeout(startup);
            channel.port1.close();
            frame.remove();
        }

        function fail(message) {
            stop();
            onError(message);
        }

        channel.port1.onmessage = ({ data }) => {
            if (!active || !region.isConnected || window.location.href !== route) {
                stop();
                return;
            }
            if (data?.kind === 'ready') {
                ready = true;
                clearTimeout(startup);
                if (initialEvent !== undefined) channel.port1.postMessage({ kind: 'display', event: initialEvent });
                return;
            }
            if (data?.kind === 'error') {
                fail('The local engine stopped.');
                return;
            }
            if (!ready || data?.kind !== 'effect') return;
            const effect = data.effect;
            const target = allowed.get(effect?.target);
            if (!target || !region.contains(target.element)) return;
            // These elements are registered by the host. Never resolve an engine selector.
            if (effect.action === 'text' && typeof effect.value === 'string' && effect.value.length <= 500) {
                target.element.textContent = effect.value;
            } else if (effect.action === 'class' && target.classes.has(effect.value) && typeof effect.enabled === 'boolean') {
                target.element.classList.toggle(effect.value, effect.enabled);
            }
        };

        frame.addEventListener('load', () => {
            if (active) frame.contentWindow.postMessage({ kind: 'start', source }, '*', [channel.port2]);
        }, { once: true });
        frame.src = runnerUrl;
        document.body.append(frame);

        return {
            stop,
            display(event) {
                if (active && ready) channel.port1.postMessage({ kind: 'display', event });
            },
        };
    }

    window.SnapLocalSkinEngine = Object.freeze({ start });
})();

// ===== SNAPSMACK EOF =====
