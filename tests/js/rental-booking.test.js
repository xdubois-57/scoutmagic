// Isolated JavaScript unit test — jsdom only, fetch mocked throughout.
// Exercises the REAL public/assets/js/rental-booking.js (imported below,
// never reimplemented here).
//
// What is under test is the exchange the booking page relies on: a form is
// posted with fetch instead of navigating, the flash comes back as JSON and
// becomes a toast, and the page's `[data-booking-panel]` wrappers are then
// re-filled from a fresh render of the same page. The confirmation dialog's
// own behaviour is tests/js/confirm.test.js's; what matters here is that
// this file stands aside until confirm.js has replayed the form, since both
// listen for the same submit.
import { beforeEach, describe, expect, it, vi } from 'vitest';

async function boot() {
    vi.resetModules();
    // The real toolboxes and the real confirmation, in base.html.twig's own
    // load order: this file leans on all three at event time.
    await import('../../public/assets/js/api.js');
    await import('../../public/assets/js/toast.js');
    await import('../../public/assets/js/confirm.js');
    await import('../../public/assets/js/rental-booking.js');
}

/** The booking page, reduced to what this file touches. */
function pageHtml(milestone = 'À faire') {
    return `
        <div class="page-medium" data-rental-booking>
            <div data-booking-panel="milestones"><span id="milestone">${milestone}</span></div>
            <div data-booking-panel="documents">
                <form method="post" action="/mes-locations/document-envoyer" id="send-form">
                    <input type="hidden" name="document_id" value="4">
                    <button type="submit">Envoyer</button>
                </form>
                <form method="post" action="/mes-locations/document-supprimer" id="delete-form"
                      data-confirm="Supprimer ce document ?">
                    <input type="hidden" name="document_id" value="4">
                    <button type="submit">Supprimer</button>
                </form>
            </div>
        </div>`;
}

function jsonResponse(data, status = 200) {
    return Promise.resolve({ ok: status < 400, status, json: () => Promise.resolve(data) });
}

function htmlResponse(html) {
    return Promise.resolve({ ok: true, status: 200, text: () => Promise.resolve(html) });
}

/**
 * The two calls the page makes for one action, in order: the POST, then the
 * page re-read that feeds the panels.
 */
function actionThenRefresh(json, refreshedHtml) {
    let call = 0;
    return vi.fn(() => {
        call += 1;
        return call === 1 ? jsonResponse(json) : htmlResponse(refreshedHtml);
    });
}

function submit(id) {
    document.getElementById(id).dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
}

/**
 * What a browser does when confirm.js replays a form: dispatch the submit
 * event again. jsdom's own requestSubmit() refuses the null submitter a
 * synthetic event carries (a real browser accepts it) and would never fire
 * the event anyway, so the replay is modelled here rather than mocked away
 * — the point of these two cases is that the replayed submit is the one
 * this file acts on.
 *
 * @param {string} id
 */
function allowReplay(id) {
    const form = document.getElementById(id);
    form.requestSubmit = () => form.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
}

beforeEach(() => {
    vi.restoreAllMocks();
    document.body.innerHTML = '';
    document.head.innerHTML = '<meta name="csrf-token" content="tok">';
});

