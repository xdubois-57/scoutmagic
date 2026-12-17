// Isolated JavaScript unit test — jsdom only. The shared busy state of the
// icon-only AI wand (public/assets/js/ai-button.js).
import { beforeEach, describe, expect, it } from 'vitest';
import '../../public/assets/js/ai-button.js';

let button;

beforeEach(() => {
    document.body.innerHTML = '<button type="button"><i class="bi bi-magic"></i></button>';
    button = document.querySelector('button');
});

describe('ScoutMagicAiButton', () => {
    it('swaps the wand for a spinner while busy, and back', () => {
        window.ScoutMagicAiButton.setBusy(button, true);
        expect(button.disabled).toBe(true);
        expect(button.querySelector('i').className).toBe('spinner-border spinner-border-sm');
        window.ScoutMagicAiButton.setBusy(button, false);
        expect(button.disabled).toBe(false);
        expect(button.querySelector('i').className).toBe('bi bi-magic');
    });

    it('does not re-enable a busy button, and tolerates an absent one', () => {
        window.ScoutMagicAiButton.setBusy(button, true);
        window.ScoutMagicAiButton.setEnabled(button, true);
        expect(button.disabled).toBe(true);
        window.ScoutMagicAiButton.setBusy(button, false);
        window.ScoutMagicAiButton.setEnabled(button, false);
        expect(button.disabled).toBe(true);
        expect(() => window.ScoutMagicAiButton.setEnabled(null, true)).not.toThrow();
        expect(() => window.ScoutMagicAiButton.setBusy(null, true)).not.toThrow();
    });
});
