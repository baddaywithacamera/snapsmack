/**
 * OH SNAP! — AI provider integration
 * v0.1.0
 *
 * A conversation with the configured AI provider about the open skin. The
 * model answers in plain words and, when a change is wanted, sends it along.
 *
 * Every answer is one JSON object, so the words and the change stay apart:
 * { "reply": "...", "overrides": { "--name": "value" }, "user_css": "..." }
 * The words are shown as text. A change is checked and the owner confirms it.
 *
 * Supported providers:
 *   claude  — Anthropic Messages API (claude-sonnet-4-6)
 *   gemini  — Google Generative Language API (gemini-4-hydrogen)
 *   openai  — OpenAI Chat Completions (gpt-4o)
 *   deepseek — DeepSeek Chat Completions (deepseek-chat)
 *   kimi    — Moonshot Kimi Chat Completions (kimi-latest)
 *   ollama  — Local Ollama generate endpoint (configurable model)
 */

/**
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 * Missing or different = truncated/corrupted. Restore before saving.
 */


const OhSnapAI = (() => {

    // System prompt sent to every provider.
    // The skin variable map is injected at call time so the model knows
    // exactly which properties it can control.
    const _systemPromptBase = `You are the design assistant inside OH SNAP!, the SNAPSMACK skin designer.
You talk with a photographer about how their website looks. They are not a programmer.

Answer every message with ONLY one raw JSON object, no code fences:
{"reply":"your answer in plain words","overrides":{"--variable":"value"},"user_css":"optional safe CSS","required_scripts":[],"required_styles":[],"summary":"short description of the change"}

How to talk:
- "reply" is always required. Write it as you would say it: short, plain English, no jargon.
- If they ask a question, answer it in "reply" and leave overrides and user_css empty. Never change the design unless they asked for a change.
- If they ask for a change, send it, and say in "reply" what it will look like. It isn't applied until they agree, so don't say it's done.
- If a request is unclear, ask one short question in "reply" instead of guessing.
- If you can't do something, say so plainly and say what you can do instead.
- Asked what you are, use the facts under "About you". Don't guess at anything you aren't told.

Rules for changes:
- overrides may only use the CSS custom properties listed below, with valid values for their type. If none are listed, use user_css instead.
- user_css is added after the current design. CSS only: no scripts, HTML, url(), @import, backslash escapes, external fonts or remote addresses. Use system fonts and CSS gradients.
- required_scripts and required_styles must be empty arrays in this version.
- Use selectors that exist in the skin's CSS or the markup supplied. Don't invent markup, classes or interactive features.
- The owner sees every change first and can refuse or undo it. You can't push anything to their site.

Available CSS variables for this skin:
`;

    // --- PUBLIC ---

    /**
     * Send a user message and return parsed CSS variable overrides.
     * @param {string} userMessage   The user's chat message
     * @param {Object} variables     The skin's css_variables map (for context)
     * @param {Object} [library]     The shared resources library (asset inventory),
     *                               or null when it isn't cleanly available. When
     *                               given, the model is told what shared engines /
     *                               CSS / fonts exist and how a skin declares them,
     *                               so it stops designing blind. Absent = it is told
     *                               plainly it only has this skin's own variables.
     * @returns {Promise<Object>}    CSS variable overrides { '--var': 'val' }
     */
    async function send(userMessage, variables, library, referenceImage = null, project = null, situation = '') {
        const s        = OhSnapSettings.load();
        const provider = s.ai_provider;

        if (!provider || provider === 'none') {
            throw new Error('No AI provider configured. Open Settings to add an API key.');
        }

        const conversation = (project?.ai_conversation || []).slice(-8);
        const snapshot = {mode:project?.mode, overrides:project?.overrides || {}, user_css:(project?.user_css || '').slice(-30000), base_css:(project?.base_css || '').slice(0,15000)};
        const markup = ['photo','archive','page'].map(kind => window.OH_SNAP_CONTRACT.previews[kind]).join('\n').slice(0,22000);
        const systemPrompt = _systemPromptBase + _formatVariableList(variables)
                           + '\n\nAbout you:\nYou are running as ' + describe(s).label + '.'
                           + '\n\nThis skin:\n' + (situation || 'A new skin, not connected to a site.')
                           + '\n\nCurrent design:\n' + JSON.stringify(snapshot) + '\n\nMarkup of the sample page the preview shows:\n' + markup;
        const validate = async pending => {
            const result = await pending;
            result.overrides = OhSnapPolicy.normalizeOverrides(result.overrides || {}, variables);
            OhSnapPolicy.validateCss(result.user_css || '');
            OhSnapPolicy.validateDependencies(result);
            return result;
        };

        return validate(_request(s, systemPrompt, userMessage, referenceImage, conversation, _parseResult));
    }

    async function privateEffect(words) {
        const settings = OhSnapSettings.load();
        const instructions = [
            'Write one complete private photo effect for the request. Reply with a JSON object containing only a source string.',
            'The string defines exactly function onDisplay(event, paint, canvas). The host calls it every frame. Do not export it, call it yourself, or wrap the source in backticks.',
            'To change the photo, call paint with an object containing action:"visual" and target:"photo". Returning an object or CSS does nothing.',
            'event.level is audio strength (0 to 1), event.time is elapsed seconds, event.moved is the number of Move Photo clicks, and event.intensity is the slider (0 to 1).',
            'Supply only the properties you change. x and y are pixels and require a numeric scale in the same call. brightness defaults to 1; opacity is 0 to 1. border is a six-digit hex colour and glow is a numeric radius in pixels.',
            'The optional drawing canvas supports canvas.getContext("2d"). It starts blank each frame. The worker has no page, DOM, or network access.',
            'Example: green glow that grows with sound. ' + JSON.stringify({
                source: 'function onDisplay(event, paint, canvas) { paint({action:"visual", target:"photo", border:"#40d080", glow:4 + 24 * event.level * event.intensity}); }',
            }),
            'Example: brighten with sound. ' + JSON.stringify({
                source: 'function onDisplay(event, paint, canvas) { paint({action:"visual", target:"photo", brightness:1 + 0.7 * event.level * event.intensity}); }',
            }),
            'Example: move left when Move Photo is clicked. ' + JSON.stringify({
                source: 'function onDisplay(event, paint, canvas) { paint({action:"visual", target:"photo", x:-12 * event.moved, y:0, scale:1}); }',
            }),
            'Write a complete function adapted to the request. If you cannot implement it, reply {"source":""}.',
        ].join('\n');
        return _request(settings, instructions, words, null, [], _parseEffect);
    }

    function _parseEffect(text) {
        const json = text.trim().replace(/^```(?:json)?\s*/i, '').replace(/\s*```$/, '');
        let response;
        try { response = JSON.parse(json); }
        catch { throw privateEffectReplyError('The AI replied without an effect the app could read. Try describing it differently.'); }
        const source = typeof response?.source === 'string'
            ? response.source.trim().replace(/^```(?:javascript|js)?\s*/i, '').replace(/\s*```$/, '').trim()
            : '';
        if (!source) {
            throw privateEffectReplyError('The AI returned no effect. Try a simpler description.');
        }
        return source;
    }

    function privateEffectReplyError(message) {
        const error = new Error(message);
        error.name = 'PrivateEffectReplyError';
        return error;
    }

    function _request(settings, system, words, image, conversation, parse) {
        const common = [settings, system, words, image, conversation, parse];
        switch (settings.ai_provider) {
            case 'claude': return _callClaude(...common);
            case 'gemini': return _callGemini(...common);
            case 'openai': return _callOpenAI(...common);
            case 'deepseek': if (!image) return _callDeepSeek(...common); break;
            case 'kimi': if (!image) return _callKimi(...common); break;
            case 'ollama': if (!image) return _callOllama(...common); break;
            default: throw new Error('Choose an AI provider in Settings first.');
        }
        throw new Error('Choose Claude, Gemini or ChatGPT to include a reference image.');
    }

    // --- PROVIDERS ---

    async function _callClaude(s, system, userMsg, image, conversation, parse) {
        if (!s.claude_key) throw new Error('Claude API key not set. Open Settings.');

        const res = await _fetch('https://api.anthropic.com/v1/messages', {
            method: 'POST',
            headers: {
                'Content-Type':         'application/json',
                'x-api-key':            s.claude_key,
                'anthropic-version':    '2023-06-01',
                'anthropic-dangerous-direct-browser-access': 'true',
            },
            body: JSON.stringify({
                model:      s.claude_model || 'claude-sonnet-4-6',
                max_tokens: 4096,
                system,
                messages: [...conversation, { role: 'user', content: image ? [{ type:'image', source:{ type:'base64', media_type:image.type, data:image.base64 } }, { type:'text', text:userMsg }] : userMsg }],
            }),
        });

        const data = await _readProviderReply(res, 'Claude', parse);

        return parse((data.content || []).map(part => part.text || '').join(''));
    }

    async function _callGemini(s, system, userMsg, image, conversation, parse) {
        if (!s.gemini_key) throw new Error('Gemini API key not set. Open Settings.');

        const url = `https://generativelanguage.googleapis.com/v1beta/models/${encodeURIComponent(s.gemini_model || 'gemini-4-hydrogen')}:generateContent`;

        const res = await _fetch(url, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'x-goog-api-key': s.gemini_key },
            body: JSON.stringify({
                systemInstruction: { parts: [{ text: system }] },
                contents: [...conversation.map(turn=>({role:turn.role==='assistant'?'model':'user',parts:[{text:turn.content}]})), { role: 'user', parts: image ? [{ inlineData:{ mimeType:image.type, data:image.base64 } }, { text:userMsg }] : [{ text: userMsg }] }],
                generationConfig: { maxOutputTokens: 8192, temperature: 0.3, responseMimeType: 'application/json' },
            }),
        });

        const data = await _readProviderReply(res, 'Gemini', parse);

        return parse((data.candidates?.[0]?.content?.parts || []).filter(part => !part.thought).map(part => part.text || '').join(''));
    }

    async function _callOpenAI(s, system, userMsg, image, conversation, parse) {
        if (!s.openai_key) throw new Error('OpenAI API key not set. Open Settings.');

        const res = await _fetch('https://api.openai.com/v1/chat/completions', {
            method: 'POST',
            headers: {
                'Content-Type':  'application/json',
                'Authorization': `Bearer ${s.openai_key}`,
            },
            body: JSON.stringify({
                model:      s.openai_model || 'gpt-4o',
                max_completion_tokens: 4096,
                messages: [
                    { role: 'system', content: system },
                    ...conversation,
                    { role: 'user', content: image ? [{type:'text',text:userMsg},{type:'image_url',image_url:{url:`data:${image.type};base64,${image.base64}`}}] : userMsg },
                ],
            }),
        });

        const data = await _readProviderReply(res, 'OpenAI', parse);

        const text = data.choices?.[0]?.message?.content || '{}';
        return parse(text);
    }

    async function _callDeepSeek(s, system, userMsg, image, conversation, parse) {
        if (!s.deepseek_key) throw new Error('DeepSeek API key not set. Open Settings.');

        const res = await _fetch('https://api.deepseek.com/v1/chat/completions', {
            method: 'POST',
            headers: {
                'Content-Type':  'application/json',
                'Authorization': `Bearer ${s.deepseek_key}`,
            },
            body: JSON.stringify({
                model:      s.deepseek_model || 'deepseek-chat',
                max_tokens: 4096,
                messages: [
                    { role: 'system', content: system },
                    ...conversation, { role: 'user',   content: userMsg },
                ],
            }),
        });

        const data = await _readProviderReply(res, 'DeepSeek', parse);

        const text = data.choices?.[0]?.message?.content || '{}';
        return parse(text);
    }

    async function _callKimi(s, system, userMsg, image, conversation, parse) {
        if (!s.kimi_key) throw new Error('Kimi API key not set. Open Settings.');

        const res = await _fetch('https://api.moonshot.ai/v1/chat/completions', {
            method: 'POST',
            headers: {
                'Content-Type':  'application/json',
                'Authorization': `Bearer ${s.kimi_key}`,
            },
            body: JSON.stringify({
                model:      s.kimi_model || 'kimi-latest',
                max_tokens: 4096,
                messages: [
                    { role: 'system', content: system },
                    ...conversation, { role: 'user',   content: userMsg },
                ],
            }),
        });

        const data = await _readProviderReply(res, 'Kimi', parse);

        const text = data.choices?.[0]?.message?.content || '{}';
        return parse(text);
    }

    async function _callOllama(s, system, userMsg, image, conversation, parse) {
        const endpoint = (s.ollama_endpoint || 'http://localhost:11434').replace(/\/$/, '');
        const model    = s.ollama_model || 'llama3';

        if (!/^https?:\/\/(localhost|127\.0\.0\.1)(:\d+)?$/i.test(endpoint)) throw new Error('Ollama must use a local localhost or 127.0.0.1 endpoint.');
        const effect = parse === _parseEffect;
        const prompt = effect
            ? `${system}\n\nPhoto effect request: ${userMsg}\nReply with the JSON effect object.`
            : [...conversation.map(turn=>`${turn.role}: ${turn.content}`),`user: ${userMsg}`].join('\n');
        const res = await _fetch(`${endpoint}/api/generate`, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({
                model,
                ...(effect ? { format: 'json' } : { system }),
                prompt,
                stream: false,
                options: { num_predict: 4096, temperature: 0.3 },
            }),
        });

        const data = await _readProviderReply(res, 'Ollama', parse);

        const text = data.response || '{}';
        return parse(text);
    }

    // --- UTILS ---
    async function _readProviderReply(response, provider, parse) {
        if (response.ok) return response.json();
        if (parse !== _parseEffect) {
            const data = await response.json();
            const message = provider === 'Ollama' ? data.error : data.error?.message;
            throw new Error(message || `${provider} error ${response.status}`);
        }

        // Only use provider text to choose a reason. Some providers echo their
        // API key, a token or request details here, including inside messages.
        const data = await response.json().catch(() => null);
        const detail = data?.error;
        const reason = (typeof detail === 'string' ? detail : [detail?.code, detail?.type, detail?.status, detail?.message]
            .filter(value => typeof value === 'string').join(' ')).toLowerCase().replace(/_/g, ' ');
        const status = response.status;
        const kimiBilling = provider === 'Kimi' && detail?.type === 'exceeded_current_quota_error';
        let message;
        if (status >= 500) {
            message = `${provider} could not process the request (HTTP ${status}). Try again when the service is responding.`;
        } else if (status === 402 || kimiBilling || /insufficient (quota|balance|credits?)|credit balance|out of credits?|no credits?|billing (not active|required|hard limit)/.test(reason)) {
            message = `${provider} reported a billing or credit problem. Check your account balance and billing settings.`;
        } else if (status === 401 || /invalid (api )?key|api key (invalid|not valid|was rejected)|incorrect api key|invalid authentication/.test(reason)) {
            message = `${provider} rejected the credentials. Check the API key in Settings.`;
        } else if (status === 429 || /rate limit|too many requests/.test(reason)) {
            message = `${provider} is limiting requests. Try again after its rate limit resets.`;
        } else if (status === 403) {
            message = `${provider} refused access. Check that your account can use the selected model.`;
        } else if (status === 404 || /model.{0,80}(not found|does not exist|not available)/.test(reason)) {
            message = `${provider} could not find the requested model or endpoint. Check the model in Settings.`;
        } else {
            message = `${provider} rejected the request (HTTP ${status}). Check your provider settings or account.`;
        }
        const error = new Error(message);
        error.name = 'AiProviderRejectionError';
        throw error;
    }
    async function _fetch(url, options) {
        try { return await fetch(url, {...options, redirect:'error', signal:AbortSignal.timeout(120000)}); }
        catch (error) {
            if (error.name === 'TimeoutError' || error.name === 'AbortError') {
                const timeout = new Error('AI request timed out after two minutes. Your design is unchanged.');
                timeout.name = 'AiRequestTimeoutError';
                throw timeout;
            }
            throw new Error(`AI connection failed: ${error.message}`);
        }
    }

    /**
     * Parse a model response into a CSS override object.
     * Handles raw JSON, JSON wrapped in markdown code fences, etc.
     */
    function _parseResult(text) {
        // Strip markdown code fences if present
        let clean = text.trim();
        clean = clean.replace(/^```(?:json)?\s*/i, '').replace(/\s*```$/, '');

        // Extract the first {...} block in case there's prose around it
        const match = clean.match(/\{[^]*\}/);
        if (!match) {
            if (clean.includes('{')) throw new Error('AI returned no design JSON. Try again; the current design is unchanged.');
            // Some models answer a question in bare words. Words change nothing, so show them.
            return { reply: clean.slice(0, 4000), overrides: {}, user_css: '', required_scripts: [], required_styles: [], summary: '' };
        }

        try {
            const obj = JSON.parse(match[0]);
            if (!obj || Array.isArray(obj) || typeof obj !== 'object') throw new Error('Expected a design object.');
            const rawOverrides = obj.overrides && typeof obj.overrides === 'object' ? obj.overrides : obj;
            // Filter: only CSS custom properties with plausible values
            const safe = {};
            Object.entries(rawOverrides).forEach(([k, v]) => {
                if (typeof k === 'string' && k.startsWith('--')) {
                    safe[k] = v;
                }
            });
            const userCss = typeof obj.user_css === 'string' ? obj.user_css : '';
            const handles = value => Array.isArray(value) ? value.filter(x => typeof x === 'string') : [];
            return { reply: typeof obj.reply === 'string' ? obj.reply.trim().slice(0, 4000) : '', overrides: safe, user_css: userCss, required_scripts: handles(obj.required_scripts), required_styles: handles(obj.required_styles), summary: typeof obj.summary === 'string' ? obj.summary.slice(0,200) : 'AI design' };
        } catch {
            throw new Error('AI returned incomplete or invalid design JSON. Try a smaller change; the current design is unchanged.');
        }
    }

    /**
     * Format the skin's css_variables into a plain-text list for the system prompt.
     */
    function _formatVariableList(variables) {
        if (!variables || !Object.keys(variables).length) {
            return '(no variables declared for this skin)';
        }
        const lines = [];
        Object.entries(variables).forEach(([, groupDef]) => {
            lines.push(`[${groupDef.label || 'Group'}]`);
            Object.entries(groupDef.vars || {}).forEach(([prop, meta]) => {
                lines.push(`  ${prop}  — ${meta.label} (${meta.type}, default: ${meta.default})`);
            });
        });
        return lines.join('\n');
    }

    /**
     * Render the shared resources library into a compact, decision-support block
     * for the system prompt: for each skin-facing engine/helper — what it is, how
     * a skin declares it, and what it depends on — plus the shared CSS and fonts.
     * This is what stops the model designing blind. When the library isn't
     * available it says so plainly, so the model doesn't invent engines it can't see.
     */
    function _formatLibrary(library) {
        if (!library || typeof library !== 'object') {
            return `Shared resources library: NOT AVAILABLE for this site. Do not reference or invent shared engines, fonts or CSS blocks — work only with the CSS variables listed above.`;
        }

        // `engines` is the CURATED skin-facing registry from the server
        // (core/manifest-inventory.php) — only the engines a skin can actually
        // turn on, each with the exact handle it declares in require_scripts. No
        // back-office noise, no guessing the token.
        const engines   = Array.isArray(library.engines) ? library.engines : [];
        const inventory = library.inventory || {};

        const out = ['Shared resources library available (use only exact declared handles in the structured response):'];

        if (engines.length) {
            out.push('Skin engines a skin can turn on (declare the HANDLE shown in the skin manifest "require_scripts"):');
            engines.forEach((e) => {
                const dep      = (e.requires && e.requires.length) ? `  [also needs: ${e.requires.join(', ')}]` : '';
                const settings = e.has_settings ? '  [has adjustable settings]' : '';
                out.push(`  - ${e.handle} — ${e.label || e.purpose}${dep}${settings}`);
            });
        }

        const css = inventory.css || [];
        if (css.length) {
            out.push('Shared CSS blocks:');
            css.forEach((e) => out.push(`  - ${_baseName(e.file)} — ${e.purpose}`));
        }

        const fonts = inventory.fonts || [];
        if (fonts.length) {
            out.push('Fonts (referenced by family name in @font-face / CSS):');
            fonts.forEach((e) => out.push(`  - ${e.family}`));
        }

        return out.join('\n');
    }

    function _baseName(path) {
        return String(path || '').split('/').pop();
    }

    const NAMES = { claude: 'Claude', gemini: 'Gemini', openai: 'ChatGPT', deepseek: 'DeepSeek', kimi: 'Kimi', ollama: 'Ollama' };

    /** Which AI is in use and whether it can answer, in words the panel can print. */
    function describe(s = OhSnapSettings.load()) {
        const name = NAMES[s.ai_provider];
        if (!name) return { ready: false, label: 'no AI', text: 'AI is off. Choose one in Settings.' };
        const model = s[`${s.ai_provider}_model`];
        const label = `${name}, model ${model}`;
        if (s.ai_provider === 'ollama') return { ready: true, label, text: `Using ${label}, on this computer.` };
        return s[`${s.ai_provider}_key`]
            ? { ready: true, label, text: `Using ${label}. Key saved.` }
            : { ready: false, label, text: `${name} is chosen, but it has no key. Add one in Settings.` };
    }

    return { send, describe, privateEffect };

})();
// ===== SNAPSMACK EOF =====
