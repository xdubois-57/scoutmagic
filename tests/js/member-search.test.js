// Isolated JavaScript unit test — jsdom-simulated DOM only. No PHP server,
// no MySQL, no real network: fetch is mocked, and so are the two site-wide
// dialog toolboxes (window.ScoutMagicToast, window.ScoutMagicConfirm) that
// base.html.twig loads on every page. Exercises the REAL implementation in
// public/assets/js/member-search.js (imported below, never reimplemented
// here). That file is an IIFE that reads the DOM at import time, so each
// test builds its fixture first and then imports the module via
// vi.resetModules() + await import().
//
// The fixtures mirror the TWO screens this file now serves, which used to
// be one: admin/members/search.html.twig's export form with its selected[]
// checkboxes, and admin/members/show.html.twig's scout-year offset buttons
// and departure controls. Each half guards on its own anchor, so the
// combined fixture below is not a page that exists any more — it is what
// proves neither half needs the other to be present.
//
// Both screens render member personal data (AGENTS.md § Security checklist),
// so two of the cases below are specifically about a member name or a
// server-sent label carrying a quote or a <script>: nothing here may turn
// either into markup.
import { beforeEach, describe, expect, it, vi } from 'vitest';

/** One result row, exactly as admin/members/_result_row.html.twig renders it. */
function resultRow(id, lastName, firstName) {
    return `
    <div class="d-flex align-items-center gap-2">
        <label>
            <input class="form-check-input member-export-checkbox m-0" type="checkbox" name="selected[]"
                   value="${id}" aria-label="Sélectionner ${lastName} ${firstName} pour l'export">
        </label>
        <a href="/admin/members/${id}"><div>${lastName}, ${firstName}</div></a>
    </div>`;
}

const EXPORT_FORM = `
    <form method="get" action="/admin/members/export" id="member-export-form">
        <input type="checkbox" id="member-export-select-all">
        <a href="/admin/members/export" id="member-export-all-link">Exporter les résultats</a>
        <button type="submit" id="member-export-selection-btn">
            Exporter la sélection<span id="member-export-selection-count"></span>
        </button>
        ${resultRow(101, 'Dupont', 'Camille')}
        ${resultRow(102, 'Martin', 'Alex')}
    </form>`;

/** The two interactive cards of admin/members/show.html.twig. */
const MEMBER_PAGE = `
    <div>
        <div id="scout-year-offset-card" data-member-year-id="101">
            <button type="button" class="btn offset-btn" data-offset="-1">−1</button>
            <button type="button" class="btn offset-btn active" data-offset="0">0</button>
            <button type="button" class="btn offset-btn" data-offset="1">+1</button>
            <span class="rounded-circle d-inline-block" id="scout-year-offset-dot"></span>
            <span id="scout-year-offset-label">Louveteaux 2</span>
        </div>
        <div class="mt-4" id="departure-card" data-member-year-id="101">
            <input type="checkbox" class="form-check-input" id="departure-checkbox">
            <div class="mt-2" id="departure-comment-row" style="display:none;">
                <textarea id="departure-comment"></textarea>
            </div>
        </div>
    </div>`;

/** The « Ajouter à mes contacts » dialog of admin/members/show.html.twig. */
const CONTACT_CARD_DIALOG = `
    <div class="modal fade" id="contact-card-modal" tabindex="-1">
        <div class="modal-body">
            <img id="contact-card-qr" alt="Code QR de la fiche de contact" data-member-year-id="101">
            <output id="contact-card-qr-error" class="alert alert-warning d-none d-block small">
                Le code QR n'a pas pu être affiché. Téléchargez le fichier de contact ci-dessous.
            </output>
            <p id="contact-card-qr-hint">Scannez le code avec l'appareil photo du téléphone.</p>
        </div>
    </div>`;

const PAGE = EXPORT_FORM + MEMBER_PAGE + CONTACT_CARD_DIALOG;

/** The site-wide envelope for a JSON answer the server really sent. */
function jsonResponse(body, status = 200) {
    return Promise.resolve({ ok: status < 400, status, json: () => Promise.resolve(body) });
}

/** An HTML error page: the 500 that is not JSON, and never a save. */
function htmlErrorResponse(status = 500) {
    return Promise.resolve({
        ok: false,
        status,
        json: () => Promise.reject(new SyntaxError('Unexpected token <')),
    });
}

