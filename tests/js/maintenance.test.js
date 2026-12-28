// Isolated JavaScript unit test — jsdom-simulated DOM only. No PHP server,
// no MySQL, no network: fetch is mocked throughout. Exercises the REAL
// implementation in public/assets/js/maintenance.js (imported below, never
// reimplemented here). Six independent IIFEs, each gated on its own
// `if (!someElement) return;` and reading the DOM once at import time —
// same reason tests/js/settings.test.js and
// tests/js/notification-badge.test.js re-import per scenario
// (vi.resetModules() + dynamic import) rather than mutating shared state.
//
// Unlike retro-board.js/news-form-builder.js, nothing here needed a test
// seam: every function in this file is reachable through a real DOM event
// (click, input, submit) and its effect is observable in the DOM or via
// the mocked fetch calls, so the wiring itself is what's under test.
import { beforeEach, describe, expect, it, vi } from 'vitest';

function el(html) {
    const div = document.createElement('div');
    div.innerHTML = html.trim();
    return div.firstElementChild;
}

function appendAll(...nodes) { nodes.forEach((n) => document.body.appendChild(n)); }

async function boot() {
    vi.resetModules();
    // The real toolboxes, never stubs — maintenance.js reaches
    // window.ScoutMagicApi/window.ScoutMagicToast at event time, and
    // base.html.twig guarantees this load order in production.
    await import('../../public/assets/js/api.js');
    await import('../../public/assets/js/toast.js');
    await import('../../public/assets/js/maintenance.js');
}

function jsonResponse(data, status = 200) {
    return Promise.resolve({ ok: status < 400, status, json: () => Promise.resolve(data) });
}

beforeEach(() => {
    vi.restoreAllMocks();
    vi.useRealTimers();
    document.body.innerHTML = '';
    const meta = document.createElement('meta');
    meta.name = 'csrf-token';
    meta.content = 'tok';
    document.head.innerHTML = '';
    document.head.appendChild(meta);
    // The shared confirmation, stubbed: this suite pins that the two
    // irreversible operations ASK before they start, and that a refusal
    // sends nothing — the dialog itself is tests/js/confirm.test.js's.
    window.ScoutMagicConfirm = { ask: vi.fn(() => Promise.resolve(true)) };
});

describe('maintenance.js: auto-backup-frequency select', () => {
    function buildDom() {
        appendAll(
            el('<select id="auto-backup-frequency"><option value="daily">daily</option><option value="weekly">weekly</option></select>'),
            el('<input type="hidden" name="_csrf_token" value="form-tok">'),
        );
    }

    it('does nothing when the select is absent from the page', async () => {
        global.fetch = vi.fn();
        await boot();
        expect(fetch).not.toHaveBeenCalled();
    });

    it('POSTs the new frequency with the site-wide CSRF token on change', async () => {
        buildDom();
        global.fetch = vi.fn(() => jsonResponse({ success: true }));
        await boot();

        const select = /** @type {HTMLSelectElement} */ (document.getElementById('auto-backup-frequency'));
        select.value = 'weekly';
        select.dispatchEvent(new Event('change'));

        expect(fetch).toHaveBeenCalledWith('/config/maintenance/backup/auto-frequency', expect.objectContaining({
            method: 'POST',
            body: JSON.stringify({ frequency: 'weekly', _csrf_token: 'tok' }),
        }));
    });

    it('shows an "Enregistré." success toast on a successful save', async () => {
        buildDom();
        global.fetch = vi.fn(() => jsonResponse({ success: true }));
        await boot();

        document.getElementById('auto-backup-frequency').dispatchEvent(new Event('change'));
        await vi.waitFor(() => expect(document.querySelector('.toast-body')).not.toBeNull());
        expect(document.querySelector('.toast-body').textContent).toBe('Enregistré.');
        expect(document.querySelector('.toast').className).toContain('text-bg-success');
    });

    it('shows no toast when the save fails', async () => {
        buildDom();
        global.fetch = vi.fn(() => jsonResponse({ success: false }));
        await boot();

        document.getElementById('auto-backup-frequency').dispatchEvent(new Event('change'));
        await vi.waitFor(() => expect(fetch).toHaveBeenCalled());
        await new Promise((resolve) => setTimeout(resolve, 0)); // let the response chain settle
        expect(document.querySelector('.toast-body')).toBeNull();
    });
});

describe('maintenance.js: manual-backup-form + its poller', () => {
    function buildDom() {
        appendAll(
            el(`<form id="manual-backup-form">
                <input type="radio" name="scope" value="all" checked>
                <button type="submit" id="manual-backup-submit"></button>
            </form>`),
            el('<div id="manual-backup-progress" class="d-none"></div>'),
            el('<div id="manual-backup-error" class="d-none"></div>'),
        );
    }

    async function submit() {
        buildDom();
        await boot();
        document.getElementById('manual-backup-form').dispatchEvent(new Event('submit', { cancelable: true }));
    }

    it('never submits with no scope selected', async () => {
        buildDom();
        document.querySelector('input[name="scope"]').checked = false;
        global.fetch = vi.fn();
        await boot();
        document.getElementById('manual-backup-form').dispatchEvent(new Event('submit', { cancelable: true }));
        expect(fetch).not.toHaveBeenCalled();
    });

    // No password to type any more (issue #619, IT-03): the site
    // generates it, and the payload carries the scope alone.
    it('POSTs the checked scope and the CSRF token, and no password', async () => {
        global.fetch = vi.fn(() => jsonResponse({}));
        await submit();
        await vi.waitFor(() => expect(fetch).toHaveBeenCalled());
        expect(fetch).toHaveBeenCalledWith('/config/maintenance/backup/full', expect.objectContaining({
            method: 'POST',
            body: JSON.stringify({ scope: 'all', _csrf_token: 'tok' }),
        }));
    });

    it('disables the submit button and shows progress immediately on submit', async () => {
        global.fetch = vi.fn(() => new Promise(() => {})); // never resolves
        await submit();
        expect(/** @type {HTMLButtonElement} */ (document.getElementById('manual-backup-submit')).disabled).toBe(true);
        expect(document.getElementById('manual-backup-progress').classList.contains('d-none')).toBe(false);
    });

    it('shows the server error and re-enables the button when the launch itself fails', async () => {
        global.fetch = vi.fn(() => jsonResponse({ success: false, error: 'Espace disque insuffisant.' }));
        await submit();
        await vi.waitFor(() => expect(document.getElementById('manual-backup-error').textContent)
            .toBe('Espace disque insuffisant.'));
        expect(document.getElementById('manual-backup-error').classList.contains('d-none')).toBe(false);
        expect(/** @type {HTMLButtonElement} */ (document.getElementById('manual-backup-submit')).disabled).toBe(false);
        expect(document.getElementById('manual-backup-progress').classList.contains('d-none')).toBe(true);
    });

    it('shows a generic error when the launch request itself fails over the network', async () => {
        global.fetch = vi.fn(() => Promise.reject(new Error('offline')));
        await submit();
        await vi.waitFor(() => expect(document.getElementById('manual-backup-error').textContent)
            .toBe('Erreur réseau.'));
    });

    it('reloads the page once polling reports the backup completed', async () => {
        global.fetch = vi.fn()
            .mockResolvedValueOnce({ json: () => Promise.resolve({ success: true, backup_id: 42 }) })
            .mockResolvedValueOnce({ json: () => Promise.resolve({ status: 'completed' }) });
        Object.defineProperty(window, 'location', { configurable: true, value: { reload: vi.fn() } });
        vi.useFakeTimers();

        await submit();
        await vi.advanceTimersByTimeAsync(3000);

        expect(fetch).toHaveBeenNthCalledWith(2, '/api/maintenance/backup-status/42', expect.anything());
        expect(window.location.reload).toHaveBeenCalled();
    });

    it('shows the failure message and stops polling once the backup fails', async () => {
        global.fetch = vi.fn()
            .mockResolvedValueOnce({ json: () => Promise.resolve({ success: true, backup_id: 42 }) })
            .mockResolvedValueOnce({ json: () => Promise.resolve({ status: 'failed', error_message: 'Disque plein.' }) });
        vi.useFakeTimers();

        await submit();
        await vi.advanceTimersByTimeAsync(3000);

        expect(document.getElementById('manual-backup-error').textContent).toBe('Disque plein.');
        const callCountAfterFailure = fetch.mock.calls.length;
        await vi.advanceTimersByTimeAsync(3000);
        expect(fetch.mock.calls.length).toBe(callCountAfterFailure); // polling actually stopped
    });

    it('keeps polling on a pending status and on a transient poll network error', async () => {
        global.fetch = vi.fn()
            .mockResolvedValueOnce({ json: () => Promise.resolve({ success: true, backup_id: 42 }) })
            .mockResolvedValueOnce({ json: () => Promise.resolve({ status: 'pending' }) })
            .mockRejectedValueOnce(new Error('blip'))
            .mockResolvedValueOnce({ json: () => Promise.resolve({ status: 'completed' }) });
        Object.defineProperty(window, 'location', { configurable: true, value: { reload: vi.fn() } });
        vi.useFakeTimers();

        await submit();
        await vi.advanceTimersByTimeAsync(3000); // pending
        await vi.advanceTimersByTimeAsync(3000); // network error
        await vi.advanceTimersByTimeAsync(3000); // completed

        expect(window.location.reload).toHaveBeenCalled();
        expect(fetch).toHaveBeenCalledTimes(4);
    });
});

describe('maintenance.js: manual-backup-form, portable scope', () => {
    // One form since IT-04 (issue #619): the portable scope goes to its own
    // route. These cases are about what differs for it — the endpoint and
    // the payload — plus one proving the shared polling is reached too.
    function buildDom() {
        appendAll(
            el(`<form id="manual-backup-form">
                <input type="radio" name="scope" value="portable" checked>
                <button type="submit" id="manual-backup-submit"></button>
            </form>`),
            el('<div id="manual-backup-progress" class="d-none"></div>'),
            el('<div id="manual-backup-error" class="d-none"></div>'),
        );
    }

    async function submit() {
        await boot();
        document.getElementById('manual-backup-form').dispatchEvent(new Event('submit', { cancelable: true }));
    }

    it('does nothing when the form is absent from the page', async () => {
        global.fetch = vi.fn();
        await boot();
        expect(fetch).not.toHaveBeenCalled();
    });

    it('POSTs only the CSRF token to the portable endpoint', async () => {
        buildDom();
        global.fetch = vi.fn(() => jsonResponse({}));
        await submit();
        await vi.waitFor(() => expect(fetch).toHaveBeenCalled());
        expect(fetch).toHaveBeenCalledWith('/config/maintenance/backup/portable', expect.objectContaining({
            method: 'POST',
            body: JSON.stringify({ _csrf_token: 'tok' }),
        }));
    });

    it('shows the server refusal — a host with no zip encryption, say', async () => {
        buildDom();
        global.fetch = vi.fn(() => jsonResponse({
            success: false,
            error: 'Le serveur ne supporte pas le chiffrement des archives.',
        }, 422));
        await submit();
        await vi.waitFor(() => expect(document.getElementById('manual-backup-error').textContent)
            .toBe('Le serveur ne supporte pas le chiffrement des archives.'));
        expect(document.getElementById('manual-backup-submit').disabled).toBe(false);
    });

    // The shared half, reached from this form: one polling loop, the same
    // status endpoint, the same reload. A second copy of that wiring is
    // exactly what the refactor removed, and this is what would notice if
    // one of the two forms ever stopped getting it.
    it('polls the same status endpoint and reloads on completion', async () => {
        buildDom();
        global.fetch = vi.fn()
            .mockResolvedValueOnce({ json: () => Promise.resolve({ success: true, backup_id: 7 }) })
            .mockResolvedValueOnce({ json: () => Promise.resolve({ status: 'completed' }) });
        Object.defineProperty(window, 'location', { configurable: true, value: { reload: vi.fn() } });
        vi.useFakeTimers();

        await submit();
        await vi.advanceTimersByTimeAsync(3000);

        expect(fetch).toHaveBeenNthCalledWith(2, '/api/maintenance/backup-status/7', expect.anything());
        expect(window.location.reload).toHaveBeenCalled();
    });
});

