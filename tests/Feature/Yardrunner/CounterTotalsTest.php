<?php

namespace Tests\Feature\YardRunner;

use App\Enums\PaymentTerms;
use App\Enums\StockMovementType;
use App\Enums\Unit;
use App\Enums\UserRole;
use App\Inventory\InventoryLedger;
use App\Models\Customer;
use App\Models\Location;
use App\Models\Order;
use App\Models\Organization;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The counter takes the amount it shows: the quote the till displays and
 * the sale it records come to the same cent, deposits, fees and exemptions
 * included. Flat 13% tax.
 */
class CounterTotalsTest extends TestCase
{
    use RefreshDatabase;

    private Location $yard;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        config(['yardrunner.tax.driver' => 'flat', 'yardrunner.tax.flat_rate' => 0.13, 'yardrunner.payments.driver' => 'fake']);

        $this->owner = $this->signInToNewTenant();
        $this->yard = Location::query()->firstOrFail();
        $this->yard->update(['address_line1' => '100 Dundas St E', 'city' => 'Waterdown', 'region' => 'ON', 'postal_code' => 'L9H 7L6']);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function product(array $attributes = []): Product
    {
        $product = Product::factory()->create(['unit' => Unit::Bag, 'price_cents' => 1_000, ...$attributes]);
        app(InventoryLedger::class)->record($product, $this->yard, 1_000_000, StockMovementType::Receipt);

        return $product;
    }

    /**
     * @param  list<array<string, mixed>>  $lines
     * @return array<string, mixed>
     */
    private function quote(array $lines, ?Organization $organization = null): array
    {
        return $this->getJson(route('counter.prices', ['location_id' => $this->yard->id, 'organization_id' => $organization?->id, 'lines' => $lines]))->assertOk()->json();
    }

    /**
     * @param  list<array<string, mixed>>  $lines
     * @param  array<string, mixed>  $extra
     */
    private function sell(array $lines, array $extra = []): ?Order
    {
        $before = (int) Order::query()->max('id');
        $this->post(route('counter.store'), ['location_id' => $this->yard->id, 'settlement' => 'prepaid', 'tender' => 'card_terminal', 'lines' => $lines, ...$extra]);

        return Order::query()->where('id', '>', $before)->first();
    }

    public function test_the_till_shows_pallet_deposits_before_payment(): void
    {
        $pavers = $this->product(['unit' => Unit::SquareFoot, 'price_cents' => 545, 'pallet_deposit' => true, 'per_pallet' => 115]);
        $pallet = $pavers->units()->create(['name' => 'Pallet', 'factor' => 115, 'price_cents' => 59_900, 'position' => 2]);
        $lines = [['product_id' => $pavers->id, 'product_unit_id' => $pallet->id, 'quantity' => 1]];

        $quote = $this->quote($lines);
        $this->assertSame([59_900, 7_787, 2_500, 70_187], [$quote['subtotal_cents'], $quote['tax_cents'], $quote['deposit_cents'], $quote['total_cents']]);

        // $700 isn't enough, $710 is, with $8.13 back.
        $this->assertNull($this->sell($lines, ['tender' => 'cash', 'tendered' => '700', 'expected_total_cents' => 70_187]));
        $order = $this->sell($lines, ['tender' => 'cash', 'tendered' => '710', 'expected_total_cents' => 70_187]);
        $this->assertSame(70_187, $order?->amount_paid_cents);
        $this->get(route('counter.receipt', ['order' => $order, 'change' => 813]))->assertOk();
    }

    public function test_the_till_leaves_tax_off_exempt_accounts_and_untaxed_items(): void
    {
        $taxed = $this->product();
        $untaxed = $this->product(['taxable' => false]);
        $lines = [['product_id' => $taxed->id, 'quantity' => 1], ['product_id' => $untaxed->id, 'quantity' => 1]];

        $this->assertSame(130, $this->quote($lines)['tax_cents']);
        $exempt = Organization::factory()->create(['tax_exempt' => true]);
        $this->assertSame(0, $this->quote($lines, $exempt)['tax_cents']);
    }

