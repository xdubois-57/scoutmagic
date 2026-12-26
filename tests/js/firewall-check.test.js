// Isolated JavaScript unit test of public/assets/js/firewall-check.js
// (#2108): the « Vérification rapide » page, against the markup of
// core/View/templates/firewall/check.html.twig and a stand-in worker.
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

const PUZZLE = {
    algorithm: 'SHA-256', challenge: 'c'.repeat(64), salt: 's&', signature: 'f'.repeat(64), maxnumber: 200000,
};
let worker;

class FakeWorker extends EventTarget {
    constructor(url) {
        super();
        this.url = url;
        this.postMessage = vi.fn();
        this.terminate = vi.fn();
        worker = this;
    }

    say(data) {
        this.dispatchEvent(new MessageEvent('message', { data }));
    }
}

const at = (name) => document.querySelector(`[data-check-${name}]`);

async function open() {
    document.body.innerHTML = `
        <div id="firewall-check" class="d-none" data-worker-url="/worker.js" data-min-delay="3">
            <span data-check-spinner></span><i class="d-none" data-check-done></i><span data-check-label></span>
            <progress max="100" value="0" data-check-progress></progress><div data-check-fill></div>
            <form><input type="hidden" data-check-proof><button data-check-button disabled></button></form>
        </div>`;
    document.getElementById('firewall-check').dataset.puzzle = JSON.stringify(PUZZLE);
    vi.resetModules();
    await import('../../public/assets/js/firewall-check.js');
}

describe('firewall-check.js', () => {
    beforeEach(() => {
        worker = undefined;
        vi.useFakeTimers();
        vi.stubGlobal('Worker', FakeWorker);
    });

    afterEach(() => {
        vi.useRealTimers();
        vi.unstubAllGlobals();
    });

    it('starts by itself and shows how far it is', async () => {
        await open();
        expect(document.getElementById('firewall-check').classList.contains('d-none')).toBe(false);
        expect(worker.url).toBe('/worker.js');
        expect(worker.postMessage).toHaveBeenCalledWith({ salt: 's&', challenge: PUZZLE.challenge, maxnumber: 200000 });
        worker.say({ type: 'progress', ratio: 0.42 });
        expect(at('fill').style.width).toBe('42%');
        expect(at('progress').value).toBe(42);
        expect(at('button').disabled).toBe(true);
    });

    it('enables the button only once the minimum delay is over too', async () => {
        await open();
        worker.say({ type: 'solved', number: 77 });
        vi.advanceTimersByTime(3900);
        expect(at('button').disabled).toBe(true);
        vi.advanceTimersByTime(200);
        expect(at('button').disabled).toBe(false);
        expect(JSON.parse(atob(at('proof').value))).toEqual({
            algorithm: 'SHA-256', challenge: PUZZLE.challenge, number: 77, salt: 's&', signature: PUZZLE.signature,
        });
        expect(worker.terminate).toHaveBeenCalled();
        expect(at('done').classList.contains('d-none')).toBe(false);
    });

    it('says so when it cannot finish', async () => {
        await open();
        worker.say({ type: 'failed' });
        expect(at('label').textContent).toContain('Rechargez la page');
        await open();
        worker.dispatchEvent(new Event('error'));
        expect(at('label').textContent).toContain('Rechargez la page');
        vi.stubGlobal('Worker', class { constructor() { throw new Error('refused'); } });
        await open();
        expect(at('label').textContent).toContain('Rechargez la page');
        expect(at('button').disabled).toBe(true);
    });

    it('does nothing on another page', async () => {
        document.body.innerHTML = '<p></p>';
        vi.resetModules();
        await import('../../public/assets/js/firewall-check.js');
        expect(worker).toBeUndefined();
    });
});