describe('maintenance.js: wireInstallForm() — wired for both update forms', () => {
    // progressEl/errorEl are looked up as descendants of the submitted form
    // itself (form.querySelector('[id$="-progress"]')), with a page-level
    // #update-install-progress/-error fallback only reached when a form has
    // no such descendant — nested here so both wirings exercise the same
    // (primary, descendant) path regardless of which form id is used.
    function buildDom(formId = 'update-install-form') {
        appendAll(el(`<form id="${formId}">
            <button type="submit"></button>
            <input type="hidden" name="_csrf_token" value="form-tok">
            <div id="${formId}-progress" class="d-none"><span data-role="migration-detail"></span></div>
            <div id="${formId}-error" class="d-none"></div>
        </form>`));
    }

    it('does nothing when neither install form is present', async () => {
        global.fetch = vi.fn();
        await boot();
        expect(fetch).not.toHaveBeenCalled();
    });

    it('wires the always-rendered update-install-form independently of the check-now dialog form', async () => {
        buildDom('update-install-form');
        global.fetch = vi.fn(() => jsonResponse({}));
        await boot();
        document.getElementById('update-install-form').dispatchEvent(new Event('submit', { cancelable: true }));
        await vi.waitFor(() => expect(fetch).toHaveBeenCalledWith('/config/maintenance/update/install', expect.anything()));
    });

    it('wires the check-now dialog\'s own install form the same way', async () => {
        buildDom('update-check-now-install-form');
        global.fetch = vi.fn(() => jsonResponse({}));
        await boot();
        document.getElementById('update-check-now-install-form').dispatchEvent(new Event('submit', { cancelable: true }));
        await vi.waitFor(() => expect(fetch).toHaveBeenCalledWith('/config/maintenance/update/install', expect.anything()));
    });

    it('POSTs the site-wide CSRF token from the meta tag (the toolbox reads no form-level token)', async () => {
        buildDom('update-install-form');
        global.fetch = vi.fn(() => jsonResponse({}));
        await boot();
        document.getElementById('update-install-form').dispatchEvent(new Event('submit', { cancelable: true }));
        await vi.waitFor(() => expect(fetch).toHaveBeenCalledWith('/config/maintenance/update/install', expect.objectContaining({
            body: JSON.stringify({ _csrf_token: 'tok' }),
        })));
    });

    it('disables the submit button and shows progress on submit', async () => {
        buildDom('update-install-form');
        global.fetch = vi.fn(() => new Promise(() => {}));
        await boot();
        document.getElementById('update-install-form').dispatchEvent(new Event('submit', { cancelable: true }));
        expect(document.querySelector('#update-install-form button[type="submit"]').disabled).toBe(true);
        expect(document.getElementById('update-install-form-progress').classList.contains('d-none')).toBe(false);
    });

    it('reloads on a completed install', async () => {
        buildDom('update-install-form');
        global.fetch = vi.fn()
            .mockResolvedValueOnce({ json: () => Promise.resolve({ success: true, history_id: 7 }) })
            .mockResolvedValueOnce({ json: () => Promise.resolve({ status: 'completed' }) });
        Object.defineProperty(window, 'location', { configurable: true, value: { reload: vi.fn() } });
        vi.useFakeTimers();
        await boot();

        document.getElementById('update-install-form').dispatchEvent(new Event('submit', { cancelable: true }));
        await vi.advanceTimersByTimeAsync(3000);

        expect(fetch).toHaveBeenNthCalledWith(2, '/api/maintenance/update-status/7', expect.anything());
        expect(window.location.reload).toHaveBeenCalled();
    });

    // Issue #622: a newer version replaced this install before it started.
    // Terminal, not an error — the reloaded page's history says « Ignorée ».
    it('reloads, and shows no error, on a skipped install', async () => {
        buildDom('update-install-form');
        global.fetch = vi.fn()
            .mockResolvedValueOnce({ json: () => Promise.resolve({ success: true, history_id: 7 }) })
            .mockResolvedValueOnce({ json: () => Promise.resolve({ status: 'skipped', error_message: 'Installation remplacée.' }) });
        Object.defineProperty(window, 'location', { configurable: true, value: { reload: vi.fn() } });
        vi.useFakeTimers();
        await boot();

        document.getElementById('update-install-form').dispatchEvent(new Event('submit', { cancelable: true }));
        await vi.advanceTimersByTimeAsync(3000);

        expect(window.location.reload).toHaveBeenCalled();
        expect(document.getElementById('update-install-form-error').textContent).toBe('');
    });

    it('shows an error and stops polling on a rolled_back install (a state backup polling does not have)', async () => {
        buildDom('update-install-form');
        global.fetch = vi.fn()
            .mockResolvedValueOnce({ json: () => Promise.resolve({ success: true, history_id: 7 }) })
            .mockResolvedValueOnce({ json: () => Promise.resolve({ status: 'rolled_back', error_message: 'Migration invalide.' }) });
        vi.useFakeTimers();
        await boot();

        document.getElementById('update-install-form').dispatchEvent(new Event('submit', { cancelable: true }));
        await vi.advanceTimersByTimeAsync(3000);

        expect(document.getElementById('update-install-form-error').textContent).toBe('Migration invalide.');
        const countAfterFailure = fetch.mock.calls.length;
        await vi.advanceTimersByTimeAsync(3000);
        expect(fetch.mock.calls.length).toBe(countAfterFailure);
    });

    it('shows the server error and re-enables the button when the launch itself fails', async () => {
        buildDom('update-install-form');
        global.fetch = vi.fn(() => jsonResponse({ success: false, error: 'Déjà en cours.' }));
        await boot();
        document.getElementById('update-install-form').dispatchEvent(new Event('submit', { cancelable: true }));
        await vi.waitFor(() => expect(document.getElementById('update-install-form-error').textContent).toBe('Déjà en cours.'));
        expect(document.querySelector('#update-install-form button[type="submit"]').disabled).toBe(false);
    });

    it('shows a generic error on a network failure at launch', async () => {
        buildDom('update-install-form');
        global.fetch = vi.fn(() => Promise.reject(new Error('offline')));
        await boot();
        document.getElementById('update-install-form').dispatchEvent(new Event('submit', { cancelable: true }));
        await vi.waitFor(() => expect(document.getElementById('update-install-form-error').textContent).toBe('Erreur réseau.'));
    });

    // While the schema migration runs, public/index.php short-circuits every
    // request before routing and serves the progress page — HTML, with a 200.
    // This poller used to sit on that for the whole window, on the one URL
    // that could not answer it.
    it('reloads onto the progress page when the poll gets a 200 that is not JSON', async () => {
        buildDom('update-install-form');
        global.fetch = vi.fn()
            .mockResolvedValueOnce({ json: () => Promise.resolve({ success: true, history_id: 7 }) })
            // What fetch does with an HTML body and Accept: application/json.
            .mockResolvedValueOnce({ ok: true, status: 200, json: () => Promise.reject(new SyntaxError('Unexpected token <')) });
        Object.defineProperty(window, 'location', { configurable: true, value: { reload: vi.fn() } });
        vi.useFakeTimers();
        await boot();

        document.getElementById('update-install-form').dispatchEvent(new Event('submit', { cancelable: true }));
        await vi.advanceTimersByTimeAsync(3000);

        expect(window.location.reload).toHaveBeenCalled();
        // And it stopped: a reloading page must not keep firing requests.
        const after = fetch.mock.calls.length;
        await vi.advanceTimersByTimeAsync(6000);
        expect(fetch.mock.calls.length).toBe(after);
    });

    // A real network failure is a different thing and must stay a hiccup:
    // getJson answers status 0 there, never 200. Reloading on it would throw
    // away a perfectly good page every time the wifi blinked.
    it('keeps polling through a genuine network failure instead of reloading', async () => {
        buildDom('update-install-form');
        global.fetch = vi.fn()
            .mockResolvedValueOnce({ json: () => Promise.resolve({ success: true, history_id: 7 }) })
            .mockRejectedValueOnce(new TypeError('Failed to fetch'))
            .mockResolvedValue({ json: () => Promise.resolve({ status: 'installing' }) });
        Object.defineProperty(window, 'location', { configurable: true, value: { reload: vi.fn() } });
        vi.useFakeTimers();
        await boot();

        document.getElementById('update-install-form').dispatchEvent(new Event('submit', { cancelable: true }));
        await vi.advanceTimersByTimeAsync(3000);
        expect(window.location.reload).not.toHaveBeenCalled();

        await vi.advanceTimersByTimeAsync(3000);
        expect(fetch).toHaveBeenCalledTimes(3);
    });

    // The `migrating` step is the one that runs for minutes, and each poll now
    // drives a slice of it server-side; without this readout the spinner is
    // indistinguishable from a stuck update.
    it('reports the schema migration progress reported by the poll', async () => {
        buildDom('update-install-form');
        global.fetch = vi.fn()
            .mockResolvedValueOnce({ json: () => Promise.resolve({ success: true, history_id: 7 }) })
            .mockResolvedValueOnce({ json: () => Promise.resolve({ status: 'migrating', migration_progress: 0.42 }) });
        vi.useFakeTimers();
        await boot();

        document.getElementById('update-install-form').dispatchEvent(new Event('submit', { cancelable: true }));
        await vi.advanceTimersByTimeAsync(3000);

        expect(document.querySelector('#update-install-form-progress [data-role="migration-detail"]').textContent)
            .toBe(' Migration du schéma : 42 %.');
    });

    it('clears the readout on a step that is not migrating, and on a migrating poll that reports no progress', async () => {
        buildDom('update-install-form');
        global.fetch = vi.fn()
            .mockResolvedValueOnce({ json: () => Promise.resolve({ success: true, history_id: 7 }) })
            .mockResolvedValueOnce({ json: () => Promise.resolve({ status: 'migrating', migration_progress: 0.42 }) })
            // A slice that threw reports a null progress rather than a 500.
            .mockResolvedValueOnce({ json: () => Promise.resolve({ status: 'migrating', migration_progress: null }) })
            .mockResolvedValueOnce({ json: () => Promise.resolve({ status: 'installing' }) });
        vi.useFakeTimers();
        await boot();
        const detail = () => document.querySelector('#update-install-form-progress [data-role="migration-detail"]').textContent;

        document.getElementById('update-install-form').dispatchEvent(new Event('submit', { cancelable: true }));
        await vi.advanceTimersByTimeAsync(3000);
        expect(detail()).toBe(' Migration du schéma : 42 %.');

        await vi.advanceTimersByTimeAsync(3000);
        expect(detail()).toBe('');

        await vi.advanceTimersByTimeAsync(3000);
        expect(detail()).toBe('');
    });
});

describe('maintenance.js: "Vérifier maintenant" (update-check-now)', () => {
    function buildDom() {
        appendAll(
            el('<button id="update-check-now"></button>'),
            el('<div id="update-check-now-progress" class="d-none"></div>'),
            el('<div id="update-check-now-error" class="d-none"></div>'),
            el('<div id="update-check-now-dialog" class="d-none"></div>'),
            el('<span id="update-check-now-message"></span>'),
            el('<div id="update-check-now-notes"></div>'),
            el('<button id="update-check-now-dismiss"></button>'),
        );
    }

    function click() { document.getElementById('update-check-now').dispatchEvent(new Event('click')); }

    it('does nothing when the button is absent from the page', async () => {
        global.fetch = vi.fn();
        await boot();
        expect(fetch).not.toHaveBeenCalled();
    });

    it('POSTs with the page-level CSRF token, disables the button and shows progress', async () => {
        buildDom();
        global.fetch = vi.fn(() => new Promise(() => {}));
        await boot();
        click();
        expect(fetch).toHaveBeenCalledWith('/config/maintenance/update/check-now', expect.objectContaining({
            method: 'POST', body: JSON.stringify({ _csrf_token: 'tok' }),
        }));
        expect(/** @type {HTMLButtonElement} */ (document.getElementById('update-check-now')).disabled).toBe(true);
        expect(document.getElementById('update-check-now-progress').classList.contains('d-none')).toBe(false);
    });

    it('toasts "already up to date" and never opens the dialog when no update is available', async () => {
        buildDom();
        global.fetch = vi.fn(() => jsonResponse({ success: true, update_available: false }));
        await boot();
        click();
        await vi.waitFor(() => expect(document.querySelector('.toast-body')).not.toBeNull());
        expect(document.querySelector('.toast-body').textContent).toBe('Le site est déjà à jour.');
        expect(document.getElementById('update-check-now-dialog').classList.contains('d-none')).toBe(true);
        expect(/** @type {HTMLButtonElement} */ (document.getElementById('update-check-now')).disabled).toBe(false);
    });

    it('populates the dialog with the version and pre-rendered notes HTML verbatim when an update is available', async () => {
        buildDom();
        global.fetch = vi.fn(() => jsonResponse({
            success: true, update_available: true, version: '2.4.0',
            notes_html: '<p>Corrige <strong>trois</strong> bugs.</p>',
        }));
        await boot();
        click();
        await vi.waitFor(() => expect(document.getElementById('update-check-now-dialog').classList.contains('d-none')).toBe(false));
        expect(document.getElementById('update-check-now-message').textContent).toBe('Nouvelle version disponible : 2.4.0');
        // Deliberately NOT escaped client-side — per the file's own comment,
        // notes_html is already HTML-escaped server-side by
        // Core\View\MarkdownRenderer before this ever runs.
        expect(document.getElementById('update-check-now-notes').innerHTML).toBe('<p>Corrige <strong>trois</strong> bugs.</p>');
    });

    it('flags an intermediate major step when the proposed version is not the newest one', async () => {
        buildDom();
        global.fetch = vi.fn(() => jsonResponse({
            success: true, update_available: true, version: '2.0.0', latest_version: '3.1.0',
        }));
        await boot();
        click();
        await vi.waitFor(() => expect(document.getElementById('update-check-now-dialog').classList.contains('d-none')).toBe(false));
        expect(document.getElementById('update-check-now-message').textContent).toBe(
            'Nouvelle version disponible : 2.0.0 — étape intermédiaire vers la version 3.1.0,'
            + " les versions majeures s'installent une par une.",
        );
    });

    it('says nothing about an intermediate step when the proposed version IS the newest one', async () => {
        buildDom();
        global.fetch = vi.fn(() => jsonResponse({
            success: true, update_available: true, version: '2.4.0', latest_version: '2.4.0',
        }));
        await boot();
        click();
        await vi.waitFor(() => expect(document.getElementById('update-check-now-dialog').classList.contains('d-none')).toBe(false));
        expect(document.getElementById('update-check-now-message').textContent).toBe('Nouvelle version disponible : 2.4.0');
    });

    it('falls back to empty notes when notes_html is absent, without throwing', async () => {
        buildDom();
        global.fetch = vi.fn(() => jsonResponse({ success: true, update_available: true, version: '2.4.0' }));
        await boot();
        expect(() => click()).not.toThrow();
        await vi.waitFor(() => expect(document.getElementById('update-check-now-notes').innerHTML).toBe(''));
    });

    it('shows the server error and keeps the dialog closed when the check itself fails', async () => {
        buildDom();
        global.fetch = vi.fn(() => jsonResponse({ success: false, error: 'Jeton webhook invalide.' }));
        await boot();
        click();
        await vi.waitFor(() => expect(document.getElementById('update-check-now-error').textContent).toBe('Jeton webhook invalide.'));
        expect(document.getElementById('update-check-now-dialog').classList.contains('d-none')).toBe(true);
    });

    it('shows a generic error on a network failure', async () => {
        buildDom();
        global.fetch = vi.fn(() => Promise.reject(new Error('offline')));
        await boot();
        click();
        await vi.waitFor(() => expect(document.getElementById('update-check-now-error').textContent).toBe('Erreur réseau.'));
    });

    it('the dismiss button hides the dialog', async () => {
        buildDom();
        document.getElementById('update-check-now-dialog').classList.remove('d-none');
        global.fetch = vi.fn();
        await boot();
        document.getElementById('update-check-now-dismiss').dispatchEvent(new Event('click'));
        expect(document.getElementById('update-check-now-dialog').classList.contains('d-none')).toBe(true);
    });
});

