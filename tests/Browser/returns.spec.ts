import { amount, expect, signIn, test } from './support/yard';

test('bulk bags come back empty, then full, for exactly what was paid', async ({
    page,
}) => {
    await signIn(page, 'Ryan Tran');
    await page.goto('/counter');
    await page
        .getByRole('button', { name: 'Limestone screenings' })
        .first()
        .click();
    await page.getByLabel('Unit').selectOption({ label: 'Bulk bag' });
    await page.getByLabel(/ quantity$/).fill('2');
    // 2 × $79.00 + 13% + 2 × $25 deposits.
    await page.getByRole('button', { name: 'Take $228.54' }).click();
    await page.waitForURL(/\/counter\/receipt\/(\d+)/);
    const order = page.url().match(/receipt\/(\d+)/)?.[1];

    // One bag comes back empty: its deposit, nothing else.
    await page.goto(`/orders/${order}/returns/create`);
    await page.getByLabel(/coming back$/).fill('1');
    await page.getByLabel('Condition').selectOption('container');
    await expect(amount(page, 'Credit')).toHaveText('$25.00');
    await page.getByRole('button', { name: 'Issue credit note' }).click();
    await page.waitForURL(/\/credit-notes\//);
    await expect(page.getByText('Empty container')).toBeVisible();
    await expect(amount(page, 'Credit')).toHaveText('$25.00');

    // Both bags of screenings come back with no restocking fee: the goods,
    // their tax and the one deposit still out.
    await page.goto(`/orders/${order}/returns/create`);
    await page.getByLabel(/coming back$/).fill('2');
    await page.getByLabel('Restocking fee (%)').fill('0');
    await expect(amount(page, 'Credit')).toHaveText('$203.54');
    await page.getByRole('button', { name: 'Issue credit note' }).click();
    await page.waitForURL(/\/credit-notes\//);
    await expect(amount(page, 'Credit')).toHaveText('$203.54');
});
