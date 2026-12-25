// End-to-end: finance — a bank statement in, a receipt photographed by
// the treasurer, and the two associated.
//
// WHY THIS SCENARIO EXISTS
// ----------------------------------------------------------------------------
// The finance module carries the biggest browser-JS surface in the
// repository with NO Vitest file at all — all of it inline in its Twig
// templates. Three of its shapes are exactly the class of thing only a
// real browser against a real server can pin:
//
//   1. The receipt grid is rendered TWICE, by two implementations that
//      must not drift: Twig draws the first page server-side, and the
//      live search re-draws the same cards client-side from JSON
//      (receiptCardHtml() in receipts/list.html.twig). The search round
//      trip below forces both renderers over the same receipt.
//   2. The receipt upload REWRITES THE BYTES before submitting: an image
//      is decoded, downscaled on a canvas and re-encoded as JPEG in the
//      form's own submit handler — the file stored is one the test never
//      supplied (same class as the account-photo downscale, different
//      implementation).
//   3. Association (receipt ↔ movement) happens in a modal fed by a live
//      movement search, and the movements exist because the REAL BNP
//      import parsed a statement whose IBAN column had to match the
//      account — the cross-feature chain a unit's treasurer actually
//      lives.
import { expect, test } from '@playwright/test';

import { answerCookieBanner } from '../support/cookie-banner.js';
import { closeModal, openModal } from '../support/modal.js';
import { loginAsAdmin } from '../support/admin-login.js';
import { pngBuffer } from '../support/png.js';
import { scaled } from '../support/timeouts.js';

const ACCOUNT_NAME = `Compte reçus E2E ${Date.now()}`;
// Its own, not the BE71 0961 2345 6769 two other specs give THEIR accounts:
// the import sends a statement to the account carrying its IBAN, and two
// active accounts sharing one are ambiguous — the lines would be set aside.
const ACCOUNT_IBAN = 'BE21 0012 3456 7803';

/** A BNP Fortis export whose "Numéro de compte" matches the account. */
/**
 * A statement date, `dd/mm/yyyy`, guaranteed to fall inside the CURRENT
 * scout year.
 *
 * These two lines used to be written 01/07/2026 and 03/07/2026 outright.
 * That was inside the scout year on the day it was written and stopped
 * being so at 00:00 on 1 September 2026, when the year became 2026-2027
 * and July went from « this year » to « last year » — the import then
 * read the file, filed neither line where the spec was looking, and the
 * « 2 ligne(s) lue(s), 2 nouvelle(s) » it waits for never appeared.
 *
 * Relative to today is not enough on its own either: on 1 September,
 * « three days ago » is still August, which is the previous scout year
 * again. So the offset is clamped to the year's own first day — the same
 * rule scripts/e2e-support.php applies to the membership fixtures it
 * seeds, and for exactly the same reason.
 *
 * @param {number} daysAgo
 */
function statementDate(daysAgo) {
    // Brussels, not the runner's timezone. Node here is not the process
    // that decides which scout year a movement lands in — PHP is, and
    // Core\Config\AppClock pins PHP to Europe/Brussels. On a CI runner
    // set to UTC those two disagree for the two hours before midnight
    // UTC, which on 31 August is the difference between « this scout
    // year » and « last one »: this spec computed August dates while the
    // application had already turned September, and the import filed
    // neither line where the assertion was looking.
    //
    // Exactly the bug scripts/e2e-support.php's own clock fix addresses
    // one layer down, and it has to be answered here too because this
    // date is computed in Node before PHP ever sees it.
    const inBrussels = (date) => new Intl.DateTimeFormat('en-CA', {
        timeZone: 'Europe/Brussels',
        year: 'numeric',
        month: '2-digit',
        day: '2-digit',
    }).format(date);

    const today = inBrussels(new Date());
    const [year, month] = today.split('-').map(Number);
    // A scout year opens on 1 September (Core\Config\ScoutYearService::
    // labelForDate()).
    const yearStart = `${month >= 9 ? year : year - 1}-09-01`;

    const wanted = inBrussels(new Date(Date.now() - daysAgo * 24 * 60 * 60 * 1000));
    // Both are YYYY-MM-DD, so a string comparison is a date comparison.
    const [y, m, d] = (wanted < yearStart ? yearStart : wanted).split('-');

    return `${d}/${m}/${y}`;
}

