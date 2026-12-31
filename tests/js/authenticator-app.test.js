// @vitest-environment jsdom
//
// public/assets/js/authenticator-app.js — the three steps of
// /account/authenticator-app (issue #2261): one at a time, the code step
// again after a wrong code, the QR code on a computer and the
// otpauth:// button on a phone, and « Copier » only where it can copy.

import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

function page(startStep = 'install') {
    document.body.innerHTML = `
        <div id="authenticator-app-setup" data-start-step="${startStep}">
            <section data-setup-step="install"><button type="button" data-setup-next="add">C'est fait</button></section>
            <section data-setup-step="add">
                <div data-setup-device="desktop">QR</div>
                <div data-setup-device="phone">Bouton</div>
                <code id="authenticator-app-key">ABCD EFGH</code>
                <button type="button" data-setup-copy="authenticator-app-key" hidden>Copier</button>
                <button type="button" data-setup-next="code">Continuer</button>
            </section>
            <section data-setup-step="code"><input id="authenticator-app-code">
                <button type="button" data-setup-next="add">Étape précédente</button></section>
        </div>`;
}

const step = (name) => /** @type {HTMLElement} */ (document.querySelector(`[data-setup-step="${name}"]`));
const device = (name) => /** @type {HTMLElement} */ (document.querySelector(`[data-setup-device="${name}"]`));
const copy = () => /** @type {HTMLButtonElement} */ (document.querySelector('[data-setup-copy]'));

/** @param {boolean} coarse */
async function boot(coarse = false) {
    window.matchMedia = vi.fn(() => ({ matches: coarse }));
    vi.resetModules();
    await import('../../public/assets/js/authenticator-app.js');
}

beforeEach(() => {
    vi.restoreAllMocks();
    document.body.innerHTML = '';
});

afterEach(() => {
    Object.defineProperty(navigator, 'clipboard', { configurable: true, value: undefined });
});

describe('authenticator-app.js', () => {
    it('shows the first step only', async () => {
        page();
        await boot();
        expect(step('install').hidden).toBe(false);
        expect(step('add').hidden).toBe(true);
        expect(step('code').hidden).toBe(true);
    });

    it('goes back to the code step, focused, after a wrong code', async () => {
        page('code');
        await boot();
        expect(step('code').hidden).toBe(false);
        expect(step('install').hidden).toBe(true);
        expect(document.activeElement).toBe(document.getElementById('authenticator-app-code'));
    });

    it('moves between steps', async () => {
        page();
        await boot();
        /** @type {HTMLElement} */ (step('install').querySelector('[data-setup-next]')).click();
        expect(step('add').hidden).toBe(false);
        expect(step('install').hidden).toBe(true);
        /** @type {HTMLElement} */ (step('add').querySelector('[data-setup-next]')).click();
        expect(step('code').hidden).toBe(false);
    });

    it('stays on a step whose required field is empty, and says so', async () => {
        document.body.innerHTML = `
            <div id="authenticator-app-setup">
                <section data-setup-step="password">
                    <input type="password" id="a" required><input type="password" id="b" required>
                    <button type="button" data-setup-next="install">Continuer</button>
                </section>
                <section data-setup-step="install"><button type="button" data-setup-next="password">Retour</button></section>
            </div>`;
        await boot();
        const next = /** @type {HTMLButtonElement} */ (document.querySelector('[data-setup-next="install"]'));
        const first = /** @type {HTMLInputElement} */ (document.getElementById('a'));
        const second = /** @type {HTMLInputElement} */ (document.getElementById('b'));
        const reported = vi.spyOn(first, 'reportValidity');

        next.click();
        expect(step('password').hidden).toBe(false);
        expect(reported).toHaveBeenCalled();

        first.value = 'Un-mot-de-passe-1';
        second.value = 'Un-autre-mot-2';
        next.click();
        expect(step('password').hidden).toBe(false);
        expect(second.validationMessage).toBe('Les deux mots de passe diffèrent.');

        second.value = first.value;
        next.click();
        expect(step('install').hidden).toBe(false);
    });

    it('goes back without asking for the step it leaves', async () => {
        page('code');
        document.getElementById('authenticator-app-code')?.setAttribute('required', '');
        await boot();

        /** @type {HTMLButtonElement} */ (document.querySelector('[data-setup-step="code"] button')).click();

        expect(step('add').hidden).toBe(false);
    });

    it('shows the QR code on a computer', async () => {
        page();
        await boot(false);
        expect(device('desktop').hidden).toBe(false);
        expect(device('phone').hidden).toBe(true);
    });

    it('shows the button on a phone', async () => {
        page();
        await boot(true);
        expect(device('desktop').hidden).toBe(true);
        expect(device('phone').hidden).toBe(false);
    });

    it('keeps « Copier » hidden without the Clipboard API', async () => {
        page();
        Object.defineProperty(navigator, 'clipboard', { configurable: true, value: undefined });
        await boot();
        expect(copy().hidden).toBe(true);
    });

    it('copies the key without its spaces', async () => {
        page();
        const writeText = vi.fn(() => Promise.resolve());
        Object.defineProperty(navigator, 'clipboard', { configurable: true, value: { writeText } });
        await boot();
        expect(copy().hidden).toBe(false);
        copy().click();
        expect(writeText).toHaveBeenCalledWith('ABCDEFGH');
        await vi.waitFor(() => expect(copy().textContent).toBe('Copié'));
    });
});
