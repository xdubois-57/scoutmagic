// End-to-end: the map of an event's location, in the chief's event dialog
// (issue #1894).
//
// WHY THIS SCENARIO EXISTS
// ----------------------------------------------------------------------------
// The calendar is the point picker's fourth screen, and the first to show
// it in a dialog OF ITS OWN: Bootstrap does not stack modals, so the event
// dialog hides, the map's opens, and the event dialog comes back with its
// fields untouched once the map closes (calendar-chief.js, openMap() and
// mapClosed()). Vitest drives that without Bootstrap — jsdom has no
// transition — and PHPUnit posts the six picker fields itself. Only a real
// page proves the swap happens, that Leaflet draws in a dialog opened after
// the page loaded, and that the point chosen there leaves with the event and
// comes back with it.
//
// The location stays empty on purpose: a typed one would send the server to
// Nominatim, which an end-to-end run must not reach. The point is typed into
// the coordinates, a human's point — the lock and the background lookup are
// PHPUnit's (Tests\Modules\Calendar\Service\CalendarEventPointTest).
import { expect, test } from '@playwright/test';

import { answerCookieBanner } from '../support/cookie-banner.js';
import { autoConfirm } from '../support/confirm-dialog.js';
import { loginAsAdmin } from '../support/admin-login.js';
import { closeModal, openModal } from '../support/modal.js';

const EVENT_TITLE = `Sortie sur la carte E2E ${Date.now()}`;

test('the event dialog places a point on the map, saves it with the event and shows it again', async ({ page }) => {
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
    await autoConfirm(page);
    await loginAsAdmin(page);
    await answerCookieBanner(page);
    await page.goto('/chefs/calendar', { waitUntil: 'load' });

    let modal = await openModal(page, 'eventModal', async () => {
        await page.locator('.calendar-day-cell--clickable[data-date$="-16"]').first().focus();
        await page.keyboard.press('Enter');
    });
    await modal.getByLabel('Titre').fill(EVENT_TITLE);
    await modal.getByLabel('Calendrier').selectOption({ label: 'Meute E2E' });
    await expect(modal.locator('#event-point-status')).toHaveText('Aucun point sur la carte.');

    // The event dialog gives way to the map's.
    let map = await openModal(page, 'eventMapModal', () =>
        modal.getByRole('button', { name: 'Placer la localisation sur la carte' }).click());
    await expect(modal).toBeHidden();
    await expect(map.locator('.leaflet-container')).toBeVisible();
    const box = await map.locator('.point-picker-map').boundingBox();
    expect(box?.height ?? 0).toBeGreaterThan(100);
    await map.getByLabel('Latitude').fill('50.125');
    await map.getByLabel('Longitude').fill('5.187');
    await map.getByLabel('Longitude').press('Tab');
    await expect(map.locator('.leaflet-marker-icon')).toHaveCount(1);
    await expect(map.locator('[data-point-picker-origin]')).toHaveText('Placé à la main');

    // « Utiliser ce point » brings the event dialog back, its title kept.
    await closeModal(page, 'eventMapModal', () => map.getByRole('button', { name: 'Utiliser ce point' }).click());
    await expect(modal).toHaveAttribute('data-e2e-modal', 'shown');
    await expect(modal.getByLabel('Titre')).toHaveValue(EVENT_TITLE);
    await expect(modal.locator('#event-point-status')).toContainText('Point placé sur la carte');

    await modal.getByRole('button', { name: 'Ajouter' }).click();
    await expect(page.locator('.calendar-event-bar', { hasText: EVENT_TITLE })).toBeVisible();
    await page.waitForLoadState('load');

    // Saved: the point comes back with the event, still a human's.
    modal = await openModal(page, 'eventModal', () =>
        page.locator('.calendar-event-bar--clickable', { hasText: EVENT_TITLE }).click());
    await expect(modal.locator('#event-point-status')).toHaveText('Point placé sur la carte (50.125000, 5.187000).');
    map = await openModal(page, 'eventMapModal', () =>
        modal.getByRole('button', { name: 'Placer la localisation sur la carte' }).click());
    await expect(map.getByLabel('Latitude')).toHaveValue('50.125000');
    await expect(map.locator('[data-point-picker-origin]')).toHaveText('Placé à la main');
    await closeModal(page, 'eventMapModal', () => map.getByRole('button', { name: 'Annuler' }).click());

    // Clean up: the provisioned calendar is shared by later scenarios.
    await expect(modal).toHaveAttribute('data-e2e-modal', 'shown');
    await modal.locator('#event-form-delete').click();
    await expect(page.locator('.calendar-event-bar', { hasText: EVENT_TITLE })).toHaveCount(0);

    expect(serverErrors, 'the application returned a server error').toEqual([]);
    expect(pageErrors, 'uncaught JavaScript error in the browser').toEqual([]);
});
