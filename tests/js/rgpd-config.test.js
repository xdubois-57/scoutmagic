// Isolated JavaScript unit test — jsdom DOM only. No PHP server, no MySQL,
// no network: fetch is mocked and the site-wide toast
// (window.ScoutMagicToast, loaded by base.html.twig in production) is
// stubbed.
//
// Exercises the REAL public/assets/js/rgpd-config.js (imported below, never
// reimplemented) on top of the real api.js envelope. The file is an IIFE
// that wires itself against the DOM present at import time, so every test
// builds its fixture first and imports afterwards — the
// tests/js/finance-receipts.js pattern.
//
// Since the RGPD chantier's IT-07 the page has no modes, and since issue
// #1756 one document box: the draft when there is one, the text in force
// otherwise. What is left for JavaScript is the editor's « Enregistrer le
// brouillon » and the AI draft's background run; « Publier », « Abandonner »
// and « Réinitialiser » are plain forms.
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

function jsonResponse(data) {
    return Promise.resolve({ ok: true, status: 200, json: () => Promise.resolve(data) });
}

async function settle() {
    // A macrotask hop drains the whole microtask queue first — the
    // ScoutMagicApi envelope adds promise layers a fixed number of
    // Promise.resolve() awaits kept undercounting.
    await new Promise((resolve) => setTimeout(resolve, 0));
}

/**
 * @param {{running?: boolean, ai?: boolean, draftToken?: string}} [options]
 *        `running`: the server says a run is in flight, rendered as an
 *        attribute so the page is right on its first paint; `ai`: the AI is
 *        available; `draftToken`: the token of the draft the box shows, ''
 *        when it shows the text in force
 */
function buildDom({ running = false, ai = true, draftToken = '' } = {}) {
    document.head.innerHTML = '<meta name="csrf-token" content="tok">';
    document.body.innerHTML = `
        <section id="rgpd-document" data-draft-token="${draftToken}">
            <button id="edit-content-btn">Modifier</button>
            <div class="rich-text-field-preview rich-text" id="rgpd-current-text"><p>Texte actuel.</p></div>
        </section>
        <details id="ai-prompt-card" data-generation-running="${running ? '1' : '0'}">
            <summary><span class="badge ${running ? '' : 'd-none'}" id="ai-prompt-busy">Brouillon en cours de rédaction</span></summary>
            ${ai ? '<textarea id="ai-prompt"></textarea><button id="generate-btn">Proposer un brouillon</button><span id="generate-status"></span>' : '<p>Indisponible</p>'}
        </details>
        <div id="richTextEditorModal">
            <div id="richTextEditorContent"></div>
            <div class="modal-footer"><button id="richTextEditorSave">Enregistrer</button></div>
        </div>
    `;
}

/** @param {{running?: boolean, ai?: boolean, draftToken?: string}} [options] */
async function boot(options) {
    buildDom(options);
    vi.resetModules();
    await import('../../public/assets/js/api.js');
    // The shared rich-text toolbox: this page grafts its own save button
    // onto the shared modal (issue #306).
    await import('../../public/assets/js/rich-text-link.js');
    await import('../../public/assets/js/rgpd-config.js');
}

/** Every URL fetch was called with, in order. */
function fetchedUrls() {
    return fetch.mock.calls.map((call) => call[0]);
}

/** The parsed JSON body of the fetch call at `index`. */
function bodyOf(index) {
    return JSON.parse(fetch.mock.calls[index][1].body);
}

const realLocation = window.location;
let reload;

beforeEach(() => {
    vi.resetModules();
    vi.restoreAllMocks();
    global.fetch = vi.fn(() => jsonResponse({ success: true, content: '<p>Enregistré.</p>', draft_token: 'new' }));
    window.ScoutMagicToast = { show: vi.fn() };
    window.ScoutMagicConfirm = { ask: vi.fn(() => Promise.resolve(true)) };
    delete window.bootstrap;
    // jsdom cannot navigate: the page's reload is observed instead.
    reload = vi.fn();
    delete window.location;
    window.location = /** @type {any} */ ({ ...realLocation, reload });
});

