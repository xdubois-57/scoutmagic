// Isolated JavaScript unit test — jsdom only, no PHP server, no network.
// Exercises the REAL implementation in public/assets/js/inbound-message-frame.js.
//
// The frame a received e-mail is read in (issue #1917): the page fits it
// to the message's height and gives it the page's colours. jsdom lays
// nothing out, so the body's height is stubbed; and jsdom ignores srcdoc,
// so each test writes the frame's body itself, as the browser would have.
import { afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';

/** @type {Array<{callback: Function, targets: Element[], disconnected: boolean}>} */
const observers = [];

class FakeResizeObserver {
    constructor(callback) {
        this.entry = { callback, targets: [], disconnected: false };
        observers.push(this.entry);
    }
    observe(target) { this.entry.targets.push(target); }
    disconnect() { this.entry.disconnected = true; }
}

/**
 * @param {HTMLIFrameElement} frame
 * @param {number} height
 */
function setContentHeight(frame, height) {
    const body = frame.contentDocument.body;
    body.getBoundingClientRect = () => ({ height, width: 300, top: 0, left: 0, right: 300, bottom: height, x: 0, y: 0, toJSON() {} });
}

function addFrame(container = document.body) {
    const frame = document.createElement('iframe');
    frame.className = 'inbound-message__frame';
    container.appendChild(frame);
    frame.contentDocument.body.innerHTML = '<p>Bonjour</p>';
    return frame;
}

function loaded(frame) {
    frame.dispatchEvent(new Event('load'));
}

beforeAll(async () => {
    window.ResizeObserver = FakeResizeObserver;
    document.documentElement.style.setProperty('--bs-link-color', 'rgb(1, 2, 3)');
    document.body.innerHTML = '';
    // Loaded once: its listeners live on the document for the whole file.
    await import('../../public/assets/js/inbound-message-frame.js');
});

describe('inbound-message-frame', () => {
    beforeEach(() => {
        document.body.innerHTML = '';
        observers.length = 0;
        document.body.style.color = 'rgb(10, 20, 30)';
    });

    afterEach(() => {
        document.documentElement.removeAttribute('data-bs-theme');
        vi.restoreAllMocks();
    });

    it('fits the frame to the message once it has loaded', () => {
        const frame = addFrame();
        setContentHeight(frame, 87.2);

        loaded(frame);

        expect(frame.style.height).toBe('88px');
    });

    it('follows the message when the observer reports a new height', () => {
        const frame = addFrame();
        setContentHeight(frame, 40);
        loaded(frame);

        const observer = observers.at(-1);
        expect(observer.targets).toEqual([frame.contentDocument.body]);

        setContentHeight(frame, 120);
        observer.callback([]);

        expect(frame.style.height).toBe('120px');
    });

    it('keeps the last height while the frame is hidden', () => {
        const frame = addFrame();
        setContentHeight(frame, 64);
        loaded(frame);

        setContentHeight(frame, 0);
        observers.at(-1).callback([]);

        expect(frame.style.height).toBe('64px');
    });

    it('starts a fresh observer on every load and drops the previous one', () => {
        const frame = addFrame();
        setContentHeight(frame, 10);
        loaded(frame);
        const first = observers.at(-1);
        loaded(frame);
        const second = observers.at(-1);

        expect(second).not.toBe(first);
        expect(first.disconnected).toBe(true);
        expect(second.disconnected).toBe(false);
    });

    it('handles a frame added to the page after the script ran', () => {
        const dialog = document.createElement('div');
        document.body.appendChild(dialog);
        const frame = addFrame(dialog);
        setContentHeight(frame, 33);

        loaded(frame);

        expect(frame.style.height).toBe('33px');
    });

    it('ignores every other frame', () => {
        const frame = document.createElement('iframe');
        document.body.appendChild(frame);
        setContentHeight(frame, 50);

        loaded(frame);

        expect(frame.style.height).toBe('');
        expect(observers).toHaveLength(0);
    });

    it("gives the frame the page's text colour and link colour", () => {
        const frame = addFrame();
        setContentHeight(frame, 10);

        loaded(frame);

        const root = frame.contentDocument.documentElement.style;
        expect(root.getPropertyValue('--frame-color')).toBe('rgb(10, 20, 30)');
        expect(root.getPropertyValue('--frame-link')).toBe('rgb(1, 2, 3)');
    });

    it('repaints the frame when the page switches theme', async () => {
        const frame = addFrame();
        setContentHeight(frame, 10);
        loaded(frame);

        document.body.style.color = 'rgb(200, 200, 200)';
        document.documentElement.setAttribute('data-bs-theme', 'dark');
        await Promise.resolve();

        expect(frame.contentDocument.documentElement.style.getPropertyValue('--frame-color'))
            .toBe('rgb(200, 200, 200)');
    });

    it("drops each link's own target, so the frame's base opens it in a new tab", () => {
        const frame = addFrame();
        frame.contentDocument.body.innerHTML =
            '<a id="a" href="https://example.org/" target="_self">a</a>'
            + '<a id="b" href="https://example.org/" target="_top">b</a>'
            + '<a id="c" href="https://example.org/">c</a>';
        setContentHeight(frame, 10);

        loaded(frame);

        const doc = frame.contentDocument;
        expect(doc.querySelectorAll('a[target]')).toHaveLength(0);
        expect(doc.getElementById('c').getAttribute('href')).toBe('https://example.org/');
    });

    it('does nothing when the frame document cannot be read', () => {
        const frame = addFrame();
        Object.defineProperty(frame, 'contentDocument', { get() { throw new Error('blocked'); } });

        expect(() => loaded(frame)).not.toThrow();
        expect(frame.style.height).toBe('');
    });
});