describe('member-search.js', () => {
    beforeEach(() => {
        vi.resetModules();
        document.head.innerHTML = '<meta name="csrf-token" content="tok-123">';
        document.body.innerHTML = PAGE;
        global.fetch = vi.fn(() => jsonResponse({ success: true }));
        window.ScoutMagicToast = { show: vi.fn() };
        window.ScoutMagicConfirm = { ask: vi.fn(() => Promise.resolve(true)) };
    });

    async function boot() {
        // The real fetch toolbox — member-search.js posts through
        // window.ScoutMagicApi (base.html.twig guarantees this load order
        // in production).
        await import('../../public/assets/js/api.js');
        await import('../../public/assets/js/member-search.js');
    }

    function lastRequest() {
        const [url, opts] = fetch.mock.calls[fetch.mock.calls.length - 1];
        return { url, opts, body: JSON.parse(opts.body) };
    }

    const checkboxes = () => Array.from(document.querySelectorAll('.member-export-checkbox'));
    const el = (id) => document.getElementById(id);

    describe('entry guard', () => {
        it('does nothing at all on a page carrying none of its anchors', async () => {
            document.body.innerHTML = '<p>Une autre page</p>';
            await expect(boot()).resolves.not.toThrow();
            expect(fetch).not.toHaveBeenCalled();
        });

        it('wires the export list on a search with results but no selected member', async () => {
            document.body.innerHTML = EXPORT_FORM;
            await boot();
            expect(/** @type {HTMLButtonElement} */ (el('member-export-selection-btn')).disabled).toBe(true);
        });

        it("wires the member's own page, which carries no export form at all", async () => {
            document.body.innerHTML = MEMBER_PAGE;
            await boot();
            document.querySelector('.offset-btn').dispatchEvent(new Event('click'));
            await vi.waitFor(() => expect(fetch).toHaveBeenCalled());
            expect(lastRequest().url).toBe('/members/101/scout-year-offset');
        });

        it('wires the search list, which carries no offset or departure card at all', async () => {
            document.body.innerHTML = EXPORT_FORM;
            await expect(boot()).resolves.not.toThrow();
            expect(el('scout-year-offset-card')).toBeNull();
            expect(el('departure-card')).toBeNull();
        });

        it('points each result at the member\'s own page rather than back at the search', async () => {
            document.body.innerHTML = EXPORT_FORM;
            await boot();
            const links = Array.from(document.querySelectorAll('a')).map((a) => a.getAttribute('href'));
            expect(links).toContain('/admin/members/101');
            // The old shape dragged the query along, so a shared link
            // replayed somebody else's search.
            links.forEach((href) => expect(href).not.toContain('?q='));
        });
    });

    describe('export selection', () => {
        it('starts with the submit button disabled and no count', async () => {
            await boot();
            expect(/** @type {HTMLButtonElement} */ (el('member-export-selection-btn')).disabled).toBe(true);
            expect(el('member-export-selection-count').textContent).toBe('');
        });

        it('enables the button and shows the live count when a member is ticked', async () => {
            await boot();
            const cb = checkboxes()[0];
            cb.checked = true;
            cb.dispatchEvent(new Event('change'));

            expect(/** @type {HTMLButtonElement} */ (el('member-export-selection-btn')).disabled).toBe(false);
            expect(el('member-export-selection-count').textContent).toBe(' (1)');
            expect(/** @type {HTMLInputElement} */ (el('member-export-select-all')).indeterminate).toBe(true);
        });

        it('ticks every row from the master checkbox and reports them all', async () => {
            await boot();
            const all = /** @type {HTMLInputElement} */ (el('member-export-select-all'));
            all.checked = true;
            all.dispatchEvent(new Event('change'));

            expect(checkboxes().every(cb => cb.checked)).toBe(true);
            expect(el('member-export-selection-count').textContent).toBe(' (2)');
            expect(all.indeterminate).toBe(false);
        });

        it('unticks every row again, disabling the button', async () => {
            await boot();
            const all = /** @type {HTMLInputElement} */ (el('member-export-select-all'));
            all.checked = true;
            all.dispatchEvent(new Event('change'));
            all.checked = false;
            all.dispatchEvent(new Event('change'));

            expect(checkboxes().some(cb => cb.checked)).toBe(false);
            expect(/** @type {HTMLButtonElement} */ (el('member-export-selection-btn')).disabled).toBe(true);
        });

        it('asks for all the results when every row is ticked, never for every id', async () => {
            await boot();
            const followed = vi.fn((event) => event.preventDefault());
            el('member-export-all-link').addEventListener('click', followed);
            const all = /** @type {HTMLInputElement} */ (el('member-export-select-all'));
            all.checked = true;
            all.dispatchEvent(new Event('change'));

            const submit = new Event('submit', { cancelable: true });
            el('member-export-form').dispatchEvent(submit);

            expect(submit.defaultPrevented).toBe(true);
            expect(followed).toHaveBeenCalledOnce();
        });

        it('submits a partial selection as it was ticked', async () => {
            await boot();
            const followed = vi.fn();
            el('member-export-all-link').addEventListener('click', followed);
            const first = checkboxes()[0];
            first.checked = true;
            first.dispatchEvent(new Event('change'));

            const submit = new Event('submit', { cancelable: true });
            el('member-export-form').dispatchEvent(submit);

            expect(submit.defaultPrevented).toBe(false);
            expect(followed).not.toHaveBeenCalled();
        });

        it('never sends anything by itself — the export form is a plain GET submit', async () => {
            await boot();
            const all = /** @type {HTMLInputElement} */ (el('member-export-select-all'));
            all.checked = true;
            all.dispatchEvent(new Event('change'));
            expect(fetch).not.toHaveBeenCalled();
        });

        it('cannot be broken out of by a member name carrying a quote or a <script>', async () => {
            // A real family name is not an attack, but a member value must
            // never be able to become markup. The script reads these rows,
            // it never rebuilds them: ticking them all must add no element
            // to the page and must still count correctly.
            const PAYLOAD = '"><script>window.pwned=1</script>';
            document.body.innerHTML = EXPORT_FORM + resultRow(103, 'Nom', 'Prénom');
            // Set programmatically, the way Twig's autoescaping delivers it:
            // the raw payload really is in the attribute and in the text,
            // inert, rather than having broken the fixture's own markup.
            const injected = checkboxes()[2];
            injected.setAttribute('aria-label', 'Sélectionner ' + PAYLOAD + ' pour l\'export');
            injected.closest('.d-flex').querySelector('a div').textContent = PAYLOAD;
            await boot();
            const all = /** @type {HTMLInputElement} */ (el('member-export-select-all'));
            all.checked = true;
            all.dispatchEvent(new Event('change'));

            expect(el('member-export-selection-count').textContent).toBe(' (3)');
            expect(window.pwned).toBeUndefined();
            expect(document.querySelector('#member-export-form script')).toBeNull();
            // The payload is still the row's own text, inert, where the
            // server put it.
            expect(checkboxes()[2].getAttribute('aria-label')).toBe('Sélectionner ' + PAYLOAD + ' pour l\'export');
            const nameCell = checkboxes()[2].closest('.d-flex').querySelector('a div');
            expect(nameCell.textContent).toBe(PAYLOAD);
            expect(nameCell.children.length).toBe(0);
        });
    });

    describe('scout-year offset', () => {
        function clickOffset(value) {
            document.querySelector(`.offset-btn[data-offset="${value}"]`).dispatchEvent(new Event('click'));
        }

        it('POSTs the offset with the CSRF token in the body AND the header', async () => {
            await boot();
            clickOffset(-1);

            await vi.waitFor(() => expect(fetch).toHaveBeenCalled());
            const { url, opts, body } = lastRequest();
            expect(url).toBe('/members/101/scout-year-offset');
            expect(opts.method).toBe('POST');
            expect(body).toEqual({ offset: -1, _csrf_token: 'tok-123' });
            expect(opts.headers['X-CSRF-Token']).toBe('tok-123');
        });

        it('moves the active state and adopts the label and colour the server answers with', async () => {
            global.fetch = vi.fn(() => jsonResponse({
                success: true,
                branch_year_label: 'Baladins 3',
                branch_color: '#aa2211',
            }));
            await boot();
            clickOffset(1);

            await vi.waitFor(() => expect(el('scout-year-offset-label').textContent).toBe('Baladins 3'));
            expect(document.querySelector('.offset-btn[data-offset="1"]').classList.contains('active')).toBe(true);
            expect(document.querySelector('.offset-btn[data-offset="0"]').classList.contains('active')).toBe(false);
            expect(el('scout-year-offset-dot').style.backgroundColor).toBe('rgb(170, 34, 17)');
        });

        it('disables every button for the round trip and re-enables them afterwards', async () => {
            await boot();
            clickOffset(-1);
            expect(Array.from(document.querySelectorAll('.offset-btn')).every(b => b.disabled)).toBe(true);
            await vi.waitFor(() => expect(
                Array.from(document.querySelectorAll('.offset-btn')).some(b => b.disabled)
            ).toBe(false));
        });

        it('surfaces a business failure as an error toast and moves nothing', async () => {
            global.fetch = vi.fn(() => jsonResponse({ success: false, error: 'Décalage invalide.' }));
            await boot();
            clickOffset(1);

            await vi.waitFor(() => expect(window.ScoutMagicToast.show)
                .toHaveBeenCalledWith('Décalage invalide.', { variant: 'error' }));
            expect(document.querySelector('.offset-btn[data-offset="0"]').classList.contains('active')).toBe(true);
            expect(el('scout-year-offset-label').textContent).toBe('Louveteaux 2');
            expect(Array.from(document.querySelectorAll('.offset-btn')).some(b => b.disabled)).toBe(false);
        });

        it('reads an HTTP 500 error page as a failure, never as a save (ok is not success)', async () => {
            global.fetch = vi.fn(() => htmlErrorResponse());
            await boot();
            clickOffset(1);

            await vi.waitFor(() => expect(window.ScoutMagicToast.show)
                .toHaveBeenCalledWith('Erreur.', { variant: 'error' }));
            expect(document.querySelector('.offset-btn[data-offset="0"]').classList.contains('active')).toBe(true);
            expect(el('scout-year-offset-label').textContent).toBe('Louveteaux 2');
        });

        it('toasts a network failure instead of failing silently', async () => {
            global.fetch = vi.fn(() => Promise.reject(new TypeError('Failed to fetch')));
            await boot();
            clickOffset(1);

            await vi.waitFor(() => expect(window.ScoutMagicToast.show)
                .toHaveBeenCalledWith('Erreur.', { variant: 'error' }));
        });

        it('writes the server label as text, so a <script> in it stays a <script> nobody runs', async () => {
            global.fetch = vi.fn(() => jsonResponse({
                success: true,
                branch_year_label: '<img src=x onerror=alert(1)>',
            }));
            await boot();
            clickOffset(1);

            await vi.waitFor(() => expect(el('scout-year-offset-label').textContent)
                .toBe('<img src=x onerror=alert(1)>'));
            expect(el('scout-year-offset-label').querySelector('img')).toBeNull();
        });

        it('sends nothing when the card carries no usable member id', async () => {
            // No member value ever builds a URL here: an id that is not a
            // positive integer is not an id, and the request is not made.
            document.getElementById('scout-year-offset-card').dataset.memberYearId = 'undefined';
            await boot();
            clickOffset(1);

            await Promise.resolve();
            expect(fetch).not.toHaveBeenCalled();
        });
    });

    describe('departure', () => {
        it('POSTs the leaving flag and reveals the comment row', async () => {
            await boot();
            const checkbox = /** @type {HTMLInputElement} */ (el('departure-checkbox'));
            checkbox.checked = true;
            checkbox.dispatchEvent(new Event('change'));

            expect(el('departure-comment-row').style.display).toBe('');
            await vi.waitFor(() => expect(fetch).toHaveBeenCalled());
            const { url, body, opts } = lastRequest();
            expect(url).toBe('/members/101/departure');
            expect(body).toEqual({ leaving: true, _csrf_token: 'tok-123' });
            expect(opts.headers['X-CSRF-Token']).toBe('tok-123');
        });

        it('hides the comment row again when the member is no longer leaving', async () => {
            await boot();
            const checkbox = /** @type {HTMLInputElement} */ (el('departure-checkbox'));
            checkbox.checked = false;
            checkbox.dispatchEvent(new Event('change'));

            expect(el('departure-comment-row').style.display).toBe('none');
            await vi.waitFor(() => expect(lastRequest().body)
                .toEqual({ leaving: false, _csrf_token: 'tok-123' }));
        });

        it('saves the comment on blur, one field at a time', async () => {
            await boot();
            const comment = /** @type {HTMLTextAreaElement} */ (el('departure-comment'));
            comment.value = 'Déménagement';
            comment.dispatchEvent(new Event('blur'));

            await vi.waitFor(() => expect(fetch).toHaveBeenCalled());
            expect(lastRequest().body).toEqual({ comment: 'Déménagement', _csrf_token: 'tok-123' });
        });

        it('surfaces a business failure as an error toast', async () => {
            global.fetch = vi.fn(() => jsonResponse({ success: false, error: 'Membre introuvable.' }));
            await boot();
            el('departure-checkbox').dispatchEvent(new Event('change'));

            await vi.waitFor(() => expect(window.ScoutMagicToast.show)
                .toHaveBeenCalledWith('Membre introuvable.', { variant: 'error' }));
        });

        it('falls back to the page\'s own wording when the failure carries no message', async () => {
            global.fetch = vi.fn(() => jsonResponse({ success: false }));
            await boot();
            el('departure-checkbox').dispatchEvent(new Event('change'));

            await vi.waitFor(() => expect(window.ScoutMagicToast.show)
                .toHaveBeenCalledWith('Erreur lors de l\'enregistrement.', { variant: 'error' }));
        });

        it('reads an HTTP 500 error page as a failure, never as a save (ok is not success)', async () => {
            global.fetch = vi.fn(() => htmlErrorResponse());
            await boot();
            el('departure-checkbox').dispatchEvent(new Event('change'));

            await vi.waitFor(() => expect(window.ScoutMagicToast.show)
                .toHaveBeenCalledWith('Erreur lors de l\'enregistrement.', { variant: 'error' }));
        });

        it('keeps « Erreur réseau. » for the request that never reached a server', async () => {
            global.fetch = vi.fn(() => Promise.reject(new TypeError('Failed to fetch')));
            await boot();
            el('departure-checkbox').dispatchEvent(new Event('change'));

            await vi.waitFor(() => expect(window.ScoutMagicToast.show)
                .toHaveBeenCalledWith('Erreur réseau.', { variant: 'error' }));
        });
    });

    describe('contact card QR code', () => {
        /**
         * The <img> ships with no src precisely so the server never
         * renders — and never journals — a contact card for a member page
         * somebody merely looked at.
         */
        it('leaves the image blank until the dialog is opened', async () => {
            await boot();

            expect(el('contact-card-qr').getAttribute('src')).toBeNull();
        });

        it('points the image at the member\'s QR route when the dialog opens', async () => {
            await boot();
            el('contact-card-modal').dispatchEvent(new Event('show.bs.modal'));

            expect(el('contact-card-qr').getAttribute('src')).toBe('/admin/members/101/contact-qr');
        });

        /** Reopening the dialog must not re-fetch a card already shown. */
        it('sets the source once and never again', async () => {
            await boot();
            const dialog = el('contact-card-modal');
            dialog.dispatchEvent(new Event('show.bs.modal'));
            el('contact-card-qr').dataset.memberYearId = '999';
            dialog.dispatchEvent(new Event('show.bs.modal'));

            expect(el('contact-card-qr').getAttribute('src')).toBe('/admin/members/101/contact-qr');
        });

        /**
         * A card too long for a symbol comes back as a 422 whose body is
         * a French sentence — which a browser asked for an image never
         * shows anybody: it draws a broken icon and says nothing. The
         * sentence on screen is what the reader actually gets, and it is
         * true for a failed request too.
         */
        it('replaces a code that cannot be drawn with a sentence and a way out', async () => {
            await boot();
            el('contact-card-modal').dispatchEvent(new Event('show.bs.modal'));
            el('contact-card-qr').dispatchEvent(new Event('error'));

            expect(el('contact-card-qr').classList.contains('d-none')).toBe(true);
            expect(el('contact-card-qr-error').classList.contains('d-none')).toBe(false);
            expect(el('contact-card-qr-hint').classList.contains('d-none')).toBe(true);
        });

        it('shows nothing of the failure while the code loads normally', async () => {
            await boot();
            el('contact-card-modal').dispatchEvent(new Event('show.bs.modal'));

            expect(el('contact-card-qr-error').classList.contains('d-none')).toBe(true);
            expect(el('contact-card-qr').classList.contains('d-none')).toBe(false);
        });

        /**
         * The identifier is a row id parsed as a positive integer, never a
         * member value — a template that rendered something else builds no
         * URL at all rather than a wrong one.
         */
        it('builds no source at all from an identifier that is not a positive integer', async () => {
            document.body.innerHTML = PAGE;
            el('contact-card-qr').dataset.memberYearId = '../../etc/passwd';
            await boot();
            el('contact-card-modal').dispatchEvent(new Event('show.bs.modal'));

            expect(el('contact-card-qr').getAttribute('src')).toBeNull();
        });
    });

    describe('server text never becomes markup', () => {
        it('renders a script-carrying error message as text in the real toast', async () => {
            delete window.ScoutMagicToast;
            await import('../../public/assets/js/toast.js');
            global.fetch = vi.fn(() => jsonResponse({ success: false, error: '<img src=x onerror=alert(1)>' }));
            await boot();
            el('departure-checkbox').dispatchEvent(new Event('change'));

            await vi.waitFor(() => expect(document.querySelector('.toast-body')).not.toBeNull());
            expect(document.querySelector('.toast-body img')).toBeNull();
            expect(document.querySelector('.toast-body').textContent).toBe('<img src=x onerror=alert(1)>');
        });
    });
});