describe('maintenance.js: one installation per target (#1869)', () => {
    function buildForm() {
        appendAll(el(`<form id="update-install-form">
            <button type="submit"></button>
            <div id="update-install-form-progress" class="d-none"><span data-role="status-label">Installation en cours</span><span data-role="migration-detail"></span></div>
            <div id="update-install-form-error" class="d-none"></div>
        </form>`));
    }

    it('says so when the server followed an attempt already under way, then polls it', async () => {
        buildForm();
        global.fetch = vi.fn()
            .mockResolvedValueOnce({ json: () => Promise.resolve({
                success: true, history_id: 7, already: true,
                message: 'La mise à jour vers 9.9.9 est déjà prévue ou en cours.',
            }) })
            .mockResolvedValueOnce({ json: () => Promise.resolve({ status: 'backing_up', status_label: 'Sauvegarde en cours' }) });
        vi.useFakeTimers();
        await boot();
        const show = vi.spyOn(window.ScoutMagicToast, 'show');

        document.getElementById('update-install-form').dispatchEvent(new Event('submit', { cancelable: true }));
        await vi.advanceTimersByTimeAsync(3000);

        expect(show).toHaveBeenCalledWith('La mise à jour vers 9.9.9 est déjà prévue ou en cours.', { variant: 'info' });
        expect(fetch).toHaveBeenNthCalledWith(2, '/api/maintenance/update-status/7', expect.anything());
        expect(document.querySelector('[data-role="status-label"]').textContent).toBe('Sauvegarde en cours');
    });

    it('follows the attempt the page was rendered with, and reloads when it ends', async () => {
        appendAll(el(`<div id="update-live-attempt" data-history-id="12">
            <output data-role="live-label">En attente</output>
        </div>`));
        global.fetch = vi.fn()
            .mockResolvedValueOnce({ json: () => Promise.resolve({ status: 'migrating', status_label: 'Migration en cours' }) })
            .mockResolvedValueOnce({ json: () => Promise.resolve({ status: 'completed', status_label: 'Réussie' }) });
        Object.defineProperty(window, 'location', { configurable: true, value: { reload: vi.fn() } });
        vi.useFakeTimers();
        await boot();

        await vi.advanceTimersByTimeAsync(5000);
        expect(fetch).toHaveBeenCalledWith('/api/maintenance/update-status/12', expect.anything());
        expect(document.querySelector('[data-role="live-label"]').textContent).toBe('Migration en cours');
        expect(window.location.reload).not.toHaveBeenCalled();

        await vi.advanceTimersByTimeAsync(5000);
        expect(window.location.reload).toHaveBeenCalled();
    });

    it('reads an install waiting for its weekly slot once a minute, not every five seconds', async () => {
        appendAll(el(`<div id="update-live-attempt" data-history-id="12" data-scheduled>
            <output data-role="live-label">En attente</output>
        </div>`));
        global.fetch = vi.fn().mockResolvedValue({ json: () => Promise.resolve({ status: 'pending', status_label: 'En attente' }) });
        vi.useFakeTimers();
        await boot();

        await vi.advanceTimersByTimeAsync(55000);
        expect(fetch).not.toHaveBeenCalledWith('/api/maintenance/update-status/12', expect.anything());
        await vi.advanceTimersByTimeAsync(5000);
        expect(fetch).toHaveBeenCalledWith('/api/maintenance/update-status/12', expect.anything());
    });

    it('clears the « never checked » line when the check finds a newer version', async () => {
        appendAll(
            el('<button id="update-check-now"></button>'),
            el('<div id="update-check-now-progress" class="d-none"></div>'),
            el('<div id="update-check-now-error" class="d-none"></div>'),
            el('<div id="update-check-now-dialog" class="d-none"></div>'),
            el('<span id="update-check-now-message"></span>'),
            el('<div id="update-check-now-notes"></div>'),
            el('<p id="update-state">Aucune vérification enregistrée pour ce canal.</p>'),
        );
        global.fetch = vi.fn(() => jsonResponse({
            success: true, update_available: true, version: 'dev-a1b2c3d', checked_at: '17/12/2026 à 10:15',
        }));
        await boot();

        document.getElementById('update-check-now').dispatchEvent(new Event('click'));

        await vi.waitFor(() => expect(document.getElementById('update-check-now-dialog').classList.contains('d-none')).toBe(false));
        expect(document.getElementById('update-state').textContent).toBe('');
    });

    it('refreshes « Dernière vérification » and the state line after a check', async () => {
        appendAll(
            el('<button id="update-check-now"></button>'),
            el('<div id="update-check-now-progress" class="d-none"></div>'),
            el('<div id="update-check-now-error" class="d-none"></div>'),
            el('<div id="update-check-now-dialog" class="d-none"></div>'),
            el('<span id="update-check-now-message"></span>'),
            el('<div id="update-check-now-notes"></div>'),
            el('<span id="update-checked-at">jamais</span>'),
            el('<p id="update-state">Aucune vérification enregistrée pour ce canal.</p>'),
        );
        global.fetch = vi.fn(() => jsonResponse({ success: true, update_available: false, checked_at: '17/12/2026 à 10:15' }));
        await boot();

        document.getElementById('update-check-now').dispatchEvent(new Event('click'));

        await vi.waitFor(() => expect(document.getElementById('update-checked-at').textContent).toBe('17/12/2026 à 10:15'));
        expect(document.getElementById('update-state').textContent).toBe('Le site est à jour.');
    });
});

describe('maintenance.js: auto-update settings', () => {
    function buildDom() {
        appendAll(
            el('<input type="checkbox" id="auto-update-enabled">'),
            el('<div id="auto-update-details" class="d-none"></div>'),
            el('<div id="auto-update-major-warning" class="d-none"></div>'),
            el('<div id="auto-update-dev-warning" class="d-none"></div>'),
            el('<div id="auto-update-schedule-section"></div>'),
            el('<div id="auto-update-branch-section" class="d-none"></div>'),
            el('<div id="auto-update-webhook-section" class="d-none"></div>'),
            el(`<div>
                <input type="radio" name="auto-update-level" value="patch" checked>
                <input type="radio" name="auto-update-level" value="minor">
                <input type="radio" name="auto-update-level" value="major">
                <input type="radio" name="auto-update-level" value="dev">
            </div>`),
            el('<a id="auto-update-semver-toggle" href="#"></a>'),
            el('<div id="auto-update-semver-explainer" class="d-none"></div>'),
            el('<button id="auto-update-save"></button>'),
            el('<div id="auto-update-saved" class="d-none"></div>'),
            el('<div id="auto-update-error" class="d-none"></div>'),
            el('<select id="auto-update-day"><option value="1" selected>1</option></select>'),
            el('<input id="auto-update-time" value="03:00">'),
            el('<input id="auto-update-branch" value="main">'),
            el('<button id="webhook-generate-secret" class="btn-outline-primary"><i class="bi bi-key"></i></button>'),
            el('<span id="webhook-secret-value"></span>'),
            el('<div id="webhook-secret-display" class="d-none"></div>'),
            el('<div id="webhook-setup-instructions"></div>'),
            el('<span id="webhook-status-badge" class="text-bg-secondary"></span>'),
            el('<span id="webhook-generate-secret-label"></span>'),
        );
    }

    function selectLevel(value) {
        const radio = document.querySelector(`input[name="auto-update-level"][value="${value}"]`);
        radio.checked = true;
        radio.dispatchEvent(new Event('change'));
    }

    it('does nothing when the enabled checkbox is absent', async () => {
        global.fetch = vi.fn();
        await boot();
        expect(fetch).not.toHaveBeenCalled();
    });

    it('toggles the details section with the enabled checkbox', async () => {
        buildDom();
        await boot();
        const checkbox = /** @type {HTMLInputElement} */ (document.getElementById('auto-update-enabled'));
        checkbox.checked = true;
        checkbox.dispatchEvent(new Event('change'));
        expect(document.getElementById('auto-update-details').classList.contains('d-none')).toBe(false);
    });

    // The four-section visibility matrix: only one warning is ever shown at
    // once, and 'dev' is the only level that hides the schedule section
    // while showing the branch/webhook sections — everything else is the
    // reverse. Table-driven since it's the densest branching in the file.
    it.each([
        { level: 'patch', major: true, dev: true, schedule: false, branch: true, webhook: true },
        { level: 'minor', major: true, dev: true, schedule: false, branch: true, webhook: true },
        { level: 'major', major: false, dev: true, schedule: false, branch: true, webhook: true },
        { level: 'dev', major: true, dev: false, schedule: true, branch: false, webhook: false },
    ])('level=$level sets the right section visibility', async ({ level, major, dev, schedule, branch, webhook }) => {
        buildDom();
        await boot();
        selectLevel(level);
        expect(document.getElementById('auto-update-major-warning').classList.contains('d-none')).toBe(major);
        expect(document.getElementById('auto-update-dev-warning').classList.contains('d-none')).toBe(dev);
        expect(document.getElementById('auto-update-schedule-section').classList.contains('d-none')).toBe(schedule);
        expect(document.getElementById('auto-update-branch-section').classList.contains('d-none')).toBe(branch);
        expect(document.getElementById('auto-update-webhook-section').classList.contains('d-none')).toBe(webhook);
    });

    it('an unchecked radio\'s own change event is a no-op (only the newly-checked one drives visibility)', async () => {
        buildDom();
        await boot();
        selectLevel('major'); // major warning now visible
        const patchRadio = document.querySelector('input[name="auto-update-level"][value="patch"]');
        patchRadio.checked = false;
        patchRadio.dispatchEvent(new Event('change'));
        expect(document.getElementById('auto-update-major-warning').classList.contains('d-none')).toBe(false);
    });

    it('the semver toggle link expands/collapses the explainer and never navigates', async () => {
        buildDom();
        await boot();
        const link = document.getElementById('auto-update-semver-toggle');
        const evt = new MouseEvent('click', { cancelable: true });
        link.dispatchEvent(evt);
        expect(evt.defaultPrevented).toBe(true);
        expect(document.getElementById('auto-update-semver-explainer').classList.contains('d-none')).toBe(false);
    });

    it('save POSTs enabled/level/day/time/branch and the CSRF token', async () => {
        buildDom();
        global.fetch = vi.fn(() => jsonResponse({ success: true }));
        await boot();
        /** @type {HTMLInputElement} */ (document.getElementById('auto-update-enabled')).checked = true;
        selectLevel('dev');
        document.getElementById('auto-update-save').dispatchEvent(new Event('click'));
        await vi.waitFor(() => expect(fetch).toHaveBeenCalledWith('/config/maintenance/auto-update/save', expect.objectContaining({
            body: JSON.stringify({ enabled: true, level: 'dev', day: '1', time: '03:00', branch: 'main', _csrf_token: 'tok' }),
        })));
    });

    it('defaults level to "patch" when nothing is checked', async () => {
        buildDom();
        document.querySelectorAll('input[name="auto-update-level"]').forEach((r) => { r.checked = false; });
        global.fetch = vi.fn(() => jsonResponse({ success: true }));
        await boot();
        document.getElementById('auto-update-save').dispatchEvent(new Event('click'));
        await vi.waitFor(() => expect(fetch).toHaveBeenCalledWith('/config/maintenance/auto-update/save', expect.objectContaining({
            body: expect.stringContaining('"level":"patch"'),
        })));
    });

    it('shows an "Enregistré." success toast on a successful save', async () => {
        buildDom();
        global.fetch = vi.fn(() => jsonResponse({ success: true }));
        await boot();
        document.getElementById('auto-update-save').dispatchEvent(new Event('click'));
        await vi.waitFor(() => expect(document.querySelector('.toast-body')).not.toBeNull());
        expect(document.querySelector('.toast-body').textContent).toBe('Enregistré.');
        expect(document.querySelector('.toast').className).toContain('text-bg-success');
    });

    it('shows the server error on a failed save', async () => {
        buildDom();
        global.fetch = vi.fn(() => jsonResponse({ success: false, error: 'Format d\'heure invalide.' }));
        await boot();
        document.getElementById('auto-update-save').dispatchEvent(new Event('click'));
        await vi.waitFor(() => expect(document.getElementById('auto-update-error').textContent).toBe('Format d\'heure invalide.'));
    });

    it('shows a generic error on a network failure while saving', async () => {
        buildDom();
        global.fetch = vi.fn(() => Promise.reject(new Error('offline')));
        await boot();
        document.getElementById('auto-update-save').dispatchEvent(new Event('click'));
        await vi.waitFor(() => expect(document.getElementById('auto-update-error').textContent).toBe('Erreur réseau.'));
    });

    it('webhook secret generation reveals the secret and switches the badge/button/icon to the "configured" state', async () => {
        buildDom();
        global.fetch = vi.fn(() => jsonResponse({ success: true, secret: 'whsec_abcdef' }));
        await boot();
        document.getElementById('webhook-generate-secret').dispatchEvent(new Event('click'));

        await vi.waitFor(() => expect(document.getElementById('webhook-secret-value').textContent).toBe('whsec_abcdef'));
        expect(document.getElementById('webhook-secret-display').classList.contains('d-none')).toBe(false);
        expect(document.getElementById('webhook-setup-instructions').classList.contains('d-none')).toBe(true);
        expect(document.getElementById('webhook-status-badge').textContent).toBe('✓ Configuré');
        expect(document.getElementById('webhook-status-badge').classList.contains('text-bg-success')).toBe(true);
        expect(document.getElementById('webhook-status-badge').classList.contains('text-bg-secondary')).toBe(false);
        expect(document.getElementById('webhook-generate-secret-label').textContent).toBe('Régénérer le secret');
        expect(document.getElementById('webhook-generate-secret').classList.contains('btn-outline-secondary')).toBe(true);
        expect(document.querySelector('#webhook-generate-secret i').classList.contains('bi-arrow-repeat')).toBe(true);
    });

    it('re-enables the button and toasts the server error on a failed secret generation', async () => {
        buildDom();
        global.fetch = vi.fn(() => jsonResponse({ success: false, error: 'Session expirée.' }));
        await boot();
        document.getElementById('webhook-generate-secret').dispatchEvent(new Event('click'));
        await vi.waitFor(() => expect(document.querySelector('.toast-body')).not.toBeNull());
        expect(document.querySelector('.toast-body').textContent).toBe('Session expirée.');
        expect(document.querySelector('.toast').className).toContain('text-bg-danger');
        expect(/** @type {HTMLButtonElement} */ (document.getElementById('webhook-generate-secret')).disabled).toBe(false);
        expect(document.getElementById('webhook-secret-display').classList.contains('d-none')).toBe(true);
    });

    it('re-enables the button and toasts a generic message on a network failure', async () => {
        buildDom();
        global.fetch = vi.fn(() => Promise.reject(new Error('offline')));
        await boot();
        document.getElementById('webhook-generate-secret').dispatchEvent(new Event('click'));
        await vi.waitFor(() => expect(document.querySelector('.toast-body')).not.toBeNull());
        expect(document.querySelector('.toast-body').textContent).toBe('Erreur réseau.');
        expect(/** @type {HTMLButtonElement} */ (document.getElementById('webhook-generate-secret')).disabled).toBe(false);
    });
});

