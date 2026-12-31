// @vitest-environment jsdom
//
// public/assets/js/strong-auth-requirement.js — the counter of Membres ›
// Sécurité de la connexion (issue #2261, D7 and D9): the rows of the roles
// ticked add up, and a role saved ticked then unticked announces how many
// accounts get the sign-in link back.

import { describe, expect, it, vi } from 'vitest';

function box(value, saved, counts) {
    return `<input type="checkbox" name="roles[]" value="${value}" ${saved ? 'checked' : ''}
        data-saved="${saved ? '1' : '0'}" data-accounts="${counts[0]}" data-enforced="${counts[1]}"
        data-without-password="${counts[2]}" data-lifted="${counts[3]}">`;
}

async function boot() {
    document.body.innerHTML = `<form data-strong-auth-requirement>
        ${box('chief', true, [10, 4, 3, 8])}
        ${box('admin', false, [5, 2, 1, 5])}
        <strong data-count="accounts"></strong><strong data-count="enforced"></strong>
        <strong data-count="to_guide"></strong><strong data-count="without_password"></strong>
        <p data-lifted-line hidden><strong data-count="lifted"></strong></p>
    </form>`;
    vi.resetModules();
    await import('../../public/assets/js/strong-auth-requirement.js');
}

const text = (key) => document.querySelector(`[data-count="${key}"]`)?.textContent;
const input = (value) => /** @type {HTMLInputElement} */ (document.querySelector(`input[value="${value}"]`));
const liftedLine = () => /** @type {HTMLElement} */ (document.querySelector('[data-lifted-line]'));

describe('strong-auth-requirement.js', () => {
    it('shows the roles saved, with nobody given the link back', async () => {
        await boot();

        expect([text('accounts'), text('enforced'), text('to_guide'), text('without_password')])
            .toEqual(['10', '4', '6', '3']);
        expect(liftedLine().hidden).toBe(true);
    });

    it('adds up the rows of every role ticked', async () => {
        await boot();
        input('admin').click();

        expect([text('accounts'), text('enforced'), text('to_guide'), text('without_password')])
            .toEqual(['15', '6', '9', '4']);
        expect(liftedLine().hidden).toBe(true);
    });

    it('announces the accounts a role unticked gives the link back to', async () => {
        await boot();
        input('chief').click();

        expect(text('accounts')).toBe('0');
        expect(text('lifted')).toBe('8');
        expect(liftedLine().hidden).toBe(false);
    });

    it('announces nothing for a role that was not saved ticked', async () => {
        await boot();
        input('admin').click();
        input('admin').click();

        expect(text('lifted')).toBe('0');
        expect(liftedLine().hidden).toBe(true);
    });
});
