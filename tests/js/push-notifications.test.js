// Isolated JavaScript unit test — jsdom-simulated DOM only. No real
// service worker, PushManager or network: all mocked below. Exercises the
// REAL implementations in public/assets/js/push-notifications.js and the
// public/assets/js/push-subscribe.js it drives (imported below, never
// reimplemented here).
//
// Focus: aria-checked stays in sync with .checked through every path that
// sets .checked WITHOUT the browser firing a native 'change' event —
// public/assets/js/nav.js's delegated listener can't see those (SonarCloud
// Web:S6807). The user-driven case (a real click firing 'change') is
// covered by tests/js/nav.test.js instead.
import { beforeEach, describe, expect, it, vi } from 'vitest';

describe('push-notifications.js — aria-checked stays in sync on programmatic .checked changes', () => {
    let getSubscription;
    let subscribe;
    let requestPermission;

    beforeEach(async () => {
        vi.resetModules();
        document.body.innerHTML =
            '<input id="push-toggle" type="checkbox" role="switch" aria-checked="false" data-vapid-public-key="dGVzdA">' +
            '<p id="push-denied-notice" class="d-none"></p>' +
            '<p id="push-error-notice" class="d-none"></p>';

        window.ScoutMagicNav = {
            syncSwitchAriaChecked(input) {
                input.setAttribute('aria-checked', input.checked ? 'true' : 'false');
            },
        };

        getSubscription = vi.fn(() => Promise.resolve(null));
        subscribe = vi.fn(() => Promise.resolve({ toJSON: () => ({ endpoint: 'e', keys: { auth: 'a', p256dh: 'p' } }) }));
        requestPermission = vi.fn(() => Promise.resolve('granted'));

        global.Notification = { permission: 'default', requestPermission };
        global.PushManager = function () {};
        Object.defineProperty(navigator, 'serviceWorker', {
            configurable: true,
            value: { ready: Promise.resolve({ pushManager: { getSubscription, subscribe } }) },
        });
        global.fetch = vi.fn(() => Promise.resolve({ ok: true, status: 200, json: () => Promise.resolve({ success: true }) }));

        // The real fetch toolbox and the real subscribe toolbox —
        // push-notifications.js is the « Mon compte » switch over
        // window.ScoutMagicPush (public/assets/js/push-subscribe.js,
        // shared with the installed application's invitation, see
        // ARCHITECTURE.md §8.111) and posts through window.ScoutMagicApi.
        // base.html.twig guarantees this load order in production.
        await import('../../public/assets/js/api.js');
        await import('../../public/assets/js/push-subscribe.js');
    });

    it('reflects "no subscription" on load with aria-checked kept in sync (no native change event fires here)', async () => {
        await import('../../public/assets/js/push-notifications.js');
        const toggle = document.getElementById('push-toggle');
        await vi.waitFor(() => expect(getSubscription).toHaveBeenCalled());
        await vi.waitFor(() => expect(toggle.getAttribute('aria-checked')).toBe('false'));
        expect(toggle.checked).toBe(false);
    });

    it('reverts to unchecked with aria-checked in sync when the browser denies permission', async () => {
        requestPermission.mockResolvedValue('denied');
        await import('../../public/assets/js/push-notifications.js');
        const toggle = document.getElementById('push-toggle');
        await vi.waitFor(() => expect(getSubscription).toHaveBeenCalled());

        toggle.checked = true;
        toggle.dispatchEvent(new Event('change'));

        await vi.waitFor(() => expect(document.getElementById('push-denied-notice').classList.contains('d-none')).toBe(false));
        expect(toggle.checked).toBe(false);
        expect(toggle.getAttribute('aria-checked')).toBe('false');
    });

    it('reverts to unchecked with aria-checked in sync when the server rejects the subscription', async () => {
        global.fetch = vi.fn(() => Promise.resolve({ ok: true, status: 200, json: () => Promise.resolve({ success: false }) }));
        await import('../../public/assets/js/push-notifications.js');
        const toggle = document.getElementById('push-toggle');
        await vi.waitFor(() => expect(getSubscription).toHaveBeenCalled());

        toggle.checked = true;
        toggle.dispatchEvent(new Event('change'));

        await vi.waitFor(() => expect(document.getElementById('push-error-notice').classList.contains('d-none')).toBe(false));
        expect(toggle.checked).toBe(false);
        expect(toggle.getAttribute('aria-checked')).toBe('false');
    });
    // Issue #1531: a browser can still hold a subscription the server has
    // dropped (« Déconnecter partout », a reset, « Retirer » in the list).
    // With no device on record, the switch says off.
    it('reads as off when the server holds no device for the account, whatever the browser holds', async () => {
        getSubscription.mockResolvedValue({ endpoint: 'https://push.example/stale' });
        document.body.insertAdjacentHTML('beforeend', '<h3 id="push-devices-title" data-push-device-count="0"></h3>');
        await import('../../public/assets/js/push-notifications.js');
        const toggle = document.getElementById('push-toggle');
        await vi.waitFor(() => expect(getSubscription).toHaveBeenCalled());
        await vi.waitFor(() => expect(toggle.getAttribute('aria-checked')).toBe('false'));
        expect(toggle.checked).toBe(false);
    });

    it('reads as on when the browser is subscribed and the server holds a device', async () => {
        getSubscription.mockResolvedValue({ endpoint: 'https://push.example/live' });
        document.body.insertAdjacentHTML('beforeend', '<h3 id="push-devices-title" data-push-device-count="1"></h3>');
        await import('../../public/assets/js/push-notifications.js');
        const toggle = document.getElementById('push-toggle');
        await vi.waitFor(() => expect(toggle.checked).toBe(true));
        expect(toggle.getAttribute('aria-checked')).toBe('true');
    });
});