describe('maintenance.js: "Réinitialisation" — the destructive-action gates', () => {
    // wireKeywordGate()'s `update` runs only on the input's own 'input'
    // event (input.addEventListener('input', update)) — it is never called
    // eagerly when the gate is wired up. So the button's disabled attribute
    // on page load is entirely the server-rendered HTML's responsibility,
    // not this file's; these fixtures set it explicitly, matching what the
    // real Twig template does, rather than relying on this JS to do it.
    function buildResetSettings() {
        appendAll(el(`<form id="reset-settings-form">
            <input id="reset-settings-keyword">
            <button type="submit" id="reset-settings-submit" disabled></button>
            <div id="reset-settings-progress" class="d-none"></div>
            <div id="reset-settings-error" class="d-none"></div>
            <input type="hidden" name="_csrf_token" value="tok">
        </form>`));
    }

    function buildFullReset() {
        appendAll(el(`<form id="full-reset-form">
            <input type="checkbox" id="full-reset-checkbox">
            <input id="full-reset-keyword">
            <button type="submit" id="full-reset-submit" disabled></button>
            <div id="full-reset-progress" class="d-none"></div>
            <div id="full-reset-error" class="d-none"></div>
            <input type="hidden" name="_csrf_token" value="tok">
        </form>`));
    }

    // The same form on a host that can encrypt (issue #619, IT-03b): the
    // safety copy's password must be shown and confirmed noted first.
    function buildFullResetWithPassword() {
        appendAll(el(`<form id="full-reset-form">
            <button type="button" id="full-reset-password-reveal"></button>
            <output id="full-reset-password" class="d-none"></output>
            <input type="checkbox" id="full-reset-password-noted" disabled>
            <input type="checkbox" id="full-reset-checkbox">
            <input id="full-reset-keyword">
            <button type="submit" id="full-reset-submit" disabled></button>
            <div id="full-reset-progress" class="d-none"></div>
            <div id="full-reset-error" class="d-none"></div>
            <input type="hidden" name="_csrf_token" value="tok">
        </form>`));
    }

    function buildRestoreBackup() {
        appendAll(
            el(`<form id="restore-backup-form">
                <input id="restore-backup-keyword">
                <button type="submit" id="restore-backup-submit"></button>
            </form>`),
            el('<input type="radio" name="restore-source" id="restore-source-server" checked>'),
            el('<input type="radio" name="restore-source" id="restore-source-upload">'),
            el('<div id="restore-server-picker"><select id="restore-backup-id"><option value="5">Configuration</option></select></div>'),
            el('<div id="restore-upload-picker" class="d-none"></div>'),
            el('<div id="restore-backup-error" class="d-none"></div>'),
        );
    }

    function type(input, value) {
        input.value = value;
        input.dispatchEvent(new Event('input'));
    }

    describe('wireKeywordGate() — reset-settings (single condition)', () => {
        // wireKeywordGate() itself never sets the initial state (see the
        // comment on buildResetSettings() above) — this test pins that
        // contract directly: importing the module must NOT touch a disabled
        // button that was never interacted with.
        it('does not touch the button\'s disabled state before any input event fires', async () => {
            buildResetSettings();
            await boot();
            expect(/** @type {HTMLButtonElement} */ (document.getElementById('reset-settings-submit')).disabled).toBe(true);
        });

        it('stays disabled on a near-miss (case, whitespace, partial match)', async () => {
            buildResetSettings();
            await boot();
            const input = document.getElementById('reset-settings-keyword');
            const submit = /** @type {HTMLButtonElement} */ (document.getElementById('reset-settings-submit'));
            ['reinitialiser', 'REINITIALISER ', ' REINITIALISER', 'REINITIALIS'].forEach((v) => {
                type(input, v);
                expect(submit.disabled).toBe(true);
            });
        });

        it('enables the button on an exact match, and re-disables if the text changes again', async () => {
            buildResetSettings();
            await boot();
            const input = document.getElementById('reset-settings-keyword');
            const submit = /** @type {HTMLButtonElement} */ (document.getElementById('reset-settings-submit'));
            type(input, 'REINITIALISER');
            expect(submit.disabled).toBe(false);
            type(input, 'REINITIALISER!');
            expect(submit.disabled).toBe(true);
        });
    });

    describe('wireKeywordGate() — full-reset (keyword AND checkbox, composed)', () => {
        it('typing the exact keyword alone is not enough without the checkbox', async () => {
            buildFullReset();
            await boot();
            type(document.getElementById('full-reset-keyword'), 'EFFACER');
            expect(/** @type {HTMLButtonElement} */ (document.getElementById('full-reset-submit')).disabled).toBe(true);
        });

        it('checking the box alone, with no keyword typed, is not enough either', async () => {
            buildFullReset();
            await boot();
            const checkbox = /** @type {HTMLInputElement} */ (document.getElementById('full-reset-checkbox'));
            checkbox.checked = true;
            checkbox.dispatchEvent(new Event('change'));
            expect(/** @type {HTMLButtonElement} */ (document.getElementById('full-reset-submit')).disabled).toBe(true);
        });

        it('both together enable the button; unchecking afterwards disables it again', async () => {
            buildFullReset();
            await boot();
            const checkbox = /** @type {HTMLInputElement} */ (document.getElementById('full-reset-checkbox'));
            const submit = /** @type {HTMLButtonElement} */ (document.getElementById('full-reset-submit'));
            type(document.getElementById('full-reset-keyword'), 'EFFACER');
            checkbox.checked = true;
            checkbox.dispatchEvent(new Event('change'));
            expect(submit.disabled).toBe(false);
            checkbox.checked = false;
            checkbox.dispatchEvent(new Event('change'));
            expect(submit.disabled).toBe(true);
        });
    });

    describe('full-reset — the safety copy password, shown and noted first (IT-03b)', () => {
        function armEverythingButTheNotedBox() {
            const checkbox = /** @type {HTMLInputElement} */ (document.getElementById('full-reset-checkbox'));
            checkbox.checked = true;
            checkbox.dispatchEvent(new Event('change'));
            type(document.getElementById('full-reset-keyword'), 'EFFACER');
        }

        it('keeps the button disabled until the password is confirmed noted', async () => {
            buildFullResetWithPassword();
            await boot();
            armEverythingButTheNotedBox();
            expect(/** @type {HTMLButtonElement} */ (document.getElementById('full-reset-submit')).disabled).toBe(true);
        });

        it('shows the password, then lets the operator confirm and submit with it noted', async () => {
            buildFullResetWithPassword();
            global.fetch = vi.fn(() => jsonResponse({ success: true, password: 'AB3DE-F7HJK-MNPQR-STUVW-XYZ23-45678' }));
            await boot();
            const noted = /** @type {HTMLInputElement} */ (document.getElementById('full-reset-password-noted'));
            expect(noted.disabled).toBe(true);

            document.getElementById('full-reset-password-reveal').click();
            await vi.waitFor(() => expect(noted.disabled).toBe(false));
            expect(fetch).toHaveBeenCalledWith('/config/maintenance/reset/full/password', expect.objectContaining({ method: 'POST' }));
            expect(document.getElementById('full-reset-password').querySelector('code').textContent)
                .toBe('AB3DE-F7HJK-MNPQR-STUVW-XYZ23-45678');

            armEverythingButTheNotedBox();
            noted.checked = true;
            noted.dispatchEvent(new Event('change'));
            expect(/** @type {HTMLButtonElement} */ (document.getElementById('full-reset-submit')).disabled).toBe(false);

            global.fetch = vi.fn(() => new Promise(() => {}));
            document.getElementById('full-reset-form').dispatchEvent(new Event('submit', { cancelable: true }));
            await vi.waitFor(() => expect(fetch).toHaveBeenCalled());
            expect(JSON.parse(fetch.mock.calls[0][1].body)).toEqual(expect.objectContaining({ password_noted: true }));
        });

        it('says why and keeps the box locked when the password cannot be shown', async () => {
            buildFullResetWithPassword();
            global.fetch = vi.fn(() => jsonResponse({ success: false, error: 'Le mot de passe n\'a pas pu être conservé.' }, 500));
            await boot();

            document.getElementById('full-reset-password-reveal').click();
            await vi.waitFor(() => expect(document.getElementById('full-reset-password').textContent).toContain('conservé'));
            expect(/** @type {HTMLInputElement} */ (document.getElementById('full-reset-password-noted')).disabled).toBe(true);
        });
    });

    // A host that cannot encrypt takes no copy (issue #2138): saying so is
    // one more box, and the server is told the answer.
    it('full-reset without a possible copy waits for that to be accepted, and sends it', async () => {
        buildFullReset();
        document.getElementById('full-reset-form').prepend(el('<input type="checkbox" id="full-reset-no-copy">'));
        global.fetch = vi.fn(() => new Promise(() => {}));
        await boot();
        const submit = /** @type {HTMLButtonElement} */ (document.getElementById('full-reset-submit'));
        const box = /** @type {HTMLInputElement} */ (document.getElementById('full-reset-checkbox'));
        const noCopy = /** @type {HTMLInputElement} */ (document.getElementById('full-reset-no-copy'));
        box.checked = true;
        type(document.getElementById('full-reset-keyword'), 'EFFACER');
        expect(submit.disabled).toBe(true);

        noCopy.checked = true;
        noCopy.dispatchEvent(new Event('change'));
        expect(submit.disabled).toBe(false);

        document.getElementById('full-reset-form').dispatchEvent(new Event('submit', { cancelable: true }));
        await vi.waitFor(() => expect(fetch).toHaveBeenCalled());
        expect(JSON.parse(fetch.mock.calls[0][1].body)).toEqual(expect.objectContaining({ no_copy_accepted: true }));
    });

    describe('reset-settings-form submit + pollResetStatus()', () => {
        async function submitReady() {
            buildResetSettings();
            type(document.getElementById('reset-settings-keyword'), 'REINITIALISER');
        }

        it('POSTs the typed keyword and CSRF token', async () => {
            await submitReady();
            global.fetch = vi.fn(() => jsonResponse({}));
            await boot();
            type(document.getElementById('reset-settings-keyword'), 'REINITIALISER');
            document.getElementById('reset-settings-form').dispatchEvent(new Event('submit', { cancelable: true }));
            await vi.waitFor(() => expect(fetch).toHaveBeenCalledWith('/config/maintenance/reset/settings', expect.objectContaining({
                body: JSON.stringify({ confirm_keyword: 'REINITIALISER', _csrf_token: 'tok' }),
            })));
        });

        it('reloads the page once the reset completes', async () => {
            await submitReady();
            global.fetch = vi.fn()
                .mockResolvedValueOnce({ json: () => Promise.resolve({ success: true, action_id: 1 }) })
                .mockResolvedValueOnce({ json: () => Promise.resolve({ status: 'done' }) });
            Object.defineProperty(window, 'location', { configurable: true, value: { reload: vi.fn() } });
            vi.useFakeTimers();
            await boot();
            type(document.getElementById('reset-settings-keyword'), 'REINITIALISER');
            document.getElementById('reset-settings-form').dispatchEvent(new Event('submit', { cancelable: true }));
            await vi.advanceTimersByTimeAsync(3000);
            expect(window.location.reload).toHaveBeenCalled();
        });

        // The exact contract this file's own comment documents: a 404 on
        // reset-status means the action wiped its own tracking row along
        // with the settings table -- that IS success, not an error.
        it('treats a 404 on the status poll as success (the operation wiped its own tracking row)', async () => {
            await submitReady();
            global.fetch = vi.fn()
                .mockResolvedValueOnce({ json: () => Promise.resolve({ success: true, action_id: 1 }) })
                .mockResolvedValueOnce({ ok: false, status: 404, json: () => Promise.resolve({}) });
            Object.defineProperty(window, 'location', { configurable: true, value: { reload: vi.fn() } });
            vi.useFakeTimers();
            await boot();
            type(document.getElementById('reset-settings-keyword'), 'REINITIALISER');
            document.getElementById('reset-settings-form').dispatchEvent(new Event('submit', { cancelable: true }));
            await vi.advanceTimersByTimeAsync(3000);
            expect(window.location.reload).toHaveBeenCalled();
        });

        it('shows the failure message and re-arms the keyword gate on a failed reset', async () => {
            await submitReady();
            global.fetch = vi.fn()
                .mockResolvedValueOnce({ json: () => Promise.resolve({ success: true, action_id: 1 }) })
                .mockResolvedValueOnce({ json: () => Promise.resolve({ status: 'failed', error_message: 'Verrou déjà pris.' }) });
            vi.useFakeTimers();
            await boot();
            type(document.getElementById('reset-settings-keyword'), 'REINITIALISER');
            document.getElementById('reset-settings-form').dispatchEvent(new Event('submit', { cancelable: true }));
            await vi.advanceTimersByTimeAsync(3000);
            expect(document.getElementById('reset-settings-error').textContent).toBe('Verrou déjà pris.');
        });

        it('treats "canceled" the same as "failed"', async () => {
            await submitReady();
            global.fetch = vi.fn()
                .mockResolvedValueOnce({ json: () => Promise.resolve({ success: true, action_id: 1 }) })
                .mockResolvedValueOnce({ json: () => Promise.resolve({ status: 'canceled', error_message: 'Annulé.' }) });
            vi.useFakeTimers();
            await boot();
            type(document.getElementById('reset-settings-keyword'), 'REINITIALISER');
            document.getElementById('reset-settings-form').dispatchEvent(new Event('submit', { cancelable: true }));
            await vi.advanceTimersByTimeAsync(3000);
            expect(document.getElementById('reset-settings-error').textContent).toBe('Annulé.');
        });

        it('shows the server error and re-enables the gate\'s own re-check when the launch itself is refused', async () => {
            await submitReady();
            global.fetch = vi.fn(() => jsonResponse({ success: false, error: 'Mot-clé incorrect.' }));
            await boot();
            type(document.getElementById('reset-settings-keyword'), 'REINITIALISER');
            document.getElementById('reset-settings-form').dispatchEvent(new Event('submit', { cancelable: true }));
            await vi.waitFor(() => expect(document.getElementById('reset-settings-error').textContent).toBe('Mot-clé incorrect.'));
        });
    });

    describe('full-reset-form submit — the confirmation gate', () => {
        it('never calls fetch when the visitor declines the confirmation', async () => {
            buildFullReset();
            const checkbox = /** @type {HTMLInputElement} */ (document.getElementById('full-reset-checkbox'));
            checkbox.checked = true;
            checkbox.dispatchEvent(new Event('change'));
            type(document.getElementById('full-reset-keyword'), 'EFFACER');
            global.fetch = vi.fn();
            window.ScoutMagicConfirm.ask = vi.fn(() => Promise.resolve(false));
            await boot();
            checkbox.checked = true; checkbox.dispatchEvent(new Event('change'));
            type(document.getElementById('full-reset-keyword'), 'EFFACER');
            const evt = new Event('submit', { cancelable: true });
            document.getElementById('full-reset-form').dispatchEvent(evt);
            await vi.waitFor(() => expect(window.ScoutMagicConfirm.ask).toHaveBeenCalled());
            await Promise.resolve();
            expect(fetch).not.toHaveBeenCalled();
        });

        it('asks the site dialog — never the native box — before wiping everything', async () => {
            buildFullReset();
            const nativeConfirm = vi.fn(() => true);
            window.confirm = nativeConfirm;
            global.fetch = vi.fn(() => jsonResponse({ success: true, action_id: 1 }));
            await boot();
            const checkbox = /** @type {HTMLInputElement} */ (document.getElementById('full-reset-checkbox'));
            checkbox.checked = true; checkbox.dispatchEvent(new Event('change'));
            type(document.getElementById('full-reset-keyword'), 'EFFACER');
            document.getElementById('full-reset-form').dispatchEvent(new Event('submit', { cancelable: true }));

            await vi.waitFor(() => expect(fetch).toHaveBeenCalled());
            expect(nativeConfirm).not.toHaveBeenCalled();
            expect(window.ScoutMagicConfirm.ask).toHaveBeenCalledWith(expect.objectContaining({
                message: 'Cette action est irréversible : toutes les données du site seront définitivement supprimées. Continuer ?',
                confirmLabel: 'Tout supprimer',
            }));
            expect(window.ScoutMagicConfirm.ask.mock.invocationCallOrder[0])
                .toBeLessThan(fetch.mock.invocationCallOrder[0]);
        });

        it('redirects to "/" both when the reset completes and when the status poll 404s (both mean everything, including the tracking row, is gone)', async () => {
            buildFullReset();
            const checkbox = /** @type {HTMLInputElement} */ (document.getElementById('full-reset-checkbox'));
            Object.defineProperty(window, 'location', { configurable: true, value: { href: '' } });
            global.fetch = vi.fn()
                .mockResolvedValueOnce({ json: () => Promise.resolve({ success: true, action_id: 1 }) })
                .mockResolvedValueOnce({ ok: false, status: 404, json: () => Promise.resolve({}) });
            vi.useFakeTimers();
            await boot();
            checkbox.checked = true; checkbox.dispatchEvent(new Event('change'));
            type(document.getElementById('full-reset-keyword'), 'EFFACER');
            document.getElementById('full-reset-form').dispatchEvent(new Event('submit', { cancelable: true }));
            await vi.advanceTimersByTimeAsync(3000);
            expect(window.location.href).toBe('/');
        });
    });

    // The dialog is asynchronous, so the submit event itself is ALWAYS
    // stopped and the confirmed restore is re-sent by hand — since issue
    // #753 with fetch(), asking for JSON, so that a refusal is shown under
    // the form at once. That POST is what these tests watch for.
    describe('restore-backup-form submit — the confirmation gate + classic multipart submit', () => {
        it('declining the confirmation submits nothing and leaves the button usable', async () => {
            buildRestoreBackup();
            const nativeSubmit = vi.spyOn(HTMLFormElement.prototype, 'submit').mockImplementation(() => {});
            window.ScoutMagicConfirm.ask = vi.fn(() => Promise.resolve(false));
            await boot();
            const evt = new Event('submit', { cancelable: true });
            document.getElementById('restore-backup-form').dispatchEvent(evt);
            await vi.waitFor(() => expect(window.ScoutMagicConfirm.ask).toHaveBeenCalled());
            await Promise.resolve();

            expect(evt.defaultPrevented).toBe(true);
            expect(nativeSubmit).not.toHaveBeenCalled();
            expect(/** @type {HTMLButtonElement} */ (document.getElementById('restore-backup-submit')).disabled).toBe(false);
        });

        it('accepting the confirmation disables the submit button and POSTs the form itself, asking for JSON', async () => {
            buildRestoreBackup();
            global.fetch = vi.fn(() => new Promise(() => {}));
            await boot();
            const form = /** @type {HTMLFormElement} */ (document.getElementById('restore-backup-form'));
            form.dispatchEvent(new Event('submit', { cancelable: true }));
            await vi.waitFor(() => expect(fetch).toHaveBeenCalledTimes(1));

            expect(fetch).toHaveBeenCalledWith(form.action, expect.objectContaining({
                method: 'POST', headers: { Accept: 'application/json' },
            }));

            expect(window.ScoutMagicConfirm.ask).toHaveBeenCalledWith(expect.objectContaining({
                message: 'Cette action va remplacer les données actuelles par celles de la sauvegarde sélectionnée. Continuer ?',
                confirmLabel: 'Restaurer',
            }));
            expect(/** @type {HTMLButtonElement} */ (document.getElementById('restore-backup-submit')).disabled).toBe(true);
        });

        it('refuses a server restore with nothing to restore, before any confirmation', async () => {
            buildRestoreBackup();
            const select = /** @type {HTMLSelectElement} */ (document.getElementById('restore-backup-id'));
            select.innerHTML = '';
            select.disabled = true;
            window.ScoutMagicConfirm = { ask: vi.fn(() => Promise.resolve(true)) };
            await boot();

            document.getElementById('restore-backup-form').dispatchEvent(new Event('submit', { cancelable: true }));

            expect(window.ScoutMagicConfirm.ask).not.toHaveBeenCalled();
            expect(document.getElementById('restore-backup-error').textContent).toContain('Aucune sauvegarde de ce serveur');
        });

        it('toggleRestoreSource() shows the upload picker and hides the server picker when "upload" is selected', async () => {
            buildRestoreBackup();
            await boot();
            const uploadRadio = /** @type {HTMLInputElement} */ (document.getElementById('restore-source-upload'));
            uploadRadio.checked = true;
            uploadRadio.dispatchEvent(new Event('change'));
            expect(document.getElementById('restore-upload-picker').classList.contains('d-none')).toBe(false);
            expect(document.getElementById('restore-server-picker').classList.contains('d-none')).toBe(true);
        });

        /**
         * The password field (issue #619, IT-06): hidden for an archive of
         * this server, whose password the site kept; shown for an upload,
         * and for the one server archive flagged as never having had its
         * password kept — a full backup from before IT-03.
         */
        it('shows the password field for an upload and for a server archive whose password was never kept', async () => {
            buildRestoreBackup();
            document.getElementById('restore-backup-id').innerHTML =
                '<option value="1">récente</option><option value="2" data-needs-password="1">ancienne</option>';
            appendAll(el('<div id="restore-password-field" class="d-none"></div>'));
            await boot();
            const field = document.getElementById('restore-password-field');
            const select = /** @type {HTMLSelectElement} */ (document.getElementById('restore-backup-id'));
            expect(field.classList.contains('d-none')).toBe(true);

            select.value = '2';
            select.dispatchEvent(new Event('change'));
            expect(field.classList.contains('d-none')).toBe(false);

            select.value = '1';
            select.dispatchEvent(new Event('change'));
            expect(field.classList.contains('d-none')).toBe(true);

            const uploadRadio = /** @type {HTMLInputElement} */ (document.getElementById('restore-source-upload'));
            uploadRadio.checked = true;
            uploadRadio.dispatchEvent(new Event('change'));
            expect(field.classList.contains('d-none')).toBe(false);
        });
    });

    describe('restore-backup-form submit — chunked upload of a large archive (audit M2)', () => {
        function buildChunkedRestore() {
            appendAll(
                el(`<form id="restore-backup-form">
                    <input type="hidden" name="_csrf_token" value="form-tok">
                    <input type="hidden" name="upload_id" id="restore-upload-id" value="">
                    <input type="file" id="restore-backup-file">
                    <input id="restore-backup-keyword">
                    <button type="submit" id="restore-backup-submit"></button>
                </form>`),
                el('<input type="radio" name="restore-source" id="restore-source-server">'),
                el('<input type="radio" name="restore-source" id="restore-source-upload" checked>'),
                el('<div id="restore-server-picker"><select id="restore-backup-id"><option value="5">Configuration</option></select></div>'),
                el('<div id="restore-upload-picker"></div>'),
                el('<div id="restore-backup-progress" class="d-none"></div>'),
                el('<div id="restore-backup-error" class="d-none"></div>'),
            );
        }

        function selectFile(size) {
            const file = new File(['x'], 'backup.zip');
            Object.defineProperty(file, 'size', { value: size });
            Object.defineProperty(document.getElementById('restore-backup-file'), 'files', {
                configurable: true, value: [file],
            });
        }

        function submitForm() {
            const evt = new Event('submit', { cancelable: true });
            document.getElementById('restore-backup-form').dispatchEvent(evt);
            return evt;
        }

        it('intercepts the submit for a large file: chunks first, then POSTs with upload_id and no file', async () => {
            buildChunkedRestore();
            selectFile(100 * 1024 * 1024);
            global.fetch = vi.fn(() => new Promise(() => {}));
            let resolveUpload;
            window.ScoutMagicChunkedUpload = {
                CHUNK_THRESHOLD: 24 * 1024 * 1024,
                uploadInChunks: vi.fn(() => new Promise((resolve) => { resolveUpload = resolve; })),
            };
            await boot();

            const evt = submitForm();
            await vi.waitFor(() => expect(window.ScoutMagicChunkedUpload.uploadInChunks).toHaveBeenCalled());

            expect(evt.defaultPrevented).toBe(true);
            expect(window.ScoutMagicChunkedUpload.uploadInChunks).toHaveBeenCalledWith(
                expect.anything(), '/config/maintenance/restore-upload-chunk',
                // The chunker's token now comes from ScoutMagicApi.csrfToken()
                // (the page-level meta tag), not the form's hidden input.
                expect.objectContaining({ csrfToken: 'tok' }),
            );
            expect(document.getElementById('restore-backup-progress').classList.contains('d-none')).toBe(false);

            resolveUpload({ uploadId: 'f'.repeat(32), data: { success: true } });
            await Promise.resolve(); await Promise.resolve();

            expect(document.getElementById('restore-upload-id').value).toBe('f'.repeat(32));
            await vi.waitFor(() => expect(fetch).toHaveBeenCalledTimes(1));
            expect(fetch.mock.calls[0][1].body.get('upload_id')).toBe('f'.repeat(32));
            // One confirmation, one chunk pass.
            expect(window.ScoutMagicConfirm.ask).toHaveBeenCalledTimes(1);
            expect(window.ScoutMagicChunkedUpload.uploadInChunks).toHaveBeenCalledTimes(1);
        });

        it('lets a small file ride the classic multipart POST untouched', async () => {
            buildChunkedRestore();
            selectFile(1024);
            global.fetch = vi.fn(() => new Promise(() => {}));
            window.ScoutMagicChunkedUpload = {
                CHUNK_THRESHOLD: 24 * 1024 * 1024,
                uploadInChunks: vi.fn(),
            };
            await boot();

            submitForm();
            await vi.waitFor(() => expect(fetch).toHaveBeenCalledTimes(1));

            expect(window.ScoutMagicChunkedUpload.uploadInChunks).not.toHaveBeenCalled();
        });

        it('does not chunk when the source is a server-side backup, whatever the picked file', async () => {
            buildChunkedRestore();
            selectFile(100 * 1024 * 1024);
            document.getElementById('restore-source-upload').checked = false;
            document.getElementById('restore-source-server').checked = true;
            global.fetch = vi.fn(() => new Promise(() => {}));
            window.ScoutMagicChunkedUpload = {
                CHUNK_THRESHOLD: 24 * 1024 * 1024,
                uploadInChunks: vi.fn(),
            };
            await boot();

            submitForm();
            await vi.waitFor(() => expect(fetch).toHaveBeenCalledTimes(1));

            expect(window.ScoutMagicChunkedUpload.uploadInChunks).not.toHaveBeenCalled();
        });

        it('shows the error and re-enables the button when chunking fails', async () => {
            buildChunkedRestore();
            selectFile(100 * 1024 * 1024);
            window.ScoutMagicChunkedUpload = {
                CHUNK_THRESHOLD: 24 * 1024 * 1024,
                uploadInChunks: vi.fn(() => Promise.reject(new Error('Le fichier dépasse la taille maximale autorisée (500 Mo).'))),
            };
            await boot();

            submitForm();
            const errorEl = document.getElementById('restore-backup-error');
            await vi.waitFor(() => expect(errorEl.classList.contains('d-none')).toBe(false));

            expect(errorEl.textContent).toBe('Le fichier dépasse la taille maximale autorisée (500 Mo).');
            expect(/** @type {HTMLButtonElement} */ (document.getElementById('restore-backup-submit')).disabled).toBe(false);
            expect(document.getElementById('restore-backup-progress').classList.contains('d-none')).toBe(true);
        });
    });

    describe('resume polling after a restore redirect (?restore_id=N in the URL)', () => {
        it('does nothing when the URL carries no restore_id', async () => {
            global.fetch = vi.fn();
            Object.defineProperty(window, 'location', { configurable: true, value: { search: '' } });
            await boot();
            expect(fetch).not.toHaveBeenCalled();
        });

        it('immediately starts polling reset-status for the id in the URL, with no form submit needed', async () => {
            appendAll(
                el('<div id="restore-backup-progress" class="d-none"></div>'),
                el('<div id="restore-backup-error" class="d-none"></div>'),
            );
            Object.defineProperty(window, 'location', { configurable: true, value: { search: '?restore_id=99', href: '' } });
            global.fetch = vi.fn()
                .mockResolvedValueOnce({ json: () => Promise.resolve({ status: 'done' }) });
            vi.useFakeTimers();
            await boot();
            expect(document.getElementById('restore-backup-progress').classList.contains('d-none')).toBe(false);
            await vi.advanceTimersByTimeAsync(3000);
            expect(fetch).toHaveBeenCalledWith('/api/maintenance/reset-status/99', expect.anything());
            // Back to the sub-page the restore lives on since IT-06 (issue #619).
            expect(window.location.href).toBe('/config/maintenance/sauvegardes-recentes');
        });

        it('shows the failure message on the resumed poll without redirecting', async () => {
            appendAll(
                el('<div id="restore-backup-progress" class="d-none"></div>'),
                el('<div id="restore-backup-error" class="d-none"></div>'),
            );
            Object.defineProperty(window, 'location', { configurable: true, value: { search: '?restore_id=99', href: '' } });
            global.fetch = vi.fn()
                .mockResolvedValueOnce({ json: () => Promise.resolve({ status: 'failed', error_message: 'Archive corrompue.' }) });
            vi.useFakeTimers();
            await boot();
            await vi.advanceTimersByTimeAsync(3000);
            expect(document.getElementById('restore-backup-error').textContent).toBe('Archive corrompue.');
            expect(document.getElementById('restore-backup-progress').classList.contains('d-none')).toBe(true);
            expect(window.location.href).toBe('');
        });
    });
});

