import { describe, expect, it } from 'vite-plus/test';
import { returnCredit, typedQuantity } from './return-credit';
import type { ReturnableLine } from './return-credit';

function line(attributes: Partial<ReturnableLine> = {}): ReturnableLine {
    return {
        quantity: '1.000',
        returned: '0.000',
        returned_containers: '0.000',
        containers_out: '0.000',
        unit_price_cents: 10_000,
        line_total_cents: 10_000,
        tax_cents: 1_300,
        container_deposit_cents: 0,
        fee_pallets: 0,
        pallet_fee_cents: 0,
        pallet_fee_tax_cents: 0,
        per_pallet: 0,
        unit_factor: '1.000000',
        ...attributes,
    };
}

describe('returnCredit', () => {
    it('keeps the restocking fee’s tax to the goods it was charged on', () => {
        // Taxed item written off, untaxed item restocked at 15%.
        const credit = returnCredit(
            [line(), line({ tax_cents: 0 })],
            [
                { quantity: '1', condition: 'damaged' },
                { quantity: '1', condition: 'good' },
            ],
            '15',
        );

        expect(credit).toMatchObject({ fee: 1_500, tax: 1_300, total: 19_800 });
    });

    it('credits a bulk bag’s deposit with its goods, or empty', () => {
        const bags = line({
            quantity: '2.000',
            containers_out: '2.000',
            unit_price_cents: 9_000,
            line_total_cents: 18_000,
            tax_cents: 2_340,
            container_deposit_cents: 6_000,
        });

        expect(
            returnCredit([bags], [{ quantity: '2', condition: 'good' }], '0')
                .total,
        ).toBe(26_340);
        expect(
            returnCredit(
                [bags],
                [{ quantity: '1', condition: 'container' }],
                '15',
            ),
        ).toMatchObject({ goods: 0, tax: 0, fee: 0, deposit: 3_000 });
    });

    it('adds up to what was charged when a line comes back in parts', () => {
        let total = 0;

        for (const returned of ['0', '0.5', '1']) {
            total += returnCredit(
                [
                    line({
                        quantity: '1.500',
                        returned,
                        unit_price_cents: 999,
                        line_total_cents: 1_499,
                        tax_cents: 195,
                    }),
                ],
                [{ quantity: '0.5', condition: 'good' }],
                '0',
            ).total;
        }

        expect(total).toBe(1_694);
    });

    it('counts anything that isn’t a quantity as none', () => {
        expect(typedQuantity('abc')).toBe(0);
        expect(typedQuantity('-2')).toBe(0);
        expect(typedQuantity('1.5')).toBe(1.5);
    });
});
