// Isolated JavaScript unit test — jsdom-simulated DOM only. Exercises the
// REAL public/assets/js/rental-review-copy.js (#1947), imported below and
// never reimplemented here. fetch, the Web Worker and window.open are the
// browser's, so they are stand-ins: the worker's own work is
// tests/js/pdf-flatten-worker.test.js, against the real MuPDF.js.
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

// The markup _review_copy.html.twig and _countersign_step.html.twig render
// for a PDF copy not prepared yet, with the dialog's form beside it.
const MARKUP = `
    <a href="/mes-locations/local/reservations/9/copie-signee/41" target="_blank" rel="noopener"
       data-review-copy-open data-document-id="41">Ouvrir la copie reçue</a>
    <div data-review-copy data-document-id="41" data-asset-id="3" data-booking-id="9"
         data-dialog="countersign-41" data-prepare-url="/mes-locations/copie-preparer"
         data-flatten-url="/mes-locations/copie-aplatie" data-worker-url="/mes-locations/aplatissement-pdf.js?v=1"
         data-confirm-pages="Phrase des pages sans annotations." data-confirm-browser="Phrase du navigateur.">
        <input type="hidden" name="_csrf_token" value="jeton">
        <output data-review-copy-status hidden></output>
        <div data-review-copy-failed hidden>
            <p data-review-copy-error></p>
            <button type="button" data-review-copy-retry>Réessayer</button>
            <button type="button" data-review-copy-without>Contresigner sans les annotations</button>
        </div>
    </div>
    <div id="countersign-41">
        <form>
            <input type="hidden" name="review_file_id" value="">
            <div data-signature-confirmation hidden>
                <input type="checkbox" name="review_confirmed" value="1" required disabled>
                <label>Phrase des pages sans annotations.</label>
            </div>
        </form>
    </div>`;

const READY = {
    success: true, state: 'ready', review_file_id: 77, review_url: '/files/revue',
    flattened: true, original_file_id: 140, original_url: '/files/original',
};
/** The copy the browser drew, kept: confirmed before it is countersigned. */
const KEPT = {
    success: true, state: 'ready', review_file_id: 88, review_url: '/files/aplatie',
    flattened: true, confirmation: 'browser', original_file_id: 140, original_url: '/files/original',
};
const BROWSER = {
    success: true, state: 'browser', review_file_id: null, review_url: null,
    flattened: false, original_file_id: 140, original_url: '/files/original',
};

/** @type {{ url: string, body: any }[]} */
let posts;
/** @type {any[]} */
let answers;
/** @type {any} */
let tab;
/** @type {any[]} */
let workers;
/** @type {any} what the next worker answers */
let workerAnswer;

class FakeWorker {
    /** @param {string} url @param {any} options */
    constructor(url, options) {
        this.url = url;
        this.options = options;
        this.listeners = {};
        this.terminated = false;
        workers.push(this);
    }
    /** @param {string} type @param {Function} listener */
    addEventListener(type, listener) {
        this.listeners[type] = listener;
    }
    /** @param {any} message */
    postMessage(message) {
        this.received = message;
        queueMicrotask(() => {
            this.listeners.message({ data: { type: 'progress', stage: 'flattening' } });
            this.listeners.message({ data: workerAnswer });
        });
    }
    terminate() {
        this.terminated = true;
    }
}

function json(data, status = 200) {
    return Promise.resolve({ ok: status === 200, status, json: () => Promise.resolve(data) });
}

/** The document's click listener each import adds, removed after each test. */
let bound = [];

async function load(markup = MARKUP) {
    document.body.innerHTML = markup;
    vi.resetModules();
    const add = document.addEventListener.bind(document);
    const spy = vi.spyOn(document, 'addEventListener').mockImplementation((type, listener, options) => {
        bound.push([type, listener]);
        add(type, listener, options);
    });
    await import('../../public/assets/js/rental-review-copy.js');
    spy.mockRestore();
}

/** @param {string} selector */
function click(selector) {
    const el = /** @type {HTMLElement} */ (document.querySelector(selector));
    const event = new MouseEvent('click', { bubbles: true, cancelable: true });
    el.dispatchEvent(event);
    return event;
}