/*
 * The off-site destination's « Tester » button used to live here.
 *
 * It moved to the storage page in IT-05, with everything else about the
 * destination: a Drive folder is a storage location now, and a location
 * already has a « Tester » button of its own
 * (`storage-locations.js`, `tests/js/storage-locations.test.js`). Two
 * buttons testing the same thing, on two pages, is two behaviours to keep
 * in agreement — and exactly the kind of thing that drifts.
 */

/**
 * The off-site passphrase, shown on demand.
 *
 * What is pinned here is that the phrase is **not in the page** until
 * somebody asks for it: an administrator who opened Maintenance to look
 * at the disk usage must not be carrying the key to every archive this
 * site has ever sent off-server, in a document a browser may cache and a
 * screen-sharing call may show.
 */
describe('maintenance.js: revealing the off-site passphrase', () => {
    const MASK = '•••••-•••••-•••••-•••••-•••••-•••••';

    function buildDom() {
        appendAll(
            el(`<div id="remote-backup-passphrase" data-mask="${MASK}">${MASK}</div>`),
            el('<button type="button" id="remote-backup-passphrase-reveal">Afficher la phrase de passe</button>'),
            el('<button type="button" id="remote-backup-passphrase-copy" class="d-none">Copier</button>'),
        );
    }

    it('shows nothing until it is asked, then fetches the phrase', async () => {
        buildDom();
        global.fetch = vi.fn(() => jsonResponse({ success: true, passphrase: 'AB3DE-F7HJK-MNPQR-STUVW-XYZ23-456789' }));
        await boot();

        // Before the click: the page carries a mask and no phrase at all.
        expect(document.getElementById('remote-backup-passphrase').textContent).toBe(MASK);
        expect(fetch).not.toHaveBeenCalled();

        vi.useFakeTimers();
        document.getElementById('remote-backup-passphrase-reveal').click();
        await vi.advanceTimersByTimeAsync(100);

        expect(fetch).toHaveBeenCalledWith('/config/maintenance/remote/passphrase/reveal', expect.anything());
        expect(document.getElementById('remote-backup-passphrase').textContent)
            .toBe('AB3DE-F7HJK-MNPQR-STUVW-XYZ23-456789');
        expect(document.getElementById('remote-backup-passphrase-copy').classList.contains('d-none')).toBe(false);
    });

    it('puts the mask back when it is hidden again', async () => {
        buildDom();
        global.fetch = vi.fn(() => jsonResponse({ success: true, passphrase: 'AB3DE-F7HJK-MNPQR-STUVW-XYZ23-456789' }));
        await boot();

        vi.useFakeTimers();
        const reveal = document.getElementById('remote-backup-passphrase-reveal');
        reveal.click();
        await vi.advanceTimersByTimeAsync(100);
        reveal.click();

        expect(document.getElementById('remote-backup-passphrase').textContent).toBe(MASK);
        expect(reveal.textContent).toBe('Afficher la phrase de passe');
        expect(document.getElementById('remote-backup-passphrase-copy').classList.contains('d-none')).toBe(true);
    });

    /**
     * A refusal says so in the box rather than leaving the mask standing:
     * a reader who pressed the button and saw the bullets unchanged would
     * conclude the button was broken, not that the secrets were.
     */
    it('says so when the phrase cannot be read', async () => {
        buildDom();
        global.fetch = vi.fn(() => jsonResponse({ success: false, message: 'Les secrets de ce site sont illisibles.' }));
        await boot();

        vi.useFakeTimers();
        document.getElementById('remote-backup-passphrase-reveal').click();
        await vi.advanceTimersByTimeAsync(100);

        expect(document.getElementById('remote-backup-passphrase').textContent).toContain('illisibles');
        expect(document.getElementById('remote-backup-passphrase-copy').classList.contains('d-none')).toBe(true);
        expect(document.getElementById('remote-backup-passphrase-reveal').disabled).toBe(false);
    });
});

