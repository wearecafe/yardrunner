<?php

namespace Tests\Feature\YardRunner;

use App\Enums\PaymentTerms;
use App\Enums\StockMovementType;
use App\Enums\Unit;
use App\Inventory\InventoryLedger;
use App\Models\CreditNote;
use App\Models\Customer;
use App\Models\CustomerDocument;
use App\Models\Location;
use App\Models\Order;
use App\Models\Organization;
use App\Models\PriceList;
use App\Models\PriceListItem;
use App\Models\Product;
use App\Models\Rental;
use App\Models\RentalUnit;
use App\Receivables\Aging;
use App\Receivables\Statement;
use App\Rentals\RentalPricer;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Dates follow the yard's clock, not the server's: at 7:30 pm in Ontario
 * it's already tomorrow in UTC.
 */
class BusinessDayTest extends TestCase
{
    use RefreshDatabase;

    private const TZ = 'America/Toronto';

    private Location $yard;

    protected function setUp(): void
    {
        parent::setUp();

        config(['yardrunner.tax.driver' => 'flat', 'yardrunner.tax.flat_rate' => 0.13, 'yardrunner.payments.driver' => 'fake']);
        $this->travelTo(CarbonImmutable::parse('2026-11-04 10:00', self::TZ));

        $this->signInToNewTenant();
        $this->yard = Location::query()->firstOrFail();
        $this->yard->update(['address_line1' => '100 Dundas St E', 'city' => 'Waterdown', 'region' => 'ON', 'postal_code' => 'L9H 7L6']);
    }

    private function order(Organization $org, Product $product): Order
    {
        $this->post(route('orders.store'), ['type' => 'sale', 'organization_id' => $org->id, 'location_id' => $this->yard->id, 'fulfillment' => 'pickup']);
        $order = Order::query()->latest('id')->firstOrFail();
        $this->post(route('orders.lines.store', $order), ['product_id' => $product->id, 'quantity' => 1])->assertSessionHasNoErrors();
        $this->post(route('orders.confirm', $order), ['settlement' => 'account'])->assertSessionHasNoErrors();
        $this->post(route('orders.fulfill', $order))->assertSessionHasNoErrors();

        return $order->refresh();
    }

    public function test_an_evening_still_counts_as_today(): void
    {
        $list = PriceList::factory()->create();
        $org = Organization::factory()->withCredit(10_000_000, PaymentTerms::Net30)->create(['price_list_id' => $list->id]);
        $product = Product::factory()->create(['unit' => Unit::Bag, 'price_cents' => 1_000]);
        app(InventoryLedger::class)->record($product, $this->yard, 100, StockMovementType::Receipt);
        PriceListItem::query()->create(['price_list_id' => $list->id, 'product_id' => $product->id, 'price_cents' => 700, 'min_quantity' => 1, 'ends_on' => '2026-11-30']);
        $earlier = $this->order($org, $product);
        $earlier->invoice()->update(['due_on' => '2026-11-30']);

        $this->travelTo(CarbonImmutable::parse('2026-11-30 19:30', self::TZ));

        // The sale price runs through the 30th, and the credit is dated the 30th.
        $this->assertSame(700, $this->order($org, $product)->lines[0]->unit_price_cents);
        $this->post(route('orders.returns.store', $earlier), ['lines' => [['order_line_id' => $earlier->lines[0]->id, 'quantity' => 1]]])->assertSessionHasNoErrors();
        $this->assertSame('2026-11-30', CreditNote::query()->firstOrFail()->issued_on->toDateString());

        // Due today isn't overdue, on either report.
        $this->assertSame(1_582, app(Aging::class)->byOrganization()->first()['buckets']['current'] ?? null);
        $this->assertSame(1_582, app(Statement::class)->for($org)['buckets']['current']);
        $this->get(route('dashboard'))->assertInertia(fn ($page) => $page->where('stats.sales_today_cents', 791));

        // A quote can still be good for today only.
        $this->post(route('orders.store'), ['type' => 'sale', 'organization_id' => $org->id, 'location_id' => $this->yard->id, 'fulfillment' => 'pickup']);
        $draft = Order::query()->latest('id')->firstOrFail();
        $this->post(route('orders.lines.store', $draft), ['product_id' => $product->id, 'quantity' => 1]);
        $this->post(route('orders.quote', $draft), ['expires_on' => '2026-11-30', 'email' => false])->assertSessionHasNoErrors();

        $this->travelTo(CarbonImmutable::parse('2026-12-01 08:00', self::TZ));
        $this->assertSame(1_000, $this->order($org, $product)->lines[0]->unit_price_cents);
        $this->assertSame(791, app(Aging::class)->byOrganization()->first()['buckets']['d30'] ?? null);
    }

