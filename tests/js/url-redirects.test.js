// Isolated JavaScript unit test — jsdom-simulated DOM only: fetch, the
// Bootstrap modal, the toast and the confirmation are stand-ins. Exercises
// the REAL public/assets/js/url-redirects.js with the real api.js. The form
// is cut out of the real template, so an id renamed there fails here.
import { readFileSync } from 'node:fs';
import { beforeEach, describe, expect, it, vi } from 'vitest';

const template = readFileSync('core/View/templates/config/redirections.html.twig', 'utf8');
const FORM = template.slice(template.indexOf('<form id="redirect-form"'), template.indexOf('</template>') + 11);
const RULE = { id: 4, source: '/v4', params: [{ name: 'uuid', value: 'A' }], destination: '/news/2', active: true };

/** @type {Array<{url: string, body: any}>} */
let sent;
/** `until` holds the answer back. @type {Record<string, {status?: number, body: any, until?: Promise<void>}>} */
let answers;
/** @type {{status: number, type: string, html: string}} */
let target;
let reload;

const el = (id) => /** @type {any} */ (document.getElementById(id));
const settle = async () => { for (let i = 0; i < 12; i++) await Promise.resolve(); await new Promise((r) => setTimeout(r)); };
const change = async (id, value) => {
    el(id).value = value;
    el(id).dispatchEvent(new Event('input', { bubbles: true }));
    el(id).dispatchEvent(new Event('change', { bubbles: true }));
    await settle();
};
const bodies = (end) => sent.filter((s) => s.url.endsWith(end)).map((s) => s.body);

beforeEach(async () => {
    vi.resetModules();
    sent = [];
    answers = {
        lien: { body: { success: true, source: '/v4', params: [{ name: 'uuid', value: 'A' }] } },
        verification: { body: { success: true, destination: '/news/2', destination_label: 'Actualité' } },
    };
    target = { status: 200, type: 'text/html; charset=utf-8', html: '<title>Souper — Mon unité</title>' };
    document.head.innerHTML = '<meta name="csrf-token" content="tok">';
    document.body.innerHTML = `<button data-redirect-new></button>
        <table id="redirect-table"><tr data-redirect='${JSON.stringify(RULE)}'><td>
            <button data-redirect-edit><i></i></button><button data-redirect-toggle></button>
            <button data-redirect-delete></button></td></tr></table>
        <div id="redirect-modal">${FORM}<button id="redirect-save" type="submit" form="redirect-form"></button></div>`;
    global.fetch = vi.fn((url, options) => {
        if (!options?.body) {
            return Promise.resolve({
                ok: target.status < 400, status: target.status,
                headers: new Headers({ 'Content-Type': target.type }), text: () => Promise.resolve(target.html),
            });
        }
        sent.push({ url: String(url), body: JSON.parse(options.body) });
        const answer = answers[String(url).split('/').pop()] ?? { body: { success: true } };
        if (answer.until) {
            return answer.until.then(() => respond(answer));
        }
        return respond(answer);
    });
    const respond = (answer) => {
        const status = answer.status ?? 200;
        return Promise.resolve({
            ok: status < 400, status, headers: new Headers({ 'Content-Type': 'application/json' }),
            json: () => Promise.resolve(answer.body),
        });
    };
    global.bootstrap = window.bootstrap = { Modal: { getOrCreateInstance: vi.fn(() => ({ show: vi.fn() })) } };
    window.ScoutMagicToast = { show: vi.fn() };
    window.ScoutMagicConfirm = { ask: vi.fn(() => Promise.resolve(true)) };
    reload = vi.fn();
    vi.stubGlobal('location', { origin: 'https://unite.example', reload });
    window.location = global.location;
    await import('../../public/assets/js/api.js');
    await import('../../public/assets/js/url-redirects.js');
});

