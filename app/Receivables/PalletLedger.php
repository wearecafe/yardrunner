<?php

namespace App\Receivables;

use App\Models\CreditNote;
use App\Models\Customer;
use App\Models\Location;
use App\Models\Organization;
use App\Models\PalletMovement;
use App\Models\Sequence;
use App\Models\Shipment;
use App\Models\User;
use App\Orders\OrderRules;
use App\Tenancy\BusinessDay;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Pallets out on deposit. They're counted out when a load leaves and
 * credited back, at what each was charged, when the customer returns them.
 */
class PalletLedger
{
    /**
     * @param  array<int, float>  $shippedBefore  order line id => quantity that had gone out before this load
     */
    public function shipped(Shipment $shipment, ?User $user, array $shippedBefore = []): void
    {
        $order = $shipment->order;
        $pallets = 0;
        $deposit = 0;

        foreach ($shipment->lines as $line) {
            $orderLine = $line->orderLine;

            if ($orderLine->pallets <= 0 || (float) $orderLine->quantity <= 0) {
                continue;
            }

            // Pallets out so far, less those that went on earlier loads, so a
            // line sent in parts never counts more than it was charged for.
            $before = $shippedBefore[$orderLine->id] ?? 0.0;
            $after = $before + $line->loadedQuantity();
            $count = PalletCount::upTo($orderLine, $after, $orderLine->pallets) - PalletCount::upTo($orderLine, $before, $orderLine->pallets);

            $pallets += $count;
            $deposit += $count * $orderLine->palletDepositEach();
        }

        if ($pallets > 0) {
            PalletMovement::query()->create([
                'organization_id' => $order->organization_id,
                'customer_id' => $order->customer_id,
                'order_id' => $order->id,
                'location_id' => $order->location_id,
                'quantity' => $pallets,
                'deposit_cents' => $deposit,
                'note' => "Shipped on {$order->number}",
                'user_id' => $user?->id,
            ]);
        }
    }

    public function outstanding(?Organization $organization = null, ?Customer $customer = null): int
    {
        return (int) $this->movements($organization, $customer)->sum('quantity');
    }

    /**
     * What each pallet still out was charged, oldest first: pallets come
     * back in the order they went out, whatever today's rate is.
     *
     * @return list<int> deposit in cents, one entry per pallet
     */
    public function held(?Organization $organization, ?Customer $customer = null, bool $lock = false): array
    {
        $each = [];
        $back = 0;

        foreach ($this->movements($organization, $customer)->when($lock, fn ($q) => $q->lockForUpdate())->oldest('id')->get() as $movement) {
            if ($movement->quantity <= 0) {
                $back -= $movement->quantity;

                continue;
            }

            // Cents that don't divide evenly go on the last pallets, so they add up to what was charged.
            for ($i = 0; $i < $movement->quantity; $i++) {
                $each[] = intdiv($movement->deposit_cents * ($i + 1), $movement->quantity) - intdiv($movement->deposit_cents * $i, $movement->quantity);
            }
        }

        return array_slice($each, $back);
    }

    /**
     * @return Builder<PalletMovement>
     */
    private function movements(?Organization $organization, ?Customer $customer): Builder
    {
        return PalletMovement::query()
            ->when($organization, fn ($q) => $q->where('organization_id', $organization?->id))
            ->when($customer && ! $organization, fn ($q) => $q->where('customer_id', $customer?->id));
    }

    /**
     * Pallets brought back: a credit note for their deposit.
     */
    public function returned(?Organization $organization, ?Customer $customer, int $count, Location $location, User $user): CreditNote
    {
        if ($count <= 0) {
            OrderRules::fail('Count at least one pallet.', 'count');
        }

        if ($organization === null && $customer === null) {
            OrderRules::fail('Pick who brought the pallets back.', 'organization_id');
        }

        return DB::transaction(function () use ($organization, $customer, $count, $location, $user) {
            $held = $this->held($organization, $customer, lock: true);
            $out = count($held);

            if ($count > $out) {
                OrderRules::fail("Only {$out} ".($out === 1 ? 'pallet is' : 'pallets are').' out on deposit.', 'count');
            }

            $deposit = array_sum(array_slice($held, 0, $count));

            $credit = CreditNote::query()->create([
                'number' => 'CN-'.Sequence::next('credit_notes'),
                'kind' => 'pallets',
                'organization_id' => $organization?->id,
                'customer_id' => $customer?->id,
                'location_id' => $location->id,
                'reason' => "{$count} ".($count === 1 ? 'pallet' : 'pallets').' returned',
                'deposit_cents' => $deposit,
                'total_cents' => $deposit,
                'issued_on' => BusinessDay::today()->toDateString(),
                'created_by' => $user->id,
            ]);

            PalletMovement::query()->create([
                'organization_id' => $organization?->id,
                'customer_id' => $customer?->id,
                'credit_note_id' => $credit->id,
                'location_id' => $location->id,
                'quantity' => -$count,
                'deposit_cents' => -$deposit,
                'note' => "Returned, {$credit->number}",
                'user_id' => $user->id,
            ]);

            return $credit;
        });
    }
}