    public function test_a_quote_and_a_licence_are_good_through_their_last_day(): void
    {
        $order = new Order(['number' => 'SO-1', 'location_id' => $this->yard->id]);
        $order->forceFill(['quoted_at' => now(), 'quote_expires_on' => '2026-11-10'])->save();
        $document = new CustomerDocument;
        $document->forceFill(['expires_on' => '2026-11-10']);

        $this->travelTo(CarbonImmutable::parse('2026-11-10 21:00', self::TZ));
        $this->assertFalse($order->refresh()->quoteExpired());
        $this->assertTrue($document->isCurrent());

        $this->travelTo(CarbonImmutable::parse('2026-11-11 00:05', self::TZ));
        $this->assertTrue($order->quoteExpired());
        $this->assertFalse($document->isCurrent());
    }

    /**
     * @return array<string, array{string, string, int}>
     */
    public static function rentals(): array
    {
        return [
            'weekend rate, back Monday morning' => ['2026-11-06T16:00', '2026-11-09T09:00', 15_000],
            'weekend rate missed after Monday noon' => ['2026-11-06T16:00', '2026-11-09T12:30', 30_000],
            'free Sunday from Saturday morning' => ['2026-11-07T07:00', '2026-11-10T07:00', 20_000],
            'no free Sunday from Friday evening' => ['2026-11-06T19:30', '2026-11-09T19:30', 30_000],
            'free Sunday from Saturday evening' => ['2026-11-07T19:30', '2026-11-10T19:30', 20_000],
        ];
    }

    #[DataProvider('rentals')]
    public function test_a_rental_is_saved_at_the_price_it_was_quoted(string $start, string $end, int $cents): void
    {
        $product = Product::factory()->rental(deposit: 0)->create(['price_cents' => 10_000, 'rate_weekend_cents' => 15_000]);
        $unit = RentalUnit::factory()->create(['product_id' => $product->id]);
        $rental = ['starts_at' => $start, 'ends_at' => $end, 'location_id' => $this->yard->id, 'fulfillment' => 'pickup', 'items' => [['product_id' => $product->id, 'rental_unit_id' => $unit->id]]];

        $this->getJson(route('rentals.preview', $rental))->assertOk()->assertJsonPath('rental_cents', $cents);
        $this->post(route('rentals.store'), [...$rental, 'customer_id' => Customer::factory()->create()->id, 'damage_waiver' => false, 'bill_fuel_cleaning' => true, 'payment_method' => 'counter'])->assertSessionHasNoErrors();
        $this->assertSame($cents, Rental::query()->firstOrFail()->rental_cents);
    }

    public function test_nine_to_nine_is_one_day_when_the_clocks_change(): void
    {
        $product = Product::factory()->rental(deposit: 0)->make(['price_cents' => 10_000, 'rate_hour_cents' => 2_000]);
        // Clocks go back on Sunday, November 1, 2026.
        $quote = app(RentalPricer::class)->quote($product, CarbonImmutable::parse('2026-10-31 21:00', self::TZ), CarbonImmutable::parse('2026-11-01 21:00', self::TZ));

        $this->assertSame(10_000, $quote->cents);
    }

    public function test_addresses_reach_the_page_as_lists(): void
    {
        $product = Product::factory()->create(['unit' => Unit::Bag, 'price_cents' => 1_000]);
        app(InventoryLedger::class)->record($product, $this->yard, 100, StockMovementType::Receipt);
        $gap = Organization::factory()->withCredit(10_000_000)->create(['address_line1' => '12 Main St', 'address_line2' => null, 'city' => 'Hamilton']);
        $noStreet = Organization::factory()->withCredit(10_000_000)->create(['address_line1' => null, 'city' => 'Hamilton']);

        $this->get(route('organizations.statement', $gap))->assertOk()->assertInertia(fn ($page) => $page->where('statement.organization.address.0', '12 Main St')->has('statement.organization.address.1'));
        $order = $this->order($noStreet, $product);
        $this->get(route('invoices.show', $order->invoice))->assertOk()->assertInertia(fn ($page) => $page->where('order.bill_to.0', $noStreet->name)->has('order.bill_to.1'));
    }
}