describe('rental-booking.js: posting a form without leaving the page', () => {
    it('does nothing at all on a page that is not a booking file', async () => {
        document.body.innerHTML = '<form id="other" action="/x"><button type="submit">Go</button></form>';
        global.fetch = vi.fn();
        await boot();
        submit('other');
        expect(fetch).not.toHaveBeenCalled();
    });

    it('posts the form with fetch and the X-Requested-With header instead of navigating', async () => {
        document.body.innerHTML = pageHtml();
        global.fetch = actionThenRefresh({ success: true, type: 'success', message: 'Contrat envoyé.' }, pageHtml('Fait'));
        await boot();

        submit('send-form');

        // withDisabled() starts the request on a microtask, so the call is
        // never in flight in the same tick as the submit.
        await vi.waitFor(() => expect(fetch).toHaveBeenCalled());
        // `form.action` resolves to an absolute URL, exactly as a browser
        // would post it.
        expect(fetch).toHaveBeenCalledWith(
            expect.stringContaining('/mes-locations/document-envoyer'),
            expect.objectContaining({
                method: 'POST',
                headers: { 'X-Requested-With': 'XMLHttpRequest' },
            }),
        );
        expect(fetch.mock.calls[0][1].body).toBeInstanceOf(FormData);
        expect(fetch.mock.calls[0][1].body.get('document_id')).toBe('4');
    });

    it('shows the server flash as a toast', async () => {
        document.body.innerHTML = pageHtml();
        global.fetch = actionThenRefresh({ success: true, type: 'success', message: 'Contrat envoyé.' }, pageHtml('Fait'));
        await boot();

        submit('send-form');

        await vi.waitFor(() => expect(document.querySelector('.toast-body')).not.toBeNull());
        expect(document.querySelector('.toast-body').textContent).toBe('Contrat envoyé.');
    });

    /**
     * The whole point of the refresh: the checklist is rendered server-side
     * from the booking's records, so the panel that carries it has to come
     * back from the server rather than be patched here.
     */
    it('re-fills every panel from a fresh render of the same page', async () => {
        document.body.innerHTML = pageHtml('À faire');
        global.fetch = actionThenRefresh({ success: true, message: 'Contrat envoyé.' }, pageHtml('Fait'));
        await boot();

        submit('send-form');

        await vi.waitFor(() => expect(document.getElementById('milestone').textContent).toBe('Fait'));
        expect(fetch).toHaveBeenCalledTimes(2);
    });

    /**
     * Busy until the panels are swapped, not until the answer arrives: the
     * end-to-end run types the next inventory line on that signal, and a
     * line typed before the swap is replaced by its older render (#809).
     */
    it('says the page is busy until the panels are swapped, and only until then', async () => {
        document.body.innerHTML = pageHtml('À faire');
        let release;
        let call = 0;
        global.fetch = vi.fn(() => {
            call += 1;
            if (call === 1) {
                return jsonResponse({ success: true, message: 'Contrat envoyé.' });
            }
            return Promise.resolve({
                ok: true,
                status: 200,
                text: () => new Promise((resolve) => { release = () => resolve(pageHtml('Fait')); }),
            });
        });
        await boot();
        const page = document.querySelector('[data-rental-booking]');

        submit('send-form');

        await vi.waitFor(() => expect(release).toBeTypeOf('function'));
        expect(page.getAttribute('aria-busy')).toBe('true');
        expect(document.getElementById('milestone').textContent).toBe('À faire');

        release();

        await vi.waitFor(() => expect(page.hasAttribute('aria-busy')).toBe(false));
        expect(document.getElementById('milestone').textContent).toBe('Fait');
    });

    /**
     * The render fetched for the refresh may predate a save still in
     * flight on one line (rental-inventory.js): that line is kept as it
     * is, its value and status with it; the rest of the panel moves on.
     */
    it('keeps an element still saving on its own, and re-renders everything around it', async () => {
        const panel = (value, milestone) => `
            <div class="page-medium" data-rental-booking>
                <div data-booking-panel="milestones"><span id="milestone">${milestone}</span></div>
                <div data-booking-panel="documents">
                    <form method="post" action="/mes-locations/document-envoyer" id="send-form">
                        <button type="submit">Envoyer</button>
                    </form>
                    <form id="line-1" data-async="off"><input name="value" value="${value}"><output></output></form>
                    <form id="line-2" data-async="off"><input name="value" value="${value}"></form>
                </div>
            </div>`;
        document.body.innerHTML = panel('', 'À faire');
        global.fetch = actionThenRefresh({ success: true, message: 'Relevé enregistré.' }, panel('', 'Fait'));
        await boot();
        const saving = document.getElementById('line-1');
        saving.setAttribute('data-booking-keep', '');
        saving.querySelector('input').value = '1';
        saving.querySelector('output').textContent = 'Enregistrement…';
        const idle = document.getElementById('line-2');

        submit('send-form');

        await vi.waitFor(() => expect(document.getElementById('milestone').textContent).toBe('Fait'));
        expect(document.getElementById('line-1')).toBe(saving);
        expect(saving.querySelector('input').value).toBe('1');
        expect(saving.querySelector('output').textContent).toBe('Enregistrement…');
        expect(document.getElementById('line-2')).not.toBe(idle);
        expect(document.querySelectorAll('#line-1')).toHaveLength(1);
    });

    /**
     * rental-inventory.js holds on to a line whose save ended during the
     * refresh until it hears this — so it must come once the panels are
     * in and the page no longer says busy, never before.
     */
    it('says the panels are in once they are swapped and the page is no longer busy', async () => {
        document.body.innerHTML = pageHtml('À faire');
        global.fetch = actionThenRefresh({ success: true, message: 'Contrat envoyé.' }, pageHtml('Fait'));
        await boot();
        const heard = [];
        // Removed at the end: a listener left on `document` outlives this
        // test and would hear the next test's refresh, on a page it does
        // not know.
        const listen = () => {
            heard.push({
                milestone: document.getElementById('milestone')?.textContent,
                busy: document.querySelector('[data-rental-booking]')?.hasAttribute('aria-busy'),
            });
        };
        document.addEventListener('rental-booking:refreshed', listen);

        try {
            submit('send-form');

            await vi.waitFor(() => expect(heard).toHaveLength(1));
            expect(heard[0]).toEqual({ milestone: 'Fait', busy: false });
        } finally {
            document.removeEventListener('rental-booking:refreshed', listen);
        }
    });

    it('stops saying it is busy when the refresh itself fails', async () => {
        document.body.innerHTML = pageHtml('À faire');
        let call = 0;
        global.fetch = vi.fn(() => {
            call += 1;
            return call === 1
                ? jsonResponse({ success: true, message: 'Fait.' })
                : Promise.reject(new Error('offline'));
        });
        await boot();

        submit('send-form');

        await vi.waitFor(() => expect(fetch).toHaveBeenCalledTimes(2));
        await vi.waitFor(() => expect(document.querySelector('[data-rental-booking]').hasAttribute('aria-busy')).toBe(false));
    });

    it('reports a refused action as an error and still refreshes nothing away', async () => {
        document.body.innerHTML = pageHtml('À faire');
        global.fetch = actionThenRefresh(
            { success: false, type: 'error', message: 'Cette demande n\'existe pas.' },
            pageHtml('À faire'),
        );
        await boot();

        submit('send-form');

        await vi.waitFor(() => expect(document.querySelector('.toast-body')).not.toBeNull());
        expect(document.querySelector('.toast-body').textContent).toBe('Cette demande n\'existe pas.');
        expect(document.getElementById('milestone').textContent).toBe('À faire');
    });

    it('says so when the answer is not JSON at all, and leaves the panels alone', async () => {
        document.body.innerHTML = pageHtml('À faire');
        global.fetch = vi.fn(() => Promise.resolve({
            ok: false, status: 500, json: () => Promise.reject(new Error('not json')),
        }));
        await boot();

        submit('send-form');

        await vi.waitFor(() => expect(document.querySelector('.toast-body')).not.toBeNull());
        expect(document.querySelector('.toast-body').textContent).toContain('Rechargez la page');
        expect(document.getElementById('milestone').textContent).toBe('À faire');
    });

    it('keeps a panel as it was when the refresh itself fails', async () => {
        document.body.innerHTML = pageHtml('À faire');
        let call = 0;
        global.fetch = vi.fn(() => {
            call += 1;
            return call === 1
                ? jsonResponse({ success: true, message: 'Fait.' })
                : Promise.reject(new Error('offline'));
        });
        await boot();

        submit('send-form');

        await vi.waitFor(() => expect(fetch).toHaveBeenCalledTimes(2));
        expect(document.getElementById('milestone').textContent).toBe('À faire');
    });
});

