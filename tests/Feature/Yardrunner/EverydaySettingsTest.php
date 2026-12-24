<?php

namespace Tests\Feature\YardRunner;

use App\Enums\StockMovementType;
use App\Enums\Unit;
use App\Enums\UserRole;
use App\Inventory\InventoryLedger;
use App\Models\ContractPrice;
use App\Models\Customer;
use App\Models\DeliveryZone;
use App\Models\Location;
use App\Models\Order;
use App\Models\Organization;
use App\Models\PriceList;
use App\Models\PriceListCategoryRule;
use App\Models\PriceListItem;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\StockLevel;
use App\Models\Stop;
use App\Models\Supplier;
use App\Models\Tenant;
use App\Models\Truck;
use App\Models\User;
use App\Rentals\RentalSettings;
use App\Tenancy\BusinessDay;
use App\Tenancy\CurrentTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Reflector;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * The everyday set-up work: yards, zones, trucks, price lists, contract
 * prices, accounts, contacts, products and purchasing. Each is saved,
 * changed and removed, and does what it says to an order.
 */
class EverydaySettingsTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private Location $yard;

    private Product $sand;

    protected function setUp(): void
    {
        parent::setUp();
        config(['yardrunner.tax.driver' => 'flat', 'yardrunner.tax.flat_rate' => 0.13, 'yardrunner.payments.driver' => 'fake']);
        $this->owner = $this->signInToNewTenant();
        $this->yard = Location::query()->firstOrFail();
        $this->yard->update(['address_line1' => '100 Dundas St E', 'city' => 'Waterdown', 'region' => 'ON', 'postal_code' => 'L9H 7L6']);
        $this->sand = Product::factory()->create(['unit' => Unit::Bag, 'price_cents' => 1_000, 'category' => 'Aggregates', 'weight_kg' => 100]);
        app(InventoryLedger::class)->record($this->sand, $this->yard, 1_000, StockMovementType::Receipt);
    }

    private function as(UserRole $role): User
    {
        $user = User::factory()->create(['tenant_id' => $this->owner->tenant_id]);
        $user->setRoles([$role])->save();
        $user->setYards([$this->yard->id]);
        $this->actingAs($user->refresh());

        return $user;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function draft(array $attributes = [], int $quantity = 10): Order
    {
        $this->post(route('orders.store'), ['type' => 'sale', 'location_id' => $this->yard->id, 'fulfillment' => 'pickup', ...$attributes])->assertSessionHasNoErrors();
        $order = Order::query()->latest('id')->firstOrFail();
        $this->post(route('orders.lines.store', $order), ['product_id' => $this->sand->id, 'quantity' => $quantity])->assertSessionHasNoErrors();

        return $order->refresh();
    }

    public function test_yards_are_added_and_only_one_is_the_default(): void
    {
        $data = ['name' => 'Stoney Creek', 'code' => 'sc', 'country' => 'ca', 'city' => 'Hamilton'];
        $this->post(route('locations.store'), $data)->assertSessionHasNoErrors();
        $new = Location::query()->where('code', 'SC')->firstOrFail();
        $this->assertSame(['CA', false], [$new->country, $new->is_default]);
        $this->post(route('locations.store'), $data)->assertSessionHasErrors('code');

        $this->put(route('locations.update', $new), [...$data, 'name' => 'Stoney Creek yard', 'is_default' => true])->assertSessionHasNoErrors();
        $this->assertSame([$new->id], Location::query()->where('is_default', true)->pluck('id')->all());
        // Unticking the default keeps it: a business always has one.
        $this->put(route('locations.update', $new), [...$data, 'is_default' => false]);
        $this->assertSame([$new->id], Location::query()->where('is_default', true)->pluck('id')->all());

        $this->as(UserRole::Sales);
        $this->post(route('locations.store'), [...$data, 'code' => 'X']);
        $this->assertSame(2, Location::query()->count());
    }

    public function test_delivery_zones_price_an_order_by_its_postal_code(): void
    {
        $this->post(route('delivery-zones.store'), ['name' => 'Waterdown', 'postal_prefixes' => 'L9H, l8b', 'fee' => '85'])->assertSessionHasNoErrors();
        $this->post(route('delivery-zones.store'), ['name' => 'One street', 'postal_prefixes' => 'L9H 7L6, L9H 7L', 'fee' => '40'])->assertSessionHasNoErrors();
        $this->assertSame([['L9H', 'L8B'], ['L9H7L6', 'L9H7L']], DeliveryZone::query()->orderBy('position')->get()->map(fn ($z) => $z->postal_prefixes)->all());

        $to = fn (string $code) => $this->draft(['fulfillment' => 'delivery', 'delivery_address' => ['line1' => '1 A St', 'city' => 'X', 'region' => 'ON', 'postal_code' => $code]])->delivery_fee_cents;
        $this->assertSame([4_000, 8_500, 8_500], [$to('L9H 7L6'), $to('l9h1a1'), $to('L8B 2C2')]);

        $zone = DeliveryZone::query()->where('name', 'Waterdown')->firstOrFail();
        $this->put(route('delivery-zones.update', $zone), ['name' => 'Waterdown', 'postal_prefixes' => 'L9H', 'fee' => '90.50'])->assertSessionHasNoErrors();
        $this->assertSame(9_050, $to('L9H 1A1'));
        $this->delete(route('delivery-zones.destroy', $zone))->assertSessionHasNoErrors();
        $this->assertNotSame(9_050, $to('L9H 1A1'));
    }

    public function test_delivery_can_be_charged_by_distance_or_truckload(): void
    {
        $save = ['base' => '50', 'per_km' => '2.25', 'per_load' => '120', 'load_capacity_t' => '1.5', 'out_of_zone' => ''];
        $address = ['fulfillment' => 'delivery', 'delivery_address' => ['line1' => '1 A St', 'city' => 'X', 'region' => 'ON', 'postal_code' => 'L9H 1A1']];

        $this->put(route('delivery-settings.update'), [...$save, 'method' => 'distance'])->assertSessionHasNoErrors();
        $this->assertSame(5_000 + 2_813, $this->draft([...$address, 'delivery_km' => 12.5])->delivery_fee_cents);

        // 2 t on 1.5 t trucks is two loads.
        $this->put(route('delivery-settings.update'), [...$save, 'method' => 'truckload'])->assertSessionHasNoErrors();
        $this->assertSame(24_000, $this->draft($address, 20)->delivery_fee_cents);
        $this->put(route('delivery-settings.update'), [...$save, 'method' => 'nope'])->assertSessionHasErrors('method');
    }

    public function test_removing_a_truck_puts_its_stops_back_to_be_planned(): void
    {
        $this->post(route('trucks.store'), ['name' => 'Truck 9', 'kind' => 'material', 'capacities' => [['unit' => array_key_first(Truck::CAPACITY_UNITS), 'amount' => 8]]])->assertSessionHasNoErrors();
        $truck = Truck::query()->firstOrFail();
        $stop = Stop::query()->create(['stoppable_type' => 'organization', 'stoppable_id' => Organization::factory()->create()->id, 'kind' => 'pallet_pickup', 'status' => 'scheduled', 'truck_id' => $truck->id, 'date' => BusinessDay::today()->toDateString(), 'starts_at' => '09:00', 'duration_minutes' => 30]);

        $this->delete(route('trucks.destroy', $truck))->assertSessionHasNoErrors();
        $this->assertNull($stop->refresh()->truck_id);
        $this->get(route('dispatch.board'))->assertOk()->assertInertia(fn ($page) => $page->has('unscheduled', 1));
        $this->post(route('stops.done', $stop))->assertSessionHasNoErrors();
        $this->assertSame('done', $stop->refresh()->status->value);
    }

    public function test_rental_settings_are_saved_without_touching_the_others(): void
    {
        $tenant = Tenant::query()->findOrFail($this->owner->tenant_id);
        $tenant->update(['settings' => [...($tenant->settings ?? []), 'returns' => ['restocking_percent' => 7]]]);
        $data = ['damage_waiver_percent' => '10.5', 'free_sunday_with_saturday' => false, 'late_grace_minutes' => 30, 'late_fee_policy' => 'Day rate', 'terms' => 'Our terms', 'reminder_hours_before_return' => 12, 'opening_time' => '06:30', 'closing_time' => '18:00'];

        $this->put(route('rental-settings.update'), $data)->assertSessionHasNoErrors();
        $saved = RentalSettings::for($tenant->refresh());
        $this->assertSame([10.5, false, 30, '06:30'], [$saved->damageWaiverPercent, $saved->freeSundayWithSaturday, $saved->lateGraceMinutes, $saved->openingTime]);
        $this->assertSame(7, $tenant->settings['returns']['restocking_percent']);
        $this->put(route('rental-settings.update'), [...$data, 'closing_time' => '06:00'])->assertSessionHasErrors('closing_time');
    }

    public function test_a_price_list_from_scratch_prices_an_order(): void
    {
        $this->post(route('price-lists.store'), ['name' => 'Contractor'])->assertRedirect();
        $list = PriceList::query()->firstOrFail();
        $this->post(route('price-lists.store'), ['name' => 'Contractor'])->assertSessionHasErrors('name');
        $org = Organization::factory()->create(['price_list_id' => $list->id]);
        $price = fn (int $quantity = 10) => $this->draft(['organization_id' => $org->id], $quantity)->lines[0]->unit_price_cents;

        $this->post(route('price-lists.items.store', $list), ['product_id' => $this->sand->id, 'min_quantity' => 1, 'price' => '9.00'])->assertSessionHasNoErrors();
        $this->post(route('price-lists.items.store', $list), ['product_id' => $this->sand->id, 'min_quantity' => 50, 'price' => '8.00'])->assertSessionHasNoErrors();
        $this->assertSame([900, 800], [$price(), $price(50)]);

        // Saving the same break again changes it instead of adding another.
        $this->post(route('price-lists.items.store', $list), ['product_id' => $this->sand->id, 'min_quantity' => 1, 'price' => '8.75']);
        $this->assertSame([2, 875], [PriceListItem::query()->count(), $price()]);

        $this->post(route('price-lists.category-rules.store', $list), ['category' => 'aggregates', 'discount_type' => 'percent', 'discount' => '20'])->assertSessionHasNoErrors();
        $this->put(route('price-lists.update', $list), ['name' => 'Contractor', 'category_rules_override' => 'on'])->assertSessionHasNoErrors();
        $this->assertSame(800, $price());
        $this->put(route('price-lists.update', $list), ['name' => 'Contractor', 'category_rules_override' => 'off'])->assertSessionHasNoErrors();
        $this->assertSame(875, $price());

        $this->delete(route('price-lists.category-rules.destroy', [$list, PriceListCategoryRule::query()->firstOrFail()]))->assertRedirect();
        $this->assertSame(0, PriceListCategoryRule::query()->count());
        foreach (PriceListItem::query()->get() as $item) {
            $this->delete(route('price-lists.items.destroy', [PriceList::factory()->create(), $item]))->assertNotFound();
            $this->delete(route('price-lists.items.destroy', [$list, $item]))->assertSessionHasNoErrors();
        }
        $this->assertSame(1_000, $price());
    }

    public function test_a_contract_price_beats_the_list_until_it_is_removed(): void
    {
        $org = Organization::factory()->create();
        $this->post(route('organizations.contract-prices.store', $org), ['product_id' => $this->sand->id, 'price' => '6.25', 'note' => 'Hwy 6 job'])->assertSessionHasNoErrors();
        $this->assertSame(625, $this->draft(['organization_id' => $org->id])->lines[0]->unit_price_cents);

        $contract = ContractPrice::query()->firstOrFail();
        $this->delete(route('organizations.contract-prices.destroy', [Organization::factory()->create(), $contract]))->assertNotFound();
        $this->delete(route('organizations.contract-prices.destroy', [$org, $contract]))->assertSessionHasNoErrors();
        $this->assertSame(1_000, $this->draft(['organization_id' => $org->id])->lines[0]->unit_price_cents);

        $this->as(UserRole::Sales);
        $this->post(route('organizations.contract-prices.store', $org), ['product_id' => $this->sand->id, 'price' => '1']);
        $this->assertSame(0, ContractPrice::query()->count());
    }

    /**
     * @return array<string, mixed>
     */
    private function account(string $number = 'C-1'): array
    {
        return ['name' => 'Brantwood', 'account_number' => $number, 'country' => 'ca', 'credit_limit' => '5000', 'payment_terms' => 'net_30', 'credit_hold' => false];
    }

    public function test_new_accounts_get_credit_only_from_people_who_manage_it(): void
    {
        $this->post(route('organizations.store'), $this->account())->assertSessionHasNoErrors();
        $this->assertSame(500_000, Organization::query()->where('account_number', 'C-1')->firstOrFail()->credit_limit_cents);

        $this->as(UserRole::Sales);
        $this->post(route('organizations.store'), $this->account('C-2'))->assertSessionHasNoErrors();
        $new = Organization::query()->where('account_number', 'C-2')->firstOrFail();
        $this->assertSame([0, 'due_on_receipt'], [$new->credit_limit_cents, $new->payment_terms->value]);
        $this->put(route('organizations.update', $new), $this->account('C-2'));
        $this->assertSame(0, $new->refresh()->credit_limit_cents);
    }

    public function test_contacts_and_job_sites_are_managed_on_the_account(): void
    {
        [$a, $b] = [Organization::factory()->create(), Organization::factory()->create()];
        $this->post(route('customers.store'), ['first_name' => 'Mike', 'organization_id' => $a->id])->assertSessionHasNoErrors();
        $mike = Customer::query()->firstOrFail();
        $this->put(route('customers.update', $mike), ['first_name' => 'Mike', 'last_name' => 'Brant', 'phone' => '905-555-0100', 'organization_id' => $a->id])->assertSessionHasNoErrors();
        $this->assertSame('Mike Brant', $mike->refresh()->full_name);

        $this->delete(route('organizations.contacts.destroy', [$a, $mike]))->assertSessionHasErrors();
        $this->post(route('organizations.contacts.store', $b), ['customer_id' => $mike->id, 'role' => 'buyer', 'can_charge_account' => false])->assertSessionHasNoErrors();
        $this->delete(route('organizations.contacts.destroy', [$a, $mike]))->assertSessionHasNoErrors();
        $this->assertSame($b->id, $mike->refresh()->organization_id);
        $this->assertFalse($mike->buysFor($a->id));

        $site = ['name' => 'Lot 4', 'address_line1' => '4 Hill Rd', 'is_default' => true, 'is_active' => true];
        $this->post(route('organizations.locations.store', $a), $site)->assertSessionHasNoErrors();
        $this->post(route('organizations.locations.store', $a), [...$site, 'name' => 'Lot 5'])->assertSessionHasNoErrors();
        $four = $a->locations()->where('name', 'Lot 4')->firstOrFail();
        $five = $a->locations()->where('name', 'Lot 5')->firstOrFail();
        $this->assertFalse($four->is_default);
        $this->put(route('organizations.locations.update', [$a, $four]), [...$site, 'po_required' => true])->assertSessionHasNoErrors();
        $this->assertTrue($four->refresh()->is_default && ! $five->refresh()->is_default);

        $order = $this->draft(['organization_id' => $a->id, 'organization_location_id' => $four->id]);
        $this->post(route('orders.confirm', $order), ['settlement' => 'prepaid'])->assertSessionHasErrors('order');
        $this->delete(route('organizations.locations.destroy', [$b, $five]))->assertNotFound();
        $this->delete(route('organizations.locations.destroy', [$a, $five]))->assertSessionHasNoErrors();
    }

    public function test_draft_lines_and_drafts_are_deleted_but_invoiced_ones_are_not(): void
    {
        $draft = $this->draft();
        $invoiced = $this->draft();
        $this->post(route('orders.confirm', $invoiced), ['settlement' => 'prepaid'])->assertSessionHasNoErrors();
        $line = $invoiced->lines[0];

        $this->delete(route('orders.lines.destroy', [$invoiced, $line]))->assertSessionHasErrors();
        $this->delete(route('orders.lines.destroy', [$draft, $line]))->assertNotFound();
        $this->delete(route('orders.destroy', $invoiced))->assertSessionHasErrors();
        $this->assertSame(1, $invoiced->lines()->count());

        $this->delete(route('orders.lines.destroy', [$draft, $draft->lines[0]]))->assertSessionHasNoErrors();
        $this->assertSame(0, $draft->refresh()->total_cents);
        $this->delete(route('orders.destroy', $draft))->assertRedirect(route('orders.index'));
        $this->assertNull(Order::query()->find($draft->id));
    }

    public function test_a_product_is_added_with_its_base_unit(): void
    {
        $data = ['sku' => 'NEW-1', 'name' => 'Pea gravel', 'kind' => 'sale', 'unit' => 'tonne', 'price' => '52.50', 'cost' => '31.20', 'track_inventory' => true, 'is_active' => true];
        $this->post(route('products.store'), $data)->assertSessionHasNoErrors();
        $product = Product::query()->where('sku', 'NEW-1')->firstOrFail();
        $this->assertSame([5_250, 3_120, 1, 5_250], [$product->price_cents, $product->cost_cents, $product->units()->count(), $product->units()->value('price_cents')]);
        $this->post(route('products.store'), $data)->assertSessionHasErrors('sku');
        $this->get(route('products.edit', $product))->assertOk();
    }

    public function test_purchasing_works_only_its_own_yards(): void
    {
        $this->post(route('suppliers.store'), ['name' => 'Quarry', 'lead_days' => 5])->assertSessionHasNoErrors();
        $supplier = Supplier::query()->firstOrFail();
        $other = Location::factory()->create();
        $level = StockLevel::query()->firstOrFail();

        $this->as(UserRole::Purchasing);
        $this->patch(route('stock-levels.update', $level), ['bin' => 'A-4', 'reorder_point' => 1_100])->assertSessionHasNoErrors();
        $this->assertSame(['A-4', '1100.000'], [$level->refresh()->bin, $level->reorder_point]);

        $this->post(route('purchasing.store'), ['supplier_id' => $supplier->id, 'location_id' => $this->yard->id, 'product_ids' => [$this->sand->id]])->assertSessionHasNoErrors();
        $po = PurchaseOrder::query()->firstOrFail();
        $this->assertSame('1200.000', $po->lines()->value('quantity'));
        $this->post(route('purchasing.store'), ['supplier_id' => $supplier->id, 'location_id' => $other->id])->assertSessionHasErrors('location_id');

        $theirs = PurchaseOrder::query()->create(['number' => 'PO-X', 'supplier_id' => $supplier->id, 'location_id' => $other->id]);
        $this->get(route('purchasing.show', $theirs))->assertNotFound();
        $this->post(route('purchasing.cancel', $theirs))->assertNotFound();
        $this->get(route('purchasing.index'))->assertInertia(fn ($page) => $page->has('orders', 1)->has('locations', 1));

        $this->post(route('purchasing.cancel', $po))->assertRedirect(route('purchasing.index'));
        $this->assertSame('cancelled', $po->refresh()->status);
        $this->post(route('purchasing.receive', $po), ['lines' => [['line_id' => $po->lines()->value('id'), 'quantity' => 5]]])->assertSessionHasErrors();
        $this->assertSame('1000.000', $level->refresh()->on_hand);
    }

    public function test_settings_stay_inside_the_business(): void
    {
        $this->post(route('delivery-zones.store'), ['name' => 'Mine', 'postal_prefixes' => 'L9H', 'fee' => '10']);
        $zone = DeliveryZone::query()->firstOrFail();
        $level = StockLevel::query()->firstOrFail();
        $yard = $this->yard->id;

        $this->signInToNewTenant();
        $this->delete(route('delivery-zones.destroy', $zone->id))->assertNotFound();
        $this->put(route('locations.update', $yard), ['name' => 'Theirs', 'code' => 'T', 'country' => 'CA'])->assertNotFound();
        $this->patch(route('stock-levels.update', $level->id), ['bin' => 'X'])->assertNotFound();
        $this->delete(route('products.units.sync', $this->sand->id))->assertStatus(405);
        CurrentTenant::set($this->owner->tenant_id);
        $this->assertSame(1, DeliveryZone::query()->count());
    }

    public function test_every_nested_route_can_find_its_record(): void
    {
        // Laravel looks for {categoryRule} on $priceList->categoryRules(). A
        // name with no such relation is a server error on every request.
        foreach (Route::getRoutes() as $route) {
            if (! $route->enforcesScopedBindings()) {
                continue;
            }

            $models = array_filter(array_map(fn ($p) => [$p->getName(), Reflector::getParameterClassName($p)], $route->signatureParameters(['subClass' => Model::class])));
            $models = array_values($models);

            for ($i = 1; $i < count($models); $i++) {
                $relation = Str::plural(Str::camel($models[$i][0]));
                $this->assertTrue(method_exists((string) $models[$i - 1][1], $relation), "{$route->getName()}: {$models[$i - 1][1]} has no {$relation}()");
            }
        }
    }
}
