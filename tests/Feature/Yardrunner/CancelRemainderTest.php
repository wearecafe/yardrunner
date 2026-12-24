<?php

namespace Tests\Feature\YardRunner;

use App\Accounting\QuickBooks\QuickBooks;
use App\Enums\IntegrationProvider;
use App\Enums\PaymentTerms;
use App\Enums\StockMovementType;
use App\Enums\Unit;
use App\Enums\UserRole;
use App\Fulfillment\LoadShipment;
use App\Fulfillment\StartPicking;
use App\Inventory\InventoryLedger;
use App\Models\CreditNote;
use App\Models\Integration;
use App\Models\Location;
use App\Models\Order;
use App\Models\Organization;
use App\Models\PalletMovement;
use App\Models\Product;
use App\Models\User;
use App\Reports\ProfitFilters;
use App\Reports\ProfitReport;
use App\Tax\ReverseSalesTax;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\Support\FakeQuickBooks;
use Tests\TestCase;

/**
 * Cancelling an order that shipped in part: what went out stays invoiced
 * and the rest is credited, exactly. Flat 13% tax.
 */
class CancelRemainderTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Location $yard;

    private Organization $org;

    private Product $pavers;

    protected function setUp(): void
    {
        parent::setUp();

        config(['yardrunner.tax.driver' => 'flat', 'yardrunner.tax.flat_rate' => 0.13, 'yardrunner.payments.driver' => 'fake']);

        $this->user = $this->signInToNewTenant();
        $this->yard = Location::query()->firstOrFail();
        $this->yard->update(['address_line1' => '100 Dundas St E', 'city' => 'Waterdown', 'region' => 'ON', 'postal_code' => 'L9H 7L6']);
        $this->org = Organization::factory()->withCredit(10_000_000, PaymentTerms::Net30)->create();
        $this->put(route('returns-settings.update'), [
            'restocking_percent' => 15, 'pallet_deposits' => true, 'pallet_deposit' => '25.00', 'return_window_days' => 30,
            'pallet_usage_fees' => true, 'pallet_usage_fee' => '10.00',
        ])->assertSessionHasNoErrors();

        // 100 sq ft a pallet at $5, costing $2.
        $this->pavers = Product::factory()->create(['unit' => Unit::SquareFoot, 'price_cents' => 500, 'pallet_deposit' => true, 'pallet_usage_fee' => true, 'per_pallet' => 100]);
        app(InventoryLedger::class)->record($this->pavers, $this->yard, 1_000, StockMovementType::Receipt, unitCostCents: 200);
    }

    private function order(float $quantity, string $settlement = 'account'): Order
    {
        $this->post(route('orders.store'), ['type' => 'sale', 'organization_id' => $this->org->id, 'location_id' => $this->yard->id, 'fulfillment' => 'pickup']);
        $order = Order::query()->latest('id')->firstOrFail();
        $this->post(route('orders.lines.store', $order), ['product_id' => $this->pavers->id, 'quantity' => $quantity])->assertSessionHasNoErrors();
        $this->post(route('orders.confirm', $order), ['settlement' => $settlement])->assertSessionHasNoErrors();

        return $order->refresh();
    }

    private function ship(Order $order, float $quantity): void
    {
        $line = $order->lines()->firstOrFail();
        $shipment = app(StartPicking::class)->handle($order->refresh(), $this->user, $this->user, [$line->id => $quantity]);
        app(LoadShipment::class)->handle($shipment, $this->user);
        $order->refresh();
    }

    public function test_the_unshipped_part_is_credited_and_the_rest_stays_owed(): void
    {
        // 300 sq ft: $1,500 + 3 × $10 fees = $1,530, HST $198.90, deposits $75.
        $order = $this->order(300);
        $this->assertSame(180_390, $order->amountDueCents());
        $this->ship($order, 100);

        $this->post(route('orders.cancel', $order))->assertSessionHasErrors('order');
        $this->post(route('orders.cancel-rest', $order))->assertSessionHasNoErrors();
        $order->refresh();
        $credit = CreditNote::query()->firstOrFail();

        // One pallet went out: $510 + $66.30 + $25 still owed.
        $this->assertSame(['fulfilled', 'open', 60_130], [$order->status->value, $order->invoice?->status, $order->balanceCents()]);
        $this->assertSame([100_000, 2_000, 13_260, 5_000, 120_260, 'used'], [$credit->subtotal_cents, $credit->pallet_fee_cents, $credit->tax_cents, $credit->deposit_cents, $credit->total_cents, $credit->status]);
        $this->assertSame(1, (int) PalletMovement::query()->sum('quantity'));

        // The yard keeps the stock and the cost of what never left.
        $this->assertSame('900.000', $this->pavers->stockLevels()->value('on_hand'));
        $lines = app(ProfitReport::class)->summary(ProfitFilters::fromInput([], 'America/Toronto'))['lines'];
        $this->assertSame([-100_000, -40_000], [$lines['returns'], $lines['returned_to_stock']]);

        // Its tax reversal adds up to the credit's tax.
        $this->assertSame($credit->tax_cents, array_sum(array_map(fn ($l) => $l->taxCents, ReverseSalesTax::lines($credit->load('lines')))));

        $this->get(route('credit-notes.show', $credit))->assertOk();
        $this->get(route('orders.show', $order))->assertOk();
        $this->post(route('orders.cancel-rest', $order))->assertSessionHasErrors('order');
        $this->assertSame(1, CreditNote::query()->count());
    }

    public function test_what_was_paid_for_and_never_shipped_is_left_as_credit_to_refund(): void
    {
        $order = $this->order(300, 'prepaid');
        $this->post(route('orders.payments.store', $order), ['tender' => 'cash', 'amount' => '1803.90'])->assertSessionHasNoErrors();
        $this->ship($order, 100);

        $this->post(route('orders.refund-and-cancel', $order))->assertSessionHasErrors('order');
        $this->post(route('orders.cancel-rest', $order))->assertSessionHasNoErrors();
        $this->assertSame(120_260, CreditNote::query()->firstOrFail()->remainingCents());
        $this->assertSame(0, $order->refresh()->balanceCents());
    }

    public function test_a_later_return_only_covers_what_shipped(): void
    {
        $order = $this->order(300);
        $this->ship($order, 100);
        $this->post(route('orders.cancel-rest', $order));
        $line = $order->lines()->firstOrFail();

        $back = fn (int $quantity) => $this->post(route('orders.returns.store', $order), ['restocking_percent' => 0, 'lines' => [['order_line_id' => $line->id, 'quantity' => $quantity]]]);
        $back(101)->assertSessionHasErrors('lines');
        $back(100)->assertSessionHasNoErrors();

        // Goods, fee and tax on the one pallet: with the first credit, everything but its deposit.
        $this->assertSame(180_390 - 2_500, (int) CreditNote::query()->sum('total_cents'));
    }

    public function test_cancelling_clears_pick_lists_so_nothing_more_ships(): void
    {
        $order = $this->order(100);
        $shipment = app(StartPicking::class)->handle($order, $this->user, $this->user);
        $this->post(route('orders.cancel', $order))->assertSessionHasNoErrors();
        $this->assertSame(0, $order->shipments()->count());

        // A tablet that still has it open can't load it.
        $this->expectException(ValidationException::class);
        $shipment->exists = true;
        app(LoadShipment::class)->handle($shipment->setRelation('order', $order->refresh()), $this->user);
    }

    public function test_only_roles_that_cancel_orders_can_cancel_the_rest(): void
    {
        $order = $this->order(300);
        $this->ship($order, 100);

        foreach ([UserRole::YardCrew, UserRole::Driver, UserRole::Purchasing, UserRole::Accounts, UserRole::ServiceTech, UserRole::RentalDesk] as $role) {
            $user = User::factory()->create(['tenant_id' => $this->user->tenant_id]);
            $user->setRoles([$role])->save();
            $user->setYards([$this->yard->id]);
            $this->actingAs($user->refresh())->post(route('orders.cancel-rest', $order));
            $this->assertSame('confirmed', $order->refresh()->status->value, $role->value);
        }

        $this->signInToNewTenant();
        $this->post(route('orders.cancel-rest', $order->id))->assertNotFound();
    }

    public function test_quickbooks_gets_a_credit_memo_that_adds_up(): void
    {
        $qbo = (new FakeQuickBooks)->install();
        Integration::query()->create([
            'provider' => IntegrationProvider::QuickBooks,
            'external_account' => '9130',
            'credentials' => ['access_token' => 'access', 'refresh_token' => 'refresh', 'access_expires_at' => now()->addHour()->toIso8601String()],
            'settings' => [
                'start_date' => now()->subDays(2)->toDateString(),
                'accounts' => ['sales' => '1', 'delivery' => '2', 'rental' => '3', 'damage_waiver' => '4', 'restocking' => '5', 'adjustments' => '6', 'pallet_deposits' => '7', 'stripe_clearing' => '8', 'undeposited' => '9'],
                'tax_codes' => ['ON' => '20', 'QC' => '21', 'other' => '22', 'exempt' => '23'],
            ],
        ]);
        QuickBooks::forget();

        $order = $this->order(300);
        $this->ship($order, 100);
        $this->post(route('orders.cancel-rest', $order))->assertSessionHasNoErrors();

        $memo = $qbo->last('CreditMemo');
        $this->assertEqualsWithDelta(1_202.60, collect($memo['Line'])->sum('Amount') + $memo['TxnTaxDetail']['TotalTax'], 0.001);
    }
}
