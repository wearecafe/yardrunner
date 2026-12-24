import type { Page } from '@playwright/test';
import { expect, photo, sign, signIn, test } from './support/yard';

/** A form date and time, some days from today. */
function at(days: number, time: string): string {
    const d = new Date();
    d.setDate(d.getDate() + days);

    return `${d.toLocaleDateString('en-CA', { timeZone: 'America/Toronto' })}T${time}`;
}

const warning = (page: Page) =>
    page.getByText('changed after the customer signed');

test('a mixer goes out and comes back: quote, signature, payment, both inspections', async ({
    page,
}) => {
    await signIn(page, 'Gord Hessels');
    await page.goto('/rentals/create');
    await page.getByLabel(/^Search customers/).fill('Jordan');
    await page.getByRole('option', { name: /Jordan Ross/ }).click();
    await page
        .getByLabel('Unit')
        .first()
        .selectOption({ label: 'Mortar mixer · MX-02' });
    await page.getByLabel('Out').fill(at(0, '00:05'));
    await page.getByLabel('Back').fill(at(1, '00:05'));
    await page.getByLabel('Payment').selectOption({
        label: 'Pay at the counter (cash, cheque, terminal)',
    });
    await page.getByRole('button', { name: 'Save quote' }).click();
    await page.waitForURL(/\/rentals\/\d+$/);
    const rental = page.url();
    await expect(page.getByText('$94.92')).toBeVisible();
    await page
        .getByRole('button', { name: 'Create agreement for signing' })
        .click();
    await page.waitForURL(/\/agreement$/);
    await page.getByLabel(/^I’ve read the terms/).check();
    await page.locator('#licence').setInputFiles(photo);
    await page.getByLabel('Printed name').fill('Jordan Ross');
    await sign(page);
    await page
        .getByRole('button', { name: 'Sign and continue to payment' })
        .click();
    await expect(page.getByText('Signed by Jordan Ross')).toBeVisible();
    await expect(page.getByText('$94.92 to pay.')).toBeVisible();

    // The waiver comes off after signing: staff are warned, and choose.
    await page.goto(rental);
    await expect(warning(page)).toHaveCount(0);
    await page.getByLabel(/^Damage waiver/).uncheck();
    await expect(page.getByText('$84.75').first()).toBeVisible();
    await page.getByRole('button', { name: 'Save changes' }).click();
    await expect(warning(page)).toBeVisible();
    await page.goto(`${rental}/inspect/check-out`);
    await expect(
        page.getByText('Changed after the customer signed.'),
    ).toBeVisible();
    await page.goto(rental);
    await page.getByRole('button', { name: 'Keep the signature' }).click();
    await expect(warning(page)).toHaveCount(0);

    // $75.00 + 13%, in cash.
    await page.getByLabel('Paid by').selectOption({ label: 'Cash' });
    await expect(page.getByLabel('Amount')).toHaveValue('84.75');
    await page.getByRole('button', { name: 'Record counter payment' }).click();
    await expect(
        page.getByRole('button', { name: 'Record counter payment' }),
    ).toHaveCount(0);

    await page.getByRole('link', { name: 'Check out equipment' }).click();
    await page.waitForURL(/check-out$/);
    await page.getByRole('button', { name: 'Cash' }).click();
    await page
        .getByRole('button', { name: 'Check out and hold deposit' })
        .click();
    await expect(page.getByText('R-1008 is out on rent.')).toBeVisible();

    // Back the same day, half a tank short.
    await page.getByRole('link', { name: 'Check in' }).click();
    await page.waitForURL(/\/inspect\//);
    await page.getByRole('button', { name: '½' }).click();
    await expect(page.getByText('$10.00')).toBeVisible();
    await page
        .getByRole('button', { name: 'Check in and release deposit' })
        .click();
    await expect(page.getByText('R-1008 checked in.')).toBeVisible();

    // $10.00 of fuel + 13% comes out of the deposit; the rest goes back.
    const main = page.locator('main');
    await expect(main).toContainText('Total$96.05');
    await expect(main).toContainText('Paid$96.05');
    await expect(main).toContainText('$188.70');
    await expect(main).toContainText('$11.30 applied to charges');
});