/**
 * The generated password of one archive (issue #619, IT-03), revealed on
 * demand beside its download button in « Sauvegardes récentes ».
 */
describe('maintenance.js: revealing an archive password', () => {
    function buildDom() {
        appendAll(
            el('<button type="button" data-backup-password="12">clé</button>'),
            el('<output id="backup-password-12" class="d-none"></output>'),
        );
    }

    it('POSTs to the archive own endpoint and shows the password with the note', async () => {
        buildDom();
        global.fetch = vi.fn(() => jsonResponse({ success: true, password: 'AB3DE-F7HJK-MNPQR-STUVW-XYZ23-45678' }));
        await boot();

        document.querySelector('[data-backup-password]').click();
        await vi.waitFor(() => expect(document.getElementById('backup-password-12').classList.contains('d-none')).toBe(false));

        expect(fetch).toHaveBeenCalledWith('/config/maintenance/backup/12/password', expect.objectContaining({ method: 'POST' }));
        const output = document.getElementById('backup-password-12');
        expect(output.querySelector('code').textContent).toBe('AB3DE-F7HJK-MNPQR-STUVW-XYZ23-45678');
        expect(output.textContent).toContain('Notez-le');
    });

    it('hides the password again on a second click', async () => {
        buildDom();
        global.fetch = vi.fn(() => jsonResponse({ success: true, password: 'AB3DE-F7HJK-MNPQR-STUVW-XYZ23-45678' }));
        await boot();
        const button = document.querySelector('[data-backup-password]');

        button.click();
        await vi.waitFor(() => expect(document.getElementById('backup-password-12').classList.contains('d-none')).toBe(false));
        button.click();

        const output = document.getElementById('backup-password-12');
        expect(output.classList.contains('d-none')).toBe(true);
        expect(output.textContent).toBe('');
    });

    it('says why when the server has no password to give', async () => {
        buildDom();
        global.fetch = vi.fn(() => jsonResponse({ success: false, error: 'Aucun mot de passe n\'est conservé pour cette sauvegarde.' }, 404));
        await boot();

        document.querySelector('[data-backup-password]').click();
        await vi.waitFor(() => expect(document.getElementById('backup-password-12').textContent).toContain('Aucun mot de passe'));
        expect(document.getElementById('backup-password-12').querySelector('code')).toBeNull();
    });
});

/**
 * Downloading an archive reveals its password, then serves the file at
 * once (issue #619, IT-06): an archive taken off the server without its
 * password is an archive nobody will open.
 */
