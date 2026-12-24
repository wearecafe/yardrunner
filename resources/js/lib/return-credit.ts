/**
 * What a return will credit, worked out the way the server does it
 * (App\Receivables\ProcessReturn), so staff can quote the amount before
 * issuing the credit note.
 */
export type ReturnableLine = {
    quantity: string;
    returned: string;
    returned_containers: string;
    containers_out: string;
    unit_price_cents: number;
    line_total_cents: number;
    tax_cents: number;
    container_deposit_cents: number;
    fee_pallets: number;
    pallet_fee_cents: number;
    pallet_fee_tax_cents: number;
    per_pallet: number;
    unit_factor: string;
};

export type ReturnCondition = 'good' | 'damaged' | 'container';

export type ReturnRow = { quantity: string; condition: ReturnCondition };

/** A quantity typed by a person; anything that isn't one counts as none. */
export function typedQuantity(value: string): number {
    const quantity = Number(value);

    return Number.isFinite(quantity) && quantity > 0 ? quantity : 0;
}

export function lineCredit(line: ReturnableLine, row: ReturnRow) {
    const quantity = typedQuantity(row.quantity);
    const ordered = Number(line.quantity);
    const whole = (q: number) => q + 1e-9 >= ordered;

    const containersBefore = Number(line.returned_containers);
    const containers = Math.min(quantity, Number(line.containers_out));
    const depositFor = (q: number) =>
        whole(q)
            ? line.container_deposit_cents
            : Math.round((line.container_deposit_cents * q) / ordered);
    const deposit =
        containers > 0
            ? depositFor(containersBefore + containers) -
              depositFor(containersBefore)
            : 0;

    if (row.condition === 'container' || quantity === 0) {
        return { goods: 0, tax: 0, deposit, palletFee: 0, palletFeeTax: 0 };
    }

    const before = Number(line.returned);
    const after = before + quantity;
    const amountFor = (q: number) =>
        whole(q)
            ? line.line_total_cents
            : Math.round((Math.round(q * 1000) * line.unit_price_cents) / 1000);
    const taxFor = (q: number) =>
        line.line_total_cents > 0
            ? Math.round(
                  (line.tax_cents * amountFor(q)) / line.line_total_cents,
              )
            : 0;

    // Usage fees come back only on full pallets of unused product.
    const fullPallets = (q: number) =>
        Math.min(
            line.fee_pallets,
            Math.floor(
                (line.per_pallet > 0
                    ? (q * Number(line.unit_factor || 1)) / line.per_pallet
                    : q) + 1e-9,
            ),
        );
    const feeEach =
        line.fee_pallets > 0
            ? Math.floor(line.pallet_fee_cents / line.fee_pallets)
            : 0;
    const feeTaxFor = (pallets: number) =>
        line.fee_pallets > 0
            ? Math.round(
                  (line.pallet_fee_tax_cents * pallets) / line.fee_pallets,
              )
            : 0;

    return {
        goods: amountFor(after) - amountFor(before),
        tax: taxFor(after) - taxFor(before),
        deposit,
        palletFee: (fullPallets(after) - fullPallets(before)) * feeEach,
        palletFeeTax:
            feeTaxFor(fullPallets(after)) - feeTaxFor(fullPallets(before)),
    };
}

export function returnCredit(
    lines: ReturnableLine[],
    rows: ReturnRow[],
    restockingPercent: string,
) {
    const sum = {
        goods: 0,
        tax: 0,
        deposit: 0,
        palletFee: 0,
        restockable: 0,
        restockableTax: 0,
    };

    rows.forEach((row, i) => {
        const credit = lineCredit(lines[i], row);
        sum.goods += credit.goods;
        sum.tax += credit.tax + credit.palletFeeTax;
        sum.deposit += credit.deposit;
        sum.palletFee += credit.palletFee;

        if (row.condition === 'good') {
            sum.restockable += credit.goods;
            sum.restockableTax += credit.tax;
        }
    });

    const percent = Number(restockingPercent);
    const fee = Math.round(
        (sum.restockable * (Number.isFinite(percent) ? percent : 0)) / 100,
    );
    const feeTax =
        sum.restockable > 0
            ? Math.round((sum.restockableTax * fee) / sum.restockable)
            : 0;
    const tax = sum.tax - feeTax;

    return {
        goods: sum.goods,
        fee,
        tax,
        deposit: sum.deposit,
        palletFee: sum.palletFee,
        total: sum.goods - fee + tax + sum.deposit + sum.palletFee,
    };
}
