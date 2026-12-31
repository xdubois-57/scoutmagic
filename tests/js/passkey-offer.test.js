// @vitest-environment jsdom
//
// public/assets/js/passkey-offer.js — « Connectez-vous d'un geste » (issue
// #2261, decision D15): a device that cannot create a key goes straight on,
// one that can is offered the creation, and a created key says so.

import { beforeEach, describe, expect, it, vi } from 'vitest';

function page() {
    document.body.innerHTML = `
        <div data-passkey-offer data-continue-to="/r/abc123">
            <div data-offer-step="ask">
                <div data-offer-create hidden>
                    <input id="passkey-offer-label" value="Téléphone de Camille">
                    <div id="passkey-offer-error" hidden></div>
                    <button type="button" data-offer-create-button>Créer</button>
                </div>
            </div>
            <div data-offer-step="done" hidden></div>
        </div>`;
}

const flush = () => new Promise((resolve) => setTimeout(resolve, 0));
const el = (selector) => /** @type {HTMLElement} */ (document.querySelector(selector));

/**
 * @param {{supported?: boolean, platform?: boolean, result?: object}} [options]
 */
async function boot(options = {}) {
    const passkeys = {
        isSupported: vi.fn(() => options.supported ?? true),
        hasPlatformAuthenticator: vi.fn(() => Promise.resolve(options.platform ?? true)),
        register: vi.fn(() => Promise.resolve(options.result ?? { status: 'registered' })),
        readName: vi.fn((input) => input?.value.trim() ?? ''),
    };
    window.ScoutMagicPasskeys = /** @type {any} */ (passkeys);
    const replace = vi.fn();
    const assign = vi.fn();
    Object.defineProperty(window, 'location', { configurable: true, value: { replace, assign } });
    vi.resetModules();
    await import('../../public/assets/js/passkey-offer.js');
    await flush();

    return { passkeys, replace, assign };
}

beforeEach(() => {
    vi.restoreAllMocks();
    page();
});

describe('passkey-offer.js', () => {
    it('goes straight on where WebAuthn is missing', async () => {
        const { replace } = await boot({ supported: false });

        expect(replace).toHaveBeenCalledWith('/r/abc123');
    });

    it('goes straight on where the device cannot verify its user', async () => {
        const { replace } = await boot({ platform: false });

        expect(replace).toHaveBeenCalledWith('/r/abc123');
        expect(el('[data-offer-create]').hidden).toBe(true);
    });

    it('offers the creation where the device can, and shows the key created', async () => {
        const { passkeys, replace } = await boot();

        expect(replace).not.toHaveBeenCalled();
        expect(el('[data-offer-create]').hidden).toBe(false);

        el('[data-offer-create-button]').click();
        await flush();

        expect(passkeys.register).toHaveBeenCalledWith('Téléphone de Camille');
        expect(el('[data-offer-step="ask"]').hidden).toBe(true);
        expect(el('[data-offer-step="done"]').hidden).toBe(false);
    });

    it('asks for a name before anything else', async () => {
        const { passkeys } = await boot();
        /** @type {HTMLInputElement} */ (el('#passkey-offer-label')).value = '';

        el('[data-offer-create-button]').click();
        await flush();

        expect(passkeys.register).not.toHaveBeenCalled();
        expect(el('#passkey-offer-error').hidden).toBe(false);
        expect(el('#passkey-offer-error').textContent).toBe('Donnez un nom à cette clé.');
    });

    it('says what went wrong and stays on the offer', async () => {
        await boot({ result: { status: 'cancelled', message: 'Création annulée.' } });

        el('[data-offer-create-button]').click();
        await flush();

        expect(el('#passkey-offer-error').textContent).toBe('Création annulée.');
        expect(el('[data-offer-step="done"]').hidden).toBe(true);
    });

    it('sends an old sign-in to confirm it again, back towards the page asked for', async () => {
        const { assign } = await boot({
            result: { status: 'reauth', message: 'x', reauthUrl: '/login?return=%2Faccount%2Fsecurity&reauth=1' },
        });

        el('[data-offer-create-button]').click();
        await flush();

        expect(assign).toHaveBeenCalledWith('/login?return=%2Fr%2Fabc123&reauth=1');
    });

    it('never sends the confirmation back to the offer itself', async () => {
        el('[data-passkey-offer]').dataset.continueTo = '/connexion/cle-numerique?x=1';
        const { assign } = await boot({
            result: { status: 'reauth', message: 'x', reauthUrl: '/login?return=%2Faccount%2Fsecurity' },
        });

        el('[data-offer-create-button]').click();
        await flush();

        expect(assign).toHaveBeenCalledWith('/login?return=%2Faccount%2Fsecurity');
    });
});