    public function test_random_carts_come_to_what_checkout_records(): void
    {
        mt_srand(7);
        $this->put(route('returns-settings.update'), [
            'restocking_percent' => 15, 'pallet_deposits' => true, 'pallet_deposit' => '25.00', 'return_window_days' => 30,
            'pallet_usage_fees' => true, 'pallet_usage_fee' => '9.99',
        ])->assertSessionHasNoErrors();

        $products = [];
        for ($i = 0; $i < 8; $i++) {
            $product = $this->product([
                'price_cents' => mt_rand(1, 99_999), 'taxable' => $i % 4 !== 0,
                'pallet_deposit' => $i % 2 === 0, 'pallet_usage_fee' => $i % 3 === 0, 'per_pallet' => $i % 5 === 0 ? null : mt_rand(10, 120),
            ]);
            $products[] = [$product, $product->units()->create(['name' => "Unit {$i}", 'factor' => mt_rand(1_500, 90_000) / 1_000, 'price_cents' => mt_rand(100, 500_000), 'deposit_cents' => $i % 3 === 0 ? 1_500 : 0, 'position' => 2])];
        }

        for ($cart = 0; $cart < 25; $cart++) {
            $lines = [];
            foreach ((array) array_rand($products, mt_rand(2, 5)) as $key) {
                [$product, $unit] = $products[$key];
                $lines[] = ['product_id' => $product->id, 'quantity' => mt_rand(1, 90_000) / 1_000, ...(mt_rand(0, 1) ? ['product_unit_id' => $unit->id] : [])];
            }

            $quote = $this->quote($lines);
            $order = $this->sell($lines, ['expected_total_cents' => $quote['total_cents']]);

            $this->assertNotNull($order, json_encode([$lines, $quote]) ?: '');
            $this->assertSame(
                [$quote['subtotal_cents'] + $quote['pallet_fee_cents'], $quote['tax_cents'], $quote['deposit_cents'], $quote['total_cents']],
                [$order->subtotal_cents, $order->tax_cents, $order->deposit_cents, $order->amount_paid_cents],
            );
        }
    }

    public function test_a_sale_is_refused_when_the_total_moved_since_it_was_shown(): void
    {
        $mortar = $this->product();
        $lines = [['product_id' => $mortar->id, 'quantity' => 1]];
        $shown = $this->quote($lines)['total_cents'];
        $mortar->update(['price_cents' => 1_200]);
        $mortar->units()->update(['price_cents' => 1_200]);

        $this->assertNull($this->sell($lines, ['expected_total_cents' => $shown]));
        $this->assertSame(0, Order::query()->count());
        $this->assertNotNull($this->sell($lines, ['expected_total_cents' => 1_356]));
    }

    public function test_a_free_item_can_be_rung_up(): void
    {
        $free = $this->product(['price_cents' => 0]);
        $order = $this->sell([['product_id' => $free->id, 'quantity' => 1]], ['expected_total_cents' => 0]);

        $this->assertSame(['fulfilled', 'paid', 'paid', 0], [$order?->status->value, $order?->payment_status->value, $order?->invoice?->status, $order?->payments()->count()]);
    }

    public function test_credit_can_be_overridden_at_the_till_with_permission_and_a_reason(): void
    {
        $held = Organization::factory()->withCredit(100_000, PaymentTerms::Net30)->create(['credit_hold' => true]);
        $lines = [['product_id' => $this->product()->id, 'quantity' => 1]];
        $account = ['organization_id' => $held->id, 'settlement' => 'account', 'tender' => null];

        $this->get(route('counter.show'))->assertInertia(fn ($page) => $page->where('canOverrideCredit', true));
        $this->assertNull($this->sell($lines, $account));
        $order = $this->sell($lines, [...$account, 'override_reason' => 'Paid the arrears by e-Transfer']);
        $this->assertSame($this->owner->id, $order?->credit_override_by);

        $sales = User::factory()->create(['tenant_id' => $this->owner->tenant_id, 'role' => UserRole::Sales, 'roles' => [UserRole::Sales->value]]);
        $sales->setYards([$this->yard->id]);
        $this->actingAs($sales->refresh());
        $this->get(route('counter.show'))->assertInertia(fn ($page) => $page->where('canOverrideCredit', false));
        $this->assertNull($this->sell($lines, [...$account, 'override_reason' => 'Please']));
    }

    public function test_someone_elses_contact_cannot_charge_an_account(): void
    {
        $account = Organization::factory()->withCredit(100_000, PaymentTerms::Net30)->create();
        $stranger = Customer::factory()->create(['organization_id' => Organization::factory()->create()->id]);
        $contact = Customer::factory()->create(['organization_id' => $account->id]);
        $lines = [['product_id' => $this->product()->id, 'quantity' => 1]];
        $charge = ['organization_id' => $account->id, 'settlement' => 'account', 'tender' => null];

        $this->assertNull($this->sell($lines, [...$charge, 'customer_id' => $stranger->id]));
        $this->assertNotNull($this->sell($lines, [...$charge, 'customer_id' => $contact->id]));
    }

    public function test_junk_quantities_are_left_out_of_the_quote_and_refused_at_checkout(): void
    {
        $mortar = $this->product();

        foreach (['abc', '0', '-3', '', '1e99'] as $junk) {
            $this->assertSame(0, $this->quote([['product_id' => $mortar->id, 'quantity' => $junk]])['total_cents']);
            $this->assertNull($this->sell([['product_id' => $mortar->id, 'quantity' => $junk]]));
        }
    }

    public function test_another_yards_till_cant_be_priced(): void
    {
        $other = Location::factory()->create();
        $sales = User::factory()->create(['tenant_id' => $this->owner->tenant_id, 'role' => UserRole::Sales, 'roles' => [UserRole::Sales->value]]);
        $sales->setYards([$this->yard->id]);

        $this->actingAs($sales->refresh())->getJson(route('counter.prices', ['location_id' => $other->id]))->assertNotFound();
    }
}
