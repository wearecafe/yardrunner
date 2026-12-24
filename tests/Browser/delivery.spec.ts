import { amount, expect, sign, signIn, test } from './support/yard';

test.use({ viewport: { width: 1280, height: 1000 } });

test('an order is written, picked, loaded, sent out and signed for', async ({
    page,
}) => {
    await signIn(page, 'Gord Hessels');
    await page.goto('/orders/create');
    await page.getByLabel('Organization').selectOption('Brantwood Landscaping');
    await page.getByLabel('Fulfillment').selectOption('Delivery');
    await page.getByRole('button', { name: 'Start order' }).click();
    await expect(page.getByText('The street field is required.')).toBeVisible();

    await page.getByLabel('Street').fill('251 Hamilton St N');
    await page.getByLabel('City').fill('Waterdown');
    await page.getByLabel('Postal code').fill('L8B 1B4');
    await page.getByRole('button', { name: 'Start order' }).click();
    await page.waitForURL(/\/orders\/\d+$/);
    const order = page.url();

    const mortar = await page
        .locator('#order-products option[value*="Type S mortar"]')
        .getAttribute('value');
    await page.getByLabel('Add item').fill(mortar ?? '');
    await page.getByLabel('Quantity').fill('10');
    await page.getByRole('button', { name: 'Add', exact: true }).click();
    await expect(
        page.getByRole('cell', { name: /Type S mortar/ }),
    ).toBeVisible();
    await expect(amount(page, 'Subtotal')).toHaveText('$217.50');
    await page.getByRole('button', { name: 'Confirm on account' }).click();
    await expect(
        page.getByRole('button', { name: 'Confirm on account' }),
    ).toHaveCount(0);
    const number = (
        await page.getByRole('heading', { level: 1 }).innerText()
    ).split(/\s/)[0];

    await signIn(page, 'Owen Bakker');
    await page.goto('/queue');
    await page.getByRole('button', { name: new RegExp(`^${number}`) }).click();
    await page.getByRole('button', { name: 'Claim and start picking' }).click();
    await page.getByRole('link', { name: 'Open on picker' }).click();
    await page.getByRole('button', { name: 'Picked', exact: true }).click();
    await page.getByRole('button', { name: 'Mark picked' }).click();
    await page.getByRole('button', { name: 'Mark loaded' }).click();
    await expect(page.getByRole('button', { name: 'Mark loaded' })).toHaveCount(
        0,
    );

    // Dispatch drags it onto Sam's truck at two.
    await signIn(page, 'Lisa Marchetti');
    await page.goto('/dispatch');
    const stop = page.getByRole('button', { name: new RegExp(number) });
    const truck = await page.getByText('Truck 2').last().boundingBox();
    const two = await page.getByText('2', { exact: true }).last().boundingBox();
    const from = await stop.boundingBox();

    if (!truck || !two || !from) {
        throw new Error('The dispatch board isn’t there.');
    }

    await page.mouse.move(from.x + 20, from.y + 10);
    await page.mouse.down();
    await page.mouse.move(two.x + 5, truck.y + 20, { steps: 8 });
    await page.mouse.up();
    await expect(stop).toContainText('Scheduled');

    // Sam, on his phone.

    await page.setViewportSize({ width: 390, height: 844 });
    await signIn(page, 'Sam Rinaldi');
    await page.goto('/driver');
    await page
        .getByRole('listitem')
        .filter({ hasText: '2:00 pm' })
        .getByRole('link')
        .first()
        .click();
    await page.waitForURL(/\/driver\/stops\//);
    await expect(page.getByText(number)).toBeVisible();
    await page.getByRole('button', { name: 'On my way' }).click();
    await page.getByRole('link', { name: 'Proof of delivery' }).click();
    await page.getByLabel('Received by').fill('Mike Brant');
    await sign(page);
    await page.getByRole('button', { name: 'Delivered' }).click();
    await expect(page.getByText('Received by Mike Brant')).toBeVisible();
    await expect(page.getByAltText('Signature of Mike Brant')).toBeVisible();

    await page.setViewportSize({ width: 1280, height: 1000 });
    await signIn(page, 'Gord Hessels');
    await page.goto(order);
    await expect(page.getByRole('heading', { level: 1 })).toContainText(
        'Released',
    );
    await expect(page.getByText(/signed by Mike Brant/)).toBeVisible();
    // 10 × $15.25 + $65.00 delivery + 13%.
    await expect(amount(page, 'Total')).toHaveText('$245.78');
});
