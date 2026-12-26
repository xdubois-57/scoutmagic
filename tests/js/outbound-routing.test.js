// Isolated JavaScript unit test — jsdom-simulated DOM only. No PHP server,
// no database, no network: fetch is mocked. Exercises the REAL
// public/assets/js/outbound-routing.js on top of the real api.js, with the
// markup core/View/templates/config/outbound_mail/routing.html.twig renders
// (issue #1831).
import { beforeEach, describe, expect, it, vi } from 'vitest';

function jsonResponse(data, ok = true) {
    return Promise.resolve({ ok, status: ok ? 200 : 409, json: () => Promise.resolve(data) });
}

function laneItem(lane, id, name, { enabled = true, local = false } = {}) {
    return `<li data-id="${id}" data-name="${name}" data-local="${local ? 1 : 0}" data-enabled="${enabled ? 1 : 0}">
        <span data-rank></span><span>${name}</span>
        ${local && lane === 'bulk' ? '<span data-discouraged>Déconseillé ici</span>' : ''}
        <button type="button" data-move="up">↑</button>
        <button type="button" data-move="down">↓</button>
        <input type="checkbox" data-active ${enabled ? 'checked' : ''}>
    </li>`;
}

function render() {
    document.body.innerHTML = `
        <div class="modal" id="routing-default">
            <div id="routing-default-editor" data-routing-url="/config/courrier-sortant/acheminement">
                <fieldset data-lane="authentication"><ol data-lane-list data-stored-order="1,2,0">
                    ${laneItem('authentication', 1, 'Brevo')}
                    ${laneItem('authentication', 2, 'Mailjet')}
                    ${laneItem('authentication', 0, 'Envoi local', { local: true })}
                </ol><p class="d-none" data-lane-empty></p></fieldset>
                <fieldset data-lane="bulk"><ol data-lane-list data-stored-order="1,2,0">
                    ${laneItem('bulk', 1, 'Brevo')}
                    ${laneItem('bulk', 2, 'Mailjet', { enabled: false })}
                    ${laneItem('bulk', 0, 'Envoi local', { enabled: false, local: true })}
                </ol><p class="d-none" data-lane-empty></p></fieldset>
                <div class="d-none" data-error></div>
            </div>
            <button type="button" data-save-default>Enregistrer</button>
        </div>
        <div class="modal" id="routing-new">
            <form data-routing-new>
                <input type="radio" name="kind" value="family" id="new-kind-family">
                <select id="new-family">
                    <option value="microsoft" disabled>Microsoft</option><option value="google">Google</option>
                </select>
                <input type="radio" name="kind" value="domain" id="new-kind-domain" checked>
                <input id="new-domain" data-aliases='{"hotmail.be":"Microsoft"}'>
                <div id="new-domain-hint"></div>
            </form>
        </div>`;
}

async function boot() {
    vi.resetModules();
    document.head.innerHTML = '<meta name="csrf-token" content="tok">';
    await import('../../public/assets/js/api.js');
    await import('../../public/assets/js/outbound-routing.js');
}

function lane(key) {
    return document.querySelector(`fieldset[data-lane="${key}"]`);
}

function ranks(key) {
    return Array.from(lane(key).querySelectorAll('[data-rank]')).map((node) => node.textContent);
}

function names(key) {
    return Array.from(lane(key).querySelectorAll('li[data-id]')).map((node) => node.dataset.name);
}

async function flush() {
    for (let i = 0; i < 50; i++) {
        await Promise.resolve();
    }
}

beforeEach(() => {
    vi.restoreAllMocks();
    render();
    global.fetch = vi.fn(() => jsonResponse({ success: true }));
    Object.defineProperty(window, 'location', { configurable: true, value: { reload: vi.fn() } });
});

