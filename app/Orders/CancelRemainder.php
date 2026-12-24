<?php

namespace App\Orders;

use App\Audit\Audit;
use App\Enums\OrderStatus;
use App\Enums\StopStatus;
use App\Jobs\ReverseTax;
use App\Models\CreditNote;
use App\Models\Order;
use App\Models\OrderLine;
use App\Models\Sequence;
use App\Models\User;
use App\Receivables\PalletCount;
use App\Receivables\UseCredit;
use App\Support\Money;
use App\Tenancy\BusinessDay;
use Illuminate\Support\Facades\DB;

/**
 * Cancels what's left of an order that has shipped in part. What went out
 * stays invoiced; the rest is credited with its tax, deposits and pallet
 * fees, and the credit comes off what the order still owes. The delivery
 * fee stays, since a load went out.
 */
class CancelRemainder
{
    public function __construct(private readonly UseCredit $credits) {}

    public function handle(Order $order, User $user): ?CreditNote
    {
        return DB::transaction(function () use ($order, $user) {
            /** @var Order $locked */
            $locked = Order::query()->lockForUpdate()->findOrFail($order->id);

            if ($locked->status !== OrderStatus::Confirmed || ! $locked->hasShipped()) {
                OrderRules::fail('Only an order that has shipped in part can have the rest cancelled.');
            }

            CancelOrder::dropPickLists($locked);

            $rows = array_values($locked->lines()->with('product')->orderBy('position')->orderBy('id')->get()
                ->filter(fn (OrderLine $line) => $line->remainingQuantity() > 0)
                ->map(fn (OrderLine $line) => $this->unshipped($line))
                ->all());

            $credit = $this->credit($locked, $rows, $user);

            $locked->forceFill([
                'status' => OrderStatus::Fulfilled,
                'fulfillment_status' => 'shipped',
                'fulfilled_at' => now(),
            ])->save();
            $locked->stops()->whereNotIn('status', [StopStatus::Done->value, StopStatus::Cancelled->value])->update(['status' => StopStatus::Cancelled->value]);

            Audit::record($locked, 'rest cancelled', note: $credit !== null
                ? "What hadn’t shipped was cancelled: {$credit->number} for ".Money::format($credit->total_cents)
                : 'What hadn’t shipped was cancelled');

            if ($credit !== null && $locked->balanceCents() > 0) {
                $this->credits->apply($credit, $locked, $user);
            }

            $order->refresh();

            return $credit;
        });
    }

    /**
     * What a line was charged for the part that never shipped: everything
     * charged, less what the shipped part costs, so the two always add up.
     *
     * @return array{line: OrderLine, attributes: array<string, mixed>, deposit: int}
     */
    private function unshipped(OrderLine $line): array
    {
        $shipped = (float) $line->shipped_quantity;
        $left = $line->remainingQuantity();
        $deposits = $line->container_deposit_cents - $line->containerDepositFor($shipped);

        if ($line->pallets > 0) {
            $unused = $line->pallets - PalletCount::upTo($line, $shipped, $line->pallets);
            $deposits += $unused * $line->palletDepositEach();
        }

        $fee = 0;
        $feeTax = 0;
        if ($line->fee_pallets > 0) {
            $used = PalletCount::upTo($line, $shipped, $line->fee_pallets);
            $fee = ($line->fee_pallets - $used) * intdiv($line->pallet_fee_cents, $line->fee_pallets);
            $feeTax = $line->pallet_fee_tax_cents - (int) round($line->pallet_fee_tax_cents * $used / $line->fee_pallets);
        }

        return ['line' => $line, 'deposit' => $deposits, 'attributes' => [
            'order_line_id' => $line->id,
            'product_id' => $line->product_id,
            'description' => $line->description,
            'quantity' => $left,
            'unit' => $line->unit,
            'base_quantity' => $left * (float) ($line->unit_factor ?: 1),
            'unit_price_cents' => $line->unit_price_cents,
            // Never left the yard, so the cost booked with the invoice comes back too.
            'unit_cost_cents' => $line->unit_cost_cents,
            'line_total_cents' => $line->line_total_cents - $line->amountFor($shipped),
            'tax_cents' => $line->tax_cents - $line->taxFor($shipped),
            'deposit_cents' => $deposits,
            'pallet_fee_cents' => $fee,
            'pallet_fee_tax_cents' => $feeTax,
            'restock' => true,
        ]];
    }

    /**
     * @param  list<array{line: OrderLine, attributes: array<string, mixed>, deposit: int}>  $rows
     */
    private function credit(Order $order, array $rows, User $user): ?CreditNote
    {
        $sum = fn (string $key) => (int) array_sum(array_map(fn (array $row) => $row['attributes'][$key], $rows));
        $goods = $sum('line_total_cents');
        $tax = $sum('tax_cents') + $sum('pallet_fee_tax_cents');
        $total = $goods + $tax + $sum('pallet_fee_cents') + $sum('deposit_cents');

        if ($total <= 0) {
            return null;
        }

        $credit = CreditNote::query()->create([
            'number' => 'CN-'.Sequence::next('credit_notes'),
            'kind' => CreditNote::UNSHIPPED,
            'organization_id' => $order->organization_id,
            'customer_id' => $order->customer_id,
            'order_id' => $order->id,
            'location_id' => $order->location_id,
            'reason' => 'Cancelled before it shipped',
            'issued_on' => BusinessDay::today($order->tenant)->toDateString(),
            'subtotal_cents' => $goods,
            'pallet_fee_cents' => $sum('pallet_fee_cents'),
            'tax_cents' => $tax,
            'deposit_cents' => $sum('deposit_cents'),
            'total_cents' => $total,
            'created_by' => $user->id,
        ]);

        foreach ($rows as $row) {
            $credit->lines()->create($row['attributes']);
        }

        if ($order->tax_transaction_ref !== null && $credit->tax_cents > 0) {
            ReverseTax::dispatch('credit_note', $credit->id)->afterCommit();
        }

        return $credit;
    }
}
