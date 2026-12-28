// Isolated JavaScript unit test — jsdom-simulated DOM only. Exercises the
// real public/assets/js/registration-reenrollment.js, an IIFE reading the
// DOM at import time. The fixture mirrors
// modules/registration/views/reenrollment.html.twig: one form holding a
// card per child (#2153).
import { beforeEach, describe, expect, it, vi } from 'vitest';

function child(id, decision) {
    return `
        <div class="reenrollment-child" data-member="${id}">
            <input type="radio" class="reenrollment-decision" name="children[${id}][decision]"
                   value="reenrolled" ${decision === 'reenrolled' ? 'checked' : ''}>
            <input type="radio" class="reenrollment-decision" name="children[${id}][decision]"
                   value="leaving" ${decision === 'leaving' ? 'checked' : ''}>
            <div class="reenrollment-when-staying"></div>
        </div>`;
}

const staying = (id) => document.querySelector(`[data-member="${id}"] .reenrollment-when-staying`);

describe('registration-reenrollment.js', () => {
    beforeEach(() => {
        vi.resetModules();
        document.body.innerHTML = `<form class="reenrollment-form">${child(1, 'leaving')}${child(2, '')}</form>`;
    });

    it('hides the questions of a departing child only, from the start', async () => {
        await import('../../public/assets/js/registration-reenrollment.js');

        expect(staying(1).hidden).toBe(true);
        expect(staying(2).hidden).toBe(false);
    });

    it('follows each child\'s own choice', async () => {
        await import('../../public/assets/js/registration-reenrollment.js');
        const leaving = document.querySelector('[data-member="2"] [value="leaving"]');

        leaving.checked = true;
        leaving.dispatchEvent(new Event('change'));

        expect(staying(2).hidden).toBe(true);
        expect(staying(1).hidden).toBe(true);
    });

    it('does nothing on a page without the form', async () => {
        document.body.innerHTML = '<p>Autre page</p>';

        await expect(import('../../public/assets/js/registration-reenrollment.js')).resolves.toBeDefined();
    });
});
