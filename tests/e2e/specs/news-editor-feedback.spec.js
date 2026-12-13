// End-to-end: the news editor explains what it refuses (issue #1783), on a
// phone — where the browser's own bubble and a `title` tooltip were all the
// author used to get.
//
// WHY THIS SCENARIO EXISTS
// ----------------------------------------------------------------------------
//   1. The refused save is the browser's constraint validation, replaced by
//      news-editor-validation.js. jsdom has that validation, but not the
//      real browser's order of `invalid` events, its implicit submission,
//      nor its rule that an invalid form never fires `submit` — only a
//      browser shows that ONE dialog lists every missing element and that
//      the focus lands back on the hidden cover input.
//   2. « Membres liés au compte » used to be `disabled`: a tap on a phone
//      reached nothing. Only a real touch on the real button proves it now
//      answers with the dialog, and selects nothing.
import { devices, expect, test } from '@playwright/test';

import { answerCookieBanner } from '../support/cookie-banner.js';
import { loginAsAdmin } from '../support/admin-login.js';

test('on a phone, a refused save lists everything missing, and an option the visibility rules out says why', async ({ browser }) => {
    const context = await browser.newContext({ ...devices['Pixel 5'] });
    const page = await context.newPage();
    /** @type {string[]} */
    const pageErrors = [];
    page.on('pageerror', (error) => pageErrors.push(error.message));

    // Signing in needs the desktop layout: loginAsAdmin() waits for the
    // logout control, which lives inside the drawer on a phone.
    await page.setViewportSize({ width: 1280, height: 900 });
    await loginAsAdmin(page);
    await answerCookieBanner(page, { accept: true });
    await page.setViewportSize({ width: 390, height: 844 });

    await page.goto('/news/create', { waitUntil: 'load' });
    const dialog = page.locator('#sm-confirm-modal');
    const editor = page.locator('#news-editor-form');

    await test.step('an empty draft: one dialog naming the three missing elements', async () => {
        await editor.getByRole('button', { name: 'Enregistrer le brouillon' }).tap();

        await expect(dialog.getByRole('heading', { name: 'Enregistrement impossible' })).toBeVisible();
        await expect(dialog).toContainText('Pour enregistrer votre brouillon, veuillez compléter les éléments suivants :');
        await expect(dialog.locator('li')).toHaveText(['Photo de couverture', 'Titre de l\'article', 'Résumé en une phrase']);
        await expect(page.locator('#sm-confirm-modal')).toHaveCount(1);
        await expect(page).toHaveURL(/\/news\/create$/);

        await dialog.getByRole('button', { name: 'Compléter' }).tap();
        await expect(dialog).toHaveCount(0);
        await expect(page.locator('#image')).toBeFocused();
        await expect(page.locator('#news-image-picker')).toHaveClass(/news-invalid-target/);
        await expect(page.locator('#news-image-picker')).toBeInViewport();
        await expect(page.locator('#news-title')).toHaveAttribute('aria-invalid', 'true');
    });

    await test.step('title and summary typed: only the cover is left, and nothing typed is lost', async () => {
        await page.locator('#news-title').fill('Souper des familles');
        await page.locator('#summary').fill('Venez nombreux !');
        await expect(page.locator('#news-title')).not.toHaveAttribute('aria-invalid', 'true');

        await editor.getByRole('button', { name: 'Enregistrer le brouillon' }).tap();
        await expect(dialog.locator('li')).toHaveText(['Photo de couverture']);
        await dialog.getByRole('button', { name: 'Compléter' }).tap();
        await expect(page.locator('#news-title')).toHaveValue('Souper des familles');
        await expect(page.locator('#summary')).toHaveValue('Venez nombreux !');
    });

    await test.step('« Membres liés au compte » in Public: greyed out, and a tap says why', async () => {
        await page.locator('label[for="vis-public"]').tap();
        await page.locator('#news-add-field-btn').tap();
        await page.locator('#news-field-type-grid').getByRole('button', { name: 'Choix multiple' }).tap();

        const members = page.locator('[data-news-members-source]');
        await expect(members).toHaveAttribute('aria-disabled', 'true');
        // Not natively disabled — that is the point. Playwright counts
        // aria-disabled as disabled, so the property itself is read, and
        // the finger lands where the button is drawn — a touchscreen has
        // no actionability check, and this is the tap that used to reach
        // nothing.
        expect(await members.evaluate((button) => /** @type {HTMLButtonElement} */ (button).disabled)).toBe(false);
        await members.scrollIntoViewIfNeeded();
        const box = await members.boundingBox();
        expect(box).not.toBeNull();
        await page.touchscreen.tap(box.x + box.width / 2, box.y + box.height / 2);

        await expect(dialog.getByRole('heading', { name: 'Connexion requise' })).toBeVisible();
        await expect(dialog).toContainText('« Membres connectés », « Animateurs » ou « Chefs d\'Unité »');
        await dialog.getByRole('button', { name: 'Compris' }).tap();
        await expect(members).toHaveClass(/btn-outline-primary/);
    });

    await test.step('a visibility that asks for a login frees it at once, panel still open', async () => {
        const members = page.locator('[data-news-members-source]');
        await page.locator('label[for="vis-identified"]').tap();
        await expect(members).not.toHaveAttribute('aria-disabled', 'true');
        await members.tap();
        await expect(dialog).toHaveCount(0);
        await expect(members).toHaveClass(/btn-primary/);
    });

    await test.step('back to Public: the field drawn from the members is named, and left as it is', async () => {
        await page.locator('label[for="vis-public"]').tap();
        await expect(dialog.getByRole('heading', { name: 'Champs à adapter' })).toBeVisible();
        await expect(dialog.locator('li')).toHaveCount(1);
        await expect(dialog).toContainText('choisissez « Liste manuelle »');
        await dialog.getByRole('button', { name: 'Compris' }).tap();
        await expect(page.locator('[data-news-members-source]')).toHaveClass(/btn-primary/);
    });

    expect(pageErrors).toEqual([]);
    await context.close();
});
