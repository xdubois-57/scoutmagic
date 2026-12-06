// Isolated JavaScript unit test — jsdom DOM only. Exercises the REAL
// public/assets/js/toast.js (imported below, never reimplemented): the
// file is an IIFE that installs window.ScoutMagicToast at import time.
// window.bootstrap is left undefined here on purpose, so the tests cover
// the fallback timer path — the Bootstrap path only changes who runs the
// hide animation.
import { beforeEach, describe, expect, it, vi } from 'vitest';

async function loadToast() {
    vi.resetModules();
    await import('../../public/assets/js/toast.js');
    return window.ScoutMagicToast;
}

beforeEach(() => {
    document.body.innerHTML = '';
    delete window.bootstrap;
    vi.useFakeTimers();
});

describe('ScoutMagicToast.show()', () => {
    it('renders the message as text into a polite live region', async () => {
        const toast = await loadToast();
        toast.show('Enregistré.');

        const container = document.querySelector('.toast-container');
        expect(container.getAttribute('aria-live')).toBe('polite');
        expect(container.querySelector('.toast-body').textContent).toBe('Enregistré.');
        expect(container.querySelector('.toast').className).toContain('text-bg-success');
    });

    it('never interprets the message as markup', async () => {
        const toast = await loadToast();
        toast.show('<img src=x onerror=alert(1)>');

        expect(document.querySelector('.toast-container img')).toBeNull();
        expect(document.querySelector('.toast-body').textContent).toContain('<img');
    });

    it('maps the flash vocabulary onto contrast-guaranteed tones', async () => {
        const toast = await loadToast();
        expect(toast.show('a', { variant: 'error' }).className).toContain('text-bg-danger');
        expect(toast.show('b', { variant: 'warning' }).className).toContain('text-bg-warning');
        expect(toast.show('c', { variant: 'info' }).className).toContain('text-bg-info');
    });

    // #1657: three seconds for every variant and every caller — no
    // longer errors, no per-module exception.
    it.each(['success', 'error', 'warning', 'info'])('removes a %s toast after exactly 3000 ms', async (variant) => {
        const toast = await loadToast();
        toast.show('message', { variant });

        vi.advanceTimersByTime(2999);
        expect(document.querySelectorAll('.toast')).toHaveLength(1);
        vi.advanceTimersByTime(1);
        expect(document.querySelectorAll('.toast')).toHaveLength(0);
        expect(toast.DURATION_MS).toBe(3000);
    });

    it('ignores a caller still asking for a longer delay', async () => {
        const toast = await loadToast();
        toast.show('ancien appel', /** @type {any} */ ({ variant: 'warning', delayMs: 12000 }));

        vi.advanceTimersByTime(3000);
        expect(document.querySelectorAll('.toast')).toHaveLength(0);
    });

    it('hides a Bootstrap toast after 3000 ms by its own timer, hovered or not', async () => {
        vi.useFakeTimers();
        const constructed = [];
        let hidden = 0;
        window.bootstrap = /** @type {any} */ ({
            Toast: class {
                constructor(element, options) { constructed.push(options); }
                show() {}
                hide() { hidden += 1; }
            },
        });
        const toast = await loadToast();
        const element = toast.show('erreur', /** @type {any} */ ({ variant: 'error', delayMs: 8000 }));

        // Bootstrap's autohide pauses on hover and focus: it is never used.
        expect(constructed).toEqual([{ autohide: false }]);
        element.dispatchEvent(new Event('mouseover', { bubbles: true }));
        vi.advanceTimersByTime(2999);
        expect(hidden).toBe(0);
        vi.advanceTimersByTime(1);
        expect(hidden).toBe(1);
        vi.useRealTimers();
    });

    it('closes on its button without waiting', async () => {
        const toast = await loadToast();
        toast.show('à fermer');
        document.querySelector('.toast .btn-close').click();
        expect(document.querySelectorAll('.toast')).toHaveLength(0);
    });

    it('stacks several toasts in one container', async () => {
        const toast = await loadToast();
        toast.show('un');
        toast.show('deux');
        expect(document.querySelectorAll('.toast-container')).toHaveLength(1);
        expect(document.querySelectorAll('.toast')).toHaveLength(2);
    });

    it('never renders an action, even for a caller still passing one (#1657)', async () => {
        const toast = await loadToast();
        const onClick = vi.fn();
        toast.show('3 jours bloqués', /** @type {any} */ ({ action: { label: 'Annuler', onClick } }));

        const buttons = [...document.querySelectorAll('.toast button')];
        expect(buttons.map((b) => b.getAttribute('aria-label'))).toEqual(['Fermer']);
        expect(document.querySelectorAll('.toast a')).toHaveLength(0);
        expect(document.querySelector('.toast').textContent).not.toContain('Annuler');
        buttons[0].click();
        expect(onClick).not.toHaveBeenCalled();
        expect(document.querySelector('.toast')).toBeNull();
    });

    it('renders no action button when none is asked for', async () => {
        const toast = await loadToast();
        toast.show('Enregistré.');

        expect(document.querySelectorAll('.toast button')).toHaveLength(1);
    });
});
