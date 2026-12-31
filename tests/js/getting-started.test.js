/*!
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

// Isolated JavaScript unit test — jsdom-simulated DOM only. No real
// service worker, PushManager, WebAuthn or install prompt: all mocked
// below. Exercises the REAL implementations in
// public/assets/js/getting-started.js, public/assets/js/push-subscribe.js
// and public/assets/js/passkey-register.js (imported, never reimplemented).
//
// Focus: the device half of the « Bien démarrer dans votre unité » card
// (ARCHITECTURE.md §8.131, #1812). A line this device cannot carry out is
// removed, never greyed out; the card shows exactly while a line is left;
// and nothing here opens a prompt that the reader did not press for.
import { beforeEach, describe, expect, it, vi } from 'vitest';

/** The markup partials/getting_started_card.html.twig renders. */
function renderCard({ passkey = true, push = true, accountLine = false } = {}) {
    document.body.innerHTML =
        '<section data-getting-started' + (accountLine ? '' : ' hidden') + '>' +
        '  <ul>' +
        '    <li data-getting-started-step="install" hidden>' +
        '      <button type="button" data-getting-started-install hidden>Installer</button>' +
        '      <a href="/aide/installer-application" data-getting-started-install-help hidden>Voir comment faire</a>' +
        '    </li>' +
        (passkey ? '<li data-getting-started-step="passkey" hidden><a href="/account/security#account-passkeys">Configurer</a></li>' : '') +
        (push ? '<li data-getting-started-step="push" data-vapid-public-key="dGVzdA" hidden><a href="/account/notifications#account-notifications">Activer</a></li>' : '') +
        (accountLine ? '<li data-getting-started-step="calendar"><a href="/calendar#calendar-subscribe">Voir comment faire</a></li>' : '') +
        '  </ul>' +
        '</section>';
}

const $ = (selector) => document.querySelector(selector);
const line = (step) => $('[data-getting-started-step="' + step + '"]');
const cardShown = () => !$('[data-getting-started]').hidden;
/** Lets the key check (a promise) settle. */
const settle = () => new Promise((resolve) => setTimeout(resolve, 0));

/** A Chromium install prompt, as `beforeinstallprompt` carries it. */
function installPromptEvent(outcome) {
    const event = new Event('beforeinstallprompt', { cancelable: true });
    event.prompt = vi.fn(() => Promise.resolve());
    event.userChoice = Promise.resolve({ outcome, platform: 'web' });
    return event;
}