describe('url-redirects.js', () => {
    it('takes a pasted link apart, and names the page it will lead to', async () => {
        document.querySelector('[data-redirect-new]').click();
        await change('redirect-destination', '/news/2');
        await change('redirect-link', 'https://unite.example/v4?uuid=A&xsrf_token=z');

        expect(el('redirect-source').value).toBe('/v4');
        expect(bodies('verification').at(-1)).toMatchObject({
            id: 0, source: '/v4', params: [{ name: 'uuid', value: 'A' }], destination: '/news/2', active: true,
        });
        expect(el('redirect-destination-found').hidden).toBe(false);
        expect(el('redirect-destination-found').textContent).toContain('« Souper »');
    });

    it('falls back on the kind of page when the destination is not a page to read', async () => {
        target.type = 'application/pdf';
        document.querySelector('[data-redirect-edit] i').dispatchEvent(new Event('click', { bubbles: true }));
        await settle();

        expect(el('redirect-destination-found').textContent).toContain('« Actualité »');
    });

    it('refuses a page that does not exist', async () => {
        target.status = 404;
        document.querySelector('[data-redirect-edit]').click();
        await settle();

        expect(el('redirect-destination-error').textContent).toContain('n\'existe pas');
        expect(el('redirect-save').disabled).toBe(true);
    });

    it('puts a refusal under its field until the field changes', async () => {
        answers.verification = { status: 422, body: { success: false, field: 'source', error: 'Prise.' } };
        await change('redirect-source', '/news');

        expect(el('redirect-source-error').textContent).toBe('Prise.');
        expect(el('redirect-source').classList.contains('is-invalid')).toBe(true);
        expect(el('redirect-save').disabled).toBe(true);

        el('redirect-source').dispatchEvent(new Event('input', { bubbles: true }));
        expect(el('redirect-source-error').hidden).toBe(true);
        expect(el('redirect-save').disabled).toBe(false);
    });

    it('does not complain about a destination not filled in yet', async () => {
        answers.verification = { status: 422, body: { success: false, field: 'destination', error: 'Indiquez.' } };
        await change('redirect-source', '/v4');

        expect(el('redirect-destination-error').hidden).toBe(true);
    });

    it('adds and removes parameters', async () => {
        await change('redirect-source', '/v4');
        el('redirect-param-add').click();
        el('redirect-param-add').click();
        expect(document.querySelectorAll('[data-redirect-param]')).toHaveLength(2);

        document.querySelector('[data-param-remove] i').dispatchEvent(new Event('click', { bubbles: true }));
        await settle();
        expect(document.querySelectorAll('[data-redirect-param]')).toHaveLength(1);
        expect(bodies('verification').at(-1).params).toEqual([{ name: '', value: '' }]);
    });

    it('saves, and says a refusal without reloading', async () => {
        document.querySelector('[data-redirect-edit]').click();
        await settle();
        answers.enregistrement = { status: 422, body: { success: false, field: 'params', error: 'Double.' } };
        el('redirect-form').dispatchEvent(new Event('submit', { cancelable: true }));
        await settle();
        expect(el('redirect-params-error').textContent).toBe('Double.');
        expect(reload).not.toHaveBeenCalled();

        answers.enregistrement = { body: { success: true } };
        el('redirect-form').dispatchEvent(new Event('submit', { cancelable: true }));
        await settle();
        expect(bodies('enregistrement')).toHaveLength(2);
        expect(bodies('enregistrement')[1]).toMatchObject(RULE);
        expect(reload).toHaveBeenCalledOnce();
    });

    it('does not save twice when the person types while a save is running', async () => {
        document.querySelector('[data-redirect-edit]').click();
        await settle();
        let release;
        const until = new Promise((resolve) => { release = resolve; });
        answers.enregistrement = { status: 422, body: { success: false, field: 'source', error: 'Prise.' }, until };
        const submit = () => el('redirect-form').dispatchEvent(new Event('submit', { cancelable: true }));
        submit();
        await change('redirect-source', '/v5');
        expect(el('redirect-save').disabled).toBe(true);
        submit();
        await settle();
        expect(bodies('enregistrement')).toHaveLength(1);

        release();
        await settle();
        expect(el('redirect-source-error').textContent).toBe('Prise.');
        expect(el('redirect-save').disabled).toBe(false);
    });

    it('drops the answer about a link once the old address is typed by hand', async () => {
        let release;
        answers.lien.until = new Promise((resolve) => { release = resolve; });
        await change('redirect-link', '/v4?uuid=A');
        el('redirect-source').value = '/manuel';
        el('redirect-source').dispatchEvent(new Event('input', { bubbles: true }));
        release();
        await settle();

        expect(el('redirect-source').value).toBe('/manuel');
        expect(document.querySelectorAll('[data-redirect-param]')).toHaveLength(0);
    });

    it('keeps reading the link while the destination is typed', async () => {
        let release;
        answers.lien.until = new Promise((resolve) => { release = resolve; });
        await change('redirect-link', '/v4?uuid=A');
        await change('redirect-destination', '/news/2');
        release();
        await settle();

        expect(el('redirect-source').value).toBe('/v4');
        expect(bodies('verification').at(-1)).toMatchObject({ source: '/v4', destination: '/news/2' });
    });

    it('drops a check about what is no longer typed', async () => {
        let release;
        answers.verification = {
            status: 422, body: { success: false, field: 'source', error: 'Prise.' },
            until: new Promise((resolve) => { release = resolve; }),
        };
        await change('redirect-source', '/news');
        el('redirect-source').value = '/v4';
        el('redirect-source').dispatchEvent(new Event('input', { bubbles: true }));
        release();
        await settle();

        expect(el('redirect-source-error').hidden).toBe(true);
        expect(el('redirect-save').disabled).toBe(false);
    });

    it('shows a failure that belongs to no field as a toast', async () => {
        answers.enregistrement = { status: 403, body: { success: false, error: 'Session expirée.' } };
        el('redirect-form').dispatchEvent(new Event('submit', { cancelable: true }));
        await settle();

        expect(window.ScoutMagicToast.show).toHaveBeenCalledWith('Session expirée.', { variant: 'error' });
    });

    it('switches a rule, and says why it could not', async () => {
        answers.activation = { status: 422, body: { success: false, error: 'Prise.' } };
        document.querySelector('[data-redirect-toggle]').click();
        await settle();

        expect(bodies('activation')[0]).toMatchObject({ id: 4, active: false });
        expect(window.ScoutMagicToast.show).toHaveBeenCalledWith('Prise.', { variant: 'error' });
        expect(reload).not.toHaveBeenCalled();
    });

    it('deletes only once confirmed', async () => {
        window.ScoutMagicConfirm.ask.mockResolvedValueOnce(false);
        document.querySelector('[data-redirect-delete]').click();
        await settle();
        expect(bodies('suppression')).toHaveLength(0);

        document.querySelector('[data-redirect-delete]').click();
        await settle();
        expect(bodies('suppression')[0]).toMatchObject({ id: 4 });
        expect(reload).toHaveBeenCalledOnce();
    });
});
