/*!
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

// Isolated JavaScript unit test — jsdom-simulated DOM only. No real
// service worker, PushManager, WebAuthn or network: all mocked below.
// Exercises the REAL implementations in public/assets/js/welcome-dialog.js,
// public/assets/js/push-subscribe.js and public/assets/js/passkey-register.js
// (imported, never reimplemented).
//
// Focus: the decision and the answer (ARCHITECTURE.md §8.111, #1810).
// Whether the dialog opens at all is the half of the feature the server
// cannot make, it is made synchronously so that help-discovery.js can read
// it, and each of its "no" answers looks like a perfectly working page.
// The answer is the other half: only what was presented and neither
// configured nor stopped by a failure may be sent as declined.
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

const PASSKEY_SECTION =
    '<section data-welcome-proposal="passkey">' +
    '  <div data-welcome-passkey-form>' +
    '    <input type="text" id="welcome-passkey-label" value="Mon appareil">' +
    '    <div class="d-none" id="welcome-passkey-label-error"></div>' +
    '    <button type="button" data-welcome-passkey-action>Configurer une clé numérique</button>' +
    '  </div>' +
    '  <output class="d-none" data-welcome-passkey-success></output>' +
    '  <output class="d-none" data-welcome-passkey-cancelled></output>' +
    '  <output class="d-none" data-welcome-passkey-stale></output>' +
    '  <p class="d-none" data-welcome-passkey-error role="alert"></p>' +
    '</section>';

const PUSH_SECTION =
    '<section data-welcome-proposal="push" data-vapid-public-key="dGVzdA">' +
    '  <button type="button" data-welcome-push-action>Activer les notifications</button>' +
    '  <output class="d-none" data-welcome-push-success></output>' +
    '  <output class="d-none" data-welcome-push-denied></output>' +
    '  <p class="d-none" data-welcome-push-error role="alert"></p>' +
    '</section>';

/** The markup partials/welcome_dialog.html.twig renders. */
function renderDialog({ passkey = true, push = true } = {}) {
    document.body.innerHTML =
        '<div class="modal" id="welcome-modal">' +
        (passkey ? PASSKEY_SECTION : '') +
        (push ? PUSH_SECTION : '') +
        '  <p data-welcome-scope></p>' +
        '  <button type="button" class="d-none" data-welcome-done>Terminé</button>' +
        '  <button type="button" data-welcome-later>Plus tard</button>' +
        '</div>';
}

const CREDENTIAL = {
    id: 'cred-abc',
    type: 'public-key',
    rawId: Uint8Array.from([10, 11]).buffer,
    response: {
        attestationObject: Uint8Array.from([20]).buffer,
        clientDataJSON: Uint8Array.from([30]).buffer,
    },
};

function jsonResponse(body, status = 200) {
    return Promise.resolve({ ok: status < 400, status, json: () => Promise.resolve(body) });
}

const $ = (selector) => document.querySelector(selector);
const visible = (selector) => !$(selector).classList.contains('d-none');
const click = (selector) => $(selector).dispatchEvent(new Event('click'));
const close = () => $('#welcome-modal').dispatchEvent(new Event('hidden.bs.modal'));