describe('rental-booking.js: the confirmation still comes first', () => {
    it('does not post a form carrying an unanswered data-confirm', async () => {
        document.body.innerHTML = pageHtml();
        global.fetch = vi.fn();
        await boot();

        submit('delete-form');

        // confirm.js has opened its dialog; nothing has been sent.
        expect(fetch).not.toHaveBeenCalled();
        expect(document.querySelector('.modal')).not.toBeNull();
    });

    it('posts it — once — after the visitor agrees', async () => {
        document.body.innerHTML = pageHtml();
        global.fetch = actionThenRefresh({ success: true, message: 'Document supprimé.' }, pageHtml());
        await boot();
        allowReplay('delete-form');

        submit('delete-form');
        await vi.waitFor(() => expect(document.querySelector('.modal .btn-danger')).not.toBeNull());
        document.querySelector('.modal .btn-danger').dispatchEvent(new Event('click', { bubbles: true }));

        await vi.waitFor(() => expect(fetch).toHaveBeenCalled());
        expect(fetch.mock.calls[0][0]).toContain('/mes-locations/document-supprimer');
        expect(fetch.mock.calls[0][1].method).toBe('POST');
    });

    /**
     * The marker confirm.js sets to replay a form is cleared once the
     * request is over — the page does not reload any more, so a second
     * press of the same button has to ask the question again.
     */
    it('asks again the next time the same button is pressed', async () => {
        document.body.innerHTML = pageHtml();
        global.fetch = actionThenRefresh({ success: true, message: 'Document supprimé.' }, pageHtml());
        await boot();
        allowReplay('delete-form');

        submit('delete-form');
        await vi.waitFor(() => expect(document.querySelector('.modal .btn-danger')).not.toBeNull());
        document.querySelector('.modal .btn-danger').dispatchEvent(new Event('click', { bubbles: true }));
        await vi.waitFor(() => expect(fetch).toHaveBeenCalled());

        // The panel was re-rendered from HTML that has the form again.
        await vi.waitFor(() => expect(document.getElementById('delete-form').dataset.confirmed).toBeUndefined());
    });
});

