/*
 * Host bridge for a private skin engine. Only the host supplies target elements.
 * SNAPSMACK_EOF_HEADER
 * Last non-empty line must be the canonical SNAPSMACK EOF marker.
 */

(function () {
    'use strict';

    function start({ region, targets, source, initialEvent, canvas, onPaint = () => {}, onFrame = () => {}, onError = () => {} }) {
        const frame = document.createElement('iframe');
        frame.title = 'Local skin engine';
        frame.hidden = true;
        frame.setAttribute('sandbox', 'allow-scripts');
        const channel = new MessageChannel();
        const allowed = new Map();
        const restoreStyle = new Map();
        for (const [name, target] of Object.entries(targets)) {
            if (region.contains(target.element) && target.element !== region) {
                allowed.set(name, { element: target.element });
            }
        }
        const route = window.location.href;
        let active = true;
        let ready = false;
        const drawingTarget = canvas && region.contains(canvas) ? canvas.getContext('bitmaprenderer') : null;
        const startup = setTimeout(() => fail('The local engine did not start.'), 3000);

        function stop() {
            if (!active) return;
            active = false;
            clearTimeout(startup);
            channel.port1.close();
            frame.remove();
            for (const [element, properties] of restoreStyle) {
                for (const [name, value] of properties) element.style[name] = value;
            }
            if (drawingTarget) drawingTarget.transferFromImageBitmap(null);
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
                const messages = {
                    source: 'The AI sent an effect the preview could not start. Try describing it differently.',
                    frame: 'The effect stopped before it could draw the photo. Try describing it differently.',
                    timeout: 'The effect took too long to respond in preview. Try a simpler description.',
                };
                fail(Object.hasOwn(messages, data.reason) ? messages[data.reason] : 'The local preview stopped.');
                return;
            }
            if (data?.kind === 'done') {
                onFrame();
                return;
            }
            if (data?.kind === 'drawing' && data.bitmap instanceof ImageBitmap) {
                if (ready && drawingTarget && region.contains(canvas)) {
                    drawingTarget.transferFromImageBitmap(data.bitmap);
                    onPaint();
                }
                else data.bitmap.close();
                return;
            }
            if (!ready || data?.kind !== 'effect') return;
            const effect = data.effect;
            const target = allowed.get(effect?.target);
            if (!target || !region.contains(target.element)) return;
            // These elements are registered by the host. Never resolve an engine selector.
            if (effect.action === 'visual') {
                const { x, y, scale, brightness, opacity, border, glow } = effect;
                const colour = typeof border === 'string' && /^#[0-9a-f]{6}$/i.test(border) ? border : null;
                const properties = new Map();
                if ([x, y, scale].every(Number.isFinite)) properties.set('transform', `translate(${x}px, ${y}px) scale(${scale})`);
                if (Number.isFinite(brightness)) properties.set('filter', `brightness(${brightness})`);
                if (Number.isFinite(opacity)) properties.set('opacity', String(opacity));
                if (colour) properties.set('borderColor', colour);
                if (colour && Number.isFinite(glow)) properties.set('boxShadow', `0 0 ${glow}px ${colour}`);
                if (!restoreStyle.has(target.element)) restoreStyle.set(target.element, new Map());
                const originals = restoreStyle.get(target.element);
                for (const [name, value] of properties) {
                    if (!originals.has(name)) originals.set(name, target.element.style[name]);
                    target.element.style[name] = value;
                }
                if (properties.size) onPaint();
            }
        };

        frame.addEventListener('load', () => {
            if (!active) return;
            const drawingSize = drawingTarget ? [canvas.width, canvas.height] : null;
            frame.contentWindow.postMessage({ kind: 'start', source, drawingSize }, '*', [channel.port2]);
        }, { once: true });
        frame.src = new URL('private-effect-runner.html', document.baseURI).href;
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