function bnpStatement() {
    const iban = ACCOUNT_IBAN.replace(/ /g, '');
    const spent = statementDate(3);
    const received = statementDate(1);

    return [
        "﻿Nº de séquence;Date d'exécution;Date valeur;Montant;Devise du compte;Numéro de compte;Type de transaction;Contrepartie;Nom de la contrepartie;Communication;Détails;Statut;Motif du refus",
        `2026-;${spent};${spent};-45,90;EUR;${iban};Virement en euros;BE00000000000002;Colruyt Namur;Courses camp;VIREMENT EN EUROS COLRUYT NAMUR COMMUNICATION : COURSES CAMP REFERENCE BANQUE : 2610010000000001 ;Accepté;`,
        `2026-;${received};${received};120,00;EUR;${iban};Virement en euros;BE00000000000003;Parent Dupont;Participation camp;VIREMENT EN EUROS PARENT DUPONT COMMUNICATION : PARTICIPATION CAMP REFERENCE BANQUE : 2610010000000002 ;Accepté;`,
    ].join('\n');
}

test('a statement imports, a receipt uploads through the client-side resize, and the live search and association close the loop', async ({ page }) => {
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
    /** @type {string[]} */
    const alerts = [];
    page.on('dialog', async (dialog) => {
        if (dialog.type() === 'confirm') {
            await dialog.accept();
            return;
        }
        alerts.push(dialog.message());
        await dialog.dismiss();
    });

    await loginAsAdmin(page);
    await answerCookieBanner(page);

    // ---------------------------------------------------------------
    // A bank account — active the moment it carries an IBAN and holder.
    // ---------------------------------------------------------------
    await page.goto('/config/finance/accounts', { waitUntil: 'domcontentloaded' });
    await page.getByRole('button', { name: 'Nouveau compte' }).click();
    await page.getByLabel(/^Nom \*$/).fill(ACCOUNT_NAME);
    await page.getByLabel('IBAN').fill(ACCOUNT_IBAN);
    await page.getByLabel('Nom du titulaire').fill('Unité de test E2E');
    await page.getByRole('button', { name: 'Enregistrer' }).click();
    await expect(page.getByRole('row', { name: new RegExp(ACCOUNT_NAME) })).toBeVisible();

    // ---------------------------------------------------------------
    // The statement: the real BNP parser, the real IBAN lookup — there is
    // no account to choose, the file's own IBAN sends it to ACCOUNT_NAME —
    // and the first import's mandatory closing balance.
    // ---------------------------------------------------------------
    await page.goto('/finance/import', { waitUntil: 'load' });
    await page.getByLabel('Fichier du relevé').setInputFiles({
        name: 'releve-bnp.csv',
        mimeType: 'text/csv',
        buffer: Buffer.from(bnpStatement(), 'utf8'),
    });
    await page.getByLabel('Solde après ce relevé').fill('574,10');
    await page.getByRole('button', { name: 'Importer' }).click();

    await expect(page.getByText('2 ligne(s) lue(s), 2 nouvelle(s)', { exact: false })).toBeVisible({ timeout: scaled(15_000) });
    await page.getByRole('link', { name: 'Voir les mouvements' }).click();
    await page.waitForURL(/\/finance\/movements\?account_id=\d+/, { waitUntil: 'load' });
    // Kept for the second visit at the end. A bare /finance/movements
    // shows the first ACTIVE account BY NAME
    // (FinanceService::resolveSelectedAccount() falls through to
    // $accounts[0]), which is a global the whole suite shares: the moment
    // another spec creates an account sorting ahead of this one, the last
    // assertion below stops looking at this account's movements. It did.
    const movementsUrl = page.url();
    // The list renders every row twice (desktop table + phone cards) —
    // only the visible copy proves anything.
    await expect(page.getByText('Colruyt Namur').filter({ visible: true }).first()).toBeVisible();

    // The desktop description is a native keyboard control. Opening it
    // must still read the owning row's data rather than the button's.
    const movementRow = page.locator('tr.movement-row').filter({ hasText: 'Colruyt Namur' }).first();
    const details = await openModal(page, 'movement-details-modal', () =>
        movementRow.locator('[data-movement-details]').press('Enter'));
    const expectedLabel = await movementRow.getAttribute('data-label');
    expect(expectedLabel).toBeTruthy();
    await expect(details.locator('#md-label')).toHaveText(expectedLabel);
    await closeModal(page, 'movement-details-modal', () =>
        details.locator('[data-bs-dismiss="modal"]').first().click());

    // ---------------------------------------------------------------
    // The receipt. A 2000×1500 PNG goes in; the submit handler decodes
    // it, downscales it on a canvas and re-encodes it as JPEG — the
    // stored file is the browser's, not ours.
    // ---------------------------------------------------------------
    await page.goto(`/finance/receipts`, { waitUntil: 'load' });
    // `exact`, because « Compte » is a substring of half the labels this
    // module ships. The receipts page grew a « Changer le compte du reçu »
    // dialog with its own « Nouveau compte » select, and a loose match then
    // resolved to three elements and failed as a strict-mode violation — on
    // a page this spec was not even testing the dialog of. Exact costs
    // nothing and does not rot when a page gains a control.
    await page.getByLabel('Compte', { exact: true }).selectOption({ label: ACCOUNT_NAME });
    await page.waitForURL(/\/finance\/receipts\?account_id=\d+/, { waitUntil: 'load' });

    await page.getByRole('link', { name: 'Ajouter un reçu' }).click();
    await page.waitForURL(/\/finance\/receipts\/new/, { waitUntil: 'load' });

    await page.locator('#receipt-files').setInputFiles({
        name: 'ticket-colruyt.png',
        mimeType: 'image/png',
        buffer: pngBuffer(2000, 1500, [235, 235, 230, 255]),
    });
    await page.getByRole('button', { name: 'Ajouter' }).click();
    await page.waitForURL(/\/finance\/receipts\?/, { waitUntil: 'load' });

    // Server-side first paint (Twig): the card is there, and its name
    // says .jpg — the client re-encoded the PNG before the POST.
    const grid = page.locator('#receipts-grid');
    await expect(grid.getByText('ticket-colruyt.jpg')).toBeVisible();

    // ---------------------------------------------------------------
    // The live search: the same card re-drawn client-side from JSON —
    // the second of the two renderers that must agree.
    // ---------------------------------------------------------------
    const search = page.locator('#receipts-search');
    await search.fill('introuvable-xyz');
    await expect(grid.getByText('ticket-colruyt.jpg')).toHaveCount(0);
    await expect(grid.getByText('Aucun reçu', { exact: false })).toBeVisible();

    await search.fill('ticket-colruyt');
    await expect(grid.getByText('ticket-colruyt.jpg'), 'the JS-rendered card must come back for a matching search').toBeVisible();

    // ---------------------------------------------------------------
    // Association: the modal's own movement search, then the pick.
    // ---------------------------------------------------------------
    const associateModal = await openModal(page, 'associate-modal', () =>
        grid.getByRole('button', { name: 'Associer' }).click());

    // The searchable label is the movement's own description (its
    // communication line), not the counterparty.
    //
    // The pick waits for the list to answer THIS query — `aria-busy` is
    // gone only once the latest search is drawn. The dialog opens on a
    // near-date search whose list already holds « Courses camp », so
    // without that wait the click landed on the opening search's button
    // while the typed search was on its way: when its answer replaced the
    // list between press and release, the browser fired no click at all,
    // the dialog stayed open, and the assertion below timed out. That is
    // how this spec failed in the security scan (#520) — the dialog had
    // long finished opening, no animation was involved. Holding the mouse
    // down across the re-render reproduces it every time.
    const results = associateModal.locator('#associate-results');
    await associateModal.locator('#associate-search').fill('Courses');
    await expect(results).not.toHaveAttribute('aria-busy', 'true');
    const movementChoice = results.getByRole('button', { name: /Courses camp/ }).first();
    await expect(movementChoice).toBeVisible();

    // Choosing the movement associates it and closes the dialog; the
    // card's status block flips from "Associer" to the movement link.
    await closeModal(page, 'associate-modal', () => movementChoice.click());
    await expect(grid.getByText(/Associé|mouvement/i).first()).toBeVisible();

    // And from the movement's side, the attachments panel counts it —
    // asked for by account id, never by whatever the page defaults to.
    await page.goto(movementsUrl, { waitUntil: 'load' });
    await expect(page.getByText('Colruyt Namur').filter({ visible: true }).first()).toBeVisible();

    expect(alerts, 'the page reported an error through window.alert()').toEqual([]);
    expect(serverErrors, 'the application returned a server error').toEqual([]);
    expect(pageErrors, 'uncaught JavaScript error in the browser').toEqual([]);
});
