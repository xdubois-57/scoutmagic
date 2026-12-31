/*!
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

// Isolated JavaScript unit test — jsdom only. Exercises the REAL
// public/assets/js/account-anchors.js (imported, never reimplemented):
// an old « Mon compte » address such as /account#account-passkeys is sent
// on to the sub-page that now holds the card (issue #2261, decision D18).
// That each destination really carries the element is checked in PHP,
// against the rendered page (tests/Core/Http/Controller/AccountSubPagesTest.php).
import { beforeEach, describe, expect, it, vi } from 'vitest';

/** @param {string} hash */
async function load(hash) {
    const replace = vi.fn();
    Object.defineProperty(window, 'location', {
        configurable: true,
        value: { hash, pathname: '/account', replace },
    });
    vi.resetModules();
    await import('../../public/assets/js/account-anchors.js');

    return replace;
}

describe('account-anchors.js', () => {
    beforeEach(() => {
        vi.restoreAllMocks();
    });

    it('sends the passkeys card to Sécurité', async () => {
        expect(await load('#account-passkeys')).toHaveBeenCalledWith('/account/security#account-passkeys');
    });

    it('sends the authenticator app card to Sécurité', async () => {
        expect(await load('#account-authenticator-app'))
            .toHaveBeenCalledWith('/account/security#account-authenticator-app');
    });

    it('sends the notifications card to Notifications', async () => {
        expect(await load('#account-notifications'))
            .toHaveBeenCalledWith('/account/notifications#account-notifications');
    });

    it('leaves the Profil page alone without a fragment', async () => {
        expect(await load('')).not.toHaveBeenCalled();
    });

    it('never builds an address from a fragment it does not list', async () => {
        for (const hash of ['#elsewhere', '#//evil.example', '#constructor', '#__proto__', '#toString']) {
            expect(await load(hash)).not.toHaveBeenCalled();
        }
    });
});
