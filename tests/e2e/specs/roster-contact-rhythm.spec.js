// End-to-end: the « Coordonnées » column of « Animés de la section » keeps a
// regular vertical rhythm on a touch device (#1780).
//
// WHY THIS SCENARIO EXISTS
// ----------------------------------------------------------------------------
// Under `(pointer: coarse)` app.css gives a number's link (.phone-link) a 44px
// minimum height, while the e-mail address of the same cell is an ordinary
// line of text. A member with an address and two numbers therefore showed one
// short gap (address → first number) and one wide gap (number → number): each
// number carried its own 44px band above and below its text. Only a real
// layout engine can say where a line lands, and `pointer: fine` never inflates
// the link, so the context below emulates a touch device (`hasTouch` is what
// makes `(pointer: coarse)` match) and measures the distances between the
// LINES of text rather than the presence of a class.
//
// The unit chief's own member belongs to Staff d'U and carries a fictitious
// mobile AND landline in the E2E instance (scripts/e2e-support.php,
// e2eSeedMobileForAdmin()), next to the address of the account.
import { test, expect, devices } from '@playwright/test';
import { loginAsAdmin } from '../support/admin-login.js';
import { answerCookieBanner } from '../support/cookie-banner.js';

test('the lines of a member\'s contact details are evenly spaced on a touch device', async ({ browser }) => {
    const context = await browser.newContext({ ...devices['Pixel 5'] });
    const page = await context.newPage();

    // Signing in needs the desktop layout: loginAsAdmin() waits for the
    // logout control, which lives inside the drawer on a phone.
    await page.setViewportSize({ width: 1280, height: 900 });
    await loginAsAdmin(page);
    await answerCookieBanner(page, { accept: true });
    await page.setViewportSize({ width: 390, height: 844 });

    await page.goto('/chefs/membres', { waitUntil: 'domcontentloaded' });

    // Found by what it holds — an address and at least two numbers — not by
    // the class that fixes it: the test measures geometry.
    const cell = page
        .locator('td')
        .filter({ has: page.locator('a[href^="mailto:"]') })
        .filter({ has: page.locator('.phone-link >> nth=1') })
        .first();
    await expect(cell, 'a roster row with an address and two numbers must be on the page').toBeVisible();

    const measured = await cell.evaluate((element) => {
        // One entry per line of the cell: the box of the text itself (the
        // address, the number), not of the line's block, whose height is
        // exactly what is in question.
        const lines = [...element.querySelectorAll(':scope > div')]
            .map((line) => {
                const target = line.querySelector('a[href^="mailto:"], .phone-link');
                if (target === null) {
                    return null;
                }
                const range = document.createRange();
                range.selectNodeContents(target);
                const text = range.getBoundingClientRect();
                const touch = target.getBoundingClientRect();

                return {
                    kind: target.matches('.phone-link') ? 'phone' : 'mail',
                    textTop: text.top,
                    textBottom: text.bottom,
                    touchHeight: touch.height,
                    touchWidth: touch.width,
                };
            })
            .filter((line) => line !== null);

        return { coarse: matchMedia('(pointer: coarse)').matches, lines };
    });

    // The conditions that produced the defect are still real…
    expect(measured.coarse, 'the emulated device must have a coarse pointer').toBe(true);
    expect(measured.lines.map((line) => line.kind)).toEqual(['mail', 'phone', 'phone']);

    // …and the white space between consecutive lines of text is the same,
    // whether it separates the address from a number or two numbers.
    const gaps = measured.lines.slice(1).map((line, index) => line.textTop - measured.lines[index].textBottom);
    expect(
        Math.abs(gaps[1] - gaps[0]),
        `the gap between the two numbers (${gaps[1]}px) must equal the gap from the address to the first (${gaps[0]}px)`,
    ).toBeLessThanOrEqual(1.5);

    // Compact: the list is not allowed to grow to reach regularity (the
    // address and its number were the tight pair, and stay roughly that).
    for (const gap of gaps) {
        expect(gap, 'a line of contact details is not a 44px band').toBeLessThanOrEqual(20);
    }

    // The numbers stay comfortable to tap (design.md §7.2: 24px is the AA floor,
    // 44px a comfort goal) and the targets do not overlap: a tap anywhere in a
    // number's box reaches THAT number, not its neighbour's.
    const links = cell.locator('.phone-link');
    expect(await links.count()).toBeGreaterThanOrEqual(2);
    for (const line of measured.lines.filter((l) => l.kind === 'phone')) {
        expect(line.touchHeight, 'a number keeps a touch target of at least 32px').toBeGreaterThanOrEqual(32);
    }
    // elementFromPoint() reads viewport coordinates and evaluate() does not
    // scroll: bring the row on screen first, whatever rows earlier specs left.
    await cell.scrollIntoViewIfNeeded();
    for (let index = 0; index < (await links.count()); index++) {
        const hit = await links.nth(index).evaluate((link) => {
            const box = link.getBoundingClientRect();
            const middle = box.left + Math.min(box.width / 2, 20);
            const reached = (y) => document.elementFromPoint(middle, y)?.closest('.phone-link') === link;

            return { top: reached(box.top + 1), bottom: reached(box.bottom - 1) };
        });
        expect(hit, `a tap on the top and on the bottom of number ${index + 1} reaches it`).toEqual({ top: true, bottom: true });
    }

    // A stored value that is not one number is printed as plain text, with no
    // link to size the line: it must not be the short line of the cell. Only
    // the number lines are compared — an address may legitimately wrap on a
    // narrow screen and be taller.
    const heights = await cell.evaluate((element) => {
        const link = element.querySelector('.roster-contact__line--phone .phone-link');
        link.replaceWith(document.createTextNode(link.textContent));

        return [...element.querySelectorAll('.roster-contact__line--phone')].map(
            (line) => line.getBoundingClientRect().height,
        );
    });
    expect(heights.length).toBe(2);
    for (const height of heights) {
        expect(height, `a number line keeps its height without a link (${heights})`).toBeGreaterThanOrEqual(31.5);
    }
    expect(Math.max(...heights) - Math.min(...heights), `both number lines have the same height (${heights})`).toBeLessThanOrEqual(1.5);
});

