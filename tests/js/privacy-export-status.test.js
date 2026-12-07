// Isolated JavaScript unit test — jsdom only, fetch and timers mocked,
// exercising the REAL public/assets/js/privacy-export-status.js (imported
// below, never reimplemented). The file is an IIFE that reads the DOM at
// import time, so each test builds its fixture first and then imports the
// module via vi.resetModules() + await import().
//
// What is under test: while a copy of a person's data is being prepared in
// the background, the page asks the status route and, once the copy
// is no longer under way, opens the page again by its address (a reload
// would post the preparation again) — and does nothing at all otherwise.
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

/** core/View/templates/config/rgpd/request_copy.html.twig, reduced to what the script reads. */
function page(underWay, requestId = '7') {
    return `
        <p id="rgpd-copy-status" data-request-id="${requestId}" data-under-way="${underWay}">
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
