// End-to-end support: what a rental contract cannot be generated without.
//
// Annex 8.1 of the Walloon tourism code requires a camp-site rental
// contract to state the renter's address and the address of the asset let,
// and the site refuses to generate one without them (issue #977). Every
// rental spec that presses « Générer le contrat » therefore gives both
// first, the way a unit and a renter give them — never by weakening the
// guard. The renter's comes with the request since #1944.
import { expect } from '@playwright/test';

import { openCard } from './collapsible-card.js';
import { openSectionEditor } from './section-editor.js';

/**
 * Writes the asset's address in the « Contrat » section of its settings.
 *
 * @param {import('@playwright/test').Page} page a manager of the asset
 * @param {string} slug
 * @param {string} address
 */
export async function giveAssetAddress(page, slug, address) {
    await page.goto(`/mes-locations/${slug}/reglages`, { waitUntil: 'load' });
    const dialog = await openSectionEditor(page, 'contrat-edit');
    await dialog.locator('textarea[name="asset_address"]').fill(address);
    await dialog.getByRole('button', { name: 'Enregistrer le contrat' }).click();
    await expect(page.locator('#contrat')).toContainText(address);
}

/**
 * Gives the renter's address on the public request form, in « Coordonnées
 * de facturation » — required there since #1944, in the browser as well
 * as on the server, so a spec that leaves it out never submits. The
 * country arrives as BE and is left so.
 *
 * @param {import('@playwright/test').Page} page the request form
 * @param {string} address
 */
export async function fillRenterAddress(page, address) {
    await page.locator('input[name="billing_address"]').fill(address);
    await expect(page.locator('input[name="billing_country"]')).toHaveValue('BE');
}

/**
 * Opens one page of the renter's tracking space (#2003) through its own
 * navigation, as they do.
 *
 * @param {import('@playwright/test').Page} renter
 * @param {'Tableau de bord'|'Messages'|'Informations'|'Coordonnées'} name
 */
export async function openTrackingPage(renter, name) {
    const suffix = { 'Tableau de bord': '', Messages: '/messages', Informations: '/informations',
        Coordonnées: '/coordonnees' }[name];
    await renter.locator('#rental-tracking-picker').getByRole('link', { name }).click();
    await renter.waitForURL(new RegExp(`/locations/suivi/\\d+/[0-9a-f]{64}${suffix}$`), { waitUntil: 'load' });
}

/**
 * Names the group's responsible person on site from the renter's own
 * tracking space, in « Vos coordonnées de facturation » of « Coordonnées »,
 * and goes back to its dashboard. The address came
 * with the request (`fillRenterAddress()`) and the box shows it back; it
 * arrives open, « À compléter », because the request never asks who is
 * responsible on site, and folds as « Enregistrées » once they are named.
 *
 * @param {import('@playwright/test').Page} renter the renter's tracking page
 * @param {string} address the address the request gave
 */
export async function giveOnSiteContact(renter, address) {
    await openTrackingPage(renter, 'Coordonnées');
    await expect(renter.locator('#facturation')).toContainText('À compléter');
    const panel = await openCard(renter, 'facturation');
    await expect(panel.locator('input[name="billing_address"]')).toHaveValue(address);
    await panel.locator('input[name="on_site_contact_name"]').fill('Paul Lemaire');
    await panel.locator('input[name="on_site_contact_phone"]').fill('0470 98 76 54');
    await panel.getByRole('button', { name: 'Enregistrer' }).click();
    await expect(renter.locator('#facturation')).toContainText('Enregistrées');
    await openTrackingPage(renter, 'Tableau de bord');
}