describe('rental-booking.js: a step ticked by hand from its disc (#708, IT-14)', () => {
    const stepHtml = `
        <div class="page-medium" data-rental-booking>
            <div data-booking-panel="milestones">
                <form method="post" action="/mes-locations/etape" id="step-form" data-step-disc>
                    <input type="hidden" name="milestone_key" value="arrival_inventory">
                    <input type="hidden" name="done" value="1">
                    <button type="submit" class="step-disc-button"><span class="visually-hidden">Marquer « État des lieux d'entrée » comme fait</span></button>
                </form>
            </div>
        </div>`;

    beforeEach(() => {
        document.body.innerHTML = stepHtml;
    });

    it('posts the step the ordinary asynchronous way once confirmed', async () => {
        global.fetch = actionThenRefresh({ success: true, type: 'success', message: 'Marqué.' }, stepHtml);
        await boot();
        allowReplay('step-form');

        document.getElementById('step-form').requestSubmit();
        await vi.waitFor(() => expect(global.fetch).toHaveBeenCalledTimes(2));

        const [url, init] = global.fetch.mock.calls[0];
        expect(url).toContain('/mes-locations/etape');
        expect(init.headers['X-Requested-With']).toBe('XMLHttpRequest');
        expect(init.body.get('done')).toBe('1');
    });
});

describe('rental-booking.js: a form that keeps its words (#2003)', () => {
    const messageHtml = (thread = '') => `
        <div data-rental-booking>
            <div data-booking-panel="renter-thread">${thread}</div>
            <form method="post" action="/locations/suivi/1/t/message" id="message-form"
                  data-retry-message="Votre texte est toujours là.">
                <textarea name="body">Bonjour</textarea>
                <button type="submit" data-busy-label="Envoi…">Envoyer</button>
            </form>
        </div>`;
    const heard = () => {
        const events = [];
        ['sending', 'answered', 'shown'].forEach((name) => {
            document.addEventListener('rental-booking:' + name, (e) => events.push([name, e.detail]), { once: true });
        });

        return events;
    };
    const button = () => document.querySelector('#message-form button');

    it('says it is sending, posts once, then tells how it went', async () => {
        document.body.innerHTML = messageHtml();
        const answer = { success: true, type: 'success', message: 'Envoyé.', message_kept: true };
        global.fetch = actionThenRefresh(answer, messageHtml('<p>Bonjour</p>'));
        await boot();
        const events = heard();

        submit('message-form');
        expect(button().textContent).toBe('Envoi…');
        expect(button().disabled).toBe(true);
        submit('message-form');

        await vi.waitFor(() => expect(events).toHaveLength(3));
        expect(fetch).toHaveBeenCalledTimes(2);
        expect(events.map(([name]) => name)).toEqual(['sending', 'answered', 'shown']);
        expect(events[1][1]).toEqual(answer);
        expect(events[2][1]).toEqual({ data: answer, refreshed: true });
        expect(document.querySelector('[data-booking-panel]').textContent).toBe('Bonjour');
        await vi.waitFor(() => expect(button().textContent).toBe('Envoyer'));
        expect(button().disabled).toBe(false);
    });

    it('never claims nothing was saved when the answer is lost, and can be sent again', async () => {
        document.body.innerHTML = messageHtml();
        global.fetch = vi.fn(() => Promise.reject(new Error('offline')));
        await boot();

        submit('message-form');
        await vi.waitFor(() => expect(document.querySelector('.toast-body')).not.toBeNull());
        expect(document.querySelector('.toast-body').textContent).toContain('Votre texte est toujours là.');
        expect(document.querySelector('.toast-body').textContent).not.toContain('Rien n');
        expect(document.querySelector('textarea').value).toBe('Bonjour');

        await vi.waitFor(() => expect(button().disabled).toBe(false));
        submit('message-form');
        await vi.waitFor(() => expect(fetch).toHaveBeenCalledTimes(2));
    });

    it('tells when the page could not be re-read', async () => {
        document.body.innerHTML = messageHtml();
        global.fetch = actionThenRefresh({ success: true, message: 'Envoyé.' }, '<p>Connexion</p>');
        await boot();
        const events = heard();

        submit('message-form');
        await vi.waitFor(() => expect(events).toHaveLength(3));
        expect(events[2][1].refreshed).toBe(false);
    });
});
