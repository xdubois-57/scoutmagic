// @vitest-environment jsdom
//
// public/assets/js/strong-auth.js — « Protégez votre compte » (issue #2261,
// decision D13): the optional key offered only where this device can create
// one, « Étape n sur N » over the steps really shown, and a created key
// moving the assistant on. The steps themselves are authenticator-app.js's.

import { beforeEach, describe, expect, it, vi } from 'vitest';

function page() {
    document.body.innerHTML = `
        <form id="authenticator-app-setup" data-start-step="intro" data-strong-auth>
            <section data-setup-step="intro">
                <ol><li data-intro-step="key" hidden>Clé</li></ol>
                <button type="button" data-setup-next="password" data-intro-start>Commencer</button>
            </section>
            <section data-setup-step="key" data-key-step hidden>
                <p data-step-count></p>
                <input id="strong-auth-passkey-label">
                <div id="strong-auth-passkey-error" hidden></div>
                <button type="button" data-key-create>Créer</button>
                <button type="button" data-setup-next="password" data-key-skip>Passer</button>
            </section>
            <section data-setup-step="password"><p data-step-count></p></section>
            <section data-setup-step="install"><p data-step-count></p></section>
            <section data-setup-step="add"><p data-step-count></p></section>
            <section data-setup-step="code"><p data-step-count></p><input id="authenticator-app-code"></section>
        </form>`;
}

const step = (name) => /** @type {HTMLElement} */ (document.querySelector(`[data-setup-step="${name}"]`));
const count = (name) => step(name).querySelector('[data-step-count]')?.textContent;
const flush = () => new Promise((resolve) => setTimeout(resolve, 0));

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
    window.matchMedia = /** @type {any} */ (vi.fn(() => ({ matches: false })));
    vi.resetModules();
    await import('../../public/assets/js/authenticator-app.js');
    await import('../../public/assets/js/strong-auth.js');
    await flush();

    return passkeys;
}

beforeEach(() => {
    vi.restoreAllMocks();
    document.body.innerHTML = '';
});

describe('strong-auth.js', () => {
    it('opens on the introduction', async () => {
        page();
        await boot();
        expect(step('intro').hidden).toBe(false);
        expect(step('password').hidden).toBe(true);
    });

    it('offers the key where the device can create one, and counts it', async () => {
        page();
        await boot();
        const start = /** @type {HTMLElement} */ (document.querySelector('[data-intro-start]'));
        expect(start.dataset.setupNext).toBe('key');
        expect(/** @type {HTMLElement} */ (document.querySelector('[data-intro-step="key"]')).hidden).toBe(false);
        expect(count('key')).toBe('Étape 1 sur 5');
        expect(count('code')).toBe('Étape 5 sur 5');
        start.click();
        expect(step('key').hidden).toBe(false);
    });

    it('leaves the key out on a device without a built-in authenticator', async () => {
        page();
        await boot({ platform: false });
        const start = /** @type {HTMLElement} */ (document.querySelector('[data-intro-start]'));
        expect(start.dataset.setupNext).toBe('password');
        expect(count('password')).toBe('Étape 1 sur 4');
        expect(count('code')).toBe('Étape 4 sur 4');
    });

    it('leaves the key out where the browser cannot create one', async () => {
        page();
        const passkeys = await boot({ supported: false });
        expect(passkeys.hasPlatformAuthenticator).not.toHaveBeenCalled();
        expect(count('password')).toBe('Étape 1 sur 4');
    });

    it('asks for a name before creating the key', async () => {
        page();
        const passkeys = await boot();
        /** @type {HTMLElement} */ (document.querySelector('[data-key-create]')).click();
        expect(passkeys.register).not.toHaveBeenCalled();
        expect(document.getElementById('strong-auth-passkey-error')?.hidden).toBe(false);
    });

    it('moves on once the key is created', async () => {
        page();
        const passkeys = await boot();
        /** @type {HTMLElement} */ (document.querySelector('[data-intro-start]')).click();
        /** @type {HTMLInputElement} */ (document.getElementById('strong-auth-passkey-label')).value = 'Téléphone';
        /** @type {HTMLElement} */ (document.querySelector('[data-key-create]')).click();
        await flush();
        expect(passkeys.register).toHaveBeenCalledWith('Téléphone');
        expect(step('password').hidden).toBe(false);
    });

    it('stays on the key and says why when it fails', async () => {
        page();
        await boot({ result: { status: 'cancelled', message: "L'enregistrement a été annulé." } });
        /** @type {HTMLElement} */ (document.querySelector('[data-intro-start]')).click();
        /** @type {HTMLInputElement} */ (document.getElementById('strong-auth-passkey-label')).value = 'Téléphone';
        /** @type {HTMLElement} */ (document.querySelector('[data-key-create]')).click();
        await flush();
        expect(step('key').hidden).toBe(false);
        expect(document.getElementById('strong-auth-passkey-error')?.textContent).toBe("L'enregistrement a été annulé.");
    });
});
