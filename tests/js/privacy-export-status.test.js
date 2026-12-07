// Isolated JavaScript unit test — jsdom only, fetch and timers mocked,
// exercising the REAL public/assets/js/privacy-export-status.js (imported
// below, never reimplemented). The file is an IIFE that reads the DOM at
// import time, so each test builds its fixture first and then imports the
// module via vi.resetModules() + await import().
//
// What is under test: while a copy of a person's data is being prepared in
// the background, the page asks the status route and, once the copy
// is no longer under way, opens the page again by its address (a reload
// would post the preparation again) — except on the page that shows the
// archive's password, which it never leaves: it only reveals the link the
// person follows once they have noted it. It does nothing at all otherwise.
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

/** core/View/templates/config/rgpd/request_copy.html.twig, reduced to what the script reads. */
function page(underWay, requestId = '7', passwordShown = '0') {
    const password = passwordShown === '1'
        ? `<div id="rgpd-copy-password">
               <code id="rgpd-copy-password-value">mot-de-passe-de-test</code>
               <a href="/config/rgpd/demandes/7/copie" id="rgpd-copy-continue" hidden>J'ai noté le mot de passe — voir la copie</a>
           </div>`
        : '';

    return `${password}
        <p id="rgpd-copy-status" data-request-id="${requestId}" data-under-way="${underWay}" data-password-shown="${passwordShown}">
            État : <strong id="rgpd-copy-status-label">En attente de préparation</strong>
        </p>`;
}

function answer(body, ok = true) {
    return Promise.resolve({ ok, json: () => Promise.resolve(body) });
}

describe('privacy-export-status.js', () => {
    let assign;

    beforeEach(() => {
        vi.resetModules();
        vi.useFakeTimers();
        assign = vi.fn();
        Object.defineProperty(window, 'location', {
            value: { assign, reload: vi.fn(), href: 'https://unite.example/config/rgpd/demandes/7/copie', origin: 'https://unite.example' },
            writable: true,
            configurable: true,
        });
        global.fetch = vi.fn(() => answer({ under_way: true, label: 'En préparation' }));
    });

    afterEach(() => {
        vi.useRealTimers();
    });

    const boot = () => import('../../public/assets/js/privacy-export-status.js');
    const tick = async () => {
        await vi.advanceTimersByTimeAsync(4000);
    };

    it('does nothing on a page without a copy under way', async () => {
        document.body.innerHTML = page('0');
        await boot();
        await tick();

        expect(global.fetch).not.toHaveBeenCalled();
    });

    it('does nothing on another page', async () => {
        document.body.innerHTML = '<p>Une autre page</p>';
        await boot();
        await tick();

        expect(global.fetch).not.toHaveBeenCalled();
    });

    it('asks the status route and shows its label while the copy is under way', async () => {
        document.body.innerHTML = page('1');
        await boot();
        await tick();

        expect(global.fetch).toHaveBeenCalledTimes(1);
        expect(global.fetch.mock.calls[0][0]).toBe('/config/rgpd/demandes/7/copie/etat');
        expect(document.getElementById('rgpd-copy-status-label').textContent).toBe('En préparation');
        expect(assign).not.toHaveBeenCalled();

        await tick();
        expect(global.fetch).toHaveBeenCalledTimes(2);
    });

    it('opens the page by its address, never reloading the POST answer, once the copy is no longer under way', async () => {
        document.body.innerHTML = page('1');
        global.fetch = vi.fn(() => answer({ under_way: false, label: 'Prête à télécharger' }));
        await boot();
        await tick();

        expect(assign).toHaveBeenCalledTimes(1);
        expect(assign).toHaveBeenCalledWith('/config/rgpd/demandes/7/copie');
        expect(window.location.reload).not.toHaveBeenCalled();
    });

    it('never leaves the page that shows the password: it reveals the link the person follows', async () => {
        document.body.innerHTML = page('1', '7', '1');
        global.fetch = vi.fn()
            .mockImplementationOnce(() => answer({ under_way: true, label: 'En préparation' }))
            .mockImplementation(() => answer({ under_way: false, label: 'Prête à télécharger' }));
        await boot();
        await tick();

        const link = document.getElementById('rgpd-copy-continue');
        expect(link.hidden).toBe(true);
        expect(document.getElementById('rgpd-copy-status-label').textContent).toBe('En préparation');

        await tick();
        expect(document.getElementById('rgpd-copy-status-label').textContent).toBe('Prête à télécharger');
        expect(link.hidden).toBe(false);
        expect(document.getElementById('rgpd-copy-password-value').textContent).toBe('mot-de-passe-de-test');

        // Whatever time passes, the page stays: no navigation of any kind.
        await tick();
        await tick();
        expect(assign).not.toHaveBeenCalled();
        expect(window.location.reload).not.toHaveBeenCalled();
        expect(global.fetch).toHaveBeenCalledTimes(2);
    });

    it('stays on the password page even when it renders no link to reveal', async () => {
        document.body.innerHTML = page('1', '7', '1');
        document.getElementById('rgpd-copy-continue').remove();
        global.fetch = vi.fn(() => answer({ under_way: false, label: 'Échec de la préparation' }));
        await boot();
        await tick();
        await tick();

        expect(document.getElementById('rgpd-copy-status-label').textContent).toBe('Échec de la préparation');
        expect(assign).not.toHaveBeenCalled();
        expect(window.location.reload).not.toHaveBeenCalled();
    });

    it('keeps asking after an error or an answer of another shape, without reloading', async () => {
        document.body.innerHTML = page('1');
        global.fetch = vi.fn()
            .mockImplementationOnce(() => Promise.reject(new Error('réseau')))
            .mockImplementationOnce(() => answer(null, false))
            .mockImplementationOnce(() => answer({ unexpected: true }))
            .mockImplementation(() => answer({ under_way: false, label: 'Prête à télécharger' }));
        await boot();
        await tick();
        await tick();
        await tick();
        expect(assign).not.toHaveBeenCalled();

        await tick();
        expect(assign).toHaveBeenCalledTimes(1);
        expect(assign).toHaveBeenCalledWith('/config/rgpd/demandes/7/copie');
        expect(window.location.reload).not.toHaveBeenCalled();
    });

    it('does nothing when the request number is not one, and never reads an address from the page', async () => {
        for (const foreign of ['', 'abc', '0', '-3', 'https://ailleurs.example/', 'javascript:alert(1)']) {
            vi.resetModules();
            assign.mockClear();
            document.body.innerHTML = page('1', foreign);
            global.fetch = vi.fn(() => answer({ under_way: false, label: 'Prête à télécharger' }));
            await boot();
            await tick();

            expect(global.fetch).not.toHaveBeenCalled();
            expect(assign).not.toHaveBeenCalled();
        }
    });
});
