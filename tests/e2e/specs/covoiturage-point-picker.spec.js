// End-to-end: the core's point picker on the carpool organiser's form —
// the third screen that shows it, after Camps' « Nouveau camp » and
// « Modifier le lieu » (specs/camps-place-and-review.spec.js).
//
// WHY THIS SCENARIO EXISTS
// ----------------------------------------------------------------------------
// Issue #1678 made the picker one layout everywhere: the map always shown —
// before any address, with no pin pretended — the two coordinate fields
// always under it, and « Réinitialiser » always offered in place of the old
// « Retirer ». The component is the core's, but each consumer loads its own
// stylesheet, Leaflet and scripts, and a consumer that forgot one shows a
// zero-height map or no map at all (issue #570). Vitest sees a form of its
// own making; only a real page of THIS module proves the carpool's form
// carries the whole picker.
//
// What the server makes of « Réinitialiser » (the manual lock lifted) is
// PHPUnit's: Tests\Modules\Covoiturage\Service\CarpoolServiceTest drives it
// through the real service and repository, which this scenario would only
// repeat at the cost of an event, two dates and a carpool to clean up.
//
// Off by default in a real install, the module is on here like every other
// (scripts/e2e-support.php activates them all, all-modules-enabled.spec.js
// checks it): nothing to switch, and nothing to put back.
import { expect, test } from '@playwright/test';

import { loginAsAdmin } from '../support/admin-login.js';

test('the carpool form shows the map and the coordinates together, and « Réinitialiser » gives the point back', async ({ page }) => {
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
    await loginAsAdmin(page);
    await page.goto('/covoiturage/organiser/nouveau');
    await expect(page.getByRole('heading', { name: 'Organiser un covoiturage' })).toBeVisible();

    const picker = page.locator('[data-point-picker]');
    // The map, drawn by Leaflet, before any address — and no pin on it.
    await expect(picker.locator('.leaflet-container')).toBeVisible();
    await expect(picker.locator('.leaflet-marker-icon')).toHaveCount(0);
    await expect(picker.locator('[data-point-picker-empty]')).toBeVisible();
    // Its height comes from components.css (issue #570).
    const box = await picker.locator('.point-picker-map').boundingBox();
    expect(box?.height ?? 0).toBeGreaterThan(100);
    // The fields under it, and the one button.
    await expect(page.getByLabel('Latitude')).toBeVisible();
    await expect(page.getByLabel('Longitude')).toBeVisible();
    await expect(picker.getByRole('button', { name: 'Réinitialiser' })).toBeVisible();
    await expect(picker.getByRole('button', { name: 'Placer le point sur la carte' })).toHaveCount(0);
    await expect(picker.getByRole('button', { name: 'Saisir les coordonnées' })).toHaveCount(0);

    // Typed: a human's pin, on the map.
    await page.getByLabel('Latitude').fill('50,125');
    await page.getByLabel('Longitude').fill('5.187');
    await page.getByLabel('Longitude').press('Tab');
    await expect(picker.locator('.leaflet-marker-icon')).toHaveCount(1);
    await expect(picker.locator('[data-point-picker-origin]')).toHaveText('Placé à la main');
    await expect(picker.locator('[data-point-picker-manual]')).toHaveValue('1');

    // « Réinitialiser »: no address to look up, so no point — and the
    // form now asks the server to lift the lock.
    await picker.getByRole('button', { name: 'Réinitialiser' }).click();
    await expect(picker.locator('.leaflet-marker-icon')).toHaveCount(0);
    await expect(page.getByLabel('Latitude')).toHaveValue('');
    await expect(picker.locator('[data-point-picker-manual]')).toHaveValue('0');
    await expect(picker.locator('[data-point-picker-reset]')).toHaveValue('1');
    await expect(picker.locator('[data-point-picker-empty]')).toBeVisible();

    expect(serverErrors, 'the application returned a server error').toEqual([]);
    expect(pageErrors, 'uncaught JavaScript error in the browser').toEqual([]);
});
