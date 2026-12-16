// Isolated JavaScript unit test — jsdom-simulated DOM only. No PHP server,
// no real network: fetch is mocked, and so is the site-wide toast toolbox.
// Exercises the REAL public/assets/js/llm-budget.js (imported below, never
// reimplemented). The file is an IIFE reading the DOM at import time, so each
// test builds its fixture first and then imports it via vi.resetModules() +
// await import().
//
// The fixture mirrors the « Budget IA » card of
// modules/llm_connector/views/config/index.html.twig (#1835).
import { beforeEach, describe, expect, it, vi } from 'vitest';

const CARD = `
    <div id="llm-budget" data-budget-url="/config/llm/budget">
        <p data-budget-summary><strong data-budget-used>10</strong> / <span data-budget-cap>1000</span> appels aujourd'hui</p>
        <progress data-budget-progress value="1" max="100">1 %</progress>
        <div class="alert d-none" data-budget-exhausted>Plafond journalier atteint.</div>
        <input type="number" id="llm-budget-cap" value="1000">
        <span data-budget-resets>minuit</span>
    </div>`;

function jsonResponse(data, status = 200) {
    return Promise.resolve({
        ok: status >= 200 && status < 300,
        status,
        headers: { get: () => 'application/json' },
        json: () => Promise.resolve(data),
        text: () => Promise.resolve(JSON.stringify(data)),
    });
}

const SNAPSHOT = { available: true, used: 10, cap: 5, remaining: 0, exhausted: true, percent: 100, resets_at: 'minuit', categories: [] };

describe('llm-budget.js', () => {
    beforeEach(() => {
        vi.resetModules();
        document.head.innerHTML = '<meta name="csrf-token" content="tok-123">';
        document.body.innerHTML = CARD;
        global.fetch = vi.fn(() => jsonResponse({ success: true, budget: SNAPSHOT }));
        window.ScoutMagicToast = { show: vi.fn() };
    });

    async function boot() {
        await import('../../public/assets/js/api.js');
        await import('../../public/assets/js/llm-budget.js');
    }

    function change(value) {
        const input = document.getElementById('llm-budget-cap');
        input.value = value;
        input.dispatchEvent(new Event('change'));
        return input;
    }

    it('does nothing on a page without the card', async () => {
        document.body.innerHTML = '<p>Une autre page</p>';
        await expect(boot()).resolves.not.toThrow();
        expect(fetch).not.toHaveBeenCalled();
    });

    it('saves a valid cap, then redraws the figures from the server answer', async () => {
        await boot();
        const input = change('5');

        await vi.waitFor(() => expect(window.ScoutMagicToast.show).toHaveBeenCalledWith('Enregistré.', { variant: 'success' }));
        const [url, opts] = fetch.mock.calls[0];
        expect(url).toBe('/config/llm/budget');
        expect(JSON.parse(opts.body)).toMatchObject({ cap: '5' });
        expect(document.querySelector('[data-budget-summary]').textContent).toBe("10 / 5 appels aujourd'hui");
        expect(document.querySelector('[data-budget-progress]').value).toBe(100);
        expect(document.querySelector('[data-budget-exhausted]').classList.contains('d-none')).toBe(false);
        expect(document.querySelector('[data-budget-exhausted]').classList.contains('d-block')).toBe(true);
        expect(input.value).toBe('5');
    });

    it('sends nothing when the value did not change', async () => {
        await boot();
        change('1000');
        await Promise.resolve();
        expect(fetch).not.toHaveBeenCalled();
    });

    it.each(['0', '-3', '12.5', 'abc', '', '1234567890', '007'])('refuses %j on the client without any request, and restores the saved value', async (bad) => {
        await boot();
        const input = change(bad);

        expect(fetch).not.toHaveBeenCalled();
        expect(window.ScoutMagicToast.show).toHaveBeenCalledWith(
            expect.stringContaining('entier strictement positif'),
            { variant: 'error' },
        );
        expect(input.value).toBe('1000');
    });

    it('restores the previous cap when the request itself fails', async () => {
        global.fetch = vi.fn(() => Promise.reject(new Error('offline')));
        await boot();
        const input = change('50');

        await vi.waitFor(() => expect(window.ScoutMagicToast.show).toHaveBeenCalledWith(expect.any(String), { variant: 'error' }));
        expect(input.value).toBe('1000');
    });

    it('shows the server error and restores the previous cap', async () => {
        global.fetch = vi.fn(() => jsonResponse({ success: false, error: 'Plafond refusé.' }, 422));
        await boot();
        const input = change('50');

        await vi.waitFor(() => expect(window.ScoutMagicToast.show).toHaveBeenCalledWith('Plafond refusé.', { variant: 'error' }));
        expect(window.ScoutMagicToast.show).not.toHaveBeenCalledWith('Enregistré.', { variant: 'success' });
        expect(input.value).toBe('1000');
    });

    it('never parses the server text as HTML', async () => {
        global.fetch = vi.fn(() => jsonResponse({ success: true, budget: { ...SNAPSHOT, resets_at: '<img src=x onerror=alert(1)>' } }));
        await boot();
        change('5');

        await vi.waitFor(() => expect(window.ScoutMagicToast.show).toHaveBeenCalledWith('Enregistré.', { variant: 'success' }));
        expect(document.querySelector('[data-budget-resets]').textContent).toBe('<img src=x onerror=alert(1)>');
        expect(document.querySelector('#llm-budget img')).toBeNull();
    });

    it('says the counter is unavailable instead of showing a stale figure', async () => {
        global.fetch = vi.fn(() => jsonResponse({ success: true, budget: { ...SNAPSHOT, available: false, exhausted: false } }));
        await boot();
        change('5');

        await vi.waitFor(() => expect(window.ScoutMagicToast.show).toHaveBeenCalled());
        expect(document.querySelector('[data-budget-summary]').textContent).toContain('Compteur indisponible');
        expect(document.querySelector('[data-budget-progress]').classList.contains('d-none')).toBe(true);
    });
});