afterEach(() => {
    window.location = realLocation;
});

describe('rgpd-config.js: no modes any more', () => {
    it('wires no mode radio and asks nothing on load', async () => {
        await boot();
        await settle();

        expect(document.querySelector('input[name="mode"]')).toBeNull();
        expect(fetch).not.toHaveBeenCalled();
        expect(reload).not.toHaveBeenCalled();
    });

    it('still wires the editor when the AI is unavailable', async () => {
        await boot({ ai: false });
        document.getElementById('edit-content-btn').dispatchEvent(new Event('click'));

        expect(document.getElementById('richTextEditorContent').innerHTML).toBe('<p>Texte actuel.</p>');
        expect(document.getElementById('rgpd-modal-save')).not.toBeNull();
    });
});

describe('rgpd-config.js: « Modifier » saves a draft, never the policy', () => {
    /** @param {{draftToken?: string}} [options] */
    async function openEditor(options) {
        await boot(options);
        document.getElementById('edit-content-btn').dispatchEvent(new Event('click'));
    }

    it('loads the preview into the editor and swaps the modal\'s save button for its own', async () => {
        await openEditor();

        expect(document.getElementById('richTextEditorContent').innerHTML).toBe('<p>Texte actuel.</p>');
        expect(document.getElementById('richTextEditorSave').style.display).toBe('none');
        expect(document.getElementById('rgpd-modal-save').style.display).toBe('inline-block');
    });

    // The label says what the button does: it saves the draft, and
    // publishing has its own button (issue #1756).
    it('labels its button « Enregistrer le brouillon »', async () => {
        await openEditor();

        expect(document.getElementById('rgpd-modal-save').textContent).toBe('Enregistrer le brouillon');
    });

    // Tables survive the round trip into the editor: they are kept by the
    // server, so the editor must not flatten them on opening (issue #1756).
    it('opens the editor on a table without flattening it', async () => {
        buildDom();
        document.getElementById('rgpd-current-text').innerHTML
            = '<table><tbody><tr><th scope="row">Donnée</th><td>Finalité</td></tr></tbody></table>';
        vi.resetModules();
        await import('../../public/assets/js/api.js');
        await import('../../public/assets/js/rich-text-link.js');
        await import('../../public/assets/js/rgpd-config.js');

        document.getElementById('edit-content-btn').dispatchEvent(new Event('click'));

        const editor = document.getElementById('richTextEditorContent');
        expect(editor.querySelector('table th[scope="row"]')?.textContent).toBe('Donnée');
        expect(editor.querySelector('table td')?.textContent).toBe('Finalité');
    });

    it('sends the token of the draft it replaces, and \'\' when there is none', async () => {
        await openEditor({ draftToken: 'abc' });
        document.getElementById('rgpd-modal-save').dispatchEvent(new Event('click'));
        await settle();
        expect(bodyOf(0).draft_token).toBe('abc');

        global.fetch.mockClear();
        await openEditor();
        document.getElementById('rgpd-modal-save').dispatchEvent(new Event('click'));
        await settle();
        expect(bodyOf(0).draft_token).toBe('');
    });

    it('keeps the token the server answered with', async () => {
        await openEditor({ draftToken: 'abc' });

        document.getElementById('rgpd-modal-save').dispatchEvent(new Event('click'));
        await settle();

        expect(document.getElementById('rgpd-document').dataset.draftToken).toBe('new');
    });

    it('posts only the content — no mode — and repaints with what the SERVER stored (issue #306)', async () => {
        const sent = '<div><h1>Titre</h1><span style="font-weight: bold">Gras</span></div>';
        const stored = '<h2>Titre</h2>Gras';
        global.fetch = vi.fn(() => jsonResponse({ success: true, content: stored }));
        await openEditor();
        document.getElementById('richTextEditorContent').innerHTML = sent;

        document.getElementById('rgpd-modal-save').dispatchEvent(new Event('click'));
        await settle();

        expect(fetchedUrls()).toEqual(['/config/rgpd/save']);
        // Canonical on the way out (issue #844): the stray wrapper and the
        // styled span go, the text stays.
        expect(bodyOf(0).content).toContain('Titre');
        expect(bodyOf(0).content).toContain('Gras');
        expect(bodyOf(0).content).not.toContain('style=');
        expect(bodyOf(0)).not.toHaveProperty('mode');
        expect(document.getElementById('rgpd-current-text').innerHTML).toBe(stored);
    });

    it('reloads once saved: the page then shows the draft with « Publier » above it', async () => {
        await openEditor();

        document.getElementById('rgpd-modal-save').dispatchEvent(new Event('click'));
        await settle();

        expect(reload).toHaveBeenCalledTimes(1);
    });

    it('a refused save leaves the box and the editor as they were, and says why', async () => {
        global.fetch = vi.fn(() => jsonResponse({ success: false, error: 'Le texte est vide.' }));
        await openEditor();
        document.getElementById('richTextEditorContent').innerHTML = '<p>Mon brouillon.</p>';

        document.getElementById('rgpd-modal-save').dispatchEvent(new Event('click'));
        await settle();

        expect(document.getElementById('rgpd-current-text').innerHTML).toBe('<p>Texte actuel.</p>');
        expect(document.getElementById('richTextEditorContent').innerHTML).toBe('<p>Mon brouillon.</p>');
        expect(document.getElementById('rgpd-modal-save').style.display).toBe('inline-block');
        expect(window.ScoutMagicToast.show).toHaveBeenCalledWith('Le texte est vide.', { variant: 'error' });
        expect(reload).not.toHaveBeenCalled();
    });

    // The server sanitises; until it has answered, the page shows nothing
    // of what was typed (review of #1715).
    it('paints nothing into the preview before the server has answered', async () => {
        let answer;
        global.fetch = vi.fn(() => new Promise((resolve) => { answer = resolve; }));
        await openEditor();
        document.getElementById('richTextEditorContent').innerHTML = '<img src="x" onerror="alert(1)">';

        document.getElementById('rgpd-modal-save').dispatchEvent(new Event('click'));
        await settle();

        expect(document.getElementById('rgpd-current-text').innerHTML).toBe('<p>Texte actuel.</p>');
        answer({ ok: true, status: 200, json: () => Promise.resolve({ success: true, content: '<p>Nettoyé.</p>' }) });
        await settle();
        expect(document.getElementById('rgpd-current-text').innerHTML).toBe('<p>Nettoyé.</p>');
    });

    it('puts the modal\'s own save button back for whoever opens it next', async () => {
        await openEditor();

        document.getElementById('rgpd-modal-save').dispatchEvent(new Event('click'));
        await settle();

        expect(document.getElementById('richTextEditorSave').style.display).toBe('inline-block');
        expect(document.getElementById('rgpd-modal-save').style.display).toBe('none');
    });
});