describe('welcome-dialog.js — « Bienvenue dans votre application ! »', () => {
    let subscribe;
    let requestPermission;
    let create;
    let modalShow;
    /** What the server answers, per URL. */
    let answers;

    beforeEach(async () => {
        vi.resetModules();
        renderDialog();

        subscribe = vi.fn(() => Promise.resolve({
            toJSON: () => ({ endpoint: 'https://push.example/abc', keys: { auth: 'a', p256dh: 'p' } }),
        }));
        requestPermission = vi.fn(() => Promise.resolve('granted'));
        global.Notification = { permission: 'default', requestPermission };
        global.PushManager = function () {};
        Object.defineProperty(navigator, 'serviceWorker', {
            configurable: true,
            value: { ready: Promise.resolve({ pushManager: { getSubscription: () => Promise.resolve(null), subscribe } }) },
        });

        window.PublicKeyCredential = function () {};
        create = vi.fn(() => Promise.resolve(CREDENTIAL));
        Object.defineProperty(navigator, 'credentials', { configurable: true, value: { create } });

        // Installed application, everywhere but iOS Safari.
        window.matchMedia = vi.fn(() => ({ matches: true }));

        answers = {
            '/account/passkey/register-options': () => jsonResponse({ challenge: 'AQID', user: { id: 'BAUG' } }),
            '/account/passkey/register': () => jsonResponse({ success: true }),
            '/api/push-subscription': () => jsonResponse({ success: true }),
            '/api/welcome/answer': () => jsonResponse({ success: true }),
        };
        global.fetch = vi.fn((url) => answers[String(url)]());

        modalShow = vi.fn();
        window.bootstrap = {
            Modal: {
                getOrCreateInstance: () => ({ show: modalShow, hide: () => {} }),
                getInstance: () => ({ show: modalShow, hide: () => {} }),
            },
        };

        // The real toolboxes — base.html.twig guarantees this load order.
        await import('../../public/assets/js/api.js');
        await import('../../public/assets/js/push-subscribe.js');
        await import('../../public/assets/js/passkey-register.js');
    });

    afterEach(() => {
        delete window.PublicKeyCredential;
    });

    async function load() {
        await import('../../public/assets/js/welcome-dialog.js');
    }

    /** The `declined` list of the one answer sent, or null when none was. */
    function declined() {
        const call = global.fetch.mock.calls.find(([url]) => url === '/api/welcome/answer');
        return call ? JSON.parse(call[1].body).declined : null;
    }

    function answerCount() {
        return global.fetch.mock.calls.filter(([url]) => url === '/api/welcome/answer').length;
    }

    // --- The decision --------------------------------------------------

    it('opens in the installed application with both proposals', async () => {
        await load();

        expect(window.ScoutMagicWelcome.showing).toBe(true);
        expect(modalShow).toHaveBeenCalled();
        expect($('[data-welcome-proposal="passkey"]')).not.toBeNull();
        expect($('[data-welcome-proposal="push"]')).not.toBeNull();
    });

    it('stays shut in an ordinary browser tab', async () => {
        window.matchMedia = vi.fn(() => ({ matches: false }));
        await load();

        expect(window.ScoutMagicWelcome.showing).toBe(false);
        expect(modalShow).not.toHaveBeenCalled();
    });

    // iOS Safari has no display-mode media query, and navigator.standalone
    // is the only signal there.
    it('opens on an iPhone, where only navigator.standalone says so', async () => {
        window.matchMedia = vi.fn(() => ({ matches: false }));
        Object.defineProperty(window.navigator, 'standalone', { configurable: true, value: true });
        await load();

        expect(window.ScoutMagicWelcome.showing).toBe(true);

        Object.defineProperty(window.navigator, 'standalone', { configurable: true, value: undefined });
    });

    it.each(['granted', 'denied'])(
        'drops the push proposal once this device decided (%s) and keeps the key',
        async (permission) => {
            global.Notification.permission = permission;
            await load();

            expect(window.ScoutMagicWelcome.showing).toBe(true);
            expect($('[data-welcome-proposal="push"]')).toBeNull();
            expect($('[data-welcome-proposal="passkey"]')).not.toBeNull();
        }
    );

    it('drops the key proposal on a browser without WebAuthn — absent, not greyed out', async () => {
        delete window.PublicKeyCredential;
        await load();

        expect($('[data-welcome-proposal="passkey"]')).toBeNull();
        expect($('[data-welcome-proposal="push"]')).not.toBeNull();
    });

    it('stays shut when this device can carry out neither proposal', async () => {
        delete window.PublicKeyCredential;
        global.Notification.permission = 'denied';
        await load();

        expect(window.ScoutMagicWelcome.showing).toBe(false);
        expect(modalShow).not.toHaveBeenCalled();
    });

    it('opens with the key alone when the server shipped only that', async () => {
        renderDialog({ push: false });
        await load();

        expect(window.ScoutMagicWelcome.showing).toBe(true);
    });

    it('says "not showing" on a page carrying no dialog at all', async () => {
        document.body.innerHTML = '';
        await load();

        expect(window.ScoutMagicWelcome.showing).toBe(false);
    });

    // --- Declining -----------------------------------------------------

    it('declines both when the dialog is closed untouched', async () => {
        await load();
        close();

        await vi.waitFor(() => expect(declined()).toEqual(['push', 'passkey']));
        expect(subscribe).not.toHaveBeenCalled();
        expect(create).not.toHaveBeenCalled();
    });

    it('declines only what was presented', async () => {
        renderDialog({ push: false });
        await load();
        close();

        await vi.waitFor(() => expect(declined()).toEqual(['passkey']));
    });

    it('sends one answer and one only, whatever closes the dialog twice', async () => {
        await load();
        close();
        close();

        await vi.waitFor(() => expect(answerCount()).toBe(1));
    });

    it('sends the same answer once more when it did not arrive', async () => {
        let calls = 0;
        answers['/api/welcome/answer'] = () => (++calls === 1 ? jsonResponse({}, 503) : jsonResponse({ success: true }));
        renderDialog({ push: false });
        await load();
        close();

        await vi.waitFor(() => expect(answerCount()).toBe(2));
        const bodies = global.fetch.mock.calls
            .filter(([url]) => url === '/api/welcome/answer')
            .map(([, init]) => JSON.parse(init.body).declined);
        expect(bodies).toEqual([['passkey'], ['passkey']]);
    });

    // --- Connexion simplifiée ------------------------------------------

    it('does not decline a key whose ceremony is still under way when the dialog closes', async () => {
        /** @type {(value: unknown) => void} */
        let releaseOptions = () => {};
        answers['/account/passkey/register-options'] = () => new Promise((resolve) => {
            releaseOptions = () => resolve(jsonResponse({ error: 'Le serveur ne répond pas.' }, 500));
        });
        renderDialog({ push: false });
        await load();
        click('[data-welcome-passkey-action]');
        await vi.waitFor(() => expect(global.fetch.mock.calls.some(([url]) => url === '/account/passkey/register-options')).toBe(true));

        close();
        await vi.waitFor(() => expect(declined()).toEqual([]));

        releaseOptions(undefined);
        await vi.waitFor(() => expect(visible('[data-welcome-passkey-error]')).toBe(true));
        expect(answerCount()).toBe(1);
    });

    it('drops the key proposal on a device with no built-in authenticator, and never declines it', async () => {
        window.PublicKeyCredential.isUserVerifyingPlatformAuthenticatorAvailable = () => Promise.resolve(false);
        await load();

        await vi.waitFor(() => expect($('[data-welcome-proposal="passkey"]')).toBeNull());
        expect($('[data-welcome-proposal="push"]')).not.toBeNull();

        close();
        await vi.waitFor(() => expect(declined()).toEqual(['push']));
    });

    it('never opens when the key was its only proposal and the device has no built-in authenticator', async () => {
        window.PublicKeyCredential.isUserVerifyingPlatformAuthenticatorAvailable = () => Promise.resolve(false);
        renderDialog({ push: false });
        await load();

        expect(await window.ScoutMagicWelcome.opened).toBe(false);
        expect(window.ScoutMagicWelcome.showing).toBe(false);
        expect(modalShow).not.toHaveBeenCalled();
        expect(answerCount()).toBe(0);
    });

    it('asks the device before opening, so nothing has to be closed mid-fade', async () => {
        /** @type {(value: boolean) => void} */
        let answer = () => {};
        window.PublicKeyCredential.isUserVerifyingPlatformAuthenticatorAvailable = () => new Promise((resolve) => { answer = resolve; });
        await load();

        expect(window.ScoutMagicWelcome.showing).toBe(true);
        expect(modalShow).not.toHaveBeenCalled();

        answer(true);
        expect(await window.ScoutMagicWelcome.opened).toBe(true);
        expect(modalShow).toHaveBeenCalled();
    });

    it('registers the key with its name and does not decline it', async () => {
        await load();
        $('#welcome-passkey-label').value = 'Téléphone de Camille';
        click('[data-welcome-passkey-action]');

        await vi.waitFor(() => expect(visible('[data-welcome-passkey-success]')).toBe(true));
        const register = global.fetch.mock.calls.find(([url]) => url === '/account/passkey/register');
        expect(JSON.parse(register[1].body).device_label).toBe('Téléphone de Camille');
        expect(visible('[data-welcome-passkey-form]')).toBe(false);
        // The other proposal is still there to take.
        expect(visible('[data-welcome-later]')).toBe(true);

        close();
        await vi.waitFor(() => expect(declined()).toEqual(['push']));
    });

    it('asks for a name before anything, and a close then declines the untouched proposal', async () => {
        renderDialog({ push: false });
        await load();
        $('#welcome-passkey-label').value = '   ';
        click('[data-welcome-passkey-action]');

        await vi.waitFor(() => expect(visible('#welcome-passkey-label-error')).toBe(true));
        expect(create).not.toHaveBeenCalled();
        expect(visible('[data-welcome-passkey-form]')).toBe(true);

        close();
        await vi.waitFor(() => expect(declined()).toEqual(['passkey']));
    });

    it('keeps the proposal open after a cancelled prompt — and a close then declines it', async () => {
        create.mockImplementation(() => Promise.reject(Object.assign(new Error('x'), { name: 'NotAllowedError' })));
        renderDialog({ push: false });
        await load();
        click('[data-welcome-passkey-action]');

        await vi.waitFor(() => expect(visible('[data-welcome-passkey-cancelled]')).toBe(true));
        expect(visible('[data-welcome-passkey-form]')).toBe(true);

        close();
        await vi.waitFor(() => expect(declined()).toEqual(['passkey']));
    });

    it('never sends a technical failure as a refusal', async () => {
        answers['/account/passkey/register'] = () => jsonResponse({ success: false, error: 'Le délai est dépassé.' });
        renderDialog({ push: false });
        await load();
        click('[data-welcome-passkey-action]');

        await vi.waitFor(() => expect(visible('[data-welcome-passkey-error]')).toBe(true));
        expect($('[data-welcome-passkey-error]').textContent).toBe('Le délai est dépassé.');

        close();
        await vi.waitFor(() => expect(declined()).toEqual([]));
    });

    /**
     * The maintainer's decision on #1810: no re-authentication from the
     * dialog. The reader is told the key comes back at the next sign-in,
     * nothing is recorded, and no login page is opened.
     */
    it('explains an old sign-in without sending the reader to log in again', async () => {
        answers['/account/passkey/register-options'] = () => jsonResponse({
            success: false,
            error: 'Pour votre sécurité, cette action demande une connexion de moins de 10 minutes.',
            reauth_url: '/login?return=%2Faccount&reauth=1',
        }, 403);
        renderDialog({ push: false });
        await load();
        click('[data-welcome-passkey-action]');

        await vi.waitFor(() => expect(visible('[data-welcome-passkey-stale]')).toBe(true));
        expect(create).not.toHaveBeenCalled();
        expect(visible('[data-welcome-passkey-form]')).toBe(false);
        // Nothing left to configure here: « Terminé » alone.
        expect(visible('[data-welcome-done]')).toBe(true);
        expect(visible('[data-welcome-later]')).toBe(false);

        close();
        await vi.waitFor(() => expect(declined()).toEqual([]));
    });

    // --- Notifications push --------------------------------------------

    it('subscribes this device and does not decline push', async () => {
        await load();
        click('[data-welcome-push-action]');

        await vi.waitFor(() => expect(visible('[data-welcome-push-success]')).toBe(true));
        expect(subscribe).toHaveBeenCalled();
        // Nothing about the answer is sent before the close.
        expect(answerCount()).toBe(0);

        close();
        await vi.waitFor(() => expect(declined()).toEqual(['passkey']));
    });

    it('swaps « Plus tard » for « Terminé » once both are configured, in either order', async () => {
        await load();
        click('[data-welcome-push-action]');
        await vi.waitFor(() => expect(visible('[data-welcome-push-success]')).toBe(true));
        expect(visible('[data-welcome-done]')).toBe(false);

        click('[data-welcome-passkey-action]');
        await vi.waitFor(() => expect(visible('[data-welcome-passkey-success]')).toBe(true));

        expect(visible('[data-welcome-done]')).toBe(true);
        expect(visible('[data-welcome-later]')).toBe(false);
        expect(visible('[data-welcome-scope]')).toBe(false);

        close();
        await vi.waitFor(() => expect(declined()).toEqual([]));
    });

    it('brings « Plus tard » and its scope back when a proposal reopens after the other settled', async () => {
        /** @type {(error: Error) => void} */
        let cancelPrompt = () => {};
        create.mockImplementation(() => new Promise((resolve, reject) => { cancelPrompt = reject; }));
        await load();

        click('[data-welcome-passkey-action]');
        await vi.waitFor(() => expect(create).toHaveBeenCalled());
        click('[data-welcome-push-action]');
        await vi.waitFor(() => expect(visible('[data-welcome-push-success]')).toBe(true));
        // The key is still under way: nothing to swap yet.
        expect(visible('[data-welcome-done]')).toBe(false);

        cancelPrompt(Object.assign(new Error('x'), { name: 'NotAllowedError' }));
        await vi.waitFor(() => expect(visible('[data-welcome-passkey-cancelled]')).toBe(true));
        expect(visible('[data-welcome-later]')).toBe(true);
        expect(visible('[data-welcome-scope]')).toBe(true);
        expect(visible('[data-welcome-done]')).toBe(false);
    });

    /**
     * A refusal by the device is remembered by the device; the account is
     * not told « Plus tard », so a second device may still be asked.
     */
    it('explains a permission the device refused without declining push for the account', async () => {
        requestPermission.mockResolvedValue('denied');
        renderDialog({ passkey: false });
        await load();
        click('[data-welcome-push-action]');

        await vi.waitFor(() => expect(visible('[data-welcome-push-denied]')).toBe(true));
        expect(visible('[data-welcome-push-error]')).toBe(false);
        expect(subscribe).not.toHaveBeenCalled();

        close();
        await vi.waitFor(() => expect(declined()).toEqual([]));
    });

    it('shows the error notice when the subscription could not be registered, and records nothing', async () => {
        answers['/api/push-subscription'] = () => jsonResponse({}, 500);
        renderDialog({ passkey: false });
        await load();
        click('[data-welcome-push-action]');

        await vi.waitFor(() => expect(visible('[data-welcome-push-error]')).toBe(true));
        expect(visible('[data-welcome-push-success]')).toBe(false);

        close();
        await vi.waitFor(() => expect(declined()).toEqual([]));
    });
});