describe('maintenance.js: downloading an archive reveals its password', () => {
    function buildDom() {
        const row = el('<li></li>');
        row.append(
            el('<a href="/files/40" class="btn" download target="_blank" rel="noopener">télécharger</a>'),
            el('<button type="button" data-backup-password="12">clé</button>'),
            el('<output id="backup-password-12" class="d-none"></output>'),
        );
        appendAll(row);
    }

    /**
     * Records every click the link receives, and cancels the browser's own
     * handling of it — jsdom has none to give.
     */
    function watchClicks(link) {
        const clicks = [];
        link.addEventListener('click', (e) => {
            clicks.push(e.defaultPrevented);
            e.preventDefault();
        });
        return clicks;
    }

    it('shows the password first, then serves the file through the link itself', async () => {
        buildDom();
        global.fetch = vi.fn(() => jsonResponse({ success: true, password: 'AB3DE-F7HJK-MNPQR-STUVW-XYZ23-45678' }));
        await boot();
        const link = document.querySelector('a[href="/files/40"]');
        const clicks = watchClicks(link);

        link.click();

        // The first click is held back for the password; the second, the
        // link clicking itself once it is shown, is left to the browser —
        // so `download` and `target="_blank"` still apply.
        await vi.waitFor(() => expect(clicks).toEqual([true, false]));
        expect(fetch).toHaveBeenCalledWith('/config/maintenance/backup/12/password', expect.objectContaining({ method: 'POST' }));
        expect(document.getElementById('backup-password-12').querySelector('code').textContent)
            .toBe('AB3DE-F7HJK-MNPQR-STUVW-XYZ23-45678');
    });

    it('still serves the file when the password cannot be read, and says why', async () => {
        buildDom();
        global.fetch = vi.fn(() => Promise.reject(new Error('réseau')));
        await boot();
        const link = document.querySelector('a[href="/files/40"]');
        const clicks = watchClicks(link);

        link.click();

        await vi.waitFor(() => expect(clicks).toEqual([true, false]));
        expect(document.getElementById('backup-password-12').textContent).toContain('n\'a pas pu être lu');
        expect(document.querySelector('[data-backup-password]').disabled).toBe(false);
    });

    it('asks once, and serves the file once, however often the link is clicked while it asks', async () => {
        buildDom();
        let answer;
        global.fetch = vi.fn(() => new Promise((resolve) => { answer = resolve; }));
        await boot();
        const link = document.querySelector('a[href="/files/40"]');
        const clicks = watchClicks(link);

        link.click();
        link.click();
        expect(fetch).toHaveBeenCalledTimes(1);

        answer({ ok: true, status: 200, json: () => Promise.resolve({ success: true, password: 'AB3DE-F7HJK-MNPQR-STUVW-XYZ23-45678' }) });
        await vi.waitFor(() => expect(clicks).toEqual([true, true, false]));
        expect(fetch).toHaveBeenCalledTimes(1);
    });

    /**
     * The installed app sends every file link to its viewer in this same
     * window: an automatic second click would take the password off the
     * screen as it appears. The operator notes it and taps again.
     */
    it('in the installed app, shows the password and waits for a second tap', async () => {
        buildDom();
        // jsdom has no matchMedia: the installed app is described, not spied on.
        window.matchMedia = vi.fn((query) => ({ matches: query === '(display-mode: standalone)' }));
        global.fetch = vi.fn(() => jsonResponse({ success: true, password: 'AB3DE-F7HJK-MNPQR-STUVW-XYZ23-45678' }));
        await boot();
        const link = document.querySelector('a[href="/files/40"]');
        const clicks = watchClicks(link);

        link.click();
        await vi.waitFor(() => expect(document.getElementById('backup-password-12').textContent)
            .toContain('touchez de nouveau'));
        expect(clicks).toEqual([true]);

        link.click();
        expect(clicks).toEqual([true, false]);
        expect(fetch).toHaveBeenCalledTimes(1);
        delete window.matchMedia;
    });

    it('does not ask again once the password is on screen', async () => {
        buildDom();
        global.fetch = vi.fn(() => jsonResponse({ success: true, password: 'AB3DE-F7HJK-MNPQR-STUVW-XYZ23-45678' }));
        await boot();
        document.querySelector('[data-backup-password]').click();
        await vi.waitFor(() => expect(document.getElementById('backup-password-12').classList.contains('d-none')).toBe(false));
        const link = document.querySelector('a[href="/files/40"]');
        const clicks = watchClicks(link);

        link.click();

        expect(clicks).toEqual([false]);
        expect(fetch).toHaveBeenCalledTimes(1);
    });
});

describe('maintenance.js: restore form — sending, checking, then restoring (#753)', () => {
    const ARCHIVE = new File(['x'.repeat(20)], 'sauvegarde.zip', { type: 'application/zip' });

    function buildDom({ active = false } = {}) {
        appendAll(el(`
            <form id="restore-backup-form" method="post" action="/config/maintenance/reset/restore">
                <input type="hidden" name="_csrf_token" value="form-tok">
                <fieldset id="restore-backup-fields"${active ? ' disabled' : ''}>
                    <input type="hidden" name="upload_id" id="restore-upload-id" value="">
                    <input type="radio" name="source" id="restore-source-server" value="server">
                    <input type="radio" name="source" id="restore-source-upload" value="upload" checked>
                    <div id="restore-server-picker"></div>
                    <div id="restore-upload-picker"><input type="file" name="backup_file" id="restore-backup-file"></div>
                    <div id="restore-password-field"><input type="password" name="password" value="secret"></div>
                    <input type="text" name="confirm_keyword" id="restore-backup-keyword">
                    <button type="submit" id="restore-backup-submit" disabled>Restaurer</button>
                </fieldset>
                <output class="d-none" id="restore-backup-progress">
                    <span id="restore-backup-progress-label">Restauration en cours…</span>
                    <div class="progress d-none" id="restore-backup-upload-bar" aria-hidden="true">
                        <div class="progress-bar" style="width: 0%;"></div>
                    </div>
                </output>
                <div class="d-none" id="restore-backup-error" role="alert"></div>
            </form>`));
        const fileInput = document.getElementById('restore-backup-file');
        Object.defineProperty(fileInput, 'files', { value: [ARCHIVE], configurable: true });
    }

    /** The shared helper, stubbed: reports three shares, then resolves or rejects. */
    function stubChunker(outcome) {
        const seen = [];
        window.ScoutMagicChunkedUpload = {
            CHUNK_THRESHOLD: 10,
            uploadInChunks: vi.fn((file, url, options) => {
                for (const sent of [0, 13, 20]) {
                    options.onProgress(sent, 20);
                    seen.push([label(), fill().style.width]);
                }
                return outcome;
            }),
        };
        return seen;
    }

    const label = () => document.getElementById('restore-backup-progress-label').textContent;
    const bar = () => document.getElementById('restore-backup-upload-bar');
    const fill = () => bar().querySelector('.progress-bar');
    const error = () => document.getElementById('restore-backup-error');

    async function submit() {
        const keyword = document.getElementById('restore-backup-keyword');
        keyword.value = 'RESTAURER';
        keyword.dispatchEvent(new Event('input'));
        document.getElementById('restore-backup-form').dispatchEvent(new Event('submit', { cancelable: true }));
        await vi.waitFor(() => expect(window.ScoutMagicConfirm.ask).toHaveBeenCalled());
    }

    it('shows the real share sent, 0 to 100 %, and never says « restauration » while sending', async () => {
        buildDom();
        const seen = stubChunker(new Promise(() => {}));
        await boot();

        await submit();

        await vi.waitFor(() => expect(window.ScoutMagicChunkedUpload.uploadInChunks).toHaveBeenCalled());
        expect(window.ScoutMagicChunkedUpload.uploadInChunks.mock.calls[0][1]).toBe('/config/maintenance/restore-upload-chunk');
        expect(seen).toEqual([
            ['Envoi de la sauvegarde… 0 %', '0%'],
            ['Envoi de la sauvegarde… 65 %', '65%'],
            ['Envoi de la sauvegarde… 100 %', '100%'],
        ]);
        expect(bar().classList.contains('d-none')).toBe(false);
        // The label says the share; the bar only draws it, and gives
        // assistive technology no second value to announce.
        expect(bar().hasAttribute('aria-valuenow')).toBe(false);
    });

    it('checks the archive once it is sent, then follows the restore the server queued', async () => {
        buildDom();
        stubChunker(Promise.resolve({ uploadId: 'abc' }));
        const replaceState = vi.spyOn(window.history, 'replaceState').mockImplementation(() => {});
        let labelWhilePosting = null;
        global.fetch = vi.fn((url) => {
            if (String(url).endsWith('/config/maintenance/reset/restore')) {
                labelWhilePosting = label();
                return jsonResponse({ success: true, action_id: 42 });
            }
            return jsonResponse({ status: 'processing' });
        });
        await boot();

        await submit();

        await vi.waitFor(() => expect(label()).toBe('Restauration en cours…'));
        expect(labelWhilePosting).toBe('Vérification de l\'archive…');
        const [url, init] = global.fetch.mock.calls[0];
        expect(String(url).endsWith('/config/maintenance/reset/restore')).toBe(true);
        expect(init.headers).toEqual({ Accept: 'application/json' });
        expect(init.body.get('upload_id')).toBe('abc');
        expect(bar().classList.contains('d-none')).toBe(true);
        // A reload of the page resumes following the same restore.
        expect(replaceState).toHaveBeenCalledWith(null, '', '?restore_id=42');
    });

    it('says a wrong password at once and gives the form back, nothing polled', async () => {
        buildDom();
        stubChunker(Promise.resolve({ uploadId: 'abc' }));
        global.fetch = vi.fn(() => jsonResponse({ success: false, error: 'Mot de passe ou phrase de passe incorrect.' }, 400));
        await boot();

        await submit();

        await vi.waitFor(() => expect(error().textContent).toBe('Mot de passe ou phrase de passe incorrect.'));
        expect(error().classList.contains('d-none')).toBe(false);
        expect(document.getElementById('restore-backup-progress').classList.contains('d-none')).toBe(true);
        expect(document.getElementById('restore-upload-id').value).toBe('');
        expect(document.getElementById('restore-backup-submit').disabled).toBe(false);
        expect(global.fetch).toHaveBeenCalledTimes(1);
    });

    it('stops the progress and shows the error when the upload itself fails', async () => {
        buildDom();
        stubChunker(Promise.reject(new Error('Une restauration est déjà en attente ou en cours.')));
        global.fetch = vi.fn();
        await boot();

        await submit();

        await vi.waitFor(() => expect(error().textContent).toBe('Une restauration est déjà en attente ou en cours.'));
        expect(document.getElementById('restore-backup-progress').classList.contains('d-none')).toBe(true);
        expect(global.fetch).not.toHaveBeenCalled();
    });

    it('cannot be launched while a restore is already alive', async () => {
        buildDom({ active: true });
        await boot();

        const keyword = document.getElementById('restore-backup-keyword');
        keyword.value = 'RESTAURER';
        keyword.dispatchEvent(new Event('input'));

        expect(document.getElementById('restore-backup-submit').matches(':disabled')).toBe(true);
    });
});

describe('maintenance.js: « Télécharger » asks whether the archive is still there (#847)', () => {
    function buildRow({ withPassword = false } = {}) {
        appendAll(el(`
            <ul>
                <li data-backup-row="7">
                    <div data-backup-badges>
                        <span class="badge">Planifiée</span>
                        <span class="badge text-bg-success" data-backup-integrity>Vérifiée</span>
                    </div>
                    <span data-backup-download="7"><a href="/files/42" download>dl</a></span>
                    ${withPassword ? '<button type="button" data-backup-password="7">clé</button>' : ''}
                    ${withPassword ? '<output class="d-none" id="backup-password-7"></output>' : ''}
                    <output class="d-none" id="backup-vanished-7"></output>
                </li>
            </ul>`));
    }

    /** Every click that reaches the document, and whether it was let through. */
    function watchClicks() {
        const followed = [];
        document.addEventListener('click', (event) => {
            if (event.target.closest?.('a[href="/files/42"]')) followed.push(!event.defaultPrevented);
        });
        return followed;
    }

    const link = () => document.querySelector('a[href="/files/42"]');

    it('follows the link once the archive is confirmed present', async () => {
        buildRow();
        global.fetch = vi.fn(() => jsonResponse({ archive: true, dump: true }));
        await boot();
        const followed = watchClicks();

        link().click();

        await vi.waitFor(() => expect(followed).toEqual([false, true]));
        expect(fetch).toHaveBeenCalledWith('/config/maintenance/backup/7/presence', expect.objectContaining({
            headers: { Accept: 'application/json' },
        }));
    });

    it('opens nothing when the archive is gone, and the row says so without a reload', async () => {
        buildRow();
        appendAll(el('<select id="restore-backup-id"><option value="7">Planifiée</option></select>'));
        global.fetch = vi.fn(() => jsonResponse({ archive: false, dump: true }));
        await boot();
        const followed = watchClicks();

        link().click();

        const message = document.getElementById('backup-vanished-7');
        await vi.waitFor(() => expect(message.classList.contains('d-none')).toBe(false));
        expect(message.textContent).toBe('L\'archive de cette sauvegarde n\'est plus sur ce serveur. Elle ne peut plus '
            + 'être téléchargée ni restaurée ; vous pouvez supprimer la ligne.');
        expect(followed).toEqual([false]);
        expect(document.querySelector('[data-backup-download]')).toBeNull();
        expect(document.querySelector('[data-backup-missing]').textContent).toBe('Archive absente');
        expect(document.querySelector('[data-backup-integrity]')).toBeNull();
        expect(document.querySelector('#restore-backup-id option[value="7"]')).toBeNull();
    });

    it('follows the link when the question itself fails — never a false « absent »', async () => {
        buildRow();
        global.fetch = vi.fn(() => Promise.reject(new Error('réseau')));
        await boot();
        const followed = watchClicks();

        link().click();

        await vi.waitFor(() => expect(followed).toEqual([false, true]));
        expect(document.getElementById('backup-vanished-7').classList.contains('d-none')).toBe(true);
    });

    it('checks the click the password reveal sends, not the one it took — the file is served once', async () => {
        buildRow({ withPassword: true });
        global.fetch = vi.fn((url) => (String(url).endsWith('/presence')
            ? jsonResponse({ archive: true, dump: true })
            : jsonResponse({ success: true, password: 'mot-de-passe' })));
        await boot();
        const followed = watchClicks();

        link().click();

        await vi.waitFor(() => expect(followed.filter(Boolean)).toHaveLength(1));
        await new Promise((resolve) => setTimeout(resolve, 20));
        expect(followed.filter(Boolean)).toHaveLength(1);
        expect(fetch.mock.calls.filter(([url]) => String(url).endsWith('/presence'))).toHaveLength(1);
    });
});