describe('rgpd-config.js: « Proposer un brouillon »', () => {
    it('queues with the trimmed instructions and re-enables itself on a refusal', async () => {
        global.fetch = vi.fn(() => jsonResponse({ success: false, error: 'Aucun connecteur IA actif.' }));
        await boot();
        /** @type {HTMLTextAreaElement} */ (document.getElementById('ai-prompt')).value = '  Groupe Facebook  ';
        const btn = /** @type {HTMLButtonElement} */ (document.getElementById('generate-btn'));

        btn.click();
        expect(btn.disabled).toBe(true);
        await settle();

        expect(fetchedUrls()).toEqual(['/config/rgpd/generate']);
        expect(bodyOf(0)).toMatchObject({ prompt: 'Groupe Facebook' });
        expect(btn.disabled).toBe(false);
        expect(document.getElementById('generate-status').textContent).toContain('Aucun connecteur IA actif.');
    });

    it('reports an invalid server response rather than an empty error line', async () => {
        global.fetch = vi.fn(() => Promise.reject(new Error('offline')));
        await boot();

        document.getElementById('generate-btn').click();
        await settle();

        expect(document.getElementById('generate-status').textContent)
            .toContain('Erreur : réponse serveur invalide.');
    });

    // A finished draft is shown by the server beside the text in force: the
    // script never paints it into the published text's preview.
    it('reloads to show the draft once the run reports done, leaving the published text alone', async () => {
        global.fetch = vi.fn((url) => (String(url).includes('/status')
            ? jsonResponse({ success: true, running: false, status: 'done', content: '<p>Brouillon.</p>' })
            : jsonResponse({ success: true, queued: true })));
        await boot();

        document.getElementById('generate-btn').click();
        await settle();

        expect(fetchedUrls()).toEqual(['/config/rgpd/generate', '/config/rgpd/generate/status']);
        expect(reload).toHaveBeenCalledTimes(1);
        expect(document.getElementById('rgpd-current-text').innerHTML).toBe('<p>Texte actuel.</p>');
    });

    // The superadmin may be writing in the editor when the run finishes: a
    // reload there would lose the text (review of #1715). It waits for the
    // editor to close.
    it('does not reload over an open editor, and reloads once it is closed', async () => {
        global.fetch = vi.fn((url) => (String(url).includes('/status')
            ? jsonResponse({ success: true, running: false, status: 'done' })
            : jsonResponse({ success: true, queued: true })));
        await boot();
        const modal = document.getElementById('richTextEditorModal');
        document.getElementById('edit-content-btn').dispatchEvent(new Event('click'));
        modal.classList.add('show');
        document.getElementById('richTextEditorContent').innerHTML = '<p>En cours d\'écriture.</p>';

        document.getElementById('generate-btn').click();
        await settle();

        expect(reload).not.toHaveBeenCalled();
        expect(document.getElementById('generate-status').textContent)
            .toBe("Brouillon prêt : il s'affichera à la fermeture de l'éditeur.");

        modal.classList.remove('show');
        modal.dispatchEvent(new Event('hidden.bs.modal'));
        expect(reload).toHaveBeenCalledTimes(1);
    });

    it('keeps polling while the run is still going, and reports the failure it ends on', async () => {
        let statusCalls = 0;
        global.fetch = vi.fn((url) => {
            if (!String(url).includes('/status')) {
                return jsonResponse({ success: true, queued: true });
            }
            statusCalls += 1;

            return statusCalls === 1
                ? jsonResponse({ success: true, running: true, status: 'running' })
                : jsonResponse({ success: true, running: false, status: 'failed', error: 'Échec de génération : boum.' });
        });
        vi.useFakeTimers({ shouldAdvanceTime: true });
        await boot();

        document.getElementById('generate-btn').click();
        await settle();
        await vi.advanceTimersByTimeAsync(3000);
        await settle();

        vi.useRealTimers();
        expect(statusCalls).toBeGreaterThan(1);
        expect(document.getElementById('generate-status').textContent).toContain('Échec de génération : boum.');
        expect(/** @type {HTMLButtonElement} */ (document.getElementById('generate-btn')).disabled).toBe(false);
        expect(reload).not.toHaveBeenCalled();
    });

    // The run outlives the request that asked for it — by minutes — so a
    // reload has to pick the ticker back up rather than show an idle
    // button beside a job in flight.
    // Over an existing draft, the AI replaces it only once asked (issue
    // #1756), and the request names the draft it replaces.
    it('asks before replacing a draft, and names it in the request', async () => {
        global.fetch = vi.fn((url) => (String(url).includes('/status')
            ? jsonResponse({ success: true, running: true, status: 'running' })
            : jsonResponse({ success: true, queued: true })));
        await boot({ draftToken: 'abc' });

        document.getElementById('generate-btn').click();
        await settle();

        expect(window.ScoutMagicConfirm.ask).toHaveBeenCalledTimes(1);
        expect(window.ScoutMagicConfirm.ask.mock.calls[0][0]).toMatchObject({ confirmLabel: 'Remplacer le brouillon' });
        expect(fetchedUrls()[0]).toBe('/config/rgpd/generate');
        expect(bodyOf(0)).toMatchObject({ replace_draft_token: 'abc' });
    });

    it('queues nothing when the replacement is declined', async () => {
        window.ScoutMagicConfirm.ask = vi.fn(() => Promise.resolve(false));
        await boot({ draftToken: 'abc' });
        const btn = /** @type {HTMLButtonElement} */ (document.getElementById('generate-btn'));

        btn.click();
        await settle();

        expect(fetch).not.toHaveBeenCalled();
        expect(btn.disabled).toBe(false);
    });

    it('asks nothing and sends no replacement token without a draft', async () => {
        global.fetch = vi.fn(() => jsonResponse({ success: false, error: 'Non.' }));
        await boot();

        document.getElementById('generate-btn').click();
        await settle();

        expect(window.ScoutMagicConfirm.ask).not.toHaveBeenCalled();
        expect(bodyOf(0)).not.toHaveProperty('replace_draft_token');
    });

    it('resumes the ticker for a run that was already going when the page loaded', async () => {
        global.fetch = vi.fn(() => jsonResponse({ success: true, running: true, status: 'running' }));
        await boot({ running: true });
        await settle();

        expect(/** @type {HTMLButtonElement} */ (document.getElementById('generate-btn')).disabled).toBe(true);
        expect(document.getElementById('generate-status').textContent).toContain('Brouillon en cours de rédaction');
    });
});

