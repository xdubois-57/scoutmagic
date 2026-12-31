// @vitest-environment jsdom
//
// public/assets/js/account-strong-auth.js — the « Connexion renforcée »
// switch of « Mon compte › Sécurité » (issue #2261): it submits its form,
// never shows a state the server has not confirmed, and leaves a greyed
// (required) switch alone.

import { beforeEach, describe, expect, it, vi } from 'vitest';

async function boot(html) {
    document.body.innerHTML = html;
    vi.resetModules();
    await import('../../public/assets/js/account-strong-auth.js');
}

const toggle = () => /** @type {HTMLInputElement} */ (document.querySelector('input[role="switch"]'));

beforeEach(() => {
    vi.restoreAllMocks();
});

describe('account-strong-auth.js', () => {
    it('hides the plain button and submits the form from the switch', async () => {
        await boot(`<form data-strong-auth-switch><input type="checkbox" role="switch">
            <button type="submit" data-strong-auth-fallback>Activer</button></form>`);
        const form = /** @type {HTMLFormElement} */ (document.querySelector('form'));
        const submit = vi.spyOn(form, 'requestSubmit').mockImplementation(() => {});

        expect(/** @type {HTMLElement} */ (document.querySelector('[data-strong-auth-fallback]')).hidden).toBe(true);
        toggle().click();

        expect(submit).toHaveBeenCalledOnce();
        expect(toggle().checked).toBe(false);
    });

    it('stays on until the confirmation is given', async () => {
        await boot(`<form data-strong-auth-switch><input type="checkbox" role="switch" checked></form>`);
        const form = /** @type {HTMLFormElement} */ (document.querySelector('form'));
        vi.spyOn(form, 'requestSubmit').mockImplementation(() => {});

        toggle().click();

        expect(toggle().checked).toBe(true);
    });

    it('leaves a required switch alone', async () => {
        await boot(`<div><input type="checkbox" role="switch" checked disabled></div>`);
        expect(toggle().checked).toBe(true);
        expect(toggle().disabled).toBe(true);
    });
});
