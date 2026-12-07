/**
 * Switches the post editor text tabs and requests an alternate draft on an explicit owner click.
 *
 * SNAPSMACK_EOF_HEADER
 * // ===== SNAPSMACK EOF ===== follows the final closure.
 */
(() => {
    const tabList = document.getElementById('other-side-editor-tabs');
    if (!tabList) return;
    const tabs = Array.from(tabList.querySelectorAll('[role="tab"]'));
    function activate(tab) {
        for (const candidate of tabs) {
            const active = candidate === tab;
            candidate.classList.toggle('active', active);
            candidate.setAttribute('aria-selected', String(active));
            candidate.tabIndex = active ? 0 : -1;
            document.getElementById(candidate.getAttribute('aria-controls')).hidden = !active;
        }
    }
    activate(tabs[0]);
    tabs.forEach((tab, index) => {
        tab.addEventListener('click', () => activate(tab));
        tab.addEventListener('keydown', event => {
            let next;
            if (event.key === 'ArrowLeft' || event.key === 'ArrowRight') next = tabs[1 - index];
            if (event.key === 'Home') next = tabs[0];
            if (event.key === 'End') next = tabs[tabs.length - 1];
            if (!next) return;
            event.preventDefault();
            activate(next);
            next.focus();
        });
    });

    const generate = document.getElementById('other-side-generate');
    const prompt = document.getElementById('other-side-prompt');
    const result = document.getElementById('other-side-result');
    const title = document.getElementById('long-title');
    const body = document.getElementById('long-content');
    const alternateTitle = document.getElementById('alt-post-title');
    const alternateBody = document.getElementById('alt-post-body');
    const csrf = document.querySelector('#long-post-form input[name="csrf_token"]');
    generate.addEventListener('click', async () => {
        if (!prompt.value.trim() || (!title.value.trim() && !body.value.trim())) {
            result.textContent = 'Enter a rewrite prompt and some original post text.';
            return;
        }
        const original = [title.value, body.value, alternateTitle.value, alternateBody.value];
        generate.disabled = true;
        result.textContent = 'Generating draft…';
        try {
            const response = await fetch('smack-other-side-ai.php', {
                method: 'POST',
                headers: { 'X-Requested-With': 'XMLHttpRequest' },
                body: new URLSearchParams({ csrf_token: csrf.value, prompt: prompt.value, title: original[0], body: original[1] })
            });
            const draft = await response.json();
            if (!response.ok) throw new Error(draft.error || 'Could not generate a draft.');
            if (original.some((value, index) => value !== [title, body, alternateTitle, alternateBody][index].value)) {
                result.textContent = 'The editor changed while Gemini was working. Generate again to use the current text.';
                return;
            }
            alternateTitle.value = draft.title;
            alternateBody.value = draft.body;
            result.textContent = 'Draft ready. Review it before saving the post.';
        } catch (error) {
            result.textContent = error instanceof SyntaxError ? 'Could not generate a draft. Reload and try again.' : error.message;
        } finally {
            generate.disabled = false;
        }
    });
})();
// ===== SNAPSMACK EOF =====