// Issue #1838: the card is folded by default, so what a run in flight and a
// failed run have to say must not depend on it being open.
describe('rgpd-config.js: the folded AI card', () => {
    const badge = () => document.getElementById('ai-prompt-busy');
    const card = () => /** @type {HTMLDetailsElement} */ (document.getElementById('ai-prompt-card'));

    it('keeps a run that was already going visible in the summary, without opening the card', async () => {
        global.fetch = vi.fn(() => jsonResponse({ success: true, running: true, status: 'running' }));
        await boot({ running: true });
        await settle();

        expect(badge().classList.contains('d-none')).toBe(false);
        expect(card().open).toBe(false);
    });

    it('shows the summary badge while a queued run goes on, and hides it once the run ends', async () => {
        let statusCalls = 0;
        global.fetch = vi.fn((url) => {
            if (!String(url).includes('/status')) {
                return jsonResponse({ success: true, queued: true });
            }
            statusCalls += 1;

            return statusCalls === 1
                ? jsonResponse({ success: true, running: true, status: 'running' })
                : jsonResponse({ success: true, running: false, status: 'failed', error: 'Échec.' });
        });
        vi.useFakeTimers({ shouldAdvanceTime: true });
        await boot();
        expect(badge().classList.contains('d-none')).toBe(true);

        document.getElementById('generate-btn').click();
        await settle();
        expect(badge().classList.contains('d-none')).toBe(false);

        await vi.advanceTimersByTimeAsync(3000);
        await settle();
        vi.useRealTimers();

        expect(badge().classList.contains('d-none')).toBe(true);
    });

    it('opens the card when the run fails, so the error is not hidden', async () => {
        global.fetch = vi.fn(() => jsonResponse({ success: false, error: 'Aucun connecteur IA actif.' }));
        await boot();
        expect(card().open).toBe(false);

        document.getElementById('generate-btn').click();
        await settle();

        expect(card().open).toBe(true);
        expect(document.getElementById('generate-status').textContent).toContain('Aucun connecteur IA actif.');
    });

    it('keeps the typed instructions and the running state when the card is folded and opened again', async () => {
        global.fetch = vi.fn(() => jsonResponse({ success: true, running: true, status: 'running' }));
        await boot({ running: true });
        await settle();
        const textarea = /** @type {HTMLTextAreaElement} */ (document.getElementById('ai-prompt'));
        textarea.value = 'Groupe Facebook';

        card().open = true;
        card().open = false;
        card().open = true;

        expect(textarea.value).toBe('Groupe Facebook');
        expect(/** @type {HTMLButtonElement} */ (document.getElementById('generate-btn')).disabled).toBe(true);
    });
});
