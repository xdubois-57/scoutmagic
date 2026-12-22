// Isolated JavaScript unit test — jsdom-simulated DOM only, no PHP server, no
// network. Exercises the REAL public/assets/js/checkbox-reveal.js.
import { beforeEach, describe, expect, it } from 'vitest';
import { wireReveal } from '../../public/assets/js/checkbox-reveal.js';

/** @param {{checked: boolean, hidden: boolean, target?: string}} state */
function build({ checked, hidden, target = 'options' }) {
    document.body.innerHTML = `
        <input type="checkbox" id="box" data-shows-when-checked="${target}" ${checked ? 'checked' : ''}>
        <div id="options" class="col-12 ${hidden ? 'd-none' : ''}">
            <input type="checkbox" id="kept" checked>
        </div>`;

    return {
        box: /** @type {HTMLInputElement} */ (document.getElementById('box')),
        options: /** @type {HTMLElement} */ (document.getElementById('options')),
        kept: /** @type {HTMLInputElement} */ (document.getElementById('kept')),
    };
}

describe('checkbox-reveal', () => {
    beforeEach(() => {
        document.body.innerHTML = '';
    });

    it('leaves what the server rendered as it is', () => {
        const off = build({ checked: false, hidden: true });
        wireReveal(off.box);
        expect(off.options.classList.contains('d-none')).toBe(true);

        const on = build({ checked: true, hidden: false });
        wireReveal(on.box);
        expect(on.options.classList.contains('d-none')).toBe(false);
    });

    it('follows the box at once, and keeps what the hidden fields hold', () => {
        const { box, options, kept } = build({ checked: false, hidden: true });
        wireReveal(box);

        box.click();
        expect(options.classList.contains('d-none')).toBe(false);

        box.click();
        expect(options.classList.contains('d-none')).toBe(true);
        expect(kept.checked).toBe(true);
        expect(kept.disabled).toBe(false);
    });

    it('follows a box the browser restored after the page was rendered', () => {
        const { box, options } = build({ checked: false, hidden: true });
        wireReveal(box);

        box.checked = true;
        window.dispatchEvent(new Event('pageshow'));

        expect(options.classList.contains('d-none')).toBe(false);
    });

    it('does nothing without its target', () => {
        const { box, options } = build({ checked: false, hidden: false, target: 'absent' });

        expect(() => wireReveal(box)).not.toThrow();
        expect(options.classList.contains('d-none')).toBe(false);
    });

    it('wires every marked box of the page', () => {
        const { box, options } = build({ checked: false, hidden: true });
        document.dispatchEvent(new Event('DOMContentLoaded'));

        box.click();
        expect(options.classList.contains('d-none')).toBe(false);
    });
});
