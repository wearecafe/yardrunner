import { test as base, expect } from '@playwright/test';
import type { Page } from '@playwright/test';

/**
 * A page that fails its test on any script error, server error or nested form, so a
 * blank screen or a crash can't pass unnoticed.
 */
export const test = base.extend({
    page: async ({ page }, use) => {
        const problems: string[] = [];
        page.on('pageerror', (e) => problems.push(`Script: ${e.message}`));
        page.on('response', (r) => {
            if (r.status() >= 500) {
                problems.push(`${r.status()}: ${r.url()}`);
            }
        });

        // A form inside a form looks fine and silently never posts.
        await page.addInitScript(() => {
            setInterval(() => {
                if (document.querySelector('form form')) {
                    throw new Error(`Form inside a form: ${location.pathname}`);
                }
            }, 250);
        });

        await use(page);
        expect(problems).toEqual([]);
    },
});

export { expect };

/** The demo yard's people (docs/claude/demo-and-uat.md). */
export type Persona =
    | 'Gord Hessels'
    | 'Lisa Marchetti'
    | 'Ryan Tran'
    | 'Owen Bakker'
    | 'Sam Rinaldi';

export async function signIn(page: Page, name: Persona): Promise<void> {
    // Leave first: a request still in flight would sign the last person back in.
    await page.goto('about:blank');
    await page.context().clearCookies();
    await page.goto('/demo');
    await page.getByRole('button', { name }).click();
    await page.waitForURL((url) => url.pathname !== '/demo');
}

/** The amount beside a label in a totals list. */
export function amount(page: Page, label: string) {
    return page
        .locator('dl')
        .last()
        .locator('dt', { hasText: new RegExp(`^${label}$`) })
        .locator('xpath=following-sibling::dd[1]');
}

/** Draw a squiggle in a signature box. */
export async function sign(page: Page): Promise<void> {
    const box = page.locator('canvas');
    await box.scrollIntoViewIfNeeded();
    const at = await box.boundingBox();

    if (!at) {
        throw new Error('No signature box on the page.');
    }

    await page.mouse.move(at.x + 30, at.y + at.height / 2);
    await page.mouse.down();
    await page.mouse.move(at.x + 90, at.y + 20, { steps: 5 });
    await page.mouse.move(at.x + 150, at.y + at.height - 20, { steps: 5 });
    await page.mouse.up();
}

/** A 1 × 1 photo to upload. */
export const photo = {
    name: 'licence.png',
    mimeType: 'image/png',
    buffer: Buffer.from(
        'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==',
        'base64',
    ),
};