describe('maintenance.js + file-viewer.js: the same check in the installed app (#847)', () => {
    const originalLocation = Object.getOwnPropertyDescriptor(window, 'location');
    const originalMatchMedia = window.matchMedia;

    function standalone() {
        window.matchMedia = /** @type {any} */ ((query) => ({
            matches: query === '(display-mode: standalone)',
            media: query,
            addEventListener() {},
            removeEventListener() {},
        }));
        const assign = vi.fn();
        Object.defineProperty(window, 'location', {
            configurable: true,
            value: { ...window.location, href: 'http://localhost/config/maintenance/sauvegardes-recentes', assign },
        });
        return assign;
    }

    function restore() {
        Object.defineProperty(window, 'location', originalLocation);
        window.matchMedia = originalMatchMedia;
    }

    async function bootWithViewer() {
        await boot();
        await import('../../public/assets/js/file-viewer.js');
    }

    function buildRow() {
        appendAll(el(`
            <ul><li data-backup-row="7">
                <div data-backup-badges><span class="badge">Planifiée</span></div>
                <span data-backup-download="7"><a href="/files/42" download>dl</a></span>
                <output class="d-none" id="backup-vanished-7"></output>
            </li></ul>`));
    }

    it('reaches the viewer only after the archive is confirmed present', async () => {
        const assign = standalone();
        try {
            buildRow();
            let answer;
            global.fetch = vi.fn(() => new Promise((resolve) => { answer = resolve; }));
            await bootWithViewer();

            document.querySelector('a[href="/files/42"]').click();
            await vi.waitFor(() => expect(fetch).toHaveBeenCalled());
            expect(assign).not.toHaveBeenCalled();

            answer({ ok: true, status: 200, json: () => Promise.resolve({ archive: true, dump: true }) });
            await vi.waitFor(() => expect(assign).toHaveBeenCalledTimes(1));
            expect(assign.mock.calls[0][0]).toMatch(/\/files\/42$/);
        } finally {
            restore();
        }
    });

    it('navigates nowhere when the archive is gone', async () => {
        const assign = standalone();
        try {
            buildRow();
            global.fetch = vi.fn(() => jsonResponse({ archive: false, dump: true }));
            await bootWithViewer();

            document.querySelector('a[href="/files/42"]').click();

            await vi.waitFor(() => expect(document.getElementById('backup-vanished-7').classList.contains('d-none')).toBe(false));
            expect(assign).not.toHaveBeenCalled();
        } finally {
            restore();
        }
    });
});

describe('maintenance.js: « Configuration seule » says what its restore touches (#847)', () => {
    it('shows the chosen option\'s note, and hides it for another backup or an upload', async () => {
        appendAll(
            el('<input type="radio" name="source" id="restore-source-server" checked>'),
            el('<input type="radio" name="source" id="restore-source-upload">'),
            el(`<select id="restore-backup-id">
                    <option value="1">Planifiée</option>
                    <option value="2" data-config-note="Seuls les réglages et l'état des modules reviendront au 8 octobre 2026.">Configuration seule</option>
                </select>`),
            el('<div class="form-text d-none" id="restore-config-note"></div>'),
        );
        await boot();
        const select = /** @type {HTMLSelectElement} */ (document.getElementById('restore-backup-id'));
        const note = document.getElementById('restore-config-note');
        expect(note.classList.contains('d-none')).toBe(true);

        select.value = '2';
        select.dispatchEvent(new Event('change'));
        expect(note.classList.contains('d-none')).toBe(false);
        expect(note.textContent).toBe('Seuls les réglages et l\'état des modules reviendront au 8 octobre 2026.');

        const upload = /** @type {HTMLInputElement} */ (document.getElementById('restore-source-upload'));
        upload.checked = true;
        upload.dispatchEvent(new Event('change'));
        expect(note.classList.contains('d-none')).toBe(true);
    });
});

describe('maintenance.js: « Annuler cette restauration » (#847, part 3)', () => {
    it('chooses the copy taken before the last restore in the form and asks for the keyword', async () => {
        appendAll(
            el('<button type="button" data-undo-restore="7">Annuler cette restauration</button>'),
            el('<input type="radio" name="source" id="restore-source-server">'),
            el('<input type="radio" name="source" id="restore-source-upload" checked>'),
            el(`<select id="restore-backup-id">
                    <option value="3">Planifiée</option>
                    <option value="7" data-config-note="Le site reviendra à son état d'avant la dernière restauration.">Annuler la dernière restauration</option>
                </select>`),
            el('<div class="form-text d-none" id="restore-config-note"></div>'),
            el('<div id="maintenance-restore"></div>'),
            el('<form><input type="text" id="restore-backup-keyword"><button type="submit">Restaurer</button></form>'),
        );
        const restoreCard = document.getElementById('maintenance-restore');
        restoreCard.scrollIntoView = vi.fn();
        await boot();

        /** @type {HTMLButtonElement} */ (document.querySelector('[data-undo-restore]')).click();

        expect(/** @type {HTMLSelectElement} */ (document.getElementById('restore-backup-id')).value).toBe('7');
        expect(/** @type {HTMLInputElement} */ (document.getElementById('restore-source-server')).checked).toBe(true);
        expect(document.getElementById('restore-config-note').textContent)
            .toBe('Le site reviendra à son état d\'avant la dernière restauration.');
        expect(restoreCard.scrollIntoView).toHaveBeenCalled();
        expect(document.activeElement?.id).toBe('restore-backup-keyword');
    });
});

describe('maintenance.js: « Copies hors site » (#847, part 4)', () => {
    const LISTED = `<div id="remote-copies-content">
        <ul><li data-remote-copy="scoutmagic-a-g1.zip"><button type="button" data-remote-restore="scoutmagic-a-g1.zip" data-remote-current="0">Restaurer</button></li></ul>
        <form class="d-none" id="remote-restore-form">
            <input type="hidden" id="remote-restore-name">
            <div class="d-none" id="remote-restore-phrase-field"><input type="password" id="remote-restore-phrase"></div>
            <input type="text" id="remote-restore-keyword">
            <button type="submit" id="remote-restore-submit">Restaurer cette copie</button>
            <div class="d-none" id="remote-restore-error"></div>
        </form>
    </div>`;

    function htmlResponse(html, extra = {}) {
        return Promise.resolve({ ok: true, status: 200, redirected: false, text: () => Promise.resolve(html), ...extra });
    }

    async function flush() {
        for (let i = 0; i < 6; i++) await Promise.resolve();
        await new Promise((resolve) => setTimeout(resolve, 0));
    }

    it('loads itself once the page is shown, without the page waiting on it', async () => {
        appendAll(el('<div id="remote-copies" data-remote-copies-url="/config/maintenance/remote-backup/archives"><p>Lecture…</p></div>'));
        const fetchSpy = vi.spyOn(globalThis, 'fetch').mockImplementation(() => htmlResponse(LISTED));

        await boot();
        await flush();

        expect(fetchSpy).toHaveBeenCalledWith('/config/maintenance/remote-backup/archives', expect.anything());
        expect(document.querySelector('[data-remote-copy]')).not.toBeNull();
    });

    it('asks the phrase of a copy of an older phrase, and refuses without the keyword', async () => {
        appendAll(el('<div id="remote-copies" data-remote-copies-url="/x"></div>'));
        const fetchSpy = vi.spyOn(globalThis, 'fetch').mockImplementation(() => htmlResponse(LISTED));
        await boot();
        await flush();

        /** @type {HTMLButtonElement} */ (document.querySelector('[data-remote-restore]')).click();
        expect(document.getElementById('remote-restore-form').classList.contains('d-none')).toBe(false);
        expect(document.getElementById('remote-restore-phrase-field').classList.contains('d-none')).toBe(false);
        expect(/** @type {HTMLInputElement} */ (document.getElementById('remote-restore-name')).value).toBe('scoutmagic-a-g1.zip');

        document.getElementById('remote-restore-form').dispatchEvent(new Event('submit', { cancelable: true }));
        expect(document.getElementById('remote-restore-error').textContent).toBe('Tapez RESTAURER pour confirmer.');
        expect(fetchSpy).toHaveBeenCalledTimes(1);
    });

    it('sends the name, the phrase and the keyword, then shows the server\'s refusal', async () => {
        appendAll(el('<div id="remote-copies" data-remote-copies-url="/x"></div>'));
        const fetchSpy = vi.spyOn(globalThis, 'fetch').mockImplementation((url) => (
            url === '/config/maintenance/remote-backup/restore'
                ? jsonResponse({ success: false, message: 'Cette copie n\'est pas sur la destination hors site.' }, 404)
                : htmlResponse(LISTED)
        ));
        await boot();
        await flush();

        /** @type {HTMLButtonElement} */ (document.querySelector('[data-remote-restore]')).click();
        /** @type {HTMLInputElement} */ (document.getElementById('remote-restore-phrase')).value = 'ancienne';
        /** @type {HTMLInputElement} */ (document.getElementById('remote-restore-keyword')).value = 'RESTAURER';
        document.getElementById('remote-restore-form').dispatchEvent(new Event('submit', { cancelable: true }));
        await flush();

        const call = fetchSpy.mock.calls.find(([url]) => url === '/config/maintenance/remote-backup/restore');
        expect(JSON.parse(call[1].body)).toMatchObject({
            name: 'scoutmagic-a-g1.zip', passphrase: 'ancienne', confirm_keyword: 'RESTAURER',
        });
        expect(document.getElementById('remote-restore-error').textContent)
            .toBe('Cette copie n\'est pas sur la destination hors site.');
    });

    it('offers a retry when the destination did not answer', async () => {
        appendAll(el('<div id="remote-copies" data-remote-copies-url="/x"></div>'));
        const fetchSpy = vi.spyOn(globalThis, 'fetch').mockImplementation(() => htmlResponse(
            '<div id="remote-copies-content"><button type="button" data-remote-retry>Réessayer</button></div>'
        ));
        await boot();
        await flush();

        /** @type {HTMLButtonElement} */ (document.querySelector('[data-remote-retry]')).click();
        await flush();

        expect(fetchSpy).toHaveBeenCalledTimes(2);
    });

    it('reads the card again while a copy is being brought back', async () => {
        vi.useFakeTimers();
        appendAll(el('<div id="remote-copies" data-remote-copies-url="/x"></div>'));
        const fetchSpy = vi.spyOn(globalThis, 'fetch').mockImplementation(() => htmlResponse(
            '<div id="remote-copies-content" data-remote-busy="1">Rapatriement…</div>'
        ));
        await boot();
        for (let i = 0; i < 6; i++) await Promise.resolve();

        await vi.advanceTimersByTimeAsync(4000);

        expect(fetchSpy.mock.calls.length).toBeGreaterThanOrEqual(2);
    });

    it('keeps a single chain of polls when a retry comes in while one is pending', async () => {
        vi.useFakeTimers();
        appendAll(el('<div id="remote-copies" data-remote-copies-url="/x"></div>'));
        const fetchSpy = vi.spyOn(globalThis, 'fetch').mockImplementation(() => htmlResponse(
            '<div id="remote-copies-content" data-remote-busy="1"><button type="button" data-remote-retry>Réessayer</button></div>'
        ));
        await boot();
        for (let i = 0; i < 6; i++) await Promise.resolve();

        /** @type {HTMLButtonElement} */ (document.querySelector('[data-remote-retry]')).click();
        for (let i = 0; i < 6; i++) await Promise.resolve();
        const before = fetchSpy.mock.calls.length;
        await vi.advanceTimersByTimeAsync(4000);

        expect(fetchSpy.mock.calls.length - before).toBe(1);
    });

    it('shows the session-expired answer when the token is refused', async () => {
        appendAll(el('<div id="remote-copies" data-remote-copies-url="/x"></div>'));
        vi.spyOn(globalThis, 'fetch').mockImplementation((url) => (
            url === '/config/maintenance/remote-backup/restore'
                ? jsonResponse({ success: false, error: 'Votre session a expiré.' }, 403)
                : htmlResponse(LISTED)
        ));
        await boot();
        await flush();

        /** @type {HTMLButtonElement} */ (document.querySelector('[data-remote-restore]')).click();
        /** @type {HTMLInputElement} */ (document.getElementById('remote-restore-keyword')).value = 'RESTAURER';
        document.getElementById('remote-restore-form').dispatchEvent(new Event('submit', { cancelable: true }));
        await flush();

        expect(document.getElementById('remote-restore-error').textContent).toBe('Votre session a expiré.');
    });

    it('says so when the card cannot be read', async () => {
        appendAll(el('<div id="remote-copies" data-remote-copies-url="/x"></div>'));
        vi.spyOn(globalThis, 'fetch').mockImplementation(() => Promise.resolve({ ok: false, status: 500, redirected: false }));
        await boot();
        await flush();

        expect(document.getElementById('remote-copies').textContent).toBe('Les copies hors site n\'ont pas pu être lues.');
    });
});