describe('the default order dialog', () => {
    it('numbers only the active relays and disables the arrows only at the ends', async () => {
        await boot();

        expect(ranks('authentication')).toEqual(['1.', '2.', '3.']);
        expect(ranks('bulk')).toEqual(['1.', '', '']);
        const button = (id, move) => lane('authentication').querySelector(`li[data-id="${id}"] [data-move="${move}"]`);
        expect(button(1, 'up').disabled).toBe(true);
        expect(button(1, 'down').disabled).toBe(false);
        // Issue #2117: the local send moves like any relay, and the relay
        // just above it can go below it.
        expect(button(2, 'down').disabled).toBe(false);
        expect(button(0, 'up').disabled).toBe(false);
        expect(button(0, 'down').disabled).toBe(true);
        expect(lane('bulk').querySelector('[data-discouraged]').classList.contains('d-none')).toBe(true);
    });

    it('moves the local send to the top and back, in each lane on its own (issue #2117)', async () => {
        await boot();
        const up = () => lane('authentication').querySelector('li[data-id="0"] [data-move="up"]');

        up().click();
        up().click();

        expect(names('authentication')).toEqual(['Envoi local', 'Brevo', 'Mailjet']);
        expect(up().disabled).toBe(true);
        expect(ranks('authentication')).toEqual(['1.', '2.', '3.']);
        expect(names('bulk')).toEqual(['Brevo', 'Mailjet', 'Envoi local']);

        const down = () => lane('authentication').querySelector('li[data-id="0"] [data-move="down"]');
        down().click();
        down().click();

        expect(names('authentication')).toEqual(['Brevo', 'Mailjet', 'Envoi local']);
        expect(global.fetch).not.toHaveBeenCalled();
    });

    it('saves a lane with the local send first, and only that lane', async () => {
        await boot();
        const up = () => lane('authentication').querySelector('li[data-id="0"] [data-move="up"]');
        up().click();
        up().click();

        document.querySelector('[data-save-default]').click();
        await flush();

        const calls = global.fetch.mock.calls.map(([url, init]) => [url, JSON.parse(init.body)]);
        expect(calls.map(([url]) => url)).toEqual(['/config/courrier-sortant/acheminement/authentication/ordre']);
        expect(calls[0][1].ids).toEqual([0, 1, 2]);
        expect(window.location.reload).toHaveBeenCalled();
    });

    it('puts a local send moved to the top back where it was when the dialog is cancelled', async () => {
        await boot();
        const up = () => lane('authentication').querySelector('li[data-id="0"] [data-move="up"]');
        up().click();
        up().click();

        document.getElementById('routing-default').dispatchEvent(new Event('hidden.bs.modal'));

        expect(names('authentication')).toEqual(['Brevo', 'Mailjet', 'Envoi local']);
        expect(global.fetch).not.toHaveBeenCalled();
    });

    it('moves a relay in the draft without saving anything', async () => {
        await boot();

        lane('authentication').querySelector('li[data-id="2"] [data-move="up"]').click();

        expect(names('authentication')).toEqual(['Mailjet', 'Brevo', 'Envoi local']);
        expect(global.fetch).not.toHaveBeenCalled();
    });

    it('refuses to save a lane with nothing active', async () => {
        await boot();
        const brevo = lane('bulk').querySelector('li[data-id="1"] [data-active]');
        brevo.checked = false;
        brevo.dispatchEvent(new Event('change', { bubbles: true }));

        expect(lane('bulk').querySelector('[data-lane-empty]').classList.contains('d-none')).toBe(false);
        document.querySelector('[data-save-default]').click();
        await flush();

        expect(global.fetch).not.toHaveBeenCalled();
        expect(document.querySelector('[data-error]').textContent).toContain('au moins un fournisseur actif');
    });

    it('saves the orders, then switches ON before switching OFF, then reloads', async () => {
        await boot();
        lane('authentication').querySelector('li[data-id="2"] [data-move="up"]').click();
        const mailjet = lane('bulk').querySelector('li[data-id="2"] [data-active]');
        mailjet.checked = true;
        mailjet.dispatchEvent(new Event('change', { bubbles: true }));
        const brevo = lane('bulk').querySelector('li[data-id="1"] [data-active]');
        brevo.checked = false;
        brevo.dispatchEvent(new Event('change', { bubbles: true }));

        document.querySelector('[data-save-default]').click();
        await flush();

        const calls = global.fetch.mock.calls.map(([url, init]) => [url, JSON.parse(init.body)]);
        // The bulk lane's order is untouched, so it is not sent again.
        expect(calls.map(([url]) => url)).toEqual([
            '/config/courrier-sortant/acheminement/authentication/ordre',
            '/config/courrier-sortant/acheminement/bulk/activation',
            '/config/courrier-sortant/acheminement/bulk/activation',
        ]);
        expect(calls[0][1].ids).toEqual([2, 1, 0]);
        expect(calls[1][1]).toMatchObject({ id: 2, active: true });
        expect(calls[2][1]).toMatchObject({ id: 1, active: false });
        expect(window.location.reload).toHaveBeenCalled();
    });

    it('sends nothing for a dialog saved untouched — each reorder is a security journal line', async () => {
        await boot();

        document.querySelector('[data-save-default]').click();
        await flush();

        expect(global.fetch).not.toHaveBeenCalled();
        expect(window.location.reload).toHaveBeenCalled();
    });

    it('does not send an order again on a retry once the server has stored it', async () => {
        global.fetch = vi.fn((url, init) => {
            const refused = url.endsWith('/activation') && JSON.parse(init.body).id === 2;
            return jsonResponse(refused ? { success: false, error: 'Refusé.' } : { success: true }, !refused);
        });
        await boot();
        lane('authentication').querySelector('li[data-id="2"] [data-move="up"]').click();
        const mailjet = lane('bulk').querySelector('li[data-id="2"] [data-active]');
        mailjet.checked = true;
        mailjet.dispatchEvent(new Event('change', { bubbles: true }));
        document.querySelector('[data-save-default]').click();
        await flush();
        expect(window.location.reload).not.toHaveBeenCalled();

        global.fetch.mockClear();
        document.querySelector('[data-save-default]').click();
        await flush();

        const urls = global.fetch.mock.calls.map(([url]) => url);
        expect(urls).toEqual(['/config/courrier-sortant/acheminement/bulk/activation']);
    });

    it('stops at the first refusal and shows the server sentence', async () => {
        const refusal = { success: false, error: 'La voie doit garder un fournisseur.' };
        global.fetch = vi.fn(() => jsonResponse(refusal, false));
        await boot();
        lane('authentication').querySelector('li[data-id="2"] [data-move="up"]').click();
        lane('bulk').querySelector('li[data-id="2"] [data-move="up"]').click();

        document.querySelector('[data-save-default]').click();
        await flush();

        expect(global.fetch).toHaveBeenCalledTimes(1);
        expect(document.querySelector('[data-error]').textContent).toBe('La voie doit garder un fournisseur.');
        expect(window.location.reload).not.toHaveBeenCalled();
    });

    it('retries against what the server already stored, not the page as loaded', async () => {
        // Switching Brevo off fails after Mailjet was switched on.
        global.fetch = vi.fn((url, init) => {
            const body = JSON.parse(init.body);
            const refused = body.id === 1 && body.active === false;
            return jsonResponse(refused ? { success: false, error: 'Refusé.' } : { success: true }, !refused);
        });
        await boot();
        const mailjet = lane('bulk').querySelector('li[data-id="2"] [data-active]');
        const brevo = lane('bulk').querySelector('li[data-id="1"] [data-active]');
        mailjet.checked = true;
        mailjet.dispatchEvent(new Event('change', { bubbles: true }));
        brevo.checked = false;
        brevo.dispatchEvent(new Event('change', { bubbles: true }));
        document.querySelector('[data-save-default]').click();
        await flush();
        expect(window.location.reload).not.toHaveBeenCalled();

        // Back to the boxes as the page showed them, then save again.
        global.fetch.mockClear();
        mailjet.checked = false;
        mailjet.dispatchEvent(new Event('change', { bubbles: true }));
        brevo.checked = true;
        brevo.dispatchEvent(new Event('change', { bubbles: true }));
        document.querySelector('[data-save-default]').click();
        await flush();

        const activations = global.fetch.mock.calls
            .filter(([url]) => url.endsWith('/activation'))
            .map(([, init]) => JSON.parse(init.body));
        expect(activations).toHaveLength(1);
        expect(activations[0]).toMatchObject({ id: 2, active: false });
        expect(window.location.reload).toHaveBeenCalled();
    });

    it('reads the page again when the dialog is closed after part of a save went through', async () => {
        global.fetch = vi.fn((url, init) => {
            const body = JSON.parse(init.body);
            const refused = body.id === 1 && body.active === false;
            return jsonResponse(refused ? { success: false, error: 'Refusé.' } : { success: true }, !refused);
        });
        await boot();
        const mailjet = lane('bulk').querySelector('li[data-id="2"] [data-active]');
        const brevo = lane('bulk').querySelector('li[data-id="1"] [data-active]');
        mailjet.checked = true;
        mailjet.dispatchEvent(new Event('change', { bubbles: true }));
        brevo.checked = false;
        brevo.dispatchEvent(new Event('change', { bubbles: true }));
        document.querySelector('[data-save-default]').click();
        await flush();
        expect(window.location.reload).not.toHaveBeenCalled();

        document.getElementById('routing-default').dispatchEvent(new Event('hidden.bs.modal'));

        expect(window.location.reload).toHaveBeenCalled();
    });

    it('waits for a save still on its way when the dialog is closed, then reads the page again', async () => {
        /** @type {Array<() => void>} */
        const pending = [];
        global.fetch = vi.fn((url, init) => new Promise((resolve) => {
            const body = JSON.parse(init.body);
            const refused = body.id === 1 && body.active === false;
            pending.push(() => resolve(jsonResponse(
                refused ? { success: false, error: 'Refusé.' } : { success: true },
                !refused
            )));
        }));
        await boot();
        const mailjet = lane('bulk').querySelector('li[data-id="2"] [data-active]');
        const brevo = lane('bulk').querySelector('li[data-id="1"] [data-active]');
        mailjet.checked = true;
        mailjet.dispatchEvent(new Event('change', { bubbles: true }));
        brevo.checked = false;
        brevo.dispatchEvent(new Event('change', { bubbles: true }));
        document.querySelector('[data-save-default]').click();
        await flush();

        document.getElementById('routing-default').dispatchEvent(new Event('hidden.bs.modal'));
        expect(window.location.reload).not.toHaveBeenCalled();

        while (pending.length > 0) {
            pending.shift()();
            await flush();
        }

        expect(window.location.reload).toHaveBeenCalled();
    });

    it('does not reload while a later call of a save is on its way, even after an earlier one went through', async () => {
        /** @type {Array<() => void>} */
        const pending = [];
        global.fetch = vi.fn(() => new Promise((resolve) => {
            pending.push(() => resolve(jsonResponse({ success: true })));
        }));
        await boot();
        lane('authentication').querySelector('li[data-id="2"] [data-move="up"]').click();
        const mailjet = lane('bulk').querySelector('li[data-id="2"] [data-active]');
        mailjet.checked = true;
        mailjet.dispatchEvent(new Event('change', { bubbles: true }));
        document.querySelector('[data-save-default]').click();
        await flush();
        pending.shift()();
        await flush();
        expect(pending.length).toBeGreaterThan(0);

        document.getElementById('routing-default').dispatchEvent(new Event('hidden.bs.modal'));
        expect(window.location.reload).not.toHaveBeenCalled();

        while (pending.length > 0) {
            pending.shift()();
            await flush();
        }

        expect(window.location.reload).toHaveBeenCalled();
    });

    it('puts the dialog back as rendered when nothing was saved', async () => {
        const refusal = { success: false, error: 'La voie doit garder un fournisseur.' };
        global.fetch = vi.fn(() => jsonResponse(refusal, false));
        await boot();
        lane('authentication').querySelector('li[data-id="2"] [data-move="up"]').click();
        document.querySelector('[data-save-default]').click();
        await flush();
        expect(global.fetch).toHaveBeenCalledTimes(1);

        document.getElementById('routing-default').dispatchEvent(new Event('hidden.bs.modal'));

        expect(window.location.reload).not.toHaveBeenCalled();
    });

    it('puts the dialog back as rendered when it is closed', async () => {
        await boot();
        lane('authentication').querySelector('li[data-id="2"] [data-move="up"]').click();

        document.getElementById('routing-default').dispatchEvent(new Event('hidden.bs.modal'));

        expect(names('authentication')).toEqual(['Brevo', 'Mailjet', 'Envoi local']);
        expect(ranks('authentication')).toEqual(['1.', '2.', '3.']);
    });
});

describe('the new exception dialog', () => {
    it('switches between the family select and the domain field', async () => {
        await boot();
        const family = document.getElementById('new-family');
        const domain = document.getElementById('new-domain');

        expect(family.disabled).toBe(true);
        expect(domain.disabled).toBe(false);

        const radio = document.getElementById('new-kind-family');
        radio.checked = true;
        radio.dispatchEvent(new Event('change'));

        expect(family.disabled).toBe(false);
        expect(family.value).toBe('google');
        expect(domain.disabled).toBe(true);
    });

    it('says when a domain is a public alias of a family', async () => {
        await boot();
        const domain = document.getElementById('new-domain');

        domain.value = 'Hotmail.be';
        domain.dispatchEvent(new Event('input'));
        expect(document.getElementById('new-domain-hint').textContent).toContain('famille Microsoft');

        domain.value = 'ecole-exemple.be';
        domain.dispatchEvent(new Event('input'));
        expect(document.getElementById('new-domain-hint').textContent).toBe('');
        expect(global.fetch).not.toHaveBeenCalled();
    });
});
