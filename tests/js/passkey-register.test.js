/*!
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

// Isolated JavaScript unit test — jsdom-simulated DOM only. fetch and
// navigator.credentials are mocked (jsdom has no WebAuthn). Exercises the
// REAL public/assets/js/passkey-register.js, the registration ceremony
// shared by « Mon compte » and the welcome dialog (#1810). The « Mon
// compte » behaviour on top of it is pinned by account-passkeys.test.js.
//
// Focus: the status contract. register() never throws, and each caller
// relies on telling the reader's choice ('cancelled'), an old sign-in
// ('reauth') and a fault ('error') apart.
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

function jsonResponse(body, status = 200) {
    return Promise.resolve({ ok: status < 400, status, json: () => Promise.resolve(body) });
}

const CREDENTIAL = {
    id: 'cred-abc',
    type: 'public-key',
    rawId: Uint8Array.from([10, 11, 12]).buffer,
    response: {
        attestationObject: Uint8Array.from([20, 21]).buffer,
        clientDataJSON: Uint8Array.from([30, 31]).buffer,
    },
};

const REAUTH = {
    success: false,
    error: 'Pour votre sécurité, cette action demande une connexion de moins de 10 minutes.',
    reauth_url: '/login?return=%2Faccount&reauth=1',
};

describe('passkey-register.js — the shared registration ceremony', () => {
    let create;
    let answers;

    beforeEach(async () => {
        vi.resetModules();
        document.head.innerHTML = '<meta name="csrf-token" content="tok-123">';
        window.PublicKeyCredential = function () {};
        create = vi.fn(() => Promise.resolve(CREDENTIAL));
        Object.defineProperty(navigator, 'credentials', { configurable: true, value: { create } });
        answers = {
            '/account/passkey/register-options': () => jsonResponse({ challenge: 'AQID', user: { id: 'BAUG' } }),
            '/account/passkey/register': () => jsonResponse({ success: true }),
        };
        global.fetch = vi.fn((url) => answers[String(url)]());

        await import('../../public/assets/js/api.js');
        await import('../../public/assets/js/passkey-register.js');
    });

    afterEach(() => {
        delete window.PublicKeyCredential;
    });

    function registerBody() {
        const call = fetch.mock.calls.find(([url]) => url === '/account/passkey/register');
        return call ? JSON.parse(call[1].body) : null;
    }

    it('says whether this browser can create a key at all', () => {
        expect(window.ScoutMagicPasskeys.isSupported()).toBe(true);
        delete window.PublicKeyCredential;
        expect(window.ScoutMagicPasskeys.isSupported()).toBe(false);
    });

    it('registers, posting the credential base64url-encoded with its name', async () => {
        const result = await window.ScoutMagicPasskeys.register('Téléphone de Camille');

        expect(result).toEqual({ status: 'registered' });
        const options = create.mock.calls[0][0].publicKey;
        expect(new Uint8Array(options.challenge)).toEqual(Uint8Array.from([1, 2, 3]));
        expect(registerBody()).toMatchObject({
            id: 'cred-abc',
            rawId: 'CgsM',
            device_label: 'Téléphone de Camille',
        });
    });

    it.each(['', '   ', '\u200B\u200C\u200D\u2060'])('refuses the name « %s » without asking the server anything', async (name) => {
        const result = await window.ScoutMagicPasskeys.register(name);

        expect(result).toEqual({ status: 'error', message: 'Donnez un nom à cette clé.' });
        expect(create).not.toHaveBeenCalled();
        expect(fetch).not.toHaveBeenCalled();
    });

    it('reads a name from the field, trimmed, and marks a missing one until the reader types', () => {
        document.body.innerHTML = '<input id="name" value="  "><div id="error" class="d-none"></div>';
        const input = document.getElementById('name');
        const error = document.getElementById('error');

        expect(window.ScoutMagicPasskeys.readName(input, error)).toBe('');
        expect(input.classList.contains('is-invalid')).toBe(true);
        expect(input.getAttribute('aria-invalid')).toBe('true');
        expect(error.classList.contains('d-none')).toBe(false);
        expect(document.activeElement).toBe(input);

        input.value = '  Mon téléphone ';
        input.dispatchEvent(new Event('input'));
        expect(input.classList.contains('is-invalid')).toBe(false);
        expect(input.hasAttribute('aria-invalid')).toBe(false);
        expect(error.classList.contains('d-none')).toBe(true);
        expect(window.ScoutMagicPasskeys.readName(input, error)).toBe('Mon téléphone');
    });

    it('reports a closed device prompt as the reader cancelling, not as a fault', async () => {
        create.mockImplementation(() => Promise.reject(Object.assign(new Error('x'), { name: 'NotAllowedError' })));

        const result = await window.ScoutMagicPasskeys.register('Ma clé');

        expect(result.status).toBe('cancelled');
        expect(registerBody()).toBeNull();
    });

    it('reports a key this device already holds as an error with its own sentence', async () => {
        create.mockImplementation(() => Promise.reject(Object.assign(new Error('x'), { name: 'InvalidStateError' })));

        const result = await window.ScoutMagicPasskeys.register('Ma clé');

        expect(result).toEqual({
            status: 'error',
            message: 'Cet appareil possède déjà une clé enregistrée pour ce compte.',
        });
    });

    it.each([
        ['the options', '/account/passkey/register-options'],
        ['the registration', '/account/passkey/register'],
    ])('reports an old sign-in refused at %s as reauth, with the login address', async (_step, url) => {
        answers[url] = () => jsonResponse(REAUTH, 403);

        const result = await window.ScoutMagicPasskeys.register('Ma clé');

        expect(result).toEqual({ status: 'reauth', message: REAUTH.error, reauthUrl: REAUTH.reauth_url });
    });

    it('never hands on a reauth address that is not the login page', async () => {
        answers['/account/passkey/register-options'] = () =>
            jsonResponse({ ...REAUTH, reauth_url: 'https://evil.example/login?x' }, 403);

        const result = await window.ScoutMagicPasskeys.register('Ma clé');

        expect(result.status).toBe('error');
        expect(result.reauthUrl).toBeUndefined();
        expect(create).not.toHaveBeenCalled();
    });

    it('resolves rather than throws when the network dies', async () => {
        global.fetch = vi.fn(() => Promise.reject(new Error('offline')));

        const result = await window.ScoutMagicPasskeys.register('Ma clé');

        expect(result.status).toBe('error');
    });

    it('passes on the server\'s own refusal sentence', async () => {
        answers['/account/passkey/register'] = () => jsonResponse({ success: false, error: 'Clé déjà connue.' });

        const result = await window.ScoutMagicPasskeys.register('Ma clé');

        expect(result).toEqual({ status: 'error', message: 'Clé déjà connue.' });
    });
    it('asks the device whether it has a built-in authenticator', async () => {
        window.PublicKeyCredential.isUserVerifyingPlatformAuthenticatorAvailable = () => Promise.resolve(false);
        expect(await window.ScoutMagicPasskeys.hasPlatformAuthenticator()).toBe(false);

        window.PublicKeyCredential.isUserVerifyingPlatformAuthenticatorAvailable = () => Promise.resolve(true);
        expect(await window.ScoutMagicPasskeys.hasPlatformAuthenticator()).toBe(true);
    });

    it('reads an answer it cannot get as « yes » rather than hide a proposal that may work', async () => {
        delete window.PublicKeyCredential.isUserVerifyingPlatformAuthenticatorAvailable;
        expect(await window.ScoutMagicPasskeys.hasPlatformAuthenticator()).toBe(true);

        window.PublicKeyCredential.isUserVerifyingPlatformAuthenticatorAvailable = () => Promise.reject(new Error('x'));
        expect(await window.ScoutMagicPasskeys.hasPlatformAuthenticator()).toBe(true);
    });
});