test('a long address wraps without losing its icon, and a mouse keeps the same even rhythm', async ({ page }) => {
    await loginAsAdmin(page);
    await answerCookieBanner(page, { accept: true });

    // Desktop: no pointer inflates the link (and phone-link.js has turned it
    // into text followed by « Copier »), the lines must still be evenly spaced.
    await page.setViewportSize({ width: 1280, height: 900 });
    await page.goto('/chefs/membres', { waitUntil: 'domcontentloaded' });
    const cell = page
        .locator('td.roster-contact')
        .filter({ has: page.locator('a[href^="mailto:"]') })
        .filter({ has: page.locator('.roster-contact__line--phone >> nth=1') })
        .first();
    await expect(cell).toBeVisible();

    const pitches = await cell.evaluate((element) => {
        const tops = [...element.querySelectorAll(':scope > div')].map((line) => line.getBoundingClientRect().top);

        return tops.slice(1).map((top, index) => top - tops[index]);
    });
    expect(pitches).toHaveLength(2);
    // A line is a line of text (a « Copier » button makes a number's a couple of
    // pixels taller), never the 44px band of a touch target: the touch sizing of
    // app.css must not leak to a mouse.
    for (const pitch of pitches) {
        expect(pitch, 'with a mouse a line stays a line of text').toBeLessThanOrEqual(28);
    }
    expect(Math.abs(pitches[1] - pitches[0])).toBeLessThanOrEqual(3);

    // A phone screen, an address too long for the column: it wraps, and its icon
    // stays level with the FIRST line instead of floating in the middle.
    await page.setViewportSize({ width: 320, height: 640 });
    const wrapped = await cell.evaluate((element) => {
        const link = element.querySelector('a[href^="mailto:"]');
        link.textContent = 'a-very-long-fictitious-address-for-a-layout-test-only@a-rather-long-example-domain.invalid';
        const icon = link.parentElement.querySelector('i').getBoundingClientRect();
        // The link is a flex item (a block): one rectangle per LINE of its text
        // is what a range over the text gives.
        const range = document.createRange();
        range.selectNodeContents(link);
        const rects = [...range.getClientRects()];

        return { lines: rects.length, iconTop: icon.top, firstLineTop: rects[0].top };
    });
    expect(wrapped.lines, 'the address must wrap for this scenario to mean anything').toBeGreaterThan(1);
    expect(Math.abs(wrapped.iconTop - wrapped.firstLineTop)).toBeLessThanOrEqual(4);
    const overflow = await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
    expect(overflow, 'no horizontal scroll on the page').toBeLessThanOrEqual(0);
});
