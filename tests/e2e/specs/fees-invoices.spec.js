// Real login and application entry point; all invoice data are synthetic.
import { expect, test } from '@playwright/test';
import { execFile } from 'node:child_process';
import { promisify } from 'node:util';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { loginAsAdmin } from '../support/admin-login.js';
import { answerCookieBanner } from '../support/cookie-banner.js';

const execFileAsync = promisify(execFile);
const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../../..');

async function fixture(action, stamp) {
    await execFileAsync('php', [path.join(root, 'scripts/e2e-support.php'), 'fees-invoice-fixture',
        action, process.env.E2E_INSTANCE_DIR, stamp], { timeout: 30_000 });
}

test('invoice limits remain explicit on mobile and desktop', async ({ page }, testInfo) => {
    const stamp = `fees${Date.now().toString(36)}${testInfo.repeatEachIndex}`;
    const failures = [];
    page.on('pageerror', error => failures.push(error.message));
    page.on('response', response => {
        if (response.status() >= 500) failures.push(`HTTP ${response.status()}: ${response.url()}`);
    });
    try {
        await fixture('seed', stamp);
        await loginAsAdmin(page);
        await answerCookieBanner(page);
        for (const width of [375, 1280]) {
            await page.setViewportSize({ width, height: 900 });
            await page.goto('/admin/fees/factures', { waitUntil: 'load' });
            const link = page.getByRole('link', { name: `TEST-VERIFY-${stamp}`, exact: true });
            const row = page.getByRole('row').filter({ has: link });
            await expect(row).toContainText(/Vérification partielle|Non vérifiable/);
            await expect(row.locator('.text-bg-success')).toHaveCount(0);
            expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth)).toBe(true);
            await testInfo.attach(`invoice-list-${width}`, { body: await row.screenshot(), contentType: 'image/png' });
            await link.click();
            await expect(page.getByText('Aucune photographie du roster', { exact: false })).toBeVisible();
            await expect(page.getByRole('heading', { name: 'Limites de vérification', exact: true })).toBeVisible();
            await expect(page.locator('tbody')).toContainText('COT_IAM_LOCAL');
            await expect(page.locator('tbody')).toContainText('COT_INVITE');
            await expect(page.locator('#fees-conforming-lines')).toHaveCount(0);
            expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth)).toBe(true);
            await testInfo.attach(`invoice-report-${width}`, { body: await page.screenshot({ fullPage: true }), contentType: 'image/png' });
        }
        expect(failures).toEqual([]);
    } finally {
        await fixture('clear', stamp);
    }
});
