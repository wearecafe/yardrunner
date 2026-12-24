import type { Page } from '@playwright/test';
import { amount, expect, signIn, test } from './support/yard';

/** Tap an item in and wait for the server's total. */
async function ring(page: Page, item: string, unit?: string, quantity = '1') {
    await page.getByRole('button', { name: item }).first().click();

    if (unit) {
        await page.getByLabel('Unit').selectOption({ label: unit });
    }

    await page.getByLabel(/ quantity$/).fill(quantity);
}

const take = (page: Page) => page.getByRole('button', { name: /^Take \$/ });

test.beforeEach(async ({ page }) => {
    await signIn(page, 'Ryan Tran');
    await page.goto('/counter');
});

test('a pallet of pavers for cash, deposit and all', async ({ page }) => {
    await ring(page, 'Paver, 60 mm, charcoal', 'Pallet (115 sq ft)');

    // $599.00 + 13% = $676.87, and a $25 pallet deposit.
    await expect(take(page)).toHaveText('Take $701.87');
    await expect(amount(page, 'Tax')).toHaveText('$77.87');
    await expect(amount(page, 'Refundable deposits')).toHaveText('$25.00');

    await page.getByRole('button', { name: 'Cash', exact: true }).click();
    await page.getByLabel('Cash tendered').fill('700');
    await take(page).click();
    await expect(page.getByText('Not enough cash tendered.')).toBeVisible();

    await page.getByLabel('Cash tendered').fill('710');
    await expect(page.getByText('Change $8.13')).toBeVisible();
    await take(page).click();

    await page.waitForURL(/\/counter\/receipt\//);
    await expect(page.getByText('Change due: $8.13')).toBeVisible();
    await expect(page.locator('body')).toContainText('Total$701.87');
});

test('an amount that has to round is sold as pallets and layers', async ({
    page,
}) => {
    await ring(page, 'Paver, 80 mm, natural', 'Square foot (rounds)', '100');
    await page
        .getByRole('button', { name: /^Use 1 × Pallet .* \+ 2 × Layer/ })
        .click();

    // $529.00 + 2 × $54.90 = $638.80, HST $83.04, two pallets at $25.
    await expect(take(page)).toHaveText('Take $771.84');
    await take(page).click();
    await page.waitForURL(/\/counter\/receipt\//);
});

test('an account pays its own price, on account', async ({ page }) => {
    await page.getByPlaceholder(/Walk-in/).fill('Brantwood');
    await page.getByRole('option', { name: /Brantwood/ }).click();
    await ring(page, 'Type S mortar', undefined, '2');
    await expect(page.getByText('account price')).toBeVisible();
    // Contractor price $15.25: $30.50 + $3.97.
    await expect(take(page)).toHaveText('Take $34.47');

    await page
        .getByRole('button', { name: 'Charge to Brantwood Landscaping' })
        .click();
    await page.getByRole('button', { name: 'Charge to account' }).click();
    await page.waitForURL(/\/counter\/receipt\//);
    await expect(page.locator('body')).toContainText(
        '$34.47 on your statement',
    );
});

test('an account on hold needs a reason from someone who may override', async ({
    page,
}) => {
    const chargeKerncliff = async () => {
        await page.getByPlaceholder(/Walk-in/).fill('Kerncliff');
        await page.getByRole('option', { name: /Kerncliff/ }).click();
        await ring(page, 'Type S mortar');
        await page
            .getByRole('button', { name: 'Charge to Kerncliff Homes' })
            .click();
        await page.getByRole('button', { name: 'Charge to account' }).click();
        await expect(page.getByText(/on credit hold/)).toBeVisible();
    };

    await chargeKerncliff();
    const reason = page.getByLabel('Reason to override the credit limit');
    await expect(reason).toHaveCount(0);

    await signIn(page, 'Gord Hessels');
    await page.goto('/counter');
    await chargeKerncliff();
    await reason.fill('Arrears paid this morning');
    await page.getByRole('button', { name: 'Charge to account' }).click();
    await page.waitForURL(/\/counter\/receipt\//);
});

test('nothing is taken for a quantity that isn’t one', async ({ page }) => {
    await ring(page, 'Type S mortar', undefined, 'abc');
    await expect(page.getByText('Enter a quantity.')).toBeVisible();
    await expect(page.getByRole('button', { name: /^Take/ })).toBeDisabled();
    await expect(page.locator('body')).not.toContainText('NaN');
});