describe('help-discovery.js stands down for the welcome dialog', () => {
    beforeEach(() => {
        vi.resetModules();
        document.body.innerHTML =
            '<div class="modal" id="help-discovery-modal">' +
            '  <p data-discovery-position></p>' +
            '  <div data-discovery-card data-discovery-id="installer-application"></div>' +
            '  <button type="button" data-discovery-next></button>' +
            '</div>';
        global.fetch = vi.fn(() => Promise.resolve({ ok: true, status: 200, json: () => Promise.resolve({}) }));
        window.bootstrap = {
            Modal: {
                getOrCreateInstance: () => ({ show: vi.fn(), hide: vi.fn() }),
                getInstance: () => ({ show: vi.fn(), hide: vi.fn() }),
            },
        };
    });

    /**
     * Two modals in a row is what makes people close both without reading
     * either — and the tips one consumes its batch on the way out, so the
     * cost of getting this wrong is a tip nobody ever read being marked
     * as read.
     */
    it('shows no tip and consumes nothing while the welcome dialog is opening', async () => {
        window.ScoutMagicWelcome = { showing: true, opened: Promise.resolve(true) };

        await import('../../public/assets/js/help-discovery.js');
        await Promise.resolve();
        document.getElementById('help-discovery-modal').dispatchEvent(new Event('hidden.bs.modal'));

        expect(document.querySelector('[data-discovery-position]').textContent).toBe('');
        expect(global.fetch).not.toHaveBeenCalled();
    });

    it('shows its tips after all when the welcome dialog decided not to open', async () => {
        window.ScoutMagicWelcome = { showing: true, opened: Promise.resolve(false) };

        await import('../../public/assets/js/help-discovery.js');

        await vi.waitFor(() => expect(document.querySelector('[data-discovery-position]').textContent).toBe('1 / 1'));
    });

    it('shows its tips as usual when the welcome dialog is not opening', async () => {
        window.ScoutMagicWelcome = { showing: false, opened: Promise.resolve(false) };

        await import('../../public/assets/js/help-discovery.js');

        expect(document.querySelector('[data-discovery-position]').textContent).toBe('1 / 1');
    });
});
