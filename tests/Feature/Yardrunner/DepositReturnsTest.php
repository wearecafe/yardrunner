<?php

namespace Tests\Feature\YardRunner;

use App\Enums\PaymentTerms;
use App\Enums\StockMovementType;
use App\Enums\Unit;
use App\Fulfillment\LoadShipment;
use App\Fulfillment\StartPicking;
use App\Inventory\InventoryLedger;
use App\Models\CreditNote;
use App\Models\Location;
use App\Models\Order;
use App\Models\Organization;
use App\Models\PalletMovement;
use App\Models\Product;
use App\Models\User;
use App\Tax\ReverseSalesTax;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Deposits come back at what was charged, and credits never add up to more
 * than the sale. Flat 13% tax.
 */
class DepositReturnsTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Location $yard;

    private Organization $org;

    protected function setUp(): void
    {
        parent::setUp();

        config(['yardrunner.tax.driver' => 'flat', 'yardrunner.tax.flat_rate' => 0.13, 'yardrunner.payments.driver' => 'fake']);

        $this->user = $this->signInToNewTenant();
        $this->yard = Location::query()->firstOrFail();
        $this->yard->update(['address_line1' => '100 Dundas St E', 'city' => 'Waterdown', 'region' => 'ON', 'postal_code' => 'L9H 7L6']);
        $this->org = Organization::factory()->withCredit(10_000_000, PaymentTerms::Net30)->create();
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function product(array $attributes = []): Product
    {
        $product = Product::factory()->create(['unit' => Unit::Bag, 'price_cents' => 1_000, ...$attributes]);
        app(InventoryLedger::class)->record($product, $this->yard, 10_000, StockMovementType::Receipt);

        return $product;
    }

    /**
     * @param  list<array<string, mixed>>  $lines
     */
    private function order(array $lines, bool $handOver = true): Order
    {
        $this->post(route('orders.store'), ['type' => 'sale', 'organization_id' => $this->org->id, 'location_id' => $this->yard->id, 'fulfillment' => 'pickup']);
        $order = Order::query()->latest('id')->firstOrFail();

        foreach ($lines as $line) {
            $this->post(route('orders.lines.store', $order), $line)->assertSessionHasNoErrors();
        }

        $this->post(route('orders.confirm', $order), ['settlement' => 'account'])->assertSessionHasNoErrors();

        if ($handOver) {
            $this->post(route('orders.fulfill', $order))->assertSessionHasNoErrors();
        }

        return $order->refresh();
    }

    /**
     * @param  list<array<string, mixed>>  $lines
     */
    private function giveBack(Order $order, array $lines, float $percent = 0): CreditNote
    {
        $this->post(route('orders.returns.store', $order), ['restocking_percent' => $percent, 'lines' => $lines])->assertSessionHasNoErrors();

        return CreditNote::query()->with('lines')->latest('id')->firstOrFail();
    }

    private function rate(string $deposit, bool $on = true): void
    {
        $this->put(route('returns-settings.update'), ['restocking_percent' => 15, 'pallet_deposits' => $on, 'pallet_deposit' => $deposit, 'return_window_days' => 30, 'pallet_usage_fees' => false, 'pallet_usage_fee' => ''])->assertSessionHasNoErrors();
    }

    public function test_bulk_bag_deposits_come_back_with_the_goods_or_empty_but_only_once(): void
    {
        $sand = $this->product();
        $bag = $sand->units()->create(['name' => 'Bulk bag', 'factor' => 10, 'price_cents' => 9_000, 'deposit_cents' => 3_000, 'position' => 2]);
        $order = $this->order([['product_id' => $sand->id, 'product_unit_id' => $bag->id, 'quantity' => 3]]);
        $line = $order->lines[0]->id;
        $this->assertSame(9_000, $order->deposit_cents);

        // The deposit is credited at what was charged, not today's.
        $bag->update(['deposit_cents' => 5_000]);

        $this->get(route('orders.returns.create', $order))->assertOk()->assertInertia(fn ($page) => $page->where('order.lines.0.containers_out', '3.000'));
        $empty = $this->giveBack($order, [['order_line_id' => $line, 'quantity' => 2, 'container_only' => true]], 15);
        $this->assertSame([6_000, 0, 6_000], [$empty->deposit_cents, $empty->subtotal_cents, $empty->total_cents]);
        $this->assertSame('9970.000', $sand->stockLevels()->value('on_hand'));
        $this->assertSame([], ReverseSalesTax::lines($empty));
        $this->get(route('credit-notes.show', $empty))->assertOk();

        $this->post(route('orders.returns.store', $order), ['lines' => [['order_line_id' => $line, 'quantity' => 2, 'container_only' => true]]])->assertSessionHasErrors('lines');

        // All three come back full: the goods for each, the deposit for the one bag still out.
        $full = $this->giveBack($order->refresh(), [['order_line_id' => $line, 'quantity' => 3]]);
        $this->assertSame([27_000, 3_510, 3_000], [$full->subtotal_cents, $full->tax_cents, $full->deposit_cents]);
        $this->assertSame($order->amountDueCents(), (int) CreditNote::query()->sum('total_cents'));
    }

    public function test_an_item_without_a_container_deposit_cant_come_back_empty(): void
    {
        $order = $this->order([['product_id' => $this->product()->id, 'quantity' => 1]]);
        $this->post(route('orders.returns.store', $order), ['lines' => [['order_line_id' => $order->lines[0]->id, 'quantity' => 1, 'container_only' => true]]])->assertSessionHasErrors('lines');
        $this->assertSame(0, CreditNote::query()->count());
    }

    public function test_a_pallet_split_over_loads_counts_once(): void
    {
        $block = $this->product(['pallet_deposit' => true, 'per_pallet' => 50]);
        $order = $this->order([['product_id' => $block->id, 'quantity' => 130]], handOver: false);
        $this->assertSame(7_500, $order->deposit_cents);

        $out = [];
        foreach ([20, 40, 70] as $quantity) {
            $shipment = app(StartPicking::class)->handle($order->refresh(), $this->user, $this->user, [$order->lines[0]->id => $quantity]);
            app(LoadShipment::class)->handle($shipment, $this->user);
            $out[] = (int) PalletMovement::query()->sum('quantity');
        }

        $this->assertSame([1, 2, 3], $out);
        $this->assertSame(7_500, (int) PalletMovement::query()->sum('deposit_cents'));
    }

    public function test_pallets_are_credited_at_what_each_was_charged_oldest_first(): void
    {
        $block = $this->product(['pallet_deposit' => true, 'per_pallet' => 50]);
        $this->order([['product_id' => $block->id, 'quantity' => 100]]);
        $this->rate('40.00');
        $this->order([['product_id' => $block->id, 'quantity' => 100]]);

        $this->get(route('returns.index'))->assertInertia(fn ($page) => $page->where('organizations.0.pallets_held', [2_500, 2_500, 4_000, 4_000]));

        $back = function (int $count): int {
            $this->post(route('pallet-returns.store'), ['organization_id' => $this->org->id, 'count' => $count, 'location_id' => $this->yard->id])->assertSessionHasNoErrors();

            return CreditNote::query()->latest('id')->firstOrFail()->total_cents;
        };

        // Turned off since: what's out can still come back.
        $this->rate('40.00', on: false);
        $this->assertSame([2_500, 6_500, 4_000], [$back(1), $back(2), $back(1)]);
        $this->post(route('pallet-returns.store'), ['organization_id' => $this->org->id, 'count' => 1, 'location_id' => $this->yard->id])->assertSessionHasErrors('count');
    }

    public function test_the_restocking_fees_tax_follows_the_goods_it_was_charged_on(): void
    {
        $taxed = $this->product(['price_cents' => 10_000]);
        $untaxed = $this->product(['price_cents' => 10_000, 'taxable' => false]);
        $order = $this->order([['product_id' => $taxed->id, 'quantity' => 1], ['product_id' => $untaxed->id, 'quantity' => 1]]);

        $credit = $this->giveBack($order, [
            ['order_line_id' => $order->lines[0]->id, 'quantity' => 1, 'restock' => false],
            ['order_line_id' => $order->lines[1]->id, 'quantity' => 1],
        ], 15);

        $this->assertSame([1_500, 1_300, 19_800], [$credit->restocking_fee_cents, $credit->tax_cents, $credit->total_cents]);
        $reversal = ReverseSalesTax::lines($credit);
        $this->assertSame([1_300, 0], array_map(fn ($l) => $l->taxCents, $reversal));
        $this->assertSame([10_000, 8_500], array_map(fn ($l) => $l->amountCents, $reversal));
    }

    public function test_returns_in_parts_add_up_to_what_was_charged(): void
    {
        $order = $this->order([['product_id' => $this->product(['price_cents' => 999])->id, 'quantity' => '1.500']]);

        foreach ([1, 2, 3] as $part) {
            $this->giveBack($order->refresh(), [['order_line_id' => $order->lines[0]->id, 'quantity' => 0.5]]);
        }

        $this->assertSame($order->total_cents, (int) CreditNote::query()->sum('total_cents'));
    }
}
