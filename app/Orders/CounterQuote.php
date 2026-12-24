<?php

namespace App\Orders;

use App\Models\Location;
use App\Models\Organization;
use App\Models\Product;
use App\Models\ProductUnit;
use App\Pricing\PriceResolver;
use App\Receivables\PalletCount;
use App\Receivables\ReturnsSettings;
use App\Support\Money;
use App\Tax\FlatRateTaxCalculator;
use App\Tax\TaxAddress;
use App\Tax\TaxCalculationFailed;
use App\Tax\TaxCalculator;
use App\Tax\TaxLine;
use App\Tax\TaxRequest;
use App\Tenancy\CurrentTenant;
use Illuminate\Support\Facades\Cache;

/**
 * What a counter sale will come to, before anything is saved: account
 * prices, pallet usage fees, tax (exemptions included) and deposits. The
 * cashier takes this amount, so it has to match what RecalculateOrder
 * charges at checkout; CounterTotalsTest holds the two together, and the
 * sale is refused if they ever differ.
 */
class CounterQuote
{
    /** Stripe Tax bills per calculation, so the same cart is only asked about once. */
    private const REMEMBER_MINUTES = 10;

    public function __construct(
        private readonly PriceResolver $prices,
        private readonly TaxCalculator $tax,
    ) {}

    /**
     * @param  array<int, array{product: Product, unit: ProductUnit|null, quantity: string}>  $lines  keyed by cart line
     * @return array<string, mixed>
     */
    public function handle(Location $yard, ?Organization $organization, array $lines): array
    {
        $returns = ReturnsSettings::current();
        $depositEach = $returns->palletDepositAt($yard);
        $feeEach = $returns->palletUsageFeeAt($yard);

        $out = [];
        $taxLines = [];
        $goods = 0;
        $fees = 0;
        $deposits = 0;

        foreach ($lines as $i => ['product' => $product, 'unit' => $unit, 'quantity' => $quantity]) {
            $unit ??= $product->baseUnit;
            $resolved = $this->prices->unitPrice($product, $organization, $quantity, $unit);
            $total = Money::extend($quantity, $resolved->cents);
            $pallets = PalletCount::for($product, (float) $quantity, (float) ($unit !== null ? $unit->toBase($quantity) : $quantity));
            $fee = $product->pallet_usage_fee ? $pallets * $feeEach : 0;

            $out[$i] = ['price_cents' => $resolved->cents, 'source' => $resolved->source, 'total_cents' => $total];
            $goods += $total;
            $fees += $fee;
            $deposits += Money::extend($quantity, $unit !== null ? $unit->deposit_cents : 0) + ($product->pallet_deposit ? $pallets * $depositEach : 0);

            $code = $product->taxable ? $product->tax_code : TaxLine::NONTAXABLE;
            $taxLines[] = new TaxLine("line_{$i}", $total, $code);
            if ($fee > 0) {
                $taxLines[] = new TaxLine("pallet_fee_{$i}", $fee, $code);
            }
        }

        $problem = null;
        $tax = 0;

        try {
            $tax = $taxLines === [] ? 0 : $this->tax($yard, $organization, $taxLines);
        } catch (TaxCalculationFailed $e) {
            $problem = $e->getMessage();
        }

        return [
            // An object, so gaps in the cart's line numbers survive as keys.
            'lines' => (object) $out,
            'subtotal_cents' => $goods,
            'pallet_fee_cents' => $fees,
            'tax_cents' => $tax,
            'deposit_cents' => $deposits,
            'total_cents' => $goods + $fees + $tax + $deposits,
            'problem' => $problem,
        ];
    }

    /**
     * @param  list<TaxLine>  $lines
     */
    private function tax(Location $yard, ?Organization $organization, array $lines): int
    {
        $address = TaxAddress::fromArray($yard->addressForTax());

        if (! $address->isComplete()) {
            throw new TaxCalculationFailed("Add an address for {$yard->name} so tax can be calculated.");
        }

        $request = new TaxRequest(CurrentTenant::get()->currency ?? 'CAD', $address, $lines, (bool) $organization?->tax_exempt);

        if ($this->tax instanceof FlatRateTaxCalculator) {
            return $this->tax->calculate($request)->totalCents;
        }

        return (int) Cache::remember(
            'counter-tax:'.CurrentTenant::id().':'.hash('sha256', serialize($request)),
            now()->addMinutes(self::REMEMBER_MINUTES),
            fn () => $this->tax->calculate($request)->totalCents,
        );
    }
}
