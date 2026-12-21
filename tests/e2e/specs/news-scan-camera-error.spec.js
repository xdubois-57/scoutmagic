// End-to-end: the door screen's camera error box (issue #1774).
//
// WHY THIS SCENARIO EXISTS
// ----------------------------------------------------------------------------
// `#news-scan-camera-error` is hidden with the `hidden` attribute and shown by
// news-scan-reader.js. It once also carried Bootstrap's `d-block`, which is
// `display: block !important` and beats the browser's `[hidden]` rule: an
// empty yellow box sat under « Scanner un billet » before any click, on an
// iPhone in both themes. jsdom (tests/js/news-scan-reader.test.js) has no
// stylesheet, so it only sees the attribute flip and never the conflict; the
// computed display and the room the box takes are a browser's to measure.
//
// WHAT IT CHECKS
//   - before any click, the box is not rendered and takes no room, in both
//     themes;
//   - a refused camera (getUserMedia rejects, as it does on a phone whose
//     owner said no) shows a readable, non-empty message, contrasted enough in
//     both themes — and the manual search field stays usable.
import { test, expect } from '@playwright/test';
import { loginAsAdmin } from '../support/admin-login.js';
import { seedTicketedEvent } from '../support/ticketed-event.js';

const THEMES = ['light', 'dark'];

/**
 * The WCAG contrast ratio of the text of `locator` against the colour it is
 * painted on, computed in the page from the cascade.
 *
 * @param {import('@playwright/test').Locator} locator
 * @returns {Promise<number>}
 */
function contrastRatio(locator) {
    return locator.evaluate((element) => {
        const channels = (/** @type {string} */ color) => (color.match(/[\d.]+/g) ?? []).map(Number);
        const luminance = (/** @type {number[]} */ [r, g, b]) => {
            const [lr, lg, lb] = [r, g, b].map((value) => {
                const v = value / 255;
                return v <= 0.03928 ? v / 12.92 : ((v + 0.055) / 1.055) ** 2.4;
            });
            return 0.2126 * lr + 0.7152 * lg + 0.0722 * lb;
        };
        const foreground = channels(getComputedStyle(element).color);
        const background = channels(getComputedStyle(element).backgroundColor);
        const [light, dark] = [luminance(foreground), luminance(background)].sort((a, b) => b - a);

        return (light + 0.05) / (dark + 0.05);
    });
}

test('the camera error box takes no room until the camera is refused, then says so legibly in both themes', async ({ page }) => {
    /** @type {string[]} */
    const pageErrors = [];
    page.on('pageerror', (error) => pageErrors.push(error.message));
    /** @type {string[]} */
    const serverErrors = [];
    page.on('response', (response) => {
        if (response.status() >= 500) {
            serverErrors.push(`HTTP ${response.status()} on ${response.url()}`);
        }
    });

    // A phone whose owner refused the camera: the library asks the browser
    // for a stream and is told no. Installed before any script of the page.
    await page.addInitScript(() => {
        const refuse = () => Promise.reject(new DOMException('Permission denied', 'NotAllowedError'));
        if (!navigator.mediaDevices) {
            Object.defineProperty(navigator, 'mediaDevices', { value: {}, configurable: true });
        }
        navigator.mediaDevices.getUserMedia = refuse;
        navigator.mediaDevices.enumerateDevices = () => Promise.resolve([]);
    });

    const event = await seedTicketedEvent(Date.now().toString(36));
    await loginAsAdmin(page);
    const door = await page.goto(`/news/scan/${event.form_id}`, { waitUntil: 'domcontentloaded' });
    // Issue #1939: `camera=()` made Chromium refuse the camera before the user
    // was asked. The door screen, and only it, opens the camera to itself.
    expect(door?.headers()['permissions-policy']).toContain('camera=(self)');

    const openCamera = page.getByRole('button', { name: 'Scanner un billet' });
    const error = page.locator('#news-scan-camera-error');
    await expect(openCamera).toBeVisible();

    // --- Before any click: not rendered, no room taken, either theme. ---
    for (const theme of THEMES) {
        await page.evaluate((value) => document.documentElement.setAttribute('data-bs-theme', value), theme);
        await expect(error, `${theme} theme: no box before the camera was asked for`).toBeHidden();
        expect(
            await error.evaluate((element) => getComputedStyle(element).display),
            `${theme} theme: the hidden box is not rendered at all`,
        ).toBe('none');
        expect(
            await error.evaluate((element) => element.getBoundingClientRect().height),
            `${theme} theme: the hidden box reserves no height`,
        ).toBe(0);
    }

    // --- The camera is refused: a real message, legible in both themes. ---
    await openCamera.click();
    await expect(error).toBeVisible();
    await expect(error).toContainText('saisissez la référence');
    for (const theme of THEMES) {
        await page.evaluate((value) => document.documentElement.setAttribute('data-bs-theme', value), theme);
        expect(
            await error.evaluate((element) => getComputedStyle(element).display),
            `${theme} theme: the error is a block of its own`,
        ).toBe('block');
        expect(await contrastRatio(error), `${theme} theme: the error text is contrasted`).toBeGreaterThanOrEqual(4.5);
    }

    // The manual path, which the camera error points to, is still there.
    await expect(page.getByLabel('Référence, nom ou adresse e-mail')).toBeVisible();

    await page.evaluate(() => document.documentElement.removeAttribute('data-bs-theme'));
    expect(pageErrors, 'the door screen raised JavaScript errors').toEqual([]);
    expect(serverErrors, 'the server answered with an error').toEqual([]);
});

test('the door screen opens a (simulated) camera under the real Permissions-Policy (issue #1939)', async ({ page }) => {
    /** @type {string[]} */
    const pageErrors = [];
    page.on('pageerror', (error) => pageErrors.push(error.message));

    const event = await seedTicketedEvent(Date.now().toString(36));
    await loginAsAdmin(page);
    const door = await page.goto(`/news/scan/${event.form_id}`, { waitUntil: 'domcontentloaded' });
    expect(door?.headers()['permissions-policy']).toContain('camera=(self)');

    // The browser's own verdict, not a stub: with `camera=()` this rejects
    // with NotAllowedError before anything is asked of the user.
    const verdict = await page.evaluate(async () => {
        try {
            const stream = await navigator.mediaDevices.getUserMedia({ video: true });
            stream.getTracks().forEach((track) => track.stop());
            return 'granted';
        } catch (e) {
            return e instanceof Error ? e.name : String(e);
        }
    });
    expect(verdict).toBe('granted');

    // And the screen itself starts the scanner: the frame opens, no error.
    await page.getByRole('button', { name: 'Scanner un billet' }).click();
    await expect(page.locator('#news-scan-camera')).toBeVisible();
    await expect(page.locator('#news-scan-reader video')).toBeVisible();
    await expect(page.locator('#news-scan-camera-error')).toBeHidden();
    expect(pageErrors, 'the door screen raised JavaScript errors').toEqual([]);
});