async function settle() {
    for (let i = 0; i < 20; i++) {
        await new Promise((resolve) => setTimeout(resolve, 0));
    }
}

/** @param {any} body @returns {Record<string, any>} */
function fields(body) {
    return Object.fromEntries(/** @type {FormData} */ (body).entries());
}

describe('rental-review-copy.js', () => {
    beforeEach(() => {
        posts = [];
        answers = [];
        workers = [];
        workerAnswer = { type: 'done', pdf: new ArrayBuffer(8), pages: 1 };
        tab = { opener: 'page', location: { href: '' }, close: vi.fn() };
        vi.stubGlobal('Worker', FakeWorker);
        vi.spyOn(window, 'open').mockImplementation(() => tab);
        vi.stubGlobal('fetch', vi.fn((url, options) => {
            if (options && options.method === 'POST') {
                posts.push({ url, body: options.body });
                return json(answers.shift());
            }
            return Promise.resolve({ ok: true, status: 200, arrayBuffer: () => Promise.resolve(new ArrayBuffer(4)) });
        }));
    });

    afterEach(() => {
        for (const [type, listener] of bound) {
            document.removeEventListener(type, listener);
        }
        bound = [];
        vi.unstubAllGlobals();
        vi.restoreAllMocks();
    });

    it('opens the copy Ghostscript prepared in the tab the click opened, and posts it to countersign', async () => {
        await load();
        answers.push(READY);

        const event = click('[data-review-copy-open]');
        await settle();

        expect(event.defaultPrevented).toBe(true);
        expect(posts).toHaveLength(1);
        expect(posts[0].url).toBe('/mes-locations/copie-preparer');
        expect(fields(posts[0].body)).toEqual({
            _csrf_token: 'jeton', asset_id: '3', booking_id: '9', document_id: '41',
        });
        expect(tab.opener).toBeNull();
        expect(tab.location.href).toContain('/files/revue');
        expect(/** @type {HTMLInputElement} */ (document.querySelector('[name="review_file_id"]')).value).toBe('77');
        expect(/** @type {HTMLAnchorElement} */ (document.querySelector('[data-review-copy-open]')).href)
            .toContain('/files/revue');
        expect(/** @type {HTMLElement} */ (document.querySelector('[data-signature-confirmation]')).hidden).toBe(true);
        expect(workers).toHaveLength(0);
    });

    it('lets the link through once the copy is ready', async () => {
        await load();
        answers.push(READY);
        click('[data-review-copy-open]');
        await settle();

        const again = click('[data-review-copy-open]');

        expect(again.defaultPrevented).toBe(false);
        expect(posts).toHaveLength(1);
    });

    it('flattens in the browser what the server cannot, sends it, and shows it beside the original', async () => {
        await load();
        answers.push(BROWSER, KEPT);

        click('[data-review-copy-open]');
        await settle();

        expect(tab.close).toHaveBeenCalled();
        expect(workers).toHaveLength(1);
        expect(workers[0].url).toBe('/mes-locations/aplatissement-pdf.js?v=1');
        expect(workers[0].options).toEqual({ type: 'module' });
        // No address of MuPDF.js travels in the message: the worker has its own (#1955).
        expect(Object.keys(workers[0].received)).toEqual(['bytes']);
        expect(workers[0].terminated).toBe(true);
        expect(posts[1].url).toBe('/mes-locations/copie-aplatie');
        const sent = fields(posts[1].body);
        expect(sent.original_file_id).toBe('140');
        expect(sent.document_id).toBe('41');
        expect(sent.flattened_copy).toBeInstanceOf(Blob);
        expect(sent.flattened_copy.type).toBe('application/pdf');

        const status = /** @type {HTMLElement} */ (document.querySelector('[data-review-copy-status]'));
        expect(status.hidden).toBe(false);
        expect(status.textContent).toContain('Votre navigateur a préparé la copie');
        const links = Array.from(status.querySelectorAll('a')).map((a) => [a.textContent, a.getAttribute('href')]);
        expect(links).toEqual([
            ['Ouvrir la copie à contresigner', '/files/aplatie'],
            ['Ouvrir la copie reçue telle quelle', '/files/original'],
        ]);
        expect(/** @type {HTMLInputElement} */ (document.querySelector('[name="review_file_id"]')).value).toBe('88');
        // Pages a browser drew are confirmed before they are countersigned, in their own words.
        const confirmation = /** @type {HTMLElement} */ (document.querySelector('[data-signature-confirmation]'));
        const box = /** @type {HTMLInputElement} */ (confirmation.querySelector('input'));
        expect(confirmation.hidden).toBe(false);
        expect(box.disabled).toBe(false);
        expect(box.checked).toBe(false);
        expect(confirmation.querySelector('label')?.textContent).toBe('Phrase du navigateur.');
        expect(status.textContent).toContain('confirmez-le dans la fenêtre de contresignature');
    });

    it('keeps the confirmation hidden when the server drew the copy the browser sent it', async () => {
        await load();
        answers.push(BROWSER, { ...READY, review_file_id: 66, review_url: '/files/ghostscript', confirmation: null });

        click('[data-review-copy-open]');
        await settle();

        const confirmation = /** @type {HTMLElement} */ (document.querySelector('[data-signature-confirmation]'));
        expect(confirmation.hidden).toBe(true);
        expect(/** @type {HTMLInputElement} */ (confirmation.querySelector('input')).disabled).toBe(true);
        expect(/** @type {HTMLElement} */ (document.querySelector('[data-review-copy-status]')).textContent)
            .toContain('La copie à contresigner est prête.');
    });

    it('starts one preparation however often the link is clicked while it runs', async () => {
        await load();
        answers.push(BROWSER, KEPT);

        click('[data-review-copy-open]');
        const area = /** @type {HTMLElement} */ (document.querySelector('[data-review-copy]'));
        expect(area.hasAttribute('data-review-copy-busy')).toBe(true);
        click('[data-review-copy-open]');
        await settle();

        expect(window.open).toHaveBeenCalledTimes(1);
        expect(posts.map((p) => p.url)).toEqual(['/mes-locations/copie-preparer', '/mes-locations/copie-aplatie']);
        expect(area.hasAttribute('data-review-copy-busy')).toBe(false);
    });

    it('finishes in the panel the page re-rendered while the copy was being prepared', async () => {
        await load();
        answers.push(BROWSER, KEPT);

        click('[data-review-copy-open]');
        // rental-booking.js replaces the panel meanwhile.
        document.body.innerHTML = MARKUP;
        const area = /** @type {HTMLElement} */ (document.querySelector('[data-review-copy]'));
        await settle();

        expect(area.hasAttribute('data-review-copy-ready')).toBe(true);
        expect(area.hasAttribute('data-review-copy-busy')).toBe(false);
        expect(/** @type {HTMLElement} */ (area.querySelector('[data-review-copy-status]')).textContent)
            .toContain('Votre navigateur a préparé la copie');
        expect(/** @type {HTMLInputElement} */ (document.querySelector('[name="review_file_id"]')).value).toBe('88');
        expect(document.querySelector('[data-review-copy-open]')?.getAttribute('href')).toBe('/files/aplatie');
    });

    it('starts nothing twice from a panel re-rendered while the browser prepares the copy', async () => {
        await load();
        answers.push(BROWSER, KEPT);
        // The worker keeps working until it is told to answer below.
        workerAnswer = { type: 'progress', stage: 'flattening' };

        click('[data-review-copy-open]');
        await settle();
        expect(workers).toHaveLength(1);
        document.body.innerHTML = MARKUP;
        const event = click('[data-review-copy-open]');
        await settle();

        expect(event.defaultPrevented).toBe(true);
        expect(window.open).toHaveBeenCalledTimes(1);
        expect(workers).toHaveLength(1);
        expect(posts).toHaveLength(1);

        workers[0].listeners.message({ data: { type: 'done', pdf: new ArrayBuffer(8), pages: 1 } });
        await settle();
        const area = /** @type {HTMLElement} */ (document.querySelector('[data-review-copy]'));
        expect(area.hasAttribute('data-review-copy-ready')).toBe(true);
        expect(area.hasAttribute('data-review-copy-busy')).toBe(false);
        expect(posts.map((p) => p.url)).toEqual(['/mes-locations/copie-preparer', '/mes-locations/copie-aplatie']);
    });

    it('says the browser failed, and retries on « Réessayer »', async () => {
        await load();
        answers.push(BROWSER);
        workerAnswer = { type: 'error', message: 'Ce PDF est protégé par un mot de passe.' };

        click('[data-review-copy-open]');
        await settle();

        const failed = /** @type {HTMLElement} */ (document.querySelector('[data-review-copy-failed]'));
        expect(failed.hidden).toBe(false);
        expect(failed.textContent).toContain('n\'a pas pu dessiner les annotations');
        expect(failed.textContent).toContain('Ce PDF est protégé par un mot de passe.');
        expect(posts).toHaveLength(1);

        answers.push(BROWSER, READY);
        workerAnswer = { type: 'done', pdf: new ArrayBuffer(8), pages: 1 };
        click('[data-review-copy-retry]');
        await settle();

        expect(failed.hidden).toBe(true);
        expect(posts.map((p) => p.url)).toEqual([
            '/mes-locations/copie-preparer', '/mes-locations/copie-preparer', '/mes-locations/copie-aplatie',
        ]);
    });

    it('shows the server\'s refusal of the browser\'s copy', async () => {
        await load();
        answers.push(BROWSER, { success: false, type: 'error', message: 'Cette copie a changé.' });

        click('[data-review-copy-open]');
        await settle();

        expect(/** @type {HTMLElement} */ (document.querySelector('[data-review-copy-error]')).textContent)
            .toBe('Cette copie a changé.');
    });

    it('countersigns the pages without their annotations only once the dialog\'s confirmation is given', async () => {
        await load();
        answers.push({
            ...READY, review_file_id: 99, review_url: '/files/pages', flattened: false, confirmation: 'pages',
        });

        click('[data-review-copy-without]');
        await settle();

        expect(fields(posts[0].body).without_annotations).toBe('1');
        const confirmation = /** @type {HTMLElement} */ (document.querySelector('[data-signature-confirmation]'));
        const box = /** @type {HTMLInputElement} */ (confirmation.querySelector('input'));
        expect(confirmation.hidden).toBe(false);
        expect(box.disabled).toBe(false);
        expect(box.required).toBe(true);
        expect(/** @type {HTMLInputElement} */ (document.querySelector('[name="review_file_id"]')).value).toBe('99');
        expect(/** @type {HTMLElement} */ (document.querySelector('[data-review-copy-status]')).textContent)
            .toContain('sans ses annotations ni ses champs remplis');
        expect(confirmation.querySelector('label')?.textContent).toBe('Phrase des pages sans annotations.');
    });

    it('says the server is unreachable rather than failing silently', async () => {
        await load();
        vi.stubGlobal('fetch', vi.fn(() => Promise.reject(new TypeError('Failed to fetch'))));

        click('[data-review-copy-open]');
        await settle();

        expect(tab.close).toHaveBeenCalled();
        expect(/** @type {HTMLElement} */ (document.querySelector('[data-review-copy-error]')).textContent)
            .toContain('Le serveur ne répond pas');
    });

    it('leaves a copy with no preparation area to its link', async () => {
        await load(`<a href="/copie" data-review-copy-open data-document-id="41">Ouvrir</a>`);
        // Read after the script's listener, then kept from jsdom, which cannot navigate.
        let followed = null;
        const after = (/** @type {Event} */ e) => { followed = !e.defaultPrevented; e.preventDefault(); };
        document.addEventListener('click', after);

        click('[data-review-copy-open]');
        document.removeEventListener('click', after);

        expect(followed).toBe(true);
        expect(window.open).not.toHaveBeenCalled();
    });
});
