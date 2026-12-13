// Isolated JavaScript unit test — jsdom-simulated DOM only. The Clipboard
// API is a spy: what this suite owns is WHICH text is copied and what the
// button says, not the clipboard itself. Exercises the REAL implementation
// in public/assets/js/payment-copy.js (imported below, never reimplemented
// here).
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

describe('payment-copy.js', () => {
    let writeText;

    beforeEach(() => {
        vi.resetModules();
        vi.useFakeTimers();
        writeText = vi.fn(() => Promise.resolve());
        Object.defineProperty(navigator, 'clipboard', { value: { writeText }, configurable: true });
        document.body.innerHTML =
            '<span id="iban" hidden> BE68 5390 0754 7034 </span>' +
            '<button type="button" data-payment-copy="iban" hidden>Copier l\'IBAN</button>';
    });

    afterEach(() => {
        vi.useRealTimers();
    });

    const boot = () => import('../../public/assets/js/payment-copy.js');
    const button = () => /** @type {HTMLButtonElement} */ (document.querySelector('button'));

    it('shows the buttons only when the clipboard can be written', async () => {
        await boot();

        expect(button().hidden).toBe(false);
    });

    it('leaves the buttons hidden without the Clipboard API', async () => {
        Object.defineProperty(navigator, 'clipboard', { value: undefined, configurable: true });
        await boot();

        expect(button().hidden).toBe(true);
    });

    it('copies the named value, trimmed, and says so for three seconds', async () => {
        await boot();
        button().click();
        await Promise.resolve();
        await Promise.resolve();

        expect(writeText).toHaveBeenCalledWith('BE68 5390 0754 7034');
        expect(button().textContent).toBe('Copié');

        vi.advanceTimersByTime(3000);
        expect(button().textContent).toBe("Copier l'IBAN");
    });

    it('says when the copy was refused', async () => {
        writeText.mockImplementation(() => Promise.reject(new Error('denied')));
        await boot();
        button().click();
        await Promise.resolve();
        await Promise.resolve();

        expect(button().textContent).toBe('Copie impossible : sélectionnez le texte');
    });
});