describe('getting-started.js — « Bien démarrer dans votre unité »', () => {
    let platformAuthenticator;

    beforeEach(async () => {
        vi.resetModules();
        renderCard();
        delete window.ScoutMagicWelcome;

        global.Notification = { permission: 'default', requestPermission: vi.fn() };
        global.PushManager = function () {};
        Object.defineProperty(navigator, 'serviceWorker', { configurable: true, value: { ready: new Promise(() => {}) } });

        platformAuthenticator = true;
        window.PublicKeyCredential = function () {};
        window.PublicKeyCredential.isUserVerifyingPlatformAuthenticatorAvailable = () => Promise.resolve(platformAuthenticator);
        Object.defineProperty(navigator, 'credentials', { configurable: true, value: { create: vi.fn() } });

        // An ordinary browser tab, on a browser that is not iOS Safari.
        window.matchMedia = vi.fn(() => ({ matches: false }));
        Object.defineProperty(navigator, 'standalone', { configurable: true, value: undefined });

        await import('../../public/assets/js/push-subscribe.js');
        await import('../../public/assets/js/passkey-register.js');
    });

    async function load() {
        await import('../../public/assets/js/getting-started.js');
        await settle();
    }

    describe('the digital key', () => {
        it('is shown when the browser can create a key with a built-in authenticator', async () => {
            await load();

            expect(line('passkey').hidden).toBe(false);
            expect(cardShown()).toBe(true);
        });

        it('is removed on a device with no built-in authenticator', async () => {
            platformAuthenticator = false;

            await load();

            expect(line('passkey')).toBeNull();
        });

        it('is removed when the browser cannot create a key at all', async () => {
            delete window.PublicKeyCredential;

            await load();

            expect(line('passkey')).toBeNull();
        });
    });

    describe('the notifications', () => {
        it('are shown while this device has neither granted nor refused them', async () => {
            await load();

            expect(line('push').hidden).toBe(false);
        });

        it.each(['granted', 'denied'])('are removed once this device answered « %s »', async (permission) => {
            global.Notification.permission = permission;

            await load();

            expect(line('push')).toBeNull();
        });

        it('are removed where Web Push does not exist', async () => {
            delete global.PushManager;

            await load();

            expect(line('push')).toBeNull();
        });
    });

    describe('installing the application', () => {
        it('is removed inside the installed application', async () => {
            window.matchMedia = vi.fn(() => ({ matches: true }));

            await load();

            expect(line('install')).toBeNull();
        });

        it('is removed inside the application installed from iOS Safari', async () => {
            Object.defineProperty(navigator, 'standalone', { configurable: true, value: true });

            await load();

            expect(line('install')).toBeNull();
        });

        it('stays hidden where the browser announced nothing: installing cannot be promised there', async () => {
            await load();

            expect(line('install').hidden).toBe(true);
        });

        it('offers the help page on iOS Safari, whose installation is manual', async () => {
            Object.defineProperty(navigator, 'standalone', { configurable: true, value: false });

            await load();

            expect(line('install').hidden).toBe(false);
            expect($('[data-getting-started-install-help]').hidden).toBe(false);
            expect($('[data-getting-started-install]').hidden).toBe(true);
        });

        it('offers the browser\'s own prompt once the browser announced it, and shows it only on a click', async () => {
            await load();
            const event = installPromptEvent('accepted');

            window.dispatchEvent(event);

            expect(event.defaultPrevented).toBe(true);
            expect(event.prompt).not.toHaveBeenCalled();
            expect(line('install').hidden).toBe(false);
            expect($('[data-getting-started-install]').hidden).toBe(false);

            $('[data-getting-started-install]').dispatchEvent(new Event('click'));
            await settle();

            expect(event.prompt).toHaveBeenCalledTimes(1);
            expect(line('install')).toBeNull();
        });

        it('hides the spent prompt when the reader dismissed it', async () => {
            await load();
            const event = installPromptEvent('dismissed');
            window.dispatchEvent(event);

            $('[data-getting-started-install]').dispatchEvent(new Event('click'));
            await settle();

            expect(line('install').hidden).toBe(true);
            expect($('[data-getting-started-install]').hidden).toBe(true);
        });

        it('leaves once the application was installed some other way', async () => {
            await load();
            window.dispatchEvent(installPromptEvent('accepted'));

            window.dispatchEvent(new Event('appinstalled'));

            expect(line('install')).toBeNull();
        });
    });

    describe('next to the welcome dialog', () => {
        /** The dialog as welcome-dialog.js leaves it: only the proposals it kept. */
        function welcome(opened, proposals) {
            document.body.insertAdjacentHTML('beforeend', '<div id="welcome-modal">' +
                proposals.map((p) => '<section data-welcome-proposal="' + p + '"></section>').join('') + '</div>');
            window.ScoutMagicWelcome = { showing: opened, opened: Promise.resolve(opened) };
        }

        it('leaves to the dialog each proposal it presents on the same page', async () => {
            welcome(true, ['push']);

            await load();

            expect(line('push')).toBeNull();
            expect(line('passkey').hidden).toBe(false);
        });

        it('removes both lines, and the card with them, when the dialog presents both', async () => {
            welcome(true, ['push', 'passkey']);

            await load();

            expect(line('push')).toBeNull();
            expect(line('passkey')).toBeNull();
            expect(cardShown()).toBe(false);
        });

        it('keeps its lines when the dialog decided not to open', async () => {
            welcome(false, ['push', 'passkey']);

            await load();

            expect(line('push').hidden).toBe(false);
            expect(line('passkey').hidden).toBe(false);
        });
    });

    describe('the card', () => {
        it('stays hidden when the device can carry out none of its lines', async () => {
            platformAuthenticator = false;
            global.Notification.permission = 'denied';

            await load();

            expect(cardShown()).toBe(false);
        });

        it('stays shown for a line that does not depend on the device', async () => {
            renderCard({ passkey: false, push: false, accountLine: true });

            await load();

            expect(cardShown()).toBe(true);
        });

        it('appears when the browser announces its install prompt after load', async () => {
            platformAuthenticator = false;
            global.Notification.permission = 'denied';
            await load();
            expect(cardShown()).toBe(false);

            window.dispatchEvent(installPromptEvent('accepted'));

            expect(cardShown()).toBe(true);
        });

        it('asks for no permission and registers no key by itself', async () => {
            await load();

            expect(global.Notification.requestPermission).not.toHaveBeenCalled();
            expect(navigator.credentials.create).not.toHaveBeenCalled();
        });

        it('does nothing on a page without the card', async () => {
            document.body.innerHTML = '<main></main>';

            await expect(load()).resolves.toBeUndefined();
        });
    });
});
